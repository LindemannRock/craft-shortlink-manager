# Short links

Shorten any URL in the Control Panel — no code required. Every short link gets a code, a redirect, optional expiry, and click tracking out of the box.

## What you'll use it for

- Share short, readable URLs in emails, social posts, or print — instead of long slugs nobody types.
- Create vanity links for campaigns: `/s/summer-sale` instead of `/s/abc123XY`.
- Attach a short link to an entry, category, asset, Commerce product, or variant so its destination stays in sync when the element URL changes.
- Schedule links with post and expiry dates: a Black Friday link that goes live at midnight and expires the next day.
- Track per-link clicks with analytics, or disable tracking for specific links.

## Create your first short link

Go to **ShortLink Manager → New ShortLink** in the Control Panel.

![New short link form showing code, destination, and optional fields](../images/shortlinks-new-link.webp)

**Required fields:**

- **Title / Code** — the short code. Leave blank for an auto-generated code, or type your own vanity code.
- **Destination** — the URL visitors are redirected to. Enter any full URL (e.g., `https://example.com/long-path`) or a relative path (e.g., `/products`). Alternatively, pick a Craft element — the destination URL then stays in sync with that element.

**Optional fields:**

- **HTTP Code** — redirect status: `301` (permanent), `302` (temporary), `307` (temp, method preserved), `308` (perm, method preserved). Defaults to the `defaultHttpCode` setting (`302` by default).
- **Pass Query Params** — when enabled, query parameters appended to the short URL are forwarded to the destination. Overrides the global `passQueryParams` setting. Set to `null` to use the global setting.
- **Direct Redirect** @since(5.12.0) — bypass the redirect template for an immediate server-side HTTP redirect. Overrides the global `directRedirect` setting. Fastest path, but repeat-hit analytics can be affected by browser/CDN/static caching because the short URL request itself becomes the tracked redirect request. See [Direct Redirect](direct-redirect.md).
- **Track Analytics** — whether click tracking is recorded for this link. Enabled by default.
- **Post Date** — when the link becomes active. Visitors clicking before this date are sent to `notFoundRedirectUrl`.
- **Expiry Date** — when the link stops working. Expired links redirect to the expired template (or `expiredRedirectUrl` if set).
- **Expired Redirect URL** — where to send visitors when this specific link has expired. Overrides the global expired template.
- **Expired Message** — custom message shown on the expired page. Overrides the global `expiredMessage` setting.
- **Folder** — assign the link to an organizational folder (one folder per link). Folders are managed at **ShortLink Manager → Folders & Tags**.
- **Tags** — assign one or more tags to the link (comma-separated). Tags are managed at **ShortLink Manager → Folders & Tags**.

### Which sites go live when you save?

On a multisite installation, **Enabled** controls the site you selected. When you first save a short link in the Control Panel, Craft also creates copies on the other sites. Sites you can’t edit start disabled. Other sites you can edit start enabled by default.

Suppose you can edit English and French but someone else manages German. If you create the link in English with **Enabled** off, French can still go live immediately. German keeps its destination and stays disabled. For a coordinated launch, set a future **Post Date** before saving and check each site’s switch before that date.

**If you add a site later**, existing manual short links stay off there until you enable them. For example, after you add French, editing a German destination or changing the German status can create a French copy with the German URL. A Craft maintenance resave can create the copy with a blank destination instead.

Select the new site and review the destination before you publish. You can save a local URL with **Enabled** off, then turn it on and save when you’re ready.

The entry sidebar also shows an attached short link without leaving the editor:

![ShortLink Manager sidebar panel on an entry edit screen, showing the short URL, copy button, and QR code preview](../images/shortlinks-element-sidebar.webp)

---

## Link types

ShortLink Manager has two link types:

| Type | How the code is created | Example |
|------|------------------------|---------|
| **Auto-generated** | Random alphanumeric code (length controlled by `codeLength`) | `/s/abc123XY` |
| **Vanity URL** | You provide a human-readable code | `/s/summer-sale` |

You can change the link type later by editing the short link. Switching an existing Vanity URL back to Auto-generated generates a fresh random code.

## Link statuses

| Status | Meaning |
|--------|---------|
| **Enabled** | Active and redirecting visitors |
| **Disabled** | Not active — visitors are sent to `notFoundRedirectUrl` |
| **Pending** | Post date is in the future — not yet active |
| **Expired** | Expiry date has passed — shows expired template or `expiredRedirectUrl` |

To pause a campaign, turn off **Enabled** in the editor and save. For several links, select them in the index and choose **Set status → Disable**. On a multisite installation, check the selected site first. Other sites keep their own switches. If an integration pauses a link globally while you’re disabling it on one site, the global pause stays in effect.

To resume several links, select the site and the links in the index, then choose **Set status → Enable**. For a single link, you can also turn **Enabled** on in the editor and save. Sites that are already live stay live. The original dates still apply, so a link with a future post date returns to **Pending**.

