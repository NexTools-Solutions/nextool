<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Plugin Configuration
 * -------------------------------------------------------------------------
 * Classe responsável por gerenciar as configurações globais do plugin
 * NexTool Solutions dentro do GLPI (identificador, distribuição remota,
 * integrações com ContainerAPI, etc.).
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

require_once __DIR__ . '/compat.class.php';

// Declaração em 3 partes (constantes na interface, corpo na trait, classe declarada
// condicionalmente no fim do arquivo): o GLPI 12 tipou `CommonGLPI::$rightname` e a
// redeclaração precisa ter o tipo lá e NÃO ter no 10/11. Ver PluginNextoolCompat::typedRightname().

interface PluginNextoolConfigConstants {

   const DEFAULT_CONTAINERAPI_BASE_URL = 'https://containerapi.nextoolsolutions.ai/';

   /**
    * Context dedicado para o VÍNCULO DE PROVISIONAMENTO do ambiente
    * (client_identifier + client_secret HMAC). Diferente de
    * 'plugin:nextool_distribution' (config do plugin), este context NÃO é
    * apagado no uninstall: o segredo HMAC é estado do AMBIENTE/máquina, não
    * config do plugin. Assim, reinstalar no mesmo domínio reusa o segredo
    * (o client_identifier é determinístico por domínio) e evita o 409 do
    * bootstrap (identifier_already_provisioned). Ver hook.php (uninstall) e
    * memória provisioning-survives-uninstall.
    */
   const PROVISIONING_CONTEXT = 'plugin:nextool_provisioning';

   /**
    * Context das credenciais de SERVIÇOS GERENCIADOS entregues pelo servidor no /validate
    * (managed-services-v1/v2). 1 chave por serviço ('whatsapp', 'nexsuite', 'whatsapp_cerebro'), valor JSON com o token
    * CIFRADO (SecretVault). Server-driven: o plugin nunca edita -- só consome via
    * getManagedService(). Limpo no uninstall (LGPD); re-entregue no próximo validate.
    */
   const MANAGED_SERVICES_CONTEXT = 'plugin:nextool_managed_services';
}

trait PluginNextoolConfigBody {

   /**
    * Acesso GENÉRICO do GLPI a esta tabela (API nativa, pesquisa, dropdown, exportação): leitura para quem
    * vê a licença do NexTool, gravação para ninguém. O `$rightname` `config` existe só pela declaração
    * condicional do GLPI 12 e não pode servir de portão (PERMISSIONS.md). A base lê e grava a linha por
    * conta própria; ver a mesma regra em PluginNextoolLicenseConfig.
    */
   public static function canView(): bool {
      require_once __DIR__ . '/permissionmanager.class.php';
      return PluginNextoolPermissionManager::canViewLicense();
   }
   public static function canCreate(): bool { return false; }
   public static function canUpdate(): bool { return false; }
   public static function canDelete(): bool { return false; }
   public static function canPurge(): bool  { return false; }

   public static function getPluginVersion(): string {
      if (function_exists('plugin_version_nextool')) {
         $info = plugin_version_nextool();
         if (is_array($info) && isset($info['version'])) {
            return (string)$info['version'];
         }
      }
      return '0.0.0';
   }

   public static function generateRequestGroupId(): string {
      return 'evt_' . (int)(microtime(true) * 1000000);
   }

   public static function isDebugEnabled(): bool {
      return isset($_SESSION['glpi_use_mode']) && $_SESSION['glpi_use_mode'] === Session::DEBUG_MODE;
   }

   /**
    * Wrapper sobre Toolbox::logInFile que escreve apenas em DEBUG_MODE.
    * Use para logs marcados como [DEBUG] que não devem poluir produção
    * (LO-03 do audit-deep).
    */
   public static function debugLog(string $message): void {
      if (self::isDebugEnabled()) {
         Toolbox::logInFile('plugin_nextool', rtrim($message, "\n") . "\n");
      }
   }

   public static function getTable($classname = null) {
      return 'glpi_plugin_nextool_main_configs';
   }

   // Sem alterações de schema em runtime (GLPI não permite queries diretas aqui).
   // Campos novos devem ser criados via install/upgrade (Migration) e aqui apenas detectados.

   /**
    * F4 -- REMOVIDA. A identidade NÃO é mais gerada localmente: o ContainerAPI a cunha via enroll
    * (server-issued, NX2-) desde a F1a. A geração por hash do host era a CAUSA da colisão localhost
    * (vários ambientes na mesma máquina recebiam o mesmo RITECH-). Os legados RITECH- migram para
    * server-issued via re-enroll (F4 migração / F3 fork). Nada mais gera identidade no cliente.
    */

