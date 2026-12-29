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
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\IntegrityCheck;
use GlpiPlugin\Assetsign\ProofExport;
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\WipeAttestation;
use MassiveAction;

/**
 * Issue #555 : export en lot des documents signes.
 */
final class ProofExportTest extends AssetsignTestCase
{
    /** @var list<string> fichiers a supprimer (hors transaction) */
   private array $files = [];

    /** @var array<string, mixed> session avant le test, restaurée ensuite */
   private array $session = [];

   protected function setUp(): void {
       parent::setUp();
       $this->session = array_intersect_key($_SESSION, array_flip(['glpiID', 'glpiactiveentities', 'glpiactiveentities_string']));
   }

   protected function tearDown(): void {
       unset($_SESSION['glpiID']);
       $_SESSION = $this->session + $_SESSION;
      foreach ($this->files as $file) {
         if (is_file($file)) {
             unlink($file);
         }
      }
       parent::tearDown();
   }

   private function signedSheet(int $entityId): Assetsign {
       $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-EXPORT');
       $sheet = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
       $sheet->update(['id' => $sheet->getID(), 'items_id' => $computer->getID()]);
       $sheet->getFromDB($sheet->getID());
       $binary = "%PDF-1.4\n% phpunit export " . $sheet->getID() . "\n%%EOF\n";
       $tmp = 'phpunit-export-' . $sheet->getID() . '.pdf';
       file_put_contents(GLPI_TMP_DIR . '/' . $tmp, $binary);
       $sheet->markSigned($tmp, ['document_hash' => hash('sha256', $binary)], false);
       $sheet->getFromDB($sheet->getID());

       return $sheet;
   }

   private function documentPath(Assetsign $sheet): string {
       $document = new \Document();
       $this->assertTrue($document->getFromDB((int) $sheet->fields['document_id_signed']));

       return GLPI_DOC_DIR . '/' . $document->fields['filepath'];
   }

    /** @return array{names: list<string>, rows: list<list<string>>, zip: \ZipArchive} */
   private function open(string $path): array {
       $zip = new \ZipArchive();
       $this->assertTrue($zip->open($path));
       $names = [];
      for ($i = 0; $i < $zip->numFiles; $i++) {
          $names[] = (string) $zip->getNameIndex($i);
      }
       $csv = (string) $zip->getFromName(ProofExport::INDEX_NAME);
       $lines = array_values(array_filter(explode("\n", substr($csv, 3))));
       $rows = array_map(static fn (string $line): array => str_getcsv($line, ';', '"', '\\'), $lines);

       return ['names' => $names, 'rows' => $rows, 'zip' => $zip];
   }

   private function zipPath(): string {
       return $this->files[] = GLPI_TMP_DIR . '/phpunit-export-' . bin2hex(random_bytes(8)) . '.zip';
   }

    /** @param array<string, mixed> $input */
   private function filters(int $entityId, array $input = []): array {
       return ProofExport::normalizeFilters($input + ['kinds' => array_keys(ProofExport::getKindLabels()), 'entities_id' => $entityId]);
   }

   public function testArchiveHoldsTheSignedFileUnchangedAndItsIndex(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Export preuves');
       $sheet = $this->signedSheet($entityId);
       $original = (string) file_get_contents($this->documentPath($sheet));

       $items = ProofExport::select($this->filters($entityId));
       $this->assertSame([['k' => ProofExport::KIND_SHEET, 'i' => $sheet->getID()]], $items);

       $path = $this->zipPath();
       $this->assertSame(['files' => 1, 'missing' => 0], ProofExport::build($items, $path, 2));
       $archive = $this->open($path);
       $this->assertCount(2, $archive['names']);
       $this->assertCount(2, $archive['rows']);
       $row = $archive['rows'][1];
       $this->assertSame($original, $archive['zip']->getFromName($row[0]));
       $this->assertSame(Assetsign::displayReference($sheet->fields), $row[1]);
       $this->assertSame(hash('sha256', $original), $row[8]);
       $this->assertSame(hash('sha256', $original), $row[9]);
   }

