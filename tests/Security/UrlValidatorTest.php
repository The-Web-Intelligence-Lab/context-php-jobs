<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Security;

use PHPUnit\Framework\TestCase;
use WIL\ContextJobs\Exception\InvalidUrlException;
use WIL\ContextJobs\Security\UrlValidator;

final class UrlValidatorTest extends TestCase
{
    public function testAcceptsPublicHttpAndHttpsIpLiterals(): void
    {
        $validator = new UrlValidator();

        self::assertSame('https://8.8.8.8/jobs', $validator->validate(' https://8.8.8.8/jobs '));
        self::assertSame('http://1.1.1.1', $validator->validate('http://1.1.1.1'));
    }

    public function testRejectsUnsupportedMalformedAndNonPublicHostNames(): void
    {
        $validator = new UrlValidator();

        foreach ([
            '',
            'ftp://8.8.8.8',
            'https:///jobs',
            'https://user:pass@8.8.8.8',
            'http://localhost',
            'https://app.localhost',
            'http://internal',
        ] as $url) {
            try {
                $validator->validate($url);
                self::fail(\sprintf('Expected "%s" to be rejected.', $url));
            } catch (InvalidUrlException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testRejectsPrivateAndObfuscatedIpAddresses(): void
    {
        $validator = new UrlValidator();

        foreach (['http://127.0.0.1', 'http://10.0.0.1', 'http://169.254.169.254', 'http://2130706433'] as $url) {
            try {
                $validator->validate($url);
                self::fail(\sprintf('Expected "%s" to be rejected.', $url));
            } catch (InvalidUrlException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testAppliesHostAllowAndDenyListsBeforeDnsResolution(): void
    {
        $allowList = new UrlValidator(allowedHosts: ['8.8.8.8']);
        self::assertSame('https://8.8.8.8', $allowList->validate('https://8.8.8.8'));

        $denyList = new UrlValidator(blockedHosts: ['example.com']);
        $this->expectException(InvalidUrlException::class);
        $denyList->validate('https://jobs.example.com');
    }

    public function testRejectsUrlsLongerThanTheConfiguredMaximum(): void
    {
        $this->expectException(InvalidUrlException::class);
        (new UrlValidator())->validate('https://8.8.8.8/' . str_repeat('a', UrlValidator::MAX_LENGTH));
    }

    public function testNormalizesObfuscatedIpv4Literals(): void
    {
        self::assertSame('127.0.0.1', UrlValidator::normalizeIpLiteral('2130706433'));
        self::assertSame('127.0.0.1', UrlValidator::normalizeIpLiteral('0x7f000001'));
    }
}
