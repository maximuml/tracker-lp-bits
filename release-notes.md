# Release Notes

## Release process & migration policy

- **Cadence:** releases are tagged `v*` (e.g. `v2.0.1`). A tag is cut when a
  wave of work is merged and green on `php8`; there is no fixed calendar —
  each tag must leave `php8` in a deployable state.
- **Previous-release fixture:** CI job `migrations` upgrades a database
  snapshot of the previous tag to HEAD. After tagging a release `vX.Y.Z`,
  regenerate the fixture from a database fully migrated **at that tag**:

  ```bash
  mysqldump -u nexusphp --single-transaction --no-tablespaces \
    --set-gtid-purged=OFF --skip-comments nexusphp \
    > database/schema/vX.Y.Z.mysql.sql
  ```

  then update `PREVIOUS_RELEASE` in `.github/workflows/ci.yml` (`migrations`
  job env). The job fails fast if the snapshot file is missing, so a stale
  pointer can never silently pass.
- **Expand/contract rules:** never edit a migration that shipped in a tag —
  shipped migrations are immutable. Add columns/tables in a new migration
  (expand), migrate data, and drop old structures in a later release
  (contract) once all supported upgrade paths have passed it. Data-writing
  migrations must be idempotent and must make columns nullable *before*
  writing `NULL` into them.
- **Upgrade command:** `php artisan app:upgrade` (used by `demo.yml`)
  merges new `.env` keys, runs the conditional legacy fixups, then
  `migrate` against the existing database — the CI `migrations` job
  mirrors exactly this path. It replaces `nexus:update` (removed with
  the legacy `app/Support/Install` self-updater).

## Backup & restore

- **What is backed up:** `php artisan backup:all --method=tar` produces
  `storage/app/backups/<base>.<ts>.tar.gz` containing a `mysqldump
  --single-transaction` of the database and a `tar.gz` of the web root —
  which includes the data directories `torrents/`, `attachments/` and
  `bitbucket/` (they live outside `public/`, so they are part of the code
  tree). Volatile paths (logs, framework caches, `storage/app/backups`
  itself) are excluded; `.env` **is** included — treat archives as secrets.
- **Scheduled backups:** `backup:cronjob` (every 5 min, gated by the
  `backup.*` site settings: enabled, hourly/daily frequency, retention
  count) calls the same `backupAll` path and can transfer the bundle to
  remote storage; `BACKUP_GPG_RECIPIENT` enables GPG encryption.
- **Restore (operator path):**

  ```bash
  tar -xzf <base>.<ts>.tar.gz -C /tmp/restore
  mysql -u nexusphp -p <db> < /tmp/restore/<base>.database.<ts>.sql
  tar -xzf /tmp/restore/<base>.web.<ts>.tar.gz -C <parent-of-webroot> \
    <base>/torrents <base>/attachments <base>/bitbucket
  ```

  For a code+data restore, extract the web tar fully instead of the three
  directories.
- **Verification:** `php artisan backup:restore-drill --latest` restores the
  newest dump into a scratch database and checks table count; add
  `--compare` to also compare per-table row counts against the source
  (point-in-time check — run it on a quiet window, since live counters
  drift). The push-only CI job `backup-restore`
  (`scripts/ci/verify-backup-restore.sh`) exercises the full cycle
  end-to-end: backup → drill → destroy DB+files → restore → CHECKSUM TABLE
  and sha256 manifest parity → HTTP smoke.
- **RPO/RTO:** RPO is bounded by the configured backup frequency
  (hourly/daily). RTO is dump restore time + file extraction; the CI job
  reports wall-clock timings per phase.

## Deployments

- **Graceful deploy:** `scripts/deploy.sh` — drains the queue/scheduler
  (SIGTERM; Horizon finishes in-flight jobs within `stop_grace_period`),
  resyncs the public-assets volume, recreates `php`, runs `migrate
  --force`, recreates `openresty`, then gates on `/health/ready` before
  bringing workers back. `--skip-build` reuses the current image.
- **Signals:** `php`/`openresty` stop via `SIGQUIT` (graceful for php-fpm
  and nginx); `queue`/`scheduler` via `SIGTERM` — the `php:fpm` base image
  default (`SIGQUIT`) is *not* trapped by artisan/Horizon and would end in
  SIGKILL after the grace window.
