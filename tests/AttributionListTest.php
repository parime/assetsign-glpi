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

namespace GlpiPlugin\Assetsign\Tests;

use GlpiPlugin\Assetsign\Assetsign;

/**
 * Issue #571 : liste des attributions sans tableau en double. Ouverture sur les fiches en attente,
 * repli sur la liste complete, actions sur les lignes, limitees au droit et a l'entite.
 */
class AttributionListTest extends AssetsignTestCase
{
    /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       unset($_SESSION['glpisearch'][Assetsign::class], $_SESSION['assetsign_list_fallback'], $_SESSION['assetsign_shared_link']);
       $this->clearAwaitingSignatureAssetsigns();
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       \Search::$output_type = \Search::HTML_OUTPUT;
       parent::tearDown();
   }

   private function entityWithSheet(int $status = Assetsign::STATUS_SENT): Assetsign {
       $entity = $this->createTestEntity(0, 'PHPUnit Liste ' . uniqid());
       $this->activeEntities([$entity]);
       return $this->createBareAssetsign($entity, Assetsign::TYPE_HANDOVER, $status);
   }

    /** @param list<int> $entities */
   private function activeEntities(array $entities): void {
       $_SESSION['glpiactiveentities'] = $entities;
       $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
       $_SESSION['glpiparententities'] = [0];
       $_SESSION['glpiparententities_string'] = "'0'";
   }

   private function home(array $params = []): string {
       ob_start();
       Assetsign::showHome($params);
       return (string) ob_get_clean();
   }

    /** Colonne d'une ligne telle que le moteur de recherche la demande. */
   private function actions(Assetsign $sheet, array $overrides = []): string {
       return (string) Assetsign::getSpecificValueToDisplay(
           'id',
           $overrides + $sheet->fields,
           ['searchopt' => ['id' => Assetsign::SEARCH_OPTION_ACTIONS]]
       );
   }

   public function testListOpensOnPendingSheets(): void {
       $this->entityWithSheet();

       $params = Assetsign::withDefaultFilter(['start' => 0]);

       $this->assertSame(['AND'], array_column($params['criteria'], 'link'), 'Un seul groupe, combine aux autres filtres.');
       $group = $params['criteria'][0]['criteria'];
       $this->assertSame(Assetsign::STATUSES_LISTED_AS_PENDING, array_column($group, 'value'));
       $this->assertSame(['AND', 'OR', 'OR', 'OR'], array_column($group, 'link'));
       $this->assertSame(0, $params['start']);
       $this->assertSame(1, substr_count($this->home($params), 'aria-current="true"'));
   }

   public function testAnExplicitFilterIsNeverReplaced(): void {
       $this->entityWithSheet();
      foreach ([['criteria' => [['field' => 14]]], ['metacriteria' => []], ['reset' => 'reset'], ['savedsearches_id' => 3]] as $params) {
          $this->assertSame($params, Assetsign::withDefaultFilter($params));
      }
       $_SESSION['glpisearch'][Assetsign::class] = ['criteria' => []];
       $this->assertSame([], Assetsign::withDefaultFilter([]), 'La derniere recherche de la session est gardee.');
   }

   public function testDefaultSavedSearchOfTheUserIsKept(): void {
       global $DB;
       $this->entityWithSheet();
       $users_id = (int) \Session::getLoginUserID();
       $DB->insert('glpi_savedsearches', ['name' => 'PHPUnit', 'itemtype' => Assetsign::class, 'users_id' => $users_id, 'is_private' => 1, 'query' => 'criteria[0][field]=5&criteria[0][searchtype]=equals&criteria[0][value]=4']);
       $DB->insert('glpi_savedsearches_users', ['users_id' => $users_id, 'itemtype' => Assetsign::class, 'savedsearches_id' => $DB->insertId()]);

       $this->assertSame([], Assetsign::withDefaultFilter([]));
   }

   public function testWithoutPendingSheetTheWholeListIsShownWithAnExplanation(): void {
       $signed = $this->entityWithSheet(Assetsign::STATUS_SIGNED);

       $this->assertSame([], Assetsign::withDefaultFilter([]));
       $html = $this->home();
       $this->assertStringContainsString('assetsign-none-pending', $html);

       // Le repli n'est pas un choix : des qu'une fiche attend, la liste s'ouvre de nouveau dessus.
       $_SESSION['glpisearch'][Assetsign::class] = ['criteria' => [['link' => 'AND', 'field' => 'view', 'searchtype' => 'contains', 'value' => '']]];
       $this->createBareAssetsign((int) $signed->fields['entities_id'], Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
       $this->assertArrayHasKey('criteria', Assetsign::withDefaultFilter([]));
   }

   public function testAnEmptyPendingFilterOffersTheWholeList(): void {
       $this->entityWithSheet(Assetsign::STATUS_SIGNED);

       $pending = $this->home(['criteria' => Assetsign::statusCriteria(Assetsign::STATUSES_LISTED_AS_PENDING)]);
       $other = $this->home(['criteria' => [['field' => 4, 'searchtype' => 'equals', 'value' => 2]]]);

       $this->assertStringContainsString('assetsign-none-pending', $pending);
       $this->assertStringContainsString('btn btn-sm btn-primary', $pending);
       $this->assertStringNotContainsString('assetsign-none-pending', $other);
       $this->assertStringNotContainsString('aria-current', $other, 'Une autre recherche ne met aucun compteur en evidence.');
   }

   public function testRowActionsFollowTheStatus(): void {
       $sent = $this->actions($this->entityWithSheet());
       $this->assertStringContainsString('name="copy_link"', $sent);
       $this->assertStringContainsString('name="relance"', $sent);
       $this->assertStringContainsString('name="cancel_request"', $sent);
       $this->assertStringContainsString('form="assetsign-row-actions"', $sent);

       $draft = $this->actions($this->entityWithSheet(Assetsign::STATUS_DRAFT));
       $this->assertStringContainsString('name="discard_draft"', $draft);
       $this->assertStringNotContainsString('name="cancel_request"', $draft, 'Un brouillon n\'a qu\'une seule sortie.');

       $cosign = $this->actions($this->entityWithSheet(Assetsign::STATUS_AWAITING_COSIGNATURE));
       $this->assertStringContainsString('name="relance"', $cosign);
       $this->assertStringNotContainsString('name="cancel_request"', $cosign);

       $this->assertSame('<span></span>', $this->actions($this->entityWithSheet(Assetsign::STATUS_SIGNED)));
       $departure = $this->actions($this->entityWithSheet(), ['plugin_assetsign_departures_id' => 12]);
       $this->assertStringContainsString('departure.form.php?id=12', $departure);
       $this->assertStringNotContainsString('<button', $departure);
   }

   public function testRowActionsNeedTheRightAndTheEntityAndAScreen(): void {
       $sheet = $this->entityWithSheet();

       \Search::$output_type = \Search::CSV_OUTPUT;
       $this->assertSame('<span></span>', $this->actions($sheet), 'Pas de boutons dans un export.');
       \Search::$output_type = \Search::HTML_OUTPUT;

       $entities = $_SESSION['glpiactiveentities'];
       $this->activeEntities([0]);
       $this->assertSame('<span></span>', $this->actions($sheet), 'Fiche hors des entites actives.');
       $this->activeEntities($entities);

       $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = READ;
       $this->assertSame('<span></span>', $this->actions($sheet));
   }

   public function testItemColumnShowsAnEscapedNameAndALinkOnlyWhenReadable(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Liste materiel');
       $this->activeEntities([$entity]);
       $computer = $this->createTestComputer($entity, '<b>PC liste</b>');
       $values = ['itemtype' => 'Computer', 'items_id' => $computer->getID()];

       $readable = (string) Assetsign::getSpecificValueToDisplay('items_id', $values);
       $this->activeEntities([0]);
       $hidden = (string) Assetsign::getSpecificValueToDisplay('items_id', $values);

       $this->assertStringContainsString('computer.form.php?id=' . $computer->getID(), $readable);
       $this->assertStringNotContainsString('<b>', $readable);
       $this->assertStringNotContainsString('<a ', $hidden);
   }

   public function testANewLinkIsShownOnceAboveTheList(): void {
       $sheet = $this->entityWithSheet();
       $url = $sheet->createShareableLink();

       $first = $this->home();
       $second = $this->home();

       $this->assertStringContainsString(htmlspecialchars($url), $first);
       $this->assertStringContainsString('assetsign-copy-link-btn', $first);
       $this->assertStringNotContainsString('assetsign-shared-link', $second);
   }

   public function testActionsColumnIsAddedOnceToExistingViews(): void {
       global $DB;
       $where = ['itemtype' => Assetsign::class];
       $DB->delete('glpi_displaypreferences', $where);
      foreach ([[0, 15, 1], [0, 3, 2], [2, 5, 4]] as [$user, $num, $rank]) {
          $DB->insert('glpi_displaypreferences', $where + ['num' => $num, 'rank' => $rank, 'users_id' => $user, 'interface' => 'central']);
      }
       $add = new \ReflectionMethod(Assetsign::class, 'addActionsColumnToDisplayPreferences');
       \Config::deleteConfigurationValues('plugin:assetsign', ['attributions_actions_column']);
       $add->invoke(null);
       $add->invoke(null);

       $views = [];
      foreach ($DB->request(['FROM' => 'glpi_displaypreferences', 'WHERE' => $where, 'ORDER' => 'rank']) as $row) {
          $views[$row['users_id']][] = (int) $row['num'];
      }
       $this->assertSame([15, 3, Assetsign::SEARCH_OPTION_ACTIONS], $views[0]);
       $this->assertSame([5, 3, Assetsign::SEARCH_OPTION_ACTIONS], $views[2]);
   }

   public function testListRendersThroughTheSearchEngine(): void {
      foreach (Assetsign::STATUSES_LISTED_AS_PENDING as $status) {
          $this->entityWithSheet($status);
      }
       $sheet = $this->entityWithSheet();

       $data = \Search::getDatas(Assetsign::class, Assetsign::withDefaultFilter([]), [3, Assetsign::SEARCH_OPTION_ACTIONS]);

       $this->assertSame(1, $data['data']['totalcount']);
       $cell = $data['data']['rows'][0][Assetsign::class . '_' . Assetsign::SEARCH_OPTION_ACTIONS]['displayname'];
       $this->assertStringContainsString('assetsign.form.php?id=' . $sheet->getID(), $cell);
   }
}
