<?php

namespace App\I18n;

/**
 * A message for the CLI and the browser at once: the English text as a key with %name% parameters, as the js
 * catalogue in translations/ holds it, and its parameters, already formatted. text() is the English sentence the
 * CLI prints; the API sends key and params as well, so the browser translates with t(key, params).
 */
final readonly class Message implements \JsonSerializable
{
    /**
     * @param array<string, string|int> $params name without percent signs => formatted value
     */
    public function __construct(
        public string $key,
        public array $params = [],
    ) {
    }

    public function text(): string
    {
        $pairs = [];
        foreach ($this->params as $name => $value) {
            $pairs['%'.$name.'%'] = (string) $value;
        }

        return strtr($this->key, $pairs);
    }

    /**
     * The same message with $suffix added to its key, such as a hint after a warning.
     */
    public function append(string $suffix): self
    {
        return new self($this->key.$suffix, $this->params);
    }

    /**
     * @return array{key: string, params: array<string, string|int>, text: string}
     */
    public function jsonSerialize(): array
    {
        return ['key' => $this->key, 'params' => $this->params, 'text' => $this->text()];
    }
}
