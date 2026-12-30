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
use DateTimeImmutable;
use Glpi\Application\View\TemplateRenderer;
use Migration;
use Reservation;
use ReservationItem;
use Session;
use User;

/**
 * Issue #373 : matériel de prêt réservé dans GLPI (Outils > Réservations), remis avec une fiche signée.
 *
 * La réservation reste celle de GLPI : elle est lue, jamais modifiée. Au retrait, prepare() crée une
 * fiche de prêt (attribution avec date de retour prévue) préremplie. Le suivi du prêt est celui de
 * Loan (issue #193) : rappel avant l'échéance, ticket de retard, « rendu » dès la restitution.
 *
 * - Une réservation a une seule fiche active (clé unique et verrou) ; une fiche annulée ou expirée
 *   libère la réservation.
 * - Réservation modifiée, prolongée ou supprimée ensuite : rien ne change sur la fiche ; l'écart est
 *   affiché et la nouvelle date de fin se reprend d'un clic (alignReturnDate()).
 * - À l'échéance, la restitution est proposée (returnProposal()), jamais créée ni clôturée seule.
 */
final class ReservedLoan
{
   public const TABLE = 'glpi_plugin_assetsign_reservedloans';

   /** Retraits affichés à l'avance dans la page des prêts. */
   public const UPCOMING_DAYS = 7;

   /** Nombre maximal de lignes par tableau de la page des prêts. */
   public const LIST_LIMIT = 200;

   private const RELEASING_STATUSES = [Assetsign::STATUS_CANCELLED, Assetsign::STATUS_EXPIRED];

   public static function getIcon(): string {
      return 'ti ti-calendar-check';
   }

   public static function getListURL(): string {
      return self::front('loan.php');
   }

   public static function getFormURL(int $reservationsId): string {
      return self::front('loan.form.php') . '?reservations_id=' . $reservationsId;
   }

   private static function front(string $page): string {
      global $CFG_GLPI;

      return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/' . $page;
   }

   public static function isEnabledFor(int $entitiesId): bool {
      return !empty(Config::getForEntity($entitiesId)->fields['enable_reserved_loans']);
   }

   /** Fonction activée pour au moins une entité active de la session. */
   public static function isAvailable(): bool {
      if (\countElementsInTable(Config::getTable(), ['enable_reserved_loans' => 1]) === 0) {
         return false;
      }
      foreach ($_SESSION['glpiactiveentities'] ?? [] as $entitiesId) {
         if (self::isEnabledFor((int) $entitiesId)) {
            return true;
         }
      }
      return false;
   }

   /** Dernier jour de la réservation : une fin à minuit appartient à la veille. */
   public static function returnDate(Reservation $reservation): string {
      return (new DateTimeImmutable((string) $reservation->fields['end']))->modify('-1 second')->format('Y-m-d');
   }

   /** Matériel réservé, géré par le plugin et lisible par l'utilisateur, ou null. */
   public static function getItem(Reservation $reservation): ?CommonDBTM {
      $reservable = new ReservationItem();
      if (!$reservable->getFromDB((int) ($reservation->fields['reservationitems_id'] ?? 0))) {
         return null;
      }
      $item = Assetsign::resolveReadableItem((string) $reservable->fields['itemtype'], (int) $reservable->fields['items_id']);
      if ($item === null) {
         return null;
      }
      $managed = Config::getForEntity((int) $item->fields['entities_id'])->getManagedItemtypes();
      return in_array($item->getType(), $managed, true) ? $item : null;
   }

