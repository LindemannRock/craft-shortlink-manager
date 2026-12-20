<?php
/**
 * ShortLink Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2025-2026 LindemannRock
 */

namespace lindemannrock\shortlinkmanager\integrations;

use Craft;
use craft\base\ElementInterface;
use craft\events\ElementEvent;
use craft\fields\Link;
use craft\fields\linktypes\BaseElementLinkType;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\services\Elements;
use GraphQL\Type\Definition\Type;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\gql\types\ShortLinkType as GqlShortLinkType;
use lindemannrock\shortlinkmanager\ShortLinkManager;

/**
 * Short Link Type for Link Field
 *
 * @since 5.2.0
 */
class ShortLinkType extends BaseElementLinkType
{
    /**
     * @var array<array-key, array<int, ShortLink|false>> Indexed by element ID and requested site.
     */
    private static array $fetchedElements = [];

    /**
     * @var array<array-key, array<int, ShortLink|false>>|null Lookups made inside the current transaction.
     */
    private static ?array $transactionElements = null;

    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        $settings = ShortLinkManager::$plugin->getSettings();
        return $settings->getDisplayName();
    }

    /**
     * @inheritdoc
     */
    public static function elementType(): string
    {
        return ShortLink::class;
    }

    /**
     * @inheritdoc
     */
    public static function elementGqlType(): Type
    {
        return GqlShortLinkType::getType();
    }

    /**
     * @inheritdoc
     */
    public function inputHtml(Link $field, ?string $value, string $containerId): string
    {
        $id = sprintf('shortlink%s', mt_rand());

        $request = Craft::$app->getRequest();

        // Get the site ID based on the current context. Skip request-sniffing under
        // console (getIsPost/getQueryParam are web-only) and fall through to current site.
        $siteId = null;

        if (!$request->getIsConsoleRequest()) {
            // Try to get site from POST data (when saving)
            if ($request->getIsPost()) {
                $siteId = $request->getBodyParam('siteId');
            }

            // Try to get site from query param (when editing)
            if (!$siteId) {
                $siteHandle = $request->getQueryParam('site');
                if ($siteHandle) {
                    $site = Craft::$app->sites->getSiteByHandle($siteHandle);
                    if ($site) {
                        $siteId = $site->id;
                    }
                }
            }
        }

        // Fall back to current site
        if (!$siteId) {
            $siteId = Craft::$app->sites->currentSite->id;
        }

        // Check if shortlinks are enabled for this site
        $settings = ShortLinkManager::$plugin->getSettings();
        $enabledSites = $settings->enabledSites ?? [];
        $siteEnabled = empty($enabledSites) || in_array($siteId, $enabledSites);

        // Parse the value to get the element
        $shortLink = null;
        if ($value) {
            $matches = [];
            if (preg_match('/^{shortLink:(\d+)(@(\d+))?:url}$/', $value, $matches)) {
                $elementId = $matches[1];
                // Always use current site context (ignore stored siteId)
                $shortLink = ShortLink::find()
                    ->id($elementId)
                    ->siteId($siteId)
                    ->status(null)
                    ->one();
            }
        }

        // Get site for the field, falling back to the current site if the requested
        // site id is stale/deleted (avoids a fatal on the null dereferences below).
        $currentSite = Craft::$app->sites->getSiteById($siteId) ?? Craft::$app->sites->getCurrentSite();

        // If site is not enabled, show warning
        if (!$siteEnabled) {
            $pluginName = ShortLinkManager::$plugin->getSettings()->getFullName();
            return Html::tag('div',
                Html::tag('p', Craft::t('shortlink-manager', '{pluginName} is not enabled for site "{site}". Enable it in plugin settings to use {pluginNameLower} here.', [
                    'pluginName' => $pluginName,
                    'pluginNameLower' => ShortLinkManager::$plugin->getSettings()->getPluralLowerDisplayName(),
                    'site' => $currentSite->name,
                ]), ['class' => 'warning']),
                ['class' => 'field']
            );
        }

        return Cp::elementSelectFieldHtml([
            'id' => $id,
            'name' => 'value',
            'elements' => $shortLink ? [$shortLink] : [],
            'elementType' => ShortLink::class,
            'sources' => $this->sources,
            'criteria' => [
                'status' => 'enabled',
                'siteId' => $currentSite->id,
            ],
            'single' => true,
            'showSiteMenu' => false,
            'modalSettings' => [
                'context' => 'modal',
                'defaultSiteId' => $currentSite->id,
                'criteria' => [
                    'siteId' => $currentSite->id,
                ],
            ],
        ]);
    }

    /**
     * @inheritdoc
     */
    public function renderValue(string $value): string
    {
        $element = $this->element($value);
        if (!$element instanceof ShortLink) {
            return '';
        }

        // Get destination URL for current site
        try {
            return $element->getUrl();
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * @inheritdoc
     */
    public function linkLabel(string $value): string
    {
        $element = $this->element($value);
        return $element instanceof ShortLink ? $element->title : '';
    }

    /**
     * @inheritdoc
     */
    public function normalizeValue(ElementInterface|string|int $value): string
    {
        if ($value instanceof ShortLink) {
            return sprintf('{shortLink:%s@%s:url}', $value->id, $value->siteId);
        }

        if (is_numeric($value)) {
            // If we get a numeric ID, we need to determine the correct site
            $siteId = $this->detectCurrentSiteId();
            return sprintf('{shortLink:%s@%s:url}', $value, $siteId);
        }

        return parent::normalizeValue($value);
    }

    /**
     * @inheritdoc
     */
    public function value(mixed $element): ?string
    {
        if ($element instanceof ShortLink) {
            return sprintf('{shortLink:%s@%s:url}', $element->id, $element->siteId);
        }
        return null;
    }

    /**
     * Detect the current site ID from the request context
     */
    private function detectCurrentSiteId(): int
    {
        $request = Craft::$app->getRequest();

        // Console runs (e.g. craft resave/entries) have no HTTP request context.
        // getIsPost(), getQueryParam(), and other web-only methods would fatal —
        // bail out early and use the current site.
        if ($request->getIsConsoleRequest()) {
            return Craft::$app->getSites()->getCurrentSite()->id;
        }

        // On frontend, always use the current site
        if ($request->getIsSiteRequest()) {
            return Craft::$app->getSites()->getCurrentSite()->id;
        }

        // In CP, try POST data first (when saving)
        if ($request->getIsPost()) {
            $siteId = $request->getBodyParam('siteId');
            if ($siteId) {
                return (int)$siteId;
            }
        }

        // Try query param (CP editing)
        $siteHandle = $request->getQueryParam('site');
        if ($siteHandle && $site = Craft::$app->sites->getSiteByHandle($siteHandle)) {
            return $site->id;
        }

        // Default to current site
        return Craft::$app->getSites()->getCurrentSite()->id;
    }

    /**
     * @inheritdoc
     */
    public function validateValue(string $value, ?string &$error = null): bool
    {
        $elementId = $this->referenceId($value);
        if ($elementId === null) {
            $error = Craft::t('shortlink-manager', 'Invalid {pluginName} format.', [
                'pluginName' => ShortLinkManager::$plugin->getSettings()->getLowerDisplayName(),
            ]);
            return false;
        }

        // Use current site context for validation
        $currentSiteId = $this->detectCurrentSiteId();

        $exists = ShortLink::find()
            ->id($elementId)
            ->siteId($currentSiteId)
            ->status(null)
            ->exists();

        if (!$exists) {
            $error = Craft::t('shortlink-manager', '{pluginName} not found.', [
                'pluginName' => ShortLinkManager::$plugin->getSettings()->getDisplayName(),
            ]);
            return false;
        }

        return true;
    }

    /**
     * Checks that every serialized ShortLink reference exists on the current site.
     * An empty array passes. Use validateValue() for individual error messages.
     *
     * @param array<array-key, mixed> $values Non-string values fail validation.
     * @since 5.31.0
     */
    public function validateValues(array $values): bool
    {
        if (!$values) {
            return true;
        }

        $ids = [];
        foreach ($values as $value) {
            if (!is_string($value) || ($id = $this->referenceId($value)) === null) {
                return false;
            }

            // Outside Craft's signed integer range, preserve database-specific
            // scalar behavior and the order in which validation stops.
            $id = ltrim($id, '0');
            if ($id === '') {
                return false;
            }
            if ($id > 2147483647) {
                foreach ($values as $reference) {
                    if (!is_string($reference) || !$this->validateValue($reference)) {
                        return false;
                    }
                }
                return true;
            }
            $ids[$id] = $id;
        }

        $siteId = $this->detectCurrentSiteId();
        foreach (array_chunk($ids, 250) as $batch) {
            $found = ShortLink::find()
                ->id($batch)
                ->siteId($siteId)
                ->status(null)
                ->orderBy(null)
                ->ids();
            if (array_diff($batch, $found)) {
                return false;
            }
        }

        return true;
    }

    private function referenceId(string $value): ?string
    {
        return preg_match('/^{shortLink:(\d+)(@(\d+))?:url}$/', $value, $matches) ? $matches[1] : null;
    }

    /**
     * @inheritdoc
     */
    public function isValueEmpty(string $value): bool
    {
        return !$this->element($value);
    }

    /**
     * @inheritdoc
     */
    public function element(?string $value): ?ElementInterface
    {
        if (!$value) {
            return null;
        }

        $matches = [];
        if (!preg_match('/^{shortLink:(\d+)(@(\d+))?:url}$/', $value, $matches)) {
            return null;
        }

        $elementId = $matches[1];

        // Always use CURRENT site context (not the stored siteId)
        // This ensures the shortlink adapts to the current site like Entry fields do
        $currentSiteId = $this->detectCurrentSiteId();

        // Check if shortlinks are enabled for the current site
        $settings = ShortLinkManager::$plugin->getSettings();
        $enabledSites = $settings->enabledSites ?? [];
        $siteEnabled = empty($enabledSites) || in_array($currentSiteId, $enabledSites);

        // If site is not enabled, return null (field will be empty)
        if (!$siteEnabled) {
            return null;
        }

        // Match zero-padded references without truncating oversized digit strings.
        $cacheId = ltrim($elementId, '0');
        $cached = self::$fetchedElements[$cacheId][$currentSiteId] ?? self::$transactionElements[$cacheId][$currentSiteId] ?? null;
        if ($cached !== null) {
            return $cached ?: null;
        }

        self::listenForElementChanges();

        $shortLink = ShortLink::find()
            ->id($elementId)
            ->siteId($currentSiteId)
            ->status(null)
            ->one();

        // If not found for current site, try to find in any enabled site (fallback)
        if (!$shortLink) {
            $shortLink = ShortLink::find()
                ->id($elementId)
                ->siteId('*')
                ->status(null)
                ->one();
        }

        $result = $shortLink instanceof ShortLink ? $shortLink : false;
        $db = Craft::$app->getDb();
        if ($db->getTransaction() === null) {
            self::$fetchedElements[$cacheId][$currentSiteId] = $result;
        } else {
            // Both hits and misses can reflect uncommitted changes. Craft signals
            // completion of the outer transaction, including rollback.
            if (self::$transactionElements === null) {
                self::$transactionElements = [];
                $db->onAfterTransaction(static function(): void {
                    self::$transactionElements = null;
                });
            }
            self::$transactionElements[$cacheId][$currentSiteId] = $result;
        }

        return $shortLink;
    }

    private static function listenForElementChanges(): void
    {
        static $listening = false;
        if ($listening) {
            return;
        }

        $invalidate = static function(ElementEvent $event): void {
            if ($event->element instanceof ShortLink) {
                // Any requested site may have fallen back to this variant.
                $id = $event->element->id;
                unset(self::$fetchedElements[$id], self::$transactionElements[$id]);
            }
        };
        $elements = Craft::$app->getElements();
        $elements->on(Elements::EVENT_AFTER_SAVE_ELEMENT, $invalidate);
        $elements->on(Elements::EVENT_AFTER_DELETE_ELEMENT, $invalidate);
        $elements->on(Elements::EVENT_AFTER_DELETE_FOR_SITE, $invalidate);
        $elements->on(Elements::EVENT_AFTER_RESTORE_ELEMENT, $invalidate);
        $listening = true;
    }
}
