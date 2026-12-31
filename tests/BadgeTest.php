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
use Glpi\Application\View\TemplateRenderer;
use Glpi\Asset\AssetDefinition;
use Glpi\Asset\AssetDefinitionManager;
use Glpi\CustomObject\AbstractDefinitionManager;
use GlpiPlugin\Assetsign\AccessProfile;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Badge;
use GlpiPlugin\Assetsign\BadgeAccess;
use GlpiPlugin\Assetsign\BadgeRemoval;
use GlpiPlugin\Assetsign\BadgeWatch;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ConfigTransfer;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\MyEquipment;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Profile;
use Ticket;
use User;

/**
 * Issue #268 : badges d'accès : type d'actif, profils d'accès, retrait confirmé, badges à désactiver, départ
 * et numéro masqué.
 */
final class BadgeTest extends AssetsignTestCase
{
   private const SERIAL = 'PHPUNIT-4711042';

   private int $entityId;

   /** @var class-string<CommonDBTM> */
   private string $itemtype;

   private int $holderId;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   /** @var array<string, mixed> */
   private array $savedDefinitions = [];

   /** @var array<string, mixed> */
   private array $savedConfig = [];

   protected function setUp(): void {
      global $CFG_GLPI;
      // GLPI inscrit un type personnalisé dans une vingtaine de listes de $CFG_GLPI.
      foreach ($CFG_GLPI as $key => $value) {
         $this->savedConfig[$key] = $value;
      }
      parent::setUp();
      $this->savedSession = $_SESSION;
      $this->savedDefinitions = $this->definitions()->getValue(AssetDefinitionManager::getInstance());
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $_SESSION['glpigroups'] ??= [];
      $_SESSION['glpiactiveprofile']['id'] = 4;
      $this->entityId = $this->createTestEntity(0, 'PHPUnit badges ' . random_int(1, mt_getrandmax()));
      $this->activate([$this->entityId]);
      $this->itemtype = $this->customAssetType('Phpunitbadge' . random_int(1000, 9999));
      $this->settings(['enable_badges' => 1, 'badge_itemtype' => $this->itemtype, 'managed_itemtypes' => json_encode(['Computer', $this->itemtype])]);
      $this->holderId = $this->createTestUser('Nora', 'Badge', ['entities_id' => $this->entityId]);
   }

   protected function tearDown(): void {
      global $CFG_GLPI;
      // Un type créé dans un test annulé ne doit pas rester dans la mémoire de GLPI.
      $this->definitions()->setValue(AssetDefinitionManager::getInstance(), $this->savedDefinitions);
      $_SESSION = $this->savedSession;
      parent::tearDown();
      foreach ($this->savedConfig as $key => $value) {
         $CFG_GLPI[$key] = $value;
      }
   }

   private function definitions(): \ReflectionProperty {
      return new \ReflectionProperty(AbstractDefinitionManager::class, 'definitions');
   }

   /** @return class-string<CommonDBTM> */
   private function customAssetType(string $systemName): string {
      $definition = new AssetDefinition();
      $definition->getFromDB((int) $definition->add([
         'system_name' => $systemName, 'label' => $systemName, 'is_active' => 1, 'capacities' => [],
         'profiles'    => [4 => READ | UPDATE | CREATE | DELETE | PURGE],
      ]));

      return $this->load($definition);
   }

   /** @return class-string<CommonDBTM> */
   private function load(AssetDefinition $definition): string {
      $manager = AssetDefinitionManager::getInstance();
      $manager->registerDefinition($definition);
      $manager->bootstrapDefinition($definition);
      $class = $definition->getAssetClassName();
      $_SESSION['glpiactiveprofile'][$definition->getCustomObjectRightname()] = READ | UPDATE | CREATE | DELETE | PURGE;

      return $class;
   }

   /** @param list<int> $entities */
   private function activate(array $entities): void {
      $_SESSION['glpiactiveentities'] = $entities;
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
      $_SESSION['glpiactive_entity'] = $entities[0];
   }

   /** @param array<string, mixed> $values */
   private function settings(array $values, ?int $entityId = null): void {
      global $DB;
      $entityId ??= $this->entityId;
      $DB->updateOrInsert(Config::getTable(), $values + ['entities_id' => $entityId], ['entities_id' => $entityId]);
   }

