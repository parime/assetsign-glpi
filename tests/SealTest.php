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

use GlpiPlugin\Assetsign\Pdf\HandoverPdfBuilder;
use GlpiPlugin\Assetsign\Seal\CadesSignature;
use GlpiPlugin\Assetsign\Seal\CmsReader;
use GlpiPlugin\Assetsign\Seal\Der;
use GlpiPlugin\Assetsign\Seal\PdfSealer;
use GlpiPlugin\Assetsign\Seal\PdfSealReader;
use GlpiPlugin\Assetsign\Seal\SealCertificate;
use GlpiPlugin\Assetsign\Seal\SealException;
use GlpiPlugin\Assetsign\Seal\SealMessages;
use GlpiPlugin\Assetsign\Seal\Timestamp;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Issue #375 : enveloppe de signature, lecture du certificat, scellement du PDF et horodatage, sans
 * base de données. Le contrôle par des outils indépendants (pdfsig, pyHanko) est décrit dans la PR.
 */
final class SealTest extends AssetsignTestCase
{
   private static function identity(array $options = []): SealCertificate {
      $pair = SealFixtures::certificate($options);

      return SealCertificate::fromPem($pair['cert'], $pair['key']);
   }

   private function pdf(bool $protect = false, ?HandoverPdfBuilder &$builder = null): string {
      $builder = new HandoverPdfBuilder();

      return $builder->renderPdf('<html><body><p>Fiche <a href="https://exemple.invalid/">lien</a></p></body></html>', $protect);
   }

   private function assertReason(string $reason, callable $call): void {
      try {
         $call();
      } catch (SealException $e) {
         $this->assertSame($reason, $e->reason);
         return;
      }
      $this->fail('Aucune erreur, attendue : ' . $reason);
   }

   public function testDerRoundTripAndMalformedInput(): void {
      foreach (['1.2.840.113549.1.9.16.2.47', '2.16.840.1.101.3.4.2.1', '0.9.2342.19200300.100.1.1'] as $oid) {
         $this->assertSame($oid, Der::parse(Der::oid($oid))->toOid());
      }
      $this->assertSame("\x02\x02\x00\x80", Der::integer("\x80"));
      $this->assertSame("\x02\x01\x00", Der::integer("\x00"));
      $long = str_repeat('a', 70000);
      $this->assertSame($long, Der::parse(Der::octets($long))->content);
      foreach (["\x30", "\x30\x05\x01", "\x30\x80\x00\x00", "\x1F\x01\x00", "\x05\x00\x00", "\x30\x85\x01\x01\x01\x01\x01"] as $bad) {
         $this->assertReason('invalid_asn1', static fn () => Der::parse($bad));
      }
      $this->assertReason('invalid_asn1', static fn () => Der::parse(Der::null())->toOid());
      $this->assertReason('invalid_asn1', static fn () => Der::parse(Der::sequence())->child(0, Der::OID));
      $this->assertReason('invalid_asn1', static fn () => Der::parse("\x06\x00")->toOid());
   }

