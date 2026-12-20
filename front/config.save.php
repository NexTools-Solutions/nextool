<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Config Save
 * -------------------------------------------------------------------------
 * Processa POST do formulário de configuração: salvar opções, validar licença,
 * regenerar HMAC, aceitar políticas. Requer sessão e CSRF.
 * -------------------------------------------------------------------------
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @copyright 2025 Richard Loureiro
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://linkedin.com/in/richard-ti
 * -------------------------------------------------------------------------
 */

include ('../../../inc/includes.php');

// Todas as ações daqui escrevem; a permissão é conferida abaixo, por ação, pelo bit do direito
// base que a nomeia (ou pelo super-direito, nas ações sem bit próprio).
Session::checkLoginUser();

/**
 * Redireciona para a aba do Nextool quando o forcetab vier no POST.
 * Mantém fallback para Html::back() em fluxos legados.
 */
function plugin_nextool_redirect_after_action(): void
{
   $forcetab = trim((string) ($_POST['forcetab'] ?? ''));
   if ($forcetab !== '' && preg_match('/^PluginNextoolMainConfig\$\d+$/', $forcetab) === 1) {
      Html::redirect(
         PluginNextoolCompat::webDir()
         . '/front/nextoolconfig.form.php?id=1&forcetab='
         . rawurlencode($forcetab)
      );
      return;
   }

   Html::back();
}

// CSRF no GLPI 10 e 11:
// O core valida automaticamente no `inc/includes.php` para qualquer POST.

// Inclui classes adicionais
require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/licenseconfig.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/licensevalidator.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/configaudit.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/distributionclient.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/permissionmanager.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/coreupdater.class.php';

// UUID v4 para correlacionar todos os eventos desta ação no ContainerAPI
$GLOBALS['nextool_request_group_id'] = PluginNextoolConfig::generateRequestGroupId();

/**
 * Realiza bootstrap automático do segredo HMAC quando necessário.
 *
 * @param array<string, mixed> $distributionSettings
 * @return array{
 *   attempted: bool,
 *   success: bool,
 *   reused_secret: bool,
 *   settings: array<string, mixed>,
 *   client_identifier: string
 * }
 */
