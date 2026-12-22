<?php

namespace App\Dcx;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Plans the writes of `sdwa5-dsp:dcx` and of the editor's DCX2496 page and keeps the backups taken before them. The
 * write itself is Dcx::restore() with the plan's target and current state.
 */
final readonly class DcxWriter
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/dcx')]
        private string $directory,
    ) {
    }

    /**
     * @param array<mixed> $pairs path=value texts such as out2.gain=-3
     */
    public function values(Dcx $dcx, array $pairs): DcxPlan
    {
        $changes = [];
        foreach ($pairs as $pair) {
            if (!\is_string($pair) || !preg_match('/^([^=]+)=(.*)$/', $pair, $m)) {
                throw new \InvalidArgumentException(\sprintf('Expected path=value, got "%s".', \is_scalar($pair) ? $pair : get_debug_type($pair)));
            }
            [$channel, $param] = DcxState::address($m[1]);
            if (isset($changes[$channel.':'.$param])) {
                throw new \InvalidArgumentException(\sprintf('%s is named twice.', $m[1]));
            }
            $changes[$channel.':'.$param] = [$channel, $param, DcxState::toRaw($channel, $param, $m[2])];
        }
        if ([] === $changes) {
            throw new \InvalidArgumentException('Name at least one path=value.');
        }

        $current = $dcx->read();
        $target = Dcx::with($current, Dcx::mirrored($current, array_values($changes)));

        return new DcxPlan($current, $target, $current->diff($target));
    }

    public function file(Dcx $dcx, string $file, bool $any): DcxPlan
    {
        $target = DcxFile::load($file);
        DcxFile::checkTarget($file, $dcx, $any);
        $current = $dcx->read();

        return new DcxPlan($current, $target, $current->diff($target));
    }

    /**
     * Saves the state before the write and returns the file.
     */
    public function backup(Dcx $dcx, DcxPlan $plan): string
    {
        $base = \sprintf('%s/before-%s', $this->directory, date('Ymd-His'));
        $file = $base.'.json';
        for ($n = 2; file_exists($file); ++$n) {
            $file = \sprintf('%s-%d.json', $base, $n);
        }
        DcxFile::save($plan->current, $dcx, $file);

        return $file;
    }

    /**
     * @return list<string> base names, newest first
     */
    public function backups(): array
    {
        $names = array_map(static fn (string $file): string => basename($file, '.json'), glob($this->directory.'/before-*.json') ?: []);
        rsort($names, \SORT_NATURAL);

        return array_map(static fn (string $name): string => $name.'.json', $names);
    }

    /**
     * The file of a name of backups().
     */
    public function backupPath(string $name): string
    {
        if (!\in_array($name, $this->backups(), true)) {
            throw new \InvalidArgumentException(\sprintf('There is no backup "%s".', $name));
        }

        return $this->directory.'/'.$name;
    }
}
