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
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;
use GlpiPlugin\Assetsign\SignedDocuments;

/**
 * Issue #494 : documents signés d'une personne (libre-service et fiche Utilisateur) et contrôle du
 * téléchargement : la personne elle-même, ou un technicien qui a le droit de lecture du plugin sur
 * l'entité du document.
 */
final class SignedDocumentsTest extends AssetsignTestCase
{
   private int $entityId;

   private int $usersId;

   protected function setUp(): void {
       parent::setUp();
       $this->entityId = $this->createTestEntity(0, 'PHPUnit Documents signes ' . random_int(1, mt_getrandmax()));
       $this->usersId = $this->createTestUser('Lea', 'Signataire', ['entities_id' => $this->entityId]);
   }

   private function document(string $name): int {
       global $DB;
       $DB->insert('glpi_documents', ['name' => $name, 'filename' => $name . '.pdf', 'filepath' => 'PDF/xx/' . $name . '.pdf', 'entities_id' => $this->entityId]);
       return (int) $DB->insertId();
   }

   private function sheet(int $usersId, int $status, string $signedAt, int $type = Assetsign::TYPE_HANDOVER): int {
       global $DB;
       $computer = $this->createTestComputer($this->entityId, 'PHPUNIT-DOC-' . random_int(1, mt_getrandmax()));
       $id = (int) (new Assetsign())->add([
           'entities_id' => $this->entityId, 'itemtype' => 'Computer', 'items_id' => $computer->getID(),
           'users_id' => $usersId, 'type' => $type, 'status' => $status,
       ]);
       $column = $status === Assetsign::STATUS_SIGNED_ON_PAPER ? 'document_id_paper_scan' : 'document_id_signed';
       $DB->update(Assetsign::getTable(), [$column => $this->document('feuille-' . $id), 'date_signed' => $signedAt], ['id' => $id]);
       return $id;
   }

   private function attestation(int $usersId, int $status, string $signedAt, bool $charter): int {
       global $DB;
       $DB->insert(Campaign::getTable(), [
           'name' => 'PHPUnit campagne ' . random_int(1, mt_getrandmax()), 'entities_id' => $this->entityId,
           'type' => $charter ? CampaignLogic::TYPE_CHARTER : CampaignLogic::TYPE_HOLDING,
       ]);
       $DB->insert(Attestation::getTable(), [
           'plugin_assetsign_campaigns_id' => (int) $DB->insertId(), 'users_id' => $usersId, 'entities_id' => $this->entityId,
           'status' => $status, 'documents_id' => $this->document('attestation'), 'date_answered' => $signedAt,
       ]);
       return (int) $DB->insertId();
   }

   private function departure(int $usersId, int $status, string $signedAt): int {
       global $DB;
       $DB->insert(Departure::getTable(), [
           'entities_id' => $this->entityId, 'users_id' => $usersId, 'status' => $status,
           'document_id_summary' => $this->document('depart'), 'date_signed' => $signedAt,
       ]);
       return (int) $DB->insertId();
   }

   /** Exécute $check sans le droit de lecture du plugin, comme un simple utilisateur. */
   private function withoutPluginRight(callable $check): void {
       $saved = $_SESSION['glpiactiveprofile'][Assetsign::$rightname] ?? null;
       $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = 0;
       try {
           $check();
       } finally {
           $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = $saved;
       }
   }

   public function testListsEverySignedDocumentOfThePersonMostRecentFirst(): void {
       $handover = $this->sheet($this->usersId, Assetsign::STATUS_SIGNED, '2026-03-01 10:00:00');
       $paper = $this->sheet($this->usersId, Assetsign::STATUS_SIGNED_ON_PAPER, '2026-04-01 10:00:00', Assetsign::TYPE_RETURN);
       $holding = $this->attestation($this->usersId, CampaignLogic::ATTESTATION_CONFIRMED, '2026-05-01 10:00:00', false);
       $charter = $this->attestation($this->usersId, CampaignLogic::ATTESTATION_CONFIRMED, '2026-06-01 10:00:00', true);
       $departure = $this->departure($this->usersId, DepartureLogic::STATUS_SIGNED, '2026-07-01 10:00:00');

       // Ni à signer, ni à quelqu'un d'autre, ni écarts déclarés, ni départ annulé.
       $this->sheet($this->usersId, Assetsign::STATUS_SENT, '2026-08-01 10:00:00');
       $this->sheet($this->createTestUser('Max', 'Autre', ['entities_id' => $this->entityId]), Assetsign::STATUS_SIGNED, '2026-08-01 10:00:00');
       $this->attestation($this->usersId, CampaignLogic::ATTESTATION_DISCREPANCY, '2026-08-01 10:00:00', false);
       $this->departure($this->usersId, DepartureLogic::STATUS_CANCELLED, '2026-08-01 10:00:00');

       $rows = SignedDocuments::forUser($this->usersId);

       $this->assertSame(
           [
               [SignedDocuments::KIND_DEPARTURE, $departure],
               [SignedDocuments::KIND_ATTESTATION, $charter],
               [SignedDocuments::KIND_ATTESTATION, $holding],
               [SignedDocuments::KIND_SHEET, $paper],
               [SignedDocuments::KIND_SHEET, $handover],
           ],
           array_map(static fn (array $row): array => [$row['kind'], $row['id']], $rows)
       );
       $this->assertSame([false, false, false, true, false], array_column($rows, 'on_paper'), 'scan signé sur papier signalé');
       $this->assertSame('2026-03-01 10:00:00', $rows[4]['date']);
       $this->assertNotSame($rows[1]['label'], $rows[2]['label'], 'charte et attestation de détention distinguées');
       $this->assertSame([], SignedDocuments::forUser(0));
   }

