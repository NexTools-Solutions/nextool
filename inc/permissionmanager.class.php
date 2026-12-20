<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Permission Manager
 * -------------------------------------------------------------------------
 * Modelo de permissoes NexTool (2026-07). Ver spec normativa em PERMISSIONS.md.
 *
 * Estrutura:
 *   - nextool_admin_global : super-direito (acesso total ao ecossistema).
 *   - nextool_base         : plugin base (catalogo, licenca, logs, core, contato).
 *   - plugin_nextool_module_<key> : 1 direito por modulo, acoes = bits (colunas).
 *
 * Bits do modulo: ACCESS(=READ) + uso proprio (1<<10..1<<19) + admin FIXO
 * (CONFIGURE=UPDATE, PURGE_DATA=PURGE, MANAGE_ITEMS, TOGGLE, MOD_UPDATE, UNINSTALL, VIEW_LOGS).
 *
 * Compat: os metodos canViewModule/canManageModule/... sao mantidos como SHIMS
 * mapeados para os bits novos, para os 36 modulos migrarem um a um (Fase B).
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

class PluginNextoolPermissionManager {

   // ---- Direitos ----
   public const RIGHT_ADMIN_GLOBAL = 'nextool_admin_global';
   public const RIGHT_BASE         = 'nextool_base';
   private const MODULE_RIGHT_PREFIX = 'plugin_nextool_module_';

   // Direitos legados (consolidados no base; mantidos so para a migracao removê-los)
   public const RIGHT_MODULES    = 'plugin_nextool_modules';
   public const RIGHT_ADMIN_TABS = 'plugin_nextool_admin';

   // ---- Bits do super-direito ----
   public const GLOBAL_BIT = 1; // READ em nextool_admin_global
   /** Perfil Super-Admin do GLPI: o unico que recebe o super-direito ao criar o direito (#290). */
   public const SUPER_ADMIN_PROFILE_ID = 4;

   // ---- Bits: Usabilidade (direito de modulo) ----
   public const ACCESS = 1;            // = READ. "Acessar o recurso"
   // Acoes de uso do modulo: 1<<10 .. 1<<19 (declaradas pelo modulo em getProfileRights())
   public const USE_MASK = 0x3FF << 10; // bits 10..19

   // ---- Bits: Administracao do modulo (FIXOS, todos >= 1<<20) ----
   // IMPORTANTE (ordem das colunas): Profile::displayRightsChoiceMatrix faz uksort das
   // colunas -> bits < 1024 vem PRIMEIRO, ordenados por valor; bits >= 1024 vem depois,
   // na ORDEM DE INSERCAO do array. Por isso admin fica todo em bits altos (>= 1<<20) e
   // ACCESS=1 e o unico < 1024 (1a coluna). Assim getProfileRights() (uso inserido antes
   // do admin) rende a matriz agrupada: uso-esquerda (azul) / admin-direita (ambar).
   public const CONFIGURE    = 1 << 20; // "Configurar"
   public const MANAGE_ITEMS = 1 << 21; // "Gerenciar itens" (so modulos com catalogo)
   public const TOGGLE       = 1 << 22; // "Ativar / Desativar"
   public const MOD_UPDATE   = 1 << 23; // "Atualizar"
   public const UNINSTALL    = 1 << 24; // "Desinstalar"
   public const VIEW_LOGS    = 1 << 25; // "Ver logs"
   public const PURGE_DATA   = 1 << 26; // "Apagar dados"

   // Legado de uso ainda em circulacao (autentique/digitalsignature): CREATE=4, DELETE=8
   private const LEGACY_USE = 4 | 8;

   // Bits ALTOS livres para o modulo declarar administracao PROPRIA (ex.: um par
   // Ver/Gerenciar por menu). O bloco fixo (1<<20..1<<26) NAO se move: ele e lido
   // posicionalmente pelo catalogo (canRunModuleAction) nos ~39 modulos.
   public const MODULE_ADMIN_EXTRA_MASK = 0xF << 27; // bits 27..30

   // Mascara completa de bits validos num direito de modulo.
   public const MODULE_MASK = self::ACCESS | self::CONFIGURE | self::PURGE_DATA
      | self::MANAGE_ITEMS | self::TOGGLE | self::MOD_UPDATE | self::UNINSTALL | self::VIEW_LOGS
      | self::USE_MASK | self::LEGACY_USE | self::MODULE_ADMIN_EXTRA_MASK;

   // ---- Bits do direito base (nextool_base) ----
   public const BASE_VIEW_CATALOG  = 1 << 0;
   public const BASE_INSTALL       = 1 << 1;
   /**
    * APOSENTADO (pós-6.66.1): nunca liberou nada. O botão Sincronizar faz licença e catálogo numa
    * chamada só e exige BASE_SYNC_LICENSE. A posição 1<<2 fica RESERVADA (renumerar bit é destrutivo,
    * PERMISSIONS.md § 7.1): não reutilizar. Fora da matriz do perfil e da BASE_MASK.
    */
   public const BASE_SYNC_CATALOG  = 1 << 2;
   public const BASE_VIEW_LICENSE  = 1 << 3;
   public const BASE_SYNC_LICENSE  = 1 << 4;
   public const BASE_ACCEPT_POLICY = 1 << 5;
   public const BASE_VIEW_LOGS     = 1 << 6;
   public const BASE_EXPORT_LOGS   = 1 << 7;
   public const BASE_VIEW_VERSION  = 1 << 8;
   public const BASE_APPLY_UPDATE  = 1 << 9;
   public const BASE_SEND_CONTACT  = 1 << 10;
   public const BASE_MASK = ((1 << 11) - 1) & ~self::BASE_SYNC_CATALOG; // bits 0..10, sem o aposentado 1<<2

   /** @var array<string,bool> */
   private static array $syncedModuleRights = [];

   /**
    * Cache local de direitos carregados do banco (fallback helpdesk).
    * Chave = "profiles_id:rightName", valor = int (bitmask).
    * @var array<string,int>
    */
   private static array $helpdeskRightsCache = [];
   /** @var array<int, true> perfis helpdesk cujos direitos NexTool já foram carregados em bloco */
   private static array $helpdeskRightsLoaded = [];

   // =====================================================================
   // Super-direito e base
   // =====================================================================

   /**
    * Acesso administrativo global ao ecossistema NexTool.
    * NOVO: usa o direito proprio nextool_admin_global (NAO mais config/UPDATE).
    * A migracao concede admin_global a quem tinha config/UPDATE (Super-Admin intacto).
    */
   public static function hasGlobalAdminAccess(): bool {
      if (self::isHelpdeskInterface()) {
         return false;
      }
      return self::haveRight(self::RIGHT_ADMIN_GLOBAL, self::GLOBAL_BIT);
   }

