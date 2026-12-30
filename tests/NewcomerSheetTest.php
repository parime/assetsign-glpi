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

use Computer;
use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ConfigTransfer;
use GlpiPlugin\Assetsign\NewcomerLogic;
use GlpiPlugin\Assetsign\NewcomerSheet;
use GlpiPlugin\Assetsign\PaperSignature;

/**
 * Issue #513 : fiche d'un arrivant sans compte GLPI. Rien n'est envoyé ni signé avant le rattachement,
 * toujours confirmé par une personne ; données effacées si l'arrivée est annulée.
 */
final class NewcomerSheetTest extends AssetsignTestCase
{
   private int $entityId;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      global $DB;
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $this->entityId = $this->createTestEntity(0, 'PHPUnit Arrivants ' . random_int(1, mt_getrandmax()));
      $_SESSION['glpiactive_entity'] = $this->entityId;
      $DB->insert(Config::getTable(), ['entities_id' => $this->entityId, 'enable_newcomer_sheets' => 1]);
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   /** @param array<string, mixed> $extra */
   private function person(string $firstname, string $realname, int $entity, array $extra = []): int {
      return $this->createTestUser($firstname, $realname, $extra + [
         'is_active' => 1, '_profiles_id' => 1, '_entities_id' => $entity, '_is_recursive' => 0, 'entities_id' => $entity,
      ]);
   }

   private function newcomer(string $firstname = 'Zoé', string $realname = 'Quarantine', ?Computer $computer = null): Assetsign {
      $computer ??= $this->createTestComputer($this->entityId, 'PHPUnit PC arrivant');

      return NewcomerSheet::create('Computer', $computer->getID(), $firstname, $realname);
   }

   private function holder(Assetsign $sheet): int {
      $computer = new Computer();
      $computer->getFromDB((int) $sheet->fields['items_id']);

      return (int) $computer->fields['users_id'];
   }

   /** @param callable(): mixed $action */
   private function assertRefused(callable $action, string $why): void {
      try {
         $action();
      } catch (\RuntimeException $e) {
         $this->assertNotSame('', $e->getMessage());
         return;
      }
      $this->fail($why);
   }

   public function testSheetIsAPrivateDraftUntilItIsAttached(): void {
      global $DB;

      $sheet = $this->newcomer("  Zoé\n", 'Quarantine ');
      $this->assertSame('Zoé Quarantine', $sheet->fields['external_beneficiary_name']);
      $this->assertSame('Zoé Quarantine', $sheet->getBeneficiaryDisplayName());
      $this->assertSame(Assetsign::STATUS_DRAFT, (int) $sheet->fields['status']);
      $this->assertSame(0, (int) $sheet->fields['users_id']);
      $this->assertSame(0, $this->holder($sheet), 'Rien n\'est attribué dans GLPI avant le rattachement.');

      $this->assertRefused(fn () => $sheet->sendDraft(), 'Envoi refusé avant le rattachement.');
      $this->assertRefused(fn () => $sheet->launchWorkflow(), 'Aucun lien ni signature avant le rattachement.');
      $this->assertFalse($sheet->canSignInPerson());
      $this->assertFalse(PaperSignature::isAvailableFor($sheet), 'Pas de version papier à signer.');
      $this->assertRefused(fn () => PaperSignature::renderPdf($sheet, PaperSignature::VARIANT_FORM, 2), 'Version papier refusée.');
      $this->assertRefused(fn () => $sheet->delegateSignatureTo(2, 'motif', 2), 'Délégation refusée.');
      $this->assertStringStartsWith('%PDF', $sheet->renderDraftPreviewPdf());

      $sheet->getFromDB($sheet->getID());
      $this->assertSame(Assetsign::STATUS_DRAFT, (int) $sheet->fields['status']);
      $this->assertCount(0, $DB->request(['FROM' => 'glpi_plugin_assetsign_tokens', 'WHERE' => ['plugin_assetsign_assetsigns_id' => $sheet->getID()]]));
      $this->assertCount(0, $DB->request(['FROM' => 'glpi_plugin_assetsign_events', 'WHERE' => ['source_itemtype' => Assetsign::class, 'source_items_id' => $sheet->getID()]]));
   }

