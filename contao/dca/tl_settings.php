<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

use Contao\CoreBundle\DataContainer\PaletteManipulator;

$GLOBALS['TL_DCA']['tl_settings']['fields']['mcpHttpEnabled'] = [
    'inputType' => 'checkbox',
    'eval' => [
        'tl_class' => 'clr',
    ],
];

PaletteManipulator::create()
    ->addLegend('mcp_legend', 'chmod_legend', PaletteManipulator::POSITION_AFTER)
    ->addField('mcpHttpEnabled', 'mcp_legend', PaletteManipulator::POSITION_APPEND)
    ->applyToPalette('default', 'tl_settings')
;