   public function testReadsPkcs12AndExplainsEveryRefusal(): void {
      $password = 'mot-de-passe-' . 'fictif';
      $pair = SealFixtures::certificate(['cn' => 'Société Exemple']);
      $other = SealFixtures::certificate(['cn' => 'Autorité intermédiaire']);
      $read = SealCertificate::fromPkcs12(SealFixtures::pkcs12($pair, $password, [$other['cert'], $pair['cert']]), $password);
      $read->assertUsable();
      $this->assertCount(1, $read->chain, 'Le certificat lui-même n\'est pas répété dans la chaîne.');
      $this->assertCount(2, $read->allDer());
      $this->assertTrue($read->isRsa());
      $info = SealCertificate::describe($read->certificatePem);
      $this->assertSame('Société Exemple', $info['subject']);
      $this->assertTrue($info['self_signed']);

      $p12 = SealFixtures::pkcs12($pair, $password);
      $this->assertReason('wrong_password', static fn () => SealCertificate::fromPkcs12($p12, 'autre'));
      $this->assertReason('file_not_pkcs12', static fn () => SealCertificate::fromPkcs12('texte', ''));
      $this->assertReason('file_not_pkcs12', static fn () => SealCertificate::fromPkcs12("\x30\x03\x02\x01\x00", ''));
      $this->assertReason('file_not_pkcs12', static fn () => SealCertificate::fromPkcs12(str_repeat("\x30", SealCertificate::MAX_FILE_BYTES + 1), ''));
      $this->assertReason('key_mismatch', static fn () => SealCertificate::fromPem($pair['cert'], $other['key']));
      $this->assertReason('certificate_invalid', static fn () => SealCertificate::fromPem('rien', $pair['key']));
      $this->assertReason('key_unreadable', static fn () => SealCertificate::fromPem($pair['cert'], 'rien'));
      $this->assertReason('certificate_invalid', static fn () => SealCertificate::describe('rien'));
      $this->assertReason('certificate_invalid', static fn () => SealCertificate::pemToDer('rien'));
      $this->assertReason('certificate_expired', static fn () => $read->assertUsable(time() + 366 * 86400));
      $this->assertReason('certificate_not_yet_valid', static fn () => $read->assertUsable(time() - 86400));
      $this->assertReason('key_too_short', static fn () => self::identity(['key' => ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]]));
      $this->assertReason('certificate_usage', static fn () => self::identity(['extensions' => 'keyUsage = keyEncipherment'])->assertUsable());
      self::identity(['extensions' => 'keyUsage = digitalSignature'])->assertUsable();
   }

   /** @return iterable<string, array{0: bool, 1: bool}> */
   public static function sealedKinds(): iterable {
      yield 'RSA' => [false, false];
      yield 'RSA, PDF protégé' => [false, true];
      yield 'courbe elliptique' => [true, false];
   }

   #[DataProvider('sealedKinds')]
   public function testSealCoversTheWholeFileAndDetectsAnyChange(bool $elliptic, bool $protect): void {
      $certificate = self::identity(
         ['cn' => 'Société Exemple'] + ($elliptic ? ['key' => ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']] : [])
      );
      $pdf = $this->pdf($protect, $builder);
      $this->assertSame($protect, $builder->stringCipher() !== null);
      $sealed = (new PdfSealer($pdf, $builder->stringCipher()))->seal($certificate);
      $this->assertFalse($sealed['timestamped']);
      $this->assertStringStartsWith(rtrim($pdf), $sealed['pdf'], 'Les octets d\'origine ne changent pas.');
      $this->assertStringContainsString('/SubFilter /ETSI.CAdES.detached', $sealed['pdf']);

      $check = PdfSealReader::verify($sealed['pdf']);
      $this->assertSame('Société Exemple', $check['signer']);
      $this->assertNull($check['timestamp']);
      $this->assertSame($check, PdfSealReader::verify($sealed['pdf'], strtoupper($check['fingerprint'])));

      $this->assertReason('signer_certificate', static fn () => PdfSealReader::verify($sealed['pdf'], str_repeat('0', 64)));
      $this->assertReason('content_modified', static fn () => PdfSealReader::verify($sealed['pdf'] . "\n"));
      $changed = $sealed['pdf'];
      $changed[200] = $changed[200] === 'A' ? 'B' : 'A';
      $this->assertReason('content_modified', static fn () => PdfSealReader::verify($changed));
      $this->assertReason('seal_missing', static fn () => PdfSealReader::verify($pdf));
   }

   public function testTheEnvelopeFollowsThePadesBaselineProfile(): void {
      $certificate = self::identity();
      $sealed = (new PdfSealer($this->pdf()))->seal($certificate)['pdf'];
      $this->assertSame(1, preg_match('/\/Contents <([0-9a-f]+)>/', $sealed, $match));
      $offset = 0;
      $cms = Der::read((string) hex2bin($match[1]), $offset);
      $signedData = $cms->child(1, Der::CONTEXT_0)->child(0, Der::SEQUENCE)->children();
      $this->assertCount(1, $signedData[2]->children(), 'Aucun contenu dans le CMS : signature détachée.');
      $signer = $signedData[4]->child(0, Der::SEQUENCE)->children();
      $attributes = array_map(static fn (Der $a): string => $a->child(0, Der::OID)->toOid(), $signer[3]->children());
      sort($attributes);
      // Ni signing-time (1.2.840.113549.1.9.5), ni autre attribut : EN 319 142-1, tableau 1.
      $this->assertSame(
         [CadesSignature::OID_SIGNING_CERT_V2, CadesSignature::OID_CONTENT_TYPE, CadesSignature::OID_MESSAGE_DIGEST],
         $attributes
      );
      $this->assertMatchesRegularExpression('/\/M <[0-9a-f]+>/', $sealed);
   }

   public function testRefusesAPdfItCannotSeal(): void {
      $certificate = self::identity();
      $pdf = $this->pdf();
      $this->assertReason('pdf_unsupported', static fn () => new PdfSealer('texte'));
      $this->assertReason('pdf_unsupported', static fn () => new PdfSealer("%PDF-1.7\nstartxref\n9\n%%EOF\n"));
      $sealed = (new PdfSealer($pdf))->seal($certificate)['pdf'];
      $this->assertReason('pdf_unsupported', static fn () => new PdfSealer($sealed));
      $protected = $this->pdf(true);
      $this->assertReason('pdf_encrypted', static fn () => new PdfSealer($protected));
      $form = str_replace('/Type /Catalog', '/AcroForm 1 0R', $pdf);
      $this->assertReason('pdf_unsupported', static fn () => (new PdfSealer($form))->seal($certificate));
      $noPages = str_replace('/Kids', '/Kidz', $pdf);
      $this->assertReason('pdf_unsupported', static fn () => (new PdfSealer($noPages))->seal($certificate));
   }

   public function testTimestampIsCheckedBeforeBeingKept(): void {
      $authority = SealFixtures::timestampAuthority();
      $hash = hash('sha256', 'signature', true);
      $nonce = random_bytes(16);
      $request = Timestamp::buildRequest($hash, $nonce);
      $reply = static fn (array $overrides = [], ?array $by = null): string => SealFixtures::timestampReply($request, $by ?? $authority, $overrides);

      $timestamp = Timestamp::fromReply($reply(), $hash, $nonce);
      $this->assertSame('Horodatage Exemple', $timestamp->authority);
      $this->assertLessThan(60, abs(time() - $timestamp->time->getTimestamp()));
      $this->assertSame('2030-01-02 03:04:05', Timestamp::fromReply(
         SealFixtures::timestampReply($request, SealFixtures::certificate(['days' => 3650, 'extensions' => 'extendedKeyUsage = critical,timeStamping']), ['time' => '20300102030405.25Z', 'status' => 1]),
         $hash,
         $nonce
      )->time->format('Y-m-d H:i:s'));

      $refused = [
         'timestamp_reply'       => ['', $reply(['time' => '2030Z']), $reply(['time' => gmdate('YmdHis') . '+0100']), $reply(['contentType' => CadesSignature::OID_DATA])],
         'timestamp_refused'     => [$reply(['status' => 2])],
         'timestamp_mismatch'    => [$reply(['hash' => hash('sha256', 'autre', true)]), $reply(['nonce' => random_bytes(16)])],
         'timestamp_certificate' => [$reply([], SealFixtures::certificate()), $reply(['time' => '20010101000000Z'])],
         'invalid_asn1'          => ['<html>erreur</html>'],
      ];
      foreach ($refused as $reason => $replies) {
         foreach ($replies as $content) {
            $this->assertReason($reason, static fn () => Timestamp::fromReply($content, $hash, $nonce));
         }
      }
      $this->assertReason('content_modified', static function () use ($reply, $hash, $nonce): void {
         $content = $reply();
         $position = (int) strpos($content, hash('sha256', 'signature', true));
         $content[$position] = $content[$position] === 'x' ? 'y' : 'x';
         Timestamp::fromReply($content, $hash, $nonce);
      });
   }

   public function testSealsWithATimestampAndKeepsTheSealWhenTheTokenDoesNotFit(): void {
      $authority = SealFixtures::timestampAuthority();
      $certificate = self::identity();
      $sealed = (new PdfSealer($this->pdf()))->seal($certificate, static function (string $hash) use ($authority): string {
         $nonce = random_bytes(16);
         return Timestamp::fromReply(SealFixtures::timestampReply(Timestamp::buildRequest($hash, $nonce), $authority), $hash, $nonce)->token;
      });
      $this->assertTrue($sealed['timestamped']);
      $this->assertSame('Horodatage Exemple', PdfSealReader::verify($sealed['pdf'])['timestamp']?->authority);

      $tooLarge = (new PdfSealer($this->pdf()))->seal($certificate, static fn (): string => Der::octets(str_repeat('x', 60000)));
      $this->assertFalse($tooLarge['timestamped']);
      $this->assertNull(PdfSealReader::verify($tooLarge['pdf'])['timestamp']);
      $this->assertFalse((new PdfSealer($this->pdf()))->seal($certificate, static fn (): ?string => null)['timestamped']);
   }

   public function testAForgedSignatureIsRefused(): void {
      $certificate = self::identity();
      $signature = CadesSignature::sign(hash('sha256', 'contenu', true), $certificate);
      $der = $signature->toDer();
      $this->assertSame($certificate->der(), CmsReader::verify($der, 'contenu')->certificateDer);
      $this->assertReason('content_modified', static fn () => CmsReader::verify($der, 'autre'));
      $forged = str_replace($signature->value, strrev($signature->value), $der);
      $this->assertReason('signature_invalid', static fn () => CmsReader::verify($forged, 'contenu'));
      $this->assertReason('invalid_cms', static fn () => CmsReader::verify($der));
      $this->assertReason('invalid_cms', static fn () => CmsReader::verify(Der::sequence(Der::oid(CadesSignature::OID_DATA))));
      $sha1 = str_replace(Der::oid(CadesSignature::OID_SHA256), Der::oid('2.16.840.1.101.3.4.2.9'), $der);
      $this->assertReason('unsupported_algorithm', static fn () => CmsReader::verify($sha1, 'contenu'));
   }

   public function testEveryReasonHasItsOwnText(): void {
      $source = (string) file_get_contents(dirname(__DIR__) . '/src/Seal/SealMessages.php');
      preg_match_all("/^\s+'([a-z0-9_]+)'/m", $source, $matches);
      $this->assertGreaterThan(20, count($matches[1]));
      $fallback = SealMessages::label('inconnu');
      foreach ($matches[1] as $reason) {
         $this->assertNotSame($fallback, SealMessages::label($reason), $reason);
      }
      $this->assertNotSame($fallback, SealMessages::label('redirect_refused'));
   }
}
