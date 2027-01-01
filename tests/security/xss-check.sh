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

# Test XSS de bout en bout : apres `setup.php xss`, chaque champ texte libre des objets de l'entite
# A contient <svg/onload=alert('xss-canary')>. Aucune page ni onglet ne doit restituer cette
# charge telle quelle (non echappee).
#
# Usage : xss-check.sh <url GLPI> <json de setup.php>
set -u
BASE=$1 IDS=$2
CANARY="<svg/onload=alert('xss-canary')>"
JAR=$(mktemp)
FAIL=0
RENDERED=0
id() { jq -r ".$1" <<< "$IDS"; }
# GLPI 11 protège ses formulaires par un jeton ; GLPI 12 par l'origine de la requête, que le navigateur
# annonce dans Sec-Fetch-Site. ORIGIN accompagne chaque envoi.
MAJOR=$(id glpi_major)
case $MAJOR in
  11) ORIGIN=() ;;
  12) ORIGIN=(-H 'Sec-Fetch-Site: same-origin') ;;
  *) echo "::error::version de GLPI inconnue : $MAJOR"; exit 1 ;;
esac
login() {
  for try in 1 2 3 4 5; do
    rm -f "$JAR"
    token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/" | grep -o 'name="_glpi_csrf_token" value="[^"]*"' | sed 's/.*value="//;s/"//')
    curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "login_name=$1" --data-urlencode "login_password=$2" \
      --data-urlencode "_glpi_csrf_token=$token" -d noAUTO=1 "$BASE/front/login.php"
    # preference.php : accessible aux deux interfaces (un profil Self-Service est redirige depuis central.php).
    [ "$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE/front/preference.php")" = 200 ] && return 0
    sleep 3
  done
  echo "::error::connexion impossible pour $1"; exit 1
}
check() { # libelle, url
  local body status
  body=$(curl -s -w '\n%{http_code}' -c "$JAR" -b "$JAR" -H 'X-Requested-With: XMLHttpRequest' "$2")
  status=${body##*$'\n'}
  body=${body%$'\n'*}
  if [ "$status" != 200 ]; then
    echo "::error::$1 : code HTTP $status (page non verifiee)"; FAIL=1; return
  fi
  if grep -qF "$CANARY" <<< "$body"; then
    echo "::error::$1 : charge XSS restituee sans echappement"; FAIL=1; return
  fi
  grep -q "xss-canary" <<< "$body" && RENDERED=$((RENDERED + 1))
  echo "OK  $1"
}
tab() { # itemtype, onglet (classe), id
  echo "$BASE/ajax/common.tabs.php?_target=%2Ffront%2Fx.php&_itemtype=$1&_glpi_tab=$(sed 's/\\/%5C/g' <<< "$2")%241&id=$3"
}

P=$BASE/plugins/assetsign/front
login glpi glpi
# Issue #512 : setup.php (assistant de configuration) est vérifié avant config.php, qui ouvrirait
# sinon l'assistant à sa place (302) à la première visite de la session.
for url in \
  "assetsign.form.php?id=$(id assetsign_A)" "campaign.form.php?id=$(id campaign_A)" "campaign.form.php?id=$(id campaign_A)&sync_items=1" \
  "attestation.form.php?id=$(id attestation_A)" "campaign.form.php?id=$(id campaign_office_A)" "attestation.form.php?id=$(id attestation_office_A)" "departure.form.php?id=$(id departure_A)" \
  "maintenance.form.php?id=$(id maintenance_A)" "movement.form.php?id=$(id movement_A)" "assetsign.form.php?id=$(id techsign_A)"   "wipeattestation.form.php?id=$(id wipe_A)" wipeattestation.php \
  "custodycase.form.php?id=$(id custody_A)" custodycase.php \
  "template.form.php?id=$(id templates_A)" "kit.form.php?id=$(id kits_A)" "accessory.form.php?id=$(id accessories_A)" \
  "checklistitem.form.php?id=$(id checklistitems_A)" "maintenancechecklistitem.form.php?id=$(id maintenancechecklistitems_A)" \
  "setup.php?entities_id=$(id a)" "config.php?entities_id=$(id a)" "sealsettings.php?entities_id=$(id a)" "budgetsettings.php?entities_id=$(id a)" "charter.form.php?id=$(id charter_A)" "charterversions.php?charters_id=$(id charter_A)" "chartercompliance.php?id=$(id charter_A)" "chartercompliance.php?id=$(id charter_A)&name=%3Csvg%2Fonload%3Dalert(1)%3E" "charter.form.php?id=$(id terms_A)" "charterversions.php?charters_id=$(id terms_A)" "charterversions.php?campaigns_id=$(id campaign_A)" "charter.form.php?specific_terms=1&entities_id=$(id a)&example=phone" "charter.form.php?specific_terms=1&entities_id=$(id a)&example=%3Csvg%2Fonload%3Dalert(1)%3E" "qrlabel.php?itemtype=Computer&items_id=$(id computer_A)" \
  assetsign.php maintenance.php movement.php departure.php campaign.php charter.php template.php kit.php accessory.php \
  checklistitem.php maintenancechecklistitem.php csr.php integrity.php physicalinventory.php "departure.php?recovery=1" returnshipment.php disposalrequest.php deadline.php proofexport.php mobile.php stock.php "stock.php?models=1&by=entity" "stock.php?list=stock&itemtype=Computer&types_id=$(id stock_type_A)" \
  "physicalinventory.form.php?id=$(id physicalinventory_A)" \
  "assetsign.form.php?itemtype=Computer&items_id=$(id computer_A)" "assetsign.form.php?q=onload" \
  "bulktransfer.php?from=$(id partant_A)&to=$(id technician)" \
  loan.php "loan.form.php?reservations_id=$(id reservation_A)" "assetsign.form.php?id=$(id loan_sheet_A)" \
  "assetsign.form.php?id=$(id newcomer_A)" "usagereport.php?from=$(date +%F)&to=$(date +%F)&with_person=1" \
  "replacement.php?itemtype=Computer&items_id=$(id computer_A)" \
  equipmentprofile.php "equipmentprofile.form.php?id=$(id equipment_user_A)" equipmentcompliance.php "equipmentcompliance.php?target=Location" "equipmentexemption.form.php?itemtype=Location&items_id=$(id equipment_place_A)" \
  grouping.php "grouping.form.php?id=$(id grouping_A)" groupingstats.php "groupingstats.php?grouping=$(id grouping_A)" "groupingstats.php?list=locations&grouping=$(id grouping_A)" "groupingstats.php?list=people&grouping=$(id grouping_A)" "groupingstats.php?list=assets&grouping=$(id grouping_A)" \
  accessprofile.php "accessprofile.form.php?id=$(id access_profile_A)" "departure.php?view=badges" \
  "assetsign.form.php?for_user=$(id equipier_A)"; do
  check "front/$url" "$P/$url"
done
# Issue #605 : la page de préparation n'existe qu'une fois des personnes choisies.
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/front/central.php" | grep -o 'glpi:csrf_token" content="[^"]*"' | sed 's/.*content="//;s/"//')
curl -s -o /dev/null -c "$JAR" -b "$JAR" "${ORIGIN[@]}" -d "id=$(id charter_A)&prepare=all&_glpi_csrf_token=$token" "$P/chartercompliance.php"
check "front/chartercompliance.php : campagne préparée" "$P/chartercompliance.php?id=$(id charter_A)&prepare=1"
for t in 'GlpiPlugin\Assetsign\Assetsign' 'GlpiPlugin\Assetsign\PassportEvent' 'GlpiPlugin\Assetsign\Maintenance' 'GlpiPlugin\Assetsign\Movement' 'GlpiPlugin\Assetsign\WipeAttestation' 'GlpiPlugin\Assetsign\CustodyCase'; do
  check "onglet $t (ordinateur)" "$(tab Computer "$t" "$(id computer_A)")"
done
# GLPI 12 ne sert les onglets d'une fiche utilisateur qu'après une nouvelle saisie du mot de passe : sans
# elle, les trois onglets ci-dessous répondent 403 et ne seraient pas vérifiés.
if [ "$MAJOR" = 12 ]; then
  user_page() { curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -c "$JAR" -b "$JAR" "$BASE/front/user.form.php?id=$(id partant_A)"; }
  got=$(user_page)
  if [ "$got" != "302 $BASE/ReAuth/Prompt" ]; then
    echo "::error::fiche utilisateur : attendu la demande de mot de passe, obtenu $got"; FAIL=1
  fi
  curl -s -o /dev/null -c "$JAR" -b "$JAR" "${ORIGIN[@]}" --data-urlencode "user_input=glpi" "$BASE/ReAuth/Verify"
  got=$(user_page)
  if [ "$got" = "200 " ]; then
    echo "OK  fiche utilisateur ouverte après la nouvelle saisie du mot de passe"
  else
    echo "::error::fiche utilisateur : toujours fermée après la saisie du mot de passe ($got)"; FAIL=1
  fi
fi
for t in 'GlpiPlugin\Assetsign\Assetsign' 'GlpiPlugin\Assetsign\PassportEvent'; do
  check "onglet $t (utilisateur)" "$(tab User "$t" "$(id partant_A)")"
done

# Issue #673 : regroupement choisi dans la fiche d'un lieu et d'une personne.
for card in "Location $(id grouping_place_A)" "User $(id equipier_A)"; do
  check "fiche avec un regroupement (${card% *})" "$BASE/ajax/common.tabs.php?_target=%2Ffront%2Fx.php&_itemtype=${card% *}&_glpi_tab=${card% *}%24main&id=${card#* }"
done

# Issue #611 : onglet « Dotation » d'une personne et d'un lieu.
check "onglet Dotation (utilisateur)" "$(tab User 'GlpiPlugin\Assetsign\EquipmentAllocation' "$(id equipier_A)")"
check "onglet Dotation (lieu)" "$(tab Location 'GlpiPlugin\Assetsign\EquipmentAllocation' "$(id equipment_place_A)")"
# Issue #270 : onglet « Plan » d'un lieu et lien sur la fiche du materiel.
check "onglet Plan (lieu)" "$(tab Location 'GlpiPlugin\Assetsign\FloorPlan' "$(id plan_place_A)")"
# Issue #657 : plan herite et contour, depuis le lieu contenu.
check "onglet Plan (lieu contenu)" "$(tab Location 'GlpiPlugin\Assetsign\FloorPlan' "$(id plan_office_A)")"
# Issue #268 : bloc « Acces du badge » de l'onglet Attributions, et rappel sur la fiche du badge.
BT=$(id badge_type)
check "onglet Attributions (badge)" "$(tab "$(sed 's/\\/%5C/g' <<< "$BT")" 'GlpiPlugin\Assetsign\Assetsign' "$(id badge_A)")"

# Cote beneficiaire : page de signature et « Mon materiel ».
login securite-partant-a 'Secrev#2026'
check "front/sign.php (beneficiaire)" "$P/sign.php?t=$(id token_A)"
# Issue #558 : le texte fige des conditions particulieres est bien affiche (sinon rien n'est prouve).
if curl -s -c "$JAR" -b "$JAR" "$P/sign.php?t=$(id token_A)" | grep -q 'Conditions figees'; then
  echo "OK  front/sign.php : conditions particulieres affichees et assainies"
else
  echo "::error::front/sign.php : conditions particulieres absentes, le controle XSS ne prouve rien"; FAIL=1
fi
check "front/mysignatures.php (beneficiaire)" "$P/mysignatures.php"
# Issue #573 : campagne dont le beneficiaire est responsable.
check "front/mysignatures.php (responsable de campagne)" "$P/mysignatures.php?campaign=$(id campaign_A)"
# Issue #670 : confirmation du bureau, vue par la personne et par le responsable de la campagne.
check "front/attestation.form.php (bureau)" "$P/attestation.form.php?id=$(id attestation_office_A)"
check "front/mysignatures.php (responsable, bureaux)" "$P/mysignatures.php?campaign=$(id campaign_office_A)"
# Issues #507 et #702 : la gestion des départs et l'ancienne adresse « Matériel à récupérer » exigent la lecture
# des attributions : refusées au bénéficiaire (profil Self-Service, sans ce droit).
recovery_code=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$P/recovery.php")
if [ "$recovery_code" = 403 ]; then
  echo "OK  front/recovery.php refusée au bénéficiaire (403)"
else
  echo "::error::front/recovery.php : attendu 403 pour le bénéficiaire, obtenu $recovery_code"; FAIL=1
fi
# Issue #507 : le délai d'alerte (réglage par entité) ne se modifie qu'avec le droit de configuration
# du plugin : refusé (403) au bénéficiaire, avec un envoi valide (jeton sur GLPI 11,
# même origine sur GLPI 12).
config_token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/front/preference.php" | grep -o 'glpi:csrf_token" content="[^"]*"' | sed 's/.*content="//;s/"//')
if [ "$MAJOR" = 11 ] && [ -z "$config_token" ]; then
  echo "::error::jeton CSRF introuvable pour le bénéficiaire : le refus du réglage ne serait pas prouvé"; FAIL=1
