<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Path dos módulos (GLPI_PLUGIN_DOC_DIR)
 * -------------------------------------------------------------------------
 * Define NEXTOOL_MODULES_DIR e NEXTOOL_DOC_DIR para que o plugin grave
 * módulos baixados em files/_plugins/nextool/ (sem pedir permissão em plugins/).
 * Incluir este arquivo antes de usar os paths (setup.php, hook.php, module_ajax, etc.).
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */

// Resolve o path absoluto do plugin nextool (funciona tanto em plugins/ quanto em marketplace/).
// Plugin::getPhpDir() varre todos os PluginDirectories do GLPI; fallback via __DIR__ cobre boot
// muito cedo (antes da classe Plugin estar autoloaded).
if (!defined('NEXTOOL_PHP_DIR')) {
   $nextoolPhpDir = false;
   if (class_exists('\\Plugin')) {
      $nextoolPhpDir = \Plugin::getPhpDir('nextool');
   }
   if ($nextoolPhpDir === false) {
      // dirname(__DIR__) -- este arquivo vive em <plugin>/inc/ e dirname resolve <plugin>
      $nextoolPhpDir = dirname(__DIR__);
   }
   define('NEXTOOL_PHP_DIR', $nextoolPhpDir);
}

// nextool-dev#282: NADA de `return` antecipado aqui. Um script CLI que inclua este arquivo antes do
// boot do kernel (sem GLPI_ROOT) deixava o processo sem as funcoes, as constantes de caminho e o
// autoloader -- e o `require_once` do setup.php nao o rodava de novo. Agora so o bloco das
// CONSTANTES depende de GLPI_ROOT (e e pulado se ja definidas); funcoes e autoloader, guardados
// por function_exists/defined, sao declarados sempre e olham as constantes na hora da chamada.
if (defined('GLPI_ROOT') && !defined('NEXTOOL_MODULES_DIR')) {

// Se GLPI_PLUGIN_DOC_DIR não está definido, tenta carregar downstream.php
// para obter os paths corretos. Isso é essencial em instalações com diretórios
// não-padrão (ex.: GLPI_VAR_DIR customizado via local_define.php).
// downstream.php é idempotente com require_once; @ suprime warnings de
// define() duplicado caso o Symfony kernel já tenha definido as constantes.
if (!defined('GLPI_PLUGIN_DOC_DIR')) {
   $downstreamFile = GLPI_ROOT . '/inc/downstream.php';
   if (file_exists($downstreamFile)) {
      @include_once $downstreamFile;
   }
}

$base = defined('GLPI_PLUGIN_DOC_DIR')
   ? GLPI_PLUGIN_DOC_DIR
   : null;

// Fallback para ambientes/container onde GLPI_PLUGIN_DOC_DIR ainda não está definido
// no momento em que este include roda. O objetivo é manter os módulos em
// files/_plugins/nextool/modules (gravável pelo PHP), como plugins de marketplace.
if ($base === null) {
   $candidates = [];

   // GLPI_VAR_DIR pode ter sido definido pelo downstream.php ou pelo Symfony kernel
   // e aponta para o diretório correto de dados (mesmo em instalações customizadas)
   if (defined('GLPI_VAR_DIR')) {
      $candidates[] = GLPI_VAR_DIR . '/_plugins';
   }

   $candidates[] = '/var/lib/glpi/files/_plugins';
   $candidates[] = GLPI_ROOT . '/files/_plugins';

   // Preferir o candidato que realmente contém o diretório do NexTool,
   // evitando escolher um _plugins "vazio" existente em alguns builds.
   foreach ($candidates as $candidate) {
      if (is_dir($candidate . '/nextool/modules')) {
         $base = $candidate;
         break;
      }
   }

   // Primeira instalação (a pasta nextool/modules ainda não existe):
   // preferir um _plugins gravável pelo PHP.
   if ($base === null) {
      foreach ($candidates as $candidate) {
         if (is_dir($candidate) && @is_writable($candidate)) {
            $base = $candidate;
            break;
         }
      }
   }

   // Último fallback: primeiro candidato existente.
   if ($base === null) {
      foreach ($candidates as $candidate) {
         if (is_dir($candidate)) {
            $base = $candidate;
            break;
         }
      }
   }
}

if ($base === null) {
   $base = GLPI_ROOT . '/files/_plugins';
}

define('NEXTOOL_DOC_DIR', $base . '/nextool');
define('NEXTOOL_MODULES_DIR', $base . '/nextool/modules');

// Base resolvida para includes: evita .//var/... quando NEXTOOL_MODULES_DIR já é absoluto
if (!defined('NEXTOOL_MODULES_BASE')) {
   define('NEXTOOL_MODULES_BASE', (strpos(NEXTOOL_MODULES_DIR, '/') === 0 || (strlen(NEXTOOL_MODULES_DIR) > 1 && substr(NEXTOOL_MODULES_DIR, 1, 1) === ':'))
      ? rtrim(NEXTOOL_MODULES_DIR, '/')
      : (rtrim(GLPI_ROOT, '/') . '/' . ltrim(NEXTOOL_MODULES_DIR, '/')));
}
}  // fim do bloco das constantes (so com GLPI_ROOT)

