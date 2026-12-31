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
use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use Infocom;
use Session;
use User;

/**
 * Issue #374 : calendrier des échéances, onglet « Échéances » de la rubrique Pilotage du parc
 * (Parc > AssetSign). Vue mensuelle, en lecture seule, de ce que le plugin sait déjà dater :
 *
 * - retours de prêt prévus (Loan::findActive(), prêts non rendus) ;
 * - liens de signature qui expirent (jetons valides des feuilles en attente de signature) ;
 * - dates limites des campagnes d'attestation ouvertes ;
 * - dates des départs ouverts ;
 * - dates de fin des comptes qui détiennent encore du matériel sans départ préparé (Recovery) ;
 * - fins de garantie du matériel géré (fiche financière GLPI, DeadlineLogic::warrantyEnd()).
 *
 * Rien n'est stocké ni recalculé autrement que dans les écrans d'origine. Cloisonnement : chaque
 * source est restreinte aux entités actives de la session (getEntitiesRestrictCriteria() ou la
 * collecte d'origine) ; les comptes en fin de contrat exigent en plus la lecture des utilisateurs,
 * les garanties la lecture des fiches financières et du type de matériel.
 */
class Deadline extends CommonGLPI
{
   public static function getTypeName($nb = 0): string {
       return __('Échéances', 'assetsign');
   }

   public static function getMenuName(): string {
       return self::getTypeName();
   }

   public static function getIcon(): string {
       return 'ti ti-calendar-due';
   }

   /**
    * @return array{title: string, page: string, icon: string}|false
    */
   public static function getMenuContent() {
      if (!Session::haveRight(Profile::RIGHT_ASSETSIGN, READ)) {
          return false;
      }
       return [
           'title' => self::getMenuName(),
           'page'  => '/plugins/assetsign/front/deadline.php',
           'icon'  => self::getIcon(),
       ];
   }

    /** @return array<string, string> libellé de chaque type d'échéance */
   public static function getKindLabels(): array {
       return [
           DeadlineLogic::KIND_LOAN        => __('Retour de prêt', 'assetsign'),
           DeadlineLogic::KIND_LINK        => __('Lien de signature qui expire', 'assetsign'),
           DeadlineLogic::KIND_CAMPAIGN    => __('Fin de campagne d\'attestation', 'assetsign'),
           DeadlineLogic::KIND_DEPARTURE   => __('Départ', 'assetsign'),
           DeadlineLogic::KIND_ACCOUNT_END => __('Fin de compte, matériel à récupérer', 'assetsign'),
           DeadlineLogic::KIND_WARRANTY    => __('Fin de garantie', 'assetsign'),
       ];
   }

   /**
    * Échéances du mois (« AAAA-MM ») dans les entités actives, triées par date. Chaque échéance :
    * type, date (« AAAA-MM-JJ »), intitulé, personne concernée, détail, lien vers sa fiche, entité
    * et technicien (0 sans technicien). $kinds limite les sources interrogées.
    *
    * @param list<string> $kinds
    * @return list<array{kind: string, date: string, title: string, person: string, detail: string,
    *     url: string, entities_id: int, users_id_tech: int}>
    */
   public static function collect(string $month, ?int $now = null, array $kinds = DeadlineLogic::KINDS): array {
      if (!Session::haveRight(Profile::RIGHT_ASSETSIGN, READ)) {
          return [];
      }
       $now ??= time();
       [$first, $last] = DeadlineLogic::monthBounds($month);
       $sources = [
           DeadlineLogic::KIND_LOAN        => static fn (): array => self::loans($first, $last),
           DeadlineLogic::KIND_LINK        => static fn (): array => self::expiringLinks($first, $last),
           DeadlineLogic::KIND_CAMPAIGN    => static fn (): array => self::campaigns($first, $last),
           DeadlineLogic::KIND_DEPARTURE   => static fn (): array => self::departures($first, $last),
           DeadlineLogic::KIND_ACCOUNT_END => static fn (): array => self::accountEnds($month, $last, $now),
           DeadlineLogic::KIND_WARRANTY    => static fn (): array => self::warranties($month, $first, $last),
       ];
       $events = [];
       foreach ($sources as $kind => $source) {
          if (in_array($kind, $kinds, true)) {
             $events = array_merge($events, $source());
          }
       }

       return DeadlineLogic::sort($events);
   }

