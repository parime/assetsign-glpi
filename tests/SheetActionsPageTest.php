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

use PHPUnit\Framework\TestCase;

/** Ordre des contrôles des pages d'action, lu dans leur code : ni GLPI ni base. */
final class SheetActionsPageTest extends TestCase
{
   /** Le droit de modifier la fiche est vérifié avant toute action ; seule la signature du technicien le précède. */
   public function testEveryActionComesAfterTheCheckOfTheSheet(): void {
      $page = $this->page('assetsign.form.php');
      $loaded = strpos($page, '$assetsign->can($id, READ)');
      $check = strpos($page, 'if ($_POST !== [] && !$assetsign->can($id, UPDATE))');
      self::assertIsInt($loaded);
      self::assertIsInt($check);

      $before = [];
      $after = 0;
      preg_match_all('/isset\(\$_POST\[\'([a-z_]+)\'\]\)/', $page, $actions, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
      foreach ($actions as $action) {
         if ($action[0][1] > $check) {
            $after++;
         } else if ($action[0][1] > $loaded) {
            $before[] = $action[1][0];
         }
      }
      self::assertSame(['technician_sign'], $before);
      self::assertGreaterThan(25, $after);
   }

   public function testTheSignaturePageAsksForTheConsent(): void {
      $page = $this->page('sign.php');
      $check = strpos($page, "(\$_POST['consent'] ?? '') !== '1'");
      self::assertIsInt($check);
      self::assertGreaterThan($check, strpos($page, '$controller->submit('));
      self::assertStringContainsString('consent: consentBox.checked', (string) file_get_contents(__DIR__ . '/../public/js/sign/sign.js'));
   }

   private function page(string $name): string {
      return (string) file_get_contents(__DIR__ . '/../front/' . $name);
   }
}
