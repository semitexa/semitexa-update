<?php

declare(strict_types=1);

namespace Semitexa\Update\Tests\Unit\Support;

use Semitexa\Update\Application\Service\Composer\ComposerExecutorInterface;
use Semitexa\Update\Application\Service\Composer\ComposerUpdateRunner;
use Semitexa\Update\Application\Service\Composer\UpstreamVersionResolverInterface;

/**
 * A composer runner whose `composer update` moves one semitexa/* package
 * (2026.05.10.1449 → 2026.05.12.0744) in $projectRoot's installed.json.
 */
final class MovingComposer
{
    public static function runner(string $projectRoot, string $moving): ComposerUpdateRunner
    {
        $before = '2026.05.10.1449';
        $packages = array_values(array_unique([['name' => 'semitexa/update', 'version' => $before], ['name' => $moving, 'version' => $before]], SORT_REGULAR));
        file_put_contents($projectRoot . '/composer.json', json_encode(['require' => ['semitexa/update' => $before]]) . "\n");
        file_put_contents($projectRoot . '/composer.lock', json_encode(['packages' => $packages, 'packages-dev' => []]));
        if (!is_dir($projectRoot . '/vendor/composer')) {
            mkdir($projectRoot . '/vendor/composer', 0777, true);
        }
        file_put_contents($projectRoot . '/vendor/composer/installed.json', json_encode(['packages' => $packages]));

        $executor = new class($moving) implements ComposerExecutorInterface {
            public function __construct(private readonly string $moving)
            {
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function containerError(): string
            {
                return '';
            }

            public function run(array $args, string $projectRoot, array $env = []): array
            {
                $data = json_decode((string) file_get_contents($projectRoot . '/vendor/composer/installed.json'), true);
                $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];
                $moved = [];
                foreach ($packages as $package) {
                    if (is_array($package) && ($package['name'] ?? null) === $this->moving) {
                        $package['version'] = '2026.05.12.0744';
                    }
                    $moved[] = $package;
                }
                $packages = $moved;
                file_put_contents($projectRoot . '/vendor/composer/installed.json', json_encode(['packages' => $packages]));

                return ['exitCode' => 0, 'output' => ''];
            }
        };
        $resolver = new class implements UpstreamVersionResolverInterface {
            public function stableVersions(string $package): array
            {
                return $package === 'semitexa/ultimate' ? [] : ['2026.05.12.0744'];
            }

            public function requiresOf(string $package, string $version): ?array
            {
                return null;
            }
        };

        return new ComposerUpdateRunner($executor, $resolver);
    }
}
