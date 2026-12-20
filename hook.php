<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Hooks
 * -------------------------------------------------------------------------
 * Instalação: sql/install.sql (tabelas e seeds), geração do client_identifier.
 * Desinstalação: sql/uninstall.sql (tabelas operacionais), remoção de
 * diretórios dos módulos baixados. MassiveActions, giveItem, redefine_menus.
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

require __DIR__ . '/inc/modulespath.inc.php'; // `require`: ver nextool-dev#282 no setup.php
require_once __DIR__ . '/inc/modulemanager.class.php';
require_once __DIR__ . '/inc/basemodule.class.php';
require_once __DIR__ . '/inc/permissionmanager.class.php';
require_once __DIR__ . '/inc/hookprovidersdispatcher.class.php';
require_once __DIR__ . '/inc/nextoolmainconfig.class.php';

/**
 * Hook GLPI `getRuleActions` (Hooks::AUTO_GET_RULE_ACTIONS).
 *
 * O core do GLPI resolve a extensão de ações de regra por plugin como a função
 * global `plugin_<plugin>_getRuleActions` (Plugin::doOneHook → includeHook).
 * Aqui apenas delegamos ao dispatcher central, que mescla as ações dos módulos
 * ativos que registraram um provider para o tipo de regra (ex.: 'RuleRight').
 * Só é invocado para os itemtypes declarados em $PLUGIN_HOOKS['use_rules']['nextool'].
 *
 * @param array $params ['rule_itemtype' => string, 'values' => array]
 * @return array [actionKey => definição] - vazio se nenhum módulo contribuir
 */
function plugin_nextool_getRuleActions($params) {
   if (!class_exists('PluginNextoolHookDispatcher')) {
      return [];
   }
   return PluginNextoolHookDispatcher::dispatchRuleActions(is_array($params) ? $params : []);
}

/**
 * Hook GLPI `getRuleCriteria` (Hooks::AUTO_GET_RULE_CRITERIA): critérios de regra contribuídos
 * por módulos (ex.: roles do SSO numa RuleRight). Delegado ao dispatcher central; só é invocado
 * para os itemtypes declarados em $PLUGIN_HOOKS['use_rules']['nextool'] (ver
 * PluginNextoolHookDispatcher::useRules()).
 *
 * @param array $params ['rule_itemtype' => string, 'values' => array]
 * @return array [criteriaKey => definição] - vazio se nenhum módulo contribuir
 */
function plugin_nextool_getRuleCriteria($params) {
   if (!class_exists('PluginNextoolHookDispatcher')) {
      return [];
   }
   return PluginNextoolHookDispatcher::dispatchRuleCriteria(is_array($params) ? $params : []);
}

/**
 * Hook GLPI `ruleCollectionPrepareInputDataForProcess`
 * (Hooks::AUTO_RULE_COLLECTION_PREPARE_INPUT_DATA_FOR_PROCESS): VALOR dos critérios contribuídos,
 * mesclado no input da regra antes do processamento. Par obrigatório do hook acima.
 *
 * @param array $params ['rule_itemtype' => string, 'values' => ['input' => array, 'params' => array]]
 * @return array [criteriaKey => valor] - vazio se nenhum módulo contribuir
 */
function plugin_nextool_ruleCollectionPrepareInputDataForProcess($params) {
   if (!class_exists('PluginNextoolHookDispatcher')) {
      return [];
   }
   return PluginNextoolHookDispatcher::dispatchRuleInput(is_array($params) ? $params : []);
}

/**
 * Search options adicionais em itemtypes nativos, contribuídas por módulos.
 * O GLPI chama esta função para cada itemtype pesquisado; módulos registram
 * providers via PluginNextoolHookDispatcher::registerSearchOptions() no onInit().
 *
 * @param string $itemtype
 * @return array [id => definição] - vazio se nenhum módulo contribui
 */
function plugin_nextool_getAddSearchOptions($itemtype) {
   if (!class_exists('PluginNextoolHookDispatcher')) {
      return [];
   }
   return PluginNextoolHookDispatcher::dispatchGetAddSearchOptions((string) $itemtype);
}

/**
 * Listas dos módulos na tela "Configurar > Listas suspensas" (categoria "NexTool": o GLPI agrupa
 * as listas de plugin pelo nome do plugin). Módulos declaram em getDropdownClasses().
 *
 * @return array<string,string> [itemtype => rótulo]
 */
function plugin_nextool_getDropdown() {
   if (!class_exists('PluginNextoolHookDispatcher')) {
      return [];
   }
   return PluginNextoolHookDispatcher::dispatchGetDropdown();
}

