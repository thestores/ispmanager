# AutoInstall SSL: user guide

Your hosting panel installs the SSL certificate you bought (https) and keeps it up to date. All you need is the
**token** you got with your order.

## Add a certificate

1. In ISPmanager choose **AutoInstall SSL** in the menu and click **+ Add certificate**.
2. Paste your token and click **Check token**, then **Continue**.
3. Choose what to protect:
   - **Domain:** one of your websites. On a single-domain certificate the `www.` address is included automatically.
   - **Extra names** (multi-domain certificates only): your other websites and their aliases.
   - **Contact:** who the certificate authority writes to, if it needs to.
   - **Organisation** (OV and EV certificates only): the legal name and address of your organisation.
   - **How to prove you own the domain:**
     - **Automatic** (recommended): the proof is placed for you, when the website or the DNS is on this server.
     - **File on the website:** a small text file is placed on your website.
     - **DNS record:** a record is added to your domain's DNS. If your DNS is hosted elsewhere, you add it yourself;
       the page shows exactly what to add.
4. Click **Issue certificate**.

Before anything is sent, your domain is checked the way the certificate authority will check it. If something would
make the order get stuck, you see what to fix.

You don't need to keep the page open. When the certificate is issued, it is installed on your website by itself,
usually within minutes. OV and EV certificates take longer, because your organisation is checked too.

## E-mail alerts

Enter your address under **E-mail alerts** on the list. **Without an address you get no e-mails**, because your
ISPmanager account has none of its own. You then hear when your order ends soon or when something needs your attention.

## What the status means

| Status | Meaning |
|---|---|
| In progress | The certificate authority is checking the request. |
| Active | The certificate is installed and protects your website. |
| Needs attention | Something needs your action; open the certificate to see what. |
| Renew soon | Your order ends soon: buy the next period and add the new token. |
| Replaced | A newer order took over this website; the entry can be removed. |
| Not in use | No website uses this certificate now. |

## Renewal

The certificate is replaced by itself for as long as your order runs. When the order ends, buy the next period, open
the certificate's page, click **I have a new token** and paste the new token. The new certificate takes over when it is
issued.

## On the certificate's page

- **Download:** the certificate, the intermediate certificates, or a PFX file with the private key.
- **Replace certificate...:** a new certificate with a new key or other names.
- **Check again:** ask the certificate authority now instead of waiting for the next check.
- **Remove from this list:** the plugin stops looking after this certificate. It stays on the website until it expires.

## If you choose another certificate in ISPmanager

Your choice stays. The page then shows that the plugin's certificate is not in use, and **Put this certificate back** there undoes it.

## If the certificate was replaced somewhere else

If a new certificate was issued for your order somewhere else, the page shows **Needs your decision** and explains the
choices. Your website keeps its current certificate meanwhile.

## Questions

Use the support link at the bottom of the page, or contact your hosting provider.
