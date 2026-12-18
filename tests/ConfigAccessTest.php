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

use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Profile;

/**
 * Configuration : onglet de l'entité réservé au droit de configuration, refus des logos
 * invalides, e-mail de test, logo imposé par une entité parente, types et statuts proposés.
 */
final class ConfigAccessTest extends AssetsignTestCase
{
   private mixed $configRight = null;

   protected function setUp(): void {
       parent::setUp();
       $this->configRight = $_SESSION['glpiactiveprofile'][Profile::RIGHT_CONFIG] ?? null;
       $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
   }

   protected function tearDown(): void {
       if ($this->configRight === null) {
           unset($_SESSION['glpiactiveprofile'][Profile::RIGHT_CONFIG]);
       } else {
           $_SESSION['glpiactiveprofile'][Profile::RIGHT_CONFIG] = $this->configRight;
       }
       $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
       parent::tearDown();
   }

   private function entity(int $id): \Entity {
       $entity = new \Entity();
       $this->assertTrue($entity->getFromDB($id));
       return $entity;
   }

   /** @return list<string> messages d'erreur en attente d'affichage */
   private function errors(): array {
       return array_values($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
   }

   public function testEntityTabNeedsTheConfigurationRight(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Config Onglet');
       $config = new Config();

       $_SESSION['glpiactiveprofile'][Profile::RIGHT_CONFIG] = 0;
       $this->assertSame('', $config->getTabNameForItem($this->entity($entityId)));
       $this->assertFalse(Config::displayTabContentForItem($this->entity($entityId)));

       $_SESSION['glpiactiveprofile'][Profile::RIGHT_CONFIG] = READ;
       $this->assertNotSame('', $config->getTabNameForItem($this->entity($entityId)));
       $this->assertSame('', $config->getTabNameForItem($this->createTestComputer($entityId, 'PHPUnit PC onglet')), 'onglet sur les entités seulement');
       $this->assertFalse(Config::displayTabContentForItem($this->createTestComputer($entityId, 'PHPUnit PC onglet 2')));

       ob_start();
       $shown = Config::displayTabContentForItem($this->entity($entityId));
       $html = (string) ob_get_clean();
       $this->assertTrue($shown);
       $this->assertStringContainsString('/plugins/assetsign/front/config.php?entities_id=' . $entityId, $html, 'renvoie vers la page du plugin, sur cette entité');
   }

   public function testNoLogoSelectedIsNotAnError(): void {
       $this->assertSame(0, Config::uploadLogo(['error' => UPLOAD_ERR_NO_FILE], 0));
       $this->assertSame(0, Config::uploadLogo([], 0));
       $this->assertSame([], $this->errors());
   }

   /** Fichier qui n'a pas été reçu par un envoi HTTP (ou envoi en échec) : refusé, jamais copié. */
   public function testFailedOrForgedUploadIsRefused(): void {
       $file = tempnam(sys_get_temp_dir(), 'logo');
       file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'));
       try {
           $this->assertSame(0, Config::uploadLogo(['error' => UPLOAD_ERR_PARTIAL, 'tmp_name' => $file, 'name' => 'logo.png'], 0));
           $this->assertSame(0, Config::uploadLogo(['error' => UPLOAD_ERR_OK, 'tmp_name' => $file, 'name' => 'logo.png'], 0), 'fichier local désigné par le formulaire');
           $this->assertSame(0, Config::uploadLogo(['error' => UPLOAD_ERR_OK, 'tmp_name' => '', 'name' => 'logo.png'], 0));
           $this->assertCount(3, $this->errors());
       } finally {
           unlink($file);
       }
   }

   public function testOversizedLogoIsDetectedFromItsHeader(): void {
       $small = tempnam(sys_get_temp_dir(), 'logo');
       $large = tempnam(sys_get_temp_dir(), 'logo');
       try {
           $image = imagecreatetruecolor(10, 10);
           imagepng($image, $small);
           $wide = imagecreatetruecolor(Config::LOGO_MAX_PIXELS + 1, 1);
           imagepng($wide, $large);
           $this->assertFalse(Config::isLogoTooLarge($small));
           $this->assertTrue(Config::isLogoTooLarge($large));
           file_put_contents($small, 'pas une image');
           $this->assertFalse(Config::isLogoTooLarge($small), 'illisible : refusé ailleurs, pas ici');
       } finally {
           unlink($small);
           unlink($large);
       }
   }

   public function testTestEmailExplainsAMissingAddressWithoutSending(): void {
       $previous = $_SESSION['glpiID'] ?? null;
       $_SESSION['glpiID'] = $this->createTestUser('Elsa', 'Sansmail');
       try {
           $this->assertNotSame('', Config::sendTestEmail(0), 'un message explique pourquoi rien n\'est envoyé');
       } finally {
           if ($previous === null) {
               unset($_SESSION['glpiID']);
           } else {
               $_SESSION['glpiID'] = $previous;
           }
       }
   }

   /** Issue #165 : le logo imposé par l'ancêtre le plus proche l'emporte sur celui de l'entité. */
   public function testClosestAncestorForcedLogoWinsOverTheEntityOwnLogo(): void {
       global $DB;
       $groupId = $this->createTestEntity(0, 'PHPUnit Logo Groupe');
       $regionId = $this->createTestEntity($groupId, 'PHPUnit Logo Region');
       $siteId = $this->createTestEntity($regionId, 'PHPUnit Logo Site');
       $table = Config::getTable();
       // Indépendant des réglages de l'instance : la racine n'impose rien pendant le test.
       $DB->update($table, ['logo_force_children' => 0], ['entities_id' => 0]);
       $DB->insert($table, ['entities_id' => $groupId, 'logo_documents_id' => 9001, 'logo_force_children' => 1]);
       $DB->insert($table, ['entities_id' => $regionId, 'logo_documents_id' => 9002, 'logo_force_children' => 1]);
       $DB->insert($table, ['entities_id' => $siteId, 'logo_documents_id' => 9003, 'logo_force_children' => 0]);

       $this->assertSame(9002, Config::getEffectiveLogoDocumentId($siteId));
       $this->assertSame(9002, Config::getEffectiveLogoDocumentId($siteId, 9003));
       $this->assertSame(9001, Config::getEffectiveLogoDocumentId($regionId), 'une entité ne s\'impose pas son propre logo');

       $DB->update($table, ['logo_force_children' => 0], ['entities_id' => [$groupId, $regionId]]);
       $this->assertSame(9003, Config::getEffectiveLogoDocumentId($siteId), 'sans logo imposé : le sien');
   }

   public function testEveryStateIsOfferedById(): void {
       $stateId = $this->createTestState('PHPUnit Statut proposé');
       $states = Config::getAllStates();
       $this->assertSame('PHPUnit Statut proposé', $states[$stateId] ?? null);
   }

   public function testOnlyActiveCustomAssetTypesAreManageable(): void {
       $suffix = random_int(1000, 9999);
       foreach (['Phpunitdock' => 1, 'Phpunitold' => 0] as $name => $active) {
           $this->assertGreaterThan(0, (int) (new \Glpi\Asset\AssetDefinition())->add([
               'system_name' => $name . $suffix, 'label' => $name, 'is_active' => $active, 'capacities' => [], 'profiles' => [],
           ]));
       }

       $itemtypes = Config::getAllManageableItemtypes();
       $this->assertContains('Glpi\\CustomAsset\\Phpunitdock' . $suffix . 'Asset', $itemtypes);
       $this->assertNotContains('Glpi\\CustomAsset\\Phpunitold' . $suffix . 'Asset', $itemtypes);
       $this->assertContains('Computer', $itemtypes);
   }

   /** Issue #456 : sans réglage, l'entité active du déclarant ; une entité choisie est enregistrée. */
   public function testReportTicketEntityDefaultsToTheActiveEntityAndAcceptsAnAccessibleEntity(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Signalement reglee');
       $targetId = $this->createTestEntity(0, 'PHPUnit Signalement TI');
       $this->assertSame(Config::REPORT_TICKET_ENTITY_ACTIVE, (int) Config::getForEntity($entityId)->fields['report_ticket_entity']);

       Config::upsertForEntity($entityId, ['report_ticket_entity' => $targetId]);

       $this->assertSame($targetId, (int) Config::getForEntity($entityId)->fields['report_ticket_entity']);
       $this->assertSame([], $this->errors());

       Config::upsertForEntity($entityId, ['report_ticket_entity' => Config::REPORT_TICKET_ENTITY_ACTIVE]);
       $this->assertSame(Config::REPORT_TICKET_ENTITY_ACTIVE, (int) Config::getForEntity($entityId)->fields['report_ticket_entity'], 'retour au comportement par défaut');
   }

   /** Issue #456 : une entité inexistante ou hors des entités de la personne qui règle est refusée. */
   public function testReportTicketEntityRefusesAnUnknownOrInaccessibleEntity(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Signalement refus');
       $allowedId = $this->createTestEntity(0, 'PHPUnit Signalement admise');
       Config::upsertForEntity($entityId, ['report_ticket_entity' => $allowedId]);

       Config::upsertForEntity($entityId, ['report_ticket_entity' => 987654321]);
       $this->assertSame($allowedId, (int) Config::getForEntity($entityId)->fields['report_ticket_entity'], 'entité inexistante : réglage précédent conservé');
       $this->assertCount(1, $this->errors());

       $foreignId = $this->createTestEntity(0, 'PHPUnit Signalement hors perimetre');
       $_SESSION['glpiactiveentities'] = array_values(array_diff($_SESSION['glpiactiveentities'], [$foreignId]));
       $this->assertFalse(Config::isAllowedReportTicketEntity($foreignId, $allowedId));
       Config::upsertForEntity($entityId, ['report_ticket_entity' => $foreignId]);
       $this->assertSame($allowedId, (int) Config::getForEntity($entityId)->fields['report_ticket_entity'], 'entité hors des entités actives : refusée');
       $this->assertCount(2, $this->errors());
   }

   /** Issue #456 : la valeur déjà en vigueur reste admise, même hors des entités de la personne. */
   public function testReportTicketEntityKeepsTheCurrentValueWhenOtherSettingsAreSaved(): void {
       global $DB;
       $entityId = $this->createTestEntity(0, 'PHPUnit Signalement conservee');
       $foreignId = $this->createTestEntity(0, 'PHPUnit Signalement choisie ailleurs');
       $DB->insert(Config::getTable(), ['entities_id' => $entityId, 'report_ticket_entity' => $foreignId]);
       $_SESSION['glpiactiveentities'] = array_values(array_diff($_SESSION['glpiactiveentities'], [$foreignId]));

       Config::upsertForEntity($entityId, ['report_ticket_entity' => $foreignId, 'sender_name' => 'Parc fictif']);

       $this->assertSame($foreignId, (int) Config::getForEntity($entityId)->fields['report_ticket_entity']);
       $this->assertSame([], $this->errors());
   }
}
