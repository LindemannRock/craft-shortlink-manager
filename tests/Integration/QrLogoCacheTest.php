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
use craft\errors\AssetDisallowedExtensionException;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\Volume;
use lindemannrock\base\helpers\PluginHelper;
use lindemannrock\shortlinkmanager\services\QrCodeService;
use lindemannrock\shortlinkmanager\ShortLinkManager;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use yii\caching\FileCache;

/**
 * @since 5.31.0
 */
final class QrLogoCacheTest extends TestCase
{
    #[TestWith(['file'])]
    #[TestWith(['craft'])]
    public function testSharedArtworkFollowsReplacementTrashAndRestoration(string $storage): void
    {
        $this->withLogo($storage, function(Asset $shared, Volume $volume, string $path, LogoRenderProbe $renderer): void {
            $app = Craft::$app;
            $site = $app->sites->getCurrentSite();
            $control = $this->asset($volume, $path, 'blue', 0x0000ff);
            $first = $this->seedShortLink();
            $second = $this->seedShortLink();
            $other = $this->seedShortLink();
            foreach ([$first, $other] as $link) {
                $link->qrLogoId = $link === $first ? $shared->id : $control->id;
                self::assertTrue($this->shortLinks->saveShortLink($link));
            }
            $this->applySettingsForTest(['defaultQrLogoId' => $shared->id]);
            $options = ['format' => 'png'];
            $fresh = ['_cache' => false] + $options;
            $red = hash('sha256', $first->getQrCode($options));
            $second->getQrCode($options);
            $blue = hash('sha256', $other->getQrCode($options));
            $lookups = $renderer->lookups;
            self::assertSame($red, hash('sha256', $first->getQrCode($options)));
            self::assertSame($lookups, $renderer->lookups);

            foreach ([0x00ff00, 0xff00ff, 0x00ffff] as $color) {
                $app->assets->replaceAssetFile($shared, $this->png($path, $color), $shared->filename);
                self::assertSame($blue, hash('sha256', $other->getQrCode($options)));
                self::assertSame($lookups, $renderer->lookups);
                $current = hash('sha256', $first->getQrCode($fresh));
                self::assertNotSame($red, $current);
                self::assertSame($current, hash('sha256', $first->getQrCode($options)));
                self::assertSame(hash('sha256', $second->getQrCode($fresh)), hash('sha256', $second->getQrCode($options)));
                $lookups = $renderer->lookups;
            }

            foreach ($app->sites->getAllSites() as $variant) {
                $app->sites->setCurrentSite($variant);
                self::assertSame(hash('sha256', $first->getQrCode($fresh)), hash('sha256', $first->getQrCode($options)));
            }
            $app->sites->setCurrentSite($site);
            $shared->keepFileOnDelete = true;
            self::assertTrue($app->elements->deleteElement($shared));
            $bare = hash('sha256', $first->getQrCode($fresh));
            self::assertNotSame($current, $bare);
            self::assertSame($bare, hash('sha256', $first->getQrCode($options)));
            $late = $this->seedShortLink();
            $lateBare = hash('sha256', $late->getQrCode($options));
            $lookups = $renderer->lookups;
            self::assertSame($lateBare, hash('sha256', $late->getQrCode($options)));
            self::assertSame($lookups, $renderer->lookups);
            self::assertTrue($app->elements->restoreElement($shared));
            self::assertSame($current, hash('sha256', $first->getQrCode($options)));
            self::assertNotSame($lateBare, hash('sha256', $late->getQrCode($options)));

            $this->applySettingsForTest(['defaultQrLogoId' => $control->id]);
            self::assertSame(hash('sha256', $second->getQrCode($fresh)), hash('sha256', $second->getQrCode($options)));
            $this->applySettingsForTest(['enableQrLogo' => false]);
            self::assertSame($bare, hash('sha256', $first->getQrCode($options)));
            $this->applySettingsForTest(['enableQrLogo' => true]);
            $shared->keepFileOnDelete = false;
            self::assertTrue($app->elements->deleteElement($shared));
            self::assertSame($bare, hash('sha256', $first->getQrCode($options)));
            self::assertTrue($app->elements->deleteElement($shared, true));
            self::assertNull($first::find()->id($first->id)->one()->qrLogoId);
        });
    }

