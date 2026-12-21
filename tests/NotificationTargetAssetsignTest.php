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

use GlpiPlugin\Assetsign\NotificationTargetAssetsign;
use GlpiPlugin\Assetsign\Assetsign;
use Notification;

/**
 * Couvre la logique propre au plugin dans NotificationTargetAssetsign : quelle
 * cible (Beneficiaire/Technicien) est proposee pour quel evenement
 * (addAdditionalTargets()), et quelles balises de gabarit sont renseignees
 * (addDataForTemplate()) : jamais couvert par une suite automatisee jusqu'ici
 * (seulement verifie a la main, par reception reelle d'e-mails, cf.
 * TROUBLESHOOTING.md).
 *
 * Volontairement PAS de test de bout en bout jusqu'a la resolution reelle du
 * destinataire (addUserFieldByEmail()/addToRecipientsList()) : cette derniere
 * etape traverse une bonne partie de la tuyauterie interne de
 * NotificationTarget (setEvent(), addAdditionnalUserInfo()...) qui n'est pas
 * du code du plugin : la couverture s'arrete a la frontiere de ce que ce
 * plugin controle reellement.
 */
class NotificationTargetAssetsignTest extends AssetsignTestCase
{
    /** @return array Cibles de type utilisateur (Beneficiaire ET/OU Technicien) proposees pour cet evenement. */
    private function availableUserTargets(NotificationTargetAssetsign $target): array
    {
        return $target->notification_targets_labels[Notification::USER_TYPE] ?? [];
    }

    public function testNewEventTargetsOnlyBeneficiary(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget New');
        $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

        $target = new NotificationTargetAssetsign($entityId, 'new', $assetsign);
        $targets = $this->availableUserTargets($target);

        $this->assertArrayHasKey(NotificationTargetAssetsign::TARGET_BENEFICIARY, $targets);
        $this->assertArrayNotHasKey(NotificationTargetAssetsign::TARGET_TECHNICIAN, $targets);
    }

    public function testExpiringSoonEventTargetsOnlyTechnicianNotBeneficiary(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget ExpiringSoon');
        $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

        $target = new NotificationTargetAssetsign($entityId, 'expiring_soon', $assetsign);
        $targets = $this->availableUserTargets($target);

        // Le beneficiaire recoit deja des relances periodiques pendant la meme
        // fenetre ; lui envoyer aussi expiring_soon (adresse au technicien)
        // ferait doublon, cf. commentaire de addAdditionalTargets().
        $this->assertArrayNotHasKey(NotificationTargetAssetsign::TARGET_BENEFICIARY, $targets);
        $this->assertArrayHasKey(NotificationTargetAssetsign::TARGET_TECHNICIAN, $targets);
    }

    public function testSignedEventTargetsBothBeneficiaryAndTechnician(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget Signed');
        $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED);

        $target = new NotificationTargetAssetsign($entityId, 'signed', $assetsign);
        $targets = $this->availableUserTargets($target);

