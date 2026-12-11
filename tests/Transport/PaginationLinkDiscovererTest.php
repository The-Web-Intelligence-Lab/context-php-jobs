<?php

declare(strict_types=1);

namespace WIL\ContextJobs\Tests\Transport;

use PHPUnit\Framework\TestCase;
use WIL\ContextJobs\Transport\PaginationLinkDiscoverer;

final class PaginationLinkDiscovererTest extends TestCase
{
    public function testFindsNextAndNumberedPaginationLinksFromMarkdownAndHtml(): void
    {
        $discoverer = new PaginationLinkDiscoverer();

        $urls = $discoverer->discover(
            '[Suivant](/jobs?page=2) [Archive](/jobs/archive)'
            . '<a rel="next" href="/jobs?page=3">Next</a>',
            'https://example.com/jobs',
        );

        self::assertSame([
            'https://example.com/jobs?page=3',
            'https://example.com/jobs?page=2',
        ], $urls);
    }

    public function testDoesNotTreatOrdinaryJobLinksAsPagination(): void
    {
        $discoverer = new PaginationLinkDiscoverer();

        self::assertSame([], $discoverer->discover(
            '[Backend Engineer](/jobs/backend-engineer-123) [Company](/about)',
            'https://example.com/jobs',
        ));
    }
}
