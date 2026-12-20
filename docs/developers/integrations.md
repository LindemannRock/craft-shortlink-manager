# Integrations

Check short links in a Craft Link field, preserve old URLs with Redirect Manager or track visits with SEOmatic.

## ShortLinkType::validateValues() @since(5.31.0)

If your integration processes several [native Link fields](../feature-tour/integrations.md), pass their serialized ShortLink values to `ShortLinkType::validateValues(array $values): bool`. Use one site context per call. For example, given a Craft Link field named `$field` that allows ShortLink selections, you can check two references together.

```php
$provider = $field->getLinkTypes()['shortLink'];
$values = ['{shortLink:42@1:url}', '{shortLink:73:url}'];
$valid = $provider->validateValues($values);
```

Pass the `value` strings from serialized links. An empty array passes. A non-string, malformed reference, deleted target or missing local version makes the check fail. For an individual error message, call `$provider->validateValue($value, $error)` with a string. Craft continues to use that method for ordinary field validation.

The stored `@1` in the example doesn’t select site 1. In the control panel, a posted `siteId` takes precedence over the `site` query handle, then Craft’s current site applies. Frontend and console calls use the current site. A link may render through a fallback site and still fail validation.

Disabled, scheduled and expired links can pass because this check confirms existence. Keep your permission, source and publication checks separate. The provider groups equivalent IDs, including zero-padded forms, and reads up to 250 distinct IDs per query. Values beyond the signed 32-bit ID range use scalar validation in input order, so database range errors can still propagate.

## Redirect Manager

**Integrates with:** `lindemannrock/redirect-manager`

When this integration is enabled, ShortLink Manager automatically creates redirects in Redirect Manager when short links change. This preserves link equity and keeps existing bookmarks and QR code scans working after a short link is updated or removed.

### Setup

```php
// config/shortlink-manager.php
return [
    '*' => [
        'enabledIntegrations' => ['redirect-manager'],
        'redirectManagerEvents' => ['slug-change'],
    ],
];
```

Or manage from the CP: **ShortLink Manager → Settings → Integrations**.

### Trigger events

| Event | When a redirect is created |
|-------|---------------------------|
| `slug-change` | When a short link's code/slug is changed |

### Fallback lookup

When a short link code cannot be resolved (the link was deleted or disabled), the redirect controller queries Redirect Manager for a matching 301/302 rule before falling back to `notFoundRedirectUrl`. This means you can retire a short link and replace it with a Redirect Manager rule without breaking existing URLs.

### Requirements

- `lindemannrock/redirect-manager` must be installed and enabled
- The integration silently deactivates if Redirect Manager is not present

---

## SEOmatic

**Integrates with:** `nystudio107/seomatic`

When this integration is enabled, ShortLink Manager emits client-side tracking events on QR-attributed landing-page arrival and when automatic onward navigation begins. This is compatible with Google Tag Manager (GTM) and Google Analytics (GA) tag setups.

The events fire from the redirect template — which renders briefly before the browser follows the final redirect. The global Direct Redirect switch must be off, or the link must opt out with `directRedirect = false`, so that this template renders.

### Setup

```php
// config/shortlink-manager.php
return [
    '*' => [
        'enabledIntegrations' => ['seomatic'],
        'seomaticTrackingEvents' => ['redirect', 'qr_scan'],
        'seomaticEventPrefix' => 'short_links',
    ],
];
```

### Event configuration

| Setting | Type | Default | Description |
|---------|------|---------|-------------|
| `seomaticTrackingEvents` | `array` | `['redirect', 'qr_scan']` | Independent event switches: `redirect` before automatic onward navigation, `qr_scan` on rendered `src=qr` arrival |
| `seomaticEventPrefix` | `string` | `'short_links'` | Prefix added to event names in GTM/GA (lowercase, numbers, underscores only) |

### Event names in GTM/GA

With the default prefix `short_links`:

| Event type | GTM/GA event name |
|------------|------------------|
| `redirect` | `short_links_redirect` |
| `qr_scan` | `short_links_qr_scan` |

Saved and explicit config prefixes are preserved, including the legacy `shortlink_manager`. The new default only applies when no saved or configured value takes precedence.

### In redirect templates

Render the tracking HTML in your redirect template:

```twig
{# templates/shortlink-manager/redirect.twig #}
{% extends '_layout' %}

{% block content %}
    {{ shortLink.renderRedirectSeomaticTracking() }}
    {{ shortLink.renderRedirectScript() }}
{% endblock %}
```

Render the tracking helper before `renderRedirectScript()`. It reads `src` from the browser URL, preserving visitor attribution even when the HTML is cached. A `src=qr` arrival emits `qr_scan` immediately if selected. After its existing 100 ms delay, the navigation helper emits the selected `redirect` event. If a selected redirect or QR-arrival event was queued, it then waits two seconds before forwarding to `goUrl`, giving asynchronous tracking scripts time to load and send. With no applicable event queued, it forwards after the original 100 ms. An allowed debug pause emits no redirect and schedules no navigation; the QR arrival can still be recorded. The grace period does not guarantee GA4 delivery.

Neither QR image requests nor QR display pages emit browser tracking events. Existing `renderQrSeomaticTracking()` and `renderSeomaticTracking('qr_scan')` calls remain callable and return `null`. Missing/disabled SEOmatic or disabled analytics suppresses the landing helper without blocking navigation. No extra page-view event is emitted; use the page view from your normal analytics setup.

> [!IMPORTANT]
> Use `shortLink.renderRedirectScript()` for the redirect — it forwards through `goUrl`, the server-side tracking hop that records analytics before issuing the final redirect. Don't redirect directly to `shortLink.destinationUrl` / `shortLink.url`, which bypasses tracking. (For debugging on staging, `renderRedirectScript(true)` lets `?debug=1` work outside `devMode` — see [Custom templates](custom-templates.md).)

### Direct redirect warning

> [!IMPORTANT]
> SEOmatic tracking events cannot fire when global `directRedirect` is enabled and the link has not opted out. The redirect template is never rendered when Direct Redirect is active, so no client-side JavaScript can run before the browser navigates away.

If you rely on SEOmatic/GTM tracking:
- Keep `directRedirect = false` globally
- Or enable Direct Redirect globally and set the per-link `directRedirect` override to `false` for links that still need tracking

Direct HTTP mode emits neither browser event, including for `src=qr`. Its existing hit count and enabled internal analytics still run when the request reaches Craft. See [Direct Redirect](../feature-tour/direct-redirect.md) for more details.

### Requirements

- `nystudio107/seomatic` must be installed and enabled
- The integration silently deactivates if SEOmatic is not present

---

## Enabling multiple integrations

Both integrations can be active simultaneously:

```php
return [
    '*' => [
        'enabledIntegrations' => ['redirect-manager', 'seomatic'],
    ],
];
```
