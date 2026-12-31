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
 * "Mes documents a signer" (issue #150) : documents qui attendent la signature de l'utilisateur
 * connecte, quel que soit son profil ou ses droits sur le plugin - seuls SES documents sont
 * listes (cf. PendingSignatures). Point d'entree pour les utilisateurs sans adresse e-mail, qui
 * ne recoivent jamais le lien de signature : bandeau de la page d'accueil et entree du bandeau
 * principal de l'interface simplifiee (issue #523, HelpdeskMenu).
 *
 * POST "sign" : emet un lien de signature pour l'utilisateur connecte et redirige vers
 * front/sign.php, qui refait lui-meme tous les controles d'identite (SignController).
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\CampaignQueue;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\HelpdeskMenu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\MyEquipment;
use GlpiPlugin\Assetsign\OfficeConfirmation;
use GlpiPlugin\Assetsign\PendingSignatures;
use GlpiPlugin\Assetsign\ReportRouting;
use GlpiPlugin\Assetsign\SignedDocuments;
use GlpiPlugin\Assetsign\TeamSpace;

global $CFG_GLPI;

Session::checkLoginUser();

$usersId = (int) Session::getLoginUserID();
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/mysignatures.php';

// Issue #194 : PDF signe d'une feuille dont l'utilisateur connecte est le beneficiaire (sans droit
// necessaire sur le materiel ni sur les documents GLPI).
if (isset($_GET['pdf'])) {
    MyEquipment::sendSignedPdf((int) $_GET['pdf'], $usersId);
    exit;
}

// Issue #494 : document signé (feuille, attestation, charte, récapitulatif de départ) de
// l'utilisateur connecté, ou d'une personne de ses entités pour un technicien qui a le droit de
// lecture du plugin (onglet « Attributions » de la fiche Utilisateur). Sinon : introuvable.
if (isset($_GET['doc'])) {
    SignedDocuments::send((string) $_GET['doc'], (int) ($_GET['id'] ?? 0), $usersId);
    exit;
}

// Issue #194 : signaler un probleme sur son materiel = un ticket lie au materiel.
// Issue #479 : comportement réglé par entité (ticket direct, désactivé, Catalogue de services).
$reportEntity = (int) Session::getActiveEntity();
$reportMode = ReportRouting::modeForEntity($reportEntity);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['report_problem'])) {
   try {
      if ($reportMode === ReportRouting::MODE_DISABLED) {
          throw new \RuntimeException(__('Le signalement depuis « Mon matériel » est désactivé : contactez le service informatique.', 'assetsign'));
      }
      if ($reportMode !== ReportRouting::MODE_TICKET) {
          Html::redirect(MyEquipment::reportRedirectUrl(
              $usersId,
              (string) ($_POST['item'] ?? ''),
              (string) ($_POST['problem'] ?? ''),
              $reportEntity
          ));
      }
       $ticketsId = MyEquipment::reportProblem(
           $usersId,
           (string) ($_POST['item'] ?? ''),
           (string) ($_POST['problem'] ?? ''),
           (string) ($_POST['description'] ?? '')
       );
       Session::addMessageAfterRedirect(htmlescape(sprintf(__('Votre signalement est enregistré (ticket n° %d). Le service informatique va vous recontacter.', 'assetsign'), $ticketsId)));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
    Html::redirect($selfUrl);
}

// Issue #517 : signer une charte depuis « Mes chartes informatiques » (sans campagne en cours :
// signature à la demande de la révision en vigueur).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sign_charter'])) {
   try {
       $attestation = Charter::startSelfSignature((int) ($_POST['charters_id'] ?? 0), $usersId);
       Html::redirect($attestation->getUrl());
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
       Html::redirect($selfUrl . '#assetsign-my-charters');
   }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sign'])) {
   try {
       $token = PendingSignatures::createSigningToken((int) ($_POST['id'] ?? 0), $usersId);
       Html::redirect($CFG_GLPI['root_doc'] . '/plugins/assetsign/front/sign.php?t=' . urlencode($token));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
       Html::redirect($selfUrl);
   }
}

