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
use GlpiPlugin\Assetsign\Compat\Http;
use GlpiPlugin\Assetsign\Config;
use GlpiPlugin\Assetsign\ConfigTransfer;
use GlpiPlugin\Assetsign\DocumentSeal;
use GlpiPlugin\Assetsign\Install\Backup;
use GlpiPlugin\Assetsign\IntegrityCheck;
use GlpiPlugin\Assetsign\Pdf\SignatureStamper;
use GlpiPlugin\Assetsign\Seal\PdfSealReader;
use GlpiPlugin\Assetsign\Seal\TimestampClient;
use GlpiPlugin\Assetsign\SealSample;
use GlpiPlugin\Assetsign\SealSettings;

/**
 * Issue #375 : réglages du scellement (secrets, héritage, contrôles) et scellement des fiches signées,
 * échecs compris : la signature de la personne n'est jamais perdue.
 */
final class DocumentSealTest extends AssetsignTestCase
{
   private const SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

   private string $workDir = '';

   /** @var resource|null */
   private $server = null;

   /** @var array{cert: string, key: string}|null */
   private static ?array $pair = null;

   protected function setUp(): void {
      parent::setUp();
      self::$pair ??= SealFixtures::certificate(['cn' => 'Société Exemple']);
      $this->workDir = GLPI_TMP_DIR . '/seal-' . bin2hex(random_bytes(4));
      mkdir($this->workDir);
      TimestampClient::resetBudget();
   }

   protected function tearDown(): void {
      if (is_resource($this->server)) {
         proc_terminate($this->server);
         proc_close($this->server);
      }
      array_map('unlink', glob($this->workDir . '/*') ?: []);
      rmdir($this->workDir);
      TimestampClient::resetBudget();
      parent::tearDown();
   }

   private static function password(): string {
      return 'mot-de-passe-' . 'fictif';
   }

