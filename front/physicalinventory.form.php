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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\PhysicalInventory;

global $CFG_GLPI;

// Issue #368 : une campagne d'inventaire physique (scan, saisie manuelle, rapport, export CSV).
Session::checkRight(PhysicalInventory::RIGHTNAME, READ);

$id       = (int) ($_REQUEST['id'] ?? 0);
$selfUrl  = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/physicalinventory.form.php?id=' . $id;
$entities = array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? []));

$campaign = new PhysicalInventory();
if (!$campaign->getFromDB($id)) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
// can() verifie aussi l'entite de la campagne.
if (!$campaign->can($id, READ)) {
   throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

// Issue #709 : supprimer la campagne et ses scans, droit distinct de la modification.
if (isset($_POST['purge'])) {
   if (!$campaign->can($id, PURGE)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   if ($campaign->delete(['id' => $id, '_confirm_scans' => !empty($_POST['confirm_scans']), '_no_message' => true], true)) {
      Session::addMessageAfterRedirect(htmlescape(__('Campagne supprimée.', 'assetsign')));
      Html::redirect($CFG_GLPI['root_doc'] . '/plugins/assetsign/front/physicalinventory.php');
   }
   Html::redirect($selfUrl);
}

// Issue #709 : nom de la campagne, ouverte ou clôturée.
if (isset($_POST['rename'])) {
   if (!$campaign->can($id, UPDATE)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   try {
      $campaign->rename(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
      Session::addMessageAfterRedirect(htmlescape(__('Campagne renommée.', 'assetsign')));
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::redirect($selfUrl);
}

if (isset($_POST['scan']) || isset($_POST['close']) || isset($_POST['delete_scan'])) {
   if (!$campaign->can($id, UPDATE)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   if (isset($_POST['close'])) {
      $campaign->close();
      Session::addMessageAfterRedirect(htmlescape(__('Campagne clôturée : le rapport est figé.', 'assetsign')));
   } else if (isset($_POST['delete_scan'])) {
      // Issue #570 : la ligne doit appartenir a cette campagne, ouverte, et etre visible de l'utilisateur.
      $deleted = $campaign->deleteScan((int) $_POST['delete_scan'], (int) Session::getLoginUserID(), $entities);
      Session::addMessageAfterRedirect(htmlescape($deleted !== null
         ? sprintf(__('« %s » : ligne supprimée du rapport.', 'assetsign'), $deleted)
         : __('Cette ligne n\'a pas pu être supprimée : elle l\'est déjà, ou la campagne est clôturée.', 'assetsign')), false, $deleted !== null ? INFO : WARNING);
   } else {
      $scanLocation = (int) ($_POST['locations_id'] ?? 0);
      $result = $campaign->recordScan((string) ($_POST['code'] ?? ''), (int) Session::getLoginUserID(), $entities, $scanLocation);
      PhysicalInventory::rememberScanLocation($id, $scanLocation);
      Session::addMessageAfterRedirect(htmlescape($result['message']), false, $result['result'] === 'recorded' ? INFO : WARNING);
   }
   Html::redirect($selfUrl);
}

$report = $campaign->getReport($entities);
$canScan = $campaign->isOpen() && (bool) $campaign->can($id, UPDATE);

if (($_GET['export'] ?? '') === 'csv') {
   header('Content-Type: text/csv; charset=UTF-8');
   header('Content-Disposition: attachment; filename="inventaire-physique-' . $id . '.csv"');
   echo PhysicalInventory::toCsv($report['rows']);
   return;
}

// Issue #519 : apres chaque saisie (douchette ou clavier), js/inventory/scan.js recharge seulement
// le rapport, sans recharger la page : le champ de saisie garde le focus et aucun scan n'est perdu.
if (($_GET['fragment'] ?? '') === 'report') {
   TemplateRenderer::getInstance()->display('@assetsign/physicalinventory_report.html.twig', [
       'report'   => $report,
       'labels'   => PhysicalInventory::getStatusLabels(),
       'colors'   => PhysicalInventory::getStatusColors(),
       'self_url' => $selfUrl,
       'can_scan' => $canScan,
   ]);
   return;
}

Html::header(PhysicalInventory::getTypeName(2), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, PhysicalInventory::class);
\GlpiPlugin\Assetsign\MenuSection::show(PhysicalInventory::class);

TemplateRenderer::getInstance()->display('@assetsign/physicalinventory_form.html.twig', [
   'campaign'   => [
       'id'                   => $id,
       'name'                 => (string) $campaign->fields['name'],
       'location'             => (string) Dropdown::getDropdownName('glpi_locations', (int) $campaign->fields['locations_id']),
       'include_sublocations' => !empty($campaign->fields['include_sublocations']),
       'comment'              => (string) ($campaign->fields['comment'] ?? ''),
       'date_creation'        => (string) $campaign->fields['date_creation'],
       'date_closed'          => (string) ($campaign->fields['date_closed'] ?? ''),
       'is_open'              => $campaign->isOpen(),
   ],
   'report'      => $report,
   'labels'      => PhysicalInventory::getStatusLabels(),
   'colors'      => PhysicalInventory::getStatusColors(),
   'can_scan'    => $canScan,
   'can_update'  => (bool) $campaign->can($id, UPDATE),
   'can_purge'   => (bool) $campaign->can($id, PURGE),
   'deletion_impact' => $campaign->getDeletionImpact(),
   'name_max'    => \GlpiPlugin\Assetsign\Campaign::NAME_MAX,
   'scan_locations' => $canScan ? $campaign->getScanLocations() : [],
   'scan_location'  => PhysicalInventory::getRememberedScanLocation($id),
   'self_url'    => $selfUrl,
   'list_url'    => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/physicalinventory.php',
   'scan_url'    => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/physicalinventoryscan.php',
   'scan_token'  => Session::getNewCSRFToken(),
]);

Html::footer();
