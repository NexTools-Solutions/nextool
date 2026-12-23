<?php
/**
 * Guarda de rede (anti-SSRF) para URL configurável que o GLPI chama do lado do servidor: fonte única da base
 * para os módulos (nextool-dev#303, ME-34). Antes cada módulo tinha a sua regra: o aiassist resolvia o DNS e
 * fixava o IP, o zabbix só olhava o texto do host (um NOME que apontasse para 169.254.169.254 passava), o
 * ssologin dependia da allowlist de formato do GLPI e o DocuSeal não tinha guarda.
 *
 * O que vale para TODA política (não é parametrizável):
 * - só http/https, sem usuário/senha na URL;
 * - recusa link-local (169.254.0.0/16, fe80::/10), 0.0.0.0/8, ::, multicast, faixas reservadas (240/4) e os
 *   nomes/IPs de metadados das nuvens, também quando é o DNS que leva até eles (IPv4 mapeado em IPv6 incluso);
 * - o DNS é resolvido UMA vez e o IP é fixado na chamada (`guzzleOptions()` / `curlOptions()`), sem seguir
 *   redirecionamento: o host não troca de IP entre a checagem e a conexão (DNS rebinding).
 *
 * O que cada consumidor escolhe (`$policy`), para manter o que já aceitava:
 * - `allow_loopback` (padrão false): 127.0.0.0/8 e ::1. A IA local (Ollama no mesmo servidor) precisa;
 * - `allow_private` (padrão true): 10/8, 172.16/12, 192.168/16, 100.64/10, fc00::/7. É o caso normal de
 *   serviço on-premises (Zabbix, IdP, DocuSeal, IA na rede do cliente);
 * - `public_http` (padrão false): aceitar `http://` em endereço público. Quem já aceitava (zabbix) mantém.
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolUrlGuard {

   public const DEFAULT_POLICY = [
      'allow_loopback' => false,
      'allow_private'  => true,
      'public_http'    => false,
   ];

   private const BLOCKED_HOSTS = [
      'metadata', 'metadata.google.internal', 'metadata.goog', 'metadata.azure.com',
      'instance-data', 'instance-data.ec2.internal', 'metadata.tencentyun.com',
   ];

   /** IPs de metadados fora das faixas link-local (Alibaba, AWS IPv6). */
   private const BLOCKED_IPS = ['100.100.100.200', 'fd00:ec2::254'];

   /**
    * @param array{allow_loopback?:bool, allow_private?:bool, public_http?:bool} $policy
    * @return array{ok:bool, code:string, scheme?:string, host?:string, port?:int, ip?:?string, private?:?bool}
    *   code: ok | invalid_url | scheme | userinfo | blocked_host | dns | blocked_ip | loopback | private |
    *         https_required
    */
   public static function check(string $url, array $policy = []): array {
      return self::evaluate($url, $policy, true);
   }

   /**
    * A mesma regra SEM consultar o DNS, para validar no CADASTRO (o ataque acontece na chamada, que usa
    * `check()`; DNS no cadastro só recusaria servidor que ainda não resolve dali). Avalia esquema, usuário na
    * URL, nomes de metadados, `localhost`/`*.localhost` (sempre loopback, RFC 6761) e IP literal. Nome comum
    * passa com `ip` nulo: não há o que fixar.
    *
    * @param array{allow_loopback?:bool, allow_private?:bool, public_http?:bool} $policy
    */
   public static function checkWithoutDns(string $url, array $policy = []): array {
      return self::evaluate($url, $policy, false);
   }

   /**
    * Os dois endereços são da mesma ORIGEM (esquema, host e porta)? É a pergunta que decide se um segredo
    * guardado pode ser reaproveitado quando o formulário manda o endereço novo com o campo do segredo em
    * branco ("manter o atual"): fora da origem com que foi salvo, quem configura o módulo sem conhecer o
    * segredo o receberia no servidor dele (nextool-dev#331).
    *
    * Endereço igual ao salvo é sempre a mesma origem, mesmo num formato antigo que hoje não passaria. Fora
    * isso, qualquer dúvida (vazio, sem esquema, usuário na URL, host com caractere estranho) é "não": o
    * analisador do PHP e o cURL podem discordar sobre o host de uma URL malformada.
    */
   public static function sameOrigin(string $a, string $b): bool {
      $a = rtrim(trim($a), '/');
      $b = rtrim(trim($b), '/');
      if ($a === '' || $b === '') {
         return false;
      }
      if ($a === $b) {
         return true;
      }
      $oa = self::origin($a);
      return $oa !== null && $oa === self::origin($b);
   }

   /** `esquema://host:porta` normalizado (minúsculas, porta padrão explícita, sem ponto final), ou null se duvidoso. */
   private static function origin(string $url): ?string {
      $p = parse_url($url);
      if (!is_array($p) || empty($p['host']) || empty($p['scheme']) || isset($p['user']) || isset($p['pass'])) {
         return null;
      }
      $scheme = strtolower((string) $p['scheme']);
      $host = rtrim(strtolower((string) $p['host']), '.');
      if (!in_array($scheme, ['http', 'https'], true)
            || preg_match('/^(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])$/', $host) !== 1) {
         return null;
      }
      return $scheme . '://' . $host . ':' . (int) ($p['port'] ?? ($scheme === 'https' ? 443 : 80));
   }

   private static function evaluate(string $url, array $policy, bool $useDns): array {
      $policy += self::DEFAULT_POLICY;
      $url = trim($url);
      $p = parse_url($url);
      if ($url === '' || !is_array($p) || empty($p['host']) || empty($p['scheme'])) {
         return ['ok' => false, 'code' => 'invalid_url'];
      }
      $scheme = strtolower((string) $p['scheme']);
      if (!in_array($scheme, ['http', 'https'], true)) {
         return ['ok' => false, 'code' => 'scheme'];
      }
      if (isset($p['user']) || isset($p['pass'])) {
         return ['ok' => false, 'code' => 'userinfo'];
      }
      $host = rtrim(strtolower(trim((string) $p['host'], '[]')), '.');
      if (in_array($host, self::BLOCKED_HOSTS, true)) {
         return ['ok' => false, 'code' => 'blocked_host'];
      }
      $port = isset($p['port']) ? (int) $p['port'] : ($scheme === 'https' ? 443 : 80);

      if ($host === 'localhost' || substr($host, -10) === '.localhost') {
         $ips = ['127.0.0.1'];
      } elseif (filter_var($host, FILTER_VALIDATE_IP)) {
         $ips = [$host];
      } elseif (!$useDns) {
         if (preg_match('/^(?=.{1,253}$)[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?(?:\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?)*$/', $host) !== 1) {
            return ['ok' => false, 'code' => 'invalid_url'];
         }
         return ['ok' => true, 'code' => 'ok', 'scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => null, 'private' => null];
      } else {
         $ips = self::resolve($host);
      }
      if (empty($ips)) {
         return ['ok' => false, 'code' => 'dns'];
      }
      $allInternal = true;
      foreach ($ips as $ip) {
         if (self::isForbidden($ip)) {
            return ['ok' => false, 'code' => 'blocked_ip'];
         }
         if (self::isLoopback($ip)) {
            if (empty($policy['allow_loopback'])) {
               return ['ok' => false, 'code' => 'loopback'];
            }
         } elseif (self::isPrivate($ip)) {
            if (empty($policy['allow_private'])) {
               return ['ok' => false, 'code' => 'private'];
            }
         } else {
            $allInternal = false;
         }
      }
      if ($scheme === 'http' && !$allInternal && empty($policy['public_http'])) {
         return ['ok' => false, 'code' => 'https_required'];
      }
      return ['ok' => true, 'code' => 'ok', 'scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0], 'private' => $allInternal];
   }

   /** Mensagem para a tela (nunca o corpo do servidor remoto). */
   public static function message(string $code): string {
      switch ($code) {
         case 'invalid_url':
            return __('Endereço inválido. Informe a URL completa, com http:// ou https://.', 'nextool');
         case 'scheme':
            return __('O endereço precisa começar com http:// ou https://.', 'nextool');
         case 'userinfo':
            return __('Não coloque usuário ou senha na URL.', 'nextool');
         case 'dns':
            return __('O nome do servidor não foi encontrado (DNS). Confira o endereço.', 'nextool');
         case 'https_required':
            return __('Endereço público exige https://. O http:// só é aceito para servidores da rede interna.', 'nextool');
         case 'loopback':
            return __('Endereço do próprio servidor do GLPI (localhost) não é aceito aqui.', 'nextool');
         case 'private':
            return __('Endereço da rede interna não é aceito aqui.', 'nextool');
         case 'blocked_host':
         case 'blocked_ip':
         default:
            return __('Este endereço não é permitido por segurança (metadados da nuvem, link-local ou faixa reservada).', 'nextool');
      }
   }

   /** Opções do Guzzle para chamar a URL já checada: IP fixo (CURLOPT_RESOLVE) e sem redirecionamento. */
   public static function guzzleOptions(array $chk): array {
      $opts = ['allow_redirects' => false];
      $resolve = self::resolveEntry($chk);
      if ($resolve !== null) {
         $opts['curl'] = [CURLOPT_RESOLVE => [$resolve]];
      }
      return $opts;
   }

   /** O mesmo para quem usa `curl_*` direto: IP fixo e sem seguir redirecionamento. */
   public static function curlOptions(array $chk): array {
      $opts = [CURLOPT_FOLLOWLOCATION => false];
      $resolve = self::resolveEntry($chk);
      if ($resolve !== null) {
         $opts[CURLOPT_RESOLVE] = [$resolve];
      }
      return $opts;
   }

   private static function resolveEntry(array $chk): ?string {
      if (empty($chk['ok']) || !defined('CURLOPT_RESOLVE') || empty($chk['host']) || empty($chk['ip'])) {
         return null;
      }
      $ip = (string) $chk['ip'];
      $ipForCurl = strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip;
      return $chk['host'] . ':' . (int) $chk['port'] . ':' . $ipForCurl;
   }

   /** @return string[] */
   private static function resolve(string $host): array {
      if (filter_var($host, FILTER_VALIDATE_IP)) {
         return [$host];
      }
      // Nome com ponto é consultado na forma absoluta (ponto final): sem isso o domínio de busca do resolvedor
      // entra (no Docker, `x.invalid` virava `x.invalid.localhost` -> 127.0.0.1). Nome de uma palavra só
      // (serviço do Docker, `docuseal`) segue pela resolução normal, que olha /etc/hosts e o DNS do Docker.
      $dotted = strpos($host, '.') !== false;
      $query = $dotted ? $host . '.' : $host;
      $ips = [];
      $v4 = @gethostbynamel($query);
      if (is_array($v4)) {
         $ips = array_merge($ips, $v4);
      }
      // IPv6 só para nome com ponto: o dns_get_record não lê o /etc/hosts e, num nome de uma palavra, o DNS do
      // Docker não responde AAAA e o domínio de busca entra (`docuseal` -> `docuseal.localhost` -> ::1), o que
      // fazia o serviço vizinho ser recusado como loopback.
      $aaaa = $dotted ? @dns_get_record($query, DNS_AAAA) : false;
      if (is_array($aaaa)) {
         foreach ($aaaa as $r) {
            if (!empty($r['ipv6'])) {
               $ips[] = (string) $r['ipv6'];
            }
         }
      }
      return array_values(array_unique($ips));
   }

   /** Nunca aceito, em política nenhuma. */
   public static function isForbidden(string $ip): bool {
      $ip = strtolower($ip);
      if (in_array($ip, self::BLOCKED_IPS, true)) {
         return true;
      }
      $v4 = self::mappedV4($ip);
      if ($v4 !== null) {
         return self::isForbidden($v4);
      }
      if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
         return self::inCidr4($ip, '0.0.0.0/8') || self::inCidr4($ip, '169.254.0.0/16')
            || self::inCidr4($ip, '224.0.0.0/4') || self::inCidr4($ip, '240.0.0.0/4');
      }
      if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
         $bin = inet_pton($ip);
         if ($bin === false || $bin === str_repeat("\0", 16)) {
            return true; // inválido ou ::
         }
         $first = ord($bin[0]);
         if ($first === 0xfe && (ord($bin[1]) & 0xc0) === 0x80) {
            return true; // fe80::/10 link-local
         }
         return $first === 0xff; // multicast
      }
      return true;
   }

   public static function isLoopback(string $ip): bool {
      $ip = strtolower($ip);
      $v4 = self::mappedV4($ip);
      if ($v4 !== null) {
         return self::isLoopback($v4);
      }
      if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
         return self::inCidr4($ip, '127.0.0.0/8');
      }
      return $ip === '::1' || @inet_pton($ip) === inet_pton('::1');
   }

   /** Rede privada SEM o loopback (que tem política própria). */
   public static function isPrivate(string $ip): bool {
      $ip = strtolower($ip);
      $v4 = self::mappedV4($ip);
      if ($v4 !== null) {
         return self::isPrivate($v4);
      }
      if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
         foreach (['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10'] as $cidr) {
            if (self::inCidr4($ip, $cidr)) {
               return true;
            }
         }
         return false;
      }
      $bin = @inet_pton($ip);
      return $bin !== false && strlen($bin) === 16 && (ord($bin[0]) & 0xfe) === 0xfc; // fc00::/7
   }

   /** `::ffff:a.b.c.d` em qualquer grafia (inclusive a hexadecimal `::ffff:a9fe:a9fe`) -> `a.b.c.d`. */
   private static function mappedV4(string $ip): ?string {
      if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
         return null;
      }
      $bin = @inet_pton($ip);
      if ($bin === false || strlen($bin) !== 16 || substr($bin, 0, 12) !== str_repeat("\0", 10) . "\xff\xff") {
         return null;
      }
      $v4 = inet_ntop(substr($bin, 12));
      return is_string($v4) ? $v4 : null;
   }

   private static function inCidr4(string $ip, string $cidr): bool {
      [$net, $bits] = explode('/', $cidr);
      $mask = $bits === '0' ? 0 : (~0 << (32 - (int) $bits)) & 0xFFFFFFFF;
      return ((ip2long($ip) & $mask) === (ip2long($net) & $mask));
   }
}
