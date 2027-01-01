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

use GlpiPlugin\Assetsign\PhysicalInventory;
use GlpiPlugin\Assetsign\Profile;

/**
 * Issue #368 : inventaire physique par scan des etiquettes QR.
 */
final class PhysicalInventoryTest extends AssetsignTestCase
{
   private function computer(int $entityId, string $name, int $locationId, string $serial = ''): \Computer {
       $computer = $this->createTestComputer($entityId, $name);
       $computer->update(['id' => $computer->getID(), 'locations_id' => $locationId, 'serial' => $serial]);
       $computer->getFromDB($computer->getID());
       return $computer;
   }

   private function campaign(int $entityId, int $locationId): PhysicalInventory {
       $campaign = new PhysicalInventory();
       $id = (int) $campaign->add([
           'name'                 => 'PHPUnit inventaire',
           'entities_id'          => $entityId,
           'locations_id'         => $locationId,
           'include_sublocations' => 0,
           'users_id'             => 2,
       ]);
       $this->assertGreaterThan(0, $id);
       $campaign->getFromDB($id);
       return $campaign;
   }

   public function testReconcilesFoundMovedMissingAndExtra(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire physique');
       $other = $this->createTestEntity(0, 'PHPUnit Inventaire autre entite');
       $room = $this->createTestLocation('PHPUnit salle 101');
       $elsewhere = $this->createTestLocation('PHPUnit salle 202');

       $found = $this->computer($entityId, 'PHPUNIT-INV-TROUVE', $room, 'SN-INV-001');
       $moved = $this->computer($entityId, 'PHPUNIT-INV-AILLEURS', $elsewhere, 'SN-INV-002');
       $missing = $this->computer($entityId, 'PHPUNIT-INV-ABSENT', $room, 'SN-INV-003');
       $foreign = $this->computer($other, 'PHPUNIT-INV-AUTRE', $room, 'SN-INV-004');

       $campaign = $this->campaign($entityId, $room);
       $entities = [$entityId];

       // Etiquette QR du plugin : URL absolue du formulaire du materiel.
       $qr = 'https://glpi.example.org' . \Computer::getFormURLWithID($found->getID()) . '&forcetab=GlpiPlugin%5CAssetsign%5CPassportEvent%241';
       $result = $campaign->recordScan($qr, 2, $entities);
       $this->assertSame('recorded', $result['result']);
       $this->assertSame(PhysicalInventory::STATUS_FOUND, $result['status']);
       $this->assertSame('duplicate', $campaign->recordScan($qr, 2, $entities)['result']);

       $this->assertSame(PhysicalInventory::STATUS_MOVED, $campaign->recordScan('SN-INV-002', 2, $entities)['status']);
       // Materiel d'une autre entite : inconnu (en trop), rien n'en est revele.
       $this->assertSame(PhysicalInventory::STATUS_EXTRA, $campaign->recordScan('SN-INV-004', 2, $entities)['status']);
       $this->assertSame(PhysicalInventory::STATUS_EXTRA, $campaign->recordScan('=CODE-INCONNU', 2, $entities)['status']);
       $this->assertSame('empty', $campaign->recordScan('   ', 2, $entities)['result']);

       $report = $campaign->getReport($entities);
       $this->assertSame(
           [PhysicalInventory::STATUS_FOUND => 1, PhysicalInventory::STATUS_MOVED => 1, PhysicalInventory::STATUS_MISSING => 1, PhysicalInventory::STATUS_EXTRA => 2, PhysicalInventory::STATUS_EXTRA_DUPLICATE => 0],
           $report['counts']
       );
       $names = array_column($report['rows'], 'name', 'status');
       $this->assertSame('PHPUNIT-INV-ABSENT', $names[PhysicalInventory::STATUS_MISSING]);
       $this->assertNotContains('PHPUNIT-INV-AUTRE', array_column($report['rows'], 'name'));
       $this->assertSame(PhysicalInventory::STATUS_MISSING, $report['rows'][0]['status']);

       // Lecture seule sur les actifs : ni lieu ni entite modifies.
       foreach ([[$found, $room], [$moved, $elsewhere], [$missing, $room], [$foreign, $room]] as [$computer, $location]) {
           $reloaded = new \Computer();
           $reloaded->getFromDB($computer->getID());
           $this->assertSame($location, (int) $reloaded->fields['locations_id']);
       }

       // Export CSV : en-tete + une ligne par resultat, formule neutralisee.
       $csv = PhysicalInventory::toCsv($report['rows']);
       $this->assertCount(6, array_filter(explode("\n", trim($csv))));
       $this->assertStringContainsString("'=CODE-INCONNU", $csv);
       $this->assertStringContainsString('SN-INV-003', $csv);
   }

