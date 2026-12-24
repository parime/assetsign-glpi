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

use Session;
use User;

/**
 * Issue #522 : entité du dossier d'arrivée ou de départ d'une personne.
 *
 * L'entité par défaut d'un compte (glpi_users.entities_id) reste souvent la racine : import LDAP
 * sans règle d'entité, compte créé à la main. La personne est pourtant habilitée dans une entité
 * fille, celle du technicien qui gère son arrivée ou son départ. Exiger l'accès à l'entité par
 * défaut refusait l'action à tout profil limité à cette entité fille, alors que GLPI lui laisse
 * lire la fiche de la personne (User::canViewItem() : entités de ses habilitations).
 *
 * Le contrôle reste celui de GLPI : droit de lecture des utilisateurs et une entité commune. Le
 * dossier est créé dans une entité de la personne que le technicien voit, jamais au-delà.
 */
final class StaffEntity
{
   /**
    * Entité du dossier créé pendant une session : l'entité par défaut de la personne si le
    * technicien y a accès (ou hors session : tâche planifiée, synchronisation d'annuaire), sinon
    * une entité de ses habilitations visible du technicien, à défaut l'entité par défaut.
    */
   public static function forRecord(User $user): int {
       $default = (int) ($user->fields['entities_id'] ?? 0);
      if (!self::hasEntityScope()) {
          return $default;
      }

       return self::visibleEntity($user) ?? $default;
   }

    /**
     * Entité de la personne visible du technicien connecté, null si aucune.
     *
     * Ordre : son entité par défaut ; une entité où elle a un profil ; l'entité active du
     * technicien si elle en hérite (profil récursif) ; une autre entité héritée.
     */
   public static function visibleEntity(User $user): ?int {
       $default = (int) ($user->fields['entities_id'] ?? 0);
      if (Session::haveAccessToEntity($default)) {
          return $default;
      }
       $direct = array_map('intval', \Profile_User::getUserEntities($user->getID(), false));
       sort($direct);
      foreach ($direct as $entityId) {
         if (Session::haveAccessToEntity($entityId)) {
             return $entityId;
         }
      }
       $inherited = array_map('intval', \Profile_User::getUserEntities($user->getID(), true));
       $active = (int) Session::getActiveEntity();
      if (in_array($active, $inherited, true) && Session::haveAccessToEntity($active)) {
          return $active;
      }
       sort($inherited);
      foreach ($inherited as $entityId) {
         if (Session::haveAccessToEntity($entityId)) {
             return $entityId;
         }
      }

       return null;
   }

    /**
     * Contrôle des actions « Préparer l'arrivée » et « Préparer le départ » : null si le
     * technicien peut agir, sinon le message à afficher (il nomme le droit GLPI en cause).
     */
   public static function denialReason(User $user): ?string {
      if (!User::canView()) {
          return __('Votre profil n\'a pas le droit GLPI « Utilisateurs : Lire » (Administration > Profils > onglet Administration) : il est nécessaire pour préparer une arrivée ou un départ.', 'assetsign');
      }
      if (!$user->canViewItem() || self::visibleEntity($user) === null) {
          return __('Cette personne n\'a de profil dans aucune entité de votre périmètre : demandez à un administrateur de l\'habiliter dans votre entité, ou de vous donner accès à la sienne.', 'assetsign');
      }

       return null;
   }

   private static function hasEntityScope(): bool {
       return !Session::isCron() && isset($_SESSION['glpiactiveentities']) && Session::getLoginUserID() !== false;
   }
}