        $this->assertArrayHasKey(NotificationTargetAssetsign::TARGET_BENEFICIARY, $targets);
        $this->assertArrayHasKey(NotificationTargetAssetsign::TARGET_TECHNICIAN, $targets);
    }

    /**
     * Delegation faite par un tiers : seul le beneficiaire d'origine est
     * informe (le delegue recoit deja l'evenement "delegated").
     */
    public function testDelegatedBeneficiaryEventTargetsOnlyBeneficiary(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget DelegatedBeneficiary');
        $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

        $target = new NotificationTargetAssetsign($entityId, 'delegated_beneficiary', $assetsign);
        $targets = $this->availableUserTargets($target);

        $this->assertArrayHasKey(NotificationTargetAssetsign::TARGET_BENEFICIARY, $targets);
        $this->assertArrayNotHasKey(NotificationTargetAssetsign::TARGET_DELEGATE, $targets);
        $this->assertArrayNotHasKey(NotificationTargetAssetsign::TARGET_TECHNICIAN, $targets);
    }

    public function testEmailFooterIsInTheLanguageOfTheEmail(): void
    {
        $def = \GlpiPlugin\Assetsign\Notification\DefaultNotificationContent::forEvent('new');
        $footers = [
            'fr_FR' => 'Généré automatiquement par GLPI',
            'en_GB' => 'Automatically generated by GLPI',
            'es_ES' => 'Generado automáticamente por GLPI',
            'de_DE' => 'Automatisch von GLPI erstellt',
            'it_IT' => 'Generato automaticamente da GLPI',
            'ru_RU' => 'Автоматически сформировано GLPI',
        ];
        foreach ($footers as $language => $footer) {
            $this->assertStringContainsString($footer, $def[$language]['html'], $language);
        }
    }

    public function testDelegatedBeneficiaryTemplateNeverCarriesTheSigningLink(): void
    {
        $def = \GlpiPlugin\Assetsign\Notification\DefaultNotificationContent::forEvent('delegated_beneficiary');
        foreach (['fr_FR', 'en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'] as $language) {
            $this->assertStringNotContainsString('sign_url', $def[$language]['html'], "Le lien courant est celui du délégué ($language).");
            $this->assertStringContainsString('##assetsign.delegation.by##', $def[$language]['html']);
        }
    }

    public function testAddDataForTemplatePopulatesExpectedTags(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget Data');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC NotifTarget');

        $assetsign = new Assetsign();
        $id = (int) $assetsign->add([
            'entities_id' => $entityId,
            'itemtype'    => 'Computer',
            'items_id'    => $computer->getID(),
            'users_id'    => 2,
            'type'        => Assetsign::TYPE_HANDOVER,
            'status'      => Assetsign::STATUS_SENT,
        ]);
        $assetsign->getFromDB($id);

        $target = new NotificationTargetAssetsign($entityId, 'new', $assetsign);
        $target->addDataForTemplate('new');

        $this->assertSame((string) $id, $target->data['##assetsign.id##']);
        $this->assertSame(Assetsign::getTypes()[Assetsign::TYPE_HANDOVER], $target->data['##assetsign.type##']);
        $this->assertSame('PHPUnit PC NotifTarget', $target->data['##assetsign.item.name##']);
        $this->assertArrayHasKey('##assetsign.user.name##', $target->data);
        $this->assertArrayHasKey('##assetsign.sign_url##', $target->data);
        $this->assertArrayHasKey('##assetsign.deadline##', $target->data);
    }

    /** Issue #376 : lieux du materiel et du beneficiaire dans les e-mails, vides sans lieu. */
    public function testAddDataForTemplateFillsLocationTags(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget Location');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Location');
        $itemLocation = $this->createTestLocation('PHPUnit Item Location 376');
        $userLocation = $this->createTestLocation('PHPUnit User Location 376');
        $computer->update(['id' => $computer->getID(), 'locations_id' => $itemLocation]);
        $usersId = $this->createTestUser('Alex', 'Location', ['locations_id' => $userLocation]);

        $assetsign = new Assetsign();
        $id = (int) $assetsign->add([
            'entities_id' => $entityId,
            'itemtype'    => 'Computer',
            'items_id'    => $computer->getID(),
            'users_id'    => $usersId,
            'type'        => Assetsign::TYPE_HANDOVER,
            'status'      => Assetsign::STATUS_SENT,
        ]);
        $assetsign->getFromDB($id);

        $target = new NotificationTargetAssetsign($entityId, 'new', $assetsign);
        $target->addDataForTemplate('new');
        $this->assertSame('PHPUnit Item Location 376', $target->data['##assetsign.location##']);
        $this->assertSame('PHPUnit User Location 376', $target->data['##assetsign.user.location##']);

        $bare = new Assetsign();
        $bareId = (int) $bare->add([
            'entities_id' => $entityId,
            'itemtype'    => 'Computer',
            'items_id'    => $this->createTestComputer($entityId, 'PHPUnit PC No Location')->getID(),
            'users_id'    => $this->createTestUser('Sam', 'Nowhere'),
            'type'        => Assetsign::TYPE_RETURN,
            'status'      => Assetsign::STATUS_SENT,
        ]);
        $bare->getFromDB($bareId);
        $empty = new NotificationTargetAssetsign($entityId, 'new', $bare);
        $empty->addDataForTemplate('new');
        $this->assertSame('', $empty->data['##assetsign.location##']);
        $this->assertSame('', $empty->data['##assetsign.user.location##']);
    }

    private function addEmail(int $usersId, string $email): void
    {
        global $DB;
        $DB->insert('glpi_useremails', ['users_id' => $usersId, 'email' => $email, 'is_default' => 1, 'is_dynamic' => 0]);
    }

    /** @return list<string> adresses retenues pour la cible donnee */
    private function recipients(NotificationTargetAssetsign $target, int $targetId): array
    {
        $target->setEvent(\NotificationEventMailing::class);
        $target->addSpecificTargets(['items_id' => $targetId], []);
        return array_keys($target->getTargets());
    }

    /** Issue #143 : pendant la contre-signature, la relance va au responsable, pas au beneficiaire. */
    public function testReminderAndExpiryGoToTheCosignerWhileTheCountersignatureIsAwaited(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget Cosign');
        $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_AWAITING_COSIGNATURE);

        $reminder = $this->availableUserTargets(new NotificationTargetAssetsign($entityId, 'reminder', $assetsign));
        $this->assertArrayHasKey(NotificationTargetAssetsign::TARGET_COSIGNER, $reminder);
        $this->assertArrayNotHasKey(NotificationTargetAssetsign::TARGET_BENEFICIARY, $reminder);

        $expired = $this->availableUserTargets(new NotificationTargetAssetsign($entityId, 'expired', $assetsign));
        $this->assertArrayHasKey(NotificationTargetAssetsign::TARGET_COSIGNER, $expired);
        $this->assertArrayHasKey(NotificationTargetAssetsign::TARGET_TECHNICIAN, $expired);

        $sent = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
        $this->assertArrayNotHasKey(
            NotificationTargetAssetsign::TARGET_COSIGNER,
            $this->availableUserTargets(new NotificationTargetAssetsign($entityId, 'reminder', $sent))
        );
        $this->assertArrayHasKey(
            NotificationTargetAssetsign::TARGET_COSIGNER,
            $this->availableUserTargets(new NotificationTargetAssetsign($entityId, 'cosignature_requested', $sent))
        );
    }

    /** Chaque cible du plugin est resolue vers l'adresse de la personne portee par la fiche. */
    public function testEachPluginTargetIsResolvedToTheMatchingPerson(): void
    {
        global $DB;
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget Recipients');
        $people = [
            'users_id'           => ['Bea', 'Beneficiaire', NotificationTargetAssetsign::TARGET_BENEFICIARY],
            'users_id_tech'      => ['Theo', 'Technicien', NotificationTargetAssetsign::TARGET_TECHNICIAN],
            'delegated_users_id' => ['Dina', 'Deleguee', NotificationTargetAssetsign::TARGET_DELEGATE],
            'cosigner_users_id'  => ['Remi', 'Responsable', NotificationTargetAssetsign::TARGET_COSIGNER],
        ];
        $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED);
        $emails = [];
        foreach ($people as $field => [$firstname, $realname]) {
            $usersId = $this->createTestUser($firstname, $realname);
            $emails[$field] = strtolower($firstname) . '.' . strtolower($realname) . '@example.com';
            $this->addEmail($usersId, $emails[$field]);
            $DB->update(Assetsign::getTable(), [$field => $usersId], ['id' => $assetsign->getID()]);
        }
        $assetsign->getFromDB($assetsign->getID());

        foreach ($people as $field => [, , $targetId]) {
            $target = new NotificationTargetAssetsign($entityId, 'signed', $assetsign);
            $this->assertSame([$emails[$field]], $this->recipients($target, $targetId), $field);
        }

        $target = new NotificationTargetAssetsign($entityId, 'signed', $assetsign);
        $target->addDataForTemplate('signed');
        $this->assertStringContainsString('Responsable', $target->data['##assetsign.cosigner.name##']);
        $this->assertStringContainsString('Deleguee', $target->data['##assetsign.delegate.name##']);
    }

    public function testNoRecipientWithoutUserUnknownUserOrAddress(): void
    {
        global $DB;
        $entityId = $this->createTestEntity(0, 'PHPUnit NotifTarget NoRecipient');
        $assetsign = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SIGNED, $this->createTestUser('Sans', 'Adresse'));
        $DB->update(Assetsign::getTable(), ['users_id_tech' => 0, 'cosigner_users_id' => 999999999], ['id' => $assetsign->getID()]);
        $assetsign->getFromDB($assetsign->getID());

        $this->assertSame([], $this->recipients(new NotificationTargetAssetsign($entityId, 'signed', $assetsign), NotificationTargetAssetsign::TARGET_BENEFICIARY), 'sans e-mail');
        $this->assertSame([], $this->recipients(new NotificationTargetAssetsign($entityId, 'signed', $assetsign), NotificationTargetAssetsign::TARGET_TECHNICIAN), 'aucun technicien');
        $this->assertSame([], $this->recipients(new NotificationTargetAssetsign($entityId, 'signed', $assetsign), NotificationTargetAssetsign::TARGET_COSIGNER), 'utilisateur supprime');
    }

    /** @return array<string, int> */
    private function installedNotifications(): array
    {
        global $DB;
        $ids = [];
        foreach ($DB->request(['FROM' => Notification::getTable(), 'WHERE' => ['itemtype' => Assetsign::class]]) as $row) {
            $ids[(string) $row['event']] = (int) $row['id'];
        }
        return $ids;
    }

    /** @return list<int> */
    private function targetsOf(int $notificationsId): array
    {
        global $DB;
        $ids = array_map('intval', array_column(iterator_to_array($DB->request([
            'FROM' => \NotificationTarget::getTable(), 'WHERE' => ['notifications_id' => $notificationsId],
        ]), false), 'items_id'));
        sort($ids);
        return $ids;
    }

    /**
     * Mise a jour d'une installation existante : la traduction manquante est ajoutee, l'ancienne
     * cible native "technicien en charge" est remplacee par la cible du plugin, sans doublon.
     */
    public function testReinstallRepairsMissingTranslationAndLegacyTechnicianTarget(): void
    {
        global $DB;
        NotificationTargetAssetsign::install();
        $notifications = $this->installedNotifications();

        $link = $DB->request(['FROM' => \Notification_NotificationTemplate::getTable(), 'WHERE' => ['notifications_id' => $notifications['new']]])->current();
        $templatesId = (int) $link['notificationtemplates_id'];
        $DB->delete(\NotificationTemplateTranslation::getTable(), ['notificationtemplates_id' => $templatesId, 'language' => 'de_DE']);
        $DB->delete(\NotificationTarget::getTable(), ['notifications_id' => $notifications['signed']]);
        $DB->insert(\NotificationTarget::getTable(), ['notifications_id' => $notifications['signed'], 'type' => Notification::USER_TYPE, 'items_id' => Notification::ITEM_TECH_IN_CHARGE]);

        NotificationTargetAssetsign::install();
        NotificationTargetAssetsign::install();

        $this->assertSame($notifications, $this->installedNotifications(), 'aucune notification recreee');
        $this->assertSame(1, countElementsInTable(\NotificationTemplateTranslation::getTable(), ['notificationtemplates_id' => $templatesId, 'language' => 'de_DE']));
        $this->assertSame([NotificationTargetAssetsign::TARGET_TECHNICIAN], $this->targetsOf($notifications['signed']));
    }

    public function testUninstallThenInstallRecreatesEveryEventWithItsTargets(): void
    {
        NotificationTargetAssetsign::uninstall();
        $this->assertSame([], $this->installedNotifications());
        NotificationTargetAssetsign::uninstall(); // rien a supprimer : sans erreur

        NotificationTargetAssetsign::install();
        $notifications = $this->installedNotifications();
        $this->assertEqualsCanonicalizing(array_keys((new NotificationTargetAssetsign())->getEvents()), array_keys($notifications));

        $b = NotificationTargetAssetsign::TARGET_BENEFICIARY;
        $t = NotificationTargetAssetsign::TARGET_TECHNICIAN;
        $expected = [
            'new'                   => [$b],
            'signed'                => [$b, $t],
            'expiring_soon'         => [$t],
            'delegated'             => [NotificationTargetAssetsign::TARGET_DELEGATE],
            'cosignature_requested' => [NotificationTargetAssetsign::TARGET_COSIGNER],
            'draft_pending'         => [$t],
            'loan_due'              => [$b, $t],
        ];
        foreach ($expected as $event => $targets) {
            sort($targets);
            $this->assertSame($targets, $this->targetsOf($notifications[$event]), $event);
        }
        global $DB;
        $link = $DB->request(['FROM' => \Notification_NotificationTemplate::getTable(), 'WHERE' => ['notifications_id' => $notifications['new']]])->current();
        $languages = array_column(iterator_to_array($DB->request([
            'FROM' => \NotificationTemplateTranslation::getTable(), 'WHERE' => ['notificationtemplates_id' => $link['notificationtemplates_id']],
        ]), false), 'language');
        $this->assertEqualsCanonicalizing(['', 'en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU', 'fr_FR', 'fr_BE', 'fr_CA'], $languages, 'anglais par defaut (#473), francais et cinq traductions');
    }
}
