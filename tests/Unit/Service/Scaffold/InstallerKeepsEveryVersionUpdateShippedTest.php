<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Service\Scaffold;

use PHPUnit\Framework\TestCase;
use Semitexa\Installer\Application\Service\Scaffold as InstallerScaffold;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldManifestLoader;
use Semitexa\Update\Application\Service\UpdateRunnerFactory;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldSource;

/**
 * Until step 2 of one source for bin/semitexa, this package's manifest held the
 * history of the runtime scaffold files: every sha256 of every version a project
 * could have been installed or updated with. From that step semitexa/installer's
 * manifest holds it. A hash it forgets tells a project on that version that it
 * edited the file, and the file is never updated again (Fable's review of the
 * step 2 plan, D2).
 *
 * The fixture is that history, frozen at the switch; the installer installed
 * beside this package has to know every hash in it.
 */
final class InstallerKeepsEveryVersionUpdateShippedTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/Fixtures/runtime-hashes-when-the-installer-took-over.json';

    private const DOCS_FIXTURE = __DIR__ . '/Fixtures/agent-docs-and-retired-when-update-dropped-its-source.json';

    public function testTheInstallersManifestKnowsEveryVersionUpdateEverShipped(): void
    {
        $frozen = json_decode((string) file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($frozen);
        self::assertIsArray($frozen['files'] ?? null);
        self::assertCount(19, $frozen['files'], 'the fixture is the 19 runtime files at the switch; it is never regenerated');

        $installer = (new ScaffoldManifestLoader())->load(InstallerScaffold::manifestPath());
        $forgotten = [];
        $checked = 0;
        foreach ($frozen['files'] as $path => $hashes) {
            self::assertIsString($path);
            self::assertIsArray($hashes);
            self::assertNotSame([], $hashes, "{$path} has no version in the fixture");
            $entry = $installer->entryByPath($path);
            $known = $entry === null ? [] : [$entry->currentSha256, ...$entry->previousSha256];
            // A file the installer took out on purpose keeps its versions in retired.
            $known = [...$known, ...($installer->retired[$path] ?? [])];
            foreach ($hashes as $hash) {
                self::assertIsString($hash);
                $checked++;
                if (!in_array($hash, $known, true)) {
                    $forgotten[] = "{$path} {$hash}";
                }
            }
        }

        // Exact: the fixture is frozen, and one hash lost from it is history lost (review, update#121).
        self::assertSame(292, $checked, 'the fixture lost its history');
        self::assertSame([], $forgotten, 'semitexa/installer forgot versions projects may hold');
    }

    /**
     * Step 7c: this package's own manifest went, with the agent docs' history
     * and the retired list. Both were seeded into the installer's in 7b, and the
     * second fixture is what update's manifest held when it went.
     */
    public function testTheInstallersManifestKnowsEveryAgentDocVersionAndEveryRetiredPathUpdateShipped(): void
    {
        $frozen = json_decode((string) file_get_contents(self::DOCS_FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($frozen);
        self::assertIsArray($frozen['files'] ?? null);
        self::assertIsArray($frozen['retired'] ?? null);
        self::assertSame(['AGENTS.md', 'AGENTS_DOCTRINE.md', 'AI_CONTEXT.md', 'AI_ENTRY.md', 'AI_REFERENCE.md', 'CLAUDE.md'], array_keys($frozen['files']));

        $installer = (new ScaffoldManifestLoader())->load(InstallerScaffold::manifestPath());
        $forgotten = [];
        $checked = 0;
        foreach ($frozen['files'] as $path => $hashes) {
            self::assertIsString($path);
            self::assertIsArray($hashes);
            $entry = $installer->entryByPath($path);
            $known = $entry === null ? [] : [$entry->currentSha256, ...$entry->previousSha256];
            $known = [...$known, ...($installer->retired[$path] ?? [])];
            foreach ($hashes as $hash) {
                $checked++;
                if (!in_array($hash, $known, true)) {
                    $forgotten[] = "{$path} {$hash}";
                }
            }
        }
        $unretired = [];
        foreach ($frozen['retired'] as $path => $hashes) {
            self::assertIsString($path);
            self::assertIsArray($hashes);
            $retired = $installer->retired[$path] ?? [];
            foreach ($hashes as $hash) {
                $checked++;
                // A retired path removes only a copy with a hash it knows; one
                // lost hash leaves that copy in a project for good.
                if (!in_array($hash, $retired, true)) {
                    $unretired[] = "{$path} {$hash}";
                }
            }
        }

        // Exact: 105 versions of the six docs and 304 of the 58 retired paths.
        self::assertSame(105 + 304, $checked, 'the fixture lost its history');
        self::assertCount(58, $frozen['retired']);
        self::assertSame([], $forgotten, 'semitexa/installer forgot versions of the agent docs projects may hold');
        self::assertSame([], $unretired, 'semitexa/installer no longer retires what semitexa/update retired');
    }

    public function testUpdateReadsTheInstallersScaffoldAlone(): void
    {
        // verify:accept-test-change step 7c of one source for bin/semitexa: this package's own source (its agent docs) went; the installer is the one source, and still the only one with bin/semitexa
        $sources = UpdateRunnerFactory::scaffoldSources();

        self::assertSame(['semitexa/installer'], array_map(static fn (ScaffoldSource $s): string => $s->name, $sources));
        self::assertSame(InstallerScaffold::directory(), $sources[0]->root);
        self::assertSame(InstallerScaffold::manifestPath(), $sources[0]->manifestPath);
        self::assertFileExists($sources[0]->root . '/bin/semitexa');
        self::assertFileExists($sources[0]->root . '/AGENTS.md');
        self::assertDirectoryDoesNotExist(\dirname(__DIR__, 4) . '/resources/scaffold', 'this package ships no scaffold of its own');
    }
}