function plugin_nextool_bootstrap_hmac_if_needed(array $distributionSettings, bool $logAudit = false): array
{
   $baseUrl = trim((string) ($distributionSettings['base_url'] ?? ''));
   $clientIdentifier = trim((string) ($distributionSettings['client_identifier'] ?? ''));

   // F1a -- enroll server-issued: install NOVO (sem identidade) + ContainerAPI configurado ->
   // o servidor CUNHA o environment_id único (mata a colisão localhost, garante unicidade por GLPI).
   // Sem fallback local: se o enroll falhar, o ambiente segue sem identidade (degrada para FREE) e
   // re-tenta no próximo save. Ambientes legados (identifier já presente) NÃO passam por aqui.
   if ($baseUrl !== '' && $clientIdentifier === '') {
      $enroll = PluginNextoolDistributionClient::enrollEnvironment($baseUrl);
      if ($enroll['environment_id'] === null || $enroll['client_secret'] === null) {
         return [
            'attempted'         => true,
            'success'           => false,
            'reused_secret'     => false,
            'reenrolled'        => false,
            'settings'          => $distributionSettings,
            'client_identifier' => '',
            'error'             => $enroll['error'],
            'error_message'     => $enroll['message'],
            'http_code'         => $enroll['http_code'],
            'retry_after'       => $enroll['retry_after'],
         ];
      }

      $clientIdentifier = $enroll['environment_id'];
      // Persiste a identidade cunhada: main_configs + context distribution + provisioning resiliente.
      PluginNextoolConfig::setClientIdentifier($clientIdentifier);
      $distributionSettings['client_identifier'] = $clientIdentifier;
      // O segredo mora só no provisionamento, cifrado (#305).
      PluginNextoolConfig::saveDistributionValues(array_merge($distributionSettings, [
         'client_identifier' => $clientIdentifier,
      ]));
      PluginNextoolConfig::setProvisioning($clientIdentifier, $enroll['client_secret']);

      if ($logAudit) {
         PluginNextoolConfigAudit::log([
            'section' => 'distribution',
            'action'  => 'enroll',
            'result'  => 1,
            'message' => __('Ambiente registrado no servidor de licenciamento (identidade emitida pelo servidor).', 'nextool'),
            'details' => ['base_url' => $baseUrl],
         ]);
      }

      return [
         'attempted'         => true,
         'success'           => true,
         'reused_secret'     => false,
         'reenrolled'        => false,
         'settings'          => PluginNextoolConfig::getDistributionSettings(),
         'client_identifier' => $clientIdentifier,
         'error'             => null,
         'error_message'     => null,
         'http_code'         => $enroll['http_code'],
         'retry_after'       => null,
      ];
   }

   $needsBootstrap = $baseUrl !== '' && $clientIdentifier !== '' && empty($distributionSettings['client_secret']);

   if (!$needsBootstrap) {
      PluginNextoolConfig::debugLog("[DEBUG] [ConfigSave] bootstrap_hmac_if_needed: não necessário (secret já existe ou config incompleta)\n");
      return [
         'attempted'         => false,
         'success'           => true,
         'reused_secret'     => false,
         'reenrolled'        => false,
         'settings'          => $distributionSettings,
         'client_identifier' => $clientIdentifier,
         'error'             => null,
         'error_message'     => null,
         'http_code'         => 0,
         'retry_after'       => null,
      ];
   }

   // Segredo gravado que não abre (glpicrypt.key trocado): o ambiente TEM segredo. O bootstrap pode devolver
   // identidade NOVA (re-enroll de órfão) e a licença ficaria na antiga. Para e explica (#305).
   if (PluginNextoolConfig::isSecretUnreadable()) {
      return [
         'attempted'         => true,
         'success'           => false,
         'reused_secret'     => false,
         'reenrolled'        => false,
         'settings'          => $distributionSettings,
         'client_identifier' => $clientIdentifier,
         'error'             => 'secret_unreadable',
         'error_message'     => PluginNextoolConfig::unreadableSecretMessage(),
         'http_code'         => 0,
         'retry_after'       => null,
      ];
   }

   Toolbox::logInFile('plugin_nextool', sprintf(
      "[DEBUG] [ConfigSave] bootstrap_hmac_if_needed: tentando obter secret para %s\n",
      $clientIdentifier
   ));
   $result = PluginNextoolDistributionClient::obtainOrReuseClientSecret(
      $baseUrl,
      $clientIdentifier
   );

   if ($result['secret'] === null) {
      return [
         'attempted'         => true,
         'success'           => false,
         'reused_secret'     => false,
         'reenrolled'        => false,
         'settings'          => $distributionSettings,
         'client_identifier' => $clientIdentifier,
         'error'             => $result['error'],
         'error_message'     => $result['message'],
         'http_code'         => $result['http_code'],
         'retry_after'       => $result['retry_after'],
      ];
   }

   // Re-enroll por substituição: o servidor detectou identidade órfã (segredo local perdido /
   // identifier colidido) em ambiente FREE e cunhou uma identidade NOVA. Adota o novo par
   // identifier+secret nos 3 lugares (main_configs, distribution, provisioning resiliente) --
   // a identidade antiga é descartada localmente (ela continua existindo no servidor, intacta,
   // para quem quer que a use). Vínculo de conta e licenças NÃO migram: o usuário re-vincula.
   if (!empty($result['reenrolled']) && is_string($result['environment_id'] ?? null)) {
      $previousIdentifier = $clientIdentifier;
      $clientIdentifier   = (string) $result['environment_id'];
      PluginNextoolConfig::adoptIdentity($clientIdentifier, (string) $result['secret']);

      PluginNextoolConfigAudit::log([
         'section' => 'distribution',
         'action'  => 'reenroll',
         'result'  => 1,
         'message' => __('Ambiente re-registrado no servidor de licenciamento (identidade anterior órfã substituída).', 'nextool'),
         'details' => [
            'base_url'            => $baseUrl,
            'previous_identifier' => $previousIdentifier,
            'new_identifier'      => $clientIdentifier,
         ],
      ]);

      $updatedSettings = PluginNextoolConfig::getDistributionSettings();

      return [
         'attempted'         => true,
         'success'           => true,
         'reused_secret'     => false,
         'reenrolled'        => true,
         'settings'          => $updatedSettings,
         'client_identifier' => $clientIdentifier,
         'error'             => null,
         'error_message'     => null,
         'http_code'         => $result['http_code'],
         'retry_after'       => null,
      ];
   }

   // Persiste o vínculo de provisionamento no context que sobrevive ao uninstall (único lugar do segredo, #305).
   PluginNextoolConfig::setProvisioning(
      (string) ($distributionSettings['client_identifier'] ?? ''),
      (string) $result['secret']
   );

   if ($logAudit) {
      PluginNextoolConfigAudit::log([
         'section' => 'distribution',
         'action'  => 'bootstrap',
         'result'  => 1,
         'message' => __('Chave de segurança gerada automaticamente.', 'nextool'),
         'details' => [
            'base_url'               => $baseUrl,
            'reused_existing_secret' => $result['reused'] ? 1 : 0,
         ],
      ]);
   }

   $updatedSettings = PluginNextoolConfig::getDistributionSettings();

   return [
      'attempted'         => true,
      'success'           => true,
      'reused_secret'     => $result['reused'],
      'reenrolled'        => false,
      'settings'          => $updatedSettings,
      'client_identifier' => trim((string) ($updatedSettings['client_identifier'] ?? $clientIdentifier)),
      'error'             => null,
      'error_message'     => null,
      'http_code'         => 0,
      'retry_after'       => null,
   ];
}

// Verificação de permissão depende da ação
$action = $_POST['action'] ?? '';

$validActions = ['', 'validate_license', 'accept_policies', 'unlink_environment', 'save_uninstall_mode', 'save_news_feed', 'job_run_now', 'job_resume', 'job_task_recreate'];
if (!in_array($action, $validActions, true)) {
   http_response_code(400);
   die(json_encode(['success' => false, 'message' => __('Ação inválida.', 'nextool')]));
}

