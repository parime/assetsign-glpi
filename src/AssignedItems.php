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

/**
 * Matériels gérés par assetsign actuellement affectés à une personne (champ natif `users_id`
 * de chaque type géré par l'entité). Partagé par le départ d'un salarié (issue #157, Departure)
 * et l'attestation annuelle de détention (issue #158, Campaign/Attestation).
 */
final class AssignedItems
{
   /**
    * Issue #380 : $itemtypes remplace les types geres par l'entite (passation groupee : tous les
    * types gerables, le reglage de l'entite de chaque materiel etant verifie ensuite).
    *
    * @param list<string>|null $itemtypes
    * @return list<CommonDBTM>
    */
   public static function find(int $usersId, int $entitiesId, ?array $itemtypes = null): array {
       global $DB;

       $items = [];
      foreach (self::criteria([$usersId], $itemtypes ?? Config::getForEntity($entitiesId)->getManagedItemtypes()) as $itemtype => $criteria) {
         foreach ($DB->request(['SELECT' => ['id'], 'ORDER' => 'id'] + $criteria) as $row) {
             $item = new $itemtype();
            if ($item->getFromDB((int) $row['id'])) {
                $items[] = $item;
            }
         }
      }

       return $items;
   }

   /**
    * Table et filtre du matériel affecté à ces personnes, par type de matériel.
    *
    * @param list<int> $usersIds
    * @param array<string> $itemtypes
    * @return array<class-string<CommonDBTM>, array{FROM: string, WHERE: array<mixed>}>
    */
   private static function criteria(array $usersIds, array $itemtypes): array {
       global $DB;

       $criteria = [];
      foreach ($itemtypes as $itemtype) {
         if (!is_subclass_of($itemtype, CommonDBTM::class)) {
             continue;
         }
          $table = $itemtype::getTable();
         if (!$DB->fieldExists($table, 'users_id')) {
             continue;
         }
          // Actifs personnalises : une seule table pour toutes les definitions, filtrer sur la sienne.
          $where = array_merge(['users_id' => $usersIds], $itemtype::getSystemSQLCriteria());
         foreach (['is_deleted', 'is_template'] as $flag) {
            if ($DB->fieldExists($table, $flag)) {
               $where[$flag] = 0;
            }
         }
          $criteria[$itemtype] = ['FROM' => $table, 'WHERE' => $where];
      }
       return $criteria;
   }

   /**
    * Issue #633 : parmi ces personnes, celles qui ont au moins un matériel géré par l'entité, en une
    * requête par type de matériel.
    *
    * @param list<int> $usersIds
    * @return list<int> dans l'ordre reçu
    */
   public static function holders(array $usersIds, int $entitiesId): array {
       global $DB;

       $holders = [];
      if ($usersIds === []) {
          return [];
      }
      foreach (self::criteria($usersIds, Config::getForEntity($entitiesId)->getManagedItemtypes()) as $criteria) {
         foreach ($DB->request(['SELECT' => ['users_id'], 'DISTINCT' => true] + $criteria) as $row) {
             $holders[(int) $row['users_id']] = true;
         }
      }
       return array_values(array_filter($usersIds, static fn (int $id): bool => isset($holders[$id])));
   }

   /**
    * Issue #628 : matériel actuel de plusieurs personnes, en une requête par type de matériel. Même
    * contenu et même ordre que find() puis snapshot().
    *
    * @param list<int> $usersIds
    * @return array<int, list<array{itemtype: string, items_id: int, type_label: string, name: string, serial: string, otherserial: string}>>
    *     par personne ; une personne sans matériel n'y figure pas
    */
   public static function snapshotsByUser(array $usersIds, int $entitiesId): array {
       global $DB;

       $snapshots = [];
      if ($usersIds === []) {
          return [];
      }
      foreach (self::criteria($usersIds, Config::getForEntity($entitiesId)->getManagedItemtypes()) as $itemtype => $criteria) {
         foreach ($DB->request(['ORDER' => 'id'] + $criteria) as $row) {
             $item = new $itemtype();
             $item->fields = $row;
             $snapshots[(int) $row['users_id']][] = self::snapshot($item);
         }
      }
       return $snapshots;
   }

   /**
    * Instantané affichable/archivable d'un matériel (liste figée d'une attestation, PDF).
    *
    * @return array{itemtype: string, items_id: int, type_label: string, name: string, serial: string, otherserial: string}
    */
   public static function snapshot(CommonDBTM $item): array {
       return [
           'itemtype'    => $item->getType(),
           'items_id'    => $item->getID(),
           'type_label'  => Assetsign::getItemtypeLabel($item->getType()),
           'name'        => (string) ($item->fields['name'] ?? ('#' . $item->getID())),
           'serial'      => (string) ($item->fields['serial'] ?? ''),
           'otherserial' => (string) ($item->fields['otherserial'] ?? ''),
       ];
   }
}
