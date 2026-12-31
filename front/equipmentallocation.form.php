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
 * Issue #611 : choix du profil de dotation d'une personne ou d'un lieu, depuis l'onglet « Dotation ».
 */

use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\Profile;

Session::checkRight(Profile::RIGHT_ASSETSIGN, UPDATE);

$target = match ($_POST['itemtype'] ?? null) {
   User::class     => new User(),
   Location::class => new Location(),
   default         => throw new \Glpi\Exception\Http\NotFoundHttpException(),
};
$id = is_scalar($_POST['items_id'] ?? null) ? (int) $_POST['items_id'] : 0;
if ($id <= 0 || !$target->getFromDB($id)) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$target->check($id, UPDATE);
if (!EquipmentAllocation::canAssign($target)) {
   throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

$profileId = is_scalar($_POST['equipment_profile'] ?? null) ? (int) $_POST['equipment_profile'] : 0;
$done = EquipmentAllocation::assign($target, $profileId);
Session::addMessageAfterRedirect(
   htmlescape($done ? __('Profil de dotation enregistré.', 'assetsign') : __('Ce profil ne peut pas être choisi ici.', 'assetsign')),
   false,
   $done ? INFO : ERROR
);
Html::back();