   public function testDuplicateCodeMarksExpectedItemsFound(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire doublon attendu');
       $room = $this->createTestLocation('PHPUnit salle 606');
       $elsewhere = $this->createTestLocation('PHPUnit salle 707');
       $this->computer($entityId, 'PHPUNIT-INV-DBL-A', $room, 'SN-INV-DBL');
       $this->computer($entityId, 'PHPUNIT-INV-DBL-B', $room, 'SN-INV-DBL');
       $this->computer($entityId, 'PHPUNIT-INV-DBL-C', $elsewhere, 'SN-INV-DBL');

       $campaign = $this->campaign($entityId, $room);
       $result = $campaign->recordScan('SN-INV-DBL', 2, [$entityId]);
       $this->assertSame('recorded', $result['result']);
       $this->assertSame(PhysicalInventory::STATUS_FOUND, $result['status']);
       // Seuls les deux materiels attendus dans la salle sont marques trouves.
       $this->assertSame(2, $campaign->countScans());
       // Deuxieme passage de la douchette : rien de plus.
       $this->assertSame('duplicate', $campaign->recordScan('SN-INV-DBL', 2, [$entityId])['result']);
       $this->assertSame(2, $campaign->countScans());

       $report = $campaign->getReport([$entityId]);
       $this->assertSame(2, $report['counts'][PhysicalInventory::STATUS_FOUND]);
       $this->assertSame(0, $report['counts'][PhysicalInventory::STATUS_MISSING]);
       $this->assertSame(0, $report['counts'][PhysicalInventory::STATUS_EXTRA_DUPLICATE]);
       $this->assertNotContains('PHPUNIT-INV-DBL-C', array_column($report['rows'], 'name'));
   }

   public function testDuplicateCodeWithNoExpectedItemIsExtraDuplicate(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire doublon en trop');
       $room = $this->createTestLocation('PHPUnit salle 808');
       $elsewhere = $this->createTestLocation('PHPUnit salle 909');
       $this->computer($entityId, 'PHPUNIT-INV-TROP-A', $elsewhere, 'SN-INV-TROP');
       $this->computer($entityId, 'PHPUNIT-INV-TROP-B', $elsewhere, 'SN-INV-TROP');

       $campaign = $this->campaign($entityId, $room);
       $result = $campaign->recordScan('SN-INV-TROP', 2, [$entityId]);
       $this->assertSame('recorded', $result['result']);
       $this->assertSame(PhysicalInventory::STATUS_EXTRA_DUPLICATE, $result['status']);
       $this->assertSame(1, $campaign->countScans());
       $this->assertSame('duplicate', $campaign->recordScan('SN-INV-TROP', 2, [$entityId])['result']);
       $this->assertSame(1, $campaign->countScans());

       $report = $campaign->getReport([$entityId]);
       $this->assertSame(1, $report['counts'][PhysicalInventory::STATUS_EXTRA_DUPLICATE]);
       $this->assertSame(0, $report['counts'][PhysicalInventory::STATUS_EXTRA]);
       $row = $report['rows'][0];
       $this->assertSame(PhysicalInventory::STATUS_EXTRA_DUPLICATE, $row['status']);
       $this->assertSame('SN-INV-TROP', $row['code']);
       $this->assertSame(PhysicalInventory::getStatusLabels()[PhysicalInventory::STATUS_EXTRA_DUPLICATE], $row['label']);
       // Export CSV : la ligne porte le meme libelle que le rapport.
       $this->assertStringContainsString($row['label'], PhysicalInventory::toCsv($report['rows']));

       // Le rapport seul (rechargé apres chaque saisie) affiche le statut.
       $html = \Glpi\Application\View\TemplateRenderer::getInstance()->render('@assetsign/physicalinventory_report.html.twig', [
           'report'   => $report,
           'labels'   => PhysicalInventory::getStatusLabels(),
           'colors'   => PhysicalInventory::getStatusColors(),
           'self_url' => '/plugins/assetsign/front/physicalinventory.form.php?id=' . $campaign->getID(),
       ]);
       $this->assertStringContainsString('SN-INV-TROP', $html);
       $this->assertStringContainsString('bg-info-subtle', $html);
   }

