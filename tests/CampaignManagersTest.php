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
use GlpiPlugin\Assetsign\CampaignManagers;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\CampaignScope;
use GlpiPlugin\Assetsign\Charter;
use GlpiPlugin\Assetsign\CharterCompliance;
use GlpiPlugin\Assetsign\Install\Backup;

/**
 * Issues #696, #698 et #700 : plusieurs responsables par campagne, aide derrière un bouton « ? », charte
 * montrée avec son type de campagne, historique de la charte d'une campagne.
 */
final class CampaignManagersTest extends AssetsignTestCase
{
   private int $entityId;

   protected function setUp(): void {
       parent::setUp();
       $this->entityId = $this->createTestEntity(0, 'PHPUnit Responsables');
   }

   private function person(string $name, ?int $entityId = null): int {
       global $DB;
       $usersId = $this->createTestUser($name, 'Responsable', ['entities_id' => $entityId ?? $this->entityId]);
       $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
       $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $entityId ?? $this->entityId, 'is_recursive' => 0]);
       return $usersId;
   }

   /** @param array<string, mixed> $extra */
   private function campaign(array $extra = []): Campaign {
       $campaign = new Campaign();
       $id = (int) $campaign->add($extra + [
           'name' => 'PHPUnit696', 'entities_id' => $this->entityId, 'is_recursive' => 0, 'status' => CampaignLogic::CAMPAIGN_OPEN,
           'date_deadline' => date('Y-m-d', strtotime('+10 days')),
       ]);
       $this->assertGreaterThan(0, $id);
       $campaign->getFromDB($id);
       return $campaign;
   }

   /** @return list<int> */
   private static function ids(Campaign ...$campaigns): array {
       return array_map(static fn (Campaign $c): int => $c->getID(), array_values($campaigns));
   }

   public function testInputAcceptsOnePersonOrAList(): void {
       $this->assertSame([5], CampaignManagers::fromInput('5'));
       $this->assertSame([5, 7], CampaignManagers::fromInput(['5', 7, '5', '0', 'x', -3, [9]]));
       $this->assertSame([], CampaignManagers::fromInput(0));
       $this->assertSame([], CampaignManagers::fromInput(null));
       $this->assertContains(CampaignManagers::TABLE, Backup::TABLES);
   }

   public function testEveryManagerHasTheSameAccess(): void {
       [$first, $second, $other] = [$this->person('Ana'), $this->person('Ben'), $this->person('Cid')];
       $campaign = Campaign::launch([
           'name' => 'PHPUnit696 lancée', 'entities_id' => $this->entityId, 'is_recursive' => false, 'date_deadline' => '',
           'type' => CampaignLogic::TYPE_HOLDING, 'users_id_manager' => [$first, $second],
       ]);
       $this->assertNotNull($campaign);
       $this->assertSame([$first, $second], $campaign->managerIds());
       $unmanaged = $this->campaign();

       $saved = $_SESSION['glpiactiveprofile'][Campaign::RIGHTNAME] ?? null;
       $login = $_SESSION['glpiID'] ?? null;
       $_SESSION['glpiactiveprofile'][Campaign::RIGHTNAME] = 0;
      try {
         foreach ([[$first, true], [$second, true], [$other, false]] as [$usersId, $expected]) {
             $_SESSION['glpiID'] = $usersId;
             $this->assertSame($expected, $campaign->canBeFollowedBy($usersId));
             $this->assertSame($expected, (new CampaignPeople($campaign))->canManage());
             $this->assertFalse((new CampaignPeople($unmanaged))->canManage());
             $this->assertSame($expected ? self::ids($campaign) : [], self::ids(...Campaign::managedBy($usersId)));
         }
      } finally {
          $_SESSION['glpiactiveprofile'][Campaign::RIGHTNAME] = $saved;
          $_SESSION['glpiID'] = $login;
      }

       // Le filtre de la liste trouve la campagne par chacun d'eux, et elle seule.
      foreach ([$first, $second] as $usersId) {
          $this->assertSame(self::ids($campaign), self::ids(...Campaign::findVisible(['users_id_manager' => $usersId])));
          $this->assertArrayHasKey($usersId, Campaign::getVisibleManagers());
      }
       $this->assertSame([], Campaign::findVisible(['users_id_manager' => $other]));

       // Le second peut clôturer, comme le premier.
       $late = $this->campaign(['users_id_manager' => [$first, $second], 'date_deadline' => date('Y-m-d', strtotime('-1 day'))]);
       (new Attestation())->add([
           'plugin_assetsign_campaigns_id' => $late->getID(), 'users_id' => $other, 'entities_id' => $this->entityId,
           'status' => CampaignLogic::ATTESTATION_PENDING, 'items' => '[]',
       ]);
       $late->closeAsManager($second);
       $this->assertFalse($late->isOpen());
   }

   public function testChangingManagersIsControlledAndLogged(): void {
       [$first, $second] = [$this->person('Dan'), $this->person('Eve')];
       $outsider = $this->person('Fay', $this->createTestEntity(0, 'PHPUnit Ailleurs'));
       $campaign = $this->campaign(['users_id_manager' => $first]);
       $this->assertSame([$first], $campaign->managerIds(), 'Ancien format : une seule personne.');

       $campaign->setManagers([$first, $second]);
      try {
          $campaign->setManagers([$second, $outsider]);
          $this->fail('Personne hors du périmètre.');
      } catch (\RuntimeException $e) {
          $this->assertStringContainsString(getUserName($outsider), $e->getMessage());
          $this->assertSame([$first, $second], $campaign->managerIds(), 'Rien n\'est changé.');
      }
       $campaign->setManagers([$second]);
       $this->assertSame([$second], $campaign->managerIds());
       $this->assertFalse($campaign->canBeFollowedBy($first));
       $history = implode("\n", array_column((new CampaignPeople($campaign))->history(), 'message'));
       $this->assertSame(1, substr_count($history, getUserName($second)));
       $this->assertSame(1, substr_count($history, getUserName($first)));

       $campaign->close();
       $this->expectException(\RuntimeException::class);
       $campaign->setManagers([]);
   }

   public function testUpdatesFromTheApiFollowTheSameRules(): void {
       $manager = $this->person('Gus');
       $outsider = $this->person('Hal', $this->createTestEntity(0, 'PHPUnit API'));
       $campaign = $this->campaign();
       $id = $campaign->getID();
       $this->assertSame([], $campaign->fields['managers']);
       $this->assertTrue($campaign->update(['id' => $id, 'users_id_manager' => $manager, 'managers' => [1]]));
       $campaign->getFromDB($id);
       $this->assertSame([$manager], $campaign->fields['managers']);
       $this->assertFalse($campaign->update(['id' => $id, 'users_id_manager' => [$outsider], 'name' => 'Refusée']));
       $campaign->getFromDB($id);
       $this->assertSame(['PHPUnit696', [$manager]], [$campaign->fields['name'], $campaign->fields['managers']]);
       $this->assertFalse((new Campaign())->add(['name' => 'Refusée', 'entities_id' => $this->entityId, 'is_recursive' => 0, 'users_id_manager' => $outsider]));
       unset($_SESSION['MESSAGE_AFTER_REDIRECT']);
   }

   public function testDisabledAndDeletedAccounts(): void {
       global $DB;
       [$disabled, $deleted, $active, $added] = [$this->person('Ida'), $this->person('Jim'), $this->person('Kay'), $this->person('Lou')];
       $campaign = $this->campaign(['users_id_manager' => [$disabled, $deleted, $active]]);
       $DB->update('glpi_users', ['is_active' => 0], ['id' => $disabled]);
       $DB->update('glpi_users', ['is_deleted' => 1], ['id' => $deleted]);

       $this->assertFalse($campaign->canBeFollowedBy($disabled));
       $this->assertFalse($campaign->canBeFollowedBy($deleted));
       $this->assertTrue($campaign->canBeFollowedBy($active));
       $this->assertSame([$disabled, $deleted], CampaignManagers::withoutAccess($campaign));
       // Ils n'empêchent pas de changer les autres.
       $campaign->setManagers([$disabled, $deleted, $active, $added]);
       $this->assertSame([$disabled, $deleted, $active, $added], $campaign->managerIds());

       $other = $this->campaign(['users_id_manager' => $active]);
       $user = new \User();
       $user->getFromDB($deleted);
       plugin_assetsign_target_purge($user);
       $this->assertSame([$disabled, $active, $added], $campaign->managerIds());

       $this->assertTrue($campaign->delete(['id' => $campaign->getID()], true));
       $this->assertSame(0, countElementsInTable(CampaignManagers::TABLE, ['plugin_assetsign_campaigns_id' => $campaign->getID()]));
       $this->assertSame([$active], $other->managerIds());
   }

   public function testHistoryLinkOnlyForTheCharterOfTheCampaign(): void {
       $charter = new Charter();
       $chartersId = (int) $charter->add(['name' => 'PHPUnit charte', 'entities_id' => $this->entityId, 'content' => 'Texte', 'revision' => '1']);
       $withCharter = $this->campaign(['type' => CampaignLogic::TYPE_CHARTER, 'plugin_assetsign_charters_id' => $chartersId]);
       $this->assertStringEndsWith('charterversions.php?campaigns_id=' . $withCharter->getID(), $withCharter->versionsUrl());
       $this->assertSame('', $this->campaign()->versionsUrl(), 'Attestation de détention.');
       $this->assertNotSame('', $this->campaign(['type' => CampaignLogic::TYPE_CHARTER])->versionsUrl(), 'Charte historique, sans fiche.');
       $this->assertSame('', $this->campaign(['type' => CampaignLogic::TYPE_CHARTER, 'plugin_assetsign_charters_id' => 999999999])->versionsUrl());

       $saved = [$_SESSION['glpiactiveentities'], $_SESSION['glpishowallentities'] ?? null];
      try {
          $_SESSION['glpiactiveentities'] = [999999999 => 999999999];
          $_SESSION['glpishowallentities'] = 0;
          $this->assertSame('', $withCharter->versionsUrl(), 'Charte d\'une entité non visible.');
      } finally {
          [$_SESSION['glpiactiveentities'], $_SESSION['glpishowallentities']] = $saved;
      }
   }

   public function testComplianceCampaignAcceptsSeveralManagers(): void {
       [$first, $second] = [$this->person('Max'), $this->person('Nel')];
       $charter = new Charter();
       $charter->getFromDB((int) $charter->add([
           'name' => 'PHPUnit conformité', 'entities_id' => $this->entityId, 'content' => 'Texte', 'revision' => '1', 'is_active' => 1, 'signer_scope' => 1,
       ]));
       $saved = $_SESSION['glpiactive_entity'];
      try {
          $_SESSION['glpiactive_entity'] = $this->entityId;
          $campaign = (new CharterCompliance($charter))->launchCampaign(['people' => $first . ',' . $second, 'users_id_manager' => [(string) $first, (string) $second]]);
      } finally {
          $_SESSION['glpiactive_entity'] = $saved;
      }
       $this->assertSame([$first, $second], $campaign?->managerIds());
   }

   /** Chaque bouton « ? » nomme son sujet et commande un texte fermé, présent une seule fois. */
   private function assertHelp(string $html, int $expected): \DOMXPath {
       $page = new \DOMDocument();
       @$page->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>');
       $xpath = new \DOMXPath($page);
       $buttons = $xpath->query('//button[@data-assetsign-help]');
       $this->assertSame($expected, $buttons->length);
      foreach ($buttons as $button) {
          $this->assertInstanceOf(\DOMElement::class, $button);
          $this->assertSame('button', $button->getAttribute('type'));
          $this->assertSame('false', $button->getAttribute('aria-expanded'));
          $this->assertNotSame('', trim($button->getAttribute('aria-label')));
          $this->assertSame(1, $xpath->query('//*[@id="' . $button->getAttribute('aria-controls') . '"][@hidden]')->length);
          $this->assertSame(0, $xpath->query('ancestor::label', $button)->length, 'Un bouton dans un libellé cocherait le choix.');
      }
       return $xpath;
   }

   public function testNewCampaignFormHasOneHelpPerChoice(): void {
       $render = fn (array $charters, bool $ready): string => TemplateRenderer::getInstance()->render('@assetsign/campaign_form.html.twig', [
           'campaign' => null, 'charters' => $charters, 'charter_ready' => $ready, 'office_ready' => true, 'entity_id' => $this->entityId,
           'entity_name' => 'PHPUnit', 'manager_dropdown' => Campaign::managersDropdown([], $this->entityId, false, 1), 'scope' => CampaignScope::formData($this->entityId),
           'default_deadline' => '2027-01-31', 'action' => '/x', 'list_url' => '/x', 'csrf_token' => 'token',
       ]);
       $xpath = $this->assertHelp($render([['id' => 4, 'name' => '<b>charte</b>', 'revision' => '2']], true), 7);
       $this->assertSame(3, $xpath->query('//input[@type="radio"][@name="type"]')->length);
       // Sans JavaScript, la liste reste visible : c'est le script qui la cache.
       $this->assertSame(1, $xpath->query('//div[@data-assetsign-shown-by="campaign-type-charter"]//select[@name="charters_id"]')->length);
       $this->assertSame(0, $xpath->query('//div[@data-assetsign-shown-by][contains(@class, "d-none")]')->length);
       $this->assertSame(1, $xpath->query('//select[@name="users_id_manager[]"][@multiple]')->length);

       // Ce qui bloque un choix n'est jamais derrière une aide.
       $xpath = $this->assertHelp($render([], false), 7);
       $this->assertSame(1, $xpath->query('//input[@id="campaign-type-charter"][@disabled]')->length);
       $this->assertSame(1, $xpath->query('//p[contains(@class, "text-warning")][not(ancestor::*[@hidden])]')->length);
   }

   public function testListShowsManagersFiltersAndHelp(): void {
       $row = [
           'id' => 1, 'name' => '<b>x</b>', 'is_open' => true, 'is_charter' => true, 'is_terms' => false, 'is_office' => false, 'is_on_demand' => false,
           'date_deadline' => null, 'date_creation' => '2027-01-01 10:00:00', 'managers' => ['Ana <i>A</i>', 'Ben'],
           'stats' => ['response_rate' => 0, 'responded' => 0, 'total' => 1, 'discrepancy' => 0],
       ];
       $common = [
           'office_ready' => true, 'status_filters' => Campaign::getStatusFilters(), 'managers' => [7 => 'Ana', 8 => 'Ben'],
           'list_url' => '/x', 'form_url' => '/y', 'active_entity' => 0, 'can_create' => false,
       ];
       $none = ['status' => '', 'name' => '', 'users_id_manager' => 0];
       $html = TemplateRenderer::getInstance()->render('@assetsign/campaign_list.html.twig', $common + ['rows' => [$row], 'filters' => $none]);
       $xpath = $this->assertHelp($html, 1);
       $this->assertStringContainsString('Ana &lt;i&gt;A&lt;/i&gt;, Ben', $html);
       $this->assertStringNotContainsString('charterversions.php', $html);
       $this->assertSame(3, $xpath->query('//thead//*[self::input or self::select][@name]')->length);

       // Sans résultat, les filtres restent, avec leur valeur.
       $html = TemplateRenderer::getInstance()->render('@assetsign/campaign_list.html.twig', $common + ['rows' => [], 'filters' => ['users_id_manager' => 8] + $none]);
       $xpath = $this->assertHelp($html, 1);
       $this->assertSame(1, $xpath->query('//thead//option[@value="8"][@selected]')->length);
       // Aucune campagne : pas de tableau à filtrer.
       $html = TemplateRenderer::getInstance()->render('@assetsign/campaign_list.html.twig', $common + ['rows' => [], 'filters' => $none]);
       $this->assertSame(0, $this->assertHelp($html, 1)->query('//thead')->length);
   }
}
