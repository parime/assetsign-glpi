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
use Consumable;
use ConsumableItem;
use Item_SoftwareLicense;
use Log;
use Migration;
use Profile_User;
use Session;
use SoftwareLicense;
use SoftwareLicense_User;
use User;

/**
 * Issue #557 : licences logicielles et consommables de GLPI sur les fiches de remise et de restitution.
 *
 * L'affectation reste celle de GLPI : `SoftwareLicense_User` pour une licence, `Consumable` donné à une
 * personne pour un consommable. La table du plugin ne garde que la ligne du document (nom figé, quantité)
 * et les affectations natives créées par la fiche, pour ne jamais les refaire et pouvoir les défaire.
 *
 * - Remise : affectation à l'envoi, si la personne qui agit a le droit natif et si le stock le permet.
 *   Sinon la ligne reste sur la fiche et l'écran dit ce qui n'a pas été fait.
 * - Restitution : licences seulement (un consommable ne se rend pas). Le technicien confirme chaque
 *   licence rendue ; elle n'est retirée à la personne qu'à la signature.
 *
 * La clé d'une licence n'est jamais lue ni recopiée ici.
 */
final class SheetSupply {

   public const TABLE = 'glpi_plugin_assetsign_sheetsupplies';

   /** Affectation native d'une ligne de remise. */
   public const STATE_TODO     = 0;
   public const STATE_ASSIGNED = 1;
   public const STATE_NO_RIGHT = 2;
   public const STATE_NO_STOCK = 3;

   private const LIST_LIMIT = 200;

   private const LOCK_ATTEMPTS = 20;

   /** @return list<class-string<CommonDBTM>> types activés pour l'entité */
   public static function getEnabledTypes(int $entitiesId): array {
      $config = Config::getForEntity($entitiesId)->fields;
      return array_values(array_filter([
         empty($config['enable_license_lines']) ? null : SoftwareLicense::class,
         empty($config['enable_consumable_lines']) ? null : ConsumableItem::class,
      ]));
   }

   /**
    * Types que l'on peut ajouter à cette fiche. Une passation (issue #370) n'en prend pas : rien n'y
    * change dans GLPI avant les deux signatures.
    *
    * @return list<class-string<CommonDBTM>>
    */
   public static function getAddableTypes(Assetsign $sheet): array {
      $type = (int) $sheet->fields['type'];
      if (!in_array($type, [Assetsign::TYPE_HANDOVER, Assetsign::TYPE_RETURN], true)
         || (int) $sheet->fields['users_id'] <= 0
         || (int) ($sheet->fields['beneficiary_type'] ?? Assetsign::BENEFICIARY_INTERNAL) !== Assetsign::BENEFICIARY_INTERNAL
         || (int) ($sheet->fields['transfer_peer_id'] ?? 0) > 0) {
         return [];
      }
      $types = self::getEnabledTypes((int) $sheet->fields['entities_id']);
      return $type === Assetsign::TYPE_RETURN ? array_values(array_intersect($types, [SoftwareLicense::class])) : $types;
   }