   /** Fiche en cours de cette réservation ; une fiche annulée ou expirée ne compte plus. */
   public static function getSheet(int $reservationsId): ?Assetsign {
      global $DB;

      $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['reservations_id' => $reservationsId]])->current();
      $sheet = new Assetsign();
      if ($row === null || !$sheet->getFromDB((int) $row['plugin_assetsign_assetsigns_id'])) {
         return null;
      }
      $released = !empty($sheet->fields['is_deleted'])
         || in_array((int) $sheet->fields['status'], self::RELEASING_STATUSES, true);
      return $released ? null : $sheet;
   }

   /** Raison qui empêche de préparer la fiche, ou une chaîne vide. */
   public static function unavailableReason(Reservation $reservation, CommonDBTM $item): string {
      if (!self::isEnabledFor((int) $item->fields['entities_id'])) {
         return __('Les fiches de prêt depuis une réservation sont désactivées pour cette entité.', 'assetsign');
      }
      if (!$item->can($item->getID(), UPDATE)) {
         return __('Vous n\'avez pas le droit de modifier ce matériel.', 'assetsign');
      }
      if ((string) $reservation->fields['end'] <= date('Y-m-d H:i:s')) {
         return __('Cette réservation est terminée.', 'assetsign');
      }
      $borrowerId = (int) $reservation->fields['users_id'];
      $borrower = new User();
      if (!$borrower->getFromDB($borrowerId) || empty($borrower->fields['is_active']) || !empty($borrower->fields['is_deleted'])) {
         return __('Bénéficiaire introuvable ou inactif.', 'assetsign');
      }
      $holderId = (int) ($item->fields['users_id'] ?? 0);
      if ($holderId > 0 && $holderId !== $borrowerId) {
         return sprintf(
            __('Ce matériel est encore affecté à %s dans GLPI : faites d\'abord sa restitution.', 'assetsign'),
            User::getFriendlyNameById($holderId)
         );
      }
      $loans = Loan::findActive(['itemtype' => $item->getType(), 'items_id' => $item->getID()], 1);
      if ($loans !== []) {
         return sprintf(
            __('Ce matériel est déjà en prêt (fiche n° %s) : prolongez ce prêt ou faites la restitution.', 'assetsign'),
            Assetsign::displayReference($loans[0])
         );
      }
      return '';
   }

   /**
    * Retrait : crée la fiche de prêt, en brouillon, et affecte le matériel à l'emprunteur dans GLPI.
    *
    * @throws \RuntimeException message pour l'utilisateur ; rien n'est alors créé
    */
   public static function prepare(int $reservationsId): Assetsign {
      global $DB;

      if (!Session::haveRight(Assetsign::$rightname, UPDATE)) {
         throw new \RuntimeException(__('Vous n\'avez pas le droit de modifier cette feuille.', 'assetsign'));
      }
      // Double clic ou deux techniciens : une seule fiche par réservation.
      $lock = 'assetsign_reservation_' . $reservationsId;
      if (!$DB->getLock($lock)) {
         throw new \RuntimeException(__('La fiche de cette réservation est déjà en cours de préparation.', 'assetsign'));
      }
      try {
         $reservation = new Reservation();
         $item = $reservation->can($reservationsId, READ) ? self::getItem($reservation) : null;
         if ($item === null) {
            throw new \RuntimeException(__('Réservation introuvable.', 'assetsign'));
         }
         if (self::getSheet($reservationsId) !== null) {
            throw new \RuntimeException(__('Cette réservation a déjà une fiche de prêt.', 'assetsign'));
         }
         $reason = self::unavailableReason($reservation, $item);
         if ($reason !== '') {
            throw new \RuntimeException($reason);
         }
         $sheet = Assetsign::createForReservation($item, (int) $reservation->fields['users_id'], self::returnDate($reservation));
         $DB->updateOrInsert(
            self::TABLE,
            ['plugin_assetsign_assetsigns_id' => $sheet->getID(), 'date_creation' => date('Y-m-d H:i:s')],
            ['reservations_id' => $reservationsId]
         );
         return $sheet;
      } finally {
         $DB->releaseLock($lock);
      }
   }

   /**
    * Réservation d'origine d'une fiche, et ses écarts avec la fiche.
    *
    * @return array{id: int, state: string, url: string, begin: ?string, end: ?string, return_date: string,
    *               differences: list<string>, can_align: bool}|null null si la fiche ne vient pas d'une réservation
    */
   public static function getOrigin(Assetsign $sheet): ?array {
      global $DB;

      $row = $DB->request([
         'FROM'  => self::TABLE,
         'WHERE' => ['plugin_assetsign_assetsigns_id' => $sheet->getID()],
      ])->current();
      if ($row === null) {
         return null;
      }
      $id = (int) $row['reservations_id'];
      $origin = [
         'id' => $id, 'state' => 'found', 'url' => '', 'begin' => null, 'end' => null, 'return_date' => '',
         'differences' => [], 'can_align' => false,
      ];
      $reservation = new Reservation();
      if (!$reservation->getFromDB($id)) {
         return ['state' => 'deleted'] + $origin;
      }
      if (!$reservation->can($id, READ)) {
         return ['state' => 'hidden'] + $origin;
      }
      $origin['begin'] = (string) $reservation->fields['begin'];
      $origin['end'] = (string) $reservation->fields['end'];
      $origin['return_date'] = self::returnDate($reservation);
      if ($reservation->can($id, UPDATE)) {
         $origin['url'] = Reservation::getFormURLWithID($id);
      }

      $reservable = new ReservationItem();
      $sameItem = $reservable->getFromDB((int) $reservation->fields['reservationitems_id'])
         && $reservable->fields['itemtype'] === $sheet->fields['itemtype']
         && (int) $reservable->fields['items_id'] === (int) $sheet->fields['items_id'];
      if ((int) $reservation->fields['users_id'] !== (int) $sheet->fields['users_id']) {
         $origin['differences'][] = 'borrower';
      }
      if (!$sameItem) {
         $origin['differences'][] = 'item';
      }
      $sameLoan = $origin['differences'] === [];
      if ($origin['return_date'] !== (string) ($sheet->fields['loan_until'] ?? '')) {
         $origin['differences'][] = 'date';
         $origin['can_align'] = $sameLoan
            && $origin['return_date'] >= date('Y-m-d')
            && !in_array((int) $sheet->fields['status'], self::RELEASING_STATUSES, true)
            && !Loan::isReturned($sheet->fields)
            && $sheet->can($sheet->getID(), UPDATE);
      }
      return $origin;
   }

   /**
    * Reprend sur la fiche la date de fin actuelle de la réservation, à la demande du technicien.
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function alignReturnDate(Assetsign $sheet): string {
      $origin = self::getOrigin($sheet);
      if ($origin === null || !$origin['can_align']) {
         throw new \RuntimeException(__('La date de la réservation ne peut pas être reprise sur cette fiche.', 'assetsign'));
      }
      $sheet->setLoanUntil($origin['return_date']);
      return $origin['return_date'];
   }

   /**
    * Restitution à proposer : prêt non rendu, arrivé à l'échéance (ou au délai réglé avant elle).
    *
    * @return array{itemtype: string, items_id: int, reason: string}|null
    */
   public static function returnProposal(Assetsign $sheet): ?array {
      $until = (string) ($sheet->fields['loan_until'] ?? '');
      if ($until === ''
         || (int) $sheet->fields['type'] !== Assetsign::TYPE_HANDOVER
         || !in_array((int) $sheet->fields['status'], Loan::ACTIVE_STATUSES, true)
         || !Session::haveRight(Assetsign::$rightname, UPDATE)
      ) {
         return null;
      }
      $config = Config::getForEntity((int) $sheet->fields['entities_id'])->fields;
      $days = max(0, (int) ($config['reserved_loan_return_days'] ?? 0));
      if (empty($config['enable_reserved_loans']) || $until > date('Y-m-d', strtotime("+$days days"))) {
         return null;
      }
      $item = Assetsign::resolveReadableItem((string) $sheet->fields['itemtype'], (int) $sheet->fields['items_id']);
      if ($item === null || Loan::isReturned($sheet->fields)) {
         return null;
      }
      $cards = array_column(Assetsign::actionCards($item)['cards'], 'reason', 'type');
      return [
         'itemtype' => $item->getType(),
         'items_id' => $item->getID(),
         'reason'   => (string) $cards[Assetsign::TYPE_RETURN],
      ];
   }

   /**
    * Réservations à remettre : en cours ou à venir sous UPCOMING_DAYS jours, sans fiche en cours.
    *
    * @return list<array{reservations_id: int, item: string, type: string, borrower: string, begin: string,
    *                    end: string, reason: string, url: string}>
    */
   public static function getPickups(): array {
      global $DB;

      $pickups = [];
      $table = Reservation::getTable();
      $items = ReservationItem::getTable();
      $sheets = Assetsign::getTable();
      foreach ($DB->request([
         'SELECT'     => ["$table.id"],
         'FROM'       => $table,
         'INNER JOIN' => [$items => ['ON' => [$items => 'id', $table => 'reservationitems_id']]],
         'LEFT JOIN'  => [
            self::TABLE => ['ON' => [self::TABLE => 'reservations_id', $table => 'id']],
            $sheets     => ['ON' => [$sheets => 'id', self::TABLE => 'plugin_assetsign_assetsigns_id']],
         ],
         'WHERE'      => [
            "$table.end"   => ['>', date('Y-m-d H:i:s')],
            "$table.begin" => ['<=', date('Y-m-d 23:59:59', strtotime('+' . self::UPCOMING_DAYS . ' days'))],
            'OR'           => [
               [self::TABLE . '.id' => null],
               ["$sheets.is_deleted" => 1],
               ["$sheets.status" => self::RELEASING_STATUSES],
            ],
         ] + getEntitiesRestrictCriteria($items, '', '', true),
         'ORDER'      => ["$table.begin ASC", "$table.id ASC"],
         'LIMIT'      => self::LIST_LIMIT,
      ]) as $row) {
         $id = (int) $row['id'];
         $reservation = new Reservation();
         $item = $reservation->can($id, READ) ? self::getItem($reservation) : null;
         if ($item === null || !self::isEnabledFor((int) $item->fields['entities_id'])) {
            continue;
         }
         $pickups[] = [
            'reservations_id' => $id,
            'item'            => (string) $item->getName(),
            'type'            => Assetsign::getItemtypeLabel($item->getType()),
            'borrower'        => User::getFriendlyNameById((int) $reservation->fields['users_id']),
            'begin'           => (string) $reservation->fields['begin'],
            'end'             => (string) $reservation->fields['end'],
            'reason'          => self::unavailableReason($reservation, $item),
            'url'             => self::getFormURL($id),
         ];
      }
      return $pickups;
   }

   /**
    * Prêts en cours lisibles par l'utilisateur, échéance la plus proche en premier (tous les prêts,
    * réservés ou non : c'est le suivi de Loan).
    *
    * @return list<array<string, mixed>>
    */
   public static function getLoans(): array {
      $loans = [];
      $statuses = Assetsign::getStatuses();
      $badges = Assetsign::getStatusBadgeClasses();
      foreach (Loan::findActive([], self::LIST_LIMIT) as $row) {
         $sheet = new Assetsign();
         if (!$sheet->can((int) $row['id'], READ)) {
            continue;
         }
         $until = (string) $row['loan_until'];
         $loans[] = [
            'id'         => (int) $row['id'],
            'item'       => (string) ($sheet->getTargetItem()['name'] ?? ''),
            'type'       => Assetsign::getItemtypeLabel((string) $row['itemtype']),
            'borrower'   => $sheet->getBeneficiaryDisplayName(),
            'until'      => $until,
            'overdue'    => $until < date('Y-m-d'),
            'status'     => $statuses[(int) $row['status']] ?? '',
            'badge'      => $badges[(int) $row['status']] ?? 'bg-secondary-subtle text-secondary-emphasis',
            'url'        => Assetsign::getFormURLWithID((int) $row['id']),
            'tickets_id' => (int) $row['loan_tickets_id'],
            'origin'     => self::getOrigin($sheet),
            'proposal'   => self::returnProposal($sheet),
         ];
      }
      return $loans;
   }

   /** Encadré de Parc > AssetSign > Attributions ; rien tant que la fonction n'est activée nulle part. */
   public static function showPanel(): void {
      if (!self::isAvailable()) {
         return;
      }
      $loans = self::getLoans();
      TemplateRenderer::getInstance()->display('@assetsign/loan_panel.html.twig', [
         'url'     => self::getListURL(),
         'pickups' => count(array_filter(self::getPickups(), static fn (array $p): bool => $p['reason'] === '')),
         'loans'   => count($loans),
         'returns' => count(array_filter($loans, static fn (array $l): bool => $l['proposal'] !== null)),
         'overdue' => count(array_filter($loans, static fn (array $l): bool => $l['overdue'])),
      ]);
   }

   /** Page des prêts (front/loan.php). */
   public static function showList(): void {
      TemplateRenderer::getInstance()->display('@assetsign/loan_list.html.twig', [
         'available'   => self::isAvailable(),
         'can_prepare' => (bool) Session::haveRight(Assetsign::$rightname, UPDATE),
         'pickups'     => self::getPickups(),
         'loans'       => self::getLoans(),
         'days'        => self::UPCOMING_DAYS,
         'limit'       => self::LIST_LIMIT,
         'list_url'    => Assetsign::getSearchURL(),
         'form_url'    => self::front('loan.form.php'),
         'csrf_token'  => Session::getNewCSRFToken(),
      ]);
   }

   /** Page de retrait d'une réservation (front/loan.form.php). */
   public static function showPickup(Reservation $reservation, CommonDBTM $item): void {
      $sheet = self::getSheet($reservation->getID());
      TemplateRenderer::getInstance()->display('@assetsign/loan_form.html.twig', [
         'reservations_id' => $reservation->getID(),
         'summary'         => Assetsign::itemSummary($item),
         'borrower'        => User::getFriendlyNameById((int) $reservation->fields['users_id']),
         'begin'           => (string) $reservation->fields['begin'],
         'end'             => (string) $reservation->fields['end'],
         'return_date'     => self::returnDate($reservation),
         'early'           => (string) $reservation->fields['begin'] > date('Y-m-d H:i:s'),
         'assigned'        => (int) ($item->fields['users_id'] ?? 0) === (int) $reservation->fields['users_id'],
         'sheet_url'       => $sheet !== null && $sheet->can($sheet->getID(), READ) ? $sheet->getLinkURL() : '',
         'has_sheet'       => $sheet !== null,
         'reason'          => $sheet === null ? self::unavailableReason($reservation, $item) : '',
         'form_url'        => self::front('loan.form.php'),
         'list_url'        => self::getListURL(),
         'csrf_token'      => Session::getNewCSRFToken(),
      ]);
   }

   /** Lien vers la fiche de prêt, dans le formulaire de réservation de GLPI. */
   public static function showOnReservation(Reservation $reservation): void {
      $id = (int) $reservation->getID();
      if ($id <= 0 || !Session::haveRight(Assetsign::$rightname, UPDATE) || !$reservation->can($id, READ)) {
         return;
      }
      $item = self::getItem($reservation);
      if ($item === null || !self::isEnabledFor((int) $item->fields['entities_id'])) {
         return;
      }
      $sheet = self::getSheet($id);
      TemplateRenderer::getInstance()->display('@assetsign/loan_reservation.html.twig', [
         'url'       => self::getFormURL($id),
         'has_sheet' => $sheet !== null,
         'sheet_url' => $sheet !== null && $sheet->can($sheet->getID(), READ) ? $sheet->getLinkURL() : '',
      ]);
   }

   /**
    * Réservation d'origine et restitution proposée, pour l'affichage de la fiche.
    *
    * @return array<string, mixed>|null
    */
   public static function getSheetData(Assetsign $sheet): ?array {
      $data = ['origin' => self::getOrigin($sheet), 'proposal' => self::returnProposal($sheet)];

      return $data['origin'] === null && $data['proposal'] === null
         ? null
         : $data + ['sheets_id' => $sheet->getID(), 'form_url' => self::front('loan.form.php')];
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . "` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `reservations_id` int unsigned NOT NULL,
               `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
               `date_creation` timestamp NULL DEFAULT NULL,
               PRIMARY KEY (`id`),
               UNIQUE KEY `reservations_id` (`reservations_id`),
               KEY `plugin_assetsign_assetsigns_id` (`plugin_assetsign_assetsigns_id`),
               KEY `date_creation` (`date_creation`),
               CONSTRAINT `fk_rl_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