// Autorização POR BIT do direito base (PERMISSIONS.md § 2.1). Até a 6.59.0 o Sincronizar passava
// com QUALQUER bit base (e ele registra o ambiente e grava configuração) e as demais ações com
// qualquer um de "Sincronizar licença"/"Aceitar políticas"/"Aplicar atualização".
//  - validate_license (Sincronizar) -> "Sincronizar licença"
//  - accept_policies                -> "Aceitar políticas"
//  - as demais não têm bit próprio  -> só o super-direito (canManageAdminTabs)
if ($action === 'validate_license') {
   PluginNextoolPermissionManager::assertCanBase(PluginNextoolPermissionManager::BASE_SYNC_LICENSE);
} elseif ($action === 'accept_policies') {
   PluginNextoolPermissionManager::assertCanBase(PluginNextoolPermissionManager::BASE_ACCEPT_POLICY);
} else {
   PluginNextoolPermissionManager::assertCanManageAdminTabs();
}

// F5 -- ação 'regenerate_hmac' removida: a rotação de segredo/identidade é coordenada pelo servidor
// (re-enroll/migrate). O fluxo local sempre falhava por design (CR-01 recusa reemitir secret de
// ambiente já provisionado -> 409). Provisão inicial é automática (enroll na sincronização).

if ($action === 'unlink_environment') {
   // Desvincular ambiente: limpa o vínculo de provisionamento LOCAL (segredo
   // HMAC persistido + tabela legacy). Use ao descomissionar este ambiente ou
   // antes de re-provisionar do zero. NOTA: o ambiente continua provisionado no
   // SERVIDOR -- um novo bootstrap só terá sucesso após o administrador resetar
   // o provisionamento (ritecadmin), senão retornará 409.
   // Confirmação digitada no popup da aba Manutenção: a mesma palavra traduzível da tela. A tela já trava o
   // botão; aqui é a garantia para envio fora dela.
   $palavra = mb_strtolower(trim(__('apagar', 'nextool')));
   if (mb_strtolower(trim((string) ($_POST['confirm_word'] ?? ''))) !== $palavra) {
      Session::addMessageAfterRedirect(
         sprintf(__('Segredo de comunicação mantido: para apagar, digite "%s" no campo de confirmação.', 'nextool'), $palavra),
         false,
         ERROR
      );
      plugin_nextool_redirect_after_action();
      exit;
   }
   $distributionSettings = PluginNextoolConfig::getDistributionSettings();
   $clientIdentifier = trim((string)($distributionSettings['client_identifier'] ?? ''));

   // Provisionamento inteiro e a cópia legada da distribuição (mantém base_url/identifier).
   PluginNextoolConfig::forgetSecret();

   PluginNextoolConfigAudit::log([
      'section' => 'distribution',
      'action'  => 'unlink_environment',
      'result'  => 1,
      'message' => __('Segredo de comunicação local apagado.', 'nextool'),
      'details' => ['environment_identifier' => $clientIdentifier],
   ]);

   Session::addMessageAfterRedirect(
      __('Segredo de comunicação apagado. Sem licença vinculada, a próxima sincronização gera um segredo novo; com licença, peça ao suporte NexTool para liberar o reprovisionamento no servidor.', 'nextool'),
      false,
      INFO
   );

   plugin_nextool_redirect_after_action();
   exit;
}

if ($action === 'job_task_recreate') {
   // Rotinas paradas (#300): a ação automática `nextoolJobs` não existe. O registro é idempotente.
   global $DB;
   require_once NEXTOOL_PHP_DIR . '/inc/jobdispatcher.class.php';
   _plugin_nextool_register_crons();
   $recriada = count($DB->request([
      'FROM'  => 'glpi_crontasks',
      'WHERE' => ['itemtype' => 'PluginNextoolJobDispatcher', 'name' => PluginNextoolJobDispatcher::TASK_NAME],
   ])) > 0;
   PluginNextoolConfigAudit::log([
      'section' => 'general',
      'action'  => $action,
      'result'  => $recriada ? 1 : 0,
      'message' => PluginNextoolJobDispatcher::TASK_NAME,
   ]);
   Session::addMessageAfterRedirect(
      $recriada
         ? __('Ação automática das rotinas recriada. Ela volta a rodar na próxima execução do cron do servidor.', 'nextool')
         : __('Não foi possível recriar a ação automática das rotinas.', 'nextool'),
      false,
      $recriada ? INFO : ERROR
   );
   plugin_nextool_redirect_after_action();
   exit;
}

if ($action === 'job_run_now' || $action === 'job_resume') {
   // Rotinas do NexTool (nextool-dev#281), aba Manutenção: executar agora / retomar uma rotina pausada.
   require_once NEXTOOL_PHP_DIR . '/inc/jobdispatcher.class.php';
   $jobModule = plugin_nextool_module_key($_POST['module_key'] ?? '');
   $jobKey    = (string) ($_POST['job_key'] ?? '');
   if ($jobModule === '' || !preg_match('/^[a-z0-9_]{1,64}$/', $jobKey)) {
      Session::addMessageAfterRedirect(__('Rotina inválida.', 'nextool'), false, ERROR);
      plugin_nextool_redirect_after_action();
      exit;
   }
   if ($action === 'job_resume') {
      $ok = PluginNextoolJobDispatcher::resume($jobModule, $jobKey);
      $msg = $ok ? __('Rotina retomada: volta a rodar na próxima rodada.', 'nextool') : __('Não foi possível retomar a rotina.', 'nextool');
   } else {
      $res = PluginNextoolJobDispatcher::runNow($jobModule, $jobKey);
      $ok  = $res['ok'];
      $msg = sprintf(__('Rotina %s executada: %s', 'nextool'), $jobModule . '/' . $jobKey, $res['message'] !== '' ? $res['message'] : ($res['result'] === 1 ? __('trabalhou', 'nextool') : __('nada a fazer', 'nextool')));
   }
   PluginNextoolConfigAudit::log([
      'section' => 'general',
      'action'  => $action,
      'result'  => $ok ? 1 : 0,
      'message' => $jobModule . '/' . $jobKey,
   ]);
   Session::addMessageAfterRedirect($msg, false, $ok ? INFO : ERROR);
   plugin_nextool_redirect_after_action();
   exit;
}

