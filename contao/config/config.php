<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

use WebExMachina\McpBundle\Model\McpProposalModel;
use WebExMachina\McpBundle\Model\McpTokenModel;

// Models
$GLOBALS['TL_MODELS']['tl_mcp_token'] = McpTokenModel::class;
$GLOBALS['TL_MODELS']['tl_mcp_proposal'] = McpProposalModel::class;

// Merge the "mcp" permission of user groups into their users
$GLOBALS['TL_PERMISSIONS'][] = 'mcp';
