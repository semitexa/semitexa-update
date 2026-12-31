<?php

declare(strict_types=1);

namespace Semitexa\Update\Application\Service\Composer;

use Semitexa\Update\Application\Service\Packaging\Releases\Support\SemitexaReleaseVersion;
use Semitexa\Update\Domain\Model\Composer\NewSkeletonPackage;

/**
 * Answers "which semitexa/* packages does the CURRENT skeleton ship that this
 * consumer project never learned about?" — projects created from an older
 * skeleton do not gain new root requires on composer update, so a package
 * added to it later (media, storage, ...) is invisible to them.
 *
 * Which skeleton is the project's own word, `extra.semitexa.skeleton` in its
 * composer.json: semitexa/essential writes it there. A light project measured
 * against semitexa/ultimate would be told on every update to add the packages
 * it was made without. A project that says nothing is one of ultimate's.
 *
 * Read-only and advisory: the caller renders proposals; nothing is installed.
 * Upstream metadata comes from Packagist p2; any network/parse failure yields
 * null so the update flow degrades to "no advisory" instead of failing.
 */
final class SkeletonRequireDiff
{
    private const ENDPOINT = 'https://repo.packagist.org/p2/%s.json';
    private const PREFIX = 'semitexa/';
    private const DEFAULT_SKELETON = 'semitexa/ultimate';
    private const DESCRIPTION_FETCH_CAP = 10;

    /** @var callable(string): (list<array<string, mixed>>|null) */
    private $fetchRows;

    /**
     * @param callable(string): (list<array<string, mixed>>|null) $fetchRows Test seam: package name → expanded-ready p2 rows.
     */
    public function __construct(
        private readonly ?string $skeletonPackage = null,
        private readonly int $timeoutSeconds = 8,
        ?callable $fetchRows = null,
    ) {
        $this->fetchRows = $fetchRows ?? $this->packagistFetcher(...);
    }

    /** The skeleton the project was made from, as its composer.json names it; ultimate where it names none of ours. */
    public static function skeletonOf(string $projectRoot): string
    {
        $path = $projectRoot . '/composer.json';
        $json = is_file($path) ? @file_get_contents($path) : false;
        $data = $json !== false ? json_decode($json, true) : null;
        $extra = is_array($data) && is_array($data['extra'] ?? null) ? $data['extra'] : [];
        $named = is_array($extra['semitexa'] ?? null) ? ($extra['semitexa']['skeleton'] ?? null) : null;

        // It becomes a part of the address Packagist is asked at.
        return is_string($named) && preg_match('#\Asemitexa/[a-z0-9]+(?:-[a-z0-9]+)*\z#', $named) === 1
            ? $named
            : self::DEFAULT_SKELETON;
    }

    /**
     * @return list<NewSkeletonPackage>|null null when upstream metadata is unavailable
     */
    public function missingPackages(string $projectRoot): ?array
    {
        $skeletonPackage = $this->skeletonPackage ?? self::skeletonOf($projectRoot);
        $skeleton = $this->latestSkeletonRow($skeletonPackage);
        $skeletonRequire = $skeleton !== null && is_array($skeleton['require'] ?? null) ? $skeleton['require'] : null;
        if ($skeleton === null || $skeletonRequire === null) {
            return null;
        }

        $declared = $this->declaredPackages($projectRoot);
        if ($declared === null) {
            // Unreadable/unparsable composer.json: proposing "everything is
            // missing" would be noise — degrade to no advisory instead.
            return null;
        }

        // A package vendor already holds came as a dependency of another one:
        // semitexa/installer arrives with semitexa/update since 2026.11.20.0947.
        // Proposing `composer require` for it was advice the project did not
        // need, printed right after composer had installed it (20.11).
        $installed = $this->installedPackages($projectRoot);

        $descriptionsFetched = 0;
        $missing = [];
        foreach ($skeletonRequire as $name => $pin) {
            if (!is_string($name) || !is_string($pin)) {
                continue;
            }
            if (!str_starts_with($name, self::PREFIX) || $name === $skeletonPackage) {
                continue;
            }
            if (isset($declared[$name]) || isset($installed[$name])) {
                continue;
            }
            // Descriptions cost one extra Packagist request per proposal; cap
            // them so a far-behind consumer doesn't pay N x timeout on every
            // update run. Uncapped entries still propose, just undescribed.
            $description = '';
            if ($descriptionsFetched < self::DESCRIPTION_FETCH_CAP) {
                $descriptionsFetched++;
                $description = $this->descriptionOf($name);
            }
            $missing[] = new NewSkeletonPackage(
                name: $name,
                pinnedVersion: $pin,
                description: $description,
            );
        }
        // The dev tools the skeleton ships, of any vendor: a project made before ultimate gained
        // phpstan/phpstan never got it, since update changes no require-dev, and ai:verify's
        // phpstan check then had nothing to run (id-update-offers-missing-dev-tools).
        $skeletonRequireDev = is_array($skeleton['require-dev'] ?? null) ? $skeleton['require-dev'] : [];
        foreach ($skeletonRequireDev as $name => $pin) {
            if (!is_string($name) || !is_string($pin) || isset($declared[$name]) || isset($installed[$name])) {
                continue;
            }
            $missing[] = new NewSkeletonPackage(name: $name, pinnedVersion: $pin, description: '', dev: true);
        }

        return $missing;
    }