   /**
    * Cache per-request do resultado de getConfig().
    * Invalidado em saveConfig() e em rotas que mutam glpi_plugin_nextool_main_configs.
    */
   private static ?array $cachedConfig = null;

   /**
    * Obtém a configuração atual
    *
    * @return array Configuração atual
    */
   public static function getConfig() {
      global $DB;

      if (self::$cachedConfig !== null) {
         return self::$cachedConfig;
      }

      // Se a tabela principal ainda não existir (plugin recém-detectado, mas não instalado),
      // devolve configuração padrão sem tentar acessar o banco.
      if (!$DB->tableExists('glpi_plugin_nextool_main_configs')) {
         return [
            'is_active'         => 1,
            'client_identifier' => null,
            'endpoint_url'      => null,
         ];
      }

      $config = [
         'is_active' => 1,
         'client_identifier' => null,
         'endpoint_url' => null,
      ];

      $iterator = $DB->request([
         'FROM'  => 'glpi_plugin_nextool_main_configs',
         'WHERE' => ['id' => 1],
         'LIMIT' => 1
      ]);

      if (count($iterator)) {
         $data = $iterator->current();
         $config['is_active'] = (int)$data['is_active'];
         // O SELECT * ja diz se a coluna existe: chave ausente = coluna ausente.
         // Ate 6.12.1 havia 2 fieldExists() aqui (= 1 SHOW COLUMNS por request,
         // em TODO boot). Ver nextool-dev#249.
         $config['client_identifier'] = $data['client_identifier'] ?? null;
         $config['endpoint_url']      = $data['endpoint_url'] ?? null;
      } else {
         // cria registro base se não existir
         $configObj = new self();
         $configObj->add([
            'id' => 1,
            'is_active' => 0,
            'date_creation' => date('Y-m-d H:i:s')
         ]);
      }

      // F1a -- identidade server-issued: o getConfig NÃO gera mais o client_identifier localmente
      // (a geração por hash do host causava a colisão localhost). Para install NOVO o identificador
      // é cunhado pelo ContainerAPI via enroll (PluginNextoolDistributionClient::enrollEnvironment),
      // disparado no provisionamento ativo (front/config.save.php) e persistido aqui via update.
      // Ambientes LEGADOS já têm o RITECH- na tabela e seguem sendo lidos acima (COMP-03 preservado);
      // installs novos não-provisionados operam com client_identifier vazio (degradam para FREE).
      // generateClientIdentifier() foi REMOVIDA na F4 (identidade server-issued via enroll).

      self::$cachedConfig = $config;
      return $config;
   }

   /**
    * Salva a configuração
    * 
    * @param array $data Dados a salvar
    * @return bool True se salvou com sucesso
    */
   public static function saveConfig($data) {
      global $DB;

      self::$cachedConfig = null;

      $is_active = isset($data['is_active']) && $data['is_active'] == '1' ? 1 : 0;
      $endpoint_url = isset($data['endpoint_url']) ? trim((string)$data['endpoint_url']) : null;
      if ($endpoint_url === '') {
         $endpoint_url = null;
      } elseif ($endpoint_url !== null && (!filter_var($endpoint_url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $endpoint_url))) {
         $endpoint_url = null;
      }

      $configObj = new self();
      $exists = $configObj->getFromDB(1);

      $payload = [
         'is_active' => $is_active,
         'date_mod' => date('Y-m-d H:i:s')
      ];
      if ($DB->fieldExists('glpi_plugin_nextool_main_configs', 'endpoint_url')) {
         $payload['endpoint_url'] = $endpoint_url;
      }

      if ($exists) {
         $payload['id'] = 1;
         return $configObj->update($payload);
      }
      $payload['id'] = 1;
      $payload['date_creation'] = date('Y-m-d H:i:s');
      unset($payload['date_mod']);
      return $configObj->add($payload) !== false;
   }

   /**
    * Configuração de distribuição remota (ContainerAPI)
    *
    * @return array
    */
   /**
    * Lê o vínculo de provisionamento persistido (sobrevive ao uninstall).
    *
    * @return array{client_identifier: string, client_secret: string}
    */
   public static function getProvisioning(): array {
      $values = Config::getConfigurationValues(self::PROVISIONING_CONTEXT);
      return [
         'client_identifier' => isset($values['client_identifier']) ? trim((string)$values['client_identifier']) : '',
         'client_secret'     => self::openSecret((string) ($values['client_secret'] ?? '')),
      ];
   }

