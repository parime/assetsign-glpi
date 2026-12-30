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
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\CharterCompliance;
use GlpiPlugin\Assetsign\CharterScope;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\GeneralTerms;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Template;

/**
 * Issue #605 : personnes qui doivent signer une charte, taux de conformité global, liste des personnes et
 * campagne préparée depuis cette liste. Aucune assertion sur un libellé traduit.
 */
final class CharterComplianceTest extends AssetsignTestCase
{
   private const SELF_SERVICE = 1;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   private int $parentId;

   private int $childId;

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $this->parentId = $this->createTestEntity(0, 'PHPUnit 605 mere');
      $this->childId = $this->createTestEntity($this->parentId, 'PHPUnit 605 fille');
      $this->see($this->parentId, $this->childId);
      $_SESSION['glpiactive_entity'] = $this->parentId;
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function see(int ...$entities): void {
      $_SESSION['glpiactiveentities'] = array_combine($entities, $entities);
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
   }

   private function person(string $name, ?int $entityId = null, int $profileId = self::SELF_SERVICE, bool $recursive = false): int {
      global $DB;
      $usersId = $this->createTestUser($name, 'Conformite');
      $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
      $this->authorize($usersId, $entityId ?? $this->parentId, $profileId, $recursive);
      return $usersId;
   }

   private function authorize(int $usersId, int $entityId, int $profileId = self::SELF_SERVICE, bool $recursive = false): void {
      global $DB;
      $DB->insert('glpi_profiles_users', [
         'users_id' => $usersId, 'profiles_id' => $profileId, 'entities_id' => $entityId, 'is_recursive' => $recursive ? 1 : 0,
      ]);
   }

   private function group(string $name, int $parentId = 0, ?int $entityId = null): int {
      return (int) (new \Group())->add([
         'name' => $name, 'groups_id' => $parentId, 'entities_id' => $entityId ?? $this->parentId, 'is_recursive' => 1, 'is_usergroup' => 1,
      ]);
   }

   private function join(int $groupId, int ...$users): void {
      global $DB;
      foreach ($users as $usersId) {
         $DB->insert('glpi_groups_users', ['groups_id' => $groupId, 'users_id' => $usersId]);
      }
   }

   /** @param array<string, mixed> $extra */
   private function charter(array $extra = []): Charter {
      $charter = new Charter();
      $id = (int) $charter->add($extra + [
         'name' => 'Charte 605', 'entities_id' => $this->parentId, 'is_recursive' => 1, 'is_active' => 1, 'revision' => '1',
         'content_source' => Charter::SOURCE_TEXT, 'content' => '<p>Texte 605.</p>', 'signer_scope' => CharterScope::EVERYONE,
      ]);
      $this->assertGreaterThan(0, $id);
      return $this->reload($charter);
   }

   private function reload(Charter $charter): Charter {
      $charter->getFromDB($charter->getID());
      return $charter;
   }

   /** @param array<string, mixed> $extra */
   private function campaign(Charter $charter, array $extra = []): Campaign {
      $campaign = Campaign::launch($extra + [
         'name' => 'Campagne 605', 'type' => CampaignLogic::TYPE_CHARTER, 'charters_id' => $charter->getID(), 'entities_id' => $this->parentId,
         'is_recursive' => true, 'groups_id' => 0, 'profiles_id' => 0, 'date_deadline' => date('Y-m-d', strtotime('+30 days')),
      ]);
      $this->assertInstanceOf(Campaign::class, $campaign);
      return $campaign;
   }

   /** @param array<string, mixed> $extra */
   private function answer(Campaign $campaign, int $usersId, int $status = CampaignLogic::ATTESTATION_CONFIRMED, array $extra = []): void {
      global $DB;
      $DB->update('glpi_plugin_assetsign_attestations', $extra + ['status' => $status, 'date_answered' => date('Y-m-d H:i:s')], [
         'plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId,
      ]);
   }

   /** @return array<int, string> */
   private function states(Charter $charter): array {
      $states = array_map(static fn (array $p): string => $p['status'], (new CharterCompliance($this->reload($charter)))->people());
      ksort($states);
      return $states;
   }

   /** @return list<int> */
   private function invited(Campaign $campaign): array {
      $ids = array_map('intval', array_column($campaign->getAttestations(), 'users_id'));
      sort($ids);
      return $ids;
   }

