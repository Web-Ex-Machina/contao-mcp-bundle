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

use Contao\CoreBundle\Security\DataContainer\ReadAction;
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
