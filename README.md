<p align="center">
  <img src="assets/autoinstall-ssl-ispmanager.png" alt="AutoInstall SSL for ISPmanager" width="460">
</p>

<p align="center"><b>Paid SSL certificates in ISPmanager, set up by pasting one token.</b></p>

<p align="center">Works with certificates from</p>
<p align="center">
  <a href="https://www.thesslstore.com/"><img src="assets/thesslstore.png" alt="The SSL Store" height="52"></a>
  &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
  <a href="https://www.gogetssl.com/"><img src="assets/gogetssl.png" alt="GoGetSSL" height="52"></a>
</p>

AutoInstall SSL is an ISPmanager plugin for hosting providers who sell SSL certificates through a **TheSSLStore** or
**GoGetSSL** partner account (or both). The customer pastes a certificate token in ISPmanager and picks the website;
the plugin creates the key, places the order, proves the domain, installs the certificate and replaces it before it
expires.

- **Sell SSL without support work:** no CSR, key or certificate is copied by hand.
- **Your brand:** your name or logo, colour, support and renewal links on the customer pages.
- **Safe:** keys never leave the customer's account, and updates are signed.
- **Runs by itself:** a background job carries every order on, and customers can get an e-mail when something needs them.

**Latest release:** [download](https://github.com/thestores/ispmanager/releases/latest) ·
**Requires:** ISPmanager 6 on Linux with an active licence, PHP 8.1 or later

![The customer's certificate list in ISPmanager](assets/user-certificates.jpg)
*The customer's page in ISPmanager: every certificate with its state and expiry date.*

## Install

As root on the server:

    mkdir -p /root/autoinstallssl && cd /root/autoinstallssl
    wget https://github.com/thestores/ispmanager/releases/latest/download/autoinstallssl-ispmanager.tar.gz
    tar -xzf autoinstallssl-ispmanager.tar.gz
    bash scripts/install.sh

Then choose **AutoInstall SSL** in ISPmanager's menu. Later versions are installed on the plugin's **Updates** page.

## Documentation

- [Administrator guide](docs/admin-guide.md): installation, settings, updates, security, troubleshooting
- [User guide](docs/user-guide.md): for the customer with a token
- [Release notes](release_notes.txt)
- [Developer notes](docs/development.md)

## Support

Check *Troubleshooting* in the [administrator guide](docs/admin-guide.md) first. Then write to
apisupport@thesslstore.com, for TheSSLStore and GoGetSSL partners alike.
