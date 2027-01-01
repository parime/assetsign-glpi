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
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\QuerySubQuery;
use Glpi\RichText\RichText;
use GlpiPlugin\Assetsign\Pdf\PdfLanguage;
use GlpiPlugin\Assetsign\Pdf\PdfRenderingHelpers;
use Html;
use Migration;
use NotificationEvent;
use Session;
use Ticket;

/**
 * Issue #158 : campagne d'attestation annuelle de détention du matériel (inventaire
 * contradictoire, ISO 27001 A.5.9). Un administrateur fixe un périmètre (entité et ses
 * sous-entités, éventuellement des groupes et des profils, CampaignScope) et une date limite ; chaque personne
 * du périmètre qui détient au moins un matériel géré reçoit une Attestation (liste figée de son
 * matériel au lancement) à confirmer en signant, ou sur laquelle signaler un écart.
 *
 * Issue #204 : même mécanisme pour la charte informatique (type CampaignLogic::TYPE_CHARTER,
 * ISO 27001 A.5.10 et A.6.3) : chaque personne du périmètre signe la charte figée au lancement ;
 * à l'échéance, un ticket liste les non-signataires (aucun compte n'est bloqué). Renouvellement
 * automatique paramétrable par entité (Configuration, tâche planifiée assetsignCampaigns).
 *
 * Issue #670 : même mécanisme pour confirmer son bureau d'appartenance (type CampaignLogic::TYPE_OFFICE),
 * par une réponse datée, sans signature (OfficeConfirmation).
 *
 * Suivi : taux de réponse, écarts, non-répondants, relances automatiques jusqu'à la date limite
 * (tâche planifiée assetsignCampaigns), export CSV et PDF de la campagne comme preuve d'audit.
 */
class Campaign extends Compat\Base\CampaignBase
{
   use PdfRenderingHelpers;

   public const RIGHTNAME = Profile::RIGHT_ASSETSIGN;

   /** Issue #573 : filtre de la liste par statut. */
   public const FILTER_OPEN   = 'open';
   public const FILTER_LATE   = 'late';
   public const FILTER_CLOSED = 'closed';

   /**
    * Rapport PDF de la campagne (preuve d'audit A.5.9) : synthèse et détail par personne.
    */
   public function renderReportPdf(): string {
       $config = Config::getForEntity((int) $this->fields['entities_id']);
       $lines = $this->getReportLines();
       $html = TemplateRenderer::getInstance()->render('@assetsign/pdf/campaign_report.html.twig', [
           'html_lang'     => PdfLanguage::htmlLang(),
           'company_name'=> (string) ($config->fields['company_name'] ?? ''),
           // Issue #481 : logo de l'entité (ou imposé par une entité parente), absent jusqu'ici.
           'logo_data_uri'   => $this->getLogoDataUri((int) $this->fields['entities_id']),
           'campaign'      => $this->fields,
           'stats'         => $this->getStats(),
           'lines'         => $lines,
           'audience'      => $this->audienceSummary(),
           'office'        => $this->isOffice() ? OfficeConfirmation::summary($lines) : null,
           'status_labels' => Attestation::getStatusLabels(),
           'gap_labels'    => Attestation::getGapLabels(),
           'generated_at'  => Html::convDateTime(date('Y-m-d H:i:s')),
           // Issue #274 : en-tete de maitrise documentaire (null si desactive pour l'entite).
           'doc_header'    => Pdf\DocumentControlHeader::forEntity((int) $this->fields['entities_id']),
       ]);
       return $this->renderPdf($html, false, Pdf\PdfMetadata::build(
           'Campagne d\'attestation - ' . (string) $this->fields['name'],
           (int) $this->fields['entities_id']
       ));
   }

   public static function getTypeName($nb = 0): string {
       return _n('Campagne d\'attestation', 'Campagnes d\'attestation', $nb, 'assetsign');
   }

   public static function getIcon(): string {
       return 'ti ti-clipboard-check';
   }

   /**
    * Issue #636 : groupes et profils contrôlés sur tous les chemins de création (page, API). launch() les
    * a déjà contrôlés.
    *
    * @param array<string, mixed> $input
    * @return array<string, mixed>|false
    */
   public function prepareInputForAdd($input) {
       $scope = $input[CampaignScope::COLUMN] ?? null;
      try {
         if (!$scope instanceof CampaignScope) {
             $scope = CampaignScope::fromInput(CampaignScope::decode($scope) + $input, (int) ($input['entities_id'] ?? 0));
         }
          // Issue #696 : responsables contrôlés aussi pour une campagne créée par l'API.
          $managers = CampaignManagers::fromInput($input[CampaignManagers::INPUT] ?? 0);
          CampaignManagers::assertEligible($managers, (int) ($input['entities_id'] ?? 0), !empty($input['is_recursive'] ?? 1));
      } catch (\RuntimeException $e) {
          Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
          return false;
      }
       unset($input[CampaignManagers::INPUT], $input['managers']);
       return [CampaignScope::COLUMN => $scope->toJson(), '_managers' => $managers] + $input;
   }

   /** Issue #696 : responsables lus avec la campagne, par l'API aussi. */
   public function post_getFromDB(): void {
       parent::post_getFromDB();
       $this->fields['managers'] = $this->managerIds();
   }

   public function post_addItem(): void {
       parent::post_addItem();
       CampaignManagers::replace($this->getID(), $this->input['_managers'] ?? [], false);
   }

   /**
    * Issue #636 : la sélection est fixée au lancement. Issue #696 : les responsables ont leur table ; une
    * modification par l'API suit les mêmes règles que la page de la campagne.
    *
    * @param array<string, mixed> $input
    * @return array<string, mixed>|false
    */
   public function prepareInputForUpdate($input) {
       unset($input[CampaignScope::COLUMN], $input['managers']);
      if (array_key_exists(CampaignManagers::INPUT, $input)) {
         try {
             $this->setManagers(CampaignManagers::fromInput($input[CampaignManagers::INPUT]));
         } catch (\RuntimeException $e) {
             Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
             return false;
         }
          unset($input[CampaignManagers::INPUT]);
      }
       return $input;
   }

   /**
    * Issue #573 : la suppression a son propre droit (le droit des fiches permet de lancer et de
    * suivre une campagne, pas d'en détruire les réponses). L'entité est vérifiée par can().
    */
   public static function canPurge(): bool {
       return (bool) Session::haveRight(Profile::RIGHT_CAMPAIGN, PURGE);
   }

   public static function canDelete(): bool {
       return self::canPurge();
   }

   /**
    * Issue #573 : ce qu'une suppression emporterait.
    *
    * @return array{signed: int, discrepancy: int, answers: int}
    */
   public function getDeletionImpact(): array {
       $stats = $this->getStats();
       return ['signed' => $stats['confirmed'], 'discrepancy' => $stats['discrepancy'], 'answers' => $stats['responded']];
   }

   /**
    * Issue #573 : une campagne qui a des réponses n'est supprimée qu'avec une confirmation explicite
    * (`_confirm_answers`), quel que soit le chemin (écran, API, action de masse).
    */
   public function pre_deleteItem(): bool {
      if ($this->getDeletionImpact()['answers'] > 0 && empty($this->input['_confirm_answers'])) {
          Session::addMessageAfterRedirect(htmlescape(__('Cette campagne contient des réponses : cochez la case de confirmation pour la supprimer.', 'assetsign')), false, ERROR);
          return false;
      }
       return true;
   }

   /**
    * Issue #573 : supprime les attestations de la campagne. Les PDF signés ne sont jamais détruits :
    * ils restent dans les documents de GLPI, liés à la fiche de la personne, et leur empreinte, qui
    * n'existait que dans l'attestation, est notée dans leur commentaire.
    */
   public function cleanDBonPurge(): void {
       $impact = $this->getDeletionImpact();
       CampaignQueue::clear($this->getID());
       CampaignManagers::clear($this->getID());
      foreach ($this->getAttestations() as $row) {
          $document = new \Document();
         if ((int) $row['documents_id'] > 0 && $document->getFromDB((int) $row['documents_id'])) {
             $note = sprintf(
                 __('Campagne « %1$s » supprimée le %2$s. Empreinte SHA-256 du PDF signé : %3$s', 'assetsign'),
                 $this->fields['name'],
                 Html::convDate(date('Y-m-d')),
                 $row['signature_hash']
             );
             $document->update([
                 'id'      => $document->getID(),
                 'comment' => trim((string) ($document->fields['comment'] ?? '') . "\n" . $note),
             ]);
         }
          (new \Document_Item())->deleteByCriteria(['itemtype' => Attestation::class, 'items_id' => (int) $row['id']], true);
          (new Attestation())->delete(['id' => (int) $row['id'], '_no_message' => true], true);
      }
       (new \Log())->deleteByCriteria(['itemtype' => self::class, 'items_id' => $this->getID()]);
       $this->logAction(sprintf('supprimée (%d réponse(s) signée(s), %d écart(s))', $impact['signed'], $impact['discrepancy']));
   }

   /** Trace dans les journaux de GLPI : qui a supprimé ou clôturé quelle campagne. */
   private function logAction(string $action): void {
       \Glpi\Event::log((int) $this->fields['entities_id'], 'entity', 4, 'setup', sprintf(
           'AssetSign, campagne n° %d « %s » %s par %s',
           $this->getID(),
           (string) $this->fields['name'],
           $action,
           (string) ($_SESSION['glpiname'] ?? '')
       ));
   }

