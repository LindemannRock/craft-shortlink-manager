# ShortLink queries

Query short links in PHP or Twig to power dynamic link listings, per-entry QR panels, and analytics dashboards. ShortLink Manager registers a custom element type (`ShortLink`) that supports Craft's standard element query API — use `ShortLink::find()` in PHP or `craft.shortLinkManager.shortLinks()` in Twig.

## Basic queries

```twig
{# All enabled short links #}
{% set links = craft.shortLinkManager.shortLinks().all() %}

{# Get one link by code #}
{% set link = craft.shortLinkManager.shortLinks({slug: 'summer-sale'}).one() %}

{# Get the first link linked to an entry #}
{% set link = craft.shortLinkManager.shortLinks({elementId: entry.id}).one() %}

{# Count all expired links #}
{% set count = craft.shortLinkManager.shortLinks().status('expired').count() %}
```

## Query parameters

### Standard Craft parameters

All standard `ElementQuery` parameters work:

| Parameter | Type | Description |
|-----------|------|-------------|
| `id` | `int\|int[]` | Element ID(s) |
| `siteId` | `int\|int[]` | Filter by site |
| `status` | `string\|string[]` | `enabled`, `disabled`, `pending`, `expired` |
| `limit` | `int\|null` | Number of results |
| `offset` | `int` | Offset for pagination |
| `orderBy` | `string` | Column to sort by |

### ShortLink-specific parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| `slug` | `string\|string[]` | Short code slug(s) |
| `linkType` | `string\|string[]` | `'code'` (auto-generated) or `'vanity'` |
| `shortLinkType` | `string\|string[]` | `'auto'` (field-managed) or `'manual'` (standalone) |
| `elementId` | `int\|int[]` | Linked element ID(s) |
| `expired` | `bool` | Filter expired links (`true` / `false`) |
| `httpCode` | `int\|int[]` | Redirect status code(s) |
| `trackAnalytics` | `bool` | Filter by analytics tracking enabled |
| `folderId` | `int\|int[]` | Filter by folder ID (use `0` for "No Folder") |
| `tagSlug` | `string\|string[]` | Filter by tag slug(s) |

## Status values

Use `link.status` in Twig or `$link->getStatus()` in PHP to decide whether a link is active. Craft checks two switches before the publication dates. The `enabled` property is global and `getEnabledForSite()` reads the current site’s switch. On a single-site installation, a disabled link can have `enabledForSite` set to `true` while `enabled` is `false`.

Default array results expose both keys. When selecting specific columns, include both switches and the publication dates if you need to determine availability.

| Status | Description |
|--------|-------------|
| `enabled` | Active — post date passed, not expired, element enabled |
| `disabled` | The global switch or this site’s switch is off |
| `pending` | Post date is in the future |
| `expired` | Expiry date has passed |

```twig
{# Get all expired links #}
{% set expired = craft.shortLinkManager.shortLinks().status('expired').all() %}

{# Get links expiring soon (use PHP for date logic) #}
{% set links = craft.shortLinkManager.shortLinks().status(['enabled', 'expired']).all() %}
```

## Filtering by link type

```twig
{# Only auto-generated links #}
{% set autoLinks = craft.shortLinkManager.shortLinks({linkType: 'code'}).all() %}

{# Only vanity URLs #}
{% set vanityLinks = craft.shortLinkManager.shortLinks({linkType: 'vanity'}).all() %}
```

## Filtering by linked element

```twig
{# Get the short link for this entry #}
{% set link = craft.shortLinkManager.shortLinks({
    elementId: entry.id,
    siteId: currentSite.id,
}).one() %}
```

## Ordering

```twig
{# Most clicked first #}
{% set topLinks = craft.shortLinkManager.shortLinks()
    .orderBy('shortlinkmanager.hits DESC')
    .limit(10)
    .all() %}

{# Expiring soonest first #}
{% set expiringSoon = craft.shortLinkManager.shortLinks()
    .status('enabled')
    .orderBy('shortlinkmanager.dateExpired ASC')
    .limit(5)
    .all() %}
```

Available order columns: `slug`, `shortlinkmanager.hits`, `shortlinkmanager.dateExpired`, `shortlinkmanager.postDate`, `elements.dateCreated`, `elements.dateUpdated`, `elements.id`.

## Pagination

```twig
{% set query = craft.shortLinkManager.shortLinks().orderBy('elements.dateCreated DESC') %}
{% set pageInfo = craft.app.request.getParam('p') %}

{% paginate query.limit(20) as pageInfo, links %}
    {% for link in links %}
        <div>{{ link.url }}</div>
    {% endfor %}

    {% if pageInfo.prevUrl %}<a href="{{ pageInfo.prevUrl }}">Previous</a>{% endif %}
    {% if pageInfo.nextUrl %}<a href="{{ pageInfo.nextUrl }}">Next</a>{% endif %}
{% endpaginate %}
```

## Show authors in a list

If you show the author beside each code, add `.with(['author'])` before fetching the links. Craft groups the results by site. ShortLink Manager looks up the distinct author IDs in each group together, so reading an author again inside the loop costs no extra user query.

