<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Fixtures;

use Mcp\Server\Builder;
use Mcp\Server\Transport\StdioTransport;

/**
 * Runs JSON-RPC messages through a real server over in-memory stdio streams.
 */
trait McpRequests
{
    /**
     * @param list<array<string, mixed>> $messages Sent after initialize
     *
     * @return array<int|string, array<string, mixed>> Responses keyed by request id
     */
    private function rpc(Builder $builder, array $messages): array
    {
        $input = fopen('php://memory', 'r+');
        $outputFile = (string) tempnam(sys_get_temp_dir(), 'mcp');
        $output = fopen($outputFile, 'w');

        $all = [
            ['jsonrpc' => '2.0',
                'id' => 'init',
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2025-11-25',
                    'capabilities' => new \stdClass(),
                    'clientInfo' => ['name' => 'test',
                        'version' => '1.0'],
                ]],
            ['jsonrpc' => '2.0',
                'method' => 'notifications/initialized'],
            ...$messages,
        ];

        foreach ($all as $message) {
            fwrite($input, json_encode($message, JSON_THROW_ON_ERROR) . "\n");
        }

        rewind($input);
        $builder->build()->run(new StdioTransport($input, $output));
        $contents = trim((string) file_get_contents($outputFile));
        unlink($outputFile);

        $responses = [];

        foreach ($contents === '' ? [] : explode("\n", $contents) as $line) {
            $data = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

            if (isset($data['id'])) {
                $responses[$data['id']] = $data;
            }
        }

        return $responses;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $tool, array $arguments = [], int $id = 1): array
    {
        return ['jsonrpc' => '2.0',
            'id' => $id,
            'method' => 'tools/call',
            'params' => ['name' => $tool,
                'arguments' => (object) $arguments]];
    }
}
