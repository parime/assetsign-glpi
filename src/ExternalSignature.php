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

use Glpi\DBAL\QueryExpression;
use Migration;
use NotificationEvent;
use Session;

/**
 * Issue #553 : signature à distance d'une personne sans compte GLPI, par un lien à usage unique protégé
 * par un code. Désactivée par défaut, activée par entité et par type de fiche.
 *
 * - Un lien = une fiche, une personne et une adresse e-mail. Il n'est jamais montré à l'équipe : il part
 *   seulement par e-mail, à l'adresse de la fiche (personne externe) ou du compte GLPI (jamais saisie).
 * - Le code suit un autre chemin : dicté par le technicien (par défaut) ou, si l'entité l'accepte,
 *   envoyé par e-mail à la demande du signataire.
 * - Jeton et code ne sont enregistrés que sous forme d'empreinte (ExternalSignatureLogic).
 * - Le lien cesse de fonctionner dès que la fiche est signée, annulée, expirée, déléguée ou que
 *   l'option est retirée : usableFor() revérifie tout à chaque requête.
 * - Chaque action est inscrite au journal (table EVENTS_TABLE), affiché sur la fiche.
 *
 * Page publique : front/externalsign.php et Api\ExternalSignController.
 */
class ExternalSignature extends Compat\Base\ExternalSignatureBase
{
   use ConfidentialFields;
   use Notification\NotifiedItemtype;

   public const RIGHTNAME = Profile::RIGHT_ASSETSIGN;
   public const CONFIDENTIAL_FIELDS = ['token_hash', 'code_hash', 'access_hash'];

   public const EVENTS_TABLE = 'glpi_plugin_assetsign_externalsignatureevents';

   public const STATUS_OPEN    = 0;
   public const STATUS_SIGNING = 1;
   public const STATUS_SIGNED  = 2;
   public const STATUS_REVOKED = 3;
   public const STATUS_LOCKED  = 4;
   public const STATUS_EXPIRED = 5;

   public const CHANNEL_TEAM  = 'team';
   public const CHANNEL_EMAIL = 'email';

   /** Essais de code par lien (code demandé par e-mail) ou par code (code donné par le technicien). */
   public const MAX_CODE_ATTEMPTS = 5;
   /** Codes envoyés par e-mail pour un même lien, et délai entre deux envois. */
   public const MAX_CODES_SENT = 3;
   public const CODE_RESEND_SECONDS = 60;
   public const EMAIL_CODE_MINUTES = 10;
   public const TEAM_CODE_MINUTES = 30;
   /** Durée d'accès au document une fois le code accepté. */
   public const ACCESS_MINUTES = 30;
   /** Échecs acceptés par adresse, tous liens confondus. */
   public const MAX_IP_FAILURES = 20;
   public const IP_WINDOW_MINUTES = 15;
   /** Conservation des tentatives qui ne correspondent à aucun lien. */
   private const ORPHAN_EVENT_DAYS = 30;

   public const EVENT_LINK_SENT      = 'link_sent';
   public const EVENT_CODE_GIVEN     = 'code_given';
   public const EVENT_CODE_SENT      = 'code_sent';
   public const EVENT_CODE_ACCEPTED  = 'code_accepted';
   public const EVENT_CODE_REFUSED   = 'code_refused';
   public const EVENT_DOCUMENT_SHOWN = 'document_shown';
   public const EVENT_SIGNED         = 'signed';
   public const EVENT_REVOKED        = 'revoked';
   public const EVENT_CLOSED         = 'closed';
   public const EVENT_LOCKED         = 'locked';
   public const EVENT_EXPIRED        = 'expired';
   public const EVENT_UNKNOWN_LINK   = 'unknown_link';

   private const SESSION_CODE = 'assetsign_external_code';

   /** Secrets en clair, le temps d'écrire l'e-mail dans la même requête ; jamais enregistrés. */
   public ?string $_current_raw_token = null;
   public ?string $_current_code = null;

   public static function shortTypeName(int $nb = 0): string {
      return _n('Signature sans compte GLPI', 'Signatures sans compte GLPI', $nb, 'assetsign');
   }

   public static function getIcon(): string {
      return 'ti ti-mail-share';
   }