   /** @return array<string, string> filtre par statut de la liste (issue #573) */
   public static function getStatusFilters(): array {
       return [
           self::FILTER_OPEN   => __('Ouvertes', 'assetsign'),
           self::FILTER_LATE   => __('Ouvertes, date limite dépassée', 'assetsign'),
           self::FILTER_CLOSED => __('Clôturées', 'assetsign'),
       ];
   }

   /**
    * Issue #573 : campagnes visibles de la session, filtrées par statut, texte du nom et responsable.
    * Une valeur de filtre inconnue est ignorée.
    *
    * @param array{status?: string, name?: string, users_id_manager?: int} $filters
    * @return list<self>
    */
   public static function findVisible(array $filters = []): array {
       global $DB;

       $table = self::getTable();
       $where = getEntitiesRestrictCriteria($table, '', '', true);
       $status = $filters['status'] ?? '';
      if ($status === self::FILTER_CLOSED) {
          $where['status'] = CampaignLogic::CAMPAIGN_CLOSED;
      } else if ($status === self::FILTER_OPEN || $status === self::FILTER_LATE) {
          $where['status'] = CampaignLogic::CAMPAIGN_OPEN;
      }
      if ($status === self::FILTER_LATE) {
          $where[] = ['date_deadline' => ['<', date('Y-m-d')]];
      }
       $name = trim($filters['name'] ?? '');
      if ($name !== '') {
          $where[] = ['name' => ['LIKE', '%' . addcslashes($name, '%_\\') . '%']];
      }
      if (($filters['users_id_manager'] ?? 0) > 0) {
          $where[] = ['id' => new QuerySubQuery([
              'SELECT' => 'plugin_assetsign_campaigns_id',
              'FROM'   => CampaignManagers::TABLE,
              'WHERE'  => ['users_id' => (int) $filters['users_id_manager']],
          ])];
      }

       $campaigns = [];
      foreach ($DB->request(['FROM' => $table, 'WHERE' => $where, 'ORDER' => 'date_creation DESC']) as $row) {
          $campaign = new self();
          $campaign->fields = $row;
          $campaigns[] = $campaign;
      }
       return $campaigns;
   }

   /** @return array<int, string> responsables des campagnes visibles, pour le filtre de la liste */
   public static function getVisibleManagers(): array {
       $visible = array_map(static fn (self $campaign): int => $campaign->getID(), self::findVisible());
       $ids = array_values(array_unique(array_merge(...array_values(CampaignManagers::ofAll($visible)))));
       $managers = array_combine($ids, CampaignManagers::names($ids));
       asort($managers);
       return $managers;
   }

   /**
    * Issue #573 : réglages choisis au lancement, montrés en lecture seule sur la page de la campagne.
    *
    * @return list<array{label: string, value: string}>
    */
   public function getConfigurationSummary(): array {
       $fields = $this->fields;
       $launchedBy = (int) $fields['users_id'];
       return [
           ['label' => __('Type de campagne', 'assetsign'), 'value' => match (true) {
               $this->isTerms()   => __('Signature de conditions particulières', 'assetsign'),
               $this->isCharter() => __('Signature de la charte informatique', 'assetsign'),
               $this->isOffice()  => __('Confirmation du bureau d\'appartenance', 'assetsign'),
               default            => __('Attestation de détention du matériel', 'assetsign'),
           }],
           ['label' => __('Entité', 'assetsign'), 'value' => (string) \Dropdown::getDropdownName('glpi_entities', (int) $fields['entities_id'])],
           ['label' => __('Sous-entités', 'assetsign'), 'value' => !empty($fields['is_recursive']) ? __('Incluses', 'assetsign') : __('Non incluses', 'assetsign')],
           ...$this->audienceSummary(),
           ['label' => __('Date limite', 'assetsign'), 'value' => (string) ($fields['date_deadline'] ? Html::convDate($fields['date_deadline']) : __('Aucune', 'assetsign'))],
           ['label' => __('Lancée le', 'assetsign'), 'value' => (string) Html::convDateTime($fields['date_creation'])],
           ['label' => __('Lancée par', 'assetsign'), 'value' => $launchedBy > 0 ? getUserName($launchedBy) : __('Tâche automatique', 'assetsign')],
       ];
   }

   /**
    * À qui la campagne s'adresse, pour sa page et son rapport PDF.
    *
    * @return list<array{label: string, value: string}>
    */
   private function audienceSummary(): array {
      if ((int) $this->fields['resign_scope'] === CampaignLogic::SCOPE_SELECTION) {
          return [['label' => __('Personnes', 'assetsign'), 'value' => __('Choisies dans la conformité de la charte', 'assetsign')]];
      }
      try {
          return CampaignScope::fromCampaign($this->fields)->summary();
      } catch (\RuntimeException $e) {
          return [['label' => __('Personnes', 'assetsign'), 'value' => $e->getMessage()]];
      }
   }

   /**
    * Issue #696 : liste à choix multiple de GLPI pour choisir les responsables.
    *
    * @param list<int> $usersIds responsables déjà nommés
    */
   public static function managersDropdown(array $usersIds, int $entitiesId, bool $isRecursive, int $rand): string {
       return (string) \User::dropdown([
           'name'        => CampaignManagers::INPUT . '[]',
           'multiple'    => true,
           'value'       => $usersIds,
           'right'       => 'all',
           'entity'      => $entitiesId,
           'entity_sons' => $isRecursive,
           'width'       => '100%',
           'rand'        => $rand,
           'aria_label'  => __('Responsables de la campagne', 'assetsign'),
           'display'     => false,
       ]);
   }

   /**
    * Issue #573 : une personne peut être responsable d'une campagne si son compte est actif et a une
    * habilitation dans le périmètre (entité, sous-entités si la campagne les inclut, ou entité
    * parente avec une habilitation récursive).
    */
   public static function isEligibleManager(int $usersId, int $entitiesId, bool $isRecursive): bool {
       return $usersId > 0 && self::memberIds($entitiesId, $isRecursive, $usersId) !== [];
   }

