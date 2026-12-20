<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Plugin Configuration Form
 * -------------------------------------------------------------------------
 * Formulário principal de configuração do plugin NexTool Solutions.
 * Este arquivo é incluído via setup.class.php::displayTabContentForItem()
 * e assume que o GLPI já carregou todos os includes necessários.
 * -------------------------------------------------------------------------
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @copyright 2025 Richard Loureiro
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://linkedin.com/in/richard-ti
 * -------------------------------------------------------------------------
 */

// Dois modos de execução:
//  - INCLUÍDO por uma aba (setup.class.php / nextoolmainconfig.class.php): quem inclui
//    já roda no contexto do GLPI e já checou o direito; o flag abaixo sinaliza isso.
//  - ACESSO DIRETO pela URL (issue #252): no GLPI 10 (roteamento PHP puro) o arquivo é
//    servido cru, sem GLPI carregado nem plugin inicializado -- NEXTOOL_PHP_DIR não
//    existia e a página respondia 500. No GLPI 11 o kernel já inicializou o plugin e
//    exige login, mas o direito do NexTool não era conferido. Aqui: bootstrap (no-op
//    no G11), login e a mesma permissão da página standalone (nextoolconfig.form.php).
//    Em CLI (quick-test, console) não existe acesso por URL: o bloco não se aplica.
$nextoolConfigFormDirect = PHP_SAPI !== 'cli' && empty($GLOBALS['nextool_config_form_included']);
if ($nextoolConfigFormDirect) {
   if (!defined('GLPI_ROOT')) {
      include(__DIR__ . '/../../../inc/includes.php');
   }
   Session::checkLoginUser();
   require_once NEXTOOL_PHP_DIR . '/inc/permissionmanager.class.php';
   // Mesma porta da página base (PluginNextoolMainConfig::canView): bit de uso não abre o catálogo.
   if (!PluginNextoolPermissionManager::canViewCatalog()) {
      PluginNextoolCompat::rightError();
   }
}

global $DB;

require_once NEXTOOL_PHP_DIR . '/inc/modulespath.inc.php';
require_once NEXTOOL_PHP_DIR . '/inc/setupwizard.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/permissionmanager.class.php';

$canViewModules     = PluginNextoolPermissionManager::canViewModules();
$canManageModules   = PluginNextoolPermissionManager::canManageModules();
$canPurgeModules    = PluginNextoolPermissionManager::canPurgeModuleData();
$canViewAdminTabs   = PluginNextoolPermissionManager::canAccessAdminTabs();
$canManageAdminTabs = PluginNextoolPermissionManager::canManageAdminTabs();
// Guia Módulos (catálogo): bit da base ou administração de algum módulo, nunca só uso. O nome da
// variável ficou por compatibilidade com os includes das guias (config.modules.tab.inc.php).
$canViewAnyModule   = PluginNextoolPermissionManager::canViewCatalog();
// Um gate por bit do direito base (PERMISSIONS.md § 2.1): os MESMOS helpers do servidor
// (ajax/core_update.php, front/config.save.php, PluginNextoolEventLog::canView).
$canViewLicense     = PluginNextoolPermissionManager::canViewLicense();
$canViewBaseLogs    = PluginNextoolPermissionManager::canViewBaseLogs();
$canSyncLicense     = PluginNextoolPermissionManager::canSyncLicense();
$canViewCoreVersion = PluginNextoolPermissionManager::canViewCoreVersion();
$canApplyCoreUpdate = PluginNextoolPermissionManager::canApplyCoreUpdate();

$coreUpdateAvailable = false;
if ($canViewCoreVersion) {
   require_once NEXTOOL_PHP_DIR . '/inc/coreupdater.class.php';
   $coreUpdateState = PluginNextoolCoreUpdater::getState();
   $coreUpdateAvailable = !empty($coreUpdateState['update_available'])
      || trim((string) ($coreUpdateState['staged_target_version'] ?? '')) !== ''
      || trim((string) ($coreUpdateState['latest_available_version'] ?? '')) !== '';
}
// Versão nova que este servidor não pode instalar (#285): o hero diz o requisito que falta.
$coreUpdateBlockedText = '';
if ($canApplyCoreUpdate && !$coreUpdateAvailable) {
   $coreUpdateBlocked = PluginNextoolCoreUpdater::getBlocked($coreUpdateState);
   if ($coreUpdateBlocked !== null) {
      $coreUpdateBlockedText = PluginNextoolCoreUpdater::describeBlocked($coreUpdateBlocked);
   }
}

// Obtém configuração atual
$config    = PluginNextoolConfig::getConfig();
$distributionSettings = PluginNextoolConfig::getDistributionSettings();
$distributionBaseUrl  = $distributionSettings['base_url'] ?? '';
$distributionClientIdentifier = $distributionSettings['client_identifier'] ?? ($config['client_identifier'] ?? '');
$distributionClientSecret = $distributionSettings['client_secret'] ?? '';

require_once NEXTOOL_PHP_DIR . '/inc/distributionclient.class.php';

