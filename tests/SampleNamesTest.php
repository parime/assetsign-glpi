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

use GlpiPlugin\Assetsign\Accessory;
use GlpiPlugin\Assetsign\Kit;
use GlpiPlugin\Assetsign\SampleNames;

/**
 * Issue #474 : accessoires et kit d'exemple dans la langue par defaut de GLPI. Aucun libelle
 * traduit ecrit en dur : les noms attendus sont lus dans SampleNames::translations().
 */
final class SampleNamesTest extends AssetsignTestCase
{
   private function setDefaultLanguage(string $language): void {
       global $CFG_GLPI;
       $CFG_GLPI['language'] = $language;
   }

   private function addRow(string $itemtype, string $name): int {
       $item = new $itemtype();
       $id = (int) $item->add(['name' => $name, 'entities_id' => 0, 'is_recursive' => 1]);
       $this->assertGreaterThan(0, $id);
       return $id;
   }

   private function nameOf(string $itemtype, int $id): string {
       $item = new $itemtype();
       $this->assertTrue($item->getFromDB($id));
       return (string) $item->fields['name'];
   }

   public function testEveryShippedNameIsTranslatedInEnglishAndKeptInFrench(): void {
       $english = SampleNames::translations('en_GB');
       $french = SampleNames::translations('fr_FR');

       $sources = array_merge(SampleNames::ACCESSORIES, [SampleNames::KIT]);
       $this->assertSame($sources, array_keys($english));
      foreach ($sources as $source) {
          $this->assertNotSame('', $english[$source]);
          $this->assertNotSame($source, $english[$source], 'nom livre sans traduction anglaise : ' . $source);
          $this->assertSame($source, $french[$source]);
      }
       // Le kit d'exemple ne reference que des accessoires livres.
       $this->assertSame([], array_diff(SampleNames::KIT_ACCESSORIES, SampleNames::ACCESSORIES));
   }

   public function testTranslationsDoNotChangeTheSessionLanguage(): void {
       global $TRANSLATE;
       $before = $TRANSLATE->getLocale();
       SampleNames::translations('en_GB');
       SampleNames::translations('de_DE');
       $this->assertSame($before, $TRANSLATE->getLocale());
   }

   public function testRenameOnlyTouchesRowsStillNamedAsShipped(): void {
       $this->setDefaultLanguage('en_GB');
       $english = SampleNames::translations('en_GB');

       $shipped = $this->addRow(Accessory::class, 'Souris');
       $custom = $this->addRow(Accessory::class, 'Souris de test ' . mt_rand());
       $caseChanged = $this->addRow(Accessory::class, 'souris');
       $kit = $this->addRow(Kit::class, SampleNames::KIT);

       $pendingIds = array_column(SampleNames::pendingRenames(), 'id');
       $this->assertContains($shipped, $pendingIds);
       $this->assertContains($kit, $pendingIds);
       $this->assertNotContains($custom, $pendingIds);
       $this->assertNotContains($caseChanged, $pendingIds);

       $customName = $this->nameOf(Accessory::class, $custom);
       $this->assertGreaterThanOrEqual(2, SampleNames::renameToDefaultLanguage());

       $this->assertSame($english['Souris'], $this->nameOf(Accessory::class, $shipped));
       $this->assertSame($english[SampleNames::KIT], $this->nameOf(Kit::class, $kit));
       $this->assertSame($customName, $this->nameOf(Accessory::class, $custom));
       $this->assertSame('souris', $this->nameOf(Accessory::class, $caseChanged));

       // Rien de plus a faire : un second passage ne touche plus a ces lignes.
       $this->assertSame([], SampleNames::pendingRenames());
       $this->assertSame(0, SampleNames::renameToDefaultLanguage());
   }

   public function testNothingToRenameWhenTheDefaultLanguageIsFrench(): void {
       $this->setDefaultLanguage('fr_FR');
       $this->addRow(Accessory::class, 'Chargeur');
       $this->assertSame([], SampleNames::pendingRenames());
       $this->assertNull(SampleNames::formData());
   }

   public function testTheActionIsOfferedOnlyWithTheRightToModify(): void {
       $this->setDefaultLanguage('en_GB');
       $this->addRow(Accessory::class, 'Clavier');

       $data = SampleNames::formData();
       $this->assertIsArray($data);
       $this->assertGreaterThanOrEqual(1, $data['count']);
       $this->assertNotSame('', $data['language']);

       $saved = $_SESSION['glpiactiveprofile'][Accessory::$rightname] ?? null;
       $_SESSION['glpiactiveprofile'][Accessory::$rightname] = READ;
      try {
          $this->assertFalse(SampleNames::canRename());
          $this->assertNull(SampleNames::formData());
          $this->assertSame([], SampleNames::pendingRenames());
      } finally {
          $_SESSION['glpiactiveprofile'][Accessory::$rightname] = $saved;
      }
   }
}
