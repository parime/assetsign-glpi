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

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Assetsign\Api\CustodyCaseFormController;
use GlpiPlugin\Assetsign\Api\MaintenanceFormController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\CustodyCase;
use GlpiPlugin\Assetsign\InterventionReport;
use GlpiPlugin\Assetsign\Maintenance;
use GlpiPlugin\Assetsign\Movement;
use GlpiPlugin\Assetsign\PassportEvent;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\TabRight;
use GlpiPlugin\Assetsign\WipeAttestation;
use Migration;
use PHPUnit\Framework\Attributes\DataProvider;
use ProfileRight;

/**
 * Issue #645 : onglets du plugin sur les tickets et les équipements, profil par profil. Droit de l'onglet et
 * droit de la fonction, formulaires liés, mise à niveau sans changement d'onglet, écran du profil.
 */
final class TabRightTest extends AssetsignTestCase
{
   private const TAB_RIGHTS = [
       Profile::RIGHT_TAB_TICKET_HANDOVER     => Profile::RIGHT_ASSETSIGN,
       Profile::RIGHT_TAB_TICKET_PREPARATION  => Profile::RIGHT_MAINTENANCE,
       Profile::RIGHT_TAB_TICKET_CUSTODY      => Profile::RIGHT_CUSTODY,
       Profile::RIGHT_TAB_ASSET_ASSETSIGN     => Profile::RIGHT_ASSETSIGN,
       Profile::RIGHT_TAB_ASSET_MAINTENANCE   => Profile::RIGHT_MAINTENANCE,
       Profile::RIGHT_TAB_ASSET_PASSPORT      => Profile::RIGHT_ASSETSIGN,
       Profile::RIGHT_TAB_ASSET_MOVEMENT      => Profile::RIGHT_ASSETSIGN,
       Profile::RIGHT_TAB_ASSET_WIPE          => Profile::RIGHT_ASSETSIGN,
       Profile::RIGHT_TAB_ASSET_CUSTODY       => Profile::RIGHT_CUSTODY,
   ];

    /** @var array<string, mixed> */
   private array $savedProfile = [];

   protected function setUp(): void {
       parent::setUp();
       $this->savedProfile = $_SESSION['glpiactiveprofile'];
       $modules = [Profile::RIGHT_ASSETSIGN, Profile::RIGHT_MAINTENANCE, Profile::RIGHT_CUSTODY, Profile::RIGHT_INTERVENTION];
       $_SESSION['glpiactiveprofile'] = array_fill_keys($modules, ALLSTANDARDRIGHT)
           + array_fill_keys(array_keys(self::TAB_RIGHTS), READ)
           + ['ticket' => ALLSTANDARDRIGHT | \Ticket::READALL, 'computer' => ALLSTANDARDRIGHT]
           + $this->savedProfile;
   }

   protected function tearDown(): void {
       $_SESSION['glpiactiveprofile'] = $this->savedProfile;
       parent::tearDown();
   }

    /** @return array<string, array{class-string, string, string, string}> onglet, groupe, droit de l'onglet, droit de la fonction */
   public static function tabs(): array {
       return [
           'ticket, remise'       => [Assetsign::class, TabRight::TICKET, Profile::RIGHT_TAB_TICKET_HANDOVER, Profile::RIGHT_ASSETSIGN],
           'ticket, préparation'  => [Maintenance::class, TabRight::TICKET, Profile::RIGHT_TAB_TICKET_PREPARATION, Profile::RIGHT_MAINTENANCE],
           'ticket, possession'   => [CustodyCase::class, TabRight::TICKET, Profile::RIGHT_TAB_TICKET_CUSTODY, Profile::RIGHT_CUSTODY],
           'ticket, compte rendu' => [InterventionReport::class, TabRight::TICKET, Profile::RIGHT_INTERVENTION, Profile::RIGHT_INTERVENTION],
           'matériel, attributions' => [Assetsign::class, TabRight::ASSET, Profile::RIGHT_TAB_ASSET_ASSETSIGN, Profile::RIGHT_ASSETSIGN],
           'matériel, maintenance'  => [Maintenance::class, TabRight::ASSET, Profile::RIGHT_TAB_ASSET_MAINTENANCE, Profile::RIGHT_MAINTENANCE],
           'matériel, passeport'    => [PassportEvent::class, TabRight::ASSET, Profile::RIGHT_TAB_ASSET_PASSPORT, Profile::RIGHT_ASSETSIGN],
           'matériel, mouvements'   => [Movement::class, TabRight::ASSET, Profile::RIGHT_TAB_ASSET_MOVEMENT, Profile::RIGHT_ASSETSIGN],
           'matériel, effacement'   => [WipeAttestation::class, TabRight::ASSET, Profile::RIGHT_TAB_ASSET_WIPE, Profile::RIGHT_ASSETSIGN],
           'matériel, possession'   => [CustodyCase::class, TabRight::ASSET, Profile::RIGHT_TAB_ASSET_CUSTODY, Profile::RIGHT_CUSTODY],
       ];
   }

