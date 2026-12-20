<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Hook Dispatcher
 * -------------------------------------------------------------------------
 * Dispatcher central para hooks de Ticket (e outros item types). Módulos
 * registram via registerPreItemAdd/registerItemAdd em onInit(); o setup
 * registra os dispatch* nos hooks após loadActiveModules().
 * -------------------------------------------------------------------------
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @copyright 2025 Richard Loureiro
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://linkedin.com/in/richard-ti
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

require_once __DIR__ . '/validationexception.class.php';
require_once __DIR__ . '/systemmarker.class.php';
require_once __DIR__ . '/dbcompat.class.php';

class PluginNextoolHookDispatcher {

   /**
    * Handler de módulo que bateu em deadlock (1213) ou espera de lock (1205) com transação aberta: o erro é REPASSADO
    * depois de registrado, não engolido. O banco já desfez a transação de quem a abriu (Workflow, formulário,
    * mesclagem de chamados); seguir faria o resto dela rodar sem transação, com o que veio antes perdido em silêncio
    * (aiassist#81). Fora de transação, ou com qualquer outro erro, o dispatcher segue tolerante como sempre.
    *
    * @param bool $inTransaction estado lido ANTES de chamar o handler
    */
   private static function propagateLockConflict(Throwable $e, bool $inTransaction): void {
      if (PluginNextoolDbCompat::mustPropagate($e, $inTransaction)) {
         throw $e;
      }
   }

   /** @var array[] preItemAdd[itemType] = [ [class, method], ... ] */
   private static $preItemAdd = [];

   /** @var array[] itemAdd[itemType] = [ [class, method], ... ] */
   private static $itemAdd = [];

   /** @var array[] itemUpdate[itemType] = [ [class, method], ... ] */
   private static $itemUpdate = [];

   /** @var array[] preItemUpdate[itemType] = [ [class, method], ... ] */
   private static $preItemUpdate = [];

   /** @var array[] itemPurge[itemType] = [ [class, method], ... ] */
   private static $itemPurge = [];

   /** @var array[] itemDelete[itemType] = [ [class, method], ... ] */
   private static $itemDelete = [];

   /** @var array[] postShowItem[itemType] = [ [class, method], ... ] */
   private static $postShowItem = [];

   /**
    * Registra callback para pre_item_add.
    *
    * @param string $itemType Ex.: 'Ticket'
    * @param array  $callback [className, methodName]
    */
   public static function registerPreItemAdd($itemType, array $callback) {
      if (!isset(self::$preItemAdd[$itemType])) {
         self::$preItemAdd[$itemType] = [];
      }
      self::$preItemAdd[$itemType][] = $callback;
   }

   /**
    * Registra callback para item_add.
    *
    * @param string $itemType Ex.: 'Ticket'
    * @param array  $callback [className, methodName]
    */
   public static function registerItemAdd($itemType, array $callback) {
      if (!isset(self::$itemAdd[$itemType])) {
         self::$itemAdd[$itemType] = [];
      }
      self::$itemAdd[$itemType][] = $callback;
   }

   /**
    * Registra callback para item_update.
    */
   public static function registerItemUpdate($itemType, array $callback) {
      if (!isset(self::$itemUpdate[$itemType])) {
         self::$itemUpdate[$itemType] = [];
      }
      self::$itemUpdate[$itemType][] = $callback;
   }

   /**
    * Registra callback para pre_item_update (BLOQUEAR atualização antes da gravação).
    * O callback recebe o CommonDBTM $item (com $item->input contendo os novos valores)
    * e, para bloquear, lança PluginNextoolValidationException($mensagem). O dispatcher
    * traduz isso no abort nativo do GLPI (input=false) + mensagem ao usuário.
    *
    * @param string $itemType Ex.: 'Ticket'
    * @param array  $callback [className, methodName]
    */
   public static function registerPreItemUpdate($itemType, array $callback) {
      if (!isset(self::$preItemUpdate[$itemType])) {
         self::$preItemUpdate[$itemType] = [];
      }
      self::$preItemUpdate[$itemType][] = $callback;
   }

   /**
    * Registra callback para item_purge (APÓS a exclusão definitiva do item).
    * O callback recebe o CommonDBTM $item já purgado (fields ainda populados).
    * Uso: módulos que mantêm dados vinculados a sub-itens nativos (ex.:
    * contracthours limpa timer/task_map quando uma TicketTask é excluída).
    *
    * @param string $itemType Ex.: 'TicketTask'
    * @param array  $callback [className, methodName]
    */
   public static function registerItemPurge($itemType, array $callback) {
      if (!isset(self::$itemPurge[$itemType])) {
         self::$itemPurge[$itemType] = [];
      }
      self::$itemPurge[$itemType][] = $callback;
   }

   /**
    * Registra callback para item_delete (APÓS o item ir para a lixeira, quando o
    * itemtype suporta is_deleted). Itemtypes sem lixeira (ex.: KnowbaseItem) nunca
    * disparam este hook: o core cai direto no item_purge. Registrar os dois cobre
    * ambos os caminhos sem depender de saber qual o itemtype usa.
    *
    * @param string $itemType Ex.: 'KnowbaseItem'
    * @param array  $callback [className, methodName]
    */
   public static function registerItemDelete($itemType, array $callback) {
      if (!isset(self::$itemDelete[$itemType])) {
         self::$itemDelete[$itemType] = [];
      }
      self::$itemDelete[$itemType][] = $callback;
   }

