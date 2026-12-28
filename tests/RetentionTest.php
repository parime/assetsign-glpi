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

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\IntegrityCheck;
use GlpiPlugin\Assetsign\Retention;
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\Token;

/**
 * Issue #510 : duree de conservation des fiches terminees.
 */
final class RetentionTest extends AssetsignTestCase
{
   private const NOW = 1798761600; // 2027-01-01 00:00:00 UTC

   private static function ago(string $relative): string {
       return date('Y-m-d H:i:s', (int) strtotime($relative, self::NOW));
   }

    /** @return array<string, mixed> */
   private static function row(int $id, int $type, int $status, string $created, ?string $signed = null, ?string $expired = null): array {
       return [
           'id'            => $id,
           'type'          => $type,
           'status'        => $status,
           'date_creation' => self::ago($created),
           'date_signed'   => $signed === null ? null : self::ago($signed),
           'date_mod'      => self::ago($created),
           'date_expired'  => $expired === null ? null : self::ago($expired),
       ];
   }

   public function testHandoverRunsFromTheNextFinishedSheet(): void {
       $rows = [
           self::row(1, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, '-6 years', '-6 years'),
           self::row(2, Assetsign::TYPE_RETURN, Assetsign::STATUS_SIGNED, '-4 years', '-4 years'),
       ];
       $dates = Retention::referenceDates($rows, ['users_id' => 0, 'date_mod' => self::ago('-1 day')]);

       $this->assertSame(strtotime(self::ago('-4 years')), $dates[1], 'Attribution : fin de la détention à la restitution.');
       $this->assertSame(strtotime(self::ago('-4 years')), $dates[2]);
   }

   public function testLastSheetOfAnAssignedItemIsProtected(): void {
       $rows = [
           self::row(1, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, '-9 years', '-9 years'),
           self::row(2, Assetsign::TYPE_RETURN, Assetsign::STATUS_SIGNED, '-8 years', '-8 years'),
           self::row(3, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, '-7 years', '-7 years'),
           self::row(4, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_CANCELLED, '-6 years', null, '-6 years'),
       ];
       $dates = Retention::referenceDates($rows, ['users_id' => 42, 'date_mod' => self::ago('-1 day')]);

       $this->assertArrayHasKey(1, $dates);
       $this->assertArrayHasKey(2, $dates);
       $this->assertArrayNotHasKey(3, $dates, 'Dernière fiche effective d\'un matériel encore attribué.');
       $this->assertArrayNotHasKey(4, $dates, 'Dernière fiche d\'un matériel encore attribué.');
   }

   public function testSheetsInProgressAreNeverCandidates(): void {
       $rows = [
           self::row(1, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT, '-9 years'),
           self::row(2, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_AWAITING_TECHNICIAN, '-9 years'),
           self::row(3, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_EXPIRED, '-9 years', null, '-8 years'),
       ];
       $dates = Retention::referenceDates($rows, ['users_id' => 0, 'date_mod' => null]);

       $this->assertSame([3], array_keys($dates));
       $this->assertSame(strtotime(self::ago('-8 years')), $dates[3], 'Fiche expirée : date d\'expiration.');
   }

   public function testHandoverWithoutFollowingSheetUsesTheItemOrTheSheet(): void {
       $rows = [self::row(1, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, '-9 years', '-9 years')];

       $unassigned = Retention::referenceDates($rows, ['users_id' => 0, 'date_mod' => self::ago('-3 years')]);
       $this->assertSame(strtotime(self::ago('-3 years')), $unassigned[1], 'Matériel désattribué sans fiche : sa dernière modification.');

       $purged = Retention::referenceDates($rows, null);
       $this->assertSame(strtotime(self::ago('-9 years')), $purged[1], 'Matériel supprimé de la base : la fiche.');
   }

   public function testModesAndYearsAreBounded(): void {
       $this->assertSame(Retention::MODE_DISABLED, Retention::normalizeMode(9));
       $this->assertSame(Retention::MODE_SIMULATION, Retention::normalizeMode(Retention::MODE_SIMULATION));
       $this->assertSame(Retention::MIN_YEARS, Retention::clampYears(0));
       $this->assertSame(Retention::MAX_YEARS, Retention::clampYears(1000));
   }

