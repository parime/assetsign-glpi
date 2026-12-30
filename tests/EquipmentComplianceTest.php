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
use Computer;
use ComputerType;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Asset\AssetDefinition;
use Glpi\Asset\AssetDefinitionManager;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\EquipmentAllocation;
use GlpiPlugin\Assetsign\EquipmentCompliance;
use GlpiPlugin\Assetsign\EquipmentProfile;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;
use Location;
use MassiveAction;
use Phone;
use ReflectionClass;
use User;

/**
 * Issue #611 : profils de dotation, choix pour une personne ou un lieu, conformité et droits.
 */
final class EquipmentComplianceTest extends AssetsignTestCase
{
   private int $entityId;

   private int $laptop;

   private int $desktop;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $this->entityId = $this->createTestEntity(0, 'PHPUnit Dotation ' . random_int(1, mt_getrandmax()));
      $this->activate([$this->entityId]);
      $this->laptop = $this->insert(ComputerType::getTable(), ['name' => 'PHPUnit Portable']);
      $this->desktop = $this->insert(ComputerType::getTable(), ['name' => 'PHPUnit Fixe']);
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   /** @param list<int> $entities */
   private function activate(array $entities): void {
      $_SESSION['glpiactiveentities'] = $entities;
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
      $_SESSION['glpiactive_entity'] = $entities[0];
   }

   /** @param array<string, mixed> $fields */
   private function insert(string $table, array $fields): int {
      global $DB;
      $DB->insert($table, $fields);

      return (int) $DB->insertId();
   }

   private function person(string $realname): User {
      $id = $this->createTestUser('Test', $realname, ['entities_id' => $this->entityId]);
      $this->insert('glpi_profiles_users', ['users_id' => $id, 'profiles_id' => 1, 'entities_id' => $this->entityId]);
      $user = new User();
      $user->getFromDB($id);

      return $user;
   }

   private function location(string $name): Location {
      global $DB;
      $location = new Location();
      $id = $this->createTestLocation($name);
      $DB->update('glpi_locations', ['entities_id' => $this->entityId], ['id' => $id]);
      $location->getFromDB($id);

      return $location;
   }

   /** @param array<string, mixed> $fields */
   private function computer(string $name, array $fields): int {
      return $this->insert(Computer::getTable(), $fields + ['name' => $name, 'entities_id' => $this->entityId, 'computertypes_id' => $this->laptop]);
   }

   /**
    * @param array<string, int> $lines « Computer:3 » => quantité
    * @param array<string, mixed> $extra
    */
   private function profile(array $lines, array $extra = []): EquipmentProfile {
      $profile = new EquipmentProfile();
      $id = $profile->add($extra + [
         'name'            => 'PHPUnit profil ' . random_int(1, mt_getrandmax()),
         'entities_id'     => $this->entityId,
         'is_recursive'    => 1,
         'is_active'       => 1,
         '_lines_type'     => array_keys($lines),
         '_lines_quantity' => array_values($lines),
      ]);
      $this->assertIsInt($id);
      $profile->getFromDB($id);

      return $profile;
   }

   private function director(): EquipmentProfile {
      return $this->profile(['Computer:' . $this->laptop => 1, 'Phone:0' => 1]);
   }

   /** @return array<string, mixed> */
   private function situation(CommonDBTM $target): array {
      $row = EquipmentCompliance::forTarget($target);
      $this->assertNotNull($row);

      return $row;
   }

   // ------------------------------------------------------------------------------------ Profil

