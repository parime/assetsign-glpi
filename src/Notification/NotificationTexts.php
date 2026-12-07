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

use GlpiPlugin\Assetsign\TwigBlocks;

/**
 * Issue #236 : textes par défaut d'une notification (sujet et corps HTML par langue), lus dans
 * les blocs <evenement>__<langue>_subject / _html de templates/notifications/<gabarit>.html.twig.
 * Aucun HTML écrit en PHP.
 */
final class NotificationTexts
{
   public const LANGUAGES = ['fr_FR', 'en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'];

   /**
    * Version texte d'un corps HTML de notification : une ligne par paragraphe ou élément de liste.
    */
   public static function plainText(string $html): string {
       return strip_tags((string) preg_replace('#</(p|li)\s*>#i', "\n", $html));
   }

   /**
    * @return array<string, array{subject: string, html: string}>
    */
   public static function load(string $template, string $event): array {
       $twig = TwigBlocks::environment()->load('@assetsign/notifications/' . $template . '.html.twig');
       $texts = [];
      foreach (self::LANGUAGES as $lang) {
          $texts[$lang] = [
              'subject' => $twig->renderBlock($event . '__' . $lang . '_subject'),
              'html'    => $twig->renderBlock($event . '__' . $lang . '_html'),
          ];
      }
       return $texts;
   }
}