   /*
    * Segredo HMAC do ambiente em repouso (nextool-dev#305, auditoria ME-14).
    *
    * Mora num lugar só: `client_secret` do contexto de provisionamento, cifrado pelo SecretVault (chave da
    * instância, `glpicrypt.key`, que sobrevive ao uninstall do plugin como o próprio contexto). O contexto de
    * distribuição não guarda mais cópia. A gravação vai direto na tabela: pelo `Config` do core, cada troca
    * entrava no histórico (`glpi_logs`) com o valor antigo e o novo em claro.
    *
    * Leitura tolerante: valor sem a marca do vault é legado em claro e vale como está (ambiente que ainda não
    * passou pela migração do install/upgrade).
    */

   /** Valor gravado -> segredo pronto para assinar. Cifrado que não abre vira '' (o vault registra o aviso). */
   private static function openSecret(string $stored): string {
      $stored = trim($stored);
      if ($stored === '') {
         return '';
      }
      require_once NEXTOOL_PHP_DIR . '/inc/secretvault.class.php';
      return trim(PluginNextoolSecretVault::decrypt($stored));
   }

   /** Valor cru de `client_secret` num contexto, sem decifrar. */
   private static function rawStoredSecret(string $context): string {
      $values = Config::getConfigurationValues($context, ['client_secret']);
      return trim((string) ($values['client_secret'] ?? ''));
   }

   /**
    * Grava o segredo cifrado no provisionamento, sem passar pelo histórico do core.
    *
    * Exceção consciente ao fail-secure do vault: se a cifra falhar (GLPIKey indisponível), grava em claro e
    * registra. O servidor já entregou ESTE segredo; descartá-lo deixaria o ambiente sem identidade e, no
    * próximo vínculo, uma identidade nova seria cunhada (a licença ficaria na antiga). A próxima migração cifra.
    *
    * @return bool true se gravou cifrado
    */
   private static function writeProvisioningSecret(string $plain): bool {
      global $DB;
      $plain = trim($plain);
      if ($plain === '') {
         return false;
      }
      require_once NEXTOOL_PHP_DIR . '/inc/secretvault.class.php';
      require_once NEXTOOL_PHP_DIR . '/inc/dbcompat.class.php';
      $stored = PluginNextoolSecretVault::encrypt($plain);
      if ($stored === '') {
         Toolbox::logInFile('plugin_nextool',
            "[SECURITY] segredo do ambiente gravado SEM cifra (chave da instância indisponível); a próxima atualização cifra\n");
         $stored = $plain;
      }
      $DB->updateOrInsert(
         'glpi_configs',
         PluginNextoolDbCompat::row(['value' => $stored]),
         ['context' => self::PROVISIONING_CONTEXT, 'name' => 'client_secret']
      );
      return $stored !== $plain;
   }

   /** Apaga o `client_secret` de um contexto sem passar pelo histórico do core (que gravaria o valor apagado). */
   private static function deleteStoredSecret(string $context): void {
      global $DB;
      $DB->delete('glpi_configs', ['context' => $context, 'name' => 'client_secret']);
   }

   /**
    * Há segredo gravado que não abre com a chave atual da instância? Acontece quando o `glpicrypt.key` foi
    * trocado (security:change_key) sem a re-cifra do NexTool, ou num banco restaurado em outro servidor sem a
    * chave. Nesse estado o ambiente TEM identidade: quem cunha identidade nova (vínculo, bootstrap) deve parar,
    * ou a licença fica presa à identidade antiga.
    */
   public static function isSecretUnreadable(): bool {
      require_once NEXTOOL_PHP_DIR . '/inc/secretvault.class.php';
      foreach ([self::PROVISIONING_CONTEXT, 'plugin:nextool_distribution'] as $context) {
         $raw = self::rawStoredSecret($context);
         if ($raw !== '' && (!PluginNextoolSecretVault::isEncrypted($raw) || self::openSecret($raw) !== '')) {
            return false; // há uma cópia que abre
         }
      }
      foreach ([self::PROVISIONING_CONTEXT, 'plugin:nextool_distribution'] as $context) {
         if (PluginNextoolSecretVault::isEncrypted(self::rawStoredSecret($context))) {
            return true;
         }
      }
      return false;
   }