   /** @return array<string, string> */
   public static function getEventLabels(): array {
      return [
         self::EVENT_LINK_SENT      => __('Lien envoyé par e-mail', 'assetsign'),
         self::EVENT_CODE_GIVEN     => __('Code affiché au technicien', 'assetsign'),
         self::EVENT_CODE_SENT      => __('Code envoyé par e-mail', 'assetsign'),
         self::EVENT_CODE_ACCEPTED  => __('Code accepté', 'assetsign'),
         self::EVENT_CODE_REFUSED   => __('Code refusé', 'assetsign'),
         self::EVENT_DOCUMENT_SHOWN => __('Document affiché', 'assetsign'),
         self::EVENT_SIGNED         => __('Document signé', 'assetsign'),
         self::EVENT_REVOKED        => __('Lien révoqué par l\'équipe', 'assetsign'),
         self::EVENT_CLOSED         => __('Lien fermé : la fiche a changé', 'assetsign'),
         self::EVENT_LOCKED         => __('Lien bloqué après trop d\'essais', 'assetsign'),
         self::EVENT_EXPIRED        => __('Lien expiré', 'assetsign'),
      ];
   }

   /** @return array<int, array{label: string, badge: string}> */
   public static function getStatusViews(): array {
      return [
         self::STATUS_OPEN    => ['label' => __('En attente de signature', 'assetsign'), 'badge' => 'bg-info-subtle text-info-emphasis'],
         self::STATUS_SIGNING => ['label' => __('Signature en cours', 'assetsign'), 'badge' => 'bg-info-subtle text-info-emphasis'],
         self::STATUS_SIGNED  => ['label' => __('Signé', 'assetsign'), 'badge' => 'bg-success-subtle text-success-emphasis'],
         self::STATUS_REVOKED => ['label' => __('Révoqué', 'assetsign'), 'badge' => 'bg-secondary-subtle text-secondary-emphasis'],
         self::STATUS_LOCKED  => ['label' => __('Bloqué', 'assetsign'), 'badge' => 'bg-danger-subtle text-danger-emphasis'],
         self::STATUS_EXPIRED => ['label' => __('Expiré', 'assetsign'), 'badge' => 'bg-warning-subtle text-warning-emphasis'],
      ];
   }

   // ================================================================================
   // Réglages
   // ================================================================================

   /** @return list<int> */
   public static function normalizeTypes(mixed $types): array {
      if (is_string($types)) {
         $types = json_decode($types, true);
      }
      $wanted = is_array($types) ? array_map('intval', $types) : [];

      return array_values(array_filter(
         array_keys(Assetsign::getTypes()),
         static fn (int $type): bool => in_array($type, $wanted, true)
      ));
   }

   /**
    * Réglages reçus du formulaire de configuration (bloc à part de Config::buildRow()).
    *
    * @param array<string, mixed> $input
    * @return array<string, int|string>
    */
   public static function settingsRow(array $input): array {
      return [
         'external_sign_types'         => (string) json_encode(self::normalizeTypes($input['external_sign_types'] ?? [])),
         'external_sign_code_email'    => (int) !empty($input['external_sign_code_email']),
         'external_sign_validity_days' => max(1, min(14, (int) ($input['external_sign_validity_days'] ?? 3))),
      ];
   }

   public static function isEnabledFor(Assetsign $sheet): bool {
      $config = Config::getForEntity((int) $sheet->fields['entities_id']);

      return in_array((int) $sheet->fields['type'], self::normalizeTypes($config->fields['external_sign_types'] ?? '[]'), true);
   }

   /** Au moins une entité utilise l'option : sinon la page publique répond 404. */
   public static function isEnabledSomewhere(): bool {
      return countElementsInTable(Config::getTable(), ['NOT' => ['external_sign_types' => ['[]', '']]]) > 0;
   }

   // ================================================================================
   // Fiche et signataire
   // ================================================================================

   /** La fiche attend encore la signature de son bénéficiaire, et l'option la couvre. */
   public static function isSignable(Assetsign $sheet): bool {
      $isExternal = (int) ($sheet->fields['beneficiary_type'] ?? 0) === Assetsign::BENEFICIARY_EXTERNAL;
      $statuses = $isExternal
         ? [Assetsign::STATUS_COMPLETED_NO_SIGNATURE]
         : [Assetsign::STATUS_SENT, Assetsign::STATUS_VIEWED];

      return empty($sheet->fields['is_deleted'])
         && in_array((int) $sheet->fields['status'], $statuses, true)
         && (int) ($sheet->fields['document_id_unsigned'] ?? 0) > 0
         // Un dossier de départ se signe en une fois, depuis le dossier.
         && (int) ($sheet->fields['plugin_assetsign_departures_id'] ?? 0) === 0
         && self::isEnabledFor($sheet);
   }