// Issue #517 : lecture d'une charte qui concerne l'utilisateur connecté (texte saisi dans le
// plugin, ou charte historique). Un article ou un document s'ouvre dans GLPI, avec ses droits.
$charterView = null;
if (isset($_GET['charter'])) {
   foreach (Charter::statusForUser($usersId) as $row) {
      if ($row['id'] === (int) $_GET['charter']) {
          $charterView = $row;
      }
   }
    $charter = new Charter();
   if ($charterView === null || !$charter->getFromDB($charterView['id'])) {
       throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   if (in_array($charter->getSource(), [Charter::SOURCE_KNOWBASE, Charter::SOURCE_DOCUMENT], true)) {
      if ($charterView['read_url'] === '') {
          throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
       Html::redirect($charterView['read_url']);
   }
}

// Issue #573 : suivi d'une campagne par son responsable, sans droit sur AssetSign. Une campagne dont
// la personne n'est pas (ou plus) responsable, ou hors de ses entités, est introuvable.
$managedCampaign = null;
if (isset($_GET['campaign']) || isset($_POST['campaign']) || isset($_POST['close_campaign'])) {
    $campaignId = (int) ($_POST['close_campaign'] ?? $_POST['campaign'] ?? $_GET['campaign']);
    $managedCampaign = new Campaign();
   if (!$managedCampaign->getFromDB($campaignId) || !$managedCampaign->canBeFollowedBy($usersId)) {
       throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['close_campaign'])) {
      try {
          $managedCampaign->closeAsManager($usersId);
          Session::addMessageAfterRedirect(htmlescape(__('Campagne clôturée : les attestations ne peuvent plus être modifiées.', 'assetsign')));
      } catch (\RuntimeException $e) {
          Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      }
       Html::redirect($selfUrl . '?campaign=' . $campaignId);
   }
   // Issue #587 : ajouter, ignorer, réintégrer une personne, synchroniser la liste.
   if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['people_action'])) {
      try {
          Session::addMessageAfterRedirect(htmlescape((new CampaignPeople($managedCampaign))->handle($_POST)));
      } catch (\Glpi\Exception\Http\AccessDeniedHttpException $e) {
         throw $e;
      } catch (\RuntimeException $e) {
          Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      }
       Html::redirect($selfUrl . '?campaign=' . $campaignId);
   }
}

$title = __('Mon matériel et mes documents', 'assetsign');
$isHelpdesk = Session::getCurrentInterface() === 'helpdesk';
if ($isHelpdesk) {
    // Issue #523 : secteur = clé de l'entrée du bandeau, pour la surligner.
    Html::helpHeader($title, HelpdeskMenu::MENU_KEY);
} else {
    // Issue #392 : interface standard, page rangée sous l'entrée du plugin (fil d'Ariane
    // « Parc > AssetSign »), comme les autres écrans d'usage.
    Html::header($title, $selfUrl, 'assets', \GlpiPlugin\Assetsign\Menu::class);
}

if ($charterView !== null) {
    TemplateRenderer::getInstance()->display('@assetsign/charter_view.html.twig', [
        'charter'    => $charter->fields,
        'safe_html'  => $charter->getContentHtml((int) $charter->fields['entities_id']),
        'can_sign'   => $charterView['state'] !== Charter::STATE_SIGNED,
        'sign_url'   => $charterView['sign_url'],
        'back_url'   => $selfUrl . '#assetsign-my-charters',
        'action'     => $selfUrl,
        'csrf_token' => Session::getNewCSRFToken(),
    ]);
   if ($isHelpdesk) {
       Html::helpFooter();
   } else {
       Html::footer();
   }
    return;
}

