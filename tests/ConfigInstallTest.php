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

use GlpiPlugin\Assetsign\Config;
use Glpi\System\Diagnostic\DatabaseSchemaIntegrityChecker;
use Migration;

/**
 * Installation et mises à jour de la table de configuration : une installation neuve sème la
 * configuration de l'entité racine, et une base restée au tout premier schéma retrouve, après
 * mise à jour, exactement les colonnes d'une installation neuve, sans perdre ses réglages.
 *
 * Les modifications de schéma valident implicitement la transaction du test : la vraie table est
 * mise de côté (renommée) pendant le test, puis remise en place quoi qu'il arrive.
 */
final class ConfigInstallTest extends AssetsignTestCase
{
   private const ASIDE = 'glpi_plugin_assetsign_configs_phpunit';

   /** Colonnes de la première version : toutes les autres sont ajoutées par les migrations. */
   private const FIRST_SCHEMA = [
       'id', 'entities_id', 'is_recursive', 'sender_name', 'sender_email', 'logo_documents_id',
       'default_provider', 'provider_config', 'reminder_delays', 'max_reminders', 'link_validity_days',
       'signature_required', 'sign_on_assignment', 'sign_on_reassignment', 'sign_on_return',
       'managed_itemtypes', 'date_creation', 'date_mod',
   ];

   /**
    * Exécute $scenario avec la vraie table de configuration mise de côté.
    *
    * @param callable(Migration, array<string, array<string, mixed>>): void $scenario reçoit les colonnes de la vraie table
    */
   private function withRealTableAside(callable $scenario): void {
       global $DB;

       $table = Config::getTable();
       $this->assertFalse($DB->tableExists(self::ASIDE), 'table ' . self::ASIDE . ' restée d\'un test interrompu : à supprimer');
       $columns = $DB->listFields($table, false);
       $DB->commit();
       $migration = new Migration('phpunit');
       try {
           $migration->renameTable($table, self::ASIDE);
           // Cache des tables et colonnes de GLPI : périmé après chaque modification de schéma.
           $DB->clearSchemaCache();
           $scenario($migration, $columns);
       } finally {
           $DB->clearSchemaCache();
           $migration->dropTable($table);
           $DB->clearSchemaCache();
           $migration->renameTable(self::ASIDE, $table);
           $DB->clearSchemaCache();
           $DB->beginTransaction();
           $this->assertTrue($DB->tableExists($table), 'vraie table remise en place');
       }
   }

   /**
    * @param array<string, array<string, mixed>> $columns
    * @return array<string, string> nom => type, nullabilité et valeur par défaut
    */
   private static function describe(array $columns): array {
       $described = [];
       foreach ($columns as $name => $info) {
           // Type exact (signe des entiers, longueur des chaînes) : issue #449.
           $described[$name] = strtolower((string) $info['Type']) . ' ' . $info['Null'] . ' ' . var_export($info['Default'], true);
       }
       ksort($described);
       return $described;
   }

   /** Requête de création de la table telle qu'elle existe, pour le contrôle d'intégrité de GLPI. */
   private static function createTableSql(string $table): string {
       global $DB;

       $row = $DB->doQuery('SHOW CREATE TABLE ' . $DB->quoteName($table))->fetch_assoc();
       return (string) $row['Create Table'];
   }

   public function testWithoutTableTheDefaultsAreUsedAndAFreshInstallSeedsTheRootEntity(): void {
       global $DB;

       $this->withRealTableAside(function (Migration $migration, array $columns) use ($DB): void {
           $table = Config::getTable();

           // Plugin pas encore installé : réglages par défaut en mémoire, pour l'entité demandée.
           $config = Config::getForEntity(42);
           $this->assertSame(42, $config->fields['entities_id']);
           $this->assertSame(30, (int) $config->fields['link_validity_days']);
           $this->assertNotEmpty($config->fields['managed_itemtypes']);

           Config::install($migration);
           $DB->clearSchemaCache();

           $this->assertSame(self::describe($columns), self::describe($DB->listFields($table, false)));
           $rows = iterator_to_array($DB->request(['FROM' => $table]), false);
           $this->assertCount(1, $rows, 'une seule ligne : celle de l\'entité racine');
           $this->assertSame(0, (int) $rows[0]['entities_id']);
           $this->assertSame(1, (int) $rows[0]['is_recursive'], 'héritée par toutes les entités');
           $this->assertSame(1, (int) $rows[0]['signature_required']);
           $this->assertSame($config->fields['managed_itemtypes'], $rows[0]['managed_itemtypes'], 'mêmes types gérés que les valeurs par défaut');
           $this->assertSame($config->fields['handover_states'], $rows[0]['handover_states']);

           Config::install($migration);
           $this->assertSame(1, countElementsInTable($table), 'réinstallation sans doublon');
       });
   }

