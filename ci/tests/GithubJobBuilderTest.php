<?php

declare(strict_types=1);

namespace Webdevops\Build\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Webdevops\Build\DockerHub\Repository;
use Webdevops\Build\GithubJobBuilder;

use function array_filter;
use function array_keys;
use function chmod;
use function escapeshellarg;
use function exec;
use function file_put_contents;
use function getenv;
use function getmypid;
use function mkdir;
use function proc_close;
use function proc_open;
use function str_starts_with;
use function stream_get_contents;
use function sys_get_temp_dir;

#[CoversClass(GithubJobBuilder::class)]
final class GithubJobBuilderTest extends TestCase
{
    private const string ROOT = TemporaryRepository::FIXTURE;

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function jobIds(): iterable
    {
        yield 'image and tag' => ['webdevops/php-nginx:8.5-alpine', 'php-nginx_8-5-alpine'];
        yield 'upper case' => ['webdevops/PHP:8.4', 'php_8-4'];
        yield 'path' => ['webdevops/php/8.4', 'php-8-4'];
    }

    #[DataProvider('jobIds')]
    public function testJobId(string $name, string $expected): void
    {
        self::assertSame($expected, GithubJobBuilder::toJobId($name));
    }

    public function testBuildAndPublishJob(): void
    {
        $jobs = $this->jobs();

        self::assertSame(['base_alpine', 'base_alpine_publish'], array_keys($jobs));
        self::assertSame('webdevops/base:alpine (${{ matrix.arch }})', $jobs['base_alpine']['name']);
        self::assertSame(['fail-fast' => false, 'matrix' => ['include' => GithubJobBuilder::PLATFORMS]], $jobs['base_alpine']['strategy']);
        self::assertSame('${{ matrix.runner }}', $jobs['base_alpine']['runs-on']);
        self::assertArrayNotHasKey('container', $jobs['base_alpine'], 'the steps run on the runner itself');
        self::assertSame('base_alpine', $jobs['base_alpine_publish']['needs']);
        self::assertSame(['contents' => 'read', 'packages' => 'write'], $jobs['base_alpine']['permissions'], 'pushes to ghcr.io');
        self::assertSame(['packages' => 'write'], $jobs['base_alpine_publish']['permissions'], 'pushes to ghcr.io, needs no checkout');
        self::assertSame('${{github.ref == \'refs/heads/master\'}}', $jobs['base_alpine_publish']['if']);
    }

    public function testJobsStopAfterATimeout(): void
    {
        $jobs = $this->jobs();

        self::assertSame(30, $jobs['base_alpine']['timeout-minutes'], 'about 1.5 times the longest build without cache');
        self::assertSame(5, $jobs['base_alpine_publish']['timeout-minutes'], 'about 2.5 times the longest publish');
    }

    public function testJobWaitsForItsParentAndTheImageTestRunner(): void
    {
        self::assertSame(['toolbox_latest_publish', 'image-test-runner'], $this->jobs()['base_alpine']['needs']);
        self::assertSame(['validate-automation', 'image-test-runner'], $this->jobs(['parent' => 0])['base_alpine']['needs']);
        self::assertSame('toolbox_latest_publish', $this->jobs(['image' => 'php-nginx'])['base_alpine']['needs'], 'no image tests, no runner');
    }

    public function testImageTestRunnerIsBuiltOncePerArchitectureAndPassedOn(): void
    {
        $job = new GithubJobBuilder(self::ROOT)->getImageTestRunnerConfig();
        $steps = $this->steps(['job' => $job], 'job');

        self::assertSame(['fail-fast' => false, 'matrix' => ['include' => GithubJobBuilder::PLATFORMS]], $job['strategy']);
        self::assertSame('${{ matrix.runner }}', $job['runs-on']);
        self::assertSame(
            ['actions/checkout@v7', 'docker/setup-buildx-action@v4', 'Build the image test runner', 'Upload the image test runner'],
            array_keys($steps),
        );
        $build = $steps['Build the image test runner'];
        self::assertSame([
            'context' => '.',
            'file' => 'ci/image-tests/Dockerfile',
            'platforms' => '${{ matrix.platform }}',
            'tags' => 'webdevops-image-tests',
            // an archive for docker load in the image jobs
            'outputs' => 'type=docker,dest=.ci-image-test-runner/webdevops-image-tests.tar',
            'cache-from' => 'type=gha,scope=webdevops-image-tests-${{ matrix.arch }}',
            // a failed export to the cache must not keep the archive from being uploaded
            'cache-to' => 'type=gha,scope=webdevops-image-tests-${{ matrix.arch }},mode=max,ignore-error=true',
        ], $build['with']);
        $upload = $steps['Upload the image test runner'];
        self::assertSame('${{ steps.' . $build['id'] . ".outcome == 'success' }}", $upload['if']);
        self::assertSame([
            'name' => 'webdevops-image-tests-${{ matrix.arch }}',
            'path' => '.ci-image-test-runner/webdevops-image-tests.tar',
            'retention-days' => 1,
            'overwrite' => true,
            'compression-level' => 0,
            'if-no-files-found' => 'error',
        ], $upload['with']);
        foreach ([$build, $upload] as $step) {
            self::assertTrue($step['continue-on-error'], $step['name'] . ': a failure must not skip the image jobs that need this job');
        }
    }

