# AutoInstall SSL for ISPmanager: administrator guide

The plugin lets your customers install and keep SSL certificates from **TheSSLStore** and **GoGetSSL** on their
websites by themselves. A customer buys a certificate, gets a **token**, and pastes it into **AutoInstall SSL** in
ISPmanager. From then on, the plugin does the rest: it proves that the domain belongs to the customer, installs the
certificate, replaces it before it expires, and sends alerts.

The plugin does not sell certificates and shows no prices. Selling stays in your billing system, for example WHMCS.

## Requirements

- ISPmanager 6 on Linux with an active licence, and root access to the server. Without an active licence ISPmanager
  does not save a customer's changes, so nothing can be installed.
- PHP 8.1 or later on the command line with curl, openssl and mbstring: the system's, or one of ISPmanager's own. If
  there is none, the installer says so; install PHP 8.4 under ISPmanager's software configuration and run it again.
- Outgoing HTTPS from the server, so the plugin can reach the certificate service.
- A working mail system on the server, if you want customers to get alerts.

What was tested: ISPmanager 6.158 on Ubuntu 24.04 with nginx and Apache, from token to installed and replaced
certificate. On Debian 12 and on AlmaLinux 9 with OpenLiteSpeed, the installer, sign-in, orders and file validation
were tested, but not the installation of the certificate on the website. Other systems ISPmanager supports have not
been tested.

## Install

As root on the server:

    mkdir -p /root/autoinstallssl && cd /root/autoinstallssl
    wget https://github.com/thestores/ispmanager/releases/latest/download/autoinstallssl-ispmanager.tar.gz
    tar -xzf autoinstallssl-ispmanager.tar.gz
    bash scripts/install.sh

Then open ISPmanager and choose **AutoInstall SSL** in the menu. If you were signed in during the installation, reload
the page.

The installer

- puts the plugin in `/usr/local/autoinstallssl`;
- adds a menu entry and its page to ISPmanager;
- adds the background job `/etc/cron.d/autoinstallssl`, which runs every five minutes.

Nothing on any website changes until a customer adds a token.

## Update

The plugin looks for a new version once a day and shows it on the **Updates** page with what is new. **Install** there
starts the update in the background. With *Install new versions automatically* (Settings) the daily look installs it by
itself. Running a newer package's `scripts/install.sh` also updates the plugin.

Before anything changes, the plugin checks the publisher's signature, that the release is meant for ISPmanager and is
newer than the installed version, and every file against the signed list. The installed version is kept as a copy. If
the new one does not start, the copy is put back by itself, and that version is not installed automatically again.
**Go back to version X** does the same by hand, one step back. Settings, certificates and keys are not touched.

The check reads `https://ggssl.com/cdn/releases/ispmanager-unified/` and sends nothing about the server.

## Remove

    bash /usr/local/autoinstallssl/scripts/uninstall.sh

Websites and their certificates keep working, but nothing replaces the certificates any more. The plugin's settings
(`/usr/local/autoinstallssl/data`) and every customer's list and keys (`~/.sslplugin`) stay, so installing the plugin
again picks everything up.

## Who sees what

| Who | What they see |
|---|---|
| Administrator `root` | Every customer's certificates, settings, log, diagnostics and updates |
| Further administrators | Every customer's certificates, read only |
| Reseller | The certificates of their own customers, read only |
| Customer | Their own certificates: add a token, follow the order, download, replace, renew |

To add or manage a customer's certificate, sign in as that customer.

## Administrator page

- **Overview:** every certificate with its customer, status, expiry date and last check.
- **Check all customers now:** starts a background run at once.
- **Log:** what the background runs did lately, and a diagnostics file for support, without tokens, keys or passwords.
- **Updates** and **Settings:** see below.

## Settings

