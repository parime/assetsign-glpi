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

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ReservedLoan;
use Reservation;
use ReservationItem;

/**
 * Issue #373 : fiche de prêt depuis une réservation de GLPI. La réservation n'est jamais modifiée,
 * elle donne une seule fiche, et la restitution est seulement proposée.
 */
final class ReservedLoanTest extends AssetsignTestCase
{
   private int $entity;
   private int $borrower;
   private \Computer $computer;
   private int $reservable;
   private array $savedSession;

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiactiveprofile']['reservation'] = ALLSTANDARDRIGHT | ReservationItem::RESERVEANITEM;
      $this->entity = $this->createTestEntity(0, 'PHPUnit Prets reserves');
      $this->settings();
      $this->borrower = $this->createTestUser('Rita', 'Reservation', ['entities_id' => $this->entity]);
      $this->computer = $this->createTestComputer($this->entity, 'PHPUNIT-373');
      $this->reservable = $this->reservable($this->computer);
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function settings(array $settings = []): void {
      Config::upsertForEntity($this->entity, $settings + [
         'enable_reserved_loans' => 1, 'reserved_loan_return_days' => 2, 'sign_on_assignment' => 1, 'sign_on_return' => 1,
         'managed_itemtypes' => ['Computer'],
      ]);
   }

   private function reservable(\Computer $computer): int {
      return (int) (new ReservationItem())->add([
         'itemtype' => 'Computer', 'items_id' => $computer->getID(), 'entities_id' => $this->entity, 'is_active' => 1,
      ]);
   }

   private function reservation(string $begin = '-1 hour', string $end = '+5 days', array $extra = []): Reservation {
      $reservation = new Reservation();
      $id = (int) $reservation->add($extra + [
         'reservationitems_id' => $this->reservable,
         'begin'               => date('Y-m-d H:i:s', strtotime($begin)),
         'end'                 => date('Y-m-d H:i:s', strtotime($end)),
         'users_id'            => $this->borrower,
         'comment'             => '',
         '_disablenotif'       => true,
      ]);
      $this->assertTrue($reservation->getFromDB($id));
      return $reservation;
   }

   private function countSheets(): int {
      return countElementsInTable(Assetsign::getTable(), ['itemtype' => 'Computer', 'items_id' => $this->computer->getID()]);
   }

   private function sign(Assetsign $sheet, ?string $until = null): Assetsign {
      global $DB;
      $values = ['status' => Assetsign::STATUS_SIGNED] + ($until !== null ? ['loan_until' => $until] : []);
      $DB->update(Assetsign::getTable(), $values, ['id' => $sheet->getID()]);
      $sheet->getFromDB($sheet->getID());
      return $sheet;
   }

   private function assertRefused(int $reservationsId): void {
      $before = $this->countSheets();
      try {
         ReservedLoan::prepare($reservationsId);
      } catch (\RuntimeException $e) {
         $this->assertNotSame('', $e->getMessage());
         $this->assertSame($before, $this->countSheets());
         return;
      }
      $this->fail('fiche créée');
   }

   private function render(callable $display): string {
      ob_start();
      $display();
      return (string) ob_get_clean();
   }

   /** @return list<int> */
   private function pickupIds(): array {
      return array_column(ReservedLoan::getPickups(), 'reservations_id');
   }

   public function testTheFeatureIsOffByDefault(): void {
      global $DB;
      $this->assertSame('0', (string) $DB->listFields(Config::getTable(), false)['enable_reserved_loans']['Default']);
      $this->settings(['enable_reserved_loans' => 0]);
      $reservation = $this->reservation();

      $this->assertNotContains($reservation->getID(), $this->pickupIds());
      $this->assertSame('', $this->render(static fn () => ReservedLoan::showOnReservation($reservation)));
      $this->assertRefused($reservation->getID());
   }

   public function testThePickupCreatesOnePrefilledLoanSheet(): void {
      $reservation = $this->reservation();
      $before = $reservation->fields;
      $this->assertContains($reservation->getID(), $this->pickupIds());

      $sheet = ReservedLoan::prepare($reservation->getID());

      $this->assertSame(Assetsign::STATUS_DRAFT, (int) $sheet->fields['status']);
      $this->assertSame(Assetsign::TYPE_HANDOVER, (int) $sheet->fields['type']);
      $this->assertSame($this->borrower, (int) $sheet->fields['users_id']);
      $this->assertSame($this->computer->getID(), (int) $sheet->fields['items_id']);
      $this->assertSame(ReservedLoan::returnDate($reservation), $sheet->fields['loan_until']);
      $this->computer->getFromDB($this->computer->getID());
      $this->assertSame($this->borrower, (int) $this->computer->fields['users_id']);

      $this->assertRefused($reservation->getID());
      $this->assertSame(1, $this->countSheets());
      $this->assertNotContains($reservation->getID(), $this->pickupIds());
      $reservation->getFromDB($reservation->getID());
      $this->assertSame($before, $reservation->fields, 'la réservation de GLPI n\'est jamais modifiée');
   }

