<?php
/**
 * Leitura de chamado para agente de IA e bot, com a regra de visibilidade da linha do tempo do core
 * (nextool-dev#303, ME-20).
 *
 * Antes cada ponto tinha a sua: o cloud link (`PluginNextoolCloudItilTools`) seguia a linha do tempo, e o NexChat
 * do aiassist filtrava só por `is_private`, sem conferir o direito de ver acompanhamentos e escondendo os
 * privados do próprio usuário. Aqui fica a regra única; quem chama formata a saída.
 */

if (!defined('GLPI_ROOT')) {
   die("Sorry. You can't access directly to this file");
}

final class PluginNextoolItilReader {

   /**
    * Os `$max` acompanhamentos mais recentes que a sessão VÊ, com a visibilidade decidida no SQL, antes do limite
    * (LO-08). O critério é o da linha do tempo do core (`CommonITILObject::getTimelineItems`): sem o direito de ver
    * acompanhamentos, nenhum; sem o de ver privados, só os públicos e os privados do próprio usuário, e estes só na
    * interface central, como na tela. Cada linha passa ainda pelo `canViewItem()` do core (segunda porta, para o
    * caso de o core endurecer a regra de um lado só).
    *
    * O chamado em si (existe, fora da lixeira, `can(READ)`) é conferido por quem chama.
    *
    * @return array<int, array> linhas de glpi_itilfollowups, da mais recente para a mais antiga
    */
   public static function visibleFollowups(string $itemtype, int $itemsId, int $max): array {
      if ($max <= 0 || $itemsId <= 0 || !ITILFollowup::canView()) {
         return [];
      }
      $criterio = ['itemtype' => $itemtype, 'items_id' => $itemsId];
      if (!Session::haveRight('followup', ITILFollowup::SEEPRIVATE)) {
         $criterio['OR'] = [
            'is_private' => 0,
            'users_id'   => Session::getCurrentInterface() === 'central' ? (int) Session::getLoginUserID() : 0,
         ];
      }

      $fup  = new ITILFollowup();
      $rows = [];
      // `id DESC` desempata acompanhamentos gravados no mesmo segundo, como na linha do tempo.
      foreach ($fup->find($criterio, ['date_creation DESC', 'id DESC'], $max) as $row) {
         if ($fup->getFromDB((int) $row['id']) && $fup->canViewItem()) {
            $rows[] = $row;
         }
      }
      return $rows;
   }
}