    public function testEveryBuildGetsTheTokenOfTheRunForPie(): void
    {
        $steps = $this->steps($this->jobs([
            'imageParent' => 'webdevops/base:ubuntu-22.04',
            'imageParentRef' => 'webdevops/base:latest',
            'hasChildren' => true,
        ]));

        foreach (['Build (load locally)', 'Build (load locally, from parent artifact)', 'Export image (OCI layout)'] as $name) {
            self::assertSame(['COMPOSER_AUTH' => '{"github-oauth":{"github.com":"${{ secrets.GITHUB_TOKEN }}"}}'], $steps[$name]['env'], $name);
            self::assertSame('COMPOSER_AUTH=COMPOSER_AUTH', $steps[$name]['with']['secret-envs'], $name);
        }

        self::assertArrayNotHasKey('env', $steps['Build the image test runner'], 'the runner does not use PIE');
    }

    public function testBuildsTheDirectoryOfTheDockerfile(): void
    {
        $with = $this->step($this->jobs(), 'Build (load locally)')['with'];

        self::assertSame('docker/base/alpine', $with['context']);
        self::assertSame('${{ matrix.platform }}', $with['platforms']);
        self::assertTrue($with['load']);
        self::assertSame('ghcr.io/webdevops/base:sha-${{ github.sha }}-${{ matrix.arch }}-alpine', $with['tags']);
        self::assertSame('type=gha,scope=webdevops/base:alpine-${{ matrix.arch }}', $with['cache-from']);
        self::assertSame('type=gha,scope=webdevops/base:alpine-${{ matrix.arch }},mode=max', $with['cache-to']);
        self::assertSame('TARGETARCH=${{ matrix.arch }}', $with['build-args']);
    }

    public function testImageWithoutDependenciesIsBuiltOnce(): void
    {
        $steps = $this->steps($this->jobs());

        self::assertSame([
            'actions/checkout@v7',
            'docker/setup-buildx-action@v4',
            'Build (load locally)',
            'Download the image test runner',
            'Load the image test runner',
            'Build the image test runner',
            'run image tests',
            'Login to ghcr.io',
            'Push arch image',
        ], array_keys($steps));
        self::assertArrayNotHasKey('if', $steps['Build (load locally)']);
        self::assertSame(
            'docker push "ghcr.io/webdevops/base:sha-${{ github.sha }}-${{ matrix.arch }}-alpine"',
            $steps['Push arch image']['run'],
        );
    }

    public function testImageJobLoadsTheImageTestRunnerOfTheRunnerJob(): void
    {
        $steps = $this->steps($this->jobs());
        $runnerJob = $this->steps(['job' => new GithubJobBuilder(self::ROOT)->getImageTestRunnerConfig()], 'job');
        $upload = $runnerJob['Upload the image test runner']['with'];

        $download = $steps['Download the image test runner'];
        self::assertSame('actions/download-artifact@v8', $download['uses']);
        self::assertSame(['name' => $upload['name'], 'path' => '.ci-image-test-runner'], $download['with']);
        self::assertTrue($download['continue-on-error'], 'without the artifact, the job builds the runner itself');

        $load = $steps['Load the image test runner'];
        self::assertSame('${{ steps.' . $download['id'] . ".outcome == 'success' }}", $load['if']);
        // the file that the runner job uploads, in the directory that the download writes to, removed once loaded
        self::assertSame('docker load --input ' . $upload['path'] . ' && rm ' . $upload['path'], $load['run']);
        self::assertTrue($load['continue-on-error'], 'an archive that does not load is built instead');
    }

