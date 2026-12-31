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
 * @property int         $id
 * @property int         $tstamp
 * @property int         $token
 * @property int         $user
 * @property string      $target_type
 * @property string      $target_table
 * @property string      $target_id
 * @property string      $field
 * @property string      $language
 * @property string      $old_value
 * @property string      $new_value
 * @property string|null $reason
 * @property string      $status
 * @property int         $reviewed_by
 * @property int         $reviewed_at
 * @property string      $action
 * @property int         $parent_proposal
 * @property int         $created_id
 */
class McpProposalModel extends Model
{
    protected static $strTable = 'tl_mcp_proposal';
}
