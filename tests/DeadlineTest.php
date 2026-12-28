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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Deadline;
use GlpiPlugin\Assetsign\DeadlineLogic;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Token;

/**
 * Issue #374 : calendrier des échéances. Chaque source (prêt, lien de signature, campagne, départ,
 * fin de compte, garantie) dans le mois et les entités actives seulement, droits de chaque source,
 * filtres, affichage échappé et vue vide expliquée. Aucun libellé traduit n'est comparé.
 */
final class DeadlineTest extends AssetsignTestCase
{
    /** Mois lointain : aucune donnée de l'instance de test ne s'y trouve. */
   private const MONTH = '2031-05';

    /** @var array<string, mixed> */
   private array $savedSession = [];

   private int $entityA = 0;
   private int $entityB = 0;
   private int $technician = 0;

    /** @var array<string, array<string, int>> identifiants par entité (« A », « B ») */
   private array $ids = [];

   protected function setUp(): void {
       parent::setUp();
      foreach (['glpiactiveentities', 'glpiactiveentities_string', 'glpiactive_entity', 'glpiactiveprofile'] as $key) {
          $this->savedSession[$key] = $_SESSION[$key] ?? null;
      }
   }

   protected function tearDown(): void {
      foreach ($this->savedSession as $key => $value) {
         if ($value === null) {
             unset($_SESSION[$key]);
         } else {
             $_SESSION[$key] = $value;
         }
      }
       parent::tearDown();
   }

   private function activate(int ...$entities): void {
       $_SESSION['glpiactiveentities'] = $entities;
       $_SESSION['glpiactiveentities_string'] = implode(',', $entities);
       $_SESSION['glpiactive_entity'] = $entities[0];
   }

   private function computer(int $entity, string $name, int $usersId = 0): int {
       global $DB;

       $id = $this->createTestComputer($entity, $name)->getID();
       // Affectation directe en base : pas de fiche créée par le hook du plugin.
       $DB->update('glpi_computers', ['users_id' => $usersId, 'users_id_tech' => $this->technician], ['id' => $id]);
       return $id;
   }

    /** @param array<string, mixed> $fields */
   private function sheet(int $entity, int $computer, int $usersId, int $status, array $fields = []): int {
       global $DB;

       $DB->insert(Assetsign::getTable(), $fields + [
           'entities_id' => $entity, 'itemtype' => 'Computer', 'items_id' => $computer, 'users_id' => $usersId,
           'users_id_tech' => $this->technician, 'type' => Assetsign::TYPE_HANDOVER, 'status' => $status,
           'date_creation' => date('Y-m-d H:i:s'),
       ]);
       return (int) $DB->insertId();
   }

