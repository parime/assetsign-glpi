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
 * Issue #270 : plan d'un lieu. Lecture de l'image, lien « Situer sur le plan », dépôt et suppression du plan,
 * position du matériel et contour des lieux contenus (réponses JSON). L'affichage est l'onglet « Plan » de la fiche Lieu.
 */

use GlpiPlugin\Assetsign\FloorPlan;
use GlpiPlugin\Assetsign\FloorPlanAssets;
use GlpiPlugin\Assetsign\FloorPlanLocator;
use GlpiPlugin\Assetsign\FloorPlanOutlines;
use GlpiPlugin\Assetsign\FloorPlanOverlay;
use GlpiPlugin\Assetsign\Profile;

Session::checkRight(Profile::RIGHT_ASSETSIGN, $_POST === [] ? READ : UPDATE);

$number = static fn (string $name): int => is_scalar($_REQUEST[$name] ?? null) ? (int) $_REQUEST[$name] : 0;
$text = static fn (string $name): string => is_string($_REQUEST[$name] ?? null) ? $_REQUEST[$name] : '';

// Lien d'une fiche de matériel ou d'utilisateur : ouvre le plan sur ce repère.
if ($_POST === [] && isset($_GET['itemtype'])) {
   $itemtype = $text('itemtype');
   $item = in_array($itemtype, [...FloorPlan::availableItemtypes(), User::class], true) ? getItemForItemtype($itemtype) : false;
   $target = $item !== false && $item->getFromDB($number('items_id')) && ($item instanceof User || $item->can($number('items_id'), READ))
      ? FloorPlan::locate($item)
      : null;
   if ($item === false || $target === null) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   FloorPlan::setFocus($target['plan'], $item);
   Html::redirect(FloorPlan::tabUrl((int) $target['plan']->fields['locations_id']));
}

// Issue #668 : boutons « Localiser », ouvrent le plan sur le contour de ce lieu.
if ($_POST === [] && isset($_GET['locate'])) {
   $target = FloorPlanLocator::outlined($number('locate'));
   if ($target === null) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   FloorPlan::setFocusOnOutline($target, $number('locate'));
   Html::redirect(FloorPlan::tabUrl((int) $target->fields['locations_id']));
}

// Dépôt ou remplacement du plan d'un lieu.
if (isset($_POST['upload'])) {
   $location = new Location();
   if (!$location->can($number('locations_id'), READ) || !FloorPlan::isEnabled((int) $location->fields['entities_id'])) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   if (!FloorPlan::canManage($location)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   try {
      $message = FloorPlan::store($location, FloorPlan::uploadedPath(is_array($_FILES['plan'] ?? null) ? $_FILES['plan'] : []));
      Session::addMessageAfterRedirect(htmlescape($message));
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::redirect(FloorPlan::tabUrl($location->getID()));
}

$plan = FloorPlan::readable($number('id'));
if ($plan === null) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}

if (isset($_GET['image']) && $_POST === []) {
   $plan->send();
   return;
}

if (isset($_POST['delete_plan'])) {
   if (!FloorPlan::canManage($plan->getLocation())) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   $plan->remove();
   Session::addMessageAfterRedirect(htmlescape(__('Plan supprimé.', 'assetsign')));
}

// Issues #701 et #703 : ce que le plan montre en plus du matériel.
if (isset($_POST['plan_options'])) {
   if (!FloorPlan::canManage($plan->getLocation())) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   FloorPlanOverlay::save($plan, $_POST);
   Session::addMessageAfterRedirect(htmlescape(__('Affichage du plan enregistré.', 'assetsign')));
}

if (isset($_POST['place']) || isset($_POST['unplace'])) {
   $item = FloorPlanAssets::placeable($plan, $text('itemtype'), $number('items_id'));
   $x = FloorPlanAssets::position($_POST['x'] ?? null);
   $y = FloorPlanAssets::position($_POST['y'] ?? null);
   header('Content-Type: application/json');
   if (isset($_POST['unplace'])) {
      FloorPlanAssets::unplace($plan, $item);
      echo json_encode(['placed' => false]);
   } else if ($x === null || $y === null) {
      http_response_code(400);
      echo json_encode(['error' => 'position']);
   } else {
      FloorPlanAssets::place($plan, $item, $x, $y);
      echo json_encode(['placed' => true, 'x' => $x, 'y' => $y]);
   }
   return;
}

// Issue #657 : contour d'un lieu contenu, dessiné ou effacé.
if (isset($_POST['outline']) || isset($_POST['erase_outline'])) {
   $location = FloorPlanOutlines::drawable($plan, $number('locations_id'));
   $points = isset($_POST['outline']) ? FloorPlanOutlines::points($_POST['points'] ?? null) : [];
   header('Content-Type: application/json');
   if ($points === null) {
      http_response_code(400);
      echo json_encode(['error' => 'points']);
   } else if ($points === []) {
      FloorPlanOutlines::erase($plan, $location);
      echo json_encode(['drawn' => false]);
   } else {
      FloorPlanOutlines::save($plan, $location, $points);
      echo json_encode(['drawn' => true] + FloorPlanOutlines::shape($points));
   }
   return;
}

Html::redirect(FloorPlan::tabUrl((int) $plan->fields['locations_id']));
