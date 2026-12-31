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

use CronTask;
use Document;
use Glpi\Application\View\TemplateRenderer;
use Glpi\RichText\RichText;
use KnowbaseItem;
use Migration;
use Session;

/**
 * Issue #517 : chartes informatiques multiples (responsabilité des actifs, usage de l'IA, éthique
 * et confidentialité...). Chaque charte a un nom, une révision (indicatif et date) et un contenu ;
 * les signatures sont suivies par charte et par révision, sur le mécanisme des campagnes (#204,
 * #224) : une campagne de charte fige la charte, sa révision et l'empreinte de son contenu.
 *
 * Le contenu vient de l'une de ces sources :
 * - un texte saisi dans la charte ;
 * - un article de la base de connaissances de GLPI, ou un document GLPI : rien n'est recopié à la
 *   saisie, et la visibilité de GLPI s'applique à chaque lecteur (canViewItem(), canViewFile()) ;
 * - la charte historique (charte du gabarit d'attribution par défaut et lien de la Configuration,
 *   #204), dont la migration fait la première charte, signatures existantes comprises.
 *
 * Issue #558 : une charte qui vise un type de matériel (target_itemtype) porte des conditions
 * particulières. Elles s'ajoutent aux fiches de remise (SpecificTerms) et n'apparaissent jamais parmi
 * les chartes informatiques : ni liste, ni renouvellement, ni nouvelle signature automatiques.
 *
 * Issue #590 : chaque charte a un responsable et une date de prochaine révision (CharterReview), et
 * peut avoir ses propres réglages de signature (CharterSchedule).
 *
 * Issue #605 : les personnes qui doivent signer (CharterScope) et leur conformité (CharterCompliance).
 */
class Charter extends Compat\Base\CharterBase
{
   use Notification\NotifiedItemtype;
   // Issue #590 : droit propre aux chartes, conditions particulières comprises.
   public const RIGHTNAME = Profile::RIGHT_CHARTER;

   public const SOURCE_TEXT             = 0;
   public const SOURCE_KNOWBASE         = 1;
   public const SOURCE_DOCUMENT         = 2;
   public const SOURCE_HANDOVER_TEMPLATE = 3;

   /** États d'une charte pour une personne (« Mes chartes informatiques »). */
   public const STATE_SIGNED   = 'signed';
   public const STATE_OUTDATED = 'outdated';
   public const STATE_PENDING  = 'pending';
   public const STATE_TO_SIGN  = 'to_sign';

   public const REVISION_MAX_LENGTH = 50;

   public static function shortTypeName(int $nb = 0): string {
       // Pas de _n() : « Charte informatique » est déjà une chaîne simple du plugin, et une forme
       // plurielle sur la même chaîne changerait sa traduction partout.
       return $nb > 1 ? __('Chartes informatiques', 'assetsign') : __('Charte informatique', 'assetsign');
   }

   public static function getIcon(): string {
       return 'ti ti-file-certificate';
   }

   /**
    * Issue #590 : page « Chartes » de l'entrée AssetSign (MenuSection).
    *
    * @return array{title: string, page: string, icon: string}|false
    */
   public static function getMenuContent() {
      if (!self::canView()) {
          return false;
      }
       return [
           'title' => __('Chartes', 'assetsign'),
           'page'  => self::getSearchURL(false),
           'icon'  => self::getIcon(),
       ];
   }

   /** @return array<int, string> */
   public static function getSources(): array {
       return [
           self::SOURCE_TEXT              => __('Texte saisi ici', 'assetsign'),
           self::SOURCE_KNOWBASE          => __('Article de la base de connaissances', 'assetsign'),
           self::SOURCE_DOCUMENT          => __('Document GLPI', 'assetsign'),
           self::SOURCE_HANDOVER_TEMPLATE => __('Charte du gabarit d\'attribution par défaut (historique)', 'assetsign'),
       ];
   }

   public function getSource(): int {
       $source = (int) ($this->fields['content_source'] ?? self::SOURCE_TEXT);
       return array_key_exists($source, self::getSources()) ? $source : self::SOURCE_TEXT;
   }

   public function isHandoverTemplateSource(): bool {
       return $this->getSource() === self::SOURCE_HANDOVER_TEMPLATE;
   }

   /** Issue #558 : conditions particulières d'un type de matériel, et non charte informatique. */
   public function isSpecificTerms(): bool {
       return (string) ($this->fields['target_itemtype'] ?? '') !== '';
   }

   public function prepareInputForAdd($input) {
       $input = self::normalizeInput($input);
       $isTerms = array_key_exists('target', $input) || (string) ($input['target_itemtype'] ?? '') !== '';
      if (trim((string) ($input['name'] ?? '')) === '') {
         Session::addMessageAfterRedirect($isTerms ? __('Donnez un nom à ces conditions.', 'assetsign') : __('Donnez un nom à la charte.', 'assetsign'), false, ERROR);
         return false;
      }
      if ($isTerms) {
          $input = self::prepareTarget($input);
         if ($input === null) {
             return false;
         }
      }
       $input['revision'] = (string) ($input['revision'] ?? '') !== '' ? $input['revision'] : '1';
       $input['revision_date'] ??= date('Y-m-d');
       return $this->checkSourceTarget($input) && self::checkManager($input, 0) ? self::checkScope($input, []) : false;
   }

