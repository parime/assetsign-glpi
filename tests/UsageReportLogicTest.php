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

use GlpiPlugin\Assetsign\UsageReportLogic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #514 : règle de calcul des jours d'usage (aucune base de données).
 */
final class UsageReportLogicTest extends TestCase
{
   public function testPeriods(): void {
      $this->assertSame(['from' => '2025-12-01', 'to' => '2025-12-31'], UsageReportLogic::defaultPeriod('2026-01-15'));
      $this->assertSame(['from' => '2024-02-01', 'to' => '2024-02-29'], UsageReportLogic::defaultPeriod('2024-03-31'), 'année bissextile');
      $this->assertSame(['from' => '2025-10-01', 'to' => '2025-12-31'], UsageReportLogic::previousQuarter('2026-01-15'));
      $this->assertSame(['from' => '2026-04-01', 'to' => '2026-06-30'], UsageReportLogic::previousQuarter('2026-09-30'));

      $this->assertSame(['from' => '2026-01-01', 'to' => '2026-01-01', 'valid' => true], UsageReportLogic::period('2026-01-01', '2026-01-01', '2026-05-10'));
      $this->assertTrue(UsageReportLogic::period('', '', '2026-05-10')['valid']);
      $this->assertTrue(UsageReportLogic::period('2021-01-01', '2025-12-31', '2026-05-10')['valid'], 'cinq ans pile');
   }

   /** @return array<string, array{string, string}> */
   public static function refusedPeriods(): array {
      return [
         'inversée'          => ['2026-02-01', '2026-01-01'],
         'une seule date'    => ['2026-02-01', ''],
         'jour inexistant'   => ['2026-02-30', '2026-03-10'],
         'trop longue'       => ['2021-01-01', '2026-01-01'],
         'texte forgé'       => ["2026-01-01' OR 1", '2026-01-31'],
      ];
   }

   #[DataProvider('refusedPeriods')]
   public function testRefusedPeriodFallsBackToThePreviousMonth(string $from, string $to): void {
      $this->assertSame(['from' => '2026-04-01', 'to' => '2026-04-30', 'valid' => false], UsageReportLogic::period($from, $to, '2026-05-10'));
   }

   public function testDaysCountTheFirstDayAndNotTheReturnDay(): void {
      $this->assertSame(1, UsageReportLogic::days('2026-01-05', '2026-01-06'));
      $this->assertSame(0, UsageReportLogic::days('2026-01-05', '2026-01-05'), 'remis et rendu le même jour');
      $this->assertSame(0, UsageReportLogic::days('2026-01-06', '2026-01-05'));
      $this->assertSame(31, UsageReportLogic::days('2026-03-01', '2026-04-01'), 'changement d\'heure');
      $this->assertSame(31, UsageReportLogic::days('2026-10-01', '2026-11-01'), 'changement d\'heure');
      $this->assertSame(366, UsageReportLogic::days('2024-01-01', '2025-01-01'));
   }

   public function testAnOpenPeriodStopsToday(): void {
      $this->assertSame('2026-02-01', UsageReportLogic::periodEnd('2026-01-31', '2026-05-10'));
      $this->assertSame('2026-05-11', UsageReportLogic::periodEnd('2026-05-31', '2026-05-10'));
   }

   /** @return array{sheet: int, day: string, event: string, users_id: int} */
   private static function event(int $sheet, string $day, string $event, int $usersId): array {
      return ['sheet' => $sheet, 'day' => $day, 'event' => $event, 'users_id' => $usersId];
   }

   /**
    * @param list<array{sheet: int, day: string, event: string, users_id: int}> $events
    * @return list<array{int, string, ?string}>
    */
   private static function periods(array $events): array {
      return array_map(static fn (array $h): array => [$h['users_id'], $h['start'], $h['end']], UsageReportLogic::holdings($events));
   }