function plugin_nextool_install() {
   global $DB;

   if (!is_dir(NEXTOOL_DOC_DIR)) {
      @mkdir(NEXTOOL_DOC_DIR, 0755, true);
   }
   if (!defined('NEXTOOL_MODULES_BASE')) {
      require_once NEXTOOL_PHP_DIR . '/inc/modulespath.inc.php';
   }
   if (!is_dir(NEXTOOL_MODULES_BASE)) {
      @mkdir(NEXTOOL_MODULES_BASE, 0755, true);
   }

   $coreUpdateDir = rtrim(NEXTOOL_DOC_DIR, '/') . '/core-update';
   if (!is_dir($coreUpdateDir)) {
      @mkdir($coreUpdateDir, 0755, true);
   }

   // Avisar se o diretorio de modulos nao pôde ser criado (permissoes do filesystem)
   if (!is_dir(NEXTOOL_MODULES_BASE) || !is_writable(NEXTOOL_MODULES_BASE)) {
      $owner = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'php') : 'apache';
      Session::addMessageAfterRedirect(
         sprintf(
            __('NexTool: o diretório de módulos (%s) não está gravável. Execute: chown -R %s:%s %s', 'nextool'),
            NEXTOOL_MODULES_BASE,
            $owner,
            $owner,
            dirname(NEXTOOL_DOC_DIR)
         ),
         false,
         WARNING
      );
   }

   // O upgrade também passa por aqui: instalação nova = a tabela de config da base ainda não existe
   // (o uninstall a apaga, então reinstalar conta como instalação nova).
   $nextoolFreshInstall = !$DB->tableExists('glpi_plugin_nextool_main_configs');

   $sqlfile = NEXTOOL_PHP_DIR . '/sql/install.sql';
   if (file_exists($sqlfile)) {
      $DB->runFile($sqlfile);
   }

   $version = plugin_version_nextool()['version'] ?? '0.0.0';
   $migration = new Migration($version);
   $modulesTable = 'glpi_plugin_nextool_main_modules';
   if ($DB->tableExists($modulesTable) && !$DB->fieldExists($modulesTable, 'description')) {
      $migration->addField($modulesTable, 'description', 'text', ['after' => 'name', 'comment' => 'Descrição do módulo']);
   }
   // nextool-dev#262: nome e descrição por idioma vindos do catálogo central (JSON {locale: texto}).
   foreach (['name_i18n' => 'description', 'description_i18n' => 'name_i18n'] as $i18nField => $after) {
      if ($DB->tableExists($modulesTable) && !$DB->fieldExists($modulesTable, $i18nField)) {
         $migration->addField($modulesTable, $i18nField, 'text', ['after' => $after, 'null' => true]);
      }
   }
   // Cloud link (auditoria de 2026-09-24, HI-06): a reserva do request_id passa a guardar o tipo da
   // ferramenta e a impressão digital do pedido. Tabela criada antes disso não tem as colunas; o
   // addField é no-op quando a coluna já existe (instalação nova, pelo install.sql). Linha antiga fica
   // com kind 'write' (fail-closed) e args_hash vazio, e vence em 24 h.
   // Os dois ADD saem num ALTER só; cada um referencia `tool`, que já existe (a ordem final fica
   // tool, kind, args_hash, igual ao install.sql).
   $cloudRequestsTable = 'glpi_plugin_nextool_cloud_requests';
   if ($DB->tableExists($cloudRequestsTable)) {
      $migration->addField($cloudRequestsTable, 'args_hash', "char(64) NOT NULL DEFAULT ''", [
         'after'   => 'tool',
         'comment' => 'sha256 of (service, tool, args)',
      ]);
      $migration->addField($cloudRequestsTable, 'kind', "varchar(8) NOT NULL DEFAULT 'write'", [
         'after'   => 'tool',
         'comment' => 'read|write (missing = write)',
      ]);
      // 6.27.0: teto por serviço (contrato §8.7). O addKey é no-op quando o índice já existe.
      $migration->addKey($cloudRequestsTable, ['service', 'created_at'], 'service_window');
   }
   // Vigia das rotinas: marca de início por job (job que derruba o processo deixa last_started > last_run).
   $jobsTable = 'glpi_plugin_nextool_main_jobs';
   if ($DB->tableExists($jobsTable)) {
      $migration->addField($jobsTable, 'last_started', 'timestamp', [
         'after'   => 'last_run',
         'null'    => true,
         'value'   => null,
         'comment' => 'início da execução em curso; maior que last_run = o processo morreu nela',
      ]);
   }
   $migration->executeMigration();

   // Logs unificados: copia as três tabelas antigas de log para glpi_plugin_nextool_main_logs
   // (criada pelo install.sql) e remove cada uma só depois de conferir a cópia. Idempotente e
   // não-fatal: o que falhar fica para o próximo install.
   $eventLogFile = NEXTOOL_PHP_DIR . '/inc/eventlog.class.php';
   if (file_exists($eventLogFile)) {
      require_once $eventLogFile;
      PluginNextoolEventLog::migrateLegacyTables();
      try {
         PluginNextoolEventLog::ensureDisplayPreferences();
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'Preferências da grade de logs falharam: ' . $e->getMessage() . "\n");
      }
   }

   // Marcador lido pela rede de segurança do boot (_plugin_nextool_ensure_schema, setup.php).
   if (function_exists('_plugin_nextool_schema_mark')) {
      _plugin_nextool_schema_mark();
   }

   // Cloud link (ME-08): segredo local do pseudônimo do ator, gerado uma vez e guardado cifrado.
   // Não-fatal: sem ele, o executor gera no primeiro uso.
   $cloudExecutorFile = NEXTOOL_PHP_DIR . '/inc/cloudexecutor.class.php';
   if (file_exists($cloudExecutorFile)) {
      try {
         require_once $cloudExecutorFile;
         if (PluginNextoolCloudExecutor::actorKey(true) === null) {
            Toolbox::logInFile('plugin_nextool', "Cloud link: segredo local do ator não gerado (chave da instância indisponível)\n");
         }
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'Cloud link: falha ao gerar o segredo local do ator: ' . $e->getMessage() . "\n");
      }
   }

   // Chave de criptografia dos módulos (#161): migra do arquivo oculto para glpi_configs
   // (cifrada pelo GLPIKey da instância) já no install/upgrade da base, sem esperar o
   // primeiro acesso de um módulo. Idempotente e não-fatal: se falhar, os módulos seguem
   // lendo o arquivo pelo fallback. Ver PluginNextoolSecretVault.
   $vaultfile = NEXTOOL_PHP_DIR . '/inc/secretvault.class.php';
   if (file_exists($vaultfile)) {
      require_once $vaultfile;
      if (class_exists('PluginNextoolSecretVault')) {
         try {
            // createIfMissing=false: aqui só MIGRAMOS uma chave existente. Instalação nova
            // sem módulo que cifre não precisa de chave -- ela nasce no primeiro uso real.
            PluginNextoolSecretVault::getModulesEncryptionKey(false);
         } catch (\Throwable $e) {
            Toolbox::logInFile('plugin_nextool',
               'Falha ao migrar a chave de criptografia dos módulos: ' . $e->getMessage() . "\n");
         }
      }
   }

   // F1a -- garante o registro base de config no install. NÃO gera mais client_identifier
   // localmente (a identidade é cunhada pelo ContainerAPI via enroll no provisionamento ativo).
   $configfile = NEXTOOL_PHP_DIR . '/inc/config.class.php';
   if (file_exists($configfile)) {
      require_once $configfile;
      if (class_exists('PluginNextoolConfig')) {
         try {
            PluginNextoolConfig::getConfig();
         } catch (Exception $e) {
            Toolbox::logInFile('plugin_nextool', "Erro ao inicializar a configuração base durante install: " . $e->getMessage() . "\n");
         }
      }
   }

   // Migração idempotente: garantir que o vínculo de provisionamento (identifier
   // + segredo HMAC) viva no context resiliente PROVISIONING_CONTEXT, que sobrevive
   // ao uninstall. Clientes existentes têm o segredo só em
   // 'plugin:nextool_distribution' (apagado no uninstall) ou na tabela legacy
   // env_secrets. Roda no install E no upgrade (upgrade chama install). No
   // reinstall pós-uninstall, o provisioning já está preenchido -> no-op.
   // Desde o #305 a mesma migração também cifra o segredo (SecretVault), tira a cópia da distribuição e
   // mascara o segredo que o histórico do core (glpi_logs) guardava em claro.
   if (class_exists('PluginNextoolConfig')) {
      try {
         $feito = PluginNextoolConfig::migrateSecretAtRest();
         if ($feito !== []) {
            Toolbox::logInFile('plugin_nextool', 'Segredo do ambiente em repouso: ' . implode('; ', $feito) . ".\n");
         }
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'Migração do segredo do ambiente falhou: ' . $e->getMessage() . "\n");
      }
   }

   try {
      $manager = PluginNextoolModuleManager::getInstance();
      $manager->refreshModules();
      Toolbox::logInFile(
         'plugin_nextool',
         sprintf('Install health-check: %d módulos detectados após reinstalação.', count($manager->getAllModules())) . "\n"
      );
   } catch (Throwable $e) {
      Toolbox::logInFile('plugin_nextool', 'Install health-check falhou: ' . $e->getMessage() . "\n");
   }

   PluginNextoolPermissionManager::installRights();
   PluginNextoolPermissionManager::syncModuleRights();

   // F2 (5.0.0): registra a CronTask de sincronização do catálogo (idempotente-por-criação).
   if (function_exists('_plugin_nextool_register_crons')) {
      try {
         _plugin_nextool_register_crons();
         // Carência do alerta de rotinas paradas (#300): 15 min depois de instalar/atualizar.
         if (class_exists('PluginNextoolJobWatchdog')) {
            PluginNextoolJobWatchdog::markGrace();
         }
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'Registro da CronTask catalogSync falhou: ' . $e->getMessage() . "\n");
      }
   }

   // Novidades da NexTool (#292): ligadas na instalação nova; na atualização só ajusta a frequência do
   // feed que já existe (1 dia -> 1 hora). Não-fatal: sem sessão (CLI sem -u) o core recusa criar o
   // feed, e sem internet ele é cadastrado com aviso; o admin liga ou confere na aba Novidades.
   try {
      require_once NEXTOOL_PHP_DIR . '/inc/newsfeed.class.php';
      if ($nextoolFreshInstall) {
         if (!PluginNextoolNewsFeed::enable()['ok']) {
            Toolbox::logInFile('plugin_nextool', "Install: feed de novidades não cadastrado (instalação sem usuário na sessão?); ligar na aba Novidades.\n");
         }
      } else {
         PluginNextoolNewsFeed::migrateRefreshRate();
      }
   } catch (\Throwable $e) {
      Toolbox::logInFile('plugin_nextool', 'Install: falha no feed de novidades: ' . $e->getMessage() . "\n");
   }

   // Install e update da base: o cache de rotas da API v2 pode citar controllers da versão anterior.
   PluginNextoolModuleManager::invalidateApiRouteCache();

   return true;
}

