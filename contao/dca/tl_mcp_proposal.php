<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

use Contao\DC_Table;

// Storage only: proposals are reviewed on the "Proposals" screen, not with the
// DCA editor.
$GLOBALS['TL_DCA']['tl_mcp_proposal'] = [
    'config' => [
        'dataContainer' => DC_Table::class,
        'closed' => true,
        'notEditable' => true,
        'notCopyable' => true,
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'user' => 'index',
                'status' => 'index',
                'target_type,target_id' => 'index',
                'parent_proposal' => 'index',
            ],
        ],
    ],
    'fields' => [
        'id' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'autoincrement' => true,
            ],
        ],
        'tstamp' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
        'token' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
        'user' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
        'target_type' => [
            'sql' => [
                'type' => 'string',
                'length' => 32,
                'default' => '',
            ],
        ],
        'target_table' => [
            'sql' => [
                'type' => 'string',
                'length' => 64,
                'default' => '',
            ],
        ],
        'target_id' => [
            'sql' => [
                'type' => 'string',
                'length' => 36,
                'default' => '',
            ],
        ],
        'field' => [
            'sql' => [
                'type' => 'string',
                'length' => 64,
                'default' => '',
            ],
        ],
        'language' => [
            'sql' => [
                'type' => 'string',
                'length' => 5,
                'default' => '',
            ],
        ],
        'old_value' => [
            'sql' => [
                'type' => 'text',
                'length' => 16777215,
                'notnull' => false,
            ],
        ],
        'new_value' => [
            'sql' => [
                'type' => 'text',
                'length' => 16777215,
                'notnull' => false,
            ],
        ],
        'reason' => [
            'sql' => [
                'type' => 'text',
                'notnull' => false,
            ],
        ],
        'status' => [
            'sql' => [
                'type' => 'string',
                'length' => 16,
                'default' => 'pending',
            ],
        ],
        'action' => [
            'sql' => [
                'type' => 'string',
                'length' => 8,
                'default' => 'update',
            ],
        ],
        'parent_proposal' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
        'created_id' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
        'reviewed_by' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
        'reviewed_at' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
    ],
];
