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
use GlpiPlugin\Assetsign\AssignedItems;
use GlpiPlugin\Assetsign\Attestation;
use GlpiPlugin\Assetsign\Campaign;
use GlpiPlugin\Assetsign\CampaignEquipment;
use GlpiPlugin\Assetsign\CampaignLogic;
use GlpiPlugin\Assetsign\CampaignPeople;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\FloorPlan;
use GlpiPlugin\Assetsign\FloorPlanOutlines;
use GlpiPlugin\Assetsign\NotificationTargetAttestation;
use GlpiPlugin\Assetsign\OfficeConfirmation;
use GlpiPlugin\Assetsign\OfficePlan;
use GlpiPlugin\Assetsign\ProofExport;
use Location;
use PHPUnit\Framework\Attributes\DataProvider;
use User;

/**
 * Issue #670 : campagne de confirmation du bureau d'appartenance.
 */
final class OfficeConfirmationTest extends AssetsignTestCase
{
   private const SQUARE = [[10.0, 10.0], [30.0, 10.0], [30.0, 30.0], [10.0, 30.0]];
   private const OTHER_SQUARE = [[50.0, 50.0], [70.0, 50.0], [70.0, 70.0], [50.0, 70.0]];

   private int $entityId;

   private Location $floor;

   private Location $office;

