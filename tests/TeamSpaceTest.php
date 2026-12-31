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

use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\SignedDocuments;
use GlpiPlugin\Assetsign\TeamSpace;
use Ticket;

/**
 * Issue #569 : « Mon équipe ». Un responsable ne voit que ses subordonnés directs et actifs, dans ses
 * entités, si la fonction est activée ; même règle pour les PDF et la déclaration de départ. Aucune
 * assertion sur un texte traduit : la CI rend en anglais.
 */
final class TeamSpaceTest extends AssetsignTestCase
{
   private int $entityId;

   private int $managerId;

   private int $memberId;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       $this->entityId = $this->entity('Equipe');
       $this->managerId = $this->createTestUser('Rose', 'Responsable', ['entities_id' => $this->entityId]);
       $this->memberId = $this->person('Alix', $this->managerId);
       // Un responsable n'a aucun droit sur le plugin ni sur les objets de GLPI.
       foreach ([Assetsign::$rightname, 'user', 'document', 'computer', 'ticket'] as $right) {
           $_SESSION['glpiactiveprofile'][$right] = 0;
       }
       $_SESSION['glpiID'] = $this->managerId;
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

   private function entity(string $name, int $enabled = 1): int {
       global $DB;
       $id = $this->createTestEntity(0, 'PHPUnit ' . $name . ' ' . random_int(1, mt_getrandmax()));
       $DB->insert(Config::getTable(), ['entities_id' => $id, 'enable_team_space' => $enabled]);
       return $id;
   }

   /** @param array<string, mixed> $extra */
   private function person(string $firstname, int $supervisorId, array $extra = []): int {
       return $this->createTestUser($firstname, 'Equipier', $extra + ['entities_id' => $this->entityId, 'users_id_supervisor' => $supervisorId]);
   }

   /** La session ne voit plus l'entité $entityId. */
   private function hideEntity(int $entityId): void {
       $_SESSION['glpiactiveentities'] = array_filter($_SESSION['glpiactiveentities'], static fn ($id): bool => (int) $id !== $entityId);
       $_SESSION['glpiactiveentities_string'] = implode(',', $_SESSION['glpiactiveentities']);
   }

