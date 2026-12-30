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

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\PendingSignatures;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Template;

/**
 * Issue #587 : personnes d'une campagne ouverte : ajouter, ignorer, réintégrer, synchroniser.
 * Aucune assertion sur un libellé traduit.
 */
final class CampaignPeopleTest extends AssetsignTestCase
{
   private const NO_CHANGE = ['add' => [], 'restore' => [], 'ignore' => [], 'kept_added' => [], 'kept_ignored' => []];

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
       parent::setUp();
       $this->savedSession = $_SESSION;
       $_SESSION['glpiID'] = 2;
   }

   protected function tearDown(): void {
       $_SESSION = $this->savedSession;
       parent::tearDown();
   }

   private function entity(string $name): int {
       global $DB;
       $entityId = $this->createTestEntity(0, 'PHPUnit 587 ' . $name);
       $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $entityId, 'manage_Computer' => 1]);
       return $entityId;
   }

   private function person(int $entityId, string $name, bool $holdsEquipment = true): int {
       global $DB;
       $usersId = $this->createTestUser($name, 'Campagne587', ['entities_id' => $entityId]);
       $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
       $this->authorize($usersId, $entityId);
      if ($holdsEquipment) {
          $computer = $this->createTestComputer($entityId, 'PHPUnit PC 587 ' . $name);
          $DB->update('glpi_computers', ['users_id' => $usersId], ['id' => $computer->getID()]);
      }
       return $usersId;
   }

   private function authorize(int $usersId, int $entityId): void {
       global $DB;
       $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId, 'is_recursive' => 0]);
   }

   private function leave(int $usersId): void {
       global $DB;
       $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
   }

    /** @param array<string, mixed> $extra */
   private function launch(int $entityId, array $extra = []): Campaign {
       return Campaign::launch($extra + [
           'name' => 'PHPUnit 587', 'entities_id' => $entityId, 'is_recursive' => false, 'groups_id' => 0, 'profiles_id' => 0,
           'date_deadline' => date('Y-m-d', strtotime('+30 days')),
       ]);
   }

   private function of(Campaign $campaign, int $usersId): Attestation {
       $attestation = new Attestation();
       $attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId]);
       return $attestation;
   }

   private function answer(Campaign $campaign, int $usersId, int $status = CampaignLogic::ATTESTATION_CONFIRMED): void {
       global $DB;
       $DB->update(Attestation::getTable(), ['status' => $status, 'date_answered' => date('Y-m-d H:i:s')], ['id' => $this->of($campaign, $usersId)->getID()]);
   }

   private function assertRefused(callable $action, string $message): void {
      try {
          $action();
      } catch (AccessDeniedHttpException $e) {
          throw $e;
      } catch (\RuntimeException $e) {
          $this->assertNotSame('', $e->getMessage());
          return;
      }
       $this->fail($message);
   }

   public function testAddAPersonWithAReason(): void {
       $entityId = $this->entity('ajout');
       $listed = $this->person($entityId, 'Alice');
       $campaign = $this->launch($entityId);
       $people = new CampaignPeople($campaign);
       $new = $this->person($entityId, 'Bruno');
       $without = $this->person($entityId, 'Chloe', false);
       $outsider = $this->person($this->entity('ajout ailleurs'), 'Denis');

       $this->assertRefused(static fn () => $people->add($new, "  \n "), 'Justificatif obligatoire.');
       $this->assertRefused(static fn () => $people->add($new, str_repeat('é', CampaignPeople::REASON_MAX + 1)), 'Justificatif trop long.');
       $this->assertRefused(static fn () => $people->add($listed, 'Doublon'), 'Déjà dans la campagne.');
       $this->assertRefused(static fn () => $people->add($without, 'Sans matériel'), 'Rien à attester.');
       $this->assertRefused(static fn () => $people->add($outsider, 'Hors entité'), 'Personne non habilitée.');
       $this->assertRefused(static fn () => $people->add(0, 'Personne'), 'Personne non choisie.');
       $this->assertSame(1, $campaign->getStats()['total']);

       $people->add($new, " Arrivée\n en cours ");
       $attestation = $this->of($campaign, $new);
       $this->assertSame(CampaignLogic::ATTESTATION_PENDING, (int) $attestation->fields['status']);
       $this->assertSame('Arrivée en cours', $attestation->fields['added_reason']);
       $this->assertSame(2, (int) $attestation->fields['users_id_added']);
       $this->assertCount(1, $attestation->getItems(), 'Même demande que les autres : liste figée.');
       $this->assertTrue($attestation->isAnswerable());
       $this->assertStringContainsString('Arrivée en cours', $people->history()[0]['message']);
   }

   public function testIgnoredPersonLeavesTheRateAndCanBeRestored(): void {
       global $DB;
       $entityId = $this->entity('ignorer');
       $ignored = $this->person($entityId, 'Emma');
       $signer = $this->person($entityId, 'Farid');
       $campaign = $this->launch($entityId);
       $people = new CampaignPeople($campaign);
       $this->answer($campaign, $signer);
       $attestationId = $this->of($campaign, $ignored)->getID();
       $this->assertSame(50, $campaign->getStats()['response_rate']);

       $this->assertRefused(static fn () => $people->ignore($attestationId, ''), 'Justificatif obligatoire.');
       $this->assertRefused(fn () => $people->ignore($this->of($campaign, $signer)->getID(), 'Déjà signé'), 'Une signature ne s\'ignore pas.');
       $this->assertRefused(static fn () => $people->restore($attestationId), 'Personne non ignorée.');

       $people->ignore($attestationId, 'Congé longue durée');
       $stats = $campaign->getStats();
       $this->assertSame([1, 100, 0, 1], [$stats['total'], $stats['response_rate'], $stats['pending'], $stats['ignored']]);
       $attestation = $this->of($campaign, $ignored);
       $this->assertFalse($attestation->isAnswerable());
       $this->assertSame([], PendingSignatures::pendingAttestationsForUser($ignored));
       $this->assertRefused(static fn () => $attestation->confirm('', []), 'Le lien ne permet plus de signer.');
       $this->assertRefused(static fn () => $attestation->reportDiscrepancy([], 'x'), 'Ni de signaler un écart.');
       $this->assertRefused(static fn () => $people->ignore($attestationId, 'Encore'), 'Déjà ignorée.');
       $this->assertRefused(static fn () => $people->add($ignored, 'Retour'), 'À réintégrer plutôt.');

       // Aucune relance, ni à la main ni par la tâche planifiée.
       $DB->update(Attestation::getTable(), ['date_creation' => date('Y-m-d H:i:s', strtotime('-60 days'))], ['id' => $attestationId]);
       $this->assertSame(0, $campaign->remindPending());
       Campaign::runReminders();
       $this->assertSame(0, (int) $this->of($campaign, $ignored)->fields['reminder_count']);

       $line = array_values(array_filter($campaign->getReportLines(), static fn (array $l): bool => $l['is_ignored']))[0];
       $this->assertSame('Congé longue durée', $line['scope_reason']);
       $this->assertNotSame('', $line['scope_author']);
       $this->assertNotNull($line['scope_date']);

       $people->restore($attestationId);
       $restored = $this->of($campaign, $ignored);
       $this->assertTrue($restored->isAnswerable());
       $this->assertSame('Congé longue durée', $restored->fields['ignored_reason'], 'Rien n\'est effacé.');
       $this->assertSame(CampaignLogic::ORIGIN_LAUNCH, (int) $restored->fields['origin']);
       $this->assertCount(2, $people->history());

       // Un écart signalé est une réponse : conservé aussi.
       $this->answer($campaign, $ignored, CampaignLogic::ATTESTATION_DISCREPANCY);
       $this->assertRefused(static fn () => $people->ignore($attestationId, 'Écart'), 'Une réponse ne s\'ignore pas.');
   }

   public function testSynchronizeFollowsTheOriginalScope(): void {
       $entityId = $this->entity('synchro');
       $stays = $this->person($entityId, 'Gael');
       $leaver = $this->person($entityId, 'Hana');
       $signer = $this->person($entityId, 'Igor');
       $handIgnored = $this->person($entityId, 'Jade');
       $campaign = $this->launch($entityId);
       $people = new CampaignPeople($campaign);
       $this->assertSame(self::NO_CHANGE, $people->plan());

       $manual = $this->person($entityId, 'Karl');
       $people->add($manual, 'Demande du service');
       $people->ignore($this->of($campaign, $handIgnored)->getID(), 'Absente');
       $this->answer($campaign, $signer);
       $newcomer = $this->person($entityId, 'Lina');
       $this->person($entityId, 'Malo', false);
       foreach ([$leaver, $signer, $manual] as $usersId) {
           $this->leave($usersId);
       }

       $expected = ['add' => [$newcomer], 'restore' => [], 'ignore' => [$leaver], 'kept_added' => [$manual], 'kept_ignored' => [$handIgnored]];
       $this->assertSame($expected, $people->plan());
       $preview = $people->preview();
       $this->assertSame(2, $preview['changes']);
       $this->assertFalse($preview['is_unknown_scope']);
       $this->assertStringContainsString('Lina', $preview['groups']['add'][0]);
       $this->assertSame(5, $campaign->getStats()['total'] + $campaign->getStats()['ignored'], 'L\'aperçu ne modifie rien.');

       $this->assertRefused(static fn () => $people->synchronize('perime'), 'Aperçu périmé.');
       $this->assertSame(['add' => 1, 'restore' => 0, 'ignore' => 1], $people->synchronize($preview['fingerprint']));
       $this->assertSame(CampaignLogic::ATTESTATION_IGNORED, (int) $this->of($campaign, $leaver)->fields['status']);
       $this->assertSame(CampaignLogic::ATTESTATION_CONFIRMED, (int) $this->of($campaign, $signer)->fields['status']);
       $this->assertSame(CampaignLogic::ATTESTATION_PENDING, (int) $this->of($campaign, $stays)->fields['status']);
       $this->assertSame(CampaignLogic::ORIGIN_SYNC, (int) $this->of($campaign, $newcomer)->fields['origin']);
       foreach ($campaign->getReportLines() as $line) {
          if (str_contains($line['user'], 'Hana') || str_contains($line['user'], 'Lina')) {
              $this->assertNotSame('', $line['scope_reason'], 'Motif « Synchronisation ».');
          }
       }

       // Relancée : rien ne change.
       $before = $campaign->getAttestations();
       $this->assertSame(['add' => 0, 'restore' => 0, 'ignore' => 0], $people->synchronize($people->preview()['fingerprint']));
       $this->assertSame($before, $campaign->getAttestations());

       // De retour dans le périmètre : réintégrée par la synchronisation.
       $this->authorize($leaver, $entityId);
       $this->assertSame([$leaver], $people->plan()['restore']);
       $this->assertSame(1, $people->synchronize($people->preview()['fingerprint'])['restore']);
       $this->assertTrue($this->of($campaign, $leaver)->isAnswerable());

       // Retirée de nouveau, puis réintégrée à la main : la synchronisation la conserve.
       $this->leave($leaver);
       $people->synchronize($people->preview()['fingerprint']);
       $people->restore($this->of($campaign, $leaver)->getID());
       $this->assertSame(CampaignLogic::ORIGIN_RESTORED, (int) $this->of($campaign, $leaver)->fields['origin']);
       $this->assertSame([], $people->plan()['ignore']);
       $this->assertContains($leaver, $people->plan()['kept_added']);
       $described = CampaignPeople::describe($this->of($campaign, $leaver)->fields);
       $this->assertNotSame('', $described['scope_action']);
       $this->assertNull($described['scope_date']);
   }

   public function testSynchronizationIsRefusedWhenTheOriginalGroupIsGone(): void {
       $entityId = $this->entity('groupe');
       $this->person($entityId, 'Nils');
       $campaign = $this->launch($entityId);
       $campaign->fields['groups_id'] = 999999999;
       $people = new CampaignPeople($campaign);
       $this->assertRefused(static fn () => $people->plan(), 'Le groupe n\'existe plus.');
       $view = $people->viewData(true);
       $this->assertNotSame('', $view['error']);
       $this->assertNull($view['preview']);
   }

   public function testCharterCampaignsKeepTheirOriginalAudience(): void {
       global $DB;
       $entityId = $this->entity('charte');
       $text = '<p>Article 1 : verrouiller sa session.</p>';
       $template = new Template();
       $template->add(['name' => 'PHPUnit 587 charte', 'entities_id' => $entityId, 'is_default' => 1, 'type' => Assetsign::TYPE_HANDOVER, 'charter_content' => $text]);
       $signer = $this->person($entityId, 'Olga', false);
       $late = $this->person($entityId, 'Paul', false);
       $input = ['type' => CampaignLogic::TYPE_CHARTER, 'name' => ''];
       $first = $this->launch($entityId, $input);
       $this->assertSame(CampaignLogic::SCOPE_EVERYONE, (int) $first->fields['resign_scope']);
       $newcomer = $this->person($entityId, 'Rosa', false);
       $this->assertSame([$newcomer], (new CampaignPeople($first))->plan()['add'], 'Sans matériel : la charte concerne tout le monde.');

       foreach ([$signer, $late] as $usersId) {
           $this->answer($first, $usersId);
       }
       $first->close();
       $template->update(['id' => $template->getID(), 'charter_content' => $text . '<p>Article 2.</p>']);
       $this->leave($late);
       $resign = $this->launch($entityId, $input + ['only_outdated' => true]);
       $this->assertSame(CampaignLogic::SCOPE_RESIGN, (int) $resign->fields['resign_scope']);
       $people = new CampaignPeople($resign);
       $this->assertSame(self::NO_CHANGE, $people->plan(), 'La personne qui n\'a jamais signé n\'est pas concernée.');
       $this->authorize($late, $entityId);
       $this->assertSame([$late], $people->plan()['add'], 'Signataire de l\'ancienne version, de retour.');

       // Campagne lancée avant l'enregistrement du périmètre : signalé dans l'aperçu.
       $DB->update(Campaign::getTable(), ['resign_scope' => CampaignLogic::SCOPE_UNKNOWN], ['id' => $resign->getID()]);
       $resign->getFromDB($resign->getID());
       $this->assertTrue((new CampaignPeople($resign))->preview()['is_unknown_scope']);
   }

   public function testAClosedOrPermanentCampaignIsNeverModified(): void {
       $entityId = $this->entity('close');
       $usersId = $this->person($entityId, 'Sara');
       $campaign = $this->launch($entityId);
       $people = new CampaignPeople($campaign);
       $attestationId = $this->of($campaign, $usersId)->getID();
       $this->assertTrue($people->canManage());
       $campaign->close();

       $this->assertFalse($people->canManage());
       $this->assertFalse($people->viewData(true)['can_manage']);
       $actions = [
           ['people_action' => 'add', 'users_id_person' => $usersId, 'reason' => 'x'],
           ['people_action' => 'ignore', 'attestations_id' => $attestationId, 'reason' => 'x'],
           ['people_action' => 'restore', 'attestations_id' => $attestationId],
           ['people_action' => 'sync', 'fingerprint' => 'x'],
       ];
       foreach ($actions as $post) {
           $this->assertRefused(static fn () => $people->handle($post), 'Campagne close : ' . $post['people_action']);
       }
       $campaign->fields['status'] = CampaignLogic::CAMPAIGN_OPEN;
       $campaign->fields['is_on_demand'] = 1;
       $this->assertFalse($people->canManage());
       $this->assertRefused(static fn () => $people->handle($actions[1]), 'Campagne permanente.');
       $this->assertSame(CampaignLogic::ATTESTATION_PENDING, (int) $this->of($campaign, $usersId)->fields['status']);
   }

   public function testOnlyTheManagerOrAnAdministratorCanAct(): void {
       $entityId = $this->entity('droits');
       $manager = $this->person($entityId, 'Theo');
       $other = $this->person($entityId, 'Ugo');
       $campaign = $this->launch($entityId, ['users_id_manager' => $manager]);
       $foreign = $this->launch($this->entity('droits ailleurs'));
       $people = new CampaignPeople($campaign);
       $post = ['people_action' => 'ignore', 'attestations_id' => $this->of($campaign, $other)->getID(), 'reason' => 'Absent'];

       // Ni droit de modification, ni responsable.
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
       $_SESSION['glpiID'] = $other;
       $this->assertFalse($people->canManage());
       $this->assertSame('', $people->viewData(true)['person_dropdown_safe_html']);
      try {
          $people->handle($post);
          $this->fail('Refus attendu.');
      } catch (AccessDeniedHttpException) {
          $this->assertSame(0, $campaign->getStats()['ignored']);
      }

       // Le responsable, sans droit sur AssetSign, sur sa campagne seulement.
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = 0;
       $_SESSION['glpiID'] = $manager;
       $this->assertFalse((new CampaignPeople($foreign))->canManage());
       $this->assertRefused(static fn () => $people->handle(['people_action' => 'inconnue']), 'Action inconnue.');
       $this->assertRefused(static fn () => $people->handle(['attestations_id' => 999999999] + $post), 'Personne d\'une autre campagne.');
       $this->assertNotSame('', $people->handle($post));
       $this->assertSame(1, $campaign->getStats()['ignored']);
       $this->assertNotSame('', $people->handle(['people_action' => 'restore'] + $post));
       $new = $this->person($entityId, 'Vera');
       $this->assertNotSame('', $people->handle(['people_action' => 'add', 'users_id_person' => $new, 'reason' => 'Oubli']));
       $this->assertNotSame('', $people->handle(['people_action' => 'sync', 'fingerprint' => $people->preview()['fingerprint']]));

       // Droit de modification, mais dans une autre entité : can() refuse.
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = ALLSTANDARDRIGHT;
       $_SESSION['glpiID'] = 2;
       $this->assertTrue($people->canManage());
       $elsewhere = (int) $foreign->fields['entities_id'];
       $_SESSION['glpiactiveentities'] = [$elsewhere => $elsewhere];
       $_SESSION['glpishowallentities'] = 0;
       $this->assertFalse($people->canManage());
   }

   public function testPagesAndReportShowTheChangesAndEscapeThem(): void {
       $entityId = $this->entity('rendu');
       $ignored = $this->person($entityId, 'Wendy');
       $pending = $this->person($entityId, 'Xavier');
       $campaign = $this->launch($entityId);
       $people = new CampaignPeople($campaign);
       $people->ignore($this->of($campaign, $ignored)->getID(), '<b>motif</b>');
       $people->add($this->person($entityId, 'Yann'), '<i>ajout</i>');
       $this->person($entityId, 'Zoe');

       $common = [
           'campaign' => $campaign->fields, 'is_charter' => false, 'is_open' => true, 'is_past_deadline' => false,
           'stats' => $campaign->getStats(), 'lines' => $campaign->getReportLines(), 'status_labels' => Attestation::getStatusLabels(),
           'gap_labels' => Attestation::getGapLabels(), 'action' => '/x', 'csrf_token' => 'token', 'can_close' => false, 'back_url' => '/x',
           'configuration' => [], 'manager_name' => '', 'manager_dropdown' => '', 'charter' => null, 'can_manage' => true, 'can_purge' => false,
           'list_url' => '/x', 'attestation_url' => '/x', 'ticket_url' => '/x', 'deletion_impact' => $campaign->getDeletionImpact(),
           'history' => $people->history(),
       ];
       $renderer = TemplateRenderer::getInstance();
       foreach (['campaign_form' => 'id', 'my_campaign' => 'campaign'] as $template => $field) {
           $html = $renderer->render("@assetsign/$template.html.twig", $common + ['people' => $people->viewData(true)]);
           $this->assertStringNotContainsString('<b>motif</b>', $html);
           $this->assertStringNotContainsString('<i>ajout</i>', $html);
           $this->assertStringContainsString('name="' . $field . '" value="' . $campaign->getID() . '"', $html);
           foreach (['value="add"', 'value="sync"', 'value="restore"', 'data-sync-group="add"', 'ignore-reason-' . $this->of($campaign, $pending)->getID()] as $expected) {
               $this->assertStringContainsString($expected, $html, $template);
           }
           $readOnly = $renderer->render("@assetsign/$template.html.twig", $common + ['people' => ['can_manage' => false]]);
           $this->assertStringNotContainsString('people_action', $readOnly, 'Aucun bouton sans le droit.');
           $this->assertStringContainsString('assetsign-campaign-ignored', $readOnly, 'La trace reste visible.');
       }
       $this->assertStringStartsWith('%PDF', $campaign->renderReportPdf());
       $report = $renderer->render('@assetsign/pdf/campaign_report.html.twig', $common + ['generated_at' => '', 'company_name' => '']);
       $this->assertStringContainsString('&lt;b&gt;motif', $report);

       $id = $campaign->getID();
       $campaign->delete(['id' => $id], true);
       $this->assertSame(0, countElementsInTable('glpi_logs', ['itemtype' => Campaign::class, 'items_id' => $id]));
   }
}