   private Location $otherOffice;

   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      $this->savedSession = $_SESSION;
      $_SESSION['glpiID'] = 2;
      $_SESSION['glpiname'] = 'phpunit';
      $_SESSION['glpigroups'] ??= [];
      $this->entityId = $this->newEntity();
      $this->activate([$this->entityId]);
      $this->floor = $this->location('Etage bureaux');
      $this->office = $this->location('Bureau 101', $this->floor);
      $this->otherOffice = $this->location('Bureau 102', $this->floor);
   }

   protected function tearDown(): void {
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   private function newEntity(int $enabled = 1): int {
      global $DB;
      $id = $this->createTestEntity(0, 'PHPUnit bureau ' . random_int(1, mt_getrandmax()));
      $DB->updateOrInsert(Config::getTable(), ['enable_floor_plans' => $enabled, 'entities_id' => $id], ['entities_id' => $id]);

      return $id;
   }

   /** @param list<int> $entities */
   private function activate(array $entities): void {
      $_SESSION['glpiactiveentities'] = $entities;
      $_SESSION['glpiactiveentities_string'] = "'" . implode("','", $entities) . "'";
      $_SESSION['glpiactive_entity'] = $entities[0];
   }

   private function location(string $name, ?Location $parent = null, ?int $entityId = null): Location {
      $location = new Location();
      $id = (int) $location->add(['name' => $name, 'locations_id' => $parent?->getID() ?? 0, 'entities_id' => $entityId ?? $this->entityId]);
      self::assertGreaterThan(0, $id);
      $location->getFromDB($id);

      return $location;
   }

   private function plan(Location $location): FloorPlan {
      $path = (string) tempnam(sys_get_temp_dir(), 'phpunit-bureau-');
      imagepng(imagecreatetruecolor(400, 200), $path);
      try {
         FloorPlan::store($location, $path);
      } finally {
         @unlink($path);
      }
      $plan = FloorPlan::forLocation($location->getID());
      self::assertNotNull($plan);

      return $plan;
   }

   private function person(string $name, int $locationsId): int {
      global $DB;
      $usersId = $this->createTestUser($name, 'Bureau', ['entities_id' => $this->entityId]);
      $DB->delete('glpi_profiles_users', ['users_id' => $usersId]);
      $DB->insert('glpi_profiles_users', ['users_id' => $usersId, 'profiles_id' => 1, 'entities_id' => $this->entityId, 'is_recursive' => 0]);
      $this->move($usersId, $locationsId);

      return $usersId;
   }

   private function move(int $usersId, int $locationsId): void {
      global $DB;
      $DB->update('glpi_users', ['locations_id' => $locationsId], ['id' => $usersId]);
   }

   private static function locationOf(int $usersId): int {
      $user = new User();
      $user->getFromDB($usersId);

      return (int) $user->fields['locations_id'];
   }

   /** @param array<string, mixed> $extra */
   private function launch(array $extra = []): Campaign {
      $campaign = Campaign::launch($extra + [
         'name'          => '',
         'type'          => CampaignLogic::TYPE_OFFICE,
         'entities_id'   => $this->entityId,
         'is_recursive'  => false,
         'date_deadline' => date('Y-m-d', strtotime('+30 days')),
      ]);
      self::assertNotNull($campaign);

      return $campaign;
   }

   private function attestation(Campaign $campaign, int $usersId): Attestation {
      $attestation = new Attestation();
      self::assertTrue($attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId]));

      return $attestation;
   }

   private function office(Campaign $campaign, int $usersId): OfficeConfirmation {
      return new OfficeConfirmation($this->attestation($campaign, $usersId));
   }

   /** @return array<string, mixed> ligne du suivi */
   private function line(Campaign $campaign, int $usersId): array {
      $id = $this->attestation($campaign, $usersId)->getID();

      return array_column($campaign->getReportLines(), null, 'id')[$id];
   }

   /** @param callable(): mixed $action */
   private function assertRefused(callable $action, string $why): void {
      try {
         $action();
      } catch (\RuntimeException $e) {
         self::assertNotSame('', $e->getMessage());

         return;
      }
      self::fail($why);
   }

   /** @return array<string, array{array{int, int, int, int, bool}, string, bool}> */
   public static function followUps(): array {
      [$pending, $yes, $no] = [CampaignLogic::ATTESTATION_PENDING, CampaignLogic::ATTESTATION_CONFIRMED, CampaignLogic::ATTESTATION_DISCREPANCY];

      return [
         'sans réponse'                      => [[$pending, 0, 0, 5, false], CampaignLogic::OFFICE_PENDING, false],
         'ignorée'                           => [[CampaignLogic::ATTESTATION_IGNORED, 0, 0, 5, false], CampaignLogic::OFFICE_PENDING, false],
         'confirmé'                          => [[$yes, 5, 0, 5, false], CampaignLogic::OFFICE_CONFIRMED, false],
         'confirmé puis déplacé'             => [[$yes, 5, 0, 6, false], CampaignLogic::OFFICE_CONFIRMED, true],
         'à corriger'                        => [[$no, 5, 6, 5, false], CampaignLogic::OFFICE_TO_FIX, false],
         'corrigé depuis le suivi'           => [[$no, 5, 6, 6, true], CampaignLogic::OFFICE_CORRECTED, false],
         'corrigé dans la fiche'             => [[$no, 5, 6, 6, false], CampaignLogic::OFFICE_CORRECTED, false],
         'déplacé ailleurs que proposé'      => [[$no, 5, 6, 7, false], CampaignLogic::OFFICE_TO_FIX, true],
         'corrigé puis déplacé'              => [[$no, 5, 6, 7, true], CampaignLogic::OFFICE_CORRECTED, true],
         'correction effacée par l’annuaire' => [[$no, 5, 6, 5, true], CampaignLogic::OFFICE_TO_FIX, false],
         'décrit, pas encore corrigé'        => [[$no, 5, 0, 5, false], CampaignLogic::OFFICE_TO_FIX, false],
         'décrit, corrigé à la main'         => [[$no, 5, 0, 8, false], CampaignLogic::OFFICE_CORRECTED, false],
      ];
   }

   /** @param array{int, int, int, int, bool} $case */
   #[DataProvider('followUps')]
   public function testFollowUp(array $case, string $state, bool $isChanged): void {
      self::assertSame(['state' => $state, 'is_changed' => $isChanged], CampaignLogic::officeFollowUp(...$case));
   }

   public function testEveryoneInScopeIsInvitedEvenWithoutEquipmentOrLocation(): void {
      $here = $this->person('Ana', $this->office->getID());
      $nowhere = $this->person('Ben', 0);

      $campaign = $this->launch();

      self::assertTrue($campaign->isOffice());
      self::assertFalse($campaign->isCharter());
      self::assertFalse($campaign->listsEquipment());
      self::assertSame('office', $campaign->getEventPrefix());
      self::assertNotSame('', $campaign->fields['name']);
      self::assertEqualsCanonicalizing([$here, $nowhere], array_map('intval', array_column($campaign->getAttestations(), 'users_id')));
      self::assertStringContainsString('2', $campaign->launchMessage());
      self::assertContains((string) $campaign->getConfigurationSummary()[0]['value'], [__('Confirmation du bureau d\'appartenance', 'assetsign')]);
      self::assertFalse((new CampaignEquipment($campaign))->isAvailable());
      self::assertSame([], AssignedItems::holders([$here], $this->entityId));
   }

   public function testLaunchNeedsTheFloorPlansOption(): void {
      $disabled = $this->newEntity(0);
      $this->assertRefused(fn () => $this->launch(['entities_id' => $disabled]), 'Option désactivée : campagne refusée.');
      self::assertSame(0, countElementsInTable(Campaign::getTable(), ['entities_id' => $disabled]));
   }

   public function testListOfPeopleIsSynchronisedWithTheScope(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $campaign = $this->launch();
      $late = $this->person('Late', 0);
      $people = new CampaignPeople($campaign);

      self::assertSame([$late], $people->plan()['add']);
      $people->synchronize(CampaignPeople::fingerprint($people->plan()));
      self::assertSame(CampaignLogic::ATTESTATION_PENDING, (int) $this->attestation($campaign, $late)->fields['status']);
      self::assertSame([], $people->plan()['ignore']);
      $people->ignore($this->attestation($campaign, $ana)->getID(), 'PHPUnit');
      self::assertNull($this->office($campaign, $ana)->planFor($ana), 'personne ignorée : plus de plan');
      self::assertSame(1, OfficeConfirmation::summary($campaign->getReportLines())['pending']);
   }

   public function testConfirmKeepsADatedAnswerWithoutSignature(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $campaign = $this->launch();

      $this->office($campaign, $ana)->confirm($this->office->getID());

      $fields = $this->attestation($campaign, $ana)->fields;
      self::assertSame(CampaignLogic::ATTESTATION_CONFIRMED, (int) $fields['status']);
      self::assertNotNull($fields['date_answered']);
      self::assertSame($this->office->getID(), (int) $fields['locations_id']);
      self::assertSame($this->office->fields['completename'], $fields['location_name']);
      self::assertSame(0, (int) $fields['documents_id']);
      self::assertSame('', (string) $fields['ip_address']);
      self::assertSame(100, $campaign->getStats()['response_rate']);
      $this->assertRefused(fn () => $this->office($campaign, $ana)->confirm($this->office->getID()), 'Déjà répondu.');
   }

   public function testConfirmIsRefusedWhenTheLocationIsNotTheOneShown(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $nowhere = $this->person('Ben', 0);
      $campaign = $this->launch();
      $this->move($ana, $this->otherOffice->getID());

      $this->assertRefused(fn () => $this->office($campaign, $ana)->confirm($this->office->getID()), 'Le lieu a changé depuis l\'affichage.');
      $this->assertRefused(fn () => $this->office($campaign, $nowhere)->confirm(0), 'Aucun lieu à confirmer.');
      $campaign->close();
      $this->assertRefused(fn () => $this->office($campaign, $ana)->confirm($this->otherOffice->getID()), 'Campagne close.');
      self::assertSame(2, $campaign->getStats()['pending']);
   }

   public function testASignedAnswerIsRefusedForAnOffice(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $attestation = $this->attestation($this->launch(), $ana);

      $this->assertRefused(static fn () => $attestation->confirm('data:image/png;base64,', []), 'Un bureau ne se signe pas.');
      $this->assertRefused(static fn () => $attestation->reportDiscrepancy([], 'texte'), 'Un bureau n\'ouvre pas de ticket.');
      self::assertSame(CampaignLogic::ATTESTATION_PENDING, (int) $this->attestation($attestation->getCampaign(), $ana)->fields['status']);
   }

   public function testAnOfficeAnswerIsRefusedForAnotherCampaignType(): void {
      global $DB;
      $ana = $this->person('Ana', $this->office->getID());
      $campaign = $this->launch();
      $id = $this->attestation($campaign, $ana)->getID();
      $DB->update(Campaign::getTable(), ['type' => CampaignLogic::TYPE_HOLDING], ['id' => $campaign->getID()]);
      $campaign->getFromDB($campaign->getID());

      $this->assertRefused(fn () => $this->office($campaign, $ana)->confirm($this->office->getID()), 'Pas une campagne de bureau.');
      self::assertNull(OfficeConfirmation::inCampaign($campaign, $id));
      self::assertNull($this->office($campaign, $ana)->planFor($ana));
   }

   public function testReportNeedsAnOfficeOrAComment(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $foreign = $this->location('Bureau étranger', null, $this->newEntity());
      $campaign = $this->launch();
      $office = $this->office($campaign, $ana);
      $seen = $this->office->getID();

      $this->assertRefused(static fn () => $office->report($seen, 0, '  '), 'Réponse vide.');
      $this->assertRefused(static fn () => $office->report($seen, $seen, 'idem'), 'Même bureau que la fiche.');
      $this->assertRefused(static fn () => $office->report($seen, $foreign->getID(), ''), 'Lieu d\'une autre entité.');
      $this->assertRefused(static fn () => $office->report($seen, 999999999, ''), 'Lieu inexistant.');
      $this->assertRefused(static fn () => $office->report($seen, 0, str_repeat('a', OfficeConfirmation::COMMENT_MAX + 1)), 'Commentaire trop long.');
      $this->assertRefused(fn () => $office->report(0, $this->otherOffice->getID(), ''), 'Autre lieu affiché.');
      self::assertSame(1, $campaign->getStats()['pending']);

      $office->report($seen, 0, ' Au fond du couloir ');
      $line = $this->line($campaign, $ana);
      self::assertSame('Au fond du couloir', $line['comment']);
      self::assertSame(CampaignLogic::OFFICE_TO_FIX, $line['office']['state']);
      self::assertFalse($line['office']['can_apply'], 'aucun bureau proposé : correction à la main');
      self::assertSame($seen, self::locationOf($ana), 'la fiche ne change pas');
   }

   public function testManagerAppliesTheCorrection(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $campaign = $this->launch();
      $id = $this->attestation($campaign, $ana)->getID();
      $this->office($campaign, $ana)->report($this->office->getID(), $this->otherOffice->getID(), '');
      self::assertSame($this->office->getID(), self::locationOf($ana), 'rien ne change sans gestionnaire');
      self::assertSame([$id], OfficeConfirmation::applicable($campaign, $campaign->getReportLines()));

      $message = OfficeConfirmation::inCampaign($campaign, $id)?->apply();

      self::assertStringContainsString((string) $this->otherOffice->fields['completename'], (string) $message);
      self::assertSame($this->otherOffice->getID(), self::locationOf($ana));
      $office = $this->line($campaign, $ana)['office'];
      self::assertSame(CampaignLogic::OFFICE_CORRECTED, $office['state']);
      self::assertNotNull($office['date_applied']);
      self::assertNotSame('', $office['applied_by']);
      self::assertCount(1, (new CampaignPeople($campaign))->history());
      self::assertSame([], OfficeConfirmation::applicable($campaign, $campaign->getReportLines()));
      $this->assertRefused(static fn () => OfficeConfirmation::inCampaign($campaign, $id)?->apply(), 'Déjà appliquée.');
   }

   public function testCorrectionIsRefusedWhenTheLocationChangedSince(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $third = $this->location('Bureau 103', $this->floor);
      $campaign = $this->launch();
      $this->office($campaign, $ana)->report($this->office->getID(), $this->otherOffice->getID(), '');
      $this->move($ana, $third->getID());

      $office = $this->line($campaign, $ana)['office'];
      self::assertTrue($office['is_changed']);
      self::assertSame($this->office->fields['completename'], $office['answered']);
      self::assertSame($third->fields['completename'], $office['current']);
      $this->assertRefused(fn () => $this->office($campaign, $ana)->apply(), 'Le lieu a changé depuis la réponse.');
      self::assertSame($third->getID(), self::locationOf($ana));
   }

   public function testCorrectionNeedsTheRightOnTheAccount(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $campaign = $this->launch();
      $this->office($campaign, $ana)->report($this->office->getID(), $this->otherOffice->getID(), '');
      $_SESSION['glpiactiveprofile']['user'] = READ;

      self::assertFalse($this->office($campaign, $ana)->canApply());
      self::assertSame([], OfficeConfirmation::applicable($campaign, $campaign->getReportLines()));
      try {
         $this->office($campaign, $ana)->apply();
         self::fail('Droit de modification du compte nécessaire.');
      } catch (AccessDeniedHttpException) {
         self::assertSame($this->office->getID(), self::locationOf($ana));
      }
   }

   public function testAttestationOfAnotherCampaignIsNotFound(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $first = $this->launch();
      $second = $this->launch();
      $id = $this->attestation($first, $ana)->getID();

      self::assertNotNull(OfficeConfirmation::inCampaign($first, $id));
      self::assertNull(OfficeConfirmation::inCampaign($second, $id));
      self::assertNull(OfficeConfirmation::inCampaign($first, 0));
   }

   public function testLocationOfAnotherEntityIsNotNamed(): void {
      $foreign = $this->location('Bureau confidentiel', null, $this->newEntity());
      $ana = $this->person('Ana', $foreign->getID());
      $campaign = $this->launch();
      $this->activate([$this->entityId]);

      $office = $this->line($campaign, $ana)['office'];
      self::assertStringNotContainsString('confidentiel', (string) json_encode($office));
      self::assertNotSame('', $office['current']);
      self::assertStringContainsString('confidentiel', OfficeConfirmation::rawName($foreign->getID()));
   }

   public function testPlanIsOnlyForThePersonAndOnlyHerOffice(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $ben = $this->person('Ben', $this->otherOffice->getID());
      $plan = $this->plan($this->floor);
      FloorPlanOutlines::save($plan, $this->office, self::SQUARE);
      FloorPlanOutlines::save($plan, $this->otherOffice, self::OTHER_SQUARE);
      $campaign = $this->launch();
      // Aucun droit : la personne est en libre-service.
      $_SESSION['glpiactiveprofile'] = ['interface' => 'helpdesk'];
      $office = $this->office($campaign, $ana);

      $shown = $office->planFor($ana);
      self::assertSame(OfficePlan::OUTLINED, $shown['state'] ?? null);
      self::assertSame($plan->getID(), $shown['plan']?->getID());
      self::assertSame(self::SQUARE, $shown['points']);
      self::assertNull($office->planFor($ben), 'autre personne');
      self::assertNull($office->planFor(2), 'gestionnaire');
      self::assertNull($office->planFor(0));

      $office->confirm($this->office->getID());
      self::assertNotNull($this->office($campaign, $ana)->planFor($ana), 'toujours visible après la réponse');
      $this->move($ana, $this->otherOffice->getID());
      self::assertNull($this->office($campaign, $ana)->planFor($ana), 'lieu changé depuis la réponse');
      $campaign->close();
      self::assertNull($this->office($campaign, $ben)->planFor($ben), 'campagne close');
   }

   public function testPlanStates(): void {
      $building = $this->location('Batiment sans plan');
      $alone = $this->location('Bureau isolé', $building);
      $states = fn (): array => array_column((new OfficePlan())->resolve([
         $this->office->getID(), $this->otherOffice->getID(), $this->floor->getID(), $alone->getID(), 0,
      ]), 'state');
      self::assertSame([OfficePlan::NO_PLAN, OfficePlan::NO_PLAN, OfficePlan::NO_PLAN, OfficePlan::NO_PLAN], $states());

      $plan = $this->plan($this->floor);
      FloorPlanOutlines::save($plan, $this->office, self::SQUARE);
      self::assertSame([OfficePlan::OUTLINED, OfficePlan::NO_OUTLINE, OfficePlan::OWN, OfficePlan::NO_PLAN], $states());

      // Le plan propre d'un bureau ne remplace pas celui de l'étage où il est entouré.
      $this->plan($this->office);
      $this->plan($this->otherOffice);
      self::assertSame([OfficePlan::OUTLINED, OfficePlan::OWN, OfficePlan::OWN, OfficePlan::NO_PLAN], $states());

      global $DB;
      $DB->update(Config::getTable(), ['enable_floor_plans' => 0], ['entities_id' => $this->entityId]);
      self::assertSame([OfficePlan::NO_PLAN, OfficePlan::NO_PLAN, OfficePlan::NO_PLAN, OfficePlan::NO_PLAN], $states(), 'option désactivée');
      self::assertSame([], (new OfficePlan())->resolve([]));
      self::assertSame(array_keys(OfficePlan::labels()), ['none', 'no_plan', 'no_outline', 'outlined', 'own']);
   }

   public function testSummaryCsvAndPdf(): void {
      [$yes, $no, $silent, $nowhere] = [
         $this->person('Yes', $this->office->getID()), $this->person('No', $this->office->getID()),
         $this->person('Silent', $this->otherOffice->getID()), $this->person('Nowhere', 0),
      ];
      FloorPlanOutlines::save($this->plan($this->floor), $this->office, self::SQUARE);
      $campaign = $this->launch();
      $this->office($campaign, $yes)->confirm($this->office->getID());
      $this->office($campaign, $no)->report($this->office->getID(), $this->otherOffice->getID(), 'Déménagé');
      $lines = $campaign->getReportLines();

      self::assertSame(
         ['pending' => 2, 'confirmed' => 1, 'to_fix' => 1, 'corrected' => 0, 'not_located' => 2, 'changed' => 0],
         OfficeConfirmation::summary($lines)
      );
      $row = OfficeConfirmation::csvRow($this->line($campaign, $no));
      self::assertCount(count(OfficeConfirmation::csvHeader()), $row);
      self::assertContains($this->otherOffice->fields['completename'], $row);
      self::assertContains('Déménagé', $row);
      self::assertSame('', OfficeConfirmation::csvRow($this->line($campaign, $nowhere))[2]);
      self::assertSame(OfficePlan::NO_OUTLINE, $this->line($campaign, $silent)['office']['plan_state']);
      self::assertStringStartsWith('%PDF', $campaign->renderReportPdf());
      self::assertSame(2, $campaign->getDeletionImpact()['answers']);
   }

   public function testTemplatesShowOnlyWhatIsNeeded(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $campaign = $this->launch();
      $this->office($campaign, $ana)->report($this->office->getID(), $this->otherOffice->getID(), '<b>gras</b>');
      $line = $this->line($campaign, $ana);
      $twig = TemplateRenderer::getInstance();

      $html = $twig->render('@assetsign/_campaign_office.html.twig', [
         'lines' => [$line], 'people' => null, 'applicable' => [$line['id']], 'campaign_id' => $campaign->getID(), 'action' => '/a',
         'attestation_url' => '/b?id=', 'location_url' => '/c?id=', 'can_see_location' => true, 'csrf_token' => 'x',
      ]);
      self::assertStringContainsString('name="apply_office" value="' . $line['id'] . '"', $html);
      self::assertStringContainsString('&lt;b&gt;', $html);
      self::assertStringContainsString('ti-map-off', $html);
      $stats = $twig->render('@assetsign/_campaign_stats.html.twig', [
         'stats' => $campaign->getStats(), 'is_charter' => false, 'office' => OfficeConfirmation::summary([$line]),
      ]);
      self::assertStringContainsString('assetsign-office-stats', $stats);

      // Le responsable en libre-service suit les réponses sans lire les lieux.
      $mine = $twig->render('@assetsign/my_campaign.html.twig', [
         'campaign' => $campaign->fields, 'is_charter' => false, 'is_open' => true, 'is_past_deadline' => false, 'can_close' => false,
         'stats' => $campaign->getStats(), 'office' => OfficeConfirmation::summary([$line]), 'lines' => [$line], 'status_labels' => Attestation::getStatusLabels(),
         'people' => null, 'back_url' => '/', 'action' => '/a', 'csrf_token' => 'x',
      ]);
      self::assertStringNotContainsString('Bureau 10', $mine);
      self::assertStringContainsString($line['office']['state_label'], $mine);
   }

   public function testNotificationNamesTheOffice(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $nowhere = $this->person('Ben', 0);
      $campaign = $this->launch();
      $data = function (int $usersId, string $event) use ($campaign): array {
         $target = new NotificationTargetAttestation(0, $event, $this->attestation($campaign, $usersId));
         $target->addDataForTemplate($event);

         return $target->data;
      };

      self::assertSame($this->office->fields['completename'], $data($ana, 'office_invitation')['##attestation.location##']);
      self::assertSame('-', $data($nowhere, 'office_reminder')['##attestation.location##']);
      $this->office($campaign, $ana)->report($this->office->getID(), $this->otherOffice->getID(), '');
      $this->move($ana, 0);
      self::assertSame($this->office->fields['completename'], $data($ana, 'office_discrepancy')['##attestation.location##'], 'lieu au moment de la réponse');
      self::assertSame($this->otherOffice->fields['completename'], $data($ana, 'office_discrepancy')['##attestation.location.proposed##']);
   }

   public function testLocationListAndProofExport(): void {
      $ana = $this->person('Ana', $this->office->getID());
      $campaign = $this->launch();
      $office = $this->office($campaign, $ana);
      self::assertStringContainsString('locations_id_proposed', $office->locationDropdown(1234));

      $office->confirm($this->office->getID());
      global $DB;
      self::assertSame([], self::exported(ProofExport::KIND_ATTESTATION, $ana), 'une réponse sans PDF n\'est pas une preuve signée');
      $DB->update(Campaign::getTable(), ['type' => CampaignLogic::TYPE_HOLDING], ['id' => $campaign->getID()]);
      self::assertNotSame([], self::exported(ProofExport::KIND_ATTESTATION, $ana));

      $DB->delete('glpi_profiles_users', ['users_id' => $ana]);
      self::assertSame('', $office->locationDropdown(1234), 'sans entité, aucun lieu à proposer');
   }

   /** @return list<array{k: string, i: int}> */
   private static function exported(string $kind, int $usersId): array {
      return ProofExport::select(ProofExport::normalizeFilters(['kinds' => [$kind], 'users_id' => $usersId]));
   }
}
