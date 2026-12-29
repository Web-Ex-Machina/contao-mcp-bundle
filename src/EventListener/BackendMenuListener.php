<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\EventListener;

use Contao\BackendUser;
use Contao\CoreBundle\Event\ContaoCoreEvents;
use Contao\CoreBundle\Event\MenuEvent;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\System;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use WebExMachina\McpBundle\Controller\Backend\ProposalsController;
use WebExMachina\McpBundle\Controller\Backend\TokensController;
use WebExMachina\McpBundle\Security\McpAccess;

#[AsEventListener(ContaoCoreEvents::BACKEND_MENU_BUILD, priority: -255)]
final readonly class BackendMenuListener
{
    public function __construct(
        private Security $security,
        private RequestStack $requestStack,
        private ContaoFramework $framework,
    ) {
    }

    public function __invoke(MenuEvent $event): void
    {
        $tree = $event->getTree();
        $user = $this->security->getUser();

        if ($tree->getName() !== 'mainMenu' || ! $user instanceof BackendUser) {
            return;
        }

        $items = array_filter([
            ProposalsController::ROUTE => McpAccess::canReview($user) ? 'proposals' : null,
            TokensController::ROUTE => McpAccess::canUse($user) ? 'tokens' : null,
        ]);

        if ($items === []) {
            return;
        }

        $this->framework->getAdapter(System::class)->loadLanguageFile('mcp');
        $route = $this->requestStack->getCurrentRequest()?->attributes->get('_route');
        $factory = $event->getFactory();

        $group = $factory
            ->createItem('mcp')
            ->setLabel($GLOBALS['TL_LANG']['MCP']['menu'] ?? 'MCP')
            ->setUri('#')
            ->setLinkAttribute('class', 'group-mcp')
            ->setChildrenAttribute('id', 'mcp')
        ;

        foreach ($items as $name => $key) {
            $group->addChild(
                $factory
                    ->createItem($name, ['route' => $name])
                    ->setLabel($GLOBALS['TL_LANG']['MCP'][$key] ?? $key)
                    ->setLinkAttribute('title', $GLOBALS['TL_LANG']['MCP'][$key . '_title'] ?? '')
                    ->setCurrent($route === $name),
            );
        }

        $tree->addChild($group);
    }
}