   public function testFirstSchemaIsUpgradedToTheFreshInstallSchemaWithoutLosingSettings(): void {
       global $DB;

       $this->withRealTableAside(function (Migration $migration) use ($DB): void {
           $table = Config::getTable();
           Config::install($migration);
           $DB->clearSchemaCache();
           $fresh_sql = self::createTableSql($table);
           $fresh_columns = $DB->listFields($table, false);
           $DB->update($table, ['sender_name' => 'PHPUnit Service informatique', 'link_validity_days' => 12], ['entities_id' => 0]);

           // Retour au schéma de la première version, avec la colonne retirée depuis.
           foreach (array_keys($DB->listFields($table, false)) as $column) {
               if (!in_array($column, self::FIRST_SCHEMA, true)) {
                   $migration->dropField($table, $column);
               }
           }
           $migration->addField($table, 'default_plugin_assetsign_templates_id', 'fkey');
           $migration->migrationOneTable($table);
           $DB->clearSchemaCache();
           $this->assertFalse($DB->fieldExists($table, 'wipe_requirement', false));

           Config::install($migration);
           Config::install($migration);

           $this->assertSame(
               self::describe($fresh_columns),
               self::describe($DB->listFields($table, false)),
               'après mise à jour, mêmes colonnes (type, valeur par défaut) qu\'une installation neuve'
           );
           // Contrôle d'intégrité de GLPI (ordre des colonnes ignoré, comme glpi:database:check_schema_integrity).
           $checker = new DatabaseSchemaIntegrityChecker($DB, false);
           $this->assertSame('', $checker->getDiff($table, $fresh_sql), 'schéma identique à l\'installation neuve');
           $row = $DB->request(['FROM' => $table, 'WHERE' => ['entities_id' => 0]])->current();
           $this->assertSame('PHPUnit Service informatique', $row['sender_name'], 'réglage existant conservé');
           $this->assertSame(12, (int) $row['link_validity_days']);
           $this->assertSame(1, (int) $row['confirm_before_sending'], 'nouveau réglage : valeur par défaut documentée');
           $this->assertSame('[3,4]', $row['wipe_required_types']);
           $this->assertSame(-1, (int) $row['handed_items_state']);
       });
   }

   public function testColumnsWithOldMigrationTypesAreAlignedWithoutLosingValues(): void {
       global $DB;

       $this->withRealTableAside(function (Migration $migration) use ($DB): void {
           $table = Config::getTable();
           Config::install($migration);
           $DB->clearSchemaCache();
           $fresh_sql = self::createTableSql($table);

           // Types d'avant l'issue #449 : `int` signé et `varchar(255)`.
           $migration->changeField($table, 'passport_retention_years', 'passport_retention_years', 'integer', ['value' => 3]);
           $migration->changeField($table, 'health_weight_age', 'health_weight_age', 'integer', ['value' => 30]);
           $migration->changeField($table, 'health_score_good_color', 'health_score_good_color', 'string', ['value' => '#2fb344']);
           $migration->changeField($table, 'health_score_warning_color', 'health_score_warning_color', 'string', ['value' => '#f76707']);
           $migration->migrationOneTable($table);
           $DB->clearSchemaCache();
           $DB->update($table, [
               'passport_retention_years'   => -1,
               'health_weight_age'          => 45,
               'health_score_good_color'    => 'couleur-trop-longue',
               'health_score_warning_color' => '#123456',
           ], ['entities_id' => 0]);
           $checker = new DatabaseSchemaIntegrityChecker($DB, false);
           $this->assertNotSame('', $checker->getDiff($table, $fresh_sql), 'schéma d\'avant l\'alignement');

           Config::install($migration);
           $DB->clearSchemaCache();
           Config::install($migration);
           $DB->clearSchemaCache();

           $this->assertSame('', $checker->getDiff($table, $fresh_sql), 'types alignés sur l\'installation neuve');
           $row = $DB->request(['FROM' => $table, 'WHERE' => ['entities_id' => 0]])->current();
           $this->assertSame(45, (int) $row['health_weight_age'], 'valeur valide conservée');
           $this->assertSame('#123456', $row['health_score_warning_color'], 'couleur valide conservée');
           $this->assertSame(3, (int) $row['passport_retention_years'], 'valeur négative : valeur par défaut');
           $this->assertSame('#2fb344', $row['health_score_good_color'], 'couleur invalide : valeur par défaut');
       });
   }
}
