<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Packaging\Releases;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Update\Application\Service\Packaging\Releases\Support\GitRepositoryUrl;

/**
 * Review of update#136: a token can be any segment of a repository URL's
 * path, and the reduced form reaches status output and its JSON. The path
 * is never shown; scheme, host and port still name the source.
 */
final class GitRepositoryUrlReducedTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        yield 'https, token in an earlier segment' => ['https://git.invalid/glpat-t0k3n/semitexa-core.git', 'https://git.invalid/***'];
        yield 'https, token as the last segment' => ['https://git.invalid/glpat-t0k3n', 'https://git.invalid/***'];
        yield 'https with port and credentials' => ['https://deploy:s3cr3t@git.invalid:8443/glpat-t0k3n/r.git', 'https://***@git.invalid:8443/***'];
        yield 'ssh' => ['ssh://git@git.invalid/glpat-t0k3n/r.git', 'ssh://***@git.invalid/***'];
        yield 'scp, token in an earlier segment' => ['git@git.invalid:glpat-t0k3n/semitexa-core.git', '***@git.invalid:***'];
        yield 'scp, token as the whole path' => ['git@git.invalid:glpat-t0k3n', '***@git.invalid:***'];
        yield 'no path at all' => ['https://git.invalid', 'https://git.invalid'];
    }

    #[Test]
    #[DataProvider('urls')]
    public function the_path_is_never_shown(string $url, string $shown): void
    {
        self::assertSame($shown, GitRepositoryUrl::reduced($url));
        self::assertStringNotContainsString('t0k3n', (string) GitRepositoryUrl::reduced($url));
    }
}