else
  config_code=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "${ORIGIN[@]}" \
    -d "update=1&entities_id=$(id a)&recovery_end_date_days=5&_glpi_csrf_token=$config_token" "$P/config.php")
  if [ "$config_code" = 403 ]; then
    echo "OK  front/config.php : délai d'alerte refusé au bénéficiaire (403)"
  else
    echo "::error::front/config.php : délai d'alerte, attendu 403 pour le bénéficiaire, obtenu $config_code"; FAIL=1
  fi
fi
# Issue #523 : entrée du bandeau principal de l'interface simplifiée (page complète, sans l'en-tête
# AJAX), intitulé piégé : présente au premier niveau, menant à « Mon matériel », échappée.
helpdesk=$(curl -s -c "$JAR" -b "$JAR" "$P/mysignatures.php")
if grep -qF "$CANARY" <<< "$helpdesk"; then
  echo "::error::bandeau de l'interface simplifiee : intitule restitue sans echappement"; FAIL=1
elif ! grep -q 'class="nav-link" href="[^"]*/plugins/assetsign/front/mysignatures\.php"' <<< "$helpdesk"; then
  echo "::error::bandeau de l'interface simplifiee : pas d'entree de premier niveau vers front/mysignatures.php"; FAIL=1
elif ! grep -q 'menu-label">&lt;svg/onload' <<< "$helpdesk"; then
  echo "::error::bandeau de l'interface simplifiee : l'intitule piege n'est pas affiche, le test ne prouve rien"; FAIL=1
