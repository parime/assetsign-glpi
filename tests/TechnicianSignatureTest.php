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

use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use GlpiPlugin\Assetsign\Api\SignController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\IntegrityCheck;
use GlpiPlugin\Assetsign\PendingSignatures;
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\TechnicianSignature;
use GlpiPlugin\Assetsign\Token;

/**
 * Issue #506 : signature du technicien de la fiche sur les attributions et les restitutions, en
 * option par entite. Le technicien signe en dernier, depuis la fiche ; la fiche n'est signee
 * qu'apres sa signature. Reglage desactive : comportement inchange.
 */
final class TechnicianSignatureTest extends AssetsignTestCase
{
   use PdfTextExtraction;

   private const IP_BENEFICIARY = '198.51.100.7';
   private const IP_COSIGNER    = '198.51.100.8';
   private const IP_TECHNICIAN  = '198.51.100.9';
   private const EMAIL_BENEFICIARY = 'beneficiaire.techdouble@example.test';

   private mixed $originalGlpiId = null;

   protected function setUp(): void {
       parent::setUp();
       $this->originalGlpiId = $_SESSION['glpiID'] ?? null;
   }

   protected function tearDown(): void {
      if ($this->originalGlpiId === null) {
          unset($_SESSION['glpiID']);
      } else {
          $_SESSION['glpiID'] = $this->originalGlpiId;
      }
       parent::tearDown();
   }

   private static function fakeSignaturePng(int $offset = 0): string {
       $image = imagecreatetruecolor(200, 80);
       imagesavealpha($image, true);
       imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
       $ink = imagecolorallocatealpha($image, 0, 0, 0, 0);
       imageline($image, 20 + $offset, 40, 180, 40 + $offset, $ink);
       imageline($image, 66, 15, 100 + $offset, 65, $ink);
       ob_start();
       imagepng($image);
       $binary = (string) ob_get_clean();
       imagedestroy($image);
       return 'data:image/png;base64,' . base64_encode($binary);
   }

    /** Fiche envoyee, signature du technicien exigee (comme apres launchWorkflow() avec le reglage). */
   private function createSheet(int $entityId, int $beneficiaryId, int $technicianId, int $type = Assetsign::TYPE_HANDOVER, array $extra = []): Assetsign {
       $computer = $this->createTestComputer($entityId, 'PC fictif signature technicien ' . random_int(1000, 9999));
       $assetsign = new Assetsign();
       $id = (int) $assetsign->add($extra + [
           'entities_id'                   => $entityId,
           'itemtype'                      => 'Computer',
           'items_id'                      => $computer->getID(),
           'users_id'                      => $beneficiaryId,
           'users_id_tech'                 => $technicianId,
           'type'                          => $type,
           'status'                        => Assetsign::STATUS_SENT,
           'technician_signature_required' => 1,
       ]);
       $assetsign->getFromDB($id);
       return $assetsign;
   }

   private function beneficiarySigns(Assetsign $assetsign, int $beneficiaryId): ?string {
       $raw = Token::createForAssetsign($assetsign, 30);
       $_SESSION['glpiID'] = $beneficiaryId;
       $next = (new SignController())->submit($raw, self::fakeSignaturePng(), ['ip' => self::IP_BENEFICIARY, 'user_agent' => 'PHPUnit beneficiaire']);
       $assetsign->getFromDB($assetsign->getID());
       return $next;
   }

   private function technicianSigns(Assetsign $assetsign, int $technicianId): void {
       $_SESSION['glpiID'] = $technicianId;
       TechnicianSignature::sign($assetsign, self::fakeSignaturePng(20), ['ip' => self::IP_TECHNICIAN, 'user_agent' => 'PHPUnit technicien']);
       $assetsign->getFromDB($assetsign->getID());
   }

   private function pdfText(int $documentsId): string {
       $document = new \Document();
       $this->assertTrue($document->getFromDB($documentsId));
       $binary = (string) file_get_contents(GLPI_DOC_DIR . '/' . $document->fields['filepath']);
       $this->assertStringStartsWith('%PDF', $binary);
       return implode(' ', $this->extractPageTexts($binary));
   }

