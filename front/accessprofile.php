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

/** Issue #268 : Configuration > Intitulés > Profils d'accès. La fiche est servie par GLPI. */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\AccessProfile;

Session::checkRight(AccessProfile::$rightname, READ);

Html::header(AccessProfile::getTypeName(2), $_SERVER['PHP_SELF'], 'config', \CommonDropdown::class, AccessProfile::class);

if (AccessProfile::canCreate()) {
   TemplateRenderer::getInstance()->display('@assetsign/components/add_button.html.twig', ['url' => AccessProfile::getFormURL()]);
}

Search::show(AccessProfile::class);

Html::footer();
