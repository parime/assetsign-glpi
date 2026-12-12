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

use GlpiPlugin\Assetsign\Api\SignController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;

/**
 * Issue #430 : restitution declenchee par le passage du materiel a un Etat configure. L'utilisateur
 * reste attribue tant que la fiche n'est pas signee ; la signature le retire du materiel, comme la
 * restitution preparee depuis le menu (qui retire l'utilisateur avant de creer la fiche).
 */
final class ReturnSignedReleaseTest extends AssetsignTestCase
{
   private $originalGlpiId;

   private int $entity;
   private int $stockState;
   private int $holder;

   protected function setUp(): void {
       parent::setUp();
       $this->originalGlpiId = $_SESSION['glpiID'] ?? null;
       $this->entity = $this->createTestEntity(0, 'PHPUnit Restitution par Etat');
       $this->stockState = $this->createTestState('PHPUnit En stock 430');
       Config::upsertForEntity($this->entity, [
           'return_states'              => [$this->stockState],
           'enable_in_person_signature' => 1,
           'confirm_before_sending'     => Config::SENDING_IMMEDIATE,
           'managed_itemtypes'          => json_encode(['Computer']),
       ]);
       $this->holder = $this->createTestUser('Rendu', 'Parstatut');
   }

   protected function tearDown(): void {
      if ($this->originalGlpiId === null) {
          unset($_SESSION['glpiID']);
      } else {
          $_SESSION['glpiID'] = $this->originalGlpiId;
      }
       parent::tearDown();
   }

    /** Meme trace que InPersonSignatureTest : SignatureImageValidator exige un vrai trace. */
   private static function fakeSignaturePng(): string {
       $image = imagecreatetruecolor(200, 80);
       imagesavealpha($image, true);
       imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
       $ink = imagecolorallocatealpha($image, 0, 0, 0, 0);
       imageline($image, 20, 40, 180, 40, $ink);
       imageline($image, 66, 15, 100, 65, $ink);

       ob_start();
       imagepng($image);
       $binary = ob_get_clean();
       imagedestroy($image);

       return 'data:image/png;base64,' . base64_encode($binary);
   }

    /** Poste deja attribue (attribution posee en base : pas de feuille d'attribution parasite). */
   private function computerHeldBy(int $usersId, string $name): \Computer {
       global $DB;
       $computer = $this->createTestComputer($this->entity, $name);
       $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $computer->getID()]);
       $computer->getFromDB($computer->getID());
       return $computer;
   }

   private function holderOf(\CommonDBTM $item): int {
       $item->getFromDB($item->getID());
       return (int) $item->fields['users_id'];
   }

    /** Passage a l'Etat « en stock » par une vraie mise a jour : le hook cree la restitution. */
   private function returnByState(\Computer $computer): Assetsign {
       $computer->update(['id' => $computer->getID(), 'states_id' => $this->stockState]);

       $sheets = (new Assetsign())->find(
           ['itemtype' => 'Computer', 'items_id' => $computer->getID(), 'type' => Assetsign::TYPE_RETURN],
           ['id DESC'],
           1
       );
       $this->assertCount(1, $sheets, 'Le passage a l\'Etat configure cree une restitution.');
       $sheet = new Assetsign();
       $sheet->getFromDB((int) array_key_first($sheets));
       return $sheet;
   }

   private function signInPerson(Assetsign $sheet): void {
       $technician = $this->createTestUser('Tech', 'Surplace');
       $_SESSION['glpiID'] = $technician;
       $raw = $sheet->startInPersonSignature($technician);
       (new SignController())->submit($raw, self::fakeSignaturePng(), ['ip' => '127.0.0.1', 'user_agent' => 'PHPUnit 430']);
       $sheet->getFromDB($sheet->getID());
   }

   public function testStateTriggeredReturnReleasesTheItemOnceSignedOnSite(): void {
       $computer = $this->computerHeldBy($this->holder, 'PHPUnit PC 430 sur place');

       $sheet = $this->returnByState($computer);
       $this->assertSame($this->holder, (int) $sheet->fields['users_id']);
       $this->assertSame($this->holder, $this->holderOf($computer), 'Tant que la fiche n\'est pas signee, l\'utilisateur reste attribue.');

       $this->signInPerson($sheet);

       $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
       $this->assertSame(0, $this->holderOf($computer), 'Restitution signee : plus d\'utilisateur sur le materiel.');
       $this->assertSame($this->stockState, (int) $computer->fields['states_id'], 'Le statut choisi par le technicien est garde.');
       $this->assertCount(
           1,
           (new Assetsign())->find(['itemtype' => 'Computer', 'items_id' => $computer->getID()]),
           'Le retrait de l\'utilisateur ne cree pas de seconde restitution.'
       );
   }

   public function testAPendingReturnCreatedBeforeTheFixReleasesTheItemWhenSigned(): void {
       global $DB;
       $computer = $this->computerHeldBy($this->holder, 'PHPUnit PC 430 existante');
       // Fiche deja en attente, creee avant le correctif : aucune donnee propre au correctif.
       $sheet = new Assetsign();
       $sheet->getFromDB((int) $sheet->add([
           'entities_id' => $this->entity,
           'itemtype'    => 'Computer',
           'items_id'    => $computer->getID(),
           'users_id'    => $this->holder,
           'type'        => Assetsign::TYPE_RETURN,
           'status'      => Assetsign::STATUS_SENT,
       ]));
       $DB->update('glpi_computers', ['states_id' => $this->stockState], ['id' => $computer->getID()]);

       $this->signInPerson($sheet);

       $this->assertSame(0, $this->holderOf($computer));
   }

   public function testNothingChangesWhenTheItemWasGivenToSomeoneElseMeanwhile(): void {
       global $DB;
       $computer = $this->computerHeldBy($this->holder, 'PHPUnit PC 430 reattribue');
       $sheet = $this->returnByState($computer);
       $other = $this->createTestUser('Autre', 'Detenteur');
       $DB->update('glpi_computers', ['users_id' => $other], ['id' => $computer->getID()]);

       $this->signInPerson($sheet);

       $this->assertSame($other, $this->holderOf($computer), 'Le nouveau detenteur n\'est jamais retire.');
   }

   public function testDepartureSheetsAndHandoversNeverReleaseTheItem(): void {
       $computer = $this->computerHeldBy($this->holder, 'PHPUnit PC 430 depart');
       $departureSheet = new Assetsign();
       $departureSheet->getFromDB((int) $departureSheet->add([
           'entities_id'                    => $this->entity,
           'itemtype'                       => 'Computer',
           'items_id'                       => $computer->getID(),
           'users_id'                       => $this->holder,
           'type'                           => Assetsign::TYPE_RETURN,
           'status'                         => Assetsign::STATUS_SENT,
           'plugin_assetsign_departures_id' => 999999,
       ]));
       $departureSheet->update(['id' => $departureSheet->getID(), 'status' => Assetsign::STATUS_SIGNED]);
       $this->assertSame($this->holder, $this->holderOf($computer), 'Un dossier de depart ne desaffecte jamais.');

       $handover = new Assetsign();
       $handover->getFromDB((int) $handover->add([
           'entities_id' => $this->entity,
           'itemtype'    => 'Computer',
           'items_id'    => $computer->getID(),
           'users_id'    => $this->holder,
           'type'        => Assetsign::TYPE_HANDOVER,
           'status'      => Assetsign::STATUS_SENT,
       ]));
       $handover->update(['id' => $handover->getID(), 'status' => Assetsign::STATUS_SIGNED]);
       $this->assertSame($this->holder, $this->holderOf($computer));
   }
}
