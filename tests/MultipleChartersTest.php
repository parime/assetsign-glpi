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
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Template;

/**
 * Issue #517 : plusieurs chartes informatiques, suivies par charte et par révision, migration de
 * la charte historique, contenu tiré de la base de connaissances avec les droits de GLPI.
 * Aucune assertion sur un libellé traduit : états, identifiants, révisions et textes saisis.
 */
final class MultipleChartersTest extends AssetsignTestCase
{
   private static function fakeSignaturePng(): string {
       $image = imagecreatetruecolor(200, 80);
       imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
       imageline($image, 20, 40, 180, 40, imagecolorallocate($image, 0, 0, 0));
       ob_start();
       imagepng($image);
       $binary = ob_get_clean();
       imagedestroy($image);

       return 'data:image/png;base64,' . base64_encode($binary);
   }

   private function member(int $entityId, string $name): int {
       global $DB;
       $usersId = $this->createTestUser($name, 'Chartes', ['entities_id' => $entityId]);
       $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
       $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId, 'is_recursive' => 0]);
       return $usersId;
   }

   private function textCharter(int $entityId, string $name, string $text, string $revision = '1'): Charter {
       $charter = new Charter();
       $id = $charter->add([
           'name'           => $name,
           'entities_id'    => $entityId,
           'is_recursive'   => 1,
           'is_active'      => 1,
           'content_source' => Charter::SOURCE_TEXT,
           'content'        => $text,
           'revision'       => $revision,
           'revision_date'  => '2026-01-15',
       ]);
       $this->assertGreaterThan(0, (int) $id);
       $charter->getFromDB((int) $id);
       return $charter;
   }

   /** @return array<int, array<string, mixed>> lignes de « Mes chartes informatiques » par charte */
   private function statusById(int $usersId): array {
       $rows = [];
      foreach (Charter::statusForUser($usersId) as $row) {
          $rows[$row['id']] = $row;
      }
       return $rows;
   }

   public function testNormalizeInputKeepsKnownSourcesAndValidDates(): void {
       $input = Charter::normalizeInput([
           'name'           => '  Usage IA  ',
           'content_source' => 42,
           'revision'       => str_repeat('r', 80),
           'revision_date'  => '2026-02-30',
           'knowbaseitems_id' => -3,
           'is_active'      => 'on',
       ]);
       $this->assertSame('Usage IA', $input['name']);
       $this->assertSame(Charter::SOURCE_TEXT, $input['content_source']);
       $this->assertSame(Charter::REVISION_MAX_LENGTH, mb_strlen($input['revision']));
       $this->assertSame(date('Y-m-d'), $input['revision_date'], 'Date impossible : date du jour.');
       $this->assertSame(0, $input['knowbaseitems_id']);
       $this->assertSame(1, $input['is_active']);
       $this->assertSame('2026-03-01', Charter::normalizeInput(['revision_date' => '2026-03-01'])['revision_date']);
   }

   public function testAKnowledgeBaseOrDocumentSourceNeedsItsTarget(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Chartes Cible');
       $this->assertFalse((new Charter())->add(['name' => 'Sans article', 'entities_id' => $entityId, 'content_source' => Charter::SOURCE_KNOWBASE]));
       $this->assertFalse((new Charter())->add(['name' => 'Sans document', 'entities_id' => $entityId, 'content_source' => Charter::SOURCE_DOCUMENT]));
       $this->assertFalse((new Charter())->add(['name' => '   ', 'entities_id' => $entityId]));
   }

   public function testSignaturesAreTrackedPerCharterAndPerRevision(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Chartes Multiples');
       $usersId = $this->member($entityId, 'Multiple');
       $assets = $this->textCharter($entityId, 'Responsabilite des actifs', '<p>Je prends soin du materiel.</p>');
       $ai = $this->textCharter($entityId, 'Usage IA', '<p>Pas de donnees clients dans un outil public.</p>');

       $status = $this->statusById($usersId);
       $this->assertSame(Charter::STATE_TO_SIGN, $status[$assets->getID()]['state']);
       $this->assertSame(Charter::STATE_TO_SIGN, $status[$ai->getID()]['state']);
       $this->assertStringContainsString('charter=' . $assets->getID(), $status[$assets->getID()]['read_url']);

       // Signature à la demande de la révision 1 de la première charte seulement.
       $attestation = Charter::startSelfSignature($assets->getID(), $usersId);
       $this->assertSame(Charter::STATE_PENDING, $this->statusById($usersId)[$assets->getID()]['state']);
       $this->assertSame($attestation->getID(), Charter::startSelfSignature($assets->getID(), $usersId)->getID(), 'Pas de seconde attestation en attente.');
       $campaign = $attestation->getCampaign();
       $this->assertTrue($campaign->isOnDemand());
       $this->assertSame($assets->getID(), (int) $campaign->fields['plugin_assetsign_charters_id']);
       $this->assertSame('1', (string) $campaign->fields['charter_revision']);
       $this->assertStringContainsString('soin du materiel', (string) $campaign->fields['charter_content']);
       $attestation->confirm(self::fakeSignaturePng(), ['ip' => '192.0.2.10']);

       $status = $this->statusById($usersId);
       $this->assertSame(Charter::STATE_SIGNED, $status[$assets->getID()]['state']);
       $this->assertSame('1', $status[$assets->getID()]['signed_revision']);
       $this->assertSame($attestation->getID(), $status[$assets->getID()]['signed_attestation_id']);
       $this->assertSame(Charter::STATE_TO_SIGN, $status[$ai->getID()]['state'], 'Chaque charte a ses propres signatures.');

       // Nouvelle révision : une nouvelle signature est demandée, l'ancienne reste dans l'historique.
       $this->assertTrue($assets->update(['id' => $assets->getID(), 'revision' => '2', 'revision_date' => '2026-06-01']));
       $assets->getFromDB($assets->getID());
       $status = $this->statusById($usersId);
       $this->assertSame(Charter::STATE_OUTDATED, $status[$assets->getID()]['state']);
       $this->assertSame('1', $status[$assets->getID()]['signed_revision']);
       $this->assertSame([$usersId], Campaign::outdatedSignerIds($entityId, $assets));
       $this->assertSame([], Campaign::outdatedSignerIds($entityId, $ai));

       $second = Charter::startSelfSignature($assets->getID(), $usersId);
       $this->assertNotSame($attestation->getID(), $second->getID());
       $this->assertSame('2', (string) $second->getCampaign()->fields['charter_revision']);
       $second->confirm(self::fakeSignaturePng(), []);
       $this->assertSame(Charter::STATE_SIGNED, $this->statusById($usersId)[$assets->getID()]['state']);
       $this->assertSame('2', $this->statusById($usersId)[$assets->getID()]['signed_revision']);

       $versions = Campaign::charterVersions($entityId, $assets);
       $this->assertSame(['2', '1'], array_column($versions, 'revision'));
       $this->assertTrue($versions[0]['is_current']);
       $this->assertSame([1, 1], array_column($versions, 'signers'));

       // Une charte diffusée ne se supprime pas : ses signatures sont des preuves.
       $this->assertFalse($assets->delete(['id' => $assets->getID()], true));
       $this->assertTrue($ai->delete(['id' => $ai->getID()], true), 'Charte jamais diffusée : suppression possible.');
   }

   public function testACampaignFreezesTheChosenCharterAndItsRevision(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Chartes Campagne');
       $first = $this->member($entityId, 'Premier');
       $this->textCharter($entityId, 'Ethique', '<p>Texte ethique.</p>');
       $confidential = $this->textCharter($entityId, 'Confidentialite', '<p>Texte confidentialite.</p>', 'B');

       $campaign = Campaign::launch([
           'name' => '', 'type' => CampaignLogic::TYPE_CHARTER, 'charters_id' => $confidential->getID(),
           'entities_id' => $entityId, 'is_recursive' => false, 'groups_id' => 0, 'profiles_id' => 0,
           'date_deadline' => date('Y-m-d', strtotime('+30 days')),
       ]);
       $this->assertSame($confidential->getID(), (int) $campaign->fields['plugin_assetsign_charters_id']);
       $this->assertSame('B', (string) $campaign->fields['charter_revision']);
       $this->assertSame('2026-01-15', (string) $campaign->fields['charter_revision_date']);
       $this->assertStringContainsString('Texte confidentialite', (string) $campaign->fields['charter_content']);
       $this->assertStringContainsString('Confidentialite', (string) $campaign->fields['name']);
       $this->assertSame([$first], array_map('intval', array_column($campaign->getAttestations(), 'users_id')));

       // Une campagne par charte : la même charte est refusée tant que la campagne court, une
       // autre charte peut être lancée.
      try {
          Campaign::launch([
              'name' => '', 'type' => CampaignLogic::TYPE_CHARTER, 'charters_id' => $confidential->getID(),
              'entities_id' => $entityId, 'is_recursive' => false, 'groups_id' => 0, 'profiles_id' => 0, 'date_deadline' => '',
          ]);
          $this->fail('Seconde campagne de la même charte en cours.');
      } catch (\RuntimeException) {
          $this->addToAssertionCount(1);
      }
       $this->assertSame(CampaignLogic::ATTESTATION_PENDING, (int) $campaign->getAttestations()[0]['status']);
       $this->assertSame(Charter::STATE_PENDING, $this->statusById($first)[$confidential->getID()]['state']);
       $this->assertStringContainsString('attestation.form.php', $this->statusById($first)[$confidential->getID()]['sign_url']);

       // Une charte d'une autre entité, non diffusée aux sous-entités, est refusée.
       $otherEntity = $this->createTestEntity(0, 'PHPUnit Chartes Ailleurs');
       $this->expectException(\RuntimeException::class);
       Campaign::launch([
           'name' => '', 'type' => CampaignLogic::TYPE_CHARTER, 'charters_id' => $confidential->getID(),
           'entities_id' => $otherEntity, 'is_recursive' => false, 'groups_id' => 0, 'profiles_id' => 0, 'date_deadline' => '',
       ]);
   }

   /** Une personne n'est concernée que par les chartes des entités de ses habilitations. */
   public function testOnlyChartersOfTheUsersEntitiesAreListed(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Chartes Perimetre');
       $childId = $this->createTestEntity($entityId, 'PHPUnit Chartes Enfant');
       $otherId = $this->createTestEntity(0, 'PHPUnit Chartes Autre');
       $usersId = $this->member($childId, 'Enfant');
       $parentCharter = $this->textCharter($entityId, 'Parent', '<p>Parent</p>');
       $local = $this->textCharter($entityId, 'Locale', '<p>Locale</p>');
       $local->update(['id' => $local->getID(), 'is_recursive' => 0]);
       $other = $this->textCharter($otherId, 'Autre', '<p>Autre</p>');
       $inactive = $this->textCharter($childId, 'Inactive', '<p>Inactive</p>');
       $inactive->update(['id' => $inactive->getID(), 'is_active' => 0]);

       $ids = array_keys($this->statusById($usersId));
       $this->assertContains($parentCharter->getID(), $ids, 'Charte parente diffusée aux sous-entités.');
       $this->assertNotContains($local->getID(), $ids);
       $this->assertNotContains($other->getID(), $ids);
       $this->assertNotContains($inactive->getID(), $ids);

       $this->expectException(\RuntimeException::class);
       Charter::startSelfSignature($other->getID(), $usersId);
   }

   /**
    * Article de la base de connaissances : rien n'est recopié dans la charte, le contenu suit
    * l'article, et une personne qui ne peut pas le lire dans GLPI ne le voit pas.
    */
   public function testKnowledgeBaseCharterFollowsTheArticleAndGlpiVisibility(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Chartes Base');
       $article = new \KnowbaseItem();
       $articleId = (int) $article->add(['name' => 'Charte IA', 'answer' => '<p>Pas de donnees sensibles dans les assistants publics.</p>', 'is_faq' => 0]);
       $this->assertGreaterThan(0, $articleId);
       $charter = new Charter();
       $charter->getFromDB((int) $charter->add([
           'name' => 'Usage IA', 'entities_id' => $entityId, 'content_source' => Charter::SOURCE_KNOWBASE,
           'knowbaseitems_id' => $articleId, 'revision' => '1',
       ]));
       $this->assertSame('', (string) ($charter->fields['content'] ?? ''), 'Rien n\'est recopié dans la charte.');
       $this->assertStringContainsString('donnees sensibles', $charter->getContentHtml($entityId));
       $hash = $charter->getContentHash($entityId);

       $campaign = Campaign::launch([
           'name' => '', 'type' => CampaignLogic::TYPE_CHARTER, 'charters_id' => $charter->getID(),
           'entities_id' => $entityId, 'is_recursive' => false, 'groups_id' => 0, 'profiles_id' => 0, 'date_deadline' => '',
       ]);

       // Droits du profil de test (super-administrateur) : l'article est lisible.
       $this->assertTrue($charter->canViewContent());
       $this->assertStringContainsString('knowbaseitem', $charter->getReadUrl());
       $shown = Charter::displayForCampaign($campaign);
       $this->assertTrue($shown['can_view']);
       $this->assertStringContainsString('donnees sensibles', $shown['safe_html']);

       // Personne en interface simplifiée, sans droit sur la base de connaissances, qui n'est pas
       // l'auteur de l'article (l'auteur voit toujours son article) : ni le texte figé ni le lien.
       $article->update(['id' => $articleId, 'users_id' => 0]);
       $rights = $_SESSION['glpiactiveprofile']['knowbase'] ?? null;
       $interface = $_SESSION['glpiactiveprofile']['interface'] ?? null;
       $_SESSION['glpiactiveprofile']['knowbase'] = 0;
       $_SESSION['glpiactiveprofile']['interface'] = 'helpdesk';
      try {
          $this->assertFalse($charter->canViewContent());
          $this->assertSame('', $charter->getReadUrl());
          $hidden = Charter::displayForCampaign($campaign);
          $this->assertFalse($hidden['can_view']);
          $this->assertSame('', $hidden['safe_html']);
          $this->assertSame('', $hidden['read_url']);
      } finally {
          $_SESSION['glpiactiveprofile']['knowbase'] = $rights;
          $_SESSION['glpiactiveprofile']['interface'] = $interface;
      }

       // L'article change : la charte change d'empreinte (nouvelle version à faire signer).
       $article->update(['id' => $articleId, 'answer' => '<p>Nouvelle regle.</p>']);
       $charter->getFromDB($charter->getID());
       $this->assertNotSame($hash, $charter->getContentHash($entityId));
       $this->assertTrue(Campaign::contentChangedSinceRevision($charter, $entityId));
   }

   /**
    * Migration : la charte unique d'avant devient la première charte (source historique), ses
    * campagnes et donc ses signatures lui sont rattachées en révision 1.
    */
   public function testMigrationTurnsTheHistoricalCharterIntoTheFirstCharter(): void {
       global $DB;
       $entityId = $this->createTestEntity(0, 'PHPUnit Chartes Migration');
       (new Template())->add([
           'entities_id' => $entityId, 'type' => Assetsign::TYPE_HANDOVER, 'name' => 'PHPUnit migration',
           'content' => '<p>Contrat</p>', 'charter_content' => '<p>Charte historique.</p>',
           'include_charter' => 1, 'is_default' => 1, 'is_active' => 1,
       ]);
       $usersId = $this->member($entityId, 'Historique');
       $content = Campaign::getCharterContent($entityId);
       // Campagne d'avant #517 : aucune charte rattachée, pas de révision.
       $DB->insert(Campaign::getTable(), [
           'name' => 'Campagne historique', 'type' => CampaignLogic::TYPE_CHARTER, 'charter_content' => $content,
           'charter_hash' => CampaignLogic::charterHash($content), 'entities_id' => $entityId, 'is_recursive' => 1,
           'status' => CampaignLogic::CAMPAIGN_CLOSED, 'date_creation' => '2026-02-01 09:00:00',
       ]);
       $campaignId = (int) $DB->insertId();
       $DB->insert(Attestation::getTable(), [
           'plugin_assetsign_campaigns_id' => $campaignId, 'users_id' => $usersId, 'entities_id' => $entityId,
           'status' => CampaignLogic::ATTESTATION_CONFIRMED, 'items' => '[]', 'date_answered' => '2026-02-02 10:00:00',
       ]);
       $attestationId = (int) $DB->insertId();

       Charter::migrateHistoricalCharters(new \Migration('517'));

       $charter = new Charter();
       $this->assertTrue($charter->getFromDBByCrit(['entities_id' => $entityId, 'content_source' => Charter::SOURCE_HANDOVER_TEMPLATE]));
       $this->assertSame(1, (int) $charter->fields['is_active'], 'Charte déjà utilisée : active.');
       $this->assertSame('1', (string) $charter->fields['revision']);
       $this->assertSame('2026-02-01', (string) $charter->fields['revision_date']);
       $campaign = new Campaign();
       $campaign->getFromDB($campaignId);
       $this->assertSame($charter->getID(), (int) $campaign->fields['plugin_assetsign_charters_id']);
       $this->assertSame('1', (string) $campaign->fields['charter_revision']);
       $this->assertStringContainsString('Charte historique', $charter->getContentHtml($entityId));

       $status = $this->statusById($usersId)[$charter->getID()];
       $this->assertSame(Charter::STATE_SIGNED, $status['state'], 'Les signatures existantes sont conservées.');
       $this->assertSame($attestationId, $status['signed_attestation_id']);
       $this->assertSame([], Campaign::outdatedSignerIds($entityId, $charter));

       // Rejouée, la migration ne crée rien de plus.
       $count = countElementsInTable(Charter::getTable(), ['entities_id' => $entityId]);
       Charter::migrateHistoricalCharters(new \Migration('517'));
       $this->assertSame($count, countElementsInTable(Charter::getTable(), ['entities_id' => $entityId]));
   }
}
