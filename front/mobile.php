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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\OfflineApp;

global $CFG_GLPI;

// Issue #377 : application mobile du technicien (installation, travail à emporter, envoi des saisies).
Session::checkRight(OfflineApp::RIGHTNAME, UPDATE);

$entity = (int) Session::getActiveEntity();
$enabled = OfflineApp::isEnabledFor($entity);

Html::header(OfflineApp::getTypeName(), $_SERVER['PHP_SELF'], 'assets', Menu::class, OfflineApp::class);
MenuSection::show(OfflineApp::class);

TemplateRenderer::getInstance()->display('@assetsign/mobile.html.twig', [
   'enabled'  => $enabled,
   'account'  => (int) Session::getLoginUserID(),
   'days'     => OfflineApp::clampRetentionDays((int) Config::getForEntity($entity)->fields['offline_retention_days']),
   'choices'  => $enabled ? OfflineApp::choices((int) Session::getLoginUserID()) : [],
   'max'      => OfflineApp::MAX_PREPARED,
   'texts'    => $enabled ? OfflineApp::texts() : [],
   'base_url' => $CFG_GLPI['root_doc'] . '/plugins/assetsign/',
]);

Html::footer();
