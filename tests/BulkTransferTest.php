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
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\AssetsignItem;
use GlpiPlugin\Assetsign\BulkTransfer;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\PassportEvent;

/**
 * Issue #380 : passation groupee. Tout le materiel d'un detenteur passe a une autre personne par
 * des passations (#370) regroupees ; rien ne change de main sans fiche signee.
 */
final class BulkTransferTest extends AssetsignTestCase
{
    /** @var array<string, mixed> */
   private array $savedProfile = [];

   private int $entity;
   private int $outgoing;
   private int $incoming;

   protected function setUp(): void {
       parent::setUp();
       $this->savedProfile = $_SESSION['glpiactiveprofile'];
       $this->entity = $this->createTestEntity(0, 'PHPUnit Passation groupee');
       $this->configure($this->entity);
       $this->outgoing = $this->createTestUser('Alex', 'Sortant groupe');
       $this->incoming = $this->createTestUser('Sam', 'Entrant groupe');
   }

   protected function tearDown(): void {
       $_SESSION['glpiactiveprofile'] = $this->savedProfile;
       parent::tearDown();
   }

   /** @param array<string, mixed> $extra */
   private function configure(int $entity, array $extra = []): void {
       Config::upsertForEntity($entity, $extra + [
           'sign_on_assignment'   => 1,
           'sign_on_return'       => 1,
           'sign_on_reassignment' => 1,
           'assign_handed_items'  => 1,
           'enable_passport'      => 1,
           'handed_items_state'   => Config::HANDED_STATE_UNCHANGED,
           // Phone, gere par defaut, ne l'est pas ici.
           'manage_Computer'      => 1,
           'manage_Monitor'       => 1,
       ]);
   }

   /** Materiel attribue directement en base : aucune fiche automatique. */
   private function heldBy(string $itemtype, int $usersId, string $name, ?int $entity = null): \CommonDBTM {
       global $DB;
       $item = new $itemtype();
       $id = (int) $item->add(['name' => $name, 'entities_id' => $entity ?? $this->entity]);
       $DB->update($itemtype::getTable(), ['users_id' => $usersId], ['id' => $id]);
       $item->getFromDB($id);
       return $item;
   }

   private function holderOf(\CommonDBTM $item): int {
       $item->getFromDB($item->getID());
       return (int) $item->fields['users_id'];
   }