   public function testLinesAreCleanedAndMerged(): void {
      $profile = new EquipmentProfile();
      $id = (int) $profile->add([
         'name'            => 'PHPUnit lignes',
         'entities_id'     => $this->entityId,
         '_lines_type'     => ['Phone:0', '', 'User:0', 'Computer:' . $this->laptop, 'Phone:0', 'Monitor:0', ['x']],
         '_lines_quantity' => ['1', '4', '1', '5000', '2', '0', '1'],
      ]);
      $profile->getFromDB($id);

      $this->assertSame([
         ['itemtype' => 'Phone', 'types_id' => 0, 'quantity' => 3],
         ['itemtype' => 'Computer', 'types_id' => $this->laptop, 'quantity' => EquipmentProfile::MAX_QUANTITY],
      ], $profile->getLines());
      $this->assertSame(User::class, $profile->fields['target_itemtype']);
   }

   public function testADeletedTypeStaysInTheProfileUntilRemoved(): void {
      global $DB;
      $profile = $this->director();
      $DB->delete(ComputerType::getTable(), ['id' => $this->laptop]);

      $profile->update(['id' => $profile->getID(), '_lines_type' => ['Computer:' . $this->laptop], '_lines_quantity' => ['1']]);
      $profile->getFromDB($profile->getID());

      $this->assertCount(1, $profile->getLines());
      $this->assertStringContainsString((string) $this->laptop, EquipmentProfile::lineLabel('Computer', $this->laptop));
      $this->assertNotSame('', EquipmentProfile::lineLabel('User', 1), 'Type non géré : libellé générique, sans erreur.');
   }

   public function testAReplacedTypeIsReplacedInTheProfiles(): void {
      $profile = $this->profile(['Computer:' . $this->laptop => 1, 'Computer:' . $this->desktop => 1]);
      $type = new ComputerType();
      $type->getFromDB($this->laptop);

      $type->delete(['id' => $this->laptop, '_replace_by' => $this->desktop], true);
      $profile->getFromDB($profile->getID());

      $this->assertSame([['itemtype' => 'Computer', 'types_id' => $this->desktop, 'quantity' => 2]], $profile->getLines());
   }

   public function testTheTargetOfAUsedProfileDoesNotChange(): void {
      $profile = $this->director();
      $this->assertTrue($profile->update(['id' => $profile->getID(), 'target_itemtype' => Location::class]));
      $profile->update(['id' => $profile->getID(), 'target_itemtype' => User::class]);
      $this->assertTrue(EquipmentAllocation::assign($this->person('Cible'), $profile->getID()));

      $this->assertFalse($profile->update(['id' => $profile->getID(), 'target_itemtype' => Location::class]));
      $this->assertTrue($profile->isUsed());
   }

   public function testTheProfileFormShowsItsLines(): void {
      $profile = $this->director();
      ob_start();
      $profile->showForm($profile->getID());
      $html = (string) ob_get_clean();

      $this->assertStringContainsString('value="Computer:' . $this->laptop . '" selected', $html);
      $this->assertStringContainsString('name="target_itemtype"', $html);
      $this->assertStringContainsString('name="count_assigned"', $html);
   }

   // ------------------------------------------------------------------------------- Conformité

   public function testAPersonIsCompliantThenNot(): void {
      $person = $this->person('Conforme');
      $this->assertSame(EquipmentCompliance::NONE, $this->situation($person)['status'], 'Sans profil, jamais non conforme.');
      EquipmentAllocation::assign($person, $this->director()->getID());

      $row = $this->situation($person);
      $this->assertSame(EquipmentCompliance::MISSING, $row['status']);
      $this->assertCount(2, $row['missing']);

      $this->computer('PHPUnit PC', ['users_id' => $person->getID()]);
      $this->insert(Phone::getTable(), ['name' => 'PHPUnit Tel', 'entities_id' => $this->entityId, 'users_id' => $person->getID()]);
      $this->assertSame(EquipmentCompliance::OK, $this->situation($person)['status']);

      $this->computer('PHPUnit fixe', ['users_id' => $person->getID(), 'computertypes_id' => $this->desktop]);
      $row = $this->situation($person);
      $this->assertSame(EquipmentCompliance::SURPLUS, $row['status']);
      $this->assertSame(['PHPUnit fixe'], array_column($row['surplus'][0]['items'], 'name'));
   }

