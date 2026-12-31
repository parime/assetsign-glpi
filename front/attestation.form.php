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
 * Issue #158 : réponse d'une personne à son attestation de détention : confirmer et signer, ou
 * signaler un écart (ticket ouvert à son nom). Consultation aussi pour les gestionnaires.
 *
 * Issue #670 : même page pour confirmer son bureau d'appartenance (OfficeConfirmation).
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\OfficeConfirmation;
use GlpiPlugin\Assetsign\OfficePlan;

global $CFG_GLPI;

Session::checkLoginUser();

$usersId = (int) Session::getLoginUserID();
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/attestation.form.php';
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);

$attestation = new Attestation();
if ($id <= 0 || !$attestation->getFromDB($id)) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$isHolder = (int) $attestation->fields['users_id'] === $usersId;
// can() et non le seul droit global : il verifie aussi l'entite de l'attestation (sinon tout
// gestionnaire lirait, PDF signe compris, les attestations de n'importe quelle entite via l'id).
$canRead = !$isHolder && $attestation->can($id, READ);
if (!$isHolder && !$canRead) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

if (isset($_GET['pdf'])) {
    $document = new Document();
   if (!$document->getFromDB((int) $attestation->fields['documents_id'])) {
       throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . basename((string) $document->fields['filename']) . '"');
    readfile(GLPI_DOC_DIR . '/' . $document->fields['filepath']);
    exit;
}

