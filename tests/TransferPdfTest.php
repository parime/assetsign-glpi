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
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Pdf\TransferPdfBuilder;
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\Transfer;

/**
 * Issue #482 : PDF unique de passation, genere quand les deux fiches jumelles sont signees et
 * joint aux deux fiches.
 */
final class TransferPdfTest extends AssetsignTestCase
{
   use PdfTextExtraction;

   private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

   private int $entity;
   private int $outgoing;
   private int $incoming;

   protected function setUp(): void {
       parent::setUp();
       $this->entity = $this->createTestEntity(0, 'PHPUnit PDF passation');
       Config::upsertForEntity($this->entity, [
           'sign_on_assignment'   => 1,
           'sign_on_return'       => 1,
           'sign_on_reassignment' => 1,
           'assign_handed_items'  => 1,
           'handed_items_state'   => Config::HANDED_STATE_UNCHANGED,
           'manage_Computer'      => 1,
           'manage_Monitor'       => 1,
       ]);
       $this->outgoing = $this->createTestUser('Alex', 'Sortant PDF');
       $this->incoming = $this->createTestUser('Sam', 'Entrant PDF');
   }

   private function heldBy(string $itemtype, string $name): \CommonDBTM {
       global $DB;
       $item = new $itemtype();
       $id = (int) $item->add(['name' => $name, 'entities_id' => $this->entity]);
       $DB->update($itemtype::getTable(), ['users_id' => $this->outgoing], ['id' => $id]);
       $item->getFromDB($id);
       return $item;
   }

   /** @return array{return: Assetsign, handover: Assetsign, monitor: \CommonDBTM, computer: \CommonDBTM} */
   private function transfer(string $suffix): array {
       $computer = $this->heldBy('Computer', 'PHPUNIT-PDF-PC-' . $suffix);
       $monitor = $this->heldBy('Monitor', 'PHPUNIT-PDF-ECRAN-' . $suffix);
       $pair = Assetsign::createTransfer('Computer', $computer->getID(), $this->incoming, [['itemtype' => 'Monitor', 'items_id' => $monitor->getID()]]);
       return $pair + ['monitor' => $monitor, 'computer' => $computer];
   }

   /** Signature comme SignController : image gardee, preuve, puis changement de statut. */
   private function sign(Assetsign $sheet, string $method = Signature::METHOD_DRAWN, int $status = Assetsign::STATUS_SIGNED): void {
       $sheet->getFromDB($sheet->getID());
      if ($method !== Signature::METHOD_PAPER) {
          Transfer::keepSignature($sheet, self::PNG);
      }
       Signature::recordProofForAssetsign($sheet, [
           'signer_name' => 'PHPUNIT-SIGNATAIRE-' . $sheet->getID(), 'document_hash' => str_repeat('a', 64),
           'signed_at' => '2026-12-20 10:30:00', 'signature_method' => $method,
       ]);
       $sheet->update(['id' => $sheet->getID(), 'status' => $status]);
       $sheet->getFromDB($sheet->getID());
   }

   private function field(Assetsign $sheet, string $field): string {
       $sheet->getFromDB($sheet->getID());
       return (string) $sheet->fields[$field];
   }