if ($action === 'save_uninstall_mode') {
   // #160: escolha manter/apagar na desinstalação da base. O modal de confirmação do
   // core não é interceptável e plugin_nextool_uninstall() roda sem argumentos, então
   // a intenção é persistida ANTES, aqui, e lida pelo hook na hora do uninstall.
   $mode = (($_POST['uninstall_mode'] ?? 'keep') === 'purge_all') ? 'purge_all' : 'keep';
   Config::setConfigurationValues('plugin:nextool', ['uninstall_mode' => $mode]);

   PluginNextoolConfigAudit::log([
      'section' => 'general',
      'action'  => 'save_uninstall_mode',
      'result'  => 1,
      'message' => $mode === 'purge_all'
         ? __('Modo de desinstalação: APAGAR TUDO (módulos, dados e arquivos).', 'nextool')
         : __('Modo de desinstalação: manter dados (padrão).', 'nextool'),
   ]);

   Session::addMessageAfterRedirect(
      $mode === 'purge_all'
         ? __('Atenção: ao desinstalar o plugin, TODOS os dados dos módulos serão apagados permanentemente.', 'nextool')
         : __('Modo de desinstalação salvo: os dados serão preservados ao desinstalar.', 'nextool'),
      false,
      $mode === 'purge_all' ? WARNING : INFO
   );

   plugin_nextool_redirect_after_action();
   exit;
}

if ($action === 'save_news_feed') {
   // #292: novidades da NexTool na página inicial do GLPI (opt-in, aba Novidades).
   require_once NEXTOOL_PHP_DIR . '/inc/newsfeed.class.php';
   $wantOn = !empty($_POST['news_feed_enabled']);
   if ($wantOn) {
      $res = PluginNextoolNewsFeed::enable();
      $ok  = $res['ok'];
      if (!$ok) {
         $msg   = __('Não foi possível cadastrar o feed de novidades no GLPI.', 'nextool');
         $level = ERROR;
      } elseif ($res['have_error']) {
         $msg   = __('Feed de novidades cadastrado, mas este servidor não conseguiu baixá-lo. Confira o acesso do servidor à internet e o proxy do GLPI (Configurar > Geral > Proxy). Quando o acesso for liberado, as novidades passam a aparecer sozinhas.', 'nextool');
         $level = WARNING;
      } else {
         $msg   = __('Novidades da NexTool ligadas: elas aparecem na aba "Feeds RSS" da página inicial do GLPI.', 'nextool');
         $level = INFO;
      }
   } else {
      $ok    = PluginNextoolNewsFeed::disable();
      $msg   = $ok
         ? __('Novidades da NexTool desligadas: o feed foi removido do GLPI.', 'nextool')
         : __('Não foi possível remover o feed de novidades do GLPI.', 'nextool');
      $level = $ok ? INFO : ERROR;
   }

   PluginNextoolConfigAudit::log([
      'section' => 'general',
      'action'  => 'save_news_feed',
      'result'  => $ok ? 1 : 0,
      'message' => $wantOn ? 'news_feed=on' : 'news_feed=off',
   ]);
   Session::addMessageAfterRedirect($msg, false, $level);
   plugin_nextool_redirect_after_action();
   exit;
}

