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
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\BulkTransfer;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\InterventionReport;
use GlpiPlugin\Assetsign\Maintenance;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Recovery;
use GlpiPlugin\Assetsign\RecoveryLogic;
use GlpiPlugin\Assetsign\Replacement;
use GlpiPlugin\Assetsign\Transfer;

/** Affichage des éléments liés (matériels, personnes) aligné sur les droits de GLPI. */
final class LinkedItemsDisplayTest extends AssetsignTestCase
{
   /** @var array<string, mixed> */
   private array $profile = [];

   private int $entity = 0;

   private ?int $login = null;

   protected function setUp(): void {
       parent::setUp();
       $this->profile = $_SESSION['glpiactiveprofile'];
       $this->login = $_SESSION['glpiID'] ?? null;
       $this->entity = $this->createTestEntity(0, 'PHPUnit Elements lies');
       Config::upsertForEntity($this->entity, ['managed_itemtypes' => json_encode(['Computer', 'Monitor'])]);
   }

   protected function tearDown(): void {
       $_SESSION['glpiactiveprofile'] = $this->profile;
      if ($this->login === null) {
          unset($_SESSION['glpiID']);
      } else {
          $_SESSION['glpiID'] = $this->login;
      }
       parent::tearDown();
   }

   public function testPersonLinkFollowsTheUserRight(): void {
       global $DB;

       $usersId = $this->createTestUser('Fictif', 'ElementLie');
       $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $this->entity, 'is_recursive' => 0]);
       $person = ['users_id' => $usersId, 'departure_id' => 0, 'state' => RecoveryLogic::STATE_DISABLED];

       $this->assertSame(\User::getFormURLWithID($usersId), Recovery::forDisplay([$person])[0]['user_url']);

       $_SESSION['glpiactiveprofile']['user'] = 0;
       $this->assertNull(Recovery::forDisplay([$person])[0]['user_url']);
   }

   public function testItemSummaryLinkFollowsTheItemRight(): void {
       $computer = $this->createTestComputer($this->entity, 'PHPUNIT-LIE-RESUME');

       $this->assertSame($computer->getLinkURL(), Assetsign::itemSummary($computer)['url']);
       $this->assertSame('', Assetsign::itemSummary(new \Computer())['url'], 'matériel jamais enregistré');

       $_SESSION['glpiactiveprofile']['computer'] = 0;
       $this->assertSame('', Assetsign::itemSummary($computer)['url']);
   }

   public function testReplacedItemLinkFollowsTheItemRight(): void {
       global $DB;

       $holder = $this->createTestUser('Fictif', 'RemplacementLie');
       $old = $this->createTestComputer($this->entity, 'PHPUNIT-LIE-ANCIEN');
       $new = $this->createTestComputer($this->entity, 'PHPUNIT-LIE-NOUVEAU');
       $DB->update('glpi_computers', ['users_id' => $holder], ['id' => $old->getID()]);
       $old->getFromDB($old->getID());
       $sheet = Replacement::create($old, $new, ['reason' => Replacement::REASON_FAILURE]);

       $this->assertSame($old->getLinkURL(), Replacement::getSummary($sheet)['url'] ?? null);

       $_SESSION['glpiactiveprofile']['computer'] = 0;
       $this->assertSame('', Replacement::getSummary($sheet)['url'] ?? null);
   }

   public function testItemIsAddedToASheetWithItsReadRight(): void {
       $computer = $this->createTestComputer($this->entity, 'PHPUNIT-LIE-FICHE');
       $monitorsId = (int) (new \Monitor())->add(['name' => 'PHPUNIT-LIE-ECRAN', 'entities_id' => $this->entity]);
       $sheetsId = (int) (new Assetsign())->add([
           'entities_id' => $this->entity, 'itemtype' => 'Computer', 'items_id' => $computer->getID(),
           'users_id' => $this->createTestUser('Fictif', 'FicheLiee'), 'type' => Assetsign::TYPE_HANDOVER,
           'status' => Assetsign::STATUS_DRAFT,
       ]);
       $sheet = new Assetsign();
       $this->assertTrue($sheet->getFromDB($sheetsId));

       $_SESSION['glpiactiveprofile']['monitor'] = 0;
       $this->assertNotNull($sheet->addInventoriedItem('Monitor', $monitorsId));
       $this->assertCount(0, AssetsignItem::getForAssetsign($sheetsId));

       $_SESSION['glpiactiveprofile']['monitor'] = $this->profile['monitor'];
       $this->assertNull($sheet->addInventoriedItem('Monitor', $monitorsId));
       $this->assertCount(1, AssetsignItem::getForAssetsign($sheetsId));
   }

   public function testTicketTabListsReadableItems(): void {
       $computer = $this->createTestComputer($this->entity, 'PHPUNIT-LIE-TICKET');
       $ticket = new \Ticket();
       $ticketsId = (int) $ticket->add(['name' => 'PHPUnit lié', 'content' => 'Fictif', 'entities_id' => $this->entity]);
       (new \Item_Ticket())->add(['tickets_id' => $ticketsId, 'itemtype' => 'Computer', 'items_id' => $computer->getID()]);
       $ticket->getFromDB($ticketsId);

       $this->assertStringContainsString('PHPUNIT-LIE-TICKET', $this->ticketTab($ticket));

       $_SESSION['glpiactiveprofile']['computer'] = 0;
       $html = $this->ticketTab($ticket);
       $this->assertStringNotContainsString('PHPUNIT-LIE-TICKET', $html);
       $this->assertStringNotContainsString(\Computer::getFormURLWithID($computer->getID()), $html);
   }

   public function testItemActionsFollowTheItemUpdateRight(): void {
       $holder = $this->createTestUser('Fictif', 'ActionLiee');
       $held = $this->createTestComputer($this->entity, 'PHPUNIT-LIE-ACTION');
       $held->fields['users_id'] = $holder;
       $free = $this->createTestComputer($this->entity, 'PHPUNIT-LIE-LIBRE');
       $config = Config::getForEntity($this->entity);
       $config->fields['sign_on_reassignment'] = 1;

       $this->assertSame('', Transfer::unavailableReason($held, $config));
       $this->assertSame('', Replacement::unavailableReason($held));
       $this->assertSame('', Replacement::newItemProblem($held, $free));
       $this->assertNotSame(BulkTransfer::REASON_NO_RIGHT, BulkTransfer::reasonFor($held, $holder));

       $_SESSION['glpiactiveprofile']['computer'] = READ;
       $this->assertNotSame('', Transfer::unavailableReason($held, $config));
       $this->assertNotSame('', Replacement::unavailableReason($held));
       $this->assertNotSame('', Replacement::newItemProblem($held, $free));
       $this->assertSame(BulkTransfer::REASON_NO_RIGHT, BulkTransfer::reasonFor($held, $holder));
       $this->assertNotSame('', array_column(Assetsign::actionCards($held)['cards'], null, 'action')['return']['reason']);
   }

   public function testTicketActionsFollowTheTicketUpdateRight(): void {
       global $DB;

       $requester = $this->createTestUser('Fictif', 'TicketLie');
       $_SESSION['glpiID'] = $requester;
       $ticket = new \Ticket();
       $ticketsId = (int) $ticket->add(['name' => 'PHPUnit lié', 'content' => 'Fictif', 'entities_id' => $this->entity]);
       $DB->insert('glpi_tickets_users', ['tickets_id' => $ticketsId, 'users_id' => $requester, 'type' => \CommonITILActor::REQUESTER]);
       $ticket = new \Ticket();
       $ticket->getFromDB($ticketsId);
       $_SESSION['glpiactiveprofile']['interface'] = 'central';
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] = READ | CREATE;
       $_SESSION['glpiactiveprofile']['followup'] = 0;

       $this->assertTrue(InterventionReport::canCreateFor($ticket));
       $this->assertStringContainsString('ticket_handover.php', $this->handoverTab($ticket));

       $_SESSION['glpiactiveprofile']['ticket'] = \Ticket::READMY;
       $this->assertFalse(InterventionReport::canCreateFor($ticket));
       $this->assertStringNotContainsString('ticket_handover.php', $this->handoverTab($ticket));
   }

   private function handoverTab(\Ticket $ticket): string {
       ob_start();
      try {
          Assetsign::showForTicket($ticket);
      } finally {
          $html = (string) ob_get_clean();
      }
       return $html;
   }

   private function ticketTab(\Ticket $ticket): string {
       ob_start();
      try {
          Maintenance::showForTicket($ticket);
      } finally {
          $html = (string) ob_get_clean();
      }
       return $html;
   }
}
