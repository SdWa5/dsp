<?php

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Releases the session lock before an API controller runs. PHP keeps a session locked from its start to its save,
 * and all requests of one browser share a session, so a take of the tuning wizard or of Auto EQ, which records
 * inside its request, would hold back that browser's Mute until the take ends, and the waiting requests would fill
 * the PHP-FPM pool. The firewall has read the login by now. Its listener writes the login back after the controller,
 * which opens the session again for that moment only. The event stream is released here as well.
 */
#[AsEventListener(KernelEvents::CONTROLLER)]
final class SessionReleaseListener
{
    public function __invoke(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !str_starts_with($request->getPathInfo(), '/api/') || !$request->hasSession()) {
            return;
        }
        $session = $request->getSession();
        if ($session->isStarted()) {
            $session->save();
        }
    }
}
