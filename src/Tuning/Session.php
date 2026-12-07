<?php

namespace App\Tuning;

use App\Protocol\Channel;

/**
 * One tuning session: the rig, the groups of outputs, the backup taken at the start, and per step its takes,
 * its proposal, what was applied and the verification. It lives in a JSON file, so the command line and the
 * browser share it and it survives a restart.
 *
 * "touched" lists every state path an applied proposal changed, which revert puts back to the backup.
 */
final class Session
{
    /**
     * @param array<string, mixed>                                                                                                                                  $rig     see RigFactory::create()
     * @param array<string, non-empty-list<int>>                                                                                                                    $groups  name => output channel indices
     * @param array<string, array{takes: list<string>, proposal: array<string, mixed>|null, applied: array<string, mixed>|null, verify: array<string, mixed>|null}> $steps
     * @param list<string>                                                                                                                                          $touched
     * @param array{int, int, int}                                                                                                                                  $bands   PEQ bands per output for the group EQ, the allpass and the system EQ, from band 1
     */
    public function __construct(
        public readonly string $id,
        public readonly array $rig,
        public readonly array $groups,
        public readonly string $backup,
        public array $steps = [],
        public array $touched = [],
        public readonly array $bands = [3, 2, 2],
        public readonly string $target = 'flat',
    ) {
        if (7 !== array_sum($bands) || min($bands) < 0) {
            throw new \InvalidArgumentException(\sprintf('The band split must add up to the 7 bands, got %s.', implode(',', $bands)));
        }
        if ([] === $groups) {
            throw new \InvalidArgumentException('Name at least one group, e.g. --group=low:out1.');
        }
        foreach ($groups as $name => $outputs) {
            if (!preg_match('/^[a-z0-9_-]+$/', (string) $name)) {
                throw new \InvalidArgumentException(\sprintf('A group name takes lower-case letters, digits, dash and underscore, got "%s".', $name));
            }
            foreach ($outputs as $channel) {
                if (!Channel::isOutput($channel)) {
                    throw new \InvalidArgumentException(\sprintf('Group %s holds %s, which is no output.', $name, Channel::label($channel)));
                }
            }
        }
    }

    /**
     * @return non-empty-list<int>
     */
    public function group(string $name): array
    {
        return $this->groups[$name] ?? throw new \InvalidArgumentException(\sprintf('No group "%s", the session has %s.', $name, implode(', ', array_keys($this->groups))));
    }

    /**
     * @return array{takes: list<string>, proposal: array<string, mixed>|null, applied: array<string, mixed>|null, verify: array<string, mixed>|null}
     */
    public function step(string $name): array
    {
        return $this->steps[$name] ?? ['takes' => [], 'proposal' => null, 'applied' => null, 'verify' => null];
    }

    /**
     * The PEQ band indices of a part of the band split.
     *
     * @param 'group'|'allpass'|'system' $part
     *
     * @return list<int>
     */
    public function bandIndices(string $part): array
    {
        [$group, $allpass, $system] = $this->bands;
        [$from, $count] = match ($part) {
            'group' => [0, $group],
            'allpass' => [$group, $allpass],
            'system' => [$group + $allpass, $system],
        };

        return 0 === $count ? [] : range($from, $from + $count - 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'rig' => $this->rig,
            'groups' => $this->groups,
            'backup' => $this->backup,
            'steps' => $this->steps,
            'touched' => $this->touched,
            'bands' => $this->bands,
            'target' => $this->target,
        ];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $groups = [];
        foreach ((array) ($data['groups'] ?? []) as $name => $outputs) {
            $outputs = array_values(array_filter((array) $outputs, 'is_int'));
            if ([] !== $outputs) {
                $groups[(string) $name] = $outputs;
            }
        }
        $steps = [];
        foreach ((array) ($data['steps'] ?? []) as $name => $step) {
            if (\is_array($step)) {
                $steps[(string) $name] = [
                    'takes' => array_values(array_filter((array) ($step['takes'] ?? []), 'is_string')),
                    'proposal' => \is_array($step['proposal'] ?? null) ? $step['proposal'] : null,
                    'applied' => \is_array($step['applied'] ?? null) ? $step['applied'] : null,
                    'verify' => \is_array($step['verify'] ?? null) ? $step['verify'] : null,
                ];
            }
        }

        return new self(
            (string) ($data['id'] ?? ''),
            \is_array($data['rig'] ?? null) ? $data['rig'] : [],
            $groups,
            (string) ($data['backup'] ?? ''),
            $steps,
            array_values(array_filter((array) ($data['touched'] ?? []), 'is_string')),
            self::split($data['bands'] ?? null),
            \is_string($data['target'] ?? null) ? $data['target'] : 'flat',
        );
    }

    /**
     * @return array{int, int, int}
     */
    private static function split(mixed $bands): array
    {
        return \is_array($bands) && 3 === \count($bands) ? [(int) $bands[0], (int) $bands[1], (int) $bands[2]] : [3, 2, 2];
    }
}
