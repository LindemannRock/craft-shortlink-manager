<?php
/**
 * ShortLink Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2025-2026 LindemannRock
 */

namespace lindemannrock\shortlinkmanager\elements\db;

use Craft;
use craft\db\Query;
use craft\elements\db\ElementQuery;
use craft\events\PopulateElementEvent;
use craft\helpers\Db;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\records\ShortLinkContentRecord;
use lindemannrock\shortlinkmanager\ShortLinkManager;
use yii\base\Event;

/**
 * ShortLinkQuery element query
 *
 * @method ShortLink[]|array all($db = null)
 * @method ShortLink|array|null one($db = null)
 * @method ShortLink|array|null nth(int $n, ?Connection $db = null)
 * @since 5.0.0
 */
class ShortLinkQuery extends ElementQuery
{
    private const CONTENT_BATCH_SIZE = 250;

    // Properties
    // =========================================================================

    /**
     * @var string|string[]|null The slug(s) that the resulting short links must have.
     */
    public mixed $slug = null;

    /**
     * @var string|string[]|null The link type(s) that the resulting short links must have ('code' or 'vanity').
     */
    public mixed $linkType = null;

    /**
     * @var bool Whether populated elements should expose synthetic public URLs through `uri`.
     */
    public bool $withSyntheticUris = false;

    /**
     * @var string|string[]|null The shortlink type(s) that the resulting short links must have ('auto' or 'manual').
     */
    public mixed $shortLinkType = null;

    /**
     * @var int|int[]|null The element ID(s) that the resulting short links must be linked to.
     */
    public mixed $elementId = null;

    /**
     * @var bool|null Whether the resulting short links must be expired.
     */
    public ?bool $expired = null;

    /**
     * @var int|int[]|null The HTTP code(s) that the resulting short links must have.
     */
    public mixed $httpCode = null;

    /**
     * @var bool|null Whether the resulting short links must have analytics tracking enabled.
     */
    public ?bool $trackAnalytics = null;

    /**
     * @var int|int[]|null Folder filter. Use 0 for "No Folder".
     */
    public mixed $folderId = null;

    /**
     * @var string|string[]|null Tag slug filter.
     */
    public mixed $tagSlug = null;

    // Public Methods
    // =========================================================================

    /**
     * Sets the [[slug]] property.
     *
     * @param string|string[]|null $value
     * @return static
     */
    public function slug(mixed $value): static
    {
        $this->slug = $value;
        return $this;
    }

    /**
     * Sets the [[linkType]] property.
     *
     * @param string|string[]|null $value
     * @return static
     */
    public function linkType(mixed $value): static
    {
        $this->linkType = $value;
        return $this;
    }

    /**
     * Sets whether populated elements should expose synthetic public URLs through `uri`.
     */
    public function withSyntheticUris(bool $value = true): static
    {
        $this->withSyntheticUris = $value;
        return $this;
    }

    /**
     * Sets the [[shortLinkType]] property.
     *
     * @param string|string[]|null $value
     * @return static
     */
    public function shortLinkType(mixed $value): static
    {
        $this->shortLinkType = $value;
        return $this;
    }

    /**
     * Sets the [[elementId]] property.
     *
     * @param int|int[]|null $value
     * @return static
     */
    public function elementId(mixed $value): static
    {
        $this->elementId = $value;
        return $this;
    }

    /**
     * Note: elementType() method is inherited from ElementQuery
     * We use the linked element filtering via elementId instead
     */

    /**
     * Sets the [[expired]] property.
     *
     * @param bool|null $value
     * @return static
     */
    public function expired(?bool $value = true): static
    {
        $this->expired = $value;
        return $this;
    }

    /**
     * Sets the [[httpCode]] property.
     *
     * @param int|int[]|null $value
     * @return static
     */
    public function httpCode(mixed $value): static
    {
        $this->httpCode = $value;
        return $this;
    }

    /**
     * Sets the [[trackAnalytics]] property.
     *
     * @param bool|null $value
     * @return static
     */
    public function trackAnalytics(?bool $value = true): static
    {
        $this->trackAnalytics = $value;
        return $this;
    }

    /**
     * Sets the [[folderId]] property.
     *
     * @param int|int[]|null $value
     * @return static
     */
    public function folderId(mixed $value): static
    {
        $this->folderId = $value;
        return $this;
    }

