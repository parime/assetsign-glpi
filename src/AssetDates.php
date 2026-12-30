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
use Infocom;
use Profile_User;
use Session;

/**
 * Issue #508 : date de mise en service et date du dernier inventaire physique (champs natifs de
 * l'onglet Gestion, Infocom::use_date et Infocom::inventory_date) posees par une attribution signee,
 * une restitution signee ou un scan d'inventaire physique. Deux reglages par entite du materiel,
 * desactives par defaut (Config::fill_use_date, Config::fill_inventory_date).
 *
 * Droits : rien n'est ecrit sans une personne qui a le droit de modifier ce materiel ET ses
 * informations financieres. Au scan, c'est la personne connectee. A la signature, le beneficiaire est
 * souvent en libre-service : c'est alors le technicien de la fiche (users_id_tech) dont les droits
 * sont verifies dans l'entite du materiel. Le signataire ne recoit aucun droit.
 */
class AssetDates
{
    /** Fiche qui vient d'etre signee, en ligne, sur place ou sur papier (Assetsign::post_updateItem()). */
   public static function onSigned(Assetsign $sheet): void {
       $type = (int) $sheet->fields['type'];
      if (!in_array($type, [Assetsign::TYPE_HANDOVER, Assetsign::TYPE_RETURN], true)) {
          return;
      }
       $isHandover = $type === Assetsign::TYPE_HANDOVER;
       $technicianId = (int) ($sheet->fields['users_id_tech'] ?? 0);
       // Fiche papier : la date de la signature, pas celle ou le scan a ete joint.
       $date = (int) $sheet->fields['status'] === Assetsign::STATUS_SIGNED_ON_PAPER && !empty($sheet->fields['paper_signature_date'])
           ? substr((string) $sheet->fields['paper_signature_date'], 0, 10)
           : date('Y-m-d');

       self::write((string) $sheet->fields['itemtype'], (int) $sheet->fields['items_id'], $date, $isHandover, $technicianId);
      foreach (AssetsignItem::getForAssetsign($sheet->getID()) as $row) {
         if ($isHandover || (int) $row['return_state'] !== AssetsignItem::RETURN_MISSING) {
             self::write((string) $row['itemtype'], (int) $row['items_id'], $date, $isHandover, $technicianId);
         }
      }
       // Remplacement (issue #538) : la meme signature vaut restitution de l'ancien materiel.
       $replacement = Replacement::getForSheet($sheet->getID());
      if ($replacement !== null) {
          self::write((string) $replacement['old_itemtype'], (int) $replacement['old_items_id'], $date, false, $technicianId);
      }
   }

    /** Materiel trouve par un scan d'inventaire physique : droits de la personne connectee. */
   public static function onScan(string $itemtype, int $itemsId): void {
       self::write($itemtype, $itemsId, date('Y-m-d'), false, 0);
   }

    /**
     * Jamais bloquant pour la signature ou le scan : un echec est journalise.
     *
     * @param bool $inService vrai a l'attribution : pose aussi la date de mise en service
     */
   private static function write(string $itemtype, int $itemsId, string $date, bool $inService, int $technicianId): void {
      try {
         if (!is_a($itemtype, CommonDBTM::class, true) || !Infocom::canApplyOn($itemtype)) {
             return;
         }
          $item = new $itemtype();
         if (!$item->getFromDB($itemsId) || !empty($item->fields['is_deleted'])) {
             return;
         }
          $infocom = new Infocom();
          $exists = $infocom->getFromDBforDevice($itemtype, $itemsId);
          $dates = self::datesToWrite($item, $infocom, $date, $inService);
         if ($dates === [] || !self::isAllowed($item, $exists ? UPDATE : CREATE, $technicianId)) {
             return;
         }
          // Ligne creee vide puis mise a jour : GLPI trace ainsi chaque date dans l'historique du materiel.
         if ($exists || $infocom->add(['itemtype' => $itemtype, 'items_id' => $itemsId])) {
             $infocom->update(['id' => $infocom->getID()] + $dates);
         }
      } catch (\Throwable $e) {
          \Toolbox::logInFile('assetsign', sprintf("Dates de l'onglet Gestion de %s #%d : %s\n", $itemtype, $itemsId, $e->getMessage()), true);
      }
   }

    /** @return array<string, string> champs d'Infocom a ecrire selon les reglages de l'entite du materiel */
   private static function datesToWrite(CommonDBTM $item, Infocom $infocom, string $date, bool $inService): array {
       $config = Config::getForEntity($item->getEntityID());
       $dates = [];
      if ($inService && !empty($config->fields['fill_use_date']) && empty($infocom->fields['use_date'])) {
          $dates['use_date'] = $date;
      }
      if (!empty($config->fields['fill_inventory_date'])
          && $date > substr((string) ($infocom->fields['inventory_date'] ?? ''), 0, 10)) {
          $dates['inventory_date'] = $date;
      }
       return $dates;
   }

    /** La personne connectee, sinon le technicien de la fiche, a-t-elle les deux droits sur ce materiel ? */
   private static function isAllowed(CommonDBTM $item, int $infocomRight, int $technicianId): bool {
      if (Session::haveRight(Infocom::$rightname, $infocomRight) && $item->can($item->getID(), UPDATE)) {
          return true;
      }
       $technician = new \User();
      if ($technicianId <= 0 || !$technician->getFromDB($technicianId)
          || empty($technician->fields['is_active']) || !empty($technician->fields['is_deleted'])) {
          return false;
      }
      foreach ([[$item::$rightname, UPDATE], [Infocom::$rightname, $infocomRight]] as [$rightname, $right]) {
          $entities = array_map('intval', Profile_User::getUserEntitiesForRight($technicianId, $rightname, $right));
         if (!in_array($item->getEntityID(), $entities, true)) {
             return false;
         }
      }
       return true;
   }
}
