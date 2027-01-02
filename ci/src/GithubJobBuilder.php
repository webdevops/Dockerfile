<?php

namespace Webdevops\Build;

use RuntimeException;
use Webdevops\Build\DockerHub\Repository;

use function array_filter;
use function array_unique;
use function array_values;
use function dirname;
use function implode;
use function str_replace;
use function version_compare;

class GithubJobBuilder
{
    /**
     * Tag/annotation used when exporting a parent image as an OCI layout so
     * that child jobs can deterministically reference the exported manifest
     * instead of relying on Buildx picking an arbitrary entry from index.json.
     */
    private const string PARENT_OCI_TAG = 'ci-parent-image';

    /**
     * Local tag of the image that runs the image tests, built from ci/image-tests/Dockerfile. The job
     * IMAGE_TEST_RUNNER_JOB builds it once per architecture, with the GitHub Actions cache, so Composer only runs when
     * ci/composer.lock changes and only one job writes the cache. It passes the image on as an artifact, which the image
     * jobs load with docker load: a build, even from the cache, would ask Docker Hub for the images that
     * ci/image-tests/Dockerfile builds on, once per image job.
     */
    private const string IMAGE_TEST_RUNNER = 'webdevops-image-tests';

    /**
     * Cache of GitHub Actions for BuildKit, followed by the scope of one image and architecture.
     */
    private const string GHA_CACHE_SCOPE = 'type=gha,scope=';

    /**
     * Suffix of the names that a job of the architecture matrix gives its cache scope and artifacts.
     */
    private const string ARCH_SUFFIX = '-${{ matrix.arch }}';

    /**
     * The actions that pass files on between the jobs of a run
     */
    private const string UPLOAD_ARTIFACT_ACTION = 'actions/upload-artifact@v7';

    private const string DOWNLOAD_ARTIFACT_ACTION = 'actions/download-artifact@v8';

    public const string IMAGE_TEST_RUNNER_JOB = 'image-test-runner';

    public const string DOCKER_HUB_JOB = 'dockerhub-description';

    /**
     * The downloads of Blackfire fail now and then on the runners, and a failure of blackfire.io can continue for some
     * minutes. This job downloads the files of Blackfire once per run, for all images that install Blackfire, and
     * passes them on as an artifact. The image jobs give the files to the build as the build context "blackfire", which
     * the Dockerfiles mount (the macro blackfire in template/Dockerfile/images/php.twig).
     *
     * If a download still fails after some attempts, the job fails, and the image jobs that install Blackfire do not
     * start: one failed job instead of many image builds that each try blackfire.io again. The download in the
     * Dockerfiles is for builds without the build context, for example a local build.
     */
    public const string BLACKFIRE_JOB = 'blackfire-downloads';

    /**
     * The files of BLACKFIRE_JOB, relative to the checkout like getCiImagePath(), in the paths of
     * https://blackfire.io/api/v1/releases/.
     */
    private const string BLACKFIRE_PATH = '.ci-blackfire';

    /**
     * The official PHP images are ZTS from this PHP version, on Debian and Alpine: their PHP loads the probe with ZTS.
     */
    private const string BLACKFIRE_ZTS_FROM = '8.6';

    /**
     * An attempt at blackfire.io can fail for some minutes: try each file 5 times and wait longer after each attempt.
     * tar checks that the file is a complete archive. Stop at the first file that fails: if blackfire.io is down, the
     * other files fail too, and the job must fail before its timeout, see condition().
     */
    private const string BLACKFIRE_DOWNLOAD = <<<'BASH'
        while read -r file; do
          target="$BLACKFIRE_PATH/$file"
          mkdir -p "$(dirname "$target")"
          for attempt in 1 2 3 4 5; do
            if curl -fsSL --proto '=https' --proto-redir '=https' --retry 3 --retry-all-errors -o "$target" "https://blackfire.io/api/v1/releases/$file" \
              && tar -tzf "$target" > /dev/null; then
              continue 2
            fi
            rm -f "$target"
            if [[ "$attempt" != 5 ]]; then sleep $((attempt * 30)); fi
          done
          echo "::error::Could not download $file from blackfire.io."
          exit 1
        done <<< "$BLACKFIRE_FILES"
        BASH;

    /**
     * The job BLACKFIRE_JOB stops after this time. It takes less than a minute; a download that fails 5 times waits
     * 5 minutes.
     */
    private const int BLACKFIRE_JOB_TIMEOUT_MINUTES = 20;