    public function testImageJobBuildsTheImageTestRunnerOnlyIfItDoesNotLoad(): void
    {
        $steps = $this->steps($this->jobs());

        self::assertSame(
            '${{ steps.' . $steps['Load the image test runner']['id'] . ".outcome != 'success' }}",
            $steps['Build the image test runner']['if'],
        );
        self::assertArrayNotHasKey('continue-on-error', $steps['Build the image test runner']);
        self::assertSame([
            'context' => '.',
            'file' => 'ci/image-tests/Dockerfile',
            'load' => true,
            'tags' => 'webdevops-image-tests',
            // the job image-test-runner writes the cache, the image jobs only read it
            'cache-from' => 'type=gha,scope=webdevops-image-tests-${{ matrix.arch }}',
        ], $steps['Build the image test runner']['with']);
    }

    public function testImageTestsRunAgainstTheImageOfTheJob(): void
    {
        $steps = $this->steps($this->jobs());

        self::assertSame(
            'make test-image-run IMAGE=webdevops/base:alpine REFERENCE=ghcr.io/webdevops/base:sha-${{ github.sha }}-${{ matrix.arch }}-alpine',
            $steps['run image tests']['run'],
        );
    }

    public function testOfficialPhpImageRunsTheTestsOfPhp(): void
    {
        $steps = $this->steps($this->jobs([
            'id' => 'webdevops/php:8.4',
            'name' => 'webdevops/php:8.4',
            'image' => 'php',
            'tag' => '8.4',
            'aliases' => ['webdevops/php-official:8.4'],
        ]), 'php_8-4');

        self::assertSame(
            'make test-image-run IMAGE=webdevops/php:8.4 REFERENCE=ghcr.io/webdevops/php:sha-${{ github.sha }}-${{ matrix.arch }}-8.4',
            $steps['run image tests']['run'],
        );
    }

    public function testImageWithoutTestsHasNoTestSteps(): void
    {
        $steps = $this->steps($this->jobs(['image' => 'php-nginx']));

        self::assertArrayNotHasKey('Download the image test runner', $steps);
        self::assertArrayNotHasKey('Load the image test runner', $steps);
        self::assertArrayNotHasKey('Build the image test runner', $steps);
        self::assertArrayNotHasKey('run image tests', $steps);
    }

    public function testBranchBuildUsesTheParentImagesOfThisRun(): void
    {
        $steps = $this->steps($this->jobs([
            'imageParent' => 'webdevops/base:ubuntu-22.04',
            'imageParentRef' => 'webdevops/base:latest',
            'imageDependencies' => ['webdevops/toolbox' => 'webdevops/toolbox:latest'],
        ]));

        self::assertSame([
            'actions/checkout@v7',
            'docker/setup-buildx-action@v4',
            'Download parent image (OCI layout): webdevops/base:ubuntu-22.04',
            'Download parent image (OCI layout): webdevops/toolbox:latest',
            'Build (load locally)',
            'Build (load locally, from parent artifact)',
            'Download the image test runner',
            'Load the image test runner',
            'Build the image test runner',
            'run image tests',
            'Login to ghcr.io',
            'Push arch image',
        ], array_keys($steps));
        self::assertSame(
            ['name' => 'docker-parent-base_ubuntu-22-04-${{ matrix.arch }}', 'path' => '.ci-oci-image/base_ubuntu-22-04'],
            $steps['Download parent image (OCI layout): webdevops/base:ubuntu-22.04']['with'],
        );
        self::assertSame('${{ github.ref != \'refs/heads/master\' }}', $steps['Download parent image (OCI layout): webdevops/base:ubuntu-22.04']['if']);
        self::assertSame('${{ github.ref == \'refs/heads/master\' }}', $steps['Build (load locally)']['if']);
        self::assertArrayNotHasKey('build-contexts', $steps['Build (load locally)']['with']);
        self::assertSame('${{ github.ref != \'refs/heads/master\' }}', $steps['Build (load locally, from parent artifact)']['if']);
        self::assertSame(
            "webdevops/base:latest=oci-layout://.ci-oci-image/base_ubuntu-22-04:ci-parent-image\n"
            . 'webdevops/toolbox=oci-layout://.ci-oci-image/toolbox_latest:ci-parent-image',
            $steps['Build (load locally, from parent artifact)']['with']['build-contexts'],
        );
    }

