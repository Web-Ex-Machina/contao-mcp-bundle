<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Proposal\Creation;

use Contao\BackendUser;
use Contao\Config;
use Contao\CoreBundle\Cache\CacheTagManager;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Routing\Page\PageRegistry;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\Voter\BackendAccessVoter;
use Contao\CoreBundle\Security\Voter\DataContainer\ArticleContentVoter;
use Contao\CoreBundle\Security\Voter\DataContainer\ContentCompositionVoter;
use Contao\CoreBundle\Security\Voter\DataContainer\ContentElementTypeVoter;
use Contao\CoreBundle\Security\Voter\DataContainer\DefaultDataContainerVoter;
use Contao\CoreBundle\Security\Voter\DataContainer\PagePermissionVoter;
use Contao\DcaLoader;
use Contao\Input;
use Contao\LayoutModel;
use Contao\PageModel;
use Contao\System;
use Contao\TestCase\ContaoTestCase;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;
use WebExMachina\McpBundle\Proposal\Creation\ArticleCreation;
use WebExMachina\McpBundle\Proposal\Creation\ContentCreation;
use WebExMachina\McpBundle\Proposal\Creation\CreationTargetInterface;
use WebExMachina\McpBundle\Proposal\Creation\PageCreation;
use WebExMachina\McpBundle\Proposal\CreationService;
use WebExMachina\McpBundle\Proposal\ProposalService;
use WebExMachina\McpBundle\Proposal\ProposalStatus;
use WebExMachina\McpBundle\Proposal\Target\PageTarget;
use WebExMachina\McpBundle\Security\Permissions;
use WebExMachina\McpBundle\Tool\ToolException;

/**
 * The creation targets against Contao's own voters, for a user who is not an admin: a
 * "new" record must not be taken for a copy (a CreateAction row without sorting).
 */
final class CreationTargetVotersTest extends ContaoTestCase
{
    /**
     * Page 1 is the root, 2 a regular page with every right, 3 a page outside the
     * mounts, 4 a page without the hierarchy rights; 42 the page an insert creates
     * under 2 (mounted through its parent).
     */
    private const array PAGE_TYPES = [
        1 => 'root',
        2 => 'regular',
        3 => 'regular',
        4 => 'regular',
        self::NEW_PAGE => 'regular',
    ];

    private const int NEW_PAGE = 42;

    private const array MOUNTED = [1, 2, 4];

    /**
     * Article ID => page ID.
     */
    private const array ARTICLES = [20 => 2,
        30 => 3];

    /**
     * @var list<string>
     */
    private array $deniedElements = [];

    /**
     * @var list<string>
     */
    private array $deniedModules = [];

    private bool $admin = false;

    /**
     * Pages the user may not edit (chmod).
     *
     * @var list<int>
     */
    private array $deniedEdit = [];

    /**
     * The user's allowed fields (tl_user.alexf).
     *
     * @var list<string>
     */
    private array $alexf = [];

    /**
     * tl_page updates: [values, criteria].
     *
     * @var list<array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    private array $pageUpdates = [];

    /**
     * Contao's own voters: mounted, may edit the page and its "published" field.
     */
    public function testPublishGrantedWithTheFieldRight(): void
    {
        $this->alexf = ['tl_page::title', 'tl_page::published'];

        $this->target(PageCreation::class)->insert(2, null, ['title' => 'A'], 5, true);

        $this->assertSame([[['alias' => '',
            'published' => 1], ['id' => self::NEW_PAGE]]], $this->pageUpdates);
    }

    public function testPublishDeniedWithoutTheFieldRight(): void
    {
        $this->alexf = ['tl_page::title'];

        $this->target(PageCreation::class)->insert(2, null, ['title' => 'A'], 5, true);

        $this->assertSame([[['alias' => ''], ['id' => self::NEW_PAGE]]], $this->pageUpdates);
    }

    /**
     * The field right alone is not enough: Contao's page voter checks the edit right
     * (chmod) of the new page, since the value changes.
     */
    public function testPublishDeniedWithoutTheEditPageRight(): void
    {
        $this->alexf = ['tl_page::title', 'tl_page::published'];
        $this->deniedEdit = [self::NEW_PAGE];

        $this->target(PageCreation::class)->insert(2, null, ['title' => 'A'], 5, true);

        $this->assertSame([[['alias' => ''], ['id' => self::NEW_PAGE]]], $this->pageUpdates);
    }

