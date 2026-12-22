<?php

namespace App\Tuning\Report\Hall;

/**
 * The names of the take sets in words: what played and where, and which filters were active. The names of the files
 * stay the ones take-ways.sh was called with.
 */
final class HallSetNames
{
    private const SHOW = 'show';
    private const BASE = 'base: low-pass of OUT3 and OUT4 off';
    private const FLEXY_CUT = 'show with the Flexy cut, −6 dB at 104 Hz';

    /** @var array<string, array{string, string}> set => [title, filter state] */
    private const SETS = [
        'skram-both-floor' => ['Both SKRAM, floor spots', self::SHOW],
        'skram-both-floor-base' => ['Both SKRAM, floor spots, base', self::BASE],
        'flexy-both-floor' => ['Both Flexy, floor spots', self::SHOW],
        'flexy-both-floor-base' => ['Both Flexy, floor spots, base', self::BASE],
        'tops-floor' => ['Tops, floor spots', self::SHOW],
        'stack-raw-floor' => ['Whole stack, floor spots', self::SHOW],
        'stack-raw-floor-base' => ['Whole stack, floor spots, base', self::BASE],
        'match' => ['Take 0, three mics side by side', self::SHOW],
        'skram-both-again' => ['Both SKRAM, on stands', self::SHOW],
        'flexy-both-again' => ['Both Flexy, on stands', self::SHOW],
        'tops-again' => ['Tops, on stands', self::SHOW],
        'stack-raw-again' => ['Whole stack, on stands', self::SHOW],
        'skram-both-base-again' => ['Both SKRAM, on stands, base', self::BASE],
        'flexy-both-base-again' => ['Both Flexy, on stands, base', self::BASE],
        'stack-raw-base-again' => ['Whole stack, on stands, base', self::BASE],
        'flexy-both-again-2' => ['Both Flexy, on stands, repeat', self::SHOW],
        'skram-both-wiz' => ['Both SKRAM, in the wizard', self::FLEXY_CUT],
        'flexy-both-wiz' => ['Both Flexy, in the wizard', self::FLEXY_CUT],
        'subs-both-wiz' => ['All subs, in the wizard', self::FLEXY_CUT],
        'subs-cand-i' => ['All subs, candidate I', 'Flexy inverted, SKRAM delay 302 samples'],
        'subs-cand-n' => ['All subs, candidate N', 'SKRAM delay 86 samples'],
        'subs-cand-h' => ['All subs, candidate H', 'SKRAM high-pass 35.1 Hz, delay 120 samples'],
        'tops-eq-wiz' => ['Tops with the cut', '−6.0 dB at 396.9 Hz, Q 0.90'],
        'stack-wiz-aligned' => ['Whole stack after the wizard', 'the show base, tops delay 384 samples'],
    ];

    /**
     * The set in words, its own name for a set this map does not know.
     */
    public static function title(string $set): string
    {
        return self::SETS[$set][0] ?? $set;
    }

    /**
     * The set in words with its name behind it, as the sections are titled.
     *
     * @param string $detail a word on the takes, between the title and the name
     */
    public static function heading(string $set, string $detail = ''): string
    {
        return isset(self::SETS[$set]) ? self::SETS[$set][0].$detail.' ('.$set.')' : $set.$detail;
    }

    /**
     * The filters of the set, null for a set this map does not know.
     */
    public static function state(string $set): ?string
    {
        return self::SETS[$set][1] ?? null;
    }
}
