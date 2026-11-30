<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldHasher;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldManifestBuilder;
use Semitexa\Update\Application\Service\Scaffold\ScaffoldManifestLoader;
use Semitexa\Update\Domain\Model\Scaffold\ScaffoldManifest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Authoring/release tool: regenerates the scaffold manifest of this package,
 * which a project's `bin/semitexa update` reads beside semitexa/installer's.
 *
 * semitexa/installer owns the runtime files (bin/semitexa, the Dockerfile, the
 * Compose files) and, from step 2.5 of one source for bin/semitexa, builds
 * their manifest itself from its own policy (its tools/build-manifest.php,
 * which `scaffold:sync` runs). This command no longer touches it.
 *
 * This package mirrors the agents' operating manual ({@see self::AGENT_DOCS})
 * from semitexa/ultimate, where `scaffold:sync-docs` puts it, until step 7,
 * and writes its manifest with the retired list. Anything else in
 * resources/scaffold is a file the installer owns now, and goes.
 *
 * Copying a doc by hand leaves the manifest's current_sha256 stale; the sync
 * engine then refuses the source. This command is the one way it changes.
 *
 * Only meaningful in the framework workspace. In a project's vendor/ it
 * refuses instead of rewriting an installed package.
 */
#[AsCommand(name: 'update:scaffold:rebuild', description: "Regenerate this package's scaffold manifest for the agent docs it mirrors (semitexa/installer builds its own)")]
final class UpdateScaffoldRebuildCommand extends BaseCommand
{
    /** semitexa-dev's ScaffoldSyncDocsCommand::MIRRORED_FILES minus README.md, which a project owns; checked on every rebuild. */
    public const AGENT_DOCS = ['AGENTS.md', 'AGENTS_DOCTRINE.md', 'AI_CONTEXT.md', 'AI_ENTRY.md', 'AI_REFERENCE.md', 'CLAUDE.md'];

    /** Fixture package root injected by tests via overridePackageRoot(); null in production. */
    private ?string $packageRootOverride = null;

