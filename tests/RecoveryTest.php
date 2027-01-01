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
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Dashboard\CardProvider;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Recovery;
use GlpiPlugin\Assetsign\RecoveryLogic;

/**
 * Issue #507 (ISO 27001 A.5.11) : matériel à récupérer. Calcul à la volée sur les champs du cœur,
 * entités actives seulement, droits de lecture des attributions et des utilisateurs, bouton de
 * départ protégé par le jeton CSRF, affichage échappé.
 */
final class RecoveryTest extends AssetsignTestCase
{
    /** @var array<string, mixed> */
   private array $savedSession = [];

   private int $entityA = 0;
   private int $entityB = 0;

    /** @var array<string, int> */
   private array $users = [];

    /** @var array<string, int> */
   private array $items = [];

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

   private function assign(string $itemtype, int $entityId, string $name, int $usersId): int {
       global $DB;

       $item = new $itemtype();
       $id = (int) $item->add(['name' => $name, 'entities_id' => $entityId]);
       // Affectation directe en base : pas de fiche d'attribution créée par le hook du plugin.
       $DB->update($itemtype::getTable(), ['users_id' => $usersId], ['id' => $id]);
       return $id;
   }

   private function user(string $key, array $fields): int {
       global $DB;

       $id = $this->createTestUser('Fictif', 'Recup' . ucfirst($key));
       $DB->update('glpi_users', $fields + ['entities_id' => $this->entityA], ['id' => $id]);
       $DB->insert('glpi_profiles_users', [
           'users_id' => $id, 'profiles_id' => 1, 'entities_id' => $this->entityA, 'is_recursive' => 0,
       ]);
       $this->users[$key] = $id;
       return $id;
   }

    /** Deux entités ; seule A est active. Une personne par état, plus deux hors périmètre. */
   private function scenario(): void {
       global $DB;

       $this->entityB = $this->createTestEntity(0, 'PHPUnit Recuperation B');
       $this->entityA = $this->createTestEntity(0, 'PHPUnit Recuperation A');
       $_SESSION['glpiactiveentities'] = [$this->entityA];
       $_SESSION['glpiactiveentities_string'] = (string) $this->entityA;
       $_SESSION['glpiactive_entity'] = $this->entityA;
       Config::upsertForEntity($this->entityA, ['manage_Computer' => 1, 'manage_Monitor' => 1]);
       Config::upsertForEntity($this->entityB, ['manage_Computer' => 1, 'manage_Monitor' => 1]);

       $day = 86400;
       $disabled = $this->user('disabled', ['is_active' => 0]);
       $deleted = $this->user('deleted', ['is_deleted' => 1]);
       $ended = $this->user('ended', ['end_date' => date('Y-m-d H:i:s', time() - 3 * $day)]);
       $ending = $this->user('ending', ['end_date' => date('Y-m-d H:i:s', time() + 10 * $day)]);
       $far = $this->user('far', ['end_date' => date('Y-m-d H:i:s', time() + 100 * $day)]);
       $active = $this->user('active', []);

       $this->items['disabled_pc'] = $this->assign('Computer', $this->entityA, 'PHPUNIT-RECUP-PC-DESACTIVE', $disabled);
       $this->items['disabled_monitor'] = $this->assign('Monitor', $this->entityA, 'PHPUNIT-RECUP-ECRAN-DESACTIVE', $disabled);
       $this->items['deleted_pc'] = $this->assign('Computer', $this->entityA, 'PHPUNIT-RECUP-PC-SUPPRIME', $deleted);
       $this->items['ended_pc'] = $this->assign('Computer', $this->entityA, 'PHPUNIT-RECUP-PC-FIN-PASSEE', $ended);
       $this->items['ending_pc'] = $this->assign('Computer', $this->entityA, 'PHPUNIT-RECUP-PC-FIN-PROCHE', $ending);
       $this->assign('Computer', $this->entityA, 'PHPUNIT-RECUP-PC-FIN-LOINTAINE', $far);
       $this->assign('Computer', $this->entityA, 'PHPUNIT-RECUP-PC-ACTIF', $active);
       // Hors périmètre : autre entité, corbeille.
       $this->items['other_entity_pc'] = $this->assign('Computer', $this->entityB, 'PHPUNIT-RECUP-PC-ENTITE-B', $disabled);
       $trashed = $this->assign('Computer', $this->entityA, 'PHPUNIT-RECUP-PC-CORBEILLE', $disabled);
       $DB->update('glpi_computers', ['is_deleted' => 1], ['id' => $trashed]);
   }