// -------------------------------------------------------------------------
// Manifesto de boot (nextool-dev#249, lote B): metadados de descoberta dos módulos +
// class-map, serializados em GLPI_CACHE_DIR/nextool_boot_manifest.cache pelo
// ModuleManager (caminho frio). Lido no máximo 1x por request, AQUI, porque o
// autoloader abaixo precisa dele antes de o ModuleManager existir.
// -------------------------------------------------------------------------
if (!function_exists('plugin_nextool_cache_file_trusted')) {
   /**
    * O arquivo de cache do plugin pode ser LIDO?
    *
    * O mapa stateless decide quais arquivos AJAX de módulo rodam sem login, e o manifesto de boot
    * diz ao autoloader que arquivo incluir. Os dois moram no diretório de cache do GLPI (do próprio
    * processo web). Sem ele, o último recurso é o diretório temporário do sistema, que outros
    * usuários do servidor também gravam: ali o arquivo só é aceito se for do usuário do processo e
    * não for gravável por grupo/outros. Sem como conferir (sem posix), é tratado como ausente.
    */
   function plugin_nextool_cache_file_trusted(string $file): bool {
      $tmp = rtrim((string) sys_get_temp_dir(), '/');
      if ($tmp === '' || strpos($file, $tmp . '/') !== 0) {
         return true;
      }
      if (defined('GLPI_CACHE_DIR') && strpos($file, rtrim((string) GLPI_CACHE_DIR, '/') . '/') === 0) {
         return true; // o próprio cache do GLPI fica sob o temporário neste ambiente
      }
      if (!function_exists('posix_geteuid')) {
         return false;
      }
      $owner = @fileowner($file);
      $perms = @fileperms($file);
      return $owner !== false && $owner === posix_geteuid() && $perms !== false && ($perms & 0022) === 0;
   }
}

if (!function_exists('plugin_nextool_boot_manifest_path')) {
   function plugin_nextool_boot_manifest_path(): string {
      if (!defined('GLPI_CACHE_DIR') && defined('GLPI_ROOT')) {
         $downstream = GLPI_ROOT . '/inc/downstream.php';
         if (file_exists($downstream)) {
            @include_once $downstream;
         }
      }
      if (defined('GLPI_CACHE_DIR') && is_dir(GLPI_CACHE_DIR)) {
         return GLPI_CACHE_DIR . '/nextool_boot_manifest.cache';
      }
      if (defined('GLPI_ROOT') && is_dir(GLPI_ROOT . '/files/_cache')) {
         return GLPI_ROOT . '/files/_cache/nextool_boot_manifest.cache';
      }
      return sys_get_temp_dir() . '/nextool_boot_manifest.cache';
   }

   /**
    * Conteúdo do manifesto (array) ou null se ausente/inválido. Memoizado por
    * request; $reset = true descarta o memo (após gravar/apagar o arquivo).
    */
   function plugin_nextool_boot_manifest(bool $reset = false): ?array {
      static $data = null;
      static $loaded = false;
      if ($reset) {
         $data   = null;
         $loaded = false;
         return null;
      }
      if ($loaded) {
         return $data;
      }
      $loaded = true;
      $manifestPath = plugin_nextool_boot_manifest_path();
      if (!plugin_nextool_cache_file_trusted($manifestPath)) {
         return $data = null; // manifesto no temporário do sistema e que não é do processo web: ignora
      }
      $raw = @file_get_contents($manifestPath);
      if ($raw === false || $raw === '') {
         return $data = null;
      }
      $decoded = @unserialize($raw, ['allowed_classes' => false]);
      if (!is_array($decoded) || (int) ($decoded['format'] ?? 0) !== 2 || !is_array($decoded['modules'] ?? null)) {
         return $data = null;
      }
      return $data = $decoded;
   }

   /**
    * Mapeamento reverso tabela->itemtype no cache do GLPI para uma classe de módulo
    * recém-carregada. getItemTypeForTable() não resolve tabelas custom (ex: ..._log,
    * que não seguem a pluralização padrão -> deriva "Columnresize_Log", inexistente)
    * e retorna null; o Search então estoura getItemForItemtype(null) (HTTP 500) ao
    * renderizar colunas dessas tabelas com dados. Popular o cache evita isso.
    *
    * Só tabelas do próprio NexTool (glpi_plugin_nextool_*). Uma classe de módulo que herda
    * de um itemtype do core devolve a tabela DELE -- ex.: uma subclasse de Rule devolve
    * glpi_rules -- e o pin a tornaria dona dessa tabela no GLPI inteiro pelo resto da
    * requisição (getItemTypeForTable('glpi_rules') passaria a devolver a classe do módulo).
    */
   function plugin_nextool_pin_itemtype_table(string $class): void {
      if (!class_exists($class, false) || !is_subclass_of($class, 'CommonDBTM')) {
         return;
      }
      global $CFG_GLPI;
      $tbl = $class::getTable();
      if (plugin_nextool_is_own_table($tbl) && !isset($CFG_GLPI['glpiitemtypetables'][$tbl])) {
         $CFG_GLPI['glpiitemtypetables'][$tbl] = $class;
      }
   }
}

