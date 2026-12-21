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

use GlpiPlugin\Assetsign\CarbonPlugin;
use Plugin;

/**
 * Issue #228 : lecture des impacts du plugin Carbon. La CI n'installe pas Carbon : il est marqué
 * actif en mémoire le temps du test, et ses trois tables réduites aux colonnes que CarbonPlugin
 * lit. Les tables sont créées avant la transaction du test (une instruction de structure la
 * validerait) et supprimées après son annulation. Données fictives : grammes de CO2 eq, kWh.
 */
class CarbonPluginTest extends AssetsignTestCase
{
    private const TABLES = [
        CarbonPlugin::EMBODIED_TABLE  => '`itemtype` varchar(100) NOT NULL, `items_id` int unsigned NOT NULL, `gwp` double DEFAULT NULL',
        CarbonPlugin::USAGE_TABLE     => '`itemtype` varchar(100) NOT NULL, `items_id` int unsigned NOT NULL, `gwp` double DEFAULT NULL',
        CarbonPlugin::EMISSIONS_TABLE => '`itemtype` varchar(100) NOT NULL, `items_id` int unsigned NOT NULL, `date` timestamp NULL DEFAULT NULL, '
            . '`energy_per_day` double DEFAULT NULL, `emission_per_day` double DEFAULT NULL',
    ];

    /** @var list<string> */
    private array $createdTables = [];

    private bool $pluginStubbed = false;

    private bool $transactionStarted = false;

    protected function setUp(): void
    {
        global $DB;

        foreach (self::TABLES as $table => $columns) {
            if ($DB->tableExists($table, false)) {
                $this->markTestSkipped($table . ' existe déjà sur cette instance : table réelle de Carbon, non touchée.');
            }
            $DB->doQuery("CREATE TABLE `{$table}` (`id` int unsigned NOT NULL AUTO_INCREMENT, {$columns}, PRIMARY KEY (`id`)) ENGINE=InnoDB");
            $this->createdTables[] = $table;
        }
        if (!Plugin::isPluginActive(CarbonPlugin::PLUGIN_KEY)) {
            $this->setActivePlugins([...$this->activePlugins(), CarbonPlugin::PLUGIN_KEY]);
            $this->pluginStubbed = true;
        }

        parent::setUp();
        $this->transactionStarted = true;
    }

    protected function tearDown(): void
    {
        global $DB;

        if ($this->transactionStarted) {
            parent::tearDown();
            $this->transactionStarted = false;
        }

        foreach (array_reverse($this->createdTables) as $table) {
            $DB->doQuery("DROP TABLE IF EXISTS `{$table}`");
        }
        $cache = new \ReflectionProperty(\DBmysql::class, 'table_cache');
        $cache->setValue($DB, array_values(array_diff((array) $cache->getValue($DB), $this->createdTables)));
        $this->createdTables = [];
        if ($this->pluginStubbed) {
            $this->setActivePlugins(array_values(array_diff($this->activePlugins(), [CarbonPlugin::PLUGIN_KEY])));
            $this->pluginStubbed = false;
        }
    }

    public function testCarbonIsAvailableOnlyWhenActive(): void
    {
        $this->assertTrue(CarbonPlugin::isAvailable());

        $this->setActivePlugins(array_values(array_diff($this->activePlugins(), [CarbonPlugin::PLUGIN_KEY])));
        try {
            $this->assertFalse(CarbonPlugin::isAvailable(), 'Plugin désactivé : ses tables ne sont plus lues.');
            $this->assertNull(CarbonPlugin::forItem('Computer', 1));
            $this->assertSame([], CarbonPlugin::embodiedFootprints('Computer', [1]));
        } finally {
            $this->setActivePlugins([...$this->activePlugins(), CarbonPlugin::PLUGIN_KEY]);
        }
    }

    public function testEmbodiedFootprintsAreConvertedToKgAndZeroIsIgnored(): void
    {
        global $DB;

        $DB->insert(CarbonPlugin::EMBODIED_TABLE, ['itemtype' => 'Computer', 'items_id' => 101, 'gwp' => 250400]);
        $DB->insert(CarbonPlugin::EMBODIED_TABLE, ['itemtype' => 'Computer', 'items_id' => 102, 'gwp' => 0]);
        $DB->insert(CarbonPlugin::EMBODIED_TABLE, ['itemtype' => 'Monitor', 'items_id' => 101, 'gwp' => 90000]);

        $this->assertSame([101 => 250.4], CarbonPlugin::embodiedFootprints('Computer', [101, 102, 103]));
        $this->assertSame([], CarbonPlugin::embodiedFootprints('Computer', []), 'Aucun matériel : aucune requête.');
    }

    public function testItemImpactsSumTheLastYearOfDailyEmissions(): void
    {
        global $DB;

        $DB->insert(CarbonPlugin::EMBODIED_TABLE, ['itemtype' => 'Computer', 'items_id' => 201, 'gwp' => 300000]);
        $DB->insert(CarbonPlugin::USAGE_TABLE, ['itemtype' => 'Computer', 'items_id' => 201, 'gwp' => 45500]);
        foreach ([[10, 0.5, 120.0], [20, 0.25, 60.0], [30, 0.75, 180.0]] as [$daysAgo, $energy, $emission]) {
            $DB->insert(CarbonPlugin::EMISSIONS_TABLE, [
                'itemtype'         => 'Computer',
                'items_id'         => 201,
                'date'             => date('Y-m-d H:i:s', strtotime('-' . $daysAgo . ' days')),
                'energy_per_day'   => $energy,
                'emission_per_day' => $emission,
            ]);
        }
        $DB->insert(CarbonPlugin::EMISSIONS_TABLE, [
            'itemtype'         => 'Computer',
            'items_id'         => 201,
            'date'             => date('Y-m-d H:i:s', strtotime('-400 days')),
            'energy_per_day'   => 99.0,
            'emission_per_day' => 99000.0,
        ]);

        $this->assertSame([
            'embodied_kg'  => 300.0,
            'usage_kg'     => 45.5,
            'energy_kwh'   => 1.5,
            'emissions_kg' => 0.36,
            'days'         => 3,
            'kwh_per_day'  => 0.5,
        ], CarbonPlugin::forItem('Computer', 201), 'Le jour vieux de plus d\'un an est exclu.');
    }

    public function testItemWithOnlyAManufacturingFootprintHasNoDailyFigures(): void
    {
        global $DB;

        $DB->insert(CarbonPlugin::EMBODIED_TABLE, ['itemtype' => 'Computer', 'items_id' => 301, 'gwp' => 120000]);

        $impacts = CarbonPlugin::forItem('Computer', 301);
        $this->assertNotNull($impacts);
        $this->assertSame(120.0, $impacts['embodied_kg']);
        $this->assertNull($impacts['usage_kg']);
        $this->assertNull($impacts['energy_kwh']);
        $this->assertSame(0, $impacts['days']);
        $this->assertNull($impacts['kwh_per_day']);
    }

    public function testItemThatCarbonNeverComputedGivesNothing(): void
    {
        $this->assertNull(CarbonPlugin::forItem('Computer', 999));
    }

    /** @return list<string> */
    private function activePlugins(): array
    {
        $property = new \ReflectionProperty(Plugin::class, 'activated_plugins');
        return array_values((array) $property->getValue());
    }

    /** @param list<string> $plugins */
    private function setActivePlugins(array $plugins): void
    {
        $property = new \ReflectionProperty(Plugin::class, 'activated_plugins');
        $property->setValue(null, $plugins);
    }
}
