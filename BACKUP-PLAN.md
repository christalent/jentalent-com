# jentalent.com — Notary Log Backup (#11)

**Status:** shipped 2026-12-03.
**Issue:** #11 — durability/backup for the notary log data.

## The problem

The notary log data lives on **NFSHost** (`nfs-jentalent` account) at:

- `/home/tmp/log-data/notary.db` — SQLite DB
- `/home/tmp/log-data/uploads/` — attached ID images

It is **outside the webroot** (good — not fetchable by URL) but it is also
**outside git** and has **no backup anywhere**. The 2026-11-21 backup dir on
NFSHost (`/home/private/backup-jentalent-20261121-154603/`) is *site files
only* — the log data was never included.

## Where it stands now

The backup pipeline lives in its own repo: **`~/repos/notary-log-backup/`**.

| Piece | Where |
|---|---|
| Snapshot writer | `api.php` → `refresh_snapshot()`, runs after every save/upload/delete |
| Snapshot on host | `nfs-jentalent:/home/tmp/notary-snapshot/` (`notary.db` + `uploads/`) |
| Backup job | `~/repos/notary-log-backup/scripts/notary-log-backup.sh` |
| Restore/verify | `~/repos/notary-log-backup/scripts/notary-log-restore.sh` |
| Local copy | `/mnt/backups-ntfs/NotaryLog/` (plaintext zip, 90-day revisions) |
| Cloud copies | `pcloud:` / `koofr:` / `internxt:` → `Backups/NotaryLog/` (**encrypted**) |
| Schedule | Hermes cron `9b0eb1bc6410` — daily 1:30am Pacific, no-agent |

OneDrive excluded (documents, not backups). The ID images are client ID
scans, so the cloud copies are encrypted; the Seagate copy is plaintext,
matching the journal backup posture.

**The passphrase lives in `~/repos/notary-log-backup/var/passphrase` (0600)
and never leaves BOSGAME. If it is lost, the cloud copies are
unrecoverable** — the Seagate plaintext copy is the fallback.

## Constraints discovered (verified 2026-12-02)

| Fact | Detail |
|---|---|
| SSH cannot read `/home/tmp/log-data/` | Dir is `web:web` mode 700; SSH user `jentalent` (uid 291341) is in group `web` (gid 25000) but group perms are `---`. `ls` → Permission denied. |
| SSH **can** read files in `/home/tmp/` | `/home/tmp` is `drwxrwxrwx` **with sticky bit**. Files the SSH user owns are readable + removable. |
| PHP (web) runs as uid 25000 `web` | Cannot read `/home/tmp/log-data/` as the `jentalent` user, but **can** as the web process. |
| No cron on NFSHost | `crontab -l` → `seteuid: Operation not permitted`. No server-side scheduler. |
| `/home/tmp` sticky bit blocks cross-owner unlink | SSH cannot delete `web`-owned files there. SSH **can** delete files in a dir it owns. |
| PHP error logging is off | `log_errors => Off`, `error_log` has no value. **`error_log()` writes nowhere** — see the bug below. |
| NFSHost PHP | 8.4.28, `pdo_sqlite` available. No opcache. |

## Verified mechanism

1. PHP (as the web process) reads the live DB and uploads.
2. PHP takes an **online SQLite snapshot** with `VACUUM INTO` — NOT a raw file
   copy of a live DB (see `bosgame-system-backup` §34, never tar a live SQLite DB).
3. PHP writes the snapshot + a copy of the uploads into a staging dir beside
   it, then swaps it into place. A crash mid-write leaves the previous
   snapshot intact rather than a half-written one.
4. SSH pulls it off the host.
5. The backup job verifies, packages, encrypts, pushes, and cross-checks each
   remote.

**No public endpoint is required.** The staging dir is outside the docroot and
not web-reachable, so nothing is exposed to the internet.

## The bug that would have silently corrupted every backup

Found and fixed 2026-12-03 during the live validation.

**Symptom:** the snapshot on the host stopped refreshing after a delete. The
journal itself was correct, but the host snapshot kept serving stale content
— so a backup taken after a deletion would have captured deleted entries.

**Root cause:** `refresh_snapshot()` ran `VACUUM INTO` on the **same PDO
connection** the caller had just used for its `INSERT`/`UPDATE`/`DELETE`. The
caller's statement was still in progress, and SQLite refuses to VACUUM in
that state:

```
SQLSTATE[HY000]: General error: 1 cannot VACUUM - SQL statements in progress
```

The exception was caught and handed to `error_log()` — which on this host
writes **nowhere** (`log_errors=Off`, no `error_log` path). The failure was
completely invisible.

**Fix:**

1. `VACUUM INTO` now runs on its **own PDO connection**, so no other
   statements are in progress.
2. Snapshot failures now also write to `/home/tmp/snapshot-error.log`, and
   the backup job **refuses to back up** if that file exists. A known-stale
   snapshot is rejected rather than silently trusted.

**Lesson:** `error_log()` is not a reliable failure channel on a host with
`log_errors=Off`. A failure that must be seen needs a file the next process
can read.

## Test history

- **2026-12-03** — full pipeline exercised end to end:
  - Triggered a real authenticated write; confirmed the snapshot refreshed,
    SQLite integrity passed, and the attached ID image was copied.
  - Backup pulled, verified (1 entry, 1 image), packaged, encrypted, pushed
    to pcloud/koofr/internxt, each remote cross-checked.
  - Restore verified against **all three clouds and the local Seagate copy**:
    each decrypted, unpacked, passed `integrity_check`, and had every
    referenced image present.
  - Save→delete cycle re-verified against the fixed build: the snapshot now
    tracks the live journal exactly (1 entry), with no leftover staging dirs
    and no error log.

## Constraints from the user (Chris, 2026-12-02)

- Ship **#11 (backup) before #13 (bulk delete)**, so a misfire is recoverable.
- (Not yet asked) re-auth PIN failures for #13 DO count toward the site-wide
  lockout counter — one counter.
- (Not yet asked) #13 needs PIN + typed `DELETE ALL N ENTRIES` + a second
  memory-phrase typed from scratch.

## Log

- 2026-12-02 — investigated NFSHost access model, probed snapshot mechanics
  end-to-end, cleaned up probe files. No production change yet.
- 2026-12-03 — built the backup pipeline in `~/repos/notary-log-backup/`,
  found and fixed the stale-snapshot bug, validated the full round trip.
  Cron `9b0eb1bc6410` scheduled daily at 1:30am Pacific.
