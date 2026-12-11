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

use GlpiPlugin\Assetsign\Accessory;
use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignAccessory;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\Departure;
use GlpiPlugin\Assetsign\DepartureLogic;

/**
 * Issue #431 : la restitution (menu, statut, depart) reprend les accessoires remis lors de
 * l'attribution, coches « rendus » et decochables ; ceux deja rendus sur une fiche precedente ne
 * sont pas repris ; entite et personne respectees.
 */
final class ReturnAccessoriesTest extends AssetsignTestCase
{
    private int $charger;
    private int $mouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->charger = $this->createAccessory(0, 1, 'PHPUnit chargeur');
        $this->mouse = $this->createAccessory(0, 1, 'PHPUnit souris');
        $this->configure(0);
    }

    private function configure(int $entitiesId): void
    {
        $config = Config::getForEntity($entitiesId);
        $config->update([
            'id'                     => $config->getID(),
            'sign_on_return'         => 1,
            'confirm_before_sending' => Config::SENDING_IMMEDIATE,
            'assign_handed_items'    => 0,
        ]);
    }

    private function createAccessory(int $entitiesId, int $isRecursive, string $name): int
    {
        return (int) (new Accessory())->add(['name' => $name, 'entities_id' => $entitiesId, 'is_recursive' => $isRecursive, 'is_active' => 1]);
    }

    /** Poste affecte a $usersId, avec une attribution au statut donne portant les accessoires. */
    private function handedOver(int $entitiesId, int $usersId, int $status, array $accessories): array
    {
        global $DB;
        $computer = $this->createTestComputer($entitiesId, 'PHPUNIT-PC-ACC');
        $DB->update(\Computer::getTable(), ['users_id' => $usersId], ['id' => $computer->getID()]);
        $computer->getFromDB($computer->getID());

        $handover = new Assetsign();
        $handover->getFromDB((int) $handover->add([
            'entities_id' => $entitiesId, 'itemtype' => 'Computer', 'items_id' => $computer->getID(),
            'users_id' => $usersId, 'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_DRAFT,
        ]));
        foreach ($accessories as $accessoriesId => $quantity) {
            AssetsignAccessory::attach($handover->getID(), $accessoriesId, $quantity, 'n° PHPUnit');
        }
        $DB->update(Assetsign::getTable(), ['status' => $status], ['id' => $handover->getID()]);

        return [$computer, $handover->getID()];
    }

    private function lastReturnSheet(\Computer $computer): Assetsign
    {
        $rows = (new Assetsign())->find(['itemtype' => 'Computer', 'items_id' => $computer->getID(), 'type' => Assetsign::TYPE_RETURN], ['id DESC'], 1);
        $this->assertCount(1, $rows, 'une restitution est creee');
        $sheet = new Assetsign();
        $sheet->getFromDB((int) array_key_first($rows));
        return $sheet;
    }

    /** @return array<int, array<string, mixed>> lignes par id d'accessoire */
    private function accessoriesOf(Assetsign $sheet): array
    {
        $byId = [];
        foreach ($sheet->getAccessories() as $row) {
            $byId[(int) $row['accessories_id']] = $row;
        }
        return $byId;
    }

    public function testTheReturnFromTheMenuTakesBackTheHandedAccessories(): void
    {
        $user = $this->createTestUser('Acc', 'Menu');
        [$computer, $handoverId] = $this->handedOver(0, $user, Assetsign::STATUS_SIGNED, [$this->charger => 1, $this->mouse => 2]);

        // Meme chemin que « Reprendre » du menu AssetSign (front/assign_user_asset.php).
        $computer->update(['id' => $computer->getID(), 'users_id' => 0]);

        $lines = $this->accessoriesOf($this->lastReturnSheet($computer));
        $this->assertEqualsCanonicalizing([$this->charger, $this->mouse], array_keys($lines));
        $this->assertSame(2, (int) $lines[$this->mouse]['quantity']);
        $this->assertSame('n° PHPUnit', $lines[$this->charger]['comment']);
        foreach ($lines as $line) {
            $this->assertSame(1, (int) $line['is_returned'], 'coche « rendu » par defaut');
            $this->assertSame($handoverId, (int) $line['source_assetsigns_id']);
        }
    }

    public function testTheReturnTriggeredByStatusTakesBackTheAccessories(): void
    {
        $state = $this->createTestState('PHPUnit restitution accessoires');
        global $DB;
        $DB->update(Config::getTable(), ['return_states' => json_encode([$state])], ['id' => Config::getForEntity(0)->getID()]);
        $user = $this->createTestUser('Acc', 'Statut');
        [$computer] = $this->handedOver(0, $user, Assetsign::STATUS_SIGNED, [$this->charger => 1]);

        $computer->update(['id' => $computer->getID(), 'states_id' => $state]);

        $this->assertArrayHasKey($this->charger, $this->accessoriesOf($this->lastReturnSheet($computer)));
    }

    public function testTheDepartureTakesBackTheAccessories(): void
    {
        global $DB;
        $entityId = $this->createTestEntity(0, 'PHPUnit Depart accessoires');
        $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $entityId]);
        $user = $this->createTestUser('Acc', 'Depart', ['entities_id' => $entityId]);
        [$computer] = $this->handedOver($entityId, $user, Assetsign::STATUS_SIGNED, [$this->charger => 1]);

        $departure = Departure::prepareFor($user, DepartureLogic::TRIGGER_MANUAL);

        $this->assertNotNull($departure);
        $children = $departure->getChildren();
        $this->assertCount(1, $children);
        $sheet = new Assetsign();
        $sheet->getFromDB((int) $children[0]['id']);
        $this->assertSame((int) $computer->getID(), (int) $sheet->fields['items_id']);
        $this->assertArrayHasKey($this->charger, $this->accessoriesOf($sheet));
    }

    public function testAnUnsentHandoverGivesNoAccessory(): void
    {
        $user = $this->createTestUser('Acc', 'Brouillon');
        [$computer] = $this->handedOver(0, $user, Assetsign::STATUS_DRAFT, [$this->charger => 1]);

        $computer->update(['id' => $computer->getID(), 'users_id' => 0]);

        $this->assertSame([], $this->lastReturnSheet($computer)->getAccessories());
    }

    public function testAccessoriesHandedToSomeoneElseAreNotTakenBack(): void
    {
        $first = $this->createTestUser('Acc', 'Premier');
        $second = $this->createTestUser('Acc', 'Second');
        [, $handoverId] = $this->handedOver(0, $first, Assetsign::STATUS_SIGNED, [$this->charger => 1]);
        $return = $this->createBareAssetsign(0, Assetsign::TYPE_RETURN, Assetsign::STATUS_PENDING, $second);

        $this->assertSame(0, AssetsignAccessory::copyFromHandover($return, $handoverId));
        $this->assertSame([], $return->getAccessories());
    }

    public function testAnAccessoryOutOfTheEntityIsNotTakenBack(): void
    {
        $sibling = $this->createTestEntity(0, 'PHPUnit Accessoires autre entite');
        $own = $this->createTestEntity(0, 'PHPUnit Accessoires entite');
        $foreign = $this->createAccessory($sibling, 0, 'PHPUnit accessoire autre entite');
        $user = $this->createTestUser('Acc', 'Entite');
        [, $handoverId] = $this->handedOver($own, $user, Assetsign::STATUS_SIGNED, [$this->charger => 1, $foreign => 1]);
        $return = $this->createBareAssetsign($own, Assetsign::TYPE_RETURN, Assetsign::STATUS_PENDING, $user);

        $this->assertSame(1, AssetsignAccessory::copyFromHandover($return, $handoverId));
        $this->assertSame([$this->charger], array_keys($this->accessoriesOf($return)), 'accessoire racine recursif repris, pas celui de l\'entite soeur');
    }

    public function testAccessoriesReturnedOnAPreviousSheetAreNotTakenBackAgain(): void
    {
        global $DB;
        $user = $this->createTestUser('Acc', 'Deux retours');
        [, $handoverId] = $this->handedOver(0, $user, Assetsign::STATUS_SIGNED, [$this->charger => 1, $this->mouse => 2]);
        $first = $this->createBareAssetsign(0, Assetsign::TYPE_RETURN, Assetsign::STATUS_PENDING, $user);
        AssetsignAccessory::copyFromHandover($first, $handoverId);
        $lines = $this->accessoriesOf($first);
        // Chargeur rendu, souris non rendue ; la premiere restitution est signee.
        AssetsignAccessory::setReturned($first->getID(), [(int) $lines[$this->charger]['line_id']]);
        $DB->update(Assetsign::getTable(), ['status' => Assetsign::STATUS_SIGNED], ['id' => $first->getID()]);

        $second = $this->createBareAssetsign(0, Assetsign::TYPE_RETURN, Assetsign::STATUS_PENDING, $user);
        AssetsignAccessory::copyFromHandover($second, $handoverId);

        $again = $this->accessoriesOf($second);
        $this->assertSame([$this->mouse], array_keys($again), 'seule la souris reste a rendre');
        $this->assertSame(2, (int) $again[$this->mouse]['quantity']);
    }

    public function testACancelledPreviousReturnDoesNotCount(): void
    {
        global $DB;
        $user = $this->createTestUser('Acc', 'Annulee');
        [, $handoverId] = $this->handedOver(0, $user, Assetsign::STATUS_SIGNED, [$this->charger => 1]);
        $first = $this->createBareAssetsign(0, Assetsign::TYPE_RETURN, Assetsign::STATUS_PENDING, $user);
        AssetsignAccessory::copyFromHandover($first, $handoverId);
        $DB->update(Assetsign::getTable(), ['status' => Assetsign::STATUS_CANCELLED], ['id' => $first->getID()]);

        $second = $this->createBareAssetsign(0, Assetsign::TYPE_RETURN, Assetsign::STATUS_PENDING, $user);

        $this->assertSame(1, AssetsignAccessory::copyFromHandover($second, $handoverId));
    }

    public function testThePreparerCanUntickAnAccessoryNotReturned(): void
    {
        $user = $this->createTestUser('Acc', 'Decoche');
        [$computer] = $this->handedOver(0, $user, Assetsign::STATUS_SIGNED, [$this->charger => 1, $this->mouse => 1]);
        $computer->update(['id' => $computer->getID(), 'users_id' => 0]);
        $sheet = $this->lastReturnSheet($computer);
        $lines = $this->accessoriesOf($sheet);

        (new AssetsignFormController())->saveAccessoryReturn($sheet, ['returned_accessories' => [(string) $lines[$this->charger]['line_id']]]);

        $after = $this->accessoriesOf($sheet);
        $this->assertSame(1, (int) $after[$this->charger]['is_returned']);
        $this->assertSame(0, (int) $after[$this->mouse]['is_returned'], 'decoche : non rendu');
    }

    public function testOnlyAnEditableReturnSheetAcceptsTheChoice(): void
    {
        $handover = $this->createBareAssetsign(0, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_PENDING);
        try {
            $handover->saveAccessoryReturn([]);
            $this->fail('une attribution n\'a pas d\'accessoires rendus');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $signed = $this->createBareAssetsign(0, Assetsign::TYPE_RETURN, Assetsign::STATUS_SIGNED);
        $this->expectException(\RuntimeException::class);
        $signed->saveAccessoryReturn([]);
    }

    public function testASignedReturnTakesNothingMore(): void
    {
        $user = $this->createTestUser('Acc', 'Signee');
        [, $handoverId] = $this->handedOver(0, $user, Assetsign::STATUS_SIGNED, [$this->charger => 1]);
        $signed = $this->createBareAssetsign(0, Assetsign::TYPE_RETURN, Assetsign::STATUS_SIGNED, $user);

        $this->assertSame(0, AssetsignAccessory::copyFromHandover($signed, $handoverId), 'preuve figee');
    }
}