   public function testHoldings(): void {
      $start = UsageReportLogic::EVENT_START;
      $return = UsageReportLogic::EVENT_RETURN;
      $exit = UsageReportLogic::EVENT_EXIT;

      $this->assertSame([[7, '2026-01-05', '2026-01-20'], [8, '2026-01-20', null]], self::periods([
         self::event(3, '2026-01-20', $start, 8),
         self::event(1, '2026-01-05', $start, 7),
         self::event(2, '2026-01-20', $return, 7),
      ]), 'Rendu et remis le même jour, dans l\'ordre des fiches.');
      $this->assertSame([[7, '2026-01-05', '2026-01-10'], [8, '2026-01-10', null]], self::periods([
         self::event(1, '2026-01-05', $start, 7),
         self::event(2, '2026-01-10', $start, 8),
         self::event(3, '2026-01-12', $return, 7),
      ]), 'Restitution signée après la remise suivante : le nouveau détenteur garde le matériel.');
      $this->assertSame([[7, '2026-01-05', '2026-01-09']], self::periods([
         self::event(1, '2026-01-05', $start, 7),
         self::event(2, '2026-01-09', $exit, 99),
      ]), 'Une vente met fin à la détention, quel que soit l\'acheteur.');
      $this->assertSame([[0, '2026-01-05', '2026-01-09']], self::periods([
         self::event(1, '2026-01-05', $start, 0),
         self::event(2, '2026-01-09', $return, 7),
      ]), 'Fiche anonymisée.');
      $this->assertSame([], self::periods([self::event(1, '2026-01-05', $return, 7)]), 'Restitution sans remise connue.');
      $this->assertSame([[7, '2026-01-05', '2026-01-05']], self::periods([
         self::event(1, '2026-01-05', $start, 7),
         self::event(2, '2026-01-05', $return, 7),
      ]));
   }

   public function testServiceChangesShareTheDays(): void {
      $split = static fn (array $changes, int $current = 9): array => array_map(
         static fn (array $s): array => [$s['group'], $s['start'], $s['end']],
         UsageReportLogic::splitByGroup('2026-01-01', '2026-02-01', $changes, $current)
      );
      $change = static fn (string $day, int $old, int $new): array => ['day' => $day, 'old' => $old, 'new' => $new];

      $this->assertSame([[9, '2026-01-01', '2026-02-01']], $split([]));
      $this->assertSame([[1, '2026-01-01', '2026-01-11'], [2, '2026-01-11', '2026-02-01']], $split([$change('2026-01-11', 1, 2)]));
      $this->assertSame([[1, '2026-01-01', '2026-02-01']], $split([$change('2026-02-01', 1, 2)]), 'changement après la période');
      $this->assertSame([[2, '2026-01-01', '2026-02-01']], $split([$change('2025-12-01', 1, 2)]), 'changement avant la période');
      $this->assertSame([[2, '2026-01-01', '2026-02-01']], $split([$change('2026-01-01', 1, 2)]), 'changement le premier jour');
      $this->assertSame([[1, '2026-01-01', '2026-02-01']], $split([$change('2026-01-11', 1, 2), $change('2026-01-11', 2, 1)]), 'aller et retour le même jour');
      $this->assertSame([[2, '2026-01-01', '2026-02-01']], $split([$change('2026-01-11', 0, 2)]), 'service renseigné après coup');
      $this->assertSame([[2, '2026-01-01', '2026-02-01']], $split([$change('2026-01-11', 0, 1), $change('2026-01-11', 1, 2)]), 'renseigné puis corrigé le même jour');
      $this->assertSame([[1, '2026-01-01', '2026-01-11'], [0, '2026-01-11', '2026-02-01']], $split([$change('2026-01-11', 1, 0)]), 'service retiré');
   }

   public function testTotalsKeepTheSumAndPutUnknownServiceLast(): void {
      $row = static fn (int $group, int $item, int $days): array => [
         'group' => $group, 'service' => 'S' . $group, 'days' => $days, 'itemtype' => 'Computer', 'items_id' => $item,
      ];
      $totals = UsageReportLogic::totals([$row(0, 1, 50), $row(1, 1, 3), $row(2, 2, 10), $row(1, 1, 4), $row(1, 3, 1)]);
      $this->assertSame([2, 1, 0], array_column($totals, 'group'));
      $this->assertSame([10, 8, 50], array_column($totals, 'days'));
      $this->assertSame([1, 2, 1], array_column($totals, 'items'), 'Un matériel compte une fois par service.');
      $this->assertSame([], UsageReportLogic::totals([]));
   }
}
