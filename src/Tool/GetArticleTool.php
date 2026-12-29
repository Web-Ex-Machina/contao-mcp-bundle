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

use Contao\StringUtil;
use WebExMachina\McpBundle\Content\PlainText;

class GetArticleTool extends AbstractReadTool
{
    public function getName(): string
    {
        return 'get_article';
    }

    public function getDescription(): string
    {
        return 'Returns one article and its content elements. Text is given as HTML and as plain text. alt/imageTitle/caption only apply when overwriteMeta is true; otherwise the file meta is used.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => [
                    'type' => 'integer',
                    'description' => 'Article ID',
                ],
            ],
            'required' => ['id'],
        ];
    }

    public function execute(array $arguments): array
    {
        $article = $this->readableArticle($this->intArgument($arguments, 'id'));
        $contents = [];

        foreach ($this->reader->contentsOfArticle((int) $article['id']) as $content) {
            $headline = StringUtil::deserialize($content['headline'] ?? null, true);

            $contents[] = [
                'id' => (int) $content['id'],
                'pid' => (int) $content['pid'],
                'ptable' => (string) $content['ptable'],
                'type' => (string) $content['type'],
                'headline' => ['unit' => (string) ($headline['unit'] ?? 'h2'),
                    'value' => (string) ($headline['value'] ?? '')],
                'html' => (string) $content['text'],
                'plain' => PlainText::fromHtml($content['text'] ?? null),
                'singleSRC' => null === ($content['singleSRC'] ?? null) ? null : StringUtil::binToUuid((string) $content['singleSRC']),
                'overwriteMeta' => (bool) $content['overwriteMeta'],
                'alt' => (string) $content['alt'],
                'imageTitle' => (string) $content['imageTitle'],
                'caption' => (string) $content['caption'],
                'published' => ! $content['invisible'],
            ];
        }

        return [
            'id' => (int) $article['id'],
            'pid' => (int) $article['pid'],
            'title' => (string) $article['title'],
            'teaser' => (string) $article['teaser'],
            'published' => (bool) $article['published'],
            'contents' => $contents,
        ];
    }
}
