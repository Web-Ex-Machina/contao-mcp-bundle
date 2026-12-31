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
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class McpBundle extends AbstractBundle
{
    /**
     * Fields the AI may propose changes for, per target type. Extend with
     * contao_mcp.fields.
     */
    public const DEFAULT_FIELDS = [
        'page' => ['pageTitle', 'description'],
        'article' => ['title', 'teaser'],
        'content' => ['headline', 'text', 'alt', 'imageTitle', 'caption'],
        'file' => ['title', 'alt', 'caption'],
    ];

    /**
     * Fields the AI may set on a proposed new record, per target type. Extend
     * with contao_mcp.create_fields.
     */
    public const DEFAULT_CREATE_FIELDS = [
        'page' => ['title', 'alias', 'pageTitle', 'description'],
        'article' => ['title', 'teaser', 'inColumn'],
        'content' => ['headline', 'headlineUnit', 'text'],
    ];

    protected string $extensionAlias = 'contao_mcp';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
            ->arrayNode('fields')
            ->info('Fields the AI may propose changes for, per target type. A type given here replaces its default list.')
            ->useAttributeAsKey('type')
            ->arrayPrototype()->scalarPrototype()->end()->end()
            ->end()
            ->arrayNode('create_fields')
            ->info('Fields the AI may set on a proposed new record, per target type. A type given here replaces its default list.')
            ->useAttributeAsKey('type')
            ->arrayPrototype()->scalarPrototype()->end()->end()
            ->end()
            ->end()
        ;
    }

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
        $containerConfigurator->parameters()->set('contao_mcp.fields', array_replace(self::DEFAULT_FIELDS, $config['fields'] ?? []));
        $containerConfigurator->parameters()->set('contao_mcp.create_fields', array_replace(self::DEFAULT_CREATE_FIELDS, $config['create_fields'] ?? []));
        $containerConfigurator->parameters()->set('contao_mcp.version', InstalledVersions::getPrettyVersion('webexmachina/contao-mcp-bundle') ?? 'dev');
    }
}