   /** @return list<array<string, mixed>> lignes de la fiche, libellé de type dans la langue courante */
   public static function getForSheet(int $sheetId): array {
      global $DB;

      $rows = [];
      foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_assetsign_assetsigns_id' => $sheetId], 'ORDER' => 'id']) as $row) {
         $row['type_label'] = self::getTypeLabel((string) $row['itemtype']);
         $rows[] = $row;
      }
      return $rows;
   }

   public static function getTypeLabel(string $itemtype): string {
      return $itemtype === SoftwareLicense::class ? __('Licence logicielle', 'assetsign') : __('Consommable', 'assetsign');
   }

   /**
    * Ajoute une licence ou un consommable à la fiche, puis l'affecte dans GLPI si la fiche est déjà envoyée.
    *
    * @return string|null null si ajouté, sinon le message à afficher
    */
   public static function add(Assetsign $sheet, string $itemtype, int $itemsId, int $quantity = 1): ?string {
      global $DB;

      if (!$sheet->isStillEditable()) {
         return __('Cette fiche est déjà signée : sa liste ne peut plus changer.', 'assetsign');
      }
      if (!in_array($itemtype, self::getAddableTypes($sheet), true)) {
         return __('Ce type d\'élément ne peut pas être ajouté à cette fiche.', 'assetsign');
      }
      $item = new $itemtype();
      if ($itemsId <= 0 || !$item->getFromDB($itemsId) || !$item->can($itemsId, READ)) {
         return __('Élément introuvable ou non visible avec vos droits.', 'assetsign');
      }
      $where = ['plugin_assetsign_assetsigns_id' => $sheet->getID(), 'itemtype' => $itemtype, 'items_id' => $itemsId];
      if (countElementsInTable(self::TABLE, $where) > 0) {
         return __('Cet élément figure déjà sur cette fiche.', 'assetsign');
      }
      $isLicense = $itemtype === SoftwareLicense::class;
      $quantity = $isLicense ? 1 : max(1, $quantity);
      $candidates = self::getCandidates($sheet, $itemtype, $itemsId);
      if ($candidates === []) {
         return (int) $sheet->fields['type'] === Assetsign::TYPE_RETURN
            ? __('Cette licence n\'est pas affectée à cette personne dans GLPI.', 'assetsign')
            : __('Cet élément n\'est plus disponible pour l\'entité de cette fiche (stock épuisé, licence expirée ou réservée à une autre entité).', 'assetsign');
      }
      $available = $candidates[0]['available'];
      if ($available !== null && $quantity > $available) {
         return sprintf(__('Stock insuffisant : %1$d demandé(s), %2$d disponible(s).', 'assetsign'), $quantity, $available);
      }

      $DB->insert(self::TABLE, $where + [
         'quantity' => $quantity,
         'name'     => mb_substr($candidates[0]['name'], 0, 255),
         'details'  => mb_substr($candidates[0]['details'], 0, 255),
      ]);
      self::assign($sheet);
      return null;
   }

   /**
    * Retire une ligne d'une fiche pas encore signée et défait l'affectation native que cette fiche a créée.
    *
    * @return bool false si GLPI garde l'affectation, faute de droit
    */
   public static function remove(Assetsign $sheet, int $lineId): bool {
      global $DB;

      if (!$sheet->isStillEditable()) {
         return true;
      }
      $undone = true;
      foreach (self::getForSheet($sheet->getID()) as $row) {
         if ((int) $row['id'] === $lineId) {
            $undone = self::undo($sheet, $row);
            $DB->delete(self::TABLE, ['id' => $lineId]);
         }
      }
      return $undone;
   }

   /**
    * Remise annulée avant la signature : ce que cette fiche avait affecté revient au stock.
    *
    * @return bool false si GLPI garde au moins une affectation, faute de droit
    */
   public static function undoAll(Assetsign $sheet): bool {
      $undone = true;
      foreach (self::getForSheet($sheet->getID()) as $row) {
         $undone = self::undo($sheet, $row) && $undone;
      }
      return $undone;
   }

   /** Affecte dans GLPI les lignes d'une remise envoyée qui ne le sont pas encore. Sans doublon si relancé. */
   public static function assign(Assetsign $sheet): void {
      if ((int) $sheet->fields['type'] !== Assetsign::TYPE_HANDOVER
         || (int) $sheet->fields['status'] === Assetsign::STATUS_DRAFT
         || !$sheet->isStillEditable()
         || (int) $sheet->fields['users_id'] <= 0) {
         return;
      }
      foreach (self::getForSheet($sheet->getID()) as $row) {
         if ((int) $row['assign_state'] !== self::STATE_ASSIGNED) {
            self::withLock($row, static fn () => self::assignLine((int) $sheet->fields['users_id'], (int) $row['id']));
         }
      }
   }

   /** @return list<string> ce que GLPI n'a pas enregistré, en clair */
   public static function getWarnings(Assetsign $sheet): array {
      if ((int) $sheet->fields['type'] !== Assetsign::TYPE_HANDOVER || (int) $sheet->fields['status'] === Assetsign::STATUS_DRAFT) {
         return [];
      }
      $warnings = [];
      foreach (self::getForSheet($sheet->getID()) as $row) {
         $message = match ((int) $row['assign_state']) {
            self::STATE_ASSIGNED => null,
            self::STATE_NO_RIGHT => __('« %s » figure sur la fiche, mais n\'a pas été affecté dans GLPI : votre profil n\'a pas le droit de modifier les licences ou les consommables.', 'assetsign'),
            self::STATE_NO_STOCK => __('« %s » figure sur la fiche, mais n\'a pas été affecté dans GLPI : il n\'y en a plus assez en stock.', 'assetsign'),
            default              => __('« %s » figure sur la fiche, mais n\'a pas encore été affecté dans GLPI.', 'assetsign'),
         };
         if ($message !== null) {
            $warnings[] = sprintf($message, $row['name']);
         }
      }
      return $warnings;
   }

   public static function getUndoRefusedMessage(): string {
      return __('Une licence ou un consommable de cette fiche reste affecté à la personne dans GLPI : votre profil n\'a pas le droit de le retirer.', 'assetsign');
   }

   public static function showWarnings(Assetsign $sheet): void {
      foreach (self::getWarnings($sheet) as $warning) {
         Session::addMessageAfterRedirect(htmlescape($warning), false, WARNING);
      }
   }

   /** Une restitution reprend les licences de la remise que la personne a toujours dans GLPI, à confirmer. */
   public static function copyFromHandover(Assetsign $return, int $handoverId): int {
      global $DB;

      $handover = new Assetsign();
      if (!in_array(SoftwareLicense::class, self::getAddableTypes($return), true)
         || !$handover->getFromDB($handoverId)
         || (int) $handover->fields['users_id'] !== (int) $return->fields['users_id']) {
         return 0;
      }
      $present = array_column(self::getForSheet($return->getID()), 'items_id');
      $copied = 0;
      foreach (self::getForSheet($handoverId) as $row) {
         if ($row['itemtype'] !== SoftwareLicense::class
            || in_array($row['items_id'], $present)
            || self::findLicenseLinks((int) $row['items_id'], (int) $return->fields['users_id']) === []) {
            continue;
         }
         $DB->insert(self::TABLE, [
            'plugin_assetsign_assetsigns_id' => $return->getID(),
            'itemtype'                       => SoftwareLicense::class,
            'items_id'                       => (int) $row['items_id'],
            'name'                           => $row['name'],
            'details'                        => $row['details'],
         ]);
         $copied++;
      }
      return $copied;
   }

   /**
    * Confirmation du technicien : licences rendues. Rien ne change dans GLPI avant la signature. La
    * personne qui confirme est retenue seulement si elle a le droit natif de retirer la licence.
    *
    * @param list<int> $returnedIds
    * @return list<string> licences qui ne seront pas libérées, faute de droit
    */
   public static function confirmReturn(Assetsign $sheet, array $returnedIds): array {
      global $DB;

      if ((int) $sheet->fields['type'] !== Assetsign::TYPE_RETURN || !$sheet->isStillEditable()) {
         throw new \RuntimeException(__('Le contrôle du retour n\'est plus modifiable sur cette feuille.', 'assetsign'));
      }
      $refused = [];
      foreach (self::getForSheet($sheet->getID()) as $row) {
         $isReturned = in_array((int) $row['id'], $returnedIds, true);
         $confirmedBy = 0;
         if ($isReturned) {
            $confirmedBy = (int) $row['users_id_release'];
            if ($confirmedBy <= 0 && self::canUnlink((int) $row['items_id'], (int) $sheet->fields['users_id'])) {
               $confirmedBy = (int) Session::getLoginUserID();
            }
            if ($confirmedBy <= 0) {
               $refused[] = (string) $row['name'];
            }
         }
         $DB->update(self::TABLE, ['is_returned' => (int) $isReturned, 'users_id_release' => $confirmedBy], ['id' => (int) $row['id']]);
      }
      return $refused;
   }

   /**
    * Restitution signée : les licences confirmées sont retirées à la personne. Le signataire n'a souvent
    * aucun droit : ce sont ceux de la personne qui a confirmé qui comptent, revérifiés maintenant.
    */
   public static function onSigned(Assetsign $sheet): int {
      global $DB;

      if ((int) $sheet->fields['type'] !== Assetsign::TYPE_RETURN || (int) $sheet->fields['users_id'] <= 0) {
         return 0;
      }
      $released = 0;
      foreach (self::getForSheet($sheet->getID()) as $row) {
         $confirmedBy = (int) $row['users_id_release'];
         $license = new SoftwareLicense();
         if ((int) $row['is_returned'] !== 1 || !empty($row['date_released'])
            || !$license->getFromDB((int) $row['items_id'])
            || !self::userCanUpdate($confirmedBy, $license)) {
            continue;
         }
         foreach (self::findLicenseLinks($license->getID(), (int) $sheet->fields['users_id']) as $linkId) {
            (new SoftwareLicense_User())->delete(['id' => $linkId], true);
         }
         $DB->update(self::TABLE, ['date_released' => date('Y-m-d H:i:s')], ['id' => (int) $row['id']]);
         $message = sprintf(
            __('Restitution n° %1$s signée : licence « %2$s » libérée (retour confirmé par %3$s)', 'assetsign'),
            Assetsign::displayReference($sheet->fields),
            $row['name'],
            getUserName($confirmedBy)
         );
         foreach ([[$license->getID(), SoftwareLicense::class], [$sheet->getID(), Assetsign::class]] as [$id, $type]) {
            Log::history($id, $type, ['0', '', $message], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);
         }
         $released++;
      }
      return $released;
   }

   /**
    * Ce que l'on peut ajouter à la fiche : à la remise, licences et consommables utilisables dans son
    * entité et encore disponibles ; à la restitution, licences affectées à la personne.
    *
    * @return list<array{itemtype: string, items_id: int, name: string, details: string, available: int|null}>
    *         available : null si illimité
    */
   public static function getCandidates(Assetsign $sheet, string $itemtype, int $onlyId = 0): array {
      global $DB;

      if (!in_array($itemtype, self::getAddableTypes($sheet), true) || !$itemtype::canView()) {
         return [];
      }
      $isLicense = $itemtype === SoftwareLicense::class;
      $isReturn = (int) $sheet->fields['type'] === Assetsign::TYPE_RETURN;
      $table = $itemtype::getTable();
      $held = $isLicense ? self::getLicenseIdsOf((int) $sheet->fields['users_id']) : [];
      $listed = $onlyId > 0 ? [] : array_column(
         array_filter(self::getForSheet($sheet->getID()), static fn (array $row): bool => $row['itemtype'] === $itemtype),
         'items_id'
      );

      $where = ["$table.is_deleted" => 0];
      if ($isReturn) {
         if ($held === []) {
            return [];
         }
         $where["$table.id"] = $held;
      } else {
         $where += getEntitiesRestrictCriteria($table, '', (int) $sheet->fields['entities_id'], true);
         if ($isLicense) {
            $where["$table.is_template"] = 0;
            $where[] = ['OR' => [["$table.expire" => null], ["$table.expire" => ['>=', date('Y-m-d')]]]];
         }
      }
      if ($onlyId > 0) {
         $where[] = ["$table.id" => $onlyId];
      }
      if ($listed !== []) {
         $where[] = ['NOT' => ["$table.id" => $listed]];
      }

      $used = $isReturn ? [] : self::countUsed($itemtype);
      $candidates = [];
      foreach ($DB->request(['FROM' => $table, 'WHERE' => $where, 'ORDER' => "$table.name"]) as $row) {
         if (!Session::haveAccessToEntity((int) $row['entities_id'], (bool) $row['is_recursive'])) {
            continue;
         }
         $id = (int) $row['id'];
         $available = null;
         if (!$isReturn && !$isLicense) {
            $available = $used[$id] ?? 0;
         } else if (!$isReturn && !in_array($id, $held, true) && (int) $row['number'] !== -1 && empty($row['allow_overquota'])) {
            $available = max(0, (int) $row['number'] - ($used[$id] ?? 0));
         }
         if ($available === 0) {
            continue;
         }
         $candidates[] = [
            'itemtype'  => $itemtype,
            'items_id'  => $id,
            'name'      => (string) ($row['name'] ?? '') !== '' ? (string) $row['name'] : '#' . $id,
            'details'   => $isLicense ? self::describeLicense($row) : (string) ($row['ref'] ?? ''),
            'available' => $available,
         ];
         if (count($candidates) >= self::LIST_LIMIT) {
            break;
         }
      }
      return $candidates;
   }

   /** @return array<string, mixed> données de la section « Licences et consommables » de la fiche */
   public static function getDisplayData(Assetsign $sheet): array {
      $types = self::getAddableTypes($sheet);
      $candidates = [];
      $hidden = [];
      if ($sheet->isStillEditable()) {
         foreach ($types as $itemtype) {
            if ($itemtype::canView()) {
               $candidates[self::getTypeLabel($itemtype)] = self::getCandidates($sheet, $itemtype);
            } else {
               $hidden[] = self::getTypeLabel($itemtype);
            }
         }
      }
      $rows = self::getForSheet($sheet->getID());
      return [
         'enabled'        => $types !== [] || $rows !== [],
         'can_add'        => $types !== [],
         'has_quantity'   => in_array(ConsumableItem::class, $types, true),
         'lines'          => $rows,
         'candidates'     => array_filter($candidates),
         'hidden_types'   => $hidden,
         // Bouton « Affecter dans GLPI » : remise envoyée dont une ligne n'est pas affectée.
         'can_assign'     => $sheet->isStillEditable() && self::getWarnings($sheet) !== [],
      ];
   }

   /**
    * Licences d'un dossier de départ : lignes de ses fiches, et licences que la personne a encore dans
    * GLPI si l'entité demande ce contrôle (null sinon).
    *
    * @return array{lines: list<array<string, mixed>>, remaining: list<string>|null}
    */
   public static function getForDeparture(Departure $departure): array {
      $lines = [];
      foreach ($departure->getChildren() as $child) {
         foreach ((int) $child['status'] === Assetsign::STATUS_CANCELLED ? [] : self::getForSheet((int) $child['id']) as $row) {
            $lines[] = $row;
         }
      }
      return ['lines' => $lines, 'remaining' => self::getRemainingLicenses($departure->fields)];
   }

   /**
    * @param array<string, mixed> $departure champs du dossier
    * @return list<string>|null noms des licences encore affectées ; null si le contrôle est désactivé
    */
   public static function getRemainingLicenses(array $departure): ?array {
      global $DB;

      if (empty(Config::getForEntity((int) $departure['entities_id'])->fields['departure_check_licenses'])
         || (int) $departure['status'] === DepartureLogic::STATUS_CANCELLED) {
         return null;
      }
      $ids = self::getLicenseIdsOf((int) $departure['users_id']);
      if ($ids === []) {
         return [];
      }
      return array_map(
         'strval',
         array_column(iterator_to_array($DB->request(['SELECT' => ['name'], 'FROM' => SoftwareLicense::getTable(), 'WHERE' => ['id' => $ids, 'is_deleted' => 0], 'ORDER' => 'name']), false), 'name')
      );
   }

   /**
    * Passeport : licences et consommables de chaque fiche de la frise.
    *
    * @param array<int|string, array<string, mixed>> $events
    */
   public static function attachToEvents(array &$events): void {
      foreach ($events as &$event) {
         if (($event['source_itemtype'] ?? null) === Assetsign::class) {
            $event['supplies'] = self::getForSheet((int) $event['source_items_id']);
         }
      }
      unset($event);
   }

   /** Affecte une ligne, relue sous verrou : une autre requête a pu la traiter entre-temps. */
   private static function assignLine(int $usersId, int $lineId): void {
      global $DB;

      $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $lineId]])->current();
      if (!$row || (int) $row['assign_state'] === self::STATE_ASSIGNED) {
         return;
      }
      $nativeIds = self::decodeIds($row);
      $state = $row['itemtype'] === SoftwareLicense::class
         ? self::giveLicense((int) $row['items_id'], $usersId, $nativeIds)
         : self::giveConsumables((int) $row['items_id'], $usersId, (int) $row['quantity'], $nativeIds);
      $DB->update(self::TABLE, ['assign_state' => $state, 'native_ids' => json_encode($nativeIds)], ['id' => $lineId]);
   }

   /** @param list<int> $nativeIds complété avec l'affectation créée */
   private static function giveLicense(int $licenseId, int $usersId, array &$nativeIds): int {
      if (self::findLicenseLinks($licenseId, $usersId) !== []) {
         return self::STATE_ASSIGNED; // déjà affectée dans GLPI : rien à refaire
      }
      $license = new SoftwareLicense();
      $link = new SoftwareLicense_User();
      $input = ['softwarelicenses_id' => $licenseId, 'users_id' => $usersId];
      if (!$license->getFromDB($licenseId) || !$link->can(-1, CREATE, $input)) {
         return self::STATE_NO_RIGHT;
      }
      // GLPI ne compte que les matériels des entités de la session : le total de toutes les entités
      // est vérifié ici, pour ne jamais dépasser le nombre de licences.
      if ((int) $license->fields['number'] !== -1 && empty($license->fields['allow_overquota'])
         && SoftwareLicense_User::countForLicense($licenseId) + Item_SoftwareLicense::countForLicense($licenseId, -1) >= (int) $license->fields['number']) {
         return self::STATE_NO_STOCK;
      }
      $id = (int) $link->add($input);
      if ($id <= 0) {
         return self::STATE_NO_STOCK;
      }
      $nativeIds[] = $id;
      return self::STATE_ASSIGNED;
   }

   /** @param list<int> $nativeIds complété avec les unités sorties du stock */
   private static function giveConsumables(int $consumableItemId, int $usersId, int $quantity, array &$nativeIds): int {
      global $DB;

      $missing = $quantity - count($nativeIds);
      if ($missing <= 0) {
         return self::STATE_ASSIGNED;
      }
      $units = array_column(iterator_to_array($DB->request([
         'SELECT' => ['id'],
         'FROM'   => Consumable::getTable(),
         'WHERE'  => ['consumableitems_id' => $consumableItemId, 'date_out' => null],
         'ORDER'  => 'id',
         'LIMIT'  => $missing,
      ]), false), 'id');
      if (count($units) < $missing) {
         return self::STATE_NO_STOCK; // tout ou rien : la quantité de la fiche est celle du stock
      }
      foreach ($units as $id) {
         $consumable = new Consumable();
         if (!$consumable->can((int) $id, UPDATE) || !$consumable->out((int) $id, User::class, $usersId)) {
            return self::STATE_NO_RIGHT;
         }
         $nativeIds[] = (int) $id;
      }
      return self::STATE_ASSIGNED;
   }

   /**
    * Défait les affectations natives créées par cette ligne, si elles sont toujours celles de la personne.
    *
    * @param array<string, mixed> $row
    */
   private static function undo(Assetsign $sheet, array $row): bool {
      global $DB;

      $usersId = (int) $sheet->fields['users_id'];
      $left = [];
      foreach (self::decodeIds($row) as $id) {
         if ($row['itemtype'] === SoftwareLicense::class) {
            $link = new SoftwareLicense_User();
            if ($link->getFromDB($id) && (int) $link->fields['users_id'] === $usersId
               && !($link->can($id, PURGE) && $link->delete(['id' => $id], true))) {
               $left[] = $id;
            }
            continue;
         }
         $consumable = new Consumable();
         if ($consumable->getFromDB($id) && !empty($consumable->fields['date_out'])
            && $consumable->fields['itemtype'] === User::class && (int) $consumable->fields['items_id'] === $usersId
            && !($consumable->can($id, UPDATE) && $consumable->backToStock(['id' => $id]))) {
            $left[] = $id;
         }
      }
      $DB->update(self::TABLE, [
         'native_ids'   => json_encode($left),
         'assign_state' => $left === [] ? self::STATE_TODO : (int) $row['assign_state'],
      ], ['id' => (int) $row['id']]);
      return $left === [];
   }

   /** Verrou par licence ou consommable : deux envois simultanés ne prennent pas la même unité. */
   private static function withLock(array $row, callable $callback): void {
      global $DB;

      $name = 'assetsign_supply_' . $row['itemtype'] . '_' . $row['items_id'];
      for ($attempt = 0; $attempt < self::LOCK_ATTEMPTS; $attempt++) {
         if ($DB->getLock($name)) {
            try {
               $callback();
            } finally {
               $DB->releaseLock($name);
            }
            return;
         }
         usleep(100000);
      }
   }

   /** @return list<int> */
   private static function decodeIds(array $row): array {
      return array_values(array_map('intval', (array) json_decode((string) ($row['native_ids'] ?? ''), true)));
   }

   /** @return list<int> lignes natives SoftwareLicense_User de cette personne pour cette licence */
   private static function findLicenseLinks(int $licenseId, int $usersId): array {
      global $DB;

      return array_map('intval', array_column(iterator_to_array($DB->request([
         'SELECT' => ['id'],
         'FROM'   => SoftwareLicense_User::getTable(),
         'WHERE'  => ['softwarelicenses_id' => $licenseId, 'users_id' => $usersId],
      ]), false), 'id'));
   }

   /** @return list<int> */
   private static function getLicenseIdsOf(int $usersId): array {
      global $DB;

      return array_map('intval', array_column(iterator_to_array($DB->request([
         'SELECT'   => ['softwarelicenses_id'],
         'DISTINCT' => true,
         'FROM'     => SoftwareLicense_User::getTable(),
         'WHERE'    => ['users_id' => $usersId],
      ]), false), 'softwarelicenses_id'));
   }

   /** @return array<int, int> licences : affectations par licence ; consommables : unités en stock */
   private static function countUsed(string $itemtype): array {
      global $DB;

      $sources = $itemtype === SoftwareLicense::class
         ? [
            [SoftwareLicense_User::getTable(), 'softwarelicenses_id', []],
            [Item_SoftwareLicense::getTable(), 'softwarelicenses_id', ['is_deleted' => 0]],
         ]
         : [[Consumable::getTable(), 'consumableitems_id', ['date_out' => null]]];
      $counts = [];
      foreach ($sources as [$table, $key, $where]) {
         foreach ($DB->request(['SELECT' => [$key], 'COUNT' => 'cpt', 'FROM' => $table, 'WHERE' => $where, 'GROUPBY' => $key]) as $row) {
            $counts[(int) $row[$key]] = ($counts[(int) $row[$key]] ?? 0) + (int) $row['cpt'];
         }
      }
      return $counts;
   }

   /** Logiciel et version, jamais la clé. */
   private static function describeLicense(array $row): string {
      $parts = [];
      foreach (['glpi_softwares' => ['softwares_id'], 'glpi_softwareversions' => ['softwareversions_id_use', 'softwareversions_id_buy']] as $table => $columns) {
         foreach ($columns as $column) {
            if ((int) ($row[$column] ?? 0) > 0) {
               $parts[] = \Dropdown::getDropdownName($table, (int) $row[$column], false, true, false, '');
               break;
            }
         }
      }
      return implode(' ', array_filter($parts));
   }

   private static function canUnlink(int $licenseId, int $usersId): bool {
      $links = self::findLicenseLinks($licenseId, $usersId);
      return $links !== [] && (new SoftwareLicense_User())->can($links[0], PURGE);
   }

   private static function userCanUpdate(int $usersId, SoftwareLicense $license): bool {
      $user = new User();
      return $usersId > 0 && $user->getFromDB($usersId)
         && !empty($user->fields['is_active']) && empty($user->fields['is_deleted'])
         && in_array(
            $license->getEntityID(),
            array_map('intval', Profile_User::getUserEntitiesForRight($usersId, SoftwareLicense::$rightname, UPDATE)),
            true
         );
   }

   public static function install(Migration $migration): void {
      global $DB;

      if (!$DB->tableExists(self::TABLE)) {
         $migration->displayMessage('Création de la table ' . self::TABLE);
         $DB->doQuery('CREATE TABLE `' . self::TABLE . "` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
               `itemtype` varchar(100) NOT NULL,
               `items_id` int unsigned NOT NULL,
               `quantity` int unsigned NOT NULL DEFAULT 1,
               `name` varchar(255) NOT NULL DEFAULT '',
               `details` varchar(255) NOT NULL DEFAULT '',
               `assign_state` tinyint NOT NULL DEFAULT 0,
               `native_ids` text,
               `is_returned` tinyint NOT NULL DEFAULT 0,
               `users_id_release` int unsigned NOT NULL DEFAULT 0,
               `date_released` timestamp NULL DEFAULT NULL,
               PRIMARY KEY (`id`),
               UNIQUE KEY `unicity` (`plugin_assetsign_assetsigns_id`,`itemtype`,`items_id`),
               KEY `item` (`itemtype`,`items_id`),
               KEY `users_id_release` (`users_id_release`),
               CONSTRAINT `fk_ss_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
