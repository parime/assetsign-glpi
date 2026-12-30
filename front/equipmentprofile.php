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

/**
 * Issue #611 : Configuration > Intitulés > Profils de dotation. La fiche est servie par le contrôleur des
 * intitulés de GLPI.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\EquipmentProfile;

global $CFG_GLPI;

Session::checkRight(EquipmentProfile::$rightname, READ);

Html::header(EquipmentProfile::getTypeName(2), $_SERVER['PHP_SELF'], 'config', \CommonDropdown::class, EquipmentProfile::class);

TemplateRenderer::getInstance()->display('@assetsign/equipment_profile_list.html.twig', [
   'add_url'  => EquipmentProfile::canCreate() ? EquipmentProfile::getFormURL() : '',
   'list_url' => EquipmentAllocation::availableTargets() !== [] ? $CFG_GLPI['root_doc'] . EquipmentAllocation::PAGE : '',
]);

Search::show(EquipmentProfile::class);

Html::footer();
