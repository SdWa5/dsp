<?php

namespace App\Tests\Support;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Logs a test browser in as the crew account, which every page and API endpoint needs. The password matches
 * the test configuration, else the firewall would see a changed user on the next request and log it out.
 */
final class Crew
{
    public static function login(KernelBrowser $browser): KernelBrowser
    {
        return $browser->loginUser(new InMemoryUser('crew', 'test', ['ROLE_USER']));
    }
}