   /**
    * @param list<array<string, mixed>> $persons
    * @return array<int, string> état par personne
    */
   private function states(array $persons): array {
       $states = [];
      foreach ($persons as $person) {
          $states[(int) $person['users_id']] = $person['state'];
      }
       return $states;
   }

   public function testListsEachAccountStateInTheActiveEntitiesOnly(): void {
       global $DB;
       $this->scenario();

       $DB->insert(Assetsign::getTable(), [
           'entities_id' => $this->entityA, 'itemtype' => 'Computer', 'items_id' => $this->items['disabled_pc'],
           'users_id' => $this->users['disabled'], 'type' => Assetsign::TYPE_HANDOVER,
           'status' => Assetsign::STATUS_SIGNED, 'date_signed' => '2026-03-04 10:00:00',
       ]);
       $DB->insert(Departure::getTable(), [
           'entities_id' => $this->entityA, 'users_id' => $this->users['ended'], 'status' => DepartureLogic::STATUS_OPEN,
       ]);
       $departureId = (int) $DB->insertId();

       $persons = Recovery::collect(30);
       $this->assertSame([
           $this->users['deleted']  => RecoveryLogic::STATE_DELETED,
           $this->users['disabled'] => RecoveryLogic::STATE_DISABLED,
           $this->users['ended']    => RecoveryLogic::STATE_ENDED,
           $this->users['ending']   => RecoveryLogic::STATE_ENDING,
       ], $this->states($persons), 'ordre du plus urgent au moins urgent ; fin lointaine et compte actif absents');

       $byUser = array_column($persons, null, 'users_id');
       $disabledItems = $byUser[$this->users['disabled']]['items'];
       $this->assertSame(
           [$this->items['disabled_pc'], $this->items['disabled_monitor']],
           array_column($disabledItems, 'items_id'),
           'ni le PC de l\'entité B ni celui de la corbeille'
       );
       $this->assertSame('2026-03-04 10:00:00', $disabledItems[0]['last_signed']);
       $this->assertNull($disabledItems[1]['last_signed']);
       $this->assertSame($departureId, $byUser[$this->users['ended']]['departure_id']);
       $this->assertSame(0, $byUser[$this->users['disabled']]['departure_id']);
       $this->assertNotNull($byUser[$this->users['ending']]['end_date']);

       // Délai réglable : 7 jours écartent la fin proche (dans 10 jours).
       $this->assertArrayNotHasKey($this->users['ending'], $this->states(Recovery::collect(7)));

       // Types gérés par l'entité : l'écran n'est plus compté s'il n'est plus géré.
       Config::upsertForEntity($this->entityA, ['manage_Computer' => 1]);
       $byUser = array_column(Recovery::collect(30), null, 'users_id');
       $this->assertSame([$this->items['disabled_pc']], array_column($byUser[$this->users['disabled']]['items'], 'items_id'));
   }

   public function testOtherEntityIsNeverShownNorCounted(): void {
       $this->scenario();

       // Entité B seule active : seul le PC de B apparaît, rien de A.
       $_SESSION['glpiactiveentities'] = [$this->entityB];
       $_SESSION['glpiactiveentities_string'] = (string) $this->entityB;
       $persons = Recovery::collect(30);
       $this->assertSame([$this->users['disabled']], array_map('intval', array_column($persons, 'users_id')));
       $this->assertSame([$this->items['other_entity_pc']], array_column($persons[0]['items'], 'items_id'));
       $this->assertSame(['people' => 1, 'items' => 1], Recovery::counts());
   }

