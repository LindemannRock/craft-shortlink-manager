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
use craft\db\Query;
use craft\elements\actions\Duplicate;
use craft\helpers\Db;
use craft\services\Elements;
use DateTime;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use yii\base\Event;

/**
 * Shared metadata on Craft's localized duplicate saves.
 *
 * @since 5.31.0
 */
final class DuplicateMetadataTest extends TestCase
{
    public static function copies(): iterable
    {
        foreach ([1, 8] as $site) {
            foreach (['native', 'undated', 'inherit', 'replace', 'author', 'date', 'both', 'guest'] as $case) {
                yield "$site $case" => [$site, $case, false];
                yield "$site $case with author" => [$site, $case, true];
            }
        }
    }

    #[DataProvider('copies')]
    public function testDuplicateSharesResolvedMetadataAcrossSites(int $site, string $case, bool $eager): void
    {
        $identity = Craft::$app->getUser();
        $previous = $identity->getIdentity();
        $writer = $this->createTestUser(self::MARKER);
        $actor = $case === 'guest' ? null : Craft::$app->users->getUserById(1);
        $source = $this->seedShortLink();
        $source->authorId = $writer->id;
        $source->postDate = new DateTime('2020-04-05 12:34:56');
        self::assertTrue($this->shortLinks->saveShortLink($source));
        if ($case === 'native') {
            $source->authorId = null;
            self::assertTrue($this->shortLinks->saveShortLink($source));
        }
        $source = $this->reload($source->id, $site, $eager);
        self::assertSame($case === 'native' ? null : $writer->id, $source->getAuthor()?->id);
        if ($case === 'undated') {
            $source->postDate = null;
            self::assertTrue($this->shortLinks->saveShortLink($source));
            $source = $this->reload($source->id, $site, $eager);
            self::assertNull($source->postDate);
        }
        $replacement = $case === 'replace' ? $this->createTestUser(self::MARKER)->id : null;
        $attributes = match ($case) {
            'author' => ['authorId' => null],
            'date' => ['postDate' => null],
            'both', 'guest' => ['authorId' => null, 'postDate' => null],
            'replace' => ['authorId' => $replacement, 'postDate' => new DateTime('+2 days')],
            default => [],
        };
        $author = match ($case) {
            'inherit', 'undated', 'date' => $writer->id,
            'replace' => $replacement,
            default => $actor?->id,
        };
        $events = [];
        $warm = static function($event): void {
            if ($event->element instanceof ShortLink) {
                $event->element->getAuthor();
            }
        };
        $observe = static function($event) use (&$events): void {
            $link = $event->sender;
            $events[$link->siteId][] = [$event->name, $link->authorId, $link->getAuthor()?->id, $link->postDate?->getTimestamp()];
        };
        try {
            $identity->setIdentity($actor);
            Event::on(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, $warm);
            Event::on(ShortLink::class, ShortLink::EVENT_BEFORE_SAVE, $observe);
            Event::on(ShortLink::class, ShortLink::EVENT_AFTER_SAVE, $observe);
            $start = time();
            if ($case === 'native') {
                self::assertTrue((new Duplicate())->performAction(ShortLink::find()->siteId($site)->id($source->id)->with($eager ? ['author'] : null)));
                $copy = ShortLink::find()->siteId($site)->slug($source->slug . '-1')->status(null)->one();
                self::assertInstanceOf(ShortLink::class, $copy);
            } else {
                $copy = Craft::$app->elements->duplicateElement($source, $attributes);
            }
            $this->trackShortLinkForCleanup($copy);
        } finally {
            Event::off(Elements::class, Elements::EVENT_BEFORE_SAVE_ELEMENT, $warm);
            Event::off(ShortLink::class, ShortLink::EVENT_BEFORE_SAVE, $observe);
            Event::off(ShortLink::class, ShortLink::EVENT_AFTER_SAVE, $observe);
            $identity->setIdentity($previous);
        }

        self::assertSame($site, array_key_first($events));
        self::assertSame($author, $copy->authorId);
        self::assertSame($author, $copy->getAuthor()?->id);
        self::assertNotNull($copy->postDate);
        $date = $copy->postDate->getTimestamp();
        if ($case === 'undated' || (array_key_exists('postDate', $attributes) && $attributes['postDate'] === null)) {
            self::assertGreaterThanOrEqual($start, $date);
            self::assertLessThanOrEqual(time(), $date);
        } else {
            self::assertSame(($attributes['postDate'] ?? $source->postDate)->getTimestamp(), $date);
        }
        $row = (new Query())->from('{{%shortlinkmanager}}')->where(['id' => $copy->id])->one();
        self::assertSame($author, $row['authorId']);
        self::assertSame(Db::prepareDateForDb($copy->postDate), $row['postDate']);
        foreach (Craft::$app->sites->getAllSiteIds() as $id) {
            self::assertSame([
                [ShortLink::EVENT_BEFORE_SAVE, $author, $author, $date],
                [ShortLink::EVENT_AFTER_SAVE, $author, $author, $date],
            ], $events[$id]);
            $fresh = $this->reload($copy->id, $id);
            self::assertSame($author, $fresh->authorId);
            self::assertSame($author, $fresh->getAuthor()?->id);
            self::assertSame($date, $fresh->postDate?->getTimestamp());
            self::assertSame($case !== 'replace', ShortLink::find()->siteId($id)->id($copy->id)->status('enabled')->exists());
        }
    }

