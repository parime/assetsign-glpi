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
use Migration;
use State;

/**
 * Configuration du plugin, une ligne par entite qui souhaite surcharger
 * les reglages par defaut (herites sinon de l'entite racine, id=0).
 */
class Config extends Compat\Base\ConfigBase
{
   public const RIGHTNAME = Profile::RIGHT_CONFIG;

   /*
    * Issue #163 : envoi des feuilles declenchees automatiquement (colonne confirm_before_sending,
    * creee booleenne par l'issue #170 puis etendue a 3 valeurs - 0 et 1 gardent leur sens).
    */
   public const SENDING_IMMEDIATE = 0; // envoi immediat (comportement historique)
   public const SENDING_CONFIRM   = 1; // fenetre si un technicien est devant la fiche, sinon immediat
   public const SENDING_MANUAL    = 2; // toujours en brouillon, envoi par bouton

   /** Issue #641 : réglages faits d'une liste d'États, tous enregistrés en JSON. */
   private const STATE_LISTS = [
       'handover_states', 'return_states', 'donation_states', 'vente_states', 'destruction_states', 'reforme_states',
       'retired_states', 'stock_states', 'stock_repair_states',
   ];

   /* Issue #174 : statut donne au materiel remis avec (handed_items_state). */
   public const HANDED_STATE_SAME_AS_MAIN = -1; // meme statut que le materiel principal
   public const HANDED_STATE_UNCHANGED    = 0;  // ne pas changer le statut

   /*
    * Issue #456 : entite de tous les tickets ouverts par le plugin (report_ticket_entity, TicketEntity).
    * Valeur speciale ajoutee en tete du choix d'entite, comme Entity::CONFIG_PARENT dans le coeur.
    */
   public const REPORT_TICKET_ENTITY_ACTIVE = -1; // entite d'origine : active du declarant ou du dossier (comportement historique)

   /** Issue #270 : types affichés sur les plans tant que l'administrateur n'a rien choisi. */
   public const FLOOR_PLAN_ITEMTYPES = '["Computer","NetworkEquipment","Phone","Printer"]';

   private const DEFAULTS = [
        'id'                                  => 0,
        'entities_id'                         => 0,
        'is_recursive'                        => 1,
        'sender_name'                         => 'GLPI - Gestion du parc',
        'sender_email'                        => '',
        'logo_documents_id'                   => 0,
        'logo_force_children'                 => 0,
        'company_name'                        => '',
        'protect_pdf'                         => 0,
        'enable_passport'                     => 1,
        'passport_retention_years'            => 3,
        'passport_visible_types'              => '[0,1,2,3,4,5,6,7]',
        'show_infocom_dates'                  => 1,
        'show_linked_tickets'                 => 1,
        'enable_health_score'                 => 1,
        'health_weight_age'                   => 30,
        'health_weight_incidents'              => 30,
        'health_weight_damage'                => 25,
        'health_weight_movements'             => 15,
        'health_weight_energy'                => 0,
        'health_score_good_threshold'         => 70,
        'health_score_warning_threshold'      => 40,
        'health_score_good_color'             => '#2fb344',
        'health_score_warning_color'          => '#f76707',
        'health_score_critical_color'         => '#d63939',
        'charter_url'                         => '',
        'charter_campaign_enabled'            => 0,
        'charter_renewal_months'              => 12,
        'charter_deadline_days'               => 30,
        'default_provider'                    => 'canvas',
        'provider_config'                     => '',
        'reminder_delays'                     => '3,7,7',
        'max_reminders'                       => 0,
        'link_validity_days'                  => 30,
        'expiry_warning_days'                  => 3,
        'draft_reminder_days'                 => 3,
        'signature_required'                  => 1,
        'enable_observations'                 => 0,
        'auto_attach_connected_items'         => 0,
        'confirm_before_sending'              => 1,
        'ignore_inventory_changes'            => 0,
        'assign_handed_items'                 => 1,
        'handed_items_state'                  => -1,
        'enable_don'                          => 0,
        'enable_vente'                        => 0,
        'enable_destruction'                  => 0,
        'enable_damage_annotation'            => 0,
        // Issue #369 : photos de l'etat des lieux reproduites dans le PDF signe (sinon empreintes seules).
        'photos_in_pdf'                       => 0,
        'enable_maintenance_signature'        => 0,
        'enable_movements'                    => 0,
        'enable_movement_signature'           => 0,
        // Delegation de signature (issue #115) : deux bascules independantes,
        // la seconde ne pouvant etre active QUE si la premiere l'est aussi
        // (self-service = un mode de delegation EN PLUS du mode
        // technicien/admin, jamais tout seul) - dependance appliquee cote
        // serveur dans upsertForEntity() ci-dessous, pas seulement en JS.
        'enable_signature_delegation'         => 0,
        'enable_self_service_delegation'      => 0,
        'show_qr_code'                        => 0,
        'enable_qr_label'                     => 1,
        // Issue #572 : informations de remise et adresses e-mail sur le PDF des fiches.
        'pdf_show_prepared_by'                => 1,
        'pdf_show_previous_assignee'          => 1,
        'pdf_show_handed_over_by'             => 1,
        'pdf_show_emails'                     => 1,
        'currency_symbol'                     => '€',
        'preview_watermark_text'              => 'APERÇU',
        'preview_watermark_opacity'           => 25,
        'sign_on_assignment'                  => 1,
        'sign_on_reassignment'                => 1,
        'sign_on_return'                      => 0,
        'managed_itemtypes'                   => '["Computer","Monitor","Peripheral","Phone"]',
        'handover_states'                     => '[]',
        'stock_states'                        => '[]',
        // Issue #554 : quantites du parc : États « en réparation », destinataires de l'alerte de stock bas.
        'stock_repair_states'                 => '[]',
        'stock_alert_users'                   => '[]',
        'stock_alert_groups'                  => '[]',
        'return_returned_state'               => 0,
        'return_damaged_state'                => 0,
        'return_missing_ticket'               => 1,
        'resolve_ticket_on_signature'         => 1,
        'return_states'                       => '[]',
        'donation_states'                     => '[]',
        'vente_states'                        => '[]',
        'destruction_states'                  => '[]',
        'reforme_states'                      => '[]',
        // Issue #508 : dates de l'onglet Gestion posees a la signature et au scan (AssetDates).
        'fill_use_date'                       => 0,
        'fill_inventory_date'                 => 0,
        // Issue #557 : licences et consommables sur les fiches (SheetSupply).
        'enable_license_lines'                => 0,
        'enable_consumable_lines'             => 0,
        'departure_check_licenses'            => 0,
        // Issue #323 : retour a distance (ReturnShipment) : desactive par defaut, aucun transporteur
        // n'est appele. Delais en jours apres la date d'envoi attendue ; 0 ou vide = aucun message.
        'enable_return_tracking'              => 0,
        'return_instructions'                 => '',
        'return_address'                      => '',
        'return_tracking_url'                 => '',
        'return_shipping_days'                => 7,
        'return_reminder_delays'              => '2,7',
        'return_escalation_days'              => 14,
        'return_manager_id'                   => 0,
        // Issue #373 : fiches de prêt depuis les réservations de GLPI (ReservedLoan).
        'enable_reserved_loans'               => 0,
        'reserved_loan_return_days'           => 0,
        // Issue #372 : approbation avant une fiche de sortie (DisposalRequest) : aucun type par defaut.
        'disposal_approval_types'             => '[]',
        'disposal_approver_id'                => 0,
        'disposal_approver_group_id'          => 0,
        'enable_residual_value'               => 1,
        'residual_value_duration_months'      => 60,
        'enable_decision_aid'                 => 1,
        'residual_value_low_threshold_percent' => 20,
        // Passeport environnemental (cf. ROADMAP.md V3, issue #80) : desactive
        // par defaut, meme convention que les autres modules optionnels du
        // Passeport materiel ci-dessus (enable_residual_value, enable_decision_aid...).
        'enable_environmental_passport'       => 0,
        // Benefice du reemploi / impact evite (cf. ROADMAP.md V3, issue #81) :
        // desactive par defaut, meme raisonnement que enable_environmental_passport
        // ci-dessus - depend entierement de deux saisies manuelles prealables
        // (empreinte carbone ET duree d'amortissement Infocom::sink_time) qu'aucune
        // instance existante n'a encore faites pour ce nouvel indicateur.
        'enable_reuse_benefit'                => 0,
        // --- Issue #553 : signature à distance sans compte GLPI (ExternalSignature) ---
        // Aucun type de fiche : option désactivée, la page publique n'existe pas (404).
        'external_sign_types'                 => '[]',
        'external_sign_code_email'            => 0,
        'external_sign_validity_days'         => 3,
        // --- Fin issue #553 ---
        // Signatures multiples (issue #143) : contre-signature du responsable
        // hierarchique du beneficiaire (User::users_id_supervisor), en plus
        // de la signature du beneficiaire lui-meme, pour une Attribution
        // (TYPE_HANDOVER) uniquement. Desactive par defaut, meme convention
        // "enable_*" opt-in que le reste de ce bloc.
        'enable_co_signature'                 => 0,
        // Issue #506 : signature du technicien de la fiche, en plus de celle du beneficiaire, sur les
        // fiches d'attribution et de restitution. Desactivee par defaut : rien ne change sans decision.
        'technician_signature_handover'       => 0,
        'technician_signature_return'         => 0,
        // Bandeau "documents a signer" sur la page d'accueil (issue #150) : ACTIF
        // par defaut, contrairement aux modules opt-in ci-dessus - c'est le seul
        // moyen pour un utilisateur sans adresse e-mail d'apprendre qu'un
        // document l'attend, et il ne s'affiche que si c'est le cas.
        'enable_pending_signatures_banner'    => 1,
        // Signature sur place, en presence d'un technicien (issue #152) : DESACTIVEE
        // par defaut - change le modele de securite (l'identite du signataire est
        // attestee par le technicien temoin, plus prouvee par sa propre connexion).
        'enable_in_person_signature'          => 0,
        // Issue #569 : espace « Mon équipe » du responsable (TeamSpace). Il montre des données de
        // personnes : désactivé par défaut.
        'enable_team_space'                   => 0,
        // Issue #275 : signer en tapant son nom (signature electronique simple, comme le trace).
        'allow_typed_signature'               => 1,
        // Depart d'un salarie (issue #157) : declencheurs automatiques du dossier de
        // restitution groupee, DESACTIVES par defaut (l'action manuelle « Preparer le
        // depart » reste toujours disponible). Delai en jours avant la date de fin du compte.
        'departure_on_deactivation'           => 0,
        'departure_on_end_date'               => 0,
        'departure_end_date_days'             => 7,
        // Issue #507 : Materiel a recuperer, delai d'alerte avant la date de fin du compte (jours,
        // 1 a 365) : valeur par defaut de la page front/recovery.php et des cartes du tableau de bord.
        'recovery_end_date_days'              => 30,
        // Issue #195 : ticket « Recuperation du materiel » pour l'equipe a la preparation d'un
        // depart. Aucun statut ni affectation n'est change automatiquement.
        'departure_ticket'                    => 1,
        // Issue #193 : pret temporaire - rappel X jours avant la date de retour prevue (0 = aucun)
        // et ticket « Retour de pret en retard » une fois l'echeance passee.
        'loan_reminder_days'                  => 3,
        'loan_overdue_ticket'                 => 1,
        // Issue #221 : arrivee d'un salarie - declencheurs automatiques du dossier d'arrivee,
        // DESACTIVES par defaut (un premier import de l'annuaire creerait sinon un ticket par
        // compte) ; l'action manuelle « Preparer l'arrivee » reste toujours disponible. Delai en
        // jours avant la date de debut du compte ; taches du ticket, une par ligne (vide = defaut).
        'arrival_on_creation'                 => 0,
        'arrival_on_reactivation'             => 0,
        'arrival_on_begin_date'               => 0,
        'arrival_begin_date_days'             => 14,
        'arrival_tasks'                       => '',
        // Issue #229 : blocs du plugin Fields imprimes sur la fiche (JSON d'identifiants). Aucun par
        // defaut : la fiche est remise au beneficiaire, un bloc peut porter des donnees internes.
        'fields_containers'                   => '[]',
        // Issue #231 : avis dans Teams, Slack ou Mattermost (webhook entrant). Format vide = aucun
        // avis ; l'adresse du webhook est chiffree (GLPIKey), jamais reaffichee.
        'chat_webhook_format'                 => '',
        'chat_webhook_url'                    => '',
        'chat_on_send'                        => 1,
        'chat_on_reminder'                    => 1,
        // Issue #224 : re-signature automatique quand la charte change (sinon, proposee).
        'charter_resign_on_change'            => 0,
        // Issue #222 : renouvellement du parc. Duree d'amortissement par defaut (annees) quand la
        // fiche financiere ne la precise pas, et changement groupe mensuel (desactive par defaut).
        'renewal_default_years'               => 4,
        'renewal_monthly_change'              => 0,
        'renewal_change_max'                  => Renewal::CHANGE_MAX_DEFAULT, // issue #615
        // Issue #273 : reference de document. Format vide = identifiant interne de la fiche
        // (comportement historique) ; regles du format dans DocumentReferenceFormat.
        'reference_format'                    => '',
        'reference_prefix'                    => '',
        'reference_seq_digits'                => DocumentReferenceFormat::DEFAULT_SEQ_DIGITS,
        'reference_yearly_reset'              => 0,
        // Issue #278 : mise en page des etiquettes QR (cf. QrLabelLayout). Texte vide = texte par
        // defaut (type, nom, numero de serie).
        'qr_label_preset'                     => 'a4_3x8',
        'qr_label_width'                      => 70,
        'qr_label_height'                     => 37,
        'qr_label_qr_size'                    => 30,
        'qr_label_font_size'                  => 8,
        'qr_label_spacing'                    => 0,
        'qr_label_margin'                     => 8,
        'qr_label_text_position'              => 'beside',
        'qr_label_cut_frame'                  => 1,
        'qr_label_text'                       => '',
        // Issue #274 : en-tete de maitrise documentaire (cartouche ISO) sur chaque page des PDF.
        // Desactive par defaut : aucun document ne change sans decision de l'administrateur.
        'doc_header_enabled'                  => 0,
        'doc_header_doc_type'                 => '',
        // Issue #280 : technicien de la fiche = technicien responsable du materiel s'il existe.
        // Desactive par defaut : la fiche garde la personne qui la genere, comme avant.
        'technician_from_item'                => 0,
        // Issue #513 : fiche d'un arrivant sans compte GLPI. Desactivee par defaut.
        'enable_newcomer_sheets'              => 0,
        // Issue #322 : attestation d'effacement exigee avant une sortie de materiel. Desactivee par
        // defaut ; l'administrateur choisit d'avertir ou de bloquer, et pour quels types de fiche.
        'wipe_requirement'                    => 0,
        'wipe_required_types'                 => '[3,4]',
        // Issue #456 : entite de tous les tickets du plugin. Par defaut, l'entite d'origine (active
        // du declarant ou du dossier), comme avant ; sinon l'entite choisie par l'administrateur.
        'report_ticket_entity'                => self::REPORT_TICKET_ENTITY_ACTIVE,
        // Issue #479 : comportement de « Signaler un probleme » (ReportRouting). Par defaut, le
        // ticket direct, comme avant ; formulaires du catalogue choisis par type de probleme.
        'report_mode'                         => ReportRouting::MODE_TICKET,
        'report_form_breakdown'               => 0,
        'report_form_damage'                  => 0,
        'report_form_loss'                    => 0,
        'report_form_theft'                   => 0,
        // Issue #498 : États d'un matériel retiré (perdu, volé, recyclé...), exclu du
        // renouvellement du parc, et place du symbole monétaire (après le montant par défaut).
        'retired_states'                      => '[]',
        'currency_before'                     => 0,
        // Issue #510 : duree de conservation des fiches terminees (Retention). Desactivee par
        // defaut ; la simulation compte sans rien modifier ; les PDF signes sont gardes par defaut.
        'sheet_retention_mode'                => 0,
        'sheet_retention_years'               => 5,
        'sheet_retention_delete_pdf'          => 0,
        // Issue #631 : valeur d'achat du materiel montree a la personne qui le detient.
        'show_purchase_value'                 => 0,
        // Issue #270 : plans des locaux et types de materiel affiches (FloorPlan), desactives par defaut.
        'enable_floor_plans'                  => 0,
        'floor_plan_itemtypes'                => self::FLOOR_PLAN_ITEMTYPES,
        // Issue #377 : application mobile hors ligne (OfflineApp), desactivee par defaut, et nombre de
        // jours de conservation des donnees sur l'appareil.
        'enable_offline_app'                  => 0,
        'offline_retention_days'              => OfflineApp::DEFAULT_RETENTION_DAYS,
        // Issue #268 : badges d'acces et actif personnalise qui les represente (Badge), desactives par defaut.
        'enable_badges'                       => 0,
        'badge_itemtype'                      => '',
        // Issue #673 : regroupements de lieux et de personnes (Grouping), desactives par defaut.
        'enable_groupings'                    => 0,
    ];

   public static function getTypeName($nb = 0): string {
       return __('AssetSign : Signature électronique', 'assetsign');
   }

