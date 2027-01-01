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
 * Issue #158 : création d'une campagne d'attestation de détention (formulaire sans id), suivi
 * d'une campagne (taux de réponse, écarts, non-répondants), relance, clôture, exports CSV/PDF.
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\CampaignManagers;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\CampaignQueue;
use GlpiPlugin\Assetsign\CampaignScope;
use GlpiPlugin\Assetsign\Compat\ReAuthentication;
use GlpiPlugin\Assetsign\FloorPlan;
use GlpiPlugin\Assetsign\OfficeConfirmation;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Security\CsvCell;

global $CFG_GLPI;

Session::checkRight(Profile::RIGHT_ASSETSIGN, READ);
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign.form.php';

// Issue #224 : re-signature de la nouvelle version de la charte, par les seuls signataires d'une
// ancienne version.
if (isset($_POST['launch_resign'])) {
   Session::checkRight(Profile::RIGHT_ASSETSIGN, UPDATE);
   $launchEntityId = (int) ($_POST['entities_id'] ?? Session::getActiveEntity());
   if (!Session::haveAccessToEntity($launchEntityId)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   try {
      $campaign = Campaign::launch(Campaign::resignInput($launchEntityId, (int) ($_POST['charters_id'] ?? 0)));
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      Html::back();
   }
   if ($campaign === null) {
      Session::addMessageAfterRedirect(__('La campagne n\'a pas pu être créée.', 'assetsign'), false, ERROR);
      Html::back();
   }
   Session::addMessageAfterRedirect(htmlescape($campaign->launchMessage()));
   Html::redirect($selfUrl . '?id=' . $campaign->getID());
}

// Le compte des personnes concernées (appel AJAX de js/campaign/audience.js) lit le formulaire comme le lancement.
if (isset($_POST['launch']) || isset($_POST['count_people'])) {
   Session::checkRight(Profile::RIGHT_ASSETSIGN, UPDATE);
   // entities_id vient du formulaire : jamais une entite hors du perimetre de la session (meme
   // controle que front/config.php et front/preview.php).
   $launchEntityId = (int) ($_POST['entities_id'] ?? Session::getActiveEntity());
   if (!Session::haveAccessToEntity($launchEntityId)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   // Issue #636 : groupes et profils à inclure et à exclure, contrôlés par CampaignScope.
   $launchInput = array_intersect_key($_POST, CampaignScope::LISTS) + [
      'name'          => (string) ($_POST['name'] ?? ''),
      'type'          => (int) ($_POST['type'] ?? CampaignLogic::TYPE_HOLDING),
      'charters_id'   => (int) ($_POST['charters_id'] ?? 0),
      'entities_id'   => $launchEntityId,
      'is_recursive'  => !empty($_POST['is_recursive']),
      'users_id_manager' => CampaignManagers::fromInput($_POST['users_id_manager'] ?? 0),
      'date_deadline' => (string) ($_POST['date_deadline'] ?? ''),
   ];
   if (isset($_POST['count_people'])) {
      header('Content-Type: application/json; charset=UTF-8');
      try {
         $people = Campaign::countPeopleToInvite($launchInput);
         echo json_encode(['message' => Campaign::audienceMessage($people), 'is_empty' => $people === 0]);
      } catch (\RuntimeException $e) {
         echo json_encode(['message' => $e->getMessage(), 'is_empty' => true]);
      }
      return;
   }
   try {
      $campaign = Campaign::launch($launchInput);
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      Html::back();
   }
   if ($campaign === null) {
      Session::addMessageAfterRedirect(__('La campagne n\'a pas pu être créée.', 'assetsign'), false, ERROR);
      Html::back();
   }
   Session::addMessageAfterRedirect(htmlescape($campaign->launchMessage()));
   Html::redirect($selfUrl . '?id=' . $campaign->getID());
}

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$campaign = new Campaign();
if ($id > 0 && !$campaign->getFromDB($id)) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
// can() verifie aussi l'entite de la campagne : sans lui, l'id suffisait a consulter/exporter le
// rapport (noms, commentaires, ecarts) ou a relancer/cloturer la campagne d'une autre entite.
if ($id > 0 && !$campaign->can($id, READ)) {
   throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

if ($id > 0 && (isset($_POST['remind']) || isset($_POST['close']))) {
   if (!$campaign->can($id, UPDATE)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   if (isset($_POST['remind'])) {
      Session::addMessageAfterRedirect(htmlescape($campaign->remindMessage($campaign->remindPending())));
   } else {
      $campaign->close();
      Session::addMessageAfterRedirect(__('Campagne clôturée : les attestations ne peuvent plus être modifiées.', 'assetsign'));
   }
   Html::redirect($selfUrl . '?id=' . $id);
}

// Issue #633 : la page ouverte fait avancer les envois, par petits lots (appel AJAX de
// js/campaign/progress.js) ; la réponse donne l'avancement. GLPI garde le jeton CSRF d'un appel AJAX.
if ($id > 0 && isset($_POST['queue_step'])) {
   if (!$campaign->can($id, UPDATE)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   header('Content-Type: application/json; charset=UTF-8');
   // Session libérée : les autres onglets de la personne restent utilisables pendant le lot.
   session_write_close();
   CampaignQueue::run(CampaignQueue::SECONDS_STEP, $id);
   echo json_encode(['progress' => CampaignQueue::progress($id)]);
   return;
}

if ($id > 0 && (isset($_POST['rename']) || isset($_POST['queue_retry']))) {
   if (!$campaign->can($id, UPDATE)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   if (isset($_POST['queue_retry'])) {
      CampaignQueue::retry($id);
   } else {
      // Issue #626 : nom de la campagne, modifiable après le lancement.
      try {
         $campaign->rename(is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
         Session::addMessageAfterRedirect(htmlescape(__('Campagne renommée.', 'assetsign')));
      } catch (\RuntimeException $e) {
         Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      }
   }
   Html::redirect($selfUrl . '?id=' . $id);
}

// Issues #573 et #696 : responsables de la campagne, nommés ou changés après le lancement.
if ($id > 0 && isset($_POST['set_manager'])) {
   if (!$campaign->can($id, UPDATE)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   try {
      $campaign->setManagers(CampaignManagers::fromInput($_POST['users_id_manager'] ?? 0));
      Session::addMessageAfterRedirect(htmlescape(__('Responsables de la campagne enregistrés.', 'assetsign')));
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::redirect($selfUrl . '?id=' . $id);
}

// Issue #587 : ajouter, ignorer, réintégrer une personne, synchroniser la liste. Droit vérifié par
// handle() : modification sur cette campagne, entité comprise, ou responsable de la campagne.
$people = new CampaignPeople($campaign);
if ($id > 0 && isset($_POST['people_action'])) {
   try {
      Session::addMessageAfterRedirect(htmlescape($people->handle($_POST)));
   } catch (\Glpi\Exception\Http\AccessDeniedHttpException $e) {
      throw $e;
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::redirect($selfUrl . '?id=' . $id);
}

// Issue #670 : appliquer à la fiche GLPI d'une personne le bureau qu'elle a proposé. Il faut le droit de
// modifier la campagne et ce compte ; GLPI 12 fait ressaisir le mot de passe avant toute modification d'un compte.
if ($id > 0 && isset($_POST['apply_office'])) {
   $office = OfficeConfirmation::inCampaign($campaign, is_scalar($_POST['apply_office']) ? (int) $_POST['apply_office'] : 0);
   if (!$campaign->can($id, UPDATE) || ($office !== null && !$office->canApply())) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   if ($office === null) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   ReAuthentication::askForUserUpdate();
   try {
      Session::addMessageAfterRedirect(htmlescape($office->apply()));
   } catch (\Glpi\Exception\Http\AccessDeniedHttpException $e) {
      throw $e;
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::redirect($selfUrl . '?id=' . $id . '#assetsign-office');
}

// Issue #573 : suppression, réservée au droit dédié (can() vérifie aussi l'entité) ; une campagne qui
// a des réponses exige la case de confirmation (Campaign::pre_deleteItem()).
if ($id > 0 && isset($_POST['purge'])) {
   if (!$campaign->can($id, PURGE)) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   if ($campaign->delete(['id' => $id, '_confirm_answers' => !empty($_POST['confirm_answers']), '_no_message' => true], true)) {
      Session::addMessageAfterRedirect(htmlescape(__('Campagne supprimée.', 'assetsign')));
      Html::redirect($CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign.php');
   }
   Html::redirect($selfUrl . '?id=' . $id);
}

$statusLabels = Attestation::getStatusLabels();
$gapLabels = Attestation::getGapLabels();

if ($id > 0 && ($_GET['export'] ?? '') === 'csv') {
   // Preuve d'audit : une ligne par personne, séparateur « ; » (Excel en français), BOM UTF-8.
   header('Content-Type: text/csv; charset=UTF-8');
   header('Content-Disposition: attachment; filename="attestations-campagne-' . $id . '.csv"');
   $out = fopen('php://output', 'w');
   fwrite($out, "\xEF\xBB\xBF");
   // Issue #670 : une confirmation de bureau a ses propres colonnes ; celles qui suivent sont communes.
   $isOffice = $campaign->isOffice();
   fputcsv($out, CsvCell::neutralizeRow([
      ...($isOffice ? OfficeConfirmation::csvHeader() : [
         __('Personne', 'assetsign'), __('Statut'), __('Matériels', 'assetsign'), __('Date de réponse', 'assetsign'),
         __('Écart', 'assetsign'), __('Commentaire', 'assetsign'), __('Ticket', 'assetsign'), __('Relances', 'assetsign'),
      ]),
      // Issue #587 : personnes ajoutées, ignorées ou réintégrées après le lancement.
      __('Modification de la liste', 'assetsign'), __('Justificatif', 'assetsign'), __('Modifié par', 'assetsign'), __('Modifié le', 'assetsign'),
   ]), ';');
   // Toutes les cellules passent par CsvCell (injection de formule) : commentaire libre de la
   // personne attestee, noms de materiels, mais aussi libelles et en-tetes.
   foreach ($campaign->getReportLines() as $line) {
      fputcsv($out, CsvCell::neutralizeRow([
         ...($isOffice ? OfficeConfirmation::csvRow($line) : [
            (string) $line['user'],
            $statusLabels[$line['status']] ?? '',
            (string) $line['items'],
            $line['date_answered'] ?? '',
            implode(', ', array_map(static fn (string $g): string => $gapLabels[$g], $line['gaps'])),
            (string) $line['comment'],
            $line['tickets_id'] > 0 ? $line['tickets_id'] : '',
            $line['reminders'],
         ]),
         $line['scope_action'],
         $line['scope_reason'],
         $line['scope_author'],
         $line['scope_date'] ?? '',
      ]), ';');
   }
   fclose($out);
   exit;
}

if ($id > 0 && ($_GET['export'] ?? '') === 'pdf') {
   $pdf = $campaign->renderReportPdf();
   header('Content-Type: application/pdf');
   header('Content-Disposition: attachment; filename="attestations-campagne-' . $id . '.pdf"');
   echo $pdf;
   exit;
}

Html::header(Campaign::getTypeName(1), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, \GlpiPlugin\Assetsign\Campaign::class);

// Issue #573 : responsables, choisis au lancement puis modifiables tant que la campagne est ouverte.
$canSetManager = $id === 0 || ($campaign->isOpen() && !$campaign->isOnDemand() && (bool) $campaign->can($id, UPDATE));
$managerDropdown = $canSetManager ? Campaign::managersDropdown(
   $id > 0 ? $campaign->managerIds() : [],
   $id > 0 ? (int) $campaign->fields['entities_id'] : (int) Session::getActiveEntity(),
   $id === 0 || !empty($campaign->fields['is_recursive']),
   696
) : '';

$launchCharters = [];
if ($id === 0) {
   foreach (\GlpiPlugin\Assetsign\Charter::forEntity(Session::getActiveEntity()) as $charter) {
      if ($charter->isConfigured(Session::getActiveEntity())) {
         $launchCharters[] = ['id' => $charter->getID(), 'name' => (string) $charter->fields['name'], 'revision' => (string) $charter->fields['revision']];
      }
   }
}

$lines = $id > 0 ? CampaignLogic::toHandleFirst($campaign->getReportLines()) : [];
TemplateRenderer::getInstance()->display('@assetsign/campaign_form.html.twig', [
   'campaign'         => $id > 0 ? $campaign->fields : null,
   'is_charter'       => $id > 0 && $campaign->isCharter(),
   // Issue #517 : chartes actives et renseignées de l'entité, au choix ; sans fiche de charte, la
   // charte historique.
   'charters'         => $launchCharters,
   'charter_ready'    => $launchCharters !== [] || Campaign::getCharterContent(Session::getActiveEntity()) !== '',
   'charter'          => $id > 0 ? $campaign->getCharter()?->fields : null,
   'is_open'          => $id > 0 && $campaign->isOpen(),
   'is_past_deadline' => $id > 0 && CampaignLogic::isPastDeadline($campaign->fields['date_deadline'], time()),
   'stats'            => $id > 0 ? $campaign->getStats() : null,
   'lines'            => $lines,
   // Issue #670 : proposée seulement si les plans des locaux sont activés dans l'entité.
   'office_ready'     => $id === 0 && FloorPlan::isEnabled((int) Session::getActiveEntity()),
   'office'           => $id > 0 && $campaign->isOffice() ? OfficeConfirmation::summary($lines) : null,
   'office_applicable' => $id > 0 && $campaign->isOffice() && $campaign->can($id, UPDATE) ? OfficeConfirmation::applicable($campaign, $lines) : [],
   'location_url'     => $CFG_GLPI['root_doc'] . '/front/location.form.php?id=',
   'can_see_location' => (bool) Location::canView(),
   'status_labels'    => $statusLabels,
   'gap_labels'       => $gapLabels,
   'can_manage'       => Session::haveRight(Profile::RIGHT_ASSETSIGN, UPDATE),
   'configuration'    => $id > 0 ? $campaign->getConfigurationSummary() : [],
   'managers'         => $id > 0 ? CampaignManagers::names($campaign->managerIds()) : [],
   'managers_without_access' => $id > 0 && $campaign->isOpen() ? CampaignManagers::names(CampaignManagers::withoutAccess($campaign)) : [],
   'versions_url'     => $id > 0 ? $campaign->versionsUrl() : '',
   'manager_dropdown' => $managerDropdown,
   'people'           => $id > 0 ? $people->viewData(isset($_GET['sync']), isset($_GET['sync_items'])) : null,
   'progress'         => $id > 0 ? CampaignQueue::progress($id) : [],
   'is_task_running'  => CampaignQueue::isTaskRunning(),
   'can_update'       => $id > 0 && (bool) $campaign->can($id, UPDATE),
   'name_max'         => Campaign::NAME_MAX,
   'history'          => $id > 0 ? $people->history() : [],
   'can_purge'        => $id > 0 && (bool) $campaign->can($id, PURGE),
   'deletion_impact'  => $id > 0 ? $campaign->getDeletionImpact() : null,
   'entity_id'        => Session::getActiveEntity(),
   'entity_name'      => Dropdown::getDropdownName('glpi_entities', Session::getActiveEntity()),
   'scope'            => $id === 0 ? CampaignScope::formData((int) Session::getActiveEntity()) : null,
   'default_deadline' => date('Y-m-d', strtotime('+30 days')),
   'action'           => $selfUrl,
   'attestation_url'  => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/attestation.form.php?id=',
   'ticket_url'       => $CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=',
   'list_url'         => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/campaign.php',
   'csrf_token'       => Session::getNewCSRFToken(),
]);

Html::footer();
