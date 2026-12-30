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
use GlpiPlugin\Assetsign\Api\AssetsignFormController;
use GlpiPlugin\Assetsign\Api\ExternalSignController;
use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ExternalSignature;
use GlpiPlugin\Assetsign\ExternalSignatureLogic;
use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Profile;
use GlpiPlugin\Assetsign\Signature;
use GlpiPlugin\Assetsign\Token;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Issue #553 : signature à distance sans compte GLPI, du lien au PDF signé, et tous les refus.
 * Personnes et adresses fictives.
 */
final class ExternalSignatureTest extends AssetsignTestCase
{
   private const EMAIL = 'externe.signature@example.test';
   private const IP = '192.0.2.53';

   private int $entity;
   private string $nonce;
   /** @var array<string, mixed> */
   private array $savedConfig = [];
   /** @var array<string, mixed> */
   private array $savedSession = [];

   protected function setUp(): void {
      parent::setUp();
      global $CFG_GLPI;
      foreach (['use_notifications', 'notifications_mailing', 'url_base'] as $key) {
         $this->savedConfig[$key] = $CFG_GLPI[$key] ?? null;
      }
      $this->savedSession = $_SESSION;
      $CFG_GLPI['use_notifications'] = 1;
      $CFG_GLPI['notifications_mailing'] = 1;
      $CFG_GLPI['url_base'] = 'https://glpi.example';
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = ALLSTANDARDRIGHT;
      $this->entity = $this->createTestEntity(0, 'PHPUnit signature sans compte');
      $this->nonce = ExternalSignatureLogic::randomToken();
      $this->enable();
   }

   protected function tearDown(): void {
      global $CFG_GLPI;
      foreach ($this->savedConfig as $key => $value) {
         $CFG_GLPI[$key] = $value;
      }
      $_SESSION = $this->savedSession;
      parent::tearDown();
   }

   /** @param array<string, mixed> $extra */
   private function enable(array $extra = []): void {
      Config::upsertForEntity($this->entity, $extra + [
         'external_sign_types'       => [Assetsign::TYPE_HANDOVER, Assetsign::TYPE_RETURN],
         'external_sign_code_email'  => 0,
         'require_technician_signature' => 0,
      ]);
   }

   /** @param array<string, mixed> $extra */
   private function sheet(array $extra = [], bool $external = true): Assetsign {
      $computer = $this->createTestComputer($this->entity, 'PHPUnit PC sans compte');
      $sheet = new Assetsign();
      $person = $external
         ? ['beneficiary_type' => Assetsign::BENEFICIARY_EXTERNAL, 'external_beneficiary_name' => 'Camille Fictive', 'external_beneficiary_contact' => self::EMAIL, 'status' => Assetsign::STATUS_COMPLETED_NO_SIGNATURE]
         : ['users_id' => $this->createTestUser('Camille', 'Fictive', ['_useremails' => [-1 => self::EMAIL]]), 'status' => Assetsign::STATUS_SENT];
      $sheet->getFromDB((int) $sheet->add($extra + $person + [
         'entities_id' => $this->entity,
         'itemtype'    => 'Computer',
         'items_id'    => $computer->getID(),
         'type'        => Assetsign::TYPE_HANDOVER,
      ]));
      $sheet->update(['id' => $sheet->getID(), 'document_id_unsigned' => (new HandoverPdfBuilder())->build($sheet)->getID()]);
      $sheet->getFromDB($sheet->getID());

      return $sheet;
   }

   /** @return array{status: int, json: array<string, mixed>, file?: string} */
   private function call(string $token, string $action, array $post = [], string $ip = self::IP, ?string $nonce = null): array {
      return (new ExternalSignController($nonce ?? $this->nonce, $ip, 'PHPUnit'))->handle($post + ['action' => $action, 't' => $token]);
   }

