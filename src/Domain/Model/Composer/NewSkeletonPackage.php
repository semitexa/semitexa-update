<?php

declare(strict_types=1);

namespace Semitexa\Update\Domain\Model\Composer;

/**
 * A semitexa/* package the project's skeleton requires (semitexa/ultimate, or
 * the one its composer.json names), or a dev tool its require-dev ships
 * (phpstan/phpstan), that the consumer project's composer.json does not declare
 * — surfaced as an advisory proposal, never auto-installed.
 */
final readonly class NewSkeletonPackage
{
    public function __construct(
        public string $name,
        public string $pinnedVersion,
        public string $description,
        /** From the skeleton's require-dev: proposed with composer require --dev. */
        public bool $dev = false,
    ) {
    }
}
