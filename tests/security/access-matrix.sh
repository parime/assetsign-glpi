#!/usr/bin/env bash
#
# -------------------------------------------------------------------------
# AssetSign for GLPI
# Copyright (C) 2026 Vincent GUILLOTTE
# https://github.com/parime/assetsign-glpi
# -------------------------------------------------------------------------
# LICENSE
#
# This program is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version. See LICENSE for the full text.
# -------------------------------------------------------------------------
#

# Matrice de controle d'acces de bout en bout (vraies requetes HTTP, vraie session GLPI).
#
# Usage : access-matrix.sh <url GLPI> <limited|admin> <login> <mot de passe> <json de setup.php>
#   limited : technicien limite a l'entite A -> rien de l'entite B n'est lisible ni modifiable
#   admin   : super-admin -> tout reste accessible (detecte un controle trop strict)
#
# Chaque page de front/ est soit testee ici (le chemin « front/<page>.php » apparait dans ce
# fichier), soit listee avec sa justification dans tests/security/not-covered.txt : la CI le
# verifie (checks/check-security-matrix-coverage.sh de parime/glpi-plugin-security (job security)), une nouvelle page ne peut donc pas
# echapper a ce test sans decision explicite.
#
# Les ecritures refusees sont aussi verifiees en base : la CI compare `setup.php snapshot` (etat des
# objets de l'entite B) avant/apres ce script.
set -u
BASE=$1 ROLE=$2 LOGIN=$3 PASSWORD=$4 IDS=$5
JAR=$(mktemp)
FAIL=0
id() { jq -r ".$1" <<< "$IDS"; }
code() { curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$@"; }
page() { curl -s -c "$JAR" -b "$JAR" -H 'X-Requested-With: XMLHttpRequest' "$@"; }
csrf() { curl -s -c "$JAR" -b "$JAR" "$BASE/front/central.php" | grep -o 'glpi:csrf_token" content="[^"]*"' | sed 's/.*content="//;s/"//'; }
expect() { # libelle, attendu, obtenu
  if [ "$2" = "$3" ]; then echo "OK  $1 ($3)"; else echo "::error::$ROLE - $1 : attendu $2, obtenu $3"; FAIL=1; fi
}
shows() { # libelle, texte, attendu (oui|non), contenu
  local got=non; grep -qF "$2" <<< "$4" && got=oui
  expect "$1" "$3" "$got"
}
# GLPI 11 protège ses formulaires par un jeton ; GLPI 12 par l'origine de la requête, que le navigateur
# annonce dans Sec-Fetch-Site ou, pour les plus anciens, dans Origin.
MAJOR=$(id glpi_major)
case $MAJOR in 11|12) ;; *) echo "::error::version de GLPI inconnue : $MAJOR"; exit 1 ;; esac
post() { # page, donnees : envoi depuis un formulaire de GLPI
  if [ "$MAJOR" = 11 ]; then code -d "$2&_glpi_csrf_token=$(csrf)" "$P/$1"
  else code -H 'Sec-Fetch-Site: same-origin' -d "$2" "$P/$1"; fi
}
forged() { # page, donnees : le même envoi, forgé (sans jeton, ou venu d'un autre site) ; 403 si tous sont refusés
  if [ "$MAJOR" = 11 ]; then code -d "$2" "$P/$1"; return; fi
  local other='Origin: https://autre-site.example' got
  got=$(code -H 'Sec-Fetch-Site: cross-site' -H "$other" -d "$2" "$P/$1"); [ "$got" = 403 ] || { echo "$got (autre site)"; return; }
  got=$(code -H 'Sec-Fetch-Site: same-site' -d "$2" "$P/$1"); [ "$got" = 403 ] || { echo "$got (sous-domaine)"; return; }
  got=$(code -H "$other" -d "$2" "$P/$1"); [ "$got" = 403 ] || { echo "$got (Origin seul)"; return; }
  echo 403
}

# Issue #645 : onglet du plugin sur un ticket ou un équipement (contenu servi, ou réponse vide).
item_tab() { # type GLPI, id, onglet
  local url="$BASE/ajax/common.tabs.php?_target=%2Ffront%2Fcentral.php&_itemtype=$1&_glpi_tab=GlpiPlugin%5CAssetsign%5C$3%241&id=$2"
  # Un élément refusé par GLPI (autre entité) répond 403 ou une réponse vide selon la version.
  if [ "$(code -H 'X-Requested-With: XMLHttpRequest' "$url")" = 200 ] && grep -q '<div' <<< "$(page "$url")"; then echo oui; else echo non; fi
}
item_tabs() { # suffixe de l'entité, attendu
  local tab
  for tab in Assetsign Maintenance CustodyCase InterventionReport; do
    expect "onglet $tab du ticket de $1" "$2" "$(item_tab Ticket "$(id "ticket_$1")" "$tab")"
  done
  for tab in Assetsign Maintenance PassportEvent Movement WipeAttestation CustodyCase; do
    expect "onglet $tab du PC de $1" "$2" "$(item_tab Computer "$(id "computer_$1")" "$tab")"
  done
}

for try in 1 2 3 4 5; do
  rm -f "$JAR"
  token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/" | grep -o 'name="_glpi_csrf_token" value="[^"]*"' | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "login_name=$LOGIN" --data-urlencode "login_password=$PASSWORD" \
    --data-urlencode "_glpi_csrf_token=$token" -d noAUTO=1 "$BASE/front/login.php"
  [ "$(code "$BASE/front/central.php")" = 200 ] && break
  [ "$try" = 5 ] && { echo "::error::connexion impossible pour $LOGIN"; exit 1; }
  sleep 3
done

P=$BASE/plugins/assetsign/front; code "$P/setup.php" >/dev/null # #512 : assistant vu d'abord, sinon config.php l'ouvre à sa place (302)
if [ "$ROLE" = limited ]; then
  SEE_B=non; NF=404; DENY=403; DENY_POST=403; NF_POST=404; DENY_W=403; NF_OFFICE=403
else
  SEE_B=oui; NF=200; DENY=200; DENY_POST=302; NF_POST=302; DENY_W=302; NF_OFFICE=404
fi

# --- Enregistrements designes par leur id (lecture) ---
expect "front/assetsign.form.php : feuille de A"              200   "$(code "$P/assetsign.form.php?id=$(id assetsign_A)")"
expect "front/assetsign.form.php : feuille de B"              $NF   "$(code "$P/assetsign.form.php?id=$(id assetsign_B)")"
# Issue #276 : version papier de la feuille de B (impression tracee en base, verifiee par la CI).
expect "front/assetsign.form.php : version papier de B"       $NF   "$(code "$P/assetsign.form.php?id=$(id assetsign_B)&paper_pdf=form")"
expect "front/assetsign.form.php : etat des lieux papier de B" $NF  "$(code "$P/assetsign.form.php?id=$(id assetsign_B)&paper_pdf=condition")"
expect "front/maintenance.form.php : maintenance de B"        $NF   "$(code "$P/maintenance.form.php?id=$(id maintenance_B)")"
expect "front/movement.form.php : mouvement de B"             $NF   "$(code "$P/movement.form.php?id=$(id movement_B)")"
# Issue #322 : attestation d'effacement des donnees.
expect "front/wipeattestation.form.php : attestation de A"    200   "$(code "$P/wipeattestation.form.php?id=$(id wipe_A)")"
expect "front/wipeattestation.form.php : attestation de B"    $NF   "$(code "$P/wipeattestation.form.php?id=$(id wipe_B)")"
expect "front/departure.form.php : depart de A"               200   "$(code "$P/departure.form.php?id=$(id departure_A)")"
expect "front/departure.form.php : depart de B"               $DENY "$(code "$P/departure.form.php?id=$(id departure_B)")"
expect "front/campaign.form.php : campagne de A"              200   "$(code "$P/campaign.form.php?id=$(id campaign_A)")"
expect "front/campaign.form.php : campagne de B"              $DENY "$(code "$P/campaign.form.php?id=$(id campaign_B)")"
expect "front/campaign.form.php : export CSV de B"            $DENY "$(code "$P/campaign.form.php?id=$(id campaign_B)&export=csv")"
# Issue #368 : campagne d'inventaire physique (page, export CSV).
expect "front/physicalinventory.form.php : inventaire de A"   200   "$(code "$P/physicalinventory.form.php?id=$(id physicalinventory_A)")"
expect "front/physicalinventory.form.php : inventaire de B"   $DENY "$(code "$P/physicalinventory.form.php?id=$(id physicalinventory_B)")"
expect "front/physicalinventory.form.php : export CSV de B"   $DENY "$(code "$P/physicalinventory.form.php?id=$(id physicalinventory_B)&export=csv")"
expect "front/attestation.form.php : attestation de A"        200   "$(code "$P/attestation.form.php?id=$(id attestation_A)")"
expect "front/attestation.form.php : attestation de B"        $DENY "$(code "$P/attestation.form.php?id=$(id attestation_B)")"
expect "front/template.form.php : gabarit de B"               $DENY "$(code "$P/template.form.php?id=$(id templates_B)")"
expect "front/kit.form.php : kit de B"                        $DENY "$(code "$P/kit.form.php?id=$(id kits_B)")"
expect "front/accessory.form.php : accessoire de B"           $DENY "$(code "$P/accessory.form.php?id=$(id accessories_B)")"
expect "front/checklistitem.form.php : point de B"            $DENY "$(code "$P/checklistitem.form.php?id=$(id checklistitems_B)")"
expect "front/maintenancechecklistitem.form.php : point de B" $DENY "$(code "$P/maintenancechecklistitem.form.php?id=$(id maintenancechecklistitems_B)")"
expect "front/qrlabel.php : etiquette d'un PC de B"           $NF   "$(code "$P/qrlabel.php?itemtype=Computer&items_id=$(id computer_B)")"
# Issue #278 : un lot d'étiquettes n'existe que dans la session qui l'a créé ; jeton inconnu ou forgé : introuvable.
expect "front/qrlabels.php : lot d'une autre session"          404   "$(code "$P/qrlabels.php?batch=0123456789abcdef0123456789abcdef")"
expect "front/qrlabels.php : jeton forgé"                     404   "$(code "$P/qrlabels.php?batch=..%2F..%2Fetc")"
expect "front/config.php : configuration de B"                $DENY "$(code "$P/config.php?entities_id=$(id b)")"
# Issue #517 : fiche et historique d'une charte informatique ; lecture d'une charte dans le
# libre-service (seulement une charte qui concerne la personne connectée).
expect "front/charter.form.php : charte de A"                 200   "$(code "$P/charter.form.php?id=$(id charter_A)")"
expect "front/charter.form.php : charte de B"                 $DENY "$(code "$P/charter.form.php?id=$(id charter_B)")"
expect "front/charterversions.php : historique de la charte de B" $NF "$(code "$P/charterversions.php?charters_id=$(id charter_B)")"
# Issue #698 : historique ouvert depuis une campagne (celle de A fait attester du materiel : pas de charte).
expect "front/charterversions.php : depuis une campagne de B" 404 "$(code "$P/charterversions.php?campaigns_id=$(id campaign_B)")"
expect "front/charterversions.php : depuis une campagne sans charte" 404 "$(code "$P/charterversions.php?campaigns_id=$(id campaign_A)")"
# Issue #605 : conformité globale d'une charte (comptes nommés et leurs signatures).
expect "front/chartercompliance.php : charte de A"            200   "$(code "$P/chartercompliance.php?id=$(id charter_A)")"
expect "front/chartercompliance.php : charte de B"            $DENY "$(code "$P/chartercompliance.php?id=$(id charter_B)")"
expect "front/chartercompliance.php : conditions particulieres" 404 "$(code "$P/chartercompliance.php?id=$(id terms_A)")"
expect "front/chartercompliance.php : charte inexistante"     404   "$(code "$P/chartercompliance.php?id=999999999")"
# Issue #558 : conditions particulieres par type de materiel.
expect "front/charter.form.php : conditions particulieres de A" 200   "$(code "$P/charter.form.php?id=$(id terms_A)")"
expect "front/charter.form.php : conditions particulieres de B" $DENY "$(code "$P/charter.form.php?id=$(id terms_B)")"
expect "front/charter.form.php : nouvelles conditions pour B" $DENY   "$(code "$P/charter.form.php?specific_terms=1&entities_id=$(id b)")"
expect "front/charterversions.php : historique des conditions de B" $NF "$(code "$P/charterversions.php?charters_id=$(id terms_B)")"
expect "front/mysignatures.php : lecture d'une charte inexistante" 404 "$(code "$P/mysignatures.php?charter=999999999")"
# Ni technicien ni super-admin ne sont beneficiaires : le PDF d'une feuille d'autrui n'est jamais servi.
expect "front/mysignatures.php : PDF de la feuille d'autrui"  404   "$(code "$P/mysignatures.php?pdf=$(id assetsign_B)")"
# Issues #330 et #392 : une seule entrée AssetSign, dans le menu Parc (les autres écrans en sont les onglets).
CENTRAL=$(curl -s -c "$JAR" -b "$JAR" "$BASE/front/central.php")
expect "menu : une seule entrée AssetSign" 1 "$(grep -o '/plugins/assetsign/front/[a-z_.]*\.php' <<< "$CENTRAL" | sort -u | wc -l | tr -d ' ')"
shows  "menu : plus d'entrée Fiches de maintenance" "/plugins/assetsign/front/maintenance.php" non "$CENTRAL"
shows  "menu : plus d'entrée Pilotage du parc" "/plugins/assetsign/front/csr.php" non "$CENTRAL"
# Lien de signature d'un autre compte : page de refus, aucun contenu de la feuille.
shows "front/sign.php : lien de signature d'autrui (contenu)" "PC securite A" non "$(page "$P/sign.php?t=$(id token_A)")"
expect "front/sign.php : PDF via le lien d'autrui"            404   "$(code "$P/sign.php?t=$(id token_A)&action=pdf")"
expect "front/opcache_reset.php : sans jeton de deploiement"  403   "$(code "$P/opcache_reset.php")"
# Issue #282 : page Nouvelle attribution (formulaire sans numero) : recherche du materiel limitee aux
# entites de l'utilisateur, materiel d'une autre entite introuvable.
expect "front/assetsign.form.php : nouvelle attribution"      200   "$(code "$P/assetsign.form.php")"
new_search=$(page "$P/assetsign.form.php?q=securite")
shows "front/assetsign.form.php : recherche, PC de A"         "PC securite A" oui "$new_search"
shows "front/assetsign.form.php : recherche, PC de B"         "PC securite B" "$SEE_B" "$new_search"
expect "front/assetsign.form.php : nouvelle attribution, PC de A" 200 "$(code "$P/assetsign.form.php?itemtype=Computer&items_id=$(id computer_A)")"
expect "front/assetsign.form.php : nouvelle attribution, PC de B" $NF "$(code "$P/assetsign.form.php?itemtype=Computer&items_id=$(id computer_B)")"

# --- Listes et tableaux : objets de A seulement (et la page ne plante pas) ---
for list in front/assetsign.php front/maintenance.php front/movement.php front/wipeattestation.php front/custodycase.php front/departure.php front/campaign.php front/template.php front/kit.php front/accessory.php front/checklistitem.php front/maintenancechecklistitem.php front/csr.php front/charterversions.php front/renewal.php front/integrity.php front/physicalinventory.php front/proofexport.php front/stock.php; do
  body=$(page "$BASE/plugins/assetsign/$list?all=1")
  expect "$list : la liste s'affiche" 200 "$(code "$BASE/plugins/assetsign/$list?all=1")"
  # Ces listes nomment les objets : le super-admin y voit B, le technicien jamais. Les autres ne
  # nomment pas les objets : elles doivent seulement s'afficher sans erreur et sans B.
  case "$list" in
    front/assetsign.php|front/maintenance.php|front/wipeattestation.php|front/custodycase.php|front/departure.php|front/campaign.php|front/charterversions.php|front/template.php|front/kit.php|front/accessory.php|front/checklistitem.php|front/maintenancechecklistitem.php|front/integrity.php|front/physicalinventory.php)
      shows "$list : objets de B" "securite B" "$SEE_B" "$body" ;;
    *)
      shows "$list : aucun objet de B" "securite B" non "$body" ;;
  esac
  # Issue #336 : encadré « À quoi sert cette page ? » sur les pages d'usage (les pages d'intitulés
  # n'en ont pas). Pour un profil sans le droit, la page répond 403 avant tout affichage.
  case "$list" in
    front/assetsign.php|front/maintenance.php|front/movement.php|front/wipeattestation.php|front/custodycase.php|front/departure.php|front/campaign.php|front/csr.php|front/renewal.php|front/integrity.php|front/physicalinventory.php|front/proofexport.php|front/stock.php)
      shows "$list : encadré d'aide" "assetsign-page-help" oui "$body" ;;
  esac
