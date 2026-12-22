<?php

namespace App\Tests\Preset;

use App\Preset\PresetLibrary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PresetLibraryTest extends TestCase
{
    private string $directory;
    private PresetLibrary $library;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/presets-'.bin2hex(random_bytes(4));
        $this->library = new PresetLibrary($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testListsTheNewestFirstAndBothKindsApart(): void
    {
        self::assertSame([], $this->library->names(PresetLibrary::MATRIX));

        foreach (['2026-12-17-named.bin', '2026-12-19-krampustek.bin', '2026-12-18-hall-tuned.dcx.json', 'x.review.json', 'README.md'] as $file) {
            (new Filesystem())->dumpFile($this->directory.'/'.$file, '');
        }

        self::assertSame(['2026-12-19-krampustek', '2026-12-17-named'], $this->library->names(PresetLibrary::MATRIX));
        self::assertSame(['2026-12-18-hall-tuned'], $this->library->names(PresetLibrary::DCX));
        self::assertSame($this->directory.'/2026-12-17-named.bin', $this->library->path('2026-12-17-named', PresetLibrary::MATRIX));
        self::assertSame($this->directory.'/2026-12-17-named.dcx.json', $this->library->free('2026-12-17-named', PresetLibrary::DCX));
    }

    public function testAnExistingNameIsNotFree(): void
    {
        (new Filesystem())->dumpFile($this->directory.'/show.bin', '');

        $this->expectExceptionMessage('exists already');
        $this->library->free('show', PresetLibrary::MATRIX);
    }

    #[DataProvider('names')]
    public function testANameIsNoPath(string $name): void
    {
        $refused = 0;
        foreach (['path', 'free'] as $method) {
            try {
                $this->library->{$method}($name, PresetLibrary::MATRIX);
            } catch (\InvalidArgumentException) {
                ++$refused;
            }
        }
        self::assertSame(2, $refused);
    }

    /** @return iterable<array{string}> */
    public static function names(): iterable
    {
        yield [''];
        yield ['../secret'];
        yield ['a/b'];
        yield ['.hidden'];
        yield ["show\n"];
    }
}