   /**
    * Issue #558 : type de matériel visé, contrôlé par liste blanche. Un seul jeu de conditions par
    * cible et par entité : au-delà, le choix du texte de la fiche serait arbitraire.
    *
    * @param array<string, mixed> $input
    * @return array<string, mixed>|null null si la cible est refusée
    */
   private static function prepareTarget(array $input): ?array {
       $target = array_key_exists('target', $input)
           ? SpecificTerms::decodeTarget((string) $input['target'])
           : SpecificTerms::checkTarget((string) $input['target_itemtype'], (int) ($input['target_types_id'] ?? 0));
       unset($input['target']);
      if ($target === null) {
          Session::addMessageAfterRedirect(__('Choisissez le type de matériel concerné.', 'assetsign'), false, ERROR);
          return null;
      }
       $criteria = [
           'entities_id'     => (int) ($input['entities_id'] ?? 0),
           'target_itemtype' => $target['itemtype'],
           'target_types_id' => $target['types_id'],
       ];
       if (countElementsInTable(self::getTable(), $criteria) > 0) {
          Session::addMessageAfterRedirect(__('Cette entité a déjà des conditions pour ce type de matériel : modifiez-les.', 'assetsign'), false, ERROR);
          return null;
       }
       // Le texte complet doit figurer sur la fiche : toujours saisi ici, jamais un lien.
       return $criteria + ['content_source' => self::SOURCE_TEXT] + self::withoutFollowUp($input);
   }

   /**
    * Issue #590 : le suivi (responsable, prochaine révision, réglages de signature) est celui des
    * chartes informatiques, jamais des conditions particulières.
    *
    * @param array<string, mixed> $input
    * @return array<string, mixed>
    */
   private static function withoutFollowUp(array $input): array {
       return array_diff_key($input, array_flip([...CharterReview::FIELDS, ...CharterSchedule::FIELDS, ...CharterScope::FIELDS]));
   }

   /**
    * Issue #605 : au moins un groupe ou un profil quand le périmètre en demande.
    *
    * @param array<string, mixed> $input
    * @param array<string, mixed> $current
    * @return array<string, mixed>|false
    */
   private static function checkScope(array $input, array $current): array|false {
       $input = CharterScope::restrictInput($input, $current);
      if ($input === null) {
          Session::addMessageAfterRedirect(__('Choisissez au moins un groupe ou un profil parmi les personnes qui doivent signer.', 'assetsign'), false, ERROR);
          return false;
      }
       return $input;
   }

   /**
    * Issue #590 : le responsable choisi a un compte actif et habilité dans l'entité de la charte. Celui
    * déjà enregistré est gardé, même s'il ne l'est plus : l'écran le signale.
    *
    * @param array<string, mixed> $input
    */
   private static function checkManager(array $input, int $current): bool {
       $usersId = (int) ($input['users_id_manager'] ?? 0);
      if ($usersId <= 0 || $usersId === $current
           || Campaign::isEligibleManager($usersId, (int) ($input['entities_id'] ?? 0), !empty($input['is_recursive']))
       ) {
          return true;
      }
       Session::addMessageAfterRedirect(__('Cette personne ne peut pas être responsable : son compte doit être actif et habilité dans l\'entité de la charte.', 'assetsign'), false, ERROR);
       return false;
   }

   public function prepareInputForUpdate($input) {
       $input = self::normalizeInput($input);
       // La cible ne change pas : les fiches signées et leur suivi s'y rapportent.
       unset($input['target'], $input['target_itemtype'], $input['target_types_id']);
      if ($this->isSpecificTerms()) {
          unset($input['content_source']);
          $input = self::withoutFollowUp($input);
      }
      if (array_key_exists('name', $input) && trim((string) $input['name']) === '') {
         Session::addMessageAfterRedirect($this->isSpecificTerms() ? __('Donnez un nom à ces conditions.', 'assetsign') : __('Donnez un nom à la charte.', 'assetsign'), false, ERROR);
         return false;
      }
      if (array_key_exists('revision', $input) && $input['revision'] === '') {
         unset($input['revision']);
      }
      if (!$this->checkSourceTarget($input + $this->fields)
           || !self::checkManager($input + $this->fields, (int) ($this->fields['users_id_manager'] ?? 0))
       ) {
          return false;
      }
      if (array_key_exists('is_active', $input) && empty($input['is_active']) && !empty($this->fields['is_active']) && $this->isKeptByTemplates()) {
          return false;
      }
      if (CharterReview::mustRearm($input, $this->fields)) {
          $input['review_alert'] = 0;
      }
       return self::checkScope($input, $this->fields);
   }

   /**
    * Nettoie la saisie : source connue, révision coupée, date valide, identifiants entiers.
    *
    * @param array<string, mixed> $input
    * @return array<string, mixed>
    */
   public static function normalizeInput(array $input): array {
       $input = CharterScope::normalizeInput(CharterSchedule::normalizeInput(CharterReview::normalizeInput($input)));
      if (array_key_exists('name', $input)) {
          $input['name'] = mb_substr(trim((string) $input['name']), 0, 255);
      }
      if (array_key_exists('content_source', $input)) {
          $source = (int) $input['content_source'];
          $input['content_source'] = array_key_exists($source, self::getSources()) ? $source : self::SOURCE_TEXT;
      }
      if (array_key_exists('revision', $input)) {
          $input['revision'] = mb_substr(trim((string) $input['revision']), 0, self::REVISION_MAX_LENGTH);
      }
      if (array_key_exists('revision_date', $input)) {
          $date = trim((string) $input['revision_date']);
          $parsed = \DateTime::createFromFormat('!Y-m-d', $date);
          $input['revision_date'] = $parsed !== false && $parsed->format('Y-m-d') === $date ? $date : date('Y-m-d');
      }
      foreach (['knowbaseitems_id', 'documents_id', 'entities_id'] as $key) {
         if (array_key_exists($key, $input)) {
             $input[$key] = max(0, (int) $input[$key]);
         }
      }
      foreach (['is_active', 'is_recursive'] as $key) {
         if (array_key_exists($key, $input)) {
             $input[$key] = empty($input[$key]) ? 0 : 1;
         }
      }
       return $input;
   }

