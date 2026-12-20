<?php
/**
 * LindemannRock ShortLink Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\shortlinkmanager\elements\actions;

use Craft;
use craft\base\Element;
use craft\db\Table;
use craft\elements\actions\SetStatus;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Db;
use lindemannrock\shortlinkmanager\elements\ShortLink;

/**
 * Reopens globally paused short links only on the selected site.
 *
 * @since 5.31.0
 */
final class SetStatusAction extends SetStatus
{
    /**
     * @inheritdoc
     */
    public function performAction(ElementQueryInterface $query): bool
    {
        if ($this->status !== self::ENABLED || !Craft::$app->getIsMultiSite()) {
            return parent::performAction($query);
        }

        $elements = Craft::$app->getElements();
        $user = Craft::$app->getUser()->getIdentity();
        $total = $failed = 0;

        // Match Craft's SetStatus counts, including denied and unchanged items.
        /** @var ShortLink $link */
        foreach (Db::each($query) as $link) {
            $total++;
            if (!$elements->canSave($link, $user) || ($link->enabled && $link->getEnabledForSite())) {
                continue;
            }
            if (!$this->enable($link)) {
                $failed++;
            }
        }

        $this->setMessage(match (true) {
            $failed === $total && $total === 1 => Craft::t('shortlink-manager', 'Could not update status due to a validation error.'),
            $failed === $total => Craft::t('shortlink-manager', 'Could not update statuses due to validation errors.'),
            $failed > 0 => Craft::t('shortlink-manager', 'Status updated, with some failures due to validation errors.'),
            $total === 1 => Craft::t('shortlink-manager', 'Status updated.'),
            default => Craft::t('shortlink-manager', 'Statuses updated.'),
        });
        return $failed !== $total;
    }

    private function enable(ShortLink $link): bool
    {
        $global = $link->enabled;
        $local = $link->getEnabledForSite();
        $scenario = $link->getScenario();
        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction();
        $level = $transaction->getLevel();
        $saved = false;
        try {
            // Both pauses and first reopenings can race with index hydration.
            $row = $db->createCommand('SELECT [[enabled]] FROM ' . Table::ELEMENTS .
                ' WHERE [[id]] = :id AND [[dateDeleted]] IS NULL FOR UPDATE', [':id' => $link->id])
                ->noCache()->queryOne();
            if (!$row) {
                return false;
            }

            $link->enabled = true;
            $link->setEnabledForSite($row['enabled'] ? true :
                [$link->siteId => true] + array_fill_keys(array_column($link->getSupportedSites(), 'siteId'), false));
            $link->setScenario(Element::SCENARIO_LIVE);
            if (!Craft::$app->getElements()->saveElement($link)) {
                return false;
            }
            $transaction->commit();
            $saved = true;
            return true;
        } finally {
            // Never leave sibling overrides on objects retained by listeners.
            $link->setEnabledForSite($saved || $local);
            if (!$saved) {
                $link->enabled = $global;
                $link->setScenario($scenario);
                if ($transaction->getLevel() === $level) {
                    $transaction->rollBack();
                }
            }
        }
    }
}