    /** Une échéance de chaque type dans chaque entité, toutes en mai 2031. */
   private function scenario(): void {
       global $DB;

       $this->entityA = $this->createTestEntity(0, 'PHPUnit Echeances A');
       $this->entityB = $this->createTestEntity(0, 'PHPUnit Echeances B');
       $this->technician = $this->createTestUser('Fictif', 'TechEcheances');
       $this->activate($this->entityA);

      foreach (['A' => $this->entityA, 'B' => $this->entityB] as $suffix => $entity) {
          Config::upsertForEntity($entity, ['manage_Computer' => 1]);
          $borrower = $this->createTestUser('Fictif', 'Emprunteur' . $suffix);
          $leaving = $this->createTestUser('Fictif', 'Partant' . $suffix);
          $ending = $this->createTestUser('Fictif', 'FinContrat' . $suffix);
          $DB->update('glpi_users', ['end_date' => self::MONTH . '-20 18:00:00', 'entities_id' => $entity], ['id' => $ending]);
          // Profil dans son entité : sa fiche est lisible, le lien y mène.
          $DB->insert('glpi_profiles_users', ['users_id' => $ending, 'profiles_id' => 1, 'entities_id' => $entity, 'is_recursive' => 0]);
          $ids = ['borrower' => $borrower, 'leaving' => $leaving, 'ending' => $ending];

          $ids['loan_pc'] = $this->computer($entity, 'PHPUNIT-ECH-PRET-' . $suffix, $borrower);
          $ids['loan'] = $this->sheet($entity, $ids['loan_pc'], $borrower, Assetsign::STATUS_SIGNED, ['loan_until' => self::MONTH . '-05']);

          $ids['link_pc'] = $this->computer($entity, 'PHPUNIT-ECH-LIEN-' . $suffix);
          $ids['link'] = $this->sheet($entity, $ids['link_pc'], $borrower, Assetsign::STATUS_SENT);
          $sheet = new Assetsign();
          $sheet->getFromDB($ids['link']);
          Token::createForAssetsign($sheet, 30);
          $DB->update(Token::getTable(), ['date_expiration' => self::MONTH . '-12 09:30:00'], ['plugin_assetsign_assetsigns_id' => $ids['link']]);

          $DB->insert(Campaign::getTable(), [
              'name' => 'PHPUNIT-ECH-CAMPAGNE-' . $suffix, 'entities_id' => $entity, 'is_recursive' => 0,
              'status' => CampaignLogic::CAMPAIGN_OPEN, 'date_deadline' => self::MONTH . '-25', 'users_id' => $this->technician,
          ]);
          $ids['campaign'] = (int) $DB->insertId();
         foreach ([$borrower => CampaignLogic::ATTESTATION_PENDING, $leaving => CampaignLogic::ATTESTATION_CONFIRMED] as $usersId => $status) {
             $DB->insert(Attestation::getTable(), [
                 'entities_id' => $entity, 'users_id' => $usersId, 'plugin_assetsign_campaigns_id' => $ids['campaign'], 'status' => $status,
             ]);
         }

          $DB->insert(Departure::getTable(), [
              'entities_id' => $entity, 'users_id' => $leaving, 'users_id_tech' => $this->technician,
              'status' => DepartureLogic::STATUS_OPEN, 'date_departure' => self::MONTH . '-28',
          ]);
          $ids['departure'] = (int) $DB->insertId();

          $ids['ending_pc'] = $this->computer($entity, 'PHPUNIT-ECH-FIN-' . $suffix, $ending);

          $ids['warranty_pc'] = $this->computer($entity, 'PHPUNIT-ECH-GARANTIE-' . $suffix);
          $DB->insert('glpi_infocoms', [
              'itemtype' => 'Computer', 'items_id' => $ids['warranty_pc'], 'entities_id' => $entity,
              'warranty_date' => '2028-05-10', 'warranty_duration' => 36,
          ]);
          $this->ids[$suffix] = $ids;
      }
   }

    /**
     * @param list<array<string, mixed>> $events
     * @return array<string, string> intitulé => type
     */
   private function kinds(array $events): array {
       return array_column($events, 'kind', 'title');
   }

   public function testEveryKindOfTheMonthInTheActiveEntityOnly(): void {
       $this->scenario();

       $events = Deadline::collect(self::MONTH);
       $leavingName = getUserName($this->ids['A']['leaving']);
       $endingName = getUserName($this->ids['A']['ending']);
       $this->assertSame([
           'PHPUNIT-ECH-PRET-A'     => DeadlineLogic::KIND_LOAN,
           'PHPUNIT-ECH-GARANTIE-A' => DeadlineLogic::KIND_WARRANTY,
           'PHPUNIT-ECH-LIEN-A'     => DeadlineLogic::KIND_LINK,
           $endingName              => DeadlineLogic::KIND_ACCOUNT_END,
           'PHPUNIT-ECH-CAMPAGNE-A' => DeadlineLogic::KIND_CAMPAIGN,
           $leavingName             => DeadlineLogic::KIND_DEPARTURE,
       ], $this->kinds($events), 'triées par date ; rien de l\'entité B');

       $byKind = array_column($events, null, 'kind');
       $this->assertSame(self::MONTH . '-05', $byKind[DeadlineLogic::KIND_LOAN]['date']);
       $this->assertSame(self::MONTH . '-12', $byKind[DeadlineLogic::KIND_LINK]['date'], 'heure retirée');
       $this->assertSame(self::MONTH . '-10', $byKind[DeadlineLogic::KIND_WARRANTY]['date'], '10 mai 2028 + 36 mois');
       $this->assertSame(self::MONTH . '-20', $byKind[DeadlineLogic::KIND_ACCOUNT_END]['date']);
       $this->assertStringEndsWith('assetsign.form.php?id=' . $this->ids['A']['loan'], $byKind[DeadlineLogic::KIND_LOAN]['url']);
       $this->assertStringEndsWith('assetsign.form.php?id=' . $this->ids['A']['link'], $byKind[DeadlineLogic::KIND_LINK]['url']);
       $this->assertStringEndsWith('campaign.form.php?id=' . $this->ids['A']['campaign'], $byKind[DeadlineLogic::KIND_CAMPAIGN]['url']);
       $this->assertStringEndsWith('departure.form.php?id=' . $this->ids['A']['departure'], $byKind[DeadlineLogic::KIND_DEPARTURE]['url']);
       $this->assertStringContainsString('id=' . $this->ids['A']['warranty_pc'], $byKind[DeadlineLogic::KIND_WARRANTY]['url']);
       $this->assertStringContainsString('forcetab=Infocom', $byKind[DeadlineLogic::KIND_WARRANTY]['url'], 'onglet de la garantie');
       $this->assertStringContainsString('id=' . $this->ids['A']['ending'], $byKind[DeadlineLogic::KIND_ACCOUNT_END]['url'], 'fiche de la personne');
       $this->assertSame(getUserName($this->ids['A']['borrower']), $byKind[DeadlineLogic::KIND_LOAN]['person']);
      foreach ($events as $event) {
          $this->assertSame($this->entityA, $event['entities_id'], $event['kind']);
      }
       $this->assertSame(0, $byKind[DeadlineLogic::KIND_ACCOUNT_END]['users_id_tech']);
       $this->assertSame($this->technician, $byKind[DeadlineLogic::KIND_WARRANTY]['users_id_tech']);

       // Autre mois : rien.
       $this->assertSame([], Deadline::collect('2031-06'));

       // Entité B seule active : seulement ses échéances.
       $this->activate($this->entityB);
       $titles = array_keys($this->kinds(Deadline::collect(self::MONTH)));
       $this->assertContains('PHPUNIT-ECH-PRET-B', $titles);
       $this->assertNotContains('PHPUNIT-ECH-PRET-A', $titles);
       $this->assertCount(6, $titles);
   }