   /** @return array{string, string} jeton et accès ouvert par le code du technicien */
   private function opened(Assetsign $sheet): array {
      $token = (string) ExternalSignature::send($sheet)->_current_raw_token;
      $result = $this->call($token, 'verify', ['code' => ExternalSignature::giveCode($sheet)]);
      $this->assertSame(200, $result['status']);

      return [$token, $result['json']['access']];
   }

   private static function image(): string {
      $image = imagecreatetruecolor(300, 100);
      imagefilledrectangle($image, 0, 0, 300, 100, (int) imagecolorallocate($image, 255, 255, 255));
      imageline($image, 10, 10, 290, 90, (int) imagecolorallocate($image, 0, 0, 0));
      imageline($image, 10, 90, 290, 10, (int) imagecolorallocate($image, 0, 0, 0));
      ob_start();
      imagepng($image);

      return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
   }

   /** @return array<string, mixed> */
   private static function row(string $token): array {
      global $DB;

      return $DB->request(['FROM' => ExternalSignature::getTable(), 'WHERE' => ['token_hash' => hash('sha256', $token)]])->current();
   }

   /** @param array<string, mixed> $values */
   private static function change(string $token, array $values): void {
      global $DB;
      $DB->update(ExternalSignature::getTable(), $values, ['token_hash' => hash('sha256', $token)]);
   }

   private function assertRefused(callable $action): void {
      try {
         $action();
      } catch (\RuntimeException $e) {
         $this->assertNotSame('', $e->getMessage());
         return;
      }
      $this->fail('Action acceptée au lieu d\'être refusée.');
   }

   /** Même réponse que pour un jeton inventé : rien ne dit pourquoi. */
   private function assertSameRefusal(array $result): void {
      $this->assertSame($this->call(ExternalSignatureLogic::randomToken(), 'verify', ['code' => '00000000'], '198.51.100.1'), $result);
      $this->assertSame(403, $result['status']);
   }

   private static function without(string $body, string $text): bool {
      return !str_contains($body, $text);
   }

   public function testDisabledByDefault(): void {
      global $DB;
      $DB->update(Config::getTable(), ['external_sign_types' => '[]'], [new \Glpi\DBAL\QueryExpression('true')]);
      Config::upsertForEntity($this->entity, []);
      $sheet = $this->sheet();
      $this->assertFalse(ExternalSignature::isEnabledSomewhere());
      $this->assertNull(ExternalSignature::getDisplayData($sheet));
      $this->assertRefused(static fn () => ExternalSignature::send($sheet));
   }

   public function testSettingsAreChecked(): void {
      $row = ExternalSignature::settingsRow(['external_sign_types' => ['-1', (string) Assetsign::TYPE_RETURN, '99'], 'external_sign_validity_days' => 90]);
      $this->assertSame(['external_sign_types' => '[' . Assetsign::TYPE_RETURN . ']', 'external_sign_code_email' => 0, 'external_sign_validity_days' => 14], $row);
      $this->assertSame([], ExternalSignature::normalizeTypes('pas du json'));
   }

