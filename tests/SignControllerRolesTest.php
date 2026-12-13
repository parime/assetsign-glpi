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
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\Token;
use RuntimeException;

/**
 * Page de signature selon le rôle porté par le jeton (bénéficiaire ou responsable qui contre-signe) :
 * document servi, consultation, refus de la signature tapée quand l'entité l'interdit, contre-signature
 * sans signature du bénéficiaire, et garde-fous de la délégation en libre-service. Aucune assertion
 * sur un message traduit.
 */
final class SignControllerRolesTest extends AssetsignTestCase
{
    private mixed $originalGlpiId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalGlpiId = $_SESSION['glpiID'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->originalGlpiId === null) {
            unset($_SESSION['glpiID']);
        } else {
            $_SESSION['glpiID'] = $this->originalGlpiId;
        }
        parent::tearDown();
    }

    /** Fiche d'attribution avec un responsable qui doit contre-signer. */
    private function sheetWithCosigner(int $entityId, int $beneficiary, int $supervisor, int $status): Assetsign
    {
        $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-ROLES');
        $sheet = new Assetsign();
        $sheet->getFromDB((int) $sheet->add([
            'entities_id'       => $entityId,
            'itemtype'          => 'Computer',
            'items_id'          => $computer->getID(),
            'users_id'          => $beneficiary,
            'cosigner_users_id' => $supervisor,
            'type'              => Assetsign::TYPE_HANDOVER,
            'status'            => $status,
        ]));
        return $sheet;
    }

    private static function signaturePng(): string
    {
        $image = imagecreatetruecolor(300, 100);
        imagefilledrectangle($image, 0, 0, 300, 100, (int) imagecolorallocate($image, 255, 255, 255));
        $black = (int) imagecolorallocate($image, 0, 0, 0);
        imageline($image, 10, 10, 290, 90, $black);
        imageline($image, 10, 90, 290, 10, $black);
        ob_start();
        imagepng($image);
        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    private static function isTokenValid(string $raw): bool
    {
        $token = new Token();
        self::assertTrue($token->getFromDBByCrit(['token_hash' => hash('sha256', $raw)]));
        return (bool) $token->fields['is_valid'];
    }

    /**
     * Le bénéficiaire télécharge le document à signer ; le responsable télécharge celui que le
     * bénéficiaire a déjà signé, jamais la version vierge.
     */
    public function testEachRoleDownloadsItsOwnDocument(): void
    {
        global $DB;

        $entityId = $this->createTestEntity(0, 'PHPUnit Signature document par role');
        $beneficiary = $this->createTestUser('Bea', 'Beneficiairefictive');
        $supervisor = $this->createTestUser('Sam', 'Responsablefictif');
        $sheet = $this->sheetWithCosigner($entityId, $beneficiary, $supervisor, Assetsign::STATUS_AWAITING_COSIGNATURE);
        $DB->update(Assetsign::getTable(), ['document_id_unsigned' => 910001, 'document_id_signed' => 910002], ['id' => $sheet->getID()]);
        $controller = new SignController();

        $_SESSION['glpiID'] = $beneficiary;
        $this->assertSame(910001, $controller->getPdfDocumentId(Token::createForAssetsign($sheet, 30)));

        $_SESSION['glpiID'] = $supervisor;
        $this->assertSame(910002, $controller->getPdfDocumentId(Token::createForAssetsign($sheet, 30, true)));
    }

    /** Le jeton du responsable n'ouvre rien au bénéficiaire, et inversement. */
    public function testATokenIsBoundToItsRole(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Signature role du jeton');
        $beneficiary = $this->createTestUser('Bea', 'Rolefictive');
        $supervisor = $this->createTestUser('Sam', 'Rolefictif');
        $sheet = $this->sheetWithCosigner($entityId, $beneficiary, $supervisor, Assetsign::STATUS_AWAITING_COSIGNATURE);

        $_SESSION['glpiID'] = $beneficiary;
        $this->expectException(RuntimeException::class);
        (new SignController())->getPdfDocumentId(Token::createForAssetsign($sheet, 30, true));
    }

    public function testTheSupervisorOpeningThePageRecordsTheViewWithoutChangingTheStatus(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Signature consultation responsable');
        $beneficiary = $this->createTestUser('Bea', 'Consultefictive');
        $supervisor = $this->createTestUser('Sam', 'Consultefictif');
        $sheet = $this->sheetWithCosigner($entityId, $beneficiary, $supervisor, Assetsign::STATUS_AWAITING_COSIGNATURE);

        $_SESSION['glpiID'] = $supervisor;
        $data = (new SignController())->show(Token::createForAssetsign($sheet, 30, true));

        $this->assertTrue($data['is_cosigner']);
        $this->assertSame($beneficiary, (int) $data['user']['id'], 'L\'en-tête nomme toujours le bénéficiaire d\'origine.');
        $sheet->getFromDB($sheet->getID());
        $this->assertSame(Assetsign::STATUS_AWAITING_COSIGNATURE, (int) $sheet->fields['status']);
        $this->assertNotEmpty($sheet->fields['date_viewed']);
    }

    public function testATypedSignatureIsRefusedWhenTheEntityForbidsItAndNothingIsRecorded(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Signature tapee interdite');
        Config::upsertForEntity($entityId, ['allow_typed_signature' => 0]);
        $beneficiary = $this->createTestUser('Tom', 'Tapefictif');
        $sheet = $this->sheetWithCosigner($entityId, $beneficiary, 0, Assetsign::STATUS_SENT);
        $raw = Token::createForAssetsign($sheet, 30);

        $_SESSION['glpiID'] = $beneficiary;
        try {
            (new SignController())->submit($raw, self::signaturePng(), ['signature_method' => 'typed', 'ip' => '127.0.0.1', 'user_agent' => 'PHPUnit']);
            $this->fail('Signature tapée refusée attendue.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $sheet->getFromDB($sheet->getID());
        $this->assertSame(Assetsign::STATUS_SENT, (int) $sheet->fields['status']);
        $this->assertSame(0, (int) $sheet->fields['document_id_signed']);
        $this->assertNull(Signature::getForAssetsign($sheet->getID()));
        $this->assertTrue(self::isTokenValid($raw), 'Le lien reste utilisable pour signer en traçant.');
    }

    /** Contre-signature sans la signature du bénéficiaire conservée : refusée, rien n'est produit. */
    public function testACosignatureWithoutTheBeneficiarySignatureIsRefused(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Signature contre-signature orpheline');
        $beneficiary = $this->createTestUser('Bea', 'Orphelinefictive');
        $supervisor = $this->createTestUser('Sam', 'Orphelinfictif');
        $sheet = $this->sheetWithCosigner($entityId, $beneficiary, $supervisor, Assetsign::STATUS_AWAITING_COSIGNATURE);
        $raw = Token::createForAssetsign($sheet, 30, true);

        $_SESSION['glpiID'] = $supervisor;
        try {
            (new SignController())->submit($raw, self::signaturePng(), ['ip' => '127.0.0.1', 'user_agent' => 'PHPUnit']);
            $this->fail('Contre-signature refusée attendue.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $sheet->getFromDB($sheet->getID());
        $this->assertSame(Assetsign::STATUS_AWAITING_COSIGNATURE, (int) $sheet->fields['status']);
        $this->assertSame(0, (int) $sheet->fields['document_id_cosigned']);
        $this->assertTrue(self::isTokenValid($raw));
    }

    public function testTheSupervisorCannotDelegateTheCosignature(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Delegation responsable');
        Config::upsertForEntity($entityId, ['enable_signature_delegation' => 1, 'enable_self_service_delegation' => 1]);
        $beneficiary = $this->createTestUser('Bea', 'Delegresp');
        $supervisor = $this->createTestUser('Sam', 'Delegresp');
        $delegate = $this->createTestUser('Dan', 'Delegresp', ['_entities_id' => $entityId]);
        $sheet = $this->sheetWithCosigner($entityId, $beneficiary, $supervisor, Assetsign::STATUS_AWAITING_COSIGNATURE);

        $_SESSION['glpiID'] = $supervisor;
        try {
            (new SignController())->delegateSelfService(Token::createForAssetsign($sheet, 30, true), $delegate, 'Absence');
            $this->fail('Délégation refusée attendue.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $sheet->getFromDB($sheet->getID());
        $this->assertSame(0, (int) $sheet->fields['delegated_users_id']);
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    public static function refusedSelfServiceDelegations(): iterable
    {
        yield 'délégation libre-service désactivée' => [0, 'Congés'];
        yield 'motif vide' => [1, '   '];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedSelfServiceDelegations')]
    public function testSelfServiceDelegationNeedsTheEntitySettingAndAReason(int $selfService, string $reason): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Delegation libre-service refusee');
        Config::upsertForEntity($entityId, ['enable_signature_delegation' => 1, 'enable_self_service_delegation' => $selfService]);
        $beneficiary = $this->createTestUser('Bea', 'Delegrefus');
        $delegate = $this->createTestUser('Dan', 'Delegrefus', ['_entities_id' => $entityId]);
        $sheet = $this->sheetWithCosigner($entityId, $beneficiary, 0, Assetsign::STATUS_SENT);

        $_SESSION['glpiID'] = $beneficiary;
        try {
            (new SignController())->delegateSelfService(Token::createForAssetsign($sheet, 30), $delegate, $reason);
            $this->fail('Délégation refusée attendue.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $sheet->getFromDB($sheet->getID());
        $this->assertSame(0, (int) $sheet->fields['delegated_users_id']);
    }

    public function testTheBeneficiaryCanDelegateWithAReason(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Delegation libre-service');
        Config::upsertForEntity($entityId, ['enable_signature_delegation' => 1, 'enable_self_service_delegation' => 1]);
        $beneficiary = $this->createTestUser('Bea', 'Delegok');
        $delegate = $this->createTestUser('Dan', 'Delegok', ['_entities_id' => $entityId]);
        $sheet = $this->sheetWithCosigner($entityId, $beneficiary, 0, Assetsign::STATUS_SENT);

        $_SESSION['glpiID'] = $beneficiary;
        (new SignController())->delegateSelfService(Token::createForAssetsign($sheet, 30), $delegate, 'Congés fictifs');

        $sheet->getFromDB($sheet->getID());
        $this->assertSame($delegate, (int) $sheet->fields['delegated_users_id']);
        $this->assertSame('Congés fictifs', $sheet->fields['delegation_reason']);
        $this->assertSame($beneficiary, (int) $sheet->fields['users_id'], 'Le bénéficiaire d\'origine reste nommé sur la fiche.');
    }
}
