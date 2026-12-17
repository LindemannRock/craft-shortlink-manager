<?php
/**
 * LindemannRock ShortLink Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\shortlinkmanager\tests\Integration;

use craft\cache\ElementQueryTagDependency;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\tests\TestCase;
use ReflectionMethod;

/**
 * @since 5.31.0
 */
final class InteractionIndexTest extends TestCase
{
    public function testVisibleTotalsFollowTrafficEvenAfterWarmingTheSameHiddenPage(): void
    {
        $link = $this->seedShortLink();
        $other = $this->seedShortLink();
        $ids = [$link->id, $other->id];
        $order = ['elements.id' => SORT_ASC];
        self::assertSame(['—', '—'], array_values($this->page($ids, $order)));
        $this->page($ids, $order, false);

        $this->shortLinks->incrementHits($other);
        $this->shortLinks->incrementHits($other);
        self::assertSame([$link->id => '—', $other->id => '2'], $this->page($ids, $order));
    }

    public function testHiddenInteractionSortMovesRowsAcrossWarmPagesInBothDirections(): void
    {
        $first = $this->seedShortLink();
        $second = $this->seedShortLink();
        $last = $this->seedShortLink();
        $ids = [$first->id, $second->id, $last->id];
        $asc = ['shortlinkmanager.hits' => SORT_ASC, 'elements.id' => SORT_ASC];
        $desc = ['shortlinkmanager.hits' => SORT_DESC] + $asc;
        foreach ([$asc, $desc] as $order) {
            self::assertSame(array_slice($ids, 0, 2), array_keys($this->page($ids, $order, false)));
            self::assertSame([$last->id], array_keys($this->page($ids, $order, false, 2)));
        }

        $this->shortLinks->incrementHits($last);
        self::assertSame([$last->id, $first->id], array_keys($this->page($ids, $desc, false)));
        self::assertSame([$second->id], array_keys($this->page($ids, $desc, false, 2)));
        $this->shortLinks->incrementHits($first);
        $this->shortLinks->incrementHits($first);
        self::assertSame([$second->id, $last->id], array_keys($this->page($ids, $asc, false)));
        self::assertSame([$first->id], array_keys($this->page($ids, $asc, false, 2)));
    }

    private function page(array $ids, array $order, bool $visible = true, int $offset = 0): array
    {
        // Follow Element::indexHtml's sequence, including the cache installed after column preparation.
        $query = ShortLink::find()->id($ids)->status(null)->orderBy($order)->limit(2)->offset($offset);
        (new ReflectionMethod(ShortLink::class, 'prepElementQueryForTableAttribute'))
            ->invoke(null, $query, $visible ? 'hits' : 'linkType');
        $query->cache(dependency: new ElementQueryTagDependency($query));
        $elements = (new ReflectionMethod(ShortLink::class, 'indexElements'))->invoke(null, $query, '*');
        if (!$visible && !isset($order['shortlinkmanager.hits'])) {
            self::assertTrue($query->queryCacheDuration);
        }

        $result = [];
        foreach ($elements as $element) {
            $result[$element->id] = $element->getTableAttributeHtml('hits');
        }
        return $result;
    }
}
