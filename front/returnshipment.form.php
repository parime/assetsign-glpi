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
 * Issue #323 : étapes du retour d'un matériel. Le technicien choisit le mode, enregistre la réception
 * et la fin du contrôle ; la personne qui restitue ne renseigne que l'envoi de son colis.
 */

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\ReturnShipment;

Session::checkLoginUser();

if ($_POST === []) {
   Assetsign::redirectToListWithHint(
      ReturnShipment::class,
      __('Un retour se demande depuis une fiche de restitution ou un dossier de départ.', 'assetsign')
   );
}

$text = static fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';

$shipment = new ReturnShipment();
if (isset($_POST['request'])) {
   $parent = $text('parent_type') === 'departure' ? new Departure() : new Assetsign();
   $parentId = (int) $text('parent_id');
   $isFound = $parentId > 0 && $parent->getFromDB($parentId);
} else {
   $id = (int) $text('id');
   $parent = $id > 0 && $shipment->getFromDB($id) ? $shipment->getParent() : null;
   $isFound = $parent !== null;
}
// Même réponse pour un retour inconnu et pour celui de quelqu'un d'autre.
$isOwner = $isFound && ReturnShipment::ownerId($parent) === (int) Session::getLoginUserID();
if (!$isFound || (!$isOwner && !$parent->can($parent->getID(), READ))) {
   throw new NotFoundHttpException();
}
if (!isset($_POST['ship']) && !ReturnShipment::canManage($parent)) {
   throw new AccessDeniedHttpException();
}
if (!$isOwner && !ReturnShipment::canManage($parent)) {
   throw new AccessDeniedHttpException();
}

try {
   $message = '';
   if (isset($_POST['request'])) {
      ReturnShipment::request($parent, (int) $text('return_mode'), $text('date_expected'));
      $message = __('Mode de retour enregistré.', 'assetsign');
   } else if (isset($_POST['ship'])) {
      $shipment->ship($text('carrier'), $text('tracking_number'), $text('date_shipped'));
      $message = __('Envoi du colis enregistré.', 'assetsign');
   } else if (isset($_POST['receive'])) {
      $shipment->receive();
      $message = __('Réception enregistrée. Contrôlez maintenant chaque élément.', 'assetsign');
   } else if (isset($_POST['complete'])) {
      $shipment->completeCheck();
      $message = __('Contrôle du retour terminé.', 'assetsign');
   } else if (isset($_POST['stop'])) {
      $shipment->stop();
      $message = __('Le retour n\'est plus suivi.', 'assetsign');
   }
   if ($message !== '') {
      Session::addMessageAfterRedirect(htmlescape($message));
   }
} catch (\RuntimeException $e) {
   Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
}

Html::back();