   public function testAnExternalPersonSignsOnceWithTheCodeGivenByTheTechnician(): void {
      $sheet = $this->sheet();
      $link = ExternalSignature::send($sheet);
      $token = (string) $link->_current_raw_token;
      $this->assertStringEndsWith('/front/externalsign.php#' . $token, $link->getUrl());

      // Ni jeton ni code en clair en base.
      $code = ExternalSignature::giveCode($sheet);
      $stored = (string) json_encode(self::row($token));
      $this->assertStringNotContainsString($token, $stored);
      $this->assertStringNotContainsString($code, $stored);

      // Avant le code : rien de la fiche.
      foreach (['open', 'pdf', 'sign'] as $action) {
         $this->assertSameRefusal($this->call($token, $action));
      }
      $result = $this->call($token, 'verify', ['code' => substr($code, 0, 4) . ' ' . substr($code, 4)]);
      $access = $result['json']['access'];
      $this->assertSame(['success' => true, 'access' => $access], $result['json']);
      // L'accès ne vaut que dans le navigateur qui a saisi le code, et le code ne ressert pas.
      $this->assertSameRefusal($this->call($token, 'open', ['access' => $access], self::IP, ExternalSignatureLogic::randomToken()));
      $this->assertSameRefusal($this->call($token, 'verify', ['code' => $code]));

      $open = $this->call($token, 'open', ['access' => $access]);
      $this->assertSame('Camille Fictive', $open['json']['signer']);

      $sign = ['access' => $access, 'signature' => self::image(), 'consent' => '1'];
      $this->assertSame(400, $this->call($token, 'sign', $sign)['status'], 'Document pas encore affiché.');
      $pdf = $this->call($token, 'pdf', ['access' => $access]);
      $this->assertStringStartsWith('%PDF', (string) file_get_contents((string) $pdf['file']));
      $this->assertSame(400, $this->call($token, 'sign', ['consent' => '0'] + $sign)['status']);
      $this->assertSame(400, $this->call($token, 'sign', ['signature' => 'data:image/png;base64,AAAA'] + $sign)['status']);
      $this->assertSame(200, $this->call($token, 'sign', $sign)['status']);

      $sheet->getFromDB($sheet->getID());
      $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
      $this->assertGreaterThan(0, (int) $sheet->fields['document_id_signed']);
      $proof = Signature::getForAssetsign($sheet->getID());
      $this->assertSame(Signature::IDENTITY_CODE_TEAM, $proof['identity_check']);
      $this->assertSame(self::IP, $proof['ip_address']);
      $row = self::row($token);
      $this->assertSame(ExternalSignature::STATUS_SIGNED, (int) $row['status']);
      $this->assertNull($row['access_hash']);

      // Usage unique.
      foreach (['open', 'pdf', 'sign'] as $action) {
         $this->assertSameRefusal($this->call($token, $action, $sign));
      }
      $this->assertRefused(static fn () => ExternalSignature::send($sheet));
   }

   public function testAGlpiAccountSignsWithoutSessionAndACodeSentByEmail(): void {
      global $DB;
      $this->enable(['external_sign_code_email' => 1]);
      $sheet = $this->sheet([], false);
      $token = (string) ExternalSignature::send($sheet)->_current_raw_token;
      $this->assertRefused(static fn () => ExternalSignature::giveCode($sheet));

      $session = $_SESSION;
      unset($_SESSION['glpiID'], $_SESSION['glpiname'], $_SESSION['glpiactiveprofile'], $_SESSION['glpiactiveentities'], $_SESSION['glpiactiveentities_string']);
      $this->assertSame(['success' => true], $this->call($token, 'request_code')['json']);
      $this->assertSame(['success' => true], $this->call($token, 'request_code')['json']);
      $this->assertSame(1, (int) self::row($token)['codes_sent'], 'Un seul code par minute.');
      $mail = $DB->request(['FROM' => 'glpi_queuednotifications', 'WHERE' => ['itemtype' => ExternalSignature::class, 'event' => 'external_code'], 'ORDER' => 'id DESC'])->current();
      $this->assertSame(self::EMAIL, $mail['recipient']);
      // GLPI 12 chiffre lui-même dans la file le texte d'un e-mail confidentiel, GLPI 11 non.
      $body = (string) $mail['body_html'];
      $body = str_contains($body, '<') ? $body : (string) (new \GLPIKey())->decrypt($body);
      $this->assertSame(1, preg_match('#(?<=<strong>)\d{8}(?=</strong>)#', $body, $matches));
      $this->assertStringNotContainsString($matches[0], (string) $mail['name'], 'Jamais de code dans l\'objet.');

      $access = $this->call($token, 'verify', ['code' => $matches[0]])['json']['access'];
      $this->call($token, 'open', ['access' => $access]);
      $this->call($token, 'pdf', ['access' => $access]);
      $signed = $this->call($token, 'sign', ['access' => $access, 'signature' => self::image(), 'consent' => '1']);
      $this->assertArrayNotHasKey('glpiID', $_SESSION, 'Aucune session ouverte au signataire.');
      $_SESSION = $session;

      $this->assertSame(200, $signed['status']);
      $sheet->getFromDB($sheet->getID());
      $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
      $this->assertSame(Signature::IDENTITY_CODE_EMAIL, Signature::getForAssetsign($sheet->getID())['identity_check']);
   }

