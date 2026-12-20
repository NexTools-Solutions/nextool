<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - License Configuration
 * -------------------------------------------------------------------------
 * Classe de configuração de licença do NexTool Solutions (operacional).
 *
 * Responsável por armazenar:
 * - chave da licença configurada / client_identifier
 * - endpoint do ContainerAPI (via ritecadmin)
 * - secret da API
 * - status da última validação
 * - cache de módulos e tolerância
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

// Corpo na trait, classe declarada condicionalmente no fim do arquivo: ver inc/config.class.php.
trait PluginNextoolLicenseConfigBody {

   /**
    * Acesso GENÉRICO do GLPI a esta tabela (API nativa, pesquisa, dropdown, exportação).
    *
    * O `$rightname` da classe é `config` só pela declaração condicional exigida pelo GLPI 12. Sem estes
    * métodos, o core lia isso como "quem tem o direito `config` do GLPI lê e grava a linha": um perfil sem
    * nenhum direito NexTool obtinha o segredo do ambiente pela API (`apirest.php/PluginNextoolLicenseConfig/1`)
    * e podia regravar o retrato da licença. A linha é cache do LicenseValidator: a base a lê e grava por
    * conta própria (`add()`/`update()` não consultam estes métodos), ninguém a edita por tela genérica.
    */
   public static function canView(): bool {
      require_once __DIR__ . '/permissionmanager.class.php';
      return PluginNextoolPermissionManager::canViewLicense();
   }
   public static function canCreate(): bool { return false; }
   public static function canUpdate(): bool { return false; }
   public static function canDelete(): bool { return false; }
   public static function canPurge(): bool  { return false; }

   /**
    * Segredo do ambiente e chaves de licença nunca saem por leitura genérica, nem para quem pode ver a
    * licença. Sobrescreve o MÉTODO (mesma assinatura no GLPI 10, 11 e 12): a propriedade
    * `$undisclosedFields` é tipada no 12 e não pode ser redeclarada igual nos três.
    */
   public static function unsetUndisclosedFields(&$fields) {
      foreach (['api_secret', 'license_key', 'licenses_snapshot'] as $key) {
         unset($fields[$key]);
      }
   }

   /**
    * Nome da tabela
    */
   public static function getTable($classname = null) {
      return 'glpi_plugin_nextool_main_license_config';
   }

   /**
    * Nome do tipo (usado em logs e exibição)
    */
   public static function getTypeName($nb = 0) {
      return _n('Configuração de Licença', 'Configurações de Licença', $nb, 'nextool');
   }

   /**
    * Retorna os campos padrão (para formularios/GUI futura)
    */
   public static function getDefaultConfig() {
      global $DB;

      self::ensureSchema();

      $table = self::getTable();
      if ($DB->tableExists($table)) {
         $iterator = $DB->request([
            'FROM'  => $table,
            'ORDER' => 'id ASC',
            'LIMIT' => 1
         ]);
         foreach ($iterator as $row) {
            return $row;
         }
      }

      return [
         'license_key'            => null,
         'plan'                   => null,
         'license_status'         => null,
         'expires_at'             => null,
         'policies_accepted_at'   => null,
         'api_endpoint'           => null,
         'api_secret'             => null,
         'last_validation_date'   => null,
         'last_validation_result' => null,
         'last_validation_message'=> null,
         'cached_modules'         => null,
         'warnings'              => null,
         'licenses_snapshot'     => null,
         'consecutive_failures'   => 0,
         'last_failure_date'      => null,
      ];
   }

   /**
    * Limpa o cache da licença (planos, status, módulos permitidos etc.).
    *
    * @param array $overrides Valores adicionais para sobrescrever após o reset.
    */
   public static function resetCache(array $overrides = []): void {
      global $DB;

      self::ensureSchema();

      $table = self::getTable();
      if (!$DB->tableExists($table)) {
         return;
      }

      $defaults = [
         'plan'                   => null,
         'license_status'         => null,
         'expires_at'             => null,
         'last_validation_date'   => null,
         'last_validation_result' => null,
         'last_validation_message'=> null,
         'cached_modules'         => null,
         'warnings'               => null,
         'licenses_snapshot'      => null,
         'consecutive_failures'   => 0,
         'last_failure_date'      => null,
      ];

      $payload = array_merge($defaults, $overrides);
      $payload['date_mod'] = date('Y-m-d H:i:s');

      $existing = self::getDefaultConfig();
      $obj = new self();
      if (!empty($existing['id'])) {
         $obj->update(array_merge($payload, ['id' => (int)$existing['id']]));
      } else {
         $payload['date_creation'] = date('Y-m-d H:i:s');
         $obj->add($payload);
      }
   }

