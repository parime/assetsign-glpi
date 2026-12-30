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

use DBmysql;
use Glpi\DBAL\QueryExpression;
use Session;

/**
 * Issue #605 : conformité globale d'une charte informatique. Une personne du périmètre (CharterScope) est
 * en règle si elle a signé la version en vigueur (révision et contenu), quelle que soit la campagne, la
 * signature à la demande ou la fiche de remise d'où vient sa signature.
 *
 * Le taux et la liste viennent du même calcul (people()). Comme dans une campagne (CampaignLogic::stats()),
 * une personne ignorée à la main pour la version en vigueur est comptée à part, hors du total. Celle
 * qu'une synchronisation a retirée d'une campagne reste comptée : elle n'a quitté que cette campagne.
 */
final class CharterCompliance
{
   public const SIGNED   = 'signed';
   public const PENDING  = 'pending';
   public const IGNORED  = 'ignored';
   public const OUTDATED = 'outdated';
   public const NEVER    = 'never';

   /** Du moins au plus fort : une personne garde son état le plus fort. */
   private const RANK = [self::NEVER => 0, self::OUTDATED => 1, self::IGNORED => 2, self::PENDING => 3, self::SIGNED => 4];

   /** Personnes que l'on peut mettre dans une nouvelle campagne : jamais deux demandes en cours. */
   private const SELECTABLE = [self::OUTDATED, self::NEVER, self::IGNORED];

   /** Personnes prises par « toutes les personnes de la liste » : une personne ignorée se choisit une par une. */
   private const BULK = [self::OUTDATED, self::NEVER];

   private readonly CharterScope $scope;

   /** @var array<int, array{id: int, name: string, sort: string, status: string, date: string, revision: string, source: string, source_id: int, source_label: string, source_visible: bool}>|null */
   private ?array $people = null;

   /** @var array<int, string> version en vigueur, par entité */
   private array $currentKeys = [];

   public function __construct(private readonly Charter $charter) {
      $this->scope = new CharterScope($charter->fields);
   }

   public function scope(): CharterScope {
      return $this->scope;
   }

   /** @return array<string, string> */
   public static function statusLabels(): array {
      return [
         self::SIGNED   => __('En règle', 'assetsign'),
         self::NEVER    => __('Jamais signée', 'assetsign'),
         self::OUTDATED => __('Ancienne version signée', 'assetsign'),
         self::PENDING  => __('Demande en cours', 'assetsign'),
         self::IGNORED  => __('Ignorée', 'assetsign'),
      ];
   }

   /**
    * Personnes du périmètre, par nom, avec leur état. Le nombre de requêtes ne dépend pas du nombre de
    * personnes.
    *
    * @return array<int, array{id: int, name: string, sort: string, status: string, date: string, revision: string, source: string, source_id: int, source_label: string, source_visible: bool}>
    */
   public function people(): array {
      if ($this->people !== null) {
         return $this->people;
      }
      $this->people = [];
      foreach ($this->scope->users() as $id => $user) {
         $name = (string) formatUserName(0, $user['name'], $user['realname'], $user['firstname']);
         $this->people[$id] = [
            'id' => $id, 'name' => $name, 'sort' => self::searchKey(implode(' ', [$name, $user['firstname'], $user['realname'], $user['name']])),
            'status' => self::NEVER, 'date' => '', 'revision' => '',
            'source' => '', 'source_id' => 0, 'source_label' => '', 'source_visible' => false,
         ];
      }
      if ($this->people !== []) {
         $this->readCampaigns();
         $this->readQueue();
         $this->readSheets();
         uasort($this->people, static fn (array $a, array $b): int => [$a['sort'], $a['id']] <=> [$b['sort'], $b['id']]);
      }

      return $this->people;
   }

   /** Texte comparé sans accent ni majuscule. */
   private static function searchKey(string $text): string {
      return (string) transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
   }

   /** Version en vigueur ; le contenu de la charte historique dépend de l'entité. */
   private function currentKey(int $entitiesId): string {
      $context = $this->charter->isHandoverTemplateSource() ? $entitiesId : (int) $this->charter->fields['entities_id'];

      return $this->currentKeys[$context] ??= $this->charter->getVersionKey($context);
   }

