<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Mcp;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use WebExMachina\McpBundle\Mcp\AllowedHosts;

final class AllowedHostsTest extends TestCase
{
    public function testListsRootDnsAndLocalhost(): void
    {
        $hosts = (new AllowedHosts($this->connection(['www.example.com', 'Shop.Example.com'])))->list('evil.example');

        $this->assertSame(['www.example.com', 'shop.example.com', 'localhost', '127.0.0.1', '[::1]'], $hosts);
    }

    public function testFallsBackToRequestHostWithoutDns(): void
    {
        $this->assertContains('site.test', (new AllowedHosts($this->connection([])))->list('site.test'));
    }

    /**
     * @param list<string> $dns
     */
    private function connection(array $dns): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection
            ->method('fetchFirstColumn')
            ->willReturn($dns)
        ;

        return $connection;
    }
}
