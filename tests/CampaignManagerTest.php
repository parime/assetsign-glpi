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
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\Profile;

/**
 * Issue #573 : campagnes d'attestation : filtres de la liste, configuration en lecture seule,
 * responsable (suivi et clôture en libre-service) et suppression réservée à un droit dédié.
 */
final class CampaignManagerTest extends AssetsignTestCase
{
   private ?int $savedRight = null;

   protected function setUp(): void {
       parent::setUp();
       $this->savedRight = $_SESSION['glpiactiveprofile'][Profile::RIGHT_CAMPAIGN] ?? null;
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_CAMPAIGN] = ALLSTANDARDRIGHT;
   }

   protected function tearDown(): void {
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_CAMPAIGN] = $this->savedRight;
       parent::tearDown();
   }

   private function entity(string $name, int $parentId = 0): int {
       global $DB;
       $entityId = $this->createTestEntity($parentId, 'PHPUnit Responsable ' . $name);
       $DB->insert('glpi_plugin_assetsign_configs', ['entities_id' => $entityId]);
       return $entityId;
   }

   private function person(int $entityId, string $name, bool $recursive = false): int {
       global $DB;
       $usersId = $this->createTestUser($name, 'Campagne', ['entities_id' => $entityId]);
       $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
       $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId, 'is_recursive' => $recursive ? 1 : 0]);
       return $usersId;
   }

    /** @param array<string, mixed> $extra */
   private function campaign(int $entityId, array $extra = []): Campaign {
       $campaign = new Campaign();
       $id = (int) $campaign->add($extra + [
           'name'          => 'PHPUnit campagne responsable',
           'entities_id'   => $entityId,
           'is_recursive'  => 0,
           'date_deadline' => date('Y-m-d', strtotime('+10 days')),
           'users_id'      => 2,
       ]);
       $campaign->getFromDB($id);
       return $campaign;
   }

    /** @param array<string, mixed> $extra */
   private function attestation(Campaign $campaign, int $usersId, int $status, array $extra = []): int {
       return (int) (new Attestation())->add($extra + [
           'plugin_assetsign_campaigns_id' => $campaign->getID(),
           'users_id'                      => $usersId,
           'entities_id'                   => $campaign->fields['entities_id'],
           'status'                        => $status,
           'items'                         => '[]',
       ]);
   }

    /**
     * @param array{status?: string, name?: string, users_id_manager?: int} $filters
     * @return list<string>
     */
   private function names(array $filters): array {
       $names = array_map(static fn (Campaign $c): string => (string) $c->fields['name'], Campaign::findVisible($filters));
       $names = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'PHPUnit573')));
       sort($names);
       return $names;
   }

   public function testListIsFilteredByStatusNameAndManager(): void {
       $entityId = $this->entity('filtres');
       $manager = $this->person($entityId, 'Fanny');
       $this->campaign($entityId, ['name' => 'PHPUnit573 ouverte 100%', 'users_id_manager' => $manager]);
       $this->campaign($entityId, ['name' => 'PHPUnit573 retard', 'date_deadline' => date('Y-m-d', strtotime('-2 days'))]);
       $this->campaign($entityId, ['name' => 'PHPUnit573 close', 'status' => CampaignLogic::CAMPAIGN_CLOSED]);

       $this->assertCount(3, $this->names([]));
       $this->assertSame(['PHPUnit573 ouverte 100%', 'PHPUnit573 retard'], $this->names(['status' => Campaign::FILTER_OPEN]));
       $this->assertSame(['PHPUnit573 retard'], $this->names(['status' => Campaign::FILTER_LATE]));
       $this->assertSame(['PHPUnit573 close'], $this->names(['status' => Campaign::FILTER_CLOSED]));
       $this->assertCount(3, $this->names(['status' => 'inconnu']));
       $this->assertSame(['PHPUnit573 ouverte 100%'], $this->names(['name' => '100%']));
       $this->assertSame([], $this->names(['name' => '3_o']), 'Le caractère _ n\'est pas un joker.');
       $this->assertSame(['PHPUnit573 ouverte 100%'], $this->names(['users_id_manager' => $manager]));
       $this->assertArrayHasKey($manager, Campaign::getVisibleManagers());
       $this->assertSame([Campaign::FILTER_OPEN, Campaign::FILTER_LATE, Campaign::FILTER_CLOSED], array_keys(Campaign::getStatusFilters()));

       // Une session limitée à une autre entité ne voit rien.
       $saved = [$_SESSION['glpiactiveentities'], $_SESSION['glpishowallentities'] ?? null];
       $other = $this->entity('filtres autre');
      try {
          $_SESSION['glpiactiveentities'] = [$other => $other];
          $_SESSION['glpishowallentities'] = 0;
          $this->assertSame([], $this->names([]));
      } finally {
          [$_SESSION['glpiactiveentities'], $_SESSION['glpishowallentities']] = $saved;
      }
   }

   public function testManagerMustBeActiveAndAuthorizedInTheScope(): void {
       global $DB;
       $parent = $this->entity('parent');
       $child = $this->entity('enfant', $parent);
       $inChild = $this->person($child, 'Gilles');
       $inParent = $this->person($parent, 'Hugo');
       $fromAbove = $this->person($parent, 'Ines', true);

       $this->assertTrue(Campaign::isEligibleManager($inChild, $child, false));
       $this->assertFalse(Campaign::isEligibleManager($inChild, $parent, false));
       $this->assertTrue(Campaign::isEligibleManager($inChild, $parent, true), 'Sous-entités incluses.');
       $this->assertFalse(Campaign::isEligibleManager($inParent, $child, false));
       $this->assertTrue(Campaign::isEligibleManager($fromAbove, $child, false), 'Habilitation récursive.');
       $this->assertFalse(Campaign::isEligibleManager(0, $child, true));

       $campaign = $this->campaign($child);
       $campaign->setManager($inChild);
       $this->assertSame($inChild, (int) $campaign->fields['users_id_manager']);
       $this->assertTrue($campaign->canBeFollowedBy($inChild));
       $this->assertFalse($campaign->canBeFollowedBy($fromAbove));
       $this->assertFalse($campaign->canBeFollowedBy(0));
       $this->assertSame([$campaign->getID()], array_map(static fn (Campaign $c): int => $c->getID(), Campaign::managedBy($inChild)));
       $this->assertSame([], Campaign::managedBy(0));

      try {
          $campaign->setManager($inParent);
          $this->fail('Une personne hors du périmètre ne peut pas être responsable.');
      } catch (\RuntimeException $e) {
          $this->assertSame($inChild, (int) $campaign->fields['users_id_manager']);
      }

       // Habilitation retirée après la nomination : la campagne n'est plus accessible.
       $DB->delete('glpi_profiles_users', ['users_id' => $inChild]);
       $this->assertFalse($campaign->canBeFollowedBy($inChild));
       $this->assertSame([], Campaign::managedBy($inChild));

       $campaign->setManager(0);
       $this->assertSame(0, (int) $campaign->fields['users_id_manager']);
       $campaign->close();
       $this->expectException(\RuntimeException::class);
       $campaign->setManager($fromAbove);
   }

   public function testLaunchRefusesAManagerOutOfScope(): void {
       $entityId = $this->entity('lancement');
       $outsider = $this->person($this->entity('ailleurs'), 'Jules');
       $manager = $this->person($entityId, 'Karim');
       $input = ['name' => 'PHPUnit lancement', 'entities_id' => $entityId, 'is_recursive' => false, 'groups_id' => 0, 'profiles_id' => 0, 'date_deadline' => ''];

       $campaign = Campaign::launch($input + ['users_id_manager' => $manager]);
       $this->assertSame($manager, (int) $campaign->fields['users_id_manager']);

       $this->expectException(\RuntimeException::class);
       Campaign::launch($input + ['users_id_manager' => $outsider]);
   }

   public function testManagerClosesOnlyWhenAllowed(): void {
       global $DB;
       $entityId = $this->entity('cloture');
       $manager = $this->person($entityId, 'Lea');
       $campaign = $this->campaign($entityId, ['users_id_manager' => $manager]);
       $attestationId = $this->attestation($campaign, $manager, CampaignLogic::ATTESTATION_PENDING);

       foreach ([$manager, 2] as $usersId) {
          try {
              $campaign->closeAsManager($usersId);
              $this->fail('Clôture anticipée ou par une autre personne : refusée.');
          } catch (\RuntimeException $e) {
              $this->assertTrue($campaign->isOpen());
          }
       }

       $DB->update(Attestation::getTable(), ['status' => CampaignLogic::ATTESTATION_CONFIRMED], ['id' => $attestationId]);
       $campaign->closeAsManager($manager);
       $this->assertFalse($campaign->isOpen());

       $late = $this->campaign($entityId, ['users_id_manager' => $manager, 'date_deadline' => date('Y-m-d', strtotime('-1 day'))]);
       $this->attestation($late, $manager, CampaignLogic::ATTESTATION_PENDING);
       $this->assertTrue($late->canBeClosedByManager());
       $permanent = $this->campaign($entityId, ['users_id_manager' => $manager, 'is_on_demand' => 1, 'date_deadline' => null]);
       $this->attestation($permanent, $manager, CampaignLogic::ATTESTATION_CONFIRMED);
       $this->assertFalse($permanent->canBeClosedByManager(), 'Une campagne permanente ne se clôture pas.');
   }

   public function testDeletionNeedsTheDedicatedRight(): void {
       $campaign = $this->campaign($this->entity('droit'));
       $this->assertTrue((bool) $campaign->can($campaign->getID(), PURGE));

       $_SESSION['glpiactiveprofile'][Profile::RIGHT_CAMPAIGN] = 0;
       $this->assertFalse((bool) $campaign->can($campaign->getID(), PURGE));
       $this->assertFalse((bool) $campaign->can($campaign->getID(), DELETE));
       $this->assertTrue((bool) $campaign->can($campaign->getID(), UPDATE), 'Le suivi reste au droit des fiches.');

       $fields = array_column(Profile::getRightsMatrix(), 'rights', 'field');
       $this->assertSame([PURGE], array_keys($fields[Profile::RIGHT_CAMPAIGN]));
   }

   public function testDeletionKeepsTheSignedPdfAndItsHash(): void {
       $entityId = $this->entity('suppression');
       $signer = $this->person($entityId, 'Marc');
       $campaign = $this->campaign($entityId);
       $document = new \Document();
       $documentsId = (int) $document->add(['name' => 'PHPUnit attestation signée', 'entities_id' => $entityId]);
       $hash = hash('sha256', 'PHPUnit');
       $attestationId = $this->attestation($campaign, $signer, CampaignLogic::ATTESTATION_CONFIRMED, ['documents_id' => $documentsId, 'signature_hash' => $hash]);
      foreach ([[Attestation::class, $attestationId], ['User', $signer]] as [$itemtype, $itemsId]) {
          (new \Document_Item())->add(['documents_id' => $documentsId, 'itemtype' => $itemtype, 'items_id' => $itemsId]);
      }
       $id = $campaign->getID();
       $this->assertSame(['signed' => 1, 'discrepancy' => 0, 'answers' => 1], $campaign->getDeletionImpact());

       // Sans la confirmation : rien n'est supprimé.
       $this->assertFalse($campaign->delete(['id' => $id], true));
       $this->assertSame(1, countElementsInTable(Attestation::getTable(), ['id' => $attestationId]));
       unset($_SESSION['MESSAGE_AFTER_REDIRECT']);

       $this->assertTrue($campaign->delete(['id' => $id, '_confirm_answers' => true], true));
       $this->assertSame(0, countElementsInTable(Campaign::getTable(), ['id' => $id]));
       $this->assertSame(0, countElementsInTable(Attestation::getTable(), ['plugin_assetsign_campaigns_id' => $id]));
       // Le PDF signé reste, lié à la personne, avec son empreinte.
       $this->assertTrue($document->getFromDB($documentsId));
       $this->assertStringContainsString($hash, (string) $document->fields['comment']);
       $this->assertSame(1, countElementsInTable('glpi_documents_items', ['documents_id' => $documentsId, 'itemtype' => 'User', 'items_id' => $signer]));
       $this->assertSame(0, countElementsInTable('glpi_documents_items', ['itemtype' => Attestation::class, 'items_id' => $attestationId]));
   }

   public function testACampaignWithoutAnswerIsDeletedWithoutConfirmation(): void {
       $entityId = $this->entity('test');
       $campaign = $this->campaign($entityId);
       $this->attestation($campaign, $this->person($entityId, 'Nora'), CampaignLogic::ATTESTATION_PENDING);
       $id = $campaign->getID();
       $this->assertTrue($campaign->delete(['id' => $id], true));
       $this->assertSame(0, countElementsInTable(Attestation::getTable(), ['plugin_assetsign_campaigns_id' => $id]));
   }

   public function testConfigurationAndManagerPagesEscapeValues(): void {
       $entityId = $this->entity('rendu');
       $manager = $this->person($entityId, 'Olga');
       $groupsId = (int) (new \Group())->add(['name' => 'PHPUnit <i>groupe</i>', 'entities_id' => $entityId]);
       $campaign = $this->campaign($entityId, ['name' => '<b>x</b>', 'groups_id' => $groupsId, 'profiles_id' => 1, 'is_recursive' => 1, 'users_id_manager' => $manager]);
       $this->attestation($campaign, $manager, CampaignLogic::ATTESTATION_CONFIRMED, ['comment' => 'Commentaire confidentiel', 'date_answered' => date('Y-m-d H:i:s')]);

       $summary = $campaign->getConfigurationSummary();
       $this->assertCount(10, $summary);
       $values = array_column($summary, 'value');
       $this->assertStringContainsString('groupe', $values[3]);
       $this->assertNotContains('', $values);
       $bare = $this->campaign($entityId, ['users_id' => 0, 'type' => CampaignLogic::TYPE_CHARTER, 'date_deadline' => null]);
       $this->assertNotContains('', array_column($bare->getConfigurationSummary(), 'value'));

       $renderer = TemplateRenderer::getInstance();
       $common = [
           'campaign' => $campaign->fields, 'is_charter' => false, 'is_open' => true, 'is_past_deadline' => false,
           'stats' => $campaign->getStats(), 'lines' => $campaign->getReportLines(), 'status_labels' => Attestation::getStatusLabels(),
           'action' => '/x', 'csrf_token' => 'token',
       ];
       $html = $renderer->render('@assetsign/my_campaign.html.twig', $common + ['can_close' => true, 'back_url' => '/x']);
       $this->assertStringNotContainsString('<b>x</b>', $html);
       $this->assertStringNotContainsString('Commentaire confidentiel', $html, 'Le responsable voit qui a répondu, pas les commentaires.');
       $this->assertStringContainsString('name="close_campaign"', $html);
       $this->assertStringNotContainsString('name="close_campaign"', $renderer->render('@assetsign/my_campaign.html.twig', $common + ['can_close' => false, 'back_url' => '/x']));

       $form = $common + [
           'configuration' => $summary, 'manager_name' => 'Olga', 'manager_dropdown' => '', 'gap_labels' => Attestation::getGapLabels(),
           'charter' => null, 'can_manage' => true, 'list_url' => '/x', 'attestation_url' => '/x', 'ticket_url' => '/x',
           'deletion_impact' => $campaign->getDeletionImpact(),
       ];
       $html = $renderer->render('@assetsign/campaign_form.html.twig', $form + ['can_purge' => true]);
       $this->assertStringNotContainsString('<i>groupe</i>', $html);
       $this->assertStringContainsString('name="confirm_answers"', $html);
       $this->assertStringContainsString('assetsign-campaign-configuration', $html);
       $this->assertStringNotContainsString('name="purge"', $renderer->render('@assetsign/campaign_form.html.twig', $form + ['can_purge' => false]));
   }
}