/**
 * Hook de desativação (chamado pelo core em Plugin::unactivate). Sem a base ativa, os controllers
 * de API dos módulos deixam de ser carregáveis: o cache de rotas do core não pode continuar citando-os
 * (hint para classe inexistente = API v2 inteira em 500 por até 5 min).
 */
function plugin_nextool_deactivate() {
   if (class_exists('PluginNextoolModuleManager')) {
      PluginNextoolModuleManager::invalidateApiRouteCache();
   }
   return true;
}

function plugin_nextool_upgrade($old_version) {
   global $DB;

   $result = plugin_nextool_install();

   // Migração 3.7.0: remover coluna legada contract_active de 3 tabelas
   if (version_compare($old_version, '3.7.0', '<')) {
      $migFile = NEXTOOL_PHP_DIR . '/sql/migration_remove_contract_active.sql';
      if (file_exists($migFile)) {
         $DB->runFile($migFile);
         Toolbox::logInFile('plugin_nextool', "Upgrade {$old_version} → 3.7.0: migração contract_active executada." . "\n");
      }
   }

   PluginNextoolPermissionManager::syncModuleRights();
   return $result;
}

/**
 * Hook de desinstalação
 * 
 * Remove estrutura de banco de dados e desinstala módulos usando o SQL dedicado.
 */
