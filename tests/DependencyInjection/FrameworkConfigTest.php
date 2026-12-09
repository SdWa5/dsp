<?php

namespace App\Tests\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\DependencyInjection\FrameworkExtension;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

/**
 * Keeps config/reference.php identical across builds: every build must know the dev environment.
 */
final class FrameworkConfigTest extends TestCase
{
    public function testEveryBuildKnowsTheDevEnvironment(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new FrameworkExtension());

        $loader = new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 2).'/config/packages'), 'test');
        $loader->load('framework.yaml');

        $knownEnvs = $container->getParameter('.container.known_envs');

        self::assertIsArray($knownEnvs);
        self::assertContains('dev', $knownEnvs);
    }
}
