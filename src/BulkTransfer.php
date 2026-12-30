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
use Dropdown;
use User;

/**
 * Issue #380 : passation groupee. Tout le materiel d'un detenteur passe a une autre personne en
 * une fois, en reutilisant la passation directe (#370, Transfer) : une paire de fiches jumelles
 * (restitution du sortant, remise a l'entrant) par entite, le premier materiel en materiel
 * principal et les autres en « materiel remis avec ». L'attribution GLPI ne change donc qu'apres
 * les deux signatures, et chaque materiel recoit son evenement de passeport.
 *
 * Chaque materiel est controle (droit, entite, reglage de l'entite, depart en cours, fiche deja en
 * cours, attestation d'effacement exigee) a l'apercu, puis de nouveau a la validation : un materiel
 * non eligible n'est jamais transfere.
 */
final class BulkTransfer {

   public const REASON_NONE           = '';
   public const REASON_NO_RIGHT       = 'no_right';
   public const REASON_NOT_MANAGED    = 'not_managed';
   public const REASON_DISABLED       = 'disabled';
   public const REASON_DEPARTURE      = 'departure';
   public const REASON_PENDING_SHEET  = 'pending_sheet';
   public const REASON_WIPE_REQUIRED  = 'wipe_required';

   public static function getIcon(): string {
      return Transfer::getIcon();
   }

   public static function getFormURL(): string {
      global $CFG_GLPI;

      return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/bulktransfer.php';
   }

   /** Cle d'un materiel dans le formulaire : « Type:id ». */
   public static function key(string $itemtype, int $itemsId): string {
      return $itemtype . ':' . $itemsId;
   }

   /** Libelle d'une raison d'exclusion, pour l'apercu. */
   public static function reasonLabel(string $reason): string {
      return match ($reason) {
         self::REASON_NO_RIGHT      => __('Vous n\'avez pas le droit de modifier ce matériel.', 'assetsign'),
         self::REASON_NOT_MANAGED   => __('Ce type de matériel n\'est pas géré par AssetSign dans son entité.', 'assetsign'),
         self::REASON_DISABLED      => __('Passation désactivée dans la configuration de l\'entité.', 'assetsign'),
         self::REASON_DEPARTURE     => __('Ce matériel figure dans un dossier de départ en cours.', 'assetsign'),
         self::REASON_PENDING_SHEET => __('Une fiche est déjà en cours pour ce matériel : terminez-la ou annulez-la d\'abord.', 'assetsign'),
         self::REASON_WIPE_REQUIRED => __('Attestation d\'effacement des données exigée avant la réattribution.', 'assetsign'),
         default                    => '',
      };
   }

   /**
    * Raison pour laquelle ce materiel du detenteur ne peut pas etre transfere, REASON_NONE sinon.
    */
   public static function reasonFor(CommonDBTM $item, int $toUsersId): string {
      $itemtype = $item->getType();
      $entitiesId = (int) $item->fields['entities_id'];
      $config = Config::getForEntity($entitiesId);
      if (!$item->can($item->getID(), UPDATE)) {
         return self::REASON_NO_RIGHT;
      }
      if (!in_array($itemtype, $config->getManagedItemtypes(), true)) {
         return self::REASON_NOT_MANAGED;
      }
      if (empty($config->fields['sign_on_reassignment'])) {
         return self::REASON_DISABLED;
      }
      if (Assetsign::isInOpenDeparture($item)) {
         return self::REASON_DEPARTURE;
      }
      if (self::hasPendingSheet($itemtype, $item->getID())) {
         return self::REASON_PENDING_SHEET;
      }
      if (WipeRequirement::check($itemtype, $item->getID(), $entitiesId, Assetsign::TYPE_HANDOVER, $toUsersId) === WipeRequirement::MODE_BLOCK) {
         return self::REASON_WIPE_REQUIRED;
      }
      return self::REASON_NONE;
   }

   /** Fiche encore modifiable pour ce materiel, en materiel principal ou en materiel remis avec. */
   private static function hasPendingSheet(string $itemtype, int $itemsId): bool {
      global $DB;

      $main = $DB->request([
         'SELECT' => ['id'],
         'FROM'   => Assetsign::getTable(),
         'WHERE'  => [
            'itemtype'   => $itemtype,
            'items_id'   => $itemsId,
            'status'     => Assetsign::STATUSES_STILL_EDITABLE,
            'is_deleted' => 0,
         ],
         'LIMIT'  => 1,
      ]);
      return $main->count() > 0 || AssetsignItem::getPendingSheetIdFor($itemtype, $itemsId) !== null;
   }

