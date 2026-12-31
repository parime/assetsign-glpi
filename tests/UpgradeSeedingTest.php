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

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\ChecklistItem;
use GlpiPlugin\Assetsign\Compat\Http;
use GlpiPlugin\Assetsign\CustodyCase;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\EquipmentProfile;
use GlpiPlugin\Assetsign\Kit;
use GlpiPlugin\Assetsign\Maintenance;
use GlpiPlugin\Assetsign\MaintenanceChecklistItem;
use GlpiPlugin\Assetsign\Movement;
use GlpiPlugin\Assetsign\Template;

/**
 * Mise à jour du plugin sur une base existante (tables déjà présentes, aucune modification de
 * structure) : relancer l'installation ne duplique rien, et sème ce qui manque (gabarits des
 * types ajoutés après coup, points de préparation de poste, préférences d'affichage).
 * Aucune instruction de structure n'est exécutée : tout reste dans la transaction du test.
 */
class UpgradeSeedingTest extends AssetsignTestCase
{
    public function testReinstallingOnAnUpToDateDatabaseDuplicatesNothing(): void
    {
        $tables = [
            Template::getTable(), ChecklistItem::getTable(), MaintenanceChecklistItem::getTable(), Kit::getTable(),
            Movement::getTable(), Departure::getTable(), Campaign::getTable(), Maintenance::getTable(), CustodyCase::getTable(),
            'glpi_displaypreferences',
        ];
        $before = array_map(static fn (string $table): int => countElementsInTable($table), array_combine($tables, $tables));

        $this->reinstall();

        $after = array_map(static fn (string $table): int => countElementsInTable($table), array_combine($tables, $tables));
        $this->assertSame($before, $after);
    }

    public function testMissingDefaultTemplatesOfLaterTypesAreSeeded(): void
    {
        global $DB;
        $DB->delete(Template::getTable(), ['type' => [Assetsign::TYPE_DON, Assetsign::TYPE_VENTE]]);

        $this->reinstall();

        foreach ([Assetsign::TYPE_DON, Assetsign::TYPE_VENTE] as $type) {
            $template = Template::getDefaultFor($type, 0);
            $this->assertNotNull($template, "Le gabarit par défaut du type $type est recréé.");
            $this->assertSame(1, (int) $template->fields['is_default']);
            $this->assertNotSame('', (string) $template->fields['content'], 'Le gabarit semé reprend le texte par défaut du type.');
        }
        $this->assertSame(1, countElementsInTable(Template::getTable(), ['type' => Assetsign::TYPE_DON]));
    }

    public function testTemplatesOfTheRetiredExchangeTypeAreDeactivatedNotDeleted(): void
    {
        global $DB;
        $DB->insert(Template::getTable(), [
            'entities_id' => 0,
            'name'        => 'PHPUnit ancien gabarit echange',
            'type'        => 2,
            'is_active'   => 1,
        ]);
        $id = (int) $DB->insertId();

        $this->reinstall();

        $template = new Template();
        $this->assertTrue($template->getFromDB($id), "L'historique est conservé.");
        $this->assertSame(0, (int) $template->fields['is_active']);
    }

    public function testPreparationChecklistIsSeededOnceAsMandatory(): void
    {
        global $DB;
        $table = MaintenanceChecklistItem::getTable();
        $DB->delete($table, ['checklist_usage' => MaintenanceChecklistItem::USAGE_PREPARATION]);

        $this->reinstall();
        $seeded = countElementsInTable($table, ['checklist_usage' => MaintenanceChecklistItem::USAGE_PREPARATION]);
        $this->reinstall();

        $this->assertSame(5, $seeded);
        $this->assertSame(5, countElementsInTable($table, ['checklist_usage' => MaintenanceChecklistItem::USAGE_PREPARATION, 'is_mandatory' => 1]));
    }

