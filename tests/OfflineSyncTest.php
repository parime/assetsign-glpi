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

use Glpi\Plugin\Hooks;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\ChecklistItem;
use GlpiPlugin\Assetsign\ConditionPhoto;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\DamageMarker;
use GlpiPlugin\Assetsign\Menu;
use GlpiPlugin\Assetsign\OfflineApp;
use GlpiPlugin\Assetsign\OfflineSync;
use GlpiPlugin\Assetsign\PhysicalInventory;
use GlpiPlugin\Assetsign\Profile;

/**
 * Issue #377 : travail emporté sur l'appareil et réception des saisies faites sans réseau.
 */
final class OfflineSyncTest extends AssetsignTestCase
{
   private const USER = 2;

   private const DEVICE_TIME = '2026-03-04T09:15:30.250Z';

   private int $entity;

    /** @var array<string, mixed> */
   private array $session = [];

    /** @var array<string, mixed> */
   private array $hooks = [];

   protected function setUp(): void {
       global $DB, $PLUGIN_HOOKS;
       parent::setUp();
       $this->session = $_SESSION;
       $this->hooks = $PLUGIN_HOOKS;
       $DB->update(Config::getTable(), ['enable_offline_app' => 0], ['id' => ['>', 0]]);
       $this->entity = $this->createTestEntity(0, 'PHPUnit hors ligne');
       $this->enable($this->entity);
       $this->enter($this->entity);
       $_SESSION['glpiID'] = self::USER;
   }

   protected function tearDown(): void {
       global $PLUGIN_HOOKS;
       $_SESSION = $this->session;
       $PLUGIN_HOOKS = $this->hooks;
       parent::tearDown();
   }

   private function enable(int $entity, bool $enabled = true): void {
       Config::upsertForEntity($entity, [
           'enable_offline_app'       => $enabled ? 1 : 0,
           'offline_retention_days'   => 5,
           'enable_observations'      => 1,
           'enable_damage_annotation' => 1,
       ]);
   }

   private function enter(int $entity): void {
       $_SESSION['glpiactive_entity'] = $entity;
       $_SESSION['glpiactiveentities'] = [$entity];
       $_SESSION['glpiactiveentities_string'] = (string) $entity;
   }

    /** Entite ou l'option est active mais que la personne n'a pas dans son perimetre. */
   private function foreignEntity(string $name): int {
       $entity = $this->createTestEntity(0, $name);
       $this->enable($entity);
       $this->enter($this->entity);
       return $entity;
   }

