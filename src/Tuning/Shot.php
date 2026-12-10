<?php

namespace App\Tuning;

/**
 * One measurement of a take: the outputs that play together.
 */
final readonly class Shot
{
    /**
     * @param non-empty-list<int> $outputs output indices, see Dsp (8 = Out1 of DSP 1)
     */
    public function __construct(
        public string $label,
        public array $outputs,
    ) {
    }

    /**
     * A comma list of outputs, e.g. "out1,out2" or "out1,dsp2:out1".
     */
    public static function parse(string $list): self
    {
        $outputs = [];
        foreach (explode(',', $list) as $name) {
            $channel = Dsp::parse($name);
            if (!Dsp::isOutput($channel)) {
                throw new \InvalidArgumentException(\sprintf('A shot plays outputs only, got %s.', Dsp::label($channel)));
            }
            $outputs[] = $channel;
        }
        $outputs = array_values(array_unique($outputs));

        return new self(implode('+', array_map(Dsp::label(...), $outputs)), $outputs);
    }
}