   /**
    * Issue #605 : comptes actifs habilités dans une de ces entités, ou dans une entité parente avec une
    * habilitation récursive. Une ligne par personne.
    *
    * @param list<int> $entities
    * @return array<string, mixed> critères de $DB->request()
    */
   public static function memberCriteria(array $entities): array {
       return [
           'SELECT'     => ['glpi_users.id'],
           'DISTINCT'   => true,
           'FROM'       => 'glpi_users',
           'INNER JOIN' => [
               'glpi_profiles_users' => ['FKEY' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id']],
           ],
           'WHERE'      => [
               'glpi_users.is_active'  => 1,
               'glpi_users.is_deleted' => 0,
               self::authorizationCriteria($entities),
           ],
       ];
   }

   /**
    * Habilitation valable dans une de ces entités : donnée là, ou récursive dans une entité parente.
    *
    * @param list<int> $entities
    * @return array<string, mixed> critères sur glpi_profiles_users
    */
   public static function authorizationCriteria(array $entities): array {
       $or = [['glpi_profiles_users.entities_id' => $entities]];
       $ancestors = array_values(array_map('intval', getAncestorsOf('glpi_entities', array_combine($entities, $entities))));
      if ($ancestors !== []) {
          $or[] = ['glpi_profiles_users.entities_id' => $ancestors, 'glpi_profiles_users.is_recursive' => 1];
      }
       return ['OR' => $or];
   }

   /** @return list<int> personnes de memberCriteria() pour une entité, ou une seule d'entre elles */
   public static function memberIds(int $entitiesId, bool $isRecursive, int $usersId = 0): array {
       global $DB;

       $criteria = self::memberCriteria($isRecursive ? array_values(array_map('intval', getSonsOf('glpi_entities', $entitiesId))) : [$entitiesId]);
      if ($usersId > 0) {
          $criteria['WHERE']['glpi_users.id'] = $usersId;
      }
       return array_map('intval', array_column(iterator_to_array($DB->request($criteria), false), 'id'));
   }

   /** @return list<int> responsables de la campagne (issue #696) */
   public function managerIds(): array {
       return CampaignManagers::of($this->getID());
   }

   /**
    * Issues #573 et #696 : choisit les responsables d'une campagne ouverte ; une liste vide les retire tous.
    * Un responsable déjà nommé qui a perdu son accès peut rester dans la liste : il n'y gagne rien, et les
    * autres se changent sans avoir à le retirer.
    *
    * @param list<int> $usersIds
    * @throws \RuntimeException campagne clôturée ou permanente, personne ajoutée hors du périmètre
    */
   public function setManagers(array $usersIds): void {
      if (!$this->isOpen() || $this->isOnDemand()) {
          throw new \RuntimeException(__('Les responsables de cette campagne ne peuvent plus être modifiés.', 'assetsign'));
      }
       $added = array_values(array_diff($usersIds, $this->managerIds()));
       CampaignManagers::assertEligible($added, (int) $this->fields['entities_id'], !empty($this->fields['is_recursive']));
       CampaignManagers::replace($this->getID(), $usersIds);
       $this->fields['managers'] = $this->managerIds();
   }

   /**
    * Issue #573 : la personne suit cette campagne en libre-service : elle en est responsable et
    * reste habilitée dans son périmètre (vérifié à chaque accès, pas seulement à la nomination).
    */
   public function canBeFollowedBy(int $usersId): bool {
       return $usersId > 0
           && in_array($usersId, $this->managerIds(), true)
           && self::isEligibleManager($usersId, (int) $this->fields['entities_id'], !empty($this->fields['is_recursive']));
   }

   /**
    * @return list<self> campagnes dont la personne est responsable, les ouvertes d'abord
    */
   public static function managedBy(int $usersId): array {
       global $DB;

       $campaigns = [];
      if ($usersId <= 0) {
          return $campaigns;
      }
      foreach ($DB->request([
              'FROM'  => self::getTable(),
              'WHERE' => ['id' => new QuerySubQuery([
                  'SELECT' => 'plugin_assetsign_campaigns_id',
                  'FROM'   => CampaignManagers::TABLE,
                  'WHERE'  => ['users_id' => $usersId],
              ])],
              'ORDER' => ['status ASC', 'date_creation DESC'],
          ]) as $row
      ) {
          $campaign = new self();
          $campaign->fields = $row;
         if ($campaign->canBeFollowedBy($usersId)) {
             $campaigns[] = $campaign;
         }
      }
       return $campaigns;
   }

   public function canBeClosedByManager(): bool {
       $stats = $this->getStats();
       // Issue #633 : une personne pas encore invitée n'a pas répondu.
       $pending = $stats['pending'] + CampaignQueue::remaining($this->getID(), CampaignQueue::KIND_INVITE);
       return !$this->isOnDemand()
           && CampaignLogic::managerCanClose($this->isOpen(), $this->fields['date_deadline'], $stats['total'], $pending, time());
   }

   /**
    * Issue #573 : clôture par le responsable, depuis le libre-service.
    *
    * @throws \RuntimeException date limite non atteinte et réponses manquantes
    */
   public function closeAsManager(int $usersId): void {
      if (!$this->canBeFollowedBy($usersId) || !$this->canBeClosedByManager()) {
          throw new \RuntimeException(__('Vous pourrez clôturer cette campagne quand tout le monde aura répondu ou quand la date limite sera passée.', 'assetsign'));
      }
       $this->close();
   }

   /**
    * Lance une campagne : une attestation par personne du périmètre détenant du matériel, ou, pour
    * une campagne de charte (issue #204), par personne du périmètre, la charte en vigueur étant
    * figée dans la campagne au lancement.
    *
    * Issue #517 : `charters_id` choisit la charte (une de celles qui concernent l'entité) ; sans
    * elle, la charte historique de l'entité, comme avant. La révision et l'empreinte du contenu
    * sont figées avec le texte.
    *
    * Issue #558 : si `charters_id` désigne des conditions particulières, la campagne se limite
    * toujours aux détenteurs actuels qui ont signé une version précédente.
    *
    * Issue #605 : `users_ids` limite une campagne de charte à des personnes choisies. Elle peut alors
    * partir pendant une autre campagne de la même charte : à l'appelant d'écarter les personnes qui ont
    * déjà une demande en cours (CharterCompliance::selectableIds()).
    *
    * Issue #636 : `groups`, `profiles`, `excluded_groups` et `excluded_profiles` choisissent les personnes
    * (CampaignScope) ; sans eux, toutes celles de l'entité.
    *
    * @param array{name: string, entities_id: int, is_recursive: bool, groups?: mixed, profiles?: mixed, excluded_groups?: mixed, excluded_profiles?: mixed, date_deadline: string, type?: int, only_outdated?: bool, charters_id?: int, users_id_manager?: int|list<int>, users_ids?: list<int>} $input
    * @throws \RuntimeException campagne de charte sans charte configurée pour l'entité, ou responsable
    *   hors du périmètre (issue #573), ou groupe ou profil refusé (issue #636)
    */
   public static function launch(array $input): ?self {
       global $DB;

       ['fields' => $campaignInput, 'selected' => $selected, 'restrict_to' => $restrictTo] = self::prepareLaunch($input);
       $campaign = new self();

       // Issue #633 : la campagne et la liste des personnes à inviter sont écrites ensemble ; les
       // invitations partent ensuite par lots, le premier tout de suite.
       $DB->beginTransaction();
      try {
         $id = (int) $campaign->add($campaignInput);
         if ($id > 0 && $campaign->getFromDB($id)) {
            CampaignQueue::add($id, CampaignQueue::KIND_INVITE, $campaign->peopleToInvite($selected, $restrictTo));
         }
         $DB->commit();
      } catch (\Throwable $e) {
         $DB->rollBack();
         throw $e;
      }
      if ($id <= 0) {
         return null;
      }
       CampaignQueue::run(CampaignQueue::SECONDS_REQUEST, $id);

       return $campaign;
   }

   /**
    * Nombre de personnes qu'un lancement inviterait, sans rien enregistrer ni envoyer : mêmes contrôles,
    * même périmètre et même sélection que launch().
    *
    * @param array<string, mixed> $input comme pour launch()
    * @throws \RuntimeException le lancement serait refusé, pour la même raison
    */
   public static function countPeopleToInvite(array $input): int {
       ['fields' => $fields, 'selected' => $selected, 'restrict_to' => $restrictTo] = self::prepareLaunch($input);
       $campaign = new self();
       // Comme prepareInputForAdd() : la sélection est lue dans sa forme enregistrée.
       $campaign->fields = [CampaignScope::COLUMN => $fields[CampaignScope::COLUMN]->toJson()] + $fields;

       return count(array_unique($campaign->peopleToInvite($selected, $restrictTo)));
   }

   public static function audienceMessage(int $people): string {
       return $people === 0
           ? __('Aucune personne concernée par ces choix : personne ne serait invité.', 'assetsign')
           : sprintf(_n('%d personne concernée : elle sera invitée au lancement.', '%d personnes concernées : elles seront invitées au lancement.', $people, 'assetsign'), $people);
   }

   /**
    * Demande de signature d'une nouvelle version, aux seuls signataires d'une ancienne (issue #224).
    *
    * @return array{name: string, type: int, charters_id: int, only_outdated: bool, entities_id: int, is_recursive: bool, date_deadline: string}
    */
   public static function resignInput(int $entitiesId, int $chartersId): array {
       // Issue #590 : délai propre à la charte, sinon celui de la configuration.
       $deadlineDays = CharterSchedule::deadlineDays(self::resolveCharter($entitiesId, $chartersId), $entitiesId);

       return [
           'name'          => '',
           'type'          => CampaignLogic::TYPE_CHARTER,
           // Issue #517 : charte dont la nouvelle version est à signer.
           'charters_id'   => $chartersId,
           'only_outdated' => true,
           'entities_id'   => $entitiesId,
           'is_recursive'  => true,
           'date_deadline' => date('Y-m-d', strtotime('+' . $deadlineDays . ' days')),
       ];
   }

   /**
    * Contrôles d'un lancement, et ce qu'il enregistrerait.
    *
    * @param array<string, mixed> $input
    * @return array{fields: array<string, mixed>, selected: list<int>|null, restrict_to: array<int, int>|null}
    * @throws \RuntimeException
    */
   private static function prepareLaunch(array $input): array {
       $asked = (int) ($input['type'] ?? CampaignLogic::TYPE_HOLDING);
       $type = match (true) {
           in_array($asked, CampaignLogic::TEXT_TYPES, true) => CampaignLogic::TYPE_CHARTER,
           $asked === CampaignLogic::TYPE_OFFICE             => CampaignLogic::TYPE_OFFICE,
           default                                           => CampaignLogic::TYPE_HOLDING,
       };
      if ($type === CampaignLogic::TYPE_OFFICE && !FloorPlan::isEnabled((int) $input['entities_id'])) {
          throw new \RuntimeException(__('Activez d\'abord « Placer le matériel sur le plan des locaux » dans la configuration de cette entité.', 'assetsign'));
      }
       $managers = CampaignManagers::fromInput($input[CampaignManagers::INPUT] ?? 0);
       CampaignManagers::assertEligible($managers, (int) $input['entities_id'], (bool) $input['is_recursive']);
       $scope = CampaignScope::fromInput($input, (int) $input['entities_id']);
       $selected = null;
      if ($type === CampaignLogic::TYPE_CHARTER && isset($input['users_ids'])) {
          $selected = array_values(array_intersect(
              self::memberIds((int) $input['entities_id'], (bool) $input['is_recursive']),
              $input['users_ids']
          ));
         if ($selected === []) {
             throw new \RuntimeException(__('Aucune personne à inviter : celles que vous avez choisies sont en règle, ont déjà une demande en cours ou ne sont plus dans le périmètre.', 'assetsign'));
         }
      }
       $charter = '';
       $charterItem = null;
      if ($type === CampaignLogic::TYPE_CHARTER) {
          $charterItem = self::resolveCharter((int) $input['entities_id'], (int) ($input['charters_id'] ?? 0));
          $charter = $charterItem !== null
              ? $charterItem->getContentHtml((int) $input['entities_id'])
              : self::getCharterContent((int) $input['entities_id']);
         if ($charter === '') {
             throw new \RuntimeException($charterItem !== null && !$charterItem->isHandoverTemplateSource()
                 ? sprintf(__('La charte « %s » n\'a pas de contenu : complétez-la dans la Configuration, onglet Chartes informatiques.', 'assetsign'), $charterItem->fields['name'])
                 : __('Aucune charte informatique n\'est configurée pour cette entité : renseignez la charte du gabarit de remise par défaut ou le lien vers la charte dans la Configuration.', 'assetsign'));
         }
          // Deux campagnes de charte en cours sur la même entité : chacun devrait signer deux fois,
          // et le taux de signature (repris par grcmanager) ne suivrait que la plus récente.
          $running = $selected === null ? self::findRunningCharter((int) $input['entities_id'], $charterItem) : null;
         if ($running !== null) {
             throw new \RuntimeException(sprintf(
                 __('La campagne de charte « %s » est encore en cours pour cette entité : attendez sa date limite ou clôturez-la avant d\'en lancer une nouvelle.', 'assetsign'),
                 $running
             ));
         }
      }
       $isTerms = $charterItem?->isSpecificTerms() ?? false;
       // Issue #224 : re-signature d'une nouvelle version, limitee aux personnes dont la derniere
       // signature porte sur une ancienne version.
       $restrictTo = null;
      if ($type === CampaignLogic::TYPE_CHARTER && ($isTerms || !empty($input['only_outdated']))) {
          $restrictTo = array_flip(self::outdatedSignerIds((int) $input['entities_id'], $charterItem));
         if ($restrictTo === []) {
             throw $isTerms
                 ? new \RuntimeException(__('Aucun détenteur actuel n\'a signé une ancienne version de ces conditions : aucune nouvelle signature à demander.', 'assetsign'))
                 : new \RuntimeException(__('Personne n\'a signé une ancienne version de la charte : aucune re-signature à lancer.', 'assetsign'));
         }
      }
       $defaultName = $type === CampaignLogic::TYPE_CHARTER && $charterItem !== null && !$charterItem->isHandoverTemplateSource()
           ? sprintf(__('%1$s, révision %2$s', 'assetsign'), $charterItem->fields['name'], $charterItem->fields['revision'])
           : null;
       $defaultName ??= $type === CampaignLogic::TYPE_OFFICE
           ? sprintf(__('Confirmation du bureau %s', 'assetsign'), date('Y'))
           : null;
       $defaultName ??= $type === CampaignLogic::TYPE_CHARTER
           ? ($restrictTo !== null
               ? sprintf(__('Charte informatique, nouvelle version du %s', 'assetsign'), \Html::convDate(date('Y-m-d')))
               : sprintf(__('Charte informatique %s', 'assetsign'), date('Y')))
           : sprintf(__('Attestation de détention %s', 'assetsign'), date('Y'));

       $fields = [
           'name'            => trim($input['name']) !== '' ? trim($input['name']) : $defaultName,
           'type'            => $isTerms ? CampaignLogic::TYPE_TERMS : $type,
           'charter_content' => $charter,
           'charter_hash'    => CampaignLogic::charterHash($charter),
           'plugin_assetsign_charters_id' => $charterItem?->getID() ?? 0,
           'charter_revision'      => (string) ($charterItem?->fields['revision'] ?? ''),
           'charter_revision_date' => $charterItem?->fields['revision_date'] ?? null,
           'entities_id'     => $input['entities_id'],
           'is_recursive'    => $input['is_recursive'] ? 1 : 0,
           CampaignScope::COLUMN => $scope,
           'date_deadline'   => $input['date_deadline'] !== '' ? $input['date_deadline'] : null,
           'status'          => CampaignLogic::CAMPAIGN_OPEN,
           'users_id'        => Session::getLoginUserID() ?: 0,
           CampaignManagers::INPUT => $managers,
           // Issue #587 : périmètre d'origine, pour synchroniser la liste plus tard.
           'resign_scope'    => match (true) {
               $selected !== null   => CampaignLogic::SCOPE_SELECTION,
               $restrictTo !== null => CampaignLogic::SCOPE_RESIGN,
               default              => CampaignLogic::SCOPE_EVERYONE,
           },
       ];

       return ['fields' => $fields, 'selected' => $selected, 'restrict_to' => $restrictTo];
   }

   /**
    * @param list<int>|null $selected personnes choisies une par une, sinon le périmètre
    * @param array<int, int>|null $restrictTo personnes autorisées, en clés
    * @return list<int> pour une attestation de détention, seulement celles qui ont du matériel
    */
   private function peopleToInvite(?array $selected, ?array $restrictTo): array {
       $users = $selected ?? $this->findUsersInScope();
      if ($restrictTo !== null) {
          $users = array_values(array_filter($users, static fn (int $usersId): bool => isset($restrictTo[$usersId])));
      }
       return !$this->listsEquipment() ? $users : AssignedItems::holders($users, (int) $this->fields['entities_id']);
   }

   /** Issue #633 : phrase affichée après un lancement, selon que tout est parti ou non. */
   public function launchMessage(): string {
       $invited = $this->getStats()['total'];
       $remaining = CampaignQueue::remaining($this->getID(), CampaignQueue::KIND_INVITE);
      if ($remaining > 0) {
          return sprintf(
              __('Campagne lancée : %1$d personne(s) déjà invitée(s) sur %2$d. Les autres invitations partent automatiquement.', 'assetsign'),
              $invited,
              $invited + $remaining
          );
      }
       return sprintf(match (true) {
           $this->isTerms()   => __('Campagne lancée : %d personne(s) invitée(s) à signer les nouvelles conditions particulières.', 'assetsign'),
           $this->isCharter() => __('Campagne lancée : %d personne(s) invitée(s) à signer la charte informatique.', 'assetsign'),
           $this->isOffice()  => __('Campagne lancée : %d personne(s) invitée(s) à confirmer leur bureau.', 'assetsign'),
           default            => __('Campagne lancée : %d personne(s) invitée(s) à attester leur matériel.', 'assetsign'),
       }, $invited);
   }

   /**
    * Demande envoyée à une personne : son attestation (liste du matériel figée à cet instant) et
    * l'invitation. Rien si une attestation de détention n'aurait aucun matériel à lister.
    *
    * @param array<string, mixed> $extra colonnes de suivi (issue #587 : personne ajoutée après le lancement)
    * @throws \RuntimeException l'invitation n'a pas pu être enregistrée
    */
   public function invite(int $usersId, array $extra = []): ?Attestation {
       $items = $this->listsEquipment() ? AssignedItems::find($usersId, (int) $this->fields['entities_id']) : [];
      if ($this->listsEquipment() && $items === []) {
          return null;
      }
       $attestation = new Attestation();
       $attestationId = $attestation->add($extra + [
           'plugin_assetsign_campaigns_id' => $this->getID(),
           'users_id'                      => $usersId,
           'entities_id'                   => $this->fields['entities_id'],
           'status'                        => CampaignLogic::ATTESTATION_PENDING,
           'items'                         => json_encode(array_map([AssignedItems::class, 'snapshot'], $items)),
       ]);
      if (!$attestationId || !$attestation->getFromDB((int) $attestationId)) {
          throw new \RuntimeException(__('L\'invitation n\'a pas pu être enregistrée.', 'assetsign'));
      }
       NotificationEvent::raiseEvent($this->getEventPrefix() . '_invitation', $attestation);
       return $attestation;
   }

   /**
    * Nom de la campagne de charte encore en cours (ouverte et non échue) de l'entité, ou null.
    * Une campagne échue reste ouverte pour les signatures tardives sans bloquer la suivante.
    */
   public static function findRunningCharter(int $entitiesId, ?Charter $charter = null): ?string {
       global $DB;

       $charter ??= Charter::defaultForEntity($entitiesId);
       $row = $DB->request([
           'SELECT' => ['name'],
           'FROM'   => self::getTable(),
           'WHERE'  => [
               'type'        => CampaignLogic::TEXT_TYPES,
               // Issue #517 : une campagne par charte ; la signature à la demande n'en est pas une.
               'plugin_assetsign_charters_id' => $charter?->getID() ?? 0,
               'is_on_demand' => 0,
               'status'      => CampaignLogic::CAMPAIGN_OPEN,
               'entities_id' => $entitiesId,
               'OR'          => [
                   ['date_deadline' => null],
                   ['date_deadline' => ['>=', date('Y-m-d')]],
               ],
           ],
           'LIMIT'  => 1,
       ])->current();
       return $row !== null ? (string) $row['name'] : null;
   }

   /** La campagne fait signer un texte figé : charte informatique ou conditions particulières. */
   public function isCharter(): bool {
       return in_array((int) ($this->fields['type'] ?? CampaignLogic::TYPE_HOLDING), CampaignLogic::TEXT_TYPES, true);
   }

   /** Issue #558 : nouvelle version de conditions particulières. */
   public function isTerms(): bool {
       return (int) ($this->fields['type'] ?? CampaignLogic::TYPE_HOLDING) === CampaignLogic::TYPE_TERMS;
   }

   /** Issue #670 : confirmation du bureau d'appartenance. */
   public function isOffice(): bool {
       return (int) ($this->fields['type'] ?? CampaignLogic::TYPE_HOLDING) === CampaignLogic::TYPE_OFFICE;
   }

   /** La campagne fait attester une liste de matériel. */
   public function listsEquipment(): bool {
       return !$this->isCharter() && !$this->isOffice();
   }

   /** Préfixe des évènements de notification de la campagne (NotificationTargetAttestation). */
   public function getEventPrefix(): string {
       return match (true) {
           $this->isTerms()   => 'terms',
           $this->isCharter() => 'charter',
           $this->isOffice()  => 'office',
           default            => 'attestation',
       };
   }

   /** Issue #517 : charte diffusée par la campagne, null pour une attestation de détention. */
   public function getCharter(): ?Charter {
       $id = (int) ($this->fields['plugin_assetsign_charters_id'] ?? 0);
       $charter = new Charter();
       return $this->isCharter() && $id > 0 && $charter->getFromDB($id) ? $charter : null;
   }

   /**
    * Issue #698 : historique des versions de la charte de cette campagne, et d'elle seule. Chaîne vide si la
    * campagne n'en fait pas signer, ou si la charte n'est pas visible de la session.
    */
   public function versionsUrl(): string {
       global $CFG_GLPI;

       return $this->hasVisibleCharter() ? $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/charterversions.php?campaigns_id=' . $this->getID() : '';
   }

   /** Charte de la campagne lisible par la session ; vrai pour la charte historique sans fiche (issue #517). */
   public function hasVisibleCharter(): bool {
      if (!$this->isCharter()) {
          return false;
      }
       $charter = $this->getCharter();
      if ($charter === null) {
          return (int) ($this->fields['plugin_assetsign_charters_id'] ?? 0) === 0;
      }
       return (bool) Session::haveAccessToEntity((int) $charter->fields['entities_id'], !empty($charter->fields['is_recursive']));
   }

   /** Issue #517 : campagne permanente des signatures à la demande (« Mes chartes informatiques »). */
   public function isOnDemand(): bool {
       return !empty($this->fields['is_on_demand']);
   }

   /**
    * Issue #517 : charte choisie pour une campagne de l'entité : celle demandée, si elle concerne
    * l'entité, sinon la charte par défaut de l'entité (null : charte historique sans fiche).
    *
    * @throws \RuntimeException charte demandée qui ne concerne pas l'entité
    */
   public static function resolveCharter(int $entitiesId, int $chartersId): ?Charter {
      if ($chartersId <= 0) {
          return Charter::defaultForEntity($entitiesId);
      }
      foreach ([...Charter::forEntity($entitiesId), ...Charter::termsForEntity($entitiesId)] as $charter) {
         if ($charter->getID() === $chartersId) {
             return $charter;
         }
      }
       throw new \RuntimeException(__('Cette charte n\'est pas active ou ne concerne pas cette entité.', 'assetsign'));
   }

   /**
    * Issue #517 : clé de la version en vigueur (révision et empreinte), pour une charte ou, sans
    * charte, pour la charte historique de l'entité.
    */
   public static function currentVersionKey(int $entitiesId, ?Charter $charter): string {
       return $charter !== null
           ? $charter->getVersionKey($entitiesId)
           : CampaignLogic::versionKey('', CampaignLogic::charterHash(self::getCharterContent($entitiesId)));
   }

   /**
    * Issue #517 : critères des campagnes d'une charte. La charte historique varie selon l'entité
    * (gabarit et lien de chaque entité) : ses campagnes se comparent entité par entité, comme
    * avant. Les autres chartes ont le même contenu partout.
    *
    * @return array<string, mixed>
    */
   private static function charterCriteria(int $entitiesId, ?Charter $charter): array {
       $criteria = [
           self::getTable() . '.type'                         => CampaignLogic::TEXT_TYPES,
           self::getTable() . '.plugin_assetsign_charters_id' => $charter?->getID() ?? 0,
       ];
       if ($charter === null || $charter->isHandoverTemplateSource()) {
          $criteria[self::getTable() . '.entities_id'] = $entitiesId;
       }
       return $criteria;
   }

   /**
    * Charte en vigueur pour une entité (issue #204) : texte de la charte du gabarit d'attribution
    * par défaut, suivi du lien vers la charte complète s'il est renseigné. HTML assaini, chaîne
    * vide si rien n'est configuré.
    *
    * Avec GRC Manager (grcmanager #283), la version approuvée de sa politique « Charte
    * informatique » figure en tête : une nouvelle version change l'empreinte de la charte et les
    * anciens signataires sont alors à faire re-signer (issue #224).
    */
   public static function getCharterContent(int $entitiesId): string {
       $template = Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $entitiesId);
       $html = self::charterWithLink(
           (string) ($template?->fields['charter_content'] ?? ''),
           (string) (Config::getForEntity($entitiesId)->fields['charter_url'] ?? '')
       );
       $version = $html !== '' ? GrcmanagerCharter::approvedVersion() : null;
      if ($version !== null) {
          $html = GrcmanagerCharter::headerHtml($version) . $html;
      }
       return $html === '' ? '' : RichText::getSafeHtml($html);
   }