   public function testTrashTemplatesAndRetiredStatesDoNotCount(): void {
      $retired = $this->createTestState('PHPUnit reforme');
      $this->insert(Config::getTable(), ['entities_id' => $this->entityId, 'retired_states' => json_encode([$retired])]);
      $person = $this->person('Exclus');
      EquipmentAllocation::assign($person, $this->profile(['Computer:0' => 1])->getID());
      foreach ([['is_deleted' => 1], ['is_template' => 1], ['states_id' => $retired]] as $index => $fields) {
         $this->computer('PHPUnit exclu ' . $index, $fields + ['users_id' => $person->getID()]);
      }

      $row = $this->situation($person);
      $this->assertSame(EquipmentCompliance::MISSING, $row['status']);
      $this->assertSame([], $row['items']);
   }

   public function testACustomAssetCanBeExpected(): void {
      global $CFG_GLPI;
      $savedTypes = $CFG_GLPI['asset_types'];
      $definition = new AssetDefinition();
      $definition->getFromDB((int) $definition->add([
         'system_name' => 'Phpunitdotation' . random_int(1000, 9999), 'label' => 'Casque', 'is_active' => 1,
         'capacities' => [], 'profiles' => [],
      ]));
      $manager = AssetDefinitionManager::getInstance();
      $definitions = (new ReflectionClass($manager))->getParentClass()->getProperty('definitions');
      $savedDefinitions = $definitions->getValue($manager);
      try {
         $manager->registerDefinition($definition);
         $manager->bootstrapDefinition($definition);
         $class = $definition->getAssetClassName();
         if (!in_array($class, $CFG_GLPI['asset_types'], true)) {
            $CFG_GLPI['asset_types'][] = $class;
         }
         $person = $this->person('Casque');
         $profile = $this->profile([$class . ':0' => 1]);
         EquipmentAllocation::assign($person, $profile->getID());
         $this->assertSame(EquipmentCompliance::MISSING, $this->situation($person)['status']);

         $id = (new $class())->add(['name' => 'PHPUnit casque', 'entities_id' => $this->entityId, 'users_id' => $person->getID()]);
         $this->assertIsInt($id);
         $this->assertSame(EquipmentCompliance::OK, $this->situation($person)['status']);
      } finally {
         // La base est restaurée par le test : la définition ne doit pas rester en mémoire.
         $definitions->setValue($manager, $savedDefinitions);
         $CFG_GLPI['asset_types'] = $savedTypes;
      }
   }

   public function testATypeNotManagedByAssetSignIsNotASurplus(): void {
      $this->insert(Config::getTable(), ['entities_id' => $this->entityId, 'managed_itemtypes' => json_encode(['Computer'])]);
      $person = $this->person('Types');
      EquipmentAllocation::assign($person, $this->profile(['Phone:0' => 1])->getID());
      $this->insert('glpi_monitors', ['name' => 'PHPUnit ecran', 'entities_id' => $this->entityId, 'users_id' => $person->getID()]);
      $this->assertSame([], $this->situation($person)['surplus'], 'Écran ni attendu ni géré.');

      $this->insert(Phone::getTable(), ['name' => 'PHPUnit tel', 'entities_id' => $this->entityId, 'users_id' => $person->getID()]);
      $this->assertSame(EquipmentCompliance::OK, $this->situation($person)['status'], 'Un type attendu compte, même non géré.');
   }

