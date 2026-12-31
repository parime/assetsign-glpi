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

use CommonGLPI;
use Glpi\Exception\Http\AccessDeniedHttpException;
use ProfileRight;
use Session;
use Ticket;

/**
 * Issue #645 : onglets du plugin sur les tickets et sur les équipements, choisis profil par profil.
 *
 * Un onglet s'ouvre avec deux droits de lecture : celui de l'onglet (cette classe) et celui de la fonction
 * qu'il affiche (Assetsign, Maintenance...). Cocher un onglet n'ouvre donc jamais une fonction refusée au
 * profil. Le compte rendu d'intervention n'existe que sur les tickets : son droit commande déjà son seul
 * onglet, il n'est pas dédoublé.
 *
 * Hors de cette règle : les onglets des utilisateurs et des lieux, celui des incidents de sécurité, et les
 * pages de la personne concernée (« Mon matériel et mes documents », signature).
 */
final class TabRight
{
   public const TICKET = 'ticket';
   public const ASSET  = 'asset';

    /** Onglets dans l'ordre d'affichage : classe => [droit de l'onglet, droit de la fonction]. */
   private const TABS = [
       self::TICKET => [
           Assetsign::class          => [Profile::RIGHT_TAB_TICKET_HANDOVER, Profile::RIGHT_ASSETSIGN],
           Maintenance::class        => [Profile::RIGHT_TAB_TICKET_PREPARATION, Profile::RIGHT_MAINTENANCE],
           CustodyCase::class        => [Profile::RIGHT_TAB_TICKET_CUSTODY, Profile::RIGHT_CUSTODY],
           InterventionReport::class => [Profile::RIGHT_INTERVENTION, Profile::RIGHT_INTERVENTION],
       ],
       self::ASSET => [
           Assetsign::class       => [Profile::RIGHT_TAB_ASSET_ASSETSIGN, Profile::RIGHT_ASSETSIGN],
           Maintenance::class     => [Profile::RIGHT_TAB_ASSET_MAINTENANCE, Profile::RIGHT_MAINTENANCE],
           PassportEvent::class   => [Profile::RIGHT_TAB_ASSET_PASSPORT, Profile::RIGHT_ASSETSIGN],
           Movement::class        => [Profile::RIGHT_TAB_ASSET_MOVEMENT, Profile::RIGHT_ASSETSIGN],
           WipeAttestation::class => [Profile::RIGHT_TAB_ASSET_WIPE, Profile::RIGHT_ASSETSIGN],
           CustodyCase::class     => [Profile::RIGHT_TAB_ASSET_CUSTODY, Profile::RIGHT_CUSTODY],
       ],
   ];

    /** Nom de l'onglet, le même sur le ticket ou l'équipement et dans l'écran du profil. */
   public static function getLabel(string $class, string $group): string {
       return match (true) {
           $class === Assetsign::class && $group === self::TICKET   => __('Remise de matériel', 'assetsign'),
           $class === Assetsign::class                              => __('Attributions', 'assetsign'),
           $class === Maintenance::class && $group === self::TICKET => __('Préparation de poste', 'assetsign'),
           $class === Maintenance::class                            => __('Maintenance', 'assetsign'),
           $class === PassportEvent::class                          => __('Passeport matériel', 'assetsign'),
           $class === Movement::class                               => __('Mouvements', 'assetsign'),
           $class === WipeAttestation::class                        => __('Effacement des données', 'assetsign'),
           $class === CustodyCase::class                            => __('Chaîne de possession', 'assetsign'),
           $class === InterventionReport::class                     => InterventionReport::getTypeName(1),
           default                                                  => '',
       };
   }

    /** La session peut-elle ouvrir cet onglet, sur un ticket ou sur un équipement ? */
   public static function isGranted(string $class, string $group): bool {
       $rights = self::TABS[$group][$class] ?? null;

       return $rights !== null
           && (bool) Session::haveRight($rights[0], READ)
           && (bool) Session::haveRight($rights[1], READ);
   }

    /** Même question pour un élément GLPI ; non pour ce qui n'est ni un ticket ni un équipement géré. */
   public static function canView(string $class, CommonGLPI $item): bool {
      if ($item instanceof Ticket) {
          return self::isGranted($class, self::TICKET);
      }

       return in_array($item->getType(), Config::getAllManageableItemtypes(), true)
           && self::isGranted($class, self::ASSET);
   }

    /** Formulaire qui n'existe que dans cet onglet : refusé (403) à qui ne peut pas l'ouvrir. */
   public static function check(string $class, string $group): void {
      if (!self::isGranted($class, $group)) {
          throw new AccessDeniedHttpException();
      }
   }

    /**
     * Lignes de la fiche Profil pour un groupe d'onglets : lecture seule, plus la création et la modification
     * du compte rendu d'intervention, dont le droit sert aussi à le rédiger et à le faire signer.
     *
     * @return list<array{rights: array<int, string>, label: string, field: string}>
     */
   public static function getRightsMatrix(string $group): array {
       $rows = [];
      foreach (self::TABS[$group] as $class => [$right, $module]) {
          $rows[] = [
              'rights' => $right === $module
                  ? [READ => __('Read'), CREATE => __('Create'), UPDATE => __('Update')]
                  : [READ => __('Read')],
              'label'  => self::getLabel($class, $group),
              'field'  => $right,
          ];
      }

       return $rows;
   }

    /**
     * Onglets d'un groupe rangés sous la fonction dont ils ont aussi besoin, pour l'aide de la fiche Profil.
     *
     * @param array<string, string> $moduleLabels droit de la fonction => son nom dans la première matrice
     *
     * @return list<array{module: string, tabs: list<string>}>
     */
   public static function getRequirements(string $group, array $moduleLabels): array {
       $tabs = [];
      foreach (self::TABS[$group] as $class => [$right, $module]) {
         if ($right !== $module) {
             $tabs[$module][] = self::getLabel($class, $group);
         }
      }
       $requirements = [];
      foreach ($tabs as $module => $labels) {
          $requirements[] = ['module' => $moduleLabels[$module] ?? '', 'tabs' => $labels];
      }

       return $requirements;
   }

    /**
     * Droits d'onglet absents de la base (mise à niveau ou installation neuve) : lecture pour les profils qui
     * lisent déjà la fonction, rien pour les autres ; chaque profil garde ainsi ses onglets. Un droit déjà
     * enregistré n'est jamais réécrit, même pour un administrateur : un onglet masqué le reste.
     *
     * @param array<string, int> $before droits du plugin avant l'installation, « profil|droit » => valeur
     */
   public static function install(array $before): void {
       global $DB;

      foreach ($DB->request(['SELECT' => ['id'], 'FROM' => \Profile::getTable()]) as $row) {
          $profileId = (int) $row['id'];
          $current = ProfileRight::getProfileRights($profileId);
          $missing = [];
         foreach (self::TABS as $tabs) {
            foreach ($tabs as [$right, $module]) {
               if ($right !== $module && !isset($before[$profileId . '|' . $right])) {
                   $value = $before[$profileId . '|' . $module] ?? (int) ($current[$module] ?? 0);
                   $missing[$right] = $value & READ;
               }
            }
         }
         if ($missing !== []) {
             // Par le cœur : les sessions ouvertes de ce profil relisent leurs droits.
             ProfileRight::updateProfileRights($profileId, $missing);
         }
      }
   }
}