    /** Droit de lecture AssetSign : filtre « Échéances » du planning de GLPI (issue #374). */
   public static function canView(): bool {
       return (bool) Session::haveRight(Profile::RIGHT_ASSETSIGN, READ);
   }

    /**
     * Clé d'identifiant des échéances publiées dans le planning (export iCal et CSV du planning,
     * qui la lisent sur chaque élément).
     */
   public static function getForeignKeyField(): string {
       return 'plugin_assetsign_deadlines_id';
   }

   /**
    * Issue #374 : échéances publiées dans le planning de GLPI (Assistance > Planning), filtre
    * « Échéances ». Seules celles dont la personne affichée est le technicien (technicien de la
    * feuille, du départ ou du matériel, lanceur de la campagne) ; jamais pour un groupe. Journées
    * entières, non modifiables, chacune avec le lien vers sa fiche.
    *
    * Publiées dans la vue du planning et l'export iCal seulement : la recherche de disponibilités
    * (et la vérification d'un créneau déjà pris) appelle aussi cette méthode, sans « planning_type »
    * ni « genical » ; une échéance n'occupe pas la journée du technicien.
    *
    * @param array<string, mixed> $params
    * @return list<array<string, mixed>>
    */
   public static function populatePlanning(array $params = []): array {
       global $CFG_GLPI;

       $who = (int) ($params['who'] ?? 0);
       $inView = isset($params['planning_type']) || !empty($params['genical']);
      if ($who <= 0 || !$inView || !empty($params['check_planned']) || !self::canView()
          || empty($params['begin']) || empty($params['end'])
      ) {
          return [];
      }
       $now = time();
       $today = date('Y-m-d', $now);
       [$begin, $end] = DeadlineLogic::planningRange((string) $params['begin'], (string) $params['end'], $today);
       $kinds = array_values(array_diff(DeadlineLogic::KINDS, [DeadlineLogic::KIND_ACCOUNT_END]));
       $labels = self::getKindLabels();
       $styles = DeadlineLogic::styles();
       $prefix = !empty($params['genical']) ? rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') : '';

       $items = [];
      foreach (DeadlineLogic::monthsBetween($begin, $end) as $month) {
         foreach (DeadlineLogic::filter(self::collect($month, $now, $kinds), null, $who) as $event) {
            if ($event['date'] < $begin || $event['date'] > $end) {
                continue;
            }
             $id = DeadlineLogic::eventId($event);
             $items[] = [
                 'itemtype'                    => self::class,
                 self::getForeignKeyField()    => $id,
                 'id'                          => $id,
                 'users_id'                    => $who,
                 'users_id_tech'               => $who,
                 'name'                        => ($labels[$event['kind']] ?? '') . ' : ' . $event['title'],
                 'content'                     => trim($event['person'] . ' ' . $event['detail']),
                 'begin'                       => $event['date'] . ' 00:00:00',
                 'end'                         => date('Y-m-d', (int) strtotime($event['date'] . ' +1 day')) . ' 00:00:00',
                 'editable'                    => false,
                 // Couleurs choisies dans le planning (personne affichée, filtre « Échéances »),
                 // comme les événements du cœur ; sans couleur de filtre, GLPI calculerait la
                 // bordure à partir du nom de la classe et échouerait.
                 'color'                       => (string) ($params['color'] ?? ''),
                 'event_type_color'            => (string) (($params['event_type_color'] ?? '') ?: '#4299e1'),
                 'url'                         => $prefix . $event['url'],
                 'kind'                        => $event['kind'],
                 'icon'                        => $styles[$event['kind']]['icon'] ?? 'ti ti-calendar',
                 'overdue'                     => in_array($event['kind'], DeadlineLogic::KINDS_WITH_DELAY, true)
                     && DeadlineLogic::isOverdue($event['date'], $today),
             ];
         }
      }

       return $items;
   }