   /**
    * Un article ou un document doit être choisi quand il est la source du contenu.
    *
    * @param array<string, mixed> $input
    */
   private function checkSourceTarget(array $input): bool {
       $source = (int) ($input['content_source'] ?? self::SOURCE_TEXT);
      if ($source === self::SOURCE_KNOWBASE && (int) ($input['knowbaseitems_id'] ?? 0) <= 0) {
          Session::addMessageAfterRedirect(__('Choisissez l\'article de la base de connaissances de la charte.', 'assetsign'), false, ERROR);
          return false;
      }
      if ($source === self::SOURCE_DOCUMENT && (int) ($input['documents_id'] ?? 0) <= 0) {
          Session::addMessageAfterRedirect(__('Choisissez le document GLPI de la charte.', 'assetsign'), false, ERROR);
          return false;
      }
       return true;
   }

   /**
    * Une charte déjà diffusée par une campagne n'est pas supprimée (preuves de signature) : elle se
    * désactive.
    */
   public function pre_deleteItem() {
      if ($this->isSpecificTerms() && SpecificTerms::isUsed($this->getID())) {
          Session::addMessageAfterRedirect(__('Des fiches portent déjà ces conditions : désactivez-les plutôt que de les supprimer.', 'assetsign'), false, ERROR);
          return false;
      }
      if (countElementsInTable(Campaign::getTable(), ['plugin_assetsign_charters_id' => $this->getID()]) > 0) {
          Session::addMessageAfterRedirect(__('Cette charte a déjà été diffusée : désactivez-la plutôt que de la supprimer, ses signatures restent des preuves.', 'assetsign'), false, ERROR);
          return false;
      }
       return !$this->isKeptByTemplates();
   }

   /**
    * Issue #622 : une charte choisie dans un gabarit reste active, sinon ses fiches partiraient sans elle.
    * Le message nomme les gabarits à modifier d'abord.
    */
   private function isKeptByTemplates(): bool {
       $names = Template::namesUsingCharter($this->getID());
      if ($names === []) {
          return false;
      }
       Session::addMessageAfterRedirect(htmlescape(sprintf(
           __('Cette charte est choisie dans des gabarits d\'attribution : %s. Choisissez-y d\'abord une autre charte.', 'assetsign'),
           implode(', ', $names)
       )), false, ERROR);
       return true;
   }

   /**
    * Contenu de la charte tel qu'il est figé dans une campagne : HTML assaini, chaîne vide si la
    * charte n'a pas de contenu. Pour la charte historique, le contenu dépend de l'entité
    * ($contextEntityId), comme avant (gabarit par défaut et lien de l'entité).
    */
   public function getContentHtml(int $contextEntityId): string {
       return match ($this->getSource()) {
           self::SOURCE_HANDOVER_TEMPLATE => Campaign::getCharterContent($contextEntityId),
           self::SOURCE_KNOWBASE          => $this->knowbaseSnapshot(),
           self::SOURCE_DOCUMENT          => $this->documentSnapshot(),
           default                        => trim((string) ($this->fields['content'] ?? '')) === ''
               ? ''
               : RichText::getSafeHtml((string) $this->fields['content']),
       };
   }

   public function getContentHash(int $contextEntityId): string {
       return CampaignLogic::charterHash($this->getContentHtml($contextEntityId));
   }

   /**
    * Issue #622 : empreinte vérifiable de la version en vigueur, imprimée sur les fiches : celle du
    * fichier pour un document GLPI, celle du contenu sinon. Vide si le contenu est introuvable.
    *
    * @return array{algorithm: string, hash: string}
    */
   public function getFingerprint(int $contextEntityId): array {
       return $this->getSource() === self::SOURCE_DOCUMENT
           ? ['algorithm' => 'SHA-1', 'hash' => (string) ($this->getDocument()?->fields['sha1sum'] ?? '')]
           : ['algorithm' => 'SHA-256', 'hash' => $this->getContentHash($contextEntityId)];
   }

   /** Issue #622 : nom du fichier du document GLPI, chaîne vide pour une autre source. */
   public function getFilename(): string {
       return $this->getSource() === self::SOURCE_DOCUMENT ? (string) ($this->getDocument()?->fields['filename'] ?? '') : '';
   }

   /**
    * Issue #622 : adresse complète de l'article ou du document dans GLPI, pour un PDF lu hors de GLPI.
    * Chaîne vide pour un texte. Les droits de GLPI s'appliquent à l'ouverture.
    */
   public function getAbsoluteUrl(): string {
       global $CFG_GLPI;

       $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
       return match (true) {
           $this->getSource() === self::SOURCE_KNOWBASE && $this->getKnowbaseItem() !== null =>
               $base . '/front/knowbaseitem.form.php?id=' . (int) $this->fields['knowbaseitems_id'],
           $this->getSource() === self::SOURCE_DOCUMENT && $this->getDocument() !== null =>
               $base . '/front/document.send.php?docid=' . (int) $this->fields['documents_id'],
           default => '',
       };
   }