    public function testParentThatIsAlsoCopiedFromIsDownloadedOnce(): void
    {
        $steps = $this->steps($this->jobs([
            'imageParent' => 'webdevops/toolbox:latest',
            'imageParentRef' => 'webdevops/toolbox:latest',
            'imageDependencies' => ['webdevops/toolbox' => 'webdevops/toolbox:latest'],
        ]));

        self::assertArrayHasKey('Download parent image (OCI layout): webdevops/toolbox:latest', $steps);
        self::assertSame(
            "webdevops/toolbox:latest=oci-layout://.ci-oci-image/toolbox_latest:ci-parent-image\n"
            . 'webdevops/toolbox=oci-layout://.ci-oci-image/toolbox_latest:ci-parent-image',
            $steps['Build (load locally, from parent artifact)']['with']['build-contexts'],
        );
        self::assertCount(1, array_filter(array_keys($steps), fn (string $name): bool => str_starts_with($name, 'Download parent image')));
    }

    public function testImageWithChildrenPassesItselfOn(): void
    {
        $steps = $this->steps($this->jobs(['hasChildren' => true, 'imageDependencies' => ['webdevops/toolbox' => 'webdevops/toolbox:latest']]));

        $export = $steps['Export image (OCI layout)'];
        self::assertSame('${{ github.ref != \'refs/heads/master\' }}', $export['if']);
        self::assertSame('docker/base/alpine', $export['with']['context']);
        self::assertSame('webdevops/toolbox=oci-layout://.ci-oci-image/toolbox_latest:ci-parent-image', $export['with']['build-contexts']);
        self::assertSame('type=oci,tar=false,name=ci-parent-image,dest=.ci-oci-image/base_alpine', $export['with']['outputs']);
        self::assertSame([
            'name' => 'docker-parent-base_alpine-${{ matrix.arch }}',
            'path' => '.ci-oci-image/base_alpine',
            'retention-days' => 1,
            'overwrite' => true,
            'compression-level' => 0,
            'if-no-files-found' => 'error',
        ], $steps['Upload image (OCI layout)']['with']);
        self::assertArrayNotHasKey('Export image (OCI layout)', $this->steps($this->jobs()));
    }

    public function testImageThatInstallsBlackfireGetsTheFilesOfTheBlackfireJob(): void
    {
        $jobs = $this->jobs([
            'blackfire' => true,
            'hasChildren' => true,
            'imageParent' => 'webdevops/toolbox:latest',
            'imageParentRef' => 'webdevops/toolbox:latest',
        ]);
        $steps = $this->steps($jobs);

        self::assertSame(['toolbox_latest_publish', 'image-test-runner', 'blackfire-downloads'], $jobs['base_alpine']['needs']);
        self::assertSame(
            "\${{ !failure() && !cancelled() && needs.blackfire-downloads.result == 'success' }}",
            $jobs['base_alpine']['if'],
            'a Blackfire job that timed out is cancelled, and !failure() does not stop the image jobs',
        );
        self::assertSame('mkdir -p .ci-blackfire', $steps['Create the directory of the Blackfire files']['run']);
        self::assertSame(['name' => 'blackfire-downloads', 'path' => '.ci-blackfire'], $steps['Download the Blackfire files']['with']);
        self::assertTrue($steps['Download the Blackfire files']['continue-on-error'], 'without the files, the build downloads them itself');
        self::assertArrayNotHasKey('if', $steps['Download the Blackfire files'], 'also on master');
        self::assertSame('blackfire=.ci-blackfire', $steps['Build (load locally)']['with']['build-contexts']);
        $parentContext = 'webdevops/toolbox:latest=oci-layout://.ci-oci-image/toolbox_latest:ci-parent-image' . "\n" . 'blackfire=.ci-blackfire';
        self::assertSame($parentContext, $steps['Build (load locally, from parent artifact)']['with']['build-contexts']);
        self::assertSame($parentContext, $steps['Export image (OCI layout)']['with']['build-contexts'], 'the same contexts as the tested build');
    }

