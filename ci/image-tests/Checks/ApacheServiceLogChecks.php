<?php

declare(strict_types=1);

namespace Webdevops\Build\ImageTests\Checks;

use Webdevops\Build\ImageTests\ImageTestCase;

/**
 * SERVICE_APACHE_ACCESS_LOG and SERVICE_APACHE_ERROR_LOG, see docs/environment-variables.md#logs-of-the-services. Only
 * in webdevops/php-apache: the -dev images built on it have the same hooks, see AGENTS.md.
 *
 * @phpstan-require-extends ImageTestCase
 */
trait ApacheServiceLogChecks
{
    private const string APACHE_SERVICE_LOG_URL = 'http://localhost/';

    /**
     * SERVICE_APACHE_ACCESS_LOG and SERVICE_APACHE_ERROR_LOG, in a container of its own: Apache writes its access log
     * and its errors to these files, created as root:root 0644, and no longer to the container log. A file it may not
     * read gets 403 and an error. SERVICE_APACHE_ACCESS_LOG=/dev/null turns the access log off.
     */
    public function testApacheLogsToTheFilesOfItsLogVariables(): void
    {
        $access = '/tmp/image-test-apache-access.log';
        $error = '/tmp/image-test-apache-error.log';
        $container = $this->startTestContainer('apache-log-files', ['SERVICE_APACHE_ACCESS_LOG' => $access, 'SERVICE_APACHE_ERROR_LOG' => $error]);
        // wait for the web server: / of the empty /app may answer 403
        $this->eventually(function () use ($container): void {
            self::assertNotSame('000', $this->statusCode(self::APACHE_SERVICE_LOG_URL, container: $container));
        });
        $this->assertCommandSucceeds('touch /app/image-test-forbidden.html && chmod 000 /app/image-test-forbidden.html', $container);
        self::assertSame('403', $this->statusCode('http://localhost/image-test-forbidden.html', container: $container));
        $this->eventually(function () use ($container, $access, $error): void {
            self::assertMatchesRegularExpression('#"GET /image-test-forbidden\.html HTTP/1\.1" 403 #', $this->stdout('cat ' . $access, $container));
            self::assertMatchesRegularExpression('#AH00132: .*image-test-forbidden\.html#', $this->stdout('cat ' . $error, $container));
        });
        self::assertSame("644 root:root\n644 root:root\n", $this->stdout("stat -c '%a %U:%G' " . $access . ' ' . $error, $container));
        self::assertStringNotContainsString('image-test-forbidden.html', $container->logs());

        $silent = $this->startTestContainer('apache-log-dev-null', ['SERVICE_APACHE_ACCESS_LOG' => '/dev/null']);
        // wait for the web server: / of the empty /app may answer 403
        $this->eventually(function () use ($silent): void {
            self::assertNotSame('000', $this->statusCode(self::APACHE_SERVICE_LOG_URL, container: $silent));
        });
        $this->assertCommandSucceeds('touch /app/image-test-forbidden.html && chmod 000 /app/image-test-forbidden.html', $silent);
        self::assertSame('403', $this->statusCode('http://localhost/image-test-forbidden.html', container: $silent));
        $this->eventually(function () use ($silent): void {
            // the error still reaches the container log
            self::assertMatchesRegularExpression('#AH00132: .*image-test-forbidden\.html#', $silent->logStreams()[1]);
        });
        self::assertStringNotContainsString('"GET /image-test-forbidden.html', $silent->logs());
    }

    /**
     * A restart at which the file of SERVICE_APACHE_ACCESS_LOG can no longer be written, here because a directory took
     * its place, brings the access log back to the container log: the hook restores the configuration of the image at
     * every start, so Apache does not keep the path of the first start and fails to open it.
     */
    public function testApacheAccessLogBackInTheContainerLogAfterARestartWhenItsFileCannotBeWritten(): void
    {
        $file = '/tmp/image-test-apache-restart.log';
        $container = $this->startTestContainer('apache-log-restart', ['SERVICE_APACHE_ACCESS_LOG' => $file]);
        $this->eventually(function () use ($container): void {
            self::assertNotSame('000', $this->statusCode(self::APACHE_SERVICE_LOG_URL, container: $container));
        });
        $this->assertCommandSucceeds('rm -f ' . $file . ' && mkdir ' . $file, $container);
        $container->restart();
        $this->eventually(function () use ($container): void {
            $this->execute('curl --silent --output /dev/null http://localhost/image-test-after-restart', $container);
            self::assertMatchesRegularExpression('#"GET /image-test-after-restart HTTP/1\.1" \d{3} #', $container->logStreams()[0]);
        });
    }
}