   /** Mensagem para quem parou por `isSecretUnreadable()`. */
   public static function unreadableSecretMessage(): string {
      return __('O segredo de comunicação deste ambiente não abre com a chave de segurança atual do GLPI (arquivo glpicrypt.key trocado ou ausente). Para não criar uma identidade nova e perder o vínculo da licença, nada foi feito. Restaure o glpicrypt.key anterior, ou rode no servidor: php bin/console plugins:nextool:secrets:rekey --old-key-file=/caminho/da/copia --apply. Sem cópia da chave anterior, peça ao suporte NexTool para liberar o reprovisionamento do ambiente e use Apagar segredo de comunicação, na aba Manutenção.', 'nextool');
   }

   /**
    * Restauração para uma versão da base anterior ao #305 (CoreUpdater::restore): o código antigo lê o
    * `client_secret` cru e assinaria com o texto cifrado (401 em tudo). Se o `config.class.php` restaurado não
    * conhece a cifra, o segredo volta em claro para ele, como aquela versão o guardava. Atualizar de novo cifra
    * pela migração do install.
    *
    * @return bool true se devolveu em claro
    */
   public static function prepareSecretForRestoredCode(string $pluginPath): bool {
      global $DB;
      $restoredConfig = @file_get_contents(rtrim($pluginPath, '/') . '/inc/config.class.php');
      if (!is_string($restoredConfig) || $restoredConfig === '' || strpos($restoredConfig, 'function openSecret') !== false) {
         return false;
      }
      require_once NEXTOOL_PHP_DIR . '/inc/secretvault.class.php';
      require_once NEXTOOL_PHP_DIR . '/inc/dbcompat.class.php';
      $raw = self::rawStoredSecret(self::PROVISIONING_CONTEXT);
      $plain = self::openSecret($raw);
      if (!PluginNextoolSecretVault::isEncrypted($raw) || $plain === '') {
         return false;
      }
      $DB->update(
         'glpi_configs',
         PluginNextoolDbCompat::row(['value' => $plain]),
         ['context' => self::PROVISIONING_CONTEXT, 'name' => 'client_secret']
      );
      Toolbox::logInFile('plugin_nextool',
         "[SECURITY] versão restaurada não lê o segredo cifrado: devolvido em claro; a próxima atualização cifra de novo\n");
      return true;
   }

   /**
    * Grava o contexto de distribuição. Nunca leva o segredo: ele mora só no provisionamento (#305). Quem monta
    * o array a partir de `getDistributionSettings()` recebe o segredo decifrado e, sem este filtro, o
    * devolveria em claro ao banco.
    */
   public static function saveDistributionValues(array $values): void {
      unset($values['client_secret']);
      if ($values !== []) {
         Config::setConfigurationValues('plugin:nextool_distribution', $values);
      }
   }

