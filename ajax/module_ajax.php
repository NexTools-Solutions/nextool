<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Module AJAX Router
 * -------------------------------------------------------------------------
 * Roteador genérico para arquivos AJAX dos módulos do NexTool Solutions.
 * 
 * Este arquivo roteia requisições AJAX para arquivos dentro de
 * modules/[nome]/ajax/ e soluciona o problema de roteamento do Symfony
 * no GLPI 11, que intercepta URLs diretas para esses arquivos.
 * 
 * Uso: 
 * - AJAX: /plugins/nextool/ajax/module_ajax.php?module=[module_key]&file=[arquivo].php
 * -------------------------------------------------------------------------
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @copyright 2025 Richard Loureiro
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://linkedin.com/in/richard-ti
 * -------------------------------------------------------------------------
 */

// Define GLPI_ROOT (plugin pode estar em plugins/nextool/ ou files/_plugins/nextool/)
if (!defined('GLPI_ROOT')) {
   $candidate = dirname(__FILE__, 4);
   if (!@file_exists($candidate . '/inc/includes.php')) {
      $candidate = dirname(__FILE__, 5);
   }
   define('GLPI_ROOT', $candidate);
}

// Bootstrap do GLPI: no GLPI 11 o kernel já bootou antes de servir este arquivo
// (o guard vira no-op); no GLPI 10 o arquivo chega SEM o core carregado -- sem
// este include, __()/Session dão fatal e TODO AJAX de módulo responde 500 no
// major 10 (regressão de refatoração pega pela bateria nextool-e2e --glpi 10,
// 2026-08-16; os demais entry points de ajax/ têm o include incondicional).
if (!function_exists('__')) {
   include GLPI_ROOT . '/inc/includes.php';
}

require_once dirname(__DIR__) . '/inc/modulespath.inc.php';

// Query primeiro; depois a URL original (rewrite que perde $_GET). PATH_INFO não é lido.
require_once NEXTOOL_PHP_DIR . '/inc/ajaxroute.inc.php';
$nxAjaxRoute = plugin_nextool_ajax_route($_SERVER, $_GET);
require_once NEXTOOL_PHP_DIR . '/inc/modulekey.inc.php';
$moduleKey = plugin_nextool_module_key($nxAjaxRoute['module']); // fora da regra = ausente (#310)
$filename = $nxAjaxRoute['file'];

// Falha técnica do roteador: grava (com limite, ver PluginNextoolModuleError) e marca a
// resposta com X-NexTool-Error, que é o ÚNICO sinal que o aviso do navegador observa.
// Roda antes da sessão de propósito: o defeito de servidor (ex.: PATH_INFO do nginx em
// 28/10/2026) acontece justamente aqui.
require_once NEXTOOL_PHP_DIR . '/inc/moduleerror.class.php';
$nxRouterFailure = static function (string $module, string $file, int $code, string $reason): void {
   // Sem sessão válida (robô, URL inventada): cota própria e só "rota_ausente" é gravada.
   PluginNextoolModuleError::record($module, PluginNextoolModuleError::KIND_ROUTER, $code, $reason, ['file' => $file],
      !PluginNextoolModuleError::hasValidSession());
   PluginNextoolModuleError::sendHeader(PluginNextoolModuleError::KIND_ROUTER, $module);
};

if (empty($moduleKey) || empty($filename)) {
   $nxRouterFailure('', '', 400, 'rota_ausente');
   http_response_code(400);
   header('Content-Type: application/json; charset=UTF-8');
   echo json_encode([
      'error' => true,
      'title' => __('Parâmetros inválidos', 'nextool'),
      'message' => __('Módulo e arquivo são obrigatórios. Use: module_ajax.php/[module]/[file] ou module_ajax.php?module=[nome]&file=[arquivo]', 'nextool')
   ]);
   exit;
}

$filename = basename($filename); // Remove caminhos

