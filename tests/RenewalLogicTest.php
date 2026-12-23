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
}
