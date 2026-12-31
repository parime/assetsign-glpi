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

use Computer;
use Glpi\Asset\AssetDefinition;
use Glpi\Asset\AssetDefinitionManager;
use Glpi\CustomObject\AbstractDefinitionManager;
use GlpiPlugin\Assetsign\Accessory;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignAccessory;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\DamageMarker;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\OfflineApp;
use GlpiPlugin\Assetsign\OfflineCreation;
use GlpiPlugin\Assetsign\OfflineSync;
use GlpiPlugin\Assetsign\Profile;

/**
 * Issue #377, second lot : repères déjà posés, contrôle du retour et fiches préparées sans réseau.
 */
final class OfflineCreationTest extends AssetsignTestCase
{
   private const USER = 2;

   private int $entity;

    /** @var array<string, mixed> */
   private array $session = [];

   protected function setUp(): void {
       parent::setUp();
       $this->session = $_SESSION;
       $this->entity = $this->entity('PHPUnit fiches hors ligne');
       $this->enter($this->entity);
       $_SESSION['glpiID'] = self::USER;
   }

   protected function tearDown(): void {
       $_SESSION = $this->session;
       parent::tearDown();
   }

    /** @param array<string, mixed> $settings */
   private function entity(string $name, array $settings = []): int {
       $entity = $this->createTestEntity(0, $name);
       Config::upsertForEntity($entity, $settings + [
           'enable_offline_app' => 1, 'enable_observations' => 1, 'enable_damage_annotation' => 1,
           'sign_on_assignment' => 1, 'sign_on_return' => 1, 'sign_on_reassignment' => 1,
           'confirm_before_sending' => Config::SENDING_IMMEDIATE,
       ]);
       return $entity;
   }

   private function enter(int $entity): void {
       $_SESSION['glpiactive_entity'] = $entity;
       $_SESSION['glpiactiveentities'] = [$entity];
       $_SESSION['glpiactiveentities_string'] = (string) $entity;
   }

    /** @param array<string, mixed> $extra */
   private function person(string $realname, ?int $entity = null, array $extra = []): int {
       global $DB;
       $id = $this->createTestUser('Camille', $realname, $extra);
       // Sans le profil que GLPI donne d'office dans l'entite courante.
       $DB->delete('glpi_profiles_users', ['users_id' => $id]);
       (new \Profile_User())->add(['users_id' => $id, 'profiles_id' => 1, 'entities_id' => $entity ?? $this->entity, 'is_recursive' => 0]);
       return $id;
   }

