<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Distribution Client
 * -------------------------------------------------------------------------
 * Cliente responsável por conversar com o ContainerAPI para distribuição
 * remota de módulos (manifestos, download de pacotes, bootstrap de
 * segredo HMAC, etc.).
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

require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/licenseconfig.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/hmacsignaturetrait.class.php';
require_once NEXTOOL_PHP_DIR . '/inc/distributionexception.class.php';

class PluginNextoolDistributionClient {

   use PluginNextoolHmacSignatureTrait;

   /** Versão mínima exigida pelo servidor no último `nextool_upgrade_required` (null = não houve). */
   private ?string $lastUpgradeRequiredVersion = null;

   /** Código da RuntimeException lançada quando o servidor exige base mais nova. */
   public const CODE_UPGRADE_REQUIRED = 426;

   public function getLastUpgradeRequiredVersion(): ?string {
      return $this->lastUpgradeRequiredVersion;
   }

   public function __construct(
      private string $baseUrl,
      private string $clientIdentifier = '',
      private string $clientSecret = ''
   ) {
      $this->baseUrl = rtrim($this->baseUrl, '/');
   }
   /**
    * Tenta obter o client_secret via bootstrap no ContainerAPI.
    *
    * Anuncia a capability `reenroll-v1`: se o identifier já estiver provisionado no servidor
    * (segredo local perdido ou identidade colidida) e o ambiente for comprovadamente FREE, o
    * servidor cunha uma identidade NOVA e a retorna em `environment_id` + `reenrolled: true`
    * (o segredo antigo nunca trafega). O chamador DEVE adotar a identidade nova quando
    * `reenrolled` vier true (PluginNextoolConfig::adoptIdentity).
    *
    * @return array{secret: ?string, error: ?string, http_code: int, message: ?string, retry_after: ?int, environment_id: ?string, reenrolled: bool}
    */
   public static function bootstrapClientSecret(string $baseUrl, string $clientIdentifier): array {
      $baseUrl = rtrim($baseUrl, '/');
      if ($baseUrl === '' || $clientIdentifier === '') {
         return [
            'secret'      => null,
            'error'       => 'invalid_config',
            'http_code'   => 0,
            'message'     => __('URL do ContainerAPI ou identificador do ambiente não configurados.', 'nextool'),
            'retry_after' => null,
            'environment_id' => null,
            'reenrolled'  => false,
         ];
      }

      // domain/glpi_version alimentam a telemetria inicial caso o servidor cunhe identidade nova.
      $domain = '';
      if (!empty($GLOBALS['CFG_GLPI']['url_base'])) {
         $domain = (string) (parse_url((string) $GLOBALS['CFG_GLPI']['url_base'], PHP_URL_HOST) ?: '');
      }
      $payload = json_encode(array_filter([
         'client_identifier' => $clientIdentifier,
         'domain'            => $domain !== '' ? $domain : null,
         'glpi_version'      => defined('GLPI_VERSION') ? GLPI_VERSION : null,
      ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

      $bootstrapHeaders = [
         'Content-Type: application/json',
         'X-Nextool-Caps: reenroll-v1',
      ];
      if (!isset($GLOBALS['nextool_request_group_id'])) {
         require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';
         $GLOBALS['nextool_request_group_id'] = PluginNextoolConfig::generateRequestGroupId();
      }
      $bootstrapHeaders[] = 'X-Request-Group-Id: ' . $GLOBALS['nextool_request_group_id'];

      // Transporte único (PluginNextoolFileHelper::httpSend): cliente do core, com o proxy do GLPI.
      // $curlErrno segue sendo o errno do cURL quando a falha é de rede (0 se desconhecido).
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      $response = false;
      $httpCode = 0;
      $curlError = '';
      $curlErrno = 0;
      try {
         $http = PluginNextoolFileHelper::httpSend($baseUrl . '/api/distribution/bootstrap', [
            'method'  => 'POST',
            'body'    => $payload ?: '',
            'headers' => $bootstrapHeaders,
            'timeout' => 30,
         ]);
         $response = (string) $http['body'];
         $httpCode = (int) $http['http_code'];
      } catch (Throwable $transportError) {
         $curlError = $transportError->getMessage();
         $curlErrno = (int) $transportError->getCode();
      }

      // Falha de conexão (DNS, timeout, SSL, rede)
      if ($response === false) {
         $networkMessage = match (true) {
            $curlErrno === CURLE_OPERATION_TIMEDOUT
               => __('Tempo limite excedido ao conectar com o servidor de licenciamento. Verifique se o servidor está acessível.', 'nextool'),
            $curlErrno === CURLE_COULDNT_RESOLVE_HOST
               => sprintf(__('Não foi possível resolver o endereço do servidor de licenciamento (%s). Verifique a configuração de DNS.', 'nextool'), parse_url($baseUrl, PHP_URL_HOST) ?: $baseUrl),
            in_array($curlErrno, [CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, CURLE_SSL_CACERT], true)
               => __('Erro de certificado SSL ao conectar com o servidor de licenciamento. Verifique se o certificado do servidor é válido.', 'nextool'),
            $curlErrno === CURLE_COULDNT_CONNECT
               => sprintf(__('Não foi possível conectar com o servidor de licenciamento (%s). Verifique se há um firewall bloqueando a conexão.', 'nextool'), parse_url($baseUrl, PHP_URL_HOST) ?: $baseUrl),
            default
               => sprintf(__('Erro de rede ao conectar com o servidor de licenciamento: %s', 'nextool'), $curlError),
         };

         Toolbox::logInFile('plugin_nextool', sprintf(
            'Bootstrap HMAC falhou - erro de rede (curl errno %d): %s',
            $curlErrno,
            $curlError
         ) . "\n");

         return [
            'secret'      => null,
            'error'       => 'network_error',
            'http_code'   => 0,
            'message'     => $networkMessage,
            'retry_after' => null,
            'environment_id' => null,
            'reenrolled'  => false,
         ];
      }

      $data = json_decode($response, true);

      // Resposta HTTP com erro
      if ($httpCode >= 300) {
         $serverError = is_array($data) ? ($data['error'] ?? null) : null;
         $serverMessage = is_array($data) ? ($data['message'] ?? null) : null;
         $retryAfter = is_array($data) ? (isset($data['retry_after']) ? (int) $data['retry_after'] : null) : null;

         $userMessage = match (true) {
            $httpCode === 429
               => sprintf(__('O servidor de licenciamento está temporariamente limitando requisições. Tente novamente em %d segundos.', 'nextool'), $retryAfter ?? 60),
            $httpCode === 503
               => __('O servidor de licenciamento está temporariamente indisponível por medida de segurança. Tente novamente em alguns minutos.', 'nextool'),
            // 409 = ambiente já provisionado: a mensagem do servidor é orientativa (LICENSED ->
            // contato com o suporte). Exibe-a direto, sem o prefixo "erro inesperado".
            $httpCode === 409 && is_string($serverMessage) && $serverMessage !== ''
               => $serverMessage,
            $httpCode === 400
               => sprintf(__('Requisição inválida para o servidor de licenciamento: %s', 'nextool'), $serverMessage ?? 'payload inválido'),
            $httpCode >= 500
               => sprintf(__('Erro interno no servidor de licenciamento (HTTP %d). Tente novamente em instantes.', 'nextool'), $httpCode),
            default
               => sprintf(__('O servidor de licenciamento retornou um erro inesperado (HTTP %d): %s', 'nextool'), $httpCode, $serverMessage ?? 'sem detalhes'),
         };

         Toolbox::logInFile('plugin_nextool', sprintf(
            'Bootstrap HMAC falhou - HTTP %d, error: %s, message: %s',
            $httpCode,
            $serverError ?? '(none)',
            $serverMessage ?? '(none)'
         ) . "\n");

         return [
            'secret'      => null,
            'error'       => $serverError ?? 'http_error',
            'http_code'   => $httpCode,
            'message'     => $userMessage,
            'retry_after' => $retryAfter,
            'environment_id' => null,
            'reenrolled'  => false,
         ];
      }

      // Resposta 2xx mas JSON inválido
      if (!is_array($data)) {
         $snippet = trim(preg_replace('/\s+/', ' ', substr((string) $response, 0, 500)));
         $contentHint = '';
         if ($snippet === '') {
            $contentHint = 'body vazio';
         } elseif (preg_match('/<(html|br|b|div|!DOCTYPE)/i', $snippet)) {
            $contentHint = 'HTML detectado (provável erro PHP ou página de proxy/WAF)';
         } else {
            $contentHint = 'conteúdo não-JSON (json_last_error: ' . json_last_error_msg() . ')';
         }
         Toolbox::logInFile('plugin_nextool', sprintf(
            'Bootstrap HMAC falhou - %s (HTTP %d). Body: %s',
            $contentHint,
            $httpCode,
            $snippet
         ) . "\n");
         return [
            'secret'      => null,
            'error'       => 'invalid_response',
            'http_code'   => $httpCode,
            'message'     => __('O servidor de licenciamento retornou uma resposta inválida. Tente novamente em instantes.', 'nextool'),
            'retry_after' => null,
            'environment_id' => null,
            'reenrolled'  => false,
         ];
      }

      // Resposta 2xx, JSON válido, mas sem client_secret
      $secret = $data['client_secret'] ?? null;
      if (!is_string($secret) || $secret === '') {
         Toolbox::logInFile('plugin_nextool', sprintf(
            'Bootstrap HMAC falhou - resposta JSON sem client_secret (HTTP %d): %s',
            $httpCode,
            substr(json_encode($data), 0, 500)
         ) . "\n");
         return [
            'secret'      => null,
            'error'       => 'missing_secret',
            'http_code'   => $httpCode,
            'message'     => __('O servidor de licenciamento não retornou a chave de segurança esperada. Tente novamente em instantes.', 'nextool'),
            'retry_after' => null,
            'environment_id' => null,
            'reenrolled'  => false,
         ];
      }

      // Re-enroll por substituição: o servidor cunhou identidade NOVA para este ambiente
      // (FREE órfão). O environment_id retornado difere do enviado; o chamador deve adotá-lo.
      $reenrolled = ($data['reenrolled'] ?? false) === true;
      $newEnvironmentId = isset($data['environment_id']) && is_string($data['environment_id']) && $data['environment_id'] !== ''
         ? $data['environment_id']
         : null;
      if ($reenrolled && $newEnvironmentId !== null) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            'Bootstrap: servidor re-registrou o ambiente (identidade órfã %s substituída por %s).',
            $clientIdentifier,
            $newEnvironmentId
         ) . "\n");
      }

      return [
         'secret'      => $secret,
         'error'       => null,
         'http_code'   => $httpCode,
         'message'     => null,
         'retry_after' => null,
         'environment_id' => $newEnvironmentId,
         'reenrolled'  => $reenrolled && $newEnvironmentId !== null,
      ];
   }

