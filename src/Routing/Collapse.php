<?php

namespace App\Routing;

/**
 * The views of a rig, one per frame depth: level 0 collapses every top frame, each further level opens one more
 * depth, and the last level shows every device.
 */
final class Collapse
{
    /**
     * @return array<string, Rig> view name => rig; `full` first, then `overview` (level 0) and `level-<n>`
     */
    public static function views(Rig $rig): array
    {
        $max = $rig->maxDepth();
        $views = ['full' => $rig];
        for ($level = 0; $level <= $max; ++$level) {
            $views[0 === $level ? 'overview' : "level-$level"] = self::view($rig, $level);
        }

        return $views;
    }

    /**
     * Collapses every frame of depth $level. With all its boxes in one column it becomes one box in the frame's
     * column, at the place of its first box. With boxes in several columns the frame stays and holds one stub per
     * column, so the diagram shows how far it reaches.
     *
     * Link ends move to that box, or to the stub in the column of the device they belong to: the box or inner frame
     * directly inside the collapsed frame, or the frame itself for a link to it. Where a frame has no box in its own
     * column, its first box counts. Links inside the frame disappear, and links that become equal in ends and
     * kind merge, keeping their label only when all labels agree.
     */
    public static function view(Rig $rig, int $level): Rig
    {
        $owner = static function (string $id) use ($rig, $level): string {
            $self = isset($rig->frames[$id]) ? [$id] : [];
            foreach (array_reverse([...$self, ...$rig->ancestors($id)]) as $frame) {
                if ($rig->depth($frame) === $level) {
                    return $frame;
                }
            }

            return $id;
        };

        /** @var array<string, array<string, true>> $columns columns of the boxes in every collapsed frame */
        $columns = [];
        foreach ($rig->nodes as $id => $box) {
            $target = $owner($id);
            if ($target !== $id) {
                $columns[$target][$box->column] = true;
            }
        }
        $spans = static fn (string $id): bool => \count($columns[$id] ?? []) > 1;
        $end = static function (string $id) use ($rig, $owner, $spans, $columns): string {
            $target = $owner($id);
            if (!$spans($target)) {
                return $target;
            }
            $chain = [$id, ...$rig->ancestors($id)];
            $device = $chain[max(0, (int) array_search($target, $chain, true) - 1)];
            $column = ($rig->nodes[$device] ?? $rig->frames[$device])->column;

            return self::stub($target, isset($columns[$target][$column]) ? $column : $rig->firstNode($device)->column);
        };

        $frames = array_filter(
            $rig->frames,
            static fn (Frame $frame): bool => $rig->depth($frame->id) < $level || $spans($frame->id),
        );
        $nodes = [];
        foreach ($rig->nodes as $id => $box) {
            $target = $owner($id);
            if ($target === $id) {
                $nodes[$id] = $box;
            } elseif ($spans($target)) {
                $stub = self::stub($target, $box->column);
                $nodes[$stub] ??= new Node($stub, '', $box->column, $target, true);
            } elseif (!isset($nodes[$target])) {
                $frame = $rig->frames[$target];
                $nodes[$target] = new Node($target, $frame->label, $frame->column, $frame->parent);
            }
        }

        /** @var array<string, Link> $links */
        $links = [];
        foreach ($rig->links as $link) {
            if ($owner($link->from) === $owner($link->to)) {
                continue;
            }
            $from = $end($link->from);
            $to = $end($link->to);
            $key = "$from\0$to\0$link->kind";
            if (!isset($links[$key])) {
                $links[$key] = new Link($from, $to, $link->label, $link->kind);
            } elseif ($links[$key]->label !== $link->label) {
                $links[$key] = new Link($from, $to, '', $link->kind);
            }
        }

        return new Rig($rig->title, $rig->columns, $frames, $nodes, array_values($links));
    }

    /**
     * Id of the stub of a collapsed frame in one column.
     */
    private static function stub(string $frame, string $column): string
    {
        return "$frame: $column";
    }
}
