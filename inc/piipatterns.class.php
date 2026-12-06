<?php
/**
 * Padrões estruturados de dado pessoal, em fonte única (nextool-dev#303, ME-22).
 *
 * Antes cada módulo tinha a sua cópia: o PiiScrubber do aiassist (o mais completo) e o PiiMasker do translate,
 * que não cobria segredo em URL, IP público, cartão nem telefone internacional. Aqui fica a lista e a ordem;
 * quem chama decide o que pôr no lugar (rótulo `[CPF]`, marcador reversível `<t1/>`, marcador com forma de
 * e-mail para tradutor).
 *
 * A ordem importa: o mais específico sai antes (cartão antes do CPF, IP antes do telefone, CNPJ antes do CPF).
 * IP de rede interna fica de fora (é do servidor e ajuda o diagnóstico; decisão do owner, 09/11/2026).
 *
 * Não é o mascaramento dos LOGS: `PluginNextoolBaseObservability::maskPersonalData()` troca todo IP e só
 * documento com pontuação, porque número solto de 11 dígitos em log costuma ser id ou timestamp.
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

final class PluginNextoolPiiPatterns {

   /** Parâmetros de query que carregam segredo (o nome fica, o valor sai). */
   public const URL_SECRET_PARAMS = 'access_token|refresh_token|id_token|token|api_key|apikey|key|secret|client_secret|password|passwd|pwd|senha|sig|signature|auth|code|session|sessionid|sid';

   /** Tipos, na ordem em que são aplicados. */
   public const KINDS = ['email', 'url_secret', 'ipv4', 'ipv6', 'card', 'cnpj', 'cpf', 'cpf_digits', 'phone_intl', 'phone_br'];

   /**
    * @return array<string, array{0:string, 1:?callable, 2:int}> tipo => [regex, aceita(valor): bool | null, grupo]
    *   grupo > 0: só aquele grupo é dado pessoal; o grupo 1 (prefixo) fica como está.
    */
   public static function rules(): array {
      return [
         'email'      => ['/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', null, 0],
         // ?token=abc&x=1: o nome do parâmetro fica (grupo 1), só o valor sai (grupo 2).
         'url_secret' => ['/([?&](?:' . self::URL_SECRET_PARAMS . ')=)([^&\s#"\'<>]+)/i', null, 2],
         'ipv4'       => ['/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/', [self::class, 'isPublicIp'], 0],
         'ipv6'       => ['/(?<![0-9A-Fa-f:])(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?![0-9A-Fa-f:])/', [self::class, 'isPublicIp'], 0],
         // 13 a 19 dígitos (com espaço ou traço) que passam no Luhn.
         'card'       => ['/(?<!\d)\d(?:[ \-]?\d){12,18}(?!\d)/', static fn (string $m): bool => self::luhn((string) preg_replace('/\D/', '', $m)), 0],
         'cnpj'       => ['/\b\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}\b/', null, 0],
         // Com ou sem pontuação, mas com o traço; ou 11 dígitos contínuos (regra abaixo).
         'cpf'        => ['/\b\d{3}\.?\d{3}\.?\d{3}-\d{2}\b/', null, 0],
         'cpf_digits' => ['/(?<!\d)\d{11}(?!\d)/', null, 0],
         // E.164 escrito com espaço, ponto, traço ou parênteses: +351 912 345 678, +1 (415) 555-2671.
         'phone_intl' => ['/\+\d[\d\s.\-()]{6,22}\d/', static function (string $m): bool {
            $d = strlen((string) preg_replace('/\D/', '', $m));
            return $d >= 8 && $d <= 15;
         }, 0],
         // (11) 91234-5678 / 11 1234-5678 / +55 11 91234-5678
         'phone_br'   => ['/(?:\+?55[\s.\-]?)?\(?\b\d{2}\)?[\s.\-]?9?\d{4}[\s.\-]?\d{4}\b/', null, 0],
      ];
   }

   /**
    * Aplica os padrões em ordem. `$replace(tipo, valor)` devolve o que entra no lugar do valor.
    *
    * @param callable(string, string): string $replace
    * @param string[]|null $kinds só estes tipos (na ordem de KINDS); null = todos
    * @throws \RuntimeException regex com erro (nunca segue com o texto vazio ou sem máscara)
    */
   public static function replace(string $text, callable $replace, ?array $kinds = null): string {
      if ($text === '') {
         return $text;
      }
      foreach (self::rules() as $kind => [$re, $accept, $group]) {
         if ($kinds !== null && !in_array($kind, $kinds, true)) {
            continue;
         }
         $out = preg_replace_callback($re, static function (array $m) use ($kind, $accept, $group, $replace): string {
            if ($group > 0) {
               return $m[1] . $replace($kind, $m[$group]);
            }
            return ($accept === null || $accept($m[0])) ? $replace($kind, $m[0]) : $m[0];
         }, $text);
         if ($out === null) {
            throw new \RuntimeException('PiiPatterns::replace(' . $kind . '): ' . preg_last_error_msg());
         }
         $text = $out;
      }
      return $text;
   }

   /** IP que identifica alguém na internet: válido e fora das faixas privada e reservada. */
   public static function isPublicIp(string $ip): bool {
      if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
         return false;
      }
      return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
   }

   public static function luhn(string $digits): bool {
      $sum = 0;
      $alt = false;
      for ($i = strlen($digits) - 1; $i >= 0; $i--) {
         $d = (int) $digits[$i];
         if ($alt) {
            $d *= 2;
            if ($d > 9) {
               $d -= 9;
            }
         }
         $sum += $d;
         $alt = !$alt;
      }
      return $sum > 0 && $sum % 10 === 0;
   }
}
