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

use CommonDBTM;
use Document;
use Log;
use Profile_User;
use Session;
use User;

/**
 * Issue #513 : materiel attribue a un arrivant dont le compte GLPI n'existe pas encore.
 *
 * La fiche est une remise ordinaire, gardee en brouillon : le nom de la personne est saisi en texte
 * (colonne external_beneficiary_name) et beneficiary_type vaut Assetsign::BENEFICIARY_NEWCOMER. Tant
 * qu'elle n'est pas rattachee a un compte, rien n'est envoye, signe, imprime pour signature ni
 * attribue dans GLPI (launchWorkflow(), sendDraft() et PaperSignature la refusent).
 *
 * Le rattachement est toujours confirme par une personne : la fiche propose les comptes dont le nom
 * ressemble, le technicien en choisit un et coche la confirmation. Le materiel est alors attribue a ce
 * compte dans GLPI, le nom saisi est efface et la fiche redevient un brouillon ordinaire a envoyer.
 *
 * Arrivee annulee (fiche annulee, abandonnee, materiel remis a quelqu'un d'autre ou purge) : le nom
 * saisi et les textes libres sont effaces aussitot, comme le fait Retention pour une fiche terminee.
 *
 * Desactive par defaut : reglage « enable_newcomer_sheets » de l'entite.
 */
final class NewcomerSheet {

   /** Comptes proposes au plus sur la fiche. */
   public const MAX_CANDIDATES = 5;

   /** Au-dela de ce nombre de jours sans rattachement, la pastille devient une alerte. */
   public const LATE_DAYS = 7;

   public const NAME_MAX_LENGTH = 100;

   /** Donnees de l'arrivant, effacees en base (l'historique garderait sinon les anciennes valeurs). */
   private const ERASED = [
      'external_beneficiary_name'    => null,
      'external_beneficiary_contact' => null,
      'observations'                 => null,
      'beneficiary_comment'          => null,
   ];

   /**
    * Vrai pour une fiche qui attend son rattachement a un compte.
    *
    * @param array<string, mixed> $fields
    */
   public static function isPending(array $fields): bool {
      return (int) ($fields['beneficiary_type'] ?? 0) === Assetsign::BENEFICIARY_NEWCOMER
         && (int) ($fields['status'] ?? -1) === Assetsign::STATUS_DRAFT
         && empty($fields['is_deleted']);
   }

   /** @throws \RuntimeException si la fiche n'est pas encore rattachee a un compte */
   public static function assertAttached(Assetsign $sheet): void {
      if ((int) ($sheet->fields['beneficiary_type'] ?? 0) === Assetsign::BENEFICIARY_NEWCOMER) {
         throw new \RuntimeException(__('Cette fiche attend son rattachement à un compte GLPI : rien ne peut être envoyé ni signé avant.', 'assetsign'));
      }
   }

   /** Raison pour laquelle ce materiel ne peut pas etre attribue a un arrivant, vide si c'est possible. */
   public static function unavailableReason(CommonDBTM $item): string {
      $config = Config::getForEntity((int) ($item->fields['entities_id'] ?? 0));
      if (empty($config->fields['enable_newcomer_sheets']) || empty($config->fields['sign_on_assignment'])) {
         return __('Désactivé dans la configuration de l\'entité.', 'assetsign');
      }
      if (!$item->can($item->getID(), UPDATE)) {
         return __('Vous n\'avez pas le droit de modifier ce matériel.', 'assetsign');
      }
      if (!$item->isField('users_id') || !in_array($item->getType(), $config->getManagedItemtypes(), true)) {
         return __('Ce type de matériel ne déclenche pas de feuille d\'attribution (Configuration > Général).', 'assetsign');
      }
      if ((int) $item->fields['users_id'] > 0) {
         return __('Ce matériel est déjà attribué à une personne.', 'assetsign');
      }
      if (Replacement::hasOpenSheet($item)) {
         return __('Une fiche est déjà en cours pour ce matériel : terminez-la ou annulez-la d\'abord.', 'assetsign');
      }

      return '';
   }

