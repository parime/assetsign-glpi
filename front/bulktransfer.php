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
 * Issue #380 : passation groupee. Choix du detenteur actuel et du nouveau, apercu du materiel
 * (coche par defaut quand il peut etre transfere, sinon grise avec la raison), puis creation des
 * fiches de restitution et de remise (BulkTransfer::create(), qui controle de nouveau chaque
 * materiel).
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\BulkTransfer;

Session::checkRight(Assetsign::$rightname, UPDATE);

$fromUsersId = (int) ($_POST['from'] ?? $_GET['from'] ?? 0);
$toUsersId = (int) ($_POST['to'] ?? $_GET['to'] ?? 0);
$selfUrl = BulkTransfer::getFormURL();

if (isset($_POST['create_bulk_transfer'])) {
   $back = $selfUrl . '?' . http_build_query(['from' => $fromUsersId, 'to' => $toUsersId]);
   try {
      $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $pairs = BulkTransfer::create($fromUsersId, $toUsersId, array_map('strval', (array) ($_POST['items'] ?? [])));
      // Messages techniques de la generation des PDF retires : seule la synthese a du sens.
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
      $count = 0;
      foreach ($pairs as $pair) {
         $count += 1 + count(\GlpiPlugin\Assetsign\AssetsignItem::getForAssetsign($pair['handover']->getID()));
      }
      Session::addMessageAfterRedirect(sprintf(
         __('Passation groupée préparée : %1$d matériel(s), %2$d restitution(s) et %2$d remise(s) envoyées pour signature. L\'attribution dans GLPI changera après les deux signatures.', 'assetsign'),
         $count,
         count($pairs)
      ));
      Html::redirect(count($pairs) === 1 ? $pairs[0]['handover']->getLinkURL() : Assetsign::getSearchURL());
   } catch (\RuntimeException | \InvalidArgumentException $e) {
      Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
      Html::redirect($back);
   }
}

Html::header(__('Passation groupée', 'assetsign'), $_SERVER['PHP_SELF'], 'assets', \GlpiPlugin\Assetsign\Menu::class, Assetsign::class);

$ready = $fromUsersId > 0 && $toUsersId > 0 && $fromUsersId !== $toUsersId;
$preview = $ready ? BulkTransfer::preview($fromUsersId, $toUsersId) : ['rows' => [], 'hidden' => 0];
$groups = [];
foreach ($preview['rows'] as $row) {
   $groups[$row['entity_name']][] = $row;
}

TemplateRenderer::getInstance()->display('@assetsign/bulk_transfer.html.twig', [
   'self_url'   => $selfUrl,
   'list_url'   => Assetsign::getSearchURL(),
   'from'       => $fromUsersId,
   'to'         => $toUsersId,
   'from_name'  => $fromUsersId > 0 ? getUserName($fromUsersId) : '',
   'to_name'    => $toUsersId > 0 ? getUserName($toUsersId) : '',
   'same_user'  => $fromUsersId > 0 && $fromUsersId === $toUsersId,
   'ready'      => $ready,
   'groups'     => $groups,
   'eligible'   => count(array_filter($preview['rows'], static fn (array $r): bool => $r['reason'] === BulkTransfer::REASON_NONE)),
   'hidden'     => $preview['hidden'],
   'csrf_token' => Session::getNewCSRFToken(),
]);

Html::footer();
