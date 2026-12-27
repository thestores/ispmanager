# AutoInstall SSL for ISPmanager

Lets the customers of a hosting server turn a certificate token into an installed SSL certificate, inside ISPmanager 6.
The customer pastes the token and picks a website; validation, issue, installation and replacement follow by themselves.

**Status: in development (4.0.0-dev.2). Not for production servers yet.**

| Who | What they see |
| --- | --- |
| Customer | Their certificates: add a token, follow the order, install, replace, renew |
| Reseller | A read-only overview of their own customers' certificates |
| Administrator (root) | Overview of the whole server, settings, log, diagnostics, updates |
| Further administrators | A read-only overview of the whole server |

## Requirements

- ISPmanager 6 on Linux, root access
- PHP 8.1 or later on the command line with curl, openssl, mbstring and posix (the system's or one of ISPmanager's own)

## Install, update, remove

    bash scripts/install.sh      # from the unpacked package, as root; the same command updates
    bash scripts/uninstall.sh    # websites and their certificates keep working

Later versions can be installed on the plugin's Updates page (administrator root). Every release is checked against the
publisher's signature first.

How it works inside, and how to build and test it: [docs/development.md](docs/development.md).
