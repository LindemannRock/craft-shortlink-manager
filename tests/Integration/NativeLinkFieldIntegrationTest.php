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
use craft\fields\Link;
use lindemannrock\shortlinkmanager\elements\db\ShortLinkQuery;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\integrations\ShortLinkType;
use lindemannrock\shortlinkmanager\tests\TestCase;
use yii\base\Event;

/**
 * Pins the Craft native Link field integration for ShortLink elements.
 *
 * @since 5.21.0
 */
final class NativeLinkFieldIntegrationTest extends TestCase
{
    public function testNativeLinkSelectorKeepsFieldSettingsAndUsesModalContextForChooser(): void
    {
        $field = new Link([
            'types' => ['url', 'shortLink'],
            'typeSettings' => ['shortLink' => ['sources' => ['vanity']]],
        ]);
        $type = $field->getLinkTypes()['shortLink'];
        $view = Craft::$app->getView();
        $mode = $view->getTemplateMode();
        $view->startJsBuffer();
        try {
            $view->setTemplateMode('cp');
            $type->inputHtml($field, null, 'destination');
        } finally {
            $js = $view->clearJsBuffer(false);
            $view->setTemplateMode($mode);
        }

        self::assertIsString($js);
        self::assertSame(1, preg_match('/new Craft\.BaseElementSelectInput\((\{.*?\})\);/s', $js, $matches));
        $input = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $siteId = Craft::$app->getSites()->getCurrentSite()->id;
        self::assertSame('field', $input['context']);
        self::assertSame(['vanity'], $input['sources']);
        self::assertSame(['status' => 'enabled', 'siteId' => $siteId], $input['criteria']);
        self::assertTrue($input['single']);
        self::assertSame(1, $input['limit']);
        self::assertFalse($input['showSiteMenu']);
        self::assertSame($siteId, $input['modalSettings']['defaultSiteId']);
        self::assertArrayNotHasKey('criteria', $input['modalSettings']);
        self::assertSame('modal', $input['modalSettings']['context'] ?? null);
    }

    public function testNativeLinkTypeFormatsAndResolvesShortLinkValue(): void
    {
        $shortLink = $this->seedShortLink([
            'code' => 'sl-test-native-link',
            'slug' => 'sl-test-native-link',
            'destinationUrl' => 'https://example.com/native-link',
        ]);
        $type = new ShortLinkType();

        $expectedValue = sprintf('{shortLink:%s@%s:url}', $shortLink->id, $shortLink->siteId);

        self::assertSame($expectedValue, $type->value($shortLink));
        self::assertSame($expectedValue, $type->normalizeValue($shortLink));

        $resolved = $type->element($expectedValue);
        self::assertInstanceOf(ShortLink::class, $resolved);
        self::assertSame($shortLink->id, $resolved->id);
        self::assertSame($resolved, $type->element($expectedValue), 'Repeated native Link field resolution should reuse the request-local element lookup.');

        self::assertSame($resolved->getUrl(), $type->renderValue($expectedValue));
        self::assertSame($resolved->title, $type->linkLabel($expectedValue));
        self::assertFalse($type->isValueEmpty($expectedValue));
    }

    public function testNativeLinkTypeValidationRejectsMalformedValues(): void
    {
        $type = new ShortLinkType();
        $error = null;

        self::assertFalse($type->validateValue('not-a-shortlink-token', $error));
        self::assertIsString($error);
        self::assertStringContainsString('Invalid', $error);
        self::assertTrue($type->isValueEmpty('not-a-shortlink-token'));
    }

    public function testNativeLinkTypeGraphqlFieldIdMatchesShortLinkRefHandle(): void
    {
        self::assertSame('shortLink', ShortLink::refHandle());
        self::assertSame(ShortLink::refHandle(), ShortLinkType::id());
        self::assertSame('ShortLinkManagerShortLink', ShortLinkType::elementGqlType()->name);
    }

    public function testValidationPreservesTokenGrammarAndExistingErrors(): void
    {
        $this->applySettingsForTest(['pluginName' => 'Jump Manager']);
        $link = $this->seedShortLink();
        $id = $link->id;
        foreach ([
            '', 'shortLink:1:url', '{ShortLink:1:url}', '{shortlink:1:url}', '{entry:1:url}',
            '{shortLink:-1:url}', '{shortLink:1.0:url}', '{shortLink::url}', '{shortLink:1@:url}',
            '{shortLink:1@x:url}', '{shortLink:1:title}', '{shortLink:1url}', '{shortLink:1:url}x',
        ] as $value) {
            $this->assertValidation($value, 'Invalid jump format.');
        }
        foreach (["{shortLink:$id:url}", "{shortLink:0$id@00:url}", "{shortLink:$id@99999999:url}", "{shortLink:$id:url}\n"] as $value) {
            $this->assertValidation($value);
        }
        $this->assertValidation('{shortLink:0:url}', 'Jump not found.');
        $this->assertValidation('{shortLink:99999999:url}', 'Jump not found.');
        $user = $this->createTestUser('native');
        $this->assertValidation("{shortLink:$user->id:url}", 'Jump not found.');
    }

