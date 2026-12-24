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
use craft\elements\Asset;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\Volume;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\tests\Support\ExportsShortLinks;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * @since 5.31.0
 */
final class CsvExportTest extends TestCase
{
    use ExportsShortLinks;

    public function testDeletedAssetKeepsDisabledPreferenceWithoutPublishingItsUrl(): void
    {
        $handle = 'csv' . bin2hex(random_bytes(5));
        $path = Craft::getAlias('@webroot') . '/' . $handle;
        $fs = new Local(['name' => $handle, 'handle' => $handle, 'path' => $path, 'hasUrls' => true, 'url' => 'https://example.org/files/']);
        $volume = new Volume(['name' => $handle, 'handle' => $handle]);
        $volume->setFsHandle($handle);
        try {
            self::assertTrue(Craft::$app->fs->saveFilesystem($fs));
            self::assertTrue(Craft::$app->volumes->saveVolume($volume));
            FileHelper::createDirectory($path);
            $asset = new Asset();
            $asset->setVolumeId($volume->id);
            $asset->newFolderId = Craft::$app->assets->getRootFolderByVolumeId($volume->id)->id;
            $asset->setFilename('guide.txt');
            $asset->tempFilePath = $path . '/source.txt';
            FileHelper::writeToFile($asset->tempFilePath, 'Guide');
            $asset->setScenario(Asset::SCENARIO_CREATE);
            self::assertTrue(Craft::$app->elements->saveElement($asset));
            $this->trackElementForCleanup($asset->id);
            $link = $this->shortLinks->createShortLink(['element' => $asset, 'enabled' => false]);
            self::assertInstanceOf(ShortLink::class, $link);
            $this->trackShortLinkForCleanup($link);
            self::assertSame($asset->getUrl(), $this->exportRows()[$link->code][$link->siteId]['destinationUrl']);
            $asset->keepFileOnDelete = true;
            self::assertTrue(Craft::$app->elements->deleteElement($asset));
            $row = $this->exportRows()[$link->code][$link->siteId];
            self::assertSame('', $row['destinationUrl']);
            self::assertSame('0', $row['enabled']);
        } finally {
            if ($volume->id) {
                Craft::$app->volumes->deleteVolume($volume);
            }
            Craft::$app->fs->removeFilesystem($fs);
            FileHelper::removeDirectory($path);
        }
    }

    public function testExportIncludesOnlyTheEditorsSites(): void
    {
        $link = $this->seedShortLink();
        $site = Craft::$app->sites->getAllSites()[1];
        $editor = $this->createTestUser(self::MARKER);
        self::assertTrue(Craft::$app->userPermissions->saveUserPermissions($editor->id, [
            'accessCp',
            'accessPlugin-shortlink-manager',
            'shortLinkManager:manageImportExport',
            'shortLinkManager:exportLinks',
            'editSite:' . $site->uid,
        ]));
        self::assertSame([$site->id], array_keys($this->exportRows($editor)[$link->code]));
    }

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
}