function plugin_nextool_uninstall() {
   global $DB;

   $manager = PluginNextoolModuleManager::getInstance();
   // ATENÇÃO: por PADRÃO NÃO desinstalamos os módulos aqui. Desinstalar o plugin base
   // preserva os módulos INTEGRALMENTE -- registro em glpi_plugin_nextool_main_modules
   // (is_installed/is_enabled/config), tabelas de dados e arquivos no runtime -- para que
   // reinstalar o base no mesmo GLPI traga os módulos de volta exatamente como estavam.
   // A remoção real de um módulo (tabelas + arquivos) é exclusiva do botão "Apagar dados"
   // por módulo (purgeModuleData) OU do modo "Apagar tudo" abaixo.

   // #160: escolha manter/apagar persistida na aba Manutenção (o modal do core não é
   // interceptável e este hook roda sem argumentos -- a intenção é lida da config).
   $nextoolUninstallMode = 'keep';
   if (class_exists('Config')) {
      $baseCfg = Config::getConfigurationValues('plugin:nextool');
      $nextoolUninstallMode = (($baseCfg['uninstall_mode'] ?? 'keep') === 'purge_all') ? 'purge_all' : 'keep';
   }

   if ($nextoolUninstallMode === 'purge_all') {
      // APAGAR TUDO: purge de cada módulo registrado (tabelas + arquivos) enquanto o
      // manager e o registro ainda existem. Percorre o BANCO (não o disco): pega também
      // módulo cujo diretório já sumiu mas deixou tabelas.
      if ($DB->tableExists('glpi_plugin_nextool_main_modules')) {
         foreach ($DB->request(['SELECT' => 'module_key', 'FROM' => 'glpi_plugin_nextool_main_modules']) as $modRow) {
            $modKey = (string)($modRow['module_key'] ?? '');
            if ($modKey === '') { continue; }
            try {
               $manager->purgeModuleData($modKey, true); // desinstalação da base: purga também módulo instalado
            } catch (\Throwable $e) {
               Toolbox::logInFile('plugin_nextool', sprintf('Uninstall purge_all: falha ao purgar %s: %s', $modKey, $e->getMessage()) . "\n");
            }
         }
      }
   }

   $sqlfile = NEXTOOL_PHP_DIR . '/sql/uninstall.sql';
   if (file_exists($sqlfile)) {
      $DB->runFile($sqlfile);
   }

   // PRESERVA a pasta de módulos (NEXTOOL_DOC_DIR/modules) e tudo dentro dela. O uninstall
   // do base limpa APENAS o staging do self-updater (core-update/), que é transitório e
   // carrega o flag .maintenance -- deixá-lo poderia travar o plugin em manutenção no
   // reinstall. A pasta de módulos NUNCA é apagada aqui (só via "Apagar dados" por módulo).
   $coreUpdateStaging = rtrim(NEXTOOL_DOC_DIR, '/') . '/core-update';
   if (is_dir($coreUpdateStaging)) {
      nextool_delete_dir($coreUpdateStaging);
   }

   // Remove cache de descoberta de módulos e diretório temporário de downloads
   $manager->clearCache();

   $tmpRemoteDir = GLPI_TMP_DIR . '/nextool_remote';
   if (is_dir($tmpRemoteDir)) {
      nextool_delete_dir($tmpRemoteDir);
   }

   // Remove configurações do self-updater e da distribuição em glpi_configs.
   $DB->delete('glpi_configs', ['context' => 'plugin:nextool_core_update']);
   $DB->delete('glpi_configs', ['context' => 'plugin:nextool_distribution']);
   $DB->delete('glpi_configs', ['context' => 'plugin:nextool_upgrade_state']); // backoff de upgrade (#248)
   $DB->delete('glpi_configs', ['context' => 'plugin:nextool_schema']); // marcador de schema (setup.php)
   $DB->delete('glpi_configs', ['context' => 'plugin:nextool_cron_state']); // state das crons de módulo desativado (#293)
   // Credenciais de serviços gerenciados (token da instância Evolution): APAGAR no uninstall
   // (LGPD -- credencial não fica em banco de plugin desinstalado). São re-entregues pelo
   // servidor no primeiro Sincronizar após reinstalar.
   $DB->delete('glpi_configs', ['context' => 'plugin:nextool_managed_services']);
   if (class_exists('PluginNextoolConfig') && method_exists('PluginNextoolConfig', 'forgetConfigContext')) {
      PluginNextoolConfig::forgetConfigContext();
   }
   // #292: o feed de novidades que o plugin cadastrou em Ferramentas > Feeds RSS sai junto (só o que ele
   // criou, pelo id guardado; feeds cadastrados à mão ficam).
   try {
      require_once NEXTOOL_PHP_DIR . '/inc/newsfeed.class.php';
      PluginNextoolNewsFeed::disable();
   } catch (\Throwable $e) {
      Toolbox::logInFile('plugin_nextool', 'Uninstall: falha ao remover o feed de novidades: ' . $e->getMessage() . "\n");
   }
   $DB->delete('glpi_configs', ['context' => 'plugin:nextool_news_feed']);
   // Direito local por item pago (`modules_entitlement`), que também libera as funções de nuvem:
   // sai junto com a credencial. Até a 6.24.1 ficava, e reinstalar trazia de volta o direito antigo
   // sem nenhum /validate (auditoria de 2026-09-24, ME-11). Volta no primeiro Sincronizar.
   try {
      require_once NEXTOOL_PHP_DIR . '/inc/licensevalidator.class.php';
      PluginNextoolLicenseValidator::clearModulesEntitlement();
   } catch (\Throwable $e) {
      Toolbox::logInFile('plugin_nextool', 'Uninstall: falha ao apagar o modules_entitlement: ' . $e->getMessage() . "\n");
   }
   // Cloud link: o segredo local do pseudônimo do ator (PluginNextoolCloudExecutor::CONFIG_CONTEXT)
   // sai junto com as tabelas de requisições e nonces (sql/uninstall.sql). Sem as tabelas não há o
   // que ele proteja, e reinstalar gera outro.
   $DB->delete('glpi_configs', ['context' => 'plugin:nextool_cloud']);
   // Log do cloud link (decisão (i): 30 dias): quem cumpre o prazo é a tarefa cloudPurge, que o GLPI
   // remove no uninstall. O que ficasse aqui não venceria nunca.
   try {
      require_once NEXTOOL_PHP_DIR . '/inc/croncloudpurge.class.php';
      PluginNextoolCronCloudPurge::removeLogs();
   } catch (\Throwable $e) {
      Toolbox::logInFile('plugin_nextool', 'Uninstall: falha ao apagar o log do cloud link: ' . $e->getMessage() . "\n");
   }
   // ATENÇÃO: NÃO apagar 'plugin:nextool_provisioning' (PluginNextoolConfig::PROVISIONING_CONTEXT).
   // O vínculo de provisionamento (client_identifier + segredo HMAC) é estado do
   // AMBIENTE, não config do plugin. Preservá-lo permite que reinstalar no mesmo
   // domínio reuse o segredo (o identifier é determinístico por domínio) e evita
   // o 409 do bootstrap (identifier_already_provisioned). Reset intencional é via
   // "Desvincular ambiente" (cliente) ou "Resetar provisionamento" (admin), nunca
   // no uninstall -- vale INCLUSIVE no modo "Apagar tudo".

   if ($nextoolUninstallMode === 'purge_all') {
      // Complemento do APAGAR TUDO: derruba o registro de módulos, os arquivos do
      // runtime (files/_plugins/nextool inteiro) e o context plugin:nextool -- que
      // carrega a flag uninstall_mode E a chave de cifra dos módulos. As credenciais
      // já cifradas somem junto com as tabelas purgadas acima, então a chave não
      // deixa nada ilegível para trás.
      $ddlMethod = method_exists($DB, 'doQuery') ? 'doQuery' : 'query';
      try {
         $DB->$ddlMethod('DROP TABLE IF EXISTS `glpi_plugin_nextool_main_modules`');
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'Uninstall purge_all: falha ao dropar main_modules: ' . $e->getMessage() . "\n");
      }
      if (is_dir(NEXTOOL_DOC_DIR)) {
         nextool_delete_dir(NEXTOOL_DOC_DIR);
      }
      $DB->delete('glpi_configs', ['context' => 'plugin:nextool']);
      Toolbox::logInFile('plugin_nextool', 'Plugin base desinstalado em modo APAGAR TUDO: módulos purgados, registro e arquivos removidos, chave de cifra apagada; vínculo de provisionamento PRESERVADO.' . "\n");
   } else {
      Toolbox::logInFile('plugin_nextool', 'Plugin base desinstalado: tabelas-base removidas; MÓDULOS (registro, tabelas e arquivos), pasta de módulos e vínculo de provisionamento PRESERVADOS.' . "\n");
   }

   PluginNextoolPermissionManager::removeRights();

   return true;
}

