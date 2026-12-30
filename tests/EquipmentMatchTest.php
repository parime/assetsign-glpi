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

namespace GlpiPlugin\Assetsign\Tests;

use GlpiPlugin\Assetsign\EquipmentMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #611 : un matériel ne répond qu'à une ligne, celle de son type précis d'abord.
 */
final class EquipmentMatchTest extends TestCase
{
   /** @return array{itemtype: string, types_id: int, id: int, name: string, visible: bool} */
   private static function item(string $itemtype, int $typesId, int $id): array {
      return ['itemtype' => $itemtype, 'types_id' => $typesId, 'id' => $id, 'name' => 'M' . $id, 'visible' => true];
   }

   /** @return array{itemtype: string, types_id: int, quantity: int} */
   private static function line(string $itemtype, int $typesId, int $quantity): array {
      return ['itemtype' => $itemtype, 'types_id' => $typesId, 'quantity' => $quantity];
   }

   /** @return array<string, array{list<array<string, mixed>>, list<array<string, mixed>>, list<int>, list<array{string, int, int, list<int>}>}> */
   public static function cases(): array {
      $laptop = self::line('Computer', 3, 1);
      $anyComputer = self::line('Computer', 0, 1);

      return [
         'rien attendu, rien trouvé'   => [[], [], [], []],
         'rien attendu, un en trop'    => [[], [self::item('Phone', 0, 1)], [], [['Phone', 0, 1, [1]]]],
         'conforme'                    => [[$laptop, self::line('Phone', 0, 1)], [self::item('Computer', 3, 1), self::item('Phone', 7, 2)], [1, 1], []],
         'autre type'                  => [[$laptop], [self::item('Computer', 4, 1)], [0], [['Computer', 4, 1, [1]]]],
         'un seul pour deux lignes'    => [[$anyComputer, $laptop], [self::item('Computer', 3, 1)], [0, 1], []],
         'type précis servi d\'abord'  => [[$anyComputer, $laptop], [self::item('Computer', 3, 1), self::item('Computer', 4, 2)], [1, 1], []],
         'le surplus du type précis répond à tous les types' => [[$anyComputer, $laptop], [self::item('Computer', 3, 1), self::item('Computer', 3, 2)], [1, 1], []],
         'un de trop parmi deux'       => [[$laptop], [self::item('Computer', 3, 1), self::item('Computer', 3, 2)], [1], [['Computer', 3, 1, [1, 2]]]],
         'un de trop, tous les types'  => [[$anyComputer], [self::item('Computer', 3, 1), self::item('Computer', 4, 2)], [1], [['Computer', 0, 1, [1, 2]]]],
         'manque et surplus'           => [[self::line('Computer', 3, 2)], [self::item('Computer', 3, 1), self::item('Monitor', 5, 2)], [1], [['Monitor', 5, 1, [2]]]],
      ];
   }

   /**
    * @param list<array<string, mixed>> $lines
    * @param list<array<string, mixed>> $items
    * @param list<int> $found
    * @param list<array{string, int, int, list<int>}> $surplus
    */
   #[DataProvider('cases')]
   public function testEachItemCountsOnce(array $lines, array $items, array $found, array $surplus): void {
      $result = EquipmentMatch::compute($lines, $items);

      $this->assertSame($found, array_column($result['lines'], 'found'));
      $this->assertSame($surplus, array_map(
         static fn (array $group): array => [$group['itemtype'], $group['types_id'], $group['quantity'], array_column($group['items'], 'id')],
         $result['surplus']
      ));
      $this->assertSame(count($items), array_sum($found) + array_sum(array_column($surplus, 2)), 'Chaque matériel est compté une fois.');
   }
}