   /** Écriture directe : l'affectation ne crée pas de feuille hors sujet. */
   private function badge(string $name, int $holderId = 0, ?int $entityId = null, array $fields = []): CommonDBTM {
      global $DB;
      $badge = new $this->itemtype();
      $id = (int) $badge->add(['name' => $name, 'serial' => self::SERIAL, 'entities_id' => $entityId ?? $this->entityId]);
      self::assertGreaterThan(0, $id);
      $DB->update($badge::getTable(), $fields + ['users_id' => $holderId], ['id' => $id]);
      $badge->getFromDB($id);

      return $badge;
   }

   private function profile(string $name, ?int $entityId = null, int $recursive = 0): int {
      return (int) (new AccessProfile())->add(['name' => $name, 'entities_id' => $entityId ?? $this->entityId, 'is_recursive' => $recursive]);
   }

   private function sheet(CommonDBTM $item, int $type, int $status, int $usersId): Assetsign {
      global $DB;
      $sheet = $this->createBareAssetsign($this->entityId, $type, $status, $usersId);
      $DB->update(Assetsign::getTable(), [
         'itemtype' => $item::class, 'items_id' => $item->getID(), 'date_sent' => date('Y-m-d H:i:s', strtotime('-1 hour')),
      ], ['id' => $sheet->getID()]);
      $sheet->getFromDB($sheet->getID());

      return $sheet;
   }

   private function reload(CommonDBTM $item): CommonDBTM {
      $item->getFromDB($item->getID());

      return $item;
   }

   /** @return list<int> */
   private function reasons(CommonDBTM $item): array {
      return BadgeWatch::forItem($this->reload($item))['reasons'];
   }

   /** @return list<string> */
   private function listed(): array {
      return array_column(BadgeWatch::collect(), 'name');
   }

   private static function signature(): string {
      $image = imagecreatetruecolor(200, 80);
      imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
      $ink = (int) imagecolorallocate($image, 0, 0, 0);
      imageline($image, 20, 40, 180, 40, $ink);
      imageline($image, 66, 15, 100, 65, $ink);
      ob_start();
      imagepng($image);

      return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
   }

   // --------------------------------------------------------------------------------- Réglage

   public function testNothingIsTrackedUntilEnabled(): void {
      global $DB;
      $badge = $this->badge('PHPUNIT-BADGE', $this->holderId);
      self::assertTrue(Badge::isBadge($badge));
      self::assertNotNull(Badge::tabData($badge));

      $this->settings(['enable_badges' => 0]);
      BadgeRemoval::declare($badge, BadgeRemoval::REASON_LOST);

      self::assertFalse(Badge::isBadge($badge));
      self::assertNull(Badge::tabData($badge));
      self::assertNull(Badge::summaryFor($badge));
      self::assertNull(Badge::editable($this->itemtype, $badge->getID()));
      self::assertNotContains('PHPUNIT-BADGE', $this->listed());
      self::assertNotContains($this->itemtype, Badge::activeItemtypes());
      // Valeur d'une installation neuve, quel que soit le réglage de l'instance de test.
      self::assertSame(0, (int) $DB->listFields(Config::getTable())['enable_badges']['Default']);
   }

   public function testOnlyCustomAssetsCanBeBadges(): void {
      self::assertSame('', Badge::normalizeType('Computer'));
      self::assertSame('', Badge::normalizeType('Glpi\\CustomAsset\\InconnuAsset'));
      self::assertSame('', Badge::normalizeType([$this->itemtype]));
      self::assertSame($this->itemtype, Badge::normalizeType($this->itemtype));
      self::assertArrayHasKey($this->itemtype, Badge::typeChoices());
      self::assertArrayNotHasKey('Computer', Badge::typeChoices());
      self::assertNull(Badge::editable('Computer', $this->createTestComputer($this->entityId, 'PHPUNIT-PC')->getID()));
   }

   public function testChosenTypeBecomesManaged(): void {
      Config::upsertForEntity($this->entityId, ['managed_itemtypes' => ['Computer'], 'enable_badges' => '1', 'badge_itemtype' => $this->itemtype]);
      self::assertContains($this->itemtype, Config::getForEntity($this->entityId)->getManagedItemtypes());
      self::assertSame($this->itemtype, Badge::itemtypeFor($this->entityId));

      Config::upsertForEntity($this->entityId, ['enable_badges' => '1', 'badge_itemtype' => 'Computer']);
      self::assertNull(Badge::itemtypeFor($this->entityId));
   }