   /**
    * Aucune échéance « non planifiée » : toutes ont une date.
    *
    * @param array<string, mixed> $params
    * @return list<array<string, mixed>>
    */
   public static function populateNotPlanned(array $params = []): array {
       return [];
   }

   /**
    * Contenu d'une échéance dans le planning (pastille et infobulle).
    *
    * @param array<string, mixed> $val élément de populatePlanning()
    * @param mixed $who
    * @param string $type
    * @param bool $complete
    */
   public static function displayPlanningItem(array $val, $who, $type = '', $complete = false): string {
       return TemplateRenderer::getInstance()->render('@assetsign/_deadline_planning_item.html.twig', [
           'item'     => $val,
           'complete' => (bool) $complete,
       ]);
   }

    /** Nom d'un matériel (ou « #id » s'il n'existe plus). */
   private static function itemName(string $itemtype, int $id): string {
       $item = is_a($itemtype, CommonDBTM::class, true) ? new $itemtype() : null;
      if ($item instanceof CommonDBTM && $item->getFromDB($id)) {
          $name = (string) $item->getName();
         if ($name !== '' && $name !== \NOT_AVAILABLE) {
             return $name;
         }
      }

       return '#' . $id;
   }

   /**
    * Échéance commune aux feuilles d'attribution (prêt, lien de signature).
    *
    * @param array<string, mixed> $row ligne de glpi_plugin_assetsign_assetsigns
    * @return array{kind: string, date: string, title: string, person: string, detail: string,
    *     url: string, entities_id: int, users_id_tech: int}
    */
   private static function sheetEvent(string $kind, string $date, array $row, string $detail): array {
       $sheet = new Assetsign();
       $sheet->fields = $row;

       return [
           'kind'          => $kind,
           'date'          => substr($date, 0, 10),
           'title'         => self::itemName((string) $row['itemtype'], (int) $row['items_id']),
           'person'        => $sheet->getBeneficiaryDisplayName(),
           'detail'        => $detail,
           'url'           => Assetsign::getFormURLWithID((int) $row['id']),
           'entities_id'   => (int) $row['entities_id'],
           'users_id_tech' => (int) ($row['users_id_tech'] ?? 0),
       ];
   }

   /**
    * Retours de prêt prévus dans le mois, prêts non encore rendus.
    *
    * @return list<array<string, mixed>>
    */
   private static function loans(string $first, string $last): array {
       $events = [];
      foreach (Loan::findActive([['loan_until' => ['>=', $first]], ['loan_until' => ['<=', $last]]]) as $row) {
          $events[] = self::sheetEvent(
              DeadlineLogic::KIND_LOAN,
              (string) $row['loan_until'],
              $row,
              sprintf(__('Feuille de prêt n° %d', 'assetsign'), (int) $row['id'])
          );
      }

       return $events;
   }

   /**
    * Liens de signature encore valides qui expirent dans le mois, pour les feuilles qui attendent
    * une signature (une échéance par feuille : le premier lien qui expire).
    *
    * @return list<array<string, mixed>>
    */
   private static function expiringLinks(string $first, string $last): array {
       global $DB;

       $sheets = Assetsign::getTable();
       $tokens = Token::getTable();
       $expiry = [];
       $rows = [];
      foreach ($DB->request([
             'SELECT'     => ["$sheets.*", "$tokens.date_expiration"],
             'FROM'       => $tokens,
             'INNER JOIN' => [$sheets => ['ON' => [$tokens => 'plugin_assetsign_assetsigns_id', $sheets => 'id']]],
             'WHERE'      => array_merge([
                 "$tokens.is_valid"        => 1,
                 "$tokens.date_used"       => null,
                 "$sheets.status"          => Assetsign::STATUSES_AWAITING_SIGNATURE,
                 "$sheets.is_deleted"      => 0,
                 ["$tokens.date_expiration" => ['>=', $first . ' 00:00:00']],
                 ["$tokens.date_expiration" => ['<=', $last . ' 23:59:59']],
             ], getEntitiesRestrictCriteria($sheets, '', '', true)),
             'ORDER'      => "$tokens.date_expiration ASC",
         ]) as $row
      ) {
          $id = (int) $row['id'];
         if (!isset($expiry[$id])) {
             $expiry[$id] = (string) $row['date_expiration'];
             $rows[$id] = $row;
         }
      }

       $events = [];
      foreach ($rows as $id => $row) {
          $events[] = self::sheetEvent(
              DeadlineLogic::KIND_LINK,
              $expiry[$id],
              $row,
              sprintf(__('Feuille n° %d en attente de signature', 'assetsign'), $id)
          );
      }

       return $events;
   }

