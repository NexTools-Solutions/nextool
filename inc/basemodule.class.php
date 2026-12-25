<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - BaseModule
 * -------------------------------------------------------------------------
 * Classe abstrata base para todos os módulos do NexTool Solutions.
 * Todos os módulos devem estender esta classe e implementar seus métodos
 * abstratos. Esta classe define a interface padrão que todos os módulos
 * devem seguir.
 * -------------------------------------------------------------------------
 * @abstract
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @copyright 2025 Richard Loureiro
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://linkedin.com/in/richard-ti
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

require_once __DIR__ . '/localeresolver.class.php';

abstract class PluginNextoolBaseModule {

   /**
    * Cache em memória da versão lida do module.json (evita I/O repetido).
    */
   private ?string $cachedVersion = null;

   /**
    * Nome único do módulo (chave de identificação)
    * Deve ser único, sem espaços, lowercase
    * Exemplo: 'emailtools', 'reporttools', 'customfields'
    *
    * @return string Nome único do módulo
    */
   abstract public function getModuleKey();

   /**
    * Ferramentas que este módulo expõe ao cloud link (push do cérebro).
    *
    * Formato: `['<tool>' => ['bit' => <int>, 'kind' => 'read'|'write', 'handler' => callable, 'schema' => array]]`.
    * O executor (`PluginNextoolCloudExecutor`) resolve o módulo pelo `service` do corpo, confere o bit
    * com a sessão do ator montada e só então chama o handler. O handler devolve dado ESTRUTURADO --
    * nunca texto pronto: quem redige a mensagem é o cérebro, que conhece o canal e o idioma.
    *
    * `bit` é o VALOR inteiro (> 0) do bit de uso do módulo, não o nome da constante. Sem a chave
    * `bit`, a ferramenta não tem porta própria e o vínculo do chat já a autoriza (use só para o que
    * não expõe dado, como o `resolve_actor`). Qualquer outro valor (nome, 0, negativo) é tratado como
    * configuração errada e a ferramenta é RECUSADA -- ver `PluginNextoolCloudExecutor::toolBit()`.
    *
    * `kind` diz se a ferramenta GRAVA alguma coisa no GLPI. A regra do produto é at-most-once: perder
    * uma ação é aceitável, executá-la duas vezes não (auditoria do cloud link, 2026-09-24).
    *  - `'read'`: só lê. Nada da resposta fica gravado, e um retry com o mesmo `request_id` roda de novo.
    *  - `'write'`: grava. O desfecho fica gravado por 24 h e é a resposta de todo retry com o mesmo id.
    *    Se o handler lançar exceção depois de começar, a resposta é `outcome_unknown` (a ação pode ter
    *    sido registrada), nunca uma segunda execução. Por ficar gravado, o resultado de uma escrita traz
    *    só o DESFECHO (códigos e ids), nunca conteúdo do chamado.
    *  Sem a chave, ou com qualquer valor que não seja exatamente `'read'`, vale `'write'` (fail-closed:
    *  tratar escrita como leitura permitiria repeti-la). Ver `PluginNextoolCloudExecutor::toolKind()`.
    *
    * Recusa declarada: a ferramenta de escrita que desiste ANTES de gravar qualquer coisa (faltou
    * campo, o GLPI nega o direito, o arquivo não baixou) acrescenta `'_not_written' => true` ao
    * resultado (`PluginNextoolCloudExecutor::NOT_WRITTEN`). Só assim o `request_id` volta a poder
    * executar; a base tira a marca antes de responder. Sem a marca, a resposta é o desfecho definitivo.
    * NUNCA marcar depois de gravar (inclusive gravação parcial, como o acompanhamento do pendenciar
    * antes de o status ser recusado): o retry executaria de novo. As recusas da própria base (bit,
    * conta, sessão) acontecem antes do handler e não precisam de marca.
    *
    * Default vazio: módulo que não declara nada simplesmente não é alcançável pela nuvem.
    *
    * @return array<string, array{bit?:int, kind?:string, handler:callable, schema?:array}>
    * @since 6.23.0
    */
   public function getCloudTools(): array {
      return [];
   }

   /**
    * A nuvem pode executar as ferramentas deste módulo AGORA?
    *
    * O executor já exige o módulo instalado e ativo; este hook é para o que só o módulo sabe, como
    * um modo local forçado pelo administrador. Default true.
    *
    * @since pós-6.24.1 (auditoria do cloud link, 2026-09-24)
    */
   public function isCloudEnabled(): bool {
      return true;
   }

   /**
    * Resolve o ator externo (ex.: chat do Telegram) no usuário LOCAL do GLPI.
    *
    * Regra inviolável: o `users_id` sai da tabela de vínculo do módulo, NUNCA do corpo da requisição.
    * Aceitar identidade pelo wire é o buraco clássico de impersonação.
    *
    * `external_id` (opcional no retorno, LO-09 da auditoria de 2026-09-24): a forma CANÔNICA do
    * identificador que resolveu o ator (ex.: o chat_id sem zeros à esquerda). A base a usa no
    * pseudônimo do ator, que é o balde do limite por ator e a amarração do `request_id`. Sem ela vale o
    * identificador cru do corpo, e `0123` e `123` contam em baldes separados.
    *
    * Recusa com motivo (nextool-mod-whatsappbot#33): `['users_id' => 0, 'reason' => 'not_found'|'ambiguous']`.
    * A base repassa o `reason` ao cérebro no erro `permission_denied`, para a conversa explicar o motivo (ex.: o
    * mesmo número em dois usuários). `null` segue valendo como recusa sem motivo.
    *
    * @param array $actor `{kind, external_id}` como veio do cérebro
    * @return array{users_id:int, external_id?:string, language?:string, display_name?:string, reason?:string}|null
    * @since 6.23.0
    */
   public function resolveCloudActor(array $actor): ?array {
      return null;
   }

   /**
    * Chave de LICENÇA que habilita as funções de nuvem deste módulo.
    *
    * Por padrão é a própria chave do módulo -- serve a módulo PAGO, em que ter o módulo licenciado
    * é ter as funções dele. Módulo **FREE com feature paga** sobrescreve com a chave do PRODUTO
    * (ex.: `feature_telegram_interacao`): o módulo é gratuito e não aparece no `modules_entitlement`
    * (que só lista `PAID`), então quem responde "pagou?" é o item do produto, não o do módulo.
    *
    * Confundir os dois foi o desenho que o owner recusou em 2026-09-21: autorizar pela chave do
    * módulo faz o sistema de licenças deixar de valer assim que um módulo gratuito tem parte paga.
    *
    * É a ÚNICA fonte do direito (`PluginNextoolCloudCreds::entitled()`), e ele vale até a graça offline
    * da licença depois da última sincronização.
    *
    * @since 6.23.0
    */
   public function getCloudLicenseKey(): ?string {
      return null; // null = usa a chave do módulo
   }

   /**
    * As funções de nuvem deste módulo dependem de licença?
    *
    * `true` (padrão): o executor do cloud link confere o direito pela chave de `getCloudLicenseKey()`.
    * `false`: serviço de nuvem GRATUITO, sem produto a conferir (decisão do owner de 2026-11-18 para o
    * `mcpconnect`). O executor pula só a conferência de licença; assinatura do vínculo, módulo ativo, ator
    * vinculado, bit do módulo e limites continuam valendo.
    *
    * @since 6.62.0
    */
   public function cloudRequiresEntitlement(): bool {
      return true;
   }

   /**
    * Capabilities EXTRAS que este módulo anuncia ao ContainerAPI no `X-Nextool-Caps` do /validate, somadas às da
    * base (`PluginNextoolLicenseValidator::capabilities()`). Só identificadores `[a-z0-9.-]`. Quem lê é o servidor,
    * que entrega blocos ou faz concessões apenas a quem anuncia. (A capability `ai-credits-free-grant-v1` existiu na
    * fase 2 do AI Assist gerenciado; desde 2026-10-04 a cota grátis é pedida no portal e nenhum módulo a anuncia.)
    *
    * @return string[]
    * @since 2026-10 (AI Assist gerenciado, fase 2)
    */
   public function extraCapabilities(): array {
      return [];
   }

   /**
    * SEM EFEITO: o valor é ignorado. O direito às funções de nuvem vem SÓ da licença, pela chave de
    * `getCloudLicenseKey()`.
    *
    * Era a "segunda fonte" do direito: uma linha de `managed_services` que, declarada aqui, liberava as
    * ferramentas mesmo sem a licença cobrir o produto. Foi removida no plano da auditoria de 2026-09-24
    * (decisão h, ME-05): autorizava sem olhar datas nem chaves, e um módulo que declarasse o próprio
    * vínculo (`nextool_cloud`) ficava liberado em todo ambiente com vínculo, que é compartilhado entre
    * os produtos. Produto vendido como serviço entra como item `feature_*` da licença.
    *
    * O método continua existindo porque o executor o usa para reconhecer um módulo com ferramentas de
    * nuvem, e módulos antigos o sobrescrevem. Não declare nada novo aqui.
    *
    * @since 6.23.0
    * @deprecated desde a remoção da segunda fonte (auditoria de 2026-09-24); ver `getCloudLicenseKey()`
    */
   public function getCloudEntitlement(): ?string {
      return null;
   }

   /**
    * CONTATO EXTERNO (sem conta no GLPI) -> usuário de serviço do canal (contrato do cloud link §8.5).
    *
    * Default null: o módulo NÃO atende contato externo, e o executor recusa. O módulo de canal que atende
    * sobrescreve e devolve null quando a opção do CLIENTE está desligada (é a segunda barreira: o cérebro
    * só manda contato externo com a opção ligada, e a base não confia nele).
    *
    * A base já separou e validou o `external_id` ("<canal>:<contato>") em `channel` e `contact_ref`. O
    * módulo devolve a forma CANÔNICA do contato (ex.: telefone só com dígitos e DDI), que é o balde do
    * limite por ator e a chave da ligação contato <-> chamado, e o usuário de serviço
    * (`PluginNextoolCloudServiceUser::ensure()`). Nunca um usuário que não seja a conta de serviço do canal.
    *
    * @param array $actor `{kind, external_id, display_name?, channel, contact_ref}`
    * @return array{users_id:int, channel:string, contact_ref:string, display_name?:string}|null
    * @since 6.27.0
    */
   public function resolveCloudExternalActor(array $actor): ?array {
      return null;
   }

   /** `operation_mode` na config do módulo: segue o vínculo (nuvem quando há) ou força o local. */
   public const CLOUD_SETTING_AUTO  = 'auto';
   public const CLOUD_SETTING_LOCAL = 'local';