   public function testCandidatesAreSuggestedAndNeverAttachedAlone(): void {
      $full = $this->person('Zoe', 'QUARANTINE', $this->entityId);
      $close = $this->person('Zoé', 'Quarantin', $this->entityId);
      $family = $this->person('Paul', 'Quarantine', $this->entityId);
      $this->person('Zoé', 'Autrenom', $this->entityId);
      $this->person('Zoé', 'Quarantine', $this->entityId, ['is_active' => 0]);
      $elsewhere = $this->createTestEntity(0, 'PHPUnit Arrivants ailleurs');
      $this->person('Zoé', 'Quarantine', $elsewhere);

      $sheet = $this->newcomer();
      $candidates = NewcomerSheet::getCandidates($sheet);
      $this->assertSame([$full, $family, $close], array_column($candidates, 'id'), 'Les plus probables d\'abord ; ni inactif, ni autre entité.');
      $this->assertSame([NewcomerLogic::MATCH_FULL, NewcomerLogic::MATCH_NAME, NewcomerLogic::MATCH_CLOSE], array_column($candidates, 'match'));

      $sheet->getFromDB($sheet->getID());
      $this->assertSame(Assetsign::BENEFICIARY_NEWCOMER, (int) $sheet->fields['beneficiary_type'], 'Proposer ne rattache pas.');
      foreach ($candidates as $candidate) {
         $this->assertArrayHasKey($candidate['match'], NewcomerSheet::getMatchLabels());
      }
   }

