<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - License Validator
 * -------------------------------------------------------------------------
 * Validador de licença do NexTool Solutions (plugin operacional).
 *
 * Responsável por:
 * - Ler configuração de licença/endpoints
 * - Decidir quando usar cache ou chamar a API remota (ContainerAPI)
 * - Atualizar o cache local (tabela glpi_plugin_nextool_main_license_config)
 * - Registrar tentativas (log unificado glpi_plugin_nextool_main_logs, log_type = validation)
 *
 * A decisão de bloqueio/desativação de módulos é aplicada em outras
 * camadas (ModuleManager / UI), com base no snapshot retornado.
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

require_once NEXTOOL_PHP_DIR . '/inc/logmaintenance.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/validationattempt.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/hmacsignaturetrait.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/entitlementtoken.class.php';

class PluginNextoolLicenseValidator {

   use PluginNextoolHmacSignatureTrait;

   /**
    * Aliases de tipos de licença legados → tipos atuais (espelho do PlanNormalizer do ContainerAPI).
    * Tipos atuais (2026-11): ANUAL, CORTESIA, DEMONSTRACAO, DESENVOLVIMENTO, PATROCINADOR. FREE não é tipo de
    * licença: é o estado do ambiente sem licença paga, e segue chegando do servidor nesse papel.
    * ENTERPRISE vira ANUAL (não DESENVOLVIMENTO) de propósito: só o tipo Desenvolvimento libera módulos DEV.
    */
   private const PLAN_ALIASES = [
      'STARTER'    => 'DESENVOLVIMENTO',
      'PRO'        => 'ANUAL',
      'LICENCIADO' => 'ANUAL',
      'ENTERPRISE' => 'ANUAL',
   ];

   /** Tipo de licença que libera todos os módulos, inclusive os DEV. */
   public const PLAN_DEV = 'DESENVOLVIMENTO';

   /**
    * F2 -- capabilities anunciadas ao ContainerAPI (header X-Nextool-Caps). `entitlement-v1` =
    * este plugin verifica o token de entitlement (Ed25519, offline) e trata metadata vazia na
    * negação sem quebrar. Gate de compatibilidade por capability (nunca por versão numérica).
    * `managed-services-v2` = conhece o serviço `whatsapp_cerebro` (WhatsApp gerenciado pelo servidor
    * de atendimento, desenho v1 do whatsappbot) e guarda o `provider` de cada serviço.
    * `managed-services-v3` = conhece o vínculo do **cloud link** (`nextool_cloud`, com segredo) e
    * entitlements SEM token (`telegram_bot`). Só quem anuncia v3 recebe esses dois blocos: sem a
    * capability, o ContainerAPI não os entrega, e uma base antiga nunca vê chave que não sabe usar.
    * `cloud-link-v1.1` = fala o contrato 1.1 do cloud link (kid e ressincronização, estado do destino,
    * anúncio de capacidades, motivo depois da assinatura, resumo de saúde no /validate). É o piso do
    * primeiro cliente (K6 do plano da auditoria de 2026-09-24): com a flag ligada no ContainerAPI, só
    * quem anuncia recebe o `nextool_cloud`. Base sem ela perde o bloco, e omitir o bloco APAGA a
    * credencial local: ligar a flag só depois de os ambientes com vínculo estarem nesta base.
    * `ai-credits-v1` = guarda o bloco `ai_credits` do /validate (saldo de créditos de IA do AI Assist gerenciado,
    * sem dado pessoal; `persistAiCredits()`/`getAiCredits()`).
    * `entitlement-proof-v1` = verifica e guarda a prova assinada do mapa de direito por módulo
    * (`modules_entitlement_token`), usada para decidir a ativação de módulo pago. Capabilities de MÓDULO entram por
    * `PluginNextoolBaseModule::extraCapabilities()` e são somadas em `capabilities()`.
    */
   public const NEXTOOL_CAPABILITIES = 'entitlement-v1,managed-services-v1,managed-services-v2,managed-services-v3,cloud-link-v1.1,ai-credits-v1,entitlement-proof-v1';

   /** Contexto GLPI do bloco `ai_credits` do /validate (saldo de créditos de IA, AI Assist gerenciado). */
   public const AI_CREDITS_CONTEXT = 'plugin:nextool_ai_credits';

   /**
    * Contexto GLPI do bloco `ecosystem_stats` do /validate: os números públicos do ecossistema (ambientes,
    * países, downloads, artigos), os mesmos da home do site. O portal os calcula uma vez por dia e a
    * ContainerAPI os repassa; a guia Sobre mostra o que tiver (`persistEcosystemStats()`/`getEcosystemStats()`).
    */
   public const ECOSYSTEM_STATS_CONTEXT = 'plugin:nextool_ecosystem_stats';

   /**
    * `X-Nextool-Caps` completo: as da base + as que os módulos ATIVOS anunciam (`extraCapabilities()`), sem repetir.
    * Falha de um módulo não derruba o /validate: vai só a lista da base.
    */
   public static function capabilities(): string {
      $caps = explode(',', self::NEXTOOL_CAPABILITIES);
      try {
         require_once NEXTOOL_PHP_DIR . '/inc/modulemanager.class.php';
         foreach ((array) PluginNextoolModuleManager::getInstance()->getActiveModules() as $module) {
            if (!is_object($module) || !method_exists($module, 'extraCapabilities')) {
               continue;
            }
            foreach ((array) $module->extraCapabilities() as $cap) {
               $cap = (string) $cap;
               if (preg_match('/^[a-z0-9][a-z0-9.-]{1,40}$/', $cap) && !in_array($cap, $caps, true)) {
                  $caps[] = $cap;
               }
            }
         }
      } catch (\Throwable $e) {
         // só a lista da base
      }
      return implode(',', $caps);
   }

   /**
    * Namespaces de configuração persistidos via Config::setConfigurationValues por este validator.
    * Útil para uninstall do plugin (limpar todos os namespaces de uma vez).
    */
   public const CONFIG_NAMESPACES = [
      'plugin:nextool_billing',
      'plugin:nextool_entitlement',
      'plugin:nextool_core_update',
      'plugin:nextool_managed_services',
      'plugin:nextool_comm_state',
   ];

   /** Chave do mapa de direitos por item pago, no contexto do token de entitlement. */
   private const ENTITLEMENT_KEY = 'modules_entitlement';

   /**
    * Quando o mapa foi confirmado pela última vez por uma resposta com `valid=true` (epoch). É dele
    * que conta a validade do direito local às funções de nuvem. '0' = invalidado (perda de licença).
    */
   public const ENTITLEMENT_SYNCED_AT_KEY = 'modules_entitlement_synced_at';

   /**
    * Marcador de MAPA COMPLETO na resposta do /validate (campo do nível de cima, JSON `true`).
    *
    * Com ele, o `modules_entitlement` da mesma resposta é a lista inteira dos itens pagos que este
    * ambiente enxerga: chave ausente não tem direito, e o mapa vazio revoga tudo. Sem ele (servidor
    * até o N6 do plano, ou resposta degradada), o mapa vazio é tratado como falha do servidor e não
    * apaga nada -- o ContainerAPI devolve `[]` quando não consegue montar o mapa.
    */
   public const ENTITLEMENT_COMPLETE_FLAG = 'modules_entitlement_complete';

   /**
    * Encapsula Config::setConfigurationValues + try/catch + log de falha.
    * Logs vão para o arquivo plugin_nextool com prefixo do label.
    */
   /**
    * Fuso da instância (nextool-dev#265): o do GLPI quando o admin ativou os fusos (`$CFG_GLPI['timezone']`), senão
    * o do PHP. Só identificador IANA válido ("America/Bogota"); qualquer outra coisa não vai.
    */
   private static function instanceTimezone(): string {
      $tz = (string) ($GLOBALS['CFG_GLPI']['timezone'] ?? '');
      if ($tz === '' || $tz === '0') {
         $tz = date_default_timezone_get();
      }
      return in_array($tz, timezone_identifiers_list(), true) ? $tz : '';
   }