   /**
    * Baixa o pacote do módulo, valida o hash e extrai para o diretório local
    *
    * @throws Exception
    */
   public function downloadModule(string $moduleKey): array {
      $manifest = $this->requestManifest($moduleKey);

      $downloadUrl = $manifest['download_url'] ?? '';
      $hashExpected = $manifest['hash_sha256'] ?? '';
      $version = $manifest['version'] ?? 'unknown';

      if ($downloadUrl === '' || $hashExpected === '') {
         throw new RuntimeException(__('Manifesto inválido retornado pelo ContainerAPI.', 'nextool'));
      }

      $downloadPath = $this->downloadPackage($downloadUrl, $moduleKey, $version);
      try {
         $this->verifyHash($downloadPath, $hashExpected);
         // Assinatura offline de {módulo, versão, hash do arquivo baixado} (#306): sem ela, nada é extraído.
         require_once NEXTOOL_PHP_DIR . '/inc/modulesignature.class.php';
         PluginNextoolModuleSignature::assertValid($manifest, $moduleKey, (string) hash_file('sha256', $downloadPath));
      } catch (Throwable $e) {
         // Pacote recusado não fica esquecido no diretório temporário.
         @unlink($downloadPath);
         throw $e;
      }

      // Detectar formato do artefato e renomear com extensão correta (PharData exige)
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      $format = PluginNextoolFileHelper::detectArchiveFormat($downloadPath);
      if ($format === 'tar.gz') {
         $packagePath = $downloadPath . '.tar.gz';
      } elseif ($format === 'zip') {
         $packagePath = $downloadPath . '.zip';
      } else {
         @unlink($downloadPath);
         throw new RuntimeException(__('Formato de artefato não reconhecido.', 'nextool'));
      }
      if (!rename($downloadPath, $packagePath)) {
         @unlink($downloadPath);
         throw new RuntimeException(__('Falha ao preparar artefato para extração.', 'nextool'));
      }

      require_once NEXTOOL_PHP_DIR . '/inc/modulespath.inc.php';
      $destination = NEXTOOL_MODULES_BASE . '/' . $moduleKey;
      $this->extractPackage($packagePath, $destination, $moduleKey);

      return [
         'module'  => $moduleKey,
         'version' => $version,
      ];
   }

   private function requestManifest(string $moduleKey): array {
      if (!$this->supportsSignedRequests()) {
         throw new RuntimeException(__('Integração HMAC não configurada. Informe o identificador e o segredo na aba de distribuição.', 'nextool'));
      }

      return $this->requestManifestSigned($moduleKey);
   }

   private function requestManifestSigned(string $moduleKey): array {
      $payload = $this->buildSignedPayload($moduleKey);
      $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      if ($body === false) {
        throw new RuntimeException(__('Falha ao montar payload de manifesto.', 'nextool'));
      }

      $requestHeaders = array_merge(
         ['Content-Type: application/json'],
         self::buildHmacHeadersV2($this->clientIdentifier, '/api/distribution/install-request', $body, $this->clientSecret)
      );
      if (!isset($GLOBALS['nextool_request_group_id'])) {
         $GLOBALS['nextool_request_group_id'] = PluginNextoolConfig::generateRequestGroupId();
      }
      $requestHeaders[] = 'X-Request-Group-Id: ' . $GLOBALS['nextool_request_group_id'];

      $response = $this->performRequest($this->baseUrl . '/api/distribution/install-request', [
         'method' => 'POST',
         'body' => $body,
         'headers' => $requestHeaders,
         'timeout' => 60,
      ]);

      return $this->extractManifestData($response);
   }

