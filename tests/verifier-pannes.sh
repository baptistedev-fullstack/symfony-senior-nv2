#!/usr/bin/env bash
# Usage : bash tests/verifier-pannes.sh <image>
# Le worker arrêté, arrêté pendant un calcul, puis tué : aucune saisie n'est perdue, et la page ne ment jamais.
# Dure plus d'une minute : le délai de reprise est celui de l'image, pas une valeur raccourcie.
cd "$(dirname "$0")/.."
source tests/commun.sh
preparer senior-nv2-pannes "${1:-}"

retard='Une saisie récente n’est pas encore comptée'
# Environ 70 secondes : 60 pour que la file redonne le message, 10 pour qu'un worker inactif se réveille.
limite=75

age_atteint() { # secondes écoulées depuis que le worker tué a pris le message
    [ "$(sql "SELECT clock_timestamp() - '$pris'::timestamptz >= interval '$1 seconds'")" = t ]
}

# SHARE laisse lire « report » et arrête le worker juste avant d'y écrire, son calcul déjà fait.
retenir_le_calcul() { # montant, libellé de la saisie à calculer
    sql "SET application_name = 'retenue'; BEGIN; LOCK TABLE report IN SHARE MODE; SELECT pg_sleep(60)" > /dev/null 2>&1 &
    retenue=$!
    attendre 'le verrou SQL est posé' 10 retenue_posee
    ajouter "$1" "$jour" "$2"
    verifier 'saisie pendant un calcul retenu' 303 "$statut"
    attendre 'le calcul est commencé et retenu' 10 calcul_retenu
}

rendre_le_calcul() {
    sql "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = 'retenue'" > /dev/null
    wait "$retenue" || true
}

retenue_posee() {
    [ "$(sql "SELECT count(*) FROM pg_locks JOIN pg_stat_activity USING (pid)
        WHERE application_name = 'retenue' AND granted AND relation = 'report'::regclass")" = 1 ]
}

calcul_retenu() { # un worker attend d'écrire dans « report »
    [ "$(sql "SELECT count(*) FROM pg_locks WHERE NOT granted AND relation = 'report'::regclass")" = 1 ]
}

verrou_du_mois() { # nombre de calculs qui tiennent ou attendent le verrou d'un mois
    sql "SELECT count(*) FROM pg_locks WHERE locktype = 'advisory'"
}

mois_libre() {
    [ "$(verrou_du_mois)" = 0 ]
}

sans_retard() { # description
    [ "$(page | grep -c "$retard")" = 0 ] || echec "$1 : la page annonce un retard qui n’existe pas"
}

rapport_en_retard() { # description, total encore affiché
    demander "/rapports/$mois"
    contient "$1 : la page l’annonce" "$retard" "$(page)"
    contient "$1 : l’ancien rapport est entier" "<td class=\"amount\">$2</td>" "$(page)"
}

demarrer
jour="$(sql "SELECT (now() AT TIME ZONE 'Europe/Paris')::date")"
mois="${jour%-*}"
echo "Site et worker prêts en $SECONDS s."

echo '== Worker arrêté'
ajouter 10 "$jour" 'Avant la panne'
verifier 'première saisie' 303 "$statut"
attendre 'première saisie comptée' 15 rapport_a_jour "$mois" 1000
demander "/rapports/$mois"
# Sans cette preuve, l'avis cherché plus bas pourrait être toujours affiché.
contient 'le rapport est à jour' 'à jour' "$(page)"
sans_retard 'première saisie'
dc stop worker > /dev/null 2>&1
ajouter 20 "$jour" 'Worker arrêté'
verifier 'saisie sans worker' 303 "$statut"
demander "/depenses/$mois"
contient 'elle est dans la liste' 'Worker arrêté' "$(page)"
rapport_en_retard 'worker arrêté' '10,00 €'
dc start worker > /dev/null 2>&1
attendre 'le redémarrage rattrape la saisie' 15 rapport_a_jour "$mois" 3000

echo '== Worker arrêté pendant un calcul'
retenir_le_calcul 5 'Arrêt pendant le calcul'
ouvrier="$(dc ps -q worker)"
docker stop "$ouvrier" > /dev/null &
arret=$!
# Plus long que le délai de certaines machines, 2 à 3 s : celui de compose.prod.yaml doit s'appliquer.
sleep 5
kill -0 "$arret" 2> /dev/null || echec 'l’arrêt n’a pas attendu la fin du calcul'
verifier 'le worker finit son calcul' running "$(docker inspect --format '{{.State.Status}}' "$ouvrier")"
rendre_le_calcul
wait "$arret"
verifier 'le worker s’arrête de lui-même' 'exited 0' "$(docker inspect --format '{{.State.Status}} {{.State.ExitCode}}' "$ouvrier")"
# Aucun autre worker ne tourne : c'est bien lui qui a fini.
rapport_a_jour "$mois" 3500 || echec 'le calcul en cours est perdu'
file_vide || echec 'le message fini est encore dans la file'
echo 'OK : le calcul en cours est fini, et son message retiré de la file'
dc start worker > /dev/null 2>&1

echo '== Worker tué en plein calcul'
retenir_le_calcul 25 'Worker tué'
pris="$(sql "SELECT delivered_at || '+00' FROM messenger_messages WHERE queue_name = 'default'")"
[ -n "$pris" ] || echec 'aucun message n’est en cours'
tue="$(dc ps -q worker)"
docker kill --signal KILL "$tue" > /dev/null
verifier 'le worker est mort' 'exited 137' "$(docker inspect --format '{{.State.Status}} {{.State.ExitCode}}' "$tue")"
verifier 'PostgreSQL garde le verrou du mois tant que le calcul est retenu' 1 "$(verrou_du_mois)"
rendre_le_calcul
attendre 'le verrou du mois est rendu' 10 mois_libre
rapport_en_retard 'worker tué' '35,00 €'

# Un worker inactif regarde la file à son démarrage, puis à chaque réveil. Démarré 24 s après la prise du message, il la
# regarde vers 65 s avec un réveil toutes les 10 s, et vers 85 s avec celui de Symfony, une minute : un réglage perdu
# est toujours vu, sans dépendre du hasard.
attendre 'le second worker peut démarrer' 40 age_atteint 24
dc run -d --no-deps worker > /dev/null 2>&1
# 24 s sont déjà passées ; le délai exact est contrôlé juste après, en base.
attendre 'un second worker reprend le message' $((limite - 20)) rapport_a_jour "$mois" 6000
repris="$(sql "SELECT extract(epoch FROM computed_at - '$pris'::timestamptz)::int FROM report")"
# Avant 60 s, ce ne serait pas une reprise : le premier worker aurait fini.
[ "$repris" -ge 59 ] && [ "$repris" -le "$limite" ] || echec "reprise après $repris s" "attendu : de 59 à $limite s"
echo "OK : repris par un second worker $repris s après la prise du message"
verifier 'le worker tué n’a pas été relancé' exited "$(docker inspect --format '{{.State.Status}}' "$tue")"
demander "/rapports/$mois"
contient 'le rapport compte tout' '<td class="amount">60,00 €</td>' "$(page)"
sans_retard 'après la reprise'
attendre 'plus aucun message, ni en attente ni en échec' 5 file_vide

echo "Pannes vérifiées en $SECONDS s."
