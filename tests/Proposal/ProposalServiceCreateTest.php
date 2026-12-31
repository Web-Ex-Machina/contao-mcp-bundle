<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Proposal;

use Contao\TestCase\ContaoTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\Stub;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Tool\ToolException;

final class ProposalServiceCreateTest extends ContaoTestCase
{
    use ProposalTestTrait;

    /**
     * @var list<McpProposalModel>
     */
    private array $saved = [];

    private McpProposalModel|null $pending = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->saved = [];
        $this->pending = null;
    }

    public function testStoresPendingProposalWithOldAndNewValue(): void
    {
        $proposal = $this->service()->propose($this->token(), 'page', '10', 'pageTitle', null, 'New title', 'Too short');

        $this->assertSame('tl_page', $proposal->target_table);
        $this->assertSame('10', $proposal->target_id);
        $this->assertSame('pageTitle', $proposal->field);
        $this->assertSame('', $proposal->language);
        $this->assertSame('Old title', $proposal->old_value);
        $this->assertSame('New title', $proposal->new_value);
        $this->assertSame('Too short', $proposal->reason);
        $this->assertSame(ProposalStatus::Pending->value, $proposal->status);
        $this->assertSame(3, $proposal->user);
        $this->assertSame(7, $proposal->token);
        $this->assertCount(1, $this->saved);
    }

    public function testStoresCanonicalId(): void
    {
        $proposal = $this->service()->propose($this->token(), 'page', '010', 'pageTitle', null, 'New title', null);

        $this->assertSame('10', $proposal->target_id);
    }

    public function testRejectsFieldOutsideWhitelist(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Field "title" cannot be changed on a page. Allowed: pageTitle, description.');

        $this->service()->propose($this->token(), 'page', '10', 'title', null, 'Renamed', null);
    }

    public function testRejectsUnknownTarget(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Unknown target "news".');

        $this->service()->propose($this->token(), 'news', '1', 'headline', null, 'x', null);
    }

    public function testRejectsMissingRecord(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Page not found or not accessible.');

        $this->service()->propose($this->token(), 'page', '999', 'pageTitle', null, 'x', null);
    }

    public function testRejectsWithoutEditRight(): void
    {
        $this->readOnly = ['tl_page::10::pageTitle'];

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('You may not change "pageTitle" of page 10.');

        $this->service()->propose($this->token(), 'page', '10', 'pageTitle', null, 'x', null);
    }

    public function testRejectsUnchangedValue(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('The proposed value is the current value.');

        $this->service()->propose($this->token(), 'page', '10', 'pageTitle', null, 'Old title', null);
    }

    public function testReplacesOwnPendingOnly(): void
    {
        $this->pending = $this->createClassWithPropertiesStub(McpProposalModel::class, ['id' => 50,
            'user' => 3,
            'new_value' => 'First try']);

        $proposal = $this->service()->propose($this->token(), 'page', '10', 'pageTitle', null, 'Second try', null);

        $this->assertSame($this->pending, $proposal);
        $this->assertSame('Second try', $proposal->new_value);
    }

    public function testLookupForPendingIsScopedToSameUser(): void
    {
        $columns = null;
        $this->service(
            static function (array $c, array $v) use (&$columns, &$values): null {
                $columns = $c;
                $values = $v;

                return null;
            }
        )->propose($this->token(), 'page', '10', 'pageTitle', null, 'New', null);

        $this->assertContains('user=?', $columns);
        $this->assertContains('action=?', $columns);
        $this->assertSame([3, 'update', 'page', '10', 'pageTitle', '', 'pending'], $values);
    }

    public function testTextIsSanitized(): void
    {
        $proposal = $this->service()->propose($this->token(), 'content', '1000', 'text', null, '<p onclick="x()">Hello <strong>you</strong></p><script>alert(1)</script>', null);

        $this->assertSame('<p>Hello <strong>you</strong></p>', $proposal->new_value);
    }

    public function testHeadlineKeepsUnit(): void
    {
        $proposal = $this->service()->propose($this->token(), 'content', '1000', 'headline', null, 'Hello', null);

        $this->assertSame(['unit' => 'h3',
            'value' => 'Hello'], unserialize($proposal->new_value));
    }

    public function testPlainFieldsLoseTags(): void
    {
        $proposal = $this->service()->propose($this->token(), 'page', '10', 'description', null, '<b>Best</b> bakery', null);

        $this->assertSame('Best bakery', $proposal->new_value);
    }

    public function testPlainFieldsAreEncodedLikeTheBackOffice(): void
    {
        $alt = $this->service()->propose($this->token(), 'page', '10', 'description', null, 'x" onerror="alert(1)', null);
        $this->assertSame('x&#34; onerror&#61;&#34;alert&#40;1&#41;', $alt->new_value);

        $tag = $this->service()->propose($this->token(), 'page', '10', 'description', null, '&lt;img src=x onerror=alert(1)&gt; Tom & Jerry', null);
        $this->assertStringNotContainsString('<', $tag->new_value);
        $this->assertStringContainsString('Tom & Jerry', $tag->new_value);
    }

    public function testDecodeEntitiesFieldsOnlyEncodeLessThan(): void
    {
        $GLOBALS['TL_DCA']['tl_page']['fields']['pageTitle']['eval']['decodeEntities'] = true;

        try {
            $proposal = $this->service()->propose($this->token(), 'page', '10', 'pageTitle', null, 'Tom "Cat" & 1 &lt; 2', null);
        } finally {
            unset($GLOBALS['TL_DCA']);
        }

        $this->assertSame('Tom "Cat" & 1 &#60; 2', $proposal->new_value);
    }

    public function testHeadlineValueIsEncoded(): void
    {
        $proposal = $this->service()->propose($this->token(), 'content', '1000', 'headline', null, 'Say "hi"', null);

        $this->assertSame(['unit' => 'h3',
            'value' => 'Say &#34;hi&#34;'], unserialize($proposal->new_value));
    }

    public function testTextNewlinesAreNormalized(): void
    {
        $proposal = $this->service()->propose($this->token(), 'content', '1000', 'text', null, "<p>a</p>\r\n<p>b</p>", null);

        $this->assertSame("<p>a</p>\n<p>b</p>", $proposal->new_value);
    }

    public function testContentMetaNeedsOverwriteMeta(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('You may not change "alt" of content 1000.');

        $this->service()->propose($this->token(), 'content', '1000', 'alt', null, 'A cat', null);
    }

    public function testFileRequiresLanguage(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('A language is required for file meta data.');

        $this->service()->propose($this->token(), 'file', '6e1c0d7a-0000-11ef-8000-000000000001', 'alt', null, 'A cat', null);
    }

    public function testFileMetaPerLanguage(): void
    {
        $proposal = $this->service()->propose($this->token(), 'file', '6e1c0d7a-0000-11ef-8000-000000000001', 'alt', 'fr', 'Un chat', null);

        $this->assertSame('Texte', $proposal->old_value);
        $this->assertSame('fr', $proposal->language);
        $this->assertSame('tl_files', $proposal->target_table);
    }

    public function testMissingLanguageMeta(): void
    {
        $proposal = $this->service()->propose($this->token(), 'file', '6e1c0d7a-0000-11ef-8000-000000000001', 'alt', 'en', 'A cat', null);

        $this->assertSame('', $proposal->old_value);
        $this->assertSame('A cat', $proposal->new_value);
    }

    public function testFieldProposalDoesNotReplacePendingCreation(): void
    {
        $creation = $this->createClassWithPropertiesStub(McpProposalModel::class, ['id' => 30,
            'user' => 3,
            'action' => 'create',
            'target_type' => 'page',
            'target_id' => '10',
            'field' => '',
            'language' => '',
            'new_value' => '{"fields":{"title":"A"},"after":null}',
            'status' => ProposalStatus::Pending->value]);

        $service = $this->service(
            static fn (array $columns, array $values): McpProposalModel|null => \in_array('action=?', $columns, true) && \in_array('update', $values, true) ? null : $creation,
        );
        $proposal = $service->propose($this->token(), 'page', '10', 'pageTitle', null, 'New title', null);

        $this->assertNotSame($creation, $proposal);
        $this->assertSame('update', $proposal->action);
        $this->assertSame('create', $creation->action);
        $this->assertSame('{"fields":{"title":"A"},"after":null}', $creation->new_value);
    }

    private function service(\Closure|null $findOneBy = null): ProposalService
    {
        $adapter = $this->createAdapterStub(['findOneBy']);
        $adapter
            ->method('findOneBy')
            ->willReturnCallback($findOneBy ?? fn (): McpProposalModel|null => $this->pending)
        ;

        $new = $this->createClassWithPropertiesStub(McpProposalModel::class);
        $new
            ->method('save')
            ->willReturnCallback(
                function () use ($new): Stub {
                    $this->saved[] = $new;

                    return $new;
                }
            )
        ;

        $framework = $this->createContaoFrameworkStub([McpProposalModel::class => $adapter], [McpProposalModel::class => $new]);

        return new ProposalService(array_values($this->targets()), $framework, new CreationService([], $framework, $this->createStub(Connection::class)));
    }

    private function token(): McpTokenModel
    {
        return $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 7,
            'pid' => 3]);
    }
}
