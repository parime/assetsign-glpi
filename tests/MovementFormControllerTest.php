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

use GlpiPlugin\Assetsign\Api\MovementFormController;
use GlpiPlugin\Assetsign\Movement;
use InvalidArgumentException;

/**
 * Couvre le dispatch de l'action "create" de front/movement.form.php desormais
 * extrait dans MovementFormController : meme motivation et meme patron que
 * MaintenanceFormControllerTest/AssetsignFormControllerTest (cf. ROADMAP.md,
 * point tests des front/*.php). Ce controleur etait le seul de sa famille
 * (AssetsignFormController, MaintenanceFormController, ResidualValueFormController,
 * QrLabelController, SignController : tous testes) a ne pas avoir de test
 * dedie malgre la meme logique de garde (itemtype valide, materiel trouvable
 * et lisible par l'utilisateur courant) avant de deleguer a Movement::create().
 */
class MovementFormControllerTest extends AssetsignTestCase
{
    public function testCreateCreatesMovementRecord(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit MovementFormController Create');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC MovementFormController');

        $id = (new MovementFormController())->create([
            'itemtype' => 'Computer',
            'items_id' => $computer->getID(),
            'comment'  => 'Commentaire PHPUnit',
        ]);

        $this->assertGreaterThan(0, $id);
        $movement = new Movement();
        $this->assertTrue($movement->getFromDB($id));
        $this->assertSame('Commentaire PHPUnit', $movement->fields['comment']);
        $this->assertSame('Computer', $movement->fields['itemtype']);
        $this->assertSame($computer->getID(), (int) $movement->fields['items_id']);
    }

    public function testCreateRefusesALocationOfAnotherEntity(): void
    {
        global $DB;

        $entityId = $this->createTestEntity(0, 'PHPUnit MovementFormController Lieu');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Lieu');
        $DB->insert('glpi_locations', ['name' => 'PHPUnit autre entité', 'completename' => 'PHPUnit autre entité', 'entities_id' => 999999998, 'is_recursive' => 0]);
        $locationId = (int) $DB->insertId();
        $this->assertArrayNotHasKey($locationId, \GlpiPlugin\Assetsign\PhysicalInventory::getVisibleLocations());

        foreach (['locations_id_from', 'locations_id_to'] as $field) {
            try {
                (new MovementFormController())->create(['itemtype' => 'Computer', 'items_id' => $computer->getID(), $field => $locationId]);
                $this->fail('Lieu accepté : ' . $field);
            } catch (InvalidArgumentException) {
                $this->assertSame(0, countElementsInTable(Movement::getTable(), ['itemtype' => 'Computer', 'items_id' => $computer->getID()]));
            }
        }
    }

    public function testCreateThrowsForInvalidItemtype(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MovementFormController())->create([
            'itemtype' => 'NotARealClass',
            'items_id' => 1,
        ]);
    }

    public function testCreateThrowsWhenItemNotFound(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new MovementFormController())->create([
            'itemtype' => 'Computer',
            'items_id' => 999999999,
        ]);
    }

    public function testCreateRejectsItemInEntityOutsideCurrentAccess(): void
    {
        global $DB;

        $inaccessibleEntityId = random_int(700000, 799999);
        $DB->insert('glpi_entities', [
            'id'           => $inaccessibleEntityId,
            'name'         => 'PHPUnit Movement Entite Inaccessible',
            'completename' => 'PHPUnit Movement Entite Inaccessible',
            'entities_id'  => 0,
            'level'        => 2,
        ]);
        // Jamais ajoutee a $_SESSION['glpiactiveentities'] : meme technique que
        // MaintenanceFormControllerTest::testCreateWithChecklistRejectsItemInEntityOutsideCurrentAccess(),
        // simule un utilisateur qui n'a pas acces a cette entite precise.
        $computer = $this->createTestComputer($inaccessibleEntityId, 'PHPUnit PC Movement Hors Portee');

        $this->expectException(InvalidArgumentException::class);
        (new MovementFormController())->create([
            'itemtype' => 'Computer',
            'items_id' => $computer->getID(),
        ]);
    }

    public function testCreateNormalizesDatetimeLocalSeparator(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit MovementFormController Dates');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC MovementFormController Dates');

        // Format brut d'un <input type="datetime-local"> (separateur 'T', ISO 8601) -
        // le controleur doit le normaliser en ' ' avant l'insertion, voir son propre
        // commentaire sur la compatibilite des colonnes DATETIME/TIMESTAMP.
        $id = (new MovementFormController())->create([
            'itemtype'  => 'Computer',
            'items_id'  => $computer->getID(),
            'date_from' => '2026-08-25T14:30',
        ]);

        $movement = new Movement();
        $movement->getFromDB($id);
        // GLPI's own DB layer normalizes a stored DATETIME back with seconds on read -
        // asserting on the ' ' separator (the actual point of this test) via prefix rather
        // than a full match that would depend on that unrelated round-trip detail.
        $this->assertStringStartsWith('2026-08-25 14:30', $movement->fields['date_from']);
    }
}
