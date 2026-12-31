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

use Contao\BackendUser;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Model\Collection;
use Contao\TestCase\ContaoTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\Creation\CreationTargetInterface;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Tool\ToolException;

final class CreationServiceApproveTest extends ContaoTestCase
{
    private const array PARENT_TYPES = [
        'page' => 'page',
        'article' => 'page',
        'content' => 'article',
    ];

    /**
     * @var array<int, McpProposalModel>
     */
    private array $proposals = [];

    /**
     * Existing records by type, with their children by type.
     *
     * @var array<string, array<int, array<string, list<int>>>>
     */
    private array $records = [];

    /**
     * @var list<string> "type|parent|after|fields|author"
     */
    private array $inserted = [];

    /**
     * @var list<int> parents the reviewer may not create under
     */
    private array $denied = [];

    /**
     * @var list<McpProposalModel>
     */
    private array $saved = [];

    /**
     * Publish flag each insert got, by created ID.
     *
     * @var array<int, bool>
     */
    private array $published = [];

    /**
     * tl_page.published by ID, as read back by isPublished().
     *
     * @var array<int, int>
     */
    private array $pagePublished = [];

    private int $nextId = 500;

    /**
     * Status of each proposal in the database, by ID.
     *
     * @var array<int, string>
     */
    private array $stored = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->proposals = [];
        $this->records = [
            'page' => [1 => ['page' => [11]],
                11 => [],
                30 => []],
            'article' => [],
            'content' => [],
        ];
        $this->inserted = [];
        $this->denied = [];
        $this->saved = [];
        $this->nextId = 500;
        $this->stored = [];
        $this->published = [];
        $this->pagePublished = [];
    }

    public function testPublishIsPassedToTheInsert(): void
    {
        $this->service()->approve($this->add(10), $this->reviewer(), null, false, [], true);
        $this->service()->approve($this->add(11), $this->reviewer());

        $this->assertSame([500 => true,
            501 => false], $this->published);
    }

    public function testPublishReachesChildren(): void
    {
        $page = $this->add(10, ['new_value' => '{"fields":{"title":"P"},"after":null}']);
        $this->add(11, ['target_id' => '',
            'parent_proposal' => 10,
            'new_value' => '{"fields":{"title":"Sub"},"after":null}']);
        $this->add(12, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 11,
            'new_value' => '{"fields":{"title":"A"},"after":null}']);

        $this->assertSame(ProposalStatus::Approved, $this->proposalService()->approve($page, $this->reviewer(), null, false, true, [], true));

        $this->assertSame(['page|1|null|{"title":"P"}|5', 'page|500|null|{"title":"Sub"}|5', 'article|501|null|{"title":"A"}|5'], $this->inserted);
        $this->assertSame([500 => true,
            501 => true,
            502 => true], $this->published);
    }

    public function testIsPublishedReadsTheCreatedPage(): void
    {
        $service = $this->service();
        $page = $this->add(10);
        $service->approve($page, $this->reviewer(), null, false, [], true);

        $this->pagePublished[500] = 1;
        $this->assertTrue($service->isPublished($page));

        $this->pagePublished[500] = 0;
        $this->assertFalse($service->isPublished($page));

        // Not approved yet, or not a page
        $this->assertNull($service->isPublished($this->add(11)));
        $this->assertNull($service->isPublished($this->add(12, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'status' => 'approved',
            'created_id' => 600])));

        // The page is gone
        unset($this->pagePublished[500]);
        $this->assertNull($service->isPublished($page));
    }

    public function testApproveInsertsUnderParentAndStoresCreatedId(): void
    {
        $proposal = $this->add(10, ['new_value' => '{"fields":{"title":"Coffrage"},"after":null}']);

        $this->assertSame(ProposalStatus::Approved, $this->service()->approve($proposal, $this->reviewer()));
        $this->assertSame(['page|1|null|{"title":"Coffrage"}|5'], $this->inserted);
        $this->assertSame(500, $proposal->created_id);
        $this->assertSame('approved', $proposal->status);
        $this->assertSame(5, $proposal->reviewed_by);
        $this->assertGreaterThan(0, $proposal->reviewed_at);
        $this->assertContains($proposal, $this->saved);
    }

    public function testAfterThatIsNoLongerASiblingInsertsLast(): void
    {
        $this->service()->approve($this->add(10, ['new_value' => '{"fields":{"title":"A"},"after":11}']), $this->reviewer());
        $this->service()->approve($this->add(11, ['new_value' => '{"fields":{"title":"B"},"after":12}']), $this->reviewer());

        $this->assertSame(['page|1|11|{"title":"A"}|5', 'page|1|null|{"title":"B"}|5'], $this->inserted);
    }

    public function testEditedFieldsAreNormalizedAndWin(): void
    {
        $proposal = $this->add(10, ['new_value' => '{"fields":{"title":"A","pageTitle":"T","description":"D"},"after":null}']);

        $this->service()->approve($proposal, $this->reviewer(), ['title' => ' <b>B</b> ',
            'pageTitle' => '']);

        $this->assertSame(['page|1|null|{"title":"B","description":"D"}|5'], $this->inserted);
        $this->assertSame('{"fields":{"title":"B","description":"D"},"after":null}', $proposal->new_value);
    }

    public function testDeletedParentBecomesConflictAndCannotBeForced(): void
    {
        $proposal = $this->add(10, ['target_id' => '2']);

        $this->assertSame(ProposalStatus::Conflict, $this->service()->approve($proposal, $this->reviewer()));
        $this->assertSame('conflict', $proposal->status);

        // $force is ignored for creations
        $this->assertSame(ProposalStatus::Conflict, $this->proposalService()->approve($proposal, $this->reviewer(), null, true));
        $this->assertSame([], $this->inserted);
        $this->assertSame(0, $proposal->created_id);
    }

    public function testChildOfPendingProposalCannotBeApprovedAlone(): void
    {
        $this->add(10);
        $child = $this->add(11, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Approve the parent first.');

        try {
            $this->service()->approve($child, $this->reviewer());
        } finally {
            $this->assertSame([], $this->inserted);
            $this->assertSame('pending', $child->status);
        }
    }

    public function testApproveWithChildrenInsertsTreeInOrder(): void
    {
        $page = $this->add(10, ['new_value' => '{"fields":{"title":"P"},"after":null}']);
        $article = $this->add(11, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10,
            'new_value' => '{"fields":{"title":"A"},"after":null}']);
        $text = $this->add(12, ['target_type' => 'content',
            'target_table' => 'tl_content',
            'target_id' => '',
            'parent_proposal' => 11,
            'new_value' => '{"fields":{"text":"<p>T<\/p>"},"after":null}']);
        $second = $this->add(13, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10,
            'new_value' => '{"fields":{"title":"A2"},"after":null}']);

        $this->assertSame(ProposalStatus::Approved, $this->proposalService()->approve($page, $this->reviewer(), null, false, true));

        $this->assertSame(
            [
                'page|1|null|{"title":"P"}|5',
                'article|500|null|{"title":"A"}|5',
                'content|501|null|{"text":"<p>T</p>"}|5',
                'article|500|null|{"title":"A2"}|5',
            ],
            $this->inserted,
        );

        foreach ([$page, $article, $text, $second] as $proposal) {
            $this->assertSame('approved', $proposal->status);
        }

        $this->assertSame('500', $article->target_id);
        $this->assertSame('501', $text->target_id);
        $this->assertSame('500', $second->target_id);
        $this->assertSame(502, $text->created_id);
    }

    public function testApproveWithChildrenAppliesEachChildsEditedFields(): void
    {
        $page = $this->add(10, ['new_value' => '{"fields":{"title":"P"},"after":null}']);
        $article = $this->add(11, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10,
            'new_value' => '{"fields":{"title":"A"},"after":null}']);
        $text = $this->add(12, ['target_type' => 'content',
            'target_table' => 'tl_content',
            'target_id' => '',
            'parent_proposal' => 11,
            'new_value' => '{"fields":{"text":"<p>T</p>"},"after":null}']);

        $this->proposalService()->approve($page, $this->reviewer(), ['title' => 'P2'], false, true, [12 => ['text' => '<p>Edited</p>']]);

        $this->assertSame(
            [
                'page|1|null|{"title":"P2"}|5',
                'article|500|null|{"title":"A"}|5',
                'content|501|null|{"text":"<p>Edited</p>"}|5',
            ],
            $this->inserted,
        );
        $this->assertSame('{"fields":{"text":"<p>Edited</p>"},"after":null}', $text->new_value);
        $this->assertSame('approved', $article->status);
    }

    public function testApprovingAParentMakesItsChildrenApprovable(): void
    {
        $page = $this->add(10);
        $article = $this->add(11, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10]);

        $this->service()->approve($page, $this->reviewer());

        $this->assertSame('500', $article->target_id);
        $this->assertSame('pending', $article->status);
        $this->assertSame(ProposalStatus::Approved, $this->service()->approve($article, $this->reviewer()));
        $this->assertSame('article|500|null|{"title":"A"}|5', $this->inserted[1]);
    }

    public function testFailingChildDoesNotUndoParent(): void
    {
        $page = $this->add(10);
        $article = $this->add(11, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10,
            'new_value' => '{"fields":{"title":"A","alias":"bad"},"after":null}']);
        $second = $this->add(12, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10]);

        $this->assertSame(ProposalStatus::Approved, $this->service()->approve($page, $this->reviewer(), null, true));

        $this->assertSame('approved', $page->status);
        $this->assertSame('pending', $article->status);
        $this->assertSame('500', $article->target_id);
        $this->assertSame('approved', $second->status);
    }

    public function testChildFailingWithAnyExceptionLeavesSiblingsApprovable(): void
    {
        $page = $this->add(10);
        $raw = $this->add(11, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10,
            'new_value' => '{"fields":{"title":"A","alias":"raw"},"after":null}']);
        $forbidden = $this->add(12, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10,
            'new_value' => '{"fields":{"title":"Forbidden"},"after":null}']);
        $allowed = $this->add(13, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10]);

        $this->assertSame(ProposalStatus::Approved, $this->service()->approve($page, $this->reviewer(), null, true));

        $this->assertSame('approved', $page->status);
        $this->assertSame(['pending', 'pending', 'approved'], [$raw->status, $forbidden->status, $allowed->status]);
        $this->assertSame(['500', '500', '500'], [$raw->target_id, $forbidden->target_id, $allowed->target_id]);
        $this->assertSame(['page|1|null|{"title":"A"}|5', 'article|500|null|{"title":"A"}|5'], $this->inserted);
    }

    public function testInsertFailureIsAlwaysARuntimeException(): void
    {
        $proposal = $this->add(10, ['new_value' => '{"fields":{"title":"A","alias":"raw"},"after":null}']);

        try {
            $this->service()->approve($proposal, $this->reviewer());
            $this->fail('Insert error swallowed');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Callback failed.', $exception->getMessage());
            $this->assertInstanceOf(\Exception::class, $exception->getPrevious());
        }

        $this->assertSame('pending', $proposal->status);
        $this->assertSame([], $this->saved);
    }

    public function testReviewerWithoutCreateRightIsRefused(): void
    {
        $this->denied = [1];
        $proposal = $this->add(10, ['target_type' => 'article',
            'target_table' => 'tl_article']);

        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage('You may not create an article under page 1.');

        try {
            $this->service()->approve($proposal, $this->reviewer());
        } finally {
            $this->assertSame([], $this->inserted);
            $this->assertSame('pending', $proposal->status);
        }
    }

    /**
     * Nothing may be claimed before everything that can throw ahead of the insert has run.
     */
    public function testFailureBeforeTheInsertLeavesTheProposalPending(): void
    {
        $proposal = $this->add(10, ['new_value' => '{"fields":{"title":"A"},"after":null}']);

        try {
            $this->service()->approve($proposal, $this->reviewer(), ['title' => 'unencodable']);
            $this->fail('Encoding error swallowed');
        } catch (\JsonException) {
        }

        $this->assertSame('pending', $this->stored[10]);
        $this->assertSame('pending', $proposal->status);
        $this->assertSame('{"fields":{"title":"A"},"after":null}', $proposal->new_value);
        $this->assertSame([], $this->inserted);
    }

    public function testFailingInsertKeepsProposalPending(): void
    {
        $proposal = $this->add(10, ['new_value' => '{"fields":{"title":"A","alias":"bad"},"after":null}']);

        try {
            $this->service()->approve($proposal, $this->reviewer(), ['title' => 'B']);
            $this->fail('Insert error swallowed');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Alias "bad" exists.', $exception->getMessage());
        }

        $this->assertSame('pending', $proposal->status);
        $this->assertSame(0, $proposal->created_id);
        $this->assertSame('{"fields":{"title":"A","alias":"bad"},"after":null}', $proposal->new_value);
        $this->assertSame([], $this->saved);
        $this->assertSame('pending', $this->stored[10]);
    }

    /**
     * Two reviewers (or a double submit) with the same pending row in memory: only
     * the first one inserts.
     */
    public function testRowReviewedMeanwhileIsNotInsertedTwice(): void
    {
        $first = $this->add(10);
        $this->service()->approve($first, $this->reviewer());

        $second = $this->add(10);
        $this->assertSame('pending', $second->status);

        try {
            $this->service()->approve($second, $this->reviewer());
            $this->fail('Approved twice');
        } catch (\LogicException $exception) {
            $this->assertSame('Proposal 10 was already reviewed.', $exception->getMessage());
        }

        $this->assertCount(1, $this->inserted);
        $this->assertSame(0, $second->created_id);
        $this->assertSame('approved', $this->stored[10]);
    }

    public function testFailingInsertPutsThePreviousStatusBack(): void
    {
        $proposal = $this->add(10, ['status' => 'conflict',
            'new_value' => '{"fields":{"title":"A","alias":"bad"},"after":null}']);

        try {
            $this->service()->approve($proposal, $this->reviewer());
            $this->fail('Insert error swallowed');
        } catch (\RuntimeException) {
        }

        $this->assertSame('conflict', $this->stored[10]);

        // Approvable again once fixed
        $this->service()->approve($proposal, $this->reviewer(), ['alias' => 'good']);
        $this->assertSame('approved', $this->stored[10]);
    }

    public function testReviewedCreationCannotBeApprovedAgain(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Proposal 10 was already reviewed.');

        $this->service()->approve($this->add(10, ['status' => 'rejected']), $this->reviewer());
    }

    public function testRejectCascadesToPendingChildren(): void
    {
        [$page, $article, $text] = $this->tree();
        $done = $this->add(14, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 10,
            'status' => 'withdrawn']);
        $other = $this->add(15);

        $this->proposalService()->reject($page, $this->reviewer());

        foreach ([$page, $article, $text] as $proposal) {
            $this->assertSame('rejected', $proposal->status);
            $this->assertSame(5, $proposal->reviewed_by);
        }

        $this->assertSame('withdrawn', $done->status);
        $this->assertSame('pending', $other->status);
        $this->assertSame([], $this->inserted);
    }

    public function testWithdrawCascadesToPendingChildren(): void
    {
        [$page, $article, $text] = $this->tree();
        $other = $this->add(15);

        $this->assertSame([10, 11, 12], $this->proposalService()->withdraw($this->token(), 10));

        foreach ([$page, $article, $text] as $proposal) {
            $this->assertSame('withdrawn', $proposal->status);
            $this->assertSame(0, $proposal->reviewed_by);
        }

        $this->assertSame('pending', $other->status);

        // A withdrawn creation cannot be withdrawn or approved again
        try {
            $this->proposalService()->withdraw($this->token(), 11);
            $this->fail('Withdrawn twice');
        } catch (ToolException $exception) {
            $this->assertSame('Proposal 11 was already withdrawn.', $exception->getMessage());
        }

        $this->expectException(\LogicException::class);

        $this->proposalService()->approve($page, $this->reviewer());
    }

    public function testFindReviewableIncludesCreationsTheReviewerCouldCreate(): void
    {
        [$page, $article, $text] = $this->tree();
        $elsewhere = $this->add(16, ['target_id' => '30']);
        $orphan = $this->add(17, ['target_type' => 'article',
            'target_table' => 'tl_article',
            'target_id' => '',
            'parent_proposal' => 99]);

        $service = $this->proposalService();

        $this->assertSame([$page, $article, $text, $elsewhere], $service->findReviewable());
        $this->assertSame([$elsewhere], $service->findReviewable(['root' => 30]));
        $this->assertSame([$article], $service->findReviewable(['type' => 'article',
            'root' => 1]));

        $this->denied = [30];

        $this->assertSame([$page, $article, $text], $service->findReviewable(['status' => 'pending']));
        $this->assertSame([$article], $service->findReviewableByIds([11, 16, 17]));
        $this->assertNotContains($orphan, $service->findReviewable());
    }

    /**
     * Page 10 under page 1, article 11 under it, text 12 under the article.
     *
     * @return list<McpProposalModel>
     */
    private function tree(): array
    {
        return [
            $this->add(10),
            $this->add(11, ['target_type' => 'article',
                'target_table' => 'tl_article',
                'target_id' => '',
                'parent_proposal' => 10]),
            $this->add(12, ['target_type' => 'content',
                'target_table' => 'tl_content',
                'target_id' => '',
                'parent_proposal' => 11,
                'new_value' => '{"fields":{"text":"<p>T<\/p>"},"after":null}']),
        ];
    }

    /**
     * An own pending page creation under the root page 1, unless overridden.
     *
     * @param array<string, mixed> $properties
     */
    private function add(int $id, array $properties = []): McpProposalModel
    {
        $proposal = $this->createClassWithPropertiesStub(McpProposalModel::class, $properties + [
            'id' => $id,
            'tstamp' => 1,
            'token' => 7,
            'user' => 3,
            'action' => 'create',
            'target_type' => 'page',
            'target_table' => 'tl_page',
            'target_id' => '1',
            'parent_proposal' => 0,
            'field' => '',
            'language' => '',
            'old_value' => '',
            'new_value' => '{"fields":{"title":"A"},"after":null}',
            'reason' => null,
            'status' => ProposalStatus::Pending->value,
            'reviewed_by' => 0,
            'reviewed_at' => 0,
            'created_id' => 0,
        ]);

        $proposal
            ->method('save')
            ->willReturnCallback(
                function () use ($proposal): Stub {
                    $this->saved[] = $proposal;
                    $this->stored[(int) $proposal->id] = (string) $proposal->status;

                    return $proposal;
                }
            )
        ;

        $this->stored[$id] ??= (string) $proposal->status;

        return $this->proposals[$id] = $proposal;
    }

    private function service(): CreationService
    {
        $targets = [];

        foreach (self::PARENT_TYPES as $type => $parentType) {
            $target = $this->createStub(CreationTargetInterface::class);
            $target
                ->method('getType')
                ->willReturn($type)
            ;

            $target
                ->method('getTable')
                ->willReturn('tl_' . $type)
            ;

            $target
                ->method('getParentType')
                ->willReturn($parentType)
            ;

            $target
                ->method('getRequiredFields')
                ->willReturn([$type === 'content' ? 'text' : 'title'])
            ;

            $target
                ->method('normalize')
                ->willReturnCallback(static fn (array $fields): array => array_map(static fn (mixed $value): string|float => $value === 'unencodable' ? NAN : trim(strip_tags((string) $value, '<p>')), $fields))
            ;

            $target
                ->method('parentRow')
                ->willReturnCallback(fn (int $id): array|null => isset($this->records[$parentType][$id]) ? ['id' => $id] : null)
            ;

            $target
                ->method('isSibling')
                ->willReturnCallback(fn (int $parentId, int $siblingId): bool => \in_array($siblingId, $this->records[$parentType][$parentId][$type] ?? [], true))
            ;

            $target
                ->method('canCreate')
                ->willReturnCallback(fn (int $parentId, array $fields): bool => ! \in_array($parentId, $this->denied, true) && ($fields['title'] ?? '') !== 'Forbidden')
            ;

            $target
                ->method('getRootPageId')
                ->willReturnCallback(static fn (int $parentId): int => $parentId === 30 ? 30 : 1)
            ;

            $target
                ->method('insert')
                ->willReturnCallback(
                    function (int $parentId, int|null $after, array $fields, int $authorId, bool $publish = false) use ($type): int {
                        if (($fields['alias'] ?? '') === 'bad') {
                            throw new \RuntimeException('Alias "bad" exists.');
                        }

                        if (($fields['alias'] ?? '') === 'raw') {
                            throw new \Exception('Callback failed.');
                        }

                        $this->inserted[] = implode('|', [$type, $parentId, json_encode($after), json_encode($fields, JSON_UNESCAPED_SLASHES), $authorId]);
                        $this->records[$type][$this->nextId] = [];
                        $this->published[$this->nextId] = $publish;

                        return $this->nextId++;
                    }
                )
            ;

            $targets[] = $target;
        }

        return new CreationService($targets, $this->framework(), $this->connection());
    }

    /**
     * Runs the status updates on $this->stored.
     */
    private function connection(): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection
            ->method('executeStatement')
            ->willReturnCallback(
                function (string $sql, array $params): int {
                    if (str_contains($sql, 'status IN')) {
                        [$status, $id] = $params;

                        if (! \in_array($this->stored[$id] ?? null, \array_slice($params, 2), true)) {
                            return 0;
                        }
                    } else {
                        [$status, $id] = $params;
                    }

                    $this->stored[$id] = $status;

                    return 1;
                }
            )
        ;

        $connection
            ->method('fetchOne')
            ->willReturnCallback(fn (string $sql, array $params): int|false => str_contains($sql, 'tl_page') ? $this->pagePublished[(int) $params[0]] ?? false : false)
        ;

        return $connection;
    }

    private function proposalService(): ProposalService
    {
        return new ProposalService([], $this->framework(), $this->service());
    }

    private function framework(): ContaoFramework
    {
        $adapter = $this->createAdapterStub(['findById', 'findBy', 'findAll', 'findMultipleByIds']);
        $adapter
            ->method('findById')
            ->willReturnCallback(fn (int $id): McpProposalModel|null => $this->proposals[$id] ?? null)
        ;

        $adapter
            ->method('findBy')
            ->willReturnCallback($this->findBy(...))
        ;

        $adapter
            ->method('findAll')
            ->willReturnCallback(fn (): Collection|null => $this->findBy([], []))
        ;

        $adapter
            ->method('findMultipleByIds')
            ->willReturnCallback(fn (array $ids): Collection|null => $this->collection(array_filter($this->proposals, static fn (McpProposalModel $proposal): bool => \in_array($proposal->id, $ids, true))))
        ;

        return $this->createContaoFrameworkStub([McpProposalModel::class => $adapter]);
    }

    /**
     * Understands "column=?" and "column IN (?,…)".
     *
     * @param list<string> $columns
     * @param list<mixed>  $values
     *
     * @return Collection<McpProposalModel>|null
     */
    private function findBy(array $columns, array $values): Collection|null
    {
        $found = array_filter(
            $this->proposals,
            static function (McpProposalModel $proposal) use ($columns, $values): bool {
                $offset = 0;

                foreach ($columns as $column) {
                    preg_match('/^(\w+)/', $column, $match);
                    $count = substr_count($column, '?');
                    $wanted = array_map(strval(...), \array_slice($values, $offset, $count));
                    $offset += $count;

                    if (! \in_array((string) $proposal->{$match[1]}, $wanted, true)) {
                        return false;
                    }
                }

                return true;
            },
        );

        return $this->collection($found);
    }

    /**
     * @param array<int, McpProposalModel> $proposals
     *
     * @return Collection<McpProposalModel>|null
     */
    private function collection(array $proposals): Collection|null
    {
        ksort($proposals);

        return $proposals === [] ? null : new Collection(array_values($proposals), 'tl_mcp_proposal');
    }

    private function reviewer(): BackendUser
    {
        return $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 5]);
    }

    private function token(): McpTokenModel
    {
        return $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 7,
            'pid' => 3]);
    }
}
