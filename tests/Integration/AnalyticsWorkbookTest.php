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
use lindemannrock\shortlinkmanager\controllers\AnalyticsController;
use lindemannrock\shortlinkmanager\records\AnalyticsRecord;
use lindemannrock\shortlinkmanager\ShortLinkManager;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/**
 * @since 5.31.0
 */
final class AnalyticsWorkbookTest extends TestCase
{
    public function testLinkAndVersionTextSurvivesDownload(): void
    {
        $this->actingAs(new \craft\elements\User(['admin' => true]));
        $code = (string)random_int(10000000, 99999999);
        $link = $this->seedShortLink(['code' => $code]);
        $record = new AnalyticsRecord();
        $record->linkId = $link->id;
        $record->siteId = $link->siteId;
        $record->browserVersion = '123.0';
        $record->osVersion = '12.00';
        $record->destinationUrl = $link->destinationUrl;
        self::assertTrue($record->save(false));
        try {
            $rows = $this->download(
                ['linkId' => $link->id],
                static fn() => (new AnalyticsController('analytics', ShortLinkManager::$plugin))->actionExport(),
            );
            self::assertCount(2, $rows);
            self::assertSame($code, $rows[1][1]);
            self::assertSame($link->destinationUrl, $rows[1][6]);
            self::assertSame('12.00', $rows[1][12]);
            self::assertSame('123.0', $rows[1][14]);
        } finally {
            $record->delete();
        }
    }

    private function download(array $params, callable $action): array
    {
        $app = Craft::$app;
        $request = $app->getRequest();
        $response = $app->getResponse();
        $post = new class() extends Request {
            public function getIsPost(): bool
            {
                return true;
            }
        };
        $post->setBodyParams($params + ['format' => 'xlsx', 'dateRange' => 'all']);
        try {
            $app->set('request', $post);
            $app->set('response', new Response());
            $bytes = $action()->content;
        } finally {
            $app->set('request', $request);
            $app->set('response', $response);
        }

        $path = $this->createTrackedTempDirectory('workbook-') . '/export.xlsx';
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $book = (new Xlsx())->load($path);
        try {
            return $book->getActiveSheet()->toArray(null, false, false);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
