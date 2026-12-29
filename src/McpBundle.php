<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle;

use Composer\InstalledVersions;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class McpBundle extends AbstractBundle
{
    protected string $extensionAlias = 'contao_mcp';

    public function prependExtension(ContainerConfigurator $containerConfigurator, ContainerBuilder $containerBuilder): void
    {
        // Limits of the HTTP endpoint, per client IP and per token
        $containerBuilder->prependExtensionConfig('framework', [
            'rate_limiter' => [
                'contao_mcp_ip' => [
                    'policy' => 'sliding_window',
                    'limit' => 120,
                    'interval' => '1 minute',
                ],
                'contao_mcp_token' => [
                    'policy' => 'sliding_window',
                    'limit' => 60,
                    'interval' => '1 minute',
                ],
            ],
        ]);
    }

    /**
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $containerConfigurator, ContainerBuilder $containerBuilder): void
    {
        $containerConfigurator->import('../config/services.yaml');
        $containerConfigurator->parameters()->set('contao_mcp.version', InstalledVersions::getPrettyVersion('webexmachina/contao-mcp-bundle') ?? 'dev');
    }
}
