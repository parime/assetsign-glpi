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

/**
 * Issue #605 : personnes qui doivent signer une charte informatique (tous les utilisateurs actifs, des
 * groupes ou des profils). Sert seulement au suivi global (CharterCompliance) : sans périmètre, rien ne
 * change, et une campagne garde le sien.
 *
 * Même règle que « Mes chartes informatiques » et que l'ajout d'une personne à une campagne : un compte
 * actif, habilité dans une entité de la charte, directement ou par une habilitation récursive d'une
 * entité parente. Chaque personne compte une fois.
 */
final class CharterScope
{
   public const NONE     = 0;
   public const EVERYONE = 1;
   public const GROUPS   = 2;
   public const PROFILES = 3;

   /** Colonnes de la charte. */
   public const FIELDS = ['signer_scope', 'signer_scope_ids', 'signer_subgroups'];

   /** @param array<string, mixed> $fields charte */
   public function __construct(private readonly array $fields) {
   }

   /** @return array<int, string> */
   public static function modes(): array {
      return [
         self::NONE     => __('Non défini (pas de suivi global)', 'assetsign'),
         self::EVERYONE => __('Tous les utilisateurs actifs', 'assetsign'),
         self::GROUPS   => __('Les membres d\'un ou plusieurs groupes', 'assetsign'),
         self::PROFILES => __('Les personnes qui ont un ou plusieurs profils', 'assetsign'),
      ];
   }

   /**
    * Le formulaire envoie une liste de groupes et une liste de profils : seule celle du mode choisi est
    * gardée.
    *
    * @param array<string, mixed> $input
    * @return array<string, mixed>
    */
   public static function normalizeInput(array $input): array {
      if (array_key_exists('signer_scope', $input)) {
         $mode = (int) $input['signer_scope'];
         $input['signer_scope'] = array_key_exists($mode, self::modes()) ? $mode : self::NONE;
         $picked = match ($input['signer_scope']) {
            self::GROUPS   => $input['signer_groups'] ?? $input['signer_scope_ids'] ?? [],
            self::PROFILES => $input['signer_profiles'] ?? $input['signer_scope_ids'] ?? [],
            default        => [],
         };
         $input['signer_scope_ids'] = (string) json_encode(self::cleanIds($picked));
      } else {
         unset($input['signer_scope_ids']);
      }
      if (array_key_exists('signer_subgroups', $input)) {
         $input['signer_subgroups'] = empty($input['signer_subgroups']) ? 0 : 1;
      }
      unset($input['signer_groups'], $input['signer_profiles']);

      return $input;
   }

   /** @return list<int> */
   private static function cleanIds(mixed $ids): array {
      if (is_string($ids)) {
         $ids = json_decode($ids, true);
      }
      $ids = array_map('intval', array_filter(is_array($ids) ? $ids : [], 'is_scalar'));

      return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
   }

   /**
    * Garde les groupes ou profils que l'on peut choisir, et ceux déjà enregistrés.
    *
    * @param array<string, mixed> $input saisie nettoyée
    * @param array<string, mixed> $current charte enregistrée, vide pour une nouvelle charte
    * @return array<string, mixed>|null null si aucun groupe ou profil n'est choisi
    */
   public static function restrictInput(array $input, array $current): ?array {
      $mode = $input['signer_scope'] ?? self::NONE;
      if (!in_array($mode, [self::GROUPS, self::PROFILES], true)) {
         return $input;
      }
      $allowed = array_keys((new self($input + $current))->choices($mode));
      $kept = (int) ($current['signer_scope'] ?? self::NONE) === $mode ? (new self($current))->ids() : [];
      $ids = array_values(array_intersect(self::cleanIds($input['signer_scope_ids']), array_merge($allowed, $kept)));
      if ($ids === []) {
         return null;
      }
      $input['signer_scope_ids'] = (string) json_encode($ids);

      return $input;
   }

   public function mode(): int {
      return (int) ($this->fields['signer_scope'] ?? self::NONE);
   }

   public function isDefined(): bool {
      return $this->mode() !== self::NONE;
   }

   /** @return list<int> */
   private function ids(): array {
      return self::cleanIds((string) ($this->fields['signer_scope_ids'] ?? ''));
   }

   private function withSubgroups(): bool {
      return !empty($this->fields['signer_subgroups'] ?? 1);
   }

   /** @return list<int> entités de la charte */
   public function concernedEntities(): array {
      $entitiesId = (int) ($this->fields['entities_id'] ?? 0);

      return empty($this->fields['is_recursive'])
         ? [$entitiesId]
         : array_values(array_map('intval', getSonsOf('glpi_entities', $entitiesId)));
   }

   /** @return list<int> entités de la charte que la session voit */
   public function visibleEntities(): array {
      return array_values(array_intersect(
         $this->concernedEntities(),
         array_map('intval', $_SESSION['glpiactiveentities'] ?? [])
      ));
   }

