# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The WordPress.org release changelog is kept in `readme.txt`; this file is the fuller developer
history.

## [Unreleased]

### Security

- Remote feeds are fetched with `wp_safe_remote_get()`, so a feed URL can no longer make the server
  request loopback or private-network addresses. Sites with a supplier feed on a private host can
  allow it through core's `http_request_host_is_external` filter.
- The stored auth header value is only sent to the host it was saved for. Changing the feed URL to
  another host requires entering the value again (or clearing it), and the column-listing request
  no longer attaches the stored value to an unsaved URL on a different host.
- A `wp wss fetch --source=` override on another host is fetched without the stored auth header,
  and a feed host that redirects the download to another host no longer passes the header along.
- An auth header value saved for an https feed URL is no longer sent over plain http, whether the
  URL is changed to http on the same host or the feed host redirects the download to http.
- Feed URLs are shown with query values and user info masked as `***` in log entries, run screens
  and CLI output, so a token carried in the URL is not copied into them.
- Remote feed downloads are capped at 50 MB (filter `wss_remote_feed_max_bytes`); a larger body
  fails the fetch instead of filling the disk or being cut off mid-row.

### Fixed

- Schema version 2 adds a `(run_id, updated_at)` index on `wss_rows`. The stall
  check, run on every progress poll of the run screen and before each scheduled
  fetch, read the latest update of a run by visiting every row of it (up to
  50,000); it now reads one index entry.
- Cancelling a preview and starting its apply can no longer both succeed. The run
  leaves `previewed` through one conditional update, so an apply that loses to a
  cancel writes nothing, and a cancel that loses to an apply says so instead of
  reporting the run as cancelled.
- A row whose error text is not valid UTF-8 (an exception from WooCommerce or
  another plugin) is now recorded as failed. The database used to refuse that
  update, the row kept its status, and the diff or apply batch picked it up again
  forever so the run never finished.
- The run offered for rollback is the one whose apply finished last, not the one
  with the highest ID. Applying an older preview after a newer run used to leave
  the newer run as the rollback target, so rolling both back restored the newer
  run's values instead of the ones from before either.
- `wp wss fetch` and the queued fetch action for the same run can no longer both
  stage the feed: the run moves out of `pending` with one conditional update, and
  only the worker that made it stages rows. Before, a race listed every SKU twice.
- A feed that maps only the sale price (or only the regular price) can no longer
  leave a product with a sale price at or above its regular price: the diff checks
  the row against the price the product keeps and fails it with
  `invalid_sale_price`.
- The single-run lock is taken with an atomic `INSERT IGNORE` and read from the
  table instead of `add_option()` and `get_option()`, which could hand the lock to
  two runs at once when a long-lived queue runner had cached it as free.
- Deactivating the plugin removes the recurring scheduled fetch, which otherwise kept running with
  no callback and failing on every interval; activating it again restores the schedule from the
  saved settings.
- Deleting the plugin on a multisite network removes its tables, settings, lock meta, uploaded
  feeds and scheduled actions from every site, not only the site it is deleted from.
- Scientific notation from spreadsheet exports (`1.5E+2`) is expanded before staging instead of
  being saved as a wrong price, and a fractional stock quantity the store cannot hold is rejected
  rather than truncated.
- Rollback undoes only what the sync wrote: stock moves back by the sync's own change, keeping
  orders taken since, and a price edited after the apply is kept and reported.
- Applying a run keeps stock sold between the preview and the apply, and a variation whose stock
  is managed by its parent is skipped (`stock_managed_by_parent`) instead of being written.
- A run whose fetch or diff action died is recovered (resumed, or marked failed when the fetch
  cannot continue) instead of blocking every later scheduled sync.
- Feed cells that are not valid UTF-8 no longer drop their whole staging chunk from the preview,
  and a SKU that is not valid UTF-8 or is longer than 100 characters fails as `invalid_sku`
  instead of being cut and matched to the wrong product.
- SKUs that differ only in letter case (`ABC-1` and `abc-1`) are now reported as `duplicate_sku`
  after the first row, the same as an exact repeat. WooCommerce matches both to the same product,
  so before, both rows were staged and the later one silently overwrote the first when applied.
- CSV rows whose cells are all empty (the `,,,` rows spreadsheet exports pad a sheet with) are
  skipped like blank lines instead of being reported as failed `missing_sku` rows on every run.
- Reading a CSV feed no longer logs a PHP 8.4 deprecation notice for every row: `fgetcsv()` is
  now given its escape character explicitly (the same backslash as before, so parsing is unchanged).

## [1.0.0] - 2026-07-23

Initial release. Synchronizes WooCommerce stock quantities and prices from a supplier feed by SKU,
with a dry-run diff, batched apply, and rollback.

### Added

- Feed sources: CSV file upload or a remote CSV/JSON URL, with one optional custom auth header. Feed
  files are stored in a protected uploads subdirectory.
- Column mapping keyed by SKU for stock quantity, regular price, and sale price, with server-side
  validation (missing/duplicate SKU, non-numeric values, sale price not below regular).
- Streaming CSV parser (`fgetcsv`) and a JSON decoder with a size cap, both enforcing a row cap.
- Dry-run diff that resolves each row to `planned`, `no_change`, `unknown_sku`, `locked`, or
  `stock_not_managed`, previewing product, field, current value, new value, and action before
  anything is written.
- Batched apply through Action Scheduler with per-row failure isolation, so one bad row never aborts
  the batch; each row records a status, reason, and message.
- Snapshots of prior stock and price values taken once per run and per product, and rollback of the
  most recent applied run from those snapshots.
- Single-run mutex so only one sync fetches, applies, or rolls back at a time, with resume from the
  database cursor and a stale-lock release path.
- Per-product and per-variation "Lock from stock sync" flag that a sync never changes.
- Scheduled recurring fetch (hourly, twice daily, daily) that stops at the preview, with an opt-in
  auto-apply.
- Run history and per-run diff screens (paginated, filterable by row status) backed by custom
  `wss_runs`, `wss_rows`, and `wss_snapshots` tables created through versioned `dbDelta` migrations.
- WP-CLI commands `wp wss fetch`, `dry-run`, `apply`, `rollback`, and `runs`.
- Structured logging through the WooCommerce logger under the `woo-stock-sync` source.
- Full translation coverage of admin strings against the `woo-stock-sync` text domain, and a clean
  uninstall that removes the plugin's tables, options, lock meta, and scheduled actions.

[Unreleased]: https://github.com/thealirazadev/woo-stock-sync/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/thealirazadev/woo-stock-sync/releases/tag/v1.0.0
