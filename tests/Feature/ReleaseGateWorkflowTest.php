<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * docker.yml and cpanel-release.yml publish a tag only after the check runs
 * named in .github/release-required-checks.txt have passed on its commit.
 * The gate matches check runs by name, so a renamed job would leave it
 * waiting on a check that never comes; these tests fail first.
 */
class ReleaseGateWorkflowTest extends TestCase
{
    private const CHECKS_FILE = '.github/release-required-checks.txt';

    private const TEST_WORKFLOWS = ['.github/workflows/tests.yml', '.github/workflows/e2e.yml'];

    public function test_every_required_check_is_produced_by_a_blocking_job_that_runs_on_main(): void
    {
        $required = $this->requiredChecks();
        $this->assertNotSame([], $required);

        $produced = $this->producedChecks();
        foreach ($required as $name) {
            $this->assertArrayHasKey($name, $produced, "No job in tests.yml or e2e.yml produces the required check '{$name}'.");
            $this->assertFalse($produced[$name]['soft'], "Required check '{$name}' comes from a job marked continue-on-error.");
            $this->assertTrue($produced[$name]['on_main'], "Required check '{$name}' does not run on pushes to main, so a tag's commit never gets it.");
        }
    }

    public function test_required_checks_are_never_skipped_by_an_event(): void
    {
        // A scheduled run of tests.yml used to add a newer, skipped `phpunit`
        // check run to main's commit, which the gate reads as a failure.
        foreach (self::TEST_WORKFLOWS as $file) {
            $workflow = $this->workflow($file);
            $triggers = $workflow['on'] ?? $workflow[true] ?? [];
            $this->assertArrayNotHasKey('schedule', (array) $triggers, "{$file} must not run on a schedule.");

            foreach ($workflow['jobs'] as $id => $job) {
                $this->assertStringNotContainsString('github.event_name', (string) ($job['if'] ?? ''), "{$file}: job {$id} is skipped for some events.");
            }
        }

        $audit = $this->workflow('.github/workflows/dependency-audit.yml');
        $this->assertArrayHasKey('schedule', $audit['on'] ?? $audit[true]);
        $this->assertSame([], array_values(array_intersect(array_keys($audit['jobs']), $this->requiredChecks())));
    }

    public function test_the_gate_takes_the_newest_run_that_was_not_skipped(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Runs the script with bash and jq; covered on the Linux CI runners.');
        }

        $dir = storage_path('app/testing/gate_'.uniqid());
        mkdir($dir, 0777, true);
        // Trailing spaces and a CRLF: names are trimmed like the test trims them.
        file_put_contents($dir.'/checks.txt', "# comment\r\nphpunit  \r\ne2e\n");

        $gate = function (array $runs) use ($dir): Process {
            $pages = array_map(fn (array $page) => json_encode(['check_runs' => array_map(fn (array $run) => [
                'id' => $run[0], 'name' => $run[1], 'status' => $run[2], 'conclusion' => $run[3],
                'app' => ['slug' => $run[4] ?? 'github-actions'],
            ], $page)]), $runs);
            file_put_contents($dir.'/runs.json', implode("\n", $pages)."\n");
            $process = new Process(['bash', base_path('.github/scripts/wait-for-checks.sh'), $dir.'/checks.txt'], null, [
                'REPO' => 'owner/name', 'SHA' => 'abc', 'WAIT_TIMEOUT' => '0', 'CHECK_RUNS_FILE' => $dir.'/runs.json',
            ]);
            $process->run();

            return $process;
        };