   /**
    * Perfil ativo de interface simplificada (helpdesk/portal).
    *
    * Administracao do NexTool (console, catalogo, configuracao, logs, alertas) e
    * EXCLUSIVA da interface central (PERMISSIONS.md § 8): no helpdesk, todo gate
    * administrativo nega, e o uso fica restrito aos bits que o modulo declara em
    * getHelpdeskRights(). Bit fora disso num perfil helpdesk e residuo (gravado antes
    * da matriz por interface, ou por SQL) e a tela de perfil nem permite desmarca-lo.
    * Contexto sem perfil (CLI, cron) nao e helpdesk.
    */
   public static function isHelpdeskInterface(): bool {
      return ($_SESSION['glpiactiveprofile']['interface'] ?? '') === 'helpdesk';
   }

   /** Alias semantico. */
   public static function canGlobalAdmin(): bool {
      return self::hasGlobalAdminAccess();
   }

   /** Verifica um bit do direito base (nextool_base). */
   public static function canBase(int $bit): bool {
      if (self::isHelpdeskInterface()) {
         return false;
      }
      return self::hasGlobalAdminAccess() || self::haveRight(self::RIGHT_BASE, $bit);
   }

   /** Possui qualquer permissao no bloco base. */
   public static function canBaseAny(): bool {
      return self::canBase(self::BASE_MASK);
   }

   public static function assertCanBase(int $bit): void {
      if (!self::canBase($bit)) {
         self::deny(__('Você não tem permissão para esta ação do NexTool.', 'nextool'));
      }
   }

   // ---------------------------------------------------------------------
   // Bloco base: UM gate por bit (PERMISSIONS.md § 2.1). Cada coluna da matriz
   // do perfil libera o que o rótulo diz e nada mais; todos negam no helpdesk
   // (via canBase). Tela e endpoint usam o MESMO helper.
   // ---------------------------------------------------------------------

   /** "Ver licença": aba Licenciamento e identificador do ambiente no rodapé. */
   public static function canViewLicense(): bool {
      return self::canBase(self::BASE_VIEW_LICENSE);
   }

   /** "Sincronizar licença e catálogo": botão Sincronizar (validate_license; a mesma chamada traz o catálogo). */
   public static function canSyncLicense(): bool {
      return self::canBase(self::BASE_SYNC_LICENSE);
   }

   /** "Aceitar políticas": aceite das políticas de uso (dispara o registro do ambiente). */
   public static function canAcceptPolicy(): bool {
      return self::canBase(self::BASE_ACCEPT_POLICY);
   }

   /** "Ver logs": aba Logs e a grade de eventos. */
   public static function canViewBaseLogs(): bool {
      return self::canBase(self::BASE_VIEW_LOGS);
   }

   /** "Exportar logs": exportação da grade de eventos (exige também "Ver logs"). */
   public static function canExportBaseLogs(): bool {
      return self::canBase(self::BASE_VIEW_LOGS) && self::canBase(self::BASE_EXPORT_LOGS);
   }

   /** "Aplicar atualização": preparar, aplicar e cancelar a atualização da base e restaurar backup. */
   public static function canApplyCoreUpdate(): bool {
      return self::canBase(self::BASE_APPLY_UPDATE);
   }

   /**
    * "Ver versão": consultar versão disponível, pré-requisitos e backups da base. Quem pode
    * aplicar a atualização também consulta (o fluxo de aplicar começa pela consulta).
    */
   public static function canViewCoreVersion(): bool {
      return self::canBase(self::BASE_VIEW_VERSION) || self::canBase(self::BASE_APPLY_UPDATE);
   }

   // =====================================================================
   // Modulos: usabilidade e administracao
   // =====================================================================

   private static function haveModuleRight(string $moduleKey, int $bit): bool {
      return self::haveRight(self::getModuleRightName($moduleKey), $bit);
   }

   /** Usabilidade: o perfil pode USAR (bit de uso) este modulo. */
   public static function canUse(string $moduleKey, int $bit = self::ACCESS): bool {
      if (self::isHelpdeskInterface()) {
         $bit &= self::helpdeskUsableMask($moduleKey);
         return $bit !== 0 && self::haveModuleRight($moduleKey, $bit);
      }
      return self::hasGlobalAdminAccess() || self::haveModuleRight($moduleKey, $bit);
   }

   /** Administracao: o perfil pode ADMINISTRAR (bit de admin) este modulo. */
   public static function canAdmin(string $moduleKey, int $bit): bool {
      if (self::isHelpdeskInterface()) {
         return false;
      }
      return self::hasGlobalAdminAccess() || self::haveModuleRight($moduleKey, $bit);
   }

   public static function assertCanUse(string $moduleKey, int $bit = self::ACCESS): void {
      if (!self::canUse($moduleKey, $bit)) {
         self::deny(__('Você não tem permissão para usar este módulo.', 'nextool'));
      }
   }

   public static function assertCanAdmin(string $moduleKey, int $bit): void {
      if (!self::canAdmin($moduleKey, $bit)) {
         self::deny(__('Você não tem permissão para administrar este módulo.', 'nextool'));
      }
   }

   /**
    * O perfil tem acesso a PELO MENOS um modulo (para decidir se mostra o menu/aba).
    */
   public static function canViewAnyModule(): bool {
      if (self::isHelpdeskInterface()) {
         return false;
      }
      if (self::hasGlobalAdminAccess()) {
         return true;
      }
      foreach (self::getModuleKeysFromDatabase() as $moduleKey) {
         // Mascara de visualizacao do modulo (default ACCESS; modulos que trocaram o
         // bit generico por "Ver <menu>" declaram a sua em getViewMask()).
         if (self::haveModuleRight($moduleKey, self::moduleViewMask($moduleKey))) {
            return true;
         }
      }
      return false;
   }

   /**
    * Bits de ADMINISTRAÇÃO de um módulo: o bloco fixo (CONFIGURE..PURGE_DATA) mais os próprios que ele
    * declara em getModuleAdminRights(). Os de uso (ACCESS, 1<<10..1<<19 de uso) ficam de fora.
    */
   public static function moduleAdminMask(string $moduleKey): int {
      $mask = self::CONFIGURE | self::MANAGE_ITEMS | self::TOGGLE | self::MOD_UPDATE
         | self::UNINSTALL | self::VIEW_LOGS | self::PURGE_DATA;
      foreach (self::moduleDeclaredAdminBits($moduleKey) as $bit) {
         $mask |= (int) $bit;
      }
      return $mask;
   }

   /**
    * O card do módulo aparece no catálogo da base (NexTool > Módulos)? Só com bit de administração
    * do módulo. Bit de uso não leva ao catálogo: até a 6.67.0 a régua era a máscara de visualização
    * (padrão ACCESS, que na maioria dos módulos é uso), e quem só usava um módulo via o card como
    * "Somente visualização" e, por ele, a tela do plugin.
    */
   public static function canSeeModuleInCatalog(string $moduleKey): bool {
      if (self::isHelpdeskInterface()) {
         return false;
      }
      if (self::hasGlobalAdminAccess()) {
         return true;
      }
      return self::haveModuleRight($moduleKey, self::moduleAdminMask($moduleKey));
   }

