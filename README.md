# Drop Control for WooCommerce

Timed drops with a fair virtual queue and token-gated checkout for WooCommerce stores.

A drop protects selected products for a scheduled window. Shoppers arriving before or after the window see the product plainly, or as sold out, depending on the drop phase. A shopper admitted from the drop lobby receives a signed, single-use admission token; the product enters the cart with that token attached, the cart line cannot change its quantity, and checkout refuses any line without a valid token. Claims, conversions, and outcomes are reported back to Drop Control so the drop page and the merchant's control surface show the same state.

## Requirements

- WordPress 6.4 or later
- WooCommerce 8.6 or later
- PHP 8.1 or later with the `sodium` and `curl` extensions
- A Drop Control workspace with a paired partner tenant

The plugin supports High-Performance Order Storage (HPOS), the Cart and Checkout blocks, and the classic checkout. It does not require Action Scheduler to be installed separately, but uses it when WooCommerce provides it.

## Install

### From a release

Download the latest plugin archive:

```
https://github.com/arsicd/drop-control-woocommerce/releases/latest/download/drop-control-woocommerce.zip
```

Then, in WordPress:

1. Go to **Plugins → Add New → Upload Plugin** and choose the archive.
2. Activate **Drop Control for WooCommerce**.
3. Open **WooCommerce → Drop Control Settings** and pair the store (next section).

Once active, a **Settings** link also appears on the plugin's row under **Plugins**.

Upgrading is the same upload. WordPress always unpacks the archive into a directory named `drop-control-woocommerce`, so an install that lives in that canonical directory is replaced in place and the plugin's database schema upgrades on the next page load. An install in any other directory, such as one a versioned archive created, is not replaced: the upload adds a second copy beside it. With two copies present, WordPress loads whichever is first in the active-plugins list, so an old copy can keep serving and the new one never runs; the plugin's constants are guarded so the duplicate does not fatal, but the upgrade does not take effect until the old copy is deactivated.

Keep the stable `drop-control-woocommerce.zip` URL for wp-cli. Installing a versioned remote archive such as `drop-control-woocommerce-0.2.0.zip` with wp-cli creates a separate versioned plugin directory instead of upgrading in place. Install or upgrade from the unversioned archive:

```
wp plugin install https://github.com/arsicd/drop-control-woocommerce/releases/latest/download/drop-control-woocommerce.zip --force --activate
```

The Doctor's **Plugin installation** row flags a non-standard directory or a leftover copy. To move off a versioned directory: install the stable archive, deactivate the old copy, confirm the new copy is active and the Doctor shows **canonical**, then remove the old directory on disk over FTP or SSH. Do not use **Plugins → Delete** for a Drop Control copy: deleting one runs that copy's own uninstaller, so deleting an older copy erases the plugin's shared settings and admission records — its uninstaller runs even though a newer copy is still active.

### From source

Clone the repository into `wp-content/plugins/drop-control-woocommerce` and activate the plugin from the Plugins screen. The plugin carries its own autoloader, so no `composer install` is needed to run it; Composer is only required for the test suite.

## Pairing

Pairing needs two values from the workspace's pairing card in Drop Control:

- `DC_TENANT_ID` — the tenant id, `partner:<slug>`
- `DC_ROOT_SECRET` — the pairing root secret

Enter them in **WooCommerce → Drop Control Settings**. The secret is encrypted at rest with `sodium_crypto_secretbox`, keyed from the site's WordPress salt, and is never shown again once saved.

Alternatively, define constants in `wp-config.php`, where they take precedence over anything stored in the database:

```php
define('DC_TENANT_ID', 'partner:your-slug');
define('DC_ROOT_SECRET', 'dcs1_...');
define('DC_ADMIN_ORIGIN', 'https://admin.example.com');
define('DC_SHOPPER_ORIGIN', 'https://shop.example.com');
```

`DC_ADMIN_ORIGIN` and `DC_SHOPPER_ORIGIN` are optional and default to Drop Control production. Set them when the store talks to a different Drop Control environment.

The plugin only makes outbound HTTPS requests. Drop Control never calls the WordPress site: protection is pulled, admissions are verified locally against a published public key, and outcomes are pushed to the settlement endpoint.

## What the plugin does

- **Protection.** The storefront pulls the drop's protection map on every page view, from an uncached endpoint, and fails closed when it cannot read it. Products in a protected drop render a badge and a buy button that leads to the drop lobby instead of the cart.
- **Hand-off.** The lobby returns the shopper to the store with a signed token in the URL fragment. The plugin posts the token from the browser over an uncached, same-origin endpoint, and a script scrubs it from the address bar.
- **Cart.** An admitted line keeps its token in hidden order-item metadata and is locked against quantity changes. Removing the line is always allowed.
- **Checkout.** Checkout validates every protected line and refuses a missing, expired, or mismatched token. It also refuses two different lines carrying the same token.
- **Single-use claims.** A token can be claimed by exactly one order. The first order to claim it wins; a claim is released only when that order is cancelled or trashed before its outcome is reported.
- **Settlement.** Order state changes are queued and retried with backoff until Drop Control acknowledges them, so a transient outage never loses a conversion.
- **Cancellation.** A paid order is reported as `converted` once Drop Control acknowledges it, and that report is terminal. Cancelling or refunding the order afterwards does not return the drop's counted stock, and refunds are not reported. Cancel before the conversion is reported to release the claim; the Doctor states this rule.
- **Privacy.** The plugin registers a WordPress privacy exporter and eraser for its admission records, and erases or anonymizes admission data with the rest of the customer's order data.

## Diagnostics

**WooCommerce → Drop Control** reports pairing health, protection freshness, admissions table state, and the settlement queue. When a check fails, it states the exact remedy. It performs a live pairing check only when the merchant asks for one.

The protection row shows how long ago the store last pulled the drop's protection map; the **Refresh protection now** button forces a fresh pull, for example right after publishing a drop. Drop Control caches the protection response for up to a minute, so a just-published drop can take that long to appear regardless of the refresh.

The settlement row shows the age of the last dispatch and how many rows are overdue. If conversion and release reports have been due for several minutes while no dispatch has run, the row turns **degraded** and names the stalled queue: Action Scheduler is installed but its runner is not executing, which usually means WP-Cron or the host's cron runner is down. Claims otherwise sit in *Converting* with no error.

## Development

The plugin is self-contained PHP with no runtime dependencies. The test suite and the local WordPress stack run in Docker:

```
./scripts/test.sh     # contract conformance and simulator round-trips
./scripts/package.sh  # build dist/drop-control-woocommerce-<version>.zip
```

`scripts/test.sh` starts the Drop Control contract simulator from the published `@drop-control/partner` package when a local checkout of the partner SDK is not present. `scripts/package.sh` stages runtime files only, lints every PHP file, and writes both a versioned archive and a stable `drop-control-woocommerce.zip` alias; the build is byte-for-byte reproducible for a given `SOURCE_DATE_EPOCH`.

## Releases

Each release is cut from a `v<version>` tag and attaches:

- `drop-control-woocommerce-<version>.zip` — the immutable archive for that version
- `drop-control-woocommerce.zip` — the same build under a stable name, so a single link always serves the latest version
- `SHA256SUMS`

## License

MIT. Copyright (c) 2026 Drop Control. See `LICENSE`.