   public function testFinishedThingsAreLeftOut(): void {
       global $DB;
       $this->scenario();
       $a = $this->ids['A'];

       // Prêt rendu (matériel désaffecté), feuille signée (lien inutile), campagne close, départ
       // signé, compte en fin de contrat avec un départ préparé, matériel retiré du parc.
       $DB->update('glpi_computers', ['users_id' => 0], ['id' => $a['loan_pc']]);
       $DB->update(Assetsign::getTable(), ['status' => Assetsign::STATUS_SIGNED], ['id' => $a['link']]);
       $DB->update(Campaign::getTable(), ['status' => CampaignLogic::CAMPAIGN_CLOSED], ['id' => $a['campaign']]);
       $DB->update(Departure::getTable(), ['status' => DepartureLogic::STATUS_SIGNED], ['id' => $a['departure']]);
       $DB->insert(Departure::getTable(), ['entities_id' => $this->entityA, 'users_id' => $a['ending'], 'status' => DepartureLogic::STATUS_OPEN]);
       $retired = $this->createTestState('PHPUnit Echeances retire');
       Config::upsertForEntity($this->entityA, ['manage_Computer' => 1, 'retired_states' => [(string) $retired]]);
       $DB->update('glpi_computers', ['states_id' => $retired], ['id' => $a['warranty_pc']]);

       $this->assertSame([], Deadline::collect(self::MONTH));
   }

   public function testEntityAndTechnicianFilters(): void {
       global $DB;
       $this->scenario();
       $this->activate($this->entityA, $this->entityB);

       $all = Deadline::collect(self::MONTH);
       $this->assertCount(12, $all);
       $this->assertSame([$this->entityA], Deadline::entityFilter($this->entityA));
       $this->assertNull(Deadline::entityFilter(-1), 'toutes les entités actives');
       $this->assertNull(Deadline::entityFilter(0), 'entité non active : filtre ignoré');
       $this->assertCount(6, DeadlineLogic::filter($all, Deadline::entityFilter($this->entityB), 0));
       $this->assertEqualsCanonicalizing([$this->entityA, $this->entityB], array_keys(Deadline::entityChoices()));

       $this->assertSame([$this->technician], array_keys(Deadline::technicianChoices($all)));
       $other = $this->createTestUser('Fictif', 'AutreTech');
       $DB->update(Departure::getTable(), ['users_id_tech' => $other], ['id' => $this->ids['B']['departure']]);
       $all = Deadline::collect(self::MONTH);
       $this->assertCount(2, Deadline::technicianChoices($all));
       $mine = DeadlineLogic::filter($all, null, $this->technician);
       $this->assertCount(9, $mine, 'ni le départ de l\'autre technicien ni les fins de compte (sans technicien)');
   }

