# Release Notes

## Release process & migration policy

- **Cadence:** releases are tagged `v*` (e.g. `v2.0.1`). A tag is cut when a
  wave of work is merged and green on `php8`; there is no fixed calendar —
  each tag must leave `php8` in a deployable state.
- **GitHub Release entry:** pushing the tag is not enough — the Releases
  page is fed by a separate object. After tagging, create it with the
  thematic digest as the body:

  ```bash
  gh api repos/maximuml/tracker-lp-bits/releases -X POST \
    -f tag_name=vX.Y.Z -f name=vX.Y.Z -f target_commitish=php8 \
    -F body=@release-body.md
  ```

  Body format follows the past releases: `## What's Changed (N PRs since
  vPrev)`, the highlights paragraph, a bold pointer to the Upgrade Notes,
  thematic sections, and the compare link as `**Full Changelog**`.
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

**v2.5.0 — 2026-12-24.** Covers `v2.4.0..v2.5.0` — 36 pull
requests (#1634–#1673) and ~150 commits.

This release is a correctness and security hardening wave. Four audit
rounds — application logic, UI/UX, a deep security pass and a final
access-control sweep — close over sixty confirmed findings, and every
fix was verified end-to-end in a browser harness before tagging. There
are no headline features; the user-visible shape of the tracker is
unchanged except where a fix corrects wrong behavior. Operators should
read the access-control section carefully — several findings were
live information-disclosure bugs.

## Access control (audit round 5)

- **Hidden forums were readable.** Quoting/replying composed through a
  path that skipped the `minclassread` check, and the topics API
  (`GET /api/v1/topics`, `/topics/{id}`) returned titles and first posts
  of hidden forums. All compose paths now share one visibility gate;
  the API filters by the caller's class.
- **`privacy = strong` never matched.** After the column conversion to
  tinyint the comparisons against the string `'strong'` never fired —
  peer lists and report-linked pages showed the names of users who had
  chosen maximum privacy. Comparison centralized in
  `UserPrivacy::isStrong()`.
- **Anonymous comments revealed their author in the web UI** — full
  username, class, PM/report links (the API already masked correctly).
  A follow-up select-list gap found by the post-merge E2E harness meant
  the first fix never engaged; both layers are now pinned by tests.
- **Bonus history permission checked the wrong subject** — anyone could
  read staff histories while staff got 403 on regular users'. The
  viewer's permission is now evaluated.
- **The `approval_status` search filter was open to every class** —
  unreviewed torrents were listable by anybody. The filter is limited
  to approvers (or configurations where pending torrents are visible
  anyway); everyone else is forced to approved results.
- **Other users' friend and block lists were visible.** Block lists are
  owner-only; friend lists follow the target's privacy setting.
- **Torrent ajax endpoints missed the view policy** — files/peers/
  snatches/comments of banned or unreviewed torrents were reachable
  directly. `TorrentPolicy::view` now mirrors the download policy and
  is enforced on all of them.

## Security hardening

- **Password-change lockout (N01).** Users flagged
  `must_change_password` could not reach the password-change form
  itself — the middleware exempted `usercp*` but the form posts
  elsewhere — effectively locking accounts out (the argon2id migration
  flag made this hit real users). The exemption now covers the security
  section and logout precisely.
- **SMTP passwords leaked into the staff log** when testing mail
  settings. The credential is redacted; operators should rotate the
  SMTP password if the log was ever exposed.
- **Captcha bypass oracle:** `imagehash` was the unsalted xxh128 of the
  6-character answer — the answer was recoverable from the identifier
  itself. Captcha identifiers are now random.
- **Search highlight DoS** — double-wrapping in the highlight pipeline
  amplified response sizes superlinearly.
- **Password reset now revokes sessions and tokens** that were issued
  before the reset.
- Deep-audit round: partition-sync upsert deltas no longer bypass the
  mirror, the logger redacts credentials in compound keys, scan
  pagination is deterministic.
- ADR 0046 records the deliberate decision on the challenge endpoint
  (`/api/challenge` discloses `users.secret` by design — the real fix
  is the argon2id migration, not the endpoint).

## Correctness & data integrity

- **Forum writes are transactional** — topic/post creation, counters
  and pagination invariants no longer drift apart; API topic creation
  goes through the same service as the web form.
- **Cache invalidation unified** across all write channels, backed by
  `cache-keys.json` — a scanner-generated registry of every cache
  write/clear call site with a ratchet that fails CI on drift
  (ADR 0038).
- **Bonus accounting conserves value** — distribution rounding,
  atomic state transitions, ledger-backed adjustments, sub-tenth price
  rejection.
- **Validation length limits aligned** with actual column capacities —
  forms no longer accept input the database would truncate.
- **Mailbox data-loss fixes** — bulk deletion removes exactly the
  selected messages; folder rename/delete no longer strands or silently
  drops mail.
- Notification feed uses k-way merge cursors (property-tested,
  ADR 0035); hit-and-run pagination, attendance window edge, monotone
  `last_access`, encoding double-escapes in comments/polls.
- Invite quota debits happen in the correct order; username-change
  cards lock the row; vote bonus accrues inside the vote transaction;
  keyset pagination on message recipients; `mysqldump` option escaping.
- **Offer skip threshold semantics unified (N42):** a threshold of 0
  means "no threshold — direct upload open to all" in the gates, the
  rules display and the setting hint alike. Previously the upload gates
  and the offers list disagreed about the meaning of zero.

## UX

- **Validation errors reach the user** — confirm/abort pages no longer
  swallow form errors, and input survives a failed submission.
- Uploading over an already-filled offer asks for confirmation first.
- Toasts are `aria-live` and pause auto-hiding while hovered.
- Bulk-action forms no longer live inside table bodies (browsers tore
  them out, breaking mass operations); avatars stopped
  double-escaping; pagers no longer 500 on out-of-range pages.
- Empty states on bonus log/autocomplete, label/id pairs, Livewire
  loading and `wire:offline` indicators.

## Supply chain

- **eloquent-power-joins 4.3.6 → 4.4.1** — SQL injection through
  operator/aggregation/sort arguments (GHSA-x2qr-f49m-x39g).
- league/commonmark 2.11.1 (GHSA-3jp3-hwvj-8g9p), phpseclib 3.0.60
  (13 advisories), guzzlehttp/guzzle 8.8.1 (proxy header advisory).
- openspout advisory consciously ignored: fixed only in 5.x while
  Filament requires ^4.23 — no compatible fix exists; the vulnerable
  path is reading crafted spreadsheets, which this tracker never does
  (exports only).

## Architecture & testing

- ADR 0036/0037 — single decimal path for bonus arithmetic and
  centralized forum-counter invalidation, both ratcheted.
- ADR 0043/0044/0045 — no Alpine on legacy-chrome pages, escaping only
  in the output layer, no forms as direct table children.
- **Post-merge E2E harness** — the full wave was re-verified in a
  browser against a live stack before tagging; it caught the anonymous
  comment select gap that unit tests structurally could not.
- Mutation-testing coverage extended across the new authorization
  matrices (TorrentPolicy boolean chains, comment access paths).

## Upgrade Notes

1. Run `php artisan app:upgrade` (or `php artisan migrate --force`) —
   two new migrations apply:
   - `offers.name` gains a unique index. **The migration fails loudly
     if duplicate offer names exist** — deduplicate and re-run.
   - HTML entities stored in `users.avatar` are decoded in place
     (values with a bare `&` are left untouched — they were stored raw).
2. **Behavior changes to be aware of:**
   - Members can no longer enumerate unreviewed torrents through the
     search filter — if your site runs with approval icons on, this is
     the intended tightening, not a regression.
   - Block lists are now owner-only; friend lists respect the target's
     privacy setting.
   - Users flagged for password change can now actually reach the
     password form — expect a wave of overdue password rotations.
3. **SMTP credentials:** if the staff log was ever broadly visible,
   rotate the SMTP password — earlier versions logged it on mail-config
   tests.

### Pending security deprecation — legacy `md5` password hashes

Per ADR 0015 the md5 verification branch is scheduled for removal with
the amended deadline **2027-04-17** (see the ADR 0015 amendment in
`AGENTS.md`). The measurement step is independent of the deadline and
should happen early:

1. Run `php artisan users:legacy-hash-report` on production and record
   the md5 count here: **TODO (operator)**.
2. If md5 users are ≤1% of total or all inactive 6+ months, run
   `php artisan users:force-reset-legacy --apply`, then remove the md5
   branch in the following release — a near-zero count allows retiring
   the branch well ahead of the deadline.
3. If the share is larger, the deadline may only move again through a
   recorded ADR amendment backed by fresh measurements.

### Post-release checklist for the maintainer

- [x] Regenerate the previous-release fixture **at the v2.5.0 tag** per
  the release process above and update `PREVIOUS_RELEASE` in
  `.github/workflows/ci.yml`. Done in this PR.
- [ ] Run `php artisan users:legacy-hash-report` on production and
  record the md5 count in the deprecation section above.

## Full Changelog

36 pull requests (#1634–#1673) — too long to enumerate here. Generate
the per-PR list with:

```bash
git log --merges --format='%s' v2.4.0..HEAD | grep 'Merge pull request'
```

The thematic digest above covers all user-facing and operator-facing
changes.
