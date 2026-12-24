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

use GlpiPlugin\Assetsign\Arrival;
use GlpiPlugin\Assetsign\ArrivalLogic;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\StaffEntity;
use Ticket;
use User;

/**
 * Issue #522 : un profil « Support » (droits du Technicien, tous les droits AssetSign, aucun droit
 * de configuration GLPI), limité à une entité fille, prépare l'arrivée et le départ d'une personne
 * habilitée dans cette entité mais dont l'entité par défaut est restée la racine. Avant le
 * correctif, les deux actions répondaient « Accès refusé ». Une personne hors de son périmètre
 * reste refusée.
 */
final class StaffEntityTest extends AssetsignTestCase
{
   /** @var array<string, mixed> */
   private array $savedSession = [];

   private int $subEntityId = 0;

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;

       global $DB;
       $this->subEntityId = $this->createTestEntity(0, 'PHPUnit Support Filiale');
       $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $this->subEntityId]);
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

    /**
     * Session d'un technicien au profil « Support », limité à l'entité fille (récursif) : les
     * droits du profil Technicien installé avec GLPI, tous les droits du plugin, `config` à 0.
     */
   private function loginAsSupport(): int {
       global $DB;
       $technician = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_profiles', 'WHERE' => ['name' => 'Technician'], 'LIMIT' => 1])->current();
       $this->assertNotNull($technician, 'profil Technicien installé avec GLPI');
       $profile = ['interface' => 'central'];
      foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['profiles_id' => (int) $technician['id']]]) as $row) {
          $profile[$row['name']] = (int) $row['rights'];
      }
       $profile['config'] = 0;
      foreach ([Profile::RIGHT_ASSETSIGN, Profile::RIGHT_MAINTENANCE, Profile::RIGHT_TEMPLATE, Profile::RIGHT_CUSTODY, Profile::RIGHT_CONFIG] as $right) {
          $profile[$right] = ALLSTANDARDRIGHT | READNOTE | UPDATENOTE;
      }
       $supportId = $this->createTestUser('Sam', 'Support', ['entities_id' => $this->subEntityId]);
       $_SESSION['glpiID'] = $supportId;
       $_SESSION['glpiactiveprofile'] = $profile;
       $_SESSION['glpiactive_entity'] = $this->subEntityId;
       $_SESSION['glpiactive_entity_recursive'] = 1;
       $_SESSION['glpiactiveentities'] = [$this->subEntityId];
       $_SESSION['glpiactiveentities_string'] = "'" . $this->subEntityId . "'";

       return $supportId;
   }

    /** Personne habilitée (profil libre-service) dans $entityId, entité par défaut : la racine. */
   private function personAuthorizedIn(int $entityId, string $name): User {
       global $DB;
       $usersId = $this->createTestUser($name, 'Personne', ['entities_id' => 0]);
       $DB->update('glpi_users', ['entities_id' => 0], ['id' => $usersId]);
       $selfService = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_profiles', 'WHERE' => ['interface' => 'helpdesk'], 'LIMIT' => 1])->current();
       $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
       $DB->insert('glpi_profiles_users', [
           'users_id' => $usersId, 'profiles_id' => (int) $selfService['id'], 'entities_id' => $entityId, 'is_recursive' => 0,
       ]);
       $user = new User();
       $this->assertTrue($user->getFromDB($usersId));

       return $user;
   }

   public function testSupportProfilePreparesTheArrivalInTheEntityItCanSee(): void {
       $newcomer = $this->personAuthorizedIn($this->subEntityId, 'Nina');
       $this->loginAsSupport();

       $this->assertFalse(\Session::haveAccessToEntity(0), 'la racine est hors du périmètre du Support');
       $this->assertNull(StaffEntity::denialReason($newcomer), 'arrivée autorisée');

       $arrival = Arrival::prepareFor($newcomer->getID(), ArrivalLogic::TRIGGER_MANUAL);

       $this->assertNotNull($arrival);
       $this->assertSame($this->subEntityId, (int) $arrival->fields['entities_id']);
       $this->assertTrue($arrival->can($arrival->getID(), READ), 'le Support ouvre le dossier créé');
       $ticketsId = (int) $arrival->fields['tickets_id'];
       $this->assertGreaterThan(0, $ticketsId);
       $ticket = new Ticket();
       $this->assertTrue($ticket->getFromDB($ticketsId));
       $this->assertSame($this->subEntityId, (int) $ticket->fields['entities_id'], 'ticket visible du Support');
   }

   public function testSupportProfilePreparesTheDepartureInTheEntityItCanSee(): void {
       global $DB;
       $leaving = $this->personAuthorizedIn($this->subEntityId, 'Paul');
       $computer = $this->createTestComputer($this->subEntityId, 'PHPUnit PC Support depart');
       $DB->update('glpi_computers', ['users_id' => $leaving->getID()], ['id' => $computer->getID()]);
       $this->loginAsSupport();

       $this->assertNull(StaffEntity::denialReason($leaving), 'départ autorisé');

       $departure = Departure::prepareFor($leaving->getID(), DepartureLogic::TRIGGER_MANUAL);

       $this->assertNotNull($departure);
       $this->assertSame($this->subEntityId, (int) $departure->fields['entities_id']);
       $this->assertTrue($departure->can($departure->getID(), READ), 'le Support ouvre le dossier créé');
       $this->assertTrue($departure->can($departure->getID(), UPDATE), 'et le gère (relance, signature sur place)');
       $this->assertCount(1, $departure->getChildren());
   }

   public function testAPersonOutsideTheSupportScopeIsStillRefused(): void {
       $otherEntityId = $this->createTestEntity(0, 'PHPUnit Support Autre entite');
       $stranger = $this->personAuthorizedIn($otherEntityId, 'Olga');
       $this->loginAsSupport();

       $this->assertNull(StaffEntity::visibleEntity($stranger));
       $this->assertNotNull(StaffEntity::denialReason($stranger));
   }

   public function testWithoutTheUserReadRightTheReasonIsGiven(): void {
       $newcomer = $this->personAuthorizedIn($this->subEntityId, 'Rita');
       $this->loginAsSupport();
       $_SESSION['glpiactiveprofile']['user'] = 0;

       $this->assertNotNull(StaffEntity::denialReason($newcomer));
   }

   public function testTheDefaultEntityIsKeptWhenTheTechnicianCanSeeIt(): void {
       $newcomer = $this->personAuthorizedIn($this->subEntityId, 'Lea');
       $this->loginAsSupport();
       $_SESSION['glpiactiveentities'][] = 0;

       $this->assertSame(0, StaffEntity::forRecord($newcomer));
   }

   public function testWithoutSessionTheDefaultEntityIsKept(): void {
       $newcomer = $this->personAuthorizedIn($this->subEntityId, 'Hugo');
       unset($_SESSION['glpiID']);

       $this->assertSame(0, StaffEntity::forRecord($newcomer), 'tâche planifiée, synchronisation d\'annuaire');
   }
}
