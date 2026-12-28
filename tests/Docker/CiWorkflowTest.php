<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Quatre règles de sécurité de la CI, et aucun contrôle oublié ni toléré. Le reste du workflow peut changer sans toucher à ce test.
 */
final class CiWorkflowTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';
    private const DIGEST = '@sha256:[0-9a-f]{64}';

    public function testPublishNeverBuildsAndChecksTheTestedImageId(): void
    {
        $publish = $this->jobs()['publish'];

        self::assertSame("github.repository == 'baptistedev-fullstack/symfony-senior-nv2' && github.event_name == 'push' && github.ref == 'refs/heads/main'", $publish['if']);
        self::assertEqualsCanonicalizing(['quality', 'docker'], $publish['needs']);
        self::assertSame('${{ steps.image.outputs.id }}', $this->jobs()['docker']['outputs']['image-id']);

        $check = null;
        foreach ($publish['steps'] as $index => $step) {
            $run = $step['run'] ?? '';
            self::assertDoesNotMatchRegularExpression('/\b(build|buildx|bake|compose|commit|import)\b/', $run);
            // Une liste fermée : ni « docker push », réservé à envoyer-image.sh, ni « docker pull » ou « docker run » d'une autre image.
            self::assertDoesNotMatchRegularExpression('/\bdocker\s+(?!(?:load|tag|login|logout|image inspect)\s)/', $run);
            self::assertStringNotContainsString('build-push-action', $step['uses'] ?? '');
            if (str_contains($run, 'docker load')) {
                $check = $index;
            } elseif (str_contains($run, 'envoyer-image.sh')) {
                self::assertNotNull($check, 'L’image est vérifiée avant d’être envoyée.');
            }
        }
        self::assertNotNull($check);
        self::assertArrayNotHasKey('if', $publish['steps'][$check]);
        self::assertArrayNotHasKey('continue-on-error', $publish['steps'][$check]);
        self::assertSame('${{ needs.docker.outputs.image-id }}', $publish['steps'][$check]['env']['TESTED_ID']);

        $tested = 'sha256:'.str_repeat('a', 64);
        self::assertSame(0, $this->runCheck($publish['steps'][$check]['run'], $tested, $tested));
        self::assertNotSame(0, $this->runCheck($publish['steps'][$check]['run'], $tested, 'sha256:'.str_repeat('b', 64)), 'Une autre image.');
        self::assertNotSame(0, $this->runCheck($publish['steps'][$check]['run'], '', ''), 'Aucun identifiant.');
    }

    public function testOnlyPublishCanWritePackages(): void
    {
        // Un autre fichier aurait ses propres droits.
        self::assertSame(['ci.yml'], array_values(array_diff(scandir(self::ROOT.'/.github/workflows') ?: [], ['.', '..'])));
        self::assertSame(['contents' => 'read'], $this->workflow()['permissions']);

        $permissions = array_map(static fn (array $job): mixed => $job['permissions'] ?? null, $this->jobs());
        self::assertSame(['contents' => 'read', 'packages' => 'write'], $permissions['publish']);
        unset($permissions['publish']);
        self::assertSame([], array_filter($permissions, static fn (mixed $own): bool => null !== $own), 'Les autres jobs gardent les droits du workflow.');
    }

    public function testEveryActionAndImageIsPinned(): void
    {
        preg_match_all('/^\s*(?:- )?uses:\s*(.+)$/m', $this->read('.github/workflows/ci.yml'), $actions);
        self::assertNotEmpty($actions[1]);
        foreach ($actions[1] as $action) {
            self::assertMatchesRegularExpression('/^[\w.\/-]+@[0-9a-f]{40} # v\d+\.\d+\.\d+$/', $action);
        }

        $images = [];
        foreach ($this->jobs() as $job) {
            $images[] = $job['container']['image'] ?? $job['container'] ?? null;
            array_push($images, ...array_column($job['services'] ?? [], 'image'));
        }
        foreach (['compose.yaml', 'compose.prod.yaml'] as $file) {
            array_push($images, ...array_column(Yaml::parseFile(self::ROOT.'/'.$file)['services'], 'image'));
        }
        $dockerfile = $this->read('Dockerfile');
        preg_match_all('/^#\s*syntax\s*=\s*(\S+)/mi', $dockerfile, $frontends);
        preg_match_all('/^FROM (?:--\S+ )*(\S+)/m', $dockerfile, $bases);
        preg_match_all('/ AS (\S+)$/m', $dockerfile, $stages);
        array_push($images, ...$frontends[1], ...array_diff($bases[1], $stages[1]));
        foreach (glob(self::ROOT.'/tests/*.sh') ?: [] as $script) {
            array_push($images, ...$this->imagesOf((string) file_get_contents($script)));
        }
        foreach ($this->jobs() as $job) {
            foreach ($job['steps'] as $step) {
                array_push($images, ...$this->imagesOf($step['run'] ?? ''));
            }
        }

        // Les images construites ici n'ont pas d'empreinte connue d'avance.
        $external = array_filter($images, static fn (?string $image): bool => null !== $image && 'senior-nv2-dev' !== $image && !str_starts_with($image, '${IMAGE:-'));
        self::assertGreaterThanOrEqual(6, \count($external), 'Base, PostgreSQL deux fois, k6, Trivy et registre.');
        foreach ($external as $image) {
            self::assertMatchesRegularExpression('/'.self::DIGEST.'$/', $image);
        }
    }

    public function testEveryScanExceptionHasAReasonAndAnEndDate(): void
    {
        $sections = Yaml::parseFile(self::ROOT.'/.trivyignore.yaml', Yaml::PARSE_DATETIME);
        self::assertIsArray($sections);
        self::assertArrayHasKey('vulnerabilities', $sections);

        $latest = new \DateTimeImmutable('today +30 days', new \DateTimeZone('UTC'));
        foreach ($sections as $section => $exceptions) {
            foreach ($exceptions as $exception) {
                $name = $section.' : '.($exception['id'] ?? '?');
                self::assertNotSame('', trim($exception['statement'] ?? ''), "$name : la raison manque.");
                self::assertInstanceOf(\DateTimeInterface::class, $exception['expired_at'] ?? null, "$name : la date de fin manque.");
                self::assertLessThanOrEqual($latest, $exception['expired_at'], "$name : 30 jours au plus.");
            }
        }
    }

    public function testNoJobCanBeSkippedOrForgiven(): void
    {
        foreach ($this->jobs() as $name => $job) {
            // « needs » laisserait publier après un job en échec mais toléré.
            self::assertArrayNotHasKey('continue-on-error', $job, $name);
            // La condition de publish est contrôlée plus haut, à la lettre.
            if ('publish' !== $name) {
                self::assertArrayNotHasKey('if', $job, $name);
            }
        }
    }

    /**
     * Les étapes sont lancées avec de faux outils, qui notent les scripts demandés : un nom écrit sans être lancé ne compte pas.
     * Puis chaque script échoue à son tour : son étape doit échouer, avec tous les journaux.
     */
    public function testEveryControlRunsAndItsFailureFailsItsStep(): void
    {
        $expected = array_map(static fn (string $script): string => 'tests/'.basename($script), glob(self::ROOT.'/tests/verifier-*.sh') ?: []);
        self::assertNotEmpty($expected);
        array_push($expected, 'tests/scanner-image.sh', 'tests/verifier-couverture.php');

        $called = [];
        $thresholds = [];
        foreach ($this->jobs() as $job) {
            foreach ($job['steps'] as $step) {
                if (1 !== preg_match('#tests/(verifier-|scanner-image)#', $step['run'] ?? '')) {
                    continue;
                }
                self::assertArrayNotHasKey('if', $step);
                self::assertArrayNotHasKey('continue-on-error', $step);

                [$code, $output, $calls] = $this->runStep($step['run']);
                self::assertSame(0, $code, $output);
                foreach ($calls as $call) {
                    if (1 === preg_match('#tests/[\w-]+\.(?:sh|php)#', $call, $script)) {
                        $called[] = $script[0];
                        [$code, $output] = $this->runStep($step['run'], $script[0]);
                        self::assertNotSame(0, $code, $script[0].' échoue, et son étape réussit.');
                        foreach ($calls as $journal) {
                            self::assertStringContainsString("journal de $journal", $output, $script[0].' échoue : un journal manque.');
                        }
                    }
                    if (1 === preg_match('#\bphp tests/verifier-couverture\.php \S+ (\d+)$#', $call, $threshold)) {
                        $thresholds[] = (int) $threshold[1];
                    }
                }
            }
        }

        self::assertSame([], array_values(array_diff($expected, $called)), 'Contrôles que la CI ne lance pas.');
        self::assertNotEmpty($thresholds, 'La couverture n’a pas de seuil.');
        self::assertGreaterThanOrEqual(90, min($thresholds));
    }

    /**
     * Lance une étape où « bash » et « docker » ne font que noter leurs arguments, et échouent pour le script $failing.
     *
     * @return array{int, string, list<string>} code, sortie, appels
     */
    private function runStep(string $script, string $failing = ''): array
    {
        $folder = sys_get_temp_dir().'/ci-'.bin2hex(random_bytes(6));
        mkdir($folder);
        $fakes = <<<'BASH'
            noter() { printf '%s\n' "$*" >> "$RUNNER_TEMP/appels"; echo "journal de $*"; [[ -z "$FAILING" || "$*" != *"$FAILING"* ]]; }
            bash() { noter "$@"; }
            docker() { noter "$@"; }
            # Le vrai « timeout » lancerait le vrai bash : options et durée sont retirées.
            timeout() { while [[ "$1" == -* ]]; do shift; done; shift; "$@"; }

            BASH;
        $process = new Process(['bash', '-eo', 'pipefail', '-c', $fakes.$script], env: ['RUNNER_TEMP' => $folder, 'FAILING' => $failing]);
        try {
            $code = $process->run();
            $calls = is_file($folder.'/appels') ? file_get_contents($folder.'/appels') : '';

            return [$code, $process->getOutput().$process->getErrorOutput(), array_values(array_filter(explode("\n", (string) $calls)))];
        } finally {
            array_map(unlink(...), glob($folder.'/*') ?: []);
            rmdir($folder);
        }
    }

    /**
     * Les images qu'un script nomme lui-même : après « docker run », « create » ou « pull », après « lancer » (tests/commun.sh), et
     * après FROM dans un Dockerfile écrit par le script. Une variable est remplacée par ses valeurs écrites dans le même script.
     *
     * @return list<string>
     */
    private function imagesOf(string $script): array
    {
        $script = (string) preg_replace(['/(?:^|\s)#\s.*$/m', '/\\\\\n/'], ['', ' '], $script);
        $word = '(?:"(?:\\\\.|[^"\\\\])*"|\'[^\']*\'|[^\s"\'])+';
        // Une option inconnue avec une valeur ferait prendre cette valeur pour l'image : le test échoue, et on complète la liste.
        $option = '(?:-e|-p|--name|--network|--user|--volume|--entrypoint)[ \t]+'.$word.'|-'.$word.'|"\$@"|"\$\{\w+\[@\]\}"';
        preg_match_all('/\b(?:docker\s+(?:run|create|pull)|lancer)[ \t]+(?:(?:'.$option.')[ \t]+)*+('.$word.')/', $script, $commands);
        preg_match_all('/(?:^|["\'])FROM\s+([^\s\\\\"\']+)/m', $script, $bases);

        $images = [];
        foreach ([...$commands[1], ...array_diff($bases[1], ['%s'])] as $image) {
            $image = trim($image, '"\'');
            if (1 === preg_match('/^\$\{?(\w+)\}?$/', $image, $variable)) {
                preg_match_all('/\b'.$variable[1].'=["\']?([^\s"\']+)/', $script, $values);
                array_push($images, ...$values[1]);
            } else {
                $images[] = $image;
            }
        }

        // Une valeur qui contient une variable vient d'un argument, ou désigne une image construite par le script.
        return array_values(array_filter($images, static fn (string $image): bool => !str_contains($image, '$')));
    }

    /** Lance l'étape avec un faux Docker, dont l'image chargée a l'identifiant $loaded. */
    private function runCheck(string $script, string $tested, string $loaded): int
    {
        $docker = 'docker() { [ "$1" != image ] || printf "%s\n" "$LOADED_ID"; }'."\n";
        $process = new Process(['bash', '-eo', 'pipefail', '-c', $docker.$script], env: [
            'TESTED_ID' => $tested,
            'LOADED_ID' => $loaded,
            'IMAGE' => 'registre.example/image',
            'GITHUB_SHA' => str_repeat('c', 40),
            'RUNNER_TEMP' => '/inexistant',
        ]);

        return $process->run();
    }

    /** @return array<string, mixed> */
    private function workflow(): array
    {
        return Yaml::parse($this->read('.github/workflows/ci.yml'));
    }

    /** @return array<string, array<string, mixed>> */
    private function jobs(): array
    {
        return $this->workflow()['jobs'];
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT.'/'.$path);
    }
}