    public function testImageWithoutBlackfireDoesNotWaitForTheBlackfireJob(): void
    {
        $jobs = $this->jobs();

        self::assertNotContains('blackfire-downloads', $jobs['base_alpine']['needs']);
        self::assertSame('${{ !failure() && !cancelled() }}', $jobs['base_alpine']['if']);
        self::assertArrayNotHasKey('Download the Blackfire files', $this->steps($jobs));
        self::assertArrayNotHasKey('build-contexts', $this->steps($jobs)['Build (load locally)']['with']);
    }

    public function testBlackfireFilesAreTheCliAndTheProbesOfThePhpVersionsOfTheTags(): void
    {
        self::assertSame([
            'cli/linux/amd64',
            'cli/linux/arm64',
            'probe/php/alpine/amd64/85',
            'probe/php/alpine/amd64/86-zts',
            'probe/php/alpine/arm64/85',
            'probe/php/alpine/arm64/86-zts',
            'probe/php/linux/amd64/84',
            'probe/php/linux/amd64/86-zts',
            'probe/php/linux/arm64/84',
            'probe/php/linux/arm64/86-zts',
        ], GithubJobBuilder::blackfireFiles([
            ['id' => 'webdevops/php-dev:8.5-alpine', 'tag' => '8.5-alpine', 'blackfire' => true],
            ['id' => 'webdevops/php-nginx-dev:8.5-alpine', 'tag' => '8.5-alpine', 'blackfire' => true],
            ['id' => 'webdevops/php-dev:8.4', 'tag' => '8.4', 'blackfire' => true],
            ['id' => 'webdevops/php-dev:8.6', 'tag' => '8.6', 'blackfire' => true],
            ['id' => 'webdevops/php-dev:8.6-alpine', 'tag' => '8.6-alpine', 'blackfire' => true],
            ['id' => 'webdevops/php:8.3', 'tag' => '8.3', 'blackfire' => false],
        ]), 'only the probe that the PHP of the image loads: with ZTS from PHP 8.6');
    }

    public function testBlackfireImageWithoutThePhpVersionInTheTagIsAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('webdevops/php-dev:latest installs Blackfire, but its tag does not name the PHP version');

