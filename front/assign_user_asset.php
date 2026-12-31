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

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Security\AssetAssignmentGuard;

Session::checkRight(Assetsign::$rightname, UPDATE);

if (!isset($_POST['assign'])) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$itemtype = (string) ($_POST['itemtype'] ?? '');
$items_id = (int) ($_POST['items_id'] ?? 0);
$users_id = (int) ($_POST['users_id'] ?? 0);

// AssetAssignmentGuard::resolveAssignableItem() encadre l'itemtype (famille CommonDBTM
// uniquement) et la segregation par entite (can($items_id, UPDATE)) - cf. son propre docblock,
// meme garde-fou que Assetsign::createManual()/Maintenance::createWithChecklist().
$item = (new AssetAssignmentGuard())->resolveAssignableItem($itemtype, $items_id);
if ($item === null) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// Remise sans destinataire : rien ne change (un matériel déjà attribué serait sinon repris), et le message dit quoi faire.
if ($users_id <= 0 && (isset($_POST['recipient_required']) || (int) ($item->fields['users_id'] ?? 0) === 0)) {
    Session::addMessageAfterRedirect(__('Rien n\'a été enregistré : choisissez d\'abord la personne qui reçoit le matériel.', 'assetsign'), false, ERROR);
    Html::back();
}

// La mise a jour de users_id declenche automatiquement le hook natif
// plugin_assetsign_item_assignment() (cf. hook.php) exactement comme si le
// technicien avait modifie le champ "Utilisateur" depuis la fiche du
// materiel : aucune logique supplementaire necessaire ici pour creer la
// assetsign. Si users_id ne change pas reellement (deja assigne a cette
// personne), le hook ne cree rien (il ne reagit qu'a un changement reel de
// valeur, cf. Assetsign::handleUserBasedTrigger()).
$before = Assetsign::latestIdFor($itemtype, $items_id);
$item->update(['id' => $items_id, 'users_id' => $users_id]);

Session::addMessageAfterRedirect(Assetsign::assignmentMessage($itemtype, $items_id, $users_id, $before));
// Issue #282 : depuis la page Nouvelle attribution, la fiche creee (remise ou restitution) s'ouvre
// directement.
if (isset($_POST['open_sheet'])) {
    Assetsign::redirectToNewSheet($itemtype, $items_id, $before);
}
Html::back();
