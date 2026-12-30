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
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\GeneralTerms;
use GlpiPlugin\Assetsign\PaperSignature;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\SpecificTerms;
use GlpiPlugin\Assetsign\Template;
use GlpiPlugin\Assetsign\Token;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Issue #589 : le texte du gabarit (conditions générales, charte) montré à la signature reste celui
 * de la fiche envoyée. Aucune assertion sur un libellé traduit.
 */
final class GeneralTermsTest extends AssetsignTestCase
{
   use PdfTextExtraction;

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

   private function template(int $entityId, string $marker, int $type = Assetsign::TYPE_HANDOVER): Template {
      $template = new Template();
      $id = (int) $template->add([
         'name' => "Gabarit $marker", 'entities_id' => $entityId, 'type' => $type, 'is_default' => 1, 'is_active' => 1,
         'content' => "<p>General$marker {materiel}</p>", 'charter_content' => "<p>Charte$marker</p>",
         'include_content' => 1, 'include_charter' => 1, 'doc_code' => 'FOR-589', 'doc_revision' => "rev$marker",
      ]);
      $this->assertGreaterThan(0, $id);
      $template->getFromDB($id);
      return $template;
   }

   /** Modifie tout ce qui est figé : textes, options, révision et adresse de la charte. */
   private function changeSettings(Template $template): void {
      $this->assertTrue($template->update([
         'id' => $template->getID(), 'content' => '<p>GeneralApres</p>', 'charter_content' => '<p>CharteApres</p>',
         'include_content' => 0, 'include_charter' => 0, 'doc_revision' => 'revApres',
      ]));
      Config::upsertForEntity((int) $template->fields['entities_id'], ['charter_url' => 'https://exemple.invalid/apres', 'doc_header_enabled' => 1, 'manage_Computer' => 1]);
   }

   private function entity(string $name): int {
      $entityId = $this->createTestEntity(0, "PHPUnit 589 $name");
      Config::upsertForEntity($entityId, ['charter_url' => 'https://exemple.invalid/avant', 'doc_header_enabled' => 1, 'manage_Computer' => 1]);
      return $entityId;
   }

   private function draft(Template $template, int $usersId = 0, int $type = Assetsign::TYPE_HANDOVER): Assetsign {
      $entityId = (int) $template->fields['entities_id'];
      $computer = $this->createTestComputer($entityId, 'PC589');
      $sheet = new Assetsign();
      $sheet->getFromDB((int) $sheet->add([
         'entities_id' => $entityId, 'itemtype' => 'Computer', 'items_id' => $computer->getID(),
         'users_id' => $usersId ?: $this->createTestUser('Dora', 'Destinatairefictive'), 'type' => $type,
         'status' => Assetsign::STATUS_DRAFT, 'plugin_assetsign_templates_id' => $template->getID(),
      ]));
      return $sheet;
   }

   private function reload(Assetsign $sheet): Assetsign {
      $fresh = new Assetsign();
      $this->assertTrue($fresh->getFromDB($sheet->getID()));
      return $fresh;
   }

   private static function html(Assetsign $sheet): string {
      return (new HandoverPdfBuilder())->renderHtml($sheet);
   }

   private function pdfPath(int $documentsId): string {
      $document = new \Document();
      $this->assertTrue($document->getFromDB($documentsId));
      return GLPI_DOC_DIR . '/' . $document->fields['filepath'];
   }

   private function pdfText(int $documentsId): string {
      return implode(' ', $this->extractPageTexts((string) file_get_contents($this->pdfPath($documentsId))));
   }

   private function sign(Assetsign $sheet, int $usersId): ?string {
      $_SESSION['glpiID'] = $usersId;
      return (new SignController())->submit(Token::createForAssetsign($this->reload($sheet), 30), self::signaturePng(), ['ip' => '192.0.2.10', 'user_agent' => 'PHPUnit']);
   }

   private function assertInitialText(string $html): void {
      $this->assertStringContainsString('GeneralAvant PC589', $html, 'Les champs du texte sont toujours remplacés.');
      $this->assertStringContainsString('CharteAvant', $html);
      $this->assertStringContainsString('https://exemple.invalid/avant', $html);
      $this->assertStringContainsString('revAvant', $html);
      $this->assertStringNotContainsString('Apres', $html);
      $this->assertStringNotContainsString('/apres', $html);
   }

   // ------------------------------------------------------------------------------------ Tests

   /** @return iterable<string, array{0: int}> */
   public static function sheetTypes(): iterable {
      yield 'remise' => [Assetsign::TYPE_HANDOVER];
      yield 'restitution' => [Assetsign::TYPE_RETURN];
      yield 'don' => [Assetsign::TYPE_DON];
      yield 'vente' => [Assetsign::TYPE_VENTE];
      yield 'destruction' => [Assetsign::TYPE_DESTRUCTION];
   }