    #[TestWith(['file'])]
    #[TestWith(['craft'])]
    public function testOldAndLateWritesCannotReplaceCurrentArtwork(string $storage): void
    {
        $this->withLogo($storage, function(Asset $asset, Volume $volume, string $path, LogoRenderProbe $renderer, LogoFileCache $store) use ($storage): void {
            $url = 'https://example.org/' . $volume->handle;
            $options = [
                'logo' => $asset->id, 'format' => 'png', 'size' => 200, 'margin' => 2,
                'color' => '000000', 'bg' => 'FFFFFF', 'errorCorrection' => 'H',
                'moduleStyle' => 'square', 'eyeStyle' => 'square', 'eyeColor' => '112233', 'logoSize' => 15,
            ];
            $render = static fn(bool $persist = true): string => $renderer->generateQrCode($url, $options + ['_cache' => $persist]);
            $red = $render(false);
            // The published renderer wrote plain PNG bytes at this identity.
            $key = PluginHelper::getCacheKeyPrefix('shortlink-manager', 'qr') . md5(implode(':', [
                $url, 200, '000000', 'FFFFFF', 'png', 2, 'H', 'square', 'square', '112233', $asset->id, 15,
            ]));
            $storageService = ShortLinkManager::$plugin->cacheStorage;
            self::assertTrue($storageService->writeQrCode($key, $red, 3600));
            Craft::$app->assets->replaceAssetFile($asset, $this->png($path, 0x00ff00), $asset->filename);
            $green = $render(false);
            self::assertNotSame(hash('sha256', $red), hash('sha256', $green));
            self::assertSame(hash('sha256', $green), hash('sha256', $render()));

            // Evict the dependency alone, leaving the warm QR slot intact.
            self::assertTrue($store->delete($store->generationKey));
            $renderer->beforeEncode = function() use ($asset, $path, $render): void {
                Craft::$app->assets->replaceAssetFile($asset, $this->png($path, 0x0000ff), $asset->filename);
                $render();
            };
            self::assertSame(hash('sha256', $green), hash('sha256', $render()));
            $blue = hash('sha256', $render(false));
            self::assertNotSame(hash('sha256', $green), $blue);
            self::assertSame($blue, hash('sha256', $render()));
            $lookups = $renderer->lookups;
            self::assertSame($blue, hash('sha256', $render()));
            self::assertSame($lookups, $renderer->lookups);
            if ($storage === 'file') {
                self::assertCount(1, glob(Craft::$app->getRuntimePath() . '/shortlink-manager/cache/qr/*.cache'));
            }

            $store->rejectDeletion = true;
            Craft::$app->assets->replaceAssetFile($asset, $this->png($path, 0xff00ff), $asset->filename);
            $store->rejectDeletion = false;
            $purple = hash('sha256', $render(false));
            self::assertNotSame($blue, $purple);
            self::assertSame($purple, hash('sha256', $render()));
            self::assertTrue($store->delete($store->generationKey));
            $store->rejectGeneration = true;
            self::assertSame($purple, hash('sha256', $render()));
            $store->rejectGeneration = false;
            $renderer->failEncoding = true;
            self::assertNotSame($purple, hash('sha256', $render()));
            $renderer->failEncoding = false;
            self::assertSame($purple, hash('sha256', $render()));

            try {
                Craft::$app->assets->replaceAssetFile($asset, $this->png($path, 0), 'logo.blocked');
                self::fail('Expected Craft to reject the file extension.');
            } catch (AssetDisallowedExtensionException) {
                self::assertSame($purple, hash('sha256', $render()));
            }

            $transaction = Craft::$app->db->beginTransaction();
            try {
                $asset->keepFileOnDelete = true;
                self::assertTrue(Craft::$app->elements->deleteElement($asset));
                self::assertNotSame($purple, hash('sha256', $render()));
            } finally {
                $transaction->rollBack();
            }
            self::assertSame($purple, hash('sha256', $render()));
        });
    }