   private static function charterWithLink(string $text, string $url): string {
       return trim($text) . ($url !== '' ? TwigBlocks::content([TwigBlocks::link($url, $url)]) : '');
   }

   /**
    * Issue #605 : même texte que getCharterContent(), à partir du texte et du lien figés sur une fiche. La
    * version de GRC Manager n'y figure pas : la fiche ne la portait pas.
    */
   public static function composeCharter(string $text, string $url): string {
       $html = self::charterWithLink($text, $url);
       return $html === '' ? '' : RichText::getSafeHtml($html);
   }

   /**
    * Personnes actives ayant une habilitation dans le périmètre (entité, sous-entités si
    * récursif), filtrées par les groupes et profils choisis (issue #636). Une personne présente dans
    * plusieurs groupes n'apparaît qu'une fois.
    *
    * @return list<int>
    * @throws \RuntimeException groupe ou profil choisi supprimé de GLPI : jamais une liste élargie
    */
   public function findUsersInScope(): array {
       global $DB;

       $scope = CampaignScope::fromCampaign($this->fields);
      if (!$scope->isIntact()) {
          throw new \RuntimeException(CampaignPeople::lostScopeMessage());
      }
       $entitiesId = (int) $this->fields['entities_id'];
       $entityIds = !empty($this->fields['is_recursive']) ? array_values(array_map('intval', getSonsOf('glpi_entities', $entitiesId))) : [$entitiesId];
       $criteria = [
           'SELECT'     => ['glpi_users.id'],
           'DISTINCT'   => true,
           'FROM'       => 'glpi_users',
           'INNER JOIN' => [
               'glpi_profiles_users' => ['FKEY' => ['glpi_profiles_users' => 'users_id', 'glpi_users' => 'id']],
           ],
           'WHERE'      => [
               'glpi_users.is_active'             => 1,
               'glpi_users.is_deleted'            => 0,
               'glpi_profiles_users.entities_id'  => $entityIds,
           ],
           'ORDER'      => 'glpi_users.id',
       ];
       $criteria = $scope->restrict($criteria, $entityIds);

       return array_map('intval', array_column(iterator_to_array($DB->request($criteria), false), 'id'));
   }

