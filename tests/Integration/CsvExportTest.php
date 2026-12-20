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
use lindemannrock\shortlinkmanager\ShortLinkManager;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * @since 5.31.0
 */
final class CsvExportTest extends TestCase
{
    #[TestWith([false])]
    #[TestWith([true])]
    public function testExportCombinesGlobalAndLocalizedSwitches(bool $global): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $link = $this->shortLinks->createShortLink([
            'siteId' => $sites[0],
            'url' => 'https://example.org/original',
            'enabled' => $global,
        ]);
        self::assertInstanceOf(ShortLink::class, $link);
        $this->trackShortLinkForCleanup($link);

        if (isset($sites[1])) {
            $sibling = ShortLink::find()->id($link->id)->siteId($sites[1])->status(null)->one();
            self::assertInstanceOf(ShortLink::class, $sibling);
            $sibling->setEnabledForSite(false);
            $sibling->destinationUrl = 'https://example.org/local';
            self::assertTrue($this->shortLinks->saveShortLink($sibling));
        }

        $rows = $this->exportRows();
        foreach ($sites as $siteId) {
            $local = $siteId !== ($sites[1] ?? null);
            $fresh = ShortLink::find()->id($link->id)->siteId($siteId)->status(null)->one();
            self::assertInstanceOf(ShortLink::class, $fresh);
            self::assertSame($global, $fresh->enabled);
            self::assertSame($local, $fresh->getEnabledForSite());
            $row = $rows[$link->code][$siteId];
            self::assertSame($fresh->destinationUrl, $row['destinationUrl']);
            self::assertSame($global && $local ? '1' : '0', $row['enabled']);
        }
    }

    public function testExportKeepsScheduledAndExpiredSwitchesOn(): void
    {
        $scheduled = $this->seedShortLink();
        $scheduled->postDate = new \DateTime('+1 day');
        $expired = $this->seedShortLink();
        $expired->postDate = new \DateTime('-2 days');
        $expired->dateExpired = new \DateTime('-1 day');
        self::assertTrue($this->shortLinks->saveShortLink($scheduled));
        self::assertTrue($this->shortLinks->saveShortLink($expired));
        self::assertSame(ShortLink::STATUS_PENDING, $scheduled->getStatus());
        self::assertSame(ShortLink::STATUS_EXPIRED, $expired->getStatus());

        $rows = $this->exportRows();
        foreach ([$scheduled, $expired] as $link) {
            $row = $rows[$link->code][$link->siteId];
            self::assertSame('1', $row['enabled']);
            self::assertNotEmpty($row['postDate']);
            self::assertSame($link === $scheduled, $row['dateExpired'] === '');
        }
    }

    private function exportRows(): array
    {
        $this->actingAs(Craft::$app->getUsers()->getUserById(1));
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
            $csv = (new ImportExportController('import-export', ShortLinkManager::$plugin))->actionExport()->content;
        } finally {
            $app->set('request', $request);
            $app->set('response', $response);
        }

        $lines = array_map('str_getcsv', explode("\n", rtrim($csv)));
        $headers = array_shift($lines);
        self::assertSame('enabled', $headers[7]);
        $rows = [];
        foreach ($lines as $line) {
            $row = array_combine($headers, $line);
            $rows[$row['code']][$row['siteId']] = $row;
        }
        return $rows;
    }
}