   public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string {
      if ($item->getType() === 'Entity' && \Session::haveRight(self::$rightname, READ)) {
          return __('Assetsign & signature', 'assetsign');
      }
       return '';
   }

   public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool {
      if ($item->getType() !== 'Entity' || !\Session::haveRight(self::$rightname, READ)) {
          return false;
      }
       // Issue #330 : les réglages se font uniquement depuis la page du plugin ; l'onglet de
       // l'entité y mène directement, déjà positionné sur cette entité.
       global $CFG_GLPI;
       \Glpi\Application\View\TemplateRenderer::getInstance()->display('@assetsign/config_entity_tab.html.twig', [
           'entity_name' => \Dropdown::getDropdownName('glpi_entities', (int) $item->getID()),
           'config_url'  => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php?entities_id=' . (int) $item->getID(),
       ]);
       return true;
   }

    /**
     * Rendu du formulaire de la page du plugin (front/config.php, Configuration > Plugins >
     * AssetSign) pour l'entité choisie : seul endroit où se règle le plugin (issue #330).
     */
    /**
     * Issue #479 : sélecteurs du formulaire du catalogue, un par type de problème (formulaires
     * actifs, publiés, non supprimés, des entités de la personne qui règle).
     *
     * @param array<string, mixed> $fields
     * @return array<string, array{label: string, field: string, rand: int, form_dropdown: string}>
     */
   private static function reportFormDropdowns(array $fields): array {
       $labels = MyEquipment::getProblemTypes();
       $dropdowns = [];
      foreach (ReportRouting::FORM_FIELDS as $problem => $field) {
          $rand = crc32($field);
          $dropdowns[$problem] = [
              'label'    => $labels[$problem],
              'field'    => $field,
              'rand'     => $rand,
              'form_dropdown' => (string) \Glpi\Form\Form::dropdown([
                  'name'      => $field,
                  'value'     => (int) ($fields[$field] ?? 0),
                  'entity'    => $_SESSION['glpiactiveentities'] ?? [],
                  'condition' => ['is_active' => 1, 'is_deleted' => 0, 'is_draft' => 0],
                  'rand'      => $rand,
                  'display'   => false,
              ]),
          ];
      }
       return $dropdowns;
   }

    /**
     * Où continuer une fois une fonction facultative active : liens affichés sous sa case, seulement pour
     * les pages que le lecteur peut ouvrir ('' sinon).
     *
     * @return array{locations: string, mobile: string}
     */
   public static function optionLinks(self $config): array {
       global $CFG_GLPI;

       return [
           'locations' => !empty($config->fields['enable_floor_plans']) && \Location::canView() ? \Location::getSearchURL() : '',
           'mobile'    => !empty($config->fields['enable_offline_app']) && OfflineApp::getMenuContent() !== false
               ? $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/mobile.php'
               : '',
       ];
   }

   public static function showConfigForm(int $entities_id): void {
       $config = self::getForEntity($entities_id);

       $effectiveLogoId = self::getEffectiveLogoDocumentId($entities_id, (int) $config->fields['logo_documents_id']);
       $logoIsForced = $effectiveLogoId > 0 && $effectiveLogoId !== (int) $config->fields['logo_documents_id'];

       $logoDocument = null;
      if ($effectiveLogoId > 0) {
          $doc = new \Document();
         if ($doc->getFromDB($effectiveLogoId)) {
            $logoDocument = $doc;
         }
      }

       $previewHtml = (new Pdf\HandoverPdfBuilder())->renderPreview($entities_id);

       $stockSettings = StockThreshold::formData($entities_id, $config);
       \Glpi\Application\View\TemplateRenderer::getInstance()->display('@assetsign/config_form.html.twig', [
           'config'          => $config->fields,
           // Issue #590 : les chartes ont leur page ; la configuration n'en garde que les réglages généraux.
           // Issue #558 : conditions particulières par type de matériel (Fiches signées > Attribution).
           'specific_terms'    => Charter::canView() ? Charter::listForConfig($entities_id, true) : [],
           'can_edit_charters' => Charter::canCreate(),
           'charter_form_url'  => Charter::getFormURL(),
           // Issue #221 : liste effective des taches d'arrivee (la liste par defaut si vide).
           'arrival_tasks'   => implode("\n", Arrival::effectiveTasks((string) ($config->fields['arrival_tasks'] ?? ''))),
           // Issue #229 : blocs du plugin Fields proposes, et ceux deja retenus.
           'fields_available'  => FieldsPluginValues::isAvailable(),
           'fields_containers' => FieldsPluginValues::getContainers(),
           'fields_selected'   => FieldsPluginLogic::decodeContainerIds($config->fields['fields_containers'] ?? '[]'),
           // Issue #231 : seule la presence d'une adresse est transmise, jamais l'adresse elle-meme.
           'chat_webhook_configured' => Notification\ChatWebhook::isConfigured(
               (string) ($config->fields['chat_webhook_url'] ?? '')
           ),
           // Issue #347 : adresses internes pour les appels sortants (reglage global, administrateurs
           // de GLPI seulement) ; en GLPI 12, le cœur doit aussi autoriser le contexte du plugin.
           'http_allow_private'      => Compat\Http::allowsPrivateNetworks(),
           'http_can_edit_private'   => \Session::haveRight('config', UPDATE),
           'http_glpi12_context_hint' => class_exists(\Glpi\Toolbox\HttpClient::class) && !Compat\Http::glpiAllowsPrivateNetworks()
               ? Compat\Http::getErrorMessage(Compat\Http::ERROR_GLPI_CONTEXT) : '',
           // Issue #273 : prochain numero et exemple de reference.
           'reference_preview'    => $config->getReferencePreview(),
           'reference_variables' => DocumentReferenceFormat::getVariables(),
           // Issue #278 : mise en page des etiquettes QR.
           'qr_label_form'        => QrLabelLayout::formData(QrLabelLayout::normalize($config->fields)),
           'entity_id'       => $entities_id,
           // Issue #330 : choix de l'entité réglée, en tête de la page du plugin.
           'entity_name'     => \Dropdown::getDropdownName('glpi_entities', $entities_id),
           'entity_dropdown' => \Entity::dropdown([
               'name'      => 'entities_id',
               'value'     => $entities_id,
               'entity'    => $_SESSION['glpiactiveentities'] ?? [],
               'on_change' => 'this.form.submit()',
               'display'   => false,
           ]),
           // Issue #456 : entite des tickets de signalement, choisie parmi les entites actives de la
           // personne qui regle (controle refait a l'enregistrement), valeur speciale en tete comme
           // les reglages d'entite du coeur (Entity::CONFIG_PARENT).
           'report_ticket_entity_dropdown' => \Entity::dropdown([
               'name'    => 'report_ticket_entity',
               'value'   => (int) ($config->fields['report_ticket_entity'] ?? self::REPORT_TICKET_ENTITY_ACTIVE),
               'entity'  => $_SESSION['glpiactiveentities'] ?? [],
               'toadd'   => [self::REPORT_TICKET_ENTITY_ACTIVE => __('Entité d\'origine (déclarant ou dossier)', 'assetsign')],
               'rand'    => 456,
               'display' => false,
           ]),
           'sample_rename'   => SampleNames::formData(),
           // Issue #375 : état du scellement des PDF signés (page dédiée SealSettings::PAGE).
           'seal'            => SealSettings::display($entities_id),
           // Issue #509 : budget du service (page dédiée BudgetSettings::PAGE).
           'service_budget'  => BudgetSettings::summary($entities_id),
           // Issue #479 : signalement depuis « Mon matériel ».
           'report_modes'          => ReportRouting::getModes(),
           'report_form_dropdowns' => self::reportFormDropdowns($config->fields),
           'csrf_token'      => \Session::getNewCSRFToken(),
           // Jeton CSRF DEDIE au canal d'apercu en direct (live-preview.js),
           // totalement independant de celui du formulaire lui-meme
           // (ci-dessus, lu par le vrai bouton Enregistrer). Les deux sont a
           // usage unique : les faire cohabiter dans le MEME champ DOM fait
           // echouer l'un des deux en "Accès refusé" des qu'un appel
           // d'apercu en vol (case cochee, logo choisi...) consomme le jeton
           // juste avant que l'utilisateur ne clique Enregistrer : bug reel
           // persistant (constate encore apres une premiere tentative de
           // correctif qui se contentait de serialiser les appels d'apercu
           // ENTRE EUX sans les decoupler du vrai formulaire, cf.
           // TROUBLESHOOTING.md). Un jeton separe, jamais lu ni ecrit dans le
           // DOM du formulaire, elimine la course a la racine.
           //
           // IMPORTANT : Session::getNewCSRFToken() SANS argument reutilise en
           // realite le meme jeton deja genere dans la requete en cours
           // (variable globale $CURRENTCSRFTOKEN, cf. src/Session.php du
           // coeur GLPI) : un premier appel a getNewCSRFToken() (ci-dessus,
           // pour csrf_token) l'initialise, et un second appel SANS le
           // parametre $standalone=true renvoie EXACTEMENT LE MEME jeton, pas
           // un jeton independant. Le premier essai de decouplage ci-dessus
           // etait donc inoperant en pratique (les deux jetons etaient
           // silencieusement identiques): bug confirme encore present par
           // l'utilisateur apres ce premier essai. `true` genere un jeton
           // reellement standalone (non partage avec $CURRENTCSRFTOKEN).
           'preview_csrf_token' => \Session::getNewCSRFToken(true),
           'preview_html'    => $previewHtml,
           // Seul "canvas" est reellement implemente (cf. Provider\ProviderFactory) : Yousign et
           // DocuSeal ont ete retires du choix pour ne pas laisser un admin selectionner un
           // fournisseur qui ferait planter la creation de toute assetsign (RuntimeException non
           // rattrapee auparavant, cf. plugin_assetsign_item_assignment()).
           'providers'       => ['canvas' => __('Signature intégrée (canvas)', 'assetsign')],
           'itemtype_labels' => self::getItemtypeLabels(),
           'managed'         => $config->getManagedItemtypes(),
           // Issue #270 : plans des locaux.
           'floor_plan_labels' => FloorPlan::itemtypeLabels(),
           'floor_plan_chosen' => FloorPlan::itemtypesFor($entities_id),
           // Issue #377 : bornes de la conservation des donnees sur l'appareil.
           'offline_max_days' => OfflineApp::MAX_RETENTION_DAYS,
           // Issue #268 : badges d'accès.
           'badges'            => Badge::settings($config),
           // Issue #673 : liens vers les regroupements, une fois l'option active.
           'grouping_links'    => Grouping::configLinks($config),
           'option_links'      => self::optionLinks($config),
           'all_states'      => self::getAllStates(),
           'state_lists'     => $config->stateListsForm($entities_id),
           'can_edit'        => (bool) \Session::haveRight(self::$rightname, UPDATE),
           // Issue #554 : quantités et alerte de stock bas.
           'stock_settings'  => $stockSettings,
           'stock_users_dropdown'  => $stockSettings['users_dropdown'],
           'stock_groups_dropdown' => $stockSettings['groups_dropdown'],
           // Issue #498 : États déjà exclus par un autre onglet (don, vente, destruction, réforme).
           'retired_by_other' => self::stateNames($entities_id, array_diff($config->getDirectRetiredStates(), $config->getOwnRetiredStates())),
           // Issue #504 : sous-États exclus parce que leur État parent l'est.
           'retired_by_parent' => self::stateNames($entities_id, array_diff($config->getRetiredStates(), $config->getDirectRetiredStates())),
           'logo_document'   => $logoDocument,
           'logo_is_forced'  => $logoIsForced,
           // Issue #396 : encadre commun « Version du plugin » et son reglage global.
           'plugin_version'        => self::getPluginVersionStatus(),
           // Issue #512 : avancement de l'assistant de configuration, et retour vers lui quand la page
           // a été ouverte depuis une de ses étapes (wizard=1).
           'setup_wizard'          => self::setupWizardSummary($entities_id),
           'version_check_enabled' => self::isVersionCheckEnabled(),
           // Issue #555 : durée de garde des archives préparées (réglage global).
           'proof_export_days'     => ['value' => ProofExport::getRetentionDays(), 'max' => ProofExport::MAX_DAYS],
           // Issue #523 : intitulé de l'entrée du bandeau de l'interface simplifiée (réglage global).
           'helpdesk_menu'         => [
               'custom'     => HelpdeskMenu::getCustomLabel(),
               'default'    => HelpdeskMenu::getDefaultLabel(),
               'label'      => HelpdeskMenu::getLabel(),
               'max_length' => HelpdeskMenu::MAX_LENGTH,
           ],
           // Issue #606 : les gabarits se gèrent dans Configuration > Intitulés, ici un simple lien.
           'template_links'         => Template::linksForConfig($entities_id),
           'charter_list_url'       => Charter::canView() ? Charter::getListUrl(false, $entities_id) : '',
           // Issue #609 : seul mode qui utilise un formulaire du catalogue par problème.
           'report_form_mode'       => ReportRouting::MODE_FORM,
           'passport_type_labels'   => PassportEvent::getTypeLabels(),
           'passport_visible_types' => $config->getPassportVisibleTypes(),
           // Issue #322 : attestation d'effacement exigee.
           'wipe_mode_labels'    => WipeRequirement::getModeLabels(),
           'wipe_type_labels'    => WipeRequirement::getTypeLabels(),
           'wipe_required_types' => WipeRequirement::normalizeTypes($config->fields['wipe_required_types'] ?? '[]'),
           // Issue #372 : types de sortie a faire approuver.
           'disposal_type_labels'    => DisposalRequest::getExitLabels(),
           'disposal_approval_types' => DisposalRequest::normalizeTypes($config->fields['disposal_approval_types'] ?? '[]'),
           // Issue #553 : types de fiche signables sans compte GLPI.
           'external_sign_types' => ExternalSignature::normalizeTypes($config->fields['external_sign_types'] ?? '[]'),
           // Issue #510 : duree de conservation des fiches terminees et apercu des fiches concernees.
           'retention_modes'   => Retention::getModeLabels(),
           'retention_preview' => Retention::preview($entities_id),
           'retention_limits'  => ['min' => Retention::MIN_YEARS, 'max' => Retention::MAX_YEARS],
       ]);
   }

   /**
    * Issue #641 : les listes d'États de la page, par réglage.
    *
    * @return array<string, array<string, mixed>>
    */
   private function stateListsForm(int $entities_id): array {
       $states = MultipleChoice::states($entities_id);
       $lists = [];
      foreach (self::STATE_LISTS as $field) {
          $lists[$field] = $states->formData(
              StockThreshold::decodeIds($this->fields[$field] ?? ''),
              $field === 'retired_states' ? array_values(array_diff($this->getRetiredStates(), $this->getOwnRetiredStates())) : []
          );
      }
       return $lists;
   }

   /**
    * @param array<int> $ids
    * @return list<string> noms des États que la personne peut voir
    */
   private static function stateNames(int $entities_id, array $ids): array {
       return array_values(array_intersect_key(self::getAllStates(), array_flip(MultipleChoice::states($entities_id)->offered(array_values($ids)))));
   }

    /**
     * Issue #512 : encadré de l'assistant de configuration, juste après l'encadré « Version du plugin ».
     *
     * @return array{progress: array{done: int, total: int, remaining: int}, finished: bool, from_wizard: bool, url: string}
     */
   public static function setupWizardSummary(int $entities_id): array {
       $wizard = SetupWizard::forPlugin($entities_id);
       return [
           'progress'    => $wizard->progress(),
           'finished'    => $wizard->isFinished(),
           'from_wizard' => isset($_GET['wizard']),
           'url'         => SetupWizard::rootDoc() . SetupWizard::PAGE . '?entities_id=' . $entities_id,
       ];
   }

    /**
     * Formats d'image acceptes pour le logo, uploade directement depuis le
     * poste de l'admin (input type="file" classique, pas le composant de
     * televersement JS de GLPI) : traite ici comme n'importe quel fichier
     * genere par du code (meme convention que HandoverPdfBuilder::
     * storeAsDocument()) : deplace dans GLPI_TMP_DIR puis attache via
     * Document::add()/_filename, sans dependre du widget de televersement natif.
     */
   private const LOGO_ALLOWED_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

    /**
     * Issue #281 : au-dela, un petit fichier qui declare des dimensions enormes (bombe de
     * decompression) epuiserait la memoire au rendu du PDF et ferait echouer toutes les fiches de
     * l'entite. getimagesize() ne lit que l'en-tete, sans decompresser l'image.
     */
   public const LOGO_MAX_PIXELS = 3000;

   public static function isLogoTooLarge(string $path): bool {
       $size = @getimagesize($path);
       return $size !== false && ((int) $size[0] > self::LOGO_MAX_PIXELS || (int) $size[1] > self::LOGO_MAX_PIXELS);
   }

    /**
     * @return int L'ID du Document cree, ou 0 si l'upload est absent/invalide
     *             (message d'erreur ajoute a la session dans ce dernier cas).
     */
   public static function uploadLogo(array $file, int $entities_id): int {
      if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
          return 0; // aucun fichier selectionne : rien a faire, pas une erreur
      }

