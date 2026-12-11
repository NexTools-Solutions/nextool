<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Core Update Endpoint (AJAX)
 * -------------------------------------------------------------------------
 * Ações internas do self-updater do core.
 * -------------------------------------------------------------------------
 */

include('../../../inc/includes.php');

header('Content-Type: application/json; charset=UTF-8');

Session::checkLoginUser();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
   http_response_code(405);
   echo json_encode([
      'success' => false,
      'message' => __('Método inválido para atualização de core.', 'nextool'),
   ]);
   exit;
}

require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/permissionmanager.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/coreupdater.class.php';

$action = isset($_POST['action']) ? trim((string)$_POST['action']) : '';
$channel = isset($_POST['channel']) ? trim((string)$_POST['channel']) : 'stable';

PluginNextoolConfig::debugLog(sprintf(
   "[DEBUG] [CoreUpdate] Requisição recebida: action=%s channel=%s user_id=%s\n",
   $action,
   $channel,
   class_exists('Session') ? (string)Session::getLoginUserID() : 'n/a'
));

$readActions = ['check', 'preflight', 'list_backups'];
$writeActions = ['prepare', 'apply', 'cancel_staging', 'restore'];
$allActions = array_merge($readActions, $writeActions);

if (!in_array($action, $allActions, true)) {
   PluginNextoolConfig::debugLog(sprintf("[DEBUG] [CoreUpdate] Ação inválida rejeitada: %s\n", $action));
   http_response_code(400);
   echo json_encode([
      'success' => false,
      'message' => __('Ação de core update inválida.', 'nextool'),
   ]);
   exit;
}

// Autorização POR BIT do direito base (PERMISSIONS.md § 2.1): consultar exige "Ver versão" (ou
// "Aplicar atualização", cujo fluxo começa pela consulta); preparar, aplicar, cancelar e restaurar
// exigem "Aplicar atualização". Até a 6.59.0 qualquer bit base consultava e qualquer um de
// "Sincronizar licença"/"Aceitar políticas"/"Aplicar atualização" aplicava e restaurava. A recusa
// é JSON 403 (o `deny()` do PermissionManager redireciona, o que não serve a um endpoint JSON).
$allowed = in_array($action, $readActions, true)
   ? PluginNextoolPermissionManager::canViewCoreVersion()
   : PluginNextoolPermissionManager::canApplyCoreUpdate();
if (!$allowed) {
   PluginNextoolConfig::debugLog(sprintf("[DEBUG] [CoreUpdate] Ação negada por permissão: %s\n", $action));
   http_response_code(403);
   echo json_encode([
      'success' => false,
      'message' => __('Você não tem permissão para esta ação do NexTool.', 'nextool'),
   ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
   exit;
}

$updater = new PluginNextoolCoreUpdater();
PluginNextoolConfig::debugLog(sprintf("[DEBUG] [CoreUpdate] Iniciando execução da ação: %s\n", $action));

try {
   $result = null;

   switch ($action) {
      case 'check':
         $result = $updater->check($channel, 'manual');
         break;

      case 'preflight':
         $check = $updater->check($channel, 'manual_preflight');
         $manifest = null;
         if (!empty($check['success']) && isset($check['data']['manifest']) && is_array($check['data']['manifest'])) {
            $manifest = $check['data']['manifest'];
         }
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[DEBUG] [CoreUpdate] preflight: check_success=%s manifest=%s\n",
            !empty($check['success']) ? 'true' : 'false',
            $manifest !== null && isset($manifest['version']) ? $manifest['version'] : 'null'
         ));

         // Sem manifesto, o relatório mostra o motivo real (#285): requisito não atendido, nenhuma
         // versão nova ou falha de comunicação.
         $unavailableMessage = '';
         if ($manifest === null) {
            if (!empty($check['data']['blocked']) && is_array($check['data']['blocked'])) {
               $unavailableMessage = PluginNextoolCoreUpdater::describeBlocked($check['data']['blocked']);
            } elseif (!empty($check['success'])) {
               $unavailableMessage = __('Nenhuma versão nova do NexTool disponível para este ambiente.', 'nextool');
            } else {
               $unavailableMessage = (string)($check['message'] ?? '');
            }
         }
         $result = $updater->preflight($manifest, 'preflight', ['manifest_unavailable_message' => $unavailableMessage]);
         $result = [
            'success' => !empty($result['ok']),
            'message' => $result['message'] ?? __('Preflight concluído.', 'nextool'),
            'data' => [
               'preflight' => $result,
               'check' => $check,
            ],
         ];
         break;

      case 'prepare':
         $result = $updater->prepare($channel, 'manual');
         break;

      case 'apply':
         $result = $updater->apply('manual');
         break;

      case 'cancel_staging':
         $result = $updater->cancelStaging('manual');
         break;

      case 'list_backups':
         $result = $updater->listBackups();
         break;

      case 'restore':
         $backupId = isset($_POST['backup_id']) ? trim((string)$_POST['backup_id']) : '';
         if ($backupId === '') {
            $result = [
               'success' => false,
               'message' => __('Identificador de backup não informado.', 'nextool'),
            ];
         } else {
            $result = $updater->restore($backupId, 'manual');
         }
         break;
   }

   if (!is_array($result)) {
      PluginNextoolConfig::debugLog("[DEBUG] [CoreUpdate] Resultado inválido (não é array) retornado pelo updater.\n");
      throw new RuntimeException('Resultado inválido do updater.');
   }

   $httpStatus = 200;
   Toolbox::logInFile('plugin_nextool', sprintf(
      "[DEBUG] [CoreUpdate] Ação %s concluída: success=%s http=%d message=%s\n",
      $action,
      !empty($result['success']) ? 'true' : 'false',
      $httpStatus,
      isset($result['message']) ? substr((string)$result['message'], 0, 120) : 'n/a'
   ));
   if (!empty($result['data']) && is_array($result['data'])) {
      Toolbox::logInFile('plugin_nextool', sprintf(
         "[DEBUG] [CoreUpdate] data keys: %s\n",
         implode(', ', array_keys($result['data']))
      ));
   }
   http_response_code($httpStatus);
   echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
   Toolbox::logInFile('plugin_nextool', sprintf('Core updater error [%s]: %s', $action, $e->getMessage()) . "\n");
   http_response_code(500);
   echo json_encode([
      'success' => false,
      'message' => __('Erro interno. Consulte os logs.', 'nextool'),
   ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

exit;
