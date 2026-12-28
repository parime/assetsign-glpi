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

use GlpiPlugin\Assetsign\DeadlineLogic;
use PHPUnit\Framework\TestCase;

/**
 * Issue #374 : règles du calendrier des échéances, sans base de données ni libellé traduit.
 */
final class DeadlineLogicTest extends TestCase
{
   public function testMonthIsTheRequestedOneOrTheCurrentOne(): void {
       $now = (int) strtotime('2026-12-27 10:00:00');
       $this->assertSame('2026-12', DeadlineLogic::normalizeMonth(null, $now));
       $this->assertSame('2027-02', DeadlineLogic::normalizeMonth('2027-02', $now));
      foreach (['2027-13', '2027-00', '27-02', '2027-2', "2027-02'", '0001-01', '3000-01', ''] as $bad) {
          $this->assertSame('2026-12', DeadlineLogic::normalizeMonth($bad, $now), $bad);
      }
   }

   public function testMonthBoundsAndNavigation(): void {
       $this->assertSame(['2028-02-01', '2028-02-29'], DeadlineLogic::monthBounds('2028-02'), 'année bissextile');
       $this->assertSame(['2026-12-01', '2026-12-31'], DeadlineLogic::monthBounds('2026-12'));
       $this->assertSame('2027-01', DeadlineLogic::shiftMonth('2026-12', 1));
       $this->assertSame('2026-11', DeadlineLogic::shiftMonth('2026-12', -1));
       $this->assertSame('2026-02', DeadlineLogic::shiftMonth('2026-03', -1), 'pas de débordement depuis le 31');
   }

   public function testWeeksRunFromMondayToSundayAndCoverTheWholeMonth(): void {
       // Décembre 2026 : commence un mardi, finit un jeudi.
       $weeks = DeadlineLogic::weeks('2026-12', '2026-12-27');
       $this->assertCount(5, $weeks);
      foreach ($weeks as $week) {
          $this->assertCount(7, $week);
      }
       $this->assertSame('2026-11-30', $weeks[0][0]['date'], 'lundi de la première semaine');
       $this->assertFalse($weeks[0][0]['in_month']);
       $this->assertSame('2026-12-01', $weeks[0][1]['date']);
       $this->assertTrue($weeks[0][1]['in_month']);
       $this->assertSame('2027-01-03', $weeks[4][6]['date'], 'dimanche de la dernière semaine');
       $today = array_values(array_filter(array_merge(...$weeks), static fn (array $d): bool => $d['is_today']));
       $this->assertSame(['2026-12-27'], array_column($today, 'date'));
       $this->assertSame(31, count(array_filter(array_merge(...$weeks), static fn (array $d): bool => $d['in_month'])));

       // Mars 2026 : passage à l'heure d'été le 29, aucun jour sauté ni doublé.
       $days = array_column(array_merge(...DeadlineLogic::weeks('2026-03', '2026-01-01')), 'date');
       $this->assertSame(count($days), count(array_unique($days)));
       $this->assertContains('2026-03-29', $days);
       $this->assertContains('2026-03-30', $days);
   }

   public function testWarrantyEndIsStartPlusDuration(): void {
       $this->assertSame('2027-03-15', DeadlineLogic::warrantyEnd('2024-03-15', 36));
       $this->assertSame('2027-03-15', DeadlineLogic::warrantyEnd('2024-03-15 00:00:00', 36));
       $this->assertNull(DeadlineLogic::warrantyEnd(null, 12));
       $this->assertNull(DeadlineLogic::warrantyEnd('', 12));
       $this->assertNull(DeadlineLogic::warrantyEnd('2024-03-15', 0));
       $this->assertNull(DeadlineLogic::warrantyEnd('2024-03-15', -1), 'garantie à vie');
   }

   public function testInMonth(): void {
       $this->assertTrue(DeadlineLogic::inMonth('2026-12-31 23:59:59', '2026-12'));
       $this->assertFalse(DeadlineLogic::inMonth('2027-01-01', '2026-12'));
       $this->assertFalse(DeadlineLogic::inMonth(null, '2026-12'));
       $this->assertFalse(DeadlineLogic::inMonth('', '2026-12'));
   }

    /**
     * @return array<string, mixed>
     */
   private function event(string $kind, string $date, string $title, int $entity = 1, int $tech = 0): array {
       return ['kind' => $kind, 'date' => $date, 'title' => $title, 'entities_id' => $entity, 'users_id_tech' => $tech];
   }

   public function testSortByDateThenKindThenTitle(): void {
       $sorted = DeadlineLogic::sort([
           $this->event(DeadlineLogic::KIND_WARRANTY, '2026-12-05', 'B'),
           $this->event(DeadlineLogic::KIND_LOAN, '2026-12-05', 'Z'),
           $this->event(DeadlineLogic::KIND_WARRANTY, '2026-12-05', 'A'),
           $this->event(DeadlineLogic::KIND_DEPARTURE, '2026-12-01', 'C'),
       ]);
       $this->assertSame(['C', 'Z', 'A', 'B'], array_column($sorted, 'title'));
   }

