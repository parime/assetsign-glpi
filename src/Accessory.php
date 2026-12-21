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
use Migration;

/**
 * Catalogue des accessoires pouvant accompagner une remise
 * (chargeur, sacoche, station d'accueil, ecran, clavier, souris, casque...).
 * Dropdown standard GLPI : profite gratuitement du CRUD, de la recherche et
 * des droits generiques des listes deroulantes.
 */
class Accessory extends CommonDropdown
{
   public static function getTypeName($nb = 0): string {
       return _n('Accessoire d\'attribution', 'Accessoires d\'attribution', $nb, 'assetsign');
   }

    /**
     * Issue #330 : intitulé natif, rangé dans Configuration > Intitulés (secteur 'config', comme
     * tout CommonDropdown) et non plus dans le menu Outils du plugin.
     */
   public static function getSectorizedDetails(): array {
       return ['config', \CommonDropdown::class, self::class];
   }

   public static function install(Migration $migration): void {
       global $DB;
       $table = self::getTable();

      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_recursive` tinyint NOT NULL DEFAULT 0,
                `name` varchar(255) NOT NULL DEFAULT '',
                `comment` text,
                `is_active` tinyint NOT NULL DEFAULT 1,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_recursive` (`is_recursive`),
                KEY `name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

          // Issue #474 : exemples crees dans la langue par defaut de GLPI.
          $names = SampleNames::translations(SampleNames::defaultLanguage());
         foreach (SampleNames::ACCESSORIES as $source) {
            $DB->insert($table, [
              'entities_id'   => 0,
              'is_recursive'  => 1,
              'name'          => $names[$source] ?? $source,
              'is_active'     => 1,
              'date_creation' => date('Y-m-d H:i:s'),
            ]);
         }
      }
   }
}