| Setting | What it does |
|---|---|
| TheSSLStore API credentials | Needed for TheSSLStore tokens, see the next section. |
| Name shown above the pages | Your company name. Also the sender name of the alert e-mails. |
| Logo | PNG, JPG or WebP (no SVG), shown in place of the name. |
| Accent colour | The colour of buttons and links. |
| Support page | Where a customer goes when something needs your help. |
| Renewal page | Where a customer buys the next period, for example your client area. |
| E-mail alerts | See *Alerts*. |
| Send a copy to | Your own address, so you see what your customers are told. |
| Change a DNS record to an approval e-mail | How long an unconfirmed DNS record is kept: 8 hours, and 65 minutes for a wildcard name. The time counts from when the record was added. 0 = never. |
| Install new versions automatically | Off by default: a new version is only shown. |
| Test mode | Tokens are checked against the test environment. Test certificates are not trusted by browsers: keep it off on a server with real customers. |

## TheSSLStore API credentials

TheSSLStore tokens (54 characters) do not work on their own: every call for such a token is made by this server with
your reseller **Partner Code** and **API key**. Enter them in *Settings*: one pair for live certificates and, if you use
Test mode, one for the test environment. *Save and try the credentials* tries each pair at once. GoGetSSL tokens
(64 characters) need nothing here.

The key is readable by root only, is never shown again and never reaches a customer. A customer's page hands each call
to the plugin's root part, which first checks that the token belongs to the order, allows only the plugin's own calls
on that order, and takes your cost out of every answer.

## Alerts

An ISPmanager account has no e-mail address of its own. **A customer gets alerts only after entering an address** under
*E-mail alerts* on their AutoInstall SSL page. Use *Send a copy to* so that you see every alert the customers get.

An e-mail is sent when an order ends soon, when validation waits for more than a day, when an installation or replacement
keeps failing, and when a certificate is about to expire. Each one is sent once.

## How it works with ISPmanager

- **Installing:** the certificate goes into the customer's list of SSL certificates (its name starts with `ais-`) and is
  then chosen for the website, through ISPmanager's own functions and with the customer's rights.
- **Let's Encrypt:** ISPmanager renews only the certificates it ordered itself. A website that uses a certificate of
  this plugin is left alone.
- **Another certificate on the website:** if a customer chooses a different valid certificate in ISPmanager, the plugin
  leaves it there and offers to put its own back.
- **Old certificates:** entries named `ais-...` that no website uses any more are deleted. Other entries are never
  touched.
- **Validation:** the plugin places a file on the website, or a record in the domain's DNS when ISPmanager hosts it. If
  the DNS is hosted elsewhere, the customer adds the record by hand.

Not included: certificates for the mail server or for ISPmanager itself, and ACME subscriptions.

## Security

- All certificate work runs as the customer, never as root. Private keys stay in the customer's home folder, readable
  by that customer only.
- Every page view is checked against ISPmanager's own sign-in. After signing out, the page stops working.
- Secrets never appear on a command line, where other users of the server could read them.
- Updates are installed only with a valid signature.

## Languages

The pages follow the language chosen in ISPmanager. English and French are included; any other language shows English.
The administrator and reseller pages are in English.

## Files and commands

| Path | What it is |
|---|---|
| `/usr/local/autoinstallssl` | The plugin; `data/` holds the settings and the log `job.log` |
| `/etc/cron.d/autoinstallssl` | The background job |
| `/var/lib/autoinstallssl-update` | The previous version, kept for going back |
| `~/.sslplugin` | A customer's certificate list, tokens and keys |

Updates on the command line, as root (use the PHP named in `/etc/cron.d/autoinstallssl`):

    php /usr/local/autoinstallssl/bin/update.php status | check | install | rollback

## Troubleshooting

| What you see | What to do |
|---|---|
| The menu entry is missing | Reload the page or sign in again. If it stays away, run `scripts/install.sh` again. |
| "The scheduled task is missing" | Install the same version again; it puts `/etc/cron.d/autoinstallssl` back. |
| The background job has not run for over an hour | Look at the **Log** page, and check that cron runs. |
| ISPmanager saves nothing for customers | Check its licence under *License management*. |
| A test file could not be seen from outside | The domain points to another server, or a redirect, firewall or proxy hides the file. Fix it, or choose the DNS record. |
| A TheSSLStore token is not accepted | Save your API credentials in Settings, and check that Test mode matches the token. |
| Customers get no alerts | They have to enter an address under *E-mail alerts*; check the server's mail system too. |

For help, write to apisupport@thesslstore.com, for TheSSLStore and GoGetSSL partners alike. Attach the diagnostics file
from the **Log** page.