   public function testClosedCampaignRefusesScans(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire clos');
       $room = $this->createTestLocation('PHPUnit salle 303');
       $this->computer($entityId, 'PHPUNIT-INV-DOUBLE', $room, 'SN-INV-DOUBLE');
       $campaign = $this->campaign($entityId, $room);

       $this->assertTrue($campaign->close());
       $campaign->getFromDB($campaign->getID());
       $this->assertFalse($campaign->isOpen());
       $this->assertSame('closed', $campaign->recordScan('PHPUNIT-INV-DOUBLE', 2, [$entityId])['result']);
       $this->assertSame(0, $campaign->countScans());

       $id = $campaign->getID();
       $campaign->delete(['id' => $id], true);
       global $DB;
       $this->assertSame(0, $DB->request(['FROM' => PhysicalInventory::SCANS_TABLE, 'WHERE' => ['physicalinventories_id' => $id]])->count());
   }

   public function testLaunchRequiresNameAndVisibleLocation(): void {
       $this->assertNull(PhysicalInventory::launch(['name' => '', 'locations_id' => 1], 2));
       $this->assertNull(PhysicalInventory::launch(['name' => 'PHPUnit', 'locations_id' => 0], 2));
       $this->assertSame([], PhysicalInventory::resolveCode('https://glpi.example.org/front/computer.form.php?id=0', ['Computer'], [0]));
   }

   public function testLaunchOpensTheCampaignOnAVisibleLocation(): void {
       $room = $this->createTestLocation('PHPUnit salle 505');

       $campaign = PhysicalInventory::launch([
           'name'                 => '  Inventaire fictif du printemps  ',
           'locations_id'         => $room,
           'include_sublocations' => '1',
           'comment'              => 'Campagne de démonstration',
       ], 2);

       $this->assertNotNull($campaign);
       $this->assertSame('Inventaire fictif du printemps', $campaign->fields['name'], 'Nom sans espaces autour.');
       $this->assertSame($room, (int) $campaign->fields['locations_id']);
       $this->assertSame(1, (int) $campaign->fields['include_sublocations']);
       $this->assertSame(2, (int) $campaign->fields['users_id']);
       $this->assertSame(0, (int) $campaign->fields['is_closed'], 'Une campagne lancée est ouverte.');
       $this->assertSame('Campagne de démonstration', $campaign->fields['comment']);

       $long = PhysicalInventory::launch(['name' => str_repeat('é', 300), 'locations_id' => $room], 2);
       $this->assertNotNull($long);
       $this->assertSame(255, mb_strlen((string) $long->fields['name']), 'Nom coupé à 255 caractères, sans casser un caractère.');
       $this->assertSame(0, (int) $long->fields['include_sublocations']);
   }

