<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\EventListener;

use Contao\BackendUser;
use Contao\CoreBundle\Event\MenuEvent;
use Contao\System;
use Contao\TestCase\ContaoTestCase;
use Knp\Menu\ItemInterface;
use Knp\Menu\MenuFactory;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use WebExMachina\McpBundle\EventListener\BackendMenuListener;

final class BackendMenuListenerTest extends ContaoTestCase
{
    public function testReviewerSeesProposalsOnly(): void
    {
        $tree = $this->menu(['review']);

        $this->assertSame(['contao_mcp_proposals'], array_keys($tree->getChild('mcp')?->getChildren() ?? []));
    }

    public function testAdminSeesBoth(): void
    {
        $tree = $this->menu([], true);

        $this->assertSame(['contao_mcp_proposals', 'contao_mcp_tokens'], array_keys($tree->getChild('mcp')?->getChildren() ?? []));
    }

    public function testNoGroupWithoutPermission(): void
    {
        $this->assertNull($this->menu([])->getChild('mcp'));
    }

    /**
     * @param list<string> $mcp
     */
    private function menu(array $mcp, bool $admin = false): ItemInterface
    {
        $user = $this->createClassWithPropertiesStub(BackendUser::class, ['admin' => $admin]);
        $user
            ->method('hasAccess')
            ->willReturnCallback(static fn (string $f, string $a): bool => $a === 'mcp' && \in_array($f, $mcp, true))
        ;

        $security = $this->createStub(Security::class);
        $security
            ->method('getUser')
            ->willReturn($user)
        ;

        $factory = new MenuFactory();
        $tree = $factory->createItem('mainMenu');

        $listener = new BackendMenuListener($security, new RequestStack(), $this->createContaoFrameworkStub([System::class => $this->createAdapterStub(['loadLanguageFile'])]));
        $listener(new MenuEvent($factory, $tree));

        return $tree;
    }
}
