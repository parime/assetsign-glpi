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

/**
 * Issue #523 : entrée d'AssetSign dans le bandeau principal de l'interface simplifiée, au même
 * niveau que Tickets, Réservations et FAQ, vers « Mon matériel et mes documents ».
 *
 * Le crochet natif des plugins en interface simplifiée (Hooks::HELPDESK_MENU_ENTRY) range toujours
 * l'entrée dans le sous-menu « Plugins », sous le nom technique du plugin (Html::generateHelpMenu(),
 * GLPI 11 et 12). Le seul crochet qui permet une entrée de premier niveau est Hooks::REDEFINE_MENUS :
 * GLPI l'applique au menu de l'interface simplifiée dans Html::helpHeader() (et au menu de
 * l'interface standard dans Html::header(), que l'on ne touche pas).
 *
 * Intitulé : un seul réglage global (contexte plugin:assetsign de la configuration du cœur). Vide,
 * c'est l'intitulé par défaut, traduit dans la langue de chaque personne ; rempli, il s'affiche tel
 * quel. GLPI l'échappe à l'affichage (gabarit layout/parts/menu.html.twig).
 */
final class HelpdeskMenu
{
   /** Clé du menu (et secteur passé à Html::helpHeader() pour surligner l'entrée). */
   public const MENU_KEY = 'assetsign';

   public const CONFIG_KEY = 'helpdesk_menu_label';

   /** Longueur maximale de l'intitulé personnalisé, en caractères. */
   public const MAX_LENGTH = 50;

   public const ICON = 'ti ti-devices';

   public const PAGE = '/plugins/assetsign/front/mysignatures.php';

   public static function getDefaultLabel(): string {
       return __('Mon matériel et mes documents', 'assetsign');
   }

    /** Intitulé personnalisé enregistré ('' : intitulé par défaut). */
   public static function getCustomLabel(): string {
       $values = \Config::getConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::CONFIG_KEY]);
       return self::normalizeLabel((string) ($values[self::CONFIG_KEY] ?? ''));
   }

   public static function getLabel(): string {
       $custom = self::getCustomLabel();
       return $custom !== '' ? $custom : self::getDefaultLabel();
   }

   public static function setCustomLabel(string $label): void {
       \Config::setConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::CONFIG_KEY => self::normalizeLabel($label)]);
   }

    /**
     * Texte d'une ligne : caractères de contrôle retirés, espaces regroupés, coupé à MAX_LENGTH
     * caractères. Le texte n'est pas échappé ici : il l'est à l'affichage, comme tout texte saisi.
     */
   public static function normalizeLabel(string $label): string {
       $label = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $label);
       $label = trim((string) preg_replace('/\s+/u', ' ', $label));
       return trim(mb_substr($label, 0, self::MAX_LENGTH));
   }

    /**
     * Menu de l'interface simplifiée complété par l'entrée d'AssetSign, placée avant « Plugins »
     * (après les entrées natives). Les autres interfaces et les visiteurs non connectés ne sont
     * pas touchés : la page exige seulement d'être connecté (elle ne montre que ses propres
     * documents), l'entrée suit donc la même règle.
     *
     * @param array<string, mixed> $menu
     * @return array<string, mixed>
     */
   public static function redefine(array $menu, string $interface, bool $isLogged, string $label): array {
      if ($interface !== 'helpdesk' || !$isLogged) {
          return $menu;
      }

       // Ancienne entrée du sous-menu « Plugins » (crochet HELPDESK_MENU_ENTRY) : jamais en double.
      if (isset($menu['plugins']['content'][self::MENU_KEY])) {
          unset($menu['plugins']['content'][self::MENU_KEY]);
         if ($menu['plugins']['content'] === []) {
             unset($menu['plugins']);
         }
      }

       $entry = [
           'default' => self::PAGE,
           'title'   => $label,
           'icon'    => self::ICON,
       ];

       $result = [];
       $added = false;
       foreach ($menu as $key => $value) {
          if ($key === 'plugins' && !$added) {
             $result[self::MENU_KEY] = $entry;
             $added = true;
          }
          if ($key !== self::MENU_KEY) {
             $result[$key] = $value;
          }
       }
       if (!$added) {
          $result[self::MENU_KEY] = $entry;
       }
       return $result;
   }

    /**
     * Crochet Hooks::REDEFINE_MENUS, appelé par GLPI pour le menu de chaque page.
     *
     * @param array<string, mixed> $menu
     * @return array<string, mixed>
     */
   public static function redefineForSession(array $menu): array {
       $interface = \Session::getCurrentInterface();
      if ($interface !== 'helpdesk') {
          return $menu;
      }
       return self::redefine($menu, $interface, (int) \Session::getLoginUserID() > 0, self::getLabel());
   }
}