if (!function_exists('plugin_nextool_is_own_table')) {
   /**
    * A tabela pertence ao NexTool (base ou módulo)? Guarda do pin tabela->itemtype: tabelas
    * do core (glpi_rules, glpi_profiles...) nunca podem ser remapeadas para classe NexTool.
    */
   function plugin_nextool_is_own_table($table): bool {
      return is_string($table) && strncmp($table, 'glpi_plugin_nextool_', 20) === 0;
   }
}

if (!function_exists('plugin_nextool_module_loadable_on_this_glpi')) {
   /**
    * O código do módulo pode ser carregado neste GLPI? Lê `compat_glpi_majors` (CSV) ou
    * `glpi_major` do module.json e compara com o major em execução; memoizado por módulo.
    *
    * Por que no autoloader, e não só no gate do ModuleManager: o GLPI 12 tipou propriedades
    * do core (`$rightname`...) que dezenas de classes de módulo redeclaram sem tipo. Carregar
    * UMA delas é erro de compilação, que nenhum try/catch segura -- e o core pede essas classes
    * por fora do plugin (cron, display prefs, Search, Log) mesmo com o módulo bloqueado. O
    * manifesto de boot não serve de guarda: após um upgrade de major ele ainda é o antigo
    * (`blocked = []`) e, sem manifesto, a heurística carregava tudo.
    *
    * Só é avaliado no GLPI >= 12: no 10/11 o comportamento fica idêntico ao de sempre
    * (generalizar para todos os majors é decisão pendente, junto com os módulos).
    * Sem module.json ou sem declaração de major: permite (módulo legado), como o ModuleManager.
    */
   function plugin_nextool_module_loadable_on_this_glpi(string $mk): bool {
      static $cache = [];
      if ($mk === '' || !defined('NEXTOOL_MODULES_BASE')) {
         return true;
      }
      if (isset($cache[$mk])) {
         return $cache[$mk];
      }
      $major = defined('GLPI_VERSION') ? (int) explode('.', (string) GLPI_VERSION)[0] : 0;
      if ($major < 12) {
         return $cache[$mk] = true;
      }
      $ok   = true;
      $json = @file_get_contents(NEXTOOL_MODULES_BASE . '/' . $mk . '/module.json');
      $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;
      if (is_array($data)) {
         $declared = [];
         if (isset($data['compat_glpi_majors']) && is_string($data['compat_glpi_majors']) && trim($data['compat_glpi_majors']) !== '') {
            foreach (explode(',', $data['compat_glpi_majors']) as $m) {
               $declared[] = (int) trim($m);
            }
         } elseif (isset($data['glpi_major']) && is_numeric($data['glpi_major'])) {
            $declared[] = (int) $data['glpi_major'];
         }
         if ($declared !== [] && !in_array($major, $declared, true)) {
            $ok = false;
            if (class_exists('Toolbox', false)) {
               Toolbox::logInFile('plugin_nextool', sprintf(
                  "[compat] módulo '%s' não declara o GLPI %d (compat: %s): classes não carregadas\n",
                  $mk, $major, implode(',', $declared)
               ));
            }
         }
      }
      return $cache[$mk] = $ok;
   }
}