   public function testAnUnknownLinkAnswersLikeARealOneWhenACodeIsRequested(): void {
      $token = (string) ExternalSignature::send($this->sheet())->_current_raw_token;
      $this->assertSame($this->call(ExternalSignatureLogic::randomToken(), 'request_code'), $this->call($token, 'request_code'));
      $this->assertSame(0, (int) self::row($token)['codes_sent'], 'Code dicté : aucun e-mail.');
   }

   public function testFiveWrongCodesLockTheLink(): void {
      $sheet = $this->sheet();
      $token = (string) ExternalSignature::send($sheet)->_current_raw_token;
      $code = ExternalSignature::giveCode($sheet);
      $wrong = $code === '00000000' ? '11111111' : '00000000';
      for ($i = 0; $i < ExternalSignature::MAX_CODE_ATTEMPTS; $i++) {
         $this->assertSameRefusal($this->call($token, 'verify', ['code' => $wrong]));
      }
      $this->assertSameRefusal($this->call($token, 'verify', ['code' => $code]));
      $this->assertSame(ExternalSignature::STATUS_LOCKED, (int) self::row($token)['status']);
      $this->assertRefused(static fn () => ExternalSignature::giveCode($sheet));
   }

   /** @return iterable<string, array{array<string, mixed>}> */
   public static function deadLinks(): iterable {
      yield 'lien expiré' => [['date_expiration' => '2020-01-01 00:00:00']];
      yield 'code expiré' => [['code_expiration' => '2020-01-01 00:00:00']];
      yield 'déjà signé' => [['status' => ExternalSignature::STATUS_SIGNED]];
      yield 'révoqué' => [['status' => ExternalSignature::STATUS_REVOKED]];
      yield 'signature en cours' => [['status' => ExternalSignature::STATUS_SIGNING]];
   }

   /** @param array<string, mixed> $values */
   #[DataProvider('deadLinks')]
   public function testADeadLinkIsRefusedLikeAnUnknownOne(array $values): void {
      $sheet = $this->sheet();
      $token = (string) ExternalSignature::send($sheet)->_current_raw_token;
      $code = ExternalSignature::giveCode($sheet);
      self::change($token, $values);
      $this->assertSameRefusal($this->call($token, 'verify', ['code' => $code]));
   }

   public function testAnOpenedAccessStopsWithTheOptionTheSheetOrTime(): void {
      [$token, $access] = $this->opened($this->sheet());
      self::change($token, ['access_expiration' => '2020-01-01 00:00:00']);
      $this->assertSameRefusal($this->call($token, 'open', ['access' => $access]));

      [$token, $access] = $this->opened($this->sheet());
      $this->enable(['external_sign_types' => ['-1']]);
      $this->assertSameRefusal($this->call($token, 'pdf', ['access' => $access]));
      $this->enable();

      $sheet = $this->sheet([], false);
      [$token, $access] = $this->opened($sheet);
      $sheet->update(['id' => $sheet->getID(), 'status' => Assetsign::STATUS_CANCELLED]);
      $this->assertSameRefusal($this->call($token, 'open', ['access' => $access]));
      $this->assertSame(ExternalSignature::STATUS_REVOKED, (int) self::row($token)['status']);
   }

   public function testAnAccessNeverOpensAnotherSheet(): void {
      [$tokenA, $accessA] = $this->opened($this->sheet());
      [$tokenB, $accessB] = $this->opened($this->sheet());
      $this->assertSameRefusal($this->call($tokenA, 'pdf', ['access' => $accessB]));
      $this->assertSameRefusal($this->call($tokenB, 'pdf', ['access' => $accessA]));
   }

