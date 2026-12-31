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

namespace GlpiPlugin\Assetsign\Image;

use Document;

/**
 * Image reçue d'une personne (photo d'état des lieux, plan d'un lieu) : contrôlée sur son contenu réel,
 * décodée puis réencodée. Le fichier reçu n'est jamais stocké tel quel : métadonnées (position GPS comprise)
 * et contenu caché après l'image disparaissent.
 *
 * Le SVG n'est pas accepté : c'est un document qui peut contenir du script, pas une image.
 */
final class SafeImage
{
   /** Raisons d'un refus (code de SafeImageException). */
   public const READ    = 1;
   public const EMPTY   = 2;
   public const SIZE    = 3;
   public const TYPE    = 4;
   public const CONTENT = 5;
   public const PIXELS  = 6;
   public const WRITE   = 7;

   /** Image WebP sur un serveur dont PHP ne sait pas la lire (image Docker officielle de GLPI). */
   public const NO_WEBP = 8;

   public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

   /**
    * Contrôle et décode le fichier, réduit au plus à $maxSide pixels de côté, sur fond blanc.
    *
    * @param int $maxPixels au-delà, le décodage demanderait trop de mémoire (image « bombe »)
    *
    * @throws SafeImageException
    */
   public static function decode(string $path, int $maxBytes, int $maxPixels, int $maxSide): \GdImage {
      if (!is_file($path) || !is_readable($path)) {
         throw self::refusal(self::READ);
      }
      $size = (int) filesize($path);
      if ($size <= 0) {
         throw self::refusal(self::EMPTY);
      }
      if ($size > $maxBytes) {
         throw self::refusal(self::SIZE);
      }
      $mime = self::mimeOf($path);
      if (!in_array($mime, self::MIME_TYPES, true)) {
         throw self::refusal(self::TYPE);
      }
      if ($mime === 'image/webp' && !self::readsWebp()) {
         throw self::refusal(self::NO_WEBP);
      }
      $info = @getimagesize($path);
      if ($info === false || $info['mime'] !== $mime || (int) $info[0] <= 0 || (int) $info[1] <= 0) {
         throw self::refusal(self::CONTENT);
      }
      if ((int) $info[0] * (int) $info[1] > $maxPixels) {
         throw self::refusal(self::PIXELS);
      }
      $image = @imagecreatefromstring((string) file_get_contents($path));
      if (!$image instanceof \GdImage) {
         throw self::refusal(self::CONTENT);
      }
      if ($mime === 'image/jpeg') {
         $image = self::applyExifOrientation($image, $path);
      }

      return self::flatten(self::downscale($image, $maxSide));
   }

   private static function refusal(int $reason): \GlpiPlugin\Assetsign\Image\SafeImageException {
      return new \GlpiPlugin\Assetsign\Image\SafeImageException('Image refused (' . $reason . ').', $reason);
   }

   public static function noWebpMessage(): string {
      return __('Ce serveur ne sait pas lire le format WebP : utilisez un fichier PNG ou JPEG.', 'assetsign');
   }

   public static function readsWebp(): bool {
      return function_exists('imagecreatefromwebp');
   }

   /** @return list<string> types que ce serveur sait lire */
   public static function readableTypes(): array {
      return self::readsWebp() ? self::MIME_TYPES : ['image/jpeg', 'image/png'];
   }

   public static function mimeOf(string $path): string {
      return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
   }

   /** @throws SafeImageException */
   public static function toJpeg(\GdImage $image, int $quality): string {
      ob_start();
      $written = imagejpeg($image, null, $quality);

      return self::output($written, (string) ob_get_clean());
   }

   /** @throws SafeImageException */
   public static function toPng(\GdImage $image): string {
      ob_start();
      $written = imagepng($image);

      return self::output($written, (string) ob_get_clean());
   }

   private static function output(bool $written, string $binary): string {
      if (!$written || $binary === '') {
         throw self::refusal(self::WRITE);
      }

      return $binary;
   }

   /** Remet droite une photo prise téléphone tourné (l'orientation EXIF disparaît au réencodage). */
   private static function applyExifOrientation(\GdImage $image, string $path): \GdImage {
      if (!function_exists('exif_read_data')) {
         return $image;
      }
      $exif = @exif_read_data($path);
      $angle = match ((int) (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1)) {
         3       => 180,
         6       => 270,
         8       => 90,
         default => 0,
      };
      if ($angle === 0) {
         return $image;
      }
      $rotated = imagerotate($image, $angle, 0);

      return $rotated instanceof \GdImage ? $rotated : $image;
   }

   private static function downscale(\GdImage $image, int $maxSide): \GdImage {
      $width = imagesx($image);
      $height = imagesy($image);
      if (max($width, $height) <= $maxSide) {
         return $image;
      }
      $scaled = $width >= $height
         ? imagescale($image, $maxSide, (int) max(1, round($height * $maxSide / $width)))
         : imagescale($image, (int) max(1, round($width * $maxSide / $height)), $maxSide);

      return $scaled instanceof \GdImage ? $scaled : $image;
   }

   /** Fond blanc sous la transparence éventuelle (PNG, WebP) : le JPEG n'en a pas. */
   private static function flatten(\GdImage $image): \GdImage {
      $width = imagesx($image);
      $height = imagesy($image);
      $canvas = imagecreatetruecolor($width, $height);
      if (!$canvas instanceof \GdImage) {
         throw self::refusal(self::WRITE);
      }
      imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
      imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);

      return $canvas;
   }

   /**
    * Enregistre l'image comme Document GLPI et vérifie le fichier écrit.
    *
    * @param array<string, mixed> $fields nom, entité et récursivité du Document
    *
    * @throws SafeImageException
    */
   public static function store(string $binary, string $extension, array $fields): Document {
      $hash = hash('sha256', $binary);
      $tmpName = 'assetsign_image_' . bin2hex(random_bytes(16)) . '.' . $extension;
      if (file_put_contents(GLPI_TMP_DIR . '/' . $tmpName, $binary) === false) {
         throw self::refusal(self::WRITE);
      }
      // Messages techniques du cœur (« Document copié avec succès ») : seul le message de l'action s'affiche.
      $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $document = new Document();
      $id = (int) $document->add($fields + [
         'comment'       => 'SHA-256 : ' . $hash,
         '_filename'     => [$tmpName],
         '_tag_filename' => [$tmpName],
      ]);
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messages;
      if ($id <= 0 || !$document->getFromDB($id)) {
         throw self::refusal(self::WRITE);
      }
      $stored = GLPI_DOC_DIR . '/' . $document->fields['filepath'];
      if (!is_file($stored) || hash_file('sha256', $stored) !== $hash) {
         self::deleteDocument($id);
         throw self::refusal(self::WRITE);
      }

      return $document;
   }

   public static function deleteDocument(int $id): void {
      $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $document = new Document();
      if ($id > 0 && $document->getFromDB($id)) {
         $document->delete(['id' => $id], true);
      }
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messages;
   }

   /** Chemin du fichier d'un Document, null si le Document ou son fichier n'existe plus. */
   public static function pathOf(int $documentId): ?string {
      $document = new Document();
      if ($documentId <= 0 || !$document->getFromDB($documentId)) {
         return null;
      }
      $path = GLPI_DOC_DIR . '/' . $document->fields['filepath'];

      return is_file($path) ? $path : null;
   }
}
