<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Base Audit Log
 * -------------------------------------------------------------------------
 * Classe abstract com helpers compartilhados pelas várias trilhas de
 * auditoria do plugin (EventLog -- log unificado da base --, CoreUpdateLog
 * e os logs dos módulos). Centraliza:
 *  - resolução implícita de user_id via Session
 *  - resolução de source_ip via REMOTE_ADDR
 *  - encode condicional JSON para campos que aceitam array
 *  - truncamento null-safe para campos com tamanho fixo
 *  - emissão de Log::history quando o GLPI tiver a API disponível
 *  - de-para de ação administrativa: computeChanges() / logChanges() (#327)
 *
 * As subclasses continuam responsáveis por declarar `getTable()` e
 * implementar seu próprio `log()` (cada trilha tem colunas distintas).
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

require_once __DIR__ . '/compat.class.php';

// Corpo na trait, classe abstrata declarada condicionalmente no fim do arquivo: ver
// inc/config.class.php. As subclasses (base e módulos) continuam `extends PluginNextoolBaseAuditLog`.
trait PluginNextoolBaseAuditLogBody {

   public function __construct() {
      parent::__construct();
      // GLPI 11: getItemTypeForTable() só aceita a classe se o ARQUIVO dela estiver
      // sob GLPI_ROOT / marketplace / plugin_doc. As classes de log de MÓDULO vivem em
      // GLPI_VAR_DIR/_plugins/nextool/modules/... (runtime), fora desses paths, então a
      // resolução tabela->itemtype devolve null e o Search estoura no giveItem
      // (getItemForItemtype(null)). Primamos o cache reverso $CFG_GLPI['glpiitemtypetables']:
      // o Search faz `new static()` em searchOptions() ANTES do render, então quando o
      // giveItem chama getItemTypeForTable() já há cache-hit. Vale para todos os módulos.
      //
      // Gravação DIRETA, não via getTableForItemType(): a partir do GLPI 11.0.11 ela só
      // grava o cache reverso quando a tabela tem o nome "esperado" para a classe
      // (`_<mod>_log` != `_<mod>logs`), e a grade estourava em getClassForItemtype(null)
      // assim que tinha uma linha. As duas chaves existem também no GLPI 10.
      global $CFG_GLPI;
      $table = static::getTable();
      $CFG_GLPI['glpitablesitemtype'][static::class] = $table;
      $CFG_GLPI['glpiitemtypetables'][$table]        = static::class;
   }

   /**
    * Resolve user_id: usa o valor passado explicitamente, ou cai para Session::getLoginUserID().
    */
   protected static function resolveUserId(?int $explicit = null): ?int {
      if ($explicit !== null) {
         return $explicit;
      }
      if (class_exists('Session')) {
         $sessionUser = Session::getLoginUserID();
         return $sessionUser ? (int)$sessionUser : null;
      }
      return null;
   }

   /**
    * Resolve source_ip: usa explicito, ou cai para REMOTE_ADDR.
    */
   protected static function resolveSourceIp(?string $explicit = null): ?string {
      if ($explicit !== null && $explicit !== '') {
         return $explicit;
      }
      return $_SERVER['REMOTE_ADDR'] ?? null;
   }

   /**
    * Encoda como JSON se for array, caso contrário devolve o valor inalterado (incluindo null).
    */
   protected static function jsonEncodeIfArray(mixed $value): mixed {
      if (is_array($value)) {
         // array_values() SÓ para listas sequenciais (normaliza chaves esparsas).
         // Mapas associativos (ex.: 'details' com chaves nomeadas) preservam as
         // chaves -- senão formatDetails() exibe índices numéricos em vez dos nomes.
         $encodable = array_is_list($value) ? array_values($value) : $value;
         return json_encode($encodable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      }
      return $value;
   }

   /**
    * Trunca string para $max caracteres preservando null.
    */
   protected static function truncate(mixed $value, int $max): ?string {
      if ($value === null) {
         return null;
      }
      return substr((string)$value, 0, $max);
   }

   /**
    * De-para entre dois estados: devolve só o que mudou, como
    * `chave => ['from' => antigo, 'to' => novo]`.
    *
    * - Só as chaves de `$after` entram (o que a ação gravou); ausente em `$before` vira `null`.
    * - Compara pelo texto: `10` e `"10"` são iguais, `null` e `''` também. Array e objeto são
    *   comparados pelo JSON.
    *
    * @param array<string|int, mixed> $before estado antes de gravar
    * @param array<string|int, mixed> $after  estado gravado
    * @return array<string, array{from: mixed, to: mixed}>
    */
   public static function computeChanges(array $before, array $after): array {
      $changes = [];
      foreach ($after as $key => $to) {
         $from = $before[$key] ?? null;
         if (self::changeComparable($from) !== self::changeComparable($to)) {
            $changes[(string)$key] = ['from' => $from, 'to' => $to];
         }
      }
      return $changes;
   }

   /**
    * Registra uma ação administrativa com o de-para do que mudou. O detalhe gravado é
    * `$extra + ['changes' => {...}]`; salvar sem mudança também fica no log (quem e quando),
    * com `changes` vazio e `no_changes: true`.
    *
    * A gravação passa por writeChangeLog(): a trilha cujo `log()` não tem a forma
    * `log(string $action, $detail)` sobrescreve aquele método, não este.
    *
    * @param array<string|int, mixed> $before estado antes de gravar
    * @param array<string|int, mixed> $after  estado gravado
    * @param array<string, mixed>     $extra  contexto (ex.: itilcategories_id), vem antes do diff
    */
   public static function logChanges(string $action, array $before, array $after, array $extra = []): bool {
      return static::writeChangeLog($action, static::buildChangesDetail($before, $after, $extra));
   }

   /**
    * Monta o detalhe do registro de de-para: `$extra + ['changes' => {...}]`, com
    * `no_changes: true` quando nada mudou. Fonte única do formato, usada pelo logChanges()
    * daqui e pelo da PluginNextoolBaseObservability.
    *
    * @param array<string|int, mixed> $before
    * @param array<string|int, mixed> $after
    * @param array<string, mixed>     $extra
    * @return array<string, mixed>
    */
   public static function buildChangesDetail(array $before, array $after, array $extra = []): array {
      $changes = static::computeChanges($before, $after);
      // `changes` e `no_changes` são do helper: chave igual em $extra é descartada.
      unset($extra['changes'], $extra['no_changes']);
      // (object): `changes` vazio sai como {} no JSON, não como [].
      $detail = $extra + ['changes' => (object)$changes];
      if ($changes === []) {
         $detail['no_changes'] = true;
      }
      return $detail;
   }

   /**
    * Ponto único de gravação do logChanges(). Padrão: `static::log($action, $detail)`, a forma
    * mais comum nas trilhas de módulo. Trilha com outro gravador (`record()`, `logActivity()`,
    * `log(array $data)`...) sobrescreve este método e repassa para o seu.
    *
    * Sem gravador compatível, não grava e avisa no log do plugin: log que falha não pode
    * derrubar a ação do administrador, mas também não pode sumir calado.
    *
    * @param array<string, mixed> $detail
    */
   protected static function writeChangeLog(string $action, array $detail): bool {
      if (method_exists(static::class, 'log')) {
         $params = (new ReflectionMethod(static::class, 'log'))->getParameters();
         $type   = isset($params[0]) ? $params[0]->getType() : null;
         $first  = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';
         if (count($params) >= 2 && in_array($first, ['string', 'mixed'], true)) {
            return (bool) static::log($action, $detail);
         }
      }
      if (class_exists('Toolbox')) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[auditlog] %s::logChanges('%s') sem gravador: sobrescreva writeChangeLog().\n",
            static::class,
            $action
         ));
      }
      return false;
   }

   /**
    * Detalhe de uma linha de log em HTML legível, para a coluna Detalhes da aba Logs dos módulos.
    *
    * - De-para (`changes`): uma linha "campo: antes → depois" por campo alterado.
    * - `no_changes`: "Sem alterações".
    * - `removed`: "Removido:" e o conteúdo, campo a campo.
    * - Demais chaves: "chave: valor". Texto que não é JSON sai como texto.
    *
    * Valor longo é cortado e o bloco quebra linha: o JSON cru estourava a largura da grade.
    * Tudo escapado (o Search exibe o retorno como HTML).
    */
   public static function detailHtml(mixed $detail): string {
      if ($detail === null || $detail === '') {
         return '';
      }
      $data = is_array($detail) ? $detail : json_decode((string) $detail, true);
      if (!is_array($data)) {
         return '<div class="nextool-log-detail text-break" style="white-space: normal;">'
            . PluginNextoolCompat::escape(self::shortText((string) $detail, 300)) . '</div>';
      }

      // Contexto primeiro (id, tela...), como no contrato do logChanges(): `$extra` vem antes do diff.
      $lines = [];
      foreach ($data as $key => $value) {
         if (in_array($key, ['changes', 'no_changes', 'removed'], true)) {
            continue;
         }
         $lines[] = PluginNextoolCompat::escape((string) $key) . ': ' . PluginNextoolCompat::escape(self::detailValue($value));
      }
      if (!empty($data['no_changes'])) {
         $lines[] = '<span class="text-muted">' . PluginNextoolCompat::escape(__('Sem alterações', 'nextool')) . '</span>';
      }
      if (isset($data['changes']) && is_array($data['changes'])) {
         foreach ($data['changes'] as $key => $change) {
            $from = is_array($change) && array_key_exists('from', $change) ? $change['from'] : null;
            $to   = is_array($change) && array_key_exists('to', $change) ? $change['to'] : $change;
            $lines[] = '<strong>' . PluginNextoolCompat::escape((string) $key) . '</strong>: '
               . PluginNextoolCompat::escape(self::detailValue($from)) . ' &rarr; ' . PluginNextoolCompat::escape(self::detailValue($to));
         }
      }
      if (isset($data['removed'])) {
         $removed = is_array($data['removed']) ? $data['removed'] : ['' => $data['removed']];
         $parts = [];
         foreach ($removed as $key => $value) {
            $parts[] = ($key === '' || is_int($key) ? '' : PluginNextoolCompat::escape((string) $key) . ': ') . PluginNextoolCompat::escape(self::detailValue($value));
         }
         $lines[] = '<strong>' . PluginNextoolCompat::escape(__('Removido', 'nextool')) . '</strong>: ' . implode('; ', $parts);
      }

      return '<div class="nextool-log-detail text-break" style="white-space: normal;">' . implode('<br>', $lines) . '</div>';
   }

   /** Valor de uma chave do detalhe em texto curto (vazio, sim/não, lista ou objeto pelo JSON). */
   private static function detailValue(mixed $value): string {
      if ($value === null || $value === '') {
         return '-';
      }
      if (is_bool($value)) {
         return $value ? __('Yes') : __('No');
      }
      if (is_array($value) || is_object($value)) {
         $value = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      }
      return self::shortText((string) $value, 120);
   }

   private static function shortText(string $text, int $max): string {
      return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
   }

   /**
    * Forma comparável de um valor para o de-para (texto; array/objeto pelo JSON).
    */
   private static function changeComparable(mixed $value): string {
      if ($value === null) {
         return '';
      }
      if (is_array($value) || is_object($value)) {
         return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      }
      return (string) $value;
   }

   /**
    * Emite Log::history em PluginNextoolMainConfig quando disponível.
    * Não-fatal: silencia se Log não existir ou não suportar history().
    */
   protected static function recordHistory(string $action, string $message): void {
      if (!class_exists('Log') || !method_exists('Log', 'history')) {
         return;
      }
      Log::history(
         1,
         'PluginNextoolMainConfig',
         [
            0,
            '',
            sprintf('[%s] %s', strtoupper($action), mb_substr($message, 0, 200))
         ],
         '',
         Log::HISTORY_LOG_SIMPLE_MESSAGE
      );
   }
}

// GLPI 12 tipou `$rightname` no core (fatal se a redeclaracao nao tiver o tipo); no 10/11 o tipo
// e fatal. A unica declaracao valida nos 3 majors e condicional: mesmo corpo (trait), so a
// propriedade muda. Trait com a propriedade NAO serve (conflito de composicao, medido em 2026-10-08).
if (PluginNextoolCompat::typedRightname()) {
   abstract class PluginNextoolBaseAuditLog extends CommonDBTM {
      use PluginNextoolBaseAuditLogBody;
      public static string $rightname = 'config';
   }
} else {
   abstract class PluginNextoolBaseAuditLog extends CommonDBTM {
      use PluginNextoolBaseAuditLogBody;
      public static $rightname = 'config';
   }
}