$distributionConfigured = $distributionBaseUrl !== '' && $distributionClientIdentifier !== '' && $distributionClientSecret !== '';

// Estado do vínculo de conta (server-driven, persistido em plugin:nextool_account_link pelo validate).
// link_required: download FREE exige vínculo -> a UI troca "Download" por "Vincular conta".
$accountLinkState    = Config::getConfigurationValues('plugin:nextool_account_link');
$accountLinkRequired = ($accountLinkState['link_required'] ?? '0') === '1';
$accountLinked       = ($accountLinkState['linked'] ?? '0') === '1';
$accountEmail        = trim((string) ($accountLinkState['email'] ?? ''));

// Configuração de licença (tabela específica)
require_once NEXTOOL_PHP_DIR . '/inc/licenseconfig.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/logmaintenance.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/configviewstate.class.php';
PluginNextoolLogMaintenance::maybeRun();
$licenseConfig = PluginNextoolLicenseConfig::getDefaultConfig();
$modulesEntitlement = PluginNextoolLicenseValidator::getModulesEntitlement();
$licenseViewState = PluginNextoolConfigViewState::fromLicenseConfig($licenseConfig);
$licenseStatusCode = $licenseViewState['licenseStatusCode'];
$licenseWarnings = $licenseViewState['licenseWarnings'];
$allowedModules = $licenseViewState['allowedModules'];
$hasWildcardAll = $licenseViewState['hasWildcardAll'];
$licensesSnapshot = $licenseViewState['licensesSnapshot'];
$licenseTier = $licenseViewState['licenseTier'];
$licensePlanLabel = $licenseViewState['licensePlanLabel'];
$licensePlanDescription = $licenseViewState['licensePlanDescription'];
$licensePlanBadgeClass = $licenseViewState['licensePlanBadgeClass'];
$isLicenseActive = $licenseViewState['isLicenseActive'];
$isFreeTier = $licenseViewState['isFreeTier'];
$hasValidatedPlan = $licenseViewState['hasValidatedPlan'];
$hasAssignedLicense = $licenseViewState['hasAssignedLicense'];
$hasAcceptedPolicies = $licenseViewState['hasAcceptedPolicies'];
$requiresPolicyAcceptance = $licenseViewState['requiresPolicyAcceptance'];
// Linha de estado de comunicação com o servidor (hero, issue #244).
$nextoolCommLineText  = $licenseViewState['commLineText'];
$nextoolCommLineIcon  = $licenseViewState['commLineIcon'];
$nextoolCommLineClass = $licenseViewState['commLineClass'];

// Carrega ModuleManager para listar módulos
require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/basemodule.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/validationattempt.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/modulecatalog.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/modulecardhelper.class.php';

// A montagem dos cards (descoberta a frio, sync de direitos e o laço por módulo) só serve à guia
// Módulos. Até a 6.59.0 TODA guia da base (Licenciamento, Novidades, Logs, Serviços, Manutenção,
// Sobre) rodava o bloco inteiro e descartava o resultado: cerca de 170 consultas por clique.
// As demais guias só precisam do catálogo em memória (hero e contagem da guia Sobre).
$nextoolNeedsCatalog = !isset($GLOBALS['nextool_show_only_tab']) || $GLOBALS['nextool_show_only_tab'] === 'modules';

$manager = PluginNextoolModuleManager::getInstance();
// Catálogo = fonte da verdade do admin: descoberta sempre A FRIO (como as páginas de
// config dos módulos), para que uma pasta restaurada/copiada manualmente apareça na hora,
// sem esperar a janela de confiança do manifesto de boot (#249, lote B). ~11 ms.
if ($nextoolNeedsCatalog) {
   $manager->discoverModules(true);
}
$loadedModules = $nextoolNeedsCatalog ? $manager->getAllModules() : [];
// Módulos bloqueados por manifesto (#237): module_key => motivo. Sem isto o card
// aparecia normal e o bloqueio era invisível na UI (motivo só no log).
$blockedModules = $nextoolNeedsCatalog ? $manager->getBlockedModules() : [];

// Catálogo agora vem direto do banco (fonte única da verdade)
// PluginNextoolModuleCatalog::all() já lê de glpi_plugin_nextool_main_modules
$catalogMeta = PluginNextoolModuleCatalog::all();

// Verifica se pelo menos um módulo foi liberado (is_available = 1)
$modulesUnlocked = false;
foreach ($catalogMeta as $moduleKey => $meta) {
   if (!empty($meta['is_available'])) {
      $modulesUnlocked = true;
      break;
   }
}
// Aceite das Políticas de Uso deve ser solicitado apenas uma vez por ambiente.
// Usar "catálogo liberado" como proxy fazia o botão Sincronizar pedir confirmação
// repetidamente (ex.: após falhas temporárias ou alterações locais).

