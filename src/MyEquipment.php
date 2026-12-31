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
use Document;
use Item_Ticket;
use Session;
use Ticket;
use User;

/**
 * Issue #194 : « Mon matériel » dans le portail self-service (page « Mes documents à signer »).
 *
 * L'utilisateur voit le matériel qui lui est affecté dans GLPI, les feuilles qu'il a signées pour
 * ce matériel (PDF servis par le plugin après contrôle : c'est bien lui le bénéficiaire, sans droit
 * sur le matériel ni sur les documents GLPI), et peut signaler un problème : un ticket lié au
 * matériel est créé à son nom. Rien n'est modifié sur le matériel lui-même : c'est l'équipe qui
 * traite le ticket.
 */
final class MyEquipment
{
   public const PROBLEM_BREAKDOWN = 'breakdown';
   public const PROBLEM_DAMAGE    = 'damage';
   public const PROBLEM_LOSS      = 'loss';
   public const PROBLEM_THEFT     = 'theft';

   /** Statuts d'une feuille dont le PDF signé (ou le scan signé sur papier, #276) peut être consulté. */
   private const SIGNED_STATUSES = [Assetsign::STATUS_SIGNED, Assetsign::STATUS_AWAITING_COSIGNATURE, Assetsign::STATUS_SIGNED_ON_PAPER, Assetsign::STATUS_AWAITING_TECHNICIAN];

   /**
    * @return array<string, string>
    */
   public static function getProblemTypes(): array {
      return [
         self::PROBLEM_BREAKDOWN => __('Panne', 'assetsign'),
         self::PROBLEM_DAMAGE    => __('Casse', 'assetsign'),
         self::PROBLEM_LOSS      => __('Perte', 'assetsign'),
         self::PROBLEM_THEFT     => __('Vol', 'assetsign'),
      ];
   }

   /**
    * Matériel affecté à l'utilisateur, avec ses feuilles signées (la plus récente d'abord).
    *
    * @param bool $restrictToActiveEntities vrai pour un responsable (#569) : seulement le matériel des
    *                                       entités auxquelles le compte connecté a accès
    * @return list<array{key: string, itemtype: string, items_id: int, type_label: string, name: string, model: string, serial: string, otherserial: string, documents: list<array{id: int, label: string, date: string, on_paper: bool}>}>
    */
   public static function forUser(int $usersId, bool $restrictToActiveEntities = false): array {
      $user = new User();
      if ($usersId <= 0 || !$user->getFromDB($usersId)) {
         return [];
      }

      $rows = [];
      foreach (AssignedItems::find($usersId, (int) $user->fields['entities_id']) as $item) {
         if ($restrictToActiveEntities && !Session::haveAccessToEntity($item->getEntityID(), $item->isRecursive())) {
            continue;
         }
         $snapshot = AssignedItems::snapshot($item);
         $rows[] = [
            'key'         => $item->getType() . ':' . $item->getID(),
            'itemtype'    => $item->getType(),
            'items_id'    => $item->getID(),
            'type_label'  => $snapshot['type_label'],
            'name'        => $snapshot['name'],
            'model'       => trim(Assetsign::resolveManufacturerName($item) . ' ' . Assetsign::resolveModelName($item)),
            'serial'      => $snapshot['serial'],
            'otherserial' => $snapshot['otherserial'],
            'documents'   => self::signedDocuments($item, $usersId),
         ];
      }

      return $rows;
   }

   /**
    * Issue #631 : son propre matériel, avec la valeur d'achat si l'entité de la personne l'a choisi.
    *
    * @return list<array<string, mixed>>
    */
   public static function forSelfService(int $usersId): array {
      $rows = self::forUser($usersId);
      $user = new User();

      return $rows !== [] && $user->getFromDB($usersId) && PurchaseValue::isShownFor((int) $user->fields['entities_id'])
         ? PurchaseValue::add($rows)
         : $rows;
   }

   /**
    * Issue #649 : profil de dotation de la personne connectée, et résultat. Même calcul que l'onglet
    * « Dotation » ; le nombre de requêtes ne dépend pas de son matériel.
    *
    * Issue #652 : pendant une dérogation, « exempt » et sa date limite ; jamais le justificatif, réservé à
    * qui lit les attributions.
    *
    * @return array{profile: string, status: string, until: string}|null null sans profil actif
    */
   public static function equipmentProfile(int $usersId): ?array {
      $user = new User();
      $row = $usersId > 0 && $user->getFromDB($usersId) ? EquipmentCompliance::forTarget($user) : null;

      return $row !== null && $row['profile_id'] > 0
         ? [
            'profile' => $row['profile'],
            'status'  => in_array($row['status'], [EquipmentCompliance::OK, EquipmentCompliance::EXEMPT], true) ? $row['status'] : EquipmentCompliance::NOT_OK,
            'until'   => (string) ($row['exemption']['date_end'] ?? ''),
         ]
         : null;
   }

