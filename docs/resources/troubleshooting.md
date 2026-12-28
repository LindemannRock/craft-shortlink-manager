# Troubleshooting

Solutions to common ShortLink Manager issues.

## Why did Excel change a short code?

Compare the code with the original short link. Older exports could turn `1E5` into `100000`. Update the plugin and its LindemannRock Base dependency together, then download a fresh Excel file. Older workbooks cannot recover the original text. If Excel export rejects a value it cannot preserve, use JSON if enabled.

## Why does an enabled short link send visitors to the 404 redirect?

A short link can be enabled even when its destination is unavailable. For example, if an entry is live only on the English site, the Arabic short link won’t send visitors to the English page.

Open the short link in the control panel, select the site where the problem occurs and check the selected destination.

- **Entry or category** — Check that it’s enabled on that site and has a public URL. For an entry, also check its post and expiry dates.
- **Commerce product or variant** — Check that the product is live on that site. If you selected a variant, check that it’s enabled too.
- **Asset** — Check that the asset is available on that site and its filesystem provides public URLs.

Open the destination’s public URL in a private browser window to verify that visitors can reach it. Once the destination is available, try the same short URL again. You don’t need to resave the short link.

While the destination is unavailable, a matching Redirect Manager rule takes precedence. Otherwise, visitors go to the **Default 404 Redirect URL** under **Settings → Behavior**. These visits don’t increase the short link’s interaction count.

## Why did my short link stop working after someone deleted an entry?

