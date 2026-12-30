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

declare(strict_types=1);

namespace GlpiPlugin\Assetsign;

use Session;

/**
 * Issue #512 : assistant de première configuration, composant commun de la charte
 * (parime/glpi-plugin-template#37), repris tel quel et branché sur les étapes d'AssetSign.
 *
 * Le plugin déclare ses étapes (forPlugin()) : clé, titre, explication, calcul de l'état (Fait, À
 * faire, Facultatif), lien vers le réglage, chemin complet du menu et droit éventuel pour voir
 * l'étape. Le composant gère l'affichage (front/setup.php, templates/setup.html.twig), « Passer »
 * et « Terminer », et le retour depuis la page de configuration (paramètre wizard=1). Il ne modifie
 * **aucun réglage** du plugin : il ne garde que son propre état (étapes passées, assistant terminé)
 * dans la configuration du cœur (contexte plugin:assetsign, retiré à la désinstallation).
 *
 * Ajout propre à AssetSign : l'ouverture automatique (shouldOpenAutomatically()), demandée par
 * l'issue : à la première visite de la page de configuration, tant que l'assistant n'est pas
 * terminé et qu'une étape reste à faire, une fois par session.
 */
final class SetupWizard
{
   public const STATE_DONE     = 'done';
   public const STATE_TODO     = 'todo';
   public const STATE_OPTIONAL = 'optional';

   /** État de l'assistant dans le contexte de configuration du plugin (retiré à la désinstallation). */
   public const KEY_FINISHED = 'setup_wizard_finished';
   public const KEY_SKIPPED  = 'setup_wizard_skipped';

   /** Ouverture automatique déjà faite dans cette session (une seule fois par connexion). */
   public const SESSION_OPENED = 'plugin_assetsign_setup_wizard_opened';

   public const PAGE = '/plugins/assetsign/front/setup.php';
   public const CONFIG_PAGE = '/plugins/assetsign/front/config.php';

    /**
     * @var array<string, array{
     *     title: string, description: string, state: \Closure(): string, url: string, path: string,
     *     right: array{0: string, 1: int}|null,
     * }>
     */
   private array $steps = [];

    /**
     * @param \Closure(string): array<string, string> $load lecture de la configuration (contexte)
     * @param \Closure(string, array<string, string>): void $save écriture de la configuration
     */
   public function __construct(
       private readonly string $context,
       private readonly \Closure $load,
       private readonly \Closure $save,
   ) {
   }

