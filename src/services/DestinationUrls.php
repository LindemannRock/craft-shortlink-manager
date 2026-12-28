<?php
/**
 * LindemannRock ShortLink Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\shortlinkmanager\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\Entry;
use lindemannrock\base\helpers\PluginHelper;
use lindemannrock\shortlinkmanager\elements\ShortLink;

/**
 * Resolve live destinations without changing the editorial snapshots.
 *
 * @internal
 * @since 5.31.0
 */
final class DestinationUrls
{
    private const PRODUCT = 'craft\\commerce\\elements\\Product';
    private const VARIANT = 'craft\\commerce\\elements\\Variant';

    /**
     * Give landing templates and analytics the resolved base URL without
     * changing a shared element or including forwarded visitor parameters.
     */
    public static function forDelivery(ShortLink $link, string $baseUrl): ShortLink
    {
        if ($link->elementId && $link->destinationUrl !== $baseUrl) {
            $link = clone $link;
            $link->destinationUrl = $baseUrl;
        }

        return $link;
    }

    /**
     * Group by exact site and type. Keep input keys because one code can have
     * independent targets on different sites and many codes can share a target.
     *
     * @param ShortLink[] $links
     * @return array<int|string, string|null>
     */
    public static function forLinks(array $links): array
    {
        $urls = [];
        $groups = [];
        foreach ($links as $key => $link) {
            $urls[$key] = null;
            if ($link->isDestinationDeleted()) {
                continue;
            }
            if (!$link->elementId) {
                $urls[$key] = $link->destinationUrl;
            } elseif ($link->elementType && $link->siteId) {
                $groups[$link->siteId][$link->elementType][$link->elementId][] = $key;
            }
        }

        foreach ($groups as $siteId => $types) {
            foreach ($types as $type => $keys) {
                $targets = self::targets($type, $siteId, array_keys($keys));
                if ($type === self::VARIANT && $targets) {
                    /** @var array<int, NestedElementInterface> $targets */
                    $owners = [];
                    foreach ($targets as $id => $variant) {
                        $owners[$id] = $variant->getOwnerId();
                    }
                    $products = self::targets(self::PRODUCT, $siteId, array_unique(array_filter($owners)));
                    foreach ($owners as $id => $ownerId) {
                        if (!isset($products[$ownerId])) {
                            unset($targets[$id]);
                            continue;
                        }
                        // Variant::getUrl() uses the owner and preserves the selection parameter.
                        $targets[$id]->setOwner($products[$ownerId]);
                    }
                }

                foreach ($targets as $id => $target) {
                    $url = $target->getUrl();
                    foreach ($keys[$id] as $key) {
                        $urls[$key] = trim($url ?? '') !== '' ? $url : null;
                    }
                }
            }
        }

        return $urls;
    }

    /**
     * @param int[] $ids
     * @return array<int, ElementInterface>
     */
    private static function targets(string $type, int $siteId, array $ids): array
    {
        if (!$ids || (in_array($type, [self::PRODUCT, self::VARIANT], true) && !PluginHelper::isPluginEnabled('commerce'))) {
            return [];
        }
        if (!is_subclass_of($type, ElementInterface::class)) {
            return [];
        }

        $elements = Craft::$app->getElements();
        $elements->collectCacheTags(array_map(static fn(int $id) => "element::$id", $ids));
        $query = $type::find()->siteId($siteId)->id(array_values($ids))->ignorePlaceholders();
        $scheduled = $type === Entry::class || $type === self::PRODUCT;
        if ($scheduled) {
            // Include future publications so cached misses expire on the publication boundary.
            $query->status(null);
        }

        $targets = [];
        /** @var ElementInterface $target */
        foreach ($query->all() as $target) {
            if ($scheduled) {
                foreach (['postDate', 'expiryDate'] as $attribute) {
                    $date = $target->$attribute ?? null;
                    if ($date !== null) {
                        $elements->setCacheExpiryDate($date);
                    }
                }
                if ($target->getStatus() !== 'live') {
                    continue;
                }
            }
            $targets[$target->id] = $target;
        }

        return $targets;
    }
}
