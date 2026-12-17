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
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PDO;
use PDOStatement;
use yii\base\Event;
use yii\db\Expression;

/**
 * @since 5.31.0
 */
final class ShortLinkHydrationTest extends TestCase
{
    private const COLUMNS = ['elements.id', 'elements_sites.siteId', 'shortlinkmanager.code'];

    public function testPartialObjectsResolveExactSiteContentBetweenInitAndPopulation(): void
    {
        $link = $this->seedShortLink();
        $other = $this->seedShortLink();
        $secondary = ShortLink::find()->id($link->id)->siteId(2)->one();
        $secondary->destinationUrl = 'https://example.com/local';
        $secondary->expiredMessage = 'Localized';
        $secondary->expiredRedirectUrl = 'https://example.com/gone';
        self::assertTrue(Craft::$app->elements->saveElement($secondary, true, false));

        $query = ShortLink::find()->id([$link->id, $other->id])->siteId('*')->status(null);
        $expected = [];
        foreach ((clone $query)->all() as $item) {
            $expected["$item->id-$item->siteId"] = $this->content($item);
        }
        self::assertCount(16, $expected);
        self::assertSame('Localized', $expected["$link->id-2"][4]);
        self::assertNull($expected["$link->id-1"][4]);

        $query->select(self::COLUMNS + ['expiredMessage' => 'shortlinkmanager.code']);
        $events = [];
        $query->on($query::EVENT_BEFORE_POPULATE_ELEMENT, static function($event) use (&$events) {
            self::assertArrayNotHasKey('destinationUrl', $event->row);
            $events[] = 'before';
        });
        $init = static function($event) use (&$events) {
            self::assertNull($event->sender->destinationUrl);
            self::assertSame($event->sender->code, $event->sender->expiredMessage);
            $events[] = 'init';
        };
        $query->on($query::EVENT_AFTER_POPULATE_ELEMENT, function($event) use (&$events, $expected) {
            $item = $event->element;
            self::assertArrayNotHasKey('destinationUrl', $event->row);
            self::assertSame($expected["$item->id-$item->siteId"], $this->content($item));
            self::assertFalse($item->hasLoadedTagNames());
            $events[] = 'after';
        });
        Event::on(ShortLink::class, ShortLink::EVENT_INIT, $init);
        try {
            $items = $this->measureReads($query->all(...), 1);
        } finally {
            Event::off(ShortLink::class, ShortLink::EVENT_INIT, $init);
        }
        self::assertCount(16, $items);
        self::assertSame(array_merge(...array_fill(0, 16, ['before', 'init', 'after'])), $events);
        foreach ($items as $item) {
            self::assertTrue($item->hasLoadedTagNames());
        }
    }

    public function testCustomDestinationsRespectNullAndEmptyValuesWithoutChangingArrays(): void
    {
        $link = $this->seedShortLink();
        $query = ShortLink::find()->id($link->id)->siteId([1, 2]);
        $this->measureReads($query->all(...), 0);
        foreach (['NULL' => null, "''" => '', "'custom'" => 'custom', "'0'" => '0'] as $sql => $value) {
            $query->select(self::COLUMNS + [
                'destinationUrl' => new Expression($sql),
                'expiredMessage' => 'shortlinkmanager.code',
            ]);
            $rows = $this->measureReads((clone $query)->asArray()->all(...), 0);
            self::assertSame($value, $rows[0]['destinationUrl']);
            self::assertSame($link->code, $rows[0]['expiredMessage']);
            // Craft typecasts an empty nullable string to null before init.
            $fallback = $value === null || $value === '';
            $items = $this->measureReads($query->all(...), $fallback ? 1 : 0);
            self::assertCount(2, $items);
            foreach ($items as $item) {
                self::assertSame($fallback ? $link->destinationUrl : $value, $item->destinationUrl);
                self::assertSame($fallback ? null : $link->code, $item->expiredMessage);
            }
        }
    }

    public function testFreshQueriesAndExplicitRefreshSeeLaterSaves(): void
    {
        $link = $this->seedShortLink();
        $query = ShortLink::find()->id($link->id)->siteId([1, 2])->select(self::COLUMNS)->indexBy('siteId');
        $items = $query->all();
        $standalone = new ShortLink(['id' => $link->id, 'siteId' => 1]);
        self::assertSame($link->destinationUrl, $standalone->destinationUrl);
        $link->destinationUrl = 'https://example.com/new';
        $link->expiredMessage = 'Updated';
        self::assertTrue(Craft::$app->elements->saveElement($link, true, false));
        $items[1]->loadContent();
        $standalone->afterPopulate();
        foreach ([$items[1], $standalone, $query->all()[1]] as $item) {
            self::assertSame($this->content($link), $this->content($item));
        }
        self::assertNotSame($link->destinationUrl, $items[2]->destinationUrl);
    }

    public function testBatchesAreBoundedByDistinctLocalizedPairs(): void
    {
        $ids = [];
        for ($i = 0; $i < 32; $i++) {
            $ids[] = $this->seedShortLink()->id;
        }

        $query = ShortLink::find()->siteId('*')->id($ids)->select(self::COLUMNS);
        foreach ([250 => 1, 251 => 2] as $size => $reads) {
            $query->limit($size);
            $items = $this->measureReads($query->all(...), $reads);
            self::assertCount($size, $items);
            self::assertSame(['https://example.com/test'], array_values(array_unique(array_column($items, 'destinationUrl'))));
        }
    }

    public function testFailedPopulationDoesNotRetainContentOnQueryReuse(): void
    {
        $link = $this->seedShortLink();
        $query = ShortLink::find()->id($link->id)->siteId([1, 2])->select(self::COLUMNS)->indexBy('siteId');
        $failure = new \RuntimeException('Stop population');
        $abort = static function() use ($failure) {
            throw $failure;
        };
        $query->on($query::EVENT_AFTER_POPULATE_ELEMENT, $abort);
        try {
            $query->all();
            self::fail('Expected population to stop');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        } finally {
            $query->off($query::EVENT_AFTER_POPULATE_ELEMENT, $abort);
        }

        self::assertFalse($query->hasEventHandlers($query::EVENT_BEFORE_POPULATE_ELEMENT));
        $link->destinationUrl = 'https://example.com/retry';
        self::assertTrue(Craft::$app->elements->saveElement($link, true, false));
        self::assertSame($link->destinationUrl, $query->all()[1]->destinationUrl);
    }

    private function content(ShortLink $item): array
    {
        return [$item->elementId, $item->elementType, $item->destinationUrl, $item->expiredRedirectUrl, $item->expiredMessage];
    }

    private function measureReads(callable $operation, int $expected): array
    {
        $pdo = Craft::$app->getDb()->pdo;
        $previous = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
        $counts = (object)['reads' => 0];
        try {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ContentReadStatement::class, [$counts]]);
            $items = $operation();
            self::assertSame($expected, $counts->reads);
            return $items;
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previous);
        }
    }
}

/**
 * @since 5.31.0
 */
final class ContentReadStatement extends PDOStatement
{
    protected function __construct(private readonly object $counts)
    {
    }

    public function execute(?array $params = null): bool
    {
        $sql = str_replace(['"', '`'], '', $this->queryString);
        if (str_starts_with($sql, 'SELECT') && str_contains($sql, 'FROM shortlinkmanager_content')) {
            $this->counts->reads++;
        }

        return parent::execute($params);
    }
}