   public function testHiddenEquipmentIsCountedButNeverNamed(): void {
      $other = $this->createTestEntity(0, 'PHPUnit Dotation cachee');
      $this->activate([$this->entityId]);
      $person = $this->person('Cache');
      EquipmentAllocation::assign($person, $this->profile(['Computer:0' => 1])->getID());
      $this->computer('PHPUnit PC secret', ['users_id' => $person->getID(), 'entities_id' => $other]);

      $row = $this->situation($person);
      $this->assertSame(EquipmentCompliance::OK, $row['status']);
      $this->assertSame(1, $row['hidden']);

      $this->insert('glpi_monitors', ['name' => 'PHPUnit ecran secret', 'entities_id' => $other, 'users_id' => $person->getID()]);
      $compliance = new EquipmentCompliance(User::class);
      $rows = $compliance->filter(EquipmentCompliance::readFilters(['name' => 'Cache']));
      $this->assertSame('', $rows[0]['surplus'][0]['label'], 'Même le type n\'est pas dit.');
      $html = $this->tab($person) . $compliance->toCsv($rows);
      $this->assertStringNotContainsString('secret', $html);
      $this->assertStringContainsString(EquipmentCompliance::hiddenText(2), $html);
   }

   /** Droit limité au matériel possédé : même résultat que can(). */
   public function testAPartialReadRightHidesTheOthersEquipment(): void {
      $person = $this->person('Partiel');
      EquipmentAllocation::assign($person, $this->profile(['Computer:0' => 1])->getID());
      $id = $this->computer('PHPUnit PC partiel', ['users_id' => $person->getID()]);
      $_SESSION['glpiactiveprofile']['computer'] = READ_OWNED;
      $_SESSION['glpigroups'] = [];

      $this->assertFalse((new Computer())->can($id, READ));
      $this->assertSame(1, $this->situation($person)['hidden']);
      $_SESSION['glpiactiveprofile']['computer'] = 0;
      $this->assertSame(1, $this->situation($person)['hidden']);
   }

   public function testALocationCountsItsOwnEquipment(): void {
      $room = $this->location('PHPUnit Salle');
      $profile = $this->profile(['Computer:0' => 1], ['target_itemtype' => Location::class]);
      $this->assertTrue(EquipmentAllocation::assign($room, $profile->getID()));
      $this->computer('PHPUnit PC salle', ['locations_id' => $room->getID()]);
      $this->computer('PHPUnit PC visiteur', ['locations_id' => $room->getID(), 'users_id' => $this->person('Visiteur')->getID()]);
      $this->assertSame(EquipmentCompliance::OK, $this->situation($room)['status']);
      $this->assertStringContainsString('PHPUnit PC salle', $this->tab($room));

      $profile->update(['id' => $profile->getID(), 'count_assigned' => 1]);
      $row = $this->situation($room);
      $this->assertSame(EquipmentCompliance::SURPLUS, $row['status']);
      $this->assertTrue($row['surplus'][0]['choice'], 'Un de trop parmi deux.');
      $this->assertStringContainsString('PHPUnit PC visiteur', (new EquipmentCompliance(Location::class))->toCsv([$row]));
   }