    public function testFailedPropagationCanRetryWithIndependentNestedCopy(): void
    {
        $source = $this->seedShortLink();
        $source->postDate = new DateTime('2021-02-03');
        self::assertTrue($this->shortLinks->saveShortLink($source));
        $other = $this->seedShortLink();
        $nested = null;
        $reject = static function($event) use ($source): void {
            if ($event->sender->propagatingFrom && $event->sender->duplicateOf?->id === $source->id) {
                throw new RuntimeException('Stop duplicate');
            }
        };
        Event::on(ShortLink::class, ShortLink::EVENT_AFTER_SAVE, $reject);
        try {
            Craft::$app->elements->duplicateElement($source, ['postDate' => null]);
            self::fail('Expected propagation to fail');
        } catch (RuntimeException $e) {
            self::assertSame('Stop duplicate', $e->getMessage());
        } finally {
            Event::off(ShortLink::class, ShortLink::EVENT_AFTER_SAVE, $reject);
        }
        self::assertFalse(ShortLink::find()->status(null)->site('*')->slug($source->slug . '-1')->exists());
        $listener = function($event) use ($source, $other, &$nested): void {
            if (!$event->sender->propagatingFrom && $event->sender->duplicateOf?->id === $source->id) {
                $nested = Craft::$app->elements->duplicateElement($other, ['postDate' => new DateTime('2022-01-01')]);
                $this->trackShortLinkForCleanup($nested);
            }
        };
        Event::on(ShortLink::class, ShortLink::EVENT_AFTER_SAVE, $listener);
        try {
            $retry = Craft::$app->elements->duplicateElement($source, ['postDate' => null]);
            $this->trackShortLinkForCleanup($retry);
        } finally {
            Event::off(ShortLink::class, ShortLink::EVENT_AFTER_SAVE, $listener);
        }
        self::assertInstanceOf(ShortLink::class, $nested);
        self::assertSame($source->slug . '-1', $retry->slug);
        foreach (Craft::$app->sites->getAllSiteIds() as $id) {
            self::assertSame('2022-01-01', $this->reload($nested->id, $id)->postDate?->format('Y-m-d'));
            self::assertSame($retry->postDate->getTimestamp(), $this->reload($retry->id, $id)->postDate?->getTimestamp());
        }
    }

    private function reload(int $id, int $site, bool $eager = false): ShortLink
    {
        $link = ShortLink::find()->id($id)->siteId($site)->status(null)->with($eager ? ['author'] : null)->one();
        self::assertInstanceOf(ShortLink::class, $link);
        return $link;
    }
}
