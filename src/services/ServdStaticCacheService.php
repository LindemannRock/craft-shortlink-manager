<?php
/**
 * ShortLink Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\shortlinkmanager\services;

use craft\base\Component;
use craft\db\Query;
use craft\helpers\App;
use craft\helpers\Queue;
use lindemannrock\base\helpers\PluginHelper;
use lindemannrock\logginglibrary\traits\LoggingTrait;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\ShortLinkManager;

/**
 * Queues Servd static-cache purges for public shortlink URLs when Servd is present.
 *
 * @since 5.25.0
 */
class ServdStaticCacheService extends Component
{
    use LoggingTrait;

    private const PURGE_URL_BATCH_SIZE = 500;
    private const SERVD_PLUGIN_HANDLE = 'servd-asset-storage';
    private const PURGE_URLS_JOB = 'servd\\AssetStorage\\StaticCache\\Jobs\\PurgeUrlsJob';
    private const STATIC_CACHE = 'servd\\AssetStorage\\StaticCache\\StaticCache';
    private const REQUIRED_ENV_VARS = [
        'SERVD_CACHE_ENABLED',
        'REDIS_STATIC_CACHE_DB',
        'REDIS_HOST',
        'REDIS_PORT',
        'ENVIRONMENT',
        'SERVD_PROJECT_SLUG',
    ];

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();
        $this->setLoggingHandle(ShortLinkManager::$plugin->id);
    }

    /**
     * Return whether the Servd static-cache purge API can be used.
     */
    public function isAvailable(): bool
    {
        return PluginHelper::isPluginEnabled(self::SERVD_PLUGIN_HANDLE)
            && class_exists(self::PURGE_URLS_JOB)
            && class_exists(self::STATIC_CACHE)
            && extension_loaded('redis')
            && $this->hasRequiredRuntimeConfig();
    }

    /**
     * Queue purges for the public URLs for an element's current slug.
     */
    public function purgeElement(ShortLink $shortLink): void
    {
        if (!$this->isAvailable()) {
            return;
        }

        $this->purgeUrls($this->urlsForElement($shortLink));
    }

    /**
     * Queue purges for the public URLs for a previously-used slug.
     */
    public function purgeSlug(string $slug): void
    {
        if (!$this->isAvailable()) {
            return;
        }

        $this->purgeUrls($this->urlsForSlug($slug));
    }

    /**
     * Queue purges for every public URL known to the plugin.
     */
    public function purgeAllUrls(): void
    {
        if (!$this->isAvailable()) {
            return;
        }

        $this->purgeSlugs($this->eachSlug());
    }

    /**
     * @internal
     * @since 5.31.0
     */
    public function purgeDestinationUrls(int $elementId): void
    {
        if (!$this->isAvailable()) {
            return;
        }

        $this->purgeSlugs($this->eachSlug($elementId));
    }

    private function purgeSlugs(iterable $slugs): void
    {
        $urls = [];
        foreach ($slugs as $slug) {
            array_push($urls, ...$this->urlsForSlug($slug));

            while (count($urls) >= self::PURGE_URL_BATCH_SIZE) {
                $this->purgeUrls(array_splice($urls, 0, self::PURGE_URL_BATCH_SIZE));
            }
        }

        if ($urls !== []) {
            $this->purgeUrls($urls);
        }
    }

    /**
     * Return public URLs that can become stale for an element.
     *
     * @return list<string>
     */
    public function urlsForElement(ShortLink $shortLink): array
    {
        return $this->urlsForSlug((string)$shortLink->slug);
    }

    /**
     * Return public URLs that can become stale for a shortlink slug.
     *
     * @return list<string>
     */
    public function urlsForSlug(string $slug): array
    {
        $slug = trim($slug, '/');
        if ($slug === '') {
            return [];
        }

        $settings = ShortLinkManager::$plugin->getSettings();
        $urls = [];

        foreach ($settings->getEnabledSiteIds() as $siteId) {
            $siteId = (int)$siteId;
            foreach ($this->pathsForSlug($slug) as $path) {
                $urls[] = $settings->buildPublicUrl($path, $siteId);
            }
        }

        return array_values(array_unique(array_filter($urls)));
    }

    /**
     * Queue a Servd URL purge job if Servd is installed and enabled.
     *
     * @param list<string> $urls
     */
    public function purgeUrls(array $urls): void
    {
        $urls = array_values(array_unique(array_filter($urls)));
        if ($urls === [] || !$this->isAvailable()) {
            return;
        }

        try {
            /** @var class-string $jobClass */
            $jobClass = self::PURGE_URLS_JOB;
            $job = new $jobClass(['urls' => $urls]);

            $staticCacheClass = self::STATIC_CACHE;
            Queue::push($job, $staticCacheClass::purgePriority());
        } catch (\Throwable $e) {
            $this->logWarning('Failed to queue Servd static-cache URL purge', [
                'error' => $e->getMessage(),
                'urls' => $urls,
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function pathsForSlug(string $slug): array
    {
        $settings = ShortLinkManager::$plugin->getSettings();

        $slugPrefix = trim((string)($settings->slugPrefix ?? 's'), '/');
        $slugPrefix = $slugPrefix !== '' ? $slugPrefix : 's';
        $qrPrefix = trim((string)($settings->qrPrefix ?? 'qr'), '/');
        $qrPrefix = $qrPrefix !== '' ? $qrPrefix : 'qr';
        $usePrefix = (bool)($settings->usePrefix ?? true);

        $shortlinkPath = $usePrefix ? $slugPrefix . '/' . $slug : $slug;

        return [
            $shortlinkPath,
            $qrPrefix . '/' . $slug . '/view',
        ];
    }

    /**
     * @return \Generator<string>
     */
    private function eachSlug(?int $elementId = null): \Generator
    {
        $query = (new Query())
            ->select(['slug'])
            ->distinct()
            ->from('{{%shortlinkmanager}} m')
            ->where(['not', ['slug' => null]])
            ->orderBy(['slug' => SORT_ASC]);

        if ($elementId !== null) {
            $query->innerJoin('{{%shortlinkmanager_content}} c', '[[c.shortLinkId]] = [[m.id]]')
                ->andWhere(['c.elementId' => $elementId]);
        }

        foreach ($query->batch(500) as $rows) {
            $seen = [];

            foreach ($rows as $row) {
                $slug = trim((string) ($row['slug'] ?? ''));
                if ($slug === '' || isset($seen[$slug])) {
                    continue;
                }

                $seen[$slug] = true;
                yield $slug;
            }
        }
    }

    private function hasRequiredRuntimeConfig(): bool
    {
        if (!in_array(App::env('ENVIRONMENT'), ['development', 'staging', 'production'], true)) {
            return false;
        }

        foreach (self::REQUIRED_ENV_VARS as $name) {
            $value = App::env($name);

            if ($name === 'SERVD_CACHE_ENABLED') {
                if (!$value) {
                    return false;
                }

                continue;
            }

            if ($value === null || $value === '' || $value === false) {
                return false;
            }
        }

        return true;
    }
}
