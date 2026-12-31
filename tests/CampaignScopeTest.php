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
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\CampaignScope;

/**
 * Issue #636 : groupes et profils d'une campagne, à inclure et à exclure. Aucune assertion sur un libellé
 * traduit.
 */
final class CampaignScopeTest extends AssetsignTestCase
{
   private const SELF_SERVICE = 1;
   private const OBSERVER     = 2;

   /** @var array<string, mixed> */
   private array $savedSession = [];
   private int $parent;
   private int $entity;

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       $_SESSION['glpiID'] = 2;
       $this->parent = $this->createTestEntity(0, 'PHPUnit 636 parent');
       $this->entity = $this->createTestEntity($this->parent, 'PHPUnit 636 site');
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

    /** @param list<int> $groups */
   private function person(string $name, array $groups = [], int $profile = self::SELF_SERVICE): int {
       global $DB;
       $usersId = $this->createTestUser($name, 'Campagne636', ['entities_id' => $this->entity]);
       $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
       $this->authorize($usersId, $profile, $this->entity);
       $computer = $this->createTestComputer($this->entity, 'PHPUnit PC 636 ' . $name);
       $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $computer->getID()]);
      foreach ($groups as $group) {
          $this->join($usersId, $group);
      }
       return $usersId;
   }

   private function authorize(int $usersId, int $profile, int $entity, bool $recursive = false): void {
       global $DB;
       $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => $profile, 'entities_id' => $entity, 'is_recursive' => (int) $recursive]);
   }

   private function join(int $usersId, int $group): void {
       global $DB;
       $DB->insert('glpi_groups_users', ['users_id' => $usersId, 'groups_id' => $group]);
   }

   private function group(string $name, ?int $entity = null, bool $recursive = false, int $parent = 0): int {
       return (int) (new \Group())->add([
           'name' => 'PHPUnit 636 ' . $name, 'entities_id' => $entity ?? $this->entity, 'is_recursive' => (int) $recursive, 'groups_id' => $parent,
       ]);
   }

    /** @param array<string, mixed> $scope */
   private function launch(array $scope, bool $recursive = false): Campaign {
       return Campaign::launch($scope + [
           'name' => 'PHPUnit 636', 'entities_id' => $this->entity, 'is_recursive' => $recursive,
           'date_deadline' => date('Y-m-d', strtotime('+30 days')),
       ]);
   }

    /** @return list<int> personnes invitées, dans l'ordre de leur identifiant ; un doublon y resterait visible */
   private function invited(Campaign $campaign): array {
       $ids = array_map('intval', array_column($campaign->getAttestations(), 'users_id'));
       sort($ids);
       return $ids;
   }

   private function of(Campaign $campaign, int $usersId): Attestation {
       $attestation = new Attestation();
       $attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId]);
       return $attestation;
   }

   private function assertRefused(callable $action, string $message): void {
      try {
          $action();
      } catch (\RuntimeException $e) {
          $this->assertNotSame('', $e->getMessage());
          return;
      }
       $this->fail($message);
   }

   public function testSeveralGroupsInviteEachPersonOnce(): void {
       $sales = $this->group('ventes');
       $board = $this->group('direction');
       $subgroup = $this->group('ventes nord', null, false, $sales);
       $one = $this->person('Alice', [$sales]);
       $both = $this->person('Bruno', [$sales, $board]);
       $this->person('Chloe');
       $this->person('Denis', [$subgroup]);

       $this->assertSame([$one, $both], $this->invited($this->launch(['groups' => [(string) $sales, (string) $board, (string) $sales]])));
   }

   public function testGroupsAndProfilesAreCombined(): void {
       $sales = $this->group('ventes');
       $board = $this->group('direction');
       $match = $this->person('Alice', [$sales]);
       $other = $this->person('Bruno', [$board], self::OBSERVER);
       $this->person('Chloe', [$board], 4);
       $this->person('Denis');

       $this->assertSame([$match, $other], $this->invited($this->launch([
           'groups' => [$sales, $board], 'profiles' => [self::SELF_SERVICE, self::OBSERVER],
       ])));
   }

   public function testExclusionWins(): void {
       $sales = $this->group('ventes');
       $admins = $this->group('administrateurs');
       $kept = $this->person('Alice', [$sales]);
       $this->person('Bruno', [$sales, $admins]);
       $observer = $this->person('Chloe', [$sales]);
       $this->authorize($observer, self::OBSERVER, $this->entity);

       $scope = ['groups' => [$sales, $admins], 'excluded_groups' => [$admins], 'excluded_profiles' => [self::OBSERVER]];
       $this->assertSame([$kept], $this->invited($this->launch($scope)));
       $this->assertSame([], $this->invited($this->launch(['groups' => [$sales], 'excluded_groups' => [$sales]])));

       // Sans rien inclure : toute l'entité, moins les exclus.
       $free = $this->person('Denis');
       $this->assertSame([$kept, $free], $this->invited($this->launch(['excluded_groups' => [$admins], 'excluded_profiles' => [self::OBSERVER]])));
   }

   public function testAnExcludedProfileCountsWhereItApplies(): void {
       $elsewhere = $this->createTestEntity($this->parent, 'PHPUnit 636 autre site');
       $kept = $this->person('Alice');
       $this->authorize($kept, self::OBSERVER, $elsewhere, true);
       $notInherited = $this->person('Bruno');
       $this->authorize($notInherited, self::OBSERVER, $this->parent);
       $inherited = $this->person('Chloe');
       $this->authorize($inherited, self::OBSERVER, $this->parent, true);

       $this->assertSame([$kept, $notInherited], $this->invited($this->launch(['excluded_profiles' => [self::OBSERVER]])));
   }

   public function testSynchronizationFollowsTheExclusionsButNotManualChoices(): void {
       $sales = $this->group('ventes');
       $admins = $this->group('administrateurs');
       $pending = $this->person('Alice', [$sales]);
       $signer = $this->person('Bruno', [$sales]);
       $ignored = $this->person('Chloe', [$sales]);
       $stays = $this->person('Emma', [$sales]);
       $campaign = $this->launch(['groups' => [$sales], 'excluded_groups' => [$admins]]);
       $people = new CampaignPeople($campaign);

       $added = $this->person('Denis', [$admins]);
       $people->add($added, 'Demande du service');
       $people->ignore($this->of($campaign, $ignored)->getID(), 'Absente');
       $this->of($campaign, $signer)->update(['id' => $this->of($campaign, $signer)->getID(), 'status' => CampaignLogic::ATTESTATION_CONFIRMED]);
       $this->join($pending, $admins);
       $this->join($signer, $admins);

       $plan = $people->plan();
       $this->assertSame(['add' => [], 'restore' => [], 'ignore' => [$pending], 'kept_added' => [$added], 'kept_ignored' => [$ignored]], $plan);
       $people->synchronize(CampaignPeople::fingerprint($plan));

       $status = fn (int $id): int => (int) $this->of($campaign, $id)->fields['status'];
       $this->assertSame(CampaignLogic::ATTESTATION_IGNORED, $status($pending));
       $this->assertSame(CampaignLogic::ATTESTATION_CONFIRMED, $status($signer), 'Une réponse n\'est jamais perdue.');
       $this->assertSame(CampaignLogic::ATTESTATION_PENDING, $status($added), 'Ajoutée à la main : conservée.');
       $this->assertSame(CampaignLogic::ATTESTATION_IGNORED, $status($ignored), 'Ignorée à la main : conservée.');
       $this->assertSame(CampaignLogic::ATTESTATION_PENDING, $status($stays));

       // Sortie du groupe exclu : elle est proposée de nouveau.
       global $DB;
       $DB->delete('glpi_groups_users', ['users_id' => $pending, 'groups_id' => $admins]);
       $this->assertSame([$pending], $people->plan()['restore']);
   }

   public function testADeletedGroupOrProfileNeverWidensTheCampaign(): void {
       $profile = (int) (new \Profile())->add(['name' => 'PHPUnit 636 profil', 'interface' => 'helpdesk']);
      foreach (['groups', 'excluded_groups', 'profiles', 'excluded_profiles'] as $list) {
          $isGroup = str_ends_with($list, 'groups');
          $id = $isGroup ? $this->group('éphémère ' . $list) : $profile;
          $other = $isGroup ? $this->group('durable ' . $list) : self::OBSERVER;
          $this->person('Alice ' . $list, $isGroup ? [$id] : [], $isGroup ? self::SELF_SERVICE : $id);
          $campaign = $this->launch([$list => [$id, $other]]);
         if ($isGroup) {
             (new \Group())->delete(['id' => $id], true);
         } else {
             $campaign->fields['people_scope'] = str_replace((string) $id, '999999999', (string) $campaign->fields['people_scope']);
         }
          $this->assertRefused(static fn () => $campaign->findUsersInScope(), $list);
          $this->assertRefused(static fn () => (new CampaignPeople($campaign))->plan(), $list);
          $this->assertStringContainsString($isGroup ? (string) $id : '999999999', implode(' ', array_column($campaign->getConfigurationSummary(), 'value')));
      }
   }

   public function testAnUnreadableSelectionIsNotEveryone(): void {
       $campaign = $this->launch([]);
      foreach (['{', '5', '{"groups":"x"}', '{"groups":[-1]}', '{"groups":[[3]]}'] as $broken) {
          $campaign->fields['people_scope'] = $broken;
          $this->assertRefused(static fn () => $campaign->findUsersInScope(), $broken);
          $this->assertNotContains('', array_column($campaign->getConfigurationSummary(), 'value'));
      }
      foreach (['abc', ['abc'], [0], ['1 OR 1'], 999999999] as $forged) {
          $this->assertRefused(fn () => $this->launch(['groups' => $forged]), 'Valeur forgée.');
      }
       $this->assertInstanceOf(Campaign::class, $this->launch(['groups' => '', 'profiles' => ['']]), 'Listes laissées vides.');
   }

   public function testOnlyGroupsOfTheCampaignEntityThatTheSessionCanReadAreAccepted(): void {
       $sibling = $this->createTestEntity($this->parent, 'PHPUnit 636 voisin');
       $child = $this->createTestEntity($this->entity, 'PHPUnit 636 bureau');
       $foreign = $this->group('voisin', $sibling, true);
       $private = $this->group('parent non transmis', $this->parent);
       $inherited = $this->group('parent transmis', $this->parent, true);
       $below = $this->group('bureau', $child);

      foreach (['groups', 'excluded_groups'] as $list) {
          $this->assertRefused(fn () => $this->launch([$list => [$inherited, $foreign]]), 'Entité voisine.');
          $this->assertRefused(fn () => $this->launch([$list => [$private]]), 'Groupe non hérité.');
          $this->assertInstanceOf(Campaign::class, $this->launch([$list => [$inherited, $below]]));
      }

       $_SESSION['glpiactiveprofile']['group'] = 0;
       $_SESSION['glpiactiveprofile']['profile'] = 0;
       $this->assertRefused(fn () => $this->launch(['groups' => [$inherited]]), 'Sans droit de lecture des groupes.');
       $this->assertRefused(fn () => $this->launch(['excluded_profiles' => [self::OBSERVER]]), 'Sans droit de lecture des profils.');
       $this->assertSame(['entity' => $this->entity, 'can_groups' => false, 'can_profiles' => false], CampaignScope::formData($this->entity));
   }

   public function testCreationOutsideThePageIsCheckedToo(): void {
       $group = $this->group('api');
       $input = ['name' => 'PHPUnit 636 API', 'entities_id' => $this->entity];
       $campaign = new Campaign();

       $this->assertFalse($campaign->add($input + ['people_scope' => '{']));
       $this->assertFalse($campaign->add($input + ['groups_id' => 999999999]));
       $id = (int) $campaign->add($input + ['groups_id' => $group, 'people_scope' => ['excluded_profiles' => [self::OBSERVER]]]);
       $campaign->getFromDB($id);
       $expected = ['groups' => [$group], 'profiles' => [], 'excluded_groups' => [], 'excluded_profiles' => [self::OBSERVER]];
       $this->assertSame($expected, json_decode((string) $campaign->fields['people_scope'], true));

       $campaign->update(['id' => $id, 'people_scope' => '{}', 'name' => 'PHPUnit 636 renommée']);
       $campaign->getFromDB($id);
       $this->assertSame($expected, json_decode((string) $campaign->fields['people_scope'], true), 'Fixée au lancement.');
   }

   public function testMigrationKeepsTheFormerGroupAndProfile(): void {
       global $DB;
       $table = Campaign::getTable();
       $group = $this->group('migration');
       $inGroup = $this->person('Alice', [$group]);
       $this->person('Bruno');
       $filtered = $this->launch(['groups' => [$group], 'profiles' => [self::SELF_SERVICE]])->getID();
       $everyone = $this->launch([])->getID();
       $converted = $this->launch(['excluded_groups' => [$group]])->getID();
       $read = static fn (int $id): array => json_decode((string) $DB->request(['FROM' => $table, 'WHERE' => ['id' => $id]])->current()['people_scope'], true);
       $before = [$read($filtered), $read($everyone), $read($converted)];

       // La table d'avant, interrompue après la première campagne convertie.
       $migration = new \Migration(PLUGIN_ASSETSIGN_VERSION);
       $DB->disableTableCaching();
       ob_start();
      try {
          $migration->addField($table, 'groups_id', 'fkey', ['after' => 'is_recursive']);
          $migration->addField($table, 'profiles_id', 'fkey', ['after' => 'groups_id']);
          $migration->migrationOneTable($table);
          $DB->update($table, ['groups_id' => $group, 'profiles_id' => self::SELF_SERVICE, 'people_scope' => null], ['id' => $filtered]);
          $DB->update($table, ['people_scope' => null], ['id' => $everyone]);
          CampaignScope::migrate($migration, $table);
          CampaignScope::migrate($migration, $table);
      } finally {
          ob_end_clean();
      }

       $this->assertFalse($DB->fieldExists($table, 'groups_id', false));
       $this->assertFalse($DB->fieldExists($table, 'profiles_id', false));
       $this->assertSame($before, [$read($filtered), $read($everyone), $read($converted)]);
       $campaign = new Campaign();
       $campaign->getFromDB($filtered);
       $this->assertSame([$inGroup], $campaign->findUsersInScope());
   }

   public function testFormAndReportShowTheSelection(): void {
       $group = $this->group('<b>ventes</b>');
       $this->person('Alice', [$group]);
       $renderer = TemplateRenderer::getInstance();
       $html = $renderer->render('@assetsign/_campaign_scope.html.twig', ['scope' => CampaignScope::formData($this->entity)]);
      foreach (array_keys(CampaignScope::LISTS) as $list) {
          $this->assertMatchesRegularExpression('/<select[^>]*name=.' . $list . '\[\]/', $html);
      }
       $locked = $renderer->render('@assetsign/_campaign_scope.html.twig', ['scope' => ['entity' => $this->entity, 'can_groups' => false, 'can_profiles' => false]]);
       $this->assertStringNotContainsString('<select', $locked);
       $this->assertStringContainsString('ti-lock', $locked);

       $campaign = $this->launch(['groups' => [$group], 'excluded_profiles' => [self::OBSERVER]]);
       $values = array_column($campaign->getConfigurationSummary(), 'value');
       $this->assertStringContainsString('ventes', $values[3]);
       $this->assertStringStartsWith('%PDF', $campaign->renderReportPdf());
   }
}
