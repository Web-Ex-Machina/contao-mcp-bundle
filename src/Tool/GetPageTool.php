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

class GetPageTool extends AbstractReadTool
{
    public function getName(): string
    {
        return 'get_page';
    }

    public function getDescription(): string
    {
        return 'Returns one page: name ("title"), SEO title ("pageTitle"), SEO description, alias, language, robots, public URL and its articles.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => [
                    'type' => 'integer',
                    'description' => 'Page ID',
                ],
            ],
            'required' => ['id'],
        ];
    }

    public function execute(array $arguments): array
    {
        $page = $this->readablePage($this->intArgument($arguments, 'id'));
        $articles = [];

        foreach ($this->reader->articlesOfPage((int) $page['id']) as $article) {
            if (! $this->permissions->canRead('tl_article', $article)) {
                continue;
            }

            $articles[] = [
                'id' => (int) $article['id'],
                'title' => (string) $article['title'],
                'inColumn' => (string) $article['inColumn'],
                'published' => (bool) $article['published'],
            ];
        }

        return [
            'id' => (int) $page['id'],
            'title' => (string) $page['title'],
            'pageTitle' => (string) $page['pageTitle'],
            'description' => (string) $page['description'],
            'alias' => (string) $page['alias'],
            'language' => (string) $page['language'],
            'robots' => (string) $page['robots'],
            'published' => (bool) $page['published'],
            'url' => $this->reader->pageUrl((int) $page['id']),
            'articles' => $articles,
        ];
    }
}
