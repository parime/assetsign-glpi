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

namespace GlpiPlugin\Assetsign\Dashboard;

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\CreationFailure;
use GlpiPlugin\Assetsign\Recovery;
use GlpiPlugin\Assetsign\StockCount;
use GlpiPlugin\Assetsign\StockOverview;

/**
 * Fonctions "provider" des cartes de tableau de bord du plugin (widgets
 * "bigNumber"), enregistrees via le hook Hooks::DASHBOARD_CARDS (cf. setup.php).
 * Chaque methode suit le contrat attendu par Glpi\Dashboard\Provider::bigNumberItem() :
 * un tableau ['number' => int, 'url' => string, 'label' => string, 'icon' => string].
 */
final class CardProvider
{
   public static function pending(array $params = []): array {
       return self::countByStatus([...Assetsign::STATUSES_AWAITING_SIGNATURE, Assetsign::STATUS_AWAITING_TECHNICIAN], 'En attente de signature', $params);
   }

   public static function signed(array $params = []): array {
       return self::countByStatus(Assetsign::STATUSES_SIGNED, 'Signées', $params);
   }

   public static function expired(array $params = []): array {
       return self::countByStatus([Assetsign::STATUS_EXPIRED], 'Expirées', $params);
   }

    /**
     * Echecs de creation automatique (createAssetsign()/launchWorkflow()) des
     * self::RECENT_WINDOW_DAYS derniers jours - cf. CreationFailure, demande
     * explicite pour rendre visible un mecanisme jusqu'ici isole en silence
     * (par design, cf. TROUBLESHOOTING.md) pour ne jamais faire planter la
     * sauvegarde du materiel, mais du coup invisible sans consulter
     * files/_log/assetsign.log a la main.
     */
   public static function failures(array $params = []): array {
       global $DB, $CFG_GLPI;

       // Dernier argument false (contrairement a countByStatus() ci-dessous) :
       // cette table n'a pas de colonne is_recursive (ce n'est pas un item
       // GLPI a part entiere, juste un journal d'evenements) - true y ferait
       // echouer la requete en SQL invalide.
       $where = ['date_creation' => ['>', date('Y-m-d H:i:s', strtotime('-' . CreationFailure::RECENT_WINDOW_DAYS . ' days'))]]
           + getEntitiesRestrictCriteria(CreationFailure::getTable(), '', '', false);

       $count = (int) $DB->request([
           'COUNT' => 'cpt',
           'FROM'  => CreationFailure::getTable(),
           'WHERE' => $where,
       ])->current()['cpt'];

       return [
           'number' => $count,
           // Pas de liste dediee pour ces echecs (perimetre volontairement
           // limite a une carte de tableau de bord, cf. TROUBLESHOOTING.md) :
           // renvoie vers la configuration du plugin plutot que vers la liste
           // des remises, qui ne contient justement PAS ces echecs.
           'url'    => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/config.php',
           'label'  => __('Échecs de création (30 derniers jours)', 'assetsign'),
           'icon'   => 'ti ti-alert-triangle',
       ];
   }

    /**
     * Issue #507 (ISO 27001 A.5.11) : personnes dont le matériel est à récupérer (compte
     * désactivé, supprimé, date de fin passée ou dans le délai d'alerte réglé par entité, cf.
     * Recovery::defaultDays()). Zéro sans les droits de la vue.
     */
   public static function recoveryPeople(array $params = []): array {
       return self::recovery('people', __('Personnes dont le matériel est à récupérer', 'assetsign'));
   }

    /** Issue #507 : matériels à récupérer, même périmètre que recoveryPeople(). */
   public static function recoveryItems(array $params = []): array {
       return self::recovery('items', __('Matériels à récupérer', 'assetsign'));
   }

   private static function recovery(string $what, string $label): array {
       global $CFG_GLPI;

       return [
           'number' => Recovery::counts()[$what],
           'url'    => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/recovery.php',
           'label'  => $label,
           'icon'   => Recovery::getIcon(),
       ];
   }

    /** Issue #554 : quantités du parc, entités actives et matériel lisible seulement. */
   public static function stockAvailable(array $params = []): array {
       return self::stock(StockOverview::cardNumber(StockCount::STOCK), __('Matériels en stock', 'assetsign'));
   }

   public static function stockAssigned(array $params = []): array {
       return self::stock(StockOverview::cardNumber(StockCount::ASSIGNED), __('Matériels attribués', 'assetsign'), 'ti ti-user-check');
   }

   public static function stockLoaned(array $params = []): array {
       return self::stock(StockOverview::cardNumber(StockCount::LOAN), __('Matériels en prêt', 'assetsign'), 'ti ti-calendar-time');
   }

   public static function stockOverdue(array $params = []): array {
       return self::stock(StockOverview::cardNumber(StockCount::OVERDUE), __('Matériels en prêt, retour en retard', 'assetsign'), 'ti ti-calendar-x');
   }

    /** Issue #554 : types au seuil bas, seulement si tout le périmètre du seuil est visible. */
   public static function stockLow(array $params = []): array {
       return self::stock(count(StockOverview::lowStock()), __('Types de matériel en stock bas', 'assetsign'), 'ti ti-alert-triangle');
   }

   private static function stock(int $number, string $label, ?string $icon = null): array {
       global $CFG_GLPI;

       return [
           'number' => $number,
           'url'    => $CFG_GLPI['root_doc'] . StockOverview::PAGE,
           'label'  => $label,
           'icon'   => $icon ?? StockOverview::getIcon(),
       ];
   }

   private static function countByStatus(array $statuses, string $label, array $params): array {
       global $DB;

       // Restreint aux entites actives de la session, exactement comme le fait
       // Glpi\Dashboard\Provider::bigNumberItem() pour tout itemtype "entity
       // assign" (cf. son test `$item->isEntityAssign()`). Sans ca, ces widgets
       // comptaient TOUJOURS toutes les remises de tout GLPI, quelle que soit
       // l'entite active choisie par l'utilisateur : incoherent avec le reste
       // des widgets du tableau de bord, et avec le travail d'heritage de
       // configuration par entite fait par ailleurs dans ce plugin.
       $where = ['status' => $statuses, 'is_deleted' => 0]
           + getEntitiesRestrictCriteria(Assetsign::getTable(), '', '', true);

       $count = (int) $DB->request([
           'COUNT' => 'cpt',
           'FROM'  => Assetsign::getTable(),
           'WHERE' => $where,
       ])->current()['cpt'];

       return [
           'number' => $count,
           // Issue #571 : la liste filtrée sur les fiches comptées (sans filtre, elle s'ouvre sur
           // les attributions en attente).
           'url'    => Assetsign::getListURL($statuses),
           'label'  => __($label, 'assetsign'),
           'icon'   => Assetsign::getIcon(),
       ];
   }
}
