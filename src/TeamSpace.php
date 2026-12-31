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

use Document;
use User;
use UserEmail;

/**
 * Issue #569 : « Mon équipe », espace du responsable dans le libre-service (front/myteam.php).
 *
 * Une personne fait partie de l'équipe du compte connecté si, au moment de la requête :
 * - ce compte est son responsable DIRECT (glpi_users.users_id_supervisor), jamais elle-même ;
 * - son compte est actif : ni désactivé, ni supprimé, ni hors de ses dates de validité ;
 * - elle a une entité visible de la session (StaffEntity::visibleEntity()) ;
 * - la fonction est activée pour cette entité (réglage enable_team_space, désactivé par défaut).
 *
 * Aucun droit du plugin n'est demandé ni donné. member() est le seul point d'entrée : liste, fiche,
 * PDF, plan du bureau et déclaration de départ y passent à chaque requête. Le matériel et les documents d'une
 * entité que la session ne voit pas ne sont ni listés ni téléchargeables.
 */
final class TeamSpace
{
   /**
    * Personnes de l'équipe, par nom puis prénom.
    *
    * @return list<array{id: int, realname: string, firstname: string, login: string, registration_number: string, email: string, departure: string|null, has_office_plan: bool}>
    *         departure : null sans départ en cours, sinon sa date ('' si elle n'est pas connue) ;
    *         has_office_plan : son bureau est dessiné sur un plan que l'on peut lui montrer (office())
    */
   public static function members(int $managerId): array {
      $users = self::directReports($managerId);
      $offices = FloorPlanLocator::offices(array_map(static fn (User $user): int => (int) $user->fields['locations_id'], $users));
      $rows = [];
      foreach ($users as $user) {
         $rows[] = self::identity($user) + ['has_office_plan' => isset($offices[(int) $user->fields['locations_id']])];
      }

      return $rows;
   }

   /** La personne, seulement si elle fait partie de l'équipe de $managerId ; null sinon. */
   public static function member(int $managerId, int $usersId): ?User {
      return $usersId > 0 ? (self::directReports($managerId, $usersId)[0] ?? null) : null;
   }

   /**
    * Issue #668 : bureau d'une personne de l'équipe (lieu de sa fiche) sur le plan des locaux. Le responsable
    * n'a en général aucun droit sur les lieux de GLPI : il ne reçoit que l'image, ce contour et son nom,
    * jamais le matériel ni les autres lieux. Null si la personne n'est pas de l'équipe, comme sans contour.
    *
    * @return array{plan: FloorPlan, name: string, plan_name: string, points: string, label: array{float, float}}|null
    */
   public static function office(int $managerId, int $usersId): ?array {
      $locationsId = (int) (self::member($managerId, $usersId)?->fields['locations_id'] ?? 0);

      return FloorPlanLocator::offices([$locationsId])[$locationsId] ?? null;
   }

   /**
    * @return array{id: int, realname: string, firstname: string, login: string, registration_number: string, email: string, departure: string|null}
    */
   public static function identity(User $user): array {
      $departure = Departure::findOpenFor($user->getID());

      return [
         'id'                  => $user->getID(),
         'realname'            => (string) $user->fields['realname'],
         'firstname'           => (string) $user->fields['firstname'],
         'login'               => (string) $user->fields['name'],
         'registration_number' => (string) $user->fields['registration_number'],
         'email'               => (string) UserEmail::getDefaultForUser($user->getID()),
         'departure'           => $departure !== null ? (string) $departure->fields['date_departure'] : null,
      ];
   }

   /**
    * Matériel actuel d'une personne de l'équipe.
    *
    * @return list<array{type_label: string, name: string, model: string, serial: string, otherserial: string}>
    */
   public static function equipment(User $member): array {
      return array_map(static fn (array $row): array => Badge::maskUnlessReadable([
         'type_label'  => $row['type_label'],
         'name'        => $row['name'],
         'model'       => $row['model'],
         'serial'      => $row['serial'],
         'otherserial' => $row['otherserial'],
      ], $row['itemtype'], $row['items_id']), MyEquipment::forUser($member->getID(), true));
   }