   public function testEachSourceKeepsItsRights(): void {
       $this->scenario();

       $_SESSION['glpiactiveprofile']['user'] = 0;
       $this->assertNotContains(DeadlineLogic::KIND_ACCOUNT_END, array_column(Deadline::collect(self::MONTH), 'kind'), 'lecture des utilisateurs exigée');
       $_SESSION['glpiactiveprofile']['user'] = READ;

       $_SESSION['glpiactiveprofile']['infocom'] = 0;
       $this->assertNotContains(DeadlineLogic::KIND_WARRANTY, array_column(Deadline::collect(self::MONTH), 'kind'), 'lecture des fiches financières exigée');
       $_SESSION['glpiactiveprofile']['infocom'] = READ;

       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = 0;
       $this->assertFalse(Deadline::getMenuContent());
       $this->assertSame([], Deadline::collect(self::MONTH));

       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
       $menu = Deadline::getMenuContent();
       $this->assertIsArray($menu);
       $this->assertSame('/plugins/assetsign/front/deadline.php', $menu['page']);
   }

   public function testDeadlinesArePublishedInTheGlpiPlanningOfTheirTechnician(): void {
       global $CFG_GLPI;
       $this->scenario();

       $this->assertContains(Deadline::class, $CFG_GLPI['planning_types'], 'filtre « Échéances » du planning');
       $view = ['who' => $this->technician, 'whogroup' => 0, 'planning_type' => Deadline::class,
           'begin' => self::MONTH . '-01 00:00:00', 'end' => '2031-06-01 00:00:00'];
       $items = Deadline::populatePlanning($view);
       $this->assertSame(
           [DeadlineLogic::KIND_LOAN, DeadlineLogic::KIND_WARRANTY, DeadlineLogic::KIND_LINK, DeadlineLogic::KIND_CAMPAIGN, DeadlineLogic::KIND_DEPARTURE],
           array_column($items, 'kind'),
           'entité active seulement, sans les fins de compte (sans technicien)'
       );
      foreach ($items as $item) {
          $this->assertSame(Deadline::class, $item['itemtype']);
          $this->assertFalse($item['editable']);
          $this->assertStringEndsWith(' 00:00:00', $item['begin']);
          $this->assertSame(86400, strtotime($item['end']) - strtotime($item['begin']), 'journée entière');
          $this->assertSame($item['id'], $item[Deadline::getForeignKeyField()]);
          $this->assertNotSame('', $item['event_type_color'], 'couleur du filtre, ou couleur par défaut');
      }
       $this->assertSame(self::MONTH . '-05 00:00:00', $items[0]['begin']);
       $this->assertStringEndsWith('assetsign.form.php?id=' . $this->ids['A']['loan'], $items[0]['url']);

       // Autre technicien, groupe, recherche de disponibilités, période sans échéance : rien.
       $this->assertSame([], Deadline::populatePlanning(['who' => $this->ids['A']['borrower']] + $view));
       $this->assertSame([], Deadline::populatePlanning(['who' => 0, 'whogroup' => 1] + $view));
       $this->assertSame([], Deadline::populatePlanning(['who' => $this->technician, 'whogroup' => 0, 'begin' => $view['begin'], 'end' => $view['end']]));
       $this->assertSame([], Deadline::populatePlanning(['begin' => '2031-06-01 00:00:00', 'end' => '2031-07-01 00:00:00'] + $view));
       $this->assertSame([], Deadline::populateNotPlanned($view));
       // Export iCal : adresses complètes.
       $ical = Deadline::populatePlanning(['genical' => true] + $view);
       $this->assertCount(5, $ical);

       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = 0;
       $this->assertFalse(Deadline::canView());
       $this->assertSame([], Deadline::populatePlanning($view));
   }

   public function testPlanningItemIsEscaped(): void {
       $html = Deadline::displayPlanningItem([
           'kind' => DeadlineLogic::KIND_LOAN, 'icon' => 'ti ti-arrow-back-up', 'overdue' => true,
           'name' => "<svg/onload=alert('xss-canary')>", 'content' => '<b>detail</b>',
       ], 2, 'in', true);
       $this->assertStringNotContainsString('<svg', $html);
       $this->assertStringNotContainsString('<b>', $html);
       $this->assertStringContainsString('data-deadline-planning="' . DeadlineLogic::KIND_LOAN . '"', $html);
       $this->assertStringContainsString('&lt;b&gt;detail', $html, 'détail dans l\'infobulle');
       $this->assertStringContainsString('bg-danger-subtle', $html, 'en retard');
   }