   public function testSettingsAreTransferred(): void {
      $fields = Config::getForEntity($this->entityId)->fields;
      $input = ConfigTransfer::buildFormInput($fields, []);
      self::assertSame($this->itemtype, $input['badge_itemtype']);
      self::assertSame(1, (int) $input['enable_badges']);
   }

   public function testActivationKeepsThePassportHistoryVisible(): void {
      // Installation neuve : la colonne vaut NULL, lue comme « tous les types ».
      $all = [0, 1, 2, 3, 4, 5, 6, 7];
      $input = ConfigTransfer::buildFormInput(['passport_visible_types' => null], []);
      self::assertSame($all, $input['passport_visible_types']);
      // Une liste vidée volontairement le reste.
      self::assertSame([], ConfigTransfer::buildFormInput(['passport_visible_types' => '[]'], [])['passport_visible_types']);

      $this->settings(['enable_badges' => 0, 'badge_itemtype' => '', 'passport_visible_types' => null]);
      $this->load(Badge::createType($this->entityId));
      self::assertSame($all, Config::getForEntity($this->entityId)->getPassportVisibleTypes());
   }

   public function testCreateTypeOnDemand(): void {
      $before = countElementsInTable(AssetDefinition::getTable());
      $settings = Badge::settings(Config::getForEntity($this->entityId));
      self::assertTrue($settings['can_create']);
      self::assertNotSame('', $settings['type_url']);
      self::assertSame($before, countElementsInTable(AssetDefinition::getTable()), 'afficher le réglage ne crée rien');

      $this->settings(['enable_badges' => 0, 'badge_itemtype' => '', 'company_name' => 'PHPUnit SA']);
      $definition = Badge::createType($this->entityId);
      $class = $this->load($definition);

      self::assertStringStartsWith('AccessBadge', $definition->fields['system_name']);
      self::assertSame($class, Badge::itemtypeFor($this->entityId));
      $config = Config::getForEntity($this->entityId);
      self::assertSame('PHPUnit SA', $config->fields['company_name'], 'les autres réglages restent');
      self::assertContains($class, $config->getManagedItemtypes());
      self::assertContains('Computer', $config->getManagedItemtypes(), 'les autres types restent gérés');
      $rights = array_filter(json_decode((string) $definition->fields['profiles'], true));
      self::assertSame([4], array_keys($rights), 'droits au seul profil connecté');

      $second = Badge::createType($this->entityId);
      self::assertNotSame($definition->fields['system_name'], $second->fields['system_name']);
      $this->load($second);
   }

   public function testCreateTypeNeedsBothRights(): void {
      $_SESSION['glpiactiveprofile'][AssetDefinition::$rightname] = 0;
      self::assertFalse(Badge::canCreateType());
      $before = countElementsInTable(AssetDefinition::getTable());
      try {
         Badge::createType($this->entityId);
         self::fail('refus attendu');
      } catch (\RuntimeException) {
         self::assertSame($before, countElementsInTable(AssetDefinition::getTable()));
      }
   }

   // ---------------------------------------------------------------------------------- Accès

