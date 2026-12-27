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
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Replacement;

/**
 * Issue #538 : remplacement d'un materiel par un autre pour la meme personne, sur une seule fiche
 * (remise du nouveau materiel qui vaut restitution de l'ancien). Rien ne change dans GLPI avant la
 * signature ; seuls les rattachements coches sont reportes.
 */
final class ReplacementTest extends AssetsignTestCase
{
   private int $entity;
   private int $holder;

   protected function setUp(): void {
       parent::setUp();
       $this->entity = $this->createTestEntity(0, 'PHPUnit Remplacement');
       Config::upsertForEntity($this->entity, [
           'sign_on_assignment'   => 1,
           'sign_on_return'       => 1,
           'sign_on_reassignment' => 1,
           'enable_passport'      => 1,
           'managed_itemtypes'    => json_encode(['Computer', 'Monitor']),
       ]);
       $this->holder = $this->createTestUser('Alex', 'Remplace');
   }

   private function computer(string $name, int $usersId = 0, array $fields = []): \Computer {
       global $DB;
       $computer = $this->createTestComputer($this->entity, $name);
       $DB->update('glpi_computers', ['users_id' => $usersId] + $fields, ['id' => $computer->getID()]);
       $computer->getFromDB($computer->getID());
       return $computer;
   }

   private function reload(\CommonDBTM $item): \CommonDBTM {
       $item->getFromDB($item->getID());
       return $item;
   }

   private function sheetCount(\CommonDBTM $item): int {
       return count((new Assetsign())->find(['itemtype' => $item->getType(), 'items_id' => $item->getID()]));
   }

   public function testCreatesOneHandoverSheetWithoutChangingGlpi(): void {
       $old = $this->computer('PHPUNIT-REMPL-ANCIEN-1', $this->holder);
       $new = $this->computer('PHPUNIT-REMPL-NOUVEAU-1');

       $sheet = Replacement::create($old, $new, ['reason' => Replacement::REASON_FAILURE, 'condition' => 'Ecran fissure']);

       $this->assertSame(Assetsign::TYPE_HANDOVER, (int) $sheet->fields['type']);
       $this->assertSame($this->holder, (int) $sheet->fields['users_id']);
       $this->assertSame($new->getID(), (int) $sheet->fields['items_id']);
       $this->assertSame(Assetsign::STATUS_SENT, (int) $sheet->fields['status']);
       $this->assertGreaterThan(0, (int) $sheet->fields['document_id_unsigned'], 'PDF genere');
       $this->assertSame(0, $this->sheetCount($old), 'Une seule fiche : aucune restitution separee.');
       $this->assertSame($this->holder, (int) $this->reload($old)->fields['users_id'], 'Rien ne change avant la signature.');
       $this->assertSame(0, (int) $this->reload($new)->fields['users_id']);

       $summary = Replacement::getSummary($sheet);
       $this->assertNotNull($summary);
       $this->assertSame('PHPUNIT-REMPL-ANCIEN-1', $summary['name']);
       $this->assertFalse($summary['done']);
       $this->assertSame([], $summary['carry']);

       $html = (new HandoverPdfBuilder())->renderHtml($sheet);
       $this->assertStringContainsString('data-assetsign-block="replacement"', $html, 'Le PDF porte la section du materiel restitue.');
       $this->assertStringContainsString('PHPUNIT-REMPL-ANCIEN-1', $html);
       $this->assertStringContainsString('Ecran fissure', $html);
   }