   public function testRendersCampaignPageWithEscapedValues(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire rendu');
       $room = $this->createTestLocation('PHPUnit salle 404');
       $campaign = $this->campaign($entityId, $room);
       $campaign->recordScan('<img src=x onerror=alert(1)>', 2, [$entityId]);

       $html = \Glpi\Application\View\TemplateRenderer::getInstance()->render('@assetsign/physicalinventory_form.html.twig', [
           'campaign'   => ['id' => $campaign->getID(), 'name' => '<b>x</b>', 'location' => 'PHPUnit salle 404', 'include_sublocations' => false, 'comment' => '', 'date_creation' => '', 'date_closed' => '', 'is_open' => true],
           'report'     => $campaign->getReport([$entityId]),
           'labels'     => PhysicalInventory::getStatusLabels(),
           'colors'     => PhysicalInventory::getStatusColors(),
           'can_scan'   => true,
           'self_url'   => '/plugins/assetsign/front/physicalinventory.form.php?id=' . $campaign->getID(),
           'list_url'   => '/plugins/assetsign/front/physicalinventory.php',
           'scan_locations' => [$room => '<i>salle</i>'],
           'scan_location'  => $room,
           'scan_url'   => '/plugins/assetsign/front/physicalinventoryscan.php',
           'scan_token' => 'token',
       ]);
       $this->assertStringNotContainsString('<img src=x', $html);
       $this->assertStringNotContainsString('<b>x</b>', $html);
       $this->assertStringContainsString('assetsign-inventory-scanner', $html);
       $this->assertStringContainsString('lib/scan/jsQR.js', $html);
       // Issue #519 : le champ de saisie a le focus a l'ouverture, et le rapport peut etre recharge seul.
       $this->assertMatchesRegularExpression('/<input[^>]*id="pi-code"[^>]*autofocus/', $html);
       $this->assertStringContainsString('fragment=report', $html);
       // Issue #570 : lieu du technicien (echappe), un filtre par colonne.
       $this->assertStringNotContainsString('<i>salle</i>', $html);
       $this->assertMatchesRegularExpression('/<option value="' . $room . '" selected>/', $html);
       $this->assertSame(6, substr_count($html, 'data-filter="'));
   }

    /**
     * Lieu cree par GLPI (arborescence reelle). Ne pas melanger avec createTestLocation() dans un
     * meme test : ses identifiants fixes entreraient en collision avec l'auto-increment.
     */
   private function treeLocation(string $name, int $parentId = 0): int {
       return (int) (new \Location())->add(['name' => $name, 'locations_id' => $parentId, 'entities_id' => 0, 'is_recursive' => 1]);
   }

    /** @return array{int, int, int, int} entite, etage, salle 1, salle 2 (sous-lieux de l'etage) */
   private function floor(string $name): array {
       $entityId = $this->createTestEntity(0, 'PHPUnit ' . $name);
       $floor = $this->treeLocation('PHPUnit etage ' . $name);
       $rooms = [];
      foreach (['1', '2'] as $number) {
          $rooms[] = $this->treeLocation('PHPUnit salle ' . $number, $floor);
      }
       return [$entityId, $floor, $rooms[0], $rooms[1]];
   }

   public function testScanLocationIsLimitedToTheCampaign(): void {
       [$entityId, $floor, $room1, $room2] = $this->floor('lieux');
       $outside = $this->treeLocation('PHPUnit hors campagne');
       $campaign = $this->campaign($entityId, $floor);

       // Sans les sous-lieux : seul le lieu de la campagne est propose et accepte.
       $this->assertSame([$floor], array_keys($campaign->getScanLocations()));
       $this->assertSame('location', $campaign->recordScan('PHPUNIT-CODE', 2, [$entityId], $room1)['result']);

       $campaign->update(['id' => $campaign->getID(), 'include_sublocations' => 1]);
       $this->assertSame([$floor, $room1, $room2], array_keys($campaign->getScanLocations()));
       $this->assertSame('location', $campaign->recordScan('PHPUNIT-CODE', 2, [$entityId], $outside)['result']);
       $this->assertSame(0, $campaign->countScans());
       $this->assertSame('recorded', $campaign->recordScan('PHPUNIT-CODE', 2, [$entityId], $room1)['result']);
       $this->assertStringContainsString('PHPUnit salle 1', (string) $campaign->getReport([$entityId])['rows'][0]['scan_location']);

       PhysicalInventory::rememberScanLocation($campaign->getID(), $room1);
       $this->assertSame($room1, PhysicalInventory::getRememberedScanLocation($campaign->getID()));
       $this->assertSame(0, PhysicalInventory::getRememberedScanLocation($campaign->getID() + 1));
   }