   public function testAccessesOfABadge(): void {
      $badge = $this->badge('PHPUNIT-BADGE', $this->holderId);
      $other = $this->badge('PHPUNIT-AUTRE');
      $zone = $this->profile('Zone technique');
      $office = $this->profile('Bureaux');
      $foreign = $this->profile('Ailleurs', $this->createTestEntity(0, 'PHPUnit ailleurs'));

      // L'instance peut avoir ses propres profils : seuls ceux du test comptent.
      self::assertSame([$office => 'Bureaux', $zone => 'Zone technique'], array_intersect_key(BadgeAccess::choicesFor($badge), [$zone => 1, $office => 1]));
      self::assertArrayNotHasKey($foreign, BadgeAccess::choicesFor($badge));
      BadgeAccess::add($badge, $zone, '');
      BadgeAccess::add($badge, $office, '2099-12-31');
      self::assertSame([], BadgeAccess::forDisplay($other), 'un autre badge n\'a rien reçu');
      self::assertSame(['Bureaux', 'Zone technique'], array_column(BadgeAccess::forDisplay($badge), 'name'));

      foreach ([[$zone, ''], [$foreign, ''], [0, '']] as [$profile, $date]) {
         $this->assertRefused(static fn () => BadgeAccess::add($badge, $profile, $date));
      }
      $access = array_column(BadgeAccess::forDisplay($badge), null, 'name');
      foreach (['2026-02-31', 'demain', '31/12/2026'] as $date) {
         $this->assertRefused(static fn () => BadgeAccess::setEnd($badge, $access['Zone technique']['id'], $date));
      }
      $this->assertRefused(static fn () => BadgeAccess::setEnd($other, $access['Zone technique']['id'], ''));
      $this->assertRefused(static fn () => BadgeAccess::remove($other, $access['Zone technique']['id']));

      BadgeAccess::setEnd($badge, $access['Bureaux']['id'], '');
      BadgeAccess::setEnd($badge, $access['Bureaux']['id'], '');
      BadgeAccess::setEnd($badge, $access['Zone technique']['id'], '2099-01-01');
      BadgeAccess::remove($badge, $access['Bureaux']['id']);
      self::assertSame([['Zone technique', '2099-01-01']], array_map(
         static fn (array $row): array => [$row['name'], $row['date_end']],
         BadgeAccess::forDisplay($badge)
      ));
   }

   private function assertRefused(callable $action): void {
      try {
         $action();
      } catch (\RuntimeException $e) {
         self::assertNotSame('', $e->getMessage());

         return;
      }
      self::fail('refus attendu');
   }

   public function testDeletedProfileKeepsTheAccess(): void {
      $badge = $this->badge('PHPUNIT-BADGE');
      $second = $this->badge('PHPUNIT-BADGE-2');
      [$old, $new] = [$this->profile('Ancien'), $this->profile('Nouveau')];
      BadgeAccess::add($badge, $old, '');
      BadgeAccess::add($second, $old, '');
      BadgeAccess::add($second, $new, '');
      $profile = new AccessProfile();
      self::assertTrue($profile->getFromDB($old));
      self::assertTrue((bool) $profile->isUsed());
      self::assertSame(2, BadgeAccess::countUses($old));

      $profile->delete(['id' => $old, '_replace_by' => $new], true);
      self::assertSame(['Nouveau'], array_column(BadgeAccess::forDisplay($badge), 'name'));
      self::assertSame(['Nouveau'], array_column(BadgeAccess::forDisplay($second), 'name'), 'pas de doublon');

      $profile->getFromDB($new);
      $profile->delete(['id' => $new], true);
      self::assertSame(['Nouveau'], array_column(BadgeAccess::forDisplay($badge), 'name'), 'l\'accès reste à retirer');
   }

   public function testSheetKeepsTheAccessesItWasSentWith(): void {
      $badge = $this->badge('PHPUNIT-BADGE', $this->holderId);
      BadgeAccess::add($badge, $this->profile('Zone technique'), '2099-12-31');
      $draft = $this->sheet($badge, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT, $this->holderId);
      $signed = $this->sheet($badge, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, $this->holderId);
      $old = $this->sheet($badge, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, $this->holderId);
      BadgeAccess::freezeIfNeeded($signed);
      BadgeAccess::add($badge, $this->profile('Bureaux'), '');
      BadgeAccess::freezeIfNeeded($signed);

      self::assertSame(['Bureaux', 'Zone technique'], array_column(BadgeAccess::forSheet($draft)[0]['accesses'], 'name'));
      self::assertSame(['Zone technique'], array_column(BadgeAccess::forSheet($signed)[0]['accesses'], 'name'), 'copie signée inchangée');
      self::assertSame([], BadgeAccess::forSheet($old), 'feuille d\'avant le suivi');
      self::assertSame([], BadgeAccess::forSheet(new Assetsign()));

      $signed->update(['id' => $signed->getID(), BadgeAccess::COLUMN => '[]']);
      self::assertCount(1, BadgeAccess::forSheet($this->reload($signed)), 'la copie ne se réécrit pas par la fiche');
   }

