<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Mcp;

use Doctrine\DBAL\Connection;

/**
 * Host names the HTTP endpoint answers to (DNS rebinding protection).
 */
class AllowedHosts
{
    private const array LOCAL = ['localhost', '127.0.0.1', '[::1]'];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return list<string>
     */
    public function list(string $requestHost): array
    {
        $dns = $this->connection->fetchFirstColumn("SELECT DISTINCT dns FROM tl_page WHERE type = 'root' AND dns != ''");
        $hosts = array_map(static fn (mixed $host): string => strtolower((string) $host), $dns);

        // Without a domain on any root page, the site answers on any host: accept the
        // current one
        if ($hosts === []) {
            $hosts[] = strtolower($requestHost);
        }

        return array_values(array_unique([...$hosts, ...self::LOCAL]));
    }
}
