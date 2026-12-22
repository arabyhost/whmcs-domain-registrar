# ArabyHost domain registrar module for WHMCS

**Version 0.9.0, beta.** Every function is tested against the ArabyHost API, but those tests use stand-ins for WHMCS: it has not yet been confirmed on a live WHMCS installation. Try it with one name before you sell with it, and tell us what you find: support@arabyhost.com.

Sell domain names from WHMCS and pay for them from one prepaid balance, in Egyptian pounds or US dollars.

The module connects WHMCS to an [ArabyHost domain reseller account](https://arabyhost.com/en/domain-reseller/). When your client pays an invoice, WHMCS registers, transfers or renews the name, and its price is taken from your balance.

- Setup guide: [English](https://arabyhost.com/en/guides/whmcs-domain-registrar/) · [العربية](https://arabyhost.com/guides/whmcs-domain-registrar/)
- The API behind it: https://arabyhost.com/en/domain-reseller/docs/

## Needs

- WHMCS 8.6 or later on PHP 8.1 or later
- A reseller account and an API key from its Domain API page. Hold the key to the IP address of your WHMCS server there.

## Install

1. Copy the `modules` folder into the root folder of WHMCS.
2. Open **Configuration > System Settings > Domain Registrars**, activate **ArabyHost** and paste the API key.
3. Open **Utilities > Registrar TLD Sync**, choose ArabyHost, set your margin and import the extensions you want to sell. The currency of your balance (EGP or USD) must exist in WHMCS.
4. In **Configuration > System Settings > Domain Pricing**, choose ArabyHost for automatic registration.
5. In **Configuration > System Settings > Automation Settings**, turn on domain syncing.

## What it does

| In WHMCS | Works |
|---|---|
| Register, transfer, renew | yes |
| Availability search and suggestions | yes |
| Import of extensions and prices | yes |
| Nameservers | yes, up to 5 |
| DNS records | A, AAAA, CNAME, MX, TXT and URL redirect, on names that use the registry's DNS |
| Owner details | yes |
| Lock, transfer (EPP) code, WHOIS privacy | yes |
| Daily sync of dates and transfers | yes |
| Private nameservers, email forwarding, premium names | no |

National extensions such as .eg and .sa are not sold.

## Good to know

- **A timeout never costs you twice.** Every purchase carries its own id. When an answer is lost, run the same command again from WHMCS: the API gives back the first order.
- **"The registry has not answered yet"** means the order is waiting. It is settled within about 20 minutes; run the command again then.
- **Unlocking a name** gives out its transfer code at the registry, so the name can be moved from that moment. Lock it again if it stays.
- **Your clients never read about your supplier or your balance** in an error. You read the full reason in the module log.
- ICANN wants the owner's email confirmed within 15 days. ArabyHost emails the owner one link, naming your company.

## Tests

The functions are tested against the API's own code with a pretend registry behind it, on PHP 8.5, and every file is checked on PHP 8.1 to 8.5. `tests/stubs.php` holds small stand-ins for the WHMCS classes the module uses; WHMCS itself is commercial software and is not part of this repository.

## Licence

MIT. WHMCS is a trademark of WebPros. This module is made by ArabyHost, not by WHMCS.
