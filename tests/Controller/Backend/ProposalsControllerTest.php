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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use WebExMachina\McpBundle\Controller\Backend\ProposalsController;
use WebExMachina\McpBundle\Model\McpProposalModel;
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

    /**
     * @param array<string, mixed> $parameters
     */
    public function captured(array $parameters): void
    {
        $this->rendered = $parameters;
    }

    private function controller(ProposalService $service, BackendUser $user): ProposalsController
    {
        $framework = $this->createContaoFrameworkStub([
            System::class => $this->createAdapterStub(['loadLanguageFile']),
            Message::class => $this->createAdapterStub(['addConfirmation', 'addError', 'addInfo', 'generate']),
            UserModel::class => $this->createAdapterStub(['findById']),
        ]);

        $controller = new class($service, $framework, $this->csrf(), $this) extends ProposalsController {
            public function __construct(
                ProposalService $service,
                ContaoFramework $framework,
                CsrfTokenManagerInterface $csrf,
                private readonly ProposalsControllerTest $test
            ) {
                parent::__construct($service, $framework, $csrf, 'contao_csrf_token');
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