/**
 * Hook MassiveActions - adiciona ações em massa customizadas por itemtype.
 *
 * O GLPI descobre essas ações via função global do plugin. Para evitar acoplamento
 * com módulos específicos, delegamos para providers registrados pelos módulos ativos.
 *
 * @param string $type
 * @return array<string,string>
 */
function plugin_nextool_MassiveActions($type) {
   return PluginNextoolHookProvidersDispatcher::getMassiveActions((string) $type);
}

/**
 * Hook MassiveActionsFieldsDisplay - exibe campos específicos no formulário de ação em massa "Atualizar".
 * Alguns itemtypes de plugin exigem renderização manual para evitar 500 no core.
 * Delegado para providers.
 *
 * @param array $options ['itemtype' => string, 'options' => array (search option)]
 * @return bool True se tratou o campo, false para deixar o core processar
 */
function plugin_nextool_MassiveActionsFieldsDisplay($options = []) {
   try {
      return PluginNextoolHookProvidersDispatcher::massiveActionsFieldsDisplay((array) $options);
   } catch (\Throwable $e) {
      error_log('[NexTool] MassiveActionsFieldsDisplay error: ' . $e->getMessage());
      return false;
   }
}

/**
 * Hook giveItem para Search - trata exibição de células de itemtypes de plugin.
 * Delegado para providers (evita acoplamento com módulos).
 *
 * @param string|null $itemtype
 * @param int $ID    ID da search option
 * @param array $data Dados da linha
 * @param int $num   Índice da coluna
 * @return string|false Valor formatado ou false para usar o padrão
 */
function plugin_nextool_giveItem($itemtype, $ID, $data, $num) {
   try {
      return PluginNextoolHookProvidersDispatcher::giveItem($itemtype, $ID, $data, $num);
   } catch (\Throwable $e) {
      error_log('[NexTool] giveItem error: ' . $e->getMessage());
      return false;
   }
}

/**
 * Hook undiscloseConfigValue: tira da API do GLPI o valor das chaves de configuração do plugin que
 * guardam segredo (segredo HMAC do ambiente, chave de cifra dos módulos, tokens, credenciais das
 * instâncias gerenciadas). O core só oculta o contexto `core` (Config::unsetUndisclosedFields) e
 * chama este hook para os demais: sem ele, um perfil ou token de API com leitura de `config` lia o
 * `client_secret` em `GET /apirest.php/Config` e assinava como o ambiente no ContainerAPI.
 *
 * Não afeta a leitura interna (`Config::getConfigurationValues` não passa pelo hook).
 *
 * @param array $fields linha de glpi_configs: ['context' => ..., 'name' => ..., 'value' => ...]
 * @return array a mesma linha, sem `value` quando é segredo
 */
function plugin_nextool_undisclose_config_value($fields) {
   if (!is_array($fields) || !isset($fields['context'], $fields['name'])) {
      return $fields;
   }
   $context = (string) $fields['context'];
   // Contextos da base e dos módulos: `plugin:nextool`, `plugin:nextool_<x>` e `plugin:nextool-<x>`.
   if (strncmp($context, 'plugin:nextool', 14) !== 0) {
      return $fields;
   }
   $name = (string) $fields['name'];
   // Credenciais das instâncias gerenciadas: o contexto inteiro é segredo.
   $secret = $context === 'plugin:nextool_managed_services'
      // Nomes conhecidos da base e, para os módulos, o que tem nome de segredo. Chave PÚBLICA de
      // assinatura não é segredo e continua visível.
      || (stripos($name, 'public') === false
         && preg_match('/secret|passw|token|api_?key|private_?key|encryption_key|hash_key|credential/i', $name) === 1);
   if ($secret) {
      unset($fields['value']);
   }
   return $fields;
}

/**
 * Hook pre_show_tab - devolve a ordenacao padrao as grades das abas NexTool (#275).
 *
 * O ajax/common.tabs.php (GLPI 10 e 11) faz `$_GET['sort'] = ''` e `$_GET['order'] = ''`
 * quando a URL nao traz o parametro. O Search::show() da aba le o $_GET global e o
 * QueryBuilder::manageParams() so aplica o getDefaultSearchRequest() da classe com
 * `!isset($params['sort'])` -- isset('') e true, e a grade abria por id ASC.
 *
 * Remove apenas as chaves VAZIAS, e so em aba fornecida por classe NexTool. Nunca
 * preenche valor: a ordem padrao e de cada classe (DefaultSearchRequestInterface) e o
 * clique no cabecalho (sort/order com valor) continua valendo.
 *
 * @param array $params ['item' => CommonGLPI, 'options' => ['itemtype' => ..., ...]]
 */
function plugin_nextool_pre_show_tab($params) {
   $tabItemtype = (string)($params['options']['itemtype'] ?? '');
   if (stripos($tabItemtype, 'PluginNextool') !== 0) {
      return;
   }
   foreach (['sort', 'order'] as $key) {
      if (isset($_GET[$key]) && $_GET[$key] === '') {
         unset($_GET[$key]);
      }
   }

   // Rotinas paradas (#300): faixa no TOPO da página (o script a leva para fora da aba), na página do NexTool
   // e na página do módulo que declara rotina.
   try {
      $item = $params['item'] ?? null;
      if (is_object($item) && stripos(get_class($item), 'PluginNextool') === 0) {
         if (!class_exists('PluginNextoolJobWatchdog')) {
            require_once __DIR__ . '/inc/jobwatchdog.class.php';
         }
         if ($item instanceof PluginNextoolMainConfig) {
            echo PluginNextoolJobWatchdog::renderAlert('strip');
         } else {
            $moduleKey = PluginNextoolJobWatchdog::moduleKeyFromClass(get_class($item));
            if ($moduleKey !== null) {
               echo PluginNextoolJobWatchdog::renderAlert('strip', $moduleKey);
            }
         }
      }
   } catch (\Throwable $e) {
      // a faixa nunca derruba a aba.
   }
}

