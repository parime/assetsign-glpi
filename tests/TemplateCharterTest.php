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
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ConfigTransfer;
use GlpiPlugin\Assetsign\DocumentReferenceFormat;
use GlpiPlugin\Assetsign\GeneralTerms;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\QrLabelLayout;
use GlpiPlugin\Assetsign\Template;
use GlpiPlugin\Assetsign\Token;

/**
 * Issue #622 : le gabarit d'attribution désigne une charte de la liste.
 */
final class TemplateCharterTest extends AssetsignTestCase
{
   use PdfTextExtraction;

   private int $entityId;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      // Le formulaire d'un nouveau gabarit lit l'entité active : fixée ici plutôt qu'héritée d'un autre test.
      $this->savedSession = $_SESSION;
      $this->entityId = $this->createTestEntity(0, 'PHPUnit 622 ' . random_int(1, mt_getrandmax()));
      Config::upsertForEntity($this->entityId, ['charter_url' => 'https://exemple.invalid/configuration', 'manage_Computer' => 1]);
      $_SESSION['glpiactive_entity'] = $this->entityId;
      $_SESSION['glpiactiveentities'] = [0 => 0, $this->entityId => $this->entityId];
      $_SESSION['glpiactiveentities_string'] = "'0', '" . $this->entityId . "'";
      $_SESSION['glpiactiveprofile']['entities'] = [['id' => 0, 'is_recursive' => 1]];
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   /** @param array<string, mixed> $fields */
   private function charter(string $name, array $fields): Charter {
      $charter = new Charter();
      $id = (int) $charter->add($fields + [
         'name' => $name, 'entities_id' => $this->entityId, 'is_recursive' => 1, 'is_active' => 1,
         'revision' => 'R7', 'revision_date' => '2026-03-15', 'content_source' => Charter::SOURCE_TEXT,
      ]);
      $this->assertGreaterThan(0, $id);
      $charter->getFromDB($id);
      return $charter;
   }

   private function article(string $answer): int {
      return (int) (new \KnowbaseItem())->add(['name' => 'Article 622', 'answer' => $answer, 'users_id' => 2]);
   }

   private function document(): int {
      $file = 'charte-622-' . random_int(1, mt_getrandmax()) . '.txt';
      file_put_contents(GLPI_TMP_DIR . '/' . $file, 'charte ' . $file);
      return (int) (new \Document())->add(['name' => 'Document 622', 'entities_id' => $this->entityId, '_filename' => [$file], '_tag_filename' => [$file]]);
   }

   private function template(int $chartersId, string $ownText = '<p>Ancien texte 622 {beneficiaire}</p>'): Template {
      $template = new Template();
      $id = (int) $template->add([
         'name' => 'Gabarit 622', 'entities_id' => $this->entityId, 'type' => Assetsign::TYPE_HANDOVER, 'is_default' => 1, 'is_active' => 1,
         'content' => '<p>Conditions</p>', 'charter_content' => $ownText, 'include_content' => 1, 'include_charter' => 1,
         'plugin_assetsign_charters_id' => $chartersId,
      ]);
      $this->assertGreaterThan(0, $id);
      $template->getFromDB($id);
      return $template;
   }

