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
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Replacement;
use GlpiPlugin\Assetsign\UsageReport;
use GlpiPlugin\Assetsign\UsageReportLogic;

/**
 * Issue #514 : jours d'usage par service, d'après les fiches signées.
 */
final class UsageReportTest extends AssetsignTestCase
{
   private const TODAY = '2025-06-15';

   private int $entityId;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $this->entityId = $this->createTestEntity(0, 'PHPUnit Refacturation ' . random_int(1, mt_getrandmax()));
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function service(string $name): int {
      global $DB;
      $DB->insert('glpi_groups', ['name' => $name, 'completename' => $name, 'entities_id' => 0, 'is_recursive' => 1, 'level' => 1]);

      return (int) $DB->insertId();
   }

   private function person(string $realname, int $group = 0): int {
      global $DB;
      $id = $this->createTestUser('Test', $realname);
      $DB->update('glpi_users', ['groups_id' => $group], ['id' => $id]);

      return $id;
   }

   /** @param array<string, mixed> $extra */
   private function sheet(int $type, int $itemsId, int $usersId, string $day, array $extra = []): int {
      global $DB;
      $DB->insert(Assetsign::getTable(), $extra + [
         'entities_id' => $this->entityId, 'itemtype' => 'Computer', 'items_id' => $itemsId, 'users_id' => $usersId,
         'type' => $type, 'status' => Assetsign::STATUS_SIGNED, 'date_signed' => $day . ' 10:00:00',
      ]);

      return (int) $DB->insertId();
   }

