/**
 * LindemannRock ShortLink Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

const assert = require('node:assert/strict');

const path = '/admin/shortlink-manager/import-export';
const columns = ['code', 'shortLinkType', 'elementId', 'elementType', 'enabled', 'siteId'];

async function importRows(page, rows) {
    await page.goto(path);
    const csv = [columns, ...rows].map(row => row.join(',')).join('\n');
    await page.locator('#uploadForm input[type=file]').setInputFiles({
        name: rows[0][0] + '.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(csv),
    });
    await page.locator('#uploadForm [type=submit]').click();
    for (const [index, column] of columns.entries()) {
        await page.locator('select.column-mapping').nth(index).selectOption(column);
    }
    await page.locator('#previewBtn').click();
    await page.locator('#importForm').waitFor();
    assert.equal(await page.locator('.lr-preview-table--tall tbody tr').count(), rows.length);
    await page.locator('#importForm [type=submit]').click();
    await page.locator('#uploadForm').waitFor();
}

// Use a fresh disposable site with one routable Entry and no ShortLink field.
// The caller owns the authenticated pages, expansion, slug edit and teardown.
exports.create = async (page, entryId, siteId) => {
    await importRows(page, [['autumn', 'auto', entryId, 'entry', 1, siteId]]);
};

// After adding a site, resaving links and extending the section, supply both
// expected sites with their IDs, handles and current localized Entry URLs.
exports.copy = async (page, entryId, sites) => {
    await page.goto(path);
    const token = await page.evaluate(() => [Craft.csrfTokenName, Craft.csrfTokenValue]);
    const response = await page.request.post(path, {
        form: { [token[0]]: token[1], action: 'shortlink-manager/import-export/export' },
        maxRedirects: 0,
    });
    assert.equal(response.status(), 200);
    // This fixture has no tags, folder or embedded commas in the exported fields.
    const [header, ...lines] = (await response.text()).trim().split(/\r?\n/);
    const fields = header.split(',');
    const rows = lines.map(line => {
        const cells = line.split(',').map(value => value.replace(/^"|"$/g, ''));
        return Object.fromEntries(fields.map((key, i) => [key, cells[i]]));
    });
    assert.equal(rows.length, sites.length);
    const copy = sites.map(site => {
        const row = rows.find(item => item.siteId === String(site.id));
        assert.equal(row.code, 'autumn');
        assert.equal(row.shortLinkType, 'auto');
        assert.equal(row.destinationUrl, site.url);
        assert.equal(row.elementId, String(entryId));
        assert.equal(row.elementType, 'craft\\elements\\Entry');
        assert.equal(row.enabled, '1');
        return columns.map(key => key === 'code' ? 'returning' : row[key]);
    });
    await importRows(page, copy);
    for (const site of sites) {
        const redirect = await page.request.get('/shortlink-manager/redirect/go/returning', {
            params: { site: site.handle },
            maxRedirects: 0,
        });
        assert.equal(redirect.status(), 302);
        assert.equal(redirect.headers().location, site.url);
    }
    return rows;
};

// The caller owns a disposable two-site Story entry with a managed ShortLink
// field, an admin page, a saved schema token and the localized slug change.
exports.checkSharedOwner = async (page, {entryId, original, token, changeSlug}) => {
    const copy = 'campaign-copy';
    const confirmImport = dialog => dialog.type() === 'confirm' && /import/i.test(dialog.message())
        ? dialog.accept()
        : dialog.dismiss();
    page.on('dialog', confirmImport);
    try {
        await importRows(page, [1, 2].map(site => [copy, 'auto', entryId, 'entry', 1, site]));
    } finally {
        page.off('dialog', confirmImport);
    }

    const destination = await changeSlug();
    const response = await page.request.post('/ar/api', {
        headers: {Authorization: 'Bearer ' + token},
        data: {query: `{
            entries(id: ${Number(entryId)}) { ... on story_Entry { managed { code destinationUrl } } }
            shortlinkManagerShortlinks { id code destinationUrl }
            original: shortlinkManagerResolveShortlink(code: ${JSON.stringify(original)}) { resolvedDestinationUrl }
            copy: shortlinkManagerResolveShortlink(code: "${copy}") { resolvedDestinationUrl }
        }`},
    });
    assert.equal(response.status(), 200);
    const {data, errors} = await response.json();
    assert.equal(errors, undefined);
    assert.equal(data.entries[0].managed.code, copy);
    assert.equal(data.entries[0].managed.destinationUrl, destination);
    assert.equal(data.original.resolvedDestinationUrl, destination);
    assert.equal(data.copy.resolvedDestinationUrl, destination);
    for (const code of [original, copy]) {
        const link = data.shortlinkManagerShortlinks.find(item => item.code === code);
        assert.equal(link.destinationUrl, destination);
        await page.goto(`/admin/shortlink-manager/shortlinks/${link.id}?site=ar`);
        assert.equal(await page.locator('[name=destinationUrl]').inputValue(), destination);
        const landing = await page.request.get('/ar/s/' + code);
        assert.equal(landing.status(), 200);
        assert.equal(landing.url(), destination);
    }
};
