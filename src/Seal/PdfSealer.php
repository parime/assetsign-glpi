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

namespace GlpiPlugin\Assetsign\Seal;

/**
 * Issue #375 : scelle un PDF produit par Dompdf, en dernière écriture, par une mise à jour
 * incrémentale (ISO 32000-1, article 7.5.6) : les octets du PDF d'origine ne changent pas, le
 * scellement s'ajoute à la fin et couvre tout le fichier.
 *
 * Dompdf sait signer (Cpdf::addSignature()), mais au format adbe.pkcs7.detached : heure dans le CMS,
 * pas d'attribut signing-certificate-v2, pas d'horodatage. Ce n'est pas du PAdES (ETSI EN 319 142-1,
 * article 6.3, exigences h, k et l) : il n'est donc pas utilisé.
 *
 * Le dictionnaire de signature porte aussi la règle DocMDP P=1 (ISO 32000-1, article 12.8.2.2) :
 * aucune modification permise après le scellement.
 *
 * Seuls les PDF à table de références classique, comme ceux de Dompdf, sont acceptés.
 */
final class PdfSealer
{
   public const FIELD_NAME = 'AssetSignSeal';
   private const RANGE_WIDTH = 10;
   private const TIMESTAMP_ROOM = 20480;

   /** @var array<int, int> position de chaque objet */
   private array $offsets = [];
   private int $size = 0;
   private int $previousXref = 0;
   private string $trailer = '';

   /**
    * @param (\Closure(int, string): string)|null $stringCipher chiffrement des textes d'un PDF protégé
    *        (numéro de l'objet, texte), null si le PDF n'est pas chiffré
    */
   public function __construct(private readonly string $pdf, private readonly ?\Closure $stringCipher = null) {
      $this->readStructure();
   }

   /**
    * @param (\Closure(string): ?string)|null $timestamp reçoit l'empreinte SHA-256 de la signature et
    *        renvoie un jeton RFC 3161, ou null si l'horodatage a échoué
    * @return array{pdf: string, timestamped: bool}
    */
   public function seal(SealCertificate $certificate, ?\Closure $timestamp = null, ?int $now = null): array {
      $room = 4096 + array_sum(array_map('strlen', $certificate->allDer())) + ($timestamp !== null ? self::TIMESTAMP_ROOM : 0);
      $name = SealCertificate::describe($certificate->certificatePem)['subject'];
      $document = $this->append($room, $name, $now ?? time());

      $position = strrpos($document, '/Contents <' . str_repeat('0', 64));
      if ($position === false) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }
      $start = $position + strlen('/Contents ');
      $end = $start + 2 * $room + 2;
      $range = [$start, $end, strlen($document) - $end];
      foreach ($range as $value) {
         $document = $this->fillRange($document, $value);
      }