   /** Clé de la version en vigueur : révision et empreinte du contenu. */
   public function getVersionKey(int $contextEntityId): string {
       return CampaignLogic::versionKey((string) ($this->fields['revision'] ?? ''), $this->getContentHash($contextEntityId));
   }

   public function isConfigured(int $contextEntityId): bool {
       return $this->getContentHtml($contextEntityId) !== '';
   }

   private function getKnowbaseItem(): ?KnowbaseItem {
       $item = new KnowbaseItem();
       $id = (int) ($this->fields['knowbaseitems_id'] ?? 0);
       return $id > 0 && $item->getFromDB($id) ? $item : null;
   }

   private function getDocument(): ?Document {
       $document = new Document();
       $id = (int) ($this->fields['documents_id'] ?? 0);
       return $id > 0 && $document->getFromDB($id) ? $document : null;
   }

   /** Titre et texte de l'article, pour la preuve figée et l'empreinte (jamais montrés sans droit). */
   private function knowbaseSnapshot(): string {
       $item = $this->getKnowbaseItem();
      if ($item === null) {
          return '';
      }
       return RichText::getSafeHtml(
           TwigBlocks::content([TwigBlocks::p((string) $item->fields['name'])]) . (string) $item->fields['answer']
       );
   }

   /** Nom, fichier et empreinte du document : son contenu change, l'empreinte change. */
   private function documentSnapshot(): string {
       $document = $this->getDocument();
      if ($document === null) {
          return '';
      }
       return RichText::getSafeHtml(TwigBlocks::content([
           TwigBlocks::p(sprintf(
               __('Document %1$s (fichier %2$s, empreinte SHA-1 %3$s)', 'assetsign'),
               (string) $document->fields['name'],
               (string) $document->fields['filename'],
               (string) $document->fields['sha1sum']
           )),
       ]));
   }

   /**
    * L'utilisateur connecté peut-il lire le contenu de la charte ? Les droits de GLPI décident pour
    * un article (cibles, FAQ en interface simplifiée) et un document ; un texte saisi ici ou la
    * charte historique sont lisibles de toute personne concernée.
    */
   public function canViewContent(): bool {
       return match ($this->getSource()) {
           self::SOURCE_KNOWBASE => (bool) ($this->getKnowbaseItem()?->canViewItem() ?? false),
           self::SOURCE_DOCUMENT => (bool) ($this->getDocument()?->canViewFile() ?? false),
           default               => true,
       };
   }

   /**
    * Lien vers la charte pour l'utilisateur connecté : l'article ou le document dans GLPI, la page
    * de lecture du plugin sinon. Chaîne vide s'il n'a pas le droit de la lire.
    */
   public function getReadUrl(): string {
       global $CFG_GLPI;

      if (!$this->canViewContent()) {
          return '';
      }
       return match ($this->getSource()) {
           self::SOURCE_KNOWBASE => KnowbaseItem::getFormURLWithID((int) $this->fields['knowbaseitems_id']),
           self::SOURCE_DOCUMENT => $CFG_GLPI['root_doc'] . '/front/document.send.php?docid=' . (int) $this->fields['documents_id'],
           default               => SignedDocuments::charterReadUrl($this->getID()),
       };
   }

   /**
    * Ce que voit le lecteur d'une campagne (page de signature, consultation) : le texte figé, sauf
    * pour un article ou un document qu'il n'a pas le droit de lire dans GLPI.
    *
    * @return array{safe_html: string, read_url: string, can_view: bool, source: int}
    */
   public static function displayForCampaign(?Campaign $campaign): array {
       $snapshot = RichText::getSafeHtml((string) ($campaign?->fields['charter_content'] ?? ''));
       $charter = $campaign?->getCharter();
      if ($charter === null || in_array($charter->getSource(), [self::SOURCE_TEXT, self::SOURCE_HANDOVER_TEMPLATE], true)) {
          return ['safe_html' => $snapshot, 'read_url' => '', 'can_view' => true, 'source' => $charter?->getSource() ?? self::SOURCE_HANDOVER_TEMPLATE];
      }
       $canView = $charter->canViewContent();
       return [
           'safe_html' => $canView ? $snapshot : '',
           'read_url'  => $charter->getReadUrl(),
           'can_view'  => $canView,
           'source'    => $charter->getSource(),
       ];
   }

   /**
    * Chartes actives qui concernent une entité : celles de l'entité, et celles des entités parentes
    * diffusées aux sous-entités.
    *
    * @return list<self>
    */
   public static function forEntity(int $entitiesId): array {
       return self::findActive(getEntitiesRestrictCriteria(self::getTable(), '', [$entitiesId], true));
   }

   /**
    * Issue #558 : conditions particulières actives qui concernent une entité, avec le même héritage
    * que les chartes.
    *
    * @return list<self>
    */
   public static function termsForEntity(int $entitiesId): array {
       return self::findActive(getEntitiesRestrictCriteria(self::getTable(), '', [$entitiesId], true), true);
   }

