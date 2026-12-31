<?php

/**
 * -------------------------------------------------------------------------
 * AssetSign for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/assetsign-glpi
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Assetsign;

use CommonDBTM;
use CommonITILObject;
use Html;
use Item_Ticket;
use ITILFollowup;
use Session;
use Ticket;
use User;

/**
 * Issue #195 : ticket « Récupération du matériel de [personne] » ouvert pour l'équipe quand un
 * départ est préparé (manuellement, à la désactivation du compte ou X jours avant sa date de fin).
 *
 * Le ticket liste et lie chaque matériel du départ ; les étapes suivantes (signature, annulation,
 * jour du départ avec du matériel encore affecté) y ajoutent un suivi. Règle du projet : le plugin
 * ne change jamais un statut, une affectation ou un ticket de lui-même : c'est l'équipe qui traite
 * le ticket. En particulier, aucun suivi n'est ajouté à un ticket résolu ou clos (GLPI pourrait le
 * rouvrir).
 */
final class DepartureTicket
{
   public static function isEnabled(Departure $departure): bool {
      return !empty(Config::getForEntity((int) $departure->fields['entities_id'])->fields['departure_ticket']);
   }

   /**
    * Ouvre le ticket du départ s'il n'existe pas encore (un seul ticket par départ).
    *
    * @return int id du ticket, 0 si l'option est désactivée ou la création refusée
    */
   public static function open(Departure $departure): int {
      if ((int) ($departure->fields['tickets_id'] ?? 0) > 0) {
         return (int) $departure->fields['tickets_id'];
      }
      if (!self::isEnabled($departure)) {
         return 0;
      }

      $name = self::personName((int) $departure->fields['users_id']);
      // convDate(null) renvoie null : sans date de départ, titre sans « (départ le ) » vide.
      $date = (string) Html::convDate($departure->fields['date_departure'] ?? null);
      $title = $date !== ''
         ? sprintf(__('Récupération du matériel de %1$s (départ le %2$s)', 'assetsign'), $name, $date)
         : sprintf(__('Récupération du matériel de %s', 'assetsign'), $name);

      $content = TwigBlocks::content([
         TwigBlocks::p(sprintf(
            __('Le départ de %s est préparé : le matériel ci-dessous est à récupérer. La personne a reçu la fiche de restitution à signer.', 'assetsign'),
            $name
         )),
         // Issue #569
         (int) ($departure->fields['users_id_requester'] ?? 0) > 0
            ? TwigBlocks::p(sprintf(__('Départ déclaré par %s, responsable de cette personne.', 'assetsign'), self::personName((int) $departure->fields['users_id_requester'])))
            : null,
         self::itemList($departure->getMessageLines()),
         self::badgeList($departure),
         self::departureLink($departure),
      ]);

      // grcmanager #362 : catégorie et gabarit de tâche de départ de Configuration GLPI Auto ; un
      // ticket déjà ouvert pour ce départ (Configuration, formulaire ou saisie manuelle) reçoit un
      // suivi au lieu d'un second ticket.
      $cga = StaffMovementLink::forEvent('departure');
      $existing = StaffMovementLink::findOpenTicket((int) $departure->fields['users_id'], $cga['itilcategories_id']);
      if ($existing > 0) {
         (new ITILFollowup())->add([
            'itemtype'   => Ticket::class,
            'items_id'   => $existing,
            'is_private' => 1,
            'content'    => $content,
         ]);
         $departure->update(['id' => $departure->getID(), 'tickets_id' => $existing]);
         self::linkItems($departure);

         return $existing;
      }

      $tech = (int) ($departure->fields['users_id_tech'] ?? 0);
      $requester = (int) (Session::getLoginUserID() ?: $departure->fields['users_id']);
      // Issue #456 : entité des tickets du plugin si l'administrateur l'a réglée, sinon celle du
      // départ ; les personnes que GLPI n'y ajoutera pas (sans profil) sont nommées.
      $entitiesId = TicketEntity::resolve((int) $departure->fields['entities_id']);
      $missing = TicketEntity::missingActorNotes($entitiesId, [TicketEntity::ROLE_REQUESTER => $requester, TicketEntity::ROLE_TECHNICIAN => $tech]);
      $input = [
         'name'                => $title,
         'content'             => $missing === [] ? $content : $content . TwigBlocks::content(array_map(TwigBlocks::p(...), $missing)),
         'entities_id'         => $entitiesId,
         'type'                => Ticket::DEMAND_TYPE,
         '_users_id_requester' => $requester,
      ];
      if ($tech > 0) {
         $input['_users_id_assign'] = $tech;
      }
      if ($cga['itilcategories_id'] > 0) {
         $input['itilcategories_id'] = $cga['itilcategories_id'];
      }

      $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $ticketsId = (int) (new Ticket())->add($input);
      // « Votre ticket a été enregistré »… : message du cœur sans intérêt sur l'écran du départ.
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
      if ($ticketsId <= 0) {
         return 0;
      }
      $templateTask = StaffMovementLink::templateContent($cga['tasktemplates_id']);
      if ($templateTask !== '') {
         (new \TicketTask())->add([
            'tickets_id'       => $ticketsId,
            'content'          => TwigBlocks::content([TwigBlocks::lines($templateTask)]),
            'tasktemplates_id' => $cga['tasktemplates_id'],
            'state'            => \Planning::TODO,
         ]);
      }

      $departure->update(['id' => $departure->getID(), 'tickets_id' => $ticketsId]);
      self::linkItems($departure);

      return $ticketsId;
   }