   /**
    * Personne attendue et adresses possibles : contact de la fiche (personne externe) ou adresses
    * enregistrées sur le compte GLPI (bénéficiaire ou délégué), la principale d'abord.
    *
    * @return array{users_id: int, name: string, emails: list<string>, identity: array<string, mixed>}
    */
   public static function signerOf(Assetsign $sheet): array {
      $identity = $sheet->getExpectedSigner();
      $usersId = (int) ($identity['id'] ?? 0);
      $emails = [(string) ($identity['email'] ?? '')];
      if ($usersId > 0) {
         $emails = array_merge($emails, array_values(\UserEmail::getAllForUser($usersId)));
      }
      $emails = array_filter(
         array_map(static fn (mixed $email): string => trim((string) $email), $emails),
         static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
      );

      return [
         'users_id' => $usersId,
         'name'     => Pdf\PdfMetadata::personName($identity),
         'emails'   => array_values(array_unique($emails)),
         'identity' => $identity,
      ];
   }

   /** Raison pour laquelle aucun lien ne peut partir pour cette fiche (null : tout est prêt). */
   public static function refusalFor(Assetsign $sheet): ?string {
      global $CFG_GLPI;

      return match (true) {
         !self::isSignable($sheet) =>
            __('Cette fiche ne peut pas être signée à distance sans compte GLPI.', 'assetsign'),
         self::signerOf($sheet)['emails'] === [] =>
            __('Aucune adresse e-mail valable pour cette personne : complétez son compte GLPI ou, pour une personne externe, le contact de la fiche.', 'assetsign'),
         empty($CFG_GLPI['use_notifications']) || empty($CFG_GLPI['notifications_mailing']) =>
            __('Les notifications par e-mail de GLPI sont désactivées : le lien ne peut pas être envoyé.', 'assetsign'),
         !ExternalSignatureLogic::isSafeBaseUrl((string) ($CFG_GLPI['url_base'] ?? '')) =>
            __('L\'adresse de GLPI (Configuration > Générale) doit commencer par https:// pour envoyer ce lien.', 'assetsign'),
         default => null,
      };
   }

   /** Droit de modification sur la fiche elle-même, entité comprise. */
   private static function assertCanManage(Assetsign $sheet): void {
      if (!$sheet->can($sheet->getID(), UPDATE)) {
         throw new \RuntimeException(__('Vous n\'avez pas le droit de faire signer cette fiche.', 'assetsign'));
      }
   }

   // ================================================================================
   // Actions de l'équipe
   // ================================================================================

   /**
    * Envoie un lien neuf à la personne attendue ; les liens précédents de la fiche sont révoqués.
    *
    * @param string $email l'une des adresses de signerOf(), la première par défaut
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public static function send(Assetsign $sheet, string $email = ''): self {
      self::assertCanManage($sheet);
      $refusal = self::refusalFor($sheet);
      if ($refusal !== null) {
         throw new \RuntimeException($refusal);
      }
      ExternalSignatureLogic::key(); // sans clé GLPI, aucun code ne pourrait être vérifié
      $signer = self::signerOf($sheet);
      $email = $email !== '' ? $email : $signer['emails'][0];
      if (!in_array($email, $signer['emails'], true)) {
         throw new \RuntimeException(__('Choisissez une adresse e-mail enregistrée pour cette personne.', 'assetsign'));
      }

      self::closeOpenFor($sheet->getID(), self::EVENT_REVOKED);
      $config = Config::getForEntity((int) $sheet->fields['entities_id'])->fields;
      $raw = ExternalSignatureLogic::randomToken();
      $link = new self();
      $id = $link->add([
         'entities_id'                    => (int) $sheet->fields['entities_id'],
         'plugin_assetsign_assetsigns_id' => $sheet->getID(),
         'status'                         => self::STATUS_OPEN,
         'token_hash'                     => ExternalSignatureLogic::tokenHash($raw),
         'signer_users_id'                => $signer['users_id'],
         'signer_name'                    => $signer['name'],
         'signer_email'                   => $email,
         'code_channel'                   => empty($config['external_sign_code_email']) ? self::CHANNEL_TEAM : self::CHANNEL_EMAIL,
         'users_id'                       => (int) Session::getLoginUserID(),
      ]);
      if (!$id) {
         throw new \RuntimeException(__('Le lien n\'a pas pu être créé.', 'assetsign'));
      }
      // Échéance à l'horloge de la base, comme les autres liens de signature (Token).
      self::write((int) $id, ['date_expiration' => self::inFuture(self::validityDays($config), 'DAY')]);
      $link->getFromDB((int) $id);

      $link->_current_raw_token = $raw;
      if (!$link->notify('external_link')) {
         $link->close(self::STATUS_REVOKED, self::EVENT_REVOKED);
         throw new \RuntimeException(__('Le lien n\'a pas pu être envoyé : vérifiez la notification « AssetSign - Signature sans compte GLPI : lien » (Configuration > Notifications).', 'assetsign'));
      }
      $link->log(self::EVENT_LINK_SENT);
      $sheet->logMessage(sprintf(__('Lien de signature sans compte GLPI envoyé à %s', 'assetsign'), $email));

      return $link;
   }

   /** @param array<string, mixed> $config */
   private static function validityDays(array $config): int {
      return max(1, min(14, (int) ($config['external_sign_validity_days'] ?? 3)));
   }

