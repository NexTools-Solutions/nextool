<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - TicketVariables (valores de ticket.*, requester.* e entity.*)
 * -------------------------------------------------------------------------
 * Lê do chamado as variáveis que os modelos citam (`{{ticket.id}}`, `{{requester.name}}`...).
 * O workflow e o azuredevops tinham cada um a sua cópia (nextool-dev#318, HI-09). Cada
 * módulo continua dono do CATÁLOGO (quais variáveis expõe, com que rótulo e tipo): o
 * azuredevops, por exemplo, não expõe o e-mail do requerente (LGPD). Aqui fica só a leitura.
 *
 * Valor ausente é `found = false`, nunca string vazia disfarçada: quem monta o modelo
 * aplica a política dele (PluginNextoolPlaceholder). Lista vazia é valor (nenhum grupo
 * atribuído); id 0 não é; número 0 é (entidade raiz).
 *
 * - `ticket.content`: texto do campo rico pelo conversor do GLPI (RichText), que entende
 *   lista, tabela, link e as entidades HTML;
 * - `ticket.url`: endereço absoluto pelo "URL da aplicação" do GLPI; sem ele, ausente (um
 *   link relativo não abre fora do GLPI);
 * - datas em ISO 8601 com o fuso do GLPI;
 * - `requester.*` escalar = o requerente INDIVIDUAL: quem registrou o chamado, se estiver
 *   entre os requerentes; senão, o único requerente. Com vários, nenhum é escolhido em
 *   silêncio (as listas `requester.ids` e `requester.group_ids` continuam).
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */
if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

require_once __DIR__ . '/placeholder.class.php';

class PluginNextoolTicketVariables {

   public const NAMESPACES = ['ticket', 'requester', 'entity'];

   /** O caminho é de um namespace lido aqui? */
   public static function handles(string $path): bool {
      return in_array(explode('.', $path, 2)[0], self::NAMESPACES, true);
   }

   /**
    * Valor de uma variável do chamado, com a regra de ausência do tipo.
    *
    * @param string $type tipo declarado no catálogo do módulo (PluginNextoolPlaceholder::TYPE_*)
    * @return array{found:bool, value:mixed, type:string}
    */
   public static function resolve(string $path, Ticket $ticket, string $type): array {
      $value = self::value($path, $ticket);
      if (self::isEmpty($value, $type)) {
         return ['found' => false, 'value' => null, 'type' => $type];
      }
      return ['found' => true, 'value' => $value, 'type' => $type];
   }

   /** Valor cru da variável; null se o caminho não existe ou o chamado não tem o dado. */
   public static function value(string $path, Ticket $ticket): mixed {
      $parts = explode('.', $path, 2);
      if (count($parts) !== 2) {
         return null;
      }
      return match ($parts[0]) {
         'ticket'    => self::ticketValue($parts[1], $ticket),
         'requester' => self::requesterValue($parts[1], $ticket),
         'entity'    => self::entityValue($parts[1], $ticket),
         default     => null,
      };
   }

   /** Texto de um campo rico do GLPI: HTML e entidades fora, parágrafos preservados. */
   public static function plainText(string $html): string {
      $text = \Glpi\RichText\RichText::getTextFromHtml($html, true, false, false, true, true);
      return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
   }

   /** Data do GLPI (fuso do GLPI) em ISO 8601 com o fuso; null sem data. */
   public static function isoDate(?string $value): ?string {
      if ($value === null || trim($value) === '') {
         return null;
      }
      try {
         return (new \DateTimeImmutable($value))->format(\DATE_ATOM);
      } catch (\Throwable $e) {
         return null;
      }
   }

   /** Endereço absoluto do chamado; null sem "URL da aplicação" configurada. */
   public static function ticketUrl(int $ticketId): ?string {
      global $CFG_GLPI;

      $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
      if ($base === '' || $ticketId <= 0) {
         return null;
      }
      return $base . '/front/ticket.form.php?id=' . $ticketId;
   }

   /** Vazio = ausente. Lista vazia, número e booleano são valor; id 0 não é. */
   private static function isEmpty(mixed $value, string $type): bool {
      if ($value === null) {
         return true;
      }
      return match ($type) {
         PluginNextoolPlaceholder::TYPE_ID     => (int) $value <= 0,
         PluginNextoolPlaceholder::TYPE_LIST,
         PluginNextoolPlaceholder::TYPE_BOOL   => false,
         PluginNextoolPlaceholder::TYPE_NUMBER => !is_numeric($value),
         default                               => !is_scalar($value) || trim((string) $value) === '',
      };
   }

   private static function ticketValue(string $key, Ticket $ticket): mixed {
      $f  = $ticket->fields;
      $id = (int) ($f['id'] ?? 0);
      return match ($key) {
         'id'                 => $id,
         'url'                => self::ticketUrl($id),
         'name'               => (string) ($f['name'] ?? ''),
         'content'            => self::plainText((string) ($f['content'] ?? '')),
         'status'             => (int) ($f['status'] ?? 0),
         'type'               => (int) ($f['type'] ?? 0),
         'urgency'            => (int) ($f['urgency'] ?? 0),
         'impact'             => (int) ($f['impact'] ?? 0),
         'priority'           => (int) ($f['priority'] ?? 0),
         'category_id'        => (int) ($f['itilcategories_id'] ?? 0),
         'category'           => self::dropdownName('glpi_itilcategories', (int) ($f['itilcategories_id'] ?? 0)),
         'location_id'        => (int) ($f['locations_id'] ?? 0),
         'location'           => self::dropdownName('glpi_locations', (int) ($f['locations_id'] ?? 0)),
         'requesttype_id'     => (int) ($f['requesttypes_id'] ?? 0),
         'date'               => self::isoDate($f['date'] ?? null),
         'time_to_resolve'    => self::isoDate($f['time_to_resolve'] ?? null),
         'assigned_group_ids' => self::actorIds('glpi_groups_tickets', 'groups_id', $id, CommonITILActor::ASSIGN),
         'assigned_user_ids'  => self::actorIds('glpi_tickets_users', 'users_id', $id, CommonITILActor::ASSIGN),
         default              => null,
      };
   }

   private static function requesterValue(string $key, Ticket $ticket): mixed {
      $ticketId = (int) ($ticket->fields['id'] ?? 0);
      $ids      = self::actorIds('glpi_tickets_users', 'users_id', $ticketId, CommonITILActor::REQUESTER);
      if ($key === 'ids') {
         return $ids;
      }
      if ($key === 'group_ids') {
         return self::actorIds('glpi_groups_tickets', 'groups_id', $ticketId, CommonITILActor::REQUESTER);
      }
      $recipient = (int) ($ticket->fields['users_id_recipient'] ?? 0);
      $userId    = in_array($recipient, $ids, true) ? $recipient : (count($ids) === 1 ? $ids[0] : 0);
      if ($userId <= 0) {
         return null;
      }
      if ($key === 'id') {
         return $userId;
      }
      $user = new User();
      if (!$user->getFromDB($userId)) {
         return null;
      }
      return match ($key) {
         'name'      => (string) ($user->fields['name'] ?? ''),
         'firstname' => (string) ($user->fields['firstname'] ?? ''),
         'realname'  => (string) ($user->fields['realname'] ?? ''),
         'email'     => (string) $user->getDefaultEmail(),
         default     => null,
      };
   }

   private static function entityValue(string $key, Ticket $ticket): mixed {
      $entityId = (int) ($ticket->fields['entities_id'] ?? 0);
      if ($key === 'id') {
         return $entityId;
      }
      $entity = new Entity();
      if (!$entity->getFromDB($entityId)) {
         return null;
      }
      return match ($key) {
         'name'         => (string) ($entity->fields['name'] ?? ''),
         'completename' => (string) ($entity->fields['completename'] ?? ''),
         default        => null,
      };
   }

   /**
    * Ids de atores do chamado, em ordem crescente (lista determinística).
    *
    * @return list<int>
    */
   private static function actorIds(string $table, string $column, int $ticketId, int $actorType): array {
      global $DB;

      $ids = [];
      if ($ticketId <= 0) {
         return $ids;
      }
      foreach ($DB->request([
         'SELECT' => [$column],
         'FROM'   => $table,
         'WHERE'  => ['tickets_id' => $ticketId, 'type' => $actorType],
         'ORDER'  => $column,
      ]) as $row) {
         $id = (int) $row[$column];
         if ($id > 0) {
            $ids[] = $id;
         }
      }
      return array_values(array_unique($ids));
   }

   private static function dropdownName(string $table, int $id): ?string {
      global $DB;

      if ($id <= 0) {
         return null;
      }
      $field = $DB->fieldExists($table, 'completename') ? 'completename' : 'name';
      $row = $DB->request(['SELECT' => [$field], 'FROM' => $table, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
      return $row ? (string) $row[$field] : null;
   }
}