    public function testValidationTracksDeletionAndRestorationEvenAfterRendering(): void
    {
        $link = $this->seedShortLink();
        $type = new ShortLinkType();
        $token = $type->value($link);
        self::assertNotNull($token);
        self::assertNotNull($type->element($token));
        $elements = Craft::$app->getElements();
        $this->assertValidation($token);
        self::assertTrue($elements->deleteElement($link));
        $this->assertValidation($token, 'ShortLink not found.');
        self::assertTrue($type->isValueEmpty($token));
        $trashed = ShortLink::find()->id($link->id)->status(null)->trashed()->one();
        self::assertInstanceOf(ShortLink::class, $trashed);
        self::assertTrue($elements->restoreElement($trashed));
        $this->assertValidation($token);
        self::assertNotNull($type->element($token));
        self::assertTrue($elements->deleteElement($trashed, true));
        $this->assertValidation($token, 'ShortLink not found.');
        self::assertTrue($type->isValueEmpty($token));
    }

    public function testSuccessfulRetryRefreshesEquivalentReferencesAndKeepsOtherLinksWarm(): void
    {
        $link = $this->seedShortLink();
        $type = new ShortLinkType();
        $token = $type->normalizeValue($link);
        $padded = "{shortLink:00$link->id:url}";
        $other = $type->normalizeValue($this->seedShortLink());
        $unchanged = $type->element($other);
        $cached = $type->element($token);
        self::assertNotNull($cached);
        self::assertNotNull($unchanged);
        self::assertNotSame($link, $cached);
        self::assertNotNull($type->element($padded));

        $link->title = 'Revised';
        $link->destinationUrl = '';
        self::assertFalse($this->shortLinks->saveShortLink($link));
        self::assertTrue($link->hasErrors('destinationUrl'));
        self::assertTrue($type->validateValues([$token, $other]));
        self::assertSame($cached, $type->element($token));

        $link->destinationUrl = 'https://example.com/retry';
        self::assertTrue($this->shortLinks->saveShortLink($link));
        self::assertSame('Revised', (new ShortLinkType())->linkLabel($padded));
        self::assertSame('Revised', $type->linkLabel($token));
        self::assertSame($unchanged, $type->element($other));
    }

    public function testSiteDeletionRefreshesLocalizedValuesAfterCraftResavesTheLink(): void
    {
        $link = $this->seedShortLink();
        $sites = Craft::$app->getSites();
        $original = $sites->getCurrentSite();
        $site = $sites->getAllSites()[1];
        $local = ShortLink::find()->id($link->id)->siteId($site->id)->status(null)->one();
        self::assertInstanceOf(ShortLink::class, $local);
        $local->title = 'Local title';
        self::assertTrue($this->shortLinks->saveShortLink($local));
        $type = new ShortLinkType();
        $token = $type->normalizeValue($link);
        try {
            $sites->setCurrentSite($site);
            self::assertSame('Local title', $type->linkLabel($token));
            Craft::$app->getElements()->deleteElementForSite($local);
            $fresh = ShortLink::find()->id($link->id)->siteId($site->id)->status(null)->one();
            self::assertInstanceOf(ShortLink::class, $fresh);
            self::assertNotSame('Local title', $fresh->title);
            self::assertSame($fresh->title, $type->linkLabel($token));
        } finally {
            $sites->setCurrentSite($original);
        }
    }

    public function testRestorationRefreshesCachedMissesAcrossRequestedSites(): void
    {
        $link = $this->seedShortLink();
        $type = new ShortLinkType();
        $token = $type->normalizeValue($link);
        $elements = Craft::$app->getElements();
        $sites = Craft::$app->getSites();
        $original = $sites->getCurrentSite();
        self::assertTrue($elements->deleteElement($link));
        try {
            foreach ($sites->getAllSites() as $site) {
                $sites->setCurrentSite($site);
                self::assertTrue($type->isValueEmpty($token));
            }
            self::assertTrue($elements->restoreElement($link));
            foreach ($sites->getAllSites() as $site) {
                $sites->setCurrentSite($site);
                self::assertSame($site->id, $type->element($token)?->siteId);
            }
        } finally {
            $sites->setCurrentSite($original);
        }
    }