   /**
    * Nouveau code à dicter à la personne, au téléphone par exemple. Il remplace le précédent, remet les
    * essais à zéro et n'est affiché qu'une fois (pullCode()).
    *
    * @throws \RuntimeException message destiné à l'utilisateur
    */
   public static function giveCode(Assetsign $sheet): string {
      global $DB;

      self::assertCanManage($sheet);
      $link = self::openFor($sheet);
      if ($link === null || $link->fields['code_channel'] !== self::CHANNEL_TEAM) {
         throw new \RuntimeException(__('Aucun lien en attente d\'un code pour cette fiche.', 'assetsign'));
      }
      $code = ExternalSignatureLogic::randomCode();
      $DB->update(self::getTable(), [
         'code_hash'       => ExternalSignatureLogic::codeHash($code, $link->fields['token_hash'], ExternalSignatureLogic::key()),
         'code_expiration' => self::inFuture(self::TEAM_CODE_MINUTES),
         'code_attempts'   => 0,
         // Un accès déjà ouvert avec l'ancien code se ferme.
         'access_hash'     => null,
      ], ['id' => $link->getID(), 'status' => self::STATUS_OPEN]);
      $link->log(self::EVENT_CODE_GIVEN);
      $_SESSION[self::SESSION_CODE][$sheet->getID()] = $code;

      return $code;
   }

   /** Code créé par giveCode(), rendu une seule fois puis oublié. */
   public static function pullCode(int $sheetId): string {
      $code = (string) ($_SESSION[self::SESSION_CODE][$sheetId] ?? '');
      unset($_SESSION[self::SESSION_CODE][$sheetId]);

      return $code === '' ? '' : trim(chunk_split($code, 4, ' '));
   }

   /** @throws \RuntimeException message destiné à l'utilisateur */
   public static function revoke(Assetsign $sheet): void {
      self::assertCanManage($sheet);
      if (self::closeOpenFor($sheet->getID(), self::EVENT_REVOKED) === 0) {
         throw new \RuntimeException(__('Aucun lien en attente pour cette fiche.', 'assetsign'));
      }
      $sheet->logMessage(__('Lien de signature sans compte GLPI révoqué', 'assetsign'));
   }

   /** Appelé après toute modification de la fiche : signée, annulée, expirée ou déléguée, elle ferme ses liens. */
   public static function onSheetUpdated(Assetsign $sheet): void {
      $link = self::openFor($sheet, false);
      if ($link !== null && !$link->matches($sheet)) {
         self::closeOpenFor($sheet->getID(), self::EVENT_CLOSED);
      }
   }

   /** @return int nombre de liens fermés */
   private static function closeOpenFor(int $sheetId, string $event): int {
      $closed = 0;
      $criteria = ['plugin_assetsign_assetsigns_id' => $sheetId, 'status' => [self::STATUS_OPEN, self::STATUS_SIGNING]];
      if ($event === self::EVENT_CLOSED) {
         $criteria['status'] = self::STATUS_OPEN; // la signature en cours modifie elle-même la fiche
      }
      foreach ((new self())->find($criteria) as $row) {
         $link = new self();
         $link->fields = $row;
         $closed += (int) $link->close(self::STATUS_REVOKED, $event);
      }

      return $closed;
   }

   // ================================================================================
   // Lien : état et transitions (toutes atomiques, une seule requête l'emporte)
   // ================================================================================

   /** Lien ouvert et non expiré d'une fiche. */
   public static function openFor(Assetsign $sheet, bool $checkSheet = true): ?self {
      $link = new self();
      $found = $link->getFromDBByCrit([
         'plugin_assetsign_assetsigns_id' => $sheet->getID(),
         'status'                         => self::STATUS_OPEN,
         self::notPast('date_expiration'),
      ]);

      return $found && (!$checkSheet || $link->matches($sheet)) ? $link : null;
   }

