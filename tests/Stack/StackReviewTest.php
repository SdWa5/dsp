<?php

declare(strict_types=1);

namespace App\Tests\Stack;

use App\Stack\StackReview;
use PHPUnit\Framework\TestCase;

/** The review beside the show base: found by the dump's name, every row complete, the certainty in words. */
final class StackReviewTest extends TestCase
{
    private const SHOW_BASE = __DIR__.'/../../files/presets/2026-12-18-hall-tuned.bin';

    public function testReadsTheShowBaseReview(): void
    {
        $review = StackReview::find(self::SHOW_BASE);

        self::assertNotNull($review);
        self::assertSame('2026-12-18', $review->reviewed);
        self::assertCount(12, $review->rows);
        self::assertSame('SKRAM high-pass', $review->rows[0]['parameter']);
        self::assertEquals(['high' => 6, 'medium' => 4, 'low' => 2], array_count_values(array_column($review->rows, 'certainty')));
        self::assertSame('Compressors OUT3/OUT4', $review->rows[11]['parameter']);
    }

    public function testNamesTheFileBesideTheDump(): void
    {
        self::assertSame('files/presets/a.review.json', StackReview::path('files/presets/a.bin'));
        self::assertNull(StackReview::find(__DIR__.'/../../files/presets/2026-12-17-optimal-order.bin'));
    }

    public function testRefusesACertaintyThatIsNoWord(): void
    {
        $dir = sys_get_temp_dir().'/sdwa5-dsp-review-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/x.review.json', json_encode(['reviewed' => '2026-12-18', 'about' => '', 'rows' => [
            ['parameter' => 'p', 'value' => 'v', 'set_by' => 's', 'basis' => 'b', 'certainty' => 'green', 'note' => ''],
        ]]));

        try {
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage('row 1 has certainty "green", not one of high, medium, low');
            StackReview::find($dir.'/x.bin');
        } finally {
            unlink($dir.'/x.review.json');
            rmdir($dir);
        }
    }
}
