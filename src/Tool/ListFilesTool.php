<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tool;

class ListFilesTool extends AbstractReadTool
{
    public function getName(): string
    {
        return 'list_files';
    }

    public function getDescription(): string
    {
        return 'Lists files under a folder (all depths), with their meta data (title, alt, caption) per language. Use missingAlt to find images without alternative text.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'path' => [
                    'type' => 'string',
                    'description' => 'Folder, e.g. "files/images" (default: "files")',
                ],
                'imagesOnly' => [
                    'type' => 'boolean',
                ],
                'missingAlt' => [
                    'type' => 'string',
                    'description' => 'Language code: only files with no alt text in that language',
                ],
            ],
        ];
    }

    public function execute(array $arguments): array
    {
        $path = trim((string) ($arguments['path'] ?? 'files'), '/');

        if (! $this->permissions->canAccessPath($path)) {
            throw new ToolException(\sprintf('Folder "%s" not found or not accessible.', $path));
        }

        $missingAlt = isset($arguments['missingAlt']) ? (string) $arguments['missingAlt'] : null;
        $files = [];

        foreach ($this->reader->files($path, (bool) ($arguments['imagesOnly'] ?? false) || $missingAlt !== null) as $file) {
            if (! $this->permissions->canAccessPath((string) $file['path'])) {
                continue;
            }

            $meta = $this->fileMeta($file['meta']);

            if ($missingAlt !== null) {
                if ('' !== ($meta[$missingAlt]['alt'] ?? '')) {
                    continue;
                }

                $meta[$missingAlt] ??= ['title' => '',
                    'alt' => '',
                    'caption' => ''];
            }

            $files[] = [
                'uuid' => (string) $file['uuid'],
                'path' => (string) $file['path'],
                'extension' => (string) $file['extension'],
                'meta' => $meta,
            ];
        }

        return ['files' => $files];
    }
}