   /**
    * Critère qui sépare les chartes informatiques des conditions particulières (issue #558).
    *
    * @return array<string, mixed>
    */
   private static function kindCriteria(bool $specificTerms): array {
       return ['target_itemtype' => $specificTerms ? ['<>', ''] : ''];
   }

   /**
    * Chartes actives qui concernent une personne : celles des entités de ses habilitations.
    *
    * @return list<self>
    */
   public static function forUser(int $usersId): array {
       $entities = array_values(array_map('intval', \Profile_User::getUserEntities($usersId, true)));
      if ($entities === []) {
          return [];
      }
       return self::findActive(getEntitiesRestrictCriteria(self::getTable(), '', $entities, true));
   }

   /**
    * @param array<int|string, mixed> $entityCriteria
    * @return list<self>
    */
   private static function findActive(array $entityCriteria, bool $specificTerms = false): array {
       global $DB;

       $charters = [];
      foreach ($DB->request([
              'FROM'  => self::getTable(),
              'WHERE' => ['is_active' => 1] + self::kindCriteria($specificTerms) + $entityCriteria,
              'ORDER' => ['name ASC', 'id ASC'],
          ]) as $row
      ) {
          $charter = new self();
          $charter->getFromResultSet($row);
          $charter->post_getFromDB();
          $charters[] = $charter;
      }
       return $charters;
   }

   /**
    * Charte utilisée quand aucune n'est précisée (renouvellement d'avant #517, appels existants) :
    * la charte historique qui concerne l'entité, sinon la première charte active. Null si aucune.
    */
   public static function defaultForEntity(int $entitiesId): ?self {
       $charters = self::forEntity($entitiesId);
      foreach ($charters as $charter) {
         if ($charter->isHandoverTemplateSource()) {
             return $charter;
         }
      }
       return $charters[0] ?? null;
   }

   /**
    * « Mes chartes informatiques » : chartes qui concernent la personne, avec sa signature de la
    * révision en vigueur, une signature à refaire, ou l'invitation à signer.
    *
    * @return list<array{id: int, name: string, revision: string, revision_date: string, state: string, signed_date: string, signed_revision: string, signed_attestation_id: int, sign_url: string, read_url: string}>
    */
   public static function statusForUser(int $usersId): array {
       $rows = [];
      foreach (self::forUser($usersId) as $charter) {
          $contextEntity = (int) $charter->fields['entities_id'];
         if (!$charter->isConfigured($contextEntity)) {
             continue;
         }
          $signed = Campaign::lastSignatureFor($usersId, $charter->getID());
          $pending = Campaign::pendingAttestationFor($usersId, $charter->getID());
         if ($signed !== null && $charter->isHandoverTemplateSource()) {
             // Charte historique : contenu de l'entité de la campagne signée.
             $contextEntity = $signed['entities_id'];
         }
          $current = $charter->getVersionKey($contextEntity);
          $state = match (true) {
              $pending !== null                             => self::STATE_PENDING,
              $signed !== null && $signed['key'] === $current => self::STATE_SIGNED,
              $signed !== null                              => self::STATE_OUTDATED,
              default                                       => self::STATE_TO_SIGN,
          };
          $rows[] = [
              'id'                    => $charter->getID(),
              'name'                  => (string) $charter->fields['name'],
              'revision'              => (string) $charter->fields['revision'],
              'revision_date'         => (string) ($charter->fields['revision_date'] ?? ''),
              'state'                 => $state,
              'signed_date'           => $signed['date'] ?? '',
              'signed_revision'       => $signed['revision'] ?? '',
              'signed_attestation_id' => $signed['attestation_id'] ?? 0,
              'sign_url'              => $pending?->getUrl() ?? '',
              'read_url'              => $charter->getReadUrl(),
          ];
      }
       return $rows;
   }

   /**
    * Signature à la demande depuis « Mes chartes informatiques » : attestation de la personne dans
    * la campagne permanente de la révision en vigueur (créée au premier besoin, sans date limite,
    * sans relance ni ticket). Aucune invitation n'est envoyée : la personne est déjà sur la page.
    *
    * @throws \RuntimeException charte inconnue, inactive, sans contenu, illisible pour la personne
    *                           (droits de GLPI) ou qui ne la concerne pas
    */
   public static function startSelfSignature(int $chartersId, int $usersId): Attestation {
       $charter = null;
      foreach (self::forUser($usersId) as $candidate) {
         if ($candidate->getID() === $chartersId) {
             $charter = $candidate;
         }
      }
       $entitiesId = (int) ($charter?->fields['entities_id'] ?? 0);
      if ($charter === null || !$charter->isConfigured($entitiesId)) {
          throw new \RuntimeException(__('Cette charte n\'est pas disponible à la signature.', 'assetsign'));
      }
      if (!$charter->canViewContent()) {
          // Article ou document que la personne ne peut pas lire dans GLPI : rien à signer.
          throw new \RuntimeException(__('Vous n\'avez pas accès au contenu de cette charte : contactez le service informatique.', 'assetsign'));
      }
       $pending = Campaign::pendingAttestationFor($usersId, $chartersId);
      if ($pending !== null) {
          return $pending;
      }
       $campaign = Campaign::onDemandCampaign($charter, $entitiesId);
       $attestation = new Attestation();
      if ($attestation->getFromDBByCrit(['plugin_assetsign_campaigns_id' => $campaign->getID(), 'users_id' => $usersId])) {
         if ($attestation->isAnswerable()) {
             return $attestation;
         }
          throw new \RuntimeException(__('Vous avez déjà signé cette révision de la charte.', 'assetsign'));
      }
       $id = $attestation->add([
           'plugin_assetsign_campaigns_id' => $campaign->getID(),
           'users_id'                      => $usersId,
           'entities_id'                   => $entitiesId,
           'status'                        => CampaignLogic::ATTESTATION_PENDING,
           'items'                         => '[]',
       ]);
      if (!$id || !$attestation->getFromDB((int) $id)) {
          throw new \RuntimeException(__('Cette charte n\'est pas disponible à la signature.', 'assetsign'));
      }
       return $attestation;
   }