   public function testListFiltersAndStatistics(): void {
      global $DB;
      $profile = $this->director();
      $missing = $this->person('Émilie');
      $without = $this->person('Sansprofil');
      EquipmentAllocation::assign($missing, $profile->getID());
      $group = $this->insert('glpi_groups', ['name' => 'PHPUnit groupe', 'completename' => 'PHPUnit groupe', 'entities_id' => $this->entityId]);
      $this->insert('glpi_groups_users', ['groups_id' => $group, 'users_id' => $missing->getID()]);
      $compliance = new EquipmentCompliance(User::class);
      $ids = static fn (array $filters): array => array_column($compliance->filter(EquipmentCompliance::readFilters($filters)), 'id');

      $this->assertSame([$missing->getID()], $ids([]));
      $this->assertSame([$missing->getID()], $ids(['name' => 'emilie', 'status' => 'ko', 'profile' => $profile->getID()]));
      $this->assertSame([$missing->getID()], $ids(['status' => 'missing', 'groups_id' => $group]));
      $this->assertSame([], $ids(['status' => 'ok']));
      $this->assertSame([], $ids(['status' => 'surplus']));
      $this->assertContains($without->getID(), $ids(['status' => 'none']));
      $this->assertSame('', EquipmentCompliance::readFilters(['status' => 'x', 'name' => ['a'], 'profile' => ['b']])['status']);

      $stats = $compliance->stats();
      $this->assertSame([[1, 0, 1, 0, 0]], array_map(static fn (array $s): array => [$s['total'], $s['ok'], $s['missing'], $s['surplus'], $s['rate']], $stats['profiles']));
      $this->assertGreaterThanOrEqual(1, $stats['none']);

      // Profil désactivé, puis d'une autre entité : sans profil, avec la raison.
      $DB->update(EquipmentProfile::getTable(), ['is_active' => 0], ['id' => $profile->getID()]);
      $this->assertStringContainsString($profile->fields['name'], $this->situation($missing)['note']);
      $other = $this->createTestEntity(0, 'PHPUnit Dotation autre');
      $this->activate([$this->entityId]);
      $DB->update(EquipmentProfile::getTable(), ['entities_id' => $other], ['id' => $profile->getID()]);
      $row = $this->situation($missing);
      $this->assertSame(EquipmentCompliance::NONE, $row['status']);
      $this->assertStringNotContainsString($profile->fields['name'], $row['note']);
      $this->assertFalse(EquipmentAllocation::canAssign($missing), 'Un profil non visible n\'est pas remplacé.');
   }

   /** Le nombre de requêtes ne dépend pas du nombre de personnes. */
   public function testTheNumberOfQueriesIsConstant(): void {
      $profile = $this->director()->getID();
      $add = function (int $count) use ($profile): void {
         for ($i = 0; $i < $count; $i++) {
            $person = $this->person('Requete' . $i);
            EquipmentAllocation::assign($person, $profile);
            $this->computer('PHPUnit PC', ['users_id' => $person->getID()]);
         }
      };
      $queries = static function (): int {
         global $DB;
         $before = (int) $DB->doQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetch_assoc()['Value'];
         (new EquipmentCompliance(User::class))->stats();

         return (int) $DB->doQuery("SHOW SESSION STATUS LIKE 'Questions'")->fetch_assoc()['Value'] - $before;
      };
      $add(2);
      $queries();
      $first = $queries();
      $add(10);

      $this->assertSame($first, $queries());
   }

   // --------------------------------------------------------------------------- Choix du profil

   private function tab(CommonDBTM $target): string {
      ob_start();
      $shown = EquipmentAllocation::displayTabContentForItem($target);
      $html = (string) ob_get_clean();
      $this->assertTrue($shown);

      return $html;
   }

   public function testNothingAppearsBeforeTheFirstProfile(): void {
      global $DB;
      $DB->update(EquipmentProfile::getTable(), ['is_active' => 0], ['id' => ['>', 0]]);
      $person = $this->person('Rien');

      $this->assertFalse(EquipmentAllocation::getMenuContent());
      $this->assertSame('', (new EquipmentAllocation())->getTabNameForItem($person));
      $this->assertSame([], EquipmentAllocation::massiveActionsFor(User::class));
      $this->assertSame([], EquipmentAllocation::searchOptionsFor(User::class));

      $this->director();
      $this->assertIsArray(EquipmentAllocation::getMenuContent());
      $this->assertArrayHasKey(EquipmentAllocation::class, MenuSection::visiblePages());
      $this->assertNotSame('', (new EquipmentAllocation())->getTabNameForItem($person));
      $this->assertCount(1, EquipmentAllocation::massiveActionsFor(User::class));
      $this->assertCount(1, EquipmentAllocation::searchOptionsFor(User::class));
      $this->assertSame([], EquipmentAllocation::massiveActionsFor(Location::class), 'Aucun profil de lieu.');
      $this->assertSame([], EquipmentAllocation::massiveActionsFor('Computer'));
   }