   /** Une partie des entités de la charte n'est pas visible : les chiffres ne portent pas sur tout. */
   public function isPartial(): bool {
      return count($this->visibleEntities()) < count($this->concernedEntities());
   }

   /**
    * Groupes ou profils que l'on peut choisir.
    *
    * @return array<int, string>
    */
   private function choices(int $mode): array {
      global $DB;

      $choices = [];
      if ($mode === self::PROFILES) {
         foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_profiles', 'ORDER' => 'name']) as $row) {
            $choices[(int) $row['id']] = (string) $row['name'];
         }
         return $choices;
      }
      foreach ($DB->request([
         'SELECT' => ['id', 'completename'],
         'FROM'   => 'glpi_groups',
         'WHERE'  => [
            'is_usergroup' => 1,
            getEntitiesRestrictCriteria('glpi_groups', '', $this->concernedEntities(), true),
            getEntitiesRestrictCriteria('glpi_groups', '', '', true),
         ],
         'ORDER'  => 'completename',
      ]) as $row) {
         $choices[(int) $row['id']] = (string) $row['completename'];
      }

      return $choices;
   }

   /**
    * Choix du formulaire et valeurs enregistrées. Un groupe enregistré que la session ne voit pas reste
    * choisi, sans son nom.
    *
    * @return array{mode: int, modes: array<int, string>, subgroups: bool, groups: array<int, string>, profiles: array<int, string>, ids: list<int>}
    */
   public function formData(): array {
      $groups = $this->choices(self::GROUPS);
      if ($this->mode() === self::GROUPS) {
         foreach (array_diff($this->ids(), array_keys($groups)) as $id) {
            $groups[$id] = self::hiddenLabel($id);
         }
      }

      return [
         'mode'      => $this->mode(),
         'modes'     => self::modes(),
         'subgroups' => $this->withSubgroups(),
         'groups'    => $groups,
         'profiles'  => $this->choices(self::PROFILES),
         'ids'       => $this->ids(),
      ];
   }

   private static function hiddenLabel(int $id): string {
      return sprintf(__('Groupe supprimé ou d\'une autre entité (n° %d)', 'assetsign'), $id);
   }

   /** Périmètre en une phrase, par exemple « Groupes : Direction, Ventes (sous-groupes compris) ». */
   public function describe(): string {
      $mode = $this->mode();
      if (!in_array($mode, [self::GROUPS, self::PROFILES], true)) {
         return self::modes()[$mode] ?? '';
      }
      $choices = $this->choices($mode);
      $names = implode(', ', array_map(
         static fn (int $id): string => $choices[$id] ?? ($mode === self::GROUPS ? self::hiddenLabel($id) : (string) $id),
         $this->ids()
      ));

      return sprintf(match (true) {
         $mode === self::PROFILES => __('Profils : %s', 'assetsign'),
         $this->withSubgroups()   => __('Groupes : %s (sous-groupes compris)', 'assetsign'),
         default                  => __('Groupes : %s (sans les sous-groupes)', 'assetsign'),
      }, $names);
   }

   /** @return list<int> groupes choisis, avec leurs sous-groupes si demandé */
   private function groupIds(): array {
      return $this->withSubgroups() ? self::withDescendants($this->ids()) : $this->ids();
   }

   /**
    * @param list<int> $groupIds
    * @return list<int>
    */
   public static function withDescendants(array $groupIds): array {
      $all = [];
      foreach ($groupIds as $id) {
         $all += array_flip(array_map('intval', getSonsOf('glpi_groups', $id)));
      }

      return array_keys($all);
   }

   /**
    * Personnes du périmètre dans les entités visibles, en une seule requête.
    *
    * @return array<int, array{id: int, name: string, realname: string, firstname: string}>
    */
   public function users(): array {
      global $DB;

      $entities = $this->visibleEntities();
      if ($entities === [] || !$this->isDefined()) {
         return [];
      }
      $criteria = Campaign::memberCriteria($entities);
      $criteria['SELECT'] = ['glpi_users.id', 'glpi_users.name', 'glpi_users.realname', 'glpi_users.firstname'];
      if ($this->mode() !== self::EVERYONE) {
         $ids = $this->mode() === self::GROUPS ? $this->groupIds() : $this->ids();
         if ($ids === []) {
            return [];
         }
         if ($this->mode() === self::GROUPS) {
            $criteria['INNER JOIN']['glpi_groups_users'] = [
               'FKEY' => ['glpi_groups_users' => 'users_id', 'glpi_users' => 'id'],
            ];
            $criteria['WHERE']['glpi_groups_users.groups_id'] = $ids;
         } else {
            $criteria['WHERE']['glpi_profiles_users.profiles_id'] = $ids;
         }
      }

      $users = [];
      foreach ($DB->request($criteria) as $row) {
         $users[(int) $row['id']] = [
            'id'        => (int) $row['id'],
            'name'      => (string) $row['name'],
            'realname'  => (string) $row['realname'],
            'firstname' => (string) $row['firstname'],
         ];
      }

      return $users;
   }
}
