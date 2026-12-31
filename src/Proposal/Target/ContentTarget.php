<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Proposal\Target;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Input;
use Contao\InputEncodingMode;
use Contao\StringUtil;

class ContentTarget extends AbstractTarget
{
    /**
     * Fields that only apply when the element overwrites the file meta data.
     */
    private const array META_FIELDS = ['alt', 'imageTitle', 'caption'];

    public function getType(): string
    {
        return 'content';
    }

    public function getTable(): string
    {
        return 'tl_content';
    }

    public function canEdit(string $id, string $field, string|null $value = null): bool
    {
        if (\in_array($field, self::META_FIELDS, true) && ! ($this->row($id)['overwriteMeta'] ?? false)) {
            return false;
        }

        return parent::canEdit($id, $field, $value);
    }

    public function normalize(string $id, string $field, string $value): string
    {
        return match ($field) {
            'text' => self::cleanHtml($this->framework, $value),
            'headline' => serialize([
                'unit' => (string) (StringUtil::deserialize($this->row($id)['headline'] ?? null, true)['unit'] ?? 'h2'),
                'value' => $this->plain($value, 'headline'),
            ]),
            default => $this->plain($value, $field),
        };
    }

    /**
     * Keeps only the tags and attributes allowed in the back office settings (other
     * tags are escaped).
     */
    public static function cleanHtml(ContaoFramework $framework, string $html): string
    {
        // Contao escapes forbidden tags; drop executable blocks with their content instead
        $html = (string) preg_replace('#<(script|style|iframe|object|embed)\b[^>]*>.*?</\1\s*>#is', '', $html);

        // Same as a rich text field saved in the back office (allowed tags of the
        // settings, newlines normalized)
        return trim((string) $framework->getAdapter(Input::class)->encodeInput($html, InputEncodingMode::sanitizeHtml, false));
    }

    public function getRootPageId(string $id): int|null
    {
        $content = $this->row($id);

        // Walk up nested elements to the article; elements of news, events… belong to
        // no site
        while ($content && $content['ptable'] === 'tl_content') {
            $content = $this->reader->content((int) $content['pid']);
        }

        if (! $content || $content['ptable'] !== 'tl_article') {
            return null;
        }

        $article = $this->reader->article((int) $content['pid']);

        return $article ? $this->rootOfPage((int) $article['pid']) : null;
    }

    protected function row(string $id): array|null
    {
        return $this->reader->content((int) $id);
    }
}
