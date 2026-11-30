<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Service\Scaffold;

use PHPUnit\Framework\TestCase;
use Semitexa\Update\Application\Console\Command\UpdateScaffoldRebuildCommand;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldManifestBuilder;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Locks the contract of `update:scaffold:rebuild` from step 2.5 of one source
 * for bin/semitexa: it keeps this package's copy to the agent docs from
 * semitexa/ultimate, with their manifest and the retired list, and no longer
 * touches semitexa/installer's manifest, which the installer builds itself
 * from its own policy (tools/build-manifest.php, run by scaffold:sync). It is
 * the one way this package's manifest changes, so a doc copied by hand cannot
 * leave it stale.
 *
 * The fixture is the framework workspace's layout: semitexa-update,
 * semitexa-installer and semitexa-ultimate side by side.
 */
final class UpdateScaffoldRebuildCommandTest extends TestCase
{
    private const BIN_OLD = "#!/bin/sh\necho old\n";
    private const BIN_NEW = "#!/bin/sh\necho new\n";

    /** The installer's manifest, stale on purpose: only its own tool may rewrite it. */
    private const INSTALLER_MANIFEST = '{"schema_version": "semitexa.scaffold-manifest/v1", "generated_at": "2026-01-01T00:00:00+00:00", "files": [{"path": "bin/semitexa", "current_sha256": "stale"}], "retired": []}' . "\n";

    private string $base = '';
    private string $packageRoot = '';
    private string $updateScaffold = '';
    private string $manifestPath = '';
    private string $installerScaffold = '';
    private string $installerManifestPath = '';

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/semitexa-scaffold-rebuild-' . bin2hex(random_bytes(8));
        $this->packageRoot = $this->base . '/semitexa-update';
        $this->updateScaffold = $this->packageRoot . '/resources/scaffold';
        $this->manifestPath = $this->packageRoot . '/resources/scaffold-manifest.json';
        $this->installerScaffold = $this->base . '/semitexa-installer/scaffold';
        $this->installerManifestPath = $this->base . '/semitexa-installer/resources/scaffold-manifest.json';

        // The installer's manifest is stale (it names the OLD bin/semitexa, its
        // checkout carries the NEW one): the installer's own builder answers
        // for that now, and this command must leave it as it is.
        mkdir($this->installerScaffold . '/bin', 0777, true);
        mkdir(\dirname($this->installerManifestPath), 0777, true);
        file_put_contents($this->installerScaffold . '/bin/semitexa', self::BIN_NEW);
        file_put_contents($this->installerManifestPath, self::INSTALLER_MANIFEST);

        // The agent docs' source: semitexa/ultimate beside this package.
        mkdir($this->base . '/semitexa-ultimate', 0777, true);
        foreach (UpdateScaffoldRebuildCommand::AGENT_DOCS as $doc) {
            file_put_contents($this->base . '/semitexa-ultimate/' . $doc, "# {$doc}\n");
        }

