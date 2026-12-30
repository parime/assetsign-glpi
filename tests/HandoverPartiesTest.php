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

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\HandoverParties;
use GlpiPlugin\Assetsign\PaperSignature;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;

/**
 * Issue #572 : preparateur, affectation precedente et personne qui remet : trois informations
 * distinctes, figees a la creation, sur la fiche, la liste et le PDF.
 */
class HandoverPartiesTest extends AssetsignTestCase
{
    /** @var array<string, mixed> */
   private array $savedSession = [];

    /** Un technicien est connecte : sans session (tache planifiee), il n'y a pas de preparateur. */
   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       $_SESSION['glpiID'] = 2;
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

   private function person(string $first, string $last, int $entity): int {
       return (int) (new \User())->add([
           'name' => 'phpunit_' . uniqid(), 'firstname' => $first, 'realname' => $last, 'is_active' => 1,
           '_profiles_id' => 1, '_entities_id' => $entity, '_is_recursive' => 1, 'entities_id' => $entity,
       ]);
   }

   private function group(string $name): int {
       return (int) (new \Group())->add(['name' => $name, 'entities_id' => 0, 'is_recursive' => 1, 'is_itemgroup' => 1]);
   }

    /** Derniere fiche du materiel. */
   private function sheetOf(\Computer $computer): Assetsign {
       $sheet = new Assetsign();
       $this->assertTrue($sheet->getFromDB(Assetsign::latestIdFor('Computer', $computer->getID())));
       return $sheet;
   }

   private function computerInStock(int $entity, array $groups): \Computer {
       $computer = $this->createTestComputer($entity, 'PHPUnit PC remise');
       $computer->update(['id' => $computer->getID(), 'groups_id' => $groups]);
       $computer->getFromDB($computer->getID());
       return $computer;
   }

   public function testAssignmentRecordsThePreviousGroupsEvenWhenTheyChangeInTheSameSave(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Remise groupes');
       $computer = $this->computerInStock($entity, [$this->group('PHPUnit Service IT'), $this->group('PHPUnit Atelier')]);

       $computer->update(['id' => $computer->getID(), 'users_id' => $this->person('Adam', 'Nowak', $entity), 'groups_id' => []]);

       $sheet = $this->sheetOf($computer);
       $this->assertSame(0, (int) $sheet->fields['users_id_previous']);
       $this->assertSame('PHPUnit Atelier, PHPUnit Service IT', $sheet->fields['previous_groups']);
       $this->assertSame((int) \Session::getLoginUserID(), (int) $sheet->fields['users_id_prepared']);
       $this->assertSame((int) \Session::getLoginUserID(), (int) $sheet->fields['users_id_handedover'], 'Par defaut, la personne qui prepare.');
       $this->assertSame(1, (int) $sheet->fields['parties_recorded']);
   }

   public function testReassignmentRecordsThePreviousUserForGood(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Remise utilisateur');
       $computer = $this->createTestComputer($entity, 'PHPUnit PC reaffecte');
       $technician = $this->person('Piotr', 'Nowak', $entity);
       $computer->update(['id' => $computer->getID(), 'users_id' => $technician]);
       $computer->update(['id' => $computer->getID(), 'users_id' => $this->person('Adam', 'Nowak', $entity)]);
       $sheet = $this->sheetOf($computer);
       $this->assertSame($technician, (int) $sheet->fields['users_id_previous']);

       // Ni une nouvelle affectation ni une mise a jour directe ne change ce qui a ete releve.
       $computer->update(['id' => $computer->getID(), 'users_id' => $this->person('Eva', 'Martin', $entity)]);
       $sheet->update(['id' => $sheet->getID(), 'users_id_previous' => 2, 'users_id_prepared' => 0, 'previous_groups' => 'X', 'parties_recorded' => 0]);
       $sheet->getFromDB($sheet->getID());
       $this->assertSame($technician, (int) $sheet->fields['users_id_previous']);
       $this->assertSame('', (string) $sheet->fields['previous_groups']);
       $this->assertSame(1, (int) $sheet->fields['parties_recorded']);
       $this->assertGreaterThan(0, (int) $sheet->fields['users_id_prepared']);
   }

   public function testManualSheetReadsTheCurrentAssignmentAndANewItemHasNone(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Remise manuelle');
       $computer = $this->computerInStock($entity, [$this->group('PHPUnit Stock')]);

       $sheet = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_VENTE, $this->person('Lea', 'Petit', $entity));
       $this->assertSame('PHPUnit Stock', $sheet->fields['previous_groups']);

