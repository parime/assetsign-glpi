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

use GlpiPlugin\Assetsign\Accessory;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignAccessory;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Dashboard\CardProvider;
use GlpiPlugin\Assetsign\Loan;
use GlpiPlugin\Assetsign\NotificationTargetStockThreshold;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\StockCount;
use GlpiPlugin\Assetsign\StockOverview;
use GlpiPlugin\Assetsign\StockThreshold;
use Peripheral;

/**
 * Issue #554 : quantités par type de matériel (en stock, attribué, en prêt, en réparation), limitées
 * aux entités actives et au droit de lecture du matériel, seuils de stock bas et alerte unique.
 */
final class StockTest extends AssetsignTestCase
{
   private int $entityId;

   private int $usersId;

   private int $typesId;

   private int $stockState;

   private int $repairState;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   /** @var array<string, mixed> */
   private array $savedConfig = [];

   protected function setUp(): void {
      parent::setUp();
      global $DB, $CFG_GLPI;
      $this->savedSession = $_SESSION;
      foreach (['use_notifications', 'notifications_mailing'] as $key) {
         $this->savedConfig[$key] = $CFG_GLPI[$key] ?? 0;
      }
      $this->entityId = $this->createTestEntity(0, 'PHPUnit Stock ' . random_int(1, mt_getrandmax()));
      $this->activate([$this->entityId]);
      $this->stockState = $this->createTestState('PHPUnit en stock');
      $this->repairState = $this->createTestState('PHPUnit en reparation');
      $DB->insert(Config::getTable(), [
         'entities_id'         => $this->entityId,
         'stock_states'        => json_encode([$this->stockState]),
         'stock_repair_states' => json_encode([$this->repairState]),
      ]);
      $this->usersId = $this->createTestUser('Paul', 'Emprunteur', ['entities_id' => $this->entityId]);
      $this->typesId = $this->type('PHPUnit Souris');
   }

