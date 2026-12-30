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

/**
 * Issue #611 : rapprochement du matériel d'une personne ou d'un lieu et des lignes de son profil de
 * dotation. Calcul pur, sans base.
 *
 * Un matériel ne répond qu'à une ligne : celle de son type précis d'abord (« Ordinateur : Portable »),
 * puis, une fois celle-ci pourvue, celle de tous les types (« Ordinateur : tous les types »). Ce qui ne
 * répond à aucune ligne, ou dépasse la quantité attendue, est en trop. Un matériel n'ayant qu'un type,
 * cet ordre donne toujours le plus grand nombre de lignes pourvues.
 */
final class EquipmentMatch
{
   /**
    * Lignes avec leur quantité trouvée, et surplus par type. Dans un surplus, `items` donne tous les
    * matériels parmi lesquels `quantity` sont en trop : rien ne dit lequel garder.
    *
    * @param list<array{itemtype: string, types_id: int, quantity: int}> $lines
    * @param list<array{itemtype: string, types_id: int, id: int, name: string, visible: bool}> $items
    * @return array{
    *     lines: list<array{itemtype: string, types_id: int, quantity: int, found: int}>,
    *     surplus: list<array{itemtype: string, types_id: int, quantity: int, items: list<array{itemtype: string, types_id: int, id: int, name: string, visible: bool}>}>
    * }
    */
   public static function compute(array $lines, array $items): array {
      $byType = [];
      foreach ($items as $item) {
         $byType[$item['itemtype']][$item['types_id']][] = $item;
      }
      $left = array_map(static fn (array $types): array => array_map('count', $types), $byType);

      // Types précis d'abord, puis « tous les types ».
      foreach ([false, true] as $generic) {
         foreach ($lines as $index => $line) {
            if (($line['types_id'] === 0) !== $generic) {
               continue;
            }
            $found = 0;
            $types = $generic ? array_keys($left[$line['itemtype']] ?? []) : [$line['types_id']];
            foreach ($types as $type) {
               $taken = min($line['quantity'] - $found, $left[$line['itemtype']][$type] ?? 0);
               if ($taken > 0) {
                  $left[$line['itemtype']][$type] -= $taken;
                  $found += $taken;
               }
            }
            $lines[$index]['found'] = $found;
         }
      }

      $generic = [];
      foreach ($lines as $line) {
         if ($line['types_id'] === 0) {
            $generic[$line['itemtype']] = true;
         }
      }
      $surplus = [];
      foreach ($left as $itemtype => $types) {
         if (isset($generic[$itemtype])) {
            // Tous ces matériels pouvaient répondre à la ligne « tous les types ».
            $types = [0 => array_sum($types)];
         }
         foreach ($types as $type => $quantity) {
            if ($quantity > 0) {
               $surplus[] = [
                  'itemtype' => $itemtype,
                  'types_id' => $type,
                  'quantity' => $quantity,
                  'items'    => isset($generic[$itemtype]) ? array_merge(...array_values($byType[$itemtype])) : $byType[$itemtype][$type],
               ];
            }
         }
      }

      return ['lines' => array_values($lines), 'surplus' => $surplus];
   }
}