/**
 * Hook display_central - faixa "rotinas do NexTool paradas" na página inicial (#300), só para quem
 * enxerga as abas administrativas do NexTool e só enquanto a ação `nextoolJobs` não roda.
 */
/** Gancho `post_init` (depois de todos os plugins): checagem do vigia das rotinas pela web. */
function plugin_nextool_post_init() {
   try {
      if (!class_exists('PluginNextoolJobWatchdog')) {
         require_once __DIR__ . '/inc/jobwatchdog.class.php';
      }
      PluginNextoolJobWatchdog::maybeRunFromWeb();
   } catch (\Throwable $e) {
      // o vigia nunca derruba a requisição.
   }
}

function plugin_nextool_display_central() {
   try {
      if (!class_exists('PluginNextoolJobWatchdog')) {
         require_once __DIR__ . '/inc/jobwatchdog.class.php';
      }
      PluginNextoolJobWatchdog::displayCentral();
   } catch (\Throwable $e) {
      // a faixa nunca derruba a página inicial.
   }
}

/**
 * Hook redefine_menus - Cria menus de primeiro nível na barra principal.
 *
 * 1. "Nextools" (nativo do plugin) - menu principal com submenu por módulo/admin.
 * 2. Menus adicionais via getRedefineMenuItems() - módulos que precisam de menu
 *    de primeiro nível próprio declaram via método na BaseModule.
 *
 * @param array $menu Menu atual do GLPI
 * @return array Menu modificado
 */
/**
 * Caminho de menu RELATIVO A RAIZ do GLPI (sem `root_doc`).
 *
 * O core renderiza cada entrada de menu com `path(page)` -> `Html::getPrefixedUrl()`,
 * que SEMPRE concatena `$CFG_GLPI['root_doc']` na frente (GLPI 10 e 11). Por isso as
 * entradas nativas passam `getFormURL(false)`. `PluginNextoolCompat::webDir()` e
 * `getConfigPage()` ja vem com o `root_doc`: em instalacao servida sob subcaminho
 * (`/public`, `/glpi`) o menu saia `/public/public/plugins/nextool/...` (relato de
 * cliente, 2026-09-07). No homolog `root_doc` e vazio e o defeito era invisivel.
 */
function plugin_nextool_menu_page(string $url): string {
   global $CFG_GLPI;
   if ($url === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1) {
      return $url; // absoluta (http...): nao e nossa para normalizar
   }
   $rootDoc = rtrim((string)($CFG_GLPI['root_doc'] ?? ''), '/');
   if ($rootDoc !== '' && ($url === $rootDoc || str_starts_with($url, $rootDoc . '/'))) {
      $url = (string)substr($url, strlen($rootDoc));
   }
   return $url === '' ? '/' : (str_starts_with($url, '/') ? $url : '/' . $url);
}

/**
 * Aplica plugin_nextool_menu_page() a todos os alvos de um item de menu
 * (`default`, `default_dashboard`, `page`, `links[*]`, `content[*].page`, `content[*].options[*].page`).
 */
function plugin_nextool_menu_normalize(array $item): array {
   foreach (['default', 'default_dashboard', 'page'] as $k) {
      if (isset($item[$k]) && is_string($item[$k])) {
         $item[$k] = plugin_nextool_menu_page($item[$k]);
      }
   }
   // Botoes do breadcrumb (context_links): o core tambem renderiza com path().
   if (isset($item['links']) && is_array($item['links'])) {
      foreach ($item['links'] as $type => $link) {
         if (is_string($link)) {
            $item['links'][$type] = plugin_nextool_menu_page($link);
         }
      }
   }
   foreach (['content', 'options'] as $k) {
      if (isset($item[$k]) && is_array($item[$k])) {
         foreach ($item[$k] as $sub => $subItem) {
            if (is_array($subItem)) {
               $item[$k][$sub] = plugin_nextool_menu_normalize($subItem);
            }
         }
      }
   }
   return $item;
}

/**
 * Classe de menu que o modulo registrou para a secao 'nextools' do menu NexTool, ou null.
 * Contrato: getMenuRegistration() = ['key' => 'nextools', 'class' => X]; X::getMenuContent()
 * devolve o item (array) ou false.
 */
function plugin_nextool_module_menu_class($module): ?string {
   if (!is_object($module) || !method_exists($module, 'getMenuRegistration')) {
      return null;
   }
   $reg = $module->getMenuRegistration();
   if (!is_array($reg) || ($reg['key'] ?? '') !== 'nextools' || empty($reg['class'])) {
      return null;
   }
   $class = (string) $reg['class'];
   return class_exists($class) && method_exists($class, 'getMenuContent') ? $class : null;
}

/**
 * Insere um menu de primeiro nível na posição pedida pelo módulo (getRedefineMenuItems()['position']).
 *
 * Aceita 'first', 'before:<menu_key>' e 'after:<menu_key>'. Ausente, inválida ou com alvo que não
 * existe no menu: vai para o FIM, como antes da chave existir (nextool-dev#296).
 */
function plugin_nextool_menu_insert(array $menu, string $key, array $item, ?string $position): array {
   unset($menu[$key]);
   $position = trim((string) $position);
   $target = null;
   $after = false;
   if ($position === 'first') {
      $target = array_key_first($menu);
   } elseif (preg_match('/^(before|after):(.+)$/', $position, $m) === 1) {
      $target = $m[2];
      $after = $m[1] === 'after';
   }
   if ($target === null || !array_key_exists($target, $menu)) {
      $menu[$key] = $item;
      return $menu;
   }
   $ordered = [];
   foreach ($menu as $k => $v) {
      if ($k === $target && !$after) {
         $ordered[$key] = $item;
      }
      $ordered[$k] = $v;
      if ($k === $target && $after) {
         $ordered[$key] = $item;
      }
   }
   return $ordered;
}