   public function testAccessesAreInTheHandoverPdf(): void {
      $badge = $this->badge('PHPUNIT-BADGE', $this->holderId);
      BadgeAccess::add($badge, $this->profile('Zone technique'), '');
      $sheet = $this->sheet($badge, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT, $this->holderId);
      $html = (new HandoverPdfBuilder())->renderHtml($sheet);
      self::assertStringContainsString('Zone technique', $html);

      $pc = $this->sheet($this->createTestComputer($this->entityId, 'PHPUNIT-PC'), Assetsign::TYPE_HANDOVER, Assetsign::STATUS_DRAFT, $this->holderId);
      $html = (new HandoverPdfBuilder())->renderHtml($pc);
      self::assertStringNotContainsString('Zone technique', $html);
   }

   // -------------------------------------------------------------------------- Perte et retrait

   public function testLossUntilRemovalIsConfirmed(): void {
      $badge = $this->badge('PHPUNIT-PERDU', $this->holderId);
      $this->badge('PHPUNIT-EN-SERVICE', $this->holderId);
      BadgeAccess::add($badge, $this->profile('Zone technique'), '');
      $this->assertRefused(static fn () => BadgeRemoval::confirm($badge));
      $this->assertRefused(static fn () => BadgeRemoval::withdrawDeclaration($badge));
      $this->assertRefused(static fn () => BadgeRemoval::declare($badge, BadgeRemoval::REASON_LEFT));

      BadgeRemoval::declare($badge, BadgeRemoval::REASON_LOST);
      BadgeRemoval::declare($badge, BadgeRemoval::REASON_STOLEN);
      self::assertSame([BadgeRemoval::REASON_STOLEN], $this->reasons($badge), 'une seule déclaration ouverte');
      self::assertContains('PHPUNIT-PERDU', $this->listed());
      self::assertNotContains('PHPUNIT-EN-SERVICE', $this->listed());
      BadgeRemoval::withdrawDeclaration($badge);
      self::assertSame([], $this->reasons($badge));

      BadgeRemoval::declare($badge, BadgeRemoval::REASON_LOST);
      BadgeRemoval::confirm($badge);
      self::assertNotContains('PHPUNIT-PERDU', $this->listed());
      self::assertSame([], BadgeAccess::forDisplay($badge));
      $last = BadgeRemoval::lastConfirmed($badge, true);
      self::assertNotNull($last);
      self::assertSame([BadgeRemoval::REASON_LOST, ['Zone technique'], getUserName(2), true], [$last['reason'], $last['names'], $last['user'], $last['can_undo']]);
      self::assertTrue(Badge::tabData($badge)['state']['is_settled']);

      BadgeRemoval::undo($badge);
      self::assertSame([BadgeRemoval::REASON_LOST], $this->reasons($badge));
      self::assertSame(['Zone technique'], array_column(BadgeAccess::forDisplay($badge), 'name'));
      $this->assertRefused(static fn () => BadgeRemoval::undo($badge));
   }

   public function testExpiredAccessOnlyRemovesTheExpiredOne(): void {
      $badge = $this->badge('PHPUNIT-EXPIRE', $this->holderId);
      BadgeAccess::add($badge, $this->profile('Chantier'), date('Y-m-d', strtotime('-1 day')));
      BadgeAccess::add($badge, $this->profile('Atelier'), date('Y-m-d'));
      BadgeAccess::add($badge, $this->profile('Bureaux'), '');
      self::assertSame([BadgeRemoval::REASON_EXPIRED], $this->reasons($badge));
      $line = array_column(BadgeWatch::collect(), null, 'name')['PHPUNIT-EXPIRE'];
      self::assertSame(['Chantier'], array_column($line['accesses'], 'name'));

      BadgeRemoval::confirm($badge);
      self::assertSame([], $this->reasons($badge));
      self::assertSame(['Atelier', 'Bureaux'], array_column(BadgeAccess::forDisplay($badge), 'name'));
      BadgeRemoval::undo($badge);
      self::assertSame([BadgeRemoval::REASON_EXPIRED], $this->reasons($badge));
   }

