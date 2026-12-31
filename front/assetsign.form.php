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

use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\PaperSignature;

$controller = new AssetsignFormController();

// Creation manuelle (Don, Vente...) : n'a pas encore d'id de remise existante,
// doit donc etre traitee AVANT la recherche par id ci-dessous (qui echouerait
// sinon avec displayNotFoundError() pour id=0).
if (isset($_POST['create_manual'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $itemtype = (string) ($_POST['itemtype'] ?? '');
    $itemsId = (int) ($_POST['items_id'] ?? 0);
    $before = Assetsign::latestIdFor($itemtype, $itemsId);
   try {
       Session::addMessageAfterRedirect($controller->createManual($_POST, $_FILES));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    // Issue #282 : depuis la page Nouvelle attribution, la fiche creee s'ouvre directement.
   if (isset($_POST['open_sheet'])) {
       Assetsign::redirectToNewSheet($itemtype, $itemsId, $before);
   }
    Html::back();
}

// Issue #370 : passation directe d'un detenteur a un autre (page Nouvelle attribution).
if (isset($_POST['create_transfer'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $itemtype = (string) ($_POST['itemtype'] ?? '');
    $itemsId = (int) ($_POST['items_id'] ?? 0);
    $before = Assetsign::latestIdFor($itemtype, $itemsId);
   try {
       Session::addMessageAfterRedirect($controller->createTransfer($_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    // La fiche de remise (la derniere creee) s'ouvre ; son encadre mene a la restitution.
    Assetsign::redirectToNewSheet($itemtype, $itemsId, $before);
    Html::back();
}

// Issue #513 : fiche d'un arrivant dont le compte GLPI n'existe pas encore.
if (isset($_POST['create_newcomer'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $newcomerUrl = null;
   try {
       $newcomerUrl = $controller->createNewcomer($_POST)->getLinkURL();
       Session::addMessageAfterRedirect(__('Fiche préparée au nom de l\'arrivant. Rattachez-la à son compte dès qu\'il existe : elle pourra alors être envoyée pour signature.', 'assetsign'));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   if ($newcomerUrl !== null) {
       Html::redirect($newcomerUrl);
   }
    Html::back();
}

$id = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);
$assetsign = new Assetsign();

// Issue #282 : sans numero de fiche, page Nouvelle attribution (recherche du materiel, bandeau
// recapitulatif, choix de l'action) pour qui peut creer une attribution.
if ($id <= 0 && $_POST === [] && Session::haveRight(Assetsign::$rightname, UPDATE)) {
    $newItem = null;
   if (isset($_GET['itemtype']) || isset($_GET['items_id'])) {
       // Materiel hors de portee (droit, entite) : introuvable, comme s'il n'existait pas.
       $newItem = Assetsign::resolveReadableItem((string) ($_GET['itemtype'] ?? ''), (int) ($_GET['items_id'] ?? 0));
      if ($newItem === null) {
          throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
   }
    // Issue #611 : destinataire proposé, depuis l'écran des dotations.
    $forUser = null;
   if (isset($_GET['for_user'])) {
       $forUser = new User();
      if (!is_scalar($_GET['for_user']) || !\GlpiPlugin\Assetsign\Compat\ReAuthentication::canReadUser($forUser, (int) $_GET['for_user'])) {
          throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
   }
    Html::header(Assetsign::shortTypeName(1), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, Assetsign::class);
    Assetsign::showNewAttribution((string) ($_GET['q'] ?? ''), $newItem, $forUser);
    Html::footer();
    return;
}

if ($id <= 0 && $_POST === []) {
    Assetsign::redirectToListWithHint(Assetsign::class, __('Une fiche se crée depuis le matériel : en lui attribuant un utilisateur, ou depuis son onglet Attributions (don, vente, destruction).', 'assetsign'));
}

if (!$assetsign->getFromDB($id) || !$assetsign->can($id, READ)) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// Issue #571 : actions aussi proposées sur chaque ligne de la liste. Une fiche d'une entité parente
// peut être lisible sans être modifiable : le droit est vérifié sur CETTE fiche, pas seulement sur
// le plugin.
if (array_intersect_key($_POST, ['relance' => 1, 'copy_link' => 1, 'cancel_request' => 1, 'update_handed_over' => 1, 'save_return_check' => 1, 'save_accessory_return' => 1, 'attach_newcomer' => 1, 'external_send' => 1, 'external_code' => 1, 'external_revoke' => 1]) !== [] && !$assetsign->can($id, UPDATE)) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

// Bloc de la fiche à rouvrir au retour, que l'action réussisse ou non.
\GlpiPlugin\Assetsign\SheetBlocks::remember($id, $_POST);

// Issue #369 : photo de l'etat des lieux de CETTE fiche (droit de lecture et entite verifies
// ci-dessus ; une photo d'une autre fiche est introuvable).
if (isset($_GET['photo'])) {
    \GlpiPlugin\Assetsign\ConditionPhoto::send($assetsign, (int) $_GET['photo']);
    return;
}

if (isset($_POST['add_condition_photos'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $result = $controller->addConditionPhotos($assetsign, $_FILES);
   if ($result['added'] > 0) {
       Session::addMessageAfterRedirect(sprintf(_n('%d photo ajoutée.', '%d photos ajoutées.', $result['added'], 'assetsign'), $result['added']));
   }
   foreach ($result['errors'] as $message) {
       Session::addMessageAfterRedirect($message, false, ERROR);
   }
    Html::redirect($assetsign->getLinkURL() . '#assetsign-photos');
}

if (isset($_POST['delete_condition_photo'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       \GlpiPlugin\Assetsign\ConditionPhoto::removeFromSheet($assetsign, (int) $_POST['delete_condition_photo']);
       $assetsign->refreshDamageAnnotationPdf();
       Session::addMessageAfterRedirect(__('Photo supprimée.', 'assetsign'));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::redirect($assetsign->getLinkURL() . '#assetsign-photos');
}

// Issue #163 : apercu du brouillon tel qu'il partira (PDF genere a la volee, rien n'est enregistre).
if (isset($_GET['preview_draft'])) {
    Session::checkRight(Assetsign::$rightname, READ);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="apercu-feuille-' . $assetsign->getID() . '.pdf"');
    echo $assetsign->renderDraftPreviewPdf();
    return;
}

// Issue #276 : version papier a signer a la main (fiche pre-remplie + etat des lieux, ou etat des
// lieux seul). Rien n'est signe : l'impression est seulement tracee (fiche, historique du materiel).
if (isset($_GET['paper_pdf'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $variant = $_GET['paper_pdf'] === PaperSignature::VARIANT_CONDITION ? PaperSignature::VARIANT_CONDITION : PaperSignature::VARIANT_FORM;
    $paperPdf = null;
   try {
       $paperPdf = PaperSignature::renderPdf($assetsign, $variant, (int) Session::getLoginUserID());
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
   if ($paperPdf === null) {
       Html::redirect($assetsign->getLinkURL());
   }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . ($variant === PaperSignature::VARIANT_CONDITION ? 'etat-des-lieux-' : 'version-papier-') . $assetsign->getID() . '.pdf"');
    echo $paperPdf;
    return;
}

if (isset($_POST['attach_paper_scan'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->attachPaperScan($assetsign, $_POST, $_FILES));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Issue #513 : rattachement d'une fiche d'arrivant au compte choisi et confirmé.
if (isset($_POST['attach_newcomer'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->attachNewcomer($assetsign, $_POST));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
    Html::redirect($assetsign->getLinkURL());
}

// Issue #572 : personne qui remet le matériel en main propre (droit vérifié sur la fiche ci-dessus).
if (isset($_POST['update_handed_over'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->updateHandedOver($assetsign, $_POST));
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['update_draft'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->updateDraft($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['relance'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->sendReminder($assetsign));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Issue #277 : nouveau lien de signature à copier (Teams, chat), affiché une fois sur la fiche.
if (isset($_POST['copy_link'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       $assetsign->createShareableLink();
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Signature sur place (issue #152) : emet un jeton lie au technicien connecte et ouvre la page
// de signature sur son ecran, qu'il remet a la personne qui signe. Redirection HORS du try :
// seul l'echec de startInPersonSignature() doit ramener a la fiche avec un message.
if (isset($_POST['sign_in_person'])) {
    global $CFG_GLPI;

    Session::checkRight(Assetsign::$rightname, UPDATE);
    $inPersonToken = null;
   try {
       $inPersonToken = $assetsign->startInPersonSignature((int) Session::getLoginUserID());
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
       Html::back();
   }
    Html::redirect($CFG_GLPI['root_doc'] . '/plugins/assetsign/front/sign.php?t=' . urlencode($inPersonToken));
}

// Issue #506 : signature du technicien de la fiche. Droit READ sur la fiche (verifie plus haut) ;
// seul le technicien de la fiche peut signer, controle par TechnicianSignature::sign().
if (isset($_POST['technician_sign'])) {
    Session::checkRight(Assetsign::$rightname, READ);
   try {
       Session::addMessageAfterRedirect($controller->signAsTechnician($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Issue #506 : technicien indisponible. Droit UPDATE (meme controle que les autres modifications
// de la fiche), revérifié sur la fiche par TechnicianSignature::canManage().
if (isset($_POST['technician_reassign'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->reassignTechnician($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['technician_cancel'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->cancelAwaitingTechnician($assetsign));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['cancel_request'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->cancelRequest($assetsign));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Issue #553 : signature à distance sans compte GLPI (droit de modification vérifié sur la fiche).
if (array_intersect_key($_POST, ['external_send' => 1, 'external_code' => 1, 'external_revoke' => 1]) !== []) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       $message = $controller->externalSignature($assetsign, $_POST);
      if ($message !== '') {
          Session::addMessageAfterRedirect(htmlescape($message));
      }
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
    Html::redirect($assetsign->getLinkURL() . '#assetsign-external-signature');
}

if (isset($_POST['delegate_signature'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->delegateSignature($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['revoke_delegation'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->revokeDelegation($assetsign));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['add_accessory'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->addAccessory($assetsign, $_POST);
    $controller->reopenConfirmationIfAsked($assetsign, $_POST);
    Html::back();
}

if (isset($_POST['remove_accessory'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->removeAccessory($assetsign, $_POST);
    Html::back();
}

// Issue #170 : envoi ou abandon d'un brouillon (fenetre de confirmation, onglet du materiel, fiche).
if (isset($_POST['send_draft'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->sendDraft($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['discard_draft'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->discardDraft($assetsign));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Issue #183 : rattacher la feuille a un ticket du beneficiaire.
if (isset($_POST['link_ticket'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->linkTicket($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Issue #178 : controle du retour du materiel remis avec.
if (isset($_POST['save_return_check'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->saveReturnCheck($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Issue #431 : accessoires rendus ou non sur une restitution.
if (isset($_POST['save_accessory_return'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->saveAccessoryReturn($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

// Issue #166 : objets du parc GLPI remis avec le materiel.
if (isset($_POST['add_inventoried_item'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    [$message, $isError] = $controller->addInventoriedItem($assetsign, $_POST);
    Session::addMessageAfterRedirect($message, false, $isError ? ERROR : INFO);
    $controller->reopenConfirmationIfAsked($assetsign, $_POST);
    Html::back();
}

// Issue #557 : licences logicielles et consommables.
if (array_intersect_key($_POST, ['add_supply' => 1, 'remove_supply' => 1, 'assign_supplies' => 1, 'save_supply_return' => 1]) !== []) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       [$message, $isWarning] = match (true) {
           isset($_POST['add_supply'])      => $controller->addSupply($assetsign, $_POST),
           isset($_POST['remove_supply'])   => $controller->removeSupply($assetsign, $_POST),
           isset($_POST['assign_supplies']) => [$controller->assignSupplies($assetsign), false],
           default                          => [$controller->saveSupplyReturn($assetsign, $_POST), false],
       };
      if ($message !== '') {
          Session::addMessageAfterRedirect(htmlescape($message), false, $isWarning ? WARNING : INFO);
      }
   } catch (\RuntimeException $e) {
       Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
    $controller->reopenConfirmationIfAsked($assetsign, $_POST);
    Html::back();
}

if (isset($_POST['add_connected_items'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    Session::addMessageAfterRedirect($controller->addConnectedItems($assetsign));
    Html::back();
}

if (isset($_POST['remove_inventoried_item'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->removeInventoriedItem($assetsign, $_POST);
    Html::back();
}

if (isset($_POST['update_observations'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->updateObservations($assetsign, $_POST);
    Html::back();
}

if (isset($_POST['update_vente_details'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->updateVenteDetails($assetsign, $_POST);
    Html::back();
}

if (isset($_POST['update_don_details'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->updateDonDetails($assetsign, $_POST);
    Html::back();
}

if (isset($_POST['update_destruction_details'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->updateDestructionDetails($assetsign, $_POST);
    Html::back();
}

// Issue #193 : pret temporaire (date de retour prevue, vide = attribution definitive).
if (isset($_POST['update_loan'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
   try {
       Session::addMessageAfterRedirect($controller->updateLoan($assetsign, $_POST));
   } catch (\Throwable $e) {
       Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
   }
    Html::back();
}

if (isset($_POST['update_kit'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->updateKit($assetsign, $_POST);
    $controller->reopenConfirmationIfAsked($assetsign, $_POST);
    Html::back();
}

if (isset($_POST['submit_checklist'])) {
    Session::checkRight(Assetsign::$rightname, UPDATE);
    $controller->updateChecklist($assetsign, $_POST);
    Html::back();
}

Session::checkRight(Assetsign::$rightname, READ);

Html::header(Assetsign::shortTypeName(1), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, Assetsign::class);

$assetsign->showForm($id);

Html::footer();