   private function downloadPackage(string $url, string $moduleKey, string $version): string {
      $tmpDir = GLPI_TMP_DIR . '/nextool_remote';
      if (!is_dir($tmpDir)) {
         mkdir($tmpDir, 0755, true);
      }

      $downloadPath = $tmpDir . '/' . $moduleKey . '-' . $version . '-' . uniqid() . '.download';

      $headers = [];
      if ($this->clientIdentifier !== '') {
         $headers[] = 'X-Client-Identifier: ' . $this->clientIdentifier;
      }
      if (!isset($GLOBALS['nextool_request_group_id'])) {
         $GLOBALS['nextool_request_group_id'] = PluginNextoolConfig::generateRequestGroupId();
      }
      $headers[] = 'X-Request-Group-Id: ' . $GLOBALS['nextool_request_group_id'];

      // Transporte único (PluginNextoolFileHelper::downloadToFile): cliente do core, com o proxy do GLPI.
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      try {
         $download = PluginNextoolFileHelper::downloadToFile($url, $downloadPath, [
            'headers' => $headers,
            'timeout' => 120,
         ]);
      } catch (Throwable $e) {
         @unlink($downloadPath);
         throw new RuntimeException(sprintf(__('Falha ao baixar módulo (HTTP %s): %s', 'nextool'), 0, $e->getMessage()));
      }
      if ($download['http_code'] >= 300 || $download['bytes'] <= 0) {
         @unlink($downloadPath);
         throw new RuntimeException(sprintf(__('Falha ao baixar módulo (HTTP %s): %s', 'nextool'), $download['http_code'], ''));
      }

      return $downloadPath;
   }

   private function verifyHash(string $filePath, string $expected): void {
      $real = hash_file('sha256', $filePath);
      $expected = strtolower(trim($expected));
      if (strpos($expected, ' ') !== false) {
         $expected = explode(' ', $expected)[0];
      }

      if (!hash_equals($expected, $real)) {
         throw new RuntimeException(__('Hash SHA256 inválido para o pacote baixado.', 'nextool'));
      }
   }

   private function extractPackage(string $filePath, string $destination, string $moduleKey): void {
      $tmpExtract = GLPI_TMP_DIR . '/nextool_remote/extracted_' . uniqid();
      if (!is_dir($tmpExtract)) {
         mkdir($tmpExtract, 0755, true);
      }

      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';

      try {
         $this->extractPackageInto($filePath, $tmpExtract, $destination, $moduleKey);
      } finally {
         // Sucesso ou falha: a área de extração e o pacote não ficam no diretório temporário.
         try {
            if (is_dir($tmpExtract)) {
               $this->deleteDir($tmpExtract);
            }
         } catch (Throwable $e) {
            Toolbox::logInFile('plugin_nextool', sprintf("Falha ao limpar a extração de %s: %s\n", $moduleKey, $e->getMessage()));
         }
         if (is_file($filePath)) {
            @unlink($filePath);
         }
      }
   }

   private function extractPackageInto(string $filePath, string $tmpExtract, string $destination, string $moduleKey): void {

      if (str_ends_with($filePath, '.tar.gz')) {
         // Formato preferencial - PharData (built-in, sem dependência externa)
         try {
            $phar = new PharData($filePath);
            PluginNextoolFileHelper::assertSecureArchiveEntries(
               $phar,
               sprintf('pacote do módulo %s', $moduleKey),
               $filePath
            );
            $phar->extractTo($tmpExtract, null, true);
         } catch (Throwable $e) {
            @unlink($filePath);
            throw new RuntimeException(sprintf(
               __('Falha ao extrair pacote do módulo %s: %s', 'nextool'),
               $moduleKey,
               $e->getMessage()
            ));
         }
      } elseif (str_ends_with($filePath, '.zip')) {
         // Fallback - ZipArchive (requer ext-zip)
         if (!class_exists('ZipArchive')) {
            @unlink($filePath);
            throw new RuntimeException(
               __('A extensão php-zip não está instalada neste servidor. Solicite ao administrador que instale a extensão (ex: apt install php-zip ou yum install php-zip) e reinicie o PHP.', 'nextool')
            );
         }
         $zip = new ZipArchive();
         if ($zip->open($filePath) !== true) {
            @unlink($filePath);
            throw new RuntimeException(__('Não foi possível abrir o pacote do módulo.', 'nextool'));
         }
         try {
            PluginNextoolFileHelper::assertSecureArchiveEntries(
               $zip,
               sprintf('pacote do módulo %s', $moduleKey)
            );
         } catch (Throwable $e) {
            $zip->close();
            @unlink($filePath);
            throw $e;
         }
         if (!$zip->extractTo($tmpExtract)) {
            $zip->close();
            @unlink($filePath);
            throw new RuntimeException(__('Falha ao extrair pacote do módulo.', 'nextool'));
         }
         $zip->close();
      } else {
         @unlink($filePath);
         throw new RuntimeException(sprintf(
            __('Formato de artefato não suportado: %s', 'nextool'),
            pathinfo($filePath, PATHINFO_EXTENSION)
         ));
      }

      $candidate = $tmpExtract . '/' . $moduleKey;
      if (!is_dir($candidate)) {
         // Caso o artefato não contenha pasta raiz, usa diretório temporário
         $candidate = $tmpExtract;
      }

      $this->ensureWritableDirectory(dirname($destination));
      if (is_dir($destination)) {
         $this->ensureWritableDirectory($destination);
      }

      $this->replaceModuleDirectory($candidate, $destination, $moduleKey);
      $this->invalidateModuleCaches($destination);
   }

