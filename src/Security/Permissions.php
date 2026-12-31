<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Security;

use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\CreateAction;
use Contao\CoreBundle\Security\DataContainer\ReadAction;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Strategy\PriorityStrategy;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Asks Contao's own voters, for the user logged in by UserContext.
 *
 * Contao only applies its "priority" strategy inside its firewalls. The CLI and
 * the /mcp route have none, and with Symfony's default "affirmative" strategy the
 * catch-all DefaultDataContainerVoter would grant everything. So the voters are
 * asked here with the priority strategy, as in the back office.
 */
class Permissions
{
    private readonly AccessDecisionManager $decisionManager;

    /**
     * @param iterable<VoterInterface> $voters
     */
    public function __construct(
        #[AutowireIterator('security.voter')]
        iterable $voters,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
        $this->decisionManager = new AccessDecisionManager($voters, new PriorityStrategy());
    }

    /**
     * @param array<string, mixed> $row
     */
    public function canRead(string $table, array $row): bool
    {
        return $this->isGranted(ContaoCorePermissions::DC_PREFIX . $table, new ReadAction($table, $row));
    }

    /**
     * Without $newValue (null) whether the field may be edited at all: the voters
     * then check the edit right of the record. With it, whether the field may be
     * changed to that value. Contao's voters skip their edit checks (the page chmod
     * among them) when the new value is the current one, so a write passes the value
     * it writes.
     *
     * @param array<string, mixed> $row
     */
    public function canEdit(string $table, array $row, string $field, mixed $newValue = null): bool
    {
        $action = $newValue === null ? new UpdateAction($table, $row) : new UpdateAction($table, $row, [$field => $newValue]);

        return $this->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $table . '::' . $field)
            && $this->isGranted(ContaoCorePermissions::DC_PREFIX . $table, $action);
    }

    /**
     * @param array<string, mixed> $row the record to create, with at least its parent
     */
    public function canCreate(string $table, array $row): bool
    {
        return $this->isGranted(ContaoCorePermissions::DC_PREFIX . $table, new CreateAction($table, $row));
    }

    /**
     * Back office module, e.g. "article".
     */
    public function canAccessModule(string $module): bool
    {
        return $this->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, $module);
    }

    /**
     * Content element type, e.g. "text".
     */
    public function canAccessElementType(string $type): bool
    {
        return $this->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_ELEMENT_TYPE, $type);
    }

    public function canAccessPath(string $path): bool
    {
        return $this->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_PATH, $path);
    }

    /**
     * File meta data is edited with the file properties, which needs the
     * "edit/rename" right.
     */
    public function canEditFile(string $path): bool
    {
        return $this->canAccessPath($path)
            && $this->isGranted(ContaoCorePermissions::USER_CAN_RENAME_FILE, $path)
            && $this->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_files::meta');
    }

    private function isGranted(string $attribute, mixed $subject = null): bool
    {
        $token = $this->tokenStorage->getToken();

        return $token instanceof TokenInterface && $this->decisionManager->decide($token, [$attribute], $subject);
    }
}
