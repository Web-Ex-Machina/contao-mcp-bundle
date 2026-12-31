<?php

declare(strict_types=1);

/*
 * MCP Bundle for Contao Open Source CMS
 * @author     Web Ex Machina
 *
 * @see        https://github.com/Web-Ex-Machina/contao-mcp-bundle/
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache 2.0
 */

namespace WebExMachina\McpBundle\Tests\Proposal;

use Contao\CoreBundle\Cache\CacheTagManager;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DcaLoader;
use Contao\System;
use Contao\TestCase\ContaoTestCase;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use WebExMachina\McpBundle\Content\ContentReader;
use WebExMachina\McpBundle\Proposal\Target\FileTarget;
use WebExMachina\McpBundle\Proposal\Target\PageTarget;
use WebExMachina\McpBundle\Security\Permissions;

final class TargetApplyTest extends ContaoTestCase
{
    public static string $callbackSeen = '';

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_DCA']);
        self::$callbackSeen = '';
        parent::tearDown();
    }

    /**
     * The value and its version are written together: a value without its proposal
     * marked approved would turn into a conflict on the next try.
     */
    public function testApplyRollsBackWhenTheVersionFails(): void
    {
        $versions = $this->createStub(Versions::class);
        $versions
            ->method('create')
            ->willThrowException(new \RuntimeException('no request'))
        ;

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('beginTransaction')
        ;

        $connection
            ->expects($this->once())
            ->method('rollBack')
        ;

        $connection
            ->expects($this->never())
            ->method('commit')
        ;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('no request');

        $this->pageTarget($versions, $connection, $this->createStub(CacheTagManager::class))->apply('10', 'pageTitle', '', 'New title');
    }

    public function testApplyWritesAndCreatesVersion(): void
    {
        $versions = $this->createMock(Versions::class);
        $versions
            ->expects($this->once())
            ->method('initialize')
        ;

        $versions
            ->expects($this->once())
            ->method('create')
        ;

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('update')
            ->with(
                'tl_page',
                $this->callback(static fn (array $data): bool => $data['pageTitle'] === 'New title' && $data['tstamp'] > 0),
                ['id' => 10]
            )
        ;

        $tags = $this->createMock(CacheTagManager::class);
        $tags
            ->expects($this->once())
            ->method('invalidateTags')
            ->with(['contao.db.tl_page.10'])
        ;

        $this->pageTarget($versions, $connection, $tags)->apply('10', 'pageTitle', '', 'New title');
    }

    public function testApplyRunsSaveCallbacks(): void
    {
        $GLOBALS['TL_DCA']['tl_page']['fields']['pageTitle']['save_callback'] = [
            static function (string $value, $dc): string {
                self::$callbackSeen = $dc->table . '.' . $dc->id . '.' . $dc->field;

                return strtoupper($value);
            },
        ];

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('update')
            ->with(
                'tl_page',
                $this->callback(
                    function (array $data): bool {
                        $this->assertSame('NEW TITLE', $data['pageTitle']);

                        return true;
                    }
                ),
                ['id' => 10]
            )
        ;

        $this->pageTarget($this->createStub(Versions::class), $connection, $this->createStub(CacheTagManager::class))->apply('10', 'pageTitle', '', 'New title');

        $this->assertSame('tl_page.10.pageTitle', self::$callbackSeen);
    }

    public function testApplyKeepsOtherLanguages(): void
    {
        $reader = $this->createStub(ContentReader::class);
        $reader
            ->method('file')
            ->willReturn(['id' => 5,
                'uuid' => 'u',
                'path' => 'files/a.jpg',
                'meta' => serialize(['fr' => ['title' => 'Titre',
                    'alt' => 'Texte',
                    'caption' => 'Légende']])])
        ;

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('update')
            ->with(
                'tl_files',
                $this->callback(
                    static function (array $data): bool {
                        self::assertSame([
                            'fr' => ['title' => 'Titre',
                                'alt' => 'Texte',
                                'caption' => 'Légende'],
                            'en' => ['alt' => 'A cat'],
                        ], unserialize($data['meta']));

                        return true;
                    }
                ),
                ['id' => 5]
            )
        ;

        $target = new FileTarget($reader, $this->createStub(Permissions::class), $this->framework($this->createStub(Versions::class)), $connection, $this->createStub(CacheTagManager::class), []);
        $target->apply('u', 'alt', 'en', 'A cat');
    }

    private function pageTarget(Versions $versions, Connection $connection, CacheTagManager $tags): PageTarget
    {
        $reader = $this->createStub(ContentReader::class);
        $reader
            ->method('page')
            ->willReturn(['id' => 10,
                'pid' => 1,
                'pageTitle' => 'Old title'])
        ;

        return new PageTarget($reader, $this->createStub(Permissions::class), $this->framework($versions), $connection, $tags, []);
    }

    private function framework(Versions $versions): ContaoFramework
    {
        return $this->createContaoFrameworkStub(
            [System::class => new Adapter(System::class)],
            [Versions::class => $versions,
                DcaLoader::class => $this->createStub(DcaLoader::class)],
        );
    }
}
