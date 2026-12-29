<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use WebExMachina\McpBundle\McpBundle;

final class McpBundleTest extends TestCase
{
    public function testBundlePathIsRepositoryRoot(): void
    {
        $this->assertSame(\dirname(__DIR__), (new McpBundle())->getPath());
    }

    public function testExtensionAliasIsContaoMcp(): void
    {
        $this->assertSame('contao_mcp', (new McpBundle())->getContainerExtension()?->getAlias());
    }

    public function testVersionParameterIsSet(): void
    {
        $container = new ContainerBuilder(new ParameterBag([
            'kernel.environment' => 'test',
            'kernel.build_dir' => sys_get_temp_dir(),
        ]));
        $bundle = new McpBundle();
        $container->registerExtension($bundle->getContainerExtension());
        $container->loadFromExtension('contao_mcp');
        $bundle->getContainerExtension()->load([], $container);

        $this->assertIsString($container->getParameter('contao_mcp.version'));
    }
}
