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

use CommonITILValidation;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\DisposalRequest;
use GlpiPlugin\Assetsign\MenuSection;
use GlpiPlugin\Assetsign\Profile;
use Ticket;
use TicketValidation;

/**
 * Issue #372 : sortie du parc approuvée par la validation GLPI avant la fiche. Personnes fictives.
 */
final class DisposalRequestTest extends AssetsignTestCase
{
   private const SETTINGS = [
      'enable_don'              => 1,
      'enable_vente'            => 1,
      'enable_destruction'      => 1,
      'disposal_approval_types' => [Assetsign::TYPE_DESTRUCTION, DisposalRequest::TYPE_REFORM],
      'confirm_before_sending'  => Config::SENDING_IMMEDIATE,
   ];

   private int $entity;
   private int $requester;
   private int $approver;
   /** @var array<string, mixed> */
   private array $savedSession;

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $this->entity = $this->createTestEntity(0, 'PHPUnit sortie');
      $_SESSION['glpiactiveentities'][$this->entity] = $this->entity;
      $_SESSION['glpiactiveentities_string'] = "'" . implode("', '", $_SESSION['glpiactiveentities']) . "'";
      $_SESSION['glpiactive_entity'] = $this->entity;
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = ALLSTANDARDRIGHT;
      $this->requester = $this->person('Demandeur');
      $this->approver = $this->person('Approbateur');
      $_SESSION['glpiID'] = $this->requester;
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   /** Compte avec le profil Super-Admin (droit de valider les demandes) dans l'entité de test. */
   private function person(string $name, bool $hasProfile = true): int {
      $id = $this->createTestUser($name, 'Sortie', ['entities_id' => $this->entity]);
      if ($hasProfile) {
         (new \Profile_User())->add(['users_id' => $id, 'profiles_id' => 4, 'entities_id' => $this->entity]);
      }

      return $id;
   }

   /** @param array<string, mixed> $extra */
   private function settings(array $extra = []): void {
      Config::upsertForEntity($this->entity, $extra + self::SETTINGS + ['disposal_approver_id' => $this->approver]);
   }

   private function computer(string $name = 'PHPUnit PC sortie'): \Computer {
      return $this->createTestComputer($this->entity, $name);
   }

   private function answer(DisposalRequest $request, int $status, string $comment = '', ?int $usersId = null): bool {
      $previous = $_SESSION['glpiID'];
      $_SESSION['glpiID'] = $usersId ?? $this->approver;
      $validation = new TicketValidation();
      $this->assertTrue($validation->getFromDB((int) $request->fields['ticketvalidations_id']));
      $isUpdated = (bool) $validation->update(['id' => $validation->getID(), 'status' => $status, 'comment_validation' => $comment]);
      $_SESSION['glpiID'] = $previous;
      $request->getFromDB($request->getID());

      return $isUpdated;
   }

   private function destroy(\Computer $computer): Assetsign {
      return Assetsign::createManual('Computer', $computer->getID(), Assetsign::TYPE_DESTRUCTION, $this->requester);
   }

   private function countSheets(\Computer $computer): int {
      return countElementsInTable(Assetsign::getTable(), ['itemtype' => 'Computer', 'items_id' => $computer->getID()]);
   }

   private function assertRefused(callable $action): string {
      try {
         $action();
      } catch (\RuntimeException $e) {
         return $e->getMessage();
      }
      $this->fail('Une RuntimeException était attendue.');
   }

   private function statusOf(DisposalRequest $request): int {
      $request->getFromDB($request->getID());

      return (int) $request->fields['status'];
   }

