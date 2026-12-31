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

use GlpiPlugin\Assetsign\Api\EnvironmentalDataFormController;
use GlpiPlugin\Assetsign\PassportEvent;
use GlpiPlugin\Assetsign\TabRight;

Session::checkRight(PassportEvent::$rightname, UPDATE);
TabRight::check(PassportEvent::class, TabRight::ASSET); // issue #645
// Issue #392 : page d'action, appelée par un formulaire en POST. Ouverte directement (lien,
// favori, parcours des pages), elle répond 400 au lieu d'afficher l'accueil sous son adresse.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    throw new \Glpi\Exception\Http\BadRequestHttpException();
}

try {
   Session::addMessageAfterRedirect((new EnvironmentalDataFormController())->run($_POST));
} catch (\Throwable $e) {
    Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
}

Html::back();