    /**
     * Assistant d'AssetSign pour une entité (les réglages du plugin sont propres à chaque entité,
     * hérités des entités parentes), branché sur la configuration du cœur.
     */
   public static function forPlugin(int $entitiesId): self {
       $wizard = new self(
           Compat\Http::CONFIG_CONTEXT,
           static fn (string $context): array => \Config::getConfigurationValues(
               $context,
               [self::KEY_FINISHED, self::KEY_SKIPPED],
           ),
           static function (string $context, array $values): void {
               \Config::setConfigurationValues($context, $values);
           },
       );
       $config = Config::getForEntity($entitiesId);
       $fields = $config->fields;
       $configUrl = self::rootDoc() . self::CONFIG_PAGE . '?entities_id=' . $entitiesId . '&wizard=1';
       $menu = __('Configuration > Plugins > AssetSign', 'assetsign');

       return $wizard
           ->addStep(
               'itemtypes',
               __('Choisir les types de matériel suivis', 'assetsign'),
               __('Seuls les types de matériel cochés déclenchent une fiche à signer (ordinateurs, écrans, téléphones...). Sans choix enregistré, les ordinateurs, écrans, périphériques et téléphones sont suivis.', 'assetsign'),
               static fn (): string => $config->getManagedItemtypes() !== [] ? self::STATE_DONE : self::STATE_TODO,
               $configUrl . '#tab-general',
               $menu . ' > ' . __('Général', 'assetsign'),
           )
           ->addStep(
               'triggers',
               __('Choisir ce qui déclenche une fiche', 'assetsign'),
               __('Une fiche part quand un matériel est affecté à un utilisateur, quand il est rendu, ou quand son état change. Sans aucun déclencheur, aucune fiche ne part seule : il faut alors la créer à la main.', 'assetsign'),
               static fn (): string => self::hasTrigger($config) ? self::STATE_DONE : self::STATE_TODO,
               $configUrl . '#tab-handover',
               $menu . ' > ' . __('Fiches signées', 'assetsign') . ' > ' . __('Attribution', 'assetsign'),
           )
           ->addStep(
               'templates',
               __('Relire les modèles de fiche', 'assetsign'),
               __('Le modèle donne le texte de la fiche d\'attribution et de la fiche de restitution. Des modèles sont livrés : relisez-les et adaptez-les à votre organisation avant le premier envoi.', 'assetsign'),
               static fn (): string => Template::getDefaultFor(Assetsign::TYPE_HANDOVER, $entitiesId) !== null
                   && Template::getDefaultFor(Assetsign::TYPE_RETURN, $entitiesId) !== null
                   ? self::STATE_DONE
                   : self::STATE_TODO,
               // Issue #606 : les gabarits se gèrent dans les intitulés de GLPI.
               Template::canView() ? Template::getSearchURL() : $configUrl . '#tab-handover',
               __('Configuration > Intitulés', 'assetsign') . ' > ' . Template::getTypeName(2),
           )
           ->addStep(
               'identity',
               __('Mettre le nom et le logo de l\'organisation', 'assetsign'),
               __('Le nom de la société et le logo s\'impriment en tête des fiches signées. Facultatif : sans eux, la fiche reste valable.', 'assetsign'),
               static fn (): string => trim((string) ($fields['company_name'] ?? '')) !== ''
                   || Config::getEffectiveLogoDocumentId($entitiesId, (int) ($fields['logo_documents_id'] ?? 0)) > 0
                   ? self::STATE_DONE
                   : self::STATE_OPTIONAL,
               $configUrl . '#tab-general',
               $menu . ' > ' . __('Général', 'assetsign'),
           )
           ->addStep(
               'signature',
               __('Choisir qui signe en plus de l\'utilisateur', 'assetsign'),
               __('Délégation de signature, contre-signature d\'un responsable et signature du technicien. Facultatif : sans ces options, seul l\'utilisateur qui reçoit ou rend le matériel signe.', 'assetsign'),
               static fn (): string => self::hasExtraSignature($fields) ? self::STATE_DONE : self::STATE_OPTIONAL,
               $configUrl . '#tab-delegation',
               $menu . ' > ' . __('Fiches signées', 'assetsign') . ' > ' . __('Délégation de signature', 'assetsign'),
           )
           ->addStep(
               'charters',
               __('Ajouter la charte informatique', 'assetsign'),
               __('La charte informatique peut être signée avec la fiche ou par campagne. Facultatif tant que la campagne de signature est désactivée ; à faire si elle est activée sans charte active.', 'assetsign'),
               static fn (): string => self::charterState($entitiesId, $fields),
               $configUrl . '#tab-charters',
               $menu . ' > ' . __('Chartes informatiques', 'assetsign'),
           )
           ->addStep(
               'notifications',
               __('Activer les notifications et l\'envoi d\'e-mails de GLPI', 'assetsign'),
               __('Le lien de signature et les relances partent par les notifications de GLPI. Activez les notifications et le suivi par e-mail, réglez le serveur d\'envoi (SMTP), puis envoyez un e-mail de test.', 'assetsign'),
               static fn (): string => self::notificationsEnabled() ? self::STATE_DONE : self::STATE_TODO,
               self::rootDoc() . '/front/setup.notification.php',
               __('Configuration > Notifications', 'assetsign'),
               ['config', UPDATE],
           )
           ->addStep(
               'rights',
               __('Donner les droits aux profils', 'assetsign'),
               __('À l\'installation, seuls les profils Admin et Technician reçoivent le droit de créer des fiches. Ouvrez l\'onglet AssetSign de chaque profil qui remet du matériel.', 'assetsign'),
               static fn (): string => Profile::otherProfilesHaveRights() ? self::STATE_DONE : self::STATE_TODO,
               \Profile::getSearchURL(false),
               __('Administration > Profils > (profil) > AssetSign', 'assetsign'),
               ['profile', READ],
           );
   }