   /** @param array{status: string, date: string, revision: string, source: string, source_id: int, source_label: string, source_visible: bool} $state */
   private function keepStrongest(int $usersId, array $state): void {
      if (isset($this->people[$usersId]) && self::RANK[$state['status']] >= self::RANK[$this->people[$usersId]['status']]) {
         $this->people[$usersId] = $state + $this->people[$usersId];
      }
   }

   private function readCampaigns(): void {
      global $DB;

      $campaigns = Campaign::getTable();
      $attestations = Attestation::getTable();
      foreach ($DB->request([
         'SELECT'     => [
            "$attestations.users_id", "$attestations.status", "$attestations.is_ignored_by_sync",
            "$attestations.date_answered", "$attestations.date_ignored", "$attestations.date_creation",
            "$campaigns.id AS campaigns_id", "$campaigns.name AS campaign_name", "$campaigns.status AS campaign_status",
            "$campaigns.entities_id", "$campaigns.is_recursive", "$campaigns.charter_revision", "$campaigns.charter_hash",
         ],
         'FROM'       => $attestations,
         'INNER JOIN' => [
            $campaigns => ['FKEY' => [$attestations => 'plugin_assetsign_campaigns_id', $campaigns => 'id']],
         ],
         'WHERE'      => [
            "$campaigns.type"                         => CampaignLogic::TEXT_TYPES,
            "$campaigns.plugin_assetsign_charters_id" => $this->charter->getID(),
         ],
         'ORDER'      => ["$attestations.date_answered ASC", "$attestations.id ASC"],
      ]) as $row) {
         $entitiesId = (int) $row['entities_id'];
         $status = self::attestationState(
            $row,
            CampaignLogic::versionKey((string) $row['charter_revision'], (string) $row['charter_hash']) === $this->currentKey($entitiesId)
         );
         if ($status === null) {
            continue;
         }
         $this->keepStrongest((int) $row['users_id'], [
            'status'         => $status,
            'date'           => (string) match ($status) {
               self::PENDING => $row['date_creation'],
               self::IGNORED => $row['date_ignored'],
               default       => $row['date_answered'],
            },
            'revision'       => (string) $row['charter_revision'],
            'source'         => 'campaign',
            'source_id'      => (int) $row['campaigns_id'],
            'source_label'   => (string) $row['campaign_name'],
            'source_visible' => (bool) Session::haveAccessToEntity($entitiesId, (bool) $row['is_recursive']),
         ]);
      }
   }

   /**
    * Issue #633 : invitation d'une campagne en cours de lancement, pas encore partie. Sans cela, la même
    * personne pourrait recevoir deux demandes.
    */
   private function readQueue(): void {
      global $DB;

      $campaigns = Campaign::getTable();
      $queue = CampaignQueue::getTable();
      foreach ($DB->request([
         'SELECT'     => [
            "$queue.users_id", "$queue.date_creation", "$campaigns.id AS campaigns_id", "$campaigns.name AS campaign_name",
            "$campaigns.entities_id", "$campaigns.is_recursive", "$campaigns.charter_revision", "$campaigns.charter_hash",
         ],
         'FROM'       => $queue,
         'INNER JOIN' => [
            $campaigns => ['FKEY' => [$queue => 'plugin_assetsign_campaigns_id', $campaigns => 'id']],
         ],
         'WHERE'      => [
            "$queue.kind"                             => CampaignQueue::KIND_INVITE,
            "$queue.date_done"                        => null,
            "$campaigns.type"                         => CampaignLogic::TEXT_TYPES,
            "$campaigns.status"                       => CampaignLogic::CAMPAIGN_OPEN,
            "$campaigns.plugin_assetsign_charters_id" => $this->charter->getID(),
         ],
      ]) as $row) {
         $entitiesId = (int) $row['entities_id'];
         if (CampaignLogic::versionKey((string) $row['charter_revision'], (string) $row['charter_hash']) !== $this->currentKey($entitiesId)) {
            continue;
         }
         $this->keepStrongest((int) $row['users_id'], [
            'status'         => self::PENDING,
            'date'           => (string) $row['date_creation'],
            'revision'       => (string) $row['charter_revision'],
            'source'         => 'campaign',
            'source_id'      => (int) $row['campaigns_id'],
            'source_label'   => (string) $row['campaign_name'],
            'source_visible' => (bool) Session::haveAccessToEntity($entitiesId, (bool) $row['is_recursive']),
         ]);
      }
   }