   /**
    * Feuilles signées par l'utilisateur pour ce matériel : feuille du matériel lui-même, ou feuille
    * d'un autre matériel avec lequel il a été remis (écran remis avec l'ordinateur, #166).
    *
    * @return list<array{id: int, label: string, date: string, on_paper: bool}>
    */
   private static function signedDocuments(CommonDBTM $item, int $usersId): array {
      global $DB;

      $sheetIds = [];
      foreach ($DB->request([
         'SELECT' => ['plugin_assetsign_assetsigns_id'],
         'FROM'   => AssetsignItem::getTable(),
         'WHERE'  => ['itemtype' => $item->getType(), 'items_id' => $item->getID()],
      ]) as $row) {
         $sheetIds[] = (int) $row['plugin_assetsign_assetsigns_id'];
      }

      $where = [
         'users_id'           => $usersId,
         'status'             => self::SIGNED_STATUSES,
         'is_deleted'         => 0,
         ['OR' => ['document_id_signed' => ['>', 0], 'document_id_paper_scan' => ['>', 0]]],
      ];
      $match = ['itemtype' => $item->getType(), 'items_id' => $item->getID()];
      $where[] = $sheetIds === [] ? $match : ['OR' => [$match, ['id' => $sheetIds]]];

      $types = Assetsign::getTypes();
      $documents = [];
      foreach ($DB->request(['FROM' => Assetsign::getTable(), 'WHERE' => $where, 'ORDER' => 'date_signed DESC']) as $row) {
         $documents[] = [
            'id'    => (int) $row['id'],
            'label' => (string) ($types[(int) $row['type']] ?? ''),
            'date'  => (string) $row['date_signed'],
            // Issue #276 : signée à la main, le document est le scan joint par le technicien.
            'on_paper' => (int) $row['status'] === Assetsign::STATUS_SIGNED_ON_PAPER,
         ];
      }

      return $documents;
   }

   /**
    * PDF signé d'une feuille dont l'utilisateur est le bénéficiaire.
    */
   public static function signedDocumentFor(int $assetsignsId, int $usersId): ?Document {
      $sheet = new Assetsign();
      if ($usersId <= 0 || !$sheet->getFromDB($assetsignsId)
         || (int) $sheet->fields['users_id'] !== $usersId
         || (int) ($sheet->fields['beneficiary_type'] ?? Assetsign::BENEFICIARY_INTERNAL) !== Assetsign::BENEFICIARY_INTERNAL
         || !in_array((int) $sheet->fields['status'], self::SIGNED_STATUSES, true)
         || (int) $sheet->fields['is_deleted'] === 1
      ) {
         return null;
      }
      $document = new Document();
      $documentId = (int) $sheet->fields['status'] === Assetsign::STATUS_SIGNED_ON_PAPER
         ? (int) $sheet->fields['document_id_paper_scan']
         : TechnicianSignature::signedDocumentId($sheet->fields);

      return $documentId > 0 && $document->getFromDB($documentId) ? $document : null;
   }

   /**
    * Envoie au navigateur le PDF signé d'une feuille dont l'utilisateur est le bénéficiaire. Le
    * fichier doit se trouver dans le dossier des documents GLPI (chemin résolu, pas de sortie).
    */
   public static function sendSignedPdf(int $assetsignsId, int $usersId): void {
      SignedDocuments::stream(self::signedDocumentFor($assetsignsId, $usersId));
   }

   /**
    * Issue #479 : adresse du Catalogue de services (accueil ou formulaire du problème) vers
    * laquelle renvoyer le déclarant, selon le réglage de l'entité. Mêmes contrôles que le ticket
    * direct : matériel affecté au déclarant, type de problème connu (mode formulaire).
    */
   public static function reportRedirectUrl(int $usersId, string $key, string $problem, int $entitiesId): string {
      $mode = ReportRouting::modeForEntity($entitiesId);
      if ($mode === ReportRouting::MODE_DISABLED || $mode === ReportRouting::MODE_TICKET) {
         throw new \LogicException('Report mode without redirection');
      }
      $owned = array_column(self::forUser($usersId), null, 'key');
      if (!isset($owned[$key])) {
         throw new \RuntimeException(__('Ce matériel ne vous est pas affecté.', 'assetsign'));
      }
      if ($mode === ReportRouting::MODE_FORM && !isset(self::getProblemTypes()[$problem])) {
         throw new \RuntimeException(__('Choisissez le type de problème.', 'assetsign'));
      }
      return ReportRouting::redirectUrl($entitiesId, $problem, $owned[$key]);
   }