    /** Materiel attribue en base : l'affectation de depart ne cree pas de fiche hors sujet. */
   private function computer(string $name, int $holder = 0, ?int $entity = null): Computer {
       global $DB;
       $computer = $this->createTestComputer($entity ?? $this->entity, $name);
       $DB->update('glpi_computers', ['users_id' => $holder], ['id' => $computer->getID()]);
       $computer->getFromDB($computer->getID());
       return $computer;
   }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
   private function entry(string $kind, int $id, array $payload): array {
       $hex = bin2hex(random_bytes(16));
       return [
           'uuid'        => implode('-', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20)]),
           'account'     => (string) self::USER, 'kind' => $kind, 'items_id' => (string) $id,
           'device_time' => '2026-03-04T09:15:30.250Z', 'payload' => json_encode($payload),
       ];
   }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
   private function push(array $entry): array {
       return OfflineSync::push($entry, null, self::USER, $_SESSION['glpiactiveentities']);
   }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
   private function creation(Computer $computer, int $type, array $payload = []): array {
       $device = OfflineApp::prepare([], [], ['Computer:' . $computer->getID()])['items'][0] ?? ['base' => ''];
       return $this->entry(OfflineSync::KIND_SHEET, $computer->getID(), $payload + ['itemtype' => 'Computer', 'type' => $type, 'base' => $device['base']]);
   }

   private static function holderOf(Computer $computer): int {
       $computer->getFromDB($computer->getID());
       return (int) $computer->fields['users_id'];
   }

   private static function lastSheet(Computer $computer): Assetsign {
       $sheet = new Assetsign();
       $sheet->getFromDB(Assetsign::latestIdFor('Computer', $computer->getID()));
       return $sheet;
   }

    /** Une creation refusee ne laisse ni fiche, ni changement d'utilisateur, ni accuse de reception. */
   private function assertRefused(array $entry, Computer $computer, string $why): void {
       $holder = self::holderOf($computer);
       $before = Assetsign::latestIdFor('Computer', $computer->getID());
       $receipts = countElementsInTable(OfflineSync::TABLE);
       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($entry)['result'], $why);
       $this->assertSame($holder, self::holderOf($computer), $why);
       $this->assertSame($before, Assetsign::latestIdFor('Computer', $computer->getID()), $why);
       $this->assertSame($receipts, countElementsInTable(OfflineSync::TABLE), $why);
   }

   private function returnSheet(): Assetsign {
       return $this->createBareAssetsign($this->entity, Assetsign::TYPE_RETURN, Assetsign::STATUS_DRAFT, $this->person('Rendante'));
   }

   public function testItemsAndPeopleTakenAreLimitedToTheChosenOnesWithinReach(): void {
       $other = $this->entity('PHPUnit hors ligne, ailleurs');
       $off = $this->entity('PHPUnit hors ligne, option retiree', ['enable_offline_app' => 0]);
       $foreign = $this->computer('PHPUnit PC ailleurs', 0, $other);
       $disabled = $this->computer('PHPUnit PC option retiree', 0, $off);
       $holder = $this->person('Detentrice');
       $mine = $this->computer('PHPUnit PC emporte', $holder);
       $this->computer('PHPUnit PC non choisi');
       // Une personne d'une autre entite est controlee par tests/security : en ligne de commande, GLPI voit tous les comptes.
       $person = $this->person('Choisie');
       $inactive = $this->person('Inactive', null, ['is_active' => 0]);
       $this->enter($this->entity);
       $_SESSION['glpiactiveentities'][] = $off;

       $data = OfflineApp::prepare(
           [],
           [],
           ['Computer:' . $mine->getID(), 'Computer:' . $foreign->getID(), 'Computer:' . $disabled->getID(), 'User:2', 'illisible'],
           [$person, $inactive, 999999999]
       );
       $this->assertSame([$mine->getID()], array_column($data['items'], 'id'));
       $this->assertSame([$person], array_column($data['people'], 'id'));
       $this->assertSame(6, $data['skipped']);
       $this->assertEqualsCanonicalizing(
           ['itemtype', 'id', 'name', 'serial', 'holder', 'holder_id', 'handover', 'return', 'observations_enabled', 'base'],
           array_keys($data['items'][0])
       );
       $this->assertStringContainsString('Detentrice', $data['items'][0]['holder']);
       $this->assertTrue($data['items'][0]['handover']);
       $this->assertTrue($data['items'][0]['return']);
       $this->assertSame(['id', 'name'], array_keys($data['people'][0]));
       $this->assertStringNotContainsString('non choisi', (string) json_encode($data));
   }

   public function testSearchFindsAndExplainsWhatCannotBeTaken(): void {
       $off = $this->entity('PHPUnit hors ligne, sans option', ['enable_offline_app' => 0]);
       $free = $this->computer('PHPUnitcherche libre');
       $disabled = $this->computer('PHPUnitcherche sans option', 0, $off);
       $_SESSION['glpiactiveentities'] = [$this->entity, $off];

       $this->assertSame([], OfflineCreation::search('P'));
       $found = array_column(OfflineCreation::search('PHPUnitcherche'), null, 'key');
       $this->assertCount(2, $found);
       $this->assertSame('', $found['Computer:' . $free->getID()]['reason']);
       $this->assertNotSame('', $found['Computer:' . $disabled->getID()]['reason']);

       Config::upsertForEntity($this->entity, ['enable_offline_app' => 1, 'sign_on_assignment' => 0, 'sign_on_return' => 0, 'sign_on_reassignment' => 0]);
       $this->assertNotSame('', array_column(OfflineCreation::search('PHPUnitcherche'), null, 'key')['Computer:' . $free->getID()]['reason']);
       $this->assertSame([], OfflineApp::prepare([], [], ['Computer:' . $free->getID()])['items']);
   }

   public function testHandoverIsCreatedOnceAsADraftThroughTheUsualPath(): void {
       $person = $this->person('Receveuse');
       $computer = $this->computer('PHPUnit PC a remettre');
       $entry = $this->creation($computer, Assetsign::TYPE_HANDOVER, ['users_id' => $person, 'observations' => 'Rayure <b>capot</b>']);

       $first = $this->push($entry);
       $this->assertSame(OfflineSync::RESULT_DONE, $first['result'], $first['message']);
       $this->assertArrayNotHasKey('sheet', $first);
       $sheet = self::lastSheet($computer);
       $this->assertSame($sheet->getLinkURL(), $first['url']);
       $this->assertSame($person, self::holderOf($computer));
       // L'entite envoie d'office : la fiche reste pourtant un brouillon.
       $this->assertSame(Assetsign::STATUS_DRAFT, (int) $sheet->fields['status']);
       $this->assertSame(Assetsign::TYPE_HANDOVER, (int) $sheet->fields['type']);
       $this->assertSame($person, (int) $sheet->fields['users_id']);
       $this->assertSame(self::USER, (int) $sheet->fields['users_id_tech']);
       $this->assertSame('Rayure <b>capot</b>', $sheet->fields['observations']);
       $this->assertSame(1, countElementsInTable('glpi_logs', [
           'itemtype' => Assetsign::class, 'items_id' => $sheet->getID(),
           'new_value' => ['LIKE', '%' . \Html::convDateTime(OfflineSync::parseDeviceTime('2026-03-04T09:15:30.250Z')) . '%'],
       ]));

       // Reponse perdue, meme saisie renvoyee : meme fiche, meme adresse.
       $again = $this->push($entry);
       $this->assertTrue($again['replayed']);
       $this->assertSame($first['url'], $again['url']);
       $this->assertSame(1, countElementsInTable(Assetsign::getTable(), ['itemtype' => 'Computer', 'items_id' => $computer->getID()]));
   }

   public function testReturnIsCreatedForTheCurrentHolder(): void {
       $holder = $this->person('Rendeuse');
       $computer = $this->computer('PHPUnit PC a reprendre', $holder);

       // Une personne glissee dans la saisie est ignoree : la restitution est celle du detenteur.
       $result = $this->push($this->creation($computer, Assetsign::TYPE_RETURN, ['users_id' => $this->person('Autre')]));
       $this->assertSame(OfflineSync::RESULT_DONE, $result['result'], $result['message']);
       $sheet = self::lastSheet($computer);
       $this->assertSame(Assetsign::TYPE_RETURN, (int) $sheet->fields['type']);
       $this->assertSame(Assetsign::STATUS_DRAFT, (int) $sheet->fields['status']);
       $this->assertSame($holder, (int) $sheet->fields['users_id']);
       $this->assertSame(0, self::holderOf($computer));
   }

   public function testItemHandedOverMeanwhileIsAConflictUntilThePersonDecides(): void {
       global $DB;
       $person = $this->person('Prevue');
       $colleague = $this->person('Servie');
       $computer = $this->computer('PHPUnit PC dispute');
       $entry = $this->creation($computer, Assetsign::TYPE_HANDOVER, ['users_id' => $person]);
       $DB->update('glpi_computers', ['users_id' => $colleague], ['id' => $computer->getID()]);

       $conflict = $this->push($entry);
       $this->assertSame(OfflineSync::RESULT_CONFLICT, $conflict['result']);
       $this->assertStringContainsString('Servie', $conflict['server']['holder']);
       $this->assertSame('', $conflict['server']['last_sheet']);
       $this->assertSame($colleague, self::holderOf($computer));
       $this->assertSame(0, Assetsign::latestIdFor('Computer', $computer->getID()));

       // « Creer la fiche quand meme » : elle repart de la situation que la personne vient de voir.
       $payload = json_decode($entry['payload'], true);
       $entry['payload'] = json_encode(['base' => $conflict['server']['base']] + $payload);
       $this->assertSame(OfflineSync::RESULT_DONE, $this->push($entry)['result']);
       $this->assertSame($person, self::holderOf($computer));

       // Une fiche preparee entre-temps, sans changement d'utilisateur, est aussi signalee.
       $late = $this->push(['uuid' => $this->entry('x', 1, [])['uuid']] + $entry);
       $this->assertSame(OfflineSync::RESULT_CONFLICT, $late['result']);
       $this->assertNotSame('', $late['server']['last_sheet']);
   }

   public function testCreationKeepsEveryServerCheck(): void {
       $other = $this->entity('PHPUnit hors ligne, voisine');
       $person = $this->person('Controlee');
       $computer = $this->computer('PHPUnit PC controle', $person);
       $foreign = $this->computer('PHPUnit PC voisin', 0, $other);
       $elsewhere = $this->person('Dailleurs', $other);
       $inactive = $this->person('Partie', null, ['is_active' => 0]);
       $this->enter($this->entity);
       $handover = Assetsign::TYPE_HANDOVER;

       $this->assertRefused($this->creation($foreign, $handover, ['users_id' => $person]), $foreign, 'materiel d\'une autre entite');
       $this->assertRefused($this->creation($computer, Assetsign::TYPE_DON, ['users_id' => $person]), $computer, 'don');
       $this->assertRefused($this->creation($computer, $handover, ['itemtype' => 'User', 'users_id' => $person]), $computer, 'type non gere');
       $this->assertRefused($this->creation($computer, $handover, ['users_id' => $person]), $computer, 'deja a cette personne');
      foreach ([0, $inactive, $elsewhere, 999999999] as $id) {
          $this->assertRefused($this->creation($computer, $handover, ['users_id' => $id]), $computer, 'personne ' . $id);
      }
       // Personne lisible, mais sans acces a l'entite du materiel.
       $_SESSION['glpiactiveentities'] = [$this->entity, $other];
       $this->assertRefused($this->creation($computer, $handover, ['users_id' => $elsewhere]), $computer, 'personne d\'une autre entite');
       $this->enter($this->entity);

       $entry = $this->creation($computer, Assetsign::TYPE_RETURN);
       $right = $_SESSION['glpiactiveprofile']['computer'];
       $_SESSION['glpiactiveprofile']['computer'] = READ;
       $this->assertRefused($entry, $computer, 'sans droit de modifier le materiel');
       $_SESSION['glpiactiveprofile']['computer'] = $right;

       Config::upsertForEntity($this->entity, ['enable_offline_app' => 1, 'sign_on_return' => 0]);
       $this->assertRefused($entry, $computer, 'restitution desactivee');
       Config::upsertForEntity($this->entity, ['enable_offline_app' => 0, 'sign_on_return' => 1]);
       $this->assertRefused($entry, $computer, 'application desactivee');
   }

   public function testItemOfAnOpenDepartureCannotBeReturnedTwice(): void {
       global $DB;
       $holder = $this->person('Partante');
       $computer = $this->computer('PHPUnit PC du depart', $holder);
       $DB->insert(Departure::getTable(), ['entities_id' => $this->entity, 'users_id' => $holder, 'status' => DepartureLogic::STATUS_OPEN]);
       $departure = $DB->insertId();
       $sheet = $this->createBareAssetsign($this->entity, Assetsign::TYPE_RETURN, Assetsign::STATUS_DRAFT, $holder);
       $DB->update(Assetsign::getTable(), ['items_id' => $computer->getID(), 'plugin_assetsign_departures_id' => $departure], ['id' => $sheet->getID()]);

       $device = OfflineApp::prepare([], [], ['Computer:' . $computer->getID()])['items'][0];
       $this->assertFalse($device['return']);
       $this->assertTrue($device['handover']);
       $this->assertRefused($this->creation($computer, Assetsign::TYPE_RETURN), $computer, 'dossier de depart');
   }

   public function testKnownMarkersAreTakenAndNeverSentAgain(): void {
       $sheet = $this->createBareAssetsign($this->entity, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT);
       DamageMarker::addMarker($sheet->getID(), 1, 12.5, 40.0, 'Coin fêlé', DamageMarker::SEVERITY_MAJOR);

       $device = OfflineApp::prepare([], [$sheet->getID()])['sheets'][0];
       $this->assertSame([['view_index' => 1, 'x' => 12.5, 'y' => 40.0, 'description' => 'Coin fêlé', 'severity' => 1]], $device['markers']);
       $this->assertNull($device['returns']);

       $new = ['base' => $device['base'], 'markers' => [['view_index' => 0, 'x' => 1, 'y' => 2]]];
       $this->assertSame(OfflineSync::RESULT_DONE, $this->push($this->entry(OfflineSync::KIND_CONDITION, $sheet->getID(), $new))['result']);
       $this->assertCount(2, DamageMarker::getForAssetsign($sheet->getID()));

       Config::upsertForEntity($this->entity, ['enable_offline_app' => 1, 'enable_damage_annotation' => 0]);
       $this->assertSame([], OfflineApp::prepare([], [$sheet->getID()])['sheets'][0]['markers']);
   }

   public function testReturnCheckFollowsTheRulesOfTheSheet(): void {
       $sheet = $this->returnSheet();
       $holder = (int) $sheet->fields['users_id'];
       $screen = $this->computer('PHPUnit ecran rendu', $holder);
       $dock = $this->computer('PHPUnit station manquante', $holder);
       $this->assertNull(AssetsignItem::attach($sheet, 'Computer', $screen->getID()));
       $this->assertNull(AssetsignItem::attach($sheet, 'Computer', $dock->getID()));
      foreach (['PHPUnit souris', 'PHPUnit sacoche'] as $name) {
          AssetsignAccessory::attach($sheet->getID(), (int) (new Accessory())->add(['name' => $name, 'entities_id' => $this->entity, 'is_active' => 1]), 2);
      }

       $returns = OfflineApp::prepare([], [$sheet->getID()])['sheets'][0]['returns'];
       $this->assertCount(2, $returns['items']);
       $this->assertCount(2, $returns['accessories']);
       [$screenLine, $dockLine] = array_column($returns['items'], 'id');
       $accessories = array_column($returns['accessories'], 'id', 'name');
       $entry = $this->entry(OfflineSync::KIND_RETURN, $sheet->getID(), [
           'base'        => $returns['base'],
           'items'       => [$screenLine => ['state' => AssetsignItem::RETURN_RETURNED, 'comment' => 'Propre'], 999999 => ['state' => 1], $dockLine => 'illisible'],
           'accessories' => [$accessories['PHPUnit souris'] => '0'],
       ]);
       $result = $this->push($entry);
       $this->assertSame(OfflineSync::RESULT_DONE, $result['result'], $result['message']);
       $this->assertTrue($this->push($entry)['replayed']);

       $lines = array_column(AssetsignItem::getForAssetsign($sheet->getID()), null, 'id');
       $this->assertSame(AssetsignItem::RETURN_RETURNED, (int) $lines[$screenLine]['return_state']);
       $this->assertSame('Propre', $lines[$screenLine]['return_comment']);
       $this->assertSame(AssetsignItem::RETURN_PENDING, (int) $lines[$dockLine]['return_state']);
       $this->assertSame(0, self::holderOf($screen));
       $this->assertSame($holder, self::holderOf($dock));
       $returned = array_column($sheet->getAccessories(), 'is_returned', 'name');
       $this->assertSame(0, (int) $returned['PHPUnit souris']);
       $this->assertSame(1, (int) $returned['PHPUnit sacoche']);

       // Le controle a change depuis le depart : rien n'est remplace sans accord.
       $stale = $this->push($this->entry(OfflineSync::KIND_RETURN, $sheet->getID(), ['base' => $returns['base'], 'accessories' => [$accessories['PHPUnit sacoche'] => '0']]));
       $this->assertSame(OfflineSync::RESULT_CONFLICT, $stale['result']);
       $this->assertSame(1, (int) array_column($sheet->getAccessories(), 'is_returned', 'name')['PHPUnit sacoche']);
       $retry = ['base' => $stale['server']['returns']['base'], 'accessories' => [$accessories['PHPUnit sacoche'] => '0']];
       $this->assertSame(OfflineSync::RESULT_DONE, $this->push($this->entry(OfflineSync::KIND_RETURN, $sheet->getID(), $retry))['result']);
       $this->assertSame(0, (int) array_column($sheet->getAccessories(), 'is_returned', 'name')['PHPUnit sacoche']);
   }

   public function testReturnCheckIsRefusedOnAHandoverOrOutOfReach(): void {
       $handover = $this->createBareAssetsign($this->entity, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT);
       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($this->entry(OfflineSync::KIND_RETURN, $handover->getID(), ['base' => '']))['result']);

       $sheet = $this->returnSheet();
       $entry = $this->entry(OfflineSync::KIND_RETURN, $sheet->getID(), ['base' => OfflineApp::sheetForDevice($sheet)['returns']['base']]);
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($entry)['result']);
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = ALLSTANDARDRIGHT;
       $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_CANCELLED]);
       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($entry)['result']);
   }

    /** Le numero d'un badge rendu avec le materiel est masque sans droit de lecture sur le badge. */
   public function testBadgeNumberOfAReturnedItemIsMaskedWithoutTheRight(): void {
       global $CFG_GLPI;
       // GLPI inscrit le type dans plusieurs listes de $CFG_GLPI, un objet sur GLPI 12 : copie clé par clé.
       $savedConfig = [];
      foreach ($CFG_GLPI as $key => $value) {
          $savedConfig[$key] = $value;
      }
       $property = new \ReflectionProperty(AbstractDefinitionManager::class, 'definitions');
       $manager = AssetDefinitionManager::getInstance();
       $savedDefinitions = $property->getValue($manager);
      try {
          $definition = new AssetDefinition();
          $definition->getFromDB((int) $definition->add([
              'system_name' => 'Phpunithorsligne' . random_int(1000, 9999), 'label' => 'PHPUnit badge', 'is_active' => 1,
              'capacities' => [], 'profiles' => [4 => READ | UPDATE | CREATE],
          ]));
          $manager->registerDefinition($definition);
          $manager->bootstrapDefinition($definition);
          $class = $definition->getAssetClassName();
          $right = $definition->getCustomObjectRightname();
          $_SESSION['glpiactiveprofile'][$right] = READ | UPDATE | CREATE;
          Config::upsertForEntity($this->entity, ['enable_offline_app' => 1, 'enable_badges' => 1, 'badge_itemtype' => $class]);
          $badge = new $class();
          $badgeId = (int) $badge->add(['name' => 'PHPUnit badge', 'serial' => '0004915377', 'entities_id' => $this->entity]);
          $sheet = $this->returnSheet();
          $this->assertNull(AssetsignItem::attach($sheet, $class, $badgeId));

          $this->assertSame('0004915377', OfflineApp::sheetForDevice($sheet)['returns']['items'][0]['serial']);
          $_SESSION['glpiactiveprofile'][$right] = 0;
          $this->assertStringNotContainsString('0004915377', (string) json_encode(OfflineApp::sheetForDevice($sheet)));
      } finally {
          $property->setValue($manager, $savedDefinitions);
         foreach ($savedConfig as $key => $value) {
             $CFG_GLPI[$key] = $value;
         }
      }
   }
}
