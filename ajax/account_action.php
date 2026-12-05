<?php
declare(strict_types=1);
/**
 * NexTool -- Account Action Endpoint (AJAX) -- F3 vínculo de conta.
 *
 * Ações: generate_link_code (pede um código ao ContainerAPI), refresh_status (consulta o vínculo),
 * unlink (desfaz o vínculo). CSRF validado automaticamente pelo GLPI em inc/includes.php.
 *
 * @license GPLv3+
 */

include('../../../inc/includes.php');
require_once NEXTOOL_PHP_DIR . '/inc/ajaxbootstrap.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/permissionmanager.class.php';

PluginNextoolAjaxBootstrap::start([
   'permission_callback' => ['PluginNextoolPermissionManager', 'canManageModules'],
   'errors'              => [
      'forbidden'  => __('Você não tem permissão para gerenciar o NexTool.', 'nextool'),
      'bad_method' => __('Método inválido para esta ação.', 'nextool'),
   ],
]);

require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/distributionclient.class.php';

/** Há ao menos um módulo liberado no catálogo local (mesmo critério do $modulesUnlocked da tela)? */
function plugin_nextool_account_catalog_has_modules(): bool {
   require_once NEXTOOL_PHP_DIR . '/inc/modulecatalog.class.php';
   foreach (PluginNextoolModuleCatalog::all() as $meta) {
      if (!empty($meta['is_available'])) {
         return true;
      }
   }
   return false;
}

$action = isset($_POST['action']) ? trim((string) $_POST['action']) : '';
$allowed = ['generate_link_code', 'refresh_status', 'unlink'];
if (!in_array($action, $allowed, true)) {
   http_response_code(400);
   echo json_encode(['success' => false, 'message' => __('Ação inválida.', 'nextool')]);
   exit;
}

$settings   = PluginNextoolConfig::getDistributionSettings();
$baseUrl    = trim((string) ($settings['base_url'] ?? ''));
$identifier = trim((string) ($settings['client_identifier'] ?? ''));
$secret     = trim((string) ($settings['client_secret'] ?? ''));

// Fluxo vinculo-first: "Gerar codigo" e o gatilho de identificacao. Se o ambiente ainda nao foi
// identificado (install novo), enrola sob demanda (cunha NX2-+segredo) ANTES de gerar o codigo de
// vinculo -- o aceite formal dos termos acontece no PORTAL, no momento do vinculo. So a base_url e
// pre-requisito real. As acoes refresh_status/unlink seguem exigindo ambiente ja identificado.
if ($action === 'generate_link_code' && ($identifier === '' || $secret === '')) {
   // Segredo gravado que não abre (glpicrypt.key trocado): o ambiente já tem identidade. Cunhar outra aqui
   // deixaria a licença presa à antiga (#305).
   if ($identifier !== '' && PluginNextoolConfig::isSecretUnreadable()) {
      http_response_code(409);
      echo json_encode(['success' => false, 'message' => PluginNextoolConfig::unreadableSecretMessage()]);
      exit;
   }
   if ($baseUrl === '') {
      http_response_code(409);
      echo json_encode(['success' => false, 'message' => __('Configure a URL do ContainerAPI antes de vincular a conta.', 'nextool')]);
      exit;
   }
   $prov = PluginNextoolDistributionClient::enrollAndPersist($baseUrl);
   if (empty($prov['success'])) {
      http_response_code(502);
      echo json_encode(['success' => false, 'message' => $prov['message'] ?? __('Não foi possível identificar o ambiente. Tente novamente em instantes.', 'nextool')]);
      exit;
   }
   // Identidade cunhada -> marca o ambiente como ativado (para a UI nao pedir ativacao de novo).
   // NAO sincronizamos a licenca aqui: validateLicense(force_refresh) e a chamada mais cara do fluxo
   // e NAO e pre-requisito para emitir o link-code. Encadea-la entre o enroll e o requestLinkCode
   // tornava a 1a instalacao lenta/fragil (enroll + validate + link-code numa unica requisicao) --
   // o reload "resolvia" justamente por pular este bloco inteiro. O catalogo/licenca sincroniza no
   // refresh_status que confirma o vinculo (ver abaixo) ou no botao Sincronizar.
   // O aceite FORMAL dos termos e registrado no PORTAL.
   require_once NEXTOOL_PHP_DIR . '/inc/licenseconfig.class.php';
   PluginNextoolLicenseConfig::resetCache(['policies_accepted_at' => date('Y-m-d H:i:s')]);
   $settings   = PluginNextoolConfig::getDistributionSettings();
   $identifier = trim((string) ($settings['client_identifier'] ?? ''));
   $secret     = trim((string) ($settings['client_secret'] ?? ''));
}

