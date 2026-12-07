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

// Qualifie explicitement (plutot que "Notification\DefaultNotificationContent") :
// le "use Notification;" ci-dessus fait resoudre tout prefixe "Notification\..."
// contre la classe globale \Notification importee, pas contre le sous-namespace
// GlpiPlugin\Assetsign\Notification: constate en conditions reelles (plugin:install
// --force echouait avec "Attempted to load class DefaultNotificationContent from
// namespace Notification").
use GlpiPlugin\Assetsign\Notification\DefaultNotificationContent;
use GlpiPlugin\Assetsign\Notification\NotificationTexts;
use Notification;
use Notification_NotificationTemplate;
use NotificationTarget;
use NotificationTemplate;
use NotificationTemplateTranslation;

/**
 * Cible et contenu des notifications de remise. Resolue automatiquement par
 * GLPI pour l'itemtype namespace GlpiPlugin\Assetsign\Assetsign (convention de nom
 * NotificationTarget::getInstanceClass, aucun hook a enregistrer).
 *
 * @extends NotificationTarget<Assetsign>
 */
class NotificationTargetAssetsign extends NotificationTarget
{
    /**
     * Types de cible personnalises pour le beneficiaire et le technicien d'une
     * remise (champs users_id / users_id_tech de glpi_plugin_assetsign_assetsigns).
     *
     * Volontairement PAS Notification::ITEM_USER / ITEM_TECH_IN_CHARGE : ces
     * types natifs font un INNER JOIN sur Profile_User (cf.
     * NotificationTarget::getProfileJoinCriteria()) qui exige que l'utilisateur
     * possede un profil GLPI actif dans l'entite, sans quoi GLPI l'ignore
     * silencieusement: aucune erreur, aucun log, simplement aucun e-mail
     * envoye. Verifie en conditions reelles : ITEM_TECH_IN_CHARGE ne notifiait
     * JAMAIS le technicien dans cet environnement de test, malgre un profil
     * actif en base, un e-mail configure et users_id_tech correctement rempli.
     * Or la plupart des beneficiaires (employes synchronises depuis l'Active
     * Directory pour la seule gestion de parc) et bien des techniciens n'ont
     * pas ce type de profil. Ces types personnalises notifient directement
     * l'adresse e-mail de l'utilisateur, sans exiger de droits GLPI
     * (cf. addSpecificTargets()).
     */
   public const TARGET_BENEFICIARY = 900001;
   public const TARGET_TECHNICIAN  = 900002;
    /**
     * Compte delegue pour signer (cf. Assetsign::delegateSignatureTo(), issue
     * #115) : meme motif que TARGET_BENEFICIARY/TARGET_TECHNICIAN ci-dessus
     * (notification directe par e-mail, sans exiger de droit/profil GLPI).
     */
   public const TARGET_DELEGATE = 900003;
    /**
     * Responsable hierarchique du beneficiaire, snapshote comme
     * contre-signataire (cf. Assetsign::launchWorkflow(), issue #143). Meme
     * motif que TARGET_BENEFICIARY/TECHNICIAN/DELEGATE ci-dessus (notification
     * directe par e-mail, sans exiger de droit/profil GLPI).
     */
   public const TARGET_COSIGNER = 900004;

   public function getEvents(): array {
       return [
           'new'           => __('Nouvelle attribution de matériel', 'assetsign'),
           'reminder'      => __('Relance de signature', 'assetsign'),
           'signed'        => __('Document signé', 'assetsign'),
           'expired'       => __('Document expiré', 'assetsign'),
           'expiring_soon' => __('Document sur le point d\'expirer', 'assetsign'),
           'delegated'     => __('Signature déléguée', 'assetsign'),
           // Information du beneficiaire d'origine quand la delegation est
           // faite par un tiers (revue de securite marketplace 2.6.0).
           'delegated_beneficiary' => __('Votre signature a été déléguée', 'assetsign'),
           // Signatures multiples (issue #143) : le beneficiaire vient de
           // signer, la fiche attend desormais la contre-signature du
           // responsable hierarchique.
           'cosignature_requested' => __('Contre-signature requise', 'assetsign'),
           // Issue #179 : feuille restee en brouillon (rappel au technicien).
           'draft_pending' => __('Feuille restée en brouillon', 'assetsign'),
           // Issue #193 : pret temporaire arrivant a echeance.
           'loan_due' => __('Prêt arrivant à échéance', 'assetsign'),
       ];
   }

