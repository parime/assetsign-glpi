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
use GlpiPlugin\Assetsign\CampaignScope;
use Migration;

/**
 * Issue #636 : reprise du groupe et du profil des campagnes existantes. La vraie table est renommée le temps
 * du test, puis remise en place quoi qu'il arrive.
 */
final class CampaignScopeMigrationTest extends AssetsignTestCase
{
   private const ASIDE = 'glpi_plugin_assetsign_campaigns_phpunit';

   private static function createTableSql(string $table): string {
       global $DB;

       $row = $DB->doQuery('SHOW CREATE TABLE ' . $DB->quoteName($table))->fetch_assoc();
       return (string) $row['Create Table'];
   }

   /** @return array<string, mixed>|null */
   private static function scopeOf(string $name): ?array {
       global $DB;

       $row = $DB->request(['FROM' => Campaign::getTable(), 'WHERE' => ['name' => $name]])->current();
       return json_decode((string) $row[CampaignScope::COLUMN], true);
   }

   public function testFormerGroupAndProfileAreKeptAndTheMigrationCanBeReplayed(): void {
       global $DB;

       $table = Campaign::getTable();
       $this->assertFalse($DB->tableExists(self::ASIDE), 'table ' . self::ASIDE . ' restée d\'un test interrompu : à supprimer');
       // Modifications de schéma interdites dans la transaction du test : rien n'a été écrit avant.
       $DB->commit();
       $migration = new Migration('phpunit');
      try {
          $migration->renameTable($table, self::ASIDE);
          $DB->clearSchemaCache();
          Campaign::install($migration);
          $DB->clearSchemaCache();
          $fresh = self::createTableSql($table);

          // Table d'avant l'issue #636.
          $migration->dropField($table, CampaignScope::COLUMN);
          $migration->addField($table, 'groups_id', 'fkey', ['after' => 'is_recursive']);
          $migration->addField($table, 'profiles_id', 'fkey', ['after' => 'groups_id']);
          $migration->migrationOneTable($table);
          $DB->clearSchemaCache();
          $DB->insert($table, ['name' => 'les deux', 'groups_id' => 12, 'profiles_id' => 4]);
          $DB->insert($table, ['name' => 'groupe', 'groups_id' => 7]);
          $DB->insert($table, ['name' => 'tout le monde']);

          // Reprise interrompue : une campagne déjà convertie, les anciennes colonnes encore là.
          $migration->addField($table, CampaignScope::COLUMN, 'text', ['after' => 'is_recursive']);
          $migration->migrationOneTable($table);
          $DB->clearSchemaCache();
          $done = ['groups' => [7], 'profiles' => [], 'excluded_groups' => [3], 'excluded_profiles' => []];
          $DB->update($table, [CampaignScope::COLUMN => json_encode($done)], ['name' => 'groupe']);

          Campaign::install($migration);
          $DB->clearSchemaCache();
          Campaign::install($migration);
          $DB->clearSchemaCache();

          $this->assertFalse($DB->fieldExists($table, 'groups_id', false));
          $this->assertFalse($DB->fieldExists($table, 'profiles_id', false));
          $none = ['groups' => [], 'profiles' => [], 'excluded_groups' => [], 'excluded_profiles' => []];
          $this->assertSame(['groups' => [12], 'profiles' => [4]] + $none, self::scopeOf('les deux'));
          $this->assertSame($done, self::scopeOf('groupe'), 'Déjà convertie : inchangée.');
          $this->assertSame($none, self::scopeOf('tout le monde'));
          $this->assertSame('', (new DatabaseSchemaIntegrityChecker($DB, false))->getDiff($table, $fresh), 'Même schéma qu\'une installation neuve.');
      } finally {
          $DB->clearSchemaCache();
          $migration->dropTable($table);
          $DB->clearSchemaCache();
          $migration->renameTable(self::ASIDE, $table);
          $DB->clearSchemaCache();
          $DB->beginTransaction();
      }
       $this->assertTrue($DB->tableExists($table), 'Vraie table remise en place.');
   }
}
