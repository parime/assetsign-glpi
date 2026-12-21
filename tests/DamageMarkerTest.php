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

use GlpiPlugin\Assetsign\DamageMarker;
use GlpiPlugin\Assetsign\Maintenance;
use GlpiPlugin\Assetsign\Assetsign;

/**
 * Couvre les reperes d'etat des lieux visuel : CRUD direct (addMarker/
 * updateMarker/deleteMarker), le controle d'appartenance a la bonne assetsign
 * (securite : un id devine ne doit pas permettre de toucher au repere d'une
 * AUTRE assetsign), le contrat POST partage par front/damagemarker.php et
 * front/sign.php (handleMutationRequest()), et l'enregistrement en bloc des
 * marqueurs d'une fiche de maintenance (createMarkersForMaintenance() -
 * chemin distinct, jamais par AJAX, cf. Maintenance.php) en verifiant au
 * passage l'isolation entre les deux types de fiche parente.
 */
class DamageMarkerTest extends AssetsignTestCase
{
    public function testAddMarkerThenGetForAssetsignReturnsIt(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Add');
        $assetsign = $this->createBareAssetsign($entityId);

        $id = DamageMarker::addMarker($assetsign->getID(), 1, 42.5, 17.25, 'Rayure sur le capot', DamageMarker::SEVERITY_MAJOR);

        $this->assertGreaterThan(0, $id);
        $markers = DamageMarker::getForAssetsign($assetsign->getID());
        $this->assertCount(1, $markers);
        $this->assertSame(1, (int) $markers[0]['view_index']);
        $this->assertSame('Rayure sur le capot', $markers[0]['description']);
        $this->assertSame(DamageMarker::SEVERITY_MAJOR, (int) $markers[0]['severity']);
    }

    public function testUpdateMarkerChangesPositionAndDescription(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Update');
        $assetsign = $this->createBareAssetsign($entityId);
        $id = DamageMarker::addMarker($assetsign->getID(), 0, 10.0, 10.0, 'Avant', DamageMarker::SEVERITY_MINOR);

        $success = DamageMarker::updateMarker($id, $assetsign->getID(), [
            'x_percent'   => 55.0,
            'y_percent'   => 60.0,
            'description' => 'Apres deplacement',
            'severity'    => DamageMarker::SEVERITY_MAJOR,
        ]);

        $this->assertTrue($success);
        $markers = DamageMarker::getForAssetsign($assetsign->getID());
        $this->assertSame('55.00', $markers[0]['x_percent']);
        $this->assertSame('Apres deplacement', $markers[0]['description']);
        $this->assertSame(DamageMarker::SEVERITY_MAJOR, (int) $markers[0]['severity']);
    }

    public function testUpdateMarkerRejectsMarkerBelongingToAnotherAssetsign(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker CrossOwner');
        $assetsignA = $this->createBareAssetsign($entityId);
        $assetsignB = $this->createBareAssetsign($entityId);
        $id = DamageMarker::addMarker($assetsignA->getID(), 0, 10.0, 10.0, 'Appartient a A', DamageMarker::SEVERITY_MINOR);

        // On tente de modifier ce repere en pretendant agir pour la remise B :
        // doit echouer, sans quoi un id devine permettrait de modifier le
        // repere d'une remise qu'on ne devrait pas pouvoir toucher.
        $success = DamageMarker::updateMarker($id, $assetsignB->getID(), ['description' => 'Detourne']);

        $this->assertFalse($success);
        $unchanged = DamageMarker::getForAssetsign($assetsignA->getID());
        $this->assertSame('Appartient a A', $unchanged[0]['description'], "Le repere de la remise A ne doit pas avoir ete modifie par un appel se reclamant de B.");
    }

    public function testDeleteMarkerRejectsMarkerBelongingToAnotherAssetsign(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker CrossDelete');
        $assetsignA = $this->createBareAssetsign($entityId);
        $assetsignB = $this->createBareAssetsign($entityId);
        $id = DamageMarker::addMarker($assetsignA->getID(), 0, 10.0, 10.0, 'A proteger', DamageMarker::SEVERITY_MINOR);

        $success = DamageMarker::deleteMarker($id, $assetsignB->getID());

        $this->assertFalse($success);
        $this->assertCount(1, DamageMarker::getForAssetsign($assetsignA->getID()), 'Le repere de A doit toujours exister.');
    }

    public function testDeleteMarkerRemovesItForItsOwnAssetsign(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Delete');
        $assetsign = $this->createBareAssetsign($entityId);
        $id = DamageMarker::addMarker($assetsign->getID(), 0, 10.0, 10.0, 'A supprimer', DamageMarker::SEVERITY_MINOR);

        $success = DamageMarker::deleteMarker($id, $assetsign->getID());

        $this->assertTrue($success);
        $this->assertCount(0, DamageMarker::getForAssetsign($assetsign->getID()));
    }

