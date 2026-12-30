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

use GlpiPlugin\Assetsign\Compat\ReAuthentication;
use User;

/** Issue #611 : lire un compte ne dépend pas de la nouvelle saisie du mot de passe de GLPI 12. */
final class ReAuthenticationTest extends AssetsignTestCase
{
   private array $savedSession;

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   /** Les entités sont vérifiées par tests/security/access-matrix.sh : la ligne de commande les voit toutes. */
   public function testAnAccountIsReadableWithTheRightOnly(): void {
      $id = $this->createTestUser('PHPUnit', 'Compte lisible');
      $_SESSION['glpiactiveprofile'][User::$rightname] = READ;
      $this->assertTrue(ReAuthentication::canReadUser(new User(), $id));

      $_SESSION['glpiactiveprofile'][User::$rightname] = 0;
      $this->assertFalse(ReAuthentication::canReadUser(new User(), $id));
   }

   public function testAnUnknownAccountIsNotReadable(): void {
      $this->assertFalse(ReAuthentication::canReadUser(new User(), 0));
      $this->assertFalse(ReAuthentication::canReadUser(new User(), 999999999));
   }
}
