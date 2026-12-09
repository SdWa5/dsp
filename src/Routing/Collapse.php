<?php

namespace App\Routing;

/**
 * The views of a rig, one per frame depth: level 0 collapses every top frame into one box, each further level
 * opens one more depth, and the last level shows every device.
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
     * Replaces every frame of depth $level, with all it holds, by one box in the frame's column, at the place of
     * its first box. Link ends move to that box; links inside it disappear, and links that become equal in ends
     * and kind merge, keeping their label only when all labels agree.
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

        $frames = array_filter($rig->frames, static fn (Frame $frame): bool => $rig->depth($frame->id) < $level);
        $nodes = [];
        foreach ($rig->nodes as $id => $box) {
            $target = $owner($id);
            if ($target === $id) {
                $nodes[$id] = $box;
            } elseif (!isset($nodes[$target])) {
                $frame = $rig->frames[$target];
                $nodes[$target] = new Node($target, $frame->label, $frame->column, $frame->parent);
            }
        }

        /** @var array<string, Link> $links */
        $links = [];
        foreach ($rig->links as $link) {
            $from = $owner($link->from);
            $to = $owner($link->to);
            if ($from === $to) {
                continue;
            }
            $key = "$from\0$to\0$link->kind";
            if (!isset($links[$key])) {
                $links[$key] = new Link($from, $to, $link->label, $link->kind);
            } elseif ($links[$key]->label !== $link->label) {
                $links[$key] = new Link($from, $to, '', $link->kind);
            }
        }

        return new Rig($rig->title, $rig->columns, $frames, $nodes, array_values($links));
    }
}