    public function testViewLabelsCoverEveryReferenceView(): void
    {
        // Issue #208 : le PDF utilise desormais les libelles traduits, rendus dans la langue du
        // beneficiaire (cf. PdfLanguageTest) : il en faut un par vue de reference.
        $this->assertSame(range(0, DamageMarker::VIEW_COUNT - 1), array_keys(DamageMarker::getViewLabels()));
    }

    public function testHandleMutationRequestRejectsInvalidViewIndex(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker InvalidView');
        $assetsign = $this->createBareAssetsign($entityId);

        $result = DamageMarker::handleMutationRequest($assetsign, [
            'add'         => '1',
            'view_index'  => DamageMarker::VIEW_COUNT, // hors bornes (0..VIEW_COUNT-1)
            'x'           => 10,
            'y'           => 10,
            'description' => '',
        ]);

        $this->assertFalse($result['success']);
        $this->assertCount(0, DamageMarker::getForAssetsign($assetsign->getID()));
    }

    public function testHandleMutationRequestReturnsFailureForUnknownAction(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker UnknownAction');
        $assetsign = $this->createBareAssetsign($entityId);

        $result = DamageMarker::handleMutationRequest($assetsign, []);

        $this->assertFalse($result['success']);
        $this->assertArrayHasKey('error', $result);
    }

    public function testHandleMutationRequestAddRegeneratesUnsignedPdf(): void
    {
        // Seul test de ce fichier a passer par createManual() (vrai PDF) : verifie
        // le vrai bug corrige par le passe (un repere ajoute via ce point d'entree
        // n'apparaissait jamais sur la vraie fiche PDF, cf. TROUBLESHOOTING.md) : a savoir que
        // handleMutationRequest() declenche bien refreshDamageAnnotationPdf().
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Regenerate');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC DamageMarker');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $documentBefore = (int) $assetsign->fields['document_id_unsigned'];

        $result = DamageMarker::handleMutationRequest($assetsign, [
            'add'         => '1',
            'view_index'  => 0,
            'x'           => 20,
            'y'           => 30,
            'description' => 'Test regeneration PDF',
            'severity'    => DamageMarker::SEVERITY_MINOR,
        ]);

        $this->assertTrue($result['success']);
        $assetsign->getFromDB($assetsign->getID());
        $documentAfter = (int) $assetsign->fields['document_id_unsigned'];

