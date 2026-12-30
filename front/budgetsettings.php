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
 * Issue #509 : budget du service du bénéficiaire (Configuration > Plugins > AssetSign > Général).
 * Lecture : droit de lecture de la configuration ; tout le reste : droit de modification. L'entité
 * doit être accessible, et les budgets choisis lisibles (BudgetSettings). Le CSRF est contrôlé par
 * GLPI de manière centrale pour toute requête POST.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\BudgetSettings;
use GlpiPlugin\Assetsign\Config;

Session::checkRight(Config::$rightname, READ);

/** @var array $CFG_GLPI */
global $CFG_GLPI;

$selfUrl = $CFG_GLPI['root_doc'] . BudgetSettings::PAGE;
$entities_id = (int) ($_POST['entities_id'] ?? $_GET['entities_id'] ?? Session::getActiveEntity());
if (!Session::haveAccessToEntity($entities_id)) {
   throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
}

if (array_intersect_key($_POST, ['update' => 1, 'reset' => 1, 'add_mapping' => 1, 'delete_mapping' => 1]) !== []) {
   Session::checkRight(Config::$rightname, UPDATE);

   $error = null;
   if (isset($_POST['reset'])) {
      BudgetSettings::deleteForEntity($entities_id);
   } else if (isset($_POST['delete_mapping'])) {
      BudgetSettings::deleteMapping($entities_id, (int) $_POST['delete_mapping']);
   } else if (isset($_POST['add_mapping'])) {
      $error = BudgetSettings::addMapping($entities_id, $_POST);
   } else {
      $error = BudgetSettings::save($entities_id, $_POST);
   }
   if ($error === null) {
      Session::addMessageAfterRedirect(__('Configuration enregistrée.', 'assetsign'));
   } else {
      Session::addMessageAfterRedirect(htmlescape($error . ' ' . __('Rien n\'a été enregistré.', 'assetsign')), false, ERROR);
   }
   Html::redirect($selfUrl . '?entities_id=' . $entities_id);
}

Html::header(Config::getTypeName(), $_SERVER['PHP_SELF'], 'config', \Plugin::class);
TemplateRenderer::getInstance()->display('@assetsign/budget_settings.html.twig', [
   'budget'      => BudgetSettings::display($entities_id),
   'entity_id'   => $entities_id,
   'entity_name' => Dropdown::getDropdownName('glpi_entities', $entities_id),
   'can_edit'    => (bool) Session::haveRight(Config::$rightname, UPDATE),
   'action'      => $selfUrl,
   'config_url'  => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php',
]);
Html::footer();