   /**
    * Dates limites des campagnes d'attestation ouvertes, avec le nombre de réponses attendues.
    *
    * @return list<array<string, mixed>>
    */
   private static function campaigns(string $first, string $last): array {
       global $DB;

       $table = Campaign::getTable();
       $events = [];
      foreach ($DB->request([
             'FROM'  => $table,
             'WHERE' => array_merge([
                 'status' => CampaignLogic::CAMPAIGN_OPEN,
                 ['date_deadline' => ['>=', $first]],
                 ['date_deadline' => ['<=', $last]],
             ], getEntitiesRestrictCriteria($table, '', '', true)),
         ]) as $row
      ) {
          $campaign = new Campaign();
          $campaign->fields = $row;
          $stats = $campaign->getStats();
          $events[] = [
              'kind'          => DeadlineLogic::KIND_CAMPAIGN,
              'date'          => (string) $row['date_deadline'],
              'title'         => (string) ($row['name'] !== '' ? $row['name'] : '#' . $row['id']),
              'person'        => '',
              'detail'        => sprintf(__('%1$d réponse(s) attendue(s) sur %2$d', 'assetsign'), $stats['pending'], $stats['total']),
              'url'           => Campaign::getFormURLWithID((int) $row['id']),
              'entities_id'   => (int) $row['entities_id'],
              'users_id_tech' => (int) $row['users_id'],
          ];
      }

       return $events;
   }

   /**
    * Dates des départs encore ouverts (restitution groupée pas encore signée).
    *
    * @return list<array<string, mixed>>
    */
   private static function departures(string $first, string $last): array {
       global $DB;

       $table = Departure::getTable();
       $events = [];
      foreach ($DB->request([
             'FROM'  => $table,
             'WHERE' => array_merge([
                 'status' => DepartureLogic::STATUS_OPEN,
                 ['date_departure' => ['>=', $first]],
                 ['date_departure' => ['<=', $last]],
             ], getEntitiesRestrictCriteria($table)),
         ]) as $row
      ) {
          $events[] = [
              'kind'          => DeadlineLogic::KIND_DEPARTURE,
              'date'          => (string) $row['date_departure'],
              'title'         => getUserName((int) $row['users_id']),
              'person'        => '',
              'detail'        => sprintf(__('Dossier de départ n° %d, restitution à signer', 'assetsign'), (int) $row['id']),
              'url'           => Departure::getFormURLWithID((int) $row['id']),
              'entities_id'   => (int) $row['entities_id'],
              'users_id_tech' => (int) $row['users_id_tech'],
          ];
      }

       return $events;
   }

   /**
    * Comptes dont la date de fin tombe dans le mois et qui détiennent encore du matériel géré,
    * sans départ préparé (Recovery::collect(), mêmes droits que la vue Matériel à récupérer).
    *
    * @return list<array<string, mixed>>
    */
   private static function accountEnds(string $month, string $last, int $now): array {
       global $CFG_GLPI;

      if (!Recovery::isVisible()) {
          return [];
      }
       $days = max(0, (int) ceil(((int) strtotime($last . ' 23:59:59') - $now) / 86400));
       $events = [];
      foreach (Recovery::collect($days, $now) as $person) {
         if ((int) $person['departure_id'] > 0 || !DeadlineLogic::inMonth($person['end_date'], $month)) {
             continue;
         }
          $user = new User();
          $url = $user->getFromDB((int) $person['users_id']) && \GlpiPlugin\Assetsign\Compat\ReAuthentication::canReadUser($user, (int) $person['users_id'])
              ? User::getFormURLWithID((int) $person['users_id'])
              : $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/recovery.php';
          $events[] = [
              'kind'          => DeadlineLogic::KIND_ACCOUNT_END,
              'date'          => substr((string) $person['end_date'], 0, 10),
              'title'         => (string) $person['name'],
              'person'        => '',
              'detail'        => sprintf(__('%d matériel(s) à récupérer, aucun départ préparé', 'assetsign'), count($person['items'])),
              'url'           => $url,
              'entities_id'   => (int) ($person['items'][0]['entities_id'] ?? 0),
              'users_id_tech' => 0,
          ];
      }

       return $events;
   }

