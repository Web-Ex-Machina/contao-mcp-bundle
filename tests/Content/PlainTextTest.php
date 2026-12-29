<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Content;

use PHPUnit\Framework\TestCase;
use WebExMachina\McpBundle\Content\PlainText;

final class PlainTextTest extends TestCase
{
    public function testStripsTagsAndEntities(): void
    {
        $this->assertSame('Hello & welcome to Contao', PlainText::fromHtml("<p>Hello &amp; <strong>welcome</strong></p>\n\n<p>to   Contao</p>"));
    }

    public function testNullAndEmptyGiveEmptyString(): void
    {
        $this->assertSame('', PlainText::fromHtml(null));
        $this->assertSame('', PlainText::fromHtml(''));
    }
}
