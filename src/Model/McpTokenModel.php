<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Model;

use Contao\Model;

/**
 * @property int      $id
 * @property int      $pid
 * @property int      $tstamp
 * @property string   $name
 * @property string   $token_hash
 * @property string   $token_prefix
 * @property string   $scopes
 * @property int|null $expires_at
 * @property int      $last_used_at
 */
class McpTokenModel extends Model
{
    protected static $strTable = 'tl_mcp_token';
}
