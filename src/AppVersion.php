<?php

namespace App;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The version composer.json declares, including uncommitted release changes.
 */
final readonly class AppVersion
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/composer.json')]
        private string $composerFile,
    ) {
    }

    public function current(): string
    {
        $package = json_decode((string) file_get_contents($this->composerFile), true);

        return \is_array($package) && \is_string($package['version'] ?? null) ? $package['version'] : '';
    }
}
