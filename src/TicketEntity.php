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

use Entity;
use Toolbox;
use User;

/**
 * Issue #456 : entité des tickets créés par le plugin et personnes que GLPI n'y ajoutera pas.
 *
 * Un seul réglage (Configuration, onglet Général, colonne report_ticket_entity) pour tous les
 * tickets du plugin : signalement depuis « Mon matériel », arrivée, départ, élément non rendu,
 * prêt en retard, écart d'attestation, charte non signée. Par défaut, chaque ticket reste dans
 * son entité d'origine (entité active du déclarant pour « Mon matériel », entité du dossier pour
 * les autres) ; si l'administrateur a choisi une entité, tous y sont créés.
 *
 * GLPI n'ajoute un acteur (demandeur, observateur, technicien) que s'il a un profil sur l'entité
 * du ticket (CommonITILObject::updateActors()). Le plugin ne contourne pas cette règle et ne
 * donne aucun droit : le nom des personnes écartées est écrit dans la description.
 */
final class TicketEntity
{
   /** Personne qui déclare ou demande (« Déclaré par … »). */
   public const ROLE_REQUESTER  = 'requester';
   /** Personne concernée, ajoutée en observateur (bénéficiaire, détenteur). */
   public const ROLE_CONCERNED  = 'concerned';
   /** Technicien du dossier, ajouté en observateur ou en technicien attribué. */
   public const ROLE_TECHNICIAN = 'technician';

   /**
    * Entité du ticket : celle choisie dans la configuration qui s'applique à l'entité d'origine,
    * sinon l'entité d'origine. Une entité supprimée depuis ramène à l'entité d'origine (signalé
    * dans le journal).
    */
   public static function resolve(int $sourceEntity): int {
      $target = (int) (Config::getForEntity($sourceEntity)->fields['report_ticket_entity'] ?? Config::REPORT_TICKET_ENTITY_ACTIVE);
      if ($target < 0) {
         return $sourceEntity;
      }
      if (Entity::getById($target) === false) {
         Toolbox::logInFile('assetsign', sprintf("Entite des tickets du plugin #%d introuvable : entite d'origine #%d utilisee\n", $target, $sourceEntity), true);
         return $sourceEntity;
      }
      return $target;
   }

   /**
    * Phrases à ajouter à la description pour chaque personne que GLPI n'ajoutera pas au ticket,
    * faute de profil sur son entité.
    *
    * @param array<string, int> $actors rôle (ROLE_*) => id de l'utilisateur (0 : aucun) ; un même
    *                                  rôle pour plusieurs personnes : appeler une fois par personne
    * @return list<string>
    */
   public static function missingActorNotes(int $entitiesId, array $actors): array {
      $notes = [];
      foreach ($actors as $role => $usersId) {
         if ($usersId <= 0 || User::isValidUserForEntity($usersId, $entitiesId)) {
            continue;
         }
         $name = (string) getUserName($usersId);
         $notes[] = match ($role) {
            self::ROLE_CONCERNED  => sprintf(__('Personne concernée : %s.', 'assetsign'), $name),
            self::ROLE_TECHNICIAN => sprintf(__('Technicien : %s.', 'assetsign'), $name),
            default               => sprintf(__('Déclaré par %s.', 'assetsign'), $name),
         };
      }
      return $notes;
   }

   /**
    * Même chose, en paragraphes prêts pour TwigBlocks::content().
    *
    * @param array<string, int> $actors
    * @return list<array<string, mixed>>
    */
   public static function missingActorBlocks(int $entitiesId, array $actors): array {
      return array_map(static fn (string $note): array => TwigBlocks::p($note), self::missingActorNotes($entitiesId, $actors));
   }
}
