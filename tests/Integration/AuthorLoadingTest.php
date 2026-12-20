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

/**
 * @since 5.31.0
 */
final class AuthorLoadingTest extends TestCase
{
    public function testExplicitLoadingBatchesUsersBeforePhpAndTwigConsumption(): void
    {
        $first = $this->createTestUser(self::MARKER)->id;
        $second = $this->createTestUser(self::MARKER)->id;
        $authors = [$first, $first, $second, null];
        $ids = array_map($this->linkWithAuthor(...), $authors);
        $query = ShortLink::find()->id($ids)->orderBy(['elements.id' => SORT_ASC]);
        $lazy = $this->reads((clone $query)->all(...), 0);
        self::assertSame($authors, $this->reads(fn() => array_map(fn($l) => $l->author?->id, $lazy), 3));

        $loaded = $this->reads($query->with(['author'])->all(...), null, $loading);
        self::assertSame($ids, array_column($loaded, 'id'));
        $this->reads(function() use ($loaded, $authors) {
            foreach ($loaded as $i => $link) {
                self::assertSame($authors[$i], $link->getAuthor()?->id);
                self::assertSame($authors[$i], $link->author?->id);
                self::assertSame($authors[$i], $link->getAuthor()?->id);
            }
            $twig = '{% for l in links %}{{ l.author.id ?? 0 }}/{{ l.getAuthor().id ?? 0 }};{% endfor %}';
            self::assertSame("$authors[0]/$authors[0];$authors[1]/$authors[1];$authors[2]/$authors[2];0/0;",
                Craft::$app->view->renderString($twig, ['links' => $loaded]));
        }, 0);
        self::assertSame(1, $loading);
        $loaded[0]->author->username = 'local';
        self::assertNotSame('local', $loaded[1]->author->username);
        self::assertNotSame($loaded[0]->author, $loaded[1]->author);
    }

    public function testOnlyExplicitResultsHoldASnapshotAndChangesUseTheCurrentId(): void
    {
        $user = $this->createTestUser(self::MARKER);
        $other = $this->createTestUser(self::MARKER);
        $query = ShortLink::find()->id($this->linkWithAuthor($user->id));
        $lazy = (clone $query)->one();
        self::assertInstanceOf(ShortLink::class, $lazy);
        $loaded = $query->with(['author'])->one();
        self::assertInstanceOf(ShortLink::class, $loaded);
        $name = $lazy->author->username;
        $user->username = 'updated-' . $user->id;
        self::assertTrue(Craft::$app->elements->saveElement($user));
        self::assertSame($user->username, $lazy->getAuthor()->username);
        self::assertSame($name, $loaded->author->username);
        $copy = clone $loaded;
        self::assertNotSame($loaded->author, $copy->author);
        foreach ([$other->id, null, $user->id] as $id) {
            $copy->authorId = $loaded->authorId = $id;
            self::assertSame($id, $copy->author?->id);
            self::assertSame($id, $loaded->getAuthor()?->id);
        }
        self::assertSame($user->username, $loaded->author->username);
        self::assertTrue($this->shortLinks->saveShortLink($loaded));
        self::assertSame($user->id, $query->one()->getAuthor()->id);
    }

    public function testTrashedAuthorIsANullSnapshotUntilReassigned(): void
    {
        $user = $this->createTestUser(self::MARKER);
        $id = $this->linkWithAuthor($user->id);
        self::assertTrue(Craft::$app->elements->deleteElement($user));
        $query = ShortLink::find()->id($id);
        self::assertNull((clone $query)->one()->getAuthor());
        $link = $query->with(['author'])->one();
        self::assertInstanceOf(ShortLink::class, $link);
        self::assertSame($user->id, $link->authorId);
        $this->reads(function() use ($link) {
            self::assertNull($link->author);
            self::assertNull($link->getAuthor());
        }, 0);
        $link->authorId = 1;
        self::assertSame(1, $link->author->id);
    }

    public function testPageSiteProjectionAndOtherPlansKeepTheirOwnSemantics(): void
    {
        $uid = $this->createTestUser(self::MARKER)->id;
        $ids = [$this->linkWithAuthor($uid), $this->linkWithAuthor(null)];
        $query = ShortLink::find()->id($ids)->orderBy(['elements.id' => SORT_DESC]);
        $page = (clone $query)->offset(1)->limit(1)->with(['localized', 'author'])->all();
        self::assertSame([$ids[0]], array_column($page, 'id'));
        self::assertCount(7, $page[0]->getEagerLoadedElements('localized'));
        $this->reads(fn() => self::assertSame($uid, $page[0]->author->id), 0);
        $columns = ['elements.id', 'elements_sites.siteId'];
        $explicit = (clone $query)->with(['author']);
        $blank = $this->reads(function() use ($explicit, $columns, $ids, $uid) {
            self::assertSame(array_reverse($ids), (clone $explicit)->ids());
            self::assertSame(2, (int)(clone $explicit)->count());
            self::assertTrue((clone $explicit)->exists());
            self::assertSame([], (clone $explicit)->id([])->all());
            self::assertSame([null, $uid], array_column((clone $explicit)->asArray()->all(), 'authorId'));
            self::assertNull((clone $explicit)->select($columns)->all()[1]->author);
            $blank = (clone $explicit)->id($ids[1])->one();
            self::assertInstanceOf(ShortLink::class, $blank);
            self::assertNull($blank->author);
            $blank->authorId = $uid;
            return $blank;
        }, 0);
        self::assertSame($uid, $blank->author->id);
        $partial = $explicit->select([...$columns, 'shortlinkmanager.authorId'])->siteId([1, 8]);
        $links = $this->reads($partial->all(...), 2);
        self::assertCount(4, $links);
        $this->reads(function() use ($links, $ids, $uid) {
            foreach ($links as $link) {
                self::assertSame($link->id === $ids[0] ? $uid : null, $link->author?->id);
            }
        }, 0);
        foreach (['author as writer', ['author', ['status' => null]], 'author.photo'] as $plan) {
            $this->reads((clone $query)->with([$plan])->all(...), 0);
        }
    }

    private function linkWithAuthor(?int $id): int
    {
        $link = $this->seedShortLink();
        $link->authorId = $id;
        self::assertTrue($this->shortLinks->saveShortLink($link));
        return $link->id;
    }

    private function reads(callable $operation, ?int $expected, ?int &$actual = null): mixed
    {
        $pdo = Craft::$app->getDb()->pdo;
        $previous = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
        $counts = (object)['reads' => 0];
        try {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AuthorReadStatement::class, [$counts]]);
            $result = $operation();
            $actual = $counts->reads;
            if ($expected !== null) {
                self::assertSame($expected, $actual, 'User SELECT statements');
            }
            return $result;
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previous);
        }
    }
}

/**
 * @since 5.31.0
 */
final class AuthorReadStatement extends PDOStatement
{
    protected function __construct(private readonly object $counts)
    {
    }

    public function execute(?array $params = null): bool
    {
        $sql = str_replace(['"', '`'], '', $this->queryString);
        if (str_starts_with($sql, 'SELECT') && str_contains($sql, 'JOIN users ')) {
            $this->counts->reads++;
        }

        return parent::execute($params);
    }
}
