<?php
declare(strict_types=1);
/**
 * -------------------------------------------------------------------------
 * NexTool Solutions - TicketTemplateInput (chamado aberto a partir de um modelo)
 * -------------------------------------------------------------------------
 * Não existe Ticket::createFromTemplate() no core: `_predefined_fields` é camada de
 * FORMULÁRIO, não do add(). O padrão nativo é o do chamado recorrente
 * (CommonITILRecurrent::createItem): valores padrão da entidade + campos predefinidos do
 * modelo, com as datas RELATIVAS resolvidas (Html::computeGenericDateTimeSearch) +
 * `_auto_import`. O workflow ("Abrir chamado") e o ticketflow repetiam essa sequência,
 * cada um com a sua cópia (nextool-dev#318, ME-22).
 *
 * build() devolve o input pronto para o Ticket::add() e os predefinidos do modelo (quem
 * herda campos do chamado de origem precisa saber o que o modelo já define). O que é
 * política do módulo fica no módulo: qual entidade, herança, título e descrição de
 * reserva, tratamento de erro e o tipo de vínculo.
 *
 * Datas relativas (`date`, `time_to_resolve`, `time_to_own`): resolvidas todas a partir de
 * UM instante, para "abertura" e "prazos" do mesmo chamado não divergirem por segundos.
 * O valor cru ("2DAY") não é data: o core grava o prazo vazio (o ticketflow perdia assim
 * o "tempo para atender" do modelo). No GLPI 11 e 12 os prazos só ficam se a sessão tem
 * o direito "Atribuir" de SLM (SLM::RIGHT_ASSIGN); sem ele o core os apaga do input.
 *
 * @author Richard Loureiro - https://linkedin.com/in/richard-ti/ - https://github.com/NexTools-Solutions/nextool
 * @license GPLv3+
 */
if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

class PluginNextoolTicketTemplateInput {

   /** Campos predefinidos que aceitam data relativa (NOW, 2DAY, BEGINMONTH...). */
   public const RELATIVE_DATE_FIELDS = ['date', 'time_to_resolve', 'time_to_own'];

   /**
    * Input do chamado a partir do modelo.
    *
    * @param int $now instante das datas relativas (0 = agora)
    * @return array{input: array<string, mixed>, predefined: array<string, mixed>}|null
    *         null quando o modelo não existe
    */
   public static function build(int $templateId, int $entityId, int $now = 0): ?array {
      $template = new TicketTemplate();
      if ($templateId <= 0 || !$template->getFromDB($templateId)) {
         return null;
      }
      $now = $now > 0 ? $now : time();

      $input = Ticket::getDefaultValues($entityId);
      $input['entities_id']        = $entityId;
      $input['tickettemplates_id'] = $templateId;
      // Criação automática: sem ator de sessão forçado e sem notificação de "quem criou"
      // enganosa (o mesmo marcador do chamado recorrente do core).
      $input['_auto_import'] = true;

      // NUNCA array_merge cru: cada campo passa, e as datas relativas são resolvidas.
      $predefined = (new TicketTemplatePredefinedField())->getPredefinedFields($templateId, true);
      foreach ($predefined as $field => $value) {
         if (in_array($field, self::RELATIVE_DATE_FIELDS, true) && is_string($value) && $value !== '') {
            $value = Html::computeGenericDateTimeSearch($value, false, $now);
         }
         $input[$field] = $value;
      }
      if (array_key_exists('status', $predefined)) {
         // Status do modelo vale como está: o core não o recalcula pelos atores.
         $input['_do_not_compute_status'] = true;
      }
      // Gravado por código: os guardas dos módulos (pesquisa pendente, travas) deixam passar.
      $input['_nextool_system'] = 1;

      return ['input' => $input, 'predefined' => $predefined];
   }

   /**
    * Vínculo entre o chamado criado e o de origem. SON_OF = filho (status pai<->filho nativo).
    * Tipo fora de LINK_TO/SON_OF vira SON_OF. Não captura exceção: quem chama decide.
    *
    * @return bool o vínculo foi gravado
    */
   public static function link(int $createdId, int $sourceId, int $linkType = Ticket_Ticket::SON_OF): bool {
      if ($createdId <= 0 || $sourceId <= 0) {
         return false;
      }
      if (!in_array($linkType, [Ticket_Ticket::LINK_TO, Ticket_Ticket::SON_OF], true)) {
         $linkType = Ticket_Ticket::SON_OF;
      }
      $link = new Ticket_Ticket();
      return (bool) $link->add([
         'tickets_id_1' => $createdId,
         'tickets_id_2' => $sourceId,
         'link'         => $linkType,
      ]);
   }
}