    public function testDefaultListColumnsAreSeededWhenMissing(): void
    {
        global $DB;
        $DB->delete('glpi_displaypreferences', ['itemtype' => [Template::class, Maintenance::class]]);

        $this->reinstall();

        $this->assertSame([1, 2, 3, 4, 80, 86], $this->columns(Template::class));
        $this->assertSame([2, 3, 4, 5], $this->columns(Maintenance::class));
    }

    /** Issue #607 : ajoutées une fois aux listes déjà réglées, jamais remises après un retrait. */
    public function testEntityColumnsAreAddedOnceToExistingLists(): void
    {
        global $DB;
        $where = ['itemtype' => Template::class, 'num' => [80, 86]];
        $DB->delete('glpi_displaypreferences', $where);
        $DB->insert('glpi_displaypreferences', [
            'itemtype' => Template::class, 'num' => 3, 'rank' => 1, 'users_id' => 2, 'interface' => 'central',
        ]);
        \Config::setConfigurationValues(Http::CONFIG_CONTEXT, [Template::ENTITY_COLUMNS_KEY => '']);

        $this->reinstall();

        $this->assertSame([1, 2, 3, 4, 80, 86], $this->columns(Template::class));
        $this->assertSame(2, countElementsInTable('glpi_displaypreferences', $where + ['users_id' => 2]));

        $DB->delete('glpi_displaypreferences', $where);
        $this->reinstall();
        $this->assertSame([1, 2, 3, 4], $this->columns(Template::class), 'une colonne retirée reste retirée');
    }

    /** Issue #647 : liste des profils de dotation, colonnes ajoutées une fois, jamais remises après un retrait. */
    public function testEquipmentProfileColumnsAreAddedOnce(): void
    {
        global $DB;
        $where = ['itemtype' => EquipmentProfile::class];
        $DB->delete('glpi_displaypreferences', $where);
        $DB->insert('glpi_displaypreferences', $where + ['num' => 16, 'rank' => 1, 'users_id' => 2, 'interface' => 'central']);
        \Config::setConfigurationValues(Http::CONFIG_CONTEXT, [EquipmentProfile::COLUMNS_KEY => '']);

        $this->reinstall();

        $this->assertSame(3, countElementsInTable('glpi_displaypreferences', $where + ['users_id' => 0]));
        $this->assertSame(4, countElementsInTable('glpi_displaypreferences', $where + ['users_id' => 2]));

        $DB->delete('glpi_displaypreferences', $where + ['num' => 613]);
        $this->reinstall();
        $this->assertSame(0, countElementsInTable('glpi_displaypreferences', $where + ['num' => 613]), 'une colonne retirée reste retirée');
    }

    /** Issue #607 : un gabarit de la racine sert à toutes les entités, la colonne le dit après la mise à jour. */
    public function testRootTemplatesAreMarkedRecursive(): void
    {
        global $DB;
        $DB->update(Template::getTable(), ['is_recursive' => 0], ['entities_id' => 0]);

        $this->reinstall();

        $this->assertSame(0, countElementsInTable(Template::getTable(), ['entities_id' => 0, 'is_recursive' => 0]));
    }

    private function reinstall(): void
    {
        $migration = new \Migration(PLUGIN_ASSETSIGN_VERSION);
        ob_start();
        try {
            Template::install($migration);
            Kit::install($migration);
            ChecklistItem::install($migration);
            Departure::install($migration);
            Campaign::install($migration);
            MaintenanceChecklistItem::install($migration);
            Maintenance::install($migration);
            Movement::install($migration);
            CustodyCase::install($migration);
            EquipmentProfile::install($migration);
        } finally {
            ob_end_clean();
        }
    }

    /** @return list<int> */
    private function columns(string $itemtype): array
    {
        global $DB;
        $columns = [];
        foreach ($DB->request(['FROM' => 'glpi_displaypreferences', 'WHERE' => ['itemtype' => $itemtype, 'users_id' => 0], 'ORDER' => 'rank']) as $row) {
            $columns[] = (int) $row['num'];
        }
        return $columns;
    }
}
