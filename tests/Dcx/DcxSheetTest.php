<?php

namespace App\Tests\Dcx;

use App\Command\DcxCommand;
use App\Dcx\DcxSheet;
use App\Dcx\DcxState;
use PHPUnit\Framework\TestCase;

final class DcxSheetTest extends TestCase
{
    /** A real readback of the hall's DCX2496, 2026-12-17, saved by `sdwa5-dsp:dcx state --save` */
    public const LINKS = __DIR__.'/../fixtures/dcx-links.json';

    /**
     * @return array{setup: array<string, string>, inputs: list<array<string, mixed>>, outputs: list<array<string, mixed>>}
     */
    private static function links(): array
    {
        return DcxSheet::of(DcxCommand::load(self::LINKS)->toArray());
    }

    public function testShowsTheWholeSetupInMenuOrder(): void
    {
        $setup = self::links()['setup'];

        self::assertSame(DcxSheet::SETUP, array_keys($setup));
        self::assertSame('lhlhlh', $setup['output_config']);
        self::assertSame('on', $setup['stereolink']);
        self::assertSame('A+B', $setup['stereolink_mode']);
        self::assertSame('on', $setup['crossover_link']);
        self::assertSame('off', $setup['delay_link']);
        self::assertSame('20 °C', $setup['air_temperature']);
        self::assertSame('+0.0 dB', $setup['input_a_sum_gain']);
        self::assertSame('off', $setup['mute_outs_when_powered']);
    }

    public function testShowsAllFourInputs(): void
    {
        $inputs = self::links()['inputs'];

        self::assertSame(['In A', 'In B', 'In C', 'In Sum'], array_column($inputs, 'input'));
        self::assertSame(DcxSheet::INPUT_COLUMNS, array_keys($inputs[0]));
        self::assertSame('+0.0 dB', $inputs[0]['gain']);
        self::assertSame(['summary' => '0.000 ms', 'table' => 'delay', 'rows' => [['off', '0 cm', '—']]], $inputs[0]['delay']);
        self::assertSame(['summary' => 'off × 0', 'table' => 'eq', 'rows' => []], $inputs[0]['eq']);
        self::assertSame(
            ['summary' => 'off', 'table' => 'dynamic_eq', 'rows' => [['Bandpass', '1000 Hz', '+0.0 dB', '1', '12dB', '0.0 dB', '2.0:1', '100 ms', '501 ms']]],
            $inputs[0]['dynamic_eq'],
        );
    }

    public function testShowsEachOutputWithNameLimiterAndBands(): void
    {
        $outputs = self::links()['outputs'];

        self::assertSame(DcxSheet::OUTPUT_COLUMNS, array_keys($outputs[0]));
        self::assertSame(['Left Low', 'Left Hi', 'Right Low', 'Right Hi', 'Full-range', 'Full-range'], array_column($outputs, 'name'));
        self::assertSame('on · -9.0 dB · 201 ms', $outputs[0]['limiter']);
        self::assertSame('on · -10.3 dB · 119 ms', $outputs[1]['limiter']);
        self::assertSame('-3.2 dB', $outputs[1]['gain']);
        self::assertSame('lr24 2510 Hz', $outputs[1]['hpf']);
        self::assertSame('off 20000 Hz', $outputs[1]['lpf']);
        self::assertSame('0°', $outputs[1]['phase']);
        self::assertSame('muted', $outputs[5]['mute']);
        self::assertSame(['on', '0 cm', '0 mm'], $outputs[0]['delay']['rows'][0]);
        // EQ off with one band set: the band still shows, as the device keeps it
        self::assertSame(['summary' => 'off × 1', 'table' => 'eq', 'rows' => [['1', 'Bandpass', '3850 Hz', '-3.0 dB', '1', '12dB']]], $outputs[1]['eq']);
    }

    public function testListsOnlyTheBandsInUse(): void
    {
        $out2 = DcxSheet::of(FieldState::state()->toArray())['outputs'][1];
        $eq = $out2['eq'];
        self::assertIsArray($eq);

        self::assertSame('on × 2', $eq['summary']);
        self::assertCount(2, $eq['rows']);
        self::assertSame(['2', 'Bandpass', '12000 Hz', '-2.0 dB', '1'], \array_slice($eq['rows'][1], 0, 5));
        self::assertSame('6.499 ms', DcxSheet::summary($out2['delay']));
    }

    public function testEveryFoldNamesAColumnSetOfItsWidth(): void
    {
        foreach ([...self::links()['inputs'], ...self::links()['outputs']] as $row) {
            foreach ($row as $cell) {
                if (!\is_array($cell)) {
                    continue;
                }
                foreach ($cell['rows'] as $cells) {
                    self::assertCount(\count(DcxSheet::FOLDS[$cell['table']]), $cells, $cell['table']);
                }
            }
        }
    }

    public function testAValueOutsideItsListStaysReadable(): void
    {
        $state = DcxState::blank()->with(5, 64, 120);

        self::assertSame('#120', DcxSheet::of($state->toArray())['outputs'][0]['name']);
    }
}