   /** Modo EFETIVO das funções de nuvem do módulo. */
   public const CLOUD_MODE_LOCAL = 'local';
   public const CLOUD_MODE_CLOUD = 'cloud';

   /** Janela em que a tela afirma "nuvem" sem ressalva: contato da nuvem nos últimos 7 dias (O1). */
   public const CLOUD_CONTACT_WINDOW_SECONDS = 604800;

   /**
    * Há cloud link vigente PARA ESTE MÓDULO? As duas condições, sempre juntas:
    *
    *  1. o **vínculo** `nextool_cloud` (credencial de assinatura), COMPARTILHADO entre os módulos do
    *     ambiente, porque o canal é um só;
    *  2. o **direito** ao produto (`getCloudLicenseKey()`, pela licença), por produto.
    *
    * Checar só o vínculo dava um estado silenciosamente quebrado: com o vínculo ativo (ele serve outros
    * produtos) e o direito suspenso, a tela anunciava nuvem enquanto o executor recusava toda ferramenta.
    * É a MESMA régua do executor (`PluginNextoolCloudCreds::entitled()`), por isso mora aqui e não em
    * cada módulo: até a 6.26.2 ela existia só dentro do telegrambot.
    *
    * O nome não é `cloudLinkAvailable` DE PROPÓSITO: o telegrambot até a 3.5.0 tem um método privado
    * estático com esse nome, e a base nova com o módulo antigo daria erro fatal no PHP (mudar a
    * visibilidade ou o estático de um método herdado). Método novo no BaseModule precisa de nome que
    * nenhum módulo publicado use.
    *
    * @since 6.27.0
    */
   public function hasCloudProductLink(): bool {
      $file = NEXTOOL_PHP_DIR . '/inc/cloudcreds.class.php';
      if (!is_file($file)) {
         return false;
      }
      require_once $file;
      try {
         $cred = PluginNextoolCloudCreds::get();
         if ($cred === null || !PluginNextoolCloudCreds::isActive($cred)) {
            return false;
         }

         return PluginNextoolCloudCreds::entitled(
            $this->getCloudLicenseKey() ?? $this->getModuleKey(),
            $this->getCloudEntitlement()
         );
      } catch (\Throwable $e) {
         return false;
      }
   }

   /**
    * Modo EFETIVO das funções de nuvem e o porquê, em dado estruturado (o texto da tela é do módulo, no
    * domínio de tradução dele).
    *
    * O modo não é escolhido livremente: a nuvem depende do vínculo e do produto (`hasCloudProductLink()`).
    * O cliente só pode DESLIGAR (`operation_mode = local`); nunca sai `cloud` sem as duas condições,
    * porque prometer nuvem sem vínculo deixa o canal mudo.
    *
    * @return array{mode:string, setting:string, cloud_available:bool, forced_local:bool}
    * @since 6.27.0
    */
   public function getCloudModeInfo(): array {
      $config  = $this->getConfig();
      $setting = is_array($config) ? (string) ($config['operation_mode'] ?? self::CLOUD_SETTING_AUTO) : self::CLOUD_SETTING_AUTO;
      if (!in_array($setting, [self::CLOUD_SETTING_AUTO, self::CLOUD_SETTING_LOCAL], true)) {
         $setting = self::CLOUD_SETTING_AUTO;
      }
      $available = $this->hasCloudProductLink();
      $forced    = $setting === self::CLOUD_SETTING_LOCAL;

      return [
         'mode'            => (!$forced && $available) ? self::CLOUD_MODE_CLOUD : self::CLOUD_MODE_LOCAL,
         'setting'         => $setting,
         'cloud_available' => $available,
         'forced_local'    => $forced,
      ];
   }

   /**
    * Último contato da nuvem com este GLPI (O1 da auditoria de 2026-09-24): a última chamada com
    * assinatura válida que a base aceitou (`PluginNextoolCloudRequestGuard::healthState()`). A tela só
    * afirma "nuvem" sem ressalva com contato em CLOUD_CONTACT_WINDOW_SECONDS. Sem contato, não é erro: num GLPI em
    * que ninguém usou o canal a nuvem não chama (decisão do owner em 26/09).
    *
    * @param int|null $ultima timestamp do último contato (injetável no teste; padrão: o da base)
    * @param int      $now    timestamp (injetável no teste)
    * @return array{ultima:int, recente:bool}
    * @since 6.27.0
    */
   public static function getCloudContactInfo(?int $ultima = null, int $now = 0): array {
      if ($ultima === null) {
         $ultima = 0;
         $guard  = NEXTOOL_PHP_DIR . '/inc/cloudrequestguard.class.php';
         if (is_file($guard)) {
            require_once $guard;
            try {
               $ultima = (int) (PluginNextoolCloudRequestGuard::healthState()['ultima'] ?? 0);
            } catch (\Throwable $e) {
               $ultima = 0;
            }
         }
      }
      $ultima = max(0, $ultima);
      $now    = $now > 0 ? $now : time();

      return ['ultima' => $ultima, 'recente' => $ultima > 0 && $ultima >= $now - self::CLOUD_CONTACT_WINDOW_SECONDS];
   }

   /**
    * Grava o cache tabela<->classe do GLPI para classes de grade do módulo (`Search::show`,
    * `Dropdown::getDropdownName`) cuja tabela foge do nome "esperado" pelo core.
    *
    * Por que o módulo precisa chamar: o `getItemTypeForTable()` não aceita classe que viva fora
    * de GLPI_ROOT/marketplace (o caso dos módulos), e desde o GLPI 11.0.11 o
    * `getTableForItemType()` só grava o reverso quando a tabela tem o nome esperado. A base pina
    * as classes que o autoloader dela carrega e as declaradas no init; a que o módulo carrega por
    * `require_once` depois disso (tipicamente no arquivo da aba, antes do `Search::show`) fica
    * sem pin e a grade estoura em `getClassForItemtype(null)` assim que tem linha.
    *
    * Carrega cada classe (autoloader da base) e grava as duas chaves, sobrescrevendo: quem chama
    * declara a dona da tabela (vale para tabela compartilhada por duas classes). Só tabelas do
    * NexTool; classe ausente, abstrata ou fora de CommonDBTM é ignorada sem erro. As duas chaves
    * existem também no GLPI 10, onde a chamada é inofensiva.
    *
    * Uso, antes do `Search::show` (ou no onInit, se a classe for usada em várias telas):
    *    PluginNextoolBaseModule::pinItemtypeTables([PluginNextoolXyzRecord::class]);
    *
    * @param string[] $classes
    * @return void
    * @since 6.36.0
    */
   public static function pinItemtypeTables(array $classes): void {
      global $CFG_GLPI;
      foreach ($classes as $class) {
         try {
            if (!is_string($class) || !class_exists($class)
                || !is_subclass_of($class, 'CommonDBTM')
                || (new ReflectionClass($class))->isAbstract()) {
               continue;
            }
            $table = $class::getTable();
         } catch (\Throwable $e) {
            continue;
         }
         if (!function_exists('plugin_nextool_is_own_table') || !plugin_nextool_is_own_table($table)) {
            continue;
         }
         $CFG_GLPI['glpitablesitemtype'][$class] = $table;
         $CFG_GLPI['glpiitemtypetables'][$table] = $class;
      }
   }

   /**
    * Nome amigável do módulo (exibido na interface)
    * Exemplo: 'Email Tools', 'Report Tools', 'Custom Fields'
    * 
    * @return string Nome amigável
    */
   abstract public function getName();

   /**
    * Último erro de SQL de install/upgrade (#248). O ModuleManager usa como assinatura
    * do backoff de upgrade: mesma assinatura em tentativas seguidas = falha determinística.
    */
   protected ?string $lastSqlError = null;

   public function getLastSqlError(): ?string {
      return $this->lastSqlError;
   }

   /**
    * Descrição do módulo (exibida na interface)
    * Breve descrição do que o módulo faz
    * 
    * @return string Descrição
    */
   abstract public function getDescription();

   /**
    * Versão do módulo, lida do module.json (fonte única de verdade).
    *
    * Módulos NÃO devem sobrescrever este método nem declarar versão hardcoded em
    * PHP - o module.json é o único lugar onde a versão vive. O pipeline de release
    * atualiza apenas o module.json e tudo flui daí. Sobrescrever só é justificável
    * para módulos com lógica de versionamento dinâmica (raro).
    *
    * @return string Versão semântica (X.Y.Z) ou string vazia se module.json ausente/inválido
    */
   public function getVersion() {
      if ($this->cachedVersion !== null) {
         return $this->cachedVersion;
      }
      $manifestPath = $this->getModulePath() . '/module.json';
      if (!is_file($manifestPath)) {
         $this->cachedVersion = '';
         return '';
      }
      $raw = @file_get_contents($manifestPath);
      if ($raw === false) {
         $this->cachedVersion = '';
         return '';
      }
      $data = json_decode($raw, true);
      if (!is_array($data) || !isset($data['version']) || !is_string($data['version'])) {
         $this->cachedVersion = '';
         return '';
      }
      $this->cachedVersion = $data['version'];
      return $this->cachedVersion;
   }

   /**
    * Ícone do módulo (classe Tabler Icons)
    * Exemplo: 'ti ti-mail', 'ti ti-report', 'ti ti-tool'
    * Lista completa: https://tabler-icons.io/
    * 
    * @return string Classe do ícone
    */
   abstract public function getIcon();

   /**
    * Autor do módulo
    * 
    * @return string Nome do autor
    */
   abstract public function getAuthor();

   /**
    * Criador original, quando o módulo nasceu de um trabalho de terceiro (aba Sobre: linha "Baseado em").
    * Opcional: a autoria e a manutenção continuam no getAuthor().
    *
    * @return array{name?: string, url?: string} vazio = sem linha
    */
   public function getOriginalAuthor(): array {
      return [];
   }

   /**
    * Retorna o billing tier para fins de licenciamento (FREE/PAID/...).
    *
    * @return string
    */
   public function getBillingTier() {
      return 'FREE';
   }

   /**
    * Segredos guardados FORA dos lugares que a re-cifra da base já varre (nextool-dev#269): glpi_configs
    * `plugin:nextool%`, tabelas `glpi_plugin_nextool_%config%` e o JSON de config do módulo. Só declare aqui
    * coluna de outra tabela que guarde valor cifrado pelo SecretVault (`NXENC1:`) ou pelo GLPIKey. O comando
    * `plugins:nextool:secrets:rekey` regrava esses valores depois de `security:change_key`.
    *
    * @return array<int, array{table:string, column:string, pk?:string, where?:array}>
    */
   public function getSecretLocations(): array {
      return [];
   }