   /**
    * Porta da tela do plugin base (página de configuração do NexTool e item "Módulos" do menu):
    * algum bit do direito base ou administração de algum módulo. As páginas próprias dos módulos
    * (menu NexTool > <módulo>) seguem os gates de cada módulo e não passam por aqui.
    */
   public static function canViewCatalog(): bool {
      if (self::isHelpdeskInterface()) {
         return false;
      }
      if (self::hasGlobalAdminAccess() || self::canBaseAny()) {
         return true;
      }
      foreach (self::getModuleKeysFromDatabase() as $moduleKey) {
         if (self::haveModuleRight($moduleKey, self::moduleAdminMask($moduleKey))) {
            return true;
         }
      }
      return false;
   }

   // =====================================================================
   // SHIMS de compatibilidade (Fase B migra os modulos para canUse/canAdmin)
   // =====================================================================

   /**
    * "O perfil ve este modulo?" (menu NexTool, card do catalogo, porta do console).
    * Usa a MASCARA DE VISUALIZACAO do modulo: default ACCESS (comportamento historico
    * dos 38 modulos) ou o OR dos "Ver <menu>" para quem aposentou o ACCESS generico.
    */
   public static function canViewModule(string $moduleKey): bool {
      return self::canViewModuleAny($moduleKey);
   }
   /** @deprecated usar canAdmin(key, CONFIGURE) */
   public static function canManageModule(string $moduleKey): bool {
      return self::canAdmin($moduleKey, self::CONFIGURE);
   }
   /** @deprecated uso legado CREATE; migrar para bit de uso proprio */
   public static function canCreateInModule(string $moduleKey): bool {
      return self::canUse($moduleKey, 4 /*CREATE*/); // no portal, só bit declarado em getHelpdeskRights()
   }
   /** @deprecated uso legado DELETE; migrar para bit de uso proprio */
   public static function canDeleteInModule(string $moduleKey): bool {
      return self::canUse($moduleKey, 8 /*DELETE*/); // no portal, só bit declarado em getHelpdeskRights()
   }
   public static function canPurgeModuleDataForModule(string $moduleKey): bool {
      return self::canAdmin($moduleKey, self::PURGE_DATA);
   }

   // =====================================================================
   // Acoes do CATALOGO por bit especifico (2026-07-28)
   //
   // Antes, TODAS as acoes (install/uninstall/enable/disable/update/download)
   // passavam por canManageModule() = CONFIGURE, e o endpoint ainda exigia o
   // super-direito global por cima -- na pratica TOGGLE, MOD_UPDATE e UNINSTALL
   // eram bits INERTES: apareciam na matriz do perfil, o admin marcava e nao
   // tinham efeito nenhum. Agora cada acao tem o seu bit, e estes helpers sao a
   // FONTE UNICA usada pela UI (botoes do card) e pelo endpoint -- foi o
   // desalinhamento UI x backend que escondeu o problema por tanto tempo.
   // =====================================================================

   /** Instalar/baixar modulo e acao do CATALOGO (direito base), nao do modulo:
    *  o modulo pode nem existir no ambiente ainda para ter bits marcados. */
   public static function canInstallModules(): bool {
      return self::canBase(self::BASE_INSTALL);
   }

   /** Ativar / Desativar um modulo instalado. */
   public static function canToggleModule(string $moduleKey): bool {
      return self::canAdmin($moduleKey, self::TOGGLE);
   }

   /** Atualizar um modulo instalado. */
   public static function canUpdateModule(string $moduleKey): bool {
      return self::canAdmin($moduleKey, self::MOD_UPDATE);
   }

   /** Desinstalar um modulo. */
   public static function canUninstallModule(string $moduleKey): bool {
      return self::canAdmin($moduleKey, self::UNINSTALL);
   }

   /**
    * Ver a aba de Logs de um modulo (bit "Ver logs").
    *
    * Helper unico para o gate que TODA aba de log de modulo precisa aplicar: o
    * `Search::show()` NAO aplica o `canView()` do itemtype, entao sem esta checagem
    * explicita a grade lista a auditoria administrativa para qualquer perfil que
    * alcance a aba -- e o bit "Ver logs" fica inerte na matriz de perfil.
    *
    * Uso no topo do `front/<mod>.logs.tab.inc.php`:
    *   if (!PluginNextoolPermissionManager::canViewModuleLogs('<mod>')) {
    *      PluginNextoolCompat::rightError();
    *      return;
    *   }
    */
   public static function canViewModuleLogs(string $moduleKey): bool {
      return self::canAdmin($moduleKey, self::VIEW_LOGS);
   }

   /**
    * Resolve a permissao de UMA acao do catalogo. Usado pelo endpoint e pela UI
    * (mesmo veredito nos dois lados). Acao desconhecida => negado (fail-closed).
    */
   public static function canRunModuleAction(string $action, string $moduleKey): bool {
      switch ($action) {
         case 'install':
            return self::canInstallModules();
         case 'download':
         case 'redownload':
         case 'finalize_update':
            // Sobre módulo JÁ INSTALADO estas três ações trocam os arquivos e rodam a migração:
            // é uma atualização, e exige o bit "Atualizar" do módulo. `BASE_INSTALL` vale só
            // enquanto o módulo ainda não está instalado (baixar, reparar o pacote baixado).
            // Até a 6.59.0 quem tinha só "Instalar módulo" atualizava qualquer módulo por aqui.
            if (self::isModuleInstalled($moduleKey)) {
               return self::canUpdateModule($moduleKey);
            }
            return self::canInstallModules() || self::canUpdateModule($moduleKey);
         case 'enable':
         case 'disable':
            return self::canToggleModule($moduleKey);
         case 'update':
            return self::canUpdateModule($moduleKey);
         case 'uninstall':
            return self::canUninstallModule($moduleKey);
         case 'purge_data':
            return self::canPurgeModuleDataForModule($moduleKey);
      }
      return false;
   }

   /**
    * O módulo está instalado neste ambiente? Decide qual bit as ações de pacote exigem
    * (ver canRunModuleAction). Lê o estado do banco pelo ModuleManager; se não der para saber,
    * responde "instalado" (fail-closed: exige o bit mais restrito).
    */
   private static function isModuleInstalled(string $moduleKey): bool {
      $key = self::normalizeModuleKey($moduleKey);
      if ($key === '') {
         return true;
      }
      try {
         if (!class_exists('PluginNextoolModuleManager')) {
            require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
         }
         return PluginNextoolModuleManager::getInstance()->isInstalled($key);
      } catch (\Throwable $e) {
         return true;
      }
   }

