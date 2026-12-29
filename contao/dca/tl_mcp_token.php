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

// Storage only: tokens are managed on the "My tokens" screen, not with the DCA editor.
$GLOBALS['TL_DCA']['tl_mcp_token'] = [
    'config' => [
        'dataContainer' => DC_Table::class,
        'ptable' => 'tl_user',
        'closed' => true,
        'notEditable' => true,
        'notCopyable' => true,
        'sql' => [
            'keys' => [
                'id' => 'primary',
                'pid' => 'index',
                'token_hash' => 'unique',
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
        'pid' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
        'tstamp' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
        'name' => [
            'sql' => [
                'type' => 'string',
                'length' => 255,
                'default' => '',
            ],
        ],
        'token_hash' => [
            'sql' => [
                'type' => 'string',
                'length' => 64,
                'fixed' => true,
                'default' => '',
            ],
        ],
        'token_prefix' => [
            'sql' => [
                'type' => 'string',
                'length' => 8,
                'fixed' => true,
                'default' => '',
            ],
        ],
        'scopes' => [
            'sql' => [
                'type' => 'blob',
                'notnull' => false,
            ],
        ],
        'expires_at' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'notnull' => false,
            ],
        ],
        'last_used_at' => [
            'sql' => [
                'type' => 'integer',
                'unsigned' => true,
                'default' => 0,
            ],
        ],
    ],
];