   /**
    * @return list<array<string, mixed>>
    */
   public function getAttestations(): array {
       global $DB;

       return iterator_to_array($DB->request([
           'FROM'  => Attestation::getTable(),
           'WHERE' => ['plugin_assetsign_campaigns_id' => $this->getID()],
           'ORDER' => 'id ASC',
       ]), false);
   }

   /**
    * @return array{total: int, confirmed: int, discrepancy: int, pending: int, responded: int, response_rate: int, ignored: int}
    */
   public function getStats(): array {
       return CampaignLogic::stats(array_map('intval', array_column($this->getAttestations(), 'status')));
   }

   public function isOpen(): bool {
       return (int) ($this->fields['status'] ?? -1) === CampaignLogic::CAMPAIGN_OPEN;
   }

   /**
    * Relance toutes les attestations encore en attente (bouton « Relancer les non-répondants »), par
    * lots (issue #633) : le premier tout de suite, la suite par la tâche automatique.
    *
    * @param list<int>|null $usersIds seulement ces personnes (issue #628)
    * @return int nombre de personnes à relancer ; 0 si une relance est déjà en cours
    */
   public function remindPending(?array $usersIds = null): int {
      if (!$this->isOpen()) {
          return 0;
      }
       $pending = [];
      foreach ($this->getAttestations() as $row) {
         if ((int) $row['status'] === CampaignLogic::ATTESTATION_PENDING && ($usersIds === null || in_array((int) $row['users_id'], $usersIds, true))) {
             $pending[] = (int) $row['users_id'];
         }
      }
       $count = CampaignQueue::add($this->getID(), CampaignQueue::KIND_REMIND, $pending);
       CampaignQueue::run(CampaignQueue::SECONDS_REQUEST, $this->getID());
       return $count;
   }

   /** Issue #633 : phrase affichée après une relance groupée. */
   public function remindMessage(int $count): string {
       $remaining = CampaignQueue::remaining($this->getID(), CampaignQueue::KIND_REMIND);
      if ($count === 0 && $remaining > 0) {
          return __('Une relance est déjà en cours : elle continue automatiquement.', 'assetsign');
      }
       return $remaining > 0
           ? sprintf(__('%1$d relance(s) envoyée(s) sur %2$d. Les autres partent automatiquement.', 'assetsign'), $count - $remaining, $count)
           : sprintf(__('%d relance(s) envoyée(s).', 'assetsign'), $count);
   }

   /** Longueur du nom d'une campagne (colonne varchar(255)). */
   public const NAME_MAX = 255;

