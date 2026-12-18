<?php

namespace App\Tests\Countdown;

use App\Countdown\CountdownSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CountdownSettingsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-countdown-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testTheDefaultsAreOffWithTheHallPatternOnThePaAndTheOverlayOn(): void
    {
        self::assertSame([
            'lead' => 0, 'gaps' => [15, 8, 4, 2, 1], 'via' => 'pa', 'outputs' => '', 'trim' => -30.0, 'sine' => 1000,
            'loud' => 0.0, 'quiet' => -6.0, 'speech' => false, 'end' => false, 'playback' => 'default',
            'visual' => true, 'size' => 'normal', 'vibrate' => true,
        ], (new CountdownSettings())->toArray());
        self::assertSame(['visual' => true, 'size' => 'normal', 'vibrate' => true], (new CountdownSettings())->overlay());
        self::assertNull((new CountdownSettings())->channels());
    }

    public function testValuesFromAFormOrTheConsoleAreReadAndTheRestKept(): void
    {
        $base = new CountdownSettings(lead: 20, speech: true);

        $settings = $base->with(['lead' => '30', 'gaps' => '10, 5,1', 'outputs' => 'Out2, out1', 'trim' => '-24.5', 'end' => 'on', 'speech' => false]);

        self::assertSame(30, $settings->lead);
        self::assertSame([10, 5, 1], $settings->gaps);
        self::assertSame('out2,out1', $settings->outputs);
        self::assertSame([9, 8], $settings->channels());
        self::assertSame(-24.5, $settings->trim);
        self::assertTrue($settings->end);
        self::assertFalse($settings->speech);
        self::assertSame('pa', $settings->via);
        self::assertSame('', $settings->with(['outputs' => 'all'])->outputs);

        $overlay = $settings->with(['via' => 'none', 'visual' => 'off', 'size' => 'huge', 'vibrate' => '0']);
        self::assertSame(['none', ['visual' => false, 'size' => 'huge', 'vibrate' => false]], [$overlay->via, $overlay->overlay()]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function badValues(): iterable
    {
        yield 'negative lead' => [['lead' => -5], 'The lead takes 0 to 600 seconds'];
        yield 'long lead' => [['lead' => 601], 'The lead takes 0 to 600 seconds'];
        yield 'no gaps' => [['gaps' => ''], 'The pattern takes 1 to 20 gaps'];
        yield 'zero gap' => [['gaps' => [15, 0]], 'The pattern takes 1 to 20 gaps'];
        yield 'text gap' => [['gaps' => 'a,b'], 'whole seconds'];
        yield 'unknown way' => [['via' => 'phone'], 'pa, board or none'];
        yield 'unknown size' => [['size' => 'giant'], 'normal or huge'];
        yield 'overlay switch' => [['visual' => 'perhaps'], 'on or off'];
        yield 'input' => [['outputs' => 'in1'], 'outputs only'];
        yield 'boost' => [['trim' => 3], 'The chime trim takes -60 to 0 dB'];
        yield 'no sine there' => [['sine' => 15], 'no sine near'];
        yield 'loud boost' => [['loud' => 2], 'The loud chime takes -40 to 0 dB'];
        yield 'shell in the device' => [['playback' => 'default; rm -rf /'], 'ALSA device'];
        yield 'switch' => [['end' => 'maybe'], 'on or off'];
        yield 'unknown key' => [['volume' => 3], 'Unknown countdown setting volume'];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('badValues')]
    public function testABadValueIsRefused(array $values, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        CountdownSettings::fromArray($values);
    }

    public function testSavedSettingsLoadAgainAndNoFileMeansTheDefaults(): void
    {
        $file = $this->directory.'/settings.json';
        self::assertEquals(new CountdownSettings(), CountdownSettings::load($file));

        $settings = new CountdownSettings(lead: 45, gaps: [20, 10, 5], via: 'board', outputs: 'out3', speech: true, end: true, playback: 'plughw:CARD=AMLAUGESOUND,DEV=0');
        $settings->save($file);

        self::assertEquals($settings, CountdownSettings::load($file));
        self::assertSame([], glob($this->directory.'/*.tmp'));
    }

    public function testABrokenFileIsReportedAndNeverPlays(): void
    {
        mkdir($this->directory);
        file_put_contents($this->directory.'/settings.json', '{"lead": -1}');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The lead takes 0 to 600 seconds');

        CountdownSettings::load($this->directory.'/settings.json');
    }
}
