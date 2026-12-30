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
 * Issue #517 : fiche d'une charte informatique (nom, révision, source du contenu), ouverte depuis
 * l'onglet « Chartes informatiques » de la configuration du plugin. Aucune entrée de menu.
 * Issue #558 : même page pour les conditions particulières d'un type de matériel (specific_terms=1
 * pour en créer), ouverte depuis Fiches signées > Attribution.
 */

use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\Config;

global $CFG_GLPI;

$item = new Charter();
$configUrl = static fn (int $entitiesId): string => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php?entities_id=' . $entitiesId;

// check() accepte l'identifiant 0 comme un nouvel objet : refusé pour une modification ou une suppression.
if ((isset($_POST['update']) || isset($_POST['purge'])) && (int) ($_POST['id'] ?? 0) <= 0) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

if (isset($_POST['add'])) {
    $item->check(-1, CREATE, $_POST);
    $id = $item->add($_POST);
    Html::redirect($id ? Charter::getFormURLWithID((int) $id) : $configUrl((int) ($_POST['entities_id'] ?? 0)));
} else if (isset($_POST['update'])) {
    $item->check((int) $_POST['id'], UPDATE);
    // L'entité ne change pas : seule celle d'origine vient d'être contrôlée.
    unset($_POST['entities_id']);
    $item->update($_POST);
    Html::back();
} else if (isset($_POST['purge'])) {
    $item->check((int) $_POST['id'], PURGE);
    $entitiesId = (int) $item->fields['entities_id'];
    $anchor = $item->isSpecificTerms() ? '#tab-handover' : '#tab-charters';
   if ($item->delete(['id' => (int) $_POST['id']], true)) {
       Html::redirect($configUrl($entitiesId) . $anchor);
   }
    Html::back();
}

Session::checkRight(Config::$rightname, READ);
$id = (int) ($_GET['id'] ?? 0);
if ($id > 0) {
    $item->check($id, READ);
} else {
    $entitiesId = (int) ($_GET['entities_id'] ?? Session::getActiveEntity());
   if (!Session::haveAccessToEntity($entitiesId)) {
       throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
   }
}

$specificTerms = $id > 0 ? $item->isSpecificTerms() : !empty($_GET['specific_terms']);
Html::header($specificTerms ? __('Conditions particulières', 'assetsign') : Charter::getTypeName(1), $_SERVER['PHP_SELF'], 'config', \Plugin::class);
$item->showForm($id, [
    'entities_id'    => $entitiesId ?? Session::getActiveEntity(),
    'specific_terms' => $specificTerms,
    'example'        => is_string($_GET['example'] ?? null) ? $_GET['example'] : '',
]);
Html::footer();
