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

$GLOBALS['TL_DCA']['tl_user']['fields']['mcp'] = [
    'exclude' => true,
    'inputType' => 'checkbox',
    'options' => ['use', 'review'],
    'reference' => &$GLOBALS['TL_LANG']['tl_user']['mcp_options'],
    'eval' => ['multiple' => true],
    'sql' => ['type' => 'blob',
        'notnull' => false],
];

PaletteManipulator::create()
    ->addLegend('mcp_legend', 'cud_legend', PaletteManipulator::POSITION_AFTER)
    ->addField('mcp', 'mcp_legend', PaletteManipulator::POSITION_APPEND)
    ->applyToPalette('extend', 'tl_user')
    ->applyToPalette('custom', 'tl_user')
;
