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
use craft\web\Request;
use craft\web\Response;
use lindemannrock\shortlinkmanager\controllers\ShortlinksController;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\records\ShortLinkTagRecord;
use lindemannrock\shortlinkmanager\records\TagRecord;
use lindemannrock\shortlinkmanager\ShortLinkManager;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @since 5.31.0
 */
final class BulkTagActionsTest extends TestCase
{
    public static function operations(): array
    {
        return [
            'add missing pairs' => ['Add', true],
            'remove matching names' => ['Remove', true],
            'clear selected only' => ['Clear', true],
            'already present' => ['Add', false],
            'already absent' => ['Remove', false],
            'already empty' => ['Clear', false],
        ];
    }

    /**
     * @param 'Add'|'Remove'|'Clear' $action
     */
    #[DataProvider('operations')]
    public function testSelectedLinksUseOnePivotReadAndOnlyRequiredChanges(string $action, bool $changes): void
    {
        $this->actingAs(Craft::$app->getUsers()->getUserById(1));
        $taxonomy = ShortLinkManager::$plugin->taxonomy;
        $prefix = bin2hex(random_bytes(5));
        $keep = "$prefix Keep";
        $first = "$prefix First";
        $second = "$prefix Second";
        $names = [$keep, $first, $second];
        $ids = [];
        $expected = [];
        try {
            for ($i = 0; $i < 5; $i++) {
                $id = (int)$this->seedShortLink()->id;
                $ids[] = $id;
                $initial = match (true) {
                    $i === 4 => $names,
                    !$changes => match ($action) {
                        'Add' => $names,
                        'Remove' => [$keep],
                        'Clear' => [],
                    },
                    $action === 'Add' => $i % 2 ? [$keep] : [$keep, $first],
                    default => $i % 2 ? $names : [$keep, $first],
                };
                $taxonomy->syncShortLinkTagsByNames($id, $initial);
                $expected[$id] = $i === 4 ? $names : match ($action) {
                    'Add' => $names,
                    'Remove' => [$keep],
                    'Clear' => [],
                };
            }
            $before = $this->relationships($ids);
            $selection = array_slice($ids, 0, 4);
            $selection[] = $ids[0];
            $tags = " $first , " . strtoupper($first) . ", $second, $second ";
            $sql = $this->performAction($action, $selection, $tags);
            $after = $this->relationships($ids);
            foreach ($expected as $id => $tags) {
                $link = ShortLink::find()->id($id)->status(null)->one();
                self::assertInstanceOf(ShortLink::class, $link);
                self::assertEqualsCanonicalizing($tags, $link->tagNames);
            }
            self::assertCount($changes && $action === 'Add' ? 6 : 0, array_diff_key($after, $before));
            self::assertCount(count($after), array_unique(array_column($after, 'uid')));
            foreach (array_diff_key($after, $before) as $row) {
                self::assertNotEmpty($row['uid']);
                self::assertNotEmpty($row['dateCreated']);
                self::assertNotEmpty($row['dateUpdated']);
            }
            foreach (array_intersect_key($before, $after) as $id => $row) {
                self::assertSame($row, $after[$id]);
            }
            self::assertSame($changes ? match ($action) {
                'Add', 'Remove' => 6,
                'Clear' => 10,
            } : 0, $sql->affected);
            self::assertSame($changes ? 1 : 0, $sql->writes);
            self::assertSame(1, $sql->reads);
        } finally {
            $taxonomy->deleteTagsByIds(TagRecord::find()->select('id')->where(['name' => $names])->column());
        }
    }

    private function relationships(array $ids): array
    {
        return ShortLinkTagRecord::find()->where(['shortLinkId' => $ids])->indexBy('id')->asArray()->all();
    }

    private function performAction(string $action, array $ids, string $tags): object
    {
        $app = Craft::$app;
        $request = $app->getRequest();
        $response = $app->getResponse();
        $pdo = $app->getDb()->pdo;
        $previous = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
        $sql = (object)['reads' => 0, 'writes' => 0, 'affected' => 0];
        try {
            $post = new class() extends Request {
                public function getIsPost(): bool
                {
                    return true;
                }

                public function getAcceptsJson(): bool
                {
                    return true;
                }
            };
            $post->setBodyParams(compact('ids', 'tags'));
            $app->set('request', $post);
            $app->set('response', new Response());
            $controller = new ShortlinksController('shortlinks', ShortLinkManager::$plugin);
            $pivot = $app->getDb()->getSchema()->getRawTableName(ShortLinkTagRecord::tableName());
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TagPivotStatement::class, [$sql, $pivot]]);
            $result = $controller->{'actionBulk' . $action . 'Tags'}();
            self::assertTrue($result->data['success']);

            return $sql;
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previous);
            $app->set('response', $response);
            $app->set('request', $request);
        }
    }
}

/**
 * @since 5.31.0
 */
final class TagPivotStatement extends PDOStatement
{
    protected function __construct(private readonly object $counts, private readonly string $pivot)
    {
    }

    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        if (str_contains($this->queryString, $this->pivot)) {
            // Yii schema queries mention the pivot in a predicate, not as a table source.
            $table = preg_quote($this->pivot, '/');
            if (preg_match('/^\s*(?:SELECT|WITH)\b/i', $this->queryString)
                && preg_match('/\b(?:FROM|JOIN)\s+(?:[`"]?\w+[`"]?\.)?[`"]?' . $table . '\b/i', $this->queryString)) {
                $this->counts->reads++;
            } elseif (preg_match('/^(INSERT|UPDATE|DELETE)/', $this->queryString)) {
                $this->counts->writes++;
                $this->counts->affected += $this->rowCount();
            }
        }

        return $result;
    }
}
