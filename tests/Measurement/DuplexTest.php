<?php

namespace App\Tests\Measurement;

use App\Measurement\Duplex;
use App\Measurement\Recorder;
use App\Measurement\RecorderFactory;
use PHPUnit\Framework\TestCase;

/**
 * Duplex with php one-liners in place of aplay and arecord.
 */
final class DuplexTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/sdwa5-dsp-duplex-'.bin2hex(random_bytes(4)).'.wav';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /**
     * @param string $recorder PHP code of the recorder, $argv[1] is the path
     * @param string $player   PHP code of the player
     */
    private static function duplex(string $recorder, string $player): Duplex
    {
        $factory = new class($recorder) extends RecorderFactory {
            public function __construct(private readonly string $code)
            {
                parent::__construct();
            }

            public function create(string $device, int $channels, array $mics = [], ?int $reference = null): Recorder
            {
                return new class($this->code) extends Recorder {
                    public function __construct(private readonly string $code)
                    {
                        parent::__construct('fake', 1);
                    }

                    public function command(int $seconds, string $path): array
                    {
                        return ['php', '-r', $this->code, $path];
                    }
                };
            }
        };

        return new class($factory, $player) extends Duplex {
            public function __construct(RecorderFactory $factory, private readonly string $code)
            {
                parent::__construct($factory);
            }

            protected function playCommand(string $device, string $path): array
            {
                return ['php', '-r', $this->code];
            }
        };
    }

    public function testRecordsWhileThePlayerRuns(): void
    {
        $ticks = 0;
        $path = self::duplex('usleep(400000); file_put_contents($argv[1], "RIFF");', 'usleep(200000);')
            ->run('play.wav', 0.2, 'default', 'default', 1, $this->path, function () use (&$ticks): void { ++$ticks; });
        self::assertSame($this->path, $path);
        self::assertSame('RIFF', file_get_contents($this->path));
        self::assertGreaterThan(0, $ticks);
    }

    public function testARecorderThatEndsAtOnceThrowsItsError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Device or resource busy');
        self::duplex('fwrite(STDERR, "Device or resource busy"); exit(1);', 'usleep(1);')
            ->run('play.wav', 0.2, 'default', 'default', 1, $this->path);
    }

    public function testAFailingPlayerThrowsItsError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('aplay failed on "default": no such card');
        self::duplex('usleep(2000000);', 'fwrite(STDERR, "no such card"); exit(1);')
            ->run('play.wav', 0.2, 'default', 'default', 1, $this->path);
    }
}
