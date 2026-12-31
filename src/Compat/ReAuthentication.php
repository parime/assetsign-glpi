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

namespace GlpiPlugin\Assetsign\Compat;

use User;

/**
 * GLPI 12 demande de ressaisir le mot de passe avant d'ouvrir une fiche utilisateur ; en attendant, User::can()
 * répond non. GLPI 11 n'a pas cette méthode : rien ne change.
 */
final class ReAuthentication {
   /**
    * La personne connectée a-t-elle le droit de lire ce compte ? Mêmes règles que User::can() : droit du
    * profil, puis entités. Sert à afficher un nom ou un lien ; la fiche du compte garde sa propre demande.
    */
   public static function canReadUser(User $user, int $id): bool {
      if ($id <= 0) {
         return false;
      }

      return $user->can($id, READ)
         || (self::isNeeded(User::class) && User::canView() && $user->getFromDB($id) && $user->canViewItem());
   }

   /**
    * A-t-elle le droit de modifier ce compte ? Sert à proposer un bouton ; l'action passe ensuite par
    * askForUserUpdate().
    */
   public static function canUpdateUser(User $user, int $id): bool {
      if ($id <= 0) {
         return false;
      }

      return $user->can($id, UPDATE)
         || (self::isNeeded(User::class) && User::canUpdate() && $user->getFromDB($id) && $user->canUpdateItem());
   }

   /**
    * Avant de modifier un compte : GLPI 12 fait ressaisir le mot de passe si besoin, puis renvoie le même
    * formulaire. Sans effet sur GLPI 11, ou si le mot de passe vient d'être saisi.
    */
   public static function askForUserUpdate(): void {
      self::ask(User::class);
   }

   /** @param class-string $itemtype */
   private static function ask(string $itemtype): void {
      $method = [$itemtype, 'checkReAuthenticationOrRedirect'];
      if (is_callable($method)) {
         $method();
      }
   }

   /** @param class-string $itemtype */
   private static function isNeeded(string $itemtype): bool {
      $method = [$itemtype, 'isUserReauthenticationNeeded'];

      return is_callable($method) && $method() === true;
   }
}