// Hero sem "Plano atual" (decisão do owner, 2026-10-08): com licenciamento por módulo, o rótulo de
// plano induzia a erro (um módulo licenciado avulso já o contradiz). O hero mostra a versão do
// NexTool e do GLPI; a situação das licenças fica na guia Licenciamento. Só sobrevivem aqui os
// avisos OPERACIONAIS: catálogo pendente de sincronização e licença suspensa.
if ($requiresPolicyAcceptance) {
   $heroNotice = '';
} elseif (!$modulesUnlocked) {
   // Sem citar as Políticas de Uso: no fluxo vínculo-first o aceite acontece no portal, e o usuário
   // nunca viu política nenhuma nesta tela.
   $heroNotice = __('O catálogo de módulos ainda não foi carregado. Clique em Sincronizar para buscar os módulos disponíveis.', 'nextool');
} elseif ($licenseStatusCode === 'SUSPENDED' && !$isFreeTier) {
   $heroNotice = __('Licença suspensa: renove seu contrato para continuar com acesso a suporte e atualizações.', 'nextool');
} else {
   $heroNotice = '';
}

$modulesState = [];
$stats = [
   'total'     => 0,
   'installed' => 0,
   'enabled'   => 0,
   'disabled'  => 0,
];

// Mapeamento module_key -> tabNum para links "Configurações" apontarem para a aba do módulo em nextoolconfig
$moduleConfigTabMap = [];
if ($nextoolNeedsCatalog && class_exists('PluginNextoolMainConfig')) {
   foreach (PluginNextoolMainConfig::getModuleConfigTabs() as $tabNum => $tabMeta) {
      $moduleConfigTabMap[$tabMeta['module_key'] ?? ''] = $tabNum;
   }
}
$nextoolConfigBaseUrl = PluginNextoolCompat::webDir() . '/front/nextoolconfig.form.php?id=1';

// Catálogo já contém todos os módulos do banco (lista vazia fora da guia Módulos: o laço não roda)
$allModuleKeys = $nextoolNeedsCatalog ? array_keys($catalogMeta) : [];
if ($nextoolNeedsCatalog) {
   PluginNextoolPermissionManager::syncModuleRights($allModuleKeys);
}

$currentPluginVersion = null;
if (function_exists('plugin_version_nextool')) {
   $info = plugin_version_nextool();
   $currentPluginVersion = isset($info['version']) ? (string) $info['version'] : null;
}

// Pré-requisito de download e atualização de módulo: a MESMA lista do verificador de pré-requisitos
// (PluginNextoolPrereqCheck) e do auto-update -- curl para baixar, phar para extrair o .tar.gz. Até a 6.26.2
// a tela exigia o php-zip, que a extração só usa como fallback de pacote .zip: com phar e sem zip ela
// bloqueava o download à toa; com zip e sem phar, deixava baixar e a extração falhava.
require_once NEXTOOL_PHP_DIR . '/inc/coreupdater.class.php';
$missingPackageExtensions = PluginNextoolCoreUpdater::missingRequiredExtensions();

$nextoolWizardStates = $nextoolNeedsCatalog ? PluginNextoolSetupWizard::allStates() : [];

