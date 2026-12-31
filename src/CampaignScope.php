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

use Glpi\DBAL\QuerySubQuery;
use Group;
use Migration;

/**
 * Issue #636 : groupes et profils d'une campagne, à inclure et à exclure, choisis au lancement.
 *
 * Inclusion : être dans un des groupes ET avoir un des profils ; une liste vide ne filtre pas. Exclusion :
 * un seul groupe ou profil exclu suffit, et elle l'emporte. Membres directs des groupes, sans les
 * sous-groupes. Un profil inclus compte s'il est donné dans une entité de la campagne (règle d'avant) ; un
 * profil exclu compte aussi s'il est hérité d'une entité parente.
 *
 * Un groupe ou un profil supprimé de GLPI garde son identifiant ici : la sélection devient inutilisable
 * (isIntact()), elle ne s'élargit jamais.
 */
final class CampaignScope
{
   public const COLUMN = 'people_scope';

   public const GROUPS            = 'groups';
   public const PROFILES          = 'profiles';
   public const EXCLUDED_GROUPS   = 'excluded_groups';
   public const EXCLUDED_PROFILES = 'excluded_profiles';

   /** @var array<string, class-string<\CommonDBTM>> */
   public const LISTS = [
      self::GROUPS            => Group::class,
      self::PROFILES          => \Profile::class,
      self::EXCLUDED_GROUPS   => Group::class,
      self::EXCLUDED_PROFILES => \Profile::class,
   ];

   /** Clés d'avant l'issue #636, encore acceptées à la création : jamais ignorées en silence. */
   private const LEGACY = ['groups_id' => self::GROUPS, 'profiles_id' => self::PROFILES];

   /** @param array<string, list<int>> $ids */
   private function __construct(private readonly array $ids) {
   }

   /**
    * Sélection envoyée par un formulaire ou par l'API : chaque groupe et profil doit être lisible par la
    * personne connectée et utilisable dans l'entité de la campagne.
    *
    * @param array<string, mixed> $input
    * @throws \RuntimeException liste illisible, groupe ou profil refusé
    */
   public static function fromInput(array $input, int $entitiesId): self {
      $ids = self::parse($input);
      foreach (self::LEGACY as $key => $list) {
         if ((int) ($input[$key] ?? 0) > 0) {
            $ids[$list] = array_values(array_unique([...$ids[$list], (int) $input[$key]]));
         }
      }
      foreach ($ids as $list => $chosen) {
         foreach ($chosen as $id) {
            if (!self::canChoose(self::LISTS[$list], $id, $entitiesId)) {
               throw new \RuntimeException(__('Un groupe ou un profil choisi n\'existe pas, n\'est pas utilisable dans l\'entité de la campagne ou n\'est pas visible avec vos droits.', 'assetsign'));
            }
         }
      }

      return new self($ids);
   }

   /**
    * @param array<string, mixed> $fields campagne enregistrée
    * @throws \RuntimeException sélection enregistrée illisible
    */
   public static function fromCampaign(array $fields): self {
      return new self(self::parse(self::decode($fields[self::COLUMN] ?? null)));
   }

   /**
    * Contenu de la colonne, ou valeur équivalente reçue par l'API.
    *
    * @return array<string, mixed>
    * @throws \RuntimeException
    */
   public static function decode(mixed $stored): array {
      $lists = is_string($stored) && $stored !== '' ? json_decode($stored, true) : $stored;
      if ($stored === null || $stored === '') {
         return [];
      }
      if (!is_array($lists)) {
         throw new \RuntimeException(self::brokenMessage());
      }

      return $lists;
   }

   /**
    * @param array<string, mixed> $lists
    * @return array<string, list<int>>
    * @throws \RuntimeException une valeur illisible n'est pas une liste vide, qui viserait tout le monde
    */
   private static function parse(array $lists): array {
      $ids = [];
      foreach (array_keys(self::LISTS) as $list) {
         $values = $lists[$list] ?? [];
         $values = $values === '' ? [] : $values;
         $ids[$list] = [];
         foreach (is_array($values) ? $values : [$values] as $value) {
            if ($value === '') {
               continue;
            }
            $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
               throw new \RuntimeException(self::brokenMessage());
            }
            $ids[$list][$id] = $id;
         }
         $ids[$list] = array_values($ids[$list]);
      }

