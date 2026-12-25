<?php
/**
 * Verificação da assinatura Ed25519 do pacote de módulo (nextool-dev#306, auditoria ME-23).
 *
 * Até aqui o pacote do módulo era aceito só pelo `hash_sha256` do manifesto de `install-request`, a mesma
 * resposta (sem assinatura) que traz a `download_url`: quem controlasse essa resposta ou o host de download
 * entregava código arbitrário com o hash correspondente, extraído em `files/_plugins/nextool/modules` e
 * carregado por `require`.
 *
 * Agora o pacote só é extraído com assinatura válida de `{module_key, version, hash_sha256}`:
 * - a assinatura é feita OFFLINE, no `/release` do módulo (`module-sign.sh`), com uma chave que não fica no
 *   ContainerAPI; o servidor só repassa o sidecar `<pacote>.sig` no manifesto (`signature`,
 *   `signature_key_id`). Quem invade o ContainerAPI ou o storage não consegue forjar pacote;
 * - o hash assinado é o do arquivo baixado (conferido antes com o do manifesto);
 * - `module_key` e `version` entram no payload: um pacote assinado de um módulo não passa por outro, nem
 *   uma versão por outra.
 *
 * Fail-closed: sem assinatura, com kid desconhecido, com assinatura que não confere ou sem verificador, o
 * pacote é recusado. Não há fase tolerante: o servidor passou a mandar a assinatura antes desta versão da
 * base (decisão do owner, 05/12/2026), e uma fase que aceitasse manifesto sem assinatura não protegeria
 * nada (quem intercepta a resposta tira o campo).
 *
 * Verificador: `sodium_crypto_sign_verify_detached`, da extensão ou do `paragonie/sodium_compat` que o GLPI
 * 10, 11 e 12 embarcam no `vendor/` (conferido nos três em 05/12/2026).
 *
 * Chaves: as públicas embutidas abaixo são a âncora e não se substituem. Kid novo (teste, rotação) só pode
 * ser ACRESCENTADO por variável de ambiente do servidor web (`NEXTOOL_MODULE_SIGNING_PUBLIC_KEYS`, objeto
 * JSON `{"<kid>":"<chave base64>"}`), a mesma regra do self-update da base: o banco não é fonte de chave.
 * O kid `-2` é a reserva: a parte privada fica fora do servidor, com o owner.
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolModuleSignature {

   public const PURPOSE = 'nextool-module-package';

   /** kid => chave pública Ed25519 (32 bytes) em base64. Embutidas: não se sobrescrevem. */
   private const BUNDLED_KEYS = [
      'nextool-module-ed25519-1' => '9R4wt4WGnGa4vvmTfHn2v/h6kTlQd8Lspr3UoK9Qp4k=',
      'nextool-module-ed25519-2' => 'lrcM22Jde4MWie7F6CYrKrNwN4LDgWAPWnU3H0vRw+w=',
   ];

   private const SAFE_TOKEN = '/^[A-Za-z0-9._-]+$/';
   private const SIGNATURE_BYTES = 64;
   private const PUBLICKEY_BYTES = 32;

   /**
    * Bytes exatos assinados. Tem de bater com o `printf` do `module-sign.sh` (mesma ordem de chaves; os
    * valores só têm [A-Za-z0-9._-] e hex, então o json_encode não escapa nada).
    */
   public static function payload(string $moduleKey, string $version, string $sha256): string {
      $encoded = json_encode([
         'purpose'     => self::PURPOSE,
         'module_key'  => $moduleKey,
         'version'     => $version,
         'hash_sha256' => strtolower($sha256),
      ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

      if (!is_string($encoded) || $encoded === '') {
         throw new RuntimeException(__('Falha ao montar os dados da assinatura do módulo.', 'nextool'));
      }
      return $encoded;
   }

   /**
    * @return array<string,string> kid => chave pública binária (32 bytes)
    */
   public static function trustedKeys(): array {
      $keys = [];
      foreach (self::BUNDLED_KEYS as $kid => $b64) {
         $raw = self::decodeKey((string) $b64);
         if ($raw !== null) {
            $keys[$kid] = $raw;
         }
      }

      $env = getenv('NEXTOOL_MODULE_SIGNING_PUBLIC_KEYS');
      if (is_string($env) && trim($env) !== '') {
         $decoded = json_decode($env, true);
         if (is_array($decoded)) {
            foreach ($decoded as $kid => $b64) {
               $kid = trim((string) $kid);
               if ($kid === '' || isset($keys[$kid]) || isset(self::BUNDLED_KEYS[$kid])) {
                  continue; // kid embutido nunca é trocado
               }
               $raw = self::decodeKey((string) $b64);
               if ($raw !== null) {
                  $keys[$kid] = $raw;
               }
            }
         }
      }

      return $keys;
   }

   /**
    * Recusa o pacote (RuntimeException) se a assinatura do manifesto não cobrir exatamente este módulo,
    * esta versão e este arquivo.
    *
    * @param array  $manifest      resposta do install-request
    * @param string $moduleKey     módulo pedido
    * @param string $packageSha256 sha256 do arquivo baixado (já conferido com o do manifesto)
    */
   public static function assertValid(array $manifest, string $moduleKey, string $packageSha256): void {
      $version = trim((string) ($manifest['version'] ?? ''));
      $servedKey = trim((string) ($manifest['module_key'] ?? $moduleKey));
      $sha = strtolower(trim($packageSha256));

      if ($servedKey !== $moduleKey
          || preg_match(self::SAFE_TOKEN, $moduleKey) !== 1
          || preg_match(self::SAFE_TOKEN, $version) !== 1
          || preg_match('/^[a-f0-9]{64}$/', $sha) !== 1) {
         throw new RuntimeException(__('Manifesto do módulo inconsistente: pacote recusado.', 'nextool'));
      }

      $kid = trim((string) ($manifest['signature_key_id'] ?? ''));
      $signature = base64_decode((string) ($manifest['signature'] ?? ''), true);
      if ($kid === '' || $signature === false || strlen($signature) !== self::SIGNATURE_BYTES) {
         throw new RuntimeException(__('O pacote do módulo veio sem assinatura válida e foi recusado. Atualize o NexTool ou tente novamente mais tarde.', 'nextool'));
      }

      $keys = self::trustedKeys();
      if (!isset($keys[$kid])) {
         throw new RuntimeException(sprintf(
            __('Pacote do módulo assinado com chave não reconhecida (%s): recusado.', 'nextool'),
            // texto do servidor antes de a assinatura valer: só caracteres seguros vão para a tela
            substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $kid), 0, 64)
         ));
      }

      if (!function_exists('sodium_crypto_sign_verify_detached')) {
         throw new RuntimeException(__('Este servidor não consegue conferir a assinatura do pacote (sodium indisponível): instalação recusada.', 'nextool'));
      }

      $ok = false;
      try {
         $ok = sodium_crypto_sign_verify_detached($signature, self::payload($moduleKey, $version, $sha), $keys[$kid]);
      } catch (Throwable $e) {
         $ok = false;
      }
      if (!$ok) {
         throw new RuntimeException(__('A assinatura do pacote do módulo não confere: pacote recusado.', 'nextool'));
      }
   }

   private static function decodeKey(string $b64): ?string {
      $raw = base64_decode(trim($b64), true);
      return ($raw !== false && strlen($raw) === self::PUBLICKEY_BYTES) ? $raw : null;
   }
}