      if ($file['error'] !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
          \Session::addMessageAfterRedirect(__('Échec de l\'envoi du logo.', 'assetsign'), false, ERROR);
          return 0;
      }

       $extension = strtolower((string) pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
      if (!in_array($extension, self::LOGO_ALLOWED_EXTENSIONS, true) || @getimagesize($file['tmp_name']) === false) {
          \Session::addMessageAfterRedirect(__('Le logo doit être une image (PNG, JPG, GIF ou WEBP).', 'assetsign'), false, ERROR);
          return 0;
      }
      if (self::isLogoTooLarge($file['tmp_name'])) {
          \Session::addMessageAfterRedirect(
              sprintf(__('Le logo dépasse %1$d × %2$d pixels : choisissez une image plus petite.', 'assetsign'), self::LOGO_MAX_PIXELS, self::LOGO_MAX_PIXELS),
              false,
              ERROR
          );
          return 0;
      }

       $tmpName = 'assetsign_logo_' . bin2hex(random_bytes(16)) . '.' . $extension;
       // copy() (pas move_uploaded_file()) : GLPI 11 reconstruit en interne un
       // objet Symfony Request depuis $_FILES a certains points de la requete
       // (Session::isCron(), appele entre autres par Session::addMessageAfterRedirect()
       // plus loin dans Document::add()) : cette reconstruction tardive tente de
       // revalider le fichier a son chemin ORIGINAL ($file['tmp_name']). Le
       // deplacer avec move_uploaded_file() le fait disparaitre de ce chemin
       // avant cette revalidation, provoquant une exception fatale non rattrapee
       // ("The file ... does not exist"): bug reel signale par l'utilisateur
       // (page d'erreur generique sans trace, 500 a l'enregistrement du logo).
       // copy() laisse le fichier original en place (purge normalement par PHP
       // en fin de requete) : is_uploaded_file() a deja valide juste au-dessus
       // qu'il s'agit bien d'un upload legitime, copy() ne recree donc pas le
       // risque que cette verification existe pour ecarter.
      if (!copy($file['tmp_name'], GLPI_TMP_DIR . '/' . $tmpName)) {
          \Session::addMessageAfterRedirect(__('Échec de l\'envoi du logo.', 'assetsign'), false, ERROR);
          return 0;
      }

       return self::addLogoDocument($tmpName, $entities_id);
   }

    /**
     * Cree le Document du logo a partir d'un fichier deja controle et place dans GLPI_TMP_DIR sous
     * un nom genere par le plugin (jamais un nom venant de l'utilisateur) : partage par l'envoi du
     * formulaire et par l'import de configuration (issue #279).
     */
   public static function addLogoDocument(string $tmpName, int $entities_id): int {
       $document = new \Document();
       $documents_id = $document->add([
           'name'          => 'Logo assetsign & signature',
           'entities_id'   => $entities_id,
           '_filename'     => [$tmpName],
           '_tag_filename' => [$tmpName],
       ]);

       return $documents_id ?: 0;
   }

    /**
     * Envoie un e-mail de test a l'utilisateur courant (celui qui clique sur
     * le bouton), independamment du moteur de notifications GLPI (qui exige
     * une vraie assetsign pour resoudre ses tags ##assetsign.xxx##) : verifie
     * seulement que le serveur SMTP configure dans GLPI accepte l'envoi, avec
     * l'expediteur (sender_name/sender_email) de CETTE entite.
     * @return string Message d'erreur si l'envoi echoue, chaine vide si ok.
     */
   public static function sendTestEmail(int $entities_id): string {
       $userId = \Session::getLoginUserID();
       $email = \UserEmail::getDefaultForUser((int) $userId);
      if (!$email) {
          return __('Votre compte GLPI n\'a pas d\'adresse e-mail enregistrée.', 'assetsign');
      }

       $config = self::getForEntity($entities_id);
       $senderName = trim($config->fields['sender_name'] ?? '') ?: 'GLPI';
       $senderEmail = trim($config->fields['sender_email'] ?? '');

      try {
          $mailer = new \GLPIMailer();
          $mail = $mailer->getEmail();
         if ($senderEmail !== '') {
             $mail->from(new \Symfony\Component\Mime\Address($senderEmail, $senderName));
         }
          $mail->to($email);
          $mail->subject(__('E-mail de test: Assetsign & signature', 'assetsign'));
          $mail->html(TwigBlocks::content([
              TwigBlocks::p(__('Cet e-mail confirme que la configuration d\'envoi du plugin Assetsign & signature fonctionne.', 'assetsign')),
          ]));

         if (!$mailer->send()) {
             return __('Le serveur de messagerie a refusé l\'envoi.', 'assetsign');
         }
      } catch (\Throwable $e) {
          return $e->getMessage();
      }

       return '';
   }

    /**
     * Issue #396 : reglage « Verifier les nouvelles versions sur GitHub » du composant commun
     * « Version du plugin » (PluginVersion). Global, comme l'autorisation des adresses internes
     * (Compat\Http::CONFIG_CONTEXT) : la version installee est la meme pour toutes les entites.
     * Garde dans la table de configuration du cœur (contexte plugin:assetsign) ; active par
     * defaut, une valeur absente vaut donc « active ».
     */
   public const VERSION_CHECK_KEY = 'version_check';