   public function testTheChoiceIsLimitedToTheEntityOfThePerson(): void {
      $other = $this->createTestEntity(0, 'PHPUnit Dotation B');
      $person = $this->person('Entite');
      $foreign = $this->profile(['Phone:0' => 1], ['entities_id' => $other]);
      $room = $this->profile(['Phone:0' => 1], ['target_itemtype' => Location::class]);
      $good = $this->director();

      $this->assertSame([$good->getID()], array_keys(EquipmentAllocation::choicesFor($person)));
      $this->assertFalse(EquipmentAllocation::assign($person, $foreign->getID()));
      $this->assertFalse(EquipmentAllocation::assign($person, $room->getID()));
      $this->assertTrue(EquipmentAllocation::assign($person, $good->getID()));
      $this->assertSame($good->getID(), EquipmentAllocation::profileOf($person));
      $this->assertSame(1, countElementsInTable('glpi_logs', ['itemtype' => User::class, 'items_id' => $person->getID(), 'new_value' => ['LIKE', '%' . $good->fields['name'] . '%']]));
      $this->assertTrue(EquipmentAllocation::assign($person, 0));
      $this->assertSame(0, EquipmentAllocation::profileOf($person));
   }

   public function testChoosingNeedsBothRights(): void {
      $person = $this->person('Droits');
      $this->director();
      $this->assertTrue(EquipmentAllocation::canAssign($person));
      $this->assertStringContainsString('name="equipment_profile"', $this->tab($person));

      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      $this->assertFalse(EquipmentAllocation::canAssign($person));
      $this->assertStringNotContainsString('name="equipment_profile"', $this->tab($person));
      $this->assertSame([], EquipmentAllocation::massiveActionsFor(User::class));

      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ | UPDATE;
      $_SESSION['glpiactiveprofile']['user'] = READ;
      $this->assertFalse(EquipmentAllocation::canAssign($person));

      $_SESSION['glpiactiveprofile']['user'] = 0;
      $this->assertFalse(EquipmentAllocation::displayTabContentForItem($person));
      $this->assertFalse(EquipmentAllocation::canViewTarget('Computer'));
   }

   public function testMassiveAction(): void {
      $first = $this->person('Masse1');
      $second = $this->person('Masse2');
      $profile = $this->director();
      $run = static function (mixed $value) use ($first, $second): array {
         $ids = [$first->getID(), $second->getID(), 999999999];

         return (new MassiveAction([
            'items'             => [User::class => array_combine($ids, $ids)],
            'action'            => EquipmentAllocation::ACTION,
            'processor'         => EquipmentAllocation::class,
            'action_name'       => EquipmentAllocation::ACTION,
            'equipment_profile' => $value,
         ], [], 'process'))->process();
      };

      $results = $run((string) $profile->getID());
      $this->assertSame([2, 1], [$results['ok'], $results['noright']]);
      $this->assertSame(2, EquipmentAllocation::countUses($profile->getID()));
      $this->assertSame(3, $run('')['ko'], 'Sans choix, rien ne change.');
      $this->assertSame(2, $run('999999999')['ko']);
      $this->assertSame(2, $run('0')['ok']);
      $this->assertSame(0, EquipmentAllocation::countUses($profile->getID()));
   }

   public function testTheMassiveActionMessageIsEscaped(): void {
      global $DB;
      $person = $this->person('Balise');
      $DB->update('glpi_users', ['realname' => '<b>Balise</b>'], ['id' => $person->getID()]);
      $elsewhere = $this->createTestEntity(0, 'PHPUnit Ailleurs ' . random_int(1, mt_getrandmax()));
      $profile = $this->profile([], ['entities_id' => $elsewhere, 'is_recursive' => 0]);

      $results = (new MassiveAction([
         'items'             => [User::class => [$person->getID() => $person->getID()]],
         'action'            => EquipmentAllocation::ACTION,
         'processor'         => EquipmentAllocation::class,
         'action_name'       => EquipmentAllocation::ACTION,
         'equipment_profile' => (string) $profile->getID(),
      ], [], 'process'))->process();

      $this->assertSame(1, $results['ko']);
      $this->assertStringContainsString('&lt;b&gt;Balise', $results['messages'][0]);
      $this->assertStringNotContainsString('<b>', $results['messages'][0]);
   }

