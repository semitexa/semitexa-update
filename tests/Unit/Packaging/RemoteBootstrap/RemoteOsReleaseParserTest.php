<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Packaging\RemoteBootstrap;

use PHPUnit\Framework\TestCase;
use Semitexa\Update\Application\Service\Packaging\RemoteBootstrap\Support\RemoteOsReleaseParser;

final class RemoteOsReleaseParserTest extends TestCase
{
    public function testParsesOsReleaseContent(): void
    {
        $info = (new RemoteOsReleaseParser())->parse(<<<TEXT
ID=ubuntu
VERSION_ID="22.04"
PRETTY_NAME="Ubuntu 22.04.5 LTS"
TEXT);

        self::assertSame('ubuntu', $info->id);
        self::assertSame('22.04', $info->versionId);
        self::assertSame('Ubuntu 22.04.5 LTS', $info->prettyName);
    }

    /** Without /u, \R takes the second byte of «х» for the end of a line. */
    public function testALetterIsNoEndOfALine(): void
    {
        $info = (new RemoteOsReleaseParser())->parse("ID=debian\r\nVERSION_ID=\"12\"\r\nPRETTY_NAME=\"Дебіан «Птах» 12\"\r\n");

        self::assertSame(['debian', '12', 'Дебіан «Птах» 12'], [$info->id, $info->versionId, $info->prettyName]);
    }
}