foreach ($allModuleKeys as $moduleKey) {
   $meta = $catalogMeta[$moduleKey] ?? [];

   if (empty($meta)) {
      continue;
   }

   // Catálogo já vem com is_available do banco
   $catalogIsEnabled = (bool) ($meta['is_available'] ?? false);
   // Descontinuado (catálogo, 2026-10-14): quem já o tem INSTALADO continua vendo o card, com o selo
   // "Descontinuado" (antes ele sumia junto com os desativados e não dava nem para desinstalar).
   $isDiscontinued = !empty($meta['is_discontinued']);
   if (!$catalogIsEnabled && !($isDiscontinued && !empty($meta['is_installed']))) {
      // Não exibe módulos desativados no catálogo remoto.
      continue;
   }

   $stats['total']++;

   $moduleInstance = $loadedModules[$moduleKey] ?? null;
   $blockedReason  = $blockedModules[$moduleKey] ?? null;
   $isInstalled = (bool) ($meta['is_installed'] ?? false);
   $isEnabled   = (bool) ($meta['is_enabled'] ?? false);
   $installedVersion = $meta['version'] ?? null;
   $availableVersion = $meta['version'] ?? null; // Catálogo já retorna available_version
   $moduleDownloaded = is_dir(NEXTOOL_MODULES_BASE . '/' . $moduleKey);
   $requiresRemoteDownload = !$moduleDownloaded && $catalogIsEnabled;
   $billingTier = strtoupper($meta['billing_tier'] ?? 'FREE');
   $isPaid = ($billingTier !== 'FREE');
   $isDevModule = ($billingTier === 'DEV');

   // Entitlement do módulo (vem do modules_entitlement do ContainerAPI via cache)
   $moduleEntitlement = $modulesEntitlement[$moduleKey] ?? null;
   $everLicensed = $moduleEntitlement !== null && !empty($moduleEntitlement['ever_licensed']);

   // DEV nomeado numa licença de ambiente fora do plano Desenvolvimento: segue as regras de
   // módulo licenciado (ramo PAID abaixo). O selo e o filtro continuam DEV. Sem nomeação,
   // vale a regra de sempre (DEV só no plano Desenvolvimento).
   $isDevByLicense = $isDevModule && !PluginNextoolLicenseValidator::isDevPlan($licenseTier)
      && PluginNextoolLicenseValidator::isDevModuleGrantedByLicense($moduleKey, $modulesEntitlement);
   $isDevByPlan = $isDevModule && !$isDevByLicense;

      $updateAvailable = false;
   if ($isInstalled) {
      // O catálogo já leu a linha: versão instalada e disponível vêm dele (era 1 SELECT por módulo, #315).
      $installedVersion = $meta['installed_version'] ?? null;
      $availableVersion = $meta['available_version'] ?? $installedVersion;
      $updateAvailable = ($installedVersion && $availableVersion)
         ? version_compare((string) $availableVersion, (string) $installedVersion, '>')
         : false;
   }
   // Se a pasta do módulo não existe, não sinalizar atualização (trata como download pendente)
   if (!$moduleDownloaded || $isDiscontinued) {
      $updateAvailable = false;
   }

   if ($isInstalled) {
      $stats['installed']++;
      if ($isEnabled) {
         $stats['enabled']++;
      }
   }
   if (!$hasValidatedPlan) {
      $isAllowedByPlan = false;
   } elseif ($isDevByPlan) {
      // Módulos DEV: tipo Desenvolvimento (o DEV nomeado em licença cai nas regras abaixo)
      $isAllowedByPlan = PluginNextoolLicenseValidator::isDevPlan($licenseTier);
   } elseif ($hasWildcardAll) {
      // Curinga: desde 2026-11 só o tipo Desenvolvimento recebe (o legado ENTERPRISE virou alias de ANUAL)
      $isAllowedByPlan = true;
   } else {
      // Lista vazia não concede nada (#313): a mesma regra do gate de ativar e atualizar.
      $isAllowedByPlan = PluginNextoolModuleManager::licenseListAllows($allowedModules, (string) $moduleKey);
   }

   $isSuspended = ($licenseStatusCode === 'SUSPENDED');

   // can_download_module: controla download e update (requer licença ativa)
   // can_use_module: controla instalar/ativar/desativar (permissivo se ever_licensed + baixado)
   if ($isDevByPlan) {
      $canDownloadModule = PluginNextoolLicenseValidator::isDevPlan($licenseTier) && $isLicenseActive && !$isFreeTier && $catalogIsEnabled;
      $canUseModule = $canDownloadModule;
   } elseif ($isPaid) {
      // Download/Update: requer licença ativa
      $canDownloadModule = $isLicenseActive && !$isFreeTier && $isAllowedByPlan && $catalogIsEnabled;
      // Instalar/Ativar: livre se ever_licensed + módulo já baixado
      if ($moduleDownloaded && $everLicensed) {
         $canUseModule = $catalogIsEnabled;
      } elseif ($isSuspended && $moduleDownloaded) {
         $canUseModule = $isAllowedByPlan && $catalogIsEnabled;
      } else {
         $canUseModule = $canDownloadModule;
      }
   } else {
      $canDownloadModule = $catalogIsEnabled;
      $canUseModule = $catalogIsEnabled;
   }

   // Módulo incompatível com a major atual (ex.: módulo G11-only visto no GLPI 10) NÃO é
   // baixável: não há artefato para este GLPI e o card mostra "Licenciar"/"Tenho interesse"
   // (não "Download"). Zerar can_download aqui evita que ele apareça no filtro "Download"
   // (e no contador do chip) como se fosse baixável. O botão em si é decidido antes, pela
   // incompatibilidade, então zerar aqui não altera o CTA exibido.
   $isCompatibleWithMajor = PluginNextoolModuleCardHelper::isCompatibleWithCurrentGlpi(
      ['compat_glpi_majors' => $meta['compat_glpi_majors'] ?? null]
   );
   if (!$isCompatibleWithMajor) {
      $canDownloadModule = false;
   }
   // Descontinuado: nada a baixar nem a atualizar (o card só mostra o selo e o que dá para desfazer).
   if ($isDiscontinued) {
      $canDownloadModule = false;
   }

   $hasModuleDbData = $manager->moduleHasData($moduleKey);
   $hasModuleData   = $hasModuleDbData || $moduleDownloaded;
   $moduleHasConfig = $moduleInstance && $moduleInstance->hasConfig();
   $configUrl = null;
   if ($moduleHasConfig && $moduleInstance) {
      // Módulo standalone: sempre usa getConfigPage() direto (página própria)
      if (method_exists($moduleInstance, 'usesStandaloneConfig') && $moduleInstance->usesStandaloneConfig()) {
         $configUrl = $moduleInstance->getConfigPage();
      } else {
         $tabNum = $moduleConfigTabMap[$moduleKey] ?? null;
         if ($tabNum !== null) {
            $configUrl = $nextoolConfigBaseUrl . '&forcetab=' . urlencode('PluginNextoolMainConfig$' . $tabNum);
         } else {
            $configUrl = $moduleInstance->getConfigPage();
         }
      }
   }
   // Card só para quem administra o módulo (algum bit de administração); quem só usa não o vê.
   $moduleCanView = PluginNextoolPermissionManager::canSeeModuleInCatalog($moduleKey);
   if (!$moduleCanView) {
      continue;
   }
   $moduleCanManage = PluginNextoolPermissionManager::canManageModule($moduleKey);
   $moduleCanPurge = PluginNextoolPermissionManager::canPurgeModuleDataForModule($moduleKey);
   // Por acao (2026-07-28): a UI passa a usar os MESMOS helpers do endpoint --
   // botao oferecido == acao autorizada (antes tudo saia de CONFIGURE).
   $moduleCanInstall   = PluginNextoolPermissionManager::canInstallModules();
   $moduleCanToggle    = PluginNextoolPermissionManager::canToggleModule($moduleKey);
   $moduleCanUpdate    = PluginNextoolPermissionManager::canUpdateModule($moduleKey);
   $moduleCanUninstall = PluginNextoolPermissionManager::canUninstallModule($moduleKey);

   // Ordenação por grupo de estado:
   // 1=Update disponível, 2=Ativos ("Configurações"), 3=Instalados DESATIVADOS ("Ativar"),
   // 4=Disponível para instalar, 5=PAID JÁ LICENCIADO ("Download"), 6=Vitrine PAID (sem
   // licença, "Licenciar"), 7=Download (FREE), 8=Bloqueados
   // Buckets de exibição (menor = mais no topo). Dentro de cada um, ordena por downloads.
   // O que o cliente PAGOU vem antes do que ele ainda não comprou (grupo 5 > 6): antes o
   // PAID licenciado caía no mesmo balde dos FREE (abaixo da vitrine) e o módulo comprado
   // aparecia no FIM da lista -- o inverso da expectativa de quem já pagou.
   $sortGroup = 8; // default: bloqueados/edge cases
   if (!empty($updateAvailable)) {
      $sortGroup = 1;
   } elseif ($isEnabled && $moduleDownloaded) {
      $sortGroup = 2; // Ativo -> botão "Configurações" (ANTES dos desativados)
   } elseif ($isInstalled && !$isEnabled && $moduleDownloaded) {
      $sortGroup = 3; // Instalado mas DESATIVADO -> botão "Ativar"
   } elseif ($canUseModule && $moduleDownloaded) {
      $sortGroup = 4;
   } elseif ($isPaid && $canUseModule && $requiresRemoteDownload) {
      $sortGroup = 5; // PAID com entitlement ativo: comprado, falta baixar -> "Download"
   } elseif ($isPaid && !$canUseModule && $requiresRemoteDownload) {
      $sortGroup = 6; // Vitrine PAID: sem licença, botão "Licenciar" visível
   } elseif ($canUseModule && $requiresRemoteDownload) {
      $sortGroup = 7; // FREE disponível para download
   }
   if ($isDiscontinued) {
      $sortGroup = 8; // descontinuado vai para o fim da lista
   }

   // Módulos novos (<30 dias): apenas marca a flag $isNewModule; NÃO promove mais ao
   // topo -- dentro de cada bucket a prioridade é a quantidade de downloads (desempate 3).
   $isNewModule = false;
   $catalogCreation = $meta['date_creation'] ?? null;
   if ($catalogCreation !== null && !$isInstalled && $sortGroup >= 4) {
      $daysSinceCreation = (int) ((time() - strtotime($catalogCreation)) / 86400);
      if ($daysSinceCreation <= 30) {
         $isNewModule = true;
      }
   }

   $modulesState[] = [
      'module_key'        => $moduleKey,
      'name'              => $meta['name'] ?? $moduleKey,
      '_sort_group'       => $sortGroup,
      '_is_new'           => $isNewModule,
      // Módulo incompatível com a major atual (ex.: módulo G11-only visto no GLPI 10):
      // continua no catálogo, mas vai para o FIM da lista (critério 0 do usort).
      '_incompatible'     => !$isCompatibleWithMajor,
      'description'       => $meta['description'] ?? __('Descrição não fornecida.', 'nextool'),
      'version'           => $isInstalled && $installedVersion ? $installedVersion : $availableVersion,
      'installed_version' => $installedVersion,
      'available_version' => $availableVersion,
      'icon'              => $meta['icon'] ?? 'ti ti-puzzle',
      'billing_tier'      => $billingTier,
      'is_paid'           => $isPaid,
      'is_installed'      => $isInstalled,
      'is_enabled'        => $isEnabled,
      'module_downloaded' => $moduleDownloaded,
      'can_download'      => $canDownloadModule,
      'catalog_is_enabled'=> $catalogIsEnabled,
      'is_discontinued'   => $isDiscontinued,
      'update_available'  => $updateAvailable,
      'blocked_reason'    => $blockedReason,
      'has_module_data'   => $hasModuleData,
      'author'            => [
         'name' => NEXTOOL_AUTHOR_NAME,
         'url'  => NEXTOOL_AUTHOR_URL,
      ],
      'plugin_version'       => $currentPluginVersion,
      'min_version_nextools' => $meta['min_version_nextools'] ?? null,
      'website_url'          => $meta['website_url'] ?? null,
      'price_cents'          => $meta['price_cents'] ?? null,
      'category'             => $meta['category'] ?? null,
      'features'             => $meta['features'] ?? [],
      'screenshot_url'       => $meta['screenshot_url'] ?? null,
      'download_count'       => $meta['download_count'] ?? 0,
      // Popup de atualização: vídeo do módulo, notas da versão disponível e o mesmo link do item "Changelogs".
      'video_id'             => $meta['video_id'] ?? null,
      'video_title'          => $meta['video_title'] ?? null,
      'video_image_sha256'   => $meta['video_image_sha256'] ?? null,
      'release_notes'        => $meta['release_notes'] ?? null,
      'changelog_url'        => PluginNextoolModuleCardHelper::buildChangelogUrl($moduleKey),
      'actions_html'      => PluginNextoolModuleCardHelper::renderActions([
         'module_key'              => $moduleKey,
         'is_installed'            => $isInstalled,
         'is_enabled'              => $isEnabled,
         'is_paid'                 => $isPaid,
         'requires_remote_download'=> $requiresRemoteDownload,
         'has_validated_plan'      => $hasValidatedPlan,
         'has_assigned_license'    => $hasAssignedLicense,
         'distribution_configured' => $distributionConfigured,
         'can_use_module'          => $canUseModule,
         'can_download_module'     => $canDownloadModule,
         'name'                    => $meta['name'] ?? $moduleKey,
         'has_module_data'         => $hasModuleData,
         'has_module_db_data'      => $hasModuleDbData,
         'module_downloaded'       => $moduleDownloaded,
         'catalog_is_enabled'      => $catalogIsEnabled,
         'is_discontinued'         => $isDiscontinued,
         'update_available'        => $updateAvailable,
         'account_link_required'   => $accountLinkRequired,
         'plugin_version'          => $currentPluginVersion,
         'min_version_nextools'    => $meta['min_version_nextools'] ?? null,
         'upgrade_url'             => NEXTOOL_SITE_URL,
         'data_url'                => PluginNextoolCompat::webDir() . '/front/module_data.php?module=' . urlencode($moduleKey),
         'config_url'              => $configUrl,
         // Botão Configurações: a máscara que a página de configuração do módulo exige (nextool-dev#319), não só a de
         // ver o módulo. Sem isso, quem só usa o módulo via o botão e recebia "sem permissão para administrar".
         'show_config_button'      => $isInstalled && $moduleHasConfig && PluginNextoolPermissionManager::canViewModuleConfig($moduleKey),
         // Assistente de primeira configuração: pendente vira o botão "Continuar configuração"; com assistente, o menu
         // ganha "Assistente de configuração" para rever (só para quem configura o módulo).
         'wizard_pending'          => $isInstalled && $isEnabled && $configUrl !== null && $moduleCanManage && PluginNextoolSetupWizard::isPending($moduleKey, $nextoolWizardStates),
         'wizard_available'        => $isInstalled && $isEnabled && $configUrl !== null && $moduleCanManage && PluginNextoolSetupWizard::hasWizard($moduleKey),
         'can_manage_admin_tabs'   => $canManageAdminTabs,
         'can_manage_modules'      => $canManageModules,
         'can_purge_modules'       => $canPurgeModules,
         'can_view_modules'        => $canViewModules,
         'can_manage_module'       => $moduleCanManage,
         'can_purge_module'        => $moduleCanPurge,
         // Permissoes por ACAO (2026-07-28) -- mesmos helpers que o endpoint usa
         'can_install_module'      => $moduleCanInstall,
         'can_toggle_module'       => $moduleCanToggle,
         'can_update_module'       => $moduleCanUpdate,
         'can_uninstall_module'    => $moduleCanUninstall,
         'can_view_module'         => $moduleCanView,
         'is_license_suspended'    => $isSuspended,
         'missing_package_extensions' => $missingPackageExtensions,
         'website_url'             => $meta['website_url'] ?? null,
         'compat_glpi_majors'      => $meta['compat_glpi_majors'] ?? null,
         'blocked_reason'          => $blockedReason,
      ]),
   ];
}

