# Home Map

A private, personal home inventory: a simple floor plan of each apartment, shelves you can tap to see levels,
sections, boxes and items, search, several users with roles, and a history of every change.

## Contents
[Goals](#goals) · [Invariants](#invariants) · [Non-goals](#non-goals) · [Architecture](#architecture) ·
[Decisions](#decisions) · [Privacy and EU storage](#privacy-and-eu-storage) · [Security](#security) · [Limits](#limits) ·
[Setup in a browser](#setup-in-a-browser) · [Changing the design](#changing-the-design) ·
[Maintenance](#maintenance) · [Troubleshooting](#troubleshooting) · [Developing](#developing)

## Goals
- Answer "where is it?": apartment, room, side of the room, shelf, level, section, box.
- A quick, simple builder: apartment size, rooms and shelves placed by dragging.
- About 5 or 6 apartments, several users: view only, can edit (both per apartment), admin.
- Recent changes recorded (last 50 per apartment, plus the first and last of each day), with who and when, so mistakes can be undone.
- One-click encrypted backup to a second EU provider (Koofr).
- Usable from any device with a browser, including phones, at no cost.
- Dark theme by default, light theme optional (remembered per browser).

## Invariants
Changes to the code must keep these true.
1. Real inventory data, users and tokens are **never** committed to the public GitHub repo. GitHub never
   receives the Koofr password or any storage token; they live only in `private/config.php` on alwaysdata.
2. Inventory lives on alwaysdata in `private/data`, one JSON file per apartment. Every edit saves at once.
   The only copies elsewhere are backups a person asks for. History keeps the last 50 versions, plus the
   first and last version of each of the latest 90 days that had changes.
3. The server enforces roles on every request. Hiding a button is not access control.
4. `private/` stays outside the web root. Updates replace only `www/`.
5. The app never overwrites someone else's newer change.
6. No third-party scripts, fonts, analytics or trackers.
7. No photo or file uploads.
8. Nothing has to run all the time: no VM, no background service, no database.
9. A release is published only after the tests pass.

## Non-goals
Photos and attachments, 3D, accurate architectural drawing, offline use, public sharing, AI features,
reminders for items, barcode scanning, commercial use (the alwaysdata free plan forbids it).

## Architecture
```
 GitHub (public): source code
   └─ Actions: test → build → release homemap.tar.gz
                            └→ GitHub Pages demo (made-up data)

 alwaysdata (free): static pages + small PHP script ◄── admin presses "Update" (downloads the release)
        ▲              │  inventory in private/data
   your browser        └──► Koofr: backup file, when an admin presses the button
```
| Where | What it holds |
|---|---|
| GitHub | Code and demo data only |
| alwaysdata `www/` | The app (replaced on update) |
| alwaysdata `private/` | Inventory and history (`data/`), `config.php`, `users.json` (password hashes, 2FA keys), `secret`, sessions, previous app version |
| Koofr | Dated, encrypted backup files |

## Decisions
| Decision | Why | Given up / rejected |
|---|---|---|
| Own small app, not Kept or Homebox | Kept needs a server running Postgres; I wanted no VM | Their richer features |
| alwaysdata free plan | French host, PHP included, no card, runs only when asked | Services, custom domain |
| Plain PHP | Nothing stays in memory, fits 256 MB, no restart after updates | Node.js or Python processes |
| Plain HTML, CSS, JavaScript | No dependencies to install or patch; the whole app is tiny | Frameworks |
| JSON files on the server | Simplest: no database, no extra account or token | A git repo (CodeTrunk's one free private repo was taken) |
| Last 50 versions plus daily ones | Enough to undo mistakes, disk stays small | Full change history |
| Manual one-click backup to Koofr | A second EU provider, no background job needed | Scheduled backups |
| Server data not encrypted by the app | Simple recovery, several users | Secrecy from alwaysdata |
| Backups encrypted with a passphrase | Koofr, or whoever gets into it, cannot read or forge them | A lost passphrase means unreadable backups |
| Authenticator codes (TOTP) for sign-in | Any authenticator app, no extra service | SMS and e-mail codes |
| Server script, not a pure static site | A static page cannot keep secrets or enforce roles | Hosting the app on Pages |
| Update pulled by an admin | No deploy credentials stored in GitHub | Automatic deployment |

A git repository on a Forgejo host can still be used instead: set `'storage' => 'forgejo'` with `forgejo_url`,
`repo`, `branch` and `token`. Every save is then one commit.

## Privacy and EU storage
- **alwaysdata:** French company, servers in the Paris region, disks encrypted at rest.
- **Koofr:** based in Slovenia, states that data is stored in the EU.
- **GitHub:** a US company. It gets code and demo data only, never inventory or passwords. Your server contacts
  it only when an admin checks for or installs an update.
- The inventory on alwaysdata is not encrypted by the app, so alwaysdata could technically read it.
- Backup files are encrypted (AES-256-GCM, key from your passphrase). Inside are the inventory, usernames,
  password hashes and 2FA keys. The passphrase is also in `config.php`, so whoever controls the server has both.
- The Koofr app password can likely reach your whole Koofr account. Anyone controlling the app could use it.
- Do not record passwords, PINs or safe codes in item notes.
- Deleted items remain in kept history versions, and in older backup files.

### Security of "Update app"
Updating runs code from your GitHub repo on the server that holds your inventory and Koofr password.
**Whoever controls your GitHub account could read them** through a release you install. So:
- Turn on two-factor authentication on GitHub, and do not give others write access.
- Read the release notes, and check the recent commits, before you press Update.
- Set up [signed releases](#signed-releases) so that a stolen GitHub account is not enough.
- The repo name is set only in `config.php`, not in the web app. Updating asks for your password, checks the
  file's SHA-256 against GitHub's, and writes only inside `www/`. Without a signing key, these checks do not
  protect against a compromised GitHub account.

## Security
What the app does:
- Passwords are stored as bcrypt hashes. Sign-in is limited per address and per username.
- **Two-factor sign-in** with an authenticator app. Required for admins (`require_2fa_for_admins`), optional
  for others (their account page). Each code works once; 8 single-use recovery codes cover a lost phone.
- A browser that has signed in before gets its own attempt limit, so a stranger guessing your password
  cannot lock it out. It still needs the password and code at each sign-in.
- Sessions use HttpOnly, SameSite=Strict cookies, and end after 12 idle hours or 7 days.
- Changing users, deleting apartments, backup download, restore, update, rollback and clearing lockouts ask for your password again.
- Roles are checked by the server on every request, and saved data must match the expected shape.
- Text is never inserted as HTML, and a content security policy blocks outside scripts.
- Backups are encrypted, and unencrypted or altered files are refused on restore.
- Optionally, only releases signed with your own key are installed.
- The build pins GitHub Actions to exact commits and tests in a job separate from the one that builds the release.

What remains:
- Stored inventory is readable by alwaysdata, and by anyone who takes over your alwaysdata account.
  Turn on two-factor sign-in there, on GitHub and on Koofr.
- A brand-new browser can still be locked out for 15 minutes by someone guessing your password.
- Restoring users from an old backup also brings back their old 2FA keys and recovery codes.
- Encryption of the connection is alwaysdata's HTTPS; nothing here is claimed to be quantum-safe.
- No independent professional audit.

### Two-factor sign-in
Install an authenticator app (any TOTP app). After the first admin is created, the app asks you to set it up:
type the key into the app (or tap the link on the phone), enter the code, and **save the recovery codes in your
password manager**.

- *New phone:* your account page → "New phone or new recovery codes". Needs an old code or a recovery code.
- *Lost phone:* sign in with a recovery code, then do the same using another recovery code.
- *Someone else lost theirs:* Users → their name → "Reset two-factor sign-in".
- *Only admin, no phone and no recovery codes:* in the web terminal, `nano ~/homemap/private/users.json` and
  delete that user's `totp`, `totpStep`, `totpFails` and `recovery` entries (keep the file valid JSON). Then sign in
  with the password and set it up again.
- Codes refused? Check that the phone's clock is set automatically. After 20 wrong codes in a row, only a
  recovery code or an admin reset works.

### Signed releases
Optional, and the best protection against a stolen GitHub account. The private key never goes to GitHub or alwaysdata.

1. Once: open `tools/sign.html` from the unzipped source on your computer (double-click it) and press the button
   to make a key. Save the private key in your password manager. Put the public key in `config.php` as
   `release_public_key`.
2. For each update: download `homemap.tar.gz` from the new GitHub release, sign it with `tools/sign.html`, and
   attach the resulting `homemap.tar.gz.sig` to that same release (Edit release → attach → Update release).
3. Admin → Check for updates → Update.

Before signing, check the recent commits: your signature says you trust them. Keep your own copy of
`sign.html`, and do not fetch a fresh one from a repo you no longer trust.

## Limits
| Item | Limit |
|---|---|
| alwaysdata free | 1 GB disk, 256 MB RAM, 1/4 CPU, no services, no profit, alwaysdata.net address only, 3 days of backups |
| alwaysdata login | Admin panel login needed every 120 days (account under 1 year), 6 months (1–4 years), yearly after |
| Koofr free | 10 GB |
| GitHub update checks | 60 per hour per server address without a login; the address is shared with other customers |
| One apartment | 1 MB of JSON (thousands of items) |
| History | Last 50 changes, plus first and last version of each day, for 90 days with changes |
| Demo | Public; data is made up and resets on reload |

Providers change their terms. Check them now and then.

## Setup in a browser
Takes about 30 minutes. Replace `OWNER` with your GitHub username and `ACCOUNT` with your alwaysdata account name.

### 1. GitHub: the code
1. Create a **public** repository named `homemap`, with no README.
2. On the empty repo page choose "uploading an existing file". Unzip the source on your computer and drag in
   `README.md`, `build.py`, `src`, `demo`, `tests` and `tools`. Commit to `main`.
3. Settings → Pages → Build and deployment → Source: **GitHub Actions**.
4. Add file → Create new file. Name it `.github/workflows/build.yml`, paste the contents of that file from the
   unzipped source, and commit. (Created by hand because file pickers often hide folders starting with a dot.)
   Optionally add `.gitignore` the same way.
5. Open the **Actions** tab and wait for the green tick. You now have a release under "Releases" and a demo at
   `https://OWNER.github.io/homemap/`.

### 2. Koofr: the backup password
In Koofr, open account settings → Preferences → the app password section, and generate one named `homemap`.
Copy it to a password manager; it is shown once.

### 3. alwaysdata: the website
1. Sign up for the free plan.
2. Admin panel → Remote access → SSH: edit your user and enable password login.
3. Open `https://ssh-ACCOUNT.alwaysdata.net`, sign in, and run these one at a time:
   ```bash
   cd ~
   curl -fLO https://github.com/OWNER/homemap/releases/latest/download/homemap.tar.gz
   tar xzf homemap.tar.gz && rm homemap.tar.gz
   cp -n homemap/private/config.sample.php homemap/private/config.php
   chmod 700 homemap/private && chmod 600 homemap/private/config.php
   openssl rand -hex 16          # copy this; it is your setup key
   nano homemap/private/config.php
   ```
4. In `config.php` set `setup_key`, `update_repo` (`OWNER/homemap`), `koofr_email`, `koofr_app_password` and
   `backup_passphrase` (16+ characters; **save it in your password manager**, backups cannot be opened without it).
   Leave `storage` as `local`. Save with Ctrl+O, Enter, then exit with Ctrl+X.
5. Admin panel → Web → Sites → edit your site. Type **PHP** (8.0 or newer), root directory `homemap/www/`.
   Under SSL, turn on **Force HTTPS**. Save.
   Never use `homemap/` as the root: that would expose `private/`.

alwaysdata describes its web terminal as slow and not very reliable. If it misbehaves, reload it and continue.

### 4. First run
1. Open `https://ACCOUNT.alwaysdata.net`, enter the setup key, create the admin, and set up
   [two-factor sign-in](#two-factor-sign-in).
2. Add an apartment, press "Edit layout", add rooms and shelves, drag them into place.
3. Add an item. It is saved at once.
4. Admin page: Health should be all OK. Press "Back up to Koofr" and check that the file appears in Koofr
   under `HomeInventory`. Press "I logged in today".
5. Add users under "Users". Give each a password of 10+ characters and ask them to change it.

### Already set up with git storage?
1. Add the new lines from `config.sample.php` (at least `backup_passphrase` and the `koofr_` ones) to
`config.php`. 2. Admin → Download backup. 3. Set `'storage' => 'local'`. 4. Admin → Restore that file. Old history
stays in the git repo.

### Updating an earlier install
Press Update as usual, then add `backup_passphrase` (and, if wanted, `release_public_key`) to `config.php`.
Admins are asked to set up two-factor sign-in at their next visit. Unencrypted backups made by an earlier
version can no longer be restored, so make a new backup.

## Changing the design
1. Edit files in `src/` on GitHub (press `.` in the repo for a browser editor) and commit to `main`.
2. Actions tests, releases `v1.N` and refreshes the demo. A red cross means nothing was released.
3. Look at the demo. It shows the screens and builder, not the real server.
4. In your app: Admin → Check for updates → Update. No restart is needed.

If you rename something the tests look for (button labels), update `tests/e2e.py` in the same commit.
The demo mimics the server in `demo/demo.js`; a new server action needs a demo answer there.

## Maintenance
| When | Task |
|---|---|
| Every 120 days or less | Log in to the alwaysdata **admin panel**, then record it on the Admin page. Put it in your calendar too: the app cannot email you. |
| After bigger changes, at least monthly | Admin → **Back up to Koofr**. |
| Now and then | Delete very old backups in Koofr. |
| Yearly, or if in doubt | Replace the Koofr app password (create new, update `config.php`, delete old). |
| Someone leaves | Delete the user; it takes effect at once. Then change the backup passphrase if they knew it. |

**Recovery**
- *Deleted or changed something by mistake:* History → Details → "Restore this version" on the last good entry.
- *Broken update, app still opens:* Admin → "Go back to …".
- *Broken update, app does not open:* in the web terminal, `cp -a ~/homemap/private/backup/. ~/homemap/www/`
- *Lost admin password:* rename `private/users.json`, run first setup again (same setup key), then use
  Admin → Restore with a backup, the passphrase, and "Also restore missing users" ticked.
- *Server or account lost:* do setup step 3 again, run first setup, then download the newest file from Koofr and
  use Admin → Restore with your passphrase (tick "Also restore missing users" to get accounts back). Restore adds
  what is missing and never overwrites. History is not in backups.

## Troubleshooting
| Message | Fix |
|---|---|
| Koofr refused the login | Use your Koofr email and an app password, not the account password |
| Cannot reach Koofr | Try again later |
| Could not save. Is the disk full? | Check disk use in the alwaysdata admin panel |
| No release found | `update_repo` correct, repo public, Actions run succeeded |
| GitHub is limiting requests | Wait an hour |
| Account suspended | Log in to the alwaysdata admin panel |

## Developing
```
src/www/       the app: index.html, app.js, admin.js, style.css, api.php, admin.php, security.php, htaccess
src/private/   config.sample.php
demo/demo.js   in-browser stand-in for the server
tools/         sign.html, the offline release signing page
tests/         end-to-end test with stand-ins for Koofr, GitHub releases and a git server
build.py       python3 build.py v1.0  →  dist/homemap.tar.gz and dist/demo/
```
Test (needs PHP, Python, Playwright with Chromium): `python3 tests/e2e.py` and `python3 tests/e2e.py forgejo`