   public function testRightsToReadAttributionsAndUsersAreBothRequired(): void {
       $this->scenario();

       $this->assertTrue(Recovery::isVisible());
       $this->assertIsArray(Recovery::block([], '/d.php', 15));
       $this->assertSame(['people' => 4, 'items' => 5], Recovery::counts());
       $this->assertSame(4, CardProvider::recoveryPeople()['number']);
       $card = CardProvider::recoveryItems();
       $this->assertSame(5, $card['number']);
       $this->assertStringEndsWith('/plugins/assetsign/front/departure.php?recovery=1', $card['url']);

       foreach ([Profile::RIGHT_ASSETSIGN, 'user'] as $right) {
           $saved = $_SESSION['glpiactiveprofile'][$right] ?? 0;
           $_SESSION['glpiactiveprofile'][$right] = 0;
           $this->assertFalse(Recovery::isVisible(), $right);
           $this->assertNull(Recovery::block([], '/d.php', 15), $right);
           $this->assertSame(['people' => 0, 'items' => 0], Recovery::counts(), $right);
           $this->assertSame(0, CardProvider::recoveryPeople()['number'], $right);
           $this->assertSame(0, CardProvider::recoveryItems()['number'], $right);
           $_SESSION['glpiactiveprofile'][$right] = $saved;
       }
   }

   public function testDashboardHookDeclaresBothCards(): void {
       $cards = plugin_assetsign_dashboard_cards(['autre_plugin' => ['label' => 'x']]);
       $this->assertArrayHasKey('autre_plugin', $cards, 'les cartes des autres plugins sont conservées');
       $this->assertSame(CardProvider::class . '::recoveryPeople', $cards['assetsign_recovery_people']['provider']);
       $this->assertSame(CardProvider::class . '::recoveryItems', $cards['assetsign_recovery_items']['provider']);
       $this->assertSame(['bigNumber'], $cards['assetsign_recovery_items']['widgettype']);
   }

   public function testPrepareButtonOnlyWithUpdateRightAndWithoutOpenDeparture(): void {
       global $DB;
       $this->scenario();
       $DB->insert(Departure::getTable(), [
           'entities_id' => $this->entityA, 'users_id' => $this->users['ended'], 'status' => DepartureLogic::STATUS_OPEN,
       ]);
       $departureId = (int) $DB->insertId();

       $rows = array_column(Recovery::forDisplay(Recovery::collect(30)), null, 'users_id');
       $this->assertTrue($rows[$this->users['disabled']]['can_prepare']);
       $this->assertNull($rows[$this->users['disabled']]['denial']);
       $this->assertNotNull($rows[$this->users['disabled']]['user_url']);
       $this->assertFalse($rows[$this->users['ended']]['can_prepare'], 'départ déjà en cours');
       $this->assertStringEndsWith('departure.form.php?id=' . $departureId, (string) $rows[$this->users['ended']]['departure_url']);
       $this->assertNotSame('', $rows[$this->users['deleted']]['state_label']);

       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
       $rows = array_column(Recovery::forDisplay(Recovery::collect(30)), null, 'users_id');
       $this->assertFalse($rows[$this->users['disabled']]['can_prepare'], 'lecture seule : pas de bouton');
       $this->assertNull($rows[$this->users['disabled']]['denial']);
   }

   public function testUserOutsideTheTechnicianScopeGetsNoButton(): void {
       global $DB;
       $this->scenario();
       // Personne sans profil dans les entités du technicien : le déclencheur manuel la refuserait.
       $DB->delete('glpi_profiles_users', ['users_id' => $this->users['disabled']]);
       $DB->update('glpi_users', ['entities_id' => $this->entityB], ['id' => $this->users['disabled']]);

       $rows = array_column(Recovery::forDisplay(Recovery::collect(30)), null, 'users_id');
       $this->assertFalse($rows[$this->users['disabled']]['can_prepare']);
       $this->assertNotNull($rows[$this->users['disabled']]['denial']);
   }