    /**
     * Logs in to Docker Hub with DOCKERHUB_USERNAME and DOCKERHUB_TOKEN, masks the access token in the log and hands it
     * to the next steps as DOCKERHUB_ACCESS_TOKEN.
     */
    private const string DOCKER_HUB_LOGIN = <<<'BASH'
        token=$(jq -n --arg identifier "$DOCKERHUB_USERNAME" --arg secret "$DOCKERHUB_TOKEN" '{identifier: $identifier, secret: $secret}' \
          | curl -sS --fail-with-body --retry 3 -H 'Content-Type: application/json' --data @- "$DOCKER_HUB_API/auth/token" \
          | jq -r '.access_token // empty')
        if [ -z "$token" ]; then echo "::error::Docker Hub returned no access token"; exit 1; fi
        echo "::add-mask::$token"
        echo "DOCKERHUB_ACCESS_TOKEN=$token" >> "$GITHUB_ENV"
        BASH;

    /**
     * Sets the page (PAGE) and the short description (SHORT_DESCRIPTION) of a repository (REPOSITORY, namespace/name) on
     * Docker Hub. It uses the route under /namespaces/, which takes personal and organization access tokens alike; the
     * older /repositories/<namespace>/<name> rejects organization access tokens with 403. When Docker Hub refuses, the
     * step shows Docker Hub's answer.
     */
    private const string DOCKER_HUB_UPLOAD = <<<'BASH'
        status=$(jq -n --rawfile full_description "$PAGE" --arg description "$SHORT_DESCRIPTION" \
          '{full_description: $full_description, description: $description}' \
          | curl -sS --retry 3 -o "$RUNNER_TEMP/dockerhub-response.json" -w '%{http_code}' -X PATCH \
            -H 'Content-Type: application/json' -H "Authorization: Bearer $DOCKERHUB_ACCESS_TOKEN" \
            --data @- "$DOCKER_HUB_API/namespaces/${REPOSITORY%%/*}/repositories/${REPOSITORY#*/}")
        echo "Docker Hub answered $status"
        if [[ "$status" != 2* ]]; then
          echo "::error::Docker Hub answered $status for $REPOSITORY: $(head -c 2000 "$RUNNER_TEMP/dockerhub-response.json")"
          exit 1
        fi
        BASH;

    /**
     * The image test runner as an archive for docker load, relative to the checkout like getCiImagePath().
     */
    private const string IMAGE_TEST_RUNNER_ARCHIVE = '.ci-image-test-runner/' . self::IMAGE_TEST_RUNNER . '.tar';

    /**
     * PIE resolves and downloads the PHP extensions through the GitHub API. Without a token, its requests count against
     * the limit for anonymous requests of the runner's IP address, and PIE fails with "Could not authenticate against
     * github.com". The build steps pass the token of the run as the secret COMPOSER_AUTH, which the RUN instructions
     * with PIE mount as an environment variable for Composer, on which PIE builds. Pull requests from forks get a
     * read-only token too.
     *
     * Every script of those RUN instructions can read the token, not only PIE: the installers of Composer and Blackfire
     * and the build systems of the extensions. In the image jobs it may push to ghcr.io (PUSH_PERMISSIONS), and a token
     * cannot have fewer permissions in one step. The token ends with the job.
     *
     * With the token, the PIE requests of all jobs and runs share one limit, that of GITHUB_TOKEN per repository,
     * instead of the anonymous limit of each runner's IP address: 7 extensions in 16 PHP jobs and Xdebug in 48
     * development jobs per run.
     */
    private const array COMPOSER_AUTH_ENV = [
        'COMPOSER_AUTH' => '{"github-oauth":{"github.com":"${{ secrets.GITHUB_TOKEN }}"}}',
    ];

    private const string COMPOSER_AUTH_SECRET = 'COMPOSER_AUTH=COMPOSER_AUTH';

    /**
     * The workflow gives the token only read access to the repository; the image jobs may also push their images to
     * ghcr.io. The token gets no other permission, because the build steps hand it to every script of the RUN
     * instructions with PIE (COMPOSER_AUTH_ENV).
     */
    private const array PUSH_PERMISSIONS = ['contents' => 'read', 'packages' => 'write'];

    /**
     * An image job stops after this time. The longest image job takes about 20 minutes, also without cache. Without
     * a limit, a hung job runs for 6 hours and blocks the re-run of the failed jobs of its build.
     */
    private const int IMAGE_JOB_TIMEOUT_MINUTES = 30;

    /**
     * A publish job stops after this time. A publish job takes about 2 minutes.
     */
    private const int PUBLISH_JOB_TIMEOUT_MINUTES = 5;

    /**
     * Every image is built for these platforms. The README banner lists them too.
     */
    public const array PLATFORMS = [
        [
            'arch' => 'amd64',
            'runner' => 'ubuntu-24.04',
            'platform' => 'linux/amd64',
        ],
        [
            'arch' => 'arm64',
            'runner' => 'ubuntu-24.04-arm',
            'platform' => 'linux/arm64',
        ],
    ];

    /**
     * The image tests, read on first use
     */
    private ?ImageTests $imageTests = null;

    /**
     * @param string $rootPath the repository root
     */
    public function __construct(private readonly string $rootPath = __DIR__ . '/../..')
    {
    }

