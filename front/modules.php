<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Module Front Router
 * -------------------------------------------------------------------------
 * Roteador central para módulos do NexTool Solutions.
 * 
 * Este arquivo roteia requisições para arquivos front-end dos módulos e
 * soluciona o problema de roteamento do Symfony no GLPI 11, que intercepta
 * URLs diretas para arquivos dentro de modules/[nome]/front/.
 * 
 * Uso: 
 * - PHP: /plugins/nextool/front/modules.php?module=[module_key]&file=[arquivo].php
 * - CSS: /plugins/nextool/front/modules.php?module=[module_key]&file=[module_key].css.php
 * - JS:  /plugins/nextool/front/modules.php?module=[module_key]&file=[module_key].js.php
 * -------------------------------------------------------------------------
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @copyright 2025 Richard Loureiro
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://linkedin.com/in/richard-ti
 * -------------------------------------------------------------------------
 */

// Define GLPI_ROOT PRIMEIRO (necessário para caminhos)
if (!defined('GLPI_ROOT')) {
   // Calcula GLPI_ROOT: este arquivo está em plugins/nextool/front/modules.php
   // GLPI_ROOT = 4 níveis acima
   define('GLPI_ROOT', dirname(__FILE__, 4));
}

// Valida parâmetros PRIMEIRO (antes de qualquer include). Chave fora da regra = chave ausente (#310).
require_once __DIR__ . '/../inc/modulekey.inc.php';
$moduleKey = plugin_nextool_module_key($_GET['module'] ?? '');
$filename = $_GET['file'] ?? '';
$action = $_GET['action'] ?? '';

// LO-08: sanitiza $action antes de compor filename (whitelist [a-z0-9_-])
$action = preg_replace('/[^a-z0-9_-]/', '', $action);

// Se action for especificado, usa action como filename (para webhook stateless)
if (!empty($action) && empty($filename)) {
   $filename = $action . '.php';
}

if (empty($moduleKey) || empty($filename)) {
   http_response_code(400);
   die('Parâmetros inválidos. Módulo e arquivo (ou action) são obrigatórios.');
}

// Remove query string se vier colada no file (ex.: file=config.form.php?id=1)
$filename = basename(explode('?', $filename)[0]);

// Bloqueia parciais de include (*.inc.php): são fragmentos renderizados DENTRO de um
// ponto de entrada (config.php / classe de config) que já validou permissão, nunca
// endpoints próprios. Servi-los pelo roteador furava o gate de permissão do módulo
// (o parcial só se protegia com `if (!defined('GLPI_ROOT'))`, que o roteador satisfaz),
// permitindo a qualquer usuário logado ler conteúdo sensível (ex.: token de API).
if (preg_match('/\.inc\.php$/', $filename)) {
   http_response_code(404);
   die("Recurso não encontrado.");
}

// Verifica se módulo existe
// NOTA: modulespath.inc.php é justamente quem DEFINE NEXTOOL_PHP_DIR, então precisa ser
// incluído por path relativo (__DIR__), nunca pela própria constante. No GLPI 11 o kernel
// já define a constante no boot, mas no GLPI 10 este arquivo é o entry point puro e a
// constante ainda não existe -> usar NEXTOOL_PHP_DIR aqui daria "Undefined constant" (fatal).
require_once __DIR__ . '/../inc/modulespath.inc.php';
$modulePath = NEXTOOL_MODULES_BASE . '/' . $moduleKey;
$filePath = $modulePath . '/front/' . $filename;

if (!file_exists($filePath)) {
   http_response_code(404);
   die("Recurso não encontrado.");
}

// Verifica extensão do arquivo
$extension = pathinfo($filename, PATHINFO_EXTENSION);
$basename = pathinfo($filename, PATHINFO_FILENAME);

// Arquivos CSS/JS (.css.php, .js.php) - servidos diretamente SEM o HTML do GLPI,
// mas exigem sessão autenticada (mesmo padrão de module_assets.php).
if (preg_match('/\.(css|js)\.php$/', $filename)) {
   require_once GLPI_ROOT . '/inc/includes.php';
   Session::checkLoginUser();

   // Output buffering para isolar o conteúdo emitido pelo arquivo do módulo
   ob_start();
   include($filePath);
   ob_end_flush();
   exit;
}

// Arquivos stateless (webhook.php) - usa whitelist do cache stateless
require_once NEXTOOL_PHP_DIR . '/inc/statelessmodules.inc.php';
$statelessFiles = plugin_nextool_stateless_files();
$isStateless = isset($statelessFiles[$moduleKey]) && in_array($filename, $statelessFiles[$moduleKey], true);

if ($isStateless) {
   // Para arquivos stateless, não inclui includes.php aqui
   // O arquivo já define suas próprias constantes e inclui includes.php
   ob_start();
   include($filePath);
   ob_end_flush();
   exit;
}

// Para arquivos PHP normais, inclui o GLPI normalmente
include('../../../inc/includes.php');
Session::checkLoginUser();

// Declarar variáveis globais do GLPI
global $CFG_GLPI;

// Verifica se é um arquivo PHP válido
if ($extension !== 'php') {
   Html::header('NexTool - Erro', $_SERVER['PHP_SELF'], 'nextools', 'module_' . $moduleKey);
   echo "<div class='alert alert-danger'>" . __('Apenas arquivos PHP são permitidos.', 'nextool') . "</div>";
   Html::footer();
   exit;
}

// Módulo DESABILITADO não serve tela nenhuma (exceto a de configuração declarada em
// getConfigPage(), que o card do catálogo linka por design). O front do módulo só
// checa o bit de perfil (assertCanUse), nunca is_enabled -- este é o único gate.
// Depois do include do core: no GLPI 10 este arquivo é entry point puro e o banco
// só existe a partir daqui.
require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
PluginNextoolModuleManager::sessionModuleGate($moduleKey, $filename, 'html');
require_once NEXTOOL_PHP_DIR . '/inc/permissionmanager.class.php';
PluginNextoolModuleManager::helpdeskAdminSurfaceGate($moduleKey, $filename);

// Carrega o arquivo do módulo
// O arquivo do módulo será executado no contexto atual (variáveis globais já estão disponíveis)
// Cada arquivo do módulo é responsável por suas próprias verificações de permissão e validações
// Falha técnica vira registro no diagnóstico do módulo (PluginNextoolModuleError). A tela de
// erro continua sendo a do GLPI: a exceção é registrada e relançada sem alteração.
require_once NEXTOOL_PHP_DIR . '/inc/moduleerror.class.php';
$nxRequestId = PluginNextoolModuleError::newRequestId();
register_shutdown_function(static function () use ($moduleKey, $filename, $nxRequestId): void {
   PluginNextoolModuleError::recordFatal($moduleKey, $filename, error_get_last(), $nxRequestId);
});
try {
   include($filePath);
} catch (\Throwable $nxException) {
   if (!PluginNextoolModuleError::mustRethrow($nxException)) {
      PluginNextoolModuleError::recordThrowable($moduleKey, $filename, $nxException, $nxRequestId);
   }
   throw $nxException;
}