   /**
    * Ce qu'une ligne de campagne dit de la personne, ou null si elle n'apprend rien : demande d'une
    * ancienne version ou d'une campagne close, personne ignorée pour une ancienne version ou retirée par
    * une synchronisation.
    *
    * @param array<string, mixed> $row
    */
   private static function attestationState(array $row, bool $isCurrent): ?string {
      return match ((int) $row['status']) {
         CampaignLogic::ATTESTATION_CONFIRMED => $isCurrent ? self::SIGNED : self::OUTDATED,
         CampaignLogic::ATTESTATION_PENDING   => $isCurrent && (int) $row['campaign_status'] === CampaignLogic::CAMPAIGN_OPEN ? self::PENDING : null,
         CampaignLogic::ATTESTATION_IGNORED   => $isCurrent && empty($row['is_ignored_by_sync']) ? self::IGNORED : null,
         default                              => null,
      };
   }

   /**
    * Charte historique (celle du gabarit d'attribution) : elle figure aussi sur les fiches de remise. Une
    * fiche compte si son texte, figé à l'envoi, est celui en vigueur, si elle a été signée depuis la date
    * de la révision, et par la personne elle-même (pas un délégataire).
    */
   private function readSheets(): void {
      global $DB;

      if (!$this->charter->isHandoverTemplateSource()) {
         return;
      }
      $sheets = Assetsign::getTable();
      $isCurrent = [];
      foreach ($DB->request([
         'SELECT' => [
            "$sheets.id", "$sheets.users_id", "$sheets.entities_id", "$sheets.is_recursive", "$sheets.reference",
            "$sheets.date_signed",
            new QueryExpression('MD5(' . DBmysql::quoteName("$sheets." . GeneralTerms::COLUMN) . ')', 'text_key'),
         ],
         'FROM'   => $sheets,
         'WHERE'  => [
            "$sheets.type"               => Assetsign::TYPE_HANDOVER,
            "$sheets.status"             => Assetsign::STATUSES_SIGNED,
            "$sheets.is_deleted"         => 0,
            "$sheets.delegated_users_id" => 0,
            "$sheets.users_id"           => ['>', 0],
            "$sheets.date_signed"        => ['>=', (string) ($this->charter->fields['revision_date'] ?? '') ?: '1970-01-02'],
            ['NOT' => ["$sheets." . GeneralTerms::COLUMN => null]],
         ],
         'ORDER'  => ["$sheets.date_signed ASC", "$sheets.id ASC"],
      ]) as $row) {
         $usersId = (int) $row['users_id'];
         if (!isset($this->people[$usersId]) || $this->people[$usersId]['status'] === self::SIGNED) {
            continue;
         }
         // Les fiches partagent quelques textes : chacun n'est lu et comparé qu'une fois.
         $key = $row['entities_id'] . '|' . $row['text_key'];
         $isCurrent[$key] ??= $this->sheetHasCurrentText((int) $row['id'], (int) $row['entities_id']);
         if ($isCurrent[$key]) {
            $this->keepStrongest($usersId, [
               'status'         => self::SIGNED,
               'date'           => (string) $row['date_signed'],
               'revision'       => (string) $this->charter->fields['revision'],
               'source'         => 'sheet',
               'source_id'      => (int) $row['id'],
               'source_label'   => (string) ($row['reference'] ?: $row['id']),
               'source_visible' => (bool) Session::haveAccessToEntity((int) $row['entities_id'], (bool) $row['is_recursive']),
            ]);
         }
      }
   }

   private function sheetHasCurrentText(int $sheetId, int $entitiesId): bool {
      global $DB;

      $row = $DB->request([
         'SELECT' => [GeneralTerms::COLUMN],
         'FROM'   => Assetsign::getTable(),
         'WHERE'  => ['id' => $sheetId],
      ])->current();
      $hash = CampaignLogic::charterHash(GeneralTerms::charterHtml((string) ($row[GeneralTerms::COLUMN] ?? '')));

      return $hash !== '' && $hash === $this->charter->getContentHash($entitiesId);
   }

