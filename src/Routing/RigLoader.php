<?php

namespace App\Routing;

use Symfony\Component\Yaml\Yaml;

/**
 * Reads a rig diagram from docs/routing/<rig>.yaml and checks it against the diagram rules, so a broken model
 * fails here with the file and key instead of as a wrong drawing.
 *
 * Format: `title`, `columns` (list), `frames` (id => label, column, optional parent, style, color), `nodes`
 * (id => label, column, optional frame) and `links` (list of from, to, optional label, kind). A link may end at a
 * frame, which stands for the device as a whole. The optional `unpadded` lists the collapsed views drawn without
 * free space around their link labels.
 */
final class RigLoader
{
    /**
     * @throws \InvalidArgumentException naming the file and key of the first rule the model breaks
     */
    public function load(string $path): Rig
    {
        $data = Yaml::parseFile($path);
        $fail = static fn (string $key, string $message): \InvalidArgumentException => new \InvalidArgumentException(\sprintf('%s: %s: %s', basename($path), $key, $message));
        if (!\is_array($data)) {
            throw $fail('(root)', 'expected a mapping');
        }

        $title = self::string($data, 'title') ?? throw $fail('title', 'missing');
        $columns = $data['columns'] ?? null;
        if (!\is_array($columns) || !array_is_list($columns) || [] === $columns || $columns !== array_filter($columns, 'is_string')) {
            throw $fail('columns', 'expected a list of headers');
        }
        /** @var list<string> $columns */
        $column = static function (array $item, string $key) use ($columns, $fail): string {
            $value = self::string($item, 'column') ?? throw $fail("$key.column", 'missing');
            if (!\in_array($value, $columns, true)) {
                throw $fail("$key.column", "unknown column \"$value\"");
            }

            return $value;
        };

        $frames = [];
        foreach (self::map($data, 'frames') ?? throw $fail('frames', 'expected a mapping') as $id => $item) {
            $key = "frames.$id";
            if (!\is_array($item)) {
                throw $fail($key, 'expected a mapping');
            }
            $parent = self::string($item, 'parent');
            if (null !== $parent && !isset($frames[$parent])) {
                throw $fail("$key.parent", "frame \"$parent\" is not declared before it");
            }
            $style = self::string($item, 'style') ?? Frame::DEVICE;
            if (!\in_array($style, [Frame::DEVICE, Frame::SYSTEM], true)) {
                throw $fail("$key.style", "expected device or system, got \"$style\"");
            }
            $frames[(string) $id] = new Frame(
                (string) $id,
                self::string($item, 'label') ?? throw $fail("$key.label", 'missing'),
                $parent,
                $column($item, $key),
                $style,
                self::string($item, 'color') ?? '#888888',
            );
        }

        $nodes = [];
        foreach (self::map($data, 'nodes') ?? throw $fail('nodes', 'expected a mapping') as $id => $item) {
            $id = (string) $id;
            $key = "nodes.$id";
            if (!\is_array($item)) {
                throw $fail($key, 'expected a mapping');
            }
            if (isset($frames[$id])) {
                throw $fail($key, 'id is also a frame');
            }
            $frame = self::string($item, 'frame');
            if (null !== $frame && !isset($frames[$frame])) {
                throw $fail("$key.frame", "unknown frame \"$frame\"");
            }
            $nodes[$id] = new Node($id, self::string($item, 'label') ?? throw $fail("$key.label", 'missing'), $column($item, $key), $frame);
        }

        $links = [];
        $items = $data['links'] ?? [];
        if (!\is_array($items) || !array_is_list($items)) {
            throw $fail('links', 'expected a list');
        }
        foreach ($items as $index => $item) {
            $key = "links.$index";
            if (!\is_array($item)) {
                throw $fail($key, 'expected a mapping');
            }
            $ends = [];
            foreach (['from', 'to'] as $end) {
                $ends[$end] = self::string($item, $end) ?? throw $fail("$key.$end", 'missing');
                if (!isset($nodes[$ends[$end]]) && !isset($frames[$ends[$end]])) {
                    throw $fail("$key.$end", "\"{$ends[$end]}\" is neither a node nor a frame");
                }
            }
            $kind = self::string($item, 'kind') ?? Link::AUDIO;
            if (!\in_array($kind, [Link::AUDIO, Link::CONTROL], true)) {
                throw $fail("$key.kind", "expected audio or control, got \"$kind\"");
            }
            $links[] = new Link($ends['from'], $ends['to'], self::string($item, 'label') ?? '', $kind);
        }

        $unpadded = $data['unpadded'] ?? [];
        if (!\is_array($unpadded) || !array_is_list($unpadded) || $unpadded !== array_filter($unpadded, 'is_string')) {
            throw $fail('unpadded', 'expected a list of views');
        }
        /** @var list<string> $unpadded */
        $rig = new Rig($title, $columns, $frames, $nodes, $links, $unpadded);
        foreach ($frames as $id => $frame) {
            try {
                $rig->firstNode($id);
            } catch (\LogicException) {
                throw $fail("frames.$id", 'holds no node');
            }
        }
        $unknown = array_diff($unpadded, array_diff(array_keys(Collapse::views($rig)), ['full']));
        if ([] !== $unknown) {
            throw $fail('unpadded', \sprintf('"%s" is no collapsed view of this rig', reset($unknown)));
        }

        return $rig;
    }

    /**
     * @param array<mixed> $item
     */
    private static function string(array $item, string $key): ?string
    {
        $value = $item[$key] ?? null;

        return \is_string($value) || \is_int($value) || \is_float($value) ? (string) $value : null;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>|null
     */
    private static function map(array $data, string $key): ?array
    {
        $value = $data[$key] ?? [];

        return \is_array($value) && ([] === $value || !array_is_list($value)) ? $value : null;
    }
}
