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

use GlpiPlugin\Assetsign\RenewalLogic;
use PHPUnit\Framework\TestCase;

/**
 * Issue #222 : fin d'amortissement et budget de renouvellement.
 */
final class RenewalLogicTest extends TestCase
{
   public function testEndOfLifeUsesServiceDateThenPurchaseDateAndDefaultDuration(): void {
       $this->assertSame('2027-03-15', RenewalLogic::endOfLife('2023-03-15', '2023-01-10', 4, 5));
       $this->assertSame('2027-01-10', RenewalLogic::endOfLife(null, '2023-01-10', 4, 5), 'À défaut, la date d\'achat.');
       $this->assertSame('2028-01-10', RenewalLogic::endOfLife('', '2023-01-10', 0, 5), 'Durée par défaut.');
       $this->assertSame('2024-07-10', RenewalLogic::endOfLife(null, '2023-01-10', 1.5, 5), 'Durée en années décimales.');
       $this->assertNull(RenewalLogic::endOfLife(null, null, 4, 5));
   }

   public function testIsDueWithinHorizonIncludingPastEnds(): void {
       $this->assertTrue(RenewalLogic::isDue('2026-01-01', '2026-10-25', 12), 'Déjà amorti.');
       $this->assertTrue(RenewalLogic::isDue('2027-10-25', '2026-10-25', 12));
       $this->assertFalse(RenewalLogic::isDue('2027-10-26', '2026-10-25', 12));
       $this->assertFalse(RenewalLogic::isDue(null, '2026-10-25', 12));
   }

   public function testBudgetByYear(): void {
       $this->assertSame(
           ['2026' => ['count' => 1, 'budget' => 900.0], '2027' => ['count' => 2, 'budget' => 1200.0]],
           RenewalLogic::budgetByYear([
               ['end_of_life' => '2027-05-01', 'value' => 1200.0],
               ['end_of_life' => '2026-11-01', 'value' => 900.0],
               ['end_of_life' => '2027-08-01', 'value' => 0.0],
           ])
       );
       $this->assertSame(12, RenewalLogic::normalizeHorizon(7));
       $this->assertSame(24, RenewalLogic::normalizeHorizon(24));
   }

   /** Issue #504 : un État parent exclu emporte toute sa branche, et rien d'autre. */
   public function testParentStateBringsAllItsSubStates(): void {
       // 10 Retiré > 11 Perdu > 12 Perdu en transit ; 10 > 13 Recyclage ; 20 En service > 21 Prêt.
       $parentOf = [10 => 0, 11 => 10, 12 => 11, 13 => 10, 20 => 0, 21 => 20];
       $this->assertSame([10, 11, 12, 13], RenewalLogic::withDescendants([10], $parentOf));
       $this->assertSame([11, 12], RenewalLogic::withDescendants([11], $parentOf), 'Un sous-État n\'exclut pas son parent.');
       $this->assertSame([12, 21], RenewalLogic::withDescendants([0, 21, 12], $parentOf), 'Valeur vide ignorée.');
       $this->assertSame([], RenewalLogic::withDescendants([], $parentOf));
       // Hiérarchie incohérente en base (boucle) : pas de boucle infinie.
       $this->assertSame([1, 2], RenewalLogic::withDescendants([1], [1 => 2, 2 => 1]));
   }

   /** Issue #615 : maximum par changement, filtres et pagination de la liste. */
   public function testChangeMaximumFiltersAndPages(): void {
       $this->assertSame([1, 10, 100], array_map(RenewalLogic::normalizeChangeMax(...), [0, 10, 5000]));
       $this->assertSame(
           ['q' => 'pc', 'itemtype' => 'Computer', 'year' => '2024', 'free' => true],
           RenewalLogic::normalizeFilters(['q' => ' pc ', 'itemtype' => 'Computer', 'year' => '2024', 'free' => '1'])
       );
       $none = RenewalLogic::normalizeFilters(['q' => ['x'], 'year' => '20x4', 'free' => 'oui']);
       $this->assertSame(['q' => '', 'itemtype' => '', 'year' => '', 'free' => false], $none);

       $row = static fn (string $type, int $id, string $name, string $end, string $user): array =>
           ['itemtype' => $type, 'items_id' => $id, 'name' => $name, 'serial' => 'SN' . $id, 'user' => $user, 'end_of_life' => $end];
       $rows = [
           $row('Computer', 1, 'PC-UN', '2024-02-01', 'Élodie'),
           $row('Computer', 2, 'PC-DEUX', '2025-02-01', ''),
           $row('Monitor', 1, 'ECRAN', '2025-03-01', 'Paul'),
       ];
       $names = static fn (array $filters): array =>
           array_column(RenewalLogic::filter($rows, $filters + $none, ['Computer:1' => 7]), 'name');
       $this->assertSame(['PC-UN', 'PC-DEUX', 'ECRAN'], $names([]));
       $this->assertSame(['PC-UN'], $names(['q' => 'élodie']), 'Utilisateur, sans tenir compte de la casse.');
       $this->assertSame(['PC-DEUX'], $names(['q' => 'sn2']));
       $this->assertSame(['ECRAN'], $names(['itemtype' => 'Monitor']));
       $this->assertSame(['PC-DEUX', 'ECRAN'], $names(['year' => '2025']));
       $this->assertSame(['PC-DEUX', 'ECRAN'], $names(['free' => true]), 'Déjà dans un changement en cours.');

       $this->assertSame(['page' => 3, 'pages' => 3, 'offset' => 100], RenewalLogic::paginate(101, 50, 99));
       $this->assertSame(['page' => 1, 'pages' => 1, 'offset' => 0], RenewalLogic::paginate(0, 50, -1));
   }
}