   public function testSignatureAssignsNewReleasesOldAndCarriesOnlyCheckedLinks(): void {
       $location = $this->createTestLocation('PHPUnit Remplacement lieu');
       $stock = $this->createTestState('PHPUnit Remplacement stock');
       $old = $this->computer('PHPUNIT-REMPL-ANCIEN-2', $this->holder, ['locations_id' => $location, 'contact' => 'alex.remplace']);
       $new = $this->computer('PHPUNIT-REMPL-NOUVEAU-2');
       $contract = new \Contract();
       $contractId = (int) $contract->add(['name' => 'PHPUnit Remplacement contrat', 'entities_id' => $this->entity]);
       (new \Contract_Item())->add(['contracts_id' => $contractId, 'itemtype' => 'Computer', 'items_id' => $old->getID()]);

       $sheet = Replacement::create($old, $new, [
           'reason'    => Replacement::REASON_RENEWAL,
           'states_id' => $stock,
           'carry'     => [Replacement::CARRY_LOCATION, Replacement::CARRY_CONTRACTS, 'inconnu'],
       ]);
       $sheetsOld = $this->sheetCount($old);
       $sheetsNew = $this->sheetCount($new);

       $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED]);

       $new = $this->reload($new);
       $old = $this->reload($old);
       $this->assertSame($this->holder, (int) $new->fields['users_id'], 'Nouveau materiel attribue a la signature.');
       $this->assertSame($location, (int) $new->fields['locations_id'], 'Lieu coche : reporte.');
       $this->assertSame('', (string) $new->fields['contact'], 'Contact non coche : pas reporte.');
       $this->assertSame(1, countElementsInTable('glpi_contracts_items', ['contracts_id' => $contractId, 'itemtype' => 'Computer', 'items_id' => $new->getID()]));
       $this->assertSame(0, (int) $old->fields['users_id'], 'Ancien materiel restitue.');
       $this->assertSame($stock, (int) $old->fields['states_id'], 'Statut choisi applique a l\'ancien.');
       $this->assertSame($sheetsOld, $this->sheetCount($old), 'Aucune fiche de restitution en plus.');
       $this->assertSame($sheetsNew, $this->sheetCount($new), 'Aucune fiche de remise en plus.');

       $summary = Replacement::getSummary($sheet);
       $this->assertNotNull($summary);
       $this->assertTrue($summary['done']);
       $this->assertCount(2, $summary['carry']);
       $this->assertSame(1, countElementsInTable('glpi_plugin_assetsign_events', [
           'itemtype' => 'Computer', 'items_id' => $old->getID(),
           'source_itemtype' => Assetsign::class, 'source_items_id' => $sheet->getID(),
       ]), 'Le passeport de l\'ancien materiel garde le lien.');

       // Une seconde mise a jour de statut ne rejoue rien.
       $this->assertFalse(Replacement::onSigned($sheet));
   }

   public function testCancelledSheetChangesNothing(): void {
       $old = $this->computer('PHPUNIT-REMPL-ANCIEN-3', $this->holder);
       $new = $this->computer('PHPUNIT-REMPL-NOUVEAU-3');
       $sheet = Replacement::create($old, $new, []);

       $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_CANCELLED]);

       $this->assertSame($this->holder, (int) $this->reload($old)->fields['users_id']);
       $this->assertSame(0, (int) $this->reload($new)->fields['users_id']);
   }

   public function testRefusesImpossibleReplacements(): void {
       $free = $this->computer('PHPUNIT-REMPL-LIBRE');
       $held = $this->computer('PHPUNIT-REMPL-DETENU', $this->holder);
       $other = $this->computer('PHPUNIT-REMPL-AUTRE', $this->createTestUser('Sam', 'Autre'));

       $this->assertNotSame('', Replacement::unavailableReason($free), 'Ancien materiel sans utilisateur.');
       $this->assertNotSame('', Replacement::newItemProblem($held, $held), 'Meme materiel.');
       $this->assertNotSame('', Replacement::newItemProblem($held, $other), 'Nouveau materiel deja attribue.');
       $this->assertSame('', Replacement::newItemProblem($held, $free));

       $this->expectException(\RuntimeException::class);
       Replacement::create($held, $other, []);
   }

   public function testCandidatesAreFreeItemsAndPreviewListsOldValues(): void {
       $location = $this->createTestLocation('PHPUnit Remplacement apercu');
       $old = $this->computer('PHPUNIT-REMPL-ANCIEN-4', $this->holder, ['locations_id' => $location]);
       $free = $this->computer('PHPUNIT-REMPL-CANDIDAT');
       $this->computer('PHPUNIT-REMPL-PRIS', $this->holder);

       $ids = array_column(Replacement::getCandidates($old, 'Computer', 'PHPUNIT-REMPL-'), 'id');
       $this->assertContains($free->getID(), $ids);
       $this->assertNotContains($old->getID(), $ids);
       $this->assertCount(1, $ids, 'Seul le materiel libre est propose.');

       $preview = array_column(Replacement::getPreview($old, $free), null, 'key');
       $this->assertTrue($preview[Replacement::CARRY_LOCATION]['available']);
       $this->assertNotSame('', $preview[Replacement::CARRY_LOCATION]['old']);
       $this->assertFalse($preview[Replacement::CARRY_CONTRACTS]['available'], 'Aucun contrat : rien a reporter.');
   }

   public function testNormalizeCarryKeepsKnownKeysOnly(): void {
       $this->assertSame(
           [Replacement::CARRY_GROUP, Replacement::CARRY_DOCUMENTS],
           Replacement::normalizeCarry(['documents', 'group', 'users', 'documents'])
       );
   }
}
