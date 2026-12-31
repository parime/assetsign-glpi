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
 * Issue #652 : dérogation d'une personne ou d'un lieu, ouverte depuis la page Dotations. Reçoit aussi les
 * formulaires de l'onglet « Dotation » : accorder, retirer.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\EquipmentExemption;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$exemption = null;
if (isset($_POST['withdraw'])) {
   $exemption = EquipmentExemption::find(is_scalar($_POST['id'] ?? null) ? (int) $_POST['id'] : 0);
   $target = EquipmentExemption::loadTarget($exemption['itemtype'] ?? null, $exemption['items_id'] ?? 0);
} else {
   $source = isset($_POST['grant']) ? $_POST : $_GET;
   $target = EquipmentExemption::loadTarget($source['itemtype'] ?? null, $source['items_id'] ?? 0);
}
if ($target === null) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
if (!EquipmentExemption::canRead($target)) {
   throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

if (isset($_POST['grant']) || $exemption !== null) {
   if (!EquipmentExemption::canGrant($target)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   if ($exemption !== null) {
      $error = EquipmentExemption::withdraw($target, $exemption, $_POST['reason'] ?? null);
      $done = __('Dérogation retirée.', 'assetsign');
   } else {
      $profileId = is_scalar($_POST['equipment_profile'] ?? null) ? (int) $_POST['equipment_profile'] : 0;
      $error = EquipmentExemption::grant($target, $profileId, $_POST['days'] ?? null, $_POST['justification'] ?? null);
      $done = __('Dérogation accordée.', 'assetsign');
   }
   Session::addMessageAfterRedirect(htmlescape($error !== '' ? $error : $done), false, $error !== '' ? ERROR : INFO);
   Html::back();
}

$params = EquipmentAllocation::exemptionParams($target);
if ($params === null) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
Html::header(EquipmentAllocation::getTypeName(), $_SERVER['PHP_SELF'], 'assets', Menu::class, EquipmentAllocation::class);
MenuSection::show(EquipmentAllocation::class);
TemplateRenderer::getInstance()->display('@assetsign/equipment_exemption.html.twig', $params + [
   'list_url' => $CFG_GLPI['root_doc'] . EquipmentAllocation::PAGE . '?target=' . $target::class,
]);
Html::footer();
