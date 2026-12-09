<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Security;

use PHPUnit\Framework\TestCase;
use WIL\ContextJobs\Security\ContentSanitizer;

final class ContentSanitizerTest extends TestCase
{
    public function testSanitizesSpreadsheetFormulasAndSecretsInJobFields(): void
    {
        $sanitizer = new ContentSanitizer();
        $jobs = $sanitizer->sanitizeJobs([[
            'title' => '=1+2',
            'company' => '@SUM(A1:A10)',
            'description' => 'API key: sk-test-12345',
        ]]);

        self::assertSame("'=1+2", $jobs[0]['title']);
        self::assertSame("'@SUM(A1:A10)", $jobs[0]['company']);
        self::assertStringContainsString('[REDACTED]', $jobs[0]['description']);
        self::assertStringNotContainsString('sk-test-12345', $jobs[0]['description']);
    }

    public function testRemovesControlCharactersAndTruncatesLongValues(): void
    {
        $sanitized = ContentSanitizer::sanitizeString("Job\x00Title");
        self::assertSame('JobTitle', $sanitized);

        $longValue = str_repeat('a', ContentSanitizer::MAX_FIELD_LENGTH + 10);
        self::assertSame(ContentSanitizer::MAX_FIELD_LENGTH, \strlen(ContentSanitizer::sanitizeString($longValue)));
    }

    public function testSanitizesNestedValuesAndDropsUnsafeKeys(): void
    {
        $result = ContentSanitizer::sanitizeArray([
            'safe key' => ['child' => 'value'],
            "\x00" => 'dropped',
            'number' => 42,
        ]);

        self::assertSame(['safekey' => ['child' => 'value'], 'number' => 42], $result);
    }

    public function testEscapesHtmlForHtmlOutputContexts(): void
    {
        self::assertSame('&lt;script&gt;&quot;x&quot;&lt;/script&gt;', ContentSanitizer::escapeHtml('<script>"x"</script>'));
    }

    public function testSanitizesFormulaLikeNegativeValues(): void
    {
        self::assertSame("'-1+2", ContentSanitizer::sanitizeString('-1+2'));
        self::assertSame('-senior engineer', ContentSanitizer::sanitizeString('-senior engineer'));
    }
}