   /** Porteiro do endpoint de acoes: quem nao ve o catalogo nem modulo algum
    *  nao tem o que fazer ali (a autorizacao REAL e por acao, acima). */
   public static function canReachModuleActions(): bool {
      return self::canBase(self::BASE_VIEW_CATALOG) || self::canViewAnyModule();
   }
   /** @deprecated o "modulos global" antigo nao existe mais; equivale a ter acesso a algum */
   public static function canViewModules(): bool {
      return self::canViewAnyModule();
   }
   /** @deprecated gerenciar "todos" agora e admin global */
   public static function canManageModules(): bool {
      return self::hasGlobalAdminAccess();
   }
   public static function canPurgeModuleData(): bool {
      return self::hasGlobalAdminAccess();
   }
   /** @deprecated "abas administrativas" viraram o bloco base */
   public static function canAccessAdminTabs(): bool {
      return self::canBaseAny();
   }
   /**
    * Ações de escrita da configuração que NÃO têm bit próprio (desvincular o ambiente, modo de
    * desinstalação, rotinas, feed de novidades, salvar a configuração, anexar relatório técnico):
    * só o super-direito. Até a 6.59.0 bastava QUALQUER um de "Sincronizar licença", "Aceitar
    * políticas" ou "Aplicar atualização" (OR de máscara), o que também liberava o self-update a
    * quem só tinha um dos outros dois, e o gate não negava no helpdesk. As ações com bit usam os
    * helpers `canSyncLicense()`, `canAcceptPolicy()`, `canApplyCoreUpdate()` etc.
    */
   public static function canManageAdminTabs(): bool {
      return self::hasGlobalAdminAccess();
   }

   public static function assertCanViewModule(string $moduleKey): void {
      if (!self::canViewModule($moduleKey)) {
         self::deny(__('Você não tem permissão para visualizar este módulo.', 'nextool'));
      }
   }
   public static function assertCanManageModule(string $moduleKey): void {
      if (!self::canManageModule($moduleKey)) {
         self::deny(__('Você não tem permissão para gerenciar este módulo.', 'nextool'));
      }
   }
   public static function assertCanCreateInModule(string $moduleKey): void {
      if (!self::canCreateInModule($moduleKey)) {
         self::deny(__('Você não tem permissão para criar registros neste módulo.', 'nextool'));
      }
   }
   public static function assertCanAccessAdminTabs(): void {
      if (!self::canAccessAdminTabs()) {
         self::deny(__('Você não tem permissão para as configurações do NexTool.', 'nextool'));
      }
   }
   public static function assertCanManageAdminTabs(): void {
      if (!self::canManageAdminTabs()) {
         self::deny(__('Você não tem permissão para gerenciar configurações do NexTool.', 'nextool'));
      }
   }

   // =====================================================================
   // Install / Sync / Remove / Migracao
   // =====================================================================

   public static function installRights(): void {
      $migration = new Migration(plugin_version_nextool()['version'] ?? '1.0.0');

      // Cria os direitos novos. A heranca declarada aqui NAO acontece: o addProfileRights do core
      // grava a linha (rights=0) em todos os perfis e o Migration::addRight so herda para perfil
      // SEM linha. A concessao inicial do super-direito e explicita (seedAdminGlobal), abaixo.
      $adminGlobalCreated = self::ensureRightExists(self::RIGHT_ADMIN_GLOBAL, $migration, [Config::$rightname => UPDATE], self::GLOBAL_BIT);
      self::ensureRightExists(self::RIGHT_BASE, $migration, [Config::$rightname => UPDATE], self::BASE_MASK);

      PluginNextoolMigrationHelper::runSilently($migration);
      // Super-direito: SO na criacao do direito (instalacao nova ou reinstalacao) e SO ao
      // Super-Admin. Numa atualizacao o direito ja existe e a decisao do admin prevalece
      // (nextool-dev#290: a migracao antiga religava em todo perfil com config/UPDATE).
      if ($adminGlobalCreated) {
         self::seedAdminGlobal();
      }
      self::migrateLegacyRights();
      self::cleanHelpdeskProfileRights();

      // Apos conceder os direitos no banco, recarrega-os na sessao ATIVA: o admin que
      // acabou de instalar recebe o super-direito no perfil, mas na interface central o
      // gate le da sessao (nao do banco) -- sem isto so valeria apos deslogar/relogar.
      self::reloadActiveProfileRights();
   }

   /**
    * Recarrega os direitos NexTool do perfil ativo do banco para a sessao, apos
    * concede-los no install/upgrade. Cirurgico: atualiza so os direitos 'nextool*' e
    * 'plugin_nextool*' -- NAO reseta entidades ativas nem dispara hooks (ao contrario de
    * Session::changeProfile). No-op quando nao ha sessao (ex.: instalacao via CLI).
    */
   public static function reloadActiveProfileRights(): void {
      $pid = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
      if ($pid <= 0) {
         return;
      }
      global $DB;
      $rows = $DB->request([
         'SELECT' => ['name', 'rights'],
         'FROM'   => 'glpi_profilerights',
         'WHERE'  => [
            'profiles_id' => $pid,
            'OR'          => [
               ['name' => ['LIKE', 'nextool%']],
               ['name' => ['LIKE', 'plugin_nextool%']],
            ],
         ],
      ]);
      foreach ($rows as $row) {
         $_SESSION['glpiactiveprofile'][$row['name']] = (int) $row['rights'];
      }
   }

   public static function removeRights(): void {
      ProfileRight::deleteProfileRights([
         self::RIGHT_ADMIN_GLOBAL, self::RIGHT_BASE,
         self::RIGHT_MODULES, self::RIGHT_ADMIN_TABS,
      ]);
      self::removeAllModuleRights();
   }

   public static function syncModuleRights(?array $moduleKeys = null): void {
      $moduleKeys = $moduleKeys ?? self::getModuleKeysFromDatabase();
      if (empty($moduleKeys)) {
         return;
      }
      $migration = new Migration(plugin_version_nextool()['version'] ?? '1.0.0');
      $changes = false;
      foreach ($moduleKeys as $moduleKey) {
         $normalized = self::normalizeModuleKey($moduleKey);
         if ($normalized === '') {
            continue;
         }
         $rightName = self::getModuleRightName($normalized);
         if (isset(self::$syncedModuleRights[$rightName])) {
            continue;
         }
         // Uma leitura para todos os direitos de módulo (era 1 COUNT por chave do catálogo, #315).
         $existing = $existing ?? self::existingModuleRightNames();
         if (isset($existing[$rightName])) {
            self::$syncedModuleRights[$rightName] = true;
            continue;
         }
         // A heranca declarada nao acontece (o addProfileRights do core ja grava rights=0 em todos
         // os perfis): direito de modulo novo nasce em 0; quem tem o super-direito ja passa nos gates.
         $changes = self::ensureRightExists($rightName, $migration, [
            self::RIGHT_ADMIN_GLOBAL => self::GLOBAL_BIT,
            Config::$rightname       => UPDATE,
         ], self::MODULE_MASK) || $changes;
         self::$syncedModuleRights[$rightName] = true;
      }
      if ($changes) {
         PluginNextoolMigrationHelper::runSilently($migration);
      }
   }