- **Grace windows:** queue 125s (covers all supervisors except
  `maintenance`, whose 600s jobs are requeued via `retry_after`),
  scheduler 70s, php 60s, openresty 30s.
- **Rollback:** `docker tag <prev-digest> nexusphp_php:prod && scripts/
  deploy.sh --skip-build`; the script prints the previous image id at
  build time.
- **Caveat:** single `php` upstream → a brief 502 window during its
  recreate is expected; zero-downtime needs a second backend (blue-green).
- **Queue liveness:** `php artisan queue:probe --wait` dispatches a probe
  job and waits for its marker — proves workers actually run jobs, not
  just that Horizon is up.

## Supply chain (W8-05)

- **Signed images:** every merge to `php8` that passes the three prod
  gates (compose smoke, backup/restore, graceful deploy) publishes
  `ghcr.io/<owner>/<repo>/php` and `.../openresty` tagged `sha-<short>`
  and `latest`, cosign-signed keyless (GitHub OIDC → Fulcio) with SLSA
  build-provenance attestations on the digests.
- **Verified deploy:** `scripts/deploy.sh --image ghcr.io/.../php@sha256:…`
  verifies the signature (`scripts/verify-image.sh`), then pulls by the
  *verified digest* — a tag can be re-pointed after signing, a digest
  cannot. Requires `cosign` on PATH; `--skip-verify` exists for local
  testing only. `docker login ghcr.io` is needed while the packages are
  private.
- **Pin ratchet:** `scripts/ci/check-supply-chain-pins.sh` blocks PRs that
  add unpinned `uses:` actions, undigested `FROM`/`image:` references,
  unversioned tool packages (`wget`, `curl`, `git`, …) in Dockerfiles, or
  remote downloads in entrypoints. Existing pins use `~=` (survives apk
  patch bumps) or `@sha256:` digests.
- **No secrets in images:** `.env`, `bootstrap/cache/*`, `storage/*` and
  the upload/backup dirs are dockerignored — a published image can never
  carry the builder's secrets, dev caches or local backups. At runtime
  `./.env` is bind-mounted read-only into `php`/`queue`/`scheduler`
  (required — `deploy.sh` fails fast without it), and the entrypoint
  deletes any inherited `bootstrap/cache/config.php` before validating,
  because a cached config makes Laravel skip `.env` entirely.

## Highlights

