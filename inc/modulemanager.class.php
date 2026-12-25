<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - ModuleManager
 * -------------------------------------------------------------------------
 * Gerenciador de módulos do NexTool Solutions.
 * Responsável por:
 * - Descobrir módulos disponíveis (com cache para melhor performance)
 * - Carregar módulos ativos
 * - Gerenciar instalação/desinstalação
 * - Ativar/desativar módulos
 * - Verificar dependências
 * 
 * Manifesto de boot (nextool-dev#249, lote B; substitui o cache de 6.12.1):
 * - GLPI_CACHE_DIR/nextool_boot_manifest.cache guarda os metadados de descoberta
 *   (classe, arquivo, status, versão, stateless) + class-map dos módulos
 * - Caminho quente NÃO instancia módulo inativo: instâncias nascem sob demanda
 *   (getModule); getAllModules() materializa todos (só páginas admin)
 * - Invalidado quando arquivos mudam (chave de filemtime, recomputada no máximo
 *   1x por MANIFEST_TRUST_TTL) e expira 1 h após a construção
 * - Cache é limpo automaticamente ao instalar/desinstalar módulos
 * - Use clearCache() para limpar cache manualmente
 * - Use refreshModules() para forçar atualização do cache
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

// moduleaudit e distributionclient (43 KB + dependencias) sao carregados sob
// demanda onde sao usados (logModuleAction / downloadModuleFromDistribution):
// eram linkados em TODO request pelo boot (#249). modulecatalog fica eager:
// e pequeno e tem chamadores externos.
require_once NEXTOOL_PHP_DIR . '/inc/modulecatalog.class.php';

class PluginNextoolModuleManager {

   /**
    * Colunas de `glpi_plugin_nextool_main_modules` que o cache de linhas carrega no boot (ver
    * moduleRowCacheColumns). Ficam de fora os textos de catálogo: description, description_i18n,
    * features_json, features_i18n e afins.
    */
   private const ROW_CACHE_COLUMNS = [
      'id', 'module_key', 'name', 'name_i18n', 'version', 'available_version', 'min_version_nextools',
      'is_installed', 'is_enabled', 'is_available', 'is_discontinued', 'billing_tier', 'config', 'date_mod',
   ];


   /** @var PluginNextoolModuleManager Instância singleton */
   private static $instance = null;

   /**
    * Secao do profiler nativo (so em modo debug; ver plugin_nextool_prof_start em
    * setup.php). Guardado por function_exists: os testes CLI carregam esta classe
    * sem o setup.php.
    */
   private function nxProf(string $op, string $name): void {
      $fn = 'plugin_nextool_prof_' . $op;
      if (function_exists($fn)) {
         $fn($name);
      }
   }

   /** @var array Instâncias de módulo já criadas neste request (sob demanda) */
   private $modules = [];

   /**
    * Metadados de descoberta (manifesto de boot, nextool-dev#249 lote B):
    * module_key => [class, file, status, version, stateless]. As instâncias em
    * $modules são criadas SOB DEMANDA a partir daqui (getModule()) -- no caminho
    * quente os módulos inativos nunca são instanciados.
    * @var array<string, array>
    */
   private array $discovered = [];

   /** @var bool Descoberta concluída neste request (quente ou fria). */
   private bool $discoveryLoaded = false;

   /** @var bool A última descoberta rodou o caminho FRIO (diagnóstico/testes). */
   private bool $lastDiscoveryCold = false;

   /** @var array Módulos carregados e ativos */
   private $loadedModules = [];

   /** @var string Caminho para diretório de módulos */
   private $modulesPath;

   /** @var string Caminho para diretório de cache */
   private $cachePath;

   /** @var string Manifesto de boot (metadados + class-map), serializado */
   private $cacheFile = 'nextool_boot_manifest.cache';

   /** Formato anterior (até 6.12.1): apagado por higiene ao gravar/limpar. */
   private const LEGACY_CACHE_FILE = 'nextool_modules.cache';

   /** Versão do formato do manifesto (cabeçalho 'format'). */
   private const MANIFEST_FORMAT = 2;

   /**
    * Janela (s) em que o manifesto é aceito pelo mtime do próprio arquivo, sem
    * recomputar a chave de mtimes dos módulos (glob + ~90 stat). Sobrescrevível
    * por define('NEXTOOL_BOOT_MANIFEST_TTL', n) em config/local_define.php; 0 = sempre
    * recomputar (comportamento até 6.12.1).
    */
   private const MANIFEST_TRUST_TTL = 60;

   /** @var int Tempo de expiração do cache em segundos (1 hora) */
   private $cacheExpiration = 3600;

   /** @var string[] Modulos em modo legado (sem module.json) */
   private $legacyModules = [];

   /** @var array<string, string> Modulos bloqueados por manifesto + motivo */
   private $blockedModules = [];

   /**
    * Cache local de tabelas descobertas via BaseModule::getDataTables().
    * Populado sob demanda por getModuleDataTables().
    * @var array<string, string[]>
    */
   private $moduleDataTablesCache = [];

   /**
    * Tabelas `glpi_plugin_nextool_%` que existem no banco, lidas UMA vez por requisição (nome => true).
    * O `$DB->tableExists()` do core só guarda as tabelas que existem: cada módulo sem tabela custava
    * uma consulta ao information_schema por pergunta (#315; no GLPI 12 do DEV, 23 das 52 consultas da
    * guia Módulos). Null = ainda não lido; zerado em dropTablesForModule().
    * @var array<string, true>|null
    */
   private $nextoolTablesCache = null;

   /**
    * Cache per-request das linhas de glpi_plugin_nextool_main_modules.
    * Evita queries repetidas em isInstalled/isEnabled/getBillingTier no mesmo request.
    * Invalidado em clearCache() e em rotas que mutam o estado de módulos.
    * @var array<string, ?array>
    */
   private array $moduleRowCache = [];

   /**
    * Indica se o moduleRowCache foi pré-carregado em bulk via preloadModuleRowCache().
    * Quando true, getModuleRow() pode responder null para keys ausentes sem ir ao banco.
    */
   private bool $rowMapPreloaded = false;

   /**
    * Módulos cujos arquivos PHP foram SUBSTITUÍDOS nesta requisição (download/update/
    * redownload). A classe carregada em memória é a ANTIGA e continuará antiga até o
    * fim do request -- o PHP não redefine uma classe já carregada, e isso independe do
    * OPcache (invalidar o bytecode só afeta os PRÓXIMOS requests).
    *
    * Consequência: nesta requisição é PROIBIDO executar upgrade()/install()/runMigrations()
    * desses módulos e, principalmente, gravar version/schema-marker -- seria registrar
    * "migrado para a versão nova" tendo rodado a migração ANTIGA, e o estado TRAVA
    * (o bump apaga a divergência que faria o sync reexecutar, e o marker desliga o guard
    * de schema-drift). Ver issue #158.
    *
    * A migração real acontece na FASE 2: finalizeModuleUpgrade() (disparada pela UI) ou,
    * como rede de segurança, o CAMINHO B do syncInstalledVersionsFromDisk() no próximo boot.
    *
    * @var array<string, bool> module_key => true
    */
   private array $staleClassModules = [];

   /**
    * (#248) Backoff de upgrade com falha DETERMINÍSTICA. Um upgrade.sql que erra por schema
    * drift falha igual em todo request; sem isto a base retentava (e logava) a cada boot --
    * 106 mil linhas em 20 dias no Portfolio. Estado em glpi_configs (sem migração SQL):
    * <módulo>.sig (assinatura do erro), .count, .next (epoch da próxima tentativa), .to, .error.
    */
   public const UPGRADE_STATE_CONTEXT = 'plugin:nextool_upgrade_state';
   /**
    * State das CronTasks de cada módulo no momento em que foi desativado (nextool-dev#293): o
    * enable devolve esse state em vez de religar tudo. Um valor por módulo, JSON
    * {"<itemtype>::<name>": 0|1}. Sem migração SQL, mesmo padrão do UPGRADE_STATE_CONTEXT.
    */
   public const CRON_STATE_CONTEXT = 'plugin:nextool_cron_state';
   /** Escada de retentativa (s): 1min, 5min, 15min, 1h, 6h. Continua tentando; nunca desiste. */
   private const UPGRADE_RETRY_LADDER = [60, 300, 900, 3600, 21600];
   /** Falhas iguais consecutivas antes de avisar o admin na aba Novidades. */
   private const UPGRADE_ALERT_THRESHOLD = 3;

   /**
    * Teto de reconciliações de schema do CAMINHO A (versão do banco == disco, marker ausente)
    * por requisição (#328). Cada uma roda o upgrade() idempotente do módulo; sem o teto, a
    * primeira carga depois de um purge de cache ou de uma base nova rodaria o upgrade() de
    * todos os módulos instalados num request só. O resto converge nas próximas passagens pelo
    * caminho frio, que $schemaRetryAt antecipa.
    */
   private const SCHEMA_RECONCILE_PER_REQUEST = 3;

   /** Espera (s) até a próxima passagem quando a reconciliação de schema ficou pela metade. */
   private const SCHEMA_RETRY_SECONDS = 60;

   /** Epoch em que o manifesto deixa de valer por haver schema pendente (0 = nada pendente). */
   private int $schemaRetryAt = 0;

   /** @var array<string, string> impressão digital dos arquivos de migração, por módulo (cache da requisição) */
   private array $schemaFingerprints = [];
   /** Memo por request do context de estado de upgrade (null = ainda não lido). */
   private ?array $upgradeStateCache = null;

   /**
    * Construtor privado (padrão Singleton)
    */
   private function __construct() {
      require_once NEXTOOL_PHP_DIR . '/inc/modulespath.inc.php';
      // Nova estrutura: modules em GLPI_PLUGIN_DOC_DIR/nextool/modules (files/_plugins/nextool/modules)
      $this->modulesPath = NEXTOOL_MODULES_BASE;
      
      // Mesma resolução do manifesto de boot (inc/modulespath.inc.php): o autoloader
      // lê o arquivo antes de o manager existir, então os dois têm de concordar.
      if (function_exists('plugin_nextool_boot_manifest_path')) {
         $this->cachePath = dirname(plugin_nextool_boot_manifest_path());
      } elseif (defined('GLPI_CACHE_DIR') && is_dir(GLPI_CACHE_DIR)) {
         $this->cachePath = GLPI_CACHE_DIR;
      } elseif (is_dir(GLPI_ROOT . '/files/_cache')) {
         $this->cachePath = GLPI_ROOT . '/files/_cache';
      } else {
         $this->cachePath = sys_get_temp_dir();
      }
      
      // Garante que diretório de cache existe
      if (!is_dir($this->cachePath)) {
         @mkdir($this->cachePath, 0755, true);
      }
   }

   /**
    * Obtém instância única do ModuleManager
    * 
    * @return PluginNextoolModuleManager
    */
   public static function getInstance() {
      if (self::$instance === null) {
         self::$instance = new self();
      }
      return self::$instance;
   }

   /**
    * Descobre todos os módulos disponíveis
    * Varre o diretório de módulos e carrega as classes
    * Usa cache para melhorar performance
    * 
    * @param bool $forceRefresh Força atualização do cache (ignora cache)
    * @return array Lista de módulos descobertos
    */
   public function discoverModules($forceRefresh = false) {
      // Já descoberto neste request (quente ou frio) e não forçado: devolve as
      // instâncias já criadas (no caminho quente podem ser zero -- ver getModule()).
      if ($this->discoveryLoaded && !$forceRefresh) {
         return $this->modules;
      }

      // Caminho QUENTE: manifesto de boot válido -> só metadados, zero instância.
      if (!$forceRefresh) {
         $this->nxProf('start', 'mm:cacheValid');
         $cacheValid = $this->isCacheValid();
         $this->nxProf('stop', 'mm:cacheValid');
         if ($cacheValid) {
            $this->nxProf('start', 'mm:loadCache');
            $cached = $this->loadCache();
            $this->nxProf('stop', 'mm:loadCache');
            if ($cached !== false) {
               $this->modules           = [];
               $this->discovered        = $cached['modules'];
               $this->blockedModules    = $cached['blocked'];
               $this->legacyModules     = $cached['legacy'];
               $this->discoveryLoaded   = true;
               $this->lastDiscoveryCold = false;
               // Mantém o mapa stateless sempre em dia (auto-cura de arquivo com
               // ownership/permissão errada), a partir dos metadados -- sem instanciar.
               $this->nxProf('start', 'mm:stateless');
               $this->refreshStatelessCache();
               $this->nxProf('stop', 'mm:stateless');
               return $this->modules;
            }
         }
      }

      // Caminho FRIO: descobre do zero -- instancia todos, sincroniza versões com o
      // disco e grava o manifesto para os próximos requests.
      // Bloqueios da descoberta anterior: o log registra só o bloqueio novo ou com motivo
      // diferente (o caminho frio roda pelo menos 1x por hora e repetia o mesmo bloqueio).
      $previousBlocked = $this->readManifest()['blocked'] ?? [];
      if (!is_array($previousBlocked)) {
         $previousBlocked = [];
      }
      $this->modules           = [];
      $this->discovered        = [];
      $this->blockedModules    = [];
      $this->legacyModules     = [];
      $this->discoveryLoaded   = true;
      $this->lastDiscoveryCold = true;

      if (!is_dir($this->modulesPath)) {
         return $this->modules;
      }
      $this->nxProf('start', 'mm:discoverCold');

      // PluginNextoolModuleCatalog::all() agora lê do banco (fonte única da verdade)
      // Fallback para bootstrap modules apenas na primeira instalação
      foreach (PluginNextoolModuleCatalog::all() as $moduleKey => $meta) {
          $dir = $this->modulesPath . '/' . $moduleKey;
          $classFile = $dir . '/inc/' . $moduleKey . '.class.php';

          if (!file_exists($classFile)) {
             continue;
          }

          // Guard de compatibilidade: valida module.json antes de carregar PHP
          $manifestCheck = $this->validateModuleManifest($moduleKey, $dir);
          if ($manifestCheck['status'] === 'blocked') {
             $this->blockedModules[$moduleKey] = $manifestCheck['message'];
             if (($previousBlocked[$moduleKey] ?? null) !== $manifestCheck['message']) {
                Toolbox::logInFile('plugin_nextool', sprintf(
                   "[ModuleManifest] BLOCKED %s: %s\n",
                   $moduleKey,
                   $manifestCheck['message']
                ));
             }
             continue;
          }
          if ($manifestCheck['status'] === 'legacy') {
             $this->legacyModules[] = $moduleKey;
          }

          // Guard de path-resolution: bloqueia módulos com referência hardcoded a /plugins/nextool
          // quando o plugin nextool vive em marketplace/ (path hardcoded resolve para inexistente
          // e derruba o boot). Mensagem orienta o usuário a atualizar o módulo.
          if ($this->moduleHasHardcodedPluginPath($dir)) {
             $this->blockedModules[$moduleKey] = __(
                'Módulo desatualizado: contém referência hardcoded a /plugins/nextool. '
                . 'Atualize o módulo para a versão que utiliza NEXTOOL_PHP_DIR '
                . '(introduzido em NexTool 4.1.3).',
                'nextool'
             );
             continue;
          }

          require_once $classFile;
          $className = 'PluginNextool' . ucfirst($moduleKey);

          if (!class_exists($className)) {
             continue;
          }

          $module = new $className();
          if ($module instanceof PluginNextoolBaseModule) {
             $this->modules[$moduleKey]    = $module;
             $this->discovered[$moduleKey] = $this->describeModule($moduleKey, $className, $module, $manifestCheck['status']);
          }
      }

      // Sincronizar banco.version com disco quando divergente (módulos instalados).
      // Evita botão "Atualizar" visível em estado coerente onde o disco já está na
      // versão alvo mas o banco ficou desatualizado (redeploy, FTP, install manual).
      $this->syncInstalledVersionsFromDisk();

      // Grava o manifesto de boot (metadados + class-map)
      $this->saveCache();

      // Atualiza cache de módulos stateless (usado no boot antes do GLPI carregar)
      $this->refreshStatelessCache();
      $this->nxProf('stop', 'mm:discoverCold');

      return $this->modules;
   }

   /**
    * Metadados de um módulo para o manifesto de boot: o suficiente para o caminho
    * quente instanciar sob demanda e regravar o stateless sem executar código do módulo.
    * Nada de texto traduzível aqui (nome/descrição dependem do idioma da sessão).
    */
   private function describeModule(string $moduleKey, string $className, PluginNextoolBaseModule $module, string $status): array {
      $stateless = [];
      try {
         foreach ((array) $module->getStatelessFiles() as $file) {
            if (is_string($file) && $file !== '') {
               $stateless[] = $file;
            }
         }
      } catch (\Throwable $e) {
         $stateless = [];
      }
      return [
         'key'       => $moduleKey,
         'dir'       => $moduleKey,
         'class'     => $className,
         // relativo a modulesPath: uma mudança de GLPI_VAR_DIR invalida pelo cabeçalho
         'file'      => $moduleKey . '/inc/' . $moduleKey . '.class.php',
         'status'    => $status === 'legacy' ? 'legacy' : 'ok',
         'version'   => (string) $module->getVersion(),
         'stateless' => $stateless,
      ];
   }

   /** Zera a descoberta EM MEMÓRIA (o manifesto em disco continua válido). */
   private function resetDiscovery(): void {
      $this->modules         = [];
      $this->discovered      = [];
      $this->discoveryLoaded = false;
   }

   /**
    * Carrega módulos ativos
    * Inicializa apenas os módulos que estão habilitados no banco
    * 
    * @return array Módulos carregados
    */
   public function loadActiveModules() {
      $this->loadedModules = [];

      // Descobrir módulos disponíveis (quente: só metadados)
      if (!$this->discoveryLoaded) {
         $this->discoverModules();
      }

      // Pré-carrega cache em bulk -- mesma query que seria necessária para listar
      // módulos ativos, mas serve também para isInstalled/isEnabled em cascata
      // (hook redefine_menus, profile, etc.) sem novas queries no mesmo request.
      $this->nxProf('start', 'mm:preloadRows');
      $this->preloadModuleRowCache();
      $this->nxProf('stop', 'mm:preloadRows');

      foreach ($this->moduleRowCache as $moduleKey => $row) {
         if ($row === null) {
            continue;
         }
         if (((int)($row['is_enabled'] ?? 0)) !== 1) {
            continue;
         }
         // Isolamento por módulo: antes, uma exceção no boot de UM módulo saía deste laço e o
         // catch do setup.php abortava todos os módulos seguintes (e o dispatcher) no request --
         // um módulo quebrado desligava em silêncio, por exemplo, a proteção de login do secguard.
         // Agora o módulo com erro só fica fora de loadedModules; os demais carregam normalmente.
         try {
            // Instancia sob demanda (manifesto de boot): módulos inativos nunca são
            // instanciados no caminho quente.
            $module = $this->getModule($moduleKey);
            if ($module === null) {
               continue;
            }
            if ($this->checkDependencies($module)) {
               $this->nxProf('start', 'mm:lang:' . $moduleKey);
               $module->loadModuleLang();
               $this->nxProf('stop', 'mm:lang:' . $moduleKey);
               // onInit() pode disparar migração de schema idempotente (ex.: ensureSchema quando a
               // versão do módulo muda). A Migration do GLPI ecoa a tela de progresso ("Tarefa
               // concluída. (0 segundo)") direto no HTML (Migration::outputMessageToHtml). Como isto
               // roda no BOOT dos módulos (não é ação do usuário), capturamos e descartamos esse
               // output para não vazar uma mensagem fixa no topo da página (bug no GLPI 10).
               $this->nxProf('start', 'mm:onInit:' . $moduleKey);
               ob_start(static function () { return ''; }); // handler descarta (imune ao ob_flush da Migration)
               try {
                  $module->onInit();
               } finally {
                  ob_end_clean();
                  $this->nxProf('stop', 'mm:onInit:' . $moduleKey);
               }
               $this->loadedModules[$moduleKey] = $module;
            }
         } catch (\Throwable $e) {
            Toolbox::logInFile('plugin_nextool', sprintf(
               "[ModuleBoot] %s ignorado neste request (%s: %s em %s:%d)\n",
               $moduleKey,
               get_class($e),
               $e->getMessage(),
               $e->getFile(),
               $e->getLine()
            ));
         }
      }

      return $this->loadedModules;
   }

   /**
    * Obtém todos os módulos disponíveis (descobertos), instanciando os que ainda
    * não foram -- na ordem do catálogo (a mesma do manifesto). Só páginas admin
    * (catálogo, aba de perfil) precisam de TODOS; o boot usa getModule() por chave.
    *
    * @return array Lista de módulos
    */
   public function getAllModules() {
      if (!$this->discoveryLoaded) {
         $this->discoverModules();
      }
      $all = [];
      foreach (array_keys($this->discovered) as $moduleKey) {
         $module = $this->getModule($moduleKey);
         if ($module !== null) {
            $all[$moduleKey] = $module;
         }
      }
      return $all;
   }

   /**
    * Obtém módulos ativos
    *
    * @return array Lista de módulos ativos
    */
   public function getActiveModules() {
      return $this->loadedModules;
   }

   /**
    * Obtém módulo específico pelo module_key, instanciando sob demanda a partir do
    * manifesto de boot. Manifesto inconsistente com o disco (classe movida/renomeada,
    * arquivo removido dentro da janela de confiança) dispara UMA redescoberta a frio.
    *
    * @param string $moduleKey Chave do módulo
    * @return PluginNextoolBaseModule|null
    */
   public function getModule($moduleKey) {
      if (!$this->discoveryLoaded) {
         $this->discoverModules();
      }
      $moduleKey = (string) $moduleKey;
      if (isset($this->modules[$moduleKey])) {
         return $this->modules[$moduleKey];
      }
      $meta = $this->discovered[$moduleKey] ?? null;
      if ($meta === null) {
         return null;
      }
      $module = $this->instantiateFromMeta($moduleKey, $meta);
      if ($module === null) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[ModuleManager] manifesto de boot inconsistente para %s -- redescoberta a frio\n",
            $moduleKey
         ));
         $this->clearCache();
         $this->discoverModules(true);
         return $this->modules[$moduleKey] ?? null;
      }
      return $this->modules[$moduleKey] = $module;
   }

   /**
    * getModule() para AÇÕES DE ADMIN (instalar, ativar/desativar): se o módulo não está
    * no manifesto, redescobre a frio UMA vez antes de desistir. Cobre arquivos de módulo
    * restaurados/copiados manualmente dentro da janela de confiança do manifesto (o
    * manifesto foi construído sem a pasta e ainda é aceito pelo mtime) -- caso real do
    * E2E do template (purge -> restaura a pasta -> instala) e de suporte por rsync.
    * Não usar em hot-path: chave inexistente custaria um caminho frio por request.
    */
   private function getModuleOrRediscover(string $moduleKey): ?PluginNextoolBaseModule {
      $module = $this->getModule($moduleKey);
      if ($module === null && !$this->lastDiscoveryCold) {
         $this->clearCache();
         $this->discoverModules(true);
         $module = $this->getModule($moduleKey);
      }
      return $module;
   }

   /** Instancia um módulo a partir dos metadados do manifesto; null se o disco divergir. */
   private function instantiateFromMeta(string $moduleKey, array $meta): ?PluginNextoolBaseModule {
      $file  = $this->modulesPath . '/' . (string) ($meta['file'] ?? '');
      $class = (string) ($meta['class'] ?? '');
      if ($class === '' || !is_file($file)) {
         return null;
      }
      require_once $file;
      if (!class_exists($class)) {
         return null;
      }
      $module = new $class();
      if (!$module instanceof PluginNextoolBaseModule || $module->getModuleKey() !== $moduleKey) {
         return null;
      }
      return $module;
   }

   /**
    * Instala um módulo
    * 
    * @param string $moduleKey Chave do módulo
    * @return array ['success' => bool, 'message' => string]
    */
   public function installModule($moduleKey) {
      global $DB;

      $module = $this->getModuleOrRediscover((string) $moduleKey);
      $action = 'install';
      $baseContext = [
         'origin'            => 'module_install',
         'requested_modules' => [$moduleKey],
      ];
      
      if (!$module) {
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Módulo não encontrado', 'nextool'), $baseContext);
      }

      // Verifica se já está instalado
      if ($module->isInstalled()) {
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Módulo já está instalado', 'nextool'), $baseContext);
      }

      if (method_exists($module, 'requiresRemoteDownload') && $module->requiresRemoteDownload()) {
         return $this->buildModuleActionResult(
            $moduleKey,
            $action,
            false,
            __('Baixe o módulo antes de instalar usando o botão Download.', 'nextool'),
            $baseContext
         );
      }

      // Verifica pré-requisitos
      $prereq = $module->checkPrerequisites();
      if (!$prereq['success']) {
         return $this->buildModuleActionResult($moduleKey, $action, false, $prereq['message'], $baseContext);
      }

      // Verifica dependências
      if (!$this->checkDependencies($module)) {
         $deps = implode(', ', $module->getDependencies());
         return $this->buildModuleActionResult($moduleKey, $action, false, sprintf(__('Dependências não atendidas: %s', 'nextool'), $deps), $baseContext);
      }

      // Executa instalação do módulo. O install de alguns módulos (aiassist, mailanalyzer) roda
      // Migration::executeMigration, que ecoa a tela de progresso ("Tarefa concluída. (0 segundo)")
      // no HTML. Capturamos esse output para não vazar na UI (handler imune ao ob_flush interno).
      // try/finally: se o install() lançar, o buffer que descarta tudo não pode ficar aberto (engoliria
      // o resto da resposta, inclusive o JSON de erro).
      $obLevel = ob_get_level();
      ob_start(static function () { return ''; });
      try {
         $this->disableSchemaCache();
         $installOk = $module->install();
      } finally {
         self::closeOutputBufferTo($obLevel);
      }
      if (!$installOk) {
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Falha ao executar instalação do módulo', 'nextool'), $baseContext);
      }

      // Registra módulo no banco (marca como instalado) ou atualiza registro existente
      $existing = $DB->request([
         'FROM'  => 'glpi_plugin_nextool_main_modules',
         'WHERE' => ['module_key' => $moduleKey],
         'LIMIT' => 1
      ]);

      $row = $existing->current();
      if ($row !== null) {
         $updateData = [
            'version'            => $module->getVersion(),
            'billing_tier'       => $this->getBillingTier($moduleKey),
            'is_installed'       => 1,
            // Não alteramos is_enabled aqui; ativação é responsabilidade do enableModule()
            'is_available' => isset($row['is_available']) ? $row['is_available'] : 0,
            // A config persistida NÃO é sobrescrita na reinstalação (#228): a linha
            // existente carrega a configuração do cliente, e getConfig() já aplica os
            // defaults por baixo na leitura (chave nova ganha default sem regravar).
            'date_mod'     => date('Y-m-d H:i:s'),
         ];
         
         // O nome vem do catálogo (name/name_i18n, gravados pelo Sincronizar): instalar ou
         // atualizar não o troca pelo getName() do código, que sai no idioma de quem clicou e em
         // alguns módulos é fixo em português (#289). Só preenche quando a linha não tem nome.
         if (trim((string) ($row['name'] ?? '')) === '') {
            $updateData['name'] = $module->getName();
         }

         // Só atualiza available_version se ainda não existir (primeiro install)
         // Caso contrário, mantém a versão do catálogo oficial
         if (empty($row['available_version'])) {
            $updateData['available_version'] = $module->getVersion();
         }
         
         $result = $DB->update(
            'glpi_plugin_nextool_main_modules',
            $updateData,
            ['id' => $row['id']]
         );
      } else {
         // GLPI 10: nome traduzido e config padrão em JSON (acentos como `\u00e1`) precisam do escape.
         $result = $DB->insert(
            'glpi_plugin_nextool_main_modules',
            PluginNextoolDbCompat::row([
               'module_key'    => $moduleKey,
               'name'          => $module->getName(),
               'version'       => $module->getVersion(),
               'available_version' => $module->getVersion(),
               'is_installed'  => 1,
               'billing_tier'  => $this->getBillingTier($moduleKey),
               'is_enabled'    => 0,
               'is_available'  => 0,
               'config'        => json_encode($module->getDefaultConfig()),
               'date_creation' => date('Y-m-d H:i:s')
            ])
         );
      }

      if ($result) {
         // Limpa cache para refletir mudanças
         $this->clearCache();
         $this->refreshModules();

         // Assistente de primeira configuração: SÓ na instalação nova (sem linha anterior). Reinstalação, atualização e
         // sincronização nunca o armam (o upgrade() chama install(), por isso o gancho é aqui e não no módulo).
         if ($row === null) {
            require_once NEXTOOL_PHP_DIR . '/inc/setupwizard.class.php';
            PluginNextoolSetupWizard::arm($moduleKey);
         }

         return $this->buildModuleActionResult(
            $moduleKey,
            $action,
            true,
            __('Módulo instalado com sucesso', 'nextool'),
            $baseContext
         );
      }

      return $this->buildModuleActionResult($moduleKey, $action, false, __('Falha ao registrar módulo no banco', 'nextool'), $baseContext);
   }

   /**
    * Desinstala um módulo.
    * REGRA: NUNCA remove dados nem tabelas; apenas desativa e marca is_installed=0.
    * Para apagar dados/tabelas o usuário deve acionar "Apagar dados" (purgeModuleData).
    *
    * @param string $moduleKey Chave do módulo
    * @return array ['success' => bool, 'message' => string]
    */
   public function uninstallModule($moduleKey) {
      global $DB;

      $module = $this->getModule($moduleKey);
      $action = 'uninstall';
      $baseContext = [
         'origin'            => 'module_uninstall',
         'requested_modules' => [$moduleKey],
      ];
      
      if (!$module) {
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Módulo não encontrado', 'nextool'), $baseContext);
      }

      // Verifica se está instalado
      if (!$module->isInstalled()) {
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Módulo não está instalado', 'nextool'), $baseContext);
      }

      // Desativa primeiro se estiver ativo. Se o desativar falhar, a desinstalação para aqui: seguir
      // zeraria is_enabled sem rodar o onDisable() e deixaria as ações automáticas do módulo ligadas.
      if ($module->isEnabled()) {
         $disabled = $this->disableModule($moduleKey);
         if (empty($disabled['success'])) {
            return $this->buildModuleActionResult($moduleKey, $action, false,
               sprintf(__('Não foi possível desativar o módulo antes de desinstalar: %s', 'nextool'), (string) ($disabled['message'] ?? '')),
               $baseContext);
         }
      }

      // Executa desinstalação do módulo (apenas desregistra; NÃO executa uninstall.sql nem DROP TABLE).
      // Capturamos eventual output de Migration (tela de progresso) para não vazar na UI.
      $obLevel = ob_get_level();
      ob_start(static function () { return ''; });
      try {
         $uninstallOk = $module->uninstall();
      } finally {
         self::closeOutputBufferTo($obLevel);
      }
      if (!$uninstallOk) {
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Falha ao executar desinstalação do módulo', 'nextool'), $baseContext);
      }

      // Remove o direito único do módulo da matriz de perfil (senão fica órfão quando o
      // módulo sai). Os dados/tabelas do módulo permanecem no banco (design de uninstall);
      // só a permissão é removida. Reinstalar recria o direito via syncModuleRights.
      PluginNextoolPermissionManager::removeModuleRight($moduleKey);

      // Marca como não instalado; dados e tabelas do módulo permanecem no banco
      $result = $DB->update(
         'glpi_plugin_nextool_main_modules',
         [
            'is_installed' => 0,
            'is_enabled'   => 0,
            'date_mod'     => date('Y-m-d H:i:s'),
         ],
         ['module_key' => $moduleKey]
      );

      if ($result) {
         require_once NEXTOOL_PHP_DIR . '/inc/jobdispatcher.class.php';
         PluginNextoolJobDispatcher::forgetModule($moduleKey, true);

         // Limpa cache para refletir mudanças
         $this->clearCache();
         $this->refreshModules();
         self::invalidateSessionMenu();

         return $this->buildModuleActionResult($moduleKey, $action, true, __('Módulo desinstalado com sucesso', 'nextool'), $baseContext);
      }

      return $this->buildModuleActionResult($moduleKey, $action, false, __('Falha ao remover módulo do banco', 'nextool'), $baseContext);
   }

   /**
    * Ativa um módulo
    * 
    * @param string $moduleKey Chave do módulo
    * @param array<string, mixed> $context Contexto extra do log da ação (ex.: ['channel' => 'api'])
    * @return array ['success' => bool, 'message' => string]
    */
   public function enableModule($moduleKey, array $context = []) {
      return $this->setEnabledState((string) $moduleKey, 'enable', $context);
   }

   /**
    * Desativa um módulo
    *
    * @param string $moduleKey Chave do módulo
    * @param array<string, mixed> $context Contexto extra do log da ação (ex.: ['channel' => 'api'])
    * @return array ['success' => bool, 'message' => string]
    */
   public function disableModule($moduleKey, array $context = []) {
      return $this->setEnabledState((string) $moduleKey, 'disable', $context);
   }

   /**
    * O ambiente pode ATIVAR este módulo pela licença? FREE sempre; pago pela mesma conferência local do clique
    * de Ativar (prova assinada guardada, sem consultar a rede). Usado pela API de módulos da base.
    */
   public function isLicensedToEnable(string $moduleKey): bool {
      return $this->getBillingTier($moduleKey) === 'FREE' || $this->hasLicenseForModule($moduleKey);
   }

   /**
    * Helper central para enable/disable (ME-15 do audit-deep).
    * Unifica: getModule + pre-flight + license check + DB update + cleanup de cache +
    * cron disable (no path de disable) + hook onEnable/onDisable + audit.
    * Corrige bug pre-existente: early-return de "dependências não atendidas" não chamava
    * buildModuleActionResult, pulava audit.
    *
    * @param string $moduleKey Chave do módulo
    * @param 'enable'|'disable' $action
    * @param array<string, mixed> $context contexto extra do log; 'channel' vira sufixo da origem
    * @return array ['success' => bool, 'message' => string]
    */
   private function setEnabledState(string $moduleKey, string $action, array $context = []): array {
      global $DB;

      $enabled = $action === 'enable';
      $module = $this->getModuleOrRediscover($moduleKey);
      // O log de módulo não tem coluna de canal: quem chama por outro canal (ex.: 'api') fica na origem
      // (module_enable_api), para o histórico separar a tela da API.
      $channel = isset($context['channel']) && preg_match('/^[a-z]{2,16}$/', (string) $context['channel']) === 1
         ? '_' . $context['channel'] : '';
      unset($context['channel']);
      $baseContext = array_merge($context, [
         'origin'            => ($enabled ? 'module_enable' : 'module_disable') . $channel,
         'requested_modules' => [$moduleKey],
      ]);

      if (!$module) {
         return $this->buildModuleActionResult($moduleKey, $action, false,
            __('Módulo não encontrado', 'nextool'), $baseContext);
      }

      // Pre-flight específico de enable/disable
      if ($enabled) {
         if (!$module->isInstalled()) {
            return $this->buildModuleActionResult($moduleKey, $action, false,
               __('Módulo precisa ser instalado primeiro', 'nextool'), $baseContext);
         }
         if ($module->isEnabled()) {
            return $this->buildModuleActionResult($moduleKey, $action, false,
               __('Módulo já está ativo', 'nextool'), $baseContext);
         }
         if (!$this->checkDependencies($module)) {
            $deps = implode(', ', $module->getDependencies());
            return $this->buildModuleActionResult($moduleKey, $action, false,
               sprintf(__('Dependências não atendidas: %s', 'nextool'), $deps),
               $baseContext);
         }
      } else {
         if (!$module->isEnabled()) {
            return $this->buildModuleActionResult($moduleKey, $action, false,
               __('Módulo já está inativo', 'nextool'), $baseContext);
         }
      }

      // Licença para módulos pagos: só para ATIVAR. Desativar é sempre permitido. Até a 6.59.0 a
      // checagem valia nos dois caminhos (bloco colado em enable e disable em 2026-03): o cliente
      // sem licença não conseguia desativar, o desligamento automático de módulo pago sem direito
      // (#246) era recusado em silêncio e o uninstall seguia sem rodar o onDisable().
      $billingTier = $this->getBillingTier($moduleKey);
      if ($enabled && $billingTier !== 'FREE' && !$this->hasLicenseForModule($moduleKey)) {
         return $this->buildModuleActionResult($moduleKey, $action, false,
            __('Este módulo requer uma licença. Nenhuma licença confirmada pelo servidor NexTool inclui este módulo. Clique em "Sincronizar" na configuração do NexTool e tente de novo.', 'nextool'),
            $baseContext);
      }

      // DB update
      $result = $DB->update(
         'glpi_plugin_nextool_main_modules',
         [
            'is_enabled' => $enabled ? 1 : 0,
            'date_mod'   => date('Y-m-d H:i:s'),
         ],
         ['module_key' => $moduleKey]
      );

      if (!$result) {
         return $this->buildModuleActionResult($moduleKey, $action, false,
            $enabled ? __('Falha ao ativar módulo', 'nextool')
                     : __('Falha ao desativar módulo', 'nextool'),
            $baseContext);
      }

      // Cleanup de cache (comum a enable e disable)
      if (!$enabled) {
         unset($this->loadedModules[$moduleKey]);
      }
      $this->resetDiscovery();
      $this->resetRowCache();
      self::invalidateSessionMenu();
      if (class_exists('PluginNextoolMainConfig')) {
         PluginNextoolMainConfig::clearModuleConfigTabsCache();
      }
      // Rotas de API do módulo entram/saem já na próxima chamada (este caminho não passa pelo clearCache()).
      self::invalidateApiRouteCache();

      // Cron tasks: SIMÉTRICO ao ciclo do módulo. Ao DESABILITAR, guarda o state de cada cron e
      // desliga todas (evita "função indefinida" quando o cron dispara com o módulo off). Ao
      // REABILITAR, devolve o state guardado: cron que o admin tinha desligado continua desligada
      // (nextool-dev#293). Cron sem state guardado (registrada depois do disable, ou módulo
      // desativado antes desta versão) volta ao padrão do registro, STATE_WAITING -- senão ficaria
      // morta para sempre (o CronTask::register do install é idempotente e NÃO recupera o state).
      // Chave itemtype::name, não o id: reinstalar recria a linha com outro id.
      // Casa o itemtype por 'PluginNextool<Modulekey>%'. Só grava quando o state muda.
      $savedCronStates = $enabled ? $this->readCronStates($moduleKey) : [];
      $cronSnapshot = [];
      $cronIterator = $DB->request([
         'SELECT' => ['id', 'itemtype', 'name', 'state'],
         'FROM'   => 'glpi_crontasks',
         'WHERE'  => ['itemtype' => ['LIKE', 'PluginNextool' . ucfirst($moduleKey) . '%']]
      ]);
      foreach ($cronIterator as $cronRow) {
         $cronKey = $cronRow['itemtype'] . '::' . $cronRow['name'];
         $current = (int)$cronRow['state'];
         if ($enabled) {
            if ($current === CronTask::STATE_RUNNING) {
               continue; // não mexe em execução em curso
            }
            $target = $savedCronStates[$cronKey] ?? CronTask::STATE_WAITING;
         } else {
            // RUNNING no momento do disable conta como ligada.
            $cronSnapshot[$cronKey] = $current === CronTask::STATE_DISABLE
               ? CronTask::STATE_DISABLE
               : CronTask::STATE_WAITING;
            $target = CronTask::STATE_DISABLE;
         }
         if ($current !== $target) {
            $DB->update('glpi_crontasks', ['state' => $target], ['id' => $cronRow['id']]);
         }
      }
      if ($enabled) {
         $this->clearCronStates($moduleKey);
      } else {
         $this->writeCronStates($moduleKey, $cronSnapshot);
         require_once NEXTOOL_PHP_DIR . '/inc/jobdispatcher.class.php';
         PluginNextoolJobDispatcher::forgetModule($moduleKey);
      }

      // Hook do módulo
      if ($enabled) {
         $module->onEnable();
      } else {
         $module->onDisable();
      }

      // Cloud link (B2, nextool-dev#279): módulo com ferramentas de entrada decide se o endereço
      // declarado à nuvem gera aviso. Redeclara depois da resposta, sem esperar o ciclo de 1 h.
      try {
         $tools = $module->getCloudTools();
      } catch (\Throwable $e) {
         $tools = [];
      }
      if (is_array($tools) && $tools !== []) {
         require_once NEXTOOL_PHP_DIR . '/inc/cloudclient.class.php';
         if (method_exists('PluginNextoolCloudClient', 'afterInboundChange')) {
            try {
               PluginNextoolCloudClient::afterInboundChange();
            } catch (\Throwable $e) {
               // Sem vínculo legível: a reafirmação do ciclo de 1 h cobre.
            }
         }
      }

      return $this->buildModuleActionResult($moduleKey, $action, true,
         $enabled ? __('Módulo ativado com sucesso', 'nextool')
                  : __('Módulo desativado com sucesso', 'nextool'),
         $baseContext);
   }

   /**
    * State guardado das CronTasks do módulo (nextool-dev#293).
    *
    * @return array<string,int> "<itemtype>::<name>" => CronTask::STATE_DISABLE|STATE_WAITING
    */
   private function readCronStates(string $moduleKey): array {
      try {
         $values = Config::getConfigurationValues(self::CRON_STATE_CONTEXT, [$moduleKey]);
      } catch (\Throwable $e) {
         return [];
      }
      $decoded = json_decode((string)($values[$moduleKey] ?? ''), true);
      if (!is_array($decoded)) {
         return [];
      }
      $out = [];
      foreach ($decoded as $cronKey => $state) {
         $state = (int)$state;
         if (is_string($cronKey)
             && ($state === CronTask::STATE_DISABLE || $state === CronTask::STATE_WAITING)) {
            $out[$cronKey] = $state;
         }
      }
      return $out;
   }

   /** Guarda o state das CronTasks no disable. Falha aqui só degrada para o religar-tudo antigo. */
   private function writeCronStates(string $moduleKey, array $states): void {
      if ($states === []) {
         $this->clearCronStates($moduleKey);
         return;
      }
      try {
         Config::setConfigurationValues(
            self::CRON_STATE_CONTEXT,
            PluginNextoolDbCompat::row([$moduleKey => json_encode($states)])
         );
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            'Falha ao guardar o state das ações automáticas de %s: %s', $moduleKey, $e->getMessage()
         ) . "\n");
      }
   }

   private function clearCronStates(string $moduleKey): void {
      try {
         Config::deleteConfigurationValues(self::CRON_STATE_CONTEXT, [$moduleKey]);
      } catch (\Throwable $e) {
         // Sobra inofensiva: o próximo disable sobrescreve.
      }
   }

   /**
    * Verifica dependências de um módulo
    * 
    * @param PluginNextoolBaseModule $module Módulo a verificar
    * @return bool True se todas dependências estão atendidas
    */
   private function checkDependencies($module) {
      $dependencies = $module->getDependencies();
      
      if (empty($dependencies)) {
         return true;
      }

      foreach ($dependencies as $depKey) {
         $depModule = $this->getModule($depKey);
         
         // Dependência não existe
         if (!$depModule) {
            return false;
         }

         // Dependência não está instalada ou ativa
         if (!$depModule->isInstalled() || !$depModule->isEnabled()) {
            return false;
         }
      }

      return true;
   }

   /**
    * Valida module.json para compatibilidade de versao GLPI.
    *
    * Fase 1:
    * - module.json presente + glpi_major errado -> blocked
    * - module.json presente + correto -> ok
    * - module.json ausente -> legacy (warning, ainda carrega)
    *
    * Não registra o bloqueio: quem registra é o caminho frio de discoverModules(), uma
    * vez por bloqueio novo (a checagem roda a cada reconstrução do manifesto).
    *
    * @param string $moduleKey
    * @param string $moduleDir Caminho fisico do diretorio do modulo
    * @return array{status: string, message: string|null}
    */
   private function validateModuleManifest(string $moduleKey, string $moduleDir): array {
      $manifestPath = $moduleDir . '/module.json';

      if (!file_exists($manifestPath)) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            '[ModuleManifest] LEGACY %s: module.json ausente. Atualize o modulo.',
            $moduleKey
         ) . "\n");
         return ['status' => 'legacy', 'message' => null];
      }

      $content = @file_get_contents($manifestPath);
      if ($content === false) {
         return ['status' => 'blocked', 'message' => 'Falha ao ler module.json'];
      }

      $manifest = json_decode($content, true);
      if (!is_array($manifest)) {
         return ['status' => 'blocked', 'message' => 'module.json invalido (JSON malformado)'];
      }

      $currentGlpiMajor = (int) explode('.', GLPI_VERSION)[0];

      // Artefato unico: compat_glpi_majors (CSV "10,11") tem precedencia -- 1 module.json
      // roda em multiplas majors. Modulos antigos (so o inteiro glpi_major) seguem validos
      // pelo ramo de retrocompat abaixo.
      if (isset($manifest['compat_glpi_majors']) && trim((string) $manifest['compat_glpi_majors']) !== '') {
         $compatMajors = array_values(array_filter(array_map(
            static function ($v) { return (int) trim((string) $v); },
            explode(',', (string) $manifest['compat_glpi_majors'])
         )));
         if (!empty($compatMajors) && !in_array($currentGlpiMajor, $compatMajors, true)) {
            $msg = sprintf(
               'Modulo compativel com GLPI %s, mas este ambiente e GLPI %d',
               implode('/', $compatMajors),
               $currentGlpiMajor
            );
            return ['status' => 'blocked', 'message' => $msg];
         }
      } elseif (isset($manifest['glpi_major'])) {
         if ((int) $manifest['glpi_major'] !== $currentGlpiMajor) {
            $msg = sprintf(
               'Modulo construido para GLPI %d, mas este ambiente e GLPI %d',
               (int) $manifest['glpi_major'],
               $currentGlpiMajor
            );
            return ['status' => 'blocked', 'message' => $msg];
         }
      }

      if (isset($manifest['min_plugin_version']) && defined('PLUGIN_NEXTOOL_VERSION')) {
         if (version_compare(PLUGIN_NEXTOOL_VERSION, $manifest['min_plugin_version'], '<')) {
            $msg = sprintf(
               'Requer NexTool >= %s, versao atual %s',
               $manifest['min_plugin_version'],
               PLUGIN_NEXTOOL_VERSION
            );
            return ['status' => 'blocked', 'message' => $msg];
         }
      }

      if (isset($manifest['module_key']) && $manifest['module_key'] !== $moduleKey) {
         $msg = sprintf(
            'module_key no manifesto (%s) difere do esperado (%s)',
            $manifest['module_key'],
            $moduleKey
         );
         return ['status' => 'blocked', 'message' => $msg];
      }

      return ['status' => 'ok', 'message' => null];
   }

   /**
    * Detecta se um módulo contém referência hardcoded a /plugins/nextool.
    *
    * Quando o plugin nextool vive em marketplace/, o pattern hardcoded
    * "GLPI_ROOT . '/plugins/nextool" resolve para path inexistente e
    * derruba o boot via require_once. Esta verificação é feita ANTES
    * do require_once em discoverModules, permitindo bloquear o módulo
    * com mensagem clara em vez de gerar fatal error.
    *
    * Otimização: só roda quando o plugin nextool está em marketplace/
    * (em plugins/ o pattern hardcoded é equivalente a NEXTOOL_PHP_DIR
    * e não causa problema). Lê apenas o início de cada arquivo PHP
    * (4KB) -- suficiente para pegar requires no topo.
    *
    * @param string $moduleDir Diretório do módulo (NEXTOOL_MODULES_BASE/<key>)
    * @return bool true se contém hardcoded e deve ser bloqueado
    */
   private function moduleHasHardcodedPluginPath(string $moduleDir): bool {
      // Só relevante se o próprio plugin nextool está em marketplace/
      if (!defined('NEXTOOL_PHP_DIR') || strpos(NEXTOOL_PHP_DIR, '/marketplace/') === false) {
         return false;
      }

      $needle = "GLPI_ROOT . '/plugins/nextool";
      foreach (['inc', 'ajax', 'front'] as $sub) {
         $subDir = $moduleDir . '/' . $sub;
         if (!is_dir($subDir)) {
            continue;
         }
         foreach (glob($subDir . '/*.php') ?: [] as $phpFile) {
            $head = @file_get_contents($phpFile, false, null, 0, 4096);
            if ($head !== false && strpos($head, $needle) !== false) {
               return true;
            }
         }
      }
      return false;
   }

   /**
    * Retorna modulos em modo legado (sem module.json).
    * @return string[]
    */
   public function getLegacyModules(): array {
      return $this->legacyModules;
   }

   /**
    * Retorna modulos bloqueados por incompatibilidade de manifesto.
    * @return array<string, string> module_key => motivo
    */
   public function getBlockedModules(): array {
      return $this->blockedModules;
   }

   /**
    * Monta contexto básico a partir de dados de licença
    *
    * @param array|null $validation
    * @return array
    */
   private function extractLicenseAuditFields($validation) {
      if (!is_array($validation)) {
         return [];
      }

      $fields = [];
      if (isset($validation['allowed_modules']) && is_array($validation['allowed_modules'])) {
         $fields['allowed_modules'] = $validation['allowed_modules'];
      }
      if (isset($validation['license_status'])) {
         $fields['license_status'] = $validation['license_status'];
      }
      if (isset($validation['plan'])) {
         $fields['plan'] = $validation['plan'];
      }
      return $fields;
   }

   /**
    * Grava auditoria de ação de módulo
    *
    * @param string $moduleKey
    * @param string $action
    * @param array  $options
    * @return void
    */
   private function logModuleAction($moduleKey, $action, array $options = []) {
      $auditFile = NEXTOOL_PHP_DIR . '/inc/moduleaudit.class.php';
      if (!class_exists('PluginNextoolModuleAudit', false) && is_file($auditFile)) {
         require_once $auditFile;
      }
      if (!class_exists('PluginNextoolModuleAudit')) {
         return;
      }

      $payload = array_merge([
         'module_key' => $moduleKey,
         'action'     => $action,
         'source_ip'  => $_SERVER['REMOTE_ADDR'] ?? null,
      ], $options);

      PluginNextoolModuleAudit::log($payload);
   }

   /**
    * Helper central para construir resposta + log
    *
    * @param string $moduleKey
    * @param string $action
    * @param bool   $success
    * @param string $message
    * @param array  $context
    * @param array  $extraResult Chaves extras devolvidas ao chamador (ex.: pending_upgrade).
    *                            O $context vai só para o audit log; isto vai na RESPOSTA.
    * @return array
    */
   private function buildModuleActionResult($moduleKey, $action, $success, $message, array $context = [], array $extraResult = []) {
      $this->logModuleAction($moduleKey, $action, array_merge($context, [
         'result'  => $success ? 1 : 0,
         'message' => $message,
      ]));

      return array_merge($extraResult, [
         'success' => $success,
         'message' => $message,
      ]);
   }

   public function downloadRemoteModule($moduleKey) {
      $action = 'download';
      $baseContext = ['origin' => 'remote_distribution'];

      // Em modo FREE ou SUSPENDED, não permitir download de módulos pagos.
      $blocked = $this->paidPackageBlockReason((string) $moduleKey, 'download');
      if ($blocked !== null) {
         return $this->buildModuleActionResult($moduleKey, $action, false, $blocked, $baseContext);
      }

      $result = $this->downloadModuleFromDistribution($moduleKey);

      // Sideeffect: verificar atualização do core após download bem-sucedido de módulo FREE.
      // Downloads FREE não passam por validateLicense, então este é o único ponto onde a
      // hint de core update é alimentada em ambientes que só usam módulos FREE.
      if ($result['success']) {
         try {
            require_once NEXTOOL_PHP_DIR . '/inc/coreupdater.class.php';
            $updater = new PluginNextoolCoreUpdater();
            $updater->check('stable', 'post_download_sideeffect');
         } catch (\Throwable $e) {
            Toolbox::logInFile('plugin_nextool', '[CoreUpdate] sideeffect check falhou: ' . $e->getMessage() . "\n");
         }
      }

      // Download sobre módulo JÁ instalado troca os arquivos sem tocar em version: o disco
      // fica à frente do banco e a migração precisa da fase 2 (classe nova). Sinalizamos
      // para a UI concluir explicitamente; se ela não concluir, o CAMINHO B do
      // syncInstalledVersionsFromDisk() converge no próximo request. Ver issue #158.
      $needsFinalize = $result['success'] && $this->isInstalled($moduleKey);

      return $this->buildModuleActionResult(
         $moduleKey,
         $action,
         $result['success'],
         $result['message'],
         $needsFinalize ? array_merge($baseContext, ['pending_upgrade' => true]) : $baseContext,
         $needsFinalize ? ['pending_upgrade' => true] : []
      );
   }

   /**
    * Pré-checagem de plano para baixar pacote de módulo PAGO: no plano FREE ou com a licença
    * suspensa o servidor recusaria o manifesto. Fonte única para download, atualização e re-baixar
    * (até a 6.59.0 o re-baixar e a atualização de módulo bloqueado pulavam esta checagem, e o
    * re-baixar apagava os arquivos antes de o servidor recusar).
    *
    * @param string $kind 'download' ou 'update' (só muda o texto)
    * @return string|null motivo da recusa, ou null quando pode seguir
    */
   private function paidPackageBlockReason(string $moduleKey, string $kind): ?string {
      if (!class_exists('PluginNextoolLicenseConfig')) {
         return null;
      }
      $config = PluginNextoolLicenseConfig::getDefaultConfig();
      $plan = isset($config['plan']) && $config['plan'] !== '' && $config['plan'] !== null
         ? strtoupper(trim((string) $config['plan']))
         : 'FREE';
      $licenseStatus = strtoupper(trim((string) ($config['license_status'] ?? '')));
      $freePlan  = $this->isFreePlan($plan);
      $suspended = $licenseStatus === 'SUSPENDED';
      if (!$freePlan && !$suspended) {
         return null;
      }
      if ($this->getBillingTier($moduleKey) === 'FREE') {
         return null;
      }
      if ($freePlan) {
         return $kind === 'update'
            ? __('No modo FREE não há acesso a atualizações de módulos pagos. Os módulos já instalados continuam utilizáveis.', 'nextool')
            : __('No modo FREE não é possível baixar novos módulos pagos. Os módulos já instalados continuam utilizáveis; atualizações e novos downloads ficam indisponíveis até vincular uma licença.', 'nextool');
      }
      return $kind === 'update'
         ? __('Licença suspensa: atualização de módulos pagos bloqueada.', 'nextool')
         : __('Licença suspensa: download de módulos pagos bloqueado.', 'nextool');
   }

   private function downloadModuleFromDistribution(string $moduleKey): array {
      $settings = PluginNextoolConfig::getDistributionSettings();
      $baseUrl  = trim($settings['base_url'] ?? '');
      $clientIdentifier = trim($settings['client_identifier'] ?? '');
      $clientSecret = trim($settings['client_secret'] ?? '');

      if ($baseUrl === '' || $clientIdentifier === '' || $clientSecret === '') {
         return [
            'success' => false,
            'message' => __('Integração de distribuição não configurada.', 'nextool')
         ];
      }

      $client = null;
      try {
         require_once NEXTOOL_PHP_DIR . '/inc/distributionclient.class.php';
         $client = new PluginNextoolDistributionClient($baseUrl, $clientIdentifier, $clientSecret);
         $result = $client->downloadModule($moduleKey);
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf('Falha ao baixar módulo %s: %s', $moduleKey, $e->getMessage()) . "\n");
         // 426 = servidor exige base mais nova: além da mensagem (inalterada), fica um
         // alerta local para o humano que precisa atualizar o plugin (nextool-dev#260).
         if ((int)$e->getCode() === 426) {
            self::notifyBaseOutdated(
               $client !== null ? $client->getLastUpgradeRequiredVersion() : null,
               'download:' . $moduleKey
            );
         }
         return [
            'success' => false,
            'message' => sprintf(__('Falha ao baixar módulo remoto: %s', 'nextool'), $e->getMessage()),
         ];
      }

      $details = sprintf(__('Módulo %s v%s baixado do ContainerAPI.', 'nextool'), $moduleKey, $result['version'] ?? 'unknown');
      Toolbox::logInFile('plugin_nextool', $details . "\n");
      // Os arquivos no disco sao os NOVOS a partir daqui. Invalidar o OPcache AGORA
      // evita o cabo de guerra entre workers com bytecode novo e velho ate a proxima
      // reciclagem (ver invalidateModuleOpcache). Nao afeta esta requisicao -- a classe
      // ja carregada continua a antiga, e e por isso que existe $staleClassModules.
      $this->invalidateModuleOpcache($moduleKey);
      // A partir daqui os arquivos em disco são os NOVOS, mas a classe em memória
      // continua a ANTIGA por todo o resto do request. Marcar ANTES do discoverModules()
      // é essencial: é ele quem chama syncInstalledVersionsFromDisk(), que sem esta marca
      // migraria/bumparia com a definição velha (issue #158).
      $this->staleClassModules[$moduleKey] = true;
      $this->discoverModules(true);
      $this->syncAvailableVersion($moduleKey, $result['version'] ?? null);

      return [
         'success' => true,
         'message' => $details,
         'version' => $result['version'] ?? null,
      ];
   }

   /**
    * Substitui arquivos do modulo no disco sem tocar no banco de dados.
    * Baixa versao fresca do ContainerAPI (validacao completa: HMAC, licenca, entitlement).
    * Tabelas e dados do modulo sao preservados.
    *
    * @param string $moduleKey
    * @return array{success: bool, message: string}
    */
   public function redownloadModule(string $moduleKey): array {
      $action = 'redownload';
      $baseContext = [
         'origin'            => 'module_redownload',
         'requested_modules' => [$moduleKey],
      ];

      $row = $this->getModuleRow($moduleKey);
      if ($row === null) {
         return $this->buildModuleActionResult($moduleKey, $action, false,
            __('Módulo não encontrado no catálogo.', 'nextool'), $baseContext);
      }

      $wasEnabled = (bool) ($row['is_enabled'] ?? 0);

      // Módulo pago em plano FREE ou com licença suspensa: recusa ANTES de tocar em qualquer coisa.
      $blocked = $this->paidPackageBlockReason($moduleKey, !empty($row['is_installed']) ? 'update' : 'download');
      if ($blocked !== null) {
         return $this->buildModuleActionResult($moduleKey, $action, false, $blocked, $baseContext);
      }

      // Desativar temporariamente se habilitado (evita onInit durante substituicao)
      $module = null;
      if ($wasEnabled) {
         $module = $this->getModule($moduleKey);
         if ($module !== null) {
            $module->onDisable();
         }
      }

      // Os arquivos atuais NÃO são apagados aqui. Até a 6.59.0 o diretório do módulo era removido
      // antes do download: se o servidor recusasse o manifesto (plano, vínculo, versão mínima) ou a
      // rede falhasse, o módulo ficava sem arquivos, sem volta. A troca acontece dentro do download
      // (DistributionClient::replaceModuleDirectory), só depois de o pacote novo estar pronto.
      $download = $this->downloadModuleFromDistribution($moduleKey);
      if (!$download['success']) {
         // Nada foi trocado: religa o que o onDisable() acima desligou.
         if ($wasEnabled && $module !== null) {
            try {
               $module->onEnable();
            } catch (Throwable $e) {
               Toolbox::logInFile('plugin_nextool', sprintf("Falha ao religar o módulo %s após re-download recusado: %s\n", $moduleKey, $e->getMessage()));
            }
         }
         return $this->buildModuleActionResult($moduleKey, $action, false,
            $download['message'], $baseContext);
      }

      // Redescobrir modulos com manifestos frescos
      $this->blockedModules = [];
      $this->legacyModules = [];
      $this->discoverModules(true);

      $newModule = $this->getModule($moduleKey);
      if ($newModule !== null) {
         // FASE 1 (ver $staleClassModules): a classe em memória continua a ANTIGA -- os
         // arquivos foram trocados nesta mesma requisição. Não migramos e não bumpamos
         // version aqui; isso trava o estado (issue #158). A migração fica para a fase 2
         // (finalizeModuleUpgrade), disparada pela UI, com o sync do boot como retry.
         //
         // onEnable() ainda roda com a definição antiga: é reativação de hooks/cron do
         // que já estava ligado, não migração de schema -- e a fase 2 recarrega o módulo
         // logo em seguida.
         if ($wasEnabled) {
            $newModule->onEnable();
         }
      }

      $this->clearCache();

      // Módulo NÃO instalado (o caso do "Re-baixar" do card): não há schema para migrar, então não há fase 2. Pedir
      // pending_upgrade aqui fazia a UI chamar o finalize_update, que exige módulo instalado, e a tela mostrava
      // "Módulo precisa estar instalado para atualizar." depois de um re-download bem-sucedido.
      if (!(bool) ($row['is_installed'] ?? 0)) {
         return $this->buildModuleActionResult($moduleKey, $action, true,
            __('Arquivos do módulo baixados novamente. Instale o módulo para usá-lo.', 'nextool'),
            $baseContext);
      }

      return $this->buildModuleActionResult($moduleKey, $action, true,
         __('Arquivos do módulo substituídos. Dados do banco preservados. Concluindo a atualização...', 'nextool'),
         array_merge($baseContext, ['pending_upgrade' => true]),
         ['pending_upgrade' => true]);
   }

   public function updateModule($moduleKey) {
      global $DB;

      $action = 'update';
      $baseContext = [
         'origin'            => 'module_update',
         'requested_modules' => [$moduleKey],
      ];

      $row = $this->getModuleRow($moduleKey);
      if ($row === null || !(bool)($row['is_installed'] ?? 0)) {
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Módulo precisa estar instalado para atualizar.', 'nextool'), $baseContext);
      }

      $module = $this->getModule($moduleKey);
      if ($module === null) {
         // Modulo bloqueado por manifesto: permitir download para corrigir compatibilidade
         if (isset($this->blockedModules[$moduleKey])) {
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[ModuleManifest] Tentando atualizar modulo bloqueado %s (%s)',
               $moduleKey,
               $this->blockedModules[$moduleKey]
            ) . "\n");
            $blocked = $this->paidPackageBlockReason((string) $moduleKey, 'update');
            if ($blocked !== null) {
               return $this->buildModuleActionResult($moduleKey, $action, false, $blocked, $baseContext);
            }
            $download = $this->downloadModuleFromDistribution($moduleKey);
            if (!$download['success']) {
               return $this->buildModuleActionResult($moduleKey, $action, false, $download['message'], $baseContext);
            }
            // Redescobrir modulos para reavaliar manifesto
            $this->blockedModules = [];
            $this->legacyModules = [];
            $this->discoverModules(true);
            $module = $this->getModule($moduleKey);
            if ($module === null) {
               return $this->buildModuleActionResult($moduleKey, $action, false,
                  __('Módulo continua incompatível após download. Verifique a versão disponível.', 'nextool'),
                  $baseContext
               );
            }
            // FASE 1 (ver $staleClassModules): os arquivos acabaram de ser trocados, a
            // classe em memória ainda é a antiga. Não migramos nem bumpamos aqui --
            // só registramos a versão DISPONÍVEL. A migração vai na fase 2.
            $unblockedVersion = $module->getVersion();
            $DB->update(
               'glpi_plugin_nextool_main_modules',
               [
                  'available_version' => $download['version'] ?? $unblockedVersion,
                  'date_mod'          => date('Y-m-d H:i:s'),
               ],
               ['module_key' => $moduleKey]
            );
            $this->clearCache();
            return $this->buildModuleActionResult($moduleKey, $action, true,
               __('Arquivos do módulo baixados (compatibilidade restaurada). Concluindo a atualização...', 'nextool'),
               array_merge($baseContext, [
                  'from_version'    => $row['version'] ?? 'unknown',
                  'to_version'      => $unblockedVersion,
                  'pending_upgrade' => true,
               ]),
               ['pending_upgrade' => true]
            );
         }
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Módulo não encontrado no diretório local.', 'nextool'), $baseContext);
      }

      // Em modo FREE ou SUSPENDED, não permitir atualização de módulos pagos.
      $blocked = $this->paidPackageBlockReason((string) $moduleKey, 'update');
      if ($blocked !== null) {
         return $this->buildModuleActionResult($moduleKey, $action, false, $blocked, $baseContext);
      }

      // Para atualizar (baixar + aplicar upgrade), sempre validar com force_refresh.
      // Isso garante que um módulo não seja atualizado quando o contrato/status
      // mudou recentemente no ContainerAPI.
      $licenseCheck = $this->validateLicenseForModule($moduleKey, [
         'force_refresh' => true,
         'origin'        => 'module_update',
      ]);
      if (!$licenseCheck['success']) {
         $this->logModuleAction($moduleKey, $action, array_merge(
            $baseContext,
            $this->extractLicenseAuditFields($licenseCheck['validation'] ?? null),
            [
               'result'  => 0,
               'message' => $licenseCheck['message'] ?? __('Falha de licença', 'nextool'),
            ]
         ));
         return $licenseCheck;
      }

      $currentVersion = $row['version'] ?? null;
      $availableVersion = $row['available_version'] ?? null;
      $localVersion = $module->getVersion();
      if ($localVersion !== null && $availableVersion !== null && version_compare($localVersion, $availableVersion, '>=')) {
         // Bump "sincroniza pro disco" sem download. Se o banco estava ATRÁS do
         // disco, precisamos migrar ANTES de registrar a versão local -- senão
         // repetimos a brecha do drift silencioso. upgrade() é idempotente.
         if (
            $currentVersion !== null && $currentVersion !== ''
            && version_compare($localVersion, $currentVersion, '>')
            && !$this->runModuleUpgradeSafely($module, $currentVersion, $localVersion, $moduleKey)
         ) {
            return $this->buildModuleActionResult($moduleKey, $action, false, __('Falha ao aplicar rotinas de upgrade do módulo.', 'nextool'), $baseContext);
         }
         $DB->update(
            'glpi_plugin_nextool_main_modules',
            [
               'version'           => $localVersion,
               'available_version' => $localVersion,
               'date_mod'          => date('Y-m-d H:i:s'),
            ],
            ['module_key' => $moduleKey]
         );
         $this->writeSchemaMarker($moduleKey, $localVersion);
         $this->clearCache();
         $this->refreshModules();
         return $this->buildModuleActionResult($moduleKey, $action, true, __('Versão local já é a mais recente. Sincronização concluída.', 'nextool'), $baseContext);
      }

      $download = $this->downloadModuleFromDistribution($moduleKey);
      if (!$download['success']) {
         return $this->buildModuleActionResult($moduleKey, $action, false, $download['message'], $baseContext);
      }

      $this->discoverModules(true);
      $module = $this->getModule($moduleKey);
      if ($module === null) {
         return $this->buildModuleActionResult($moduleKey, $action, false, __('Não foi possível carregar o módulo após o download.', 'nextool'), $baseContext);
      }

      $downloadedVersion = $download['version'] ?? null;
      $targetVersion = $module->getVersion();
      if (
         $downloadedVersion !== null
         && $downloadedVersion !== ''
         && ($targetVersion === null || $targetVersion === '' || version_compare($downloadedVersion, $targetVersion, '>'))
      ) {
         $targetVersion = $downloadedVersion;
      }
      if ($targetVersion !== null && $currentVersion !== null && version_compare($targetVersion, $currentVersion, '<=')) {
         $DB->update(
            'glpi_plugin_nextool_main_modules',
            [
               'version'           => $currentVersion,
               'available_version' => $currentVersion,
               'date_mod'          => date('Y-m-d H:i:s'),
            ],
            ['module_key' => $moduleKey]
         );
         $this->clearCache();
         $this->refreshModules();
         return $this->buildModuleActionResult($moduleKey, $action, true, __('Módulo já está na versão mais recente. Versão sincronizada.', 'nextool'), $baseContext);
      }

      // ------------------------------------------------------------------
      // FASE 1 -- só troca de arquivos. NÃO roda upgrade() e NÃO grava version.
      //
      // A classe do módulo carregada nesta requisição é a ANTIGA (o PHP não redefine
      // classe já carregada; invalidar o OPcache só afeta os próximos requests). Rodar
      // upgrade() aqui executa a migração da versão VELHA e, pior, gravar version+marker
      // logo em seguida TRAVA o estado: some a divergência que faria o sync reexecutar e
      // o marker desliga o guard de schema-drift. Era o bug da issue #158 -- as tabelas
      // ficavam sem as linhas/colunas que a versão nova semeia e nem limpar cache curava.
      //
      // Só registramos a versão DISPONÍVEL. A migração real é a FASE 2:
      // finalizeModuleUpgrade(), que a UI dispara logo em seguida (já com o bytecode novo)
      // e que o CAMINHO B do syncInstalledVersionsFromDisk() refaz sozinho, com retry, se
      // a UI não chegar a disparar.
      // ------------------------------------------------------------------
      $DB->update(
         'glpi_plugin_nextool_main_modules',
         [
            'available_version'  => $downloadedVersion ?: $targetVersion,
            'date_mod'           => date('Y-m-d H:i:s'),
         ],
         ['module_key' => $moduleKey]
      );

      $this->clearCache();

      return $this->buildModuleActionResult($moduleKey, $action, true,
         __('Arquivos do módulo baixados. Concluindo a atualização...', 'nextool'),
         array_merge($baseContext, [
            'from_version'    => $currentVersion,
            'to_version'      => $targetVersion,
            'pending_upgrade' => true,
         ]),
         ['pending_upgrade' => true]
      );
   }

   /**
    * FASE 2 do update: aplica a migração do módulo com o código NOVO já carregado.
    *
    * Precisa rodar numa requisição DIFERENTE da que baixou os arquivos -- é justamente
    * isso que garante que $module->upgrade() executa a definição nova (ver
    * $staleClassModules e issue #158). Chamada pela UI logo após a fase 1.
    *
    * Idempotente e seguro fora de ordem:
    *  - banco já na versão do disco  -> nada a fazer (o sync do boot pode ter convergido antes);
    *  - upgrade falha                -> version NÃO é bumpada, a divergência permanece e o
    *                                    CAMINHO B do sync tenta de novo no próximo request.
    *
    * @return array{success: bool, message: string}
    */
   public function finalizeModuleUpgrade(string $moduleKey): array {
      global $DB;

      $action = 'finalize_update';
      $baseContext = [
         'origin'            => 'module_finalize_update',
         'requested_modules' => [$moduleKey],
      ];

      // Guard de contrato: se os arquivos foram trocados NESTA requisição, a classe em
      // memória é a antiga e finalizar aqui reintroduziria exatamente o bug.
      if (isset($this->staleClassModules[$moduleKey])) {
         return $this->buildModuleActionResult($moduleKey, $action, false,
            __('A atualização precisa ser concluída em uma nova requisição. Recarregue a página.', 'nextool'),
            $baseContext);
      }

      $row = $this->getModuleRow($moduleKey);
      if ($row === null || !(bool) ($row['is_installed'] ?? 0)) {
         return $this->buildModuleActionResult($moduleKey, $action, false,
            __('Módulo precisa estar instalado para atualizar.', 'nextool'), $baseContext);
      }

      $module = $this->getModule($moduleKey);
      if ($module === null) {
         return $this->buildModuleActionResult($moduleKey, $action, false,
            __('Módulo não encontrado no diretório local.', 'nextool'), $baseContext);
      }

      $dbVersion   = $row['version'] ?? null;
      $diskVersion = $module->getVersion();
      if ($diskVersion === null || $diskVersion === '') {
         return $this->buildModuleActionResult($moduleKey, $action, false,
            __('Não foi possível ler a versão do módulo em disco.', 'nextool'), $baseContext);
      }

      if ($dbVersion === $diskVersion) {
         // Já convergiu (a fase 2 é idempotente: o sync do boot pode ter chegado antes).
         return $this->buildModuleActionResult($moduleKey, $action, true,
            sprintf(__('Módulo atualizado com sucesso para a versão %s.', 'nextool'), $diskVersion),
            array_merge($baseContext, ['to_version' => $diskVersion]));
      }

      if (!$this->runModuleUpgradeSafely($module, $dbVersion, $diskVersion, $moduleKey)) {
         // version NÃO é bumpada: a divergência fica de pé e o CAMINHO B do sync
         // retenta a cada request até convergir.
         return $this->buildModuleActionResult($moduleKey, $action, false,
            __('Os arquivos foram atualizados, mas as rotinas de migração do módulo falharam. O sistema tentará novamente automaticamente; consulte os logs do NexTool.', 'nextool'),
            array_merge($baseContext, ['from_version' => $dbVersion, 'to_version' => $diskVersion]));
      }

      // Guard de drift (#159): a migração acabou de rodar com o CÓDIGO NOVO; este é o
      // momento certo de conferir se o schema real bate com o declarado no install.sql.
      // Pega o caso clássico -- coluna acrescentada no CREATE TABLE sem o ALTER
      // correspondente no upgrade.sql, que nunca chega a quem já tinha a tabela.
      // Só ADICIONA o que falta; nunca dropa nem altera tipo. Não-fatal: um problema
      // aqui não pode reverter um upgrade que deu certo.
      $this->runSchemaGuard($moduleKey);

      $DB->update(
         'glpi_plugin_nextool_main_modules',
         [
            'version'  => $diskVersion,
            'date_mod' => date('Y-m-d H:i:s'),
         ],
         ['module_key' => $moduleKey]
      );
      $this->writeSchemaMarker($moduleKey, (string) $diskVersion);

      $this->clearCache();
      $this->refreshModules();

      return $this->buildModuleActionResult($moduleKey, $action, true,
         sprintf(__('Módulo atualizado com sucesso para a versão %s.', 'nextool'), $diskVersion),
         array_merge($baseContext, [
            'from_version' => $dbVersion,
            'to_version'   => $diskVersion,
         ]));
   }

   private function getModuleRow(string $moduleKey): ?array {
      global $DB;

      if (array_key_exists($moduleKey, $this->moduleRowCache)) {
         return $this->moduleRowCache[$moduleKey];
      }

      // Fast-path: se o map foi pré-carregado em bulk e a key não está cacheada,
      // significa que o módulo não existe no banco -- responde sem nova query.
      if ($this->rowMapPreloaded) {
         return null;
      }

      if (!$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         return null;
      }

      $iterator = $DB->request([
         'FROM'  => 'glpi_plugin_nextool_main_modules',
         'WHERE' => ['module_key' => $moduleKey],
         'LIMIT' => 1,
      ]);

      $row = count($iterator) ? $iterator->current() : null;
      $this->moduleRowCache[$moduleKey] = $row;
      return $row;
   }

   /**
    * Invalida o cache de linhas de módulo.
    *
    * moduleRowCache e rowMapPreloaded são UM par indivisível: o fast-path de
    * getModuleRow() lê "preloaded=true + chave ausente" como "o módulo não
    * existe no banco". Zerar o cache sem baixar a flag faz getModuleRow()
    * responder null para TUDO, e isEnabled/isInstalled/getBillingTier passam a
    * mentir pelo resto do request.
    *
    * Era exatamente o que acontecia em setEnabledState(): ele limpava só o array.
    * O sintoma era brutal e silencioso -- depois de DESATIVAR um módulo, tentar
    * REATIVAR na mesma requisição falhava com "Módulo precisa ser instalado
    * primeiro", porque isInstalled() já respondia false para um módulo instalado
    * (reproduzido em 2026-08-22).
    *
    * Este método existe para que não haja um segundo lugar onde alguém possa
    * esquecer metade do par.
    */
   private function resetRowCache(): void {
      $this->moduleRowCache  = [];
      $this->rowMapPreloaded = false;
      // O memo de getConfig() no BaseModule guarda a MESMA coluna `config`
      // destas linhas - deixá-lo para trás devolveria config obsoleta.
      if (class_exists('PluginNextoolBaseModule')) {
         PluginNextoolBaseModule::invalidateConfigCache();
      }
   }

   /**
    * Devolve a coluna `config` já decodificada da linha PRÉ-CARREGADA, sem query.
    *
    * Existe para BaseModule::getConfig() evitar um SELECT que o
    * preloadModuleRowCache() já resolveu: loadActiveModules() pré-carrega TODAS
    * as linhas (SELECT *) na L253 e só então entra no loop de onInit() na L255 -
    * logo, todo getConfig() chamado de um onInit() estava repetindo em unitário
    * uma leitura já feita em bulk.
    *
    * Semântica de TRÊS estados, deliberada:
    *   null  => cache NÃO pré-carregado -> o caller DEVE ir ao banco (fallback)
    *   false => pré-carregado e o módulo não existe na tabela -> usar defaults
    *   array => config decodificado da linha em memória
    *
    * Não expandir getModulesStateMap() para isso: aquele método é consumido em
    * loops de menu/perfil e carregar o JSON de ~40 módulos ali seria regressão de
    * memória para nada.
    *
    * @return array|false|null
    */
   public function getPreloadedRawConfig(string $moduleKey) {
      if (!$this->rowMapPreloaded) {
         return null;
      }
      if (!array_key_exists($moduleKey, $this->moduleRowCache)) {
         return false;
      }
      $row = $this->moduleRowCache[$moduleKey];
      if ($row === null) {
         return false;
      }
      $decoded = json_decode($row['config'] ?? '{}', true);
      return is_array($decoded) ? $decoded : [];
   }

   /**
    * Invalida a linha cacheada de UM módulo (e o memo de config correspondente).
    *
    * Chamado por BaseModule::saveConfig() para que a próxima leitura no mesmo
    * request enxergue o que acabou de ser gravado.
    *
    * Baixa rowMapPreloaded de propósito: o fast-path de getModuleRow() responde
    * "não existe" para chave ausente com preload ligado, então remover uma chave
    * sem baixar a flag transformaria o módulo em inexistente. O custo é no
    * máximo uma query extra por save - operação rara, sempre num POST de config.
    *
    * @param string|null $moduleKey null limpa tudo.
    */
   public function invalidateModuleRow(?string $moduleKey = null): void {
      if ($moduleKey === null) {
         $this->resetRowCache();
         return;
      }
      unset($this->moduleRowCache[$moduleKey]);
      $this->rowMapPreloaded = false;
      if (class_exists('PluginNextoolBaseModule')) {
         PluginNextoolBaseModule::invalidateConfigCache($moduleKey);
      }
   }

   /**
    * Pré-carrega TODAS as linhas de glpi_plugin_nextool_main_modules em uma única query.
    * Após esta chamada, getModuleRow() responde inteiramente da memória --
    * útil em hot-paths que vão consultar muitos módulos (redefine_menus, profile).
    */
   private function preloadModuleRowCache(): void {
      global $DB;

      if ($this->rowMapPreloaded) {
         return;
      }

      if (!$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         $this->rowMapPreloaded = true;
         return;
      }

      // Só as colunas que o boot e os gates leem. O SELECT * trazia também os textos de catálogo
      // (descrição, destaques e as traduções deles) de TODOS os módulos, inclusive os não instalados:
      // cerca de 185 KB por requisição contra 41 KB (medido em 2026-11-11: 3,5 ms -> 1,2 ms).
      $rows = null;
      $columns = $this->moduleRowCacheColumns();
      if ($columns !== null) {
         try {
            $rows = [];
            foreach ($DB->request(['SELECT' => $columns, 'FROM' => 'glpi_plugin_nextool_main_modules']) as $row) {
               $rows[] = $row;
            }
         } catch (\Throwable $e) {
            $rows = null;
         }
         // Vazio pode ser tabela vazia OU consulta que falhou em silêncio (GLPI 10 não lança):
         // nos dois casos a leitura completa abaixo decide.
         if ($rows === []) {
            $rows = null;
         }
      }
      if ($rows === null) {
         $rows = $DB->request(['FROM' => 'glpi_plugin_nextool_main_modules']);
      }

      foreach ($rows as $row) {
         $key = $row['module_key'] ?? '';
         if ($key !== '') {
            $this->moduleRowCache[$key] = $row;
         }
      }

      $this->rowMapPreloaded = true;
   }

   /**
    * Colunas do pré-carregamento do cache de linhas, ou null para ler todas.
    *
    * A lista enxuta só vale com o esquema da base CONFERIDO para esta versão (flag
    * `nextool_schema_ok_<versão>` gravada pela rede de schema do boot): durante uma atualização, antes
    * de a migração rodar, uma coluna da lista pode ainda não existir. Todas as colunas da lista são
    * criadas pelo install da base. Quem precisa dos textos de catálogo lê pelo PluginNextoolModuleCatalog.
    *
    * @return string[]|null
    */
   private function moduleRowCacheColumns(): ?array {
      static $columns = false;
      if ($columns === false) {
         $schemaOk = defined('GLPI_CACHE_DIR') && defined('PLUGIN_NEXTOOL_VERSION')
            && is_file(GLPI_CACHE_DIR . '/nextool_schema_ok_' . PLUGIN_NEXTOOL_VERSION);
         $columns = $schemaOk ? self::ROW_CACHE_COLUMNS : null;
      }
      return $columns;
   }

   /**
    * Retorna o estado (installed/enabled) de TODOS os módulos em uma única consulta.
    * Os callers que iteram sobre muitos módulos (menu, profile, hook redefine_menus)
    * devem usar este map em vez de chamar isInstalled()/isEnabled() em loop.
    *
    * @return array<string, array{installed: bool, enabled: bool}>
    */
   /**
    * Nome do módulo para exibição: o do catálogo no idioma da sessão (name_i18n, mesma regra
    * de PluginNextoolModuleCatalog::localized). Módulo fora do catálogo = $fallback (o
    * getName() do código). Lê do cache de linhas: sem query extra por item de menu.
    */
   public function getDisplayName(string $moduleKey, string $fallback): string {
      $this->preloadModuleRowCache();
      $row = $this->getModuleRow($moduleKey);
      $name = trim((string) ($row['name'] ?? ''));
      if ($row === null || $name === '') {
         return $fallback;
      }
      return PluginNextoolModuleCatalog::localized($row['name_i18n'] ?? null, $name);
   }

   public function getModulesStateMap(): array {
      $this->preloadModuleRowCache();

      $map = [];
      foreach ($this->moduleRowCache as $key => $row) {
         if ($row === null) {
            continue;
         }
         $map[$key] = [
            'installed' => ((int)($row['is_installed'] ?? 0)) === 1,
            'enabled'   => ((int)($row['is_enabled'] ?? 0)) === 1,
         ];
      }
      return $map;
   }

   public function getBillingTier(string $moduleKey): string {
      // Prioridade 1: banco (sincronizado do ContainerAPI) - fonte de verdade
      $row = $this->getModuleRow($moduleKey);
      if ($row !== null && isset($row['billing_tier']) && $row['billing_tier'] !== '') {
         return strtoupper(trim((string)$row['billing_tier']));
      }

      // Prioridade 2: instancia (sob demanda) -- fallback de bootstrap para modulos nao sincronizados
      $instance = $this->getModule($moduleKey);
      if ($instance instanceof PluginNextoolBaseModule) {
         return strtoupper(trim((string) $instance->getBillingTier()));
      }

      return 'FREE';
   }

   public function getModulePath(string $moduleKey): ?string {
      $moduleKey = plugin_nextool_module_key($moduleKey);
      if ($moduleKey === '') {
         return null;
      }
      $path = $this->modulesPath . '/' . $moduleKey;
      return is_dir($path) ? $path : null;
   }

   public function isEnabled(string $moduleKey): bool {
      $row = $this->getModuleRow($moduleKey);
      return $row !== null && ((int)($row['is_enabled'] ?? 0) === 1);
   }

   /** Emite o alerta "atualize o NexTool" via PrereqCheck (fail-silent). */
   private static function notifyBaseOutdated(?string $minVersion, string $origin): void {
      try {
         $f = NEXTOOL_PHP_DIR . '/inc/prereqcheck.class.php';
         if (is_file($f)) {
            require_once $f;
         }
         if (class_exists('PluginNextoolPrereqCheck')) {
            PluginNextoolPrereqCheck::raiseBaseOutdated($minVersion, $origin);
         }
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'PrereqCheck: falha ao emitir alerta de base desatualizada - ' . $e->getMessage() . "\n");
      }
   }

   /**
    * Gate dos endpoints STATELESS de modulo (webhooks): responde e encerra se o
    * modulo nao esta habilitado.
    *
    * O mapa stateless (`refreshStatelessCache`) roteia TODO modulo descoberto,
    * habilitado ou nao -- o roteador `module_ajax.php` roda ANTES do boot do
    * GLPI e nao tem banco para decidir. Ate a 6.15.0 cada webhook tinha de
    * lembrar de checar `isEnabled()` sozinho, e o do digitalsignature nao
    * checava: modulo "desligado" seguia gravando documento, chamando o provedor
    * e injetando followup no chamado (audit-deep 2026-09-06, nextool-dev#253).
    *
    * Chamar DEPOIS de validar o segredo do webhook (antes, viraria um oraculo de
    * "o modulo existe?") e ANTES de qualquer efeito. Responde 200 de proposito:
    * 4xx/5xx faz o provedor reentregar o evento para sempre.
    */
   public static function statelessModuleGate(string $moduleKey): void {
      $module = self::getInstance()->getModule($moduleKey);
      if ($module && $module->isEnabled()) {
         return;
      }
      Toolbox::logInFile('plugin_nextool', sprintf(
         "[stateless] evento ignorado: modulo %s desabilitado ou ausente\n",
         $moduleKey
      ));
      if (!headers_sent()) {
         http_response_code(200);
         header('Content-Type: application/json; charset=UTF-8');
      }
      echo json_encode(['status' => 'module_disabled', 'module' => $moduleKey]);
      exit;
   }

   /**
    * Gate dos roteadores COM SESSAO (`front/modules.php` e o ramo autenticado de
    * `ajax/module_ajax.php`): encerra a requisicao se o modulo nao esta habilitado.
    *
    * Ate a 6.17.0 os roteadores validavam parametros, arquivo e login, mas nunca
    * `is_enabled` -- e o proprio front so chama `assertCanUse()` (bit de perfil).
    * Modulo "desligado" seguia servindo listagem, formulario e acoes a quem tinha
    * o bit (reproduzido com o autentique em 2026-09-07).
    *
    * Excecao deliberada: a pagina declarada em `getConfigPage()` continua acessivel
    * -- o card do catalogo linka "Configuracoes" com o modulo desligado por design
    * (e a aba tem o toggle de reativar); ela ja exige o bit de admin do modulo.
    * Assets `*.css.php`/`*.js.php` nem chegam aqui (ramo proprio do roteador).
    *
    * @param string $mode 'html' (redirect ao central com flash) | 'json' (403)
    */
   public static function sessionModuleGate(string $moduleKey, string $filename, string $mode = 'html'): void {
      global $CFG_GLPI;

      $manager = self::getInstance();
      if ($manager->isEnabled($moduleKey)) {
         return;
      }

      $module = $manager->getModule($moduleKey);
      if ($module !== null && self::configPageBasename($module) === $filename) {
         return;
      }

      Toolbox::logInFile('plugin_nextool', sprintf(
         "[session-gate] acesso recusado: modulo %s desabilitado ou ausente (%s)\n",
         $moduleKey,
         $filename
      ));

      $message = __('Este módulo está desativado.', 'nextool');
      if ($mode === 'json') {
         if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=UTF-8');
         }
         echo json_encode([
            'error'   => true,
            'title'   => __('Módulo desativado', 'nextool'),
            'message' => $message,
         ]);
         exit;
      }

      // Nunca Html::back(): o referer e a propria URL do modulo -> loop de redirect.
      Session::addMessageAfterRedirect($message, false, ERROR);
      Html::redirect(($CFG_GLPI['root_doc'] ?? '') . '/front/central.php');
      exit;
   }

   /**
    * Interface simplificada (helpdesk) nunca alcanca a administracao de um modulo
    * (PERMISSIONS.md § 8), mesmo com URL direta: pagina de configuracao declarada em
    * getConfigPage(), abas do console (*.tab.inc.php, *.about.inc.php) e handlers de
    * gravacao/teste (*.save.php, *.test.php, *.config.php). Defesa em profundidade:
    * varias telas de config usam canView() = canUse(), e o bit de uso (ACCESS) e
    * legitimo no portal (ex.: "Ver Ordem de Servico").
    */
   public static function helpdeskAdminSurfaceGate(string $moduleKey, string $filename): void {
      global $CFG_GLPI;

      if (!PluginNextoolPermissionManager::isHelpdeskInterface()) {
         return;
      }
      $isAdminSurface = (bool) preg_match('/(\.tab\.inc\.php|\.about\.inc\.php|\.save\.php|\.test\.php|\.config\.php)$/', $filename);
      if (!$isAdminSurface) {
         $module = self::getInstance()->getModule($moduleKey);
         $isAdminSurface = $module !== null && self::configPageBasename($module) === $filename;
      }
      if (!$isAdminSurface) {
         return;
      }

      Toolbox::logInFile('plugin_nextool', sprintf(
         "[session-gate] acesso recusado: interface simplificada em tela administrativa (%s/%s)\n",
         $moduleKey,
         $filename
      ));
      Session::addMessageAfterRedirect(__('Você não tem permissão para acessar esta página.', 'nextool'), false, ERROR);
      Html::redirect(($CFG_GLPI['root_doc'] ?? '') . '/front/helpdesk.public.php');
      exit;
   }

   /**
    * Basename do `file=` da URL declarada em `getConfigPage()` (mesma extracao da
    * aba de config, `PluginNextoolMainConfig::displayTabContentForItem`).
    */
   private static function configPageBasename(PluginNextoolBaseModule $module): ?string {
      $configUrl = (string)($module->getConfigPage() ?? '');
      if ($configUrl === '') {
         return null;
      }
      $query = parse_url($configUrl, PHP_URL_QUERY);
      if (!is_string($query) || $query === '') {
         return null;
      }
      $params = [];
      parse_str($query, $params);
      $file = $params['file'] ?? null;
      return is_string($file) && $file !== '' ? basename($file) : null;
   }

   /**
    * O core cacheia o menu em `$_SESSION['glpimenu']` e so o regenera em sessao
    * nova; ele proprio faz este unset ao ativar/desativar PLUGIN (src/Plugin.php),
    * mas nao sabe de modulo. Sem isto, o item do modulo desligado ficava no menu
    * ate o usuario deslogar. Chamar em todo ponto que muda `is_enabled`.
    */
   public static function invalidateSessionMenu(): void {
      if (isset($_SESSION['glpimenu'])) {
         unset($_SESSION['glpimenu']);
      }
   }

   public function isInstalled(string $moduleKey): bool {
      $row = $this->getModuleRow($moduleKey);
      return $row !== null && ((int)($row['is_installed'] ?? 0) === 1);
   }

   private function isFreePlan(string $plan): bool {
      $upper = strtoupper(trim($plan));
      return $upper === 'FREE';
   }

   private function syncAvailableVersion(string $moduleKey, ?string $version): void {
      global $DB;

      if ($version === null || !$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         return;
      }

      $DB->update(
         'glpi_plugin_nextool_main_modules',
         [
            'available_version' => $version,
            'date_mod'          => date('Y-m-d H:i:s'),
         ],
         ['module_key' => $moduleKey]
      );
   }

   /**
    * Caminho do marker de "schema aplicado" de um módulo numa versão.
    *
    * A PRESENÇA do marker significa que as migrações idempotentes do módulo
    * (upgrade()/runMigrations) já foram confirmadas com sucesso para AQUELA
    * versão de disco. Fica FORA do manifesto de boot (nextool_boot_manifest.cache): o clearCache() só
    * apaga o cache de módulos, então toggles (install/enable/update) NÃO forçam
    * re-migração desnecessária. Um purge manual do diretório de cache apenas
    * dispara uma reverificação idempotente no próximo boot (feature, não bug).
    */
   private function schemaMarkerPath(string $moduleKey, string $version): string {
      $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $moduleKey . '_' . $version . '_' . $this->schemaFingerprint($moduleKey));
      return $this->cachePath . '/nextool_modschema_' . $safe;
   }

   /**
    * Impressão digital dos arquivos que carregam migração do módulo (#328): classe principal,
    * module.json, install.sql e upgrade.sql (data de modificação + tamanho, sem ler conteúdo:
    * 4 stat por módulo). Entra no nome do marker, então arquivos trocados SEM mudar a versão
    * (FTP, restore de pasta, deploy manual, runtime-first no DEV) invalidam o marker e o
    * caminho A reconcilia uma vez. Migração em outro arquivo do módulo não entra na conta: o
    * padrão é a DDL ficar na classe principal ou nos .sql.
    */
   private function schemaFingerprint(string $moduleKey): string {
      if (isset($this->schemaFingerprints[$moduleKey])) {
         return $this->schemaFingerprints[$moduleKey];
      }
      $dir   = rtrim((string) $this->modulesPath, '/') . '/' . $moduleKey;
      $parts = [];
      foreach (['inc/' . $moduleKey . '.class.php', 'module.json', 'sql/install.sql', 'sql/upgrade.sql'] as $rel) {
         $st      = @stat($dir . '/' . $rel);
         $parts[] = $st ? ($st['mtime'] . ':' . $st['size']) : '-';
      }
      return $this->schemaFingerprints[$moduleKey] = substr(md5(implode('|', $parts)), 0, 12);
   }

   private function hasSchemaMarker(string $moduleKey, string $version): bool {
      return is_file($this->schemaMarkerPath($moduleKey, $version));
   }

   private function writeSchemaMarker(string $moduleKey, string $version): void {
      $path = $this->schemaMarkerPath($moduleKey, $version);
      // Higiene: markers de outra versão ou de outra impressão digital do MESMO módulo não
      // valem mais (chaves de módulo não têm "_", então o prefixo não pega outro módulo).
      $safeKey = preg_replace('/[^A-Za-z0-9_.-]/', '_', $moduleKey);
      foreach ((array) glob($this->cachePath . '/nextool_modschema_' . $safeKey . '_*') as $old) {
         if ($old !== $path) {
            @unlink($old);
         }
      }
      @file_put_contents($path, date('c'), LOCK_EX);
   }

   /**
    * Roda o upgrade() idempotente do módulo capturando exceções.
    *
    * Contrato: retorna true SÓ se a migração convergiu. Quem chama NUNCA deve
    * bumpar version se este método retornar false -- é a regra "nunca bumpar sem
    * upgrade bem-sucedido" que fecha a classe do drift silencioso.
    *
    * @return bool true se upgrade() convergiu (não lançou e não retornou false)
    */
   private function runModuleUpgradeSafely(
      PluginNextoolBaseModule $module,
      ?string $from,
      ?string $to,
      string $moduleKey
   ): bool {
      global $DB;

      // Serializa upgrades do MESMO módulo entre processos (advisory lock MySQL).
      // Sem isto, dois workers rodando o upgrade simultaneamente quebravam: um DROP
      // do vencedor caía no meio do upgrade.sql do outro => erro 1146 + abort do
      // restante do arquivo (Portfolio 2026-07-28, contracthours 3.8.0->4.0.0).
      // Timeout 10s: upgrades são rápidos -- o perdedor espera e re-executa o
      // upgrade idempotente em seguida (inócuo), em vez de rodar em paralelo.
      // Falha ao obter o lock => retorna false: o caller mantém a divergência e o
      // próximo request converge (mesma semântica de upgrade que falhou).
      $lockName = 'nextool_module_upgrade_' . preg_replace('/[^a-z0-9_]/i', '', $moduleKey);
      $locked   = false;
      try {
         $res = $DB->doQuery("SELECT GET_LOCK('{$lockName}', 10) AS l");
         $row = $res ? $DB->fetchAssoc($res) : null;
         $locked = ((int)($row['l'] ?? 0) === 1);
      } catch (\Throwable $e) {
         // Backend sem suporte/erro no lock: seguir sem serialização (comportamento
         // antigo) é preferível a nunca migrar.
         $locked = true;
      }
      if (!$locked) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[ModuleManager] upgrade de %s (%s -> %s) PULADO: outro processo detém o lock '%s' há >10s\n",
            $moduleKey, $from ?? 'null', $to ?? 'null', $lockName
         ));
         return false;
      }

      // Reconciliação de schema em BACKGROUND (carregamento, não ação do usuário): a
      // Migration do GLPI ecoa a tela de progresso direto no HTML. Capturamos e
      // descartamos esse output para não vazar mensagem fixa na UI (mesmo motivo do
      // schema-drift guard). As queries de schema rodam normalmente.
      $obLevel = ob_get_level();
      ob_start(static function () { return ''; }); // handler descarta (imune ao ob_flush da Migration)
      try {
         $this->disableSchemaCache();
         $ok = $module->upgrade($from, $to) !== false;
         self::closeOutputBufferTo($obLevel);
         if ($ok) {
            $this->clearUpgradeFailure($moduleKey);
         } else {
            $this->registerUpgradeFailure($moduleKey, $from, $to,
               $module->getLastSqlError() ?? 'upgrade() retornou false');
         }
         return $ok;
      } catch (\Throwable $e) {
         // idempotente: se a exceção veio DEPOIS do fechamento acima, não fecha um buffer de fora
         self::closeOutputBufferTo($obLevel);
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[ModuleManager] upgrade idempotente de %s (%s -> %s) FALHOU: %s\n",
            $moduleKey, $from ?? 'null', $to ?? 'null', $e->getMessage()
         ));
         $this->registerUpgradeFailure($moduleKey, $from, $to, $e->getMessage());
         return false;
      } finally {
         try {
            $DB->doQuery("SELECT RELEASE_LOCK('{$lockName}')");
         } catch (\Throwable $e) {
            // lock expira sozinho com a conexão; nada a fazer
         }
      }
   }

   // ------------------------------------------------------------------
   // (#248) Backoff de upgrade com falha determinística
   // ------------------------------------------------------------------

   /** Estado do backoff de um módulo (chaves sem o prefixo "<módulo>."). */
   private function readUpgradeState(string $moduleKey): array {
      if ($this->upgradeStateCache === null) {
         try {
            $all = Config::getConfigurationValues(self::UPGRADE_STATE_CONTEXT);
            $this->upgradeStateCache = is_array($all) ? $all : [];
         } catch (\Throwable $e) {
            $this->upgradeStateCache = [];
         }
      }
      $prefix = $moduleKey . '.';
      $out = [];
      foreach ($this->upgradeStateCache as $name => $value) {
         if (strpos((string) $name, $prefix) === 0) {
            $out[substr((string) $name, strlen($prefix))] = $value;
         }
      }
      return $out;
   }

   /**
    * Janela de backoff aberta para o módulo? O sync do boot (CAMINHO B) respeita; ação do
    * usuário (Atualizar/finalizar pela UI) não consulta e fura a janela.
    */
   public function isUpgradeBackoffActive(string $moduleKey): bool {
      $state = $this->readUpgradeState($moduleKey);
      return (int) ($state['next'] ?? 0) > time();
   }

   /**
    * Registra a falha: mesma assinatura (from|to|erro) => conta como repetição e sobe a
    * escada; erro diferente => recomeça. A partir de UPGRADE_ALERT_THRESHOLD repetições,
    * avisa o admin na aba Novidades (dedup por módulo+versão-alvo). Nunca desiste.
    */
   private function registerUpgradeFailure(string $moduleKey, ?string $from, ?string $to, string $error): void {
      $state = $this->readUpgradeState($moduleKey);
      $signature = md5(($from ?? '') . '|' . ($to ?? '') . '|' . $error);
      $count = (($state['sig'] ?? '') === $signature) ? (int) ($state['count'] ?? 0) + 1 : 1;
      $delay = self::UPGRADE_RETRY_LADDER[min($count, count(self::UPGRADE_RETRY_LADDER)) - 1];
      $next  = time() + $delay;
      $values = [
         $moduleKey . '.sig'   => $signature,
         $moduleKey . '.count' => (string) $count,
         $moduleKey . '.next'  => (string) $next,
         $moduleKey . '.to'    => (string) ($to ?? ''),
         $moduleKey . '.error' => mb_substr($error, 0, 255),
      ];
      try {
         // GLPI 10: `.error` leva a mensagem do erro de SQL (quase sempre com apóstrofo) e o Config grava sem escape.
         Config::setConfigurationValues(self::UPGRADE_STATE_CONTEXT, PluginNextoolDbCompat::row($values));
         if ($this->upgradeStateCache !== null) {
            $this->upgradeStateCache = array_merge($this->upgradeStateCache, $values);
         }
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[ModuleManager] falha ao persistir backoff de upgrade de %s: %s\n", $moduleKey, $e->getMessage()
         ));
      }
      Toolbox::logInFile('plugin_nextool', sprintf(
         "[ModuleManager] upgrade de %s (%s -> %s) falhou %dx com o mesmo erro; próxima tentativa automática em %s (%s)\n",
         $moduleKey, $from ?? 'null', $to ?? 'null', $count, date('Y-m-d H:i:s', $next), mb_substr($error, 0, 200)
      ));

      if ($count < self::UPGRADE_ALERT_THRESHOLD) {
         return;
      }
      $f = NEXTOOL_PHP_DIR . '/inc/alertmanager.class.php';
      if (is_file($f)) {
         require_once $f;
      }
      if (!class_exists('PluginNextoolAlertManager')) {
         return;
      }
      $name = $moduleKey;
      try {
         $module = $this->getModule($moduleKey);
         if ($module !== null && trim((string) $module->getName()) !== '') {
            $name = (string) $module->getName();
         }
      } catch (\Throwable $e) {
         // nome é cosmético
      }
      // Chave: módulo + versão-alvo + assinatura curta do erro. Erro novo para a mesma
      // versão = alerta novo (o AlertManager expira a família anterior); mesmo erro = dedup.
      PluginNextoolAlertManager::raiseLocal(
         'module_upgrade_failed:' . $moduleKey . ':' . (string) ($to ?? '') . ':' . substr($signature, 0, 8),
         sprintf(__('Módulo "%s": a atualização para a versão %s não está concluindo', 'nextool'), $name, (string) ($to ?? '?')),
         sprintf(
            __('As rotinas de migração do módulo falharam %d vezes seguidas com o mesmo erro. O sistema continuará tentando, em intervalos maiores, e o módulo permanece na versão anterior até convergir. Se persistir, envie este erro ao suporte NexTool: %s', 'nextool'),
            $count, mb_substr($error, 0, 255)
         ),
         'warning'
      );
   }

   /** Upgrade convergiu: apaga o estado e recolhe o aviso da aba Novidades, se houve. */
   /**
    * Desliga o cache de schema do $DB pelo resto da requisição, antes de install/upgrade de
    * módulo -- o mesmo que o core faz no install/update de plugin (Plugin.php). O DDL das
    * migrações não invalida o cache de colunas: sem isto, um módulo que checa fieldExists()
    * duas vezes na mesma requisição (upgrade() + install()) vê a coluna que já apagou e cai
    * com "Unknown column" (subtaskflow 1.6.0 no Portfolio, 2026-10-13).
    */
   private function disableSchemaCache(): void {
      global $DB;
      if (method_exists($DB, 'disableTableCaching')) {
         $DB->disableTableCaching();
      }
   }

   private function clearUpgradeFailure(string $moduleKey): void {
      $state = $this->readUpgradeState($moduleKey);
      if ($state === []) {
         return;
      }
      $names = [];
      foreach (array_keys($state) as $suffix) {
         $names[] = $moduleKey . '.' . $suffix;
      }
      try {
         Config::deleteConfigurationValues(self::UPGRADE_STATE_CONTEXT, $names);
         if ($this->upgradeStateCache !== null) {
            $this->upgradeStateCache = array_diff_key($this->upgradeStateCache, array_flip($names));
         }
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[ModuleManager] falha ao limpar backoff de upgrade de %s: %s\n", $moduleKey, $e->getMessage()
         ));
      }
      $f = NEXTOOL_PHP_DIR . '/inc/alertmanager.class.php';
      if (is_file($f)) {
         require_once $f;
      }
      if (class_exists('PluginNextoolAlertManager')) {
         PluginNextoolAlertManager::expireLocalFamily('module_upgrade_failed:' . $moduleKey . ':');
      }
   }

   /**
    * Roda o guard de drift de schema do módulo (issue #159).
    *
    * Compara o schema declarado no `sql/install.sql` com o real (via tabelas-sombra, ver
    * PluginNextoolSchemaGuard) e ADICIONA as colunas que faltarem. Não-fatal por contrato:
    * é uma rede de segurança, não pode derrubar o fluxo que a chamou.
    *
    * @return void
    */
   private function runSchemaGuard(string $moduleKey): void {
      try {
         // getModulePath() do BaseModule é protected; o manager tem o seu, público.
         $modulePath = $this->getModulePath($moduleKey);
         if (!is_string($modulePath) || $modulePath === '') {
            return;
         }
         $installSql = rtrim($modulePath, '/') . '/sql/install.sql';
         if (!is_file($installSql)) {
            return;
         }
         require_once NEXTOOL_PHP_DIR . '/inc/schemaguard.class.php';
         if (!class_exists('PluginNextoolSchemaGuard')) {
            return;
         }
         // O guard cria/dropa tabelas-sombra: silencia eco de Migration/DDL na UI.
         ob_start(static function () { return ''; });
         try {
            PluginNextoolSchemaGuard::inspectAndHeal($moduleKey, $installSql);
         } finally {
            if (ob_get_level() > 0) { @ob_end_clean(); }
         }
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[SCHEMA] guard de drift de %s não pôde rodar: %s\n", $moduleKey, $e->getMessage()
         ));
      }
   }

   /**
    * Sincroniza banco.version com $module->getVersion() (disco) para módulos instalados,
    * garantindo CONVERGÊNCIA DE SCHEMA (guard de schema-drift).
    *
    * Disco é a fonte de verdade do que está realmente carregado pelo plugin. Quando
    * o registro do banco fica defasado (redeploy, FTP, install manual fora do UI), o
    * UI mostra "Atualizar" e o backend rejeita por já estar na versão alvo. Esta
    * sincronização lazy evita essa incoerência.
    *
    * GUARD DE SCHEMA-DRIFT (2026-07): antes, quando banco.version == disco.version
    * este método dava 'continue' cego. Se algum caminho não-guardado tivesse bumpado
    * a version SEM rodar a migração (reinstall sobre schema antigo, redownload/blocked
    * update com bump direto, FTP, SQL manual, restore), o schema ficava atrás da versão
    * registrada e este guard DORMIA para sempre -- drift permanente e silencioso: a
    * version "mente" sobre o schema, a UI não salva (Unknown column) e a feature quebra.
    * Foi o incidente Angeloni (mercadoeletronico version=0.3.0, schema=0.2.0, faltando
    * client_request_prefix). Agora, mesmo com version igual, rodamos a migração
    * idempotente do módulo uma vez por versão de disco (gated por marker de arquivo):
    * custo em regime = 1 is_file por módulo/boot; a migração só executa quando o marker
    * está ausente (primeiro boot pós-deploy da versão, ou após purge de cache), e
    * AUTO-CURA ambientes já dessincronizados no próximo boot.
    */
   private function syncInstalledVersionsFromDisk(): void {
      global $DB;

      $this->schemaRetryAt = 0;

      if (!$DB->tableExists('glpi_plugin_nextool_main_modules')) {
         return;
      }

      // Evita N+1: 1 query bulk e leitura do cache, em vez de 1 SELECT por modulo.
      // Antes, este metodo (chamado em TODO boot) fazia ~1 query por modulo (~42/boot,
      // 71% das queries do request). preloadModuleRowCache() e idempotente; getModuleRow()
      // passa a responder da memoria (achado de perf 2026-06-30).
      $this->preloadModuleRowCache();

      $reconciledThisRequest = 0; // caminho A, ver SCHEMA_RECONCILE_PER_REQUEST

      foreach ($this->modules as $moduleKey => $module) {
         $diskVersion = $module->getVersion();
         if ($diskVersion === null || $diskVersion === '') {
            continue;
         }

         $row = $this->getModuleRow($moduleKey);
         if ($row === null || (int) ($row['is_installed'] ?? 0) !== 1) {
            continue;
         }

         // Arquivos substituídos NESTA requisição: a classe em memória é a antiga.
         // Migrar/bumpar aqui grava um estado mentiroso e trava o auto-reparo -- a
         // convergência fica para a fase 2 (finalizeModuleUpgrade) ou para o próximo
         // request, que já carrega a definição nova. Ver $staleClassModules e issue #158.
         if (isset($this->staleClassModules[$moduleKey])) {
            continue;
         }

         $dbVersion = $row['version'] ?? null;

         // ----------------------------------------------------------------
         // CAMINHO A: banco JÁ em dia com o disco (version igual).
         // Não basta dar 'continue': o schema pode ter ficado atrás (bump sem
         // migração por caminho não-guardado, FTP, SQL manual, restore). Roda
         // a migração idempotente do módulo UMA VEZ por versão de disco E por
         // impressão digital dos arquivos de migração (#328), gated por marker de
         // arquivo -> regime permanente custa 4 stat + 1 is_file por módulo.
         // ----------------------------------------------------------------
         if ($dbVersion === $diskVersion) {
            if ($this->hasSchemaMarker($moduleKey, $diskVersion)) {
               continue; // schema já confirmado para esta versão: fast-path
            }
            // Drift possível aqui (#328): o schema ficou atrás do código sem a versão mudar
            // (bump sem migração, FTP, restore de pasta, deploy manual, runtime-first). A
            // migração do módulo mora em três lugares: upgrade.sql, install.sql (tabela
            // nova) e o upgrade()/runMigrations() da classe. Rodamos o MESMO upgrade()
            // idempotente do caminho B (que já roda em toda atualização de versão), com o
            // lock, o backoff e o registro de falha dele. Antes rodava só o runMigrations()
            // e o resto nunca era reconciliado (servicecatalog, geolocation e subtaskflow
            // no GLPI 12 de teste, 14/12/2026).
            if ($this->isUpgradeBackoffActive($moduleKey)) {
               $this->scheduleSchemaRetry($moduleKey);
               continue; // falha recente: espera a janela, sem marker
            }
            if ($reconciledThisRequest >= self::SCHEMA_RECONCILE_PER_REQUEST) {
               $this->scheduleSchemaRetry($moduleKey);
               continue; // teto da requisição: a próxima passagem (SCHEMA_RETRY_SECONDS) continua
            }
            $reconciledThisRequest++;
            if ($this->runModuleUpgradeSafely($module, $dbVersion, $diskVersion, $moduleKey)) {
               $this->runSchemaGuard($moduleKey);
               $this->writeSchemaMarker($moduleKey, $diskVersion);
               Toolbox::logInFile('plugin_nextool', sprintf(
                  "[ModuleManager] schema-drift guard: %s v%s reconciliado (upgrade idempotente aplicado)\n",
                  $moduleKey, $diskVersion
               ));
            } else {
               $this->scheduleSchemaRetry($moduleKey);
               Toolbox::logInFile('plugin_nextool', sprintf(
                  "[ModuleManager] schema-drift guard: %s v%s NÃO reconciliado (upgrade falhou; nova tentativa após o backoff) -- schema pode estar ATRÁS da versão registrada\n",
                  $moduleKey, $diskVersion
               ));
            }
            continue;
         }

         // ----------------------------------------------------------------
         // CAMINHO B: disco DIVERGE do banco.
         // Se disco > banco (deploy runtime-first, FTP, redeploy): migrar ANTES
         // de registrar a nova versão. Sem isso, apenas bumpar "mente" o estado:
         // o schema novo (colunas/tabelas de runMigrations()/upgrade.sql) nunca é
         // aplicado -> 500 'Unknown column' em runtime. upgrade() é idempotente
         // (addColumnIfNotExists, CREATE IF NOT EXISTS).
         // ----------------------------------------------------------------
         $isUpgrade = ($dbVersion !== null && $dbVersion !== '')
            ? version_compare($diskVersion, $dbVersion, '>')
            : true; // banco sem versão registrada: tratar como sincronização inicial
         // (#248) Falha determinística recente: respeita a janela de backoff em vez de
         // repetir a mesma tentativa (e o mesmo log) a cada request. A divergência fica
         // de pé; a UI (Atualizar/finalizar) não passa por aqui e fura a janela.
         if ($isUpgrade && $this->isUpgradeBackoffActive($moduleKey)) {
            $this->scheduleSchemaRetry($moduleKey);
            continue;
         }
         if ($isUpgrade && !$this->runModuleUpgradeSafely($module, $dbVersion, $diskVersion, $moduleKey)) {
            Toolbox::logInFile('plugin_nextool', sprintf(
               "[ModuleManager] syncInstalledVersionsFromDisk: upgrade(%s: %s -> %s) FALHOU, versão NÃO sincronizada\n",
               $moduleKey, $dbVersion ?? 'null', $diskVersion
            ));
            $this->scheduleSchemaRetry($moduleKey);
            continue; // mantém divergente para nova tentativa na próxima passagem
         }

         // Guard de drift (#159): mesmo racional do finalizeModuleUpgrade() -- a
         // migração acabou de rodar com o código novo; conferir o schema declarado
         // no install.sql antes de registrar a versão. Sem isto, o deploy
         // runtime-first (rsync/FTP) ficava sem a rede de segurança. Não-fatal.
         if ($isUpgrade) {
            $this->runSchemaGuard($moduleKey);
         }

         $DB->update(
            'glpi_plugin_nextool_main_modules',
            [
               'version'  => $diskVersion,
               'date_mod' => date('Y-m-d H:i:s'),
            ],
            ['id' => (int)$row['id']]
         );
         // Só marca schema-aplicado quando houve migração (upgrade). Numa sync
         // "para trás" (disco mais ANTIGO que o banco) não rodamos upgrade: não
         // gravamos marker para não mascarar uma eventual necessidade de heal.
         if ($isUpgrade) {
            $this->writeSchemaMarker($moduleKey, $diskVersion);
         }

         Toolbox::logInFile('plugin_nextool', sprintf(
            "[ModuleManager] syncInstalledVersionsFromDisk: %s banco=%s -> disco=%s%s\n",
            $moduleKey,
            $dbVersion ?? 'null',
            $diskVersion,
            $isUpgrade ? ' (migração aplicada)' : ''
         ));
      }
   }

   /** Schema pendente: o manifesto vale só até a próxima tentativa (fim do backoff, se houver). */
   private function scheduleSchemaRetry(string $moduleKey): void {
      $next = (int) ($this->readUpgradeState($moduleKey)['next'] ?? 0);
      $at   = max(time() + self::SCHEMA_RETRY_SECONDS, $next);
      $this->schemaRetryAt = $this->schemaRetryAt === 0 ? $at : min($this->schemaRetryAt, $at);
   }

   public function moduleHasData(string $moduleKey): bool {
      global $DB;

      $known = $this->getNextoolTables();
      foreach ($this->getModuleDataTables($moduleKey) as $table) {
         // Tabela do NexTool: responde pela lista da requisição. Fora do prefixo (raro), o core decide.
         $exists = strpos((string) $table, 'glpi_plugin_nextool_') === 0
            ? isset($known[$table])
            : $DB->tableExists($table);
         if ($exists) {
            return true;
         }
      }

      return false;
   }

   /** @return array<string, true> tabelas glpi_plugin_nextool_% existentes (ver $nextoolTablesCache) */
   private function getNextoolTables(): array {
      global $DB;
      if ($this->nextoolTablesCache !== null) {
         return $this->nextoolTablesCache;
      }
      $tables = [];
      if (isset($DB)) {
         foreach ($DB->listTables('glpi\\_plugin\\_nextool\\_%') as $row) {
            if (!empty($row['TABLE_NAME'])) {
               $tables[(string) $row['TABLE_NAME']] = true;
            }
         }
      }
      $this->nextoolTablesCache = $tables;
      return $tables;
   }

   /**
    * Fecha os buffers de saída abertos acima de `$level` (idempotente). Usado pelos pontos que
    * descartam a tela de progresso da Migration: fechar por nível evita o buffer esquecido aberto
    * quando o código lança e o fechamento duplo quando a exceção vem depois do primeiro fechamento.
    */
   private static function closeOutputBufferTo(int $level): void {
      while (ob_get_level() > $level) {
         if (!@ob_end_clean()) {
            break;
         }
      }
   }

   /**
    * Apaga os dados de um módulo (tabelas, arquivos e o registro de instalação).
    *
    * Só vale para módulo DESINSTALADO e inativo, a mesma pré-condição que a tela impõe ao oferecer
    * "Apagar dados". Até a 6.59.0 o método não conferia o estado: um POST direto apagava tabelas e
    * arquivos de um módulo em produção, sem passar por desativar e desinstalar (ações automáticas
    * ficavam ligadas, direito órfão na matriz). `$force` é só para a desinstalação da própria base
    * com "apagar tudo" (hook.php), que purga todos os módulos de propósito.
    */
   public function purgeModuleData(string $moduleKey, bool $force = false): array {
      global $DB;

      $action = 'purge_data';
      if (!$force) {
         $stateRow = $this->getModuleRow($moduleKey);
         if ($stateRow !== null && (!empty($stateRow['is_installed']) || !empty($stateRow['is_enabled']))) {
            return $this->buildModuleActionResult($moduleKey, $action, false,
               __('Desinstale o módulo antes de apagar os dados dele.', 'nextool'),
               ['origin' => 'module_purge_data', 'requested_modules' => [$moduleKey]]);
         }
      }
      $module = $this->getModule($moduleKey);
      $customPurgeSuccess = false;
      $directoryRemoved = false;
      $message = '';

      if ($module !== null && $this->moduleDirectoryExists($moduleKey)) {
         try {
            $customPurgeSuccess = (bool) $module->purgeData();
         } catch (Exception $e) {
            Toolbox::logInFile('plugin_nextool', sprintf('Falha ao purgar dados do módulo %s: %s', $moduleKey, $e->getMessage()) . "\n");
            $customPurgeSuccess = false;
         }
      }

      // O drop roda ANTES de apagar o diretório: getModuleDataTables() resolve as
      // tabelas pelo getDataTables() do objeto, que precisa do código em disco; na
      // ordem inversa o lookup degradava pro fallback por convenção de nome.
      $tablesDropped = $this->dropTablesForModule($moduleKey);
      require_once NEXTOOL_PHP_DIR . '/inc/setupwizard.class.php';
      PluginNextoolSetupWizard::forget($moduleKey);

      if ($this->moduleDirectoryExists($moduleKey)) {
         try {
            $directoryRemoved = $this->deleteModuleDirectory($moduleKey);
         } catch (RuntimeException $e) {
            Toolbox::logInFile('plugin_nextool', sprintf('Falha ao remover diretório do módulo %s: %s', $moduleKey, $e->getMessage()) . "\n");
            $directoryRemoved = false;
         }
      }

      $success = $customPurgeSuccess || $tablesDropped || $directoryRemoved;

      $messageType = null;
      if ($success) {
         if ($directoryRemoved && !$tablesDropped && !$customPurgeSuccess) {
            $message = __('Arquivos do módulo removidos com sucesso.', 'nextool');
         } elseif ($this->moduleDirectoryExists($moduleKey)) {
            $message = __('Dados MySQL removidos, porém o diretório do módulo não pôde ser excluído. Verifique permissões em files/_plugins/nextool/modules/ e remova manualmente se necessário.', 'nextool');
            $messageType = WARNING;
         } else {
            $message = __('Dados do módulo removidos com sucesso.', 'nextool');
         }
      } else {
         $message = __('Não há dados para remover ou ocorreu uma falha.', 'nextool');
      }

      if ($success) {
         // Sem isto ficava uma linha fantasma em main_modules: diretório e tabelas
         // somem, mas is_installed/version/config antigos sobrevivem -- e o
         // syncInstalledVersionsFromDisk() nunca a reconcilia (itera só o disco).
         // Zera em vez de deletar: available_version/billing_tier/is_available vêm
         // do catálogo e mantêm o card "disponível para instalar" sem novo sync.
         if ($DB->tableExists('glpi_plugin_nextool_main_modules')) {
            $DB->update('glpi_plugin_nextool_main_modules', [
               'is_installed' => 0,
               'is_enabled'   => 0,
               'config'       => null,
               'version'      => null,
               'date_mod'     => date('Y-m-d H:i:s'),
            ], ['module_key' => $moduleKey]);
         }
         // Apagar dados = começar do zero: a próxima instalação usa o state padrão das crons.
         $this->clearCronStates($moduleKey);
         $this->clearCache();
         $this->refreshModules();
         self::invalidateSessionMenu();
      }

      $result = $this->buildModuleActionResult($moduleKey, $action, $success, $message, ['origin' => 'module_data_management']);
      if ($messageType !== null) {
         $result['message_type'] = $messageType;
      }
      return $result;
   }

   public function getModuleDataTables(string $moduleKey): array {
      if (isset($this->moduleDataTablesCache[$moduleKey])) {
         return $this->moduleDataTablesCache[$moduleKey];
      }

      $module = $this->getModule($moduleKey);
      if ($module && method_exists($module, 'getDataTables')) {
         $tables = $module->getDataTables();
         if (!empty($tables)) {
            $this->moduleDataTablesCache[$moduleKey] = $tables;
            return $tables;
         }
      }

      // Fallback: convenção de nome - tabelas com prefixo glpi_plugin_nextool_{moduleKey}_.
      // Permite limpar corretamente módulos que não sobrescreveram getDataTables() (senão suas
      // tabelas ficariam órfãs no purge/uninstall). Filtro em PHP sobre a lista da requisição (era
      // 1 listTables por módulo, #315); o sufixo '_' do prefixo evita casar chaves que sejam prefixo
      // de outra (ex.: "mail" não captura "mailanalyzer").
      $tables = [];
      if ($moduleKey !== '') {
         $prefix = 'glpi_plugin_nextool_' . $moduleKey . '_';
         foreach (array_keys($this->getNextoolTables()) as $name) {
            if (strpos($name, $prefix) === 0) {
               $tables[] = $name;
            }
         }
         sort($tables);
      }
      $this->moduleDataTablesCache[$moduleKey] = $tables;
      return $tables;
   }

   /**
    * Invalida o OPcache dos arquivos PHP de um modulo cujos arquivos acabaram de
    * ser trocados no disco.
    *
    * POR QUE: em producao o `opcache.validate_timestamps` fica Off. Sem isto, apos a
    * troca de arquivos convivem workers PHP-FPM com bytecode NOVO e VELHO ate que
    * reciclem sozinhos. Se o upgrade REMOVE algo que a versao anterior recria (CronTask,
    * hook, registro), os dois lados se desfazem mutuamente: a migracao nunca converge,
    * cada request tenta de novo e disputa o advisory lock do ModuleManager -- o ambiente
    * fica lento ate os workers reciclarem. Aconteceu no Portfolio e na central JMBA em
    * 2026-09-02 (aiassist 1.14.0).
    *
    * Cirurgico de proposito: `opcache_invalidate()` por arquivo do modulo, NUNCA
    * `opcache_reset()` -- resetar o cache inteiro derrubaria o bytecode do GLPI todo
    * para punir a troca de um modulo. Fail-silent por contrato: OPcache indisponivel,
    * restrito por `opcache.restrict_api` ou arquivo ilegivel nao pode derrubar um
    * update que ja aconteceu no disco.
    *
    * @return int quantidade de arquivos invalidados
    */
   private function invalidateModuleOpcache(string $moduleKey): int {
      // A invalidação por diretório é do FileHelper (fonte única, nextool-dev#311): parte da lista de
      // scripts em cache, então cobre também o arquivo que a versão nova removeu.
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      $count = PluginNextoolFileHelper::invalidateDirectoryOpcache($this->modulesPath . '/' . $moduleKey);
      if ($count > 0) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            '[OPcache] %d arquivo(s) do modulo %s invalidados apos troca no disco.', $count, $moduleKey
         ) . "\n");
      }
      return $count;
   }

   private function moduleDirectoryExists(string $moduleKey): bool {
      $path = $this->modulesPath . '/' . $moduleKey;
      return is_dir($path);
   }

   private function deleteModuleDirectory(string $moduleKey): bool {
      $dir = $this->modulesPath . '/' . $moduleKey;
      if (!is_dir($dir)) {
         return false;
      }

      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      PluginNextoolFileHelper::deleteDirectory($dir, true);
      return true;
   }

   private function dropTablesForModule(string $moduleKey): bool {
      global $DB;

      // A lista de tabelas da requisição deixa de valer com o DROP abaixo.
      $this->nextoolTablesCache = null;

      $tables = $this->getModuleDataTables($moduleKey);
      if (empty($tables)) {
         return false;
      }

      $droppedAny = false;

      // doQuery() existe a partir do GLPI 10.0.7; em 10.0.0-10.0.6 (dentro do MIN do
      // artefato único) só há query(). Mesmo shim de BaseModule::execDdl().
      $ddlMethod = method_exists($DB, 'doQuery') ? 'doQuery' : 'query';

      foreach ($tables as $table) {
         if (!$DB->tableExists($table)) {
            continue;
         }
         // Usa DROP TABLE IF EXISTS direto para evitar erro quando purgeData/uninstall.sql já removeu a tabela
         try {
            $DB->$ddlMethod("DROP TABLE IF EXISTS `" . $DB->escape($table) . "`");
            $droppedAny = true;
         } catch (\Throwable $e) {
            Toolbox::logInFile('plugin_nextool', sprintf(
               "[SQL] dropTablesForModule(%s): DROP de %s falhou: %s\n",
               $moduleKey, $table, $e->getMessage()
            ));
         }
      }

      return $droppedAny;
   }

   // installAllModules() e uninstallAllModules() removidos (deprecated, não utilizados).
   // A instalação/desinstalação usa loop manual em hook.php com try/catch individual.

   /**
    * O ambiente tem direito de ATIVAR este módulo pago? Decidido só por prova ASSINADA pelo servidor:
    *  - o token de licença guardado, ainda válido, que liste o módulo ou `*`; ou
    *  - a prova do mapa de direito (`modules_entitlement_token`) com o módulo `active` ou
    *    `ever_licensed` (quem já teve licença segue podendo usar o que já baixou).
    *
    * Até a 6.62.1 a decisão vinha de `licenses_snapshot`, um retrato sem assinatura gravado no banco
    * do próprio GLPI: quem escrevia nesse banco ativava qualquer módulo pago que tivesse em disco.
    * O retrato continua existindo para a tela de licença, mas não concede mais nada.
    *
    * Só vale no clique de Ativar. Módulo já ativo nunca é desligado por falta de prova.
    *
    * @param string $moduleKey
    * @return bool
    */
   private function hasLicenseForModule(string $moduleKey): bool {
      if (!class_exists('PluginNextoolLicenseConfig')) {
         return true; // Sem sistema de licenças → permitir
      }
      require_once NEXTOOL_PHP_DIR . '/inc/entitlementtoken.class.php';

      // Servidor sem verificação Ed25519 (nem a extensão nem o polyfill que o GLPI embarca): não há
      // como conferir prova nenhuma. Vale a regra antiga, para não travar a ativação de quem pagou.
      if (!function_exists('sodium_crypto_sign_verify_detached')) {
         Toolbox::logInFile('plugin_nextool', "[ENTITLEMENT] verificacao Ed25519 indisponivel neste PHP: ativacao decidida pelo retrato de licencas (regra antiga).\n");
         return $this->licenseSnapshotAllows($moduleKey);
      }

      $claims = PluginNextoolEntitlementToken::storedLicenseClaims();
      if ($claims !== null && self::licenseListAllows($claims['allowed_modules'] ?? null, $moduleKey)) {
         return true;
      }

      $proof = PluginNextoolEntitlementToken::storedProof();
      if ($proof !== null) {
         $info = $proof['modules'][$moduleKey] ?? null;
         return is_array($info) && (($info['status'] ?? '') === 'active' || !empty($info['ever_licensed']));
      }

      return false;
   }

   /** Regra antiga (retrato sem assinatura): só para PHP sem verificação Ed25519. */
   private function licenseSnapshotAllows(string $moduleKey): bool {
      $config = PluginNextoolLicenseConfig::getDefaultConfig();
      $snapshot = [];
      if (!empty($config['licenses_snapshot'])) {
         $decoded = json_decode((string)$config['licenses_snapshot'], true);
         if (is_array($decoded)) {
            $snapshot = $decoded;
         }
      }
      foreach ($snapshot as $license) {
         if (is_array($license) && self::licenseListAllows($license['allowed_modules'] ?? null, $moduleKey)) {
            return true;
         }
      }
      return false;
   }

   /**
    * A lista `allowed_modules` de uma licença concede o módulo? Regra única da base, a mesma do
    * ContainerAPI (LicenseValidator::isModuleAllowed): lista vazia, ausente ou malformada NÃO concede
    * nada; curinga só com `*` explícito. Até a 6.61.3 a lista vazia valia como curinga (#313): o
    * servidor remove o `*` das licenças que não são do tipo Desenvolvimento e entrega `[]`, que aqui
    * liberava ativar e atualizar qualquer módulo pago já baixado.
    *
    * @param mixed $allowedModules lista de chaves como veio do servidor
    */
   public static function licenseListAllows($allowedModules, string $moduleKey): bool {
      if (!is_array($allowedModules) || $allowedModules === []) {
         return false;
      }
      return in_array('*', $allowedModules, true) || in_array($moduleKey, $allowedModules, true);
   }

   /**
    * Valida se a licença atual permite instalar/ativar um módulo.
    *
    * @param string $moduleKey
    * @param array  $options
    * @return array
    */
   private function validateLicenseForModule($moduleKey, array $options = []) {
      if (!class_exists('PluginNextoolLicenseValidator')) {
         return [
            'success' => true
         ];
      }

      $origin = $options['origin'] ?? 'module_validation';
      $forceRefresh = !empty($options['force_refresh']);

      $validation = PluginNextoolLicenseValidator::validateLicense([
         'force_refresh' => $forceRefresh,
         'context'       => [
            'requested_modules' => [$moduleKey],
            'origin'            => $origin,
         ],
      ]);

      $plan         = PluginNextoolLicenseValidator::normalizePlan($validation['plan'] ?? null);
      $isFreeTier   = ($plan === 'FREE');
      $billingTier  = $this->getBillingTier($moduleKey);
      $isFreeModule = ($billingTier === 'FREE');
      $isDevModule  = ($billingTier === 'DEV');

      // Módulos FREE devem sempre ser permitidos, independentemente do plano
      // Se o módulo é FREE, bypass completo (não valida licença/contrato/allowed_modules)
      if ($isFreeModule) {
         return [
            'success'    => true,
            'validation' => $validation,
         ];
      }

      // Módulos DEV: o plano DESENVOLVIMENTO usa todos. Fora dele, só o DEV que uma licença
      // vinculada NOMEIA -- e esse segue as regras de módulo licenciado abaixo (modo FREE,
      // validade da licença, allowed_modules), como qualquer módulo PAID.
      if ($isDevModule && !PluginNextoolLicenseValidator::isDevPlan($plan)
         && !PluginNextoolLicenseValidator::isDevModuleGrantedByLicense($moduleKey)
      ) {
         return [
            'success' => false,
            'message' => __('Módulos de desenvolvimento (DEV) estão disponíveis apenas para o tipo de licença Desenvolvimento.', 'nextool'),
            'validation' => $validation,
         ];
      }

      // Em modo FREE: módulos pagos já instalados permanecem utilizáveis (enable/uso);
      // apenas download e update são bloqueados.
      if ($isFreeTier && $billingTier !== 'FREE') {
         $row = $this->getModuleRow($moduleKey);
         $isInstalled = $row !== null && ((int)($row['is_installed'] ?? 0) === 1);
         if ($isInstalled) {
            return [
               'success'    => true,
               'validation'  => $validation,
            ];
         }
         return [
            'success' => false,
            'message' => __('No modo FREE não é possível instalar novos módulos pagos. Os módulos já instalados continuam utilizáveis; vincule uma licença para novos downloads.', 'nextool'),
            'validation' => $validation,
         ];
      }

      // Para módulos PAID, validar licença
      if (empty($validation['valid'])) {
         $msg = isset($validation['message']) && $validation['message'] !== ''
            ? $validation['message']
            : __('Licença inválida ou não autorizada', 'nextool');

         return [
            'success' => false,
            'message' => sprintf(__('Licença inválida: %s', 'nextool'), $msg),
            'validation' => $validation,
         ];
      }

      // Verificar allowed_modules apenas para módulos PAID
      $allowedModules = [];
      if (isset($validation['allowed_modules']) && is_array($validation['allowed_modules'])) {
         $allowedModules = $validation['allowed_modules'];
      }

      // Lista vazia não concede nada (#313); curinga só com `*`.
      if (!self::licenseListAllows($allowedModules, (string) $moduleKey)) {
         return [
            'success' => false,
            'message' => __('Módulo não permitido nesta licença', 'nextool'),
            'validation' => $validation,
         ];
      }

      return [
         'success'    => true,
         'validation' => $validation,
      ];
   }

   /**
    * Chamado quando o ambiente passa a operar em modo FREE (ex.: falha de
    * comunicação com o ContainerAPI ou licença inválida).
    *
    * Comportamento: não desinstala nem desativa módulos já instalados.
    * Módulos já instalados permanecem utilizáveis. Apenas atualizações e
    * novos downloads de módulos pagos ficam bloqueados em modo FREE.
    *
    * @return void
    */
   public function enforceFreeTierForPaidModules(): void {
      // Não altera is_installed nem is_enabled. Módulos já instalados
      // continuam utilizáveis; só bloqueamos download e update quando
      // o plano é FREE (ver downloadRemoteModule/updateModule e
      // validateLicenseForModule para módulo já instalado).
   }

   /**
    * Obtém chave de cache baseada em filemtime dos arquivos de módulos
    * 
    * @return string Chave de cache
    */
   private function getCacheKey() {
      if (!is_dir($this->modulesPath)) {
         return '';
      }

      $directories = glob($this->modulesPath . '/*', GLOB_ONLYDIR);
      $filetimes = [];

      foreach ($directories as $dir) {
         $moduleName = basename($dir);
         
         // Nova estrutura: modules/[nome]/inc/[nome].class.php
         $classFile = $dir . '/inc/' . $moduleName . '.class.php';

         if (file_exists($classFile)) {
            $filetimes[] = $classFile . ':' . filemtime($classFile);
         }

         $manifestFile = $dir . '/module.json';
         if (file_exists($manifestFile)) {
            $filetimes[] = $manifestFile . ':' . filemtime($manifestFile);
         }
      }

      // Ordena para garantir consistência
      sort($filetimes);
      
      return md5(implode('|', $filetimes));
   }

   /**
    * Manifesto de boot válido? (caminho quente)
    *
    * Três gates, do mais barato ao mais caro:
    *  1. arquivo existe e o cabeçalho bate com este ambiente (formato, versão da
    *     base, major do GLPI, pasta de módulos) -- 1 leitura, memoizada por request;
    *  2. idade desde a CONSTRUÇÃO <= 1 h: garante a passagem periódica pelo caminho
    *     frio, onde vive o syncInstalledVersionsFromDisk() (rede de segurança #158);
    *  3. chave de mtimes dos módulos: recomputada (glob + ~90 stat) no máximo 1x por
    *     MANIFEST_TRUST_TTL segundos -- dentro da janela o manifesto é aceito pelo
    *     mtime do próprio arquivo, que o @touch abaixo renova.
    *
    * Troca de arquivos feita pelo PRÓPRIO plugin (download/update/uninstall) chama
    * clearCache(), que apaga o manifesto: a janela só adia a detecção de edição
    * manual/rsync em até 60 s.
    *
    * @return bool
    */
   private function isCacheValid() {
      $path = $this->cachePath . '/' . $this->cacheFile;
      if (!is_file($path)) {
         return false;
      }
      $data = $this->readManifest();
      if ($data === null) {
         return false;
      }
      if ((time() - (int) ($data['time'] ?? 0)) > $this->cacheExpiration) {
         return false;
      }
      $retryAt = (int) ($data['schema_retry_at'] ?? 0);
      if ($retryAt > 0 && time() >= $retryAt) {
         return false; // reconciliação de schema pendente: volta ao caminho frio antes de 1 h
      }
      $ttl   = defined('NEXTOOL_BOOT_MANIFEST_TTL') ? (int) NEXTOOL_BOOT_MANIFEST_TTL : self::MANIFEST_TRUST_TTL;
      $mtime = (int) @filemtime($path);
      if ($ttl > 0 && $mtime > 0 && (time() - $mtime) <= $ttl) {
         return true;
      }
      if (($data['key'] ?? '') !== $this->getCacheKey()) {
         return false;
      }
      if (!@touch($path)) {
         // Arquivo de outro dono (CLI rodado como root): regrava via tmp+rename para
         // readquirir a posse -- senão a chave seria recomputada em todo request.
         $this->writeManifestFile($data);
      }
      return true;
   }

   /**
    * Manifesto decodificado (memo por request em plugin_nextool_boot_manifest()),
    * validado contra este ambiente. null = ausente, corrompido ou de outro ambiente.
    */
   private function readManifest(): ?array {
      $data = function_exists('plugin_nextool_boot_manifest') ? plugin_nextool_boot_manifest() : null;
      if ($data === null) {
         return null;
      }
      $baseVersion = defined('PLUGIN_NEXTOOL_VERSION') ? PLUGIN_NEXTOOL_VERSION : '';
      $glpiMajor   = defined('GLPI_VERSION') ? (int) explode('.', GLPI_VERSION)[0] : 0;
      if (($data['base_version'] ?? null) !== $baseVersion
          || (int) ($data['glpi_major'] ?? -1) !== $glpiMajor
          || ($data['modules_base'] ?? null) !== $this->modulesPath) {
         return null;
      }
      return $data;
   }

   /**
    * Caminho quente: metadados do manifesto, sem instanciar nada.
    *
    * @return array{modules: array, blocked: array, legacy: array}|false
    */
   private function loadCache() {
      $data = $this->readManifest();
      if ($data === null || !is_array($data['modules'] ?? null)) {
         return false;
      }
      $modules = [];
      foreach ($data['modules'] as $moduleKey => $meta) {
         if (!is_string($moduleKey) || !is_array($meta) || empty($meta['class']) || empty($meta['file'])) {
            return false; // formato inesperado: reconstrói
         }
         $modules[$moduleKey] = $meta;
      }
      return [
         'modules' => $modules,
         'blocked' => is_array($data['blocked'] ?? null) ? $data['blocked'] : [],
         'legacy'  => is_array($data['legacy'] ?? null) ? array_values($data['legacy']) : [],
      ];
   }

   /**
    * Grava o manifesto de boot (caminho frio). Mantém o nome saveCache(): o teste de
    * update em duas fases o invoca por reflexão e espera `false` sob staleClassModules.
    *
    * @return bool
    */
   private function saveCache() {
      $path = $this->cachePath . '/' . $this->cacheFile;

      // Requisição que substituiu arquivos de módulo NÃO persiste: a chave (mtimes)
      // nasceria "válida" apontando para os arquivos NOVOS e o próximo request sairia
      // pelo caminho quente, que NÃO roda syncInstalledVersionsFromDisk() -- mataria a
      // convergência da fase 2 (issue #158). E APAGA o manifesto anterior: dentro da
      // janela de confiança ele seria aceito sem recomputar a chave.
      if (!empty($this->staleClassModules)) {
         @unlink($path);
         if (function_exists('plugin_nextool_boot_manifest')) {
            plugin_nextool_boot_manifest(true);
         }
         return false;
      }

      $classMap = $this->buildClassMap($this->readManifest());
      $data = [
         'format'       => self::MANIFEST_FORMAT,
         'key'          => $this->getCacheKey(),
         'time'         => time(),
         'schema_retry_at' => $this->schemaRetryAt,
         'base_version' => defined('PLUGIN_NEXTOOL_VERSION') ? PLUGIN_NEXTOOL_VERSION : '',
         'glpi_major'   => defined('GLPI_VERSION') ? (int) explode('.', GLPI_VERSION)[0] : 0,
         'php_version'  => PHP_VERSION,
         'modules_base' => $this->modulesPath,
         'modules'      => $this->discovered,
         'blocked'      => $this->blockedModules,
         'legacy'       => array_values(array_unique($this->legacyModules)),
         'classmap'     => $classMap['map'],
         'classmap_sig' => $classMap['sig'],
      ];
      $ok = $this->writeManifestFile($data);
      $legacy = $this->cachePath . '/' . self::LEGACY_CACHE_FILE; // formato até 6.12.1
      if (is_file($legacy)) {
         @unlink($legacy); // is_file antes: handlers de erro E_ALL (quick-test) pegam até o @unlink
      }
      return $ok;
   }

   /**
    * Escrita atômica (tmp + rename + 0644): substitui até um arquivo de outro dono
    * (o rename depende da pasta, não do arquivo). Fallback: escrita direta.
    */
   private function writeManifestFile(array $data): bool {
      $path = $this->cachePath . '/' . $this->cacheFile;
      $dir  = dirname($path);
      if (!is_dir($dir)) {
         @mkdir($dir, 0755, true);
      }
      $payload = serialize($data);
      $ok  = false;
      $tmp = @tempnam($dir, 'nextool_boot_');
      if ($tmp !== false) {
         if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
            @chmod($tmp, 0644);
            $ok = @rename($tmp, $path);
         }
         if (!$ok) {
            @unlink($tmp);
         }
      }
      if (!$ok) {
         $ok = @file_put_contents($path, $payload, LOCK_EX) !== false;
      }
      if (function_exists('plugin_nextool_boot_manifest')) {
         plugin_nextool_boot_manifest(true); // memo do request: a próxima leitura vê o arquivo novo
      }
      return $ok;
   }

   /**
    * Class-map dos módulos (lote B, #249): classe => arquivo relativo a modulesPath,
    * varrendo modules/<mk>/inc/** (até 3 níveis). Por módulo, uma assinatura barata
    * (mtime da pasta inc e subpastas) permite REAPROVEITAR as entradas do manifesto
    * anterior: só módulos cuja árvore mudou são varridos de novo. A varredura completa
    * custa ~40 ms e o caminho frio roda 1x/h e a cada discoverModules(true) das páginas
    * de config dos módulos -- sem o reaproveitamento essas páginas pagariam a conta.
    * Entrada obsoleta (classe movida) é inofensiva: o autoloader revalida e cai na
    * heurística.
    *
    * @return array{map: array<string,string>, sig: array<string,string>}
    */
   private function buildClassMap(?array $previous): array {
      $map     = [];
      $sig     = [];
      $prevMap = is_array($previous['classmap'] ?? null) ? $previous['classmap'] : [];
      $prevSig = is_array($previous['classmap_sig'] ?? null) ? $previous['classmap_sig'] : [];

      foreach (array_keys($this->discovered) as $moduleKey) {
         $incDir = $this->modulesPath . '/' . $moduleKey . '/inc';
         if (!is_dir($incDir)) {
            continue;
         }
         $signature       = $this->classMapSignature($incDir);
         $sig[$moduleKey] = $signature;

         $entries = null;
         if (isset($prevSig[$moduleKey]) && $prevSig[$moduleKey] === $signature) {
            $prefix  = $moduleKey . '/inc/';
            $entries = [];
            foreach ($prevMap as $class => $rel) {
               if (is_string($rel) && strncmp($rel, $prefix, strlen($prefix)) === 0) {
                  $entries[$class] = $rel;
               }
            }
         }
         if ($entries === null) {
            $entries = $this->scanClassMap($incDir);
         }
         foreach ($entries as $class => $rel) {
            if (!isset($map[$class])) {
               $map[$class] = $rel;
            }
         }
      }
      return ['map' => $map, 'sig' => $sig];
   }

   /** Assinatura da árvore inc/ de um módulo: mtime das pastas (muda ao criar/remover/renomear arquivo). */
   private function classMapSignature(string $incDir): string {
      $parts = [(string) @filemtime($incDir)];
      foreach (glob($incDir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
         $parts[] = basename($sub) . ':' . (string) @filemtime($sub);
         foreach (glob($sub . '/*', GLOB_ONLYDIR) ?: [] as $sub2) {
            $parts[] = basename($sub) . '/' . basename($sub2) . ':' . (string) @filemtime($sub2);
         }
      }
      return implode('|', $parts);
   }

   /** Varre modules/<mk>/inc/** e mapeia cada classe/interface/trait PluginNextool* ao seu arquivo. */
   private function scanClassMap(string $incDir): array {
      $entries = [];
      $base    = $this->modulesPath . '/';
      try {
         $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($incDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
         );
         $iterator->setMaxDepth(3);
         foreach ($iterator as $file) {
            $pathname = $file->getPathname();
            if (substr($pathname, -4) !== '.php' || !$file->isFile()) {
               continue;
            }
            $src = @file_get_contents($pathname);
            if ($src === false
                || !preg_match_all('/^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait)\s+(PluginNextool\w+)/m', $src, $m)) {
               continue;
            }
            $rel = strncmp($pathname, $base, strlen($base)) === 0 ? substr($pathname, strlen($base)) : $pathname;
            foreach ($m[1] as $class) {
               if (!isset($entries[$class])) {
                  $entries[$class] = $rel;
               } elseif ($entries[$class] !== $rel) {
                  Toolbox::logInFile('plugin_nextool', sprintf(
                     "[ModuleManager] class-map: %s declarada em %s e em %s -- mantida a primeira\n",
                     $class, $entries[$class], $rel
                  ));
               }
            }
         }
      } catch (\Throwable $e) {
         // a varredura nunca derruba o boot: o módulo fica sem class-map (a heurística cobre)
      }
      return $entries;
   }

   /**
    * Limpa o manifesto de boot (disco + memória).
    * Útil quando módulos são adicionados/removidos manualmente.
    *
    * @return bool True se limpou com sucesso
    */
   public function clearCache() {
      $path = $this->cachePath . '/' . $this->cacheFile;

      $this->resetRowCache();
      if (class_exists('PluginNextoolMainConfig')) {
         PluginNextoolMainConfig::clearModuleConfigTabsCache();
      }

      // Limpa a memória SEMPRE (antes do return abaixo: até 6.12.1 a limpeza ficava
      // depois do return e era código inalcançável quando o arquivo existia).
      $this->resetDiscovery();
      $this->blockedModules = [];
      $this->legacyModules  = [];
      @unlink($this->cachePath . '/' . self::LEGACY_CACHE_FILE);
      // install, uninstall, update e apagar dados passam por aqui: as rotas de API acompanham.
      self::invalidateApiRouteCache();

      $ok = true;
      if (file_exists($path)) {
         $ok = @unlink($path);
      }
      if (function_exists('plugin_nextool_boot_manifest')) {
         plugin_nextool_boot_manifest(true);
      }
      return $ok;
   }

   /**
    * Apaga o cache de rotas da API v2 do core (nextool-dev#291). O core nunca o invalida sozinho: sem
    * isto, uma rota de módulo desativado/removido continuaria no cache por até 5 min, e um hint para
    * classe que sumiu derruba a API v2 inteira. Fail-silent; no GLPI 10 não faz nada de útil.
    */
   public static function invalidateApiRouteCache(): void {
      $file = NEXTOOL_PHP_DIR . '/inc/apiregistry.class.php';
      if (is_file($file)) {
         require_once $file;
         PluginNextoolApiRegistry::invalidateRouteCache();
      }
   }

   /**
    * Regenera o cache JSON de módulos stateless (getStatelessFiles()).
    *
    * Chamado automaticamente por discoverModules() e refreshModules().
    * O cache é lido pelo boot (setup.php) e pelo roteador AJAX (module_ajax.php)
    * antes que o GLPI esteja completamente carregado.
    *
    * Fonte: os metadados da descoberta (manifesto) -- no caminho quente NÃO há
    * instâncias; no frio o describeModule() já leu getStatelessFiles() de cada uma.
    */
   public function refreshStatelessCache(): void {
      require_once NEXTOOL_PHP_DIR . '/inc/statelessmodules.inc.php';

      if (!$this->discoveryLoaded) {
         return; // nunca gravar a partir de um estado não descoberto (apagaria o mapa)
      }

      $statelessMap = [];
      foreach ($this->discovered as $moduleKey => $meta) {
         $files = $meta['stateless'] ?? [];
         if (is_array($files) && !empty($files)) {
            $statelessMap[$moduleKey] = array_values($files);
         }
      }

      $cacheFile = plugin_nextool_stateless_cache_path();
      $json = json_encode($statelessMap, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
      if ($json === false) {
         $json = '{}';
      }

      // Evita escrita desnecessária, mas regrava caso o arquivo não seja gravável
      // (ex.: foi criado por root). Isso permite “auto-cura” via tmp+rename.
      $shouldWrite = true;
      if (file_exists($cacheFile)) {
         $current = @file_get_contents($cacheFile);
         if ($current === $json && is_writable($cacheFile)) {
            $shouldWrite = false;
         }
      }
      if (!$shouldWrite) {
         return;
      }

      // Escrita atômica (tmp + rename) para não depender de permissão no arquivo
      // final (rename depende do diretório). Isso corrige casos de root:root.
      $dir = dirname($cacheFile);
      if (!is_dir($dir)) {
         @mkdir($dir, 0755, true);
      }

      $tmpFile = @tempnam($dir, 'nextool_stateless_');
      if ($tmpFile === false) {
         @file_put_contents($cacheFile, $json, LOCK_EX);
         return;
      }

      $written = @file_put_contents($tmpFile, $json, LOCK_EX);
      if ($written === false) {
         @unlink($tmpFile);
         @file_put_contents($cacheFile, $json, LOCK_EX);
         return;
      }

      @chmod($tmpFile, 0644);
      if (!@rename($tmpFile, $cacheFile)) {
         @file_put_contents($cacheFile, $json, LOCK_EX);
         @unlink($tmpFile);
      }
   }

   /**
    * Força atualização do manifesto: limpa e redescobre a frio.
    *
    * @return array Módulos descobertos (instâncias)
    */
   public function refreshModules() {
      $this->clearCache();
      return $this->discoverModules(true);
   }
}


