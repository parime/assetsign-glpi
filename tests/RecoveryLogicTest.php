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

   public function testDelayIsOneOfTheProposedChoicesOrTheEntitySetting(): void {
       $this->assertSame(RecoveryLogic::DEFAULT_DAYS, RecoveryLogic::normalizeDays(null));
       $this->assertSame(45, RecoveryLogic::normalizeDays(null, 45), 'réglage de l\'entité par défaut');
       $this->assertSame(45, RecoveryLogic::normalizeDays(1000, 45), 'choix inconnu : réglage');
       $this->assertSame(90, RecoveryLogic::normalizeDays(90, 45), 'choix de consultation');
       $this->assertSame(365, RecoveryLogic::normalizeDays(null, 5000), 'réglage ramené dans ses bornes');
       $this->assertSame(30, RecoveryLogic::DEFAULT_DAYS);
   }

   public function testSettingIsBoundedFromOneToThreeHundredSixtyFiveDays(): void {
       $this->assertSame(1, RecoveryLogic::clampSettingDays(0));
       $this->assertSame(1, RecoveryLogic::clampSettingDays(-20));
       $this->assertSame(365, RecoveryLogic::clampSettingDays(366));
       $this->assertSame(45, RecoveryLogic::clampSettingDays(45));
   }

   public function testChoicesIncludeTheEntitySetting(): void {
       $this->assertSame([7, 15, 30, 45, 60, 90], RecoveryLogic::dayChoices(45));
       $this->assertSame([7, 15, 30, 60, 90], RecoveryLogic::dayChoices(30));
       $this->assertSame([7, 15, 30, 60, 90, 365], RecoveryLogic::dayChoices(9999));
   }

   public function testStateRankFollowsUrgency(): void {
       $this->assertSame(0, RecoveryLogic::stateRank(RecoveryLogic::STATE_DELETED));
       $this->assertSame(3, RecoveryLogic::stateRank(RecoveryLogic::STATE_ENDING));
       $this->assertSame(4, RecoveryLogic::stateRank('inconnu'));
   }
}