   /**
    * Dispatcher para pre_item_add['nextool']['Ticket'].
    * GLPI chama com $input (array ou objeto, conforme versão). Repassa a todos os handlers.
    *
    * @param mixed $input
    * @return mixed
    */
   public static function dispatchPreItemAddTicket($input) {
      // Marca de sistema vinda da própria requisição não isenta ninguém (nextool-dev#317).
      $out = PluginNextoolSystemMarker::stripForged($input);
      foreach (self::$preItemAdd['Ticket'] ?? [] as $cb) {
         $inTransaction = PluginNextoolDbCompat::inTransaction();
         try {
            $ret = call_user_func($cb, $out);
            if ($ret !== null) {
               $out = $ret;
            }
         } catch (PluginNextoolValidationException $e) {
            // Módulo abortou intencionalmente (pre_item_add do GLPI usa este sinal
            // para impedir a criação/atualização do item). Rethrow sem log.
            throw $e;
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] pre_item_add Ticket: %s - %s',
               $e->getMessage(),
               $e->getTraceAsString()
            ) . "\n");
            self::propagateLockConflict($e, $inTransaction);
         }
         // Um módulo abortou a criação (input = false, ex.: mailanalyzer ao recusar o e-mail):
         // os demais não rodam -- com o input ainda manipulável, um deles poderia reabrir a
         // criação -- e o core recebe [] em vez de false. [] também aborta (`if ($this->input
         // && is_array(...))`), mas não quebra plugins que rodam depois neste hook (Fields faz
         // array_key_exists no input e estourava TypeError com false). Mesmo sinal do
         // dispatchPreItemUpdate.
         if (is_object($out) && property_exists($out, 'input') && $out->input === false) {
            $out->input = [];
            break;
         }
      }
      return $out;
   }

   /**
    * Dispatcher genérico para item_add[itemType]. Itera handlers registrados,
    * captura exceptions individuais (exceto PluginNextoolValidationException,
    * que é rethrown para abortar a operação no GLPI core).
    *
    * Os métodos dispatchItemAdd<Type>() abaixo são wrappers desta função.
    */
   public static function dispatchItemAdd(string $itemType, CommonDBTM $item): CommonDBTM {
      foreach (self::$itemAdd[$itemType] ?? [] as $cb) {
         $inTransaction = PluginNextoolDbCompat::inTransaction();
         try {
            $ret = call_user_func($cb, $item);
            if ($ret instanceof CommonDBTM) {
               $item = $ret;
            }
         } catch (PluginNextoolValidationException $e) {
            throw $e;
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] item_add %s: %s - %s',
               $itemType,
               $e->getMessage(),
               $e->getTraceAsString()
            ) . "\n");
            self::propagateLockConflict($e, $inTransaction);
         }
      }
      return $item;
   }

   /**
    * Dispatcher genérico para item_update[itemType]. Mesma semântica de
    * dispatchItemAdd. Os métodos dispatchItemUpdate<Type>() abaixo são wrappers.
    */
   public static function dispatchItemUpdate(string $itemType, CommonDBTM $item): CommonDBTM {
      foreach (self::$itemUpdate[$itemType] ?? [] as $cb) {
         $inTransaction = PluginNextoolDbCompat::inTransaction();
         try {
            call_user_func($cb, $item);
         } catch (PluginNextoolValidationException $e) {
            throw $e;
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] item_update %s: %s - %s',
               $itemType,
               $e->getMessage(),
               $e->getTraceAsString()
            ) . "\n");
            self::propagateLockConflict($e, $inTransaction);
         }
      }
      return $item;
   }

   /**
    * Dispatcher genérico para pre_item_update[itemType]. O GLPI 11 chama o hook
    * PRE_ITEM_UPDATE com o objeto ($this) ANTES de gravar; logo depois, o core faz
    * `if ($this->input && is_array($this->input))` (CommonDBTM::update) e PULA a
    * gravação quando input=false. Por isso, para BLOQUEAR de forma limpa (sem 500 e
    * sem depender de propagação de exceção), este dispatcher captura a
    * PluginNextoolValidationException do validador, enfileira a mensagem e seta
    * `$item->input = false`. Erros técnicos comuns são logados e ignorados (fail-open:
    * nunca travar o chamado por um bug de validador).
    */
   public static function dispatchPreItemUpdate(string $itemType, CommonDBTM $item): CommonDBTM {
      PluginNextoolSystemMarker::stripForged($item);
      foreach (self::$preItemUpdate[$itemType] ?? [] as $cb) {
         $inTransaction = PluginNextoolDbCompat::inTransaction();
         try {
            call_user_func($cb, $item);
         } catch (PluginNextoolValidationException $e) {
            $msg = trim($e->getMessage());
            if ($msg !== '') {
               Session::addMessageAfterRedirect($msg, false, ERROR);
            }
            // Abort: array VAZIO (não `false`). O core faz `if ($this->input && is_array(...))`
            // e `[]` é falsy → pula a gravação; mas continua sendo array, então outros plugins
            // que rodam depois neste mesmo hook (ex.: Fields, que faz array_key_exists no input)
            // não quebram com TypeError. `false` abortaria igual mas estouraria os vizinhos.
            $item->input = [];
            return $item;
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] pre_item_update %s: %s - %s',
               $itemType,
               $e->getMessage(),
               $e->getTraceAsString()
            ) . "\n");
            self::propagateLockConflict($e, $inTransaction);
         }
      }
      return $item;
   }

   /**
    * Dispatcher genérico para item_purge[itemType]. Dispara APÓS a exclusão
    * definitiva -- não há o que abortar, então toda exceção é apenas logada
    * (fail-open: um bug de handler nunca pode impedir a exclusão nativa).
    */
   public static function dispatchItemPurge(string $itemType, CommonDBTM $item): CommonDBTM {
      foreach (self::$itemPurge[$itemType] ?? [] as $cb) {
         $inTransaction = PluginNextoolDbCompat::inTransaction();
         try {
            call_user_func($cb, $item);
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] item_purge %s: %s - %s',
               $itemType,
               $e->getMessage(),
               $e->getTraceAsString()
            ) . "\n");
            self::propagateLockConflict($e, $inTransaction);
         }
      }
      return $item;
   }

   /**
    * Dispatcher genérico para item_delete[itemType] (pós-lixeira). Mesma
    * semântica fail-open do item_purge: só loga.
    */
   public static function dispatchItemDelete(string $itemType, CommonDBTM $item): CommonDBTM {
      foreach (self::$itemDelete[$itemType] ?? [] as $cb) {
         $inTransaction = PluginNextoolDbCompat::inTransaction();
         try {
            call_user_func($cb, $item);
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] item_delete %s: %s - %s',
               $itemType,
               $e->getMessage(),
               $e->getTraceAsString()
            ) . "\n");
            self::propagateLockConflict($e, $inTransaction);
         }
      }
      return $item;
   }

   // ========================================
   // Wrappers nomeados (compat com callers $PLUGIN_HOOKS em setup.php)
   // ========================================

   // KnowbaseItem: módulos que mantêm dados atrelados a artigos da base de
   // conhecimento (ex.: aiassist -> palavras-chave por artigo) limpam aqui.
   // Slot instalado via installHook (append-aware): um módulo que ainda atribua
   // direto no $PLUGIN_HOOKS (nexbot <= 0.2.x) é ENCADEADO, nunca clobberado.
   public static function dispatchItemPurgeKnowbaseItem(CommonDBTM $item)  { return self::dispatchItemPurge('KnowbaseItem', $item); }
   public static function dispatchItemDeleteKnowbaseItem(CommonDBTM $item) { return self::dispatchItemDelete('KnowbaseItem', $item); }

   public static function dispatchItemAddTicket(CommonDBTM $item) {
      return self::dispatchItemAdd('Ticket', $item);
   }

   public static function dispatchItemUpdateTicket(CommonDBTM $item) {
      return self::dispatchItemUpdate('Ticket', $item);
   }

   public static function dispatchPreItemUpdateTicket(CommonDBTM $item) {
      return self::dispatchPreItemUpdate('Ticket', $item);
   }

   /**
    * Dispatcher genérico para pre_item_add[itemType] com BLOQUEIO (mesmo mecanismo do
    * pre_item_update: o core faz `if ($this->input && is_array(...))` após o PRE_ITEM_ADD,
    * então abortamos com input=[] -- array-safe, não quebra vizinhos). Usado para sub-itens
    * (TicketTask/ITILFollowup/ITILSolution). NÃO substitui o dispatchPreItemAddTicket legado
    * (que faz rethrow, compat com pendingsurvey) -- registries compartilhados, sem conflito.
    */
   public static function dispatchPreItemAddBlocking(string $itemType, CommonDBTM $item): CommonDBTM {
      PluginNextoolSystemMarker::stripForged($item);
      foreach (self::$preItemAdd[$itemType] ?? [] as $cb) {
         $inTransaction = PluginNextoolDbCompat::inTransaction();
         try {
            call_user_func($cb, $item);
         } catch (PluginNextoolValidationException $e) {
            $msg = trim($e->getMessage());
            if ($msg !== '') {
               Session::addMessageAfterRedirect($msg, false, ERROR);
            }
            $item->input = [];
            return $item;
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] pre_item_add %s: %s', $itemType, $e->getMessage()
            ) . "\n");
            self::propagateLockConflict($e, $inTransaction);
         }
      }
      return $item;
   }

   // Sub-itens de chamado (add + update) -- usados pelo módulo ticketrules.
   public static function dispatchPreItemAddTicketTask(CommonDBTM $item)      { return self::dispatchPreItemAddBlocking('TicketTask', $item); }
   public static function dispatchPreItemUpdateTicketTask(CommonDBTM $item)   { return self::dispatchPreItemUpdate('TicketTask', $item); }
   public static function dispatchPreItemAddITILFollowup(CommonDBTM $item)    { return self::dispatchPreItemAddBlocking('ITILFollowup', $item); }
   public static function dispatchPreItemUpdateITILFollowup(CommonDBTM $item) { return self::dispatchPreItemUpdate('ITILFollowup', $item); }
   public static function dispatchPreItemAddITILSolution(CommonDBTM $item)    { return self::dispatchPreItemAddBlocking('ITILSolution', $item); }

   public static function dispatchItemAddTicketValidation(CommonDBTM $item) {
      return self::dispatchItemAdd('TicketValidation', $item);
   }

   public static function dispatchItemUpdateTicketValidation(CommonDBTM $item) {
      return self::dispatchItemUpdate('TicketValidation', $item);
   }

   public static function dispatchItemPurgeTicketTask(CommonDBTM $item) {
      return self::dispatchItemPurge('TicketTask', $item);
   }

   public static function dispatchItemAddTicketTask(CommonDBTM $item) {
      return self::dispatchItemAdd('TicketTask', $item);
   }

   public static function dispatchItemUpdateTicketTask(CommonDBTM $item) {
      return self::dispatchItemUpdate('TicketTask', $item);
   }

   public static function dispatchItemAddITILFollowup(CommonDBTM $item) {
      return self::dispatchItemAdd('ITILFollowup', $item);
   }

   // Categorias ITIL (AI Assist gerenciado, fase 4): o módulo grava as palavras-chave da categoria junto com o
   // formulário nativo (campo injetado pelo post_item_form) e as apaga com a categoria.
   public static function dispatchItemAddITILCategory(CommonDBTM $item)    { return self::dispatchItemAdd('ITILCategory', $item); }
   public static function dispatchItemUpdateITILCategory(CommonDBTM $item) { return self::dispatchItemUpdate('ITILCategory', $item); }
   public static function dispatchItemPurgeITILCategory(CommonDBTM $item)  { return self::dispatchItemPurge('ITILCategory', $item); }

   public static function dispatchItemAddITILSolution(CommonDBTM $item) {
      return self::dispatchItemAdd('ITILSolution', $item);
   }

   // ========================================
   // POST SHOW ITEM (timeline separator, etc.)
   // ========================================

   /**
    * Registra callback para post_show_item.
    *
    * @param string $itemType Ex.: 'Ticket', 'Change', 'Problem'
    * @param array  $callback [className, methodName]
    */
   public static function registerPostShowItem(string $itemType, array $callback): void {
      if (!isset(self::$postShowItem[$itemType])) {
         self::$postShowItem[$itemType] = [];
      }
      self::$postShowItem[$itemType][] = $callback;
   }

   /**
    * Dispatcher generico para post_show_item.
    * Chamado pelo hook post_show_item registrado no setup.php.
    *
    * @param string $itemType Ex.: 'Ticket'
    * @param array  $params   Parametros do hook GLPI
    */
   /**
    * Adaptador chamado diretamente pelo hook `post_show_item` do GLPI (LO-09).
    * Resolve $item a partir do payload e delega para dispatchPostShowItem.
    * Substitui a closure que vivia em setup.php - método estático é serializável,
    * mais fácil de testar e não retém escopo.
    */
   public static function dispatchPostShowItemHook(array $params): void {
      $item = $params['options']['item'] ?? $params['item'] ?? null;
      if ($item instanceof CommonGLPI) {
         self::dispatchPostShowItem($item::getType(), $params);
      }
   }

   public static function dispatchPostShowItem(string $itemType, array $params): void {
      foreach (self::$postShowItem[$itemType] ?? [] as $cb) {
         try {
            call_user_func($cb, $params);
         } catch (PluginNextoolValidationException $e) {
            // Módulo abortou intencionalmente (pre_item_add do GLPI usa este sinal
            // para impedir a criação/atualização do item). Rethrow sem log.
            throw $e;
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] post_show_item %s: %s',
               $itemType,
               $e->getMessage()
            ) . "\n");
         }
      }
   }

   // ========================================
   // RULE ACTIONS (extensão do motor de regras nativo do GLPI)
   // ========================================
   //
   // O GLPI resolve o hook `getRuleActions` como a função global
   // `plugin_nextool_getRuleActions` (ver hook.php), invocada por
   // Rule::doHookAndMergeResults(Hooks::AUTO_GET_RULE_ACTIONS, ...). Cada módulo
   // que queira contribuir ações para um tipo de regra (ex.: 'RuleRight')
   // registra um provider aqui no onInit(); o itemtype é declarado em
   // $PLUGIN_HOOKS['use_rules']['nextool'] pelo próprio registro (useRules(), como
   // registerRuleCriteria/registerRuleInput já faziam; módulos antigos que ainda
   // declaram à mão continuam valendo: é idempotente). A persistência do valor atribuído é
   // nativa: RuleRight::executeActions() trata qualquer ação `assign` no `default`
   // do switch e o resultado é mesclado nos campos do usuário (User.php).

   /** @var array<string, callable[]> ruleActions[ruleItemtype] = [ provider, ... ] */
   private static $ruleActions = [];

   /**
    * Registra um provider de ações para um tipo de regra.
    *
    * @param string   $ruleItemtype Ex.: 'RuleRight'
    * @param callable $provider     fn(array $params): array - devolve [actionKey => definição]
    */
   public static function registerRuleActions(string $ruleItemtype, callable $provider): void {
      if (!isset(self::$ruleActions[$ruleItemtype])) {
         self::$ruleActions[$ruleItemtype] = [];
      }
      self::$ruleActions[$ruleItemtype][] = $provider;
      self::useRules($ruleItemtype);
   }

   /**
    * Despacha a coleta de ações para o tipo de regra do hook. Mescla os arrays
    * de todos os providers registrados para aquele itemtype.
    *
    * @param array $params Payload do hook: ['rule_itemtype' => string, 'values' => array]
    * @return array [actionKey => definição] - vazio se não houver provider
    */
   public static function dispatchRuleActions(array $params): array {
      $itemtype = $params['rule_itemtype'] ?? '';
      if ($itemtype === '' || empty(self::$ruleActions[$itemtype])) {
         return [];
      }

      $actions = [];
      foreach (self::$ruleActions[$itemtype] as $provider) {
         try {
            $ret = call_user_func($provider, $params);
            if (is_array($ret)) {
               $actions = array_merge($actions, $ret);
            }
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] getRuleActions %s: %s',
               $itemtype,
               $e->getMessage()
            ) . "\n");
         }
      }
      return $actions;
   }


   // ========================================
   // RULE CRITERIA + INPUT (critérios de regra contribuídos por módulos)
   // ========================================
   //
   // Par do registry de ações acima. O core pede os CRITÉRIOS de um tipo de regra por
   // Rule::doHookAndMergeResults(Hooks::AUTO_GET_RULE_CRITERIA, ...) ->
   // plugin_nextool_getRuleCriteria (hook.php), com ['rule_itemtype' => string,
   // 'values' => array]; e, ao processar a coleção, pede o VALOR desses critérios por
   // RuleCollection::prepareInputDataForProcessWithPlugins ->
   // plugin_nextool_ruleCollectionPrepareInputDataForProcess, com
   // ['rule_itemtype' => string, 'values' => ['input' => array, 'params' => array]].
   // Os dois só são invocados para os itemtypes declarados em
   // $PLUGIN_HOOKS['use_rules']['nextool']: useRules() faz essa declaração de forma
   // idempotente e os dois registros abaixo já a chamam. Um módulo que registra critério
   // sem registrar input tem um critério que aparece na tela e nunca casa. O valor pode ser
   // string ou lista (Rule::checkCriteria casa cada item da lista); entrada cujo valor é
   // string (não array) no retorno de critérios vira rótulo de grupo no seletor
   // (Rule::dropdownCriteria), como o core faz com os próprios grupos.

   /** @var array<string, callable[]> ruleCriteria[ruleItemtype] = [ provider, ... ] */
   private static $ruleCriteria = [];

   /** @var array<string, callable[]> ruleInput[ruleItemtype] = [ provider, ... ] */
   private static $ruleInput = [];

   /**
    * Declara, sem duplicar, que o NexTool estende o tipo de regra informado
    * ($PLUGIN_HOOKS['use_rules']['nextool']). Sem isso o core não chama nenhum dos hooks de regra.
    *
    * @param string $ruleItemtype Ex.: 'RuleRight'
    */
   public static function useRules(string $ruleItemtype): void {
      global $PLUGIN_HOOKS;
      if ($ruleItemtype === '') {
         return;
      }
      $existing = $PLUGIN_HOOKS['use_rules']['nextool'] ?? [];
      if (!is_array($existing)) {
         $existing = [];
      }
      if (!in_array($ruleItemtype, $existing, true)) {
         $existing[] = $ruleItemtype;
      }
      $PLUGIN_HOOKS['use_rules']['nextool'] = $existing;
   }

   /**
    * Registra um provider de critérios para um tipo de regra (e declara o use_rules).
    *
    * @param string   $ruleItemtype Ex.: 'RuleRight'
    * @param callable $provider     fn(array $params): array - devolve [criteriaKey => definição]
    *                               (mesmo formato de Rule::getCriterias(): name, table, field,
    *                               linkfield, type, virtual, id, allow_condition...)
    */
   public static function registerRuleCriteria(string $ruleItemtype, callable $provider): void {
      if (!isset(self::$ruleCriteria[$ruleItemtype])) {
         self::$ruleCriteria[$ruleItemtype] = [];
      }
      self::$ruleCriteria[$ruleItemtype][] = $provider;
      self::useRules($ruleItemtype);
   }

   /**
    * Registra um provider do VALOR dos critérios para um tipo de regra (e declara o use_rules).
    *
    * @param string   $ruleItemtype Ex.: 'RuleRight'
    * @param callable $provider     fn(array $params): array - devolve [criteriaKey => valor];
    *                               $params['values']['input'] é o input da regra até aqui e
    *                               $params['values']['params'] os parâmetros do processAllRules.
    */
   public static function registerRuleInput(string $ruleItemtype, callable $provider): void {
      if (!isset(self::$ruleInput[$ruleItemtype])) {
         self::$ruleInput[$ruleItemtype] = [];
      }
      self::$ruleInput[$ruleItemtype][] = $provider;
      self::useRules($ruleItemtype);
   }

   /**
    * Despacha a coleta de critérios (hook getRuleCriteria).
    *
    * @param array $params ['rule_itemtype' => string, 'values' => array]
    * @return array [criteriaKey => definição] - vazio se não houver provider
    */
   public static function dispatchRuleCriteria(array $params): array {
      return self::dispatchRuleRegistry(self::$ruleCriteria, $params, 'getRuleCriteria');
   }

   /**
    * Despacha a coleta do valor dos critérios (hook ruleCollectionPrepareInputDataForProcess).
    *
    * @param array $params ['rule_itemtype' => string, 'values' => ['input' => array, 'params' => array]]
    * @return array [criteriaKey => valor] - vazio se não houver provider
    */
   public static function dispatchRuleInput(array $params): array {
      return self::dispatchRuleRegistry(self::$ruleInput, $params, 'ruleCollectionPrepareInputDataForProcess');
   }

   /** Mescla o retorno dos providers do itemtype, isolando a falha de cada um (log em plugin_nextool). */
   private static function dispatchRuleRegistry(array $registry, array $params, string $label): array {
      $itemtype = (string) ($params['rule_itemtype'] ?? '');
      if ($itemtype === '' || empty($registry[$itemtype])) {
         return [];
      }
      $merged = [];
      foreach ($registry[$itemtype] as $provider) {
         try {
            $ret = call_user_func($provider, $params);
            if (is_array($ret)) {
               $merged = array_merge($merged, $ret);
            }
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] %s %s: %s',
               $label,
               $itemtype,
               $e->getMessage()
            ) . "\n");
         }
      }
      return $merged;
   }
   // ========================================
   // TIMELINE ANSWER ACTIONS (ações na barra da timeline do chamado)
   // ========================================
   //
   // O core coleta as ações em CommonITILObject::getTimelineItemtypes() iterando
   // $PLUGIN_HOOKS['timeline_answer_actions'] e faz array_merge do retorno de cada
   // PLUGIN. Como o slot é único por plugin ('nextool'), dois módulos que queiram
   // um botão na timeline precisam de um ponto central -- é este registry.
   //
   // Difere dos demais slots: o payload é ['item' => CommonITILObject] e o retorno
   // é a LISTA DE AÇÕES. Por isso NÃO usa installHook(), cujo encadeamento de hook
   // de valor passaria o RETORNO do dispatcher como payload do legado; o instalador
   // abaixo chama os dois com o payload ORIGINAL e MESCLA os retornos.

   /** @var callable[] timelineActions[] = provider */
   private static $timelineActions = [];

   /**
    * Registra um provider de ações da timeline (chamado no onInit() do módulo).
    *
    * @param callable $provider fn(array $options): array - recebe ['item' => CommonITILObject]
    *                           e devolve [actionKey => definição] (ver Hooks::TIMELINE_ANSWER_ACTIONS)
    */
   public static function registerTimelineActions(callable $provider): void {
      self::$timelineActions[] = $provider;
   }

   /**
    * Despacha a coleta e mescla o retorno de todos os providers registrados.
    *
    * @param array $options Payload do core: ['item' => CommonITILObject]
    * @return array [actionKey => definição] - vazio se não houver provider
    */
   public static function dispatchTimelineActions(array $options): array {
      $actions = [];
      foreach (self::$timelineActions as $provider) {
         try {
            $ret = call_user_func($provider, $options);
            if (is_array($ret)) {
               $actions = array_merge($actions, $ret);
            }
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] timeline_answer_actions: %s',
               $e->getMessage()
            ) . "\n");
         }
      }
      return $actions;
   }

   /**
    * Ocupa $PLUGIN_HOOKS['timeline_answer_actions']['nextool'] de forma MERGE-AWARE.
    * Chamado pelo setup.php DEPOIS do loadActiveModules.
    *
    * Módulo em versão antiga que atribuiu o callback direto no slot durante o
    * onInit() continua sendo chamado -- com o payload ORIGINAL -- e o retorno dele
    * é mesclado ao do dispatcher. Sem isso, o botão do módulo antigo sumiria da
    * timeline na janela base-nova + módulo-velho do parque instalado.
    *
    * @param array $PLUGIN_HOOKS por referência (global do GLPI)
    */
   public static function installTimelineActionsHook(array &$PLUGIN_HOOKS): void {
      $dispatcher = [self::class, 'dispatchTimelineActions'];
      $existing   = $PLUGIN_HOOKS['timeline_answer_actions']['nextool'] ?? null;

      $isOwn = is_array($existing)
         && (($existing[0] ?? null) === self::class || ($existing[0] ?? null) === 'PluginNextoolHookDispatcher');

      if ($existing === null || $existing === $dispatcher || $isOwn) {
         $PLUGIN_HOOKS['timeline_answer_actions']['nextool'] = $dispatcher;
         return;
      }

      // Slot ocupado por callback de módulo antigo: chama os dois com o MESMO
      // payload e mescla (o core espera uma lista de ações, não um encadeamento).
      $PLUGIN_HOOKS['timeline_answer_actions']['nextool'] = static function ($options) use ($dispatcher, $existing): array {
         $options = is_array($options) ? $options : [];
         $actions = (array) call_user_func($dispatcher, $options);
         if (is_callable($existing)) {
            try {
               $legacy = call_user_func($existing, $options);
               if (is_array($legacy)) {
                  $actions = array_merge($actions, $legacy);
               }
            } catch (Throwable $e) {
               self::recordModuleFailure($e);
               Toolbox::logInFile('plugin_nextool', sprintf(
                  '[HookDispatcher] timeline_answer_actions (legado): %s',
                  $e->getMessage()
               ) . "\n");
            }
         }
         return $actions;
      };
   }

   // ========================================
   // TIMELINE ITEMS (itens próprios na timeline do chamado) -- nextool-dev#268
   // ========================================
   //
   // O core chama o hook com ['item' => CommonITILObject, 'timeline' => &array] e IGNORA o
   // retorno: cada callback acrescenta entradas no array, que chega por referência dentro do
   // payload. O slot é único por plugin ('nextool'); este registry deixa vários módulos
   // contribuírem. GLPI 11: `timeline_items`. GLPI 10: `show_in_timeline` -- o 11 ainda o
   // chama, obsoleto e com aviso, por isso o instalador usa só um dos dois.
   //
   // Entrada: ['type' => itemtype resolvível por getItemForItemtype (ou 'object' => instância),
   //           'item' => ['id', 'date' ou 'date_creation', 'users_id', 'content',
   //                      'is_content_safe', 'can_edit', 'timeline_position', ...],
   //           'object' => ?CommonDBTM]. Renderização: HTML pronto (content + is_content_safe,
   // como o core faz com o ITILReminder) ou template próprio declarado via
   // timeline_answer_actions (registerTimelineActions). Vale nas duas interfaces: o provider
   // decide o que mostra no autoatendimento.

   /** @var callable[] timelineItems[] = provider */
   private static $timelineItems = [];

   /**
    * Registra um provider de itens da timeline (chamado no onInit() do módulo).
    *
    * @param callable $provider fn(array $params): void - recebe ['item' => CommonITILObject,
    *                           'timeline' => &array] e ACRESCENTA entradas em $params['timeline']
    */
   public static function registerTimelineItems(callable $provider): void {
      self::$timelineItems[] = $provider;
   }

   /** Hook de itens da timeline do major em execução: timeline_items (11) ou show_in_timeline (10). */
   public static function timelineItemsHookName(): string {
      return defined('Glpi\Plugin\Hooks::TIMELINE_ITEMS') ? 'timeline_items' : 'show_in_timeline';
   }

   /**
    * Despacha para os providers. A timeline vem por REFERÊNCIA em $params['timeline'] (a
    * cópia do array mantém a referência): cada provider acrescenta nela. A falha de um
    * provider vai para o log e não impede os demais.
    *
    * @param array $params Payload do core: ['item' => CommonITILObject, 'timeline' => &array]
    */
   public static function dispatchTimelineItems(array $params): void {
      foreach (self::$timelineItems as $i => $provider) {
         $before = is_array($params['timeline'] ?? null) ? array_fill_keys(array_keys($params['timeline']), true) : null;
         try {
            call_user_func($provider, $params);
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] timeline_items: %s',
               $e->getMessage()
            ) . "\n");
         }
         if ($before !== null && is_array($params['timeline'] ?? null)) {
            self::dropInvalidTimelineEntries($params['timeline'], $before, 'provider ' . $i);
         }
      }
   }

   /**
    * Tira da timeline as entradas NOVAS que derrubariam o core. A ordenação da timeline
    * (CommonITILObject::getTimelineItems, nos dois majors) usa item.date_creation ou
    * item.date e, no empate, SUBTRAI item.id: id que não é número vira TypeError e a página
    * inteira do chamado deixa de abrir. A entrada ruim sai com log; o resto da timeline fica.
    *
    * @param array  $timeline a timeline do core (por referência)
    * @param array  $before   chaves que já existiam antes do provider
    * @param string $origin   quem acrescentou (para o log)
    */
   private static function dropInvalidTimelineEntries(array &$timeline, array $before, string $origin): void {
      foreach (array_diff_key($timeline, $before) as $key => $entry) {
         $item = is_array($entry) && is_array($entry['item'] ?? null) ? $entry['item'] : null;
         $date = $item !== null ? ($item['date_creation'] ?? $item['date'] ?? null) : null;
         $id   = $item['id'] ?? null;
         if ($item !== null && is_string($date) && $date !== '' && (is_int($id) || (is_string($id) && is_numeric($id)))) {
            continue;
         }
         unset($timeline[$key]);
         Toolbox::logInFile('plugin_nextool', sprintf(
            '[HookDispatcher] timeline_items: entrada "%s" descartada (%s): precisa de item.id numérico e de item.date ou item.date_creation',
            (string) $key,
            $origin
         ) . "\n");
      }
   }

   /**
    * Ocupa o slot de itens da timeline do plugin, MERGE-AWARE. Chamado pelo setup.php
    * DEPOIS do loadActiveModules.
    *
    * - Nenhum provider registrado: não ocupa o slot (custo zero na timeline).
    * - Módulo em versão antiga que atribuiu o callback direto no slot durante o onInit()
    *   continua sendo chamado, com o MESMO payload (a mesma timeline por referência),
    *   junto com os providers. Sem isso, o item do módulo antigo sumiria na janela
    *   base-nova + módulo-velho do parque instalado.
    *
    * @param array $PLUGIN_HOOKS por referência (global do GLPI)
    */
   public static function installTimelineItemsHook(array &$PLUGIN_HOOKS): void {
      $hook       = self::timelineItemsHookName();
      $dispatcher = [self::class, 'dispatchTimelineItems'];
      $existing   = $PLUGIN_HOOKS[$hook]['nextool'] ?? null;

      $isOwn = is_array($existing)
         && (($existing[0] ?? null) === self::class || ($existing[0] ?? null) === 'PluginNextoolHookDispatcher');

      if (self::$timelineItems === []) {
         return;
      }
      if ($existing === null || $isOwn) {
         $PLUGIN_HOOKS[$hook]['nextool'] = $dispatcher;
         return;
      }

      $PLUGIN_HOOKS[$hook]['nextool'] = static function ($params) use ($dispatcher, $existing): void {
         $params = is_array($params) ? $params : [];
         call_user_func($dispatcher, $params);
         if (is_callable($existing)) {
            $before = is_array($params['timeline'] ?? null) ? array_fill_keys(array_keys($params['timeline']), true) : null;
            try {
               call_user_func($existing, $params);
            } catch (Throwable $e) {
               self::recordModuleFailure($e);
               Toolbox::logInFile('plugin_nextool', sprintf(
                  '[HookDispatcher] timeline_items (legado): %s',
                  $e->getMessage()
               ) . "\n");
            }
            if ($before !== null && is_array($params['timeline'] ?? null)) {
               self::dropInvalidTimelineEntries($params['timeline'], $before, 'legado');
            }
         }
      };
   }

   // ========================================
   // TELA DE LOGIN (display_login): vários módulos no mesmo slot
   // ========================================
   //
   // O core chama UM callable por plugin, sem argumentos, de dentro do template de login
   // (`call_plugin_hook` do Twig descarta o retorno): o contrato é ECOAR. O slot
   // `$PLUGIN_HOOKS['display_login']['nextool']` é único por plugin, e ocupar o slot vazio já
   // muda o layout do login (o core decide o painel da direita pela contagem de plugins no
   // slot), por isso o instalador só o ocupa quando algum módulo registrou. Ordem por
   // prioridade explícita (menor roda antes; empate = ordem de registro): branding 10
   // (CSS/JS da tela), botões de login de módulos (ex.: SSO) 100. Cada callback roda no
   // próprio buffer de saída: falha no meio descarta a saída parcial (sem <style>/<script>
   // aberto na tela) e os demais seguem.

   /** @var array<int, array{cb: callable, prio: int}> */
   private static $displayLogin = [];

   /** @var Closure|null closure de encadeamento (slot legado + dispatcher), para idempotência */
   private static $displayLoginChain = null;

   /**
    * Registra um callback da tela de login (chamado no onInit() do módulo).
    *
    * @param callable $callback fn(): void -- ECOA o HTML/CSS/JS; o retorno é ignorado
    * @param int      $priority menor roda antes (branding 10; botões de login 100)
    */
   public static function registerDisplayLogin(callable $callback, int $priority = 100): void {
      self::$displayLogin[] = ['cb' => $callback, 'prio' => $priority];
   }

   /**
    * Despacha para os callbacks em ordem de prioridade, cada um no próprio buffer de saída.
    * A falha de um callback descarta só a saída dele, vai para o log e não impede os demais.
    */
   public static function dispatchDisplayLogin(): void {
      $entries = self::$displayLogin;
      usort($entries, static fn(array $a, array $b): int => $a['prio'] <=> $b['prio']);
      foreach ($entries as $entry) {
         self::runEchoingCallback($entry['cb'], 'display_login');
      }
   }

   /**
    * Falha de hook de módulo -> painel de diagnóstico do módulo (`module_error`, motivo `hook`).
    * O hook segue engolindo a falha como antes (o GLPI não cai); isto só a torna visível. O módulo
    * dono sai do trace da exceção; falha fora de código de módulo não é gravada.
    */
   private static function recordModuleFailure(Throwable $e): void {
      require_once __DIR__ . '/moduleerror.class.php';
      PluginNextoolModuleError::recordCaught($e, 'hook');
   }

   /**
    * Executa um callback que ECOA, isolado num buffer de saída: só o que ele produziu por
    * inteiro chega ao chamador; em exceção, a saída parcial é descartada e o nível de buffer
    * volta ao que era (nunca `ob_end_clean()` cego: o chamador pode estar dentro do Twig).
    */
   private static function runEchoingCallback(callable $callback, string $label): void {
      $level = ob_get_level();
      ob_start();
      try {
         call_user_func($callback);
         // Buffers que o callback abriu e não fechou: esvazia para dentro do nosso.
         while (ob_get_level() > $level + 1) {
            ob_end_flush();
         }
         if (ob_get_level() === $level + 1) {
            echo ob_get_clean();
         }
      } catch (Throwable $e) {
         self::recordModuleFailure($e);
         while (ob_get_level() > $level) {
            ob_end_clean();
         }
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[HookDispatcher] %s: %s\n",
            $label,
            $e->getMessage()
         ));
      }
   }

   /**
    * Ocupa o slot `display_login` do plugin com o dispatcher -- SÓ se algum módulo registrou.
    * Slot já ocupado por módulo antigo que gravou direto (branding <= 1.7.0): LEGADO PRIMEIRO,
    * dispatcher depois -- o inverso do installHook(), porque a saída legada é o CSS/JS do
    * branding e tem de vir antes dos botões de login dos módulos registrados aqui. Idempotente.
    *
    * @param array $PLUGIN_HOOKS por referência (global do GLPI)
    */
   public static function installDisplayLoginHook(array &$PLUGIN_HOOKS): void {
      if (self::$displayLogin === []) {
         return;
      }
      $dispatcher = [self::class, 'dispatchDisplayLogin'];
      $existing   = $PLUGIN_HOOKS['display_login']['nextool'] ?? null;

      $isOwn = is_array($existing)
         && (($existing[0] ?? null) === self::class || ($existing[0] ?? null) === 'PluginNextoolHookDispatcher');
      if ($existing === null || $isOwn) {
         $PLUGIN_HOOKS['display_login']['nextool'] = $dispatcher;
         return;
      }
      if (self::$displayLoginChain !== null && $existing === self::$displayLoginChain) {
         return; // já encadeado nesta request
      }

      self::$displayLoginChain = static function () use ($dispatcher, $existing): void {
         if (is_callable($existing)) {
            self::runEchoingCallback($existing, 'display_login (legado)');
         }
         call_user_func($dispatcher);
      };
      $PLUGIN_HOOKS['display_login']['nextool'] = self::$displayLoginChain;
   }

   // ========================================
   // NOTIFICAÇÕES NATIVAS (eventos, destinatários e tags de um alvo do core)
   // ========================================
   //
   // O core chama quatro hooks por CLASSE do alvo (ex.: NotificationTargetTicket), sempre
   // com o próprio NotificationTarget como payload, e ignora o retorno:
   //  - item_get_events: acrescentar em $target->events (tela de Notificações e raise);
   //  - item_add_targets: $target->addTarget(...) (opções da aba Destinatários; o evento
   //    da notificação está em $target->raiseevent);
   //  - item_action_targets: para cada destinatário configurado ($target->data traz type e
   //    items_id), $target->addToRecipientsList(...) ou os helpers do alvo;
   //  - item_get_datas: tags em $target->data, já no idioma do destinatário (o core troca o
   //    idioma antes; o domínio de tradução do módulo precisa ser recarregado pelo provider).
   // O slot é único por plugin ('nextool') e por classe; este registry deixa vários módulos
   // contribuírem com eventos na mesma classe.

   /** Hooks de notificação do core => fase passada ao provider. */
   private const NOTIFICATION_HOOKS = [
      'item_get_events'     => 'events',
      'item_add_targets'    => 'add_targets',
      'item_action_targets' => 'action_targets',
      'item_get_datas'      => 'data',
   ];

   /** @var array<string, callable[]> notificationProviders[classe do alvo] = [provider, ...] */
   private static $notificationProviders = [];

   /**
    * Registra um provider de notificação (chamado no onInit() do módulo).
    *
    * @param string   $targetClass Ex.: 'NotificationTargetTicket'
    * @param callable $provider    fn(string $phase, NotificationTarget $target): void, com
    *                              $phase em 'events', 'add_targets', 'action_targets', 'data'
    */
   public static function registerNotificationProvider(string $targetClass, callable $provider): void {
      self::$notificationProviders[$targetClass][] = $provider;
   }

   public static function dispatchNotificationEvents($target): void        { self::dispatchNotificationPhase('events', $target); }
   public static function dispatchNotificationAddTargets($target): void    { self::dispatchNotificationPhase('add_targets', $target); }
   public static function dispatchNotificationActionTargets($target): void { self::dispatchNotificationPhase('action_targets', $target); }
   public static function dispatchNotificationData($target): void          { self::dispatchNotificationPhase('data', $target); }

   /** A falha de um provider vai para o log e não impede os demais nem o envio. */
   private static function dispatchNotificationPhase(string $phase, $target): void {
      if (!($target instanceof NotificationTarget)) {
         return;
      }
      foreach (self::$notificationProviders[get_class($target)] ?? [] as $provider) {
         try {
            call_user_func($provider, $phase, $target);
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] notificação %s (%s): %s',
               $phase,
               get_class($target),
               $e->getMessage()
            ) . "\n");
         }
      }
   }

   /**
    * Ocupa os slots de notificação das classes com provider, MERGE-AWARE. Chamado pelo
    * setup.php DEPOIS do loadActiveModules; sem provider, não ocupa nada.
    *
    * Módulo em versão antiga que atribuiu o callback direto no slot continua sendo chamado,
    * com o mesmo alvo, depois dos providers.
    *
    * @param array $PLUGIN_HOOKS por referência (global do GLPI)
    */
   public static function installNotificationHooks(array &$PLUGIN_HOOKS): void {
      $methods = [
         'events'         => 'dispatchNotificationEvents',
         'add_targets'    => 'dispatchNotificationAddTargets',
         'action_targets' => 'dispatchNotificationActionTargets',
         'data'           => 'dispatchNotificationData',
      ];
      foreach (array_keys(self::$notificationProviders) as $class) {
         foreach (self::NOTIFICATION_HOOKS as $hook => $phase) {
            $dispatcher = [self::class, $methods[$phase]];
            $existing   = $PLUGIN_HOOKS[$hook]['nextool'][$class] ?? null;
            $isOwn = is_array($existing)
               && (($existing[0] ?? null) === self::class || ($existing[0] ?? null) === 'PluginNextoolHookDispatcher');
            if ($existing === null || $isOwn) {
               $PLUGIN_HOOKS[$hook]['nextool'][$class] = $dispatcher;
               continue;
            }
            $PLUGIN_HOOKS[$hook]['nextool'][$class] = static function ($target) use ($dispatcher, $existing, $hook): void {
               call_user_func($dispatcher, $target);
               if (is_callable($existing)) {
                  try {
                     call_user_func($existing, $target);
                  } catch (Throwable $e) {
                     self::recordModuleFailure($e);
                     Toolbox::logInFile('plugin_nextool', sprintf('[HookDispatcher] %s (legado): %s', $hook, $e->getMessage()) . "\n");
                  }
               }
            };
         }
      }
   }

   // ========================================
   // POST ITEM FORM (modificar formulários nativos - ex.: dropdown de técnico)
   // ========================================

   /** @var array<string, array[]> postItemForm[itemType] = [ callback, ... ] */
   private static $postItemForm = [];

   /**
    * Registra callback para post_item_form (chamado após render do formulário
    * nativo de um itemtype - permite injetar JS/campos, ex.: filtrar dropdown).
    *
    * @param string $itemType Ex.: 'TicketTask'
    * @param array  $callback [className, methodName] - recebe array $params do GLPI
    */
   public static function registerPostItemForm(string $itemType, array $callback): void {
      if (!isset(self::$postItemForm[$itemType])) {
         self::$postItemForm[$itemType] = [];
      }
      self::$postItemForm[$itemType][] = $callback;
   }

   /**
    * Adaptador chamado diretamente pelo hook `post_item_form` do GLPI (registrado
    * em setup.php). Resolve o item do payload e delega aos callbacks do itemtype.
    */
   public static function dispatchPostItemFormHook(array $params): void {
      $item = $params['item'] ?? null;
      if (!($item instanceof CommonGLPI)) {
         return;
      }
      foreach (self::$postItemForm[$item::getType()] ?? [] as $cb) {
         try {
            call_user_func($cb, $params);
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] post_item_form %s: %s',
               $item::getType(),
               $e->getMessage()
            ) . "\n");
         }
      }
   }

   // ========================================
   // PRE ITIL INFO SECTION (topo do painel lateral de chamado/problema/mudança)
   // ========================================

   /** @var array<string, array[]> preItilInfoSection[itemType] = [ callback, ... ] */
   private static $preItilInfoSection = [];

   /**
    * Registra callback para `pre_itil_info_section` (GLPI 11): o core o dispara no
    * topo do painel lateral do objeto ITIL, ANTES da seção principal de campos. Lugar
    * para faixa de estado (ex.: "fluxo de aprovação em andamento") que não pode cair no
    * meio da lista de campos -- o `post_item_form` é disputado por outros plugins
    * (Fields) e a ordem entre eles não é controlável. No GLPI 10 o hook não existe e o
    * callback simplesmente não roda.
    *
    * @param string $itemType Ex.: 'Ticket'
    * @param array  $callback [className, methodName] - recebe array $params do GLPI
    */
   public static function registerPreItilInfoSection(string $itemType, array $callback): void {
      if (!isset(self::$preItilInfoSection[$itemType])) {
         self::$preItilInfoSection[$itemType] = [];
      }
      self::$preItilInfoSection[$itemType][] = $callback;
   }

   /**
    * Adaptador chamado pelo hook `pre_itil_info_section` do GLPI (registrado em
    * setup.php). Resolve o item do payload e delega aos callbacks do itemtype.
    */
   public static function dispatchPreItilInfoSectionHook(array $params): void {
      $item = $params['item'] ?? null;
      if (!($item instanceof CommonGLPI)) {
         return;
      }
      foreach (self::$preItilInfoSection[$item::getType()] ?? [] as $cb) {
         try {
            call_user_func($cb, $params);
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] pre_itil_info_section %s: %s',
               $item::getType(),
               $e->getMessage()
            ) . "\n");
         }
      }
   }

   // ========================================
   // SEARCH OPTIONS (colunas extras em itemtypes nativos)
   // ========================================
   //
   // O GLPI resolve search options de plugin como a função global
   // plugin_nextool_getAddSearchOptions($itemtype) (ver hook.php). Módulos que
   // queiram adicionar colunas de busca a itemtypes nativos registram um provider
   // aqui no onInit(). ATENÇÃO: IDs de search option devem ser únicos por
   // itemtype entre TODOS os módulos (usar faixas altas e documentar no módulo).

   /** @var array<string, callable[]> searchOptions[itemType] = [ provider, ... ] */
   private static $searchOptions = [];

   /**
    * Registra provider de search options para um itemtype nativo.
    *
    * @param string   $itemType Ex.: 'TicketTask'
    * @param callable $provider fn(): array - devolve [id => definição de search option]
    */
   public static function registerSearchOptions(string $itemType, callable $provider): void {
      if (!isset(self::$searchOptions[$itemType])) {
         self::$searchOptions[$itemType] = [];
      }
      self::$searchOptions[$itemType][] = $provider;
   }

   /**
    * Mescla as search options de todos os providers do itemtype.
    * Chamado por plugin_nextool_getAddSearchOptions() (hook.php).
    *
    * @return array vazio se não houver provider (fast-path para todo itemtype)
    */
   public static function dispatchGetAddSearchOptions(string $itemType): array {
      if (empty(self::$searchOptions[$itemType])) {
         return [];
      }
      $options = [];
      foreach (self::$searchOptions[$itemType] as $provider) {
         try {
            $ret = call_user_func($provider);
            if (is_array($ret)) {
               $options += $ret;
            }
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] getAddSearchOptions %s: %s',
               $itemType,
               $e->getMessage()
            ) . "\n");
         }
      }
      return $options;
   }

   /**
    * Listas dos módulos para a tela "Configurar > Listas suspensas" (plugin_nextool_getDropdown, hook.php).
    * Pull a cada chamada (sem registro no onInit): só módulos instalados e ativos, só classes que existem e
    * estendem CommonDropdown. Falha de um módulo não derruba a tela.
    *
    * @return array<string,string> [itemtype => "Módulo - rótulo"], em ordem de rótulo
    */
   public static function dispatchGetDropdown(): array {
      global $DB;
      if (!$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         return [];
      }
      require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
      $manager = PluginNextoolModuleManager::getInstance();
      $out = [];
      foreach ($DB->request([
         'SELECT' => ['module_key'],
         'FROM'   => 'glpi_plugin_nextool_main_modules',
         'WHERE'  => ['is_enabled' => 1, 'is_installed' => 1],
      ]) as $row) {
         $moduleKey = (string) $row['module_key'];
         try {
            $module = $manager->getModule($moduleKey);
            if ($module === null || !method_exists($module, 'getDropdownClasses')) {
               continue;
            }
            foreach ((array) $module->getDropdownClasses() as $itemtype => $label) {
               if (!is_string($itemtype) || !class_exists($itemtype) || !is_subclass_of($itemtype, 'CommonDropdown')) {
                  continue;
               }
               $out[$itemtype] = sprintf('%s - %s', (string) $module->getName(), (string) $label);
            }
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf('[HookDispatcher] getDropdown %s: %s', $moduleKey, $e->getMessage()) . "\n");
         }
      }
      asort($out, SORT_NATURAL | SORT_FLAG_CASE);
      return $out;
   }

   // NOTA: render de search options 'specific' (giveItem) NÃO fica aqui - já
   // existe ponto de extensão via PluginNextoolHookProviderInterface::giveItem()
   // (módulo declara getHookProviders(); ver hookprovidersdispatcher.class.php).

   // ==========================================================================
   // NOTIFICAÇÕES ENTRE MÓDULOS (publish/sink)
   // ==========================================================================
   // Um módulo PUBLICA um evento; outro módulo (hoje o smartnotify) o CONSOME.
   // O emissor não conhece o consumidor, não conhece o schema dele e não quebra
   // quando ele não está instalado.
   //
   // Por que PUSH e não PULL: o sino do smartnotify roda em polling por usuário
   // logado. Abrir esse caminho quente para N provedores de terceiros faria cada
   // ciclo pagar o custo de todos os módulos instalados. Aqui o emissor publica
   // uma vez, o consumidor persiste, e a leitura é uma query só.
   //
   // AUDIÊNCIA, NÃO DESTINATÁRIOS: o emissor declara uma audiência LÓGICA
   // (ex.: 'module_admins') e a resolução acontece na LEITURA, dentro da sessão
   // de quem abre o sino. Sem isso, quem emite em cron (sem sessão) não teria
   // como resolver destinatário, e cada evento viraria N linhas no banco - além
   // de criar uma ACL paralela ao modelo de permissões do plugin.

   /** Teto do buffer de publicações feitas antes de existir um sink. */
   private const NOTIFICATION_BUFFER_MAX = 200;

   /** @var array<string, array> sources[sourceKey] = meta declarada pelo módulo */
   private static $notificationSources = [];

   /** @var callable[] sinks registrados (na prática, um: o smartnotify) */
   private static $notificationSinks = [];

   /** @var array[] publicações feitas antes de o sink existir */
   private static $notificationBuffer = [];

   /**
    * Declara uma fonte de notificação (metadado puro, sem efeito colateral).
    * O consumidor usa isto para montar a tela de configuração e as preferências
    * por usuário - por isso a declaração acontece no onInit() do módulo, mesmo
    * que nenhum evento seja publicado naquele request.
    *
    * @param string $sourceKey formato '<modulo>.<evento>', ex.: 'glpisync.sync_failed'
    * @param array  $meta      label, description, icon, color, severity,
    *                          default_enabled, dedup_window (segundos)
    */
   /**
    * Suporte a rotulos LAZY em registerNotificationSource(): 'label'/'description'
    * podem vir como ['msgid', 'dominio'] e so sao traduzidos em
    * getNotificationSources() (consumidor), nunca no onInit() do emissor --
    * __() a cada boot e custo por request (nextool-dev#249). Modulos detectam
    * com defined('PluginNextoolHookDispatcher::LAZY_LABELS') e continuam
    * compativeis com bases antigas passando string.
    */
   public const LAZY_LABELS = 1;

   private static function resolveSourceText($value, string $fallback): string {
      if (is_array($value)) {
         $msgid  = (string)($value[0] ?? '');
         $domain = (string)($value[1] ?? 'nextool');
         return $msgid === '' ? $fallback : __($msgid, $domain);
      }
      $str = (string)$value;
      return $str === '' ? $fallback : $str;
   }

   public static function registerNotificationSource(string $sourceKey, array $meta): void {
      if (!preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $sourceKey)) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            '[HookDispatcher] notification source ignorada - chave inválida "%s" (esperado <modulo>.<evento>)',
            $sourceKey
         ) . "\n");
         return;
      }
      $module = substr($sourceKey, 0, (int)strpos($sourceKey, '.'));

      // Bit que o usuário precisa ter NO MÓDULO EMISSOR para receber este aviso.
      // A permissão vive no direito do emissor (`plugin_nextool_module_<module>`),
      // NUNCA no módulo de notificações: centralizar lá significaria um bit por
      // módulo emissor num único direito, e `rights` é int(11) = 22 colunas no
      // total. Com 30+ módulos publicando, o orçamento estoura -- e o módulo de
      // notificações passaria a hospedar permissões que não são dele.
      $scope = (string)($meta['required_scope'] ?? 'use');
      if (!in_array($scope, ['use', 'admin'], true)) {
         $scope = 'use';
      }

      self::$notificationSources[$sourceKey] = [
         'key'             => $sourceKey,
         'module'          => $module,
         // string (traduzida pelo emissor) OU ['msgid','dominio'] (lazy; resolvido no getter)
         'label'           => $meta['label'] ?? $sourceKey,
         'description'     => $meta['description'] ?? '',
         'icon'            => (string)($meta['icon'] ?? 'ti ti-bell'),
         'color'           => (string)($meta['color'] ?? 'secondary'),
         'severity'        => (string)($meta['severity'] ?? 'info'),
         'default_enabled' => !empty($meta['mandatory']) || !isset($meta['default_enabled']) || (bool)$meta['default_enabled'],
         'dedup_window'    => max(0, (int)($meta['dedup_window'] ?? 0)),
         'required_bit'    => max(0, (int)($meta['required_bit'] ?? 0)),
         'required_scope'  => $scope,
         // Obrigatória: o consumidor não deixa o administrador nem o usuário desligar (avisos de falha
         // que param o produto, ex.: rotinas do NexTool paradas). A audiência continua valendo.
         'mandatory'       => !empty($meta['mandatory']),
      ];
   }

   /**
    * Fontes declaradas por todos os módulos ativos. Consumido pelo sink para
    * montar configuração e preferências.
    */
   public static function getNotificationSources(): array {
      $out = [];
      foreach (self::$notificationSources as $key => $meta) {
         $meta['label']       = self::resolveSourceText($meta['label'] ?? null, $key);
         $meta['description'] = self::resolveSourceText($meta['description'] ?? null, '');
         $out[$key] = $meta;
      }
      return $out;
   }

   /**
    * Registra o consumidor. Ao registrar, DRENA o buffer: um módulo que publicou
    * durante o próprio onInit() não pode perder o evento só porque carregou antes
    * do consumidor - a ordem de boot dos módulos é alfabética e não é contrato.
    *
    * @param callable $sink fn(array $notification): void
    */
   public static function registerNotificationSink(callable $sink): void {
      self::$notificationSinks[] = $sink;

      if (!empty(self::$notificationBuffer)) {
         $pending = self::$notificationBuffer;
         self::$notificationBuffer = [];
         foreach ($pending as $notification) {
            self::deliverNotification($notification);
         }
      }
   }

   /**
    * Publica um evento. Sem sink registrado, guarda no buffer (limitado) e o
    * request termina sem efeito nenhum - publicar NUNCA pode quebrar o emissor.
    *
    * @return int quantidade de sinks que receberam (0 = ninguém consumiu ainda)
    */
   public static function dispatchNotification(array $payload): int {
      $notification = self::normalizeNotification($payload);
      if ($notification === null) {
         return 0;
      }

      if (empty(self::$notificationSinks)) {
         if (count(self::$notificationBuffer) < self::NOTIFICATION_BUFFER_MAX) {
            self::$notificationBuffer[] = $notification;
         }
         return 0;
      }

      return self::deliverNotification($notification);
   }

   /**
    * Publica EM NOME DE UM MÓDULO -- o que cada `Notifier::publish()` de módulo
    * copiava linha a linha (digitalsignature, glpisync, whatsappbot; audit-deep
    * 2026-09-06, nextool-dev#256): audiência default = quem administra o módulo
    * emissor (derivado do `source_key`, `<modulo>.<evento>`), e try/catch que
    * registra no log DO MÓDULO e nunca propaga -- publicar não pode derrubar a
    * operação de quem publicou. O default de audiência é regra do CANAL; por
    * isso mora aqui e não em cada emissor.
    *
    * @since 6.16.0
    * @return int sinks que receberam (0 também quando o payload foi descartado ou estourou)
    */
   public static function publishNotification(array $payload): int {
      $sourceKey = trim((string)($payload['source_key'] ?? ''));
      $module    = strpos($sourceKey, '.') !== false
         ? substr($sourceKey, 0, (int)strpos($sourceKey, '.'))
         : $sourceKey;
      try {
         if (empty($payload['audience']) || !is_array($payload['audience'])) {
            $payload['audience'] = ['type' => 'module_admins', 'module' => $module];
         }
         return self::dispatchNotification($payload);
      } catch (Throwable $e) {
         self::recordModuleFailure($e);
         Toolbox::logInFile(
            $module !== '' ? 'plugin_nextool_' . $module : 'plugin_nextool',
            sprintf("[NOTIFIER] Falha ao publicar \"%s\": %s\n", $sourceKey !== '' ? $sourceKey : '?', $e->getMessage())
         );
         return 0;
      }
   }

   /**
    * Recolhe avisos já entregues ao sino (nextool-dev#239): expira, no consumidor, os
    * eventos das `dedup_keys` informadas -- sem publicar nada visível.
    *
    * Mecânica: o contrato do canal já tem `resolves` (smartnotify 3.2.0, 2026-08-10) e o
    * consumidor o aplica ANTES do gate por fonte. Então um evento portador na fonte reservada
    * `nextool.retract`, declarada com `default_enabled=false`, expira os alvos e é descartado
    * no gate -- nada entra no feed. A fonte é declarada aqui, sob demanda, para não aparecer
    * na tela de preferências (registro é por request). Consumidor sem `resolves` ignora
    * (no-op); sem sink registrado, nada a recolher.
    *
    * @param string[] $dedupKeys chaves dos avisos a recolher (ex.: 'nextool.server_alert:12')
    * @return int sinks que receberam o portador
    */
   public static function retractNotification(array $dedupKeys): int {
      $keys = [];
      foreach ($dedupKeys as $key) {
         if (is_string($key) && trim($key) !== '') {
            $keys[] = substr(trim($key), 0, 191);
         }
      }
      if ($keys === [] || empty(self::$notificationSinks)) {
         return 0;
      }
      if (!isset(self::$notificationSources['nextool.retract'])) {
         self::registerNotificationSource('nextool.retract', [
            'label'           => 'Recolhimento de avisos (interno)',
            'description'     => 'Portador técnico que expira avisos já entregues; nunca aparece no sino.',
            'icon'            => 'ti ti-eraser',
            'severity'        => 'info',
            'default_enabled' => false,
            'dedup_window'    => 0,
         ]);
      }
      $delivered = 0;
      foreach (array_chunk(array_values(array_unique($keys)), 10) as $chunk) {
         $delivered += self::dispatchNotification([
            'source_key' => 'nextool.retract',
            'title'      => 'retract',
            'message'    => '',
            'resolves'   => $chunk,
            'audience'   => ['type' => 'base_admins'],
            'dedup_key'  => 'nextool.retract:' . md5(implode('|', $chunk)),
         ]);
      }
      return $delivered;
   }

   /**
    * Entrega a todos os sinks. Sink que estoura é registrado e ignorado: falha
    * do consumidor não pode derrubar a operação de quem publicou.
    */
   private static function deliverNotification(array $notification): int {
      $delivered = 0;
      foreach (self::$notificationSinks as $sink) {
         try {
            call_user_func($sink, $notification);
            $delivered++;
         } catch (Throwable $e) {
            self::recordModuleFailure($e);
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[HookDispatcher] notification sink falhou (%s): %s',
               $notification['source_key'],
               $e->getMessage()
            ) . "\n");
         }
      }
      return $delivered;
   }

   /**
    * Valida e completa o payload. Devolve null quando o evento é inutilizável
    * (sem chave ou sem título) - descartar cedo evita lixo no feed do consumidor.
    */
   private static function normalizeNotification(array $payload): ?array {
      $sourceKey = trim((string)($payload['source_key'] ?? ''));
      $title     = trim((string)($payload['title'] ?? ''));
      if ($sourceKey === '' || $title === '') {
         return null;
      }

      $meta   = self::$notificationSources[$sourceKey] ?? [];
      $module = $meta['module'] ?? (strpos($sourceKey, '.') !== false
         ? substr($sourceKey, 0, (int)strpos($sourceKey, '.'))
         : $sourceKey);

      // Audiência LÓGICA - resolvida na leitura, na sessão do leitor.
      // module_admins (default): quem administra o módulo emissor.
      $audience = $payload['audience'] ?? [];
      if (!is_array($audience) || empty($audience['type'])) {
         $audience = ['type' => 'module_admins'];
      }
      if (empty($audience['module'])) {
         $audience['module'] = $module;
      }

      $severity = (string)($payload['severity'] ?? $meta['severity'] ?? 'info');
      if (!in_array($severity, ['info', 'success', 'warning', 'critical'], true)) {
         $severity = 'info';
      }

      // 'resolves' (2026-08-10): dedup_keys de avisos que ESTE evento encerra --
      // um "resolvido" verde expira os vermelhos correspondentes no consumidor.
      // Saneado a lista curta de strings; consumidor antigo simplesmente ignora.
      $resolves = [];
      foreach ((array)($payload['resolves'] ?? []) as $chave) {
         if (is_string($chave) && trim($chave) !== '') {
            $resolves[] = substr(trim($chave), 0, 191);
         }
         if (count($resolves) >= 10) {
            break;
         }
      }

      // 'on_duplicate' (2026-08-10): comportamento na janela de dedup.
      //   increment (default) - só conta a repetição (texto congela na 1ª ocorrência);
      //   refresh            - aviso VIVO: atualiza título/mensagem/url além de contar
      //                        (ex.: "fila com 500 pendentes" -> 300 -> 100).
      $onDuplicate = (string)($payload['on_duplicate'] ?? 'increment');
      if (!in_array($onDuplicate, ['increment', 'refresh'], true)) {
         $onDuplicate = 'increment';
      }

      // 'actions' (2026-08-10): até 3 ações rápidas {label, url} para o consumidor
      // renderizar como LINKS (nunca executar ação por GET - a página de destino é
      // quem confirma/valida CSRF). Contrato preparado; consumidor pode adotar depois.
      $actions = [];
      foreach ((array)($payload['actions'] ?? []) as $acao) {
         if (!is_array($acao)) {
            continue;
         }
         $label = trim((string)($acao['label'] ?? ''));
         $url   = trim((string)($acao['url'] ?? ''));
         if ($label === '' || $url === '') {
            continue;
         }
         $actions[] = ['label' => substr($label, 0, 60), 'url' => substr($url, 0, 255)];
         if (count($actions) >= 3) {
            break;
         }
      }

      return [
         'source_key'   => $sourceKey,
         'module'       => $module,
         'title'        => $title,
         'message'      => (string)($payload['message'] ?? ''),
         'url'          => (string)($payload['url'] ?? ''),
         'severity'     => $severity,
         'audience'     => $audience,
         'entities_id'  => isset($payload['entities_id']) ? (int)$payload['entities_id'] : null,
         'dedup_key'    => (string)($payload['dedup_key'] ?? $sourceKey),
         'dedup_window' => max(0, (int)($payload['dedup_window'] ?? $meta['dedup_window'] ?? 0)),
         'expires_at'   => $payload['expires_at'] ?? null,
         'resolves'     => $resolves,
         'on_duplicate' => $onDuplicate,
         'actions'      => $actions,
         'data'         => is_array($payload['data'] ?? null) ? $payload['data'] : [],
         'date'         => (string)($payload['date'] ?? $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s')),
      ];
   }

   /**
    * Ocupa um slot $PLUGIN_HOOKS[<hook>]['nextool'][<itemType>] com um dispatcher
    * desta classe de forma APPEND-AWARE (retrocompat com módulos antigos).
    *
    * Chamado pelo setup.php DEPOIS do loadActiveModules. Se um módulo em versão
    * antiga já registrou callback direto no slot durante o onInit() (padrão
    * pré-registry, atribuição plana ou append-safe), a atribuição plana do setup
    * o sobrescreveria -- regressão real de 2026-07-23 (subtaskflow E2E 8 FAIL).
    * Este helper encadeia: dispatcher primeiro (módulos novos, via registry),
    * depois o callback pré-existente (módulos antigos). Ambos convivem durante
    * a janela de transição base-nova + módulo-velho no parque instalado.
    *
    * @param array   $PLUGIN_HOOKS   por referência (global do GLPI)
    * @param string  $hookName       ex.: 'pre_item_update'
    * @param ?string $itemType       ex.: 'TicketTask'; null para hooks globais (sem sub-chave)
    * @param string  $dispatchMethod método estático desta classe, ex.: 'dispatchPreItemUpdateTicketTask'
    */
   public static function installHook(array &$PLUGIN_HOOKS, string $hookName, ?string $itemType, string $dispatchMethod): void {
      $dispatcher = [self::class, $dispatchMethod];
      if ($itemType === null) {
         $existing = $PLUGIN_HOOKS[$hookName]['nextool'] ?? null;
      } else {
         $existing = $PLUGIN_HOOKS[$hookName]['nextool'][$itemType] ?? null;
      }

      $value = $dispatcher;
      if ($existing !== null && $existing !== $dispatcher
          && !(is_array($existing) && ($existing[0] ?? null) === self::class)
          && !(is_array($existing) && ($existing[0] ?? null) === 'PluginNextoolHookDispatcher')) {
         // Slot ocupado por callback de módulo antigo: encadeia (dispatcher + legado).
         $value = static function ($param) use ($dispatcher, $existing) {
            $mid = call_user_func($dispatcher, $param);
            // Hooks de OBJETO (maioria): mutação por referência, retornos irrelevantes.
            // Hooks de VALOR (ex.: pre_item_add com $input array): o valor processado
            // pelo dispatcher segue para o legado, e o retorno do legado prevalece.
            $next = is_object($param) ? $param : ($mid ?? $param);
            $out  = call_user_func($existing, $next);
            return $out ?? $mid ?? $param;
         };
      }

      if ($itemType === null) {
         $PLUGIN_HOOKS[$hookName]['nextool'] = $value;
      } else {
         $PLUGIN_HOOKS[$hookName]['nextool'][$itemType] = $value;
      }
   }

   /**
    * Registra um callback ARBITRÁRIO ([classe, método]) num slot por-itemtype
    * `$PLUGIN_HOOKS[$hook]['nextool'][$itemType]` de forma append-safe: slot
    * vazio -> set; igual -> idempotente; ocupado por outro -> encadeia os dois
    * em sequência. Fonte ÚNICA do helper que estava copiado em
    * `workflow.class.php` e `ticketrules.class.php` (ME-11).
    *
    * Difere de installHook(): aqui o callback é do MÓDULO (não um dispatchMethod
    * desta classe), e a semântica é de hook de OBJETO (`Plugin::doHook($name,
    * $item)`, branch is_object) -- o retorno do callback NÃO é usado pelo core
    * (mutação por referência ao objeto), então encadear é só "chamar os dois".
    *
    * @param array  $PLUGIN_HOOKS por referência (global do GLPI)
    * @param string $hookName     ex.: 'pre_item_update'
    * @param string $itemType     ex.: 'Ticket', 'TicketTask'
    * @param array  $callback     [class, method]
    */
   public static function appendItemHook(array &$PLUGIN_HOOKS, string $hookName, string $itemType, array $callback): void {
      $existing = $PLUGIN_HOOKS[$hookName]['nextool'][$itemType] ?? null;

      if ($existing === null) {
         $PLUGIN_HOOKS[$hookName]['nextool'][$itemType] = $callback;
         return;
      }
      if ($existing === $callback) {
         return; // já registrado (idempotência)
      }
      // Slot ocupado por handler de outro módulo -- encadeia sem substituir.
      $PLUGIN_HOOKS[$hookName]['nextool'][$itemType] = static function ($data) use ($existing, $callback) {
         call_user_func($existing, $data);
         call_user_func($callback, $data);
      };
   }
}
