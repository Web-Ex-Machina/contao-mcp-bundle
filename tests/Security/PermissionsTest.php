<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Security;

use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\CreateAction;
use Contao\CoreBundle\Security\DataContainer\ReadAction;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use WebExMachina\McpBundle\Security\Permissions;

final class PermissionsTest extends TestCase
{
    /**
     * Outside Contao's firewalls (CLI, /mcp) Symfony's default "affirmative" strategy
     * lets Contao's catch-all DefaultDataContainerVoter grant everything. The back
     * office uses "priority": the first voter that decides wins.
     */
    public function testUsesPriorityStrategyLikeTheBackOffice(): void
    {
        $permissions = new Permissions([$this->voter(VoterInterface::ACCESS_DENIED), $this->voter(VoterInterface::ACCESS_GRANTED)], $this->tokenStorage());

        $this->assertFalse($permissions->canRead('tl_page', ['id' => 2]));
    }

    public function testGrantsWhenNoVoterDenies(): void
    {
        $permissions = new Permissions([$this->voter(VoterInterface::ACCESS_ABSTAIN), $this->voter(VoterInterface::ACCESS_GRANTED)], $this->tokenStorage());

        $this->assertTrue($permissions->canRead('tl_page', ['id' => 3]));
    }

    public function testDeniesWithoutLoggedInUser(): void
    {
        $permissions = new Permissions([$this->voter(VoterInterface::ACCESS_GRANTED)], new TokenStorage());

        $this->assertFalse($permissions->canRead('tl_page', ['id' => 3]));
    }

    public function testCanCreateAsksCreateActionWithPriority(): void
    {
        $permissions = new Permissions([$this->createVoter(VoterInterface::ACCESS_DENIED), $this->createVoter(VoterInterface::ACCESS_GRANTED)], $this->tokenStorage());

        $this->assertFalse($permissions->canCreate('tl_page', ['pid' => 2,
            'type' => 'regular']));
    }

    public function testCanCreatePassesTableAndRow(): void
    {
        $captured = [];
        $voter = new class($captured) implements VoterInterface {
            /**
             * @param array<int, mixed> $captured
             */
            public function __construct(private array &$captured)
            {
            }

            public function vote(TokenInterface $token, mixed $subject, array $attributes, Vote|null $vote = null): int
            {
                $this->captured = [$attributes, $subject];

                return self::ACCESS_GRANTED;
            }
        };

        $this->assertTrue((new Permissions([$voter], $this->tokenStorage()))->canCreate('tl_article', ['pid' => 10]));

        $this->assertSame(['contao_dc.tl_article'], $captured[0]);
        $this->assertInstanceOf(CreateAction::class, $captured[1]);
        $this->assertSame('tl_article', $captured[1]->getDataSource());
        $this->assertSame(['pid' => 10], $captured[1]->getNew());
    }

    /**
     * Contao's voters skip their edit checks when nothing changes: a write passes the
     * value it writes.
     */
    public function testCanEditPassesTheNewValueWhenGiven(): void
    {
        $captured = [];
        $voter = new class($captured) implements VoterInterface {
            /**
             * @param array<int, mixed> $captured
             */
            public function __construct(private array &$captured)
            {
            }

            public function vote(TokenInterface $token, mixed $subject, array $attributes, Vote|null $vote = null): int
            {
                if ($subject instanceof UpdateAction) {
                    $this->captured[] = $subject->getNew();
                }

                return self::ACCESS_GRANTED;
            }
        };

        $permissions = new Permissions([$voter], $this->tokenStorage());
        $row = ['id' => 2,
            'pid' => 1,
            'published' => 0];

        $this->assertTrue($permissions->canEdit('tl_page', $row, 'published'));
        $this->assertTrue($permissions->canEdit('tl_page', $row, 'published', 1));
        $this->assertTrue($permissions->canEdit('tl_page', $row, 'published', null));

        $this->assertSame([['published' => 0], ['published' => 1], ['published' => null]], $captured);
    }

    public function testModuleAndElementTypeAskContaoAttributes(): void
    {
        $voter = new class() implements VoterInterface {
            public function vote(TokenInterface $token, mixed $subject, array $attributes, Vote|null $vote = null): int
            {
                return match ([$attributes[0], $subject]) {
                    [ContaoCorePermissions::USER_CAN_ACCESS_MODULE, 'article'],
                    [ContaoCorePermissions::USER_CAN_ACCESS_ELEMENT_TYPE, 'text'] => self::ACCESS_GRANTED,
                    default => self::ACCESS_DENIED,
                };
            }
        };

        $permissions = new Permissions([$voter], $this->tokenStorage());

        $this->assertTrue($permissions->canAccessModule('article'));
        $this->assertFalse($permissions->canAccessModule('news'));
        $this->assertTrue($permissions->canAccessElementType('text'));
        $this->assertFalse($permissions->canAccessElementType('html'));
    }

    private function createVoter(int $result): VoterInterface
    {
        return new readonly class($result) implements VoterInterface {
            public function __construct(private int $result)
            {
            }

            public function vote(TokenInterface $token, mixed $subject, array $attributes, Vote|null $vote = null): int
            {
                return $subject instanceof CreateAction ? $this->result : self::ACCESS_ABSTAIN;
            }
        };
    }

    private function tokenStorage(): TokenStorage
    {
        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new InMemoryUser('jane', null, ['ROLE_USER']), 'contao_backend', ['ROLE_USER']));

        return $storage;
    }

    private function voter(int $result): VoterInterface
    {
        return new readonly class($result) implements VoterInterface {
            public function __construct(private int $result)
            {
            }

            public function vote(TokenInterface $token, mixed $subject, array $attributes, Vote|null $vote = null): int
            {
                return $subject instanceof ReadAction ? $this->result : self::ACCESS_ABSTAIN;
            }
        };
    }
}