   public function testScanLocationDecidesFoundOrMoved(): void {
       [$entityId, $floor, $room1, $room2] = $this->floor('statuts');
       $this->computer($entityId, 'PHPUNIT-LIEU-A', $room1, 'SN-LIEU-A');
       $this->computer($entityId, 'PHPUNIT-LIEU-B', $room2, 'SN-LIEU-B');
       $this->computer($entityId, 'PHPUNIT-LIEU-C', $room2, 'SN-LIEU-C');
       $this->computer($entityId, 'PHPUNIT-LIEU-D1', $room1, 'SN-LIEU-D');
       $this->computer($entityId, 'PHPUNIT-LIEU-D2', $room2, 'SN-LIEU-D');
       $this->computer($entityId, 'PHPUNIT-LIEU-E1', $room2, 'SN-LIEU-E');
       $this->computer($entityId, 'PHPUNIT-LIEU-E2', $room2, 'SN-LIEU-E');
       $campaign = $this->campaign($entityId, $floor);
       $campaign->update(['id' => $campaign->getID(), 'include_sublocations' => 1]);
       $entities = [$entityId];

       $this->assertSame(PhysicalInventory::STATUS_FOUND, $campaign->recordScan('SN-LIEU-A', 2, $entities, $room1)['status']);
       // Range dans la salle 2 selon GLPI, scanne dans la salle 1 : ecart.
       $this->assertSame(PhysicalInventory::STATUS_MOVED, $campaign->recordScan('SN-LIEU-B', 2, $entities, $room1)['status']);
       // Sans lieu precis : tout l'etage convient.
       $this->assertSame(PhysicalInventory::STATUS_FOUND, $campaign->recordScan('SN-LIEU-C', 2, $entities)['status']);
       // Doublon : celui de la salle ou se trouve le technicien, puis, a defaut, ceux de la campagne.
       $this->assertSame(PhysicalInventory::STATUS_FOUND, $campaign->recordScan('SN-LIEU-D', 2, $entities, $room1)['status']);
       $this->assertSame(PhysicalInventory::STATUS_MOVED, $campaign->recordScan('SN-LIEU-E', 2, $entities, $room1)['status']);

       $statuses = array_column($campaign->getReport($entities)['rows'], 'status', 'name');
       ksort($statuses);
       $this->assertSame([
           'PHPUNIT-LIEU-A'  => PhysicalInventory::STATUS_FOUND,
           'PHPUNIT-LIEU-B'  => PhysicalInventory::STATUS_MOVED,
           'PHPUNIT-LIEU-C'  => PhysicalInventory::STATUS_FOUND,
           'PHPUNIT-LIEU-D1' => PhysicalInventory::STATUS_FOUND,
           'PHPUNIT-LIEU-D2' => PhysicalInventory::STATUS_MISSING,
           'PHPUNIT-LIEU-E1' => PhysicalInventory::STATUS_MOVED,
           'PHPUNIT-LIEU-E2' => PhysicalInventory::STATUS_MOVED,
       ], $statuses);
   }