usort($modulesState, static function ($a, $b) {
   // (incompatíveis não são mais forçados ao fim: viraram vitrine com Licenciar/Interesse,
   //  precisam ficar visíveis para conversão -- sorteiam pelos buckets/downloads normais.)
   // 1. Grupo de estado (menor = mais prioritário)
   $ga = $a['_sort_group'] ?? 8;
   $gb = $b['_sort_group'] ?? 8;
   if ($ga !== $gb) {
      return $ga <=> $gb;
   }
   // 2. Dentro do mesmo grupo: PAID antes de FREE (nos grupos de descoberta). Os grupos
   //    5/6/7 já são homogêneos por tier -- isto pesa mesmo nos grupos 4 (baixado, pronto
   //    para instalar) e 8 (bloqueados), que continuam misturando PAID e FREE.
   if ($ga >= 4) {
      $pa = ($a['is_paid'] ?? false) ? 0 : 1;
      $pb = ($b['is_paid'] ?? false) ? 0 : 1;
      if ($pa !== $pb) {
         return $pa <=> $pb;
      }
   }
   // 3. Downloads DESC como desempate
   $da = (int) ($a['download_count'] ?? 0);
   $db = (int) ($b['download_count'] ?? 0);
   if ($da !== $db) {
      return $db <=> $da;
   }
   // 4. Nome como fallback final
   return strcasecmp($a['name'] ?? '', $b['name'] ?? '');
});