    private function withLogo(string $storage, callable $exercise): void
    {
        $app = Craft::$app;
        $runtime = $app->getRuntimePath();
        $cache = $app->getCache();
        $site = $app->sites->getCurrentSite();
        $handle = 'qr' . bin2hex(random_bytes(5));
        $path = Craft::getAlias('@webroot') . '/' . $handle;
        $fs = new Local(['name' => $handle, 'handle' => $handle, 'path' => $path . '/images', 'hasUrls' => true, 'url' => '/images/']);
        $volume = new Volume(['name' => $handle, 'handle' => $handle, 'fsHandle' => $handle]);
        $renderer = new LogoRenderProbe();
        $this->swapPluginComponent('shortlink-manager', 'qrCode', $renderer);
        try {
            FileHelper::createDirectory($path . '/images');
            $app->setRuntimePath($path . '/runtime');
            $store = new LogoFileCache(['cachePath' => $path . '/app']);
            $app->set('cache', $store);
            self::assertTrue($app->fs->saveFilesystem($fs), json_encode($fs->getErrors()));
            self::assertTrue($app->volumes->saveVolume($volume));
            $shared = $this->asset($volume, $path, 'red', 0xff0000);
            $this->applySettingsForTest([
                'cacheStorageMethod' => $storage,
                'enableQrCodeCache' => true,
                'enableQrLogo' => true,
                'defaultQrLogoId' => null,
                'defaultQrErrorCorrection' => 'H',
            ]);
            $exercise($shared, $volume, $path, $renderer, $store);
        } finally {
            $app->sites->setCurrentSite($site);
            try {
                if ($volume->id) {
                    $app->volumes->deleteVolume($volume);
                }
                $app->fs->removeFilesystem($fs);
            } finally {
                $app->set('cache', $cache);
                $app->setRuntimePath($runtime);
                FileHelper::removeDirectory($path);
            }
        }
    }

    private function asset(Volume $volume, string $path, string $name, int $color): Asset
    {
        $asset = new Asset([
            'tempFilePath' => $this->png($path, $color),
            'filename' => "$name.png",
            'newFolderId' => Craft::$app->assets->getRootFolderByVolumeId($volume->id)->id,
            'volumeId' => $volume->id,
            'scenario' => Asset::SCENARIO_CREATE,
        ]);
        self::assertTrue(Craft::$app->elements->saveElement($asset));
        $this->trackElementForCleanup($asset->id);
        return $asset;
    }

    private function png(string $path, int $color): string
    {
        $image = imagecreatetruecolor(64, 64);
        imagefill($image, 0, 0, $color);
        self::assertTrue(imagepng($image, $path . '/source.png', 0));
        return $path . '/source.png';
    }
}

/**
 * @since 5.31.0
 */
final class LogoRenderProbe extends QrCodeService
{
    public int $lookups = 0;
    public ?\Closure $beforeEncode = null;
    public bool $failEncoding = false;

    protected function resolveLogoAsset(string $logoId): ?Asset
    {
        $this->lookups++;
        return parent::resolveLogoAsset($logoId);
    }

    protected function encodeLogoPng(\GdImage $image): string|false
    {
        $callback = $this->beforeEncode;
        $this->beforeEncode = null;
        if ($callback !== null) {
            $callback();
        }

        return $this->failEncoding ? false : parent::encodeLogoPng($image);
    }
}

/**
 * @since 5.31.0
 */
final class LogoFileCache extends FileCache
{
    public array $generationKey = [];
    public bool $rejectDeletion = false;
    public bool $rejectGeneration = false;

    public function set($key, $value, $duration = null, $dependency = null)
    {
        if (is_array($key) && ($key[2] ?? null) === 'qr-logo') {
            $this->generationKey = $key;
            if ($this->rejectGeneration) {
                return false;
            }
        }

        return parent::set($key, $value, $duration, $dependency);
    }

    public function delete($key)
    {
        return $this->rejectDeletion && $key === $this->generationKey ? false : parent::delete($key);
    }
}