   #[DataProvider('sheetTypes')]
   public function testADraftFollowsTheSettingsAndASentSheetKeepsItsText(int $type): void {
      $entityId = $this->entity("Envoi $type");
      $template = $this->template($entityId, 'Avant', $type);
      $sent = $this->draft($template, 0, $type);
      $draft = $this->draft($template, 0, $type);
      $sent->sendDraft();
      $before = self::html($this->reload($sent));
      $this->assertInitialText($before);

      $this->changeSettings($template);

      $this->assertSame($before, self::html($this->reload($sent)), 'Document identique après le changement.');
      $current = self::html($this->reload($draft));
      $this->assertStringContainsString('revApres', $current);
      $this->assertStringNotContainsString('GeneralApres', $current, 'include_content décoché : section retirée du brouillon.');
      $this->assertStringNotContainsString('CharteAvant', $current, 'include_charter décoché : charte et adresse retirées.');
      $this->assertStringNotContainsString('https://exemple.invalid/', $current);
      $paper = (new HandoverPdfBuilder())->renderPaperHtml($this->reload($sent), PaperSignature::VARIANT_FORM);
      $this->assertStringContainsString('GeneralAvant', $paper);
      $this->assertStringContainsString('CharteAvant', $paper);
      $this->assertStringNotContainsString('GeneralApres', $paper);
   }

   /** Une fiche signée n'est jamais modifiée : même fichier, même HTML. */
   public function testASignedSheetNeverChanges(): void {
      $entityId = $this->entity('Signee');
      $template = $this->template($entityId, 'Avant');
      $usersId = $this->createTestUser('Paul', 'Signatairefictif');
      $sheet = $this->draft($template, $usersId);
      $sheet->sendDraft();
      $this->changeSettings($template);
      $this->sign($sheet, $usersId);

      $signed = $this->reload($sheet);
      $this->assertContains((int) $signed->fields['status'], Assetsign::STATUSES_SIGNED);
      $path = $this->pdfPath((int) $signed->fields['document_id_signed']);
      $hash = hash_file('sha256', $path);
      $text = $this->pdfText((int) $signed->fields['document_id_signed']);
      $this->assertStringContainsString('GeneralAvant', $text, 'Le PDF signé porte le texte envoyé.');
      $this->assertStringNotContainsString('GeneralApres', $text);
      $html = self::html($signed);

      $this->assertTrue($template->update(['id' => $template->getID(), 'content' => '<p>GeneralEncore</p>', 'include_content' => 1]));
      $this->assertTrue($template->delete(['id' => $template->getID()], true));
      $after = $this->reload($sheet);
      $this->assertSame($html, self::html($after));
      $this->assertSame($hash, hash_file('sha256', $path), 'Fichier signé inchangé, octet pour octet.');
      $this->assertSame($hash, Signature::getForAssetsign($sheet->getID())['document_hash']);
   }

   public function testTheCosignedPdfKeepsTheSameText(): void {
      $entityId = $this->entity('Contresignature');
      Config::upsertForEntity($entityId, ['enable_co_signature' => 1, 'manage_Computer' => 1]);
      $template = $this->template($entityId, 'Avant');
      $supervisor = $this->createTestUser('Rita', 'Responsablefictive');
      $usersId = $this->createTestUser('Alan', 'Agentfictif', ['users_id_supervisor' => $supervisor]);
      $sheet = $this->draft($template, $usersId);
      $sheet->sendDraft();

      $cosignerToken = $this->sign($sheet, $usersId);
      $this->assertNotNull($cosignerToken);
      $this->changeSettings($template);
      $_SESSION['glpiID'] = $supervisor;
      (new SignController())->submit($cosignerToken, self::signaturePng(), ['ip' => '192.0.2.11', 'user_agent' => 'PHPUnit']);

      $text = $this->pdfText((int) $this->reload($sheet)->fields['document_id_cosigned']);
      $this->assertStringContainsString('GeneralAvant', $text);
      $this->assertStringNotContainsString('GeneralApres', $text);
   }