   /** La fiche est toujours à signer, par la même personne, à la même adresse. */
   private function matches(Assetsign $sheet): bool {
      if (!self::isSignable($sheet)) {
         return false;
      }
      $signer = self::signerOf($sheet);

      return $signer['users_id'] === (int) $this->fields['signer_users_id']
         // Le nom d'un compte dépend du format choisi par chacun : son identifiant suffit.
         && ($signer['users_id'] > 0 || $signer['name'] === (string) $this->fields['signer_name'])
         && in_array((string) $this->fields['signer_email'], $signer['emails'], true);
   }

   public function getSheet(): ?Assetsign {
      $sheet = new Assetsign();

      return $sheet->getFromDB((int) $this->fields['plugin_assetsign_assetsigns_id']) ? $sheet : null;
   }

   /** Lien utilisable pour ce jeton, ou null : inconnu, expiré, déjà utilisé, bloqué, fiche ou option changée. */
   public static function findUsable(string $rawToken): ?self {
      if (!ExternalSignatureLogic::isToken($rawToken)) {
         return null;
      }
      $link = new self();
      if (!$link->getFromDBByCrit([
         'token_hash' => ExternalSignatureLogic::tokenHash($rawToken),
         'status'     => self::STATUS_OPEN,
         self::notPast('date_expiration'),
      ])) {
         return null;
      }
      $sheet = $link->getSheet();

      return $sheet !== null && $link->matches($sheet) ? $link : null;
   }

   /** Même recherche, avec l'accès ouvert par le code dans ce navigateur. */
   public static function findOpened(string $rawToken, string $access, string $nonce): ?self {
      $link = ExternalSignatureLogic::isToken($access) ? self::findUsable($rawToken) : null;
      if ($link === null || !hash_equals((string) $link->fields['access_hash'], ExternalSignatureLogic::accessHash($access, $nonce))) {
         return null;
      }

      return countElementsInTable(self::getTable(), ['id' => $link->getID(), self::notPast('access_expiration')]) === 1 ? $link : null;
   }

   /**
    * Compte un essai PUIS compare : deux essais simultanés ne peuvent pas dépasser la limite. Le code
    * accepté est effacé dans la même requête : il ne sert qu'une fois.
    *
    * @return string accès au document pour ce navigateur, vide si le code est refusé
    */
   public function tryCode(string $code, string $nonce, string $ip): string {
      $counted = self::writeOnce(['code_attempts' => new QueryExpression('`code_attempts` + 1')], [
         'id'            => $this->getID(),
         'status'        => self::STATUS_OPEN,
         'code_attempts' => ['<', self::MAX_CODE_ATTEMPTS],
         'NOT'           => ['code_hash' => null],
         self::notPast('code_expiration'),
      ]);
      $expected = ExternalSignatureLogic::codeHash($code, (string) $this->fields['token_hash'], ExternalSignatureLogic::key());
      if ($counted && $code !== '' && hash_equals((string) $this->fields['code_hash'], $expected)) {
         $access = ExternalSignatureLogic::randomToken();
         $opened = self::writeOnce([
            'code_hash'         => null,
            'access_hash'       => ExternalSignatureLogic::accessHash($access, $nonce),
            'access_expiration' => self::inFuture(self::ACCESS_MINUTES),
            'date_verified'     => date('Y-m-d H:i:s'),
            'documents_id'      => 0,
         ], ['id' => $this->getID(), 'status' => self::STATUS_OPEN, 'code_hash' => $expected]);
         if ($opened) {
            $this->log(self::EVENT_CODE_ACCEPTED, $ip);

            return $access;
         }
      }

      $this->log(self::EVENT_CODE_REFUSED, $ip);
      if (countElementsInTable(self::getTable(), ['id' => $this->getID(), 'code_attempts' => ['>=', self::MAX_CODE_ATTEMPTS]]) > 0) {
         $this->close(self::STATUS_LOCKED, self::EVENT_LOCKED, $ip);
      }

      return '';
   }