   public function addAdditionalTargets($event = '') {
       /** @var Assetsign $assetsign */
       $assetsign = $this->obj;
       // Signatures multiples (issue #143) : une fois la fiche passee en
       // attente de contre-signature, "reminder" doit relancer le
       // RESPONSABLE (qui doit encore agir), pas le beneficiaire (qui a deja
       // signe) : meme raisonnement que l'exclusion de "delegated" ci-dessous.
       $awaitingCosignature = (int) ($assetsign->fields['status'] ?? 0) === Assetsign::STATUS_AWAITING_COSIGNATURE;

       // Le beneficiaire recoit deja des relances periodiques pendant la meme
       // fenetre (evenement "reminder", cf. Assetsign::runReminders()) : lui envoyer
       // aussi "expiring_soon" (qui s'adresse au technicien, pas a lui) ferait
       // doublon. Tous les autres evenements le concernent directement, SAUF
       // "delegated" (issue #115) : c'est justement le DELEGUE, pas le
       // beneficiaire d'origine (deja informe implicitement en initiant lui-meme
       // la delegation en self-service, ou par le technicien qui l'a faite a sa
       // place), qui doit recevoir le nouveau lien de signature. Meme exclusion
       // pour "cosignature_requested" (issue #143) : le beneficiaire vient
       // justement de signer, c'est le responsable qui doit etre notifie.
      if ($awaitingCosignature && $event === 'reminder') {
          $this->addTarget(self::TARGET_COSIGNER, __('Responsable hiérarchique', 'assetsign'));
      } else if (!in_array($event, ['expiring_soon', 'delegated', 'cosignature_requested', 'draft_pending'], true)) {
          $this->addTarget(self::TARGET_BENEFICIARY, __('Bénéficiaire', 'assetsign'));
      }

       // Le technicien qui a declenche la remise (users_id_tech) est notifie sur
       // les evenements qui appellent une action de sa part : une fois signee (pour
       // archivage/suivi), si elle expire sans signature (sans quoi personne cote IT
       // n'est jamais informe qu'un document est reste sans suite : seul le
       // beneficiaire, qui n'a justement pas signe, recevait l'e-mail), et surtout
       // AVANT l'expiration reelle (evenement "expiring_soon", cf. Assetsign::
       // runExpiryWarnings()) : sans cette alerte anticipee, le technicien n'apprend
       // qu'un document est reste sans suite qu'une fois le lien deja invalide, trop
       // tard pour relancer le beneficiaire autrement (appel, passage sur place).
      if (in_array($event, ['signed', 'expired', 'expiring_soon', 'draft_pending', 'loan_due'], true)) {
          $this->addTarget(self::TARGET_TECHNICIAN, __('Technicien', 'assetsign'));
      }

      if ($event === 'delegated') {
          $this->addTarget(self::TARGET_DELEGATE, __('Délégué', 'assetsign'));
      }

       // Le responsable hierarchique (issue #143) recoit : l'invitation
       // initiale a contre-signer, une relance pendant que c'est lui le
       // signataire attendu (ci-dessus), et la confirmation finale une fois
       // la fiche reellement signee (au meme titre que le beneficiaire/
       // technicien ci-dessus) : mais pas "expiring_soon" (deja recu par le
       // technicien, meme choix que pour le beneficiaire).
      if ($event === 'cosignature_requested'
          || ($event === 'expired' && $awaitingCosignature)
          || ($event === 'signed' && (int) ($assetsign->fields['cosigner_users_id'] ?? 0) > 0)
      ) {
          $this->addTarget(self::TARGET_COSIGNER, __('Responsable hiérarchique', 'assetsign'));
      }
   }

