#!/usr/bin/env bash
# Usage : bash tests/verifier-image.sh <image>
# Essaie la vraie image, lancée par compose.prod.yaml. Le premier écart arrête le script ; il supprime ce qu'il a créé.
cd "$(dirname "$0")/.."
source tests/commun.sh
preparer senior-nv2-image "${1:-}"

entete() { # nom
    tr -d '\r' < "$dossier/entetes" | sed -n "s/^$1: //p"
}

refuser() { # description, message attendu, variables d'environnement
    local description="$1" message="$2" sortie
    shift 2
    if sortie="$(lancer "$@" "$IMAGE" php -r 'echo "démarré";' 2>&1)"; then
        echec "$description : le conteneur a démarré"
    fi
    contient "$description" "$message" "$sortie"
}

page_muette() { # statut attendu, titre : la page de production, sans rien de technique
    verifier "page $1" "$1" "$statut"
    contient "page $1" "<h1>$2</h1>" "$(cat "$dossier/corps")"
    ! grep -iE 'exception|sqlstate|symfony|doctrine|/app/|vendor|\.php|x-powered-by|x-debug' "$dossier/corps" "$dossier/entetes" \
        || echec "la page $1 montre un détail technique"
    echo "OK : page $1 : aucun détail technique"
}

echo '== Contenu de l’image'
verifier 'utilisateur' 10001 "$(lancer --entrypoint id "$IMAGE" -u)"
verifier 'rien de superflu, de modifiable ni de factice' 'image examinée' "$(lancer --entrypoint sh "$IMAGE" -c '
    cd /app
    for chemin in tests docs .git .env.dev .env.test .env.local Dockerfile vendor/phpunit vendor/bin/deptrac; do
        [ ! -e "$chemin" ] || echo "présent : $chemin"
    done
    ! command -v composer || echo "présent : composer"
    [ ! -s .env ] || echo "le fichier .env n’est pas vide"
    find . ! -type l -perm /022 | sed "s/^/modifiable : /"
    for chemin in src var/cache/prod vendor; do
        ! touch "$chemin/essai" 2> /dev/null || echo "écriture possible : $chemin"
    done
    grep -rl construction-nv2 . | sed "s/^/valeur de construction : /"
    # Les mêmes commandes, là où elles doivent trouver et écrire : sans elles, ce silence ne prouverait rien.
    [ -n "$(grep -rl HealthController var/cache/prod)" ] && [ -n "$(find config -type f -perm /400)" ] \
        && touch /tmp/essai && echo "image examinée"
')"

