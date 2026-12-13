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
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\ConditionPhoto;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Kit;
use GlpiPlugin\Assetsign\Profile;

/**
 * Actions de front/assetsign.form.php passées par AssetsignFormController : chaque test vérifie
 * l'effet en base de la saisie transmise (champs du formulaire réellement lus, valeurs par défaut,
 * refus), jamais le texte du message renvoyé (langue de l'instance).
 */
final class AssetsignFormControllerActionsTest extends AssetsignTestCase
{
    private mixed $savedRight = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedRight = $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->savedRight === null) {
            unset($_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN]);
        } else {
            $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = $this->savedRight;
        }
        parent::tearDown();
    }

    private function sheetFor(\Computer $computer, int $status, int $usersId = 2): Assetsign
    {
        $sheet = new Assetsign();
        $sheet->getFromDB((int) $sheet->add([
            'entities_id' => (int) $computer->fields['entities_id'],
            'itemtype'    => 'Computer',
            'items_id'    => $computer->getID(),
            'users_id'    => $usersId,
            'type'        => Assetsign::TYPE_HANDOVER,
            'status'      => $status,
        ]));
        return $sheet;
    }

    private function monitor(int $entityId, string $name): int
    {
        return (int) (new \Monitor())->add(['name' => $name, 'entities_id' => $entityId]);
    }

    /** @return list<string> */
    private static function itemNames(Assetsign $sheet): array
    {
        $names = array_column(AssetsignItem::getForAssetsign($sheet->getID()), 'name');
        sort($names);
        return $names;
    }

    public function testSendDraftFromTheConfirmationKeepsOnlyTheCheckedItemsAndRecordsTheLoan(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur envoi brouillon');
        $draft = $this->sheetFor($this->createTestComputer($entityId, 'PHPUNIT-PC-ENVOI'), Assetsign::STATUS_DRAFT);
        AssetsignItem::attach($draft, 'Monitor', $this->monitor($entityId, 'PHPUNIT-GARDE'));
        AssetsignItem::attach($draft, 'Monitor', $this->monitor($entityId, 'PHPUNIT-RETIRE'));
        $kept = array_values(array_filter(
            AssetsignItem::getForAssetsign($draft->getID()),
            static fn (array $row): bool => $row['name'] === 'PHPUNIT-GARDE'
        ));
        $returnDate = date('Y-m-d', strtotime('+30 days'));

        $message = (new AssetsignFormController())->sendDraft($draft, [
            'from_confirmation' => 1,
            'keep_items'        => [(string) $kept[0]['id']],
            'loan_until'        => $returnDate,
        ]);

        $this->assertNotSame('', $message);
        $draft->getFromDB($draft->getID());
        $this->assertNotSame(Assetsign::STATUS_DRAFT, (int) $draft->fields['status']);
        $this->assertGreaterThan(0, (int) $draft->fields['document_id_unsigned'], 'PDF généré à l\'envoi.');
        $this->assertSame($returnDate, $draft->fields['loan_until']);
        $this->assertSame(['PHPUNIT-GARDE'], self::itemNames($draft));
    }

    public function testSendDraftOutsideTheConfirmationKeepsEveryItem(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur envoi onglet');
        $draft = $this->sheetFor($this->createTestComputer($entityId, 'PHPUNIT-PC-ONGLET'), Assetsign::STATUS_DRAFT);
        AssetsignItem::attach($draft, 'Monitor', $this->monitor($entityId, 'PHPUNIT-ECRAN-A'));
        AssetsignItem::attach($draft, 'Monitor', $this->monitor($entityId, 'PHPUNIT-ECRAN-B'));

        // keep_items sans from_confirmation : ignoré (bouton de l'onglet, rien n'a été décoché).
        (new AssetsignFormController())->sendDraft($draft, ['keep_items' => []]);

        $draft->getFromDB($draft->getID());
        $this->assertNotSame(Assetsign::STATUS_DRAFT, (int) $draft->fields['status']);
        $this->assertSame(['PHPUNIT-ECRAN-A', 'PHPUNIT-ECRAN-B'], self::itemNames($draft));
        $this->assertNull($draft->fields['loan_until'], 'Aucune date de retour saisie : attribution définitive.');
    }

    public function testUpdateLoanSetsThenClearsTheReturnDateAndRefusesAPastDate(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur pret');
        $sheet = $this->sheetFor($this->createTestComputer($entityId, 'PHPUNIT-PC-PRET'), Assetsign::STATUS_SENT);
        $controller = new AssetsignFormController();
        $returnDate = date('Y-m-d', strtotime('+10 days'));

        $loanMessage = $controller->updateLoan($sheet, ['loan_until' => ' ' . $returnDate . ' ']);
        $sheet->getFromDB($sheet->getID());
        $this->assertSame($returnDate, $sheet->fields['loan_until'], 'Date saisie (espaces retirés) enregistrée.');

        $definitiveMessage = $controller->updateLoan($sheet, ['loan_until' => '']);
        $sheet->getFromDB($sheet->getID());
        $this->assertNull($sheet->fields['loan_until'], 'Champ vidé : attribution définitive.');
        $this->assertNotSame($loanMessage, $definitiveMessage, 'Le message distingue un prêt d\'une attribution définitive.');

        $this->expectException(\RuntimeException::class);
        $controller->updateLoan($sheet, ['loan_until' => date('Y-m-d', strtotime('-1 day'))]);
    }

    public function testUpdateDraftChangesTheBeneficiaryButRefusesAnInactiveAccount(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur brouillon');
        $draft = $this->sheetFor($this->createTestComputer($entityId, 'PHPUNIT-PC-BROUILLON'), Assetsign::STATUS_DRAFT);
        $newBeneficiary = $this->createTestUser('Nadia', 'Nouvellefictive');
        $inactive = $this->createTestUser('Igor', 'Inactiffictif', ['is_active' => 0]);
        $controller = new AssetsignFormController();

        $controller->updateDraft($draft, [
            'users_id'                      => (string) $newBeneficiary,
            'plugin_assetsign_templates_id' => (string) $draft->fields['plugin_assetsign_templates_id'],
        ]);
        $draft->getFromDB($draft->getID());
        $this->assertSame($newBeneficiary, (int) $draft->fields['users_id']);

        try {
            $controller->updateDraft($draft, [
                'users_id'                      => (string) $inactive,
                'plugin_assetsign_templates_id' => (string) $draft->fields['plugin_assetsign_templates_id'],
            ]);
            $this->fail('Un compte inactif ne peut pas devenir bénéficiaire.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $draft->getFromDB($draft->getID());
        $this->assertSame($newBeneficiary, (int) $draft->fields['users_id'], 'Le refus ne change rien.');
    }

    public function testLinkTicketAttachesOnlyATicketOfTheBeneficiaryAndDetachesOnZero(): void
    {
        global $DB;

        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur ticket');
        $beneficiary = $this->createTestUser('Tess', 'Ticketfictive');
        $sheet = $this->sheetFor($this->createTestComputer($entityId, 'PHPUNIT-PC-TICKET'), Assetsign::STATUS_SENT, $beneficiary);
        $ticket = new \Ticket();
        $ticketId = (int) $ticket->add(['name' => 'Demande fictive', 'content' => 'Poste fictif', 'entities_id' => $entityId]);
        $otherTicketId = (int) $ticket->add(['name' => 'Autre demande fictive', 'content' => 'Sans le bénéficiaire', 'entities_id' => $entityId]);
        // Depuis glpi-project/glpi#26375, le demandeur n'est pas conservé sans utilisateur connecté :
        // il est inscrit directement.
        $DB->insert('glpi_tickets_users', ['tickets_id' => $ticketId, 'users_id' => $beneficiary, 'type' => \CommonITILActor::REQUESTER]);
        $controller = new AssetsignFormController();

        $attached = $controller->linkTicket($sheet, ['tickets_id' => (string) $ticketId]);
        $sheet->getFromDB($sheet->getID());
        $this->assertSame($ticketId, (int) $sheet->fields['tickets_id']);

        try {
            $controller->linkTicket($sheet, ['tickets_id' => (string) $otherTicketId]);
            $this->fail('Un ticket dont le bénéficiaire n\'est pas demandeur est refusé.');
        } catch (\RuntimeException) {
            $sheet->getFromDB($sheet->getID());
            $this->assertSame($ticketId, (int) $sheet->fields['tickets_id']);
        }

        $detached = $controller->linkTicket($sheet, []);
        $sheet->getFromDB($sheet->getID());
        $this->assertSame(0, (int) $sheet->fields['tickets_id']);
        $this->assertNotSame($attached, $detached);
    }

    public function testSaveReturnCheckPutsReturnedItemsBackInStockAndOpensATicketForAMissingOne(): void
    {
        global $DB;

        $stock = $this->createTestState('PHPUnit Controleur stock');
        $config = Config::getForEntity(0);
        $config->update([
            'id'                     => $config->getID(),
            'sign_on_return'         => 1,
            'confirm_before_sending' => Config::SENDING_IMMEDIATE,
            'return_returned_state'  => $stock,
            'return_missing_ticket'  => 1,
            'assign_handed_items'    => 0,
        ]);
        $beneficiary = $this->createTestUser('Remi', 'Retourfictif');
        $computer = $this->createTestComputer(0, 'PHPUNIT-PC-RETOUR');
        $monitor = (int) (new \Monitor())->add(['name' => 'PHPUNIT-ECRAN', 'entities_id' => 0, 'users_id' => $beneficiary]);
        $headset = (int) (new \Peripheral())->add(['name' => 'PHPUNIT-CASQUE', 'entities_id' => 0, 'users_id' => $beneficiary]);
        $DB->update(\Computer::getTable(), ['users_id' => $beneficiary], ['id' => $computer->getID()]);
        $computer->getFromDB($computer->getID());
        $handover = $this->sheetFor($computer, Assetsign::STATUS_DRAFT, $beneficiary);
        AssetsignItem::attach($handover, 'Monitor', $monitor);
        AssetsignItem::attach($handover, 'Peripheral', $headset);
        $DB->update(Assetsign::getTable(), ['status' => Assetsign::STATUS_SIGNED], ['id' => $handover->getID()]);

        // La reprise du poste crée la feuille de restitution avec le matériel remis.
        $computer->update(['id' => $computer->getID(), 'users_id' => 0]);
        $return = new Assetsign();
        $this->assertTrue($return->getFromDBByCrit(['itemtype' => 'Computer', 'items_id' => $computer->getID(), 'type' => Assetsign::TYPE_RETURN]));
        $rows = array_column(AssetsignItem::getForAssetsign($return->getID()), 'id', 'name');

        $message = (new AssetsignFormController())->saveReturnCheck($return, [
            'return_state'   => [
                $rows['PHPUNIT-ECRAN']  => (string) AssetsignItem::RETURN_RETURNED,
                $rows['PHPUNIT-CASQUE'] => (string) AssetsignItem::RETURN_MISSING,
            ],
            'return_comment' => [$rows['PHPUNIT-CASQUE'] => 'Oublié au domicile'],
        ]);

        $this->assertNotSame('', $message);
        $screen = new \Monitor();
        $screen->getFromDB($monitor);
        $this->assertSame(0, (int) $screen->fields['users_id']);
        $this->assertSame($stock, (int) $screen->fields['states_id']);
        $this->assertCount(1, (new \Item_Ticket())->find(['itemtype' => 'Peripheral', 'items_id' => $headset]));
        $this->assertCount(0, (new \Item_Ticket())->find(['itemtype' => 'Monitor', 'items_id' => $monitor]));
    }

    public function testSaveAccessoryReturnRequiresTheRightToUpdateTheSheet(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur accessoires droit');
        $sheet = $this->createBareAssetsign($entityId, Assetsign::TYPE_RETURN, Assetsign::STATUS_SENT);
        $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;

        $this->expectException(\RuntimeException::class);
        (new AssetsignFormController())->saveAccessoryReturn($sheet, ['returned_accessories' => []]);
    }

    public function testReopenConfirmationOnlyWhenAskedAndOnlyForADraft(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur confirmation');
        $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-CONFIRMATION');
        $draft = $this->sheetFor($computer, Assetsign::STATUS_DRAFT);
        $controller = new AssetsignFormController();

        $controller->reopenConfirmationIfAsked($draft, []);
        $this->assertNull(Assetsign::popQueuedConfirmationFor($computer), 'Sans la case, rien n\'est rouvert.');

        $controller->reopenConfirmationIfAsked($draft, ['reopen_confirmation' => '1']);
        $popped = Assetsign::popQueuedConfirmationFor($computer);
        $this->assertNotNull($popped);
        $this->assertSame($draft->getID(), $popped->getID());

        // Une feuille déjà envoyée ne revient jamais en confirmation, même si la case est cochée.
        $sent = $this->sheetFor($this->createTestComputer($entityId, 'PHPUNIT-PC-ENVOYE'), Assetsign::STATUS_SENT);
        $controller->reopenConfirmationIfAsked($sent, ['reopen_confirmation' => '1']);
        $this->assertNull(Assetsign::popQueuedConfirmationFor($computer));
    }

    public function testConnectedItemsAreAddedThenAnInventoriedItemCanBeRemoved(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur connexions');
        $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-CONNEXIONS');
        $monitor = new \Monitor();
        $monitor->getFromDB($this->monitor($entityId, 'PHPUNIT-ECRAN-CONNECTE'));
        (new \Glpi\Asset\Asset_PeripheralAsset())->add([
            'itemtype_asset'      => 'Computer',
            'items_id_asset'      => $computer->getID(),
            'itemtype_peripheral' => 'Monitor',
            'items_id_peripheral' => $monitor->getID(),
        ]);
        $draft = $this->sheetFor($computer, Assetsign::STATUS_DRAFT);
        $controller = new AssetsignFormController();

        $controller->addConnectedItems($draft);
        $this->assertSame(['PHPUNIT-ECRAN-CONNECTE'], self::itemNames($draft));
        $this->assertSame(0, $draft->attachConnectedItems(), 'Un élément déjà sur la fiche n\'est pas ajouté deux fois.');

        $rows = AssetsignItem::getForAssetsign($draft->getID());
        $controller->removeInventoriedItem($draft, ['assetsignitems_id' => (string) $rows[0]['id']]);
        $this->assertSame([], self::itemNames($draft));
    }

    public function testASignedSheetKeepsItsItemsAndKit(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur fiche figee');
        $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-FIGE');
        $sheet = $this->sheetFor($computer, Assetsign::STATUS_DRAFT);
        AssetsignItem::attach($sheet, 'Monitor', $this->monitor($entityId, 'PHPUNIT-ECRAN-SIGNE'));
        $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED]);
        $sheet->getFromDB($sheet->getID());
        $kit = new Kit();
        $kitId = (int) $kit->add(['entities_id' => 0, 'name' => 'PHPUnit Kit fige', 'is_active' => 1]);
        $controller = new AssetsignFormController();

        $rows = AssetsignItem::getForAssetsign($sheet->getID());
        $controller->removeInventoriedItem($sheet, ['assetsignitems_id' => (string) $rows[0]['id']]);
        $controller->updateKit($sheet, ['plugin_assetsign_kits_id' => (string) $kitId]);

        $sheet->getFromDB($sheet->getID());
        $this->assertSame(['PHPUNIT-ECRAN-SIGNE'], self::itemNames($sheet), 'Une fiche signée est une preuve figée.');
        $this->assertSame(0, (int) $sheet->fields['plugin_assetsign_kits_id']);
    }

    public function testUpdateKitAssignsThenRemovesTheKitOfAnEditableSheet(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur kit');
        $sheet = $this->sheetFor($this->createTestComputer($entityId, 'PHPUNIT-PC-KIT'), Assetsign::STATUS_SENT);
        $kit = new Kit();
        $kitId = (int) $kit->add(['entities_id' => 0, 'name' => 'PHPUnit Kit controleur', 'is_active' => 1]);
        $controller = new AssetsignFormController();

        $controller->updateKit($sheet, ['plugin_assetsign_kits_id' => (string) $kitId]);
        $sheet->getFromDB($sheet->getID());
        $this->assertSame($kitId, (int) $sheet->fields['plugin_assetsign_kits_id']);

        // Valeur négative (formulaire modifié) : ramenée à « aucun kit ».
        $controller->updateKit($sheet, ['plugin_assetsign_kits_id' => '-5']);
        $sheet->getFromDB($sheet->getID());
        $this->assertSame(0, (int) $sheet->fields['plugin_assetsign_kits_id']);
    }

    public function testCreateTransferCreatesTheTwoLinkedSheets(): void
    {
        global $DB;

        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur passation');
        Config::upsertForEntity($entityId, [
            'sign_on_assignment'   => 1,
            'sign_on_return'       => 1,
            'sign_on_reassignment' => 1,
            'handed_items_state'   => Config::HANDED_STATE_UNCHANGED,
            'managed_itemtypes'    => json_encode(['Computer', 'Monitor']),
        ]);
        $outgoing = $this->createTestUser('Alex', 'Sortantfictif');
        $incoming = $this->createTestUser('Sam', 'Entrantfictif');
        $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-PASSATION');
        $DB->update('glpi_computers', ['users_id' => $outgoing], ['id' => $computer->getID()]);

        $message = (new AssetsignFormController())->createTransfer([
            'itemtype' => 'Computer',
            'items_id' => (string) $computer->getID(),
            'users_id' => (string) $incoming,
        ]);

        $this->assertNotSame('', $message);
        $sheets = (new Assetsign())->find(['itemtype' => 'Computer', 'items_id' => $computer->getID()]);
        $holders = [];
        foreach ($sheets as $row) {
            $holders[(int) $row['type']] = (int) $row['users_id'];
        }
        ksort($holders);
        $expected = [Assetsign::TYPE_RETURN => $outgoing, Assetsign::TYPE_HANDOVER => $incoming];
        ksort($expected);
        $this->assertSame($expected, $holders, 'Restitution du sortant, remise à l\'entrant.');
        $computer->getFromDB($computer->getID());
        $this->assertSame($outgoing, (int) $computer->fields['users_id'], 'L\'attribution GLPI ne change qu\'après les deux signatures.');
    }

    public function testConditionPhotosWithoutAnyFileAddNothingAndAskForAPhoto(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur photos vides');
        $sheet = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

        $result = (new AssetsignFormController())->addConditionPhotos($sheet, ['condition_photos' => [
            'tmp_name' => [''],
            'error'    => [UPLOAD_ERR_NO_FILE],
        ]]);

        $this->assertSame(0, $result['added']);
        $this->assertCount(1, $result['errors']);
        $this->assertSame(0, countElementsInTable(ConditionPhoto::getTable(), ['plugin_assetsign_assetsigns_id' => $sheet->getID()]));
    }

    public function testConditionPhotosThatWereNotReallyUploadedAreRejectedOneByOne(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Controleur photos refusees');
        $sheet = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
        // Fichier local présent sur le serveur mais pas reçu par HTTP : jamais joint.
        $local = (string) tempnam(sys_get_temp_dir(), 'photo-locale');
        file_put_contents($local, 'pas une photo');

        try {
            $result = (new AssetsignFormController())->addConditionPhotos($sheet, ['condition_photos' => [
                'tmp_name' => ['', $local, '/tmp/trop-gros', '/tmp/partiel'],
                'error'    => [UPLOAD_ERR_NO_FILE, UPLOAD_ERR_OK, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_PARTIAL],
            ]]);
        } finally {
            unlink($local);
        }

        $this->assertSame(0, $result['added']);
        $this->assertCount(3, $result['errors'], 'Une erreur par photo envoyée, la case vide est ignorée.');
        $this->assertSame(0, countElementsInTable(ConditionPhoto::getTable(), ['plugin_assetsign_assetsigns_id' => $sheet->getID()]));
    }
}