/**
 * Ordena os subitens de um menu: as chaves de $pinned primeiro (na ordem dada) e o resto pelo
 * título exibido, ignorando acento e caixa, com a regra de ordenação do idioma do usuário.
 */
function plugin_nextool_menu_sort_content(array $content, array $pinned = []): array {
   $ordered = [];
   foreach ($pinned as $k) {
      if (isset($content[$k])) {
         $ordered[$k] = $content[$k];
         unset($content[$k]);
      }
   }

   $collator = null;
   if (class_exists('Collator')) {
      $collator = new \Collator((string) ($_SESSION['glpilanguage'] ?? 'en_GB'));
      $collator->setStrength(\Collator::PRIMARY); // "Á" = "a": ignora acento e caixa
   }
   $fold = static function (string $s): string {
      $t = function_exists('transliterator_transliterate')
         ? transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $s)
         : false;
      return $t !== false ? $t : mb_strtolower($s);
   };
   uksort($content, static function ($a, $b) use ($content, $collator, $fold): int {
      $ta = (string) ($content[$a]['title'] ?? $a);
      $tb = (string) ($content[$b]['title'] ?? $b);
      $cmp = $collator !== null ? (int) $collator->compare($ta, $tb) : strcmp($fold($ta), $fold($tb));
      return $cmp !== 0 ? $cmp : strcmp((string) $a, (string) $b);
   });

   return $ordered + $content;
}

function plugin_nextool_redefine_menus($menu) {
   if (empty($menu)) {
      return $menu;
   }

   // Interface simplificada (helpdesk): itens declarados pelos módulos via
   // getHelpdeskMenuItems() (genérico). O atalho hardcoded do Contract Hours foi
   // removido: apontava para o direito legado plugin_nextool_contracthours_report,
   // deletado na migração P1 (menu morto) - o módulo agora declara o item.
   if (Session::getCurrentInterface() === 'helpdesk') {
      // Itens de menu helpdesk dos módulos ativos (gate de permissão é do módulo)
      try {
         $hdManager = PluginNextoolModuleManager::getInstance();
         foreach ($hdManager->getActiveModules() as $hdModule) {
            if (!method_exists($hdModule, 'getHelpdeskMenuItems')) {
               continue;
            }
            foreach ($hdModule->getHelpdeskMenuItems() as $hdKey => $hdItem) {
               if (!empty($hdItem['default']) && !isset($menu[$hdKey])) {
                  $menu[$hdKey] = plugin_nextool_menu_normalize($hdItem);
               }
            }
         }
      } catch (\Throwable $e) {
         // Menu helpdesk nunca pode derrubar o GLPI
      }
      return $menu;
   }

   try {
      return _plugin_nextool_build_menus($menu);
   } catch (\Throwable $e) {
      error_log('[NexTool] redefine_menus error: ' . $e->getMessage());
      return $menu; // GLPI continua com menu padrão
   }
}

/**
 * Construção interna dos menus NexTool - isolada para que redefine_menus
 * possa capturar qualquer exceção sem derrubar o GLPI.
 */