   /**
    * Limpa os direitos NexTool dos perfis de interface simplificada (idempotente).
    *
    * A matriz do perfil helpdesk so exibe os bits de getHelpdeskRights(); um bit gravado
    * antes dela (ou por SQL) fica invisivel e impossivel de desmarcar pela tela. Os gates
    * ja ignoram esses bits no helpdesk (canUse/canAdmin); aqui o banco e saneado:
    *  - super-direito e direito base: zerados (administracao nunca e do helpdesk);
    *  - direito de modulo: so os bits declarados em getHelpdeskRights(); modulo que nao
    *    carrega aqui perde apenas os bits de administracao (nao se apaga uso legitimo
    *    sem saber o que o modulo declara).
    *
    * @return int quantidade de linhas alteradas
    */
   public static function cleanHelpdeskProfileRights(): int {
      global $DB;
      if (!$DB->tableExists('glpi_profilerights') || !$DB->tableExists('glpi_profiles')) {
         return 0;
      }
      $adminMask = self::CONFIGURE | self::MANAGE_ITEMS | self::TOGGLE | self::MOD_UPDATE
         | self::UNINSTALL | self::VIEW_LOGS | self::PURGE_DATA | self::MODULE_ADMIN_EXTRA_MASK;

      $rows = $DB->request([
         'SELECT'     => ['pr.id', 'pr.name', 'pr.rights'],
         'FROM'       => 'glpi_profilerights AS pr',
         'INNER JOIN' => ['glpi_profiles AS p' => ['ON' => ['p' => 'id', 'pr' => 'profiles_id']]],
         'WHERE'      => [
            'p.interface' => 'helpdesk',
            'pr.rights'   => ['<>', 0],
            'OR'          => [
               'pr.name' => [self::RIGHT_ADMIN_GLOBAL, self::RIGHT_BASE],
               ['pr.name' => ['LIKE', self::MODULE_RIGHT_PREFIX . '%']],
            ],
         ],
      ]);

      $changed = 0;
      foreach ($rows as $row) {
         $name    = (string) $row['name'];
         $current = (int) $row['rights'];
         if ($name === self::RIGHT_ADMIN_GLOBAL || $name === self::RIGHT_BASE) {
            $new = 0;
         } else {
            $moduleKey = substr($name, strlen(self::MODULE_RIGHT_PREFIX));
            $module    = null;
            try {
               if (class_exists('PluginNextoolModuleManager')) {
                  $module = PluginNextoolModuleManager::getInstance()->getModule($moduleKey);
               }
            } catch (\Throwable $e) {
               $module = null;
            }
            // Máscara FIXA do módulo (getHelpdeskRightsMask), não a do momento: o getHelpdeskRights() de
            // módulo de nuvem some sem o vínculo, e um upgrade nessa hora zerava os bits para sempre.
            $new = $module !== null
               ? ($current & self::helpdeskStorableMask($module))
               : ($current & ~$adminMask);
         }
         if ($new !== $current) {
            $DB->update('glpi_profilerights', ['rights' => $new], ['id' => (int) $row['id']]);
            $changed++;
         }
      }
      if ($changed > 0) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[rights] perfis helpdesk: %d direito(s) NexTool saneado(s) (bits fora de getHelpdeskRights)\n",
            $changed
         ));
      }
      return $changed;
   }

   /**
    * Concessao inicial do super-direito: SO ao Super-Admin do GLPI (perfil id 4). Chamada apenas
    * quando o direito acabou de ser criado (installRights). Nenhum outro perfil recebe por padrao
    * (decisao do owner, nextool-dev#290). Perfil 4 ausente ou de interface simplificada: ninguem
    * recebe, e o admin concede pela aba NexTool do perfil.
    */
   private static function seedAdminGlobal(): void {
      global $DB;
      $profile = $DB->request([
         'SELECT' => ['id', 'interface'],
         'FROM'   => 'glpi_profiles',
         'WHERE'  => ['id' => self::SUPER_ADMIN_PROFILE_ID],
         'LIMIT'  => 1,
      ])->current();
      if ($profile === null || ($profile['interface'] ?? 'central') !== 'central') {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[rights] super-direito criado sem dono: perfil Super-Admin (id %d) ausente ou fora da interface central\n",
            self::SUPER_ADMIN_PROFILE_ID
         ));
         return;
      }
      self::grantBit(self::SUPER_ADMIN_PROFILE_ID, self::RIGHT_ADMIN_GLOBAL, self::GLOBAL_BIT);
   }

   /**
    * Migracao dos direitos legados para o novo esquema (idempotente).
    * - Migra plugin_nextool_admin/modules -> nextool_base (aproximado, conservador).
    * - NAO concede o super-direito (ate a 6.44.0 o passo 1 dava nextool_admin_global a todo perfil
    *   com config/UPDATE em TODA instalacao e atualizacao, e nada o retirava -- nextool-dev#290).
    * Os direitos de modulo NAO precisam migracao de bits (READ/UPDATE/PURGE reaproveitados).
    */
   public static function migrateLegacyRights(): void {
      global $DB;
      if (!$DB->tableExists('glpi_profilerights')) {
         return;
      }

      // 2) plugin_nextool_admin -> nextool_base (licenca/logs/core/contato)
      $adminMap = READ | UPDATE; // qualquer nivel antigo -> acesso amplo ao base
      self::copyRightBits(self::RIGHT_ADMIN_TABS, self::RIGHT_BASE,
         static function (int $old): int {
            $out = 0;
            if ($old & READ) {
               $out |= self::BASE_VIEW_LICENSE | self::BASE_VIEW_LOGS | self::BASE_VIEW_VERSION;
            }
            if ($old & UPDATE) {
               $out |= self::BASE_SYNC_LICENSE | self::BASE_ACCEPT_POLICY | self::BASE_APPLY_UPDATE
                  | self::BASE_SEND_CONTACT | self::BASE_EXPORT_LOGS;
            }
            return $out;
         });

      // 3) plugin_nextool_modules -> nextool_base (catalogo)
      self::copyRightBits(self::RIGHT_MODULES, self::RIGHT_BASE,
         static function (int $old): int {
            $out = 0;
            if ($old & READ)   { $out |= self::BASE_VIEW_CATALOG; }
            if ($old & UPDATE) { $out |= self::BASE_INSTALL; }
            return $out;
         });

      // 3b) Migracao concluida: remove os direitos LEGADOS (plugin_nextool_admin e
      //     plugin_nextool_modules), ja copiados para nextool_base via grantBit/OR nos passos
      //     2-3. Sem isso ficam orfaos na matriz de perfil. Os copyRightBits acima rodam ANTES,
      //     entao nenhum bit se perde; idempotente (no-op se ja removidos). Nao ha uso ativo
      //     desses direitos no runtime -- o modelo P1 usa nextool_base.
      $DB->delete('glpi_profilerights', ['name' => [self::RIGHT_ADMIN_TABS, self::RIGHT_MODULES]]);

      // 4) Realinha bits de admin dos direitos de modulo ao contrato atual (admin >= 1<<20).
      //    Versoes anteriores usaram CONFIGURE=2 e PURGE_DATA=16 (bits < 1024), que o GLPI
      //    ordena ANTES do uso na matriz. Move 2 -> CONFIGURE(1<<20) e 16 -> PURGE_DATA(1<<26).
      self::realignModuleAdminBits();
   }

   /**
    * Move os bits de admin legados (CONFIGURE=2, PURGE_DATA=16) dos direitos de modulo
    * para as posicoes atuais (1<<20 / 1<<26). Idempotente. Preserva ACCESS/uso/ciclo de vida.
    */
   private static function realignModuleAdminBits(): void {
      global $DB;
      if (!$DB->tableExists('glpi_profilerights')) {
         return;
      }
      $oldConfigure = 2;
      $oldPurge     = 16;
      $iterator = $DB->request([
         'SELECT' => ['id', 'rights'],
         'FROM'   => 'glpi_profilerights',
         'WHERE'  => ['name' => ['LIKE', self::MODULE_RIGHT_PREFIX . '%']],
      ]);
      foreach ($iterator as $row) {
         $current = (int) $row['rights'];
         $new = $current;
         if ($new & $oldConfigure) { $new = ($new & ~$oldConfigure) | self::CONFIGURE; }
         if ($new & $oldPurge)     { $new = ($new & ~$oldPurge) | self::PURGE_DATA; }
         if ($new !== $current) {
            $DB->update('glpi_profilerights', ['rights' => $new], ['id' => (int) $row['id']]);
         }
      }
   }

   // =====================================================================
   // Metadata (consumido pela tela de perfil)
   // =====================================================================

   /**
    * @return array<int,array{key:string,label:string,right:string}>
    */
   public static function getModuleRightsMetadata(): array {
      $entries = [];
      foreach (self::getModulesMetadata() as $module) {
         $entries[] = [
            'key'   => $module['key'],
            'label' => $module['name'],
            'right' => self::getModuleRightName($module['key']),
         ];
      }
      return $entries;
   }

   /** Rotulos dos bits do direito base (para a matriz do bloco base). */
   public static function getBaseRights(): array {
      return [
         self::BASE_VIEW_CATALOG  => __('Ver catálogo', 'nextool'),
         self::BASE_INSTALL       => __('Instalar módulo', 'nextool'),
         self::BASE_VIEW_LICENSE  => __('Ver licença', 'nextool'),
         self::BASE_SYNC_LICENSE  => __('Sincronizar licença e catálogo', 'nextool'),
         self::BASE_ACCEPT_POLICY => __('Aceitar políticas', 'nextool'),
         self::BASE_VIEW_LOGS     => __('Ver logs', 'nextool'),
         self::BASE_EXPORT_LOGS   => __('Exportar logs', 'nextool'),
         self::BASE_VIEW_VERSION  => __('Ver versão', 'nextool'),
         self::BASE_APPLY_UPDATE  => __('Aplicar atualização', 'nextool'),
         self::BASE_SEND_CONTACT  => __('Abrir suporte', 'nextool'),
      ];
   }

   /**
    * Rotulos padrao de administracao (contrato fixo). Consumido pelo BaseModule.
    * @param bool $hasCatalog inclui "Gerenciar itens"
    * @return array<int,string>
    */
   public static function getAdminRightLabels(bool $hasCatalog): array {
      $rights = [self::CONFIGURE => __('Configurar', 'nextool')];
      if ($hasCatalog) {
         $rights[self::MANAGE_ITEMS] = __('Gerenciar itens', 'nextool');
      }
      $rights[self::TOGGLE]     = __('Ativar / Desativar', 'nextool');
      $rights[self::MOD_UPDATE] = __('Atualizar', 'nextool');
      $rights[self::UNINSTALL]  = __('Desinstalar', 'nextool');
      $rights[self::VIEW_LOGS]  = __('Ver logs', 'nextool');
      $rights[self::PURGE_DATA] = __('Apagar dados', 'nextool');
      return $rights;
   }

   /**
    * Classifica um bit de um direito NexTool em familia visual: 'use' | 'admin' | 'global'.
    * Consumido pela tela de perfil para colorir as colunas (uso=azul, admin=ambar).
    */
   public static function bitFamily(string $field, int $bit): string {
      if ($field === self::RIGHT_ADMIN_GLOBAL) {
         return 'global';
      }
      if ($field === self::RIGHT_BASE) {
         $useBits = self::BASE_VIEW_CATALOG | self::BASE_VIEW_LICENSE | self::BASE_VIEW_LOGS
            | self::BASE_VIEW_VERSION | self::BASE_SEND_CONTACT;
         return ($bit & $useBits) ? 'use' : 'admin';
      }
      // Direito de modulo: o bloco FIXO e sempre admin; alem dele, o modulo pode
      // DECLARAR bits proprios de administracao (getModuleAdminRights) -- ex.: o par
      // Ver/Gerenciar de cada menu. Sem declaracao, o comportamento e o historico.
      $adminBits = self::CONFIGURE | self::PURGE_DATA | self::MANAGE_ITEMS | self::TOGGLE
         | self::MOD_UPDATE | self::UNINSTALL | self::VIEW_LOGS;
      if ($bit & $adminBits) {
         return 'admin';
      }
      foreach (self::moduleDeclaredAdminBits($field) as $declared) {
         if ($bit & $declared) {
            return 'admin';
         }
      }
      return 'use';
   }

   // =====================================================================
   // Internos
   // =====================================================================

   /**
    * Bits que o MODULO declara como administracao propria (familia ambar). Lidos
    * do proprio modulo via BaseModule::getModuleAdminRights(). Retorna [] quando o
    * modulo nao declara nada (comportamento historico dos demais modulos).
    *
    * @return int[] lista de bits
    */
   public static function moduleDeclaredAdminBits(string $rightNameOrKey): array {
      static $cache = [];
      $key = self::normalizeModuleKey(
         strpos($rightNameOrKey, self::MODULE_RIGHT_PREFIX) === 0
            ? substr($rightNameOrKey, strlen(self::MODULE_RIGHT_PREFIX))
            : $rightNameOrKey
      );
      if (isset($cache[$key])) {
         return $cache[$key];
      }
      $bits = [];
      try {
         if (class_exists('PluginNextoolModuleManager')) {
            $mod = PluginNextoolModuleManager::getInstance()->getModule($key);
            if ($mod && method_exists($mod, 'getModuleAdminRights')) {
               $bits = array_keys($mod->getModuleAdminRights());
            }
         }
      } catch (\Throwable $e) {
         $bits = [];
      }
      return $cache[$key] = $bits;
   }

   /**
    * O perfil "ve alguma coisa" deste modulo? Antes era sempre o bit ACCESS; agora
    * o modulo pode declarar uma MASCARA de visualizacao (getViewMask) -- necessario
    * quando o modulo troca o bit generico "acessar" por um Ver por menu.
    */
   /**
    * O perfil pode ABRIR a configuração do módulo (catálogo e submenu Nextools oferecem o link)? Usa o
    * getConfigViewMask() do módulo, que por padrão é o getViewMask() (nextool-dev#319). Só central.
    */
   public static function canViewModuleConfig(string $moduleKey): bool {
      if (self::isHelpdeskInterface()) {
         return false;
      }
      if (self::hasGlobalAdminAccess()) {
         return true;
      }
      $mask = self::moduleViewMask($moduleKey);
      try {
         if (class_exists('PluginNextoolModuleManager')) {
            $mod = PluginNextoolModuleManager::getInstance()->getModule(self::normalizeModuleKey($moduleKey));
            if ($mod && method_exists($mod, 'getConfigViewMask')) {
               $declared = (int) $mod->getConfigViewMask();
               if ($declared > 0) {
                  $mask = $declared;
               }
            }
         }
      } catch (\Throwable $e) {
         // mantem a mascara de visualizacao
      }
      return self::haveModuleRight($moduleKey, $mask);
   }

   public static function canViewModuleAny(string $moduleKey): bool {
      if (self::isHelpdeskInterface()) {
         return false;
      }
      if (self::hasGlobalAdminAccess()) {
         return true;
      }
      return self::haveModuleRight($moduleKey, self::moduleViewMask($moduleKey));
   }

   /**
    * Bits que o perfil helpdesk pode guardar para o módulo (getHelpdeskRightsMask), sem administração.
    * Usado só pelo saneamento: o gate usa helpdeskUsableMask (o que vale agora).
    */
   private static function helpdeskStorableMask(object $module): int {
      $adminMask = self::CONFIGURE | self::MANAGE_ITEMS | self::TOGGLE | self::MOD_UPDATE
         | self::UNINSTALL | self::VIEW_LOGS | self::PURGE_DATA | self::MODULE_ADMIN_EXTRA_MASK;
      try {
         $mask = method_exists($module, 'getHelpdeskRightsMask') ? (int) $module->getHelpdeskRightsMask() : 0;
      } catch (\Throwable $e) {
         // Sem saber o que o módulo declara, não se apaga uso legítimo: só a administração sai.
         return ~$adminMask;
      }
      return $mask & ~$adminMask;
   }

   /**
    * Bits que o modulo declara para a interface simplificada (chaves de
    * getHelpdeskRights()). Modulo que nao declara, ou que nao carrega: 0 (fail-closed).
    */
   public static function helpdeskUsableMask(string $moduleKey): int {
      static $cache = [];
      $key = self::normalizeModuleKey($moduleKey);
      if (isset($cache[$key])) {
         return $cache[$key];
      }
      $mask = 0;
      try {
         if (class_exists('PluginNextoolModuleManager')) {
            $mod = PluginNextoolModuleManager::getInstance()->getModule($key);
            if ($mod && method_exists($mod, 'getHelpdeskRights')) {
               foreach (array_keys((array) $mod->getHelpdeskRights()) as $declaredBit) {
                  $mask |= (int) $declaredBit;
               }
            }
         }
      } catch (\Throwable $e) {
         $mask = 0;
      }
      // Administracao nunca e concedivel no helpdesk, mesmo se um modulo a declarar.
      $adminMask = self::CONFIGURE | self::MANAGE_ITEMS | self::TOGGLE | self::MOD_UPDATE
         | self::UNINSTALL | self::VIEW_LOGS | self::PURGE_DATA | self::MODULE_ADMIN_EXTRA_MASK;
      return $cache[$key] = ($mask & ~$adminMask);
   }

   public static function moduleViewMask(string $moduleKey): int {
      static $cache = [];
      $key = self::normalizeModuleKey($moduleKey);
      if (isset($cache[$key])) {
         return $cache[$key];
      }
      $mask = self::ACCESS;
      try {
         if (class_exists('PluginNextoolModuleManager')) {
            $mod = PluginNextoolModuleManager::getInstance()->getModule($key);
            if ($mod && method_exists($mod, 'getViewMask')) {
               $declared = (int) $mod->getViewMask();
               if ($declared > 0) {
                  $mask = $declared;
               }
            }
         }
      } catch (\Throwable $e) {
         // mantem ACCESS
      }
      return $cache[$key] = $mask;
   }

   public static function getModuleRightName(string $moduleKey): string {
      return self::MODULE_RIGHT_PREFIX . self::normalizeModuleKey($moduleKey);
   }

   /**
    * Verifica um bit de um direito NexTool no perfil ativo, com fallback helpdesk.
    * (cleanProfile() remove direitos de plugin da sessao helpdesk; consultamos o banco.)
    */
   public static function haveRight(string $rightName, int $rightBit): bool {
      if (Session::haveRight($rightName, $rightBit)) {
         return true;
      }
      if (($_SESSION['glpiactiveprofile']['interface'] ?? 'central') !== 'helpdesk') {
         return false;
      }
      $profilesId = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
      if ($profilesId <= 0) {
         return false;
      }
      $cacheKey = $profilesId . ':' . $rightName;
      // Primeiro fallback da requisição: todos os direitos NexTool do perfil em uma consulta (era uma
      // por direito distinto; medido em 2026-11-18: 0,46 ms cada, 49 direitos = 22 ms, #316 ME-37).
      if (!isset(self::$helpdeskRightsLoaded[$profilesId])) {
         self::$helpdeskRightsLoaded[$profilesId] = true;
         global $DB;
         foreach ($DB->request([
            'SELECT' => ['name', 'rights'],
            'FROM'   => 'glpi_profilerights',
            'WHERE'  => [
               'profiles_id' => $profilesId,
               'OR'          => [
                  ['name' => ['LIKE', 'nextool%']],
                  ['name' => ['LIKE', 'plugin_nextool%']],
               ],
            ],
         ]) as $row) {
            self::$helpdeskRightsCache[$profilesId . ':' . $row['name']] = (int) $row['rights'];
         }
      }
      // Direito sem linha na carga (criado depois dela, ou nome fora dos prefixos): consulta própria.
      if (!isset(self::$helpdeskRightsCache[$cacheKey])) {
         global $DB;
         $row = $DB->request([
            'SELECT' => ['rights'],
            'FROM'   => 'glpi_profilerights',
            'WHERE'  => ['profiles_id' => $profilesId, 'name' => $rightName],
            'LIMIT'  => 1,
         ])->current();
         self::$helpdeskRightsCache[$cacheKey] = (int) ($row['rights'] ?? 0);
      }
      return (bool) (self::$helpdeskRightsCache[$cacheKey] & $rightBit);
   }

   private static function deny(string $message): void {
      Session::addMessageAfterRedirect($message, false, ERROR);
      Html::back();
      exit;
   }

   /** @return array<string, true> nomes de direito de módulo que já existem em glpi_profilerights */
   private static function existingModuleRightNames(): array {
      global $DB;
      $names = [];
      foreach ($DB->request([
         'SELECT'   => 'name',
         'DISTINCT' => true,
         'FROM'     => 'glpi_profilerights',
         'WHERE'    => ['name' => ['LIKE', self::MODULE_RIGHT_PREFIX . '%']],
      ]) as $row) {
         $names[(string) $row['name']] = true;
      }
      return $names;
   }

   private static function rightExists(string $rightName): bool {
      return (bool) countElementsInTable('glpi_profilerights', ['name' => $rightName]);
   }

   /**
    * Garante que o direito exista em glpi_profilerights. Se novo, aplica heranca.
    * $mask limita o valor herdado aos bits validos.
    */
   private static function ensureRightExists(string $rightName, Migration $migration, array $inherit, int $mask): bool {
      if (self::rightExists($rightName)) {
         return false;
      }
      try {
         ProfileRight::addProfileRights([$rightName]);
      } catch (\Throwable $e) {
         $code = method_exists($e, 'getCode') ? (int) $e->getCode() : 0;
         if ($code !== 1062 && strpos($e->getMessage(), '1062') === false && strpos($e->getMessage(), 'Duplicate entry') === false) {
            throw $e;
         }
         Toolbox::logInFile('plugin_nextool', "PermissionManager: direito {$rightName} já existia (1062 ignorado).\n");
         return false;
      }
      $migration->addRight($rightName, $mask, $inherit);
      return true;
   }

   private static function removeAllModuleRights(): void {
      global $DB;
      if (!$DB->tableExists('glpi_profilerights')) {
         return;
      }
      $DB->delete('glpi_profilerights', ['name' => ['LIKE', self::MODULE_RIGHT_PREFIX . '%']]);
   }

   /**
    * Remove o direito unico de UM modulo (`plugin_nextool_module_<key>`) de todos os
    * perfis. Chamado no uninstall do modulo para o direito nao ficar orfao na matriz de
    * perfil quando o modulo sai. Os DADOS/tabelas do modulo sao preservados (design de
    * uninstall) -- so a permissao e removida; o syncModuleRights recria o direito (bits
    * zerados) se o modulo for reinstalado. Idempotente (no-op se ja nao existe).
    */
   public static function removeModuleRight(string $moduleKey): void {
      global $DB;
      if (!$DB->tableExists('glpi_profilerights')) {
         return;
      }
      $normalized = self::normalizeModuleKey($moduleKey);
      if ($normalized === '') {
         return;
      }
      $rightName = self::getModuleRightName($normalized);
      $DB->delete('glpi_profilerights', ['name' => $rightName]);
      unset(self::$syncedModuleRights[$rightName]);
   }

   /**
    * Assistente de configuração: concede (OR, nunca tira) o uso do módulo a um perfil. Perfil do portal recebe só o que
    * o módulo declara para o helpdesk (e o ACCESS); administração nunca entra por aqui.
    */
   public static function grantModuleUse(int $profilesId, string $moduleKey, int $mask): void {
      global $DB;
      $profile = $DB->request(['SELECT' => ['interface'], 'FROM' => 'glpi_profiles', 'WHERE' => ['id' => $profilesId], 'LIMIT' => 1])->current();
      if (!$profile) {
         return;
      }
      $mask &= (self::ACCESS | self::USE_MASK);
      if ((string) $profile['interface'] === 'helpdesk') {
         $mask &= (self::ACCESS | self::helpdeskUsableMask($moduleKey));
      }
      if ($mask > 0) {
         self::grantBit($profilesId, self::getModuleRightName($moduleKey), $mask);
      }
   }

   /** Concede (OR) um bit a um direito de um perfil, sem apagar bits existentes. */
   private static function grantBit(int $profilesId, string $rightName, int $bit): void {
      global $DB;
      $row = $DB->request([
         'SELECT' => ['id', 'rights'],
         'FROM'   => 'glpi_profilerights',
         'WHERE'  => ['profiles_id' => $profilesId, 'name' => $rightName],
         'LIMIT'  => 1,
      ])->current();
      if ($row === null) {
         $DB->insert('glpi_profilerights', ['profiles_id' => $profilesId, 'name' => $rightName, 'rights' => $bit]);
         return;
      }
      $current = (int) $row['rights'];
      if (($current & $bit) !== $bit) {
         $DB->update('glpi_profilerights', ['rights' => $current | $bit], ['id' => (int) $row['id']]);
      }
   }

   /** Copia bits de um direito antigo para um novo, por perfil, via callback de mapeamento. */
   private static function copyRightBits(string $from, string $to, callable $map): void {
      global $DB;
      $iterator = $DB->request([
         'SELECT' => ['profiles_id', 'rights'],
         'FROM'   => 'glpi_profilerights',
         'WHERE'  => ['name' => $from],
      ]);
      foreach ($iterator as $row) {
         $mapped = (int) $map((int) $row['rights']);
         if ($mapped !== 0) {
            self::grantBit((int) $row['profiles_id'], $to, $mapped);
         }
      }
   }

   private static function getModuleKeysFromDatabase(): array {
      global $DB;
      $keys = [];
      if (!$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         return $keys;
      }
      $iterator = $DB->request([
         'SELECT' => ['module_key'],
         'FROM'   => 'glpi_plugin_nextool_main_modules',
      ]);
      foreach ($iterator as $row) {
         $normalized = self::normalizeModuleKey($row['module_key'] ?? '');
         if ($normalized !== '') {
            $keys[] = $normalized;
         }
      }
      return $keys;
   }

   /**
    * @return array<int,array{key:string,name:string}>
    */
   private static function getModulesMetadata(): array {
      global $DB;
      $metadata = [];
      if (!$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         return $metadata;
      }
      $iterator = $DB->request([
         'SELECT' => ['module_key', 'name'],
         'FROM'   => 'glpi_plugin_nextool_main_modules',
         'ORDER'  => 'name ASC',
      ]);
      foreach ($iterator as $row) {
         $key = self::normalizeModuleKey($row['module_key'] ?? '');
         if ($key === '') {
            continue;
         }
         $metadata[] = ['key' => $key, 'name' => $row['name'] ?: ucfirst($key)];
      }
      return $metadata;
   }

   /** Regra única da chave (inc/modulekey.inc.php, #310): fora da regra devolve ''. */
   private static function normalizeModuleKey(string $moduleKey): string {
      return plugin_nextool_module_key($moduleKey);
   }
}
