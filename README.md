# jentalent.com

Website for Jeniffer Talent, Notary Public (Longview, WA).

## Live

https://www.jentalent.com

## Stack

- Plain HTML, CSS, vanilla JavaScript — no build step, no framework
- Public pages use evergreen-v1.css, river.jpg and sprig.svg. Bump asset URLs when editing cached assets.
- The private log uses style.css, journal-v1.css and main.js for navigation.
- `appointment.php` accepts scheduling requests and emails two separate messages with PHP `mail()`. Requires writable `/home/tmp`, SQLite, and `include:sites.nearlyfreespeech.net` in the domain's SPF record. No appointment is booked automatically. See "Appointment email" below.
- `log.js` — notary log client (loaded only on `log.html`)
- `api.php` — the notary log's server-side API (PHP 8.3 + SQLite)
- Hosted on NearlyFreeSpeech

## The notary log

`log.html` is a private, PIN-protected client log. Unlike the rest of the
site it has **server-side state**.

- **Storage:** SQLite at `/home/tmp/log-data/notary.db` on the NFSHost
  account. The database and the uploaded images live outside the webroot, so
  they are not reachable by URL (every path returns 404).
- **Auth:** the PIN is verified server-side and stored as a
  PBKDF2-HMAC-SHA256 hash (120k iterations, random salt). It is not in the
  page source and not in plaintext on disk. The session is an `HttpOnly`,
  `Secure`, `SameSite=Lax` cookie with an 8-hour lifetime. Five wrong
  attempts triggers a 15-minute lockout.
- **Images:** entries can carry a photo of a driver's license or other ID
  (JPEG, PNG, WebP, HEIC, up to 8 MB). The file type is sniffed server-side
  with `finfo`. Files are written at mode 0600 and served only through an
  authenticated endpoint. Deleting an entry deletes its image.
- **Not covered by git.** The database and the uploads are the only state on
  this site that cannot be rebuilt from the repo — see the backup below.
- **Not encrypted at rest on the host.** The images are protected by the PIN
  and the webroot boundary, not by encryption. See issue #16. (The *backup
  copies* on the cloud are encrypted.)

### Backup

The log data is backed up daily. The pipeline lives in its own repo,
**`~/repos/notary-log-backup/`**.

- After every save, upload, or delete, the app refreshes an **online SQLite
  snapshot** (`VACUUM INTO` — never a raw copy of a live DB) into
  `/home/tmp/notary-snapshot/` on the host.
- A daily job pulls that snapshot over SSH, verifies it (SQLite integrity,
  plus every referenced ID image actually present), packages it, and
  **encrypts** the cloud copies with AES-256-CBC/PBKDF2.
- Targets: `/mnt/backups-ntfs/NotaryLog/` on the Seagate disk (plaintext),
  and `pcloud:` / `koofr:` / `internxt:` (encrypted). OneDrive is excluded.
- A restore script decrypts and re-opens the backup to prove it works —
  **a backup that has never been restored is a hypothesis, not a backup.**

Schedule: Hermes cron `9b0eb1bc6410`, daily 1:30am Pacific. Full detail in
`BACKUP-PLAN.md`.

### API

`api.php?action=...` — `status`, `login`, `logout`, `list`, `save`,
`delete`, `upload`, `image`. Every action except `status` and `login`
requires the session cookie.

## Appointment email

`mail()` returning true means the host queued the message, not that it arrived.
The Site Information panel's "Email Sending" line has the sent, bounced and dropped counts.

Each request is kept for 14 days in `/home/tmp/appointment-requests/`, outside
the webroot, with a delivery record (no customer details) kept for 90 days.
Expired rows are removed on the next submission or by `purge`.
Run the tool from a checkout; it is never deployed:

```bash
ssh nfs-jentalent php -- status < tools/appointment-requests.php  # no customer details
ssh nfs-jentalent php -- list   < tools/appointment-requests.php  # shows customer details
ssh nfs-jentalent php -- purge  < tools/appointment-requests.php
```

## Deploy

```bash
./deploy.sh
```

This runs `build-assets.sh` (content-hash the assets and rewrite the HTML
references), runs the syntax checks (`node --check`, `php -l`), rsyncs to
`nfs-jentalent:/home/public/` (including `.htaccess` and `404.html`), and
prunes the superseded hashed assets both locally and on the remote.

**Assets are content-hashed.** NFSHost sits behind an edge cache
(`via: e7s`) that serves static assets by URL and will hand back the old
stylesheet after a deploy. Each asset is published under a filename that
contains a hash of its own bytes (`style.81ea77d3.css`), so changing the
stylesheet produces a new URL and the edge cache cannot serve stale bytes.
When the bytes do not change, the filename does not change and the cached
copy stays valid.

Run `build-assets.sh` on its own to rebuild the hashed assets without
deploying, and `build-assets.sh --check` to verify that every HTML reference
points at the current hash.

**`.htaccess` ships with the site, with guarded directives.** The account's
Apache has no `mod_headers`, and a bare `Header set` directive produces a
500 on every CSS and JS request, so every directive in `.htaccess` sits
inside an `<IfModule>` block: a missing module is skipped, not fatal. That
buys the canonical `jentalent.com` -> `www.jentalent.com` 301 (path and
query string preserved), `http` -> `https`, the security headers, and the
custom `404.html`.

It does not buy `Cache-Control` or a CSP — those need `mod_headers`, and the
server runs on the provider's front end, whose config is not reachable from
the account. The security-header block is skipped on a host without
`mod_headers`, so check the live headers before relying on them.

**Watch the account.** `nfs-jentalent` (`talent_jentalent`) serves this
site. The `nfs` alias is a *different* account serving christalent.com, and
the docroot path is identical on both — deploying to the wrong one publishes
to the wrong site.

## Local development

There is no build step. To preview the static pages:

```bash
python3 -m http.server 8000
# then open http://localhost:8000/
```

The log page needs the PHP API, so it will not work from a plain static
server. Point a local PHP server at the project root instead.

## Tests

```bash
TZ=America/Los_Angeles node tests/log-logic.test.js
```

106 assertions: 65 unit + source-level checks, and 41 live API integration
tests that run only when `API_URL` is set:

```bash
API_URL=https://www.jentalent.com/api.php API_PIN=<pin> \
  TZ=America/Los_Angeles node tests/log-logic.test.js
```

The live layer covers auth rejection, the CRUD round-trip, validation
rejections, logout, and a full image round-trip.

The appointment form test uses a fake mail program and sends nothing:

```bash
node tests/appointment.test.js
```

## Repo conventions

- Single default branch: `master`
- Branch prefix for fixes/features: `fix/<slug>` / `feat/<slug>`
- PR description should include `Closes #N` for any issues it resolves
- Tracked issues live under the repo's Issues tab
- `OPEN-ITEMS.md` holds the long-form detail behind the open issues

## Layout

```
.
├── CHANGELOG.md      # what changed, and why
├── OPEN-ITEMS.md     # remaining work, in long form
├── README.md
├── .htaccess         # canonical redirects, security headers, 404
├── 404.html          # custom not-found page
├── deploy.sh         # build assets + syntax checks + rsync + prune
├── build-assets.sh   # content-hash assets and rewrite HTML references
├── index.html        # home
├── services.html     # service list + pricing
├── resume.html       # bio + experience
├── log.html          # the private notary log (uses log.js + api.php)
├── style.css         # shared styles
├── main.js           # mobile menu + smooth scroll
├── log.js            # notary log client
├── api.php           # notary log API: auth, CRUD, image storage
└── tests/
    └── log-logic.test.js
```