   /**
    * Migração do segredo em repouso (#305). Idempotente; roda no install e no upgrade.
    *
    *  1. O provisionamento recebe o segredo (de si mesmo, se em claro; senão da cópia legível da distribuição).
    *  2. Com o provisionamento legível, a cópia da distribuição sai.
    *  3. O histórico do core (`glpi_logs`) que guardava o segredo em claro é mascarado; a linha fica (data,
    *     autor), só o valor some.
    *
    * Nada é apagado sem uma cópia que abra no provisionamento. Segundo passe: nada muda.
    *
    * @return list<string> o que foi feito (para o log do install)
    */
   public static function migrateSecretAtRest(): array {
      global $DB;
      require_once NEXTOOL_PHP_DIR . '/inc/secretvault.class.php';
      $feito = [];

      $provRaw   = self::rawStoredSecret(self::PROVISIONING_CONTEXT);
      $provPlain = self::openSecret($provRaw);
      $distRaw   = self::rawStoredSecret('plugin:nextool_distribution');
      $distPlain = self::openSecret($distRaw);

      if ($provPlain !== '' && !PluginNextoolSecretVault::isEncrypted($provRaw)) {
         $feito[] = self::writeProvisioningSecret($provPlain)
            ? 'segredo do provisionamento cifrado'
            : 'segredo do provisionamento NÃO cifrado (chave da instância indisponível)';
      } elseif ($provPlain === '' && $distPlain !== '') {
         // Provisionamento vazio (ambiente antigo) ou ilegível: a cópia da distribuição o refaz.
         $identifier = self::getProvisioning()['client_identifier'];
         if ($identifier === '') {
            $dist = Config::getConfigurationValues('plugin:nextool_distribution', ['client_identifier']);
            $identifier = trim((string) ($dist['client_identifier'] ?? ''));
         }
         if ($identifier === '') {
            $identifier = trim((string) (self::getConfig()['client_identifier'] ?? ''));
         }
         if ($identifier !== '') {
            self::setProvisioning($identifier, $distPlain);
            $feito[] = 'provisionamento refeito a partir da distribuição';
         }
      }

      if ($distRaw !== '' && self::openSecret(self::rawStoredSecret(self::PROVISIONING_CONTEXT)) !== '') {
         self::deleteStoredSecret('plugin:nextool_distribution');
         $feito[] = 'cópia da distribuição removida';
      }

      if ($DB->tableExists('glpi_logs')) {
         require_once NEXTOOL_PHP_DIR . '/inc/dbcompat.class.php';
         $mascarados = 0;
         foreach ([self::PROVISIONING_CONTEXT, 'plugin:nextool_distribution'] as $context) {
            $mascara = 'client_secret (' . $context . ') ********';
            $DB->update(
               'glpi_logs',
               PluginNextoolDbCompat::row(['old_value' => $mascara, 'new_value' => '********']),
               [
                  'itemtype'  => 'Config',
                  'old_value' => ['LIKE', 'client_secret (' . $context . ')%'],
                  'NOT'       => ['old_value' => $mascara, 'new_value' => '********'],
               ]
            );
            $mascarados += (int) $DB->affectedRows();
         }
         if ($mascarados > 0) {
            $feito[] = sprintf('%d registro(s) do histórico mascarado(s)', $mascarados);
         }
      }

      return $feito;
   }

   /**
    * Persiste o vínculo de provisionamento (identifier + segredo HMAC) no
    * context dedicado que NÃO é apagado no uninstall. Só grava valores não
    * vazios (não sobrescreve um segredo válido por vazio).
    */
   /**
    * Credenciais da instância gerenciada de um serviço (ex.: 'whatsapp'), entregues pelo
    * servidor no Sincronizar. Decifra o token INTERNAMENTE (SecretVault) -- o chamador recebe
    * o valor pronto para uso e NUNCA deve logá-lo/ecoá-lo no DOM.
    *
    * `provider` (managed-services-v2): quem está atrás do serviço. Servidor que não informa (v1)
    * cai no padrão do serviço: whatsapp = evolution, nexsuite = nexsuite, whatsapp_cerebro = uzapi.
    *
    * `synced_at`: epoch da última resposta do servidor que entregou esta linha (0 = desconhecido). O
    * cloud link usa para a validade local da credencial (`PluginNextoolCloudCreds::isActive`). Linha
    * gravada até a 6.24.1 não tem o campo: vale o `updated_at`, que é gravado junto desde a 6.23.0.
    *
    * @return array{status:string, api_url:string, instance_name:string,
    *               instance_token_plain:string, expires_at:string, grace_until:string,
    *               renewal_url:string, provider:string, synced_at:int}|null null = sem instância entregue/dados inválidos
    */
   /**
    * Leitura de um contexto de `glpi_configs` com memo por REQUISIÇÃO WEB.
    *
    * O vínculo e o direito do cloud link são consultados várias vezes na mesma página (cada
    * `hasCloudProductLink()` de módulo lia 3 vezes as mesmas chaves) e o `Config` do core faz um
    * SELECT por chamada. O memo vale só em requisição web, que é curta e grava por
    * `PluginNextoolLicenseValidator::persistConfig()` (que o limpa). Em linha de comando (cron,
    * testes) não há memo: um processo longo, ou um teste que grava direto no banco, lê sempre o
    * valor atual.
    *
    * @return array<string,mixed>
    */
   public static function readConfigContext(string $context): array {
      if (PHP_SAPI === 'cli') {
         return Config::getConfigurationValues($context);
      }
      if (!isset(self::$configContextMemo[$context])) {
         self::$configContextMemo[$context] = Config::getConfigurationValues($context);
      }
      return self::$configContextMemo[$context];
   }

   /** Esquece o memo de `readConfigContext()` (um contexto, ou todos). Chamar em TODO ponto que grava. */
   public static function forgetConfigContext(?string $context = null): void {
      if ($context === null) {
         self::$configContextMemo = [];
         return;
      }
      unset(self::$configContextMemo[$context]);
   }

   /** @var array<string,array<string,mixed>> */
   private static array $configContextMemo = [];