// Bloqueia parciais de include (*.inc.php): são fragmentos require_once'd por handlers
// reais (ex.: aiassist.chat.boot.inc.php), nunca endpoints próprios. Servi-los pelo
// roteador executaria lógica de boot fora de contexto e furaria o gate de permissão.
if (preg_match('/\.inc\.php$/', $filename)) {
   $nxRouterFailure($moduleKey, $filename, 404, 'parcial_bloqueado');
   http_response_code(404);
   header('Content-Type: application/json; charset=UTF-8');
   echo json_encode([
      'error'   => true,
      'title'   => __('Item não encontrado', 'nextool'),
      'message' => __('Recurso não encontrado.', 'nextool'),
   ]);
   exit;
}

$modulePath = NEXTOOL_MODULES_BASE . '/' . $moduleKey;
$filePath = $modulePath . '/ajax/' . $filename;

if (!file_exists($filePath)) {
   // O nome vem da URL (pode ser anônimo): sem caractere de controle, senão forja linha de log.
   error_log('[NEXTOOL] module_ajax: file not found – ' . preg_replace('/[^A-Za-z0-9_.\/-]/', '?', $moduleKey . '/' . $filename));
   $nxRouterFailure($moduleKey, $filename, 404, 'arquivo_inexistente');
   http_response_code(404);
   header('Content-Type: application/json; charset=UTF-8');
   echo json_encode([
      'error' => true,
      'title' => __('Item não encontrado', 'nextool'),
      'message' => __('Recurso não encontrado.', 'nextool'),
   ]);
   exit;
}

// Verifica extensão do arquivo (apenas PHP)
$extension = pathinfo($filename, PATHINFO_EXTENSION);
if ($extension !== 'php') {
   $nxRouterFailure($moduleKey, $filename, 400, 'tipo_invalido');
   http_response_code(400);
   header('Content-Type: application/json; charset=UTF-8');
   echo json_encode([
      'error' => true,
      'title' => __('Tipo inválido', 'nextool'),
      'message' => __('Apenas arquivos PHP são permitidos', 'nextool')
   ]);
   exit;
}

// Verifica se o arquivo é stateless (não requer sessão/login) via whitelist explícita
require_once NEXTOOL_PHP_DIR . '/inc/statelessmodules.inc.php';
$statelessFiles = plugin_nextool_stateless_files();
$isStateless = isset($statelessFiles[$moduleKey])
   && in_array($filename, $statelessFiles[$moduleKey], true);

if ($isStateless) {
   // Para arquivos stateless, não inclui includes.php aqui; o arquivo inclui includes.php
   // GLPI_ROOT já foi definido no topo (com suporte a plugin em plugins/ ou files/_plugins/)
   ob_start();
   include($filePath);
   ob_end_flush();
   exit;
}

// GLPI 11 (Symfony): sessão e autoloader já carregados pelo Kernel.
// includes.php é stub no GLPI 11, mas mantemos para compatibilidade.
require_once GLPI_ROOT . '/inc/includes.php';

// Quando /ajax/module_ajax.php é registrado como stateless no SessionManager
// (necessário para permitir webhooks POST sem CSRF), o Kernel do GLPI 11:
//   1) Desabilita cookies (session.use_cookies=0)
//   2) NÃO chama session_start() (apenas Session::initVars para defaults)
// Resultado: session_status() = PHP_SESSION_NONE e session_id() = '' (vazio).
//
// Para endpoints autenticados (não-stateless), precisamos restaurar a sessão
// real do usuário: ler o session ID do cookie, setar via session_id() e chamar
// session_start() para carregar os dados da sessão do filesystem.
require_once NEXTOOL_PHP_DIR . '/inc/ajaxsessionguard.inc.php';

// GLPI 10 (bootstrap legado): o includes.php acima JÁ iniciou a sessão real do
// usuário -- o problema que a restauração abaixo resolve (kernel stateless do
// G11: cookies off, sessão não iniciada) não existe lá. "Restaurar de novo"
// abortaria a sessão viva e o strict-mode cunharia outra vazia (Set-Cookie novo,
// resposta 200 vazia -- pego pela bateria nextool-e2e --glpi 10, 2026-08-16).
$nxSessionJaViva = (session_status() === PHP_SESSION_ACTIVE)
   && (Session::getLoginUserID() !== false);

$sessName = session_name();
$sessId   = $_COOKIE[$sessName] ?? null;