if ($action === 'accept_policies') {
   $distributionSettings = PluginNextoolConfig::getDistributionSettings();
   $baseUrl = trim((string)($distributionSettings['base_url'] ?? ''));
   $clientIdentifier = trim((string)($distributionSettings['client_identifier'] ?? ''));

   // Deadlock-fix (regressao da F1a): a identidade NX2- e cunhada pelo SERVIDOR no enroll, que
   // roda logo abaixo em plugin_nextool_bootstrap_hmac_if_needed (quando base_url existe e
   // client_identifier esta vazio). Exigir client_identifier AQUI criava um impasse -- para
   // aceitar precisava da identidade que so o proprio aceite gera. So a base_url e pre-requisito
   // real: e o aceite das politicas que DISPARA o enroll (consentimento ANTES da telemetria).
   if ($baseUrl === '') {
      Session::addMessageAfterRedirect(
         __('Configure a URL do ContainerAPI antes de aceitar as políticas de uso.', 'nextool'),
         false,
         WARNING
      );
      plugin_nextool_redirect_after_action();
      exit;
   }

   $bootstrap = plugin_nextool_bootstrap_hmac_if_needed($distributionSettings);
   if (!empty($bootstrap['attempted'])) {
      if (!empty($bootstrap['success'])) {
         if (!empty($bootstrap['reenrolled'])) {
            Session::addMessageAfterRedirect(
               __('Este ambiente foi re-registrado automaticamente no servidor de licenciamento (a identidade anterior estava órfã). Se este ambiente era vinculado à sua conta NexTool, refaça o vínculo em "Vincular conta".', 'nextool'),
               false,
               INFO
            );
         } else {
            Session::addMessageAfterRedirect(
               !empty($bootstrap['reused_secret'])
                  ? __('A chave de segurança já existia e foi reutilizada com sucesso.', 'nextool')
                  : __('Chave de segurança gerada automaticamente com sucesso.', 'nextool'),
               false,
               INFO
            );
         }
         $distributionSettings = $bootstrap['settings'];
      } else {
         // 409 = ambiente já provisionado no servidor com licença vinculada (FREE órfão é
         // re-registrado automaticamente pelo re-enroll). A mensagem do servidor já orienta
         // o próximo passo (contato com o suporte / atualização do plugin).
         $errorMessage = $bootstrap['error_message']
            ?? __('Não foi possível gerar a chave de segurança automaticamente. Tente novamente em instantes.', 'nextool');
         Session::addMessageAfterRedirect($errorMessage, false, WARNING);

         Toolbox::logInFile('plugin_nextool', sprintf(
            'Bootstrap falhou durante aceite de políticas - error: %s, http_code: %d, message: %s',
            $bootstrap['error'] ?? '(unknown)',
            $bootstrap['http_code'] ?? 0,
            $bootstrap['error_message'] ?? '(none)'
         ) . "\n");

         PluginNextoolConfigAudit::log([
            'section' => 'distribution',
            'action'  => 'bootstrap_accept_policies',
            'result'  => 0,
            'message' => $errorMessage,
            'details' => [
               'error'       => $bootstrap['error'] ?? null,
               'http_code'   => $bootstrap['http_code'] ?? 0,
               'retry_after' => $bootstrap['retry_after'] ?? null,
            ],
         ]);

         plugin_nextool_redirect_after_action();
         exit;
      }
   }

   $manager = PluginNextoolModuleManager::getInstance();
   $manager->clearCache();
   $manager->refreshModules();
   PluginNextoolLicenseConfig::resetCache([
      // Aceite é uma ação "one-time" do ambiente operacional.
      // Não depende do sucesso da validação remota: o usuário já concordou
      // com a política de uso/coleta para fins de licenciamento.
      'policies_accepted_at' => date('Y-m-d H:i:s'),
   ]);

   $result = PluginNextoolLicenseValidator::validateLicense([
      'force_refresh'       => true,
      'bypass_comm_backoff' => true, // ação manual explícita fura o backoff (#243)
      'context'       => [
         'origin'            => 'policies_acceptance',
         'requested_modules' => ['catalog_bootstrap'],
      ],
   ]);

   if (!empty($result['valid'])) {
      Session::addMessageAfterRedirect(
         __('Políticas aceitas e catálogo sincronizado com sucesso. Os módulos oficiais foram liberados.', 'nextool'),
         false,
         INFO
      );
   } else {
      // Branches por 'code' machine-readable (#241): o validateLicense acima já embute a
      // auto-cura da 6.7.0; se ainda assim sobrou environment_not_provisioned, orientar o
      // usuário como o fluxo do Sincronizar faz, em vez do WARNING genérico.
      $acceptErrorCode = $result['error_code'] ?? null;
      if ($acceptErrorCode === 'environment_not_provisioned') {
         Session::addMessageAfterRedirect(
            __('Ainda estamos preparando este ambiente na plataforma NexTool. Aguarde alguns instantes e clique novamente em "Sincronizar" para concluir. Enquanto isso, o ambiente segue apenas com os módulos gratuitos.', 'nextool'),
            false,
            INFO
         );
      } elseif ($acceptErrorCode === 'signature_mismatch') {
         Session::addMessageAfterRedirect(
            __('As credenciais deste ambiente divergem do servidor; solicite ao suporte o Reset de provisionamento – na 6.7.0+ o ambiente se recupera sozinho no Sincronizar seguinte ao reset.', 'nextool'),
            false,
            WARNING
         );
      } else {
         $message = $result['message'] ?? __('Não foi possível sincronizar o catálogo de módulos. Tente novamente em instantes.', 'nextool');
         Session::addMessageAfterRedirect(
            $message,
            false,
            WARNING
         );
      }
   }

   PluginNextoolConfigAudit::log([
      'section' => 'validation',
      'action'  => 'policies_acceptance',
      'result'  => !empty($result['valid']) ? 1 : 0,
      'message' => $result['message'] ?? null,
      'details' => [
         'http_code'       => $result['http_code'] ?? null,
         'plan'            => $result['plan'] ?? null,
         'license_status'  => $result['license_status'] ?? null,
      ],
   ]);

   // Pré-requisitos (nextool-dev#260): reavalia com fatos frescos -- primeiro catálogo
   // acabou de chegar (módulos com min_version_nextools).
   $prereqFile = NEXTOOL_PHP_DIR . '/inc/prereqcheck.class.php';
   if (is_file($prereqFile)) {
      require_once $prereqFile;
      try {
         PluginNextoolPrereqCheck::run('policies_acceptance', true);
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'PrereqCheck (policies_acceptance): ' . $e->getMessage() . "\n");
      }
   }

   plugin_nextool_redirect_after_action();
   exit;
}

