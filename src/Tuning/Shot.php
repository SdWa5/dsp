<?php

namespace App\Tuning;

use App\Protocol\Channel;

/**
 * One measurement of a take: the outputs that play together.
 */
final readonly class Shot
{
    /**
     * @param non-empty-list<int> $outputs channel indices of DSP outputs (8 = Out1)
     */
    public function __construct(
        public string $label,
        public array $outputs,
    ) {
    }

    /**
     * A comma list of outputs, e.g. "out1,out2".
     */
    public static function parse(string $list): self
    {
        $outputs = [];
        foreach (explode(',', $list) as $name) {
            $channel = Channel::parse(trim($name));
            if (!Channel::isOutput($channel)) {
                throw new \InvalidArgumentException(\sprintf('A shot plays outputs only, got %s.', Channel::label($channel)));
            }
            $outputs[] = $channel;
        }
        $outputs = array_values(array_unique($outputs));

        return new self(implode('+', array_map(Channel::label(...), $outputs)), $outputs);
    }
}