   public function testAlteredAndMissingFilesAreReportedInTheIndex(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Export anomalies');
       $altered = $this->signedSheet($entityId);
       $gone = $this->signedSheet($entityId);
       $recorded = hash_file('sha256', $this->documentPath($altered));
       file_put_contents($this->documentPath($altered), "%PDF-1.4\n% modifie\n%%EOF\n");
       unlink($this->documentPath($gone));

       $path = $this->zipPath();
       $result = ProofExport::build(ProofExport::select($this->filters($entityId)), $path, 2);
       $this->assertSame(['files' => 1, 'missing' => 1], $result);
       $rows = $this->open($path)['rows'];
       $labels = \GlpiPlugin\Assetsign\Pdf\PdfLanguage::run(
           \GlpiPlugin\Assetsign\Pdf\PdfLanguage::forUser(2),
           static fn (): array => IntegrityCheck::getAnomalyLabels()
       );
       $this->assertSame($recorded, $rows[1][8]);
       $this->assertNotSame($recorded, $rows[1][9]);
       $this->assertStringContainsString($labels[IntegrityCheck::ANOMALY_HASH_MISMATCH], $rows[1][10]);
       $this->assertSame('', $rows[2][0]);
       $this->assertSame('', $rows[2][9]);
       $this->assertStringContainsString($labels[IntegrityCheck::ANOMALY_FILE_MISSING], $rows[2][10]);
   }

   public function testOtherEntitiesAreNeverSelectedNorReadable(): void {
       $mine = $this->createTestEntity(0, 'PHPUnit Export mienne');
       $other = $this->createTestEntity(0, 'PHPUnit Export autre');
       $sheetMine = $this->signedSheet($mine);
       $sheetOther = $this->signedSheet($other);
       $_SESSION['glpiactiveentities'] = [$mine];

       $this->assertSame([], ProofExport::select($this->filters($other)));
       $this->assertSame(
           [['k' => ProofExport::KIND_SHEET, 'i' => $sheetMine->getID()]],
           ProofExport::select($this->filters(-1))
       );
       $forged = [['k' => ProofExport::KIND_SHEET, 'i' => $sheetOther->getID()]];
       $this->assertSame([], ProofExport::readable($forged));
       $this->assertSame([], ProofExport::selectSheets([$sheetOther->getID()]));
   }