   /**
    * Mapa {locale: texto} do catálogo (nextool-dev#262) em JSON, só com locale no formato `xx_YY` e texto sem tags,
    * cortado em $max. Nada válido = null (a exibição cai no nome/descrição únicos).
    */
   private static function i18nMapJson($value, int $max): ?string {
      if (!is_array($value)) {
         return null;
      }
      $out = [];
      foreach ($value as $locale => $text) {
         if (!is_string($locale) || preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale) !== 1 || !is_scalar($text)) {
            continue;
         }
         $text = trim(strip_tags((string) $text));
         if ($text !== '') {
            $out[$locale] = mb_substr($text, 0, $max);
         }
      }
      return $out !== [] ? json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
   }

   /**
    * Notas da versão (seção do CHANGELOG do módulo, vinda do catálogo): texto puro, com as quebras de linha, sem
    * marcação HTML nem caracteres de controle, cortado em 8000 caracteres. Vazio ou inválido = null.
    */
   private static function releaseNotesText($value): ?string {
      if (!is_string($value)) {
         return null;
      }
      $value = str_replace(["\r\n", "\r"], "\n", strip_tags($value));
      $value = trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $value));
      return $value !== '' ? mb_substr($value, 0, 8000) : null;
   }

   /**
    * Igual ao i18nMapJson, para listas: {locale: [linha, ...]} (destaques do card). Até 10 linhas
    * por idioma, cada uma cortada em $max; idioma sem linha válida sai do mapa.
    */
   private static function i18nListMapJson($value, int $max): ?string {
      if (!is_array($value)) {
         return null;
      }
      $out = [];
      foreach ($value as $locale => $lines) {
         if (!is_string($locale) || preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale) !== 1 || !is_array($lines)) {
            continue;
         }
         $clean = [];
         foreach (array_slice(array_values($lines), 0, 10) as $line) {
            $line = is_scalar($line) ? trim(strip_tags((string) $line)) : '';
            if ($line !== '') {
               $clean[] = mb_substr($line, 0, $max);
            }
         }
         if ($clean !== []) {
            $out[$locale] = $clean;
         }
      }
      return $out !== [] ? json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
   }

   private static function persistConfig(string $namespace, array $values, string $logLabel): void {
      try {
         // GLPI 10: os valores vêm do servidor (e-mail da conta, URL, JSON) e o Config::add/update não escapa; um
         // apóstrofo (`o'brien@x.com`) derrubava a gravação em silêncio (SQL 1064 só no sql-errors.log).
         Config::setConfigurationValues($namespace, PluginNextoolDbCompat::row($values));
         // quem lê o contexto com memo (vínculo e direito do cloud link) passa a ver o valor novo
         PluginNextoolConfig::forgetConfigContext($namespace);
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            'LicenseValidator: falha ao persistir %s - %s',
            $logLabel,
            $e->getMessage()
         ) . "\n");
      }
   }

   /**
    * Guarda o bloco `ai_credits` do /validate (só campos conhecidos, escalares) e a hora da sincronização.
    */
   private static function persistAiCredits(array $block): void {
      $permitidas = ['balance_micros', 'reserved_micros', 'available_micros', 'free_remaining_micros', 'free_granted',
         'currency', 'purchase_url', 'trial', 'ever_credited',
         // Próximo vencimento dos créditos (lote aberto mais antigo; ContainerAPI 2026-11-09): o AI Assist mostra ao lado do saldo.
         'next_expiry_at', 'next_expiry_micros'];
      $limpo = [];
      foreach ($permitidas as $k) {
         if (array_key_exists($k, $block) && (is_scalar($block[$k]) || $block[$k] === null)) {
            $limpo[$k] = $block[$k];
         }
      }
      $json = json_encode($limpo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if ($json === false) {
         return;
      }
      self::persistConfig(self::AI_CREDITS_CONTEXT, ['ai_credits' => $json, 'synced_at' => (string) time()], 'ai_credits');
   }

   /**
    * Último bloco `ai_credits` recebido, com `synced_at` (epoch). null = nunca recebido (base recém-atualizada,
    * servidor sem a política ligada). Valores em micro-BRL (1000000 = R$ 1,00).
    *
    * @return array<string,mixed>|null
    */
   public static function getAiCredits(): ?array {
      $values = Config::getConfigurationValues(self::AI_CREDITS_CONTEXT, ['ai_credits', 'synced_at']);
      $raw = (string) ($values['ai_credits'] ?? '');
      if ($raw === '') {
         return null;
      }
      $decoded = json_decode($raw, true);
      if (!is_array($decoded)) {
         return null;
      }
      $decoded['synced_at'] = (int) ($values['synced_at'] ?? 0);
      return $decoded;
   }

   /**
    * Guarda o bloco `ecosystem_stats` do /validate: só contadores inteiros não negativos das chaves
    * conhecidas e a data de cálculo (texto curto). Bloco sem nada aproveitável não apaga o anterior.
    *
    * @param array<string,mixed> $block
    */
   public static function persistEcosystemStats(array $block): void {
      $limpo = [];
      foreach (['ambientes', 'paises', 'downloads', 'artigos'] as $k) {
         if (isset($block[$k]) && is_numeric($block[$k]) && (int) $block[$k] >= 0) {
            $limpo[$k] = (int) $block[$k];
         }
      }
      if (isset($block['atualizado_em']) && is_string($block['atualizado_em']) && trim($block['atualizado_em']) !== '') {
         $limpo['atualizado_em'] = mb_substr(trim($block['atualizado_em']), 0, 40);
      }
      if ($limpo === []) {
         return;
      }
      $json = json_encode($limpo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if ($json === false) {
         return;
      }
      self::persistConfig(self::ECOSYSTEM_STATS_CONTEXT, ['ecosystem_stats' => $json, 'synced_at' => (string) time()], 'ecosystem_stats');
   }

   /**
    * Último bloco `ecosystem_stats` recebido (`ambientes`, `paises`, `downloads`, `artigos`, `atualizado_em`),
    * com `synced_at` (epoch). null = nunca recebido (servidor antigo ou ambiente que ainda não validou).
    *
    * @return array<string,mixed>|null
    */
   public static function getEcosystemStats(): ?array {
      $values = Config::getConfigurationValues(self::ECOSYSTEM_STATS_CONTEXT, ['ecosystem_stats', 'synced_at']);
      $raw = (string) ($values['ecosystem_stats'] ?? '');
      if ($raw === '') {
         return null;
      }
      $decoded = json_decode($raw, true);
      if (!is_array($decoded)) {
         return null;
      }
      $decoded['synced_at'] = (int) ($values['synced_at'] ?? 0);
      return $decoded;
   }

   /**
    * Item 6 -- a URL da plataforma é controlada pelo servidor (campo read-only no plugin). Adota o
    * platform_url recebido no /validate SE for https válido (defesa contra redirecionamento indevido)
    * e diferente do atual. Atualiza a base_url do context plugin:nextool_distribution.
    */
   private static function adoptPlatformUrl(string $url): void {
      $url = rtrim(trim($url), '/');
      if (!PluginNextoolConfig::isHttpsUrl($url)) {
         return;
      }
      $dist = Config::getConfigurationValues('plugin:nextool_distribution');
      $current = isset($dist['base_url']) ? rtrim(trim((string) $dist['base_url']), '/') : '';
      if ($url === $current) {
         return;
      }
      $dist['base_url'] = $url;
      self::persistConfig('plugin:nextool_distribution', $dist, 'platform_url');
      Toolbox::logInFile('plugin_nextool', sprintf('LicenseValidator: platform_url adotada do servidor: %s', $url) . "\n");
   }

   /**
    * Persiste o bloco managed_services do /validate no context plugin:nextool_managed_services.
    * 1 chave por serviço (ex.: 'whatsapp' <- whatsapp_instance), valor JSON com o token CIFRADO
    * via PluginNextoolSecretVault (fail-secure: encrypt() vazio NUNCA sobrescreve um token bom).
    * Serviço ausente do bloco é removido (sem instância = sem credencial local).
    */
   private static function persistManagedServices(array $services): void {
      require_once NEXTOOL_PHP_DIR . '/inc/secretvault.class.php';
      require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';

      $context = PluginNextoolConfig::MANAGED_SERVICES_CONTEXT;
      $stored = Config::getConfigurationValues($context);

      // Mapa bloco-do-servidor -> chave local do serviço. `nexsuite_license` (#250): licença
      // NexBot gerenciada pelo portal -- api_url = backend, instance_name = license key,
      // instance_token = license secret (cifrado pelo SecretVault como o token da Evolution).
      // `whatsapp_cerebro` (managed-services-v2): servidor de atendimento do whatsappbot --
      // api_url = hub, instance_name = ambiente_id, instance_token = api_secret.
      // `nextool_cloud` (managed-services-v3): vínculo do CLOUD LINK -- api_url = hub,
      // instance_name = ambiente, instance_token = api_secret (do qual a base deriva o `inbound`).
      // `telegram_bot` (managed-services-v3): entitlement PURO, sem token. Não é mais entregue
      // (ContainerAPI, 2026-09-24) e deixou de valer como direito (decisão h do plano da auditoria de
      // 2026-09-24): segue no mapa só para a cópia antiga que tenha sobrado ser apagada, pela regra de
      // ausência abaixo.
      $map = [
         'whatsapp_instance' => 'whatsapp',
         'nexsuite_license'  => 'nexsuite',
         'whatsapp_cerebro'  => 'whatsapp_cerebro',
         'nextool_cloud'     => 'nextool_cloud',
         'telegram_bot'      => 'telegram_bot',
      ];
      $now = time();

      foreach ($map as $serverKey => $localKey) {
         if (!isset($services[$serverKey]) || !is_array($services[$serverKey])) {
            // Sem instância deste serviço -> remover credencial local (se houver).
            if (array_key_exists($localKey, $stored)) {
               self::persistConfig($context, [$localKey => ''], 'managed_services clear ' . $localKey);
            }
            continue;
         }

         $svc = $services[$serverKey];
         $plainToken = isset($svc['instance_token']) ? (string) $svc['instance_token'] : '';

         $encryptedToken = '';
         if ($plainToken !== '') {
            $encryptedToken = PluginNextoolSecretVault::encrypt($plainToken);
            if ($encryptedToken === '') {
               // Vault indisponível (GLPIKey/sodium): preserva o token anterior em vez de
               // gravar vazio/claro. NUNCA persistir o token em claro.
               $previous = self::decodeStoredManagedService((string) ($stored[$localKey] ?? ''));
               $encryptedToken = (string) ($previous['instance_token'] ?? '');
               Toolbox::logInFile('plugin_nextool',
                  '[SECURITY] managed_services: SecretVault indisponível; token anterior preservado (' . $localKey . ")\n");
            }
         }

         $apiUrl = isset($svc['api_url']) ? (string) $svc['api_url'] : '';
         if ($localKey === 'nextool_cloud' && $apiUrl !== '' && !PluginNextoolConfig::isHttpsUrl($apiUrl)) {
            // Vínculo do cloud link só com https (auditoria de 2026-09-24, LO-03): para esse endereço vão
            // os pedidos assinados e o token do bot. O bloco é gravado sem o endereço, o que desliga o
            // vínculo (getManagedService exige api_url) -- manter a cópia anterior deixaria valendo um
            // vínculo que o servidor acabou de mudar. O valor não vai para o log.
            Toolbox::logInFile('plugin_nextool',
               "[SECURITY] managed_services: api_url do nextool_cloud recusado (exige https); vinculo desligado ate o servidor entregar um endereco valido\n");
            $apiUrl = '';
         }

         $payload = [
            'status'         => isset($svc['status']) ? (string) $svc['status'] : '',
            'api_url'        => $apiUrl,
            'instance_name'  => isset($svc['instance_name']) ? (string) $svc['instance_name'] : '',
            'instance_token' => $encryptedToken,
            'expires_at'     => isset($svc['expires_at']) ? (string) $svc['expires_at'] : '',
            'grace_until'    => isset($svc['grace_until']) ? (string) $svc['grace_until'] : '',
            'renewal_url'    => isset($svc['renewal_url']) ? (string) $svc['renewal_url'] : '',
            // managed-services-v2: quem está atrás do serviço (evolution | nexsuite | uzapi | waba | pending).
            // Filtrado: o valor vai para tela e decisão de transporte nos módulos.
            'provider'       => (isset($svc['provider']) && preg_match('/^[a-z_]{1,32}$/', (string) $svc['provider']))
                                   ? (string) $svc['provider'] : '',
            'updated_at'     => date('c', $now),
            // Última confirmação do servidor: é dela que conta a validade local da credencial do cloud
            // link (PluginNextoolCloudCreds::isActive). Epoch, para não depender de fuso.
            'synced_at'      => $now,
         ];

         self::persistConfig($context, [$localKey => json_encode($payload, JSON_UNESCAPED_SLASHES)], 'managed_services ' . $localKey);
      }

      // Cloud link (contrato 1.1, §2.13.2): se a entrega mudou o vínculo desde a última declaração
      // aceita (chave nova, reativação, ambiente novo), a base redeclara o endereço logo depois da
      // resposta deste pedido, inclusive no Sincronizar; se o vínculo foi suspenso ou revogado, esquece
      // a declaração, para a reativação redeclarar. Sem isso, desfazer uma revogação (chave nova, mesmo
      // ambiente) deixava o cérebro sem destino até alguém mudar a URL.
      try {
         require_once NEXTOOL_PHP_DIR . '/inc/cloudclient.class.php';
         PluginNextoolCloudClient::afterCredentialSync();
      } catch (\Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: falha ao conferir a declaracao do cloud link - ' . get_class($e) . "\n");
      }
   }

   // REMOVIDO em 6.23.0: `clearManagedServices()`, que limpava o contexto INTEIRO quando o
   // `/validate` respondia sem o bloco `managed_services`. Virou revogação silenciosa quando o
   // ContainerAPI ganhou caminhos que omitem o bloco tendo a feature (kill-switch e catch
   // fail-soft) -- ver o comentário em validateLicense(). A revogação legítima passou a chegar
   // como bloco PRESENTE e vazio, tratada pelo `persistManagedServices()`, que limpa serviço a
   // serviço. Não reintroduzir: limpar tudo por ausência apaga credencial boa de outros serviços.

   /** Decodifica um valor armazenado do context managed_services ('' -> []). */
   private static function decodeStoredManagedService(string $raw): array {
      if ($raw === '') {
         return [];
      }
      $decoded = json_decode($raw, true);
      return is_array($decoded) ? $decoded : [];
   }

   /**
    * Normaliza nome de plano, convertendo aliases legados para os nomes atuais.
    */
   public static function normalizePlan(?string $plan): ?string {
      if ($plan === null) {
         return null;
      }
      $upper = strtoupper(trim($plan));
      return self::PLAN_ALIASES[$upper] ?? $upper;
   }

   /**
    * O tipo de licença (já normalizado ou não) é Desenvolvimento? Ponto único da regra "módulo DEV só no
    * tipo Desenvolvimento" (antes repetida como `=== 'DESENVOLVIMENTO'` em 6 lugares).
    */
   public static function isDevPlan(?string $plan): bool {
      return self::normalizePlan($plan) === self::PLAN_DEV;
   }

   /**
    * Valida a licença atual
    *
    * @param array $options
    *   - force_refresh (bool): ignora cache e força chamada à API
    *   - context (array): informações adicionais (ex: módulos sendo usados)
    *
    * @return array
    *   - valid (bool)
    *   - message (string)
    *   - allowed_modules (array)
    *   - source (string) cache|remote|error
    *   - http_code (int|null)
    *   - response_time_ms (int|null)
    *   - consecutive_failures (int)
    */
   public static function validateLicense(array $options = []) {
      global $DB;

      $force_refresh = !empty($options['force_refresh']);
      // Ação MANUAL explícita do admin fura o backoff de auth (mas o resultado é
      // registrado). Cron/polling/fluxos automáticos nunca passam bypass (issue #243).
      $bypassCommBackoff = !empty($options['bypass_comm_backoff']);
      if (PluginNextoolConfig::isDebugEnabled()) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[DEBUG] [LicenseValidator] validateLicense() force_refresh=%s\n",
            $force_refresh ? 'true' : 'false'
         ));
      }
      $context       = isset($options['context']) && is_array($options['context'])
         ? $options['context']
         : [];

      // Pequena manutenção preventiva dos logs (limpa registros antigos a cada 12h)
      PluginNextoolLogMaintenance::maybeRun();

      // Config global do plugin (client_identifier, endpoint padrão)
      $globalConfig = PluginNextoolConfig::getConfig();
      $clientId     = $globalConfig['client_identifier'] ?? null;
      $globalEndpoint = null;
      $distributionSettings = PluginNextoolConfig::getDistributionSettings();
      $distributionBaseUrl = isset($distributionSettings['base_url'])
         ? trim((string) $distributionSettings['base_url'])
         : '';
      $distributionClientIdentifier = isset($distributionSettings['client_identifier'])
         ? trim((string) $distributionSettings['client_identifier'])
         : '';
      $distributionClientSecret = isset($distributionSettings['client_secret'])
         ? trim((string) $distributionSettings['client_secret'])
         : '';
      if ($distributionClientIdentifier === '' && !empty($clientId)) {
         $distributionClientIdentifier = trim((string) $clientId);
      }
      if ($distributionClientIdentifier !== '') {
         $clientId = $distributionClientIdentifier;
      }

      // Config específica de licença (tabela nova)
      $licenseConfig = PluginNextoolLicenseConfig::getDefaultConfig();

      $licenseKey = $licenseConfig['license_key'] ?? null;
      $plan       = self::normalizePlan($licenseConfig['plan'] ?? null);
      $apiEndpoint = null;
      $apiSecret   = null;
      $useDistributionValidation = $distributionBaseUrl !== ''
         && $distributionClientIdentifier !== ''
         && $distributionClientSecret !== '';
      if ($useDistributionValidation) {
         $apiEndpoint = rtrim($distributionBaseUrl, '/') . '/api/licensing/validate';
         $apiSecret   = $distributionClientSecret;
      }

      // Valida pré-condições mínimas
      // Para permitir registro de ambiente mesmo sem chave de licença,
      // apenas o endpoint é obrigatório. O identificador do ambiente é desejável,
      // mas sua ausência não deve impedir o uso em modo FREE tier.
      $origin     = isset($context['origin']) ? (string)$context['origin'] : '';
      $requestedModules = isset($context['requested_modules']) && is_array($context['requested_modules'])
         ? $context['requested_modules']
         : null;

      $userId = null;
      if (class_exists('Session')) {
         $userId = Session::getLoginUserID();
      }

      $logBase = [
         'origin'            => $origin,
         'requested_modules' => $requestedModules,
         'client_identifier' => $clientId,
         'plan'              => $plan,
         'force_refresh'     => $force_refresh ? 1 : 0,
         'user_id'           => $userId,
         'cache_hit'         => 0,
      ];

      $recordAttempt = function(array $payload) use (&$logBase, $context) {
         if (!self::shouldLogAttempt($context)) {
            return;
         }
         PluginNextoolValidationAttempt::logAttempt(array_merge($logBase, $payload));
      };

      if (!$licenseKey && $plan !== 'FREE') {
         $plan = 'FREE';
      }

      // Segredo gravado que não abre (glpicrypt.key trocado, #305): NÃO é "ambiente sem segredo". O ramo local
      // abaixo gravaria cached_modules=[] com valid=true e rebaixaria os módulos pagos sem sinal de falha.
      // Devolve o estado em cache, sem gravar nada (mesmo contrato do backoff), até o segredo voltar a abrir.
      if (empty($apiEndpoint) && $distributionBaseUrl !== '' && $distributionClientIdentifier !== ''
          && $distributionClientSecret === '' && PluginNextoolConfig::isSecretUnreadable()) {
         $cachedModules = [];
         if (!empty($licenseConfig['cached_modules'])) {
            $decoded = json_decode((string) $licenseConfig['cached_modules'], true);
            if (is_array($decoded)) {
               $cachedModules = $decoded;
            }
         }
         $lastResultCached = isset($licenseConfig['last_validation_result'])
            && (int) $licenseConfig['last_validation_result'] === 1;
         return [
            'valid'               => $lastResultCached,
            'message'             => PluginNextoolConfig::unreadableSecretMessage(),
            'allowed_modules'     => $lastResultCached ? $cachedModules : [],
            'source'              => 'secret_unreadable',
            'http_code'           => null,
            'response_time_ms'    => null,
            'consecutive_failures'=> (int) ($licenseConfig['consecutive_failures'] ?? 0),
            'license_status'      => $licenseConfig['license_status'] ?? null,
            'expires_at'          => $licenseConfig['expires_at'] ?? null,
            'warnings'            => [],
            'plan'                => $plan ?? 'FREE',
            'licenses'            => [],
            'error_code'          => 'secret_unreadable',
         ];
      }

      if (empty($apiEndpoint)) {
         $hasLicense = !empty($licenseKey);
         $message = $hasLicense
            ? __('Validação local concluída: licença registrada. O ContainerAPI confirmará esta chave durante o download de módulos.', 'nextool')
            : __('Validação local concluída: nenhuma chave informada. O ContainerAPI manterá este ambiente no modo FREE até que uma licença seja aplicada.', 'nextool');

         $recordAttempt([
            'result'           => true,
            'message'          => $message,
            'http_code'        => null,
            'response_time_ms' => null,
         ]);

         $state = [
            'plan'             => $plan,
            'license_status'   => $hasLicense
               ? ($licenseConfig['license_status'] ?? null)
               : null,
            'warnings'         => [],
            'licenses'         => [],
         ];

         self::updateLicenseCache(
            $licenseConfig,
            $licenseKey,
            $plan,
            null,
            null,
            true,
            $message,
            [],
            $state
         );

         return [
            'valid'               => true,
            'message'             => $message,
            'allowed_modules'     => [],
            'source'              => 'local',
            'http_code'           => null,
            'response_time_ms'    => null,
            'consecutive_failures'=> 0,
            'plan'                => $plan,
            'license_status'      => $state['license_status'],
         ];
      }

      // Verifica cache (última validação bem-sucedida recente)
      $now        = time();
      $cache_ttl  = 24 * 60 * 60; // 24h
      $lastResult = isset($licenseConfig['last_validation_result'])
         ? (int)$licenseConfig['last_validation_result']
         : null;
      $lastDate   = !empty($licenseConfig['last_validation_date'])
         ? strtotime($licenseConfig['last_validation_date'])
         : null;
      $origin     = isset($context['origin']) ? (string)$context['origin'] : '';

      // IMPORTANTE:
      // - Para chamadas gerais (ex.: instalação de módulo), podemos reutilizar o cache de 24h.
      // - Para o snapshot da tela de configuração (origin = config_status), queremos SEMPRE
      //   refletir o estado mais recente de contrato/status retornado pelo administrativo.
      if (
         !$force_refresh
         && $origin !== 'config_status'
         && $lastResult === 1
         && !empty($lastDate)
         && ($now - $lastDate) <= $cache_ttl
      ) {
         $modules = [];
         if (!empty($licenseConfig['cached_modules'])) {
            $decoded = json_decode($licenseConfig['cached_modules'], true);
            if (is_array($decoded)) {
               $modules = $decoded;
            }
         }

         $cachedWarnings = [];
         if (!empty($licenseConfig['warnings'])) {
            $decodedWarnings = json_decode($licenseConfig['warnings'], true);
            if (is_array($decodedWarnings)) {
               $cachedWarnings = $decodedWarnings;
            }
         }

         $cachedLicenses = [];
         if (!empty($licenseConfig['licenses_snapshot'])) {
            $decodedLicenses = json_decode($licenseConfig['licenses_snapshot'], true);
            if (is_array($decodedLicenses)) {
               $cachedLicenses = $decodedLicenses;
            }
         }

         return [
            'valid'               => true,
            'message'             => !empty($licenseConfig['last_validation_message'])
               ? $licenseConfig['last_validation_message']
               : __('Licença válida (cache recente)', 'nextool'),
            'allowed_modules'     => $modules,
            'source'              => 'cache',
            'http_code'           => null,
            'response_time_ms'    => null,
            'consecutive_failures'=> (int)($licenseConfig['consecutive_failures'] ?? 0),
            'license_status'      => $licenseConfig['license_status'] ?? null,
            'expires_at'          => $licenseConfig['expires_at'] ?? null,
            'warnings'            => $cachedWarnings,
            'plan'                => $plan,
            'licenses'            => $cachedLicenses,
         ];
      }

      // Cache negativo: resultado no_license/inválido recente (10 min)
      // Evita spam de chamadas à API para ambientes sem licença ativa.
      $negative_cache_ttl = 10 * 60; // 10 minutos
      if (
         !$force_refresh
         && $origin !== 'config_status'
         && $lastResult === 0
         && !empty($lastDate)
         && ($now - $lastDate) <= $negative_cache_ttl
      ) {
         return [
            'valid'               => false,
            'message'             => !empty($licenseConfig['last_validation_message'])
               ? $licenseConfig['last_validation_message']
               : __('Sem licença ativa (cache recente)', 'nextool'),
            'allowed_modules'     => [],
            'source'              => 'negative_cache',
            'http_code'           => null,
            'response_time_ms'    => null,
            'consecutive_failures'=> (int)($licenseConfig['consecutive_failures'] ?? 0),
            'license_status'      => $licenseConfig['license_status'] ?? 'no_license',
            'expires_at'          => null,
            'warnings'            => [],
            'plan'                => $plan ?? 'FREE',
            'licenses'            => [],
         ];
      }

      // Monta payload para API
      // O domain sai do url_base do GLPI, não do $_SERVER: em contexto CLI (cron, console)
      // não existe HTTP_HOST e a telemetria ia sem domínio -- e é justamente o cron que
      // faz a maior parte das validações. Mesmo critério do distributionclient.
      $domain = PluginNextoolConfig::serverDomain();

      $clientInfo = [
         'plugin_version' => PluginNextoolConfig::getPluginVersion(),
         'glpi_version'   => defined('GLPI_VERSION') ? GLPI_VERSION : null,
         'php_version'    => PHP_VERSION,
      ];

      // nextool-dev#265 (decisão do owner, 2026-10-02): idioma PADRÃO da instância e fuso, para priorizar as
      // traduções dos módulos. Configuração da instância, nunca dado de usuário (a preferência de cada usuário em
      // $_SESSION['glpilanguage'] não é lida). O fuso desempata o GLPI instalado em inglês com usuários de outro
      // idioma. Servidor antigo ignora as chaves; nada muda na resposta.
      $instanceLanguage = (string) ($GLOBALS['CFG_GLPI']['language'] ?? '');
      if ($instanceLanguage !== '' && isset($GLOBALS['CFG_GLPI']['languages'][$instanceLanguage])) {
         $clientInfo['glpi_language'] = $instanceLanguage;
      }
      $instanceTimezone = self::instanceTimezone();
      if ($instanceTimezone !== '') {
         $clientInfo['timezone'] = $instanceTimezone;
      }

      // Só envia environment_id se tivermos um identificador gerado; se não tiver,
      // o administrativo ainda pode tratar o ambiente como FREE tier.
      if (!empty($clientId)) {
         $clientInfo['environment_id'] = $clientId;
      }

      $shouldSendLicenseKey = empty($clientId) && !empty($licenseKey);

      $payload = [
         'license_key' => $shouldSendLicenseKey ? $licenseKey : null,
         'domain'      => $domain,
         'action'      => 'validate',
         'client_info' => $clientInfo,
      ];

      // Métricas agregadas do anúncio antes do download (nextool-dev#283): o servidor soma por (AD, módulo, dia), sem
      // o ambiente, e devolve download_ad_metrics_ack; só então o que foi enviado é descontado.
      $sentDownloadAdMetrics = PluginNextoolDownloadAds::pendingMetrics();
      if ($sentDownloadAdMetrics !== []) {
         $payload['download_ad_metrics'] = $sentDownloadAdMetrics;
      }

      // Anexa estado local dos módulos (para futura sincronização de catálogo)
      if ($DB->tableExists('glpi_plugin_nextool_main_modules')) {
         $localModules = [];
         $iterator = $DB->request([
            'SELECT' => ['module_key', 'name', 'version', 'billing_tier', 'is_enabled', 'is_available'],
            'FROM'   => 'glpi_plugin_nextool_main_modules',
         ]);
         foreach ($iterator as $row) {
            $localModules[] = [
               'module_key'   => $row['module_key'],
               'name'         => $row['name'],
               'version'      => $row['version'],
               'billing_tier' => $row['billing_tier'] ?? null,
               'is_enabled'   => (int)($row['is_enabled'] ?? 0) === 1,
               'is_available' => array_key_exists('is_available', $row)
                  ? ((int)$row['is_available'] === 1)
                  : true,
            ];
         }

         if (!empty($localModules)) {
            $payload['modules'] = $localModules;
         }
      }

      // Informação opcional de contexto (ex: módulos que querem usar)
      if (!empty($context)) {
         $payload['context'] = $context;
      }

      // Cloud link (contrato 1.1, §2.13.5; auditoria ME-01): resumo de saúde do canal para a ficha
      // "Cloud link" do portal. Só existe com vínculo; a falha em montá-lo nunca atrapalha a validação.
      $saudeCloud = null;
      try {
         $saudeCloud = self::cloudLinkHealth();
      } catch (\Throwable $e) {
         $saudeCloud = null;
      }
      if ($saudeCloud !== null) {
         $payload['cloud_link_saude'] = [
            'ultima_entrada_aceita' => $saudeCloud['ultima_entrada_aceita'],
            // Objeto no JSON também quando vazio (`{}`, não `[]`).
            'recusas'               => (object) $saudeCloud['recusas'],
            'kid'                   => $saudeCloud['kid'],
            'desvio_relogio_s'      => $saudeCloud['desvio_relogio_s'],
         ];
      }

      $httpCode        = null;
      $responseTimeMs  = null;

      // Backoff de auth (issue #243) e de rede/5xx (#245): ambiente em 401
      // determinístico ou com o servidor caído NÃO martela -- devolve o estado em
      // cache até a janela abrir. Sem rede e SEM tentativa de validação no log (não
      // é um evento de comunicação).
      if ($useDistributionValidation && !$bypassCommBackoff
          && ($commSuppression = PluginNextoolCommBackoff::shouldSuppress()) !== null) {
         $cachedModules = [];
         if (!empty($licenseConfig['cached_modules'])) {
            $decoded = json_decode($licenseConfig['cached_modules'], true);
            if (is_array($decoded)) {
               $cachedModules = $decoded;
            }
         }
         $lastResultCached = isset($licenseConfig['last_validation_result'])
            ? ((int) $licenseConfig['last_validation_result'] === 1)
            : false;
         return [
            'valid'               => $lastResultCached,
            'message'             => sprintf(
               ($commSuppression['kind'] ?? 'auth') === 'network'
                  ? __('Comunicação com o servidor NexTool pausada após falhas de conexão. Nova tentativa automática em %d s.', 'nextool')
                  : __('Comunicação com o servidor NexTool pausada após falhas de autenticação. Nova tentativa automática em %d s.', 'nextool'),
               (int) $commSuppression['retry_in']
            ),
            'allowed_modules'     => $lastResultCached ? $cachedModules : [],
            'source'              => ($commSuppression['kind'] ?? 'auth') === 'network' ? 'network_backoff' : 'auth_backoff',
            'http_code'           => null,
            'response_time_ms'    => null,
            'consecutive_failures'=> (int) ($licenseConfig['consecutive_failures'] ?? 0),
            'license_status'      => $licenseConfig['license_status'] ?? null,
            'expires_at'          => $licenseConfig['expires_at'] ?? null,
            'warnings'            => [],
            'plan'                => $plan ?? 'FREE',
            'licenses'            => [],
            'error_code'          => $commSuppression['last_error_code'],
            'retry_in'            => (int) $commSuppression['retry_in'],
         ];
      }

      if ($useDistributionValidation) {
         $responseData = self::callDistributionLicenseAPI(
            $apiEndpoint,
            $distributionClientIdentifier,
            $distributionClientSecret,
            $payload,
            $httpCode,
            $responseTimeMs
         );

         // AUTO-CURA do secret stale (2026-08-06, caso real NX2-5d594ee2): quando o
         // provisionamento é resetado no servidor (suporte) ou o secret órfão morre,
         // TODA requisição assinada responde 401 com code=environment_not_provisioned
         // -- e o plugin ficava nesse 401 para sempre (só re-bootstrapa sem secret
         // local; reinstalar preserva o secret morto por design). Aqui: limpa o
         // secret local (identifier PRESERVADO), re-bootstrapa na hora -- o servidor
         // sem secret re-provisiona o MESMO identifier -- e repete a validação UMA vez.
         if ($httpCode === 401
             && is_array($responseData)
             && (($responseData['code'] ?? '') === 'environment_not_provisioned')) {
            $healedSecret = self::healStaleSecret($distributionBaseUrl, $distributionClientIdentifier);
            if ($healedSecret !== null) {
               $distributionClientSecret = $healedSecret['secret'];
               if ($healedSecret['identifier'] !== $distributionClientIdentifier) {
                  // Re-enroll por substituição (FREE órfão): o servidor cunhou identidade nova.
                  $distributionClientIdentifier = $healedSecret['identifier'];
                  $clientId = $healedSecret['identifier'];
               }
               $responseData = self::callDistributionLicenseAPI(
                  $apiEndpoint,
                  $distributionClientIdentifier,
                  $distributionClientSecret,
                  $payload,
                  $httpCode,
                  $responseTimeMs
               );
            }
         }
      } else {
         $responseData = self::callValidationAPI($apiEndpoint, $apiSecret, $payload, $httpCode, $responseTimeMs);
      }

      // Resposta sem veredito (rede, 5xx, 429, 2xx que não é do /validate) segue o caminho da falha de
      // comunicação mesmo quando traz corpo JSON (nextool-dev#333). Só vale no ContainerAPI: o endpoint
      // legado já devolve null fora do 2xx.
      $commFailure = $responseData === null
         || ($useDistributionValidation && self::isCommFailure($httpCode, $responseData));

      // Classifica o resultado FINAL da comunicação (depois da auto-cura) para o
      // backoff (#243) e a linha de estado do hero (#244). Rede/5xx não sobe escada.
      // O 429 fica fora da escada de rede: o servidor respondeu, só limitou a frequência.
      if ($useDistributionValidation) {
         $respArr = is_array($responseData) ? $responseData : null;
         if ($respArr === null || $httpCode === null || $httpCode >= 500 || ($commFailure && $httpCode !== 429)) {
            PluginNextoolCommBackoff::registerNetworkFailure($httpCode);
         } elseif (PluginNextoolCommBackoff::isAuthFailure($httpCode, $respArr)) {
            PluginNextoolCommBackoff::registerAuthFailure(
               $httpCode,
               isset($respArr['code']) ? (string) $respArr['code'] : null
            );
         } else {
            PluginNextoolCommBackoff::registerSuccess($httpCode);
         }
      }

      // O ContainerAPI recebeu o resumo de saúde do cloud link: as recusas enviadas saem da contagem, e
      // o próximo resumo traz só as novas. Sem resposta 2xx, nada muda e elas vão no próximo.
      if ($saudeCloud !== null && $useDistributionValidation && !$commFailure
          && $httpCode !== null && $httpCode >= 200 && $httpCode < 300) {
         try {
            PluginNextoolCloudRequestGuard::healthReported($saudeCloud['recusas']);
         } catch (\Throwable $e) {
            // diagnóstico: as recusas só voltam no próximo resumo
         }
      }

      $valid           = false;
      $message         = '';
      $allowedModules  = [];
      $licenseStatus   = null;
      $remoteExpiresAt = null;
      $warnings        = [];
      $licensesSnapshot = [];

      if ($commFailure) {
         $serverText = is_array($responseData) ? PluginNextoolConfig::plainServerText($responseData['message'] ?? '') : '';
         if ($serverText !== '') {
            $message = $serverText; // ex.: o 429 explica quando tentar de novo
         } elseif ($httpCode === 404) {
            $message = __('Serviço de licença legado não encontrado (HTTP 404). Ambiente permanece em modo FREE.', 'nextool');
         } elseif ($httpCode !== null) {
            $message = sprintf(
               __('Falha ao comunicar com o servidor de licenças (HTTP %d).', 'nextool'),
               $httpCode
            );
         } else {
            $message = __('Falha ao comunicar com o servidor de licenças.', 'nextool');
         }

         if ($responseData === null) {
            $recordAttempt([
               'result'           => false,
               'message'          => $message,
               'http_code'        => $httpCode,
               'response_time_ms' => $responseTimeMs,
               'license_status'   => null,
               'allowed_modules'  => json_encode([]),
            ]);
            $plan = 'FREE'; // com corpo (5xx, 429) fica o plano gravado, como antes
         }
         $licenseStatus = null;

         if ($useDistributionValidation && $httpCode === 401) {
            $warnings[] = __('Assinatura HMAC rejeitada pelo ContainerAPI. Recrie o segredo HMAC na aba de licença e valide novamente.', 'nextool');
            Toolbox::logInFile(
               'plugin_nextool',
               sprintf('LicenseValidator: ContainerAPI retornou 401 (assinatura inválida) para %s.', $clientId ?: '(sem identificador)') . "\n"
            );
         }

         // F2 -- graça offline: se há um token de entitlement assinado e ainda válido, confiamos nele
         // (resiliência ao ContainerAPI indisponível) em vez de degradar para FREE. Note que o bloco
         // de sucesso abaixo (sync de catálogo / entitlement anti-pirataria) NÃO roda aqui -- a graça
         // só preserva o direito já provado, sem aplicar alterações destrutivas offline.
         if (!self::applyOfflineEntitlement($clientId, $valid, $plan, $allowedModules, $licenseStatus, $warnings, $message)) {
            self::enforceFreeModeFallback('Falha ao comunicar com o ContainerAPI');
            // Sem a graça offline a licença caiu, e o direito às funções de nuvem cai junto (ME-11). Erro
            // do servidor com corpo (5xx, 429) não derruba esse direito: ele vence sozinho pela validade.
            if ($responseData === null) {
               self::invalidateModulesEntitlementRight('sem comunicacao e sem graca offline');
            }
         }
      } else if (!empty($responseData['re_enroll_required'])) {
         // F3-B -- fork manual: descarta a identidade local e re-enrolla; encerra esta rodada em FREE
         // (o ambiente novo ainda não tem licença; o dono ativa o binding só no legítimo). A próxima
         // validação já usa a nova identidade.
         self::handleReEnrollSignal($distributionBaseUrl, $clientId);
         $valid = false;
         $plan = 'FREE';
         $allowedModules = [];
         $licenseStatus = null;
         $message = __('Ambiente em reconfiguração de identidade (re-enroll). Modo FREE até concluir.', 'nextool');
         self::enforceFreeModeFallback('re_enroll_required');
         // O direito guardado é da identidade descartada (ME-11).
         self::invalidateModulesEntitlementRight('re_enroll_required');
      } else {
         // Campos adicionais da nova fase 3 (podem ou não estar presentes conforme versão do administrativo)
         if (!empty($responseData['license_status'])) {
            $licenseStatus = strtoupper((string)$responseData['license_status']);
         }
         if (!empty($responseData['expires_at'])) {
            $remoteExpiresAt = (string)$responseData['expires_at'];
         }
         if (!empty($responseData['warnings']) && is_array($responseData['warnings'])) {
            $warnings = $responseData['warnings'];
         }
         if (!empty($responseData['licenses']) && is_array($responseData['licenses'])) {
            $licensesSnapshot = $responseData['licenses'];
         }

         if (isset($responseData['valid']) && $responseData['valid']) {
            $valid = true;

            // Plano retornado pelo administrativo (se houver)
            $planForMessage = null;
            if (isset($responseData['plan']) && is_string($responseData['plan']) && $responseData['plan'] !== '') {
               $planForMessage = self::normalizePlan($responseData['plan']);
               $plan = $planForMessage;
            }

            // Mensagem base (pode vir do administrativo)
            if (!empty($responseData['message']) && PluginNextoolConfig::plainServerText($responseData['message']) !== '') {
               $baseMessage = PluginNextoolConfig::plainServerText($responseData['message']);
            } else {
               $baseMessage = __('Licença válida', 'nextool');
            }

            // Enriquecemos a mensagem com o nome do plano quando conhecido
            if ($planForMessage !== null) {
               $message = sprintf('%s (%s)', $baseMessage, $planForMessage);
            } else {
               $message = $baseMessage;
            }
            if (!empty($responseData['allowed_modules']) && is_array($responseData['allowed_modules'])) {
               $allowedModules = $responseData['allowed_modules'];
            }
            // F2 -- verifica (anti-tamper) e persiste o token de entitlement assinado p/ uso offline.
            self::persistVerifiedEntitlement($clientId, $responseData);
            self::setOfflineGraceDenied(false);
         } else {
            $valid = false;
            // Veredito do servidor sobre a licença (`valid` presente e falso: sem licença, vencida,
            // suspensa, negada pelo anti-clone): o direito local às funções de nuvem cai na hora
            // (auditoria de 2026-09-24, ME-11 e ME-23). Até a 6.24.1 a base mostrava FREE e o módulo
            // seguia em modo nuvem. Resposta SEM `valid` (401 de assinatura, 429, erro 5xx com corpo)
            // não é veredito: o direito fica como estava e vence pela validade, se durar.
            if (array_key_exists('valid', $responseData)) {
               self::invalidateModulesEntitlementRight('valid=false');
               // O servidor negou: o token guardado de antes não pode devolver a licença na próxima falha.
               self::setOfflineGraceDenied(true);
            }
            // Pode vir "error" + "message" ou apenas "message"
            if (!empty($responseData['message']) && PluginNextoolConfig::plainServerText($responseData['message']) !== '') {
               $message = PluginNextoolConfig::plainServerText($responseData['message']);
            } elseif (!empty($responseData['error']) && PluginNextoolConfig::plainServerText($responseData['error']) !== '') {
               $message = PluginNextoolConfig::plainServerText($responseData['error']);
            } else {
               $message = __('Licença inválida ou não autorizada.', 'nextool');
            }

            // signature_mismatch (issue nextool-ecosystem#5): o servidor TEM secret e a
            // assinatura divergiu -- a cura é o Reset de provisionamento no portal, NUNCA
            // a auto-cura (o guard está na condição do heal: só environment_not_provisioned;
            // re-provisionar às cegas com secret vivo no servidor seria brecha CR-01).
            if (in_array($httpCode, [401, 403], true)
                && (($responseData['code'] ?? '') === 'signature_mismatch')) {
               $message = __('As credenciais deste ambiente divergem do servidor; solicite ao suporte o Reset de provisionamento – na 6.7.0+ o ambiente se recupera sozinho no Sincronizar seguinte ao reset.', 'nextool');
               Toolbox::logInFile('plugin_nextool', sprintf(
                  'LicenseValidator: signature_mismatch para %s (reset de provisionamento necessário; auto-cura NÃO se aplica).',
                  $clientId ?: '(sem identificador)'
               ) . "\n");
            }
         }

         // Atualiza plano se o administrativo informar explicitamente, mesmo em respostas inválidas
            if (isset($responseData['plan']) && is_string($responseData['plan']) && $responseData['plan'] !== '') {
               $plan = self::normalizePlan($responseData['plan']);
               $logBase['plan'] = $plan;
            }

         // Se o administrativo indicar que a licença não existe mais, limpamos a chave local.
         if (!empty($responseData['error']) && $responseData['error'] === 'license_not_found') {
            $licenseKey = null;
         }

         // Se o administrativo retornou explicitamente uma licença vinculada (ex: descoberta a partir do ambiente),
         // atualiza a chave de licença local antes de gravar o cache.
        if (isset($responseData['license_key']) && is_string($responseData['license_key']) && $responseData['license_key'] !== '') {
            $licenseKey = (string)$responseData['license_key'];
         } elseif (empty($licenseKey) && !empty($licensesSnapshot) && isset($licensesSnapshot[0]['license_key'])) {
            $candidate = (string)$licensesSnapshot[0]['license_key'];
            if ($candidate !== '') {
               $licenseKey = $candidate;
            }
         }

         // Aplica sincronização de catálogo de módulos, se fornecido pelo administrativo.
         // Regra: NÃO sincronar quando a chamada veio apenas do snapshot de status
         // da tela de configuração (origin = config_status). Assim, mudanças no
         // catálogo do ritecadmin só refletem localmente quando:
         //  - o usuário clicar em "Validar licença agora" (config.save.php), ou
         //  - houver validação explícita antes de instalar módulo.
         if (!empty($responseData['modules_catalog']) && is_array($responseData['modules_catalog'])) {
            $syncOrigin = isset($context['origin']) ? (string)$context['origin'] : '';
            if ($syncOrigin !== 'config_status') {
               $planForSync = self::normalizePlan($responseData['plan'] ?? null) ?? '';
               $entitlementForSync = (isset($responseData['modules_entitlement']) && is_array($responseData['modules_entitlement']))
                  ? $responseData['modules_entitlement']
                  : [];
               self::applyModulesCatalogSync($responseData['modules_catalog'], $planForSync, $entitlementForSync);
            }
         }

         if (isset($responseData['core_update']) && is_array($responseData['core_update'])) {
            self::persistCoreUpdateHint($responseData['core_update']);
         }

         // Estado do vínculo de conta (server-driven): persiste p/ a UI (hero, modal, aba licença).
         // link_required: download FREE exige vínculo; linked/email: conta vinculada e qual.
         // Resposta sem `account_linked` (401 de assinatura, por exemplo) não falou do vínculo: fica o gravado.
         if (array_key_exists('account_linked', $responseData)) {
            self::persistConfig('plugin:nextool_account_link', [
               'link_required' => !empty($responseData['account_link_required']) ? '1' : '0',
               'linked'        => !empty($responseData['account_linked']) ? '1' : '0',
               'email'         => isset($responseData['account_email']) ? (string) $responseData['account_email'] : '',
            ], 'account_link state');
         }

         // Item 6: a URL da plataforma é controlada pelo servidor (campo read-only no plugin).
         if (!empty($responseData['platform_url'])) {
            self::adoptPlatformUrl((string) $responseData['platform_url']);
         }

         // Instâncias gerenciadas (managed-services-v1): credenciais server-driven do ambiente.
         //
         // Bloco PRESENTE (inclusive `[]`) -> persiste, e o que não veio dentro dele é revogação:
         // o servidor olhou e disse o que existe. Bloco AUSENTE -> **não mexe**, porque o servidor
         // não falou do assunto.
         //
         // Até 6.23.0 a ausência também limpava, apoiada nesta premissa do comentário original:
         // "um servidor sem a feature não pode apagar credenciais boas; a ContainerAPI a trata
         // como aditiva permanente". A premissa era verdadeira enquanto a ÚNICA razão para omitir
         // fosse não ter a feature. O kill-switch (`delivery_enabled`) e o `catch` fail-soft do
         // `appendManagedServices` criaram um servidor que TEM a feature e mesmo assim omite --
         // e aí "ausência = não sei" virou "ausência = revogue". Pior: a limpeza por ausência
         // apagava o contexto INTEIRO, então uma única exceção no ContainerAPI derrubava todos os
         // vínculos do ambiente de uma vez (Evolution, cérebro, cloud link), sem nada no log do
         // cliente.
         //
         // A revogação real continua chegando: desde 2026-09-21 o ContainerAPI manda
         // `managed_services => []` EXPLÍCITO quando não há linha viva. Os dois lados dependem um
         // do outro -- se alguém transformar aquele `[]` de volta num early-return sem bloco,
         // revogação para de propagar e ninguém percebe.
         if (isset($responseData['managed_services']) && is_array($responseData['managed_services'])) {
            self::persistManagedServices($responseData['managed_services']);
         }

         // Saldo de créditos de IA do AI Assist gerenciado (`ai-credits-v1`): bloco ADITIVO, sem dado pessoal. A ausência
         // não apaga (servidor antigo ou política desligada); o módulo decide pela idade (`synced_at`) o que mostrar.
         if (isset($responseData['ai_credits']) && is_array($responseData['ai_credits'])) {
            self::persistAiCredits($responseData['ai_credits']);
         }

         // Números públicos do ecossistema (ambientes, países, downloads, artigos) para a guia Sobre. Bloco
         // ADITIVO, sem dado pessoal; a ausência não apaga (servidor antigo).
         if (isset($responseData['ecosystem_stats']) && is_array($responseData['ecosystem_stats'])) {
            self::persistEcosystemStats($responseData['ecosystem_stats']);
         }

         // WhatsApp comercial configurado no portal (bloco `contact`): trocar o número não pede release. Só numa
         // validação real; ausência ou valor inválido não apaga o guardado.
         if ($httpCode === 200 && isset($responseData['contact']) && is_array($responseData['contact'])) {
            PluginNextoolContact::persist($responseData['contact']);
         }

         // Anúncio antes do download de módulo gratuito (nextool-dev#283). O servidor só manda o bloco com anúncio
         // vigente, então numa validação REAL (HTTP 200 com `valid`) a ausência quer dizer "nenhum": limpa. Em 401, 429
         // ou 5xx com corpo nada muda. O ack só vem quando o servidor gravou as métricas enviadas.
         if ($httpCode === 200 && array_key_exists('valid', $responseData)) {
            PluginNextoolDownloadAds::persist(
               isset($responseData['download_ads']) && is_array($responseData['download_ads']) ? $responseData['download_ads'] : null,
               (string) $distributionBaseUrl,
               (string) $distributionClientIdentifier,
               (string) $distributionClientSecret
            );
            if (!empty($responseData['download_ad_metrics_ack'])) {
               PluginNextoolDownloadAds::acknowledgeMetrics($sentDownloadAdMetrics);
            }
         }

         // Persistir alertas recebidos + apagar os REVOGADOS na origem (#239). A lista de
         // revogados é aditiva (servidor antigo não manda; plugin antigo ignora).
         $alertsIn  = (!empty($responseData['alerts']) && is_array($responseData['alerts'])) ? $responseData['alerts'] : [];
         $revokedIn = (!empty($responseData['alerts_revoked']) && is_array($responseData['alerts_revoked'])) ? $responseData['alerts_revoked'] : [];
         if ($alertsIn !== [] || $revokedIn !== []) {
            self::persistAlerts($alertsIn, $revokedIn);
         }

         // Persistir o modules_entitlement, que também é o direito local às funções de nuvem (com
         // validade desde o N8: ver syncModulesEntitlement), e aplicar a anti-pirataria.
         self::syncModulesEntitlement($responseData, $valid);
         // Prova assinada do mapa: guardada mesmo com `valid=false` (é ela que prova o `ever_licensed`
         // de quem já teve licença). null = o servidor não mandou; false = mandou e não conferiu.
         $proofState = self::persistEntitlementProof($clientId, $responseData);
         if (!empty($responseData['modules_entitlement']) && is_array($responseData['modules_entitlement'])) {
            // Aplicar entitlement APENAS se comunicação 100% OK e origin != config_status
            $syncOrigin = isset($context['origin']) ? (string)$context['origin'] : '';
            if ($valid && $syncOrigin !== 'config_status') {
               if ($proofState === false) {
                  // Resposta com prova que não confere não desinstala nem apaga módulo de ninguém.
                  Toolbox::logInFile('plugin_nextool', "[ENTITLEMENT] prova do mapa de direito nao conferiu: remocao de modulo sem licenca NAO aplicada nesta resposta.\n");
               } else {
                  // Com a prova, o mapa aplicado é o ASSINADO (igual ao da resposta, mas conferido).
                  self::applyModulesEntitlement(
                     is_array($proofState) ? $proofState['modules'] : $responseData['modules_entitlement'],
                     $syncOrigin
                  );
               }
            }
         }
      }

      if (!$valid) {
         $allowedModules = [];
         if (empty($plan)) {
            $plan = 'FREE';
         } else {
            $plan = self::normalizePlan($plan);
         }
         self::enforceFreeModeFallback('Licença inválida ou não autorizada');
      }

      // Registra tentativa (exceto em snapshots de status da tela de configuração)
      if (self::shouldLogAttempt($context)) {
         $recordAttempt([
            'result'           => $valid,
            'message'          => $message,
            'http_code'        => $httpCode,
            'response_time_ms' => $responseTimeMs,
            'license_status'   => $licenseStatus,
            'plan'             => $plan,
            'allowed_modules'  => json_encode($allowedModules),
         ]);
      }

      self::logLicenseAlert([
         'license_status'  => $licenseStatus,
         'plan'            => $plan,
         'warnings'        => $warnings,
      ], $origin);

      // Atualiza cache na tabela de configuração de licença
      self::updateLicenseCache(
         $licenseConfig,
         $licenseKey,
         $plan,
         $apiEndpoint,
         $apiSecret,
         $valid,
         $message,
         $allowedModules,
         [
            'license_status'  => $licenseStatus,
            'expires_at'      => $remoteExpiresAt,
            'warnings'        => $warnings,
            'licenses'        => $licensesSnapshot,
         ]
      );

      $configAfter = PluginNextoolLicenseConfig::getDefaultConfig();

      return [
         'valid'               => $valid,
         'message'             => $message,
         'allowed_modules'     => $allowedModules,
         'source'              => 'remote',
         'http_code'           => $httpCode,
         'response_time_ms'    => $responseTimeMs,
         'consecutive_failures'=> (int)($configAfter['consecutive_failures'] ?? 0),
         'license_status'      => $licenseStatus,
         'expires_at'          => $remoteExpiresAt,
         'plan'                => $plan,
         'warnings'            => $warnings,
         'licenses'            => $licensesSnapshot,
         // 'code' machine-readable do 401 do ContainerAPI (environment_not_provisioned,
         // signature_mismatch) -- consumido por config.save.php e pelo hero (#244).
         'error_code'          => (is_array($responseData) && !empty($responseData['code']))
            ? (string) $responseData['code']
            : null,
         // A resposta não trouxe veredito sobre a licença (rede, 5xx, 429...).
         'comm_failure'        => $commFailure,
      ];
   }

   /**
    * A resposta do /api/licensing/validate é falha de comunicação, e não um veredito sobre a licença?
    *
    * Sim: sem corpo JSON, sem código HTTP, 5xx, 429 e 2xx que não traz nem `valid` nem `re_enroll_required`
    * (página de proxy). Os demais 4xx são recusa do servidor (403 de licença, 401 de assinatura) e seguem
    * o caminho de sempre, sem graça offline.
    */
   public static function isCommFailure(?int $httpCode, ?array $responseData): bool {
      if ($responseData === null || $httpCode === null || $httpCode === 0 || $httpCode === 429 || $httpCode >= 500) {
         return true;
      }
      return $httpCode >= 200 && $httpCode < 300
         && !array_key_exists('valid', $responseData)
         && empty($responseData['re_enroll_required']);
   }

   /**
    * Tier de um módulo ao sincronizar o catálogo. Entrada SEM `billing_tier` nunca rebaixa o módulo
    * para FREE (que dispensa licença): vale o tier já gravado e, em módulo novo, PAID. O servidor
    * sempre envia o campo; a omissão é resposta degradada ou adulterada. Até a 6.62.1 a omissão
    * gravava FREE e o módulo pago passava a ativar sem licença.
    *
    * @param string      $incoming tier da entrada do catálogo, já em maiúsculas ('' = não veio)
    * @param string|null $stored   tier da linha local (null = módulo novo)
    */
   public static function resolveCatalogTier(string $incoming, ?string $stored): string {
      $incoming = strtoupper(trim($incoming));
      if ($incoming !== '') {
         return $incoming;
      }
      $stored = strtoupper(trim((string) $stored));
      return $stored !== '' ? $stored : 'PAID';
   }

   /**
    * Aplica sincronização do catálogo de módulos retornado pelo administrativo.
    * Módulos DEV (billing_tier=DEV) são ocultados para ambientes sem plano DESENVOLVIMENTO,
    * exceto o DEV que uma licença vinculada ao ambiente NOMEIA (isDevModuleGrantedByLicense):
    * - não são inseridos ou são marcados como indisponíveis;
    * - módulos DEV já existentes localmente e ausentes no catálogo (ex.: plano mudou)
    *   são desabilitados (is_available=0, is_enabled=0).
    *
    * @param array $catalog Catálogo retornado pelo ContainerAPI
    * @param string $plan Plano do ambiente (FREE, LICENCIADO, DESENVOLVIMENTO, ENTERPRISE)
    * @param array $entitlement modules_entitlement da MESMA resposta (prova do DEV nomeado)
    * @return void
    */
   protected static function applyModulesCatalogSync(array $catalog, string $plan = '', array $entitlement = []) {
      global $DB;

      $table = 'glpi_plugin_nextool_main_modules';
      if (!$DB->tableExists($table)) {
         return;
      }

      $schemaUpdated = false;
      $migration = new Migration(101);

      // Só quando o tipo está diferente: este método roda em toda sincronização, e o ALTER pede trava de
      // metadados numa tabela lida em toda requisição.
      $versionColumn = $DB->listFields($table)['version'] ?? null;
      if ($versionColumn !== null && strtolower((string) ($versionColumn['Type'] ?? '')) !== 'varchar(20)') {
         $migration->addPostQuery(
            "ALTER TABLE `{$table}` MODIFY `version` varchar(20) DEFAULT NULL COMMENT 'Versão instalada do módulo'"
         );
         $schemaUpdated = true;
      }

      if (!$DB->fieldExists($table, 'available_version')) {
         $migration->addField(
            $table,
            'available_version',
            'varchar(20)',
            [
               'value'   => null,
               'comment' => 'Última versão disponível no catálogo oficial',
               'after'   => 'version',
            ]
         );
         $schemaUpdated = true;
      }

      if (!$DB->fieldExists($table, 'description')) {
         $migration->addField(
            $table,
            'description',
            'text',
            [
               'value'   => null,
               'comment' => 'Descrição do módulo',
               'after'   => 'name',
            ]
         );
         $schemaUpdated = true;
      }

      $migrationMinVer = new Migration(102);
      if (!$DB->fieldExists($table, 'min_version_nextools')) {
         $migrationMinVer->addField(
            $table,
            'min_version_nextools',
            'varchar(50)',
            [
               'value'   => null,
               'comment' => 'Versão mínima do plugin Nextool para este módulo',
               'after'   => 'available_version',
            ]
         );
         PluginNextoolMigrationHelper::runSilently($migrationMinVer);
      }

      if (!$DB->fieldExists($table, 'website_url')) {
         $migUrl = new Migration(103);
         $migUrl->addField(
            $table,
            'website_url',
            'varchar(512)',
            [
               'value'   => null,
               'comment' => 'URL da pagina do modulo no site',
               'after'   => 'min_version_nextools',
            ]
         );
         PluginNextoolMigrationHelper::runSilently($migUrl);
      }

      if (!$DB->fieldExists($table, 'icon')) {
         $migIcon = new Migration(104);
         $migIcon->addField(
            $table,
            'icon',
            'varchar(100)',
            [
               'value'   => 'ti ti-puzzle',
               'comment' => 'Classe CSS do icone (Tabler Icons)',
               'after'   => 'description',
            ]
         );
         PluginNextoolMigrationHelper::runSilently($migIcon);
      }

      foreach ([
         105 => ['price_cents',        'int unsigned',  'website_url',       'Preco anual em centavos'],
         106 => ['category',           'varchar(50)',   'price_cents',       'Categoria do modulo'],
         107 => ['features_json',      'text',          'category',          'JSON array com features'],
         108 => ['screenshot_url',     'varchar(512)',  'features_json',     'URL do screenshot'],
         109 => ['download_count',     'int unsigned',  'screenshot_url',    'Total de downloads'],
         110 => ['compat_glpi_majors', 'varchar(20)',   'min_version_nextools', 'CSV de versoes major GLPI compativeis (ex: "10,11")'],
      ] as $ver => [$field, $type, $after, $comment]) {
         if (!$DB->fieldExists($table, $field)) {
            $m = new Migration($ver);
            $m->addField($table, $field, $type, ['value' => null, 'comment' => $comment, 'after' => $after]);
            PluginNextoolMigrationHelper::runSilently($m);
         }
      }
      // Descontinuado (catálogo, 2026-10-14): bool NOT NULL default 0.
      if (!$DB->fieldExists($table, 'is_discontinued')) {
         $m = new Migration(111);
         $m->addField($table, 'is_discontinued', 'bool', ['value' => 0, 'after' => 'is_available']);
         PluginNextoolMigrationHelper::runSilently($m);
      }
      // Destaques do card por idioma (2026-10-18): JSON {locale: [linhas]}, par do features_json.
      if (!$DB->fieldExists($table, 'features_i18n')) {
         $m = new Migration(112);
         $m->addField($table, 'features_i18n', 'text', [
            'value' => null, 'after' => 'features_json', 'comment' => 'JSON {locale: [features]}',
         ]);
         PluginNextoolMigrationHelper::runSilently($m);
      }
      // Popup de atualização (2026-11-22): vídeo do próprio módulo (id do YouTube) e notas da versão disponível.
      foreach ([
         113 => ['video_id',      'varchar(20)', 'website_url', 'Id do video do modulo no YouTube'],
         114 => ['release_notes', 'text',        'video_id',    'Notas da versao disponivel (texto do CHANGELOG)'],
         115 => ['video_title',        'varchar(255)', 'video_id',           'Titulo do video do modulo no YouTube'],
         116 => ['video_image_sha256', 'varchar(64)',  'video_title',        'sha256 da capa do video (baixada da ContainerAPI)'],
         117 => ['video_image_mime',   'varchar(20)',  'video_image_sha256', 'Mime da capa do video'],
      ] as $ver => [$field, $type, $after, $comment]) {
         if (!$DB->fieldExists($table, $field)) {
            $m = new Migration($ver);
            $m->addField($table, $field, $type, ['value' => null, 'comment' => $comment, 'after' => $after]);
            PluginNextoolMigrationHelper::runSilently($m);
         }
      }
      $hasVideoColumn = $DB->fieldExists($table, 'video_id', false);
      $hasNotesColumn = $DB->fieldExists($table, 'release_notes', false);
      $hasVideoMetaColumns = $DB->fieldExists($table, 'video_title', false)
         && $DB->fieldExists($table, 'video_image_sha256', false) && $DB->fieldExists($table, 'video_image_mime', false);
      // Sem cache: a coluna pode ter nascido agora, e o fieldExists em cache diria que não (o
      // primeiro sync depois da migração deixaria a flag para a validação seguinte).
      $hasDiscontinuedColumn = $DB->fieldExists($table, 'is_discontinued', false);
      $hasFeaturesI18nColumn = $DB->fieldExists($table, 'features_i18n', false);

      if ($schemaUpdated) {
         PluginNextoolMigrationHelper::runSilently($migration);
      }

      $envHasDevLicense = self::isDevPlan($plan);
      $moduleKeysInCatalog = [];

      foreach ($catalog as $entry) {
         $rawModuleKey = isset($entry['module_key']) ? trim((string)$entry['module_key']) : '';
         if ($rawModuleKey === '') {
            continue;
         }
         // A chave vira pasta, classe, tabela e direito: fora da regra não entra no catálogo local (#310).
         $moduleKey = plugin_nextool_module_key($rawModuleKey);
         if ($moduleKey === '') {
            Toolbox::logInFile('plugin_nextool', sprintf(
               "[catalogo] chave de módulo fora da regra ignorada: %s\n",
               substr((string) preg_replace('/[^\x20-\x7E]/', '?', $rawModuleKey), 0, 80)
            ));
            continue;
         }
         $moduleKeysInCatalog[] = $moduleKey;

         $name        = isset($entry['name']) ? trim((string)$entry['name']) : '';
         $description = array_key_exists('description', $entry) ? trim((string)$entry['description']) : null;
         $version     = isset($entry['version']) ? trim((string)$entry['version']) : '';
         $billingTier = isset($entry['billing_tier']) ? strtoupper(trim((string)$entry['billing_tier'])) : '';
         $isEnabled   = !empty($entry['is_enabled']);
         $minVersionNextools = isset($entry['min_version_nextools']) ? trim((string)$entry['min_version_nextools']) : '';
         if ($minVersionNextools === '') {
            $minVersionNextools = null;
         }
         $websiteUrl = isset($entry['website_url']) ? trim((string)$entry['website_url']) : '';
         if ($websiteUrl === '') {
            $websiteUrl = null;
         }
         $icon = isset($entry['icon']) ? trim((string)$entry['icon']) : '';
         // O ícone vira atributo `class` no card do módulo: só nomes de classe CSS são aceitos. Um
         // valor fora disso (resposta adulterada do catálogo) cai no ícone padrão em vez de ir ao HTML.
         if ($icon === '' || !preg_match('/^[A-Za-z0-9 _-]{1,80}$/', $icon)) {
            $icon = null;
         }
         $priceCents = isset($entry['price_cents']) && $entry['price_cents'] !== null ? (int)$entry['price_cents'] : null;
         $category = isset($entry['category']) ? trim((string)$entry['category']) : null;
         if ($category === '') { $category = null; }
         $featuresJson = isset($entry['features_json']) ? trim((string)$entry['features_json']) : null;
         if ($featuresJson === '') { $featuresJson = null; }
         $screenshotUrl = isset($entry['screenshot_url']) ? trim((string)$entry['screenshot_url']) : null;
         if ($screenshotUrl === '') { $screenshotUrl = null; }
         $downloadCount = isset($entry['download_count']) ? (int)$entry['download_count'] : 0;
         // nextool-dev#262: nome/descrição por idioma. Chave AUSENTE = servidor antigo, não mexe no que já está gravado;
         // presente (mesmo vazia) = o servidor falou, grava o que veio (null se nada válido).
         $i18nData = [];
         if (array_key_exists('name_i18n', $entry)) {
            $i18nData['name_i18n'] = self::i18nMapJson($entry['name_i18n'], 255);
         }
         if (array_key_exists('description_i18n', $entry)) {
            $i18nData['description_i18n'] = self::i18nMapJson($entry['description_i18n'], 2000);
         }
         // Coluna ausente = migração da 6.31.0 não rodou (update pelo botão com a flag pending_apply
         // perdida; cliente IRSSL, 2026-10-05). Sem esta guarda TODA validação morria em 1054 "Unknown
         // column". A rede de segurança do boot (_plugin_nextool_ensure_schema) cria a coluna depois.
         foreach (array_keys($i18nData) as $i18nField) {
            if (!$DB->fieldExists($table, $i18nField)) {
               unset($i18nData[$i18nField]);
            }
         }
         // Destaques por idioma (2026-10-18). Mesma regra: chave ausente = servidor antigo, não mexe.
         if (array_key_exists('features_i18n', $entry) && $hasFeaturesI18nColumn) {
            $i18nData['features_i18n'] = self::i18nListMapJson($entry['features_i18n'], 255);
         }
         // Popup de atualização (2026-11-22). Mesma regra: chave ausente = servidor antigo, não mexe. O vídeo é
         // reduzido ao id do YouTube (qualquer outra coisa vira null); as notas, a texto puro e cortado.
         if (array_key_exists('video_url', $entry) && $hasVideoColumn) {
            $i18nData['video_id'] = PluginNextoolDownloadAds::youtubeId($entry['video_url']);
         }
         // Título e capa do vídeo: a capa é só sha256 + mime; o arquivo é baixado da ContainerAPI junto com as
         // imagens dos anúncios (PluginNextoolDownloadAds::persist) e servido pelo próprio plugin.
         if (array_key_exists('video_title', $entry) && $hasVideoMetaColumns) {
            $videoTitle = is_string($entry['video_title'])
               ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags($entry['video_title']))) : '';
            $i18nData['video_title'] = $videoTitle !== '' ? mb_substr($videoTitle, 0, 200) : null;
         }
         if (array_key_exists('video_image', $entry) && $hasVideoMetaColumns) {
            $videoImage = PluginNextoolDownloadAds::imageRef($entry['video_image']);
            $i18nData['video_image_sha256'] = $videoImage['sha256'] ?? null;
            $i18nData['video_image_mime']   = $videoImage['mime'] ?? null;
         }
         if (array_key_exists('release_notes', $entry) && $hasNotesColumn) {
            $i18nData['release_notes'] = self::releaseNotesText($entry['release_notes']);
         }
         // Descontinuado (catálogo, 2026-10-14). Chave AUSENTE = servidor antigo: não mexe no gravado.
         if (array_key_exists('is_discontinued', $entry) && $hasDiscontinuedColumn) {
            $i18nData['is_discontinued'] = !empty($entry['is_discontinued']) ? 1 : 0;
         }

         // Bloco platforms (ContainerAPI 4.0+). Quando ausente, cai no fallback
         // legado: módulo é considerado compatível apenas com a plataforma atual.
         $compatMajors = null;
         if (isset($entry['platforms']) && is_array($entry['platforms'])) {
            // Uma chave por major (`glpi_10`, `glpi_11`, `glpi_12`...): o laço aceita qualquer
            // major que a ContainerAPI passe a publicar, sem lista fixa aqui.
            $list = [];
            foreach ($entry['platforms'] as $platformKey => $platform) {
               if (preg_match('/^glpi_(\d+)$/', (string) $platformKey, $pm) && !empty($platform['available'])) {
                  $list[] = $pm[1];
               }
            }
            sort($list, SORT_NUMERIC);
            $compatMajors = $list ? implode(',', $list) : null;
         }

         // Sem `billing_tier` na entrada, o tier é resolvido contra a linha local (resolveCatalogTier).
         $incomingTier = $billingTier;
         $billingTier  = self::resolveCatalogTier($incomingTier, null);

         $isAvailable = $isEnabled ? 1 : 0;
         // Módulos DEV: exibir para o plano DESENVOLVIMENTO ou, fora dele, quando uma licença
         // vinculada NOMEIA o módulo (defesa em profundidade: o servidor já filtra o catálogo).
         if ($billingTier === 'DEV' && !$envHasDevLicense
            && !self::isDevModuleGrantedByLicense($moduleKey, $entitlement)
         ) {
            $isAvailable = 0;
         }

        $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => ['module_key' => $moduleKey],
            'LIMIT' => 1,
        ]);

        if (count($iterator)) {
            $row = $iterator->current();
            $updateData = [
               'name'                  => $name !== '' ? $name : $moduleKey,
               'description'           => $description !== null ? ($description !== '' ? $description : null) : ($row['description'] ?? null),
               'billing_tier'          => self::resolveCatalogTier($incomingTier, $row['billing_tier'] ?? null),
               'is_available'          => $isAvailable,
               'available_version'     => $version !== '' ? $version : null,
               'min_version_nextools'  => $minVersionNextools,
               'compat_glpi_majors'    => $compatMajors,
               'website_url'           => $websiteUrl,
               'icon'                  => $icon,
               'price_cents'           => $priceCents,
               'category'              => $category,
               'features_json'         => $featuresJson,
               'screenshot_url'        => $screenshotUrl,
               'download_count'        => $downloadCount,
               'date_mod'              => date('Y-m-d H:i:s'),
            ] + $i18nData;
            if (empty($row['version']) && $version !== '') {
               $updateData['version'] = $version;
            }
            // GLPI 10: nome, descrição e recursos vêm da ContainerAPI e o update não escapa; um apóstrofo derrubava
            // a linha inteira (versão disponível e plano ficavam velhos).
            $DB->update(
               $table,
               PluginNextoolDbCompat::row($updateData),
               ['module_key' => $moduleKey]
            );
        } else {
            // Cria registro básico local para o módulo do catálogo (ainda não instalado)
            $DB->insert(
               $table,
               PluginNextoolDbCompat::row([
                  'module_key'             => $moduleKey,
                  'name'                   => $name !== '' ? $name : $moduleKey,
                  'description'            => $description !== '' ? $description : null,
                  'version'                => null,
                  'available_version'      => $version !== '' ? $version : null,
                  'min_version_nextools'   => $minVersionNextools,
                  'compat_glpi_majors'     => $compatMajors,
                  'website_url'            => $websiteUrl,
                  'icon'                   => $icon ?? 'ti ti-puzzle',
                  'price_cents'            => $priceCents,
                  'category'               => $category,
                  'features_json'          => $featuresJson,
                  'screenshot_url'         => $screenshotUrl,
                  'download_count'         => $downloadCount,
                  'is_installed'           => 0,
                  'billing_tier'           => $billingTier,
                  'is_enabled'             => 0,
                  'is_available'           => $isAvailable,
                  'config'                 => json_encode([]),
                  'date_creation'          => date('Y-m-d H:i:s'),
               ] + $i18nData)
            );
         }
      }

      // Desabilita módulos DEV locais que não vieram no catálogo (ex.: plano mudou de DESENVOLVIMENTO para outro)
      if (!$envHasDevLicense) {
         $iterator = $DB->request([
            'FROM'  => $table,
            'WHERE' => ['billing_tier' => 'DEV'],
         ]);
         foreach ($iterator as $row) {
            $mk = $row['module_key'] ?? '';
            if ($mk === '') {
               continue;
            }
            if (count($moduleKeysInCatalog) === 0 || !in_array($mk, $moduleKeysInCatalog, true)) {
               $DB->update(
                  $table,
                  ['is_available' => 0, 'is_enabled' => 0, 'date_mod' => date('Y-m-d H:i:s')],
                  ['module_key' => $mk]
               );
               // Desliga sem passar por setEnabledState(): o menu da sessao precisa
               // ser invalidado aqui tambem (senao o item fantasma fica ate relogar).
               if (class_exists('PluginNextoolModuleManager')) {
                  PluginNextoolModuleManager::invalidateSessionMenu();
               }
            }
         }
      }

      // Ocultar modulos que nao vieram no catalogo e nao estao instalados
      if (!empty($moduleKeysInCatalog)) {
         $allLocal = $DB->request([
            'FROM'   => $table,
            'SELECT' => ['module_key', 'is_installed', 'is_available'],
         ]);
         foreach ($allLocal as $row) {
            $mk = $row['module_key'] ?? '';
            if ($mk === '' || in_array($mk, $moduleKeysInCatalog, true)) {
               continue;
            }
            if ((int)($row['is_installed'] ?? 0) === 0 && (int)($row['is_available'] ?? 0) !== 0) {
               $DB->update(
                  $table,
                  ['is_available' => 0, 'date_mod' => date('Y-m-d H:i:s')],
                  ['module_key' => $mk]
               );
            }
         }
      }

      // HI-07: catálogo pode ter introduzido ou removido módulos -- ressincroniza
      // os profilerights uma vez aqui (em vez de re-sync universal a cada init).
      // Reseta a flag-file da versão atual: como o sync já rodou agora, o próximo
      // init vê a flag fresca e faz skip.
      PluginNextoolPermissionManager::syncModuleRights();
      if (defined('GLPI_CACHE_DIR') && is_dir(GLPI_CACHE_DIR) && defined('PLUGIN_NEXTOOL_VERSION')) {
         $currentFlag = GLPI_CACHE_DIR . '/nextool_rights_synced_v' . PLUGIN_NEXTOOL_VERSION;
         foreach (glob(GLPI_CACHE_DIR . '/nextool_rights_synced_v*') ?: [] as $oldFlag) {
            if ($oldFlag !== $currentFlag) {
               @unlink($oldFlag);
            }
         }
         @touch($currentFlag);
      }
   }

   /**
    * Chama o endpoint do ContainerAPI usando assinatura HMAC
    *
    * @param string $apiEndpoint
    * @param string $clientIdentifier
    * @param string $clientSecret
    * @param array  $payload
    * @param int|null $httpCode
    * @param int|null $responseTimeMs
    *
    * @return array|null
    */
   protected static function callDistributionLicenseAPI($apiEndpoint, $clientIdentifier, $clientSecret, array $payload, &$httpCode, &$responseTimeMs) {
      $decoded = self::callDistributionLicenseAPIOnce($apiEndpoint, $clientIdentifier, $clientSecret, $payload, $httpCode, $responseTimeMs);
      // Relógio deste servidor fora da janela do HMAC (VM sem NTP): aprende o horário oficial e
      // repete UMA vez, já assinando com o relógio compensado (PluginNextoolClock).
      if ($httpCode === 401) {
         require_once NEXTOOL_PHP_DIR . '/inc/clock.class.php';
         if (PluginNextoolClock::syncAfterRejection(401, is_array($decoded) ? $decoded : null, (string) $apiEndpoint)) {
            $decoded = self::callDistributionLicenseAPIOnce($apiEndpoint, $clientIdentifier, $clientSecret, $payload, $httpCode, $responseTimeMs);
         }
      }
      return $decoded;
   }

   /**
    * Uma chamada assinada ao /api/licensing/validate (sem nova tentativa).
    *
    * @return array|null
    */
   private static function callDistributionLicenseAPIOnce($apiEndpoint, $clientIdentifier, $clientSecret, array $payload, &$httpCode, &$responseTimeMs) {
      $httpCode = null;
      $responseTimeMs = null;

      if ($apiEndpoint === '' || $clientIdentifier === '' || $clientSecret === '') {
         return null;
      }

      $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if ($body === false) {
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: falha ao gerar payload JSON para ContainerAPI.' . "\n");
         return null;
      }

      $headers = array_merge(
         ['Content-Type: application/json'],
         self::buildHmacHeadersV2($clientIdentifier, '/api/licensing/validate', $body, $clientSecret)
      );
      if (!isset($GLOBALS['nextool_request_group_id'])) {
         require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';
         $GLOBALS['nextool_request_group_id'] = PluginNextoolConfig::generateRequestGroupId();
      }
      $headers[] = 'X-Request-Group-Id: ' . $GLOBALS['nextool_request_group_id'];
      // F2 -- anuncia a capability: o servidor passa a (a) emitir o token de entitlement e (b) zerar
      // a metadata na negação (este plugin trata metadata vazia sem quebrar -- TEST-03).
      $headers[] = 'X-Nextool-Caps: ' . self::capabilities();

      // Transporte único (PluginNextoolFileHelper::httpSend): cliente do core, com o proxy do GLPI.
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      $start = microtime(true);
      try {
         $http = PluginNextoolFileHelper::httpSend((string) $apiEndpoint, [
            'method'  => 'POST',
            'body'    => $body,
            'headers' => $headers,
            'timeout' => 15,
         ]);
      } catch (Throwable $e) {
         $responseTimeMs = (int) round((microtime(true) - $start) * 1000);
         $httpCode = 0;
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: falha de rede ao chamar ContainerAPI - ' . $e->getMessage() . "\n");
         return null;
      }
      $responseTimeMs = (int) round((microtime(true) - $start) * 1000);
      $httpCode = (int) $http['http_code'];
      $response = (string) $http['body'];

      $decoded = json_decode($response, true);
      if (!is_array($decoded)) {
         $snippet = trim(preg_replace('/\s+/', ' ', substr($response, 0, 500)));
         if ($snippet === '') {
            $contentHint = 'body vazio';
         } elseif (preg_match('/<(html|br|b|div|!DOCTYPE)/i', $snippet)) {
            $contentHint = 'HTML detectado (provável erro PHP ou página de proxy/WAF)';
         } else {
            $contentHint = 'conteúdo não-JSON (json_last_error: ' . json_last_error_msg() . ')';
         }
         Toolbox::logInFile('plugin_nextool', sprintf(
            'LicenseValidator: %s (HTTP %d). Body: %s',
            $contentHint,
            $httpCode ?: 0,
            $snippet
         ) . "\n");
         return null;
      }

      return $decoded;
   }

   /**
    * Faz chamada HTTP ao endpoint de validação
    *
    * @param string      $apiEndpoint
    * @param string|null $apiSecret
    * @param array       $payload
    * @param int|null    $httpCode
    * @param int|null    $responseTimeMs
    *
    * @return array|null
    */
   protected static function callValidationAPI($apiEndpoint, $apiSecret, array $payload, &$httpCode, &$responseTimeMs) {
      global $DB;

      $httpCode       = null;
      $responseTimeMs = null;

      if (empty($apiEndpoint)) {
         return null;
      }

      $headers = [
         'Content-Type: application/json',
      ];
      if (!empty($apiSecret)) {
         $headers[] = 'X-License-Secret: ' . $apiSecret;
      }

      // Transporte único (PluginNextoolFileHelper::httpSend): cliente do core, com o proxy do GLPI.
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      $start = microtime(true);
      try {
         $http = PluginNextoolFileHelper::httpSend((string) $apiEndpoint, [
            'method'  => 'POST',
            'body'    => (string) json_encode($payload),
            'headers' => $headers,
            'timeout' => 10,
         ]);
      } catch (Throwable $e) {
         $responseTimeMs = (int) round((microtime(true) - $start) * 1000);
         Toolbox::logInFile(
            'plugin_nextool',
            'LicenseValidator: erro de rede ao chamar ' . $apiEndpoint . ' - ' . $e->getMessage() . "\n"
         );
         $httpCode = null;
         return null;
      }
      $responseTimeMs = (int) round((microtime(true) - $start) * 1000);
      $httpCode = (int) $http['http_code'];
      $response = (string) $http['body'];

      if ($httpCode < 200 || $httpCode >= 300) {
         // Para evitar poluir os logs com HTML completo de páginas de erro do GLPI,
         // registramos apenas um resumo do body (primeiros caracteres em uma linha).
         $snippet = trim(preg_replace('/\s+/', ' ', substr($response, 0, 200)));
         Toolbox::logInFile(
            'plugin_nextool',
            sprintf(
               'LicenseValidator: resposta HTTP %d de %s. Body (primeiros 200 chars): %s',
               $httpCode,
               $apiEndpoint,
               $snippet
            ) . "\n"
         );
         return null;
      }

      $data = json_decode($response, true);
      if (!is_array($data)) {
         Toolbox::logInFile(
            'plugin_nextool',
            'LicenseValidator: resposta JSON inválida de ' . $apiEndpoint . ' - Body: ' . substr($response, 0, 1000) . "\n"
         );
         return null;
      }

      return $data;
   }

   /**
    * Define se a tentativa de validação deve ser registrada em log,
    * considerando o contexto de chamada.
    *
    * - Snapshots de status da tela de configuração (origin = config_status)
    *   não geram linhas adicionais no histórico, evitando duplicidade
    *   quando o usuário apenas recarrega a tela.
    *
    * @param array $context
    * @return bool
    */
   protected static function shouldLogAttempt(array $context) {
      $origin = isset($context['origin']) ? (string)$context['origin'] : '';

      if ($origin === 'config_status') {
         return false;
      }

      return true;
   }

   /**
    * Atualiza cache da licença na tabela glpi_plugin_nextool_main_license_config
    *
    * @param array  $currentConfig
    * @param string      $licenseKey
    * @param string|null $plan
    * @param string      $apiEndpoint
    * @param string|null $apiSecret
    * @param bool        $valid
    * @param string      $message
    * @param array       $allowedModules
    *
    * @return void
    */
   protected static function updateLicenseCache(array $currentConfig, $licenseKey, $plan, $apiEndpoint, $apiSecret, $valid, $message, array $allowedModules, array $state = []) {
      global $DB;

      // Se tabela ainda não existir (ambiente não migrado), não tenta gravar cache
      if (!$DB->tableExists(PluginNextoolLicenseConfig::getTable())) {
         return;
      }

      $configObj = new PluginNextoolLicenseConfig();

      $input = [
         'license_key'            => $licenseKey,
         'plan'                   => $plan,
         'api_endpoint'           => $apiEndpoint,
         // O segredo HMAC do ambiente não é mais copiado para esta coluna (ninguém a lê): era uma
         // terceira cópia em claro do mesmo valor. Gravar null também limpa o que já estava lá.
         'api_secret'             => null,
         'last_validation_date'   => date('Y-m-d H:i:s'),
         'last_validation_result' => $valid ? 1 : 0,
         'last_validation_message'=> $message,
         'cached_modules'         => json_encode(array_values($allowedModules)),
      ];

      if (array_key_exists('license_status', $state) && $state['license_status'] !== null) {
         $input['license_status'] = strtoupper((string)$state['license_status']);
      }

      if (array_key_exists('expires_at', $state)) {
         $input['expires_at'] = $state['expires_at'] ?: null;
      }

      if (array_key_exists('warnings', $state)) {
         if (!empty($state['warnings']) && is_array($state['warnings'])) {
            $input['warnings'] = json_encode(array_values($state['warnings']));
         } else {
            $input['warnings'] = null;
         }
      }

      if (array_key_exists('licenses', $state)) {
         if (!empty($state['licenses']) && is_array($state['licenses'])) {
            $input['licenses_snapshot'] = json_encode(array_values($state['licenses']));
         } else {
            $input['licenses_snapshot'] = null;
         }
      }

      $currentFailures = isset($currentConfig['consecutive_failures'])
         ? (int)$currentConfig['consecutive_failures']
         : 0;

      if ($valid) {
         $input['consecutive_failures'] = 0;
         $input['last_failure_date']    = null;
      } else {
         $input['consecutive_failures'] = $currentFailures + 1;
         $input['last_failure_date']    = date('Y-m-d H:i:s');
      }

      // GLPI 10: o CommonDBTM espera a entrada escapada, e a mensagem e o retrato da licença vêm da ContainerAPI (um
      // apóstrofo derrubava o UPDATE inteiro e deixava status, módulos e validade velhos).
      $input = PluginNextoolDbCompat::row($input);
      if (!empty($currentConfig['id'])) {
         $input['id'] = (int)$currentConfig['id'];
         $configObj->update($input);
      } else {
         $configObj->add($input);
      }
   }


   /**
    * Registra alertas críticos sobre a licença em arquivo de log
    *
    * @param array  $state
    * @param string $origin
    */
   protected static function logLicenseAlert(array $state, $origin) {
      $status        = $state['license_status'] ?? null;
      $plan          = $state['plan'] ?? null;
      $warnings      = isset($state['warnings']) && is_array($state['warnings']) ? $state['warnings'] : [];

      if (!empty($warnings) && in_array('license_expired', $warnings, true)) {
         Toolbox::logInFile(
            'plugin_nextool',
            sprintf('Aviso: licença expirada, contrato ativo (origin=%s, status=%s)', $origin, $status ?? 'UNKNOWN') . "\n"
         );
      }
   }

   /**
    * F2 -- verifica (anti-tamper) o token de entitlement recebido e o persiste p/ uso offline. Se o
    * token vier mas NÃO conferir (assinatura/exp/environment alheio), registra e ignora -- nunca
    * confia em token não verificado. Sem token (servidor antigo), no-op.
    */
   protected static function persistVerifiedEntitlement(?string $clientId, array $responseData): void {
      $token = isset($responseData['license_token']) && is_string($responseData['license_token'])
         ? trim($responseData['license_token']) : '';
      if ($token === '') {
         return;
      }
      $claims = PluginNextoolEntitlementToken::verify($token, (string) ($clientId ?? ''));
      if ($claims === null) {
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: license_token recebido nao verificou (assinatura/exp/environment) -- ignorado.' . "\n");
         return;
      }
      self::persistConfig(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT, [
         'entitlement_token'           => $token,
         'entitlement_token_exp'       => (int) ($claims['exp'] ?? 0),
         'entitlement_token_synced_at' => date('Y-m-d H:i:s'),
      ], 'entitlement_token');
   }

   /**
    * Confere e guarda a prova assinada do mapa de direito (`modules_entitlement_token`). Prova que não
    * confere é registrada e ignorada: a guardada (se houver) continua valendo.
    *
    * @return array|false|null a prova conferida; false = veio e não conferiu; null = não veio
    */
   protected static function persistEntitlementProof(?string $clientId, array $responseData) {
      $key   = PluginNextoolEntitlementToken::PROOF_KEY;
      $token = isset($responseData[$key]) && is_string($responseData[$key]) ? trim($responseData[$key]) : '';
      if ($token === '') {
         return null;
      }
      $proof = PluginNextoolEntitlementToken::verifyProof($token, (string) ($clientId ?? ''));
      if ($proof === null) {
         Toolbox::logInFile('plugin_nextool', "LicenseValidator: modules_entitlement_token recebido nao verificou (assinatura/tipo/environment) -- ignorado.\n");
         return false;
      }
      self::persistConfig(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT, [$key => $token], 'modules_entitlement_token');
      PluginNextoolEntitlementToken::forgetStoredProof();

      return $proof;
   }

   /** Dias sem contato com o servidor a partir dos quais o administrador é avisado. */
   public const OFFLINE_WARN_DAYS = 7;

   /**
    * Dias inteiros desde a última resposta aceita do servidor de licenças (qualquer resposta que não
    * seja falha de rede ou de autenticação). Null = este GLPI nunca registrou um contato.
    */
   public static function offlineDays(int $now = 0): ?int {
      $state = PluginNextoolCommBackoff::getState();
      $last  = (int) ($state['last_comm_ok_at'] ?? 0);
      if ($last <= 0) {
         return null;
      }
      $now = $now > 0 ? $now : time();

      return max(0, intdiv($now - $last, 86400));
   }

   /**
    * Ambiente sem contato com o servidor de licenças (saída bloqueada, proxy, DNS): a licença não pode
    * ser conferida e os módulos pagos seguem ligados. A partir de OFFLINE_WARN_DAYS, com módulo pago
    * ativo, o administrador é avisado na aba Novidades e no sino (um aviso por semana).
    *
    * Desligar os módulos pagos depende de `offline_disable_days` da PROVA ASSINADA: 0 (padrão do
    * servidor) não desliga nada. Só o servidor liga essa regra, e ela só vale vinda assinada, para
    * que ninguém a ligue ou desligue pelo banco. Decisão do owner em 2026-11-18: por ora, só avisar.
    *
    * @return string ok | warned | disabled
    */
   public static function enforceOfflinePolicy(int $now = 0): string {
      $days = self::offlineDays($now);
      $alertFile = NEXTOOL_PHP_DIR . '/inc/alertmanager.class.php';
      if (is_file($alertFile)) {
         require_once $alertFile;
      }
      $hasAlerts = class_exists('PluginNextoolAlertManager');

      $manager = PluginNextoolModuleManager::getInstance();
      $paidEnabled = [];
      foreach ($manager->getModulesStateMap() as $moduleKey => $state) {
         if (!empty($state['enabled']) && !in_array($manager->getBillingTier((string) $moduleKey), ['FREE', 'DEV'], true)) {
            $paidEnabled[] = (string) $moduleKey;
         }
      }

      if ($days === null || $days < self::OFFLINE_WARN_DAYS || $paidEnabled === []) {
         if ($hasAlerts) {
            PluginNextoolAlertManager::expireLocalFamily('offline_license:');
         }
         return 'ok';
      }

      $proof = PluginNextoolEntitlementToken::storedProof();
      $limit = $proof !== null ? (int) $proof['offline_disable_days'] : 0;

      if ($limit > 0 && $days >= $limit) {
         $disabled = [];
         foreach ($paidEnabled as $moduleKey) {
            $result = $manager->disableModule($moduleKey);
            if (!empty($result['success'])) {
               $disabled[] = $moduleKey;
            }
         }
         Toolbox::logInFile('plugin_nextool', sprintf(
            "[ENTITLEMENT] %d dia(s) sem contato com o servidor de licencas (limite %d): modulos pagos desativados: %s\n",
            $days, $limit, implode(', ', $disabled)
         ));
         if ($hasAlerts && $disabled !== []) {
            PluginNextoolAlertManager::raiseLocal(
               'offline_license:disabled:' . date('Ymd'),
               __('Módulos pagos desativados: sem contato com o servidor NexTool', 'nextool'),
               '<p>' . sprintf(
                  __('Este GLPI está há %d dias sem conseguir falar com o servidor de licenças do NexTool, e os módulos pagos foram desativados. Nenhum dado foi removido. Libere a saída do servidor para o endereço do NexTool e clique em "Sincronizar" na configuração do NexTool: com a licença confirmada, os módulos podem ser ativados de novo.', 'nextool'),
                  $days
               ) . '</p>',
               'critical'
            );
         }
         return 'disabled';
      }

      if ($hasAlerts) {
         PluginNextoolAlertManager::raiseLocal(
            'offline_license:warn:' . date('oW'),
            __('Sem contato com o servidor de licenças do NexTool', 'nextool'),
            '<p>' . sprintf(
               __('Este GLPI está há %d dias sem conseguir falar com o servidor de licenças do NexTool. A licença dos módulos pagos não pode ser conferida, e atualizações e novos downloads ficam indisponíveis. Verifique se o servidor do GLPI tem saída para o endereço do NexTool (firewall, proxy, DNS) e clique em "Sincronizar" na configuração do NexTool.', 'nextool'),
               $days
            ) . '</p>',
            'warning'
         );
      }
      return 'warned';
   }

   /**
    * F2 -- graça offline: quando o ContainerAPI está indisponível, usa o token de entitlement
    * assinado (se ainda válido: assinatura + exp + environment_id DESTE ambiente) como prova do
    * direito, em vez de degradar para FREE. Retorna true se aplicou a graça.
    */
   protected static function applyOfflineEntitlement(
      ?string $clientId,
      bool &$valid,
      ?string &$plan,
      array &$allowedModules,
      ?string &$licenseStatus,
      array &$warnings,
      string &$message
   ): bool {
      if (!class_exists('Config')) {
         return false;
      }
      $values = Config::getConfigurationValues(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT);
      $token  = isset($values['entitlement_token']) ? (string) $values['entitlement_token'] : '';
      if ($token === '') {
         return false;
      }
      if ((string) ($values[self::OFFLINE_GRACE_DENIED_KEY] ?? '0') === '1') {
         return false; // o último veredito do servidor foi de recusa: o token é de antes dela
      }
      $claims = PluginNextoolEntitlementToken::verify($token, (string) ($clientId ?? ''));
      if ($claims === null) {
         return false; // expirado/invalidado -> sem graça, segue FREE
      }
      $valid          = true;
      $plan           = self::normalizePlan((string) ($claims['plan'] ?? 'FREE')) ?? 'FREE';
      $mods           = isset($claims['allowed_modules']) && is_array($claims['allowed_modules']) ? $claims['allowed_modules'] : [];
      $allowedModules = array_values($mods);
      $licenseStatus  = 'ACTIVE';
      $warnings[]     = __('Servidor de licenças indisponível: operando com o direito assinado em cache (offline).', 'nextool');
      $message        = __('Direito validado offline pelo token assinado (servidor indisponível).', 'nextool');
      Toolbox::logInFile('plugin_nextool', 'LicenseValidator: graca offline aplicada via token de entitlement assinado.' . "\n");
      return true;
   }

   /** Marca, no ENTITLEMENT_CONTEXT, de que o último veredito do servidor recusou a licença. */
   private const OFFLINE_GRACE_DENIED_KEY = 'entitlement_token_denied';

   /**
    * Liga ou desliga a graça offline conforme o último veredito. O token guardado vale cerca de 7 dias e
    * continua no lugar (a duração dele é lida em offlineGraceSeconds()); a marca só impede que uma licença
    * cancelada ou suspensa volte a valer no primeiro 429 ou 5xx. Grava só na mudança.
    */
   private static function setOfflineGraceDenied(bool $denied): void {
      if (!class_exists('Config')) {
         return;
      }
      $values = Config::getConfigurationValues(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT, [self::OFFLINE_GRACE_DENIED_KEY]);
      $new = $denied ? '1' : '0';
      if ((string) ($values[self::OFFLINE_GRACE_DENIED_KEY] ?? '0') !== $new) {
         self::persistConfig(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT, [self::OFFLINE_GRACE_DENIED_KEY => $new], 'entitlement_token_denied');
      }
   }

   /**
    * F3-B -- honra o sinal `re_enroll_required` (fork manual): re-enrolla (o servidor cunha uma NOVA
    * identidade única), descarta a antiga e adota a nova. Se o enroll falhar, NÃO mexe (retenta no
    * próximo ciclo). O ambiente novo nasce sem licença -- o dono reativa o binding só no legítimo.
    */
   protected static function handleReEnrollSignal(string $baseUrl, ?string $oldIdentifier): void {
      $baseUrl = trim($baseUrl);
      if ($baseUrl === '') {
         return;
      }
      require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';
      require_once NEXTOOL_PHP_DIR . '/inc/distributionclient.class.php';

      $oldIdentifier = trim((string) $oldIdentifier);
      $dist = PluginNextoolConfig::getDistributionSettings();
      $currentSecret = isset($dist['client_secret']) ? trim((string) $dist['client_secret']) : '';

      // F5 -- migração COORDENADA pelo servidor: assina com o segredo ATUAL (prova de posse) e deixa
      // o servidor escolher o modo (rename in-place preservando histórico p/ único; fresh p/ clone
      // FREE; defer p/ PAID ambíguo). O plugin só ADOTA o {id, secret} retornado.
      if ($oldIdentifier !== '' && $currentSecret !== '') {
         $migrate = PluginNextoolDistributionClient::migrateEnvironment($baseUrl, $oldIdentifier, $currentSecret);
         if (is_string($migrate['environment_id']) && $migrate['environment_id'] !== ''
             && is_string($migrate['client_secret']) && $migrate['client_secret'] !== '') {
            self::adoptNewIdentity($oldIdentifier, $migrate['environment_id'], $migrate['client_secret']);
            Toolbox::logInFile('plugin_nextool', sprintf(
               'LicenseValidator: re_enroll_required honrado via migrate (modo=%s) -- identidade %s.',
               $migrate['mode'] ?? '?', $migrate['environment_id']
            ) . "\n");
            return;
         }
         // defer/noop/not_eligible: o servidor respondeu, mas NÃO entregou nova identidade -> mantém
         // a atual (aguarda o admin fazer o fork manual). NÃO cair no enroll fresco (perderia o vínculo).
         if (($migrate['mode'] ?? null) !== null) {
            Toolbox::logInFile('plugin_nextool', sprintf(
               'LicenseValidator: migrate modo=%s sem nova identidade -- mantém a atual (aguarda admin).',
               $migrate['mode']
            ) . "\n");
            return;
         }
         // erro de rede/http -> tenta o enroll fresco como rede de segurança (comportamento F3-B).
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: migrate indisponível -- fallback para enroll fresco.' . "\n");
      }

      // Fallback: sem segredo atual para assinar OU migrate indisponível -> enroll fresco.
      $enroll = PluginNextoolDistributionClient::enrollEnvironment($baseUrl);
      if ($enroll['environment_id'] === null || $enroll['client_secret'] === null) {
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: re_enroll_required recebido, mas o enroll falhou -- retenta no proximo ciclo.' . "\n");
         return;
      }
      self::adoptNewIdentity($oldIdentifier, $enroll['environment_id'], $enroll['client_secret']);
      Toolbox::logInFile('plugin_nextool', sprintf('LicenseValidator: re_enroll_required honrado (enroll fresco) -- nova identidade %s cunhada.', $enroll['environment_id']) . "\n");
   }

   /**
    * F5 -- adota a nova identidade server-issued: descarta a antiga (provisioning + secret local) e
    * persiste o novo par identifier+secret nas configs de distribuição. Mecânica centralizada em
    * PluginNextoolConfig::adoptIdentity (compartilhada com o re-enroll por substituição do bootstrap).
    */
   private static function adoptNewIdentity(string $oldIdentifier, string $newId, string $newSecret): void {
      PluginNextoolConfig::adoptIdentity($newId, $newSecret);
   }

   protected static function enforceFreeModeFallback(string $reason): void {
      try {
         $manager = PluginNextoolModuleManager::getInstance();
         $manager->enforceFreeTierForPaidModules();
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: falha ao aplicar modo FREE - ' . $e->getMessage() . "\n");
      }

      Toolbox::logInFile(
         'plugin_nextool',
         sprintf('LicenseValidator: %s. Ambiente operará em modo FREE.', $reason) . "\n"
      );
   }

   /**
    * Aplica o `modules_entitlement` de uma resposta do /validate ao mapa guardado.
    *
    * É também o direito local às funções de nuvem (`PluginNextoolCloudCreds::entitled`), por isso as
    * regras abaixo são de revogação e de validade, e não só de cache (auditoria de 2026-09-24: ME-11,
    * ME-23; N8 do plano):
    *  - `valid=true` + marcador de completo: o mapa é substituído, inclusive por vazio (revoga tudo);
    *  - `valid=true` sem o marcador: mapa com itens substitui o guardado, como até a 6.24.1; mapa
    *    VAZIO é degradação do servidor e não mexe em nada;
    *  - `valid=false`: a resposta só REBAIXA o que já está guardado (status e `ever_licensed`), nunca
    *    concede nem acrescenta chave. É o caso do ambiente negado pelo anti-clone, que ainda recebia
    *    o produto como ativo. Com o marcador, a chave que saiu da lista é removida;
    *  - a validade (`modules_entitlement_synced_at`) só é renovada por resposta com `valid=true` que
    *    confirme o mapa. A perda de licença a zera (`invalidateModulesEntitlementRight`).
    *
    * Pública para o E2E aplicar uma resposta sintética sem depender do ContainerAPI.
    *
    * @return string o que foi feito: absent | degraded | replaced | confirmed | downgraded | unchanged
    */
   public static function syncModulesEntitlement(array $responseData, bool $valid, int $now = 0): string {
      $incoming = (isset($responseData[self::ENTITLEMENT_KEY]) && is_array($responseData[self::ENTITLEMENT_KEY]))
         ? $responseData[self::ENTITLEMENT_KEY]
         : null;
      if ($incoming === null) {
         return 'absent'; // o servidor não falou do assunto
      }
      $complete = ($responseData[self::ENTITLEMENT_COMPLETE_FLAG] ?? null) === true;
      $now      = $now > 0 ? $now : time();

      $stored = self::getModulesEntitlement();
      $novo   = self::mergeModulesEntitlement($stored, $incoming, $valid, $complete);
      if ($novo === null) {
         return 'degraded';
      }

      $values = [];
      if ($novo !== $stored) {
         $values[self::ENTITLEMENT_KEY] = json_encode($novo, JSON_UNESCAPED_SLASHES);
      }
      if ($valid) {
         $values[self::ENTITLEMENT_SYNCED_AT_KEY] = (string) $now;
      }
      if ($values !== []) {
         self::persistConfig(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT, $values, 'modules_entitlement');
      }
      if (!$valid) {
         return $novo !== $stored ? 'downgraded' : 'unchanged';
      }

      return $novo !== $stored ? 'replaced' : 'confirmed';
   }

   /**
    * Regra de junção do `syncModulesEntitlement`, sem banco (pura, para teste).
    *
    * @param array $stored   mapa guardado
    * @param array $incoming mapa da resposta
    * @return array|null o mapa novo, ou null quando a resposta é degradação e nada muda
    */
   public static function mergeModulesEntitlement(array $stored, array $incoming, bool $valid, bool $complete): ?array {
      if ($valid) {
         if ($complete || $incoming !== []) {
            return $incoming;
         }
         return null; // vazio sem o marcador: o servidor não conseguiu montar o mapa
      }

      // valid=false: só rebaixa, e nunca acrescenta chave.
      if (!$complete && $incoming === []) {
         return null;
      }
      $novo = [];
      foreach ($stored as $chave => $linha) {
         if (!array_key_exists($chave, $incoming)) {
            if (!$complete) {
               $novo[$chave] = $linha; // resposta parcial não apaga
            }
            continue; // lista inteira sem a chave: removida
         }
         $linha = is_array($linha) ? $linha : [];
         $veio  = is_array($incoming[$chave]) ? $incoming[$chave] : [];
         $atual = (string) ($linha['status'] ?? '');
         $novoStatus = (string) ($veio['status'] ?? '');
         $linha['status'] = self::entitlementRank($novoStatus) < self::entitlementRank($atual) ? $novoStatus : $atual;
         $linha['ever_licensed'] = !empty($linha['ever_licensed']) && !empty($veio['ever_licensed']);
         $novo[$chave] = $linha;
      }

      return $novo;
   }

   /** Ordem dos status do mapa: só `active` concede; o que não se conhece vale o mínimo. */
   private static function entitlementRank(string $status): int {
      return ['active' => 2, 'expired' => 1][$status] ?? 0;
   }

   /**
    * Perda de licença: zera a validade do direito local às funções de nuvem, que volta na próxima
    * resposta com `valid=true`. O mapa fica, porque a tela usa o `ever_licensed` dele.
    *
    * Quem chama no fluxo do `validateLicense`: o veredito `valid=false` do servidor, o re-enroll e a
    * falha de comunicação sem a graça offline. NÃO é chamado pelo `enforceFreeModeFallback`, que roda
    * também em 429, 401 de assinatura e erro 5xx com corpo -- nesses, derrubar o direito faria o módulo
    * trocar de modo por um soluço do servidor. Pública para o E2E.
    */
   public static function invalidateModulesEntitlementRight(string $motivo = ''): void {
      if (!class_exists('Config')) {
         return;
      }
      $atual = Config::getConfigurationValues(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT, [self::ENTITLEMENT_SYNCED_AT_KEY]);
      if (($atual[self::ENTITLEMENT_SYNCED_AT_KEY] ?? null) === '0') {
         return;
      }
      self::persistConfig(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT, [self::ENTITLEMENT_SYNCED_AT_KEY => '0'], 'modules_entitlement invalidate');
      Toolbox::logInFile('plugin_nextool', sprintf(
         "LicenseValidator: direito local as funcoes de nuvem invalidado (%s); volta no proximo /validate com licenca valida.\n",
         $motivo !== '' ? $motivo : 'perda de licenca'
      ));
   }

   /**
    * Apaga o mapa e a validade (uninstall). Reinstalar não pode trazer de volta o direito antigo: ele
    * volta no primeiro /validate, como a credencial do vínculo.
    */
   public static function clearModulesEntitlement(): void {
      if (!class_exists('Config')) {
         return;
      }
      Config::deleteConfigurationValues(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT, [self::ENTITLEMENT_KEY, self::ENTITLEMENT_SYNCED_AT_KEY, PluginNextoolEntitlementToken::PROOF_KEY]);
      PluginNextoolConfig::forgetConfigContext(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT);
      PluginNextoolEntitlementToken::forgetStoredProof();
   }

   /**
    * Recupera modules_entitlement da config GLPI.
    *
    * @return array<string, array{status: string, ever_licensed: bool}>
    */
   public static function getModulesEntitlement(): array {
      $raw = (string) (PluginNextoolConfig::readConfigContext(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT)[self::ENTITLEMENT_KEY] ?? '');
      if ($raw === '') {
         return [];
      }
      $decoded = json_decode($raw, true);
      return is_array($decoded) ? $decoded : [];
   }

   /**
    * Epoch da última confirmação do mapa por uma resposta com `valid=true` (0 = nunca ou invalidado).
    *
    * Base gravada até a 6.24.1 não tem a chave: vale a data do último token de entitlement guardado,
    * que só é gravado em resposta com `valid=true`, a mesma que gravou o mapa. Assim a atualização não
    * derruba o modo nuvem até o próximo /validate. A chave com '0' NÃO cai nessa regra.
    */
   public static function getModulesEntitlementSyncedAt(): int {
      // mesma leitura (com memo) do getModulesEntitlement(): uma consulta para as duas chaves
      $values = PluginNextoolConfig::readConfigContext(PluginNextoolEntitlementToken::ENTITLEMENT_CONTEXT);
      if (array_key_exists(self::ENTITLEMENT_SYNCED_AT_KEY, $values)) {
         return max(0, (int) $values[self::ENTITLEMENT_SYNCED_AT_KEY]);
      }
      $legado = (string) ($values['entitlement_token_synced_at'] ?? '');

      return $legado !== '' ? max(0, (int) strtotime($legado)) : 0;
   }

   /**
    * Resumo de saúde do cloud link para o /validate (`cloud_link_saude`, contrato 1.1 §2.13.5; auditoria
    * ME-01): última entrada aceita (ISO 8601), recusas por motivo desde o último resumo aceito pelo
    * ContainerAPI, kid da chave local e desvio do relógio (GLPI menos o horário de quem chamou, em
    * segundos). Os contadores são mantidos pelo guard da entrada (PluginNextoolCloudRequestGuard).
    *
    * Sem ele, o motivo de cada recusa ficava só no log dentro do container do cliente, e a ficha do
    * portal não tinha como dizer se a nuvem chega a este GLPI. Nada aqui é dado pessoal.
    *
    * @return array{ultima_entrada_aceita:?string, recusas:array<string,int>, kid:string, desvio_relogio_s:?int}|null
    *         null = sem vínculo do cloud link (o campo não vai no /validate)
    */
   public static function cloudLinkHealth(): ?array {
      $f = NEXTOOL_PHP_DIR . '/inc/cloudrequestguard.class.php';
      if (!is_file($f)) {
         return null;
      }
      require_once $f;

      return PluginNextoolCloudRequestGuard::healthSummary();
   }

   /**
    * Módulo DEV concedido por licença a ambiente FORA do plano Desenvolvimento.
    *
    * O servidor só inclui um módulo DEV no modules_entitlement quando alguma licença vinculada
    * ao ambiente NOMEIA a chave (o wildcard '*' de cliente não conta). Essa entrada é a prova:
    * o módulo passa a seguir as regras de módulo licenciado (download e atualização com licença
    * ativa, uso livre se já baixado e ever_licensed) e só o selo continua DEV. Sem a entrada
    * (servidor antigo, licença desvinculada) vale a regra de sempre: DEV só no plano
    * Desenvolvimento. O chamador decide o plano; aqui só se lê a prova.
    *
    * @param string     $moduleKey
    * @param array|null $entitlement Mapa da resposta corrente; null = o persistido
    */
   public static function isDevModuleGrantedByLicense(string $moduleKey, ?array $entitlement = null): bool {
      if ($entitlement === null) {
         // Sem o mapa da resposta corrente, vale o ASSINADO; o mapa solto guardado no banco só quando o
         // servidor ainda não mandou prova.
         $proof = PluginNextoolEntitlementToken::storedProof();
         $entitlement = $proof !== null ? $proof['modules'] : self::getModulesEntitlement();
      }
      return !empty($entitlement[$moduleKey]['ever_licensed']);
   }

   /**
    * Aplica proteção anti-pirataria baseada em modules_entitlement.
    *
    * Regras (aplicadas SOMENTE quando comunicação 100% OK):
    * - ever_licensed=true + expired: não faz nada (módulo pode ser instalado/ativado localmente)
    * - ever_licensed=false + never: desativa, desinstala e remove arquivos do módulo PAID
    * - Módulos FREE: NUNCA afetados
    *
    * @param array $entitlement Mapa module_key => {status, ever_licensed}
    */
   protected static function applyModulesEntitlement(array $entitlement, string $origin = ''): void {
      try {
         $manager = PluginNextoolModuleManager::getInstance();
      } catch (Throwable $e) {
         return;
      }

      // (#246) Contexto SUPERVISIONADO = há um humano na tela (Sincronizar, instalar/atualizar
      // módulo, aceitar políticas...). A cron catalogSync (de hora em hora) roda sem ninguém olhando:
      // nela o passo destrutivo (desinstalar + apagar arquivos) NÃO acontece -- só desativa
      // e avisa na aba Novidades. Um falso negativo de entitlement no servidor deixa de
      // apagar módulo pago à noite; a remoção fica para a próxima validação supervisionada,
      // que reconfirma a ausência de licença antes de agir.
      $supervised = $origin !== 'cron_sync';

      foreach ($entitlement as $moduleKey => $info) {
         $status = $info['status'] ?? '';
         $everLicensed = !empty($info['ever_licensed']);

         // Nunca tocar em módulos com ever_licensed=true ou status != 'never'
         if ($everLicensed || $status !== 'never') {
            continue;
         }

         // Verificar se é realmente PAID (defesa em profundidade)
         $billingTier = $manager->getBillingTier($moduleKey);
         if (strtoupper($billingTier) === 'FREE' || strtoupper($billingTier) === 'DEV') {
            continue;
         }

         // Verificar se módulo existe localmente
         $modulePath = $manager->getModulePath($moduleKey);
         if ($modulePath === null || !is_dir($modulePath)) {
            continue; // Não está baixado, nada a fazer
         }

         if (!$supervised) {
            Toolbox::logInFile('plugin_nextool', sprintf(
               '[ENTITLEMENT] Módulo PAID "%s" sem histórico de licença (ever_licensed=false) em origin=%s (não supervisionado): apenas desativado; remoção aguarda validação supervisionada.',
               $moduleKey, $origin
            ) . "\n");
            if ($manager->isEnabled($moduleKey)) {
               $disabled = $manager->disableModule($moduleKey);
               if (empty($disabled['success'])) {
                  // O aviso afirma "módulo desativado": só sai se o desativar de fato aconteceu.
                  Toolbox::logInFile('plugin_nextool', sprintf(
                     "[ENTITLEMENT] Módulo \"%s\" NÃO pôde ser desativado: %s\n",
                     $moduleKey, (string) ($disabled['message'] ?? '')
                  ));
                  continue;
               }
            }
            self::raiseUnsupervisedEntitlementAlert($manager, $moduleKey);
            continue;
         }

         Toolbox::logInFile('plugin_nextool', sprintf(
            '[ENTITLEMENT] Módulo PAID "%s" sem histórico de licença (ever_licensed=false). Desativando e removendo arquivos.',
            $moduleKey
         ) . "\n");

         // Desativar se ativo. Se falhar, não segue para desinstalar nem remover arquivos de um
         // módulo que continua ativo (arquivo faltando no boot derruba o GLPI).
         if ($manager->isEnabled($moduleKey)) {
            $disabled = $manager->disableModule($moduleKey);
            if (empty($disabled['success'])) {
               Toolbox::logInFile('plugin_nextool', sprintf(
                  "[ENTITLEMENT] Módulo \"%s\" NÃO pôde ser desativado; remoção adiada: %s\n",
                  $moduleKey, (string) ($disabled['message'] ?? '')
               ));
               continue;
            }
         }

         // O aviso da cron (se houve) deixa de valer: a remoção supervisionada está acontecendo.
         self::expireUnsupervisedEntitlementAlert($moduleKey);

         // Desinstalar se instalado
         if ($manager->isInstalled($moduleKey)) {
            $manager->uninstallModule($moduleKey);
         }

         // Remover arquivos
         self::removeModuleFiles($modulePath);
      }
   }

   /**
    * (#246) Avisa o admin, na aba Novidades + sino, que a cron desativou um módulo pago sem
    * licença e que a remoção espera um Sincronizar manual. Dedup: 1 aviso por módulo/dia
    * (chave com a data; o AlertManager expira a família anterior ao emitir a nova).
    */
   private static function raiseUnsupervisedEntitlementAlert(PluginNextoolModuleManager $manager, string $moduleKey): void {
      $f = NEXTOOL_PHP_DIR . '/inc/alertmanager.class.php';
      if (is_file($f)) {
         require_once $f;
      }
      if (!class_exists('PluginNextoolAlertManager')) {
         return;
      }
      $name = $moduleKey;
      try {
         $module = $manager->getModule($moduleKey);
         if ($module !== null && trim((string) $module->getName()) !== '') {
            $name = (string) $module->getName();
         }
      } catch (Throwable $e) {
         // nome é cosmético
      }
      PluginNextoolAlertManager::raiseLocal(
         'entitlement_pending:' . $moduleKey . ':' . date('Ymd'),
         sprintf(__('Módulo "%s" desativado: nenhuma licença registrada para este ambiente', 'nextool'), $name),
         __('A sincronização automática detectou que este módulo pago não tem licença vinculada a este ambiente e o desativou. Nada foi removido. Abra a configuração do NexTool e clique em "Sincronizar" para confirmar a situação: se a ausência de licença se confirmar, o módulo será desinstalado e seus arquivos removidos; se houver licença, ele pode ser reativado.', 'nextool'),
         'warning'
      );
   }

   private static function expireUnsupervisedEntitlementAlert(string $moduleKey): void {
      $f = NEXTOOL_PHP_DIR . '/inc/alertmanager.class.php';
      if (is_file($f)) {
         require_once $f;
      }
      if (class_exists('PluginNextoolAlertManager')) {
         PluginNextoolAlertManager::expireLocalFamily('entitlement_pending:' . $moduleKey . ':');
      }
   }

   /**
    * Remove recursivamente o diretório de um módulo.
    */
   private static function removeModuleFiles(string $path): void {
      if (!is_dir($path)) {
         return;
      }

      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      PluginNextoolFileHelper::deleteDirectory($path, false);

      @rmdir($path);

      Toolbox::logInFile('plugin_nextool', sprintf(
         '[ENTITLEMENT] Arquivos removidos: %s', $path
      ) . "\n");
   }

   /**
    * Persiste hint de atualização do core recebida do ContainerAPI.
    * Apenas atualiza update_available e latest_available_version;
    * NÃO sobrescreve staged_target_version/staged_source/staged_at (controlados pelo CoreUpdater).
    */
   private static function persistCoreUpdateHint(array $hint): void {
      $available = !empty($hint['available']);
      // core_update.blocked (#285): versão nova que este servidor não pode instalar (PHP/GLPI fora da faixa).
      $blocked = '';
      if (!$available && !empty($hint['blocked']) && is_array($hint['blocked'])) {
         require_once NEXTOOL_PHP_DIR . '/inc/coreupdater.class.php';
         $blocked = (string) json_encode(PluginNextoolCoreUpdater::normalizeBlocked($hint['blocked']), JSON_UNESCAPED_UNICODE);
      }
      self::persistConfig('plugin:nextool_core_update', [
         'update_available'         => $available ? '1' : '0',
         'latest_available_version' => $available ? (string)($hint['latest_version'] ?? '') : '',
         'blocked'                  => $blocked,
      ], 'core_update hint');
   }

   /**
    * Entrega ao console os alertas vindos do servidor e recolhe os revogados. Esquema e escrita da
    * tabela são do `PluginNextoolAlertManager` (nextool-dev#309): aqui ficam só a leitura da
    * resposta e o canal de notificações.
    */
   private static function persistAlerts(array $alerts, array $revokedIds = []): void {
      if ($alerts === [] && $revokedIds !== [] && !PluginNextoolAlertManager::tableExists()) {
         return; // nada entregue ainda: não há o que revogar (e nada a criar)
      }
      PluginNextoolAlertManager::ensureSchema();
      foreach ($alerts as $alert) {
         $remoteId = (int)($alert['id'] ?? 0);
         if ($remoteId <= 0) { continue; }
         $data = [
            'title'      => trim((string)($alert['title'] ?? '')),
            'body'       => trim((string)($alert['body'] ?? '')),
            'alert_type' => trim((string)($alert['alert_type'] ?? 'info')),
            'date_start' => !empty($alert['date_start']) ? (string)$alert['date_start'] : null,
            'date_end'   => !empty($alert['date_end']) ? (string)$alert['date_end'] : null,
         ];
         try {
            $inserted = PluginNextoolAlertManager::upsertRemote($remoteId, $data);
            if ($inserted === true) {
               // Alerta NOVO também vai pro canal de notificações (sino por usuário,
               // audiência = admins da base). Só no INSERT: edição não re-notifica. Sem a
               // linha gravada, o sino não avisa de um comunicado que o console não mostra.
               self::publishAlertNotification($remoteId, $data);
            } elseif ($inserted === null) {
               Toolbox::logInFile('plugin_nextool', 'LicenseValidator: alerta #' . $remoteId . " não gravado\n");
            }
         } catch (Throwable $e) {
            Toolbox::logInFile('plugin_nextool', 'LicenseValidator: falha ao persistir alerta #' . $remoteId . ' - ' . $e->getMessage() . "\n");
         }
      }

      // Revogação (#239): roda DEPOIS do upsert para o revogado vencer caso o mesmo id venha nas
      // duas listas. A notificação do sino é recolhida pelo dispatcher (`resolves` do canal), sem
      // release do consumidor.
      if ($revokedIds === []) {
         return;
      }
      try {
         $present = PluginNextoolAlertManager::revokeRemote($revokedIds);
         if ($present !== []) {
            Toolbox::logInFile('plugin_nextool', sprintf(
               "LicenseValidator: %d alerta(s) revogado(s) na origem removido(s) do console: %s\n",
               count($present), implode(',', $present)
            ));
            if (class_exists('PluginNextoolHookDispatcher')
                && method_exists('PluginNextoolHookDispatcher', 'retractNotification')) {
               $keys = array_map(static fn(int $id): string => 'nextool.server_alert:' . $id, $present);
               PluginNextoolHookDispatcher::retractNotification($keys);
            }
         }
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: falha ao revogar alertas - ' . $e->getMessage() . "\n");
      }
   }

   /**
    * Auto-cura do secret HMAC stale: limpa o secret LOCAL (identifier preservado)
    * e re-bootstrapa imediatamente. Chamado apenas quando o servidor respondeu
    * 401 code=environment_not_provisioned -- ou seja, o servidor NÃO tem secret
    * para este identifier (reset de provisionamento) e o bootstrap re-provisiona
    * a MESMA identidade (provisionSecret($identifier)); nenhum secret trafega
    * fora do canal normal de bootstrap.
    *
    * Público desde #241: também acionado pelo fluxo de vínculo de conta
    * (ajax/account_action.php) sob o MESMO guard estrito (só environment_not_provisioned).
    *
    * @return array{identifier: string, secret: string}|null null = cura falhou
    *         (fica o 401 desta rodada; próxima sincronização tenta de novo)
    */
   public static function healStaleSecret(string $distributionBaseUrl, string $clientIdentifier): ?array {
      try {
         require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';
         require_once NEXTOOL_PHP_DIR . '/inc/distributionclient.class.php';

         Toolbox::logInFile('plugin_nextool', sprintf(
            'LicenseValidator: 401 environment_not_provisioned para %s -- secret local stale; iniciando auto-cura (re-bootstrap do mesmo identifier).',
            $clientIdentifier
         ) . "\n");

         $boot = PluginNextoolDistributionClient::bootstrapClientSecret($distributionBaseUrl, $clientIdentifier);
         $secret = isset($boot['secret']) ? trim((string)$boot['secret']) : '';
         if ($secret === '') {
            Toolbox::logInFile('plugin_nextool', sprintf(
               'LicenseValidator: auto-cura falhou (bootstrap sem secret; erro=%s http=%s).',
               (string)($boot['error'] ?? '-'), (string)($boot['http_code'] ?? '-')
            ) . "\n");
            return null;
         }

         // reenrolled=true: FREE órfão ganhou identidade NOVA (caminho reenroll-v1).
         $newIdentifier = !empty($boot['reenrolled']) && !empty($boot['environment_id'])
            ? trim((string)$boot['environment_id'])
            : $clientIdentifier;

         // Persiste nos 3 lugares (main_configs + distribution + provisioning).
         PluginNextoolConfig::adoptIdentity($newIdentifier, $secret);

         Toolbox::logInFile('plugin_nextool', sprintf(
            'LicenseValidator: auto-cura OK -- secret re-provisionado para %s%s.',
            $newIdentifier,
            $newIdentifier !== $clientIdentifier ? ' (identidade NOVA por re-enroll)' : ' (mesma identidade)'
         ) . "\n");

         return ['identifier' => $newIdentifier, 'secret' => $secret];
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: auto-cura do secret falhou - ' . $e->getMessage() . "\n");
         return null;
      }
   }

   /**
    * Publica um alerta recém-recebido no canal de notificações (sino por usuário
    * via módulo de notificações). Fail-silent por contrato do canal: publicar
    * nunca pode quebrar a sincronização; ambiente sem o módulo consumidor apenas
    * não exibe (o popup/aba Novidades continuam cobrindo).
    */
   private static function publishAlertNotification(int $remoteId, array $data): void {
      // Conteúdo das guias Serviços/Novidades (nextool-dev#277) não é aviso: não vai para o sino.
      if (in_array((string) ($data['alert_type'] ?? ''), PluginNextoolAlertManager::VITRINE_TYPES, true)) {
         return;
      }
      try {
         if (!class_exists('PluginNextoolHookDispatcher')
             || !method_exists('PluginNextoolHookDispatcher', 'dispatchNotification')) {
            return;
         }
         $severityMap = ['critical' => 'critical', 'warning' => 'warning', 'promo' => 'info', 'info' => 'info'];
         PluginNextoolHookDispatcher::dispatchNotification([
            'source_key' => 'nextool.server_alert',
            'title'      => (string)($data['title'] ?? ''),
            'message'    => strip_tags((string)($data['body'] ?? '')),
            'url'        => '/plugins/nextool/front/nextoolconfig.form.php?id=1&forcetab=' . rawurlencode('PluginNextoolMainConfig$4'),
            'severity'   => $severityMap[(string)($data['alert_type'] ?? 'info')] ?? 'info',
            // Audiência resolvida na LEITURA pelo consumidor: admins da base
            // (canAccessAdminTabs) -- nunca "todos os usuários".
            'audience'   => ['type' => 'base_admins'],
            'dedup_key'  => 'nextool.server_alert:' . $remoteId,
            'expires_at' => $data['date_end'] ?? null,
         ]);
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', 'LicenseValidator: falha ao publicar alerta #' . $remoteId . ' no canal - ' . $e->getMessage() . "\n");
      }
   }
}