    /**
     * The build job and the publish job of a build tree node.
     *
     * @param array<string, mixed> $node node from FileReader::getInfo() with level and hasChildren
     * @return array<string, array<string, mixed>>
     */
    public function getJobsDescription(array $node): array
    {
        $imageTests = $this->imageTests($node);

        $jobId = GithubJobBuilder::toJobId($node['name']);
        $imageDependencies = $this->imageDependencies($node);
        $hasImageDependencies = $imageDependencies !== [];
        $hasChildren = !empty($node['hasChildren']);
        $blackfire = !empty($node['blackfire']);
        $needs = $this->needs($node, $imageTests !== null, $blackfire);
        // The export must use the same build contexts as the tested build, see "Export image (OCI layout)"
        $exportContexts = $hasImageDependencies || $blackfire
            ? ['build-contexts' => $this->buildContexts($imageDependencies, $blackfire)]
            : [];

        $pushTags = [];
        $pushTags[] = '-t "' . $node['id'] . '"';
        $pushTags[] = '-t "ghcr.io/' . $node['id'] . '"';
        foreach ($node['aliases'] as $alias) {
            $pushTags[] = '-t "' . $alias . '"';
            $pushTags[] = '-t "ghcr.io/' . $alias . '"';
        }

        // The images of every architecture that the image job pushed ("Push arch image")
        $archImages = array_map(
            fn (array $platform): string => '"' . $this->archImage($node['image'], $node['tag'], $platform['arch']) . '"',
            self::PLATFORMS,
        );
        $archImages[array_key_last($archImages)] .= ' && exit 0';

        return [
            $jobId => [
                'strategy' => [
                    'fail-fast' => false,
                    'matrix' => [
                        'include' => self::PLATFORMS,
                    ],
                ],
                'name' => $node['name'] . ' (${{ matrix.arch }})',
                'needs' => $needs,
                'if' => $this->condition($blackfire),
                // The steps run on the runner itself, not in a container: the runner images for amd64 and arm64 have
                // Docker, Buildx, git and make.
                'runs-on' => '${{ matrix.runner }}',
                'timeout-minutes' => self::IMAGE_JOB_TIMEOUT_MINUTES,
                // pushes its image to ghcr.io on master and takes the parent images from there
                'permissions' => self::PUSH_PERMISSIONS,
                'steps' => array_values(
                    array_filter(
                        [
                            [
                                'uses' => 'actions/checkout@v7',
                                'with' => ['persist-credentials' => false],
                            ],
                            ['uses' => 'docker/setup-buildx-action@v4'],
                            ...$this->downloadParentImageSteps($imageDependencies),
                            ...($blackfire ? $this->blackfireSteps() : []),
                            array_filter([
                                'name' => 'Build (load locally)',
                                'if' => $hasImageDependencies ? '${{ github.ref == \'refs/heads/master\' }}' : null,
                                'uses' => 'docker/build-push-action@v7',
                                'env' => self::COMPOSER_AUTH_ENV,
                                'with' => array_merge(
                                    $this->buildPushWith($node),
                                    $blackfire ? ['build-contexts' => $this->buildContexts([], true)] : [],
                                ),
                            ], fn (array|string|null $value): bool => $value !== null),
                            $hasImageDependencies ? [
                                'name' => 'Build (load locally, from parent artifact)',
                                'if' => '${{ github.ref != \'refs/heads/master\' }}',
                                'uses' => 'docker/build-push-action@v7',
                                'env' => self::COMPOSER_AUTH_ENV,
                                'with' => array_merge(
                                    $this->buildPushWith($node),
                                    ['build-contexts' => $this->buildContexts($imageDependencies, $blackfire)],
                                ),
                            ] : null,
                            ...($imageTests ? $this->imageTestRunnerSteps() : []),
                            $imageTests ? [
                                'name' => 'run image tests',
                                'run' => $imageTests,
                            ] : null,
                            [
                                'if' => '${{github.ref == \'refs/heads/master\'}}',
                                ...$this->loginGhcrStep(),
                            ],
                            [
                                'name' => 'Push arch image',
                                'if' => '${{github.ref == \'refs/heads/master\'}}',
                                'run' => 'docker push "' . $this->archImage($node['image'], $node['tag']) . '"',
                            ],
                            $hasChildren ? [
                                'name' => 'Export image (OCI layout)',
                                'if' => '${{ github.ref != \'refs/heads/master\' }}',
                                'uses' => 'docker/build-push-action@v7',
                                // Only needed if a layer is not in the cache after all.
                                'env' => self::COMPOSER_AUTH_ENV,
                                // Reuse the tested local build, including on no-cache reruns.
                                'with' => array_merge(
                                    [
                                        'context' => $this->context($node),
                                        'platforms' => '${{ matrix.platform }}',
                                        ...$this->buildCacheWith($node),
                                        'build-args' => implode("\n", [
                                            'TARGETARCH=${{ matrix.arch }}',
                                        ]),
                                        'secret-envs' => self::COMPOSER_AUTH_SECRET,
                                    ],
                                    // Must use the exact same build-contexts override as the
                                    // tested build above, otherwise this second Buildx invocation
                                    // silently re-resolves FROM/COPY --from references against the
                                    // published registry images and the exported artifact no
                                    // longer reflects the tested result.
                                    $exportContexts,
                                    ['outputs' => 'type=oci,tar=false,name=' . self::PARENT_OCI_TAG . ',dest=' . $this->getCiImagePath($node['id'])],
                                ),
                            ] : null,
                            $hasChildren ? [
                                'name' => 'Upload image (OCI layout)',
                                'if' => '${{ github.ref != \'refs/heads/master\' }}',
                                'uses' => self::UPLOAD_ARTIFACT_ACTION,
                                'with' => [
                                    'name' => $this->getCiImageArtifactName($node['id']),
                                    'path' => $this->getCiImagePath($node['id']),
                                    'retention-days' => 1,
                                    // A rerun must replace the previous attempt's parent image.
                                    'overwrite' => true,
                                    'compression-level' => 0,
                                    'if-no-files-found' => 'error',
                                ],
                            ] : null,
                        ],
                    ),
                ),
            ],
            $jobId . '_publish' => [
                'name' => $node['name'] . ' - Publish',
                'runs-on' => 'ubuntu-latest',
                'timeout-minutes' => self::PUBLISH_JOB_TIMEOUT_MINUTES,
                'permissions' => ['packages' => 'write'],
                'needs' => $jobId,
                'if' => '${{github.ref == \'refs/heads/master\'}}',
                'steps' => [
                    ['uses' => 'docker/setup-buildx-action@v4'],
                    $this->loginGhcrStep(),
                    [
                        'name' => 'Login to hub.docker.com',
                        'uses' => 'docker/login-action@v4',
                        'with' => [
                            'username' => '${{ secrets.DOCKERHUB_USERNAME }}',
                            'password' => '${{ secrets.DOCKERHUB_TOKEN }}',
                        ],
                    ],
                    [
                        'name' => 'Create and push multi-arch manifest',
                        'run' =>
                        // we need the retry loop here because sometimes docker hub returns errors when pushing manifests (especially if pushed to the same image multiple times in a short time frame)
                            implode("\n", [
                                'set -euo pipefail',
                                'for i in 1 2 3 4 5 6 7 8 9 10; do',
                                '  ' . implode(" \\\n  ", [
                                    'docker buildx imagetools create',
                                    ...$pushTags,
                                    ...$archImages,
                                ]),
                                '  sleep $((i*i))',
                                'done',
                                'exit 1',
                            ]),
                    ],
                ],
            ],
        ];
    }