$stats['disabled'] = $stats['installed'] - $stats['enabled'];

include NEXTOOL_PHP_DIR . '/front/css/config.form.styles.inc.php';

$nextool_show_only_tab = $GLOBALS['nextool_show_only_tab'] ?? null;
$nextool_is_standalone = ($nextool_show_only_tab !== null);

if ($nextool_is_standalone) {
   $tabsRegistry = [
      'modules' => ['id' => 'rt-tab-modulos', 'label' => __('Módulos', 'nextool'), 'icon' => 'ti ti-puzzle', 'allowed' => $canViewAnyModule],
      'licenca' => ['id' => 'rt-tab-licenca', 'label' => __('Licenciamento', 'nextool'), 'icon' => 'ti ti-key', 'allowed' => $canViewLicense],
      'logs'    => ['id' => 'rt-tab-logs', 'label' => __('Logs', 'nextool'), 'icon' => 'ti ti-report-analytics', 'allowed' => $canViewBaseLogs],
      'servicos'  => ['id' => 'rt-tab-servicos', 'label' => __('Serviços', 'nextool'), 'icon' => 'ti ti-briefcase', 'allowed' => $canViewAdminTabs],
      'manutencao' => ['id' => 'rt-tab-manutencao', 'label' => __('Manutenção', 'nextool'), 'icon' => 'ti ti-tool', 'allowed' => $canViewAdminTabs],
      'sobre'     => ['id' => 'rt-tab-sobre', 'label' => __('Sobre', 'nextool'), 'icon' => 'ti ti-info-circle', 'allowed' => $canViewAdminTabs],
   ];
   $canShow = ($nextool_show_only_tab === 'modules' && $canViewAnyModule)
      || ($nextool_show_only_tab === 'licenca' && $canViewLicense)
      || ($nextool_show_only_tab === 'logs' && $canViewBaseLogs)
      || (in_array($nextool_show_only_tab, ['alertas', 'servicos', 'sobre', 'manutencao'], true) && $canViewAdminTabs);
   echo "<div class='m-3' id='nextool-config-form'>";
   if (!$canShow) {
      echo "<div class='alert alert-warning'><i class='ti ti-lock me-2'></i>" . __('Sem permissão para acessar esta seção.', 'nextool') . "</div>";
   }
   $nextool_standalone_output_tab = $canShow ? $nextool_show_only_tab : null;
} else {
   $nextool_standalone_output_tab = null;
}

