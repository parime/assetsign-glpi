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

use GlpiPlugin\Assetsign\NewcomerLogic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #513 : rapprochement entre le nom saisi d'un arrivant et un compte (aucune base de données).
 */
final class NewcomerLogicTest extends TestCase
{
   /** @return array<string, array{string, string, string, int}> */
   public static function names(): array {
      return [
         'identiques'                    => ['Zoé Durand', 'Zoé', 'Durand', NewcomerLogic::MATCH_FULL],
         'accents et casse'              => ['zoe DURAND', 'Zoé', 'Durand', NewcomerLogic::MATCH_FULL],
         'nom puis prénom'               => ['Durand Zoé', 'Zoé', 'Durand', NewcomerLogic::MATCH_FULL],
         'nom composé, tiret ou espace'  => ['Jean Pierre Le Goff', 'Jean-Pierre', 'Le Goff', NewcomerLogic::MATCH_FULL],
         'même nom, autre prénom'        => ['Zoé Durand', 'Paul', 'Durand', NewcomerLogic::MATCH_NAME],
         'compte sans prénom'            => ['Zoé Durand', '', 'Durand', NewcomerLogic::MATCH_NAME],
         'faute de frappe'               => ['Zoé Durant', 'Zoé', 'Durand', NewcomerLogic::MATCH_CLOSE],
         'nom court, une lettre'         => ['Li Wu', 'Li', 'Xu', NewcomerLogic::MATCH_NONE],
         'même prénom seulement'         => ['Zoé Durand', 'Zoé', 'Lefebvre', NewcomerLogic::MATCH_NONE],
         'saisie vide'                   => ['', 'Zoé', 'Durand', NewcomerLogic::MATCH_NONE],
         'compte sans nom'               => ['Zoé Durand', '', '', NewcomerLogic::MATCH_NONE],
         'ponctuation seule'             => ['--', '', '-', NewcomerLogic::MATCH_NONE],
      ];
   }

   #[DataProvider('names')]
   public function testMatch(string $typed, string $firstname, string $realname, int $expected): void {
      $this->assertSame($expected, NewcomerLogic::match($typed, $firstname, $realname));
   }

   public function testAgeInDays(): void {
      $now = (int) strtotime('2026-03-10 12:00:00');
      $this->assertSame(0, NewcomerLogic::ageInDays('2026-03-10 08:00:00', $now));
      $this->assertSame(0, NewcomerLogic::ageInDays('2026-03-09 13:00:00', $now), 'moins de 24 heures');
      $this->assertSame(9, NewcomerLogic::ageInDays('2026-03-01 12:00:00', $now));
      $this->assertSame(0, NewcomerLogic::ageInDays('2026-04-01 12:00:00', $now), 'date future');
      $this->assertSame(0, NewcomerLogic::ageInDays(null, $now));
      $this->assertSame(0, NewcomerLogic::ageInDays('illisible', $now));
   }
}
