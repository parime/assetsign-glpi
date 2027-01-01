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

namespace GlpiPlugin\Assetsign\Api;

use GlpiPlugin\Assetsign\Assetsign;
use GlpiPlugin\Assetsign\ConditionPhoto;
use GlpiPlugin\Assetsign\ExternalSignature;
use GlpiPlugin\Assetsign\HandoverParties;
use GlpiPlugin\Assetsign\NewcomerSheet;
use GlpiPlugin\Assetsign\PaperSignature;
use GlpiPlugin\Assetsign\SheetSupply;
use GlpiPlugin\Assetsign\TechnicianSignature;

/**
 * Logique partagee par front/assetsign.form.php : une methode par action POST,
 * chacune ne faisant qu'extraire les parametres et deleguer a Assetsign : meme
 * motivation que Api\SignController pour front/sign.php (rendre ce dispatch
 * testable en PHPUnit, sans passer par le vrai front/*.php qui appelle
 * Html::back()/exit()).
 */
final class AssetsignFormController
{
    /**
     * $files : $_FILES du formulaire de creation manuelle (justificatif de don,
     * certificat de destruction) : parametre distinct de $post plutot qu'un
     * simple merge, meme convention que la separation native $_POST/$_FILES de
     * PHP, transmis tel quel jusqu'a Assetsign::createManual()/attachDocument().
     */
   public function createManual(array $post, array $files = []): string {
       Assetsign::createManual(
           (string) ($post['itemtype'] ?? ''),
           (int) ($post['items_id'] ?? 0),
           (int) ($post['type'] ?? -1),
           (int) ($post['users_id'] ?? 0),
           [
               'price'            => $post['price'] ?? 0,
               // '?:' et non '??' : cf. commentaire equivalent dans l'ancien
               // front/assetsign.form.php (champ <input type="date"> present mais
               // vide, pas absent).
               'sale_date'        => ($post['sale_date'] ?? '') ?: date('Y-m-d'),
               'beneficiary_type' => (int) ($post['beneficiary_type'] ?? 0),
               'external_name'    => (string) ($post['external_name'] ?? ''),
               'external_contact' => (string) ($post['external_contact'] ?? ''),
               'organization_name' => (string) ($post['organization_name'] ?? ''),
               'justificatif'     => $files['justificatif'] ?? null,
               'provider_name'    => (string) ($post['provider_name'] ?? ''),
               'certificat'       => $files['certificat'] ?? null,
           ]
       );

       return __('Fiche créée.', 'assetsign');
   }

    /**
     * Issue #513 : fiche d'un arrivant dont le compte n'existe pas encore.
     *
     * @throws \RuntimeException message pour l'utilisateur
     */
   public function createNewcomer(array $post): Assetsign {
       return NewcomerSheet::create(
           (string) ($post['itemtype'] ?? ''),
           (int) ($post['items_id'] ?? 0),
           (string) ($post['newcomer_firstname'] ?? ''),
           (string) ($post['newcomer_realname'] ?? '')
       );
   }

    /**
     * Issue #513 : rattachement au compte choisi dans la liste proposee, ou dans la liste complete.
     *
     * @throws \RuntimeException message pour l'utilisateur
     */
   public function attachNewcomer(Assetsign $assetsign, array $post): string {
       $choice = (string) ($post['newcomer_choice'] ?? 'other');
       NewcomerSheet::attach(
           $assetsign,
           (int) ($choice === 'other' ? ($post['users_id'] ?? 0) : $choice),
           !empty($post['confirm_attach'])
       );

       return __('Fiche rattachée au compte et matériel attribué dans GLPI. Relisez la fiche, puis envoyez-la pour signature.', 'assetsign');
   }

    /**
     * Issue #370 : passation directe du detenteur actuel a la personne choisie (deux fiches).
     *
     * @throws \RuntimeException|\InvalidArgumentException message pour l'utilisateur
     */
   public function createTransfer(array $post): string {
       $sheets = Assetsign::createTransfer(
           (string) ($post['itemtype'] ?? ''),
           (int) ($post['items_id'] ?? 0),
           (int) ($post['users_id'] ?? 0)
       );
       return \GlpiPlugin\Assetsign\Transfer::createdMessage($sheets['return'], $sheets['handover']);
   }

