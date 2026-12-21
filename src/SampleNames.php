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

use CommonDropdown;
use GlpiPlugin\Assetsign\Pdf\PdfLanguage;
use Plugin;

/**
 * Issue #474 : noms des accessoires et du kit d'exemple crees a l'installation.
 *
 * Une nouvelle installation les cree dans la langue par defaut de GLPI. Une installation
 * existante n'est jamais renommee d'office : renameToDefaultLanguage() est declenchee a la
 * demande depuis la page du plugin, et ne touche que les lignes dont le nom est encore
 * exactement celui livre par le plugin (un nom modifie par l'organisation est conserve).
 */
final class SampleNames
{
    /** Accessoires livres, dans l'ordre de creation (textes source : AGENTS.md, en francais). */
   public const ACCESSORIES = ['Chargeur', 'Station d\'accueil', 'Sacoche', 'Souris', 'Clavier', 'Casque', 'Écran additionnel'];

    /** Kit d'exemple livre et les accessoires qui le composent. */
   public const KIT = 'Kit ordinateur portable standard';
   public const KIT_ACCESSORIES = ['Chargeur', 'Sacoche', 'Souris'];

    /** Langue par defaut de GLPI (Configuration > Generale). */
   public static function defaultLanguage(): string {
       return (string) ($GLOBALS['CFG_GLPI']['language'] ?? 'fr_FR');
   }

    /** Droit de modifier les accessoires ou les kits (intitules de GLPI). */
   public static function canRename(): bool {
       return Accessory::canUpdate() || Kit::canUpdate();
   }

    /**
     * Donnees de l'encadre de la page du plugin : rien a afficher sans droit de modification
     * ou quand aucune ligne n'est a renommer.
     *
     * @return array{count: int, language: string, examples: list<string>}|null
     */
   public static function formData(): ?array {
      if (!self::canRename()) {
          return null;
      }
       $pending = self::pendingRenames();
      if ($pending === []) {
          return null;
      }
       $examples = [];
      foreach (array_slice($pending, 0, 3) as $row) {
          $examples[] = $row['from'] . ' → ' . $row['to'];
      }
       return [
           'count'    => count($pending),
           'language' => (string) \Dropdown::getLanguageName(self::defaultLanguage()),
           'examples' => $examples,
       ];
   }

    /**
     * Traduction de chaque nom livre dans $language, indexee par le nom livre.
     *
     * @return array<string, string>
     */
   public static function translations(string $language): array {
       return PdfLanguage::run($language, static function () use ($language): array {
           // Pendant l'installation, le plugin n'est pas encore actif : ses traductions ne sont
           // pas chargees par Session::loadLanguage().
           Plugin::loadLang('assetsign', $language);
           $names = [];
          foreach (array_merge(self::ACCESSORIES, [self::KIT]) as $source) {
              $names[$source] = self::translate($source);
          }
           return $names;
       });
   }

    /** Appels __() litteraux : extraits dans assetsign.pot par extract-locales. */
   private static function translate(string $source): string {
       return match ($source) {
           'Chargeur'                         => __('Chargeur', 'assetsign'),
           'Station d\'accueil'               => __('Station d\'accueil', 'assetsign'),
           'Sacoche'                          => __('Sacoche', 'assetsign'),
           'Souris'                           => __('Souris', 'assetsign'),
           'Clavier'                          => __('Clavier', 'assetsign'),
           'Casque'                           => __('Casque', 'assetsign'),
           'Écran additionnel'                => __('Écran additionnel', 'assetsign'),
           'Kit ordinateur portable standard' => __('Kit ordinateur portable standard', 'assetsign'),
           default                            => $source,
       };
   }

    /**
     * Lignes encore nommees exactement comme a la livraison, et que la session peut modifier,
     * avec leur nom dans la langue par defaut. Les lignes deja dans cette langue sont ignorees.
     *
     * @return list<array{itemtype: class-string<CommonDropdown>, id: int, from: string, to: string}>
     */
   public static function pendingRenames(): array {
       $names = self::translations(self::defaultLanguage());
       $pending = [];
      foreach ([Accessory::class => self::ACCESSORIES, Kit::class => [self::KIT]] as $itemtype => $sources) {
         foreach ($sources as $source) {
             $target = $names[$source] ?? $source;
            if ($target === $source) {
                continue;
            }
            foreach (self::rowsNamed($itemtype, $source) as $id) {
                $pending[] = ['itemtype' => $itemtype, 'id' => $id, 'from' => $source, 'to' => $target];
            }
         }
      }
       return $pending;
   }

    /**
     * Renomme dans la langue par defaut les lignes listees par pendingRenames().
     *
     * @return int nombre de lignes renommees
     */
   public static function renameToDefaultLanguage(): int {
       $renamed = 0;
      foreach (self::pendingRenames() as $row) {
          $item = new $row['itemtype']();
         if ($item->update(['id' => $row['id'], 'name' => $row['to']])) {
             $renamed++;
         }
      }
       return $renamed;
   }

    /**
     * Identifiants des lignes de $itemtype dont le nom est exactement $name (la collation de la
     * base ignore casse et accents : la comparaison finale se fait en PHP) et que la session
     * a le droit de modifier.
     *
     * @param class-string<CommonDropdown> $itemtype
     * @return list<int>
     */
   private static function rowsNamed(string $itemtype, string $name): array {
       global $DB;

       $ids = [];
       $item = new $itemtype();
      foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $itemtype::getTable(), 'WHERE' => ['name' => $name]]) as $row) {
         if ((string) $row['name'] === $name && $item->can((int) $row['id'], UPDATE)) {
             $ids[] = (int) $row['id'];
         }
      }
       return $ids;
   }
}
