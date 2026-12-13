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

use GlpiPlugin\Assetsign\Renewal;
use GlpiPlugin\Assetsign\Security\CsvCell;
use PHPUnit\Framework\TestCase;

/**
 * Injection de formule dans les exports CSV : toute cellule qui commence par = + - @, une
 * tabulation ou un retour chariot est prefixee d'une apostrophe ; texte ordinaire et nombres
 * restent intacts. Donnees fictives.
 */
final class CsvCellTest extends TestCase
{
   public function testFormulaCellsArePrefixed(): void {
      foreach (['=HYPERLINK("https://exemple.invalid","x")', '+1+1', '-1+1', '@SUM(A1)', "\t=1", "\r=1", '=1'] as $value) {
          $this->assertSame("'" . $value, CsvCell::neutralizeCell($value), json_encode($value));
      }
   }

   public function testPlainTextAndNumbersAreKept(): void {
      foreach (['PC-ATELIER-01', 'Écran 24 pouces', '', 'a=b', '-5', '+3', '12.50', '1100,00', '-0,75'] as $value) {
          $this->assertSame($value, CsvCell::neutralizeCell($value), $value);
      }
       $this->assertSame('', CsvCell::neutralizeCell(null));
       $this->assertSame('-5', CsvCell::neutralizeCell(-5));
       $this->assertSame('12.5', CsvCell::neutralizeCell(12.5));
       $this->assertSame('1', CsvCell::neutralizeCell(true));
   }

   public function testRowKeepsKeysAndNeutralizesEveryCell(): void {
       $this->assertSame(
           ['nom' => "'=1+1", 'note' => 'ok', 0 => '42'],
           CsvCell::neutralizeRow(['nom' => '=1+1', 'note' => 'ok', 0 => 42])
       );
   }

   public function testRenewalExportNeutralizesUserText(): void {
       $csv = Renewal::toCsv([[
           'type'        => '@Ordinateur',
           'name'        => '=HYPERLINK("https://exemple.invalid","PC")',
           'user'        => '+Dupont Fictif',
           'start'       => '2020-01-15',
           'end_of_life' => '2024-01-15',
           'value'       => -5.0,
       ]]);
       $lines = array_values(array_filter(explode("\n", str_replace("\r", '', substr($csv, 3)))));
       $this->assertCount(2, $lines);
       $cells = str_getcsv($lines[1], ';', '"', '');
       $this->assertSame(
           ["'@Ordinateur", "'=HYPERLINK(\"https://exemple.invalid\",\"PC\")", "'+Dupont Fictif", '2020-01-15', '2024-01-15', '-5,00'],
           $cells
       );
      foreach (str_getcsv($lines[0], ';', '"', '') as $header) {
          $this->assertDoesNotMatchRegularExpression('/^[=+\-@\t\r]/', $header);
      }
   }
}