   /**
    * Rotinas frequentes do módulo, executadas pelo dispatcher da base (`PluginNextoolJobDispatcher`, uma
    * única ação automática `nextoolJobs`) em vez de uma CronTask por rotina (nextool-dev#281).
    *
    * Cada item:
    *  - `key`: identificador da rotina no módulo (`[a-z0-9_]`, até 64);
    *  - `every`: intervalo em segundos (60 a 3600). É o MÍNIMO entre execuções; com a fila cheia pode
    *    passar mais tempo;
    *  - `run`: `callable(PluginNextoolJobContext $ctx): int`, mesmo contrato do CronTask (1 trabalhou,
    *    0 nada a fazer, -1 falhou). Só é chamado quando `active` é verdadeiro. O orçamento é cooperativo:
    *    conferir `$ctx->expired()` entre unidades de trabalho e usar `$ctx->remainingTimeout()` nas chamadas
    *    externas. O `$ctx` tem `log()` e `addVolume()` como o CronTask;
    *  - `active` (opcional): `callable(): bool`, "a funcionalidade está ligada?" (token configurado, vínculo
    *    ativo...). Falso pula o `run` sem contar falha;
    *  - `housekeeping` (opcional): `callable(PluginNextoolJobContext $ctx): void`, retenção e limpeza. Roda
    *    SEMPRE que a rotina vence, mesmo com `active` falso: retenção não depende de a funcionalidade estar
    *    ligada (LGPD);
    *  - `replaces` (opcional): `[itemtype, nome]` da CronTask própria que a rotina substitui. O dispatcher a
    *    desliga se ainda existir (cliente que atualizou o módulo antes da base). Só aceita CronTask do
    *    próprio módulo (`PluginNextool<Modulo>...`).
    *
    * Módulo desativado não tem rotina executada. Cinco falhas seguidas pausam a rotina (recuo até 1 h);
    * a tela "Rotinas do NexTool" (aba Manutenção) mostra o estado e permite executar agora ou retomar.
    *
    * Fica como CronTask própria: envio com espaçamento deliberado entre mensagens (anti-banimento) e
    * tarefa diária ou pesada. Ver KB `modules/common/method-standards.md`, "Rotinas: dispatcher da base".
    *
    * @return array<int, array{key:string, every:int, run:callable, active?:callable, housekeeping?:callable, replaces?:array{0:string,1:string}}>
    */
   public function getScheduledJobs(): array {
      return [];
   }

   /**
    * Listas do módulo na tela nativa "Configurar > Listas suspensas" do GLPI.
    *
    * O GLPI agrupa as listas de plugin pelo NOME do plugin: todas as do NexTool ficam na categoria
    * "NexTool", e a base prefixa o rótulo com o nome do módulo ("Azure DevOps - Squads"). Só entram
    * módulos instalados e ativos; o próprio GLPI esconde as que o perfil não pode ver (canView()).
    *
    * Cada classe precisa estender CommonDropdown (ou CommonTreeDropdown) e ter getSearchURL() e
    * getFormURL() pelo roteador de módulos: o link padrão do GLPI aponta para /plugins/nextool/front/,
    * onde o código do módulo não existe. Base antiga simplesmente não chama este método.
    *
    * @return array<string,string> [itemtype => rótulo]
    */
   public function getDropdownClasses(): array {
      return [];
   }

   /**
    * Relatórios do módulo na tela nativa "Ferramentas > Relatórios" do GLPI.
    *
    * O GLPI agrupa os relatórios de plugin pelo NOME do plugin (grupo "NexTool") e só mostra o
    * menu Relatórios a quem tem o direito nativo `reports`. A base repassa ao gancho `reports`
    * apenas o que o módulo devolver: o módulo filtra aqui pela PRÓPRIA permissão (o GLPI não
    * confere nada além do direito nativo). Só entram módulos instalados e ativos.
    *
    * A chave é o caminho relativo ao diretório do plugin base, pelo roteador de módulos
    * (`front/modules.php?module=<chave>&file=<arquivo>.php`). Base antiga não chama este método.
    *
    * @return array<string,string> [caminho => rótulo]
    */
   public function getReportPages(): array {
      return [];
   }

   /**
    * Instalação do módulo
    * Cria tabelas, insere dados iniciais, etc.
    * 
    * @return bool True se instalou com sucesso
    */
   abstract public function install();

   /**
    * Desinstalação do módulo.
    *
    * A desinstalação não remove dados persistidos: o objetivo é apenas
    * desregistrar hooks/configurações e deixar as tabelas intactas para
    * reinstalações futuras. Use o botão "Apagar dados" (purgeData) quando
    * for necessário dropar as tabelas.
    *
    * REGRA CRÍTICA: NUNCA acionar uninstall.sql neste método. Executar
    * uninstall.sql é ação exclusiva do botão "Apagar dados" (purgeData).
    *
    * @return bool True se desinstalou com sucesso
    */
   public function uninstall() {
      return true;
   }

   /**
    * Executa processos de upgrade entre versões.
    *
    * Roda upgrade.sql (se existir) antes de delegar para install(). O upgrade.sql
    * é idempotente por convenção (ALTER TABLE MODIFY, CREATE TABLE IF NOT EXISTS,
    * INSERT IGNORE) e roda sempre que o módulo é atualizado, independente das
    * versões $from/$to. Coluna nova em tabela EXISTENTE não vai no SQL: use
    * addColumnIfNotExists()/execDdl() num override deste método (ADD COLUMN IF NOT
    * EXISTS é MariaDB-only -- 1064 no MySQL 8 -- e o SQL cru não tem o shim G10).
    * Para migrations destrutivas raras, sobrescreva este método no módulo.
    *
    * Contrato (#328): o ModuleManager roda este método também SEM a versão mudar, uma vez
    * por versão + impressão digital dos arquivos de migração (cópia por FTP, restore de
    * pasta, deploy manual). Por isso ele tem de ser idempotente e a DDL não pode depender
    * de $currentVersion (uma condição de versão faria a reconciliação pular a migração).
    *
    * @param string|null $currentVersion
    * @param string|null $targetVersion
    * @return bool
    */
   public function upgrade(?string $currentVersion, ?string $targetVersion) {
      $this->lastSqlError = null;
      $upgradeSql = $this->getSqlPath('upgrade.sql');
      if ($upgradeSql !== null && file_exists($upgradeSql)) {
         if (!$this->executeSqlFile('upgrade.sql')) {
            // Fallback (#248): o upgrade.sql falhou -- tipicamente schema drift (coluna/tabela
            // que o SQL assume e que não existe nesta instalação). Antes de desistir, roda a
            // reconciliação idempotente do módulo, que é justamente quem cura o drift; sem
            // isto o módulo ficava preso na versão antiga sem chance de convergir. O retorno
            // continua false: a versão só é registrada quando o upgrade inteiro passa.
            $this->runMigrationsFallback('upgrade.sql');
            return false;
         }
      }
      return $this->install();
   }