    /**
     * Materiel attribue il y a 8 ans puis restitue il y a 6 ans : deux fiches terminees.
     *
     * @return array{0: Assetsign, 1: Assetsign, 2: \Computer}
     */
   private function finishedHistory(int $entityId): array {
       global $DB;

       $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-CONSERVATION');
       $userId = $this->createTestUser('Camille', 'Exemple');
       $handover = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, $userId);
       $return = $this->createBareAssetsign($entityId, Assetsign::TYPE_RETURN, Assetsign::STATUS_SIGNED, $userId);
      foreach ([[$handover, '-8 years'], [$return, '-6 years']] as [$sheet, $when]) {
          $DB->update(Assetsign::getTable(), [
              'items_id'                     => $computer->getID(),
              'date_creation'                => date('Y-m-d H:i:s', (int) strtotime($when)),
              'date_signed'                  => date('Y-m-d H:i:s', (int) strtotime($when)),
              'date_mod'                     => date('Y-m-d H:i:s', (int) strtotime($when)),
              'observations'                 => 'Remarque fictive',
              'beneficiary_comment'          => 'Commentaire fictif',
              'external_beneficiary_contact' => 'contact@example.com',
          ], ['id' => $sheet->getID()]);
          $DB->insert(Signature::getTable(), [
              'plugin_assetsign_assetsigns_id' => $sheet->getID(),
              'signer_name'                    => 'Camille Exemple',
              'signer_email'                   => 'camille@example.com',
              'ip_address'                     => '192.0.2.10',
              'user_agent'                     => 'PHPUnit',
              'document_hash'                  => str_repeat('a', 64),
              'signed_at'                      => date('Y-m-d H:i:s', (int) strtotime($when)),
          ]);
          $DB->insert(Token::getTable(), [
              'plugin_assetsign_assetsigns_id' => $sheet->getID(),
              'token_hash'                     => hash('sha256', 'phpunit-' . $sheet->getID()),
              'date_expiration'                => date('Y-m-d H:i:s', (int) strtotime($when)),
              'ip_used'                        => '192.0.2.10',
          ]);
      }
       $DB->update(\Computer::getTable(), ['users_id' => 0, 'date_mod' => date('Y-m-d H:i:s', (int) strtotime('-6 years'))], ['id' => $computer->getID()]);
       return [$handover, $return, $computer];
   }

   public function testActiveModeAnonymizesAndKeepsTheRest(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Conservation Active');
       Config::upsertForEntity($entityId, ['sheet_retention_mode' => Retention::MODE_ACTIVE, 'sheet_retention_years' => 5]);
       [$handover, $return] = $this->finishedHistory($entityId);

       $result = Retention::run();
       $this->assertGreaterThanOrEqual(2, $result['anonymized']);

      foreach ([$handover, $return] as $sheet) {
          $sheet->getFromDB($sheet->getID());
          $this->assertSame(0, (int) $sheet->fields['users_id']);
          $this->assertNull($sheet->fields['observations']);
          $this->assertNull($sheet->fields['beneficiary_comment']);
          $this->assertNull($sheet->fields['external_beneficiary_contact']);
          $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status'], 'Le statut reste.');
          $this->assertNotEmpty($sheet->fields['date_signed'], 'Les dates restent.');
          $this->assertNotNull(Retention::getAnonymizationDate($sheet->getID()));

          $proof = $DB->request(['FROM' => Signature::getTable(), 'WHERE' => ['plugin_assetsign_assetsigns_id' => $sheet->getID()]])->current();
          $this->assertNull($proof['ip_address']);
          $this->assertNull($proof['signer_name']);
          $this->assertNull($proof['signer_email']);
          $this->assertSame(str_repeat('a', 64), $proof['document_hash'], 'L\'empreinte du PDF reste.');
          $this->assertCount(0, $DB->request(['FROM' => Token::getTable(), 'WHERE' => ['plugin_assetsign_assetsigns_id' => $sheet->getID()]]));
      }

       $this->assertSame(0, Retention::run()['anonymized'], 'Une fiche n\'est anonymisée qu\'une fois.');
   }

   public function testSimulationChangesNothing(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Conservation Simulation');
       Config::upsertForEntity($entityId, ['sheet_retention_mode' => Retention::MODE_SIMULATION, 'sheet_retention_years' => 5]);
       [$handover] = $this->finishedHistory($entityId);

       $result = Retention::run();
       $this->assertGreaterThanOrEqual(2, $result['simulated']);

       $handover->getFromDB($handover->getID());
       $this->assertGreaterThan(0, (int) $handover->fields['users_id']);
       $this->assertNull(Retention::getAnonymizationDate($handover->getID()));
   }

   public function testDelayNotReachedOrDisabledChangesNothing(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Conservation Delai');
       Config::upsertForEntity($entityId, ['sheet_retention_mode' => Retention::MODE_ACTIVE, 'sheet_retention_years' => 10]);
       [$handover] = $this->finishedHistory($entityId);
       $disabledId = $this->createTestEntity(0, 'PHPUnit Conservation Desactivee');
       [$other] = $this->finishedHistory($disabledId);

       Retention::run();

       $this->assertNull(Retention::getAnonymizationDate($handover->getID()), 'Délai de 10 ans non atteint.');
       $this->assertNull(Retention::getAnonymizationDate($other->getID()), 'Fonction désactivée par défaut.');
   }

   public function testPreviewCountsSheetsForEachDelay(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Conservation Apercu');
       Config::upsertForEntity($entityId, ['sheet_retention_mode' => Retention::MODE_DISABLED]);
       $this->finishedHistory($entityId);

       $preview = Retention::preview($entityId);
       $this->assertSame(2, $preview['counts'][5]);
       $this->assertSame(0, $preview['counts'][7]);
       $this->assertSame(0, $preview['anonymized']);
   }

   public function testDeletingPdfNeedsConfirmation(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Conservation Confirmation');

       Config::upsertForEntity($entityId, ['sheet_retention_delete_pdf' => 1]);
       $this->assertSame(0, (int) Config::getForEntity($entityId)->fields['sheet_retention_delete_pdf']);

       Config::upsertForEntity($entityId, ['sheet_retention_delete_pdf' => 1, 'sheet_retention_delete_pdf_confirm' => 1]);
       $this->assertSame(1, (int) Config::getForEntity($entityId)->fields['sheet_retention_delete_pdf']);
       $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
   }

   public function testDeletedPdfIsPurgedAndIgnoredByTheIntegrityCheck(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Conservation PDF');
       $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-CONSERVATION-PDF');
       $sheet = $this->createBareAssetsign($entityId, Assetsign::TYPE_RETURN, Assetsign::STATUS_SENT);
       $sheet->update(['id' => $sheet->getID(), 'items_id' => $computer->getID()]);
       $sheet->getFromDB($sheet->getID());
       $binary = "%PDF-1.4\n% phpunit " . $sheet->getID() . "\n%%EOF\n";
       $tmp = 'phpunit-conservation-' . $sheet->getID() . '.pdf';
       file_put_contents(GLPI_TMP_DIR . '/' . $tmp, $binary);
       $sheet->markSigned($tmp, ['document_hash' => hash('sha256', $binary)], false);
       $sheet->getFromDB($sheet->getID());
       $documentId = (int) $sheet->fields['document_id_signed'];
       $this->assertGreaterThan(0, $documentId);

       $deleted = Retention::anonymizeSheet($sheet->getID(), $entityId, 5, true);

       $this->assertSame(1, $deleted);
       $this->assertFalse((new \Document())->getFromDB($documentId), 'Le PDF signé est supprimé.');
       $sheet->getFromDB($sheet->getID());
       $this->assertSame(0, (int) $sheet->fields['document_id_signed']);
       $this->assertSame([], array_filter(
           IntegrityCheck::check([$entityId])['anomalies'],
           static fn (array $anomaly): bool => $anomaly['assetsigns_id'] === $sheet->getID()
       ), 'Fiche aux PDF supprimés à dessein : pas d\'anomalie.');
       $this->assertSame(1, (int) $DB->request(['FROM' => Retention::TABLE, 'WHERE' => ['plugin_assetsign_assetsigns_id' => $sheet->getID()]])->current()['documents_deleted']);
   }
}
