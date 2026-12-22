<?php

namespace App\Routing;

/**
 * The signal paths of one rig as one routing diagram: columns of device types, frames, boxes and links. The file
 * order of boxes is their top-to-bottom order inside a column and a frame.
 */
final readonly class Rig
{
    /**
     * @param list<string>         $columns  column headers from left to right
     * @param array<string, Frame> $frames   by id, every parent before its children
     * @param array<string, Node>  $nodes    by id, in file order
     * @param list<Link>           $links
     * @param list<string>         $unpadded collapsed views that read better without free space around the link labels
     */
    public function __construct(
        public string $title,
        public array $columns,
        public array $frames,
        public array $nodes,
        public array $links,
        public array $unpadded = [],
    ) {
    }

    /**
     * Whether a view gets free space around its link labels, which keeps them off the borders of the empty frames.
     */
    public function padsLabels(string $view): bool
    {
        return 'full' !== $view && !\in_array($view, $this->unpadded, true);
    }

    /**
     * Nesting depth of a frame; a top frame is 0.
     */
    public function depth(string $frame): int
    {
        $depth = 0;
        while (null !== ($parent = $this->frames[$frame]->parent)) {
            ++$depth;
            $frame = $parent;
        }

        return $depth;
    }

    /**
     * Deepest frame nesting of the rig, -1 without frames.
     */
    public function maxDepth(): int
    {
        return array_reduce(array_keys($this->frames), fn (int $max, string $id): int => max($max, $this->depth($id)), -1);
    }

    /**
     * Frames around a box or frame, innermost first, without the frame itself.
     *
     * @return list<string>
     */
    public function ancestors(string $id): array
    {
        $parent = $this->nodes[$id]->frame ?? $this->frames[$id]->parent ?? null;
        $chain = [];
        while (null !== $parent) {
            $chain[] = $parent;
            $parent = $this->frames[$parent]->parent;
        }

        return $chain;
    }

    /**
     * Column index of a box, or of the box a frame collapses into.
     */
    public function columnIndex(string $id): int
    {
        $column = isset($this->nodes[$id]) ? $this->nodes[$id]->column : $this->frames[$id]->column;

        return (int) array_search($column, $this->columns, true);
    }

    /**
     * First box in file order inside a frame, at any depth.
     */
    public function firstNode(string $frame): Node
    {
        foreach ($this->nodes as $box) {
            if ($box->frame === $frame || \in_array($frame, $this->ancestors($box->id), true)) {
                return $box;
            }
        }

        throw new \LogicException(\sprintf('Frame %s holds no node.', $frame));
    }
}