   public function testAnEndAtMidnightMeansTheDayBefore(): void {
      $reservation = new Reservation();
      $reservation->fields = ['end' => '2030-03-11 00:00:00'];
      $this->assertSame('2030-03-10', ReservedLoan::returnDate($reservation));
      $reservation->fields = ['end' => '2030-03-11 09:00:00'];
      $this->assertSame('2030-03-11', ReservedLoan::returnDate($reservation));
   }

   public function testACancelledSheetFreesTheReservation(): void {
      $reservation = $this->reservation();
      $first = ReservedLoan::prepare($reservation->getID());
      $first->cancelRequest();

      $this->assertNull(ReservedLoan::getSheet($reservation->getID()));
      $this->assertContains($reservation->getID(), $this->pickupIds());
      $second = ReservedLoan::prepare($reservation->getID());

      $this->assertNotSame($first->getID(), $second->getID());
      $this->assertSame($second->getID(), ReservedLoan::getSheet($reservation->getID())?->getID());
      $this->assertNull(ReservedLoan::getOrigin($first));
   }

   public function testAnExtendedReservationIsShownAndTakenOverOnlyOnRequest(): void {
      global $DB;
      $reservation = $this->reservation();
      $sheet = $this->sign(ReservedLoan::prepare($reservation->getID()));
      $until = $sheet->fields['loan_until'];
      $this->assertSame([], ReservedLoan::getOrigin($sheet)['differences'] ?? null);

      $DB->update(Reservation::getTable(), ['end' => date('Y-m-d 12:00:00', strtotime('+9 days'))], ['id' => $reservation->getID()]);
      $origin = ReservedLoan::getOrigin($sheet);
      $this->assertSame(['date'], $origin['differences'] ?? null);
      $this->assertTrue($origin['can_align']);
      $sheet->getFromDB($sheet->getID());
      $this->assertSame($until, $sheet->fields['loan_until']);

      ReservedLoan::alignReturnDate($sheet);
      $this->assertSame(date('Y-m-d', strtotime('+9 days')), $sheet->fields['loan_until']);
      $this->expectException(\RuntimeException::class);
      ReservedLoan::alignReturnDate($sheet);
   }

   public function testADeletedReservationKeepsTheLoan(): void {
      $reservation = $this->reservation();
      $sheet = $this->sign(ReservedLoan::prepare($reservation->getID()));
      $reservation->delete(['id' => $reservation->getID(), '_disablenotif' => true], true);

      $origin = ReservedLoan::getOrigin($sheet);
      $this->assertSame('deleted', $origin['state'] ?? null);
      $this->assertFalse($origin['can_align']);
      $this->assertContains($sheet->getID(), array_column(ReservedLoan::getLoans(), 'id'));
      $this->assertStringContainsString('data-loan-difference="deleted"', $this->render(static fn () => ReservedLoan::showList()));
   }

   public function testAnotherBorrowerOrAssetIsReportedWithoutTakingTheDate(): void {
      global $DB;
      $reservation = $this->reservation();
      $sheet = ReservedLoan::prepare($reservation->getID());
      $other = $this->reservable($this->createTestComputer($this->entity, 'PHPUNIT-373-B'));
      $DB->update(Reservation::getTable(), [
         'users_id' => $this->createTestUser('Autre', 'Personne'), 'reservationitems_id' => $other,
         'end' => date('Y-m-d 12:00:00', strtotime('+9 days')),
      ], ['id' => $reservation->getID()]);

      $origin = ReservedLoan::getOrigin($sheet);
      $this->assertSame(['borrower', 'item', 'date'], $origin['differences'] ?? null);
      $this->assertFalse($origin['can_align']);
      $sheet->getFromDB($sheet->getID());
      $this->assertSame($this->borrower, (int) $sheet->fields['users_id']);
   }

   public function testAnAssetHeldByAnotherPersonIsRefused(): void {
      global $DB;
      $reservation = $this->reservation();
      $holder = $this->createTestUser('Autre', 'Detenteur');
      $DB->update('glpi_computers', ['users_id' => $holder], ['id' => $this->computer->getID()]);

      $this->assertRefused($reservation->getID());
      $this->computer->getFromDB($this->computer->getID());
      $this->assertSame($holder, (int) $this->computer->fields['users_id']);
   }

   public function testAFinishedReservationOrAnInactiveBorrowerIsRefused(): void {
      global $DB;
      $this->assertRefused($this->reservation('-3 days', '-1 day')->getID());
      $current = $this->reservation();
      $DB->update('glpi_users', ['is_active' => 0], ['id' => $this->borrower]);
      $this->assertRefused($current->getID());
      $this->assertRefused(0);
   }