   private function pc(string $name, int $usersId = 0): int {
      global $DB;
      $id = $this->createTestComputer($this->entityId, $name)->getID();
      $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $id]);

      return $id;
   }

   /** @return list<array<string, mixed>> */
   private function may(?array $entities = null): array {
      return UsageReport::collect('2025-05-01', '2025-05-31', $entities ?? [$this->entityId], self::TODAY);
   }

   public function testDaysAreBoundedToThePeriod(): void {
      $sales = $this->service('PHPUnit Ventes');
      $user = $this->person('Vendeur', $sales);
      $whole = $this->pc('PHPUnit A entier', $user);
      $this->sheet(Assetsign::TYPE_HANDOVER, $whole, $user, '2024-01-10');
      $partial = $this->pc('PHPUnit B partiel');
      $this->sheet(Assetsign::TYPE_HANDOVER, $partial, $user, '2025-05-10');
      $this->sheet(Assetsign::TYPE_RETURN, $partial, $user, '2025-05-20');
      $before = $this->pc('PHPUnit C avant');
      $this->sheet(Assetsign::TYPE_HANDOVER, $before, $user, '2025-04-01');
      $this->sheet(Assetsign::TYPE_RETURN, $before, $user, '2025-05-01');
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit D apres', $user), $user, '2025-06-01');
      foreach ([Assetsign::STATUS_SENT, Assetsign::STATUS_CANCELLED, Assetsign::STATUS_DRAFT] as $status) {
         $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit E non signe'), $user, '2025-05-02', ['status' => $status]);
      }
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit F corbeille'), $user, '2025-05-02', ['is_deleted' => 1]);

      $rows = $this->may();
      $this->assertSame(['PHPUnit A entier', 'PHPUnit B partiel'], array_column($rows, 'name'));
      $this->assertSame([31, 10], array_column($rows, 'days'));
      $this->assertSame(['2025-05-01', '2025-05-10'], array_column($rows, 'start'));
      $this->assertSame(['2025-05-31', '2025-05-19'], array_column($rows, 'last'));
      $this->assertSame([true, false], array_column($rows, 'ongoing'));
      $this->assertSame([false, false], array_column($rows, 'check'));
      $this->assertSame([['group' => $sales, 'service' => 'PHPUnit Ventes', 'days' => 41, 'items' => 2]], UsageReportLogic::totals($rows));

      // Période ouverte : jusqu'à aujourd'hui compris.
      $june = UsageReport::collect('2025-06-01', '2025-06-30', [$this->entityId], self::TODAY);
      $this->assertSame([15, 15], array_column($june, 'days'));
   }

   public function testPaperDateHandedItemsMissingItemAndReplacement(): void {
      global $DB;

      $user = $this->person('Papier', $this->service('PHPUnit Papier'));
      $main = $this->pc('PHPUnit A principal');
      $dock = $this->pc('PHPUnit B station');
      $lost = $this->pc('PHPUnit C perdu', $user);
      // Scan joint le 25, papier signé le 11.
      $handover = $this->sheet(Assetsign::TYPE_HANDOVER, $main, $user, '2025-05-25', [
         'status' => Assetsign::STATUS_SIGNED_ON_PAPER, 'paper_signature_date' => '2025-05-11',
      ]);
      $return = $this->sheet(Assetsign::TYPE_RETURN, $main, $user, '2025-05-21');
      foreach ([$dock => AssetsignItem::RETURN_RETURNED, $lost => AssetsignItem::RETURN_MISSING] as $id => $state) {
         $DB->insert(AssetsignItem::getTable(), ['plugin_assetsign_assetsigns_id' => $handover, 'itemtype' => 'Computer', 'items_id' => $id]);
         $DB->insert(AssetsignItem::getTable(), ['plugin_assetsign_assetsigns_id' => $return, 'itemtype' => 'Computer', 'items_id' => $id, 'return_state' => $state]);
      }
      $old = $this->pc('PHPUnit D ancien');
      $new = $this->pc('PHPUnit E nouveau', $user);
      $this->sheet(Assetsign::TYPE_HANDOVER, $old, $user, '2025-05-01');
      $swap = $this->sheet(Assetsign::TYPE_HANDOVER, $new, $user, '2025-05-30');
      $DB->insert(Replacement::TABLE, ['plugin_assetsign_assetsigns_id' => $swap, 'old_itemtype' => 'Computer', 'old_items_id' => $old]);

      $this->assertSame([
         'PHPUnit A principal' => 10, 'PHPUnit B station' => 10, 'PHPUnit C perdu' => 21, 'PHPUnit D ancien' => 29, 'PHPUnit E nouveau' => 2,
      ], array_column($this->may(), 'days', 'name'));
   }

   public function testServiceComesFromTheHistoryOrTheOnlyGroup(): void {
      global $DB;

      [$first, $second] = [$this->service('PHPUnit S1'), $this->service('PHPUnit S2')];
      $moved = $this->person('Mute', $second);
      $DB->insert('glpi_logs', ['itemtype' => 'User', 'items_id' => $moved, 'itemtype_link' => '', 'linked_action' => 0,
         'id_search_option' => 13, 'old_value' => 'x', 'new_value' => 'y', 'old_id' => $first, 'new_id' => $second, 'date_mod' => '2025-05-11 09:00:00']);
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit A mute', $moved), $moved, '2025-05-01');

      $single = $this->person('Unique');
      $DB->insert('glpi_groups_users', ['users_id' => $single, 'groups_id' => $first]);
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit B unique', $single), $single, '2025-05-31');
      $several = $this->person('Plusieurs');
      $DB->insert('glpi_groups_users', ['users_id' => $several, 'groups_id' => $first]);
      $DB->insert('glpi_groups_users', ['users_id' => $several, 'groups_id' => $second]);
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit C plusieurs', $several), $several, '2025-05-29');
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit D anonyme'), 0, '2025-05-28');

      $rows = $this->may();
      $this->assertSame(
         [['PHPUnit A mute', $first, 10], ['PHPUnit B unique', $first, 1], ['PHPUnit A mute', $second, 21], ['PHPUnit C plusieurs', 0, 3], ['PHPUnit D anonyme', 0, 4]],
         array_map(static fn (array $r): array => [$r['name'], $r['group'], $r['days']], $rows)
      );
      $this->assertFalse($rows[4]['check'], 'Une fiche anonymisée n\'est pas une anomalie.');
      $totals = UsageReportLogic::totals($rows);
      $this->assertSame(0, $totals[2]['group']);
      $this->assertSame(39, array_sum(array_column($totals, 'days')));

      $DB->delete('glpi_groups', ['id' => $second]);
      $this->assertStringContainsString((string) $second, array_column($this->may(), 'service', 'group')[$second], 'Service supprimé : nommé par son numéro.');
   }

   /** Le service lu dans l'historique est bien celui que GLPI y écrit (numéro d'option, colonnes). */
   public function testGlpiHistoryOfTheDefaultGroupIsRead(): void {
      global $DB;

      [$first, $second] = [$this->service('PHPUnit H1'), $this->service('PHPUnit H2')];
      $user = $this->person('Historique');
      foreach ([$first, $second] as $group) {
         $DB->insert('glpi_groups_users', ['users_id' => $user, 'groups_id' => $group]);
         (new \User())->update(['id' => $user, 'groups_id' => $group]);
      }
      $yesterday = date('Y-m-d', strtotime('-1 day'));
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit historique', $user), $user, $yesterday);
      $rows = UsageReport::collect($yesterday, date('Y-m-d'), [$this->entityId], date('Y-m-d'));
      $this->assertSame([$second], array_values(array_unique(array_column($rows, 'group'))), 'Service renseigné puis changé aujourd\'hui.');
      $DB->update('glpi_logs', ['date_mod' => $yesterday . ' 00:00:01'], ['itemtype' => 'User', 'items_id' => $user, 'new_id' => $first]);
      $rows = UsageReport::collect($yesterday, date('Y-m-d'), [$this->entityId], date('Y-m-d'));
      $this->assertSame([$first => 1, $second => 1], array_column($rows, 'days', 'group'));
   }

   public function testTakenBackWithoutSignedReturnIsReported(): void {
      $user = $this->person('Repris');
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit repris'), $user, '2025-05-10');
      $row = $this->may()[0];
      $this->assertTrue($row['check']);
      $this->assertSame(22, $row['days'], 'Signalé, jamais corrigé.');
   }

   public function testOnlyTheRequestedEntitiesAreCountedButEndsComeFromEverywhere(): void {
      $other = $this->createTestEntity(0, 'PHPUnit Refacturation autre');
      $user = $this->person('Entites');
      $moved = $this->pc('PHPUnit deplace');
      $this->sheet(Assetsign::TYPE_HANDOVER, $moved, $user, '2025-05-01');
      $this->sheet(Assetsign::TYPE_RETURN, $moved, $user, '2025-05-06', ['entities_id' => $other]);
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit ailleurs', $user), $user, '2025-05-01', ['entities_id' => $other, 'is_recursive' => 1]);

      $this->assertSame(['PHPUnit deplace' => 5], array_column($this->may(), 'days', 'name'));
      $this->assertSame(['PHPUnit ailleurs' => 31], array_column($this->may([$other]), 'days', 'name'));
      $this->assertSame([], $this->may([]));
   }

   public function testNumberOfQueriesDoesNotDependOnTheVolume(): void {
      global $DB;

      // Compteur du serveur, propre a la connexion : independant du mode de mise au point de GLPI.
      $selects = static function () use ($DB): int {
         $count = 0;
         foreach ($DB->doQuery("SHOW SESSION STATUS LIKE 'Com_select'") as $row) {
            $count = (int) $row['Value'];
         }

         return $count;
      };
      $measure = function () use ($selects): int {
         $before = $selects();
         $this->may();

         return $selects() - $before;
      };
      $add = function (int $number): void {
         for ($i = 0; $i < $number; $i++) {
            $user = $this->person('Volume' . $i, $this->service('PHPUnit Volume ' . $i . '-' . $number));
            $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit volume ' . $i, $user), $user, '2025-05-02');
         }
      };
      $add(2);
      $this->may(); // caches de GLPI remplis
      $few = $measure();
      $add(12);
      $this->assertGreaterThan(0, $few);
      $this->assertSame($few, $measure());
      $this->assertCount(14, $this->may());
   }

   public function testCsvMatchesTheScreenAndIsNeutralised(): void {
      $service = $this->service('=HYPERLINK("http://exemple.invalid")');
      $user = $this->person('@Formule', $service);
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('+PHPUnit;"PC"', $user), $user, '2025-05-10');
      $rows = $this->may();

      $csv = UsageReport::toCsv($rows, false);
      $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
      $this->assertStringNotContainsString('Formule', $csv, 'Le nom de la personne n\'est ajouté que sur demande.');
      $lines = array_map(static fn (string $l): array => str_getcsv($l, ';', '"', ''), explode("\n", trim(substr($csv, 3))));
      $this->assertCount(2, $lines);
      $this->assertSame('\'=HYPERLINK("http://exemple.invalid")', $lines[1][0]);
      $this->assertSame('\'+PHPUnit;"PC"', $lines[1][2]);
      $this->assertSame(['2025-05-10', '2025-05-31', '22'], array_slice($lines[1], 4, 3));

      $named = UsageReport::toCsv($rows, true);
      $this->assertStringContainsString('Formule', $named);
      $this->assertStringContainsString(';22', UsageReport::totalsToCsv(UsageReportLogic::totals($rows)));
   }

   public function testExportIsLogged(): void {
      $count = countElementsInTable('glpi_events', ['message' => ['LIKE', '%2025-05-01%2025-05-31%']]);
      $level = $GLOBALS['CFG_GLPI']['event_loglevel'];
      $GLOBALS['CFG_GLPI']['event_loglevel'] = 5;
      UsageReport::logExport('2025-05-01', '2025-05-31', 3, true);
      UsageReport::logExport('2025-05-01', '2025-05-31', 3, false);
      $GLOBALS['CFG_GLPI']['event_loglevel'] = $level;
      $this->assertSame($count + 2, countElementsInTable('glpi_events', ['message' => ['LIKE', '%2025-05-01%2025-05-31%']]));
   }

   public function testMenuNeedsTheReadRight(): void {
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = 0;
      $this->assertFalse(UsageReport::getMenuContent());
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      $menu = UsageReport::getMenuContent();
      $this->assertSame('/plugins/assetsign/front/usagereport.php', $menu['page'] ?? null);
      $this->assertSame(UsageReport::getTypeName(), $menu['title'] ?? null);
   }

   public function testPageShowsTheRuleAndEscapesNames(): void {
      $user = $this->person('Ecran', $this->service('PHPUnit <script>x</script>'));
      $this->sheet(Assetsign::TYPE_HANDOVER, $this->pc('PHPUnit ecran'), $user, '2025-05-10');
      $render = fn (array $rows, bool $valid): string => TemplateRenderer::getInstance()->render('@assetsign/usage_report.html.twig', [
         'self_url' => '/x', 'period' => ['from' => '2025-05-01', 'to' => '2025-05-31', 'valid' => $valid], 'open_period' => !$valid,
         'today' => self::TODAY, 'max_years' => 5, 'presets' => [['label' => 'P', 'url' => '/p', 'active' => true]],
         'entity_choices' => [1 => 'E1', 2 => 'E2'], 'entities_id' => 1, 'with_person' => $valid,
         'totals' => UsageReportLogic::totals($rows), 'total_days' => 22, 'rows' => $rows, 'row_count' => count($rows) + 1,
         'check_count' => count($rows), 'check_label' => UsageReport::checkLabel(), 'export_query' => 'from=a',
      ]);
      $html = $render($this->may(), true);
      $this->assertStringContainsString('id="usage-rules"', $html);
      $this->assertStringContainsString('id="usage-totals"', $html);
      $this->assertStringContainsString('Ecran', $html);
      $this->assertStringNotContainsString('<script>x', $html);
      $empty = $render([], false);
      $this->assertStringContainsString('id="usage-rules"', $empty);
      $this->assertStringNotContainsString('id="usage-totals"', $empty);
      $this->assertStringContainsString('alert-warning', $empty);
   }
}