    /**
     * Point d'extension appele par NotificationTarget::addForTarget() pour tout
     * type de cible non reconnu nativement: ici, nos TARGET_BENEFICIARY/TECHNICIAN.
     */
   public function addSpecificTargets($data, $options) {
       $target = (int) ($data['items_id'] ?? 0);

      if ($target === self::TARGET_BENEFICIARY) {
          $this->addUserFieldByEmail('users_id');
      } else if ($target === self::TARGET_TECHNICIAN) {
          $this->addUserFieldByEmail('users_id_tech');
      } else if ($target === self::TARGET_DELEGATE) {
          $this->addUserFieldByEmail('delegated_users_id');
      } else if ($target === self::TARGET_COSIGNER) {
          $this->addUserFieldByEmail('cosigner_users_id');
      }
   }

    /**
     * Notifie directement l'utilisateur porte par le champ $field de la remise
     * courante (users_id ou users_id_tech), par e-mail, sans passer par le
     * mecanisme de jointure sur profil de GLPI (cf. le commentaire sur
     * TARGET_BENEFICIARY/TARGET_TECHNICIAN plus haut).
     */
   private function addUserFieldByEmail(string $field): void {
       /** @var Assetsign $assetsign */
       $assetsign = $this->obj;

       $usersId = (int) ($assetsign->fields[$field] ?? 0);
      if ($usersId <= 0) {
          return;
      }

       $user = new \User();
      if (!$user->getFromDB($usersId)) {
          return;
      }

       $email = \UserEmail::getDefaultForUser($user->getID());
      if (empty($email)) {
          return; // cf. gestion d'erreur "utilisateur sans e-mail" (section 6 de la spec)
      }

       $this->addToRecipientsList([
           'language' => $user->fields['language'] ?: ($GLOBALS['CFG_GLPI']['language'] ?? 'en_GB'),
           'name'     => formatUserName(0, $user->fields['name'], $user->fields['realname'], $user->fields['firstname']),
           'email'    => $email,
       ]);
   }

