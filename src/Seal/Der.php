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
 * Issue #375 : lecture et écriture du codage DER (Recommandation UIT-T X.690), réduites à ce que
 * demandent une signature CMS (RFC 5652) et un jeton d'horodatage (RFC 3161). Aucune opération
 * cryptographique ici : elles restent toutes à l'extension OpenSSL de PHP.
 */
final class Der
{
   public const INTEGER          = 0x02;
   public const OCTET_STRING     = 0x04;
   public const OID              = 0x06;
   public const GENERALIZED_TIME = 0x18;
   public const SEQUENCE         = 0x30;
   public const SET              = 0x31;
   public const CONTEXT_0        = 0xA0;
   public const CONTEXT_1        = 0xA1;

   /**
    * @param int $tag octet d'identification
    * @param string $content octets de contenu
    * @param string $raw élément complet (identification, longueur et contenu)
    */
   private function __construct(
      public readonly int $tag,
      public readonly string $content,
      public readonly string $raw,
   ) {
   }

   public static function encode(int $tag, string $content): string {
      $length = strlen($content);
      if ($length < 0x80) {
         return chr($tag) . chr($length) . $content;
      }
      $bytes = ltrim(pack('N', $length), "\0");

      return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
   }

   public static function sequence(string ...$items): string {
      return self::encode(self::SEQUENCE, implode('', $items));
   }

   /** SET OF : le DER impose l'ordre croissant des éléments codés (X.690, 11.6). */
   public static function setOf(string ...$items): string {
      return self::encode(self::SET, self::sorted($items));
   }

   /** @param array<string> $items */
   public static function sorted(array $items): string {
      sort($items, SORT_STRING);

      return implode('', $items);
   }

   public static function octets(string $bytes): string {
      return self::encode(self::OCTET_STRING, $bytes);
   }

   /** Entier positif donné par ses octets, poids fort en tête. */
   public static function integer(string $bytes): string {
      $bytes = ltrim($bytes, "\0");
      if ($bytes === '' || ord($bytes[0]) >= 0x80) {
         $bytes = "\0" . $bytes;
      }

      return self::encode(self::INTEGER, $bytes);
   }

   public static function null(): string {
      return "\x05\x00";
   }

   public static function true(): string {
      return "\x01\x01\xFF";
   }

   public static function oid(string $dotted): string {
      $parts = array_map('intval', explode('.', $dotted));
      $content = chr($parts[0] * 40 + $parts[1]);
      foreach (array_slice($parts, 2) as $part) {
         $encoded = chr($part & 0x7F);
         while (($part >>= 7) > 0) {
            $encoded = chr(0x80 | ($part & 0x7F)) . $encoded;
         }
         $content .= $encoded;
      }

      return self::encode(self::OID, $content);
   }

   /** Lit l'élément placé à $offset, qui avance jusqu'au suivant. */
   public static function read(string $data, int &$offset = 0): self {
      $start = $offset;
      $total = strlen($data);
      if ($start + 2 > $total) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_asn1');
      }
      $tag = ord($data[$start]);
      $length = ord($data[$start + 1]);
      $position = $start + 2;
      if ($length >= 0x80) {
         $size = $length & 0x7F;
         // Longueur indéfinie (0x80) interdite en DER ; plus de quatre octets : jamais ici.
         if ($size < 1 || $size > 4 || $position + $size > $total) {
            throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_asn1');
         }
         $length = (int) hexdec(bin2hex(substr($data, $position, $size)));
         $position += $size;
      }
      // Identification sur plusieurs octets : jamais utilisée par les structures lues ici.
      if (($tag & 0x1F) === 0x1F || $length > $total - $position) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_asn1');
      }
      $offset = $position + $length;

      return new self($tag, substr($data, $position, $length), substr($data, $start, $offset - $start));
   }

   /** Lit un élément unique, sans rien derrière. */
   public static function parse(string $data): self {
      $offset = 0;
      $node = self::read($data, $offset);
      if ($offset !== strlen($data)) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_asn1');
      }

      return $node;
   }

   /** @return list<self> */
   public function children(): array {
      $children = [];
      $offset = 0;
      while ($offset < strlen($this->content)) {
         $children[] = self::read($this->content, $offset);
      }

      return $children;
   }

   /** Élément fils obligatoire, du type attendu. */
   public function child(int $index, int $tag): self {
      $child = $this->children()[$index] ?? null;
      if ($child === null) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_asn1');
      }

      return $child->expect($tag);
   }

   public function expect(int $tag): self {
      if ($this->tag !== $tag) {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_asn1');
      }

      return $this;
   }

   public function toOid(): string {
      $bytes = $this->expect(self::OID)->content;
      if ($bytes === '') {
         throw new \GlpiPlugin\Assetsign\Seal\SealException('invalid_asn1');
      }
      $numbers = [];
      $value = 0;
      foreach (str_split($bytes) as $byte) {
         $value = ($value << 7) | (ord($byte) & 0x7F);
         if (ord($byte) < 0x80) {
            $numbers[] = $value;
            $value = 0;
         }
      }
      $root = min(2, intdiv($numbers[0] ?? 0, 40));

      return implode('.', [$root, ($numbers[0] ?? 0) - 40 * $root, ...array_slice($numbers, 1)]);
   }
}
