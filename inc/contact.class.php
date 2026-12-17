<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - Contato comercial da NexTool (WhatsApp)
 * -------------------------------------------------------------------------
 * Fonte única do número de WhatsApp da NexTool no plugin (base e módulos). O número é configuração do portal
 * (`contact.whatsapp_phone`) e chega no bloco `contact` do /validate; é guardado em config e vale até o próximo.
 * Sem bloco (servidor antigo, ambiente que ainda não validou) vale NEXTOOL_WHATSAPP_PHONE do setup.php.
 * Assim trocar o número não pede release (pedido do owner, 2026-12-16).
 *
 * Módulos: usar PluginNextoolContact::whatsappUrl() com guarda por class_exists (base anterior não tem a classe).
 * Só dígitos no formato internacional: 10 a 15, sem zero à esquerda (mesma regra do portal e do ContainerAPI).
 * Piso PHP 8.0 (GLPI 10).
 * -------------------------------------------------------------------------
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/
 * @license GPLv3+
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolContact {

   public const CONTEXT        = 'plugin:nextool_contact';
   private const PATTERN       = '/^[1-9][0-9]{9,14}$/';
   private const KEY_WHATSAPP  = 'whatsapp_phone';
   private const KEY_SYNCED_AT = 'synced_at';

   /** Cache por requisição do número efetivo. */
   private static ?string $phone = null;

   /** Só os dígitos, se formarem um número válido; senão ''. */
   public static function normalizePhone(mixed $value): string {
      if (!is_string($value) && !is_int($value)) {
         return '';
      }
      $digits = (string) preg_replace('/\D+/', '', (string) $value);
      return preg_match(self::PATTERN, $digits) === 1 ? $digits : '';
   }

   /**
    * Guarda o bloco `contact` de uma validação real (HTTP 200). Número ausente ou inválido não apaga o guardado:
    * fica o último bom (o servidor só manda o bloco com valor válido).
    *
    * @param array<string,mixed> $block
    */
   public static function persist(array $block): void {
      $phone = self::normalizePhone($block[self::KEY_WHATSAPP] ?? null);
      if ($phone === '') {
         return;
      }
      $atual = Config::getConfigurationValues(self::CONTEXT, [self::KEY_WHATSAPP]);
      if ((string) ($atual[self::KEY_WHATSAPP] ?? '') !== $phone) {
         Config::setConfigurationValues(self::CONTEXT, [self::KEY_WHATSAPP => $phone, self::KEY_SYNCED_AT => (string) time()]);
      }
      self::$phone = $phone;
   }

   /** Número efetivo, só dígitos (ex.: 5532991620244): o do servidor, senão o padrão do setup.php. */
   public static function whatsappPhone(): string {
      if (self::$phone !== null) {
         return self::$phone;
      }
      $phone = '';
      try {
         $phone = self::normalizePhone(Config::getConfigurationValues(self::CONTEXT, [self::KEY_WHATSAPP])[self::KEY_WHATSAPP] ?? null);
      } catch (\Throwable $e) {
         // Sem banco (instalação, CLI cedo): fica o padrão.
      }
      if ($phone === '') {
         $phone = self::normalizePhone(defined('NEXTOOL_WHATSAPP_PHONE') ? NEXTOOL_WHATSAPP_PHONE : '');
      }
      return self::$phone = $phone;
   }

   /** Link do WhatsApp comercial com mensagem pronta (texto vazio = sem mensagem). */
   public static function whatsappUrl(string $text = ''): string {
      $query = ['phone' => self::whatsappPhone()];
      if ($text !== '') {
         $query['text'] = $text;
      }
      return 'https://api.whatsapp.com/send?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
   }

   /** Limpa o cache da requisição (testes). */
   public static function resetCache(): void {
      self::$phone = null;
   }
}
