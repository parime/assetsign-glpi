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

use GlpiPlugin\Assetsign\RecoveryLogic;
use PHPUnit\Framework\TestCase;

/**
 * Issue #507 : état du compte qui rend le matériel « à récupérer », sans base de données.
 */
final class RecoveryLogicTest extends TestCase
{
   private const NOW = 1_800_000_000;

   private function at(int $days): string {
       return date('Y-m-d H:i:s', self::NOW + $days * 86400);
   }

   public function testDeletedWinsOverDisabledWhichWinsOverEndDate(): void {
       $this->assertSame(RecoveryLogic::STATE_DELETED, RecoveryLogic::accountState(false, true, $this->at(-5), 30, self::NOW));
       $this->assertSame(RecoveryLogic::STATE_DISABLED, RecoveryLogic::accountState(false, false, $this->at(-5), 30, self::NOW));
       $this->assertSame(RecoveryLogic::STATE_DISABLED, RecoveryLogic::accountState(false, false, null, 30, self::NOW));
   }

   public function testEndDatePassedOrWithinTheDelay(): void {
       $this->assertSame(RecoveryLogic::STATE_ENDED, RecoveryLogic::accountState(true, false, $this->at(-1), 30, self::NOW));
       $this->assertSame(RecoveryLogic::STATE_ENDING, RecoveryLogic::accountState(true, false, $this->at(0), 30, self::NOW));
       $this->assertSame(RecoveryLogic::STATE_ENDING, RecoveryLogic::accountState(true, false, $this->at(30), 30, self::NOW));
       $this->assertNull(RecoveryLogic::accountState(true, false, $this->at(31), 30, self::NOW));
       $this->assertNull(RecoveryLogic::accountState(true, false, $this->at(10), 7, self::NOW));
       $this->assertNull(RecoveryLogic::accountState(true, false, $this->at(1), -3, self::NOW), 'délai négatif ramené à zéro');
   }

   public function testActiveAccountWithoutUsableEndDateIsLeftOut(): void {
       $this->assertNull(RecoveryLogic::accountState(true, false, null, 30, self::NOW));
       $this->assertNull(RecoveryLogic::accountState(true, false, '', 30, self::NOW));
       $this->assertNull(RecoveryLogic::accountState(true, false, 'pas une date', 30, self::NOW));
   }

   public function testDelayIsOneOfTheProposedChoices(): void {
       $this->assertSame(RecoveryLogic::DEFAULT_DAYS, RecoveryLogic::normalizeDays(0));
       $this->assertSame(RecoveryLogic::DEFAULT_DAYS, RecoveryLogic::normalizeDays(1000));
       $this->assertSame(90, RecoveryLogic::normalizeDays(90));
       $this->assertSame(30, RecoveryLogic::DEFAULT_DAYS);
   }

   public function testStateRankFollowsUrgency(): void {
       $this->assertSame(0, RecoveryLogic::stateRank(RecoveryLogic::STATE_DELETED));
       $this->assertSame(3, RecoveryLogic::stateRank(RecoveryLogic::STATE_ENDING));
       $this->assertSame(4, RecoveryLogic::stateRank('inconnu'));
   }
}