   /** Lie au ticket chaque matériel du départ pas encore lié (matériel ajouté après coup). */
   public static function linkItems(Departure $departure): void {
      $ticketsId = (int) ($departure->fields['tickets_id'] ?? 0);
      if ($ticketsId <= 0) {
         return;
      }
      foreach ($departure->getChildren() as $row) {
         $link = ['tickets_id' => $ticketsId, 'itemtype' => (string) $row['itemtype'], 'items_id' => (int) $row['items_id']];
         if (countElementsInTable(Item_Ticket::getTable(), $link) === 0) {
            (new Item_Ticket())->add($link);
         }
      }
   }

   /**
    * Suivi sur le ticket du départ, seulement s'il est encore ouvert.
    *
    * @return bool vrai si le suivi a été ajouté
    */
   public static function addFollowup(Departure $departure, string $html): bool {
      $ticketsId = (int) ($departure->fields['tickets_id'] ?? 0);
      $ticket = new Ticket();
      if ($ticketsId <= 0 || !$ticket->getFromDB($ticketsId)) {
         return false;
      }
      if (in_array((int) $ticket->fields['status'], [CommonITILObject::SOLVED, CommonITILObject::CLOSED], true)) {
         return false;
      }

      return (bool) (new ITILFollowup())->add([
         'itemtype'   => Ticket::class,
         'items_id'   => $ticketsId,
         'content'    => $html,
         'is_private' => 0,
      ]);
   }

   public static function onSigned(Departure $departure): void {
      self::addFollowup($departure, TwigBlocks::content([
         TwigBlocks::p(sprintf(
            __('%1$s a signé la restitution de son matériel le %2$s. Le document signé est joint au départ.', 'assetsign'),
            self::personName((int) $departure->fields['users_id']),
            Html::convDateTime($departure->fields['date_signed'] ?? date('Y-m-d H:i:s'))
         )),
         self::departureLink($departure),
      ]));
   }

   public static function onCancelled(Departure $departure): void {
      self::addFollowup($departure, TwigBlocks::content([
         TwigBlocks::p(__('Le départ a été annulé dans assetsign : les fiches de restitution en attente sont annulées.', 'assetsign')),
      ]));
   }

