<?php
/**
 * Cloud link -- chamada ao cérebro e leitura do envelope de resposta, em fonte única (nextool-dev#318, HI-03).
 *
 * Toda chamada de módulo ou da base ao cérebro que espera o envelope do contrato passa por aqui: o transporte é o
 * `PluginNextoolCloudClient::post()` (assinatura, kid, tenant); esta classe acrescenta o dublê de CLI dos testes e
 * normaliza a resposta numa forma única. Antes havia uma cópia no gateway de IA da base e outra no Workflow, e as duas
 * já tinham divergido.
 *
 * Contrato do envelope (nextool-cerebro docs/contrato-cloud-link-v1.md §9/§10): sucesso {ok:true, result, ...};
 * recusa {ok:false, error:{code, message, retryable, retry_after_s?, detail?}}. Quem chama decide SÓ pelo `code` (o
 * `error.code` do envelope, ou o código de transporte da base), nunca pelo status HTTP: um 404 de transporte não pode
 * ser lido como "nunca recebido".
 *
 * Forma única: {ok, result, code, http, message, retryable, retry_after_s, detail, transport, no_link}.
 *   transport  o pedido pode ter chegado ao cérebro sem que a resposta voltasse (rede, corpo ilegível, `http_<n>`
 *              sem envelope): repetir exige idempotência no destino;
 *   no_link    a base não enviou nada (sem vínculo ou vínculo inativo).
 *
 * @since pós-6.68.0 (a versão sai no /release)
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolCloudEnvelope {

   /** Sem vínculo utilizável: a base não enviou nada. */
   public const NO_LINK_CODES = ['no_link', 'inactive'];

   /**
    * Falha de transporte: o pedido pode ter chegado ou não. `http_<n>` só conta aqui quando veio SEM envelope (rota
    * ausente, borda); com envelope, vale o código dele.
    */
   public const TRANSPORT_CODES = ['network', 'bad_json', 'bad_body'];

   /** @var callable|null dublê da nuvem (só CLI) */
   private static $double = null;

   /** @var array<int, array{route:string, body:array, timeout:int}> pedidos que o dublê recebeu */
   private static $sent = [];

   /**
    * Liga (ou desliga, com null) o dublê. Só tem efeito em CLI: é a costura dos testes, e em pedido web a chamada segue
    * sempre para a nuvem de verdade (nenhuma configuração consegue desviar uma chamada de produção).
    *
    * O dublê recebe (rota, corpo, timeout) e devolve o mesmo formato do PluginNextoolCloudClient::post():
    * {ok, http, data, error}.
    */
   public static function useDouble(?callable $double): void {
      if (PHP_SAPI !== 'cli') {
         return;
      }
      self::$double = $double;
      self::$sent   = [];
   }

   /** Pedidos que o dublê recebeu, em ordem (testes de contrato). */
   public static function sentRequests(): array {
      return self::$sent;
   }

   /**
    * Chama uma rota do cérebro e normaliza a resposta.
    *
    * @param int $timeoutS timeout do salto em segundos; 0 = o padrão da base
    */
   public static function call(string $route, array $body, int $timeoutS = 0): array {
      return self::normalize(self::send($route, $body, $timeoutS));
   }

   /**
    * Só o transporte (dublê em CLI ou o CloudClient): devolve a resposta crua {ok, http, data, error}, para quem
    * precisa ler campos do envelope além da forma única (ex.: `usage` e saldo no gateway de IA).
    *
    * @param int $timeoutS timeout do salto em segundos; 0 = o padrão da base
    */
   public static function send(string $route, array $body, int $timeoutS = 0): array {
      if (self::$double !== null && PHP_SAPI === 'cli') {
         // O dublê vê o corpo que iria pela rede: o post() da base acrescenta um request_id a todo corpo que não tem
         // (contrato §8: o cérebro aceita e ignora).
         if (empty($body['request_id'])) {
            $body['request_id'] = 'req-' . bin2hex(random_bytes(12));
         }
         self::$sent[] = ['route' => $route, 'body' => $body, 'timeout' => $timeoutS];
         $raw = (self::$double)($route, $body, $timeoutS);
      } else {
         require_once NEXTOOL_PHP_DIR . '/inc/cloudclient.class.php';
         $raw = $timeoutS > 0
            ? PluginNextoolCloudClient::post($route, $body, $timeoutS)
            : PluginNextoolCloudClient::post($route, $body);
      }
      return is_array($raw) ? $raw : [];
   }

   /**
    * Resposta da base -> forma única.
    *
    * @param array $raw {ok, http, data, error} do PluginNextoolCloudClient::post()
    */
   public static function normalize(array $raw): array {
      $http = (int) ($raw['http'] ?? 0);
      $data = is_array($raw['data'] ?? null) ? $raw['data'] : null;

      if (!empty($raw['ok']) && is_array($data) && ($data['ok'] ?? null) === true) {
         if (is_array($data['result'] ?? null)) {
            return self::out(true, $data['result'], '', $http, []);
         }
         // Sucesso sem `result` quebra o contrato: tratado como resposta ilegível.
         return self::out(false, null, 'bad_json', $http, []);
      }

      $err  = (is_array($data) && is_array($data['error'] ?? null)) ? $data['error'] : [];
      $code = (string) ($raw['error'] ?? '');
      // Com envelope, vale o código dele, mesmo que o transporte tenha dito só `http_<n>`.
      if ($code === '' || (str_starts_with($code, 'http_') && !empty($err['code']))) {
         $code = (string) ($err['code'] ?? $code);
      }
      if ($code === '') {
         $code = $http > 0 ? 'http_' . $http : 'network';
      }
      return self::out(false, null, $code, $http, $err);
   }

   /**
    * Recusa local na forma única (o pedido nem saiu: função inválida, disjuntor aberto...).
    *
    * @param array $err no formato do `error` do envelope (message, retryable, retry_after_s, detail)
    */
   public static function fail(string $code, int $http = 0, array $err = []): array {
      return self::out(false, null, $code, $http, $err);
   }

   /** O pedido pode ter chegado ao cérebro sem que a resposta voltasse? */
   public static function isTransport(array $r): bool {
      return !empty($r['transport']);
   }

   private static function out(bool $ok, ?array $result, string $code, int $http, array $err): array {
      $transport = !$ok && (in_array($code, self::TRANSPORT_CODES, true)
         || (str_starts_with($code, 'http_') && $err === []));
      $retryAfter = isset($err['retry_after_s']) && is_numeric($err['retry_after_s'])
         ? max(0, (int) $err['retry_after_s'])
         : null;
      return [
         'ok'            => $ok,
         'result'        => $result,
         'code'          => $code,
         'http'          => $http,
         'message'       => (string) ($err['message'] ?? ''),
         'retryable'     => (bool) ($err['retryable'] ?? false),
         'retry_after_s' => $retryAfter,
         'detail'        => is_array($err['detail'] ?? null) ? $err['detail'] : [],
         'transport'     => $transport,
         'no_link'       => in_array($code, self::NO_LINK_CODES, true),
      ];
   }
}