   /**
    * Memoriza se ensureSchema() já rodou neste request. Evita 5 fieldExists()
    * redundantes em chamadas subsequentes (getDefaultConfig + resetCache no
    * mesmo fluxo de validate license, por exemplo).
    */
   private static bool $schemaEnsuredThisRequest = false;

   /**
    * Garante que a tabela possua os campos mais recentes usados pelo snapshot de licença.
    *
    * Executa migrações em runtime caso o administrador tenha atualizado o plugin
    * sem rodar o fluxo completo de upgrade pelo GLPI.
    */
   protected static function ensureSchema(): void {
      global $DB;

      if (self::$schemaEnsuredThisRequest) {
         return;
      }

      $table = self::getTable();
      if (!$DB->tableExists($table)) {
         self::$schemaEnsuredThisRequest = true;
         return;
      }

      $schemaUpdated = false;
      $migration = new Migration(2141);

      if (!$DB->fieldExists($table, 'license_status')) {
         $migration->addField(
            $table,
            'license_status',
            'varchar(32)',
            [
               'value'   => null,
               'comment' => 'Último status retornado pelo administrativo',
               'after'   => 'plan',
            ]
         );
         $schemaUpdated = true;
      }

      if (!$DB->fieldExists($table, 'expires_at')) {
         $migration->addField(
            $table,
            'expires_at',
            'timestamp',
            [
               'value'   => null,
               'comment' => 'Data de expiração retornada pelo administrativo',
               'after'   => 'license_status',
            ]
         );
         $schemaUpdated = true;
      }

      if (!$DB->fieldExists($table, 'warnings')) {
         $migration->addField(
            $table,
            'warnings',
            'text',
            [
               'value'   => null,
               'comment' => 'Warnings retornados pelo administrativo (JSON)',
               'after'   => 'cached_modules',
            ]
         );
         $schemaUpdated = true;
      }

      if (!$DB->fieldExists($table, 'licenses_snapshot')) {
         $migration->addField(
            $table,
            'licenses_snapshot',
            'longtext',
            [
               'value'   => null,
               'comment' => 'Snapshot consolidado das licenças (JSON)',
               'after'   => 'warnings',
            ]
         );
         $schemaUpdated = true;
      }

      if (!$DB->fieldExists($table, 'policies_accepted_at')) {
         $migration->addField(
            $table,
            'policies_accepted_at',
            'timestamp',
            [
               'value'   => null,
               'comment' => 'Data/hora do aceite das Políticas de Uso no ambiente operacional',
               'after'   => 'expires_at',
            ]
         );
         $schemaUpdated = true;
      }

      if ($schemaUpdated) {
         // Silencioso: a Migration ecoa "Tarefa concluída. (0 segundo)" no HTML e ensureSchema roda
         // em background (getDefaultConfig no install/uninstall de módulo, validação de licença).
         PluginNextoolMigrationHelper::runSilently($migration);
      }

      self::$schemaEnsuredThisRequest = true;
   }

   /**
    * Prepara dados antes de adicionar
    */
   public function prepareInputForAdd($input) {
      // Define data de criação se não vier
      if (empty($input['date_creation'])) {
         $input['date_creation'] = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
      }
      return $input;
   }

   /**
    * Prepara dados antes de atualizar
    */
   public function prepareInputForUpdate($input) {
      // Atualiza date_mod
      $input['date_mod'] = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
      return $input;
   }
}

// GLPI 12 tipou `$rightname` no core (fatal se a redeclaracao nao tiver o tipo); no 10/11 o tipo
// e fatal. A unica declaracao valida nos 3 majors e condicional: mesmo corpo (trait), so a
// propriedade muda. Trait com a propriedade NAO serve (conflito de composicao, medido em 2026-10-08).
if (PluginNextoolCompat::typedRightname()) {
   class PluginNextoolLicenseConfig extends CommonDBTM {
      use PluginNextoolLicenseConfigBody;
      public static string $rightname = 'config';
   }
} else {
   class PluginNextoolLicenseConfig extends CommonDBTM {
      use PluginNextoolLicenseConfigBody;
      public static $rightname = 'config';
   }
}