   /** @return array{status: string, name: string, groups_id: int} */
   private function filters(string $status = '', string $name = '', int $groupsId = 0): array {
      return ['status' => $status, 'name' => $name, 'groups_id' => $groupsId];
   }

   public function testTheScopeInputIsCleaned(): void {
      $clean = static fn (array $input): array => CharterScope::normalizeInput($input);
      $this->assertSame([], $clean(['signer_scope_ids' => '[1]', 'signer_groups' => ['1']]), 'Sans périmètre envoyé, rien ne change.');
      $this->assertSame(['signer_scope' => 0, 'signer_scope_ids' => '[]'], $clean(['signer_scope' => '9', 'signer_groups' => ['1']]));
      $this->assertSame(['signer_scope' => 1, 'signer_scope_ids' => '[]'], $clean(['signer_scope' => '1', 'signer_groups' => ['1'], 'signer_profiles' => ['2']]));
      $this->assertSame(['signer_scope' => 2, 'signer_scope_ids' => '[3,4]'], $clean(['signer_scope' => '2', 'signer_groups' => ['3', '4', '3', 'x', '-1', ['5']], 'signer_profiles' => '']));
      $this->assertSame(['signer_scope' => 3, 'signer_subgroups' => 0, 'signer_scope_ids' => '[]'], $clean(['signer_scope' => '3', 'signer_profiles' => '', 'signer_subgroups' => '0']));
   }

   public function testWithoutAScopeNothingChanges(): void {
      $this->person('Alice');
      $charter = $this->charter(['signer_scope' => CharterScope::NONE]);

      $this->assertNull(CharterCompliance::summary($charter));
      $this->assertSame([], (new CharterCompliance($charter))->people());
      $row = array_column(Charter::listForConfig($this->parentId), null, 'id')[$charter->getID()];
      $this->assertNull($row['compliance']);
      $html = TemplateRenderer::getInstance()->render('@assetsign/charter_list.html.twig', [
         'charters' => [$row], 'can_create' => false, 'form_url' => 'charter.form.php', 'entity_id' => 0, 'versions_url' => '', 'config_url' => '',
      ]);
      $this->assertStringNotContainsString('chartercompliance.php', $html);
      $this->assertSame(7, substr_count($html, '<th>'), 'Mêmes colonnes qu\'avant.');
   }

