<?php
/**
 * ShortLink Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\shortlinkmanager\elements\db;

use Craft;
use craft\elements\db\EagerLoadPlan;
use craft\elements\User;
use craft\events\EagerLoadElementsEvent;
use lindemannrock\shortlinkmanager\elements\ShortLink;

/**
 * Marks scalar author results separately from Craft field collections.
 *
 * @internal
 * @since 5.31.0
 */
final class AuthorLoadPlan extends EagerLoadPlan
{
    /**
     * Craft dispatches normalized plans once per source site. Leave the plans
     * intact for other sites, fields and listeners.
     */
    public static function onBeforeEagerLoad(EagerLoadElementsEvent $event): void
    {
        if ($event->elementType !== ShortLink::class) {
            return;
        }

        foreach ($event->with as $plan) {
            if ($plan->handle === 'author' && $plan->alias === 'author' &&
                $plan->all && !$plan->count && !$plan->lazy && !$plan->criteria && !$plan->nested &&
                $plan->siteIds === null && $plan->configureQuery === null && $plan->when === null) {
                self::loadAuthors($event->elements);
                return;
            }
        }
    }

    private static function loadAuthors(array $elements): void
    {
        $links = [];
        $ids = [];
        foreach ($elements as $link) {
            if (!$link instanceof ShortLink || !$link->authorId || $link->getFieldLayout()?->getFieldByHandle('author')) {
                continue;
            }
            $links[] = $link;
            $ids[$link->authorId] = $link->authorId;
        }
        if (!$ids) {
            return;
        }

        // Keep User::find() defaults, including the current site. Share rows
        // only during this batch and hydrate a separate User for each link.
        $query = User::find()->id(array_values($ids));
        $rows = array_column($query->asArray()->all(), null, 'id');
        $query->asArray(false);
        $plan = new self(['handle' => 'author', 'alias' => 'author', 'all' => true]);
        foreach ($links as $link) {
            $row = $rows[$link->authorId] ?? null;
            $authors = $row ? $query->populate([$row]) : [];
            // Craft can return the very same preview placeholder on every population.
            if (isset($authors[0]) && $authors[0] === Craft::$app->elements->getPlaceholderElement($row['id'], $row['siteId'])) {
                $authors[0] = clone $authors[0];
            }
            $link->setEagerLoadedElements('author', $authors, $plan);
        }
    }
}
