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

namespace GlpiPlugin\Assetsign;

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Seal\TimestampClient;

/** Issue #375 : PDF d'essai scellé avec les réglages de l'entité, à ouvrir dans un lecteur PDF. */
final class SealSample
{
   /** @return array{pdf: string, error: string} pdf vide si le scellement ou l'horodatage a échoué */
   public static function run(int $entities_id): array {
      TimestampClient::resetBudget();
      $html = TemplateRenderer::getInstance()->render('@assetsign/pdf/seal_test.html.twig', [
         'lang' => substr((string) ($_SESSION['glpilanguage'] ?? 'en_GB'), 0, 2),
         'date' => \Html::convDateTime(date('Y-m-d H:i:s')),
      ]);
      $builder = new HandoverPdfBuilder();
      $protect = (bool) Config::getForEntity($entities_id)->fields['protect_pdf'];
      $pdf = $builder->renderPdf($html, $protect);
      $settings = SealSettings::getForEntity($entities_id);
      if ($settings === null) {
         return ['pdf' => '', 'error' => 'certificate_missing'];
      }
      // L'essai se fait aussi avant d'activer le scellement.
      $result = DocumentSeal::sealWith($settings, $pdf, $builder->stringCipher());

      return $result['error'] === '' ? ['pdf' => $result['pdf'], 'error' => ''] : ['pdf' => '', 'error' => $result['error']];
   }
}