    /**
     * The jobs that the image job of $node waits for: the publish job of its parent, or the validation for an image
     * without a parent, and the jobs that pass on the image test runner and the files of Blackfire.
     *
     * @param array<string, mixed> $node
     * @return string|list<string>
     */
    private function needs(array $node, bool $imageTests, bool $blackfire): string|array
    {
        $needs = empty($node['parent']) ? 'validate-automation' : GithubJobBuilder::toJobId($node['parent']) . '_publish';
        if (!$imageTests && !$blackfire) {
            return $needs;
        }

        return array_values(array_filter([
            $needs,
            $imageTests ? self::IMAGE_TEST_RUNNER_JOB : null,
            $blackfire ? self::BLACKFIRE_JOB : null,
        ]));
    }

    /**
     * Run the image job even if the jobs that it needs were skipped. An image that installs Blackfire needs the files of
     * BLACKFIRE_JOB: if that job timed out, it is cancelled, and !failure() does not stop the image job.
     */
    private function condition(bool $blackfire): string
    {
        return $blackfire
            ? "\${{ !failure() && !cancelled() && needs." . self::BLACKFIRE_JOB . ".result == 'success' }}"
            : '${{ !failure() && !cancelled() }}';
    }

    public static function toJobId(string $name): string
    {
        $name = strtolower($name);
        $name = str_replace('webdevops/', '', $name);
        $name = str_replace(['/', '.'], '-', $name);
        return str_replace(':', '_', $name);
    }

    /**
     * The directory of the node's Dockerfile, relative to the repository root like the file itself.
     *
     * @param array<string, mixed> $node
     */
    private function context(array $node): string
    {
        return dirname($node['file']);
    }