    /**
     * Issue #369 : photos de l'etat des lieux, prises avec l'appareil photo ou choisies parmi les
     * fichiers. Chaque fichier doit etre un vrai upload HTTP de cette requete ; son contenu est
     * controle et nettoye par ConditionPhoto::sanitize().
     *
     * @return array{added: int, errors: list<string>}
     */
   public function addConditionPhotos(Assetsign $assetsign, array $files): array {
       $upload = $files['condition_photos'] ?? [];
       $names = (array) ($upload['tmp_name'] ?? []);
       $errors = (array) ($upload['error'] ?? []);
       $added = 0;
       $messages = [];
       $number = 0;
      foreach ($names as $key => $tmpName) {
          $error = (int) ($errors[$key] ?? UPLOAD_ERR_NO_FILE);
         if ($error === UPLOAD_ERR_NO_FILE) {
             continue;
         }
          $number++;
         try {
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                throw new \RuntimeException(sprintf(__('La photo dépasse la taille maximale (%d Mo).', 'assetsign'), ConditionPhoto::MAX_BYTES / 1024 / 1024));
            }
            if ($error !== UPLOAD_ERR_OK || !is_string($tmpName) || $tmpName === '' || !is_uploaded_file($tmpName)) {
                throw new \RuntimeException(__('Échec de l\'envoi de la photo.', 'assetsign'));
            }
             ConditionPhoto::addToSheet($assetsign, $tmpName, (int) \Session::getLoginUserID());
             $added++;
         } catch (\RuntimeException $e) {
             $messages[] = sprintf(__('Photo %1$d : %2$s', 'assetsign'), $number, $e->getMessage());
         }
      }
      if ($number === 0) {
          $messages[] = __('Prenez ou choisissez au moins une photo.', 'assetsign');
      }
      if ($added > 0) {
          // Le PDF non signe reflete les photos (empreintes, et images si le reglage est actif).
          $assetsign->refreshDamageAnnotationPdf();
      }
       return ['added' => $added, 'errors' => $messages];
   }

    /**
     * Issue #276 : joint le scan de la version papier signee a la main. Le fichier doit etre un vrai
     * upload HTTP de cette requete ; son contenu est controle par PaperSignature::attachScan().
     *
     * @throws \RuntimeException message pour l'utilisateur
     */
   public function attachPaperScan(Assetsign $assetsign, array $post, array $files): string {
       $file = $files['paper_scan'] ?? [];
       $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
      if ($error === UPLOAD_ERR_NO_FILE) {
          throw new \RuntimeException(__('Choisissez le fichier du scan signé.', 'assetsign'));
      }
      if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
          throw new \RuntimeException(sprintf(__('Le scan dépasse la taille maximale (%d Mo).', 'assetsign'), PaperSignature::MAX_SCAN_BYTES / 1024 / 1024));
      }
      if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file((string) $file['tmp_name'])) {
          throw new \RuntimeException(__('Échec de l\'envoi du document.', 'assetsign'));
      }

       PaperSignature::attachScan(
           $assetsign,
           (string) $file['tmp_name'],
           (string) ($file['name'] ?? ''),
           (int) \Session::getLoginUserID(),
           (string) ($post['paper_signature_date'] ?? ''),
           ['ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')]
       );

       return __('Scan joint : la fiche est maintenant « Signé sur papier ». Le lien de signature électronique ne fonctionne plus.', 'assetsign');
   }

   public function sendReminder(Assetsign $assetsign): string {
       $assetsign->sendReminderNow();

       return __('Relance envoyée.', 'assetsign');
   }

   public function cancelRequest(Assetsign $assetsign): string {
       $assetsign->cancelRequest();

       return __('Demande annulée.', 'assetsign');
   }

    /**
     * Issue #506 : signature du technicien de la fiche, depuis la fiche (session deja ouverte,
     * jeton CSRF verifie par GLPI). Le droit est controle cote serveur par
     * TechnicianSignature::sign() : seul le technicien de la fiche, quand elle l'attend.
     *
     * @param array<string, mixed> $post
     */
   public function signAsTechnician(Assetsign $assetsign, array $post): string {
       TechnicianSignature::sign($assetsign, (string) ($post['technician_signature'] ?? ''), [
           'ip'         => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
           'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
       ]);

       return __('Fiche signée par le technicien.', 'assetsign');
   }

    /** Technicien indisponible (issue #506) : la fiche en attente de sa signature passe a un autre technicien. */
   public function reassignTechnician(Assetsign $assetsign, array $post): string {
       TechnicianSignature::reassign($assetsign, (int) ($post['users_id_tech'] ?? 0));

       return __('Technicien de la fiche réattribué.', 'assetsign');
   }

    /** Technicien indisponible (issue #506) : annulation de la fiche en attente de sa signature. */
   public function cancelAwaitingTechnician(Assetsign $assetsign): string {
       TechnicianSignature::cancel($assetsign);

       return __('Fiche annulée.', 'assetsign');
   }

    /** Delegation par un technicien/admin depuis la fiche (issue #115). */
   public function delegateSignature(Assetsign $assetsign, array $post): string {
       $assetsign->delegateSignatureTo(
           (int) ($post['delegate_users_id'] ?? 0),
           (string) ($post['delegation_reason'] ?? ''),
           (int) \Session::getLoginUserID()
       );

       return __('Signature déléguée.', 'assetsign');
   }

   /** Issue #553 : lien envoyé, code à dicter ou lien révoqué. Message vide : le code s'affiche sur la fiche. */
   public function externalSignature(Assetsign $assetsign, array $post): string {
      if (isset($post['external_send'])) {
          $link = ExternalSignature::send($assetsign, (string) ($post['external_email'] ?? ''));
          return sprintf(__('Lien de signature envoyé à %s.', 'assetsign'), $link->fields['signer_email']);
      }
      if (isset($post['external_code'])) {
          ExternalSignature::giveCode($assetsign);
          return '';
      }
       ExternalSignature::revoke($assetsign);
       return __('Le lien de signature ne fonctionne plus.', 'assetsign');
   }

   public function revokeDelegation(Assetsign $assetsign): string {
       $assetsign->revokeDelegation();

       return __('Délégation révoquée : le bénéficiaire d\'origine peut de nouveau signer.', 'assetsign');
   }

   public function addAccessory(Assetsign $assetsign, array $post): void {
       $assetsign->addAccessory(
           (int) ($post['plugin_assetsign_accessories_id'] ?? 0),
           (int) ($post['quantity'] ?? 1),
           (string) ($post['comment'] ?? '')
       );
   }

   public function removeAccessory(Assetsign $assetsign, array $post): void {
       $assetsign->removeAccessory((int) ($post['plugin_assetsign_accessories_id'] ?? 0));
   }

    /**
     * Issue #166 : ajoute un objet du parc GLPI a la fiche.
     *
     * @return array{0: string, 1: bool} message a afficher et indicateur d'erreur
     */
   public function addInventoriedItem(Assetsign $assetsign, array $post): array {
       // Issue #180 : un choix dans « Materiel disponible » (« Itemtype:id ») prime sur la recherche
       // dans tout le parc.
       $itemtype = (string) ($post['inventoried_itemtype'] ?? '');
       $items_id = (int) ($post['inventoried_items_id'] ?? 0);
      if (!empty($post['available_item']) && str_contains((string) $post['available_item'], ':')) {
          [$itemtype, $id] = explode(':', (string) $post['available_item'], 2);
          $items_id = (int) $id;
      }
       $error = $assetsign->addInventoriedItem($itemtype, $items_id);

       return $error === null ? [__('Élément ajouté : il apparaît sur le document.', 'assetsign'), false] : [$error, true];
   }

    /**
     * Issue #170 : envoie le brouillon ; depuis la fenetre, seules les lignes encore cochees
     * (keep_items[]) sont conservees.
     */
   public function sendDraft(Assetsign $assetsign, array $post): string {
       $kept = isset($post['from_confirmation'])
           ? array_map('intval', (array) ($post['keep_items'] ?? []))
           : null;
       // Issue #193 : date de retour saisie dans la fenetre de confirmation, avant l'envoi pour
       // qu'elle figure sur le document.
      if (isset($post['loan_until'])) {
          $assetsign->setLoanUntil((string) $post['loan_until']);
      }
       // Issue #572 : personne qui remet le matériel, choisie dans la même fenêtre.
      if (isset($post['users_id_handedover'])) {
          HandoverParties::setHandedOverBy($assetsign, (int) $post['users_id_handedover']);
      }
       $assetsign->sendDraft($kept);

       return __('Fiche envoyée pour signature.', 'assetsign');
   }

    /** Issue #193 : pose, change ou retire la date de retour prevue d'une attribution. */
   public function updateLoan(Assetsign $assetsign, array $post): string {
       $date = trim((string) ($post['loan_until'] ?? ''));
       $assetsign->setLoanUntil($date);

       return $date === ''
           ? __('Remise définitive : aucune date de retour.', 'assetsign')
           : sprintf(__('Prêt : retour prévu le %s.', 'assetsign'), \Html::convDate($date));
   }

    /** Issue #572 : change la personne qui remet (ou reprend) le matériel en main propre. */
   public function updateHandedOver(Assetsign $assetsign, array $post): string {
       HandoverParties::setHandedOverBy($assetsign, (int) ($post['users_id_handedover'] ?? 0));

       return __('Personne qui remet le matériel enregistrée.', 'assetsign');
   }

   public function updateDraft(Assetsign $assetsign, array $post): string {
       $assetsign->updateDraft(
           (int) ($post['users_id'] ?? 0),
           (int) ($post['plugin_assetsign_templates_id'] ?? 0)
       );

       return __('Fiche modifiée.', 'assetsign');
   }

    /** Issue #178 : enregistre le controle du retour et resume ce qui a ete fait dans GLPI. */
   public function saveReturnCheck(Assetsign $assetsign, array $post): string {
       $summary = $assetsign->saveReturnCheck((array) ($post['return_state'] ?? []), (array) ($post['return_comment'] ?? []));

       $parts = [__('Contrôle du retour enregistré.', 'assetsign')];
      if ($summary['returned'] + $summary['damaged'] > 0) {
          $parts[] = sprintf(_n('%d élément remis en stock dans GLPI.', '%d éléments remis en stock dans GLPI.', $summary['returned'] + $summary['damaged'], 'assetsign'), $summary['returned'] + $summary['damaged']);
      }
      if ($summary['tickets'] > 0) {
          $parts[] = sprintf(_n('%d ticket ouvert pour un élément manquant.', '%d tickets ouverts pour des éléments manquants.', $summary['tickets'], 'assetsign'), $summary['tickets']);
      }
       return implode(' ', $parts);
   }

    /**
     * Issue #431 : accessoires rendus d'une restitution (cases cochees), les autres « non rendus ».
     * Droit de modification de CETTE fiche (entite comprise) exige.
     */
   public function saveAccessoryReturn(Assetsign $assetsign, array $post): string {
      if (!$assetsign->can($assetsign->getID(), UPDATE)) {
          throw new \RuntimeException(__('Vous n\'avez pas le droit de modifier cette fiche.', 'assetsign'));
      }
       $notReturned = $assetsign->saveAccessoryReturn((array) ($post['returned_accessories'] ?? []));

       $message = __('Accessoires rendus enregistrés.', 'assetsign');
      if ($notReturned > 0) {
          $message .= ' ' . sprintf(_n('%d accessoire est indiqué comme non rendu sur le document.', '%d accessoires sont indiqués comme non rendus sur le document.', $notReturned, 'assetsign'), $notReturned);
      }
       return $message;
   }

    /**
     * Issue #557 : ajoute une licence ou un consommable (« Type:id »). Droit de modification de CETTE
     * fiche exige, puis droit de lecture natif sur l'element (SheetSupply::add()).
     *
     * @return array{0: string, 1: bool} message a afficher et indicateur d'erreur
     */
   public function addSupply(Assetsign $assetsign, array $post): array {
       $this->assertCanUpdate($assetsign);
       [$itemtype, $itemsId] = explode(':', (string) ($post['supply'] ?? ''), 2) + ['', '0'];
       $error = $assetsign->addSupply($itemtype, (int) $itemsId, (int) ($post['supply_quantity'] ?? 1));
      if ($error !== null) {
          return [$error, true];
      }
       SheetSupply::showWarnings($assetsign);

       return [__('Élément ajouté : il apparaît sur le document.', 'assetsign'), false];
   }

    /** @return array{0: string, 1: bool} message a afficher et indicateur d'avertissement */
   public function removeSupply(Assetsign $assetsign, array $post): array {
       $this->assertCanUpdate($assetsign);

       return $assetsign->removeSupply((int) ($post['supply_id'] ?? 0))
           ? [__('Élément retiré de la fiche.', 'assetsign'), false]
           : [SheetSupply::getUndoRefusedMessage(), true];
   }

    /** Issue #557 : nouvel essai d'affectation, sans doublon. */
   public function assignSupplies(Assetsign $assetsign): string {
       $this->assertCanUpdate($assetsign);
       SheetSupply::assign($assetsign);
       SheetSupply::showWarnings($assetsign);

       return SheetSupply::getWarnings($assetsign) === [] ? __('Licences et consommables affectés dans GLPI.', 'assetsign') : '';
   }

    /** Issue #557 : licences rendues (cases cochees), liberees a la signature. */
   public function saveSupplyReturn(Assetsign $assetsign, array $post): string {
       $this->assertCanUpdate($assetsign);
       $refused = $assetsign->saveSupplyReturn(array_values(array_map('intval', (array) ($post['returned_supplies'] ?? []))));
      if ($refused !== []) {
          \Session::addMessageAfterRedirect(htmlescape(sprintf(
              __('Votre profil n\'a pas le droit de retirer ces licences dans GLPI, elles resteront affectées à la personne après la signature : %s', 'assetsign'),
              implode(', ', $refused)
          )), false, WARNING);
      }

       return __('Licences rendues enregistrées : elles seront libérées à la signature.', 'assetsign');
   }

   private function assertCanUpdate(Assetsign $assetsign): void {
      if (!$assetsign->can($assetsign->getID(), UPDATE)) {
          throw new \RuntimeException(__('Vous n\'avez pas le droit de modifier cette fiche.', 'assetsign'));
      }
   }

   public function linkTicket(Assetsign $assetsign, array $post): string {
       $assetsign->linkTicket((int) ($post['tickets_id'] ?? 0));

       return (int) ($post['tickets_id'] ?? 0) > 0
           ? __('Fiche rattachée au ticket.', 'assetsign')
           : __('Fiche détachée du ticket.', 'assetsign');
   }

   public function discardDraft(Assetsign $assetsign): string {
       // Issue #207 : un brouillon jamais envoye n'a produit aucun document, il n'a pas sa place
       // dans l'onglet Attributions comme une feuille « annulee ». Il part a la corbeille GLPI
       // (recuperable, historique conserve ; le passeport de l'actif garde la trace de
       // l'attribution elle-meme). Une feuille deja envoyee reste visible, annulee.
       $neverSent = empty($assetsign->fields['date_sent']);
       $assetsign->cancelRequest();
      if (!$neverSent) {
          return __('Demande annulée.', 'assetsign');
      }
       $assetsign->delete(['id' => $assetsign->getID()]);

       return __('Aucune fiche ne sera envoyée : celle-ci est à la corbeille. L\'attribution du matériel dans GLPI ne change pas.', 'assetsign');
   }

   public function reopenConfirmationIfAsked(Assetsign $assetsign, array $post): void {
      if (!empty($post['reopen_confirmation'])) {
          $assetsign->getFromDB($assetsign->getID());
          $assetsign->reopenConfirmation();
      }
   }

   public function addConnectedItems(Assetsign $assetsign): string {
       $added = $assetsign->attachConnectedItems();

       return sprintf(_n('%d élément connecté ajouté.', '%d éléments connectés ajoutés.', $added, 'assetsign'), $added);
   }

   public function removeInventoriedItem(Assetsign $assetsign, array $post): void {
       $assetsign->removeInventoriedItem((int) ($post['assetsignitems_id'] ?? 0));
   }

   public function updateObservations(Assetsign $assetsign, array $post): void {
       $assetsign->updateObservations((string) ($post['observations'] ?? ''));
   }

   public function updateVenteDetails(Assetsign $assetsign, array $post): void {
       // '?:' et non '??' : meme raison que createManual() ci-dessus.
       $saleDate = (string) (($post['sale_date'] ?? '') ?: date('Y-m-d'));
       $assetsign->updateVenteDetails((float) ($post['price'] ?? 0), $saleDate);
   }

   public function updateDonDetails(Assetsign $assetsign, array $post): void {
       $assetsign->updateDonDetails((string) ($post['organization_name'] ?? ''));
   }

   public function updateDestructionDetails(Assetsign $assetsign, array $post): void {
       $assetsign->updateDestructionDetails((string) ($post['provider_name'] ?? ''));
   }

    /** Assigne/change/retire le Kit d'accessoires de cette remise (cf. ROADMAP.md V3, issue #83). */
   public function updateKit(Assetsign $assetsign, array $post): void {
       $assetsign->updateKit((int) ($post['plugin_assetsign_kits_id'] ?? 0));
   }

    /**
     * $post['checklist'] : tableau brut $_POST (id du ChecklistItem => valeur
     * soumise) - cf. ROADMAP.md V1, issue #74. Absent si aucune case/menu
     * n'a ete soumis (formulaire sans aucun point applicable) : traite comme
     * un tableau vide, jamais une erreur.
     */
   public function updateChecklist(Assetsign $assetsign, array $post): void {
       $assetsign->setChecklistValues((array) ($post['checklist'] ?? []));
   }
}