   /** @param array<string, mixed> $extra */
   private function draft(Template $template, array $extra = []): Assetsign {
      $sheet = new Assetsign();
      $sheet->getFromDB((int) $sheet->add($extra + [
         'entities_id' => $this->entityId, 'itemtype' => 'Computer',
         'items_id' => $this->createTestComputer($this->entityId, 'PC622')->getID(),
         'users_id' => $this->createTestUser('Lina', 'Signatairefictive'), 'type' => Assetsign::TYPE_HANDOVER,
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

   /** Reprise : un gabarit d'avant garde son texte et l'adresse de la configuration. */
   public function testATemplateWithoutCharterKeepsItsOwnText(): void {
      $html = self::html($this->draft($this->template(0)));
      $this->assertMatchesRegularExpression('/Ancien texte 622 [^{<]*Signatairefictive/', $html);
      $this->assertStringContainsString('https://exemple.invalid/configuration', $html);
      $this->assertStringNotContainsString('SHA-', $html);
   }

   public function testATextCharterIsCopiedWithItsRevisionAndFingerprint(): void {
      $charter = $this->charter('Charte texte <b>622</b>', ['content' => '<p>Texte de la liste, {beneficiaire}</p>']);
      $sheet = $this->draft($this->template($charter->getID()));
      $html = self::html($sheet);
      $this->assertStringContainsString('Charte texte &lt;b&gt;622&lt;/b&gt;', $html);
      $this->assertMatchesRegularExpression('/Texte de la liste, [^{<]*Signatairefictive/', $html);
      $this->assertStringContainsString('R7', $html);
      $this->assertStringContainsString('15/03/2026', $html);
      $this->assertStringContainsString($charter->getContentHash($this->entityId), $html);
      $this->assertStringNotContainsString('Ancien texte 622', $html);
      $this->assertStringNotContainsString('exemple.invalid/configuration', $html, 'Une seule charte sur la fiche.');

      // Fiche envoyée : la version figée ne suit plus la charte.
      $sheet->sendDraft();
      $before = self::html($this->reload($sheet));
      $charter->update(['id' => $charter->getID(), 'content' => '<p>Autre texte</p>', 'revision' => 'R8']);
      $this->assertSame($before, self::html($this->reload($sheet)));
      GeneralTerms::noteCharterAtSignature($this->reload($sheet));
      $this->assertSame($before, self::html($this->reload($sheet)), 'Le texte signé est celui de la fiche.');
   }

   public function testAnArticleOrADocumentIsALink(): void {
      global $CFG_GLPI;

      $article = $this->article('<p>Corps de l\'article 622</p>');
      $document = $this->document();
      $base = $CFG_GLPI['url_base'] ?? '';
      try {
         $CFG_GLPI['url_base'] = 'https://glpi.exemple.invalid/';
         $template = $this->template($this->charter('Charte article', ['content_source' => Charter::SOURCE_KNOWBASE, 'knowbaseitems_id' => $article])->getID());
         $sheet = $this->draft($template);
         $this->assertStringEndsWith('?id=' . $article, (string) GeneralTerms::charterLink($sheet)['url'], 'Lien aussi sur la page de signature.');
         $html = self::html($sheet);
         $this->assertStringContainsString('href="https&#x3A;&#x2F;&#x2F;glpi.exemple.invalid&#x2F;front&#x2F;knowbaseitem.form.php&#x3F;id&#x3D;' . $article . '"', $html);
         $this->assertStringNotContainsString('Corps de l', $html);

         // Une personne externe n'a pas de compte : le texte est recopié, sans lien.
         $external = self::html($this->draft($template, [
            'beneficiary_type' => Assetsign::BENEFICIARY_EXTERNAL, 'users_id' => 0,
            'external_beneficiary_name' => 'Prestataire fictif',
         ]));
         $this->assertStringContainsString('Corps de l', $external);
         $this->assertNull(GeneralTerms::charterLink($this->draft($this->template(0))));
         $this->assertStringNotContainsString('knowbaseitem.form.php', $external);

         $charter = $this->charter('Charte document', ['content_source' => Charter::SOURCE_DOCUMENT, 'documents_id' => $document]);
         $this->assertTrue($template->update(['id' => $template->getID(), 'plugin_assetsign_charters_id' => $charter->getID()]));
         $html = self::html($this->draft($template));
         $file = new \Document();
         $file->getFromDB($document);
         $this->assertStringContainsString('docid&#x3D;' . $document . '"', $html);
         $this->assertStringContainsString((string) $file->fields['sha1sum'], $html);
         $this->assertStringContainsString((string) $file->fields['filename'], $html);
      } finally {
         $CFG_GLPI['url_base'] = $base;
      }
   }

   /** Preuve : une charte modifiée entre l'envoi et la signature est signalée dans le PDF signé. */
   public function testTheSignedPdfTellsTheVersionReadAtSignature(): void {
      $article = $this->article('<p>Version envoyée</p>');
      $charter = $this->charter('Charte suivie', ['content_source' => Charter::SOURCE_KNOWBASE, 'knowbaseitems_id' => $article]);
      $sheet = $this->draft($this->template($charter->getID()));
      $sentHash = $charter->getFingerprint($this->entityId)['hash'];
      $sheet->sendDraft();
      (new \KnowbaseItem())->update(['id' => $article, 'answer' => '<p>Version relue</p>']);
      $signedHash = $charter->getFingerprint($this->entityId)['hash'];
      $this->assertNotSame($sentHash, $signedHash);

      $image = imagecreatetruecolor(200, 80);
      imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
      imageline($image, 20, 40, 180, 40, imagecolorallocate($image, 0, 0, 0));
      ob_start();
      imagepng($image);
      $signature = 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
      $before = $_SESSION['glpiID'];
      try {
         $_SESSION['glpiID'] = (int) $sheet->fields['users_id'];
         (new SignController())->submit(Token::createForAssetsign($this->reload($sheet), 30), $signature, ['ip' => '192.0.2.10', 'user_agent' => 'PHPUnit']);
      } finally {
         $_SESSION['glpiID'] = $before;
      }
      $signed = $this->reload($sheet);
      $this->assertSame(Assetsign::STATUS_SIGNED, (int) $signed->fields['status']);
      $pdf = new \Document();
      $pdf->getFromDB((int) $signed->fields['document_id_signed']);
      $text = implode(' ', $this->extractPageTexts((string) file_get_contents(GLPI_DOC_DIR . '/' . $pdf->fields['filepath'])));
      $flat = (string) preg_replace('/\s+/', '', $text);
      $this->assertStringContainsString($sentHash, $flat);
      $this->assertStringContainsString($signedHash, $flat);

      // La première version lue reste celle de la preuve ; un article supprimé est dit aussi.
      (new \KnowbaseItem())->delete(['id' => $article], true);
      $frozen = $signed->fields[GeneralTerms::COLUMN];
      GeneralTerms::noteCharterAtSignature($signed);
      $this->assertSame($frozen, $this->reload($sheet)->fields[GeneralTerms::COLUMN]);
      $copy = json_decode($frozen, true);
      unset($copy['charter']['at_signature']);
      $signed->fields[GeneralTerms::COLUMN] = json_encode($copy);
      GeneralTerms::noteCharterAtSignature($signed);
      $this->assertSame('', json_decode($signed->fields[GeneralTerms::COLUMN], true)['charter']['at_signature']['hash']);
      $this->assertStringNotContainsString($signedHash, self::html($signed));
   }

   /** La charte historique reprend le texte du gabarit par défaut : la conformité compte ces fiches. */
   public function testTheHistoricalCharterKeepsItsTextAndHash(): void {
      $charter = $this->charter('Charte historique', ['content_source' => Charter::SOURCE_HANDOVER_TEMPLATE]);
      $template = $this->template(0);
      $hash = $charter->getContentHash($this->entityId);
      $this->assertTrue($template->update(['id' => $template->getID(), 'plugin_assetsign_charters_id' => $charter->getID()]));
      $this->assertSame($hash, $charter->getContentHash($this->entityId), 'Aucune signature à refaire.');
      $sheet = $this->draft($template);
      $sheet->sendDraft();
      $html = self::html($this->reload($sheet));
      $this->assertStringContainsString('Ancien texte 622', $html);
      $this->assertStringContainsString('exemple.invalid/configuration', $html);
      $this->assertStringContainsString('R7', $html);
      $this->assertSame($hash, \GlpiPlugin\Assetsign\CampaignLogic::charterHash(GeneralTerms::charterHtml($this->reload($sheet)->fields[GeneralTerms::COLUMN])));
   }

   public function testOnlyAUsableCharterCanBeChosenAndAChosenOneStaysActive(): void {
      $template = $this->template(0);
      $choose = static fn (int $id): bool => (bool) $template->update(['id' => $template->getID(), 'plugin_assetsign_charters_id' => $id]);
      $inactive = $this->charter('Inactive', ['content' => '<p>x</p>', 'is_active' => 0]);
      $empty = $this->charter('Vide', ['content' => '']);
      $elsewhere = $this->createTestEntity(0, 'PHPUnit 622 ailleurs ' . random_int(1, mt_getrandmax()));
      $other = $this->charter('Autre entité', ['content' => '<p>x</p>', 'entities_id' => $elsewhere]);
      foreach ([$inactive->getID(), $empty->getID(), $other->getID(), 999999999] as $id) {
         $this->assertFalse($choose($id));
      }
      $this->assertFalse((new Template())->add(['name' => 'Refusé', 'entities_id' => $this->entityId, 'type' => 0, 'plugin_assetsign_charters_id' => $other->getID()]));

      $charter = $this->charter('Choisie', ['content' => '<p>x</p>']);
      $this->assertTrue($choose($charter->getID()));
      $this->assertSame(['Gabarit 622'], Template::namesUsingCharter($charter->getID()));
      $this->assertFalse($charter->update(['id' => $charter->getID(), 'is_active' => 0]));
      $this->assertFalse($charter->delete(['id' => $charter->getID()], true));
      $this->assertTrue($charter->update(['id' => $charter->getID(), 'is_active' => 1, 'revision' => 'R9']));
      $this->assertTrue($choose(0));
      $this->assertTrue($charter->update(['id' => $charter->getID(), 'is_active' => 0]));
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
   }

   private function form(int $id, array $options = []): string {
      ob_start();
      (new Template())->showForm($id, $options);
      return (string) ob_get_clean();
   }

   public function testTheFormListsChartersAndVariables(): void {
      $charter = $this->charter('Charte du choix', ['content' => '<p>x</p>']);
      $template = $this->template(0);
      $html = $this->form($template->getID());
      $this->assertMatchesRegularExpression('/<option value="' . $charter->getID() . '" *>/', $html);
      $this->assertStringContainsString('name="charter_content"', $html, 'Texte existant toujours modifiable.');
      $this->assertStringContainsString('lieu_beneficiaire', $html);
      $this->assertStringNotContainsString('<code>{beneficiaire}</code>', $html, 'Plus de longue aide.');

      $template->update(['id' => $template->getID(), 'plugin_assetsign_charters_id' => $charter->getID()]);
      $this->assertMatchesRegularExpression('/<option value="' . $charter->getID() . '" selected>/', $this->form($template->getID()));
      $copy = $this->form(-1, ['copy' => $template->getID()]);
      $this->assertMatchesRegularExpression('/<option value="' . $charter->getID() . '" selected>/', $copy);
      $this->assertStringNotContainsString('name="charter_content"', $this->form(-1));

      // Charte dont le contenu a disparu : le formulaire le dit.
      global $DB;
      $DB->update(Charter::getTable(), ['content' => ''], ['id' => $charter->getID()]);
      $this->assertStringContainsString('alert-warning', $this->form($template->getID()));
      $this->assertStringNotContainsString('SHA-256 ', self::html($this->draft($template)));
   }

   /** Chaque variable proposée est vraiment remplacée. */
   public function testEveryProposedVariableIsReplaced(): void {
      $values = array_column(Template::getVariables($this->entityId), 'value');
      $this->assertContains('{beneficiaire}', $values);
      $html = self::html($this->draft($this->template(0, '<p>' . implode(' ', $values) . '</p>')));
      foreach ($values as $value) {
         $this->assertStringNotContainsString($value, $html);
      }
      $this->assertSame(DocumentReferenceFormat::MARKERS, array_map(static fn (array $v): string => trim($v['value'], '{}'), DocumentReferenceFormat::getVariables()));
      $this->assertSame(QrLabelLayout::PLACEHOLDERS, array_map(static fn (array $v): string => trim($v['value'], '{}'), QrLabelLayout::getVariables()));
   }

   /** Export et import : la charte est retrouvée par son nom. */
   public function testTheCharterFollowsTheExportByItsName(): void {
      $name = 'Charte exportée ' . random_int(1, mt_getrandmax());
      $charter = $this->charter($name, ['content' => '<p>x</p>']);
      $this->template($charter->getID());
      $export = ConfigTransfer::export($this->entityId, true, false);
      $templates = array_column($export['templates'], null, 'type');
      $this->assertSame($name, $templates[Assetsign::TYPE_HANDOVER]['charter_name']);
      $this->assertArrayNotHasKey('charter_name', $templates[Assetsign::TYPE_RETURN]);

      $target = $this->createTestEntity(0, 'PHPUnit 622 import ' . random_int(1, mt_getrandmax()));
      $payload = ConfigTransfer::parse((string) json_encode($export));
      $options = ['logo' => false, 'templates' => true];
      $this->assertStringContainsString($name, implode("\n", ConfigTransfer::plan($payload, $target, $options)['report']));
      $local = $this->charter($name, ['content' => '<p>y</p>', 'entities_id' => $target]);
      ConfigTransfer::apply($payload, $target, $options);
      $this->assertSame($local->getID(), Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $target)?->getCharter()?->getID());
   }
}
