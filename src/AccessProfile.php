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

namespace GlpiPlugin\Assetsign;

use CommonDropdown;
use Migration;

/**
 * Issue #268 : profil d'accès (« Zone technique », « Bureaux 2e étage »), ce qu'un badge ouvre. Intitulé
 * de GLPI, proposé tant qu'une entité suit ses badges. Le plugin n'en connaît que le nom : les zones, leur
 * sensibilité et leur revue sont dans GRC Manager.
 */
class AccessProfile extends CommonDropdown
{
   public static function getTypeName($nb = 0): string {
      return _n('Profil d\'accès', 'Profils d\'accès', $nb, 'assetsign');
   }

   public static function getIcon(): string {
      return 'ti ti-key';
   }

   public static function getSectorizedDetails(): array {
      return ['config', CommonDropdown::class, self::class];
   }

   public function post_getEmpty(): void {
      $this->fields['is_recursive'] = 1;
   }

   public function isUsed(): bool {
      return BadgeAccess::countUses($this->getID()) > 0;
   }

   public function cleanDBonPurge(): void {
      BadgeAccess::replaceProfile($this->getID(), (int) ($this->input['_replace_by'] ?? 0));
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
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `is_recursive` (`is_recursive`),
                KEY `name` (`name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
