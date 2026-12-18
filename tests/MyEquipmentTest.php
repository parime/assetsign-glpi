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
use GlpiPlugin\Assetsign\MyEquipment;
use Item_Ticket;
use Ticket;

/**
 * Issue #194 : « Mon matériel » dans le portail self-service : matériel affecté, feuilles signées,
 * signalement d'un problème par ticket (sans modifier le matériel).
 */
final class MyEquipmentTest extends AssetsignTestCase
{
   private int $entityId;

   private int $usersId;

   protected function setUp(): void {
       parent::setUp();
       global $DB;
       $this->entityId = $this->createTestEntity(0, 'PHPUnit Mon materiel ' . random_int(1, mt_getrandmax()));
       $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $this->entityId]);
       $this->usersId = $this->createTestUser('Lea', 'Detentrice', ['entities_id' => $this->entityId]);
   }

   private function assignedComputer(int $usersId, string $name): \Computer {
       global $DB;
       $computer = $this->createTestComputer($this->entityId, $name);
       $DB->update('glpi_computers', ['users_id' => $usersId, 'serial' => 'SN-' . $name], ['id' => $computer->getID()]);
       $computer->getFromDB($computer->getID());
       return $computer;
   }

   /** Feuille signée avec un document GLPI (ligne directe, sans générer de PDF). */
   private function signedSheet(\Computer $computer, int $usersId, int $status = Assetsign::STATUS_SIGNED): Assetsign {
       global $DB;
       $DB->insert('glpi_documents', ['name' => 'PHPUnit signe', 'filename' => 'signe.pdf', 'filepath' => 'PDF/xx/signe.pdf', 'entities_id' => $this->entityId]);
       $documentsId = (int) $DB->insertId();
       $sheet = new Assetsign();
       $id = (int) $sheet->add([
           'entities_id' => $this->entityId, 'itemtype' => 'Computer', 'items_id' => $computer->getID(),
           'users_id' => $usersId, 'type' => Assetsign::TYPE_HANDOVER, 'status' => $status,
       ]);
       $DB->update(Assetsign::getTable(), ['document_id_signed' => $documentsId, 'date_signed' => date('Y-m-d H:i:s')], ['id' => $id]);
       $sheet->getFromDB($id);
       return $sheet;
   }

   public function testListsMyEquipmentWithMySignedDocumentsOnly(): void {
       $mine = $this->assignedComputer($this->usersId, 'PHPUNIT-MIEN');
       $sheet = $this->signedSheet($mine, $this->usersId);
       $other = $this->createTestUser('Max', 'Autre', ['entities_id' => $this->entityId]);
       $this->assignedComputer($other, 'PHPUNIT-PAS-A-MOI');

       $rows = array_column(MyEquipment::forUser($this->usersId), null, 'name');

       $this->assertArrayHasKey('PHPUNIT-MIEN', $rows);
       $this->assertArrayNotHasKey('PHPUNIT-PAS-A-MOI', $rows);
       $this->assertSame([$sheet->getID()], array_column($rows['PHPUNIT-MIEN']['documents'], 'id'));
   }

   public function testAnItemHandedWithAnotherShowsThatSignedSheet(): void {
       $pc = $this->assignedComputer($this->usersId, 'PHPUNIT-PC');
       $monitor = $this->assignedComputer($this->usersId, 'PHPUNIT-ECRAN');
       $sheet = $this->signedSheet($pc, $this->usersId);
       global $DB;
       $DB->insert(AssetsignItem::getTable(), ['plugin_assetsign_assetsigns_id' => $sheet->getID(), 'itemtype' => 'Computer', 'items_id' => $monitor->getID()]);

       $rows = array_column(MyEquipment::forUser($this->usersId), null, 'name');

       $this->assertSame([$sheet->getID()], array_column($rows['PHPUNIT-ECRAN']['documents'], 'id'));
   }

   public function testTheSignedPdfIsOnlyServedToItsSigner(): void {
       $computer = $this->assignedComputer($this->usersId, 'PHPUNIT-PDF');
       $sheet = $this->signedSheet($computer, $this->usersId);
       $pending = $this->signedSheet($computer, $this->usersId, Assetsign::STATUS_SENT);

       $this->assertNotNull(MyEquipment::signedDocumentFor($sheet->getID(), $this->usersId));
       $this->assertNull(MyEquipment::signedDocumentFor($sheet->getID(), $this->createTestUser('Eve', 'Curieuse')));
       $this->assertNull(MyEquipment::signedDocumentFor($pending->getID(), $this->usersId), 'pas encore signée');
   }

   public function testReportingAProblemOpensATicketLinkedToTheItemWithoutChangingIt(): void {
       $computer = $this->assignedComputer($this->usersId, 'PHPUNIT-PANNE');

       $ticketsId = MyEquipment::reportProblem($this->usersId, 'Computer:' . $computer->getID(), MyEquipment::PROBLEM_BREAKDOWN, "L'écran reste noir.");

       $ticket = new Ticket();
       $this->assertTrue($ticket->getFromDB($ticketsId));
       $this->assertSame(Ticket::INCIDENT_TYPE, (int) $ticket->fields['type']);
       $this->assertStringContainsString('PHPUNIT-PANNE', $ticket->fields['name']);
       $this->assertStringContainsString('reste noir', html_entity_decode((string) $ticket->fields['content'], ENT_QUOTES));
       $this->assertSame(1, countElementsInTable(Item_Ticket::getTable(), ['tickets_id' => $ticketsId, 'itemtype' => 'Computer', 'items_id' => $computer->getID()]));
       $requesters = (new \Ticket_User())->find(['tickets_id' => $ticketsId, 'type' => \CommonITILActor::REQUESTER]);
       $this->assertSame([$this->usersId], array_map('intval', array_column(iterator_to_array($requesters, false), 'users_id')));
       $computer->getFromDB($computer->getID());
       $this->assertSame($this->usersId, (int) $computer->fields['users_id'], 'le matériel n\'est pas modifié');
   }

   public function testReportingIsRefusedForAnItemThatIsNotMine(): void {
       $other = $this->assignedComputer($this->createTestUser('Zoe', 'Autre', ['entities_id' => $this->entityId]), 'PHPUNIT-AUTRUI');

       $this->expectException(\RuntimeException::class);
       MyEquipment::reportProblem($this->usersId, 'Computer:' . $other->getID(), MyEquipment::PROBLEM_THEFT, '');
   }

   public function testReportingNeedsAProblemType(): void {
       $computer = $this->assignedComputer($this->usersId, 'PHPUNIT-SANS-TYPE');

       $this->expectException(\RuntimeException::class);
       MyEquipment::reportProblem($this->usersId, 'Computer:' . $computer->getID(), 'autre', '');
   }

   /**
    * Issue #456 : signalement fait depuis l'entité active $activeEntity, entité des tickets réglée à
    * $reportEntity dans la configuration de l'entité de test.
    */
   private function reportFrom(int $activeEntity, int $reportEntity, \Computer $computer): Ticket {
       global $DB;
       $DB->update('glpi_plugin_assetsign_configs', ['report_ticket_entity' => $reportEntity], ['entities_id' => $this->entityId]);
       $previous = $_SESSION['glpiactive_entity'] ?? null;
       $_SESSION['glpiactive_entity'] = $activeEntity;
       try {
           $ticketsId = MyEquipment::reportProblem($this->usersId, 'Computer:' . $computer->getID(), MyEquipment::PROBLEM_THEFT, '');
       } finally {
           if ($previous === null) {
               unset($_SESSION['glpiactive_entity']);
           } else {
               $_SESSION['glpiactive_entity'] = $previous;
           }
       }
       $ticket = new Ticket();
       $this->assertTrue($ticket->getFromDB($ticketsId));
       return $ticket;
   }

   /** @return list<int> demandeurs du ticket */
   private static function requesters(int $ticketsId): array {
       $rows = (new \Ticket_User())->find(['tickets_id' => $ticketsId, 'type' => \CommonITILActor::REQUESTER]);
       return array_map('intval', array_column(iterator_to_array($rows, false), 'users_id'));
   }

   public function testWithoutReportEntityTheTicketStaysInTheDeclarantActiveEntity(): void {
       $computer = $this->assignedComputer($this->usersId, 'PHPUNIT-VOL-ACTIVE');

       $ticket = $this->reportFrom($this->entityId, \GlpiPlugin\Assetsign\Config::REPORT_TICKET_ENTITY_ACTIVE, $computer);

       $this->assertSame($this->entityId, (int) $ticket->fields['entities_id']);
   }

   public function testAConfiguredReportEntityReceivesTheTicketAndTheItemKeepsItsEntity(): void {
       global $DB;
       $targetId = $this->createTestEntity(0, 'PHPUnit Mon materiel TI ' . random_int(1, mt_getrandmax()));
       $DB->insert('glpi_profiles_users', ['users_id' => $this->usersId, 'profiles_id' => 1, 'entities_id' => $targetId, 'is_recursive' => 0]);
       $computer = $this->assignedComputer($this->usersId, 'PHPUNIT-VOL-TI');

       $ticket = $this->reportFrom($this->entityId, $targetId, $computer);

       $this->assertSame($targetId, (int) $ticket->fields['entities_id']);
       $this->assertSame([$this->usersId], self::requesters($ticket->getID()));
       $this->assertStringNotContainsString('Detentrice', html_entity_decode((string) $ticket->fields['content'], ENT_QUOTES), 'demandeur connu : pas de nom dans la description');
       $this->assertSame(1, countElementsInTable(Item_Ticket::getTable(), ['tickets_id' => $ticket->getID(), 'itemtype' => 'Computer', 'items_id' => $computer->getID()]));
       $computer->getFromDB($computer->getID());
       $this->assertSame($this->entityId, (int) $computer->fields['entities_id'], 'le matériel ne change pas d\'entité');
   }

   public function testADeclarantWithoutProfileOnTheReportEntityGainsNoRightAndIsNamedInTheTicket(): void {
       global $DB;
       $targetId = $this->createTestEntity(0, 'PHPUnit Mon materiel TI sans profil ' . random_int(1, mt_getrandmax()));
       // Indépendant du profil par défaut de l'instance : le déclarant n'a aucun profil sur l'entité.
       $DB->delete('glpi_profiles_users', ['users_id' => $this->usersId]);
       $computer = $this->assignedComputer($this->usersId, 'PHPUNIT-VOL-SANS-PROFIL');

       $ticket = $this->reportFrom($this->entityId, $targetId, $computer);

       $this->assertSame($targetId, (int) $ticket->fields['entities_id']);
       $this->assertSame([], self::requesters($ticket->getID()), 'règle de GLPI : pas de demandeur sans profil sur l\'entité');
       $this->assertSame(0, countElementsInTable('glpi_profiles_users', ['users_id' => $this->usersId, 'entities_id' => $targetId]), 'aucun droit ajouté');
       $this->assertStringContainsString('Detentrice', html_entity_decode((string) $ticket->fields['content'], ENT_QUOTES));
   }

   public function testADeletedReportEntityFallsBackToTheActiveEntity(): void {
       $computer = $this->assignedComputer($this->usersId, 'PHPUNIT-VOL-SUPPRIMEE');

       $ticket = $this->reportFrom($this->entityId, 987654321, $computer);

       $this->assertSame($this->entityId, (int) $ticket->fields['entities_id']);
   }
}