      return $ids;
   }

   private static function brokenMessage(): string {
      return __('La sélection des groupes et des profils est illisible.', 'assetsign');
   }

   /**
    * Un groupe est proposé s'il est dans l'entité de la campagne ou une de ses sous-entités, ou hérité
    * d'une entité parente.
    *
    * @param class-string<\CommonDBTM> $itemtype
    */
   private static function canChoose(string $itemtype, int $id, int $entitiesId): bool {
      if (!BudgetSettings::canPickService($itemtype, $id)) {
         return false;
      }
      if ($itemtype !== Group::class) {
         return true;
      }
      $group = new Group();
      $group->getFromDB($id);
      $from = (int) $group->fields['entities_id'];

      return in_array($from, array_map('intval', getSonsOf('glpi_entities', $entitiesId)), true)
         || (!empty($group->fields['is_recursive'])
            && in_array($from, array_map('intval', getAncestorsOf('glpi_entities', $entitiesId)), true));
   }

   public function toJson(): string {
      return (string) json_encode($this->ids);
   }

   /** Tous les groupes et profils choisis existent encore. */
   public function isIntact(): bool {
      foreach (self::LISTS as $list => $itemtype) {
         if (count($this->names($list)) !== count($this->ids[$list])) {
            return false;
         }
      }

      return true;
   }

   /** @return array<int, string> noms des groupes ou profils de la liste qui existent encore */
   private function names(string $list): array {
      global $DB;

      if ($this->ids[$list] === []) {
         return [];
      }
      $column = self::LISTS[$list] === Group::class ? 'completename' : 'name';
      $names = [];
      foreach ($DB->request([
         'SELECT' => ['id', $column],
         'FROM'   => self::LISTS[$list]::getTable(),
         'WHERE'  => ['id' => $this->ids[$list]],
         'ORDER'  => $column,
      ]) as $row) {
         $names[(int) $row['id']] = (string) $row[$column];
      }

      return $names;
   }

   private function describe(string $list): string {
      $names = $this->names($list);
      foreach (array_diff($this->ids[$list], array_keys($names)) as $id) {
         $names[$id] = sprintf(__('supprimé de GLPI (n° %d)', 'assetsign'), $id);
      }

      return implode(', ', $names);
   }

   /** @return list<array{label: string, value: string}> pour la page de la campagne et son rapport PDF */
   public function summary(): array {
      return [
         ['label' => __('Groupes inclus', 'assetsign'), 'value' => $this->describe(self::GROUPS) ?: __('Tous les groupes', 'assetsign')],
         ['label' => __('Profils inclus', 'assetsign'), 'value' => $this->describe(self::PROFILES) ?: __('Tous les profils', 'assetsign')],
         ['label' => __('Groupes exclus', 'assetsign'), 'value' => $this->describe(self::EXCLUDED_GROUPS) ?: __('Aucun', 'assetsign')],
         ['label' => __('Profils exclus', 'assetsign'), 'value' => $this->describe(self::EXCLUDED_PROFILES) ?: __('Aucun', 'assetsign')],
      ];
   }

   /**
    * Ajoute la sélection à une recherche de comptes jointe à glpi_profiles_users.
    *
    * @param array<string, mixed> $criteria
    * @param list<int> $entities entités de la campagne
    * @return array<string, mixed>
    */
   public function restrict(array $criteria, array $entities): array {
      if ($this->ids[self::PROFILES] !== []) {
         $criteria['WHERE']['glpi_profiles_users.profiles_id'] = $this->ids[self::PROFILES];
      }
      if ($this->ids[self::GROUPS] !== []) {
         $criteria['INNER JOIN']['glpi_groups_users'] = ['FKEY' => ['glpi_groups_users' => 'users_id', 'glpi_users' => 'id']];
         $criteria['WHERE']['glpi_groups_users.groups_id'] = $this->ids[self::GROUPS];
      }
      if ($this->ids[self::EXCLUDED_GROUPS] !== []) {
         $criteria['WHERE'][] = self::notIn('glpi_groups_users', ['groups_id' => $this->ids[self::EXCLUDED_GROUPS]]);
      }
      if ($this->ids[self::EXCLUDED_PROFILES] !== []) {
         $criteria['WHERE'][] = self::notIn('glpi_profiles_users', [
            'profiles_id' => $this->ids[self::EXCLUDED_PROFILES],
            Campaign::authorizationCriteria($entities),
         ]);
      }

      return $criteria;
   }

   /**
    * @param array<int|string, mixed> $where
    * @return array<string, mixed>
    */
   private static function notIn(string $table, array $where): array {
      return ['NOT' => ['glpi_users.id' => new QuerySubQuery(['SELECT' => 'users_id', 'FROM' => $table, 'WHERE' => $where])]];
   }

   /**
    * Listes proposées dans le formulaire de lancement. Sans droit de lecture GLPI, la liste n'est pas
    * proposée.
    *
    * @return array{entity: int, can_groups: bool, can_profiles: bool}
    */
   public static function formData(int $entitiesId): array {
      return ['entity' => $entitiesId, 'can_groups' => (bool) Group::canView(), 'can_profiles' => (bool) \Profile::canView()];
   }

   /**
    * Colonne de la sélection. Les colonnes d'avant (un groupe, un profil) y sont recopiées puis retirées ;
    * interrompue, la reprise se rejoue sans rien perdre.
    */
   public static function migrate(Migration $migration, string $table): void {
      global $DB;

      if (!$DB->fieldExists($table, self::COLUMN, false)) {
         $migration->addField($table, self::COLUMN, 'text', ['after' => 'is_recursive']);
         $migration->migrationOneTable($table);
      }
      $legacy = array_filter(
         array_keys(self::LEGACY),
         static fn (string $column): bool => $DB->fieldExists($table, $column, false)
      );
      if ($legacy === []) {
         return;
      }
      foreach ($DB->request(['FROM' => $table, 'WHERE' => [self::COLUMN => null]]) as $row) {
         $ids = array_fill_keys(array_keys(self::LISTS), []);
         foreach ($legacy as $column) {
            if ((int) $row[$column] > 0) {
               $ids[self::LEGACY[$column]][] = (int) $row[$column];
            }
         }
         $DB->update($table, [self::COLUMN => (new self($ids))->toJson()], ['id' => $row['id']]);
      }
      foreach ($legacy as $column) {
         $migration->dropField($table, $column);
      }
      $migration->migrationOneTable($table);
   }
}