    /**
     * Test seam: point the command at a fixture package root instead of the
     * real semitexa-update checkout. Setter rather than constructor argument —
     * container-managed commands must stay parameterless (attribute-DI rule).
     */
    public function overridePackageRoot(?string $packageRoot): void
    {
        $this->packageRootOverride = $packageRoot;
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'agent-docs-root',
                null,
                InputOption::VALUE_REQUIRED,
                'Directory holding the agent docs (defaults to the sibling semitexa-ultimate package)',
            )
            ->addOption(
                'check',
                null,
                InputOption::VALUE_NONE,
                'Dry run: report drift and exit non-zero if the copy or manifest is out of sync. Writes nothing.',
            )
            ->addOption('json', null, InputOption::VALUE_NONE, 'Output result as JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $asJson = (bool) $input->getOption('json');
        $check = (bool) $input->getOption('check');

        $packageRoot = $this->packageRoot();
        $updateScaffold = $packageRoot . '/resources/scaffold';
        $manifestPath = $packageRoot . '/resources/scaffold-manifest.json';

        try {
            // Before any source is resolved, overrides included: an installed
            // package is never rewritten (D5; review, update#121).
            $this->refuseAnInstalledPackage($packageRoot);
            $docsRoot = $this->resolveAgentDocsRoot($input, $packageRoot);
            $this->assertDocListMatchesSyncDocs();

            /** @var array<string, string> $docSources relative path => source file */
            $docSources = [];
            foreach (self::AGENT_DOCS as $doc) {
                if (!is_file($docsRoot . '/' . $doc)) {
                    throw new \RuntimeException("Agent doc missing from {$docsRoot}: {$doc}");
                }
                $docSources[$doc] = $docsRoot . '/' . $doc;
            }

            $hasher = new ScaffoldHasher();
            $loader = new ScaffoldManifestLoader();
            $builder = new ScaffoldManifestBuilder();

            // This package's own copy: the agent docs, until step 7 moves them too.
            // Anything else in it is a file the installer owns now, and goes.
            $changed = [];
            $removed = [];
            foreach ($docSources as $relative => $src) {
                $dst = $updateScaffold . '/' . $relative;
                // Content only: the sync engine sets the executable bit from the
                // manifest's preserve_executable, so a mode difference is no drift.
                if (!is_file($dst) || $hasher->hashFile($src) !== $hasher->hashFile($dst)) {
                    $changed[] = $relative;
                    if (!$check) {
                        $this->copyFile($src, $dst);
                    }
                }
            }
            $targetFiles = is_dir($updateScaffold) ? $this->listFiles($updateScaffold) : [];
            foreach (array_diff($targetFiles, array_keys($docSources)) as $relative) {
                $removed[] = $relative;
                if (!$check) {
                    // A file that stays while its entry goes would be a runtime
                    // file this package still ships, unlisted (review, update#121).
                    if (!@unlink($updateScaffold . '/' . $relative) && file_exists($updateScaffold . '/' . $relative)) {
                        throw new \RuntimeException("Cannot remove {$updateScaffold}/{$relative}; the manifest was not written. Fix its permissions and run the rebuild again.");
                    }
                    $this->removeEmptyParents($updateScaffold, $relative);
                }
            }
            sort($changed);
            sort($removed);

            // Its manifest: the agent docs and the retired list, which the builder
            // carries over. The runtime entries drop out without being retired:
            // they moved, they did not go. Compared by entries, never by
            // generated_at, which the builder stamps "now".
            $prior = is_file($manifestPath) ? $loader->load($manifestPath) : null;
            $manifestSources = $check
                ? $docSources
                : array_combine(array_keys($docSources), array_map(static fn (string $r): string => $updateScaffold . '/' . $r, array_keys($docSources)));
            $new = $builder->buildFromFiles($manifestSources, $prior);
            $manifestChanged = ($prior?->toArray()['files'] ?? null) !== $new->toArray()['files'];

            if (!$check && $manifestChanged) {
                $this->atomicWrite($manifestPath, $this->encodeManifest($new));
            }

            $drift = $changed !== [] || $removed !== [] || $manifestChanged;

            $result = [
                'status' => 'ok',
                'mode' => $check ? 'check' : 'rebuild',
                'agent_docs_root' => $docsRoot,
                'update_scaffold' => $updateScaffold,
                'manifest_path' => $manifestPath,
                'files_changed' => $changed,
                'files_removed' => $removed,
                'manifest_changed' => $manifestChanged,
                'in_sync' => !$drift,
            ];

            if ($asJson) {
                $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
                return ($check && $drift) ? Command::FAILURE : Command::SUCCESS;
            }

            $io = new SymfonyStyle($input, $output);
            if ($check) {
                if (!$drift) {
                    $io->success('This copy of the agent docs and its manifest are in sync.');
                    return Command::SUCCESS;
                }
                $io->warning('The scaffold manifest is OUT OF SYNC with its files. Run without --check to fix.');
                $this->renderChanges($io, $changed, $removed, $manifestChanged);
                return Command::FAILURE;
            }

            if (!$drift) {
                $io->success('Scaffold already in sync; nothing to rebuild.');
                return Command::SUCCESS;
            }
            $io->success('Scaffold manifest regenerated.');
            $this->renderChanges($io, $changed, $removed, $manifestChanged);
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            if ($asJson) {
                $output->writeln(json_encode(['status' => 'failed', 'reason' => $e->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
                return Command::FAILURE;
            }
            (new SymfonyStyle($input, $output))->error($e->getMessage());
            return Command::FAILURE;
        }
    }

    /**
     * @param list<string> $changed
     * @param list<string> $removed
     */
    private function renderChanges(SymfonyStyle $io, array $changed, array $removed, bool $manifestChanged): void
    {
        $io->definitionList(
            ['Agent docs changed' => $changed === [] ? 'none' : implode(', ', $changed)],
            ['Files removed from this copy' => $removed === [] ? 'none' : implode(', ', $removed)],
            ['This manifest' => $manifestChanged ? 'regenerated' : 'unchanged'],
        );
    }

    /** This package as Composer installed it into a project: <project>/vendor/semitexa/update. */
    private function refuseAnInstalledPackage(string $packageRoot): void
    {
        if (basename(\dirname($packageRoot, 2)) === 'vendor') {
            throw new \RuntimeException(
                "update:scaffold:rebuild runs in the framework workspace, where semitexa-update is a checkout; "
                . "{$packageRoot} is an installed package, and its scaffold and manifest are never rewritten.",
            );
        }
    }

    /**
     * A doc scaffold:sync-docs starts mirroring into ultimate would otherwise
     * never reach a project. Only checkable where semitexa/dev is installed,
     * which is where this authoring command runs.
     */
    private function assertDocListMatchesSyncDocs(): void
    {
        $syncDocs = 'Semitexa\\Dev\\Application\\Console\\Command\\ScaffoldSyncDocsCommand';
        if (!class_exists($syncDocs) || !defined($syncDocs . '::MIRRORED_FILES')) {
            return;
        }
        $mirrored = array_values(array_diff((array) constant($syncDocs . '::MIRRORED_FILES'), ['README.md']));
        sort($mirrored);
        if ($mirrored !== self::AGENT_DOCS) {
            throw new \RuntimeException(
                'scaffold:sync-docs mirrors ' . implode(', ', $mirrored) . ' but the update scaffold carries '
                . implode(', ', self::AGENT_DOCS) . ': update UpdateScaffoldRebuildCommand::AGENT_DOCS and its policy.',
            );
        }
    }

    private function resolveAgentDocsRoot(InputInterface $input, string $packageRoot): string
    {
        $override = $input->getOption('agent-docs-root');
        if (is_string($override) && $override !== '') {
            $real = realpath($override);
            if ($real === false || !is_dir($real)) {
                throw new \RuntimeException("--agent-docs-root path is not a directory: {$override}");
            }
            return $real;
        }

        // dev monorepo: packages/semitexa-ultimate; vendor: semitexa/ultimate
        $candidates = [dirname($packageRoot) . '/semitexa-ultimate', dirname($packageRoot) . '/ultimate'];
        foreach ($candidates as $candidate) {
            if (is_file($candidate . '/AGENTS.md')) {
                return $candidate;
            }
        }

        throw new \RuntimeException(
            'Could not locate the agent docs (semitexa/ultimate). Tried: ' . implode(', ', $candidates)
            . '. Pass --agent-docs-root=<path> to override.',
        );
    }

    /**
     * @return list<string> project-relative paths under $root, sorted, slash-separated
     */
    private function listFiles(string $root): array
    {
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        $rootLen = strlen($root) + 1;
        $files = [];
        foreach ($iter as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $files[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), $rootLen));
        }
        sort($files);
        return $files;
    }

    /** The directories a removed file leaves empty, up to (not including) $root. */
    private function removeEmptyParents(string $root, string $relative): void
    {
        $dir = \dirname($relative);
        while ($dir !== '.' && $dir !== '' && $dir !== '/') {
            $absolute = $root . '/' . $dir;
            if (!is_dir($absolute) || (scandir($absolute) ?: ['.', '..', 'unreadable']) !== ['.', '..']) {
                return;
            }
            @rmdir($absolute);
            $dir = \dirname($dir);
        }
    }

    private function copyFile(string $src, string $dst): void
    {
        $dir = dirname($dst);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Failed to create directory: {$dir}");
        }
        if (!copy($src, $dst)) {
            throw new \RuntimeException("Failed to copy {$src} -> {$dst}");
        }
        // Preserve the source mode bits (the executable scaffold files rely on +x).
        @chmod($dst, fileperms($src) & 0777);
    }

    private function encodeManifest(ScaffoldManifest $manifest): string
    {
        $json = json_encode($manifest->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $json . "\n";
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $dir = dirname($path);
        $tmp = tempnam($dir, basename($path) . '.tmp.');
        if ($tmp === false) {
            throw new \RuntimeException("Failed to create temp file for: {$path}");
        }
        if (file_put_contents($tmp, $contents, LOCK_EX) === false) {
            @unlink($tmp);
            throw new \RuntimeException("Failed to write: {$path}");
        }
        // tempnam() creates 0600; without widening, a root-run container
        // leaves a manifest the host user (and phpunit) cannot read.
        // 0644, not 0664 — readable everywhere, writable by owner only.
        @chmod($tmp, 0644);
        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Failed to finalize write: {$path}");
        }
    }

    /**
     * On-disk root of the semitexa/update package itself. Works both in the dev
     * monorepo (packages/semitexa-update) and a downstream vendor/ install.
     */
    private function packageRoot(): string
    {
        return $this->packageRootOverride ?? dirname(__DIR__, 4);
    }
}