   /**
    * Nom saisi pour une campagne (attestation ou inventaire physique), sur une seule ligne.
    *
    * @throws \RuntimeException nom vide ou trop long
    */
   public static function cleanName(string $name): string {
       $name = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $name));
      if ($name === '') {
          throw new \RuntimeException(__('Indiquez un nom pour la campagne.', 'assetsign'));
      }
      if (mb_strlen($name) > self::NAME_MAX) {
          throw new \RuntimeException(sprintf(__('Le nom est limité à %d caractères.', 'assetsign'), self::NAME_MAX));
      }
       return $name;
   }

   /**
    * Issue #626 : renomme la campagne, ouverte ou clôturée. Les PDF déjà signés gardent l'ancien nom.
    *
    * @throws \RuntimeException nom vide ou trop long
    */
   public function rename(string $name): void {
       $name = self::cleanName($name);
       $previous = (string) $this->fields['name'];
      if ($name === $previous) {
          return;
      }
      if (!$this->update(['id' => $this->getID(), 'name' => $name])) {
          throw new \RuntimeException(__('La campagne n\'a pas pu être renommée.', 'assetsign'));
      }
       // Une ligne d'historique GLPI contient 255 caractères au plus.
       $message = sprintf(__('Campagne renommée : « %1$s » devient « %2$s »', 'assetsign'), mb_strimwidth($previous, 0, 90, '…'), mb_strimwidth($name, 0, 90, '…'));
       \Log::history($this->getID(), self::class, ['0', '', $message], '', \Log::HISTORY_LOG_SIMPLE_MESSAGE);
   }

   public function close(): void {
       $this->update(['id' => $this->getID(), 'status' => CampaignLogic::CAMPAIGN_CLOSED]);
       CampaignQueue::clear($this->getID());
       $this->logAction('clôturée');
   }

   /**
    * Lignes du tableau de suivi et des exports.
    *
    * @return list<array{id: int, user: string, status: int, items: int, date_answered: string|null, comment: string, gaps: list<string>, tickets_id: int, reminders: int, is_ignored: bool, office: array<string, mixed>|null, scope_action: string, scope_reason: string, scope_author: string, scope_date: string|null}>
    */
   public function getReportLines(): array {
       $lines = [];
       $rows = $this->getAttestations();
       // Issue #670 : bureau de chaque personne, lu en une fois.
       $offices = $this->isOffice() ? OfficeConfirmation::describeAll($rows) : [];
      foreach ($rows as $row) {
          $lines[] = [
              'id'            => (int) $row['id'],
              'user'          => getUserName((int) $row['users_id']),
              'status'        => (int) $row['status'],
              'items'         => count(json_decode((string) $row['items'], true) ?: []),
              'date_answered' => $row['date_answered'],
              'comment'       => (string) ($row['comment'] ?? ''),
              'gaps'          => CampaignLogic::sanitizeGaps(json_decode((string) ($row['gaps'] ?? ''), true)),
              'tickets_id'    => (int) $row['tickets_id'],
              'reminders'     => (int) $row['reminder_count'],
              'is_ignored'    => (int) $row['status'] === CampaignLogic::ATTESTATION_IGNORED,
              'office'        => $offices[(int) $row['id']] ?? null,
          ] + CampaignPeople::describe($row);
      }
       return $lines;
   }

   /**
    * @return array{description: string}|array{}
    */
   public static function cronInfo(string $name): array {
       return match ($name) {
           'assetsignCampaigns'     => ['description' => __('Campagnes d\'attestation et de charte : relances jusqu\'à la date limite, ticket des chartes non signées, renouvellement annuel de la charte', 'assetsign')],
           'assetsignCampaignQueue' => ['description' => __('Campagnes d\'attestation et de charte : envoi par lots des invitations et des relances groupées', 'assetsign')],
           default                  => [],
       };
   }

   /** Issue #633 : suite des invitations et des relances groupées. */
   public static function cronAssetsignCampaignQueue(CronTask $task): int {
       $count = CampaignQueue::run(isCommandLine() ? 50.0 : 20.0);
       $task->addVolume($count);
       return $count > 0 ? 1 : 0;
   }

   public static function cronAssetsignCampaigns(CronTask $task): int {
       $count = self::runReminders() + self::runCharterFollowUp() + self::runCharterRenewals()
           + self::runCharterVersionChecks();
       $task->addVolume($count);
       return $count > 0 ? 1 : 0;
   }

   /**
    * Issue #204 : une fois l'échéance d'une campagne de charte passée, un ticket (un seul par
    * campagne) liste les personnes qui ne l'ont pas signée, pour suite à donner par le
    * gestionnaire. Aucun compte n'est bloqué.
    *
    * @return int nombre de tickets créés
    */
   public static function runCharterFollowUp(): int {
       global $DB;

       $count = 0;
      foreach ($DB->request([
              'FROM'  => self::getTable(),
              'WHERE' => ['status' => CampaignLogic::CAMPAIGN_OPEN, 'type' => CampaignLogic::TEXT_TYPES, 'tickets_id' => 0, 'is_on_demand' => 0],
          ]) as $row
      ) {
          $campaign = new self();
         if (!$campaign->getFromDB((int) $row['id'])) {
             continue;
         }
          $pending = array_values(array_filter(
              $campaign->getAttestations(),
              static fn (array $a): bool => (int) $a['status'] === CampaignLogic::ATTESTATION_PENDING
          ));
         if (!CampaignLogic::charterTicketDue($row['date_deadline'], 0, count($pending), time())) {
             continue;
         }
          // Issue #456 : entité des tickets du plugin si l'administrateur l'a réglée, sinon celle de
          // la campagne ; sans profil sur cette entité, l'auteur de la campagne est nommé.
          $entitiesId = TicketEntity::resolve((int) $campaign->fields['entities_id']);
          $content = TwigBlocks::content([
              TwigBlocks::p(sprintf(
                  $campaign->isTerms()
                      ? __('Les conditions particulières de la campagne « %1$s » n\'ont pas été signées avant le %2$s par :', 'assetsign')
                      : __('La charte informatique de la campagne « %1$s » n\'a pas été signée avant le %2$s par :', 'assetsign'),
                  $campaign->fields['name'],
                  Html::convDate($campaign->fields['date_deadline'])
              )),
              TwigBlocks::list(array_map(
                  static fn (array $attestation): string => (string) getUserName((int) $attestation['users_id']),
                  $pending
              )),
              ...TicketEntity::missingActorBlocks($entitiesId, [TicketEntity::ROLE_REQUESTER => (int) $campaign->fields['users_id']]),
          ]);
          $ticketInput = [
              'name'        => sprintf(
                  $campaign->isTerms()
                      ? __('Conditions particulières non signées : %1$d personne(s) (%2$s)', 'assetsign')
                      : __('Charte informatique non signée : %1$d personne(s) (%2$s)', 'assetsign'),
                  count($pending),
                  $campaign->fields['name']
              ),
              'content'     => $content,
              'entities_id' => $entitiesId,
              'type'        => Ticket::DEMAND_TYPE,
          ];
          if ((int) $campaign->fields['users_id'] > 0) {
             $ticketInput['_users_id_requester'] = (int) $campaign->fields['users_id'];
          }
          $ticketId = (int) (new Ticket())->add($ticketInput);
          if ($ticketId > 0) {
             $campaign->update(['id' => $campaign->getID(), 'tickets_id' => $ticketId]);
             $count++;
          }
      }
       return $count;
   }

   /**
    * Issue #204 : renouvellement de la charte, pour chaque entité qui l'a activé dans sa
    * Configuration : une nouvelle campagne (entité et sous-entités) dès que la précédente date de
    * la période choisie. Une entité sans charte configurée est ignorée.
    *
    * Issue #517 : une campagne par charte active qui concerne l'entité et a un contenu ; sans
    * fiche de charte, la charte historique de l'entité, comme avant.
    *
    * @return int nombre de campagnes lancées
    */
   public static function runCharterRenewals(): int {
       global $DB;

       $count = 0;
       // Issue #590 : réglage général de l'entité, ou réglage propre à la charte.
      foreach (CharterSchedule::renewals() as $plan) {
          $last = $DB->request([
              'SELECT' => ['date_creation'],
              'FROM'   => self::getTable(),
              'WHERE'  => self::charterCriteria($plan['entities_id'], $plan['charter']) + [
                  'entities_id' => $plan['entities_id'], 'is_on_demand' => 0,
                  // Issue #605 : une campagne de quelques personnes ne remplace pas le renouvellement de toutes.
                  'resign_scope' => ['<>', CampaignLogic::SCOPE_SELECTION],
              ],
              'ORDER'  => 'date_creation DESC',
              'LIMIT'  => 1,
          ])->current();
         if (CampaignLogic::charterRenewalDue($last['date_creation'] ?? null, $plan['months'], time())
             && self::findRunningCharter($plan['entities_id'], $plan['charter']) === null
         ) {
             $count += self::launchFollowUp($plan, false);
         }
      }
       return $count;
   }

   /**
    * Campagne lancée par une tâche automatique (renouvellement ou nouvelle version) : 1 ou 0.
    *
    * @param array{entities_id: int, charter: ?Charter, deadline_days: int, is_recursive: bool} $plan
    */
   private static function launchFollowUp(array $plan, bool $onlyOutdated): int {
      try {
          $campaign = self::launch([
              'name'          => '',
              'type'          => CampaignLogic::TYPE_CHARTER,
              'charters_id'   => $plan['charter']?->getID() ?? 0,
              'only_outdated' => $onlyOutdated,
              'entities_id'   => $plan['entities_id'],
              'is_recursive'  => $plan['is_recursive'],
              'date_deadline' => date('Y-m-d', strtotime('+' . $plan['deadline_days'] . ' days')),
          ]);
      } catch (\RuntimeException $e) {
          \Glpi\Error\ErrorHandler::logCaughtException($e);
          return 0;
      }
       return $campaign !== null ? 1 : 0;
   }

   /**
    * Relances automatiques : attestations en attente des campagnes ouvertes dont la date limite
    * n'est pas dépassée, même calendrier que les fiches (Config::getReminderDelays()).
    */
   public static function runReminders(): int {
       global $DB;

       $count = 0;
       $now = time();
      foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['status' => CampaignLogic::CAMPAIGN_OPEN, 'is_on_demand' => 0]]) as $campaignRow) {
         if (CampaignLogic::isPastDeadline($campaignRow['date_deadline'], $now)) {
             continue;
         }
          $config = Config::getForEntity((int) $campaignRow['entities_id']);
         foreach ($DB->request([
                 'FROM'  => Attestation::getTable(),
                 'WHERE' => ['plugin_assetsign_campaigns_id' => $campaignRow['id'], 'status' => CampaignLogic::ATTESTATION_PENDING],
             ]) as $row
         ) {
             $days = (int) floor(($now - (int) strtotime((string) $row['date_creation'])) / 86400);
             $sinceLast = $row['date_last_reminder'] !== null
                 ? (int) floor(($now - (int) strtotime((string) $row['date_last_reminder'])) / 86400)
                 : null;
             $due = DepartureLogic::reminderDue(
                 $days,
                 $sinceLast,
                 (int) $row['reminder_count'],
                 $config->getReminderDelays(),
                 (int) $config->fields['max_reminders']
             );
            if (!$due) {
               continue;
            }
             $attestation = new Attestation();
            if ($attestation->getFromDB((int) $row['id'])) {
               $attestation->sendReminder();
               $count++;
            }
         }
      }
       return $count;
   }

   /**
    * Issue #224 : version de la derniere charte signee par chaque personne de l'entite.
    *
    * Issue #517 : pour une charte donnee (la charte par defaut de l'entite sinon) ; la version est
    * la revision et l'empreinte du contenu (CampaignLogic::versionKey()).
    *
    * @return array<int, string>
    */
   public static function lastSignedHashByUser(int $entitiesId, ?Charter $charter = null): array {
       global $DB;

       $charter ??= Charter::defaultForEntity($entitiesId);
      if ($charter?->isSpecificTerms()) {
          // Issue #558 : signées sur les fiches de remise, par les détenteurs actuels.
          return SpecificTerms::lastSignedKeyByHolder($charter, $entitiesId);
      }
       $campaigns = self::getTable();
       $attestations = Attestation::getTable();
       $map = [];
      foreach ($DB->request([
              'SELECT'     => ["$attestations.users_id", "$campaigns.charter_hash", "$campaigns.charter_revision"],
              'FROM'       => $attestations,
              'INNER JOIN' => [
                  $campaigns => ['FKEY' => [$attestations => 'plugin_assetsign_campaigns_id', $campaigns => 'id']],
              ],
              'WHERE'      => self::charterCriteria($entitiesId, $charter) + [
                  "$attestations.status" => CampaignLogic::ATTESTATION_CONFIRMED,
              ],
              'ORDER'      => ["$attestations.date_answered ASC", "$attestations.id ASC"],
          ]) as $row
      ) {
          $map[(int) $row['users_id']] = CampaignLogic::versionKey((string) $row['charter_revision'], (string) $row['charter_hash']);
      }
       return $map;
   }

   /**
    * Issue #224 : personnes de l'entite dont la derniere signature porte sur une ancienne version.
    *
    * @return list<int>
    */
   public static function outdatedSignerIds(int $entitiesId, ?Charter $charter = null): array {
       $charter ??= Charter::defaultForEntity($entitiesId);
       return CampaignLogic::outdatedSigners(
           self::lastSignedHashByUser($entitiesId, $charter),
           self::currentVersionKey($entitiesId, $charter)
       );
   }

   /**
    * Issue #517 : nombre de personnes dont la derniere signature porte sur la version en vigueur.
    */
   public static function countCurrentSigners(Charter $charter): int {
       $entitiesId = (int) $charter->fields['entities_id'];
       $current = self::currentVersionKey($entitiesId, $charter);
       return $current === '' ? 0 : count(array_filter(
           self::lastSignedHashByUser($entitiesId, $charter),
           static fn (string $key): bool => $key === $current
       ));
   }

   /**
    * Issue #517 : derniere signature d'une personne pour une charte, toutes entites confondues.
    *
    * @return array{key: string, revision: string, date: string, attestation_id: int, entities_id: int}|null
    */
   public static function lastSignatureFor(int $usersId, int $chartersId): ?array {
       global $DB;

       $campaigns = self::getTable();
       $attestations = Attestation::getTable();
       $row = $DB->request([
           'SELECT'     => ["$attestations.id", "$attestations.date_answered", "$campaigns.charter_hash", "$campaigns.charter_revision", "$campaigns.entities_id"],
           'FROM'       => $attestations,
           'INNER JOIN' => [
               $campaigns => ['FKEY' => [$attestations => 'plugin_assetsign_campaigns_id', $campaigns => 'id']],
           ],
           'WHERE'      => [
               "$campaigns.type"                         => CampaignLogic::TEXT_TYPES,
               "$campaigns.plugin_assetsign_charters_id" => $chartersId,
               "$attestations.users_id"                  => $usersId,
               "$attestations.status"                    => CampaignLogic::ATTESTATION_CONFIRMED,
           ],
           'ORDER'      => ["$attestations.date_answered DESC", "$attestations.id DESC"],
           'LIMIT'      => 1,
       ])->current();
       return $row === null ? null : [
           'key'            => CampaignLogic::versionKey((string) $row['charter_revision'], (string) $row['charter_hash']),
           'revision'       => (string) $row['charter_revision'],
           'date'           => (string) $row['date_answered'],
           'attestation_id' => (int) $row['id'],
           'entities_id'    => (int) $row['entities_id'],
       ];
   }

   /**
    * Issue #517 : attestation d'une charte qui attend la signature de la personne (campagne
    * ouverte), la plus recente.
    */
   public static function pendingAttestationFor(int $usersId, int $chartersId): ?Attestation {
       global $DB;

       $campaigns = self::getTable();
       $attestations = Attestation::getTable();
      foreach ($DB->request([
              'SELECT'     => ["$attestations.id"],
              'FROM'       => $attestations,
              'INNER JOIN' => [
                  $campaigns => ['FKEY' => [$attestations => 'plugin_assetsign_campaigns_id', $campaigns => 'id']],
              ],
              'WHERE'      => [
                  "$campaigns.type"                         => CampaignLogic::TEXT_TYPES,
                  "$campaigns.plugin_assetsign_charters_id" => $chartersId,
                  "$campaigns.status"                       => CampaignLogic::CAMPAIGN_OPEN,
                  "$attestations.users_id"                  => $usersId,
                  "$attestations.status"                    => CampaignLogic::ATTESTATION_PENDING,
              ],
              'ORDER'      => ["$attestations.id DESC"],
          ]) as $row
      ) {
          $attestation = new Attestation();
         if ($attestation->getFromDB((int) $row['id']) && $attestation->isAnswerable()) {
             return $attestation;
         }
      }
       return null;
   }

   /**
    * Issue #517 : campagne permanente des signatures a la demande de la revision en vigueur d'une
    * charte (sans date limite, sans relance ni ticket), creee au premier besoin.
    */
   public static function onDemandCampaign(Charter $charter, int $entitiesId): self {
       $content = $charter->getContentHtml($entitiesId);
       $hash = CampaignLogic::charterHash($content);
       $campaign = new self();
      if ($campaign->getFromDBByCrit([
          'type'                         => CampaignLogic::TYPE_CHARTER,
          'plugin_assetsign_charters_id' => $charter->getID(),
          'is_on_demand'                 => 1,
          'status'                       => CampaignLogic::CAMPAIGN_OPEN,
          'entities_id'                  => $entitiesId,
          'charter_revision'             => (string) $charter->fields['revision'],
          'charter_hash'                 => $hash,
      ])) {
          return $campaign;
      }
       $id = $campaign->add([
           'name'                         => sprintf(__('%1$s, révision %2$s (signature à la demande)', 'assetsign'), $charter->fields['name'], $charter->fields['revision']),
           'type'                         => CampaignLogic::TYPE_CHARTER,
           'charter_content'              => $content,
           'charter_hash'                 => $hash,
           'plugin_assetsign_charters_id' => $charter->getID(),
           'charter_revision'             => (string) $charter->fields['revision'],
           'charter_revision_date'        => $charter->fields['revision_date'] ?? null,
           'is_on_demand'                 => 1,
           'entities_id'                  => $entitiesId,
           'is_recursive'                 => 1,
           'date_deadline'                => null,
           'status'                       => CampaignLogic::CAMPAIGN_OPEN,
           'users_id'                     => 0,
       ]);
      if (!$id || !$campaign->getFromDB((int) $id)) {
          throw new \RuntimeException(__('Cette charte n\'est pas disponible à la signature.', 'assetsign'));
      }
       return $campaign;
   }

   /**
    * Issue #224 : versions successives de la charte de l'entite, la plus recente d'abord : date de
    * premiere diffusion, campagnes, nombre de signataires et texte.
    *
    * Issue #517 : pour une charte donnee ; une version est une revision et un contenu.
    *
    * @return list<array{hash: string, revision: string, revision_date: string, first_date: string, campaigns: list<string>, signers: int, content: string, is_current: bool}>
    */
   public static function charterVersions(int $entitiesId, ?Charter $charter = null): array {
       global $DB;

       $charter ??= Charter::defaultForEntity($entitiesId);
       $current = self::currentVersionKey($entitiesId, $charter);
       $where = self::charterCriteria($entitiesId, $charter);
      if ($charter !== null && !$charter->isHandoverTemplateSource()) {
          // Campagnes des entites que voit la personne qui consulte l'historique.
          $where += getEntitiesRestrictCriteria(self::getTable(), '', '', true);
      }
       $versions = [];
      foreach ($DB->request([
              'FROM'  => self::getTable(),
              'WHERE' => $where,
              'ORDER' => 'date_creation ASC',
          ]) as $row
      ) {
          $key = CampaignLogic::versionKey((string) $row['charter_revision'], (string) $row['charter_hash']);
          $versions[$key] ??= [
              'hash'          => (string) $row['charter_hash'],
              'revision'      => (string) $row['charter_revision'],
              'revision_date' => (string) ($row['charter_revision_date'] ?? ''),
              'first_date'    => (string) $row['date_creation'],
              'campaigns'     => [],
              'ids'           => [],
              'content'       => (string) $row['charter_content'],
              'is_current'    => $key === $current,
          ];
          $versions[$key]['campaigns'][] = (string) $row['name'];
          $versions[$key]['ids'][] = (int) $row['id'];
      }
       $sheetSigners = [];
      if ($charter?->isSpecificTerms()) {
          // Issue #558 : versions signées sur les fiches de remise.
         foreach (SpecificTerms::signedVersions($charter) as $key => $signed) {
             $sheetSigners[$key] = $signed['users'];
             unset($signed['users']);
             $versions[$key] ??= $signed + ['campaigns' => [], 'ids' => [], 'is_current' => $key === $current];
             $versions[$key]['first_date'] = min($versions[$key]['first_date'], $signed['first_date']);
             array_unshift($versions[$key]['campaigns'], __('Fiches de remise', 'assetsign'));
         }
          uasort($versions, static fn (array $a, array $b): int => $a['first_date'] <=> $b['first_date']);
      }
       $result = [];
      foreach ($versions as $key => $version) {
          $signers = $version['ids'] === [] ? [] : array_column(iterator_to_array($DB->request([
              'SELECT'   => ['users_id'],
              'DISTINCT' => true,
              'FROM'     => Attestation::getTable(),
              'WHERE'    => [
                  'plugin_assetsign_campaigns_id' => $version['ids'],
                  'status'                        => CampaignLogic::ATTESTATION_CONFIRMED,
              ],
          ]), false), 'users_id');
          unset($version['ids']);
          $result[] = $version + ['signers' => count(array_unique(array_map('intval', array_merge($signers, $sheetSigners[$key] ?? []))))];
      }
       return array_reverse($result);
   }

   /**
    * Issue #224 : la charte en vigueur n'a encore ete diffusee par aucune campagne de l'entite.
    * Les signatures a la demande (#517) ne comptent pas : elles ne previennent personne.
    */
   public static function isCurrentCharterUndistributed(int $entitiesId, ?Charter $charter = null): bool {
       global $DB;

       $charter ??= Charter::defaultForEntity($entitiesId);
       $hash = $charter !== null
           ? $charter->getContentHash($entitiesId)
           : CampaignLogic::charterHash(self::getCharterContent($entitiesId));
       return $hash !== '' && $DB->request([
           'FROM'  => self::getTable(),
           'WHERE' => self::charterCriteria($entitiesId, $charter) + [
               'charter_hash'     => $hash,
               'charter_revision' => (string) ($charter?->fields['revision'] ?? ''),
               'is_on_demand'     => 0,
               // Issue #605 : envoyée à quelques personnes choisies, les autres restent à prévenir.
               'resign_scope'     => ['<>', CampaignLogic::SCOPE_SELECTION],
           ],
       ])->count() === 0;
   }

   /**
    * Issue #517 : le contenu a change depuis la diffusion de la revision en vigueur, sans nouvelle
    * revision (article ou document modifie, texte retouche) : a signaler a l'administrateur.
    */
   public static function contentChangedSinceRevision(Charter $charter, int $entitiesId): bool {
       global $DB;

      if ($charter->isSpecificTerms() && SpecificTerms::contentChangedSinceRevision($charter, $entitiesId)) {
          return true;
      }
       $where = self::charterCriteria($entitiesId, $charter) + ['charter_revision' => (string) $charter->fields['revision']];
       $distributed = $DB->request(['FROM' => self::getTable(), 'WHERE' => $where])->count() > 0;
       return $distributed && $DB->request([
           'FROM'  => self::getTable(),
           'WHERE' => $where + ['charter_hash' => $charter->getContentHash($entitiesId)],
       ])->count() === 0;
   }

   /**
    * Issue #224 : pour chaque entite qui l'a choisi dans sa Configuration, une campagne de
    * re-signature des que la charte change, limitee aux signataires d'une ancienne version. Une
    * seule fois par version : une version deja diffusee ne relance rien.
    *
    * Issue #517 : pour chaque charte suivie par l'entite ; une nouvelle revision est une nouvelle
    * version.
    *
    * @return int nombre de campagnes lancees
    */
   public static function runCharterVersionChecks(): int {
       $count = 0;
      foreach (CharterSchedule::resigns() as $plan) {
         if (self::isCurrentCharterUndistributed($plan['entities_id'], $plan['charter'])
             && self::findRunningCharter($plan['entities_id'], $plan['charter']) === null
             && self::outdatedSignerIds($plan['entities_id'], $plan['charter']) !== []
         ) {
             $count += self::launchFollowUp($plan, true);
         }
      }
       return $count;
   }

   public static function install(Migration $migration): void {
       global $DB;

       $table = self::getTable();
      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `name` varchar(255) NOT NULL DEFAULT '',
                `type` tinyint NOT NULL DEFAULT 0,
                `charter_content` longtext,
                `charter_hash` varchar(64) NOT NULL DEFAULT '',
                `plugin_assetsign_charters_id` int unsigned NOT NULL DEFAULT 0,
                `charter_revision` varchar(50) NOT NULL DEFAULT '',
                `charter_revision_date` date DEFAULT NULL,
                `is_on_demand` tinyint NOT NULL DEFAULT 0,
                `resign_scope` tinyint NOT NULL DEFAULT 0,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_recursive` tinyint NOT NULL DEFAULT 1,
                `people_scope` text,
                `date_deadline` date DEFAULT NULL,
                `status` tinyint NOT NULL DEFAULT 0,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `tickets_id` int unsigned NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `status` (`status`),
                KEY `type` (`type`),
                KEY `plugin_assetsign_charters_id` (`plugin_assetsign_charters_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      } else if (!$DB->fieldExists($table, 'type')) {
          // Issue #204 : campagnes de charte informatique.
          $migration->addField($table, 'type', 'integer', ['value' => 0, 'after' => 'name']);
          $migration->addField($table, 'charter_content', 'longtext', ['after' => 'type']);
          $migration->addField($table, 'tickets_id', 'fkey', ['after' => 'users_id']);
          $migration->addKey($table, 'type');
          $migration->migrationOneTable($table);
      }
       // Issue #224 : empreinte de la version de charte diffusee, calculee pour l'existant.
      if (!$DB->fieldExists($table, 'charter_hash')) {
          $migration->addField($table, 'charter_hash', 'string', ['value' => '', 'after' => 'charter_content']);
          $migration->migrationOneTable($table);
         foreach ($DB->request(['FROM' => $table, 'WHERE' => ['type' => CampaignLogic::TYPE_CHARTER]]) as $row) {
             $DB->update($table, ['charter_hash' => CampaignLogic::charterHash((string) $row['charter_content'])], ['id' => $row['id']]);
         }
      }
       // Issue #517 : charte et revision diffusees, signature a la demande. Le rattachement des
       // campagnes existantes a la charte historique est fait par Charter::install().
      if (!$DB->fieldExists($table, 'plugin_assetsign_charters_id')) {
          $migration->addField($table, 'plugin_assetsign_charters_id', 'fkey', ['after' => 'charter_hash']);
          $migration->addField($table, 'charter_revision', "varchar(50) NOT NULL DEFAULT ''", ['after' => 'plugin_assetsign_charters_id']);
          $migration->addField($table, 'charter_revision_date', 'date', ['after' => 'charter_revision']);
          $migration->addField($table, 'is_on_demand', 'bool', ['value' => 0, 'after' => 'charter_revision_date']);
          $migration->addKey($table, 'plugin_assetsign_charters_id');
          $migration->migrationOneTable($table);
      }
       // Issue #587 : périmètre d'origine. Une campagne de charte déjà lancée ne dit pas si elle visait
       // tout le monde ou les seuls signataires d'une ancienne version : signalé dans l'aperçu.
      if (!$DB->fieldExists($table, 'resign_scope')) {
          $migration->addField($table, 'resign_scope', "tinyint NOT NULL DEFAULT '0'", ['after' => 'is_on_demand']);
          $migration->migrationOneTable($table);
          $DB->update($table, ['resign_scope' => CampaignLogic::SCOPE_UNKNOWN], ['type' => CampaignLogic::TYPE_CHARTER, 'is_on_demand' => 0]);
      }
       // Issue #636 : plusieurs groupes et profils, à inclure et à exclure.
       CampaignScope::migrate($migration, $table);
       // Issue #696 : plusieurs responsables.
       CampaignManagers::install($migration);
   }
}