    public function testRolledBackUpdateDiscardsTheTemporaryLabel(): void
    {
        $link = $this->seedShortLink();
        $type = new ShortLinkType();
        $token = $type->normalizeValue($link);
        $original = ShortLink::find()->id($link->id)->status(null)->one();
        self::assertInstanceOf(ShortLink::class, $original);
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $link->title = 'Temporary';
            self::assertTrue(Craft::$app->getElements()->saveElement($link));
            self::assertSame('Temporary', $type->linkLabel($token));
            self::assertSame($type->element($token), $type->element($token));
        } finally {
            $transaction->rollBack();
        }
        self::assertSame($original->title, $type->linkLabel($token));
    }

    public function testRolledBackDeletionDiscardsTheTemporaryMiss(): void
    {
        $link = $this->seedShortLink();
        $type = new ShortLinkType();
        $token = $type->normalizeValue($link);
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            self::assertTrue(Craft::$app->getElements()->deleteElement($link));
            self::assertTrue($type->isValueEmpty($token));
            self::assertFalse($type->validateValues([$token]));
        } finally {
            $transaction->rollBack();
        }
        self::assertTrue($type->validateValues([$token]));
        self::assertSame($link->getUrl(), $type->renderValue($token));
    }

    public function testUnavailableSelectionsKeepTheirStoredValueAndDefaultUrl(): void
    {
        $field = new Link(['types' => ['shortLink']]);
        foreach (['disabled', 'expired', 'pending'] as $status) {
            $link = $this->seedShortLink();
            $stored = $field->normalizeValue(['type' => 'shortLink', 'value' => $link->id], null)->serialize();
            $link->enabled = $status !== 'disabled';
            $link->postDate = new \DateTime($status === 'pending' ? '+1 day' : '-2 days');
            $link->dateExpired = $status === 'expired' ? new \DateTime('-1 day') : null;
            self::assertTrue($this->shortLinks->saveShortLink($link));
            self::assertTrue(ShortLink::find()->id($link->id)->status($status)->exists());
            self::assertFalse(ShortLink::find()->id($link->id)->status('enabled')->exists());
            $value = $field->normalizeValue($stored, null);
            self::assertSame($stored, $value->serialize());
            self::assertSame($link->getUrl(), $value->getUrl());
            self::assertSame('', $value->getUrl(false));
            $this->assertValidation($stored['value']);
        }
    }

    public function testCurrentSiteControlsValidationIndependentlyOfPickerAndRendering(): void
    {
        $sites = Craft::$app->getSites();
        $original = $sites->getCurrentSite();
        [$a, $b] = $sites->getAllSites();
        $link = $this->seedShortLink(['siteId' => $a->id]);
        $variant = ShortLink::find()->id($link->id)->siteId($b->id)->status(null)->one();
        self::assertInstanceOf(ShortLink::class, $variant);
        $variant->destinationUrl = 'https://example.com/other';
        $variant->setEnabledForSite(false);
        self::assertTrue($this->shortLinks->saveShortLink($variant));
        $type = new ShortLinkType();
        try {
            foreach ([[$a, $b, $link], [$b, $a, $variant]] as [$current, $stored, $expected]) {
                $sites->setCurrentSite($current);
                $value = "{shortLink:$link->id@$stored->id:url}";
                $this->assertValidation($value);
                $this->assertValidation("{shortLink:$link->id:url}");
                self::assertSame("{shortLink:$link->id@$current->id:url}", $type->normalizeValue($link->id));
                $resolved = $type->element($value);
                self::assertInstanceOf(ShortLink::class, $resolved);
                self::assertSame($expected->destinationUrl, $resolved->destinationUrl);
                self::assertSame($expected->getUrl(), $type->renderValue($value));
                self::assertSame($current === $a, ShortLink::find()->id($link->id)->siteId($current->id)->status('enabled')->exists());
            }
            $this->applySettingsForTest(['enabledSites' => [$a->id]]);
            $this->assertValidation($value);
            self::assertTrue($type->isValueEmpty($value));
            self::assertSame('', $type->renderValue($value));
        } finally {
            $sites->setCurrentSite($original);
        }
    }

    public function testValidationChecksEachReferenceWithoutPopulatingElements(): void
    {
        $first = $this->seedShortLink();
        $second = $this->seedShortLink();
        $type = new ShortLinkType();
        $criteria = [];
        $capture = static function(Event $event) use (&$criteria): void {
            $query = $event->sender;
            $criteria[] = [$query->id, $query->siteId, $query->status];
        };
        $populated = 0;
        $observe = static function() use (&$populated): void {
            $populated++;
        };
        Event::on(ShortLinkQuery::class, ShortLinkQuery::EVENT_BEFORE_PREPARE, $capture);
        Event::on(ShortLinkQuery::class, ShortLinkQuery::EVENT_AFTER_POPULATE_ELEMENT, $observe);
        try {
            self::assertFalse($type->validateValue('invalid'));
            $expected = [];
            foreach ([$first, $second, $first] as $link) {
                $expected[] = [(string)$link->id, Craft::$app->getSites()->getCurrentSite()->id, null];
                self::assertTrue($type->validateValue("{shortLink:$link->id:url}"));
            }
            self::assertSame($expected, $criteria);
            self::assertSame(0, $populated);
            self::assertInstanceOf(ShortLink::class, ShortLink::find()->id($first->id)->one());
            self::assertSame(1, $populated);
        } finally {
            Event::off(ShortLinkQuery::class, ShortLinkQuery::EVENT_BEFORE_PREPARE, $capture);
            Event::off(ShortLinkQuery::class, ShortLinkQuery::EVENT_AFTER_POPULATE_ELEMENT, $observe);
        }
    }

    /**
     * @since 5.31.0
     */
    public function testBulkValidationRejectsNonStringsAndMixedInvalidReferences(): void
    {
        $type = new ShortLinkType();
        $link = $this->seedShortLink();
        $valid = $type->normalizeValue($link);
        $user = $this->createTestUser('bulk');
        foreach ([null, false, $link->id, [$valid], $link, '', 'invalid', "{shortLink:$user->id:url}", '{shortLink:0:url}', '{shortLink:99999999:url}'] as $invalid) {
            self::assertFalse($type->validateValues([$valid, $invalid, $valid]));
        }
        // PostgreSQL can raise SQLSTATE 22003 where MySQL returns false.
        $outcome = static function(callable $validate): bool|string {
            try {
                return $validate();
            } catch (\yii\db\Exception $e) {
                self::assertSame('22003', (string)$e->getCode());
                return '22003';
            }
        };
        foreach (['2147483648', '9223372036854775808', str_repeat('9', 80)] as $id) {
            $token = "{shortLink:$id:url}";
            self::assertFalse($type->validateValues(['{shortLink:99999999:url}', $token]));
            self::assertSame(
                $outcome(fn() => $type->validateValue($token)),
                $outcome(fn() => $type->validateValues([$valid, $token])),
            );
        }
    }

    /**
     * @since 5.31.0
     */
    public function testBulkValidationBatchesDistinctIdsWithoutPopulatingElements(): void
    {
        $type = new ShortLinkType();
        self::assertTrue($type->validateValues([]));
        $tokens = [];
        for ($i = 0; $i < 251; $i++) {
            $link = $this->seedShortLink();
            $tokens[] = $type->normalizeValue($link);
        }
        $padded = '{shortLink:' . str_repeat('0', 40) . $link->id . '@999999:url}';
        $sizes = [];
        $capture = static function(Event $event) use (&$sizes): void {
            $sizes[] = count((array)$event->sender->id);
        };
        $observe = static function(): void {
            self::fail('Validation populated a ShortLink.');
        };
        Event::on(ShortLinkQuery::class, ShortLinkQuery::EVENT_BEFORE_PREPARE, $capture);
        Event::on(ShortLinkQuery::class, ShortLinkQuery::EVENT_AFTER_POPULATE_ELEMENT, $observe);
        try {
            self::assertTrue($type->validateValues([]));
            self::assertSame([], $sizes);
            self::assertTrue($type->validateValues([...array_fill(0, 1000, $padded), "{shortLink:$link->id:url}"]));
            self::assertSame([1], $sizes);
            self::assertTrue($type->validateValues([...$tokens, $padded]));
            self::assertSame([1, 250, 1], $sizes);
            $tokens[250] = '{shortLink:99999999:url}';
            self::assertFalse($type->validateValues($tokens));
        } finally {
            Event::off(ShortLinkQuery::class, ShortLinkQuery::EVENT_BEFORE_PREPARE, $capture);
            Event::off(ShortLinkQuery::class, ShortLinkQuery::EVENT_AFTER_POPULATE_ELEMENT, $observe);
        }
    }

    private function assertValidation(string $token, ?string $failure = null): void
    {
        $type = new ShortLinkType();
        self::assertSame($failure === null, $type->validateValues([$token]));
        foreach ([null, 'existing'] as $initial) {
            $error = $initial;
            self::assertSame($failure === null, $type->validateValue($token, $error), $token);
            self::assertSame($failure ?? $initial, $error, $token);
        }
    }
}