       $new = new \Computer();
       $new->input = ['name' => 'neuf'];
       $new->fields = ['users_id' => 7, 'groups_id' => [1]];
       $this->assertSame(['users_id' => 0, 'groups' => []], HandoverParties::beforeChange($new));
       $unknown = HandoverParties::completeInput(['itemtype' => 'Computer', 'items_id' => 0, 'type' => Assetsign::TYPE_HANDOVER]);
       $this->assertSame(0, $unknown['parties_recorded'], 'Materiel introuvable : rien n\'est affirme.');
   }

   public function testHandedOverByCanBeChangedUntilTheSignature(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Remise modifiable');
       $other = $this->createTestEntity(0, 'PHPUnit Remise autre entite');
       $sheet = $this->createBareAssetsign($entity, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
       $colleague = $this->person('Karim', 'Benali', $entity);
       $prepared = (int) $sheet->fields['users_id_prepared'];

       $this->assertNotSame('', (new AssetsignFormController())->updateHandedOver($sheet, ['users_id_handedover' => $colleague]));
       $sheet->getFromDB($sheet->getID());
       $this->assertSame($colleague, (int) $sheet->fields['users_id_handedover']);
       $this->assertSame($prepared, (int) $sheet->fields['users_id_prepared'], 'Le preparateur reste distinct.');

       $refusals = 0;
      foreach ([999999999, $this->person('Hors', 'Entite', $other)] as $refused) {
         try {
             HandoverParties::setHandedOverBy($sheet, $refused);
         } catch (\RuntimeException) {
             $refusals++;
         }
      }
       $this->assertSame(2, $refusals, 'Personne inconnue ou sans acces a l\'entite : refusee.');
       $sheet->getFromDB($sheet->getID());
       $this->assertSame($colleague, (int) $sheet->fields['users_id_handedover']);

       $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED]);
       $this->expectException(\RuntimeException::class);
       HandoverParties::setHandedOverBy($sheet, 0);
   }

   public function testPdfShowsBothPartiesAndFollowsTheSettings(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Remise PDF');
       $computer = $this->computerInStock($entity, [$this->group('PHPUnit <b>Service</b>')]);
       $computer->update(['id' => $computer->getID(), 'users_id' => $this->person('Adam', 'Beneficiaire', $entity)]);
       $sheet = $this->sheetOf($computer);
       HandoverParties::setHandedOverBy($sheet, $this->person('Karim', 'Remettant', $entity));
       $sheet->getFromDB($sheet->getID());

       $html = (new HandoverPdfBuilder())->renderHtml($sheet);
       $body = substr($html, (int) strpos($html, 'class="parties-table"'));
       $this->assertSame(2, substr_count($html, 'class="parties-table"'), 'Parties, puis emplacements de signature.');
       $this->assertStringNotContainsString('PHPUnit <b>Service', $html);
       $this->assertLessThan(strpos($body, 'Beneficiaire'), strpos($body, 'Remettant'), 'La partie qui remet est a gauche.');

       $paper = (new HandoverPdfBuilder())->renderPaperHtml($sheet, PaperSignature::VARIANT_FORM);
       $sign = substr($paper, (int) strpos($paper, 'class="paper-sign-table"'));
       $this->assertLessThan(strpos($sign, 'Beneficiaire'), strpos($sign, 'Remettant'));
       $this->assertSame(2, substr_count(substr($sign, 0, (int) strpos($sign, '</table>')), 'class="paper-sign-cell"'), 'Une signature par partie.');

       Config::upsertForEntity($entity, ['pdf_show_previous_assignee' => 0, 'pdf_show_handed_over_by' => 0]);
       $partial = (new HandoverPdfBuilder())->renderHtml($sheet);
       $this->assertStringContainsString('class="parties-table"', $partial);
       $this->assertStringNotContainsString('Remettant', $partial);
       $this->assertStringNotContainsString('PHPUnit &lt;b&gt;Service', $partial);
       Config::upsertForEntity($entity, ['pdf_show_prepared_by' => 0, 'pdf_show_previous_assignee' => 0, 'pdf_show_handed_over_by' => 0]);
       $this->assertStringNotContainsString('class="parties-table"', (new HandoverPdfBuilder())->renderHtml($sheet));
   }

   public function testEmailsCanBeHiddenOnThePdf(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Remise e-mail');
       $sheet = $this->createBareAssetsign($entity);
       $user = $this->person('Adam', 'Courriel', $entity);
       (new \UserEmail())->add(['users_id' => $user, 'email' => 'adam.courriel@example.com', 'is_default' => 1]);
       $sheet->update(['id' => $sheet->getID(), 'users_id' => $user]);
       $sheet->getFromDB($sheet->getID());

       $this->assertStringContainsString('adam.courriel@example.com', (new HandoverPdfBuilder())->renderHtml($sheet));
       Config::upsertForEntity($entity, ['pdf_show_emails' => 0]);
       $this->assertStringNotContainsString('adam.courriel@example.com', (new HandoverPdfBuilder())->renderHtml($sheet));
   }

   public function testAnOlderSheetIsNeverCompletedByGuessing(): void {
       global $DB;
       $sheet = $this->createBareAssetsign($this->createTestEntity(0, 'PHPUnit Remise ancienne'));
       $DB->update(Assetsign::getTable(), ['parties_recorded' => 0, 'users_id_prepared' => 0, 'users_id_handedover' => 0], ['id' => $sheet->getID()]);
       $sheet->getFromDB($sheet->getID());

       $data = HandoverParties::getDisplayData($sheet);
       $this->assertFalse($data['recorded']);
       $this->assertSame(['', '', ''], [$data['prepared_by'], $data['previous_user'], $data['handed_over_by']]);
       $this->assertNull(HandoverParties::getForPdf($sheet, Config::getForEntity((int) $sheet->fields['entities_id'])));
       $html = TemplateRenderer::getInstance()->render('@assetsign/_handover_parties.html.twig', [
           'parties' => ['can_edit' => false] + $data, 'item' => $sheet, 'csrf_token' => 'x',
       ]);
       $this->assertStringNotContainsString('name="update_handed_over"', $html);
   }

   public function testInterventionReportHasNoHandover(): void {
       $input = HandoverParties::completeInput(['type' => Assetsign::TYPE_INTERVENTION]);
       $this->assertSame(0, $input['users_id_handedover']);
       $this->assertNull(HandoverParties::getSample(Assetsign::TYPE_INTERVENTION, []));
       $sheet = new Assetsign();
       $sheet->fields = ['id' => 1, 'type' => Assetsign::TYPE_INTERVENTION, 'status' => Assetsign::STATUS_SENT];
       $this->assertNull(HandoverParties::getDisplayData($sheet));
   }

   public function testPreviewFollowsTheSettingsBeingEdited(): void {
       $builder = new HandoverPdfBuilder();
       $this->assertStringContainsString('Karim Benali', $builder->renderPreview(0));
       $hidden = $builder->renderPreview(0, Assetsign::TYPE_HANDOVER, ['pdf_show_handed_over_by' => false, 'pdf_show_emails' => false]);
       $this->assertStringNotContainsString('Karim Benali', $hidden);
       $this->assertStringNotContainsString('alex.dupont@exemple.fr', $hidden);
   }

   public function testListOffersTheFourColumns(): void {
       $entity = $this->createTestEntity(0, 'PHPUnit Remise colonnes');
       $this->createBareAssetsign($entity);
       $_SESSION['glpiactiveentities'] = [$entity];
       $_SESSION['glpiactiveentities_string'] = "'$entity'";
       $_SESSION['glpiparententities'] = [0];
       $_SESSION['glpiparententities_string'] = "'0'";
       $criteria = [['link' => 'AND', 'field' => 21, 'searchtype' => 'equals', 'value' => (int) \Session::getLoginUserID()]];
       $data = \Search::getDatas(Assetsign::class, ['criteria' => $criteria], [18, 19, 20, 21]);

       $this->assertSame(1, $data['data']['totalcount']);
       $this->assertStringContainsString('user.form.php', $data['data']['rows'][0][Assetsign::class . '_18']['displayname']);
   }

   public function testColumnsAreAddedByTheInstaller(): void {
       global $DB;
       HandoverParties::migrate(new \Migration(PLUGIN_ASSETSIGN_VERSION), Assetsign::getTable());
      foreach (['users_id_prepared', 'users_id_previous', 'previous_groups', 'users_id_handedover', 'parties_recorded'] as $field) {
          $this->assertTrue($DB->fieldExists(Assetsign::getTable(), $field));
      }
   }
}