   public function testPageIsEscapedAndTheButtonCarriesTheCsrfToken(): void {
       global $DB;
       $this->scenario();
       $canary = "<svg/onload=alert('xss-canary')>";
       $DB->update('glpi_users', ['realname' => $canary, 'firstname' => $canary], ['id' => $this->users['disabled']]);
       $DB->update('glpi_computers', ['name' => $canary], ['id' => $this->items['disabled_pc']]);

       $block = Recovery::block(['all' => '1'], '/plugins/assetsign/front/departure.php', 2);
       $this->assertIsArray($block);
       $html = TemplateRenderer::getInstance()->render('@assetsign/_recovery_block.html.twig', ['config_url' => '/plugins/assetsign/front/config.php'] + $block);

       $this->assertStringNotContainsString($canary, $html);
       $this->assertStringContainsString('&lt;svg/onload=alert(', $html);
       $this->assertMatchesRegularExpression(
           '#<form method="post" action="[^"]*/plugins/assetsign/front/departure.form.php"[^>]*>\s*'
           // Valeur vide sous GLPI 12 en CLI (pas de session HTTP) : le refus sans jeton est prouvé par
           // tests/security/access-matrix.sh (403 pour tous les profils).
           . '<input type="hidden" name="_glpi_csrf_token" value="[^"]*">\s*'
           . '<input type="hidden" name="users_id" value="' . $this->users['disabled'] . '">#',
           $html
       );
       $this->assertStringContainsString('name="prepare"', $html);
       $this->assertStringContainsString('data-recovery-state="' . RecoveryLogic::STATE_DISABLED . '"', $html);
       $this->assertStringContainsString('data-recovery-count="4" data-recovery-items="5"', $html);
       $this->assertStringContainsString('search-pager', $html, 'pagination au-delà de la limite');
       $this->assertStringContainsString('data-recovery-setting="30"', $html);
       $this->assertStringContainsString('class="text-decoration-underline" href="/plugins/assetsign/front/config.php"', $html, 'lien vers le réglage, souligné (accessibilité)');
   }

    /** Issue #702 : rien à récupérer, le bloc ne se déplie pas ; le délai reste modifiable. */
   public function testEmptyBlockCannotBeExpanded(): void {
       $html = TemplateRenderer::getInstance()->render('@assetsign/_recovery_block.html.twig', [
           'persons' => [], 'count' => 0, 'item_count' => 0, 'start' => 0, 'limit' => 15, 'days' => 30, 'extra_query' => '', 'is_open' => true,
           'day_choices' => RecoveryLogic::DAY_CHOICES, 'setting_days' => 45, 'config_url' => null, 'self_url' => '/r.php', 'prepare_url' => '/d.php',
       ]);
       $this->assertStringNotContainsString('<table', $html);
       $this->assertStringNotContainsString('<details', $html);
       $this->assertStringNotContainsString('name="prepare"', $html);
       $this->assertStringContainsString('data-recovery-setting="45"', $html);
       $this->assertStringContainsString('href="/r.php?days=7"', $html);
       $this->assertStringNotContainsString('front/config.php', $html, 'pas de lien sans droit de configuration');
   }

    /** Issue #702 : replié par défaut, ouvert depuis ses propres liens ; valeurs forgées ramenées à des valeurs sûres. */
   public function testBlockIsFoldedUnlessOneComesFromItsLinks(): void {
       $this->scenario();
       $render = static fn (?array $block): string => TemplateRenderer::getInstance()->render('@assetsign/_recovery_block.html.twig', (array) $block);

       $folded = Recovery::block(['all' => '1'], '/d.php', 2);
       $this->assertIsArray($folded);
       $this->assertSame([4, 5, 0], [$folded['count'], $folded['item_count'], $folded['start']]);
       $this->assertCount(2, $folded['persons']);
       $html = $render($folded);
       $this->assertStringContainsString('<details', $html);
       $this->assertDoesNotMatchRegularExpression('/<details[^>]* open/', $html);
       $this->assertStringContainsString('href="/d.php?days=7&amp;all=1"', $html);
      foreach ([['recovery' => '1'], ['days' => '30'], ['start' => '2']] as $query) {
          $this->assertMatchesRegularExpression('/<details[^>]* open/', $render(Recovery::block($query, '/d.php', 2)));
      }

       $forged = Recovery::block(['days' => ['x'], 'start' => '-5'], '/d.php', 2);
       $this->assertSame([Recovery::defaultDays(), 0], [$forged['days'] ?? null, $forged['start'] ?? null]);
       $this->assertSame(0, Recovery::block(['start' => '900'], '/d.php', 2)['start'] ?? null);
   }

    /** Issue #702 : les anciennes adresses mènent à la même chose dans la gestion des départs. */
   public function testOldAddressesAreRedirected(): void {
      foreach ([
         'recovery=1'                       => [],
         'recovery=1&days=60&start=15'      => ['days' => '60', 'start' => '15', 'export' => 'csv', 'autre' => 'x'],
         'view=badges'                      => ['view' => 'badges'],
         'view=badges&export=csv&start=15'  => ['view' => 'badges', 'export' => 'csv', 'start' => '15'],
         'recovery=1&start=0'               => ['view' => ['badges'], 'days' => "7'", 'start' => '0'],
      ] as $expected => $query) {
          $this->assertStringEndsWith('/plugins/assetsign/front/departure.php?' . $expected, Recovery::redirectUrl($query));
      }
       $this->assertStringEndsWith('/plugins/assetsign/front/departure.php?recovery=1', Recovery::getUrl());
   }

