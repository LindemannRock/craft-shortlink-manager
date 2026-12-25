<?php
/**
 * LindemannRock ShortLink Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\shortlinkmanager\tests\Integration;

use Craft;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\shortlinkmanager\controllers\ImportExportController;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\services\TaxonomyService;
use lindemannrock\shortlinkmanager\ShortLinkManager;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * @since 5.31.0
 */
final class FolderLabelTest extends TestCase
{
    public static function consumers(): array
    {
        return [['sources'], ['table'], ['csv']];
    }

    #[DataProvider('consumers')]
    public function testFolderLabelsReuseAvailableNamesAndFetchOnlyMissingGroups(string $consumer): void
    {
        $this->actingAs(Craft::$app->getUsers()->getUserById(1));
        $plugin = ShortLinkManager::$plugin;
        $previous = $plugin->taxonomy;
        $taxonomy = new TaxonomyService();
        $prefix = bin2hex(random_bytes(6));
        $folders = [];
        $names = [];
        $links = [];
        $ids = [];
        try {
            foreach (['A', 'B', 'C'] as $suffix) {
                $name = "$prefix $suffix & <b>, \"test\"";
                $folders[] = $taxonomy->getOrCreateFolderByName($name);
                $names[] = $name;
            }
            foreach ([0, 1, 1, 2, null] as $i) {
                $link = $this->seedShortLink();
                $link->folderId = $folders[$i] ?? null;
                self::assertTrue($this->shortLinks->saveShortLink($link));
                $ids[] = $link->id;
                $links[$link->code] = $names[$i] ?? null;
            }

            $service = new TaxonomyService();
            $plugin->set('taxonomy', $service);
            self::assertSame($names[0], $service->getFolderNameById($folders[0]));
            $query = ShortLink::find()->id($ids);
            $this->assertFolderReads(0, static function() use ($query) {
                self::assertCount(5, (clone $query)->all());
                $page = clone $query;
                (new ReflectionMethod(ShortLink::class, 'prepElementQueryForTableAttribute'))->invoke(null, $page, 'linkType');
                self::assertCount(5, (new ReflectionMethod(ShortLink::class, 'indexElements'))->invoke(null, $page, '*'));
            });

            if ($consumer === 'sources') {
                $service->getFoldersForIndex();
            }
            $render = function() use ($query, $consumer, $links) {
                if ($consumer === 'csv') {
                    $rows = array_map(
                        static fn(string $line): array => str_getcsv($line, escape: '\\'),
                        explode("\n", rtrim($this->export())),
                    );
                    $headers = array_shift($rows);
                    self::assertSame('folder', $headers[10]);
                    $values = array_column($rows, 10, 0);
                    foreach ($links as $code => $name) {
                        self::assertSame($name ?? '', $values[$code]);
                    }
                    return;
                }

                $page = clone $query;
                (new ReflectionMethod(ShortLink::class, 'prepElementQueryForTableAttribute'))->invoke(null, $page, 'folder');
                $elements = (new ReflectionMethod(ShortLink::class, 'indexElements'))->invoke(null, $page, '*');
                self::assertCount(5, $elements);
                foreach ($elements as $link) {
                    $html = $link->getAttributeHtml('folder');
                    self::assertSame($html, $link->getTableAttributeHtml('folder'));
                    self::assertSame($links[$link->code], $link->getFolder());
                    self::assertStringContainsString($link->folderId ? '&lt;b&gt;' : '—', $html);
                }
            };
            $this->assertFolderReads($consumer === 'sources' ? 0 : 1, $render);
            $this->assertFolderReads(0, $render);

            $folder = $service->getFolderById($folders[1]);
            self::assertNotNull($folder);
            self::assertTrue($service->saveFolder($folder, "$prefix renamed"));
            self::assertSame("$prefix renamed", $service->getFolderNameById($folder->id));
            self::assertSame(1, $service->deleteFoldersByIds([$folder->id]));
            $this->assertFolderReads(1, static function() use ($service, $folder) {
                self::assertNull($service->getFolderNameById($folder->id));
                self::assertNull($service->getFolderNameById($folder->id));
            });
        } finally {
            $plugin->set('taxonomy', $previous);
            $taxonomy->deleteFoldersByIds($folders);
        }
    }

    public function testBatchesCountOnlyDistinctUncachedIdsIncludingDeletedFolders(): void
    {
        $writer = new TaxonomyService();
        $reader = new TaxonomyService();
        $prefix = bin2hex(random_bytes(6));
        $ids = [];
        try {
            for ($i = 0; $i < 252; $i++) {
                $ids[] = $writer->getOrCreateFolderByName("$prefix $i");
            }
            self::assertSame("$prefix 0", $reader->getFolderNameById($ids[0]));
            self::assertSame(1, $writer->deleteFoldersByIds([$ids[251]]));
            $this->assertFolderReads(2, static function() use ($reader, $ids, $prefix) {
                $reader->primeFolderNames([...$ids, null, ...$ids]);
                foreach ($ids as $i => $id) {
                    self::assertSame($i === 251 ? null : "$prefix $i", $reader->getFolderNameById($id));
                }
            });
            $this->assertFolderReads(0, static function() use ($reader, $ids) {
                $reader->primeFolderNames($ids);
            });
        } finally {
            $writer->deleteFoldersByIds($ids);
        }
    }

    private function export(): string
    {
        $app = Craft::$app;
        $request = $app->getRequest();
        $response = $app->getResponse();
        try {
            $app->set('request', new class() extends Request {
                public function getIsPost(): bool
                {
                    return true;
                }
            });
            $app->set('response', new Response());
            return (new ImportExportController('import-export', ShortLinkManager::$plugin))->actionExport()->content;
        } finally {
            $app->set('request', $request);
            $app->set('response', $response);
        }
    }

    private function assertFolderReads(int $expected, callable $operation): void
    {
        $pdo = Craft::$app->getDb()->pdo;
        $previous = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
        $counts = (object)['reads' => 0];
        try {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FolderLabelStatement::class, [$counts]]);
            $operation();
            self::assertSame($expected, $counts->reads);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previous);
        }
    }
}

/**
 * @since 5.31.0
 */
final class FolderLabelStatement extends PDOStatement
{
    protected function __construct(private readonly object $counts)
    {
    }

    public function execute(?array $params = null): bool
    {
        if (str_starts_with($this->queryString, 'SELECT') && str_contains($this->queryString, 'shortlinkmanager_folders')) {
            $this->counts->reads++;
        }

        return parent::execute($params);
    }
}