   /**
    * Documents signés d'une personne de l'équipe, sans les comptes rendus d'intervention : ils
    * racontent un ticket que le responsable n'a pas le droit de lire.
    *
    * @return list<array{kind: string, id: int, label: string, detail: string, date: string, on_paper: bool}>
    */
   public static function documents(User $member): array {
      return SignedDocuments::forUser($member->getID(), true, false);
   }

   /**
    * Document à télécharger : la personne est de l'équipe et le document est dans sa liste. Null
    * dans tous les autres cas, sans distinguer « interdit » de « inexistant ».
    */
   public static function document(int $managerId, int $usersId, string $kind, int $id): ?Document {
      $member = self::member($managerId, $usersId);
      if ($member === null) {
         return null;
      }
      foreach (self::documents($member) as $row) {
         if ($row['kind'] === $kind && $row['id'] === $id) {
            return SignedDocuments::documentOwnedBy($kind, $id, $usersId);
         }
      }

      return null;
   }

   /**
    * Déclare le départ d'une personne de l'équipe : dossier de départ habituel (Departure), que le
    * service informatique suit et peut annuler. Le compte et les affectations ne changent pas.
    *
    * @throws \Glpi\Exception\Http\NotFoundHttpException la personne n'est pas de l'équipe
    * @throws \RuntimeException message à afficher au responsable
    */
   public static function declareDeparture(int $managerId, int $usersId, string $date): Departure {
      if (self::member($managerId, $usersId) === null) {
         throw new \Glpi\Exception\Http\NotFoundHttpException();
      }
      if (!DepartureLogic::isDeclaredDateValid($date, time())) {
         throw new \RuntimeException(__('Indiquez une date de départ valide.', 'assetsign'));
      }
      if (Departure::findOpenFor($usersId) !== null) {
         throw new \RuntimeException(__('Un départ est déjà en cours pour cette personne.', 'assetsign'));
      }
      $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $departure = Departure::prepareFor($usersId, DepartureLogic::TRIGGER_SUPERVISOR, $managerId, $date);
      // Messages techniques des PDF et du ticket, sans intérêt pour le responsable.
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
      if ($departure === null) {
         throw new \RuntimeException(__('Aucun matériel suivi n\'est à restituer pour cette personne : le départ n\'a pas été enregistré. Prévenez directement le service informatique.', 'assetsign'));
      }

      return $departure;
   }

   /**
    * @return list<User>
    */
   private static function directReports(int $managerId, ?int $onlyUsersId = null): array {
      global $DB;

      if ($managerId <= 0) {
         return [];
      }
      $now = date('Y-m-d H:i:s');
      $where = [
         'users_id_supervisor' => $managerId,
         'is_active'           => 1,
         'is_deleted'          => 0,
         ['NOT' => ['id' => $managerId]],
         ['OR' => [['begin_date' => null], ['begin_date' => ['<', $now]]]],
         ['OR' => [['end_date' => null], ['end_date' => ['>', $now]]]],
      ];
      if ($onlyUsersId !== null) {
         $where['id'] = $onlyUsersId;
      }
      $users = [];
      foreach ($DB->request(['FROM' => User::getTable(), 'WHERE' => $where, 'ORDER' => ['realname', 'firstname', 'name']]) as $row) {
         $user = new User();
         if ($user->getFromDB((int) $row['id']) && self::isOpenFor($user)) {
            $users[] = $user;
         }
      }

      return $users;
   }

   /** La personne a une entité visible de la session, et la fonction y est activée. */
   private static function isOpenFor(User $user): bool {
      $entitiesId = StaffEntity::visibleEntity($user);

      return $entitiesId !== null && !empty(Config::getForEntity($entitiesId)->fields['enable_team_space']);
   }
}