   /**
    * Jour du départ (tâche planifiée assetsignDepartures) : suivi qui liste le matériel encore
    * affecté dans GLPI à la personne. Une seule fois par départ. Rien n'est désaffecté.
    *
    * @return int nombre de suivis ajoutés
    */
   public static function runDepartureDayFollowups(): int {
      global $DB;

      $count = 0;
      $rows = $DB->request([
         'FROM'  => Departure::getTable(),
         'WHERE' => [
            'tickets_id'              => ['>', 0],
            'date_departure_followup' => null,
            'date_departure'          => ['<=', date('Y-m-d')],
            'NOT'                     => ['status' => DepartureLogic::STATUS_CANCELLED],
         ],
      ]);
      foreach ($rows as $row) {
         $departure = new Departure();
         if (!$departure->getFromDB((int) $row['id'])) {
            continue;
         }
         $remaining = AssignedItems::find((int) $row['users_id'], (int) $row['entities_id']);
         $html = $remaining === []
            ? TwigBlocks::content([
               TwigBlocks::p(__('Jour du départ : plus aucun matériel n\'est affecté à la personne dans GLPI.', 'assetsign')),
            ])
            : TwigBlocks::content([
               TwigBlocks::p(sprintf(
                  _n(
                     'Jour du départ : %d matériel est encore affecté à la personne dans GLPI.',
                     'Jour du départ : %d matériels sont encore affectés à la personne dans GLPI.',
                     count($remaining),
                     'assetsign'
                  ),
                  count($remaining)
               )),
               self::itemList(array_map(static fn (CommonDBTM $item): array => Badge::maskLine(AssignedItems::snapshot($item), $item->getType(), $item->getID()), $remaining)),
            ]);
         if (self::addFollowup($departure, $html)) {
            $count++;
         }
         // Marqué même si le ticket est déjà clos : le suivi du jour du départ n'est tenté qu'une fois.
         $departure->update(['id' => $departure->getID(), 'date_departure_followup' => date('Y-m-d H:i:s')]);
      }

      return $count;
   }

   /**
    * Liste du matériel (bloc de TwigBlocks::content()), null s'il n'y en a pas.
    *
    * @param list<array{type_label: string, name: string, serial: string}> $lines
    * @return array<string, mixed>|null
    */
   private static function itemList(array $lines): ?array {
      if ($lines === []) {
         return null;
      }
      $labels = [];
      foreach ($lines as $line) {
         $label = trim($line['type_label'] . ' « ' . $line['name'] . ' »');
         if ($line['serial'] !== '') {
            $label .= ' - ' . sprintf(__('N° de série %s', 'assetsign'), $line['serial']);
         }
         $labels[] = $label;
      }

      return TwigBlocks::list($labels);
   }

   /**
    * Issue #268 : accès à retirer dans le système de contrôle d'accès, badge par badge.
    *
    * @return array<string, mixed>|null
    */
   private static function badgeList(Departure $departure): ?array {
      $labels = [];
      foreach (BadgeWatch::forDeparture($departure) as $badge) {
         $names = implode(', ', array_column($badge['accesses'], 'name')) ?: __('aucun profil d\'accès noté', 'assetsign');
         $labels[] = sprintf(__('Badge « %1$s », accès à retirer dans le système de contrôle d\'accès : %2$s', 'assetsign'), $badge['name'], $names);
      }

      return $labels === [] ? null : TwigBlocks::list($labels);
   }

   /** @return array<string, mixed> lien vers le départ (bloc de TwigBlocks::content()) */
   private static function departureLink(Departure $departure): array {
      return TwigBlocks::link(
         Departure::getFormURLWithID($departure->getID()),
         sprintf(__('Voir le départ n° %d dans assetsign', 'assetsign'), $departure->getID())
      );
   }

   private static function personName(int $usersId): string {
      $user = new User();
      if (!$user->getFromDB($usersId)) {
         return '#' . $usersId;
      }

      return trim(\formatUserName(0, $user->fields['name'] ?? '', $user->fields['realname'] ?? '', $user->fields['firstname'] ?? ''));
   }
}
