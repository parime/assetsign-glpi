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

use GlpiPlugin\Assetsign\Maintenance;
use GlpiPlugin\Assetsign\MaintenanceChecklistItem;

/**
 * Issue #451 : points de contrôle proposés à l'installation traduits à l'affichage, points créés
 * par un administrateur rendus tels quels, tri sur le libellé affiché.
 */
class MaintenanceChecklistTranslationTest extends AssetsignTestCase
{
    use ForcesEnglishLanguage;

    public function testDefaultItemsAreTranslated(): void
    {
        $this->assertSame('BIOS update', MaintenanceChecklistItem::displayName('Mise à jour du BIOS'));
        $this->assertSame('Physical cleaning', MaintenanceChecklistItem::displayName('Nettoyage physique'));
        $this->assertCount(11, MaintenanceChecklistItem::getDefaultLabels());
    }

    public function testCustomItemIsLeftUnchanged(): void
    {
        $this->assertSame('PHPUnit point maison', MaintenanceChecklistItem::displayName('PHPUnit point maison'));
    }

    public function testActiveItemsAreShownTranslatedAndSortedByLabel(): void
    {
        $id = (int) (new MaintenanceChecklistItem())->add([
            'entities_id'     => 0,
            'is_recursive'    => 1,
            'name'            => 'Nettoyage physique',
            'is_active'       => 1,
            'type'            => MaintenanceChecklistItem::TYPE_CHECKBOX,
            'checklist_usage' => MaintenanceChecklistItem::USAGE_MAINTENANCE,
        ]);
        $items = Maintenance::getActiveChecklistItems();

        $this->assertSame('Physical cleaning', $items[$id]['name']);
        $names = array_column($items, 'name');
        $sorted = $names;
        usort($sorted, 'strnatcasecmp');
        $this->assertSame($sorted, $names);
    }
}