   private function sign(Assetsign $sheet): void {
       $sheet->getFromDB($sheet->getID());
       $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_SIGNED]);
   }

   /** @return array<string, string> cle => raison */
   private function reasons(): array {
       return array_column(BulkTransfer::preview($this->outgoing, $this->incoming)['rows'], 'reason', 'key');
   }

   public function testGroupsByEntityWithTheComputerAsMainItem(): void {
       $rows = [
           ['key' => 'Monitor:1', 'itemtype' => 'Monitor', 'entities_id' => 5],
           ['key' => 'Computer:2', 'itemtype' => 'Computer', 'entities_id' => 5],
           ['key' => 'Software:3', 'itemtype' => 'Software', 'entities_id' => 5],
           ['key' => 'Monitor:4', 'itemtype' => 'Monitor', 'entities_id' => 6],
           ['key' => 'Computer:7', 'itemtype' => 'Computer', 'entities_id' => 8],
           ['key' => 'Monitor:9', 'itemtype' => 'Monitor', 'entities_id' => 8],
       ];

       $groups = BulkTransfer::group($rows, ['Computer', 'Monitor'], [5, 6]);

       $this->assertSame([
           ['primary' => 'Computer:2', 'extras' => ['Monitor:1']],
           ['primary' => 'Software:3', 'extras' => []],
           ['primary' => 'Monitor:4', 'extras' => []],
           ['primary' => 'Computer:7', 'extras' => []],
           ['primary' => 'Monitor:9', 'extras' => []],
       ], $groups, 'Entite 8 sans attribution du materiel remis avec : une passation par materiel.');
   }

   public function testPreviewListsTheHolderItemsWithTheReasonWhenExcluded(): void {
       $computer = $this->heldBy('Computer', $this->outgoing, 'PHPUNIT-GROUPE-PC');
       $monitor = $this->heldBy('Monitor', $this->outgoing, 'PHPUNIT-GROUPE-ECRAN');
       $phone = $this->heldBy('Phone', $this->outgoing, 'PHPUNIT-GROUPE-TEL');
       $busy = $this->heldBy('Monitor', $this->outgoing, 'PHPUNIT-GROUPE-ECRAN-OCCUPE');
       $pending = new Assetsign();
       $pending->add([
           'entities_id' => $this->entity, 'itemtype' => 'Monitor', 'items_id' => $busy->getID(),
           'users_id' => $this->outgoing, 'type' => Assetsign::TYPE_HANDOVER, 'status' => Assetsign::STATUS_DRAFT,
       ]);

       $reasons = $this->reasons();

       $this->assertSame(BulkTransfer::REASON_NONE, $reasons['Computer:' . $computer->getID()]);
       $this->assertSame(BulkTransfer::REASON_NONE, $reasons['Monitor:' . $monitor->getID()]);
       $this->assertSame(BulkTransfer::REASON_NOT_MANAGED, $reasons['Phone:' . $phone->getID()]);
       $this->assertSame(BulkTransfer::REASON_PENDING_SHEET, $reasons['Monitor:' . $busy->getID()]);
       $this->assertSame([], BulkTransfer::preview(0, $this->incoming)['rows']);
   }

   public function testPreviewExcludesItemsWithoutTheRightOrWhenDisabled(): void {
       $computer = $this->heldBy('Computer', $this->outgoing, 'PHPUNIT-GROUPE-PC-DROIT');
       $key = 'Computer:' . $computer->getID();

       $_SESSION['glpiactiveprofile']['computer'] = READ;
       $this->assertSame(BulkTransfer::REASON_NO_RIGHT, $this->reasons()[$key]);

       $_SESSION['glpiactiveprofile'] = $this->savedProfile;
       $this->configure($this->entity, ['sign_on_reassignment' => 0]);
       $this->assertSame(BulkTransfer::REASON_DISABLED, $this->reasons()[$key]);
   }

   public function testCreatesOnePairForTheEntityAndReassignsOnlyAfterBothSignatures(): void {
       $computer = $this->heldBy('Computer', $this->outgoing, 'PHPUNIT-GROUPE-PC-1');
       $monitor = $this->heldBy('Monitor', $this->outgoing, 'PHPUNIT-GROUPE-ECRAN-1');
       $kept = $this->heldBy('Monitor', $this->outgoing, 'PHPUNIT-GROUPE-ECRAN-GARDE');

       $pairs = BulkTransfer::create($this->outgoing, $this->incoming, ['Monitor:' . $monitor->getID(), 'Computer:' . $computer->getID()]);

       $this->assertCount(1, $pairs);
       ['return' => $return, 'handover' => $handover] = $pairs[0];
       $this->assertSame('Computer', $return->fields['itemtype']);
       $this->assertSame($computer->getID(), (int) $handover->fields['items_id']);
       $this->assertSame(['Monitor'], array_column(AssetsignItem::getForAssetsign($return->getID()), 'itemtype'));
       $this->assertSame([$monitor->getID()], array_map('intval', array_column(AssetsignItem::getForAssetsign($handover->getID()), 'items_id')));
       $this->assertSame($this->outgoing, $this->holderOf($computer), 'Rien ne change avant les signatures.');
       $this->assertSame($this->outgoing, $this->holderOf($monitor));

       $events = (new PassportEvent())->find(['itemtype' => 'Monitor', 'items_id' => $monitor->getID()]);
       $this->assertSame([$handover->getID()], array_values(array_map('intval', array_column($events, 'source_items_id'))), 'Passeport : la remise du materiel remis avec.');

       $this->sign($return);
       $this->assertSame($this->outgoing, $this->holderOf($monitor), 'Une seule signature : rien ne change.');
       $this->sign($handover);

       $this->assertSame($this->incoming, $this->holderOf($computer));
       $this->assertSame($this->incoming, $this->holderOf($monitor));
       $this->assertSame($this->outgoing, $this->holderOf($kept), 'Le materiel decoche reste au detenteur actuel.');
   }

   public function testEachItemHasItsOwnPairWhenHandedItemsAreNotAssigned(): void {
       $this->configure($this->entity, ['assign_handed_items' => 0]);
       $computer = $this->heldBy('Computer', $this->outgoing, 'PHPUNIT-GROUPE-PC-2');
       $monitor = $this->heldBy('Monitor', $this->outgoing, 'PHPUNIT-GROUPE-ECRAN-2');

       $pairs = BulkTransfer::create($this->outgoing, $this->incoming, ['Computer:' . $computer->getID(), 'Monitor:' . $monitor->getID()]);

       $this->assertCount(2, $pairs);
       foreach ($pairs as $pair) {
           $this->assertSame([], AssetsignItem::getForAssetsign($pair['return']->getID()));
           $this->sign($pair['return']);
           $this->sign($pair['handover']);
       }
       $this->assertSame($this->incoming, $this->holderOf($computer));
       $this->assertSame($this->incoming, $this->holderOf($monitor));
   }

   public function testItemsOfTwoEntitiesGetTwoPairs(): void {
       $other = $this->createTestEntity(0, 'PHPUnit Passation groupee 2');
       $this->configure($other);
       $this->heldBy('Computer', $this->outgoing, 'PHPUNIT-GROUPE-PC-3');
       $this->heldBy('Monitor', $this->outgoing, 'PHPUNIT-GROUPE-ECRAN-3', $other);

       $pairs = BulkTransfer::create($this->outgoing, $this->incoming, array_keys($this->reasons()));

       $this->assertCount(2, $pairs);
       $this->assertEqualsCanonicalizing([$this->entity, $other], array_map(static fn (array $p): int => (int) $p['handover']->fields['entities_id'], $pairs));
   }

   public function testNothingIsCreatedWhenAChosenItemIsNoLongerEligible(): void {
       $computer = $this->heldBy('Computer', $this->outgoing, 'PHPUNIT-GROUPE-PC-4');
       $phone = $this->heldBy('Phone', $this->outgoing, 'PHPUNIT-GROUPE-TEL-4');
       $someoneElse = $this->heldBy('Monitor', $this->incoming, 'PHPUNIT-GROUPE-ECRAN-AUTRE');
       $before = count((new Assetsign())->find(['users_id' => [$this->outgoing, $this->incoming]]));

       foreach (['Phone:' . $phone->getID(), 'Monitor:' . $someoneElse->getID(), 'Computer:999999999'] as $intruder) {
          try {
              BulkTransfer::create($this->outgoing, $this->incoming, ['Computer:' . $computer->getID(), $intruder]);
              $this->fail('Materiel non eligible accepte : ' . $intruder);
          } catch (\RuntimeException $e) {
              $this->assertSame($before, count((new Assetsign())->find(['users_id' => [$this->outgoing, $this->incoming]])));
          }
       }

       $this->expectException(\InvalidArgumentException::class);
       BulkTransfer::create($this->outgoing, $this->outgoing, ['Computer:' . $computer->getID()]);
   }

   public function testHandedItemsOfAnotherHolderAreRefusedByCreateTransfer(): void {
       $computer = $this->heldBy('Computer', $this->outgoing, 'PHPUNIT-GROUPE-PC-5');
       $foreign = $this->heldBy('Monitor', $this->incoming, 'PHPUNIT-GROUPE-ECRAN-5');

       $this->expectException(\RuntimeException::class);
       try {
           Assetsign::createTransfer('Computer', $computer->getID(), $this->incoming, [['itemtype' => 'Monitor', 'items_id' => $foreign->getID()]]);
       } finally {
           $this->assertSame([], (new Assetsign())->find(['itemtype' => 'Computer', 'items_id' => $computer->getID()]));
       }
   }

   public function testPreviewPageAndUserTabEntryPoint(): void {
       $computer = $this->heldBy('Computer', $this->outgoing, 'PHPUNIT-GROUPE-PC-6');
       $phone = $this->heldBy('Phone', $this->outgoing, 'PHPUNIT-GROUPE-TEL-6');
       $rows = BulkTransfer::preview($this->outgoing, $this->incoming)['rows'];
       // Entite active de la session, lue par la liste des utilisateurs (absente en ligne de commande).
       $_SESSION['glpiactive_entity'] ??= 0;

       $html = TemplateRenderer::getInstance()->render('@assetsign/bulk_transfer.html.twig', [
           'self_url' => BulkTransfer::getFormURL(), 'list_url' => Assetsign::getSearchURL(),
           'from' => $this->outgoing, 'to' => $this->incoming, 'from_name' => 'A', 'to_name' => 'B',
           'same_user' => false, 'ready' => true, 'groups' => ['E' => $rows], 'eligible' => 1, 'hidden' => 1,
           'csrf_token' => 'phpunit-test-token',
       ]);

       $this->assertStringContainsString('value="Computer:' . $computer->getID() . '" checked', $html);
       $this->assertStringContainsString('value="Phone:' . $phone->getID() . '" disabled', $html);
       $this->assertStringContainsString('name="create_bulk_transfer"', $html);
       $this->assertStringContainsString('"right":"all"', $html);
       $this->assertNoStrayNumericTextNode($html, 'bulk_transfer.html.twig');

       ob_start();
       Assetsign::showForUser($this->outgoing);
       $tab = (string) ob_get_clean();
       $this->assertStringContainsString('bulktransfer.php?from=' . $this->outgoing, $tab);
   }
}
