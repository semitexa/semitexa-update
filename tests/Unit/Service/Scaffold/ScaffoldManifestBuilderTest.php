<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Service\Scaffold;

use PHPUnit\Framework\TestCase;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldHasher;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldManifestBuilder;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldManifestLoader;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldManifestPolicy;
use Semitexa\Update\Domain\Enum\ScaffoldFileCategory;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldManifest;
use Semitexa\Installer\Application\Service\Scaffold as InstallerScaffold;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;

final class ScaffoldManifestBuilderTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/semitexa-builder-' . bin2hex(random_bytes(8));
        mkdir($this->tmp . '/bin', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rrm($this->tmp);
    }

    public function testHashIsDeterministicForRawBytes(): void
    {
        file_put_contents($this->tmp . '/bin/semitexa', "#!/usr/bin/env bash\nexit 0\n");
        $h1 = (new ScaffoldHasher())->hashFile($this->tmp . '/bin/semitexa');
        $h2 = (new ScaffoldHasher())->hashFile($this->tmp . '/bin/semitexa');
        self::assertSame($h1, $h2);
        self::assertSame(hash('sha256', "#!/usr/bin/env bash\nexit 0\n"), $h1);
    }

    public function testBuildIncludesEveryPolicyEntryFound(): void
    {
        // verify:accept-test-change from step 2.5 of one source for bin/semitexa this policy holds the agent docs only; bin/semitexa's critical/executable flags are pinned on the installer's shipped manifest (testManifestIncludesBinSemitexaMarkedCritical, ShippedManifestPolicyTest)
        $this->writeFullScaffold();

        $manifest = (new ScaffoldManifestBuilder())->build($this->tmp);

        self::assertSame(ScaffoldManifest::SCHEMA_VERSION, $manifest->schemaVersion);
        $policy = array_keys((new ScaffoldManifestPolicy())->defaults());
        sort($policy);
        self::assertSame($policy, $manifest->paths());

        $agents = $manifest->entryByPath('AGENTS.md');
        self::assertNotNull($agents);
        self::assertFalse($agents->critical);
        self::assertFalse($agents->preserveExecutable);
        self::assertTrue($agents->autoUpdate);
        self::assertSame(ScaffoldFileCategory::AgentDocs, $agents->category);
        self::assertSame([], $agents->previousSha256, 'No prior manifest → previous_sha256 starts empty');
    }

    /** A runtime file is semitexa/installer's from step 2.5: this package's policy no longer categorises it. */
    public function testBuildRefusesARuntimeFileTheInstallerOwns(): void
    {
        $this->writeFullScaffold();
        file_put_contents($this->tmp . '/bin/semitexa', "#!/usr/bin/env bash\nexit 0\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('uncategorised files (add them to ScaffoldManifestPolicy first): bin/semitexa');
        (new ScaffoldManifestBuilder())->build($this->tmp);
    }

    public function testBuildAbortsOnUncategorisedScaffoldFile(): void
    {
        $this->writeFullScaffold();
        file_put_contents($this->tmp . '/surprise.txt', 'who am i');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('uncategorised files');
        (new ScaffoldManifestBuilder())->build($this->tmp);
    }

    public function testPreviousHashesAccumulateAcrossRebuilds(): void
    {
        $this->writeFullScaffold(agentsContent: "# AGENTS v1\n");
        $prior = (new ScaffoldManifestBuilder())->build($this->tmp);
        $v1Hash = $prior->entryByPath('AGENTS.md')?->currentSha256;
        self::assertSame(hash('sha256', "# AGENTS v1\n"), $v1Hash);

        file_put_contents($this->tmp . '/AGENTS.md', "# AGENTS v2\n");
        $rebuilt = (new ScaffoldManifestBuilder())->build($this->tmp, prior: $prior);

        $agents = $rebuilt->entryByPath('AGENTS.md');
        self::assertNotNull($agents);
        self::assertSame(hash('sha256', "# AGENTS v2\n"), $agents->currentSha256);
        self::assertSame([$v1Hash], $agents->previousSha256, 'Old current hash must roll into previous_sha256');
    }

    public function testRebuildWithIdenticalContentPreservesPreviousChain(): void
    {
        $this->writeFullScaffold();
        $v1 = (new ScaffoldManifestBuilder())->build($this->tmp);
        $v2 = (new ScaffoldManifestBuilder())->build($this->tmp, prior: $v1);

        $agents = $v2->entryByPath('AGENTS.md');
        $priorAgents = $v1->entryByPath('AGENTS.md');
        self::assertNotNull($agents);
        self::assertNotNull($priorAgents);
        self::assertSame($priorAgents->currentSha256, $agents->currentSha256);
        self::assertSame($priorAgents->previousSha256, $agents->previousSha256);
    }

    public function testGeneratedAtCanBeFixedForReproducibility(): void
    {
        $this->writeFullScaffold();
        $manifest = (new ScaffoldManifestBuilder())->build($this->tmp, generatedAt: '2026-05-11T15:30:00+00:00');
        self::assertSame('2026-05-11T15:30:00+00:00', $manifest->generatedAt);
    }

    public function testBuildOutputRoundtripsThroughLoader(): void
    {
        $this->writeFullScaffold();
        $built = (new ScaffoldManifestBuilder())->build($this->tmp, generatedAt: '2026-05-11T15:30:00+00:00');

        $tmpJson = sys_get_temp_dir() . '/built-' . bin2hex(random_bytes(8)) . '.json';
        file_put_contents($tmpJson, json_encode($built->toArray()));

        $reloaded = (new ScaffoldManifestLoader())->load($tmpJson);
        self::assertSame($built->paths(), $reloaded->paths());
        foreach ($built->entries as $path => $expected) {
            $actual = $reloaded->entryByPath($path);
            self::assertNotNull($actual);
            self::assertSame($expected->currentSha256, $actual->currentSha256);
            self::assertSame($expected->previousSha256, $actual->previousSha256);
            self::assertSame($expected->category, $actual->category);
            self::assertSame($expected->critical, $actual->critical);
            self::assertSame($expected->preserveExecutable, $actual->preserveExecutable);
        }

        @unlink($tmpJson);
    }

    public function testShippedManifestMatchesRealScaffoldContent(): void
    {
        // This package's source, rebuilt from its own files, names the same
        // paths with the same current hashes as its shipped manifest.
        // verify:accept-test-change from step 2.5 of one source for bin/semitexa semitexa/installer builds its manifest from its own policy, which this builder no longer holds; its tools/build-manifest.php --check and check-manifest.php answer for it, and ShippedManifestPolicyTest still checks its hashes byte for byte
        $sources = array_values(array_filter(
            UpdateRunnerFactory::scaffoldSources(dirname(__DIR__, 4)),
            static fn ($source): bool => $source->name === 'semitexa/update',
        ));
        self::assertCount(1, $sources);
        foreach ($sources as $source) {
            $shipped = (new ScaffoldManifestLoader())->load($source->manifestPath);
            $rebuilt = (new ScaffoldManifestBuilder())->build($source->root, generatedAt: $shipped->generatedAt);

            self::assertSame(
                $shipped->paths(),
                $rebuilt->paths(),
                "{$source->name}: the shipped manifest and its scaffold dir disagree on which files exist.",
            );
            foreach ($shipped->entries as $path => $shippedEntry) {
                self::assertSame(
                    $shippedEntry->currentSha256,
                    $rebuilt->entryByPath($path)?->currentSha256,
                    "{$source->name}: the shipped current_sha256 for {$path} is stale — run bin/semitexa update:scaffold:rebuild.",
                );
            }
        }
    }

    public function testManifestIncludesBinSemitexaMarkedCritical(): void
    {
        // bin/semitexa is semitexa/installer's since step 2 of one source for bin/semitexa.
        $shipped = (new ScaffoldManifestLoader())->load(InstallerScaffold::manifestPath());
        $bin = $shipped->entryByPath('bin/semitexa');
        self::assertNotNull($bin);
        self::assertTrue($bin->critical);
        self::assertTrue($bin->preserveExecutable);
        self::assertSame(ScaffoldFileCategory::Executable, $bin->category);
    }

    private function writeFullScaffold(?string $agentsContent = null): void
    {
        file_put_contents($this->tmp . '/AGENTS.md', $agentsContent ?? "# AGENTS\n");
        foreach ((new ScaffoldManifestPolicy())->defaults() as $relative => $_) {
            $absolute = $this->tmp . '/' . $relative;
            $dir = dirname($absolute);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            if (!is_file($absolute)) {
                file_put_contents($absolute, "# stub for {$relative}\n");
            }
        }
    }

    private function rrm(string $path): void
    {
        if (!is_dir($path)) {
            @unlink($path);
            return;
        }
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iter as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($path);
    }
}