Check the destination on the affected site. If it’s in Craft’s Trash, restore it or [choose a replacement](../feature-tour/shortlinks.md#what-if-someone-deletes-the-destination) for the manual link. After permanent deletion you’ll need a replacement. Test the original short URL on each site, including any QR codes already in print.

Earlier versions could also move the short link itself to Trash. If the code is missing from the index, check Trash in ShortLink Manager and restore the link separately if it’s still there. Upgrading leaves previously trashed links in Trash. Verify each site’s destination and publication settings before sharing the code again.

## Why does an older code still open the previous URL?

Earlier versions could update just one of several codes attached to the same entry or category. Upgrading leaves existing destinations in place.

1. Open the entry or category on the affected site and check that its public URL works.
2. Save that entry or category on the affected site. Check each distributed code, including copies made by CSV import or duplication. The field shows only one link.
3. Follow each active code through to the final page. If your frontend stores GraphQL results, refresh them and check each code on the same site.

For a manual link, open the short link on the affected site and check its destination type. An earlier save may have replaced a custom URL. If so, select **Custom URL**, enter the intended address from your campaign records and reopen the form to verify it. Saving the original entry cannot recover a lost custom address.

## Why does a GraphQL visit show as Direct?

Check that the app called `shortlinkManagerResolveShortlink` with tracking enabled. Listing links does not record a visit. Opening the short URL separately can record a Direct visit.

Earlier versions displayed tracked GraphQL resolutions as Direct even though they saved the source. Update ShortLink Manager, reopen **Analytics** and download a fresh export for the same site and date range. Retained visits with the saved GraphQL source now show **GraphQL**. Existing downloads stay unchanged.

## Why does GraphQL return null or an empty list?

If the [GraphQL queries](../developers/graphql.md) are missing from your schema, enable **Query ShortLink Manager data**. If they run but return `null` or `[]`, check which site the frontend requested and whether its token can read that site. For requests without a token, check the public schema.

Older versions could return the current site’s links for `siteId: 0` or a negative ID. Remove that placeholder to use the current site. To request a particular site, send its handle alone, for example `site: "en"`. A leftover nonblank handle overrides the ID, even when the handle is invalid.

Try the list query first. It won’t add visits. If the link appears there but won’t resolve, check that ShortLink Manager is enabled for redirects on that site.

## Why is my saved short link missing from the Link field picker?

The [Craft Link field](../feature-tour/integrations.md) keeps an existing selection even when you can’t choose it again. Older versions also let you select inactive links. Saving the entry again won’t make the redirect work.

Open the short link on the site you’re editing. Check the global and site switches, post date and expiry date. If the link should be live, correct its publication settings. Otherwise, choose an active replacement or clear the field if it’s optional.

## Why did editing a link I just created change the primary site’s destination?

Older versions could return the primary site’s copy when you [created a standalone URL](../developers/template-variables.md) on another site without passing `siteId`. Saving a new destination on that copy changed the primary site.

Update ShortLink Manager and check the destination on each affected site in the control panel. Correct any saved URLs there. The update leaves existing links in place. If your template or PHP code relies on getting the primary site’s copy, pass its ID explicitly as `siteId`. Choosing a site doesn’t limit where the link is published.

## Why can I open a short link on a secondary site but get a 403 when I save?

Older versions could check the wrong site when you had access to just one secondary site. Update ShortLink Manager, reopen the form on the intended site and try again. You don’t need to grant access to the primary site.

If saving still fails, ask an administrator to check your [site and ShortLink Manager permissions](../developers/permissions.md#multisite-the-native-editsite-permission). Creating a link and editing an existing one require separate permissions. If you lost access while the form was open, saving will fail until your access is restored.

## Why are some labels still in English after I select Bokmål?

Check that your account **Language** is Norwegian Bokmål. Changing the formatting locale alone leaves the interface language unchanged. If you use custom translations, check the [Bokmål override path](translations.md) for this plugin. Shared controls use `translations/nb/lindemannrock-base.php`.

## Why does a Link field still show the previous short URL?

Craft remembers the URL on each Link field value after you first render it. If your import or queue job changes a short link, finish the outer transaction and reload the entry before [rendering the field again](../feature-tour/integrations.md#render-a-short-link). Rolling back a nested savepoint alone can leave temporary values visible until the outer transaction ends.

If the URL is correct but the label still shows the old title, check whether the editor entered a custom label. Clear it to use the short link’s current title. If another process made the change, start a fresh request or restart the long-running worker to pick it up.

## Why is my new short link live on one site and disabled on another?

When you create a link in the Control Panel, **Enabled** applies to the selected site. Other sites you can edit start enabled by default, even if you turned the switch off. Sites you can’t edit at the time you save receive a disabled copy.

Select the affected site in the index and check the status beside the code. If the link should be live, open it, verify the destination and dates, turn on **Enabled** and save. If you can’t edit that site, ask its editor to do this. If the link went live too early, turn it off on each affected site.

Changing permissions later leaves existing switches in place. Review older links separately.

## Why does preview reject an automatic link that redirects correctly?

Check the row for the affected site in your [CSV export](../feature-tour/import-export.md#exporting-short-links). Older versions could save the destination on a newly added site and leave `elementId` and `elementType` empty. The redirect can use the URL alone. Import needs the linked element’s ID.

First check that the section supports the new site and the entry has a URL there. If it doesn’t, finish setting up the entry on that site and let Craft process the queue. An enabled short link can still lead to the fallback while the entry is unavailable.

Updating the plugin leaves existing rows unchanged. For an affected link, open the short link on the original site, confirm the linked entry and save. Export again and check both element columns and each site’s destination before copying the link under a new code.

## Why does a manual short link work on the original site but send visitors to the fallback on a new site?

Select the new site in **ShortLink Manager** and open the link. A new copy of an existing manual link starts disabled, even if you see a URL from another site. If Craft created the copy during a maintenance resave, the destination can be blank.

Check or replace the destination, turn on **Enabled** and save. Check the [publication dates](../feature-tour/shortlinks.md#link-statuses), then test the short URL on the new site.

Updating the plugin leaves existing copies unchanged. If you added sites before updating, review their switches and destinations. An older copy may already be live with another site’s URL or have **Enabled** on with no destination.

## Why did my short link resume on only one site?

If the link was paused globally, using **Set status → Enable** in the index or turning **Enabled** on in the editor switches off the saved preferences on all other sites. This prevents a campaign from going live elsewhere by accident. A later global enable won’t restore those preferences.

Select each site where you want the link to work, open the link and check the destination and dates. Turn **Enabled** on, save and reload. Ask an editor with access to repeat this for any sites you can’t edit. If you had the form open during an update, reload it before changing the switch.

If the switch stays off after saving on an older installation, update ShortLink Manager and try again. See [Link statuses](../feature-tour/shortlinks.md#link-statuses) for how the switches work together.

## Why does Set status fail after an update?

If the multisite index was open during an update or when a second site was added, reload it. Check the selected site, reselect the links and try **Set status** again. Craft can reject an old request for either Enable or Disable before it changes any links.

If the request comes from an integration, check which [status action](../developers/permissions.md#status-actions-in-integrations) it submits.

## Why does a disabled short link still open its destination?

Select the affected site, filter the index by **Disabled**, and reopen the link. If the switch is on or a bulk change failed to stick, update ShortLink Manager and disable the link again. Earlier versions could turn a link back on during a save. Updating preserves the switches currently stored in Craft.

On multisite, check whether an integration paused the link globally while someone chose **Set status → Disable** on one site. In earlier versions, that bulk change could undo the global pause. If the link should stay off everywhere, reapply the global pause through the integration and check each site’s short URL.

Test the short URL in a fresh browser session. A cached 301 or 308 can bypass Craft, so check your CDN or page cache too. A disabled link normally sends visitors to the configured 404 redirect URL. An existing [Link field](../feature-tour/integrations.md#render-a-short-link) can still display the short URL, and a QR image can still be available. Both point to the same short URL, where Craft checks the [link status](../feature-tour/shortlinks.md#link-statuses).

## Short link returns 404 or redirects to the wrong page

**Check the basics first:**

1. **Is the plugin enabled for the correct site?** Go to **ShortLink Manager → Settings → General → Enabled Sites**. An empty list means all sites are enabled. If specific sites are listed, ensure the site serving the short link is included.

2. **Is the short link enabled?** Go to **ShortLink Manager** and check the link's status. A disabled link redirects to `notFoundRedirectUrl` (default: `/`).

3. **Is the short link pending?** If the link has a future post date, it is not yet active.

4. **Is the slug prefix correct?** The short URL pattern is `/{slugPrefix}/{code}`. If you changed `slugPrefix` after creating links, old links are now at the new prefix route — the codes themselves are unchanged.

5. **Is the route registered?** Site routes are registered at plugin init. Clear caches and reload: `php craft clear-caches/all` or `ddev craft clear-caches/all`.

6. **Is there a route conflict?** Another plugin or a Craft section may have a route that conflicts with the short link prefix. ShortLink Manager registers its routes at the beginning of the rules array (highest priority), but check `config/routes.php` for conflicts.

7. **Are both ShortLink Manager and SmartLink Manager in root mode on the same host?** If both plugins have URL prefix disabled and share a host, root routes like `/{slug}` can collide. One plugin may capture requests meant for the other and trigger its own `notFoundRedirectUrl`.

## Short link creates a loop or doesn't redirect

If visiting a short link URL doesn't redirect but instead loads a Craft template or error:

- Your site may have a matching Craft URL (section, entry) that intercepts the request before the shortlink route. Check if there's a section or entry with the same slug.
- Clear all caches: Craft route caches can be stale after changing `slugPrefix`.

## Twig says it cannot find `shortlink-manager/redirect`

If a public short link, expired-link page, or QR landing page fails with a Twig template loading error such as:

```text
Unable to find the template "shortlink-manager/redirect".
```

the starter templates have not been copied into your site's `templates/` folder, or the template path setting points at a custom location where no file exists.

Open **ShortLink Manager → Setup** and follow the template task, or run:

```bash title="PHP"
php craft shortlink-manager/setup/copy-templates
```

```bash title="DDEV"
ddev craft shortlink-manager/setup/copy-templates
```

The command copies a global fallback into the path configured in settings when one or more sites enabled in ShortLink Manager cannot resolve that template. On multisite installations, Craft checks `templates/{siteHandle}/{configuredPath}` first and then the global `templates/{configuredPath}` fallback. You do not need site-specific directories when the global template exists, and the command never overwrites site-specific templates.

If Setup still reports a template missing, check every enabled site. A template that exists only under one site's handle does not provide a fallback for the others. Also verify explicit extensions exactly: `custom/redirect.html` resolves and copies as `templates/custom/redirect.html`, while the extensionless setting `custom/redirect` uses `templates/custom/redirect.twig` as its starter destination.

For a CP field containing `$ENV_VAR`, confirm that the variable is defined for the web and console processes and resolves to the intended non-empty relative path without `..`. The CP keeps the raw expression visible, while Setup, the copy command, and public rendering use its resolved value. An undefined, empty, or traversal-bearing value remains a missing, non-copyable configured template—it does not fall back to the default `shortlink-manager/...` path. The copy command fails that item before probing or writing a destination, including with `--overwrite`. After fixing the environment value, reload Setup and test the affected redirect, expired, or QR display route.

For template source paths, manual copy commands, and available variables, see [Custom templates](../developers/custom-templates.md).

## Why does the Interactions count change when I search or switch sites?

Check that you're looking at the same short link on both sites. **Interactions** shows one total across all sites that share the link. Two QR scans on the Arabic site and one on the English site should show **3** in both lists. Analytics keeps the site for each recorded interaction. Its totals can differ if you filter by date or site, or if tracking was off.

Reload the list after testing a redirect. If searching shows the new total and clearing the search brings back an older number, an earlier plugin version may be showing a cached list. Update ShortLink Manager to a version with the index fix and reopen the list. Avoid clearing analytics to refresh the display. That deletes the records and resets the counters for all links.

## Analytics are not recording

1. **Is analytics enabled?** Check `enableAnalytics` is `true` in settings.

2. **Is the link set to track?** Each short link has a **Track Analytics** toggle. Disabled links do not record clicks.

3. **Is the IP hash salt set?** Open **ShortLink Manager → Setup** if the salt is missing. Public links can still resolve when templates are present, but setup remains incomplete and analytics privacy features are limited until the salt is configured. Set the salt with:

```bash title="PHP"
php craft shortlink-manager/security/generate-salt
```

```bash title="DDEV"
ddev craft shortlink-manager/security/generate-salt
```

4. **Check plugin logs.** Enable debug logging in `config/shortlink-manager.php` (`'logLevel' => 'debug'`) and check **ShortLink Manager → Logs**.

5. **Check whether Direct Redirect is enabled.** In Direct Redirect mode, analytics only record when the short URL request reaches Craft. If a browser, CDN, Blitz, or platform static cache serves the short URL before PHP runs, repeat-hit analytics can be bypassed.

6. **Check the redirect mode under caching.**
   - If you need analytics-safe redirects under static caching, keep `directRedirect = false`
   - If you need `directRedirect = true`, add cache bypass rules for your [shortlink routes](../feature-tour/custom-domain.md#site-aware-routes)

7. **Clear stale redirect caches after changes.** If you changed a link from `301`/`308` to `302`/`307`, or changed the redirect mode, clear browser/CDN/static caches before retesting. Previously cached permanent redirects can keep masking the new behavior.

## Salt generator cannot update `.env`

If `shortlink-manager/security/generate-salt` reports that it could not write `.env`, copy the `SHORTLINK_MANAGER_IP_SALT="..."` assignment printed by the command and add it manually.

The command does not modify the existing `.env` in place. It writes a same-directory candidate, verifies its complete contents and original file mode, and only then promotes it. A failure before promotion leaves the original `.env` and neighboring files unchanged and removes the command-owned candidate. Check that the `.env` directory permits temporary-file creation and final rename, then retry or use the printed assignment. If `.env` is missing, the command only prints the assignment and does not create the file.

## Scheduled analytics cleanup does not reappear

ShortLink Manager schedules a recurring queue job for analytics cleanup. If the queue is empty after the cleanup job runs:

1. Confirm the queue worker is running.
2. Visit any CP page to let ShortLink Manager bootstrap the initial job.
3. Check that `enableAnalytics` is on.
4. Check that `analyticsRetention` is greater than `0`.

The queued job description shows when that specific queued row is due to run. Craft stores that description when the row is queued, so date/time format changes apply to newly queued rows. Existing delayed rows keep their old label until they run or are requeued. Queue labels stay compact: numeric months render numerically, while short and long month settings both render as short month names.

If a deployment or multiple web processes create duplicate pending cleanup rows, ShortLink Manager collapses the duplicate pending rows during bootstrap and keeps one row for the next scheduled run.

## Why does the same short link appear on two pages?

Links created in the same second can share a **Post Date**. In older versions, a link at the page break could appear twice while another was missing from the list or the link picker. Search for the missing link by its code before creating a replacement.

Update ShortLink Manager and reopen the list or picker. When links still tie after Craft applies your sort choices, the higher ID appears first for **Post Date** ties. If you chose an **ID** sort direction, Craft keeps it. If links were added or edited while you were browsing, start again on the first page because the results may have shifted.

## Date format changes do not appear in the short links index

The ShortLink Manager index uses the plugin date/time settings for its date columns, including **Post Date**, **Expiry Date**, **Date Created**, and **Date Updated**.

If a date-format setting does not appear to change the index:

1. Make sure you are changing **ShortLink Manager → Settings → Interface**, not only Craft's global locale preferences.
2. Check whether `config/shortlink-manager.php` sets `timeFormat`, `monthFormat`, `dateOrder`, `dateSeparator`, or `showSeconds`; config-file values override the CP settings.
3. Clear caches and reload the index.
4. Confirm the relevant column is enabled in the index column settings.

## Analytics record once, then stop under static cache

This symptom almost always means the short URL response is being cached before it reaches Craft on later requests.

### Why it happens

- With `directRedirect = true`, the initial short URL request is both the analytics event and the redirect response
- If that response is cached by the browser, CDN, or a static cache layer, later requests can bypass Craft entirely
- When Craft does not run, analytics do not run
- When analytics is enabled globally and for the link, ShortLink Manager marks the redirect `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`, but **some CDNs/edge caches still cache redirects regardless** — a `301` or `308` is the riskiest because caches treat it as permanent. So `no-store` alone is not a guarantee; you may still need explicit cache-bypass rules.

### How to fix it

Choose the mode that matches your goal:

1. **Reliable analytics under caching**
   - Keep `directRedirect = false`
   - Let the redirect template route to the internal tracking action before the final redirect

2. **Fastest direct redirect**
   - Use `directRedirect = true`
   - Prefer `302`/`307` status codes over `301`/`308` for analytics-heavy links — permanent codes are cached hardest by browsers and CDNs
   - Add cache bypass rules for your [shortlink routes](../feature-tour/custom-domain.md#site-aware-routes) if accurate repeat-hit analytics matter (even with `302`/`307`, a CDN can still cache the redirect)

Use the prefixes configured in **ShortLink Manager → Settings → URL Settings** when writing those rules. With the defaults, cache-bypass rules usually need to cover the shortlink route and any site-aware variants:

```text
/s/*
/{siteIdentifier}/s/*
```

If your **ShortLink URL Prefix** is `go`, use `/go/*` and `/{siteIdentifier}/go/*` instead. Here `{siteIdentifier}` means each exact site handle, numeric ID, or UID your generated URLs use. If QR scan analytics also need every request to reach Craft, do the same for your **QR Code URL Prefix**. With the default QR prefix this is:

```text
/qr/*
/{siteIdentifier}/qr/*
```

For a nested QR prefix such as `s/qr`, use `/s/qr/*` and `/{siteIdentifier}/s/qr/*`. Replace `{siteIdentifier}` with the values generated by your chosen token, for example `/en/s/*` for `{siteHandle}`, `/2/s/*` for `{siteId}`, or the site's UID path for `{siteUid}`.

### After changing settings

Always clear:

- Browser cache
- CDN/edge cache
- Any platform static cache

Old `301`/`308` responses can remain cached even after your plugin settings or link settings are updated.

If the Servd Asset Storage plugin is installed and enabled, ShortLink Manager queues targeted Servd static-cache purges for the public short URL and QR landing URL when a short link is saved, deleted, renamed, or when ShortLink Manager caches are cleared. After switching Direct Redirect on or off, use **Utilities → ShortLink Manager → Servd Static Cache** to queue a purge for existing shortlink and QR URLs. Servd may briefly serve a stale response while it purges or revalidates cached entries, so allow a short delay before retesting. This helps clear stale cached responses after content changes, but it does not replace cache-bypass rules for Direct Redirect mode if every hit must reach Craft for analytics.

### Diagnosing on staging or production (no `devMode`)

With the **shipped** redirect template, `?debug=1` only works when `devMode` is on, so it does nothing on staging or production. You have two options there:

- **If you control the redirect template**, render the script as `{{ shortLink.renderRedirectScript(true) }}` to allow `?debug=1` even with `devMode` off — it stops the redirect and logs the generated `goUrl` in the browser console. Use it for staging validation and revert it for production. See [Custom templates](../developers/custom-templates.md).
- **Otherwise**, diagnose caching from the **response headers**:

```bash
curl -sI 'https://example.com/s/abc123'
```

Look at:

- `x-cache: HIT` or a non-zero `age:` — a CDN/edge served a **cached** copy, so Craft did not run and analytics were skipped for that hit.
- `cache-control:` — ShortLink Manager sends `no-store, no-cache, must-revalidate, max-age=0` when global and per-link analytics are enabled; if the response is still a cached HIT, your CDN is overriding that header and needs an explicit cache-bypass rule for the short-link routes.

A fresh, uncached redirect shows `x-cache: MISS` (or no `x-cache`) and `age: 0`. To inspect the generated `goUrl` itself, use a local `devMode` environment with `?debug=1`, or temporarily switch your custom redirect template to `{{ shortLink.renderRedirectScript(true) }}` so `?debug=1` works on staging.

## Geolocation shows no country or city data

1. **Is `enableGeoDetection` set to `true`?** Check **ShortLink Manager → Settings → Analytics**.

2. **Private IP addresses cannot be geolocated automatically.** In local development, IPs like `127.0.0.1` or `192.168.x.x` leave geo fields empty unless you set both defaults:

```php
// config/shortlink-manager.php
'defaultCountry' => 'US',
'defaultCity' => 'New York',
```

Or via env vars: `SHORTLINK_MANAGER_DEFAULT_COUNTRY` and `SHORTLINK_MANAGER_DEFAULT_CITY`. If either value is missing or does not match a supported location, ShortLink Manager leaves the geo fields empty instead of inventing a fallback location.

3. **Check plugin logs instead of the queue.** Geolocation runs inline during the analytics write path, so a queue backlog is not the cause. If geo fields are blank, enable debug logging and inspect the ShortLink Manager logs for hash-salt, provider, or persistence errors.

4. **Check your geo provider rate limits.** Free tiers have request limits (ip-api.com: 45/min, ipapi.co: 1000/day). If you exceed the limit, lookups fail silently. Consider a paid API key or switch providers.

## QR code shows as broken image

PNG output uses the image driver Craft selected for the current environment. Check Craft's image settings and confirm that its effective Imagick or GD driver is available. SVG output is independent of that raster driver, so an SVG request can still work when PNG capability is unavailable.

1. **Is the QR prefix configured correctly?** The QR URL pattern is `/{qrPrefix}/{code}`. The `qrPrefix` setting defaults to an empty string, but when it is left empty the route falls back to `qr` — so default QR URLs are `/qr/abc123`. A common configuration is `s/qr`, giving URLs like `/s/qr/abc123`. Check the `qrPrefix` setting.

2. **Is the route registered?** Clear caches and reload after changing `qrPrefix`.

3. **Is the QR code enabled on the link?** Check the **QR Code Enabled** toggle on the short link edit screen.

4. **Check logs for generation errors.** Enable debug logging and inspect the log for QR generation errors (e.g., invalid logo asset, permissions issue on the cache directory).

5. **Check file permissions.** If using file-based QR caching, ensure `storage/runtime/shortlink-manager/cache/qr/` is writable by the web server.

If a logo cannot be read, copied from its Asset volume, or decoded as JPEG, PNG, or GIF, ShortLink Manager logs the logo-specific problem and returns the valid unbranded PNG. This applies to both local and remote-volume Assets because logo files are accessed through Craft's temporary-copy API.

QR cache failures do not prevent a valid image response. Invalid cached image data is ignored and replaced only after regeneration succeeds; persistent generation errors are recorded separately in the plugin logs.

## The public QR code shows an old logo

1. Open the short link on the affected site. Check its logo override first, then the default under **Settings → QR Codes**. A selected override that is in Trash or unavailable on that site produces an unbranded PNG. Clear the override to inherit the default.
2. Save your changes and download a PNG from the editor. This request bypasses the persistent QR cache. If the artwork is missing, check that the selected Asset is available on that site and that Craft can read its original file. SVG output always omits logos.
3. Compare the download with a new request for the same public image URL. If you use a CDN or reverse proxy, check the response directly from Craft too. When the origin is current, refresh the browser with caching disabled and purge that image URL at the proxy if needed. A previously cached public response can remain fresh for 24 hours.

Use **Assets** in Craft to replace the logo file. Overwriting a file directly on the storage server can bypass Craft’s cache notifications. Replacing the file in Craft updates all links using that Asset without a manual plugin cache clear.

## Persistent QR or device-detection caching is unavailable

ShortLink Manager accepts three `cacheStorageMethod` tokens, but they select two effective storage families:

1. **`file` on a durable host:** uses ShortLink Manager's plugin-owned files. Confirm `storage/runtime/shortlink-manager/cache/` is writable.
2. **`file` on an ephemeral host:** attempts to use Craft's configured application cache when it is suitable for cross-request persistence.
3. **`craft`:** explicitly selects Craft's suitable cross-request application cache.
4. **`redis`:** a backward-compatible token for the same application-cache selection as `craft`. It does not configure Redis or guarantee that Craft's cache component is Redis-backed.

If the application cache is unsuitable for cross-request persistence, ShortLink Manager disables persistent storage for these cache families rather than silently switching to another backend. Check the plugin logs and Craft's `cache` component configuration, then either use `'file'` on a durable host or configure a suitable Craft application cache and select `'craft'`.

Authenticated QR previews and exports always bypass persistent storage. Seeing no persistent cache read or write for those requests is expected and does not indicate a backend problem.

## Public QR query parameters do not change the image

This is expected. Public `/{qrPrefix}/{code}` and `/{qrPrefix}/{code}/view` URLs always use the link's saved QR configuration with global fallbacks. Styling parameters such as `size`, `format`, colors, margin, error correction, module/eye style, and logo are ignored, as are `preview`, `url`, and `linkId` mode parameters. Styled URLs created by older releases remain valid but now return the canonical saved/default output.

To change public output, update and save the link's QR fields. To preview unsaved styling, use the authenticated control panel: the settings preview uses the selected default size, while edit-page previews are fixed at 150px. For export, use the edit-page or sidebar download menu: presets are 256, 512, 1024, and 2048px, while custom authenticated downloads accept 100–4096px. Public `download=1` uses the saved/default size and format.

## QR code downloads as wrong file type

Public downloads use the link's saved format with `defaultQrFormat` as the fallback; a public `?format=svg` parameter is intentionally ignored. Choose the format on the link and save it for canonical public output, or use the authenticated control-panel download menu for an unsaved PNG/SVG export. The normalized effective format controls bytes, MIME type, filename token, and extension together. The normalized effective size likewise controls dimensions and the `{size}` filename token.

## QR error correction does not match the requested level

1. **Public route:** it uses the saved/global `defaultQrErrorCorrection`; public query parameters do not change it.
2. **Authenticated control-panel preview or export:** request values may use `L`, `M`, `Q`, or `H`; values are case-insensitive and trimmed.
3. **Direct programmatic render:** pass `errorCorrection` to `getQrCode()` or `getQrCodeDataUri()`.
4. **Check config-file overrides:** a value in `config/shortlink-manager.php` overrides the Control Panel setting.

If `defaultQrErrorCorrection` itself contains an invalid value, ShortLink Manager uses `M`. All four supported levels apply to both PNG and SVG. For a logo-bearing code, `H` is the appropriate starting point, but scan-test the final output at its intended size because the logo still covers part of the symbol.

Authenticated previews and exports send private/no-store response headers and bypass persistent QR cache reads and writes. If an unsaved control-panel preview looks stale, inspect the request and response rather than clearing the shared QR cache. Canonical public and direct programmatic renders continue to use the effective file or Craft application-cache decision described in [Persistent QR or device-detection caching is unavailable](#persistent-qr-or-device-detection-caching-is-unavailable).

## Settings save shows numeric field errors

Numeric settings such as QR cache duration, device detection cache duration, QR size, and logo size must be whole numbers within the range shown in the field instructions.

If a settings save fails, keep the submitted form open and check the inline field errors. ShortLink Manager validates the posted values before saving and does not partially save invalid settings.

## Why did a disabled link start redirecting after I copied it from CSV?

Older exports could show `enabled` as `1` when the site switch was on but the link was disabled globally. Disable the copy on any affected sites. Updating the plugin leaves existing files and imported links unchanged.

For a fresh copy, export the original again and check that each site you want to keep disabled shows `0`. Map the **Enabled** column during import. If you skip it, imported rows default to enabled. Use a new code because the [import wizard](../feature-tour/import-export.md) skips existing codes.

## Why does my CSV row show a site error or a different site than I expected?

Check the mapped `siteHandle` first. A nonblank handle wins even if the ID points elsewhere. Correct an unknown handle or leave it blank to use `siteId`. If your spreadsheet changed an ID to a decimal or scientific notation, replace it with the digits of the site ID and [preview the CSV again](../feature-tour/import-export.md#multi-site-imports).

Older versions could read `2x` as site 2 or show a different site in the preview when a handle was present. Updating leaves previous imports unchanged. For a code you already imported, check each site’s destination and enabled switch in the editor. Reimporting skips existing codes.

## Why do the import totals differ from the preview?

Compare **Import History** with the valid rows in the preview. Duplicate and invalid rows are skipped. If processing stops for a code, the totals also exclude rows that never ran and rows whose save could not be confirmed.

1. Note the code and site in the warning. If it says the changes were saved, the row already counts as imported.
2. Select that site in the short links index and open the code. Compare the destination and enabled switch with your CSV. Craft can copy a destination from the first site even when the other site’s row never ran.
3. Correct existing codes in the editor. Uploading the same code again skips it on every site. If the code is absent, check your site access and resolve the reported problem before importing it again.

Earlier versions could count saved rows as failures after an interruption. Updating leaves past history entries unchanged.

## Why is destinationUrl blank in my CSV?

For a manual link, check whether the linked entry, category, asset or Commerce destination is publicly available on the row’s site. Even a temporary pause can leave the URL blank. The export keeps the row and its switches but leaves out the old address. Preview reports “Missing required field: destinationUrl” even if you leave `enabled` unmapped.

Publish or restore the destination and export again, or enter a working URL in `destinationUrl` for each affected site. Upload the revised file and check every site in preview. If you already imported another site under the same code, [edit the existing link](#why-is-my-imported-short-link-disabled-on-another-site) to add the missing destination.

**Using an older CSV?** It may still contain an unpublished page’s address or a URL copied from another site. Open each destination on the receiving site and replace obsolete addresses before importing. Manual imports treat those addresses as custom URLs. A valid URL format alone cannot tell you whether the page still exists.

## Why is my imported short link disabled on another site?

A destination can appear in the editor even when the link is disabled. Check that the CSV included a row for that site, then check **Import History** for failures. The site must be enabled in ShortLink Manager and you need Craft’s **Edit site** permission when you submit the import.

If the code already exists, select the affected site in the short links index, open the link, check the destination and enable it there. Import skips existing codes. For future imports, [include a row for every intended site](../feature-tour/import-export.md#multi-site-imports).

Earlier versions could enable sites missing from the CSV. Updating leaves existing switches unchanged. Ask someone with access to all affected sites to review older imports and disable any unintended destinations.

## CSV import fails with "Failed to parse CSV"

1. **Is the file valid UTF-8 CSV?** Re-save the file as UTF-8 CSV from your spreadsheet tool. Excel's default encodings and stray BOMs are the most common cause.
2. **Is the file within limits?** Imports accept up to 4,000 rows and 5 MB per file.
3. **Is the delimiter detected correctly?** If auto-detection struggles, specify the delimiter (comma, semicolon, or tab) manually on the upload step.

In production the flash message intentionally shows a generic "An unexpected error occurred." — the underlying parse error is written to the plugin log. With `devMode` enabled, the flash message includes the real error instead. Check **ShortLink Manager → Logs** (or `storage/logs/`) for the specific cause.

## Custom short domain not working

1. **Does DNS resolve?** The domain must point to your Craft server.

2. **Is there a vhost entry?** Your web server (Apache/nginx) must have a vhost serving Craft from that domain.

3. **Is `shortlinkBaseUrl` set correctly?** It must include the protocol: `https://short.example.com` (not `short.example.com`).

4. **Does the URL validate?** `shortlinkBaseUrl` must pass URL validation (starts with `http://` or `https://`). Check for trailing slashes or extra whitespace.

5. **Does a generated multisite path contain a current identifier?** `{siteHandle}`, `{siteId}`, and `{siteUid}` paths match exact current Craft site values. A renamed handle, deleted-site ID, stale UID, random number, or UUID-shaped value correctly returns 404. Regenerate or update any stored/external URL that still carries an old identifier.

## Headless / decoupled Craft setup — wrong short link domain

In a headless setup, the site's `baseUrl` typically points to the frontend application (e.g., `https://frontend.example.com`), not the Craft backend where shortlink routes are served. Without configuration, generated short link and QR code URLs point to the frontend domain — where the `/s/{code}` routes don't exist.

**Fix:** Set `shortlinkBaseUrl` to your Craft backend or dedicated short domain:

```php
// config/shortlink-manager.php
'shortlinkBaseUrl' => App::env('SHORTLINK_BASE_URL'),
```

```bash
# .env
SHORTLINK_BASE_URL=https://links.example.com
```

This only changes generated URLs (copy buttons, QR codes, exports). The actual routes still need to be served by Craft — ensure the short domain points to your Craft installation.

## Why does a list of short links run so many user queries?

By default, each read of `link.author` or `link.getAuthor()` looks up the assigned user again. If you display authors in a loop, [load authors with the links](../developers/element-queries.md#show-authors-in-a-list) using `.with(['author'])` before `.all()`. Leave it out if you only display the code or need to see user edits made later in the same request.

## A duplicate has no author or is missing from enabled links

Older versions could lose the author or post date when saving a copy across multiple sites. This could happen after someone cleared the original author or an integration reset the post date while duplicating the link.

Update ShortLink Manager to protect new copies. For an existing copy, clear any status filter, find the copy by its code, and open it. Check **Author** and **Post Date** before saving. Choose the intended publication time carefully, especially for scheduled links. These values apply across sites.

## A duplicated short link works only on the site where I copied it

If the original works across sites but the copy sends visitors to the homepage or your configured fallback, check the copy on a site where it fails.

1. In **ShortLink Manager**, switch to the affected site and open the **copy**. Confirm that both the site and the link are enabled.
2. Check the destination for that site. If it’s correct, save the copy with its existing code.
3. Open the copy’s short URL on each enabled site and confirm it reaches the local destination.

Older copies can show the new code in the control panel while Craft still has the original slug for other sites. Saving the copy brings those slugs into sync. New duplicates use the same code across sites, but updating the plugin alone leaves existing copies unchanged.

## A short link opens a page in another language

Check which site Craft selects for the public hostname and path. Then open that site in ShortLink Manager. A **Custom URL** can intentionally point to another language, including a URL copied by CSV import. Correct it there if necessary.

ShortLink Manager checks whether the selected destination is available on the requested site, even for older codes. If the destination is unavailable, visitors follow the [404 redirect](#why-does-an-enabled-short-link-send-visitors-to-the-404-redirect). Check for a matching Redirect Manager rule or a cached permanent redirect if you still reach another language.

## Multisite short links all resolve to the same site

If you use `shortlinkBaseUrl` on a multisite install, all sites produce the same URL (e.g., `https://short.ly/s/abc123` for EN, AR, and FR). When a request arrives, Craft resolves the site from the hostname — which maps to only one site. The other sites' versions of that short link are unreachable.

This can also look like the destination URL is "wrong" after editing a link. ShortLink destinations are site-specific. If the CP is showing the EN site value but the visitor opens a host that Craft resolves as a different site, ShortLink Manager will use that other site's destination row.

For example:

- EN site destination: `https://example.com/en-destination`
- Dedicated short-domain site destination: `https://example.com/old-destination`
- Opened URL: `https://short.example.com/s/abc123`

If `short.example.com` is configured as the dedicated short-domain site, Craft resolves the request as that site, so the redirect uses `https://example.com/old-destination` even if the EN edit screen shows `https://example.com/en-destination`.

Check the site switcher on the short link edit screen and verify the destination value for the same site that serves the public short URL. If Pass Query Params is enabled, the internal tracking action parameters such as `code`, `site`, or `src` may also be forwarded to the final destination.

**Fix:** Use `shortlinkBaseUrl` with `{siteHandle}`, `{siteId}`, or `{siteUid}` instead. Handles are usually the easiest to read:

```php
// config/shortlink-manager.php
'shortlinkBaseUrl' => 'https://short.ly/{siteHandle}',
```

This produces site-specific URLs (`https://short.ly/en/s/abc123`, `https://short.ly/fr/s/abc123`) and registers site-aware redirect and QR routes so the controllers resolve the exact site from the URL path. Numeric ID and UID tokens use the same route behavior.

> [!TIP]
> Rule of thumb: Single-site or headless with one site → `shortlinkBaseUrl`. Multisite → tokenized `shortlinkBaseUrl`; prefer `{siteHandle}` for readable URLs unless IDs or UIDs better suit your deployment.

See [Custom Domain](../feature-tour/custom-domain.md) for full configuration details.

## `shortlinkBaseUrl` token validation error

```text
Unsupported token in shortlink base URL.
```

Only `{siteHandle}`, `{siteId}`, and `{siteUid}` are supported tokens. Check that your `shortlinkBaseUrl` does not use `{siteName}`, `{locale}`, or any other custom tokens.

## SEOmatic tracking events not firing

SEOmatic tracking requires a rendered redirect template, enabled analytics, an enabled SEOmatic integration, and the matching event switch. When global Direct Redirect is enabled and the link has not opted out, the response is HTTP-only and no browser events fire, including for `src=qr`. Internal analytics and hit counting still run when the request reaches Craft.

To enable SEOmatic tracking:
- Set `directRedirect` to `false` globally, or
- If Direct Redirect is enabled globally, set the per-link `directRedirect` override to `false`

Also confirm your template renders `renderRedirectSeomaticTracking()` before `renderRedirectScript()`. Check the effective Event Prefix in settings: new installs use `short_links`, while saved/configured prefixes such as `shortlink_manager` remain unchanged. Your GTM triggers must match that value.

Use this expected sequence when inspecting the browser data layer:

| Visit | Expected ShortLink events, when selected |
|---|---|
| Normal rendered page, automatic navigation | `redirect`, then a two-second grace period before navigation |
| Rendered `src=qr` page, automatic navigation | `qr_scan` on arrival, then `redirect` |
| Normal page with an allowed debug pause | None |
| `src=qr` page with an allowed debug pause | `qr_scan` only |
| QR image or display page | None |
| Direct Redirect response | None |

ShortLink Manager does not add a page-view event; use your normal GA4 page view. A `src=qr` URL is attribution, not evidence of a physical scan. The data layer event must also be consumed by your configured GTM/GA4 tag to reach Analytics.

Check that the queue names match. ShortLink Manager uses the active SEOmatic Google Tag Manager script’s **DataLayer Variable Name** for the rendered site, including environment-backed names. Inspect that queue: for example, `window.linkEvents` when the configured name is `linkEvents`, or `window.dataLayer` for the default. GTM initialization must preserve existing entries with `window.linkEvents = window.linkEvents || []` (using your actual queue name). Replacing it with an empty array can discard a QR-arrival event queued before GTM loads. Check the rendered script for each site you test, including any saved SEOmatic script customization.

Automatic navigation allows two seconds after its initial 100 ms callback when a selected redirect or QR-arrival event has been queued. QR-only tracking adds this wait only for `src=qr`; disabled/unavailable tracking or no applicable event keeps the original 100 ms timing. If events still disappear, check that the page serves the current helper code rather than a stale cached copy.

Use GTM Preview to identify the event and tag firing, then verify receipt in GA4. A data-layer push or tag firing is not a delivery guarantee; consent, privacy settings, blockers, and navigation can affect browser analytics independently of ShortLink Manager's own server-side analytics.

See [Direct Redirect](../feature-tour/direct-redirect.md) and [Integrations](../developers/integrations.md).

## ShortLinks do not appear in SEOmatic Content SEO

ShortLink Manager only registers ShortLinks with SEOmatic when SEOmatic is installed, enabled, and the ShortLink Manager SEOmatic integration is enabled.

Check these items:

1. Confirm SEOmatic is installed and enabled in Craft.
2. Confirm **ShortLink Manager → Settings → Integrations → SEOmatic** is enabled, or add `'seomatic'` to `enabledIntegrations`.
3. Clear SEOmatic metadata and sitemap caches if you recently changed integration settings.

SEOmatic source-field dropdowns only list actual Craft custom fields from the ShortLink field layout, plus SEOmatic's built-in title source. For per-link SEO descriptions or images, add a SEOmatic SEO field to the ShortLink layout, or add your own text/asset fields and map those fields in SEOmatic Content SEO.

## Custom redirect template still skips tracking

If you override `templates/shortlink-manager/redirect.twig`, use `{{ shortLink.renderRedirectScript() }}` (which forwards through the tracked `goUrl` hop) rather than redirecting straight to `destinationUrl` / `shortLink.url`.

For non-direct redirects, the tracked flow is:

1. Render the redirect template
2. Redirect to `goUrl`
3. Let the internal action route record analytics and issue the final redirect

If your custom template redirects straight to `destinationUrl`, the tracking hop is bypassed. For SEOmatic, also render `{{ shortLink.renderRedirectSeomaticTracking() }}` before the navigation helper. A custom redirect or meta refresh does not call the automatic redirect event.

With the shipped template (`{{ shortLink.renderRedirectScript() }}`), `?debug=1` works **only when `devMode` is enabled** — it does nothing on staging or production. In a `devMode` environment, add `?debug=1` to a rendered short link URL to stop the browser before the second hop and log the generated `goUrl` in the browser console, so you can confirm custom domains and multisite site parameters before the final redirect runs. To debug on staging without `devMode`, switch your custom template to `{{ shortLink.renderRedirectScript(true) }}` (allows `?debug=1` regardless of `devMode`); otherwise diagnose from the response headers — see [Diagnosing on staging or production](#diagnosing-on-staging-or-production-no-devmode).

## Redirect Manager integration not creating redirects

1. **Is the integration enabled?** Check `enabledIntegrations` includes `'redirect-manager'` in settings.

2. **Is Redirect Manager installed?** The integration only activates if Redirect Manager is installed and enabled.

3. **Are the trigger events configured?** Check `redirectManagerEvents`. The default is `['slug-change']`, which creates a redirect when a short link's code is changed. This is currently the only supported event.

## `debug` log level not working

Debug logging requires `devMode` to be enabled. If you set `logLevel = 'debug'` in config but `devMode` is `false`, the plugin automatically falls back to `'info'` and logs a warning. Enable `devMode` in `config/general.php` for debug logging.

## Slug prefix conflicts with another plugin

ShortLink Manager validates `slugPrefix` and `qrPrefix` against Smart Links (if installed). If you get a conflict warning, change one of the prefixes in settings to a value the other plugin does not use.

## Performance: slow redirects

If redirects feel slow:

- **Enable Direct Redirect** globally to skip template rendering, then opt out links that need the rendered page
- **Check the queue.** Analytics processing runs synchronously in the redirect flow before the response is sent. If the analytics write is slow, the redirect is slow. Ensure your database is performing well.
- **Enable QR code caching** (`enableQrCodeCache = true`) if QR scans are slow

## Getting help

- Check plugin logs: **ShortLink Manager → Logs**
- Enable debug logging: `'logLevel' => 'debug'` in `config/shortlink-manager.php` (requires `devMode`)
- Check Craft's general logs: `storage/logs/web.log`
- For persistent issues, include your ShortLink Manager version and relevant log entries when reporting

## SQL Errors on PostgreSQL (Column Does Not Exist / Ambiguous)

```text
SQLSTATE[42703]: column "..." does not exist
SQLSTATE[42702]: column reference "..." is ambiguous
```

Either of these on a PostgreSQL install — in analytics pages, dashboards, or tracking — means you're on a version whose SQL was only exercised on MySQL. PostgreSQL folds unquoted identifiers to lowercase and resolves upsert column references differently; MySQL surfaces neither, so the issues were invisible there.

**Fix:** Update to the latest version. All plugin SQL is now dialect-safe on both MySQL and PostgreSQL.