   private static function uuid(): string {
       $hex = bin2hex(random_bytes(16));
       return implode('-', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20)]);
   }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
   private function entry(string $kind, int $id, array $payload, array $changes = []): array {
       return $changes + [
           'uuid' => self::uuid(), 'account' => (string) self::USER, 'kind' => $kind, 'items_id' => (string) $id,
           'device_time' => self::DEVICE_TIME, 'payload' => json_encode($payload),
       ];
   }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
   private function push(array $entry, ?string $photo = null): array {
       return OfflineSync::push($entry, $photo, self::USER, $_SESSION['glpiactiveentities']);
   }

   private function campaign(?int $entity = null): PhysicalInventory {
       $campaign = new PhysicalInventory();
       $campaign->getFromDB((int) $campaign->add([
           'name' => 'PHPUnit cave', 'entities_id' => $entity ?? $this->entity, 'users_id' => self::USER,
           'locations_id' => $this->createTestLocation('PHPUnit cave ' . bin2hex(random_bytes(4))), 'include_sublocations' => 0,
       ]));
       return $campaign;
   }

   private function point(int $type, string $options = ''): int {
       return (int) (new ChecklistItem())->add([
           'name' => 'PHPUnit point ' . $type, 'type' => $type, 'options' => $options, 'is_active' => 1,
           'movement_types' => json_encode([Assetsign::TYPE_HANDOVER]), 'entities_id' => $this->entity, 'is_recursive' => 1,
       ]);
   }

   private function sheet(?int $entity = null, int $status = Assetsign::STATUS_SENT): Assetsign {
       return $this->createBareAssetsign($entity ?? $this->entity, Assetsign::TYPE_HANDOVER, $status);
   }

   private static function countEntries(): int {
       return countElementsInTable(OfflineSync::TABLE);
   }

   public function testOffByDefaultAndRetentionIsBounded(): void {
       $this->assertSame(0, (new \ReflectionClassConstant(Config::class, 'DEFAULTS'))->getValue()['enable_offline_app']);
       $this->assertSame(1, OfflineApp::clampRetentionDays(-4));
       $this->assertSame(OfflineApp::MAX_RETENTION_DAYS, OfflineApp::clampRetentionDays(4000));
       $this->assertSame(5, (int) Config::getForEntity($this->entity)->fields['offline_retention_days']);
   }

   public function testPageIsInTheMenuOnlyWhenEnabledAndWithTheRight(): void {
       $menu = Menu::getMenuContent();
       $this->assertIsArray($menu);
       $this->assertArrayHasKey(OfflineApp::class, $menu['options']);

       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
       $this->assertFalse(OfflineApp::getMenuContent());
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = ALLSTANDARDRIGHT;
       $this->enable($this->entity, false);
       $this->assertFalse(OfflineApp::getMenuContent());
   }

   public function testEraseScriptFollowsTheAccountAndTheOption(): void {
       global $PLUGIN_HOOKS;

       $reset = static function () use (&$PLUGIN_HOOKS): void {
           unset($PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['assetsign'], $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['assetsign']);
       };
       // Activée quelque part : toutes les pages de GLPI, avec le compte connecté.
       $reset();
       OfflineApp::registerHooks('/front/central.php');
       $this->assertSame(['js/offline/guard.js'], $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['assetsign']);
       $tags = $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['assetsign'];
       $this->assertCount(1, $tags);
       $this->assertSame(['name' => 'assetsign-offline', 'content' => (string) self::USER], $tags[0]['properties']);

       $reset();
       OfflineApp::registerHooks('/plugins/assetsign/front/mobile.php');
       $this->assertContains('manifest', array_column(array_column($PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['assetsign'], 'properties'), 'rel'));

       // Retirée partout : rien hors du plugin, et l'ordre d'effacer sur ses pages.
       $this->enable($this->entity, false);
       $reset();
       OfflineApp::registerHooks('/front/central.php');
       $this->assertArrayNotHasKey('assetsign', $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT] ?? []);
       OfflineApp::registerHooks('/plugins/assetsign/front/assetsign.php');
       $this->assertSame('off', $PLUGIN_HOOKS[Hooks::ADD_HEADER_TAG]['assetsign'][0]['properties']['content']);
   }

   public function testPreparedDataIsMinimalAndLimitedToWhatThePersonCanEdit(): void {
       $other = $this->foreignEntity('PHPUnit hors ligne, autre');
       $beneficiary = $this->createTestUser('Prenomrare', 'Nomrare');
       $mine = $this->createBareAssetsign($this->entity, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT, $beneficiary);
       $signed = $this->sheet(null, Assetsign::STATUS_SIGNED);
       $foreign = $this->sheet($other);
       $campaign = $this->campaign();
       $foreignCampaign = $this->campaign($other);
       $closed = $this->campaign();
       $closed->close();

       $data = OfflineApp::prepare(
           [$campaign->getID(), $foreignCampaign->getID(), $closed->getID(), 0],
           [$mine->getID(), $mine->getID(), $signed->getID(), $foreign->getID()]
       );
       $this->assertSame([$campaign->getID()], array_column($data['campaigns'], 'id'));
       $this->assertSame([$mine->getID()], array_column($data['sheets'], 'id'));
       $this->assertSame(5, $data['skipped']);
       $this->assertSame((int) $campaign->fields['locations_id'], $data['campaigns'][0]['locations'][0]['id']);
       $this->assertStringNotContainsStringIgnoringCase('nomrare', (string) json_encode($data));
       $this->assertEqualsCanonicalizing(
           ['id', 'reference', 'type', 'item', 'serial', 'observations_enabled', 'observations', 'checklist', 'views', 'markers', 'photos_left', 'base', 'returns'],
           array_keys($data['sheets'][0])
       );

       $choices = OfflineApp::choices(self::USER);
       $this->assertSame([$campaign->getID()], array_column($choices['campaigns'], 'id'));
       $this->assertSame([$mine->getID()], array_column($choices['sheets'], 'id'));

       $this->enable($this->entity, false);
       $this->assertSame(['campaigns' => [], 'sheets' => [], 'items' => [], 'people' => [], 'skipped' => 2], OfflineApp::prepare([$campaign->getID()], [$mine->getID()]));
   }

   public function testScanIsRecordedOnceWithTheServerDateAndTheDeviceTimeApart(): void {
       global $DB;

       $campaign = $this->campaign();
       $entry = $this->entry(OfflineSync::KIND_SCAN, $campaign->getID(), ['code' => 'HORS-LIGNE-1', 'locations_id' => (string) $campaign->fields['locations_id']]);
       $before = date('Y-m-d H:i:s', strtotime((string) ($_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'))) - 5);

       $first = $this->push($entry);
       $this->assertSame(OfflineSync::RESULT_DONE, $first['result']);
       $this->assertArrayNotHasKey('replayed', $first);
       $row = $DB->request(['FROM' => PhysicalInventory::SCANS_TABLE, 'WHERE' => ['physicalinventories_id' => $campaign->getID()]])->current();
       $this->assertSame(OfflineSync::parseDeviceTime(self::DEVICE_TIME), $row['date_device']);
       $this->assertGreaterThanOrEqual($before, $row['date_scan']);
       $this->assertSame($row['date_device'], $campaign->getReport([$this->entity])['rows'][0]['date_device']);

       // Réponse perdue, même saisie renvoyée : même réponse, rien de plus.
       $again = $this->push($entry);
       $this->assertSame(OfflineSync::RESULT_DONE, $again['result']);
       $this->assertTrue($again['replayed']);
       $this->assertSame($first['message'], $again['message']);
       $this->assertSame(1, $campaign->countScans());

       // Un scan en ligne n'a pas d'heure d'appareil, même après un scan hors ligne.
       $campaign->recordScan('EN-LIGNE-1', self::USER, [$this->entity]);
       $online = $DB->request(['FROM' => PhysicalInventory::SCANS_TABLE, 'WHERE' => ['code' => 'EN-LIGNE-1']])->current();
       $this->assertNull($online['date_device']);
   }

   public function testScanAlreadyDoneByAColleagueIsNotAnError(): void {
       $campaign = $this->campaign();
       $campaign->recordScan('COLLEGUE-1', 4, [$this->entity]);

       $result = $this->push($this->entry(OfflineSync::KIND_SCAN, $campaign->getID(), ['code' => 'COLLEGUE-1', 'locations_id' => '0']));
       $this->assertSame(OfflineSync::RESULT_DONE, $result['result']);
       $this->assertSame(1, $campaign->countScans());
   }

   public function testScanIsRefusedOutOfReachAndCanBeSentAgainLater(): void {
       $other = $this->foreignEntity('PHPUnit hors ligne, voisine');
       $foreign = $this->campaign($other);
       $campaign = $this->campaign();
       $payload = ['code' => 'REFUS-1', 'locations_id' => '0'];
       $before = self::countEntries();

       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($this->entry(OfflineSync::KIND_SCAN, $foreign->getID(), $payload))['result']);
       $this->assertSame(0, $foreign->countScans());

       $entry = $this->entry(OfflineSync::KIND_SCAN, $campaign->getID(), $payload);
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_INVENTORY] = READ;
       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($entry)['result']);
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_INVENTORY] = ALLSTANDARDRIGHT;
       $this->enable($this->entity, false);
       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($entry)['result']);
       $this->enable($this->entity);
       $campaign->close();
       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($entry)['result']);
       // Un refus n'est pas retenu : la même saisie passe une fois la cause levée.
       $this->assertSame($before, self::countEntries());
       $campaign->update(['id' => $campaign->getID(), 'is_closed' => 0]);
       $this->assertSame(OfflineSync::RESULT_DONE, $this->push($entry)['result']);
       $this->assertSame(1, $campaign->countScans());
   }

   public function testAnotherAccountAndUnreadableEntriesWriteNothing(): void {
       $campaign = $this->campaign();
       $payload = ['code' => 'COMPTE-1', 'locations_id' => '0'];
       $before = self::countEntries();

       $entry = $this->entry(OfflineSync::KIND_SCAN, $campaign->getID(), $payload);
       $this->assertSame(OfflineSync::RESULT_ACCOUNT, $this->push(['account' => '4'] + $entry)['result']);
      foreach ([['uuid' => 'x'], ['uuid' => ['a']], ['payload' => 'pas du JSON'], ['kind' => 'signature'], ['items_id' => '0']] as $change) {
          $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($change + $entry)['result'], (string) json_encode($change));
      }
       $this->assertSame($before, self::countEntries());
       $this->assertSame(0, $campaign->countScans());

       // L'identifiant d'une saisie reçue d'une autre personne ne dit rien de cette saisie.
       $this->push($entry);
       $stolen = OfflineSync::push(['account' => '4'] + $entry, null, 4, [$this->entity]);
       $this->assertSame(OfflineSync::RESULT_REFUSED, $stolen['result']);
       $this->assertStringNotContainsString('COMPTE-1', $stolen['message']);
   }

   public function testConditionIsSavedAndTraced(): void {
       $checkbox = $this->point(ChecklistItem::TYPE_CHECKBOX);
       $text = $this->point(ChecklistItem::TYPE_TEXT);
       $select = $this->point(ChecklistItem::TYPE_SELECT, "bon\nmauvais");
       $sheet = $this->sheet();
       $device = OfflineApp::prepare([], [$sheet->getID()])['sheets'][0];
       $this->assertCount(3, array_intersect([$checkbox, $text, $select], array_column($device['checklist'], 'id')));
       $this->assertCount(DamageMarker::VIEW_COUNT, $device['views']);

       $entry = $this->entry(OfflineSync::KIND_CONDITION, $sheet->getID(), [
           'base'         => $device['base'],
           'observations' => 'Rayure <b>capot</b>',
           'checklist'    => [$checkbox => '1', $text => 'chargeur vu', $select => 'option inventée'],
           'markers'      => [
               ['view_index' => 1, 'x' => 250, 'y' => 20.5, 'description' => str_repeat('d', 300), 'severity' => 1],
               ['view_index' => 9, 'x' => 1, 'y' => 1],
               'illisible',
           ],
       ]);
       $this->assertSame(OfflineSync::RESULT_DONE, $this->push($entry)['result']);
       $this->assertTrue($this->push($entry)['replayed']);

       $sheet->getFromDB($sheet->getID());
       $this->assertSame('Rayure <b>capot</b>', $sheet->fields['observations']);
       $values = $sheet->getChecklistValuesByItemId();
       $this->assertArrayHasKey($checkbox, $values);
       $this->assertSame('chargeur vu', $values[$text]);
       $this->assertArrayNotHasKey($select, $values);
       $markers = DamageMarker::getForAssetsign($sheet->getID());
       $this->assertCount(1, $markers);
       $this->assertSame(100.0, (float) $markers[0]['x_percent']);
       $this->assertSame(255, mb_strlen((string) $markers[0]['description']));

       $logs = countElementsInTable('glpi_logs', [
           'itemtype' => Assetsign::class, 'items_id' => $sheet->getID(),
           'new_value' => ['LIKE', '%' . \Html::convDateTime(OfflineSync::parseDeviceTime(self::DEVICE_TIME)) . '%'],
       ]);
       $this->assertSame(1, $logs);
   }

   public function testChangedSheetIsAConflictUntilThePersonDecides(): void {
       $sheet = $this->sheet();
       $device = OfflineApp::prepare([], [$sheet->getID()])['sheets'][0];
       $sheet->update(['id' => $sheet->getID(), 'observations' => 'Écrit par un collègue']);

       $entry = $this->entry(OfflineSync::KIND_CONDITION, $sheet->getID(), ['base' => $device['base'], 'observations' => 'Ma version']);
       $conflict = $this->push($entry);
       $this->assertSame(OfflineSync::RESULT_CONFLICT, $conflict['result']);
       $this->assertSame('Écrit par un collègue', $conflict['server']['observations']);
       $sheet->getFromDB($sheet->getID());
       $this->assertSame('Écrit par un collègue', $sheet->fields['observations']);

       // « Remplacer par ma saisie » : la personne repart de la version qu'elle vient de voir.
       $entry['payload'] = json_encode(['base' => $conflict['server']['base'], 'observations' => 'Ma version']);
       $this->assertSame(OfflineSync::RESULT_DONE, $this->push($entry)['result']);
       $sheet->getFromDB($sheet->getID());
       $this->assertSame('Ma version', $sheet->fields['observations']);

       // Des repères seuls s'ajoutent sans rien remplacer : pas de conflit.
       $markers = ['base' => $device['base'], 'markers' => [['view_index' => 0, 'x' => 1, 'y' => 1]]];
       $this->assertSame(OfflineSync::RESULT_DONE, $this->push($this->entry(OfflineSync::KIND_CONDITION, $sheet->getID(), $markers))['result']);
   }

   public function testSheetOutOfReachOrSignedIsRefused(): void {
       $other = $this->foreignEntity('PHPUnit hors ligne, tierce');
       $payload = ['base' => '', 'observations' => 'Interdit'];
      foreach ([$this->sheet($other), $this->sheet(null, Assetsign::STATUS_SIGNED), $this->createBareAssetsign($this->entity, Assetsign::TYPE_DON)] as $sheet) {
          $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($this->entry(OfflineSync::KIND_CONDITION, $sheet->getID(), $payload))['result']);
          $sheet->getFromDB($sheet->getID());
          $this->assertNotSame('Interdit', $sheet->fields['observations']);
      }
       $sheet = $this->sheet();
       $this->enable($this->entity, false);
       $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($this->entry(OfflineSync::KIND_PHOTO, $sheet->getID(), []))['result']);
   }

   public function testPhotoIsAddedOnceAndCheckedLikeAnyOther(): void {
       $sheet = $this->sheet();
       $good = (string) tempnam(sys_get_temp_dir(), 'phpunit-hl-');
       $bad = (string) tempnam(sys_get_temp_dir(), 'phpunit-hl-');
       imagejpeg(imagecreatetruecolor(30, 20), $good);
       file_put_contents($bad, '<?php echo 1;');
      try {
          $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($this->entry(OfflineSync::KIND_PHOTO, $sheet->getID(), []))['result']);
          $this->assertSame(OfflineSync::RESULT_REFUSED, $this->push($this->entry(OfflineSync::KIND_PHOTO, $sheet->getID(), []), $bad)['result']);
          $entry = $this->entry(OfflineSync::KIND_PHOTO, $sheet->getID(), [], ['device_time' => 'hier']);
          $this->assertSame(OfflineSync::RESULT_DONE, $this->push($entry, $good)['result']);
          $this->assertTrue($this->push($entry, $good)['replayed']);
          $this->assertCount(1, ConditionPhoto::getForAssetsign($sheet->getID()));
          $this->assertSame(ConditionPhoto::MAX_PER_SHEET - 1, OfflineApp::prepare([], [$sheet->getID()])['sheets'][0]['photos_left']);
      } finally {
          unlink($good);
          unlink($bad);
      }
   }

   public function testDeviceTimeIsReadStrictly(): void {
       $this->assertSame((new \DateTime(self::DEVICE_TIME))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s'), OfflineSync::parseDeviceTime(self::DEVICE_TIME));
      foreach (['', '2026-03-04', '2026-13-04T09:15:30.250Z', '1970-01-01T00:00:00.000Z', '2026-03-04T09:15:30.250+02:00'] as $value) {
          $this->assertNull(OfflineSync::parseDeviceTime($value), $value);
      }
   }

   public function testOldReceiptsAreForgotten(): void {
       global $DB;

       $campaign = $this->campaign();
       $old = self::uuid();
       $DB->insert(OfflineSync::TABLE, ['uuid' => $old, 'users_id' => self::USER, 'date_creation' => date('Y-m-d H:i:s', time() - 200 * DAY_TIMESTAMP)]);
       $this->push($this->entry(OfflineSync::KIND_SCAN, $campaign->getID(), ['code' => 'ANCIEN-1', 'locations_id' => '0']));
       $this->assertSame(0, countElementsInTable(OfflineSync::TABLE, ['uuid' => $old]));
   }

    /** La page hors ligne n'affiche que des textes fournis par OfflineApp::texts(). */
   public function testOfflinePageHasAllItsTextsAndNothingExternal(): void {
       $root = dirname(__DIR__) . '/public/';
       $page = (string) file_get_contents($root . 'offline.html');
       $script = (string) file_get_contents($root . 'js/offline/offline.js') . file_get_contents($root . 'js/offline/mobile.js');
       preg_match_all('/data-t="(\w+)"/', $page, $inPage);
       preg_match_all('/\btexts\.(\w+)/', $script, $inScript);
       $this->assertSame([], array_diff(array_merge($inPage[1], $inScript[1]), array_keys(OfflineApp::texts())));
       $this->assertDoesNotMatchRegularExpression('#(src|href)="(https?:)?//#', $page);

       // Le service worker garde exactement les fichiers statiques de la page, et tous existent.
       $worker = (string) file_get_contents($root . 'sw.js');
       preg_match_all("/^\s+'([\w\/.-]+)',?$/m", $worker, $files);
       $this->assertNotEmpty($files[1]);
      foreach ($files[1] as $file) {
          $this->assertFileExists($root . $file);
          $this->assertStringEndsNotWith('.php', $file);
      }
       preg_match_all('/(?:src|href)="([\w\/.-]+\.(?:js|css|png))"/', $page, $used);
       $this->assertSame([], array_diff($used[1], $files[1]));
   }
}