   /**
    * Chartes de la page « Chartes » : celles de l'entité et de ses sous-entités, et celles des
    * entités parentes qui la concernent, avec leur nombre de signataires de la révision en vigueur.
    *
    * Issue #558 : avec $specificTerms, les conditions particulières, avec leur type de matériel.
    *
    * @return list<array{id: int, name: string, target: string, source: string, revision: string, revision_date: string, is_active: bool, is_recursive: bool, entity: string, configured: bool, signers: int, review: array{manager: string, manager_state: string, date: string, state: string}, compliance: array<string, mixed>|null}>
    */
   public static function listForConfig(int $entitiesId, bool $specificTerms = false): array {
       global $DB;

       $rows = [];
      foreach ($DB->request([
              'FROM'  => self::getTable(),
              // Chartes de l'entité, de ses sous-entités, et des entités parentes qui la concernent.
              'WHERE' => self::kindCriteria($specificTerms) + [
                  ['OR' => [
                      [self::getTable() . '.entities_id' => array_values(array_map('intval', getSonsOf('glpi_entities', $entitiesId)))],
                      getEntitiesRestrictCriteria(self::getTable(), '', [$entitiesId], true),
                  ]],
                  // Jamais une charte d'une entité à laquelle la session n'a pas accès.
                  getEntitiesRestrictCriteria(self::getTable(), '', '', true),
              ],
              'ORDER' => ['is_active DESC', 'name ASC', 'id ASC'],
          ]) as $row
      ) {
          $charter = new self();
          $charter->getFromResultSet($row);
          $rows[] = [
              'id'            => (int) $row['id'],
              'name'          => (string) $row['name'],
              'target'        => $specificTerms ? SpecificTerms::targetLabel((string) $row['target_itemtype'], (int) $row['target_types_id']) : '',
              'source'        => self::getSources()[$charter->getSource()],
              'revision'      => (string) $row['revision'],
              'revision_date' => (string) ($row['revision_date'] ?? ''),
              'is_active'     => (bool) $row['is_active'],
              'is_recursive'  => (bool) $row['is_recursive'],
              'entity'        => (string) \Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
              'configured'    => $charter->isConfigured((int) $row['entities_id']),
              'signers'       => Campaign::countCurrentSigners($charter),
              'review'        => CharterReview::display($row),
              // Issue #605 : null tant que les personnes qui doivent signer ne sont pas définies.
              'compliance'    => CharterCompliance::summary($charter),
          ];
      }
       return $rows;
   }

   /**
    * Formulaire d'une charte (ouvert depuis la page « Chartes ») ou de conditions particulières
    * (ouvert depuis la configuration).
    *
    * @param array<string, mixed> $options
    */
   public function showForm($ID, array $options = []): bool {
       global $CFG_GLPI;

       $isNew = $ID <= 0;
      if ($isNew) {
          $this->getEmpty();
          $this->fields['entities_id'] = (int) ($options['entities_id'] ?? Session::getActiveEntity());
          $this->fields['is_recursive'] = 1;
          $this->fields['is_active'] = 1;
          $this->fields['revision'] = '1';
          $this->fields['revision_date'] = date('Y-m-d');
      }
       $isTerms = $isNew ? !empty($options['specific_terms']) : $this->isSpecificTerms();
       $example = $isNew && $isTerms ? (string) ($options['example'] ?? '') : '';
      if ($example !== '') {
          $this->fields['name'] = SpecificTerms::getExamples()[$example] ?? '';
          $this->fields['content'] = SpecificTerms::getExampleHtml($example);
      }
       $entitiesId = (int) $this->fields['entities_id'];
       $configured = !$isNew && $this->isConfigured($entitiesId);
       $formUrl = $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/charter.form.php';
       TemplateRenderer::getInstance()->display($isTerms ? '@assetsign/specific_terms_form.html.twig' : '@assetsign/charter_form.html.twig', [
           'item'              => $this->fields,
           // Issue #558 : conditions particulières d'un type de matériel.
           'target_choices'    => $isTerms && $isNew ? SpecificTerms::getTargetChoices() : [],
           'target_label'      => $isTerms && !$isNew
               ? SpecificTerms::targetLabel((string) $this->fields['target_itemtype'], (int) $this->fields['target_types_id'])
               : '',
           'examples'          => $isTerms && $isNew ? SpecificTerms::getExamples() : [],
           'example'           => $example,
           'example_url'       => $formUrl . '?specific_terms=1&entities_id=' . $entitiesId . '&example=',
           'is_new'            => $isNew,
           'sources'           => self::getSources(),
           'source'            => $this->getSource(),
           'can_edit'          => $isNew ? self::canCreate() : $this->can($ID, UPDATE),
           'can_purge'         => !$isNew && $this->can($ID, PURGE),
           // Issue #590 : responsable, prochaine révision et réglages propres à la charte.
           'review'            => CharterReview::display($this->fields),
           'review_soon_days'  => CharterReview::SOON_DAYS,
           'schedule'          => CharterSchedule::formData($this),
           // Issue #605 : personnes qui doivent signer et conformité globale.
           'scope'             => $isTerms ? null : (new CharterScope($this->fields))->formData(),
           'compliance'        => $isNew || $isTerms ? null : CharterCompliance::summary($this),
           'manager_dropdown_safe_html' => $isTerms ? '' : (string) \User::dropdown([
               'name'        => 'users_id_manager',
               'value'       => (int) ($this->fields['users_id_manager'] ?? 0),
               'right'       => 'all',
               'entity'      => $entitiesId,
               'entity_sons' => !empty($this->fields['is_recursive']),
               'width'       => '100%',
               'rand'        => 590,
               'display'     => false,
           ]),
           'entity_name'       => \Dropdown::getDropdownName('glpi_entities', $entitiesId),
           'knowbase_dropdown' => KnowbaseItem::dropdown([
               'name'    => 'knowbaseitems_id',
               'value'   => (int) ($this->fields['knowbaseitems_id'] ?? 0),
               'display' => false,
               'rand'    => random_int(1, mt_getrandmax()),
           ]),
           'document_dropdown' => Document::dropdown([
               'name'    => 'documents_id',
               'value'   => (int) ($this->fields['documents_id'] ?? 0),
               'entity'  => $entitiesId,
               'display' => false,
           ]),
           'configured'        => $configured,
           'content_changed'   => $configured && Campaign::contentChangedSinceRevision($this, $entitiesId),
           'outdated_signers'  => $configured ? count(Campaign::outdatedSignerIds($entitiesId, $this)) : 0,
           // L'historique se consulte depuis la page des campagnes (exploitation), pas depuis les réglages.
           'campaigns_label'   => Campaign::getTypeName(2),
           'back_url'          => self::getListUrl($isTerms, $entitiesId),
           'action'            => $formUrl,
       ]);
       return true;
   }