   public static function getManagedService(string $service): ?array {
      $stored = self::readConfigContext(self::MANAGED_SERVICES_CONTEXT);
      $raw = isset($stored[$service]) ? (string) $stored[$service] : '';
      if ($raw === '') {
         return null;
      }
      $data = json_decode($raw, true);
      if (!is_array($data)) {
         return null;
      }

      $apiUrl = isset($data['api_url']) ? (string) $data['api_url'] : '';
      $instanceName = isset($data['instance_name']) ? (string) $data['instance_name'] : '';
      if ($apiUrl === '' || $instanceName === '') {
         return null;
      }

      $tokenPlain = '';
      $encrypted = isset($data['instance_token']) ? (string) $data['instance_token'] : '';
      if ($encrypted !== '') {
         require_once NEXTOOL_PHP_DIR . '/inc/secretvault.class.php';
         $tokenPlain = PluginNextoolSecretVault::decrypt($encrypted);
      }

      $status = isset($data['status']) ? (string) $data['status'] : '';
      if (!in_array($status, ['active', 'suspended', 'pending_provisioning'], true)) {
         $status = $status !== '' ? $status : 'pending_provisioning';
      }

      if (array_key_exists('synced_at', $data)) {
         $syncedAt = (int) $data['synced_at'];
      } else {
         $syncedAt = !empty($data['updated_at']) ? (int) strtotime((string) $data['updated_at']) : 0;
      }

      return [
         'status'               => $status,
         'api_url'              => $apiUrl,
         'instance_name'        => $instanceName,
         'instance_token_plain' => $tokenPlain,
         'expires_at'           => isset($data['expires_at']) ? (string) $data['expires_at'] : '',
         'grace_until'          => isset($data['grace_until']) ? (string) $data['grace_until'] : '',
         'renewal_url'          => isset($data['renewal_url']) ? (string) $data['renewal_url'] : '',
         'provider'             => (isset($data['provider']) && (string) $data['provider'] !== '')
                                      ? (string) $data['provider']
                                      : (['whatsapp' => 'evolution', 'nexsuite' => 'nexsuite', 'whatsapp_cerebro' => 'uzapi'][$service] ?? ''),
         'synced_at'            => max(0, $syncedAt),
      ];
   }

   /**
    * URL que o SERVIDOR manda o plugin usar é aceitável? Só https, e uma URL bem formada.
    *
    * Régua única para endereço controlado pelo servidor: a URL da plataforma (`adoptPlatformUrl`) e o
    * `api_url` do vínculo do cloud link, para onde vão pedidos assinados e o token do bot. Sem ela o
    * `api_url` era gravado e usado como viesse, inclusive `http://` (auditoria de 2026-09-24, LO-03).
    */
   public static function isHttpsUrl(string $url): bool {
      $url = rtrim(trim($url), '/');

      return $url !== ''
         && stripos($url, 'https://') === 0
         && filter_var($url, FILTER_VALIDATE_URL) !== false;
   }

   /**
    * Entitlement gerenciado -- serviço SEM segredo, entregue só para dizer "este ambiente pode usar X".
    *
    * Difere do `getManagedService()` de propósito: aquele exige `api_url` e `instance_name`, porque
    * serve para FALAR com um provedor. Um entitlement puro (ex.: `telegram_bot`) não tem endereço nem
    * token -- quem executa é o cloud link, com a credencial do `nextool_cloud`. Exigir os mesmos
    * campos faria a linha ser descartada e o direito nunca valer.
    *
    * Fail-CLOSED: sem linha, devolve null e o chamador recusa. Um entitlement que "passa quando não
    * existe" não é entitlement.
    *
    * **Não concede direito ao cloud link.** Foi a "segunda fonte" do `PluginNextoolCloudCreds::entitled()`
    * até o plano da auditoria de 2026-09-24 (decisão h, ME-05), que a removeu: o direito às funções de
    * nuvem vem só da licença. Fica como leitor da linha, para quem já o chamava.
    *
    * @return array{status:string, expires_at:string, grace_until:string}|null
    * @since 6.23.0 (managed-services-v3)
    */
   public static function getManagedEntitlement(string $service): ?array {
      $stored = Config::getConfigurationValues(self::MANAGED_SERVICES_CONTEXT);
      $raw = isset($stored[$service]) ? (string) $stored[$service] : '';
      if ($raw === '') {
         return null;
      }
      $data = json_decode($raw, true);
      if (!is_array($data)) {
         return null;
      }
      $status = isset($data['status']) ? (string) $data['status'] : '';
      if ($status === '') {
         return null;
      }

      return [
         'status'      => $status,
         'expires_at'  => isset($data['expires_at']) ? (string) $data['expires_at'] : '',
         'grace_until' => isset($data['grace_until']) ? (string) $data['grace_until'] : '',
      ];
   }

