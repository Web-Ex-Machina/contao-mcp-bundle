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
use Contao\CoreBundle\Security\DataContainer\ReadAction;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Asks Contao's own voters, for the user logged in by UserContext.
 */
class Permissions
{
    public function __construct(private readonly AuthorizationCheckerInterface $authorizationChecker)
    {
    }

    /**
     * @param array<string, mixed> $row
     */
    public function canRead(string $table, array $row): bool
    {
        return $this->authorizationChecker->isGranted(ContaoCorePermissions::DC_PREFIX . $table, new ReadAction($table, $row));
    }

    /**
     * @param array<string, mixed> $row
     */
    public function canEdit(string $table, array $row, string $field): bool
    {
        return $this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, $table . '::' . $field)
            && $this->authorizationChecker->isGranted(ContaoCorePermissions::DC_PREFIX . $table, new UpdateAction($table, $row, [$field => $row[$field] ?? null]));
    }

    public function canAccessPath(string $path): bool
    {
        return $this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_PATH, $path);
    }

    /**
     * File meta data is edited with the file properties, which needs the
     * "edit/rename" right.
     */
    public function canEditFile(string $path): bool
    {
        return $this->canAccessPath($path)
            && $this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_RENAME_FILE, $path)
            && $this->authorizationChecker->isGranted(ContaoCorePermissions::USER_CAN_EDIT_FIELD_OF_TABLE, 'tl_files::meta');
    }
}