    public function testFieldProposalApproveNeedsTheEditPageRight(): void
    {
        $this->alexf = ['tl_page::pageTitle'];
        $this->deniedEdit = [2];

        try {
            $this->proposalService()->approve($this->fieldProposal(), $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 5]));
            $this->fail('The approval should be refused.');
        } catch (AccessDeniedException) {
        }

        $this->assertSame([], $this->pageUpdates);

        // Granted with the edit right
        $this->deniedEdit = [];
        $this->assertSame(ProposalStatus::Approved, $this->proposalService()->approve($this->fieldProposal(), $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 5])));
        $this->assertSame('New', $this->pageUpdates[0][0]['pageTitle']);
    }

    /**
     * The back office list (no value written) must not show as reviewable what the
     * approval would refuse.
     */
    public function testFieldProposalIsReviewableOnlyWithTheEditPageRight(): void
    {
        $this->alexf = ['tl_page::pageTitle'];
        $this->deniedEdit = [2];

        $this->assertFalse($this->build(PageTarget::class)->canEdit('2', 'pageTitle'));

        $this->deniedEdit = [];

        $this->assertTrue($this->build(PageTarget::class)->canEdit('2', 'pageTitle'));
    }

    public function testFieldProposalNeedsTheEditPageRight(): void
    {
        $this->alexf = ['tl_page::pageTitle'];
        $this->deniedEdit = [2];
        $token = $this->createClassWithPropertiesStub(McpTokenModel::class, ['id' => 7,
            'pid' => 3]);

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('You may not change "pageTitle" of page 2.');

        $this->proposalService()->propose($token, 'page', '2', 'pageTitle', null, 'New', null);
    }

    public function testNewPageUnderAllowedPageIsGranted(): void
    {
        $this->assertTrue($this->target(PageCreation::class)->canCreate(2, ['title' => 'A']));
    }

    public function testNewPageOutsideMountsOrWithoutHierarchyRightIsDenied(): void
    {
        $this->assertFalse($this->target(PageCreation::class)->canCreate(3, ['title' => 'A']));
        $this->assertFalse($this->target(PageCreation::class)->canCreate(4, ['title' => 'A']));
    }

    public function testNewArticleUnderAllowedPageIsGranted(): void
    {
        $this->assertTrue($this->target(ArticleCreation::class)->canCreate(2, ['title' => 'A']));
    }

    /**
     * A copy would only need edit OR hierarchy: a "new" needs both.
     */
    public function testNewArticleOutsideMountsOrWithoutHierarchyRightIsDenied(): void
    {
        $this->assertFalse($this->target(ArticleCreation::class)->canCreate(3, ['title' => 'A']));
        $this->assertFalse($this->target(ArticleCreation::class)->canCreate(4, ['title' => 'A']));
    }

    public function testNewTextInAllowedArticleIsGrantedOtherwiseDenied(): void
    {
        $this->assertTrue($this->target(ContentCreation::class)->canCreate(20, ['text' => '<p>A</p>']));
        $this->assertFalse($this->target(ContentCreation::class)->canCreate(30, ['text' => '<p>A</p>']));

        $this->deniedElements = ['text'];

        $this->assertFalse($this->target(ContentCreation::class)->canCreate(20, ['text' => '<p>A</p>']));
    }

    /**
     * A root page has no content composition: Contao's own check refuses an article
     * under it, so a chain (page, then its article) is checked by the article module.
     */
    public function testArticleUnderProposedPageUnderRootNeedsTheArticleModuleOnly(): void
    {
        // Contao's own check does refuse an article on the root, admin or not
        $this->assertFalse($this->target(ArticleCreation::class)->canCreate(1, ['title' => 'A']));

        $this->assertTrue($this->target(ArticleCreation::class)->canCreateUnderProposal(1, ['title' => 'A']));

        $this->admin = true;

        $this->assertTrue($this->target(ArticleCreation::class)->canCreateUnderProposal(1, ['title' => 'A']));

        $this->admin = false;
        $this->deniedModules = ['article'];

        $this->assertFalse($this->target(ArticleCreation::class)->canCreateUnderProposal(1, ['title' => 'A']));
    }

    /**
     * The user's module rights: Contao's voter reads them off the BackendUser.
     */
    private function moduleVoter(): VoterInterface
    {
        return new readonly class($this->deniedModules) implements VoterInterface {
            /**
             * @param list<string> $denied
             */
            public function __construct(private array $denied)
            {
            }

            public function vote(TokenInterface $token, mixed $subject, array $attributes, Vote|null $vote = null): int
            {
                if ($attributes !== [ContaoCorePermissions::USER_CAN_ACCESS_MODULE]) {
                    return self::ACCESS_ABSTAIN;
                }

                return \in_array($subject, $this->denied, true) ? self::ACCESS_DENIED : self::ACCESS_GRANTED;
            }
        };
    }

    private function proposalService(): ProposalService
    {
        $framework = $this->createContaoFrameworkStub();

        return new ProposalService([$this->build(PageTarget::class)], $framework, new CreationService([], $framework, $this->createStub(Connection::class)));
    }

    private function fieldProposal(): McpProposalModel
    {
        return $this->createClassWithPropertiesStub(McpProposalModel::class, ['id' => 1,
            'user' => 3,
            'action' => 'update',
            'target_type' => 'page',
            'target_table' => 'tl_page',
            'target_id' => '2',
            'field' => 'pageTitle',
            'language' => '',
            'old_value' => 'Old',
            'new_value' => 'New',
            'status' => 'pending']);
    }

    /**
     * @param class-string<CreationTargetInterface> $class
     */
    private function target(string $class): CreationTargetInterface
    {
        return $this->build($class);
    }

    /**
     * A creation or a field proposal target, with Contao's own voters.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function build(string $class): object
    {
        $decisions = $this->createStub(AccessDecisionManagerInterface::class);
        $decisions
            ->method('decide')
            ->willReturnCallback(
                fn (mixed $token, array $attributes, mixed $subject = null): bool => match ($attributes[0]) {
                    'ROLE_ADMIN' => $this->admin,
                    ContaoCorePermissions::USER_CAN_ACCESS_MODULE => ! \in_array($subject, $this->deniedModules, true),
                    ContaoCorePermissions::USER_CAN_ACCESS_PAGE => \in_array((int) $subject, [...self::MOUNTED, self::NEW_PAGE], true),
                    ContaoCorePermissions::USER_CAN_EDIT_PAGE_HIERARCHY,
                    ContaoCorePermissions::USER_CAN_EDIT_ARTICLE_HIERARCHY => (int) $subject !== 4,
                    ContaoCorePermissions::USER_CAN_ACCESS_ELEMENT_TYPE => ! \in_array($subject, $this->deniedElements, true),
                    ContaoCorePermissions::USER_CAN_EDIT_PAGE => ! \in_array((int) $subject, $this->deniedEdit, true),
                    default => true,
                }
            )
        ;

        $connection = $this->createStub(Connection::class);
        $connection
            ->method('fetchOne')
            ->willReturnCallback(static fn (string $sql, array $params): string|false => self::PAGE_TYPES[(int) $params[0]] ?? false)
        ;

        $connection
            ->method('fetchAssociative')
            ->willReturnCallback(
                static function (string $sql, array $params): array|false {
                    $page = self::ARTICLES[(int) $params[0]] ?? null;

                    return $page === null ? false : ['id' => $page,
                        'type' => self::PAGE_TYPES[$page]];
                }
            )
        ;

        $connection
            ->method('fetchAllAssociative')
            ->willReturn([])
        ;

        $connection
            ->method('lastInsertId')
            ->willReturn((string) self::NEW_PAGE)
        ;

        $connection
            ->method('update')
            ->willReturnCallback(
                function (string $table, array $values, array $criteria): int {
                    if ($table === 'tl_page') {
                        $this->pageUpdates[] = [$values, $criteria];
                    }

                    return 1;
                }
            )
        ;

        $user = $this->createClassWithPropertiesStub(BackendUser::class, ['id' => 5,
            'alexf' => $this->alexf,
            'pagemounts' => self::MOUNTED]);

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken($user, 'contao_backend', ['ROLE_USER']));

        $pageRegistry = $this->createStub(PageRegistry::class);
        $pageRegistry
            ->method('supportsContentComposition')
            ->willReturnCallback(static fn (PageModel $page): bool => $page->type !== 'root')
        ;

        $pageAdapter = $this->createAdapterStub(['findById']);
        $pageAdapter
            ->method('findById')
            ->willReturnCallback(
                function (int $id): PageModel|null {
                    $type = self::PAGE_TYPES[$id] ?? null;

                    return $type === null ? null : $this->createClassWithPropertiesStub(PageModel::class, ['id' => $id,
                        'type' => $type,
                        'layout' => 1]);
                }
            )
        ;

        $layoutAdapter = $this->createAdapterStub(['findById']);
        $layoutAdapter
            ->method('findById')
            ->willReturn($this->createClassWithPropertiesStub(LayoutModel::class, ['modules' => serialize([['mod' => 0,
                'col' => 'main']])]))
        ;

        $framework = $this->createContaoFrameworkStub([PageModel::class => $pageAdapter,
            LayoutModel::class => $layoutAdapter]);

        $voters = [
            new ContentCompositionVoter($framework, $pageRegistry),
            new PagePermissionVoter($this->createContaoFrameworkStub(), $decisions, $connection),
            new ArticleContentVoter($decisions, $connection),
            new ContentElementTypeVoter($decisions),
            new DefaultDataContainerVoter(),
            $this->moduleVoter(),
            // Last: the field rights (alexf); the module rights are decided above
            new BackendAccessVoter($this->createContaoFrameworkStub()),
        ];

        $fields = ['page' => ['title', 'pageTitle'],
            'article' => ['title'],
            'content' => ['text']];

        $targetFramework = $this->createContaoFrameworkStub(
            [System::class => new Adapter(System::class),
                Input::class => new Adapter(Input::class),
                Config::class => new Adapter(Config::class)],
            [DcaLoader::class => $this->createStub(DcaLoader::class),
                Versions::class => $this->createStub(Versions::class)],
        );

        // The existing pages, for a field proposal
        $reader = $this->createStub(ContentReader::class);
        $reader
            ->method('page')
            ->willReturnCallback(static fn (int $id): array|null => isset(self::PAGE_TYPES[$id]) ? ['id' => $id,
                'pid' => $id === 1 ? 0 : 1,
                'type' => self::PAGE_TYPES[$id],
                'pageTitle' => 'Old'] : null)
        ;

        return new $class($reader, new Permissions($voters, $tokenStorage), $targetFramework, $connection, $this->createStub(CacheTagManager::class), $fields);
    }
}
