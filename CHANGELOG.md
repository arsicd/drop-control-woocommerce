# Changelog

All notable changes to Drop Control for WooCommerce are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the plugin adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html). The partner HTTP and token contract is
pinned separately as Partner Contract v1; a plugin release does not change it.

## [Unreleased]

## [0.2.1] - 2026-12-01

### Fixed
- Guarding the plugin constants so a second copy beside an existing install no longer emits constant-redefinition warnings.

## [0.2.0] - 2026-12-01

### Added
- The Doctor flags a settlement queue that has stopped draining: it shows the last dispatch age and overdue count, instead of only checking that Action Scheduler is present.
- The Doctor shows the protection pull age and offers a **Refresh protection now** action.
- The Doctor states that a conversion is terminal: cancelling an order after its conversion is reported does not return the drop's counted stock.
- The Doctor flags a non-standard install directory or a leftover duplicate copy.
- A **Settings** link on the Plugins row.

### Changed
- Uninstalling no longer erases the shared settings and admission records while another copy of the plugin is still installed.
- Declares compatibility with WooCommerce up to 11.3.1.

## [0.1.0] - 2026-11-30

### Added
- Partner Contract v1 consumer: pairing with `partner:<slug>` tenants, protection pull, admission
  verification, and settlement reporting.
- Storefront gating with badges, an uncached protection endpoint, and a fail-closed client.
- Lobby hand-off with fragment scrubbing and a same-origin token endpoint.
- Cart line locking and checkout validation on both the classic checkout and the Store API,
  including block checkout.
- Single-use claim records with an atomic insert, order rebinding rules, and an Idempotent
  settlement outbox with retry backoff.
- WordPress privacy exporter and eraser for admission data.
- Persistence of admission records in a dedicated table, removed on uninstall along with the
  plugin's options and order-item metadata.
- A diagnostics screen that reports pairing, protection freshness, schema, and settlement state.