   /**
    * Fins de garantie du mois, pour le matériel géré par AssetSign dans son entité (hors corbeille,
    * gabarits et matériel retiré du parc).
    *
    * @return list<array<string, mixed>>
    */
   private static function warranties(string $month, string $first, string $last): array {
       global $DB;

      if (!Infocom::canView()) {
          return [];
      }
       // Durée de garantie la plus longue proposée par GLPI : 120 mois. Une marge d'un mois.
       $oldestStart = date('Y-m-d', (int) strtotime($first . ' -121 months'));
       $configs = [];
       $events = [];
      foreach (Config::getAllManageableItemtypes() as $itemtype) {
         if (!is_a($itemtype, CommonDBTM::class, true) || !$itemtype::canView() || !Infocom::canApplyOn($itemtype)) {
             continue;
         }
          $table = $itemtype::getTable();
         if (!$DB->tableExists($table)) {
             continue;
         }
          $where = array_merge(
              [
                  'glpi_infocoms.warranty_duration' => ['>', 0],
                  ['glpi_infocoms.warranty_date' => ['>=', $oldestStart]],
                  ['glpi_infocoms.warranty_date' => ['<=', $last]],
              ],
              getEntitiesRestrictCriteria($table, '', '', $DB->fieldExists($table, 'is_recursive'))
          );
         foreach (['is_deleted', 'is_template'] as $flag) {
            if ($DB->fieldExists($table, $flag)) {
                $where["$table.$flag"] = 0;
            }
         }
          $select = ["$table.id", "$table.name", "$table.entities_id", 'glpi_infocoms.warranty_date', 'glpi_infocoms.warranty_duration'];
         foreach (['users_id', 'users_id_tech', 'states_id'] as $field) {
            if ($DB->fieldExists($table, $field)) {
                $select[] = "$table.$field";
            }
         }
         foreach ($DB->request([
                'SELECT'     => $select,
                'FROM'       => $table,
                'INNER JOIN' => ['glpi_infocoms' => ['ON' => [
                    'glpi_infocoms' => 'items_id',
                    $table          => 'id',
                    ['AND' => ['glpi_infocoms.itemtype' => $itemtype]],
                ]]],
                'WHERE'      => $where,
            ]) as $row
         ) {
             $end = DeadlineLogic::warrantyEnd($row['warranty_date'], (int) $row['warranty_duration']);
            if (!DeadlineLogic::inMonth($end, $month)) {
                continue;
            }
             $entityId = (int) $row['entities_id'];
             $config = $configs[$entityId] ??= Config::getForEntity($entityId);
            if (!in_array($itemtype, $config->getManagedItemtypes(), true)
                || in_array((int) ($row['states_id'] ?? 0), $config->getRetiredStates(), true)
            ) {
                continue;
            }
             $usersId = (int) ($row['users_id'] ?? 0);
             $events[] = [
                 'kind'          => DeadlineLogic::KIND_WARRANTY,
                 'date'          => (string) $end,
                 'title'         => (string) ($row['name'] !== '' && $row['name'] !== null ? $row['name'] : '#' . $row['id']),
                 'person'        => $usersId > 0 ? getUserName($usersId) : '',
                 'detail'        => Assetsign::getItemtypeLabel($itemtype),
                 'url'           => $itemtype::getFormURLWithID((int) $row['id']) . '&forcetab=Infocom$1',
                 'entities_id'   => $entityId,
                 'users_id_tech' => (int) ($row['users_id_tech'] ?? 0),
             ];
         }
      }

       return $events;
   }

