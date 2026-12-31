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

use GlpiPlugin\Assetsign\Accessory;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\ChecklistItem;
use GlpiPlugin\Assetsign\Kit;
use GlpiPlugin\Assetsign\MaintenanceChecklistItem;
use GlpiPlugin\Assetsign\Template;

/**
 * Catalogues réglés dans la page du plugin : gabarits, points de contrôle qualité et de
 * maintenance, kits. Champs propres du formulaire et encodage des listes avant écriture.
 */
class CatalogueFieldsTest extends AssetsignTestCase
{
    public function testTemplateTypeColumnShowsTheMovementTypeLabel(): void
    {
        $label = Template::getSpecificValueToDisplay('type', Assetsign::TYPE_DON);

        $this->assertSame(Assetsign::getTypes()[Assetsign::TYPE_DON], $label);
        $this->assertNotSame($label, Template::getSpecificValueToDisplay('type', ['type' => Assetsign::TYPE_HANDOVER]));
    }

    public function testChecklistItemMovementTypesAreStoredAsJsonOnUpdate(): void
    {
        $item = new ChecklistItem();
        $id = (int) $item->add([
            'entities_id'    => 0,
            'name'           => 'PHPUnit point qualite',
            'is_active'      => 1,
            'movement_types' => [Assetsign::TYPE_HANDOVER],
        ]);
        $this->assertGreaterThan(0, $id);

        $item->update(['id' => $id, 'movement_types' => [(string) Assetsign::TYPE_RETURN, (string) Assetsign::TYPE_DON]]);

        $item->getFromDB($id);
        $this->assertSame([Assetsign::TYPE_RETURN, Assetsign::TYPE_DON], json_decode((string) $item->fields['movement_types'], true));
        $this->assertSame([Assetsign::TYPE_RETURN, Assetsign::TYPE_DON], $item->getMovementTypes());
    }

    public function testChecklistItemUpdateWithoutMovementTypesKeepsThem(): void
    {
        $item = new ChecklistItem();
        $id = (int) $item->add(['entities_id' => 0, 'name' => 'PHPUnit point conserve', 'movement_types' => [Assetsign::TYPE_VENTE]]);

        $item->update(['id' => $id, 'name' => 'PHPUnit point renomme']);

        $item->getFromDB($id);
        $this->assertSame([Assetsign::TYPE_VENTE], $item->getMovementTypes());
    }

    public function testChecklistItemSpecificFieldsRenderTheirInputs(): void
    {
        $item = new ChecklistItem();
        $id = (int) $item->add(['entities_id' => 0, 'name' => 'PHPUnit point champs', 'movement_types' => [Assetsign::TYPE_DON]]);
        $item->getFromDB($id);

        $this->assertMatchesRegularExpression('/name=[\'"]type[\'"]/', $this->capture(fn () => $item->displaySpecificTypeField($id, ['type' => 'assetsign_checklistitem_type'])));
        $this->assertStringContainsString('name="options"', $this->capture(fn () => $item->displaySpecificTypeField($id, ['type' => 'assetsign_checklistitem_options'])));
        $movementTypes = $this->capture(fn () => $item->displaySpecificTypeField($id, ['type' => 'assetsign_checklistitem_movement_types']));
        $this->assertStringContainsString('name="movement_types[]"', $movementTypes);
        $this->assertMatchesRegularExpression('/value="' . Assetsign::TYPE_DON . '"[^>]*checked/', $movementTypes, 'Le type déjà choisi reste coché.');
        $this->assertSame('', $this->capture(fn () => $item->displaySpecificTypeField($id, ['type' => 'inconnu'])));
        $this->assertCount(3, ChecklistItem::getInputTypeLabels());
    }

