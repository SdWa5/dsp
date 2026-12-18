<?php

namespace App\Tests\Measurement;

use App\Measurement\Analyzer;
use App\Measurement\FileLock;
use App\Measurement\RecorderFactory;
use PHPUnit\Framework\TestCase;

/**
 * A take that starts a followed analyzer must not hand its locks to the analyzer's worker: a flock lives on in
 * every process that inherits its descriptor, so a worker started under the tuning session lock held it until the
 * analyzer stopped (hall, 18.12.2026).
 */
final class AnalyzerLockTest extends TestCase
{
    private string $directory;
    private Analyzer $analyzer;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/sdwa5-dsp-analyzer-lock-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        // Stands in for bin/console: the worker only sleeps
        file_put_contents($this->directory.'/console.php', "<?php\nsleep(10);\n");
        $this->analyzer = new Analyzer($this->directory.'/analyzer', $this->directory.'/console.php');
        $this->analyzer->setFollow(true);
    }

    protected function tearDown(): void
    {
        $this->analyzer->stop();
        foreach (glob($this->directory.'/{,analyzer/}*', \GLOB_BRACE) ?: [] as $path) {
            is_file($path) && unlink($path);
        }
        @rmdir($this->directory.'/analyzer');
        @rmdir($this->directory);
    }

    public function testATakeLeavesItsLocksToNoWorker(): void
    {
        $session = FileLock::acquire($this->directory.'/session.lock', 'Another step of this tuning session is running.');
        $measurement = FileLock::acquire($this->directory.'/measure.lock', 'Another measurement is running on this bridge.');

        $take = (new RecorderFactory('null', $this->analyzer))->create('null', 2, [1])->start(1, $this->directory.'/take.wav');
        $take->wait();
        $worker = $this->worker();
        self::assertNotNull($worker, 'The take starts the analyzer worker.');
        self::assertTrue(file_exists('/proc/'.$worker), 'The worker still runs.');

        fclose($session);
        fclose($measurement);
        foreach (['session.lock', 'measure.lock'] as $name) {
            $probe = fopen($this->directory.'/'.$name, 'c');
            self::assertNotFalse($probe);
            self::assertTrue(flock($probe, \LOCK_EX | \LOCK_NB), $name.' is free once the take ends.');
            fclose($probe);
        }
    }

    private function worker(): ?int
    {
        $state = json_decode((string) @file_get_contents($this->directory.'/analyzer/state.json'), true);

        return \is_array($state) && \is_int($state['worker'] ?? null) ? $state['worker'] : null;
    }
}