   public static function isVersionCheckEnabled(): bool {
       $values = \Config::getConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::VERSION_CHECK_KEY]);
       return (string) ($values[self::VERSION_CHECK_KEY] ?? '1') !== '0';
   }

   public static function setVersionCheckEnabled(bool $enabled): void {
       \Config::setConfigurationValues(Compat\Http::CONFIG_CONTEXT, [self::VERSION_CHECK_KEY => $enabled ? '1' : '0']);
   }

    /**
     * Etat a afficher dans l'encadre « Version du plugin » (tableau de PluginVersion::status()).
     *
     * @return array<string, mixed>
     */
   public static function getPluginVersionStatus(): array {
       return (new PluginVersion('assetsign', 'parime/assetsign-glpi', PLUGIN_ASSETSIGN_VERSION))
           ->status(self::isVersionCheckEnabled());
   }

   public static function getItemtypeLabels(): array {
       $labels = [];
      foreach (self::getAllManageableItemtypes() as $itemtype) {
          $labels[$itemtype] = $itemtype::getTypeName(2);
      }
       return $labels;
   }

    /**
     * Types geres "en dur" (Computer, Monitor...) + tous les actifs personnalises
     * actifs (Configuration > Actifs personnalisés / Glpi\Asset\AssetDefinitionManager),
     * enumeres dynamiquement a chaque appel : un actif personnalise cree ou active
     * apres coup est donc pris en compte sans modification ni reinstallation du
     * plugin. Chaque actif personnalise possede toujours users_id et states_id
     * (Glpi\Asset\Asset implemente AssignableItemInterface et StateInterface), la
     * logique de declenchement de Assetsign::handleItemAssignment() fonctionne donc
     * sans adaptation.
     */
   public static function getAllManageableItemtypes(): array {
       global $DB;

       $itemtypes = PLUGIN_ASSETSIGN_DEFAULT_ITEMTYPES;

       // Volontairement une requete SQL directe plutot que
       // Glpi\Asset\AssetDefinitionManager::getInstance()->getDefinitions() : cette
       // methode est utilisee depuis plugin_init_assetsign(), qui s'execute (listener
       // "InitializePlugins", priorite 110) AVANT que GLPI ne charge les definitions
       // d'actifs personnalises en memoire (listener "CustomObjectsBoot", priorite
       // 100 - donc plus tard). A ce stade du cycle de vie de la requete,
       // AssetDefinitionManager::getDefinitions() renvoie toujours un tableau vide,
       // meme si des actifs personnalises actifs existent en base. La table SQL,
       // elle, est deja disponible bien plus tot (connexion DB = priorite 190).
      if ($DB->tableExists('glpi_assets_assetdefinitions')) {
         foreach ($DB->request(['FROM' => 'glpi_assets_assetdefinitions', 'WHERE' => ['is_active' => 1]]) as $row) {
            // Convention de nommage GLPI : voir Glpi\CustomObject\AbstractDefinition::
            // getCustomObjectClassName() et Glpi\Asset\AssetDefinition::getCustomObjectNamespace().
            $itemtypes[] = 'Glpi\\CustomAsset\\' . $row['system_name'] . 'Asset';
         }
      }

       return $itemtypes;
   }

    /**
     * Liste (id => nom complet) de tous les Etats GLPI (glpi_states), pour peupler les
     * menus deroulants de declenchement par statut. Volontairement toutes
     * entites confondues : un Etat est une liste deroulante globale dans GLPI.
     * Issue #504 : nom complet (« Retiré > Perdu / Vol ») et tri sur ce nom, pour que chaque
     * État parent apparaisse avant ses sous-États et qu'un sous-État ne se confonde pas avec un
     * État de même nom ailleurs dans l'arborescence.
     */
   public static function getAllStates(): array {
       global $DB;

       $states = [];
      foreach ($DB->request(['FROM' => State::getTable(), 'ORDER' => ['completename', 'name']]) as $row) {
          $label = trim((string) ($row['completename'] ?? ''));
          $states[(int) $row['id']] = $label !== '' ? $label : (string) $row['name'];
      }
       return $states;
   }

   /**
    * Issue #504 : parent de chaque État GLPI (id => id du parent, 0 à la racine).
    *
    * @return array<int, int>
    */
   public static function getStateParents(): array {
       global $DB;

       $parents = [];
      foreach ($DB->request(['SELECT' => ['id', 'states_id'], 'FROM' => State::getTable()]) as $row) {
          $parents[(int) $row['id']] = (int) $row['states_id'];
      }
       return $parents;
   }

    /**
     * Renvoie la configuration effective pour une entite : sa propre ligne si
     * elle existe, sinon celle de l'ancetre le plus proche qui en a une (pas
     * seulement "elle-meme puis directement la racine" : une organisation avec
     * une hierarchie a plusieurs niveaux, ex. Racine > Region > Site, doit voir
     * la config d'une entite intermediaire s'appliquer a ses entites enfants qui
     * n'ont pas leur propre config, meme si la racine n'en a pas non plus).
     * Sinon, valeurs par defaut en memoire (le plugin fonctionne meme sans
     * configuration explicite).
     */
   /**
    * Issue #221 : taches du ticket d'arrivee telles que saisies, nettoyees (une par ligne, sans
    * doublon ni ligne vide). Identiques a la liste par defaut : stockees vides.
    */
   public static function normalizeArrivalTasks(string $text): string {
      if (trim($text) === '') {
          return '';
      }
       $tasks = ArrivalLogic::parseTasks($text);
       $isDefault = $tasks === ArrivalLogic::parseTasks(null) || $tasks === Arrival::effectiveTasks('');
       return $isDefault ? '' : implode("\n", $tasks);
   }

   public static function getForEntity(int $entities_id): self {
       global $DB;

       $config = new self();
      if ($DB->tableExists(self::getTable())) {
          $candidateIds = getAncestorsOf('glpi_entities', $entities_id);
          $candidateIds[$entities_id] = $entities_id;

          $rows = iterator_to_array($DB->request([
              'FROM'  => self::getTable(),
              'WHERE' => ['entities_id' => array_values($candidateIds)],
          ]));

         if ($rows !== []) {
            $config->getFromDB((int) self::pickRowOfClosestEntity($rows)['id']);
            return $config;
         }
      }

       $config->fields = self::DEFAULTS;
       $config->fields['entities_id'] = $entities_id;
       return $config;
   }

    /**
     * Renvoie l'ID du Document a utiliser comme logo pour cette entite, en
     * tenant compte d'un logo impose par une entite ANCETRE (champ
     * `logo_force_children`) : qui l'emporte meme si l'entite elle-meme a deja
     * son propre logo configure. getForEntity() n'hérite le logo (comme le
     * reste de la config) que pour une entite qui n'a AUCUNE ligne propre :
     * une entite qui a deja personnalise autre chose (ex: son propre e-mail
     * d'expediteur) resterait sinon bloquee sur son propre logo : ou l'absence
     * de logo : sans moyen pour une entite parente d'imposer malgre tout le
     * sien a l'ensemble de ses filiales, quel que soit leur niveau de
     * profondeur (`getAncestorsOf()` remonte toute la chaine, pas seulement le
     * parent direct).
     *
     * @param int|null $ownLogoDocumentsId Logo propre de l'entite, si deja connu
     *        de l'appelant (cf. showConfigForm()) : evite de rappeler getForEntity()
     *        pour la meme entite quand aucun ancetre n'impose de logo.
     */
   public static function getEffectiveLogoDocumentId(int $entities_id, ?int $ownLogoDocumentsId = null): int {
       global $DB;

      if ($DB->tableExists(self::getTable())) {
          $ancestorIds = getAncestorsOf('glpi_entities', $entities_id);

         if ($ancestorIds !== []) {
            $rows = iterator_to_array($DB->request([
                'FROM'  => self::getTable(),
                'WHERE' => [
                    'entities_id'         => array_values($ancestorIds),
                    'logo_force_children' => 1,
                    ['logo_documents_id' => ['>', 0]],
                ],
            ]));

            if ($rows !== []) {
               // Plusieurs ancetres (sur des branches differentes de la
               // hierarchie) peuvent chacun imposer leur propre logo : celui
               // de l'ancetre le plus proche l'emporte, comme pour la
               // resolution habituelle de la config (cf. getForEntity()).
               return (int) self::pickRowOfClosestEntity($rows)['logo_documents_id'];
            }
         }
      }

       return $ownLogoDocumentsId ?? (int) self::getForEntity($entities_id)->fields['logo_documents_id'];
   }

    /**
     * Parmi des lignes candidates portant chacune un champ 'entities_id', renvoie
     * celle de l'entite la plus profonde (le "level" GLPI le plus eleve = la plus
     * proche) : algorithme partage par getForEntity() (heritage ligne entiere) et
     * getEffectiveLogoDocumentId() (imposition d'un champ precis), qui ont toutes
     * deux besoin de departager plusieurs ancetres candidats de la meme facon.
     */
   private static function pickRowOfClosestEntity(array $rows): array {
       global $DB;

      if (count($rows) === 1) {
          return reset($rows);
      }

       $levels = [];
      foreach ($DB->request(['FROM' => 'glpi_entities', 'WHERE' => ['id' => array_column($rows, 'entities_id')]]) as $erow) {
          $levels[(int) $erow['id']] = (int) $erow['level'];
      }
       usort($rows, static fn($a, $b) => ($levels[(int) $b['entities_id']] ?? 0) <=> ($levels[(int) $a['entities_id']] ?? 0));

       return $rows[0];
   }

    /**
     * Cree ou met a jour la ligne de configuration d'une entite (formulaire d'onglet Entity).
     */
   public static function sanitizeCharterUrl(string $url): string {
       $url = trim($url);
      if ($url === '' || \Toolbox::isValidWebUrl($url)) {
          return $url;
      }
       return '';
   }

   public static function upsertForEntity(int $entities_id, array $input): void {
       $data = self::checkReportTicketEntity($entities_id, self::buildRow($input));
       $data = self::checkRetentionPdfDeletion($entities_id, $data, $input);
       $data = StockThreshold::checkRecipients($entities_id, $data);
       $data = self::checkStateLists($entities_id, $data);
       // Issue #323 : responsable du parc et modele d'adresse de suivi refuses avec un message.
       $data = self::checkReturnSettings($entities_id, $data, $input);
       // Issue #372 : approbateur sans droit, ou approbation sans approbateur, refuses avec un message.
       $data = DisposalRequest::checkSettings($entities_id, $data);

       // Issue #231 : adresse du webhook chiffree ; un champ vide conserve l'adresse enregistree.
       $chatUrl = trim((string) ($input['chat_webhook_url'] ?? ''));
      if (!empty($input['chat_webhook_remove'])) {
          $data['chat_webhook_url'] = '';
      } else if ($chatUrl !== '') {
          $chatRefusal = Notification\ChatWebhook::validateUrl($chatUrl);
         if ($chatRefusal === null) {
            $data['chat_webhook_url'] = Notification\ChatWebhook::encryptUrl($chatUrl);
         } else {
             // Refus par la liste de GLPI : son seul message (la règle https:// n'est pas en cause).
             $httpsRule = __('Adresse du webhook refusée : elle doit commencer par https:// et ne pas viser le serveur lui-même.', 'assetsign');
             \Session::addMessageAfterRedirect(
                 match ($chatRefusal) {
                     Compat\Http::ERROR_ALLOWLIST => Compat\Http::getErrorMessage(Compat\Http::ERROR_ALLOWLIST),
                     'https_required'             => $httpsRule,
                     default                      => $httpsRule . ' ' . Compat\Http::getErrorMessage(Compat\Http::ERROR_INTERNAL),
                 },
                 false,
                 ERROR
             );
         }
      }

       // Issue #273 : un format de reference refuse n'est pas enregistre (cf. buildRow()).
       $reference = self::referenceInput($input);
       $referenceError = $reference !== null ? self::validateReference($reference) : null;
      if ($referenceError !== null) {
          $reference = null;
          \Session::addMessageAfterRedirect(
              self::getReferenceErrorMessage($referenceError) . ' ' . __('Les réglages de référence précédents sont conservés.', 'assetsign'),
              false,
              ERROR
          );
      }

       $config = new self();
       $isNewRow = !$config->getFromDBByCrit(['entities_id' => $entities_id]);
      if ($isNewRow) {
          $config->add(['entities_id' => $entities_id, 'is_recursive' => 1] + $data);
      } else {
          $config->update(['id' => $config->getID()] + $data);
      }

       // « Prochain numero » : applique s'il a ete modifie, ou a la premiere configuration propre
       // de l'entite (qui prend alors la suite du compteur herite affiche dans le formulaire).
      if ($reference !== null && DocumentReferenceFormat::usesSequence($reference['reference_format']) && isset($input['reference_next_number'])) {
          $next = (int) $input['reference_next_number'];
         if ($next >= 1 && ($isNewRow || $next !== (int) ($input['reference_next_number_orig'] ?? 0))) {
            DocumentReference::setNextNumber(
                $entities_id,
                DocumentReferenceFormat::period((bool) $reference['reference_yearly_reset'], time()),
                $next
            );
         }
      }
   }

   /**
    * Issue #456 : l'entite des tickets de signalement doit exister et etre accessible a la
    * personne qui enregistre (le choix propose ne liste que ses entites actives). La valeur deja en
    * vigueur pour cette entite reste admise, pour qu'enregistrer un autre reglage n'echoue pas
    * quand un administrateur plus large l'a choisie. Refusee, l'ancienne valeur est conservee.
    *
    * @param array<string, mixed> $data ligne produite par buildRow()
    * @return array<string, mixed>
    */
   private static function checkReportTicketEntity(int $entities_id, array $data): array {
      if (!array_key_exists('report_ticket_entity', $data)) {
          return $data;
      }
       $requested = (int) $data['report_ticket_entity'];
       $current = (int) (self::getForEntity($entities_id)->fields['report_ticket_entity'] ?? self::REPORT_TICKET_ENTITY_ACTIVE);
      if (self::isAllowedReportTicketEntity($requested, $current)) {
          return $data;
      }
       $data['report_ticket_entity'] = $current;
       \Session::addMessageAfterRedirect(
           __('Entité des tickets du plugin refusée : choisissez une entité existante à laquelle vous avez accès. Le réglage précédent est conservé.', 'assetsign'),
           false,
           ERROR
       );
       return $data;
   }

   /**
    * Issue #641 : un État choisi doit être proposé à la personne pour cette entité ; un choix déjà enregistré est
    * gardé même s'il a été supprimé de GLPI ou n'est pas visible. Un autre choix est écarté, avec un message.
    *
    * @param array<string, mixed> $data ligne produite par buildRow()
    * @return array<string, mixed>
    */
   private static function checkStateLists(int $entities_id, array $data): array {
       $current = self::getForEntity($entities_id)->fields;
       $states = MultipleChoice::states($entities_id);
       $refused = 0;
      foreach (self::STATE_LISTS as $field) {
         if (!array_key_exists($field, $data)) {
             continue;
         }
          $checked = $states->check(StockThreshold::decodeIds($data[$field]), StockThreshold::decodeIds($current[$field] ?? ''));
          $refused += count($checked['refused']);
          $data[$field] = StockThreshold::encodeIds($checked['kept']);
      }
      if ($refused > 0) {
          \Session::addMessageAfterRedirect(
              htmlescape(__('Un État qui n\'existe pas ou n\'est pas visible dans cette entité n\'a pas été enregistré.', 'assetsign')),
              false,
              WARNING
          );
      }
       return $data;
   }

   /**
    * Issue #510 : supprimer les PDF signes des fiches anonymisees detruit une preuve. Le choix
    * n'est retenu que si l'administrateur a coche la confirmation qui l'accompagne ; sinon le
    * reglage precedent est conserve.
    *
    * @param array<string, mixed> $data ligne produite par buildRow()
    * @param array<string, mixed> $input
    * @return array<string, mixed>
    */
   private static function checkRetentionPdfDeletion(int $entities_id, array $data, array $input): array {
      if ((int) ($data['sheet_retention_delete_pdf'] ?? 0) !== 1) {
          return $data;
      }
       $current = (int) (self::getForEntity($entities_id)->fields['sheet_retention_delete_pdf'] ?? 0);
      if ($current === 1 || !empty($input['sheet_retention_delete_pdf_confirm'])) {
          return $data;
      }
       $data['sheet_retention_delete_pdf'] = 0;
       \Session::addMessageAfterRedirect(
           __('Suppression des PDF non retenue : cochez la confirmation qui l\'accompagne. Les PDF signés restent conservés.', 'assetsign'),
           false,
           ERROR
       );
       return $data;
   }

   /**
    * Issue #323 : un modele d'adresse de suivi refuse, ou un responsable du parc sans acces a l'entite,
    * ne remplace pas le reglage precedent.
    *
    * @param array<string, mixed> $data ligne produite par buildRow()
    * @param array<string, mixed> $input
    * @return array<string, mixed>
    */
   private static function checkReturnSettings(int $entities_id, array $data, array $input): array {
       $current = self::getForEntity($entities_id)->fields;
      if ($data['return_tracking_url'] === '' && trim((string) ($input['return_tracking_url'] ?? '')) !== '') {
          $data['return_tracking_url'] = (string) ($current['return_tracking_url'] ?? '');
          \Session::addMessageAfterRedirect(
              htmlescape(__('Modèle d\'adresse de suivi refusé : il doit commencer par https:// et contenir {tracking} après le nom du site. Le réglage précédent est conservé.', 'assetsign')),
              false,
              ERROR
          );
      }
       $manager = (int) $data['return_manager_id'];
      if ($manager > 0 && $manager !== (int) ($current['return_manager_id'] ?? 0) && !\User::isValidUserForEntity($manager, $entities_id)) {
          $data['return_manager_id'] = (int) ($current['return_manager_id'] ?? 0);
          \Session::addMessageAfterRedirect(
              htmlescape(__('Responsable du parc refusé : choisissez une personne active qui a accès à cette entité. Le réglage précédent est conservé.', 'assetsign')),
              false,
              ERROR
          );
      }
       return $data;
   }

   /**
    * Issue #456 : valeur admise pour report_ticket_entity (cf. checkReportTicketEntity()).
    */
   public static function isAllowedReportTicketEntity(int $requested, int $current): bool {
      if ($requested === self::REPORT_TICKET_ENTITY_ACTIVE || $requested === $current) {
          return true;
      }
       return $requested >= 0
           && \Entity::getById($requested) !== false
           && \Session::haveAccessToEntity($requested);
   }

   /**
    * Ligne de configuration (colonne => valeur nettoyee) que produirait l'enregistrement du
    * formulaire $input, sans rien ecrire : partagee par upsertForEntity() et par la simulation de
    * l'import (issue #279, ConfigTransfer), qui compare ce resultat a la configuration actuelle.
    * L'adresse du webhook (chiffree, message d'erreur en session) reste traitee par upsertForEntity().
    *
    * @return array<string, mixed>
    */
   public static function buildRow(array $input): array {
       // Issue #641 : liste du formulaire, ou une clé par type (import de la configuration, appels existants).
       $chosenItemtypes = array_key_exists('managed_itemtypes', $input) ? (array) $input['managed_itemtypes'] : null;
       $managedItemtypes = [];
      foreach (self::getAllManageableItemtypes() as $itemtype) {
         if ($chosenItemtypes !== null ? in_array($itemtype, $chosenItemtypes, true) : !empty($input['manage_' . $itemtype])) {
            $managedItemtypes[] = $itemtype;
         }
      }

       $data = [
           'sender_name'          => $input['sender_name'] ?? '',
           'sender_email'         => $input['sender_email'] ?? '',
           'logo_documents_id'    => (int) ($input['logo_documents_id'] ?? 0),
           'logo_force_children'  => (int) ($input['logo_force_children'] ?? 0),
           // Toolbox::isValidWebUrl() n'accepte que http(s):// : sans ce
           // filtre, ce champ (echappe mais jamais valide sur son schema)
           // acceptait tout, y compris javascript:/data: - affiche tel quel
           // en attribut href du PDF genere (templates/pdf/handover.html.twig).
           'charter_url'          => self::sanitizeCharterUrl($input['charter_url'] ?? ''),
           'charter_campaign_enabled' => (int) !empty($input['charter_campaign_enabled']),
           'charter_renewal_months'   => max(1, min(60, (int) ($input['charter_renewal_months'] ?? 12))),
           'charter_deadline_days'    => max(1, min(365, (int) ($input['charter_deadline_days'] ?? 30))),
           'default_provider'     => $input['default_provider'] ?? 'canvas',
           'reminder_delays'      => $input['reminder_delays'] ?? '3,7,7',
           'max_reminders'        => (int) ($input['max_reminders'] ?? 0),
           'link_validity_days'   => (int) ($input['link_validity_days'] ?? 30),
           'expiry_warning_days'  => (int) ($input['expiry_warning_days'] ?? 3),
           'draft_reminder_days'  => max(0, (int) ($input['draft_reminder_days'] ?? 3)),
           'company_name'         => trim($input['company_name'] ?? ''),
           'protect_pdf'          => (int) ($input['protect_pdf'] ?? 0),
           'enable_passport'      => (int) ($input['enable_passport'] ?? 0),
           'passport_retention_years' => (int) ($input['passport_retention_years'] ?? 3),
           'passport_visible_types'   => json_encode(array_map('intval', $input['passport_visible_types'] ?? [])),
           'show_infocom_dates'   => (int) ($input['show_infocom_dates'] ?? 0),
           'show_linked_tickets'  => (int) ($input['show_linked_tickets'] ?? 0),
           'enable_health_score'    => (int) ($input['enable_health_score'] ?? 0),
           'health_weight_age'       => max(0, (int) ($input['health_weight_age'] ?? 30)),
           'health_weight_incidents' => max(0, (int) ($input['health_weight_incidents'] ?? 30)),
           'health_weight_damage'    => max(0, (int) ($input['health_weight_damage'] ?? 25)),
           'health_weight_movements' => max(0, (int) ($input['health_weight_movements'] ?? 15)),
           'health_weight_energy'    => max(0, (int) ($input['health_weight_energy'] ?? 0)),
           'health_score_good_threshold' => max(0, min(100, (int) ($input['health_score_good_threshold'] ?? 70))),
           'health_score_warning_threshold' => max(0, min(100, (int) ($input['health_score_warning_threshold'] ?? 40))),
           'health_score_good_color' => self::sanitizeHealthColor($input['health_score_good_color'] ?? self::DEFAULTS['health_score_good_color']),
           'health_score_warning_color' => self::sanitizeHealthColor($input['health_score_warning_color'] ?? self::DEFAULTS['health_score_warning_color']),
           'health_score_critical_color' => self::sanitizeHealthColor($input['health_score_critical_color'] ?? self::DEFAULTS['health_score_critical_color']),
           'signature_required'   => (int) ($input['signature_required'] ?? 0),
           'enable_observations'  => (int) ($input['enable_observations'] ?? 0),
           'auto_attach_connected_items' => (int) ($input['auto_attach_connected_items'] ?? 0),
           'confirm_before_sending' => in_array((int) ($input['confirm_before_sending'] ?? self::SENDING_CONFIRM), [self::SENDING_IMMEDIATE, self::SENDING_CONFIRM, self::SENDING_MANUAL], true)
               ? (int) ($input['confirm_before_sending'] ?? self::SENDING_CONFIRM)
               : self::SENDING_CONFIRM,
           'ignore_inventory_changes' => (int) ($input['ignore_inventory_changes'] ?? 0),
           'assign_handed_items'      => (int) ($input['assign_handed_items'] ?? 0),
           'handed_items_state'       => max(self::HANDED_STATE_SAME_AS_MAIN, (int) ($input['handed_items_state'] ?? self::HANDED_STATE_SAME_AS_MAIN)),
           'enable_don'           => (int) ($input['enable_don'] ?? 0),
           'enable_vente'         => (int) ($input['enable_vente'] ?? 0),
           'enable_destruction'   => (int) ($input['enable_destruction'] ?? 0),
           'enable_damage_annotation' => (int) ($input['enable_damage_annotation'] ?? 0),
           'photos_in_pdf'        => (int) ($input['photos_in_pdf'] ?? 0),
           'enable_maintenance_signature' => (int) ($input['enable_maintenance_signature'] ?? 0),
           'enable_movements'     => (int) ($input['enable_movements'] ?? 0),
           'enable_movement_signature' => (int) ($input['enable_movement_signature'] ?? 0),
           'enable_signature_delegation'    => (int) ($input['enable_signature_delegation'] ?? 0),
           // Force a 0 si le reglage parent est desactive, meme si le formulaire
           // (JS defaillant, appel direct...) soumettait quand meme la case a 1 -
           // la garde JS du formulaire (cf. config_form.html.twig) n'est qu'un
           // confort visuel, jamais la seule protection.
           'enable_self_service_delegation' => ((int) ($input['enable_signature_delegation'] ?? 0) === 1)
               ? (int) ($input['enable_self_service_delegation'] ?? 0)
               : 0,
           'show_qr_code'         => (int) ($input['show_qr_code'] ?? 0),
           'enable_qr_label'      => (int) ($input['enable_qr_label'] ?? 0),
           'pdf_show_prepared_by' => (int) ($input['pdf_show_prepared_by'] ?? 1),
           'pdf_show_previous_assignee' => (int) ($input['pdf_show_previous_assignee'] ?? 1),
           'pdf_show_handed_over_by' => (int) ($input['pdf_show_handed_over_by'] ?? 1),
           'pdf_show_emails' => (int) ($input['pdf_show_emails'] ?? 1),
           'currency_symbol'      => trim($input['currency_symbol'] ?? '') ?: '€',
           'preview_watermark_text'    => trim($input['preview_watermark_text'] ?? '') ?: 'APERÇU',
           'preview_watermark_opacity' => max(5, min(100, (int) ($input['preview_watermark_opacity'] ?? 25))),
           'sign_on_assignment'   => (int) ($input['sign_on_assignment'] ?? 0),
           'sign_on_reassignment' => (int) ($input['sign_on_reassignment'] ?? 0),
           'sign_on_return'       => (int) ($input['sign_on_return'] ?? 0),
           'managed_itemtypes'    => json_encode($managedItemtypes),
           'handover_states'      => StockThreshold::encodeIds($input['handover_states'] ?? []),
           'stock_states'         => StockThreshold::encodeIds($input['stock_states'] ?? []),
           'return_returned_state' => max(0, (int) ($input['return_returned_state'] ?? 0)),
           'return_damaged_state'  => max(0, (int) ($input['return_damaged_state'] ?? 0)),
           'return_missing_ticket' => (int) ($input['return_missing_ticket'] ?? 0),
           'resolve_ticket_on_signature' => (int) ($input['resolve_ticket_on_signature'] ?? 0),
           'return_states'        => StockThreshold::encodeIds($input['return_states'] ?? []),
           'donation_states'      => StockThreshold::encodeIds($input['donation_states'] ?? []),
           'vente_states'         => StockThreshold::encodeIds($input['vente_states'] ?? []),
           'destruction_states'   => StockThreshold::encodeIds($input['destruction_states'] ?? []),
           'reforme_states'       => StockThreshold::encodeIds($input['reforme_states'] ?? []),
           'fill_use_date'        => (int) ($input['fill_use_date'] ?? 0),
           'fill_inventory_date'  => (int) ($input['fill_inventory_date'] ?? 0),
           'enable_license_lines' => (int) ($input['enable_license_lines'] ?? 0),
           'enable_consumable_lines' => (int) ($input['enable_consumable_lines'] ?? 0),
           'departure_check_licenses' => (int) ($input['departure_check_licenses'] ?? 0),
           // Issue #323 : retour a distance.
           'enable_return_tracking' => (int) !empty($input['enable_return_tracking']),
           'return_instructions'    => mb_substr(trim((string) ($input['return_instructions'] ?? '')), 0, 5000),
           'return_address'         => mb_substr(trim((string) ($input['return_address'] ?? '')), 0, 1000),
           'return_tracking_url'    => ReturnShipmentLogic::sanitizeUrlTemplate((string) ($input['return_tracking_url'] ?? '')),
           'return_shipping_days'   => max(0, min(90, (int) ($input['return_shipping_days'] ?? 7))),
           'return_reminder_delays' => implode(',', ReturnShipmentLogic::delays((string) ($input['return_reminder_delays'] ?? '2,7'))),
           'return_escalation_days' => max(0, min(365, (int) ($input['return_escalation_days'] ?? 14))),
           'return_manager_id'      => max(0, (int) ($input['return_manager_id'] ?? 0)),
           // Issue #373.
           'enable_reserved_loans' => (int) ($input['enable_reserved_loans'] ?? 0),
           'reserved_loan_return_days' => max(0, min(60, (int) ($input['reserved_loan_return_days'] ?? 0))),
           // Issue #372 : approbation avant une fiche de sortie.
           'disposal_approval_types'    => json_encode(DisposalRequest::normalizeTypes($input['disposal_approval_types'] ?? [])),
           'disposal_approver_id'       => max(0, (int) ($input['disposal_approver_id'] ?? 0)),
           'disposal_approver_group_id' => max(0, (int) ($input['disposal_approver_group_id'] ?? 0)),
           'enable_residual_value' => (int) ($input['enable_residual_value'] ?? 0),
           // "Duree personnalisable" (cf. ROADMAP.md, issue #77) : minimum 1 mois,
           // jamais 0 - PassportEvent::getResidualValue() s'en sert comme diviseur.
           'residual_value_duration_months' => max(1, (int) ($input['residual_value_duration_months'] ?? 60)),
           'enable_decision_aid' => (int) ($input['enable_decision_aid'] ?? 0),
           // Seuil dedie a la valeur residuelle (issue #79) : le score de sante,
           // lui, reutilise directement health_score_warning_threshold ci-dessus,
           // deja regle dans l'onglet "Score de sante" - pas de second reglage
           // redondant pour ce premier indicateur.
           'residual_value_low_threshold_percent' => max(0, min(100, (int) ($input['residual_value_low_threshold_percent'] ?? 20))),
           'enable_environmental_passport' => (int) ($input['enable_environmental_passport'] ?? 0),
           'enable_reuse_benefit' => (int) ($input['enable_reuse_benefit'] ?? 0),
           // Issue #553 : bloc à part, normalisé par ExternalSignature.
           ...ExternalSignature::settingsRow($input),
           'enable_co_signature' => (int) ($input['enable_co_signature'] ?? 0),
           'technician_signature_handover' => (int) !empty($input['technician_signature_handover']),
           'technician_signature_return' => (int) !empty($input['technician_signature_return']),
           'enable_pending_signatures_banner' => (int) ($input['enable_pending_signatures_banner'] ?? 0),
           'enable_in_person_signature' => (int) ($input['enable_in_person_signature'] ?? 0),
           'allow_typed_signature' => (int) ($input['allow_typed_signature'] ?? 0),
           'departure_on_deactivation' => (int) ($input['departure_on_deactivation'] ?? 0),
           'departure_on_end_date' => (int) ($input['departure_on_end_date'] ?? 0),
           'departure_end_date_days' => max(0, min(90, (int) ($input['departure_end_date_days'] ?? 7))),
           // Issue #507 : borne cote serveur, quel que soit le formulaire (1 a 365 jours).
           'recovery_end_date_days' => RecoveryLogic::clampSettingDays((int) ($input['recovery_end_date_days'] ?? RecoveryLogic::DEFAULT_DAYS)),
           'departure_ticket' => (int) ($input['departure_ticket'] ?? 0),
           'loan_reminder_days' => max(0, min(60, (int) ($input['loan_reminder_days'] ?? 3))),
           'loan_overdue_ticket' => (int) ($input['loan_overdue_ticket'] ?? 0),
           'arrival_on_creation' => (int) ($input['arrival_on_creation'] ?? 0),
           'arrival_on_reactivation' => (int) ($input['arrival_on_reactivation'] ?? 0),
           'arrival_on_begin_date' => (int) ($input['arrival_on_begin_date'] ?? 0),
           'arrival_begin_date_days' => max(0, min(90, (int) ($input['arrival_begin_date_days'] ?? 14))),
           // Normalisee a l'enregistrement : la liste par defaut n'est pas recopiee, pour suivre
           // ses evolutions tant que l'admin ne l'a pas personnalisee.
           'arrival_tasks' => self::normalizeArrivalTasks((string) ($input['arrival_tasks'] ?? '')),
           'chat_webhook_format' => in_array($input['chat_webhook_format'] ?? '', Notification\ChatWebhook::FORMATS, true)
               ? (string) $input['chat_webhook_format'] : '',
           'chat_on_send' => (int) ($input['chat_on_send'] ?? 0),
           'chat_on_reminder' => (int) ($input['chat_on_reminder'] ?? 0),
           'charter_resign_on_change' => (int) ($input['charter_resign_on_change'] ?? 0),
           'renewal_default_years' => max(1, min(15, (int) ($input['renewal_default_years'] ?? 4))),
           'renewal_monthly_change' => (int) ($input['renewal_monthly_change'] ?? 0),
           'renewal_change_max' => RenewalLogic::normalizeChangeMax((int) ($input['renewal_change_max'] ?? Renewal::CHANGE_MAX_DEFAULT)),
           // Issue #274 : en-tete de maitrise documentaire.
           'doc_header_enabled'  => (int) !empty($input['doc_header_enabled']),
           // Issue #280 : technicien responsable du materiel.
           'technician_from_item' => (int) !empty($input['technician_from_item']),
           'enable_newcomer_sheets' => (int) !empty($input['enable_newcomer_sheets']), // issue #513
           'doc_header_doc_type' => mb_substr(trim((string) ($input['doc_header_doc_type'] ?? '')), 0, Pdf\DocumentControlHeader::MAX_LENGTH),
           // Issue #322 : attestation d'effacement exigee (mode et types de fiche concernes).
           'wipe_requirement'    => WipeRequirement::normalizeMode($input['wipe_requirement'] ?? 0),
           'wipe_required_types' => json_encode(WipeRequirement::normalizeTypes($input['wipe_required_types'] ?? WipeRequirement::DEFAULT_TYPES)),
       ];

       // Issue #456 : entite des tickets de signalement, controlee par upsertForEntity() (entite
       // existante et accessible) ; absente du formulaire, la valeur enregistree ne change pas.
       if (array_key_exists('report_ticket_entity', $input)) {
           $data['report_ticket_entity'] = max(self::REPORT_TICKET_ENTITY_ACTIVE, (int) $input['report_ticket_entity']);
       }

       // Issue #479 : signalement depuis « Mon matériel ». Absents du formulaire, les réglages
       // enregistrés ne changent pas ; un formulaire inexistant est remis à « aucun ».
       if (array_key_exists('report_mode', $input)) {
          $data['report_mode'] = ReportRouting::normalizeMode($input['report_mode']);
       }
       // Issue #498 : absents de l'appel, les réglages enregistrés ne changent pas (le formulaire
       // envoie toujours la liste, au moins vide).
       if (array_key_exists('retired_states', $input)) {
          $data['retired_states'] = StockThreshold::encodeIds($input['retired_states']);
       }
       // Issue #554 : quantités et stock bas. Absents de l'appel, les réglages ne changent pas (le
       // formulaire envoie toujours la liste, au moins vide). Destinataires contrôlés par
       // upsertForEntity().
       foreach (['stock_repair_states', 'stock_alert_users', 'stock_alert_groups'] as $listField) {
          if (array_key_exists($listField, $input)) {
             $data[$listField] = StockThreshold::encodeIds($input[$listField]);
          }
       }
       // Issue #569 : absent de l'appel, le réglage enregistré ne change pas (le formulaire l'envoie toujours).
       if (array_key_exists('enable_team_space', $input)) {
          $data['enable_team_space'] = (int) !empty($input['enable_team_space']);
       }
       if (array_key_exists('currency_before', $input)) {
          $data['currency_before'] = (int) $input['currency_before'] === 1 ? 1 : 0;
       }
       // Issue #510 : absents de l'appel, les reglages de conservation ne changent pas.
       if (array_key_exists('sheet_retention_mode', $input)) {
          $data['sheet_retention_mode'] = Retention::normalizeMode((int) $input['sheet_retention_mode']);
       }
       if (array_key_exists('sheet_retention_years', $input)) {
          $data['sheet_retention_years'] = Retention::clampYears((int) $input['sheet_retention_years']);
       }
       if (array_key_exists('show_purchase_value', $input)) {
          $data['show_purchase_value'] = (int) !empty($input['show_purchase_value']);
       }
       // Issue #270 : plans des locaux.
       if (array_key_exists('enable_floor_plans', $input)) {
          $data['enable_floor_plans'] = (int) !empty($input['enable_floor_plans']);
       }
       if (array_key_exists('floor_plan_itemtypes', $input)) {
          $data['floor_plan_itemtypes'] = FloorPlan::encodeItemtypes($input['floor_plan_itemtypes']);
       }
       // Issue #377 : application mobile hors ligne.
       if (array_key_exists('enable_offline_app', $input)) {
          $data['enable_offline_app'] = (int) !empty($input['enable_offline_app']);
       }
       if (array_key_exists('offline_retention_days', $input)) {
          $data['offline_retention_days'] = OfflineApp::clampRetentionDays((int) $input['offline_retention_days']);
       }
       // Issue #673 : regroupements ; leur page apparaît ou disparaît aussitôt du menu.
       if (array_key_exists('enable_groupings', $input)) {
          $data['enable_groupings'] = (int) !empty($input['enable_groupings']);
          unset($_SESSION['glpimenu']);
       }
       // Issue #268 : badges d'accès. Le type choisi doit être géré : sans feuille, ni remise ni départ signés.
       if (array_key_exists('enable_badges', $input)) {
          $data['enable_badges'] = (int) !empty($input['enable_badges']);
       }
       if (array_key_exists('badge_itemtype', $input)) {
          $data['badge_itemtype'] = Badge::normalizeType($input['badge_itemtype']);
          if (!empty($data['enable_badges']) && $data['badge_itemtype'] !== '' && !in_array($data['badge_itemtype'], $managedItemtypes, true)) {
             $data['managed_itemtypes'] = json_encode([...$managedItemtypes, $data['badge_itemtype']]);
          }
       }
       if (array_key_exists('sheet_retention_delete_pdf', $input)) {
          $data['sheet_retention_delete_pdf'] = (int) $input['sheet_retention_delete_pdf'] === 1 ? 1 : 0;
       }
       foreach (ReportRouting::FORM_FIELDS as $formField) {
          if (array_key_exists($formField, $input)) {
             $formsId = max(0, (int) $input[$formField]);
             $data[$formField] = $formsId > 0 && \Glpi\Form\Form::getById($formsId) instanceof \Glpi\Form\Form ? $formsId : 0;
          }
       }

       // Issue #229 : sans le plugin Fields (desactive un temps), le choix enregistre est conserve.
       if (FieldsPluginValues::isAvailable()) {
           $data['fields_containers'] = FieldsPluginLogic::normalizeContainerIds(
               $input['fields_containers'] ?? [],
               FieldsPluginValues::getContainerIds()
           );
       }

       $data['health_score_warning_threshold'] = min($data['health_score_warning_threshold'], $data['health_score_good_threshold']);

       // Issue #278 : mise en page des etiquettes QR, bornee par QrLabelLayout.
       $data += QrLabelLayout::normalize($input);

       // Issue #273 : reference de document, retenue seulement si le format est valide (le message
       // d'erreur est ajoute par upsertForEntity()) : sinon le reglage precedent reste en vigueur, un
       // format refuse finirait sur le PDF et dans les noms de documents.
       $reference = self::referenceInput($input);
       if ($reference !== null && self::validateReference($reference) === null) {
          $data += $reference;
       }

       return $data;
   }

   /**
    * Issue #273 : reglages de reference saisis, ou null s'ils ne figurent pas dans le formulaire.
    *
    * @return array{reference_format: string, reference_prefix: string, reference_seq_digits: int, reference_yearly_reset: int}|null
    */
   private static function referenceInput(array $input): ?array {
      if (!array_key_exists('reference_format', $input)) {
          return null;
      }
       return [
           'reference_format'       => trim((string) $input['reference_format']),
           'reference_prefix'       => trim((string) ($input['reference_prefix'] ?? '')),
           'reference_seq_digits'   => DocumentReferenceFormat::normalizeSeqDigits((int) ($input['reference_seq_digits'] ?? DocumentReferenceFormat::DEFAULT_SEQ_DIGITS)),
           'reference_yearly_reset' => (int) !empty($input['reference_yearly_reset']),
       ];
   }

   /**
    * @param array{reference_format: string, reference_prefix: string, reference_seq_digits: int, reference_yearly_reset: int} $reference
    * @return string|null code d'erreur (DocumentReferenceFormat::ERROR_*), null si valide
    */
   private static function validateReference(array $reference): ?string {
       return DocumentReferenceFormat::validate(
           $reference['reference_format'],
           $reference['reference_prefix'],
           (bool) $reference['reference_yearly_reset']
       );
   }

   public static function getReferenceErrorMessage(string $error): string {
       return match ($error) {
           DocumentReferenceFormat::ERROR_PREFIX => sprintf(
               __('Préfixe refusé : %d caractères au plus, lettres sans accent, chiffres, tiret ou souligné, en commençant par une lettre ou un chiffre.', 'assetsign'),
               DocumentReferenceFormat::MAX_PREFIX_LENGTH
           ),
           DocumentReferenceFormat::ERROR_LENGTH => sprintf(
               __('Format de référence refusé : %d caractères au plus.', 'assetsign'),
               DocumentReferenceFormat::MAX_FORMAT_LENGTH
           ),
           DocumentReferenceFormat::ERROR_UNKNOWN_MARKER => sprintf(
               __('Format de référence refusé : marqueur inconnu. Marqueurs admis : %s.', 'assetsign'),
               implode(', ', array_map(static fn (string $m): string => '{' . $m . '}', DocumentReferenceFormat::MARKERS))
           ),
           DocumentReferenceFormat::ERROR_NO_UNIQUE_PART => __('Format de référence refusé : il doit contenir {seq} ou {aleatoire}.', 'assetsign'),
           DocumentReferenceFormat::ERROR_YEARLY_RESET_WITHOUT_YEAR => __('Format de référence refusé : pour recommencer à 1 chaque année, le format doit contenir {annee}.', 'assetsign'),
           default => __('Format de référence refusé : en dehors des marqueurs, seuls les lettres sans accent, les chiffres, le tiret et le souligné sont admis.', 'assetsign'),
       };
   }

   /**
    * Issue #273 : compteur du formulaire (prochain numero) et exemple de reference, pour l'entite
    * qui porte le reglage (l'entite elle-meme, ou l'ancetre dont elle herite).
    *
    * @return array{next_number: int, example: string}
    */
   public function getReferencePreview(): array {
       $format = (string) ($this->fields['reference_format'] ?? '');
       $yearlyReset = (bool) ($this->fields['reference_yearly_reset'] ?? 0);
       $next = DocumentReference::peekNextNumber(
           (int) ($this->fields['entities_id'] ?? 0),
           DocumentReferenceFormat::period($yearlyReset, time())
       );
      if (DocumentReferenceFormat::isDefault($format)) {
          return ['next_number' => $next, 'example' => ''];
      }
       return [
           'next_number' => $next,
           'example'     => DocumentReferenceFormat::render(
               $format,
               (string) ($this->fields['reference_prefix'] ?? ''),
               Assetsign::TYPE_HANDOVER,
               $next,
               (int) ($this->fields['reference_seq_digits'] ?? DocumentReferenceFormat::DEFAULT_SEQ_DIGITS),
               time(),
               str_repeat('X', DocumentReferenceFormat::RANDOM_LENGTH)
           ),
       ];
   }

   public function getSendingMode(): int {
       return (int) ($this->fields['confirm_before_sending'] ?? self::SENDING_CONFIRM);
   }

   public function getManagedItemtypes(): array {
       $decoded = json_decode($this->fields['managed_itemtypes'] ?? '', true);
       return is_array($decoded) && count($decoded) > 0 ? $decoded : PLUGIN_ASSETSIGN_DEFAULT_ITEMTYPES;
   }

   public function getReminderDelays(): array {
       return array_map('intval', explode(',', $this->fields['reminder_delays'] ?: '3,7,7'));
   }

    /** États GLPI (glpi_states) qui, une fois atteints, déclenchent une assetsign. */
    /** Issue #180 : statuts consideres comme « en stock » pour proposer le materiel disponible. */
   public function getStockStates(): array {
       $decoded = json_decode($this->fields['stock_states'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [];
   }

    /** Issue #554 : États GLPI d'un matériel en réparation, compté à part dans les quantités. */
   public function getRepairStates(): array {
       return StockThreshold::decodeIds($this->fields['stock_repair_states'] ?? '');
   }

   public function getHandoverStates(): array {
       $decoded = json_decode($this->fields['handover_states'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [];
   }

    /** États GLPI (glpi_states) qui, une fois atteints, déclenchent une restitution. */
   public function getReturnStates(): array {
       $decoded = json_decode($this->fields['return_states'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [];
   }

    /** États GLPI (glpi_states) qui, une fois atteints, déclenchent un don. */
   public function getDonationStates(): array {
       $decoded = json_decode($this->fields['donation_states'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [];
   }

    /** États GLPI (glpi_states) qui, une fois atteints, déclenchent une vente. */
   public function getVenteStates(): array {
       $decoded = json_decode($this->fields['vente_states'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [];
   }

    /** États GLPI (glpi_states) qui, une fois atteints, déclenchent une destruction. */
   public function getDestructionStates(): array {
       $decoded = json_decode($this->fields['destruction_states'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [];
   }

    /**
     * États GLPI (glpi_states) qui, une fois atteints, marquent le matériel comme
     * réformé : déclenche l'écriture automatique de `Infocom::decommission_date`
     * (cf. Assetsign::handleStateBasedTrigger()), effet de bord pur sur un champ
     * natif GLPI : n'a jamais créé de fiche Assetsign ni de nouveau type
     * d'événement Passeport (cf. ROADMAP.md, issue #78).
     */
   public function getReformeStates(): array {
       $decoded = json_decode($this->fields['reforme_states'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [];
   }

    /**
     * Issue #498 : États d'un matériel retiré (perdu, volé, recyclé, donné...), exclu du
     * renouvellement du parc : ceux choisis pour cela, plus les États qui déclenchent un don, une
     * vente, une destruction ou la réforme, qui signifient aussi que le matériel a quitté le parc.
     * Issue #504 : un État parent exclut aussi tous ses sous-États.
     *
     * @return list<int>
     */
   public function getRetiredStates(): array {
       return RenewalLogic::withDescendants($this->getDirectRetiredStates(), self::getStateParents());
   }

   /**
    * Issue #504 : États exclus tels qu'ils sont cochés (cet onglet et les autres), sans les
    * sous-États ajoutés par leur parent.
    *
    * @return list<int>
    */
   public function getDirectRetiredStates(): array {
       $ids = array_merge($this->getOwnRetiredStates(), $this->getDonationStates(), $this->getVenteStates(), $this->getDestructionStates(), $this->getReformeStates());

       return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
   }

   /** Issue #498 : États choisis comme « retiré » dans la configuration (sans ceux des autres onglets). */
   public function getOwnRetiredStates(): array {
       $decoded = json_decode($this->fields['retired_states'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [];
   }

   /**
    * Issue #498 : montant suivi (ou précédé) du symbole monétaire de l'entité, nombre au format
    * choisi par l'utilisateur dans GLPI (Html::formatNumber). L'euro après le montant par défaut.
    */
   public function formatAmount(float $amount, int $decimals = 2): string {
       $number = \Html::formatNumber($amount, false, $decimals);
       $symbol = $this->getCurrencySymbol();

       return (int) ($this->fields['currency_before'] ?? 0) === 1 ? $symbol . ' ' . $number : $number . ' ' . $symbol;
   }

   public function getCurrencySymbol(): string {
       return trim((string) ($this->fields['currency_symbol'] ?? '')) ?: (string) self::DEFAULTS['currency_symbol'];
   }

    /** Types d'evenement (PassportEvent::TYPE_*) a afficher dans la frise du Passeport materiel. */
   public function getPassportVisibleTypes(): array {
       $decoded = json_decode($this->fields['passport_visible_types'] ?? '', true);
       return is_array($decoded) ? array_map('intval', $decoded) : [0, 1, 2, 3, 4, 5, 6, 7];
   }

   /** Couleur effective d'un score de santé, selon les seuils de l'entité. */
   public function getHealthScoreColor(int $score): string {
       $goodThreshold = max(0, min(100, (int) ($this->fields['health_score_good_threshold'] ?? self::DEFAULTS['health_score_good_threshold'])));
       $warningThreshold = max(0, min($goodThreshold, (int) ($this->fields['health_score_warning_threshold'] ?? self::DEFAULTS['health_score_warning_threshold'])));
      if ($score >= $goodThreshold) {
           return self::sanitizeHealthColor($this->fields['health_score_good_color'] ?? self::DEFAULTS['health_score_good_color']);
      }
      if ($score >= $warningThreshold) {
           return self::sanitizeHealthColor($this->fields['health_score_warning_color'] ?? self::DEFAULTS['health_score_warning_color']);
      }
       return self::sanitizeHealthColor($this->fields['health_score_critical_color'] ?? self::DEFAULTS['health_score_critical_color']);
   }

   /** Accepte uniquement une couleur CSS hexadécimale, jamais du CSS libre. */
   private static function sanitizeHealthColor(mixed $color): string {
       $color = trim((string) $color);
       return preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtolower($color) : self::DEFAULTS['health_score_good_color'];
   }

   public static function install(Migration $migration): void {
       global $DB;
       $table = self::getTable();

      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `is_recursive` tinyint NOT NULL DEFAULT 0,
                `sender_name` varchar(255) DEFAULT NULL,
                `sender_email` varchar(255) DEFAULT NULL,
                `logo_documents_id` int unsigned NOT NULL DEFAULT 0,
                `logo_force_children` tinyint NOT NULL DEFAULT 0,
                `company_name` varchar(255) NOT NULL DEFAULT '',
                `protect_pdf` tinyint NOT NULL DEFAULT 0,
                `enable_passport` tinyint NOT NULL DEFAULT 1,
                `passport_retention_years` int unsigned NOT NULL DEFAULT 3,
                `passport_visible_types` text,
                `show_infocom_dates` tinyint NOT NULL DEFAULT 1,
                `show_linked_tickets` tinyint NOT NULL DEFAULT 1,
                `enable_health_score` tinyint NOT NULL DEFAULT 1,
                `health_weight_age` int unsigned NOT NULL DEFAULT 30,
                `health_weight_incidents` int unsigned NOT NULL DEFAULT 30,
                `health_weight_damage` int unsigned NOT NULL DEFAULT 25,
                `health_weight_movements` int unsigned NOT NULL DEFAULT 15,
                `health_weight_energy` int unsigned NOT NULL DEFAULT 0,
                `health_score_good_threshold` int unsigned NOT NULL DEFAULT 70,
                `health_score_warning_threshold` int unsigned NOT NULL DEFAULT 40,
                `health_score_good_color` varchar(7) NOT NULL DEFAULT '#2fb344',
                `health_score_warning_color` varchar(7) NOT NULL DEFAULT '#f76707',
                `health_score_critical_color` varchar(7) NOT NULL DEFAULT '#d63939',
                `charter_url` varchar(255) DEFAULT NULL,
                `charter_campaign_enabled` tinyint NOT NULL DEFAULT 0,
                `charter_renewal_months` int unsigned NOT NULL DEFAULT 12,
                `charter_deadline_days` int unsigned NOT NULL DEFAULT 30,
                `default_provider` varchar(32) NOT NULL DEFAULT 'canvas',
                `provider_config` text,
                `reminder_delays` varchar(255) NOT NULL DEFAULT '3,7,7',
                `max_reminders` int unsigned NOT NULL DEFAULT 0,
                `link_validity_days` int unsigned NOT NULL DEFAULT 30,
                `expiry_warning_days` int unsigned NOT NULL DEFAULT 3,
                `draft_reminder_days` int unsigned NOT NULL DEFAULT 3,
                `signature_required` tinyint NOT NULL DEFAULT 1,
                `enable_observations` tinyint NOT NULL DEFAULT 0,
                `auto_attach_connected_items` tinyint NOT NULL DEFAULT 0,
                `confirm_before_sending` tinyint NOT NULL DEFAULT 1,
                `ignore_inventory_changes` tinyint NOT NULL DEFAULT 0,
                `assign_handed_items` tinyint NOT NULL DEFAULT 1,
                `handed_items_state` int NOT NULL DEFAULT -1,
                `enable_don` tinyint NOT NULL DEFAULT 0,
                `enable_vente` tinyint NOT NULL DEFAULT 0,
                `enable_destruction` tinyint NOT NULL DEFAULT 0,
                `enable_damage_annotation` tinyint NOT NULL DEFAULT 0,
                `photos_in_pdf` tinyint NOT NULL DEFAULT 0,
                `enable_maintenance_signature` tinyint NOT NULL DEFAULT 0,
                `enable_movements` tinyint NOT NULL DEFAULT 0,
                `enable_movement_signature` tinyint NOT NULL DEFAULT 0,
                `enable_signature_delegation` tinyint NOT NULL DEFAULT 0,
                `enable_self_service_delegation` tinyint NOT NULL DEFAULT 0,
                `show_qr_code` tinyint NOT NULL DEFAULT 0,
                `enable_qr_label` tinyint NOT NULL DEFAULT 1,
                `pdf_show_prepared_by` tinyint NOT NULL DEFAULT 1,
                `pdf_show_previous_assignee` tinyint NOT NULL DEFAULT 1,
                `pdf_show_handed_over_by` tinyint NOT NULL DEFAULT 1,
                `pdf_show_emails` tinyint NOT NULL DEFAULT 1,
                `currency_symbol` varchar(255) NOT NULL DEFAULT '€',
                `preview_watermark_text` varchar(255) NOT NULL DEFAULT 'APERÇU',
                `preview_watermark_opacity` int unsigned NOT NULL DEFAULT 25,
                `sign_on_assignment` tinyint NOT NULL DEFAULT 1,
                `sign_on_reassignment` tinyint NOT NULL DEFAULT 1,
                `sign_on_return` tinyint NOT NULL DEFAULT 0,
                `managed_itemtypes` text,
                `handover_states` text,
                `stock_states` text,
                `stock_repair_states` text,
                `stock_alert_users` text,
                `stock_alert_groups` text,
                `return_returned_state` int unsigned NOT NULL DEFAULT 0,
                `return_damaged_state` int unsigned NOT NULL DEFAULT 0,
                `return_missing_ticket` tinyint NOT NULL DEFAULT 1,
                `resolve_ticket_on_signature` tinyint NOT NULL DEFAULT 1,
                `return_states` text,
                `donation_states` text,
                `vente_states` text,
                `destruction_states` text,
                `reforme_states` text,
                `enable_residual_value` tinyint NOT NULL DEFAULT 1,
                `residual_value_duration_months` int unsigned NOT NULL DEFAULT 60,
                `enable_decision_aid` tinyint NOT NULL DEFAULT 1,
                `residual_value_low_threshold_percent` int unsigned NOT NULL DEFAULT 20,
                `enable_environmental_passport` tinyint NOT NULL DEFAULT 0,
                `enable_reuse_benefit` tinyint NOT NULL DEFAULT 0,
                `enable_co_signature` tinyint NOT NULL DEFAULT 0,
                `technician_signature_handover` tinyint NOT NULL DEFAULT 0,
                `technician_signature_return` tinyint NOT NULL DEFAULT 0,
                `enable_pending_signatures_banner` tinyint NOT NULL DEFAULT 1,
                `enable_in_person_signature` tinyint NOT NULL DEFAULT 0,
                `allow_typed_signature` tinyint NOT NULL DEFAULT 1,
                `departure_on_deactivation` tinyint NOT NULL DEFAULT 0,
                `departure_on_end_date` tinyint NOT NULL DEFAULT 0,
                `departure_end_date_days` int unsigned NOT NULL DEFAULT 7,
                `recovery_end_date_days` int unsigned NOT NULL DEFAULT 30,
                `departure_ticket` tinyint NOT NULL DEFAULT 1,
                `loan_reminder_days` int unsigned NOT NULL DEFAULT 3,
                `loan_overdue_ticket` tinyint NOT NULL DEFAULT 1,
                `arrival_on_creation` tinyint NOT NULL DEFAULT 0,
                `arrival_on_reactivation` tinyint NOT NULL DEFAULT 0,
                `arrival_on_begin_date` tinyint NOT NULL DEFAULT 0,
                `arrival_begin_date_days` int unsigned NOT NULL DEFAULT 14,
                `arrival_tasks` text,
                `fields_containers` text,
                `chat_webhook_format` varchar(255) NOT NULL DEFAULT '',
                `chat_webhook_url` text,
                `chat_on_send` tinyint NOT NULL DEFAULT 1,
                `chat_on_reminder` tinyint NOT NULL DEFAULT 1,
                `charter_resign_on_change` tinyint NOT NULL DEFAULT 0,
                `renewal_default_years` int unsigned NOT NULL DEFAULT 4,
                `renewal_monthly_change` tinyint NOT NULL DEFAULT 0,
                `renewal_last_change` date DEFAULT NULL,
                `renewal_change_max` int unsigned NOT NULL DEFAULT 10,
                `reference_format` varchar(255) NOT NULL DEFAULT '',
                `reference_prefix` varchar(255) NOT NULL DEFAULT '',
                `reference_seq_digits` int unsigned NOT NULL DEFAULT 6,
                `reference_yearly_reset` tinyint NOT NULL DEFAULT 0,
                `qr_label_preset` varchar(255) NOT NULL DEFAULT 'a4_3x8',
                `qr_label_width` int unsigned NOT NULL DEFAULT 70,
                `qr_label_height` int unsigned NOT NULL DEFAULT 37,
                `qr_label_qr_size` int unsigned NOT NULL DEFAULT 30,
                `qr_label_font_size` int unsigned NOT NULL DEFAULT 8,
                `qr_label_spacing` int unsigned NOT NULL DEFAULT 0,
                `qr_label_margin` int unsigned NOT NULL DEFAULT 8,
                `qr_label_text_position` varchar(255) NOT NULL DEFAULT 'beside',
                `qr_label_cut_frame` tinyint NOT NULL DEFAULT 1,
                `qr_label_text` text,
                `doc_header_enabled` tinyint NOT NULL DEFAULT 0,
                `doc_header_doc_type` varchar(255) NOT NULL DEFAULT '',
                `technician_from_item` tinyint NOT NULL DEFAULT 0,
                `enable_newcomer_sheets` tinyint NOT NULL DEFAULT 0,
                `wipe_requirement` int NOT NULL DEFAULT 0,
                `wipe_required_types` varchar(255) NOT NULL DEFAULT '[3,4]',
                `report_ticket_entity` int NOT NULL DEFAULT -1,
                `report_mode` int NOT NULL DEFAULT 0,
                `report_form_breakdown` int unsigned NOT NULL DEFAULT 0,
                `report_form_damage` int unsigned NOT NULL DEFAULT 0,
                `report_form_loss` int unsigned NOT NULL DEFAULT 0,
                `report_form_theft` int unsigned NOT NULL DEFAULT 0,
                `retired_states` text,
                `currency_before` tinyint NOT NULL DEFAULT 0,
                `show_purchase_value` tinyint NOT NULL DEFAULT 0,
                `enable_floor_plans` tinyint NOT NULL DEFAULT 0,
                `floor_plan_itemtypes` text,
                `enable_offline_app` tinyint NOT NULL DEFAULT 0,
                `offline_retention_days` int unsigned NOT NULL DEFAULT 7,
                `enable_badges` tinyint NOT NULL DEFAULT 0,
                `badge_itemtype` varchar(255) NOT NULL DEFAULT '',
                `enable_groupings` tinyint NOT NULL DEFAULT 0,
                `sheet_retention_mode` tinyint NOT NULL DEFAULT 0,
                `sheet_retention_years` int unsigned NOT NULL DEFAULT 5,
                `sheet_retention_delete_pdf` tinyint NOT NULL DEFAULT 0,
                `enable_team_space` tinyint NOT NULL DEFAULT 0,
                `fill_use_date` tinyint NOT NULL DEFAULT 0,
                `fill_inventory_date` tinyint NOT NULL DEFAULT 0,
                `enable_license_lines` tinyint NOT NULL DEFAULT 0,
                `enable_consumable_lines` tinyint NOT NULL DEFAULT 0,
                `departure_check_licenses` tinyint NOT NULL DEFAULT 0,
                `enable_return_tracking` tinyint NOT NULL DEFAULT 0,
                `return_instructions` text,
                `return_address` text,
                `return_tracking_url` varchar(255) NOT NULL DEFAULT '',
                `return_shipping_days` int unsigned NOT NULL DEFAULT 7,
                `return_reminder_delays` varchar(255) NOT NULL DEFAULT '2,7',
                `return_escalation_days` int unsigned NOT NULL DEFAULT 14,
                `return_manager_id` int unsigned NOT NULL DEFAULT 0,
                `enable_reserved_loans` tinyint NOT NULL DEFAULT 0,
                `reserved_loan_return_days` int unsigned NOT NULL DEFAULT 0,
                `disposal_approval_types` varchar(255) NOT NULL DEFAULT '[]',
                `disposal_approver_id` int unsigned NOT NULL DEFAULT 0,
                `disposal_approver_group_id` int unsigned NOT NULL DEFAULT 0,
                `external_sign_types` varchar(255) NOT NULL DEFAULT '[]',
                `external_sign_code_email` tinyint NOT NULL DEFAULT 0,
                `external_sign_validity_days` int unsigned NOT NULL DEFAULT 3,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`entities_id`),
                KEY `is_recursive` (`is_recursive`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

          $DB->insert($table, [
              'entities_id'        => 0,
              'is_recursive'       => 1,
              'sender_name'        => self::DEFAULTS['sender_name'],
              'reminder_delays'    => self::DEFAULTS['reminder_delays'],
              'link_validity_days' => self::DEFAULTS['link_validity_days'],
              'expiry_warning_days' => self::DEFAULTS['expiry_warning_days'],
              'signature_required' => 1,
              'enable_observations' => self::DEFAULTS['enable_observations'],
              'enable_don'         => self::DEFAULTS['enable_don'],
              'enable_vente'       => self::DEFAULTS['enable_vente'],
              'enable_destruction' => self::DEFAULTS['enable_destruction'],
              'enable_damage_annotation' => self::DEFAULTS['enable_damage_annotation'],
              'enable_maintenance_signature' => self::DEFAULTS['enable_maintenance_signature'],
              'show_qr_code'       => self::DEFAULTS['show_qr_code'],
              'enable_qr_label'    => self::DEFAULTS['enable_qr_label'],
              'currency_symbol'    => self::DEFAULTS['currency_symbol'],
              'preview_watermark_text'    => self::DEFAULTS['preview_watermark_text'],
              'preview_watermark_opacity' => self::DEFAULTS['preview_watermark_opacity'],
              'sign_on_assignment' => 1,
              'sign_on_reassignment' => 1,
              'managed_itemtypes'  => self::DEFAULTS['managed_itemtypes'],
              'floor_plan_itemtypes' => self::FLOOR_PLAN_ITEMTYPES,
              'handover_states'    => self::DEFAULTS['handover_states'],
              'return_states'      => self::DEFAULTS['return_states'],
              'donation_states'    => self::DEFAULTS['donation_states'],
              'vente_states'       => self::DEFAULTS['vente_states'],
              'destruction_states' => self::DEFAULTS['destruction_states'],
              'reforme_states'     => self::DEFAULTS['reforme_states'],
              'date_creation'      => date('Y-m-d H:i:s'),
          ]);
      } else {
         if (!$DB->fieldExists($table, 'handover_states')) {
             // Montee de version : ajoute les colonnes sans recreer la table.
             $migration->addField($table, 'handover_states', 'text');
             $migration->addField($table, 'return_states', 'text');
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'charter_url')) {
             $migration->addField($table, 'charter_url', 'varchar(255)');
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'logo_force_children')) {
             // 'bool' (pas 'tinyint') : c'est un des rares types "logiques" reconnus
             // par Migration::fieldFormat() pour lesquels 'value' construit reellement
             // une clause DEFAULT : un type SQL brut passe tel quel sans NOT NULL ni
             // DEFAULT, ce qui rendrait la colonne NULL par defaut (constate en
             // conditions reelles : WHERE champ => 0 n'egale jamais NULL en SQL).
             $migration->addField($table, 'logo_force_children', 'bool', ['value' => 0, 'after' => 'logo_documents_id']);
             $migration->migrationOneTable($table);
         }
         // Issue #183 : ticket resolu a la signature de la feuille.
         if (!$DB->fieldExists($table, 'resolve_ticket_on_signature')) {
             $migration->addField($table, 'resolve_ticket_on_signature', 'bool', ['value' => 1]);
             $migration->migrationOneTable($table);
         }
         // Issue #178 : controle du retour du materiel remis avec.
         if (!$DB->fieldExists($table, 'return_returned_state')) {
             $migration->addField($table, 'return_returned_state', 'integer', ['value' => 0]);
             $migration->addField($table, 'return_damaged_state', 'integer', ['value' => 0]);
             $migration->addField($table, 'return_missing_ticket', 'bool', ['value' => 1]);
             $migration->migrationOneTable($table);
         }
         // Issue #180 : statuts consideres comme « en stock ».
         if (!$DB->fieldExists($table, 'stock_states')) {
             $migration->addField($table, 'stock_states', 'text', []);
             $migration->migrationOneTable($table);
         }
         // Issue #195 : ticket de recuperation du materiel au depart.
         if (!$DB->fieldExists($table, 'departure_ticket')) {
             $migration->addField($table, 'departure_ticket', 'bool', ['value' => 1]);
             $migration->migrationOneTable($table);
         }
         // Issue #193 : pret temporaire (rappel avant echeance, ticket de retard).
         if (!$DB->fieldExists($table, 'loan_reminder_days')) {
             $migration->addField($table, 'loan_reminder_days', 'integer', ['value' => 3]);
             $migration->addField($table, 'loan_overdue_ticket', 'bool', ['value' => 1]);
             $migration->migrationOneTable($table);
         }
         // Issue #221 : dossier d'arrivee d'un salarie.
         if (!$DB->fieldExists($table, 'arrival_on_creation')) {
             $migration->addField($table, 'arrival_on_creation', 'bool', ['value' => 0]);
             $migration->addField($table, 'arrival_on_reactivation', 'bool', ['value' => 0]);
             $migration->addField($table, 'arrival_on_begin_date', 'bool', ['value' => 0]);
             $migration->addField($table, 'arrival_begin_date_days', 'integer', ['value' => 14]);
             $migration->addField($table, 'arrival_tasks', 'text', []);
             $migration->migrationOneTable($table);
         }
         // Issue #229 : blocs du plugin Fields imprimes sur la fiche.
         if (!$DB->fieldExists($table, 'fields_containers')) {
             $migration->addField($table, 'fields_containers', 'text', []);
             $migration->migrationOneTable($table);
         }
         // Issue #222 : renouvellement du parc.
         if (!$DB->fieldExists($table, 'renewal_default_years')) {
             $migration->addField($table, 'renewal_default_years', 'integer', ['value' => 4]);
             $migration->addField($table, 'renewal_monthly_change', 'bool', ['value' => 0]);
             $migration->addField($table, 'renewal_last_change', 'date', []);
             $migration->migrationOneTable($table);
         }
         // Issue #615 : nombre maximal de matériels par ticket de changement.
         if (!$DB->fieldExists($table, 'renewal_change_max')) {
             $migration->addField($table, 'renewal_change_max', 'int unsigned NOT NULL DEFAULT 10', ['after' => 'renewal_last_change']);
             $migration->migrationOneTable($table);
         }
         // Issue #273 : reference de document (format vide = identifiant interne, comme avant).
         if (!$DB->fieldExists($table, 'reference_format')) {
             $migration->addField($table, 'reference_format', 'string', ['value' => '']);
             $migration->addField($table, 'reference_prefix', 'string', ['value' => '']);
             $migration->addField($table, 'reference_seq_digits', 'integer', ['value' => DocumentReferenceFormat::DEFAULT_SEQ_DIGITS]);
             $migration->addField($table, 'reference_yearly_reset', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #278 : mise en page des etiquettes QR (valeurs par defaut de QrLabelLayout).
         if (!$DB->fieldExists($table, 'qr_label_preset')) {
             $migration->addField($table, 'qr_label_preset', 'string', ['value' => 'a4_3x8']);
             $migration->addField($table, 'qr_label_width', 'integer', ['value' => 70]);
             $migration->addField($table, 'qr_label_height', 'integer', ['value' => 37]);
             $migration->addField($table, 'qr_label_qr_size', 'integer', ['value' => 30]);
             $migration->addField($table, 'qr_label_font_size', 'integer', ['value' => 8]);
             $migration->addField($table, 'qr_label_spacing', 'integer', ['value' => 0]);
             $migration->addField($table, 'qr_label_margin', 'integer', ['value' => 8]);
             $migration->addField($table, 'qr_label_text_position', 'string', ['value' => 'beside']);
             $migration->addField($table, 'qr_label_cut_frame', 'bool', ['value' => 1]);
             $migration->addField($table, 'qr_label_text', 'text', []);
             $migration->migrationOneTable($table);
         }
         // Issue #274 : en-tete de maitrise documentaire, desactive (rien ne change).
         if (!$DB->fieldExists($table, 'doc_header_enabled')) {
             $migration->addField($table, 'doc_header_enabled', 'bool', ['value' => 0]);
             $migration->addField($table, 'doc_header_doc_type', 'string', ['value' => '']);
             $migration->migrationOneTable($table);
         }
         // Issue #280 : technicien responsable du materiel, desactive (rien ne change).
         if (!$DB->fieldExists($table, 'technician_from_item')) {
             $migration->addField($table, 'technician_from_item', 'bool', ['value' => 0]);
         }
         // Issue #513 : fiche d'un arrivant sans compte, desactivee (rien ne change).
         if (!$DB->fieldExists($table, 'enable_newcomer_sheets')) {
             $migration->addField($table, 'enable_newcomer_sheets', 'bool', ['value' => 0, 'after' => 'technician_from_item']);
         }
         if (!$DB->fieldExists($table, 'wipe_requirement')) {
             // Issue #322 : attestation d'effacement exigee, desactivee par defaut.
             $migration->addField($table, 'wipe_requirement', 'integer', ['value' => 0]);
             $migration->addField($table, 'wipe_required_types', 'string', ['value' => '[3,4]']);
             $migration->migrationOneTable($table);
         }
         // Issue #456 : entite des tickets de signalement, entite active du declarant (rien ne change).
         if (!$DB->fieldExists($table, 'report_ticket_entity')) {
             $migration->addField($table, 'report_ticket_entity', 'integer', ['value' => self::REPORT_TICKET_ENTITY_ACTIVE]);
             $migration->migrationOneTable($table);
         }
         // Issue #224 : re-signature quand la charte change.
         if (!$DB->fieldExists($table, 'charter_resign_on_change')) {
             $migration->addField($table, 'charter_resign_on_change', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #231 : avis dans un outil de messagerie.
         if (!$DB->fieldExists($table, 'chat_webhook_format')) {
             $migration->addField($table, 'chat_webhook_format', 'string', ['value' => '']);
             $migration->addField($table, 'chat_webhook_url', 'text', []);
             $migration->addField($table, 'chat_on_send', 'bool', ['value' => 1]);
             $migration->addField($table, 'chat_on_reminder', 'bool', ['value' => 1]);
             $migration->migrationOneTable($table);
         }
         // Issue #204 : signature periodique de la charte informatique.
         if (!$DB->fieldExists($table, 'charter_campaign_enabled')) {
             $migration->addField($table, 'charter_campaign_enabled', 'bool', ['value' => 0, 'after' => 'charter_url']);
             $migration->addField($table, 'charter_renewal_months', 'integer', ['value' => 12, 'after' => 'charter_campaign_enabled']);
             $migration->addField($table, 'charter_deadline_days', 'integer', ['value' => 30, 'after' => 'charter_renewal_months']);
             $migration->migrationOneTable($table);
         }
         // Issue #179 : rappel des feuilles restees en brouillon.
         if (!$DB->fieldExists($table, 'draft_reminder_days')) {
             $migration->addField($table, 'draft_reminder_days', 'integer', ['value' => 3]);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'expiry_warning_days')) {
             $migration->addField($table, 'expiry_warning_days', 'integer', ['value' => 3, 'after' => 'link_validity_days']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_observations')) {
             $migration->addField($table, 'enable_observations', 'bool', ['value' => 0, 'after' => 'signature_required']);
             $migration->migrationOneTable($table);
         }
         // Issue #166 : peripheriques connectes ajoutes d'office aux fiches creees automatiquement.
         if (!$DB->fieldExists($table, 'auto_attach_connected_items')) {
             $migration->addField($table, 'auto_attach_connected_items', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #170 : fenetre de confirmation avant l'envoi de la feuille d'attribution.
         if (!$DB->fieldExists($table, 'confirm_before_sending')) {
             $migration->addField($table, 'confirm_before_sending', 'bool', ['value' => 1]);
             $migration->migrationOneTable($table);
         }
         // Issue #163 : changements d'utilisateur faits par l'inventaire automatique.
         if (!$DB->fieldExists($table, 'ignore_inventory_changes')) {
             $migration->addField($table, 'ignore_inventory_changes', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #174 : le materiel remis avec est aussi attribue dans GLPI au beneficiaire.
         if (!$DB->fieldExists($table, 'assign_handed_items')) {
             $migration->addField($table, 'assign_handed_items', 'bool', ['value' => 1]);
             $migration->addField($table, 'handed_items_state', 'integer', ['value' => -1]);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_don')) {
             $migration->addField($table, 'enable_don', 'bool', ['value' => 0, 'after' => 'enable_observations']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_vente')) {
             $migration->addField($table, 'enable_vente', 'bool', ['value' => 0, 'after' => 'enable_don']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_damage_annotation')) {
             $migration->addField($table, 'enable_damage_annotation', 'bool', ['value' => 0, 'after' => 'enable_vente']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_maintenance_signature')) {
             $migration->addField($table, 'enable_maintenance_signature', 'bool', ['value' => 0, 'after' => 'enable_damage_annotation']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_movements')) {
             // Mouvements structurés (issue #75, cf. docs/design/ADR-passeport-v1.md
             // section 3.2) : fonctionnalité opt-in, même convention que les autres
             // bascules "enable_*" de ce bloc (défaut désactivé, rien ne change pour
             // une entité qui n'active pas explicitement la fonctionnalité).
             $migration->addField($table, 'enable_movements', 'bool', ['value' => 0, 'after' => 'enable_maintenance_signature']);
             $migration->addField($table, 'enable_movement_signature', 'bool', ['value' => 0, 'after' => 'enable_movements']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_signature_delegation')) {
             // Delegation de la signature de restitution (issue #115) : deux
             // reglages opt-in, meme convention "enable_*" que le reste de ce
             // bloc - le second (self-service, cf. son propre commentaire dans
             // DEFAULTS ci-dessus) n'a de sens que si le premier est actif,
             // dependance imposee par upsertForEntity() a l'ecriture, pas ici.
             $migration->addField($table, 'enable_signature_delegation', 'bool', ['value' => 0, 'after' => 'enable_movement_signature']);
             $migration->addField($table, 'enable_self_service_delegation', 'bool', ['value' => 0, 'after' => 'enable_signature_delegation']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'donation_states')) {
             $migration->addField($table, 'donation_states', 'text', ['after' => 'return_states']);
             $migration->addField($table, 'vente_states', 'text', ['after' => 'donation_states']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'reforme_states')) {
             // Date de réforme automatique sur changement d'État (cf. ROADMAP.md,
             // issue #78) : nouveau groupe d'États configurable, même mécanisme que
             // handover_states/return_states/donation_states/vente_states ci-dessus.
             $migration->addField($table, 'reforme_states', 'text', ['after' => 'vente_states']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_destruction')) {
             // Destruction (issue #78, suite de la "fin de vie structurée" - reste
             // apres la date de réforme automatique livrée ci-dessus) : même
             // mécanisme que enable_don/enable_vente (bascule + groupe d'États
             // déclencheurs dédié).
             $migration->addField($table, 'enable_destruction', 'bool', ['value' => 0, 'after' => 'enable_vente']);
             $migration->addField($table, 'destruction_states', 'text', ['after' => 'reforme_states']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_residual_value')) {
             // Valeur résiduelle (cf. ROADMAP.md, V2, issue #77) : durée utile
             // "personnalisable" = ce réglage en mois, jamais codée en dur - même
             // convention "enable_* + paramètres" que le score de santé ci-dessus.
             $migration->addField($table, 'enable_residual_value', 'bool', ['value' => 1, 'after' => 'reforme_states']);
             $migration->addField($table, 'residual_value_duration_months', 'integer', ['value' => 60, 'after' => 'enable_residual_value']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_decision_aid')) {
             // Module d'aide à la décision (cf. ROADMAP.md, V2, issue #79) : moteur
             // de règles simple combinant le score de santé et la valeur résiduelle
             // ci-dessus, tous deux déjà réglables - seul un nouveau seuil dédié est
             // introduit (residual_value_low_threshold_percent), le score de santé
             // réutilise directement health_score_warning_threshold, déjà existant.
             $migration->addField($table, 'enable_decision_aid', 'bool', ['value' => 1, 'after' => 'residual_value_duration_months']);
             $migration->addField($table, 'residual_value_low_threshold_percent', 'integer', ['value' => 20, 'after' => 'enable_decision_aid']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_environmental_passport')) {
             // Passeport environnemental (cf. ROADMAP.md V3, issue #80) : bascule
             // opt-in, meme convention "enable_*" que le reste de ce bloc - defaut
             // DESACTIVE (contrairement a enable_residual_value/enable_decision_aid,
             // actifs par defaut) car cette fonctionnalite depend entierement d'une
             // saisie manuelle qu'aucune instance existante n'a encore faite.
             $migration->addField($table, 'enable_environmental_passport', 'bool', ['value' => 0, 'after' => 'residual_value_low_threshold_percent']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_reuse_benefit')) {
             // Benefice du reemploi / impact evite (cf. ROADMAP.md V3, issue #81) :
             // meme convention "opt-in, defaut desactive" que enable_environmental_passport
             // juste au-dessus, pour la meme raison (depend d'une saisie manuelle
             // qu'aucune instance existante n'a encore faite).
             $migration->addField($table, 'enable_reuse_benefit', 'bool', ['value' => 0, 'after' => 'enable_environmental_passport']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_co_signature')) {
             // Signatures multiples (issue #143) : contre-signature du
             // responsable hierarchique du beneficiaire, en plus de la
             // signature de ce dernier - meme convention "enable_*" opt-in,
             // defaut desactive, que le reste de ce bloc. Si aucun
             // responsable n'est renseigne pour le beneficiaire au moment du
             // lancement, la remise reste mono-signataire (cf.
             // Assetsign::launchWorkflow()) : jamais de blocage pour donnee
             // organisationnelle manquante.
             $migration->addField($table, 'enable_co_signature', 'bool', ['value' => 0, 'after' => 'enable_reuse_benefit']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_pending_signatures_banner')) {
             // Bandeau "documents a signer" (issue #150) : actif par defaut, y
             // compris pour les entites deja configurees - cf. son commentaire
             // dans DEFAULTS ci-dessus.
             $migration->addField($table, 'enable_pending_signatures_banner', 'bool', ['value' => 1, 'after' => 'enable_co_signature']);
             $migration->migrationOneTable($table);
         }
         // Issue #506 : signature du technicien sur les attributions et les restitutions, desactivee
         // pour toutes les entites existantes (rien ne change sans decision de l'administrateur).
         if (!$DB->fieldExists($table, 'technician_signature_handover')) {
             $migration->addField($table, 'technician_signature_handover', 'bool', ['value' => 0, 'after' => 'enable_co_signature']);
             $migration->addField($table, 'technician_signature_return', 'bool', ['value' => 0, 'after' => 'technician_signature_handover']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_in_person_signature')) {
             // Signature sur place (issue #152) : opt-in, cf. son commentaire dans DEFAULTS.
             $migration->addField($table, 'enable_in_person_signature', 'bool', ['value' => 0, 'after' => 'enable_pending_signatures_banner']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'departure_on_deactivation')) {
             // Depart d'un salarie (issue #157) : opt-in, cf. DEFAULTS.
             $migration->addField($table, 'departure_on_deactivation', 'bool', ['value' => 0, 'after' => 'enable_in_person_signature']);
             $migration->addField($table, 'departure_on_end_date', 'bool', ['value' => 0, 'after' => 'departure_on_deactivation']);
             $migration->addField($table, 'departure_end_date_days', 'integer', ['value' => 7, 'after' => 'departure_on_end_date']);
             $migration->migrationOneTable($table);
         }
         // Issue #507 : delai d'alerte du Materiel a recuperer, 30 jours par defaut (addField() ne fait
         // rien si la colonne existe deja).
         $migration->addField($table, 'recovery_end_date_days', 'integer', ['value' => 30, 'after' => 'departure_end_date_days']);
         $migration->migrationOneTable($table);
         if (!$DB->fieldExists($table, 'show_qr_code')) {
             $migration->addField($table, 'show_qr_code', 'bool', ['value' => 0, 'after' => 'enable_maintenance_signature']);
             $migration->addField($table, 'currency_symbol', 'string', ['value' => '€', 'after' => 'show_qr_code']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_qr_label')) {
             // Etiquette QR code imprimable sur le materiel (cf. ROADMAP.md V3, issue
             // #82) : reglage DISTINCT de show_qr_code ci-dessus (celui-ci concerne le
             // QR code incruste sur les fiches PDF) - defaut ACTIF (contrairement a
             // show_qr_code), pour que la fonctionnalite soit immediatement
             // decouvrable depuis l'onglet Passeport materiel sans reglage prealable.
             $migration->addField($table, 'enable_qr_label', 'bool', ['value' => 1, 'after' => 'show_qr_code']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'preview_watermark_text')) {
             $migration->addField($table, 'preview_watermark_text', 'string', ['value' => 'APERÇU', 'after' => 'currency_symbol']);
             $migration->addField($table, 'preview_watermark_opacity', 'integer', ['value' => 25, 'after' => 'preview_watermark_text']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'company_name')) {
             $migration->addField($table, 'company_name', 'string', ['value' => '', 'after' => 'logo_force_children']);
             $migration->addField($table, 'protect_pdf', 'bool', ['value' => 0, 'after' => 'company_name']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'passport_retention_years')) {
             $migration->addField($table, 'passport_retention_years', 'integer', ['value' => 3, 'after' => 'protect_pdf']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_passport')) {
             $migration->addField($table, 'enable_passport', 'bool', ['value' => 1, 'after' => 'protect_pdf']);
             $migration->addField($table, 'passport_visible_types', 'text', ['after' => 'passport_retention_years']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'show_infocom_dates')) {
             $migration->addField($table, 'show_infocom_dates', 'bool', ['value' => 1, 'after' => 'passport_visible_types']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'show_linked_tickets')) {
             $migration->addField($table, 'show_linked_tickets', 'bool', ['value' => 1, 'after' => 'show_infocom_dates']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'enable_health_score')) {
             $migration->addField($table, 'enable_health_score', 'bool', ['value' => 1, 'after' => 'show_linked_tickets']);
             $migration->addField($table, 'health_weight_age', 'integer', ['value' => 30, 'after' => 'enable_health_score']);
             $migration->addField($table, 'health_weight_incidents', 'integer', ['value' => 30, 'after' => 'health_weight_age']);
             $migration->addField($table, 'health_weight_damage', 'integer', ['value' => 25, 'after' => 'health_weight_incidents']);
             $migration->addField($table, 'health_weight_movements', 'integer', ['value' => 15, 'after' => 'health_weight_damage']);
             $migration->migrationOneTable($table);
         }
         if (!$DB->fieldExists($table, 'health_score_good_threshold')) {
             $migration->addField($table, 'health_score_good_threshold', 'integer', ['value' => 70, 'after' => 'health_weight_movements']);
             $migration->addField($table, 'health_score_warning_threshold', 'integer', ['value' => 40, 'after' => 'health_score_good_threshold']);
             $migration->addField($table, 'health_score_good_color', 'string', ['value' => '#2fb344', 'after' => 'health_score_warning_threshold']);
             $migration->addField($table, 'health_score_warning_color', 'string', ['value' => '#f76707', 'after' => 'health_score_good_color']);
             $migration->addField($table, 'health_score_critical_color', 'string', ['value' => '#d63939', 'after' => 'health_score_warning_color']);
             $migration->migrationOneTable($table);
         }
          // Audit code mort : jamais branchee (aucun formulaire ne la soumet,
          // upsertForEntity() ne l'ecrit jamais) : le mecanisme de gabarit par
          // defaut reellement utilise est Template::getDefaultFor(), base sur
          // la colonne is_default de glpi_plugin_assetsign_templates.
         if ($DB->fieldExists($table, 'default_plugin_assetsign_templates_id')) {
             $migration->dropField($table, 'default_plugin_assetsign_templates_id');
         }
          // Issue #228 : poids du facteur « consommation d'énergie » (plugin Carbon), 0 par défaut
          // pour ne pas modifier les scores existants.
         if (!$DB->fieldExists($table, 'allow_typed_signature')) {
             $migration->addField($table, 'allow_typed_signature', 'bool', ['value' => 1]);
         }
         if (!$DB->fieldExists($table, 'health_weight_energy')) {
             $migration->addField($table, 'health_weight_energy', 'integer', ['value' => 0, 'after' => 'health_weight_movements']);
             $migration->migrationOneTable($table);
         }
          // Issue #572 : informations de remise et e-mails sur le PDF.
         if (!$DB->fieldExists($table, 'pdf_show_emails')) {
            foreach (['pdf_show_prepared_by', 'pdf_show_previous_assignee', 'pdf_show_handed_over_by', 'pdf_show_emails'] as $pdfField) {
                $migration->addField($table, $pdfField, 'bool', ['value' => 1]);
            }
             $migration->migrationOneTable($table);
         }
          // Issue #369 : photos de l'etat des lieux dans le PDF signe (desactive par defaut).
         if (!$DB->fieldExists($table, 'photos_in_pdf')) {
             $migration->addField($table, 'photos_in_pdf', 'bool', ['value' => 0, 'after' => 'enable_damage_annotation']);
             $migration->migrationOneTable($table);
         }
          // Issue #479 : signalement depuis « Mon matériel », ticket direct par defaut (rien ne change).
         if (!$DB->fieldExists($table, 'report_mode')) {
             $migration->addField($table, 'report_mode', 'integer', ['value' => ReportRouting::MODE_TICKET]);
            foreach (ReportRouting::FORM_FIELDS as $formField) {
                $migration->addField($table, $formField, 'fkey');
            }
             $migration->migrationOneTable($table);
         }
         // Issue #498 : États d'un matériel retiré et place du symbole monétaire (rien ne change).
         if (!$DB->fieldExists($table, 'retired_states')) {
             $migration->addField($table, 'retired_states', 'text', []);
             $migration->addField($table, 'currency_before', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #631 : valeur d'achat montree a la personne, desactivee (rien ne change).
         if (!$DB->fieldExists($table, 'show_purchase_value')) {
             $migration->addField($table, 'show_purchase_value', 'bool', ['value' => 0, 'after' => 'currency_before']);
             $migration->migrationOneTable($table);
         }
         // Issue #270 : plans des locaux, desactives (rien ne change).
         if (!$DB->fieldExists($table, 'enable_floor_plans')) {
             $migration->addField($table, 'enable_floor_plans', 'bool', ['value' => 0, 'after' => 'show_purchase_value']);
             $migration->addField($table, 'floor_plan_itemtypes', 'text', ['after' => 'enable_floor_plans']);
             $migration->migrationOneTable($table);
             $DB->update($table, ['floor_plan_itemtypes' => self::FLOOR_PLAN_ITEMTYPES], ['floor_plan_itemtypes' => null]);
         }
         // Issue #377 : application mobile hors ligne, desactivee (rien ne change).
         if (!$DB->fieldExists($table, 'enable_offline_app')) {
             $migration->addField($table, 'enable_offline_app', 'bool', ['value' => 0, 'after' => 'floor_plan_itemtypes']);
             $migration->addField($table, 'offline_retention_days', 'int unsigned NOT NULL DEFAULT 7', ['after' => 'enable_offline_app']);
             $migration->migrationOneTable($table);
         }
         // Issue #268 : badges d'acces, desactives (rien ne change).
         if (!$DB->fieldExists($table, 'enable_badges')) {
             $migration->addField($table, 'enable_badges', 'bool', ['value' => 0, 'after' => 'offline_retention_days']);
             $migration->addField($table, 'badge_itemtype', 'string', ['value' => '', 'after' => 'enable_badges']);
             $migration->migrationOneTable($table);
         }
         // Issue #673 : regroupements, desactives (rien ne change).
         if (!$DB->fieldExists($table, 'enable_groupings')) {
             $migration->addField($table, 'enable_groupings', 'bool', ['value' => 0, 'after' => 'badge_itemtype']);
             $migration->migrationOneTable($table);
         }
         // Issue #510 : duree de conservation des fiches terminees, desactivee (rien ne change).
         if (!$DB->fieldExists($table, 'sheet_retention_mode')) {
             $migration->addField($table, 'sheet_retention_mode', 'bool', ['value' => 0]);
             $migration->addField($table, 'sheet_retention_years', 'integer', ['value' => 5]);
             $migration->addField($table, 'sheet_retention_delete_pdf', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #569 : espace du responsable, desactive par defaut (donnees de personnes).
         if (!$DB->fieldExists($table, 'enable_team_space')) {
             $migration->addField($table, 'enable_team_space', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #554 : quantites du parc et alerte de stock bas.
         if (!$DB->fieldExists($table, 'stock_repair_states')) {
             $migration->addField($table, 'stock_repair_states', 'text', []);
             $migration->addField($table, 'stock_alert_users', 'text', []);
             $migration->addField($table, 'stock_alert_groups', 'text', []);
             $migration->migrationOneTable($table);
         }
         // Issue #508 : dates de l'onglet Gestion, desactivees par defaut (rien ne change).
         if (!$DB->fieldExists($table, 'fill_use_date')) {
             $migration->addField($table, 'fill_use_date', 'bool', ['value' => 0]);
             $migration->addField($table, 'fill_inventory_date', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #557 : licences et consommables sur les fiches, desactives par defaut (rien ne change).
         if (!$DB->fieldExists($table, 'enable_license_lines')) {
             $migration->addField($table, 'enable_license_lines', 'bool', ['value' => 0]);
             $migration->addField($table, 'enable_consumable_lines', 'bool', ['value' => 0]);
             $migration->addField($table, 'departure_check_licenses', 'bool', ['value' => 0]);
             $migration->migrationOneTable($table);
         }
         // Issue #323 : retour a distance, desactive par defaut (types de l'installation neuve).
         if (!$DB->fieldExists($table, 'enable_return_tracking')) {
             $migration->addField($table, 'enable_return_tracking', 'bool', ['value' => 0]);
             $migration->addField($table, 'return_instructions', 'text', []);
             $migration->addField($table, 'return_address', 'text', []);
             $migration->addField($table, 'return_tracking_url', "varchar(255) NOT NULL DEFAULT ''");
             $migration->addField($table, 'return_shipping_days', 'int unsigned NOT NULL DEFAULT 7');
             $migration->addField($table, 'return_reminder_delays', "varchar(255) NOT NULL DEFAULT '2,7'");
             $migration->addField($table, 'return_escalation_days', 'int unsigned NOT NULL DEFAULT 14');
             $migration->addField($table, 'return_manager_id', 'int unsigned NOT NULL DEFAULT 0');
             $migration->migrationOneTable($table);
         }
         // Issue #373 : fiches de prêt depuis les réservations, désactivées par défaut (rien ne change).
         if (!$DB->fieldExists($table, 'enable_reserved_loans')) {
             $migration->addField($table, 'enable_reserved_loans', 'bool', ['value' => 0]);
             $migration->addField($table, 'reserved_loan_return_days', 'int unsigned NOT NULL DEFAULT 0');
             $migration->migrationOneTable($table);
         }
         // Issue #372 : approbation avant une fiche de sortie, desactivee par defaut (rien ne change).
         if (!$DB->fieldExists($table, 'disposal_approval_types')) {
             $migration->addField($table, 'disposal_approval_types', "varchar(255) NOT NULL DEFAULT '[]'");
             $migration->addField($table, 'disposal_approver_id', 'int unsigned NOT NULL DEFAULT 0');
             $migration->addField($table, 'disposal_approver_group_id', 'int unsigned NOT NULL DEFAULT 0');
             $migration->migrationOneTable($table);
         }
         // Issue #553 : signature à distance sans compte GLPI, désactivée par défaut.
         if (!$DB->fieldExists($table, 'external_sign_types')) {
             $migration->addField($table, 'external_sign_types', "varchar(255) NOT NULL DEFAULT '[]'", ['after' => 'disposal_approver_group_id']);
             $migration->addField($table, 'external_sign_code_email', 'bool', ['value' => 0, 'after' => 'external_sign_types']);
             $migration->addField($table, 'external_sign_validity_days', 'int unsigned NOT NULL DEFAULT 3', ['after' => 'external_sign_code_email']);
             $migration->migrationOneTable($table);
         }
         // Issue #449 : types des colonnes ajoutees par les migrations alignes sur l'installation neuve.
         self::alignMigratedColumnTypes($migration, $table);
      }
   }

   /**
    * Colonnes que les migrations ajoutaient en `int` signe (type 'integer' de Migration) alors que
    * l'installation neuve les cree en `int unsigned` (issue #449).
    */
   private const UNSIGNED_INT_COLUMNS = [
       'passport_retention_years', 'health_weight_age', 'health_weight_incidents', 'health_weight_damage',
       'health_weight_movements', 'health_weight_energy', 'health_score_good_threshold',
       'health_score_warning_threshold', 'charter_renewal_months', 'charter_deadline_days',
       'expiry_warning_days', 'draft_reminder_days', 'preview_watermark_opacity', 'return_returned_state',
       'return_damaged_state', 'residual_value_duration_months', 'residual_value_low_threshold_percent',
       'departure_end_date_days', 'recovery_end_date_days', 'loan_reminder_days', 'arrival_begin_date_days',
       'renewal_default_years', 'sheet_retention_years',
       'reference_seq_digits', 'qr_label_width', 'qr_label_height', 'qr_label_qr_size', 'qr_label_font_size',
       'qr_label_spacing', 'qr_label_margin',
   ];

   /**
    * Colonnes que les migrations ajoutaient en `varchar(255)` (type 'string' de Migration) alors que
    * l'installation neuve les cree en `varchar(7)` (issue #449).
    */
   private const COLOR_COLUMNS = ['health_score_good_color', 'health_score_warning_color', 'health_score_critical_color'];

   /**
    * Aligne les types des colonnes ajoutees par les migrations sur ceux de l'installation neuve.
    * Idempotent : une colonne deja au bon type n'est pas touchee. Sans perte : une valeur que le
    * nouveau type ne peut pas contenir (entier negatif, couleur de plus de 7 caracteres), donc deja
    * refusee par le plugin, est d'abord remplacee par la valeur par defaut de la colonne.
    */
   private static function alignMigratedColumnTypes(Migration $migration, string $table): void {
       global $DB;

       $fields = $DB->listFields($table, false);
       $changed = false;
      foreach (self::UNSIGNED_INT_COLUMNS as $column) {
          $type = strtolower((string) ($fields[$column]['Type'] ?? ''));
         if ($type === '' || str_contains($type, 'unsigned')) {
             continue;
         }
          $default = (int) self::DEFAULTS[$column];
          $DB->update($table, [$column => $default], [$column => ['<', 0]]);
          $migration->changeField($table, $column, $column, "int unsigned NOT NULL DEFAULT $default");
          $changed = true;
      }
      foreach (self::COLOR_COLUMNS as $column) {
          $type = strtolower((string) ($fields[$column]['Type'] ?? ''));
         if ($type === '' || $type === 'varchar(7)') {
             continue;
         }
          $default = (string) self::DEFAULTS[$column];
         foreach ($DB->request(['SELECT' => ['id', $column], 'FROM' => $table]) as $row) {
            if (mb_strlen((string) $row[$column]) > 7) {
                $DB->update($table, [$column => $default], ['id' => $row['id']]);
            }
         }
          $migration->changeField($table, $column, $column, "varchar(7) NOT NULL DEFAULT '$default'");
          $changed = true;
      }
      if ($changed) {
          $migration->migrationOneTable($table);
      }
   }
}