    /** Langue ICU de l'utilisateur connecté (« fr_FR »), pour les noms de mois et de jours. */
   private static function locale(): string {
       return (string) ($_SESSION['glpilanguage'] ?? 'en_GB');
   }

    /** Nom du mois affiché dans la langue de l'utilisateur (« décembre 2026 »). */
   public static function monthLabel(string $month): string {
       $label = \IntlDateFormatter::formatObject(new \DateTimeImmutable($month . '-01'), 'LLLL y', self::locale());

       return is_string($label) && $label !== '' ? $label : $month;
   }

   /**
    * Noms courts des jours, du lundi au dimanche, dans la langue de l'utilisateur.
    *
    * @return list<string>
    */
   public static function weekdayLabels(): array {
       $labels = [];
      foreach (range(0, 6) as $offset) {
          // 5 janvier 2026 : un lundi.
          $label = \IntlDateFormatter::formatObject(new \DateTimeImmutable('2026-01-05 +' . $offset . ' days'), 'EEE', self::locale());
          $labels[] = is_string($label) ? $label : (string) ($offset + 1);
      }

       return $labels;
   }

   /**
    * Entités proposées dans le filtre : les entités actives de la session, par nom complet.
    *
    * @return array<int, string>
    */
   public static function entityChoices(): array {
       $choices = [];
      foreach (array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [])) as $id) {
          $choices[$id] = (string) \Dropdown::getDropdownName('glpi_entities', $id);
      }
       asort($choices);

       return $choices;
   }

    /**
     * Entités retenues par le filtre : l'entité choisie et ses sous-entités, parmi les entités
     * actives ; null (toutes les entités actives) pour un choix absent ou hors des entités actives.
     *
     * @return list<int>|null
     */
   public static function entityFilter(int $requested): ?array {
       $active = array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? []));
      if ($requested < 0 || !in_array($requested, $active, true)) {
          return null;
      }

       return array_values(array_intersect(array_map('intval', getSonsOf('glpi_entities', $requested)), $active));
   }

   /**
    * Techniciens proposés dans le filtre : ceux des échéances affichées.
    *
    * @param list<array<string, mixed>> $events
    * @return array<int, string>
    */
   public static function technicianChoices(array $events): array {
       $choices = [];
      foreach ($events as $event) {
          $id = (int) $event['users_id_tech'];
         if ($id > 0 && !isset($choices[$id])) {
             $choices[$id] = getUserName($id);
         }
      }
       asort($choices);

       return $choices;
   }

   /**
    * Ce que la page affiche pour chaque échéance : libellé, icône et couleur du type, nom du
    * technicien et de l'entité, retard.
    *
    * @param list<array<string, mixed>> $events
    * @return list<array<string, mixed>>
    */
   public static function forDisplay(array $events, string $today): array {
       $labels = self::getKindLabels();
       $styles = DeadlineLogic::styles();
       $names = [];
       $entities = [];
       $rows = [];
      foreach ($events as $event) {
          $tech = (int) $event['users_id_tech'];
          $entity = (int) $event['entities_id'];
          $rows[] = $event + [
              'kind_label'  => $labels[$event['kind']] ?? '',
              'icon'        => $styles[$event['kind']]['icon'] ?? 'ti ti-calendar',
              'color'       => $styles[$event['kind']]['color'] ?? 'secondary',
              'technician'  => $tech > 0 ? ($names[$tech] ??= getUserName($tech)) : '',
              'entity_name' => $entities[$entity] ??= (string) \Dropdown::getDropdownName('glpi_entities', $entity),
              // Échéance passée d'une chose encore à faire (prêt non rendu, campagne ou départ
              // encore ouverts, matériel toujours détenu) ; un lien expiré ou une garantie
              // terminée ne sont pas « en retard ».
              'overdue'     => in_array($event['kind'], DeadlineLogic::KINDS_WITH_DELAY, true)
                  && DeadlineLogic::isOverdue((string) $event['date'], $today),
          ];
      }

       return $rows;
   }
}
