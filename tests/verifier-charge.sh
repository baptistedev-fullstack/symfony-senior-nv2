#!/usr/bin/env bash
# Usage : bash tests/verifier-charge.sh <image>
# 200 saisies de 1 € par 20 personnes à la fois, sur deux mois, avec deux workers : aucune erreur, et des totaux exacts.
cd "$(dirname "$0")/.."
source tests/commun.sh
preparer senior-nv2-charge "${1:-}"
# k6 joint le site par le nom de son service, dans le réseau de Compose : c'est alors l'hôte du site.
export SITE_URL=http://app:8080

# grafana/k6:2.4.0
k6='grafana/k6@sha256:3d8e5c7f1d53ec59408c2ffbd9943602a0985ffcbd4a2430ec00f3ffca89796e'

journal_contient() { # texte : nombre de lignes du journal de PostgreSQL
    dc logs --no-color database | grep -cF -- "$1" || true
}

# Une machine neuve n'a pas encore l'image.
docker image inspect "$k6" > /dev/null 2>&1 || docker pull --quiet "$k6" || echec 'l’image de k6 n’a pas pu être téléchargée'

demarrer --scale worker=2
verifier 'workers en marche' 2 "$(dc ps -q --status running worker | wc -l | tr -d ' ')"
echo "Site et workers prêts en $SECONDS s."

jour_1="$(sql "SELECT (now() AT TIME ZONE 'Europe/Paris')::date")"
jour_2="$(sql "SELECT (date_trunc('month', date '$jour_1') - interval '1 day')::date")"
lancer -i --network "${projet}_default" -e "SITE=$SITE_URL" -e "JOUR_1=$jour_1" -e "JOUR_2=$jour_2" "$k6" run --quiet - \
    < tests/charge/saisies.js > "$dossier/k6" 2>&1 \
    || echec 'k6' "$(tail -n 5 "$dossier/k6")" "interblocages : $(journal_contient 'deadlock detected')"
echo "OK : k6 : $(tail -n 1 "$dossier/k6")"

debut=$SECONDS
attendre 'file vide et aucun message en échec, en 30 s au plus' 30 file_vide
echo "File vidée $((SECONDS - debut)) s après la dernière saisie."
# Sans les 200 messages passés par elle, une file vide ne prouverait rien. Un message retenté en ajouterait un.
verifier 'messages passés par la file' 200 "$(sql "SELECT pg_sequence_last_value(pg_get_serial_sequence('messenger_messages', 'id'))")"
verifier 'rapports : révision et total de chaque mois' "${jour_2%-*} 100 10000, ${jour_1%-*} 100 10000" \
    "$(sql "SELECT string_agg(to_char(month, 'YYYY-MM') || ' ' || revision || ' ' || cents, ', ' ORDER BY month)
        FROM report JOIN (SELECT month, sum(cents) AS cents FROM report_line GROUP BY month) l USING (month)")"
for mois in "${jour_1%-*}" "${jour_2%-*}"; do
    demander "/rapports/$mois"
    contient "page du rapport de $mois" '<td class="amount">100,00 €</td>' "$(page)"
    contient "page du rapport de $mois" 'à jour' "$(page)"
done

# D'abord la preuve qu'une erreur SQL se lit bien dans ce journal.
! sql 'SELECT 1/0' > /dev/null 2>&1 || echec 'la division par zéro devait échouer'
verifier 'erreur témoin dans le journal de PostgreSQL' 1 "$(journal_contient 'division by zero')"
verifier 'interblocages dans le journal de PostgreSQL' 0 "$(journal_contient 'deadlock detected')"

echo "Charge vérifiée en $SECONDS s."
