/**
 * LindemannRock ShortLink Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

const assert = require('node:assert/strict');

/**
 * Open an empty native Link field on an isolated editor page. The caller owns
 * the mixed-status, single-page fixture and supplies its eligible IDs.
 * Leave the chooser open for search, selection and save checks.
 */
module.exports = async function checkNativeLinkSelection(page, addButton, siteId, eligibleIds) {
    const [response] = await Promise.all([
        page.waitForResponse(response => {
            if (!decodeURIComponent(response.url()).includes('element-indexes/get-elements')) {
                return false;
            }
            const request = response.request().postDataJSON();
            return request.elementType === 'lindemannrock\\shortlinkmanager\\elements\\ShortLink' &&
                request.context === 'modal';
        }),
        addButton.click(),
    ]);
    assert.equal(response.status(), 200);
    const {baseCriteria} = response.request().postDataJSON();
    assert.equal(Number(baseCriteria.siteId), siteId);

    const rows = page.locator('.modal:visible').last().locator('tr[data-id]');
    await rows.first().waitFor();
    const ids = await rows.evaluateAll(rows => rows.map(row => Number(row.dataset.id)));
    const ascending = (a, b) => a - b;
    assert.deepEqual(ids.sort(ascending), [...eligibleIds].sort(ascending));
    assert.equal(baseCriteria.status, 'enabled');
};
