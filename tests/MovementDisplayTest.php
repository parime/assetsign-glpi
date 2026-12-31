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

use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Movement;
use GlpiPlugin\Assetsign\Signature;

/**
 * Mouvements (issue #75) : signature à la création (preuve et document rattaché),
 * onglet du matériel, formulaires et pièces jointes. Les assertions portent sur
 * les noms de champs et les données, jamais sur des libellés traduits (la CI
 * tourne en anglais, l'instance de développement en français).
 */
class MovementDisplayTest extends AssetsignTestCase
{
    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['glpiID', 'glpiactiveprofile', 'MESSAGE_AFTER_REDIRECT'] as $key) {
            $this->savedSession[$key] = $_SESSION[$key] ?? null;
        }
        $_SESSION['glpiactiveprofile'][Movement::$rightname] = ALLSTANDARDRIGHT;
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->savedSession as $key => $value) {
            if ($value === null) {
                unset($_SESSION[$key]);
            } else {
                $_SESSION[$key] = $value;
            }
        }
        parent::tearDown();
    }

    public function testSignedCreationRecordsTheProofWithTheHashOfTheStoredSignature(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Signe');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Movement Signe');
        $userId = $this->createTestUser('Camille', 'Mouvement');
        $_SESSION['glpiID'] = $userId;
        $signature = self::signatureStrokeDataUri();

        $id = Movement::create('Computer', $computer->getID(), $entityId, [], $signature, ['ip' => '192.0.2.10', 'user_agent' => 'PHPUnit']);

        $movement = new Movement();
        $movement->getFromDB($id);
        $this->assertSame(1, (int) $movement->fields['is_signed']);
        $this->assertSame($userId, (int) $movement->fields['users_id']);

        $proof = Signature::getForMovement($id);
        $this->assertNotNull($proof);
        $binary = base64_decode(substr($signature, strlen('data:image/png;base64,')), true);
        $this->assertSame(hash('sha256', $binary), $proof['document_hash'], "L'empreinte de la preuve est celle de l'image enregistrée.");
        $this->assertStringContainsString('Camille', (string) $proof['signer_name']);
        $this->assertSame('192.0.2.10', $proof['ip_address']);

        // L'image de signature est rattachée au mouvement ET au matériel concerné.
        $documents = Movement::getAttachedDocuments($id);
        $this->assertCount(1, $documents);
        $this->assertSame(1, countElementsInTable('glpi_documents_items', [
            'documents_id' => $documents[0]['id'],
            'itemtype'     => 'Computer',
            'items_id'     => $computer->getID(),
        ]));
    }

    public function testUnsignedMovementHasNoAttachedDocument(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Sans Doc');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Movement Sans Doc');

        $id = Movement::create('Computer', $computer->getID(), $entityId, []);

        $this->assertSame([], Movement::getAttachedDocuments($id));
    }

    public function testStatusColumnShowsTheColorOfEachStatus(): void
    {
        $planned = Movement::getSpecificValueToDisplay('status', Movement::STATUS_PLANNED);
        $completed = Movement::getSpecificValueToDisplay('status', ['status' => Movement::STATUS_COMPLETED]);

        $this->assertStringContainsString('<span class="badge', $planned);
        $this->assertNotSame($planned, $completed, 'Deux statuts différents ne doivent pas donner le même badge.');
    }

    public function testTabIsHiddenWhenMovementsAreDisabledForTheEntity(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Onglet Off');
        Config::upsertForEntity($entityId, ['enable_movements' => 0]);
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Movement Onglet Off');

        $this->assertSame('', (new Movement())->getTabNameForItem($computer));
        $this->assertFalse(Movement::displayTabContentForItem($computer));
    }

    public function testTabIsHiddenWithoutReadRight(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Onglet Droit');
        Config::upsertForEntity($entityId, ['enable_movements' => 1]);
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Movement Onglet Droit');
        $_SESSION['glpiactiveprofile'][Movement::$rightname] = 0;

        $this->assertSame('', (new Movement())->getTabNameForItem($computer));
        $this->assertFalse(Movement::displayTabContentForItem($computer));
    }

    public function testTabListsTheMovementsOfTheItemWithTheirLocations(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Onglet');
        Config::upsertForEntity($entityId, ['enable_movements' => 1]);
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Movement Onglet');
        $fromId = $this->createTestLocation('PHPUnit Lieu Depart Onglet');
        $toId = $this->createTestLocation('PHPUnit Lieu Arrivee Onglet');
        $id = Movement::create('Computer', $computer->getID(), $entityId, [
            'locations_id_from' => $fromId,
            'locations_id_to'   => $toId,
        ]);

        $this->assertNotSame('', (new Movement())->getTabNameForItem($computer));

        ob_start();
        $shown = Movement::displayTabContentForItem($computer);
        $html = (string) ob_get_clean();

        $this->assertTrue($shown);
        $this->assertStringContainsString('movement.form.php?id=' . $id, $html);
        $this->assertStringContainsString('PHPUnit Lieu Depart Onglet', $html);
        $this->assertStringContainsString('PHPUnit Lieu Arrivee Onglet', $html);
        $this->assertStringContainsString('name="locations_id_to"', $html, 'Avec le droit de création, le formulaire de saisie est proposé.');
    }

    public function testOnlyTheLocationsOfTheSessionAreOffered(): void
    {
        global $DB;

        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Lieux');
        Config::upsertForEntity($entityId, ['enable_movements' => 1]);
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Lieux');
        $this->createTestLocation('PHPUnit Lieu Liste');
        $DB->insert('glpi_locations', ['name' => 'PHPUnit Lieu Ailleurs', 'completename' => 'PHPUnit Lieu Ailleurs', 'entities_id' => 999999998, 'is_recursive' => 0]);

        ob_start();
        Movement::showForItem($computer);
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('PHPUnit Lieu Liste', $html);
        $this->assertStringNotContainsString('PHPUnit Lieu Ailleurs', $html);
    }

    public function testCreateFormIsEmptyWithoutCreateRight(): void
    {
        $_SESSION['glpiactiveprofile'][Movement::$rightname] = READ;

        ob_start();
        Movement::showCreateForm();
        $this->assertSame('', (string) ob_get_clean());
    }

    public function testCreateFormOffersTheFieldsWhenMovementsAreEnabled(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Creation');
        Config::upsertForEntity($entityId, ['enable_movements' => 1]);
        $previousEntity = $_SESSION['glpiactive_entity'] ?? null;
        $_SESSION['glpiactive_entity'] = $entityId;

        try {
            ob_start();
            Movement::showCreateForm();
            $html = (string) ob_get_clean();
        } finally {
            $_SESSION['glpiactive_entity'] = $previousEntity;
        }

        $this->assertStringContainsString('name="locations_id_from"', $html);
        $this->assertStringContainsString('assetsign-movement-items-container', $html);
    }

    public function testCreateFormExplainsWhenMovementsAreDisabled(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Creation Off');
        Config::upsertForEntity($entityId, ['enable_movements' => 0]);
        $previousEntity = $_SESSION['glpiactive_entity'] ?? null;
        $_SESSION['glpiactive_entity'] = $entityId;

        try {
            ob_start();
            Movement::showCreateForm();
            $html = (string) ob_get_clean();
        } finally {
            $_SESSION['glpiactive_entity'] = $previousEntity;
        }

        $this->assertStringNotContainsString('name="locations_id_from"', $html);
        $this->assertStringContainsString('alert', $html, 'Un message explique que la fonction est désactivée.');
    }

    public function testFormOfASignedMovementShowsTheProofAndTheTransitions(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Formulaire');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Movement Formulaire');
        $toId = $this->createTestLocation('PHPUnit Lieu Formulaire');
        $id = Movement::create('Computer', $computer->getID(), $entityId, ['locations_id_to' => $toId], self::signatureStrokeDataUri());
        $proof = Signature::getForMovement($id);
        $this->assertNotNull($proof);

        $html = $this->renderForm($entityId, $id);

        $this->assertStringContainsString((string) $proof['document_hash'], $html, "L'empreinte de la signature est affichée.");
        $this->assertStringContainsString('name="mark_in_transit"', $html, 'Un mouvement prévu peut encore changer de statut.');
        $this->assertStringContainsString('name="document_file"', $html);
        $this->assertStringContainsString('PHPUnit Lieu Formulaire', $html);
    }

    public function testFormOfACompletedMovementOffersNoTransition(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement Formulaire Fini');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Movement Formulaire Fini');
        $id = Movement::create('Computer', $computer->getID(), $entityId, ['status' => Movement::STATUS_COMPLETED]);

        $html = $this->renderForm($entityId, $id);

        $this->assertStringNotContainsString('name="mark_in_transit"', $html);
        $this->assertStringNotContainsString('name="cancel_movement"', $html);
    }

    public function testAttachDocumentWithoutFileDoesNothing(): void
    {
        $movement = $this->createPlainMovement('Sans fichier');

        $movement->attachDocument(['error' => UPLOAD_ERR_NO_FILE]);

        $this->assertSame([], Movement::getAttachedDocuments($movement->getID()));
        $this->assertSame([], $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
    }

    public function testAttachDocumentReportsAFailedUpload(): void
    {
        $movement = $this->createPlainMovement('Envoi echoue');

        $movement->attachDocument(['error' => UPLOAD_ERR_PARTIAL, 'tmp_name' => '', 'name' => 'bon.pdf']);

        $this->assertSame([], Movement::getAttachedDocuments($movement->getID()));
        $this->assertCount(1, $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
    }

    public function testAttachDocumentRefusesAFileThatWasNotUploaded(): void
    {
        $movement = $this->createPlainMovement('Fichier local');
        // Un fichier présent sur le serveur mais pas reçu par HTTP ne doit jamais être joint.
        $localFile = GLPI_TMP_DIR . '/assetsign_phpunit_' . bin2hex(random_bytes(8)) . '.pdf';
        file_put_contents($localFile, '%PDF-1.4 PHPUnit');

        try {
            $movement->attachDocument(['error' => UPLOAD_ERR_OK, 'tmp_name' => $localFile, 'name' => 'bon.pdf']);
        } finally {
            @unlink($localFile);
        }

        $this->assertSame([], Movement::getAttachedDocuments($movement->getID()));
        $this->assertCount(1, $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
    }

    private function createPlainMovement(string $suffix): Movement
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Movement ' . $suffix);
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Movement ' . $suffix);
        $movement = new Movement();
        $movement->getFromDB(Movement::create('Computer', $computer->getID(), $entityId, []));
        return $movement;
    }

    private function renderForm(int $entityId, int $id): string
    {
        $previousActiveEntities = $_SESSION['glpiactiveentities'] ?? null;
        $_SESSION['glpiactiveentities'] = [$entityId];
        try {
            return \Session::callAsSystem(static function () use ($id): string {
                ob_start();
                (new Movement())->showForm($id);
                return (string) ob_get_clean();
            });
        } finally {
            $_SESSION['glpiactiveentities'] = $previousActiveEntities;
        }
    }

    /** Même générateur que SignatureImageValidatorTest : un trait d'encre assez marqué pour être accepté. */
    private static function signatureStrokeDataUri(int $width = 300, int $height = 100): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $transparent);

        $ink = imagecolorallocatealpha($image, 0, 0, 0, 0);
        imageline($image, 20, (int) ($height / 2), $width - 20, (int) ($height / 2), $ink);
        imageline($image, (int) ($width / 3), 15, (int) ($width / 2), $height - 15, $ink);

        ob_start();
        imagepng($image);
        $binary = ob_get_clean();
        imagedestroy($image);

        return 'data:image/png;base64,' . base64_encode($binary);
    }
}