   /**
    * @return array{total: int, signed: int, rate: int, ignored: int, counts: array<string, int>}
    */
   public function stats(): array {
      $counts = array_count_values(array_column($this->people(), 'status')) + array_fill_keys(array_keys(self::RANK), 0);
      $total = count($this->people()) - $counts[self::IGNORED];
      $rate = $total === 0 ? 0 : (int) round(100 * $counts[self::SIGNED] / $total);

      return [
         'total'   => $total,
         'signed'  => $counts[self::SIGNED],
         // Jamais 100 % tant qu'il manque quelqu'un.
         'rate'    => $counts[self::SIGNED] < $total ? min(99, $rate) : $rate,
         'ignored' => $counts[self::IGNORED],
         'counts'  => $counts,
      ];
   }

   /**
    * Chiffres pour la page « Chartes » et la fiche de la charte ; null sans périmètre.
    *
    * @return array{total: int, signed: int, rate: int, ignored: int, counts: array<string, int>, is_partial: bool, url: string}|null
    */
   public static function summary(Charter $charter): ?array {
      $compliance = new self($charter);
      if ($charter->isSpecificTerms() || !$compliance->scope->isDefined()) {
         return null;
      }

      return $compliance->stats() + [
         'is_partial' => $compliance->scope->isPartial(),
         'url'        => self::canViewPeople() ? self::pageUrl($charter->getID()) : '',
      ];
   }

   /** La liste nomme des comptes et leurs signatures : droits de lecture des fiches et des utilisateurs. */
   public static function canViewPeople(): bool {
      return Session::haveRight(Profile::RIGHT_ASSETSIGN, READ) && Session::haveRight(\User::$rightname, READ);
   }

   public static function pageUrl(int $chartersId): string {
      global $CFG_GLPI;

      return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/chartercompliance.php?id=' . $chartersId;
   }

   /**
    * Filtres reçus de la page ; une valeur inconnue est ignorée.
    *
    * @param array<string, mixed> $input
    * @return array{status: string, name: string, groups_id: int}
    */
   public static function readFilters(array $input): array {
      $status = is_string($input['status'] ?? null) ? $input['status'] : '';

      return [
         'status'    => isset(self::RANK[$status]) ? $status : '',
         'name'      => is_string($input['name'] ?? null) ? mb_substr(trim($input['name']), 0, 255) : '',
         'groups_id' => is_scalar($input['groups_id'] ?? null) ? max(0, (int) $input['groups_id']) : 0,
      ];
   }

   /**
    * @param array{status: string, name: string, groups_id: int} $filters
    * @return list<array{id: int, name: string, sort: string, status: string, date: string, revision: string, source: string, source_id: int, source_label: string, source_visible: bool}>
    */
   public function filter(array $filters): array {
      global $DB;

      $people = $this->people();
      if ($filters['groups_id'] > 0) {
         $members = [];
         foreach ($DB->request([
            'SELECT' => ['users_id'],
            'FROM'   => 'glpi_groups_users',
            'WHERE'  => ['groups_id' => CharterScope::withDescendants([$filters['groups_id']])],
         ]) as $row) {
            $members[(int) $row['users_id']] = true;
         }
         $people = array_intersect_key($people, $members);
      }
      $name = self::searchKey($filters['name']);

      return array_values(array_filter(
         $people,
         static fn (array $person): bool => ($filters['status'] === '' || $person['status'] === $filters['status'])
            && ($name === '' || str_contains($person['sort'], $name))
      ));
   }

   /**
    * Personnes de la liste filtrée à qui rien n'est demandé et qui ne sont pas en règle.
    *
    * @param array{status: string, name: string, groups_id: int} $filters
    * @return list<int>
    */
   public function bulkIds(array $filters): array {
      return array_values(array_map(
         static fn (array $person): int => $person['id'],
         array_filter($this->filter($filters), static fn (array $person): bool => in_array($person['status'], self::BULK, true))
      ));
   }

