# Development notes

The order logic, pages and texts are the shared core of the AutoInstall SSL panel plugins. `core.lock` names the exact
commit; `tools/build.sh` puts it together with this repository's adapter (`lib/Ispmanager`) into `dist/build`.

## How a page is made

1. The menu entry opens the panel page `autoinstallssl` (`panel/ispmgr_mod_autoinstallssl.xml`). ISPmanager runs
   `addon/autoinstallssl` (`bin/open.php`) as root, which adds a one-time ticket to the address of the frame.
2. The frame loads `/mancgi/autoinstallssl` (`bin/gate.php`). ISPmanager starts it as **root for anybody and checks no
   sign-in**, so `Gate` does: ticket (60 s, single use, same address) -> page cookie -> on every view the panel's own
   list of sessions must still name the same account and level.
3. A customer's page is made by `bin/user.php` running **as that customer** (`Worker`). It holds no panel session. It
   asks root over a pipe, and `Rights` answers only the calls on its short list, for that customer.
4. The overview of a reseller, or of an administrator other than root (level 29), is made by `bin/overview.php` running
   as nobody, from rows root chose. Root's own pages (level 30, `AdminApp`) are made by root.
5. Root puts the frame and the headers around the result (`Page`). The content is not trusted: scripts need a random
   mark, and forms can only go to this page.

## Background work

- `bin/scheduler.php` (cron, root) starts `bin/job.php` for each customer, as that customer.
- ISPmanager calls `addon/autoinstallssl_event` (`scripts/event.sh`) after a website or account was changed. It starts
  `bin/event.php` in the background, which puts the customer into `Queue`; the scheduler does the work ten seconds later.
- `bin/update.php` (cron, daily, or the Updates page) is the signed self-update. A version is installed by its own
  `scripts/install.sh`; the version before is kept in `/var/lib/autoinstallssl-update/backup`.

## Things to know about ISPmanager

- Events also arrive when a form is only opened: only `PARAM_sok=ok` is a real save. `PARAM_owner` and `PARAM_name`
  say whose website it was, also when an administrator saved it. The plugin's own calls
  are known by their User-Agent (`PanelApi::AGENT`); a form field of our own does not reach the event.

- A website has one certificate; the customer's certificate list keeps the earlier ones. The plugin's own entries are
  named `ais-...`, and only those are ever deleted.
- Scripts in `cgi/` always answer 200: `Status` and `Location` are ignored, so a redirect is done by the page.
- Without an active licence a save by a customer answers 200 with an empty document and changes nothing; lists and
  `mgrctl` still work. `PanelApi::done` checks that the answer names the function.
- `mgrctl -e 'name=$VAR'` reads a value from the environment. Secrets go that way: arguments are visible to every user.
- Changing an account's settings ends its sessions; `PanelApi` signs in again.

## Checks

`tools/qa.sh [core|lint|unit|install|all]` runs on a development server named in `tools/qa.env` (not in git).

`tests/manual/walk-enroll.sh` and `walk-pages.sh` walk through the real pages on that server.

## Release

1. On a branch `release/X.Y.Z`: set `VERSION`, add the entry to `release_notes.txt`, run `tools/qa.sh`, commit, tag `vX.Y.Z`.
2. `node tools/package.js` makes `dist/X.Y.Z/autoinstallssl-ispmanager.tar.gz` (the same commit always gives the same file).
3. Put the package on the download server under `ispmanager-unified/X.Y.Z/` and on a GitHub pre-release.
4. `node tools/release.js X.Y.Z` signs it (the release manager's key) and writes `release.json` and `release.json.sig`.
5. Put those two files into `ispmanager-unified/`: from then on servers are offered the version. Make the GitHub release
   the latest one.