   /** Há credencial de serviço gerenciado entregue? (SEM decifrar o token -- barato p/ UI). */
   public static function hasManagedService(string $service): bool {
      $stored = Config::getConfigurationValues(self::MANAGED_SERVICES_CONTEXT);
      $raw = isset($stored[$service]) ? (string) $stored[$service] : '';
      if ($raw === '') {
         return false;
      }
      $data = json_decode($raw, true);

      return is_array($data) && !empty($data['api_url']) && !empty($data['instance_name']);
   }

   public static function setProvisioning(string $clientIdentifier, string $clientSecret): void {
      $clientIdentifier = trim($clientIdentifier);
      $clientSecret     = trim($clientSecret);

      // O identificador não é segredo: segue pelo Config do core (com histórico). O segredo vai cifrado e
      // direto na tabela (#305).
      if ($clientIdentifier !== '') {
         Config::setConfigurationValues(self::PROVISIONING_CONTEXT, ['client_identifier' => $clientIdentifier]);
      }
      if ($clientSecret !== '') {
         self::writeProvisioningSecret($clientSecret);
      }
   }

   /**
    * F1a -- persiste o client_identifier CUNHADO pelo servidor (enroll) em main_configs e invalida
    * o cache memoizado do request. Substitui a geração local: o identificador agora vem do
    * ContainerAPI. Só grava valor não-vazio (nunca apaga uma identidade existente por engano).
    */
   public static function setClientIdentifier(string $clientIdentifier): void {
      global $DB;
      $clientIdentifier = trim($clientIdentifier);
      if ($clientIdentifier === '' || !$DB->tableExists('glpi_plugin_nextool_main_configs')) {
         return;
      }
      $configObj = new self();
      if (!$configObj->getFromDB(1)) {
         // Registro base ausente (apagado à mão): o getConfig() o recria. O boot não garante mais
         // isso a cada requisição, então a garantia fica aqui, em quem grava.
         self::$cachedConfig = null;
         self::getConfig();
      }
      if ($configObj->getFromDB(1)) {
         $configObj->update([
            'id' => 1,
            'client_identifier' => $clientIdentifier,
            'date_mod' => date('Y-m-d H:i:s'),
         ]);
      }
      self::$cachedConfig = null; // invalida o memoize (armadilha do cache no mesmo request)
   }

   /**
    * Remove o vínculo de provisionamento persistido (ação "Desvincular
    * ambiente" -- reset intencional pelo cliente).
    */
   public static function clearProvisioning(): void {
      global $DB;
      if ($DB->tableExists('glpi_configs')) {
         $DB->delete('glpi_configs', ['context' => self::PROVISIONING_CONTEXT]);
      }
   }

   /**
    * "Desvincular ambiente": apaga o segredo onde quer que esteja (provisionamento inteiro e a cópia legada da
    * distribuição). Antes do #305 o desvincular só tirava a chave de um array e regravava; o `Config` do core
    * só grava as chaves que recebe, então a cópia da distribuição ficava e seguia valendo como reserva.
    */
   public static function forgetSecret(): void {
      self::clearProvisioning();
      self::deleteStoredSecret('plugin:nextool_distribution');
   }

   /**
    * Adota uma identidade server-issued NOVA descartando a antiga: limpa o provisioning
    * resiliente, persiste o novo par identifier+secret nos 3 lugares (main_configs, context
    * distribution, provisioning). Usada pelo re-enroll coordenado pelo servidor (sinal
    * re_enroll_required do /validate e re-enroll por substituição do bootstrap -- FREE órfão).
    */
   public static function adoptIdentity(string $newIdentifier, string $newSecret): void {
      $newIdentifier = trim($newIdentifier);
      $newSecret     = trim($newSecret);
      if ($newIdentifier === '' || $newSecret === '') {
         return;
      }
      self::clearProvisioning();
      self::setClientIdentifier($newIdentifier);
      self::setProvisioning($newIdentifier, $newSecret);
      // A cópia antiga do segredo na distribuição (ambiente não migrado) sairia do ar de qualquer forma; sem
      // apagá-la, ela seria o "segredo de reserva" lido no lugar de um provisionamento vazio.
      self::deleteStoredSecret('plugin:nextool_distribution');
      $dist = self::getDistributionSettings();
      $dist['client_identifier'] = $newIdentifier;
      self::saveDistributionValues($dist);
   }

