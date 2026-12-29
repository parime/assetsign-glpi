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
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\ProofExport;

global $CFG_GLPI, $DB;

// Issue #555 : export en lot des documents signes (archive ZIP et index des preuves).
Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);

$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/proofexport.php';
$usersId = (int) Session::getLoginUserID();

/** Envoie le fichier par blocs (jamais charge en entier en memoire). */
$send = static function (string $path): void {
   header('Content-Type: application/zip');
   header('Content-Disposition: attachment; filename="documents-signes-' . date('Ymd-His') . '.zip"');
   header('Content-Length: ' . filesize($path));
   header('Cache-Control: no-store');
   $handle = fopen($path, 'rb');
   while ($handle !== false && !feof($handle)) {
      echo fread($handle, 1048576);
      if (ob_get_level() > 0) {
         ob_flush();
      }
      flush();
   }
   if ($handle !== false) {
      fclose($handle);
   }
};

if (isset($_POST['export'])) {
   $filters = ProofExport::normalizeFilters($_POST);
   $temporary = '';
   $queued = 0;
   try {
      if ($filters['kinds'] === []) {
         throw new \RuntimeException(__('Cochez au moins un type de document.', 'assetsign'));
      }
      $items = ProofExport::select($filters);
      if ($items === []) {
         throw new \RuntimeException(__('Aucun document signé ne correspond à ces filtres.', 'assetsign'));
      }
      if (!ProofExport::isImmediate(count($items), ProofExport::measure($items))) {
         ProofExport::queue($items, $usersId);
         $queued = count($items);
         ProofExport::log($queued, $filters);
      } else {
         $temporary = GLPI_TMP_DIR . '/assetsign_export_' . bin2hex(random_bytes(24)) . '.zip';
         // Aussi a l'arret du script (navigateur ferme pendant l'envoi), que « finally » ne couvre pas.
         register_shutdown_function(static function () use ($temporary): void {
            if (is_file($temporary)) {
               unlink($temporary);
            }
         });
         ProofExport::build($items, $temporary, $usersId);
         ProofExport::log(count($items), $filters);
         $send($temporary);
      }
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      Html::redirect($selfUrl);
   } finally {
      if ($temporary !== '' && is_file($temporary)) {
         unlink($temporary);
      }
   }
   // Redirection hors du « try » : le cœur la lance comme une exception, qui y serait attrapee.
   if ($queued > 0) {
      Session::addMessageAfterRedirect(htmlescape(sprintf(
          __('%d documents : l\'archive est préparée en arrière-plan. Elle apparaîtra ci-dessous, prête à télécharger.', 'assetsign'),
          $queued
      )), false, INFO);
      Html::redirect($selfUrl);
   }
   return;
}

if (isset($_POST['download'])) {
   $id = (int) $_POST['download'];
   try {
      $archive = ProofExport::downloadable($id);
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      Html::redirect($selfUrl);
   }
   if ($archive === null) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   ProofExport::log((int) $archive['row']['nb_items'], null, 'téléchargement');
   $send($archive['path']);
   if ((int) $archive['row']['delete_after_download'] === 1) {
      ProofExport::delete($id, $usersId);
   }
   return;
}

if (isset($_POST['delete'])) {
   ProofExport::delete((int) $_POST['delete'], $usersId);
   Html::redirect($selfUrl);
}

Html::header(ProofExport::getTypeName(), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, ProofExport::class);
\GlpiPlugin\Assetsign\MenuSection::show(ProofExport::class);

$entities = [];
foreach ($DB->request([
    'SELECT' => ['id', 'completename'],
    'FROM'   => 'glpi_entities',
    'WHERE'  => ['id' => array_values((array) $_SESSION['glpiactiveentities'])],
    'ORDER'  => 'completename',
]) as $row) {
   $entities[(int) $row['id']] = (string) $row['completename'];
}

$itemtypes = [];
foreach (Config::getAllManageableItemtypes() as $itemtype) {
   $itemtypes[$itemtype] = Assetsign::getItemtypeLabel($itemtype);
}

TemplateRenderer::getInstance()->display('@assetsign/proofexport.html.twig', [
   'self_url'       => $selfUrl,
   'kinds'          => ProofExport::getKindLabels(),
   'sheet_types'    => Assetsign::getTypes(),
   'entities'       => $entities,
   'itemtypes'      => $itemtypes,
   'default_from'   => date('Y-m-d', strtotime('-1 year')),
   'default_to'     => date('Y-m-d'),
   'immediate'      => ['files' => ProofExport::IMMEDIATE_MAX_FILES, 'mb' => intdiv(ProofExport::IMMEDIATE_MAX_BYTES, 1048576)],
   'maximum'        => ['files' => ProofExport::MAX_FILES, 'mb' => intdiv(ProofExport::MAX_BYTES, 1048576)],
   'days'           => ProofExport::getRetentionDays(),
   'archives'       => ProofExport::listFor($usersId),
   'cron_url'       => Session::haveRight('config', UPDATE) ? CronTask::getSearchURL() : '',
]);

Html::footer();