    /** Racine des adresses de GLPI (vide quand GLPI est servi à la racine du site). */
   public static function rootDoc(): string {
       global $CFG_GLPI;

       return (string) ($CFG_GLPI['root_doc'] ?? '');
   }

    /**
     * Déclare une étape. Le lien est un chemin de GLPI (« /… »), jamais une adresse extérieure.
     *
     * @param \Closure(): string            $state STATE_DONE, STATE_TODO ou STATE_OPTIONAL
     * @param array{0: string, 1: int}|null $right droit nécessaire pour voir l'étape
     */
   public function addStep(
       string $key,
       string $title,
       string $description,
       \Closure $state,
       string $url,
       string $path,
       ?array $right = null,
   ): self {
      if (preg_match('/^[a-z0-9_]+$/', $key) !== 1 || isset($this->steps[$key])) {
          throw new \InvalidArgumentException(sprintf('Invalid or duplicate step key "%s".', $key));
      }
      if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
          throw new \InvalidArgumentException(sprintf('Step "%s" must link to a GLPI page.', $key));
      }
       $this->steps[$key] = [
           'title'       => $title,
           'description' => $description,
           'state'       => $state,
           'url'         => $url,
           'path'        => $path,
           'right'       => $right,
       ];

       return $this;
   }

    /**
     * Étapes visibles avec le profil actif, leur état calculé et le choix « Passer ».
     *
     * @return list<array{
     *     key: string, title: string, description: string, state: string, skipped: bool, url: string,
     *     path: string,
     * }>
     */
   public function steps(): array {
       $skipped = $this->skipped();
       $steps = [];
      foreach ($this->steps as $key => $step) {
         if ($step['right'] !== null && !Session::haveRight($step['right'][0], $step['right'][1])) {
             continue;
         }
          $state = ($step['state'])();
         if (!in_array($state, [self::STATE_DONE, self::STATE_TODO, self::STATE_OPTIONAL], true)) {
             throw new \InvalidArgumentException(sprintf('Invalid state "%s" for step "%s".', $state, $key));
         }
          $steps[] = [
              'key'         => $key,
              'title'       => $step['title'],
              'description' => $step['description'],
              'state'       => $state,
              'skipped'     => $state !== self::STATE_DONE && in_array($key, $skipped, true),
              'url'         => $step['url'],
              'path'        => $step['path'],
          ];
      }

       return $steps;
   }

    /**
     * Avancement : étapes faites, et étapes encore à faire (ni faites, ni passées, ni facultatives).
     *
     * @param list<array{state: string, skipped: bool}>|null $steps
     * @return array{done: int, total: int, remaining: int}
     */
   public function progress(?array $steps = null): array {
       $steps ??= $this->steps();
       $done = 0;
       $remaining = 0;
      foreach ($steps as $step) {
         if ($step['state'] === self::STATE_DONE) {
             $done++;
         } else if ($step['state'] === self::STATE_TODO && !$step['skipped']) {
             $remaining++;
         }
      }

       return ['done' => $done, 'total' => count($steps), 'remaining' => $remaining];
   }

   public function isFinished(): bool {
       return ($this->values()[self::KEY_FINISHED] ?? '0') === '1';
   }

    /**
     * Ouverture automatique à la place de la page de configuration : assistant ni terminé ni passé,
     * au moins une étape encore à faire, et pas déjà ouvert seul dans cette session. Une
     * installation déjà configurée (rien à faire) n'est donc jamais interrompue.
     *
     * @param array<string, mixed> $session session de la personne (marquée à l'ouverture)
     */
   public function shouldOpenAutomatically(array &$session): bool {
      if (!empty($session[self::SESSION_OPENED]) || $this->isFinished()) {
          return false;
      }
      if ($this->progress()['remaining'] === 0) {
          return false;
      }
       $session[self::SESSION_OPENED] = true;

       return true;
   }

    /**
     * Action de l'utilisateur (formulaire POST de front/setup.php) : skip, unskip, finish, reopen.
     * Une clé d'étape inconnue ou une action inconnue est refusée.
     */
   public function handle(string $action, string $step = ''): void {
      if (in_array($action, ['skip', 'unskip'], true) && !isset($this->steps[$step])) {
          throw new \InvalidArgumentException(sprintf('Unknown step "%s".', $step));
      }
       $skipped = $this->skipped();
      match ($action) {
          'skip'   => $this->writeSkipped([...$skipped, $step]),
          'unskip' => $this->writeSkipped(array_diff($skipped, [$step])),
          'finish' => $this->write(self::KEY_FINISHED, '1'),
          'reopen' => $this->write(self::KEY_FINISHED, '0'),
          default  => throw new \InvalidArgumentException(sprintf('Unknown action "%s".', $action)),
      };
   }

    /** État de l'assistant retiré à la désinstallation. */
   public static function uninstall(): void {
       \Config::deleteConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::KEY_FINISHED, self::KEY_SKIPPED]);
   }

    /** Au moins un déclencheur automatique de fiche (affectation, restitution ou changement d'état). */
   public static function hasTrigger(Config $config): bool {
       $fields = $config->fields;
      foreach (['sign_on_assignment', 'sign_on_reassignment', 'sign_on_return'] as $key) {
         if (!empty($fields[$key])) {
             return true;
         }
      }

       return $config->getHandoverStates() !== [] || $config->getReturnStates() !== [];
   }

    /** @param array<string, mixed> $fields */
   public static function hasExtraSignature(array $fields): bool {
      foreach (['enable_signature_delegation', 'enable_co_signature', 'technician_signature_handover', 'technician_signature_return'] as $key) {
         if (!empty($fields[$key])) {
             return true;
         }
      }

       return false;
   }

    /**
     * Charte : faite avec une charte active (ou l'adresse d'une charte), à faire si la campagne de
     * signature est activée sans charte, facultative sinon.
     *
     * @param array<string, mixed> $fields
     */
   public static function charterState(int $entitiesId, array $fields): string {
       $hasCharter = trim((string) ($fields['charter_url'] ?? '')) !== '';
      foreach (Charter::listForConfig($entitiesId) as $charter) {
          $hasCharter = $hasCharter || !empty($charter['is_active']);
      }
      if ($hasCharter) {
          return self::STATE_DONE;
      }

       return empty($fields['charter_campaign_enabled']) ? self::STATE_OPTIONAL : self::STATE_TODO;
   }

    /** Notifications de GLPI et suivi par e-mail activés (Configuration > Notifications). */
   public static function notificationsEnabled(): bool {
       global $CFG_GLPI;

       return !empty($CFG_GLPI['use_notifications']) && !empty($CFG_GLPI['notifications_mailing']);
   }

    /** @return list<string> */
   private function skipped(): array {
       $decoded = json_decode($this->values()[self::KEY_SKIPPED] ?? '[]', true);

       return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
   }

    /** @return array<string, string> */
   private function values(): array {
       return ($this->load)($this->context);
   }

   private function write(string $key, string $value): void {
       ($this->save)($this->context, [$key => $value]);
   }

    /** @param array<string> $skipped */
   private function writeSkipped(array $skipped): void {
       $this->write(self::KEY_SKIPPED, (string) json_encode(array_values(array_unique($skipped))));
   }
}
