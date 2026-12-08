<?php

declare(strict_types=1);

namespace Webdevops\Build\ImageTests\Checks;

use Webdevops\Build\ImageTests\ImageTestCase;

/**
 * The TLS protocols of the web server on port 443, see vhost.ssl.conf: TLS 1.2 and 1.3, not older ones, and, with
 * OpenSSL 3.5 (Alpine, Debian 13), the hybrid post-quantum key exchange X25519MLKEM768, which a client of OpenSSL 3.5
 * offers first. The client is the openssl command of the image, in the container of the class.
 *
 * @phpstan-require-extends ImageTestCase
 */
trait TlsProtocolChecks
{
    private const string TLS_CLIENT = 'openssl s_client -connect localhost:443 -servername localhost';

    public function testWebServerSpeaksTls13WithThePostQuantumKeyExchange(): void
    {
        $output = $this->eventuallyTlsOutput(self::TLS_CLIENT . ' -tls1_3');
        self::assertMatchesRegularExpression('/^New, TLSv1\.3, Cipher is /m', $output);
        if (!str_contains($this->stdout('openssl list -kem-algorithms'), 'X25519MLKEM768')) {
            // OpenSSL 3.0 of Debian 12 has no ML-KEM
            return;
        }

        self::assertStringContainsString('Negotiated TLS1.3 group: X25519MLKEM768', $output);
    }

    public function testWebServerSpeaksTls12(): void
    {
        self::assertMatchesRegularExpression('/^New, TLSv1\.2, Cipher is /m', $this->eventuallyTlsOutput(self::TLS_CLIENT . ' -tls1_2'));
    }

    /**
     * TLS 1.1 and 1.0 are refused; the client lowers its own security level, which would refuse them by itself.
     */
    public function testWebServerRefusesTls11AndOlder(): void
    {
        $this->eventuallyTlsOutput(self::TLS_CLIENT . ' -tls1_2');
        foreach (['-tls1_1', '-tls1'] as $protocol) {
            $result = $this->execute(self::TLS_CLIENT . ' ' . $protocol . ' -cipher DEFAULT@SECLEVEL=0 < /dev/null');
            self::assertNotSame(0, $result->exitCode, $result->describe());
        }
    }

    /**
     * The output of the openssl client once the web server answers on port 443.
     */
    private function eventuallyTlsOutput(string $command): string
    {
        $output = '';
        $this->eventually(function () use ($command, &$output): void {
            $result = $this->execute($command . ' < /dev/null 2>&1');
            self::assertSame(0, $result->exitCode, $result->describe());
            $output = $result->stdout;
        });
        return $output;
    }
}