// Ambiente cru: refresh_status NAO e erro -- so ainda nao ha vinculo. Responde "nao vinculado"
// para o modal abrir limpo (com o botao "Gerar codigo" disponivel, que e quem dispara o enroll).
if ($action === 'refresh_status' && ($identifier === '' || $secret === '')) {
   echo json_encode(['success' => true, 'linked' => false, 'environment_id' => '']);
   exit;
}

if ($baseUrl === '' || $identifier === '' || $secret === '') {
   http_response_code(409);
   echo json_encode([
      'success' => false,
      'message' => __('Ambiente ainda não identificado. Tente vincular a conta novamente.', 'nextool'),
   ]);
   exit;
}

// Backoff de auth (#243): o polling automático do modal (refresh_status) respeita a
// janela de supressão -- responde 200 com suppressed=true em vez do antigo 502 em loop
// (o JS para/desacelera ao ver o sinal). Ações explícitas (generate_link_code, unlink)
// furam a supressão por decisão do owner (o resultado delas realimenta o backoff).
require_once NEXTOOL_PHP_DIR . '/inc/commbackoff.class.php';
if ($action === 'refresh_status' && ($supp = PluginNextoolCommBackoff::shouldSuppress()) !== null) {
   echo json_encode([
      'success'    => false,
      'suppressed' => true,
      'retry_in'   => (int) $supp['retry_in'],
      'message'    => ($supp['kind'] ?? 'auth') === 'network'
         ? __('Comunicação com o servidor pausada após falhas de conexão. Aguardando janela de nova tentativa.', 'nextool')
         : __('Comunicação com o servidor pausada após falhas de autenticação. Aguardando janela de nova tentativa.', 'nextool'),
   ]);
   exit;
}

$client = new PluginNextoolDistributionClient($baseUrl, $identifier, $secret);

// Auto-cura no vínculo (#241): num 401 code=environment_not_provisioned (secret local stale,
// ex.: pós-reset de provisionamento) o servidor NÃO tem secret para este identifier -- a
// requisição assinada nunca vai passar. Dispara a MESMA auto-cura da 6.7.0 (re-bootstrap,
// possivelmente com identidade nova por re-enroll) e repete a chamada UMA vez com o par
// curado. Guard estrito: só esse code (nunca signature_mismatch, que exige suporte).
$callSigned = function (callable $call) use ($baseUrl, &$client, &$identifier, &$secret) {
   try {
      return $call($client);
   } catch (PluginNextoolDistributionException $e) {
      if ($e->getErrorCode() !== 'environment_not_provisioned') {
         throw $e;
      }
      require_once NEXTOOL_PHP_DIR . '/inc/licensevalidator.class.php';
      $healed = PluginNextoolLicenseValidator::healStaleSecret($baseUrl, $identifier);
      if ($healed === null) {
         throw $e;
      }
      // Identifier/secret são imutáveis no construtor: reinstancia com o par curado.
      // $identifier atualizado também corrige o environment_id devolvido ao JS abaixo.
      $identifier = $healed['identifier'];
      $secret     = $healed['secret'];
      $client     = new PluginNextoolDistributionClient($baseUrl, $identifier, $secret);
      return $call($client);
   }
};

