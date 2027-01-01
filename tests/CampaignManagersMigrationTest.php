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

use Glpi\System\Diagnostic\DatabaseSchemaIntegrityChecker;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignManagers;
use GlpiPlugin\Assetsign\CampaignScope;
use Migration;

/**
 * Issue #696 : l'unique responsable d'une campagne est repris dans la liste des responsables. Classe à part :
 * ce test écrit hors transaction, sur des tables mises de côté puis remises.
 */
final class CampaignManagersMigrationTest extends AssetsignTestCase
{
   public function testFormerManagerIsKeptByTheMigration(): void {
       global $DB;

       [$campaigns, $managers] = [Campaign::getTable(), CampaignManagers::TABLE];
       $aside = [$campaigns => $campaigns . '_phpunit', $managers => $managers . '_phpunit'];
      foreach ($aside as $name) {
          $this->assertFalse($DB->tableExists($name), $name . ' : reste d\'un test interrompu, à supprimer');
      }
       // Modifications de schéma interdites dans la transaction du test.
       $DB->commit();
       $migration = new Migration('phpunit');
       $schema = static fn (string $table): string => (string) $DB->doQuery('SHOW CREATE TABLE ' . $DB->quoteName($table))->fetch_assoc()['Create Table'];
      try {
         foreach ($aside as $table => $name) {
             $migration->renameTable($table, $name);
         }
          $DB->clearSchemaCache();
          Campaign::install($migration);
          $DB->clearSchemaCache();
          $fresh = [$campaigns => $schema($campaigns), $managers => $schema($managers)];

          // Avant l'issue #696 : un seul responsable, dans la campagne.
          $migration->dropTable($managers);
          $migration->addField($campaigns, CampaignManagers::INPUT, 'fkey', ['after' => 'users_id']);
          $migration->addKey($campaigns, CampaignManagers::INPUT);
          $migration->migrationOneTable($campaigns);
          $DB->clearSchemaCache();
         foreach ([1 => 12, 2 => 0, 3 => 12] as $id => $usersId) {
             $DB->insert($campaigns, ['id' => $id, 'name' => 'n° ' . $id, CampaignScope::COLUMN => '{}', CampaignManagers::INPUT => $usersId]);
         }
          Campaign::install($migration);
          $DB->clearSchemaCache();
          $this->assertSame([1 => [12], 3 => [12]], CampaignManagers::ofAll([1, 2, 3]));

          // Reprise interrompue avant le retrait de la colonne, puis mise à jour suivante : rien en double.
          $migration->addField($campaigns, CampaignManagers::INPUT, 'fkey', ['after' => 'users_id']);
          $migration->migrationOneTable($campaigns);
          $DB->clearSchemaCache();
          $DB->update($campaigns, [CampaignManagers::INPUT => 12], ['id' => 1]);
          Campaign::install($migration);
          $DB->clearSchemaCache();
          Campaign::install($migration);
          $DB->clearSchemaCache();
          $this->assertSame([1 => [12], 3 => [12]], CampaignManagers::ofAll([1, 2, 3]));
          $this->assertFalse($DB->fieldExists($campaigns, CampaignManagers::INPUT, false));
         foreach ($fresh as $table => $sql) {
             $this->assertSame('', (new DatabaseSchemaIntegrityChecker($DB, false))->getDiff($table, $sql), 'Même schéma qu\'une installation neuve.');
         }
      } finally {
         foreach ($aside as $table => $name) {
            if ($DB->tableExists($name, false)) {
                $migration->dropTable($table);
                $DB->clearSchemaCache();
                $migration->renameTable($name, $table);
                $DB->clearSchemaCache();
            }
         }
          $DB->beginTransaction();
      }
       $this->assertTrue($DB->tableExists($managers) && $DB->tableExists($campaigns), 'Vraies tables remises en place.');
   }
}