   public function testADocumentChangedAfterReadingMustBeReadAgain(): void {
      global $DB;
      $sheet = $this->sheet();
      [$token, $access] = $this->opened($sheet);
      $this->call($token, 'pdf', ['access' => $access]);
      $DB->update(Assetsign::getTable(), ['document_id_unsigned' => 910001], ['id' => $sheet->getID()]);
      $this->assertSame(400, $this->call($token, 'sign', ['access' => $access, 'signature' => self::image(), 'consent' => '1'])['status']);
      $this->assertNull(Signature::getForAssetsign($sheet->getID()));
   }

   public function testATypedSignatureFollowsTheEntitySetting(): void {
      $this->enable(['allow_typed_signature' => 0]);
      $sheet = $this->sheet();
      [$token, $access] = $this->opened($sheet);
      $this->assertFalse($this->call($token, 'open', ['access' => $access])['json']['allow_typed']);
      $this->call($token, 'pdf', ['access' => $access]);
      $this->assertSame(400, $this->call($token, 'sign', ['access' => $access, 'signature' => self::image(), 'signature_method' => 'typed', 'consent' => '1'])['status']);
      $this->assertNull(Signature::getForAssetsign($sheet->getID()));
   }

   public function testTooManyFailuresBlockTheAddressEvenWithAGoodCode(): void {
      $sheet = $this->sheet();
      $token = (string) ExternalSignature::send($sheet)->_current_raw_token;
      $code = ExternalSignature::giveCode($sheet);
      for ($i = 0; $i < ExternalSignature::MAX_IP_FAILURES; $i++) {
         ExternalSignature::logUnknown(self::IP);
      }
      $this->assertSameRefusal($this->call($token, 'verify', ['code' => $code]));
      $this->assertSame(['success' => true], $this->call($token, 'request_code')['json']);
      $this->assertSame(200, $this->call($token, 'verify', ['code' => $code], '198.51.100.9')['status']);
   }

   public function testANewLinkReplacesTheOldOneAndTheTeamCanRevoke(): void {
      $sheet = $this->sheet();
      $first = (string) ExternalSignature::send($sheet)->_current_raw_token;
      $second = (string) ExternalSignature::send($sheet)->_current_raw_token;
      $this->assertSame(ExternalSignature::STATUS_REVOKED, (int) self::row($first)['status']);
      $code = ExternalSignature::giveCode($sheet);
      $this->assertSameRefusal($this->call($first, 'verify', ['code' => $code]));

      (new AssetsignFormController())->externalSignature($sheet, ['external_revoke' => 1]);
      $this->assertSameRefusal($this->call($second, 'verify', ['code' => $code]));
      $this->assertRefused(static fn () => ExternalSignature::revoke($sheet));
   }

   public function testSendingIsRefusedWithoutRightAddressMailOrHttps(): void {
      global $CFG_GLPI;
      $sheet = $this->sheet();
      $this->assertRefused(static fn () => ExternalSignature::send($sheet, 'intrus@example.test'));

      $noEmail = $this->sheet(['external_beneficiary_contact' => '01 23 45 67 89']);
      $this->assertRefused(static fn () => ExternalSignature::send($noEmail));

      $CFG_GLPI['url_base'] = 'http://glpi.example';
      $this->assertRefused(static fn () => ExternalSignature::send($sheet));
      $CFG_GLPI['url_base'] = 'https://glpi.example';
      $CFG_GLPI['notifications_mailing'] = 0;
      $this->assertRefused(static fn () => ExternalSignature::send($sheet));
      $CFG_GLPI['notifications_mailing'] = 1;

      $token = (string) ExternalSignature::send($sheet)->_current_raw_token;
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = READ;
      foreach (['send', 'giveCode', 'revoke'] as $action) {
         $this->assertRefused(static fn () => ExternalSignature::$action($sheet));
      }
      $this->assertFalse(ExternalSignature::getDisplayData($sheet)['can_manage']);
      $this->assertSame(ExternalSignature::STATUS_OPEN, (int) self::row($token)['status']);

      // Fiche d'une entité que le technicien ne voit pas.
      $_SESSION['glpiactiveprofile'][Profile::RIGHT_ASSETSIGN] = ALLSTANDARDRIGHT;
      $_SESSION['glpiactiveentities'] = [0];
      $_SESSION['glpiactiveentities_string'] = "'0'";
      $this->assertRefused(static fn () => ExternalSignature::giveCode($sheet));
   }

