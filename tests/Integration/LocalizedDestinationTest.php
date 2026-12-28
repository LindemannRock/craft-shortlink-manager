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
use craft\base\ElementInterface;
use craft\behaviors\FieldLayoutBehavior;
use craft\db\Query;
use craft\elements\actions\Duplicate;
use craft\elements\Category;
use craft\elements\Entry;
use craft\enums\PropagationMethod;
use craft\errors\GqlException;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\models\CategoryGroup;
use craft\models\CategoryGroup_SiteSettings;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\GqlSchema;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\services\Elements;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\shortlinkmanager\controllers\AnalyticsController;
use lindemannrock\shortlinkmanager\controllers\RedirectController;
use lindemannrock\shortlinkmanager\elements\db\ShortLinkQuery;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\fields\ShortLinkField;
use lindemannrock\shortlinkmanager\gql\resolvers\ShortLinkResolver;
use lindemannrock\shortlinkmanager\records\ShortLinkContentRecord;
use lindemannrock\shortlinkmanager\services\ServdStaticCacheService;
use lindemannrock\shortlinkmanager\ShortLinkManager;
use lindemannrock\shortlinkmanager\tests\Support\ExportsShortLinks;
use lindemannrock\shortlinkmanager\tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use yii\base\Event;

/**
 * Manual and automatic destinations through Craft's real owner and link propagation.
 *
 * @since 5.31.0
 */
final class LocalizedDestinationTest extends TestCase
{
    use ExportsShortLinks;

    #[TestWith([ShortLink::STATUS_ENABLED, false])]
    #[TestWith([ShortLink::STATUS_DISABLED, true])]
    #[TestWith([ShortLink::STATUS_EXPIRED, false])]
    #[TestWith([ShortLink::STATUS_PENDING, true])]
    public function testAutomaticOwnerAfterSiteExpansion(string $status, bool $queued): void
    {
        self::assertSame(constant('CRAFT_BASE_PATH'), $_SERVER['SHORTLINK_MANAGER_TEST_PROJECT_ROOT'] ?? null);
        self::assertMatchesRegularExpression('~/shortlink-manager-fixture-[a-f0-9]{16}$~', constant('CRAFT_BASE_PATH'));
        $this->withChannel(function(Entry $entry) use ($status, $queued): void {
            $enabled = $status !== ShortLink::STATUS_DISABLED;
            $app = Craft::$app;
            $owner = $this->newOwner($entry, $app->sites->getPrimarySite()->id);
            $this->saveOwner($owner);
            $link = $this->shortLinks->createShortLink([
                'element' => $owner,
                'shortLinkType' => 'auto',
                'enabled' => $enabled,
            ]);
            self::assertInstanceOf(ShortLink::class, $link);
            $this->trackShortLinkForCleanup($link);
            if ($status === ShortLink::STATUS_PENDING || $status === ShortLink::STATUS_EXPIRED) {
                $link->postDate = new \DateTime($status === ShortLink::STATUS_PENDING ? '+1 day' : '-2 days');
                $link->dateExpired = $status === ShortLink::STATUS_EXPIRED ? new \DateTime('-1 day') : null;
                self::assertTrue($this->shortLinks->saveShortLink($link));
            }
            $siblingId = $app->sites->getAllSiteIds()[1];
            $sibling = static fn() => ShortLink::find()->id($link->id)->siteId($siblingId)->status(null)->one();
            $disabled = $sibling();
            $disabled->setEnabledForSite(false);
            self::assertTrue($this->shortLinks->saveShortLink($disabled));

            $site = new \craft\models\Site([
                'name' => 'New translation',
                'handle' => 'newTranslation',
                'language' => 'sv',
                'baseUrl' => 'https://sv.example.org/',
                'groupId' => $app->sites->getPrimarySite()->groupId,
            ]);
            self::assertTrue($app->sites->saveSite($site));
            try {
                $app->getIsMultiSite(true);
                $app->getIsMultiSite(true, true);
                $criteria = ['id' => $link->id, 'siteId' => $owner->siteId, 'status' => null];
                if ($queued) {
                    $queue = $app->getQueue();
                    self::assertInstanceOf(\craft\queue\Queue::class, $queue);
                    $job = $queue->push(new \craft\queue\jobs\ResaveElements([
                        'elementType' => ShortLink::class,
                        'criteria' => $criteria,
                    ]));
                    self::assertNotNull($job);
                    try {
                        self::assertTrue($queue->executeJob($job));
                        self::assertTrue($queue->isDone($job));
                    } finally {
                        $queue->release($job);
                    }
                } else {
                    $app->elements->resaveElements(ShortLink::find()->id($link->id)->siteId($owner->siteId)->status(null));
                }
                $local = static fn() => ShortLink::find()->id($link->id)->siteId($site->id)->status(null)->one();
                $content = (new Query())->from('{{%shortlinkmanager_content}}')
                    ->where(['shortLinkId' => $link->id, 'siteId' => $site->id]);
                self::assertFalse(Entry::find()->id($owner->id)->siteId($site->id)->status(null)->exists());
                self::assertFalse($content->exists());
                self::assertTrue($local()->getEnabledForSite());
                self::assertNull($local()->destinationUrl);

                $section = $owner->getSection();
                $section->setSiteSettings([...array_values($section->getSiteSettings()), new Section_SiteSettings([
                    'siteId' => $site->id,
                    'hasUrls' => true,
                    'enabledByDefault' => true,
                    'uriFormat' => 'stories/{slug}',
                    'template' => 'article',
                ])]);
                self::assertTrue($app->entries->saveSection($section));
                $origin = static fn() => Entry::find()->id($owner->id)->siteId($owner->siteId)->one();
                if ($queued) {
                    // A failed local validation leaves the owner available for a direct retry.
                    $reject = static function($event) use ($site): void {
                        if ($event->sender->siteId === $site->id) {
                            $event->sender->addError('destinationUrl', 'Rejected by validator');
                        }
                    };
                    Event::on(ShortLink::class, ShortLink::EVENT_AFTER_VALIDATE, $reject);
                    try {
                        $this->saveOwner($origin());
                    } finally {
                        Event::off(ShortLink::class, ShortLink::EVENT_AFTER_VALIDATE, $reject);
                    }
                    self::assertFalse($content->exists());
                    $this->saveOwner(Entry::find()->id($owner->id)->siteId($site->id)->one(), false);
                } else {
                    $transaction = $app->db->beginTransaction();
                    try {
                        $this->saveOwner($origin());
                        self::assertTrue($content->exists());
                    } finally {
                        $transaction->rollBack();
                    }
                    self::assertFalse($content->exists());
                    $this->saveOwner($origin());
                }
                $translation = Entry::find()->id($owner->id)->siteId($site->id)->one();
                self::assertInstanceOf(Entry::class, $translation);
                foreach ([null, 'translated', 'translated'] as $slug) {
                    if ($slug !== null) {
                        $translation->slug = $slug;
                        $this->saveOwner($translation);
                    }
                    $fresh = $local();
                    self::assertSame($translation->getUrl(), $fresh->destinationUrl);
                    self::assertSame($owner->id, $fresh->elementId);
                    self::assertSame(Entry::class, $fresh->elementType);
                    self::assertSame($enabled, $fresh->enabled);
                    self::assertSame($status, $fresh->getStatus());
                    self::assertTrue(ShortLink::find()->id($link->id)->siteId($site->id)->status($status)->exists());
                    self::assertTrue($fresh->getEnabledForSite());
                    $existing = $sibling();
                    self::assertFalse($existing->getEnabledForSite());
                    self::assertSame($owner->id, $existing->elementId);
                    self::assertSame($disabled->destinationUrl, $existing->destinationUrl);
                    $row = $content->one();
                    self::assertSame($owner->id, (int)$row['elementId']);
                    self::assertSame(Entry::class, $row['elementType']);
                    self::assertSame($translation->getUrl(), $row['destinationUrl']);
                }
            } finally {
                self::assertTrue($app->sites->deleteSite($site));
                $app->getIsMultiSite(true);
                $app->getIsMultiSite(true, true);
            }
        }, attachField: false);
    }

