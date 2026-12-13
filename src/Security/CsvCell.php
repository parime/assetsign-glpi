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

namespace GlpiPlugin\Assetsign\Security;

/**
 * Neutralisation des cellules d'un export CSV (injection de formule, recommandation OWASP) :
 * une cellule qui commence par = + - @, une tabulation ou un retour chariot serait interpretee
 * comme une formule a l'ouverture dans un tableur. Elle est prefixee d'une apostrophe.
 *
 * GLPI 11 n'offre pas de neutraliseur pour fputcsv (SpreadsheetValueBinder ne sert qu'a
 * PhpSpreadsheet) : ce point de passage unique sert a TOUS les exports CSV du plugin, pour
 * toutes les cellules, en-tetes compris (regle Semgrep commune de glpi-plugin-security :
 * l'argument « ligne » de fputcsv est un appel a neutralizeRow()).
 */
final class CsvCell
{
    /**
     * Valeur d'une cellule, neutralisee. Les nombres (entiers, decimaux, signes) restent
     * intacts : « -5 » ou « 12,50 » ne sont pas des formules.
     */
   public static function neutralizeCell(mixed $value): string {
      if ($value === null) {
          return '';
      }
      if (is_int($value) || is_float($value)) {
          return (string) $value;
      }
       $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
      if (preg_match('/^[+-]?\d+(?:[.,]\d+)?$/', $text) === 1) {
          return $text;
      }
      if ($text !== '' && str_contains("=+-@\t\r", $text[0])) {
          return "'" . $text;
      }
       return $text;
   }

    /**
     * Ligne complete, chaque cellule neutralisee (cles conservees).
     *
     * @param array<array-key, mixed> $row
     * @return array<array-key, string>
     */
   public static function neutralizeRow(array $row): array {
       return array_map(self::neutralizeCell(...), $row);
   }
}