   private function computerFor(int $usersId, int $entityId): string {
       global $DB;
       $computer = $this->createTestComputer($entityId, 'PHPUNIT-EQUIPE-' . random_int(1, mt_getrandmax()));
       $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $computer->getID()]);
       return (string) $computer->fields['name'];
   }

   private function sheet(int $usersId, int $entityId, int $type = Assetsign::TYPE_HANDOVER, int $status = Assetsign::STATUS_SIGNED): int {
       global $DB;
       $DB->insert('glpi_documents', ['name' => 'fiche', 'filename' => 'fiche.pdf', 'filepath' => 'PDF/xx/fiche.pdf', 'entities_id' => $entityId]);
       $documentId = (int) $DB->insertId();
       $DB->insert(Assetsign::getTable(), [
           'entities_id' => $entityId, 'itemtype' => 'Computer', 'items_id' => $this->createTestComputer($entityId, 'PHPUNIT-FICHE')->getID(),
           'users_id' => $usersId, 'type' => $type, 'status' => $status, 'document_id_signed' => $documentId, 'date_signed' => '2026-03-01 10:00:00',
       ]);
       return (int) $DB->insertId();
   }

   /** @return list<int> */
   private function teamIds(): array {
       return array_column(TeamSpace::members($this->managerId), 'id');
   }

   private function assertDepartureRefused(int $usersId): void {
       try {
           TeamSpace::declareDeparture($this->managerId, $usersId, date('Y-m-d'));
           $this->fail('Départ accepté pour une personne hors de l\'équipe');
       } catch (NotFoundHttpException) {
           $this->assertNull(Departure::findOpenFor($usersId));
       }
   }

   /** Une personne hors de l'équipe n'est accessible par aucun chemin. */
   private function assertOutOfReach(int $usersId): void {
       $entityId = (int) \User::getById($usersId)->fields['entities_id'];
       $sheet = $this->sheet($usersId, $entityId);
       $this->computerFor($usersId, $entityId);

       $this->assertNotContains($usersId, $this->teamIds());
       $this->assertNull(TeamSpace::member($this->managerId, $usersId));
       $this->assertNull(TeamSpace::document($this->managerId, $usersId, SignedDocuments::KIND_SHEET, $sheet));
       $this->assertDepartureRefused($usersId);
   }

   public function testTheFeatureIsDisabledByDefault(): void {
       global $DB;
       $fresh = $this->createTestEntity(0, 'PHPUnit Equipe sans reglage ' . random_int(1, mt_getrandmax()));
       $DB->insert(Config::getTable(), ['entities_id' => $fresh]);
       $this->assertSame(0, (int) Config::getForEntity($fresh)->fields['enable_team_space']);
       Config::upsertForEntity($fresh, ['enable_team_space' => 1]);
       $this->assertSame(1, (int) Config::getForEntity($fresh)->fields['enable_team_space']);
       // Un appel qui ne porte pas sur ce réglage ne l'éteint pas ; décocher la case, si.
       Config::upsertForEntity($fresh, ['enable_qr_label' => 1]);
       $this->assertSame(1, (int) Config::getForEntity($fresh)->fields['enable_team_space']);
       Config::upsertForEntity($fresh, ['enable_team_space' => 0]);
       $this->assertSame(0, (int) Config::getForEntity($fresh)->fields['enable_team_space']);
       $this->assertSame([$this->memberId], $this->teamIds());

       $DB->update(Config::getTable(), ['enable_team_space' => 0], ['entities_id' => $this->entityId]);

       $this->assertOutOfReach($this->memberId);
   }

   public function testTheListGivesTheIdentityOfDirectReportsOnly(): void {
       $second = $this->person('Basile', $this->managerId, ['registration_number' => 'M-042', '_useremails' => [-1 => 'basile@example.com']]);

       $members = TeamSpace::members($this->managerId);

       $this->assertSame([$this->memberId, $second], array_column($members, 'id'));
       $this->assertSame('M-042', $members[1]['registration_number']);
       $this->assertSame('Basile', $members[1]['firstname']);
       $this->assertSame('Equipier', $members[1]['realname']);
       $this->assertSame('basile@example.com', $members[1]['email']);
       $this->assertNull($members[1]['departure']);
       $this->assertSame(['id', 'realname', 'firstname', 'login', 'registration_number', 'email', 'departure', 'has_office_plan'], array_keys($members[1]));
       $this->assertSame([], TeamSpace::members(0));
   }

   public function testAnotherManagersReportAndAnIndirectReportAreOutOfReach(): void {
       $this->assertOutOfReach($this->person('Colin', $this->createTestUser('Autre', 'Chef', ['entities_id' => $this->entityId])));
       $this->assertOutOfReach($this->person('Dalia', $this->memberId));
       $this->assertOutOfReach($this->person('Seul', 0));
   }

   public function testAssetSignPagesLinkToTheTeamOnlyWhenThereIsOne(): void {
       $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = READ;
       $nav = static function (): string {
           ob_start();
           \GlpiPlugin\Assetsign\MenuSection::show(Departure::class);
           return (string) ob_get_clean();
       };
       $this->assertStringContainsString('/front/myteam.php', $nav());

       $_SESSION['glpiID'] = $this->memberId;
       $this->assertStringNotContainsString('/front/myteam.php', $nav());
   }

   public function testManagersNeverManageThemselves(): void {
       global $DB;
       $DB->update('glpi_users', ['users_id_supervisor' => $this->managerId], ['id' => $this->managerId]);

       $this->assertOutOfReach($this->managerId);
   }

   public function testInactivePeopleAreOutOfReach(): void {
       $this->assertOutOfReach($this->person('Inactif', $this->managerId, ['is_active' => 0]));
       $this->assertOutOfReach($this->person('Fini', $this->managerId, ['end_date' => date('Y-m-d H:i:s', time() - 86400)]));
       $this->assertOutOfReach($this->person('Futur', $this->managerId, ['begin_date' => date('Y-m-d H:i:s', time() + 86400)]));
       global $DB;
       $deleted = $this->person('Corbeille', $this->managerId);
       $DB->update('glpi_users', ['is_deleted' => 1], ['id' => $deleted]);
       $this->assertOutOfReach($deleted);
   }

   public function testAPersonOfAnotherEntityIsOutOfReach(): void {
       $other = $this->entity('Entite invisible');
       $person = $this->person('Ella', $this->managerId, ['entities_id' => $other]);
       $this->assertContains($person, $this->teamIds());

       $this->hideEntity($other);
       global $DB;
       $DB->delete('glpi_profiles_users', ['users_id' => $person]);

       $this->assertOutOfReach($person);
   }

   public function testEquipmentAndDocumentsOfAHiddenEntityAreNotShown(): void {
       $other = $this->entity('Entite du materiel');
       $visible = $this->computerFor($this->memberId, $this->entityId);
       $hidden = $this->computerFor($this->memberId, $other);
       $mine = $this->sheet($this->memberId, $this->entityId);
       $elsewhere = $this->sheet($this->memberId, $other);
       $this->hideEntity($other);
       $member = TeamSpace::member($this->managerId, $this->memberId);
       $this->assertNotNull($member);

       $equipment = TeamSpace::equipment($member);
       $names = array_column($equipment, 'name');

       $this->assertContains($visible, $names);
       $this->assertNotContains($hidden, $names);
       $this->assertSame(['type_label', 'name', 'model', 'serial', 'otherserial'], array_keys($equipment[0]));
       $this->assertSame([$mine], array_column(TeamSpace::documents($member), 'id'));
       $this->assertNotNull(TeamSpace::document($this->managerId, $this->memberId, SignedDocuments::KIND_SHEET, $mine));
       $this->assertNull(TeamSpace::document($this->managerId, $this->memberId, SignedDocuments::KIND_SHEET, $elsewhere));
   }

   public function testADocumentIsServedOnlyWithItsOwnOwnerAndKind(): void {
       $second = $this->person('Basile', $this->managerId);
       $stranger = $this->person('Colin', 0);
       $sheet = $this->sheet($this->memberId, $this->entityId);
       $strangerSheet = $this->sheet($stranger, $this->entityId);
       $unsigned = $this->sheet($this->memberId, $this->entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
       $intervention = $this->sheet($this->memberId, $this->entityId, Assetsign::TYPE_INTERVENTION);
       $get = fn (int $user, string $kind, int $id): ?\Document => TeamSpace::document($this->managerId, $user, $kind, $id);

       $this->assertSame('fiche.pdf', $get($this->memberId, SignedDocuments::KIND_SHEET, $sheet)?->fields['filename']);
       $this->assertNull($get($second, SignedDocuments::KIND_SHEET, $sheet));
       $this->assertNull($get($this->memberId, SignedDocuments::KIND_SHEET, $strangerSheet));
       $this->assertNull($get($this->memberId, SignedDocuments::KIND_SHEET, $unsigned));
       $this->assertNull($get($this->memberId, SignedDocuments::KIND_SHEET, $intervention));
       $this->assertNull($get($this->memberId, SignedDocuments::KIND_ATTESTATION, $sheet));
       $this->assertNull($get($this->memberId, 'forged', $sheet));
       $this->assertNull(SignedDocuments::documentOwnedBy(SignedDocuments::KIND_SHEET, $sheet, $stranger));
       // La personne elle-même garde son compte rendu d'intervention.
       $this->assertContains($intervention, array_column(SignedDocuments::forUser($this->memberId), 'id'));
   }

   public function testDeclaringADepartureOpensTheUsualFileWithoutChangingThePerson(): void {
       global $DB;
       $DB->update(Config::getTable(), ['departure_ticket' => 1], ['entities_id' => $this->entityId]);
       $this->computerFor($this->memberId, $this->entityId);
       $date = date('Y-m-d', time() + 10 * 86400);

       $departure = TeamSpace::declareDeparture($this->managerId, $this->memberId, $date);

       $departure->getFromDB($departure->getID());
       $this->assertTrue($departure->isOpen());
       $this->assertSame($date, $departure->fields['date_departure']);
       $this->assertSame(DepartureLogic::TRIGGER_SUPERVISOR, (int) $departure->fields['trigger_type']);
       $this->assertArrayHasKey(DepartureLogic::TRIGGER_SUPERVISOR, Departure::getTriggerLabels());
       $this->assertSame($this->managerId, (int) $departure->fields['users_id_requester']);
       $this->assertSame($this->entityId, (int) $departure->fields['entities_id']);
       // Le responsable n'est technicien ni du dossier ni des fiches.
       $this->assertSame(0, (int) $departure->fields['users_id_tech']);
       $children = $departure->getChildren();
       $this->assertCount(1, $children);
       $this->assertSame(0, (int) $children[0]['users_id_tech']);
       // L'équipe reçoit son ticket, qui nomme le responsable et ne lui est pas attribué.
       $ticket = new Ticket();
       $this->assertTrue($ticket->getFromDB((int) $departure->fields['tickets_id']));
       $this->assertStringContainsString('Responsable', (string) $ticket->fields['content']);
       $this->assertSame(0, countElementsInTable('glpi_tickets_users', ['tickets_id' => $ticket->getID(), 'type' => \CommonITILActor::ASSIGN]));
       // Rien n'est désactivé ni désaffecté.
       $this->assertSame(1, (int) \User::getById($this->memberId)->fields['is_active']);
       $this->assertSame(1, countElementsInTable('glpi_computers', ['users_id' => $this->memberId]));
       $this->assertSame($date, TeamSpace::members($this->managerId)[0]['departure']);

       $this->assertDeclarationRefused($this->memberId, $date);
       $this->assertSame(1, countElementsInTable(Departure::getTable(), ['users_id' => $this->memberId]));
   }

   public function testAnInvalidDateOrNothingToReturnIsRefused(): void {
       $this->assertDeclarationRefused($this->memberId, date('Y-m-d'));
       $this->computerFor($this->memberId, $this->entityId);
       $this->assertDeclarationRefused($this->memberId, '');
       $this->assertDeclarationRefused($this->memberId, '2026-02-31');
       $this->assertNull(Departure::findOpenFor($this->memberId));
   }

   private function assertDeclarationRefused(int $usersId, string $date): void {
       try {
           TeamSpace::declareDeparture($this->managerId, $usersId, $date);
       } catch (\RuntimeException $e) {
           $this->assertNotInstanceOf(NotFoundHttpException::class, $e);
           return;
       }
       $this->fail('Déclaration acceptée');
   }

   public function testDeclaredDateWindow(): void {
       $now = (int) strtotime('2026-06-15 12:00:00');
       foreach (['2026-06-15', '2026-03-17', '2028-06-14'] as $valid) {
           $this->assertTrue(DepartureLogic::isDeclaredDateValid($valid, $now), $valid);
       }
       foreach (['', '15/06/2026', '2026-6-15', '2026-02-30', '2026-03-16', '2028-06-15', '2026-06-15 10:00:00'] as $invalid) {
           $this->assertFalse(DepartureLogic::isDeclaredDateValid($invalid, $now), $invalid);
       }
   }
}
