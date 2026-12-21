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

namespace GlpiPlugin\Assetsign\Pdf;

use Document;
use Document_Item;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Signature;
use Html;
use User;

/**
 * Issue #482 : PDF unique d'une passation (#370, #380), genere une fois les deux fiches jumelles
 * signees : liste du materiel, ancien et nouveau detenteur, les deux signatures datees (image
 * gardee dans transfer_signature, cf. Transfer::keepSignature(), ou mention de la signature sur
 * papier) et l'empreinte du PDF signe de chaque fiche. Chaque fiche garde son propre PDF signe.
 * Dans la langue du nouveau detenteur.
 */
final class TransferPdfBuilder
{
   use PdfRenderingHelpers;

   public function build(Assetsign $return, Assetsign $handover): Document {
      $entitiesId = (int) $handover->fields['entities_id'];
      $config = Config::getForEntity($entitiesId);
      $html = $this->renderHtml($return, $handover);
      $binary = $this->renderPdf($html, (bool) ($config->fields['protect_pdf'] ?? false), PdfMetadata::build(
         'Passation',
         $entitiesId,
         self::userName((int) $return->fields['users_id']) . ' > ' . self::userName((int) $handover->fields['users_id'])
      ));

      $tmpName = 'assetsign_transfer_' . bin2hex(random_bytes(16)) . '.pdf';
      if (file_put_contents(GLPI_TMP_DIR . '/' . $tmpName, $binary) === false) {
         throw new \RuntimeException('Ecriture du PDF de passation impossible.');
      }
      // Messages techniques de Document::add() sans interet pour la personne qui signe.
      $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $document = new Document();
      $documentsId = $document->add([
         // Nom fixe en francais, comme « [signée] » (cf. Assetsign::markSigned()).
         'name'          => sprintf('Passation %s / %s', Assetsign::displayReference($return->fields), Assetsign::displayReference($handover->fields)),
         'entities_id'   => $entitiesId,
         '_filename'     => [$tmpName],
         '_tag_filename' => [$tmpName],
      ]);
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
      if (!$documentsId) {
         throw new \RuntimeException('Enregistrement du PDF de passation impossible.');
      }
      $links = [
         [(string) $handover->fields['itemtype'], (int) $handover->fields['items_id']],
         ['User', (int) $return->fields['users_id']],
         ['User', (int) $handover->fields['users_id']],
      ];
      foreach ($links as [$itemtype, $itemsId]) {
         (new Document_Item())->add(['documents_id' => $documentsId, 'itemtype' => $itemtype, 'items_id' => $itemsId]);
      }
      $document->getFromDB($documentsId);
      return $document;
   }

   public function renderHtml(Assetsign $return, Assetsign $handover): string {
      return PdfLanguage::run(
         PdfLanguage::forUser((int) $handover->fields['users_id']),
         fn (): string => TemplateRenderer::getInstance()->render('@assetsign/pdf/transfer.html.twig', self::context($return, $handover))
      );
   }

   /**
    * Contexte du gabarit (public pour les tests : aucune valeur traduite hors des libelles).
    *
    * @return array<string, mixed>
    */
   public static function context(Assetsign $return, Assetsign $handover): array {
      $entitiesId = (int) $handover->fields['entities_id'];
      $target = $handover->getTargetItem();
      $lines = [[
         'type_label'  => Assetsign::getItemtypeLabel((string) $handover->fields['itemtype']),
         'name'        => (string) ($target['name'] ?? ''),
         'serial'      => (string) ($target['serial'] ?? ''),
         'otherserial' => (string) ($target['otherserial'] ?? ''),
      ]];
      foreach (AssetsignItem::getForAssetsign($handover->getID()) as $row) {
         $lines[] = [
            'type_label'  => (string) $row['type_label'],
            'name'        => (string) $row['name'],
            'serial'      => (string) $row['serial'],
            'otherserial' => (string) $row['otherserial'],
         ];
      }

      return [
         'html_lang'     => PdfLanguage::htmlLang(),
         'company_name'  => (string) (Config::getForEntity($entitiesId)->fields['company_name'] ?? ''),
         'doc_header'    => DocumentControlHeader::forEntity($entitiesId),
         'from_name'     => self::userName((int) $return->fields['users_id']),
         'to_name'       => self::userName((int) $handover->fields['users_id']),
         'return_ref'    => Assetsign::displayReference($return->fields),
         'handover_ref'  => Assetsign::displayReference($handover->fields),
         'lines'         => $lines,
         'signatures'    => [
            'return'   => self::signature($return),
            'handover' => self::signature($handover),
         ],
      ];
   }

   /**
    * Signature d'une fiche : la premiere preuve (le signataire de la fiche, avant une eventuelle
    * contre-signature) et l'image gardee pour la passation.
    *
    * @return array<string, mixed>
    */
   private static function signature(Assetsign $sheet): array {
      $proof = array_values(Signature::getAllForAssetsign($sheet->getID()))[0] ?? [];
      $user = new User();
      $user->getFromDB((int) $sheet->fields['users_id']);
      $signedAt = (string) ($proof['signed_at'] ?? $sheet->fields['date_signed'] ?? '');
      return [
         'signer_name'  => (string) ($proof['signer_name'] ?? '') ?: self::userName((int) $sheet->fields['users_id']),
         'signer_title' => PdfMetadata::signerTitle($user->fields),
         'signed_at'    => $signedAt !== '' ? (string) Html::convDateTime($signedAt) : '',
         'method'       => (string) ($proof['signature_method'] ?? Signature::METHOD_DRAWN),
         'witness_name' => (string) ($proof['witness_name'] ?? ''),
         'hash'         => (string) ($proof['document_hash'] ?? ''),
         'image'        => (string) ($sheet->fields['transfer_signature'] ?? ''),
      ];
   }

   private static function userName(int $usersId): string {
      $user = new User();
      return $usersId > 0 && $user->getFromDB($usersId) ? PdfMetadata::personName($user->fields) : '-';
   }
}