try {
   switch ($action) {
      case 'generate_link_code':
         $data = $callSigned(static fn(PluginNextoolDistributionClient $c) => $c->requestLinkCode());
         echo json_encode([
            'success'         => true,
            'link_code'       => $data['link_code'] ?? '',
            'expires_in'      => (int) ($data['expires_in'] ?? 600),
            'portal_link_url' => $data['portal_link_url'] ?? '',
            'environment_id'  => $identifier,
         ]);
         break;

      case 'refresh_status':
         $data = $callSigned(static fn(PluginNextoolDistributionClient $c) => $c->getLinkStatus());
         $isLinked = (bool) ($data['linked'] ?? false);
         $previousLinkState = Config::getConfigurationValues('plugin:nextool_account_link');
         $wasLinked = ($previousLinkState['linked'] ?? '0') === '1';
         // Atualiza o estado persistido (cards FREE + rótulo do hero) já no refresh, sem esperar o
         // próximo /validate. Vinculado => link_required=0 (download FREE liberado de imediato).
         $persist = ['linked' => $isLinked ? '1' : '0', 'email' => (string) ($data['portal_email'] ?? '')];
         if ($isLinked) { $persist['link_required'] = '0'; }
         // GLPI 10: portal_email vem do servidor e o Config não escapa (apóstrofo no e-mail = gravação perdida);
         // os valores já gravados também são relidos crus e regravados aqui.
         Config::setConfigurationValues('plugin:nextool_account_link', PluginNextoolDbCompat::row(array_merge(
            $previousLinkState, $persist
         )));
         // Vínculo recém-confirmado (ou vinculado com o catálogo ainda vazio): sincroniza o catálogo
         // AQUI, uma vez, para o "Recarregar agora" do modal já mostrar os módulos. No fluxo
         // vínculo-first o generate_link_code não sincroniza (enroll + validate + link-code numa
         // requisição só deixava a 1ª instalação lenta), e sem isto a lista ficava vazia até o
         // primeiro clique em Sincronizar. Falha aqui não desfaz o vínculo: o Sincronizar resolve.
         $catalogSynced = null;
         if ($isLinked && (!$wasLinked || !plugin_nextool_account_catalog_has_modules())) {
            $catalogSynced = false;
            try {
               require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
               require_once NEXTOOL_PHP_DIR . '/inc/licenseconfig.class.php';
               require_once NEXTOOL_PHP_DIR . '/inc/licensevalidator.class.php';
               $manager = PluginNextoolModuleManager::getInstance();
               $manager->clearCache();
               $manager->refreshModules();
               PluginNextoolLicenseConfig::resetCache();
               $syncResult = PluginNextoolLicenseValidator::validateLicense([
                  'force_refresh' => true,
                  'context'       => [
                     'origin'            => 'account_link',
                     'requested_modules' => ['catalog_bootstrap'],
                  ],
               ]);
               $catalogSynced = !empty($syncResult['valid']) || plugin_nextool_account_catalog_has_modules();
            } catch (Throwable $syncError) {
               $catalogSynced = false;
            }
         }
         echo json_encode([
            'success'        => true,
            'linked'         => $isLinked,
            'catalog_synced' => $catalogSynced,
            'portal_email'   => $data['portal_email'] ?? null,
            'linked_at'      => $data['linked_at'] ?? null,
            'environment_id' => $identifier,
         ]);
         break;

      case 'unlink':
         $callSigned(static fn(PluginNextoolDistributionClient $c) => $c->unlinkAccount());
         Config::setConfigurationValues('plugin:nextool_account_link', PluginNextoolDbCompat::row(array_merge(
            Config::getConfigurationValues('plugin:nextool_account_link'),
            ['linked' => '0', 'email' => '']
         )));
         echo json_encode(['success' => true, 'message' => __('Conta desvinculada.', 'nextool')]);
         break;
   }
} catch (Throwable $e) {
   http_response_code(502);
   echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
exit;
