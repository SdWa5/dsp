<?php

namespace App\Tests\I18n;

use App\AutoEq\AutoEq;
use App\AutoEq\Session;
use App\I18n\Message;
use App\Measurement\Solo;
use App\Protocol\Scale;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\YamlFileLoader;

/**
 * Messages for the browser: the CLI's English text stays the same, and every key the API sends is in the js
 * catalogue, so the browser can translate it.
 */
final class MessageTest extends TestCase
{
    public function testTextFillsTheParameters(): void
    {
        $message = new Message('Band %band% of %channel% holds a %filter%.', ['band' => 2, 'channel' => 'Out1', 'filter' => 'Low Pass']);

        self::assertSame('Band 2 of Out1 holds a Low Pass.', $message->text());
        self::assertSame(['key' => 'Band %band% of %channel% holds a %filter%. Hm.', 'params' => ['band' => 2, 'channel' => 'Out1', 'filter' => 'Low Pass'], 'text' => 'Band 2 of Out1 holds a Low Pass. Hm.'], $message->append(' Hm.')->jsonSerialize());
    }

    public function testTheCliTextIsUnchanged(): void
    {
        $output = ['gain' => Scale::dbToGain(3.0), 'comp' => ['ratio' => 0]];

        self::assertSame(
            'Out1 is set to +3.0 dB with its compressor at 1:1.0, where the 8x8 exaggerates every gain but 0 dB and adds the spectrum mirrored at 24 kHz.',
            Solo::exaggeratedGain(8, $output),
        );
        self::assertSame('Band 3 of Out2 holds a low pass and stays as it is.', AutoEq::keptWarning(9, 2, array_key_first(AutoEq::KEPT_TYPES)));
    }

    public function testEveryKeyTheApiSendsIsInTheJsCatalogue(): void
    {
        $catalogue = (new YamlFileLoader())->load(__DIR__.'/../../translations/js.en.yaml', 'en', 'js')->all('js');
        $state = ['outputs' => [['gain' => Scale::dbToGain(3.0), 'comp' => ['ratio' => 0]]]];
        $keys = [
            ...array_map(static fn (Message $m): string => $m->key, AutoEq::warningMessages($state, [8])),
            AutoEq::keptMessage(8, 0, array_key_first(AutoEq::KEPT_TYPES))->key,
        ];
        $session = Session::fromArray(['id' => 'x', 'outputs' => [8], 'bands' => 3, 'device' => 'default', 'mic_channels' => [1], 'seconds' => 8, 'settle' => 2.0, 'backup' => 'b.json', 'recordings' => [
            ['name' => 'Position 1', 'file' => 'a.wav', 'db' => [], 'verify' => false],
            ['name' => 'Verify 2', 'file' => 'b.wav', 'db' => [], 'verify' => true],
            ['name' => 'upload', 'file' => 'c.wav', 'db' => [], 'verify' => false],
        ]]);
        $labels = array_column($session->toPublic()['recordings'], 'label');
        self::assertNull($labels[2]);
        foreach ([...$keys, $labels[0]->key, $labels[1]->key] as $key) {
            self::assertArrayHasKey($key, $catalogue, $key);
        }
        self::assertCount(2, $keys);
    }
}
