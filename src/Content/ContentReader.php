<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Content;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\PageModel;
use Contao\StringUtil;
use Contao\Validator;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Raw rows for the read tools. No permission checks here: the tools do them.
 */
class ContentReader
{
    /**
     * @param list<string> $imageExtensions
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly ContentUrlGenerator $urlGenerator,
        #[Autowire(param: 'contao.image.valid_extensions')]
        private readonly array $imageExtensions,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function rootPages(): array
    {
        return $this->connection->fetchAllAssociative("SELECT * FROM tl_page WHERE type = 'root' ORDER BY sorting");
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function childPages(int $pid): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM tl_page WHERE pid = ? ORDER BY sorting', [$pid]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function page(int $id): array|null
    {
        return $this->connection->fetchAssociative('SELECT * FROM tl_page WHERE id = ?', [$id]) ?: null;
    }

    public function pageUrl(int $id): string|null
    {
        $page = $this->framework->getAdapter(PageModel::class)->findById($id);

        if (! $page instanceof PageModel) {
            return null;
        }

        // A page inserted in this request sits in the model registry without the alias
        // set after its insert
        $page->refresh();

        try {
            return $this->urlGenerator->generate($page, [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            // Root pages, folders and forward pages without target have no URL of their own
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function articlesOfPage(int $pid): array
    {
        return $this->connection->fetchAllAssociative('SELECT * FROM tl_article WHERE pid = ? ORDER BY sorting', [$pid]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function article(int $id): array|null
    {
        return $this->connection->fetchAssociative('SELECT * FROM tl_article WHERE id = ?', [$id]) ?: null;
    }

    /**
     * Content elements of an article, nested elements included (they follow their parent).
     *
     * @return list<array<string, mixed>>
     */
    public function contentsOfArticle(int $pid): array
    {
        return $this->contents('tl_article', [$pid]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function content(int $id): array|null
    {
        return $this->connection->fetchAssociative('SELECT * FROM tl_content WHERE id = ?', [$id]) ?: null;
    }

    /**
     * Files (not folders) under a path, at any depth.
     *
     * @return list<array<string, mixed>>
     */
    public function files(string $path, bool $imagesOnly): array
    {
        $query = "SELECT id, uuid, path, extension, meta FROM tl_files WHERE type = 'file' AND (path LIKE ? OR path = ?)";
        $params = [rtrim($path, '/') . '/%', $path];
        $types = [];

        if ($imagesOnly) {
            $query .= ' AND extension IN (?)';
            $params[] = $this->imageExtensions;
            $types = [2 => ArrayParameterType::STRING];
        }

        return array_map($this->withUuidString(...), $this->connection->fetchAllAssociative($query . ' ORDER BY path', $params, $types));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function file(string $uuid): array|null
    {
        if (! $this->framework->getAdapter(Validator::class)->isUuid($uuid)) {
            return null;
        }

        $row = $this->connection->fetchAssociative('SELECT id, uuid, path, extension, meta FROM tl_files WHERE uuid = ?', [StringUtil::uuidToBin($uuid)]);

        return $row ? $this->withUuidString($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function withUuidString(array $row): array
    {
        $row['uuid'] = StringUtil::binToUuid((string) $row['uuid']);

        return $row;
    }

    /**
     * @param list<int> $pids
     *
     * @return list<array<string, mixed>>
     */
    private function contents(string $ptable, array $pids): array
    {
        $rows = [];

        foreach ($pids as $pid) {
            foreach ($this->connection->fetchAllAssociative('SELECT * FROM tl_content WHERE ptable = ? AND pid = ? ORDER BY sorting', [$ptable, $pid]) as $row) {
                $rows[] = $row;
                array_push($rows, ...$this->contents('tl_content', [(int) $row['id']]));
            }
        }

        return $rows;
    }
}
