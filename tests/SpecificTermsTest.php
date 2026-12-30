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

use GlpiPlugin\Assetsign\Api\SignController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ConfigTransfer;
use GlpiPlugin\Assetsign\PaperSignature;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\SpecificTerms;
use GlpiPlugin\Assetsign\SpecificTermsTransfer;
use GlpiPlugin\Assetsign\Token;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Issue #558 : conditions particulières par type de matériel. Le texte montré à la signature reste
 * celui de la fiche, quoi qu'il arrive ensuite aux réglages. Aucune assertion sur un libellé traduit.
 */
final class SpecificTermsTest extends AssetsignTestCase
{
   use PdfTextExtraction;

   private const BLOCK = 'legal-text specific-terms';

   private mixed $savedGlpiId = null;

   protected function setUp(): void {
      parent::setUp();
      $this->savedGlpiId = $_SESSION['glpiID'] ?? null;
      $_SESSION['glpiID'] = 2;
   }

   protected function tearDown(): void {
      $_SESSION['glpiID'] = $this->savedGlpiId;
      if ($this->savedGlpiId === null) {
         unset($_SESSION['glpiID']);
      }
      parent::tearDown();
   }

   // ---------------------------------------------------------------------------------- Outils

   private static function signaturePng(): string {
      $image = imagecreatetruecolor(200, 80);
      imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
      imageline($image, 20, 40, 180, 40, imagecolorallocate($image, 0, 0, 0));
      ob_start();
      imagepng($image);
      return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
   }

   /** @param array<string, mixed> $extra */
   private function terms(int $entityId, string $text, string $target = 'Computer|0', array $extra = []): Charter {
      $terms = new Charter();
      $id = (int) $terms->add($extra + [
         'name' => 'Conditions ' . $text, 'entities_id' => $entityId, 'is_recursive' => 1, 'is_active' => 1,
         'target' => $target, 'content' => "<p>$text</p>", 'revision' => '1', 'revision_date' => '2026-01-15',
      ]);
      $this->assertGreaterThan(0, $id);
      $terms->getFromDB($id);
      return $terms;
   }

   private function change(Charter $terms, string $text, string $revision): void {
      $this->assertTrue($terms->update(['id' => $terms->getID(), 'content' => "<p>$text</p>", 'revision' => $revision]));
      $terms->getFromDB($terms->getID());
   }

   private function computerType(string $name): int {
      return (int) (new \ComputerType())->add(['name' => $name]);
   }

   private function computer(int $entityId, int $typeId = 0, int $usersId = 0): \Computer {
      $computer = $this->createTestComputer($entityId, 'PC-558-' . random_int(1000, 9999));
      $computer->update(['id' => $computer->getID(), 'computertypes_id' => $typeId, 'users_id' => $usersId]);
      $computer->getFromDB($computer->getID());
      return $computer;
   }

   private function phone(int $entityId): \Phone {
      $phone = new \Phone();
      $phone->getFromDB((int) $phone->add(['name' => 'TEL-558-' . random_int(1000, 9999), 'entities_id' => $entityId]));
      return $phone;
   }

   private function draft(\CommonDBTM $item, int $usersId, int $type = Assetsign::TYPE_HANDOVER): Assetsign {
      $sheet = new Assetsign();
      $sheet->getFromDB((int) $sheet->add([
         'entities_id' => $item->fields['entities_id'], 'itemtype' => $item::class, 'items_id' => $item->getID(),
         'users_id' => $usersId, 'type' => $type, 'status' => Assetsign::STATUS_DRAFT,
      ]));
      return $sheet;
   }