   /**
    * Parmi des identifiants reçus, ceux du périmètre visible qui peuvent recevoir une demande.
    *
    * @param array<mixed> $ids
    * @return list<int>
    */
   public function selectableIds(array $ids): array {
      $wanted = array_flip(array_map('intval', array_filter($ids, 'is_scalar')));

      return array_values(array_map(
         static fn (array $person): int => $person['id'],
         array_filter(
            array_intersect_key($this->people(), $wanted),
            static fn (array $person): bool => in_array($person['status'], self::SELECTABLE, true)
         )
      ));
   }

   /**
    * Lignes d'une page de la liste.
    *
    * @param list<array<string, mixed>> $people
    * @return list<array<string, mixed>>
    */
   public static function forDisplay(array $people): array {
      global $CFG_GLPI;

      $front = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/';

      return array_map(static fn (array $person): array => $person + [
         'user_url'      => \User::getFormURLWithID($person['id']),
         'source_url'    => $person['source_visible']
            ? $front . ($person['source'] === 'sheet' ? 'assetsign' : 'campaign') . '.form.php?id=' . $person['source_id']
            : '',
         'is_selectable' => in_array($person['status'], self::SELECTABLE, true),
         'is_bulk'       => in_array($person['status'], self::BULK, true),
      ], $people);
   }

   /**
    * Entité d'une campagne qui couvre toutes les personnes visibles : l'entité active si la charte la
    * concerne, sinon celle de la charte. Null si aucune ne convient.
    */
   public function campaignEntity(): ?int {
      $visible = $this->scope->visibleEntities();
      foreach (array_unique([(int) Session::getActiveEntity(), (int) $this->charter->fields['entities_id']]) as $entitiesId) {
         if (!Session::haveAccessToEntity($entitiesId) || !in_array($entitiesId, $this->scope->concernedEntities(), true)) {
            continue;
         }
         $covered = empty($this->charter->fields['is_recursive']) ? [$entitiesId] : getSonsOf('glpi_entities', $entitiesId);
         if (array_diff($visible, array_map('intval', $covered)) === []) {
            return $entitiesId;
         }
      }

      return null;
   }

   /** Pourquoi une campagne ne peut pas partir de cette page ; chaîne vide si elle le peut. */
   public function campaignObstacle(): string {
      $entitiesId = $this->campaignEntity();

      return match (true) {
         empty($this->charter->fields['is_active']) => __('Cette charte est inactive : activez-la pour la faire signer.', 'assetsign'),
         $entitiesId === null => __('Choisissez l\'entité de la charte ou une de ses sous-entités dans le sélecteur d\'entité de GLPI pour préparer une campagne.', 'assetsign'),
         !$this->charter->isConfigured($entitiesId) => __('Cette charte n\'a pas de contenu : complétez-la pour la faire signer.', 'assetsign'),
         default => '',
      };
   }

   /**
    * Lance la campagne des personnes choisies, avec le mécanisme habituel. Le choix est contrôlé de
    * nouveau : seules les personnes encore concernées reçoivent une demande.
    *
    * @param array<string, mixed> $post
    * @throws \RuntimeException campagne impossible, avec la raison
    */
   public function launchCampaign(array $post): ?Campaign {
      $obstacle = $this->campaignObstacle();
      if ($obstacle !== '') {
         throw new \RuntimeException($obstacle);
      }
      $people = is_string($post['people'] ?? null) ? $post['people'] : '';

      return Campaign::launch([
         'name'             => is_string($post['name'] ?? null) ? mb_substr($post['name'], 0, 255) : '',
         'type'             => CampaignLogic::TYPE_CHARTER,
         'charters_id'      => $this->charter->getID(),
         'entities_id'      => (int) $this->campaignEntity(),
         'is_recursive'     => !empty($this->charter->fields['is_recursive']),
         'groups_id'        => 0,
         'profiles_id'      => 0,
         'users_id_manager' => (int) ($post['users_id_manager'] ?? 0),
         'date_deadline'    => is_string($post['date_deadline'] ?? null) ? $post['date_deadline'] : '',
         'users_ids'        => $this->selectableIds(explode(',', $people)),
      ]);
   }
}
