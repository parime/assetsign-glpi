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
use GlpiPlugin\Assetsign\Loan;
use GlpiPlugin\Assetsign\TicketEntity;
use Ticket;

/**
 * Issue #456 : un seul réglage d'entité pour tous les tickets créés par le plugin ; les personnes
 * que GLPI n'ajoute pas au ticket (sans profil sur son entité) sont nommées dans la description.
 */
final class TicketEntityTest extends AssetsignTestCase
{
   private function entityTargeting(string $name, int $target): int {
       global $DB;
       $entityId = $this->createTestEntity(0, 'PHPUnit Entite tickets ' . $name . ' ' . random_int(1, mt_getrandmax()));
       $DB->insert(Config::getTable(), ['entities_id' => $entityId, 'report_ticket_entity' => $target, 'loan_overdue_ticket' => 1]);
       return $entityId;
   }

   private function grantProfile(int $usersId, int $entityId): void {
       global $DB;
       $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId, 'is_recursive' => 0]);
   }

   public function testWithoutSettingTheTicketStaysInItsOriginEntity(): void {
       $entityId = $this->entityTargeting('origine', Config::REPORT_TICKET_ENTITY_ACTIVE);

       $this->assertSame($entityId, TicketEntity::resolve($entityId));
   }

   public function testAConfiguredEntityIsUsedAndADeletedOneFallsBackToTheOrigin(): void {
       $targetId = $this->createTestEntity(0, 'PHPUnit Entite tickets TI ' . random_int(1, mt_getrandmax()));
       $entityId = $this->entityTargeting('reglee', $targetId);
       $this->assertSame($targetId, TicketEntity::resolve($entityId));

       $orphanId = $this->entityTargeting('supprimee', 987654321);
       $this->assertSame($orphanId, TicketEntity::resolve($orphanId));
   }

   public function testOnlyPeopleWithoutProfileOnTheTicketEntityAreNamed(): void {
       $targetId = $this->createTestEntity(0, 'PHPUnit Entite tickets notes ' . random_int(1, mt_getrandmax()));
       $withProfile = $this->createTestUser('Agathe', 'Habilitee');
       $this->grantProfile($withProfile, $targetId);
       $without = $this->createTestUser('Basile', 'Sansprofil');
       $technician = $this->createTestUser('Cyril', 'Technicienfictif');

       $notes = TicketEntity::missingActorNotes($targetId, [
           TicketEntity::ROLE_REQUESTER  => $withProfile,
           TicketEntity::ROLE_CONCERNED  => $without,
           TicketEntity::ROLE_TECHNICIAN => $technician,
       ]);

       $this->assertCount(2, $notes);
       $this->assertStringContainsString('Sansprofil', $notes[0]);
       $this->assertStringContainsString('Technicienfictif', $notes[1]);
       $this->assertSame([], TicketEntity::missingActorNotes($targetId, [TicketEntity::ROLE_REQUESTER => 0]), 'aucune personne : rien à écrire');
   }

   /** Un des points de création : le ticket de prêt en retard suit le réglage, la feuille non. */
   public function testAnOverdueLoanTicketGoesToTheConfiguredEntityAndNamesTheTechnician(): void {
       global $DB;
       $targetId = $this->createTestEntity(0, 'PHPUnit Entite tickets pret TI ' . random_int(1, mt_getrandmax()));
       $entityId = $this->entityTargeting('pret', $targetId);
       $borrower = $this->createTestUser('Paule', 'Emprunteuse', ['entities_id' => $entityId]);
       $technician = $this->createTestUser('Tom', 'Technicienpret', ['entities_id' => $entityId]);
       $DB->delete('glpi_profiles_users', ['users_id' => [$borrower, $technician]]);
       $computer = $this->createTestComputer($entityId, 'PHPUnit PC pret entite ' . random_int(1, mt_getrandmax()));
       $DB->update('glpi_computers', ['users_id' => $borrower], ['id' => $computer->getID()]);
       $sheet = new Assetsign();
       $sheetId = (int) $sheet->add([
           'entities_id' => $entityId, 'itemtype' => 'Computer', 'items_id' => $computer->getID(),
           'users_id' => $borrower, 'users_id_tech' => $technician, 'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_SIGNED,
       ]);
       $DB->update(Assetsign::getTable(), ['loan_until' => date('Y-m-d', strtotime('-3 days'))], ['id' => $sheetId]);

       Loan::runOverdueTickets();

       $sheet->getFromDB($sheetId);
       $ticket = new Ticket();
       $this->assertTrue($ticket->getFromDB((int) $sheet->fields['loan_tickets_id']));
       $this->assertSame($targetId, (int) $ticket->fields['entities_id']);
       $this->assertSame($entityId, (int) $sheet->fields['entities_id'], 'la feuille ne change pas d\'entité');
       $this->assertSame(0, countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticket->getID()]), 'règle de GLPI : personne sans profil non ajoutée');
       $this->assertSame(0, countElementsInTable('glpi_profiles_users', ['users_id' => [$borrower, $technician], 'entities_id' => $targetId]), 'aucun droit ajouté');
       $content = html_entity_decode((string) $ticket->fields['content'], ENT_QUOTES);
       $this->assertStringContainsString('Technicienpret', $content);
       $this->assertStringContainsString('Emprunteuse', $content);
   }
}