**v2.3.0 — 2026-11-29.** Covers `v2.2.2..v2.3.0` — 422 pull
requests (#1029–#1514) and ~1550 commits.

This release completes the legacy-UI modernization wave: every page now
renders on the shared `x-page` shell, the legacy chrome variant and the
vendored layui/DataTables assets are gone, and the interactive widgets
(shoutbox, comments, poll, bookmarks, bbcode editor, expanders) are
Livewire components. It also ships major security hardening, removes the
exam/medal/watermark feature set, and retires Laravel Octane — PHP-FPM is
the only web runtime (ADR 0033).

## New Features

- **Modern chrome everywhere (Phases 8–10)**
  - All page batches (A–D, forum, auth, staff/admin, remaining legacy
    shells) moved to the shared `x-page` shell with tabs, section cards
    and `x-std-message`/`x-notice` shells.
  - Legacy chrome variant removed together with the vendored layui and
    DataTables assets; CSS cascade unified, Classic/dark themes are
    design-token driven.
  - Slim HUD header: one bar, stats in the avatar card, pill navigation,
    single-row scrollable tabs.
  - a11y pass: localized chrome strings, semantic notification bell,
    native `<dialog>` confirms, labelled form fields across bonus shop,
    upload and usercp.

- **Livewire widget conversion** (ADR 0034 — Livewire is the mechanism
  for DOM-updating widgets embedded in server-rendered pages)
  - Shoutbox, torrent/offer comments, poll voting, row bookmark toggle,
    bbcode editor (shared `livewire:bbcode-editor` with `wire:model`
    binding), thanks/magic-award rows, file/peer list expanders,
    description/search-panel/news collapses, upload setlist lookup.

- **Torrents listing redesign**
  - Poster-grid listing view with persisted per-user preference.
  - Applied-filter chips with remove links and reset-all, redesigned
    search panel, result count with current sort, friendlier empty state,
    unified catalog table frame with sort indicators and shared pager.

- **Page redesigns**
  - Index: Latest Torrents as a cover strip/grid, Slim HUD stats.
  - Offers: modern list/detail/forms — cards, chips, score bar,
    collapsible rules, Livewire voting.
  - Messages: inbox navigation and filters redesign, inline quick reply,
    compose card with labelled fields and send bar.
  - Upload: section cards, field hints, collapsed smilies, Livewire
    setlist lookup + description editor.
  - Usercp: personal/forum/security/tracker settings as section cards
    with sticky save bars; 2FA and passkeys restructured.
  - Bonus shop: grouped cards with balance summary and progress-to-price.
  - `/web/myhr`: status cards, rule summary and seeding progress.

- **Catalog artwork**
  - SVG country flags, crisp pixel-art class badges on HiDPI, new sprite
    icons for the reworked music-tracker category set (Pro Shot /
    Audience Shot etc.).

## Removed features

- **Exam/assignment system removed** — `drop_exam_tables` migration drops
  the exam tables. Export exam data before upgrading if it matters.
- **Medals removed** — `drop_medals_tables` migration drops the medal
  tables.
- **Watermark feature** and the **Chevereto/Lsky image-hosting drivers**
  removed from attachments.
- **Retired rank tiers** removed entirely (enum, selects, chips, stats).
- **reCAPTCHA / Cloudflare Turnstile integrations removed** — the
  built-in image captcha is the remaining driver; the `RECAPTCHA_*` and
  `TURNSTILE_*` env keys are gone from `.env.example`.
- **Crowdin integration** env keys removed.
- Legacy chrome variant, vendored layui/DataTables, dead public
  `GET /page` endpoint, the Misc settings section.

## Security hardening

- DOM-based HTML sanitizer + signature/BBCode/CSP hardening (phase 2);
  stage-3 PM render default and downhash flag hardening.
- GET mutations closed — state changes are POST-only; the last live POST
  dispatchers (usercp security, offer votes, log modes) retired.
- Audit fixes: friends IDOR, challenge oracle, FAQ XSS, image bombs,
  bonus race conditions (TOCTOU locks), passkey cache-key hashing
  (passkeys no longer appear in cache key names or logs).
- Privacy: peer IP leak closed, anonymous/strong-privacy API disclosure
  fixed, RSS cache isolation per user.
- SSRF: cover-thumbnail fetch pins the validated IP (DNS-rebinding).
- `returnto` filtering in href/redirect sinks; `SafeReturnUrl` in
  comment/torrent-edit redirects; `/ajax` no longer leaks internal
  errors.
- Monotonic announce counters + forum post authorization hardening.
- **`SESSION_ENCRYPT=true` by default** — session payloads are encrypted
  at rest. All existing sessions are invalidated on upgrade: every user
  is logged out once.
- Filament resource `canAccess` gates, class-ladder delete gates.

## Performance

- Count/list query deduplication on offers, viewforum and mailbox
  listings; `UserDisplay` row preloading batched on Filament lists and
  per-row loops.
- userdetails torrent sections lazy-fetched instead of 5 eager Livewire
  snapshots; per-row Livewire bookmark icons replaced with fetch toggle.
- Magic/thanks aggregates cached per torrent.
- Successful announce/scrape responses now log at debug level (hot-path
  log volume reduction).

## Platform & operations

- **Octane/RoadRunner removed (ADR 0033)** — PHP-FPM is the only web
  runtime. Custom Octane deployments must migrate to the Compose stack.
- `LOG_FILE` defaults to `php://stdout`; `TIMEZONE` env value renamed
  (`Asia/Shanghai`); `ALLOW_LEGACY_COOKIE_FALLBACK` retired.
- Local JS/CSS appends are cache-versioned with `?v=filemtime`.
- Shim-hit metrics: `/ajax` shim hits counted per action and legacy-URI
  shim hits per route+status — telemetry for the eventual retirement of
  the compatibility layer.
- Responsive hardening: fixed-width shells capped, code blocks scroll.
- 20 new migrations since v2.2.2 (plus the removal of the
  deleted medal/exam create-migrations).

## Architecture (internal)

- ~230 refactoring commits: controllers/services/repositories/views/DI
  decomposition, `BonusService` split into focused exchange services,
  `ForumPostingService` extracted, typed view models completed for forum,
  usercp, torrent list/search and bonus pages (ADR 0021–0028).
- Legacy-lang cleanup: 18 `refactor(lang)` commits — dead keys removed,
  staff/unconfirmed pages localized.
- Architecture ratchets at zero for raw output, `@php` blocks, inline
  handlers, superglobals, `<table>` layout tags and trusted-HTML surface
  in views.

## Fixes

219 `fix` commits since v2.2.2. Notable themes: bbcode `[list=1]`
parsing, attachment path/callback handling, pluralization, passkey cache
invalidation, invitee pending counts, bonus atomicity, category rework
follow-ups, Docker/CI deflaking, dependency CVE bumps (symfony,
league/csv).

## Upgrade Notes

**Before upgrading: take a full backup** (`php artisan backup:all`).
The exam and medal tables are dropped by migration — export them first
if the data matters.

1. Run `php artisan app:upgrade` (or `php artisan migrate --force`) —
   20 new migrations apply, including the exam/medal table drops.
2. **Sessions:** `SESSION_ENCRYPT=true` is the new default — all users
   are logged out once on upgrade. This is expected, not a bug.
3. **`.env` housekeeping:** remove `RECAPTCHA_*`, `TURNSTILE_*`,
   `CROWDIN_*` and `ALLOW_LEGACY_COOKIE_FALLBACK` (dead keys); note
   `LOG_FILE` now defaults to `php://stdout` and `TIMEZONE` uses the
   `Asia/Shanghai` form. `app:upgrade` merges new keys automatically.
4. **Octane deployments:** if you run a custom RoadRunner/Octane setup,
   migrate to the FPM Compose stack — the Octane packages and config are
   removed.
5. **Captcha:** third-party captcha drivers are removed; verify the
   image captcha renders on signup/login after upgrade.
6. **Categories:** the category set was reworked for the music-tracker
   lineup — review category assignments on existing torrents/offers if
   you customized categories.
7. **Chrome:** the legacy chrome variant is removed — every page renders
   on the modern shell. If you maintained custom stylesheet overrides
   against the legacy markup, re-check them against the `x-page` shell.

### Pending security deprecation — legacy `md5` password hashes

Per ADR 0015 the md5 verification branch is scheduled for removal with
the amended deadline **2027-04-17** (the original 2026-10-17 deadline
passed without the production measurement; the maintainer extended it
by six months — see the ADR 0015 amendment in `AGENTS.md`). The
measurement step is independent of the deadline and should happen early:

1. Run `php artisan users:legacy-hash-report` on production and record
   the md5 count here: **TODO (operator)**.
2. If md5 users are ≤1% of total or all inactive 6+ months, run
   `php artisan users:force-reset-legacy --apply`, then remove the md5
   branch in the following release — a near-zero count allows retiring
   the branch well ahead of the deadline.
3. If the share is larger, the deadline may only move again through a
   recorded ADR amendment backed by fresh measurements.

### Post-release checklist for the maintainer

- [x] Regenerate the previous-release fixture **at the v2.3.0 tag** per
  the release process above and update `PREVIOUS_RELEASE` in
  `.github/workflows/ci.yml` — done in commit `b55b86adb`: the snapshot
  carries exactly the tag's 243 migrations (verified row-by-row against
  `git ls-tree v2.3.0`), and the `Migration upgrade (previous release →
  HEAD)` CI job is green on the real v2.3.0 → HEAD path again after
  three skipped cycles.
- [ ] Run `php artisan users:legacy-hash-report` on production and
  record the md5 count in the deprecation section above.

## Full Changelog

422 pull requests (#1029–#1514) — too long to enumerate here. Generate
the per-PR list with:

```bash
git log --merges --format='%s' v2.2.2..HEAD | grep 'Merge pull request'
```

The thematic digest above covers all user-facing and operator-facing
changes.
