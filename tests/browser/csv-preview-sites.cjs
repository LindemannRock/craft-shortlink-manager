/**
 * LindemannRock ShortLink Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

const assert = require('node:assert/strict');

/**
 * Run against a disposable import wizard with two sites and unused codes.
 * The caller owns the authenticated page and removes the fixture afterwards.
 */
module.exports = async function checkCsvPreviewSites(page, primary, secondary) {
    const results = [];
    for (const reverse of [false, true]) {
        await page.goto('/admin/shortlink-manager/import-export');
        const selectors = reverse ? ['siteHandle', 'siteId'] : ['siteId', 'siteHandle'];
        const headers = ['code', 'destinationUrl', ...selectors];
        const rows = [
            ['localized', 'https://example.org/first', secondary.id, primary.handle],
            ['localized', 'https://example.org/second', primary.id, secondary.handle],
            ['portable', 'https://example.org/third', '', secondary.handle],
        ];
        const csv = [headers, ...rows.map(([code, url, id, handle]) =>
            [code, url, ...(reverse ? [handle, id] : [id, handle])],
        )].map(row => row.join(',')).join('\n');

        await page.locator('#uploadForm input[type=file]').setInputFiles({
            name: 'localized.csv',
            mimeType: 'text/csv',
            buffer: Buffer.from(csv),
        });
        await page.locator('#uploadForm [type=submit]').click();
        for (const [index, header] of headers.entries()) {
            await page.locator('select.column-mapping').nth(index).selectOption(header);
        }
        await page.locator('#previewBtn').click();
        await page.locator('#importForm').waitFor();
        results.push(await page.locator('.lr-preview-table--tall tbody tr').evaluateAll(items =>
            items.map(row => [row.cells[2].innerText.trim(), row.cells[7].innerText.trim()]),
        ));
    }
    const expected = [
        ['https://example.org/first', primary.name],
        ['https://example.org/second', secondary.name],
        ['https://example.org/third', secondary.name],
    ];
    assert.deepEqual(results, [expected, expected]);
};