   public function testDeletedRowIsTracedAndCanBeScannedAgain(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire suppression');
       $other = $this->createTestEntity(0, 'PHPUnit Inventaire suppression autre');
       $room = $this->createTestLocation('PHPUnit salle suppression');
       $this->computer($entityId, 'PHPUNIT-SUPPR', $room, 'SN-SUPPR');
       $campaign = $this->campaign($entityId, $room);
       $second = $this->campaign($entityId, $room);
       $campaign->recordScan('SN-SUPPR', 2, [$entityId]);
       $campaign->recordScan('ERREUR', 2, [$entityId]);
       $ids = array_column($campaign->getReport([$entityId])['rows'], 'scan_id', 'code');

       $this->assertNull($second->deleteScan($ids['ERREUR'], 2, [$entityId]), 'Ligne d\'une autre campagne.');
       $this->assertNull($campaign->deleteScan($ids['SN-SUPPR'], 2, [$other]), 'Matériel hors des entités de l\'utilisateur.');
       $this->assertSame(2, $campaign->countScans());

       $this->assertSame('ERREUR', $campaign->deleteScan($ids['ERREUR'], 2, [$entityId]));
       $this->assertNull($campaign->deleteScan($ids['ERREUR'], 2, [$entityId]), 'Déjà supprimée.');
       $this->assertSame('PHPUNIT-SUPPR', $campaign->deleteScan($ids['SN-SUPPR'], 2, [$entityId]));
       $this->assertSame(0, $campaign->countScans());

       $report = $campaign->getReport([$entityId]);
       $this->assertSame([PhysicalInventory::STATUS_MISSING], array_column($report['rows'], 'status'), 'Le matériel attendu redevient absent.');
       $this->assertSame(['PHPUNIT-SUPPR', ''], array_column($report['deleted'], 'name'));
       $this->assertSame(getUserName(2), $report['deleted'][0]['deleted_by']);
       $this->assertNotSame('', $report['deleted'][0]['date_deleted']);
       $this->assertCount(1, $campaign->getReport([$other])['deleted'], 'Le matériel d\'une autre entité n\'est pas montré.');

       $html = $this->renderReport($campaign, $report, true);
       $this->assertStringContainsString('ERREUR', $html);
       $this->assertStringNotContainsString('name="delete_scan"', $html, 'Un matériel absent n\'a pas de ligne à supprimer.');

       // Le code peut etre scanne de nouveau ; campagne cloturee : plus de suppression.
       $this->assertSame('recorded', $campaign->recordScan('SN-SUPPR', 2, [$entityId])['result']);
       $report = $campaign->getReport([$entityId]);
       $this->assertStringContainsString('name="delete_scan"', $this->renderReport($campaign, $report, true));
       $this->assertStringNotContainsString('name="delete_scan"', $this->renderReport($campaign, $report, false));
       $campaign->close();
       $this->assertNull($campaign->deleteScan($report['rows'][0]['scan_id'], 2, [$entityId]));
   }

    /** @param array<string, mixed> $report */
   private function renderReport(PhysicalInventory $campaign, array $report, bool $canScan): string {
       return \Glpi\Application\View\TemplateRenderer::getInstance()->render('@assetsign/physicalinventory_report.html.twig', [
           'report'   => $report,
           'labels'   => PhysicalInventory::getStatusLabels(),
           'colors'   => PhysicalInventory::getStatusColors(),
           'self_url' => '/plugins/assetsign/front/physicalinventory.form.php?id=' . $campaign->getID(),
           'can_scan' => $canScan,
       ]);
   }

    /** @return list<string> messages des journaux de GLPI pour une campagne */
   private function logs(int $id): array {
       global $DB;

       return array_column(iterator_to_array($DB->request([
           'SELECT' => ['message'],
           'FROM'   => 'glpi_events',
           'WHERE'  => ['message' => ['LIKE', '%n° ' . $id . ' %'], 'service' => 'inventory'],
           'ORDER'  => 'id',
       ]), false), 'message');
   }

    /** Issue #709 : une campagne se renomme, ouverte ou clôturée, sans toucher à ses scans. */
   public function testRenamesAnOpenOrClosedCampaign(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire renommer');
       $campaign = $this->campaign($entityId, $this->createTestLocation('PHPUnit salle renommer'));
       $campaign->recordScan('SN-RENOMMER', 2, [$entityId]);

       $campaign->rename("  Rez-de-chaussée\n 2027 ");
       $this->assertSame('Rez-de-chaussée 2027', $campaign->fields['name']);
       $campaign->close();
       $campaign->rename('Archives <b>');
       $reloaded = new PhysicalInventory();
       $this->assertTrue($reloaded->getFromDB($campaign->getID()));
       $this->assertSame('Archives <b>', $reloaded->fields['name']);
       $this->assertFalse($reloaded->isOpen());
       $this->assertSame(1, $reloaded->countScans());
       $this->assertCount(2, $this->logs($campaign->getID()));

       // Même nom : rien à enregistrer. Vide ou trop long : refusé.
       $campaign->rename('Archives <b>');
       $this->assertCount(2, $this->logs($campaign->getID()));
      foreach ([" \t ", str_repeat('é', 256)] as $name) {
         try {
             $campaign->rename($name);
             $this->fail('Nom accepté.');
         } catch (\RuntimeException $e) {
             $this->assertNotSame('', $e->getMessage());
         }
      }
       $this->assertSame('Archives <b>', $campaign->fields['name']);
   }

