<?php
/**
 * Guarda de rede para URL de provedor de IA configurável (provedor "compatível com OpenAI" e Azure OpenAI).
 *
 * Na base desde o cliente de provedor único (PluginNextoolLlmConnector, nextool-mod-aiassist#73); antes era
 * PluginNextoolAiassistUrlGuard, no módulo aiassist. Desde o ME-34 (nextool-dev#303) a regra mora em
 * PluginNextoolUrlGuard, a guarda comum dos módulos; esta classe é a fachada com a política de IA e mantém a
 * API que o aiassist e o LlmConnector já usam.
 *
 * Política de IA (decidida no plano de 09/11/2026):
 * - PERMITE rede privada e loopback (Ollama/vLLM/LiteLLM na rede do cliente ou no mesmo servidor é o caso de
 *   uso principal);
 * - endereço público exige https;
 * - o resto (link-local, metadados de nuvem, DNS fixado, sem redirecionamento) vem da guarda comum.
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

require_once __DIR__ . '/urlguard.class.php';

class PluginNextoolLlmUrlGuard {

   public const POLICY = [
      'allow_loopback' => true,
      'allow_private'  => true,
      'public_http'    => false,
   ];

   /**
    * @return array{ok:bool, code:string, scheme?:string, host?:string, port?:int, ip?:string, private?:bool}
    *   code: ok | invalid_url | scheme | userinfo | blocked_host | dns | blocked_ip | https_required
    */
   public static function check(string $url): array {
      return PluginNextoolUrlGuard::check($url, self::POLICY);
   }

   /** Mensagem para a tela (nunca o corpo do servidor remoto). */
   public static function message(string $code): string {
      switch ($code) {
         case 'invalid_url':
            return __('Endereço inválido. Informe a URL completa, por exemplo https://servidor:porta/v1.', 'nextool');
         case 'userinfo':
            return __('Não coloque usuário ou senha na URL: use o campo da chave.', 'nextool');
         default:
            return PluginNextoolUrlGuard::message($code);
      }
   }

   /** Opções do Guzzle para chamar a URL já checada: IP fixo (CURLOPT_RESOLVE) e sem redirecionamento. */
   public static function guzzleOptions(array $chk): array {
      return PluginNextoolUrlGuard::guzzleOptions($chk);
   }

   public static function isForbidden(string $ip): bool {
      return PluginNextoolUrlGuard::isForbidden($ip);
   }

   /** Rede interna para a IA: privada OU loopback (contrato anterior ao ME-34). */
   public static function isPrivate(string $ip): bool {
      return PluginNextoolUrlGuard::isPrivate($ip) || PluginNextoolUrlGuard::isLoopback($ip);
   }
}