    /**
     * Sets the [[tagSlug]] property.
     *
     * @param string|string[]|null $value
     * @return static
     */
    public function tagSlug(mixed $value): static
    {
        $this->tagSlug = $value;
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function populate($rows): array
    {
        // Class-level handlers run after instance handlers and may still replace the row.
        if ($this->asArray || !$rows || $this->elementType !== ShortLink::class ||
            Event::hasHandlers($this, self::EVENT_BEFORE_POPULATE_ELEMENT)) {
            return parent::populate($rows);
        }

        $pairs = [];
        $content = [];
        $sites = Craft::$app->getSites();
        $joined = $this->select === ['**' => '**'] && $this->queryCacheDuration === null &&
            !$this->hasEventHandlers(self::EVENT_AFTER_PREPARE) && !$this->hasEventHandlers(self::EVENT_BEFORE_PREPARE);
        foreach ($rows as $row) {
            if (($row['destinationUrl'] ?? '') !== '' || empty($row['id']) || !empty($row['revisionId'])) {
                continue;
            }

            // Element::init() defaults an omitted site to the primary site.
            $id = (int)$row['id'];
            $siteId = (int)($row['siteId'] ?? $sites->getPrimarySite()->id);
            if (!$this->ignorePlaceholders && isset($row['siteId']) && Craft::$app->getElements()->getPlaceholderElement($id, $siteId)) {
                continue;
            }

            $key = "$id:$siteId";
            // Craft casts an empty string to null before init(). Only the
            // default join proves whether the stored destination is empty
            // or the site row is absent (destinationUrl is NOT NULL).
            if ($joined && isset($row['siteId']) && array_key_exists('destinationUrl', $row)) {
                $content[$key] = [$id, $siteId, isset($row['destinationUrl']) ? $row : null];
            } else {
                $content[$key] = [$id, $siteId, null];
                $pairs[$key] = ['shortLinkId' => $id, 'siteId' => $siteId];
            }
        }

        if (!$content) {
            return parent::populate($rows);
        }

        foreach (array_chunk($pairs, self::CONTENT_BATCH_SIZE) as $chunk) {
            $records = (new Query())
                ->select(['shortLinkId', 'siteId', 'elementId', 'elementType', 'destinationUrl', 'expiredRedirectUrl', 'expiredMessage'])
                ->from(ShortLinkContentRecord::tableName())
                ->where(['in', ['shortLinkId', 'siteId'], $chunk])
                ->all();
            foreach ($records as $record) {
                $content[$record['shortLinkId'] . ':' . $record['siteId']][2] = $record;
            }
        }

        // Supply the element through Craft's replacement hook, keeping both
        // event rows and the model's init event faithful to the projection.
        $hydrate = static function(PopulateElementEvent $event) use ($content, $sites): void {
            $row = $event->row;
            if (isset($event->element) || ($row['destinationUrl'] ?? '') !== '' || empty($row['id'])) {
                return;
            }
            $siteId = $row['siteId'] ?? $sites->getPrimarySite()->id;
            $pair = $content[$row['id'] . ':' . $siteId] ?? null;
            if ($pair) {
                $event->element = new ShortLink($row + [self::class => $pair]);
            }
        };
        $this->on(self::EVENT_BEFORE_POPULATE_ELEMENT, $hydrate);
        try {
            return parent::populate($rows);
        } finally {
            $this->off(self::EVENT_BEFORE_POPULATE_ELEMENT, $hydrate);
        }
    }

    /**
     * @inheritdoc
     */
    public function afterPopulate(array $elements): array
    {
        /** @var ShortLink[] $elements */
        $elements = parent::afterPopulate($elements);

        if ($this->asArray || empty($elements)) {
            return $elements;
        }

        $ids = [];
        foreach ($elements as $element) {
            if ($element instanceof ShortLink && $element->id) {
                $ids[] = (int)$element->id;
            }
        }

        if ($ids === []) {
            return $elements;
        }

        $tagsByLink = ShortLinkManager::$plugin->taxonomy->getTagNamesForShortLinks($ids);

        foreach ($elements as $element) {
            if (!$element instanceof ShortLink || !$element->id) {
                continue;
            }

            $element->setTagNames($tagsByLink[(int)$element->id] ?? []);

            if ($this->withSyntheticUris) {
                $element->uri = $element->getUrl();
            }
        }

        return $elements;
    }

    // Protected Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    protected function statusCondition(string $status): mixed
    {
        // Always consider "now" to be the current time @ 59 seconds into the minute.
        // This makes shortlink queries more cacheable, since they only change once every
        // minute, while not excluding shortlinks published in the past minute.
        $now = new \DateTime();
        $now->setTime((int)$now->format('H'), (int)$now->format('i'), 59);
        $currentTimeDb = Db::prepareDateForDb($now);

        return match ($status) {
            ShortLink::STATUS_ENABLED => [
                'and',
                ['elements.enabled' => true, 'elements_sites.enabled' => true],
                ['<=', 'shortlinkmanager.postDate', $currentTimeDb],
                ['or', ['shortlinkmanager.dateExpired' => null], ['>', 'shortlinkmanager.dateExpired', $currentTimeDb]],
            ],
            ShortLink::STATUS_PENDING => [
                'and',
                ['elements.enabled' => true, 'elements_sites.enabled' => true],
                ['>', 'shortlinkmanager.postDate', $currentTimeDb],
            ],
            ShortLink::STATUS_EXPIRED => [
                'and',
                ['elements.enabled' => true, 'elements_sites.enabled' => true],
                ['not', ['shortlinkmanager.dateExpired' => null]],
                ['<=', 'shortlinkmanager.dateExpired', $currentTimeDb],
            ],
            default => parent::statusCondition($status),
        };
    }

    /**
     * @inheritdoc
     */
    protected function beforePrepare(): bool
    {
        // Join in the shortlinkmanager table
        $this->joinElementTable('shortlinkmanager');

        // Join content table for site-specific data (LEFT JOIN so we get all shortlinks even if no content yet)
        $this->query->leftJoin(
            '{{%shortlinkmanager_content}} shortlinkmanager_content',
            '[[shortlinkmanager_content.shortLinkId]] = [[elements.id]] AND [[shortlinkmanager_content.siteId]] = [[elements_sites.siteId]]'
        );

        // Trash is global. A missing site translation can still use the stored fallback.
        $this->query->leftJoin(
            '{{%elements}} trashedTarget',
            '[[trashedTarget.id]] = [[shortlinkmanager_content.elementId]] AND [[trashedTarget.dateDeleted]] IS NOT NULL'
        );

        $this->query->select([
            'trashedDestinationId' => 'trashedTarget.id',
            'shortlinkmanager.code',
            'shortlinkmanager.slug',
            'shortlinkmanager.linkType',
            'shortlinkmanager.shortLinkType',
            'shortlinkmanager.authorId',
            'shortlinkmanager.postDate',
            'shortlinkmanager.dateExpired',
            'shortlinkmanager.httpCode',
            'shortlinkmanager.trackAnalytics',
            'shortlinkmanager.passQueryParams',
            'shortlinkmanager.directRedirect',
            'shortlinkmanager.hits',
            'shortlinkmanager.qrCodeEnabled',
            'shortlinkmanager.qrCodeSize',
            'shortlinkmanager.qrCodeColor',
            'shortlinkmanager.qrCodeBgColor',
            'shortlinkmanager.qrCodeEyeColor',
            'shortlinkmanager.qrCodeFormat',
            'shortlinkmanager.qrLogoId',
            'shortlinkmanager.folderId',
            'shortlinkmanager_content.elementId',
            'shortlinkmanager_content.elementType',
            'shortlinkmanager_content.destinationUrl',
            'shortlinkmanager_content.expiredRedirectUrl',
            'shortlinkmanager_content.expiredMessage',
        ]);

        // Apply custom filters
        if ($this->slug) {
            $this->subQuery->andWhere(Db::parseParam('shortlinkmanager.slug', $this->slug));
        }

        if ($this->linkType) {
            $this->subQuery->andWhere(Db::parseParam('shortlinkmanager.linkType', $this->linkType));
        }

        if ($this->shortLinkType) {
            $this->subQuery->andWhere(Db::parseParam('shortlinkmanager.shortLinkType', $this->shortLinkType));
        }

        if ($this->elementId) {
            // elementId is now in the content table (per-site)
            // Use EXISTS subquery to filter by elementId since elements_sites may not be joined yet
            $this->subQuery->andWhere([
                'exists',
                (new Query())
                    ->from('{{%shortlinkmanager_content}} slm_content_filter')
                    ->where('[[slm_content_filter.shortLinkId]] = [[elements.id]]')
                    ->andWhere(Db::parseParam('slm_content_filter.elementId', $this->elementId)),
            ]);
        }

        if ($this->httpCode) {
            $this->subQuery->andWhere(Db::parseParam('shortlinkmanager.httpCode', $this->httpCode));
        }

        if ($this->trackAnalytics !== null) {
            $this->subQuery->andWhere(Db::parseParam('shortlinkmanager.trackAnalytics', (int)$this->trackAnalytics));
        }

        if ($this->folderId !== null) {
            if (is_int($this->folderId) && $this->folderId === 0) {
                $this->subQuery->andWhere(['shortlinkmanager.folderId' => null]);
            } else {
                $this->subQuery->andWhere(Db::parseParam('shortlinkmanager.folderId', $this->folderId));
            }
        }

        if ($this->tagSlug) {
            if (is_string($this->tagSlug) && $this->tagSlug === '__none__') {
                $this->subQuery->andWhere([
                    'not exists',
                    (new Query())
                        ->from('{{%shortlinkmanager_shortlink_tags}} slt')
                        ->where('[[slt.shortLinkId]] = [[elements.id]]'),
                ]);
            } else {
                $this->subQuery->andWhere([
                    'exists',
                    (new Query())
                        ->from('{{%shortlinkmanager_shortlink_tags}} slt')
                        ->innerJoin('{{%shortlinkmanager_tags}} t', '[[t.id]] = [[slt.tagId]]')
                        ->where('[[slt.shortLinkId]] = [[elements.id]]')
                        ->andWhere(Db::parseParam('t.slug', $this->tagSlug)),
                ]);
            }
        }

        if ($this->expired !== null) {
            if ($this->expired) {
                // Only expired links
                $this->subQuery->andWhere([
                    'and',
                    ['not', ['shortlinkmanager.dateExpired' => null]],
                    ['<', 'shortlinkmanager.dateExpired', Db::prepareDateForDb(new \DateTime())],
                ]);
            } else {
                // Only non-expired links
                $this->subQuery->andWhere([
                    'or',
                    ['shortlinkmanager.dateExpired' => null],
                    ['>=', 'shortlinkmanager.dateExpired', Db::prepareDateForDb(new \DateTime())],
                ]);
            }
        }

        return parent::beforePrepare();
    }
}
