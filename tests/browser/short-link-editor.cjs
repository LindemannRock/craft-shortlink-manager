const assert = require('node:assert/strict');

/**
 * Run with an isolated Playwright page signed in as an editor of site 2 only.
 * The caller owns the disposable project, user, existing link and unique new code.
 * Run once without an ID to create and once with an existing localized link ID.
 */
module.exports = async function checkShortLinkEditor(page, {siteId, handle, id, code}) {
    const path = '/admin/shortlink-manager/shortlinks';
    const response = await page.goto(`${path}/${id ?? 'new'}?site=${handle}`);
    assert.equal(response.status(), 200);
    if (!id) {
        await page.locator('#linkType').selectOption('vanity');
        await page.locator('#codeVanity').fill(code);
    }

    const destination = `https://example.org/${code}/${id ?? 'new'}`;
    await page.locator('#destinationUrl').fill(destination);
    for (const resume of [true, false]) {
        const save = page.locator('button.btn.submit[type=submit]').first();
        const sites = await save.evaluate(button => new FormData(button.form).getAll('siteId'));
        if (resume) {
            await page.locator('button.submit.menubtn').first().click();
        }
        const [post] = await Promise.all([
            page.waitForResponse(r => r.request().isNavigationRequest() && r.request().method() === 'POST'),
            (resume ? page.locator('a.formsubmit:visible').first() : save).click(),
        ]);
        assert.deepEqual(sites, [String(siteId)], `Expected the rendered site exactly once (POST ${post.status()})`);
        assert.equal(post.status(), 302);
        await page.waitForURL(new URL(post.headers().location, post.url()).href);
        if (resume) {
            assert.equal(new URL(page.url()).searchParams.get('site'), handle);
            assert.equal(await page.locator('[name=originalSiteId]').inputValue(), String(siteId));
            assert.equal(await page.locator('#destinationUrl').inputValue(), destination);
        } else {
            assert.equal(new URL(page.url()).pathname, path);
        }
    }
};