   /**
    * Troca o diretório do módulo pelo conteúdo extraído, sem janela em que o módulo fica sem arquivos.
    *
    * Até a 6.59.0 o destino era apagado e só depois recebia a cópia: uma falha no meio (disco cheio,
    * permissão) deixava o módulo vazio ou parcial, e um módulo ATIVO com `require` faltando derruba o
    * boot. Agora: copia para um diretório irmão (mesmo sistema de arquivos), confere a estrutura
    * mínima, renomeia o atual para `.old`, renomeia o novo para o destino e só então apaga o antigo.
    * Qualquer falha antes da troca deixa o módulo como estava; se a troca falhar no meio, o antigo é
    * devolvido. Os irmãos começam por ponto: a descoberta de módulos (`glob('*')`) não os enxerga.
    */
   private function replaceModuleDirectory(string $source, string $destination, string $moduleKey): void {
      $parent  = dirname($destination);
      $name    = basename($destination);
      $suffix  = uniqid();
      $staging  = $parent . '/.' . $name . '.new-' . $suffix;
      $previous = $parent . '/.' . $name . '.old-' . $suffix;

      $this->cleanupReplaceLeftovers($parent, $name);

      try {
         $this->recursiveCopy($source, $staging);

         // Estrutura mínima de um módulo (a mesma que a descoberta procura).
         if (!is_file($staging . '/module.json') && !is_file($staging . '/inc/' . $moduleKey . '.class.php')) {
            throw new RuntimeException(sprintf(
               __('O pacote do módulo %s não tem a estrutura esperada (module.json ou classe principal).', 'nextool'),
               $moduleKey
            ));
         }

         $hadPrevious = is_dir($destination);
         if ($hadPrevious && !$this->renameWithRetry($destination, $previous, $moduleKey)) {
            throw new RuntimeException(sprintf(
               __('Não foi possível substituir os arquivos do módulo %s. Algum arquivo da pasta de módulos pode estar em uso (antivírus, indexador): tente de novo e, se persistir, verifique as permissões e as exceções do antivírus.', 'nextool'),
               $moduleKey
            ));
         }
         if (!$this->renameWithRetry($staging, $destination, $moduleKey)) {
            if ($hadPrevious) {
               @rename($previous, $destination);
            } elseif ($this->copyIntoFreshDestination($staging, $destination, $moduleKey)) {
               // Instalação nova: sem módulo anterior não há o que quebrar, a cópia direta resolve.
               $this->deleteStagingQuietly($staging);
               return;
            }
            throw new RuntimeException(sprintf(
               __('Não foi possível substituir os arquivos do módulo %s. Algum arquivo da pasta de módulos pode estar em uso (antivírus, indexador): tente de novo e, se persistir, verifique as permissões e as exceções do antivírus.', 'nextool'),
               $moduleKey
            ));
         }
      } catch (Throwable $e) {
         try {
            if (is_dir($staging)) {
               $this->deleteDir($staging);
            }
         } catch (Throwable $cleanupError) {
            // sobra é recolhida na próxima troca (cleanupReplaceLeftovers)
         }
         throw $e;
      }

      // A troca já valeu: falha ao apagar o antigo não desfaz nada (a sobra sai na próxima troca).
      try {
         if (is_dir($previous)) {
            $this->deleteDir($previous);
         }
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "Arquivos antigos do módulo %s não puderam ser removidos (%s): %s\n", $moduleKey, $previous, $e->getMessage()
         ));
      }
   }

   /**
    * `rename()` com novas tentativas. No Windows, renomear uma pasta recém-gravada falha por alguns
    * instantes enquanto o antivírus ou o indexador ainda seguram os arquivos (chamado 6858, barcode).
    * O motivo real vai para o log: o `@` sozinho escondia a causa.
    */
   private function renameWithRetry(string $from, string $to, string $moduleKey): bool {
      $waitsMs = [0, 100, 250, 500, 1000];
      $lastError = '';
      foreach ($waitsMs as $waitMs) {
         if ($waitMs > 0) {
            usleep($waitMs * 1000);
            clearstatcache();
         }
         if (@rename($from, $to)) {
            return true;
         }
         $lastError = (string) (error_get_last()['message'] ?? '');
      }
      Toolbox::logInFile('plugin_nextool', sprintf(
         "Troca de diretório do módulo %s falhou após %d tentativas (%s -> %s): %s\n",
         $moduleKey, count($waitsMs), $from, $to, $lastError
      ));
      return false;
   }

   /** Instalação nova sem `rename` possível: copia o conteúdo para o destino (ainda inexistente). */
   private function copyIntoFreshDestination(string $staging, string $destination, string $moduleKey): bool {
      try {
         $this->recursiveCopy($staging, $destination);
         return true;
      } catch (Throwable $e) {
         Toolbox::logInFile('plugin_nextool', sprintf(
            "Cópia direta do módulo %s falhou: %s\n", $moduleKey, $e->getMessage()
         ));
         try {
            if (is_dir($destination)) {
               $this->deleteDir($destination);
            }
         } catch (Throwable $cleanupError) {
            // destino parcial de módulo que nunca existiu: a próxima instalação sobrescreve
         }
         return false;
      }
   }

   private function deleteStagingQuietly(string $staging): void {
      try {
         if (is_dir($staging)) {
            $this->deleteDir($staging);
         }
      } catch (Throwable $e) {
         // sobra é recolhida na próxima troca (cleanupReplaceLeftovers)
      }
   }

   /** Remove sobras `.<módulo>.new-*` / `.<módulo>.old-*` de uma troca anterior interrompida. */
   private function cleanupReplaceLeftovers(string $parent, string $name): void {
      // Troca que parou entre os dois renames e não conseguiu devolver o antigo: o módulo ficou sem
      // diretório e o `.old` é a ÚNICA cópia. Devolve em vez de apagar.
      if (!is_dir($parent . '/' . $name)) {
         $olds = glob($parent . '/.' . $name . '.old-*', GLOB_ONLYDIR) ?: [];
         if ($olds !== []) {
            rsort($olds);
            if (@rename($olds[0], $parent . '/' . $name)) {
               Toolbox::logInFile('plugin_nextool', sprintf("Diretório do módulo %s recuperado de uma troca interrompida.\n", $name));
            }
         }
      }
      foreach (['new', 'old'] as $kind) {
         foreach (glob($parent . '/.' . $name . '.' . $kind . '-*', GLOB_ONLYDIR) ?: [] as $leftover) {
            try {
               $this->deleteDir($leftover);
            } catch (Throwable $e) {
               Toolbox::logInFile('plugin_nextool', sprintf("Sobra de troca não removida (%s): %s\n", $leftover, $e->getMessage()));
            }
         }
      }
   }

   private function performRequest(string $url, array $options = []): array {
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      // Relógio fora da janela (401): o helper aprende o horário oficial e repete com esta reassinatura.
      if ($this->clientSecret !== '' && $this->baseUrl !== '' && str_starts_with($url, $this->baseUrl)) {
         $path = substr($url, strlen($this->baseUrl));
         $body = (string) ($options['body'] ?? '');
         $method = (string) ($options['method'] ?? 'GET');
         $secret = $this->clientSecret;
         $options['resign'] = static fn (array $headers): array
            => self::resignHmacHeadersV2($headers, $path, $body, $secret, $method);
      }
      return PluginNextoolFileHelper::performHttpRequest($url, $options);
   }

   private function supportsSignedRequests(): bool {
      return $this->clientIdentifier !== '' && $this->clientSecret !== '';
   }

   private function extractManifestData(array $response): array {
      $data = json_decode($response['body'], true);
      $this->registerCommOutcome($response, is_array($data) ? $data : null);
      if (!is_array($data)) {
         throw new RuntimeException(__('Resposta inválida do ContainerAPI.', 'nextool'));
      }

      if ($response['http_code'] >= 300) {
         $message = PluginNextoolConfig::plainServerText($data['message'] ?? $data['error'] ?? '');
         if ($message === '') {
            $message = __('Erro desconhecido', 'nextool');
         }
         if (($data['error'] ?? '') === 'nextool_upgrade_required') {
            $minVer = $data['min_version_nextools'] ?? null;
            // A versão entra na mensagem e num alerta: só o formato de versão é aceito.
            if (!is_string($minVer) || preg_match('/^[0-9][0-9A-Za-z.\-]{0,30}$/', trim($minVer)) !== 1) {
               $minVer = null;
            }
            $message = $minVer !== null && $minVer !== ''
               ? sprintf(
                  __('Para atualizar é necessário estar utilizando o Nextool versão %s ou superior.', 'nextool'),
                  $minVer
               )
               : __('É necessário atualizar o plugin Nextool para a versão mais recente para baixar ou atualizar módulos.', 'nextool');
            $message .= ' ' . __('Atualize em:', 'nextool') . ' https://nextoolsolutions.com/produtos/plugin-nextools-glpi';
            // Código 426 (Upgrade Required): o chamador distingue esta recusa das demais
            // sem inspecionar a string e emite o alerta local (PrereqCheck, nextool-dev#260).
            $this->lastUpgradeRequiredVersion = $minVer !== null && trim((string)$minVer) !== '' ? trim((string)$minVer) : null;
            throw new RuntimeException($message, self::CODE_UPGRADE_REQUIRED);
         }
         $message = sprintf(__('Falha ao solicitar manifesto de distribuição: %s', 'nextool'), $message);
         throw new RuntimeException($message);
      }

      return $data;
   }

   private function buildSignedPayload(string $moduleKey): array {
      $payload = [
         'module_key' => $moduleKey,
      ];

      $licenseConfig = PluginNextoolLicenseConfig::getDefaultConfig();
      if (!empty($licenseConfig['license_key'])) {
         $payload['license_key'] = $licenseConfig['license_key'];
      }

      $domain = $this->getServerDomain();
      if ($domain !== '') {
         $payload['domain'] = $domain;
      }

      $clientInfo = [
         'plugin_version' => PluginNextoolConfig::getPluginVersion(),
         'glpi_version'   => defined('GLPI_VERSION') ? GLPI_VERSION : null,
         'php_version'    => PHP_VERSION,
         'origin'         => 'module_download',
      ];

      $globalConfig = PluginNextoolConfig::getConfig();
      if (!empty($globalConfig['client_identifier'])) {
         $clientInfo['environment_id'] = $globalConfig['client_identifier'];
      }

      $payload['client_info'] = $clientInfo;

      return $payload;
   }


   /**
    * F3 -- solicita um código de vínculo de conta ao ContainerAPI (assinado HMAC do ambiente).
    * O código é exibido/abre o portal; sua posse prova controle do ambiente (anti-spoofing).
    *
    * @return array{link_code:string,expires_in:int,portal_link_url:string}
    */
   public function requestLinkCode(): array {
      if (!$this->supportsSignedRequests()) {
         throw new RuntimeException(__('Ambiente ainda não provisionado. Sincronize a licença antes de vincular a conta.', 'nextool'));
      }
      $body = '{}';
      $response = $this->performRequest($this->baseUrl . '/api/account/link-code', [
         'method' => 'POST',
         'body' => $body,
         'headers' => array_merge(
            ['Content-Type: application/json'],
            self::buildHmacHeadersV2($this->clientIdentifier, '/api/account/link-code', $body, $this->clientSecret)
         ),
         'timeout' => 30,
      ]);
      return $this->decodeJsonResponse($response, __('Falha ao gerar o código de vínculo.', 'nextool'));
   }

   /**
    * F3 -- consulta o estado do vínculo de conta do ambiente (para a UI).
    *
    * @return array{linked:bool,verified:bool,portal_email:?string,linked_at:?string}
    */
   public function getLinkStatus(): array {
      if (!$this->supportsSignedRequests()) {
         return ['linked' => false, 'verified' => false, 'portal_email' => null, 'linked_at' => null];
      }
      $body = '{}';
      $response = $this->performRequest($this->baseUrl . '/api/account/link-status', [
         'method' => 'POST',
         'body' => $body,
         'headers' => array_merge(
            ['Content-Type: application/json'],
            self::buildHmacHeadersV2($this->clientIdentifier, '/api/account/link-status', $body, $this->clientSecret)
         ),
         'timeout' => 20,
      ]);
      return $this->decodeJsonResponse($response, __('Falha ao consultar o vínculo de conta.', 'nextool'));
   }

   /**
    * F3 -- desfaz o vínculo de conta do ambiente.
    */
   public function unlinkAccount(): array {
      if (!$this->supportsSignedRequests()) {
         throw new RuntimeException(__('Ambiente não provisionado.', 'nextool'));
      }
      $body = '{}';
      $response = $this->performRequest($this->baseUrl . '/api/account/unlink', [
         'method' => 'POST',
         'body' => $body,
         'headers' => array_merge(
            ['Content-Type: application/json'],
            self::buildHmacHeadersV2($this->clientIdentifier, '/api/account/unlink', $body, $this->clientSecret)
         ),
         'timeout' => 20,
      ]);
      return $this->decodeJsonResponse($response, __('Falha ao desvincular a conta.', 'nextool'));
   }

   /**
    * MCP Connect -- pede à plataforma a conexão do assistente de IA de UM usuário do GLPI. O servidor grava o
    * pedido (uso único, validade curta) e devolve o link do portal em que a pessoa confirma com a conta dela.
    * Plano: /data/relatorios/mcp-conexao-pelo-glpi-2026-11-18/levantamento.md
    *
    * @param array<string, mixed> $payload link_id, glpi_user{id,login,name}, glpi_url, glpi_version, locale
    * @return array{success:bool,url:string,expires_in:int}
    */
   public function requestMcpLink(array $payload): array {
      return $this->postSignedJson('/api/mcp/link-request', $payload, __('Falha ao pedir a conexão do assistente de IA.', 'nextool'), 30);
   }

   /**
    * MCP Connect -- avisa a plataforma de que o vínculo de um usuário acabou (desconectou ou foi revogado),
    * para o portal marcar a conexão. Melhor esforço: quem chama não depende da resposta.
    *
    * @param array<string, mixed> $payload link_hash (sha256 do identificador do vínculo), reason
    * @return array{success:bool}
    */
   public function notifyMcpUnlink(array $payload): array {
      return $this->postSignedJson('/api/mcp/unlink', $payload, __('Falha ao avisar o fim da conexão do assistente de IA.', 'nextool'), 15);
   }

   /**
    * MCP Connect -- o caminho inverso do aviso acima: pergunta à plataforma quais vínculos a pessoa excluiu no
    * portal, para o módulo revogá-los do lado do GLPI (2026-11-19). Só os excluídos no portal voltam.
    *
    * @param array<string, mixed> $payload link_hashes (lista de sha256 dos identificadores, até 500)
    * @return array{success:bool,revoked:list<string>}
    */
   public function mcpLinkStatus(array $payload): array {
      return $this->postSignedJson('/api/mcp/link-status', $payload, __('Falha ao consultar as conexões do assistente de IA.', 'nextool'), 20);
   }

   /** POST assinado (HMAC v2 do ambiente) com corpo JSON, para os endpoints de serviço da plataforma. */
   private function postSignedJson(string $path, array $payload, string $errorPrefix, int $timeout): array {
      if (!$this->supportsSignedRequests()) {
         throw new RuntimeException(__('Ambiente ainda não provisionado. Sincronize a licença antes de usar este recurso.', 'nextool'));
      }
      $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
      $response = $this->performRequest($this->baseUrl . $path, [
         'method' => 'POST',
         'body' => $body,
         'headers' => array_merge(
            ['Content-Type: application/json'],
            self::buildHmacHeadersV2($this->clientIdentifier, $path, $body, $this->clientSecret)
         ),
         'timeout' => $timeout,
      ]);
      return $this->decodeJsonResponse($response, $errorPrefix);
   }

   /**
    * Abre um atendimento de suporte no portal, em nome da conta vinculada ao ambiente (2026-10-09).
    * O servidor decide o nível de SLA pelas licenças reais, grava na fila que o portal importa e devolve o link
    * (`/painel/solicitacoes/plugin/<uuid>`), que leva à solicitação já criada.
    * Desenho: /data/relatorios/suporte-no-plugin-2026-10-09/desenho.md
    *
    * @param array<string, mixed> $payload subject, description, type, item, item_name, opened_by, locale, report
    * @return array{success:bool,request_id:string,url:string,tier:string,type:string,prazo_resposta_em:?string}
    */
   public function openSupportRequest(array $payload): array {
      if (!$this->supportsSignedRequests()) {
         throw new RuntimeException(__('Ambiente ainda não provisionado. Sincronize a licença antes de abrir o suporte.', 'nextool'));
      }
      $body = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
      $response = $this->performRequest($this->baseUrl . '/api/support/request', [
         'method' => 'POST',
         'body' => $body,
         'headers' => array_merge(
            ['Content-Type: application/json'],
            self::buildHmacHeadersV2($this->clientIdentifier, '/api/support/request', $body, $this->clientSecret)
         ),
         'timeout' => 40,
      ]);
      return $this->decodeJsonResponse($response, __('Falha ao abrir o atendimento.', 'nextool'));
   }

   /**
    * Imagem do anúncio antes do download de módulo gratuito (nextool-dev#283), por sha256. O servidor só entrega a de
    * anúncio vigente para este ambiente; quem chama confere o sha256 dos bytes antes de gravar.
    *
    * @return array{mime:string, data:string} bytes crus em `data`
    */
   public function downloadAdImage(string $sha256): array {
      if (!$this->supportsSignedRequests()) {
         throw new RuntimeException(__('Ambiente não provisionado.', 'nextool'));
      }
      $body = (string) json_encode(['sha256' => $sha256]);
      $response = $this->performRequest($this->baseUrl . '/api/distribution/download-ad-image', [
         'method' => 'POST',
         'body' => $body,
         'headers' => array_merge(
            ['Content-Type: application/json'],
            self::buildHmacHeadersV2($this->clientIdentifier, '/api/distribution/download-ad-image', $body, $this->clientSecret)
         ),
         'timeout' => 20,
      ]);
      $data = $this->decodeJsonResponse($response, 'download-ad-image:');
      $bytes = base64_decode((string) ($data['data'] ?? ''), true);
      if ($bytes === false || $bytes === '') {
         throw new RuntimeException('download-ad-image: resposta sem imagem');
      }
      return ['mime' => (string) ($data['mime'] ?? ''), 'data' => $bytes];
   }

   private function decodeJsonResponse(array $response, string $errorPrefix): array {
      $data = json_decode($response['body'], true);
      $this->registerCommOutcome($response, is_array($data) ? $data : null);
      if (!is_array($data)) {
         throw new RuntimeException($errorPrefix . ' ' . __('Resposta inválida do ContainerAPI.', 'nextool'));
      }
      if ($response['http_code'] >= 300) {
         $message = $data['message'] ?? $data['error'] ?? __('Erro desconhecido', 'nextool');
         // Exception dedicada (#241): preserva o `code` estruturado do servidor para o
         // chamador decidir por código (ex.: auto-cura em environment_not_provisioned).
         throw new PluginNextoolDistributionException(
            $errorPrefix . ' ' . $message,
            isset($data['code']) ? (string) $data['code'] : '',
            (int) $response['http_code']
         );
      }
      return $data;
   }

   /**
    * Alimenta o backoff/estado de comunicação (#243/#244) a partir de qualquer
    * resposta assinada deste cliente (link-code, link-status, unlink, manifesto).
    * Estas chamadas são user-triggered e por isso NÃO são suprimidas aqui -- quem
    * suprime o polling automático é o ajax/account_action.php.
    */
   private function registerCommOutcome(array $response, ?array $data): void {
      require_once NEXTOOL_PHP_DIR . '/inc/commbackoff.class.php';
      $httpCode = isset($response['http_code']) ? (int) $response['http_code'] : null;
      if ($httpCode === null || $httpCode >= 500 || $data === null) {
         PluginNextoolCommBackoff::registerNetworkFailure($httpCode);
      } elseif (PluginNextoolCommBackoff::isAuthFailure($httpCode, $data)) {
         PluginNextoolCommBackoff::registerAuthFailure(
            $httpCode,
            isset($data['code']) ? (string) $data['code'] : null
         );
      } else {
         PluginNextoolCommBackoff::registerSuccess($httpCode);
      }
   }


   /**
    * Obtém o domínio do servidor para envio ao ContainerAPI (identificação do ambiente).
    * Best effort: em proxies/load balancers, HTTP_HOST ou SERVER_NAME podem ser
    * configurados ou manipulados; em setups críticos, considerar variável de ambiente.
    *
    * @return string
    */
   private function getServerDomain(): string {
      if (!empty($_SERVER['HTTP_HOST'])) {
         return (string) $_SERVER['HTTP_HOST'];
      }

      if (!empty($_SERVER['SERVER_NAME'])) {
         return (string) $_SERVER['SERVER_NAME'];
      }

      return '';
   }


   private function ensureWritableDirectory(string $dir): void {
      if (!is_dir($dir)) {
         if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf(
               __('Não foi possível criar o diretório %s. Ajuste permissões/ownership.', 'nextool'),
               $dir
            ));
         }
      }

      if (!is_writable($dir)) {
         if (!@chmod($dir, 0775)) {
            $parent = dirname($dir);
            $hint = $parent !== $dir && $parent !== '.'
               ? sprintf(__(' Ajuste o proprietário em toda a árvore, ex.: chown -R %s %s', 'nextool'), 'www-data:www-data', $parent)
               : sprintf(__(' Ajuste o proprietário/permissões (ex.: chown %s).', 'nextool'), 'www-data:www-data');
            throw new RuntimeException(sprintf(
               __('O diretório %s não é gravável pelo GLPI (pode ter sido criado por outro usuário, ex.: root).', 'nextool') . $hint,
               $dir
            ));
         }
      }
   }

   private function deleteDir(string $dir): void {
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      PluginNextoolFileHelper::deleteDirectory($dir, true);
   }

   private function recursiveCopy(string $source, string $dest): void {
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      PluginNextoolFileHelper::recursiveCopy($source, $dest);
   }

   /**
    * Depois de gravar os arquivos do módulo: OPcache só do diretório dele (nunca o reset global, que
    * derrubava o bytecode do GLPI inteiro a cada download, nextool-dev#311) e o cache de traduções.
    * A política mora em `PluginNextoolFileHelper`.
    */
   private function invalidateModuleCaches(string $destination): void {
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      PluginNextoolFileHelper::invalidateDirectoryOpcache($destination);
      PluginNextoolFileHelper::clearTranslationsCache('distribution');
   }

   /**
    * Obtém o segredo HMAC de um ambiente via bootstrap na ContainerAPI.
    *
    * O fallback local (tabela admin `glpi_plugin_nextool_containerapi_env_secrets`)
    * foi removido: era um atalho de co-locação que só existia no GLPI co-residente
    * com a ContainerAPI; o plugin cliente nunca tem essa tabela admin (regra de
    * ouro: nextool não acessa o banco admin direto). O segredo resiliente vive no
    * context `plugin:nextool_provisioning`.
    *
    * @param string $baseUrl URL base do ContainerAPI
    * @param string $clientIdentifier Identificador do ambiente
    * @param bool|null &$reused Mantido por compatibilidade (sempre false)
    * @return array{secret: ?string, reused: bool, error: ?string, http_code: int, message: ?string, retry_after: ?int}
    */
   public static function obtainOrReuseClientSecret(string $baseUrl, string $clientIdentifier, ?bool &$reused = null): array {
      $reused = false;
      $bootstrapResult = self::bootstrapClientSecret($baseUrl, $clientIdentifier);

      if ($bootstrapResult['secret'] !== null) {
         return [
            'secret'      => $bootstrapResult['secret'],
            'reused'      => false,
            'error'       => null,
            'http_code'   => $bootstrapResult['http_code'],
            'message'     => null,
            'retry_after' => null,
            'environment_id' => $bootstrapResult['environment_id'],
            'reenrolled'  => $bootstrapResult['reenrolled'],
         ];
      }

      // Bootstrap falhou -- sem fallback local (a tabela admin não existe no cliente).
      return [
         'secret'      => null,
         'reused'      => false,
         'error'       => $bootstrapResult['error'],
         'http_code'   => $bootstrapResult['http_code'],
         'message'     => $bootstrapResult['message'],
         'retry_after' => $bootstrapResult['retry_after'],
         'environment_id' => null,
         'reenrolled'  => false,
      ];
   }

   /**
    * F1a -- enroll server-issued: pede ao ContainerAPI que CUNHE um environment_id opaco e único
    * (em vez de derivar localmente). Retorna {environment_id, client_secret} juntos. Usado em
    * install NOVO (sem identidade) -- mata a colisão localhost e garante unicidade por GLPI mesmo
    * na mesma máquina/IP. Envia a capability 'enroll-v2' (D1) + telemetria (domain/glpi_version)
    * para o registro inicial do ambiente no servidor.
    *
    * @return array{environment_id: ?string, client_secret: ?string, error: ?string, http_code: int, message: ?string, retry_after: ?int}
    */
   public static function enrollEnvironment(string $baseUrl): array {
      $baseUrl = rtrim($baseUrl, '/');
      if ($baseUrl === '') {
         return [
            'environment_id' => null, 'client_secret' => null,
            'error' => 'invalid_config', 'http_code' => 0,
            'message' => __('URL do ContainerAPI não configurada.', 'nextool'),
            'retry_after' => null,
         ];
      }

      require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';

      $domain = '';
      if (!empty($GLOBALS['CFG_GLPI']['url_base'])) {
         $domain = (string) (parse_url((string) $GLOBALS['CFG_GLPI']['url_base'], PHP_URL_HOST) ?: '');
      }
      $glpiVersion = defined('GLPI_VERSION') ? GLPI_VERSION : null;
      $payload = json_encode(array_filter([
         'domain'       => $domain !== '' ? $domain : null,
         'glpi_version' => $glpiVersion,
         'client_info'  => array_filter([
            'plugin_version' => PluginNextoolConfig::getPluginVersion(),
            'glpi_version'   => $glpiVersion,
         ]),
      ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

      if (!isset($GLOBALS['nextool_request_group_id'])) {
         $GLOBALS['nextool_request_group_id'] = PluginNextoolConfig::generateRequestGroupId();
      }
      $enrollHeaders = [
         'Content-Type: application/json',
         'X-Nextool-Caps: enroll-v2',
         'X-Request-Group-Id: ' . $GLOBALS['nextool_request_group_id'],
      ];

      // Transporte único (PluginNextoolFileHelper::httpSend): cliente do core, com o proxy do GLPI.
      // $curlErrno segue sendo o errno do cURL quando a falha é de rede (0 se desconhecido).
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      $response = false;
      $httpCode = 0;
      $curlError = '';
      $curlErrno = 0;
      try {
         $http = PluginNextoolFileHelper::httpSend($baseUrl . '/api/distribution/enroll', [
            'method'  => 'POST',
            'body'    => $payload ?: '{}',
            'headers' => $enrollHeaders,
            'timeout' => 30,
         ]);
         $response = (string) $http['body'];
         $httpCode = (int) $http['http_code'];
      } catch (Throwable $transportError) {
         $curlError = $transportError->getMessage();
         $curlErrno = (int) $transportError->getCode();
      }

      if ($response === false) {
         Toolbox::logInFile('plugin_nextool', sprintf('Enroll falhou - erro de rede (curl errno %d): %s', $curlErrno, $curlError) . "\n");
         return [
            'environment_id' => null, 'client_secret' => null,
            'error' => 'network_error', 'http_code' => 0,
            'message' => __('Erro de rede ao conectar com o servidor de licenciamento. Tente novamente em instantes.', 'nextool'),
            'retry_after' => null,
         ];
      }

      $data = json_decode($response, true);

      if ($httpCode >= 300) {
         $retryAfter = is_array($data) && isset($data['retry_after']) ? (int) $data['retry_after'] : null;
         Toolbox::logInFile('plugin_nextool', sprintf('Enroll falhou - HTTP %d: %s', $httpCode, substr((string) $response, 0, 300)) . "\n");
         $userMessage = $httpCode === 429
            ? sprintf(__('O servidor de licenciamento está limitando requisições. Tente novamente em %d segundos.', 'nextool'), $retryAfter ?? 60)
            : __('Não foi possível registrar o ambiente no servidor de licenciamento. Tente novamente em instantes.', 'nextool');
         return [
            'environment_id' => null, 'client_secret' => null,
            'error' => is_array($data) ? ($data['error'] ?? 'http_error') : 'http_error',
            'http_code' => $httpCode, 'message' => $userMessage, 'retry_after' => $retryAfter,
         ];
      }

      $environmentId = is_array($data) ? ($data['environment_id'] ?? null) : null;
      $secret        = is_array($data) ? ($data['client_secret'] ?? null) : null;
      if (!is_string($environmentId) || $environmentId === '' || !is_string($secret) || $secret === '') {
         Toolbox::logInFile('plugin_nextool', sprintf('Enroll falhou - resposta sem environment_id/client_secret (HTTP %d)', $httpCode) . "\n");
         return [
            'environment_id' => null, 'client_secret' => null,
            'error' => 'invalid_response', 'http_code' => $httpCode,
            'message' => __('O servidor de licenciamento não retornou a identidade esperada. Tente novamente em instantes.', 'nextool'),
            'retry_after' => null,
         ];
      }

      return [
         'environment_id' => $environmentId, 'client_secret' => $secret,
         'error' => null, 'http_code' => $httpCode, 'message' => null, 'retry_after' => null,
      ];
   }

   /**
    * Fluxo vinculo-first: identifica o ambiente SOB DEMANDA. Enrola no ContainerAPI (cunha NX2- +
    * segredo HMAC) e PERSISTE a identidade nos 3 lugares (main_configs, context distribution,
    * provisioning resiliente que sobrevive ao uninstall). Usado quando o usuario clica "Vincular
    * conta" num ambiente ainda nao identificado -- o aceite formal dos termos acontece no portal,
    * no momento do vinculo. So a base_url e pre-requisito.
    *
    * @return array{success: bool, client_identifier: string, message: ?string, http_code: int, retry_after: ?int}
    */
   public static function enrollAndPersist(string $baseUrl): array {
      $enroll = self::enrollEnvironment($baseUrl);
      if ($enroll['environment_id'] === null || $enroll['client_secret'] === null) {
         return [
            'success' => false, 'client_identifier' => '',
            'message' => $enroll['message'], 'http_code' => $enroll['http_code'],
            'retry_after' => $enroll['retry_after'] ?? null,
         ];
      }
      $clientIdentifier = (string) $enroll['environment_id'];
      PluginNextoolConfig::setClientIdentifier($clientIdentifier);
      $dist = PluginNextoolConfig::getDistributionSettings();
      // O segredo mora só no provisionamento, cifrado (#305).
      PluginNextoolConfig::saveDistributionValues(array_merge($dist, ['client_identifier' => $clientIdentifier]));
      PluginNextoolConfig::setProvisioning($clientIdentifier, (string) $enroll['client_secret']);
      if (class_exists('PluginNextoolConfigAudit')) {
         PluginNextoolConfigAudit::log([
            'section' => 'distribution',
            'action'  => 'enroll',
            'result'  => 1,
            'message' => __('Ambiente identificado no servidor de licenciamento (vínculo de conta).', 'nextool'),
            'details' => ['base_url' => $baseUrl],
         ]);
      }
      return [
         'success' => true, 'client_identifier' => $clientIdentifier,
         'message' => null, 'http_code' => $enroll['http_code'], 'retry_after' => null,
      ];
   }

   /**
    * F5 -- migração de identidade legada (RITECH-) -> server-issued (NX2-). Assina com o segredo
    * ATUAL (prova de posse) e deixa o SERVIDOR decidir o modo: rename in-place (único, preserva
    * histórico/licença), fresh (clone FREE), defer (PAID ambíguo -> fork manual), noop/not_eligible.
    * Retorna {environment_id, client_secret, mode}: se client_secret vier null, o chamador MANTÉM a
    * identidade atual (defer/noop/not_eligible) ou retenta (erro). NUNCA cunha id local.
    *
    * @return array{environment_id: ?string, client_secret: ?string, mode: ?string, error: ?string, http_code: int}
    */
   public static function migrateEnvironment(string $baseUrl, string $currentIdentifier, string $currentSecret): array {
      $baseUrl = rtrim(trim($baseUrl), '/');
      $currentIdentifier = trim($currentIdentifier);
      $currentSecret = trim($currentSecret);
      $fail = static function (string $error, int $code = 0): array {
         return ['environment_id' => null, 'client_secret' => null, 'mode' => null, 'error' => $error, 'http_code' => $code];
      };
      if ($baseUrl === '' || $currentIdentifier === '' || $currentSecret === '') {
         return $fail('invalid_config');
      }

      require_once NEXTOOL_PHP_DIR . '/inc/config.class.php';

      $domain = '';
      if (!empty($GLOBALS['CFG_GLPI']['url_base'])) {
         $domain = (string) (parse_url((string) $GLOBALS['CFG_GLPI']['url_base'], PHP_URL_HOST) ?: '');
      }
      $glpiVersion = defined('GLPI_VERSION') ? GLPI_VERSION : null;
      $payload = json_encode(array_filter([
         'domain'       => $domain !== '' ? $domain : null,
         'glpi_version' => $glpiVersion,
         'client_info'  => array_filter([
            'plugin_version' => PluginNextoolConfig::getPluginVersion(),
            'glpi_version'   => $glpiVersion,
         ]),
      ]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

      $headers = array_merge(
         ['Content-Type: application/json'],
         self::buildHmacHeadersV2($currentIdentifier, '/api/distribution/migrate', $payload, $currentSecret)
      );
      if (!isset($GLOBALS['nextool_request_group_id'])) {
         $GLOBALS['nextool_request_group_id'] = PluginNextoolConfig::generateRequestGroupId();
      }
      $headers[] = 'X-Request-Group-Id: ' . $GLOBALS['nextool_request_group_id'];

      // Transporte único (PluginNextoolFileHelper::httpSend): cliente do core, com o proxy do GLPI.
      // $curlErrno segue sendo o errno do cURL quando a falha é de rede (0 se desconhecido).
      require_once NEXTOOL_PHP_DIR . '/inc/filehelper.class.php';
      $response = false;
      $httpCode = 0;
      $curlError = '';
      $curlErrno = 0;
      try {
         $http = PluginNextoolFileHelper::httpSend($baseUrl . '/api/distribution/migrate', [
            'method'  => 'POST',
            'body'    => $payload,
            'headers' => $headers,
            'timeout' => 30,
         ]);
         $response = (string) $http['body'];
         $httpCode = (int) $http['http_code'];
      } catch (Throwable $transportError) {
         $curlError = $transportError->getMessage();
         $curlErrno = (int) $transportError->getCode();
      }

      if ($response === false) {
         Toolbox::logInFile('plugin_nextool', sprintf('Migrate falhou - erro de rede: %s', $curlError) . "\n");
         return $fail('network_error');
      }
      $data = json_decode($response, true);
      if ($httpCode >= 300 || !is_array($data)) {
         Toolbox::logInFile('plugin_nextool', sprintf('Migrate falhou - HTTP %d: %s', $httpCode, substr((string) $response, 0, 300)) . "\n");
         return $fail(is_array($data) ? (string) ($data['error'] ?? 'http_error') : 'http_error', $httpCode);
      }

      return [
         'environment_id' => isset($data['environment_id']) && is_string($data['environment_id']) ? $data['environment_id'] : null,
         'client_secret'  => isset($data['client_secret']) && is_string($data['client_secret']) ? $data['client_secret'] : null,
         'mode'           => isset($data['mode']) ? (string) $data['mode'] : null,
         'error'          => null,
         'http_code'      => $httpCode,
      ];
   }

}

