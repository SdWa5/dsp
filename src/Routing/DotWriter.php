<?php

namespace App\Routing;

/**
 * Writes a rig as Graphviz DOT for `dot -Tsvg`. Each column is one rank, held left to right by an invisible
 * chain of the headers, which sit in a band under the diagram. Inside a column the boxes follow file order; dot
 * chooses only the order of frames within a column. Frames are nested clusters. A collapsed frame over several
 * columns is a cluster of invisible stubs, chained from left to right, and its links are clipped at its border.
 *
 * Arrows leave and enter at the middle of a box side: forward from east to west, a link back to an earlier
 * column from west to east without moving the columns, and a link inside one column without ports, which
 * would make it loop. Control links are dashed. The output is byte-identical for the same rig.
 */
final class DotWriter
{
    /** Free space around a padded link label, in points: the smallest that keeps every label off the frame borders. */
    private const LABEL_PADDING = 11;

    /**
     * @param bool $padLabels whether link labels get free space, see Rig::padsLabels()
     */
    public function write(Rig $rig, bool $padLabels = false): string
    {
        $lines = [
            'digraph rig {',
            '    graph [rankdir=LR, newrank=true, compound=true, bgcolor=transparent, nodesep=0.3, ranksep=0.6, fontname="Helvetica"];',
            '    node [shape=box, style=rounded, fontname="Helvetica", fontsize=11];',
            '    edge [fontname="Helvetica", fontsize=9];',
            '',
            '    subgraph cluster_headers {',
            '        style=invis;',
        ];
        foreach ($rig->columns as $index => $column) {
            $lines[] = \sprintf('        %s [label=<<B>%s</B>>, shape=plaintext, fontsize=12];', self::header($index), self::html($column));
        }
        $lines[] = '    }';
        $lines[] = '    '.implode(' -> ', array_map(self::header(...), array_keys($rig->columns))).' [style=invis, weight=1000];';
        $lines[] = '';

        array_push($lines, ...$this->members($rig, null, '    '));
        $lines[] = '';

        foreach (array_keys($rig->columns) as $index) {
            $members = [self::header($index)];
            $chains = [];
            foreach ($rig->nodes as $box) {
                if ($rig->columnIndex($box->id) === $index) {
                    $members[] = self::id($box->id);
                    $chains[$box->frame ?? ''][] = self::id($box->id);
                }
            }
            $lines[] = \sprintf('    { rank=same; %s; }', implode('; ', $members));
            foreach ($chains as $frame => $chain) {
                // dot 2.42 stacks a flat chain inside a cluster bottom to top, outside top to bottom (measured)
                if ('' !== $frame) {
                    $chain = array_reverse($chain);
                }
                if (\count($chain) > 1) {
                    $lines[] = \sprintf('    %s [style=invis];', implode(' -> ', $chain));
                }
            }
        }
        $lines[] = '';

        foreach ($rig->links as $link) {
            $lines[] = '    '.$this->link($rig, $link, $padLabels);
        }
        $lines[] = '}';

        return implode("\n", $lines)."\n";
    }

    /**
     * Boxes and frames directly inside $frame (null: outside every frame), each frame as a nested cluster.
     *
     * @return list<string>
     */
    private function members(Rig $rig, ?string $frame, string $indent): array
    {
        $lines = [];
        $stubs = [];
        foreach ($rig->nodes as $box) {
            if ($box->frame !== $frame) {
                continue;
            }
            if ($box->stub) {
                $lines[] = \sprintf('%s%s [label="", style=invis, width=0.2, height=0.2];', $indent, self::id($box->id));
                $stubs[$rig->columnIndex($box->id)] = self::id($box->id);
            } else {
                $lines[] = \sprintf('%s%s [label=<%s>];', $indent, self::id($box->id), self::html($box->label));
            }
        }
        if (\count($stubs) > 1) {
            ksort($stubs);
            $lines[] = \sprintf('%s%s [style=invis, weight=100];', $indent, implode(' -> ', $stubs));
        }
        foreach ($rig->frames as $child) {
            if ($child->parent !== $frame) {
                continue;
            }
            $label = self::html($child->label);
            $lines[] = \sprintf('%ssubgraph %s {', $indent, self::cluster($child->id));
            $lines[] = \sprintf(
                '%s    label=<%s>; color="%s"; penwidth=2; fontname="Helvetica"; fontsize=12;',
                $indent,
                Frame::SYSTEM === $child->style ? "<B>$label</B>" : "<I>$label</I>",
                $child->color,
            );
            array_push($lines, ...$this->members($rig, $child->id, $indent.'    '));
            $lines[] = $indent.'}';
        }

        return $lines;
    }

    private function link(Rig $rig, Link $link, bool $padLabels): string
    {
        $attributes = [];
        $from = $link->from;
        $to = $link->to;
        if (isset($rig->frames[$from])) {
            $attributes[] = 'ltail='.self::cluster($from);
            $from = $rig->firstNode($from)->id;
        } elseif ($rig->nodes[$from]->stub && null !== $rig->nodes[$from]->frame) {
            $attributes[] = 'ltail='.self::cluster($rig->nodes[$from]->frame);
        }
        if (isset($rig->frames[$to])) {
            $attributes[] = 'lhead='.self::cluster($to);
            $to = $rig->firstNode($to)->id;
        } elseif ($rig->nodes[$to]->stub && null !== $rig->nodes[$to]->frame) {
            $attributes[] = 'lhead='.self::cluster($rig->nodes[$to]->frame);
        }

        $tail = $rig->columnIndex($link->from);
        $head = $rig->columnIndex($link->to);
        if ($tail < $head) {
            $attributes[] = 'tailport=e';
            $attributes[] = 'headport=w';
        } elseif ($tail > $head) {
            $attributes[] = 'constraint=false';
            $attributes[] = 'tailport=w';
            $attributes[] = 'headport=e';
        }
        if ('' !== $link->label) {
            $label = self::html($link->label);
            $attributes[] = \sprintf('label=<%s>', $padLabels ? self::padded($label) : $label);
        }
        if (Link::CONTROL === $link->kind) {
            $attributes[] = 'style=dashed';
        }

        return \sprintf('%s -> %s%s;', self::id($from), self::id($to), [] === $attributes ? '' : ' ['.implode(', ', $attributes).']');
    }

    private static function padded(string $label): string
    {
        return \sprintf(
            '<TABLE BORDER="0" CELLBORDER="0" CELLSPACING="0" CELLPADDING="%d"><TR><TD>%s</TD></TR></TABLE>',
            self::LABEL_PADDING,
            $label,
        );
    }

    private static function header(int $index): string
    {
        return self::id("column $index");
    }

    private static function cluster(string $frame): string
    {
        return self::id("cluster_$frame");
    }

    private static function id(string $id): string
    {
        return '"'.addcslashes($id, '"\\').'"';
    }

    /**
     * Text for an HTML-like label: escaped, with "\n" as a line break.
     */
    private static function html(string $text): string
    {
        return implode('<BR/>', array_map(
            static fn (string $line): string => htmlspecialchars($line, \ENT_XML1 | \ENT_QUOTES),
            explode("\n", $text),
        ));
    }
}