        GithubJobBuilder::blackfireFiles([['id' => 'webdevops/php-dev:latest', 'tag' => 'latest', 'blackfire' => true]]);
    }

    public function testBlackfireJobDownloadsTheFilesOnceAndPassesThemOn(): void
    {
        $job = new GithubJobBuilder(self::ROOT)->getBlackfireDownloadConfig(['cli/linux/amd64', 'probe/php/linux/amd64/84']);
        $steps = $this->steps(['job' => $job], 'job');

        self::assertArrayNotHasKey('needs', $job, 'starts with the run');
        self::assertArrayNotHasKey('strategy', $job, 'once for both architectures');
        self::assertSame(20, $job['timeout-minutes']);
        self::assertSame(
            ['BLACKFIRE_PATH' => '.ci-blackfire', 'BLACKFIRE_FILES' => "cli/linux/amd64\nprobe/php/linux/amd64/84"],
            $steps['Download the Blackfire files']['env'],
        );
        self::assertStringContainsString('https://blackfire.io/api/v1/releases/$file', $steps['Download the Blackfire files']['run']);
        self::assertSame('error', $steps['Upload the Blackfire files']['with']['if-no-files-found']);
        self::assertSame('blackfire-downloads', $steps['Upload the Blackfire files']['with']['name']);
        self::assertSame('.ci-blackfire', $steps['Upload the Blackfire files']['with']['path']);
        self::assertTrue($steps['Upload the Blackfire files']['with']['overwrite'], 'a rerun replaces the files');
        self::assertTrue(
            $steps['Upload the Blackfire files']['with']['include-hidden-files'],
            'the path of the files starts with a dot, and upload-artifact ignores hidden files by default',
        );
    }

    public function testBlackfireJobFailsIfAFileCannotBeDownloaded(): void
    {
        $job = new GithubJobBuilder(self::ROOT)->getBlackfireDownloadConfig(['cli/linux/amd64', 'probe/php/linux/amd64/84', 'probe/php/linux/amd64/85']);
        $download = $this->steps(['job' => $job], 'job')['Download the Blackfire files'];
        $directory = sys_get_temp_dir() . '/blackfire-download-test-' . getmypid();
        mkdir($directory . '/bin', 0700, true);
        // curl gives the CLI and fails for the probe, and sleep does not wait.
        file_put_contents(
            $directory . '/bin/curl',
            "#!/bin/sh\ncase \"\$*\" in *cli/linux/amd64) echo cli | gzip > \"\$(echo \"\$*\" | sed 's/.* -o \\([^ ]*\\) .*/\\1/')\" ;; *) exit 22 ;; esac\n",
        );
        file_put_contents($directory . '/bin/sleep', "#!/bin/sh\n");
        file_put_contents($directory . '/bin/tar', "#!/bin/sh\nexit 0\n");
        chmod($directory . '/bin/curl', 0700);
        chmod($directory . '/bin/sleep', 0700);
        chmod($directory . '/bin/tar', 0700);

        try {
            $process = proc_open(
                ['bash', '-e', '-c', $download['run']],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $directory,
                $download['env'] + ['PATH' => $directory . '/bin:' . getenv('PATH')],
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $exitCode = proc_close($process);

            self::assertSame(1, $exitCode, $output);
            self::assertStringContainsString('::error::Could not download probe/php/linux/amd64/84 from blackfire.io', $output);
            self::assertStringNotContainsString('cli/linux/amd64', $output, 'the CLI was downloaded');
            self::assertFileExists($directory . '/.ci-blackfire/cli/linux/amd64');
            self::assertStringNotContainsString('probe/php/linux/amd64/85', $output, 'the job stops at the first file that fails, before its timeout');
        } finally {
            exec('rm -rf ' . escapeshellarg($directory));
        }
    }

    public function testPublishPushesEveryTagToBothRegistries(): void
    {
        $node = ['id' => 'webdevops/base:ubuntu-22.04', 'name' => 'webdevops/base:ubuntu-22.04', 'tag' => 'ubuntu-22.04', 'aliases' => ['webdevops/base:latest']];
        $steps = $this->steps($this->jobs($node), 'base_ubuntu-22-04_publish');

        self::assertSame(['docker/setup-buildx-action@v4', 'Login to ghcr.io', 'Login to hub.docker.com', 'Create and push multi-arch manifest'], array_keys($steps));
        self::assertSame(
            "set -euo pipefail\n"
            . "for i in 1 2 3 4 5 6 7 8 9 10; do\n"
            . "  docker buildx imagetools create \\\n"
            . "  -t \"webdevops/base:ubuntu-22.04\" \\\n"
            . "  -t \"ghcr.io/webdevops/base:ubuntu-22.04\" \\\n"
            . "  -t \"webdevops/base:latest\" \\\n"
            . "  -t \"ghcr.io/webdevops/base:latest\" \\\n"
            . "  \"ghcr.io/webdevops/base:sha-\${{ github.sha }}-amd64-ubuntu-22.04\" \\\n"
            . "  \"ghcr.io/webdevops/base:sha-\${{ github.sha }}-arm64-ubuntu-22.04\" && exit 0\n"
            . "  sleep \$((i*i))\n"
            . "done\n"
            . 'exit 1',
            $steps['Create and push multi-arch manifest']['run'],
        );
    }

    public function testValidationJobChecksTheGeneratedFiles(): void
    {
        $job = new GithubJobBuilder(self::ROOT)->getValidationConfig();
        $steps = $this->steps(['job' => $job], 'job');

        self::assertSame('Validate Automation', $job['name']);
        self::assertSame(['actions/checkout@v7', 'Validate that the generated files are up to date'], array_keys($steps));
        self::assertSame(
            "make generate\n"
            . "git status --porcelain\n"
            . "git diff --exit-code --color=always\n"
            . 'test -z "$(git status --porcelain)"',
            $steps['Validate that the generated files are up to date']['run'],
            'the command of the documentation, and a new file fails the step too',
        );
    }

    public function testCodeCheckRunsGrumphp(): void
    {
        $job = new GithubJobBuilder(self::ROOT)->getCodeCheckConfig();
        $steps = $this->steps(['job' => $job], 'job');

        self::assertArrayNotHasKey('needs', $job);
        self::assertSame(['actions/checkout@v7', 'Run GrumPHP'], array_keys($steps));
        self::assertSame('make check', $steps['Run GrumPHP']['run'], 'the command of the documentation');
    }

    public function testDockerHubDescriptionJob(): void
    {
        $job = new GithubJobBuilder()->getDockerHubDescriptionConfig([
            new Repository('php', 'PHP-FPM', true),
            new Repository('hhvm', 'No longer built or updated.', false),
        ]);

        self::assertSame('Update the Docker Hub pages', $job['name']);
        self::assertSame('ubuntu-latest', $job['runs-on']);
        self::assertArrayNotHasKey('needs', $job, 'the pages do not wait for the images, nor the images for the pages');
        self::assertSame(
            '${{ github.repository == \'webdevops/Dockerfile\' && github.ref == \'refs/heads/master\''
            . " && (github.event_name == 'push'"
            . " || (github.event_name == 'workflow_dispatch' && github.actor != 'github-actions[bot]')) }}",
            $job['if'],
        );
        self::assertSame(['DOCKER_HUB_API' => 'https://hub.docker.com/v2'], $job['env']);

        $steps = $job['steps'];
        self::assertCount(4, $steps);
        self::assertSame(['uses' => 'actions/checkout@v7', 'with' => ['persist-credentials' => false]], $steps[0]);

        $login = $steps[1];
        self::assertSame('Log in to Docker Hub', $login['name']);
        self::assertSame('login', $login['id']);
        self::assertSame('bash', $login['shell']);
        self::assertSame(
            ['DOCKERHUB_USERNAME' => '${{ secrets.DOCKERHUB_USERNAME }}', 'DOCKERHUB_TOKEN' => '${{ secrets.DOCKERHUB_TOKEN }}'],
            $login['env'],
        );
        self::assertStringContainsString('"$DOCKER_HUB_API/auth/token"', $login['run']);
        self::assertStringContainsString('::add-mask::', $login['run']);
        self::assertStringContainsString('>> "$GITHUB_ENV"', $login['run']);

        foreach (['php' => 'PHP-FPM', 'hhvm' => 'No longer built or updated.'] as $index => $short) {
            $upload = $steps[$index === 'php' ? 2 : 3];
            self::assertSame('webdevops/' . $index, $upload['name']);
            self::assertSame('${{ !cancelled() && steps.login.outcome == \'success\' }}', $upload['if']);
            self::assertSame('bash', $upload['shell']);
            self::assertSame(
                ['REPOSITORY' => 'webdevops/' . $index, 'PAGE' => 'docs/dockerhub/' . $index . '.md', 'SHORT_DESCRIPTION' => $short],
                $upload['env'],
            );
            self::assertStringContainsString('-X PATCH', $upload['run']);
            self::assertStringContainsString('"$DOCKER_HUB_API/namespaces/${REPOSITORY%%/*}/repositories/${REPOSITORY#*/}"', $upload['run']);
            self::assertStringContainsString('::error::Docker Hub answered $status for $REPOSITORY', $upload['run'], 'the answer of Docker Hub is shown when it refuses');
            self::assertArrayNotHasKey('uses', $upload, 'no action from outside GitHub gets the token');
        }
    }

    /**
     * Jobs of the fixture's webdevops/base:alpine, as FileReader and GenerateGithubCiCommand describe it.
     *
     * @param array<string, mixed> $node replaces values of the node
     * @return array<string, array<string, mixed>>
     */
    private function jobs(array $node = []): array
    {
        $node = [
            'id' => 'webdevops/base:alpine',
            'name' => 'webdevops/base:alpine',
            'image' => 'base',
            'tag' => 'alpine',
            'aliases' => [],
            'file' => 'docker/base/alpine/Dockerfile',
            'parent' => 'webdevops/toolbox:latest',
            'imageParent' => 0,
            'imageParentRef' => null,
            'imageDependencies' => [],
            'baseImage' => 'alpine:3.22',
            'level' => 2,
            'hasChildren' => false,
            ...$node,
        ];
        return new GithubJobBuilder(self::ROOT)->getJobsDescription($node);
    }

    /**
     * The steps of a job by name, or by action for steps without a name.
     *
     * @param array<string, array<string, mixed>> $jobs
     * @return array<string, array<string, mixed>>
     */
    private function steps(array $jobs, string $job = 'base_alpine'): array
    {
        $steps = [];
        foreach ($jobs[$job]['steps'] as $step) {
            $steps[$step['name'] ?? $step['uses']] = $step;
        }

        return $steps;
    }

    /**
     * @param array<string, array<string, mixed>> $jobs
     * @return array<string, mixed>
     */
    private function step(array $jobs, string $name): array
    {
        $steps = $this->steps($jobs);
        self::assertArrayHasKey($name, $steps);
        return $steps[$name];
    }
}
