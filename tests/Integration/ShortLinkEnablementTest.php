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
use lindemannrock\shortlinkmanager\elements\ShortLink;
use lindemannrock\shortlinkmanager\integrations\ShortLinkType;
use lindemannrock\shortlinkmanager\tests\TestCase;

/**
 * @since 5.31.0
 */
final class ShortLinkEnablementTest extends TestCase
{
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
