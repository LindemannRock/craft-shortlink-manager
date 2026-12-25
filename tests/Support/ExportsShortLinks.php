<?php
/**
 * LindemannRock ShortLink Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\shortlinkmanager\tests\Support;

use Craft;
use craft\elements\User;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\shortlinkmanager\controllers\ImportExportController;
use lindemannrock\shortlinkmanager\ShortLinkManager;

/**
 * @since 5.31.0
 */
trait ExportsShortLinks
{
    private function exportRows(?User $editor = null): array
    {
        $app = Craft::$app;
        $request = $app->getRequest();
        $response = $app->getResponse();
        $identity = $app->user->getIdentity();
        try {
            $this->actingAs($editor ?? $app->users->getUserById(1));
            $app->sites->refreshSites();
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
            $app->user->setIdentity($identity);
            $app->sites->refreshSites();
        }

        $lines = array_map(
            static fn(string $line): array => str_getcsv($line, escape: '\\'),
            explode("\n", rtrim($csv)),
        );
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