   public function testAttachNeedsAConfirmationAndAnEligibleAccount(): void {
      $user = $this->person('Zoé', 'Quarantine', $this->entityId);
      $inactive = $this->person('Zoé', 'Quarantine', $this->entityId, ['is_active' => 0]);
      $outside = $this->person('Zoé', 'Quarantine', $this->createTestEntity(0, 'PHPUnit Arrivants hors'));
      $sheet = $this->newcomer();
      $controller = new AssetsignFormController();

      $this->assertRefused(fn () => $controller->attachNewcomer($sheet, ['newcomer_choice' => (string) $user]), 'Sans confirmation.');
      $this->assertRefused(fn () => $controller->attachNewcomer($sheet, ['confirm_attach' => '1']), 'Sans compte.');
      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, 999999999, true), 'Compte inconnu.');
      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, $inactive, true), 'Compte inactif.');
      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, $outside, true), 'Compte d\'une autre entité.');
      $this->assertSame(0, $this->holder($sheet));

      $this->assertNotSame('', $controller->attachNewcomer($sheet, ['newcomer_choice' => (string) $user, 'users_id' => $outside, 'confirm_attach' => '1']));
      $sheet->getFromDB($sheet->getID());
      $this->assertSame($user, (int) $sheet->fields['users_id']);
      $this->assertSame(Assetsign::BENEFICIARY_INTERNAL, (int) $sheet->fields['beneficiary_type']);
      $this->assertSame('', (string) $sheet->fields['external_beneficiary_name'], 'Le nom saisi ne sert plus.');
      $this->assertSame(Assetsign::STATUS_DRAFT, (int) $sheet->fields['status'], 'Rien n\'est envoyé par le rattachement.');
      $this->assertSame($user, $this->holder($sheet));
      $this->assertSame($sheet->getID(), Assetsign::latestIdFor('Computer', (int) $sheet->fields['items_id']), 'Pas de seconde fiche.');

      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, $user, true), 'Déjà rattachée.');
      $sheet->sendDraft();
      $this->assertSame(Assetsign::STATUS_SENT, (int) $sheet->fields['status']);
   }

   public function testAttachIsRefusedWhenTheAssetHasAnotherHolder(): void {
      global $DB;

      $user = $this->person('Zoé', 'Quarantine', $this->entityId);
      $other = $this->person('Paul', 'Ailleurs', $this->entityId);
      $sheet = $this->newcomer();
      $DB->update('glpi_computers', ['users_id' => $other], ['id' => $sheet->fields['items_id']]);
      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, $user, true), 'Matériel attribué à une autre personne.');
      $this->assertSame($other, $this->holder($sheet));

      // Déjà attribué à la bonne personne dans GLPI : rien à changer, la fiche est rattachée.
      $DB->update('glpi_computers', ['users_id' => $user], ['id' => $sheet->fields['items_id']]);
      NewcomerSheet::attach($sheet, $user, true);
      $this->assertSame($user, (int) $sheet->fields['users_id']);
   }

   public function testRightsAndEntitiesAreChecked(): void {
      $user = $this->person('Zoé', 'Quarantine', $this->entityId);
      $free = $this->createTestComputer($this->entityId, 'PHPUnit PC libre');
      $sheet = $this->newcomer();
      $session = $_SESSION;

      $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = READ;
      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, $user, true), 'Lecture seule sur les attributions.');
      $this->assertRefused(fn () => $this->newcomer('A', 'B', $free), 'Création en lecture seule.');
      $this->assertFalse(NewcomerSheet::getDisplayData($sheet)['can_attach'] ?? null);
      $this->assertSame([], NewcomerSheet::getDisplayData($sheet)['candidates'] ?? null, 'Aucun compte montré sans le droit d\'agir.');

      $_SESSION = $session;
      $_SESSION['glpiactiveprofile']['computer'] = READ;
      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, $user, true), 'Matériel en lecture seule.');
      $this->assertNotSame('', NewcomerSheet::unavailableReason($free));

      $_SESSION = $session;
      $other = $this->createTestEntity(0, 'PHPUnit Arrivants autre');
      $_SESSION['glpiactiveentities'] = [$other];
      $_SESSION['glpiactiveentities_string'] = "'" . $other . "'";
      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, $user, true), 'Fiche d\'une autre entité.');
      $this->assertRefused(fn () => $this->newcomer('A', 'B', $free), 'Matériel d\'une autre entité.');
      $this->assertSame([], NewcomerSheet::getCandidates($sheet));

      $_SESSION = $session;
      $sheet->getFromDB($sheet->getID());
      $this->assertSame(Assetsign::BENEFICIARY_NEWCOMER, (int) $sheet->fields['beneficiary_type']);
      $this->assertSame(0, $this->holder($sheet));
   }

   public function testCreationIsRefusedWhenDisabledIncompleteOrAlreadyInProgress(): void {
      global $DB;

      $computer = $this->createTestComputer($this->entityId, 'PHPUnit PC refus');
      $this->assertRefused(fn () => $this->newcomer('', 'Quarantine', $computer), 'Sans prénom.');
      $this->assertRefused(fn () => $this->newcomer('Zoé', " \t", $computer), 'Sans nom.');
      $this->assertRefused(fn () => NewcomerSheet::create('User', 2, 'Zoé', 'Quarantine'), 'Type forgé.');
      $this->assertRefused(fn () => NewcomerSheet::create('Computer', 0, 'Zoé', 'Quarantine'), 'Matériel inconnu.');

      $this->newcomer('Zoé', 'Quarantine', $computer);
      $this->assertRefused(fn () => $this->newcomer('Paul', 'Autre', $computer), 'Fiche déjà en cours.');

      $held = $this->createTestComputer($this->entityId, 'PHPUnit PC detenu');
      $DB->update('glpi_computers', ['users_id' => 2], ['id' => $held->getID()]);
      $this->assertRefused(fn () => $this->newcomer('Zoé', 'Quarantine', $held), 'Matériel déjà attribué.');

      $free = $this->createTestComputer($this->entityId, 'PHPUnit PC desactive');
      $this->assertSame('', NewcomerSheet::unavailableReason($free));
      $actions = fn (): array => array_column(Assetsign::actionCards($free)['cards'], 'reason', 'action');
      $this->assertSame('', $actions()['newcomer'] ?? null);
      $DB->update(Config::getTable(), ['enable_newcomer_sheets' => 0], ['entities_id' => $this->entityId]);
      $this->assertRefused(fn () => $this->newcomer('Zoé', 'Quarantine', $free), 'Réglage désactivé.');
      $this->assertArrayNotHasKey('newcomer', $actions(), 'Action absente tant que le réglage est désactivé.');
   }

   public function testCancelledArrivalErasesTheTypedData(): void {
      global $DB;

      $sheet = $this->newcomer();
      $sheet->updateObservations('Zoé Quarantine arrive lundi');
      $sheet->refreshDamageAnnotationPdf();
      $documentsId = (int) $sheet->fields['document_id_unsigned'];
      $this->assertGreaterThan(0, $documentsId);

      (new AssetsignFormController())->discardDraft($sheet);

      $row = $DB->request(['FROM' => Assetsign::getTable(), 'WHERE' => ['id' => $sheet->getID()]])->current();
      $this->assertSame(Assetsign::STATUS_CANCELLED, (int) $row['status']);
      $this->assertSame(1, (int) $row['is_deleted']);
      foreach (['external_beneficiary_name', 'external_beneficiary_contact', 'observations', 'beneficiary_comment'] as $column) {
         $this->assertEmpty($row[$column], $column);
      }
      $this->assertCount(0, $DB->request(['FROM' => 'glpi_documents', 'WHERE' => ['id' => $documentsId]]), 'Le PDF de brouillon portait son nom.');
      $this->assertCount(0, $DB->request(['FROM' => 'glpi_logs', 'WHERE' => [
         'itemtype' => Assetsign::class, 'items_id' => $sheet->getID(),
         'OR' => [['old_value' => ['LIKE', '%Quarantine%']], ['new_value' => ['LIKE', '%Quarantine%']]],
      ]]), 'Son nom n\'est pas dans l\'historique de la fiche.');
   }

   public function testReassignedOrPurgedAssetErasesTheTypedData(): void {
      global $DB;

      $reassigned = $this->newcomer();
      $computer = new Computer();
      $computer->update(['id' => (int) $reassigned->fields['items_id'], 'users_id' => $this->person('Paul', 'Ailleurs', $this->entityId)]);
      $purged = $this->newcomer('Léa', 'Quarantine');
      (new Computer())->delete(['id' => (int) $purged->fields['items_id']], true);

      foreach ([$reassigned, $purged] as $sheet) {
         $row = $DB->request(['FROM' => Assetsign::getTable(), 'WHERE' => ['id' => $sheet->getID()]])->current();
         $this->assertEmpty($row['external_beneficiary_name']);
         $this->assertFalse(NewcomerSheet::isPending($row));
      }
   }

   public function testErasingNeverTouchesAnotherSheet(): void {
      global $DB;

      $sheet = $this->createBareAssetsign($this->entityId, Assetsign::TYPE_DON, Assetsign::STATUS_COMPLETED_NO_SIGNATURE, 0);
      $DB->update(Assetsign::getTable(), ['beneficiary_type' => Assetsign::BENEFICIARY_EXTERNAL, 'external_beneficiary_name' => 'Association'], ['id' => $sheet->getID()]);
      $sheet->getFromDB($sheet->getID());
      NewcomerSheet::eraseIfNewcomer($sheet->fields);
      $sheet->getFromDB($sheet->getID());
      $this->assertSame('Association', $sheet->fields['external_beneficiary_name']);
      $this->assertNull(NewcomerSheet::getDisplayData($sheet));
      $this->assertRefused(fn () => NewcomerSheet::attach($sheet, 2, true), 'Une fiche de don ne se rattache pas.');
   }

   public function testBadgeCounterAndListShowTheAge(): void {
      global $DB;

      $before = NewcomerSheet::countPending();
      $drafts = Assetsign::countDraftsToSend(2);
      $sheet = $this->newcomer();
      $this->assertSame($before + 1, NewcomerSheet::countPending());
      $this->assertSame($drafts, Assetsign::countDraftsToSend(2), 'Pas proposée parmi les feuilles à envoyer.');

      $badge = NewcomerSheet::badge($sheet->fields);
      $this->assertSame(0, $badge['days'] ?? null);
      $this->assertFalse($badge['late'] ?? null);
      $DB->update(Assetsign::getTable(), ['date_creation' => date('Y-m-d H:i:s', time() - 9 * 86400 - 60)], ['id' => $sheet->getID()]);
      $sheet->getFromDB($sheet->getID());
      $badge = NewcomerSheet::badge($sheet->fields);
      $this->assertSame(9, $badge['days'] ?? null);
      $this->assertTrue($badge['late'] ?? null);

      parse_str((string) parse_url(NewcomerSheet::getListURL(), PHP_URL_QUERY), $params);
      $this->assertTrue(NewcomerSheet::isListed($params));
      $this->assertFalse(NewcomerSheet::isListed(['reset' => 'reset']));
      ob_start();
      Assetsign::showHome($params);
      $this->assertStringContainsString('ti-user-question', (string) ob_get_clean());

      $output = \Search::$output_type;
      \Search::$output_type = \Search::HTML_OUTPUT;
      $cell = Assetsign::getSpecificValueToDisplay('beneficiary_type', $sheet->fields);
      \Search::$output_type = $output;
      $this->assertStringContainsString('bg-danger-subtle', $cell);
      $this->assertStringContainsString('<select', Assetsign::getSpecificValueToSelect('beneficiary_type', 'x', 2));
      $this->assertStringNotContainsString('badge', Assetsign::getSpecificValueToDisplay('beneficiary_type', ['beneficiary_type' => 0, 'status' => 0]));
   }

   public function testSheetPageShowsThePanelAndEscapesTheTypedName(): void {
      $user = $this->person('Zoé', 'Quarantine', $this->entityId);
      $sheet = $this->newcomer('Zoé', 'Quarantine <img src=x>');
      ob_start();
      $sheet->showForm($sheet->getID());
      $html = (string) ob_get_clean();
      $this->assertStringContainsString('id="assetsign-newcomer"', $html);
      $this->assertStringContainsString('value="' . $user . '"', $html);
      $this->assertStringNotContainsString('<img src=x>', $html);
      $this->assertStringNotContainsString('name="send_draft"', $html);
      $this->assertStringNotContainsString(' checked', substr($html, (int) strpos($html, 'id="assetsign-newcomer"'), 4000), 'Aucun compte coché d\'avance.');
   }

   public function testSettingIsOffByDefaultAndTravelsWithTheConfiguration(): void {
      $setting = fn (int $entity): int => (int) Config::getForEntity($entity)->fields['enable_newcomer_sheets'];
      $fresh = $this->createTestEntity(0, 'PHPUnit Arrivants neuve');
      Config::upsertForEntity($fresh, []);
      $this->assertSame(0, $setting($fresh));
      Config::upsertForEntity($this->entityId, ['enable_newcomer_sheets' => 1]);
      $this->assertSame(1, $setting($this->entityId));
      $this->assertSame(1, ConfigTransfer::export($this->entityId, false, false)['config']['enable_newcomer_sheets']);
      Config::upsertForEntity($this->entityId, []);
      $this->assertSame(0, $setting($this->entityId));
   }
}
