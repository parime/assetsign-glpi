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

namespace GlpiPlugin\Assetsign\Security;

use CommonDBTM;
use GlpiPlugin\Assetsign\Config;

/**
 * Issue #438 (Sonar phpsecurity:S6173, injection par reflexion) : liste blanche explicite des
 * types de materiel qu'un formulaire a le droit de faire instancier.
 *
 * Un itemtype recu d'un formulaire ne doit jamais atteindre `new $itemtype()`,
 * `$itemtype::methode()` ni `getItemForItemtype()` sans passer par assertAllowed() : la liste
 * est celle des materiels geres par le plugin (Config::getAllManageableItemtypes(), materiel
 * natif par defaut et actifs personnalises actifs), et non plus toute la famille CommonDBTM.
 *
 * assertAllowed() renvoie l'element de la liste blanche, jamais la valeur recue : la chaine
 * instanciee ensuite provient toujours du code, pas de la requete.
 */
final class AssetTypes
{
    /**
     * @return list<string>
     */
   public static function getAllowed(): array {
       return array_values(Config::getAllManageableItemtypes());
   }

   public static function isAllowed(string $itemtype): bool {
       return self::find($itemtype) !== null;
   }

    /**
     * @return class-string<CommonDBTM> Le nom de classe tel qu'il figure dans la liste blanche.
     * @throws \InvalidArgumentException si l'itemtype n'est pas un materiel gere par le plugin.
     */
   public static function assertAllowed(string $itemtype): string {
       $allowed = self::find($itemtype);
      if ($allowed === null) {
          throw new \InvalidArgumentException(__('Type de matériel invalide.', 'assetsign'));
      }
       return $allowed;
   }

    /**
     * @return class-string<CommonDBTM>|null
     */
   private static function find(string $itemtype): ?string {
      foreach (self::getAllowed() as $candidate) {
         if ($candidate === $itemtype && is_subclass_of($candidate, CommonDBTM::class)) {
             return $candidate;
         }
      }
       return null;
   }
}