A link can also be paused globally. For example, you might have disabled it before adding a second site, or created it with `enabled: false`. Editing the destination while the switch stays off preserves each site’s saved preference.

**The first time you resume a globally paused link, only the selected site is enabled.** This applies in both the editor and the index. This clears any saved on switches on other sites, including sites you can’t edit. To resume there too, have someone with access enable each site in turn.

For example, if you resume the French site first and the English site next, both stay on. Other existing sites stay off until you enable them.

## Short link URL structure

Short links follow this pattern:

```
{siteBaseUrl}/{slugPrefix}/{code}
```

With default settings (`slugPrefix = 's'`):

```
https://example.com/s/abc123XY
```

When a custom short domain is set:

```
https://short.example.com/s/abc123XY
```

The `slugPrefix` can be any alphanumeric string (e.g., `go`, `l`, `link`). See [Custom Domain](custom-domain.md) for domain configuration.

## Code uniqueness and vanity rules

Codes are stored as slugs (lowercased, spaces replaced with hyphens). A code `Summer Sale` becomes slug `summer-sale`. If a slug already exists, the CP shows a validation error.

Vanity codes support letters, numbers, underscores, and hyphens. Spaces are allowed and converted to hyphens in the URL. Maximum length is not enforced by the plugin, but keep codes short for usability.

Reserved codes (configurable via `reservedCodes`) cannot be used as vanity codes: `admin`, `api`, `login`, `logout`, `cp`, `dashboard`, `settings`.

## Linking to Craft elements

Instead of entering a destination URL manually, you can link a short link to a Craft element. The Control Panel picker supports entries, categories, and assets. When Craft Commerce is installed, it also supports products and variants. When the linked element's URL changes (slug update, section change, product URL update, etc.), the short link's destination URL updates automatically.

To link to a Craft element, use the element picker in the edit screen. The destination URL field is populated automatically and kept in sync.

When you choose an **Entry**, **Category**, **Product**, or **Variant**, each site starts with the local URL for that selection. The same code can send English visitors to `/news` and French visitors to `/fr/actualites` from the first click. If you choose a blue shirt, for example, the French link keeps the variant selection in the local product URL, such as `/fr/chemises?variant=42`.

### What if a translation isn’t live?

Suppose your Arabic short link is enabled but the linked entry is live only in English. Visitors to the Arabic short URL follow your **Default 404 Redirect URL** unless Redirect Manager has a matching rule. Publishing the Arabic entry makes the same code and QR code work again. Leave the short link enabled if you want it to resume automatically.

ShortLink Manager checks the selected element on the requested site each time it redirects. A missing, disabled, scheduled, expired or deleted destination, or one without a public URL, won’t receive traffic. A Commerce variant needs a live product too. An asset needs a public file URL on that site. An unsuccessful handoff doesn’t count as a click.

This also applies to existing codes, even if the editor still shows an address from another site. The short link keeps its own switch and dates. If the short link itself expires, its usual expiry redirect or message takes precedence.

You can choose a different destination on one site. Saving the link on another site leaves that choice in place. If you select **Custom URL** on the French site and enter a campaign address, later edits to the original entry leave that address alone. Pick the entry again on the French site to resume automatic updates.

### What if someone deletes the destination?

The short link stays in ShortLink Manager. Its code, schedule, site switches, QR settings and click history stay intact. On sites that pointed to the deleted item, an otherwise active link follows your [not-found settings](../get-started/configuration.md). Sites with another destination keep working.

Restore the item from Craft’s Trash to use it again. To send visitors somewhere else, open the manual short link on the affected site, pick another item or select **Custom URL**, then save and test the original code. Restoring the old item leaves your replacement in place.

After permanent deletion, choose a replacement on each affected site. You can keep using the printed QR code.

## Bulk actions

From the element index, select links and use the action menu:

- **Enable / Disable** — toggle active status
- **Delete** — move selected links to Trash across all sites
- **Duplicate** — create a copy of each selected link with a unique code
- **Set Folder** — move selected links into a chosen folder (replaces any existing folder assignment)
- **Clear Folder** — remove the folder assignment from selected links
- **Add Tags** — append tags to selected links without removing existing tags
- **Remove Tags** — remove specific tags from selected links
- **Clear Tags** — remove all tags from selected links

A duplicate keeps the original **Author** and **Post Date**, including a future publication date. If the original has no author, Craft lists you as the author of the copy. A missing post date defaults to the time you duplicate the link.

On multisite installations, the copy shares one code, author, and post date across sites. Each site keeps its own destination.

## Sorting and filtering

The element index supports sorting by:
- Code/Slug
- Interactions (click count)
- Expiry Date
- Date Created
- Date Updated

Filter by status using the status toolbar (All, Enabled, Disabled, Pending, Expired).

Three link sources appear in the sidebar: **All Links**, **Auto-generated**, **Vanity URLs**.

---

## Creating short links programmatically

Create a short link from PHP or Twig using `ShortLinksService` or the Twig variable. See [Template Variables](../developers/template-variables.md) for the Twig API.