      $digest = hash('sha256', substr($document, 0, $start) . substr($document, $end), true);
      $signature = CadesSignature::sign($digest, $certificate);
      $token = $timestamp !== null ? $timestamp(hash('sha256', $signature->value, true)) : null;
      $cms = $signature->toDer($token);
      if (strlen($cms) > $room && $token !== null) {
         $token = null;
         $cms = $signature->toDer();
      }
      if (strlen($cms) > $room) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('signature_too_large');
      }

      return [
         'pdf'         => substr_replace($document, bin2hex($cms), $start + 1, 2 * strlen($cms)),
         'timestamped' => $token !== null,
      ];
   }

   /** Remplace la première valeur encore vide de ByteRange, à largeur constante. */
   private function fillRange(string $document, int $value): string {
      $placeholder = str_repeat('*', self::RANGE_WIDTH);
      $position = strpos($document, $placeholder, strlen($this->pdf));
      if ($position === false) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }

      return substr_replace($document, str_pad((string) $value, self::RANGE_WIDTH), $position, self::RANGE_WIDTH);
   }

   private function readStructure(): void {
      if (!str_starts_with($this->pdf, '%PDF-')
         || preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', substr($this->pdf, -64), $match) !== 1
      ) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }
      $this->previousXref = (int) $match[1];
      $table = substr($this->pdf, $this->previousXref);
      if (preg_match('/^\s*xref\s+0 (\d+)\s+((?:\d{10} \d{5} [nf]\s+)++)trailer\s*<<(.*)>>\s*startxref/s', $table, $match) !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }
      $this->size = (int) $match[1];
      foreach (str_split($match[2], 20) as $number => $entry) {
         $this->offsets[$number] = (int) substr($entry, 0, 10);
      }
      // Déjà mis à jour, déjà signé ou avec un formulaire : jamais le cas d'un PDF tout juste produit.
      if (str_contains($match[3], '/Prev') || preg_match('/\/ByteRange\s*\[/', $this->pdf) === 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }
      $this->trailer = trim((string) preg_replace('/\/Size\s+\d+/', '', $match[3]));
      if (str_contains($this->trailer, '/Encrypt') !== ($this->stringCipher !== null)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_encrypted');
      }
   }

   /** Dictionnaire d'un objet sans flux, sans « obj » ni « endobj ». */
   private function dictionary(int $number): string {
      $offset = $this->offsets[$number] ?? 0;
      $end = $offset > 0 ? strpos($this->pdf, 'endobj', $offset) : false;
      if ($end === false
         || preg_match('/^\s*' . $number . ' 0 obj\s*(<<.*>>)\s*$/s', substr($this->pdf, $offset, $end - $offset), $match) !== 1
      ) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }

      return $match[1];
   }

   private static function reference(string $dictionary, string $pattern): int {
      if (preg_match('/' . $pattern . '\s*(\d+) 0 R/', $dictionary, $match) !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }

      return (int) $match[1];
   }

   private function append(int $room, string $name, int $now): string {
      $catalogId = self::reference($this->trailer, '\/Root');
      $catalog = $this->dictionary($catalogId);
      if (str_contains($catalog, '/AcroForm') || str_contains($catalog, '/Perms')) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }
      $pageId = self::reference($this->dictionary(self::reference($catalog, '\/Pages')), '\/Kids\s*\[');
      $page = $this->dictionary($pageId);

      $signatureId = $this->size;
      $fieldId = $this->size + 1;
      $placeholder = str_repeat('*', self::RANGE_WIDTH);
      $objects = [
         $catalogId   => self::extend($catalog, '/AcroForm << /Fields [' . $fieldId . ' 0 R] /SigFlags 3 >>'
            . "\n/Perms << /DocMDP " . $signatureId . ' 0 R >>'),
         $pageId      => self::addAnnotation($page, $fieldId),
         $signatureId => "<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /ETSI.CAdES.detached\n"
            . '/ByteRange [0 ' . $placeholder . ' ' . $placeholder . ' ' . $placeholder . "]\n"
            . '/Contents <' . str_repeat('0', 2 * $room) . ">\n"
            . '/M ' . $this->text($signatureId, 'D:' . gmdate('YmdHis', $now) . "+00'00'") . "\n"
            . '/Name ' . $this->text($signatureId, self::toPdfText($name)) . "\n"
            . '/Reference [<< /Type /SigRef /TransformMethod /DocMDP'
            . " /TransformParams << /Type /TransformParams /P 1 /V /1.2 >> >>]\n>>",
         // Champ invisible (rectangle vide), imprimable et verrouillé.
         $fieldId     => '<< /Type /Annot /Subtype /Widget /FT /Sig /Rect [0 0 0 0] /F 132 /T '
            . $this->text($fieldId, self::FIELD_NAME) . ' /V ' . $signatureId . ' 0 R /P ' . $pageId . ' 0 R >>',
      ];
      ksort($objects);

      $document = rtrim($this->pdf, "\r\n") . "\n";
      $xref = '';
      foreach ($objects as $number => $content) {
         $xref .= sprintf("%d 1\n%010d 00000 n \n", $number, strlen($document));
         $document .= $number . " 0 obj\n" . $content . "\nendobj\n";
      }
      $start = strlen($document);

      return $document . "xref\n" . $xref . "trailer\n<< /Size " . ($this->size + 2) . "\n" . $this->trailer
         . "\n/Prev " . $this->previousXref . " >>\nstartxref\n" . $start . "\n%%EOF\n";
   }

   private static function extend(string $dictionary, string $entries): string {
      return substr($dictionary, 0, -2) . "\n" . $entries . ' >>';
   }

   private static function addAnnotation(string $page, int $fieldId): string {
      if (!str_contains($page, '/Annots')) {
         return self::extend($page, '/Annots [' . $fieldId . ' 0 R]');
      }
      $count = 0;
      $extended = (string) preg_replace('/(\/Annots\s*\[[^\]]*)\]/', '${1} ' . $fieldId . ' 0 R]', $page, 1, $count);
      if ($count !== 1) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('pdf_unsupported');
      }

      return $extended;
   }

   /** Texte PDF en hexadécimal : aucun caractère à protéger, chiffré ou non. */
   private function text(int $objectId, string $text): string {
      return '<' . bin2hex($this->stringCipher !== null ? ($this->stringCipher)($objectId, $text) : $text) . '>';
   }

   private static function toPdfText(string $text): string {
      return preg_match('/^[\x20-\x7E]*$/', $text) === 1
         ? $text
         : "\xFE\xFF" . mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
   }
}
