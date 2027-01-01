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

use CommonDBTM;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Search\SearchOption;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\EquipmentCompliance;
use GlpiPlugin\Assetsign\EquipmentExemption;
use GlpiPlugin\Assetsign\EquipmentProfile;
use GlpiPlugin\Assetsign\MyEquipment;
use GlpiPlugin\Assetsign\Profile;
use Location;
use Log;
use Migration;
use User;

/**
 * Issue #652 : dérogations aux profils de dotation : limites, date limite, retrait, droits et entités, et même
 * état dans toutes les vues.
 */
final class EquipmentExemptionTest extends AssetsignTestCase
{
   private int $entityId;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
      // Droits propres au test, quel que soit le profil de l'instance.
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_EXEMPTION] = CREATE;
      $this->entityId = $this->createTestEntity(0, 'PHPUnit Derogation ' . random_int(1, mt_getrandmax()));
      $this->activate($this->entityId);
      SearchOption::clearSearchOptionCache();
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      SearchOption::clearSearchOptionCache();
      parent::tearDown();
   }

   private function activate(int $entity): void {
      $_SESSION['glpiactiveentities'] = [$entity];
      $_SESSION['glpiactiveentities_string'] = "'$entity'";
      $_SESSION['glpiactive_entity'] = $entity;
   }

   private function person(string $realname): User {
      global $DB;
      $user = new User();
      $user->getFromDB($this->createTestUser('Test', $realname, ['entities_id' => $this->entityId]));
      $DB->insert('glpi_profiles_users', ['users_id' => $user->getID(), 'profiles_id' => 1, 'entities_id' => $this->entityId]);

      return $user;
   }

   private function room(string $name): Location {
      global $DB;
      $location = new Location();
      $id = $this->createTestLocation($name);
      $DB->update('glpi_locations', ['entities_id' => $this->entityId], ['id' => $id]);
      $location->getFromDB($id);

      return $location;
   }

   /** @param array<string, mixed> $fields */
   private function profile(array $fields = []): EquipmentProfile {
      $profile = new EquipmentProfile();
      $id = $profile->add($fields + [
         'name' => 'PHPUnit profil ' . random_int(1, mt_getrandmax()), 'entities_id' => $this->entityId, 'is_recursive' => 1, 'is_active' => 1,
         '_lines_type' => ['Phone:0'], '_lines_quantity' => ['1'],
      ]);
      $this->assertIsInt($id);
      $profile->getFromDB($id);

      return $profile;
   }

   /** Personne à qui il manque un téléphone. */
   private function lacking(string $realname, ?EquipmentProfile $profile = null): User {
      $person = $this->person($realname);
      $this->assertTrue(EquipmentAllocation::assign($person, ($profile ?? $this->profile())->getID()));

      return $person;
   }

   private function outcome(CommonDBTM $target): string {
      return (string) (EquipmentCompliance::forTarget($target)['status'] ?? '');
   }

   private function grant(CommonDBTM $target, mixed $days = '30', mixed $text = 'Attente de livraison'): string {
      return EquipmentExemption::grant($target, EquipmentAllocation::profileOf($target), $days, $text);
   }

   /** @return array<string, mixed> dernière dérogation enregistrée */
   private function last(CommonDBTM $target): array {
      global $DB;

      return (array) $DB->request([
         'FROM' => EquipmentExemption::TABLE, 'WHERE' => ['itemtype' => $target::class, 'items_id' => $target->getID()], 'ORDER' => ['id DESC'],
      ])->current();
   }

   private function saved(CommonDBTM $target): int {
      return countElementsInTable(EquipmentExemption::TABLE, ['itemtype' => $target::class, 'items_id' => $target->getID()]);
   }

   /** @return list<string> */
   private function states(CommonDBTM $target): array {
      return array_column(EquipmentExemption::history($target), 'state');
   }

   private function expire(CommonDBTM $target): void {
      global $DB;
      $DB->update(EquipmentExemption::TABLE, ['date_end' => date('Y-m-d H:i:s')], ['id' => $this->last($target)['id']]);
   }

   private function tab(CommonDBTM $target): string {
      ob_start();
      $shown = EquipmentAllocation::displayTabContentForItem($target);
      $html = (string) ob_get_clean();
      $this->assertTrue($shown);

      return $html;
   }

   // -------------------------------------------------------------------------------------- Limites

   public function testANewProfileAllowsNinetyDays(): void {
      $this->assertSame(90, (int) $this->profile()->fields['max_exemption_days']);
      $empty = new EquipmentProfile();
      $empty->getEmpty();
      $this->assertSame(90, $empty->fields['max_exemption_days']);
   }

   public function testTheMaximumOfAProfileIsChecked(): void {
      $profile = $this->profile();
      foreach (['-1', '', 'abc', '1.5', (string) (EquipmentExemption::MAX_DAYS + 1), ['1'], -1, null] as $invalid) {
         $this->assertFalse($profile->update(['id' => $profile->getID(), 'max_exemption_days' => $invalid]));
      }
      $profile->getFromDB($profile->getID());
      $this->assertSame(90, (int) $profile->fields['max_exemption_days']);
      foreach (['0', '1', (string) EquipmentExemption::MAX_DAYS] as $valid) {
         $this->assertTrue($profile->update(['id' => $profile->getID(), 'max_exemption_days' => $valid]));
         $profile->getFromDB($profile->getID());
         $this->assertSame((int) $valid, (int) $profile->fields['max_exemption_days']);
      }
      ob_start();
      $profile->showForm($profile->getID());
      $this->assertStringContainsString('name="max_exemption_days"', (string) ob_get_clean());
   }

   public function testEveryLimitIsRefusedByTheServer(): void {
      $person = $this->lacking('Limites', $this->profile(['max_exemption_days' => 10]));
      foreach (['0', '11', '-3', '', 'abc', '2.5', ['5'], null] as $days) {
         $this->assertNotSame('', $this->grant($person, $days));
      }
      foreach (['', "  \n ", null, ['x'], str_repeat('a', EquipmentExemption::MAX_TEXT + 1)] as $text) {
         $this->assertNotSame('', $this->grant($person, '5', $text));
      }
      $this->assertNotSame('', EquipmentExemption::grant($person, $this->profile()->getID(), '5', 'Autre profil'), 'Le profil a changé depuis le formulaire.');
      $this->assertSame(0, $this->saved($person));
      $this->assertSame(EquipmentCompliance::MISSING, $this->outcome($person));

      $this->assertSame('', $this->grant($person, '10', str_repeat("a\r\n", 1000)), 'Un saut de ligne compte pour un caractère.');
   }

   public function testZeroForbidsExemptions(): void {
      $person = $this->lacking('Interdit', $this->profile(['max_exemption_days' => 0]));

      $this->assertNotSame('', $this->grant($person, '1'));
      $this->assertSame(0, $this->saved($person));
      $html = $this->tab($person);
      $this->assertStringContainsString('id="assetsign-exemption"', $html);
      $this->assertStringNotContainsString('name="grant"', $html);
      $row = EquipmentAllocation::forDisplay([EquipmentCompliance::forTarget($person)], User::class)[0];
      $this->assertSame('', $row['exemption_url']);
   }

   public function testNothingToExempt(): void {
      global $DB;
      $this->assertNotSame('', $this->grant($this->person('Sans profil')));

      $person = $this->lacking('Conforme');
      $DB->insert('glpi_phones', ['name' => 'PHPUnit tel', 'entities_id' => $this->entityId, 'users_id' => $person->getID()]);
      $this->assertNotSame('', $this->grant($person));
      $this->assertStringNotContainsString('name="grant"', $this->tab($person));
      $this->assertSame(0, $this->saved($person));
   }

   // ------------------------------------------------------------------------------ Vie d'une dérogation

   public function testAnExemptionRunsUntilItsDeadlineWithoutAnyTask(): void {
      $person = $this->lacking('Echeance');
      $other = $this->lacking('Autre');
      $this->assertSame('', $this->grant($person, 30, ' Attente de livraison '));

      $line = $this->last($person);
      $this->assertSame(['Attente de livraison', 30, 2], [$line['justification'], (int) $line['days'], (int) $line['users_id']]);
      $this->assertSame(date('Y-m-d H:i:s', (int) strtotime('+30 days', (int) strtotime($line['date_begin']))), $line['date_end']);
      $row = EquipmentCompliance::forTarget($person);
      $this->assertSame(EquipmentCompliance::EXEMPT, $row['status']);
      $this->assertCount(1, $row['missing'], 'Ce qui manque reste affiché.');
      $this->assertSame(EquipmentCompliance::MISSING, $this->outcome($other));
      $this->assertNotSame('', $this->grant($person), 'Une seule à la fois.');
      $this->assertSame(1, $this->saved($person));

      $this->expire($person);
      $this->assertSame(EquipmentCompliance::MISSING, $this->outcome($person));
      $this->assertSame([EquipmentExemption::EXPIRED], $this->states($person));
      $this->assertNotSame('', EquipmentExemption::withdraw($person, $this->last($person), 'Trop tard'));

      $this->assertSame('', $this->grant($person), 'Une nouvelle est possible ensuite.');
      $this->assertSame([EquipmentExemption::RUNNING, EquipmentExemption::EXPIRED], $this->states($person));
   }

   public function testALocationCanBeExempted(): void {
      $room = $this->room('PHPUnit Salle derogation');
      $profile = $this->profile(['target_itemtype' => Location::class]);
      EquipmentAllocation::assign($room, $profile->getID());
      $this->assertSame(EquipmentCompliance::MISSING, $this->outcome($room));

      $this->assertSame('', $this->grant($room, '5', 'Travaux <b>gras</b>'));
      $this->assertSame(EquipmentCompliance::EXEMPT, $this->outcome($room));
      $html = $this->tab($room);
      $this->assertStringContainsString('Travaux &lt;b&gt;gras', $html);
      $this->assertStringNotContainsString('<b>gras', $html);
      $this->assertStringContainsString('name="withdraw"', $html);
      // Même numéro, autre type d'élément.
      $this->assertSame([], EquipmentExemption::running(User::class, [$room->getID()]));
   }

   public function testAWithdrawalKeepsWhoWhenAndWhy(): void {
      $person = $this->lacking('Retrait');
      $this->grant($person);
      $exemption = $this->last($person);

      $this->assertNotSame('', EquipmentExemption::withdraw($person, $exemption, '  '), 'La raison est obligatoire.');
      $this->assertNotSame('', EquipmentExemption::withdraw($this->person('Voisin'), $exemption, 'Autre personne'));
      $this->assertSame(EquipmentCompliance::EXEMPT, $this->outcome($person));

      $this->assertSame('', EquipmentExemption::withdraw($person, $exemption, 'Livré'));
      $this->assertSame(EquipmentCompliance::MISSING, $this->outcome($person));
      $history = EquipmentExemption::history($person);
      $this->assertSame([EquipmentExemption::REVOKED, 'Livré', 2], [$history[0]['state'], $history[0]['revoke_reason'], (int) $history[0]['users_id_revoked']]);
      $this->assertNotNull($history[0]['date_revoked']);
      $this->assertSame('Attente de livraison', $history[0]['justification']);
      $this->assertStringContainsString('Livré', $this->tab($person));
      $this->assertNotSame('', EquipmentExemption::withdraw($person, $this->last($person), 'Encore'), 'Déjà retirée.');
      // Historique GLPI de la fiche : accordée puis retirée, sans le justificatif.
      $where = ['itemtype' => User::class, 'items_id' => $person->getID(), 'linked_action' => Log::HISTORY_LOG_SIMPLE_MESSAGE];
      $this->assertSame(3, countElementsInTable('glpi_logs', $where), 'Choix du profil, dérogation, retrait.');
      $this->assertSame(0, countElementsInTable('glpi_logs', $where + ['new_value' => ['LIKE', '%livraison%']]));
   }

   public function testAnExemptionBelongsToOneProfile(): void {
      global $DB;
      $first = $this->profile();
      $person = $this->lacking('Profil', $first);
      $this->grant($person);

      $first->update(['id' => $first->getID(), 'is_active' => 0]);
      $this->assertSame(EquipmentCompliance::NONE, $this->outcome($person));
      $this->assertSame([EquipmentExemption::PAUSED], $this->states($person));
      $first->update(['id' => $first->getID(), 'is_active' => 1]);
      $this->assertSame(EquipmentCompliance::EXEMPT, $this->outcome($person));

      EquipmentAllocation::assign($person, $this->profile()->getID());
      $this->assertSame(EquipmentCompliance::MISSING, $this->outcome($person));
      EquipmentAllocation::assign($person, $first->getID());
      $this->assertSame(EquipmentCompliance::MISSING, $this->outcome($person), 'Terminée avec le changement de profil.');
      $this->assertSame([EquipmentExemption::CLOSED], $this->states($person));

      // Profil supprimé et remplacé : la dérogation ne passe pas au nouveau, l'historique reste.
      $this->grant($person);
      $first->delete(['id' => $first->getID(), '_replace_by' => $this->profile()->getID()], true);
      $this->assertSame(EquipmentCompliance::MISSING, $this->outcome($person));
      $this->assertSame([EquipmentExemption::CLOSED, EquipmentExemption::CLOSED], $this->states($person));
      $this->assertSame(0, countElementsInTable(EquipmentExemption::TABLE, [EquipmentExemption::PROFILE_FIELD => $first->getID()]));
      $this->assertStringNotContainsString($first->fields['name'], EquipmentExemption::history($person)[0]['profile']);
   }

   public function testItFollowsThePersonTheLocationAndTheAuthor(): void {
      $author = $this->person('Auteur');
      $person = $this->lacking('Purge');
      $kept = $this->lacking('Garde');
      $room = $this->room('PHPUnit Salle purge derogation');
      EquipmentAllocation::assign($room, $this->profile(['target_itemtype' => Location::class])->getID());
      $_SESSION['glpiID'] = $author->getID();
      foreach ([$person, $kept, $room] as $target) {
         $this->assertSame('', $this->grant($target));
      }
      EquipmentExemption::withdraw($kept, $this->last($kept), 'Fini');
      $_SESSION['glpiID'] = 2;

      foreach ([$person, $room, $author] as $deleted) {
         $deleted->delete(['id' => $deleted->getID()], true);
      }
      $this->assertSame([0, 0, 1], [$this->saved($person), $this->saved($room), $this->saved($kept)]);
      $line = $this->last($kept);
      $this->assertSame([0, 0], [(int) $line['users_id'], (int) $line['users_id_revoked']]);
      $this->assertStringNotContainsString('Auteur', $this->tab($kept));
   }

   // ----------------------------------------------------------------------------- Même état partout

   public function testEveryViewGivesTheSameResult(): void {
      $profile = $this->profile();
      $exempt = $this->lacking('Exempte', $profile);
      $missing = $this->lacking('Manque', $profile);
      $this->grant($exempt, '30', 'Justificatif de test');
      $compliance = new EquipmentCompliance(User::class);
      $ids = static fn (string $status): array => array_column($compliance->filter(EquipmentCompliance::readFilters(['status' => $status, 'profile' => $profile->getID()])), 'id');

      // Compteurs et filtres.
      $stats = array_column($compliance->stats()['profiles'], null, 'id')[$profile->getID()];
      $this->assertSame([2, 0, 1, 1, 0, 50], [$stats['total'], $stats['ok'], $stats['exempt'], $stats['missing'], $stats['surplus'], $stats['rate']]);
      $this->assertSame([$exempt->getID()], $ids(EquipmentCompliance::EXEMPT));
      $this->assertSame([$missing->getID()], $ids(EquipmentCompliance::NOT_OK));
      $this->assertSame([$missing->getID()], $ids(EquipmentCompliance::MISSING));
      $this->assertSame([], $ids(EquipmentCompliance::OK));
      $this->assertCount(2, $ids(''));

      // Export.
      $label = EquipmentCompliance::statusLabels()[EquipmentCompliance::EXEMPT];
      $csv = $compliance->toCsv($compliance->filter(EquipmentCompliance::readFilters(['status' => EquipmentCompliance::EXEMPT])));
      $this->assertStringContainsString($label, $csv);
      $this->assertStringContainsString('Justificatif de test', $csv);

      // Page, onglet et libre-service.
      $page = $this->page($compliance);
      $line = 'data-equipment-row="' . $exempt->getID() . '" data-equipment-status="exempt"';
      $this->assertStringContainsString($line, $page);
      $this->assertStringContainsString('Justificatif de test', $page);
      $this->assertStringContainsString('status=exempt', $page);
      $this->assertStringContainsString('data-assetsign-equipment="exempt"', $this->tab($exempt));
      $mine = MyEquipment::equipmentProfile($exempt->getID());
      $this->assertSame(['exempt', $this->last($exempt)['date_end']], [$mine['status'], $mine['until']]);
      $html = TemplateRenderer::getInstance()->render('@assetsign/_my_equipment.html.twig', ['equipment' => [], 'action' => '#', 'equipment_profile' => $mine]);
      $this->assertStringContainsString('data-equipment-profile="exempt"', $html);
      $this->assertStringContainsString('ti-shield-check text-success', $html);
      $this->assertStringNotContainsString('Justificatif de test', $html);

      // À la date limite, tout revient ensemble.
      $this->expire($exempt);
      $compliance = new EquipmentCompliance(User::class);
      $stats = array_column($compliance->stats()['profiles'], null, 'id')[$profile->getID()];
      $this->assertSame([0, 2, 0], [$stats['exempt'], $stats['missing'], $stats['rate']]);
      $this->assertStringNotContainsString($line, $this->page($compliance));
      $this->assertSame(EquipmentCompliance::NOT_OK, MyEquipment::equipmentProfile($exempt->getID())['status']);
   }

   private function page(EquipmentCompliance $compliance): string {
      return TemplateRenderer::getInstance()->render('@assetsign/equipment_compliance.html.twig', [
         'target' => User::class, 'target_labels' => [User::class => 'U'], 'is_user' => true,
         'stats' => $compliance->stats(), 'status_labels' => EquipmentCompliance::statusLabels(),
         'filters' => EquipmentCompliance::readFilters([]),
         'rows' => EquipmentAllocation::forDisplay($compliance->filter(EquipmentCompliance::readFilters([])), User::class),
         'count' => 2, 'start' => 0, 'limit' => 15, 'self_url' => '/x', 'profiles_url' => '', 'search_url' => '/y',
         'group_dropdown_safe_html' => '',
      ]);
   }

   public function testTheExemptionPageShowsTheFormThenTheExemption(): void {
      $person = $this->lacking('Page');
      $render = static fn (): string => TemplateRenderer::getInstance()->render('@assetsign/equipment_exemption.html.twig', EquipmentAllocation::exemptionParams($person) + ['list_url' => '/x']);

      $html = $render();
      $this->assertStringContainsString('name="grant"', $html);
      $this->assertStringContainsString('max="90"', $html);
      $this->grant($person);
      $html = $render();
      $this->assertStringNotContainsString('name="grant"', $html);
      $this->assertStringContainsString('name="withdraw"', $html);
      $this->assertStringContainsString('data-assetsign-exemption-state="running"', $html);
      $row = EquipmentAllocation::forDisplay([EquipmentCompliance::forTarget($person)], User::class)[0];
      $this->assertStringContainsString('itemtype=User&items_id=' . $person->getID(), $row['exemption_url']);
   }

   // ------------------------------------------------------------------------------- Droits et entités

   public function testTheRightIsSeparate(): void {
      $person = $this->lacking('Droits');
      $this->assertTrue(EquipmentExemption::canGrant($person));
      $this->grant($person);

      // Tous les autres droits, sans celui des dérogations : on voit, sans accorder ni retirer.
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_EXEMPTION] = 0;
      $this->assertFalse(EquipmentExemption::canGrant($person));
      $this->assertTrue(EquipmentExemption::canRead($person));
      $html = $this->tab($person);
      $this->assertStringContainsString('Attente de livraison', $html);
      $this->assertStringNotContainsString('name="withdraw"', $html);
      $this->assertStringNotContainsString('name="grant"', $this->tab($this->lacking('Droits2')));

      // Le droit seul ne donne pas la lecture ; il n'exige pas de modifier la fiche.
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_EXEMPTION] = CREATE;
      $_SESSION['glpiactiveprofile']['user'] = READ;
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      $this->assertTrue(EquipmentExemption::canGrant($person));
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = 0;
      $this->assertFalse(EquipmentExemption::canGrant($person));
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      $_SESSION['glpiactiveprofile']['user'] = 0;
      $this->assertFalse(EquipmentExemption::canGrant($person));
   }

   public function testAnotherEntityIsRefused(): void {
      $elsewhere = $this->createTestEntity(0, 'PHPUnit Derogation B');
      $this->activate($this->entityId);
      $person = $this->lacking('Ici');
      $room = $this->room('PHPUnit Salle ailleurs derogation');
      EquipmentAllocation::assign($room, $this->profile(['target_itemtype' => Location::class])->getID());
      $this->grant($person);

      $this->activate($elsewhere);
      $this->assertFalse(EquipmentExemption::canRead($room));
      $this->assertFalse(EquipmentExemption::canGrant($room));

      // En ligne de commande, GLPI rend toutes les personnes lisibles (access-matrix.sh vérifie leur entité).
      // Profil d'une autre entité : la dérogation n'est ni montrée, ni retirée, ni accordée.
      $this->assertSame([], EquipmentExemption::history($person));
      $this->assertNotSame('', EquipmentExemption::withdraw($person, $this->last($person), 'Ailleurs'));
      $this->assertNotSame('', $this->grant($person));
      $this->assertNull($this->last($person)['date_revoked']);
   }

   public function testAnAuthorIsNamedOnlyToWhoCanReadTheAccount(): void {
      $author = $this->person('Auteur');
      $self = $this->person('Soi');
      $names = static fn (): array => EquipmentExemption::userNames([$author->getID(), (string) $self->getID(), $author->getID(), 0]);
      $this->assertStringContainsString('Auteur', $names()[$author->getID()]);

      $_SESSION['glpiactiveprofile']['user'] = 0;
      $_SESSION['glpiID'] = $self->getID();
      $this->assertStringNotContainsString('Auteur', $names()[$author->getID()]);
      $this->assertStringContainsString('Soi', $names()[$self->getID()]);
      $this->assertCount(3, $names());
   }

   public function testOnlyAUserOrALocationIsATarget(): void {
      $person = $this->person('Cible');
      $this->assertSame($person->getID(), EquipmentExemption::loadTarget('User', (string) $person->getID())?->getID());
      foreach ([['Computer', 1], ['User', 999999999], ['User', ['1']], [['User'], 1], [null, null], ['Location', 0]] as [$itemtype, $id]) {
         $this->assertNull(EquipmentExemption::loadTarget($itemtype, $id));
      }
      $this->assertNull(EquipmentExemption::find(0));
      $this->assertNull(EquipmentExemption::find(999999999));
   }

   public function testUpgradeGivesTheRightToWhoCouldEditTheSettings(): void {
      global $DB;
      $profiles = [];
      foreach (['Reglages' => READ | UPDATE, 'Lecture' => READ, 'Rien' => 0] as $name => $rights) {
         $DB->insert('glpi_profiles', ['name' => 'PHPUnit ' . $name, 'interface' => 'central']);
         $profiles[$name] = (int) $DB->insertId();
         $DB->insert('glpi_profilerights', ['profiles_id' => $profiles[$name], 'name' => Profile::RIGHT_CONFIG, 'rights' => $rights]);
      }
      $DB->delete('glpi_profilerights', ['name' => Profile::RIGHT_EXEMPTION]);
      $read = static fn (): array => array_map(static fn (int $id): int => (int) ($DB->request([
         'FROM' => 'glpi_profilerights', 'WHERE' => ['profiles_id' => $id, 'name' => Profile::RIGHT_EXEMPTION],
      ])->current()['rights'] ?? -1), $profiles);

      Profile::install(new Migration('652'));
      $this->assertSame(['Reglages' => CREATE, 'Lecture' => 0, 'Rien' => 0], $read());

      // Retiré ensuite : la mise à niveau suivante ne le rend pas.
      $DB->update('glpi_profilerights', ['rights' => 0], ['profiles_id' => $profiles['Reglages'], 'name' => Profile::RIGHT_EXEMPTION]);
      Profile::install(new Migration('652'));
      $this->assertSame(0, $read()['Reglages']);
      $field = array_column(Profile::getRightsMatrix(), 'rights', 'field')[Profile::RIGHT_EXEMPTION];
      $this->assertSame([CREATE], array_keys($field));
   }
}