   public function addDataForTemplate($event, $options = []) {
       /** @var Assetsign $assetsign */
       $assetsign = $this->obj;

       $events = $this->getAllEvents();
       $this->data['##assetsign.action##'] = $events[$event] ?? '';
       $this->data['##assetsign.id##']     = (string) $assetsign->getID();
       $this->data['##assetsign.type##']   = Assetsign::getTypes()[(int) $assetsign->fields['type']] ?? '';

       $item = $assetsign->getTargetItem();
       $this->data['##assetsign.item.name##'] = $item['name'] ?? '';
       // Issue #376 : lieux du materiel et du beneficiaire, vides sans lieu (valeurs
       // echappees par GLPI dans la version HTML de l'e-mail).
       $this->data['##assetsign.location##'] = $assetsign->getItemLocationName();
       $this->data['##assetsign.user.location##'] = $assetsign->getBeneficiaryLocationName();

       $user = $assetsign->getBeneficiary();
       $this->data['##assetsign.user.name##'] = formatUserName(0, $user['name'] ?? '', $user['realname'] ?? '', $user['firstname'] ?? '');

       $this->data['##assetsign.sign_url##'] = $assetsign->getSignUrl();
       $this->data['##assetsign.deadline##'] = $assetsign->getExpiryDate() ?? '';
       // Issue #179 : lien vers la fiche (pour le technicien).
       global $CFG_GLPI;
       $this->data['##assetsign.url##'] = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/assetsign/front/assetsign.form.php?id=' . $assetsign->getID();
       // Issue #193 : date de retour prevue d'un pret, vide pour une attribution definitive.
       $this->data['##assetsign.loan_until##'] = !empty($assetsign->fields['loan_until']) ? (string) \Html::convDate((string) $assetsign->fields['loan_until']) : '';

       // Delegation de signature (issue #115) : vide si aucune delegation
       // active, non seulement pour l'evenement "delegated" - un gabarit
       // personnalise pourrait vouloir les afficher ailleurs (ex: "signed").
       $delegate = $assetsign->getDelegate();
       $this->data['##assetsign.delegate.name##'] = $delegate
           ? formatUserName(0, $delegate['name'] ?? '', $delegate['realname'] ?? '', $delegate['firstname'] ?? '')
           : '';
       $this->data['##assetsign.delegation.reason##'] = (string) ($assetsign->fields['delegation_reason'] ?? '');
       $delegatedBy = new \User();
       $this->data['##assetsign.delegation.by##'] = (int) ($assetsign->fields['delegated_by_users_id'] ?? 0) > 0
           && $delegatedBy->getFromDB((int) $assetsign->fields['delegated_by_users_id'])
           ? formatUserName(0, $delegatedBy->fields['name'], $delegatedBy->fields['realname'], $delegatedBy->fields['firstname'])
           : '';

       // Signatures multiples (issue #143) : vide si aucune contre-signature
       // requise, meme raisonnement que delegate.name ci-dessus.
       $cosigner = $assetsign->getCosigner();
       $this->data['##assetsign.cosigner.name##'] = $cosigner
           ? formatUserName(0, $cosigner['name'] ?? '', $cosigner['realname'] ?? '', $cosigner['firstname'] ?? '')
           : '';

       $this->getTags();
      foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
         if (!isset($this->data[$tag])) {
            $this->data[$tag] = $values['label'];
         }
      }
   }

   public function getTags() {
       $tags = [
           'assetsign.action'    => __('Événement', 'assetsign'),
           'assetsign.id'        => __('Identifiant', 'assetsign'),
           'assetsign.type'      => __('Type d\'attribution', 'assetsign'),
           'assetsign.item.name' => __('Matériel', 'assetsign'),
           'assetsign.user.name' => __('Bénéficiaire', 'assetsign'),
           'assetsign.location'  => __('Lieu du matériel', 'assetsign'),
           'assetsign.user.location' => __('Lieu du bénéficiaire', 'assetsign'),
           'assetsign.sign_url'  => __('Lien de signature', 'assetsign'),
           'assetsign.deadline'  => __('Date limite de signature', 'assetsign'),
           'assetsign.url'       => __('Lien vers la fiche', 'assetsign'),
           'assetsign.loan_until' => __('Date de retour prévue (prêt)', 'assetsign'),
           'assetsign.delegate.name'      => __('Signataire délégué', 'assetsign'),
           'assetsign.delegation.reason'  => __('Motif de la délégation', 'assetsign'),
           'assetsign.delegation.by'      => __('Délégation faite par', 'assetsign'),
           'assetsign.cosigner.name'      => __('Responsable hiérarchique (contre-signataire)', 'assetsign'),
       ];

       foreach ($tags as $tag => $label) {
           $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
       }

       asort($this->tag_descriptions);
   }

    /**
     * Langues traduites (interface plugin ET notifications), en plus de la
     * traduction universelle 'fr_FR' toujours semee sous 'language' => ''
     * (cf. NotificationTemplate::getByLanguage() : `WHERE language IN
     * ($language, '') ORDER BY language DESC LIMIT 1`). Sans une ligne dediee
     * pour chacune, un destinataire dont le compte GLPI est dans une de ces
     * langues recevrait quand meme l'e-mail en francais: contrairement a
     * l'interface web du plugin (deja traduite via locales/<lang>.po).
     */
   private const NOTIFICATION_LANGUAGES = ['en_GB', 'es_ES', 'de_DE', 'it_IT', 'ru_RU'];

    /**
     * Seme les 5 notifications par defaut a l'installation (editables ensuite
     * dans Configuration > Notifications comme n'importe quelle notification
     * native GLPI). Idempotent : ne recree rien si deja present.
     *
     * Chaque gabarit recoit une traduction 'fr_FR' (ligne 'language' => '',
     * universelle) PLUS une ligne par langue de self::NOTIFICATION_LANGUAGES.
     */
   public static function install(): void {
       // Une seule notification par evenement, valable pour tous les types de
       // fiche (Assetsign, Restitution, et les types a venir) : le mot de type
       // exact est insere via le tag ##assetsign.type## (deja resolu par
       // addDataForTemplate() ci-dessus), pas besoin d'une notification par
       // type : cf. Notification\DefaultNotificationContent pour le contenu.
      foreach (array_keys((new self())->getEvents()) as $event) {
          $def = DefaultNotificationContent::forEvent($event);
          $existing = new Notification();
          $alreadyInstalled = $existing->getFromDBByCrit(['itemtype' => Assetsign::class, 'event' => $event]);

         if ($alreadyInstalled) {
            // Montee de version : ajoute uniquement les traductions manquantes
            // sur une installation existante (semee avant l'ajout de chaque
            // langue), sans toucher au reste ni recreer quoi que ce soit.
            foreach (self::NOTIFICATION_LANGUAGES as $language) {
                self::addMissingTranslation(self::getTemplateIdForEvent($event), $language, $def[$language]);
            }

            if (in_array($event, ['signed', 'expired', 'expiring_soon', 'draft_pending', 'loan_due'], true)) {
                self::migrateTechnicianTarget((int) $existing->getID());
            }
            continue;
         }

          $template = new NotificationTemplate();
          $templates_id = $template->add([
              'name'     => $def['name'],
              'itemtype' => Assetsign::class,
          ]);

          (new NotificationTemplateTranslation())->add([
              'notificationtemplates_id' => $templates_id,
              'language'                 => '',
              'subject'                  => $def['fr_FR']['subject'],
              'content_html'             => $def['fr_FR']['html'],
              'content_text'             => NotificationTexts::plainText($def['fr_FR']['html']),
          ]);

         foreach (self::NOTIFICATION_LANGUAGES as $language) {
             (new NotificationTemplateTranslation())->add([
                 'notificationtemplates_id' => $templates_id,
                 'language'                 => $language,
                 'subject'                  => $def[$language]['subject'],
                 'content_html'             => $def[$language]['html'],
                 'content_text'             => NotificationTexts::plainText($def[$language]['html']),
             ]);
         }

          $notification = new Notification();
          $notifications_id = $notification->add([
              'name'         => $def['name'],
              'entities_id'  => 0,
              'is_recursive' => 1,
              'itemtype'     => Assetsign::class,
              'event'        => $event,
              'is_active'    => 1,
          ]);

          (new Notification_NotificationTemplate())->add([
              'notifications_id'         => $notifications_id,
              'mode'                     => \Notification_NotificationTemplate::MODE_MAIL, // 'mailing', pas 'mail'
              'notificationtemplates_id' => $templates_id,
          ]);

         if (!in_array($event, ['expiring_soon', 'delegated', 'cosignature_requested', 'draft_pending'], true)) {
            (new NotificationTarget())->add([
              'notifications_id' => $notifications_id,
              'type'             => Notification::USER_TYPE,
              'items_id'         => self::TARGET_BENEFICIARY,
            ]);
         }

         if (in_array($event, ['signed', 'expired', 'expiring_soon', 'draft_pending', 'loan_due'], true)) {
            (new NotificationTarget())->add([
                'notifications_id' => $notifications_id,
                'type'             => Notification::USER_TYPE,
                'items_id'         => self::TARGET_TECHNICIAN,
            ]);
         }

         if ($event === 'delegated') {
            (new NotificationTarget())->add([
                'notifications_id' => $notifications_id,
                'type'             => Notification::USER_TYPE,
                'items_id'         => self::TARGET_DELEGATE,
            ]);
         }

         if ($event === 'cosignature_requested') {
            (new NotificationTarget())->add([
                'notifications_id' => $notifications_id,
                'type'             => Notification::USER_TYPE,
                'items_id'         => self::TARGET_COSIGNER,
            ]);
         }
      }
   }

    /**
     * Montee de version : remplace, pour une notification 'signed'/'expired'
     * deja installee, l'ancienne cible native Notification::ITEM_TECH_IN_CHARGE
     * (qui ne notifie jamais le technicien sans profil GLPI actif dans
     * l'entite, cf. commentaire sur TARGET_TECHNICIAN) par notre cible
     * personnalisee TARGET_TECHNICIAN. Idempotent.
     */
   private static function migrateTechnicianTarget(int $notifications_id): void {
       global $DB;

       $DB->delete(NotificationTarget::getTable(), [
           'notifications_id' => $notifications_id,
           'items_id'         => Notification::ITEM_TECH_IN_CHARGE,
       ]);

       $target = new NotificationTarget();
      if ($target->getFromDBByCrit(['notifications_id' => $notifications_id, 'items_id' => self::TARGET_TECHNICIAN])) {
          return;
      }

       $target->add([
           'notifications_id' => $notifications_id,
           'type'             => Notification::USER_TYPE,
           'items_id'         => self::TARGET_TECHNICIAN,
       ]);
   }

    /**
     * Retrouve le gabarit associe a l'evenement (via Notification_NotificationTemplate).
     */
   private static function getTemplateIdForEvent(string $event): int {
       global $DB;

       $notification = new Notification();
      if (!$notification->getFromDBByCrit(['itemtype' => Assetsign::class, 'event' => $event])) {
          return 0;
      }

      foreach ($DB->request([
           'FROM'  => Notification_NotificationTemplate::getTable(),
           'WHERE' => ['notifications_id' => $notification->getID()],
       ]) as $row) {
          return (int) $row['notificationtemplates_id'];
      }

       return 0;
   }

    /**
     * Ajoute la traduction $language pour le gabarit $templates_id si elle
     * n'existe pas deja (montee de version, idempotent).
     */
   private static function addMissingTranslation(int $templates_id, string $language, array $content): void {
      if ($templates_id <= 0) {
          return;
      }

       $translation = new NotificationTemplateTranslation();
      if ($translation->getFromDBByCrit(['notificationtemplates_id' => $templates_id, 'language' => $language])) {
          return;
      }

       $translation->add([
           'notificationtemplates_id' => $templates_id,
           'language'                 => $language,
           'subject'                  => $content['subject'],
           'content_html'             => $content['html'],
           'content_text'             => NotificationTexts::plainText($content['html']),
       ]);
   }

    /**
     * Retire les notifications, gabarits et cibles semes par install().
     * Sans cela, une desinstallation/reinstallation laisse les anciennes
     * lignes en place et le garde-fou d'idempotence d'install() empeche
     * toute correction ulterieure du seed (ex: changement de type de cible).
     */
   public static function uninstall(): void {
       global $DB;

       $notifIds = [];
      foreach ($DB->request(['FROM' => Notification::getTable(), 'WHERE' => ['itemtype' => Assetsign::class]]) as $row) {
          $notifIds[] = (int) $row['id'];
      }

      if ($notifIds === []) {
          return;
      }

       $templateIds = [];
      foreach ($DB->request([
           'FROM'  => Notification_NotificationTemplate::getTable(),
           'WHERE' => ['notifications_id' => $notifIds],
       ]) as $row) {
          $templateIds[] = (int) $row['notificationtemplates_id'];
      }

       $DB->delete(NotificationTarget::getTable(), ['notifications_id' => $notifIds]);
       $DB->delete(Notification_NotificationTemplate::getTable(), ['notifications_id' => $notifIds]);
       $DB->delete(Notification::getTable(), ['id' => $notifIds]);

      if ($templateIds !== []) {
          $DB->delete(NotificationTemplateTranslation::getTable(), ['notificationtemplates_id' => $templateIds]);
          $DB->delete(NotificationTemplate::getTable(), ['id' => $templateIds]);
      }
   }
}