   /**
    * Apercu : le materiel attribue a $fromUsersId que l'utilisateur courant peut lire, avec pour
    * chacun la raison d'exclusion (REASON_NONE : coche par defaut). Le materiel hors du perimetre de
    * l'utilisateur courant n'est pas liste, seulement compte (« hidden »).
    *
    * @return array{rows: list<array<string, mixed>>, hidden: int}
    */
   public static function preview(int $fromUsersId, int $toUsersId): array {
      $rows = [];
      $hidden = 0;
      if ($fromUsersId <= 0) {
         return ['rows' => $rows, 'hidden' => $hidden];
      }
      foreach (AssignedItems::find($fromUsersId, 0, Config::getAllManageableItemtypes()) as $item) {
         if (!$item->can($item->getID(), READ)) {
            $hidden++;
            continue;
         }
         $reason = self::reasonFor($item, $toUsersId);
         $entitiesId = (int) $item->fields['entities_id'];
         $rows[] = AssignedItems::snapshot($item) + [
            'key'          => self::key($item->getType(), $item->getID()),
            'entities_id'  => $entitiesId,
            'entity_name'  => (string) Dropdown::getDropdownName('glpi_entities', $entitiesId),
            'url'          => $item->getLinkURL(),
            'icon'         => $item::getIcon(),
            'reason'       => $reason,
            'reason_label' => self::reasonLabel($reason),
         ];
      }
      return ['rows' => $rows, 'hidden' => $hidden];
   }

   /**
    * Regroupe les materiels choisis en passations : une par entite, le premier ordinateur (sinon le
    * premier materiel) en materiel principal, les autres en « materiel remis avec » quand leur type
    * le permet et que l'entite attribue le materiel remis avec ; sinon une passation a part.
    *
    * @param list<array{key: string, itemtype: string, entities_id: int}> $rows
    * @param list<string>                                                 $handedTypes            types acceptes en « remis avec »
    * @param list<int>                                                    $entitiesAssigningHanded entites qui attribuent le materiel remis avec
    * @return list<array{primary: string, extras: list<string>}>
    */
   public static function group(array $rows, array $handedTypes, array $entitiesAssigningHanded): array {
      $byEntity = [];
      foreach ($rows as $row) {
         $byEntity[(int) $row['entities_id']][] = $row;
      }

      $groups = [];
      foreach ($byEntity as $entitiesId => $entityRows) {
         if (!in_array($entitiesId, $entitiesAssigningHanded, true)) {
            foreach ($entityRows as $row) {
               $groups[] = ['primary' => $row['key'], 'extras' => []];
            }
            continue;
         }
         $primaryIndex = 0;
         foreach ($entityRows as $index => $row) {
            if ($row['itemtype'] === 'Computer') {
               $primaryIndex = $index;
               break;
            }
         }
         $group = ['primary' => $entityRows[$primaryIndex]['key'], 'extras' => []];
         $alone = [];
         foreach ($entityRows as $index => $row) {
            if ($index === $primaryIndex) {
               continue;
            }
            if (in_array($row['itemtype'], $handedTypes, true)) {
               $group['extras'][] = $row['key'];
            } else {
               $alone[] = ['primary' => $row['key'], 'extras' => []];
            }
         }
         array_push($groups, $group, ...$alone);
      }
      return $groups;
   }

   /**
    * Cree les passations pour les materiels choisis ($keys), apres un nouveau controle de chacun.
    * Rien n'est cree si l'un d'eux n'est plus eligible.
    *
    * @param list<string> $keys
    * @return list<array{return: Assetsign, handover: Assetsign}>
    */
   public static function create(int $fromUsersId, int $toUsersId, array $keys): array {
      $toUser = new User();
      if ($toUsersId <= 0 || !$toUser->getFromDB($toUsersId)) {
         throw new \InvalidArgumentException(__('Le bénéficiaire (utilisateur GLPI) est obligatoire.', 'assetsign'));
      }
      if ($toUsersId === $fromUsersId) {
         throw new \InvalidArgumentException(__('Choisissez une autre personne que le détenteur actuel.', 'assetsign'));
      }
      $keys = array_values(array_unique(array_map('strval', $keys)));
      if ($keys === []) {
         throw new \InvalidArgumentException(__('Cochez au moins un matériel à transférer.', 'assetsign'));
      }

      $eligible = [];
      foreach (self::preview($fromUsersId, $toUsersId)['rows'] as $row) {
         if ($row['reason'] === self::REASON_NONE) {
            $eligible[$row['key']] = $row;
         }
      }
      $selected = [];
      foreach ($keys as $key) {
         if (!isset($eligible[$key])) {
            throw new \RuntimeException(__('Un matériel choisi ne peut plus être transféré (il a changé entre-temps). Vérifiez de nouveau l\'aperçu.', 'assetsign'));
         }
         $selected[] = $eligible[$key];
      }

      $entitiesAssigningHanded = [];
      foreach (array_unique(array_column($selected, 'entities_id')) as $entitiesId) {
         if ((int) (Config::getForEntity((int) $entitiesId)->fields['assign_handed_items'] ?? 1) === 1) {
            $entitiesAssigningHanded[] = (int) $entitiesId;
         }
      }

      $created = [];
      foreach (self::group($selected, AssetsignItem::getAllowedItemtypes(), $entitiesAssigningHanded) as $group) {
         $primary = $eligible[$group['primary']];
         $extras = array_map(
            static fn (string $key): array => ['itemtype' => (string) $eligible[$key]['itemtype'], 'items_id' => (int) $eligible[$key]['items_id']],
            $group['extras']
         );
         $created[] = Assetsign::createTransfer((string) $primary['itemtype'], (int) $primary['items_id'], $toUsersId, $extras);
      }
      return $created;
   }
}