   public function testReturnedBadgeWaitsForConfirmation(): void {
      $badge = $this->badge('PHPUNIT-RENDU');
      $this->badge('PHPUNIT-NEUF');
      $this->sheet($badge, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, $this->holderId);
      $this->sheet($badge, Assetsign::TYPE_RETURN, Assetsign::STATUS_SIGNED, $this->holderId);
      self::assertSame([BadgeRemoval::REASON_RETURNED], $this->reasons($badge));
      self::assertNotContains('PHPUNIT-NEUF', $this->listed(), 'jamais remis');

      BadgeRemoval::confirm($badge);
      self::assertSame([], $this->reasons($badge));

      // Remis à une autre personne : la confirmation d'avant ne compte plus.
      $next = $this->createTestUser('Paul', 'Suivant', ['entities_id' => $this->entityId]);
      $this->sheet($badge, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, $next);
      self::assertSame([BadgeRemoval::REASON_RETURNED], $this->reasons($badge));
   }

   public function testBadgeHandedWithAComputerAndMissingAtReturn(): void {
      global $DB;
      $badge = $this->badge('PHPUNIT-MANQUANT');
      $pc = $this->createTestComputer($this->entityId, 'PHPUNIT-PC');
      $handover = $this->sheet($pc, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, $this->holderId);
      $return = $this->sheet($pc, Assetsign::TYPE_RETURN, Assetsign::STATUS_SIGNED, $this->holderId);
      foreach ([[$handover, AssetsignItem::RETURN_PENDING], [$return, AssetsignItem::RETURN_MISSING]] as [$sheet, $state]) {
         $DB->insert(AssetsignItem::getTable(), [
            'plugin_assetsign_assetsigns_id' => $sheet->getID(), 'itemtype' => $this->itemtype, 'items_id' => $badge->getID(), 'return_state' => $state,
         ]);
      }
      self::assertSame([BadgeRemoval::REASON_MISSING], $this->reasons($badge));
   }

   // ----------------------------------------------------------------------- Liste, droits, entités

   public function testListRespectsEntitiesAndRights(): void {
      $elsewhere = $this->createTestEntity(0, 'PHPUnit autre site');
      $this->settings(['enable_badges' => 1, 'badge_itemtype' => $this->itemtype], $elsewhere);
      $gone = $this->createTestUser('Zoe', 'Partie', ['entities_id' => $this->entityId, 'is_active' => 0]);
      $badge = $this->badge('PHPUNIT-VISIBLE', $gone);
      $trashed = $this->badge('PHPUNIT-CORBEILLE', $gone, null, ['is_deleted' => 1]);
      $foreign = $this->badge('PHPUNIT-AILLEURS', $gone, $elsewhere);
      $this->activate([$this->entityId]);

      $list = array_column(BadgeWatch::collect(), null, 'name');
      self::assertArrayHasKey('PHPUNIT-VISIBLE', $list);
      self::assertTrue($list['PHPUNIT-CORBEILLE']['is_in_trash']);
      self::assertArrayNotHasKey('PHPUNIT-AILLEURS', $list);
      self::assertSame([BadgeRemoval::REASON_LEFT], $list['PHPUNIT-VISIBLE']['reasons']);
      self::assertNotNull(Badge::editable($this->itemtype, $badge->getID()));
      self::assertNotNull(Badge::editable($this->itemtype, $trashed->getID()));
      self::assertNull(Badge::editable($this->itemtype, $foreign->getID()));
      self::assertNull(Badge::tabData($foreign));

      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      self::assertNull(Badge::editable($this->itemtype, $badge->getID()), 'lecture seule');
      self::assertFalse(array_column(BadgeWatch::collect(), null, 'name')['PHPUNIT-VISIBLE']['can_confirm']);
      $_SESSION['glpiactiveprofile'][$badge::$rightname] = 0;
      self::assertSame([], $this->listed());
   }

   public function testCsvForTheAccessControlTeam(): void {
      $badge = $this->badge('=PHPUNIT', $this->holderId);
      BadgeAccess::add($badge, $this->profile('Zone; technique'), '');
      BadgeRemoval::declare($badge, BadgeRemoval::REASON_LOST);

      $csv = BadgeWatch::toCsv(BadgeWatch::collect());
      self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
      $rows = array_map(static fn (string $line): array => str_getcsv($line, ';', '"', ''), explode("\n", trim(substr($csv, 3))));
      self::assertCount(2, $rows);
      self::assertStringStartsNotWith('=', $rows[1][0], 'pas de formule dans un tableur');
      self::assertSame(self::SERIAL, $rows[1][1]);
      self::assertSame('Zone; technique', $rows[1][5]);
   }

