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
 * Issue #268 : actions sur un badge d'accès : profils d'accès, perte ou vol, retrait des accès confirmé, et
 * création du type d'actif depuis la configuration. Aucune page : retour à l'écran d'où vient l'envoi.
 */

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Badge;
use GlpiPlugin\Assetsign\BadgeAccess;
use GlpiPlugin\Assetsign\BadgeRemoval;
use GlpiPlugin\Assetsign\BadgeWatch;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\TabRight;

Session::checkLoginUser();

$text = static fn (string $key): string => isset($_POST[$key]) && is_string($_POST[$key]) ? $_POST[$key] : '';
$number = static fn (string $key): int => is_numeric($text($key)) ? (int) $text($key) : 0;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}

if (isset($_POST['create_type'])) {
   $entitiesId = $number('entities_id');
   if (!Badge::canCreateType() || !Session::haveAccessToEntity($entitiesId)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   try {
      $definition = Badge::createType($entitiesId);
      Session::addMessageAfterRedirect(htmlescape(sprintf(
         __('Type d\'actif « %s » créé et suivi des badges activé. Donnez maintenant les droits aux autres profils, dans la fiche de ce type.', 'assetsign'),
         $definition->fields['label']
      )));
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::back();
}

if (!isset($_POST['confirm'])) {
   // Seule la confirmation existe aussi hors de l'onglet (départ, liste des badges à désactiver).
   TabRight::check(Assetsign::class, TabRight::ASSET);
}

$item = Badge::editable($text('itemtype'), $number('items_id'));
if ($item === null) {
   // Même réponse pour un badge inconnu, d'une autre entité ou sans droit de modification.
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}

try {
   if (isset($_POST['add_access'])) {
      BadgeAccess::add($item, $number('accessprofiles_id'), $text('date_end'));
      $message = __('Accès ajouté.', 'assetsign');
   } else if (isset($_POST['set_end'])) {
      BadgeAccess::setEnd($item, $number('access_id'), $text('date_end'));
      $message = __('Date de fin enregistrée.', 'assetsign');
   } else if (isset($_POST['remove_access'])) {
      BadgeAccess::remove($item, $number('access_id'));
      $message = __('Accès enlevé du badge.', 'assetsign');
   } else if (isset($_POST['declare'])) {
      BadgeRemoval::declare($item, $number('declare'));
      $message = __('Déclaration enregistrée : faites retirer les accès du badge, puis confirmez-le ici.', 'assetsign');
   } else if (isset($_POST['found'])) {
      BadgeRemoval::withdrawDeclaration($item);
      $message = __('Déclaration annulée.', 'assetsign');
   } else if (isset($_POST['undo'])) {
      BadgeRemoval::undo($item);
      $message = __('Confirmation annulée.', 'assetsign');
   } else if (isset($_POST['confirm'])) {
      if ($text('removed') !== '1') {
         throw new \RuntimeException(__('Cochez la case pour confirmer que les accès sont retirés.', 'assetsign'));
      }
      $leavingUserId = 0;
      if ($number('departures_id') > 0) {
         $departure = new Departure();
         if (!$departure->can($number('departures_id'), UPDATE)) {
            throw new \Glpi\Exception\Http\NotFoundHttpException();
         }
         foreach (BadgeWatch::forDeparture($departure) as $badge) {
            if ($badge['itemtype'] === $item::class && $badge['items_id'] === $item->getID() && $badge['confirmed'] === null) {
               $leavingUserId = (int) $departure->fields['users_id'];
            }
         }
      }
      BadgeRemoval::confirm($item, $leavingUserId);
      $message = __('Retrait des accès confirmé.', 'assetsign');
   } else {
      throw new \Glpi\Exception\Http\BadRequestHttpException();
   }
   Session::addMessageAfterRedirect(htmlescape($message));
} catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
   throw $e;
} catch (\RuntimeException $e) {
   Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
}
Html::back();
