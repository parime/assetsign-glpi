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
 * Issue #622 : quand le gabarit désigne une charte de la liste, la copie en garde le nom, la révision et
 * l'empreinte. Un article ou un document GLPI est désigné par son lien, un texte est recopié.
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
    *               charter_url: string, charter?: array<string, mixed>|null,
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

   /**
    * Issue #622 : ce que la fiche dit de la charte.
    *
    * - aucune charte choisie : le texte du gabarit et l'adresse de la configuration, comme avant ;
    * - charte historique (gabarit par défaut de l'entité) : les mêmes, avec son nom et sa révision ;
    * - texte : le texte de la charte ;
    * - article ou document GLPI : le lien. Une personne externe n'a pas de compte pour l'ouvrir : le texte
    *   de l'article est alors recopié, et un document est désigné par son nom et son empreinte.
    *
    * @return array{charter_content: string, charter_url: string, charter: array<string, mixed>|null}
    */
   public static function charterParts(?Charter $charter, string $templateText, string $configUrl, int $entitiesId, bool $isExternal = false): array {
      if ($charter === null) {
         return ['charter_content' => $templateText, 'charter_url' => $configUrl, 'charter' => null];
      }
      $source = $charter->getSource();
      if ($charter->isHandoverTemplateSource()) {
         $default = Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $entitiesId);
         $text = (string) ($default?->fields['charter_content'] ?? '');
      } else {
         $configUrl = '';
         $isCopied = $source === Charter::SOURCE_TEXT || ($source === Charter::SOURCE_KNOWBASE && $isExternal);
         $text = $isCopied ? $charter->getContentHtml($entitiesId) : '';
      }
      return [
         'charter_content' => $text,
         'charter_url'     => $configUrl,
         'charter'         => [
            'id'            => $charter->getID(),
            'name'          => (string) $charter->fields['name'],
            'revision'      => (string) $charter->fields['revision'],
            'revision_date' => (string) ($charter->fields['revision_date'] ?? ''),
            'source'        => $source,
            'url'           => $isExternal ? '' : $charter->getAbsoluteUrl(),
            'filename'      => $charter->getFilename(),
         ] + $charter->getFingerprint($entitiesId),
      ];
   }

   /**
    * Issue #622 : un article ou un document peut changer entre l'envoi et la signature, alors que la
    * personne l'ouvre par son lien. La version lue à la signature est alors notée sur la fiche, à côté de
    * celle de l'envoi. Appelé juste avant de produire le premier PDF signé.
    */
   public static function noteCharterAtSignature(Assetsign $sheet): void {
      global $DB;

      $copy = self::frozen($sheet);
      $frozen = $copy['charter'] ?? null;
      if (!is_array($frozen) || isset($frozen['at_signature'])
         || !in_array($frozen['source'] ?? null, [Charter::SOURCE_KNOWBASE, Charter::SOURCE_DOCUMENT], true)
      ) {
         return;
      }
      $charter = new Charter();
      $current = $charter->getFromDB((int) $frozen['id'])
         ? ['revision' => (string) $charter->fields['revision']] + $charter->getFingerprint((int) $sheet->fields['entities_id'])
         : ['revision' => '', 'algorithm' => (string) $frozen['algorithm'], 'hash' => ''];
      if ($current['hash'] === $frozen['hash'] && $current['revision'] === $frozen['revision']) {
         return;
      }
      $copy['charter']['at_signature'] = $current;
      $json = json_encode($copy, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
      $DB->update(Assetsign::getTable(), [self::COLUMN => $json], ['id' => $sheet->getID()]);
      $sheet->fields[self::COLUMN] = $json;
   }

   /** @return array{name: string, url: string, filename: string}|null Charte à ouvrir depuis la page de signature. */
   public static function charterLink(Assetsign $sheet): ?array {
      $terms = self::forSheet($sheet);
      $charter = $terms['charter'] ?? null;
      return $terms['include_charter'] && !empty($charter['url'])
         ? ['name' => $charter['name'], 'url' => $charter['url'], 'filename' => $charter['filename']]
         : null;
   }

   /**
    * Phrase que la personne accepte sur la page de signature : seulement ce que son document contient, avec
    * les mêmes conditions que templates/pdf/handover.html.twig. Le texte n'est pas repris dans le PDF signé.
    */
   public static function consentLabel(Assetsign $sheet): string {
      // Compte rendu d'intervention : le PDF y intitule ce texte « Attestation », pas « Conditions générales ».
      if ((int) $sheet->fields['type'] === Assetsign::TYPE_INTERVENTION) {
         return __('J\'ai lu le document ci-dessus et j\'accepte son contenu.', 'assetsign');
      }
      $terms = self::forSheet($sheet);
      $hasText = static fn (string $html): bool => trim(html_entity_decode(strip_tags($html, '<img>')), " \n\r\t\u{a0}") !== '';
      $general = $terms['include_content'] && $hasText($terms['content']);
      $charter = $terms['include_charter']
         && ($hasText($terms['charter_content']) || $terms['charter_url'] !== '' || !empty($terms['charter']));

      return match ([$general, SpecificTerms::forSheet($sheet) !== [], $charter]) {
         [true, true, true]   => __('J\'ai lu et j\'accepte les conditions générales, les conditions particulières et la charte informatique présentées dans le document ci-dessus.', 'assetsign'),
         [true, true, false]  => __('J\'ai lu et j\'accepte les conditions générales et les conditions particulières présentées dans le document ci-dessus.', 'assetsign'),
         [true, false, true]  => __('J\'ai lu et j\'accepte les conditions générales et la charte informatique présentées dans le document ci-dessus.', 'assetsign'),
         [true, false, false] => __('J\'ai lu et j\'accepte les conditions générales présentées dans le document ci-dessus.', 'assetsign'),
         [false, true, true]  => __('J\'ai lu et j\'accepte les conditions particulières et la charte informatique présentées dans le document ci-dessus.', 'assetsign'),
         [false, true, false] => __('J\'ai lu et j\'accepte les conditions particulières présentées dans le document ci-dessus.', 'assetsign'),
         [false, false, true] => __('J\'ai lu et j\'accepte la charte informatique présentée dans le document ci-dessus.', 'assetsign'),
         default              => __('J\'ai lu le document ci-dessus et j\'accepte son contenu.', 'assetsign'),
      };
   }

   private static function frozen(Assetsign $sheet): ?array {
      $copy = json_decode((string) ($sheet->fields[self::COLUMN] ?? ''), true);
      return is_array($copy) ? $copy : null;
   }

   private static function current(Assetsign $sheet): array {
      $template = $sheet->getTemplate();
      $fields = $template->fields ?? [];
      $entitiesId = (int) $sheet->fields['entities_id'];
      return self::charterParts(
         $template?->getCharter(),
         (string) ($fields['charter_content'] ?? ''),
         (string) (Config::getForEntity($entitiesId)->fields['charter_url'] ?? ''),
         $entitiesId,
         (int) ($sheet->fields['beneficiary_type'] ?? 0) === Assetsign::BENEFICIARY_EXTERNAL
      ) + [
         'content'           => (string) ($fields['content'] ?? ''),
         'include_content'   => (bool) ($fields['include_content'] ?? true),
         'include_charter'   => (bool) ($fields['include_charter'] ?? true),
         'doc_code'          => (string) ($fields['doc_code'] ?? ''),
         'doc_revision'      => (string) ($fields['doc_revision'] ?? ''),
         'doc_revision_date' => (string) ($fields['doc_revision_date'] ?? ''),
         // Date de création du gabarit, reprise par l'en-tête de maîtrise documentaire.
         'date_creation'     => (string) ($fields['date_creation'] ?? ''),
      ];
   }
}
