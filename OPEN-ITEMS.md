# Open Items — jentalent.com notary log

Tracking for work that is agreed on but not yet started. Nothing in this file
is implemented; it is a record of decisions and of the work still owed.

Last updated: 2026-12-03 (#11 backup shipped; #19 and #8 closed)

**These are also tracked as GitHub Issues** — the repo's convention is that
work lives in the Issues tab, so this file is the long-form version and the
issues are the work queue:

| # | Item |
|---|---|
| [#11](https://github.com/christalent/jentalent-com/issues/11) | Backup and durability for the notary log — **done** (see `BACKUP-PLAN.md`) |
| [#12](https://github.com/christalent/jentalent-com/issues/12) | Rotate the PIN off the chat log |
| [#13](https://github.com/christalent/jentalent-com/issues/13) | Reimplement "Clear All Entries" — **closed, work not done** |
| [#14](https://github.com/christalent/jentalent-com/issues/14) | Notarial compliance fields (RCW 42.45.180) — **done** |
| [#15](https://github.com/christalent/jentalent-com/issues/15) | Remaining code-review items — **done except the CSP header, which is blocked by the missing `mod_headers`** |
| [#16](https://github.com/christalent/jentalent-com/issues/16) | Encrypt the uploaded ID images at rest — **reopened** |
| [#17](https://github.com/christalent/jentalent-com/issues/17) | Merge the branch into master — done |
| [#18](https://github.com/christalent/jentalent-com/issues/18) | Rewrite the stale README — done |
| [#19](https://github.com/christalent/jentalent-com/issues/19) | Durable cache policy — **done** (content-hashed assets) |

> **Note on the "closed" markers.** PR #20 carried a `Closes #N` line that
> closed #13, #14, #15, #16, #18 and #19 as collateral — but only #18 was
> actually done. #14, #15, #16 and #19 have been **reopened** with a note
> recording exactly what is still missing and how that was verified.
> #13 was closed deliberately: "Clear All Entries" was *removed* rather
> than left broken, and nothing replaced it. That one is genuinely open
> work, just tracked as a removal instead of a feature.
>
> #19 was reopened on 2026-11-21 and closed again on 2026-11-30 when the
> content-hashed asset build landed.

---

## 9. Durable cache policy for the site assets

**Status:** DONE — 2026-11-30. Issue #19 closed.

NFSHost sits behind an edge cache (`via: e7s`) that serves static assets by
URL. After a deploy it used to keep returning the old stylesheet and JS for
the same URL. The version query on asset references was the workaround;
`deploy.sh` bumped it on every deploy, whether or not anything had changed.

The fix is content-hashed filenames. `build-assets.sh` computes the SHA-256
of each asset, truncates it to 8 hex characters, and publishes the asset
under that name (`style.81ea77d3.css`), then rewrites every HTML reference
to the hashed name. The URL now changes exactly when the bytes change, so
the edge cache cannot serve a stale asset. The version query is gone from
the HTML entirely.

The build is idempotent: unchanged sources produce an unchanged hash and no
diff. `deploy.sh` prunes the superseded hashed files locally and on the
remote so the docroot does not accumulate dead copies.

**Still not possible:** `Cache-Control: immutable` and the CSP header. The
account's Apache has no `mod_headers` — a `Header set` directive produces a
500 on every CSS and JS request — and the web server is the provider's front
end, so its configuration is not reachable from the account. There is no
`.user.ini` either (PHP is not the server for static files). Content-hashing
removes the need for the manual version bump, which was the actual bug;
long-lived cache headers remain unavailable.

---

## 1. Backup and durability for the notary log

**Status:** OPEN — agreed in principle, deliberately not started.

**Decision (2026-11-21, Chris):** Keep the current PIN while prototyping.
Backup was discussed but explicitly deferred: *"Don't do anything yet, but keep
it as an open item(s) on this project."*

### Why this is open

The notary log is the only part of this site with **state that cannot be
rebuilt from the repo**. The HTML/CSS/JS live in git and are recoverable from
GitHub. The log data does not:

| Data | Where it lives | In git? | Recoverable? |
|---|---|---|---|
| SQLite database | `/home/tmp/log-data/notary.db` (on NFSHost) | No | **No** |
| Uploaded ID images | `/home/tmp/log-data/uploads/` (on NFSHost) | No | **No** |
| PIN hash | `/home/tmp/log-data/pin.hash` (on NFSHost) | No | Only by re-running setup |

`/home/tmp` is NFSHost's scratch space. It sits outside the webroot, which is
what makes it safe from URL access — but it is not a documented durable store.
Provider maintenance, an account change, or a migration could take it with it.
The uploaded images are **unencrypted at rest**, which raises the cost of a
loss: an ID photo would be gone rather than merely a ledger entry.

### Candidate paths

**Option A — rclone from BOSGAME to cloud and/or BOSGAME.**
Copy the data directory off NFSHost to BOSGAME, then mirror it onward to the
existing rclone remotes (`internxt`, `koofr`, `pcloud`, `onedrive`) and/or
keep a local copy on BOSGAME.

**Option B — run the log from BOSGAME.**
Move the whole application off NFSHost and onto BOSGAME, where it sits inside
the existing backup and Timeshift layers.

**Option C — both.**
Mirror to BOSGAME as the hot copy, and cloud as the offsite copy.

### Constraints that apply to any option

- **Never tar or copy a live SQLite database directly.** The file is being
  written to while a copy reads it, which yields a corrupt snapshot. Snapshot
  first — `sqlite3 notary.db ".backup /tmp/x"` — and copy the snapshot.
  (This is the same failure that bit `~/.hermes/state.db`; see
  `bosgame-system-backup` → `references/sections/34-never-tar-a-live-sqlite-db-directly.md`.)
- **The copy must exclude nothing and include everything.** The database and
  the `uploads/` directory are one unit. A database with orphaned image
  references, or images with no database row, are both broken states.
- **The PIN hash is part of the backup.** Restoring the database without
  `pin.hash` means Jen has to re-run setup; restoring without the uploaded
  images means the entries lose their photos.
- **Backups contain unencrypted ID documents.** Any cloud target therefore
  needs the same access control as the site itself — the images are protected
  by the PIN and the webroot boundary today, not by encryption at rest.
- **Retention matters.** These are images of state IDs, not disposable files.
  Decide a retention period before a recurring job exists, so the cloud does
  not accumulate years of ID photos with no deletion policy.
- **Restores must be tested.** A backup that has never been restored is a
  guess. Include a restore rehearsal in the definition of done.

### Related existing mechanisms

- BOSGAME system-config backup: `/home/chris/scripts/bosgame-config-backup.sh`
  (see `bosgame-system-backup` skill → `references/sections/09-adding-a-new-artifact-to-the-backup.md`
  for the procedure to add an artifact, and `BOSGAME-RESTORE.md` for the restore guide).
- rclone remotes already configured: `internxt`, `koofr`, `pcloud`, `onedrive`.
- Cloud retention chain in use elsewhere: pcloud + koofr at 28 days, internxt at 365 days.
- **Note:** the rclone PATH issue (`references/sections/32-the-rclone-path-issue.md`)
  applies to cron contexts — use the absolute path to `rclone` in any scheduled job.

### Also worth noting

- NFSHost `/home/private` is **not writable** by the PHP process; `/home/tmp` is
  the only writable path outside the webroot. Worth asking NFSHost whether
  `/home/private` can be made writable, since it would be a better home for
  the data than scratch space.
- The offsite copy of the data and the offsite copy of the *code* are separate
  concerns. The code is already in git; this item is only about the data.

---

## 2. PIN rotation

**Status:** OPEN — deferred during prototyping by the same decision as item 1.

**Decision (2026-11-21, Chris):** *"I think we'll keep the pin while
prototyping."*

**Context:** the PIN (`884000`) was supplied over Discord chat, so it exists in
a chat transcript and in the session archive. It is stored server-side as a
PBKDF2-HMAC-SHA256 hash (120k iterations, random salt), so the plaintext is not
on disk — but anyone with the transcript has the PIN.

**Rotate when:** prototyping ends, or sooner if the log starts holding real
client data. Rotation means re-running the one-time setup path with a new PIN
and a new salt. The current PIN should not be reused.

---

## 3. "Clear All Entries" needs reimplementing

**Status:** OPEN (issue #13) — removed, not replaced.

**Note:** PR #20's `Closes` line closed #13 without the work being done.
The removal itself is real and deliberate; the replacement is not built.

The action existed when the log was client-side and cleared `localStorage`. With
server-side storage there is no equivalent, so it was **removed rather than
left broken**. Nothing has taken its place.

It needs a server-side bulk delete with typed confirmation ("delete all N
entries") and a session re-authentication check. Note that it must also remove
the uploaded images, not just the database rows.

---

## 4. Notarial compliance fields (RCW 42.45.180)

**Status:** DONE — 2026-11-21.

The statute requires the journal record to include the time and place of the
notarial act, and the signer's address and method of identification. The
field set now reads:

| Field | Status |
|---|---|
| Date | Present |
| Client name | Present |
| Document type (+ Other description) | Present |
| Notarization type | Present |
| **Time of the act** | **Present (added 2026-11-21, required)** |
| **Venue** | **Present (added 2026-11-21, required)** |
| **County** | **Present (added 2026-11-21, required)** |
| **Signer address** | **Present (added 2026-11-21, optional)** |
| Notes | Present |
| Identification type | Present (added 2026-11-21) |
| Identification number / details | Present (added 2026-11-21) |
| Identification image | Present (added 2026-11-21) |

The time, venue, and county are required, and the server rejects a save
that omits them or that carries a malformed time. The log table gained a
Time / Place column and the CSV export gained all four fields. The
existing database was migrated in place.

**One thing deliberately left undone:** the pre-existing entry was not
backfilled. The time, venue, and county of the 2026-11-17 record are
Jen's to supply, not values to infer, so the entry stands with those
fields blank and must be edited before the log is treated as fully
compliant.

---

## 5. Remaining code-review items

**Status:** DONE except the header item — 2026-11-21.

- ~~`role="dialog"` sits on the modal wrapper rather than `.modal-content`.~~
  **Fixed.** Moved onto `.modal-content`, which is the element that
  actually behaves as the dialog; on the wrapper it described the backdrop.
- ~~No skip-to-content link.~~ **Fixed.** An `a.skip-link` is the first
  element in `<body>` on all four pages, and `<main>` carries
  `id="mainContent"` to target. Off-screen until focused.
- ~~The two statistics at the top of the log are separate live regions.~~
  **Fixed.** One `aria-live="polite" aria-atomic="true"` region on the
  container, so they are announced together rather than as two unrelated
  updates.
- ~~`main.js` is not deferred.~~ **Fixed.** Now `<script defer>`.
- ~~The README still describes the old client-side `localStorage` log.~~
  **Fixed.** Rewritten for the server-backed log.
- **Still open:** the log page sets no `Cache-Control` or CSP headers of
  its own. This account's Apache has no `mod_headers`, and a `.htaccess`
  `Header set` directive produces a 500 on every CSS and JS request — so
  this one is blocked by item 9 and tracked in issue #19.

---

## 6. Storage hardening

**Status:** OPEN — noted, low priority.

- Uploaded images are **not encrypted at rest**. They are protected by the PIN
  and the webroot boundary. For state ID photos this is a real consideration,
  not a theoretical one.
- The backup copies in item 1 would inherit the same property, so any cloud
  target needs equivalent access control.

---

## 7. Merge the branch

**Status:** DONE — 2026-11-21.

The branch was renamed to `feat/notary-log-server` (the old name no longer
described its contents) and merged into `master` via **PR #20**, squash-merged
as `1d07721`. The remote branch was deleted.

- PR: https://github.com/christalent/jentalent-com/pull/20
- Merge commit: `1d0772198c25621c88fef6d23c155a45207de937`

That PR also closed issues #13, #14, #15, #16, #17, #18, and #19. The
remaining open items are #11 (backup) and #12 (PIN rotation), both of which
are deliberate deferrals rather than outstanding work.

---

## 8. README is stale

**Status:** DONE — the README was rewritten in `129d5f1` (2026-11-21). This
entry was itself stale; it described the pre-rewrite state of the README.

`README.md` had still said the log was client-side, had described
`localStorage`, and had pointed at `~/repos/websites/deploy.sh` for
deployment. The current deploy path is `rsync` to `nfs-jentalent:/home/public/`
(see the `nfshost-deploy` skill). The Stack, Deploy, and Layout sections were
all rewritten, and the data directory at `/home/tmp/log-data` is now
documented — including the fact that it is not covered by git.

The Deploy section was updated again on 2026-11-30 to describe the
content-hashed asset build instead of the version bump.
