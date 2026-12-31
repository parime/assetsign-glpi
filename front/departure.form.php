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
 * Issue #157 : dossier de départ d'un salarié : consultation, signature groupée de la restitution
 * de tout son matériel (par la personne elle-même, ou sur place sur l'écran du technicien),
 * relance, annulation, PDF récapitulatif. Préparation manuelle depuis l'onglet Assetsign du compte
 * utilisateur (POST « prepare »).
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Badge;
use GlpiPlugin\Assetsign\BadgeWatch;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\StaffEntity;

global $CFG_GLPI;

Session::checkLoginUser();

$usersId = (int) Session::getLoginUserID();
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.form.php';

if (isset($_POST['prepare'])) {
   Session::checkRight(Profile::RIGHT_ASSETSIGN, UPDATE);
   // Issue #522 : même contrôle que GLPI pour lire la fiche de la personne (droit « Utilisateurs :
   // Lire », entités de ses habilitations), et non plus l'accès à son entité par défaut, souvent la
   // racine. Le dossier est créé dans une entité de la personne visible du technicien
   // (StaffEntity::forRecord()) : une personne hors de son périmètre reste refusée.
   $leavingUser = new User();
   if (!$leavingUser->getFromDB((int) ($_POST['users_id'] ?? 0))) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   $denialReason = StaffEntity::denialReason($leavingUser);
   if ($denialReason !== null) {
      $exception = new \Glpi\Exception\Http\AccessDeniedHttpException();
      $exception->setMessageToDisplay($denialReason);
      throw $exception;
   }
   // Messages techniques de Document::add() (« Création du répertoire PDF/… », un par PDF
   // généré) retirés : seul le message de synthèse ci-dessous a du sens pour l'utilisateur.
   $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
   $departure = Departure::prepareFor((int) ($_POST['users_id'] ?? 0), DepartureLogic::TRIGGER_MANUAL);
   $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
   if ($departure === null) {
      Session::addMessageAfterRedirect(__('Aucun matériel géré par assetsign n\'est affecté à cette personne : rien à restituer.', 'assetsign'), false, WARNING);
      Html::back();
   }
   Session::addMessageAfterRedirect(sprintf(
      __('Départ préparé : %d matériel(s) à restituer, l\'utilisateur est invité à signer.', 'assetsign'),
      count($departure->getChildren())
   ));
   Html::redirect($selfUrl . '?id=' . $departure->getID());
}

$departure = new Departure();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id <= 0 && $_POST === []) {
   \GlpiPlugin\Assetsign\Assetsign::redirectToListWithHint(Departure::class, __('Un départ se prépare depuis la fiche de la personne, onglet Attributions (bouton « Départ de la personne »).', 'assetsign'));
}
if ($id <= 0 || !$departure->getFromDB($id)) {
   throw new \Glpi\Exception\Http\NotFoundHttpException();
}
$isLeavingUser = (int) $departure->fields['users_id'] === $usersId;
// can() et non le seul droit global : il verifie aussi l'entite du dossier, sinon tout gestionnaire
// pourrait consulter, relancer, annuler ou faire signer sur place le depart d'une autre entite.
$canRead = $departure->can($id, READ);
$canManage = $departure->can($id, UPDATE);
if (!$isLeavingUser && !$canRead) {
   throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
$config = Config::getForEntity((int) $departure->fields['entities_id']);
$canSignInPerson = $canManage && !$isLeavingUser && !empty($config->fields['enable_in_person_signature']);

if (isset($_GET['pdf'])) {
   $document = new Document();
   if (!$document->getFromDB((int) $departure->fields['document_id_summary'])) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
   header('Content-Type: application/pdf');
   header('Content-Disposition: inline; filename="' . basename((string) $document->fields['filename']) . '"');
   readfile($path);
   exit;
}

if (isset($_POST['sign'])) {
   try {
      if (empty($_POST['consent'])) {
         throw new \RuntimeException(__('Merci de cocher la case de confirmation avant de signer.', 'assetsign'));
      }
      $witness = null;
      if (!$isLeavingUser) {
         if (!$canSignInPerson) {
            throw new \RuntimeException(__('Vous n\'êtes pas autorisé à signer ce départ.', 'assetsign'));
         }
         $witness = $usersId;
      }
      $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $departure->sign((string) ($_POST['signature'] ?? ''), [
         'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
         'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
      ], $witness);
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
      Session::addMessageAfterRedirect(__('Restitution signée. Merci !', 'assetsign'));
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::redirect($selfUrl . '?id=' . $id);
}

if (isset($_POST['remind']) || isset($_POST['cancel'])) {
   if (!$canManage) {
      throw new \Glpi\Exception\Http\AccessDeniedHttpException();
   }
   try {
      if (isset($_POST['remind'])) {
         $departure->sendReminderNow();
         Session::addMessageAfterRedirect(__('Relance envoyée.', 'assetsign'));
      } else {
         $departure->cancel();
         Session::addMessageAfterRedirect(__('Départ annulé, ses fiches en attente aussi.', 'assetsign'));
      }
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::redirect($selfUrl . '?id=' . $id);
}

$title = Departure::shortTypeName(1);
$isHelpdesk = Session::getCurrentInterface() === 'helpdesk';
if ($isHelpdesk) {
   Html::helpHeader($title);
} else {
   Html::header($title, $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, \GlpiPlugin\Assetsign\Departure::class);
}

// Issue #268 : numéro d'un badge d'accès, lu seulement avec le droit de lire le badge.
$lines = array_map(
   static fn (array $line): array => Badge::maskUnlessReadable($line, $line['itemtype'], $line['items_id']),
   $departure->getItemLines()
);
TemplateRenderer::getInstance()->display('@assetsign/departure_form.html.twig', [
   'departure'          => $departure->fields,
   'user_name'          => getUserName((int) $departure->fields['users_id']),
   'tech_name'          => getUserName((int) $departure->fields['users_id_tech']),
   // Issue #569 : responsable qui a déclaré le départ.
   'declared_by'        => (int) ($departure->fields['users_id_requester'] ?? 0) > 0 ? getUserName((int) $departure->fields['users_id_requester']) : '',
   'trigger_label'      => Departure::getTriggerLabels()[(int) $departure->fields['trigger_type']] ?? '',
   'status_label'       => Departure::getStatusLabels()[(int) $departure->fields['status']] ?? '',
   'is_open'            => $departure->isOpen(),
   'lines'              => $lines,
   // Issue #557 : licences rendues ; celles qui restent affectées, pour l'équipe seulement.
   'licenses'           => \GlpiPlugin\Assetsign\SheetSupply::getForDeparture($departure),
   'can_see_licenses'   => $canManage && SoftwareLicense::canView(),
   // Issue #268 : badges à rendre et accès à retirer.
   'badges'             => BadgeWatch::forDeparture($departure),
   'badge_action'       => Badge::getUrl(),
   // Issue #323 : retour à distance de tout le dossier.
   'return_shipment'    => \GlpiPlugin\Assetsign\ReturnShipment::getDisplayData($departure),
   'signed_count'       => count(array_filter($lines, static fn (array $l): bool => in_array($l['status'], \GlpiPlugin\Assetsign\Assetsign::STATUSES_SIGNED, true))),
   'is_leaving_user'    => $isLeavingUser,
   'can_manage'         => $canManage,
   'can_sign_in_person' => $canSignInPerson,
   'show_item_links'    => $canRead,
   'summary_url'        => (int) $departure->fields['document_id_summary'] > 0 ? $selfUrl . '?id=' . $id . '&pdf=1' : null,
   'assetsign_url'      => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/assetsign.form.php?id=',
   'action'             => $selfUrl,
   'list_url'           => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/departure.php',
   'csrf_token'         => Session::getNewCSRFToken(),
]);

if ($isHelpdesk) {
   Html::helpFooter();
} else {
   Html::footer();
}
