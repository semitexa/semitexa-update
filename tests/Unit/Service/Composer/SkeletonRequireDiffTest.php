<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Service\Composer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Update\Application\Service\Composer\P2MetadataExpander;
use Semitexa\Update\Application\Service\Composer\SkeletonRequireDiff;

final class SkeletonRequireDiffTest extends TestCase
{
    private string $projectRoot = '';

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/skeleton-require-diff-' . uniqid();
        mkdir($this->projectRoot);
    }

    protected function tearDown(): void
    {
        @unlink($this->projectRoot . '/composer.json');
        @unlink($this->projectRoot . '/vendor/composer/installed.json');
        @rmdir($this->projectRoot . '/vendor/composer');
        @rmdir($this->projectRoot . '/vendor');
        @rmdir($this->projectRoot);
    }

    /**
     * A package vendor already holds came as a dependency of another one, as
     * semitexa/installer comes with semitexa/update: proposing to require it
     * told the project to add what composer had just installed (20.11).
     *
     * @param array<mixed> $installedJson
     */
    #[Test]
    #[DataProvider('installedJsonFormats')]
    public function aPackageVendorAlreadyHoldsIsNotProposed(array $installedJson): void
    {
        $this->writeComposerJson(['semitexa/update' => '2026.11.20.0947']);
        mkdir($this->projectRoot . '/vendor/composer', 0777, true);
        file_put_contents($this->projectRoot . '/vendor/composer/installed.json', json_encode($installedJson, JSON_THROW_ON_ERROR));
        $diff = $this->diff([
            'semitexa/ultimate' => [[
                'version' => '2026.11.20.0947',
                'require' => [
                    'semitexa/update' => '2026.11.20.0947',
                    'semitexa/installer' => '2026.11.20.0947',
                    'semitexa/media' => '2026.11.20.0947',
                ],
            ]],
        ]);

        $missing = $diff->missingPackages($this->projectRoot);

        self::assertNotNull($missing);
        self::assertSame(['semitexa/media'], array_map(static fn ($package): string => $package->name, $missing), 'the installed dependency is left out, the absent package is still proposed');
    }

    /** @return array<string, array{array<mixed>}> */
    public static function installedJsonFormats(): array
    {
        $packages = [['name' => 'semitexa/update', 'version' => '2026.11.20.0947'], ['name' => 'semitexa/installer', 'version' => '2026.11.20.0947']];

        return [
            'Composer 2 wraps the list' => [['packages' => $packages, 'dev' => true]],
            'Composer 1 is the list' => [$packages],
        ];
    }

    /** id-update-offers-missing-dev-tools: a project made before the skeleton gained phpstan never got it. */
    #[Test]
    public function proposesTheSkeletonsDevToolsTheProjectLacks(): void
    {
        $this->writeComposerJson(['semitexa/core' => '2026.07.01.0000'], ['phpunit/phpunit' => '^12.0']);
        $diff = $this->diff([
            'semitexa/ultimate' => [[
                'version' => '2026.12.18.1200',
                'require' => ['semitexa/core' => '2026.12.18.1200'],
                'require-dev' => ['phpstan/phpstan' => '2.1.40', 'phpunit/phpunit' => '12.5.0'],
            ]],
        ]);

        $missing = $diff->missingPackages($this->projectRoot);

        self::assertNotNull($missing);
        self::assertSame([['phpstan/phpstan', '2.1.40', true]], array_map(static fn ($p): array => [$p->name, $p->pinnedVersion, $p->dev], $missing), 'the declared one is left out; the skeleton pins the version');
    }

    #[Test]
    public function proposesSkeletonPackagesTheProjectNeverDeclared(): void
    {
        $this->writeComposerJson(['semitexa/core' => '2026.07.01.0000']);

        $diff = $this->diff([
            'semitexa/ultimate' => [[
                'version' => '2026.07.22.1910',
                'require' => [
                    'php' => '^8.4',
                    'semitexa/core' => '2026.07.22.1910',
                    'semitexa/media' => '2026.07.22.1910',
                ],
            ]],
            'semitexa/media' => [[
                'version' => '2026.07.22.1910',
                'description' => 'Image-first media asset management',
            ]],
        ]);

        $missing = $diff->missingPackages($this->projectRoot);

        self::assertNotNull($missing);
        self::assertCount(1, $missing);
        self::assertSame('semitexa/media', $missing[0]->name);
        self::assertSame('2026.07.22.1910', $missing[0]->pinnedVersion);
        self::assertSame('Image-first media asset management', $missing[0]->description);
    }

    /** A light project was made without most of ultimate's packages: told to add them on every update, nobody reads the advice. */
    #[Test]
    public function aProjectIsMeasuredAgainstTheSkeletonItNames(): void
    {
        $rows = [
            'semitexa/ultimate' => [['version' => '2027.01.05.1000', 'require' => ['semitexa/core' => '2027.01.05.1000', 'semitexa/os' => '2027.01.05.1000']]],
            'semitexa/essential' => [['version' => '2027.01.05.1000', 'require' => ['semitexa/core' => '2027.01.05.1000', 'semitexa/theme' => '2027.01.05.1000']]],
        ];
        $proposed = fn (): ?array => ($missing = $this->diff($rows)->missingPackages($this->projectRoot)) === null ? null : array_column($missing, 'name');

        $this->writeComposerJson(['semitexa/core' => '2026.12.31.0130'], extra: ['semitexa' => ['skeleton' => 'semitexa/essential']]);
        self::assertSame(['semitexa/theme'], $proposed());
        self::assertSame('semitexa/essential', SkeletonRequireDiff::skeletonOf($this->projectRoot));

        $this->writeComposerJson(['semitexa/core' => '2026.12.31.0130']);
        self::assertSame(['semitexa/os'], $proposed(), 'a project that names none is one of ultimate\'s, as before');
    }

    /** @param array<mixed> $extra */
    #[Test]
    #[DataProvider('skeletonsNotOfOurs')]
    public function aNameThatIsNotOneOfOurPackagesIsNotAsked(array $extra): void
    {
        $this->writeComposerJson(['semitexa/core' => '2026.12.31.0130'], extra: $extra);

        self::assertSame('semitexa/ultimate', SkeletonRequireDiff::skeletonOf($this->projectRoot));
    }

    /** @return array<string, array{array<mixed>}> */
    public static function skeletonsNotOfOurs(): array
    {
        return [
            'another vendor' => [['semitexa' => ['skeleton' => 'acme/app']]],
            'a path' => [['semitexa' => ['skeleton' => 'semitexa/../../acme/app']]],
            'a line break after the name' => [['semitexa' => ['skeleton' => "semitexa/essential\n"]]],
            'not a text' => [['semitexa' => ['skeleton' => ['semitexa/essential']]]],
            'not a map' => [['semitexa' => 'semitexa/essential']],
        ];
    }

    #[Test]
    public function requireDevDeclarationsCountAsDeclared(): void
    {
        $this->writeComposerJson([], ['semitexa/testing' => '*']);

        $diff = $this->diff([
            'semitexa/ultimate' => [[
                'version' => '2026.07.22.1910',
                'require' => ['semitexa/testing' => '2026.07.22.1910'],
            ]],
        ]);

        self::assertSame([], $diff->missingPackages($this->projectRoot));
    }

    #[Test]
    public function usesTheLatestStableSkeletonReleaseAfterP2Expansion(): void
    {
        $this->writeComposerJson([]);

        // p2-minified: newest row first and complete, older row is a diff.
        $diff = $this->diff([
            'semitexa/ultimate' => [
                [
                    'version' => '2026.07.22.1910',
                    'require' => ['semitexa/media' => '2026.07.22.1910'],
                ],
                [
                    'version' => '2026.07.20.0639',
                    'require' => '__unset',
                ],
            ],
            'semitexa/media' => [[
                'version' => '2026.07.22.1910',
                'description' => 'Media',
            ]],
        ]);

        $missing = $diff->missingPackages($this->projectRoot);

        self::assertNotNull($missing);
        self::assertSame(['semitexa/media'], array_column($missing, 'name'));
        self::assertSame('2026.07.22.1910', $missing[0]->pinnedVersion);
    }

    #[Test]
    public function unreachableUpstreamYieldsNullNotFailure(): void
    {
        $this->writeComposerJson([]);

        $diff = $this->diff([]);

        self::assertNull($diff->missingPackages($this->projectRoot));
    }

    #[Test]
    public function unparsableLocalComposerJsonYieldsNoAdvisory(): void
    {
        file_put_contents($this->projectRoot . '/composer.json', '{not-json');

        $diff = $this->diff([
            'semitexa/ultimate' => [[
                'version' => '2026.07.22.1910',
                'require' => ['semitexa/media' => '2026.07.22.1910'],
            ]],
        ]);

        self::assertNull($diff->missingPackages($this->projectRoot), 'a broken composer.json must not propose everything');
    }

    #[Test]
    public function missingLocalComposerJsonYieldsNoAdvisory(): void
    {
        $diff = $this->diff([
            'semitexa/ultimate' => [[
                'version' => '2026.07.22.1910',
                'require' => ['semitexa/media' => '2026.07.22.1910'],
            ]],
        ]);

        self::assertNull($diff->missingPackages($this->projectRoot));
    }

    #[Test]
    public function p2ExpanderInheritsAndUnsetsFields(): void
    {
        $expanded = P2MetadataExpander::expand([
            ['version' => '2', 'require' => ['a' => '1'], 'description' => 'x'],
            ['version' => '1', 'description' => '__unset'],
        ]);

        self::assertSame(['a' => '1'], $expanded[1]['require']);
        self::assertArrayNotHasKey('description', $expanded[1]);
        self::assertSame('x', $expanded[0]['description']);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $rowsByPackage
     */
    private function diff(array $rowsByPackage): SkeletonRequireDiff
    {
        return new SkeletonRequireDiff(
            fetchRows: static fn (string $package): ?array => $rowsByPackage[$package] ?? null,
        );
    }

    /**
     * @param array<string, string> $require
     * @param array<string, string> $requireDev
     * @param array<mixed> $extra
     */
    private function writeComposerJson(array $require, array $requireDev = [], array $extra = []): void
    {
        file_put_contents($this->projectRoot . '/composer.json', json_encode([
            'name' => 'consumer/app',
            'require' => (object) $require,
            'require-dev' => (object) $requireDev,
            'extra' => (object) $extra,
        ], JSON_THROW_ON_ERROR));
    }
}