if (!$nxSessionJaViva) {

// O ID vem de cookie, ou seja, é input do usuário. Restringir ao alfabeto de
// session id impede path traversal no is_file() do guard e lixo no session_id().
if (!is_string($sessId) || preg_match('/^[A-Za-z0-9,\-]{1,128}$/', $sessId) !== 1) {
   // Sem cookie (bot, crawler, healthcheck, link colado) ou cookie malformado.
   // O comportamento anterior era session_start() sem ID: cunhava uma sessão
   // vazia E devolvia Set-Cookie, fabricando um sess_ de 0 byte por request
   // anônimo. Endpoint autenticado não tem caso de uso para isso.
   plugin_nextool_ajax_session_expired();
}

// Rede de segurança para a corrida com o GC e para save_handler != files, onde
// o guard abaixo não sabe responder. Em modo estrito o PHP recusa um ID
// inexistente e gera outro - divergência que detectamos logo depois.
@ini_set('session.use_strict_mode', '1');

// Só restaura se a sessão REALMENTE existir no storage. Esta é a única camada
// que impede o Set-Cookie de ser emitido, porque quem o emite é o próprio
// session_start(). Sem ela, um ID já coletado pelo GC vira sessão nova vazia ->
// checkLoginUser estoura -> Session::destroy() do core -> sess_ de 0 byte com
// mtime fresco que o polling renova a cada 15/30s e o GC nunca coleta ->
// 401 travado até o reload (incidente 2026-08).
if (!plugin_nextool_session_exists($sessId)) {
   plugin_nextool_ajax_session_expired();
}

if (session_status() === PHP_SESSION_ACTIVE) {
   session_abort();
}
// use_cookies=1 no caminho feliz: com session.cookie_lifetime > 0, é o reenvio
// do cookie a cada request que mantém o cookie deslizante. Nos caminhos de erro
// o guard força 0 + header_remove.
@ini_set('session.use_cookies', '1');
session_id($sessId);
session_start();

// Corrida: o GC pode ter apagado o arquivo entre o is_file() e o start. Com
// use_strict_mode=1 o PHP rejeita o ID e gera outro. session_abort() encerra SEM
// gravar (nenhum arquivo nasce) e o header_remove tira o Set-Cookie do ID novo,
// que sobrescreveria o cookie bom no browser.
if (session_id() !== $sessId) {
   session_abort();
   if (!headers_sent()) {
      header_remove('Set-Cookie');
   }
   plugin_nextool_ajax_session_expired();
}

}  // fim do if (!$nxSessionJaViva) -- restauração só no caminho stateless (G11)

// Tratar a expiração AQUI, não deixar subir. Se a SessionExpiredException chega
// ao AccessErrorListener do core, ele chama Session::destroy(), que ZERA o
// arquivo mantendo a sessão ativa - o mesmo zumbi de 0 byte auto-renovado.
// session_abort() deixa o arquivo intacto (mtime não avança) e o GC o coleta na
// hora certa. AccessDeniedHttpException NÃO é capturada: 403 é a resposta certa
// e o core não destrói a sessão nela.
try {
   Session::checkLoginUser();
} catch (\Glpi\Exception\SessionExpiredException $e) {
   session_abort();
   if (!headers_sent()) {
      header_remove('Set-Cookie');
   }
   plugin_nextool_ajax_session_expired();
}

// RENOVAÇÃO DA SESSÃO. Numa request normal o Kernel chama Session::start(), que
// é session_start() + Session::initVars() - e o initVars reescreve
// glpi_currenttime em TODA request. Neste path stateless o initVars roda num
// $_SESSION vazio (SessionStart.php) e é DESCARTADO pelo session_start() acima.
// Sem esta linha o payload gravado é idêntico ao lido, o session.lazy_write=On
// PULA a gravação, o mtime do sess_ nunca avança e o GC mata a sessão de quem
// só deixa a aba aberta pollando.
// Custo de lock: ZERO. É atribuição em memória; a gravação sai no
// session_write_close() logo abaixo, que já existia. E vem DEPOIS do
// checkLoginUser de propósito: renovar antes de validar daria mtime fresco a uma
// sessão inválida, que é exatamente o zumbi que este bloco existe para matar.
// Session::initVars() SÓ EXISTE no GLPI 11 -- no 10 o includes.php do bootstrap
// legado já renovou glpi_currenttime no boot (fatal silencioso sem o guard;
// pego pela bateria nextool-e2e --glpi 10, 2026-08-16).
if (method_exists('Session', 'initVars')) {
   Session::initVars();
}

