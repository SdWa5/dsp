<?php

namespace App\Tests\EventListener;

use App\EventListener\SessionReleaseListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class SessionReleaseListenerTest extends TestCase
{
    public function testApiRequestReleasesTheSessionAndKeepsItsData(): void
    {
        $request = $this->requestWithSession('/api/tuning/check');
        $session = $request->getSession();
        $session->set('login', 'crew');

        $this->dispatch($request, HttpKernelInterface::MAIN_REQUEST);

        self::assertFalse($session->isStarted());
        self::assertSame('crew', $session->get('login'));
    }

    public function testPagesKeepTheirSessionOpen(): void
    {
        $request = $this->requestWithSession('/');

        $this->dispatch($request, HttpKernelInterface::MAIN_REQUEST);

        self::assertTrue($request->getSession()->isStarted());
    }

    public function testSubRequestsLeaveTheSessionAlone(): void
    {
        $request = $this->requestWithSession('/api/state');

        $this->dispatch($request, HttpKernelInterface::SUB_REQUEST);

        self::assertTrue($request->getSession()->isStarted());
    }

    public function testRequestsWithoutSessionOrUnstartedSessionPass(): void
    {
        $withoutSession = Request::create('/api/state');
        $this->dispatch($withoutSession, HttpKernelInterface::MAIN_REQUEST);

        $unstarted = Request::create('/api/state');
        $unstarted->setSession(new Session(new MockArraySessionStorage()));
        $this->dispatch($unstarted, HttpKernelInterface::MAIN_REQUEST);

        self::assertFalse($withoutSession->hasSession());
        self::assertFalse($unstarted->getSession()->isStarted());
    }

    private function requestWithSession(string $path): Request
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = Request::create($path);
        $request->setSession($session);

        return $request;
    }

    private function dispatch(Request $request, int $type): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        (new SessionReleaseListener())(new ControllerEvent($kernel, static fn (): null => null, $request, $type));
    }
}
