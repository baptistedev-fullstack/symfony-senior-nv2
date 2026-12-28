#!/usr/bin/env bash
# Prouve que Deptrac détecte une faute : chacune est ajoutée à une copie jetable du code, jamais au dépôt.
set -euo pipefail

cd "$(dirname "$0")/.."

docker compose run --rm --no-deps -T app bash -s <<'SCRIPT'
set -euo pipefail

copie=$(mktemp -d)
trap 'rm -rf "$copie"' EXIT

preparer() {
    rm -rf "$copie/src"
    cp -r src deptrac.yaml "$copie/"
    mkdir -p "$copie/src/Application"
}

analyser() {
    vendor/bin/deptrac analyse --config-file="$copie/deptrac.yaml" --no-cache --no-progress --no-ansi \
        --fail-on-uncovered --report-uncovered 2>&1
}

classe() { # fichier, namespace, nom, classe interdite
    printf '<?php\nnamespace %s;\nfinal class %s { public function __construct(public \\%s $x) {} }\n' \
        "$2" "$3" "$4" > "$copie/src/$1"
}

refuser() { # libellé, classe interdite
    if sortie=$(analyser); then
        echo "ÉCHEC : faute non détectée, $1" >&2
        echo "$sortie" >&2
        exit 1
    fi
    # Un échec pour une autre raison (configuration cassée) ne prouverait rien.
    if ! grep -qF "${2##*\\}" <<<"$sortie"; then
        echo "ÉCHEC : Deptrac échoue sans citer ${2}, $1" >&2
        echo "$sortie" >&2
        exit 1
    fi
    echo "Détecté : $1"
}

preparer
classe Domain/Faute.php 'App\Domain' Faute 'Symfony\Component\Uid\Uuid'
refuser 'Domain utilise Symfony' 'Symfony\Component\Uid\Uuid'

preparer
printf '<?php\nnamespace App\\Application;\nfinal class CasUsage {}\n' > "$copie/src/Application/CasUsage.php"
classe Domain/Faute.php 'App\Domain' Faute 'App\Application\CasUsage'
refuser 'Domain utilise Application' 'App\Application\CasUsage'

preparer
classe Application/Faute.php 'App\Application' Faute 'Doctrine\ORM\EntityManagerInterface'
refuser 'Application utilise Doctrine' 'Doctrine\ORM\EntityManagerInterface'

preparer
if ! sortie=$(analyser); then
    echo 'ÉCHEC : Deptrac refuse le code sans faute.' >&2
    echo "$sortie" >&2
    exit 1
fi
# « Allowed 0 » voudrait dire que rien n'a été analysé.
if ! grep -qE 'Allowed +[1-9]' <<<"$sortie"; then
    echo 'ÉCHEC : Deptrac n’a rien analysé.' >&2
    echo "$sortie" >&2
    exit 1
fi
echo 'Aucune faute : Deptrac réussit.'
echo "$sortie"
SCRIPT