// IDIOMA DO USUÁRIO. Neste path stateless o Kernel carregou os dicionários (core,
// base e módulos) ANTES da restauração acima, sem sessão: valeu o idioma padrão do
// GLPI. Sem recarregar, todo texto devolvido pelos handlers dos módulos sai nesse
// idioma padrão, qualquer que seja o do usuário (sino do smartnotify em pt_BR para
// quem usa fr_FR). Session::loadLanguage() cria um $TRANSLATE novo e só repõe os
// plugins pelo caminho padrão; a base (fallback de variante) e os domínios
// nextool_<modulo> são registrados de novo logo em seguida. No GLPI 10 a sessão já
// vem viva do bootstrap e o idioma coincide: nada a fazer.
global $TRANSLATE;
$nxSessionLang = (string) ($_SESSION['glpilanguage'] ?? '');
if ($nxSessionLang !== '' && isset($TRANSLATE) && $TRANSLATE->getLocale() !== $nxSessionLang) {
   Session::loadLanguage();
   plugin_nextool_load_base_lang();
   foreach (PluginNextoolModuleManager::getInstance()->getActiveModules() as $nxLoadedModule) {
      $nxLoadedModule->loadModuleLang();
   }
}

// Reaplica CSRF para endpoints autenticados.
// (O CheckCsrfListener é bypassado quando o path é stateless.)
$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$bodylessMethods = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];
if (!in_array($method, $bodylessMethods, true)) {
   $isXhr = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
      && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

   if (PluginNextoolCompat::csrfTokenless()) {
      // GLPI 12: não há token (Session::checkCSRF virou no-op) e o core valida pelos cabeçalhos
      // Sec-Fetch-Site/Origin -- mas pula este caminho por ser stateless. Mesma regra, aqui.
      PluginNextoolCompat::assertRequestSafeFromCsrf();
   } elseif ($isXhr) {
      // Para AJAX, prioriza header (padrão GLPI 11), mas aceita fallback do body.
      $csrfToken = (string) ($_SERVER['HTTP_X_GLPI_CSRF_TOKEN'] ?? ($_POST['_glpi_csrf_token'] ?? ''));
      Session::checkCSRF(['_glpi_csrf_token' => $csrfToken], true);
   } else {
      Session::checkCSRF($_POST);
   }
}

// Libera o lock de sessão para requests de LEITURA (GET/HEAD) antes de incluir
// o handler. Endpoints de polling (contracthours get_status a cada 15s,
// smartnotify notifications a cada 30s, aiassist chat poll) seguravam o lock
// exclusivo do PHP durante todo o processamento, serializando os demais
// requests autenticados da mesma sessão (mesmo fix do module_assets.php).
// $_SESSION continua legível após o write_close. Handlers que ESCREVEM sessão
// (rotação de token CSRF, mensagens) são todos POST - auditado em 2026-06-09:
// accessmatrix/aiassist.action/geolocation.action exigem POST; o único GET que
// escrevia (contracthours timer.php get_status) foi corrigido para só
// rotacionar token em POST.
//
// RETROCOMPAT (incidente portfolio 2026-06-11): MÓDULOS ANTIGOS (ex.:
// contracthours <3.4.6) rotacionam token CSRF também em GET. Com a sessão já
// fechada, o token novo ia pro JSON mas NÃO persistia - o JS do módulo trocava
// o token global da página por esse token-fantasma e TODO POST seguinte (de
// qualquer tela) virava 403 "A ação que você requisitou não é permitida".
// Defesa: snapshot dos tokens antes do write_close + shutdown function (roda
// mesmo se o handler der exit) que detecta tokens novos em $_SESSION (memória)
// e os re-persiste reabrindo a sessão silenciosamente. Plugin novo + módulo
// velho deixa de ser uma combinação quebrada.
if (in_array($method, ['GET', 'HEAD'], true) && session_status() === PHP_SESSION_ACTIVE) {
   $nxPreCloseTokens = $_SESSION['glpicsrftokens'] ?? [];
   register_shutdown_function(static function () use ($nxPreCloseTokens, $sessId): void {
      $memTokens = $_SESSION['glpicsrftokens'] ?? [];
      if (!is_array($memTokens)) {
         return;
      }
      $newTokens = array_diff_key($memTokens, is_array($nxPreCloseTokens) ? $nxPreCloseTokens : []);
      if ($newTokens === []) {
         return; // caminho comum (handler não gerou token) - custo zero
      }
      if (session_id() === '' || session_status() === PHP_SESSION_ACTIVE) {
         return; // sem sessão para reabrir, ou já reaberta por outrem
      }
      // Reabre a MESMA sessão sem emitir headers (output já foi enviado):
      // cookie já existe no browser e o cache limiter não pode reenviar nada.
      @ini_set('session.use_cookies', '0');
      @session_cache_limiter('');
      if (!@session_start()) {
         return;
      }
      // Com use_strict_mode=1, um GC entre o write_close e o shutdown faria o
      // PHP regenerar o ID aqui - e re-persistiríamos tokens numa sessão que não
      // é a do usuário. Abortar deixa o storage intocado.
      if (session_id() !== $sessId) {
         session_abort();
         return;
      }
      $diskTokens = $_SESSION['glpicsrftokens'] ?? [];
      $_SESSION['glpicsrftokens'] = (is_array($diskTokens) ? $diskTokens : []) + $newTokens;
      session_write_close();
   });
   session_write_close();
}

