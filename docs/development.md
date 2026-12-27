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
4. An administrator's or reseller's overview is made by `bin/overview.php` running as nobody, from rows root chose.
5. Root puts the frame and the headers around the result (`Page`). The content is not trusted: scripts need a random
   mark, and forms can only go to this page.

## Things to know about ISPmanager

- A website has one certificate; the customer's certificate list keeps the earlier ones. The plugin's own entries are
  named `ais-...`, and only those are ever deleted.
- Scripts in `cgi/` always answer 200: `Status` and `Location` are ignored, so a redirect is done by the page.
- Changing an account's settings ends its sessions; `PanelApi` signs in again.

## Checks

`tools/qa.sh [core|lint|unit|install|all]` runs on a development server named in `tools/qa.env` (not in git).