   /**
    * Cree la fiche en brouillon, au nom saisi. L'attribution GLPI du materiel ne change pas.
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function create(string $itemtype, int $itemsId, string $firstname, string $realname): Assetsign {
      $item = Assetsign::resolveReadableItem($itemtype, $itemsId);
      if ($item === null || !Session::haveRight(Assetsign::$rightname, UPDATE)) {
         throw new \RuntimeException(__('Matériel introuvable.', 'assetsign'));
      }
      $reason = self::unavailableReason($item);
      if ($reason !== '') {
         throw new \RuntimeException($reason);
      }
      $firstname = self::cleanName($firstname);
      $realname = self::cleanName($realname);
      if ($firstname === '' || $realname === '') {
         throw new \RuntimeException(__('Le prénom et le nom de l\'arrivant sont obligatoires.', 'assetsign'));
      }

      $entitiesId = (int) $item->fields['entities_id'];
      $template = Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $entitiesId);
      $sheet = new Assetsign();
      $id = $sheet->add([
         'entities_id'                   => $entitiesId,
         'itemtype'                      => $item->getType(),
         'items_id'                      => $item->getID(),
         'users_id'                      => 0,
         'users_id_tech'                 => Assetsign::resolveTechnicianId($item),
         'beneficiary_type'              => Assetsign::BENEFICIARY_NEWCOMER,
         'external_beneficiary_name'     => $firstname . ' ' . $realname,
         'plugin_assetsign_templates_id' => $template ? $template->getID() : 0,
         'type'                          => Assetsign::TYPE_HANDOVER,
         'status'                        => Assetsign::STATUS_DRAFT,
      ]);
      if (!$id) {
         throw new \RuntimeException(__('Échec de la création de la fiche.', 'assetsign'));
      }
      $sheet->getFromDB($id);
      $sheet->attachConnectedItems(true, false);

      return $sheet;
   }

   private static function cleanName(string $name): string {
      return mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name)), 0, self::NAME_MAX_LENGTH);
   }

   /**
    * Entites ou le compte doit avoir un profil : celle de la fiche et ses sous-entites, parmi les
    * entites actives de la session.
    *
    * @return list<int>
    */
   private static function accountEntities(Assetsign $sheet): array {
      $sons = array_map('intval', getSonsOf('glpi_entities', (int) $sheet->fields['entities_id']));

      return array_values(array_intersect($sons, array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? []))));
   }

   /**
    * Comptes actifs dont le nom ressemble au nom saisi, le plus probable d'abord. Une proposition
    * seulement : aucun n'est choisi d'avance, meme s'il est seul.
    *
    * @return list<array{id: int, name: string, login: string, match: int}>
    */
   public static function getCandidates(Assetsign $sheet): array {
      $typed = (string) ($sheet->fields['external_beneficiary_name'] ?? '');
      $entities = self::accountEntities($sheet);
      if (!self::isPending($sheet->fields) || $entities === []) {
         return [];
      }

      $found = [];
      // Les mots les plus longs sont les plus parlants ; nombre de recherches borne.
      $words = array_filter(preg_split('/[\s\'-]+/u', $typed) ?: [], static fn (string $word): bool => mb_strlen($word) >= 2);
      usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
      foreach (array_slice($words, 0, 4) as $word) {
         foreach (User::getSqlSearchResult(false, 'all', $entities, 0, [], $word, 0, 100) as $row) {
            $match = NewcomerLogic::match($typed, (string) $row['firstname'], (string) $row['realname']);
            if ($match !== NewcomerLogic::MATCH_NONE) {
               $found[(int) $row['id']] = [
                  'id'    => (int) $row['id'],
                  'name'  => trim($row['firstname'] . ' ' . $row['realname']),
                  'login' => (string) $row['name'],
                  'match' => $match,
               ];
            }
         }
      }
      usort($found, static fn (array $a, array $b): int => [$b['match'], $a['name'], $a['id']] <=> [$a['match'], $b['name'], $b['id']]);

      return array_slice($found, 0, self::MAX_CANDIDATES);
   }

   /** @return array<int, string> */
   public static function getMatchLabels(): array {
      return [
         NewcomerLogic::MATCH_FULL  => __('Mêmes nom et prénom', 'assetsign'),
         NewcomerLogic::MATCH_NAME  => __('Même nom de famille', 'assetsign'),
         NewcomerLogic::MATCH_CLOSE => __('Nom proche', 'assetsign'),
      ];
   }

   /**
    * Rattache la fiche au compte choisi et confirme par une personne : materiel attribue a ce compte
    * dans GLPI, fiche a son nom, nom saisi efface. Rien n'est envoye : la fiche reste un brouillon.
    *
    * @throws \RuntimeException message pour l'utilisateur
    */
   public static function attach(Assetsign $sheet, int $usersId, bool $confirmed): void {
      if (!$sheet->can($sheet->getID(), UPDATE)) {
         throw new \RuntimeException(__('Vous n\'avez pas le droit de modifier cette fiche.', 'assetsign'));
      }
      // Fiche relue par can() : deja rattachee, annulee ou envoyee entre-temps, elle est refusee ici.
      if (!self::isPending($sheet->fields)) {
         throw new \RuntimeException(__('Cette fiche n\'attend pas de rattachement à un compte.', 'assetsign'));
      }
      if ($usersId <= 0) {
         throw new \RuntimeException(__('Choisissez le compte GLPI de la personne.', 'assetsign'));
      }
      if (!$confirmed) {
         throw new \RuntimeException(__('Cochez la confirmation : le rattachement engage la personne choisie.', 'assetsign'));
      }
      $user = new User();
      if (!$user->getFromDB($usersId) || !(int) $user->fields['is_active'] || (int) $user->fields['is_deleted']
         || array_intersect(array_map('intval', Profile_User::getUserEntities($usersId, true)), self::accountEntities($sheet)) === []
      ) {
         throw new \RuntimeException(__('Personne introuvable, inactive ou sans accès à l\'entité de cette fiche.', 'assetsign'));
      }

      $itemtype = (string) $sheet->fields['itemtype'];
      $item = Assetsign::resolveReadableItem($itemtype, (int) $sheet->fields['items_id']);
      if ($item === null || !$item->can($item->getID(), UPDATE)) {
         throw new \RuntimeException(__('Vous n\'avez pas le droit de modifier ce matériel.', 'assetsign'));
      }
      if (!in_array((int) $item->fields['users_id'], [0, $usersId], true)) {
         throw new \RuntimeException(__('Ce matériel a été attribué entre-temps à une autre personne dans GLPI : annulez cette fiche ou corrigez le matériel.', 'assetsign'));
      }
      // '_assetsign_handed_item' : cette attribution ne cree pas une seconde fiche.
      if ((int) $item->fields['users_id'] === 0
         && !$item->update(['id' => $item->getID(), 'users_id' => $usersId, '_assetsign_handed_item' => true])
      ) {
         throw new \RuntimeException(__('Le matériel n\'a pas pu être affecté à cette personne dans GLPI.', 'assetsign'));
      }

      $typed = (string) $sheet->fields['external_beneficiary_name'];
      $sheet->update([
         'id'                           => $sheet->getID(),
         'users_id'                     => $usersId,
         'beneficiary_type'             => Assetsign::BENEFICIARY_INTERNAL,
         'external_beneficiary_name'    => '',
         'external_beneficiary_contact' => '',
      ]);
      $sheet->getFromDB($sheet->getID());
      if ((int) $sheet->fields['document_id_unsigned'] > 0) {
         $sheet->refreshDamageAnnotationPdf(); // PDF non signe, au nom du compte
      }

      $message = sprintf(
         __('Fiche n° %1$s de l\'arrivant « %2$s » rattachée au compte %3$s', 'assetsign'),
         Assetsign::displayReference($sheet->fields),
         $typed,
         User::getFriendlyNameById($usersId)
      );
      // Sur la fiche seulement : son historique est efface avec elle au terme de la conservation.
      Log::history($sheet->getID(), Assetsign::class, ['0', '', $message], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   /**
    * Efface les donnees de l'arrivant d'une fiche abandonnee avant son rattachement. Sans effet sur
    * toute autre fiche.
    *
    * @param array<string, mixed> $fields
    */
   public static function eraseIfNewcomer(array $fields): void {
      global $DB;

      if ((int) ($fields['beneficiary_type'] ?? 0) !== Assetsign::BENEFICIARY_NEWCOMER) {
         return;
      }
      $id = (int) $fields['id'];
      // PDF de brouillon : il porte le nom saisi, dans son contenu comme dans son titre.
      $documentsId = (int) ($fields['document_id_unsigned'] ?? 0);
      $document = new Document();
      if ($documentsId > 0 && $document->getFromDB($documentsId)) {
         $document->delete(['id' => $documentsId], true);
      }
      $DB->update(Assetsign::getTable(), self::ERASED + ['document_id_unsigned' => 0], ['id' => $id]);
   }

   /** Fiches en attente de rattachement dans les entites actives. */
   public static function countPending(): int {
      return countElementsInTable(Assetsign::getTable(), self::pendingCriteria() + getEntitiesRestrictCriteria(Assetsign::getTable(), '', '', true));
   }

   /** @return array<string, int> */
   private static function pendingCriteria(): array {
      return [
         'beneficiary_type' => Assetsign::BENEFICIARY_NEWCOMER,
         'status'           => Assetsign::STATUS_DRAFT,
         'is_deleted'       => 0,
      ];
   }

   public static function getListURL(): string {
      return Assetsign::getSearchURL() . '?' . http_build_query([
         'criteria' => [['link' => 'AND', 'field' => Assetsign::SEARCH_OPTION_NEWCOMER, 'searchtype' => 'equals', 'value' => Assetsign::BENEFICIARY_NEWCOMER],
            ['link' => 'AND', 'field' => 5, 'searchtype' => 'equals', 'value' => Assetsign::STATUS_DRAFT]],
         'reset'    => 'reset',
      ]);
   }

   /** @param array<string, mixed> $params parametres de la liste */
   public static function isListed(array $params): bool {
      $criteria = $params['criteria'] ?? (isset($params['reset']) ? [] : ($_SESSION['glpisearch'][Assetsign::class]['criteria'] ?? []));
      foreach (is_array($criteria) ? $criteria : [] as $criterion) {
         if (is_array($criterion) && (int) ($criterion['field'] ?? 0) === Assetsign::SEARCH_OPTION_NEWCOMER) {
            return true;
         }
      }

      return false;
   }

   /**
    * Pastille « En attente de rattachement » et son anciennete.
    *
    * @param array<string, mixed> $fields
    * @return array{days: int, late: bool, label: string}|null null si la fiche n'attend pas de rattachement
    */
   public static function badge(array $fields): ?array {
      if (!self::isPending($fields)) {
         return null;
      }
      $days = NewcomerLogic::ageInDays((string) ($fields['date_creation'] ?? ''), time());

      return [
         'days'  => $days,
         'late'  => $days > self::LATE_DAYS,
         'label' => $days === 0
            ? __('En attente de rattachement depuis aujourd\'hui', 'assetsign')
            : sprintf(_n('En attente de rattachement depuis %d jour', 'En attente de rattachement depuis %d jours', $days, 'assetsign'), $days),
      ];
   }

   /**
    * Panneau de rattachement de la fiche, null si elle ne l'attend pas.
    *
    * @return array<string, mixed>|null
    */
   public static function getDisplayData(Assetsign $sheet): ?array {
      $badge = self::badge($sheet->fields);
      if ($badge === null) {
         return null;
      }
      $canAttach = $sheet->can($sheet->getID(), UPDATE);

      return [
         'name'         => (string) $sheet->fields['external_beneficiary_name'],
         'badge'        => $badge,
         'can_attach'   => $canAttach,
         'candidates'   => $canAttach ? self::getCandidates($sheet) : [],
         'match_labels' => self::getMatchLabels(),
         'match_full'   => NewcomerLogic::MATCH_FULL,
      ];
   }
}