   public function testNothingChangesWithoutTheSetting(): void {
      Config::upsertForEntity($this->entity, ['disposal_approval_types' => []] + self::SETTINGS);
      $computer = $this->computer();

      $this->assertFalse(DisposalRequest::blocks($computer, Assetsign::TYPE_DESTRUCTION));
      $this->assertNull(DisposalRequest::getTabData($computer));
      $this->assertGreaterThan(0, $this->destroy($computer)->getID());
      $this->assertSame([], DisposalRequest::normalizeTypes('pas du json'));
      $this->assertRefused(fn () => DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Motif'));
   }

   public function testSheetIsCreatedOnlyAfterApproval(): void {
      $this->settings();
      $computer = $this->computer();
      $this->assertRefused(fn () => $this->destroy($computer));

      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Écran cassé');
      $ticketsId = (int) $request->fields['tickets_id'];
      $validation = new TicketValidation();
      $this->assertTrue($validation->getFromDB((int) $request->fields['ticketvalidations_id']));
      $this->assertSame([$ticketsId, 'User', $this->approver, CommonITILValidation::WAITING], [
         (int) $validation->fields['tickets_id'], $validation->fields['itemtype_target'],
         (int) $validation->fields['items_id_target'], (int) $validation->fields['status'],
      ]);
      $this->assertSame(1, countElementsInTable('glpi_items_tickets', ['tickets_id' => $ticketsId, 'itemtype' => 'Computer', 'items_id' => $computer->getID()]));
      $this->assertRefused(fn () => $this->destroy($computer));
      $this->assertSame(0, $this->countSheets($computer));

      $this->assertTrue($this->answer($request, CommonITILValidation::ACCEPTED, '<p>D\'accord</p>'));
      $this->assertSame(DisposalRequest::STATUS_APPROVED, (int) $request->fields['status']);
      $this->assertSame($this->approver, (int) $request->fields['users_id_approver']);
      $this->assertSame('D\'accord', $request->fields['answer_comment']);
      $this->assertSame(0, $this->countSheets($computer), 'aucune fiche créée automatiquement');

      $sheet = $this->destroy($computer);
      $this->assertSame($ticketsId, (int) $sheet->fields['tickets_id']);
      $this->assertSame(DisposalRequest::STATUS_DONE, $this->statusOf($request));
      $this->assertSame($sheet->getID(), (int) $request->fields['plugin_assetsign_assetsigns_id']);
      $this->assertGreaterThanOrEqual(3, countElementsInTable('glpi_logs', [
         'itemtype' => 'Computer', 'items_id' => $computer->getID(), 'linked_action' => \Log::HISTORY_LOG_SIMPLE_MESSAGE,
      ]));
   }

   public function testOneApprovalAllowsOneSheet(): void {
      $this->settings();
      $computer = $this->computer();
      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');
      $this->answer($request, CommonITILValidation::ACCEPTED);
      $sheet = $this->destroy($computer);
      $this->assertRefused(fn () => $this->destroy($computer));

      // Fiche annulée : la sortie n'a pas eu lieu, l'accord vaut encore.
      $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_CANCELLED]);
      $second = $this->destroy($computer);
      $this->statusOf($request);
      $this->assertSame($second->getID(), (int) $request->fields['plugin_assetsign_assetsigns_id']);
   }

   public function testRequesterNeverAnswersTheirOwnRequest(): void {
      $group = (int) (new \Group())->add(['name' => 'PHPUnit approbateurs', 'entities_id' => $this->entity]);
      foreach ([$this->requester, $this->approver] as $usersId) {
         (new \Group_User())->add(['groups_id' => $group, 'users_id' => $usersId]);
      }
      $this->settings(['disposal_approver_id' => 0, 'disposal_approver_group_id' => $group]);
      $computer = $this->computer();
      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');

      $this->assertFalse($this->answer($request, CommonITILValidation::ACCEPTED, '', $this->requester));
      $this->assertSame(DisposalRequest::STATUS_WAITING, (int) $request->fields['status']);
      $this->assertFalse(DisposalRequest::getTabData($computer)['requests'][0]['can_answer']);
      $this->assertTrue($this->answer($request, CommonITILValidation::ACCEPTED));
      $this->assertSame(DisposalRequest::STATUS_APPROVED, (int) $request->fields['status']);
   }

   public function testApproverCannotPropose(): void {
      $this->settings();
      $computer = $this->computer();
      $_SESSION['glpiID'] = $this->approver;
      $before = countElementsInTable(Ticket::getTable());

      $this->assertRefused(fn () => DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Motif'));
      $this->assertSame($before, countElementsInTable(Ticket::getTable()));
   }

   public function testRefusalNeedsAReason(): void {
      $this->settings();
      $computer = $this->computer();
      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');

      $this->assertFalse($this->answer($request, CommonITILValidation::REFUSED));
      $this->assertSame(DisposalRequest::STATUS_WAITING, (int) $request->fields['status']);
      $this->assertTrue($this->answer($request, CommonITILValidation::REFUSED, 'Encore réparable'));
      $this->assertSame(DisposalRequest::STATUS_REFUSED, (int) $request->fields['status']);
      $this->assertSame('Encore réparable', $request->fields['answer_comment']);
      $this->assertRefused(fn () => $this->destroy($computer));

      // Nouvelle proposition possible, la première reste dans l'historique.
      DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Réparation refusée');
      $this->assertCount(2, DisposalRequest::getTabData($computer)['requests']);
   }

   public function testWithdrawnApprovalBlocksAgain(): void {
      $this->settings();
      $computer = $this->computer();
      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');
      $this->answer($request, CommonITILValidation::ACCEPTED);
      $this->answer($request, CommonITILValidation::WAITING);

      $this->assertSame(DisposalRequest::STATUS_WAITING, (int) $request->fields['status']);
      $this->assertSame(0, (int) $request->fields['users_id_approver']);
      $this->assertNull($request->fields['date_answered']);
      $this->assertRefused(fn () => $this->destroy($computer));
   }

   public function testApprovalIsReadInGlpiAndForTheSameEntity(): void {
      global $DB;
      $this->settings();
      $computer = $this->computer();
      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');
      // Statut écrit sans réponse de l'approbateur : sans effet.
      $DB->update(DisposalRequest::getTable(), ['status' => DisposalRequest::STATUS_APPROVED], ['id' => $request->getID()]);
      $this->assertTrue(DisposalRequest::blocks($computer, Assetsign::TYPE_DESTRUCTION));

      $this->answer($request, CommonITILValidation::ACCEPTED);
      $this->assertFalse(DisposalRequest::blocks($computer, Assetsign::TYPE_DESTRUCTION));
      $child = $this->createTestEntity($this->entity, 'PHPUnit sortie fille');
      $computer->fields['entities_id'] = $child;
      $this->assertTrue(DisposalRequest::blocks($computer, Assetsign::TYPE_DESTRUCTION));
   }

   public function testStatusChangeCreatesNoSheetBeforeApproval(): void {
      $state = $this->createTestState('PHPUnit à détruire');
      $this->settings(['destruction_states' => [$state]]);
      foreach ([0, $this->approver] as $holder) {
         $computer = $this->computer('PHPUnit PC statut ' . $holder);
         $computer->update(['id' => $computer->getID(), 'users_id' => $holder, '_assetsign_handed_item' => true]);
         $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
         $computer->update(['id' => $computer->getID(), 'states_id' => $state]);
         $this->assertSame(0, countElementsInTable(Assetsign::getTable(), [
            'itemtype' => 'Computer', 'items_id' => $computer->getID(), 'type' => Assetsign::TYPE_DESTRUCTION,
         ]));
         $this->assertNotEmpty($_SESSION['MESSAGE_AFTER_REDIRECT'][WARNING] ?? []);
      }
   }

   public function testDirectSheetIsRefusedToo(): void {
      $this->settings();
      $computer = $this->computer();
      $input = ['entities_id' => $this->entity, 'itemtype' => 'Computer', 'items_id' => $computer->getID(), 'users_id' => $this->requester];
      $this->assertFalse((new Assetsign())->add($input + ['type' => Assetsign::TYPE_DESTRUCTION]));

      // Changer le type d'une fiche permise n'évite pas l'approbation.
      $sheet = new Assetsign();
      $id = (int) $sheet->add($input + ['type' => Assetsign::TYPE_DON]);
      $sheet->update(['id' => $id, 'type' => Assetsign::TYPE_DESTRUCTION, 'observations' => 'note']);
      $sheet->getFromDB($id);
      $this->assertSame(Assetsign::TYPE_DON, (int) $sheet->fields['type']);
   }

   public function testReformDateWaitsForApproval(): void {
      $state = $this->createTestState('PHPUnit réformé');
      $this->settings(['reforme_states' => [$state]]);
      $computer = $this->computer();
      $computer->update(['id' => $computer->getID(), 'states_id' => $state]);
      $infocom = new \Infocom();
      $this->assertFalse($infocom->getFromDBforDevice('Computer', $computer->getID()));

      $request = DisposalRequest::propose($computer, DisposalRequest::TYPE_REFORM, 'Amorti');
      $this->assertRefused(fn () => $request->recordReform());
      $this->answer($request, CommonITILValidation::ACCEPTED);
      $this->assertTrue(DisposalRequest::getTabData($computer)['requests'][0]['can_reform']);
      $request->recordReform();
      $this->assertTrue($infocom->getFromDBforDevice('Computer', $computer->getID()));
      $this->assertStringStartsWith(date('Y-m-d'), (string) $infocom->fields['decommission_date']);
      $this->assertSame(DisposalRequest::STATUS_DONE, $this->statusOf($request));
      $this->assertRefused(fn () => $request->recordReform());

      // Accord donné avant le changement de statut : la date est posée par le statut, comme avant.
      $other = $this->computer('PHPUnit PC réforme 2');
      $second = DisposalRequest::propose($other, DisposalRequest::TYPE_REFORM, 'Amorti');
      $this->answer($second, CommonITILValidation::ACCEPTED);
      $other->update(['id' => $other->getID(), 'states_id' => $state]);
      $this->assertTrue($infocom->getFromDBforDevice('Computer', $other->getID()));
      $this->assertSame(DisposalRequest::STATUS_DONE, $this->statusOf($second));
   }

   public function testCancelAndPurge(): void {
      $this->settings();
      $computer = $this->computer();
      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');
      $this->assertRefused(fn () => DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Doublon'));
      $request->cancel();
      $this->assertSame(DisposalRequest::STATUS_CANCELLED, $this->statusOf($request));
      $this->assertFalse((new TicketValidation())->getFromDB((int) $request->fields['ticketvalidations_id']));
      $this->assertRefused(fn () => $request->cancel());

      $approved = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');
      $this->answer($approved, CommonITILValidation::ACCEPTED);
      (new Ticket())->delete(['id' => (int) $approved->fields['tickets_id']], true);
      $this->assertSame(DisposalRequest::STATUS_CANCELLED, $this->statusOf($approved));
      $this->assertTrue(DisposalRequest::blocks($computer, Assetsign::TYPE_DESTRUCTION));

      $last = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');
      $computer->delete(['id' => $computer->getID()], true);
      $this->assertSame(DisposalRequest::STATUS_CANCELLED, $this->statusOf($last));
      $rows = DisposalRequest::forList(DisposalRequest::search(true, 0, 50)['rows']);
      $this->assertContains('PHPUnit PC sortie', array_column($rows, 'item_name'), 'trace gardée après la purge du matériel');
   }

   public function testRightsAndReason(): void {
      $this->settings();
      $computer = $this->computer();
      $this->assertRefused(fn () => DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, '  '));
      $this->assertRefused(fn () => DisposalRequest::propose($computer, Assetsign::TYPE_DON, 'Don non soumis à approbation'));

      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Hors service');
      $this->assertFalse($request->can($request->getID(), UPDATE));
      $this->assertFalse($request->can($request->getID(), PURGE));
      $this->assertFalse(DisposalRequest::canCreate());
      $this->assertFalse(DisposalRequest::canDelete());
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      $this->assertRefused(fn () => $request->cancel());
      $other = $this->computer('PHPUnit PC sortie 2');
      $this->assertRefused(fn () => DisposalRequest::propose($other, Assetsign::TYPE_DESTRUCTION, 'Motif'));
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = ALLSTANDARDRIGHT;
      $_SESSION['glpiactiveprofile'][TicketValidation::$rightname] = 0;
      $this->assertRefused(fn () => DisposalRequest::propose($other, Assetsign::TYPE_DESTRUCTION, 'Motif'));
   }

   public function testSettingsNeedAValidApprover(): void {
      $outsider = $this->person('Sans droit', false);
      $group = (int) (new \Group())->add(['name' => 'PHPUnit groupe vide', 'entities_id' => $this->entity]);
      foreach ([[0, 0], [$outsider, 0], [0, $group]] as [$usersId, $groupsId]) {
         $this->settings(['disposal_approver_id' => $usersId, 'disposal_approver_group_id' => $groupsId]);
         $this->assertSame('[]', Config::getForEntity($this->entity)->fields['disposal_approval_types']);
      }
      $this->settings();
      $fields = Config::getForEntity($this->entity)->fields;
      $this->assertSame('[5,90]', $fields['disposal_approval_types']);
      $this->assertSame($this->approver, (int) $fields['disposal_approver_id']);

      // Approbateur désactivé depuis : la sortie reste bloquée, la demande explique pourquoi.
      (new \User())->update(['id' => $this->approver, 'is_active' => 0]);
      $computer = $this->computer();
      $this->assertRefused(fn () => DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Motif'));
      $this->assertTrue(DisposalRequest::blocks($computer, Assetsign::TYPE_DESTRUCTION));
   }

   public function testScreens(): void {
      $this->settings();
      $this->assertNotFalse(DisposalRequest::getMenuContent());
      $this->assertContains(DisposalRequest::class, MenuSection::groups()['wipe']['pages']);
      $computer = $this->computer('<b>PC sortie</b>');
      $this->assertArrayNotHasKey(Assetsign::TYPE_DESTRUCTION, Assetsign::manualTypesFor($computer));
      $this->assertArrayHasKey(Assetsign::TYPE_DON, Assetsign::manualTypesFor($computer));
      $cards = array_column(Assetsign::actionCards($computer)['cards'], 'reason', 'type');
      $this->assertNotSame('', $cards[Assetsign::TYPE_DESTRUCTION]);
      $this->assertSame('', $cards[Assetsign::TYPE_DON]);

      $twig = TemplateRenderer::getInstance();
      $form = $twig->render('@assetsign/_disposal_requests.html.twig', DisposalRequest::getTabData($computer));
      $this->assertStringContainsString('name="propose"', $form);

      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, '<script>alert(1)</script>');
      $tab = $twig->render('@assetsign/_disposal_requests.html.twig', DisposalRequest::getTabData($computer));
      $this->assertStringNotContainsString('name="propose"', $tab);
      $this->assertStringContainsString('name="cancel"', $tab);
      $ticket = new Ticket();
      $ticket->getFromDB((int) $request->fields['tickets_id']);
      $this->assertStringNotContainsString('<script>', (string) $ticket->fields['content']);
      // Les boutons Approuver et Refuser sont dans le fil du ticket, pas dans l’onglet Validations.
      $this->assertStringContainsString('forcetab=Ticket%24main', $tab);

      $found = DisposalRequest::search(false, 0, 50);
      $list = $twig->render('@assetsign/disposalrequest_list.html.twig', [
         'title' => 'Demandes', 'requests' => DisposalRequest::forList($found['rows']), 'is_history' => false, 'count' => $found['count'],
         'start' => 0, 'limit' => 50, 'action' => DisposalRequest::actionUrl(), 'self_url' => '/disposalrequest.php',
      ]);
      foreach ([$tab, $list] as $html) {
         $this->assertStringContainsString('data-disposal-id="' . $request->getID() . '"', $html);
         $this->assertStringNotContainsString('<script>alert(1)', $html);
         $this->assertStringNotContainsString('<b>PC sortie', $html);
      }
      ob_start();
      Assetsign::showForItem($computer);
      $this->assertStringContainsString('id="assetsign-disposal"', (string) ob_get_clean());
   }

   public function testAnonymizedSheetClearsTheReasons(): void {
      $this->settings();
      $computer = $this->computer();
      $request = DisposalRequest::propose($computer, Assetsign::TYPE_DESTRUCTION, 'Cite une personne');
      $this->answer($request, CommonITILValidation::ACCEPTED, 'Cite une personne');
      $sheet = $this->destroy($computer);
      DisposalRequest::anonymizeForSheet($sheet->getID());

      $this->assertSame(DisposalRequest::STATUS_DONE, $this->statusOf($request));
      $this->assertSame(['', ''], [$request->fields['reason'], $request->fields['answer_comment']]);
      $this->assertSame($this->approver, (int) $request->fields['users_id_approver']);
   }
}
