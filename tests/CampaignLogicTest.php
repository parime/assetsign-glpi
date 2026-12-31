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

use GlpiPlugin\Assetsign\CampaignLogic;
use PHPUnit\Framework\TestCase;

/**
 * Issue #158 : règles pures des campagnes d'attestation (aucune base de données).
 */
final class CampaignLogicTest extends TestCase
{
   public function testStats(): void {
       $this->assertSame(
           ['total' => 4, 'confirmed' => 2, 'discrepancy' => 1, 'pending' => 1, 'responded' => 3, 'response_rate' => 75, 'ignored' => 2],
           CampaignLogic::stats([1, 1, 2, 0, 3, 3]),
           'Les personnes ignorées sont comptées à part (issue #587).'
       );
       $this->assertSame(0, CampaignLogic::stats([])['response_rate']);
   }

   public function testGapsAreWhitelisted(): void {
       $this->assertSame(['missing', 'unknown'], CampaignLogic::sanitizeGaps(['unknown', 'bogus', 'missing']));
       $this->assertSame([], CampaignLogic::sanitizeGaps('missing'));
   }

   public function testDeadlineDayIsStillOpen(): void {
       $this->assertFalse(CampaignLogic::isPastDeadline('2026-10-10', strtotime('2026-10-10 18:00:00')));
       $this->assertTrue(CampaignLogic::isPastDeadline('2026-10-10', strtotime('2026-10-11 00:00:01')));
       $this->assertFalse(CampaignLogic::isPastDeadline(null, time()));
   }

   public function testCharterRenewalIsDueAfterThePeriod(): void {
       $this->assertTrue(CampaignLogic::charterRenewalDue(null, 12, time()), 'Aucune campagne : la première est due.');
       $this->assertFalse(CampaignLogic::charterRenewalDue('2025-10-23 08:00:00', 12, strtotime('2026-10-23 07:59:59')));
       $this->assertTrue(CampaignLogic::charterRenewalDue('2025-10-23 08:00:00', 12, strtotime('2026-10-23 08:00:00')));
       $this->assertTrue(CampaignLogic::charterRenewalDue('2026-04-01 00:00:00', 6, strtotime('2026-10-01 00:00:00')));
       $this->assertFalse(CampaignLogic::charterRenewalDue('2026-10-01 00:00:00', 0, strtotime('2026-10-15 00:00:00')), 'Période ramenée à 1 mois au minimum.');
   }

   public function testCharterTicketOnlyOnceAfterDeadlineWithNonSigners(): void {
       $after = strtotime('2026-10-11 09:00:00');
       $this->assertTrue(CampaignLogic::charterTicketDue('2026-10-10', 0, 3, $after));
       $this->assertFalse(CampaignLogic::charterTicketDue('2026-10-10', 42, 3, $after), 'Ticket déjà créé.');
       $this->assertFalse(CampaignLogic::charterTicketDue('2026-10-10', 0, 0, $after), 'Tout le monde a signé.');
       $this->assertFalse(CampaignLogic::charterTicketDue('2026-10-10', 0, 3, strtotime('2026-10-10 18:00:00')), 'Échéance pas encore passée.');
   }

   public function testCharterHashIgnoresWhitespaceOnly(): void {
       $this->assertSame('', CampaignLogic::charterHash('  '));
       $this->assertSame(CampaignLogic::charterHash('<p>A  b</p>'), CampaignLogic::charterHash("<p>A\n b</p> "));
       $this->assertNotSame(CampaignLogic::charterHash('<p>A b</p>'), CampaignLogic::charterHash('<p>A c</p>'));
   }

   public function testOutdatedSignersAreThoseWhoSignedAnotherVersion(): void {
       $this->assertSame([3, 7], CampaignLogic::outdatedSigners([7 => 'old', 5 => 'new', 3 => 'older', 9 => ''], 'new'));
       $this->assertSame([], CampaignLogic::outdatedSigners([7 => 'old'], ''), 'Plus de charte : personne.');
   }

   /** Issue #573 : clôture par le responsable. */
   public function testManagerClosesOnlyAfterTheDeadlineOrWhenEveryoneAnswered(): void {
       $now = (int) strtotime('2030-05-10 12:00:00');
       $this->assertFalse(CampaignLogic::managerCanClose(true, '2030-05-11', 3, 1, $now));
       $this->assertFalse(CampaignLogic::managerCanClose(true, '2030-05-10', 3, 1, $now), 'On peut encore répondre le jour de la date limite.');
       $this->assertTrue(CampaignLogic::managerCanClose(true, '2030-05-09', 3, 1, $now));
       $this->assertTrue(CampaignLogic::managerCanClose(true, '2030-05-11', 3, 0, $now));
       $this->assertFalse(CampaignLogic::managerCanClose(true, null, 3, 1, $now));
       $this->assertFalse(CampaignLogic::managerCanClose(true, null, 0, 0, $now), 'Personne d\'invité : rien à conclure.');
       $this->assertFalse(CampaignLogic::managerCanClose(false, '2030-05-09', 3, 0, $now), 'Déjà clôturée.');
   }

   /** Suivi d'une campagne : ce qui est à corriger d'abord, sans mélanger les lignes d'un même état. */
   public function testWhatNeedsAnActionComesFirst(): void {
       $line = static fn (int $id, int $status, ?string $office = null): array => ['id' => $id, 'status' => $status] + ($office === null ? [] : ['office' => ['state' => $office]]);

       $this->assertSame([3, 6, 1, 4, 2, 5], array_column(CampaignLogic::toHandleFirst([
           $line(1, CampaignLogic::ATTESTATION_PENDING), $line(2, CampaignLogic::ATTESTATION_CONFIRMED), $line(3, CampaignLogic::ATTESTATION_DISCREPANCY),
           $line(4, CampaignLogic::ATTESTATION_PENDING), $line(5, CampaignLogic::ATTESTATION_IGNORED), $line(6, CampaignLogic::ATTESTATION_DISCREPANCY),
       ]), 'id'));
       // Bureau : un écart déjà corrigé n'est plus à traiter.
       $this->assertSame([4, 2, 1, 3], array_column(CampaignLogic::toHandleFirst([
           $line(1, CampaignLogic::ATTESTATION_DISCREPANCY, CampaignLogic::OFFICE_CORRECTED), $line(2, CampaignLogic::ATTESTATION_PENDING, CampaignLogic::OFFICE_PENDING),
           $line(3, CampaignLogic::ATTESTATION_CONFIRMED, CampaignLogic::OFFICE_CONFIRMED), $line(4, CampaignLogic::ATTESTATION_DISCREPANCY, CampaignLogic::OFFICE_TO_FIX),
       ]), 'id'));
   }
}
