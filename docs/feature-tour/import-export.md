# Import & export

Move short links in bulk using CSV. Export the sites you can edit, or import new codes from a spreadsheet or another system. Import skips codes that already exist. A four-step wizard walks you through upload, column mapping, preview, and import, with a history log of every past run.

## What you'll use it for

- Migrating a batch of links from another URL shortener or spreadsheet
- Preparing localized destinations for new codes offline
- Seeding a new Craft site with links that already exist in another environment
- Auditing your link library by exporting to CSV and reviewing in a spreadsheet

## Access

Navigate to **ShortLink Manager → Import/Export**. The page shows three sections based on your permissions:

- **Export** — download all short links as a CSV file (requires `shortLinkManager:exportLinks`)
- **Import** — upload a CSV file and map columns to short link fields (requires `shortLinkManager:importLinks`)
- **Import History** — log of past imports (requires `shortLinkManager:manageImportExport`)

![The Import/Export page in the ShortLink Manager Control Panel](../images/import-export-main.webp)

## Exporting short links

Click **Export CSV** to download your short links. The export covers every site that is enabled for the plugin *and* that you have edit access to (Craft's native "Edit site" permission) — on multi-site installs, links on sites you can't edit are left out. If no sites qualify, the page shows "No shortlinks to export." The CSV includes the following columns:

| Column | Description |
|--------|-------------|
| `code` | The short link's unique code/slug |
| `shortLinkType` | `manual` or `auto` (follows a Craft element, including links created by CSV) |
| `linkType` | `code` or `vanity` |
| `destinationUrl` | Destination URL. Blank for a manual link if its element has no public destination on that row’s site. |
| `elementId` | Linked Craft element ID, required for `auto` rows |
| `elementType` | Linked element class. Import accepts full element class names and aliases such as `entry`, `asset`, `category`, `product`, and `variant`; Commerce aliases are only useful when Craft Commerce is installed. Use `destinationUrl` for user profile or tag archive URLs. |
| `httpCode` | HTTP redirect status (e.g., `301`, `302`) |
| `enabled` | `1` when the link is enabled both globally and on this site, otherwise `0` |
| `siteId` | Numeric site ID |
| `siteHandle` | Site handle (e.g., `default`, `en`) |
| `folder` | Folder name (empty if unassigned) |
| `tags` | Comma-separated tag names (empty if none) |
| `trackAnalytics` | `1` or `0` |
| `passQueryParams` | `1`, `0`, or empty (inherits global setting) |
| `directRedirect` | `1`, `0`, or empty (inherits global setting) |
| `qrCodeEnabled` | `1` or `0` |
| `qrCodeSize` | QR code size in pixels |
| `qrCodeColor` | Foreground color (hex, e.g., `#000000`) |
| `qrCodeBgColor` | Background color (hex) |
| `qrCodeEyeColor` | Eye color override (hex, empty to use `qrCodeColor`) |
| `qrCodeFormat` | `png` or `svg` |
| `qrLogoId` | Asset ID for QR logo (empty if none) |
| `postDate` | Post date |
| `dateExpired` | Expiry date (empty if not set) |

If you disable a link globally, every exported row for that link shows `0`, even on sites where the local switch is on. If you disable it only on one site, the other sites keep their own settings. The CSV has one switch per row, so a copy preserves which sites are enabled but cannot tell you which switch turned a site off.

**Copying a manual link?** Import uses the URL on each row and ignores the linked element’s ID and type. Export uses the element’s current public URL on that site. If the translation is missing, unpublished, deleted or has no public URL, export leaves `destinationUrl` blank so the copy can’t send visitors to a stale address. The row keeps its `enabled` setting. A custom URL you entered independently stays as you entered it, even if it matches the old address.

Fill in a valid replacement for each affected site before uploading the file. For example, use `/events` for a retired event page. Preview skips rows with a missing URL. If you have an [older export](../resources/troubleshooting.md#why-is-destinationurl-blank-in-my-csv), check the addresses before importing.

**Copying an automatic link to another code?** Keep `elementId` and `elementType` in the mapping along with `shortLinkType`, the site and `enabled`. For example, an English entry and its German translation share the same ID and element type. Each row has its own destination URL. Give both rows the same unused code. Import skips existing codes.

After you add a site, wait for Craft to finish propagating the entry and check that it has a URL there. When ShortLink Manager picks up the new destination, it saves the entry’s ID and type with it. If a row still has [empty element columns](../resources/troubleshooting.md#why-does-preview-reject-an-automatic-link-that-redirects-correctly), check it before importing.

**Check the dates separately.** A scheduled or expired link with both switches on still exports `1`. Use `postDate` and `dateExpired` to check when it can redirect.

The export filename is generated automatically using the plugin's standard filename pattern (e.g., `shortlink-manager-export-2026-01-15-143000.csv`).

## Importing short links

Import uses a four-step wizard:

### Step 1: Upload

Select your CSV file and click **Upload**. The importer accepts:

- UTF-8 encoded CSV files
- Auto-detected delimiter (comma, semicolon, or tab) — or specify a delimiter manually
- Maximum 4,000 rows and 5 MB per file (base plugin defaults)

### Step 2: Map columns

After upload, a column mapping screen shows the first 5 rows of your CSV as a preview. For each column in your file, select the corresponding short link field from a dropdown.

The **`code`** field is required. All other fields are optional — unmapped columns are ignored. Use the sample rows to catch shifted or empty values before previewing the import.

![Mapping CSV columns to ShortLink Manager fields](../images/import-export-map.webp)

### Step 3: Preview

Review the import before committing:

- **Valid rows** — rows ready for final permission checks and saving
- **Duplicate rows** — existing codes and repeated rows for the same code and site (these are skipped)
- **Error rows** — rows with validation issues (missing required fields, invalid URLs, invalid QR format, etc.)

![Import preview showing valid short links, duplicates, and error row counts](../images/import-export-preview.webp)

### Step 4: Import

Confirm to import. ShortLink Manager groups rows by code. The first valid row creates the link. If that row fails, the rest of the group cannot be applied. Each additional site has its own permission check and save.

The completion notice and **Import History** count rows. A code saved on two sites counts as two imports. Duplicates and errors skipped in preview never enter these totals.

If a save is interrupted, other codes can still import. A confirmed save counts as imported even if later processing fails. A rejected or rolled-back row counts as failed. The warning lists rows that were never processed or whose save could not be confirmed. Neither group counts toward either total.

For example, if the first site saves, the second rolls back and the third is never attempted, you’ll see one imported and one failed. Note the code and site in the warning before leaving the page. History keeps the totals only. [Check the affected sites before retrying](../resources/troubleshooting.md#why-do-the-import-totals-differ-from-the-preview).

## Multi-site imports

**Include one row for every site where you want to publish a code.** Use the same `code` on each row and map `siteHandle` or `siteId`. Check the **Site** beside each destination in the preview before you import.

- A nonblank `siteHandle` takes precedence in either column order. If Craft can’t find that handle, the row shows an error even if the ID is valid.
- With a blank or unmapped handle, use the positive whole-number ID of an existing site. Surrounding spaces and leading zeros are fine. For example, `02` selects site 2, while `2x` and `1.9` are errors.
- If both values are blank or unmapped, the row targets Craft’s current site.

When moving a CSV between installations, check that the handles match. The same numeric ID can refer to different sites.

For example, to publish a promotion in English and German, replace the handles below with your own and map all four columns.

```csv
code,siteHandle,destinationUrl,enabled
spring,en,https://example.com/spring,1
spring,de,https://example.com/fruehling,1
```

On a site named `fr`, the new link stays disabled even if Craft copies a destination there. To prepare the French destination without publishing it, include a French row with `enabled` set to `0`. If you leave the entire `enabled` column unmapped, each successfully imported row defaults to enabled.

Check [site permissions](../developers/permissions.md#multisite-the-native-editsite-permission) before importing. A valid preview can still include a site you cannot edit. If an additional row fails, that site stays disabled and earlier successful rows remain in place. For an existing code, [review the site in the editor](../resources/troubleshooting.md#why-is-my-imported-short-link-disabled-on-another-site).

## Import validation rules

| Rule | Detail |
|------|--------|
| `code` required | Rows without a code are skipped as errors |
| Unique code | Codes that already exist in the database are skipped as duplicates |
| `destinationUrl` required for manual links | `shortLinkType: manual` rows without a destination URL are skipped as errors |
| URL format | Destination URL must start with `https://`, `http://`, or `/`. Dangerous schemes (e.g. `javascript:`, `data:`), including obfuscated variants, are always rejected. |
| QR format | `qrCodeFormat` must be `png`, `svg`, or empty |
| Element must exist | `shortLinkType: auto` rows require a valid `elementId` pointing to a Craft element with a URL |
| Site must be importable | The target site must be enabled for the plugin and editable by you (multi-site) — otherwise the row fails. This check runs at the final import step, so it isn't reflected in the Step 3 preview counts |
| `folder` | Creates the folder automatically if it doesn't exist |
| `tags` | Creates tags automatically if they don't exist; comma-separated in the CSV cell |
| `passQueryParams` / `directRedirect` | `1`/`true`/`yes` → `true`; `0`/`false` → `false`; empty → `null` (inherits global) |
| Hex colors | Auto-normalized to uppercase `#RRGGBB` format; invalid values are cleared |
| `qrCodeSize` | Missing or blank values use the effective `defaultQrSize`; explicit values are clamped to 100–1000 pixels |

## Import history

The **Import History** table shows the last 20 imports with:

- Date and time
- Username of the importer
- Original filename and file size
- Count of successfully imported rows
- Count of failed rows

Click **Clear History** (requires `shortLinkManager:clearImportHistory`) to remove all history records.

## Permissions

| Permission | Access |
|------------|--------|
| `shortLinkManager:manageImportExport` | Access the Import/Export section |
| `shortLinkManager:exportLinks` | Download CSV export |
| `shortLinkManager:importLinks` | Upload and run imports |
| `shortLinkManager:clearImportHistory` | Clear all import history records |

See [Permissions](../developers/permissions.md) for the full permission hierarchy.
