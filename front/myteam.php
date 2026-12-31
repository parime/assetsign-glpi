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
 * Issue #569 : « Mon équipe » : le responsable direct d'une personne voit son matériel actuel et ses
 * documents signés, et peut déclarer son départ. Aucun droit du plugin requis : TeamSpace vérifie à
 * chaque requête (liste, fiche, PDF, plan du bureau, départ) que la personne est bien dans l'équipe du compte
 * connecté. Toute autre personne ou tout autre document répond « introuvable ».
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\HelpdeskMenu;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\SignedDocuments;
use GlpiPlugin\Assetsign\TeamSpace;

global $CFG_GLPI;

Session::checkLoginUser();

$managerId = (int) Session::getLoginUserID();
$selfUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/myteam.php';

if (isset($_GET['doc'])) {
   SignedDocuments::stream(TeamSpace::document($managerId, (int) ($_GET['user'] ?? 0), (string) $_GET['doc'], (int) ($_GET['id'] ?? 0)));
   exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['declare_departure'])) {
   $memberId = (int) ($_POST['user'] ?? 0);
   try {
      TeamSpace::declareDeparture($managerId, $memberId, (string) ($_POST['date_departure'] ?? ''));
      Session::addMessageAfterRedirect(__s('Départ déclaré. Le service informatique le suit et la personne est invitée à signer la restitution de son matériel.', 'assetsign'));
   } catch (\Glpi\Exception\Http\NotFoundHttpException $e) {
      // Personne hors de l'équipe : page « introuvable », pas un message sur la fiche.
      throw $e;
   } catch (\RuntimeException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
   }
   Html::redirect($selfUrl . '?user=' . $memberId);
}

// Issue #668 : plan du bureau d'une personne de l'équipe, page et image contrôlées de la même façon.
$office = null;
if (isset($_GET['office'])) {
   $office = TeamSpace::office($managerId, (int) ($_GET['user'] ?? 0));
   if ($office === null) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
   if ($_GET['office'] === 'image') {
      // Jamais gardée par le navigateur : chaque affichage repasse par ce contrôle.
      $office['plan']->send('private, no-store');
      return;
   }
}

$member = null;
if (isset($_GET['user'])) {
   $member = TeamSpace::member($managerId, (int) $_GET['user']);
   if ($member === null) {
      throw new \Glpi\Exception\Http\NotFoundHttpException();
   }
}

$title = __('Mon équipe', 'assetsign');
$isHelpdesk = Session::getCurrentInterface() === 'helpdesk';
if ($isHelpdesk) {
   Html::helpHeader($title, HelpdeskMenu::MENU_KEY);
} else {
   Html::header($title, $selfUrl, 'assets', \GlpiPlugin\Assetsign\Menu::class);
}

$common = [
   'action'   => $selfUrl,
   'back_url' => $CFG_GLPI['root_doc'] . HelpdeskMenu::PAGE,
];
if ($member === null) {
   TemplateRenderer::getInstance()->display('@assetsign/my_team.html.twig', $common + [
      'help'    => MenuSection::teamHelp(),
      'members' => TeamSpace::members($managerId),
   ]);
} else if ($office !== null) {
   TemplateRenderer::getInstance()->display('@assetsign/my_team_office.html.twig', $common + [
      'member' => TeamSpace::identity($member),
      'office' => $office,
      'width'  => (int) $office['plan']->fields['width'],
      'height' => (int) $office['plan']->fields['height'],
   ]);
} else {
   TemplateRenderer::getInstance()->display('@assetsign/my_team_member.html.twig', $common + [
      'member'     => TeamSpace::identity($member),
      'equipment'  => TeamSpace::equipment($member),
      'documents'  => TeamSpace::documents($member),
      'csrf_token' => Session::getNewCSRFToken(),
   ]);
}

if ($isHelpdesk) {
   Html::helpFooter();
} else {
   Html::footer();
}
