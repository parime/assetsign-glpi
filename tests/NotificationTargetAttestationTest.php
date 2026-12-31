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
use GlpiPlugin\Assetsign\NotificationTargetAttestation;
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Notifications des attestations de détention et des chartes (issues #158, #204) : destinataires
 * (personne qui atteste, auteur de la campagne), balises des modèles, installation et
 * désinstallation des notifications.
 */
final class NotificationTargetAttestationTest extends AssetsignTestCase
{
   private const EVENTS = ['attestation_invitation', 'attestation_reminder', 'attestation_discrepancy', 'charter_invitation', 'charter_reminder', 'terms_invitation', 'terms_reminder', 'office_invitation', 'office_reminder', 'office_discrepancy'];

   private function addEmail(int $usersId, string $email): void {
       global $DB;
       $DB->insert('glpi_useremails', ['users_id' => $usersId, 'email' => $email, 'is_default' => 1, 'is_dynamic' => 0]);
   }

   /**
    * Campagne et attestation écrites directement (sans Campaign::launch(), qui enverrait les invitations).
    *
    * @param list<array{type_label: string, name: string, serial: string}> $items
    */
   private function attestation(int $holderId, int $ownerId, array $items, array $extra = []): Attestation {
       $entityId = $this->createTestEntity(0, 'PHPUnit Notif Attestation ' . random_int(1000, 9999));
       $campaign = new Campaign();
       $campaignId = (int) $campaign->add([
           'name'          => 'PHPUnit campagne notif',
           'entities_id'   => $entityId,
           'users_id'      => $ownerId,
           'date_deadline' => '2031-03-15',
           'status'        => CampaignLogic::CAMPAIGN_OPEN,
       ]);
       $attestation = new Attestation();
       $id = (int) $attestation->add(array_merge([
           'plugin_assetsign_campaigns_id' => $campaignId,
           'users_id'                      => $holderId,
           'entities_id'                   => $entityId,
           'status'                        => CampaignLogic::ATTESTATION_PENDING,
           'items'                         => json_encode($items),
       ], $extra));
       $attestation->getFromDB($id);
       return $attestation;
   }

   /** @return list<string> adresses retenues pour la cible donnée */
   private function recipients(NotificationTargetAttestation $target, int $targetId): array {
       $target->setEvent(\NotificationEventMailing::class);
       $target->addSpecificTargets(['items_id' => $targetId], []);
       return array_keys($target->getTargets());
   }

   public function testEveryEventHasALabelAndBothTargetsAreOffered(): void {
       $attestation = $this->attestation(2, 2, []);
       $target = new NotificationTargetAttestation(0, 'attestation_invitation', $attestation);

       $this->assertSame(self::EVENTS, array_keys($target->getEvents()));
       foreach ($target->getEvents() as $label) {
           $this->assertNotSame('', $label);
       }
       $users = $target->notification_targets_labels[Notification::USER_TYPE] ?? [];
       $this->assertArrayHasKey(NotificationTargetAttestation::TARGET_HOLDER, $users);
       $this->assertArrayHasKey(NotificationTargetAttestation::TARGET_CAMPAIGN_OWNER, $users);
   }

   public function testHolderAndCampaignOwnerAreResolvedToTheirOwnAddress(): void {
       $holder = $this->createTestUser('Hugo', 'Detenteur');
       $owner = $this->createTestUser('Olga', 'Gestionnaire', ['language' => 'de_DE']);
       $this->addEmail($holder, 'hugo.detenteur@example.com');
       $this->addEmail($owner, 'olga.gestionnaire@example.com');
       $attestation = $this->attestation($holder, $owner, []);

       $toHolder = new NotificationTargetAttestation(0, 'attestation_invitation', $attestation);
       $this->assertSame(['hugo.detenteur@example.com'], $this->recipients($toHolder, NotificationTargetAttestation::TARGET_HOLDER));

       $toOwner = new NotificationTargetAttestation(0, 'attestation_discrepancy', $attestation);
       $this->assertSame(['olga.gestionnaire@example.com'], $this->recipients($toOwner, NotificationTargetAttestation::TARGET_CAMPAIGN_OWNER));
       $this->assertSame('de_DE', $toOwner->getTargets()['olga.gestionnaire@example.com']['language'], 'e-mail dans la langue du destinataire');
   }

   public function testNobodyIsAddedWithoutAddressUnknownUserOrUnknownTarget(): void {
       $withoutEmail = $this->createTestUser('Nina', 'Sansadresse');
       $attestation = $this->attestation($withoutEmail, 999999999, []);

       $this->assertSame([], $this->recipients(new NotificationTargetAttestation(0, 'attestation_reminder', $attestation), NotificationTargetAttestation::TARGET_HOLDER), 'sans e-mail : page « Mes documents à signer »');
       $this->assertSame([], $this->recipients(new NotificationTargetAttestation(0, 'attestation_discrepancy', $attestation), NotificationTargetAttestation::TARGET_CAMPAIGN_OWNER), 'auteur de campagne inexistant');
       $this->assertSame([], $this->recipients(new NotificationTargetAttestation(0, 'attestation_reminder', $attestation), 424242), 'cible étrangère au plugin');
   }

   public function testTemplateDataDescribesTheCampaignAndEveryHeldItem(): void {
       $holder = $this->createTestUser('Paul', 'Porteur');
       $attestation = $this->attestation($holder, 2, [
           ['itemtype' => 'Computer', 'items_id' => 1, 'type_label' => 'Ordinateur', 'name' => 'PHPUnit PC-001', 'serial' => 'SN-001'],
           ['itemtype' => 'Monitor', 'items_id' => 2, 'type_label' => 'Écran', 'name' => 'PHPUnit ECRAN-7', 'serial' => ''],
       ], ['comment' => 'Écran absent du bureau', 'tickets_id' => 4321]);

       $target = new NotificationTargetAttestation(0, 'attestation_discrepancy', $attestation);
       $target->addDataForTemplate('attestation_discrepancy');

       $this->assertSame(\GlpiPlugin\Assetsign\Notification\PluginNotifications::shortLabel($target->getEvents()['attestation_discrepancy']), $target->data['##attestation.action##']);
       $this->assertSame('PHPUnit campagne notif', $target->data['##attestation.campaign##']);
       $this->assertSame(\Html::convDate('2031-03-15'), $target->data['##attestation.deadline##']);
       $this->assertSame('2', $target->data['##attestation.count##']);
       $this->assertStringEndsWith('/plugins/assetsign/front/attestation.form.php?id=' . $attestation->getID(), $target->data['##attestation.url##']);
       $this->assertSame('Écran absent du bureau', $target->data['##attestation.comment##']);
       $this->assertSame('4321', $target->data['##attestation.ticket##']);
       $this->assertStringContainsString('Porteur', $target->data['##attestation.user##']);
       $this->assertSame([
           ['##item.type##' => Assetsign::getItemtypeLabel('Computer'), '##item.name##' => 'PHPUnit PC-001', '##item.serial##' => 'SN-001'],
           ['##item.type##' => Assetsign::getItemtypeLabel('Monitor'), '##item.name##' => 'PHPUnit ECRAN-7', '##item.serial##' => ''],
       ], $target->data['items']);
       // Libellés des balises (##lang.attestation.campaign##...) disponibles pour les modèles.
       $this->assertArrayHasKey('##lang.attestation.campaign##', $target->data);
   }

   public function testWithoutTicketTheTicketTagStaysEmpty(): void {
       $attestation = $this->attestation(2, 2, []);
       $target = new NotificationTargetAttestation(0, 'attestation_invitation', $attestation);
       $target->addDataForTemplate('attestation_invitation');

       $this->assertSame('', $target->data['##attestation.ticket##']);
       $this->assertSame('0', $target->data['##attestation.count##']);
       $this->assertSame([], $target->data['items']);
   }

   /** @return array<string, int> événement => identifiant de notification */
   private function installedNotifications(): array {
       global $DB;
       $ids = [];
       foreach ($DB->request(['FROM' => Notification::getTable(), 'WHERE' => ['itemtype' => Attestation::class]]) as $row) {
           $ids[(string) $row['event']] = (int) $row['id'];
       }
       return $ids;
   }

   public function testUninstallRemovesEverythingAndInstallRecreatesEachNotificationOnce(): void {
       global $DB;

       NotificationTargetAttestation::uninstall();
       $this->assertSame([], $this->installedNotifications());
       $this->assertSame(0, countElementsInTable(NotificationTemplate::getTable(), ['itemtype' => Attestation::class]));

       NotificationTargetAttestation::install();
       NotificationTargetAttestation::install(); // idempotent : rien en double

       $notifications = $this->installedNotifications();
       $this->assertEqualsCanonicalizing(self::EVENTS, array_keys($notifications));
       $this->assertSame(10, countElementsInTable(NotificationTemplate::getTable(), ['itemtype' => Attestation::class]));

       $expectedTargets = [
           'attestation_invitation'  => NotificationTargetAttestation::TARGET_HOLDER,
           'attestation_reminder'    => NotificationTargetAttestation::TARGET_HOLDER,
           'attestation_discrepancy' => NotificationTargetAttestation::TARGET_CAMPAIGN_OWNER,
           'charter_invitation'      => NotificationTargetAttestation::TARGET_HOLDER,
           'charter_reminder'        => NotificationTargetAttestation::TARGET_HOLDER,
           'terms_invitation'        => NotificationTargetAttestation::TARGET_HOLDER,
           'terms_reminder'          => NotificationTargetAttestation::TARGET_HOLDER,
           'office_invitation'       => NotificationTargetAttestation::TARGET_HOLDER,
           'office_reminder'         => NotificationTargetAttestation::TARGET_HOLDER,
           'office_discrepancy'      => NotificationTargetAttestation::TARGET_CAMPAIGN_OWNER,
       ];
       foreach ($expectedTargets as $event => $targetId) {
           $targets = array_map('intval', array_column(iterator_to_array($DB->request([
               'FROM' => NotificationTarget::getTable(), 'WHERE' => ['notifications_id' => $notifications[$event]],
           ]), false), 'items_id'));
           $this->assertSame([$targetId], $targets, $event);

           $link = $DB->request(['FROM' => Notification_NotificationTemplate::getTable(), 'WHERE' => ['notifications_id' => $notifications[$event]]])->current();
           $this->assertSame(Notification_NotificationTemplate::MODE_MAIL, $link['mode']);
           $languages = array_column(iterator_to_array($DB->request([
               'FROM' => NotificationTemplateTranslation::getTable(), 'WHERE' => ['notificationtemplates_id' => $link['notificationtemplates_id']],
           ]), false), 'language');
           $this->assertEqualsCanonicalizing(['', 'en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU', 'fr_FR', 'fr_BE', 'fr_CA'], $languages, $event);
       }

       $translation = $DB->request([
           'FROM'  => NotificationTemplateTranslation::getTable(),
           'WHERE' => ['notificationtemplates_id' => $DB->request(['FROM' => Notification_NotificationTemplate::getTable(), 'WHERE' => ['notifications_id' => $notifications['attestation_invitation']]])->current()['notificationtemplates_id'], 'language' => 'en_GB'],
       ])->current();
       $this->assertStringContainsString('##attestation.url##', $translation['content_html']);
       $this->assertStringNotContainsString('<', $translation['content_text'], 'version texte sans balise HTML');
   }
}