   private function signedNotificationsFor(string $email): int {
       $notification = new \Notification();
       $this->assertTrue($notification->getFromDBByCrit(['itemtype' => Assetsign::class, 'event' => 'signed']));
       $link = new \Notification_NotificationTemplate();
       $link->getFromDBByCrit(['notifications_id' => $notification->getID()]);
       return countElementsInTable(\QueuedNotification::getTable(), [
           'recipient'                => $email,
           'notificationtemplates_id' => (int) $link->fields['notificationtemplates_id'],
       ]);
   }

   public function testSettingsAreDisabledByDefaultPerTypeAndInherited(): void {
       $parentId = $this->createTestEntity(0, 'PHPUnit TechSign Parent');
       $childId = $this->createTestEntity($parentId, 'PHPUnit TechSign Enfant');

       $defaults = Config::getForEntity($parentId);
       $this->assertSame(0, (int) $defaults->fields['technician_signature_handover']);
       $this->assertSame(0, (int) $defaults->fields['technician_signature_return']);
       $this->assertFalse(TechnicianSignature::isEnabledFor($defaults, Assetsign::TYPE_HANDOVER));

       Config::upsertForEntity($parentId, ['technician_signature_handover' => 1]);
       $inherited = Config::getForEntity($childId);
       $this->assertTrue(TechnicianSignature::isEnabledFor($inherited, Assetsign::TYPE_HANDOVER), "L'entite enfant herite du reglage.");
       $this->assertFalse(TechnicianSignature::isEnabledFor($inherited, Assetsign::TYPE_RETURN));
       $this->assertFalse(TechnicianSignature::isEnabledFor($inherited, Assetsign::TYPE_DON), 'Jamais pour un don, une vente ou une destruction.');

       Config::upsertForEntity($childId, ['technician_signature_return' => 1]);
       $own = Config::getForEntity($childId);
       $this->assertFalse(TechnicianSignature::isEnabledFor($own, Assetsign::TYPE_HANDOVER), "Le reglage propre de l'entite enfant l'emporte.");
       $this->assertTrue(TechnicianSignature::isEnabledFor($own, Assetsign::TYPE_RETURN));
   }

   public function testRequirementIsSnapshottedAtLaunchOnlyWithTechnicianAndSetting(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Snapshot');
       $beneficiaryId = $this->createTestUser('Bene', 'TechSnapshot');

       $enabled = Config::getForEntity($entityId);
       $enabled->fields['technician_signature_handover'] = 1;
       $withTech = $this->createSheet($entityId, $beneficiaryId, 2, Assetsign::TYPE_HANDOVER, ['technician_signature_required' => 0]);
       TechnicianSignature::snapshotAtLaunch($withTech, $enabled);
       $withTech->getFromDB($withTech->getID());
       $this->assertSame(1, (int) $withTech->fields['technician_signature_required']);

       $noTech = $this->createSheet($entityId, $beneficiaryId, 0, Assetsign::TYPE_HANDOVER, ['technician_signature_required' => 0]);
       TechnicianSignature::snapshotAtLaunch($noTech, $enabled);
       $noTech->getFromDB($noTech->getID());
       $this->assertSame(0, (int) $noTech->fields['technician_signature_required'], 'Sans technicien sur la fiche, personne ne pourrait signer : rien n\'est exige.');

       $return = $this->createSheet($entityId, $beneficiaryId, 2, Assetsign::TYPE_RETURN, ['technician_signature_required' => 0]);
       TechnicianSignature::snapshotAtLaunch($return, $enabled);
       $return->getFromDB($return->getID());
       $this->assertSame(0, (int) $return->fields['technician_signature_required'], 'Reglage des restitutions desactive.');
   }

   public function testLaunchWorkflowSnapshotsTheRequirement(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Launch');
       Config::upsertForEntity($entityId, ['technician_signature_handover' => 1, 'sign_on_assignment' => 1]);
       $beneficiaryId = $this->createTestUser('Bene', 'TechLaunch');
       $computer = $this->createTestComputer($entityId, 'PC fictif lancement technicien');
       // Technicien de la fiche : la personne connectee qui fait l'attribution (cf. resolveTechnicianId()).
       $technicianId = $this->createTestUser('Tech', 'TechLaunch');
       $_SESSION['glpiID'] = $technicianId;

       $computer->oldvalues = ['users_id' => 0];
       $computer->fields['users_id'] = $beneficiaryId;
       Assetsign::handleItemAssignment($computer);

       $sheet = new Assetsign();
       $this->assertTrue($sheet->getFromDBByCrit(['itemtype' => 'Computer', 'items_id' => $computer->getID()]));
       $this->assertSame(Assetsign::STATUS_SENT, (int) $sheet->fields['status']);
       $this->assertSame($technicianId, (int) $sheet->fields['users_id_tech']);
       $this->assertSame(1, (int) $sheet->fields['technician_signature_required']);
   }

