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
use Document_Item;
use Glpi\Application\View\TemplateRenderer;
use Glpi\RichText\RichText;
use Migration;
use Session;

/**
 * Issue #536 : compte rendu d'intervention signe, rattache a un ticket.
 *
 * Ce n'est pas un nouveau moteur : le compte rendu est une fiche signee (Assetsign) de type
 * TYPE_INTERVENTION, qui porte sur le ticket (itemtype Ticket, items_id = le ticket) et reprend tout
 * le circuit existant : gabarit par entite, PDF fige avec empreinte, lien de signature et
 * notification, signature sur place, relances et expiration, version papier, document GLPI. Cette
 * table 1-vers-1 (meme motif que VenteDetails/DonDetails) ne garde que ce qui est propre au compte
 * rendu : l'instantane du ticket au moment de la generation (taches, durees, solution, materiels),
 * le reste a faire et les remarques du technicien.
 *
 * L'instantane est fige a la creation : le PDF signe est re-rendu au moment de la signature
 * (Pdf\SignatureStamper), il doit montrer exactement ce que le demandeur a relu, meme si une tache
 * est ajoutee au ticket entre-temps.
 *
 * Rien n'est cree automatiquement : le technicien redige et envoie le compte rendu depuis l'onglet
 * « Compte rendu d'intervention » du ticket (droit dedie Profile::RIGHT_INTERVENTION).
 */
class InterventionReport extends Compat\Base\InterventionReportBase
{
   public const RIGHTNAME = Profile::RIGHT_INTERVENTION;

    /** Longueur maximale du reste a faire et des remarques (texte libre). */
   public const MAX_TEXT_LENGTH = 5000;

   public static function getTypeName($nb = 0): string {
       return _n('Compte rendu d\'intervention', 'Comptes rendus d\'intervention', $nb, 'assetsign');
   }

   public static function getIcon(): string {
       return 'ti ti-clipboard-check';
   }