   public function testADisabledNotificationIsReportedAndLeavesNoLink(): void {
      global $DB;
      $DB->update('glpi_notifications', ['is_active' => 0], ['itemtype' => ExternalSignature::class]);
      $sheet = $this->sheet();
      $this->assertRefused(static fn () => ExternalSignature::send($sheet));
      $this->assertNull(ExternalSignature::openFor($sheet));
   }

   public function testTheSheetShowsTheCodeOnceAndNeverTheLink(): void {
      $sheet = $this->sheet();
      $controller = new AssetsignFormController();
      $this->assertStringContainsString(self::EMAIL, $controller->externalSignature($sheet, ['external_send' => 1]));
      $this->assertSame('', $controller->externalSignature($sheet, ['external_code' => 1]));

      $render = static fn (): string => TemplateRenderer::getInstance()->render('@assetsign/_external_signature.html.twig', [
         'external' => ExternalSignature::getDisplayData($sheet), 'sheet_id' => $sheet->getID(), 'csrf_token' => 'x',
      ]);
      $first = $render();
      $this->assertStringContainsString('id="assetsign-external-code"', $first);
      $this->assertStringContainsString('name="external_revoke"', $first);
      $this->assertTrue(self::without($first, 'externalsign.php'));
      $this->assertTrue(self::without($render(), 'id="assetsign-external-code"'));
      $this->assertCount(2, ExternalSignature::getDisplayData($sheet)['journal']);
   }

   public function testThePublicPageSaysNothingAboutTheLink(): void {
      $html = TemplateRenderer::getInstance()->render('@assetsign/external_sign.html.twig', ['lang' => 'fr', 'form_token' => 'x']);
      $this->assertStringContainsString('name="robots" content="noindex, nofollow"', $html);
      $this->assertStringContainsString('id="code-form"', $html);
      $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)|<style|\sstyle=|\son[a-z]+=/i', $html, 'Politique de contenu : rien en ligne.');
   }

   public function testCleanupClosesExpiredLinksAndForgetsOldAttempts(): void {
      global $DB;
      $token = (string) ExternalSignature::send($this->sheet())->_current_raw_token;
      self::change($token, ['date_expiration' => '2020-01-01 00:00:00']);
      ExternalSignature::logUnknown('203.0.113.77');
      $DB->update(ExternalSignature::EVENTS_TABLE, ['date_creation' => '2020-01-01 00:00:00'], ['ip_address' => '203.0.113.77']);
      $this->assertGreaterThanOrEqual(1, ExternalSignature::cleanup());
      $this->assertSame(ExternalSignature::STATUS_EXPIRED, (int) self::row($token)['status']);
      $this->assertSame(0, countElementsInTable(ExternalSignature::EVENTS_TABLE, ['ip_address' => '203.0.113.77']));
   }

   public function testAnonymisationErasesThePersonAndTheAddresses(): void {
      $sheet = $this->sheet();
      [$token] = $this->opened($sheet);
      ExternalSignature::anonymizeForSheet($sheet->getID());
      $row = self::row($token);
      $this->assertSame(['', '', 0], [$row['signer_name'], $row['signer_email'], (int) $row['signer_users_id']]);
      $this->assertSame(0, countElementsInTable(ExternalSignature::EVENTS_TABLE, ['plugin_assetsign_externalsignatures_id' => $row['id'], 'ip_address' => ['<>', '']]));
   }

   public function testTheUsualSignatureLinkIsNotAnExternalLink(): void {
      $sheet = $this->sheet([], false);
      $this->assertSameRefusal($this->call(Token::createForAssetsign($sheet, 30), 'open'));
   }
}
