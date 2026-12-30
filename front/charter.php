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
 * Issue #590 : chartes informatiques de l'entité active (responsable, prochaine révision, signatures),
 * page « Chartes » de Parc > AssetSign. Droit propre aux chartes.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

Session::checkRight(Charter::$rightname, READ);

$entitiesId = Session::getActiveEntity();

Html::header(Charter::shortTypeName(2), $_SERVER['PHP_SELF'], 'assets', Menu::class, Charter::class);
MenuSection::show(Charter::class);

$pluginUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/';
TemplateRenderer::getInstance()->display('@assetsign/charter_list.html.twig', [
    'charters'   => Charter::listForConfig($entitiesId),
    'can_create' => (bool) Charter::canCreate(),
    'form_url'   => Charter::getFormURL(),
    'entity_id'  => $entitiesId,
    // Pages voisines, chacune avec son propre droit.
    'versions_url' => Session::haveRight(Profile::RIGHT_ASSETSIGN, READ) ? $pluginUrl . 'charterversions.php' : '',
    'config_url'   => Session::haveRight(Config::$rightname, READ) ? $pluginUrl . 'config.php?entities_id=' . $entitiesId . '#tab-charters' : '',
]);

Html::footer();
