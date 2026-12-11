<?php

namespace App\Tests\Controller;

use App\Tests\Support\Crew;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The crew login guards every page and API endpoint (config/packages/security.yaml).
 */
final class SecurityTest extends WebTestCase
{
    public function testLoginPageIsPublic(): void
    {
        $client = self::createClient();
        $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="_password"]');
        self::assertSelectorExists('input[name="_csrf_token"]');
    }

    public function testEditorRedirectsToLogin(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function apiRequests(): iterable
    {
        yield 'state' => ['GET', '/api/state'];
        yield 'events' => ['GET', '/api/events'];
        yield 'write' => ['POST', '/api/write'];
        yield 'upload' => ['POST', '/api/upload'];
        yield 'download' => ['GET', '/api/download'];
        yield 'tuning' => ['POST', '/api/tuning/start'];
        yield 'analyzer' => ['POST', '/api/analyzer/start'];
        yield 'autoeq' => ['POST', '/api/autoeq/upload'];
    }

    #[DataProvider('apiRequests')]
    public function testApiAnswers401WithoutLogin(string $method, string $path): void
    {
        $client = self::createClient();
        $client->request($method, $path, server: ['HTTP_X_SDWA5_DSP' => '1']);

        self::assertResponseStatusCodeSame(401);
        self::assertJsonStringEqualsJsonString('{"error":"Login required."}', (string) $client->getResponse()->getContent());
    }

    public function testWrongPasswordStaysOut(): void
    {
        $client = self::createClient();
        $client->request('GET', '/login');
        $client->submitForm('login', ['_password' => 'wrong']);

        self::assertResponseRedirects('/login');
        $client->followRedirect();
        self::assertSelectorExists('.login__error');
        $client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testRightPasswordOpensTheEditorAndSetsRememberMe(): void
    {
        $client = self::createClient();
        $client->request('GET', '/login');
        $client->submitForm('login', ['_password' => 'test']);

        self::assertResponseRedirects('/');
        self::assertResponseHasCookie('REMEMBERME');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testLogoutEndsTheSession(): void
    {
        $client = Crew::login(self::createClient());
        $crawler = $client->request('GET', '/');
        $client->click($crawler->filter('a[href^="/logout"]')->link());
        $client->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    public function testWithoutPasswordHashNobodyLogsIn(): void
    {
        $_SERVER['SDWA5_DSP_PASSWORD_HASH'] = $_ENV['SDWA5_DSP_PASSWORD_HASH'] = '';
        try {
            $client = self::createClient();
            $client->request('GET', '/login');
            $client->submitForm('login', ['_password' => '']);

            self::assertResponseRedirects('/login');
        } finally {
            unset($_SERVER['SDWA5_DSP_PASSWORD_HASH'], $_ENV['SDWA5_DSP_PASSWORD_HASH']);
        }
    }
}