    /**
     * Common `docker/build-push-action` inputs shared by the local build step
     * and the additional per-node variants (parent-context build, OCI export).
     *
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function buildPushWith(array $node): array
    {
        return [
            'context' => $this->context($node),
            'platforms' => '${{ matrix.platform }}',
            'load' => true,
            'tags' => $this->archImage($node['image'], $node['tag']),
            // Re-run all jobs to test a fresh build of the full image chain.
            'no-cache' => '${{ github.event_name == \'schedule\' || github.run_attempt > 1 }}',
            ...$this->buildCacheWith($node),
            'build-args' => implode("\n", [
                'TARGETARCH=${{ matrix.arch }}',
            ]),
            'secret-envs' => self::COMPOSER_AUTH_SECRET,
        ];
    }

    /**
     * The image of one architecture that the job of webdevops/$image:$tag builds and, on master, pushes to ghcr.io,
     * e.g. "ghcr.io/webdevops/php:sha-<commit>-amd64-8.4"; by default the architecture of the matrix job.
     */
    private function archImage(string $image, string $tag, string $arch = '${{ matrix.arch }}'): string
    {
        return 'ghcr.io/webdevops/' . $image . ':sha-${{ github.sha }}-' . $arch . '-' . $tag;
    }

    /**
     * Logs in to ghcr.io with the token of the run, to push the images there.
     *
     * @return array<string, mixed>
     */
    private function loginGhcrStep(): array
    {
        return [
            'name' => 'Login to ghcr.io',
            'uses' => 'docker/login-action@v4',
            'with' => [
                'registry' => 'ghcr.io',
                'username' => '${{ github.actor }}',
                'password' => '${{ secrets.GITHUB_TOKEN }}',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @return array{cache-from: string, cache-to: string}
     */
    private function buildCacheWith(array $node): array
    {
        // Full image/tag and architecture keep scopes unique and reusable
        // across commits, branches and reruns.
        $cache = self::GHA_CACHE_SCOPE . $node['id'] . self::ARCH_SUFFIX;
        return [
            'cache-from' => $cache,
            'cache-to' => $cache . ',mode=max',
        ];
    }

    /**
     * All internal webdevops/* images this node needs a same-run OCI
     * artifact override for: its real FROM parent (if any) plus any images
     * referenced via `COPY --from=webdevops/...`. Keyed by the *literal*
     * reference text as written in the Dockerfile (the key a Buildx
     * `build-contexts` override must match exactly), valued by the resolved
     * image id that identifies the job/artifact actually producing it.
     *
     * `node['parent']` is NOT used here on its own: it may be a purely
     * synthetic scheduling dependency (e.g. on the Toolbox job for images
     * whose Dockerfile does not actually FROM/COPY an internal image), which
     * must never drive OCI artifact propagation.
     *
     * @param array<string, mixed> $node
     * @return array<string, string>
     */
    private function imageDependencies(array $node): array
    {
        $dependencies = [];
        if (!empty($node['imageParent'])) {
            $literalRef = $node['imageParentRef'] ?: $node['imageParent'];
            $dependencies[$literalRef] = $node['imageParent'];
        }

        foreach ($node['imageDependencies'] ?? [] as $literalRef => $resolvedImage) {
            $dependencies[$literalRef] = $resolvedImage;
        }

        return $dependencies;
    }

    /**
     * One "Download parent image (OCI layout)" step per distinct image id
     * referenced in $imageDependencies, deduplicated so the same artifact is
     * never downloaded twice (e.g. if an image happens to be both the FROM
     * parent and a COPY --from target).
     *
     * @param array<string, string> $imageDependencies
     * @return array<int, array<string, mixed>>
     */
    private function downloadParentImageSteps(array $imageDependencies): array
    {
        $imageIds = array_unique(array_values($imageDependencies));
        return array_map(fn (string $imageId): array => [
            'name' => 'Download parent image (OCI layout): ' . $imageId,
            'if' => '${{ github.ref != \'refs/heads/master\' }}',
            'uses' => self::DOWNLOAD_ARTIFACT_ACTION,
            'with' => [
                'name' => $this->getCiImageArtifactName($imageId),
                'path' => $this->getCiImagePath($imageId),
            ],
        ], $imageIds);
    }

    /**
     * Deterministic, filesystem/artifact-safe name for the image identified
     * by $imageId (e.g. "webdevops/php:8.4"), unique per architecture so
     * amd64/arm64 artifacts can never collide or be cross-consumed.
     */
    private function getCiImageArtifactName(string $imageId): string
    {
        return 'docker-parent-' . GithubJobBuilder::toJobId($imageId) . self::ARCH_SUFFIX;
    }

    /**
     * Predictable, collision-free extraction/export directory for the OCI
     * layout of the image identified by $imageId.
     *
     * A path relative to the job's working directory (the checked-out
     * repository), which every step (checkout, Buildx, up-/download-artifact)
     * resolves the same way.
     */
    private function getCiImagePath(string $imageId): string
    {
        return '.ci-oci-image/' . GithubJobBuilder::toJobId($imageId);
    }

    /**
     * Buildx `build-contexts` value mapping every literal FROM/COPY --from
     * reference in $imageDependencies to the OCI layout downloaded from the
     * corresponding parent job's artifact, so BuildKit never needs to pull
     * any of those images from Docker Hub during a non-master build. Must
     * be reused unchanged for every Buildx invocation of this node (tested
     * build and OCI export alike), otherwise a later invocation silently
     * resolves a dependency from the registry again.
     *
     * With $blackfire, it also gives the files of BLACKFIRE_JOB as the build context "blackfire".
     *
     * @param array<string, string> $imageDependencies
     */
    private function buildContexts(array $imageDependencies, bool $blackfire): string
    {
        $lines = [];
        foreach ($imageDependencies as $literalRef => $imageId) {
            $lines[] = $literalRef . '=oci-layout://' . $this->getCiImagePath($imageId) . ':' . self::PARENT_OCI_TAG;
        }

        if ($blackfire) {
            $lines[] = 'blackfire=' . self::BLACKFIRE_PATH;
        }

        return implode("\n", $lines);
    }

    /**
     * Command of the image test step, null if the image has no tests in ci/image-tests: make test-image-run, the command
     * of the docs, runs the tests against the image this job built, with the runner that the steps of
     * imageTestRunnerSteps() loaded or built.
     *
     * @param array<string, mixed> $node
     */
    private function imageTests(array $node): ?string
    {
        $this->imageTests ??= new ImageTests($this->rootPath);
        if ($this->imageTests->testFile($node['image']) === null) {
            return null;
        }

        return 'make test-image-run IMAGE=' . $node['id']
            . ' REFERENCE=' . $this->archImage($node['image'], $node['tag']);
    }

    /**
     * Steps of an image job that provide the image test runner: they load the archive of the job IMAGE_TEST_RUNNER_JOB,
     * without a request to Docker Hub. Only if there is none or it does not load, e.g. because that job failed, the job
     * builds the runner itself, from the cache that IMAGE_TEST_RUNNER_JOB writes.
     *
     * @return list<array<string, mixed>>
     */
    private function imageTestRunnerSteps(): array
    {
        return [
            [
                'name' => 'Download the image test runner',
                'id' => 'download-image-test-runner',
                'uses' => self::DOWNLOAD_ARTIFACT_ACTION,
                'continue-on-error' => true,
                'with' => [
                    'name' => $this->imageTestRunnerName(),
                    'path' => dirname(self::IMAGE_TEST_RUNNER_ARCHIVE),
                ],
            ],
            [
                'name' => 'Load the image test runner',
                'id' => 'load-image-test-runner',
                'if' => '${{ steps.download-image-test-runner.outcome == \'success\' }}',
                'continue-on-error' => true,
                // The archive is not needed any more, and the job needs the disk for its own images.
                'run' => 'docker load --input ' . self::IMAGE_TEST_RUNNER_ARCHIVE . ' && rm ' . self::IMAGE_TEST_RUNNER_ARCHIVE,
            ],
            [
                'name' => 'Build the image test runner',
                'if' => '${{ steps.load-image-test-runner.outcome != \'success\' }}',
                'uses' => 'docker/build-push-action@v7',
                'with' => [
                    'context' => '.',
                    'file' => 'ci/image-tests/Dockerfile',
                    'load' => true,
                    'tags' => self::IMAGE_TEST_RUNNER,
                    'cache-from' => self::GHA_CACHE_SCOPE . $this->imageTestRunnerName(),
                ],
            ],
        ];
    }

    /**
     * Steps of an image job that install Blackfire: they download the files of BLACKFIRE_JOB. If the artifact is
     * missing, the directory stays empty and the build downloads the files itself.
     *
     * @return list<array<string, mixed>>
     */
    private function blackfireSteps(): array
    {
        return [
            [
                'name' => 'Create the directory of the Blackfire files',
                'run' => 'mkdir -p ' . self::BLACKFIRE_PATH,
            ],
            [
                'name' => 'Download the Blackfire files',
                'uses' => self::DOWNLOAD_ARTIFACT_ACTION,
                // If the download of the artifact fails, the build downloads the files from blackfire.io.
                'continue-on-error' => true,
                'with' => [
                    'name' => self::BLACKFIRE_JOB,
                    'path' => self::BLACKFIRE_PATH,
                ],
            ],
        ];
    }

    /**
     * The files that BLACKFIRE_JOB downloads for the images that install Blackfire, in the paths of
     * https://blackfire.io/api/v1/releases/: the CLI and the PHP probes for both architectures. The probe is for the
     * PHP version of the tag (e.g. "8.4" or "8.4-alpine"), for Alpine or glibc, and with ZTS from BLACKFIRE_ZTS_FROM. If
     * that rule is wrong for an image, the build of that image downloads its probe from blackfire.io itself.
     *
     * @param iterable<array<string, mixed>> $nodes nodes from FileReader::getInfo()
     * @return list<string>
     */
    public static function blackfireFiles(iterable $nodes): array
    {
        $files = [];
        foreach ($nodes as $node) {
            if (empty($node['blackfire'])) {
                continue;
            }

            if (preg_match('/^(\d+)\.(\d+)(-alpine)?$/', (string)$node['tag'], $matches) !== 1) {
                throw new RuntimeException(sprintf(
                    '%s installs Blackfire, but its tag does not name the PHP version: "<major>.<minor>" or "<major>.<minor>-alpine".',
                    $node['id'],
                ));
            }

            $os = isset($matches[3]) ? 'alpine' : 'linux';
            $version = $matches[1] . '.' . $matches[2];
            $zts = version_compare($version, self::BLACKFIRE_ZTS_FROM, '>=') ? '-zts' : '';
            foreach (self::PLATFORMS as $platform) {
                $files[] = 'cli/linux/' . $platform['arch'];
                $files[] = 'probe/php/' . $os . '/' . $platform['arch'] . '/' . $matches[1] . $matches[2] . $zts;
            }
        }

        $files = array_values(array_unique($files));
        sort($files);
        return $files;
    }

    /**
     * The job BLACKFIRE_JOB: downloads $files from blackfire.io and passes them on as an artifact.
     *
     * @param list<string> $files from blackfireFiles()
     * @return array<string, mixed>
     */
    public function getBlackfireDownloadConfig(array $files): array
    {
        return [
            'name' => 'Download Blackfire',
            'runs-on' => 'ubuntu-latest',
            'timeout-minutes' => self::BLACKFIRE_JOB_TIMEOUT_MINUTES,
            'steps' => [
                [
                    'name' => 'Download the Blackfire files',
                    'env' => [
                        'BLACKFIRE_PATH' => self::BLACKFIRE_PATH,
                        'BLACKFIRE_FILES' => implode("\n", $files),
                    ],
                    'run' => self::BLACKFIRE_DOWNLOAD,
                ],
                [
                    'name' => 'Upload the Blackfire files',
                    'uses' => self::UPLOAD_ARTIFACT_ACTION,
                    'with' => [
                        'name' => self::BLACKFIRE_JOB,
                        'path' => self::BLACKFIRE_PATH,
                        'retention-days' => 1,
                        // A rerun must replace the files of the previous attempt.
                        'overwrite' => true,
                        // The files are compressed already.
                        'compression-level' => 0,
                        // BLACKFIRE_PATH starts with a dot, and upload-artifact ignores hidden files by default.
                        'include-hidden-files' => true,
                        'if-no-files-found' => 'error',
                    ],
                ],
            ],
        ];
    }

    /**
     * Builds the image test runner once per architecture, with the GitHub Actions cache, and passes it on to the image
     * jobs as an artifact. It runs while the first images are built.
     *
     * @return array<string, mixed>
     */
    public function getImageTestRunnerConfig(): array
    {
        return [
            'strategy' => [
                'fail-fast' => false,
                'matrix' => [
                    'include' => self::PLATFORMS,
                ],
            ],
            'name' => 'Image test runner (${{ matrix.arch }})',
            'runs-on' => '${{ matrix.runner }}',
            'steps' => [
                [
                    'uses' => 'actions/checkout@v7',
                    'with' => ['persist-credentials' => false],
                ],
                ['uses' => 'docker/setup-buildx-action@v4'],
                // If the build or the upload fails, e.g. on a transient error of Docker Hub, the job still succeeds: the
                // image jobs that need it run anyway and build the runner themselves. A failed export to the cache does
                // not fail the build (ignore-error), so the archive is still passed on. Checkout and the setup of Buildx
                // have no such fallback: if they fail, the job fails, and the image jobs that need it are skipped.
                [
                    'name' => 'Build the image test runner',
                    'id' => 'build-image-test-runner',
                    'uses' => 'docker/build-push-action@v7',
                    'continue-on-error' => true,
                    'with' => [
                        'context' => '.',
                        'file' => 'ci/image-tests/Dockerfile',
                        'platforms' => '${{ matrix.platform }}',
                        'tags' => self::IMAGE_TEST_RUNNER,
                        'outputs' => 'type=docker,dest=' . self::IMAGE_TEST_RUNNER_ARCHIVE,
                        'cache-from' => self::GHA_CACHE_SCOPE . $this->imageTestRunnerName(),
                        'cache-to' => self::GHA_CACHE_SCOPE . $this->imageTestRunnerName() . ',mode=max,ignore-error=true',
                    ],
                ],
                [
                    'name' => 'Upload the image test runner',
                    'if' => '${{ steps.build-image-test-runner.outcome == \'success\' }}',
                    'uses' => self::UPLOAD_ARTIFACT_ACTION,
                    'continue-on-error' => true,
                    'with' => [
                        'name' => $this->imageTestRunnerName(),
                        'path' => self::IMAGE_TEST_RUNNER_ARCHIVE,
                        'retention-days' => 1,
                        // A rerun must replace the previous attempt's runner.
                        'overwrite' => true,
                        // The layers in the archive are compressed already.
                        'compression-level' => 0,
                        'if-no-files-found' => 'error',
                    ],
                ],
            ],
        ];
    }

    /**
     * Name of the image test runner of one architecture: the name of its artifact and the scope of its cache.
     */
    private function imageTestRunnerName(): string
    {
        return self::IMAGE_TEST_RUNNER . self::ARCH_SUFFIX;
    }

    /**
     * Checks the PHP code in ci/ with GrumPHP: coding standard, PHPStan, Rector, composer audit and PHPUnit.
     * No other job waits for it, so a finding does not stop the images from being built.
     *
     * @return array<string, mixed>
     */
    public function getCodeCheckConfig(): array
    {
        return [
            'name' => 'Check ci/ (GrumPHP and PHPUnit)',
            'runs-on' => 'ubuntu-latest',
            'steps' => [
                [
                    'uses' => 'actions/checkout@v7',
                    'with' => ['persist-credentials' => false],
                ],
                [
                    'name' => 'Run GrumPHP',
                    // The command of the documentation
                    'run' => 'make check',
                ],
            ],
        ];
    }

    /**
     * Uploads the page and the short description of every Docker Hub repository (docs/dockerhub/, written by
     * ci/console generate:dockerhub) after a push to master and on a manual run, only in webdevops/Dockerfile: pull
     * requests get no secrets, the nightly run changes no page, and a fork must not overwrite the pages. The builds
     * that .github/workflows/php-upstream.yaml starts (actor github-actions[bot]) skip it too: that workflow starts no
     * further build for hours after one of them failed, and a failed upload must not hold back new PHP releases.
     *
     * The job waits for no image and no image waits for it: a failed build does not hold back the pages, a failed
     * upload no image. Each repository is a step that runs even if an earlier one failed, so one rejected page does not
     * keep the others from being updated; the job then fails.
     *
     * Docker Hub only changes the description for a user with admin rights on the repository, with a password or a
     * personal access token with the scope Read/Write/Delete. The steps call the API of Docker Hub themselves, as
     * peter-evans/dockerhub-description does, so that no action from outside GitHub gets the token.
     *
     * @param list<Repository> $repositories
     * @return array<string, mixed>
     */
    public function getDockerHubDescriptionConfig(array $repositories): array
    {
        $steps = [
            [
                'uses' => 'actions/checkout@v7',
                'with' => ['persist-credentials' => false],
            ],
            [
                'name' => 'Log in to Docker Hub',
                'id' => 'login',
                'shell' => 'bash',
                'env' => [
                    'DOCKERHUB_USERNAME' => '${{ secrets.DOCKERHUB_USERNAME }}',
                    'DOCKERHUB_TOKEN' => '${{ secrets.DOCKERHUB_TOKEN }}',
                ],
                'run' => self::DOCKER_HUB_LOGIN,
            ],
        ];
        foreach ($repositories as $repository) {
            $image = 'webdevops/' . $repository->name;
            $steps[] = [
                'name' => $image,
                'if' => '${{ !cancelled() && steps.login.outcome == \'success\' }}',
                'shell' => 'bash',
                'env' => [
                    'REPOSITORY' => $image,
                    'PAGE' => $repository->pagePath(),
                    'SHORT_DESCRIPTION' => $repository->shortDescription,
                ],
                'run' => self::DOCKER_HUB_UPLOAD,
            ];
        }

        return [
            'name' => 'Update the Docker Hub pages',
            'if' => '${{ github.repository == \'webdevops/Dockerfile\' && github.ref == \'refs/heads/master\''
                . " && (github.event_name == 'push'"
                . " || (github.event_name == 'workflow_dispatch' && github.actor != 'github-actions[bot]')) }}",
            'runs-on' => 'ubuntu-latest',
            'env' => ['DOCKER_HUB_API' => 'https://hub.docker.com/v2'],
            'steps' => $steps,
        ];
    }

    /**
     * The first job, which checks that the generated files are up to date.
     *
     * @return array<string, mixed>
     */
    public function getValidationConfig(): array
    {
        return [
            'name' => 'Validate Automation',
            'runs-on' => 'ubuntu-latest',
            'steps' => [
                [
                    'uses' => 'actions/checkout@v7',
                    'with' => ['persist-credentials' => false],
                ],
                [
                    'name' => 'Validate that the generated files are up to date',
                    'run' => implode("\n", [
                        // The command of the documentation
                        'make generate',
                        // A changed or a new file fails the step
                        'git status --porcelain',
                        'git diff --exit-code --color=always',
                        'test -z "$(git status --porcelain)"',
                    ]),
                ],
            ],
        ];
    }
}
