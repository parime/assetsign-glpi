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
use GlpiPlugin\Assetsign\Reminder;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Token;
use RuntimeException;

/**
 * Couvre la logique de relance/expiration/alerte automatiques (runReminders(),
 * runExpiration(), runExpiryWarnings()) : de la logique de dates fragile, deja
 * source d'un bug reel par le passe (resolution de config globale au lieu de
 * par-assetsign, cf. TROUBLESHOOTING.md), jamais verifiee par une suite automatisee jusqu'ici.
 */
class AssetsignCronTest extends AssetsignTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Ces methodes parcourent TOUTE la table sans filtre d'entite : sans ce
        // nettoyage, d'anciennes assetsigns de tests manuels deja presentes en
        // base fausseraient les comptes retournes par chaque test.
        $this->clearAwaitingSignatureAssetsigns();
    }

    public function testRunRemindersSendsWhenDelayElapsed(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Reminder Due');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Reminder Due');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($assetsign, 4); // delai par defaut : 1ere relance a J+3

        $count = Assetsign::runReminders();

        $this->assertSame(1, $count);
        $assetsign->getFromDB($assetsign->getID());
        $this->assertSame(1, (int) $assetsign->fields['reminder_count']);
        $this->assertSame(1, Reminder::countForAssetsign($assetsign->getID()));
    }

    public function testRunRemindersSkipsWhenNotYetDue(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Reminder NotDue');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Reminder NotDue');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($assetsign, 1); // 1ere relance due a J+3, pas encore atteinte

        $count = Assetsign::runReminders();

        $this->assertSame(0, $count);
        $assetsign->getFromDB($assetsign->getID());
        $this->assertSame(0, (int) $assetsign->fields['reminder_count']);
    }

    public function testRunRemindersRespectsMaxRemindersLimit(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Reminder MaxReached');
        Config::upsertForEntity($entityId, ['max_reminders' => 1]);

        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Reminder MaxReached');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $assetsign->update(['id' => $assetsign->getID(), 'reminder_count' => 1]);
        $this->backdateSentDate($assetsign, 30); // tres largement au-dela de tout delai

        $count = Assetsign::runReminders();

        $this->assertSame(0, $count, 'max_reminders=1 deja atteint : aucune relance supplementaire ne doit partir.');
    }

    public function testRunExpirationExpiresAssetsignBeyondValidity(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Expiration Due');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Expiration Due');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($assetsign, 31); // validite par defaut : 30 jours

        $count = Assetsign::runExpiration();

        $this->assertSame(1, $count);
        $assetsign->getFromDB($assetsign->getID());
        $this->assertSame(Assetsign::STATUS_EXPIRED, (int) $assetsign->fields['status']);
        $this->assertNotEmpty($assetsign->fields['date_expired']);
        $this->assertNull(Token::getExpiryForAssetsign($assetsign->getID()), 'Le jeton doit avoir ete invalide par expiration.');
    }

    public function testRunExpirationLeavesRecentAssetsignUntouched(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Expiration NotYet');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Expiration NotYet');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($assetsign, 5);

        $count = Assetsign::runExpiration();

        $this->assertSame(0, $count);
        $assetsign->getFromDB($assetsign->getID());
        $this->assertSame(Assetsign::STATUS_SENT, (int) $assetsign->fields['status']);
    }

    public function testRunExpiryWarningsMarksSentWithinWindow(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Warning Window');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Warning Window');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        // Fenetre par defaut : [validite(30) - alerte(3), validite(30)] = [27, 30].
        $this->backdateSentDate($assetsign, 28);

        $count = Assetsign::runExpiryWarnings();

        $this->assertSame(1, $count);
        $assetsign->getFromDB($assetsign->getID());
        $this->assertSame(1, (int) $assetsign->fields['expiry_warning_sent']);
    }

    public function testRunExpiryWarningsSkipsAlreadyNotifiedAssetsign(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Warning AlreadySent');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Warning AlreadySent');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($assetsign, 28);
        $assetsign->update(['id' => $assetsign->getID(), 'expiry_warning_sent' => 1]);

        $count = Assetsign::runExpiryWarnings();

        $this->assertSame(0, $count, "Une remise deja notifiee ne doit pas l'etre une deuxieme fois.");
    }

    public function testRunExpiryWarningsDisabledForEntityIsSkipped(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Warning Disabled');
        Config::upsertForEntity($entityId, ['expiry_warning_days' => 0]);

        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Warning Disabled');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($assetsign, 28);

        $count = Assetsign::runExpiryWarnings();

        $this->assertSame(0, $count, 'expiry_warning_days=0 : alerte desactivee pour cette entite.');
    }

    public function testSendReminderNowThrowsWhenAssetsignNotAwaitingSignature(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron SendNow Guard');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron SendNow Guard');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $assetsign->update(['id' => $assetsign->getID(), 'status' => Assetsign::STATUS_SIGNED]);

        $this->expectException(RuntimeException::class);
        $assetsign->sendReminderNow();
    }

    /**
     * Garde-fou defensif ajoute suite a un vrai crash rencontre en testant les
     * commandes console (plugins:assetsign:run-reminders/run-expiration/warn-expiring) :
     * une remise au statut Envoye/Consulte sans date_sent (donnee corrompue -
     * structurellement impossible via launchWorkflow(), mais rencontree en
     * pratique avec une ligne manipulee directement en base) faisait planter
     * TOUT le lot avec une TypeError, bloquant les relances/expirations de
     * TOUTES les autres assetsigns du meme passage. createBareAssetsign() (comme la
     * ligne corrompue reelle) ne renseigne jamais date_sent.
     */
    public function testRunRemindersSkipsAssetsignWithMissingDateSentWithoutCrashing(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Reminder MissingDateSent');
        $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

        $count = Assetsign::runReminders();

        $this->assertSame(0, $count, 'La remise sans date_sent doit etre ignoree, pas relancee.');
    }

    public function testRunExpirationSkipsAssetsignWithMissingDateSentWithoutCrashing(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Expiration MissingDateSent');
        $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

        $count = Assetsign::runExpiration();

        $this->assertSame(0, $count, 'La remise sans date_sent doit etre ignoree, pas marquee expiree.');
    }

    public function testRunExpiryWarningsSkipsAssetsignWithMissingDateSentWithoutCrashing(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron ExpiryWarning MissingDateSent');
        $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

        $count = Assetsign::runExpiryWarnings();

        $this->assertSame(0, $count, 'La remise sans date_sent doit etre ignoree, pas alertee.');
    }

    /**
     * Une remise sans date_sent ne doit pas non plus empecher les AUTRES
     * assetsigns (legitimes) du meme lot d'etre correctement traitees - c'est le
     * scenario exact rencontre en conditions reelles (test des commandes
     * console avec plusieurs assetsigns de test presentes en meme temps).
     */
    public function testRunRemindersProcessesOtherAssetsignsDespiteOneWithMissingDateSent(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Reminder Mixed');
        $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);

        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Reminder Mixed Legit');
        $legit = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($legit, 4);

        $count = Assetsign::runReminders();

        $this->assertSame(1, $count, 'La remise legitime doit etre relancee malgre la ligne corrompue dans le meme lot.');
    }

    /**
     * Tâches planifiées GLPI : le volume traité est celui renvoyé par la logique, et la tâche
     * ne signale une activité (1) que s'il y a eu un envoi. Une seconde exécution immédiate
     * n'envoie rien en double : ni relance (issue #467), ni alerte d'expiration, ni rappel de
     * brouillon.
     */
    public function testCronTasksReportTheirVolumeAndDoNotSendTwice(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Volume');
        $reminded = Assetsign::createManual('Computer', $this->createTestComputer($entityId, 'PHPUnit PC Cron Volume 1')->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($reminded, 4);
        $warned = Assetsign::createManual('Computer', $this->createTestComputer($entityId, 'PHPUnit PC Cron Volume 2')->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($warned, 28);

        $first = new \CronTask();
        $this->assertSame(1, Assetsign::cronAssetsignReminders($first));
        $this->assertSame(2, self::volume($first), 'Les deux fiches en attente sont relancées.');
        $first = new \CronTask();
        $this->assertSame(1, Assetsign::cronAssetsignExpiryWarning($first));
        $this->assertSame(1, self::volume($first));
        Assetsign::cronAssetsignDraftReminder(new \CronTask());

        foreach (['cronAssetsignReminders', 'cronAssetsignExpiryWarning', 'cronAssetsignDraftReminder'] as $method) {
            $again = new \CronTask();
            $this->assertSame(0, Assetsign::$method($again), $method . ' : rien de neuf à envoyer.');
            $this->assertSame(0, self::volume($again), $method);
        }
    }

    private static function volume(\CronTask $task): int
    {
        return (int) (new \ReflectionProperty(\CronTask::class, 'volume'))->getValue($task);
    }

    /**
     * Issue #467 : une fiche en retard sur son calendrier (délais 3,7,7 : relances dues à J+3,
     * J+10, J+17, J+24...) ne reçoit pas une relance à chaque passage de la tâche pour
     * « rattraper » : une seule relance, puis la suivante quand le délai de l'étape s'est écoulé
     * depuis la précédente. Même règle que les relances d'un départ.
     */
    public function testLateSheetGetsOneCatchUpReminderThenWaitsTheStepDelay(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Reminder Late');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Reminder Late');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($assetsign, 28);

        $this->assertSame(1, Assetsign::runReminders(), 'Une relance de rattrapage.');
        $this->assertSame(0, Assetsign::runReminders(), 'Pas de seconde relance au passage suivant.');
        $this->assertSame(0, Assetsign::runReminders());

        $assetsign->getFromDB($assetsign->getID());
        $this->assertSame(1, (int) $assetsign->fields['reminder_count']);
        $this->assertSame(1, Reminder::countForAssetsign($assetsign->getID()));
        $this->assertNotEmpty($assetsign->fields['date_last_reminder']);

        // Six jours après la relance : le délai de l'étape suivante (7 jours) n'est pas écoulé.
        $this->backdateLastReminder($assetsign, 6);
        $this->assertSame(0, Assetsign::runReminders());

        // Sept jours après : relance suivante, une seule.
        $this->backdateLastReminder($assetsign, 7);
        $this->assertSame(1, Assetsign::runReminders());
        $this->assertSame(0, Assetsign::runReminders());
        $assetsign->getFromDB($assetsign->getID());
        $this->assertSame(2, (int) $assetsign->fields['reminder_count']);
    }

    public function testManualReminderAlsoDelaysTheNextAutomaticOne(): void
    {
        $entityId = $this->createTestEntity(0, 'PHPUnit Cron Reminder Manual');
        $computer = $this->createTestComputer($entityId, 'PHPUnit PC Cron Reminder Manual');
        $assetsign = Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DON, 2);
        $this->backdateSentDate($assetsign, 12);
        $assetsign->getFromDB($assetsign->getID());

        $assetsign->sendReminderNow();

        $this->assertSame(0, Assetsign::runReminders(), 'Relance manuelle à l\'instant : pas de relance automatique dans la foulée.');
    }

    private function backdateLastReminder(Assetsign $assetsign, int $daysAgo): void
    {
        global $DB;
        $DB->update(Assetsign::getTable(), [
            'date_last_reminder' => date('Y-m-d H:i:s', time() - $daysAgo * DAY_TIMESTAMP - 60),
        ], ['id' => $assetsign->getID()]);
    }

    private function backdateSentDate(Assetsign $assetsign, int $daysAgo): void
    {
        $assetsign->update([
            'id'        => $assetsign->getID(),
            'date_sent' => date('Y-m-d H:i:s', time() - $daysAgo * DAY_TIMESTAMP),
        ]);
    }
}
