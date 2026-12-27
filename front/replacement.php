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
 * Issue #538 : remplacement d'un materiel par un autre pour la meme personne. Etape 1 : choisir le
 * nouveau materiel (libre, du meme type ou d'un autre type gere) ; etape 2 : motif, statut de
 * l'ancien, etat constate et reports coches avec leur apercu ; puis UNE fiche de remise du nouveau
 * materiel qui vaut aussi restitution de l'ancien (Replacement::create(), qui controle de nouveau
 * les deux materiels). Rien ne change dans GLPI avant la signature.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Replacement;

Session::checkRight(Assetsign::$rightname, UPDATE);

$params = $_POST + $_GET;
// Materiel hors de portee (droit, entite) : introuvable, comme s'il n'existait pas.
$old = Assetsign::resolveReadableItem((string) ($params['itemtype'] ?? ''), (int) ($params['items_id'] ?? 0));
if ($old === null) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$selfUrl = Replacement::getPageUrl($old->getType(), $old->getID());

$manageable = Config::getAllManageableItemtypes();
$newItemtype = (string) ($params['new_itemtype'] ?? $old->getType());
if (!in_array($newItemtype, $manageable, true)) {
   $newItemtype = $old->getType();
}
$new = isset($params['new_items_id']) ? Assetsign::resolveReadableItem($newItemtype, (int) $params['new_items_id']) : null;

if (isset($_POST['create_replacement'])) {
   $back = $selfUrl . '&' . http_build_query(['new_itemtype' => $newItemtype, 'new_items_id' => (int) ($params['new_items_id'] ?? 0)]);
   try {
      if ($new === null) {
         throw new \RuntimeException(__('Matériel introuvable.', 'assetsign'));
      }
      $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $sheet = Replacement::create($old, $new, [
         'reason'    => (int) ($_POST['reason'] ?? Replacement::REASON_OTHER),
         'states_id' => (int) ($_POST['old_states_id'] ?? 0),
         'condition' => (string) ($_POST['old_condition'] ?? ''),
         'carry'     => (array) ($_POST['carry'] ?? []),
      ]);
      // Messages techniques de la generation du PDF retires : seule la synthese a du sens.
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
      Session::addMessageAfterRedirect(sprintf(
         __('Fiche de remplacement n° %s envoyée pour signature. Le nouveau matériel sera attribué et l\'ancien restitué à la signature.', 'assetsign'),
         Assetsign::displayReference($sheet->fields)
      ));
      Html::redirect($sheet->getLinkURL());
   } catch (\RuntimeException | \InvalidArgumentException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      Html::redirect($back);
   }
}

Html::header(__('Remplacement', 'assetsign'), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, Assetsign::class);

$types = [];
foreach ($manageable as $itemtype) {
   if (is_subclass_of($itemtype, CommonDBTM::class) && $itemtype::canView()) {
      $types[$itemtype] = Assetsign::getItemtypeLabel($itemtype);
   }
}
$search = trim((string) ($params['q'] ?? ''));

TemplateRenderer::getInstance()->display('@assetsign/replacement.html.twig', [
   'self_url'     => $selfUrl,
   'form_url'     => $GLOBALS['CFG_GLPI']['root_doc'] . '/plugins/assetsign/front/replacement.php',
   'back_url'     => Assetsign::getFormURL() . '?' . http_build_query(['itemtype' => $old->getType(), 'items_id' => $old->getID()]),
   'old'          => $old,
   'summary'      => Assetsign::itemSummary($old),
   'unavailable'  => Replacement::unavailableReason($old),
   'types'        => $types,
   'new_itemtype' => $newItemtype,
   'q'            => $search,
   'candidates'   => $new === null ? Replacement::getCandidates($old, $newItemtype, $search) : [],
   'new'          => $new,
   'new_summary'  => $new !== null ? Assetsign::itemSummary($new) : null,
   'new_problem'  => $new !== null ? Replacement::newItemProblem($old, $new) : '',
   'preview'      => $new !== null ? Replacement::getPreview($old, $new) : [],
   'reasons'      => Replacement::getReasons(),
   'csrf_token'   => Session::getNewCSRFToken(),
]);

Html::footer();