// Snapshot antes de qualquer alteração (também usado no fluxo de validação)
$previousGlobalConfig = PluginNextoolConfig::getConfig();

// Persistir configuração global apenas quando os campos vierem no POST.
// Isso evita sobrescrever dados em ações como validate_license via nextoolSyncForm.
// Item 6 (5.0.x): a URL da plataforma é controlada pelo servidor (campo read-only no licenciamento).
// O form nunca altera a base_url -- ela só muda via adoptPlatformUrl no sync. Ignora endpoint_url postado.
$endpointWasPosted = false;
$isActiveWasPosted = array_key_exists('is_active', $_POST);
// Salvar a configuração é ação sem bit próprio (só o super-direito): no Sincronizar, que exige
// apenas "Sincronizar licença", um `is_active` no POST só é gravado para quem também pode salvar.
$shouldPersistGlobal = in_array($action, ['', 'validate_license'], true)
   && ($endpointWasPosted || $isActiveWasPosted)
   && ($action === '' || PluginNextoolPermissionManager::canManageAdminTabs());

if ($shouldPersistGlobal) {
   // Mantém valores atuais quando o campo não vem no POST.
   $newIsActive = $isActiveWasPosted
      ? ((isset($_POST['is_active']) && $_POST['is_active'] == '1') ? 1 : 0)
      : (int) ($previousGlobalConfig['is_active'] ?? 1);

   if ($endpointWasPosted) {
      $newEndpoint = trim((string) $_POST['endpoint_url']);
      if ($newEndpoint === '') {
         $newEndpoint = null;
      } elseif (!filter_var($newEndpoint, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $newEndpoint)) {
         Session::addMessageAfterRedirect(
            __('URL do ContainerAPI inválida. Informe uma URL válida com protocolo (https://).', 'nextool'),
            false,
            ERROR
         );
         plugin_nextool_redirect_after_action();
      }
   } else {
      $newEndpoint = $previousGlobalConfig['endpoint_url'] ?? null;
   }

   $configData = [
      'is_active'    => $newIsActive,
      'endpoint_url' => $newEndpoint,
   ];
   $success = PluginNextoolConfig::saveConfig($configData);

   // Auditoria dos ajustes globais
   $globalChanges = [];
   if (array_key_exists('is_active', $previousGlobalConfig) && (int) $previousGlobalConfig['is_active'] !== $newIsActive) {
      $globalChanges['is_active'] = [
         'old' => (int) $previousGlobalConfig['is_active'],
         'new' => $newIsActive,
      ];
   }
   if (($previousGlobalConfig['endpoint_url'] ?? null) !== $newEndpoint) {
      $globalChanges['endpoint_url'] = [
         'old' => $previousGlobalConfig['endpoint_url'] ?? null,
         'new' => $newEndpoint,
      ];
   }

   if (!empty($globalChanges) || !$success) {
      PluginNextoolConfigAudit::log([
         'section' => 'global',
         'action'  => 'save',
         'result'  => $success ? 1 : 0,
         'message' => $success
            ? __('Configurações salvas com sucesso!', 'nextool')
            : __('Erro ao salvar configurações', 'nextool'),
         'details' => $globalChanges,
      ]);
   }

   // endpoint_url é refletido na configuração de distribuição apenas quando o campo foi enviado.
   if ($success && $endpointWasPosted) {
      $distributionValues = Config::getConfigurationValues('plugin:nextool_distribution');
      $currentBaseUrl = isset($distributionValues['base_url'])
         ? trim((string) $distributionValues['base_url'])
         : '';
      $targetBaseUrl = $newEndpoint ?? PluginNextoolConfig::DEFAULT_CONTAINERAPI_BASE_URL;
      if ($currentBaseUrl !== $targetBaseUrl) {
         $distributionValues['base_url'] = $targetBaseUrl;
         Config::setConfigurationValues('plugin:nextool_distribution', $distributionValues);
         PluginNextoolConfigAudit::log([
            'section' => 'distribution',
            'action'  => 'update_base_url',
            'result'  => 1,
            'message' => __('URL da plataforma NexTool atualizada.', 'nextool'),
            'details' => [
               'old_base_url' => $currentBaseUrl,
               'new_base_url' => $targetBaseUrl,
            ],
         ]);
      }
   }

   // No validate_license, não poluir feedback com mensagem de "salvo".
   if ($action !== 'validate_license') {
      if ($success) {
         Session::addMessageAfterRedirect(
            __('Configurações salvas com sucesso!', 'nextool'),
            false,
            INFO
         );
      } else {
         Session::addMessageAfterRedirect(
            __('Erro ao salvar configurações', 'nextool'),
            false,
            ERROR
         );
      }
   }
}