   public function testFiltersOnDateModeAndItem(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Export filtres');
       $sheet = $this->signedSheet($entityId);
       $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
       $expected = [['k' => ProofExport::KIND_SHEET, 'i' => $sheet->getID()]];

       $this->assertSame($expected, ProofExport::select($this->filters($entityId, ['date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d')])));
       $this->assertSame([], ProofExport::select($this->filters($entityId, ['date_to' => '2000-01-01'])));
       $this->assertSame([], ProofExport::select($this->filters($entityId, ['mode' => 'paper'])));
       $this->assertSame($expected, ProofExport::select($this->filters($entityId, ['itemtype' => 'Computer', 'item' => 'PC-EXPORT'])));
       $this->assertSame([], ProofExport::select($this->filters($entityId, ['item' => 'inexistant'])));
   }

    /** @return array<string, int> identifiant par type de document, tous lies au fichier de $sheet */
   private function otherDocuments(int $entityId, Assetsign $sheet): array {
       global $DB;

       $common = ['entities_id' => $entityId, 'documents_id' => (int) $sheet->fields['document_id_signed']];
       $hash = (string) hash_file('sha256', $this->documentPath($sheet));
       $now = date('Y-m-d H:i:s');
       $ids = [];
      foreach ([ProofExport::KIND_ATTESTATION => CampaignLogic::TYPE_HOLDING, ProofExport::KIND_CHARTER => CampaignLogic::TYPE_CHARTER] as $kind => $type) {
          $DB->insert(Campaign::getTable(), ['name' => 'PHPUnit ' . $kind, 'type' => $type, 'entities_id' => $entityId]);
          $DB->insert(Attestation::getTable(), $common + [
              'plugin_assetsign_campaigns_id' => (int) $DB->insertId(), 'users_id' => 2, 'signature_hash' => strtoupper($hash),
              'status' => CampaignLogic::ATTESTATION_CONFIRMED, 'date_answered' => $now,
          ]);
          $ids[$kind] = (int) $DB->insertId();
      }
       $DB->insert(Departure::getTable(), [
           'entities_id' => $entityId, 'users_id' => 2, 'status' => DepartureLogic::STATUS_SIGNED, 'date_signed' => $now,
           'document_id_summary' => $common['documents_id'],
       ]);
       $ids[ProofExport::KIND_DEPARTURE] = (int) $DB->insertId();
       $DB->insert(WipeAttestation::getTable(), $common + [
           'itemtype' => 'Computer', 'items_id' => (int) $sheet->fields['items_id'], 'users_id_tech' => 2,
           'signer_name' => '=PHPUnit technicien', 'signed_at' => $now, 'pdf_hash' => $hash,
       ]);
       $ids[ProofExport::KIND_WIPE] = (int) $DB->insertId();

       return $ids;
   }

   public function testEveryKindOfDocumentIsExportedWithItsProof(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Export types');
       $sheet = $this->signedSheet($entityId);
       $ids = [ProofExport::KIND_SHEET => $sheet->getID()] + $this->otherDocuments($entityId, $sheet);
       $hash = hash_file('sha256', $this->documentPath($sheet));
       $kinds = fn (array $input): array => array_column(ProofExport::select($this->filters($entityId, $input)), 'k');

       $items = ProofExport::select($this->filters($entityId));
       $this->assertSame($ids, array_column($items, 'i', 'k'));
       // Un filtre propre aux fiches ou au materiel ecarte les documents qu'il ne concerne pas.
       $this->assertSame([ProofExport::KIND_SHEET], $kinds(['sheet_type' => Assetsign::TYPE_HANDOVER]));
       $this->assertSame([ProofExport::KIND_SHEET, ProofExport::KIND_WIPE], $kinds(['itemtype' => 'Computer']));
       $this->assertSame([ProofExport::KIND_CHARTER], $kinds(['kinds' => [ProofExport::KIND_CHARTER], 'users_id' => 2]));
       $this->assertSame([], $kinds(['users_id' => 999999]));

       $path = $this->zipPath();
       $this->assertSame(['files' => 5, 'missing' => 0], ProofExport::build($items, $path, 2));
       $rows = array_column(array_slice($this->open($path)['rows'], 1), null, 1);
       $recorded = [
           Assetsign::displayReference($sheet->fields)      => $hash,
           'ATT-' . $ids[ProofExport::KIND_ATTESTATION]     => $hash,
           'ATT-' . $ids[ProofExport::KIND_CHARTER]         => $hash,
           'DEP-' . $ids[ProofExport::KIND_DEPARTURE]       => '',
           'EFF-' . $ids[ProofExport::KIND_WIPE]            => $hash,
       ];
       $this->assertSame($recorded, array_map(static fn (array $row): string => $row[8], $rows));
      foreach ($rows as $reference => $row) {
          $this->assertSame($hash, $row[9], (string) $reference);
          $this->assertNotSame('', $row[2], (string) $reference);
      }
       $this->assertCount(5, array_unique(array_column($rows, 0)), 'un nom de fichier par document');
       $this->assertStringStartsWith("'=PHPUnit", $rows['EFF-' . $ids[ProofExport::KIND_WIPE]][3], 'cellule neutralisee');
   }

   public function testPaperScanAndTypedNameAreDescribed(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Export methodes');
       $paper = $this->signedSheet($entityId);
       $typed = $this->signedSheet($entityId);
       $DB->update(Assetsign::getTable(), [
           'status' => Assetsign::STATUS_SIGNED_ON_PAPER, 'document_id_paper_scan' => (int) $paper->fields['document_id_signed'], 'document_id_signed' => 0,
       ], ['id' => $paper->getID()]);
       $DB->update(Signature::getTable(), ['signature_method' => Signature::METHOD_TYPED], ['plugin_assetsign_assetsigns_id' => $typed->getID()]);

       $items = ProofExport::select($this->filters($entityId, ['mode' => 'paper']));
       $this->assertSame([['k' => ProofExport::KIND_SHEET, 'i' => $paper->getID()]], $items);
       $items = ProofExport::select($this->filters($entityId));
       $path = $this->zipPath();
       $this->assertSame(['files' => 2, 'missing' => 0], ProofExport::build($items, $path, 2));
       $rows = $this->open($path)['rows'];
       $this->assertNotSame('', $rows[1][7]);
       $this->assertNotSame($rows[1][7], $rows[2][7], 'methodes de signature distinctes');
   }

    /** @param list<int> $ids */
   private function exportSheets(array $ids): array {
       $ma = new MassiveAction([
           'items'       => [Assetsign::class => array_combine($ids, $ids)],
           'action'      => 'export_proofs',
           'processor'   => Assetsign::class,
           'action_name' => 'export_proofs',
       ], [], 'process');

       return $ma->process();
   }

   public function testMassiveActionPreparesAnArchiveOfTheSignedSheetsOnly(): void {
       global $DB;

       $_SESSION['glpiID'] = 2;
       $DB->delete(ProofExport::TABLE, ['users_id' => 2]);
       $entityId = $this->createTestEntity(0, 'PHPUnit Export action');
       $signed = $this->signedSheet($entityId)->getID();
       $pending = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT)->getID();

       $this->assertContains('export_proofs', array_map(
           static fn (string $key): string => substr($key, (int) strrpos($key, MassiveAction::CLASS_ACTION_SEPARATOR) + strlen(MassiveAction::CLASS_ACTION_SEPARATOR)),
           array_keys((new Assetsign())->getSpecificMassiveActions())
       ));
       $this->assertSame(0, $this->exportSheets([$pending])['ok']);
       $this->assertSame([], ProofExport::listFor(2));

       $results = $this->exportSheets([$signed, $pending]);
       $this->assertSame([1, 1], [$results['ok'], $results['ko']]);
       $archives = ProofExport::listFor(2);
       $this->assertCount(1, $archives);
       $this->assertSame([ProofExport::STATUS_READY, 1, 1], [
           (int) $archives[0]['status'], (int) $archives[0]['nb_files'], (int) $archives[0]['delete_after_download'],
       ]);
       $path = ProofExport::getDirectory() . '/' . $archives[0]['file_name'];
       $this->files[] = $path;
       $this->assertFileExists($path);

       ProofExport::delete((int) $archives[0]['id'], 3);
       $this->assertFileExists($path, 'supprimee par son demandeur seulement');
       ProofExport::delete((int) $archives[0]['id'], 2);
       $this->assertFileDoesNotExist($path);
   }

   public function testScheduledTaskPreparesPendingArchives(): void {
       global $DB;

       $DB->delete(ProofExport::TABLE, ['status' => ProofExport::STATUS_PENDING]);
       $entityId = $this->createTestEntity(0, 'PHPUnit Export tache');
       $sheet = $this->signedSheet($entityId);
       $id = ProofExport::queue([['k' => ProofExport::KIND_SHEET, 'i' => $sheet->getID()]], 2);

       $this->assertSame(1, ProofExport::cronAssetsignProofExport(new \CronTask()));
       $row = $DB->request(['FROM' => ProofExport::TABLE, 'WHERE' => ['id' => $id]])->current();
       $this->files[] = ProofExport::getDirectory() . '/' . $row['file_name'];
       $this->assertSame(ProofExport::STATUS_READY, (int) $row['status']);
       $this->assertArrayHasKey('description', ProofExport::cronInfo('assetsignProofExport'));
       $this->assertSame([], ProofExport::cronInfo('autre'));
   }

   public function testLogNeverHoldsTheSearchedText(): void {
       global $DB;

       ProofExport::log(3, $this->filters(7, ['item' => 'PC-de-Martin', 'users_id' => 12]));
       $row = $DB->request(['FROM' => 'glpi_events', 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
       $this->assertStringContainsString('users_id=12', $row['message']);
       $this->assertStringContainsString('entities_id=7', $row['message']);
       $this->assertStringNotContainsString('Martin', $row['message']);
   }

   public function testSafeNamesHaveNoPathAndNoCollision(): void {
       $used = [];
       $first = ProofExport::safeName('../../etc/passwd', 'pdf', $used);
       $this->assertSame('etc-passwd.pdf', $first);
       $this->assertSame('ETC-Passwd_2.pdf', ProofExport::safeName('ETC\\Passwd', 'pdf', $used));
       $this->assertSame('document.pdf', ProofExport::safeName('..', 'pdf', $used));
   }

   public function testFiltersAreSanitized(): void {
       $filters = ProofExport::normalizeFilters([
           'date_from' => '2026-02-31', 'kinds' => ['sheet', 'autre'], 'mode' => 'x', 'itemtype' => 'User', 'users_id' => '-4',
       ]);
       $this->assertSame('', $filters['date_from']);
       $this->assertSame(['sheet'], $filters['kinds']);
       $this->assertSame('all', $filters['mode']);
       $this->assertSame('', $filters['itemtype']);
       $this->assertSame(0, $filters['users_id']);
       $this->assertSame(1, ProofExport::clampDays(0));
       $this->assertSame(ProofExport::MAX_DAYS, ProofExport::clampDays(1000));
       $this->assertTrue(ProofExport::isImmediate(ProofExport::IMMEDIATE_MAX_FILES, ProofExport::IMMEDIATE_MAX_BYTES));
       $this->assertFalse(ProofExport::isImmediate(ProofExport::IMMEDIATE_MAX_FILES + 1, 0));
       $this->expectException(\RuntimeException::class);
       ProofExport::measure(array_fill(0, ProofExport::MAX_FILES + 1, ['k' => ProofExport::KIND_SHEET, 'i' => 0]));
   }

   public function testQueuedArchiveIsOnlyForItsRequesterAndIsPurged(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Export file');
       $sheet = $this->signedSheet($entityId);
       $_SESSION['glpiID'] = 2;
       $id = ProofExport::queue(ProofExport::select($this->filters($entityId)), 2);
       $this->assertNull(ProofExport::downloadable($id), 'pas encore prete');

       $this->assertTrue(ProofExport::process($id));
       $this->assertFalse(ProofExport::process($id), 'deja traitee');
       $archive = ProofExport::downloadable($id);
       $this->assertNotNull($archive);
       $this->files[] = $archive['path'];
       $this->assertStringStartsWith(GLPI_PLUGIN_DOC_DIR, $archive['path']);

       $_SESSION['glpiID'] = 3;
       $this->assertNull(ProofExport::downloadable($id), 'un autre que le demandeur');
       $_SESSION['glpiID'] = 2;

       $entities = $_SESSION['glpiactiveentities'];
       $_SESSION['glpiactiveentities'] = [0];
      try {
          ProofExport::downloadable($id);
          $this->fail('droits perdus : refus attendu');
      } catch (\RuntimeException $e) {
          $this->assertNotSame('', $e->getMessage());
      }
       $_SESSION['glpiactiveentities'] = $entities;

       ProofExport::purge();
       $this->assertFileExists($archive['path']);
       $DB->update(ProofExport::TABLE, ['date_creation' => '2000-01-01 00:00:00'], ['id' => $id]);
       $this->assertSame(1, ProofExport::purge());
       $this->assertFileDoesNotExist($archive['path']);
       $this->assertSame(0, countElementsInTable(ProofExport::TABLE, ['id' => $id]));
       $this->assertGreaterThan(0, $sheet->getID());
   }

   public function testOnlyExportArchivesCanBeRemoved(): void {
       $temporary = GLPI_TMP_DIR . '/' . ProofExport::TEMPORARY_PREFIX . 'phpunit.zip';
       $foreign = GLPI_TMP_DIR . '/phpunit-autre.zip';
       $notZip = GLPI_TMP_DIR . '/' . ProofExport::TEMPORARY_PREFIX . 'phpunit.pdf';
      foreach ([$temporary, $foreign, $notZip] as $file) {
          $this->files[] = $file;
          file_put_contents($file, 'phpunit');
          ProofExport::removeArchive($file);
      }
       ProofExport::removeArchive('');

       $this->assertFileDoesNotExist($temporary);
       $this->assertFileExists($foreign);
       $this->assertFileExists($notZip);
   }

   public function testLimitOfArchivesPerUserAndCronTask(): void {
       for ($i = 0; $i < ProofExport::MAX_ARCHIVES_PER_USER; $i++) {
           ProofExport::queue([], 999999);
       }
       $task = new \CronTask();
       $this->assertTrue($task->getFromDBbyName(ProofExport::class, 'assetsignProofExport'), 'tache enregistree');
       $this->expectException(\RuntimeException::class);
       ProofExport::queue([], 999999);
   }
}
