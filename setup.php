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

/**
 * Plugin assetsign - Gestion des assetsigns de materiel avec signature electronique
 *
 * Declaration du plugin aupres de GLPI : version, prerequis, hooks.
 * L'installation/desinstallation et les fonctions procedurales de hook
 * vivent dans hook.php ; la logique metier vit dans src/.
 */

use Glpi\Plugin\Hooks;

// GLPI n'autoload que ses propres dependances : chaque plugin doit charger
// les siennes lui-meme (ici Dompdf, installe via `composer install` dans ce dossier).
if (is_readable(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

define('PLUGIN_ASSETSIGN_VERSION', '2.65.0');
define('PLUGIN_ASSETSIGN_MIN_GLPI', '11.0.0');
// GLPI 11 ET 12 depuis un seul code source (cf. src/Compat/).
define('PLUGIN_ASSETSIGN_MAX_GLPI', '12.99.99');
// PHP 8.2 (et non plus 8.3) depuis le 10 octobre 2026 : rien dans le code ni dans ses dependances
// n'exige 8.3 (verifie : lint integral sous PHP 8.2, chargement des classes en CI, suite de tests
// sous PHP 8.2 via la CI officielle GLPI), et GLPI 11 fonctionne des PHP 8.2 - meme minimum que les
// plugins jumeaux grcmanager et Configuration-glpi-auto.
define('PLUGIN_ASSETSIGN_MIN_PHP', '8.2.0');

// Types d'actifs geres par defaut (surchargeable via la configuration)
const PLUGIN_ASSETSIGN_DEFAULT_ITEMTYPES = ['Computer', 'Monitor', 'Peripheral', 'Phone'];

// Seuils "degradation complete" (100%) du score de sante (cf. ROADMAP.md,
// PassportEvent::getHealthScore()) - fixes pour l'instant, seul le POIDS de
// chaque facteur est ajustable par l'administrateur (Configuration >
// Passeport materiel). Valeurs de depart raisonnables, documentees et
// modifiables par une future PR si l'usage reel montre qu'elles sont trop
// larges/etroites - pas une science exacte, cf. sources en fin de ROADMAP.md.
const PLUGIN_ASSETSIGN_HEALTH_AGE_FULL_DEGRADATION_DAYS = 1826; // 5 ans
const PLUGIN_ASSETSIGN_HEALTH_INCIDENTS_FULL_DEGRADATION_COUNT = 5; // 5 tickets lies
const PLUGIN_ASSETSIGN_HEALTH_DAMAGE_FULL_DEGRADATION_POINTS = 6; // 6 points (1=mineur, 2=majeur)
const PLUGIN_ASSETSIGN_HEALTH_MOVEMENTS_FULL_DEGRADATION_COUNT = 5; // 5 "vies" (changements de detenteur)

/**
 * Appelée par GLPI avant l'ouverture de la session, donc avant plugin_init_assetsign().
 *
 * Issue #553 : page « stateless », le cookie de session n'est ni lu ni envoyé. Une session GLPI ouverte
 * dans le même navigateur est donc ignorée. Déclarée plus tard, elle n'aurait aucun effet.
 */
function plugin_assetsign_boot(): void {
    \Glpi\Http\SessionManager::registerPluginStatelessPath('assetsign', '#^/front/externalsign\.php$#');
}

function plugin_init_assetsign(): void {
    global $PLUGIN_HOOKS, $CFG_GLPI;

    // Tout ce qui suit référence de vraies classes du plugin (WorkflowTypeRegistry ci-dessous,
    // Menu::class dans le hook MENU_TOADD plus bas...) -
    // sans ce garde-fou, cette fonction plante en erreur fatale PHP sur une version de GLPI
    // incompatible (cas réel rencontré avec GLPI 12.0.0-rc2 avant la couche Compat/ :
    // "Type of GlpiPlugin\Assetsign\Assetsign::$rightname must be string, as in class CommonGLPI").
    // GLPI 11 et 12 sont désormais supportés ; ce garde-fou protège d'une future version majeure
    // non encore vérifiée.
    //
    // Comparaison de version explicite, PAS `Plugin::isPluginActive('assetsign')` : cette fonction
    // est aussi appelée (et son contenu genuinement necessaire) PENDANT `plugin:install` lui-meme,
    // avant que le plugin ne soit actif : confirme en conditions reelles, la premiere version de ce
    // correctif cassait l'installation sur GLPI 11 avec "Plugin assetsign : type de workflow
    // inconnu (id=0)" (WorkflowTypeRegistry jamais peuplee car `isPluginActive()` renvoie faux
    // pendant l'installation elle-meme). Seule la VERSION de GLPI doit court-circuiter cette
    // fonction, jamais l'etat d'activation.
   if (version_compare(GLPI_VERSION, PLUGIN_ASSETSIGN_MAX_GLPI, '>')) {
       return;
   }

    // --- Types de fiche geres par le plugin ------------------------------------------
    // Enregistres a chaque requete (comme le reste de cette fonction) : ajouter un
    // futur type (Don, Vente...) se fera ici, sans toucher a Assetsign.php/Template.php/
    // HandoverPdfBuilder qui consultent tous le registre (voir
    // GlpiPlugin\Assetsign\Workflow\WorkflowTypeRegistry).
    \GlpiPlugin\Assetsign\Workflow\WorkflowTypeRegistry::register(new \GlpiPlugin\Assetsign\Workflow\HandoverType());
    \GlpiPlugin\Assetsign\Workflow\WorkflowTypeRegistry::register(new \GlpiPlugin\Assetsign\Workflow\ReturnType());
    \GlpiPlugin\Assetsign\Workflow\WorkflowTypeRegistry::register(new \GlpiPlugin\Assetsign\Workflow\DonType());
    \GlpiPlugin\Assetsign\Workflow\WorkflowTypeRegistry::register(new \GlpiPlugin\Assetsign\Workflow\VenteType());
    \GlpiPlugin\Assetsign\Workflow\WorkflowTypeRegistry::register(new \GlpiPlugin\Assetsign\Workflow\DestructionType());
    // Issue #536 : compte rendu d'intervention signe, rattache a un ticket.
    \GlpiPlugin\Assetsign\Workflow\WorkflowTypeRegistry::register(new \GlpiPlugin\Assetsign\Workflow\InterventionType());

    // --- Declenchement du workflow : affectation / restitution / echange -------------
    // Types geres en dur (Computer, Monitor, Peripheral, Phone) + tous les actifs
    // personnalises actifs a cet instant (Glpi\Asset\AssetDefinitionManager) : comme
    // plugin_init_assetsign() est rejoue a chaque requete, un actif personnalise cree ou
    // active apres coup est pris en compte au prochain chargement de page, sans avoir
    // a modifier ni reinstaller le plugin. Voir Config::getAllManageableItemtypes().
    $manageableItemtypes = \GlpiPlugin\Assetsign\Config::getAllManageableItemtypes();

    $itemHooks = array_fill_keys($manageableItemtypes, 'plugin_assetsign_item_assignment');
    // Issue #221 : la creation d'un compte peut preparer son arrivee (Arrival::onUserAdd()).
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['assetsign']    = $itemHooks + ['User' => 'plugin_assetsign_user_add'];
    // Issue #157 : la desactivation d'un compte peut preparer son depart (Departure::onUserUpdate()).
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['assetsign'] = $itemHooks + ['User' => 'plugin_assetsign_user_update'];
    // Issue #372 : reponse a la validation GLPI d'une demande de sortie du parc.
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['assetsign'][TicketValidation::class] = [\GlpiPlugin\Assetsign\DisposalRequest::class, 'onValidationPreUpdate'];
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['assetsign'][TicketValidation::class] = [\GlpiPlugin\Assetsign\DisposalRequest::class, 'onValidationUpdate'];
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['assetsign'][TicketValidation::class] = [\GlpiPlugin\Assetsign\DisposalRequest::class, 'onValidationPurge'];
    // Issue #611 : le profil de dotation suit la vie du compte, du lieu et des types de matériel.
   foreach (\GlpiPlugin\Assetsign\EquipmentProfile::TARGETS as $equipmentTarget) {
       // Issue #673 : le regroupement aussi.
       $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['assetsign'][$equipmentTarget] = 'plugin_assetsign_target_purge';
       // Issues #650 et #673 : profil et regroupement choisis par l'action groupée « Modifier » de GLPI.
       $PLUGIN_HOOKS[Hooks::POST_PREPAREUPDATE]['assetsign'][$equipmentTarget] = 'plugin_assetsign_target_update';
   }
   foreach ($manageableItemtypes as $manageableItemtype) {
       $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['assetsign'][$manageableItemtype . 'Type'] = [\GlpiPlugin\Assetsign\EquipmentProfile::class, 'onTypePurge'];
   }
    // Issue #270 : un lieu supprimé perd aussi son plan, un matériel supprimé sa position.
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['assetsign'][Location::class] = 'plugin_assetsign_location_purge';
   foreach (\GlpiPlugin\Assetsign\FloorPlan::availableItemtypes() as $floorPlanItemtype) {
       $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['assetsign'][$floorPlanItemtype] = [\GlpiPlugin\Assetsign\FloorPlanAssets::class, 'onAssetPurge'];
   }

    $purgeHooks = array_fill_keys($manageableItemtypes, 'plugin_assetsign_item_pre_purge');
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_PURGE]['assetsign'] = $purgeHooks;
    // Issue #170 : fenetre de confirmation de la feuille d'attribution, sur la fiche du materiel.
    $PLUGIN_HOOKS[Hooks::POST_ITEM_FORM]['assetsign'] = 'plugin_assetsign_post_item_form';

    $PLUGIN_HOOKS[Hooks::USE_MASSIVE_ACTION]['assetsign'] = true;

    // Adresse du webhook (Teams, Slack, Mattermost) et cle privee du scellement (issue #375),
    // chiffrees par GLPIKey : declarees pour que la commande de changement de cle de GLPI
    // (security:change_key) les rechiffre.
    $PLUGIN_HOOKS[Hooks::SECURED_FIELDS]['assetsign'] = array_merge(
        \GlpiPlugin\Assetsign\Notification\ChatWebhook::securedFields(),
        \GlpiPlugin\Assetsign\SealSettings::securedFields(),
    );

    // --- Accès direct à la configuration depuis Configuration > Plugins --------------
    // Rend le nom du plugin cliquable dans la liste des plugins (comme les plugins
    // officiels), lien direct vers la configuration sans passer par le menu Administration.
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['assetsign'] = 'front/config.php';

    // --- Accès à la page de signature -----------------------------------------------
    // Connexion GLPI obligatoire (choix du projet) : c'est deja le comportement PAR
    // DEFAUT du pare-feu GLPI 11 (Glpi\Http\Firewall) pour tout script legacy
    // front/*.php, y compris pour les plugins. La ligne ci-dessous est volontairement
    // explicite (STRATEGY_AUTHENTICATED) pour documenter que c'est un choix assume et
    // non un oubli : la seule fois ou l'on aurait autrement besoin de la declarer
    // c'est pour l'inverse (STRATEGY_NO_CHECK), qui n'est plus utilise ici.
    // Le controle d'identite fin (seul le beneficiaire peut voir/signer SON document,
    // pas n'importe quel utilisateur connecte) est fait dans Api\SignController.
    \Glpi\Http\Firewall::addPluginStrategyForLegacyScripts(
        'assetsign',
        '#^/front/sign\.php#',
        \Glpi\Http\Firewall::STRATEGY_AUTHENTICATED
    );

    // --- Signature à distance sans compte GLPI (issue #553) ------------------------------
    // Seule page du plugin ouverte sans connexion. Déclaration officielle de GLPI 11 et 12 :
    // Firewall (aucun contrôle de connexion) ici, SessionManager dans plugin_assetsign_boot().
    // Une page sans session n'a pas le contrôle CSRF du cœur : front/externalsign.php a le sien.
    // Contrôles : option de l'entité, jeton du lien, code (GlpiPlugin\Assetsign\Api\ExternalSignController).
    \Glpi\Http\Firewall::addPluginStrategyForLegacyScripts(
        'assetsign',
        '#^/front/externalsign\.php$#',
        \Glpi\Http\Firewall::STRATEGY_NO_CHECK
    );

    // --- Vidage automatique d'OPcache apres mise a jour --------------------------------
    // front/opcache_reset.php (appele automatiquement par plugin_assetsign_install(),
    // cf. hook.php) restreint lui-meme l'acces a 127.0.0.1/::1 : aucune session
    // GLPI n'existe a ce moment (script CLI), STRATEGY_NO_CHECK est donc necessaire
    // ici : le controle de securite reste fait par le endpoint lui-meme.
    \Glpi\Http\Firewall::addPluginStrategyForLegacyScripts(
        'assetsign',
        '#^/front/opcache_reset\.php#',
        \Glpi\Http\Firewall::STRATEGY_NO_CHECK
    );

    // --- Enregistrement des classes -------------------------------------------------
    // 'User' en plus des materiels geres : onglet Assetsigns cote beneficiaire
    // (Assetsign::getTabNameForItem()/showForUser() filtrent alors par users_id
    // plutot que par itemtype/items_id) - retrouver d'un coup d'œil tout ce
    // qu'une personne a recu, sans avoir a savoir sur quel materiel chercher.
    Plugin::registerClass(\GlpiPlugin\Assetsign\Assetsign::class, [
        // Issue #183 : onglet « Remise de materiel » sur les tickets.
        'addtabon' => array_merge($manageableItemtypes, ['User', 'Ticket']),
    ]);
    Plugin::registerClass(\GlpiPlugin\Assetsign\Config::class, [
        'addtabon' => ['Entity'],
    ]);
    Plugin::registerClass(\GlpiPlugin\Assetsign\Template::class);
    // Onglet « AssetSign » des profils : attribuer les droits du plugin depuis l'interface.
    Plugin::registerClass(\GlpiPlugin\Assetsign\Profile::class, [
        'addtabon' => ['Profile'],
    ]);
    // Issue #157 : dossiers de depart, porteurs de leurs propres notifications.
    Plugin::registerClass(\GlpiPlugin\Assetsign\Departure::class);
    Plugin::registerClass(\GlpiPlugin\Assetsign\Arrival::class);
    // Issue #323 : retours a distance, porteurs de leurs propres notifications.
    Plugin::registerClass(\GlpiPlugin\Assetsign\ReturnShipment::class);
    // Issue #553 : signature sans compte GLPI, porteuse de ses propres notifications.
    Plugin::registerClass(\GlpiPlugin\Assetsign\ExternalSignature::class);
    // Issue #158 : campagnes d'attestation et attestations (porteuses de leurs notifications).
    Plugin::registerClass(\GlpiPlugin\Assetsign\Campaign::class);
    // Issue #374 : échéances publiées dans le planning de GLPI (filtre « Échéances »).
    Plugin::registerClass(\GlpiPlugin\Assetsign\Deadline::class, ['planning_types' => true]);
    Plugin::registerClass(\GlpiPlugin\Assetsign\Attestation::class);
    // Accessory/MaintenanceChecklistItem sont des CommonDropdown standards :
    // aucun attribut de registerClass requis, leur comportement de liste
    // deroulante vient de leur classe parente.
    Plugin::registerClass(\GlpiPlugin\Assetsign\Accessory::class);
    Plugin::registerClass(\GlpiPlugin\Assetsign\MaintenanceChecklistItem::class);
    // Checklists qualite reutilisables sur les mouvements Assetsign (attribution,
    // restitution, don, vente) - cf. ROADMAP.md V1, issue #74. Distinct de
    // MaintenanceChecklistItem (sous-systeme Maintenance, deliberement separe).
    Plugin::registerClass(\GlpiPlugin\Assetsign\ChecklistItem::class);
    // Issue #611 : profils de dotation, onglet « Dotation » des utilisateurs et des lieux.
    Plugin::registerClass(\GlpiPlugin\Assetsign\EquipmentProfile::class);
    Plugin::registerClass(\GlpiPlugin\Assetsign\EquipmentAllocation::class, [
        'addtabon' => \GlpiPlugin\Assetsign\EquipmentProfile::TARGETS,
    ]);
    // Issue #268 : profils d'accès des badges.
    Plugin::registerClass(\GlpiPlugin\Assetsign\AccessProfile::class);
    // Issue #673 : regroupements de lieux et de personnes.
    Plugin::registerClass(\GlpiPlugin\Assetsign\Grouping::class);
    // Issue #270 : onglet « Plan » des lieux ; l'image est un document lié au plan.
    Plugin::registerClass(\GlpiPlugin\Assetsign\FloorPlan::class, ['addtabon' => [Location::class]]);
    $CFG_GLPI['document_types'][] = \GlpiPlugin\Assetsign\FloorPlan::class;
    // Maintenance : sous-systeme volontairement separe du moteur Assetsign (cf.
    // Maintenance.php) : possede neanmoins son propre onglet sur les memes
    // materiels geres, comme Assetsign, pour rester decouvrable depuis la fiche
    // du materiel en plus de son propre menu (ci-dessous).
    // Issue #223 : aussi sur les tickets (onglet « Préparation de poste » du nouvel arrivant).
    Plugin::registerClass(\GlpiPlugin\Assetsign\Maintenance::class, [
        'addtabon' => array_merge($manageableItemtypes, ['Ticket']),
    ]);
    // Passeport materiel/utilisateur : agrege Assetsign + Maintenance en lecture
    // seule (cf. PassportEvent::recordForAssetsign()/recordForMaintenance()),
    // avec deux onglets distincts sur les memes points d'accroche que Assetsign
    // ci-dessus : sur le materiel (getTabNameForItem()/showForItem(), filtre
    // par itemtype/items_id) ET sur 'User' (showForUser(), filtre par
    // users_id, vue symetrique cote beneficiaire).
    Plugin::registerClass(\GlpiPlugin\Assetsign\PassportEvent::class, [
        'addtabon' => array_merge($manageableItemtypes, ['User']),
    ]);
    // Mouvements structurés (issue #75, cf. docs/design/ADR-passeport-v1.md section
    // 3.2) : nouvel onglet sur les mêmes matériels gérés que Assetsign/Maintenance
    // (jamais sur 'User' - un mouvement décrit un déplacement de matériel, pas un
    // changement de bénéficiaire, cf. PassportEvent::recordForMovement()).
    Plugin::registerClass(\GlpiPlugin\Assetsign\Movement::class, [
        'addtabon' => $manageableItemtypes,
    ]);
    // Onglet "Documents" natif GLPI sur la fiche du mouvement lui-même (bulletin de
    // livraison, document de transport...) : réutilise Document_Item, la relation
    // polymorphe déjà native GLPI (cf. risque 2.2 de l'ADR), jamais un nouveau
    // stockage de documents. Même mécanisme que n'importe quel itemtype de plugin
    // qui veut hériter de cet onglet sans le réécrire (CommonDBTM::defineTabs()
    // ajoute automatiquement l'onglet Document dès que le type figure ici).
    $CFG_GLPI['document_types'][] = \GlpiPlugin\Assetsign\Movement::class;
    // Issue #322 : attestations d'effacement des donnees, onglet sur les memes materiels geres
    // (le PDF signe et le rapport de l'outil leur sont lies par Document_Item).
    Plugin::registerClass(\GlpiPlugin\Assetsign\WipeAttestation::class, [
        'addtabon' => $manageableItemtypes,
    ]);
    $CFG_GLPI['document_types'][] = \GlpiPlugin\Assetsign\WipeAttestation::class;
    // Issue #326 : chaine de possession d'un materiel saisi, onglet sur les materiels geres, les
    // tickets et, quand le plugin GRC est actif, ses incidents de securite (aucune dependance dure).
    $custodyTabs = array_merge($manageableItemtypes, ['Ticket']);
   if (Plugin::isPluginActive(\GlpiPlugin\Assetsign\CustodyCase::GRC_PLUGIN)) {
       $custodyTabs[] = \GlpiPlugin\Assetsign\CustodyCase::GRC_INCIDENT_CLASS;
   }
    Plugin::registerClass(\GlpiPlugin\Assetsign\CustodyCase::class, ['addtabon' => $custodyTabs]);
    $CFG_GLPI['document_types'][] = \GlpiPlugin\Assetsign\CustodyCase::class;
    // Issue #536 : onglet « Compte rendu d'intervention » des tickets.
    Plugin::registerClass(\GlpiPlugin\Assetsign\InterventionReport::class, ['addtabon' => ['Ticket']]);

    // --- Notifications ------------------------------------------------------------
    // Rien a enregistrer explicitement : pour un itemtype namespace (GlpiPlugin\Assetsign\Assetsign),
    // GLPI resout automatiquement la classe cible par convention de nom
    // (NotificationTarget::getInstanceClass) vers GlpiPlugin\Assetsign\NotificationTargetAssetsign.

    // Issue #591 : types proposés dans les listes de Configuration > Notifications (filtre de
    // recherche, nouvelle notification, nouveau modèle).
   foreach ([
       \GlpiPlugin\Assetsign\Assetsign::class,
       \GlpiPlugin\Assetsign\Attestation::class,
       \GlpiPlugin\Assetsign\Charter::class,
       \GlpiPlugin\Assetsign\Departure::class,
       \GlpiPlugin\Assetsign\ExternalSignature::class,
       \GlpiPlugin\Assetsign\ReturnShipment::class,
       \GlpiPlugin\Assetsign\StockThreshold::class,
   ] as $notifiedItemtype) {
       Plugin::registerClass($notifiedItemtype, ['notificationtemplates_types' => true]);
   }

    // --- Widgets de tableau de bord --------------------------------------------------
    $PLUGIN_HOOKS[Hooks::DASHBOARD_CARDS]['assetsign'] = 'plugin_assetsign_dashboard_cards';

    // --- "Mes documents a signer" (issue #150) -----------------------------------------
    // Bandeau sur la page d'accueil quand un document attend la signature de l'utilisateur
    // connecte : DISPLAY_CENTRAL est appele a la fois par l'accueil de l'interface standard
    // (Central::showGlobalDashboard()) et par celui de l'interface simplifiee
    // (templates/pages/helpdesk/index.html.twig), en GLPI 11 comme en 12.
    $PLUGIN_HOOKS[Hooks::DISPLAY_CENTRAL]['assetsign'] = 'plugin_assetsign_display_central';
    // Issue #523 : entree « Mon matériel et mes documents » au premier niveau du bandeau de
    // l'interface simplifiee (a cote de Tickets, Reservations, FAQ), et non plus dans le sous-menu
    // Plugins : HELPDESK_MENU_ENTRY ne sait faire que le sous-menu, REDEFINE_MENUS ajoute l'entree
    // (GlpiPlugin\Assetsign\HelpdeskMenu). L'interface standard n'est pas touchee.
    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['assetsign'] = 'plugin_assetsign_redefine_menus';

    // --- Intitulés (Configuration > Intitulés) ----------------------------------------
    // Gabarits de assetsign est une liste deroulante classique : au lieu de l'ajouter au
    // menu Administration, on l'enregistre ici pour qu'elle apparaisse dans la page
    // Intitulés comme n'importe quelle liste deroulante de GLPI (voir
    // Plugin::getDropdowns(), qui appelle automatiquement plugin_assetsign_getDropdown()
    // pour chaque plugin actif : aucune entree $PLUGIN_HOOKS n'est necessaire pour ce
    // hook "auto", le nom de fonction est resolu par convention).

    // --- Menu Parc : une seule entrée « AssetSign » (issues #330 et #392) ----------------------
    // Règle commune aux plugins : les réglages se font depuis la page du plugin
    // (Configuration > Plugins > AssetSign, Hooks::CONFIG_PAGE plus haut) et le plugin n'ajoute
    // qu'UNE entrée d'usage aux menus de GLPI. Les écrans d'usage (attributions, mouvements,
    // départs, campagnes, attestations d'effacement, fiches de maintenance, pilotage du parc)
    // sont les sous-pages de cette entrée, avec une barre d'onglets commune
    // (GlpiPlugin\Assetsign\Menu et MenuSection). Les intitulés (gabarits, accessoires, kits,
    // points de contrôle) restent dans Configuration > Intitulés, comme tout intitulé de GLPI.
    // Issue #392 : secteur 'assets' (Parc) et non plus 'tools' (Outils) : c'est la vie du matériel,
    // cherchée à côté des ordinateurs. Entrée déclarée dans .glpi-security-exceptions
    // (menus-entree-native), comme toute entrée dans un secteur natif de GLPI.
    // Format attendu par le coeur GLPI : une LISTE PLATE de classes par categorie
    // (pas le format documente ['types'=>[...],'icon'=>'...']) : piege deja
    // rencontre et documente dans TROUBLESHOOTING.md.
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['assetsign'] = [
        'assets' => [\GlpiPlugin\Assetsign\Menu::class],
    ];

    if (Plugin::isPluginActive('assetsign')) {
        $PLUGIN_HOOKS[Hooks::ADD_CSS]['assetsign'] = ['css/assetsign.css'];
        // Contraste des textes (palettes sombres comprises) : écrans et onglets du plugin seulement.
        $PLUGIN_HOOKS[Hooks::ADD_CSS]['assetsign'][] = 'css/assetsign-screens.css';
       if (str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/assetsign/front/')) {
           $PLUGIN_HOOKS[Hooks::ADD_CSS]['assetsign'][] = 'css/assetsign-page.css';
       }
        // Saisie rendue quand GLPI refuse un formulaire du plugin, sur ses pages et ses onglets.
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['assetsign'][] = 'js/form-draft.js';
        // Aide derrière un bouton « ? » (templates/components/help.html.twig), sur ses pages et ses onglets.
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['assetsign'][] = 'js/help.js';
        // Issue #377 : effacement des données hors ligne de l'appareil (autre compte, déconnexion, option retirée).
        \GlpiPlugin\Assetsign\OfflineApp::registerHooks((string) ($_SERVER['REQUEST_URI'] ?? ''));
    }
}

function plugin_version_assetsign(): array {
    return [
        'name'           => 'Assetsign & Signature',
        'version'        => PLUGIN_ASSETSIGN_VERSION,
        'author'         => 'Vincent GUILLOTTE',
        'license'        => 'GPL-3.0-or-later',
        'homepage'       => 'https://github.com/parime/assetsign-glpi',
        'requirements'   => [
            'glpi' => [
                'min' => PLUGIN_ASSETSIGN_MIN_GLPI,
                'max' => PLUGIN_ASSETSIGN_MAX_GLPI,
            ],
            'php' => [
                'min' => PLUGIN_ASSETSIGN_MIN_PHP,
            ],
        ],
    ];
}

function plugin_assetsign_check_prerequisites(): bool {
   if (version_compare(PHP_VERSION, PLUGIN_ASSETSIGN_MIN_PHP, '<')) {
       echo 'Ce plugin necessite PHP ' . PLUGIN_ASSETSIGN_MIN_PHP . ' ou superieur.';
       return false;
   }

   if (!is_dir(__DIR__ . '/vendor')) {
       echo 'Dependances manquantes : executez "composer install" dans le dossier du plugin.';
       return false;
   }

    return true;
}

function plugin_assetsign_check_config(bool $verbose = false): bool {
   if ($verbose) {
       echo __('Aucune verification de configuration bloquante.', 'assetsign');
   }
    return true;
}
