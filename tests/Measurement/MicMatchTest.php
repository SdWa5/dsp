<?php

namespace App\Tests\Measurement;

use App\Measurement\Calibration;
use App\Measurement\MicMatch;
use PHPUnit\Framework\TestCase;

/**
 * MicMatch on hand-built takes: the sign of the curve, the bands left out and the refused mics.
 */
final class MicMatchTest extends TestCase
{
    private const BANDS = ['100' => 100.0, '1k' => 1000.0, '10k' => 10000.0];

    /**
     * A take channel with one band per BANDS entry.
     *
     * @param array<int|string, float>      $db        level per label (PHP keys a label such as "100" as an integer)
     * @param array<int|string, float>|null $coherence γ² per label, or no transfer function
     *
     * @return array<string, mixed>
     */
    private static function channel(array $db, ?array $coherence = null, ?string $calibration = null): array
    {
        $bands = [];
        foreach (self::BANDS as $label => $hz) {
            if (isset($db[$label])) {
                $bands[] = ['hz' => $hz, 'label' => (string) $label, 'db' => $db[$label]];
            }
        }

        return [
            'calibration' => $calibration,
            'bands' => $bands,
            'transfer' => null === $coherence ? null : ['bands' => array_map(static fn (int|string $label, float $c): array => ['label' => (string) $label, 'coherence' => $c], array_keys($coherence), $coherence)],
        ];
    }

    public function testACurveIsTheFurtherMicMinusTheReferenceMic(): void
    {
        $take = ['relative' => 1, 'reference_input' => null, 'channels' => [
            '1' => self::channel(['100' => -40.0, '1k' => -42.0, '10k' => -50.0]),
            '2' => self::channel(['100' => -38.0, '1k' => -40.0, '10k' => -51.5]),
        ]];

        $curves = MicMatch::curves($take, 1);

        self::assertSame([2], array_keys($curves));
        self::assertNull($curves[2]['problem']);
        self::assertSame([[100.0, 2.0], [1000.0, 2.0], [10000.0, -1.5]], array_map(static fn (array $p): array => [$p['hz'], $p['db']], $curves[2]['points']));
        self::assertSame([], $curves[2]['left_out']);

        // The file reads back as the same curve.
        $read = Calibration::parse(MicMatch::file($curves[2]['points'], ['input 2 onto input 1']));
        self::assertSame([100.0, 1000.0, 10000.0], $read->freqs);
        self::assertSame([2.0, 2.0, -1.5], $read->db);
    }

    public function testLeavesOutFloorMissingAndIncoherentBandsAndTheLoopback(): void
    {
        $take = ['relative' => 1, 'reference_input' => 6, 'channels' => [
            '1' => self::channel(['100' => -40.0, '1k' => -42.0, '10k' => -50.0], ['100' => 0.9, '1k' => 0.99, '10k' => 0.99]),
            // 100 floor, 10k missing
            '2' => self::channel(['100' => -200.0, '1k' => -41.0], ['100' => 0.0, '1k' => 0.99]),
            // 100 incoherent at this mic, 10k (below) at the reference mic
            '3' => self::channel(['100' => -39.0, '1k' => -43.0, '10k' => -49.0], ['100' => 0.3, '1k' => 0.99, '10k' => 0.98]),
            '6' => self::channel(['100' => -10.0, '1k' => -10.0, '10k' => -10.0]),
        ]];
        $take['channels']['1']['transfer']['bands'][2]['coherence'] = 0.2;

        $curves = MicMatch::curves($take, 1);

        self::assertSame([2, 3], array_keys($curves));
        self::assertSame(['100'], $curves[2]['left_out']);
        self::assertSame('Input 2 has fewer than two usable bands.', $curves[2]['problem']);
        self::assertSame(['100', '10k'], $curves[3]['left_out']);
        self::assertSame([['label' => '1k', 'db' => -1.0]], array_map(static fn (array $p): array => ['label' => $p['label'], 'db' => $p['db']], $curves[3]['points']));
        self::assertSame('Input 3 has fewer than two usable bands.', $curves[3]['problem']);
    }

    public function testRefusesAMicTheTakeAlreadyCorrected(): void
    {
        $take = ['relative' => 1, 'channels' => [
            '1' => self::channel(['100' => -40.0, '1k' => -42.0], null, 'files/calibration/m1-factory.txt'),
            '2' => self::channel(['100' => -38.0, '1k' => -40.0], null, 'files/calibration/old-in2.txt'),
            '3' => self::channel(['100' => -41.0, '1k' => -41.0]),
        ]];

        $curves = MicMatch::curves($take, 1);

        self::assertSame('The take already corrects input 2 with files/calibration/old-in2.txt. Match from a take without --cal on it.', $curves[2]['problem']);
        // A calibrated reference mic is what the others are brought onto.
        self::assertNull($curves[3]['problem']);
        self::assertSame([-1.0, 1.0], array_column($curves[3]['points'], 'db'));
    }

    public function testRejectsAReferenceThatIsNoMicOfTheTake(): void
    {
        $take = ['reference_input' => 6, 'channels' => ['1' => self::channel(['100' => -40.0]), '6' => self::channel(['100' => -10.0])]];

        foreach ([[2, 'Input 2 is not in the take, which holds 1,6.'], [6, 'Input 6 records the reference loopback, not a mic.']] as [$reference, $message]) {
            try {
                MicMatch::curves($take, $reference);
                self::fail('No exception for input '.$reference);
            } catch (\InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }

        $this->expectExceptionMessage('The take holds no channels.');
        MicMatch::curves(['channels' => []], 1);
    }
}