   /**
    * Code demandé par le signataire, envoyé à l'adresse du lien si l'entité l'accepte. Les essais déjà
    * faits restent comptés. Rien n'est renvoyé : la page répond toujours la même chose.
    */
   public function sendCode(string $ip): void {
      if ($this->fields['code_channel'] !== self::CHANNEL_EMAIL) {
         return;
      }
      $code = ExternalSignatureLogic::randomCode();
      $renewed = self::writeOnce([
         'code_hash'       => ExternalSignatureLogic::codeHash($code, (string) $this->fields['token_hash'], ExternalSignatureLogic::key()),
         'code_expiration' => self::inFuture(self::EMAIL_CODE_MINUTES),
         'codes_sent'      => new QueryExpression('`codes_sent` + 1'),
         'date_code_sent'  => new QueryExpression('NOW()'),
      ], [
         'id'         => $this->getID(),
         'status'     => self::STATUS_OPEN,
         'codes_sent' => ['<', self::MAX_CODES_SENT],
         ['OR' => [
            ['date_code_sent' => null],
            new QueryExpression('`date_code_sent` < DATE_SUB(NOW(), INTERVAL ' . self::CODE_RESEND_SECONDS . ' SECOND)'),
         ]],
      ]);
      if (!$renewed) {
         return;
      }
      $this->_current_code = $code;
      $this->notify('external_code');
      $this->_current_code = null;
      $this->log(self::EVENT_CODE_SENT, $ip);
   }

   /** Le PDF affiché : la signature porte sur lui, pas sur une version modifiée entre-temps. */
   public function rememberDocument(int $documentsId, string $ip): void {
      if ((int) $this->fields['documents_id'] !== $documentsId) {
         self::write($this->getID(), ['documents_id' => $documentsId]);
         $this->log(self::EVENT_DOCUMENT_SHOWN, $ip);
      }
   }

   /** Réserve le lien pour une seule signature ; faux si une autre requête l'a déjà fait. */
   public function claim(): bool {
      return self::writeOnce(['status' => self::STATUS_SIGNING], [
         'id'          => $this->getID(),
         'status'      => self::STATUS_OPEN,
         'access_hash' => (string) $this->fields['access_hash'],
      ]);
   }

   /** La signature a échoué avant d'être enregistrée : le lien redevient utilisable. */
   public function release(): void {
      global $DB;

      $DB->update(self::getTable(), ['status' => self::STATUS_OPEN], ['id' => $this->getID(), 'status' => self::STATUS_SIGNING]);
   }

   /** Ferme le lien et efface ses secrets. Faux s'il était déjà fermé. */
   public function close(int $status, string $event, string $ip = ''): bool {
      $closed = self::writeOnce([
         'status'      => $status,
         'code_hash'   => null,
         'access_hash' => null,
         'date_closed' => date('Y-m-d H:i:s'),
      ], ['id' => $this->getID(), 'status' => [self::STATUS_OPEN, self::STATUS_SIGNING]]);
      if (!$closed) {
         return false;
      }
      $this->log($event, $ip);

      return true;
   }

   // ================================================================================
   // Journal et limitation
   // ================================================================================