   private function itemFor(string $group): \CommonDBTM {
       $entityId = $this->createTestEntity(0, 'PHPUnit Onglets ' . $group);
       Config::upsertForEntity($entityId, ['enable_movements' => 1, 'enable_passport' => 1]);
      if ($group === TabRight::ASSET) {
          return $this->createTestComputer($entityId, 'PHPUnit PC Onglets');
      }

       return $this->createTicket($entityId);
   }

   private function createTicket(int $entityId): \Ticket {
       $ticket = new \Ticket();
       $id = (int) $ticket->add(['name' => 'PHPUnit Onglets', 'content' => 'Exemple fictif', 'entities_id' => $entityId]);
       $this->assertTrue($ticket->getFromDB($id));

       return $ticket;
   }

    /** @return array{bool, string} contenu affiché ou non, et son HTML */
   private function open(string $class, \CommonDBTM $item): array {
       ob_start();
       $shown = $class::displayTabContentForItem($item);

       return [$shown, (string) ob_get_clean()];
   }

   #[DataProvider('tabs')]
   public function testTheTabNeedsItsOwnRightAndTheRightOfTheFunction(string $class, string $group, string $tabRight, string $moduleRight): void {
       $item = $this->itemFor($group);
       $this->assertStringContainsString(htmlescape(TabRight::getLabel($class, $group)), (new $class())->getTabNameForItem($item), 'même nom que sur la fiche Profil');
       [$shown, $html] = $this->open($class, $item);
       $this->assertTrue($shown);
       $this->assertNotSame('', $html);

      foreach (array_unique([$tabRight, $moduleRight]) as $right) {
          $saved = $_SESSION['glpiactiveprofile'][$right];
          $_SESSION['glpiactiveprofile'][$right] = $saved & ~READ;
          $this->assertSame('', (new $class())->getTabNameForItem($item), $right);
          $this->assertSame([false, ''], $this->open($class, $item), $right);
         try {
             TabRight::check($class, $group);
             $this->fail('Formulaire accepté sans ' . $right);
         } catch (AccessDeniedHttpException) {
             $_SESSION['glpiactiveprofile'][$right] = $saved;
         }
      }
       TabRight::check($class, $group);
   }

    /** Un seul onglet masqué à la fois : les autres ne changent pas. */
   #[DataProvider('tabs')]
   public function testHidingATabLeavesTheOthers(string $class, string $group, string $tabRight): void {
       $_SESSION['glpiactiveprofile'][$tabRight] = 0;
      foreach (self::tabs() as $name => [$other, $otherGroup, $otherRight]) {
          $this->assertSame($otherRight !== $tabRight, TabRight::isGranted($other, $otherGroup), $name);
      }
   }

   public function testUserTabsDoNotDependOnTheAssetTabs(): void {
       $user = new \User();
       $this->assertTrue($user->getFromDB($this->createTestUser('Ada', 'Exemple Onglets')));
      foreach (array_keys(self::TAB_RIGHTS) as $right) {
          $_SESSION['glpiactiveprofile'][$right] = 0;
      }

       $this->assertNotSame('', (new Assetsign())->getTabNameForItem($user));
       $this->assertTrue($this->open(Assetsign::class, $user)[0]);
   }