if ($managedCampaign !== null) {
    $lines = CampaignLogic::toHandleFirst($managedCampaign->getReportLines());
    TemplateRenderer::getInstance()->display('@assetsign/my_campaign.html.twig', [
        'campaign'         => $managedCampaign->fields,
        'is_charter'       => $managedCampaign->isCharter(),
        // Issue #670 : des nombres et des statuts, jamais les lieux ni les commentaires.
        'office'           => $managedCampaign->isOffice() ? OfficeConfirmation::summary($lines) : null,
        'is_open'          => $managedCampaign->isOpen(),
        'is_past_deadline' => CampaignLogic::isPastDeadline($managedCampaign->fields['date_deadline'], time()),
        'can_close'        => $managedCampaign->canBeClosedByManager(),
        'stats'            => $managedCampaign->getStats(),
        'lines'            => $lines,
        'status_labels'    => Attestation::getStatusLabels(),
        'people'           => (new CampaignPeople($managedCampaign))->viewData(isset($_GET['sync']), isset($_GET['sync_items'])),
        'progress'         => CampaignQueue::progress($managedCampaign->getID()),
        'back_url'         => $selfUrl . '#assetsign-my-campaigns',
        'action'           => $selfUrl,
        'csrf_token'       => Session::getNewCSRFToken(),
    ]);
   if ($isHelpdesk) {
       Html::helpFooter();
   } else {
       Html::footer();
   }
    return;
}

$types = Assetsign::getTypes();
$rows = [];
foreach (PendingSignatures::forUser($usersId) as $pending) {
    $assetsign = $pending['assetsign'];
    $item = $assetsign->getTargetItem();
    $rows[] = [
        'id'          => (int) $assetsign->getID(),
        'type'        => $types[(int) $assetsign->fields['type']] ?? '',
        // Issue #536 : un compte rendu d'intervention porte sur un ticket, pas sur un matériel.
        'item'        => (int) $assetsign->fields['type'] === Assetsign::TYPE_INTERVENTION
            ? sprintf('%s %d - %s', __('Ticket', 'assetsign'), (int) ($item['id'] ?? 0), (string) ($item['name'] ?? ''))
            : (string) ($item['name'] ?? ''),
        'serial'      => (string) ($item['serial'] ?? ''),
        'date_sent'   => $assetsign->fields['date_sent'],
        'technician'  => getUserName((int) $assetsign->fields['users_id_tech']),
        'is_cosigner' => $pending['role'] === PendingSignatures::ROLE_COSIGNER,
        'is_delegate' => (int) $assetsign->fields['delegated_users_id'] === $usersId,
        'beneficiary' => getUserName((int) $assetsign->fields['users_id']),
    ];
}

// Issue #506 : fiches qui attendent la signature du technicien connecte, signees depuis la fiche.
foreach (PendingSignatures::technicianSheetsForUser($usersId) as $assetsign) {
    $item = $assetsign->getTargetItem();
    $rows[] = [
        'id'            => 0,
        'type'          => $types[(int) $assetsign->fields['type']] ?? '',
        'item'          => (string) ($item['name'] ?? ''),
        'serial'        => (string) ($item['serial'] ?? '') !== '' ? sprintf(__('N° de série : %s', 'assetsign'), $item['serial']) : '',
        'date_sent'     => $assetsign->fields['date_sent'],
        'technician'    => getUserName((int) $assetsign->fields['users_id_tech']),
        'is_cosigner'   => false,
        'is_delegate'   => false,
        'is_technician' => true,
        'beneficiary'   => getUserName((int) $assetsign->fields['users_id']),
        'departure_url' => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/assetsign.form.php?id=' . (int) $assetsign->getID() . '#assetsign-technician-signature',
    ];
}

// Issue #157 : un dossier de depart = une seule ligne, signee depuis la page du dossier.
foreach (PendingSignatures::openDeparturesForUser($usersId) as $departure) {
    $lines = $departure->getItemLines();
    $rows[] = [
        'id'            => 0,
        'type'          => __('Restitution de départ', 'assetsign'),
        'item'          => sprintf(_n('%d matériel', '%d matériels', count($lines), 'assetsign'), count($lines)),
        'serial'        => implode(', ', array_column($lines, 'name')),
        'date_sent'     => $departure->fields['date_creation'],
        'technician'    => getUserName((int) $departure->fields['users_id_tech']),
        'is_cosigner'   => false,
        'is_delegate'   => false,
        'beneficiary'   => '',
        'departure_url' => $departure->getSignUrl(),
    ];
}