$isOffice = $attestation->isOffice();
$office = new OfficeConfirmation($attestation);
// Issue #670 : plan du bureau de la personne connectée, dans sa propre demande. Aucun plan ni lieu ne vient de
// la requête ; toute autre personne, gestionnaire compris, reçoit « introuvable ».
if (isset($_GET['plan'])) {
    $plan = $office->planFor($usersId)['plan'] ?? null;
   if ($plan === null) {
       throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
    $plan->send();
    exit;
}

if ($isHolder && $isOffice && (isset($_POST['confirm_office']) || isset($_POST['report_office']))) {
    $seen = is_scalar($_POST['location_seen'] ?? null) ? (int) $_POST['location_seen'] : -1;
   try {
      if (isset($_POST['confirm_office'])) {
          $office->confirm($seen);
          Session::addMessageAfterRedirect(htmlescape(__('Bureau confirmé. Merci !', 'assetsign')));
      } else {
          $office->report(
              $seen,
              is_scalar($_POST['locations_id_proposed'] ?? null) ? (int) $_POST['locations_id_proposed'] : 0,
              is_string($_POST['comment'] ?? null) ? $_POST['comment'] : ''
          );
          Session::addMessageAfterRedirect(htmlescape(__('Réponse enregistrée : un gestionnaire va vérifier votre bureau.', 'assetsign')));
      }
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
    Html::redirect($selfUrl . '?id=' . $id);
}

if ($isHolder && (isset($_POST['confirm']) || isset($_POST['report']))) {
    // Issue #628 : empreinte de la liste que la personne avait sous les yeux.
    $seen = is_string($_POST['items_seen'] ?? null) ? $_POST['items_seen'] : '';
   try {
      if (isset($_POST['confirm'])) {
         // Issue #517 : un article ou un document que la personne ne peut pas lire ne se signe pas.
         if ($attestation->isCharter() && !Charter::displayForCampaign($attestation->getCampaign())['can_view']) {
            throw new \RuntimeException(__('Vous n\'avez pas accès au contenu de cette charte : contactez le service informatique.', 'assetsign'));
         }
         if (empty($_POST['consent'])) {
            throw new \RuntimeException(__('Merci de cocher la case de confirmation avant de signer.', 'assetsign'));
         }
          $attestation->confirm((string) ($_POST['signature'] ?? ''), [
              'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
              'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
          ], $seen);
          Session::addMessageAfterRedirect(match (true) {
              $attestation->getCampaign()?->isTerms() ?? false => __('Conditions particulières signées. Merci !', 'assetsign'),
              $attestation->isCharter()                       => __('Charte informatique signée. Merci !', 'assetsign'),
              default                                         => __('Attestation signée. Merci !', 'assetsign'),
          });
      } else {
          $attestation->reportDiscrepancy(
              CampaignLogic::sanitizeGaps($_POST['gaps'] ?? []),
              (string) ($_POST['comment'] ?? ''),
              $seen
          );
          Session::addMessageAfterRedirect(__('Écart signalé : un ticket a été ouvert, le gestionnaire du parc va vous recontacter.', 'assetsign'));
      }
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
    Html::redirect($selfUrl . '?id=' . $id);
}

$isCharter = $attestation->isCharter();
// Issue #558 : nouvelle version de conditions particulières, même page que les chartes.
$isTerms = $attestation->getCampaign()?->isTerms() ?? false;
$title = match (true) {
    $isTerms   => __('Conditions particulières', 'assetsign'),
    $isCharter => __('Charte informatique', 'assetsign'),
    $isOffice  => __('Confirmation du bureau', 'assetsign'),
    default    => Attestation::shortTypeName(1),
};
$isHelpdesk = Session::getCurrentInterface() === 'helpdesk';
if ($isHelpdesk) {
    Html::helpHeader($title);
} else {
    Html::header($title, $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, \GlpiPlugin\Assetsign\Campaign::class);
}

$campaign = $attestation->getCampaign();
if ($isOffice) {
    $line = OfficeConfirmation::describeAll([$attestation->fields])[$id];
    $current = $line['current_id'];
    $shown = $office->planFor($usersId);
    $canAnswer = $isHolder && $attestation->isAnswerable();
    $rand = random_int(1, mt_getrandmax());
    TemplateRenderer::getInstance()->display('@assetsign/office_form.html.twig', [
        'attestation'   => $attestation->fields,
        'user_name'     => getUserName((int) $attestation->fields['users_id']),
        'campaign'      => $campaign?->fields,
        'is_holder'     => $isHolder,
        'is_ignored'    => (int) $attestation->fields['status'] === CampaignLogic::ATTESTATION_IGNORED,
        'office'        => $line,
        // La personne lit toujours le nom de son propre lieu.
        'current'       => $isHolder ? OfficeConfirmation::rawName($current) : $line['current'],
        'answered'      => $isHolder ? (string) $attestation->fields['location_name'] : $line['answered'],
        'proposed'      => $isHolder ? OfficeConfirmation::rawName((int) $attestation->fields['locations_id_proposed']) : $line['proposed'],
        'plan'          => $shown !== null && OfficePlan::isLocated($shown['state']) ? $shown['plan']?->fields : null,
        'points'        => \GlpiPlugin\Assetsign\FloorPlanOutlines::shape($shown['points'] ?? [])['points'],
        'plan_url'      => $selfUrl . '?id=' . $id . '&plan=' . substr((string) ($shown['plan']->fields['sha256'] ?? ''), 0, 12),
        'can_answer'    => $canAnswer,
        'dropdown_rand' => $rand,
        'location_dropdown' => $canAnswer ? $office->locationDropdown($rand) : '',
        'comment_max'   => OfficeConfirmation::COMMENT_MAX,
        'campaign_url'  => $canRead ? $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign.form.php?id=' . (int) $attestation->fields['plugin_assetsign_campaigns_id'] : '',
        'action'        => $selfUrl,
        'csrf_token'    => Session::getNewCSRFToken(),
    ]);
   if ($isHelpdesk) {
       Html::helpFooter();
   } else {
       Html::footer();
   }
    return;
}
$items = $attestation->getItemsToSign();
// Issue #517 : contenu montré selon la source de la charte et les droits du lecteur dans GLPI.
$charterDisplay = $isCharter ? Charter::displayForCampaign($campaign) : ['safe_html' => '', 'read_url' => '', 'can_view' => true];
$charterItem = $isCharter ? $campaign?->getCharter() : null;
TemplateRenderer::getInstance()->display('@assetsign/attestation_form.html.twig', [
    'attestation'   => $attestation->fields,
    'is_holder'     => $isHolder,
    // Issue #204 : charte figée au lancement, assainie à nouveau à l'affichage.
    'is_charter'        => $isCharter,
    'is_terms'          => $isTerms,
    'charter_safe_html' => $charterDisplay['safe_html'],
    'charter_read_url'  => $charterDisplay['read_url'],
    'charter_can_view'  => $charterDisplay['can_view'],
    'charter_title'     => $charterItem !== null
        ? sprintf(__('%1$s, révision %2$s', 'assetsign'), $charterItem->fields['name'], $campaign->fields['charter_revision'])
        : '',
    'user_name'     => getUserName((int) $attestation->fields['users_id']),
    'campaign_name' => $campaign !== null ? (string) $campaign->fields['name'] : '',
    'deadline'      => $campaign !== null ? $campaign->fields['date_deadline'] : null,
    'items'         => $items,
    'items_seen'    => CampaignLogic::itemsFingerprint($items),
    // Issue #631 : la personne elle-même, ou un gestionnaire qui voit l'onglet Gestion du matériel.
    'show_value'    => ($isHolder || Session::haveRight('infocom', READ)) && array_filter(array_column($items, 'purchase_label')) !== [],
    // Issue #587 : la personne ignorée ne voit ni le motif ni l'auteur, seulement qu'on n'attend rien d'elle.
    'is_ignored'    => (int) $attestation->fields['status'] === CampaignLogic::ATTESTATION_IGNORED,
    'status_label'  => $isHolder && (int) $attestation->fields['status'] === CampaignLogic::ATTESTATION_IGNORED
        ? __('Non demandée', 'assetsign')
        : (Attestation::getStatusLabels()[(int) $attestation->fields['status']] ?? ''),
    'gap_labels'    => Attestation::getGapLabels(),
    'gaps'          => CampaignLogic::sanitizeGaps(json_decode((string) ($attestation->fields['gaps'] ?? ''), true)),
    'can_answer'    => $isHolder && $attestation->isAnswerable() && $charterDisplay['can_view'],
    'pdf_url'       => (int) $attestation->fields['documents_id'] > 0 ? $selfUrl . '?id=' . $id . '&pdf=1' : null,
    // Issue #456 : le ticket peut être dans une entité où le déclarant n'a pas de profil ; le lien
    // n'est proposé qu'à qui peut l'ouvrir, le numéro reste affiché pour tous.
    'ticket_url'    => (int) $attestation->fields['tickets_id'] > 0 && (new Ticket())->can((int) $attestation->fields['tickets_id'], READ) ? $CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=' . (int) $attestation->fields['tickets_id'] : null,
    'action'        => $selfUrl,
    'csrf_token'    => Session::getNewCSRFToken(),
]);

if ($isHelpdesk) {
    Html::helpFooter();
} else {
    Html::footer();
}
