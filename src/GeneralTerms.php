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

use Migration;

/**
 * Issue #589 : texte du gabarit (conditions générales et charte), ses options d'affichage, sa
 * révision et l'adresse de la charte, copiés sur la fiche au même moment que les conditions
 * particulières (SpecificTerms) : envoi à la signature, ou impression papier d'un brouillon.
 *
 * - brouillon : texte en vigueur ;
 * - fiche envoyée : la copie, pour la page de signature, le PDF et la version papier ;
 * - fiche envoyée avant l'installation de cette fonction (pas de copie) : texte en vigueur.
 *
 * Le texte est copié avant remplacement des champs ({beneficiaire}, {date}...) : aucun ne dépend de
 * la signature, ils restent calculés à chaque production du document, comme le reste de la fiche.
 */
final class GeneralTerms
{
   /** Colonne de la fiche (JSON). NULL tant que rien n'est figé. */
   public const COLUMN = 'general_terms';

   /**
    * @return array{content: string, charter_content: string, include_content: bool, include_charter: bool,
    *               charter_url: string,
    *               doc_code: string, doc_revision: string, doc_revision_date: string, date_creation: string}
    */
   public static function forSheet(Assetsign $sheet): array {
      $frozen = !$sheet->isNewItem() && (int) $sheet->fields['status'] !== Assetsign::STATUS_DRAFT
         ? self::frozen($sheet)
         : null;
      return $frozen ?? self::current($sheet);
   }

   /** Copie le texte en vigueur sur la fiche. */
   public static function freeze(Assetsign $sheet): void {
      global $DB;

      $json = json_encode(self::current($sheet), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
      $DB->update(Assetsign::getTable(), [self::COLUMN => $json], ['id' => $sheet->getID()]);
      $sheet->fields[self::COLUMN] = $json;
   }

   /** Fige le texte si ce n'est pas déjà fait (scan d'une version papier déjà imprimée). */
   public static function freezeIfNeeded(Assetsign $sheet): void {
      if (self::frozen($sheet) === null) {
         self::freeze($sheet);
      }
   }

   public static function install(Migration $migration): void {
      global $DB;

      $sheets = Assetsign::getTable();
      if (!$DB->fieldExists($sheets, self::COLUMN)) {
         // NULL pour les fiches existantes : elles continuent de lire le gabarit.
         $migration->addField($sheets, self::COLUMN, 'longtext');
         $migration->migrationOneTable($sheets);
      }
   }

   /**
    * Issue #605 : charte portée par une copie figée, composée comme celle d'une campagne (texte du gabarit
    * et lien). Chaîne vide si la fiche ne portait pas de charte.
    */
   public static function charterHtml(string $json): string {
      $copy = json_decode($json, true);
      return is_array($copy) && !empty($copy['include_charter'])
         ? Campaign::composeCharter((string) ($copy['charter_content'] ?? ''), (string) ($copy['charter_url'] ?? ''))
         : '';
   }

   private static function frozen(Assetsign $sheet): ?array {
      $copy = json_decode((string) ($sheet->fields[self::COLUMN] ?? ''), true);
      return is_array($copy) ? $copy : null;
   }

   private static function current(Assetsign $sheet): array {
      $fields = $sheet->getTemplate()->fields ?? [];
      return [
         'content'           => (string) ($fields['content'] ?? ''),
         'charter_content'   => (string) ($fields['charter_content'] ?? ''),
         'include_content'   => (bool) ($fields['include_content'] ?? true),
         'include_charter'   => (bool) ($fields['include_charter'] ?? true),
         'charter_url'       => (string) (Config::getForEntity((int) $sheet->fields['entities_id'])->fields['charter_url'] ?? ''),
         'doc_code'          => (string) ($fields['doc_code'] ?? ''),
         'doc_revision'      => (string) ($fields['doc_revision'] ?? ''),
         'doc_revision_date' => (string) ($fields['doc_revision_date'] ?? ''),
         // Date de création du gabarit, reprise par l'en-tête de maîtrise documentaire.
         'date_creation'     => (string) ($fields['date_creation'] ?? ''),
      ];
   }
}