else
  echo "OK  bandeau de l'interface simplifiee (intitule echappe)"
fi

# Issue #569 : « Mon équipe » (identité et matériel piégés).
login securite-responsable 'Secrev#2026'
check "front/myteam.php (responsable)" "$P/myteam.php"
check "front/myteam.php (personne de l'équipe)" "$P/myteam.php?user=$(id equipier_A)"
check "front/myteam.php (bureau sur le plan)" "$P/myteam.php?user=$(id equipier_A)&office=1"

# Issue #506 : la fiche qui attend le technicien de A figure dans ses documents à signer (bénéficiaire
# piégé, échappé), avec un lien vers le pavé de la fiche.
login securite-tech 'Secrev#2026'
check "front/mysignatures.php (technicien de la fiche)" "$P/mysignatures.php"
if curl -s -c "$JAR" -b "$JAR" "$P/mysignatures.php" | grep -q "assetsign\.form\.php?id=$(id techsign_A)#assetsign-technician-signature"; then
  echo "OK  front/mysignatures.php : fiche en attente du technicien listée"
else
  echo "::error::front/mysignatures.php : la fiche en attente du technicien n'est pas listée"; FAIL=1
fi

rm -f "$JAR"
if [ "$RENDERED" -lt 5 ]; then
  echo "::error::la charge n'apparait (echappee) que sur $RENDERED page(s) : les donnees piegees ne sont pas affichees, le test ne prouve rien"
  FAIL=1
else
  echo "OK  charge affichee echappee sur $RENDERED pages"
fi
exit $FAIL