$tabsRegistry = $tabsRegistry ?? [
   'modules' => [
      'id'      => 'rt-tab-modulos',
      'label'   => __('Módulos', 'nextool'),
      'icon'    => 'ti ti-puzzle',
      'allowed' => $canViewAnyModule,
   ],
   'licenca' => [
      'id'      => 'rt-tab-licenca',
      'label'   => __('Licenciamento', 'nextool'),
      'icon'    => 'ti ti-key',
      'allowed' => $canViewLicense,
   ],
   'servicos' => [
      'id'      => 'rt-tab-servicos',
      'label'   => __('Serviços', 'nextool'),
      'icon'    => 'ti ti-briefcase',
      'allowed' => $canViewAdminTabs,
   ],
   'manutencao' => [
      'id'      => 'rt-tab-manutencao',
      'label'   => __('Manutenção', 'nextool'),
      'icon'    => 'ti ti-tool',
      'allowed' => $canViewAdminTabs,
   ],
   'sobre' => [
      'id'      => 'rt-tab-sobre',
      'label'   => __('Sobre', 'nextool'),
      'icon'    => 'ti ti-info-circle',
      'allowed' => $canViewAdminTabs,
   ],
   // Logs por último (ordem de exibição = ordem deste array).
   'logs' => [
      'id'      => 'rt-tab-logs',
      'label'   => __('Logs', 'nextool'),
      'icon'    => 'ti ti-report-analytics',
      'allowed' => $canViewBaseLogs,
   ],
];
$firstTabKey = null;
foreach ($tabsRegistry as $key => $meta) {
   if ($meta['allowed']) {
      $firstTabKey = $key;
      break;
   }
}

