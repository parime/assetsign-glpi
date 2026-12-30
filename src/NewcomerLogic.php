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

namespace GlpiPlugin\Assetsign;

/**
 * Issue #513 : rapprochement entre le nom saisi pour un arrivant et les comptes GLPI. Fonctions
 * pures, sans base ni session. Le resultat ne sert qu'a proposer des comptes a une personne, qui
 * confirme : il ne rattache jamais rien.
 */
final class NewcomerLogic {

   /** Memes nom et prenom. */
   public const MATCH_FULL = 3;
   /** Meme nom de famille, prenom different ou absent. */
   public const MATCH_NAME = 2;
   /** Nom et prenom proches (faute de frappe). */
   public const MATCH_CLOSE = 1;
   public const MATCH_NONE = 0;

   private const MAX_TYPOS = 2;

   /**
    * Mots d'un nom, sans accent, casse ni ponctuation, tries : l'ordre « nom prenom » ou « prenom
    * nom » ne compte pas.
    *
    * @return list<string>
    */
   public static function words(string $name): array {
      $plain = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $name);
      $words = preg_split('/[^a-z0-9]+/', (string) $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [];
      sort($words);

      return $words;
   }

   public static function match(string $typed, string $firstname, string $realname): int {
      $wanted = self::words($typed);
      $account = self::words($firstname . ' ' . $realname);
      if ($wanted === [] || $account === []) {
         return self::MATCH_NONE;
      }
      if ($wanted === $account) {
         return self::MATCH_FULL;
      }
      $family = self::words($realname);
      if ($family !== [] && array_diff($family, $wanted) === []) {
         return self::MATCH_NAME;
      }
      $left = implode(' ', $wanted);
      $right = implode(' ', $account);
      // Une faute de frappe, pas un autre nom court : deux lettres au plus, sur un nom assez long.
      if (min(strlen($left), strlen($right)) >= 6 && levenshtein(substr($left, 0, 255), substr($right, 0, 255)) <= self::MAX_TYPOS) {
         return self::MATCH_CLOSE;
      }

      return self::MATCH_NONE;
   }

   /** Jours entiers depuis la creation de la fiche. */
   public static function ageInDays(?string $dateCreation, int $now): int {
      $since = $dateCreation === null || $dateCreation === '' ? false : strtotime($dateCreation);

      return $since === false ? 0 : max(0, intdiv($now - $since, 86400));
   }
}