   public function testThePersonGetsOnlyHerOwnDocumentsWithoutAnyPluginRight(): void {
       $sheet = $this->sheet($this->usersId, Assetsign::STATUS_SIGNED, '2026-03-01 10:00:00');
       $attestation = $this->attestation($this->usersId, CampaignLogic::ATTESTATION_CONFIRMED, '2026-03-01 10:00:00', false);
       $departure = $this->departure($this->usersId, DepartureLogic::STATUS_SIGNED, '2026-03-01 10:00:00');
       $pending = $this->sheet($this->usersId, Assetsign::STATUS_SENT, '2026-03-01 10:00:00');
       $other = $this->createTestUser('Eve', 'Curieuse', ['entities_id' => $this->entityId]);

       $this->withoutPluginRight(function () use ($sheet, $attestation, $departure, $pending, $other): void {
           $this->assertNotNull(SignedDocuments::documentFor(SignedDocuments::KIND_SHEET, $sheet, $this->usersId));
           $this->assertNotNull(SignedDocuments::documentFor(SignedDocuments::KIND_ATTESTATION, $attestation, $this->usersId));
           $this->assertNotNull(SignedDocuments::documentFor(SignedDocuments::KIND_DEPARTURE, $departure, $this->usersId));
           $this->assertNull(SignedDocuments::documentFor(SignedDocuments::KIND_SHEET, $pending, $this->usersId), 'pas encore signée');
           $this->assertNull(SignedDocuments::documentFor(SignedDocuments::KIND_SHEET, $sheet, $other), 'document d\'autrui');
           $this->assertNull(SignedDocuments::documentFor(SignedDocuments::KIND_ATTESTATION, $attestation, $other));
           $this->assertNull(SignedDocuments::documentFor(SignedDocuments::KIND_DEPARTURE, $departure, $other));
           $this->assertNull(SignedDocuments::documentFor('inconnu', $sheet, $this->usersId), 'nature inconnue');
       });
   }

   public function testATechnicianNeedsThePluginRightOnTheEntityOfTheDocument(): void {
       $sheet = $this->sheet($this->usersId, Assetsign::STATUS_SIGNED, '2026-03-01 10:00:00');
       $technician = $this->createTestUser('Tom', 'Technicien', ['entities_id' => $this->entityId]);

       $this->assertNotNull(SignedDocuments::documentFor(SignedDocuments::KIND_SHEET, $sheet, $technician), 'droit de lecture sur l\'entité');
       $this->withoutPluginRight(function () use ($sheet, $technician): void {
           $this->assertNull(SignedDocuments::documentFor(SignedDocuments::KIND_SHEET, $sheet, $technician), 'sans droit du plugin');
       });

       $this->attestation($this->usersId, CampaignLogic::ATTESTATION_CONFIRMED, '2026-03-02 10:00:00', false);
       $this->departure($this->usersId, DepartureLogic::STATUS_SIGNED, '2026-03-03 10:00:00');
       $otherEntity = $this->createTestEntity(0, 'PHPUnit Autre entite ' . random_int(1, mt_getrandmax()));

       $this->withActiveEntity($otherEntity, function () use ($sheet, $technician): void {
           $this->assertNull(SignedDocuments::documentFor(SignedDocuments::KIND_SHEET, $sheet, $technician), 'entité non visible');
           $this->assertSame([], SignedDocuments::forUser($this->usersId, true), 'liste limitée aux entités visibles');
       });
       // Entité fille de la racine : le critère d'entité porte aussi sur les entités parentes.
       $this->withActiveEntity($this->entityId, function (): void {
           $this->assertSame(
               [SignedDocuments::KIND_DEPARTURE, SignedDocuments::KIND_ATTESTATION, SignedDocuments::KIND_SHEET],
               array_column(SignedDocuments::forUser($this->usersId, true), 'kind')
           );
       });
   }

   /** Exécute $check avec $entityId pour seule entité active (entité racine pour parente). */
   private function withActiveEntity(int $entityId, callable $check): void {
       $keys = ['glpiactiveentities', 'glpiactiveentities_string', 'glpiparententities'];
       $saved = array_map(static fn (string $key): mixed => $_SESSION[$key] ?? null, $keys);
       $_SESSION['glpiactiveentities'] = [$entityId];
       $_SESSION['glpiactiveentities_string'] = "'" . $entityId . "'";
       $_SESSION['glpiparententities'] = [0];
       try {
           $check();
       } finally {
           foreach ($keys as $index => $key) {
               $_SESSION[$key] = $saved[$index];
           }
       }
   }
}
