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

namespace GlpiPlugin\Assetsign\Notification;

use NotificationTemplateTranslation;

/**
 * Issue #473 : langues des traductions semées pour chaque modèle de notification du plugin.
 *
 * GLPI retient la traduction de la langue du destinataire, sinon la traduction par défaut
 * (langue vide, NotificationTemplate::getByLanguage()). Cette traduction par défaut est en anglais,
 * la langue la plus probable d'un destinataire sans traduction propre (en_US, pt_BR, pl_PL...).
 * Le français a ses propres traductions (fr_FR, fr_BE, fr_CA) pour que les francophones ne
 * basculent pas en anglais. Avant, la traduction par défaut était en français.
 */
final class TemplateLanguages
{
   /** Langue des textes de la traduction par défaut. */
   public const DEFAULT_SOURCE = 'en_GB';

   /** Langues GLPI servies par les textes français. */
   public const FRENCH = ['fr_FR', 'fr_BE', 'fr_CA'];

   /** Tournures des textes livrés par les versions précédentes : un texte resté tel quel est reconnu. */
   private const FORMER_WORDING = ['finaliser cette attribution' => 'finaliser cette remise'];

   /**
    * Traductions à semer : langue GLPI ('' pour la traduction par défaut) => langue du texte.
    *
    * @param list<string> $languages langues des textes livrés, hors français
    * @return array<string, string>
    */
   public static function rows(array $languages): array {
       $rows = ['' => self::DEFAULT_SOURCE];
      foreach ($languages as $language) {
         if ($language !== 'fr_FR') {
             $rows[$language] = $language;
         }
      }
      foreach (self::FRENCH as $language) {
          $rows[$language] = 'fr_FR';
      }
       return $rows;
   }

   /**
    * Vrai si la traduction enregistrée est encore le texte livré (aux espaces près) : seule une
    * traduction non modifiée par l'organisation peut être remplacée.
    *
    * @param array{subject?: mixed, content_html?: mixed} $stored
    * @param array{subject: string, html: string} $shipped
    */
   public static function isShipped(array $stored, array $shipped): bool {
       return self::normalize((string) ($stored['subject'] ?? '')) === self::normalize($shipped['subject'])
           && self::normalize((string) ($stored['content_html'] ?? '')) === self::normalize($shipped['html']);
   }

   private static function normalize(string $text): string {
       $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
       $text = str_replace(array_keys(self::FORMER_WORDING), self::FORMER_WORDING, $text);
       return trim((string) preg_replace('/\s+/u', ' ', $text));
   }

   /**
    * Ajoute une traduction au modèle si la langue n'en a pas encore (idempotent).
    *
    * @param array{subject: string, html: string} $text
    */
   public static function addMissing(int $templatesId, string $language, array $text): void {
       $translation = new NotificationTemplateTranslation();
      if ($templatesId <= 0 || $translation->getFromDBByCrit(['notificationtemplates_id' => $templatesId, 'language' => $language])) {
          return;
      }
       $translation->add([
           'notificationtemplates_id' => $templatesId,
           'language'                 => $language,
           'subject'                  => $text['subject'],
           'content_html'             => $text['html'],
           'content_text'             => NotificationTexts::plainText($text['html']),
       ]);
   }

   /**
    * Sème toutes les traductions d'un nouveau modèle.
    *
    * @param array<string, array{subject: string, html: string}> $texts textes par langue, dont fr_FR et en_GB
    * @param list<string> $languages
    */
   public static function seed(int $templatesId, array $texts, array $languages): void {
      foreach (self::rows($languages) as $language => $source) {
          self::addMissing($templatesId, $language, $texts[$source]);
      }
   }

   /**
    * Montée de version : si la traduction par défaut est encore le texte français livré, le
    * français passe dans ses traductions propres et la traduction par défaut passe en anglais.
    * Un texte modifié par l'organisation n'est pas touché.
    *
    * @param array<string, array{subject: string, html: string}> $texts textes par langue, dont fr_FR et en_GB
    * @return bool vrai si la traduction par défaut a été remplacée
    */
   public static function upgradeDefault(int $templatesId, array $texts): bool {
       $default = new NotificationTemplateTranslation();
      if ($templatesId <= 0 || !$default->getFromDBByCrit(['notificationtemplates_id' => $templatesId, 'language' => ''])) {
          return false;
      }
      if (!self::isShipped($default->fields, $texts['fr_FR'])) {
          return false;
      }
       // Le texte français enregistré est gardé tel quel pour les francophones.
       $french = ['subject' => (string) $default->fields['subject'], 'html' => (string) $default->fields['content_html']];
      foreach (self::FRENCH as $language) {
          self::addMissing($templatesId, $language, $french);
      }
       $english = $texts[self::DEFAULT_SOURCE];
       return $default->update([
           'id'           => $default->getID(),
           'subject'      => $english['subject'],
           'content_html' => $english['html'],
           'content_text' => NotificationTexts::plainText($english['html']),
       ]);
   }
}
