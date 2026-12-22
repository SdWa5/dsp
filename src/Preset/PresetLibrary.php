<?php

namespace App\Preset;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The preset files of files/presets/ by name, without their suffix. Callers pass names of names(), never paths.
 */
final readonly class PresetLibrary
{
    public const MATRIX = '.bin';
    public const DCX = '.dcx.json';

    public function __construct(
        #[Autowire('%sdwa5_dsp.presets_dir%')]
        private string $directory,
    ) {
    }

    /**
     * @return list<string> newest first, since a name begins with its date
     */
    public function names(string $suffix): array
    {
        $names = array_map(static fn (string $file): string => basename($file, $suffix), glob($this->directory.'/*'.$suffix) ?: []);
        rsort($names);

        return $names;
    }

    public function path(string $name, string $suffix): string
    {
        if (!\in_array($name, $this->names($suffix), true)) {
            throw new \InvalidArgumentException(\sprintf('There is no preset "%s%s".', $name, $suffix));
        }

        return $this->directory.'/'.$name.$suffix;
    }

    /**
     * The file a new preset goes to; an existing one is never overwritten.
     */
    public function free(string $name, string $suffix): string
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name)) {
            throw new \InvalidArgumentException('A preset name takes letters, digits, dots, dashes and underscores and begins with a letter or digit.');
        }
        $file = $this->directory.'/'.$name.$suffix;
        if (file_exists($file)) {
            throw new \InvalidArgumentException(\sprintf('The preset "%s%s" exists already. Choose another name.', $name, $suffix));
        }

        return $file;
    }
}
