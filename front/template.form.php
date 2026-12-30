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

use GlpiPlugin\Assetsign\Template;

$item = new Template();

if (isset($_POST['add'])) {
    $item->check(-1, CREATE, $_POST);
    $id = $item->add($_POST);
   if ($id) {
       Html::redirect(Template::getFormURLWithID((int) $id));
   }
    Html::back();
} else if (isset($_POST['update'])) {
    $item->check($_POST['id'], UPDATE);
    $item->update($_POST);
    Html::back();
} else if (isset($_POST['purge'])) {
    $item->check($_POST['id'], PURGE);
   if (!$item->delete($_POST, true)) {
       // Issue #607 : dernier gabarit par défaut de l'entité racine, refus expliqué par le modèle.
       Html::back();
   }
    Html::redirect(Template::getSearchURL());
} else {
    Session::checkRight(Template::$rightname, READ);
    Html::header(Template::getTypeName(1), $_SERVER['PHP_SELF'], 'config', \CommonDropdown::class, Template::class);
    $id = (int) ($_GET['id'] ?? 0);
   if ($id > 0) {
       $item->getFromDB($id);
   }
    $item->showForm($id);
    Html::footer();
}