        $this->assertGreaterThan(0, $documentAfter);
        $this->assertNotSame($documentBefore, $documentAfter, "Le PDF non signe doit avoir ete regenere (nouveau Document) apres l'ajout d'un repere.");
    }

    public function testHandleMutationRequestUpdatesThenDeletesAMarkerOfItsOwnSheet(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Mutation');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC DamageMarker Mutation');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $id = DamageMarker::addMarker($assetsign->getID(), 2, 10.0, 10.0, 'Avant', DamageMarker::SEVERITY_MINOR);

        $updated = DamageMarker::handleMutationRequest($assetsign, [
            'update'      => '1',
            'id'          => $id,
            'x'           => '33.5',
            'y'           => '66.25',
            'description' => 'Fissure de l\'écran',
            'severity'    => DamageMarker::SEVERITY_MAJOR,
        ]);
        $this->assertSame(['success' => true], $updated);
        $markers = DamageMarker::getForAssetsign($assetsign->getID());
        $this->assertCount(1, $markers);
        $this->assertEqualsWithDelta(33.5, (float) $markers[0]['x_percent'], 0.001);
        $this->assertEqualsWithDelta(66.25, (float) $markers[0]['y_percent'], 0.001);
        $this->assertSame('Fissure de l\'écran', $markers[0]['description']);
        $this->assertSame(DamageMarker::SEVERITY_MAJOR, (int) $markers[0]['severity']);

        $partial = DamageMarker::handleMutationRequest($assetsign, ['update' => '1', 'id' => $id, 'x' => '90']);
        $this->assertTrue($partial['success'], 'Sans y, la position est laissée telle quelle.');
        $this->assertEqualsWithDelta(33.5, (float) DamageMarker::getForAssetsign($assetsign->getID())[0]['x_percent'], 0.001);

        $this->assertSame(['success' => true], DamageMarker::handleMutationRequest($assetsign, ['delete' => '1', 'id' => $id]));
        $this->assertSame([], DamageMarker::getForAssetsign($assetsign->getID()));
    }

    public function testHandleMutationRequestRefusesAMarkerOfAnotherSheet(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Mutation Autre');
        $owner = $this->createBareAssetsign($entityId);
        $intruder = $this->createBareAssetsign($entityId);
        $id = DamageMarker::addMarker($owner->getID(), 0, 10.0, 10.0, 'Rayure', DamageMarker::SEVERITY_MINOR);

        $this->assertSame(['success' => false], DamageMarker::handleMutationRequest($intruder, ['update' => '1', 'id' => $id, 'description' => 'Piratage']));
        $this->assertSame(['success' => false], DamageMarker::handleMutationRequest($intruder, ['delete' => '1', 'id' => $id]));
        $this->assertSame('Rayure', DamageMarker::getForAssetsign($owner->getID())[0]['description']);
    }

    public function testPhoneUsesItsOwnReferenceViews(): void
    {
        $phone = DamageMarker::getViewImageFilenames('Phone');
        $this->assertSame([0, 1, 2], array_keys($phone));
        $this->assertSame([], array_intersect($phone, DamageMarker::getViewImageFilenames('Computer')), 'Un téléphone ne reprend pas les photos d\'ordinateur.');
        $this->assertSame(DamageMarker::getViewImageFilenames('Computer'), DamageMarker::getViewImageFilenames('Monitor'));
    }

    public function testCreateMarkersForMaintenancePersistsAllValidMarkers(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Maintenance');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC DamageMarker Maintenance');
        $maintenanceId = Maintenance::createWithChecklist('Computer', $computer->getID(), $entityId, [], '');

        DamageMarker::createMarkersForMaintenance($maintenanceId, [
            ['view_index' => 0, 'x' => 12.5, 'y' => 87.0, 'description' => 'Vue arrière abîmée', 'severity' => DamageMarker::SEVERITY_MAJOR],
            ['view_index' => 2, 'x' => 50.0, 'y' => 50.0, 'description' => '', 'severity' => DamageMarker::SEVERITY_MINOR],
        ]);

        $markers = DamageMarker::getForMaintenance($maintenanceId);
        $this->assertCount(2, $markers);
        $this->assertSame(0, (int) $markers[0]['view_index']);
        $this->assertSame('Vue arrière abîmée', $markers[0]['description']);
        $this->assertSame(DamageMarker::SEVERITY_MAJOR, (int) $markers[0]['severity']);
        $this->assertSame(2, (int) $markers[1]['view_index']);
    }

    public function testCreateMarkersForMaintenanceIgnoresInvalidViewIndex(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Maintenance Invalid');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC DamageMarker Maintenance Invalid');
        $maintenanceId = Maintenance::createWithChecklist('Computer', $computer->getID(), $entityId, [], '');

        DamageMarker::createMarkersForMaintenance($maintenanceId, [
            ['view_index' => DamageMarker::VIEW_COUNT, 'x' => 10, 'y' => 10, 'description' => 'Hors bornes', 'severity' => 0],
            ['view_index' => -1, 'x' => 10, 'y' => 10, 'description' => 'Negatif', 'severity' => 0],
        ]);

        $this->assertCount(0, DamageMarker::getForMaintenance($maintenanceId), "Un view_index hors bornes ne doit jamais etre enregistre.");
    }

    public function testCreateMarkersForMaintenanceClampsCoordinatesAndSeverity(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Maintenance Clamp');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC DamageMarker Maintenance Clamp');
        $maintenanceId = Maintenance::createWithChecklist('Computer', $computer->getID(), $entityId, [], '');

        DamageMarker::createMarkersForMaintenance($maintenanceId, [
            ['view_index' => 0, 'x' => -10, 'y' => 150, 'description' => '', 'severity' => 99],
        ]);

        $markers = DamageMarker::getForMaintenance($maintenanceId);
        $this->assertSame('0.00', $markers[0]['x_percent'], 'Une coordonnee negative doit etre ramenee a 0.');
        $this->assertSame('100.00', $markers[0]['y_percent'], 'Une coordonnee superieure a 100 doit etre ramenee a 100.');
        $this->assertSame(DamageMarker::SEVERITY_MINOR, (int) $markers[0]['severity'], 'Une gravite invalide doit se replier sur SEVERITY_MINOR.');
    }

    public function testMaintenanceAndAssetsignMarkersAreIsolatedFromEachOther(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit DamageMarker Isolation');
        $assetsign = $this->createBareAssetsign($entityId);
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC DamageMarker Isolation');
        $maintenanceId = Maintenance::createWithChecklist('Computer', $computer->getID(), $entityId, [], '');

        DamageMarker::addMarker($assetsign->getID(), 0, 10, 10, 'Marqueur assetsign', DamageMarker::SEVERITY_MINOR);
        DamageMarker::createMarkersForMaintenance($maintenanceId, [
            ['view_index' => 0, 'x' => 20, 'y' => 20, 'description' => 'Marqueur maintenance', 'severity' => 0],
        ]);

        $assetsignMarkers = DamageMarker::getForAssetsign($assetsign->getID());
        $maintenanceMarkers = DamageMarker::getForMaintenance($maintenanceId);

        $this->assertCount(1, $assetsignMarkers);
        $this->assertCount(1, $maintenanceMarkers);
        $this->assertSame('Marqueur assetsign', $assetsignMarkers[0]['description']);
        $this->assertSame('Marqueur maintenance', $maintenanceMarkers[0]['description']);
    }
}