   public function testDoubleSignatureWithIntermediateStatusPdfProofsAndIntegrity(): void {
       global $CFG_GLPI;
       $previous = [$CFG_GLPI['use_notifications'] ?? 0, $CFG_GLPI['notifications_mailing'] ?? 0];
       $CFG_GLPI['use_notifications'] = 1;
       $CFG_GLPI['notifications_mailing'] = 1;

      try {
          $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Double');
          $beneficiaryId = $this->createTestUser('Bene', 'TechDouble', ['_entities_id' => $entityId]);
          (new \UserEmail())->add(['users_id' => $beneficiaryId, 'email' => self::EMAIL_BENEFICIARY, 'is_default' => 1]);
          $title = new \UserTitle();
          $titleId = (int) $title->add(['name' => 'Titre fictif technicien de proximite']);
          $technicianId = $this->createTestUser('Tech', 'Fictifdouble', ['usertitles_id' => $titleId]);
          $sheet = $this->createSheet($entityId, $beneficiaryId, $technicianId);

          // --- Le beneficiaire signe : statut intermediaire, pas « signee » -------------------
          $this->assertNull($this->beneficiarySigns($sheet, $beneficiaryId));
          $this->assertSame(Assetsign::STATUS_AWAITING_TECHNICIAN, (int) $sheet->fields['status']);
          $this->assertGreaterThan(0, (int) $sheet->fields['document_id_signed']);
          $this->assertSame(0, (int) $sheet->fields['document_id_techsigned']);
          $this->assertEmpty($sheet->fields['date_signed']);
          $this->assertNotSame('', (string) $sheet->fields['technician_pending_images']);
          $this->assertSame(0, $this->signedNotificationsFor(self::EMAIL_BENEFICIARY), 'Aucune notification « signee » tant que le technicien n\'a pas signe.');
          $this->assertNotContains(Assetsign::STATUS_AWAITING_TECHNICIAN, Assetsign::STATUSES_AWAITING_SIGNATURE, 'Ni relance ni expiration envoyees au beneficiaire, qui a deja signe.');
          $this->assertNotContains(Assetsign::STATUS_AWAITING_TECHNICIAN, Assetsign::STATUSES_SIGNED);

          // --- Le technicien signe : fiche signee, PDF final --------------------------------
          $this->technicianSigns($sheet, $technicianId);
          $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
          $this->assertGreaterThan(0, (int) $sheet->fields['document_id_techsigned']);
          $this->assertNotEmpty($sheet->fields['date_signed']);
          $this->assertSame('', (string) $sheet->fields['technician_pending_images']);
          $this->assertSame(1, $this->signedNotificationsFor(self::EMAIL_BENEFICIARY));

          $proofs = array_values(Signature::getAllForAssetsign($sheet->getID()));
          $this->assertCount(2, $proofs);
          $this->assertSame('', $proofs[0]['signer_role']);
          $this->assertSame(self::IP_BENEFICIARY, $proofs[0]['ip_address']);
          $this->assertSame(Signature::ROLE_TECHNICIAN, $proofs[1]['signer_role']);
          $this->assertSame(self::IP_TECHNICIAN, $proofs[1]['ip_address']);
          $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $proofs[1]['document_hash']);

          // PDF final : deux signatures, chacune avec sa preuve, et le titre GLPI du technicien.
          $text = $this->pdfText((int) $sheet->fields['document_id_techsigned']);
          $compact = (string) preg_replace('/\s+/', '', $text);
          $this->assertStringContainsString(self::IP_BENEFICIARY, $text);
          $this->assertStringContainsString(self::IP_TECHNICIAN, $text);
          $this->assertStringContainsString((string) $proofs[0]['document_hash'], $compact, "Empreinte du PDF signe par le beneficiaire.");
          $this->assertStringContainsString('Titre fictif technicien de proximite', $text);
          $this->assertStringContainsString('Fictifdouble', $text);

          // Le PDF intermediaire ne porte pas la signature du technicien.
          $intermediate = $this->pdfText((int) $sheet->fields['document_id_signed']);
          $this->assertStringNotContainsString(self::IP_TECHNICIAN, $intermediate);

          // Integrite (#371) : les deux PDF correspondent a leurs preuves...
          $result = IntegrityCheck::check([$entityId]);
          $this->assertSame([$entityId => 1], $result['checked']);
          $this->assertSame([], $result['anomalies']);

          // ... et une alteration du PDF final est detectee.
          $document = new \Document();
          $document->getFromDB((int) $sheet->fields['document_id_techsigned']);
          $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
          $original = (string) file_get_contents($path);
          file_put_contents($path, $original . "\n% altere");
         try {
             $codes = array_column(IntegrityCheck::check([$entityId])['anomalies'], 'code');
             $this->assertSame([IntegrityCheck::ANOMALY_HASH_MISMATCH], $codes);
         } finally {
             file_put_contents($path, $original);
         }
      } finally {
          [$CFG_GLPI['use_notifications'], $CFG_GLPI['notifications_mailing']] = $previous;
      }
   }

   public function testAwaitingTechnicianSheetIsCheckedForIntegrity(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Integrity pending');
       $beneficiaryId = $this->createTestUser('Bene', 'TechIntegrity');
       $sheet = $this->createSheet($entityId, $beneficiaryId, $this->createTestUser('Tech', 'TechIntegrity'));
       $this->beneficiarySigns($sheet, $beneficiaryId);

       $result = IntegrityCheck::check([$entityId]);
       $this->assertSame([$entityId => 1], $result['checked']);
       $this->assertSame([], $result['anomalies']);
   }

   public function testCosignatureThenTechnicianGivesThreeProofs(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Cosign');
       $supervisorId = $this->createTestUser('Resp', 'TechCosign');
       $beneficiaryId = $this->createTestUser('Bene', 'TechCosign', ['users_id_supervisor' => $supervisorId]);
       $technicianId = $this->createTestUser('Tech', 'TechCosign');
       $sheet = $this->createSheet($entityId, $beneficiaryId, $technicianId, Assetsign::TYPE_HANDOVER, ['cosigner_users_id' => $supervisorId]);

       $cosignerRaw = $this->beneficiarySigns($sheet, $beneficiaryId);
       $this->assertNotNull($cosignerRaw);
       $this->assertSame(Assetsign::STATUS_AWAITING_COSIGNATURE, (int) $sheet->fields['status']);
       $this->assertFalse(TechnicianSignature::canSign($sheet, $technicianId), 'Le technicien signe en dernier.');

       $_SESSION['glpiID'] = $supervisorId;
       (new SignController())->submit($cosignerRaw, self::fakeSignaturePng(10), ['ip' => self::IP_COSIGNER, 'user_agent' => 'PHPUnit responsable']);
       $sheet->getFromDB($sheet->getID());
       $this->assertSame(Assetsign::STATUS_AWAITING_TECHNICIAN, (int) $sheet->fields['status']);
       $this->assertGreaterThan(0, (int) $sheet->fields['document_id_cosigned']);
       $this->assertSame('', (string) $sheet->fields['cosigner_pending_signature']);

       $this->technicianSigns($sheet, $technicianId);
       $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
       $proofs = array_values(Signature::getAllForAssetsign($sheet->getID()));
       $this->assertCount(3, $proofs);
       $this->assertSame([self::IP_BENEFICIARY, self::IP_COSIGNER, self::IP_TECHNICIAN], array_column($proofs, 'ip_address'));

       $text = $this->pdfText((int) $sheet->fields['document_id_techsigned']);
       $compact = (string) preg_replace('/\s+/', '', $text);
       foreach ([self::IP_BENEFICIARY, self::IP_COSIGNER, self::IP_TECHNICIAN] as $ip) {
           $this->assertStringContainsString($ip, $text);
       }
       $this->assertStringContainsString((string) $proofs[1]['document_hash'], $compact);
       $this->assertSame([], IntegrityCheck::check([$entityId])['anomalies']);
   }

   public function testOnlyTheSheetTechnicianCanSign(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Others');
       $beneficiaryId = $this->createTestUser('Bene', 'TechOthers');
       $technicianId = $this->createTestUser('Tech', 'TechOthers');
       $otherTechnicianId = $this->createTestUser('Autre', 'TechOthers');
       $sheet = $this->createSheet($entityId, $beneficiaryId, $technicianId);

       // Avant la signature du beneficiaire : meme le technicien ne peut pas signer.
       $_SESSION['glpiID'] = $technicianId;
      try {
          TechnicianSignature::sign($sheet, self::fakeSignaturePng(20), []);
          $this->fail('Le technicien signe apres le beneficiaire.');
      } catch (\RuntimeException $e) {
          $this->assertSame(Assetsign::STATUS_SENT, (int) $sheet->fields['status']);
      }

       $this->beneficiarySigns($sheet, $beneficiaryId);

       // Super-admin de la session de test, autre technicien, beneficiaire : refuses.
      foreach ([2, $otherTechnicianId, $beneficiaryId, 0] as $usersId) {
          $_SESSION['glpiID'] = $usersId;
          $this->assertFalse(TechnicianSignature::canSign($sheet, $usersId));
         try {
             (new AssetsignFormController())->signAsTechnician($sheet, ['technician_signature' => self::fakeSignaturePng(20)]);
             $this->fail('Seul le technicien de la fiche peut signer (compte ' . $usersId . ').');
         } catch (\RuntimeException $e) {
             $sheet->getFromDB($sheet->getID());
             $this->assertSame(Assetsign::STATUS_AWAITING_TECHNICIAN, (int) $sheet->fields['status']);
         }
      }
       $this->assertCount(1, Signature::getAllForAssetsign($sheet->getID()));

       // Signature vide refusee, meme pour le technicien.
       $_SESSION['glpiID'] = $technicianId;
      try {
          (new AssetsignFormController())->signAsTechnician($sheet, ['technician_signature' => '']);
          $this->fail('Une signature vide est refusee.');
      } catch (\RuntimeException $e) {
          $sheet->getFromDB($sheet->getID());
          $this->assertSame(Assetsign::STATUS_AWAITING_TECHNICIAN, (int) $sheet->fields['status']);
      }

       // Le technicien de la fiche : accepte, une seule fois.
       $message = (new AssetsignFormController())->signAsTechnician($sheet, ['technician_signature' => self::fakeSignaturePng(20)]);
       $this->assertNotSame('', $message);
       $sheet->getFromDB($sheet->getID());
       $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
       $this->assertFalse(TechnicianSignature::canSign($sheet, $technicianId), 'Pas de seconde signature.');
   }

   public function testMissingBeneficiaryImageIsRefused(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign MissingImage');
       $technicianId = $this->createTestUser('Tech', 'MissingImage');
       $sheet = $this->createSheet($entityId, $this->createTestUser('Bene', 'MissingImage'), $technicianId, Assetsign::TYPE_HANDOVER, [
           'status' => Assetsign::STATUS_AWAITING_TECHNICIAN,
       ]);
       $_SESSION['glpiID'] = $technicianId;
       $this->expectException(\RuntimeException::class);
       TechnicianSignature::sign($sheet, self::fakeSignaturePng(20), []);
   }

   public function testReturnIsReleasedOnlyAfterTechnicianSignature(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Return');
       $beneficiaryId = $this->createTestUser('Bene', 'TechReturn');
       $technicianId = $this->createTestUser('Tech', 'TechReturn');
       $computer = $this->createTestComputer($entityId, 'PC fictif restitution technicien');
       $computer->update(['id' => $computer->getID(), 'users_id' => $beneficiaryId, '_assetsign_handed_item' => true]);
       $sheet = $this->createSheet($entityId, $beneficiaryId, $technicianId, Assetsign::TYPE_RETURN, ['items_id' => $computer->getID()]);

       $this->beneficiarySigns($sheet, $beneficiaryId);
       $this->assertSame(Assetsign::STATUS_AWAITING_TECHNICIAN, (int) $sheet->fields['status']);
       $computer->getFromDB($computer->getID());
       $this->assertSame($beneficiaryId, (int) $computer->fields['users_id'], 'La restitution n\'est pas encore signee : le materiel reste attribue.');

       $this->technicianSigns($sheet, $technicianId);
       $computer->getFromDB($computer->getID());
       $this->assertSame(0, (int) $computer->fields['users_id'], 'Restitution signee par tous : utilisateur retire du materiel.');
   }

   public function testDisabledSettingKeepsTheSingleSignatureFlow(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Disabled');
       $beneficiaryId = $this->createTestUser('Bene', 'TechDisabled');
       $technicianId = $this->createTestUser('Tech', 'TechDisabled');
       $sheet = $this->createSheet($entityId, $beneficiaryId, $technicianId, Assetsign::TYPE_HANDOVER, ['technician_signature_required' => 0]);

       $this->assertNull(TechnicianSignature::getDisplayData($sheet));
       $this->assertNull($this->beneficiarySigns($sheet, $beneficiaryId));

       $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
       $this->assertGreaterThan(0, (int) $sheet->fields['document_id_signed']);
       $this->assertSame(0, (int) $sheet->fields['document_id_techsigned']);
       $this->assertNull($sheet->fields['technician_pending_images']);
       $proofs = array_values(Signature::getAllForAssetsign($sheet->getID()));
       $this->assertCount(1, $proofs);
       $this->assertSame('', $proofs[0]['signer_role']);
       $this->assertSame((int) $sheet->fields['document_id_signed'], TechnicianSignature::signedDocumentId($sheet->fields));
       $this->assertFalse(TechnicianSignature::canSign($sheet, $technicianId));

       // Le PDF signe ne porte ni bloc technicien ni tableau des preuves.
       $text = $this->pdfText((int) $sheet->fields['document_id_signed']);
       $this->assertStringNotContainsString(self::IP_BENEFICIARY, $text);
   }

   public function testFormShowsThePadOnlyToTheTechnicianWithCsrfToken(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Form');
       $beneficiaryId = $this->createTestUser('Bene', 'TechForm');
       $technicianId = $this->createTestUser('Tech', 'TechFormNom');
       $sheet = $this->createSheet($entityId, $beneficiaryId, $technicianId);
       $this->beneficiarySigns($sheet, $beneficiaryId);

       $render = function (int $usersId) use ($sheet): string {
           $_SESSION['glpiID'] = $usersId;
           ob_start();
           $sheet->showForm($sheet->getID());
           return (string) ob_get_clean();
       };

       $html = $render($technicianId);
       $this->assertStringContainsString('id="technician-signature-pad"', $html);
       $this->assertStringContainsString('name="technician_sign"', $html);
       $this->assertStringContainsString('TechFormNom', $html);
       $this->assertMatchesRegularExpression('/<form[^>]*>\s*<input type="hidden" name="_glpi_csrf_token" value="[^"]*">\s*<input type="hidden" name="id" value="' . $sheet->getID() . '">/', $html);

       $other = $render($beneficiaryId);
       $this->assertStringNotContainsString('id="technician-signature-pad"', $other);
       $this->assertStringNotContainsString('name="technician_sign"', $other);
       $this->assertStringContainsString('TechFormNom', $other, 'Le technicien attendu est nomme.');
   }

   private function grantProfile(int $usersId, int $entityId): void {
       global $DB;
       $profile = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_profiles', 'WHERE' => ['interface' => 'central'], 'LIMIT' => 1])->current();
       (new \Profile_User())->add(['users_id' => $usersId, 'profiles_id' => (int) $profile['id'], 'entities_id' => $entityId, 'is_recursive' => 0]);
   }

   private static function historyCount(string $itemtype, int $itemsId): int {
       return countElementsInTable(\Log::getTable(), [
           'itemtype'         => $itemtype,
           'items_id'         => $itemsId,
           'linked_action'    => \Log::HISTORY_LOG_SIMPLE_MESSAGE,
       ]);
   }

   public function testUnavailableTechnicianCanBeReassignedToAnActiveAccountOfTheEntity(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Reassign');
       $otherEntityId = $this->createTestEntity(0, 'PHPUnit TechSign Reassign Autre');
       $beneficiaryId = $this->createTestUser('Bene', 'TechReassign');
       $technicianId = $this->createTestUser('Tech', 'TechReassign');
       $replacementId = $this->createTestUser('Remplacant', 'TechReassign');
       $foreignId = $this->createTestUser('Etranger', 'TechReassign');
       $inactiveId = $this->createTestUser('Inactif', 'TechReassign', ['is_active' => 0]);
       $this->grantProfile($replacementId, $entityId);
       $this->grantProfile($foreignId, $otherEntityId);
       $this->grantProfile($inactiveId, $entityId);
       $sheet = $this->createSheet($entityId, $beneficiaryId, $technicianId);
       $controller = new AssetsignFormController();

       // Avant la signature du beneficiaire : rien a debloquer.
       $_SESSION['glpiID'] = 2;
       $this->assertFalse(TechnicianSignature::canManage($sheet));

       $this->beneficiarySigns($sheet, $beneficiaryId);
       $_SESSION['glpiID'] = 2;
       $this->assertTrue(TechnicianSignature::canManage($sheet));
       $this->assertTrue(TechnicianSignature::getDisplayData($sheet)['can_manage']);

       // Sans droit de modification : refuse.
       $saved = $_SESSION['glpiactiveprofile'][Assetsign::$rightname];
       $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = READ;
      try {
          $this->assertFalse(TechnicianSignature::canManage($sheet));
          $this->assertFalse(TechnicianSignature::getDisplayData($sheet)['can_manage']);
         foreach ([
             fn () => $controller->reassignTechnician($sheet, ['users_id_tech' => $replacementId]),
             fn () => $controller->cancelAwaitingTechnician($sheet),
         ] as $action) {
            try {
                $action();
                $this->fail('Sans droit de modification, la fiche ne change pas.');
            } catch (\RuntimeException $e) {
                $sheet->getFromDB($sheet->getID());
                $this->assertSame($technicianId, (int) $sheet->fields['users_id_tech']);
                $this->assertSame(Assetsign::STATUS_AWAITING_TECHNICIAN, (int) $sheet->fields['status']);
            }
         }
      } finally {
          $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = $saved;
      }

       // Comptes refuses : autre entite, inactif, inexistant, technicien actuel, beneficiaire.
      foreach ([$foreignId, $inactiveId, 0, 99999999, $technicianId, $beneficiaryId] as $usersId) {
         try {
             $controller->reassignTechnician($sheet, ['users_id_tech' => $usersId]);
             $this->fail('Compte refuse : ' . $usersId);
         } catch (\RuntimeException $e) {
             $sheet->getFromDB($sheet->getID());
             $this->assertSame($technicianId, (int) $sheet->fields['users_id_tech']);
         }
      }

       $before = self::historyCount(Assetsign::class, $sheet->getID());
       $beforeItem = self::historyCount('Computer', (int) $sheet->fields['items_id']);
       $this->assertNotSame('', $controller->reassignTechnician($sheet, ['users_id_tech' => $replacementId]));
       $sheet->getFromDB($sheet->getID());
       $this->assertSame($replacementId, (int) $sheet->fields['users_id_tech']);
       $this->assertSame(Assetsign::STATUS_AWAITING_TECHNICIAN, (int) $sheet->fields['status']);
       $this->assertSame($before + 1, self::historyCount(Assetsign::class, $sheet->getID()), 'Reattribution tracee sur la fiche.');
       $this->assertSame($beforeItem + 1, self::historyCount('Computer', (int) $sheet->fields['items_id']), 'Et sur le materiel.');

       // L'ancien technicien ne peut plus signer ; le nouveau signe et la fiche se termine.
       $this->assertFalse(TechnicianSignature::canSign($sheet, $technicianId));
       $this->assertTrue(TechnicianSignature::canSign($sheet, $replacementId));
       $this->technicianSigns($sheet, $replacementId);
       $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
       $proofs = array_values(Signature::getAllForAssetsign($sheet->getID()));
       $this->assertSame('technician', $proofs[1]['signer_role']);
   }

   public function testSheetAwaitingAnUnavailableTechnicianCanBeCancelled(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Cancel');
       $beneficiaryId = $this->createTestUser('Bene', 'TechCancel');
       $technicianId = $this->createTestUser('Tech', 'TechCancel');
       $sheet = $this->createSheet($entityId, $beneficiaryId, $technicianId);
       $this->beneficiarySigns($sheet, $beneficiaryId);
       $this->assertNotEmpty($sheet->fields['technician_pending_images']);

       $_SESSION['glpiID'] = 2;
       $before = self::historyCount(Assetsign::class, $sheet->getID());
       $this->assertNotSame('', (new AssetsignFormController())->cancelAwaitingTechnician($sheet));
       $sheet->getFromDB($sheet->getID());
       $this->assertSame(Assetsign::STATUS_CANCELLED, (int) $sheet->fields['status']);
       $this->assertSame('', (string) $sheet->fields['technician_pending_images']);
       $this->assertSame($before + 1, self::historyCount(Assetsign::class, $sheet->getID()), 'Annulation tracee.');
       $this->assertFalse(TechnicianSignature::canSign($sheet, $technicianId));
       $this->assertFalse(TechnicianSignature::canManage($sheet), 'Une fiche annulee ne s\'annule pas deux fois.');
       $this->assertSame(0, $this->signedNotificationsFor(self::EMAIL_BENEFICIARY));
   }

   public function testFormOffersReassignAndCancelWithCsrfTokenOnlyWithUpdateRight(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign FormManage');
       $beneficiaryId = $this->createTestUser('Bene', 'TechFormManage');
       $sheet = $this->createSheet($entityId, $beneficiaryId, $this->createTestUser('Tech', 'TechFormManage'));
       $this->beneficiarySigns($sheet, $beneficiaryId);
       $_SESSION['glpiID'] = 2;

       $render = function () use ($sheet): string {
           ob_start();
           $sheet->showForm($sheet->getID());
           return (string) ob_get_clean();
       };
       $html = $render();
       foreach (['assetsign-technician-reassign' => 'technician_reassign', 'assetsign-technician-cancel' => 'technician_cancel'] as $formId => $button) {
           $this->assertMatchesRegularExpression('/<form[^>]*id="' . $formId . '"[^>]*>\s*<input type="hidden" name="_glpi_csrf_token" value="[^"]*">\s*<input type="hidden" name="id" value="' . $sheet->getID() . '">/', $html);
           $this->assertStringContainsString('name="' . $button . '"', $html);
       }

       $saved = $_SESSION['glpiactiveprofile'][Assetsign::$rightname];
       $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = READ;
      try {
          $html = $render();
      } finally {
          $_SESSION['glpiactiveprofile'][Assetsign::$rightname] = $saved;
      }
       $this->assertStringNotContainsString('name="technician_reassign"', $html);
       $this->assertStringNotContainsString('name="technician_cancel"', $html);
   }

   public function testPendingBannerListsOnlyTheTechnicianOwnAwaitingSheets(): void {
       $entityId = $this->createTestEntity(0, 'PHPUnit TechSign Banner');
       $beneficiaryId = $this->createTestUser('Bene', 'TechBanner');
       $technicianId = $this->createTestUser('Tech', 'TechBanner');
       $otherTechnicianId = $this->createTestUser('Autre', 'TechBanner');

       $mine = $this->createSheet($entityId, $beneficiaryId, $technicianId);
       $this->beneficiarySigns($mine, $beneficiaryId);
       $other = $this->createSheet($entityId, $beneficiaryId, $otherTechnicianId);
       $this->beneficiarySigns($other, $beneficiaryId);
       // Encore chez le beneficiaire, ou terminee : pas dans le bandeau du technicien.
       $this->createSheet($entityId, $beneficiaryId, $technicianId);
       $done = $this->createSheet($entityId, $beneficiaryId, $technicianId);
       $this->beneficiarySigns($done, $beneficiaryId);
       $this->technicianSigns($done, $technicianId);

       $ids = array_map(static fn (Assetsign $sheet): int => $sheet->getID(), PendingSignatures::technicianSheetsForUser($technicianId));
       $this->assertSame([$mine->getID()], $ids);
       $this->assertSame([$other->getID()], array_map(static fn (Assetsign $sheet): int => $sheet->getID(), PendingSignatures::technicianSheetsForUser($otherTechnicianId)));
       $this->assertSame([], PendingSignatures::technicianSheetsForUser(0));
       $this->assertSame(1, PendingSignatures::countForUser($technicianId));
       $this->assertSame(1, PendingSignatures::countForUser($otherTechnicianId));
   }
}
