<?php
/**
 * ShortLink Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\shortlinkmanager\gql\resolvers;

use ArrayObject;
use Craft;
use craft\gql\base\Resolver;
use craft\helpers\Gql;
use GraphQL\Deferred;
use GraphQL\Type\Definition\ResolveInfo;
use lindemannrock\base\helpers\GqlHelper;
use lindemannrock\base\helpers\UrlSafetyHelper;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\services\DestinationUrls;
use lindemannrock\shortlinkmanager\ShortLinkManager;
use WeakMap;

/**
 * GraphQL resolver for ShortLink Manager shortlinks.
 *
 * @since 5.21.0
 */
class ShortLinkResolver extends Resolver
{
    /**
     * Resolve a shortlink code through ShortLink Manager.
     *
     * @inheritdoc
     */
    public static function resolve(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $siteId = self::resolveRequestedSiteId($arguments);
        if ($siteId === null) {
            return null;
        }

        $code = trim((string)($arguments['code'] ?? ''));
        if ($code === '') {
            return null;
        }

        $shortLink = self::findShortLink($code, $siteId);
        if ($shortLink === null || !self::isUsable($shortLink)) {
            return null;
        }

        if ($shortLink->isExpired()) {
            $result = self::row($shortLink, $shortLink->elementType ? null : $shortLink->destinationUrl, null);
            $result['resolvedDestinationUrl'] = self::sanitizeNullableRedirectUrl($shortLink->expiredRedirectUrl);
            return $result;
        }

        $destinationUrl = $raw = DestinationUrls::forLinks([$shortLink])[0];
        if ($destinationUrl === null || $destinationUrl === '') {
            return null;
        }

        if (self::shouldPassQueryParams($shortLink)) {
            $destinationUrl = self::mergeQueryString($destinationUrl, (string)($arguments['queryString'] ?? ''));
        }

        $destinationUrl = UrlSafetyHelper::sanitizeRedirectUrl($destinationUrl);

        if ($shortLink->trackAnalytics && ShortLinkManager::$plugin->getSettings()->enableAnalytics) {
            ShortLinkManager::$plugin->analytics->trackClick(
                DestinationUrls::forDelivery($shortLink, $raw),
                Craft::$app->getRequest(),
                'graphql',
            );
        }

        ShortLinkManager::$plugin->shortLinks->incrementHits($shortLink);

        return self::row($shortLink, $raw, $destinationUrl);
    }

    /**
     * List enabled shortlinks for the requested site.
     *
     * @inheritdoc
     */
    public static function resolveAll(mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed
    {
        $siteId = self::resolveRequestedSiteId($arguments);
        if ($siteId === null) {
            return [];
        }

        $limit = $arguments['limit'] ?? null;
        $limit = is_numeric($limit) && (int)$limit > 0 ? (int)$limit : 100;

        $query = ShortLink::find()
            ->siteId($siteId)
            ->status(ShortLink::STATUS_ENABLED)
            ->orderBy(['elements.dateCreated' => SORT_DESC]);

        $query->limit(min($limit, 500));

        $links = $query->all();
        $eligible = array_filter($links, static fn(ShortLink $link) => !$link->elementType
            || (self::isUsable($link) && !$link->isExpired()));
        $urls = DestinationUrls::forLinks($eligible);
        $rows = [];
        foreach ($links as $key => $link) {
            $url = $urls[$key] ?? null;
            $rows[] = self::row($link, $url, self::sanitizeNullableRedirectUrl($url));
        }
        return $rows;
    }

    /**
     * Resolve a readable site, defaulting only when no identifier was supplied.
     *
     * @param array<string, mixed> $arguments
     * @return int|null
     */
    private static function resolveRequestedSiteId(array $arguments): ?int
    {
        // Base gives a nonblank handle precedence and uses the fallback for nonpositive IDs.
        $siteId = GqlHelper::resolveSiteId(
            $arguments,
            isset($arguments['siteId']) ? null : Craft::$app->getSites()->getCurrentSite()->id,
        );
        if ($siteId === null) {
            return null;
        }

        foreach (Gql::getAllowedSites() as $site) {
            if ($site->id === $siteId) {
                return $siteId;
            }
        }

        return null;
    }

    private static function findShortLink(string $code, int $siteId): ?ShortLink
    {
        return ShortLinkManager::$plugin->shortLinks->getByCode($code, $siteId);
    }

    private static function isUsable(ShortLink $shortLink): bool
    {
        $settings = ShortLinkManager::$plugin->getSettings();

        if (!$settings->isSiteEnabled($shortLink->siteId)) {
            return false;
        }

        return !in_array($shortLink->getStatus(), [
            ShortLink::STATUS_DISABLED,
            ShortLink::STATUS_PENDING,
        ], true);
    }

    private static function sanitizeNullableRedirectUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }

        return UrlSafetyHelper::sanitizeRedirectUrl($url);
    }

    private static function shouldPassQueryParams(ShortLink $shortLink): bool
    {
        return (bool)($shortLink->passQueryParams ?? ShortLinkManager::$plugin->getSettings()->passQueryParams);
    }

    private static function mergeQueryString(string $destinationUrl, string $queryString): string
    {
        $queryString = ltrim(trim($queryString), '?');
        if ($queryString === '') {
            return $destinationUrl;
        }

        parse_str($queryString, $incomingParams);
        foreach (['src', 'debug', 'p'] as $excludedParam) {
            unset($incomingParams[$excludedParam]);
        }

        if ($incomingParams === []) {
            return $destinationUrl;
        }

        $parsedUrl = parse_url($destinationUrl);
        if ($parsedUrl === false) {
            return $destinationUrl;
        }

        $existingParams = [];
        if (!empty($parsedUrl['query'])) {
            parse_str($parsedUrl['query'], $existingParams);
        }

        $mergedQuery = http_build_query(array_merge($existingParams, $incomingParams));
        $scheme = !empty($parsedUrl['scheme']) ? $parsedUrl['scheme'] . '://' : '';
        $auth = self::buildUrlAuth($parsedUrl);
        $host = $parsedUrl['host'] ?? '';
        $port = !empty($parsedUrl['port']) ? ':' . $parsedUrl['port'] : '';
        $path = $parsedUrl['path'] ?? '';
        $fragment = !empty($parsedUrl['fragment']) ? '#' . $parsedUrl['fragment'] : '';

        if ($scheme === '' && str_starts_with($destinationUrl, '/')) {
            return $path . '?' . $mergedQuery . $fragment;
        }

        return $scheme . $auth . $host . $port . $path . '?' . $mergedQuery . $fragment;
    }

    /**
     * @param array<string, mixed> $parsedUrl
     */
    private static function buildUrlAuth(array $parsedUrl): string
    {
        if (empty($parsedUrl['user'])) {
            return '';
        }

        $auth = $parsedUrl['user'];
        if (!empty($parsedUrl['pass'])) {
            $auth .= ':' . $parsedUrl['pass'];
        }

        return $auth . '@';
    }

    /**
     * @return array<string, mixed>
     */
    public static function toArray(ShortLink $shortLink, ?string $resolvedDestinationUrl = null): array
    {
        $url = DestinationUrls::forLinks([$shortLink])[0];
        if ($shortLink->elementType && $resolvedDestinationUrl !== null) {
            $resolvedDestinationUrl = $url;
        }
        return self::row($shortLink, $url, $resolvedDestinationUrl);
    }

    /**
     * Batch sibling field selections within one GraphQL execution step.
     *
     * @internal
     * @since 5.31.0
     * @return array<string, mixed>
     */
    public static function fieldData(ShortLink $link, ResolveInfo $info, int $siteId): array
    {
        if (!$link->elementType) {
            return self::toArray($link, $link->destinationUrl);
        }
        if ($link->siteId !== $siteId || $link->isDestinationDeleted() || !self::isUsable($link) || $link->isExpired()
            || self::resolveRequestedSiteId(['siteId' => $link->siteId]) === null) {
            return self::row($link, null, null);
        }

        static $pending;
        $pending ??= new WeakMap();
        $operation = $info->operation;
        $batch = $pending[$operation] ??= new ArrayObject();
        $key = spl_object_id($link);
        $batch[$key] = $link;
        $url = new Deferred(static function() use ($pending, $operation, $batch, $key) {
            if (($pending[$operation] ?? null) === $batch) {
                unset($pending[$operation]);
                $batch->exchangeArray(DestinationUrls::forLinks($batch->getArrayCopy()));
            }
            return $batch[$key];
        });
        return self::row($link, $url, $url);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(ShortLink $shortLink, string|Deferred|null $destination, string|Deferred|null $resolved): array
    {
        if ($shortLink->elementId) {
            foreach ([$shortLink->postDate, $shortLink->dateExpired] as $date) {
                if ($date !== null) {
                    Craft::$app->elements->setCacheExpiryDate($date);
                }
            }
            Craft::$app->elements->collectCacheTags(['element::' . $shortLink->elementId]);
        }

        return [
            'id' => $shortLink->id,
            'siteId' => $shortLink->siteId,
            'title' => $shortLink->title,
            'code' => $shortLink->code,
            'slug' => $shortLink->slug,
            'linkType' => $shortLink->linkType,
            'shortLinkType' => $shortLink->shortLinkType,
            'destinationUrl' => $destination,
            'resolvedDestinationUrl' => $resolved,
            'expiredRedirectUrl' => $shortLink->expiredRedirectUrl,
            'expiredMessage' => $shortLink->expiredMessage,
            'url' => $shortLink->getUrl(),
            'qrCodeUrl' => $shortLink->getQrCodeUrl(),
            'status' => $shortLink->getStatus(),
            'httpCode' => $shortLink->httpCode,
            'enabled' => $shortLink->enabled,
            'trackAnalytics' => $shortLink->trackAnalytics,
            'passQueryParams' => $shortLink->passQueryParams,
            'directRedirect' => $shortLink->directRedirect,
            'hits' => $shortLink->hits,
            'dateExpired' => $shortLink->dateExpired?->format('Y-m-d H:i:s'),
        ];
    }
}