// Módulo DESABILITADO não atende AJAX autenticado (403 JSON). O ramo stateless acima
// fica sem gate aqui -- roda antes do boot, sem banco -- e cada webhook chama
// statelessModuleGate() depois de validar o segredo.
require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
PluginNextoolModuleManager::sessionModuleGate($moduleKey, $filename, 'json');

// Carrega o arquivo do módulo.
// Falha técnica do arquivo vira registro (PluginNextoolModuleError) + cabeçalho X-NexTool-Error.
// Exceção HTTP, redirect e sessão expirada SOBEM intactas: são a resposta certa (403, 302...).
// Só este include autenticado é protegido; o ramo stateless acima (webhook anônimo) não grava.
$nxRequestId = PluginNextoolModuleError::newRequestId();
$nxObLevel = ob_get_level();
register_shutdown_function(static function () use ($moduleKey, $filename, $nxRequestId): void {
   // Só fatal cujo arquivo é do módulo (o do core/kernel depois do include não conta).
   if (PluginNextoolModuleError::recordFatal($moduleKey, $filename, error_get_last(), $nxRequestId)) {
      PluginNextoolModuleError::sendHeader(PluginNextoolModuleError::KIND_FATAL, $moduleKey, $nxRequestId);
   }
});
try {
   include($filePath);
} catch (\Throwable $nxException) {
   if (PluginNextoolModuleError::mustRethrow($nxException)) {
      throw $nxException;
   }
   PluginNextoolModuleError::logToCore($nxException);
   PluginNextoolModuleError::recordThrowable($moduleKey, $filename, $nxException, $nxRequestId);
   // Descarta o que o arquivo do módulo já tinha impresso (só os buffers abertos por ele).
   while (ob_get_level() > $nxObLevel) {
      @ob_end_clean();
   }
   // No G11 o arquivo roda dentro do buffer do LegacyFileLoadController (nível $nxObLevel):
   // a saída parcial do módulo fica nele e o JSON sairia colado depois. O roteador não
   // imprime nada antes do include, então limpar este nível só tira o que o módulo escreveu.
   if ($nxObLevel > 0 && ob_get_level() === $nxObLevel) {
      @ob_clean();
   }
   if (!headers_sent()) {
      PluginNextoolModuleError::sendHeader(PluginNextoolModuleError::KIND_EXCEPTION, $moduleKey, $nxRequestId);
      http_response_code(500);
      header('Content-Type: application/json; charset=UTF-8');
   }
   echo json_encode([
      'error'      => true,
      'success'    => false,
      'title'      => __('Erro interno', 'nextool'),
      'message'    => __('Não foi possível concluir a operação.', 'nextool'),
      'request_id' => $nxRequestId,
   ]);
   exit;
}
