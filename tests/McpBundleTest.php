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
use Symfony\Bundle\FrameworkBundle\DependencyInjection\FrameworkExtension;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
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

    public function testPrependsRateLimiters(): void
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test',
            'kernel.build_dir' => sys_get_temp_dir()]));
        $container->registerExtension(new FrameworkExtension());
        $bundle = new McpBundle();
        $container->registerExtension($bundle->getContainerExtension());
        $extension = $bundle->getContainerExtension();
        $this->assertInstanceOf(PrependExtensionInterface::class, $extension);
        $extension->prepend($container);

        $limiters = $container->getExtensionConfig('framework')[0]['rate_limiter'];

        $this->assertSame(['policy' => 'sliding_window',
            'limit' => 120,
            'interval' => '1 minute'], $limiters['contao_mcp_ip']);
        $this->assertSame(['policy' => 'sliding_window',
            'limit' => 60,
            'interval' => '1 minute'], $limiters['contao_mcp_token']);
    }

    public function testDefaultFieldWhitelist(): void
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test',
            'kernel.build_dir' => sys_get_temp_dir()]));
        (new McpBundle())->getContainerExtension()?->load([], $container);

        $this->assertSame(
            [
                'page' => ['pageTitle', 'description'],
                'article' => ['title', 'teaser'],
                'content' => ['headline', 'text', 'alt', 'imageTitle', 'caption'],
                'file' => ['title', 'alt', 'caption'],
            ],
            $container->getParameter('contao_mcp.fields'),
        );
    }

    public function testFieldWhitelistCanBeExtended(): void
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test',
            'kernel.build_dir' => sys_get_temp_dir()]));
        (new McpBundle())->getContainerExtension()?->load([['fields' => ['page' => ['pageTitle', 'description', 'alias']]]], $container);

        $this->assertSame(['pageTitle', 'description', 'alias'], $container->getParameter('contao_mcp.fields')['page']);
        $this->assertSame(['title', 'teaser'], $container->getParameter('contao_mcp.fields')['article']);
    }

    public function testCreateFieldsDefaultsAndReplacePerType(): void
    {
        $container = new ContainerBuilder(new ParameterBag(['kernel.environment' => 'test',
            'kernel.build_dir' => sys_get_temp_dir()]));
        (new McpBundle())->getContainerExtension()?->load([['create_fields' => ['page' => ['title']]]], $container);

        $this->assertSame(
            [
                'page' => ['title'],
                'article' => ['title', 'teaser', 'inColumn'],
                'content' => ['headline', 'headlineUnit', 'text'],
            ],
            $container->getParameter('contao_mcp.create_fields'),
        );
    }
}
