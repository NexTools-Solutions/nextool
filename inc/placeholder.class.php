<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Placeholder (motor tipado de `{{namespace.chave}}`)
 * -------------------------------------------------------------------------
 * Núcleo comum dos modelos com variáveis: o workflow (Chamada HTTP, Abrir chamado) e o
 * azuredevops (mapeamento de campos do card) tinham cada um a sua cópia
 * (nextool-dev#318, HI-09). O que é do módulo fica no módulo: as variáveis que existem e
 * como são lidas (o $resolve), a sintaxe extra do workflow (`[[ ]]`, passada como padrão),
 * o que fazer com um valor dentro de caminho, cabeçalho, XML ou JSON e a mensagem de erro.
 *
 * Regras:
 * - modelo que é SÓ um placeholder devolve o valor no tipo dele (typed()); placeholder no
 *   meio de texto vira texto (stringify());
 * - valor ausente segue a política EXPLÍCITA: fail (lança PluginNextoolPlaceholderMissing),
 *   omit (lança PluginNextoolPlaceholderOmit: quem chama tira o campo), null ou default.
 *   String vazia nunca é reserva implícita; sem política vale fail;
 * - número decimal vira texto com até 10 casas, sem zeros à direita.
 *
 * $resolve: fn(string $path): array{found:bool, value:mixed, type:string}.
 * Política: ['policy' => fail|omit|null|default, 'value' => padrão (só em default)].
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */
if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

/** Variável ausente com política "falhar". */
class PluginNextoolPlaceholderMissing extends RuntimeException {

   public string $path;

   public function __construct(string $path) {
      parent::__construct('variavel_ausente: ' . $path);
      $this->path = $path;
   }
}

/** A política mandou omitir o campo que contém o placeholder. */
class PluginNextoolPlaceholderOmit extends RuntimeException {

   public string $path;

   public function __construct(string $path) {
      parent::__construct($path);
      $this->path = $path;
   }
}

class PluginNextoolPlaceholder {

   /** Chave de registro do GLPI (inteiro > 0; 0 = vazio). */
   public const TYPE_ID     = 'id';
   public const TYPE_NUMBER = 'number';
   public const TYPE_TEXT   = 'text';
   /** Instante em ISO 8601 com fuso. */
   public const TYPE_DATE   = 'date';
   public const TYPE_BOOL   = 'bool';
   public const TYPE_LIST   = 'list';
   /** Tipo do valor enviado pela política "null" (ou padrão "null"). */
   public const TYPE_NULL   = 'null';

   public const POLICY_FAIL    = 'fail';
   public const POLICY_OMIT    = 'omit';
   public const POLICY_NULL    = 'null';
   public const POLICY_DEFAULT = 'default';
   public const POLICIES = [self::POLICY_FAIL, self::POLICY_OMIT, self::POLICY_NULL, self::POLICY_DEFAULT];

   /** `{{ namespace.caminho }}`; o caminho aceita uuid e nome de cabeçalho (com hífen). Grupo 1 = caminho. */
   public const PATTERN = '/\{\{\s*([A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_\-]+)*)\s*\}\}/';

   /**
    * Caminhos citados num texto, em ordem e sem repetir.
    *
    * @param string $pattern expressão com o caminho no grupo 1, sem modificadores
    * @return string[]
    */
   public static function referencesIn(string $text, string $pattern = self::PATTERN): array {
      if (!preg_match_all($pattern, $text, $m)) {
         return [];
      }
      return array_values(array_unique($m[1]));
   }

   /** O caminho, se o texto for exatamente um placeholder (com espaços nas pontas); senão ''. */
   public static function soleReference(string $text, string $pattern = self::PATTERN): string {
      return preg_match('/^\s*' . substr($pattern, 1, -1) . '\s*$/', $text, $m) ? $m[1] : '';
   }

   /**
    * Monta um modelo: só um placeholder devolve o valor tipado; o resto vira texto.
    *
    * @param array{policy?:string, value?:mixed} $policy política para todos os placeholders
    * @throws PluginNextoolPlaceholderMissing|PluginNextoolPlaceholderOmit
    */
   public static function render(string $tpl, callable $resolve, array $policy = [], string $pattern = self::PATTERN): mixed {
      $sole = self::soleReference($tpl, $pattern);
      if ($sole !== '') {
         $v = self::value($sole, $resolve, $policy);
         return self::typed($v['value'], $v['type']);
      }
      return (string) preg_replace_callback($pattern, static function (array $m) use ($resolve, $policy): string {
         return self::stringify(self::value($m[1], $resolve, $policy)['value']);
      }, $tpl);
   }

   /**
    * Valor de um placeholder com a política de ausente aplicada.
    *
    * @param array{policy?:string, value?:mixed} $policy
    * @return array{value:mixed, type:string}
    * @throws PluginNextoolPlaceholderMissing|PluginNextoolPlaceholderOmit
    */
   public static function value(string $path, callable $resolve, array $policy = []): array {
      $r = $resolve($path);
      if (!empty($r['found'])) {
         return ['value' => $r['value'], 'type' => (string) ($r['type'] ?? self::TYPE_TEXT)];
      }
      switch ((string) ($policy['policy'] ?? self::POLICY_FAIL)) {
         case self::POLICY_OMIT:
            throw new PluginNextoolPlaceholderOmit($path);
         case self::POLICY_NULL:
            return ['value' => null, 'type' => self::TYPE_NULL];
         case self::POLICY_DEFAULT:
            return self::defaultValue((string) ($policy['value'] ?? ''));
      }
      throw new PluginNextoolPlaceholderMissing($path);
   }

   /**
    * Valor padrão digitado: escalar JSON quando é um (0, -1.5, true, false, null), senão o texto
    * como foi digitado.
    *
    * @return array{value:mixed, type:string}
    */
   public static function defaultValue(string $text): array {
      $trim = trim($text);
      if ($trim !== '' && preg_match('/^(-?\d+(\.\d+)?|true|false|null)$/', $trim)) {
         $decoded = json_decode($trim, true);
         $type = match (true) {
            is_bool($decoded) => self::TYPE_BOOL,
            $decoded === null => self::TYPE_NULL,
            default           => self::TYPE_NUMBER,
         };
         return ['value' => $decoded, 'type' => $type];
      }
      return ['value' => $text, 'type' => self::TYPE_TEXT];
   }

   /** Valor no tipo da variável (modelo de um placeholder só, campo JSON). */
   public static function typed(mixed $value, string $type): mixed {
      if ($value === null) {
         return null;
      }
      return match ($type) {
         self::TYPE_ID     => (int) $value,
         self::TYPE_NUMBER => is_numeric($value) ? $value + 0 : $value,
         self::TYPE_BOOL   => (bool) $value,
         self::TYPE_LIST   => array_values((array) $value),
         self::TYPE_TEXT, self::TYPE_DATE => is_scalar($value) ? (string) $value : self::json($value),
         default           => $value,
      };
   }

   /** Valor em texto: lista de escalares vira "a,b"; objeto vira JSON; decimal com até 10 casas. */
   public static function stringify(mixed $value): string {
      if ($value === null) {
         return '';
      }
      if (is_bool($value)) {
         return $value ? 'true' : 'false';
      }
      if (is_int($value) || is_string($value)) {
         return (string) $value;
      }
      if (is_float($value)) {
         return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
      }
      if (is_array($value) && array_is_list($value) && array_filter($value, static fn($v) => !is_scalar($v)) === []) {
         return implode(',', array_map(static fn($v) => self::stringify($v), $value));
      }
      return self::json($value);
   }

   private static function json(mixed $value): string {
      return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
   }
}
