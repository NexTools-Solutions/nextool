<?php
declare(strict_types=1);

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolAlertManager {

   private const TABLE = 'glpi_plugin_nextool_main_alerts';
   /**
    * Leitura POR USUÁRIO (2026-08-06): antes o `is_read` era coluna do próprio
    * alerta -- o primeiro admin que clicava "Entendi" escondia o aviso para TODOS.
    * A leitura agora vive nesta pivot; a coluna `is_read` antiga é mantida como
    * legado (alertas dispensados globalmente antes da migração continuam ocultos).
    */
   private const READS_TABLE = 'glpi_plugin_nextool_main_alert_reads';
   private const ALLOWED_HTML_TAGS = '<p><br><a><strong><b><em><i><u><ul><ol><li><span><div><h1><h2><h3><h4><h5><h6><hr>';

   private static function ensureReadsTable(): void {
      global $DB;
      if ($DB->tableExists(self::READS_TABLE)) {
         return;
      }
      // Shim de DDL: doQuery() só existe a partir do GLPI 10.0.7.
      $ddlMethod = method_exists($DB, 'doQuery') ? 'doQuery' : 'query';
      try {
         $DB->$ddlMethod("CREATE TABLE IF NOT EXISTS `" . self::READS_TABLE . "` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `alert_id` INT UNSIGNED NOT NULL,
            `users_id` INT UNSIGNED NOT NULL,
            `date_read` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uq_alert_user` (`alert_id`, `users_id`)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'AlertManager: falha ao criar tabela de leituras - ' . $e->getMessage() . "\n");
      }
   }

   /** @return array<int, string> alert_id => date_read do usuário */
   private static function readsForUser(int $userId): array {
      global $DB;
      if ($userId <= 0 || !$DB->tableExists(self::READS_TABLE)) {
         return [];
      }
      $reads = [];
      foreach ($DB->request(['FROM' => self::READS_TABLE, 'WHERE' => ['users_id' => $userId]]) as $row) {
         $reads[(int)$row['alert_id']] = (string)$row['date_read'];
      }
      return $reads;
   }

   public static function sanitizeBody(string $body): string {
      $clean = strip_tags($body, self::ALLOWED_HTML_TAGS);
      // O corpo vem de fora (ContainerAPI, cérebro). Atributo e URL quem decide é o sanitizador de
      // rich text do core, por lista de PERMITIDOS: preserva `style`, `class` e `target` e remove
      // evento e `javascript:`. As regex abaixo eram uma lista de PROIBIDOS e deixavam passar
      // `<div style="x"onmouseover=...>` e `href="jav&#x61;script:..."`. Ficam só como reserva.
      if (method_exists('Glpi\RichText\RichText', 'getSafeHtml')) {
         // No GLPI 10 (htmLawed) o sanitizador codifica de novo as entidades, e `&rarr;`, usado nos
         // avisos do servidor, apareceria como o texto "&rarr;". Lá o corpo entra DECODIFICADO e
         // passa de novo pela lista de tags: o sanitizador refaz o escape do que for texto.
         if (defined('GLPI_VERSION') && version_compare(GLPI_VERSION, '11.0.0-dev', '<')) {
            $clean = strip_tags(html_entity_decode($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8'), self::ALLOWED_HTML_TAGS);
         }
         return \Glpi\RichText\RichText::getSafeHtml($clean);
      }
      // Remove atributos perigosos que strip_tags preserva
      $clean = preg_replace('/\s+on\w+\s*=\s*["\'][^"\']*["\']/i', '', $clean);
      $clean = preg_replace('/\s+on\w+\s*=\s*\S+/i', '', $clean);
      $clean = preg_replace('/href\s*=\s*["\']?\s*javascript\s*:/i', 'href="#blocked-', $clean);
      return $clean;
   }

   /**
    * Tipos de comunicado que NÃO são aviso (nextool-dev#277): ficam fora do popup e do sino. `servicos` é o conteúdo
    * da guia Serviços e fica fora também da lista da aba Novidades; `novidades` aparece nessa lista (desde
    * 2026-10-13, quando a guia Novidades própria saiu e a aba 4, antes "Alertas", passou a se chamar Novidades).
    */
   public const VITRINE_TYPES = ['servicos', 'novidades'];

   /**
    * Itens de uma guia de divulgação (nextool-dev#277), do mais recente para o mais antigo, sem os expirados e sem
    * os que ainda não começaram.
    *
    * @return array<int, array<string, mixed>>
    */
   public static function getVitrineItems(string $type, int $limit = 12): array {
      global $DB;
      if (!in_array($type, self::VITRINE_TYPES, true) || !$DB->tableExists(self::TABLE)) {
         return [];
      }
      $items = [];
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['alert_type' => $type], 'ORDER' => 'date_received DESC', 'LIMIT' => $limit]) as $row) {
         if (self::isExpired($row)) {
            continue;
         }
         $start = $row['date_start'] ?? null;
         if (!empty($start) && strtotime((string) $start) > time()) {
            continue;
         }
         $items[] = $row;
      }
      return $items;
   }

   public static function getUnreadAlerts(): array {
      global $DB;
      if (!$DB->tableExists(self::TABLE)) { return []; }
      self::ensureReadsTable();
      $userId = (int)Session::getLoginUserID();
      $reads  = self::readsForUser($userId);
      $iterator = $DB->request([
         'FROM'  => self::TABLE,
         'WHERE' => ['is_read' => 0, ['NOT' => ['alert_type' => self::VITRINE_TYPES]]], // legado: dispensa GLOBAL pré-migração continua valendo; conteúdo das guias (#277) não é aviso
         'ORDER' => 'date_received DESC',
      ]);
      $alerts = [];
      foreach ($iterator as $row) {
         // Alerta expirado não abre popup (#107): o servidor para de enviá-lo ao fim
         // da janela, mas a cópia local ficava is_read=0 para sempre. Instalações
         // antigas sem a coluna date_end caem no comportamento anterior (sem filtro).
         if (self::isExpired($row)) { continue; }
         // Leitura POR USUÁRIO: dispensado por este usuário não reaparece para ele,
         // mas continua "novo" para os demais admins.
         if (isset($reads[(int)$row['id']])) { continue; }
         $alerts[] = $row;
      }
      return $alerts;
   }

   public static function getAlertHistory(int $limit = 30): array {
      global $DB;
      if (!$DB->tableExists(self::TABLE)) { return []; }
      self::ensureReadsTable();
      $userId = (int)Session::getLoginUserID();
      $reads  = self::readsForUser($userId);
      $iterator = $DB->request([
         'FROM'  => self::TABLE,
         // Só a guia Serviços fica fora: as novidades publicadas aparecem na aba Novidades (2026-10-13),
         // mas continuam fora do sino e do popup (getUnreadAlerts).
         'WHERE' => [['NOT' => ['alert_type' => ['servicos']]]],
         'ORDER' => 'date_received DESC',
         'LIMIT' => $limit,
      ]);
      $alerts = [];
      foreach ($iterator as $row) {
         // Aviso expirado fica visível com o marcador (aba Novidades); novidade publicada vencida sai da lista,
         // como os itens da guia Serviços (2026-10-13: não acumula conteúdo velho nem item de teste).
         $row['is_expired'] = self::isExpired($row);
         if ($row['is_expired'] && $row['alert_type'] === 'novidades') { continue; }
         // Estado de leitura DO USUÁRIO ATUAL (o is_read global vira legado).
         $id = (int)$row['id'];
         $row['is_read_user']   = isset($reads[$id]) || !empty($row['is_read']);
         $row['date_read_user'] = $reads[$id] ?? ($row['date_read'] ?? null);
         $alerts[] = $row;
      }
      return $alerts;
   }

   /** Janela de validade encerrada? (date_end nulo/ausente = sem expiração) */
   public static function isExpired(array $row): bool {
      $end = $row['date_end'] ?? null;
      return !empty($end) && strtotime((string)$end) < time();
   }

   public static function markAsRead(int $id): void {
      global $DB;
      if (!$DB->tableExists(self::TABLE)) { return; }
      self::ensureReadsTable();
      $userId = (int)Session::getLoginUserID();
      if ($userId <= 0) { return; }
      // Leitura POR USUÁRIO: não toca mais o is_read global (que escondia para todos).
      try {
         if (!countElementsInTable(self::READS_TABLE, ['alert_id' => $id, 'users_id' => $userId])) {
            $DB->insert(self::READS_TABLE, ['alert_id' => $id, 'users_id' => $userId, 'date_read' => date('Y-m-d H:i:s')]);
         }
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'AlertManager: falha ao marcar alerta lido - ' . $e->getMessage() . "\n");
      }
   }

   public static function markAllAsRead(): void {
      global $DB;
      if (!$DB->tableExists(self::TABLE)) { return; }
      $userId = (int)Session::getLoginUserID();
      if ($userId <= 0) { return; }
      foreach ($DB->request(['SELECT' => 'id', 'FROM' => self::TABLE]) as $row) {
         self::markAsRead((int)$row['id']);
      }
   }

   public static function getUnreadCount(): int {
      // Consistente com getUnreadAlerts(): por usuário, sem expirados.
      return count(self::getUnreadAlerts());
   }

   // ==========================================================================
   // Alertas LOCAIS (#162): gerados pelo PRÓPRIO plugin (ex.: update disponível
   // detectado pela cron de sincronia), sem origem remota. Convivem na mesma
   // tabela dos alertas do servidor: `local_key` (UNIQUE) identifica/deduplica;
   // `remote_alert_id` recebe um id sintético determinístico em faixa alta
   // (>= 0x80000000, inalcançável pelos auto-increment do admin) só para
   // satisfazer o NOT NULL + uq_remote_alert do schema legado.
   // ==========================================================================

   /**
    * Emite um alerta LOCAL com deduplicação por chave.
    *
    * - `$key` já existente => no-op (não duplica nem "ressuscita" alerta lido --
    *   a pivot de leituras não é tocada).
    * - `$key` nova => expira os irmãos ATIVOS da mesma família (prefixo até o
    *   primeiro ':', ex.: 'core_update:') e insere o alerta novo, publicando no
    *   canal de notificações (sino) uma única vez.
    *
    * @param string      $key     ex.: 'core_update:6.12.0', 'module_updates:<hash>'
    * @param string      $type    info|warning|critical|promo (vocabulário da UI)
    * @param string|null $dateEnd 'Y-m-d H:i:s' opcional (janela de exibição)
    * @return bool true = alerta NOVO inserido; false = dedup (já existia) ou falha
    */
   public static function raiseLocal(string $key, string $title, string $body, string $type = 'info', ?string $dateEnd = null): bool {
      global $DB;
      $key = trim($key);
      if ($key === '' || $title === '') {
         return false;
      }
      if (!in_array($type, ['info', 'warning', 'critical', 'promo'], true)) {
         $type = 'info';
      }
      try {
         self::ensureSchema();
         if (!$DB->tableExists(self::TABLE) || !$DB->fieldExists(self::TABLE, 'local_key', false)) {
            return false; // DDL falhou (permissão?) -- já logado; não quebrar o chamador
         }
         // Dedup canônico: mesma chave já emitida => no-op.
         $existing = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['local_key' => $key], 'LIMIT' => 1]);
         if (count($existing) > 0) {
            return false;
         }
         // Chave nova: o conteúdo mudou (versão/conjunto novo) -- o alerta anterior
         // da mesma família fica obsoleto e sai do popup (histórico preserva).
         $colon = strpos($key, ':');
         if ($colon !== false) {
            self::expireLocalFamily(substr($key, 0, $colon + 1));
         }
         // GLPI 10: título e corpo trazem tradução (fr/it com apóstrofo) e a mensagem do erro de SQL da migração,
         // e o insert não escapa. Sem gravar, o sino não publica: publicar sem a linha deixava um aviso sem histórico.
         $gravou = $DB->insert(self::TABLE, PluginNextoolDbCompat::row([
            'remote_alert_id' => self::syntheticRemoteId($key),
            'local_key'       => $key,
            'title'           => $title,
            'body'            => $body,
            'alert_type'      => $type,
            'date_end'        => $dateEnd,
         ]));
         if (!$gravou) {
            Toolbox::logInFile('plugin_nextool', 'AlertManager: alerta local ' . $key . " não gravado\n");
            return false;
         }
         self::publishLocalNotification($key, $title, $body, $type);
         return true;
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'AlertManager: falha ao emitir alerta local ' . $key . ' - ' . $e->getMessage() . "\n");
         return false;
      }
   }

   /**
    * Expira (date_end = agora) os alertas LOCAIS ainda ativos de uma família.
    * Usar quando a condição deixou de valer (ex.: core atualizado, módulos em dia)
    * para o popup antigo não continuar cobrando algo já resolvido.
    */
   public static function expireLocalFamily(string $familyPrefix): void {
      global $DB;
      if ($familyPrefix === '' || !$DB->tableExists(self::TABLE)
          || !$DB->fieldExists(self::TABLE, 'local_key', false)) {
         return;
      }
      $now = date('Y-m-d H:i:s');
      $activeWhere = [
         'local_key' => ['LIKE', $familyPrefix . '%'],
         'OR'        => [
            ['date_end' => null],
            ['date_end' => ['>', $now]],
         ],
      ];
      try {
         $activeKeys = [];
         foreach ($DB->request(['SELECT' => ['local_key'], 'FROM' => self::TABLE, 'WHERE' => $activeWhere]) as $row) {
            $activeKeys[] = (string)$row['local_key'];
         }
         if ($activeKeys === []) {
            return;
         }
         $DB->update(self::TABLE, ['date_end' => $now], $activeWhere);
         // O aviso já entregue ao sino não sabe que a condição sumiu: recolhe pelo
         // mesmo canal de revogação dos alertas remotos (6.17.0, nextool-dev#239).
         self::retractLocalNotifications($activeKeys);
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'AlertManager: falha ao expirar família ' . $familyPrefix . ' - ' . $e->getMessage() . "\n");
      }
   }

   /**
    * Chave do alerta LOCAL ainda ativo (sem date_end ou date_end futuro) de uma
    * família, ou null. Necessário porque raiseLocal() é no-op para chave já
    * existente MESMO expirada: quem re-emite precisa saber se a variante ativa é
    * a mesma (no-op) ou outra (chave nova, que expira o irmão).
    */
   public static function findActiveLocalKey(string $familyPrefix): ?string {
      global $DB;
      if ($familyPrefix === '' || !$DB->tableExists(self::TABLE)
          || !$DB->fieldExists(self::TABLE, 'local_key', false)) {
         return null;
      }
      $now = date('Y-m-d H:i:s');
      try {
         $iterator = $DB->request([
            'SELECT' => ['local_key'],
            'FROM'   => self::TABLE,
            'WHERE'  => [
               'local_key' => ['LIKE', $familyPrefix . '%'],
               'OR'        => [
                  ['date_end' => null],
                  ['date_end' => ['>', $now]],
               ],
            ],
            'ORDER'  => 'id DESC',
            'LIMIT'  => 1,
         ]);
         foreach ($iterator as $row) {
            $key = trim((string)($row['local_key'] ?? ''));
            return $key !== '' ? $key : null;
         }
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'AlertManager: falha ao consultar família ' . $familyPrefix . ' - ' . $e->getMessage() . "\n");
      }
      return null;
   }

   /** Recolhe do sino os avisos das chaves locais informadas (fail-silent, como o publish). */
   private static function retractLocalNotifications(array $localKeys): void {
      try {
         if (!class_exists('PluginNextoolHookDispatcher')
             || !method_exists('PluginNextoolHookDispatcher', 'retractNotification')) {
            return;
         }
         $dedupKeys = [];
         foreach ($localKeys as $key) {
            $dedupKeys[] = 'nextool.local_alert:' . $key;
         }
         PluginNextoolHookDispatcher::retractNotification($dedupKeys);
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'AlertManager: falha ao recolher avisos locais do canal - ' . $e->getMessage() . "\n");
      }
   }

   /**
    * Esquema da tabela de alertas: FONTE ÚNICA (nextool-dev#309). Cria a tabela completa ou leva a
    * instalação antiga ao esquema atual (`local_key` + índice, janela `date_start`/`date_end`).
    * Quem grava alerta (local ou vindo do servidor) chama antes; ninguém mais tem DDL desta tabela.
    */
   public static function ensureSchema(): void {
      global $DB;
      // Shim de DDL: doQuery() só existe a partir do GLPI 10.0.7.
      $ddlMethod = method_exists($DB, 'doQuery') ? 'doQuery' : 'query';
      try {
         if (!$DB->tableExists(self::TABLE)) {
            $DB->$ddlMethod("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
               `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
               `remote_alert_id` INT UNSIGNED NOT NULL,
               `local_key` VARCHAR(191) NULL DEFAULT NULL,
               `title` VARCHAR(255) NOT NULL,
               `body` TEXT NOT NULL,
               `alert_type` VARCHAR(20) NOT NULL DEFAULT 'info',
               `is_read` TINYINT NOT NULL DEFAULT 0,
               `date_received` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
               `date_read` TIMESTAMP NULL DEFAULT NULL,
               `date_start` TIMESTAMP NULL DEFAULT NULL,
               `date_end` TIMESTAMP NULL DEFAULT NULL,
               UNIQUE KEY `uq_remote_alert` (`remote_alert_id`),
               UNIQUE KEY `uq_local_key` (`local_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            return;
         }
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'AlertManager: falha ao criar a tabela de alertas - ' . $e->getMessage() . "\n");
         return;
      }
      // Um ALTER por tentativa: a falha de uma coluna não impede as outras.
      $alters = [
         'local_key'  => "ADD COLUMN `local_key` VARCHAR(191) NULL DEFAULT NULL, ADD UNIQUE KEY `uq_local_key` (`local_key`)",
         // Janela de validade (#107): sem ela o alerta nunca expira e o popup reabre depois do fim.
         'date_start' => "ADD COLUMN `date_start` TIMESTAMP NULL DEFAULT NULL",
         'date_end'   => "ADD COLUMN `date_end` TIMESTAMP NULL DEFAULT NULL",
      ];
      foreach ($alters as $col => $ddl) {
         try {
            if (!$DB->fieldExists(self::TABLE, $col, false)) {
               $DB->$ddlMethod("ALTER TABLE `" . self::TABLE . "` " . $ddl);
            }
         } catch (Throwable $e) {
            Toolbox::logInFile('plugin_nextool', 'AlertManager: falha no DDL de ' . $col . ' - ' . $e->getMessage() . "\n");
         }
      }
   }

   /** A tabela de alertas já existe? (para quem só revoga: sem tabela não há o que revogar nem criar) */
   public static function tableExists(): bool {
      global $DB;
      return $DB->tableExists(self::TABLE);
   }

   /**
    * Grava um alerta vindo do servidor (ContainerAPI), por `remote_alert_id`. O esquema é de quem
    * chama garantir antes (`ensureSchema()`), uma vez por lote.
    *
    * UPSERT (#107): alerta editado no admin (texto/validade) reflete na próxima sincronização;
    * `is_read`/`date_read` são preservados de propósito, edição não reabre o popup de quem já leu.
    *
    * @param array{title:string,body:string,alert_type:string,date_start:?string,date_end:?string} $data
    * @return bool|null true = linha NOVA; false = linha existente atualizada; null = não gravou
    */
   public static function upsertRemote(int $remoteId, array $data): ?bool {
      global $DB;
      if ($remoteId <= 0) {
         return null;
      }
      $existing = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['remote_alert_id' => $remoteId], 'LIMIT' => 1]);
      // GLPI 10: título e corpo do comunicado vêm da ContainerAPI (HTML com `'`) e o insert não escapa.
      if (count($existing) > 0) {
         $DB->update(self::TABLE, PluginNextoolDbCompat::row($data), ['remote_alert_id' => $remoteId]);
         return false;
      }
      return $DB->insert(self::TABLE, PluginNextoolDbCompat::row(array_merge(['remote_alert_id' => $remoteId], $data)))
         ? true
         : null;
   }

   /**
    * Revogação (#239): remove do console os alertas desativados na origem. Só linhas REMOTAS
    * (`local_key IS NULL`): os alertas locais usam `remote_alert_id` sintético e nunca são
    * revogados pelo servidor.
    *
    * @param int[] $remoteIds
    * @return int[] ids que existiam e foram removidos
    */
   public static function revokeRemote(array $remoteIds): array {
      global $DB;
      $ids = array_values(array_unique(array_filter(array_map('intval', $remoteIds), static fn(int $id): bool => $id > 0)));
      if ($ids === []) {
         return [];
      }
      $where = ['remote_alert_id' => $ids, 'local_key' => null];
      $present = [];
      foreach ($DB->request(['SELECT' => ['remote_alert_id'], 'FROM' => self::TABLE, 'WHERE' => $where]) as $row) {
         $present[] = (int) $row['remote_alert_id'];
      }
      if ($present !== []) {
         $DB->delete(self::TABLE, ['remote_alert_id' => $present, 'local_key' => null]);
      }
      return $present;
   }

   /** Id determinístico em faixa alta ([2^31, 2^32-1]) para o schema legado. */
   private static function syntheticRemoteId(string $key): int {
      return 0x80000000 | (crc32('local:' . $key) & 0x7FFFFFFF);
   }

   /**
    * Publica o alerta local no canal de notificações (sino por usuário via módulo
    * consumidor). Espelho de LicenseValidator::publishAlertNotification -- fail-silent
    * por contrato do canal: publicar nunca pode quebrar o emissor.
    */
   private static function publishLocalNotification(string $key, string $title, string $body, string $type): void {
      try {
         if (!class_exists('PluginNextoolHookDispatcher')
             || !method_exists('PluginNextoolHookDispatcher', 'dispatchNotification')) {
            return;
         }
         $severityMap = ['critical' => 'critical', 'warning' => 'warning', 'promo' => 'info', 'info' => 'info'];
         PluginNextoolHookDispatcher::dispatchNotification([
            'source_key' => 'nextool.local_alert',
            'title'      => $title,
            'message'    => strip_tags($body),
            'url'        => '/plugins/nextool/front/nextoolconfig.form.php?id=1&forcetab=' . rawurlencode('PluginNextoolMainConfig$4'),
            'severity'   => $severityMap[$type] ?? 'info',
            'audience'   => ['type' => 'base_admins'],
            'dedup_key'  => 'nextool.local_alert:' . $key,
         ]);
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'AlertManager: falha ao publicar alerta local ' . $key . ' no canal - ' . $e->getMessage() . "\n");
      }
   }

   public static function getTypeIcon(string $type): string {
      return match ($type) {
         'warning'  => 'ti ti-alert-triangle text-warning',
         'promo'    => 'ti ti-discount-2 text-purple',
         'critical' => 'ti ti-alert-octagon text-danger',
         default    => 'ti ti-info-circle text-info',
      };
   }

   /**
    * Nome do tipo para exibir no selo (traduzível). Antes saía o código cru com ucfirst ("Warning").
    */
   public static function getTypeLabel(string $type): string {
      return match ($type) {
         'critical'  => __('Crítico', 'nextool'),
         'warning'   => __('Alerta', 'nextool'),
         'promo'     => __('Promoção', 'nextool'),
         'info'      => __('Informação', 'nextool'),
         'novidades' => __('Novidade', 'nextool'),
         'servicos'  => __('Serviço', 'nextool'),
         default     => ucfirst($type),
      };
   }

   /** Grupo do tipo para filtro e cor: os tipos sem cor própria caem em "info", como em getTypeIcon(). */
   public static function getTypeGroup(string $type): string {
      return in_array($type, ['critical', 'warning', 'promo'], true) ? $type : 'info';
   }

   public static function getTypeBadgeClass(string $type): string {
      return match ($type) {
         'warning'  => 'bg-warning text-white',
         'promo'    => 'bg-purple text-white',
         'critical' => 'bg-danger text-white',
         default    => 'bg-info text-white',
      };
   }
}