   public function testScreensShowTheBadge(): void {
      $badge = $this->badge('PHPUNIT-BADGE', $this->holderId);
      BadgeAccess::add($badge, $this->profile('<b>Zone</b>'), '');
      BadgeRemoval::declare($badge, BadgeRemoval::REASON_LOST);
      $twig = TemplateRenderer::getInstance();

      $tab = $twig->render('@assetsign/_badge_tab.html.twig', Badge::tabData($badge));
      self::assertStringContainsString('name="removed"', $tab);
      self::assertStringNotContainsString('<b>Zone</b>', $tab);
      $summary = $twig->render('@assetsign/_badge_summary.html.twig', Badge::summaryFor($badge));
      self::assertStringNotContainsString('<form', $summary, 'dans le formulaire de GLPI');
      $list = $twig->render('@assetsign/badge_list.html.twig', [
         'badges' => BadgeWatch::collect(), 'count' => 1, 'start' => 0, 'limit' => 15, 'self_url' => '/x', 'action' => '/y', 'show_items' => true,
      ]);
      self::assertStringContainsString('PHPUNIT-BADGE', $list);
      self::assertStringNotContainsString('<b>Zone</b>', $list);
   }

   // ---------------------------------------------------------------------------------- Départ

   public function testDepartureListsBadgesAndTheirAccesses(): void {
      global $DB;
      $badge = $this->badge('PHPUNIT-DEPART', $this->holderId);
      $other = $this->badge('PHPUNIT-COLLEGUE', $this->createTestUser('Luc', 'Reste', ['entities_id' => $this->entityId]));
      BadgeAccess::add($badge, $this->profile('Zone technique'), '');
      $pc = $this->createTestComputer($this->entityId, 'PHPUNIT-PC');
      $DB->update(Computer::getTable(), ['users_id' => $this->holderId], ['id' => $pc->getID()]);

      $departure = Departure::prepareFor($this->holderId, DepartureLogic::TRIGGER_MANUAL);
      self::assertNotNull($departure);
      $badges = BadgeWatch::forDeparture($departure);
      self::assertSame(['PHPUNIT-DEPART'], array_column($badges, 'name'));
      self::assertSame(['Zone technique'], array_column($badges[0]['accesses'], 'name'));
      self::assertTrue($badges[0]['can_confirm']);
      self::assertSame(1, BadgeWatch::countPending($departure));
      self::assertNotSame($other->getID(), $badges[0]['items_id']);

      $serials = array_column($departure->getMessageLines(), 'serial', 'name');
      self::assertSame('•••042', $serials['PHPUNIT-DEPART']);
      self::assertContains(self::SERIAL, array_column($departure->getItemLines(), 'serial'));

      $html = TemplateRenderer::getInstance()->render('@assetsign/_departure_badges.html.twig', [
         'badges' => $badges, 'departures_id' => $departure->getID(), 'show_removal' => false, 'action' => '/y',
      ]);
      self::assertStringNotContainsString('<form', $html, 'la personne qui part ne confirme rien');

      BadgeRemoval::confirm($badge, $this->holderId);
      $badges = BadgeWatch::forDeparture($departure);
      self::assertSame(getUserName(2), $badges[0]['confirmed']['user']);
      self::assertFalse($badges[0]['can_confirm']);
      self::assertSame(['Zone technique'], array_column($badges[0]['accesses'], 'name'), 'ce qui a été retiré reste lisible');
      self::assertSame(0, BadgeWatch::countPending($departure));

      // Compte désactivé puis badge rendu : la confirmation faite avant le départ suffit.
      $DB->update(User::getTable(), ['is_active' => 0], ['id' => $this->holderId]);
      self::assertSame([], $this->reasons($badge));
      $departure->sign(self::signature(), ['ip' => '192.0.2.1', 'user_agent' => 'PHPUnit']);
      self::assertSame([], $this->reasons($badge));
      self::assertGreaterThan(0, (int) $this->reload($departure)->fields['document_id_summary']);
   }

