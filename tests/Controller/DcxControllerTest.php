<?php

namespace App\Tests\Controller;

use App\Command\DcxCommand;
use App\Controller\DcxController;
use App\Dcx\DcxSheet;
use App\Dcx\Frame;
use App\Tests\Dcx\DcxSheetTest;
use App\Tests\Dcx\FakePort;
use App\Tests\Dcx\FieldState;
use PHPUnit\Framework\TestCase;

final class DcxControllerTest extends TestCase
{
    public function testReadsTheStateWithoutWriting(): void
    {
        $port = new FakePort(FieldState::state());

        $response = (new DcxController(static fn (string $device): FakePort => $port))();
        $data = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(FieldState::state()->hash(), $data['sha256']);
        self::assertSame('but24', $data['state']['outputs'][1]['highpass_filter']);
        self::assertSame([], $port->sent(Frame::DIRECT));
    }

    public function testSendsTheSheetOfARealReadback(): void
    {
        $state = DcxCommand::load(DcxSheetTest::LINKS);
        $port = new FakePort($state);

        $response = (new DcxController(static fn (string $device): FakePort => $port))();
        $data = json_decode((string) $response->getContent(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($state->hash(), $data['sha256']);
        self::assertSame(DcxSheet::of($state->toArray()), $data['sheet']);
        self::assertSame('Left Hi', $data['sheet']['outputs'][1]['name']);
        self::assertSame('off × 1', DcxSheet::summary($data['sheet']['outputs'][1]['eq']));
        self::assertSame([], $port->sent(Frame::DIRECT));
    }

    public function testNoAnswerIsAConflict(): void
    {
        $port = new FakePort(FieldState::state());
        $port->dropDumps = 100;

        $response = (new DcxController(static fn (string $device): FakePort => $port))();

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('No stable readback', (string) $response->getContent());
    }
}