   public function testFiltersByEntityTechnicianAndKind(): void {
       $events = [
           $this->event(DeadlineLogic::KIND_LOAN, '2026-12-01', 'pret A', 1, 7),
           $this->event(DeadlineLogic::KIND_LOAN, '2026-12-02', 'pret B', 2, 8),
           $this->event(DeadlineLogic::KIND_ACCOUNT_END, '2026-12-03', 'fin A', 1, 0),
           $this->event(DeadlineLogic::KIND_WARRANTY, '2026-12-04', 'garantie A', 1, 7),
       ];
       $this->assertCount(4, DeadlineLogic::filter($events, null, 0));
       $this->assertSame(['pret A', 'fin A', 'garantie A'], array_column(DeadlineLogic::filter($events, [1], 0), 'title'));
       $this->assertSame([], DeadlineLogic::filter($events, [], 0), 'aucune entité retenue : rien');
       $this->assertSame(['pret A', 'garantie A'], array_column(DeadlineLogic::filter($events, null, 7), 'title'), 'sans technicien : écartée');
       $this->assertSame(['garantie A'], array_column(DeadlineLogic::filter($events, [1], 7, [DeadlineLogic::KIND_WARRANTY]), 'title'));
   }

   public function testRequestedKindsAreReducedToKnownOnes(): void {
       $this->assertSame([], DeadlineLogic::normalizeKinds(null));
       $this->assertSame([], DeadlineLogic::normalizeKinds('loan'));
       $this->assertSame(
           [DeadlineLogic::KIND_LOAN, DeadlineLogic::KIND_WARRANTY],
           DeadlineLogic::normalizeKinds(['warranty', 'inconnu', ['loan'], 'loan', "loan'"])
       );
   }

   public function testGroupingAndCounts(): void {
       $events = [
           $this->event(DeadlineLogic::KIND_LOAN, '2026-12-01', 'a'),
           $this->event(DeadlineLogic::KIND_LINK, '2026-12-01', 'b'),
           $this->event(DeadlineLogic::KIND_LINK, '2026-12-09', 'c'),
       ];
       $byDay = DeadlineLogic::byDay($events);
       $this->assertSame(['2026-12-01', '2026-12-09'], array_keys($byDay));
       $this->assertCount(2, $byDay['2026-12-01']);
       $counts = DeadlineLogic::countByKind($events);
       $this->assertSame(DeadlineLogic::KINDS, array_keys($counts));
       $this->assertSame(1, $counts[DeadlineLogic::KIND_LOAN]);
       $this->assertSame(2, $counts[DeadlineLogic::KIND_LINK]);
       $this->assertSame(0, $counts[DeadlineLogic::KIND_WARRANTY]);
   }

   public function testMonthsBetweenAndPlanningRange(): void {
       $this->assertSame(['2026-11', '2026-12', '2027-01'], DeadlineLogic::monthsBetween('2026-11-28', '2027-01-03'));
       $this->assertSame(['2026-12'], DeadlineLogic::monthsBetween('2026-12-01', '2026-12-31'));

       // Vue mois du planning : fin exclusive, un jour retiré.
       $this->assertSame(['2026-11-30', '2027-01-10'], DeadlineLogic::planningRange('2026-11-30T00:00:00', '2027-01-11T00:00:00', '2026-12-27'));
       // Vue liste sur des années : trois mois à partir d'aujourd'hui.
       $this->assertSame(['2026-12-27', '2027-03-27'], DeadlineLogic::planningRange('2016-01-01 00:00:00', '2036-01-01 00:00:00', '2026-12-27'));
       // Fin illisible : un seul jour.
       $this->assertSame(['2026-12-01', '2026-12-01'], DeadlineLogic::planningRange('2026-12-01', 'pas une date', '2026-12-27'));
   }

   public function testEventIdIsStableAndDistinct(): void {
       $loan = ['kind' => DeadlineLogic::KIND_LOAN, 'url' => '/a?id=1', 'date' => '2026-12-01'];
       $this->assertSame(DeadlineLogic::eventId($loan), DeadlineLogic::eventId($loan));
       $this->assertGreaterThanOrEqual(0, DeadlineLogic::eventId($loan));
       $this->assertNotSame(DeadlineLogic::eventId($loan), DeadlineLogic::eventId(['kind' => DeadlineLogic::KIND_LINK] + $loan));
   }

   public function testEveryKindHasAStyleWithAThemeColor(): void {
       $styles = DeadlineLogic::styles();
       $this->assertSame(DeadlineLogic::KINDS, array_keys($styles));
      foreach ($styles as $kind => $style) {
          $this->assertStringStartsWith('ti ti-', $style['icon'], $kind);
          $this->assertContains($style['color'], ['primary', 'secondary', 'success', 'info', 'warning', 'danger'], $kind);
      }
       $this->assertTrue(DeadlineLogic::isOverdue('2026-12-26', '2026-12-27'));
       $this->assertFalse(DeadlineLogic::isOverdue('2026-12-27', '2026-12-27'));
   }
}