   public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0): string {
      if (!($item instanceof \Ticket) || $item->isNewItem() || !TabRight::canView(self::class, $item)) {
          return '';
      }
       $count = countElementsInTable(self::getTable(), ['tickets_id' => $item->getID()]);
       return self::createTabEntry(self::getTypeName(1), $count, null, self::getIcon());
   }

   public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0): bool {
       // ajax/common.tabs.php sert le contenu sans passer par getTabNameForItem().
      if (!($item instanceof \Ticket) || !TabRight::canView(self::class, $item) || !$item->can($item->getID(), READ)) {
          return false;
      }
       self::showForTicket($item);
       return true;
   }

    /** Formulaire de l'onglet du ticket : comptes rendus deja produits, puis redaction d'un nouveau. */
   public static function showForTicket(\Ticket $ticket): void {
       global $CFG_GLPI;

       $canCreate = self::canCreateFor($ticket);
       // Apercu : toutes les taches (les privees marquees), mais le temps affiche est celui du
       // compte rendu par defaut (taches publiques) ; celui des taches privees est indique a part.
       $preview = self::buildSnapshot($ticket, true);
       $publicTime = self::buildSnapshot($ticket, false)['tasks_time'];
       $formatted = self::formatSnapshot(['tasks_time' => $publicTime] + $preview);
       $formatted['private_time'] = $preview['tasks_time'] > $publicTime ? self::formatDuration($preview['tasks_time'] - $publicTime) : '';
       $formatted['show_ticket_time'] = false;
       TemplateRenderer::getInstance()->display('@assetsign/intervention_tab.html.twig', [
           'ticket'      => $ticket,
           'reports'     => self::getReportsForTicket($ticket),
           'can_create'  => $canCreate,
           'requesters'  => self::getSignableRequesters($ticket),
           'preview'     => $formatted,
           'has_private' => array_filter($preview['tasks'], static fn (array $t): bool => !empty($t['is_private'])) !== [],
           'max_length'  => self::MAX_TEXT_LENGTH,
           'form_url'    => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/intervention.form.php',
           'sheet_url'   => $CFG_GLPI['root_doc'] . '/plugins/assetsign/front/assetsign.form.php',
           'doc_url'     => $CFG_GLPI['root_doc'] . '/front/document.send.php',
           'can_open_sheet' => Session::haveRight(Assetsign::$rightname, READ),
           'csrf_token'  => Session::getNewCSRFToken(),
       ]);
   }

    /**
     * Droit de creation du compte rendu, ticket visible, et droit d'y intervenir : le modifier, ou au
     * moins y ajouter un suivi (le compte rendu en ajoute un). Un profil technicien sans droit global
     * de modification des tickets (cas du profil Technician livre avec GLPI) peut ainsi rediger le
     * compte rendu d'un ticket dont il n'est pas l'attributaire, comme il peut y ecrire un suivi.
     */
   public static function canCreateFor(\Ticket $ticket): bool {
       return Session::haveRight(self::$rightname, CREATE)
           && TabRight::canView(self::class, $ticket)
           && !$ticket->isNewItem()
           && $ticket->can($ticket->getID(), READ)
           && ($ticket->can($ticket->getID(), UPDATE) || $ticket->canAddFollowups());
   }

    /**
     * Demandeurs du ticket qui ont un compte GLPI (seuls ceux-la peuvent signer en ligne ou sur place).
     *
     * @return array<int, string> users_id => nom
     */
   public static function getSignableRequesters(\Ticket $ticket): array {
       $requesters = [];
      foreach ($ticket->getUsers(\CommonITILActor::REQUESTER) as $actor) {
          $usersId = (int) $actor['users_id'];
         if ($usersId > 0) {
             $requesters[$usersId] = \getUserName($usersId);
         }
      }
       return $requesters;
   }

    /**
     * Comptes rendus du ticket, du plus recent au plus ancien, avec l'etat de leur fiche signee.
     *
     * @return list<array<string, mixed>>
     */
   public static function getReportsForTicket(\Ticket $ticket): array {
       global $DB;

       $statuses = Assetsign::getStatuses();
       $badges = Assetsign::getStatusBadgeClasses();
       $reports = [];
      foreach ($DB->request([
          'FROM'  => self::getTable(),
          'WHERE' => ['tickets_id' => $ticket->getID()],
          'ORDER' => 'id DESC',
      ]) as $row) {
          $sheet = new Assetsign();
         if (!$sheet->getFromDB((int) $row['plugin_assetsign_assetsigns_id'])) {
             continue;
         }
          $status = (int) $sheet->fields['status'];
          $signedDoc = (int) ($sheet->fields['document_id_cosigned'] ?: ($sheet->fields['document_id_signed'] ?: ($sheet->fields['document_id_paper_scan'] ?? 0)));
          $reports[] = [
              'id'           => (int) $row['id'],
              'sheet_id'     => $sheet->getID(),
              'reference'    => Assetsign::displayReference($sheet->fields),
              'date'         => \Html::convDateTime((string) $row['date_creation']),
              'signer'       => $sheet->getBeneficiaryDisplayName(),
              'status'       => $statuses[$status] ?? '',
              'badge'        => $badges[$status] ?? 'bg-secondary-subtle text-secondary-emphasis',
              'is_signed'    => in_array($status, Assetsign::STATUSES_SIGNED, true),
              'is_deleted'   => (int) $sheet->fields['is_deleted'] === 1,
              'signed_doc'   => in_array($status, Assetsign::STATUSES_SIGNED, true) ? $signedDoc : 0,
              'unsigned_doc' => (int) $sheet->fields['document_id_unsigned'],
              'can_sign_in_person' => Session::haveRight(self::$rightname, UPDATE) && $sheet->canSignInPerson(),
          ];
      }
       return $reports;
   }

    /**
     * Cree le compte rendu du ticket et l'envoie pour signature au demandeur choisi.
     *
     * @param array{users_id?: int|string, remaining_work?: string, remarks?: string, include_private_tasks?: int|string|bool} $input
     * @throws \RuntimeException message affichable (droit, demandeur, texte trop long, echec)
     */
   public static function createForTicket(\Ticket $ticket, array $input): Assetsign {
      if (!self::canCreateFor($ticket)) {
          throw new \RuntimeException(__('Vous n\'avez pas le droit de rédiger un compte rendu d\'intervention pour ce ticket.', 'assetsign'));
      }
       $usersId = (int) ($input['users_id'] ?? 0);
      if (!array_key_exists($usersId, self::getSignableRequesters($ticket))) {
          throw new \RuntimeException(__('Le signataire doit être un demandeur du ticket qui a un compte GLPI.', 'assetsign'));
      }
       $remaining = self::cleanText((string) ($input['remaining_work'] ?? ''));
       $remarks = self::cleanText((string) ($input['remarks'] ?? ''));
       $includePrivate = !empty($input['include_private_tasks']);

       $entitiesId = (int) $ticket->fields['entities_id'];
       $config = Config::getForEntity($entitiesId);
       $template = Template::getDefaultFor(Assetsign::TYPE_INTERVENTION, $entitiesId);

       $sheet = new Assetsign();
       $sheetId = $sheet->add([
           'entities_id'                   => $entitiesId,
           'itemtype'                      => 'Ticket',
           'items_id'                      => $ticket->getID(),
           'users_id'                      => $usersId,
           'users_id_tech'                 => (int) Session::getLoginUserID(),
           'beneficiary_type'              => Assetsign::BENEFICIARY_INTERNAL,
           'plugin_assetsign_templates_id' => $template ? $template->getID() : 0,
           'tickets_id'                    => $ticket->getID(),
           'type'                          => Assetsign::TYPE_INTERVENTION,
           'status'                        => Assetsign::STATUS_PENDING,
       ]);
      if (!$sheetId) {
          throw new \RuntimeException(__('Échec de la création du compte rendu d\'intervention.', 'assetsign'));
      }

       // Avant launchWorkflow() : le PDF genere juste apres lit deja l'instantane (meme ordre que
       // VenteDetails dans Assetsign::createManual()).
       $report = new self();
       $reportId = $report->add([
           'plugin_assetsign_assetsigns_id' => $sheetId,
           'tickets_id'                     => $ticket->getID(),
           'include_private_tasks'          => $includePrivate ? 1 : 0,
           'remaining_work'                 => $remaining,
           'remarks'                        => $remarks,
           'snapshot'                       => json_encode(self::buildSnapshot($ticket, $includePrivate), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
       ]);
      if (!$reportId) {
          $sheet->delete(['id' => $sheetId], true);
          throw new \RuntimeException(__('Échec de la création du compte rendu d\'intervention.', 'assetsign'));
      }

       $sheet->getFromDB($sheetId);
       $sheet->launchWorkflow($config);

       // Trace dans le ticket : le compte rendu existe et attend une signature (suivi prive, pour
       // l'equipe ; le demandeur recoit, lui, l'invitation a signer).
       $messagesBefore = $_SESSION['MESSAGE_AFTER_REDIRECT'] ?? [];
       (new \ITILFollowup())->add([
           'itemtype'   => 'Ticket',
           'items_id'   => $ticket->getID(),
           'is_private' => 1,
           'content'    => sprintf(
               __('Compte rendu d\'intervention n° %1$s envoyé pour signature à %2$s.', 'assetsign'),
               Assetsign::displayReference($sheet->fields),
               $sheet->getBeneficiaryDisplayName()
           ),
       ]);
       $_SESSION['MESSAGE_AFTER_REDIRECT'] = $messagesBefore;

       return $sheet;
   }

    /**
     * Signature sur place depuis l'onglet du ticket : jeton lie au technicien connecte (seul ce compte
     * peut ouvrir la page), comme Assetsign::startInPersonSignature() mais avec le droit du compte
     * rendu plutot que celui des attributions.
     *
     * @return string jeton brut, a ouvrir dans front/sign.php
     * @throws \RuntimeException
     */
   public static function startInPersonSignature(int $reportsId): string {
       $report = new self();
      if (!Session::haveRight(self::$rightname, UPDATE) || !TabRight::isGranted(self::class, TabRight::TICKET) || !$report->getFromDB($reportsId)) {
          throw new \RuntimeException(__('Vous n\'avez pas le droit de faire signer cette fiche.', 'assetsign'));
      }
       $ticket = new \Ticket();
       $sheet = new Assetsign();
      if (!$ticket->getFromDB((int) $report->fields['tickets_id']) || !$ticket->can($ticket->getID(), READ)
           || !$sheet->getFromDB((int) $report->fields['plugin_assetsign_assetsigns_id'])
       ) {
          throw new \RuntimeException(__('Vous n\'avez pas le droit de faire signer cette fiche.', 'assetsign'));
      }
      if (!$sheet->canSignInPerson()) {
          throw new \RuntimeException(__('La signature sur place n\'est pas possible pour cette fiche.', 'assetsign'));
      }
       return Token::createForAssetsign($sheet, 1, witnessUsersId: (int) Session::getLoginUserID());
   }

    /**
     * Appelee a la signature (en ligne, sur place, sur papier, cf. Assetsign::notifyLinkedTicket()) :
     * PDF signe aussi lie aux materiels du compte rendu, et suivi public dans le ticket. Le ticket
     * n'est jamais resolu automatiquement : le technicien en decide.
     */
   public static function onSigned(Assetsign $sheet, int $documentsId, bool $onPaper = false): void {
       $report = self::getForAssetsign($sheet->getID());
      if ($report !== null && $documentsId > 0) {
         foreach ($report->getSnapshot()['items'] as $item) {
             $itemtype = (string) ($item['itemtype'] ?? '');
             $itemsId = (int) ($item['items_id'] ?? 0);
            if ($itemsId <= 0 || !is_a($itemtype, CommonDBTM::class, true)) {
                continue;
            }
            $criteria = ['documents_id' => $documentsId, 'itemtype' => $itemtype, 'items_id' => $itemsId];
            if (countElementsInTable(Document_Item::getTable(), $criteria) === 0 && (new $itemtype())->getFromDB($itemsId)) {
                (new Document_Item())->add($criteria);
            }
         }
      }

       (new \ITILFollowup())->add([
           'itemtype'   => 'Ticket',
           'items_id'   => (int) $sheet->fields['tickets_id'],
           'is_private' => 0,
           'content'    => sprintf(
               $onPaper
                   ? __('Le compte rendu d\'intervention n° %1$s a été signé sur papier par %2$s. Le scan du document signé est joint au ticket.', 'assetsign')
                   : __('Le compte rendu d\'intervention n° %1$s a été signé par %2$s. Le document signé est joint au ticket.', 'assetsign'),
               Assetsign::displayReference($sheet->fields),
               $sheet->getBeneficiaryDisplayName()
           ),
       ]);
   }

   public static function getForAssetsign(int $assetsignsId): ?self {
       $report = new self();
       return $report->getFromDBByCrit(['plugin_assetsign_assetsigns_id' => $assetsignsId]) ? $report : null;
   }

    /**
     * @return array{ticket: array<string, mixed>, requesters: list<string>, technicians: list<string>, items: list<array<string, mixed>>, tasks: list<array<string, mixed>>, solution: string, tasks_time: int, ticket_time: int, include_private_tasks: bool}
     */
   public function getSnapshot(): array {
       $decoded = json_decode((string) ($this->fields['snapshot'] ?? ''), true);
       return self::normalizeSnapshot(is_array($decoded) ? $decoded : []);
   }

    /**
     * Instantane du ticket : demandeurs, techniciens, materiels lies, taches (publiques seulement,
     * sauf choix contraire), solution la plus recente, durees. Textes riches convertis en texte
     * simple : le PDF les echappe comme toute saisie libre.
     *
     * @return array{ticket: array<string, mixed>, requesters: list<string>, technicians: list<string>, items: list<array<string, mixed>>, tasks: list<array<string, mixed>>, solution: string, tasks_time: int, ticket_time: int, include_private_tasks: bool}
     */
   public static function buildSnapshot(\Ticket $ticket, bool $includePrivate): array {
       global $DB;

       $names = static function (int $type) use ($ticket): array {
           $list = [];
         foreach ($ticket->getUsers($type) as $actor) {
            if ((int) $actor['users_id'] > 0) {
                $list[] = \getUserName((int) $actor['users_id']);
            }
         }
           return $list;
       };

       $items = [];
      foreach ($DB->request(['FROM' => \Item_Ticket::getTable(), 'WHERE' => ['tickets_id' => $ticket->getID()], 'ORDER' => 'id']) as $row) {
          $itemtype = (string) $row['itemtype'];
         if (!is_a($itemtype, CommonDBTM::class, true)) {
             continue;
         }
          $item = new $itemtype();
         if (!$item->getFromDB((int) $row['items_id'])) {
             continue;
         }
          $items[] = [
              'itemtype'    => $itemtype,
              'items_id'    => (int) $row['items_id'],
              'name'        => (string) ($item->fields['name'] ?? ''),
              'serial'      => (string) ($item->fields['serial'] ?? ''),
              'otherserial' => (string) ($item->fields['otherserial'] ?? ''),
          ];
      }

       $tasks = [];
       $tasksTime = 0;
       $where = ['tickets_id' => $ticket->getID()];
      if (!$includePrivate) {
          $where['is_private'] = 0;
      }
      foreach ($DB->request(['FROM' => \TicketTask::getTable(), 'WHERE' => $where, 'ORDER' => ['date', 'id']]) as $row) {
          $tasks[] = [
              'date'       => (string) ($row['date'] ?? ''),
              'technician' => (int) ($row['users_id_tech'] ?? 0) > 0 ? \getUserName((int) $row['users_id_tech']) : '',
              'actiontime' => (int) ($row['actiontime'] ?? 0),
              'content'    => self::htmlToText((string) ($row['content'] ?? '')),
              'is_private' => (int) ($row['is_private'] ?? 0) === 1,
          ];
          $tasksTime += (int) ($row['actiontime'] ?? 0);
      }

       $solution = '';
      foreach ($DB->request([
          'FROM'  => \ITILSolution::getTable(),
          'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $ticket->getID(), 'NOT' => ['status' => \CommonITILValidation::REFUSED]],
          'ORDER' => 'id DESC',
          'LIMIT' => 1,
      ]) as $row) {
          $solution = self::htmlToText((string) ($row['content'] ?? ''));
      }

       return self::normalizeSnapshot([
           'ticket' => [
               'id'     => $ticket->getID(),
               'name'   => (string) ($ticket->fields['name'] ?? ''),
               'date'   => (string) ($ticket->fields['date'] ?? ''),
               'entity' => (string) \Dropdown::getDropdownName('glpi_entities', (int) $ticket->fields['entities_id']),
           ],
           'requesters'            => $names(\CommonITILActor::REQUESTER),
           'technicians'           => $names(\CommonITILActor::ASSIGN),
           'items'                 => $items,
           'tasks'                 => $tasks,
           'solution'              => $solution,
           'tasks_time'            => $tasksTime,
           'ticket_time'           => (int) ($ticket->fields['actiontime'] ?? 0),
           'include_private_tasks' => $includePrivate,
       ]);
   }

    /**
     * @param array<string, mixed> $snapshot
     * @return array{ticket: array<string, mixed>, requesters: list<string>, technicians: list<string>, items: list<array<string, mixed>>, tasks: list<array<string, mixed>>, solution: string, tasks_time: int, ticket_time: int, include_private_tasks: bool}
     */
   public static function normalizeSnapshot(array $snapshot): array {
       return [
           'ticket'                => is_array($snapshot['ticket'] ?? null) ? $snapshot['ticket'] : [],
           'requesters'            => array_values(array_map('strval', (array) ($snapshot['requesters'] ?? []))),
           'technicians'           => array_values(array_map('strval', (array) ($snapshot['technicians'] ?? []))),
           'items'                 => array_values(array_filter((array) ($snapshot['items'] ?? []), 'is_array')),
           'tasks'                 => array_values(array_filter((array) ($snapshot['tasks'] ?? []), 'is_array')),
           'solution'              => (string) ($snapshot['solution'] ?? ''),
           'tasks_time'            => (int) ($snapshot['tasks_time'] ?? 0),
           'ticket_time'           => (int) ($snapshot['ticket_time'] ?? 0),
           'include_private_tasks' => !empty($snapshot['include_private_tasks']),
       ];
   }

    /**
     * Instantane mis en forme pour l'affichage (onglet, fiche, PDF) dans la langue courante : libelles
     * de type de materiel, dates et durees ne sont jamais figes dans une langue (issue #471).
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
   public static function formatSnapshot(array $snapshot, string $remainingWork = '', string $remarks = ''): array {
       $snapshot = self::normalizeSnapshot($snapshot);
       $items = [];
      foreach ($snapshot['items'] as $item) {
          $items[] = [
              'type_label'  => Assetsign::getItemtypeLabel((string) ($item['itemtype'] ?? '')),
              'name'        => (string) ($item['name'] ?? ''),
              'serial'      => (string) ($item['serial'] ?? ''),
              'otherserial' => (string) ($item['otherserial'] ?? ''),
          ];
      }
       $tasks = [];
      foreach ($snapshot['tasks'] as $task) {
          $tasks[] = [
              'date'       => !empty($task['date']) ? (string) \Html::convDateTime((string) $task['date']) : '',
              'technician' => (string) ($task['technician'] ?? ''),
              'duration'   => self::formatDuration((int) ($task['actiontime'] ?? 0)),
              'content'    => (string) ($task['content'] ?? ''),
              'is_private' => !empty($task['is_private']),
          ];
      }
       $ticket = $snapshot['ticket'];
       return [
           'ticket_id'      => (int) ($ticket['id'] ?? 0),
           'ticket_name'    => (string) ($ticket['name'] ?? ''),
           'ticket_date'    => !empty($ticket['date']) ? (string) \Html::convDateTime((string) $ticket['date']) : '',
           'requesters'     => implode(', ', $snapshot['requesters']),
           'technicians'    => implode(', ', $snapshot['technicians']),
           'items'          => $items,
           'tasks'          => $tasks,
           'solution'       => $snapshot['solution'],
           'tasks_time'     => self::formatDuration($snapshot['tasks_time']),
           'ticket_time'    => self::formatDuration($snapshot['ticket_time']),
           // Temps total du ticket (taches privees comprises) : seulement si les taches privees sont
           // incluses, sinon il devoilerait leur duree au demandeur.
           'show_ticket_time' => $snapshot['include_private_tasks'] && $snapshot['ticket_time'] !== $snapshot['tasks_time'],
           'include_private_tasks' => $snapshot['include_private_tasks'],
           'remaining_work' => $remainingWork,
           'remarks'        => $remarks,
       ];
   }

    /** Donnees du compte rendu pour le PDF et la fiche, null si la fiche n'en a pas. */
   public static function getDisplayDataForSheet(Assetsign $sheet): ?array {
       $report = self::getForAssetsign($sheet->getID());
      if ($report === null) {
          return null;
      }
       return self::formatSnapshot(
           $report->getSnapshot(),
           (string) ($report->fields['remaining_work'] ?? ''),
           (string) ($report->fields['remarks'] ?? '')
       );
   }

    /** Donnees fictives de l'apercu du gabarit (configuration), jamais lues en base. */
   public static function getSampleDisplayData(): array {
       return self::formatSnapshot([
           'ticket'      => ['id' => 1234, 'name' => __('Imprimante du 2e étage hors service', 'assetsign'), 'date' => date('Y-m-d 09:00:00')],
           'requesters'  => ['Alex Dupont'],
           'technicians' => ['Sophie Martin'],
           'items'       => [['itemtype' => 'Printer', 'name' => 'IMP-EXEMPLE-02', 'serial' => 'SN-EXEMPLE-042', 'otherserial' => 'INV-1234']],
           'tasks'       => [
               ['date' => date('Y-m-d 10:00:00'), 'technician' => 'Sophie Martin', 'actiontime' => 1800, 'content' => __('Diagnostic : rouleau d\'entraînement usé.', 'assetsign')],
               ['date' => date('Y-m-d 10:30:00'), 'technician' => 'Sophie Martin', 'actiontime' => 2700, 'content' => __('Remplacement du rouleau et impression de test.', 'assetsign')],
           ],
           'solution'    => __('Imprimante remise en service.', 'assetsign'),
           'tasks_time'  => 4500,
           'ticket_time' => 4500,
       ], __('Commander un rouleau de rechange.', 'assetsign'), '');
   }

    /** Duree en secondes, lisible (« 1 h 15 min », « 45 min »). */
   public static function formatDuration(int $seconds): string {
      if ($seconds <= 0) {
          return '-';
      }
       $minutes = intdiv($seconds + 59, 60);
       $hours = intdiv($minutes, 60);
       $minutes %= 60;
      if ($hours === 0) {
          return sprintf(__('%d min', 'assetsign'), $minutes);
      }
       return sprintf(__('%1$d h %2$02d min', 'assetsign'), $hours, $minutes);
   }

   private static function htmlToText(string $html): string {
      if (trim($html) === '') {
          return '';
      }
       return trim(RichText::getTextFromHtml($html, false, false, false, true, true));
   }

    /** Texte libre : sans caracteres de controle, fins de ligne unifiees, longueur bornee. */
   public static function cleanText(string $text): string {
       // Octets hors UTF-8 remplaces (sinon preg_replace() rendait null et le texte entier etait perdu).
       $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
       $text = (string) preg_replace('/[^\P{C}\n\t]/u', '', $text);
       $text = trim($text);
      if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
          throw new \RuntimeException(sprintf(__('Texte trop long : %d caractères au plus.', 'assetsign'), self::MAX_TEXT_LENGTH));
      }
       return $text;
   }

   public static function install(Migration $migration): void {
       global $DB;
       $table = self::getTable();

      if (!$DB->tableExists($table)) {
          $migration->displayMessage('Création de la table ' . $table);
          $DB->doQuery("CREATE TABLE `$table` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `plugin_assetsign_assetsigns_id` int unsigned NOT NULL,
                `tickets_id` int unsigned NOT NULL DEFAULT 0,
                `include_private_tasks` tinyint NOT NULL DEFAULT 0,
                `remaining_work` text,
                `remarks` text,
                `snapshot` longtext,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`plugin_assetsign_assetsigns_id`),
                KEY `tickets_id` (`tickets_id`),
                CONSTRAINT `fk_ir_assetsign` FOREIGN KEY (`plugin_assetsign_assetsigns_id`) REFERENCES `glpi_plugin_assetsign_assetsigns` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
      }
   }
}