// Issue #158 : attestations annuelles de detention en attente.
foreach (PendingSignatures::pendingAttestationsForUser($usersId) as $attestation) {
    $items = $attestation->getItems();
    $campaign = $attestation->getCampaign();
    $isCharter = $campaign?->isCharter() ?? false;
    // Issue #670 : le lieu de la fiche, au lieu d'une liste de matériel.
    $isOffice = $campaign?->isOffice() ?? false;
    $officeName = $isOffice ? OfficeConfirmation::rawName((new OfficeConfirmation($attestation))->currentLocationId()) : '';
    $rows[] = [
        'id'            => 0,
        'type'          => match (true) {
            $campaign?->isTerms() ?? false => __('Conditions particulières', 'assetsign'),
            $isCharter                     => __('Charte informatique', 'assetsign'),
            $isOffice                      => __('Confirmation du bureau', 'assetsign'),
            default                        => _n('Attestation de détention', 'Attestations de détention', 1, 'assetsign'),
        },
        'item'          => $isCharter || $isOffice ? (string) $campaign->fields['name'] : sprintf(_n('%d matériel', '%d matériels', count($items), 'assetsign'), count($items)),
        'serial'        => $isOffice ? $officeName : implode(', ', array_column($items, 'name')),
        'is_answer'     => $isOffice,
        'date_sent'     => $attestation->fields['date_creation'],
        'technician'    => $campaign !== null ? getUserName((int) $campaign->fields['users_id']) : '',
        'is_cosigner'   => false,
        'is_delegate'   => false,
        'beneficiary'   => '',
        'departure_url' => $attestation->getUrl(),
    ];
}

TemplateRenderer::getInstance()->display('@assetsign/my_signatures.html.twig', [
    'title'      => __('Mes documents à signer', 'assetsign'),
    // Issue #336 : encadré « À quoi sert cette page ? ».
    'help'       => MenuSection::myEquipmentHelp(),
    'rows'       => $rows,
    // Issue #323 : matériel à renvoyer (colis, dépôt, main propre).
    'returns'        => \GlpiPlugin\Assetsign\ReturnShipment::forBeneficiary($usersId),
    'returns_action' => \GlpiPlugin\Assetsign\ReturnShipment::actionUrl(),
    // Issue #569 : « Mon équipe », si le compte connecté est le responsable de quelqu'un.
    'team_count' => count(TeamSpace::members($usersId)),
    'team_url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/myteam.php',
    // Issue #194
    'equipment'     => MyEquipment::forSelfService($usersId),
    // Issue #649
    'equipment_profile' => MyEquipment::equipmentProfile($usersId),
    'problem_types' => MyEquipment::getProblemTypes(),
    'can_report'    => match ($reportMode) {
        ReportRouting::MODE_DISABLED => false,
        ReportRouting::MODE_TICKET   => Session::haveRight(Ticket::$rightname, CREATE),
        default                      => true,
    },
    'report_mode'   => $reportMode,
    // Issue #494 : tous les documents signés de l'utilisateur connecté.
    'signed_documents' => SignedDocuments::forUser($usersId),
    // Issue #573 : campagnes dont l'utilisateur connecté est responsable.
    'campaigns'        => array_map(static fn (Campaign $campaign): array => [
        'id'            => (int) $campaign->getID(),
        'name'          => (string) $campaign->fields['name'],
        'date_deadline' => $campaign->fields['date_deadline'],
        'is_open'       => $campaign->isOpen(),
        'stats'         => $campaign->getStats(),
    ], Campaign::managedBy($usersId)),
    // Issue #517 : chartes informatiques qui concernent l'utilisateur connecté.
    'charters'         => Charter::statusForUser($usersId),
    'action'     => $selfUrl,
    'csrf_token' => Session::getNewCSRFToken(),
]);

if ($isHelpdesk) {
    Html::helpFooter();
} else {
    Html::footer();
}