   /**
    * Executa runMigrations() (quando o módulo o define) como rede de segurança após falha
    * de SQL. Não-fatal: o erro original já foi registrado; aqui só se anota o resultado.
    */
   protected function runMigrationsFallback(string $failedFile): void {
      if (!is_callable([$this, 'runMigrations'])) {
         return;
      }
      try {
         $this->runMigrations();
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[SQL] %s de %s falhou; runMigrations() idempotente aplicado como fallback\n",
            $failedFile, $this->getModuleKey()
         ));
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[SQL] %s de %s falhou e o fallback runMigrations() também: %s\n",
            $failedFile, $this->getModuleKey(), $e->getMessage()
         ));
      }
   }

   /**
    * Remove dados persistidos do módulo (DROP TABLE, limpeza de registros, etc.).
    * Usado pelo botão "Apagar dados" após o módulo ser desinstalado.
    * 
    * @return bool
    */
   public function purgeData() {
      return $this->executeUninstallSql();
   }

   /**
    * Verifica se o módulo tem página de configuração
    * 
    * @return bool True se tem página de configuração
    */
   public function hasConfig() {
      return false;
   }

   /**
    * Indica se o módulo usa página de configuração standalone (própria)
    * em vez de aparecer como aba dentro do painel do NexTool.
    *
    * Módulos que retornam true:
    * - NÃO aparecem como aba vertical no nextoolconfig.form.php
    * - O submenu em "Nextools" aponta diretamente para getConfigPage()
    * - O botão "Configurações" no card aponta para getConfigPage()
    *
    * @return bool True se usa página standalone, false para aba embutida (padrão)
    */
   public function usesStandaloneConfig() {
      return false;
   }

   /**
    * Retorna o caminho para a página de configuração do módulo
    * Só é chamado se hasConfig() retornar true
    * 
    * @return string|null Caminho relativo para página de config
    */
   public function getConfigPage() {
      return null;
   }

   /**
    * Verifica se o usuário pode editar as configurações do módulo
    * Usado nas páginas de configuração para habilitar/desabilitar campos
    * 
    * @return bool True se pode editar (UPDATE), False se apenas visualizar (READ)
    */
   public function canEditConfig() {
      if (!class_exists('PluginNextoolPermissionManager')) {
         return false;
      }
      // Gate de EDITAR a config = bit CONFIGURE (usado no render p/ disabled dos campos).
      // NAO gateia toggle/gerenciar itens: essas acoes tem os proprios bits (TOGGLE,
      // MANAGE_ITEMS) checados nos handlers - nunca condicionar aquelas ao CONFIGURE.
      return PluginNextoolPermissionManager::canAdmin(
         $this->getModuleKey(),
         PluginNextoolPermissionManager::CONFIGURE
      );
   }

   /**
    * Verifica se o usuário pode ATIVAR/DESATIVAR o módulo (o toggle).
    * Gate = bit TOGGLE, distinto de CONFIGURE. Deve gatear o RENDER do botão
    * "Ativar/Desativar" nos config.tab -- o handler `toggle_enabled` já exige
    * TOGGLE via assertCanAdmin, então render e handler ficam alinhados.
    *
    * @return bool
    */
   public function canToggle() {
      if (!class_exists('PluginNextoolPermissionManager')) {
         return false;
      }
      return PluginNextoolPermissionManager::canAdmin(
         $this->getModuleKey(),
         PluginNextoolPermissionManager::TOGGLE
      );
   }

   /**
    * Inicialização do módulo (chamado quando módulo está ativo)
    * Use este método para registrar hooks, adicionar itens ao menu, etc.
    * 
    * @return void
    */
   public function onInit() {
      // Implementação opcional nos módulos filhos
   }

   /**
    * Registra o domínio gettext do módulo (nextool_{moduleKey}).
    * Chamado automaticamente pelo ModuleManager antes de onInit().
    * Procura .mo em {modulePath}/locales/{lang}.mo
    *
    * @return void
    */
   public function loadModuleLang(): void {
      global $CFG_GLPI, $TRANSLATE;

      if (empty($TRANSLATE)) {
         return;
      }

      $localesDir = $this->getModulePath() . '/locales';
      if (!is_dir($localesDir)) {
         return;
      }

      $domain = 'nextool_' . $this->getModuleKey();
      $lang   = $_SESSION['glpilanguage'] ?? $CFG_GLPI['language'] ?? 'en_GB';
      $resolved = PluginNextoolLocaleResolver::resolveMoFile(
         $localesDir,
         (string) $lang,
         (string) ($CFG_GLPI['language'] ?? 'en_GB'),
         (array) ($CFG_GLPI['languages'] ?? [])
      );

      if ($resolved !== null) {
         $TRANSLATE->addTranslationFile('gettext', $resolved['path'], $domain, $lang);
      }
   }

   /**
    * Providers de hooks globais do GLPI (Search/MassiveActions/etc.).
    *
    * Por padrão, módulos não expõem providers.
    * Para implementar, sobrescreva e retorne uma lista de FQCNs (classes)
    * que implementam PluginNextoolHookProviderInterface.
    *
    * @return array<int,string>
    */
   public function getHookProviders(): array {
      return [];
   }

   /**
    * Retorna as tabelas de dados do módulo (usadas para purge/auditoria).
    *
    * O ModuleManager usa este método para descobrir quais tabelas pertencem
    * ao módulo, eliminando a necessidade de hardcoding no core.
    * Sobrescreva no módulo retornando a lista de tabelas criadas pelo install.sql.
    *
    * @return string[] Lista de nomes de tabelas (ex: ['glpi_plugin_nextool_[modulo]_config'])
    */
   public function getDataTables(): array {
      return [];
   }

   /**
    * Retorna a lista de arquivos AJAX stateless (sem sessão/login) do módulo.
    *
    * Módulos com endpoints públicos (webhooks, aprovações por e-mail, etc.)
    * devem sobrescrever e retornar os nomes dos arquivos em ajax/ que não
    * requerem autenticação. O core usa esta informação para:
    * 1. Registrar rotas stateless no SessionManager do GLPI (boot)
    * 2. Decidir se inclui includes.php no roteador AJAX
    *
    * @return string[] Lista de arquivos (ex: ['webhook.php', 'approve.php'])
    */
   public function getStatelessFiles(): array {
      return [];
   }

   /**
    * Ações PÚBLICAS do módulo (sem login), servidas pelo controller do base em
    * `/plugins/nextool/sso/<module_key>/<acao>` (GLPI 11 e 12; no GLPI 10 a rota não existe).
    *
    * Contrato:
    * - nomes `[a-z0-9_]+`; cada ação é o arquivo `<modulo>/front/public/<acao>.php`;
    * - a ação `callback` é STATELESS (sem sessão, sem cookie, sem CSRF; aceita POST do
    *   provedor); as demais rodam com SESSÃO ANÔNIMA e só por GET (POST com sessão passa
    *   pelo CSRF do core);
    * - o arquivo recebe `$request` (Symfony Request) e `$nxModule` (esta instância); pode
    *   ecoar ou retornar um `Response`; redireciona com `Html::redirect()`; NUNCA chama
    *   `exit`/`die` nem `Html::nullHeader()` no `callback` (não há sessão);
    * - módulo fora dos ativos (desabilitado ou que falhou no onInit) recebe uma página
    *   neutra 503 ANTES de o arquivo rodar; ação não declarada ou arquivo ausente dá 404.
    *
    * @return string[] Ex.: ['start', 'callback', 'process']
    */
   public function getPublicActions(): array {
      return [];
   }

   /**
    * URL absoluta de uma ação pública, SEMPRE a partir de `url_base` (nunca de HTTP_HOST,
    * nunca de webDir(): a URI cadastrada no provedor de identidade não pode mudar porque a
    * base está em /marketplace ou atrás de outro host). O roteador do core aceita
    * `/plugins/<key>/` para qualquer plugin carregado.
    *
    * @param string $action nome declarado em getPublicActions()
    * @return string Ex.: https://glpi.exemplo/plugins/nextool/sso/ssologin/callback
    * @throws InvalidArgumentException nome fora de `[a-z0-9_]+`
    */
   public function getPublicActionUrl(string $action): string {
      global $CFG_GLPI;
      if (preg_match('/^[a-z0-9_]+$/', $action) !== 1) {
         throw new InvalidArgumentException('Ação pública inválida: ' . $action);
      }
      $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
      return $base . '/plugins/nextool/sso/' . $this->getModuleKey() . '/' . $action;
   }

   /**
    * Controllers de API do módulo (API v2 do GLPI 11+; nextool-dev#291). A base os registra no hook
    * `api_controllers` quando o módulo está ativo e o controller passa no
    * PluginNextoolApiRegistry::validate(); a rota fica em `/api.php/v2.3/Nextool/<module_key>/...`.
    *
    * Contrato resumido (detalhe em PluginNextoolApiController e na KB): a classe estende
    * PluginNextoolApiController, tem #[Route('/Nextool/<module_key>')] e cada método com #[Route]
    * declara #[RouteVersion] e #[PluginNextoolApiRight]. Licença: módulo FREE responde sem portão de licença;
    * PAID/DEV só com a licença do módulo ativa (`getApiLicenseKey()`); o cloud link não é exigido
    * (PluginNextoolApiRegistry::accessDenyReason).
    *
    * @return class-string[] Ex.: ['PluginNextoolSsologinApiController']
    */
   public function getApiControllers(): array {
      return [];
   }

   /**
    * Chave de licença que libera a API v2 do módulo PAID/DEV (módulo FREE não passa por licença na API).
    *
    * Padrão null = a chave do próprio módulo. É SEPARADA de `getCloudLicenseKey()` de propósito: aquela é das
    * funções de nuvem e pode apontar para um produto `feature_*` (workflow, whatsappbot), e a API do módulo é
    * do GLPI do cliente, liberada pela licença do módulo. Sobrescrever só se o módulo for vendido sob outra
    * chave de licença.
    *
    * @since pós-6.53.0 (nextool-dev#291)
    */
   public function getApiLicenseKey(): ?string {
      return null; // null = usa a chave do módulo
   }

   /**
    * Métricas que o módulo oferece (nextool-dev#295): fonte de dados do MyDashboards, do assistente de IA
    * e da API (`/api.php/v2.3/Nextool/Metric/<module_key>/<id>`), pelo MESMO serviço
    * (PluginNextoolApiMetrics). A base valida o pedido, aplica o escopo de quem VÊ (perfil + entidades,
    * nunca o de quem criou o painel), o período, o teto de linhas e resolve id/nome das dimensões.
    *
    * Cada item (detalhe e exemplo completo na KB nextools: contexts/plugin/glpi11/api-v2.md, "Métricas"):
    *
    *   [
    *     'id'          => 'hours_by_contract',          // contrato estável: vira card_id; renomear quebra painel
    *     'label'       => __('Horas por contrato', 'x'),
    *     'description' => __('Horas lançadas ...', 'x'),
    *     'itemtype'    => Ticket::class,                // sujeito do escopo
    *     'date_field'  => 'date',                       // coluna do filtro de período (na tabela do itemtype)
    *     'right'       => ['bits' => [PluginNextoolXRights::VIEW], 'kind' => 'use'],
    *     'measures'    => ['hours' => ['label' => __('Horas', 'x'), 'type' => 'duration', 'unit' => 's']],
    *     'dimensions'  => [
    *        'contract' => ['label' => __('Contrato', 'x'), 'type' => 'itemtype', 'itemtype' => Contract::class],
    *        'period'   => ['label' => __('Período', 'x'), 'type' => 'date'],
    *     ],
    *     'filters'     => ['date', 'entities', 'users', 'groups'],
    *     'compute'     => [self::class, 'computeHours'],  // fn(PluginNextoolApiMetricQuery $q): array linhas
    *   ]
    *
    * Filtro com sentido do módulo (nextool-dev#298): `date_scope`/`users_scope`/`groups_scope`
    * = 'compute' (padrão 'item' = data do itemtype e técnico/grupo ATRIBUÍDO ao chamado). Com 'compute' a base
    * só valida e entrega, e o compute aplica na coluna dele: `$q->dateWhere('glpi_tickettasks.date')`,
    * `$q->usersWhere('glpi_tickettasks.users_id_tech')`, `$q->groupsWhere(...)`. `date_scope` 'compute' NÃO
    * leva `date_field`. O escopo de quem VÊ (`$q->scopeWhere()`) continua obrigatório. Declarar 'compute' exige
    * `min_plugin_version` com a #298: numa base anterior a métrica é recusada (falta `date_field`).
    *
    * Lixeira (nextool-dev#299): `'deleted_scope' => 'include'` faz o escopo contar itens excluídos (padrão
    * 'exclude' = `is_deleted = 0`); perfil, entidades e filtros não mudam. Base anterior IGNORA a chave e exclui em
    * silêncio: declarar 'include' exige `min_plugin_version` com a #299.
    *
    * @return array<int, array<string, mixed>>
    */
   public function getApiMetrics(): array {
      return [];
   }

   /**
    * Registro de uma chamada de API do módulo (portão ou resultado). Padrão: arquivo de log do
    * módulo. Módulo com aba Logs sobrescreve para gravar lá. O evento só tem chaves (LGPD): nunca
    * corpo da requisição nem valores devolvidos.
    *
    * @param array{phase: string, verb: string, route: string, status: int, reason: string, target: ?int, users_id: int, channel: string} $event
    */
   public function logApiCall(array $event): void {
      Toolbox::logInFile('plugin_nextool_' . $this->getModuleKey(), sprintf(
         "[api%s] %s %s %s -> %d%s (usuário %d%s)\n",
         ($event['channel'] ?? 'http') === 'http' ? '' : ':' . $event['channel'],
         $event['phase'] ?? '',
         $event['verb'] ?? '',
         $event['route'] ?? '',
         (int) ($event['status'] ?? 0),
         ($event['reason'] ?? '') !== '' ? ' ' . $event['reason'] : '',
         (int) ($event['users_id'] ?? 0),
         isset($event['target']) ? ', alvo ' . (int) $event['target'] : ''
      ));
   }

   /**
    * Retorna registro de menu para o plugin base registrar no GLPI (hook menu_toadd).
    * Módulos que desejam adicionar um menu na barra principal devem sobrescrever e
    * retornar ['key' => string, 'class' => string]. A classe deve implementar
    * getMenuName() e getMenuContent().
    *
    * Com `key => 'nextools'` a classe define o item do PRÓPRIO módulo no menu NexTool
    * (em vez do item genérico da página standalone): o getMenuContent() devolve
    * `title`, `page`, `icon` e opcionalmente `links` (botões do breadcrumb), ou false
    * para esconder. As páginas do módulo passam `Html::header($t, $url, 'nextools',
    * 'module_<chave>')` para o breadcrumb "Home > NexTool > <Módulo>" e os botões.
    *
    * @return array{key: string, class: string}|null null se o módulo não possui menu
    */
   public function getMenuRegistration(): ?array {
      return null;
   }

   /**
    * Indica se o módulo tem catálogo próprio (CRUD de itens de configuração).
    * Quando true, a coluna "Gerenciar itens" aparece na matriz de administração.
    * Módulos com registros próprios (contratos, instâncias, sinônimos...) sobrescrevem.
    *
    * @return bool
    */
   public function hasCatalog(): bool {
      return false;
   }

   /**
    * Declara os bits de USABILIDADE deste módulo (colunas à esquerda na matriz, azuis).
    * Ver spec normativa: plugins/nextool/PERMISSIONS.md.
    *
    * Default = apenas ACCESS ("Acessar o recurso"). Cada módulo sobrescreve ESTE método
    * para adicionar suas ações de uso (faixa 1<<10 .. 1<<19) e/ou renomear o rótulo do
    * ACCESS, aplicando a regra do "Ver" (nunca genérico). A ordem declarada aqui é a
    * ordem das colunas de usabilidade na tela.
    *
    *   public const REGISTER = 1 << 10;
    *   public function getUsabilityRights(): array {
    *      return [
    *         PluginNextoolPermissionManager::ACCESS => __('Ver estoque', 'nextool_x'),
    *         self::REGISTER => __('Registrar saída', 'nextool_x'),
    *      ];
    *   }
    *
    * @return array<int,string|array{short:string,long:string}> Mapa bit => rótulo
    */
   public function getUsabilityRights(): array {
      return [PluginNextoolPermissionManager::ACCESS => __('Acessar o recurso', 'nextool')];
   }

   /**
    * Colunas (bits) do direito deste módulo na tela de perfil (formato P1):
    * USABILIDADE (esquerda, azul) + ADMINISTRAÇÃO fixa (direita, âmbar).
    * Ver spec normativa: plugins/nextool/PERMISSIONS.md.
    *
    * NÃO sobrescreva este método: declare a usabilidade em getUsabilityRights() e,
    * se o módulo tem catálogo próprio, hasCatalog(). A ordem uso|admin e o contrato
    * de administração (Configurar, [Gerenciar itens], Ativar/Desativar, Atualizar,
    * Desinstalar, Ver logs, Apagar dados) ficam garantidos aqui para os 36 módulos.
    *
    * @return array<int,string|array{short:string,long:string}> Mapa bit => rótulo
    */
   public function getProfileRights(): array {
      // Ordem de INSERCAO define a ordem das colunas (bits >= 1024): usabilidade
      // (azul) -> administracao propria do modulo (ambar) -> bloco fixo (ambar).
      $rights = $this->getUsabilityRights();

      foreach ($this->getModuleAdminRights() as $bit => $label) {
         $bit = (int) $bit;
         // Guarda fail-closed: o modulo NAO pode redefinir o bloco fixo nem o ACCESS
         // (o catalogo le esses bits posicionalmente nos ~39 modulos). Colisao em
         // uniao de arrays apagaria a coluna em silencio.
         $reservado = PluginNextoolPermissionManager::ACCESS
            | PluginNextoolPermissionManager::CONFIGURE | PluginNextoolPermissionManager::MANAGE_ITEMS
            | PluginNextoolPermissionManager::TOGGLE | PluginNextoolPermissionManager::MOD_UPDATE
            | PluginNextoolPermissionManager::UNINSTALL | PluginNextoolPermissionManager::VIEW_LOGS
            | PluginNextoolPermissionManager::PURGE_DATA;
         if ($bit & $reservado) {
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[PERMISSOES] modulo %s declarou bit reservado (%d) em getModuleAdminRights - ignorado',
               $this->getModuleKey(), $bit
            ) . "\n");
            continue;
         }
         if (!isset($rights[$bit])) {
            $rights[$bit] = $label;
         }
      }

      $admin = PluginNextoolPermissionManager::getAdminRightLabels($this->hasCatalog());
      // Rótulo próprio da coluna Gerenciar itens (nextool-dev#320): só o TEXTO muda; o bit e a posição são os do
      // bloco fixo, que o catálogo lê posicionalmente. Rótulo inválido = o padrão da base.
      if (isset($admin[PluginNextoolPermissionManager::MANAGE_ITEMS])) {
         $label = $this->getManageItemsLabel();
         if (is_string($label) && trim($label) !== '') {
            $admin[PluginNextoolPermissionManager::MANAGE_ITEMS] = $label;
         } elseif (is_array($label) && is_string($label['short'] ?? null) && trim($label['short']) !== ''
            && is_string($label['long'] ?? null) && trim($label['long']) !== '') {
            $admin[PluginNextoolPermissionManager::MANAGE_ITEMS] = ['short' => $label['short'], 'long' => $label['long']];
         }
      }
      return $rights + $admin;
   }

   /**
    * Rótulo da coluna "Gerenciar itens" (MANAGE_ITEMS) deste módulo na tela de perfil (nextool-dev#320). Só vale com
    * hasCatalog() = true. Muda apenas o texto: o bit e a posição continuam os do bloco fixo.
    *
    * @return string|array{short:string,long:string}|null null = "Gerenciar itens" (padrão da base)
    */
   public function getManageItemsLabel() {
      return null;
   }

   /**
    * Bits (basta um) que fazem o catálogo e o submenu Nextools OFERECER a configuração do módulo (nextool-dev#319).
    * Padrão: getViewMask(), comportamento de antes. Módulo cuja página de configuração exige administração declara a
    * máscara que a própria página exige, senão quem só usa o módulo vê o botão e recebe "sem permissão".
    */
   public function getConfigViewMask(): int {
      return $this->getViewMask();
   }

   /**
    * Bits de ADMINISTRACAO PROPRIOS do modulo (familia ambar/laranja), alem do bloco
    * fixo da base. Use para o par "Ver <menu>" / "Gerenciar <menu>" quando o modulo
    * tem console com varias telas. Bits permitidos: faixa livre de uso (1<<10..1<<19)
    * e a faixa alta MODULE_ADMIN_EXTRA_MASK (1<<27..1<<30). NUNCA redeclarar o bloco
    * fixo (CONFIGURE/MANAGE_ITEMS/TOGGLE/MOD_UPDATE/UNINSTALL/VIEW_LOGS/PURGE_DATA).
    *
    * @return array<int,string|array{short:string,long:string}> Mapa bit => rotulo
    */
   public function getModuleAdminRights(): array {
      return [];
   }

   /**
    * Mascara que caracteriza "o perfil VE alguma coisa deste modulo" (menu NexTool e
    * porta de entrada do console). Default: o bit ACCESS. Modulos que aposentaram o
    * ACCESS generico em favor de um "Ver" por menu declaram aqui o OR dos seus VER.
    */
   public function getViewMask(): int {
      return PluginNextoolPermissionManager::ACCESS;
   }

   /**
    * Bits de USO que aparecem no perfil de interface SIMPLIFICADA (helpdesk).
    *
    * Default = vazio (opt-in): o módulo NÃO aparece no perfil simplificado. Um módulo
    * com função de requerente (autoatendimento) sobrescreve retornando SÓ o subconjunto
    * de bits de uso que o requerente realmente aciona no portal -- NUNCA bits de
    * administração/configuração (esses ficam exclusivos da interface central).
    *
    * Espelha o getRights($interface) do core do GLPI (ex.: Ticket::getRights('helpdesk'),
    * que remove UPDATE/DELETE/PURGE no simplificado). A tela de perfil (profile.class.php)
    * usa este método no lugar de getProfileRights() quando o perfil é de interface helpdesk.
    *
    * @return array<int,string|array{short:string,long:string}> Mapa bit => rótulo
    */
   public function getHelpdeskRights(): array {
      return [];
   }

   /**
    * Bits que um perfil helpdesk pode GUARDAR no banco, independentemente do estado de agora.
    *
    * O saneamento do upgrade (`PluginNextoolPermissionManager::cleanHelpdeskProfileRights()`) apaga o
    * que fica fora desta máscara. Default: as chaves de getHelpdeskRights(). Módulo cujo
    * getHelpdeskRights() depende de estado (vínculo com a nuvem, licença) sobrescreve com a máscara
    * FIXA: senão um upgrade num instante sem vínculo zera os bits de todos os perfis helpdesk, e
    * nada os devolve (whatsappbot na JMBA, 2026-11-05). O gate (canUse) segue usando o
    * getHelpdeskRights() do momento.
    */
   public function getHelpdeskRightsMask(): int {
      $mask = 0;
      foreach (array_keys($this->getHelpdeskRights()) as $bit) {
         $mask |= (int) $bit;
      }
      return $mask;
   }

   /**
    * Retorna itens de menu adicionais para o hook redefine_menus.
    *
    * Módulos que precisam de menu de primeiro nível na sidebar (fora do
    * submenu "Nextools") devem sobrescrever e retornar um array com a
    * estrutura do menu GLPI. O core itera sobre módulos ativos e injeta
    * os menus retornados.
    *
    * @return array|null null se não possui menu adicional, ou array com estrutura:
    *   ['menu_key' => string, 'menu' => [...estrutura GLPI...], 'position' => string (opcional)]
    *
    * `position` (base com nextool-dev#296): 'first', 'before:<menu_key>' ou 'after:<menu_key>'
    * (ex.: 'before:assets'). Ausente, inválida ou com alvo inexistente: fim do menu. Base antiga
    * ignora a chave e põe o menu no fim, então declará-la não exige subir o min_plugin_version.
    */
   public function getRedefineMenuItems(): ?array {
      return null;
   }

   /**
    * Retorna itens de menu para a interface simplificada (helpdesk).
    *
    * Módulos que precisam de atalho no menu do helpdesk sobrescrevem e retornam
    * [menu_key => ['default' => url, 'title' => string, 'icon' => string]].
    * O gate de permissão é responsabilidade do módulo (checar o próprio bit -
    * ex.: USE_HELPDESK_ACCESS - e retornar [] sem direito). Coletado por
    * plugin_nextool_redefine_menus() (hook.php) no ramo helpdesk.
    *
    * @return array<string, array{default: string, title: string, icon: string}>
    */
   public function getHelpdeskMenuItems(): array {
      return [];
   }

   /**
    * Hook executado após ativação do módulo.
    *
    * @return void
    */
   public function onEnable() {
      // Implementação opcional nos módulos filhos
   }

   /**
    * Hook executado após desativação do módulo.
    *
    * @return void
    */
   public function onDisable() {
      // Implementação opcional nos módulos filhos
   }

   /**
    * Assistente de primeira configuração (PluginNextoolSetupWizard): passos PRÓPRIOS do módulo, entre as Boas-vindas e o
    * "Quem pode usar"/Resumo que a base acrescenta. Vazio (padrão) = módulo sem assistente. Contrato no cabeçalho de
    * inc/setupwizard.class.php. Só aparece na instalação nova.
    *
    * @return array<int, array>
    */
   public function getSetupWizardSteps(): array {
      return [];
   }

   /** Versão do assistente (sobe quando os passos mudam de forma relevante). */
   public function getSetupWizardVersion(): int {
      return 1;
   }

   /**
    * Linhas do passo Resumo: [rótulo => valor], já traduzidas, com a configuração REAL gravada.
    *
    * @return array<string, string>
    */
   public function getSetupWizardSummary(): array {
      return [];
   }

   /**
    * Verifica se o módulo tem dependências
    * 
    * @return array Lista de módulos necessários (module_key)
    */
   public function getDependencies() {
      return [];
   }

   /**
    * Verifica pré-requisitos do módulo
    * Pode verificar extensões PHP, outras configurações, etc.
    * 
    * @return array ['success' => bool, 'message' => string]
    */
   public function checkPrerequisites() {
      return [
         'success' => true,
         'message' => ''
      ];
   }

   /**
    * Retorna configuração padrão do módulo
    * Útil para inicializar configurações na instalação
    * 
    * @return array Configuração padrão
    */
   public function getDefaultConfig() {
      return [];
   }

   /** @var array<string, array> Cache per-request de getConfig() por module_key (invalidado em saveConfig). */
   private static $configCache = [];

   /**
    * Invalida o memo per-request de getConfig().
    *
    * Público porque o ModuleManager precisa poder limpá-lo de fora: os dois
    * caches (este e o moduleRowCache do manager) guardam a mesma coluna `config`
    * e têm de ser invalidados em conjunto, senão uma leitura posterior no mesmo
    * request devolve valor obsoleto.
    *
    * @param string|null $moduleKey null limpa TUDO (usado em clearCache /
    *                               enable-disable, onde qualquer módulo pode ter
    *                               mudado).
    */
   public static function invalidateConfigCache(?string $moduleKey = null): void {
      if ($moduleKey === null) {
         self::$configCache = [];
         return;
      }
      unset(self::$configCache[$moduleKey]);
   }

   /**
    * Obtém configuração atual do módulo
    *
    * Memoizado por request: getConfig() é chamado em múltiplos pontos do mesmo
    * request (onInit, assets .js.php, handlers AJAX) - sem cache, cada chamada
    * repete o mesmo SELECT em glpi_plugin_nextool_main_modules. Mesmo padrão do
    * getEnabledFeaturesCache do módulo fixes. Invalidado em saveConfig().
    *
    * @return array Configuração do módulo
    */
   public function getConfig() {
      global $DB;

      $moduleKey = $this->getModuleKey();
      if (array_key_exists($moduleKey, self::$configCache)) {
         return self::$configCache[$moduleKey];
      }

      $defaults = $this->getDefaultConfig();

      // Fast-path: quando o ModuleManager já pré-carregou as linhas em bulk
      // (loadActiveModules -> preloadModuleRowCache, antes do loop de onInit),
      // a coluna `config` já está em memória e o SELECT abaixo seria uma
      // repetição unitária de leitura já feita. Retorna null quando NÃO houve
      // preload, e aí o caminho antigo roda intacto.
      $config = null;
      if (class_exists('PluginNextoolModuleManager')) {
         $preloaded = PluginNextoolModuleManager::getInstance()->getPreloadedRawConfig($moduleKey);
         if ($preloaded === false) {
            // Pré-carregado e o módulo não está na tabela: defaults, sem query.
            return self::$configCache[$moduleKey] = $defaults;
         }
         if (is_array($preloaded)) {
            $config = $preloaded;
         }
      }

      if ($config === null) {
         $iterator = $DB->request([
            'FROM'  => 'glpi_plugin_nextool_main_modules',
            'WHERE' => ['module_key' => $moduleKey],
            'LIMIT' => 1
         ]);

         if (!count($iterator)) {
            return self::$configCache[$moduleKey] = $defaults;
         }

         $data = $iterator->current();
         $decoded = json_decode($data['config'] ?? '{}', true);
         $config = is_array($decoded) ? $decoded : [];
      }

      // Mescla os defaults POR BAIXO do config persistido: chaves novas do
      // getDefaultConfig() (ex.: poll_enabled/sync_status adicionadas depois do
      // primeiro save) passam a valer o default em vez de ficarem silenciosamente
      // OFF. O config salvo continua sobrescrevendo os defaults (inclusive um 0
      // explicito, que o usuario setou de proposito, prevalece).
      return self::$configCache[$moduleKey] = array_merge($defaults, $config);
   }

   /** Duração máxima do modo diagnóstico (log_level=debug) a cada ativação. */
   public const DIAGNOSTIC_WINDOW_SECONDS = 86400;

   /**
    * Prazo do modo diagnóstico, aplicado no ÚNICO ponto de gravação da config: quem liga o
    * debug (select da aba, botão rápido) ganha 24 h; quem salva a config com o debug JÁ ligado
    * não renova o prazo (a tela antiga ainda mostra "Debug" depois de vencer); voltar ao Padrão
    * apaga o prazo. Só age quando o save mexe em `log_level`.
    *
    * @param array<string,mixed> $incoming
    * @param array<string,mixed>|null $row linha atual de glpi_plugin_nextool_main_modules
    * @return array<string,mixed>
    */
   private static function applyDiagnosticWindow(array $incoming, ?array $row): array {
      if (!array_key_exists('log_level', $incoming)) {
         return $incoming;
      }
      $persisted = json_decode((string) ($row['config'] ?? ''), true);
      $persisted = is_array($persisted) ? $persisted : [];
      // Eco da config lida no começo do request (handler que regrava a config inteira: aiassist,
      // glpisync, subtaskflow, workflow, whatsappbot, smartassign): nível e prazo iguais aos
      // gravados não são pedido de ligar nem de desligar. Sem isto, um prazo já vencido (antes da
      // limpeza do cron) ganhava mais 24 h só por salvar outra aba. Devolve como veio (os valores já
      // são os gravados): seguro também no save com `replace`, que não pode perder as chaves.
      if (array_key_exists('diagnostic_until', $incoming)
          && ($persisted['log_level'] ?? null) === $incoming['log_level']
          && (string) ($persisted['diagnostic_until'] ?? '') === (string) $incoming['diagnostic_until']) {
         return $incoming;
      }
      if ($incoming['log_level'] !== 'debug') {
         $incoming['diagnostic_until'] = '';
         return $incoming;
      }
      $max = time() + self::DIAGNOSTIC_WINDOW_SECONDS;
      $asked = isset($incoming['diagnostic_until']) && is_string($incoming['diagnostic_until'])
         ? strtotime($incoming['diagnostic_until']) : false;
      if ($asked !== false && $asked !== null && $asked > time()) {
         $incoming['diagnostic_until'] = date('Y-m-d H:i:s', min($asked, $max));
         return $incoming;
      }
      // "Já estava ligado" = debug com prazo NO FUTURO: depois de vencer, escolher Debug de novo religa.
      $wasOn = ($persisted['log_level'] ?? '') === 'debug'
         && is_string($persisted['diagnostic_until'] ?? null) && $persisted['diagnostic_until'] !== ''
         && (int) strtotime($persisted['diagnostic_until']) > time();
      $incoming['diagnostic_until'] = $wasOn ? $persisted['diagnostic_until'] : date('Y-m-d H:i:s', $max);
      return $incoming;
   }

   /**
    * Salva configuração do módulo.
    *
    * Por padrão faz MERGE (PATCH): as chaves passadas em $config sobrescrevem as
    * persistidas e as chaves NÃO passadas permanecem intactas. Isso corrige a perda
    * de dados quando o módulo tem varias abas/handlers que salvam subconjuntos
    * disjuntos da config (antes, salvar uma aba zerava as chaves da outra porque o
    * json_encode substituía a coluna inteira). O merge é feito sobre o config
    * PERSISTIDO cru, nao sobre getConfig(), para nao congelar os defaults no banco -
    * a semântica de "defaults por baixo" do getConfig() e preservada.
    *
    * @param array $config  Configuração a salvar (parcial ou completa)
    * @param bool  $replace true substitui a config inteira (comportamento antigo).
    *                       Default false (merge). Nenhum handler atual precisa de
    *                       replace; o parâmetro existe como válvula de escape.
    * @return bool True se salvou com sucesso
    */
   public function saveConfig($config, $replace = false) {
      global $DB;

      if (!$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         return false;
      }

      // Ler, mesclar e gravar numa vez só por módulo: tela, cron e cursores de sincronização gravam no mesmo
      // JSON, e o último repunha o valor antigo das chaves do outro. Sem a trava em 5 s (ou banco sem
      // GET_LOCK), grava assim mesmo, como antes.
      require_once NEXTOOL_PHP_DIR . '/inc/jobdispatcher.class.php';
      $trava = 'nxcfg_' . substr(md5((string) ($DB->dbdefault ?? '') . '|' . $this->getModuleKey()), 0, 24);
      $travado = PluginNextoolJobDispatcher::tryLock($trava, 5) === true;
      try {
         return $this->mergeAndStoreConfig($config, $replace);
      } finally {
         if ($travado) {
            PluginNextoolJobDispatcher::unlock($trava);
         }
      }
   }

   /** Corpo do saveConfig(), já sob a trava do módulo. */
   private function mergeAndStoreConfig($config, $replace) {
      global $DB;

      // Invalida os DOIS caches per-request que guardam a config deste módulo:
      // o memo local de getConfig() e a linha pré-carregada no ModuleManager.
      // Precisam cair juntos - a partir do momento em que getConfig() passou a
      // poder ler do moduleRowCache, invalidar só um devolveria config velha na
      // próxima leitura DO MESMO request (padrão read-after-write que o
      // pendingsurvey exercita em ensureViewVersion()).
      self::invalidateConfigCache($this->getModuleKey());
      if (class_exists('PluginNextoolModuleManager')) {
         PluginNextoolModuleManager::getInstance()->invalidateModuleRow($this->getModuleKey());
      }

      $iterator = $DB->request([
         'FROM'  => 'glpi_plugin_nextool_main_modules',
         'WHERE' => ['module_key' => $this->getModuleKey()],
         'LIMIT' => 1
      ]);

      // GLPI 10: o valor de formulário chega escapado pelo core, e o JSON era gravado sem escape. Acento virava
      // `u00e1`, apóstrofo derrubava o UPDATE e aspas deixavam o JSON inválido: aí o getConfig() voltava aos
      // defaults e o save seguinte, com merge sobre `[]`, apagava as outras chaves. Agora o que chega é desfeito
      // para o formato cru (o que está no banco já é cru) e a linha final é escapada. No GLPI 11 nada muda.
      $config = PluginNextoolDbCompat::unescapeIncoming($config);
      if (is_array($config)) {
         $config = self::applyDiagnosticWindow($config, count($iterator) ? $iterator->current() : null);
      }

      $now = date('Y-m-d H:i:s');
      if (count($iterator)) {
         if (!$replace) {
            // Merge sobre o persistido cru: preserva chaves de outras abas/handlers.
            $row       = $iterator->current();
            $bruto     = (string) ($row['config'] ?? '');
            $persisted = json_decode($bruto !== '' ? $bruto : '{}', true);
            if (!is_array($persisted) && $bruto !== '' && $bruto !== 'null') {
               // Config gravada ilegível (JSON inválido de antes desta correção): o merge sai sobre `[]`. Fica
               // registrado para o suporte saber por que as outras chaves voltaram ao padrão.
               Toolbox::logInFile('plugin_nextool', sprintf(
                  "[CONFIG] %s: a config gravada não é JSON válido (%d bytes); as chaves não enviadas neste save voltam ao padrão\n",
                  $this->getModuleKey(), strlen($bruto)
               ));
            }
            $config    = array_merge(is_array($persisted) ? $persisted : [], $config);
         }
         return $DB->update(
            'glpi_plugin_nextool_main_modules',
            PluginNextoolDbCompat::row([
               'config' => json_encode($config),
               'date_mod' => $now
            ]),
            ['module_key' => $this->getModuleKey()]
         );
      }

      // Sem registro: cria linha para persistir a config (ex.: módulo acessado antes do install/catálogo)
      return $DB->insert(
         'glpi_plugin_nextool_main_modules',
         PluginNextoolDbCompat::row([
            'module_key'         => $this->getModuleKey(),
            'name'               => $this->getName(),
            'config'             => json_encode($config),
            'is_installed'       => 0,
            'is_enabled'         => 0,
            'is_available'       => 0,
            'billing_tier'        => $this->getBillingTier(),
            'date_creation'      => $now,
            'date_mod'           => $now,
         ])
      );
   }

   /**
    * Verifica se módulo está instalado
    * 
    * @return bool True se está instalado
    */
   public function isInstalled() {
      return PluginNextoolModuleManager::getInstance()->isInstalled($this->getModuleKey());
   }

   /**
    * Verifica se módulo está ativo.
    * Delega ao ModuleManager para reuso do moduleRowCache.
    *
    * @return bool True se está ativo
    */
   public function isEnabled() {
      return PluginNextoolModuleManager::getInstance()->isEnabled($this->getModuleKey());
   }

   /**
    * Retorna caminho físico base do módulo
    * Detecta automaticamente se está na nova estrutura (modules/[nome]/) ou antiga (inc/modules/[nome]/)
    * 
    * @return string Caminho físico completo do diretório do módulo
    */
   protected function getModulePath() {
      // Memoizado por instancia: e chamado por getVersion(), getAssetFv() (2x por
      // asset), getJsPath/getCssPath, getAjaxPath, getSqlPath e loadModuleLang() --
      // cada chamada criava um ReflectionClass novo (nextool-dev#249).
      if ($this->nxModulePathCache !== null) {
         return $this->nxModulePathCache;
      }
      $reflection = new ReflectionClass($this);
      $classFile = $reflection->getFileName();
      $classDir = dirname($classFile);
      
      // Se arquivo está em [modulo]/inc/[modulo].class.php (nova estrutura)
      // Volta 2 níveis: inc/ -> [modulo]/
      if (basename($classDir) === 'inc') {
         return $this->nxModulePathCache = dirname($classDir);
      }
      
      // Se arquivo está em inc/modules/[modulo]/[modulo].class.php (estrutura antiga)
      // O diretório atual já é o módulo
      return $this->nxModulePathCache = $classDir;
   }

   /** @var string|null Cache do caminho fisico do modulo (getModulePath) */
   private $nxModulePathCache = null;

   /**
    * Retorna caminho web para arquivo front-end do módulo
    * 
    * Usa o roteador central em front/modules.php para evitar problemas
    * com o roteamento do Symfony no GLPI 11.
    * 
    * @param string $filename Nome do arquivo (ex: 'helloworld.php')
    * @return string Caminho web completo através do roteador
    */
   protected function getFrontPath($filename) {
      $moduleKey = $this->getModuleKey();
      
      // Usa roteador central para evitar problemas com Symfony
      // Formato: /plugins/nextool/front/modules.php?module=[key]&file=[filename]
      return PluginNextoolCompat::webDir() . '/front/modules.php?module=' . urlencode($moduleKey) . '&file=' . urlencode($filename);
   }

   /**
    * Retorna caminho web para arquivo AJAX do módulo
    * 
    * @param string $filename Nome do arquivo (ex: 'endpoint.php')
    * @return string Caminho web completo
    */
   protected function getAjaxPath($filename) {
      $modulePath = $this->getModulePath();
      // Roteador central para AJAX (funciona com módulos em files/_plugins/nextool/modules/)
      if (is_dir($modulePath . '/ajax')) {
         return PluginNextoolCompat::webDir() . '/ajax/module_ajax.php?module=' . urlencode($this->getModuleKey()) . '&file=' . urlencode($filename);
      }
      return PluginNextoolCompat::webDir() . '/ajax/modules/' . $filename;
   }

   /**
    * Retorna caminho web para arquivo CSS do módulo (através do roteador genérico)
    * 
    * Usa o roteador genérico em front/module_assets.php para evitar problemas
    * com o roteamento do Symfony no GLPI 11.
    * 
    * O roteador é genérico e funciona com qualquer módulo, não requer arquivos
    * específicos fora da pasta do módulo.
    * 
    * @param string $filename Nome do arquivo CSS.php (ex: '[module_key].css.php')
    * @return string Caminho web relativo ao plugin para uso em hooks do GLPI
    */
   protected function getCssPath($filename, array $extraFactors = []) {
      $moduleKey = $this->getModuleKey();

      // Usa roteador genérico module_assets.php
      // Formato: front/module_assets.php?module=[key]&file=[filename]
      // O roteador serve o arquivo CSS do módulo sem passar pelo roteamento do Symfony
      return 'front/module_assets.php?module=' . urlencode($moduleKey) . '&file=' . urlencode($filename) . '&fv=' . $this->getAssetFv($filename, $extraFactors);
   }

   /**
    * Retorna caminho web para arquivo JS do módulo (através do roteador genérico)
    * 
    * Usa o roteador genérico em front/module_assets.php para evitar problemas
    * com o roteamento do Symfony no GLPI 11.
    * 
    * O roteador é genérico e funciona com qualquer módulo, não requer arquivos
    * específicos fora da pasta do módulo.
    * 
    * @param string $filename Nome do arquivo JS.php (ex: '[module_key].js.php')
    * @return string Caminho web relativo ao plugin para uso em hooks do GLPI
    */
   protected function getJsPath($filename, array $extraFactors = []) {
      $moduleKey = $this->getModuleKey();

      // Usa roteador genérico module_assets.php
      // Formato: front/module_assets.php?module=[key]&file=[filename]
      // O roteador serve o arquivo JS do módulo sem passar pelo roteamento do Symfony
      return 'front/module_assets.php?module=' . urlencode($moduleKey) . '&file=' . urlencode($filename) . '&fv=' . $this->getAssetFv($filename, $extraFactors);
   }

   /**
    * Stamp de cache-busting (`fv`) por filemtime do asset (em front/). Necessário porque o `v` que o
    * GLPI anexa às URLs de JS/CSS é a versão do PLUGIN -- NÃO muda em edição de runtime (dev) nem em
    * hotfix sem bump, então o browser/proxy/CDN serve a versão velha. O `fv` (mtime do arquivo) muda a
    * CADA edição do asset, então um deploy chega ao usuário no próximo carregamento de página, SEM
    * precisar de hard reload. Vale p/ todos os módulos (este helper é do BaseModule).
    *
    * $extraFactors: fatores ADICIONAIS de variação do conteúdo gerado (idioma, interface,
    * flags de config). Assets .js.php/.css.php que embutem strings i18n ou config DEVEM
    * incluir esses fatores - a URL passa a mudar quando o conteúdo muda, o que permite
    * `Cache-Control: max-age` longo sem servir conteúdo stale (padrão fixes HI-01).
    *
    * @param string $filename     Nome do arquivo (ex: '[module_key].js.php')
    * @param array  $extraFactors Fatores extras de variação (strings/escalares)
    * @return string stamp curto (12 hex)
    */
   protected function getAssetFv($filename, array $extraFactors = []) {
      $path = $this->getModulePath() . '/front/' . $filename;
      $ver  = method_exists($this, 'getVersion') ? (string) $this->getVersion() : '';
      $extra = empty($extraFactors) ? '' : '|' . implode('|', array_map('strval', $extraFactors));
      return substr(md5($ver . '|' . (@filemtime($path) ?: '0') . $extra), 0, 12);
   }

   /**
    * Fatores de variação por SESSÃO para assets que embutem strings i18n ou
    * dependem da interface/permissões do usuário: [idioma, interface, perfil].
    * O perfil ativo entra porque assets com gate de permissão server-side
    * (ex.: timeline-button) geram conteúdo diferente por perfil - trocar de
    * perfil muda a URL e invalida o cache do browser na hora.
    * Combinar com getAssetFv()/getJsPath() - ex.: getJsPath('x.js.php',
    * array_merge($this->getSessionAssetFactors(), [$flagDeConfig])).
    *
    * @return array{0: string, 1: string, 2: string}
    */
   protected function getSessionAssetFactors(): array {
      return [
         (string) ($_SESSION['glpilanguage'] ?? ''),
         (string) ($_SESSION['glpiactiveprofile']['interface'] ?? ''),
         (string) ($_SESSION['glpiactiveprofile']['id'] ?? ''),
      ];
   }

   /**
    * Gate de registro de asset por página: true se a REQUEST_URI atual contém
    * algum dos fragmentos informados. Permite registrar add_javascript/add_css
    * SOMENTE nas páginas onde o asset é usado (ex.: timeline button só em
    * ticket.form.php), evitando o bootstrap do request de asset em todas as
    * outras páginas. Os early-returns client-side dos JS continuam valendo
    * como cinto de segurança. Em contexto sem REQUEST_URI (CLI/cron) retorna
    * false - assets de página não fazem sentido lá.
    *
    * @param array $needles Fragmentos de URI (ex.: ['ticket.form.php', '/Ticket/'])
    * @return bool
    */
   protected function isRequestForPage(array $needles): bool {
      $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
      if ($uri === '') {
         return false;
      }
      foreach ($needles as $needle) {
         if ($needle !== '' && strpos($uri, (string) $needle) !== false) {
            return true;
         }
      }
      return false;
   }

   /**
    * Retorna caminho físico para arquivo dentro do diretório inc/ do módulo
    * 
    * @param string $filename Nome do arquivo (ex: 'class.config.php', 'helper.php')
    * @return string Caminho físico completo
    */
   protected function getIncPath($filename) {
      $modulePath = $this->getModulePath();
      
      // Nova estrutura: modules/[nome]/inc/[arquivo]
      return $modulePath . '/inc/' . $filename;
   }

   /**
    * Retorna caminho físico para arquivo SQL do módulo
    * 
    * @param string $filename Nome do arquivo SQL (ex: 'install.sql', 'uninstall.sql')
    * @return string Caminho físico completo
    */
   protected function getSqlPath($filename) {
      $modulePath = $this->getModulePath();
      
      // Nova estrutura: modules/[nome]/sql/[arquivo]
      $sqlDir = $modulePath . '/sql';
      
      if (is_dir($sqlDir)) {
         return $sqlDir . '/' . $filename;
      }
      
      // Se não existe diretório sql/, retorna null
      return null;
   }

   /**
    * Executa um arquivo SQL do módulo
    * 
    * Lê o arquivo SQL, remove comentários de linha única (--),
    * divide em comandos por ponto-e-vírgula e executa cada um.
    * 
    * @param string $filename Nome do arquivo SQL (ex: 'install.sql')
    * @return bool True se executou com sucesso, False em caso de erro
    */
   protected function executeSqlFile($filename) {
      global $DB;

      $sqlPath = $this->getSqlPath($filename);

      if (!$sqlPath || !file_exists($sqlPath)) {
         // Arquivo não existe, não é erro (módulo pode não ter SQL)
         return true;
      }

      // GLPI 11: usar runFile do framework em vez de doQuery em SQL bruto.
      // doQuery() lança RuntimeException em erro SQL e runFile() não captura --
      // sem este try/catch, qualquer statement inválido vira HTTP 500 bruto no
      // endpoint AJAX em vez de "Falha ao executar instalação" na UI.
      try {
         $ok = $DB->runFile($sqlPath);
         if (!$ok) {
            // GLPI 10: runFile() não lança -- registra o erro e devolve false. Captura o
            // texto do driver para a assinatura do backoff (#248) e o aviso ao admin.
            $driverError = method_exists($DB, 'error') ? trim((string) $DB->error()) : '';
            $this->lastSqlError = $driverError !== ''
               ? $driverError
               : sprintf('runFile(%s) retornou false', $filename);
         }
         return $ok;
      } catch (\Throwable $e) {
         $this->lastSqlError = $e->getMessage();
         Toolbox::logInFile(
            'plugin_nextool',
            sprintf(
               '[SQL] Falha ao executar %s do módulo %s: %s',
               $filename,
               $this->getModuleKey(),
               $e->getMessage()
            ) . "\n"
         );
         return false;
      }
   }

   /**
    * Executa um statement DDL com compat GLPI 10.0.0-10.0.6.
    *
    * doQuery() existe a partir do GLPI 10.0.7; nas versões 10.0.0-10.0.6
    * (dentro do MIN suportado pelo artefato único) só há query(). O
    * method_exists é o próprio guard de versão -- em GLPI 11 e 10.0.7+
    * cai sempre em doQuery. Não captura exceção: cada helper DDL abaixo
    * já tem o seu próprio try/catch.
    *
    * @param string $sql
    * @return mixed Result do driver (usado por indexExists via numrows)
    */
   protected function execDdl(string $sql) {
      global $DB;
      // Metodo DDL resolvido em runtime: doQuery (GLPI 11 e GLPI 10.0.7+) ou o metodo legado
      // do GLPI 10.0.0-10.0.6. Chamada por nome dinamico -> comportamento identico; o
      // method_exists e o proprio guard de versao (em GLPI 11 cai sempre em doQuery).
      $ddlMethod = method_exists($DB, 'doQuery') ? 'doQuery' : 'query';
      return $DB->$ddlMethod($sql);
   }

   /**
    * Adiciona coluna se não existir (portável MySQL/MariaDB).
    *
    * `ALTER TABLE ... ADD COLUMN IF NOT EXISTS` é extensão exclusiva do MariaDB;
    * MySQL 8 rejeita com erro 1064. Este helper faz o check via $DB->fieldExists()
    * e roda um ADD COLUMN simples -- funciona em ambos os SGBDs.
    *
    * @param string $table      Nome da tabela
    * @param string $column     Nome da coluna
    * @param string $definition Definição SQL da coluna (ex: "tinyint NOT NULL DEFAULT 1 AFTER `foo`")
    * @return bool True se a coluna existe ao final (criada agora ou já existente)
    */
   protected function addColumnIfNotExists(string $table, string $column, string $definition): bool {
      global $DB;

      if (!$DB->tableExists($table)) {
         return false;
      }
      if ($DB->fieldExists($table, $column, false)) {
         return true;
      }

      try {
         $this->execDdl(sprintf(
            'ALTER TABLE `%s` ADD COLUMN `%s` %s',
            $table,
            $column,
            $definition
         ));
         return true;
      } catch (\Throwable $e) {
         Toolbox::logInFile(
            'plugin_nextool',
            sprintf('[SQL] addColumnIfNotExists(%s.%s) falhou: %s', $table, $column, $e->getMessage()) . "\n"
         );
         return false;
      }
   }

   /**
    * Remove coluna se existir (portável MySQL/MariaDB).
    *
    * @param string $table  Nome da tabela
    * @param string $column Nome da coluna
    * @return bool True se a coluna não existe ao final
    */
   protected function dropColumnIfExists(string $table, string $column): bool {
      global $DB;

      if (!$DB->tableExists($table) || !$DB->fieldExists($table, $column, false)) {
         return true;
      }

      try {
         $this->execDdl(sprintf('ALTER TABLE `%s` DROP COLUMN `%s`', $table, $column));
         return true;
      } catch (\Throwable $e) {
         Toolbox::logInFile(
            'plugin_nextool',
            sprintf('[SQL] dropColumnIfExists(%s.%s) falhou: %s', $table, $column, $e->getMessage()) . "\n"
         );
         return false;
      }
   }

   /**
    * Verifica se um índice existe na tabela (portável MySQL/MariaDB).
    *
    * O DBmysql do GLPI não expõe indexExists(); SHOW INDEX funciona em ambos.
    *
    * @param string $table   Nome da tabela
    * @param string $keyName Nome do índice
    * @return bool
    */
   protected function indexExists(string $table, string $keyName): bool {
      global $DB;

      try {
         $result = $this->execDdl(sprintf(
            "SHOW INDEX FROM `%s` WHERE Key_name = '%s'",
            $table,
            $DB->escape($keyName)
         ));
         return $result && $DB->numrows($result) > 0;
      } catch (\Throwable $e) {
         return false;
      }
   }

   /**
    * Adiciona índice se não existir (portável MySQL/MariaDB).
    *
    * `ADD INDEX IF NOT EXISTS` é extensão exclusiva do MariaDB.
    *
    * @param string $table         Nome da tabela
    * @param string $keyName       Nome do índice
    * @param string $keyDefinition Definição completa (ex: "INDEX `idx_x` (`a`,`b`)" ou "UNIQUE KEY `uniq_y` (`c`)")
    * @return bool True se o índice existe ao final
    */
   protected function addKeyIfNotExists(string $table, string $keyName, string $keyDefinition): bool {
      global $DB;

      if (!$DB->tableExists($table)) {
         return false;
      }
      if ($this->indexExists($table, $keyName)) {
         return true;
      }

      try {
         $this->execDdl(sprintf('ALTER TABLE `%s` ADD %s', $table, $keyDefinition));
         return true;
      } catch (\Throwable $e) {
         Toolbox::logInFile(
            'plugin_nextool',
            sprintf('[SQL] addKeyIfNotExists(%s.%s) falhou: %s', $table, $keyName, $e->getMessage()) . "\n"
         );
         return false;
      }
   }

   /**
    * Remove índice se existir (portável MySQL/MariaDB).
    *
    * `DROP INDEX IF EXISTS` em ALTER TABLE é extensão exclusiva do MariaDB.
    *
    * @param string $table   Nome da tabela
    * @param string $keyName Nome do índice
    * @return bool True se o índice não existe ao final
    */
   protected function dropKeyIfExists(string $table, string $keyName): bool {
      global $DB;

      if (!$DB->tableExists($table) || !$this->indexExists($table, $keyName)) {
         return true;
      }

      try {
         $this->execDdl(sprintf('ALTER TABLE `%s` DROP INDEX `%s`', $table, $keyName));
         return true;
      } catch (\Throwable $e) {
         Toolbox::logInFile(
            'plugin_nextool',
            sprintf('[SQL] dropKeyIfExists(%s.%s) falhou: %s', $table, $keyName, $e->getMessage()) . "\n"
         );
         return false;
      }
   }

   /**
    * Executa arquivo install.sql do módulo (se existir)
    * 
    * Método helper para facilitar uso nos métodos install()
    * 
    * @return bool True se executou com sucesso ou arquivo não existe
    */
   protected function executeInstallSql() {
      return $this->executeSqlFile('install.sql');
   }

   /**
    * Executa arquivo uninstall.sql do módulo (se existir).
    *
    * NUNCA chame este método em uninstall(). É exclusivo de purgeData().
    * O botão "Apagar dados" chama purgeData(), que chama este método e faz o
    * ModuleManager dropar as tabelas. Em uninstall() os dados devem permanecer.
    *
    * @return bool True se executou com sucesso ou arquivo não existe
    */
   protected function executeUninstallSql() {
      return $this->executeSqlFile('uninstall.sql');
   }
}
