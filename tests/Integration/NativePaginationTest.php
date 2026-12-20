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
use DateTime;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\tests\TestCase;
use ReflectionMethod;

/**
 * @since 5.31.0
 */
final class NativePaginationTest extends TestCase
{
    public function testPostDatePagesResolveOnlyRemainingTiesAfterSortHistory(): void
    {
        $ids = [];
        foreach (['Beta', 'Alpha', 'Alpha', 'Beta', 'Alpha', 'Alpha', 'Beta'] as $i => $title) {
            $link = $this->seedShortLink();
            $link->title = $title;
            $link->postDate = new DateTime(match ($i) {
                1 => '2020-01-01',
                5 => '2020-01-03',
                default => '2020-01-02',
            });
            self::assertTrue($this->shortLinks->saveShortLink($link));
            $ids[] = $link->id;
        }

        [$a, $b, $c, $d, $e, $f, $g] = $ids;
        $desc = ['shortlinkmanager.postDate' => SORT_DESC];
        $asc = ['shortlinkmanager.postDate' => SORT_ASC];
        $title = ['elements_sites.title' => SORT_ASC];
        $last = ['elements.id' => SORT_DESC];
        $this->assertPages($ids, $desc, $desc + $last, [$f, $g, $e, $d, $c, $a, $b]);
        $this->assertPages($ids, $asc, $asc + $last, [$b, $g, $e, $d, $c, $a, $f]);
        $this->assertPages($ids, $desc + $title, $desc + $title + $last, [$f, $e, $c, $g, $d, $a, $b]);
        $this->assertPages($ids, $title + $asc, $title + $asc + $last, [$b, $e, $c, $f, $g, $d, $a]);
        $this->assertPages([$a, $d], $asc, $asc + $last, [$d, $a]);
    }

    public function testExplicitIdAndUnrelatedOrdersArePreserved(): void
    {
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $link = $this->seedShortLink();
            $link->postDate = new DateTime('2020-01-02');
            self::assertTrue($this->shortLinks->saveShortLink($link));
            $ids[] = $link->id;
        }

        $date = ['shortlinkmanager.postDate' => SORT_DESC];
        foreach ([SORT_ASC, SORT_DESC] as $direction) {
            $id = ['elements.id' => $direction];
            foreach ([$id, $date + $id, $id + $date] as $order) {
                $this->assertPages($ids, $order, $order, $direction === SORT_ASC ? $ids : array_reverse($ids));
            }
        }

        $query = ShortLink::find()->id($ids)->orderBy($date);
        $query->all();
        self::assertSame($date, $query->orderBy);

        $score = ['score' => SORT_DESC];
        $query = ShortLink::find()->id($ids)->search('example')->orderBy($score);
        (new ReflectionMethod(ShortLink::class, 'indexElements'))->invoke(null, $query, '*');
        self::assertSame($score, $query->orderBy);
    }

    private function assertPages(array $ids, array $order, array $expectedOrder, array $expectedIds): void
    {
        $index = new ReflectionMethod(ShortLink::class, 'indexElements');
        foreach (['cold', 'warm'] as $pass) {
            $actual = [];
            for ($offset = 0; $offset < count($ids); $offset += 2) {
                $query = ShortLink::find()->id($ids)->orderBy($order)->limit(2)->offset($offset);
                $query->cache(dependency: new ElementQueryTagDependency($query));
                $rows = $index->invoke(null, $query, '*');
                self::assertSame($expectedOrder, $query->orderBy, $pass);
                self::assertTrue($query->queryCacheDuration);
                array_push($actual, ...array_column($rows, 'id'));
            }
            self::assertSame($expectedIds, $actual, $pass);
        }
    }
}