   /** @return array{name: string, tmp_name: string, error: int} */
   private function upload(?string $content = null, string $name = 'organisation.p12'): array {
      $path = $this->workDir . '/' . bin2hex(random_bytes(4));
      file_put_contents($path, $content ?? SealFixtures::pkcs12((array) self::$pair, self::password()));

      return ['name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK];
   }

   private function enable(int $entityId, array $input = []): void {
      $error = SealSettings::save($entityId, $input + ['is_active' => 1, 'certificate_password' => self::password()], $this->upload());
      $this->assertNull($error);
   }

   private function sheet(int $entityId): Assetsign {
      $computer = $this->createTestComputer($entityId, 'PHPUNIT-PC-SCELLE');
      $sheet = $this->createBareAssetsign($entityId, Assetsign::TYPE_HANDOVER, Assetsign::STATUS_SENT);
      $sheet->update(['id' => $sheet->getID(), 'items_id' => $computer->getID()]);
      $sheet->getFromDB($sheet->getID());

      return $sheet;
   }

   private function sign(Assetsign $sheet): string {
      $result = (new SignatureStamper())->apply($sheet, self::SIGNATURE);
      $sheet->markSigned($result['path'], ['signer_name' => 'Personne Exemple', 'document_hash' => $result['hash'], 'signed_at' => $result['signed_at']], false);
      $sheet->getFromDB($sheet->getID());
      $document = new \Document();
      $document->getFromDB((int) $sheet->fields['document_id_signed']);
      $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
      $this->assertSame($result['hash'], hash_file('sha256', $path));

      return $path;
   }

   /** @return list<string> */
   private function anomalies(int $entityId): array {
      return array_column(IntegrityCheck::check([$entityId])['anomalies'], 'code');
   }

   public function testDisabledByDefaultNothingChanges(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit Scellement absent');
      $this->assertFalse(SealSettings::display($entityId)['is_active']);
      $this->assertSame('', SealSettings::display($entityId)['timestamp_url']);
      $sheet = $this->sheet($entityId);
      $path = $this->sign($sheet);
      $this->assertStringNotContainsString('ETSI.CAdES.detached', (string) file_get_contents($path));
      $this->assertSame([], DocumentSeal::getForSheet($sheet->getID()));
      $this->assertSame([], DocumentSeal::getForSheet(0));
      $this->assertSame([], $this->anomalies($entityId));
      $this->assertSame('certificate_missing', SealSample::run($entityId)['error']);
   }

   public function testThePrivateKeyIsEncryptedAndNeverShownNorExported(): void {
      global $DB;

      $entityId = $this->createTestEntity(0, 'PHPUnit Scellement secrets');
      $log = GLPI_LOG_DIR . '/assetsign.log';
      $before = is_file($log) ? (int) filesize($log) : 0;
      $this->enable($entityId);
      $row = $DB->request(['FROM' => SealSettings::TABLE, 'WHERE' => ['entities_id' => $entityId]])->current();
      $this->assertStringNotContainsString('PRIVATE KEY', (string) $row['private_key']);
      $this->assertStringContainsString('PRIVATE KEY', (string) (new \GLPIKey())->decrypt($row['private_key']));
      $this->assertNotContains(self::password(), array_map('strval', $row), 'Le mot de passe n\'est pas enregistré.');
      $this->assertSame([SealSettings::TABLE . '.private_key'], SealSettings::securedFields());
      $this->assertContains(SealSettings::TABLE . '.private_key', (new \GLPIKey())->getFields(), 'Rechiffrée au changement de clé de GLPI.');
      $this->assertContains(SealSettings::TABLE, Backup::TABLES);
      $this->assertContains(DocumentSeal::TABLE, Backup::TABLES);

      $secrets = ['PRIVATE KEY', self::password(), (string) $row['private_key']];
      clearstatcache();
      $outputs = [
         'écran'   => TemplateRenderer::getInstance()->render('@assetsign/seal_settings.html.twig', [
            'seal' => SealSettings::display($entityId), 'entity_id' => $entityId, 'entity_name' => 'Entité', 'can_edit' => true,
            'max_alert_days' => 365, 'action' => '', 'config_url' => '',
         ]),
         'export'  => (string) json_encode(ConfigTransfer::export($entityId, true, true)),
         'journal' => is_file($log) ? (string) file_get_contents($log, false, null, $before) : '',
      ];
      foreach ($outputs as $where => $output) {
         foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $output, $where);
         }
      }
      $this->assertStringContainsString('Société Exemple', $outputs['écran']);
      $this->assertStringNotContainsString('sealsettings', $outputs['export']);
   }

   public function testAnInvalidFormChangesNothing(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit Scellement refus');
      $this->assertSame('certificate_missing', SealSettings::save($entityId, ['is_active' => 1]));
      $input = ['is_active' => 1, 'certificate_password' => self::password()];
      $this->assertSame('file_not_pkcs12', SealSettings::save($entityId, $input, $this->upload(null, 'organisation.txt')));
      $this->assertSame('file_not_pkcs12', SealSettings::save($entityId, $input, ['error' => UPLOAD_ERR_INI_SIZE, 'name' => 'a.p12', 'tmp_name' => '']));
      $this->assertSame('wrong_password', SealSettings::save($entityId, ['certificate_password' => 'autre'], $this->upload()));
      foreach ([
         'ftp://horodatage.example/'                             => Http::ERROR_SCHEME,
         'http://127.0.0.1/tsa'                                  => Http::ERROR_INTERNAL,
         'http://169.254.169.254/'                               => Http::ERROR_INTERNAL,
         'https://compte:' . 'fictif' . '@horodatage.example/'   => 'url_credentials',
         'https://horodatage.example/' . str_repeat('a', 250)    => 'url_too_long',
      ] as $url => $reason) {
         $this->assertSame($reason, SealSettings::save($entityId, $input + ['timestamp_url' => $url], $this->upload()), $url);
      }
      $this->assertNull(SealSettings::getForEntity($entityId));
   }

   public function testInheritanceRemovalAndReset(): void {
      $parent = $this->createTestEntity(0, 'PHPUnit Scellement parent');
      $child = $this->createTestEntity($parent, 'PHPUnit Scellement enfant');
      $this->enable($parent, ['alert_days' => 9999]);
      $shown = SealSettings::display($child);
      $this->assertTrue($shown['is_active']);
      $this->assertFalse($shown['own']);
      $this->assertStringContainsString('PHPUnit Scellement parent', $shown['inherited_from']);
      $this->assertSame(SealSettings::MAX_ALERT_DAYS, $shown['alert_days']);

      // Réglages propres, inactifs : la sous-entité ne scelle plus.
      $this->assertNull(SealSettings::save($child, []));
      $this->assertFalse(SealSettings::display($child)['is_active']);
      $this->assertNull(DocumentSeal::seal('%PDF-1.7', $child));
      SealSettings::deleteForEntity($child);
      SealSettings::deleteForEntity($child);
      $this->assertTrue(SealSettings::display($child)['is_active']);

      // Réenregistrer sans fichier garde le certificat ; le supprimer oblige à désactiver.
      $this->assertNull(SealSettings::save($parent, ['is_active' => 1]));
      $this->assertSame('valid', SealSettings::display($parent)['state']);
      $this->assertSame('certificate_missing', SealSettings::save($parent, ['is_active' => 1, 'remove_certificate' => 1]));
      $this->assertNull(SealSettings::save($parent, ['remove_certificate' => 1]));
      $this->assertSame('missing', SealSettings::display($parent)['state']);
   }

   public function testSignedSheetIsSealedShownAndChecked(): void {
      $entityId = $this->createTestEntity(0, 'PHPUnit Scellement fiche');
      Config::upsertForEntity($entityId, ['protect_pdf' => 1]);
      $this->enable($entityId);
      $sheet = $this->sheet($entityId);
      $path = $this->sign($sheet);
      $content = (string) file_get_contents($path);
      $this->assertSame('Société Exemple', PdfSealReader::verify($content)['signer']);
      $seals = DocumentSeal::getForSheet($sheet->getID());
      $this->assertSame([hash('sha256', $content)], array_keys($seals));
      $this->assertSame(DocumentSeal::STATUS_SEALED, (int) reset($seals)['status']);
      $this->assertSame([], $this->anomalies($entityId));
      $this->assertSame('', SealSample::run($entityId)['error']);

      // Fichier et empreinte remplacés ensemble : seul le scellement montre la modification.
      global $DB;
      $changed = str_replace('%PDF-1.7', '%PDF-1.6', $content);
      file_put_contents($path, $changed);
      $this->assertSame([IntegrityCheck::ANOMALY_HASH_MISMATCH], $this->anomalies($entityId));
      foreach (['glpi_plugin_assetsign_signatures', DocumentSeal::TABLE] as $table) {
         $DB->update($table, ['document_hash' => hash('sha256', $changed)], ['plugin_assetsign_assetsigns_id' => $sheet->getID()]);
      }
      $this->assertSame([IntegrityCheck::ANOMALY_SEAL_INVALID], $this->anomalies($entityId));
      unlink($path);
   }

   public function testAFailedSealKeepsTheSignatureAndIsVisible(): void {
      global $DB;

      $entityId = $this->createTestEntity(0, 'PHPUnit Scellement en échec');
      $this->enable($entityId);
      $DB->update(SealSettings::TABLE, ['private_key' => (new \GLPIKey())->encrypt('illisible')], ['entities_id' => $entityId]);
      $sheet = $this->sheet($entityId);
      $path = $this->sign($sheet);
      $this->assertSame(Assetsign::STATUS_SIGNED, (int) $sheet->fields['status']);
      $this->assertStringStartsWith('%PDF', (string) file_get_contents($path));
      $seals = DocumentSeal::getForSheet($sheet->getID());
      $seal = reset($seals);
      $this->assertTrue($seal['failed']);
      $this->assertSame('key_unreadable', $seal['error_code']);
      $this->assertSame([IntegrityCheck::ANOMALY_SEAL_FAILED], $this->anomalies($entityId));
      $this->assertSame(1, DocumentSeal::countRecentFailures([$entityId]));
      $this->assertSame(0, DocumentSeal::countRecentFailures([]));
      $row = TemplateRenderer::getInstance()->render('@assetsign/_seal_row.html.twig', ['seal' => $seal]);
      $this->assertStringContainsString('alert-danger', $row);
      $this->assertSame('key_unreadable', SealSample::run($entityId)['error']);
      unlink($path);
   }

   public function testExpiryIsAnnouncedAndAnExpiredCertificateNeverSeals(): void {
      global $DB;

      $entityId = $this->createTestEntity(0, 'PHPUnit Scellement périmé');
      $this->enable($entityId, ['alert_days' => 365]);
      // Bien en deçà des 365 jours d'alerte : le résultat ne dépend pas de la seconde de création.
      $soon = SealFixtures::certificate(['days' => 300]);
      $DB->update(SealSettings::TABLE, [
         'certificate' => $soon['cert'],
         'private_key' => (new \GLPIKey())->encrypt($soon['key']),
      ], ['entities_id' => $entityId]);
      $this->assertSame('expiring', SealSettings::display($entityId)['state']);
      $alerts = SealSettings::expiring([$entityId]);
      $this->assertSame([$entityId], array_column($alerts, 'entities_id'));
      $html = TemplateRenderer::getInstance()->render('@assetsign/seal_alerts.html.twig', [
         'expiring' => $alerts, 'failures' => 2, 'days' => 7, 'settings_url' => '/reglages', 'integrity_url' => '/integrite',
      ]);
      $this->assertStringContainsString('/reglages?entities_id=' . $entityId, $html);
      $this->assertStringContainsString('/integrite', $html);

      // Zéro jour de validité : périmé à la seconde suivante (PHP refuse une durée négative).
      $old = SealFixtures::certificate(['days' => 0]);
      sleep(2);
      $DB->update(SealSettings::TABLE, [
         'certificate' => $old['cert'],
         'private_key' => (new \GLPIKey())->encrypt($old['key']),
      ], ['entities_id' => $entityId]);
      $this->assertSame('expired', SealSettings::display($entityId)['state']);
      $this->assertSame('certificate_expired', DocumentSeal::seal('%PDF-1.7', $entityId)['error'] ?? '');
      $this->assertSame([], SealSettings::expiring([]));
      $DB->update(SealSettings::TABLE, ['certificate' => 'illisible'], ['entities_id' => $entityId]);
      $this->assertSame('missing', SealSettings::display($entityId)['state']);
   }

   /** Service local : demande conforme, réponse contrôlée, et sceau gardé quand il est en panne. */
   public function testTimestampServiceIsCalledOnlyWithADigest(): void {
      global $DB;

      $entityId = $this->createTestEntity(0, 'PHPUnit Scellement horodaté');
      $this->enable($entityId);
      $port = $this->startTimestampServer();
      Http::setAllowPrivateNetworks(true);
      $use = static fn (string $path) => $DB->update(SealSettings::TABLE, ['timestamp_url' => "http://127.0.0.1:$port$path"], ['entities_id' => $entityId]);
      $use('/tsa');
      $sheet = $this->sheet($entityId);
      $path = $this->sign($sheet);
      $seals = DocumentSeal::getForSheet($sheet->getID());
      $seal = reset($seals);
      $check = PdfSealReader::verify((string) file_get_contents($path));
      $this->assertSame([], $this->anomalies($entityId));
      unlink($path);

      if (class_exists(\Glpi\Toolbox\HttpClient::class) && !Http::glpiAllowsPrivateNetworks()) {
         // GLPI 12 refuse les adresses internes sans sa constante : scellé, sans horodatage.
         $this->assertTrue($seal['partial']);
         $this->assertSame(Http::ERROR_GLPI_CONTEXT, $seal['error_code']);
         $this->assertNull($check['timestamp']);
         return;
      }
      $this->assertSame('', $seal['error_code']);
      $this->assertSame('Horodatage Exemple', $seal['timestamp_authority']);
      $this->assertNotNull($check['timestamp']);
      $request = (array) json_decode((string) file_get_contents($this->workDir . '/request.json'), true);
      $this->assertSame('application/timestamp-query', $request['type']);
      $this->assertLessThan(100, $request['length'], 'Une empreinte, jamais le document.');

      foreach (['/refus' => 'timestamp_refused', '/panne' => 'timestamp_unreachable', '/tsa' => 'timestamp_skipped'] as $target => $reason) {
         $use($target);
         $result = DocumentSeal::seal((new \GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder())->renderPdf('<p>Essai</p>'), $entityId);
         $this->assertSame([DocumentSeal::STATUS_NO_TIMESTAMP, $reason], [$result['status'] ?? 0, $result['error'] ?? ''], $target);
         $this->assertNull(PdfSealReader::verify($result['pdf'] ?? '')['timestamp']);
      }
   }

   private function startTimestampServer(): int {
      global $CFG_GLPI;

      if (!function_exists('proc_open') || !empty($CFG_GLPI['proxy_name'])) {
         $this->markTestSkipped('proc_open indisponible ou proxy configuré.');
      }
      $socket = stream_socket_server('tcp://127.0.0.1:0');
      $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
      fclose($socket);
      file_put_contents($this->workDir . '/authority.json', json_encode(SealFixtures::timestampAuthority()));
      file_put_contents($this->workDir . '/router.php', '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';' . <<<'PHP'

$body = (string) file_get_contents('php://input');
file_put_contents(__DIR__ . '/request.json', json_encode(['type' => $_SERVER['CONTENT_TYPE'] ?? '', 'length' => strlen($body)]));
if ($_SERVER['REQUEST_URI'] === '/panne') {
    http_response_code(503);
    return true;
}
header('Content-Type: application/timestamp-reply');
$authority = json_decode((string) file_get_contents(__DIR__ . '/authority.json'), true);
echo \GlpiPlugin\Assetsign\Tests\SealFixtures::timestampReply($body, $authority, $_SERVER['REQUEST_URI'] === '/refus' ? ['status' => 2] : []);
return true;
PHP);
      $log = ['file', $this->workDir . '/out.log', 'a'];
      $this->server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->workDir . '/router.php'], [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes);
      for ($i = 0; $i < 50; $i++) {
         $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
         if ($probe !== false) {
            fclose($probe);
            return $port;
         }
         usleep(100000);
      }
      $this->markTestSkipped('Le serveur PHP local n\'a pas démarré.');
   }
}