// -------------------------------------------------------------------------
// Autoloader das classes dos módulos NexTool (modules/<mk>/inc/<x>.class.php).
// Endpoints genéricos do GLPI que resolvem o itemtype via autoload do "namespace global"
// -- notadamente /ajax/search.php (Search::show das abas) -- não encontram essas classes
// (vivem fora de plugins/.../inc) e retornam HTTP 500, fazendo o JS recarregar a página
// inteira (a busca nunca filtra). Registrar aqui cobre TODOS os módulos, ativos ou não, em
// qualquer requisição, sem depender de cada módulo registrar a classe manualmente no onInit.
// Defensivo: só age em PluginNextool*, nunca lança, e revalida class_exists após o require.
if (!defined('NEXTOOL_MODULE_AUTOLOADER')) {
   define('NEXTOOL_MODULE_AUTOLOADER', true);
   spl_autoload_register(static function (string $class): void {
      if (strncmp($class, 'PluginNextool', 13) !== 0
          || class_exists($class, false)
          || interface_exists($class, false)) {
         return;
      }
      if (!defined('NEXTOOL_MODULES_BASE')) {
         return;
      }
      $rest = substr($class, 13);
      if ($rest === '') {
         return;
      }
      // 1) Class-map do manifesto de boot (lote B, #249): resolve qualquer classe de
      //    módulo -- inclusive subpastas (workflow/inc/nodetype, aiassist/inc/providers)
      //    e nomes fora do padrão (class.config.php) -- sem sondar o disco. Entrada
      //    obsoleta (classe movida) só cai na heurística abaixo.
      $nxManifest = plugin_nextool_boot_manifest();
      // Entrada com `..` nunca é incluída: o class-map só aponta para DENTRO da pasta de módulos.
      if ($nxManifest !== null && isset($nxManifest['classmap'][$class]) && is_string($nxManifest['classmap'][$class])
          && strpos($nxManifest['classmap'][$class], '..') === false) {
         $mapped = NEXTOOL_MODULES_BASE . '/' . $nxManifest['classmap'][$class];
         if (is_file($mapped) && plugin_nextool_module_loadable_on_this_glpi(strtok($nxManifest['classmap'][$class], '/'))) {
            require_once $mapped;
            if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
               plugin_nextool_pin_itemtype_table($class);
               return;
            }
         }
      }
      // 2) Heurística por nome (módulos sem manifesto ainda, ou entrada obsoleta).
      static $modules = null;
      if ($modules === null) {
         $modules = [];
         foreach (glob(NEXTOOL_MODULES_BASE . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $modules[basename($dir)] = $dir;
         }
         // Casa o prefixo de módulo mais longo primeiro (evita ambiguidade de prefixos).
         uksort($modules, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
         });
      }
      foreach ($modules as $mk => $dir) {
         $uc = ucfirst($mk);
         if (strncmp($rest, $uc, strlen($uc)) !== 0) {
            continue;
         }
         $suffix = strtolower(substr($rest, strlen($uc)));
         if ($suffix === '') {
            continue;
         }
         if (!plugin_nextool_module_loadable_on_this_glpi($mk)) {
            continue;
         }
         // Dois padrões de nome observados: <suffix>.class.php e <mk><suffix>.class.php.
         // 3o candidato: PluginNextool<Mk>PageConfig vive em <mk>config.class.php
         // (autentique, digitalsignature, mailanalyzer, mailinteractions) -- antes so
         // era encontrado pelo loop de config standalone do setup.php, removido na
         // 6.13.0 (nextool-dev#249): o autoloader resolve sob demanda (common.tabs.php).
         $candidates = [$dir . '/inc/' . $suffix . '.class.php', $dir . '/inc/' . $mk . $suffix . '.class.php'];
         if ($suffix === 'pageconfig') {
            $candidates[] = $dir . '/inc/' . $mk . 'config.class.php';
         }
         foreach ($candidates as $file) {
            if (is_file($file)) {
               require_once $file;
               if (class_exists($class, false) || interface_exists($class, false)) {
                  plugin_nextool_pin_itemtype_table($class);
                  return;
               }
            }
         }
      }
   });
}