   /**
    * Texto vindo do servidor (mensagem de licença, motivo de recusa de download) antes de ir para a
    * tela: sem marcação e com tamanho limitado. As mensagens do GLPI são exibidas como HTML; sem isto,
    * uma resposta adulterada do servidor injetava marcação na sessão do administrador.
    */
   public static function plainServerText($text, int $max = 500): string {
      if (!is_scalar($text)) {
         return '';
      }
      $plain = str_replace(['<', '>'], '', strip_tags((string) $text));
      $plain = trim((string) preg_replace('/\s+/u', ' ', $plain));
      return function_exists('mb_substr') ? mb_substr($plain, 0, $max) : substr($plain, 0, $max);
   }

   /**
    * Domínio deste GLPI informado ao ContainerAPI (só identificação, nunca prova). O `url_base` vem primeiro:
    * vale também no cron e não muda conforme o endereço usado por quem fez a requisição. O $_SERVER é a
    * reserva de quem não configurou o `url_base`.
    */
   public static function serverDomain(): string {
      $domain = '';
      if (!empty($GLOBALS['CFG_GLPI']['url_base'])) {
         $domain = (string) (parse_url((string) $GLOBALS['CFG_GLPI']['url_base'], PHP_URL_HOST) ?: '');
      }
      return $domain !== '' ? $domain : (string) ($_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? ''));
   }

   public static function getDistributionSettings() {
      $values = Config::getConfigurationValues('plugin:nextool_distribution');
      $updated = [];

      $baseUrl  = isset($values['base_url']) ? trim((string)$values['base_url']) : '';
      if ($baseUrl === '') {
         $baseUrl = self::DEFAULT_CONTAINERAPI_BASE_URL;
         $updated['base_url'] = $baseUrl;
      }

      $clientIdentifier = isset($values['client_identifier']) ? trim((string)$values['client_identifier']) : '';
      if ($clientIdentifier === '') {
         $globalConfig = self::getConfig();
         if (isset($globalConfig['client_identifier'])) {
            $clientIdentifier = trim((string)$globalConfig['client_identifier']);
         }
      }

      if ($clientIdentifier !== '' && ($values['client_identifier'] ?? '') !== $clientIdentifier) {
         $updated['client_identifier'] = $clientIdentifier;
      }

      if (!empty($updated)) {
         self::saveDistributionValues(array_merge($values, $updated));
         $values = array_merge($values, $updated);
      }

      // Cópia legada (ambiente que ainda não passou pela migração do #305): só vale sem provisionamento.
      $clientSecret = self::openSecret((string) ($values['client_secret'] ?? ''));

      // Provisionamento persistido é a FONTE DE VERDADE do segredo HMAC e do
      // identifier: sobrevive ao uninstall, então reinstalar no mesmo domínio
      // reusa o segredo (evita o 409 do bootstrap). Sobrescreve os valores do
      // context 'distribution' quando presentes. Fallback para distribution
      // mantém compat com ambientes ainda não migrados.
      $provisioning = self::getProvisioning();
      if ($provisioning['client_identifier'] !== '') {
         $clientIdentifier = $provisioning['client_identifier'];
      }
      if ($provisioning['client_secret'] !== '') {
         $clientSecret = $provisioning['client_secret'];
      }

      return [
         'base_url'  => $baseUrl,
         'client_identifier' => $clientIdentifier,
         'client_secret' => $clientSecret,
      ];
   }
}

// GLPI 12 tipou `$rightname` no core (fatal se a redeclaracao nao tiver o tipo); no 10/11 o tipo
// e fatal. A unica declaracao valida nos 3 majors e condicional: mesmo corpo (trait), so a
// propriedade muda. Trait com a propriedade NAO serve (conflito de composicao, medido em 2026-10-08).
if (PluginNextoolCompat::typedRightname()) {
   class PluginNextoolConfig extends CommonDBTM implements PluginNextoolConfigConstants {
      use PluginNextoolConfigBody;
      public static string $rightname = 'config';
   }
} else {
   class PluginNextoolConfig extends CommonDBTM implements PluginNextoolConfigConstants {
      use PluginNextoolConfigBody;
      public static $rightname = 'config';
   }
}