function _plugin_nextool_build_menus($menu) {

   // Verificar permissões globais do NexTool
   $canViewModulesGlobal = PluginNextoolPermissionManager::canViewModules();
   $canAccessAdmin       = PluginNextoolPermissionManager::canAccessAdminTabs();
   $canViewAnyMod        = PluginNextoolPermissionManager::canViewAnyModule();
   // Super-direito do NexTool (nextool_admin_global). O `config UPDATE` do GLPI não é direito do
   // plugin (PERMISSIONS.md): com ele, perfil sem direito NexTool via entradas que davam "acesso negado" (#314).
   $hasGlobalAdmin       = PluginNextoolPermissionManager::hasGlobalAdminAccess();

   // Se o perfil não tem nenhuma permissão no NexTool, não exibir menu
   // canViewCatalog: quem só tem bit de administração de ciclo de vida (ex.: Ativar/Desativar) opera
   // pelo catálogo e precisa do item "Módulos", mesmo sem a máscara de visualização de módulo algum.
   if (!$canViewModulesGlobal && !$canAccessAdmin && !$canViewAnyMod && !$hasGlobalAdmin
       && !PluginNextoolPermissionManager::canViewCatalog()) {
      return $menu;
   }

   // ---- Menu nativo "Nextools" (independente de módulos) ----
   // Caminhos SEM root_doc: o core prefixa ao renderizar (plugin_nextool_menu_page).
   $nextoolsItem = [
      'title'   => __('NexTool', 'nextool'),
      'icon'    => 'ti ti-tool',
      'types'   => [],
      'content' => [],
   ];

   $configBase = plugin_nextool_menu_page(PluginNextoolCompat::webDir() . '/front/nextoolconfig.form.php?id=1');

   // Subitem "Módulos": a porta da página de configuração. Vale a mesma régua de
   // PluginNextoolMainConfig::canView() (acesso a algum módulo OU qualquer bit do bloco base), que o
   // retorno antecipado acima já garantiu. Até a 6.61.1 a entrada pedia acesso a algum módulo: um perfil
   // só com "Ver licença" ou "Ver logs" podia abrir a página pelo endereço, mas ficava sem o menu.
   // Desde a pós-6.67.0 a régua é a da página (canViewCatalog): bit da base ou administração de algum
   // módulo. Quem só USA módulos (ex.: "Ver as minhas notificações") não recebe o item nem a página,
   // e o menu NexTool fica só com as páginas próprias dos módulos que ele usa.
   if (PluginNextoolPermissionManager::canViewCatalog()) {
      $nextoolsItem['content']['modulos'] = [
         'title' => __('Módulos', 'nextool'),
         'page'  => $configBase . '&forcetab=PluginNextoolMainConfig$1',
         'icon'  => 'ti ti-puzzle',
      ];
      // Link do "NexTool" no breadcrumb (sem default o core usava /front/central.php).
      $nextoolsItem['default'] = $nextoolsItem['content']['modulos']['page'];
   }

   // Subitens admin removidos do menu principal - acessíveis apenas via abas internas

   $modManager = null;
   try {
      if (class_exists('PluginNextoolModuleManager')) {
         $modManager = PluginNextoolModuleManager::getInstance();
      }
   } catch (Throwable $e) {
      // Silenciar - ModuleManager pode não estar disponível durante instalação/desinstalação do plugin
   }

   // Abas dinâmicas: cada módulo instalado com config (exceto standalone)
   // Cada aba de módulo só aparece se o perfil tem READ no módulo e o módulo está ativo
   $moduleConfigTabs = PluginNextoolMainConfig::getModuleConfigTabs();
   foreach ($moduleConfigTabs as $tabNum => $meta) {
      $moduleKey = $meta['module_key'] ?? '';

      if ($modManager !== null && $moduleKey !== '') {
         $mod = $modManager->getModule($moduleKey);
         if ($mod && !$mod->isEnabled()) {
            continue;
         }
      }

      if ($moduleKey !== '' && !PluginNextoolPermissionManager::canViewModule($moduleKey) && !$hasGlobalAdmin) {
         continue;
      }
      $key = 'module_' . $moduleKey;
      $nextoolsItem['content'][$key] = [
         'title' => $meta['name'],
         'page'  => $configBase . '&forcetab=PluginNextoolMainConfig$' . $tabNum,
         'icon'  => $meta['icon'],
      ];
   }

   // Módulos standalone instalados: submenu aponta para getConfigPage()
   // Aparece no menu quando instalado E ativo. Itera o mapa de estado (1 query já
   // feita) e só instancia os ativos: getAllModules() materializaria os 43 módulos
   // em TODA página (manifesto de boot, #249).
   if ($modManager !== null) {
      try {
         foreach ($modManager->getModulesStateMap() as $mk => $state) {
            if (empty($state['installed']) || empty($state['enabled'])) {
               continue;
            }
            $mod = $modManager->getModule($mk);
            if ($mod === null) {
               continue;
            }
            // Modulo com classe de menu propria na secao 'nextools' (getMenuRegistration
            // key='nextools'): o item vem do getMenuContent() dela -- titulo, pagina, icone e
            // `links` (botoes do breadcrumb). A classe decide o gate e devolve false para
            // esconder. Nao passa pelo menu_toadd: esta secao e remontada aqui, depois dele.
            $menuClass = plugin_nextool_module_menu_class($mod);
            if ($menuClass !== null) {
               $data = $menuClass::getMenuContent();
               if (is_array($data) && !empty($data['page'])) {
                  // Nome do catálogo no idioma do usuário, como nas abas de módulo.
                  $data['title'] = $modManager->getDisplayName($mk, (string) ($data['title'] ?? $mod->getName()));
                  $nextoolsItem['content']['module_' . $mk] = plugin_nextool_menu_normalize($data);
               }
               continue;
            }
            if (method_exists($mod, 'usesStandaloneConfig') && $mod->usesStandaloneConfig() && $mod->hasConfig()) {
               // A página é a configuração do módulo: a mesma régua do botão do card (nextool-dev#319).
               if (!PluginNextoolPermissionManager::canViewModuleConfig($mk)) {
                  continue;
               }
               $key = 'module_' . $mk;
               $nextoolsItem['content'][$key] = [
                  'title' => $modManager->getDisplayName($mk, (string) $mod->getName()),
                  'page'  => plugin_nextool_menu_page((string)$mod->getConfigPage()),
                  'icon'  => $mod->getIcon(),
               ];
            }
         }
      } catch (Throwable $e) {
         // Silenciar erros na construção do menu
      }
   }

   // "Módulos" primeiro; os demais (abas de módulo, páginas próprias e classes de menu) em ordem
   // alfabética do nome EXIBIDO, no idioma do usuário (nextool-dev#296).
   $nextoolsItem['content'] = plugin_nextool_menu_sort_content($nextoolsItem['content'], ['modulos']);
   // Sem o item "Módulos" (perfil que só usa módulos), o "NexTool" do breadcrumb leva à primeira página.
   if (empty($nextoolsItem['default'])) {
      foreach ($nextoolsItem['content'] as $entry) {
         if (!empty($entry['page'])) {
            $nextoolsItem['default'] = $entry['page'];
            break;
         }
      }
   }

   // Só inserir "Nextools" se tem conteúdo (perfil pode não ter nenhuma permissão)
   if (!empty($nextoolsItem['content'])) {
      $ordered = [];
      $inserted = false;
      foreach ($menu as $key => $value) {
         if ($key === 'nextools') continue;
         if (($key === 'ritecadmin' || $key === 'config') && !$inserted) {
            $ordered['nextools'] = $nextoolsItem;
            $inserted = true;
         }
         $ordered[$key] = $value;
      }
      if (!$inserted) {
         $ordered['nextools'] = $nextoolsItem;
      }
      $menu = $ordered;
   }

   // ---- Menus adicionais via getRedefineMenuItems() (genérico) ----
   try {
      if ($modManager === null) {
         $modManager = PluginNextoolModuleManager::getInstance();
      }
      foreach ($modManager->getActiveModules() as $rdKey => $rdModule) {
         if (!method_exists($rdModule, 'getRedefineMenuItems')) {
            continue;
         }
         if (!PluginNextoolPermissionManager::canViewModule($rdKey)) {
            continue;
         }
         $menuData = $rdModule->getRedefineMenuItems();
         if (is_array($menuData) && !empty($menuData['menu_key']) && !empty($menuData['menu'])) {
            $mKey = $menuData['menu_key'];
            $menuData['menu'] = plugin_nextool_menu_normalize((array)$menuData['menu']);
            if (empty($menu[$mKey])) {
               $menu = plugin_nextool_menu_insert(
                  $menu,
                  (string) $mKey,
                  $menuData['menu'],
                  isset($menuData['position']) ? (string) $menuData['position'] : null
               );
            } else {
               // Merge conteúdo se menu já existe
               if (!empty($menuData['menu']['content'])) {
                  $menu[$mKey]['content'] = array_merge(
                     $menu[$mKey]['content'] ?? [],
                     $menuData['menu']['content']
                  );
               }
            }
         }
      }
   } catch (Throwable $e) {
      // Silenciar erros na construção de menus de módulos
   }

   return $menu;
}

function nextool_delete_dir(string $dir): void {
   require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
   PluginNextoolFileHelper::deleteDirectory($dir, false);
}