    /** @return array<string, mixed> variables du gabarit, comme front/deadline.php */
   private function templateVars(array $events, int $total): array {
       return [
           'month' => self::MONTH, 'month_label' => Deadline::monthLabel(self::MONTH), 'weekdays' => Deadline::weekdayLabels(),
           'weeks' => DeadlineLogic::weeks(self::MONTH, self::MONTH . '-15'), 'by_day' => DeadlineLogic::byDay($events),
           'events' => $events, 'counts' => DeadlineLogic::countByKind($events), 'kind_labels' => Deadline::getKindLabels(),
           'styles' => DeadlineLogic::styles(), 'kinds' => [], 'total' => $total, 'entity_choices' => [], 'entities_id' => -1,
           'technician_choices' => Deadline::technicianChoices($events), 'users_id_tech' => 0, 'self_url' => '/d.php',
           'prev_url' => '/d.php?month=2031-04', 'next_url' => '/d.php?month=2031-06', 'today_url' => '/d.php',
           'is_current_month' => false, 'show_entity' => false,
       ];
   }

   public function testPageIsEscapedAndLinksEveryDeadline(): void {
       global $DB;
       $this->scenario();
       $canary = "<svg/onload=alert('xss-canary')>";
       $DB->update('glpi_computers', ['name' => $canary], ['id' => $this->ids['A']['loan_pc']]);
       $DB->update(Campaign::getTable(), ['name' => $canary], ['id' => $this->ids['A']['campaign']]);

       $events = Deadline::forDisplay(Deadline::collect(self::MONTH), self::MONTH . '-15');
       $html = TemplateRenderer::getInstance()->render('@assetsign/deadline_calendar.html.twig', $this->templateVars($events, count($events)));

       $this->assertStringNotContainsString($canary, $html);
       $this->assertStringContainsString('&lt;svg/onload=alert(', $html);
       $this->assertSame(6, substr_count($html, 'data-deadline-event='), 'une pastille par échéance dans la grille');
       $this->assertSame(6, substr_count($html, 'data-deadline-row='), 'une ligne par échéance dans la liste');
      foreach ($events as $event) {
          $this->assertStringContainsString('href="' . htmlescape($event['url']) . '"', $html, $event['kind']);
      }
       $this->assertStringContainsString('data-deadline-day="' . self::MONTH . '-05"', $html);
       $this->assertStringContainsString('data-deadline-overdue="1"', $html, 'prêt du 5, vu le 15 : en retard');
       $this->assertSame(1, substr_count($html, 'data-deadline-overdue="1"'), 'garantie et lien passés : pas « en retard »');
       $this->assertStringContainsString('name="kinds[]" value="' . DeadlineLogic::KIND_WARRANTY . '"', $html);
       $this->assertStringContainsString('<form method="get"', $html, 'filtres en lecture seule');
       $this->assertStringNotContainsString('data-deadline-empty', $html);
   }

   public function testABusyDayShowsFourDeadlinesAndPointsToTheList(): void {
       $events = [];
      foreach (range(1, 6) as $n) {
          $events[] = ['kind' => DeadlineLogic::KIND_WARRANTY, 'date' => self::MONTH . '-11', 'title' => 'PC ' . $n, 'person' => '',
              'detail' => '', 'url' => '/front/computer.form.php?id=' . $n, 'entities_id' => 0, 'users_id_tech' => 0];
      }
       $html = TemplateRenderer::getInstance()->render(
           '@assetsign/deadline_calendar.html.twig',
           $this->templateVars(Deadline::forDisplay($events, self::MONTH . '-15'), 6)
       );
       $this->assertSame(4, substr_count($html, 'data-deadline-event='));
       $this->assertStringContainsString('data-deadline-more="2"', $html);
       $this->assertStringContainsString('href="#assetsign-deadline-list"', $html);
       $this->assertStringContainsString('id="assetsign-deadline-list"', $html);
       $this->assertSame(6, substr_count($html, 'data-deadline-row='), 'toutes dans la liste');
   }

   public function testEmptyMonthAndEmptyFilterAreExplained(): void {
       $html = TemplateRenderer::getInstance()->render('@assetsign/deadline_calendar.html.twig', $this->templateVars([], 0));
       $this->assertStringContainsString('data-deadline-empty="month"', $html);
       $this->assertStringNotContainsString('assetsign-deadline-grid', $html);
       $this->assertStringContainsString('href="/d.php?month=2031-06"', $html, 'lien vers le mois suivant');

       $html = TemplateRenderer::getInstance()->render('@assetsign/deadline_calendar.html.twig', $this->templateVars([], 3));
       $this->assertStringContainsString('data-deadline-empty="filters"', $html);
       $this->assertStringContainsString('assetsign-deadline-grid', $html);
   }
}