        // This package's copy as it was before the switch: a runtime file beside
        // the docs, both in its manifest, and a retired file.
        mkdir($this->updateScaffold . '/bin', 0777, true);
        file_put_contents($this->updateScaffold . '/bin/semitexa', self::BIN_OLD);
        foreach (UpdateScaffoldRebuildCommand::AGENT_DOCS as $doc) {
            file_put_contents($this->updateScaffold . '/' . $doc, "# {$doc}, older\n");
        }
        // The runtime entry as the old policy wrote it: this package's policy
        // holds the agent docs only now, so it is added by hand.
        $docs = [];
        foreach (UpdateScaffoldRebuildCommand::AGENT_DOCS as $doc) {
            $docs[$doc] = $this->updateScaffold . '/' . $doc;
        }
        $own = (new ScaffoldManifestBuilder())->buildFromFiles($docs, null, '2026-01-01T00:00:00+00:00')->toArray();
        $own['files'][] = [
            'path' => 'bin/semitexa',
            'current_sha256' => hash('sha256', self::BIN_OLD),
            'previous_sha256' => [],
            'category' => 'executable',
            'critical' => true,
            'auto_update' => true,
            'preserve_executable' => true,
            'notes' => '',
        ];
        $own['retired'] = [['path' => 'docker-compose.gone.yml', 'shipped_sha256' => [str_repeat('c', 64)]]];
        $this->writeManifest($this->manifestPath, $own);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testTheInstallersManifestIsLeftToTheInstaller(): void
    {
        // verify:accept-test-change from step 2.5 of one source for bin/semitexa the installer builds its own manifest (tools/build-manifest.php, run by scaffold:sync); its history tests live in the installer's BuildManifestToolTest
        $tester = $this->tester();
        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $result = json_decode($tester->getDisplay(), true);
        self::assertIsArray($result);
        self::assertSame('rebuild', $result['mode'] ?? null);
        self::assertArrayNotHasKey('installer_manifest_changed', $result);

        self::assertSame(self::INSTALLER_MANIFEST, file_get_contents($this->installerManifestPath), 'a rebuild leaves it as it is, stale or not');
        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--check' => true]), 'nor is its staleness this check\'s drift');
    }

    public function testThisPackagesCopyKeepsOnlyTheAgentDocs(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));

        $left = array_values(array_diff(scandir($this->updateScaffold) ?: [], ['.', '..']));
        sort($left);
        $docs = UpdateScaffoldRebuildCommand::AGENT_DOCS;
        sort($docs);
        self::assertSame($docs, $left, 'the runtime files are the installer\'s now');

        $manifest = $this->manifest($this->manifestPath);
        self::assertSame($docs, array_column($manifest['files'], 'path'));
        // The runtime entry moved; it did not go, so it is not retired either.
        self::assertSame(['docker-compose.gone.yml'], array_column($manifest['retired'] ?? [], 'path'));
    }

    public function testAgentDocsComeFromUltimateIntoTheCopyAndTheManifest(): void
    {
        self::assertSame(Command::SUCCESS, $this->tester()->execute([]));

        foreach (UpdateScaffoldRebuildCommand::AGENT_DOCS as $doc) {
            self::assertFileEquals($this->base . '/semitexa-ultimate/' . $doc, $this->updateScaffold . '/' . $doc);
            self::assertSame(hash_file('sha256', $this->base . '/semitexa-ultimate/' . $doc), $this->entry($this->manifestPath, $doc)['current_sha256']);
            self::assertSame('agent_docs', $this->entry($this->manifestPath, $doc)['category'] ?? null);
        }
        self::assertSame(Command::SUCCESS, $this->tester()->execute(['--check' => true]));

        file_put_contents($this->base . '/semitexa-ultimate/AGENTS.md', "# AGENTS.md, with directive 11\n");
        self::assertSame(Command::FAILURE, $this->tester()->execute(['--check' => true]), 'a newer manual is drift');
        $before = $this->entry($this->manifestPath, 'AGENTS.md')['current_sha256'];
        $older = hash('sha256', "# AGENTS.md, older\n");
        $this->tester()->execute([]);
        // Both earlier manuals stay known, newest first: a project on either is updated.
        self::assertSame([$before, $older], $this->entry($this->manifestPath, 'AGENTS.md')['previous_sha256'], 'a project still on an old manual stays eligible');
    }

    public function testCheckReportsInSyncAfterRebuildAndWritesNothing(): void
    {
        $this->tester()->execute([]);
        $ownAfter = (string) file_get_contents($this->manifestPath);

        $tester = $this->tester();
        $exit = $tester->execute(['--check' => true, '--json' => true]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('"in_sync": true', $tester->getDisplay());
        self::assertSame($ownAfter, (string) file_get_contents($this->manifestPath), '--check must not write this manifest.');
    }

    public function testCheckFailsAndWritesNothingWhenTheCopyIsStale(): void
    {
        $ownBefore = (string) file_get_contents($this->manifestPath);

        $tester = $this->tester();
        $exit = $tester->execute(['--check' => true, '--json' => true]);

        self::assertSame(Command::FAILURE, $exit);
        $result = json_decode($tester->getDisplay(), true);
        self::assertIsArray($result);
        self::assertFalse($result['in_sync']);
        // verify:accept-test-change the installer's manifest is the installer's own tool's drift from step 2.5; this copy's older docs and its runtime file are what is stale here
        $docs = UpdateScaffoldRebuildCommand::AGENT_DOCS;
        sort($docs);
        self::assertSame($docs, $result['files_changed'], 'every doc is older than ultimate\'s');
        self::assertSame(['bin/semitexa'], $result['files_removed']);
        self::assertSame($ownBefore, (string) file_get_contents($this->manifestPath));
        self::assertFileExists($this->updateScaffold . '/bin/semitexa', '--check removes nothing');
    }

    /**
     * Fable's review of the step 2 plan, D5: in a project, vendor/semitexa/installer
     * is an installed package. The command used to accept it, and refused only
     * because semitexa/ultimate's docs were missing.
     */
    public function testInAVendorInstallItRefusesAndRewritesNothing(): void
    {
        $vendor = $this->base . '/project/vendor/semitexa';
        mkdir($vendor . '/installer/scaffold/bin', 0777, true);
        mkdir($vendor . '/installer/resources', 0777, true);
        mkdir($vendor . '/ultimate', 0777, true);
        mkdir($vendor . '/update/resources/scaffold', 0777, true);
        file_put_contents($vendor . '/installer/scaffold/bin/semitexa', self::BIN_NEW);
        file_put_contents($vendor . '/installer/resources/scaffold-manifest.json', '{"installed": true}');
        foreach (UpdateScaffoldRebuildCommand::AGENT_DOCS as $doc) {
            file_put_contents($vendor . '/ultimate/' . $doc, "# {$doc}\n");
        }

        $tester = $this->tester($vendor . '/update');
        $exit = $tester->execute([]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('runs in the framework workspace', $tester->getDisplay());
        self::assertSame('{"installed": true}', file_get_contents($vendor . '/installer/resources/scaffold-manifest.json'));
    }

    public function testAnOverrideDoesNotLetItRewriteAVendorInstall(): void
    {
        $vendor = $this->base . '/project/vendor/semitexa';
        mkdir($vendor . '/update/resources/scaffold', 0777, true);
        file_put_contents($vendor . '/update/resources/scaffold-manifest.json', '{"installed": true}');

        $tester = $this->tester($vendor . '/update');
        $exit = $tester->execute(['--agent-docs-root' => $this->base . '/semitexa-ultimate']);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('is an installed package', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame('{"installed": true}', file_get_contents($vendor . '/update/resources/scaffold-manifest.json'));
    }

    public function testAFileThatCannotBeRemovedStopsTheRebuild(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // verify:accept-test-change root removes a file from a read-only directory, so there is no failure to provoke; the suite runs as uid 1000 in the workspace and the release clone
            self::markTestSkipped('root ignores the directory permission this test relies on');
        }
        $ownBefore = (string) file_get_contents($this->manifestPath);
        chmod($this->updateScaffold . '/bin', 0555);
        try {
            $tester = $this->tester();
            $exit = $tester->execute([]);
        } finally {
            chmod($this->updateScaffold . '/bin', 0755);
        }

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('Cannot remove', $tester->getDisplay());
        self::assertSame($ownBefore, (string) file_get_contents($this->manifestPath), 'no manifest drops an entry whose file is still there');
        self::assertFileExists($this->updateScaffold . '/bin/semitexa');
    }

    public function testFailsClearlyWhenTheAgentDocsRootGivenIsMissing(): void
    {
        // verify:accept-test-change --installer-scaffold is gone with the installer half (step 2.5); the same refusal holds for the one root left to give
        $tester = $this->tester();
        $exit = $tester->execute(['--agent-docs-root' => $this->base . '/does-not-exist']);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('not a directory', $tester->getDisplay());
    }

    public function testAMissingAgentDocFailsTheRebuild(): void
    {
        // verify:accept-test-change a stray agent doc in the installer scaffold is refused by the installer's own policy (build-manifest.php: no policy row) from step 2.5; this command no longer reads that scaffold
        unlink($this->base . '/semitexa-ultimate/AI_REFERENCE.md');
        $tester = $this->tester();
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Agent doc missing', $tester->getDisplay());
        self::assertStringContainsString('AI_REFERENCE.md', $tester->getDisplay());
    }

    private function tester(?string $packageRoot = null): CommandTester
    {
        $cmd = new UpdateScaffoldRebuildCommand();
        $cmd->overridePackageRoot($packageRoot ?? $this->packageRoot);
        // The framework's command discovery sets the name from the Semitexa
        // #[AsCommand] attribute at runtime; the bare Symfony tester needs it set.
        $cmd->setName('update:scaffold:rebuild');

        return new CommandTester($cmd);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writeManifest(string $path, array $manifest): void
    {
        file_put_contents($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @return array{files: list<array<string, mixed>>, retired?: list<array<string, mixed>>}
     */
    private function manifest(string $path): array
    {
        $data = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($data);
        self::assertIsArray($data['files'] ?? null);
        /** @var array{files: list<array<string, mixed>>, retired?: list<array<string, mixed>>} $data */
        return $data;
    }

    /**
     * @return array{path: string, current_sha256: string, previous_sha256: list<string>, category?: string}
     */
    private function entry(string $manifestPath, string $path): array
    {
        foreach ($this->manifest($manifestPath)['files'] as $entry) {
            if (($entry['path'] ?? null) === $path) {
                /** @var array{path: string, current_sha256: string, previous_sha256: list<string>, category?: string} $entry */
                return $entry;
            }
        }
        self::fail("{$manifestPath} has no entry for {$path}");
    }
}
