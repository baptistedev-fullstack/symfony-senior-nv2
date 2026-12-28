#!/usr/bin/env bash
# Usage : bash tests/mesure/mesurer.sh
# Compare le rapport par projection, par GROUP BY et par vue matérialisée. Lancé à la main, dans une base jetable.
# Écrit un tableau Markdown ; le résultat dépend de la machine, il n'est donc pas un test.
cd "$(dirname "$0")/../.."
source tests/commun.sh
ouvrir senior-nv2-mesure compose.yaml

# Les vraies tables, avec leurs index.
dc run --rm app php bin/console doctrine:migrations:migrate --no-interaction > "$dossier/migrations" 2>&1 \
    || echec 'les migrations ne passent pas' "$(tail -n 15 "$dossier/migrations")"

for depenses in 1000 100000 1000000; do
    docker compose -p "$projet" -f "$fichier" exec -T database psql -U app -d app -q -v "depenses=$depenses" \
        < tests/mesure/mesure.sql >> "$dossier/lignes" 2> "$dossier/erreurs" \
        || echec "$depenses dépenses" "$(cat "$dossier/erreurs")"
done
verifier 'lignes mesurées' 3 "$(grep -c '^| .* ms |$' "$dossier/lignes")" >&2

case "$(uname -s)" in
    Darwin) puce="$(sysctl -n machdep.cpu.brand_string)" ;;
    *) puce="$(sed -n 's/^model name[^:]*: //p' /proc/cpuinfo | head -n 1)" ;;
esac
echo '| Dépenses | Page du mois, `GROUP BY` | Page du mois, projection | Page de l’année, `GROUP BY` | Page de l’année, projection | Recalcul d’un mois | `REFRESH` de la vue |'
echo '|---|---|---|---|---|---|---|'
cat "$dossier/lignes"
echo
docker="$(docker info --format '{{.NCPU}} {{.MemTotal}} {{.ServerVersion}}' | awk '{ printf "Docker %s avec %d processeurs et %.1f Go", $3, $1, $2 / 1e9 }')"
echo "Le $(date +%Y-%m-%d), ${puce:-processeur inconnu}, $docker," \
    "PostgreSQL $(sql 'SHOW server_version'). Médiane de cinq, dans PostgreSQL seul : ni réseau ni PHP." \
    'La projection est la vraie requête de la page, état des rapports compris. La page du mois lit aussi le mois précédent.'