done
# Issue #377 : choix du travail a emporter.
expect "front/mobile.php : la page s'affiche" 200 "$(code "$P/mobile.php")"
shows "front/mobile.php : objets de B" "securite B" "$SEE_B" "$(page "$P/mobile.php")"
shows "front/mysignatures.php : encadré d'aide" "assetsign-help-my-equipment" oui "$(page "$P/mysignatures.php")"
# Onglets de la fiche utilisateur : « Passeport utilisateur » (requete restreinte par entite, visible des
# deux profils sur la fiche du technicien ; un profil hors racine faisait planter la requete SQL) et
# « Dotation ». GLPI 12 n'ouvre cette fiche qu'apres une nouvelle saisie du mot de passe. Session a part :
# partout ailleurs, la matrice reste sans cette saisie, comme une personne qui vient de se connecter.
MAIN_JAR=$JAR; JAR=$(mktemp)
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/" | grep -o 'name="_glpi_csrf_token" value="[^"]*"' | sed 's/.*value="//;s/"//')
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "login_name=$LOGIN" --data-urlencode "login_password=$PASSWORD" \
  --data-urlencode "_glpi_csrf_token=$token" -d noAUTO=1 "$BASE/front/login.php"
user_tab() { # onglet, id de l'utilisateur
  echo "$BASE/ajax/common.tabs.php?_target=%2Ffront%2Fuser.form.php&_itemtype=User&_glpi_tab=GlpiPlugin%5CAssetsign%5C$1%241&id=$2"
}
user_page() { curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c "$JAR" -b "$JAR" "$BASE/front/user.form.php?id=$(id technician)"; }
if [ "$MAJOR" = 12 ]; then
  shows  "onglet passeport : avant la nouvelle saisie du mot de passe" passport_backfill.php non "$(page "$(user_tab PassportEvent "$(id technician)")")"
  expect "fiche utilisateur : GLPI demande le mot de passe"     "302 $BASE/ReAuth/Prompt" "$(user_page)"
  code -H 'Sec-Fetch-Site: same-origin' --data-urlencode "user_input=$PASSWORD" "$BASE/ReAuth/Verify" > /dev/null
fi
expect "fiche utilisateur : ouverte"                            "200 " "$(user_page)"
# Personne de B : contenu vide (GLPI 11) ou refus (GLPI 12), jamais l'onglet.
for tab in PassportEvent EquipmentAllocation; do
  if [ $tab = PassportEvent ]; then who=technician marker=passport_backfill.php; else who=equipier_A marker=data-assetsign-equipment; fi
  expect "onglet $tab d'une personne de A : code HTTP"          200   "$(code -H 'X-Requested-With: XMLHttpRequest' "$(user_tab $tab "$(id $who)")")"
  shows  "onglet $tab d'une personne de A : contenu affiche"    "$marker" oui "$(page "$(user_tab $tab "$(id $who)")")"
  shows  "onglet $tab d'une personne de B"                      "$marker" "$SEE_B" "$(page "$(user_tab $tab "$(id equipier_B)")")"
done
rm -f "$JAR"; JAR=$MAIN_JAR

# Issue #645 : onglets du plugin, avec le droit de lecture de chacun ; ceux d'un élément de B selon l'entité.
post config.php "update=1&entities_id=$(id a)&enable_qr_label=1&enable_passport=1&enable_movements=1&enable_team_space=1&enable_reserved_loans=1&sign_on_assignment=1" >/dev/null
item_tabs A oui
item_tabs B "$SEE_B"

# --- Ecritures sur des objets de B (etat en base verifie par la CI) ---
expect "front/assetsign.form.php : annuler la feuille de B"  $NF_POST "$(post assetsign.form.php "cancel_request=1&id=$(id assetsign_B)")"
# Issue #276 : scan signe sur papier joint a la feuille de B (sans fichier : refuse dans tous les cas).
expect "front/assetsign.form.php : scan papier sur la feuille de B" $NF_POST "$(post assetsign.form.php "attach_paper_scan=1&id=$(id assetsign_B)")"
# Issue #369 : photos de l'etat des lieux (la photo de B n'a pas de fichier : introuvable pour tous ;
# servie par une autre feuille, introuvable aussi).
expect "front/assetsign.form.php : photo de B"                 404   "$(code "$P/assetsign.form.php?id=$(id assetsign_B)&photo=$(id photo_B)")"
expect "front/assetsign.form.php : photo de B via la feuille de A" 404 "$(code "$P/assetsign.form.php?id=$(id assetsign_A)&photo=$(id photo_B)")"
expect "front/assetsign.form.php : supprimer la photo de B"    $NF_POST "$(post assetsign.form.php "delete_condition_photo=$(id photo_B)&id=$(id assetsign_B)")"
expect "front/assetsign.form.php : photos sur la feuille de B" $NF_POST "$(post assetsign.form.php "add_condition_photos=1&id=$(id assetsign_B)")"
expect "front/assign_user_asset.php : attribuer un PC de B"  $NF_POST "$(post assign_user_asset.php "assign=1&itemtype=Computer&items_id=$(id computer_B)&users_id=$(id partant_A)")"
expect "front/maintenance.form.php : maintenance d'un PC de B" $NF_POST "$(post maintenance.form.php "create=1&itemtype=Computer&items_id=$(id computer_B)")"
expect "front/movement.form.php : mouvement d'un PC de B"    $NF_POST "$(post movement.form.php "create=1&itemtype=Computer&items_id=$(id computer_B)&locations_id_to=0")"
expect "front/wipeattestation.form.php : attestation d'un PC de B" $NF_POST "$(post wipeattestation.form.php "create=1&itemtype=Computer&items_id=$(id computer_B)&method=overwrite&media_other=disque")"
expect "front/wipeattestation.form.php : annuler l'attestation de B" $NF_POST "$(post wipeattestation.form.php "cancel_attestation=1&id=$(id wipe_B)&cancel_reason=test")"
if [ "$ROLE" = limited ]; then
  # Appel AJAX : le refus est rendu en JSON ("success":false), pas par un code HTTP.
  marker=$(curl -s -c "$JAR" -b "$JAR" \
    -d "assetsigns_id=$(id assetsign_B)&action=add&view_index=0&x_percent=10&y_percent=10&_glpi_csrf_token=$(csrf)" \
    "$P/damagemarker.php")
  shows "front/damagemarker.php : marqueur sur la feuille de B refuse" '"success":false' oui "$marker"
  # Issue #368 : scan par la camera (appel AJAX) dans l'inventaire de B : refus en JSON.
  scan=$(curl -s -c "$JAR" -b "$JAR" -d "id=$(id physicalinventory_B)&code=securite&_glpi_csrf_token=$(csrf)" "$P/physicalinventoryscan.php")
  shows "front/physicalinventoryscan.php : scan dans l'inventaire de B refuse" '"success":false' oui "$scan"
  # Issue #377 : saisies faites sans reseau, envoyees pour des elements de B, ou au nom d'un autre compte.
  account=$(page "$P/offlinesync.php" | grep -o '"account":[0-9]*' | cut -d: -f2)
  offline() { # kind, id, compte, dernier chiffre de l'identifiant unique
    curl -s -c "$JAR" -b "$JAR" --data-urlencode 'payload={"code":"securite","locations_id":0,"base":"","observations":"securite"}' \
      -d "uuid=00000000-0000-4000-8000-00000000000$4&account=$3&kind=$1&items_id=$2&_glpi_csrf_token=$(csrf)" "$P/offlinesync.php"
  }
  shows "front/offlinesync.php : scan dans l'inventaire de B refuse" '"result":"refused"' oui "$(offline scan "$(id physicalinventory_B)" "$account" 1)"
  shows "front/offlinesync.php : etat des lieux de la feuille de B refuse" '"result":"refused"' oui "$(offline condition "$(id assetsign_B)" "$account" 2)"
  shows "front/offlinesync.php : photo sur la feuille de B refusee" '"result":"refused"' oui "$(offline photo "$(id assetsign_B)" "$account" 3)"
  shows "front/offlinesync.php : saisie d'un autre compte refusee" '"result":"account"' oui "$(offline scan "$(id physicalinventory_A)" 999999 4)"
  taken=$(page "$P/offlinesync.php?prepare=1&campaigns%5B%5D=$(id physicalinventory_A)&campaigns%5B%5D=$(id physicalinventory_B)&sheets%5B%5D=$(id assetsign_B)")
  shows "front/offlinesync.php : inventaire de A emporte" "Inventaire securite A" oui "$taken"
  shows "front/offlinesync.php : rien de B n'est emporte" "securite B" non "$taken"
  # Second lot : controle du retour, fiche a creer, materiel et personnes a emporter, recherche.
  shows "front/offlinesync.php : controle du retour de la feuille de B refuse" '"result":"refused"' oui "$(offline return "$(id assetsign_B)" "$account" 5)"
  create=$(curl -s -c "$JAR" -b "$JAR" --data-urlencode "payload={\"itemtype\":\"Computer\",\"type\":0,\"base\":\"\",\"users_id\":$(id partant_A)}" \
    -d "uuid=00000000-0000-4000-8000-000000000006&account=$account&kind=sheet&items_id=$(id computer_B)&_glpi_csrf_token=$(csrf)" "$P/offlinesync.php")
  shows "front/offlinesync.php : fiche pour un PC de B refusee" '"result":"refused"' oui "$create"
  # PC sans fiche en cours et personnes habilitees dans leur entite : seule l'entite explique le refus.
  taken=$(page "$P/offlinesync.php?prepare=1&items%5B%5D=Computer:$(id plan_pc_A)&items%5B%5D=Computer:$(id plan_pc_B)&people%5B%5D=$(id equipier_A)&people%5B%5D=$(id equipier_B)")
  shows "front/offlinesync.php : PC de A emporte" "\"itemtype\":\"Computer\",\"id\":$(id plan_pc_A)," oui "$taken"
  shows "front/offlinesync.php : PC de B non emporte" "\"itemtype\":\"Computer\",\"id\":$(id plan_pc_B)," non "$taken"
  shows "front/offlinesync.php : personne de A emportee" "{\"id\":$(id equipier_A),\"name\"" oui "$taken"
  shows "front/offlinesync.php : personne de B non emportee" "{\"id\":$(id equipier_B),\"name\"" non "$taken"
  shows "front/offlinesync.php : recherche sans materiel de B" "Computer:$(id plan_pc_B)\"" non "$(page "$P/offlinesync.php?search=securite")"
fi
expect "front/ticket_handover.php : ticket de B"             $NF_POST "$(post ticket_handover.php "handover=1&tickets_id=$(id ticket_B)&available_item=Computer:$(id computer_B)&users_id=$(id partant_B)")"
expect "front/preview.php : apercu avec la configuration de B" $DENY "$(post preview.php "entities_id=$(id b)&type=0")"
expect "front/config.php : modifier la configuration de B"   $DENY_W "$(post config.php "update=1&entities_id=$(id b)&link_validity_days=1")"
# Issue #279 : export et import de la configuration de B (page, telechargement, simulation).
expect "front/configtransfer.php : page pour l'entite B"        $DENY   "$(code "$P/configtransfer.php?entities_id=$(id b)")"
expect "front/configtransfer.php : exporter la configuration de B" $DENY "$(post configtransfer.php "export=1&entities_id=$(id b)&with_templates=1&with_logo=1")"
expect "front/configtransfer.php : simuler un import dans B"    $DENY_W "$(post configtransfer.php "preview=1&entities_id=$(id b)")"
# Jeton de simulation inconnu : rien n'est applique, retour au formulaire.
expect "front/configtransfer.php : appliquer avec un jeton forge" 302  "$(post configtransfer.php "apply=1&import_token=$(printf 'a%.0s' $(seq 32))")"
# Issue #375 : reglages du scellement de B. PDF d'essai : sans certificat dans B, le super-admin est
# renvoye a la page avec un message (302).
expect "front/sealsettings.php : reglages de B"               $DENY   "$(code "$P/sealsettings.php?entities_id=$(id b)")"
expect "front/sealsettings.php : modifier les reglages de B"  $DENY_W "$(post sealsettings.php "update=1&entities_id=$(id b)&is_active=0")"
expect "front/sealsettings.php : PDF d'essai de B"            $DENY_W "$(code "$P/sealsettings.php?test=1&entities_id=$(id b)")"
expect "front/sealsettings.php : effacer les reglages de B"   $DENY_W "$(post sealsettings.php "reset=1&entities_id=$(id b)")"
# Issue #509 : budgets par service de B.
expect "front/budgetsettings.php : reglages de B"             $DENY   "$(code "$P/budgetsettings.php?entities_id=$(id b)")"
expect "front/budgetsettings.php : modifier les reglages de B" $DENY_W "$(post budgetsettings.php "update=1&entities_id=$(id b)&is_active=1&service_source=group")"
expect "front/budgetsettings.php : ajouter un service dans B" $DENY_W "$(post budgetsettings.php "add_mapping=1&entities_id=$(id b)&service_id=1&budgets_id=1")"
expect "front/budgetsettings.php : retirer un service de B"   $DENY_W "$(post budgetsettings.php "delete_mapping=1&entities_id=$(id b)")"
expect "front/budgetsettings.php : effacer les reglages de B" $DENY_W "$(post budgetsettings.php "reset=1&entities_id=$(id b)")"
expect "front/campaign.form.php : lancer une campagne en B"  $DENY_POST "$(post campaign.form.php "launch=1&name=securite&entities_id=$(id b)&date_deadline=2099-01-01")"
# Issue #555 : une archive n'est servie qu'à son demandeur (ici inexistante).
expect "front/proofexport.php : archive inconnue"             404   "$(post proofexport.php "download=999999")"
# Issue #517 : modifier une charte de B, en créer une dans B, la signer sans être concerné.
expect "front/charter.form.php : modifier la charte de B"    $DENY_POST "$(post charter.form.php "update=1&id=$(id charter_B)&name=securite")"
expect "front/charter.form.php : créer une charte dans B"    $DENY_POST "$(post charter.form.php "add=1&entities_id=$(id b)&name=securite&content_source=0&content=securite")"
# Issue #558 : modifier, supprimer ou creer des conditions particulieres de B ; identifiant 0 refuse.
expect "front/chartercompliance.php : preparer pour la charte de B" $DENY_POST "$(post chartercompliance.php "id=$(id charter_B)&prepare=all")"
expect "front/chartercompliance.php : lancer pour la charte de B" $DENY_POST "$(post chartercompliance.php "id=$(id charter_B)&launch=1&users_ids=$(id technician)")"
expect "front/charter.form.php : modifier les conditions de B"  $DENY_POST "$(post charter.form.php "update=1&id=$(id terms_B)&name=securite")"
expect "front/charter.form.php : supprimer les conditions de B" $DENY_POST "$(post charter.form.php "purge=1&id=$(id terms_B)")"
expect "front/charter.form.php : creer des conditions dans B"   $DENY_POST "$(post charter.form.php "add=1&entities_id=$(id b)&name=securite&target=Monitor%7C0&content=securite")"
expect "front/charter.form.php : modifier l'identifiant 0"      404 "$(post charter.form.php "update=1&id=0&entities_id=$(id b)&name=securite")"
expect "front/charter.form.php : supprimer l'identifiant 0"     404 "$(post charter.form.php "purge=1&id=0")"
# Issue #224 : re-signature de la charte de B.
expect "front/campaign.form.php : re-signature de la charte de B" $DENY_POST "$(post campaign.form.php "launch_resign=1&entities_id=$(id b)")"
# Issue #368 : scan (saisie manuelle) et cloture d'un inventaire de B.
expect "front/physicalinventory.form.php : scan dans l'inventaire de B" $DENY_POST "$(post physicalinventory.form.php "scan=1&id=$(id physicalinventory_B)&code=securite")"
expect "front/physicalinventory.form.php : cloturer l'inventaire de B" $DENY_POST "$(post physicalinventory.form.php "close=1&id=$(id physicalinventory_B)")"
# Issue #709 : renommer et supprimer l'inventaire de B.
expect "front/physicalinventory.form.php : renommer l'inventaire de B" $DENY_POST "$(post physicalinventory.form.php "rename=1&id=$(id physicalinventory_B)&name=securite")"
expect "front/physicalinventory.form.php : supprimer l'inventaire de B" $DENY_POST "$(post physicalinventory.form.php "purge=1&id=$(id physicalinventory_B)")"
# Issue #570 : supprimer une ligne du rapport de B, directement puis en passant par la campagne de A ;
# declarer un scan de A dans un lieu de B (etat en base verifie par la CI : rien ne change).
expect "front/physicalinventory.form.php : supprimer une ligne de l'inventaire de B" $DENY_POST "$(post physicalinventory.form.php "delete_scan=$(id physicalinventoryscan_B)&id=$(id physicalinventory_B)")"
expect "front/physicalinventory.form.php : supprimer une ligne de B depuis l'inventaire de A" 302 "$(post physicalinventory.form.php "delete_scan=$(id physicalinventoryscan_B)&id=$(id physicalinventory_A)")"
expect "front/physicalinventory.form.php : scan de A dans un lieu de B" 302 "$(post physicalinventory.form.php "scan=1&id=$(id physicalinventory_A)&code=securite-lieu-b&locations_id=$(id location_B)")"
expect "front/departure.form.php : depart d'une personne de B" $DENY_POST "$(post departure.form.php "prepare=1&users_id=$(id partant_B)")"
# Issue #221 : preparer l'arrivee d'une personne de B (ticket cree dans son entite).
expect "front/arrival.form.php : arrivee d'une personne de B" $DENY_POST "$(post arrival.form.php "prepare=1&users_id=$(id partant_B)")"
# Issue #326 : chaine de possession d'un materiel saisi (ajoutee apres les autres controles pour ne
# pas decaler les lignes citees dans .glpi-security-exceptions).
expect "front/custodycase.form.php : saisie de A"             200   "$(code "$P/custodycase.form.php?id=$(id custody_A)")"
expect "front/custodycase.form.php : saisie de B"             $NF   "$(code "$P/custodycase.form.php?id=$(id custody_B)")"
# Issue #326 : saisie d'un PC de B, transfert et cloture d'une saisie de B.
expect "front/custodycase.form.php : saisie d'un PC de B"     $NF_POST "$(post custodycase.form.php "open=1&item=Computer:$(id computer_B)&reason=securite")"
expect "front/custodycase.form.php : transfert de la saisie de B" $NF_POST "$(post custodycase.form.php "transfer=1&id=$(id custody_B)&name_to=securite")"
expect "front/custodycase.form.php : cloture de la saisie de B" $NF_POST "$(post custodycase.form.php "close=1&id=$(id custody_B)&closure=returned&name_to=securite")"
if [ "$ROLE" = limited ]; then
  # Ces trois controleurs repondent toujours par une redirection : le refus se voit en base.
  post residualvalue.form.php "itemtype=Computer&items_id=$(id computer_B)&manual_value=1" > /dev/null
  post environmentaldata.form.php "itemtype=Computer&items_id=$(id computer_B)&carbon_footprint_manufacturing=1" > /dev/null
  post passport_backfill.php "itemtype=Computer&items_id=$(id computer_B)" > /dev/null
  # Issue #282 : actions de la page Nouvelle attribution (ouverture directe de la fiche creee).
  expect "front/assign_user_asset.php : restitution d'un PC de B (nouvelle attribution)" 404 "$(post assign_user_asset.php "assign=1&open_sheet=1&itemtype=Computer&items_id=$(id computer_B)&users_id=0")"
  post assetsign.form.php "create_manual=1&open_sheet=1&type=3&itemtype=Computer&items_id=$(id computer_B)&users_id=$(id partant_A)" > /dev/null
  echo "    front/assetsign.form.php (create_manual sur un PC de B) : verifie en base par la CI"
  # Issue #370 : passation d'un PC de B (deux fiches, attribution apres signature).
  post assetsign.form.php "create_transfer=1&itemtype=Computer&items_id=$(id computer_B)&users_id=$(id partant_A)" > /dev/null
  echo "    front/assetsign.form.php (create_transfer sur un PC de B) : verifie en base par la CI"
  echo "    front/residualvalue.form.php, front/environmentaldata.form.php, front/passport_backfill.php : verifies en base par la CI"
  # Issue #494 : document signé d'une personne de l'entité B, hors des entités du technicien
  # (ajouté après les autres contrôles pour ne pas décaler les lignes citées dans
  # .glpi-security-exceptions).
  expect "front/mysignatures.php : feuille signée de B"         404   "$(code "$P/mysignatures.php?doc=sheet&id=$(id assetsign_B)")"
  expect "front/mysignatures.php : attestation de B"            404   "$(code "$P/mysignatures.php?doc=attestation&id=$(id attestation_B)")"
  expect "front/mysignatures.php : départ de B"                 404   "$(code "$P/mysignatures.php?doc=departure&id=$(id departure_B)")"
  expect "front/mysignatures.php : nature de document forgée"   404   "$(code "$P/mysignatures.php?doc=..%2Fsheet&id=$(id assetsign_A)")"
fi

# Issue #456 : regler l'entite des tickets de signalement de A sur B. Redirection dans les deux cas ;
# pour le technicien limite, la CI verifie en base que la valeur de A n'a pas change (snapshot).
expect "front/config.php : tickets de signalement de A vers B" 302 "$(post config.php "update=1&entities_id=$(id a)&enable_qr_label=1&enable_passport=1&report_ticket_entity=$(id b)")"

# Issue #380 : passation groupee (page reservee au droit de modification AssetSign). Ajoutee a la
# fin pour ne pas decaler les lignes citees dans .glpi-security-exceptions.
expect "front/bulktransfer.php : la page s'affiche"            200   "$(code "$P/bulktransfer.php")"
bulk_url="$P/bulktransfer.php?from=$(id partant_B)&to=$(id partant_A)"
expect "front/bulktransfer.php : apercu du materiel d'une personne de B" 200 "$(code "$bulk_url")"
shows  "front/bulktransfer.php : PC de B jamais propose" "value=\"Computer:$(id computer_B)\"" non "$(page "$bulk_url")"
# Envoi forgé : refuse par GLPI avant le plugin, pour tous les profils.
expect "front/bulktransfer.php : envoi forgé"         403   "$(forged bulktransfer.php "create_bulk_transfer=1&from=$(id partant_B)&to=$(id partant_A)&items[]=Computer:$(id computer_B)")"
# PC de B (autre entite, autre detenteur) : refuse, retour a l'apercu ; aucune fiche creee pour le
# PC de B (verifie en base par la CI, instantane setup.php snapshot).
expect "front/bulktransfer.php : passation groupee d'un PC de B" 302 "$(post bulktransfer.php "create_bulk_transfer=1&from=$(id partant_B)&to=$(id partant_A)&items[]=Computer:$(id computer_B)")"
# PC de A dont la personne choisie n'est pas detentrice : refuse de la meme facon.
expect "front/bulktransfer.php : PC d'un autre detenteur"       302   "$(post bulktransfer.php "create_bulk_transfer=1&from=$(id partant_A)&to=$(id technician)&items[]=Computer:$(id computer_A)")"

# Issue #522 : personne habilitee dans A dont l'entite par defaut est la racine. Le technicien de A
# (droits du plugin, lecture des utilisateurs, aucun droit de configuration GLPI) prepare son
# arrivee et son depart : redirection vers le ticket ou le dossier, plus de 403. Ajoute a la fin
# pour ne pas decaler les lignes citees dans .glpi-security-exceptions.
expect "front/arrival.form.php : arrivee d'une personne de A (entite par defaut racine)" 302 "$(post arrival.form.php "prepare=1&users_id=$(id racine_A)")"
expect "front/departure.form.php : depart d'une personne de A (entite par defaut racine)" 302 "$(post departure.form.php "prepare=1&users_id=$(id racine_A)")"

# Issue #507 : matériel à récupérer (personne au compte désactivé qui détient encore un PC). Ajouté à
# la fin pour ne pas décaler les lignes citées dans .glpi-security-exceptions.
recovery=$(page "$P/departure.php")
expect "front/recovery.php : ancienne adresse, redirection"               302   "$(code "$P/recovery.php")"
shows  "front/departure.php : PC de A à récupérer"              "PC a recuperer securite A" oui "$recovery"
shows  "front/departure.php : PC de B à récupérer"              "PC a recuperer securite B" "$SEE_B" "$recovery"
shows  "front/departure.php : encadré d'aide"                   "assetsign-page-help" oui "$recovery"
shows  "front/departure.php : bouton Préparer le départ (A)"     "name=\"users_id\" value=\"$(id inactif_A)\"" oui "$recovery"
shows  "front/departure.php : bouton Préparer le départ (B)"     "name=\"users_id\" value=\"$(id inactif_B)\"" "$SEE_B" "$recovery"
shows  "front/departure.php : lien vers la personne (A)"         "user.form.php?id=$(id inactif_A)\"" oui "$recovery"
shows  "front/departure.php : lien vers la personne (B)"         "user.form.php?id=$(id inactif_B)\"" "$SEE_B" "$recovery"
expect "front/departure.php : paramètres forgés"               200   "$(code "$P/departure.php?days=-1%27&start=-5&view%5B%5D=badges")"
# Le bouton envoie au déclencheur manuel : forgé, il est refusé par GLPI pour tous les profils ;
# personne de B : refusé au technicien de A (aucun dossier créé, vérifié en base par la CI).
expect "front/departure.form.php : préparer le départ, envoi forgé" 403 "$(forged departure.form.php "prepare=1&users_id=$(id inactif_A)")"
expect "front/departure.form.php : départ d'une personne de B à récupérer" $DENY_POST "$(post departure.form.php "prepare=1&users_id=$(id inactif_B)")"

# Issue #507 : délai d'alerte du Matériel à récupérer (réglage par entité). Celui de B, modifié par le
# technicien de A : refusé (instantané config_B vérifié par la CI) ; envoi forgé : 403 pour tous.
expect "front/config.php : délai d'alerte de B"                $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=5")"
expect "front/config.php : délai d'alerte, envoi forgé"     403   "$(forged config.php "update=1&entities_id=$(id a)&recovery_end_date_days=5")"

# Issue #506 : signature du technicien de la fiche. Envoi forgé : refusée par GLPI pour tous les
# profils. Fiche de B (dont le technicien est pourtant le technicien de A) : introuvable pour le
# technicien de A ; refusée au super-admin, qui n'est pas le technicien de la fiche (aucune
# signature enregistrée, vérifié en base par la CI).
expect "front/assetsign.form.php : signature du technicien, envoi forgé" 403 "$(forged assetsign.form.php "technician_sign=1&id=$(id techsign_A)&technician_signature=x")"
expect "front/assetsign.form.php : signature du technicien sur la feuille de B" $NF_POST "$(post assetsign.form.php "technician_sign=1&id=$(id techsign_B)&technician_signature=x")"
techsign_page=$(page "$P/assetsign.form.php?id=$(id techsign_A)")
if [ "$ROLE" = limited ]; then TECH_PAD=oui; else TECH_PAD=non; fi
shows  "front/assetsign.form.php : pavé de signature réservé au technicien de la fiche" 'id="technician-signature-pad"' "$TECH_PAD" "$techsign_page"

# Technicien indisponible (#506) : réattribuer ou annuler une fiche qui attend le technicien. Envoi
# forgé : 403 pour tous. Fiche de B : introuvable pour le technicien de A (technicien et statut
# inchangés, vérifiés en base par la CI) ; le super-admin peut, lui, la débloquer.
expect "front/assetsign.form.php : réattribution du technicien, envoi forgé" 403 "$(forged assetsign.form.php "technician_reassign=1&id=$(id techsign_A)&users_id_tech=$(id techsign_A)")"
expect "front/assetsign.form.php : annulation (technicien indisponible), envoi forgé" 403 "$(forged assetsign.form.php "technician_cancel=1&id=$(id techsign_A)")"
expect "front/assetsign.form.php : réattribution du technicien de la fiche de B" $NF_POST "$(post assetsign.form.php "technician_reassign=1&id=$(id techsign_B)&users_id_tech=0")"
expect "front/assetsign.form.php : annulation de la fiche de B (technicien indisponible)" $NF_POST "$(post assetsign.form.php "technician_cancel=1&id=$(id techsign_B)")"

# Issue #536 : compte rendu d'intervention sur un ticket de B : introuvable pour le technicien de A
# (rien n'est créé, instantané vérifié par la CI) ; le super-admin est renvoyé au ticket (signataire
# hors demandeurs). Envoi forgé : 403 pour tous.
expect "front/intervention.form.php : compte rendu d'un ticket de B" $NF_POST "$(post intervention.form.php "create=1&tickets_id=$(id ticket_B)&users_id=$(id partant_B)")"
expect "front/intervention.form.php : envoi forgé"        403   "$(forged intervention.form.php "create=1&tickets_id=$(id ticket_A)&users_id=$(id partant_A)")"

# Issue #538 : remplacement d'un matériel par un autre (page réservée au droit de modification
# AssetSign). Ajouté à la fin pour ne pas décaler les lignes citées dans .glpi-security-exceptions.
replacement_a=$(page "$P/replacement.php?itemtype=Computer&items_id=$(id computer_A)")
expect "front/replacement.php : PC de A"                       200   "$(code "$P/replacement.php?itemtype=Computer&items_id=$(id computer_A)")"
shows  "front/replacement.php : encadré d'aide"                "assetsign-page-help" oui "$replacement_a"
shows  "front/replacement.php : PC de B jamais proposé"        "new_items_id=$(id computer_B)" non "$replacement_a"
expect "front/replacement.php : PC de B"                       $NF   "$(code "$P/replacement.php?itemtype=Computer&items_id=$(id computer_B)")"
expect "front/replacement.php : type forgé"                    404   "$(code "$P/replacement.php?itemtype=User&items_id=$(id computer_A)")"
expect "front/replacement.php : envoi forgé"         403   "$(forged replacement.php "create_replacement=1&itemtype=Computer&items_id=$(id computer_B)&new_itemtype=Computer&new_items_id=$(id computer_A)")"
# Remplacement du PC de B : introuvable pour le technicien limité, aucune fiche créée (vérifié en
# base par la CI, instantané setup.php snapshot). Pour le super-admin, refus avec message (le PC de
# B a déjà une fiche en attente de signature), retour à la page.
expect "front/replacement.php : remplacement du PC de B"       $NF_POST "$(post replacement.php "create_replacement=1&itemtype=Computer&items_id=$(id computer_B)&new_itemtype=Computer&new_items_id=$(id computer_A)")"

# Issue #374 : calendrier des échéances (mois en cours, lecture seule) : prêt, campagne, départ et
# garantie de chaque entité. Le technicien de A ne voit jamais B, même en forçant le filtre
# d'entité sur B (filtre ignoré hors de ses entités : il retrouve les siennes) ; le super-admin voit
# les deux, et le filtre sur B ne lui montre que B. Ajouté à la fin pour ne pas décaler les lignes
# citées dans .glpi-security-exceptions.
deadline=$(page "$P/deadline.php")
expect "front/deadline.php : le calendrier s'affiche"           200   "$(code "$P/deadline.php")"
shows  "front/deadline.php : encadré d'aide"                    "assetsign-page-help" oui "$deadline"
shows  "front/deadline.php : prêt de A"                         "PC pret echeance securite A" oui "$deadline"
shows  "front/deadline.php : prêt de B"                         "PC pret echeance securite B" "$SEE_B" "$deadline"
shows  "front/deadline.php : campagne de A"                     "Campagne securite A" oui "$deadline"
shows  "front/deadline.php : campagne de B"                     "Campagne securite B" "$SEE_B" "$deadline"
shows  "front/deadline.php : départ de A"                       "departure.form.php?id=$(id deadline_departure_A)\"" oui "$deadline"
shows  "front/deadline.php : départ de B"                       "departure.form.php?id=$(id deadline_departure_B)\"" "$SEE_B" "$deadline"
shows  "front/deadline.php : garantie de A"                     "PC garantie securite A" oui "$deadline"
shows  "front/deadline.php : garantie de B"                     "PC garantie securite B" "$SEE_B" "$deadline"
forced=$(page "$P/deadline.php?entities_id=$(id b)")
if [ "$ROLE" = limited ]; then FORCED_A=oui; else FORCED_A=non; fi
shows  "front/deadline.php : filtre forcé sur B, prêt de B"     "PC pret echeance securite B" "$SEE_B" "$forced"
shows  "front/deadline.php : filtre forcé sur B, prêt de A"     "PC pret echeance securite A" "$FORCED_A" "$forced"
expect "front/deadline.php : paramètres forgés"                 200   "$(code "$P/deadline.php?month=2026-13%27&entities_id=abc&users_id_tech=-1&kinds%5B%5D=x%27&kinds=y")"
# Page en lecture seule : un envoi POST forgé est refusé par GLPI pour tous les profils.
expect "front/deadline.php : même envoi depuis GLPI"             200   "$(post deadline.php "month=2026-01")"
expect "front/deadline.php : envoi forgé"             403   "$(forged deadline.php "month=2026-01")"

# Issue #512 : assistant de configuration. Mêmes droits que la page de configuration : l'entité de B
# est refusée au technicien de A ; « Terminer » forgé est refusé par GLPI pour tous.
expect "front/setup.php : assistant sur l'entité de B"         $DENY "$(code "$P/setup.php?entities_id=$(id b)")"
expect "front/setup.php : « Terminer », envoi forgé"        403   "$(forged setup.php "action=finish&entities_id=$(id a)")"

# Issue #554 : quantités par type de matériel (page, liste d'un nombre, CSV, stock bas) : le technicien
# de A ne voit ni type, ni matériel, ni seuil de B, même en forçant l'entité ou le type dans l'adresse.
# Ajouté à la fin pour ne pas décaler les lignes citées dans .glpi-security-exceptions.
stock=$(page "$P/stock.php?itemtype=Computer")
shows  "front/stock.php : type de A"                            "Type quantites stock A" oui "$stock"
shows  "front/stock.php : type de B"                            "Type quantites stock B" "$SEE_B" "$stock"
shows  "front/stock.php : stock bas de A"                       "name=\"stockthresholds_id\" value=\"$(id stockthreshold_A)\"" oui "$stock"
shows  "front/stock.php : stock bas de B"                       "name=\"stockthresholds_id\" value=\"$(id stockthreshold_B)\"" "$SEE_B" "$stock"
shows  "front/stock.php : export CSV, type de B"                "Type quantites stock B" "$SEE_B" "$(page "$P/stock.php?itemtype=Computer&export=csv")"
expect "front/stock.php : export CSV des accessoires"           200   "$(code "$P/stock.php?export=accessories")"
shows  "front/stock.php : liste du type de A"                   "PC quantites stock A" oui "$(page "$P/stock.php?list=stock&itemtype=Computer&types_id=$(id stock_type_A)")"
shows  "front/stock.php : liste du type de B"                   "PC quantites stock B" "$SEE_B" "$(page "$P/stock.php?list=stock&itemtype=Computer&types_id=$(id stock_type_B)")"
shows  "front/stock.php : liste forcée sur l'entité B"          "PC quantites stock B" "$SEE_B" "$(page "$P/stock.php?list=stock&itemtype=Computer&by=entity&group_id=$(id b)&types_id=$(id stock_type_B)")"
expect "front/stock.php : type de matériel forgé"               404   "$(code "$P/stock.php?list=stock&itemtype=User")"
expect "front/stock.php : colonne forgée"                       404   "$(code "$P/stock.php?list=x%27&itemtype=Computer")"
# Le bouton « Préparer un ticket » ouvre le formulaire de GLPI prérempli : aucun ticket n'est créé
# (tickets de B : instantané vérifié par la CI).
expect "front/stockrestock.form.php : stock bas de A"           302   "$(post stockrestock.form.php "stockthresholds_id=$(id stockthreshold_A)")"
expect "front/stockrestock.form.php : stock bas de B"           $NF_POST "$(post stockrestock.form.php "stockthresholds_id=$(id stockthreshold_B)")"
expect "front/stockrestock.form.php : envoi forgé"          403   "$(forged stockrestock.form.php "stockthresholds_id=$(id stockthreshold_A)")"
expect "front/config.php : seuils de stock bas de B"            $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=30&stock_thresholds_sent=1")"

# Issue #573 : campagnes d'attestation : responsable et suppression (droit dedie, refuse au technicien
# meme dans son entite). Le technicien est nomme responsable des campagnes de A et de B, mais n'est
# habilite que sur A : celle de B reste introuvable en libre-service.
expect "front/campaign.form.php : responsable d'une campagne de B" $DENY_POST "$(post campaign.form.php "set_manager=1&id=$(id campaign_B)&users_id_manager=$(id technician)")"
if [ "$ROLE" = limited ]; then
  expect "front/campaign.form.php : supprimer une campagne de B"  403 "$(post campaign.form.php "purge=1&confirm_answers=1&id=$(id campaign_B)")"
  expect "front/campaign.form.php : supprimer une campagne de A sans le droit" 403 "$(post campaign.form.php "purge=1&confirm_answers=1&id=$(id campaign_A)")"
  shows  "front/campaign.form.php : suppression non proposee"      "assetsign-campaign-delete" non "$(page "$P/campaign.form.php?id=$(id campaign_A)")"
  expect "front/mysignatures.php : campagne de A dont on est responsable" 200 "$(code "$P/mysignatures.php?campaign=$(id campaign_A)")"
  # Date limite non passee et reponse en attente : cloture refusee (statut verifie en base par la CI).
  expect "front/mysignatures.php : cloture anticipee par le responsable" 302 "$(post mysignatures.php "close_campaign=$(id campaign_A)")"
else
  shows  "front/campaign.form.php : suppression proposee"          "assetsign-campaign-delete" oui "$(page "$P/campaign.form.php?id=$(id campaign_A)")"
  expect "front/mysignatures.php : campagne dont on n'est pas responsable" 404 "$(code "$P/mysignatures.php?campaign=$(id campaign_A)")"
fi
expect "front/mysignatures.php : campagne de B"                  404 "$(code "$P/mysignatures.php?campaign=$(id campaign_B)")"
expect "front/mysignatures.php : cloturer la campagne de B"       404 "$(post mysignatures.php "close_campaign=$(id campaign_B)")"
# Issue #587 : personnes d'une campagne ouverte. Rien ne change en B (instantane verifie par la CI) : le
# technicien de A est refuse ; pour le super-admin, justificatif absent ou apercu perime.
expect "front/campaign.form.php : ignorer une personne de B"      $DENY_POST "$(post campaign.form.php "people_action=ignore&reason=&id=$(id campaign_B)&attestations_id=$(id attestation_B)")"
expect "front/campaign.form.php : ajouter une personne en B"      $DENY_POST "$(post campaign.form.php "people_action=add&reason=&id=$(id campaign_B)&users_id_person=$(id technician)")"
expect "front/campaign.form.php : synchroniser une campagne de B" $DENY_POST "$(post campaign.form.php "people_action=sync&fingerprint=x&id=$(id campaign_B)")"
expect "front/campaign.form.php : personne de B par la campagne de A" 302 "$(post campaign.form.php "people_action=ignore&reason=test&id=$(id campaign_A)&attestations_id=$(id attestation_B)")"
expect "front/campaign.form.php : ignorer, envoi forgé"        403 "$(forged campaign.form.php "people_action=ignore&reason=test&id=$(id campaign_A)&attestations_id=$(id attestation_A)")"
expect "front/mysignatures.php : ignorer une personne de B"       404 "$(post mysignatures.php "people_action=ignore&reason=test&campaign=$(id campaign_B)&attestations_id=$(id attestation_B)")"
shows  "front/campaign.form.php : modifier la liste de A"         "assetsign-campaign-people" oui "$(page "$P/campaign.form.php?id=$(id campaign_A)")"
if [ "$ROLE" = limited ]; then
  shows "front/mysignatures.php : apercu de la synchronisation de A" 'name="fingerprint"' oui "$(page "$P/mysignatures.php?campaign=$(id campaign_A)&sync=1")"
fi

# Issues #626, #628, #633 : nom, matériel et envois d'une campagne. Rien ne change en B (instantané vérifié par
# la CI) : le technicien de A est refusé ; pour le super-admin, nom vide ou aperçu périmé.
expect "front/campaign.form.php : renommer une campagne de B"     $DENY_POST "$(post campaign.form.php "rename=1&name=&id=$(id campaign_B)")"
expect "front/campaign.form.php : renommer, envoi forgé"       403 "$(forged campaign.form.php "rename=1&name=test&id=$(id campaign_A)")"
expect "front/campaign.form.php : matériel d'une campagne de B"   $DENY_POST "$(post campaign.form.php "people_action=sync_items&fingerprint=x&id=$(id campaign_B)")"
expect "front/campaign.form.php : aperçu du matériel en B"        $DENY "$(code "$P/campaign.form.php?id=$(id campaign_B)&sync_items=1")"
shows  "front/campaign.form.php : aperçu du matériel en A"        "assetsign-campaign-sync" oui "$(page "$P/campaign.form.php?id=$(id campaign_A)&sync_items=1")"
expect "front/campaign.form.php : réessayer les envois de B"      $DENY_POST "$(post campaign.form.php "queue_retry=1&id=$(id campaign_B)")"
expect "front/mysignatures.php : matériel d'une campagne de B"    404 "$(post mysignatures.php "people_action=sync_items&fingerprint=x&campaign=$(id campaign_B)")"
expect "front/mysignatures.php : aperçu du matériel en B"         404 "$(code "$P/mysignatures.php?campaign=$(id campaign_B)&sync_items=1")"
if [ "$ROLE" = limited ]; then
  expect "front/campaign.form.php : avancer les envois de B"      403 "$(post campaign.form.php "queue_step=1&id=$(id campaign_B)")"
fi

# Issue #670 : confirmation du bureau. Le plan n'est servi qu'à la personne, dans sa propre demande (ni au
# gestionnaire, ni au super-admin) ; la correction demande la gestion de la campagne et du compte.
OFFICE_A=$(id attestation_office_A) OFFICE_B=$(id attestation_office_B) MINE=$(id attestation_office_mine)
expect "front/campaign.form.php : bureaux de A"                    200 "$(code "$P/campaign.form.php?id=$(id campaign_office_A)")"
expect "front/campaign.form.php : bureaux de B"                    $DENY "$(code "$P/campaign.form.php?id=$(id campaign_office_B)")"
expect "front/campaign.form.php : export des bureaux de B"         $DENY "$(code "$P/campaign.form.php?id=$(id campaign_office_B)&export=csv")"
expect "front/attestation.form.php : bureau d'une personne de A"   200 "$(code "$P/attestation.form.php?id=$OFFICE_A")"
expect "front/attestation.form.php : bureau d'une personne de B"   $DENY "$(code "$P/attestation.form.php?id=$OFFICE_B")"
expect "front/attestation.form.php : plan d'une autre personne"    404 "$(code "$P/attestation.form.php?id=$OFFICE_A&plan=1")"
expect "front/attestation.form.php : plan, campagne de matériel"   404 "$(code "$P/attestation.form.php?id=$(id attestation_A)&plan=1")"
expect "front/attestation.form.php : plan d'une personne de B"     $NF_OFFICE "$(code "$P/attestation.form.php?id=$OFFICE_B&plan=1")"
expect "front/campaign.form.php : correction, envoi forgé"         403 "$(forged campaign.form.php "apply_office=$OFFICE_A&id=$(id campaign_office_A)")"
expect "front/campaign.form.php : correction de B par la campagne de A" 404 "$(post campaign.form.php "apply_office=$OFFICE_B&id=$(id campaign_office_A)")"
if [ "$ROLE" = limited ]; then
  expect "front/campaign.form.php : correction d'une personne de B" 403 "$(post campaign.form.php "apply_office=$OFFICE_B&id=$(id campaign_office_B)")"
  expect "front/mysignatures.php : campagne de bureaux d'un autre responsable" 404 "$(code "$P/mysignatures.php?campaign=$(id campaign_office_A)")"
  expect "front/attestation.form.php : plan de son propre bureau"  200 "$(code "$P/attestation.form.php?id=$MINE&plan=1")"
  shows  "front/attestation.form.php : aucun autre bureau sur le plan" "Bureau du plan B" non "$(page "$P/attestation.form.php?id=$MINE")"
  expect "front/attestation.form.php : réponse, envoi forgé"       403 "$(forged attestation.form.php "confirm_office=1&id=$MINE&location_seen=$(id plan_office_A)")"
  post attestation.form.php "confirm_office=1&id=$MINE&location_seen=$(id plan_office_B)" > /dev/null
  shows  "front/attestation.form.php : autre lieu que celui affiché refusé" 'name="confirm_office"' oui "$(page "$P/attestation.form.php?id=$MINE")"
  post attestation.form.php "report_office=1&id=$MINE&location_seen=$(id plan_office_A)&locations_id_proposed=$(id plan_place_B)" > /dev/null
  shows  "front/attestation.form.php : lieu de B proposé, refusé"  'name="confirm_office"' oui "$(page "$P/attestation.form.php?id=$MINE")"
  post attestation.form.php "confirm_office=1&id=$OFFICE_A&location_seen=$(id plan_place_A)" > /dev/null
  shows  "front/campaign.form.php : réponse d'une autre personne inchangée" "Reponse securite A" oui "$(page "$P/campaign.form.php?id=$(id campaign_office_A)")"
  expect "front/attestation.form.php : confirmer son bureau"       302 "$(post attestation.form.php "confirm_office=1&id=$MINE&location_seen=$(id plan_office_A)")"
  shows  "front/attestation.form.php : bureau confirmé"            'name="confirm_office"' non "$(page "$P/attestation.form.php?id=$MINE")"
fi

# Issue #636 : groupe d'une autre entité choisi pour une campagne de A : rien n'est lancé.
for list in groups excluded_groups; do
  expect "front/campaign.form.php : $list de B dans A"            302 "$(post campaign.form.php "launch=1&name=Campagne+forgee&entities_id=$(id a)&date_deadline=2099-01-01&$list%5B%5D=$(id group_B)")"
done
shows  "front/campaign.php : aucune campagne avec un groupe de B" "Campagne forgee" non "$(page "$P/campaign.php")"

# Issue #569 : « Mon équipe ». Ni le technicien ni le super-admin ne sont responsables de l'équipier de A :
# leurs droits sur le plugin n'ouvrent rien ici. Puis un responsable en libre-service : son équipe de A,
# mais ni une personne d'un autre responsable, ni une personne de B dont il est pourtant le responsable
# (entité qu'il ne voit pas), en changeant l'identifiant de la personne ou du document.
expect "front/myteam.php : page « Mon équipe »"                 200   "$(code "$P/myteam.php")"
expect "front/myteam.php : personne de l'équipe d'un autre"     404   "$(code "$P/myteam.php?user=$(id equipier_A)")"
expect "front/myteam.php : son document signé"                  404   "$(code "$P/myteam.php?user=$(id equipier_A)&doc=sheet&id=$(id feuille_equipier_A)")"
expect "front/myteam.php : son bureau sur le plan"              404   "$(code "$P/myteam.php?user=$(id equipier_A)&office=1")"
expect "front/myteam.php : image de ce plan"                    404   "$(code "$P/myteam.php?user=$(id equipier_A)&office=image")"
expect "front/myteam.php : son départ"                          404   "$(post myteam.php "declare_departure=1&user=$(id equipier_A)&date_departure=$(date +%F)")"
if [ "$ROLE" = limited ]; then
  expect "front/myteam.php : visiteur non connecté"             302   "$(curl -s -o /dev/null -w '%{http_code}' "$P/myteam.php")"
  rm -f "$JAR"
  token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/" | grep -o 'name="_glpi_csrf_token" value="[^"]*"' | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "login_name=securite-responsable" --data-urlencode "login_password=$PASSWORD" \
    --data-urlencode "_glpi_csrf_token=$token" -d noAUTO=1 "$BASE/front/login.php"
  # central.php est refusé au libre-service : jeton pris sur la page des préférences.
  csrf() { curl -s -c "$JAR" -b "$JAR" "$BASE/front/preference.php" | grep -o 'glpi:csrf_token" content="[^"]*"' | sed 's/.*content="//;s/"//'; }
  team=$(page "$P/myteam.php")
  shows  "front/myteam.php : son équipe"                        "myteam.php?user=$(id equipier_A)\"" oui "$team"
  shows  "front/myteam.php : équipe d'un autre responsable"     "myteam.php?user=$(id autre_A)\"" non "$team"
  shows  "front/myteam.php : personne de B"                     "myteam.php?user=$(id equipier_B)\"" non "$team"
  shows  "front/mysignatures.php : lien vers son équipe"        "/front/myteam.php" oui "$(page "$P/mysignatures.php")"
  shows  "front/myteam.php : matériel de son équipier"          "PC equipe securite equipier_A" oui "$(page "$P/myteam.php?user=$(id equipier_A)")"
  expect "front/myteam.php : document de son équipier"          200   "$(code "$P/myteam.php?user=$(id equipier_A)&doc=sheet&id=$(id feuille_equipier_A)")"
  expect "front/mysignatures.php : même document, autre page"   404   "$(code "$P/mysignatures.php?doc=sheet&id=$(id feuille_equipier_A)")"
  expect "front/myteam.php : document d'un autre, sous le nom de son équipier" 404 "$(code "$P/myteam.php?user=$(id equipier_A)&doc=sheet&id=$(id feuille_autre_A)")"
  expect "front/myteam.php : document de B, sous le nom de son équipier" 404 "$(code "$P/myteam.php?user=$(id equipier_A)&doc=sheet&id=$(id feuille_equipier_B)")"
  expect "front/myteam.php : nature de document forgée"         404   "$(code "$P/myteam.php?user=$(id equipier_A)&doc=..%2Fsheet&id=$(id feuille_equipier_A)")"
  # Issue #668 : bureau d'un équipier sur le plan ; le responsable n'a aucun droit sur les lieux ni sur les plans.
  shows  "front/myteam.php : bouton Localiser de son équipier"  "user=$(id equipier_A)&amp;office=1" oui "$team"
  office=$(page "$P/myteam.php?user=$(id equipier_A)&office=1")
  shows  "front/myteam.php : bureau de son équipier"            "Bureau du plan A" oui "$office"
  shows  "front/myteam.php : autre bureau du même plan"         "Bureau du plan B" non "$office"
  shows  "front/myteam.php : matériel du même plan"             "PC plan securite" non "$office"
  shows  "front/myteam.php : lien vers la fiche d'un lieu"      "location.form.php" non "$office"
  expect "front/myteam.php : image du plan de son équipier"     200   "$(code "$P/myteam.php?user=$(id equipier_A)&office=image")"
  expect "front/myteam.php : plan sans personne"                404   "$(code "$P/myteam.php?office=image")"
  expect "front/floorplan.form.php : même image, autre page"    403   "$(code "$P/floorplan.form.php?id=$(id plan_A)&image=1")"
  expect "front/floorplan.form.php : localiser, autre page"     403   "$(code "$P/floorplan.form.php?locate=$(id plan_office_A)")"
  for other in autre_A equipier_B responsable technician; do
    expect "front/myteam.php : bureau de $other"                404   "$(code "$P/myteam.php?user=$(id $other)&office=1")"
    expect "front/myteam.php : image du plan de $other"         404   "$(code "$P/myteam.php?user=$(id $other)&office=image")"
    expect "front/myteam.php : fiche de $other"                 404   "$(code "$P/myteam.php?user=$(id $other)")"
    expect "front/myteam.php : départ de $other"                404   "$(post myteam.php "declare_departure=1&user=$(id $other)&date_departure=$(date +%F)")"
  done
  for other in autre_A equipier_B; do
    expect "front/myteam.php : document de $other"              404   "$(code "$P/myteam.php?user=$(id $other)&doc=sheet&id=$(id feuille_$other)")"
  done
  expect "front/myteam.php : départ, envoi forgé"            403   "$(forged myteam.php "declare_departure=1&user=$(id equipier_A)&date_departure=$(date +%F)")"
  shows  "front/myteam.php : aucun départ après ces refus"      "name=\"declare_departure\"" oui "$(page "$P/myteam.php?user=$(id equipier_A)")"
  expect "front/myteam.php : départ de son équipier"            302   "$(post myteam.php "declare_departure=1&user=$(id equipier_A)&date_departure=$(date +%F)")"
  shows  "front/myteam.php : départ en cours, plus de bouton"   "name=\"declare_departure\"" non "$(page "$P/myteam.php?user=$(id equipier_A)")"
  expect "front/departure.php : liste des départs"              403   "$(code "$P/departure.php")"
fi

# Issue #590 : page « Chartes » et droit propre aux chartes. Le technicien (droit complet, entité A) ne
# voit et ne modifie que ses chartes ; un compte qui règle le plugin sans ce droit n'ouvre et ne
# modifie aucune charte, même par une requête directe.
if [ "$ROLE" = admin ]; then
  charters=$(page "$P/charter.php")
  expect "front/charter.php : la liste s'affiche"               200   "$(code "$P/charter.php")"
  shows  "front/charter.php : charte de B"                      "charter.form.php?id=$(id charter_B)\"" oui "$charters"
else
  for login in "$LOGIN" securite-sans-charte; do
    rm -f "$JAR"
    token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/" | grep -o 'name="_glpi_csrf_token" value="[^"]*"' | sed 's/.*value="//;s/"//')
    curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "login_name=$login" --data-urlencode "login_password=$PASSWORD" \
      --data-urlencode "_glpi_csrf_token=$token" -d noAUTO=1 "$BASE/front/login.php"
    csrf() { curl -s -c "$JAR" -b "$JAR" "$BASE/front/preference.php" | grep -o 'glpi:csrf_token" content="[^"]*"' | sed 's/.*content="//;s/"//'; }
    if [ "$login" = securite-sans-charte ]; then ALLOWED=403; else ALLOWED=200; fi
    charters=$(page "$P/charter.php")
    expect "front/charter.php ($login) : la liste"              $ALLOWED "$(code "$P/charter.php")"
    shows  "front/charter.php ($login) : charte de B"           "charter.form.php?id=$(id charter_B)\"" non "$charters"
    if [ "$login" = "$LOGIN" ]; then shows "front/charter.php ($login) : charte de A" "charter.form.php?id=$(id charter_A)\"" oui "$charters"; fi
    expect "front/charter.form.php ($login) : charte de A"      $ALLOWED "$(code "$P/charter.form.php?id=$(id charter_A)")"
    expect "front/charter.form.php ($login) : responsable et date de la charte de B" 403 "$(post charter.form.php "update=1&id=$(id charter_B)&users_id_manager=$(id technician)&next_review_date=2030-01-01")"
  done
  expect "front/chartercompliance.php : sans le droit sur les chartes" 403 "$(code "$P/chartercompliance.php?id=$(id charter_A)")"
  expect "front/chartercompliance.php : préparer sans ce droit" 403   "$(post chartercompliance.php "id=$(id charter_A)&prepare=all")"
  shows  "front/charter.php : sans le droit, aucune charte de A" "charter.form.php?id=$(id charter_A)\"" non "$charters"
  expect "front/charter.form.php : ajouter sans le droit"       403   "$(post charter.form.php "add=1&entities_id=$(id a)&name=securite&content_source=0&content=securite")"
  expect "front/charter.form.php : modifier sans le droit"      403   "$(post charter.form.php "update=1&id=$(id charter_A)&name=securite")"
  expect "front/charter.form.php : supprimer sans le droit"     403   "$(post charter.form.php "purge=1&id=$(id charter_A)")"
  expect "front/charter.form.php : conditions sans le droit"    403   "$(code "$P/charter.form.php?id=$(id terms_A)")"
  code "$P/setup.php" >/dev/null; expect "front/config.php : réglages généraux sans ce droit"   200   "$(code "$P/config.php?entities_id=$(id a)")"
fi

# Issue #508 : réglages des dates de l'onglet Gestion (mise en service, dernier inventaire physique).
expect "front/config.php : dates de l'onglet Gestion de B"      $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=30&fill_use_date=1&fill_inventory_date=1")"
expect "front/config.php : dates, envoi forgé"               403   "$(forged config.php "update=1&entities_id=$(id a)&fill_use_date=1")"

# Issue #557 : licences et consommables d'une fiche ; élément inexistant, rien n'est écrit.
for action in "add_supply=1&supply=SoftwareLicense:0" "remove_supply=1&supply_id=0" "assign_supplies=1" "save_supply_return=1"; do
  expect "front/assetsign.form.php : ${action%%=*} sur la feuille de B" $NF_POST "$(post assetsign.form.php "$action&id=$(id assetsign_B)")"
  expect "front/assetsign.form.php : ${action%%=*}, envoi forgé" 403 "$(forged assetsign.form.php "$action&id=$(id assetsign_A)")"
done
expect "front/config.php : licences et consommables de B"       $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=30&enable_license_lines=1&enable_consumable_lines=1")"

# Issue #323 : retour à distance. Fiche de B et suivi inexistant : rien n'est écrit.
expect "front/returnshipment.php : la liste s'affiche"          200   "$(code "$P/returnshipment.php")"
expect "front/returnshipment.php : paramètre forgé"             200   "$(code "$P/returnshipment.php?start=-1%27")"
expect "front/returnshipment.form.php : retour de la feuille de B" $NF_POST "$(post returnshipment.form.php "request=1&parent_type=sheet&parent_id=$(id assetsign_B)&return_mode=1")"
for action in ship receive complete stop; do
  expect "front/returnshipment.form.php : $action sur un suivi inexistant" 404 "$(post returnshipment.form.php "$action=1&id=0&tracking_number=FICTIF")"
done
expect "front/returnshipment.form.php : envoi forgé"        403   "$(forged returnshipment.form.php "request=1&parent_type=sheet&parent_id=$(id assetsign_A)&return_mode=1")"
expect "front/config.php : retour à distance de B"              $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=30&enable_return_tracking=1&return_tracking_url=https%3A%2F%2Fsuivi.example%2F%7Btracking%7D")"

# Issue #373 : prêts de matériel réservé (liste, retrait, reprise de la date). Les contrôles précédents
# ont changé de compte et réécrit les réglages des deux entités : compte de départ, puis réglage actif.
rm -f "$JAR"
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/" | grep -o 'name="_glpi_csrf_token" value="[^"]*"' | sed 's/.*value="//;s/"//')
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "login_name=$LOGIN" --data-urlencode "login_password=$PASSWORD" \
  --data-urlencode "_glpi_csrf_token=$token" -d noAUTO=1 "$BASE/front/login.php"
expect "front/config.php : prêts réservés de A"               302   "$(post config.php "update=1&entities_id=$(id a)&recovery_end_date_days=30&enable_passport=1&enable_reserved_loans=1")"
expect "front/config.php : prêts réservés de B"               $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=30&enable_reserved_loans=1")"
loans=$(page "$P/loan.php")
expect "front/loan.php : liste"                               200   "$(code "$P/loan.php")"
shows  "front/loan.php : retrait de A"                        "reservations_id=$(id reservation_A)\"" oui "$loans"
shows  "front/loan.php : retrait de B"                        "reservations_id=$(id reservation_B)\"" $SEE_B "$loans"
shows  "front/loan.php : prêt de A"                           "data-loan-sheet=\"$(id loan_sheet_A)\"" oui "$loans"
shows  "front/loan.php : prêt de B"                           "data-loan-sheet=\"$(id loan_sheet_B)\"" $SEE_B "$loans"
expect "front/loan.form.php : réservation de A"               200   "$(code "$P/loan.form.php?reservations_id=$(id reservation_A)")"
expect "front/loan.form.php : réservation de B"               $NF   "$(code "$P/loan.form.php?reservations_id=$(id reservation_B)")"
expect "front/loan.form.php : réservation inexistante"        404   "$(code "$P/loan.form.php?reservations_id=999999999")"
expect "front/loan.form.php : préparer la fiche de B"         $NF_POST "$(post loan.form.php "prepare=1&reservations_id=$(id reservation_B)")"
expect "front/loan.form.php : reprendre la date, fiche de B"  $NF_POST "$(post loan.form.php "align=1&id=$(id loan_sheet_B)")"
expect "front/loan.form.php : préparer, envoi forgé"       403   "$(forged loan.form.php "prepare=1&reservations_id=$(id reservation_A)")"

# Issue #372 : sortie du parc à faire approuver. Matériel de B et demande inexistante : rien n'est écrit.
expect "front/disposalrequest.php : la liste s'affiche"         200   "$(code "$P/disposalrequest.php")"
expect "front/disposalrequest.php : paramètre forgé"            200   "$(code "$P/disposalrequest.php?history=1&start=-1%27")"
expect "front/disposalrequest.form.php : sortie du matériel de B" $NF_POST "$(post disposalrequest.form.php "propose=1&itemtype=Computer&items_id=$(id computer_B)&exit_type=5&reason=FICTIF")"
expect "front/disposalrequest.form.php : type d'élément forgé"  404   "$(post disposalrequest.form.php "propose=1&itemtype=User&items_id=2&exit_type=5&reason=FICTIF")"
for action in cancel reform; do
  expect "front/disposalrequest.form.php : $action sur une demande inexistante" 404 "$(post disposalrequest.form.php "$action=1&id=0")"
done
expect "front/disposalrequest.form.php : envoi forgé"       403   "$(forged disposalrequest.form.php "propose=1&itemtype=Computer&items_id=$(id computer_A)&exit_type=5&reason=FICTIF")"
expect "front/config.php : approbation des sorties de B"        $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=30&disposal_approval_types%5B%5D=5&disposal_approver_id=$(id technician)")"

# Issue #513 : fiche d'un arrivant sans compte GLPI, puis rattachement a son compte.
expect "front/assetsign.form.php : fiche d'un arrivant de A"    200   "$(code "$P/assetsign.form.php?id=$(id newcomer_A)")"
expect "front/assetsign.form.php : fiche d'un arrivant de B"    $NF   "$(code "$P/assetsign.form.php?id=$(id newcomer_B)")"
newcomers=$(page -G --data-urlencode "criteria[0][field]=22" --data-urlencode "criteria[0][searchtype]=equals" --data-urlencode "criteria[0][value]=2" "$P/assetsign.php")
shows  "front/assetsign.php : arrivant de A dans la liste"      "Arrivant SecuriteA" oui "$newcomers"
shows  "front/assetsign.php : arrivant de B dans la liste"      "Arrivant SecuriteB" "$SEE_B" "$newcomers"
# Message puis retour a la page, sans fiche creee (instantane des fiches de B verifie par la CI).
expect "front/assetsign.form.php : arrivant pour un PC de B"    302   "$(post assetsign.form.php "create_newcomer=1&itemtype=Computer&items_id=$(id computer_B)&newcomer_firstname=Test&newcomer_realname=FICTIF")"
if [ "$ROLE" = limited ]; then
  expect "front/assetsign.form.php : rattacher l'arrivant de B" 404   "$(post assetsign.form.php "attach_newcomer=1&id=$(id newcomer_B)&newcomer_choice=$(id technician)&confirm_attach=1")"
fi
# Sans la case de confirmation, rien n'est rattache : la fiche reste en attente.
expect "front/assetsign.form.php : rattacher sans confirmer"    302   "$(post assetsign.form.php "attach_newcomer=1&id=$(id newcomer_A)&newcomer_choice=$(id partant_A)")"
shows  "front/assetsign.form.php : fiche toujours en attente"   'name="attach_newcomer"' oui "$(page "$P/assetsign.form.php?id=$(id newcomer_A)")"
expect "front/assetsign.form.php : rattacher, envoi forgé"   403   "$(forged assetsign.form.php "attach_newcomer=1&id=$(id newcomer_A)&newcomer_choice=$(id partant_A)&confirm_attach=1")"
expect "front/config.php : arrivants sans compte de B"          $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=30&enable_newcomer_sheets=1")"

# Issue #553 : signature sans compte GLPI. Seule page ouverte sans connexion : introuvable tant que
# l'option est désactivée, puis identique pour tous, sans session, et muette sur le lien et la fiche.
for action in external_send external_code external_revoke; do
  expect "front/assetsign.form.php : $action sur la feuille de B" $NF_POST "$(post assetsign.form.php "$action=1&id=$(id assetsign_B)")"
  expect "front/assetsign.form.php : $action, envoi forgé"  403   "$(forged assetsign.form.php "$action=1&id=$(id assetsign_A)")"
done
expect "front/config.php : signature sans compte de B"         $DENY_W "$(post config.php "update=1&entities_id=$(id b)&recovery_end_date_days=30&enable_passport=1&enable_reserved_loans=1&external_sign_validity_days=2")"
expect "front/config.php : signature sans compte, option coupée" 302 "$(post config.php "update=1&entities_id=$(id a)&recovery_end_date_days=30&enable_passport=1&enable_reserved_loans=1")"
XJAR=$(mktemp); XP=$P/externalsign.php; FORGED=$(printf 'A%.0s' $(seq 1 43))
anon() { curl -s -c "$XJAR" -b "$XJAR" "$@"; }
expect "front/externalsign.php : option désactivée"            404   "$(anon -o /dev/null -w '%{http_code}' "$XP")"
expect "front/externalsign.php : envoi, option désactivée"     404   "$(anon -o /dev/null -w '%{http_code}' -d "action=open" "$XP")"
expect "front/config.php : signature sans compte, option active" 302 "$(post config.php "update=1&entities_id=$(id a)&recovery_end_date_days=30&enable_passport=1&enable_reserved_loans=1&external_sign_types%5B%5D=0")"
xpage=$(anon -D "$XJAR.h" "$XP"); xheaders=$(tr -d '\r' < "$XJAR.h")
shows  "front/externalsign.php : page affichée sans connexion" 'id="code-form"' oui "$xpage"
shows  "front/externalsign.php : rien des fiches"              "securite" non "$xpage"
for header in "Referrer-Policy: no-referrer" "no-store" "X-Robots-Tag: noindex" "X-Frame-Options: DENY" "default-src 'none'"; do
  shows "front/externalsign.php : en-tête $header"             "$header" oui "$xheaders"
done
expect "front/externalsign.php : un seul cookie, celui de la page" "assetsign_external" "$(grep -i '^set-cookie:' <<< "$xheaders" | sed 's/^[^:]*: *//;s/=.*//' | sort -u | paste -sd, -)"
shows  "front/externalsign.php : cookie illisible par un script" "httponly" oui "$(grep -i '^set-cookie:' <<< "$xheaders" | tr 'A-Z' 'a-z')"
XFORM=$(grep -o 'form_token[^,]*' <<< "$xpage" | head -1 | grep -o '[0-9]*\.[0-9a-f]\{64\}')
anonpost() { anon -w ' %{http_code}' -H "Origin: ${BASE%%/plugins*}" -d "$1&form_token=$XFORM" "$XP"; }
refusal=$(anonpost "action=verify&t=$FORGED&code=12345678")
shows  "front/externalsign.php : lien inventé refusé"          '"refused":true' oui "$refusal"
expect "front/externalsign.php : lien inventé, code HTTP"      403   "${refusal##* }"
for action in open pdf sign autre; do
  expect "front/externalsign.php : $action, même refus"        "$refusal" "$(anonpost "action=$action&t=$FORGED&access=$FORGED")"
done
expect "front/externalsign.php : lien d'un compte GLPI"        "$refusal" "$(anonpost "action=open&t=$(id token_A)")"
expect "front/externalsign.php : code demandé, lien inventé"   '{"success":true} 200' "$(anonpost "action=request_code&t=$FORGED")"
expect "front/externalsign.php : sans jeton de formulaire"     403   "$(anon -o /dev/null -w '%{http_code}' -d "action=request_code&t=$FORGED" "$XP")"
expect "front/externalsign.php : depuis un autre site"         403   "$(anon -o /dev/null -w '%{http_code}' -H 'Sec-Fetch-Site: cross-site' -d "action=request_code&t=$FORGED&form_token=$XFORM" "$XP")"
expect "front/externalsign.php : n'ouvre pas GLPI"             non   "$([ "$(anon -o /dev/null -w '%{http_code}' "$P/assetsign.php")" = 200 ] && echo oui || echo non)"
expect "front/config.php : signature sans compte, option coupée" 302 "$(post config.php "update=1&entities_id=$(id a)&recovery_end_date_days=30&enable_passport=1&enable_reserved_loans=1")"
rm -f "$XJAR" "$XJAR.h"

# Issue #514 : jours d'usage par service (ecran et exports) : le materiel de B n'est ni liste ni compte
# pour le technicien de A, et l'entite de B demandee dans l'adresse est refusee.
usage="from=$(date +%F)&to=$(date +%F)"
report=$(page "$P/usagereport.php?$usage")
expect "front/usagereport.php : le rapport s'affiche"           200   "$(code "$P/usagereport.php")"
shows  "front/usagereport.php : encadré d'aide"                 "assetsign-page-help" oui "$report"
shows  "front/usagereport.php : materiel de A"                  "PC equipe securite equipier_A" oui "$report"
shows  "front/usagereport.php : materiel de B"                  "PC equipe securite equipier_B" "$SEE_B" "$report"
export=$(page "$P/usagereport.php?$usage&export=detail&with_person=1")
shows  "front/usagereport.php : export, materiel de A"          "PC equipe securite equipier_A" oui "$export"
shows  "front/usagereport.php : export, materiel de B"          "PC equipe securite equipier_B" "$SEE_B" "$export"
expect "front/usagereport.php : export des totaux"              200   "$(code "$P/usagereport.php?$usage&export=totals")"
expect "front/usagereport.php : entité de B"                    $DENY "$(code "$P/usagereport.php?$usage&entities_id=$(id b)")"
expect "front/usagereport.php : export de l'entité de B"        $DENY "$(code "$P/usagereport.php?$usage&entities_id=$(id b)&export=detail")"
expect "front/usagereport.php : paramètres forgés"              200   "$(code "$P/usagereport.php?from=2026-13-45%27&to%5B%5D=x&entities_id=abc&with_person%5B%5D=1&export=..%2Fx")"
# Issue #611 : dotations. Personnes, lieux et profils de B absents de l'écran et de l'export du
# technicien de A ; rien n'est choisi pour B, ni avec un profil de B.
for target in User Location; do
  case $target in User) key=user mine=equipier-a theirs=equipier-b ;; *) key=location mine="Lieu dotation securite A" theirs="Lieu dotation securite B" ;; esac
  for view in "" "&export=csv"; do
    body=$(page "$P/equipmentcompliance.php?target=$target$view")
    expect "front/equipmentcompliance.php : $target$view"         200   "$(code "$P/equipmentcompliance.php?target=$target$view")"
    shows  "front/equipmentcompliance.php : $target$view, A"      "$mine" oui "$body"
    shows  "front/equipmentcompliance.php : $target$view, B"      "$theirs" "$SEE_B" "$body"
    shows  "front/equipmentcompliance.php : $target$view, profil de B" "Dotation $key securite B" "$SEE_B" "$body"
  done
done
shows  "front/equipmentcompliance.php : encadré d'aide"         "assetsign-page-help" oui "$(page "$P/equipmentcompliance.php")"
expect "front/equipmentcompliance.php : autre type d'élément"   404   "$(code "$P/equipmentcompliance.php?target=Computer")"
expect "front/equipmentcompliance.php : paramètres forgés"      200   "$(code "$P/equipmentcompliance.php?name%5B%5D=x&profile=abc&status=%27&groups_id%5B%5D=1&start=-5&export=..%2Fx")"
expect "front/equipmentprofile.php : la liste s'affiche"        200   "$(code "$P/equipmentprofile.php?all=1")"
shows  "front/equipmentprofile.php : profil de B"               "securite B" "$SEE_B" "$(page "$P/equipmentprofile.php?all=1")"
# Issue #647 : le lien de la liste ouvre celle des lieux, filtree sur ce profil.
shows  "front/equipmentprofile.php : lien vers les lieux du profil de A" "value%5D=$(id equipment_location_A)\"" oui "$(page "$P/equipmentprofile.php?all=1")"
expect "fiche du profil de dotation de A"                       200   "$(code "$P/equipmentprofile.form.php?id=$(id equipment_user_A)")"
expect "fiche du profil de dotation de B"                       $DENY "$(code "$P/equipmentprofile.form.php?id=$(id equipment_user_B)")"
expect "fiche du profil de dotation de B : modification"        $DENY_POST "$(post equipmentprofile.form.php "update=1&id=$(id equipment_user_B)&comment=securite")"
expect "front/assetsign.form.php : attribution pour une personne de A" 200 "$(code "$P/assetsign.form.php?for_user=$(id equipier_A)")"
expect "front/assetsign.form.php : attribution pour une personne de B" $NF "$(code "$P/assetsign.form.php?for_user=$(id equipier_B)")"
expect "front/equipmentallocation.form.php : personne de B"     $DENY_POST "$(post equipmentallocation.form.php "itemtype=User&items_id=$(id equipier_B)&equipment_profile=$(id equipment_user_B)")"
expect "front/equipmentallocation.form.php : lieu de B"         $DENY_POST "$(post equipmentallocation.form.php "itemtype=Location&items_id=$(id equipment_place_B)&equipment_profile=$(id equipment_location_B)")"
expect "front/equipmentallocation.form.php : lieu de A, profil de B (refusé, message)" 302 "$(post equipmentallocation.form.php "itemtype=Location&items_id=$(id equipment_place_A)&equipment_profile=$(id equipment_location_B)")"
expect "front/equipmentallocation.form.php : autre type d'élément" 404 "$(post equipmentallocation.form.php "itemtype=Computer&items_id=$(id computer_A)&equipment_profile=0")"
# Issue #652 : dérogations. Lecture et formulaires limités à l'entité ; les envois sur B sont incomplets, pour
# garder les mêmes données après le super-admin.
expect "front/equipmentexemption.form.php : lieu de A"          200   "$(code "$P/equipmentexemption.form.php?itemtype=Location&items_id=$(id equipment_place_A)")"
shows  "front/equipmentexemption.form.php : justificatif de A"  "Derogation securite A" oui "$(page "$P/equipmentexemption.form.php?itemtype=Location&items_id=$(id equipment_place_A)")"
expect "front/equipmentexemption.form.php : personne de A"      200   "$(code "$P/equipmentexemption.form.php?itemtype=User&items_id=$(id equipier_A)")"
expect "front/equipmentexemption.form.php : lieu de B"          $DENY "$(code "$P/equipmentexemption.form.php?itemtype=Location&items_id=$(id equipment_place_B)")"
expect "front/equipmentexemption.form.php : personne de B"      $DENY "$(code "$P/equipmentexemption.form.php?itemtype=User&items_id=$(id equipier_B)")"
expect "front/equipmentexemption.form.php : autre type d'élément" 404 "$(code "$P/equipmentexemption.form.php?itemtype=Computer&items_id=$(id computer_A)")"
expect "front/equipmentexemption.form.php : paramètres forgés"  404   "$(code "$P/equipmentexemption.form.php?itemtype%5B%5D=User&items_id%5B%5D=1")"
for view in "" "&export=csv"; do
  body=$(page "$P/equipmentcompliance.php?target=Location$view")
  shows "front/equipmentcompliance.php : justificatif de A$view" "Derogation securite A" oui "$body"
  shows "front/equipmentcompliance.php : justificatif de B$view" "Derogation securite B" "$SEE_B" "$body"
done
# Issue #695 : personnes affectées au lieu de A ; celle de B est comptée, jamais nommée.
for view in "" "&export=csv"; do
  body=$(page "$P/equipmentcompliance.php?target=Location$view")
  shows "front/equipmentcompliance.php : personne de A dans le lieu de A$view" "occupant-a" oui "$body"
  shows "front/equipmentcompliance.php : personne de B dans le lieu de A$view" "occupant-b" "$SEE_B" "$body"
done
expect "front/equipmentexemption.form.php : accorder à une personne de B" $DENY_POST "$(post equipmentexemption.form.php "grant=1&itemtype=User&items_id=$(id equipier_B)&equipment_profile=$(id equipment_user_B)&days=0&justification=securite")"
expect "front/equipmentexemption.form.php : retirer celle du lieu de B" $DENY_POST "$(post equipmentexemption.form.php "withdraw=1&id=$(id exemption_B)&reason=")"
expect "front/equipmentexemption.form.php : retirer une dérogation inconnue" 404 "$(post equipmentexemption.form.php "withdraw=1&id=999999999&reason=x")"
expect "front/equipmentexemption.form.php : envoi forgé"        403   "$(forged equipmentexemption.form.php "withdraw=1&id=$(id exemption_A)&reason=x")"

# Issue #673 : regroupements. Lieu, personne, PC et regroupement de B absents de la page, des listes et de l'export.
G=$P/groupingstats.php
body=$(page "$G")
expect "front/groupingstats.php : la page s'affiche"            200   "$(code "$G")"
shows  "front/groupingstats.php : encadré d'aide"               "assetsign-page-help" oui "$body"
for view in "" "?export=csv" "?itemtype=Computer"; do
  body=$(page "$G$view")
  shows "front/groupingstats.php$view : regroupement de A"      "Direction controle A" oui "$body"
  shows "front/groupingstats.php$view : regroupement de B"      "Direction controle B" "$SEE_B" "$body"
done
for list in "locations|Lieu regroupement A|Lieu regroupement B" "people|equipier-a|equipier-b" "assets|PC regroupement A|PC regroupement B" "unpriced|PC regroupement A|PC regroupement B"; do
  IFS='|' read -r kind mine theirs <<< "$list"
  expect "front/groupingstats.php : liste $kind"                200   "$(code "$G?list=$kind")"
  shows  "front/groupingstats.php : liste $kind, B"             "$theirs" "$SEE_B" "$(page "$G?list=$kind&itemtype=Computer&grouping=$(id grouping_B)")"
  body=$(page "$G?list=$kind&itemtype=Computer&grouping=$(id grouping_A)")
  shows  "front/groupingstats.php : liste $kind de A"           "$mine" oui "$body"
  shows  "front/groupingstats.php : liste $kind de A, sans B"   "$theirs" non "$body"
done
expect "front/groupingstats.php : regroupement de A"            200   "$(code "$G?grouping=$(id grouping_A)")"
expect "front/groupingstats.php : regroupement de B"            $NF   "$(code "$G?grouping=$(id grouping_B)")"
expect "front/groupingstats.php : liste du regroupement de B"   $NF   "$(code "$G?grouping=$(id grouping_B)&list=assets")"
expect "front/groupingstats.php : liste inconnue"               404   "$(code "$G?list=configs")"
expect "front/groupingstats.php : regroupement inconnu"         404   "$(code "$G?grouping=999999999")"
expect "front/groupingstats.php : paramètres forgés"            200   "$(code "$G?entities_id%5B%5D=x&itemtype=%27&grouping%5B%5D=1&start=-5&export=..%2Fx")"
expect "front/grouping.php : la liste s'affiche"                200   "$(code "$P/grouping.php?all=1")"
shows  "front/grouping.php : regroupement de B"                 "Direction controle B" "$SEE_B" "$(page "$P/grouping.php?all=1")"
expect "fiche du regroupement de A"                             200   "$(code "$P/grouping.form.php?id=$(id grouping_A)")"
expect "fiche du regroupement de B"                             $DENY "$(code "$P/grouping.form.php?id=$(id grouping_B)")"
expect "fiche du regroupement de B : modification"              $DENY_POST "$(post grouping.form.php "update=1&id=$(id grouping_B)&comment=regroupement-controle")"
# Issue #711 : filtre par regroupement de la page Dotations ; celui de B n'est ni proposé, ni appliqué.
for target in User Location; do
  body=$(page "$P/equipmentcompliance.php?target=$target&grouping=$(id grouping_B)")
  expect "front/equipmentcompliance.php : $target, regroupement" 200  "$(code "$P/equipmentcompliance.php?target=$target&grouping=$(id grouping_A)")"
  shows  "front/equipmentcompliance.php : $target, regroupement de A" "Direction controle A" oui "$body"
  shows  "front/equipmentcompliance.php : $target, regroupement de B" "Direction controle B" "$SEE_B" "$body"
done
# Un regroupement de B ne vaut pas pour un lieu de A : refusé pour tous (vérifié en base).
post ../../../front/location.form.php "update=1&id=$(id grouping_place_A)&plugin_assetsign_groupings_id=$(id grouping_B)" >/dev/null
shows  "lieu de A, regroupement de B : choix inchangé"          "Lieu regroupement A" oui "$(page "$G?list=locations&grouping=$(id grouping_A)")"

# Issue #270 : plan d'un lieu. Image, lien et positions de B refuses ; les ecritures sur B ne visent que ce
# qui est refuse pour tous (materiel de A sur le plan de B), pour garder les memes donnees apres le super-admin.
expect "front/floorplan.form.php : image du plan de A"          200   "$(code "$P/floorplan.form.php?id=$(id plan_A)&image=1")"
expect "front/floorplan.form.php : image du plan de B"          $NF   "$(code "$P/floorplan.form.php?id=$(id plan_B)&image=1")"
expect "front/floorplan.form.php : situer le PC de A"           302   "$(code "$P/floorplan.form.php?itemtype=Computer&items_id=$(id plan_pc_A)")"
expect "front/floorplan.form.php : situer le PC de B"           $([ "$ROLE" = limited ] && echo 404 || echo 302) "$(code "$P/floorplan.form.php?itemtype=Computer&items_id=$(id plan_pc_B)")"
expect "front/floorplan.form.php : localiser un bureau de A"    302   "$(code "$P/floorplan.form.php?locate=$(id plan_office_A)")"
expect "front/floorplan.form.php : localiser un bureau de B"    $([ "$ROLE" = limited ] && echo 404 || echo 302) "$(code "$P/floorplan.form.php?locate=$(id plan_office_B)")"
expect "front/floorplan.form.php : localiser un lieu sans contour" 404 "$(code "$P/floorplan.form.php?locate=$(id plan_place_A)")"
expect "front/floorplan.form.php : localiser, paramètre forgé"  404   "$(code "$P/floorplan.form.php?locate%5B%5D=1")"
expect "front/floorplan.form.php : placer le PC de A"           200   "$(post floorplan.form.php "place=1&id=$(id plan_A)&itemtype=Computer&items_id=$(id plan_pc_A)&x=20&y=30")"
expect "front/floorplan.form.php : placer le PC de B sur le plan de A" 404 "$(post floorplan.form.php "place=1&id=$(id plan_A)&itemtype=Computer&items_id=$(id plan_pc_B)&x=1&y=1")"
expect "front/floorplan.form.php : placer le PC de A sur le plan de B" 404 "$(post floorplan.form.php "place=1&id=$(id plan_B)&itemtype=Computer&items_id=$(id plan_pc_A)&x=1&y=1")"
expect "front/floorplan.form.php : autre type d'élément"        404   "$(post floorplan.form.php "place=1&id=$(id plan_A)&itemtype=User&items_id=2&x=1&y=1")"
expect "front/floorplan.form.php : position invalide"           400   "$(post floorplan.form.php "place=1&id=$(id plan_A)&itemtype=Computer&items_id=$(id plan_pc_A)&x=abc&y=1")"
expect "front/floorplan.form.php : sans plan"                   404   "$(code "$P/floorplan.form.php?id%5B%5D=1")"
if [ "$ROLE" = limited ]; then
  expect "front/floorplan.form.php : retirer le PC de B"        404   "$(post floorplan.form.php "unplace=1&id=$(id plan_B)&itemtype=Computer&items_id=$(id plan_pc_B)")"
  expect "front/floorplan.form.php : affichage du plan de B"    404   "$(post floorplan.form.php "plan_options=1&id=$(id plan_B)")"
  expect "front/floorplan.form.php : supprimer le plan de B"    404   "$(post floorplan.form.php "delete_plan=1&id=$(id plan_B)")"
  expect "front/floorplan.form.php : deposer un plan sur B"     404   "$(post floorplan.form.php "upload=1&locations_id=$(id plan_place_B)")"
fi

# Issue #657 : contour des lieux. Le bureau de B est dans l'etage de A, avec un contour sur le plan de A.
OUTLINE='points=%5B%5B10,10%5D,%5B40,10%5D,%5B40,40%5D%5D'
expect "front/floorplan.form.php : contour d'un bureau de A"    200   "$(post floorplan.form.php "outline=1&id=$(id plan_A)&locations_id=$(id plan_office_A)&$OUTLINE")"
expect "front/floorplan.form.php : contour invalide"            400   "$(post floorplan.form.php "outline=1&id=$(id plan_A)&locations_id=$(id plan_office_A)&points=%5B%5B10,10%5D%5D")"
expect "front/floorplan.form.php : contour sur le plan de B"    404   "$(post floorplan.form.php "outline=1&id=$(id plan_B)&locations_id=$(id plan_office_A)&$OUTLINE")"
expect "front/floorplan.form.php : contour du lieu du plan"     404   "$(post floorplan.form.php "outline=1&id=$(id plan_A)&locations_id=$(id plan_place_A)&$OUTLINE")"
expect "front/floorplan.form.php : contour, envoi forge"        403   "$(forged floorplan.form.php "outline=1&id=$(id plan_A)&locations_id=$(id plan_office_A)&$OUTLINE")"
body=$(page "$BASE/ajax/common.tabs.php?_target=%2Ffront%2Flocation.form.php&_glpi_tab=GlpiPlugin%5CAssetsign%5CFloorPlan%241&_itemtype=Location&id=$(id plan_place_A)")
shows "onglet Plan : bureau de A" "Bureau du plan A" oui "$body"
shows "onglet Plan : bureau de B" "Bureau du plan B" "$SEE_B" "$body"
# Issues #701 et #703 : dotation et regroupement des lieux du plan.
shows "onglet Plan : regroupement de A" "Direction controle A" oui "$body"
shows "onglet Plan : regroupement de B" "Direction controle B" "$SEE_B" "$body"
shows "onglet Plan : lieux sans dotation" 'data-plan-badge=' oui "$body"
expect "front/floorplan.form.php : affichage, envoi forge"      403   "$(forged floorplan.form.php "plan_options=1&id=$(id plan_A)")"
shows "onglet Plan : bureau de A a dessiner" "data-pick=\"$(id plan_todo_A)\"" oui "$body"
shows "onglet Plan : bureau de B a dessiner" "data-pick=\"$(id plan_todo_B)\"" "$SEE_B" "$body"
if [ "$ROLE" = limited ]; then
  expect "front/floorplan.form.php : dessiner un bureau de B"   404   "$(post floorplan.form.php "outline=1&id=$(id plan_A)&locations_id=$(id plan_office_B)&$OUTLINE")"
  expect "front/floorplan.form.php : contour d'un bureau de B sans contour" 404 "$(post floorplan.form.php "outline=1&id=$(id plan_A)&locations_id=$(id plan_todo_B)&$OUTLINE")"
  expect "front/floorplan.form.php : effacer un bureau de B"    404   "$(post floorplan.form.php "erase_outline=1&id=$(id plan_A)&locations_id=$(id plan_office_B)")"
fi

# Issue #268 : badges d'acces. Sur B, les ecritures du technicien sont refusees ; celles du super-admin ne visent
# que ce qui est refuse pour tous (acces d'un autre badge), pour garder les memes donnees.
BT="itemtype=$(id badge_type | sed 's/\\/%5C/g')"
expect "front/badge.form.php : lecture directe"                 404   "$(code "$P/badge.form.php")"
expect "front/badge.form.php : date de fin sur le badge de A"   302   "$(post badge.form.php "set_end=1&$BT&items_id=$(id badge_A)&access_id=$(id badge_access_A)&date_end=2099-12-31")"
expect "front/badge.form.php : envoi forge sur le badge de A"   403   "$(forged badge.form.php "found=1&$BT&items_id=$(id badge_A)")"
expect "front/badge.form.php : autre type d'element"            404   "$(post badge.form.php "declare=2&itemtype=Computer&items_id=$(id computer_A)")"
expect "front/badge.form.php : action inconnue"                 400   "$(post badge.form.php "$BT&items_id=$(id badge_A)")"
expect "front/badge.form.php : acces de B sur le badge de A (refuse, message)" 302 "$(post badge.form.php "remove_access=1&$BT&items_id=$(id badge_A)&access_id=$(id badge_access_B)")"
expect "front/accessprofile.php : liste"                        200   "$(code "$P/accessprofile.php")"
list=$(page "$P/departure.php?view=badges&start=0"); csv=$(page "$P/departure.php?view=badges&export=csv")
shows "front/departure.php : badge de A dans les badges a desactiver" "Badge controle A" oui "$csv"
shows "front/departure.php : badge de B dans les badges a desactiver" "Badge controle B" $SEE_B "$csv"
shows "front/departure.php : badge de A a l'ecran" "Badge controle A" oui "$list"
if [ "$ROLE" = limited ]; then
  shows "front/departure.php : badge de B a l'ecran" "Badge controle B" non "$list"
  for action in "found=1" "declare=1" "confirm=1&removed=1" "undo=1" "add_access=1&accessprofiles_id=$(id access_profile_B)" "remove_access=1&access_id=$(id badge_access_B)" "set_end=1&access_id=$(id badge_access_B)&date_end=2099-01-01"; do
    expect "front/badge.form.php : badge de B, ${action%%&*}"   404   "$(post badge.form.php "$action&$BT&items_id=$(id badge_B)")"
  done
  expect "front/badge.form.php : creer le type pour B"          403   "$(post badge.form.php "create_type=1&entities_id=$(id b)")"
fi

if [ "$ROLE" = limited ]; then
  rm -f "$JAR"
  token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/" | grep -o 'name="_glpi_csrf_token" value="[^"]*"' | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "login_name=securite-responsable" --data-urlencode "login_password=$PASSWORD" \
    --data-urlencode "_glpi_csrf_token=$token" -d noAUTO=1 "$BASE/front/login.php"
  expect "front/usagereport.php : sans le droit sur les attributions" 403 "$(code "$P/usagereport.php")"
  expect "front/usagereport.php : export sans ce droit"         403   "$(code "$P/usagereport.php?$usage&export=detail")"
  expect "front/equipmentcompliance.php : sans le droit sur les attributions" 403 "$(code "$P/equipmentcompliance.php")"

  # Issue #645 : toutes les fonctions du plugin, aucun onglet. Contenus et formulaires des onglets refusés ;
  # les pages du menu et celles de la personne restent ouvertes.
  rm -f "$JAR"
  token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/" | grep -o 'name="_glpi_csrf_token" value="[^"]*"' | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "login_name=securite-sans-onglets" --data-urlencode "login_password=$PASSWORD" \
    --data-urlencode "_glpi_csrf_token=$token" -d noAUTO=1 "$BASE/front/login.php"
  # Le ticket et le PC eux-mêmes restent lisibles : seuls les onglets du plugin sont refusés.
  expect "fiche du ticket de A, sans les onglets"                200   "$(code "$BASE/front/ticket.form.php?id=$(id ticket_A)")"
  expect "fiche du PC de A, sans les onglets"                    200   "$(code "$BASE/front/computer.form.php?id=$(id computer_A)")"
  item_tabs A non
  # Issue #652 : la lecture des dotations ne suffit pas pour accorder ou retirer une dérogation.
  place="itemtype=Location&items_id=$(id equipment_place_A)"
  body=$(page "$P/equipmentexemption.form.php?$place")
  shows  "front/equipmentexemption.form.php : lecture sans le droit des dérogations" "Derogation securite A" oui "$body"
  shows  "front/equipmentexemption.form.php : retrait non proposé sans ce droit" 'name="withdraw"' non "$body"
  expect "front/equipmentexemption.form.php : accorder sans ce droit" 403 "$(post equipmentexemption.form.php "grant=1&$place&equipment_profile=$(id equipment_location_A)&days=1&justification=securite")"
  expect "front/equipmentexemption.form.php : retirer sans ce droit" 403 "$(post equipmentexemption.form.php "withdraw=1&id=$(id exemption_A)&reason=securite")"
  pc_A="itemtype=Computer&items_id=$(id computer_A)"
  for form in "ticket_handover.php|handover=1&tickets_id=$(id ticket_A)&available_item=Computer:$(id computer_A)&users_id=$(id partant_A)" \
    "intervention.form.php|create=1&tickets_id=$(id ticket_A)&users_id=$(id partant_A)" "intervention.form.php|sign_in_person=1&id=1" \
    "maintenance.form.php|create=1&kind=1&$pc_A" "maintenance.form.php|create=1&tickets_id=$(id ticket_A)&$pc_A" \
    "wipeattestation.form.php|create=1&$pc_A&method=overwrite" "disposalrequest.form.php|propose=1&$pc_A&exit_type=3&reason=test" \
    "custodycase.form.php|open=1&item=Computer:$(id computer_A)" "custodycase.form.php|open=1&item=Computer:$(id computer_A)&tickets_id=$(id ticket_A)" \
    "passport_backfill.php|$pc_A" "residualvalue.form.php|$pc_A&manual_value=1" "environmentaldata.form.php|$pc_A&carbon_footprint_manufacturing=1"; do
    expect "front/${form%%|*} : sans l'onglet (${form#*|})"     403   "$(post "${form%%|*}" "${form#*|}")"
  done
  for own in assetsign.php maintenance.php movement.php wipeattestation.php custodycase.php mysignatures.php "assetsign.form.php?id=$(id assetsign_A)"; do
    expect "front/$own : toujours ouverte sans les onglets"     200   "$(code "$P/$own")"
  done
fi

rm -f "$JAR"
exit $FAIL