        try {
            // Both green.
            $this->assertSame(0, $gate([[[1, 'phpunit', 'completed', 'success'], [2, 'e2e', 'completed', 'success']]])->getExitCode());

            // A newer skipped run (another event) does not hide the green one;
            // pages are read across --paginate output.
            $this->assertSame(0, $gate([
                [[1, 'phpunit', 'completed', 'success'], [2, 'e2e', 'completed', 'success']],
                [[9, 'phpunit', 'completed', 'skipped', 'github-actions']],
            ])->getExitCode());

            // Only skipped runs: fails, skipped is never accepted on its own.
            $only = $gate([[[1, 'phpunit', 'completed', 'skipped'], [2, 'e2e', 'completed', 'success']]]);
            $this->assertSame(1, $only->getExitCode());
            $this->assertStringContainsString("'phpunit' concluded 'skipped'", $only->getOutput());

            // A re-run that passed supersedes the failed attempt; the reverse fails.
            $this->assertSame(0, $gate([[[1, 'phpunit', 'completed', 'failure'], [5, 'phpunit', 'completed', 'success'], [2, 'e2e', 'completed', 'success']]])->getExitCode());
            $this->assertSame(1, $gate([[[5, 'phpunit', 'completed', 'failure'], [1, 'phpunit', 'completed', 'success'], [2, 'e2e', 'completed', 'success']]])->getExitCode());

            // Another app's same-named green check does not count.
            $other = $gate([[[1, 'phpunit', 'completed', 'success', 'some-other-app'], [2, 'e2e', 'completed', 'success']]]);
            $this->assertSame(1, $other->getExitCode());
            $this->assertStringContainsString('phpunit (not started)', $other->getOutput());

            // Unfinished or missing at the deadline fails.
            $this->assertSame(1, $gate([[[1, 'phpunit', 'in_progress', null], [2, 'e2e', 'completed', 'success']]])->getExitCode());
            $this->assertSame(1, $gate([[]])->getExitCode());
        } finally {
            array_map('unlink', glob($dir.'/*'));
            rmdir($dir);
        }
    }

    public function test_non_blocking_jobs_never_gate_a_release(): void
    {
        $soft = array_keys(array_filter($this->producedChecks(), fn (array $check) => $check['soft']));

        foreach (['phpunit (mariadb-11.4)', 'phpunit (php 8.5)', 'larastan', 'upgrade from the previous release'] as $name) {
            $this->assertContains($name, $soft, "{$name} should be a non-blocking job.");
        }
        $this->assertSame([], array_values(array_intersect($soft, $this->requiredChecks())));
    }

    public function test_publishing_jobs_wait_for_the_release_gate(): void
    {
        $docker = $this->workflow('.github/workflows/docker.yml');
        $this->assertSame('release-gate', $docker['jobs']['publish']['needs']);
        $this->assertGateRunsTheScript($docker['jobs']['release-gate']);

        $cpanel = $this->workflow('.github/workflows/cpanel-release.yml');
        $this->assertSame('release-gate', $cpanel['jobs']['build']['needs']);
        $this->assertSame('build', $cpanel['jobs']['sign-and-release']['needs']);
        $this->assertGateRunsTheScript($cpanel['jobs']['release-gate']);
        // A failed gate must stop the build; only a skipped gate (pull
        // requests, dev builds) lets it run without one.
        $this->assertStringContainsString("needs.release-gate.result == 'success'", $cpanel['jobs']['build']['if']);
        $this->assertStringNotContainsString('always()', $cpanel['jobs']['build']['if']);
        $this->assertStringNotContainsString("'failure'", $cpanel['jobs']['build']['if']);
        // The gate runs whenever the release is signed and published.
        $this->assertSame($cpanel['jobs']['sign-and-release']['if'], $cpanel['jobs']['release-gate']['if']);
    }

    public function test_a_release_image_is_checked_like_a_pull_request_image_before_it_is_pushed(): void
    {
        $jobs = $this->workflow('.github/workflows/docker.yml')['jobs'];

        $checks = fn (array $job) => array_values(array_filter(
            array_map(fn (array $step) => $step['run'] ?? null, $job['steps']),
            fn (?string $run) => $run !== null && str_contains($run, '.github/scripts/image-checks.sh'),
        ));
        $this->assertContains('bash .github/scripts/image-checks.sh smoke', $checks($jobs['image']));
        $this->assertContains('bash .github/scripts/image-checks.sh installer', $checks($jobs['image']));
        $this->assertSame($checks($jobs['image']), $checks($jobs['publish']));

        $this->assertSame('bash .github/scripts/image-checks.sh record', $checks($jobs['publish'])[0]);
        $this->assertContains('bash .github/scripts/image-checks.sh verify-tags', $checks($jobs['publish']));

        // publish: one local build, then every check, then a push of that
        // very image. A second build-push step would rebuild instead.
        $steps = $jobs['publish']['steps'];
        $builds = array_keys(array_filter($steps, fn (array $step) => str_starts_with($step['uses'] ?? '', 'docker/build-push-action@')));
        $this->assertCount(1, $builds, 'publish must build once and push that build.');
        $build = $builds[0];
        $this->assertTrue($steps[$build]['with']['load']);
        $this->assertFalse($steps[$build]['with']['push']);
        $pushes = array_keys(array_filter($steps, fn (array $step) => str_contains($step['run'] ?? '', 'docker push')));
        $this->assertCount(1, $pushes);
        $push = $pushes[0];
        $this->assertStringContainsString('tested-image-id', $steps[$push]['run']);
        foreach ($steps as $index => $step) {
            if (str_contains($step['run'] ?? '', 'image-checks.sh') && ! str_contains($step['run'], ' logs')) {
                $this->assertGreaterThan($build, $index);
                $this->assertLessThan($push, $index, "{$step['name']} runs after the push.");
            }
        }
    }

    public function test_the_pushed_image_digest_gets_a_build_provenance_attestation(): void
    {
        $workflow = $this->workflow('.github/workflows/docker.yml');
        $publish = $workflow['jobs']['publish'];

        // Only the tag-only publishing job may ask for a signing token.
        $this->assertSame("startsWith(github.ref, 'refs/tags/v')", $publish['if']);
        $this->assertEquals(
            ['contents' => 'read', 'packages' => 'write', 'id-token' => 'write', 'attestations' => 'write'],
            $publish['permissions'],
        );
        foreach (['workflow' => $workflow] + $workflow['jobs'] as $name => $scope) {
            if ($name !== 'publish') {
                $this->assertArrayNotHasKey('id-token', $scope['permissions'] ?? [], "{$name} must not request id-token.");
                $this->assertArrayNotHasKey('attestations', $scope['permissions'] ?? [], "{$name} must not write attestations.");
            }
        }

        $steps = $publish['steps'];
        $pushes = array_keys(array_filter($steps, fn (array $step) => ($step['id'] ?? null) === 'push'));
        $this->assertCount(1, $pushes);
        $push = $pushes[0];
        $this->assertStringContainsString('docker push', $steps[$push]['run']);

        $attests = array_filter($steps, fn (array $step) => str_starts_with($step['uses'] ?? '', 'actions/attest-build-provenance@'));
        $this->assertCount(2, $attests, 'One attestation for GHCR, one for the Docker Hub mirror.');
        foreach ($attests as $index => $step) {
            $this->assertGreaterThan($push, $index, 'Attest what was pushed, after it is pushed.');
            $this->assertMatchesRegularExpression('/^actions\/attest-build-provenance@[0-9a-f]{40}$/', $step['uses']);
            $this->assertTrue($step['with']['push-to-registry']);
            // A storage record would need artifact-metadata: write.
            $this->assertFalse($step['with']['create-storage-record']);
        }

        [$ghcr, $hub] = array_values($attests);
        $this->assertSame('${{ env.IMAGE }}', $ghcr['with']['subject-name']);
        $this->assertSame('${{ steps.push.outputs.digest }}', $ghcr['with']['subject-digest']);
        $this->assertArrayNotHasKey('if', $ghcr);
        $this->assertSame('${{ steps.push.outputs.hub_name }}', $hub['with']['subject-name']);
        $this->assertSame('${{ steps.push.outputs.hub_digest }}', $hub['with']['subject-digest']);
        $this->assertSame("steps.push.outputs.hub_digest != ''", $hub['if']);
    }

    public function test_the_push_step_reports_the_digest_each_registry_received(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Runs the step with bash; covered on the Linux CI runners.');
        }

        $steps = $this->workflow('.github/workflows/docker.yml')['jobs']['publish']['steps'];
        $script = collect($steps)->firstWhere('id', 'push')['run'] ?? null;
        $this->assertNotNull($script, 'publish has no step with id push.');

        $dir = storage_path('app/testing/push_'.uniqid());
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/tested-image-id', "sha256:tested\n");
        // A docker that holds the tested image and answers a push as the CLI does.
        $docker = <<<'BASH'
            docker() {
              if [ "$1" = image ]; then echo sha256:tested; return 0; fi
              echo "The push refers to repository [${2%:*}]"
              case "$2" in
                ghcr.io/*) d=$(printf 'a%.0s' {1..64}) ;;
                *) d=$(printf 'b%.0s' {1..64}) ;;
              esac
              [ -n "${NO_DIGEST:-}" ] || echo "${2##*:}: digest: sha256:$d size: 856"
              [ -z "${TWO_DIGESTS:-}" ] || echo "${2##*:}: digest: sha256:$d size: 856"
            }
            BASH;

        $push = function (string $tags, array $env = []) use ($dir, $docker, $script): array {
            file_put_contents($dir.'/output', '');
            $process = new Process(['bash', '-c', $docker."\n".$script], null, $env + [
                'IMAGE' => 'ghcr.io/owner/app', 'IMAGE_TAGS' => $tags,
                'RUNNER_TEMP' => $dir, 'GITHUB_OUTPUT' => $dir.'/output',
            ]);
            $process->run();

            return [$process->getExitCode(), (string) file_get_contents($dir.'/output')];
        };

        try {
            $ghcr = 'digest=sha256:'.str_repeat('a', 64)."\n";

            [$code, $output] = $push("ghcr.io/owner/app:1.2.3\nghcr.io/owner/app:1.2");
            $this->assertSame(0, $code);
            $this->assertSame($ghcr, $output);

            foreach (['mirror/app', 'docker.io/mirror/app', 'index.docker.io/mirror/app'] as $mirror) {
                [$code, $output] = $push("ghcr.io/owner/app:1.2.3\n{$mirror}:1.2.3");
                $this->assertSame(0, $code);
                $this->assertSame($ghcr.'hub_name=docker.io/mirror/app'."\n".'hub_digest=sha256:'.str_repeat('b', 64)."\n", $output);
            }

            // No digest to attest fails the job, and so does a second one.
            foreach (['NO_DIGEST', 'TWO_DIGESTS'] as $answer) {
                [$code, $output] = $push('ghcr.io/owner/app:1.2.3', [$answer => '1']);
                $this->assertNotSame(0, $code, $answer);
                $this->assertSame('', $output, $answer);
            }
        } finally {
            array_map('unlink', glob($dir.'/*'));
            rmdir($dir);
        }
    }

    public function test_a_docker_hub_image_name_with_a_registry_host_is_refused_before_anything_is_pushed(): void
    {
        $steps = $this->workflow('.github/workflows/docker.yml')['jobs']['publish']['steps'];
        $checks = array_keys(array_filter($steps, fn (array $step) => ($step['id'] ?? null) === 'hub-name'));
        $this->assertCount(1, $checks, 'publish has no step with id hub-name.');
        $check = $steps[$checks[0]];
        $this->assertSame("vars.DOCKERHUB_IMAGE != ''", $check['if']);
        $this->assertSame('${{ vars.DOCKERHUB_IMAGE }}', $check['env']['DOCKERHUB_IMAGE']);
        // Before the logins, the build and the push.
        foreach ($steps as $index => $step) {
            if (str_starts_with($step['uses'] ?? '', 'docker/') || str_contains($step['run'] ?? '', 'docker push')) {
                $this->assertLessThan($index, $checks[0]);
            }
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Runs the step with bash; covered on the Linux CI runners.');
        }

        $run = function (string $image) use ($check): Process {
            $process = new Process(['bash', '-c', $check['run']], null, ['DOCKERHUB_IMAGE' => $image]);
            $process->run();

            return $process;
        };

        foreach (['mirror/app', 'docker.io/mirror/app', 'index.docker.io/mirror/app', 'mirror/app.web'] as $image) {
            $this->assertSame(0, $run($image)->getExitCode(), $image);
        }

        foreach (['quay.io/mirror/app', 'localhost:5000/app', 'localhost/app', 'docker.io/localhost/app', 'registry:5000/mirror/app', 'docker.io/quay.io/mirror/app'] as $image) {
            $process = $run($image);
            $this->assertNotSame(0, $process->getExitCode(), $image);
            $this->assertStringContainsString('::error::DOCKERHUB_IMAGE', $process->getOutput(), $image);
        }
    }

    public function test_image_checks_write_nothing_into_the_build_context(): void
    {
        // A file left in the checkout changes the build context: the next
        // build would miss the cache and ship the file.
        $script = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(base_path('.github/scripts/image-checks.sh')));
        preg_match_all('/(?<![0-9&])>>?[ \t]*("?)([^\s";|&)]+)/', $script, $redirects, PREG_SET_ORDER);
        $this->assertNotSame([], $redirects);
        foreach ($redirects as [$whole, , $target]) {
            if (str_starts_with($target, '&') || $target === '/dev/null' || str_starts_with($target, '/app/')) {
                continue;
            }
            $this->assertStringStartsWith('$RUNNER_TEMP/', $target, "image-checks.sh writes {$whole} outside \$RUNNER_TEMP.");
        }
        $this->assertStringContainsString("\n*.log\n", (string) file_get_contents(base_path('.dockerignore')));
    }

    public function test_latest_moves_only_when_the_tag_is_the_newest_release(): void
    {
        $jobs = $this->workflow('.github/workflows/docker.yml')['jobs'];
        $meta = fn (array $job) => collect($job['steps'])->firstWhere('id', 'meta')['with'];

        // docker/metadata-action's latest=auto moves :latest on every semver tag.
        $this->assertSame('latest=false', trim($meta($jobs['image'])['flavor']));
        $this->assertSame('latest=false', trim($meta($jobs['publish'])['flavor']));
        $this->assertStringContainsString(
            "type=raw,value=latest,enable=\${{ steps.latest.outputs.latest == 'true' }}",
            $meta($jobs['publish'])['tags'],
        );
        $this->assertStringContainsString('is-newest-release.sh', collect($jobs['publish']['steps'])->firstWhere('id', 'latest')['run']);

        // :X and :X.Y move only for the newest release of that line, so a
        // patch on an older line does not take them back (v3.2.8 after v3.3.0).
        $tags = $meta($jobs['publish'])['tags'];
        $this->assertStringContainsString("type=semver,pattern={{major}}.{{minor}},enable=\${{ steps.latest.outputs.minor == 'true' }}", $tags);
        $this->assertStringContainsString("type=semver,pattern={{major}},enable=\${{ !startsWith(github.ref, 'refs/tags/v0.') && steps.latest.outputs.major == 'true' }}", $tags);
        $run = collect($jobs['publish']['steps'])->firstWhere('id', 'latest')['run'];
        $this->assertStringContainsString('is-newest-release.sh "$GITHUB_REF_NAME" major', $run);
        $this->assertStringContainsString('is-newest-release.sh "$GITHUB_REF_NAME" minor', $run);
    }

    public function test_newest_release_ignores_older_lines_and_pre_releases(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Runs the script with bash; covered on the Linux CI runners.');
        }

        $newest = function (string $tag, array $tags, string $scope = 'all'): string {
            $process = new Process(['bash', base_path('.github/scripts/is-newest-release.sh'), $tag, $scope]);
            $process->setInput(implode("\n", array_map(fn ($t) => str_repeat('a', 40)."\trefs/tags/{$t}", $tags))."\n");
            $process->mustRun();

            return trim($process->getOutput());
        };

        $this->assertSame('false', $newest('v3.1.9', ['v3.1.8', 'v3.1.9', 'v3.2.0']));
        $this->assertSame('true', $newest('v3.2.0', ['v3.1.9', 'v3.2.0']));
        $this->assertSame('true', $newest('v3.2.10', ['v3.2.9', 'v3.2.10']));
        $this->assertSame('false', $newest('v3.3.0-rc.1', ['v3.2.0', 'v3.3.0-rc.1']));
        $this->assertSame('true', $newest('v3.2.0', ['v3.2.0', 'v3.3.0-rc.1', 'v1.0.0B-CPANEL']));
        $this->assertSame('true', $newest('v1.0.0', []));

        // Within a major or minor line.
        $tags = ['v3.2.7', 'v3.2.8', 'v3.3.0', 'v3.4.0-rc.1', 'v4.0.0'];
        $this->assertSame('false', $newest('v3.2.8', $tags));
        $this->assertSame('false', $newest('v3.2.8', $tags, 'major'));
        $this->assertSame('true', $newest('v3.2.8', $tags, 'minor'));
        $this->assertSame('true', $newest('v3.3.0', $tags, 'major'));
        $this->assertSame('false', $newest('v3.2.7', $tags, 'minor'));
        $this->assertSame('true', $newest('v4.0.0', $tags, 'major'));
        // A pre-release is never the newest of its line, nor counted above one.
        $this->assertSame('false', $newest('v3.4.0-rc.1', $tags, 'major'));
        $this->assertSame('false', $newest('v3.4.0-rc.1', $tags, 'minor'));
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function assertGateRunsTheScript(array $job): void
    {
        $this->assertSame('read', $job['permissions']['checks'] ?? null);
        $runs = implode("\n", array_column($job['steps'], 'run'));
        $this->assertStringContainsString('.github/scripts/wait-for-checks.sh '.self::CHECKS_FILE, $runs);
        $this->assertFileExists(base_path('.github/scripts/wait-for-checks.sh'));
    }

    /**
     * @return list<string>
     */
    private function requiredChecks(): array
    {
        $lines = preg_split('/\R/', (string) file_get_contents(base_path(self::CHECKS_FILE)));

        return array_values(array_filter(
            array_map('trim', $lines),
            fn (string $line) => $line !== '' && ! str_starts_with($line, '#'),
        ));
    }

    /**
     * Check-run names the test workflows produce, with whether each is
     * non-blocking and whether it runs on pushes to main.
     *
     * @return array<string, array{soft: bool, on_main: bool}>
     */
    private function producedChecks(): array
    {
        $checks = [];
        foreach (self::TEST_WORKFLOWS as $file) {
            $workflow = $this->workflow($file);
            $triggers = $workflow['on'] ?? $workflow[true] ?? [];
            $onMain = in_array('main', (array) ($triggers['push']['branches'] ?? []), true);

            foreach ($workflow['jobs'] as $id => $job) {
                $template = (string) ($job['name'] ?? $id);
                foreach ($job['strategy']['matrix']['include'] ?? [[]] as $leg) {
                    $expand = fn (string $value) => preg_replace_callback(
                        '/\$\{\{\s*matrix\.([A-Za-z0-9_-]+)\s*\}\}/',
                        fn (array $m) => array_key_exists($m[1], $leg) ? (is_bool($leg[$m[1]]) ? ($leg[$m[1]] ? 'true' : 'false') : (string) $leg[$m[1]]) : $m[0],
                        $value,
                    );
                    $name = $expand($template);
                    $this->assertStringNotContainsString('${{', $name, "{$file}: cannot work out the check name of job {$id}.");

                    $soft = $job['continue-on-error'] ?? false;
                    if (is_string($soft)) {
                        $soft = trim($expand($soft), '${} ') === 'true';
                    }

                    $checks[$name] = ['soft' => $soft === true, 'on_main' => $onMain];
                }
            }
        }

        return $checks;
    }

    /**
     * @return array<string, mixed>
     */
    private function workflow(string $file): array
    {
        return Yaml::parseFile(base_path($file));
    }
}
