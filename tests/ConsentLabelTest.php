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
namespace GlpiPlugin\Assetsign\Tests;

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\GeneralTerms;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Template;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * La phrase acceptée à la signature ne cite que ce que le document contient. Les textes ne sont jamais
 * comparés à un libellé : seulement entre eux, et au contenu du document.
 */
final class ConsentLabelTest extends AssetsignTestCase
{
   /** @param array<string, mixed> $template */
   private function sheet(array $template, string $charterUrl = '', bool $withTerms = false, int $type = Assetsign::TYPE_RETURN): Assetsign {
      $entityId = $this->createTestEntity(0, 'PHPUnit consentement ' . random_int(1, mt_getrandmax()));
      Config::upsertForEntity($entityId, ['charter_url' => $charterUrl]);
      $templateId = (int) (new Template())->add($template + [
         'name' => 'PHPUnit consentement', 'entities_id' => $entityId, 'type' => $type, 'is_default' => 1, 'is_active' => 1,
         'content' => '<p>TexteGeneral</p>', 'charter_content' => '<p>TexteCharte</p>', 'include_content' => 1, 'include_charter' => 1,
      ]);
      if ($withTerms) {
         (new Charter())->add([
            'name' => 'Conditions PC', 'entities_id' => $entityId, 'is_recursive' => 1, 'is_active' => 1, 'target' => 'Computer|0',
            'content' => '<p>TexteParticulier</p>', 'revision' => '1', 'revision_date' => '2026-01-15',
         ]);
      }
      $sheet = new Assetsign();
      $sheet->getFromDB((int) $sheet->add([
         'entities_id' => $entityId, 'itemtype' => 'Computer', 'items_id' => $this->createTestComputer($entityId, 'PC consentement')->getID(),
         'users_id' => 2, 'type' => $type, 'status' => Assetsign::STATUS_DRAFT, 'plugin_assetsign_templates_id' => $templateId,
      ]));

      return $sheet;
   }

   /** Phrase attendue pour ce que contient le document ; chaque combinaison a la sienne. */
   private function labelFor(bool $general, bool $charter, bool $terms = false): string {
      $sheet = $this->sheet(['include_content' => (int) $general, 'include_charter' => (int) $charter], '', $terms, Assetsign::TYPE_HANDOVER);
      $html = (new HandoverPdfBuilder())->renderHtml($sheet);
      self::assertSame([$general, $charter, $terms], [
         str_contains($html, 'TexteGeneral'), str_contains($html, 'TexteCharte'), str_contains($html, 'TexteParticulier'),
      ], 'Contenu du document.');

      return GeneralTerms::consentLabel($sheet);
   }

   public function testEachContentHasItsOwnSentence(): void {
      $labels = [];
      foreach ([true, false] as $general) {
         foreach ([true, false] as $charter) {
            foreach ([true, false] as $terms) {
               $labels[] = $this->labelFor($general, $charter, $terms);
            }
         }
      }
      self::assertCount(8, array_unique($labels));
   }

   /** @return iterable<string, array{array<string, mixed>, string, bool}> gabarit, lien vers la charte, charte présente */
   public static function charters(): iterable {
      yield 'aucune charte' => [['charter_content' => ''], '', false];
      yield 'charte vide' => [['charter_content' => '<p>&nbsp;</p><p><br></p>'], '', false];
      yield 'charte non reprise' => [['include_charter' => 0], 'https://exemple.invalid/charte', false];
      yield 'texte de charte' => [[], '', true];
      yield 'lien seul' => [['charter_content' => ''], 'https://exemple.invalid/charte', true];
   }

   /** @param array<string, mixed> $template */
   #[DataProvider('charters')]
   public function testAReturnOnlyNamesACharterThatExists(array $template, string $url, bool $hasCharter): void {
      self::assertSame($this->labelFor(true, $hasCharter), GeneralTerms::consentLabel($this->sheet($template, $url)));
   }

   public function testAnInterventionReportHasANeutralSentence(): void {
      self::assertSame($this->labelFor(false, false), GeneralTerms::consentLabel($this->sheet([], '', false, Assetsign::TYPE_INTERVENTION)));
   }
}
