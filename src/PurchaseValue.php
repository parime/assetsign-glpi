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

use Infocom;

/**
 * Issue #631 : valeur d'achat du matériel (onglet Gestion de GLPI) montrée à la personne qui le détient,
 * dans « Mes équipements » et à la signature d'une campagne. Option de l'entité de la personne ou de la
 * campagne, désactivée par défaut ; la devise est celle de l'entité du matériel. Sans valeur : rien.
 */
final class PurchaseValue
{
   public static function isShownFor(int $entitiesId): bool {
       return !empty(Config::getForEntity($entitiesId)->fields['show_purchase_value']);
   }

   /**
    * Ajoute « purchase_value » (nombre) et « purchase_label » (montant avec devise, vide sans valeur).
    *
    * @param list<array<string, mixed>> $items lignes avec itemtype et items_id
    * @return list<array<string, mixed>>
    */
   public static function add(array $items): array {
       $values = self::read($items);
       return array_map(static function (array $item) use ($values): array {
           $value = $values[$item['itemtype']][$item['items_id']] ?? 0.0;
           return [
               'purchase_value' => $value,
               'purchase_label' => $value > 0 ? self::label($item, $value) : '',
           ] + $item;
       }, $items);
   }

   /** @param array<string, mixed> $item */
   private static function label(array $item, float $value): string {
       $object = getItemForItemtype((string) $item['itemtype']);
       $entitiesId = $object !== false && $object->getFromDB((int) $item['items_id']) ? $object->getEntityID() : 0;
       return Config::getForEntity($entitiesId)->formatAmount($value);
   }

   /**
    * @param list<array<string, mixed>> $items
    * @return array<string, array<int, float>>
    */
   private static function read(array $items): array {
       global $DB;

       $ids = [];
      foreach ($items as $item) {
          $ids[(string) $item['itemtype']][] = (int) $item['items_id'];
      }
       $values = [];
      foreach ($ids as $itemtype => $itemIds) {
         foreach ($DB->request([
                 'SELECT' => ['items_id', 'value'],
                 'FROM'   => Infocom::getTable(),
                 'WHERE'  => ['itemtype' => $itemtype, 'items_id' => $itemIds],
             ]) as $row
         ) {
             $values[$itemtype][(int) $row['items_id']] = (float) $row['value'];
         }
      }
       return $values;
   }
}