   public function testTheChoiceDisappearsWithThePersonTheLocationOrTheProfile(): void {
      $person = $this->person('Purge');
      $kept = $this->person('Garde');
      $room = $this->location('PHPUnit Salle purge');
      $old = $this->director();
      $new = $this->director();
      $forRooms = $this->profile([], ['target_itemtype' => Location::class]);
      EquipmentAllocation::assign($person, $old->getID());
      EquipmentAllocation::assign($kept, $old->getID());
      EquipmentAllocation::assign($room, $forRooms->getID());

      $person->delete(['id' => $person->getID()], true);
      $this->assertSame(1, EquipmentAllocation::countUses($old->getID()));
      $room->delete(['id' => $room->getID()], true);
      $this->assertSame(0, EquipmentAllocation::countUses($forRooms->getID()));

      $old->delete(['id' => $old->getID(), '_replace_by' => $new->getID()], true);
      $this->assertSame($new->getID(), EquipmentAllocation::profileOf($kept));
      $new->delete(['id' => $new->getID(), '_replace_by' => $forRooms->getID()], true);
      $this->assertSame(0, EquipmentAllocation::profileOf($kept), 'Un profil de lieu ne remplace pas celui d\'une personne.');
   }

   // ----------------------------------------------------------------------- Préparer une attribution

   public function testTheNewAttributionPageOffersWhatIsMissing(): void {
      $person = $this->person('Attribution');
      EquipmentAllocation::assign($person, $this->director()->getID());
      $this->computer('PHPUnit portable en stock', []);
      $this->computer('PHPUnit fixe en stock', ['computertypes_id' => $this->desktop]);
      $this->assertStringContainsString('for_user=' . $person->getID(), $this->tab($person));

      ob_start();
      Assetsign::showNewAttribution('', null, $person);
      $html = (string) ob_get_clean();

      $this->assertStringContainsString('PHPUnit portable en stock', $html);
      $this->assertStringNotContainsString('PHPUnit fixe en stock', $html);
      $this->assertStringContainsString('for_user=' . $person->getID(), $html);
   }

   public function testThePageEscapesNames(): void {
      global $DB;
      $person = $this->person('Balise');
      $DB->update('glpi_users', ['realname' => '<b>Balise</b>'], ['id' => $person->getID()]);
      EquipmentAllocation::assign($person, $this->profile(['Phone:0' => 1], ['name' => '<i>Profil</i>'])->getID());
      $this->computer('<u>PC</u>', ['users_id' => $person->getID()]);
      $compliance = new EquipmentCompliance(User::class);
      $html = TemplateRenderer::getInstance()->render('@assetsign/equipment_compliance.html.twig', [
         'target' => User::class, 'target_labels' => [User::class => 'U'], 'is_user' => true,
         'stats' => $compliance->stats(), 'status_labels' => EquipmentCompliance::statusLabels(),
         'filters' => EquipmentCompliance::readFilters([]),
         'rows' => EquipmentAllocation::forDisplay($compliance->filter(EquipmentCompliance::readFilters([])), User::class),
         'count' => 1, 'start' => 0, 'limit' => 15, 'self_url' => '/x', 'profiles_url' => '', 'search_url' => '/y',
         'group_dropdown_safe_html' => '',
      ]);

      $this->assertStringContainsString('data-equipment-status="both"', $html);
      foreach (['<b>Balise', '<i>Profil', '<u>PC'] as $raw) {
         $this->assertStringNotContainsString($raw, $html);
      }
   }
}