    public function testDisabledAutomaticLinkUsesLocalizedEntryUrls(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $sites = Craft::$app->sites->getAllSiteIds();
            $target = $this->newOwner($entry, $sites[1] ?? $sites[0]);
            $this->saveOwner($target);
            $link = $this->shortLinks->createShortLink([
                'element' => $target,
                'siteId' => $target->siteId,
                'shortLinkType' => 'auto',
                'enabled' => false,
            ]);
            self::assertInstanceOf(ShortLink::class, $link);
            $this->trackShortLinkForCleanup($link);
            self::assertFalse($link->enabled);
            self::assertTrue($link->getEnabledForSite());
            self::assertSame($target->siteId, $link->siteId);
            self::assertSame($target->getUrl(), $link->destinationUrl);
            foreach ($sites as $siteId) {
                $local = Entry::find()->id($target->id)->siteId($siteId)->one();
                self::assertInstanceOf(Entry::class, $local);
                $fresh = ShortLink::find()->id($link->id)->siteId($siteId)->status(null)->one();
                self::assertInstanceOf(ShortLink::class, $fresh);
                self::assertSame('auto', $fresh->shortLinkType);
                self::assertSame($target->id, $fresh->elementId);
                self::assertSame($local->getUrl(), $fresh->destinationUrl);
                self::assertFalse($fresh->enabled);
                self::assertTrue($fresh->getEnabledForSite());
                self::assertSame(ShortLink::STATUS_DISABLED, $fresh->getStatus());
            }
        });
    }

    #[TestWith([1])]
    #[TestWith([6])]
    #[TestWith([3])]
    public function testManualEntryStartsWithEachSitesUrl(int $origin): void
    {
        $this->withChannel(function(Entry $entry) use ($origin): void {
            $target = $this->newOwner($entry, $origin);
            $this->saveOwner($target);
            $link = $this->createManualLink($target);
            $this->assertManualDestinations($link, $target);
        });
    }

    #[TestWith(['actionIndex', 'direct'])]
    #[TestWith(['actionIndex', 'qr'])]
    #[TestWith(['actionGo', 'direct'])]
    #[TestWith(['actionGo', 'qr'])]
    #[TestWith(['graphql', 'graphql'])]
    public function testClickHistoryCapturesTheDeliveredSiteBeforeVisitorParameters(string $action, string $source): void
    {
        $this->withChannel(function(Entry $entry) use ($action, $source): void {
            $owner = $this->newOwner($entry, 1);
            $this->saveOwner($owner);
            $other = Entry::find()->id($owner->id)->siteId(2)->one();
            $link = $this->shortLinks->createShortLink([
                'element' => $other,
                'siteId' => 1,
                'type' => 'vanity',
                'code' => 'visit-' . bin2hex(random_bytes(5)),
            ]);
            self::assertNotNull($link);
            $this->trackShortLinkForCleanup($link);
            self::assertNotSame($owner->getUrl(), $other->getUrl());
            self::assertSame($other->getUrl(), $link->destinationUrl);

            $this->withSettings([
                'directRedirect' => true,
                'passQueryParams' => true,
                'enableAnalytics' => true,
                'enableGeoDetection' => false,
                'enabledIntegrations' => [],
            ], function() use ($action, $source, $owner, $other, $link): void {
                $app = Craft::$app;
                $request = $app->getRequest();
                $response = $app->getResponse();
                $site = $app->sites->getSiteById(1);
                $identity = $app->user->getIdentity();
                try {
                    $web = new Request();
                    $web->setUrl('/s/' . $link->slug);
                    $params = ['visitor' => 'private'];
                    $web->setQueryParams(['src' => $source] + ($action === 'actionGo'
                        ? ['__sl_query' => ['params' => $params]]
                        : $params));
                    $app->set('request', $web);
                    $app->set('response', new Response());
                    if ($action === 'graphql') {
                        $delivered = $this->resolveVisit($link, $site->uid);
                    } else {
                        $controller = new RedirectController('redirect', ShortLinkManager::$plugin);
                        $delivered = $controller->$action($link->slug, $site->handle)->headers->get('Location');
                    }
                    self::assertSame($owner->getUrl() . '?visitor=private', $delivered);
                    self::assertSame(1, $this->fetchHitsFromDb($link->id));
                    $rows = (new Query())->from('{{%shortlinkmanager_analytics}}')->where(['linkId' => $link->id])->all();
                    self::assertCount(1, $rows);
                    self::assertSame(1, (int)$rows[0]['siteId']);
                    self::assertSame($source, json_decode($rows[0]['metadata'], true)['source']);
                    self::assertSame($owner->getUrl(), $rows[0]['destinationUrl']);
                    self::assertSame($other->getUrl(), $this->shortLinks->getById($link->id, 1)->destinationUrl);
                    $report = $this->analytics->getLinkAnalytics($link->id, 'all', 1);
                    self::assertSame($owner->getUrl(), $report['recentClicks'][0]['destinationUrl']);
                    $this->assertClickExport($link, $owner->getUrl());
                } finally {
                    $app->user->setIdentity($identity);
                    $app->set('request', $request);
                    $app->set('response', $response);
                }
            });
        }, attachField: false);
    }

    private function resolveVisit(ShortLink $link, string $siteUid): string
    {
        $gql = Craft::$app->getGql();
        try {
            $previous = $gql->getActiveSchema();
        } catch (GqlException) {
            $previous = null;
        }
        $schema = new GqlSchema(['scope' => ['shortlinkManager.all:read', "sites.$siteUid:read"]]);
        try {
            $gql->setActiveSchema($schema);
            $result = $gql->executeQuery($schema, '{ visit: shortlinkManagerResolveShortlink(code: "' . $link->slug .
                '", siteId: 1, queryString: "visitor=private") { resolvedDestinationUrl } }');
            self::assertArrayNotHasKey('errors', $result);
            return $result['data']['visit']['resolvedDestinationUrl'];
        } finally {
            $gql->setActiveSchema($previous);
        }
    }

    private function assertClickExport(ShortLink $link, string $destination): void
    {
        $app = Craft::$app;
        $this->actingAs($app->users->getUserById(1));
        $post = new class() extends Request {
            public function getIsPost(): bool
            {
                return true;
            }
        };
        $post->setBodyParams(['linkId' => $link->id, 'format' => 'csv', 'dateRange' => 'all']);
        $app->set('request', $post);
        $app->set('response', new Response());
        $csv = (new AnalyticsController('analytics', ShortLinkManager::$plugin))->actionExport()->content;
        $lines = explode("\n", trim($csv));
        self::assertCount(2, $lines);
        $row = str_getcsv($lines[1], escape: '');
        self::assertSame($link->code, $row[1]);
        self::assertSame($destination, $row[6]);
    }

    public function testFieldGraphqlResolvesFieldManagedShortLinkObject(): void
    {
        $this->withChannel(function(Entry $entry, string $handle): void {
            $code = 'sl-test-graphql-field';
            $element = $this->newOwner($entry, 1);
            $element->setFieldValue($handle, $code);
            $this->saveOwner($element);
            $field = Craft::$app->fields->getFieldByHandle($handle);
            self::assertInstanceOf(ShortLinkField::class, $field);
            $definition = $field->getContentGqlType();

            self::assertIsArray($definition);
            self::assertSame($handle, $definition['name']);
            self::assertIsCallable($definition['resolve']);

            $resolved = $definition['resolve']($element);

            self::assertIsArray($resolved);
            self::assertSame($code, $resolved['code']);
            self::assertSame($code, $resolved['slug']);
            self::assertSame('auto', $resolved['shortLinkType']);
            self::assertSame($element->getUrl(), $resolved['destinationUrl']);
            self::assertSame($element->getUrl(), $resolved['resolvedDestinationUrl']);
            self::assertArrayHasKey('url', $resolved);
            self::assertArrayHasKey('qrCodeUrl', $resolved);
            $element->setEnabledForSite(false);
            $this->saveOwner($element, false);
            $unavailable = $definition['resolve']($element);
            self::assertSame($code, $unavailable['code']);
            self::assertNull($unavailable['destinationUrl']);
            self::assertNull($unavailable['resolvedDestinationUrl']);
        });
    }

    public function testLocalPublicationControlsDeliveryWithoutChangingTheLink(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $owner = $this->newOwner($entry, 1);
            $this->saveOwner($owner);
            $target = Entry::find()->id($owner->id)->siteId(2)->one();
            $target->setEnabledForSite(false);
            $this->saveOwner($target, false);
            $manual = $this->createManualLink($owner);
            $local = $this->shortLinks->getById($manual->id, 2);
            self::assertSame($target->getUrl(), $local->destinationUrl);
            foreach ([false, true, false] as $enabled) {
                $target->setEnabledForSite($enabled);
                $this->saveOwner($target, false);
                $expected = $enabled ? $target->getUrl() : null;
                $row = ShortLinkResolver::toArray($local, $local->destinationUrl);
                self::assertSame($expected, $row['destinationUrl']);
                self::assertSame($expected, $row['resolvedDestinationUrl']);
                $export = $this->exportRows()[$manual->code];
                self::assertSame($expected ?? '', $export[2]['destinationUrl']);
                self::assertSame('1', $export[2]['enabled']);
                self::assertSame($owner->getUrl(), $export[1]['destinationUrl']);
                self::assertSame($target->getUrl(), $this->shortLinks->getById($manual->id, 2)->destinationUrl);
            }
        }, attachField: false);
    }

    public function testUnavailableTargetStopsLandingAndForwardingBeforeTracking(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $owner = $this->newOwner($entry, 1);
            $owner->expiryDate = new \DateTime('-1 day');
            $owner->postDate = new \DateTime('-2 days');
            $this->saveOwner($owner);
            $link = $this->createManualLink($owner);
            $this->withSettings(['notFoundRedirectUrl' => 'https://example.test/unavailable'], function() use ($link): void {
                $app = Craft::$app;
                $request = $app->getRequest();
                $response = $app->getResponse();
                try {
                    $web = new Request();
                    $web->setUrl('/s/' . $link->slug);
                    $app->set('request', $web);
                    foreach (['actionIndex', 'actionGo'] as $action) {
                        $app->set('response', new Response());
                        $controller = new RedirectController('redirect', ShortLinkManager::$plugin);
                        $result = $controller->$action($link->slug, $app->sites->getSiteById(1)->handle);
                        self::assertSame(302, $result->getStatusCode());
                        self::assertSame('https://example.test/unavailable', $result->headers->get('Location'));
                        self::assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
                    }
                } finally {
                    $app->set('request', $request);
                    $app->set('response', $response);
                }
            });
            self::assertSame(0, $this->fetchHitsFromDb($link->id));
            self::assertSame(0, $this->countRows('{{%shortlinkmanager_analytics}}', ['linkId' => $link->id]));
        }, attachField: false);
    }

    public function testManualEntryKeepsOriginUrlForMissingAndUrllessTranslations(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $target = $this->newOwner($entry, 3);
            $this->saveOwner($target);
            $withoutUrl = Entry::find()->id($target->id)->siteId(2)->one();
            self::assertInstanceOf(Entry::class, $withoutUrl);
            self::assertNull($withoutUrl->getUrl());
            self::assertNull(Entry::find()->id($target->id)->siteId(4)->one());
            $this->assertManualDestinations($this->createManualLink($target), $target);
        }, 3, urlLessSite: 2);
    }

    #[TestWith([1, 1])]
    #[TestWith([1, 8])]
    #[TestWith([6, 8])]
    public function testEveryAutomaticCodeFollowsItsLocalOwner(int $origin, int $sites): void
    {
        $this->withChannel(function(Entry $entry) use ($origin): void {
            $owner = $this->newOwner($entry, $origin);
            $this->saveOwner($owner);
            $field = $this->shortLinks->getByElement($owner);
            self::assertInstanceOf(ShortLink::class, $field);
            $extra = $this->shortLinks->createShortLink([
                'element' => $owner,
                'shortLinkType' => 'auto',
                'code' => 'sl-test-extra',
                'type' => 'vanity',
            ]);
            self::assertInstanceOf(ShortLink::class, $extra);
            $this->trackShortLinkForCleanup($extra);
            $this->assertLocalizedCopy($extra, $origin, 'sl-test-extra-1');
            $winner = $this->shortLinks->getByElement($owner);
            self::assertSame('sl-test-extra-1', $winner->slug);
            $codes = [$field->slug, $extra->slug, $winner->slug];
            foreach ($codes as $code) {
                self::assertSame($owner->getUrl(), $this->shortLinks->getByCode($code, $origin)->destinationUrl);
            }
            $transaction = Craft::$app->db->beginTransaction();
            try {
                $owner->slug = 'temporary';
                $this->saveOwner($owner, false);
                foreach ($codes as $code) {
                    self::assertSame($owner->getUrl(), $this->shortLinks->getByCode($code, $origin)->destinationUrl);
                }
            } finally {
                $transaction->rollBack();
            }
            $owner = Entry::find()->id($owner->id)->siteId($origin)->one();
            foreach ($codes as $code) {
                self::assertSame($owner->getUrl(), $this->shortLinks->getByCode($code, $origin)->destinationUrl);
            }
            $owner->slug = 'moved';
            $this->saveOwner($owner, false);
            self::assertSame($winner->id, $this->shortLinks->getByElement($owner)->id);
            foreach ($codes as $code) {
                self::assertSame($owner->getUrl(), $this->shortLinks->getByCode($code, $origin)->destinationUrl);
                self::assertSame($owner->getUrl(), ShortLink::find()->slug($code)->siteId($origin)->one()->destinationUrl);
            }
        }, $sites, false);
    }

    public function testQueuedOwnerSaveRetriesOnlyTheRejectedCode(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $owner = $this->newOwner($entry, 6);
            $this->saveOwner($owner);
            $original = $this->shortLinks->getByElement($owner);
            $extra = $this->shortLinks->createShortLink(['element' => $owner, 'shortLinkType' => 'auto']);
            self::assertInstanceOf(ShortLink::class, $extra);
            $this->trackShortLinkForCleanup($extra);
            $reject = static function($event) use ($original): void {
                if ($event->sender->id === $original->id) {
                    $event->sender->addError('destinationUrl', 'Rejected by validator');
                }
            };
            Event::on(ShortLink::class, ShortLink::EVENT_AFTER_VALIDATE, $reject);
            try {
                $owner->slug = 'retry';
                $this->saveOwner($owner, false);
            } finally {
                Event::off(ShortLink::class, ShortLink::EVENT_AFTER_VALIDATE, $reject);
            }
            self::assertSame($original->destinationUrl, $this->shortLinks->getById($original->id, 6)->destinationUrl);
            self::assertSame($owner->getUrl(), $this->shortLinks->getById($extra->id, 6)->destinationUrl);

            $queue = Craft::$app->getQueue();
            self::assertInstanceOf(\craft\queue\Queue::class, $queue);
            $job = $queue->push(new \craft\queue\jobs\ResaveElements([
                'elementType' => Entry::class,
                'criteria' => ['id' => $owner->id, 'siteId' => 6, 'status' => null],
            ]));
            self::assertNotNull($job);
            $saved = [];
            $record = static function($event) use (&$saved): void {
                $saved[] = $event->sender->id;
            };
            Event::on(ShortLink::class, ShortLink::EVENT_AFTER_SAVE, $record);
            try {
                self::assertTrue($queue->executeJob($job));
                self::assertTrue($queue->isDone($job));
            } finally {
                Event::off(ShortLink::class, ShortLink::EVENT_AFTER_SAVE, $record);
                $queue->release($job);
            }
            self::assertSame([$original->id], $saved);
            self::assertSame($owner->getUrl(), $this->shortLinks->getById($original->id, 6)->destinationUrl);
        }, 8, false);
    }

    public function testManualSiteSelectionsSurviveResavingAndDuplication(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $first = $this->newOwner($entry, 1);
            $second = $this->newOwner($entry, 6);
            $this->saveOwner($first);
            $this->saveOwner($second);
            $link = $this->createManualLink($first);
            $arabic = $this->shortLinks->getById($link->id, 6);
            $arabic->elementId = $second->id;
            $arabic->destinationUrl = $second->getUrl();
            self::assertTrue($this->shortLinks->saveShortLink($arabic));
            $french = $this->shortLinks->getById($link->id, 3);
            $french->elementId = $french->elementType = null;
            $french->destinationUrl = 'https://example.test/fr/custom';
            self::assertTrue($this->shortLinks->saveShortLink($french));
            self::assertTrue($this->shortLinks->saveShortLink($link));
            foreach ([3, 6] as $siteId) {
                $translation = Entry::find()->id($first->id)->siteId($siteId)->one();
                $translation->slug = 'unrelated-' . $siteId;
                $this->saveOwner($translation, false);
            }
            $second->slug = 'attached';
            $this->saveOwner($second, false);
            foreach ([1 => $first, 6 => $second, 3 => null] as $siteId => $target) {
                $fresh = $this->shortLinks->getByCode($link->slug, $siteId);
                self::assertSame($target?->id, $fresh->elementId);
                self::assertSame($target?->getUrl() ?? $french->destinationUrl, $fresh->destinationUrl);
            }
            $this->assertLocalizedCopy($link, 6, $link->slug . '-1');
        });
    }

    public function testManualSiblingFailureRollsBackBeforeRetry(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $target = $this->newOwner($entry, 6);
            $this->saveOwner($target);
            $this->assertFailedCreationRollsBack($target);
            $this->assertManualDestinations($this->createManualLink($target), $target);
        });
    }

    private function assertFailedCreationRollsBack(ElementInterface $target): void
    {
        $reject = static function($event): void {
            if ($event->element instanceof ShortLink && $event->element->propagating && $event->element->siteId === 3) {
                throw new \RuntimeException('Reject sibling');
            }
        };
        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $reject);
        try {
            $this->createManualLink($target);
            self::fail('Expected the sibling exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Reject sibling', $exception->getMessage());
        } finally {
            Event::off(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $reject);
        }
        self::assertNull($this->shortLinks->getByCode('sl-test-manual-target'));
        self::assertFalse(ShortLinkContentRecord::find()->where(['elementId' => $target->id])->exists());
    }

    public function testManualCategoryStartsWithLocalUrlsAndKeepsFallbackWithoutAUrl(): void
    {
        $this->withCategory(fn(Category $target) => $this->assertPickerDestinations($target));
    }

    public function testCategoryOwnerUpdatesAllStatusesAndRetriesRejectedLinks(): void
    {
        $this->withCategory(function(Category $target): void {
            $links = [];
            foreach (['enabled', 'disabled', 'expired', 'pending'] as $status) {
                $link = $this->shortLinks->createShortLink([
                    'element' => $target,
                    'shortLinkType' => 'auto',
                    'enabled' => $status !== 'disabled',
                ]);
                self::assertInstanceOf(ShortLink::class, $link);
                $this->trackShortLinkForCleanup($link);
                if ($status === 'expired' || $status === 'pending') {
                    $link->postDate = new \DateTime($status === 'pending' ? '+1 day' : '-2 days');
                    $link->dateExpired = $status === 'expired' ? new \DateTime('-1 day') : null;
                    self::assertTrue($this->shortLinks->saveShortLink($link));
                }
                $links[$status] = $link->id;
            }
            self::assertSame($links['pending'], $this->shortLinks->getByElement($target)->id);
            $fresh = static fn(int $id) => ShortLink::find()->id($id)->siteId($target->siteId)->status(null)->one();
            $old = $target->getUrl();
            $target->slug = 'oak';
            $reject = static function($event) use ($links): void {
                if ($event->sender->id === $links['pending']) {
                    $event->sender->addError('destinationUrl', 'Rejected by validator');
                }
            };
            Event::on(ShortLink::class, ShortLink::EVENT_AFTER_VALIDATE, $reject);
            try {
                self::assertTrue(Craft::$app->elements->saveElement($target, true, false));
            } finally {
                Event::off(ShortLink::class, ShortLink::EVENT_AFTER_VALIDATE, $reject);
            }
            self::assertSame($old, $fresh($links['pending'])->destinationUrl);
            self::assertSame($target->getUrl(), $fresh($links['enabled'])->destinationUrl);
            self::assertTrue(Craft::$app->elements->saveElement($target, true, false));
            foreach ($links as $status => $id) {
                self::assertSame($status, $fresh($id)->getStatus());
                self::assertSame($target->getUrl(), $fresh($id)->destinationUrl);
            }
        });
    }

    private function withCategory(callable $test): void
    {
        $name = 'trees' . bin2hex(random_bytes(5));
        $group = new CategoryGroup(['name' => $name, 'handle' => $name]);
        $group->setSiteSettings(array_map(static fn($site) => new CategoryGroup_SiteSettings([
            'siteId' => $site->id,
            'hasUrls' => $site->id !== 2,
            'uriFormat' => $name . '/{slug}',
            'template' => 'tree',
        ]), Craft::$app->sites->getAllSites()));
        try {
            self::assertTrue(Craft::$app->categories->saveGroup($group));
            $target = new Category(['groupId' => $group->id, 'siteId' => 6, 'title' => 'Elm', 'slug' => 'elm']);
            self::assertTrue(Craft::$app->elements->saveElement($target));
            $this->trackElementForCleanup($target->id);
            $test($target);
        } finally {
            if ($group->id) {
                Craft::$app->categories->deleteGroup($group);
            }
        }
    }

    #[TestWith(['product'])]
    #[TestWith(['variant'])]
    public function testManualCommerceTargetUsesLocalProductUrlsAndKeepsSelection(string $kind): void
    {
        $commerce = Craft::$app->plugins->getPlugin('commerce');
        $pluginClass = 'craft\\commerce\\Plugin';
        if (!class_exists($pluginClass) || !$commerce instanceof $pluginClass) {
            self::markTestSkipped('Commerce is not installed in this project.');
        }

        $productClass = 'craft\\commerce\\elements\\Product';
        $variantClass = 'craft\\commerce\\elements\\Variant';
        $typeClass = 'craft\\commerce\\models\\ProductType';
        $siteClass = 'craft\\commerce\\models\\ProductTypeSite';
        if (!class_exists($productClass)) {
            self::fail("Commerce is enabled but {$productClass} is missing.");
        }
        if (!class_exists($variantClass)) {
            self::fail("Commerce is enabled but {$variantClass} is missing.");
        }
        if (!class_exists($typeClass)) {
            self::fail("Commerce is enabled but {$typeClass} is missing.");
        }
        if (!class_exists($siteClass)) {
            self::fail("Commerce is enabled but {$siteClass} is missing.");
        }
        $name = 'shirts' . bin2hex(random_bytes(5));
        $type = new $typeClass([
            'name' => $name, 'handle' => $name, 'hasProductTitleField' => true,
            'hasVariantTitleField' => true, 'maxVariants' => 2,
        ]);
        foreach (['productFieldLayout' => $productClass, 'variantFieldLayout' => $variantClass] as $key => $class) {
            $behavior = $type->getBehavior($key);
            self::assertInstanceOf(FieldLayoutBehavior::class, $behavior);
            $behavior->setFieldLayout(new FieldLayout(['type' => $class]));
        }
        $sites = [];
        foreach ([1, 2, 3, 6] as $siteId) {
            $sites[$siteId] = new $siteClass([
                'siteId' => $siteId, 'hasUrls' => $siteId !== 2, 'enabledByDefault' => true,
                'uriFormat' => $name . '/{slug}', 'template' => 'product',
            ]);
        }
        $type->setSiteSettings($sites);
        $types = $commerce->getProductTypes();
        try {
            self::assertTrue($types->saveProductType($type));
            $product = new $productClass([
                'typeId' => $type->id, 'siteId' => 6, 'title' => 'Tee', 'slug' => 'tee',
                'postDate' => new \DateTime('-1 day'), 'enabled' => true, 'enabledForSite' => true,
            ]);
            $variants = [];
            foreach (['Red', 'Blue'] as $color) {
                $variant = new $variantClass(['title' => $color, 'isDefault' => $color === 'Red', 'enabled' => true]);
                $variant->setSku($name . '-' . $color);
                $variant->setPrice(25);
                $variants[] = $variant;
            }
            $product->setVariants($variants);
            self::assertTrue(Craft::$app->elements->saveElement($product), json_encode($product->getErrors()));
            $this->trackElementForCleanup($product->id);
            $target = $product;
            if ($kind === 'variant') {
                $target = $variantClass::find()->siteId(6)->sku($name . '-Blue')->one();
                self::assertTrue($target instanceof $variantClass, "Expected the Blue variant to load as {$variantClass}.");
                self::assertFalse($target->isDefault);
                self::assertSame($product->getUrl() . '?variant=' . $target->id, $target->getUrl());
            }
            self::assertNull(Craft::$app->elements->getElementById($target->id, $target::class, 4));
            $this->assertPickerDestinations($target);
        } finally {
            if ($type->id) {
                $types->deleteProductTypeById($type->id);
            }
        }
    }

    private function assertPickerDestinations(ElementInterface $target): void
    {
        $local = Craft::$app->elements->getElementById($target->id, $target::class, 2);
        self::assertNotNull($local);
        self::assertNull($local->getUrl());
        $urls = [];
        foreach ([1, 3, 6] as $siteId) {
            $urls[] = Craft::$app->elements->getElementById($target->id, $target::class, $siteId)->getUrl();
        }
        self::assertNotContains(null, $urls);
        self::assertCount(3, array_unique($urls));
        $this->assertFailedCreationRollsBack($target);
        $link = $this->createManualLink($target);
        $this->assertManualDestinations($link, $target);
        $french = $this->shortLinks->getById($link->id, 3);
        $french->elementId = $french->elementType = null;
        $french->destinationUrl = 'https://example.test/fr/custom';
        self::assertTrue($this->shortLinks->saveShortLink($french));
        self::assertTrue($this->shortLinks->saveShortLink($link));
        self::assertSame($french->destinationUrl, $this->shortLinks->getByCode($link->slug, 3)->destinationUrl);
        $this->assertLocalizedCopy($link, 3, $link->slug . '-1');

        self::assertTrue(Craft::$app->elements->deleteElement($target));
        $export = $this->exportRows()[$link->code];
        self::assertSame('', $export[6]['destinationUrl']);
        self::assertSame($french->destinationUrl, $export[3]['destinationUrl']);
    }

    private function createManualLink(ElementInterface $target): ShortLink
    {
        $link = $this->shortLinks->createShortLink([
            'type' => 'vanity',
            'element' => $target,
            'code' => 'sl-test-manual-target',
        ]);
        self::assertInstanceOf(ShortLink::class, $link);
        $this->trackShortLinkForCleanup($link);
        return $link;
    }

    private function assertManualDestinations(ShortLink $link, ElementInterface $target): void
    {
        $rows = (new Query())->from('{{%shortlinkmanager_content}}')
            ->where(['shortLinkId' => $link->id])->indexBy('siteId')->all();
        self::assertCount(8, $rows);
        $export = $this->exportRows()[$link->code];
        foreach (Craft::$app->sites->getAllSiteIds() as $siteId) {
            $local = $target::find()->id($target->id)->siteId($siteId)->one();
            self::assertSame($local?->getUrl() ?? '', $export[$siteId]['destinationUrl']);
            $expected = $local?->getUrl() ?? $target->getUrl();
            $fresh = $this->shortLinks->getByCode($link->slug, $siteId);
            self::assertInstanceOf(ShortLink::class, $fresh);
            self::assertSame('manual', $fresh->shortLinkType);
            self::assertSame($target->id, (int)$rows[$siteId]['elementId']);
            self::assertSame($target::class, $rows[$siteId]['elementType']);
            self::assertSame($expected, $rows[$siteId]['destinationUrl'], "Origin $target->siteId, site $siteId");
            self::assertSame($expected, $fresh->destinationUrl);
        }
    }

    public function testLateVanityUsesExistingLocalizedOwnersFromEitherOrigin(): void
    {
        $this->withChannel(function(Entry $entry, string $handle): void {
            foreach ([1, 8] as $siteId) {
                $owner = $this->newOwner($entry, $siteId);
                $this->saveOwner($owner);
                self::assertNull($this->shortLinks->getByElement($owner));
                $owner->setFieldValue($handle, 'sl-test-late-' . $siteId);
                $this->saveOwner($owner, false);
                $rows = $this->assertDestinations($owner);
                $owner->title = 'Title only';
                $this->saveOwner($owner);
                self::assertSame($rows, $this->assertDestinations($owner));
            }
        });
    }

    public function testEnabledSubsetResolvesLocalizedUrlsAndReconcilesNewlyEnabledSites(): void
    {
        $this->withChannel(function(Entry $entry, string $handle): void {
            $owner = $this->newOwner($entry, 8);
            $this->saveOwner($owner);
            $this->withSettings(['enabledSites' => [1, 3, 7, 8]], function() use ($owner, $handle): void {
                $owner->setFieldValue($handle, 'sl-test-subset');
                $this->saveOwner($owner, false);
                $link = $this->shortLinks->getByElement($owner);
                foreach ([1, 3, 7, 8] as $siteId) {
                    $variant = $this->shortLinks->getById($link->id, $siteId);
                    $local = Entry::find()->id($owner->id)->siteId($siteId)->one();
                    self::assertSame($local->getUrl(), $variant->destinationUrl);
                }
            });
            $this->saveOwner($owner);
            $this->assertDestinations($owner);
        });
    }

    public function testAbsentLocalizedOwnerStartsEmptyAndRetainsWildcardTarget(): void
    {
        foreach ([1, 4] as $size) {
            $this->withChannel(function(Entry $entry) use ($size): void {
                $owner = $this->newOwner($entry, min(2, $size));
                $this->saveOwner($owner);
                $this->assertDestinations($owner);
                $link = $this->shortLinks->getByElement($owner);
                self::assertSame($owner->id, $link->getLinkedElement()?->id);
            }, $size, false);
        }
    }

    public function testPropagationVisitsContentLinearlyAndWritesOnlyChangedDestinations(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $owner = $this->newOwner($entry, 1);
            $reads = $writes = $saves = 0;
            $read = static function() use (&$reads): void {
                $reads++;
            };
            $write = static function($event) use (&$writes): void {
                if ($event->sender->isAttributeChanged('destinationUrl')) {
                    $writes++;
                }
            };
            $saved = static function($event) use (&$saves): void {
                if ($event->element instanceof ShortLink) {
                    $saves++;
                }
            };
            $sites = count(Craft::$app->sites->getAllSites());
            foreach (['create', 'same', 'repeat', 'title', 'slug', 'reload'] as $action) {
                if ($action === 'title') {
                    $owner->title = 'Title only';
                } elseif ($action === 'slug') {
                    $owner->slug = 'changed';
                } elseif ($action === 'reload') {
                    $owner = Entry::find()->id($owner->id)->siteId(1)->one();
                }
                $reads = $writes = $saves = 0;
                Event::on(ShortLinkContentRecord::class, ShortLinkContentRecord::EVENT_AFTER_FIND, $read);
                Event::on(ShortLinkContentRecord::class, ShortLinkContentRecord::EVENT_BEFORE_UPDATE, $write);
                Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $saved);
                try {
                    $this->saveOwner($owner);
                } finally {
                    Event::off(ShortLinkContentRecord::class, ShortLinkContentRecord::EVENT_AFTER_FIND, $read);
                    Event::off(ShortLinkContentRecord::class, ShortLinkContentRecord::EVENT_BEFORE_UPDATE, $write);
                    Event::off(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $saved);
                }
                if ($action === 'create') {
                    self::assertGreaterThan(0, $reads);
                    self::assertGreaterThan(0, $saves);
                } else {
                    self::assertSame($action === 'slug' ? 1 : 0, $reads, $action);
                    self::assertSame($action === 'slug' ? 1 : 0, $saves, $action);
                }
                self::assertLessThanOrEqual(3 * $sites, $reads, $action);
                self::assertLessThanOrEqual(2 * $sites, $saves, $action);
                if ($action !== 'create') {
                    self::assertSame($action === 'slug' ? 1 : 0, $writes, $action);
                }
                $this->assertDestinations($owner);
            }
        }, 8, false);
    }

    public function testFailedSiblingRollsBackAndDoesNotSuppressRetryOrAnotherOwner(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $owner = $this->newOwner($entry, 1);
            $this->saveOwner($owner);
            $initial = $this->assertDestinations($owner);
            $reject = static function($event): void {
                if ($event->element instanceof ShortLink && !$event->element->propagating && $event->element->siteId === 3) {
                    throw new \RuntimeException('Stop during propagation');
                }
            };
            $owner->slug = 'retry';
            Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $reject);
            try {
                Craft::$app->elements->saveElement($owner);
                self::fail('Expected the sibling exception.');
            } catch (\RuntimeException $exception) {
                self::assertSame('Stop during propagation', $exception->getMessage());
            } finally {
                Event::off(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, $reject);
            }
            self::assertSame($initial, $this->assertDestinations($owner));
            $owner = Entry::find()->id($owner->id)->siteId(1)->one();
            $owner->slug = 'retry';
            $this->saveOwner($owner);
            $this->assertDestinations($owner);
            $other = $this->newOwner($entry, 8);
            $this->saveOwner($other);
            $preserved = $this->assertDestinations($other);
            $owner->slug = 'again';
            $this->saveOwner($owner);
            $this->assertDestinations($owner);
            self::assertSame($preserved, $this->assertDestinations($other));
        }, 8, false, true);
    }

    public function testDuplicatedFieldLinkResolvesEveryLocalizedOwnerByItsNewCode(): void
    {
        $this->withChannel(function(Entry $entry, string $handle): void {
            $owner = $this->newOwner($entry, 1);
            $this->saveOwner($owner);
            $owner->setFieldValue($handle, 'sl-test-copy');
            $this->saveOwner($owner);
            $original = $this->shortLinks->getByElement($owner);
            self::assertInstanceOf(ShortLink::class, $original);
            $this->assertLocalizedCopy($original, 1, 'sl-test-copy-1');
        });
    }

    public function testDuplicateFromSecondarySiteKeepsManualDestinationsAfterSlugCollision(): void
    {
        $original = $this->seedShortLink();
        $this->seedShortLink(['code' => $original->slug . '-1', 'slug' => $original->slug . '-1']);
        $secondary = $this->shortLinks->getById($original->id, 8);
        $secondary->destinationUrl = 'https://example.test/local';
        self::assertTrue(Craft::$app->elements->saveElement($secondary, true, false));
        $this->assertLocalizedCopy($original, 8, $original->slug . '-2');
    }

    public function testFieldResolvesLocalizedOwnersInGroupsAndReusesMisses(): void
    {
        $this->withChannel(function(Entry $entry, string $handle): void {
            $ids = [];
            for ($i = 0; $i < 10; $i++) {
                $owner = $this->newOwner($entry, 1);
                $owner->slug .= "-$i";
                if ($i % 2 === 0) {
                    $owner->setFieldValue($handle, "sl-test-owner-$i");
                }
                $this->saveOwner($owner);
                $ids[] = $owner->id;
            }

            $owners = Entry::find()->id($ids)->siteId([1, 8])->all();
            self::assertCount(20, $owners);
            $field = Craft::$app->fields->getFieldByHandle($handle);
            self::assertInstanceOf(ShortLinkField::class, $field);
            $resolve = $field->getContentGqlType()['resolve'];
            $expected = [];
            foreach ($owners as $owner) {
                $link = $this->shortLinks->getByElement($owner);
                $expected[] = $link ? ShortLinkResolver::toArray($link, $link->destinationUrl) : null;
            }
            self::assertCount(10, array_filter($expected));

            $queries = 0;
            $count = static function() use (&$queries): void {
                $queries++;
            };
            $view = Craft::$app->getView();
            $mode = $view->getTemplateMode();
            Event::on(ShortLinkQuery::class, ShortLinkQuery::EVENT_BEFORE_PREPARE, $count);
            try {
                self::assertSame($expected, array_map($resolve, $owners));
                self::assertSame($expected, array_map($resolve, $owners));
                $view->setTemplateMode('cp');
                foreach ($owners as $i => $owner) {
                    $html = $field->getPreviewHtml(null, $owner);
                    if ($expected[$i]) {
                        self::assertStringContainsString($expected[$i]['code'], $html);
                    } else {
                        self::assertSame('', $html);
                    }
                }
            } finally {
                $view->setTemplateMode($mode);
                Event::off(ShortLinkQuery::class, ShortLinkQuery::EVENT_BEFORE_PREPARE, $count);
            }
            self::assertLessThanOrEqual(4, $queries);
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testExportClearsOnlyDeletedManualDestinations(bool $hard): void
    {
        $this->withChannel(function(Entry $entry) use ($hard): void {
            $owner = $this->newOwner($entry, 1);
            $this->saveOwner($owner);
            $manual = $this->createManualLink($owner);
            $local = $this->shortLinks->getById($manual->id, 3);
            $local->elementId = $local->elementType = null;
            $local->destinationUrl = $owner->getUrl();
            self::assertTrue($this->shortLinks->saveShortLink($local));
            $auto = $this->shortLinks->createShortLink(['element' => $owner, 'shortLinkType' => 'auto']);
            self::assertInstanceOf(ShortLink::class, $auto);
            $this->trackShortLinkForCleanup($auto);
            $before = $this->exportRows();
            self::assertSame($owner->getUrl(), $before[$manual->code][1]['destinationUrl']);
            self::assertTrue(Craft::$app->elements->deleteElement($owner, $hard));
            $after = $this->exportRows();
            foreach ([$manual, $auto] as $link) {
                foreach ($before[$link->code] as $site => $row) {
                    if ($link === $manual && $site !== 3) {
                        $row['destinationUrl'] = '';
                    }
                    if ($hard) {
                        $row['elementId'] = '';
                    }
                    self::assertSame($row, $after[$link->code][$site]);
                }
            }
            if (!$hard) {
                $trashed = Entry::find()->id($owner->id)->trashed(true)->status(null)->one();
                self::assertTrue(Craft::$app->elements->restoreElement($trashed));
                self::assertSame($before[$manual->code], $this->exportRows()[$manual->code]);
            }
        }, attachField: false);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testDeletingDestinationPreservesManualLinkAndReplacement(bool $field): void
    {
        $this->withChannel(function(Entry $entry): void {
            $owner = $this->newOwner($entry, 1);
            $this->saveOwner($owner);
            $manual = $this->createManualLink($owner);
            $elements = Craft::$app->elements;
            self::assertTrue($elements->deleteElement($owner));
            $link = $this->shortLinks->getByCode($manual->code, 1);
            self::assertInstanceOf(ShortLink::class, $link);
            self::assertSame($owner->id, $link->elementId);
            self::assertNull(ShortLinkResolver::toArray($link, $link->destinationUrl)['resolvedDestinationUrl']);

            $other = $this->shortLinks->getById($manual->id, 3);
            $other->elementId = $other->elementType = null;
            $other->destinationUrl = 'https://example.test/replacement';
            self::assertTrue($this->shortLinks->saveShortLink($other));
            $trashed = Entry::find()->id($owner->id)->trashed(true)->status(null)->one();
            self::assertTrue($elements->restoreElement($trashed));
            $link = $this->shortLinks->getByCode($manual->code, 1);
            self::assertSame($owner->getUrl(), ShortLinkResolver::toArray($link, $link->destinationUrl)['resolvedDestinationUrl']);
            self::assertTrue($elements->deleteElement(Entry::find()->id($owner->id)->one(), true));
            $link = $this->shortLinks->getByCode($manual->code, 1);
            self::assertInstanceOf(ShortLink::class, $link);
            self::assertNull($link->elementId);
            self::assertNull(ShortLinkResolver::toArray($link, $link->destinationUrl)['destinationUrl']);
            self::assertSame($other->destinationUrl, $this->shortLinks->getById($manual->id, 3)->destinationUrl);
            self::assertTrue($this->shortLinks->deleteShortLink($manual->id));
            self::assertNull($this->shortLinks->getByCode($manual->code, 3));
        }, attachField: $field);
    }

    public function testRestoreFollowsReassignedUrisAndKeepsIndependentSites(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $owner = $this->newOwner($entry, 1);
            $this->saveOwner($owner);
            $manual = $this->createManualLink($owner);
            $elements = Craft::$app->elements;
            self::assertTrue($elements->deleteElement($owner));

            $replacement = $this->newOwner($entry, 1);
            $this->saveOwner($replacement);
            self::assertSame($owner->getUrl(), $replacement->getUrl());
            $other = $this->shortLinks->getById($manual->id, 3);
            $other->elementId = $replacement->id;
            $other->destinationUrl = Entry::find()->id($replacement->id)->siteId(3)->one()->getUrl();
            self::assertTrue($this->shortLinks->saveShortLink($other));
            self::assertTrue($elements->restoreElement(Entry::find()->id($owner->id)->trashed(true)->status(null)->one()));
            foreach ([1, 3, 8] as $siteId) {
                $target = $siteId === 3 ? $replacement : $owner;
                $link = $this->shortLinks->getById($manual->id, $siteId);
                self::assertSame($target->id, $link->elementId);
                self::assertSame(Entry::find()->id($target->id)->siteId($siteId)->one()->getUrl(), $link->destinationUrl);
            }
            self::assertNotSame($replacement->getUrl(), $this->shortLinks->getById($manual->id, 1)->destinationUrl);
        }, attachField: false);
    }

    public function testDestinationPurgeCoversEveryCodeAndRollbackAllowsRetry(): void
    {
        $this->withChannel(function(Entry $entry): void {
            $owner = $this->newOwner($entry, 1);
            $this->saveOwner($owner);
            $manual = $this->createManualLink($owner);
            $auto = $this->shortLinks->createShortLink(['element' => $owner, 'shortLinkType' => 'auto']);
            $this->trackShortLinkForCleanup($auto);
            $cache = new class() extends ServdStaticCacheService {
                public array $urls = [];

                public function isAvailable(): bool
                {
                    return true;
                }

                public function purgeUrls(array $urls): void
                {
                    array_push($this->urls, ...$urls);
                }
            };
            $this->swapPluginComponent('shortlink-manager', 'servdStaticCache', $cache);
            $expected = array_merge($cache->urlsForElement($manual), $cache->urlsForElement($auto));
            self::assertNotEmpty($expected);
            $transaction = Craft::$app->db->beginTransaction();
            try {
                self::assertTrue(Craft::$app->elements->deleteElement($owner));
                self::assertEqualsCanonicalizing($expected, $cache->urls);
                self::assertTrue($this->shortLinks->getById($manual->id, 1)->isDestinationDeleted());
            } finally {
                $transaction->rollBack();
            }
            $cache->urls = [];
            self::assertFalse($this->shortLinks->getById($manual->id, 1)->isDestinationDeleted());
            self::assertTrue(Craft::$app->elements->deleteElement(Entry::find()->id($owner->id)->one(), true));
            self::assertEqualsCanonicalizing($expected, $cache->urls);
            foreach ([$manual, $auto] as $link) {
                self::assertTrue($this->shortLinks->getById($link->id, 1)->isDestinationDeleted());
            }
        }, size: 1, attachField: false);
    }

    public function testFieldMatchesAcrossSitesAndRefreshesAfterChanges(): void
    {
        $this->withChannel(function(Entry $entry, string $handle): void {
            $first = $this->newOwner($entry, 1);
            $second = $this->newOwner($entry, 8);
            $this->saveOwner($first);
            $this->saveOwner($second);
            $owners = Entry::find()->id([$first->id, $second->id])->siteId(1)->fixedOrder()->all();
            $resolve = Craft::$app->fields->getFieldByHandle($handle)->getContentGqlType()['resolve'];
            self::assertSame([null, null], array_map($resolve, $owners));

            $first->setFieldValue($handle, 'sl-test-first');
            $this->saveOwner($first);
            self::assertSame($first->getUrl(), $resolve($owners[0])['destinationUrl']);
            $first->slug = 'current';
            $this->saveOwner($first, false);
            self::assertSame($first->getUrl(), $resolve($owners[0])['destinationUrl']);
            $original = $resolve($owners[0]);
            self::assertSame('sl-test-first', $original['code']);

            // A manual link can target a different entry on each site.
            $manual = $this->shortLinks->createShortLink(['element' => $second, 'type' => 'vanity', 'code' => 'sl-test-second']);
            self::assertInstanceOf(ShortLink::class, $manual);
            $this->trackShortLinkForCleanup($manual);
            $variant = $this->shortLinks->getById($manual->id, 8);
            $variant->elementId = $first->id;
            $variant->destinationUrl = $first->getUrl();
            self::assertTrue(Craft::$app->elements->saveElement($variant, true, false));
            $selected = $this->shortLinks->getByElement($owners[0]);
            self::assertSame($manual->id, $selected->id);
            self::assertSame($second->id, $selected->elementId);
            $expected = ShortLinkResolver::toArray($selected, $selected->destinationUrl);
            self::assertSame([$expected, $expected], array_map($resolve, $owners));

            $this->shortLinks->incrementHits($selected);
            self::assertSame($selected->hits, $resolve($owners[0])['hits']);
            $transaction = Craft::$app->db->beginTransaction();
            try {
                self::assertTrue(Craft::$app->elements->deleteElement($selected));
                self::assertSame([$original, null], array_map($resolve, $owners));
            } finally {
                $transaction->rollBack();
            }
            self::assertSame($manual->id, $resolve($owners[0])['id']);
            self::assertTrue($this->shortLinks->deleteShortLink($manual->id));
            self::assertSame([$original, null], array_map($resolve, $owners));
        });
    }

    private function assertLocalizedCopy(ShortLink $original, int $origin, string $slug): void
    {
        $user = Craft::$app->getUser();
        $previous = $user->getIdentity();
        try {
            $user->setIdentity(Craft::$app->users->getUserById(1));
            $action = new Duplicate();
            self::assertTrue($action->performAction(ShortLink::find()->id($original->id)->siteId($origin)));
        } finally {
            $user->setIdentity($previous);
        }

        $copy = $this->shortLinks->getByCode($slug, $origin);
        self::assertInstanceOf(ShortLink::class, $copy);
        $this->trackShortLinkForCleanup($copy);
        self::assertNotSame($original->id, $copy->id);
        self::assertSame($slug, $copy->title);
        $resolved = [];
        foreach (Craft::$app->sites->getAllSiteIds() as $siteId) {
            $source = $this->shortLinks->getByCode($original->slug, $siteId);
            self::assertSame($original->id, $source?->id);
            $local = ShortLink::find()->id($copy->id)->siteId($siteId)->one();
            self::assertInstanceOf(ShortLink::class, $local);
            self::assertSame($slug, $local->code);
            self::assertSame($source->elementId, $local->elementId);
            self::assertSame($source->destinationUrl, $local->destinationUrl);
            if ($this->shortLinks->getByCode($slug, $siteId)?->id === $copy->id) {
                $resolved[] = $siteId;
            }
        }
        self::assertSame(Craft::$app->sites->getAllSiteIds(), $resolved);
        $nativeSlugs = (new Query())->from('{{%elements_sites}}')
            ->where(['elementId' => $copy->id])->select('slug')->column();
        self::assertSame(array_fill(0, count($resolved), $slug), $nativeSlugs);
    }

    private function newOwner(Entry $entry, int $siteId): Entry
    {
        return new Entry([
            'sectionId' => $entry->sectionId,
            'typeId' => $entry->typeId,
            'siteId' => $siteId,
            'authorId' => 1,
            'title' => 'First',
            'slug' => 'article-' . $siteId,
        ]);
    }

    private function saveOwner(Entry $owner, bool $propagate = true): void
    {
        self::assertTrue(Craft::$app->elements->saveElement($owner, true, $propagate), json_encode($owner->getErrors()));
        $this->trackElementForCleanup($owner->id);
        $link = $this->shortLinks->getByElement($owner);
        if ($link) {
            $this->trackElementForCleanup($link->id);
        }
    }

    private function assertDestinations(Entry $owner): array
    {
        $rows = (new Query())->from('{{%shortlinkmanager_content}}')
            ->select(['id', 'siteId', 'shortLinkId', 'elementType', 'destinationUrl'])
            ->where(['elementId' => $owner->id])->indexBy('siteId')->all();
        self::assertCount(8, $rows);
        self::assertCount(1, array_unique(array_column($rows, 'shortLinkId')));
        foreach (Craft::$app->sites->getAllSites() as $site) {
            $local = Entry::find()->id($owner->id)->siteId($site->id)->status(null)->one();
            self::assertSame(Entry::class, $rows[$site->id]['elementType']);
            self::assertSame($local?->getUrl() ?? '', $rows[$site->id]['destinationUrl'], $site->handle);
        }
        return $rows;
    }

    private function withChannel(callable $test, int $size = 8, bool $vanity = true, bool $sharedSlug = false, ?int $urlLessSite = null, bool $attachField = true): void
    {
        $name = 'localized' . bin2hex(random_bytes(5));
        $field = new ShortLinkField(['name' => $name, 'handle' => $name, 'linkType' => $vanity ? 'vanity' : 'code']);
        $type = new EntryType(['name' => $name, 'handle' => $name, 'hasTitleField' => true]);
        if ($sharedSlug) {
            $type->slugTranslationMethod = \craft\base\Field::TRANSLATION_METHOD_NONE;
        }
        $section = new Section(['name' => $name, 'handle' => $name, 'type' => Section::TYPE_CHANNEL, 'propagationMethod' => PropagationMethod::All]);
        try {
            if ($attachField) {
                self::assertTrue(Craft::$app->fields->saveField($field));
            }
            $layout = new FieldLayout(['type' => Entry::class]);
            $tab = new FieldLayoutTab(['name' => 'Content']);
            $tab->setLayout($layout);
            $tab->setElements($attachField ? [new EntryTitleField(), new CustomField($field)] : [new EntryTitleField()]);
            $layout->setTabs([$tab]);
            $type->setFieldLayout($layout);
            self::assertTrue(Craft::$app->entries->saveEntryType($type));
            $section->setEntryTypes([$type]);
            $section->setSiteSettings(array_map(static fn($site) => new Section_SiteSettings([
                'siteId' => $site->id,
                'hasUrls' => $site->id !== $urlLessSite,
                'enabledByDefault' => true,
                'uriFormat' => $site->handle . '/' . $name . '/{slug}',
                'template' => 'article',
            ]), array_slice(Craft::$app->sites->getAllSites(), 0, $size)));
            self::assertTrue(Craft::$app->entries->saveSection($section));
            $test(new Entry(['sectionId' => $section->id, 'typeId' => $type->id]), $name);
        } finally {
            if ($section->id) {
                Craft::$app->entries->deleteSection($section);
            }
            if ($type->id) {
                Craft::$app->entries->deleteEntryType($type);
            }
            if ($field->id) {
                Craft::$app->fields->deleteField($field);
            }
        }
    }
}