   public function testNoTabOnAnItemWithoutRow(): void {
       $this->assertFalse(TabRight::canView(Assetsign::class, new \Entity()));
       $this->assertFalse(TabRight::isGranted(PassportEvent::class, TabRight::TICKET));
       $this->assertSame('', TabRight::getLabel(self::class, TabRight::ASSET));
   }

    /** Liens vers un onglet masqué : retirés, ou remplacés par la page qui rend le même service. */
   public function testLinksDoNotLeadToAHiddenTab(): void {
       $computer = $this->itemFor(TabRight::ASSET);
       Config::upsertForEntity((int) $computer->fields['entities_id'], ['wipe_requirement' => 1]);
       $types = array_keys(Assetsign::getTypes());
       $notice = Assetsign::wipeNoticeFor($computer, $types);
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_TAB_ASSET_WIPE] = 0;
       $hidden = Assetsign::wipeNoticeFor($computer, $types);

       $this->assertStringContainsString('forcetab', (string) ($notice['url'] ?? ''));
       $this->assertSame('', $hidden['url'] ?? null);
       $this->assertSame($notice['message'], $hidden['message']);
   }

   public function testThePreparationTabSaysWhenTheItemTabIsHidden(): void {
       $ticket = $this->itemFor(TabRight::TICKET);
       $computer = $this->createTestComputer((int) $ticket->fields['entities_id'], 'PHPUnit PC Preparation');
       (new \Item_Ticket())->add(['tickets_id' => $ticket->getID(), 'itemtype' => 'Computer', 'items_id' => $computer->getID()]);

       $this->assertStringContainsString('assetsign_kind=', $this->open(Maintenance::class, $ticket)[1]);
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_TAB_ASSET_MAINTENANCE] = 0;
       [$shown, $html] = $this->open(Maintenance::class, $ticket);
       $this->assertTrue($shown);
       $this->assertStringNotContainsString('assetsign_kind=', $html);
   }

   public function testPreparationFormNeedsTheMaintenanceTabOfTheItem(): void {
       $computer = $this->itemFor(TabRight::ASSET);
       Config::upsertForEntity((int) $computer->fields['entities_id'], ['enable_maintenance_signature' => 0]);
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_TAB_ASSET_MAINTENANCE] = 0;
       $form = new MaintenanceFormController();
       $post = ['itemtype' => 'Computer', 'items_id' => $computer->getID()];

       // La page « Fiches de maintenance » garde son formulaire.
       $this->assertGreaterThan(0, $form->createWithChecklist($post));
      foreach ([['kind' => Maintenance::KIND_PREPARATION], ['tickets_id' => 1]] as $extra) {
         try {
             $form->createWithChecklist($post + $extra);
             $this->fail('Fiche créée depuis un onglet masqué.');
         } catch (AccessDeniedHttpException) {
             $this->assertSame(1, countElementsInTable(Maintenance::getTable(), ['items_id' => $computer->getID(), 'itemtype' => 'Computer']));
         }
      }
   }

    /** Une saisie s'ouvre du matériel ou du ticket : l'un des deux onglets suffit, celui en cause. */
   public function testCustodyFormNeedsOneOfItsTabs(): void {
       $ticket = $this->itemFor(TabRight::TICKET);
       $computer = $this->createTestComputer((int) $ticket->fields['entities_id'], 'PHPUnit PC Saisie');
       $open = static fn (array $extra = []): CustodyCase => (new CustodyCaseFormController())->open(['item' => 'Computer:' . $computer->getID()] + $extra);
       $fromTicket = ['tickets_id' => (string) $ticket->getID()];

       // Sans motif ni signature : la règle métier refuse, donc le droit a été accordé.
       $this->assertRefusedBy(\RuntimeException::class, $open);
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_TAB_ASSET_CUSTODY] = 0;
       $this->assertRefusedBy(AccessDeniedHttpException::class, $open);
       $this->assertRefusedBy(\RuntimeException::class, static fn () => $open($fromTicket));
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_TAB_TICKET_CUSTODY] = 0;
       $this->assertRefusedBy(AccessDeniedHttpException::class, static fn () => $open($fromTicket));
       $this->assertSame(0, countElementsInTable(CustodyCase::getTable(), ['itemtype' => 'Computer', 'items_id' => $computer->getID()]));
   }

   private function assertRefusedBy(string $exception, callable $action): void {
      try {
          $action();
          $this->fail('Refus attendu : ' . $exception);
      } catch (AccessDeniedHttpException $e) {
          $this->assertSame($exception, $e::class);
      } catch (\RuntimeException $e) {
          $this->assertSame($exception, \RuntimeException::class, $e->getMessage());
      }
   }

   public function testInterventionActionsNeedTheTab(): void {
       $ticket = $this->itemFor(TabRight::TICKET);
       $this->assertTrue(InterventionReport::canCreateFor($ticket));
       $_SESSION['glpiactiveprofile'][Profile::RIGHT_INTERVENTION] = CREATE | UPDATE;
       $this->assertFalse(InterventionReport::canCreateFor($ticket));
   }

    /** @param array<string, int> $rights */
   private function createProfile(string $name, array $rights, string $interface = 'central'): int {
       global $DB;

       $DB->insert(\Profile::getTable(), ['name' => $name, 'interface' => $interface]);
       $id = (int) $DB->insertId();
      foreach ($rights as $right => $value) {
          $DB->insert(ProfileRight::getTable(), ['profiles_id' => $id, 'name' => $right, 'rights' => $value]);
      }

       return $id;
   }

    /** @return array<string, int> droits d'onglet du profil */
   private function tabRights(int $profileId): array {
       $rights = ProfileRight::getProfileRights($profileId, array_keys(self::TAB_RIGHTS));
       $this->assertCount(count(self::TAB_RIGHTS), $rights, 'une ligne par onglet');

       return array_replace(self::TAB_RIGHTS, array_map('intval', $rights));
   }

    /**
     * @param array<string, int> $modules
     *
     * @return array<string, int> onglets visibles avant la mise à niveau : ceux dont la fonction est lisible
     */
   private static function visibleBefore(array $modules): array {
       return array_map(static fn (string $module): int => ($modules[$module] ?? 0) & READ, self::TAB_RIGHTS);
   }

   public function testUpgradeKeepsTheTabsOfEveryProfile(): void {
       ProfileRight::deleteProfileRights(array_keys(self::TAB_RIGHTS));
       $profiles = [
           'Tous les droits'     => [Profile::RIGHT_ASSETSIGN => ALLSTANDARDRIGHT, Profile::RIGHT_MAINTENANCE => ALLSTANDARDRIGHT, Profile::RIGHT_CUSTODY => ALLSTANDARDRIGHT],
           'Attributions'        => [Profile::RIGHT_ASSETSIGN => READ],
           'Maintenance'         => [Profile::RIGHT_MAINTENANCE => READ | CREATE, Profile::RIGHT_ASSETSIGN => 0],
           'Saisies'             => [Profile::RIGHT_CUSTODY => READ],
           'Écriture sans lecture' => [Profile::RIGHT_ASSETSIGN => CREATE | UPDATE],
           'Aucun'               => [Profile::RIGHT_ASSETSIGN => 0],
           'Sans ligne'          => [],
           // Administrateur dont un droit avait été retiré : l'onglet reste masqué.
           'Administrateur'      => ['config' => READ | UPDATE, Profile::RIGHT_ASSETSIGN => READ, Profile::RIGHT_MAINTENANCE => 0, Profile::RIGHT_CUSTODY => READ],
       ];
       $ids = [];
      foreach ($profiles as $name => $rights) {
          $ids[$name] = $this->createProfile('PHPUnit ' . $name, $rights);
      }
       $ids['Interface simplifiée'] = $this->createProfile('PHPUnit simplifiée', [Profile::RIGHT_ASSETSIGN => READ], 'helpdesk');
       $profiles['Interface simplifiée'] = [Profile::RIGHT_ASSETSIGN => READ];

       Profile::install(new Migration('1.0.0'));
       $after = [];
      foreach ($profiles as $name => $rights) {
          $after[$name] = $this->tabRights($ids[$name]);
          $this->assertSame(self::visibleBefore($rights), $after[$name], $name);
      }

       // Rejouée : mêmes lignes.
       Profile::install(new Migration('1.0.0'));
      foreach ($profiles as $name => $rights) {
          $this->assertSame($after[$name], $this->tabRights($ids[$name]), $name);
      }
   }

   public function testUpgradeNeverChangesAChoiceAlreadyMade(): void {
       global $DB;

       Profile::install(new Migration('1.0.0'));
       $admin = $this->createProfile('PHPUnit Administrateur', ['config' => READ | UPDATE]);
       $other = $this->createProfile('PHPUnit Technicien', [Profile::RIGHT_ASSETSIGN => READ]);
       Profile::install(new Migration('1.0.0'));
      foreach ([$admin, $other] as $id) {
          $this->assertSame(READ, $this->tabRights($id)[Profile::RIGHT_TAB_ASSET_WIPE]);
          $DB->update(ProfileRight::getTable(), ['rights' => 0], ['profiles_id' => $id, 'name' => Profile::RIGHT_TAB_ASSET_WIPE]);
      }

       Profile::install(new Migration('1.0.0'));

      foreach ([$admin, $other] as $id) {
          $this->assertSame(0, $this->tabRights($id)[Profile::RIGHT_TAB_ASSET_WIPE], 'onglet masqué : il le reste, même pour un administrateur');
      }
   }

   public function testFreshInstallationShowsTheTabsOfTheGrantedFunctions(): void {
       Profile::uninstall();
       $this->assertSame(0, countElementsInTable(ProfileRight::getTable(), ['name' => array_keys(self::TAB_RIGHTS)]));

       Profile::install(new Migration('1.0.0'));

       $everyday = [Profile::RIGHT_ASSETSIGN => READ, Profile::RIGHT_MAINTENANCE => READ];
       $expected = [
           'Super-Admin'  => $everyday + [Profile::RIGHT_CUSTODY => READ],
           'Technician'   => $everyday,
           'Self-Service' => [],
       ];
      foreach ($expected as $name => $modules) {
          $profile = new \Profile();
          $this->assertTrue($profile->getFromDBByCrit(['name' => $name]));
          $this->assertSame(self::visibleBefore($modules), $this->tabRights($profile->getID()), $name);
      }
   }

    /** Écran du profil : deux groupes, chaque onglet une seule fois, sous son nom exact. */
   public function testProfileScreenListsEachTabOnce(): void {
       $_SESSION['glpiactiveprofile']['profile'] = ALLSTANDARDRIGHT;
       $profile = new \Profile();
       $this->assertTrue($profile->getFromDBByCrit(['name' => 'Technician']));
       [$shown, $html] = $this->open(Profile::class, $profile);

       $this->assertTrue($shown);
       $this->assertStringContainsString('id="assetsign-tab-rights-help"', $html);
       preg_match_all('/<input[^>]*type="checkbox"[^>]*>/', $html, $checkboxes);
      foreach (self::tabs() as $name => [$class, $group, $right]) {
          $boxes = array_filter($checkboxes[0], static fn (string $box): bool => str_contains($box, 'name="_' . $right . '[' . READ . '_'));
          $this->assertCount(1, $boxes, $name);
          $this->assertStringContainsString(htmlescape(TabRight::getLabel($class, $group)), $html, $name);
      }
       $fields = [...array_column(TabRight::getRightsMatrix(TabRight::TICKET), 'field'), ...array_column(TabRight::getRightsMatrix(TabRight::ASSET), 'field'), ...array_column(Profile::getRightsMatrix(), 'field')];
       $this->assertSame($fields, array_values(array_unique($fields)), 'aucun doublon');
      foreach (TabRight::getRequirements(TabRight::ASSET, array_column(Profile::getRightsMatrix(), 'label', 'field')) as $requirement) {
          $this->assertNotSame('', $requirement['module']);
      }
   }
}