// Hero "Plano atual" reutilizável nas abas administrativas em modo standalone.
// Exibido para qualquer perfil que enxergue a tela (informativo). Botões Sincronizar
// e "Atualização Disponível" seguem o bit de cada um ("Sincronizar licença" / "Aplicar atualização").
// A guia Serviços fica de fora de propósito: é a vitrine e usa a tela inteira (licença e atualização
// continuam no hero das demais guias).
$nextool_hero_standalone = '';
if ($nextool_is_standalone && in_array($nextool_standalone_output_tab, ['modules', 'licenca', 'logs', 'alertas', 'sobre', 'manutencao'], true)) {
   ob_start();
   $nextoolHeroWithMarginTop = false;
   $nextoolHeroDisableSync = false;
   $nextoolHeroHideSync = $requiresPolicyAcceptance || !$canSyncLicense;
   $nextoolHeroShowCoreUpdate = $coreUpdateAvailable && $canApplyCoreUpdate;
   $nextoolHeroCoreUpdateBlocked = $coreUpdateBlockedText;
   $nextoolHeroForcetabMap = [
      'modules' => 'PluginNextoolMainConfig$1',
      'licenca' => 'PluginNextoolMainConfig$3',
      'alertas' => 'PluginNextoolMainConfig$4',
      'logs'      => 'PluginNextoolMainConfig$5',
      'sobre'     => 'PluginNextoolMainConfig$' . PluginNextoolMainConfig::TAB_SOBRE,
      'manutencao' => 'PluginNextoolMainConfig$' . PluginNextoolMainConfig::TAB_MANUTENCAO,
   ];
   $nextoolHeroForcetab = $nextoolHeroForcetabMap[$nextool_standalone_output_tab] ?? 'PluginNextoolMainConfig$1';
   include NEXTOOL_PHP_DIR . '/front/tabs/config.hero.inc.php';
   $nextool_hero_standalone = ob_get_clean();
}
?>

<?php if (!$nextool_is_standalone): ?>
<div class="m-3" id="nextool-config-form">
   <h3>NexTool Solutions - <?php echo __('Conectando soluções, gerando valor', 'nextool'); ?></h3>
     <!-- Abas internas do Nextool -->
     <?php if ($firstTabKey === null): ?>
        <div class="alert alert-warning mt-3">
           <i class="ti ti-lock me-2"></i>
           <?php echo __('Seu perfil não possui permissão para acessar as abas do NexTool.', 'nextool'); ?>
        </div>
     </div>
     <?php return; ?>
     <?php endif; ?>
     <ul class="nav nav-tabs mt-3" id="nextool-config-tabs" role="tablist">
        <?php foreach ($tabsRegistry as $key => $tabMeta): if (!$tabMeta['allowed']) { continue; } ?>
        <?php $isActive = ($key === $firstTabKey) ? ' active' : ''; ?>
        <li class="nav-item" role="presentation">
           <button class="nav-link<?php echo $isActive; ?>"
                   id="<?php echo $tabMeta['id']; ?>-link"
                   type="button"
                   data-bs-toggle="tab"
                   data-bs-target="#<?php echo $tabMeta['id']; ?>"
                   role="tab">
              <i class="<?php echo $tabMeta['icon']; ?> me-1"></i><?php echo PluginNextoolCompat::escape($tabMeta['label']); ?>
           </button>
        </li>
        <?php endforeach; ?>
     </ul>
      <?php
         // Hero informativo: visível para todo perfil que enxerga a tela.
         // Sincronizar e "Atualização Disponível" seguem o bit de cada um, via flags abaixo.
         $nextoolHeroWithMarginTop = true;
         $nextoolHeroDisableSync = false;
         $nextoolHeroHideSync = $requiresPolicyAcceptance || !$canSyncLicense;
         $nextoolHeroShowCoreUpdate = $coreUpdateAvailable && $canApplyCoreUpdate;
         $nextoolHeroCoreUpdateBlocked = $coreUpdateBlockedText;
         // Em modo não-standalone, o JS resolve a aba ativa dinamicamente.
         $nextoolHeroForcetab = '';
         include NEXTOOL_PHP_DIR . '/front/tabs/config.hero.inc.php';
      ?>
<?php endif; ?>

      <?php if (!$nextool_is_standalone): ?><div class="tab-content mt-4" id="nextool-config-tabs-content"><?php endif; ?>

        <?php include NEXTOOL_PHP_DIR . '/front/tabs/config.modules.tab.inc.php'; ?>

        <?php include NEXTOOL_PHP_DIR . '/front/tabs/config.licenca.tab.inc.php'; ?>

        <?php include NEXTOOL_PHP_DIR . '/front/tabs/config.manutencao.tab.inc.php'; ?>
        <?php include NEXTOOL_PHP_DIR . '/front/tabs/config.sobre.tab.inc.php'; ?>
        <?php include NEXTOOL_PHP_DIR . '/front/tabs/config.logs.tab.inc.php'; ?>

        <?php include NEXTOOL_PHP_DIR . '/front/tabs/config.alertas.tab.inc.php'; ?>

        <?php $nextoolVitrineTab = 'servicos'; include NEXTOOL_PHP_DIR . '/front/tabs/config.vitrine.tab.inc.php'; ?>

      <?php if (!$nextool_is_standalone): ?></div></div><?php endif; ?>

<?php
if ($nextool_is_standalone) {
   echo "</div>";
   unset($GLOBALS['nextool_show_only_tab']);
}

// Note: scripts and version vars are included in nextoolconfig.form.php (main page),
// NOT here - because this file is loaded via AJAX tab and <script> tags in innerHTML don't execute.
?>