   /** Matériel ou observations ajoutés, puis annulation : le texte reste celui de l'envoi. */
   public function testChangesToASentSheetKeepTheFrozenText(): void {
      $entityId = $this->entity('Materiel');
      $template = $this->template($entityId, 'Avant');
      $sheet = $this->draft($template);
      $sheet->sendDraft();
      $this->changeSettings($template);

      $sheet = $this->reload($sheet);
      $frozen = $sheet->fields[GeneralTerms::COLUMN];
      $screen = new \Monitor();
      $screen->getFromDB((int) $screen->add(['name' => 'ECRAN-589', 'entities_id' => $entityId]));
      $sheet->addInventoriedItem('Monitor', $screen->getID());
      $sheet = $this->reload($sheet);
      $text = $this->pdfText((int) $sheet->fields['document_id_unsigned']);
      $this->assertStringContainsString('ECRAN-589', $text);
      $this->assertStringContainsString('GeneralAvant', $text);
      $this->assertStringNotContainsString('GeneralApres', $text);

      // La copie ne se modifie pas par une mise à jour ordinaire de la fiche.
      $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_CANCELLED, GeneralTerms::COLUMN => '{}']);
      $cancelled = $this->reload($sheet);
      $this->assertSame($frozen, $cancelled->fields[GeneralTerms::COLUMN]);
      $this->assertInitialText(self::html($cancelled));
   }

   /** Fiche envoyée avant la mise à jour du plugin : sans copie, elle lit toujours le gabarit. */
   public function testASheetSentBeforeTheUpdateStillReadsTheTemplate(): void {
      $entityId = $this->entity('Ancienne');
      $template = $this->template($entityId, 'Avant');
      $sheet = $this->draft($template);
      $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SENT]);
      $this->assertNull($this->reload($sheet)->fields[GeneralTerms::COLUMN]);
      $this->assertTrue($template->update(['id' => $template->getID(), 'content' => '<p>GeneralApres</p>']));
      $this->assertStringContainsString('GeneralApres', self::html($this->reload($sheet)));
      PaperSignature::renderPdf($this->reload($sheet), PaperSignature::VARIANT_FORM, 2);
      $this->assertNull($this->reload($sheet)->fields[GeneralTerms::COLUMN], 'Rien n\'est ajouté après coup.');
   }

   /** Le texte imprimé d'un brouillon est celui qui reste après le dépôt du scan. */
   public function testThePrintedPaperVersionKeepsItsText(): void {
      $entityId = $this->entity('Papier');
      $template = $this->template($entityId, 'Avant');
      $sheet = $this->draft($template);
      $this->assertStringStartsWith('%PDF-', PaperSignature::renderPdf($sheet, PaperSignature::VARIANT_FORM, 2));
      $this->changeSettings($template);

      $scan = GLPI_TMP_DIR . '/phpunit589-' . random_int(1000, 9999) . '.png';
      file_put_contents($scan, base64_decode(explode(',', self::signaturePng())[1]));
      PaperSignature::attachScan($this->reload($sheet), $scan, 'scan.png', 2);
      $this->assertInitialText(self::html($this->reload($sheet)));
   }

   /** Un scan déposé sur un brouillon jamais imprimé fige le texte en vigueur. */
   public function testAScanOfANeverPrintedDraftFreezesTheCurrentText(): void {
      $entityId = $this->entity('Scan direct');
      $template = $this->template($entityId, 'Avant');
      $sheet = $this->draft($template);
      $scan = GLPI_TMP_DIR . '/phpunit589-' . random_int(1000, 9999) . '.png';
      file_put_contents($scan, base64_decode(explode(',', self::signaturePng())[1]));
      PaperSignature::attachScan($sheet, $scan, 'scan.png', 2);
      $this->changeSettings($template);
      $this->assertInitialText(self::html($this->reload($sheet)));
   }

   /** Le texte figé est assaini à l'affichage, comme celui du gabarit. */
   /** Les textes figés ne se saisissent pas : ni à la création, ni à la modification. */
   public function testTheFrozenColumnsAreIgnoredInTheInput(): void {
      $template = $this->template($this->entity('saisie'), 'Avant');
      $entityId = (int) $template->fields['entities_id'];
      $values = [GeneralTerms::COLUMN => '{"content":"x"}', SpecificTerms::MAP_COLUMN => '{"x":1}'];
      $sheet = new Assetsign();
      $id = (int) $sheet->add([
         'entities_id' => $entityId, 'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_DRAFT,
         'itemtype' => 'Computer', 'items_id' => $this->createTestComputer($entityId, 'PC589')->getID(),
         'users_id' => $this->createTestUser('Dora', 'Destinatairefictive'),
         'plugin_assetsign_templates_id' => $template->getID(),
      ] + $values);
      $this->assertGreaterThan(0, $id);
      $this->assertTrue($sheet->update(['id' => $id, 'observations' => 'Vu'] + $values));
      $saved = $this->reload($sheet);
      $this->assertSame('Vu', $saved->fields['observations']);
      $this->assertEmpty($saved->fields[GeneralTerms::COLUMN]);
      $this->assertEmpty($saved->fields[SpecificTerms::MAP_COLUMN]);
   }

   public function testTheFrozenTextIsSanitized(): void {
      $entityId = $this->entity('Assaini');
      $template = $this->template($entityId, 'Avant');
      $this->assertTrue($template->update(['id' => $template->getID(), 'content' => '<p>Texte589</p><script>alert(589)</script>']));
      $sheet = $this->draft($template);
      $sheet->sendDraft();
      $html = self::html($this->reload($sheet));
      $this->assertStringContainsString('Texte589', $html);
      $this->assertStringNotContainsString('alert(589)', $html);
   }

   public function testInstallKeepsExistingSheetsWithoutCopy(): void {
      global $DB;
      $this->assertTrue($DB->fieldExists(Assetsign::getTable(), GeneralTerms::COLUMN));
      GeneralTerms::install(new \Migration('589'));
      $this->assertNull($this->reload($this->createBareAssetsign($this->entity('Installation')))->fields[GeneralTerms::COLUMN]);
   }
}