   private function member(int $entityId, string $name): int {
      global $DB;
      $usersId = $this->createTestUser($name, 'Versionfictif', ['entities_id' => $entityId]);
      $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
      $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId, 'is_recursive' => 0]);
      return $usersId;
   }

   private function reload(Assetsign $sheet): Assetsign {
      $fresh = new Assetsign();
      $this->assertTrue($fresh->getFromDB($sheet->getID()));
      return $fresh;
   }

   private function sign(Assetsign $sheet, int $usersId): Assetsign {
      $previous = $_SESSION['glpiID'];
      $_SESSION['glpiID'] = $usersId;
      (new SignController())->submit(Token::createForAssetsign($sheet, 30), self::signaturePng(), ['ip' => '192.0.2.10', 'user_agent' => 'PHPUnit']);
      $_SESSION['glpiID'] = $previous;
      return $this->reload($sheet);
   }

   private function pdfPath(int $documentsId): string {
      $document = new \Document();
      $this->assertTrue($document->getFromDB($documentsId));
      return GLPI_DOC_DIR . '/' . $document->fields['filepath'];
   }

   /** @return list<string> */
   private static function texts(Assetsign $sheet): array {
      return array_map(static fn (array $row): string => trim(strip_tags($row['safe_html'])), SpecificTerms::forSheet($sheet));
   }

   private static function html(Assetsign $sheet): string {
      return (new HandoverPdfBuilder())->renderHtml($sheet);
   }

   // ------------------------------------------------------------------------------ Résolution

   public function testTheExactTypeThenTheClosestEntityWins(): void {
      $parent = $this->createTestEntity(0, 'PHPUnit 558 Parent');
      $child = $this->createTestEntity($parent, 'PHPUnit 558 Enfant');
      $laptop = $this->computerType('PHPUnit 558 Portable');
      $tower = $this->computerType('PHPUnit 558 Fixe');
      $this->terms($parent, 'ordinateurs parent');
      $this->terms($parent, 'portables parent', "Computer|$laptop");
      $this->terms($child, 'ordinateurs enfant');

      $text = static fn (\CommonDBTM $item, int $entity): ?string => SpecificTerms::resolveForItem($item, $entity)?->fields['name'];
      $this->assertSame('Conditions portables parent', $text($this->computer($child, $laptop), $child), 'Type précis d\'abord.');
      $this->assertSame('Conditions ordinateurs enfant', $text($this->computer($child, $tower), $child), 'Puis l\'entité la plus proche.');
      $this->assertSame('Conditions ordinateurs parent', $text($this->computer($parent, $tower), $parent));
      $this->assertNull($text($this->phone($child), $child), 'Aucune condition pour un autre type.');
   }

   public function testInactiveEmptyOrNonRecursiveTermsAreIgnored(): void {
      $parent = $this->createTestEntity(0, 'PHPUnit 558 Ignorees');
      $child = $this->createTestEntity($parent, 'PHPUnit 558 Ignorees enfant');
      $this->terms($parent, 'inactives', 'Computer|0', ['is_active' => 0]);
      $this->terms($parent, 'locales', 'Phone|0', ['is_recursive' => 0]);
      $this->terms($parent, 'vides', 'Monitor|0', ['content' => '']);
      $monitor = new \Monitor();
      $monitor->getFromDB((int) $monitor->add(['name' => 'ECRAN-558', 'entities_id' => $parent]));

      $this->assertNull(SpecificTerms::resolveForItem($this->computer($parent), $parent));
      $this->assertNull(SpecificTerms::resolveForItem($monitor, $parent));
      $this->assertNull(SpecificTerms::resolveForItem($this->phone($child), $child));
      $this->assertNotNull(SpecificTerms::resolveForItem($this->phone($parent), $parent));
   }

   /** @return iterable<string, array{0: string}> */
   public static function refusedTargets(): iterable {
      yield 'aucune cible' => [''];
      yield 'classe non prévue' => ['User|0'];
      yield 'classe inconnue' => ['Inconnue|0'];
      yield 'type inexistant' => ['Computer|999999999'];
      yield 'identifiant négatif' => ['Computer|-1'];
      yield 'séparateur en trop' => ['Computer|0|0'];
   }

   #[DataProvider('refusedTargets')]
   public function testUnknownTargetsAreRefused(string $target): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Cible');
      $this->assertFalse((new Charter())->add(['name' => 'Refus', 'entities_id' => $entityId, 'target' => $target, 'content' => '<p>x</p>']));
   }

   public function testOneSetPerTargetAndEntityAndTheTargetNeverChanges(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Unicite');
      $terms = $this->terms($entityId, 'premieres');
      $this->assertFalse((new Charter())->add(['name' => 'Doublon', 'entities_id' => $entityId, 'target' => 'Computer|0', 'content' => '<p>x</p>']));
      $this->assertFalse((new Charter())->add(['name' => ' ', 'entities_id' => $entityId, 'target' => 'Phone|0', 'content' => '<p>x</p>']));
      $this->assertFalse($terms->update(['id' => $terms->getID(), 'name' => ' ']));

      $terms->update(['id' => $terms->getID(), 'target' => 'Phone|0', 'target_itemtype' => 'Phone', 'content_source' => Charter::SOURCE_DOCUMENT]);
      $terms->getFromDB($terms->getID());
      $this->assertSame('Computer', $terms->fields['target_itemtype']);
      $this->assertSame(Charter::SOURCE_TEXT, $terms->getSource());
   }

   public function testSpecificTermsNeverAppearAmongCharters(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Separation');
      $terms = $this->terms($entityId, 'separees');
      $ids = static fn (array $charters): array => array_map(static fn (Charter $c): int => $c->getID(), $charters);

      $this->assertTrue($terms->isSpecificTerms());
      $this->assertNotContains($terms->getID(), $ids(Charter::forEntity($entityId)));
      $this->assertContains($terms->getID(), $ids(Charter::termsForEntity($entityId)));
      $this->assertNotContains($terms->getID(), array_column(Charter::listForConfig($entityId), 'id'));
      $rows = array_column(Charter::listForConfig($entityId, true), null, 'id');
      $this->assertArrayHasKey($terms->getID(), $rows);
      $this->assertNotSame('', $rows[$terms->getID()]['target']);
   }

   public function testTargetChoicesAndLabels(): void {
      $laptop = $this->computerType('PHPUnit 558 Choix');
      $options = array_merge(...array_column(SpecificTerms::getTargetChoices(), 'options'));
      $this->assertArrayHasKey('Computer|0', $options);
      $this->assertStringContainsString('PHPUnit 558 Choix', $options["Computer|$laptop"]);
      $this->assertStringContainsString('PHPUnit 558 Choix', SpecificTerms::targetLabel('Computer', $laptop));
      $this->assertSame('', SpecificTerms::typeName('Computer', 999999999));
   }

   // -------------------------------------------------------------------- Sur la fiche et le PDF

   public function testWithoutSettingsTheSheetHasNoBlock(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Sans');
      $sheet = $this->draft($this->computer($entityId), $this->createTestUser('Sans', 'Conditions'));
      $before = self::html($sheet);
      $this->assertStringNotContainsString(self::BLOCK, $before);
      $sheet->sendDraft();
      $this->assertSame([], SpecificTerms::forSheet($this->reload($sheet)));
      $this->assertStringNotContainsString(self::BLOCK, self::html($this->reload($sheet)));
   }

   public function testEachTypeIsShownOnceUnderTheGeneralTerms(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Deux types');
      $this->terms($entityId, 'TexteOrdinateur');
      $this->terms($entityId, 'TexteTelephone', 'Phone|0');
      $sheet = $this->draft($this->computer($entityId), $this->createTestUser('Deux', 'Types'));
      AssetsignItem::attach($sheet, 'Phone', $this->phone($entityId)->getID());
      AssetsignItem::attach($sheet, 'Phone', $this->phone($entityId)->getID());
      AssetsignItem::attach($sheet, 'Computer', $this->computer($entityId)->getID());

      $this->assertSame(['TexteOrdinateur', 'TexteTelephone'], self::texts($sheet), 'Brouillon : conditions en vigueur.');
      $sheet->sendDraft();
      $sheet = $this->reload($sheet);
      $this->assertSame(['TexteOrdinateur', 'TexteTelephone'], self::texts($sheet));
      $html = self::html($sheet);
      $this->assertSame(1, substr_count($html, '<p>TexteOrdinateur</p>'));
      $this->assertSame(1, substr_count($html, '<p>TexteTelephone</p>'));

      $pdf = (string) file_get_contents($this->pdfPath((int) $sheet->fields['document_id_unsigned']));
      $this->assertStringContainsString('TexteTelephone', implode(' ', $this->extractPageTexts($pdf)));
   }

   public function testOtherSheetTypesAreNotConcerned(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Restitution');
      $this->terms($entityId, 'RemiseSeulement');
      $sheet = $this->draft($this->computer($entityId), $this->createTestUser('Retour', 'Fictif'), Assetsign::TYPE_RETURN);
      $this->assertSame([], SpecificTerms::forSheet($sheet));
      $sheet->sendDraft();
      $this->assertSame([], SpecificTerms::forSheet($this->reload($sheet)));
   }

   // ------------------------------------------------------------------------- Valeur juridique

   /** Une fiche envoyée garde son texte, est signée avec lui, et le fichier signé ne change plus. */
   public function testASentThenSignedSheetKeepsTheTextOfItsCreation(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Preuve');
      $usersId = $this->createTestUser('Paule', 'Preuvefictive');
      $terms = $this->terms($entityId, 'VersionUne');
      $sheet = $this->draft($this->computer($entityId, 0, $usersId), $usersId);
      $this->change($terms, 'VersionUneBis', '1b');
      $this->assertSame(['VersionUneBis'], self::texts($sheet), 'Le brouillon suit les réglages.');
      $sheet->sendDraft();

      // Modification entre l'envoi et la signature.
      $this->change($terms, 'VersionDeux', '2');
      $sent = $this->reload($sheet);
      $this->assertSame(['VersionUneBis'], self::texts($sent));

      $signed = $this->sign($sent, $usersId);
      $this->assertContains((int) $signed->fields['status'], Assetsign::STATUSES_SIGNED);
      $path = $this->pdfPath((int) $signed->fields['document_id_signed']);
      $hash = hash_file('sha256', $path);
      $text = implode(' ', $this->extractPageTexts((string) file_get_contents($path)));
      $this->assertStringContainsString('VersionUneBis', $text, 'Le PDF signé porte le texte montré.');
      $this->assertStringNotContainsString('VersionDeux', $text);

      // Modification, désactivation puis changement de nom après la signature.
      $this->change($terms, 'VersionTrois', '3');
      $terms->update(['id' => $terms->getID(), 'is_active' => 0, 'name' => 'Autre nom']);
      $after = $this->reload($sheet);
      $this->assertSame(['VersionUneBis'], self::texts($after));
      $this->assertSame('1b', SpecificTerms::forSheet($after)[0]['revision']);
      $this->assertSame((int) $signed->fields['document_id_signed'], (int) $after->fields['document_id_signed']);
      $this->assertSame($hash, hash_file('sha256', $path), 'Fichier signé inchangé, octet pour octet.');
      $this->assertSame($hash, \GlpiPlugin\Assetsign\Signature::getForAssetsign($sheet->getID())['document_hash']);

      // Des conditions portées par une fiche ne se suppriment plus.
      $this->assertFalse($terms->delete(['id' => $terms->getID()], true));
   }

   /** Le PDF reconstruit à la contre-signature reprend le même texte. */
   public function testTheCosignedPdfKeepsTheSameText(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Contresignature');
      Config::upsertForEntity($entityId, ['enable_co_signature' => 1, 'manage_Computer' => 1]);
      $supervisor = $this->createTestUser('Rita', 'Responsablefictive');
      $usersId = $this->createTestUser('Alan', 'Agentfictif', ['users_id_supervisor' => $supervisor]);
      $terms = $this->terms($entityId, 'AvantSignature');
      $sheet = $this->draft($this->computer($entityId), $usersId);
      $sheet->sendDraft();

      $_SESSION['glpiID'] = $usersId;
      $cosignerToken = (new SignController())->submit(Token::createForAssetsign($this->reload($sheet), 30), self::signaturePng(), ['ip' => '192.0.2.10', 'user_agent' => 'PHPUnit']);
      $this->assertNotNull($cosignerToken);
      $this->change($terms, 'ApresSignature', '2');
      $_SESSION['glpiID'] = $supervisor;
      (new SignController())->submit($cosignerToken, self::signaturePng(), ['ip' => '192.0.2.11', 'user_agent' => 'PHPUnit']);

      $signed = $this->reload($sheet);
      $this->assertContains((int) $signed->fields['status'], Assetsign::STATUSES_SIGNED);
      $text = implode(' ', $this->extractPageTexts((string) file_get_contents($this->pdfPath((int) $signed->fields['document_id_cosigned']))));
      $this->assertStringContainsString('AvantSignature', $text);
      $this->assertStringNotContainsString('ApresSignature', $text);
   }

   /** Fiche envoyée avant la mise à jour du plugin : aucune condition n'est ajoutée après coup. */
   public function testASheetSentBeforeTheUpdateIsLeftAlone(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Ancienne');
      $computer = $this->computer($entityId);
      $sheet = $this->draft($computer, $this->createTestUser('Ancienne', 'Fiche'));
      $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SENT]);
      $this->terms($entityId, 'Tardives');
      $sheet = $this->reload($sheet);
      SpecificTerms::syncItems($sheet);
      $this->assertSame([], SpecificTerms::forSheet($this->reload($sheet)));
      $this->assertStringNotContainsString(self::BLOCK, self::html($sheet));
   }

   public function testAddingOrRemovingEquipmentBeforeSigningKeepsTheFrozenText(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Materiel');
      $computers = $this->terms($entityId, 'FigeOrdinateur');
      $this->terms($entityId, 'TexteTelephone', 'Phone|0');
      $sheet = $this->draft($this->computer($entityId), $this->createTestUser('Ajout', 'Fictif'));
      $sheet->sendDraft();
      $this->change($computers, 'NouveauOrdinateur', '2');

      $sheet = $this->reload($sheet);
      $this->assertNull($sheet->addInventoriedItem('Phone', $this->phone($entityId)->getID()));
      $this->assertSame(['FigeOrdinateur', 'TexteTelephone'], self::texts($this->reload($sheet)));

      $rows = array_values(AssetsignItem::getForAssetsign($sheet->getID()));
      $this->reload($sheet)->removeInventoriedItem((int) $rows[0]['id']);
      $this->assertSame(['FigeOrdinateur'], self::texts($this->reload($sheet)));
   }

   public function testThePrintedPaperVersionFreezesTheText(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Papier');
      $terms = $this->terms($entityId, 'TextePapier');
      $sheet = $this->draft($this->computer($entityId), $this->createTestUser('Papier', 'Fictif'));
      $this->assertStringStartsWith('%PDF-', PaperSignature::renderPdf($sheet, PaperSignature::VARIANT_FORM, 2));
      $this->change($terms, 'TexteSuivant', '2');

      $scan = GLPI_TMP_DIR . '/phpunit558-' . random_int(1000, 9999) . '.png';
      file_put_contents($scan, base64_decode(explode(',', self::signaturePng())[1]));
      PaperSignature::attachScan($this->reload($sheet), $scan, 'scan.png', 2, date('Y-m-d'));
      if (is_file($scan)) {
         unlink($scan);
      }
      $sheet = $this->reload($sheet);
      $this->assertSame(Assetsign::STATUS_SIGNED_ON_PAPER, (int) $sheet->fields['status']);
      $this->assertSame(['TextePapier'], self::texts($sheet));
   }

   public function testHostileTextIsSanitizedInTheSheetAndThePdf(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 XSS');
      $hostile = '<svg/onload=alert(1)>';
      $terms = $this->terms($entityId, 'Sain', 'Computer|0', [
         'name' => $hostile, 'revision' => $hostile, 'content' => '<p onclick="alert(1)">Sain</p><script>alert(1)</script>' . $hostile,
      ]);
      $sheet = $this->draft($this->computer($entityId), $this->createTestUser('Piege', 'Fictif'));
      $sheet->sendDraft();
      $html = self::html($this->reload($sheet));
      foreach (['<script>alert', 'onclick=', '<svg/onload', '<svg onload'] as $needle) {
         $this->assertStringNotContainsString($needle, $html);
      }
      $this->assertStringContainsString('Sain', $html);
      ob_start();
      $terms->showForm($terms->getID());
      $this->assertStringNotContainsString($hostile, (string) ob_get_clean());
   }

   // --------------------------------------------------------------------- Changement de version

   public function testANewVersionIsOnlyProposedToCurrentHolders(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Version');
      $holder = $this->member($entityId, 'Dora');
      $former = $this->member($entityId, 'Fred');
      $terms = $this->terms($entityId, 'PremiereVersion');
      $kept = $this->computer($entityId, 0, $holder);
      $returned = $this->computer($entityId, 0, $former);
      foreach ([[$kept, $holder], [$returned, $former]] as [$computer, $usersId]) {
         $sheet = $this->draft($computer, $usersId);
         $sheet->sendDraft();
         $this->sign($this->reload($sheet), $usersId);
      }
      $this->assertSame([], Campaign::outdatedSignerIds($entityId, $terms));
      $returned->update(['id' => $returned->getID(), 'users_id' => 0]);

      // Même révision, texte différent : signalé à l'administrateur.
      $terms->update(['id' => $terms->getID(), 'content' => '<p>SecondeVersion</p>']);
      $terms->getFromDB($terms->getID());
      $this->assertTrue(SpecificTerms::contentChangedSinceRevision($terms, $entityId));
      $this->change($terms, 'SecondeVersion', '2');
      $this->assertSame([$holder], Campaign::outdatedSignerIds($entityId, $terms), 'Seulement qui détient encore le matériel.');

      // Rien n'est envoyé d'office, même quand les chartes redemandent seules une signature.
      Config::upsertForEntity($entityId, ['charter_campaign_enabled' => 1, 'charter_resign_on_change' => 1, 'manage_Computer' => 1]);
      Campaign::runCharterFollowUp();
      Campaign::runCharterRenewals();
      Campaign::runCharterVersionChecks();
      $criteria = ['plugin_assetsign_charters_id' => $terms->getID()];
      $this->assertSame(0, countElementsInTable(Campaign::getTable(), $criteria));

      // Proposée par l'administrateur : le détenteur signe, sa fiche de remise ne change pas.
      $campaign = Campaign::launch([
         'name' => '', 'type' => CampaignLogic::TYPE_TERMS, 'charters_id' => $terms->getID(), 'entities_id' => $entityId,
         'is_recursive' => true, 'groups_id' => 0, 'profiles_id' => 0, 'date_deadline' => date('Y-m-d', strtotime('+30 days')),
      ]);
      $this->assertTrue($campaign->isTerms());
      $this->assertSame([$holder], array_map('intval', array_column($campaign->getAttestations(), 'users_id')));
      // Issue #587 : la synchronisation suit les détenteurs actuels.
      $people = new CampaignPeople($campaign);
      $this->assertSame([[], []], [$people->plan()['add'], $people->plan()['ignore']]);
      $kept->update(['id' => $kept->getID(), 'users_id' => 0]);
      $this->assertSame([$holder], $people->plan()['ignore']);
      $kept->update(['id' => $kept->getID(), 'users_id' => $holder]);
      $attestation = new \GlpiPlugin\Assetsign\Attestation();
      $attestation->getFromDB((int) $campaign->getAttestations()[0]['id']);
      $attestation->confirm(self::signaturePng(), ['ip' => '192.0.2.10']);
      $this->assertSame([], Campaign::outdatedSignerIds($entityId, $terms));
      $this->assertSame(['PremiereVersion'], self::texts($this->reload($sheet)));

      $versions = Campaign::charterVersions($entityId, $terms);
      $this->assertEqualsCanonicalizing(['1', '2'], array_column($versions, 'revision'));
   }

   // --------------------------------------------------------------------- Formulaire et exemples

   public function testEveryExampleFillsTheCreationForm(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Exemples');
      foreach (array_keys(SpecificTerms::getExamples()) as $key) {
         $this->assertSame(3, substr_count(SpecificTerms::getExampleHtml($key), '<li>'), $key);
      }
      $this->assertSame('', SpecificTerms::getExampleHtml('inconnu'));

      ob_start();
      (new Charter())->showForm(0, ['entities_id' => $entityId, 'specific_terms' => true, 'example' => 'phone']);
      $html = (string) ob_get_clean();
      $this->assertStringContainsString('name="target"', $html);
      $this->assertStringContainsString('assetsign-terms-examples', $html);
      $this->assertStringContainsString('value="Phone|0"', $html);

      $terms = $this->terms($entityId, 'Edition');
      ob_start();
      $terms->showForm($terms->getID());
      $html = (string) ob_get_clean();
      $this->assertStringNotContainsString('name="target"', $html, 'La cible ne se modifie pas.');
      $this->assertStringContainsString('name="update"', $html);
   }

   // -------------------------------------------------------------------------- Export et import

   public function testExportAndImportByTypeName(): void {
      $source = $this->createTestEntity(0, 'PHPUnit 558 Export');
      $target = $this->createTestEntity(0, 'PHPUnit 558 Import');
      $laptop = $this->computerType('PHPUnit 558 Portable export');
      $this->assertArrayNotHasKey('specific_terms', ConfigTransfer::export($source, true, false), 'Sans conditions, fichier inchangé.');
      $this->terms($source, 'Exportees', "Computer|$laptop");
      $this->terms($source, 'Telephones', 'Phone|0');
      $this->assertArrayNotHasKey('specific_terms', ConfigTransfer::export($source, false, false));

      $export = ConfigTransfer::export($source, true, false);
      $this->assertCount(2, $export['specific_terms']);
      $this->assertContains('PHPUnit 558 Portable export', array_column($export['specific_terms'], 'type_name'));
      $payload = ConfigTransfer::parse((string) json_encode($export));
      $options = ['logo' => false, 'templates' => true];

      $this->assertSame([], ConfigTransfer::plan($payload, $target, ['logo' => false, 'templates' => false])['specific_terms']);
      $this->assertSame(['create', 'create'], array_column(ConfigTransfer::plan($payload, $target, $options)['specific_terms'], 'action'));
      $this->assertSame([], Charter::termsForEntity($target), 'La simulation n\'écrit rien.');
      ConfigTransfer::apply($payload, $target, $options);
      $imported = Charter::termsForEntity($target);
      $this->assertCount(2, $imported);
      $this->assertSame($laptop, (int) SpecificTerms::resolveForItem($this->computer($target, $laptop), $target)?->fields['target_types_id']);
      $this->assertSame(0, countElementsInTable(Campaign::getTable(), ['entities_id' => $target]), 'Aucune signature demandée.');

      // Rejoué : rien ne change ; modifié : mise à jour de la même ligne.
      $this->assertSame(['unchanged', 'unchanged'], array_column(ConfigTransfer::plan($payload, $target, $options)['specific_terms'], 'action'));
      $payload['specific_terms'][0]['content'] = '<p>Importe modifie</p>';
      $plan = ConfigTransfer::plan($payload, $target, $options)['specific_terms'];
      $this->assertSame(['update', ['content']], [$plan[0]['action'], $plan[0]['changed']]);
      ConfigTransfer::apply($payload, $target, $options);
      $this->assertCount(2, Charter::termsForEntity($target));
   }

   public function testAnUnknownTypeOrAMissingRightIsReported(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Import refuse');
      $row = ['itemtype' => 'Computer', 'type_name' => 'Type absent 558', 'name' => 'x', 'content' => '', 'revision' => '1', 'revision_date' => '', 'is_recursive' => 1];
      $report = [];
      $this->assertSame([], SpecificTermsTransfer::plan([$row, ['itemtype' => 'User', 'type_name' => ''] + $row], $entityId, $report));
      $this->assertCount(2, $report);

      $terms = $this->terms($entityId, 'Protegees');
      $rights = $_SESSION['glpiactiveprofile'][Charter::$rightname];
      $_SESSION['glpiactiveprofile'][Charter::$rightname] = READ;
      try {
         $report = [];
         $plan = SpecificTermsTransfer::plan([['type_name' => ''] + $row, ['itemtype' => 'Phone', 'type_name' => ''] + $row], $entityId, $report);
         $this->assertSame(['denied', 'denied'], array_column($plan, 'action'));
         $this->assertCount(2, $report);
         $this->assertSame([], SpecificTermsTransfer::apply($plan));
      } finally {
         $_SESSION['glpiactiveprofile'][Charter::$rightname] = $rights;
      }
      $terms->getFromDB($terms->getID());
      $this->assertSame('Conditions Protegees', $terms->fields['name']);
   }

   /** @return iterable<string, array{0: mixed}> */
   public static function refusedSections(): iterable {
      $row = ['itemtype' => 'Computer', 'type_name' => '', 'name' => 'x', 'content' => '', 'revision' => '1', 'revision_date' => '', 'is_recursive' => 1];
      yield 'pas une liste' => ['texte'];
      yield 'ligne non structurée' => [['texte']];
      yield 'clé inconnue' => [[$row + ['users_id' => 2]]];
      yield 'clé absente' => [[array_diff_key($row, ['name' => 1])]];
      yield 'nom vide' => [[['name' => ' '] + $row]];
      yield 'révision trop longue' => [[['revision' => str_repeat('r', 51)] + $row]];
      yield 'date impossible' => [[['revision_date' => '2026-02-30'] + $row]];
      yield 'contenu trop long' => [[['content' => str_repeat('a', 65536)] + $row]];
      yield 'booléen en texte' => [[['is_recursive' => '1'] + $row]];
      yield 'cible en double' => [[$row, $row]];
   }

   #[DataProvider('refusedSections')]
   public function testAnInvalidSectionRefusesTheFile(mixed $section): void {
      $this->assertNull(SpecificTermsTransfer::validate($section));
      $this->expectException(\InvalidArgumentException::class);
      ConfigTransfer::parse((string) json_encode(['plugin' => 'assetsign', 'format_version' => ConfigTransfer::FORMAT_VERSION, 'specific_terms' => $section]));
   }

   public function testInstallKeepsExistingSheetsWithoutTerms(): void {
      global $DB;
      $this->assertTrue($DB->tableExists(SpecificTerms::TABLE));
      $this->assertTrue($DB->fieldExists(Assetsign::getTable(), SpecificTerms::MAP_COLUMN));
      $this->assertTrue($DB->fieldExists(Charter::getTable(), 'target_itemtype'));
      SpecificTerms::install(new \Migration('558'));
      $entityId = $this->createTestEntity(0, 'PHPUnit 558 Installation');
      $this->assertNull($this->reload($this->createBareAssetsign($entityId))->fields[SpecificTerms::MAP_COLUMN]);
   }
}
