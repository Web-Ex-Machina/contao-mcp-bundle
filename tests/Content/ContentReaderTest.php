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

use Contao\CoreBundle\Routing\ContentUrlGenerator;
use Contao\PageModel;
use Contao\TestCase\ContaoTestCase;
use Doctrine\DBAL\Connection;
use WebExMachina\McpBundle\Content\ContentReader;

final class ContentReaderTest extends ContaoTestCase
{
    /**
     * A page inserted in this request is in the model registry without the alias set
     * after its insert: the URL must use the stored row.
     */
    public function testPageUrlReloadsThePage(): void
    {
        $page = $this->createMock(PageModel::class);
        $page
            ->expects($this->once())
            ->method('refresh')
        ;

        $urlGenerator = $this->createStub(ContentUrlGenerator::class);
        $urlGenerator
            ->method('generate')
            ->willReturn('https://example.com/faq')
        ;

        $framework = $this->createContaoFrameworkStub([PageModel::class => $this->createConfiguredAdapterStub(['findById' => $page])]);
        $reader = new ContentReader($this->createStub(Connection::class), $framework, $urlGenerator, []);

        $this->assertSame('https://example.com/faq', $reader->pageUrl(20));
    }
}