   public function testSignatureIsKeptOnlyForTransferSheets(): void {
       $ordinary = $this->createBareAssetsign($this->entity, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
       Transfer::keepSignature($ordinary, self::PNG);
       $this->assertSame('', $this->field($ordinary, 'transfer_signature'));

       ['return' => $return] = $this->transfer('1');
       Transfer::keepSignature($return, self::PNG);
       $this->assertSame(self::PNG, $this->field($return, 'transfer_signature'));
   }

   public function testNoPdfUntilBothSignaturesThenOnePdfOnBothSheets(): void {
       ['return' => $return, 'handover' => $handover, 'monitor' => $monitor, 'computer' => $computer] = $this->transfer('2');

       $this->sign($return);
       $this->assertSame('0', $this->field($handover, 'document_id_transfer'));
       $this->assertSame(self::PNG, $this->field($return, 'transfer_signature'), 'Image gardee jusqu\'a la seconde signature.');

       $this->sign($handover);

       $docId = (int) $this->field($handover, 'document_id_transfer');
       $this->assertGreaterThan(0, $docId);
       $this->assertSame((string) $docId, $this->field($return, 'document_id_transfer'));
       $this->assertSame('', $this->field($return, 'transfer_signature'), 'Image effacee : elle est dans le PDF.');
       $this->assertSame('', $this->field($handover, 'transfer_signature'));

       $links = (new \Document_Item())->find(['documents_id' => $docId]);
       $linked = array_map(static fn (array $l): string => $l['itemtype'] . ':' . $l['items_id'], $links);
       $this->assertEqualsCanonicalizing(['Computer:' . $computer->getID(), 'User:' . $this->outgoing, 'User:' . $this->incoming], array_values($linked));

       $document = new \Document();
       $document->getFromDB($docId);
       $pdf = (string) file_get_contents(GLPI_DOC_DIR . '/' . $document->fields['filepath']);
       $text = implode("\n", $this->extractPageTexts($pdf));
       foreach (['PHPUNIT-PDF-PC-2', 'PHPUNIT-PDF-ECRAN-2', 'PHPUNIT-SIGNATAIRE-' . $return->getID(), 'PHPUNIT-SIGNATAIRE-' . $handover->getID(), Assetsign::displayReference($return->fields)] as $expected) {
           $this->assertStringContainsString($expected, $text);
       }
       $this->assertSame($monitor->getID(), (int) AssetsignItem::getForAssetsign($handover->getID())[0]['items_id']);

       // Une nouvelle mise a jour de statut ne cree pas de second PDF.
       $handover->update(['id' => $handover->getID(), 'status' => Assetsign::STATUS_SIGNED_ON_PAPER]);
       $this->assertSame((string) $docId, $this->field($handover, 'document_id_transfer'));
   }

   public function testContextListsTheEquipmentAndBothSignaturesWithPaperMentioned(): void {
       ['return' => $return, 'handover' => $handover] = $this->transfer('3');
       $this->sign($return, Signature::METHOD_PAPER, Assetsign::STATUS_SIGNED_ON_PAPER);
       Transfer::keepSignature($handover, self::PNG);
       Signature::recordProofForAssetsign($handover, ['signer_name' => 'X', 'signed_at' => '2026-12-21 09:00:00', 'signature_method' => Signature::METHOD_TYPED]);
       $handover->getFromDB($handover->getID());

       $context = TransferPdfBuilder::context($return, $handover);

       $this->assertSame(['PHPUNIT-PDF-PC-3', 'PHPUNIT-PDF-ECRAN-3'], array_column($context['lines'], 'name'));
       $this->assertSame(Signature::METHOD_PAPER, $context['signatures']['return']['method']);
       $this->assertSame('', $context['signatures']['return']['image']);
       $this->assertSame(str_repeat('a', 64), $context['signatures']['return']['hash']);
       $this->assertSame(Signature::METHOD_TYPED, $context['signatures']['handover']['method']);
       $this->assertSame(self::PNG, $context['signatures']['handover']['image']);

       $html = (new TransferPdfBuilder())->renderHtml($return, $handover);
       $this->assertSame(2, substr_count($html, 'data-assetsign-line'));
       $this->assertStringContainsString('data-assetsign-signature="return"', $html);
       $this->assertStringContainsString('src="' . self::PNG . '"', $html);
   }

   public function testCancelledTransferForgetsTheSignatureAndHasNoPdf(): void {
       ['return' => $return, 'handover' => $handover] = $this->transfer('4');
       $this->sign($return);

       $handover->cancelRequest();

       $this->assertSame('', $this->field($return, 'transfer_signature'));
       $this->assertSame('0', $this->field($return, 'document_id_transfer'));
   }

   public function testSheetPageOffersThePdfOnceComplete(): void {
       ['return' => $return, 'handover' => $handover] = $this->transfer('5');
       $this->sign($return);
       $this->sign($handover);

       ob_start();
       $return->showForm($return->getID());
       $html = (string) ob_get_clean();

       $this->assertStringContainsString('id="assetsign-transfer-pdf"', $html);
       $this->assertStringContainsString('docid=' . $this->field($return, 'document_id_transfer'), $html);
   }
}
