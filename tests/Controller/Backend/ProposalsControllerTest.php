<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Controller\Backend;

use Contao\BackendUser;
use Contao\CoreBundle\Exception\InvalidRequestTokenException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Message;
use Contao\System;
use Contao\TestCase\ContaoTestCase;
use Contao\UserModel;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Controller\Backend\ProposalsController;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Proposal\Creation\CreationTargetInterface;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Proposal\ProposalTargetInterface;

final class ProposalsControllerTest extends ContaoTestCase
{
    use BackendControllerTestTrait;

    /**
     * @var array<string, mixed>
     */
    private array $rendered = [];

    protected function setUp(): void
    {
        parent::setUp();

        include __DIR__ . '/../../../contao/languages/en/mcp.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_LANG']);

        parent::tearDown();
    }

    public function testProposalsDeniedWithoutReview(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->controller($this->createStub(ProposalService::class), $this->user(mcp: ['use']))($this->get());
    }

    public function testConflictShowsLiveValue(): void
    {
        $proposal = $this->createClassWithPropertiesStub(McpProposalModel::class, [
            'id' => 1,
            'user' => 3,
            'target_type' => 'page',
            'target_table' => 'tl_page',
            'target_id' => '10',
            'field' => 'pageTitle',
            'language' => '',
            'old_value' => 'Old',
            'new_value' => 'New',
            'reason' => '',
            'status' => 'conflict',
            'tstamp' => 1767000000,
        ]);

        $target = $this->createStub(ProposalTargetInterface::class);
        $target
            ->method('readValue')
            ->willReturn('Changed by a human')
        ;

        $service = $this->createStub(ProposalService::class);
        $service
            ->method('findReviewable')
            ->willReturn([$proposal])
        ;

        $service
            ->method('getTarget')
            ->willReturn($target)
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->get());

        $this->assertSame('Changed by a human', $this->rendered['proposals'][0]['live']);
    }

    public function testPlainValuesAreShownDecoded(): void
    {
        $proposal = $this->createClassWithPropertiesStub(McpProposalModel::class, [
            'id' => 1,
            'user' => 3,
            'target_type' => 'page',
            'target_table' => 'tl_page',
            'target_id' => '10',
            'field' => 'pageTitle',
            'language' => '',
            'old_value' => 'Old',
            'new_value' => 'Say &#34;hi&#34; &#60;3',
            'reason' => '',
            'status' => 'pending',
            'tstamp' => 1767000000,
        ]);

        $service = $this->createStub(ProposalService::class);
        $service
            ->method('findReviewable')
            ->willReturn([$proposal])
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->get());

        $this->assertSame('Say "hi" <3', $this->rendered['proposals'][0]['new']);
    }

    public function testListsReviewableProposals(): void
    {
        $proposal = $this->proposal(1);
        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->once())
            ->method('findReviewable')
            ->with(['status' => 'pending'])
            ->willReturn([$proposal])
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->get());

        $this->assertSame(1, $this->rendered['proposals'][0]['id']);
        $this->assertSame('New', $this->rendered['proposals'][0]['new']);
    }

    public function testApproveRequiresCsrf(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->never())
            ->method('approve')
        ;

        $this->expectException(InvalidRequestTokenException::class);

        $this->controller($service, $this->user(admin: true))($this->post(['action' => 'approve',
            'id' => 1], 'bad'));
    }

    public function testApproveWithEditedValue(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$this->proposal(1)])
        ;

        $service
            ->expects($this->once())
            ->method('approve')
            ->with($this->anything(), $this->isInstanceOf(BackendUser::class), 'Edited', false)
            ->willReturn(ProposalStatus::Approved)
        ;

        $response = $this->controller($service, $this->user(mcp: ['review']))($this->post(['action' => 'approve',
            'id' => 1,
            'value' => ['1' => 'Edited']]));

        $this->assertSame(Response::HTTP_SEE_OTHER, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testBulkApprove(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$this->proposal(1), $this->proposal(2), $this->proposal(3)])
        ;

        $service
            ->expects($this->exactly(2))
            ->method('approve')
            ->willReturn(ProposalStatus::Approved)
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->post(['bulk_action' => 'approve',
            'ids' => ['1', '3']]));
    }

    public function testRowButtonCarriesActionAndId(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$this->proposal(1), $this->proposal(2)])
        ;
        $service
            ->expects($this->once())
            ->method('approve')
            ->willReturnCallback(
                function (McpProposalModel $p): ProposalStatus {
                    $this->assertSame(2, $p->id);

                    return ProposalStatus::Approved;
                }
            )
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->post(['row_action' => 'force|2']));
    }

    public function testCannotActOnProposalOutsideReviewableList(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$this->proposal(1)])
        ;

        $service
            ->expects($this->never())
            ->method('reject')
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->post(['action' => 'reject',
            'id' => 99]));
    }

    public function testCreationRowsShowFieldsUnderTheirParent(): void
    {
        $page = $this->creation(1, 'page', '10', fields: ['title' => 'Say &#34;hi&#34;',
            'pageTitle' => 'About']);
        $article = $this->creation(2, 'article', '', 1);
        $text = $this->creation(3, 'content', '', 2, ['text' => '<p>Hello</p>']);

        $service = $this->createStub(ProposalService::class);
        $service
            ->method('findReviewable')
            ->willReturn([$text, $this->proposal(9), $article, $page])
        ;

        $reader = $this->createStub(ContentReader::class);
        $reader
            ->method('page')
            ->willReturnCallback(static fn (int $id): array|null => $id === 10 ? ['id' => 10,
                'title' => 'Home'] : null)
        ;

        $this->controller($service, $this->user(mcp: ['review']), $this->creations([1 => [$article],
            2 => [$text]]), $reader)($this->get());

        $rows = $this->rendered['proposals'];

        $this->assertSame([9, 1, 2, 3], array_column($rows, 'id'));
        $this->assertSame([0, 0, 1, 2], array_column($rows, 'depth'));
        $this->assertSame(['update', 'create', 'create', 'create'], array_column($rows, 'action'));
        $this->assertSame(['title' => 'Say "hi"',
            'pageTitle' => 'About'], $rows[1]['fields']);
        $this->assertSame(['text' => '<p>Hello</p>'], $rows[3]['fields']);
        $this->assertSame(['Home', 'proposal #1', 'proposal #2'], [$rows[1]['parentLabel'], $rows[2]['parentLabel'], $rows[3]['parentLabel']]);
        $this->assertSame([true, true, false, false], array_column($rows, 'canApprove'));

        $html = $this->html();

        $this->assertStringContainsString('name="fields[1][title]"', $html);
        $this->assertStringContainsString('name="fields[3][text]"', $html);
        $this->assertStringContainsString('New page', $html);
        $this->assertStringContainsString('under Home', $html);
        $this->assertStringContainsString('under proposal #1', $html);
        $this->assertStringContainsString('value="approve_tree|1"', $html);
        $this->assertStringNotContainsString('value="approve|2"', $html);
        $this->assertStringContainsString('value="reject|2"', $html);
        $this->assertStringContainsString('Approve the parent first.', $html);
        $this->assertStringContainsString('name="value[9]"', $html);
        $this->assertStringContainsString('value="approve|9"', $html);
    }

    public function testApprovedCreationLinksToTheCreatedRecord(): void
    {
        $service = $this->createStub(ProposalService::class);
        $service
            ->method('findReviewable')
            ->willReturn([$this->creation(1, 'content', '5', status: 'approved', createdId: 42)])
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->get());

        $this->assertSame(42, $this->rendered['proposals'][0]['createdId']);

        // A parent record that no longer exists keeps its ID
        $this->assertSame('#5', $this->rendered['proposals'][0]['parentLabel']);

        $html = $this->html();

        $this->assertStringContainsString('do=article&amp;table=tl_content&amp;act=edit&amp;id=42', $html);
        $this->assertStringNotContainsString('<textarea', $html);
    }

    public function testCreatedMessageNamesTheTypeInTheBackOfficeLanguage(): void
    {
        $cases = [
            'en' => ['page' => 'Proposal 1 applied: new page 42.',
                'article' => 'Proposal 1 applied: new article 42.',
                'content' => 'Proposal 1 applied: new text 42.'],
            'fr' => ['page' => 'Proposition 1 appliquée : nouvelle page n°42.',
                'article' => 'Proposition 1 appliquée : nouvel article n°42.',
                'content' => 'Proposition 1 appliquée : nouveau texte n°42.'],
        ];

        foreach ($cases as $language => $messages) {
            include __DIR__ . '/../../../contao/languages/' . $language . '/mcp.php';

            foreach ($messages as $type => $expected) {
                $service = $this->createStub(ProposalService::class);
                $service
                    ->method('findReviewableByIds')
                    ->willReturn([$this->creation(1, $type, '10', createdId: 42)])
                ;

                $service
                    ->method('approve')
                    ->willReturn(ProposalStatus::Approved)
                ;

                $message = $this->messageMock();
                $message
                    ->expects($this->once())
                    ->method('addConfirmation')
                    ->with($expected)
                ;

                $this->controller($service, $this->user(mcp: ['review']), message: $message)($this->post(['row_action' => 'approve|1']));
            }
        }

        $this->assertSame('la proposition n°12', \sprintf($GLOBALS['TL_LANG']['MCP']['parent_proposal'], 12));
    }

    public function testApproveTreeApprovesChildren(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$this->creation(1, 'page', '10')])
        ;

        $service
            ->expects($this->once())
            ->method('approve')
            ->with($this->anything(), $this->isInstanceOf(BackendUser::class), null, false, true)
            ->willReturn(ProposalStatus::Approved)
        ;

        $message = $this->messageMock();
        $message
            ->expects($this->once())
            ->method('addConfirmation')
            ->with('Proposal 1 applied: new page 0.')
        ;

        $this->controller($service, $this->user(mcp: ['review']), message: $message)($this->post(['row_action' => 'approve_tree|1']));
    }

    public function testApproveTreePassesEachChildsEditedFields(): void
    {
        $page = $this->creation(1, 'page', '10', fields: ['title' => 'P']);
        $article = $this->creation(2, 'article', '', 1, ['title' => 'A']);
        $text = $this->creation(3, 'content', '', 2, ['text' => '<p>T</p>']);

        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$page])
        ;

        $service
            ->expects($this->once())
            ->method('approve')
            ->with($page, $this->isInstanceOf(BackendUser::class), null, false, true, [3 => ['text' => '<p>Edited</p>']])
            ->willReturn(ProposalStatus::Approved)
        ;

        $this->controller($service, $this->user(mcp: ['review']), $this->creations([1 => [$article],
            2 => [$text]]))($this->post(['row_action' => 'approve_tree|1',
                'fields' => ['1' => ['title' => 'P'],
                    '2' => ['title' => 'A'],
                    '3' => ['text' => '<p>Edited</p>']]]));
    }

    public function testEditedCreationFieldsArePassed(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$this->creation(1, 'page', '10', fields: ['title' => 'Say &#34;hi&#34;',
                'pageTitle' => 'About'])])
        ;

        $service
            ->expects($this->once())
            ->method('approve')
            ->with($this->anything(), $this->isInstanceOf(BackendUser::class), ['pageTitle' => 'About us'], false, false)
            ->willReturn(ProposalStatus::Approved)
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->post(['row_action' => 'approve|1',
            'fields' => ['1' => ['title' => 'Say "hi"',
                'pageTitle' => 'About us']]]));
    }

    public function testUnchangedCreationFieldsPassNull(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$this->creation(1, 'page', '10', fields: ['title' => 'Same'])])
        ;

        $service
            ->expects($this->once())
            ->method('approve')
            ->with($this->anything(), $this->isInstanceOf(BackendUser::class), null, false, false)
            ->willReturn(ProposalStatus::Approved)
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->post(['row_action' => 'approve|1',
            'fields' => ['1' => ['title' => 'Same']]]));
    }

    public function testBulkApproveOrdersParentsFirstAndSkipsOrphans(): void
    {
        // Child ticked, its parent (2) neither ticked nor approved: skipped
        $page = $this->creation(1, 'page', '10');
        $text = $this->creation(3, 'content', '', 2);

        $approved = [];
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$text, $page])
        ;
        $service
            ->expects($this->once())
            ->method('approve')
            ->willReturnCallback(
                static function (McpProposalModel $p) use (&$approved): ProposalStatus {
                    $approved[] = $p->id;

                    return ProposalStatus::Approved;
                }
            )
        ;

        $message = $this->messageMock();
        $message
            ->expects($this->once())
            ->method('addError')
            ->with('Proposal 3: Approve the parent first.')
        ;

        $this->controller($service, $this->user(mcp: ['review']), message: $message)($this->post(['bulk_action' => 'approve',
            'ids' => ['3', '1']]));

        $this->assertSame([1], $approved);

        // Child ticked before its parent: the parent goes first
        $article = $this->creation(2, 'article', '', 1);
        $approved = [];

        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$article, $page])
        ;
        $service
            ->expects($this->exactly(2))
            ->method('approve')
            ->willReturnCallback(
                static function (McpProposalModel $p) use (&$approved): ProposalStatus {
                    $approved[] = $p->id;

                    return ProposalStatus::Approved;
                }
            )
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->post(['bulk_action' => 'approve',
            'ids' => ['2', '1']]));

        $this->assertSame([1, 2], $approved);
    }

    public function testConflictOnCreationOffersNoApplyAnyway(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->method('findReviewableByIds')
            ->willReturn([$this->creation(1, 'page', '10')])
        ;

        $service
            ->method('approve')
            ->willReturn(ProposalStatus::Conflict)
        ;

        $service
            ->method('findReviewable')
            ->willReturn([$this->creation(1, 'page', '10', status: 'conflict')])
        ;

        $service
            ->expects($this->never())
            ->method('getTarget')
        ;

        $message = $this->messageMock();
        $message
            ->expects($this->once())
            ->method('addError')
            ->with('Proposal 1: the parent no longer exists.')
        ;

        $this->controller($service, $this->user(mcp: ['review']), message: $message)($this->post(['row_action' => 'approve|1']));
        $this->controller($service, $this->user(mcp: ['review']))($this->get());

        $this->assertNull($this->rendered['proposals'][0]['live']);

        $html = $this->html();

        $this->assertStringNotContainsString('value="force|1"', $html);
        $this->assertStringNotContainsString('value="approve|1"', $html);
        $this->assertStringContainsString('value="reject|1"', $html);
        $this->assertStringContainsString('Proposal 1: the parent no longer exists.', $html);
    }

    public function testWithdrawnIsAStatusFilter(): void
    {
        $service = $this->createMock(ProposalService::class);
        $service
            ->expects($this->once())
            ->method('findReviewable')
            ->with(['status' => 'withdrawn'])
            ->willReturn([$this->creation(1, 'page', '10', status: 'withdrawn')])
        ;

        $request = Request::create('/contao/mcp', 'GET', ['status' => 'withdrawn']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->controller($service, $this->user(mcp: ['review']))($request);

        $this->assertContains('withdrawn', $this->rendered['statuses']);

        $html = $this->html();

        $this->assertStringContainsString('<option value="withdrawn" selected>', $html);
        $this->assertStringContainsString('style="opacity:.6"', $html);
        $this->assertStringNotContainsString('row_action', $html);
        $this->assertStringNotContainsString('<textarea', $html);
    }

    public function testFieldProposalRowsRenderAsBefore(): void
    {
        $service = $this->createStub(ProposalService::class);
        $service
            ->method('findReviewable')
            ->willReturn([$this->proposal(1)])
        ;

        $this->controller($service, $this->user(mcp: ['review']))($this->get());

        $html = $this->html();

        $this->assertStringContainsString('name="value[1]"', $html);
        $this->assertStringContainsString('value="approve|1"', $html);
        $this->assertStringContainsString('value="reject|1"', $html);
        $this->assertStringContainsString('do=page&amp;act=edit&amp;id=10', $html);
        $this->assertStringNotContainsString('fields[1]', $html);
        $this->assertStringNotContainsString('approve_tree', $html);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function captured(array $parameters): void
    {
        $this->rendered = $parameters;
    }

    private function controller(ProposalService $service, BackendUser $user, CreationService|null $creations = null, ContentReader|null $reader = null, MockObject|null $message = null): ProposalsController
    {
        $framework = $this->createContaoFrameworkStub([
            System::class => $this->createAdapterStub(['loadLanguageFile']),
            Message::class => $message ?? $this->createAdapterStub(['addConfirmation', 'addError', 'addInfo', 'generate']),
            UserModel::class => $this->createAdapterStub(['findById']),
        ]);

        $controller = new class($service, $creations ?? $this->creations(), $reader ?? $this->createStub(ContentReader::class), $framework, $this->csrf(), $this) extends ProposalsController {
            public function __construct(
                ProposalService $service,
                CreationService $creations,
                ContentReader $reader,
                ContaoFramework $framework,
                CsrfTokenManagerInterface $csrf,
                private readonly ProposalsControllerTest $test
            ) {
                parent::__construct($service, $creations, $reader, $framework, $csrf, 'contao_csrf_token');
            }

            /**
             * @param array<string, mixed> $parameters
             */
            protected function render(string $view, array $parameters = [], Response|null $response = null, bool|null $includeChromeContext = null): Response
            {
                $this->test->captured($parameters);

                return new Response('rendered');
            }
        };

        $controller->setContainer($this->container($user));

        return $controller;
    }

    /**
     * A creation service reading the stored fields and children of the stubs.
     *
     * @param array<int, list<McpProposalModel>> $children
     */
    private function creations(array $children = []): CreationService
    {
        $parentTypes = ['page' => 'page',
            'article' => 'page',
            'content' => 'article'];

        $creations = $this->createStub(CreationService::class);
        $creations
            ->method('fields')
            ->willReturnCallback(static fn (McpProposalModel $p): array => json_decode((string) $p->new_value, true)['fields'] ?? [])
        ;

        $creations
            ->method('children')
            ->willReturnCallback(static fn (int $id): array => $children[$id] ?? [])
        ;

        $creations
            ->method('descendants')
            ->willReturnCallback(
                static function (int $id) use ($children): array {
                    $found = [];
                    $add = static function (int $id) use (&$add, &$found, $children): void {
                        foreach ($children[$id] ?? [] as $child) {
                            $found[] = $child;
                            $add((int) $child->id);
                        }
                    };
                    $add($id);

                    return $found;
                }
            )
        ;
        $creations
            ->method('getTarget')
            ->willReturnCallback(
                function (string $type) use ($parentTypes): CreationTargetInterface {
                    $target = $this->createStub(CreationTargetInterface::class);
                    $target
                        ->method('getType')
                        ->willReturn($type)
                    ;

                    $target
                        ->method('getParentType')
                        ->willReturn($parentTypes[$type])
                    ;

                    return $target;
                }
            )
        ;

        return $creations;
    }

    /**
     * @param array<string, string> $fields
     */
    private function creation(int $id, string $type, string $targetId, int $parentProposal = 0, array $fields = ['title' => 'New'], string $status = 'pending', int $createdId = 0): McpProposalModel
    {
        return $this->createClassWithPropertiesStub(McpProposalModel::class, [
            'id' => $id,
            'user' => 3,
            'action' => 'create',
            'target_type' => $type,
            'target_table' => 'tl_' . $type,
            'target_id' => $targetId,
            'parent_proposal' => $parentProposal,
            'created_id' => $createdId,
            'field' => '',
            'language' => '',
            'old_value' => '',
            'new_value' => json_encode(['fields' => $fields]),
            'reason' => 'Why',
            'status' => $status,
            'tstamp' => 1767000000,
        ]);
    }

    private function messageMock(): MockObject
    {
        return $this->createAdapterMock(['addConfirmation', 'addError', 'addInfo', 'generate']);
    }

    /**
     * The proposals screen rendered from the captured parameters.
     */
    private function html(): string
    {
        $labels = $GLOBALS['TL_LANG']['MCP'];

        $translator = new readonly class($labels) implements TranslatorInterface {
            /**
             * @param array<string, string> $labels
             */
            public function __construct(private array $labels)
            {
            }

            /**
             * @param array<mixed> $parameters
             */
            public function trans(string $id, array $parameters = [], string|null $domain = null, string|null $locale = null): string
            {
                $label = $this->labels[substr($id, 4)] ?? $id;

                return $parameters === [] ? $label : vsprintf($label, $parameters);
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };

        $files = new FilesystemLoader();
        $files->addPath(__DIR__ . '/../../../contao/templates', 'Contao');

        $twig = new Environment(new ChainLoader([new ArrayLoader(['@Contao/be_main' => '{% block main_content %}{% endblock %}']), $files]), ['strict_variables' => true]);
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $parameters = []): string => '/contao?' . http_build_query($parameters)));

        return $twig->render('@Contao/mcp/proposals.html.twig', $this->rendered);
    }

    private function proposal(int $id): McpProposalModel
    {
        return $this->createClassWithPropertiesStub(McpProposalModel::class, [
            'id' => $id,
            'user' => 3,
            'target_type' => 'page',
            'target_table' => 'tl_page',
            'target_id' => '10',
            'field' => 'pageTitle',
            'language' => '',
            'old_value' => 'Old',
            'new_value' => 'New',
            'reason' => 'Why',
            'status' => 'pending',
            'tstamp' => 1767000000,
        ]);
    }
}