   public function log(string $event, string $ip = ''): void {
      self::record($this->getID(), $event, $ip !== '' ? $ip : (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
   }

   /** Tentative sur un lien qui n'existe pas ou plus. */
   public static function logUnknown(string $ip): void {
      self::record(null, self::EVENT_UNKNOWN_LINK, $ip);
   }

   private static function record(?int $linkId, string $event, string $ip): void {
      global $DB;

      $DB->insert(self::EVENTS_TABLE, [
         'plugin_assetsign_externalsignatures_id' => $linkId,
         'event'                                  => $event,
         'ip_address'                             => mb_substr($ip, 0, 46),
         'ip_group'                               => ExternalSignatureLogic::ipGroup($ip),
         'users_id'                               => (int) Session::getLoginUserID(),
      ]);
   }

   /** Trop d'échecs récents depuis cette adresse, tous liens confondus. */
   public static function isIpBlocked(string $ip): bool {
      return countElementsInTable(self::EVENTS_TABLE, [
         'ip_group' => ExternalSignatureLogic::ipGroup($ip),
         'event'    => [self::EVENT_CODE_REFUSED, self::EVENT_UNKNOWN_LINK],
         new QueryExpression('`date_creation` > DATE_SUB(NOW(), INTERVAL ' . self::IP_WINDOW_MINUTES . ' MINUTE)'),
      ]) >= self::MAX_IP_FAILURES;
   }

   /** @return list<array{label: string, date: string, ip: string, user: string}> */
   private static function journalOf(int $sheetId): array {
      global $DB;

      $labels = self::getEventLabels();
      $rows = [];
      foreach ($DB->request([
         'SELECT'     => [self::EVENTS_TABLE . '.*'],
         'FROM'       => self::EVENTS_TABLE,
         'INNER JOIN' => [self::getTable() => ['ON' => [
            self::EVENTS_TABLE => 'plugin_assetsign_externalsignatures_id',
            self::getTable()   => 'id',
         ]]],
         'WHERE'      => [self::getTable() . '.plugin_assetsign_assetsigns_id' => $sheetId],
         'ORDER'      => [self::EVENTS_TABLE . '.id DESC'],
         'LIMIT'      => 50,
      ]) as $row) {
         $rows[] = [
            'label' => $labels[$row['event']] ?? (string) $row['event'],
            'date'  => (string) $row['date_creation'],
            'ip'    => (string) $row['ip_address'],
            'user'  => (int) $row['users_id'] > 0 ? (string) getUserName((int) $row['users_id']) : '',
         ];
      }

      return $rows;
   }

   /**
    * Bloc de la fiche (null : option inactive et aucun lien passé).
    *
    * @return array<string, mixed>|null
    */
   public static function getDisplayData(Assetsign $sheet): ?array {
      $rows = (new self())->find(['plugin_assetsign_assetsigns_id' => $sheet->getID()], ['id DESC'], 1);
      $last = reset($rows) ?: null;
      $signable = self::isSignable($sheet);
      if (!$signable && $last === null) {
         return null;
      }
      $open = $signable ? self::openFor($sheet) : null;
      if ($last !== null && $open === null && (int) $last['status'] === self::STATUS_OPEN) {
         $last['status'] = self::STATUS_EXPIRED;
      }
      $canManage = $signable && (bool) $sheet->can($sheet->getID(), UPDATE);

      return [
         'can_manage'  => $canManage,
         'is_open'     => $open !== null,
         'refusal'     => $canManage ? self::refusalFor($sheet) : null,
         'signer'      => self::signerOf($sheet),
         'last'        => $last === null ? null : $last + ['view' => self::getStatusViews()[(int) $last['status']]],
         'gives_code'  => $open !== null && $open->fields['code_channel'] === self::CHANNEL_TEAM,
         'code'        => $canManage ? self::pullCode($sheet->getID()) : '',
         'code_minutes' => self::TEAM_CODE_MINUTES,
         'journal'     => self::journalOf($sheet->getID()),
      ];
   }

   // ================================================================================
   // E-mails
   // ================================================================================

   public function getUrl(): string {
      global $CFG_GLPI;

      // Jeton après « # » : le navigateur ne l'envoie jamais au serveur ni à un autre site, il ne
      // figure donc dans aucun journal d'accès, et un robot qui ouvre le lien ne déclenche rien.
      return $this->_current_raw_token === null
         ? ''
         : rtrim((string) $CFG_GLPI['url_base'], '/') . '/plugins/assetsign/front/externalsign.php#' . $this->_current_raw_token;
   }

   /** Envoi immédiat (NotificationTargetExternalSignature) ; le texte envoyé ne reste pas dans la file. */
   private function notify(string $event): bool {
      global $DB;

      $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
      $criteria = ['itemtype' => self::class, 'items_id' => $this->getID(), 'event' => $event];
      $before = countElementsInTable('glpi_queuednotifications', $criteria);
      NotificationEvent::raiseEvent($event, $this);
      $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;
      $queued = countElementsInTable('glpi_queuednotifications', $criteria) > $before;
      $DB->update(
         'glpi_queuednotifications',
         ['body_html' => '', 'body_text' => ''],
         $criteria + ['NOT' => ['sent_time' => null]]
      );

      return $queued;
   }

   // ================================================================================
   // Entretien, conservation, installation
   // ================================================================================

   /** Tâche « assetsignCleanupTokens » : liens échus fermés, tentatives anciennes sans lien effacées. */
   public static function cleanup(): int {
      global $DB;

      $count = 0;
      foreach ((new self())->find(['status' => self::STATUS_OPEN, 'NOT' => [self::notPast('date_expiration')]]) as $row) {
         $link = new self();
         $link->fields = $row;
         $count += (int) $link->close(self::STATUS_EXPIRED, self::EVENT_EXPIRED);
      }
      $DB->delete(self::EVENTS_TABLE, [
         'plugin_assetsign_externalsignatures_id' => null,
         new QueryExpression('`date_creation` < DATE_SUB(NOW(), INTERVAL ' . self::ORPHAN_EVENT_DAYS . ' DAY)'),
      ]);

      return $count;
   }

   /** Issue #510 : fiche anonymisée au terme de sa durée de conservation. */
   public static function anonymizeForSheet(int $sheetId): void {
      global $DB;

      $ids = array_map('intval', array_keys((new self())->find(['plugin_assetsign_assetsigns_id' => $sheetId])));
      if ($ids === []) {
         return;
      }
      $DB->update(self::getTable(), ['signer_name' => '', 'signer_email' => '', 'signer_users_id' => 0], ['id' => $ids]);
      $DB->update(self::EVENTS_TABLE, ['ip_address' => '', 'ip_group' => ''], ['plugin_assetsign_externalsignatures_id' => $ids]);
      $DB->delete('glpi_queuednotifications', ['itemtype' => self::class, 'items_id' => $ids]);
   }

   private static function notPast(string $column): QueryExpression {
      return new QueryExpression("`$column` > NOW()");
   }

   private static function inFuture(int $count, string $unit = 'MINUTE'): QueryExpression {
      return new QueryExpression("DATE_ADD(NOW(), INTERVAL $count $unit)");
   }

   /**
    * Transition d'un lien : la condition et l'écriture tiennent dans une seule requête.
    *
    * @param array<string, mixed> $values
    * @param array<int|string, mixed> $criteria
    * @return bool faux si le lien n'était plus dans l'état attendu
    */
   private static function writeOnce(array $values, array $criteria): bool {
      global $DB;

      $DB->update(self::getTable(), $values, $criteria);

      return $DB->affectedRows() === 1;
   }

   /** @param array<string, mixed> $values */
   private static function write(int $id, array $values): void {
      global $DB;

      $DB->update(self::getTable(), $values, ['id' => $id]);
   }

   public static function install(Migration $migration): void {
      global $DB;

      $table = self::getTable();
      if (!$DB->tableExists($table)) {
         $migration->displayMessage('Création de la table ' . $table);
         $DB->doQuery("CREATE TABLE `$table` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `entities_id` int unsigned NOT NULL DEFAULT 0,
               `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
               `status` tinyint NOT NULL DEFAULT 0,
               `token_hash` char(64) NOT NULL,
               `signer_users_id` int unsigned NOT NULL DEFAULT 0,
               `signer_name` varchar(255) NOT NULL DEFAULT '',
               `signer_email` varchar(255) NOT NULL DEFAULT '',
               `code_channel` varchar(10) NOT NULL DEFAULT 'team',
               `code_hash` char(64) DEFAULT NULL,
               `code_expiration` timestamp NULL DEFAULT NULL,
               `code_attempts` int unsigned NOT NULL DEFAULT 0,
               `codes_sent` int unsigned NOT NULL DEFAULT 0,
               `date_code_sent` timestamp NULL DEFAULT NULL,
               `access_hash` char(64) DEFAULT NULL,
               `access_expiration` timestamp NULL DEFAULT NULL,
               `documents_id` int unsigned NOT NULL DEFAULT 0,
               `users_id` int unsigned NOT NULL DEFAULT 0,
               `date_expiration` timestamp NULL DEFAULT NULL,
               `date_verified` timestamp NULL DEFAULT NULL,
               `date_closed` timestamp NULL DEFAULT NULL,
               `date_creation` timestamp NULL DEFAULT NULL,
               `date_mod` timestamp NULL DEFAULT NULL,
               PRIMARY KEY (`id`),
               UNIQUE KEY `token_hash` (`token_hash`),
               KEY `plugin_assetsign_assetsigns_id` (`plugin_assetsign_assetsigns_id`),
               KEY `entities_id` (`entities_id`),
               KEY `status` (`status`),
               KEY `signer_users_id` (`signer_users_id`),
               KEY `documents_id` (`documents_id`),
               KEY `users_id` (`users_id`),
               CONSTRAINT `fk_externalsignature_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }

      $events = self::EVENTS_TABLE;
      if (!$DB->tableExists($events)) {
         $migration->displayMessage('Création de la table ' . $events);
         $DB->doQuery("CREATE TABLE `$events` (
               `id` int unsigned NOT NULL AUTO_INCREMENT,
               `plugin_assetsign_externalsignatures_id` int unsigned DEFAULT NULL,
               `event` varchar(30) NOT NULL DEFAULT '',
               `ip_address` varchar(46) NOT NULL DEFAULT '',
               `ip_group` varchar(50) NOT NULL DEFAULT '',
               `users_id` int unsigned NOT NULL DEFAULT 0,
               `date_creation` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
               PRIMARY KEY (`id`),
               KEY `plugin_assetsign_externalsignatures_id` (`plugin_assetsign_externalsignatures_id`),
               KEY `ip_group` (`ip_group`,`date_creation`),
               KEY `users_id` (`users_id`),
               KEY `date_creation` (`date_creation`),
               CONSTRAINT `fk_externalsignatureevent_externalsignature` FOREIGN KEY (`plugin_assetsign_externalsignatures_id`) REFERENCES `$table` (`id`) ON DELETE CASCADE
           ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