   protected function tearDown(): void {
      global $CFG_GLPI;
      foreach ($this->savedConfig as $key => $value) {
         $CFG_GLPI[$key] = $value;
      }
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   /** @param list<int> $entities */
   private function activate(array $entities): void {
      $_SESSION['glpiactiveentities'] = $entities;
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
      $_SESSION['glpiactive_entity'] = $entities[0];
   }

   private function type(string $name): int {
      global $DB;
      $DB->insert('glpi_peripheraltypes', ['name' => $name]);

      return (int) $DB->insertId();
   }

   /** @param array<string, mixed> $fields */
   private function mouse(array $fields = [], ?int $entity = null): int {
      global $DB;
      $DB->insert('glpi_peripherals', $fields + [
         'name'               => 'PHPUnit souris ' . random_int(1, mt_getrandmax()),
         'entities_id'        => $entity ?? $this->entityId,
         'peripheraltypes_id' => $this->typesId,
      ]);

      return (int) $DB->insertId();
   }

   private function sheet(int $itemsId, int $type, ?string $until, array $fields = [], string $itemtype = 'Peripheral'): int {
      global $DB;
      $DB->insert(Assetsign::getTable(), $fields + [
         'entities_id'   => $this->entityId,
         'itemtype'      => $itemtype,
         'items_id'      => $itemsId,
         'users_id'      => $this->usersId,
         'type'          => $type,
         'status'        => Assetsign::STATUS_SIGNED,
         'loan_until'    => $until,
         'date_creation' => date('Y-m-d H:i:s', strtotime('-10 days')),
      ]);

      return (int) $DB->insertId();
   }

   private static function day(string $offset): string {
      return date('Y-m-d', strtotime($offset));
   }

   /** @return array<string, int> quantités de la seule ligne attendue pour le type de test */
   private function quantities(): array {
      $rows = array_values(array_filter(
         StockOverview::counter()->rows(StockCount::GROUP_ENTITY, false),
         fn (array $row): bool => $row['itemtype'] === Peripheral::class && $row['types_id'] === $this->typesId
      ));
      $this->assertCount(1, $rows);

      return array_intersect_key($rows[0], array_flip([...StockCount::CATEGORIES, StockCount::OVERDUE, 'total']));
   }

   public function testEveryItemIsCountedInExactlyOneColumn(): void {
      $user = ['users_id' => $this->usersId];
      $this->mouse(['states_id' => $this->stockState]);
      $this->mouse(['states_id' => $this->stockState]);
      $this->mouse($user);
      $this->mouse(['states_id' => $this->repairState] + $user);
      $this->mouse();
      $this->sheet($this->mouse($user), Assetsign::TYPE_HANDOVER, self::day('+5 days'));
      $this->sheet($this->mouse($user), Assetsign::TYPE_HANDOVER, self::day('-1 day'));
      // Jamais comptés : corbeille, gabarit, autre entité.
      $this->mouse(['is_deleted' => 1]);
      $this->mouse(['is_template' => 1]);
      $this->mouse([], 0);

      $this->assertSame([
         'stock' => 2, 'assigned' => 1, 'loan' => 2, 'repair' => 1, 'other' => 1, 'overdue' => 1, 'total' => 7,
      ], $this->quantities());
   }

   public function testWithoutStockStatesAnItemWithoutUserIsInStock(): void {
      global $DB;
      $DB->update(Config::getTable(), ['stock_states' => '[]'], ['entities_id' => $this->entityId]);
      $this->mouse();
      $this->mouse(['users_id' => $this->usersId]);

      $quantities = $this->quantities();
      $this->assertSame([1, 1, 0], [$quantities['stock'], $quantities['assigned'], $quantities['other']]);
   }

   public function testRetiredItemsAreNotCounted(): void {
      global $DB;
      $retired = $this->createTestState('PHPUnit perdu');
      $DB->update(Config::getTable(), ['retired_states' => json_encode([$retired])], ['entities_id' => $this->entityId]);
      $this->mouse(['states_id' => $retired]);
      $this->mouse(['states_id' => $this->stockState]);

      $this->assertSame(1, $this->quantities()['total']);
   }

   /** Un prêt compté ici est exactement un prêt que Loan considère comme non rendu. */
   public function testLoansFollowTheSameRuleAsTheLoanList(): void {
      $user = ['users_id' => $this->usersId];
      $until = self::day('+5 days');
      $active = $this->sheet($this->mouse($user), Assetsign::TYPE_HANDOVER, $until);
      $reassigned = $this->sheet($this->mouse(['users_id' => 0]), Assetsign::TYPE_HANDOVER, $until);
      $returnedItem = $this->mouse($user);
      $returned = $this->sheet($returnedItem, Assetsign::TYPE_HANDOVER, $until);
      $this->sheet($returnedItem, Assetsign::TYPE_RETURN, null, ['date_creation' => date('Y-m-d H:i:s')]);
      $oldReturnItem = $this->mouse($user);
      $this->sheet($oldReturnItem, Assetsign::TYPE_RETURN, null, ['date_creation' => date('Y-m-d H:i:s', strtotime('-1 year'))]);
      $reloaned = $this->sheet($oldReturnItem, Assetsign::TYPE_HANDOVER, $until);
      $external = $this->sheet($this->mouse(), Assetsign::TYPE_HANDOVER, $until, ['beneficiary_type' => Assetsign::BENEFICIARY_EXTERNAL, 'users_id' => 0]);
      $draft = $this->sheet($this->mouse($user), Assetsign::TYPE_HANDOVER, $until, ['status' => Assetsign::STATUS_CANCELLED]);

      $ids = array_map(static fn (array $row): int => (int) $row['id'], Loan::findActive(['entities_id' => $this->entityId]));
      sort($ids);
      $this->assertSame([$active, $reloaned, $external], $ids);
      $this->assertSame(count($ids), $this->quantities()['loan']);
      $this->assertNotContains($reassigned, $ids);
      $this->assertNotContains($returned, $ids);
      $this->assertNotContains($draft, $ids);
   }

   public function testAnItemHandedWithALoanedOneIsOnLoanUntilItIsReturned(): void {
      global $DB;
      $computer = $this->createTestComputer($this->entityId, 'PHPUnit PC pret');
      $DB->update('glpi_computers', ['users_id' => $this->usersId], ['id' => $computer->getID()]);
      $mouse = $this->mouse(['users_id' => $this->usersId]);
      $line = ['itemtype' => Peripheral::class, 'items_id' => $mouse];
      $loan = $this->sheet($computer->getID(), Assetsign::TYPE_HANDOVER, self::day('-2 days'), [], 'Computer');
      $DB->insert(AssetsignItem::getTable(), $line + ['plugin_assetsign_assetsigns_id' => $loan]);
      $this->assertSame([1, 1, 0], [$this->quantities()['loan'], $this->quantities()['overdue'], $this->quantities()['assigned']]);
      $this->assertSame([$mouse => ['until' => self::day('-2 days'), 'assetsigns_id' => $loan]], StockCount::loansOf(Peripheral::class, [$mouse]));

      $return = $this->sheet($computer->getID(), Assetsign::TYPE_RETURN, null, ['date_creation' => date('Y-m-d H:i:s')], 'Computer');
      $DB->insert(AssetsignItem::getTable(), $line + ['plugin_assetsign_assetsigns_id' => $return, 'return_state' => AssetsignItem::RETURN_MISSING]);
      $this->assertSame(1, $this->quantities()['loan'], 'manquant au retour : toujours en prêt');

      $DB->update(AssetsignItem::getTable(), ['return_state' => AssetsignItem::RETURN_RETURNED], ['plugin_assetsign_assetsigns_id' => $return]);
      $this->assertSame([0, 1], [$this->quantities()['loan'], $this->quantities()['assigned']]);
   }

   public function testRowsAreSplitByLocationAndModelAndTheDetailedListMatches(): void {
      global $DB;
      $location = $this->createTestLocation('PHPUnit Lyon');
      $DB->insert('glpi_peripheralmodels', ['name' => 'PHPUnit M185']);
      $model = (int) $DB->insertId();
      $stock = ['states_id' => $this->stockState];
      $this->mouse($stock + ['locations_id' => $location, 'peripheralmodels_id' => $model, 'name' => 'PHPUnit A']);
      $this->mouse($stock + ['locations_id' => $location, 'peripheralmodels_id' => $model, 'name' => 'PHPUnit B']);
      $this->mouse($stock);

      $filters = StockOverview::filters(['by' => 'location', 'models' => 1, 'itemtype' => Peripheral::class]);
      $rows = array_values(array_filter(StockOverview::rows($filters), fn (array $r): bool => $r['types_id'] === $this->typesId));
      $this->assertCount(2, $rows);
      $byLocation = array_column($rows, null, 'group_id');
      $this->assertSame(['PHPUnit Lyon', 'PHPUnit M185', 2], [$byLocation[$location]['group_label'], $byLocation[$location]['model_label'], $byLocation[$location]['stock']]);
      $this->assertSame(1, $byLocation[0]['stock']);

      $query = ['list' => 'stock', 'itemtype' => Peripheral::class, 'types_id' => $this->typesId, 'group_id' => $location, 'models_id' => $model, 'by' => 'location', 'models' => 1];
      $items = StockOverview::items($query, 0, 1);
      $this->assertSame(2, $items['count']);
      $this->assertSame(['PHPUnit A'], array_column($items['rows'], 'name'), 'une page à la fois');
      $this->assertNotNull($items['rows'][0]['url']);
      $this->assertSame(1, StockOverview::items(['group_id' => 0, 'models_id' => 0] + $query, 0, 10)['count']);
      $this->assertSame(0, StockOverview::items(['list' => 'loan'] + $query, 0, 10)['count']);
      foreach ([['list' => 'x'] + $query, ['itemtype' => 'User'] + $query, ['itemtype' => ['a']] + $query, []] as $forged) {
         $this->assertNull(StockOverview::items($forged, 0, 10));
      }

      $csv = StockOverview::toCsv($rows, $filters);
      $this->assertStringContainsString('"PHPUnit Souris";"PHPUnit M185";"PHPUnit Lyon";2;0;0;0;0;0;2', $csv);
      $this->assertSame(3, substr_count(trim($csv), "\n") + 1);
   }

   public function testCsvCellsAreNeutralized(): void {
      global $DB;
      $DB->update('glpi_peripheraltypes', ['name' => '=cmd|calc'], ['id' => $this->typesId]);
      $this->mouse();
      $filters = StockOverview::filters([]);

      $this->assertStringContainsString("'=cmd|calc", StockOverview::toCsv(StockOverview::rows($filters), $filters));
   }

   public function testAnotherEntityIsNeverCountedInThePageTheListOrTheCards(): void {
      $other = $this->createTestEntity(0, 'PHPUnit Stock autre');
      $this->mouse(['states_id' => $this->stockState]);
      $hidden = $this->mouse([], $other);
      $this->sheet($hidden, Assetsign::TYPE_HANDOVER, self::day('-1 day'), ['beneficiary_type' => Assetsign::BENEFICIARY_EXTERNAL]);
      $this->activate([$this->entityId]);

      $this->assertSame([1, 0, 1], [$this->quantities()['stock'], $this->quantities()['overdue'], $this->quantities()['total']]);
      $this->assertSame(1, CardProvider::stockAvailable()['number']);
      $this->assertSame(0, CardProvider::stockOverdue()['number']);
      $this->activate([$other]);
      $this->assertSame([0, 1, 1, 0], [
         CardProvider::stockAvailable()['number'], CardProvider::stockLoaned()['number'],
         CardProvider::stockOverdue()['number'], CardProvider::stockAssigned()['number'],
      ]);
   }

   public function testTheReadRightOfEachItemtypeIsEnforced(): void {
      global $DB;
      $DB->update(Config::getTable(), ['stock_states' => '[]'], ['entities_id' => $this->entityId]);
      $_SESSION['glpiID'] = $this->usersId;
      $_SESSION['glpigroups'] = [];
      $this->mouse();
      $this->mouse(['users_id' => $this->usersId]);
      $this->mouse(['users_id' => 2]);
      $this->assertSame(3, $this->quantities()['total']);

      // « Voir les matériels possédés » : seulement les siens.
      $_SESSION['glpiactiveprofile'][Peripheral::$rightname] = READ_OWNED;
      $this->assertSame([0, 1, 1], [$this->quantities()['stock'], $this->quantities()['assigned'], $this->quantities()['total']]);

      $_SESSION['glpiactiveprofile'][Peripheral::$rightname] = 0;
      $this->assertNotContains(Peripheral::class, StockOverview::counter()->getItemtypes());
      $this->assertSame(0, CardProvider::stockAvailable()['number']);
      $this->assertNull(StockOverview::items(['list' => 'stock', 'itemtype' => Peripheral::class], 0, 10));
   }

   public function testCardsAreZeroWithoutTheAssetsignRight(): void {
      $this->mouse(['states_id' => $this->stockState]);
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '5']]));
      $this->assertSame([1, 1], [CardProvider::stockAvailable()['number'], CardProvider::stockLow()['number']]);

      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = 0;
      $this->assertSame([0, 0], [CardProvider::stockAvailable()['number'], CardProvider::stockLow()['number']]);
      $this->assertSame([], StockOverview::accessories());
      $this->assertFalse(StockOverview::getMenuContent());
   }

   public function testAccessoriesHandedOutAndNotReturned(): void {
      global $DB;
      $DB->insert(Accessory::getTable(), ['name' => 'PHPUnit chargeur', 'entities_id' => $this->entityId]);
      $accessory = (int) $DB->insertId();
      $handover = $this->sheet($this->mouse(), Assetsign::TYPE_HANDOVER, null);
      $return = $this->sheet($this->mouse(), Assetsign::TYPE_RETURN, null);
      $cancelled = $this->sheet($this->mouse(), Assetsign::TYPE_HANDOVER, null, ['status' => Assetsign::STATUS_CANCELLED]);
      AssetsignAccessory::attach($handover, $accessory, 3);
      AssetsignAccessory::attach($cancelled, $accessory, 10);
      AssetsignAccessory::attach($return, $accessory, 1);

      $expected = ['name' => 'PHPUnit chargeur', 'handed' => 3, 'returned' => 1, 'outstanding' => 2];
      $this->assertSame([$expected], StockOverview::accessories());
      $this->assertStringContainsString('"PHPUnit chargeur";3;1;2', StockOverview::accessoriesToCsv([$expected]));

      $DB->update(AssetsignAccessory::getTable(), ['is_returned' => 0], ['plugin_assetsign_assetsigns_id' => $return]);
      $this->assertSame(3, StockOverview::accessories()[0]['outstanding'], 'ligne décochée : non rendu');
   }

   // ----------------------------------------------------------------------------------- Seuils

   /**
    * @param list<array{0: int, 1: string}> $rows
    * @return array<string, mixed>
    */
   private function form(array $rows): array {
      return [
         'stock_threshold_type'  => array_map(static fn (array $row): string => 'Peripheral:' . $row[0], $rows),
         'stock_threshold_value' => array_column($rows, 1),
      ];
   }

   /** @return array<int, array<string, mixed>> seuils de l'entité, par type */
   private function thresholds(): array {
      global $DB;

      return array_column(iterator_to_array($DB->request([
         'FROM' => StockThreshold::getTable(), 'WHERE' => ['entities_id' => $this->entityId],
      ]), false), null, 'types_id');
   }

   public function testThresholdsAreSavedReplacedAndCheckedAgainstKnownTypes(): void {
      $keyboard = $this->type('PHPUnit Clavier');
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '3'], [$keyboard, '0'], [999999999, '4'], [0, '']]));
      $this->assertSame([$this->typesId => 3, $keyboard => 0], array_map('intval', array_column($this->thresholds(), 'threshold', 'types_id')));

      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '4'], [$keyboard, '-1']]));
      $this->assertSame([$this->typesId => 4], array_map('intval', array_column($this->thresholds(), 'threshold', 'types_id')));

      $forged = ['stock_threshold_type' => ['User:1', ['x']], 'stock_threshold_value' => ['1', '1']];
      $this->assertSame([], StockThreshold::parseRows($forged));
   }

   public function testAThresholdCountsTheSubEntitiesAndIsHiddenFromWhoDoesNotSeeThemAll(): void {
      $child = $this->createTestEntity($this->entityId, 'PHPUnit Stock fille');
      $this->mouse(['states_id' => $this->stockState]);
      $this->mouse(['states_id' => $this->stockState], $child);
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '2'], [0, '1']]));
      $this->activate([$this->entityId, $child]);

      $low = StockOverview::lowStock();
      $this->assertCount(1, $low, 'tous les types réunis : 2 en stock, au-dessus du seuil de 1');
      $this->assertSame([2, $this->typesId], [$low[0]['stock'], $low[0]['types_id']]);

      $this->activate([$this->entityId]);
      $this->assertSame([], StockOverview::lowStock(), 'une sous-entité n\'est pas visible');
      $this->activate([$this->entityId, $child]);
      $_SESSION['glpiactiveprofile'][Peripheral::$rightname] = READ_ASSIGNED;
      $this->assertSame([], StockOverview::lowStock(), 'tout le matériel n\'est pas visible');
   }

   /** @return list<array<string, mixed>> e-mails de stock bas en file pour cette adresse */
   private function mails(string $email): array {
      global $DB;

      return array_values(iterator_to_array($DB->request([
         'FROM' => 'glpi_queuednotifications', 'WHERE' => ['itemtype' => StockThreshold::class, 'recipient' => $email],
      ])));
   }

   public function testTheAlertIsSentOncePerDrop(): void {
      global $DB, $CFG_GLPI;
      $CFG_GLPI['use_notifications'] = 1;
      $CFG_GLPI['notifications_mailing'] = 1;
      $email = 'stock' . random_int(1, mt_getrandmax()) . '@example.com';
      $DB->insert('glpi_useremails', ['users_id' => $this->usersId, 'email' => $email, 'is_default' => 1, 'is_dynamic' => 0]);
      $DB->insert('glpi_profiles_users', ['users_id' => $this->usersId, 'profiles_id' => 4, 'entities_id' => $this->entityId, 'is_recursive' => 1]);
      $DB->update(Config::getTable(), ['stock_alert_users' => json_encode([$this->usersId])], ['entities_id' => $this->entityId]);
      $mouse = $this->mouse(['states_id' => $this->stockState]);
      StockThreshold::sendAlerts(); // seuils déjà présents dans la base de test
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '1']]));
      // La tâche planifiée n'a pas de session : rien ne doit dépendre des entités actives.
      $session = $_SESSION;
      $_SESSION['glpiactiveentities'] = [];

      $this->assertSame(1, StockThreshold::sendAlerts());
      $this->assertSame(0, StockThreshold::sendAlerts(), 'pas de répétition à chaque passage');
      $mails = $this->mails($email);
      $this->assertCount(1, $mails);
      $this->assertStringContainsString('PHPUnit Souris', $mails[0]['body_html']);
      $this->assertStringContainsString('/plugins/assetsign/front/stock.php', $mails[0]['body_html']);
      $this->assertStringNotContainsString('##', $mails[0]['body_html'] . $mails[0]['name']);

      // Stock remonté puis redescendu : une nouvelle alerte.
      $second = $this->mouse(['states_id' => $this->stockState]);
      $this->assertSame(0, StockThreshold::sendAlerts());
      $this->assertNull($this->thresholds()[$this->typesId]['date_alert']);
      $DB->update('glpi_peripherals', ['states_id' => $this->repairState], ['id' => [$mouse, $second]]);
      $this->assertSame(1, StockThreshold::sendAlerts());

      // Enregistrer sans rien changer ne relance rien ; changer le seuil relance.
      $_SESSION = $session;
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '1']]));
      $this->assertSame(0, StockThreshold::sendAlerts());
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '2']]));
      $this->assertSame(1, StockThreshold::sendAlerts());
   }

   public function testTheAlertWaitsWhileNotificationsAreDisabled(): void {
      global $CFG_GLPI;
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '1']]));
      $CFG_GLPI['use_notifications'] = 0;

      $this->assertSame(0, StockThreshold::sendAlerts());
      $this->assertNull($this->thresholds()[$this->typesId]['date_alert']);
   }

   public function testARecipientMustHaveAccessToTheEntity(): void {
      global $DB;
      $allowed = $this->createTestUser('Anna', 'Habilitee');
      $DB->insert('glpi_profiles_users', ['users_id' => $allowed, 'profiles_id' => 4, 'entities_id' => $this->entityId, 'is_recursive' => 0]);
      $stranger = $this->createTestUser('Zoe', 'Etrangere');
      $DB->delete('glpi_profiles_users', ['users_id' => $stranger]);

      $data = StockThreshold::checkRecipients($this->entityId, ['stock_alert_users' => json_encode([$allowed, $stranger])]);

      $this->assertSame([$allowed], json_decode($data['stock_alert_users'], true));
      unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
   }

   public function testSettingsAreKeptWhenTheFormDoesNotSendThem(): void {
      $this->assertArrayNotHasKey('stock_repair_states', Config::buildRow([]));
      $row = Config::buildRow(['stock_repair_states' => ['4', '4', '0', 'x'], 'stock_alert_groups' => '']);
      $this->assertSame(['[4]', '[]'], [$row['stock_repair_states'], $row['stock_alert_groups']]);
   }

   public function testTheRestockTicketIsOnlyProposed(): void {
      $before = countElementsInTable('glpi_tickets');
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '1']]));

      $ticket = StockThreshold::restockTicket(StockOverview::lowStock()[0]);

      $this->assertStringContainsString('PHPUnit Souris', $ticket['name']);
      $this->assertSame($this->entityId, $ticket['entities_id']);
      $this->assertSame($before, countElementsInTable('glpi_tickets'));
   }

   // ------------------------------------------------------------- Réglages, notification, tâche

   public function testNewRecipientsRearmTheAlertOfTheEntityAndOfItsInheritingChildren(): void {
      global $DB;
      $child = $this->createTestEntity($this->entityId, 'PHPUnit Stock heritiere');
      $group = (int) (new \Group())->add(['name' => 'PHPUnit Stock groupe', 'entities_id' => $this->entityId, 'is_recursive' => 1]);
      foreach ([$this->entityId, $child] as $entity) {
         $DB->insert(StockThreshold::getTable(), [
            'entities_id' => $entity, 'itemtype' => 'Peripheral', 'types_id' => $this->typesId, 'threshold' => 1, 'date_alert' => date('Y-m-d H:i:s'),
         ]);
      }
      $alerts = fn (): int => countElementsInTable(StockThreshold::getTable(), [
         'entities_id' => [$this->entityId, $child], ['NOT' => ['date_alert' => null]],
      ]);

      $same = StockThreshold::checkRecipients($this->entityId, ['stock_alert_groups' => '[]']);
      $this->assertSame(['[]', 2], [$same['stock_alert_groups'], $alerts()], 'rien de changé : rien à renvoyer');

      $data = StockThreshold::checkRecipients($this->entityId, ['stock_alert_groups' => json_encode([$group, 999999999])]);
      $this->assertSame([json_encode([$group]), 0], [$data['stock_alert_groups'], $alerts()]);
      unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
   }

   public function testTheSettingsTabListsTheSavedThresholdsAndTheKnownTypes(): void {
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '7']]));

      $data = StockThreshold::formData($this->entityId, Config::getForEntity($this->entityId));

      $this->assertSame([['choice' => 'Peripheral:' . $this->typesId, 'threshold' => 7]], $data['thresholds']);
      $this->assertSame([$this->repairState], $data['repair_states']);
      // Crochets indispensables : sans eux, PHP ne garde que la dernière valeur d'un choix multiple.
      $this->assertMatchesRegularExpression('/<select name=["\']stock_alert_users\[\]/', $data['users_dropdown']);
      $this->assertMatchesRegularExpression('/<select name=["\']stock_alert_groups\[\]/', $data['groups_dropdown']);
      $choices = array_column($data['choices'], 'choices', 'itemtype')['Peripheral'];
      $this->assertStringContainsString('PHPUnit Souris', $choices['Peripheral:' . $this->typesId]);
      $this->assertArrayHasKey('Peripheral:0', $choices);
   }

   public function testLabelsOfAThreshold(): void {
      $this->assertSame(Peripheral::getTypeName(2), StockThreshold::label('Peripheral', 0));
      $this->assertStringContainsString(Peripheral::getTypeName(1), StockThreshold::label('Peripheral', $this->typesId));
      $this->assertSame('Inconnu', StockThreshold::label('Inconnu', 3));
      $this->assertNotSame('', StockThreshold::getTypeName(1));
      $this->assertNotSame('', StockThreshold::getIcon());
   }

   public function testAThresholdOnADeletedTypeOrAnUnmanagedItemtypeIsIgnored(): void {
      global $DB;
      foreach ([['Peripheral', 999999999], ['User', 0]] as [$itemtype, $type]) {
         $DB->insert(StockThreshold::getTable(), [
            'entities_id' => $this->entityId, 'itemtype' => $itemtype, 'types_id' => $type, 'threshold' => 5,
         ]);
      }
      $this->assertSame([], StockThreshold::situation(true));
      $this->activate([]);
      $this->assertSame([], StockThreshold::situation(true));
   }

   public function testTheScheduledTaskReportsTheNumberOfTypes(): void {
      global $CFG_GLPI;
      $CFG_GLPI['use_notifications'] = 1;
      $CFG_GLPI['notifications_mailing'] = 1;
      StockThreshold::sendAlerts();
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '1'], [0, '0']]));

      $task = new \CronTask();
      $this->assertTrue($task->getFromDBbyName(StockThreshold::class, 'assetsignStockAlerts'), 'tâche planifiée enregistrée');
      $this->assertSame(1, StockThreshold::cronAssetsignStockAlerts($task));
      $this->assertSame(0, StockThreshold::cronAssetsignStockAlerts($task));
      $this->assertArrayHasKey('description', StockThreshold::cronInfo('assetsignStockAlerts'));
      $this->assertSame([], StockThreshold::cronInfo('autre'));
   }

   public function testGroupMembersReceiveTheAlertOnlyWithAccessToTheEntity(): void {
      global $DB;
      $group = (int) (new \Group())->add(['name' => 'PHPUnit Stock alertes', 'entities_id' => $this->entityId, 'is_recursive' => 1]);
      $emails = [];
      foreach (['Membre' => true, 'Exterieur' => false] as $name => $access) {
         $user = $this->createTestUser('Stock', $name);
         $DB->delete('glpi_profiles_users', ['users_id' => $user]);
         if ($access) {
            $DB->insert('glpi_profiles_users', ['users_id' => $user, 'profiles_id' => 4, 'entities_id' => $this->entityId, 'is_recursive' => 0]);
         }
         $emails[$name] = 'stock' . random_int(1, mt_getrandmax()) . '@example.com';
         $DB->insert('glpi_useremails', ['users_id' => $user, 'email' => $emails[$name], 'is_default' => 1, 'is_dynamic' => 0]);
         $DB->insert('glpi_groups_users', ['users_id' => $user, 'groups_id' => $group]);
      }
      $DB->update(Config::getTable(), ['stock_alert_groups' => json_encode([$group])], ['entities_id' => $this->entityId]);
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '1']]));

      $target = $this->target();
      $target->addSpecificTargets(['type' => 1, 'items_id' => 1], []);
      $this->assertSame([], $target->getTargets(), 'autre destinataire de GLPI : non traité ici');
      $target->addSpecificTargets(['type' => 1, 'items_id' => NotificationTargetStockThreshold::TARGET_RECIPIENTS], []);
      $this->assertSame([$emails['Membre']], array_values(array_column($target->getTargets(), 'email')));
   }

   private function target(): NotificationTargetStockThreshold {
      $threshold = new StockThreshold();
      $threshold->getFromDB((int) $this->thresholds()[$this->typesId]['id']);

      $target = new NotificationTargetStockThreshold($this->entityId, NotificationTargetStockThreshold::EVENT_LOW, $threshold);
      $target->setMode(\Notification_NotificationTemplate::MODE_MAIL);
      $target->setEvent(\NotificationEventMailing::class);

      return $target;
   }

   public function testTheNotificationOffersItsRecipientsAndTags(): void {
      StockThreshold::saveForEntity($this->entityId, $this->form([[$this->typesId, '1']]));
      $target = $this->target();
      $this->assertArrayHasKey(NotificationTargetStockThreshold::EVENT_LOW, $target->getEvents());
      $target->addAdditionalTargets();
      $this->assertStringContainsString('_' . NotificationTargetStockThreshold::TARGET_RECIPIENTS, implode(' ', array_keys($target->notification_targets)));

      $target->addDataForTemplate(NotificationTargetStockThreshold::EVENT_LOW, ['stock_rows' => StockThreshold::situation(true)]);

      $this->assertSame('1', $target->data['##stock.count##']);
      $this->assertSame(['0', '1'], [$target->data['lows'][0]['##low.quantity##'], $target->data['lows'][0]['##low.threshold##']]);
   }

   public function testUninstallRemovesTheNotificationAndInstallCreatesItOnce(): void {
      $count = static fn (): array => array_map(
         static fn (string $table): int => countElementsInTable($table, ['itemtype' => StockThreshold::class]),
         ['glpi_notifications', 'glpi_notificationtemplates']
      );
      $this->assertSame([1, 1], $count());
      NotificationTargetStockThreshold::uninstall();
      $this->assertSame([0, 0], $count());
      NotificationTargetStockThreshold::uninstall();
      NotificationTargetStockThreshold::install();
      NotificationTargetStockThreshold::install();
      $this->assertSame([1, 1], $count());
   }

   public function testTheMenuEntryAndTheFiltersOnlyAcceptKnownValues(): void {
      $this->assertSame(StockOverview::PAGE, StockOverview::getMenuContent()['page']);
      $this->assertSame(
         ['by' => 'location', 'models' => false, 'itemtype' => ''],
         StockOverview::filters(['by' => 'x', 'itemtype' => ['Peripheral']])
      );
      $this->assertSame('', StockOverview::filters(['itemtype' => 'User'])['itemtype']);
      $this->assertNull(StockOverview::items(['list' => 'inconnu', 'itemtype' => Peripheral::class], 0, 10));
      foreach (['stockAvailable', 'stockAssigned', 'stockLoaned', 'stockOverdue', 'stockLow'] as $card) {
         $data = CardProvider::$card();
         $this->assertStringEndsWith(StockOverview::PAGE, $data['url']);
         $this->assertNotSame('', $data['label'] . $data['icon']);
      }
   }
}