   /**
    * Ticket à son nom, lié au matériel. Refusé si le matériel ne lui est pas affecté.
    *
    * @return int id du ticket
    */
   public static function reportProblem(int $usersId, string $key, string $problem, string $description): int {
      $types = self::getProblemTypes();
      if (!isset($types[$problem])) {
         throw new \RuntimeException(__('Choisissez le type de problème.', 'assetsign'));
      }
      $owned = array_column(self::forUser($usersId), null, 'key');
      if (!isset($owned[$key])) {
         throw new \RuntimeException(__('Ce matériel ne vous est pas affecté.', 'assetsign'));
      }
      if (!Session::haveRight(Ticket::$rightname, CREATE)) {
         throw new \RuntimeException(__('Votre profil ne permet pas de créer un ticket : contactez le service informatique.', 'assetsign'));
      }

      // Issue #268 : le ticket est lu au-delà des personnes qui peuvent lire le badge.
      $item = Badge::maskLine($owned[$key], $owned[$key]['itemtype'], $owned[$key]['items_id']);
      // Issue #456 : entité réglée par l'administrateur, sinon l'entité active du déclarant. GLPI
      // n'ajoute un demandeur que s'il a un profil sur l'entité du ticket : sinon, son nom figure
      // dans la description pour que l'équipe sache qui recontacter.
      $entitiesId = TicketEntity::resolve((int) Session::getActiveEntity());
      $missing = TicketEntity::missingActorBlocks($entitiesId, [TicketEntity::ROLE_REQUESTER => $usersId]);
      $itemLabel = trim($item['type_label'] . ' « ' . $item['name'] . ' »');
      $details = array_filter([
         $item['model'],
         $item['serial'] !== '' ? sprintf(__('N° de série %s', 'assetsign'), $item['serial']) : '',
         $item['otherserial'] !== '' ? sprintf(__('N° d\'inventaire %s', 'assetsign'), $item['otherserial']) : '',
      ]);
      $content = TwigBlocks::content([
         TwigBlocks::p(sprintf(__('%1$s signalé(e) sur %2$s.', 'assetsign'), $types[$problem], $itemLabel)),
         $details !== [] ? TwigBlocks::p(implode(' - ', $details)) : null,
         trim($description) !== '' ? TwigBlocks::lines(trim($description)) : null,
         in_array($problem, [self::PROBLEM_LOSS, self::PROBLEM_THEFT], true)
            ? TwigBlocks::p(__('Perte ou vol : le service informatique vous indiquera les démarches (déclaration, blocage des accès, remplacement).', 'assetsign'))
            : null,
         ...$missing,
      ]);

      $ticketsId = (int) (new Ticket())->add([
         'name'                => sprintf(__('%1$s : %2$s', 'assetsign'), $types[$problem], $item['name']),
         'content'             => $content,
         'type'                => Ticket::INCIDENT_TYPE,
         'entities_id'         => $entitiesId,
         '_users_id_requester' => $usersId,
      ]);
      if ($ticketsId <= 0) {
         throw new \RuntimeException(__('Le ticket n\'a pas pu être créé : contactez le service informatique.', 'assetsign'));
      }
      (new Item_Ticket())->add(['tickets_id' => $ticketsId, 'itemtype' => $item['itemtype'], 'items_id' => $item['items_id']]);

      self::declareBadge($item['itemtype'], $item['items_id'], $problem);

      return $ticketsId;
   }

   /** Issue #268 : badge signalé perdu ou volé par la personne qui le détient, à désactiver sans attendre. */
   private static function declareBadge(string $itemtype, int $itemsId, string $problem): void {
      $reason = [self::PROBLEM_LOSS => BadgeRemoval::REASON_LOST, self::PROBLEM_THEFT => BadgeRemoval::REASON_STOLEN][$problem] ?? null;
      $badge = $reason !== null ? getItemForItemtype($itemtype) : false;
      if ($badge instanceof CommonDBTM && $badge->getFromDB($itemsId) && Badge::isBadge($badge)) {
         BadgeRemoval::declare($badge, $reason);
      }
   }
}
