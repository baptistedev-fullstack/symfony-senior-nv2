// 20 personnes ajoutent chacune 10 dépenses de 1 €, par le vrai formulaire, sur deux mois. Lancé par tests/verifier-charge.sh.
import http from 'k6/http';
import { Counter } from 'k6/metrics';

const accepted = new Counter('acceptees');
const others = new Counter('autres');
const broken = new Counter('erreurs_5xx');

const page = `${__ENV.SITE}/depenses/ajouter`;
const days = [__ENV.JOUR_1, __ENV.JOUR_2];

export const options = {
    scenarios: { saisies: { executor: 'per-vu-iterations', vus: 20, iterations: 10, maxDuration: '45s' } },
    thresholds: {
        acceptees: ['count==200'],
        autres: ['count==0'],
        erreurs_5xx: ['count==0'],
    },
};

function seen(response) {
    if (response.status >= 500) {
        broken.add(1);
    }

    return response;
}

export default function () {
    // L'identifiant vient du formulaire : le site en crée un différent à chaque affichage.
    const form = seen(http.get(page));
    const field = (name) => form.html().find(`input[name="expense[${name}]"]`).attr('value');
    if (form.status !== 200 || !field('id') || !field('_token')) {
        others.add(1);
        console.error(`formulaire absent, statut ${form.status}`);
        return;
    }

    const { status } = seen(http.post(
        page,
        {
            'expense[amount]': '1',
            // Un mois sur deux : chacun reçoit 100 saisies.
            'expense[day]': days[__ITER % 2],
            'expense[category]': 'courses',
            'expense[label]': `Personne ${__VU}, saisie ${__ITER}`,
            'expense[id]': field('id'),
            'expense[_token]': field('_token'),
        },
        { headers: { Origin: __ENV.SITE }, redirects: 0, tags: { demande: 'saisie' } },
    ));
    (status === 303 ? accepted : others).add(1);
}

export function handleSummary({ metrics }) {
    const count = (name) => metrics[name]?.values.count ?? 0;

    return {
        stdout: `${count('acceptees')} réponses 303, ${count('autres')} autre, ${count('erreurs_5xx')} erreur 5xx, maximum ${Math.round(metrics.http_req_duration.values.max)} ms\n`,
    };
}
