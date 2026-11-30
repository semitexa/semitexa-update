<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Service\Scaffold;

use Semitexa\Update\Domain\Enum\ScaffoldFileCategory;

/**
 * Per-file sync policy of this package's own scaffold: the agent docs it
 * mirrors from semitexa/ultimate until step 7 of one source for bin/semitexa.
 * The runtime files' policy is semitexa/installer's (its
 * resources/scaffold-policy.php, step 2.5), which builds their manifest itself.
 *
 * A file present in the scaffold source MUST appear in this table; an uncategorised file aborts the manifest builder so a human
 * decides whether the file is critical, auto-updateable, executable, etc.
 *
 * `auto_update` here is metadata on the manifest entry; the actual decision
 * to overwrite a downstream file always also requires a matching prior hash
 * (the manifest never grants a free pass to overwrite arbitrary content).
 */
final class ScaffoldManifestPolicy
{
    private const AGENT_DOCS_NOTE = 'Agent operating manual from semitexa/ultimate. Replaced while it matches a '
        . 'released version; a project that edited it gets the new version as .new to merge.';

    /**
     * @return array<string, array{
     *     category: ScaffoldFileCategory,
     *     critical: bool,
     *     auto_update: bool,
     *     preserve_executable: bool,
     *     notes: string,
     * }>
     */
    public function defaults(): array
    {
        return [
            'AGENTS.md' => [
                'category' => ScaffoldFileCategory::AgentDocs,
                'critical' => false,
                'auto_update' => true,
                'preserve_executable' => false,
                'notes' => self::AGENT_DOCS_NOTE,
            ],
            'AGENTS_DOCTRINE.md' => [
                'category' => ScaffoldFileCategory::AgentDocs,
                'critical' => false,
                'auto_update' => true,
                'preserve_executable' => false,
                'notes' => self::AGENT_DOCS_NOTE,
            ],
            'AI_CONTEXT.md' => [
                'category' => ScaffoldFileCategory::AgentDocs,
                'critical' => false,
                'auto_update' => true,
                'preserve_executable' => false,
                'notes' => self::AGENT_DOCS_NOTE,
            ],
            'AI_ENTRY.md' => [
                'category' => ScaffoldFileCategory::AgentDocs,
                'critical' => false,
                'auto_update' => true,
                'preserve_executable' => false,
                'notes' => self::AGENT_DOCS_NOTE,
            ],
            'AI_REFERENCE.md' => [
                'category' => ScaffoldFileCategory::AgentDocs,
                'critical' => false,
                'auto_update' => true,
                'preserve_executable' => false,
                'notes' => self::AGENT_DOCS_NOTE,
            ],
            'CLAUDE.md' => [
                'category' => ScaffoldFileCategory::AgentDocs,
                'critical' => false,
                'auto_update' => true,
                'preserve_executable' => false,
                'notes' => self::AGENT_DOCS_NOTE,
            ],
        ];
    }
}