   public function testEveryActiveAccountOfTheCharterEntitiesCountsOnce(): void {
      global $DB;
      $direct = $this->person('Direct');
      $twice = $this->person('Double');
      $this->authorize($twice, $this->childId, 4);
      $child = $this->person('Fille', $this->childId);
      $recursive = $this->person('Recursif', 0, self::SELF_SERVICE, true);
      $this->person('Racine', 0);
      $DB->update('glpi_users', ['is_active' => 0], ['id' => $this->person('Inactif')]);
      $DB->update('glpi_users', ['is_deleted' => 1], ['id' => $this->person('Supprime')]);
      $charter = $this->charter();
      $states = $this->states($charter);

      foreach ([$direct, $twice, $child, $recursive] as $usersId) {
         $this->assertSame(CharterCompliance::NEVER, $states[$usersId] ?? '');
      }
      $mine = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['realname' => 'Conformite']]);
      $this->assertSame(
         [$direct, $twice, $child, $recursive],
         array_values(array_intersect(array_map('intval', array_column(iterator_to_array($mine, false), 'id')), array_keys($states)))
      );

      // Charte limitée à son entité : l'entité fille n'est pas concernée.
      $charter->update(['id' => $charter->getID(), 'is_recursive' => 0]);
      $states = $this->states($charter);
      $this->assertArrayNotHasKey($child, $states);
      $this->assertArrayHasKey($recursive, $states);
   }

   public function testPeopleOutsideTheVisibleEntitiesAreNeverShown(): void {
      $here = $this->person('Ici');
      $child = $this->person('Fille', $this->childId);
      $charter = $this->charter();
      $this->assertFalse((new CharterCompliance($charter))->scope()->isPartial());

      $this->see($this->childId);
      $_SESSION['glpiactive_entity'] = $this->childId;
      $compliance = new CharterCompliance($charter);
      $this->assertArrayHasKey($child, $compliance->people());
      $this->assertArrayNotHasKey($here, $compliance->people());
      $this->assertTrue($compliance->scope()->isPartial());
      $this->assertTrue(CharterCompliance::summary($charter)['is_partial']);
      $this->assertSame([$child], $compliance->selectableIds([$here, $child]), 'Identifiant forgé écarté.');
      $this->assertSame($this->childId, $compliance->campaignEntity());

      $this->see();
      $this->assertSame([], (new CharterCompliance($charter))->people());
   }

   public function testGroupsWithOrWithoutTheirSubgroups(): void {
      $top = $this->group('Direction 605');
      $sub = $this->group('Ventes 605', $top);
      [$boss, $seller, $both, $other] = [$this->person('Chef'), $this->person('Vendeur'), $this->person('Deux'), $this->person('Autre')];
      $this->join($top, $boss, $both);
      $this->join($sub, $seller, $both);
      $charter = $this->charter(['signer_scope' => CharterScope::GROUPS, 'signer_groups' => [(string) $top]]);

      $this->assertSame([$boss, $seller, $both], array_keys($this->states($charter)));
      $this->assertStringContainsString('Direction 605', (new CharterScope($charter->fields))->describe());
      $this->assertTrue($charter->update(['id' => $charter->getID(), 'signer_scope' => CharterScope::GROUPS, 'signer_groups' => [(string) $top], 'signer_subgroups' => '0']));
      $this->assertSame([$boss, $both], array_keys($this->states($charter)));
      $this->assertTrue($charter->update(['id' => $charter->getID(), 'signer_scope' => CharterScope::GROUPS, 'signer_groups' => [(string) $sub, (string) $top]]));
      $this->assertSame([$boss, $seller, $both], array_keys($this->states($charter)), 'Membre de deux groupes : compté une fois.');
      $this->assertArrayNotHasKey($other, $this->states($charter));

      // Une autre modification de la charte garde le périmètre.
      $charter->update(['id' => $charter->getID(), 'name' => 'Renommée']);
      $this->assertCount(3, $this->states($charter));
   }

   public function testAGroupThatCannotBeChosenIsRefusedButASavedOneIsKept(): void {
      $elsewhere = $this->createTestEntity(0, 'PHPUnit 605 ailleurs');
      $foreign = $this->group('Ailleurs 605', 0, $elsewhere);
      $known = $this->group('Connu 605');
      $refused = ['name' => 'Refus', 'entities_id' => $this->parentId, 'signer_scope' => CharterScope::GROUPS];
      $this->assertFalse((new Charter())->add($refused + ['signer_groups' => '']));
      $this->assertFalse((new Charter())->add($refused + ['signer_groups' => [(string) $foreign]]));

      $charter = $this->charter(['signer_scope' => CharterScope::GROUPS, 'signer_groups' => [(string) $known, (string) $foreign]]);
      $this->assertSame([$known], (new CharterScope($charter->fields))->formData()['ids']);
      $this->assertFalse($charter->update(['id' => $charter->getID(), 'signer_scope' => CharterScope::GROUPS, 'signer_groups' => '']));

      // Groupe supprimé ensuite : la charte reste modifiable et le dit.
      (new \Group())->delete(['id' => $known], true);
      $this->reload($charter);
      $form = (new CharterScope($charter->fields))->formData();
      $this->assertArrayHasKey($known, $form['groups']);
      $this->assertStringContainsString((string) $known, (new CharterScope($charter->fields))->describe());
      $this->assertSame([], $this->states($charter));
      $this->assertSame([0, 0], [CharterCompliance::summary($charter)['total'], CharterCompliance::summary($charter)['rate']]);
   }

   public function testProfilesFollowTheAuthorizationsOfTheEntities(): void {
      $technician = $this->person('Technicien', null, 6);
      $inherited = $this->person('Herite', 0, 6, true);
      $user = $this->person('Usager');
      $this->authorize($user, 0, 6);
      $charter = $this->charter(['signer_scope' => CharterScope::PROFILES, 'signer_profiles' => ['6']]);
      $states = $this->states($charter);

      $this->assertArrayHasKey($technician, $states);
      $this->assertArrayHasKey($inherited, $states);
      $this->assertArrayNotHasKey($user, $states, 'Ce profil ne vaut pas dans les entités de la charte.');
      $this->assertNotSame('', (new CharterScope($charter->fields))->describe());
   }

   public function testTheCurrentVersionCountsWhateverTheCampaign(): void {
      $group = $this->group('Suivi 605');
      $users = [];
      foreach (['Ancienne', 'Attente', 'Demande', 'Ignoree', 'Jamais', 'Signee', 'Synchro'] as $name) {
         $users[$name] = $this->person($name);
      }
      $this->join($group, ...array_values($users));
      $charter = $this->charter(['signer_scope' => CharterScope::GROUPS, 'signer_groups' => [(string) $group]]);
      $old = $this->campaign($charter);
      $this->answer($old, $users['Ancienne']);
      $this->answer($old, $users['Signee']);
      $this->assertSame(2, CharterCompliance::summary($this->reload($charter))['signed']);

      // Nouvelle révision : les signatures et les demandes de l'ancienne ne comptent plus.
      $charter->update(['id' => $charter->getID(), 'revision' => '2']);
      $this->assertSame(0, CharterCompliance::summary($this->reload($charter))['signed']);
      $old->close();
      $new = $this->campaign($this->reload($charter), ['name' => 'Révision 2']);
      foreach (['Ancienne', 'Jamais'] as $name) {
         (new \GlpiPlugin\Assetsign\Attestation())->deleteByCriteria(['plugin_assetsign_campaigns_id' => $new->getID(), 'users_id' => $users[$name]], true);
      }
      $this->answer($new, $users['Signee']);
      $this->answer($new, $users['Ignoree'], CampaignLogic::ATTESTATION_IGNORED, ['date_answered' => null, 'date_ignored' => date('Y-m-d H:i:s')]);
      $this->answer($new, $users['Synchro'], CampaignLogic::ATTESTATION_IGNORED, ['date_answered' => null, 'is_ignored_by_sync' => 1]);
      $new->update(['id' => $new->getID(), 'is_on_demand' => 1]);

      $expected = [
         'Ancienne' => CharterCompliance::OUTDATED, 'Attente' => CharterCompliance::PENDING, 'Demande' => CharterCompliance::PENDING,
         'Ignoree' => CharterCompliance::IGNORED, 'Jamais' => CharterCompliance::NEVER, 'Signee' => CharterCompliance::SIGNED,
         'Synchro' => CharterCompliance::NEVER,
      ];
      $this->assertSame(array_combine($users, $expected), $this->states($charter));
      $stats = (new CharterCompliance($charter))->stats();
      $this->assertSame([6, 1, 17, 1], [$stats['total'], $stats['signed'], $stats['rate'], $stats['ignored']]);
      $this->assertSame(array_sum($stats['counts']), $stats['total'] + $stats['ignored'], 'Le taux et la liste ont le même total.');

      // Campagne close : une demande restée sans réponse n'en est plus une.
      $new->close();
      $this->assertSame(CharterCompliance::NEVER, $this->states($charter)[$users['Attente']]);
      $this->assertSame(CharterCompliance::IGNORED, $this->states($charter)[$users['Ignoree']]);
   }

   public function testTheRateIsNeverFullWhileSomeoneIsMissing(): void {
      $group = $this->group('Presque 605');
      $users = [];
      for ($i = 0; $i < 201; $i++) {
         $users[] = $i + 900000000;
      }
      global $DB;
      foreach ($users as $usersId) {
         $DB->insert('glpi_users', ['id' => $usersId, 'name' => 'presque605.' . $usersId, 'is_active' => 1]);
         $this->authorize($usersId, $this->parentId);
      }
      $this->join($group, ...$users);
      $charter = $this->charter(['signer_scope' => CharterScope::GROUPS, 'signer_groups' => [(string) $group]]);
      $campaign = $this->campaign($charter, ['groups_id' => $group]);
      $DB->update('glpi_plugin_assetsign_attestations', ['status' => CampaignLogic::ATTESTATION_CONFIRMED], ['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => ['<>', $users[0]]]);
      $this->assertSame(99, CharterCompliance::summary($charter)['rate']);
      $this->answer($campaign, $users[0]);
      $before = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_users', 'WHERE' => ['id' => $users]])->count();
      $this->assertSame([201, 100], [$before, CharterCompliance::summary($charter)['rate']]);
   }

   public function testASignedHandoverSheetCountsForTheHistoricalCharter(): void {
      global $DB;
      $users = [];
      foreach (['Actuelle', 'Ancien', 'Avant', 'Delegue', 'Brouillon', 'Sans'] as $name) {
         $users[$name] = $this->person($name);
      }
      $template = Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $this->parentId);
      $this->assertNotNull($template);
      $DB->update(Template::getTable(), ['charter_content' => '<p>Charte du gabarit 605</p>'], ['id' => $template->getID()]);
      Config::upsertForEntity($this->parentId, ['charter_url' => 'https://exemple.fr/charte']);
      $charter = $this->charter(['content_source' => Charter::SOURCE_HANDOVER_TEMPLATE, 'revision_date' => date('Y-m-d', strtotime('-10 days'))]);
      $current = ['include_charter' => true, 'charter_content' => '<p>Charte du gabarit 605</p>', 'charter_url' => 'https://exemple.fr/charte'];
      $sheet = function (string $name, array $text, array $extra = []) use ($DB, $users): int {
         $id = $this->createBareAssetsign($this->parentId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT, $users[$name])->getID();
         $DB->update(Assetsign::getTable(), $extra + [
            'status' => Assetsign::STATUS_SIGNED, 'date_signed' => date('Y-m-d H:i:s'), GeneralTerms::COLUMN => json_encode($text),
         ], ['id' => $id]);
         return $id;
      };
      $signed = $sheet('Actuelle', $current);
      $sheet('Ancien', ['charter_content' => '<p>Autre texte</p>'] + $current);
      $sheet('Avant', $current, ['date_signed' => date('Y-m-d H:i:s', strtotime('-20 days'))]);
      $sheet('Delegue', $current, ['delegated_users_id' => 2]);
      $sheet('Brouillon', $current, ['status' => Assetsign::STATUS_SENT]);
      $sheet('Sans', ['include_charter' => false] + $current);

      $compliance = new CharterCompliance($charter);
      $people = $compliance->people();
      foreach ($users as $name => $usersId) {
         $this->assertSame($name === 'Actuelle' ? CharterCompliance::SIGNED : CharterCompliance::NEVER, $people[$usersId]['status'], $name);
      }
      $line = CharterCompliance::forDisplay([$people[$users['Actuelle']]])[0];
      $this->assertStringContainsString('assetsign.form.php?id=' . $signed, $line['source_url']);
      $this->assertFalse($line['is_selectable']);
      $this->assertSame('', GeneralTerms::charterHtml('pas du json'));

      // Une charte au texte propre ne figure sur aucune fiche.
      $this->assertSame(CharterCompliance::NEVER, $this->states($this->charter())[$users['Actuelle']]);
   }

   public function testFiltersAndBulkSelection(): void {
      $group = $this->group('Filtre 605');
      $sub = $this->group('Sous-filtre 605', $group);
      [$helene, $marc, $zoe] = [$this->person('Hélène'), $this->person('Marc'), $this->person('Zoé')];
      $this->join($group, $marc);
      $this->join($sub, $zoe);
      $charter = $this->charter();
      $campaign = $this->campaign($charter, ['groups_id' => $sub]);
      $this->answer($campaign, $zoe);
      $compliance = new CharterCompliance($charter);
      $ids = static fn (array $people): array => array_column($people, 'id');

      $this->assertSame([$helene], $ids($compliance->filter($this->filters('', 'HELENE conf'))));
      $this->assertSame([$marc, $zoe], $ids($compliance->filter($this->filters('', '', $group))));
      $this->assertSame([$zoe], $ids($compliance->filter($this->filters(CharterCompliance::SIGNED, 'conformite'))));
      $this->assertSame([$marc], $compliance->bulkIds($this->filters('', '', $group)));
      $this->assertSame([$marc], $compliance->selectableIds([(string) $marc, $zoe, 'x', ['1'], -4]), 'Une personne en règle ne se choisit pas.');
      $this->assertSame($this->filters(), CharterCompliance::readFilters(['status' => 'autre', 'name' => ['x'], 'groups_id' => ['1']]));
      $this->assertSame($this->filters('never', 'a', 3), CharterCompliance::readFilters(['status' => 'never', 'name' => ' a ', 'groups_id' => '3']));
      $this->assertSame(array_keys($compliance->stats()['counts']), array_values(array_intersect(array_keys($compliance->stats()['counts']), array_keys(CharterCompliance::statusLabels()))));
   }

   public function testACampaignIsLaunchedForTheChosenPeopleOnly(): void {
      global $DB;
      [$first, $second, $recursive, $other] = [$this->person('Un'), $this->person('Deux'), $this->person('Trois', 0, self::SELF_SERVICE, true), $this->person('Quatre')];
      $charter = $this->charter(['deadline_days' => 12]);
      $post = ['name' => 'Choisies', 'people' => "$first,$second,$recursive,999999999", 'date_deadline' => date('Y-m-d', strtotime('+12 days'))];
      $campaign = (new CharterCompliance($charter))->launchCampaign($post);

      $this->assertSame([$first, $second, $recursive], $this->invited($campaign), 'Habilitation récursive comprise.');
      $this->assertSame([CampaignLogic::SCOPE_SELECTION, $this->parentId], [(int) $campaign->fields['resign_scope'], (int) $campaign->fields['entities_id']]);
      $this->assertCount(7, $campaign->getConfigurationSummary());

      // Renvoyer le même formulaire ne redemande rien : demandes déjà en cours.
      try {
         (new CharterCompliance($charter))->launchCampaign($post);
         $this->fail('Deux demandes en cours pour la même personne.');
      } catch (\RuntimeException $e) {
         $this->assertNotSame('', $e->getMessage());
      }
      // Les autres peuvent être invitées sans attendre la fin de la première campagne.
      $next = (new CharterCompliance($charter))->launchCampaign(['people' => (string) $other]);
      $this->assertSame([$other], $this->invited($next));

      // Synchroniser n'ajoute personne ; une personne partie est retirée.
      $people = new CampaignPeople($campaign);
      $this->assertSame([], array_merge(...array_values($people->plan())));
      $DB->delete('glpi_profiles_users', ['users_id' => $second]);
      $this->assertSame([[], [$second]], [$people->plan()['add'], $people->plan()['ignore']]);
   }

   public function testACampaignOfChosenPeopleDoesNotReplaceTheOthers(): void {
      $chosen = $this->person('Choisi');
      $signer = $this->person('Signataire');
      Config::upsertForEntity($this->parentId, ['charter_campaign_enabled' => 0]);
      $charter = $this->charter(['renewal_mode' => 'own', 'renewal_months' => 6, 'resign_on_change' => 1]);
      $campaign = (new CharterCompliance($charter))->launchCampaign(['people' => (string) $chosen]);
      $count = fn (): int => countElementsInTable(Campaign::getTable(), ['plugin_assetsign_charters_id' => $charter->getID()]);

      $this->assertTrue(Campaign::isCurrentCharterUndistributed($this->parentId, $charter));
      Campaign::runCharterRenewals();
      $this->assertSame(1, $count(), 'Une campagne est en cours : le renouvellement attend.');
      $campaign->close();
      Campaign::runCharterRenewals();
      $this->assertSame(2, $count(), 'Le renouvellement de toutes les personnes a bien lieu.');
      $this->assertFalse(Campaign::isCurrentCharterUndistributed($this->parentId, $charter));
      $this->assertArrayHasKey($signer, $this->states($charter));
   }

   public function testTheReasonWhyACampaignCannotStartIsGiven(): void {
      $person = $this->person('Personne');
      $charter = $this->charter();
      $obstacle = fn (): string => (new CharterCompliance($this->reload($charter)))->campaignObstacle();
      $this->assertSame('', $obstacle());

      $charter->update(['id' => $charter->getID(), 'is_active' => 0]);
      $inactive = $obstacle();
      $charter->update(['id' => $charter->getID(), 'is_active' => 1, 'content' => '']);
      $empty = $obstacle();
      $this->assertSame(CharterCompliance::NEVER, $this->states($charter)[$person]);
      $_SESSION['glpiactive_entity'] = 0;
      $this->see($this->childId);
      $entity = $obstacle();
      $this->assertCount(3, array_unique(array_filter([$inactive, $empty, $entity])));
      $this->expectException(\RuntimeException::class);
      (new CharterCompliance($charter))->launchCampaign(['people' => (string) $person]);
   }

   public function testTheListNeedsTheRightToReadSheetsAndUsers(): void {
      $this->person('Lecture');
      $charter = $this->charter();
      foreach ([[READ, READ, true], [0, READ, false], [READ, 0, false]] as [$sheets, $users, $expected]) {
         $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = $sheets;
         $_SESSION['glpiactiveprofile'][\User::$rightname] = $users;
         $this->assertSame($expected, CharterCompliance::canViewPeople());
         $this->assertSame($expected, CharterCompliance::summary($charter)['url'] !== '');
      }
   }

   public function testAnotherEntitySignatureCountsWithoutNamingItsCampaign(): void {
      $usersId = $this->person('Mobile', $this->childId);
      $this->authorize($usersId, $this->parentId);
      $charter = $this->charter();
      $this->answer($this->campaign($charter, ['is_recursive' => false]), $usersId);
      $this->see($this->childId);
      $line = CharterCompliance::forDisplay([(new CharterCompliance($charter))->people()[$usersId]])[0];

      $this->assertSame([CharterCompliance::SIGNED, ''], [$line['status'], $line['source_url']]);
      $html = $this->page($charter);
      $this->assertStringNotContainsString('Campagne 605', $html);
      $this->assertStringContainsString('data-compliance-user="' . $usersId . '"', $html);
   }

   private function page(Charter $charter, string $obstacle = ''): string {
      $compliance = new CharterCompliance($charter);
      return TemplateRenderer::getInstance()->render('@assetsign/charter_compliance.html.twig', [
         'charter' => $charter->fields, 'is_defined' => true, 'scope_label' => $compliance->scope()->describe(),
         'is_partial' => $compliance->scope()->isPartial(), 'visible_entities' => 1, 'concerned_entities' => 2, 'from_sheets' => true,
         'stats' => $compliance->stats(), 'status_labels' => CharterCompliance::statusLabels(), 'filters' => $this->filters(),
         'people' => CharterCompliance::forDisplay($compliance->filter($this->filters())), 'count' => 30, 'bulk_count' => 1, 'start' => 0,
         'limit' => 15, 'can_launch' => true, 'obstacle' => $obstacle, 'group_dropdown_safe_html' => '', 'page_url' => '/page.php',
         'self_url' => '/page.php?id=1', 'charter_url' => '', 'list_url' => '',
      ]);
   }

   public function testTheScreensShowTheSameFigures(): void {
      $group = $this->group('Ecran 605');
      $users = [$this->person('Oui'), $this->person('Non')];
      global $DB;
      $DB->update('glpi_users', ['firstname' => '<b>gras</b>'], ['id' => $users[1]]);
      $this->join($group, ...$users);
      $charter = $this->charter(['signer_scope' => CharterScope::GROUPS, 'signer_groups' => [(string) $group]]);
      $campaign = $this->campaign($charter);
      $this->answer($campaign, $users[0]);
      $campaign->close();

      $html = $this->page($charter);
      $this->assertStringContainsString('data-compliance-signed="1" data-compliance-total="2"', $html);
      $this->assertSame(2, substr_count($html, 'data-compliance-user='));
      $this->assertSame(1, substr_count($html, 'name="users[]"'), 'Seule la personne non conforme se coche.');
      $this->assertStringNotContainsString('<b>gras</b>', $html);
      $this->assertStringContainsString('page-link', $html);
      $this->assertStringNotContainsString('name="users[]"', $this->page($charter, 'obstacle'));

      ob_start();
      try {
         $charter->showForm($charter->getID());
      } finally {
         $form = (string) ob_get_clean();
      }
      $this->assertStringContainsString('chartercompliance.php?id=' . $charter->getID(), $form);
      $this->assertMatchesRegularExpression('/<select name=["\']signer_groups\[\]["\']/', $form);
      $list = array_column(Charter::listForConfig($this->parentId), null, 'id')[$charter->getID()];
      $this->assertSame([1, 2, 50], [$list['compliance']['signed'], $list['compliance']['total'], $list['compliance']['rate']]);
      $rendered = TemplateRenderer::getInstance()->render('@assetsign/charter_list.html.twig', [
         'charters' => [$list, ['compliance' => null] + $list], 'can_create' => false, 'form_url' => 'charter.form.php', 'entity_id' => 0, 'versions_url' => '', 'config_url' => '',
      ]);
      $this->assertSame(1, substr_count($rendered, 'chartercompliance.php'));
   }

   public function testSpecificTermsHaveNoScope(): void {
      $terms = $this->charter(['target' => 'Computer|0']);
      $terms->update(['id' => $terms->getID(), 'signer_scope' => CharterScope::EVERYONE]);
      $this->reload($terms);
      $this->assertSame(CharterScope::NONE, (int) $terms->fields['signer_scope']);
      $this->assertNull(CharterCompliance::summary($terms));
   }
}
