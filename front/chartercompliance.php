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
 * Issue #605 : conformité globale d'une charte informatique, ouverte depuis la page « Chartes » ou la
 * fiche de la charte. Liste des personnes qui doivent signer, avec leur état, et préparation d'une
 * campagne pour celles que l'on coche : rien n'est envoyé avant « Lancer la campagne ».
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\CharterCompliance;
use GlpiPlugin\Assetsign\CharterSchedule;
use GlpiPlugin\Assetsign\GrcmanagerCharter;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\Profile;

global $CFG_GLPI;

// Des comptes nommés et leurs signatures : lecture des fiches et des utilisateurs, en plus de la charte.
Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);
Session::checkRight(User::$rightname, READ);

$charter = new Charter();
$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
if ($id <= 0 || !$charter->getFromDB($id) || $charter->isSpecificTerms()) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$charter->check($id, READ);

$compliance = new CharterCompliance($charter);
$selfUrl = CharterCompliance::pageUrl($id);
$canLaunch = (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE);
// Personnes choisies, gardées jusqu'au lancement : la page de préparation peut être rechargée.
$selectionKey = 'plugin_assetsign_charter_selection';

if (isset($_POST['prepare']) || isset($_POST['launch'])) {
   Session::checkRight(Profile::RIGHT_ASSETSIGN, UPDATE);
}

if (isset($_POST['prepare'])) {
   $filters = CharterCompliance::readFilters($_POST);
   $_SESSION[$selectionKey] = [$id => $_POST['prepare'] === 'all'
      ? $compliance->bulkIds($filters)
      : $compliance->selectableIds(is_array($_POST['users'] ?? null) ? $_POST['users'] : [])];
   Html::redirect($selfUrl . '&prepare=1');
}

if (isset($_POST['launch'])) {
   try {
      $campaign = $compliance->launchCampaign($_POST);
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      Html::redirect($selfUrl . '&prepare=1');
   }
   if ($campaign === null) {
      Session::addMessageAfterRedirect(htmlescape(__('La campagne n\'a pas pu être créée.', 'assetsign')), false, ERROR);
      Html::redirect($selfUrl . '&prepare=1');
   }
   unset($_SESSION[$selectionKey]);
   Session::addMessageAfterRedirect(htmlescape(sprintf(
      __('Campagne lancée : %d personne(s) invitée(s) à signer la charte informatique.', 'assetsign'),
      $campaign->getStats()['total']
   )));
   Html::redirect($CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign.form.php?id=' . $campaign->getID());
}

$pageUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/chartercompliance.php';

if (isset($_GET['prepare'])) {
   $selected = $canLaunch ? $compliance->selectableIds($_SESSION[$selectionKey][$id] ?? []) : [];
   $obstacle = $compliance->campaignObstacle();
   if ($selected === [] || $obstacle !== '') {
      Session::addMessageAfterRedirect(htmlescape($obstacle !== '' ? $obstacle : __('Cochez au moins une personne qui n\'est pas en règle.', 'assetsign')), false, WARNING);
      Html::redirect($selfUrl);
   }
   $entitiesId = (int) $compliance->campaignEntity();

   Html::header(__('Nouvelle campagne', 'assetsign'), $_SERVER['PHP_SELF'], 'assets', Menu::class, Charter::class);
   TemplateRenderer::getInstance()->display('@assetsign/charter_compliance_campaign.html.twig', [
      'charter'          => $charter->fields,
      'people'           => array_values(array_intersect_key($compliance->people(), array_flip($selected))),
      'default_name'     => sprintf(__('%1$s, révision %2$s', 'assetsign'), $charter->fields['name'], $charter->fields['revision']),
      'default_deadline' => date('Y-m-d', strtotime('+' . CharterSchedule::deadlineDays($charter, $entitiesId) . ' days')),
      'entity_name'      => Dropdown::getDropdownName('glpi_entities', $entitiesId),
      'grc_note'         => Plugin::isPluginActive(GrcmanagerCharter::PLUGIN_KEY),
      'manager_dropdown_safe_html' => (string) User::dropdown([
         'name'        => 'users_id_manager',
         'right'       => 'all',
         'entity'      => $entitiesId,
         'entity_sons' => !empty($charter->fields['is_recursive']),
         'width'       => '100%',
         'rand'        => 605,
         'display'     => false,
      ]),
      'page_url'         => $pageUrl,
      'self_url'         => $selfUrl,
   ]);
   Html::footer();
   return;
}

$filters = CharterCompliance::readFilters($_GET);
$people = $compliance->filter($filters);
// Une page tient toujours dans la limite de champs d'un formulaire PHP (max_input_vars).
$limit = max(1, min(500, (int) ($_SESSION['glpilist_limit'] ?? 15)));
$start = max(0, (int) ($_GET['start'] ?? 0));
if ($start >= count($people)) {
   $start = 0;
}

Html::header(__('Conformité globale', 'assetsign'), $_SERVER['PHP_SELF'], 'assets', Menu::class, Charter::class);
TemplateRenderer::getInstance()->display('@assetsign/charter_compliance.html.twig', [
   'charter'            => $charter->fields,
   'is_defined'         => $compliance->scope()->isDefined(),
   'scope_label'        => $compliance->scope()->describe(),
   'is_partial'         => $compliance->scope()->isPartial(),
   'visible_entities'   => count($compliance->scope()->visibleEntities()),
   'concerned_entities' => count($compliance->scope()->concernedEntities()),
   'from_sheets'        => $charter->isHandoverTemplateSource(),
   'stats'              => $compliance->stats(),
   'status_labels'      => CharterCompliance::statusLabels(),
   'filters'            => $filters,
   'people'             => CharterCompliance::forDisplay(array_slice($people, $start, $limit)),
   'count'              => count($people),
   'bulk_count'         => count($compliance->bulkIds($filters)),
   'start'              => $start,
   'limit'              => $limit,
   'can_launch'         => $canLaunch,
   'obstacle'           => $canLaunch ? $compliance->campaignObstacle() : '',
   'group_dropdown_safe_html' => (string) Group::dropdown([
      'name'    => 'groups_id',
      'value'   => $filters['groups_id'],
      'entity'  => $compliance->scope()->visibleEntities(),
      'addicon' => false,
      'width'   => '100%',
      'rand'    => 605,
      'display' => false,
   ]),
   'page_url'           => $pageUrl,
   'self_url'           => $selfUrl,
   'charter_url'        => Charter::getFormURLWithID($id),
   'list_url'           => Charter::getListUrl(false, 0),
]);
Html::footer();