    /**
     * @return array<mixed>|null the latest stable skeleton release's metadata (require, require-dev, ...)
     */
    private function latestSkeletonRow(string $skeletonPackage): ?array
    {
        $rows = ($this->fetchRows)($skeletonPackage);
        if ($rows === null || $rows === []) {
            return null;
        }

        $expanded = P2MetadataExpander::expand($rows);

        $versions = [];
        foreach ($expanded as $row) {
            $v = (string) ($row['version'] ?? '');
            if (preg_match('/^\d{4}\.\d{2}\.\d{2}\.\d{4}$/', $v) === 1) {
                $versions[$v] = $row;
            }
        }
        if ($versions === []) {
            return null;
        }

        $latest = SemitexaReleaseVersion::latestStable(array_keys($versions));
        if ($latest === null) {
            return null;
        }

        return $versions[$latest];
    }

    private function descriptionOf(string $package): string
    {
        $rows = ($this->fetchRows)($package);
        if ($rows === null || $rows === []) {
            return '';
        }
        $expanded = P2MetadataExpander::expand($rows);

        return (string) ($expanded[0]['description'] ?? '');
    }

    /**
     * The packages vendor/composer/installed.json lists. None when it is not
     * there or cannot be read: then every undeclared package is proposed, as
     * before. Composer 2 wraps the list in "packages"; Composer 1 is the list.
     *
     * @return array<string, true>
     */
    private function installedPackages(string $projectRoot): array
    {
        $path = $projectRoot . '/vendor/composer/installed.json';
        $json = is_file($path) ? @file_get_contents($path) : false;
        $data = $json !== false ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return [];
        }
        $packages = $data['packages'] ?? $data;
        if (!is_array($packages)) {
            return [];
        }

        $installed = [];
        foreach ($packages as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $installed[$package['name']] = true;
            }
        }

        return $installed;
    }

    /**
     * @return array<string, true>|null null when composer.json is unreadable or unparsable
     */
    private function declaredPackages(string $projectRoot): ?array
    {
        $path = $projectRoot . '/composer.json';
        if (!is_file($path)) {
            return null;
        }
        $json = @file_get_contents($path);
        $data = $json !== false ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return null;
        }

        $declared = [];
        foreach (['require', 'require-dev'] as $bucket) {
            $entries = $data[$bucket] ?? [];
            if (!is_array($entries)) {
                continue;
            }
            foreach (array_keys($entries) as $name) {
                if (is_string($name)) {
                    $declared[$name] = true;
                }
            }
        }

        return $declared;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function packagistFetcher(string $package): ?array
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $this->timeoutSeconds,
                'header' => "User-Agent: Semitexa-Update/SkeletonRequireDiff\r\n",
                'ignore_errors' => false,
            ],
        ]);
        $body = @file_get_contents(sprintf(self::ENDPOINT, $package), false, $ctx);
        if ($body === false) {
            return null;
        }
        try {
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        $rows = is_array($data) ? ($data['packages'][$package] ?? null) : null;

        return is_array($rows) ? array_values($rows) : null;
    }
}