   public function testEntitySettingIsInheritedBoundedAndValidatedOnTheServer(): void {
       $parent = $this->createTestEntity(0, 'PHPUnit Recuperation reglage parent');
       $child = $this->createTestEntity($parent, 'PHPUnit Recuperation reglage enfant');

       Config::upsertForEntity($parent, ['recovery_end_date_days' => 45]);
       $this->assertSame(45, (int) Config::getForEntity($child)->fields['recovery_end_date_days'], 'hérité du parent');
       $_SESSION['glpiactiveentities'] = [$child];
       $_SESSION['glpiactive_entity'] = $child;
       $this->assertSame(45, Recovery::defaultDays());

       Config::upsertForEntity($child, ['recovery_end_date_days' => 12]);
       $this->assertSame(12, Recovery::defaultDays(), 'réglage propre de l\'entité');

       foreach (['0' => 1, '-5' => 1, '366' => 365, '99999' => 365, 'abc' => 1] as $posted => $stored) {
           Config::upsertForEntity($child, ['recovery_end_date_days' => (string) $posted]);
           $this->assertSame($stored, (int) Config::getForEntity($child)->fields['recovery_end_date_days'], (string) $posted);
       }
       Config::upsertForEntity($child, []);
       $this->assertSame(RecoveryLogic::DEFAULT_DAYS, (int) Config::getForEntity($child)->fields['recovery_end_date_days'], 'valeur par défaut');
   }

   public function testCardsUseTheActiveEntitySettingOrTheLargestAmongActiveEntities(): void {
       $this->scenario();
       // La personne « fin proche » de A part dans 10 jours.
       Config::upsertForEntity($this->entityA, ['manage_Computer' => 1, 'manage_Monitor' => 1, 'recovery_end_date_days' => 7]);
       $this->assertSame(7, Recovery::defaultDays());
       $this->assertSame(['people' => 3, 'items' => 4], Recovery::counts());
       $this->assertSame(3, CardProvider::recoveryPeople()['number']);
       $this->assertSame(4, CardProvider::recoveryItems()['number']);

       Config::upsertForEntity($this->entityA, ['manage_Computer' => 1, 'manage_Monitor' => 1, 'recovery_end_date_days' => 15]);
       $this->assertSame(4, CardProvider::recoveryPeople()['number']);

       // A (7 jours) et B (60 jours) actives : le plus grand délai, pour ne cacher personne.
       Config::upsertForEntity($this->entityA, ['manage_Computer' => 1, 'manage_Monitor' => 1, 'recovery_end_date_days' => 7]);
       Config::upsertForEntity($this->entityB, ['manage_Computer' => 1, 'manage_Monitor' => 1, 'recovery_end_date_days' => 60]);
       $_SESSION['glpiactiveentities'] = [$this->entityA, $this->entityB];
       $_SESSION['glpiactiveentities_string'] = $this->entityA . "','" . $this->entityB;
       $this->assertSame(60, Recovery::defaultDays());
       $this->assertSame(4, CardProvider::recoveryPeople()['number'], 'fin proche de A comptée avec le délai de B');
       $this->assertSame(6, CardProvider::recoveryItems()['number'], 'plus le PC de B');

       // Sans les droits de la vue : rien, quel que soit le réglage.
       $_SESSION['glpiactiveprofile']['user'] = 0;
       $this->assertSame(0, CardProvider::recoveryPeople()['number']);
   }

   public function testConfigFormOffersTheSettingWithBoundsAndCsrfToken(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit Recuperation formulaire');
       Config::upsertForEntity($entityId, ['recovery_end_date_days' => 21]);

       ob_start();
       Config::showConfigForm($entityId);
       $html = (string) ob_get_clean();

       $this->assertMatchesRegularExpression(
           '#<input type="number" min="1" max="365" name="recovery_end_date_days" id="recovery_end_date_days"[^>]*value="21">#',
           $html
       );
       $this->assertMatchesRegularExpression('#<form [^>]*action="[^"]*/plugins/assetsign/front/config\.php"#', $html);
       $this->assertStringContainsString('name="_glpi_csrf_token"', $html);
   }
}
