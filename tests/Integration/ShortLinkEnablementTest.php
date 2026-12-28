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
use craft\elements\actions\SetStatus;
use craft\fields\data\LinkData;
use lindemannrock\shortlinkmanager\controllers\RedirectController;
use lindemannrock\shortlinkmanager\controllers\ShortlinksController;
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\integrations\ShortLinkType;
use lindemannrock\shortlinkmanager\ShortLinkManager;
use lindemannrock\shortlinkmanager\tests\TestCase;
use lindemannrock\shortlinkmanager\variables\ShortLinkManagerVariable;
use PHPUnit\Framework\Attributes\TestWith;
use yii\web\Response;

/**
 * @since 5.31.0
 */
final class ShortLinkEnablementTest extends TestCase
{
    #[TestWith(['twig', false])]
    #[TestWith(['variable', false])]
    #[TestWith(['service', false])]
    #[TestWith(['twig', true])]
    #[TestWith(['variable', null])]
    #[TestWith(['service', null])]
    public function testCreationHonorsEnabledOption(string $creator, ?bool $enabled): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $siteId = $creator === 'twig' ? $sites[0] : ($sites[1] ?? $sites[0]);
        $options = ['siteId' => $siteId, 'url' => 'https://example.org/original'];
        if ($enabled !== null) {
            $options['enabled'] = $enabled;
        }
        if ($creator === 'twig') {
            $options += ['type' => 'vanity', 'code' => 'sl-test-creation'];
        }
        $link = $this->createLink($creator, $options);
        $expected = $enabled ?? true;
        self::assertSame($expected, $link->enabled);
        self::assertTrue($link->getEnabledForSite());
        self::assertSame($expected ? ShortLink::STATUS_ENABLED : ShortLink::STATUS_DISABLED, $link->getStatus());
        self::assertSame($siteId, $link->siteId);
        self::assertSame('manual', $link->shortLinkType);
        self::assertSame($options['type'] ?? 'code', $link->linkType);
        self::assertNotEmpty($link->code);
        if (isset($options['code'])) {
            self::assertSame($options['code'], $link->code);
        }
        self::assertSame($options['url'], $link->destinationUrl);
        foreach ($sites as $site) {
            $fresh = $this->assertStoredState($link->id, $site, $expected, true);
            self::assertSame($link->code, $fresh->code);
            self::assertSame($options['url'], $fresh->destinationUrl);
        }
    }

    #[TestWith(['twig', false])]
    #[TestWith(['variable', true])]
    #[TestWith(['service', null])]
    public function testStandaloneCreationSiteAndLocalizedEdit(string $creator, ?bool $enabled): void
    {
        $sites = Craft::$app->getSites();
        $original = $sites->getCurrentSite();
        $primary = $sites->getPrimarySite()->id;
        $ids = $sites->getAllSiteIds();
        $secondary = $ids[1] ?? $primary;
        try {
            foreach ([
                [$primary, [], $primary],
                [$primary, ['siteId' => $secondary], $secondary],
                [$secondary, ['siteId' => $primary], $primary],
                [$secondary, [], $secondary],
                [$secondary, ['siteId' => null], $secondary],
            ] as [$current, $options, $expected]) {
                $sites->setCurrentSite($current);
                $options['url'] = 'https://example.org/original';
                if ($enabled !== null) {
                    $options['enabled'] = $enabled;
                }
                if ($creator === 'twig') {
                    $options += ['type' => 'vanity', 'code' => 'sl-test-' . bin2hex(random_bytes(5))];
                }

                $link = $this->createLink($creator, $options);
                self::assertSame($expected, $link->siteId);
                self::assertSame($options['url'], $link->destinationUrl);
                $link->destinationUrl = 'https://example.org/edited';
                self::assertTrue($this->shortLinks->saveShortLink($link));
                foreach ($ids as $id) {
                    $fresh = $this->assertStoredState($link->id, $id, $enabled ?? true, true);
                    self::assertSame($link->code, $fresh->code);
                    self::assertSame($id === $expected ? $link->destinationUrl : $options['url'], $fresh->destinationUrl);
                }
            }
        } finally {
            $sites->setCurrentSite($original);
        }
    }

    private function createLink(string $creator, array $options): ShortLink
    {
        if ($creator === 'twig') {
            $result = new \ArrayObject();
            Craft::$app->view->renderString(
                '{% do result.append(craft.shortLinkManager.create(options)) %}',
                ['options' => $options, 'result' => $result],
            );
            $link = $result[0];
        } elseif ($creator === 'variable') {
            $link = (new ShortLinkManagerVariable())->create($options);
        } else {
            $link = $this->shortLinks->createShortLink($options);
        }

        self::assertInstanceOf(ShortLink::class, $link);
        $this->trackShortLinkForCleanup($link);
        return $link;
    }

    #[TestWith(['twig', 0])]
    #[TestWith(['variable', 1])]
    #[TestWith(['service', 0])]
    public function testEditorReopensOnlyTheChosenSite(string $creator, int $index): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $site = $sites[$index] ?? $sites[0];
        $link = $this->createLink($creator, ['siteId' => $site, 'url' => 'https://example.org/original', 'enabled' => false]);
        foreach ($sites as $id) {
            $this->assertStoredState($link->id, $id, false, true);
        }
        $saved = $this->submitEditor($link, false, true);
        self::assertTrue($saved->enabled);
        foreach ($sites as $id) {
            $this->assertStoredState($link->id, $id, true, $site === $id);
            if ($site !== $id) {
                self::assertNull($saved->getEnabledForSite($id));
            }
        }
        if (isset($sites[1])) {
            $other = $sites[1 - $index];
            $sibling = $this->assertStoredState($link->id, $other, true, false);
            $this->submitEditor($sibling, false, true);
            self::assertTrue($this->shortLinks->saveShortLink($saved));
            foreach ([true, false, false, true] as $enabled) {
                $fresh = ShortLink::find()->id($link->id)->siteId($site)->status(null)->one();
                $this->submitEditor($fresh, $fresh->getEnabledForSite(), $enabled);
                $this->assertStoredState($link->id, $site, true, $enabled);
                $this->assertStoredState($link->id, $other, true, true);
            }
        }
    }

    public function testEditorPreservesDormantChoicesAndStaleSwitches(): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $link = $this->createLink('service', ['siteId' => $sites[0], 'url' => 'https://example.org/original', 'enabled' => false]);
        if (isset($sites[2])) {
            $other = $this->assertStoredState($link->id, $sites[2], false, true);
            $other->setEnabledForSite(false);
            self::assertTrue($this->shortLinks->saveShortLink($other));
        }
        $this->submitEditor($link, false, false);
        $saved = $this->assertStoredState($link->id, $sites[0], false, true);
        self::assertSame('https://example.org/edited', $saved->destinationUrl);
        if (!isset($sites[1])) {
            return;
        }
        $saved->enabled = true;
        self::assertTrue($this->shortLinks->saveShortLink($saved));
        $this->submitEditor($saved, false, false);
        foreach ($sites as $id) {
            $this->assertStoredState($link->id, $id, true, $id !== ($sites[2] ?? null));
        }
        $saved->enabled = false;
        self::assertTrue($this->shortLinks->saveShortLink($saved));
        $this->submitEditor($saved, true, true);
        $this->assertStoredState($link->id, $sites[0], false, true);
        $this->submitEditor($saved, false, true);
        foreach ($sites as $id) {
            $this->assertStoredState($link->id, $id, true, $id === $sites[0]);
        }
    }

    public function testEditorReopeningRollsBackWithItsPropagation(): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $link = $this->createLink('service', ['siteId' => $sites[0], 'url' => 'https://example.org/original', 'enabled' => count($sites) === 1]);
        // The dedicated single-site fixture starts before Craft adds any variants.
        if (count($sites) === 1) {
            self::assertSame(constant('CRAFT_BASE_PATH'), $_SERVER['SHORTLINK_MANAGER_TEST_PROJECT_ROOT'] ?? null);
            self::assertMatchesRegularExpression('~/shortlink-manager-fixture-[a-f0-9]{16}$~', constant('CRAFT_BASE_PATH'));
            $this->submitEditor($link, true, false);
            $this->assertStoredState($link->id, $sites[0], false, true);
            $site = new \craft\models\Site([
                'name' => 'Editor expansion',
                'handle' => 'editorExpansion',
                'language' => 'de-DE',
                'baseUrl' => 'https://de.example.org/',
                'groupId' => Craft::$app->sites->getPrimarySite()->groupId,
            ]);
            self::assertTrue(Craft::$app->sites->saveSite($site));
            try {
                self::assertTrue(Craft::$app->getIsMultiSite(true));
                self::assertTrue(Craft::$app->getIsMultiSite(true, true));
                self::assertSame([$sites[0]], array_map('intval', (new \craft\db\Query())
                    ->select('siteId')->from('{{%elements_sites}}')->where(['elementId' => $link->id])->column()));
                $this->submitEditor($link, false, true);
                $this->assertStoredState($link->id, $sites[0], true, true);
                $this->assertStoredState($link->id, $site->id, true, false);
            } finally {
                self::assertTrue(Craft::$app->sites->deleteSite($site));
                Craft::$app->getIsMultiSite(true);
            }
            return;
        }
        $origin = null;
        $veto = static function($event) use ($link, $sites, &$origin): void {
            $element = $event->sender;
            if ($element->id === $link->id && $element->siteId === end($sites)) {
                $origin = $element->propagatingFrom;
                $event->isValid = false;
            }
        };
        \yii\base\Event::on(ShortLink::class, ShortLink::EVENT_BEFORE_SAVE, $veto);
        try {
            $this->submitEditor($link, false, true);
            self::fail('A sibling veto must prevent reopening.');
        } catch (\yii\base\Exception $exception) {
            self::assertStringContainsString('propagate element', $exception->getMessage());
        } finally {
            \yii\base\Event::off(ShortLink::class, ShortLink::EVENT_BEFORE_SAVE, $veto);
        }
        self::assertInstanceOf(ShortLink::class, $origin);
        self::assertFalse($origin->enabled);
        self::assertTrue($origin->getEnabledForSite());
        self::assertNull($origin->getEnabledForSite($sites[1]));
        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, false, true);
        }

        $transaction = Craft::$app->db->beginTransaction();
        try {
            $saved = $this->submitEditor($link, false, true);
            foreach ($sites as $site) {
                $this->assertStoredState($link->id, $site, true, $site === $sites[0]);
            }
        } finally {
            $transaction->rollBack();
        }
        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, false, true);
            if ($site !== $sites[0]) {
                self::assertNull($saved->getEnabledForSite($site));
            }
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([null])]
    public function testEditorCreationOnlyPublishesOnEditableSites(?bool $enabled): void
    {
        $app = Craft::$app;
        $sites = $app->sites->getAllSites();
        $origin = $sites[1];
        $other = $sites[2];
        $editor = $this->createTestUser(self::MARKER);
        self::assertTrue($app->userPermissions->saveUserPermissions($editor->id, [
            'shortLinkManager:manageLinks',
            'shortLinkManager:createLinks',
            'editSite:' . $origin->uid,
            'editSite:' . $other->uid,
        ]));
        $link = new ShortLink([
            'siteId' => $origin->id,
            'linkType' => 'vanity',
            'code' => str_replace('_', '-', $this->nextTestMarker(self::MARKER, 'launch')),
        ]);

        $saved = $this->submitEditor($link, null, $enabled, $editor);
        $this->trackShortLinkForCleanup($saved);
        foreach ($sites as $site) {
            $expected = $site === $origin ? ($enabled ?? true) : $site === $other;
            $fresh = $this->assertStoredState($saved->id, $site->id, true, $expected);
            self::assertSame('https://example.org/edited', $fresh->destinationUrl);
        }
    }

    private function submitEditor(ShortLink $link, ?bool $original, ?bool $enabled, ?\craft\elements\User $editor = null): ShortLink
    {
        $app = Craft::$app;
        $user = $app->getUser();
        $previous = $user->getIdentity();
        $request = $app->get('request');
        try {
            $user->setIdentity($editor ?? $app->users->getUserById(1));
            $app->sites->refreshSites();
            $post = new class() extends \craft\web\Request {
                public function getIsPost(): bool
                {
                    return true;
                }

                public function getIsAjax(): bool
                {
                    return false;
                }
            };
            $params = [
                'siteId' => $link->siteId,
                'linkId' => $link->id,
                'linkType' => $link->linkType,
                'code' => $link->code,
                'destinationUrl' => 'https://example.org/edited',
            ];
            if ($original !== null) {
                $params['originalSiteId'] = (string)$link->siteId;
                $params['originalEnabled'] = (string)(int)$original;
            }
            if ($enabled !== null) {
                $params['enabled'] = $enabled ? '1' : '';
            }
            $post->setBodyParams($params);
            $app->set('request', $post);
            $controller = new class('shortlinks', ShortLinkManager::$plugin) extends ShortlinksController {
                public ShortLink $saved;

                public function setSuccessFlash(?string $default = null, array $settings = []): void
                {
                }

                public function redirectToPostedUrl(?object $object = null, ?string $default = null): Response
                {
                    $this->saved = $object;
                    return new Response();
                }
            };
            self::assertInstanceOf(Response::class, $controller->actionSave());
            return $controller->saved;
        } finally {
            $app->set('request', $request);
            $user->setIdentity($previous);
            $app->sites->refreshSites();
        }
    }

    public function testDisabledCreationSurvivesMaintenanceAndReopensOnlyLocallyEnabledSites(): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $primary = $sites[0];
        $link = $this->shortLinks->createShortLink([
            'siteId' => $primary,
            'url' => 'https://example.org/original',
            'httpCode' => 302,
            'enabled' => false,
        ]);
        self::assertInstanceOf(ShortLink::class, $link);
        $this->trackShortLinkForCleanup($link);
        $this->assertDisabled($link, false);
        $link->httpCode = 301;
        self::assertTrue($this->shortLinks->saveShortLink($link));
        $fresh = $this->assertStoredState($link->id, $primary, false, true);
        self::assertSame(301, $fresh->httpCode);
        $fresh->destinationUrl = 'https://example.org/edited';
        self::assertTrue($this->shortLinks->saveShortLink($fresh));
        if (isset($sites[1])) {
            $sibling = $this->assertStoredState($link->id, $sites[1], false, true);
            $sibling->setEnabledForSite(false);
            self::assertTrue($this->shortLinks->saveShortLink($sibling));
        }

        Craft::$app->elements->resaveElements(ShortLink::find()->id($link->id)->siteId($primary)->status(null));
        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, false, $site !== ($sites[1] ?? null));
        }
        $edit = $this->assertStoredState($link->id, $primary, false, true);
        self::assertSame('https://example.org/edited', $edit->destinationUrl);
        $edit->enabled = true;
        self::assertTrue($this->shortLinks->saveShortLink($edit));
        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, true, $site !== ($sites[1] ?? null));
        }
    }

    private function assertStoredState(int $id, int $siteId, bool $global, bool $local): ShortLink
    {
        $query = ShortLink::find()->id($id)->siteId($siteId);
        $row = (clone $query)->status(null)->asArray()->one();
        self::assertNotNull($row);
        self::assertSame($global, (bool)$row['enabled']);
        self::assertSame($local, (bool)$row['enabledForSite']);
        $fresh = (clone $query)->status(null)->one();
        self::assertInstanceOf(ShortLink::class, $fresh);
        self::assertSame($global, $fresh->enabled);
        self::assertSame($local, $fresh->getEnabledForSite());
        $live = $global && $local;
        self::assertSame($live ? ShortLink::STATUS_ENABLED : ShortLink::STATUS_DISABLED, $fresh->getStatus());
        self::assertSame($live, (clone $query)->exists());
        self::assertSame($live, (clone $query)->status('enabled')->exists());
        self::assertSame(!$live, (clone $query)->status('disabled')->exists());
        return $fresh;
    }

    public function testSiteDisablePreservesBothSwitchesAcrossProjectionsAndEdits(): void
    {
        $link = $this->seedShortLink(['enabled' => false]);
        $multi = count($link->getSupportedSites()) > 1;
        $this->assertDisabled($link, $multi);
        $query = ShortLink::find()->id($link->id)->siteId($link->siteId)->status(null);
        $fresh = (clone $query)->one();
        $this->assertDisabled($fresh, $multi);
        $row = (clone $query)->asArray()->one();
        self::assertSame($multi, (bool)$row['enabled']);
        self::assertSame(!$multi, (bool)$row['enabledForSite']);
        $partial = (clone $query)->select([
            'elements.id', 'elements_sites.siteId', 'elements.enabled',
            'enabledForSite' => 'elements_sites.enabled',
        ])->one();
        $this->assertDisabled($partial, $multi);

        $fresh->destinationUrl = 'https://example.org/edited';
        self::assertTrue($this->shortLinks->saveShortLink($fresh));
        $this->assertDisabled($fresh, $multi);
        Craft::$app->elements->resaveElements(clone $query);
        $this->assertDisabled((clone $query)->one(), $multi);
        self::assertTrue(Craft::$app->elements->deleteElement($fresh));
        self::assertFalse((clone $query)->exists());
        self::assertTrue(Craft::$app->elements->restoreElement($fresh));
        $this->assertDisabled((clone $query)->one(), $multi);
    }

    private function registeredStatus(string $status): SetStatus
    {
        $types = array_values(array_filter(ShortLink::actions('*'), static fn($type) => is_a($type, SetStatus::class, true)));
        self::assertCount(1, $types);
        $action = Craft::$app->elements->createAction($types[0]);
        self::assertInstanceOf(SetStatus::class, $action);
        $action->setElementType(ShortLink::class);
        $action->status = $status;
        return $action;
    }

    private function applyStatus(array $ids, int $site, string $status = 'enabled', ?callable $populated = null): SetStatus
    {
        $action = $this->registeredStatus($status);
        self::assertTrue($action->validate());
        $query = ShortLink::find()->siteId($site)->id($ids)->status(null);
        if ($populated) {
            $query->on($query::EVENT_AFTER_POPULATE_ELEMENT, $populated);
        }
        $user = Craft::$app->getUser();
        $previous = $user->getIdentity();
        try {
            $user->setIdentity(Craft::$app->users->getUserById(1));
            self::assertTrue($action->performAction($query));
        } finally {
            $user->setIdentity($previous);
        }
        return $action;
    }

    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true])]
    public function testMaintenanceExpansionRequiresLocalPublication(bool $enabled, bool $queued): void
    {
        self::assertSame(constant('CRAFT_BASE_PATH'), $_SERVER['SHORTLINK_MANAGER_TEST_PROJECT_ROOT'] ?? null);
        self::assertMatchesRegularExpression('~/shortlink-manager-fixture-[a-f0-9]{16}$~', constant('CRAFT_BASE_PATH'));
        $app = Craft::$app;
        $sites = $app->sites->getAllSiteIds();
        $link = $this->createLink('service', [
            'siteId' => $sites[0],
            'url' => 'https://example.org/original',
            'enabled' => $enabled,
        ]);
        if (isset($sites[1])) {
            $other = $this->assertStoredState($link->id, $sites[1], $enabled, true);
            $other->destinationUrl = 'https://example.org/local';
            $other->setEnabledForSite(false);
            self::assertTrue($this->shortLinks->saveShortLink($other));
        }

        $site = new \craft\models\Site([
            'name' => 'Maintenance expansion',
            'handle' => 'maintenanceExpansion',
            'language' => 'sv',
            'baseUrl' => 'https://sv.example.org/',
            'groupId' => $app->sites->getPrimarySite()->groupId,
        ]);
        self::assertTrue($app->sites->saveSite($site));
        try {
            self::assertTrue($app->getIsMultiSite(true));
            self::assertTrue($app->getIsMultiSite(true, true));
            self::assertFalse(ShortLink::find()->id($link->id)->siteId($site->id)->status(null)->exists());
            $content = (new \craft\db\Query())->from('{{%shortlinkmanager_content}}')
                ->where(['shortLinkId' => $link->id, 'siteId' => $site->id]);
            $origin = ShortLink::find()->id($link->id)->siteId($sites[0])->status(null);
            if ($queued) {
                $queue = $app->getQueue();
                self::assertInstanceOf(\craft\queue\Queue::class, $queue);
                $job = $queue->push(new \craft\queue\jobs\ResaveElements([
                    'elementType' => ShortLink::class,
                    'criteria' => ['id' => $link->id, 'siteId' => $sites[0], 'status' => null],
                ]));
                self::assertNotNull($job);
                try {
                    self::assertTrue($queue->executeJob($job));
                    self::assertTrue($queue->isDone($job));
                } finally {
                    $queue->release($job);
                }
            } else {
                $app->elements->resaveElements(clone $origin);
            }
            self::assertFalse($content->exists());
            $this->assertStoredState($link->id, $site->id, $enabled, false);
            $app->elements->resaveElements(clone $origin);
            self::assertFalse($content->exists());
            $this->assertStoredState($link->id, $site->id, $enabled, false);
            $original = $this->assertStoredState($link->id, $sites[0], $enabled, true);
            self::assertSame('https://example.org/original', $original->destinationUrl);
            $this->submitEditor($original, $enabled, $enabled);
            $new = $this->assertStoredState($link->id, $site->id, $enabled, false);
            self::assertEmpty($new->destinationUrl);
            $this->submitEditor($new, false, true);
            $app->elements->resaveElements(clone $origin);
            $published = $this->assertStoredState($link->id, $site->id, true, true);
            self::assertSame('https://example.org/edited', $published->destinationUrl);
            $this->assertStoredState($link->id, $sites[0], true, $enabled);
            if (isset($sites[1])) {
                $other = $this->assertStoredState($link->id, $sites[1], true, false);
                self::assertSame('https://example.org/local', $other->destinationUrl);
            }
        } finally {
            self::assertTrue($app->sites->deleteSite($site));
            $app->getIsMultiSite(true);
            $app->getIsMultiSite(true, true);
        }
    }

    #[TestWith(['enabled'])]
    #[TestWith(['disabled'])]
    #[TestWith(['editor'])]
    #[TestWith(['service'])]
    #[TestWith(['explicit'])]
    public function testManualLinkExpansionRequiresExplicitPublication(string $operation): void
    {
        self::assertSame(constant('CRAFT_BASE_PATH'), $_SERVER['SHORTLINK_MANAGER_TEST_PROJECT_ROOT'] ?? null);
        self::assertMatchesRegularExpression('~/shortlink-manager-fixture-[a-f0-9]{16}$~', constant('CRAFT_BASE_PATH'));
        $sites = Craft::$app->sites;
        [$primary, $selected] = $sites->getAllSiteIds();
        $link = $this->createLink('service', ['siteId' => $primary, 'url' => 'https://example.org/original']);
        $local = $this->assertStoredState($link->id, $selected, true, true);
        $local->destinationUrl = 'https://example.org/local';
        $local->setEnabledForSite($operation === 'disabled');
        self::assertTrue($this->shortLinks->saveShortLink($local));

        $site = new \craft\models\Site([
            'name' => 'Publication expansion',
            'handle' => 'publicationExpansion',
            'language' => 'sv',
            'baseUrl' => 'https://sv.example.org/',
            'groupId' => $sites->getPrimarySite()->groupId,
        ]);
        self::assertTrue($sites->saveSite($site));
        try {
            self::assertFalse(ShortLink::find()->id($link->id)->siteId($site->id)->status(null)->exists());
            $explicit = $operation === 'explicit';
            if ($operation === 'editor') {
                $this->submitEditor($local, false, false);
            } elseif ($operation === 'service' || $explicit) {
                $local->destinationUrl = 'https://example.org/edited';
                if ($explicit) {
                    $local->setEnabledForSite([$selected => false, $site->id => true]);
                }
                self::assertTrue($this->shortLinks->saveShortLink($local));
            } else {
                $this->applyStatus([$link->id], $selected, $operation);
            }

            $expected = in_array($operation, ['enabled', 'disabled'], true) ? 'https://example.org/local' : 'https://example.org/edited';
            $copy = $this->assertStoredState($link->id, $site->id, true, $explicit);
            self::assertSame($expected, $copy->destinationUrl);
            if (!$explicit) {
                $this->assertDelivery($copy, 'https://example.org/unavailable');
                self::assertSame(0, $this->fetchHitsFromDb($link->id));
                $this->applyStatus([$link->id], $site->id);
            }
            $published = $this->assertStoredState($link->id, $site->id, true, true);
            $this->assertDelivery($published, $expected);
            self::assertSame(1, $this->fetchHitsFromDb($link->id));
            self::assertSame($expected, $this->assertStoredState($link->id, $selected, true, $operation === 'enabled')->destinationUrl);
            self::assertSame('https://example.org/original', $this->assertStoredState($link->id, $primary, true, true)->destinationUrl);
        } finally {
            self::assertTrue($sites->deleteSite($site));
        }
    }

    private function assertDelivery(ShortLink $link, string $expected): void
    {
        $this->withSettings(['notFoundRedirectUrl' => 'https://example.org/unavailable'], function() use ($link, $expected): void {
            $app = Craft::$app;
            $request = $app->getRequest();
            $response = $app->getResponse();
            try {
                $web = new \craft\web\Request();
                $web->setUrl('/s/' . $link->slug);
                $app->set('request', $web);
                $app->set('response', new Response());
                $controller = new RedirectController('redirect', ShortLinkManager::$plugin);
                $result = $controller->actionGo($link->slug, $app->sites->getSiteById($link->siteId)->handle);
                self::assertSame(302, $result->getStatusCode());
                self::assertSame($expected, $result->headers->get('Location'));
            } finally {
                $app->set('request', $request);
                $app->set('response', $response);
            }
        });
    }

    public function testRegisteredStatusChangesAfterSiteExpansion(): void
    {
        $sites = Craft::$app->sites;
        self::assertFalse($this->registeredStatus('unknown')->validate());
        self::assertFalse($this->registeredStatus('')->validate());
        if (Craft::$app->getIsMultiSite()) {
            self::assertSame(\lindemannrock\shortlinkmanager\elements\actions\SetStatusAction::class, $this->registeredStatus('enabled')::class);
            return;
        }

        self::assertSame(SetStatus::class, $this->registeredStatus('enabled')::class);
        $link = $this->seedShortLink();
        $this->applyStatus([$link->id], $link->siteId, 'disabled');
        $this->assertStoredState($link->id, $link->siteId, false, true);
        self::assertSame(constant('CRAFT_BASE_PATH'), $_SERVER['SHORTLINK_MANAGER_TEST_PROJECT_ROOT'] ?? null);
        self::assertMatchesRegularExpression('~/shortlink-manager-fixture-[a-f0-9]{16}$~', constant('CRAFT_BASE_PATH'));
        $site = new \craft\models\Site([
            'name' => 'Status expansion',
            'handle' => 'statusExpansion',
            'language' => 'fr',
            'baseUrl' => 'https://fr.example.org/',
            'groupId' => $sites->getPrimarySite()->groupId,
        ]);
        self::assertTrue($sites->saveSite($site));
        try {
            self::assertTrue(Craft::$app->getIsMultiSite(true));
            self::assertTrue(Craft::$app->getIsMultiSite(true, true));
            self::assertFalse(ShortLink::find()->id($link->id)->siteId($site->id)->status(null)->exists());
            $this->applyStatus([$link->id], $link->siteId);
            $this->assertStoredState($link->id, $link->siteId, true, true);
            $this->assertStoredState($link->id, $site->id, true, false);
        } finally {
            self::assertTrue($sites->deleteSite($site));
            Craft::$app->getIsMultiSite(true);
            Craft::$app->getIsMultiSite(true, true);
        }
    }

    public function testRegisteredEnableReopensOnlySelectedSiteAndPreservesLaterActivations(): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $selected = $sites[1] ?? $sites[0];
        $link = $this->createLink('service', ['enabled' => false, 'url' => 'https://example.org/paused']);
        $retained = null;
        $this->applyStatus([$link->id], $selected, populated: static function($event) use (&$retained) {
            $retained = $event->element;
        });
        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, true, $site === $selected);
            if ($site !== $selected) {
                self::assertNull($retained->getEnabledForSite($site));
            }
        }
        $this->applyStatus([$link->id], $sites[0]);
        self::assertTrue($this->shortLinks->saveShortLink($retained));
        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, true, in_array($site, [$selected, $sites[0]], true));
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRegisteredDisablePreservesGlobalChangeCommittedAfterHydration(bool $enabled): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $link = $this->seedShortLink();
        $link->enabled = !$enabled;
        $link->setEnabledForSite([$sites[0] => true, $sites[2] => false]);
        self::assertTrue($this->shortLinks->saveShortLink($link));
        $this->assertStoredState($link->id, $sites[2], !$enabled, false);

        $this->applyStatus([$link->id], $sites[1], 'disabled', function($event) use ($link, $enabled) {
            self::assertSame(!$enabled, $event->element->enabled);
            self::assertTrue($event->element->getEnabledForSite());
            $fresh = ShortLink::find()->id($link->id)->siteId($link->siteId)->status(null)->one();
            $fresh->enabled = $enabled;
            self::assertTrue($this->shortLinks->saveShortLink($fresh));
            $this->assertStoredState($link->id, $link->siteId, $enabled, true);
        });

        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, $enabled, !in_array($site, [$sites[1], $sites[2]], true));
        }
    }

    public function testRegisteredDisableRestoresFailedItemsAndAllowsRetry(): void
    {
        $first = $this->seedShortLink();
        $second = $this->seedShortLink();
        $site = $first->siteId;
        $failed = null;
        $action = $this->applyStatus([$first->id, $second->id], $site, 'disabled', static function($event) use ($second, &$failed) {
            if ($event->element->id === $second->id) {
                $failed = $event->element;
                $failed->code = 'invalid code!';
            }
        });
        self::assertSame('Status updated, with some failures due to validation errors.', $action->getMessage());
        self::assertTrue($failed->hasErrors());
        self::assertTrue($failed->getEnabledForSite());
        $this->assertStoredState($first->id, $site, true, false);
        $this->assertStoredState($second->id, $site, true, true);
        $this->applyStatus([$first->id, $second->id], $site, 'disabled');
        $this->assertStoredState($second->id, $site, true, false);
    }

    public function testRegisteredDisableRollsBackListenerFailureAndRestoresRetainedLink(): void
    {
        $link = $this->seedShortLink();
        $elements = Craft::$app->elements;
        $retained = null;
        $listener = static function($event) use ($link, &$retained): void {
            if ($event->element->id === $link->id && !$event->element->propagating) {
                $retained = $event->element;
                throw new \RuntimeException('Listener failed');
            }
        };
        $elements->on($elements::EVENT_AFTER_SAVE_ELEMENT, $listener);
        try {
            $this->applyStatus([$link->id], $link->siteId, 'disabled');
            self::fail('The save exception must escape.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Listener failed', $exception->getMessage());
        } finally {
            $elements->off($elements::EVENT_AFTER_SAVE_ELEMENT, $listener);
        }
        $this->assertStoredState($link->id, $link->siteId, true, true);
        self::assertTrue($retained->getEnabledForSite());
        self::assertTrue($retained->enabled);
        $this->applyStatus([$link->id], $link->siteId, 'disabled');
        $this->assertStoredState($link->id, $link->siteId, true, false);
    }

    public function testRegisteredEnableHonorsGlobalPauseAfterHydration(): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $link = $this->seedShortLink(['enabled' => false]);
        $this->applyStatus([$link->id], $link->siteId, populated: function($event) use ($link) {
            self::assertFalse($event->element->getEnabledForSite());
            $fresh = ShortLink::find()->id($link->id)->siteId($link->siteId)->status(null)->one();
            $fresh->enabled = false;
            self::assertTrue($this->shortLinks->saveShortLink($fresh));
        });
        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, true, $site === $link->siteId);
        }
    }

    public function testRegisteredEnableRollsBackFailedItemsAndClearsRetainedOverrides(): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $options = ['enabled' => false, 'url' => 'https://example.org/paused'];
        $first = $this->createLink('service', $options);
        $second = $this->createLink('variable', $options);
        $failed = null;
        $action = $this->applyStatus([$first->id, $second->id], $sites[0], populated: static function($event) use ($second, &$failed) {
            if ($event->element->id === $second->id) {
                $failed = $event->element;
                $failed->code = 'invalid code!';
            }
        });
        self::assertTrue($failed->hasErrors());
        self::assertFalse($failed->enabled);
        self::assertTrue($failed->getEnabledForSite());
        self::assertNotEmpty($action->getMessage());
        foreach ($sites as $site) {
            $this->assertStoredState($first->id, $site, true, $site === $sites[0]);
            $this->assertStoredState($second->id, $site, false, true);
        }

        $veto = static function($event) use ($second, $sites): void {
            if ($event->sender->id === $second->id && $event->sender->siteId === end($sites)) {
                $event->isValid = false;
            }
        };
        \yii\base\Event::on(ShortLink::class, ShortLink::EVENT_BEFORE_SAVE, $veto);
        try {
            $this->applyStatus([$second->id], $sites[0], populated: static function($event) use (&$failed) {
                $failed = $event->element;
            });
            self::fail('A sibling veto must abort propagation.');
        } catch (\yii\base\Exception $exception) {
            self::assertStringContainsString('propagate element', $exception->getMessage());
        } finally {
            \yii\base\Event::off(ShortLink::class, ShortLink::EVENT_BEFORE_SAVE, $veto);
        }
        self::assertFalse($failed->enabled);
        self::assertNull($failed->getEnabledForSite($sites[1]));
        $transaction = Craft::$app->db->beginTransaction();
        try {
            $this->applyStatus([$second->id], $sites[0]);
            $this->assertStoredState($second->id, $sites[0], true, true);
        } finally {
            $transaction->rollBack();
        }
        foreach ($sites as $site) {
            $this->assertStoredState($second->id, $site, false, true);
        }
    }

    public function testRegisteredEnableSkipsExcludedSitesAndRollsBackListenerFailures(): void
    {
        $sites = Craft::$app->sites->getAllSiteIds();
        $link = $this->createLink('service', ['enabled' => false, 'url' => 'https://example.org/listener']);
        $this->withSettings(['enabledSites' => [$sites[1]]], function() use ($link, $sites) {
            $this->applyStatus([$link->id], $sites[0]);
        });
        $this->assertStoredState($link->id, $sites[0], false, true);

        $elements = Craft::$app->elements;
        $listener = static function($event) use ($link): void {
            if ($event->element->id === $link->id && !$event->element->propagating) {
                throw new \RuntimeException('Listener failed');
            }
        };
        $elements->on($elements::EVENT_AFTER_SAVE_ELEMENT, $listener);
        try {
            $this->applyStatus([$link->id], $sites[0]);
            self::fail('The save exception must escape.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Listener failed', $exception->getMessage());
        } finally {
            $elements->off($elements::EVENT_AFTER_SAVE_ELEMENT, $listener);
        }
        foreach ($sites as $site) {
            $this->assertStoredState($link->id, $site, false, true);
        }
    }

    public function testNativeMixedStatusChangesAreIdempotentAndSiteScoped(): void
    {
        $first = $this->seedShortLink();
        $second = $this->seedShortLink(['enabled' => false]);
        $multi = count($first->getSupportedSites()) > 1;
        $query = ShortLink::find()->siteId($first->siteId)->id([$first->id, $second->id])->status(null);
        $user = Craft::$app->getUser();
        $previous = $user->getIdentity();
        try {
            $user->setIdentity(Craft::$app->users->getUserById(1));
            foreach (['disabled', 'disabled', 'enabled', 'enabled'] as $status) {
                $action = new SetStatus(['elementType' => ShortLink::class, 'status' => $status]);
                self::assertTrue($action->performAction(clone $query));
                self::assertSame(2, (int)(clone $query)->status($status)->count());
                foreach ((clone $query)->all() as $link) {
                    self::assertSame($status, $link->getStatus());
                    self::assertSame($multi || $status === 'enabled', $link->enabled);
                    self::assertSame(!$multi || $status === 'enabled', $link->getEnabledForSite());
                }
                if ($multi) {
                    self::assertSame(2, (int)(clone $query)->siteId(2)->status('enabled')->count());
                }
            }
        } finally {
            $user->setIdentity($previous);
        }
    }

    public function testGlobalDisableSurvivesValidationAndRollbackWithoutBreakingReferences(): void
    {
        $link = $this->seedShortLink();
        $type = new ShortLinkType();
        $ref = "{shortLink:$link->id:url}";
        $url = fn(bool $any) => (new LinkData($ref, $type))->getUrl($any);
        self::assertNotEmpty($url(false));
        $link->enabled = false;
        self::assertTrue($this->shortLinks->saveShortLink($link));
        $this->assertDisabled($link, false);
        self::assertTrue($type->validateValue($ref));
        self::assertTrue($type->validateValues([$ref, $ref]));
        self::assertNotEmpty($url(true));
        self::assertSame('', $url(false));

        $reload = fn() => ShortLink::find()->id($link->id)->siteId($link->siteId)->status(null)->one();
        $edit = $reload();
        $this->assertDisabled($edit, false);
        $edit->enabled = true;
        $edit->code = 'invalid code!';
        self::assertFalse($this->shortLinks->saveShortLink($edit));
        $this->assertDisabled($reload(), false);

        $transaction = Craft::$app->db->beginTransaction();
        try {
            $link->enabled = true;
            self::assertTrue($this->shortLinks->saveShortLink($link));
            self::assertNotEmpty($url(false));
        } finally {
            $transaction->rollBack();
        }
        $this->assertDisabled($reload(), false);
        self::assertSame('', $url(false));
    }

    public function testDisabledDuplicateKeepsItsScheduleAndCanBeReopenedIndependently(): void
    {
        $source = $this->seedShortLink(['enabled' => false]);
        $source->postDate = new \DateTime('+1 day');
        self::assertTrue($this->shortLinks->saveShortLink($source));
        $copy = Craft::$app->elements->duplicateElement($source);
        self::assertInstanceOf(ShortLink::class, $copy);
        $this->trackShortLinkForCleanup($copy);
        self::assertNotSame($source->slug, $copy->slug);
        $this->assertDisabled($copy, count($source->getSupportedSites()) > 1);
        $copy->enabled = true;
        $copy->setEnabledForSite(true);
        self::assertTrue($this->shortLinks->saveShortLink($copy));
        self::assertSame(ShortLink::STATUS_PENDING, $copy->getStatus());
        $copy->postDate = new \DateTime('-2 days');
        $copy->dateExpired = new \DateTime('-1 day');
        self::assertTrue($this->shortLinks->saveShortLink($copy));
        self::assertSame(ShortLink::STATUS_EXPIRED, $copy->getStatus());
        self::assertTrue(ShortLink::find()->id($copy->id)->status('expired')->exists());
        self::assertTrue(ShortLink::find()->id($source->id)->status('disabled')->exists());
    }

    private function assertDisabled(ShortLink $link, bool $global): void
    {
        self::assertSame($global, $link->enabled);
        self::assertSame(!$global, $link->getEnabledForSite());
        self::assertSame(ShortLink::STATUS_DISABLED, $link->getStatus());
    }
}