```twig
{% set links = craft.shortLinkManager.shortLinks().with(['author']).limit(40).all() %}
{% for link in links %}
    {% set writer = link.author %}
    <p>{{ link.code }} — {{ writer ? writer.fullName : 'No author' }}</p>
{% endfor %}
```

In PHP, use `ShortLink::find()->with(['author'])->all()`. Both `$link->author` and `$link->getAuthor()` return a single Craft user or `null` when the author is unset or unavailable. The lookup uses the same site and status defaults as an ordinary user lookup.

Each link holds its own snapshot, including a missing result. If you edit a user and need the latest values, fetch the links again or leave out `with(['author'])` for a fresh lookup on each access. Reading a changed or cleared `authorId` discards the old snapshot. Clones also start with ordinary lookups.

Use the plain `author` handle on element results. Include `shortlinkmanager.authorId` if you select columns yourself. Arrays, IDs and counts do not load users. Aliases, nested paths, custom criteria and a custom field named `author` keep Craft's usual behavior.

## ShortLink element properties

Properties available on a `ShortLink` element in Twig:

| Property | Type | Description |
|----------|------|-------------|
| `id` | `int` | Element ID |
| `author` | `User\|null` | [Author user](#show-authors-in-a-list) |
| `authorId` | `int\|null` | Author user ID |
| `code` | `string` | The short code (as entered) |
| `slug` | `string` | The URL slug (sanitized code) |
| `linkType` | `string` | `'code'` or `'vanity'` |
| `shortLinkType` | `string` | `'auto'` or `'manual'` |
| `destinationUrl` | `string` | Saved site-specific URL. For an element, use the short URL for delivery so publication and the current address are checked |
| `expiredRedirectUrl` | `string\|null` | Where to redirect when expired |
| `expiredMessage` | `string\|null` | Custom expired message |
| `elementId` | `int\|null` | Linked element ID |
| `elementType` | `string\|null` | Linked element class |
| `dateExpired` | `DateTime\|null` | Expiry date |
| `postDate` | `DateTime\|null` | Publish date |
| `httpCode` | `int` | Redirect status code |
| `trackAnalytics` | `bool` | Whether analytics is tracked |
| `passQueryParams` | `bool\|null` | Pass query params override |
| `directRedirect` @since(5.12.0) | `bool\|null` | Direct redirect override |
| `hits` | `int` | Total click count |
| `qrCodeEnabled` | `bool` | QR code enabled |
| `qrCodeSize` | `int` | QR code size in pixels |
| `qrCodeColor` | `string\|null` | QR foreground color |
| `qrCodeBgColor` | `string\|null` | QR background color |
| `qrCodeEyeColor` | `string\|null` | QR eye color |
| `qrCodeFormat` | `string\|null` | QR format override |
| `qrLogoId` | `int\|null` | QR logo asset ID (overrides default) |
| `folderId` | `int\|null` | Plugin-internal folder ID |
| `tagNames` | `array` | Plugin-internal tag names |
| `status` | `string` | Current status |
| `url` | `string` | The full short link URL |

## ShortLink element methods

| Method | Returns | Description |
|--------|---------|-------------|
| `getUrl()` | `string` | Full public short link URL |
| `getQrCodeUrl(options)` | `string` | Canonical public raw-image URL. Style options are ignored; `download` remains supported |
| `getQrCodeDisplayUrl(options)` @since(5.1.0) | `string` | Canonical public display-page URL. The options argument is retained for compatibility but is ignored |
| `getQrCodeDataUri(options)` | `string` | Base64 data URI for inline embedding. Trusted server-side rendering options remain supported (100–1000px) |
| `getQrCode(options)` | `string` | Raw QR code binary data. Trusted server-side rendering options remain supported (100–1000px) |
| `getLinkedElement()` | `ElementInterface\|null` | The linked Craft element |
| `getAuthor()` | `User\|null` | The author user |
| `isExpired()` | `bool` | Whether the link is expired |
| `getAnalytics(filters)` | `array` | Click statistics |
| `renderRedirectScript(allowDebugOverride)` @since(5.23.0) | `Markup\|null` | Tracked client-side redirect script (forwards through the `goUrl` hop). `?debug=1` is devMode-only by default; pass `true` to allow it outside devMode |
| `renderRedirectSeomaticTracking()` @since(5.24.0) | `Markup\|null` | Initializes selected QR-arrival and automatic-redirect tracking; render before `renderRedirectScript()` |
| `renderQrSeomaticTracking()` @since(5.24.0) | `Markup\|null` | Compatibility helper for QR display templates; returns `null` and emits no event |
| `renderSeomaticTracking(eventType)` @since(5.1.0) | `Markup\|null` | Compatibility helper: the default `redirect` context initializes landing tracking; `qr_scan` returns `null`. Prefer `renderRedirectSeomaticTracking()` on landing pages |

## PHP example

```php
use lindemannrock\shortlinkmanager\elements\ShortLink;

// All enabled links
$links = ShortLink::find()->status('enabled')->all();

// Get link by slug
$link = ShortLink::find()->slug('summer-sale')->one();

// Top 10 most clicked
$topLinks = ShortLink::find()
    ->orderBy('shortlinkmanager.hits DESC')
    ->limit(10)
    ->all();
```