echo '== Refus de démarrer'
base=(-e DATABASE_URL=postgresql://app:x@database:5432/app)
refuser 'sans secret' 'APP_SECRET : est absente' "${base[@]}" -e DEFAULT_URI=http://depenses.example
refuser 'secret du dépôt' 'écrite dans le dépôt' "${base[@]}" -e DEFAULT_URI=http://depenses.example \
    -e "$(grep '^APP_SECRET=' .env.dev)"
refuser 'https sans proxy déclaré' 'SYMFONY_TRUSTED_PROXIES : est vide' "${base[@]}" -e DEFAULT_URI=https://depenses.example -e APP_SECRET

echo '== Démarrage'
debut=$SECONDS
demarrer
echo "OK : base, migration, site et worker prêts en $((SECONDS - debut)) s"
# En mode classique, la même ligne annonce « "worker_threads":0 ».
processus="$(dc logs app | sed -n 's/.*"worker_threads":\([0-9]*\).*/\1/p')"
[ "${processus:-0}" -ge 1 ] || echec 'mode worker de FrankenPHP' "processus : ${processus:-aucune ligne au journal}"
echo "OK : mode worker de FrankenPHP : $processus processus"
migrations="$(find src/Migrations -name 'Version??????????????.php' | wc -l | tr -d ' ')"
contient 'migration relancée' 'Already at the latest version' "$(dc run --rm --no-deps migrate 2>&1)"
verifier 'migrations jouées' "$migrations" "$(sql 'SELECT count(*) FROM doctrine_migration_versions')"
csp="default-src 'none'; style-src 'self'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
for chemin in /sante/pret /style.css /inconnue; do
    demander "$chemin"
    verifier "$chemin : statut et Referrer-Policy" "$([ "$chemin" = /inconnue ] && echo 404 || echo 200) same-origin" "$statut $(entete Referrer-Policy)"
    verifier "$chemin : Content-Security-Policy" "$csp" "$(entete Content-Security-Policy)"
done

echo '== Durcissement des conteneurs'
for service in app worker; do
    # Le premier essai prouve que « touch » marche là où il doit marcher.
    verifier "$service : écriture seulement en mémoire" '/tmp /app/var/cache/prod/pools' "$(dc exec -T "$service" sh -c '
        for d in /tmp /app /app/public /app/var /app/var/cache/prod /app/var/cache/prod/pools; do touch "$d/essai" 2> /dev/null && echo "$d"; done' \
        | paste -s -d ' ' -)"
    verifier "$service : utilisateur, capacités et nouveaux privilèges" \
        'Uid:10001100011000110001 CapPrm:0000000000000000 CapEff:0000000000000000 CapBnd:0000000000000000 NoNewPrivs:1' \
        "$(dc exec -T "$service" grep -E '^(Uid|CapPrm|CapEff|CapBnd|NoNewPrivs):' /proc/1/status | tr -d '\t' | paste -s -d ' ' -)"
done

echo '== Saisie, comptée par le worker'
# Le plus grand montant ou presque : sept chiffres ne peuvent pas apparaître par hasard dans un journal.
montant='98765,43' centimes=9876543 libelle='Achat de Zéphyrine'
jour="$(sql "SELECT (now() AT TIME ZONE 'Europe/Paris')::date")"
mois="${jour%-*}"
origine=https://autre.example ajouter "$montant" "$jour" "$libelle"
verifier 'formulaire envoyé par un autre site' '422, 0 dépense' "$statut, $(sql 'SELECT count(*) FROM expense') dépense"
ajouter "$montant" "$jour" "$libelle"
verifier 'formulaire envoyé par le site' "303 /depenses/$mois" "$statut $(entete Location)"
attendre 'le worker a compté la saisie' 15 rapport_a_jour "$mois" "$centimes"
demander "/rapports/$mois"
contient 'page du rapport' '<td class="amount">98 765,43 €</td>' "$(page)"

echo '== Hôte étranger'
# Un site malveillant fait pointer son nom vers 127.0.0.1 : son Origin est alors identique à l'hôte.
pirate=(--header 'Host: pirate.example:8080')
demander "/depenses/$mois" "${pirate[@]}"
verifier 'lecture par un hôte étranger' 400 "$statut"
! grep -q "$libelle" "$dossier/corps" || echec 'un hôte étranger lit les dépenses'
origine=http://pirate.example:8080 ajouter 1 "$jour" 'Pirate' "${pirate[@]}"
verifier 'envoi par un hôte étranger, Origin identique' '400, 1 dépense' "$statut, $(sql 'SELECT count(*) FROM expense') dépense"
# Assez de demandes pour passer par tous les processus : chacun garde l'application en mémoire.
verifier 'chaque processus refuse' '100 400' "$(curl --silent --parallel --output /dev/null --write-out '%{http_code}\n' \
    "${pirate[@]}" "$site/depenses/$mois?[1-100]" | sort | uniq -c | xargs)"
demander "/depenses/$mois" --header "Host: localhost:${site##*:}"
verifier 'localhost est accepté' 200 "$statut"

echo '== Mémoire et arrêt du worker'
# Au-delà de la limite de PHP, le worker s'arrêterait sur une erreur, au milieu d'un calcul.
limites="$(dc exec -T worker php -r '
    preg_match("/--memory-limit=(\w+)/", strtr((string) file_get_contents("/proc/1/cmdline"), "\0", " "), $worker);
    echo ini_parse_quantity($worker[1]) < ini_parse_quantity(ini_get("memory_limit")) ? "avant PHP" : "trop tard", " : $worker[1], ", ini_get("memory_limit");')"
verifier 'le worker s’arrête avant de manquer de mémoire' 'avant PHP : 96M, 128M' "$limites"
ouvrier="$(dc ps -q worker)"
debut=$SECONDS
docker stop "$ouvrier" > /dev/null
duree=$((SECONDS - debut))
# Sans pcntl, il n'entendrait pas la demande : Docker le tuerait après 30 s, avec le code 137.
[ "$duree" -lt 5 ] || echec 'le worker tarde à s’arrêter' "durée : $duree s"
verifier 'le worker s’arrête de lui-même' 'exited 0' "$(docker inspect --format '{{.State.Status}} {{.State.ExitCode}}' "$ouvrier")"
echo "OK : arrêté en $duree s"

echo '== Conteneurs recréés, derrière un proxy en https'
dc logs --no-color > "$dossier/journaux"
avant="$(dc ps -q app)"
export SITE_URL=https://depenses.example SYMFONY_TRUSTED_PROXIES=private_ranges
demarrer --force-recreate
[ "$avant" != "$(dc ps -q app)" ] || echec 'le conteneur n’a pas été recréé'
demander "/depenses/$mois"
contient 'la dépense est toujours là' "$libelle" "$(cat "$dossier/corps")"
proxy=(--header 'Host: depenses.example' --header 'X-Forwarded-Proto: https')
# La même adresse en http n'est plus celle du site.
origine=http://depenses.example ajouter 1 "$jour" 'Par le proxy' "${proxy[@]}"
verifier 'formulaire envoyé en http' 422 "$statut"
origine=https://depenses.example ajouter 1 "$jour" 'Par le proxy' "${proxy[@]}"
verifier 'formulaire envoyé en https' 303 "$statut"
# Une page piégée peut annoncer le bon hôte dans X-Forwarded-Host : c'est toujours Host qui compte.
deguise=(--header 'Host: pirate.example' --header 'X-Forwarded-Proto: https' --header 'X-Forwarded-Host: depenses.example')
origine=https://pirate.example ajouter 1 "$jour" 'Pirate' "${deguise[@]}" --header 'Sec-Fetch-Site: same-origin'
verifier 'envoi par un hôte étranger déguisé' '400, 2 dépense' "$statut, $(sql 'SELECT count(*) FROM expense') dépense"
demander "/depenses/$mois" "${deguise[@]}"
verifier 'lecture par un hôte étranger déguisé' 400 "$statut"
demander "/depenses/$mois" "${proxy[@]}" --header 'X-Forwarded-Host: pirate.example'
verifier 'X-Forwarded-Host étranger ignoré' 200 "$statut"
# Une barre finale en trop : la redirection est une adresse complète.
demander "/depenses/$mois/" "${proxy[@]}" --header 'X-Forwarded-Host: pirate.example'
verifier 'l’adresse générée garde l’hôte du site' "https://depenses.example/depenses/$mois" "$(entete Location)"
attendre 'le nouveau worker a compté la saisie' 15 rapport_a_jour "$mois" $((centimes + 100))

echo '== Erreurs et journaux'
demander '/inconnue?nom=Zéphyrine' --header "Referer: $site/$centimes"
page_muette 404 'Page introuvable'
# Une vraie erreur : PostgreSQL refuse la ligne, et décrit alors tout ce qu'elle contient.
sql 'ALTER TABLE expense ADD CONSTRAINT refus_essai CHECK (cents < 9000000) NOT VALID'
origine=https://depenses.example ajouter "$montant" "$jour" "$libelle" "${proxy[@]}"
page_muette 500 'Une erreur est survenue'
# La même erreur sans l'application : la requête porte elle-même les valeurs.
! sql "INSERT INTO expense VALUES (gen_random_uuid(), '$jour', 'courses', $centimes, '$libelle', 1)" 2> "$dossier/refus" \
    || echec 'la contrainte d’essai n’a rien refusé'
contient 'PostgreSQL décrit la ligne à celui qui l’envoie' "$libelle" "$(cat "$dossier/refus")"
dc stop database > /dev/null 2>&1
demander "/rapports/$mois"
page_muette 500 'Une erreur est survenue'
demander /sante/vivant
verifier 'base arrêtée : /sante/vivant' 200 "$statut"
# Dans un conteneur à part : le worker s'arrête sans sa base, et « exec » serait tué avec lui, sans rien afficher.
! dc run --rm --no-deps -T worker php bin/console messenger:stats async > "$dossier/sante" 2>&1 || echec 'base arrêtée : le contrôle du worker réussit'
contient 'base arrêtée : le contrôle de santé du worker échoue' 'SQLSTATE' "$(cat "$dossier/sante")"

dc logs --no-color >> "$dossier/journaux"
# D'abord la preuve que ces erreurs et ces requêtes sont bien dans ce qui est lu.
verifier 'journal de PostgreSQL : les deux refus' 2 "$(grep '^database' "$dossier/journaux" | grep -c 'violates check constraint "refus_essai"')"
contient 'journal de Symfony : le refus' 'refus_essai' "$(grep '^app' "$dossier/journaux" | grep '"channel":"request"' || true)"
contient 'journal de Caddy : la page inconnue, sans ses paramètres' '"uri":"/inconnue"' "$(grep '"logger":"http.log.access"' "$dossier/journaux" || true)"
for secret in phyrine "$centimes" "$montant" 98765.43 Referer '"remote_ip"' "$APP_SECRET" "$POSTGRES_PASSWORD"; do
    ! grep -qiF -- "$secret" "$dossier/journaux" || echec "« $secret » est dans les journaux" "$(grep -iF -m 1 -- "$secret" "$dossier/journaux")"
done
echo "OK : ni libellé, ni montant, ni Referer, ni adresse IP, ni secret dans $(wc -l < "$dossier/journaux" | tr -d ' ') lignes"

echo "Image vérifiée en $SECONDS s."