   public function testAnAssetAlreadyOnLoanIsExtendedNotLentTwice(): void {
      $this->sign(ReservedLoan::prepare($this->reservation('-1 hour', '+1 day')->getID()));
      $this->assertRefused($this->reservation('+2 days', '+4 days')->getID());
   }

   public function testNativeRightsAreRequired(): void {
      $reservation = $this->reservation();
      $_SESSION['glpiactiveprofile']['computer'] = READ;
      $this->assertRefused($reservation->getID());
      $_SESSION['glpiactiveprofile']['computer'] = 0;
      $this->assertRefused($reservation->getID());
      $this->assertNotContains($reservation->getID(), $this->pickupIds());
      $_SESSION['glpiactiveprofile']['computer'] = ALLSTANDARDRIGHT;
      $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = READ;
      $this->assertRefused($reservation->getID());
      $this->assertSame('', $this->render(static fn () => ReservedLoan::showOnReservation($reservation)));
   }

   public function testAReservationOfAnotherEntityIsOutOfReach(): void {
      $reservation = $this->reservation();
      $_SESSION['glpiactiveentities'] = [$this->createTestEntity(0, 'PHPUnit Prets ailleurs')];
      $_SESSION['glpiactiveentities_string'] = "'" . $_SESSION['glpiactiveentities'][0] . "'";

      $this->assertNotContains($reservation->getID(), $this->pickupIds());
      $this->assertRefused($reservation->getID());
   }

   public function testDetailsOfAReservationThatCannotBeReadAreHidden(): void {
      $sheet = ReservedLoan::prepare($this->reservation()->getID());
      $_SESSION['glpiactiveprofile']['reservation'] = 0;

      $origin = ReservedLoan::getOrigin($sheet);
      $this->assertSame('hidden', $origin['state'] ?? null);
      $this->assertNull($origin['end']);
   }

   public function testTheReturnIsOfferedAtTheDueDateAndNeverCreated(): void {
      global $DB;
      $sheet = $this->sign(ReservedLoan::prepare($this->reservation()->getID()), date('Y-m-d', strtotime('+3 days')));
      $this->assertNull(ReservedLoan::returnProposal($sheet), 'échéance au-delà du délai réglé');

      $this->sign($sheet, date('Y-m-d', strtotime('-1 day')));
      $proposal = ReservedLoan::returnProposal($sheet);
      $this->assertSame($this->computer->getID(), $proposal['items_id'] ?? null);
      $this->assertSame('', $proposal['reason']);
      $row = array_column(ReservedLoan::getLoans(), null, 'id')[$sheet->getID()];
      $this->assertTrue($row['overdue']);
      $this->assertSame(1, $this->countSheets(), 'rien n\'est créé tout seul');
      $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);

      $this->settings(['sign_on_return' => 0]);
      $this->assertNotSame('', ReservedLoan::returnProposal($sheet)['reason'] ?? '');

      $DB->update('glpi_computers', ['users_id' => 0], ['id' => $this->computer->getID()]);
      $this->assertNull(ReservedLoan::returnProposal($sheet), 'matériel déjà rendu');
      $this->assertNotContains($sheet->getID(), array_column(ReservedLoan::getLoans(), 'id'));
   }

   public function testTheScreensShowPickupsLoansAndReturns(): void {
      $reservation = $this->reservation();
      $id = $reservation->getID();
      $link = 'loan.form.php?reservations_id=' . $id;
      $this->assertStringContainsString($link, $this->render(static fn () => ReservedLoan::showOnReservation($reservation)));
      $this->assertStringContainsString($link, $this->render(static fn () => ReservedLoan::showList()));
      $item = ReservedLoan::getItem($reservation);
      $this->assertNotNull($item);
      $form = $this->render(static fn () => ReservedLoan::showPickup($reservation, $item));
      $this->assertStringContainsString('name="prepare_and_send"', $form);
      $this->assertStringContainsString('data-loan-return-date="' . ReservedLoan::returnDate($reservation) . '"', $form);

      $sheet = $this->sign(ReservedLoan::prepare($id), date('Y-m-d', strtotime('-1 day')));
      $list = $this->render(static fn () => ReservedLoan::showList());
      $this->assertStringContainsString('data-loan-sheet="' . $sheet->getID() . '"', $list);
      $this->assertStringContainsString('data-loan-return="available"', $list);
      $this->assertStringContainsString('data-loan-difference="date"', $list);
      $this->assertStringContainsString('id="assetsign-loan-panel"', $this->render(static fn () => ReservedLoan::showPanel()));
      $this->assertStringNotContainsString('name="prepare_and_send"', $this->render(static fn () => ReservedLoan::showPickup($reservation, $item)));
      $this->assertStringNotContainsString($link, $this->render(static fn () => ReservedLoan::showOnReservation($reservation)));
      $this->assertStringContainsString('id="assetsign-loan-origin"', $this->render(static fn () => $sheet->showForm($sheet->getID())));
   }
}