    /** Issue #709 : la suppression a son droit, distinct de la modification. */
   public function testDeletionHasItsOwnRight(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire droits');
       $campaign = $this->campaign($entityId, $this->createTestLocation('PHPUnit salle droits'));
       $id = $campaign->getID();
       $saved = $_SESSION['glpiactiveprofile'][Profile::RIGHT_INVENTORY] ?? 0;
      try {
         foreach ([
            [0, false, false, false],
            [READ, true, false, false],
            [READ | UPDATE, true, true, false],
            [READ | PURGE, true, false, true],
         ] as [$rights, $read, $update, $purge]) {
             $_SESSION['glpiactiveprofile'][Profile::RIGHT_INVENTORY] = $rights;
             $this->assertSame([$read, $update, $purge], [(bool) $campaign->can($id, READ), (bool) $campaign->can($id, UPDATE), (bool) $campaign->can($id, PURGE)], "droits $rights");
         }
      } finally {
          $_SESSION['glpiactiveprofile'][Profile::RIGHT_INVENTORY] = $saved;
      }
   }

    /** Issue #709 : sans confirmation, rien n'est supprimé dès qu'il y a des scans ou une clôture. */
   public function testDeletionNeedsAConfirmationWhenThereIsAProof(): void {
       global $DB;

       $entityId = $this->createTestEntity(0, 'PHPUnit Inventaire suppression');
       $room = $this->createTestLocation('PHPUnit salle suppression');
       $computer = $this->computer($entityId, 'PHPUNIT-INV-GARDE', $room, 'SN-GARDE');

       $empty = $this->campaign($entityId, $room);
       $this->assertFalse($empty->getDeletionImpact()['needs_confirmation']);
       $this->assertTrue($empty->delete(['id' => $empty->getID()], true));

       $closed = $this->campaign($entityId, $room);
       $closed->close();
       $this->assertFalse($closed->delete(['id' => $closed->getID()], true));
       $this->assertSame(1, countElementsInTable(PhysicalInventory::getTable(), ['id' => $closed->getID()]));

       $campaign = $this->campaign($entityId, $room);
       $id = $campaign->getID();
       $campaign->recordScan('SN-GARDE', 2, [$entityId]);
       $campaign->recordScan('SN-INCONNU', 2, [$entityId]);
       $scan = $DB->request(['FROM' => PhysicalInventory::SCANS_TABLE, 'WHERE' => ['physicalinventories_id' => $id, 'code' => 'SN-INCONNU']])->current();
       $this->assertNotNull($campaign->deleteScan((int) $scan['id'], 2, [$entityId]));
       $this->assertSame(['scans' => 2, 'is_closed' => false, 'needs_confirmation' => true], $campaign->getDeletionImpact());
       $this->assertFalse($campaign->delete(['id' => $id], true));
       $this->assertSame(2, countElementsInTable(PhysicalInventory::SCANS_TABLE, ['physicalinventories_id' => $id]));

       $this->assertTrue($campaign->delete(['id' => $id, '_confirm_scans' => true], true));
       $this->assertSame(0, countElementsInTable(PhysicalInventory::getTable(), ['id' => $id]));
       $this->assertSame(0, countElementsInTable(PhysicalInventory::SCANS_TABLE, ['physicalinventories_id' => $id]));
       $this->assertCount(1, $this->logs($id));
       $this->assertTrue((new \Computer())->getFromDB($computer->getID()));
   }
}