// Se usuário clicou em "Validar licença agora", executa validação imediata
if (isset($_POST['action']) && $_POST['action'] === 'validate_license') {
   $distributionSettings = PluginNextoolConfig::getDistributionSettings();
   $distributionClientIdentifier = $distributionSettings['client_identifier']
      ?? ($previousGlobalConfig['client_identifier'] ?? '');
   $bootstrap = plugin_nextool_bootstrap_hmac_if_needed($distributionSettings, true);
   if (!empty($bootstrap['attempted'])) {
      if (!empty($bootstrap['success'])) {
         if (!empty($bootstrap['reenrolled'])) {
            Session::addMessageAfterRedirect(
               __('Este ambiente foi re-registrado automaticamente no servidor de licenciamento (a identidade anterior estava órfã). Se este ambiente era vinculado à sua conta NexTool, refaça o vínculo em "Vincular conta".', 'nextool'),
               false,
               INFO
            );
         } else {
            Session::addMessageAfterRedirect(
               !empty($bootstrap['reused_secret'])
                  ? __('A chave de segurança já existia e foi reutilizada automaticamente.', 'nextool')
                  : __('Chave de segurança gerada automaticamente com sucesso.', 'nextool'),
               false,
               INFO
            );
         }
         $distributionSettings = $bootstrap['settings'];
         $distributionClientIdentifier = $bootstrap['client_identifier']
            ?? ($previousGlobalConfig['client_identifier'] ?? '');
      } else {
         $errorMessage = $bootstrap['error_message']
            ?? __('Não foi possível gerar a chave de segurança automaticamente. Tente novamente em instantes.', 'nextool');
         Session::addMessageAfterRedirect($errorMessage, false, WARNING);

         Toolbox::logInFile('plugin_nextool', sprintf(
            'Bootstrap falhou durante validação de licença - error: %s, http_code: %d, message: %s',
            $bootstrap['error'] ?? '(unknown)',
            $bootstrap['http_code'] ?? 0,
            $bootstrap['error_message'] ?? '(none)'
         ) . "\n");

         PluginNextoolConfigAudit::log([
            'section' => 'distribution',
            'action'  => 'bootstrap_validate_license',
            'result'  => 0,
            'message' => $errorMessage,
            'details' => [
               'error'       => $bootstrap['error'] ?? null,
               'http_code'   => $bootstrap['http_code'] ?? 0,
               'retry_after' => $bootstrap['retry_after'] ?? null,
            ],
         ]);
      }
   }

   $manager = PluginNextoolModuleManager::getInstance();
   $manager->clearCache();
   $manager->refreshModules();
   PluginNextoolLicenseConfig::resetCache();

   $result = PluginNextoolLicenseValidator::validateLicense([
      'force_refresh'       => true,
      'bypass_comm_backoff' => true, // Sincronizar manual fura o backoff (#243)
      'context'       => [
         'source' => 'config_form',
         'origin' => 'manual_validation',
      ],
   ]);

   $resultErrorCode = $result['error_code'] ?? null;
   if (!empty($result['valid'])) {
      // Usa diretamente a mensagem retornada pelo validador (já enriquecida com o plano),
      // evitando redundâncias do tipo "Licença válida: Licença válida (LICENCIADO)".
      $msg = $result['message'] ?? __('Licença válida', 'nextool');

      Session::addMessageAfterRedirect(
         $msg,
         false,
         INFO
      );
   } else {
      $msg = $result['message'] ?? __('Licença inválida ou não autorizada.', 'nextool');
      $licensesInfo = isset($result['licenses']) && is_array($result['licenses'])
         ? $result['licenses']
         : [];

      $resultHttpCode = $result['http_code'] ?? null;
      $isCommError = $resultHttpCode !== null && ($resultHttpCode >= 400 || $resultHttpCode === 0);

      // Verificar license_status ANTES de isCommError: HTTP 403 com license_status
      // é resposta de negócio (SUSPENDED, CANCELLED), não erro de comunicação.
      $licenseStatus = strtoupper((string)($result['license_status'] ?? ''));
      $planCode = !empty($result['plan']) ? (string) PluginNextoolLicenseValidator::normalizePlan((string) $result['plan']) : 'FREE';
      $planLabel = PluginNextoolConfigViewState::getPlanLabel($planCode);

      // Branches por 'code' machine-readable do 401 (substitui o antigo teste morto
      // $result['error'] === 'unauthorized' -- validateLicense nunca retornou 'error').
      if ($resultErrorCode === 'environment_not_provisioned') {
         $msg = __('Ainda estamos preparando este ambiente na plataforma NexTool. Aguarde alguns instantes e clique novamente em "Sincronizar" para concluir. Enquanto isso, o ambiente segue apenas com os módulos gratuitos.', 'nextool');
         Session::addMessageAfterRedirect(
            $msg,
            false,
            INFO
         );
      } elseif ($resultErrorCode === 'signature_mismatch') {
         Session::addMessageAfterRedirect(
            __('As credenciais deste ambiente divergem do servidor; solicite ao suporte o Reset de provisionamento – na 6.7.0+ o ambiente se recupera sozinho no Sincronizar seguinte ao reset.', 'nextool'),
            false,
            WARNING
         );
      } elseif ($licenseStatus === 'SUSPENDED') {
         $contactUrl = PluginNextoolCompat::webDir() . '/front/nextoolconfig.form.php?nextool_support=1'; // abre o popup de suporte
         Session::addMessageAfterRedirect(
            sprintf(__('Sincronização concluída: a licença %s está suspensa. Os módulos já instalados continuam funcionando. Regularize sua situação para restaurar o acesso a suporte técnico, atualizações e novos downloads.', 'nextool'), $planLabel)
            . ' <a href="' . htmlspecialchars($contactUrl) . '">' . __('Entre em contato com o suporte.', 'nextool') . '</a>',
            false,
            WARNING
         );
      } elseif ($licenseStatus === 'CANCELLED') {
         $contactUrl = PluginNextoolCompat::webDir() . '/front/nextoolconfig.form.php?nextool_support=1'; // abre o popup de suporte
         Session::addMessageAfterRedirect(
            sprintf(__('Sincronização concluída: a licença %s foi cancelada. Os módulos licenciados ficarão bloqueados.', 'nextool'), $planLabel)
            . ' <a href="' . htmlspecialchars($contactUrl) . '">' . __('Entre em contato com o suporte para reativar.', 'nextool') . '</a>',
            false,
            WARNING
         );
      } elseif ($licenseStatus === 'INACTIVE') {
         if ($planCode === 'FREE') {
            Session::addMessageAfterRedirect(
               __('Sincronização concluída com sucesso. Seu ambiente está sem licença – todos os módulos gratuitos estão disponíveis.', 'nextool'),
               false,
               INFO
            );
         } else {
            Session::addMessageAfterRedirect(
               sprintf(__('Sincronização concluída: a licença %s foi encontrada, mas ainda não está ativa. Entre em contato com o suporte para ativação.', 'nextool'), $planLabel),
               false,
               INFO
            );
         }
      } elseif ($isCommError) {
         // Erro de comunicação real (rate limit, timeout, indisponibilidade):
         // só chega aqui se NÃO há license_status na resposta.
         Session::addMessageAfterRedirect($msg, false, WARNING);
      } elseif (empty($licensesInfo)) {
         Session::addMessageAfterRedirect(
            __('Sincronização concluída com sucesso. Nenhuma licença comercial vinculada – o ambiente opera apenas com os módulos gratuitos.', 'nextool'),
            false,
            INFO
         );
      } else {
         Session::addMessageAfterRedirect(
            sprintf(__('Licença inválida: %s. O ambiente seguirá apenas com os módulos gratuitos até que uma licença ativa seja atribuída.', 'nextool'), $msg),
            false,
            INFO
         );
      }

      // Ambiente em modo FREE: não desinstala nem desativa módulos já instalados;
      // eles permanecem utilizáveis. Apenas atualizações e novos downloads
      // de módulos pagos ficam bloqueados até vincular uma licença.
      try {
         $manager = PluginNextoolModuleManager::getInstance();
         $manager->enforceFreeTierForPaidModules();
      } catch (Throwable $e) {
         Toolbox::logInFile(
            'plugin_nextool',
            'Falha ao aplicar modo FREE após licença inválida: ' . $e->getMessage() . "\n"
         );
      }
   }

   $logPayload = [
      'origin'            => 'manual_validation',
      'client_identifier' => $distributionClientIdentifier,
      'result'            => $result['valid'] ?? false,
      'http_code'         => $result['http_code'] ?? null,
      'error'             => $resultErrorCode,
      'message'           => $result['message'] ?? null,
      'plan'              => $result['plan'] ?? null,
      'license_status'    => $result['license_status'] ?? null,
      'licenses_count'    => isset($result['licenses']) && is_array($result['licenses']) ? count($result['licenses']) : 0,
   ];
   Toolbox::logInFile('plugin_nextool', 'Manual validation payload: ' . json_encode($logPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

   // A sincronização manual não grava evento de configuração: o validador já registra a tentativa
   // (origem manual_validation) no log unificado, com resultado, HTTP, plano e usuário.

   // Após "Sincronizar", atualiza o estado de core update para acender
   // automaticamente o botão do quick-flow quando houver versão nova.
   try {
      $coreUpdater = new PluginNextoolCoreUpdater();
      $coreCheck = $coreUpdater->check('stable', 'manual_sync');
      Toolbox::logInFile('plugin_nextool', sprintf(
         'Core check após sincronização: success=%s update_available=%s target=%s',
         !empty($coreCheck['success']) ? 'true' : 'false',
         (!empty($coreCheck['data']['update_available']) ? 'true' : 'false'),
         (string)($coreCheck['data']['target_version'] ?? '')
      ) . "\n");
   } catch (Throwable $e) {
      Toolbox::logInFile('plugin_nextool', sprintf(
         'Falha ao atualizar estado de core update após sincronização: %s',
         $e->getMessage()
      ) . "\n");
   }

   // Pré-requisitos (nextool-dev#260): reavalia com fatos frescos -- o core check
   // acima acabou de gravar se há update do core pendente.
   $prereqFile = NEXTOOL_PHP_DIR . '/inc/prereqcheck.class.php';
   if (is_file($prereqFile)) {
      require_once $prereqFile;
      try {
         PluginNextoolPrereqCheck::run('manual_sync', true);
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'PrereqCheck (manual_sync): ' . $e->getMessage() . "\n");
      }
   }
}

// Redireciona de volta para a página de configuração
plugin_nextool_redirect_after_action();