   /** Page d'où s'ouvre la fiche : la page « Chartes », ou la configuration pour des conditions particulières. */
   public static function getListUrl(bool $specificTerms, int $entitiesId): string {
       global $CFG_GLPI;

       return $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/'
           . ($specificTerms ? 'config.php?entities_id=' . $entitiesId . '#tab-handover' : 'charter.php');
   }

   /**
    * @return array{description: string}|array{}
    */
   public static function cronInfo(string $name): array {
       return $name === 'assetsignCharterReviews'
           ? ['description' => __('Prévient le responsable d\'une charte à l\'approche de sa prochaine révision, puis quand la date est dépassée', 'assetsign')]
           : [];
   }

   public static function cronAssetsignCharterReviews(CronTask $task): int {
       $count = CharterReview::sendReminders();
       $task->addVolume($count);
       return $count > 0 ? 1 : 0;
   }

   public static function install(Migration $migration): void {
       global $DB;

       $table = self::getTable();
      if ($DB->tableExists($table)) {
          // Issue #558 : conditions particulières ; les chartes existantes ne visent aucun matériel.
         if (!$DB->fieldExists($table, 'target_itemtype')) {
             $migration->addField($table, 'target_itemtype', "varchar(255) NOT NULL DEFAULT ''", ['after' => 'is_active']);
             $migration->addField($table, 'target_types_id', 'fkey', ['after' => 'target_itemtype']);
             $migration->addKey($table, 'target_itemtype');
             $migration->migrationOneTable($table);
         }
          // Issue #590 : -1 = réglage général, les chartes existantes ne changent pas.
         if (!$DB->fieldExists($table, 'users_id_manager')) {
             $migration->addField($table, 'users_id_manager', 'fkey', ['after' => 'revision_date']);
             $migration->addField($table, 'next_review_date', 'date', ['after' => 'users_id_manager']);
             $migration->addField($table, 'review_alert', 'tinyint NOT NULL DEFAULT 0', ['after' => 'next_review_date']);
             $migration->addField($table, 'renewal_months', 'smallint NOT NULL DEFAULT -1', ['after' => 'review_alert']);
             $migration->addField($table, 'deadline_days', 'smallint NOT NULL DEFAULT -1', ['after' => 'renewal_months']);
             $migration->addField($table, 'resign_on_change', 'tinyint NOT NULL DEFAULT -1', ['after' => 'deadline_days']);
             $migration->addKey($table, 'users_id_manager');
             $migration->migrationOneTable($table);
         }
          // Issue #605 : 0 = pas de périmètre, les chartes existantes ne changent pas.
         if (!$DB->fieldExists($table, 'signer_scope')) {
             $migration->addField($table, 'signer_scope', 'tinyint NOT NULL DEFAULT 0', ['after' => 'resign_on_change']);
             $migration->addField($table, 'signer_scope_ids', 'text', ['after' => 'signer_scope']);
             $migration->addField($table, 'signer_subgroups', 'tinyint NOT NULL DEFAULT 1', ['after' => 'signer_scope_ids']);
             $migration->migrationOneTable($table);
         }
          return;
      }
       $migration->displayMessage('Création de la table ' . $table);
       $DB->doQuery("CREATE TABLE `$table` (
             `id` int unsigned NOT NULL AUTO_INCREMENT,
             `name` varchar(255) NOT NULL DEFAULT '',
             `entities_id` int unsigned NOT NULL DEFAULT 0,
             `is_recursive` tinyint NOT NULL DEFAULT 1,
             `is_active` tinyint NOT NULL DEFAULT 1,
             `target_itemtype` varchar(255) NOT NULL DEFAULT '',
             `target_types_id` int unsigned NOT NULL DEFAULT 0,
             `content_source` tinyint NOT NULL DEFAULT 0,
             `content` longtext,
             `knowbaseitems_id` int unsigned NOT NULL DEFAULT 0,
             `documents_id` int unsigned NOT NULL DEFAULT 0,
             `revision` varchar(50) NOT NULL DEFAULT '1',
             `revision_date` date DEFAULT NULL,
             `users_id_manager` int unsigned NOT NULL DEFAULT 0,
             `next_review_date` date DEFAULT NULL,
             `review_alert` tinyint NOT NULL DEFAULT 0,
             `renewal_months` smallint NOT NULL DEFAULT -1,
             `deadline_days` smallint NOT NULL DEFAULT -1,
             `resign_on_change` tinyint NOT NULL DEFAULT -1,
             `signer_scope` tinyint NOT NULL DEFAULT 0,
             `signer_scope_ids` text,
             `signer_subgroups` tinyint NOT NULL DEFAULT 1,
             `date_creation` timestamp NULL DEFAULT NULL,
             `date_mod` timestamp NULL DEFAULT NULL,
             PRIMARY KEY (`id`),
             KEY `entities_id` (`entities_id`),
             KEY `is_active` (`is_active`),
             KEY `knowbaseitems_id` (`knowbaseitems_id`),
             KEY `documents_id` (`documents_id`),
             KEY `target_itemtype` (`target_itemtype`),
             KEY `users_id_manager` (`users_id_manager`)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

       self::migrateHistoricalCharters($migration);
   }

   /**
    * Migration (#517) : la charte unique d'avant devient la première charte, de source
    * « historique » (son contenu reste celui du gabarit d'attribution par défaut et du lien de la
    * Configuration). Une charte par entité qui a déjà lancé des campagnes de charte, sinon une
    * seule à la racine, diffusée aux sous-entités. Les campagnes existantes de l'entité, et donc
    * leurs signatures, deviennent la révision 1 de cette charte (Campaign::install() a ajouté les
    * colonnes juste avant). Sans campagne ni signature périodique réglée, la charte est créée
    * inactive : « Mes chartes informatiques » ne propose rien tant que l'administrateur ne l'a pas
    * activée.
    */
   public static function migrateHistoricalCharters(Migration $migration): void {
       global $DB;

       $campaigns = 'glpi_plugin_assetsign_campaigns';
       $firstByEntity = [];
      if ($DB->tableExists($campaigns) && $DB->fieldExists($campaigns, 'type')) {
          $where = ['type' => CampaignLogic::TYPE_CHARTER];
         if ($DB->fieldExists($campaigns, 'plugin_assetsign_charters_id')) {
             // Campagnes pas encore rattachées à une charte.
             $where['plugin_assetsign_charters_id'] = 0;
         }
         foreach ($DB->request([
                 'FROM'  => $campaigns,
                 'WHERE' => $where,
                 'ORDER' => 'date_creation ASC',
             ]) as $row
         ) {
             $firstByEntity[(int) $row['entities_id']] ??= substr((string) ($row['date_creation'] ?? ''), 0, 10);
         }
      }
       $inUse = $firstByEntity !== [];
      if (!$inUse && $DB->tableExists('glpi_plugin_assetsign_configs')) {
          $inUse = $DB->request([
              'FROM'  => 'glpi_plugin_assetsign_configs',
              'WHERE' => ['OR' => ['charter_campaign_enabled' => 1, 'charter_resign_on_change' => 1]],
          ])->count() > 0;
      }
      if ($firstByEntity === []) {
          $firstByEntity = [0 => date('Y-m-d')];
      }
      foreach ($firstByEntity as $entitiesId => $firstDate) {
          $DB->insert(self::getTable(), [
              'name'           => __('Charte informatique', 'assetsign'),
              'entities_id'    => $entitiesId,
              'is_recursive'   => 1,
              'is_active'      => $inUse ? 1 : 0,
              'content_source' => self::SOURCE_HANDOVER_TEMPLATE,
              'revision'       => '1',
              'revision_date'  => $firstDate !== '' ? $firstDate : date('Y-m-d'),
              'date_creation'  => date('Y-m-d H:i:s'),
              'date_mod'       => date('Y-m-d H:i:s'),
          ]);
          $chartersId = (int) $DB->insertId();
          // Campagnes de charte de l'entité, signatures comprises : révision 1 de cette charte.
         if ($chartersId > 0 && $DB->tableExists($campaigns) && $DB->fieldExists($campaigns, 'plugin_assetsign_charters_id')) {
             $DB->update($campaigns, [
                 'plugin_assetsign_charters_id' => $chartersId,
                 'charter_revision'             => '1',
             ], [
                 'type'                         => CampaignLogic::TYPE_CHARTER,
                 'entities_id'                  => $entitiesId,
                 'plugin_assetsign_charters_id' => 0,
             ]);
         }
      }
       $migration->displayMessage(sprintf('Charte informatique historique : %d charte(s) créée(s)', count($firstByEntity)));
   }
}