   public function testBadgeGivenToSomeoneElseLeavesTheDeparture(): void {
      global $DB;
      $badge = $this->badge('PHPUNIT-REPRIS', $this->holderId);
      BadgeAccess::add($badge, $this->profile('Zone technique'), '');
      $departure = Departure::prepareFor($this->holderId, DepartureLogic::TRIGGER_MANUAL);
      self::assertNotNull($departure);
      self::assertSame(1, BadgeWatch::countPending($departure));

      $next = $this->createTestUser('Zoe', 'Suivante', ['entities_id' => $this->entityId]);
      $DB->update($badge::getTable(), ['users_id' => $next], ['id' => $badge->getID()]);
      self::assertSame([], BadgeWatch::forDeparture($departure));
      self::assertSame(['Zone technique'], array_column(BadgeAccess::forDisplay($badge), 'name'));

      // Retrait confirmé avant la nouvelle remise : seul ce qui a été retiré reste dans ce départ.
      $DB->update($badge::getTable(), ['users_id' => $this->holderId], ['id' => $badge->getID()]);
      BadgeRemoval::confirm($this->reload($badge), $this->holderId);
      $DB->update($badge::getTable(), ['users_id' => $next], ['id' => $badge->getID()]);
      BadgeAccess::add($this->reload($badge), $this->profile('Bureaux'), '');
      $lines = BadgeWatch::forDeparture($departure);
      self::assertSame(['Zone technique'], array_column($lines[0]['accesses'], 'name'));
   }

   public function testReportingALossDeclaresTheBadge(): void {
      $badge = $this->badge('PHPUNIT-SIGNALE', $this->holderId);
      $broken = $this->badge('PHPUNIT-CASSE', $this->holderId);
      $_SESSION['glpiID'] = $this->holderId;

      $ticketId = MyEquipment::reportProblem($this->holderId, $this->itemtype . ':' . $badge->getID(), MyEquipment::PROBLEM_LOSS, 'Perdu dans le train');
      MyEquipment::reportProblem($this->holderId, $this->itemtype . ':' . $broken->getID(), MyEquipment::PROBLEM_BREAKDOWN, 'Fendu');

      $ticket = new Ticket();
      self::assertTrue($ticket->getFromDB($ticketId));
      self::assertStringNotContainsString(self::SERIAL, (string) $ticket->fields['content']);
      self::assertStringContainsString('•••042', (string) $ticket->fields['content']);
      self::assertSame([BadgeRemoval::REASON_LOST], $this->reasons($badge));
      self::assertSame([], $this->reasons($broken));
   }

   // ---------------------------------------------------------------------------------- Numéro

   public function testNumberIsMasked(): void {
      self::assertSame('', Badge::mask(''));
      self::assertSame('•••', Badge::mask('123456'));
      self::assertSame('•••567', Badge::mask('1234567'));

      $badge = $this->badge('PHPUNIT-BADGE', $this->holderId);
      $line = ['name' => 'x', 'serial' => self::SERIAL];
      self::assertSame($line, Badge::maskLine($line, 'Computer', 1));
      self::assertSame($line, Badge::maskUnlessReadable($line, 'Computer', 1));
      self::assertSame($line, Badge::maskUnlessReadable($line, $this->itemtype, $badge->getID()));

      $_SESSION['glpiactiveprofile'][$badge::$rightname] = 0;
      self::assertSame('•••042', Badge::maskUnlessReadable($line, $this->itemtype, $badge->getID())['serial']);
      $_SESSION['glpiID'] = $this->holderId;
      self::assertSame($line, Badge::maskUnlessReadable($line, $this->itemtype, $badge->getID()), 'la personne qui le détient');
   }

   public function testPurgedBadgeLeavesNothing(): void {
      $badge = $this->badge('PHPUNIT-PURGE', $this->holderId);
      $kept = $this->badge('PHPUNIT-GARDE', $this->holderId);
      $profile = $this->profile('Zone technique');
      foreach ([$badge, $kept] as $item) {
         BadgeAccess::add($item, $profile, '');
         BadgeRemoval::declare($item, BadgeRemoval::REASON_LOST);
      }
      Badge::onPurge($badge);
      Badge::onPurge($this->createTestComputer($this->entityId, 'PHPUNIT-PC'));
      foreach ([BadgeAccess::TABLE, BadgeRemoval::TABLE] as $table) {
         self::assertSame(0, countElementsInTable($table, ['itemtype' => $this->itemtype, 'items_id' => $badge->getID()]));
         self::assertSame(1, countElementsInTable($table, ['itemtype' => $this->itemtype, 'items_id' => $kept->getID()]));
      }
   }
}