    public function testMaintenanceChecklistItemSpecificFieldsRenderTheirInputs(): void
    {
        $item = new MaintenanceChecklistItem();
        $id = (int) $item->add([
            'entities_id'     => 0,
            'name'            => 'PHPUnit point maintenance',
            'type'            => MaintenanceChecklistItem::TYPE_SELECT,
            'checklist_usage' => MaintenanceChecklistItem::USAGE_BOTH,
            'options'         => "Bon\nMauvais",
        ]);
        $item->getFromDB($id);

        $type = $this->capture(fn () => $item->displaySpecificTypeField($id, ['type' => 'assetsign_checklist_type']));
        $usage = $this->capture(fn () => $item->displaySpecificTypeField($id, ['type' => 'assetsign_checklist_usage']));
        $options = $this->capture(fn () => $item->displaySpecificTypeField($id, ['type' => 'assetsign_checklist_options']));

        $this->assertMatchesRegularExpression('/value=[\'"]' . MaintenanceChecklistItem::TYPE_SELECT . '[\'"] selected/', $type, 'Le type enregistré est présélectionné.');
        $this->assertMatchesRegularExpression('/name=[\'"]checklist_usage[\'"]/', $usage);
        $this->assertMatchesRegularExpression('/value=[\'"]' . MaintenanceChecklistItem::USAGE_BOTH . '[\'"] selected/', $usage);
        $this->assertStringContainsString('name="options"', $options);
        $this->assertStringContainsString('Mauvais', $options, 'Les choix déjà saisis sont proposés.');
        $this->assertSame(
            [MaintenanceChecklistItem::USAGE_MAINTENANCE, MaintenanceChecklistItem::USAGE_PREPARATION, MaintenanceChecklistItem::USAGE_BOTH],
            array_keys(MaintenanceChecklistItem::getUsageLabels())
        );
        $this->assertCount(3, MaintenanceChecklistItem::getInputTypeLabels());
    }

    public function testKitUpdateEncodesItemLinesAndAccessories(): void
    {
        $accessory = new Accessory();
        $accessoryId = (int) $accessory->add(['entities_id' => 0, 'name' => 'PHPUnit Chargeur kit', 'is_active' => 1]);
        $kit = new Kit();
        $kitId = (int) $kit->add(['entities_id' => 0, 'name' => 'PHPUnit Kit encodage', 'is_active' => 1]);

        $kit->update([
            'id'             => $kitId,
            'item_lines'     => ['Monitor' => '2', 'Peripheral' => '0', 'Phone' => '50'],
            'accessories_id' => [(string) $accessoryId, (string) $accessoryId],
        ]);

        $kit->getFromDB($kitId);
        $this->assertSame(['Monitor' => 2, 'Phone' => 20], json_decode((string) $kit->fields['item_lines'], true), 'Quantités nulles retirées, plafond de 20.');
        $this->assertSame([$accessoryId], $kit->getExpectedAccessoryIds(), 'Un accessoire coché deux fois ne compte qu\'une fois.');
    }

    public function testKitWithUnreadableItemLinesExpectsNothing(): void
    {
        $kit = new Kit();
        $kit->fields = ['item_lines' => 'pas du json'];

        $this->assertSame([], $kit->getExpectedItemLines());
    }

    public function testKitSpecificFieldsShowTheExpectedLinesAndAccessories(): void
    {
        $accessory = new Accessory();
        $accessoryId = (int) $accessory->add(['entities_id' => 0, 'is_recursive' => 1, 'name' => 'PHPUnit Sacoche kit', 'is_active' => 1]);
        $kit = new Kit();
        $kitId = (int) $kit->add([
            'entities_id'    => 0,
            'name'           => 'PHPUnit Kit champs',
            'is_active'      => 1,
            'item_lines'     => ['Monitor' => 1],
            'accessories_id' => [$accessoryId],
        ]);
        $kit->getFromDB($kitId);

        $lines = $this->capture(fn () => $kit->displaySpecificTypeField($kitId, ['type' => 'assetsign_kit_item_lines']));
        $accessories = $this->capture(fn () => $kit->displaySpecificTypeField($kitId, ['type' => 'assetsign_kit_accessories']));

        $this->assertMatchesRegularExpression('/name="item_lines\[Monitor\]"[^>]*value="1"/', $lines);
        $this->assertStringContainsString('PHPUnit Sacoche kit', $accessories);
        $this->assertMatchesRegularExpression('/value=["\']' . $accessoryId . '["\'][^>]*selected/', $accessories, 'L\'accessoire du kit reste choisi.');
        $this->assertSame('', $this->capture(fn () => $kit->displaySpecificTypeField($kitId, ['type' => 'inconnu'])));
    }

    private function capture(callable $fn): string
    {
        ob_start();
        $fn();
        return (string) ob_get_clean();
    }
}
