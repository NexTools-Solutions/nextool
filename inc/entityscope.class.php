<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - EntityScope (registro visível numa entidade)
 * -------------------------------------------------------------------------
 * Regra única para "este registro (modelo, grupo, localização, conexão...) pode ser
 * usado na entidade X": pertence à própria entidade, ou a uma ancestral e está marcado
 * como recursivo. Os módulos montavam a condição à mão, em 5 cópias com tratamentos
 * diferentes de id, de registro inexistente e de comparação (nextool-dev#318, ME-20).
 *
 * - Consulta (várias linhas): criteria() delega ao getEntitiesRestrictCriteria do core,
 *   que monta o mesmo critério no GLPI 10, 11 e 12 quando a entidade é informada.
 * - Linha única: isVisible() / isRecordVisible(). O core não tem equivalente fora da
 *   sessão (canViewItem olha as entidades ATIVAS do usuário, não uma entidade alvo).
 *
 * Registro inexistente não tem resposta certa única: o workflow trata como visível (a
 * validação de modelo avisa noutro ponto) e o ticketflow como não visível (não herda o
 * que não existe). Por isso isRecordVisible() recebe a política de quem chama.
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */
if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolEntityScope {

   /**
    * Uma linha já carregada (com entities_id e, se houver, is_recursive) é visível na entidade?
    *
    * @param array<string, mixed> $row
    */
   public static function isVisible(array $row, int $entityId): bool {
      $owner = (int) ($row['entities_id'] ?? 0);
      if ($owner === $entityId) {
         return true;
      }
      if (empty($row['is_recursive'])) {
         return false;
      }
      return in_array($owner, self::ancestorsOf($entityId), true);
   }

   /**
    * O registro $id de $table é visível na entidade?
    *
    * @param bool $whenMissing resposta quando a tabela, a coluna entities_id ou o registro
    *                          não existem (a política é de quem chama; ver o cabeçalho)
    */
   public static function isRecordVisible(string $table, int $id, int $entityId, bool $whenMissing): bool {
      global $DB;

      if ($id <= 0 || !$DB->tableExists($table) || !$DB->fieldExists($table, 'entities_id')) {
         return $whenMissing;
      }
      $select = ['entities_id'];
      if ($DB->fieldExists($table, 'is_recursive')) {
         $select[] = 'is_recursive';
      }
      $row = $DB->request([
         'SELECT' => $select,
         'FROM'   => $table,
         'WHERE'  => ['id' => $id],
         'LIMIT'  => 1,
      ])->current();
      if (!$row) {
         return $whenMissing;
      }
      return self::isVisible($row, $entityId);
   }

   /**
    * Critério de consulta "visível na entidade" para o WHERE do $DB->request().
    *
    * @param string $table tabela ou apelido usado na consulta (prefixa entities_id e is_recursive)
    * @return array<int|string, mixed>
    */
   public static function criteria(string $table, int $entityId, string $field = 'entities_id'): array {
      return (new DbUtils())->getEntitiesRestrictCriteria($table, $field, $entityId, true);
   }

   /** Ids das entidades ancestrais, como inteiros (o core devolve [id => id], às vezes como string). */
   private static function ancestorsOf(int $entityId): array {
      return array_map('intval', array_values(getAncestorsOf('glpi_entities', $entityId)));
   }
}
