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

use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\CharterReview;
use GlpiPlugin\Assetsign\CharterSchedule;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\NotificationTargetCharter;
use GlpiPlugin\Assetsign\Profile;

/**
 * Issue #590 : responsable et prochaine révision d'une charte (rappels, badge), réglages de signature
 * propres à la charte, droit des chartes. Aucune assertion sur un libellé traduit.
 */
final class CharterFollowUpTest extends AssetsignTestCase
{
   private int $entityId;

   protected function setUp(): void {
      parent::setUp();
      $this->entityId = $this->createTestEntity(0, 'PHPUnit Suivi Chartes');
   }

   protected function tearDown(): void {
      unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
      parent::tearDown();
   }

   private function member(string $name, bool $email = true): int {
      global $DB;
      $usersId = $this->createTestUser($name, 'Suivi', ['entities_id' => $this->entityId]);
      $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
      $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $this->entityId, 'is_recursive' => 0]);
      if ($email) {
         $DB->insert('glpi_useremails', ['users_id' => $usersId, 'email' => 'suivi' . $usersId . '@example.com', 'is_default' => 1, 'is_dynamic' => 0]);
      }
      return $usersId;
   }

   /** @param array<string, mixed> $extra */
   private function charter(array $extra = [], string $text = '<p>Texte.</p>'): Charter {
      $charter = new Charter();
      $id = (int) $charter->add($extra + [
         'name' => 'Charte suivie', 'entities_id' => $this->entityId, 'is_recursive' => 1, 'is_active' => 1,
         'content_source' => Charter::SOURCE_TEXT, 'content' => $text, 'revision' => '1',
      ]);
      $this->assertGreaterThan(0, $id);
      $charter->getFromDB($id);
      return $charter;
   }

   private function day(string $shift): string {
      return date('Y-m-d', strtotime($shift));
   }

   /** @return list<array<string, mixed>> */
   private function campaigns(Charter $charter): array {
      global $DB;
      return array_values(iterator_to_array($DB->request([
         'FROM' => Campaign::getTable(), 'WHERE' => ['plugin_assetsign_charters_id' => $charter->getID()], 'ORDER' => 'id ASC',
      ])));
   }

   public function testReviewStateFollowsTheDate(): void {
      $now = strtotime('2026-03-10 12:00:00');
      $this->assertSame(CharterReview::STATE_NONE, CharterReview::state(null, $now));
      $this->assertSame(CharterReview::STATE_NONE, CharterReview::state('', $now));
      $this->assertSame(CharterReview::STATE_LATE, CharterReview::state('2026-03-09', $now));
      $this->assertSame(CharterReview::STATE_SOON, CharterReview::state('2026-03-10', $now), 'Jour prévu : pas encore en retard.');
      $this->assertSame(CharterReview::STATE_SOON, CharterReview::state('2026-04-09', $now));
      $this->assertSame(CharterReview::STATE_OK, CharterReview::state('2026-04-10', $now));
   }

   public function testTheReviewInputIsCleaned(): void {
      $this->assertSame(
         ['users_id_manager' => 0, 'next_review_date' => 'NULL'],
         CharterReview::normalizeInput(['users_id_manager' => '-4', 'next_review_date' => ' ', 'review_alert' => 2])
      );
      $this->assertSame([], CharterReview::normalizeInput(['next_review_date' => '2026-02-30']));
      $this->assertSame(['next_review_date' => '2026-02-28'], CharterReview::normalizeInput(['next_review_date' => '2026-02-28']));
   }

   public function testTheScheduleInputIsCleaned(): void {
      $clean = static fn (array $input): array => CharterSchedule::normalizeInput($input);
      $this->assertSame(['renewal_months' => -1], $clean(['renewal_mode' => 'general', 'renewal_months' => '6']));
      $this->assertSame(['renewal_months' => 0], $clean(['renewal_mode' => 'never', 'renewal_months' => '6']));
      $this->assertSame(['renewal_months' => 6], $clean(['renewal_mode' => 'own', 'renewal_months' => '6']));
      $this->assertSame(['renewal_months' => -1], $clean(['renewal_mode' => 'own', 'renewal_months' => '']));
      $this->assertSame(['renewal_months' => 60], $clean(['renewal_months' => 999]));
      $this->assertSame(['deadline_days' => -1], $clean(['deadline_days' => '']));
      $this->assertSame(['deadline_days' => 365], $clean(['deadline_days' => '4000']));
      $this->assertSame(['resign_on_change' => 1], $clean(['resign_on_change' => '1']));
      $this->assertSame(['resign_on_change' => -1], $clean(['resign_on_change' => 'x']));
   }

   public function testTheManagerMustHaveAnActiveAccountInTheEntity(): void {
      global $DB;
      $member = $this->member('Membre');
      $outsider = $this->createTestUser('Exterieur', 'Suivi');
      $DB->delete('glpi_profiles_users', ['users_id' => $outsider]);

      $this->assertFalse((new Charter())->add(['name' => 'Refus', 'entities_id' => $this->entityId, 'users_id_manager' => $outsider]));
      $charter = $this->charter(['users_id_manager' => $member]);
      $this->assertSame(CharterReview::MANAGER_OK, CharterReview::managerState($charter->fields));
      $this->assertFalse($charter->update(['id' => $charter->getID(), 'users_id_manager' => $outsider]));

      // Compte désactivé ensuite : la charte reste modifiable, l'écran signale le responsable.
      $DB->update('glpi_users', ['is_active' => 0], ['id' => $member]);
      $this->assertTrue($charter->update(['id' => $charter->getID(), 'users_id_manager' => $member, 'name' => 'Renommée']));
      $charter->getFromDB($charter->getID());
      $this->assertSame(['Renommée', $member], [$charter->fields['name'], (int) $charter->fields['users_id_manager']]);
      $this->assertSame(CharterReview::MANAGER_NO_ACCESS, CharterReview::display($charter->fields)['manager_state']);
      $this->assertSame(CharterReview::MANAGER_NONE, CharterReview::managerState([]));
   }

   private function enableNotifications(): void {
      global $CFG_GLPI;
      $CFG_GLPI['use_notifications'] = 1;
      $CFG_GLPI['notifications_mailing'] = 1;
   }

   public function testTheManagerIsRemindedOnceBeforeAndOnceAfterTheDate(): void {
      global $CFG_GLPI, $DB;
      $this->enableNotifications();
      CharterReview::sendReminders();
      $member = $this->member('Rappel');
      $charter = $this->charter(['users_id_manager' => $member, 'next_review_date' => $this->day('+10 days')]);
      $silent = $this->charter(['users_id_manager' => $this->member('Muet', false), 'next_review_date' => $this->day('-1 day')]);
      $this->charter(['users_id_manager' => $member, 'next_review_date' => $this->day('+60 days')]);
      $this->charter(['users_id_manager' => $member, 'next_review_date' => $this->day('-5 days'), 'is_active' => 0]);
      $this->charter(['next_review_date' => $this->day('-5 days')]);
      $alert = static function (Charter $c): int {
         $c->getFromDB($c->getID());
         return (int) $c->fields['review_alert'];
      };

      $CFG_GLPI['use_notifications'] = 0;
      $this->assertSame(0, CharterReview::sendReminders(), 'Notifications désactivées : le rappel reste à envoyer.');
      $this->enableNotifications();

      $task = new \CronTask();
      $this->assertTrue($task->getFromDBbyName(Charter::class, 'assetsignCharterReviews'), 'Tâche planifiée enregistrée.');
      $this->assertSame(1, Charter::cronAssetsignCharterReviews($task));
      $this->assertSame(0, Charter::cronAssetsignCharterReviews($task), 'Pas de rappel chaque jour.');
      $this->assertSame([1, 0], [$alert($charter), $alert($silent)], 'Sans adresse : pas compté comme prévenu.');

      // La date passe : un dernier rappel, une seule fois.
      $DB->update(Charter::getTable(), ['next_review_date' => $this->day('-1 day')], ['id' => $charter->getID()]);
      $this->assertSame(1, CharterReview::sendReminders());
      $this->assertSame(0, CharterReview::sendReminders());
      $this->assertSame(2, $alert($charter));

      // Autre modification : rien ne repart. Nouvelle date, puis nouveau responsable : rappels réarmés.
      $charter->update(['id' => $charter->getID(), 'revision' => '2', 'next_review_date' => $this->day('-1 day')]);
      $this->assertSame(2, $alert($charter));
      $charter->update(['id' => $charter->getID(), 'next_review_date' => $this->day('+5 days')]);
      $this->assertSame(0, $alert($charter));
      $this->assertSame(1, CharterReview::sendReminders());
      $charter->update(['id' => $charter->getID(), 'users_id_manager' => $this->member('Suivant')]);
      $this->assertSame(1, CharterReview::sendReminders());

      $charter->update(['id' => $charter->getID(), 'next_review_date' => '']);
      $charter->getFromDB($charter->getID());
      $this->assertNull($charter->fields['next_review_date'], 'La date peut être retirée.');
      $this->assertArrayHasKey('description', Charter::cronInfo('assetsignCharterReviews'));
      $this->assertSame([], Charter::cronInfo('autre'));
   }

   private function target(Charter $charter, string $event): NotificationTargetCharter {
      $target = new NotificationTargetCharter($this->entityId, $event, $charter);
      $target->setMode(\Notification_NotificationTemplate::MODE_MAIL);
      $target->setEvent(\NotificationEventMailing::class);
      return $target;
   }

   public function testTheNotificationGoesToTheManagerWithAUsableLink(): void {
      global $DB;
      $member = $this->member('Destinataire');
      $charter = $this->charter(['users_id_manager' => $member, 'next_review_date' => '2026-05-04']);
      $target = $this->target($charter, NotificationTargetCharter::EVENT_SOON);
      $this->assertSame([NotificationTargetCharter::EVENT_SOON, NotificationTargetCharter::EVENT_LATE], array_keys($target->getEvents()));
      $target->addAdditionalTargets();
      $this->assertStringContainsString('_' . NotificationTargetCharter::TARGET_MANAGER, implode(' ', array_keys($target->notification_targets)));
      $target->addSpecificTargets(['type' => 1, 'items_id' => 1], []);
      $this->assertSame([], $target->getTargets(), 'Autre destinataire de GLPI : non traité ici.');
      $target->addSpecificTargets(['type' => 1, 'items_id' => NotificationTargetCharter::TARGET_MANAGER], []);
      $this->assertSame(['suivi' . $member . '@example.com'], array_values(array_column($target->getTargets(), 'email')));

      $target->addDataForTemplate(NotificationTargetCharter::EVENT_SOON);
      $this->assertSame('Charte suivie', $target->data['##charter.name##']);
      $this->assertStringContainsString('mysignatures.php?charter=' . $charter->getID(), $target->data['##charter.url##'], 'Sans le droit des chartes : page de lecture.');

      $DB->update('glpi_profiles_users', ['profiles_id' => 4], ['users_id' => $member]);
      $target->addDataForTemplate(NotificationTargetCharter::EVENT_LATE);
      $this->assertStringContainsString('charter.form.php?id=' . $charter->getID(), $target->data['##charter.url##']);
   }

   public function testUninstallRemovesTheNotificationsAndInstallCreatesThemOnce(): void {
      $count = static fn (): array => array_map(
         static fn (string $table): int => countElementsInTable($table, ['itemtype' => Charter::class]),
         ['glpi_notifications', 'glpi_notificationtemplates']
      );
      $this->assertSame([2, 2], $count());
      NotificationTargetCharter::uninstall();
      $this->assertSame([0, 0], $count());
      NotificationTargetCharter::install();
      NotificationTargetCharter::install();
      $this->assertSame([2, 2], $count());
   }

   public function testAnExistingCharterKeepsTheGeneralSettings(): void {
      $this->member('General');
      Config::upsertForEntity($this->entityId, ['charter_campaign_enabled' => 1, 'charter_renewal_months' => 12, 'charter_deadline_days' => 15]);
      $charter = $this->charter();
      $never = $this->charter(['name' => 'Jamais', 'renewal_mode' => 'never']);
      $short = $this->charter(['name' => 'Délai court', 'deadline_days' => 5]);

      Campaign::runCharterRenewals();

      $this->assertSame([$this->day('+15 days')], array_column($this->campaigns($charter), 'date_deadline'));
      $this->assertSame([], $this->campaigns($never));
      $this->assertSame([$this->day('+5 days')], array_column($this->campaigns($short), 'date_deadline'));
      $form = CharterSchedule::formData($charter);
      $this->assertSame([CharterSchedule::MODE_GENERAL, -1, -1], [$form['mode'], $form['deadline_days'], $form['resign']]);
      $this->assertSame(['renewal_months' => 12, 'deadline_days' => 15, 'resign_on_change' => false], $form['general']);
      $this->assertSame(CharterSchedule::MODE_NEVER, CharterSchedule::formData($never)['mode']);
   }

   public function testACharterCanBeRenewedOnItsOwnSchedule(): void {
      global $DB;
      $this->member('Propre');
      Config::upsertForEntity($this->entityId, ['charter_campaign_enabled' => 0, 'charter_deadline_days' => 20]);
      $general = $this->charter(['name' => 'Générale']);
      $own = $this->charter(['name' => 'Propre', 'renewal_mode' => 'own', 'renewal_months' => 3, 'is_recursive' => 0]);
      $this->charter(['name' => 'Vide', 'renewal_mode' => 'own', 'renewal_months' => 3], '');

      Campaign::runCharterRenewals();
      Campaign::runCharterRenewals();

      $campaigns = $this->campaigns($own);
      $this->assertCount(1, $campaigns);
      $this->assertSame([$this->day('+20 days'), 0], [$campaigns[0]['date_deadline'], (int) $campaigns[0]['is_recursive']]);
      $this->assertSame([], $this->campaigns($general), 'Réglage général désactivé : rien ne change.');
      $this->assertSame([CharterSchedule::MODE_OWN, 3], array_slice(array_values(CharterSchedule::formData($own)), 0, 2));

      $DB->update(Campaign::getTable(), ['date_creation' => date('Y-m-d H:i:s', strtotime('-4 months')), 'date_deadline' => $this->day('-3 months')], ['id' => $campaigns[0]['id']]);
      Campaign::runCharterRenewals();
      $this->assertCount(2, $this->campaigns($own));
   }

   public function testTheNewSignatureFollowsTheCharterSetting(): void {
      global $DB;
      $signer = $this->member('Signataire');
      Config::upsertForEntity($this->entityId, ['charter_resign_on_change' => 1]);
      $follows = $this->charter(['name' => 'Générale']);
      $refuses = $this->charter(['name' => 'Refus', 'resign_on_change' => 0]);
      $own = $this->charter(['name' => 'Propre', 'resign_on_change' => 1, 'deadline_days' => 7]);
      foreach ([$follows, $refuses, $own] as $charter) {
         $campaign = Campaign::launch([
            'name' => '', 'type' => CampaignLogic::TYPE_CHARTER, 'charters_id' => $charter->getID(), 'entities_id' => $this->entityId,
            'is_recursive' => false, 'groups_id' => 0, 'profiles_id' => 0, 'date_deadline' => $this->day('+30 days'),
         ]);
         $DB->update('glpi_plugin_assetsign_attestations', [
            'status' => CampaignLogic::ATTESTATION_CONFIRMED, 'date_answered' => date('Y-m-d H:i:s'),
         ], ['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $signer]);
         $campaign->close();
      }
      Campaign::runCharterVersionChecks();
      $this->assertCount(1, $this->campaigns($own), 'Texte inchangé.');

      foreach ([$follows, $refuses, $own] as $charter) {
         $charter->update(['id' => $charter->getID(), 'content' => '<p>Nouveau texte.</p>']);
      }
      Campaign::runCharterVersionChecks();
      Campaign::runCharterVersionChecks();

      $this->assertSame([2, 1, 2], array_map(fn (Charter $c): int => count($this->campaigns($c)), [$follows, $refuses, $own]));
      $this->assertSame($this->day('+7 days'), $this->campaigns($own)[1]['date_deadline']);
      $this->assertTrue(CharterSchedule::generalFor($follows)['resign_on_change']);
   }

   public function testSpecificTermsIgnoreTheFollowUpFields(): void {
      $terms = $this->charter(['target' => 'Computer|0', 'users_id_manager' => $this->member('Conditions'), 'renewal_months' => 3]);
      $terms->update(['id' => $terms->getID(), 'next_review_date' => '2026-01-01', 'resign_on_change' => 1]);
      $terms->getFromDB($terms->getID());
      $this->assertSame([0, null, -1, -1], [
         (int) $terms->fields['users_id_manager'], $terms->fields['next_review_date'],
         (int) $terms->fields['renewal_months'], (int) $terms->fields['resign_on_change'],
      ]);
   }

   public function testEachActionNeedsItsOwnRight(): void {
      $charter = $this->charter(['next_review_date' => $this->day('-1 day')]);
      $saved = $_SESSION['glpiactiveprofile'][Profile::RIGHT_CHARTER] ?? 0;
      $entities = $_SESSION['glpiactiveentities'];
      $_SESSION['glpiactiveentities'] = [$this->entityId => $this->entityId];
      $config = $_SESSION['glpiactiveprofile'][Profile::RIGHT_CONFIG] ?? 0;
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_CONFIG] = 0;
      try {
         foreach ([READ, CREATE, UPDATE, PURGE] as $granted) {
            $_SESSION['glpiactiveprofile'][Profile::RIGHT_CHARTER] = $granted;
            $input = ['entities_id' => $this->entityId];
            $this->assertSame($granted === CREATE, (bool) (new Charter())->can(-1, CREATE, $input));
            foreach ([READ, UPDATE, PURGE] as $asked) {
               $this->assertSame($granted === $asked, (bool) (new Charter())->can($charter->getID(), $asked), "$granted / $asked");
            }
            $this->assertSame($granted === READ, Charter::getMenuContent() !== false);
         }
         // Droit complet, mais charte d'une autre entité.
         $_SESSION['glpiactiveprofile'][Profile::RIGHT_CHARTER] = ALLSTANDARDRIGHT;
         $_SESSION['glpiactiveentities'] = [];
         $this->assertFalse((bool) (new Charter())->can($charter->getID(), UPDATE));
      } finally {
         $_SESSION['glpiactiveprofile'][Profile::RIGHT_CHARTER] = $saved;
         $_SESSION['glpiactiveprofile'][Profile::RIGHT_CONFIG] = $config;
         $_SESSION['glpiactiveentities'] = $entities;
      }
   }

   public function testUpgradeGivesTheFullRightToProfilesThatCouldEditCharters(): void {
      global $DB;
      $profiles = [];
      foreach (['Reglages' => READ | UPDATE, 'Lecture' => READ, 'Rien' => 0] as $name => $rights) {
         $DB->insert('glpi_profiles', ['name' => 'PHPUnit ' . $name, 'interface' => 'central']);
         $profiles[$name] = (int) $DB->insertId();
         $DB->insert('glpi_profilerights', ['profiles_id' => $profiles[$name], 'name' => Profile::RIGHT_CONFIG, 'rights' => $rights]);
      }
      $DB->delete('glpi_profilerights', ['name' => Profile::RIGHT_CHARTER]);
      $rightsOf = static fn (int $id): int => (int) ($DB->request([
         'FROM' => 'glpi_profilerights', 'WHERE' => ['profiles_id' => $id, 'name' => Profile::RIGHT_CHARTER],
      ])->current()['rights'] ?? -1);
      $read = static fn (): array => array_map($rightsOf, $profiles);

      Profile::install(new \Migration('590'));
      $this->assertSame(['Reglages' => ALLSTANDARDRIGHT, 'Lecture' => 0, 'Rien' => 0], $read());

      // Droit retiré ensuite : la mise à niveau suivante ne le rend pas.
      $DB->update('glpi_profilerights', ['rights' => READ], ['profiles_id' => $profiles['Reglages'], 'name' => Profile::RIGHT_CHARTER]);
      Profile::install(new \Migration('590'));
      $this->assertSame(READ, $read()['Reglages']);
   }

   public function testTheFormAndTheListShowTheFollowUp(): void {
      $member = $this->member('Affiche', false);
      $charter = $this->charter(['users_id_manager' => $member, 'next_review_date' => $this->day('-1 day'), 'renewal_mode' => 'own', 'renewal_months' => 9]);

      // La liste des personnes de GLPI lit l'entité active de la session.
      $active = $_SESSION['glpiactive_entity'] ?? null;
      $_SESSION['glpiactive_entity'] = $this->entityId;
      ob_start();
      try {
         $charter->showForm($charter->getID());
      } finally {
         $html = (string) ob_get_clean();
         $_SESSION['glpiactive_entity'] = $active;
      }
      $this->assertStringContainsString('name="next_review_date"', $html);
      $this->assertMatchesRegularExpression('/<select name=["\']users_id_manager["\']/', $html);
      $this->assertMatchesRegularExpression('/name="renewal_months"[^>]*value="9"/', $html);
      $this->assertStringContainsString('bg-danger-subtle', $html, 'Badge de retard.');
      $this->assertStringContainsString('ti-mail-off', $html, 'Responsable sans adresse.');
      $this->assertStringContainsString('front/charter.php', Charter::getListUrl(false, $this->entityId));
      $this->assertStringContainsString('config.php?entities_id=' . $this->entityId . '#tab-handover', Charter::getListUrl(true, $this->entityId));

      $entities = $_SESSION['glpiactiveentities'];
      $_SESSION['glpiactiveentities'] = [$this->entityId => $this->entityId];
      $rows = array_column(Charter::listForConfig($this->entityId), null, 'id');
      $_SESSION['glpiactiveentities'] = $entities;
      $review = $rows[$charter->getID()]['review'];
      $this->assertSame([CharterReview::STATE_LATE, CharterReview::MANAGER_NO_ADDRESS], [$review['state'], $review['manager_state']]);
      $this->assertStringContainsString('Suivi', $review['manager']);
   }
}
