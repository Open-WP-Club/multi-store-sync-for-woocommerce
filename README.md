# Multi-Store Sync for WooCommerce

One-way product/stock sync from a main WooCommerce store to any number of remote WooCommerce stores. Install only on the main store — remote stores just need WooCommerce and a REST API key.

[![License](https://img.shields.io/badge/license-GPLv3-blue.svg)](https://www.gnu.org/licenses/gpl-3.0.html)
[![Tests](https://github.com/Open-WP-Club/multi-store-sync-for-woocommerce/actions/workflows/functional-tests.yml/badge.svg)](https://github.com/Open-WP-Club/multi-store-sync-for-woocommerce/actions)


## Requirements

WordPress 5.8+, WooCommerce 6.0+, PHP 8.3+, and HTTPS. GitHub Actions runs the production integration suite on PHP 8.3. The local Docker runner also supports PHP 8.4 and 8.5 and optional Redis. For the development toolchain, see the [Developer Guide](documentation/DEVELOPER.md#development-setup).

## Install

Download the plugin ZIP from [GitHub Releases](https://github.com/Open-WP-Club/multi-store-sync-for-woocommerce/releases) and install it through **Plugins > Add New > Upload Plugin**. To activate an extracted release using WP-CLI:

```bash
wp plugin activate wc-multi-store-sync
```

Then generate a REST API key on each remote store (**WooCommerce > Settings > Advanced > REST API**, Read/Write, Administrator user if you'll use API image transfer) and add the store under **WooCommerce > Settings > Multi-Store Sync > Stores**. Full walkthrough: [Installation Guide](documentation/INSTALLATION.md).

## What it does

Full product, price, stock, image, category/tag, and variation sync, plus category/attribute/custom-field mapping per store, pricing rules, stock allocation, coupon and shipping class sync, remote order aggregation, scheduled and webhook-triggered sync, a dead letter queue, weekly verification with auto-correction, and WP-CLI commands. See the [User Manual](documentation/USER_MANUAL.md) for the full feature list.

## Docs

- [Installation](documentation/INSTALLATION.md)
- [Configuration](documentation/CONFIGURATION.md)
- [User Manual](documentation/USER_MANUAL.md)
- [FAQ](documentation/FAQ.md)
- [Troubleshooting](documentation/TROUBLESHOOTING.md)
- [Developer Guide](documentation/DEVELOPER.md)
- [Changelog](CHANGELOG.md)

<!-- OPENWPCLUB_SPONSORS_START -->
## Open-source supporters

These companies help keep Open WP Club plugins free and maintained.

<a href="https://openwpclub.com/sponsors/"><picture><source media="(prefers-color-scheme: dark)" srcset="https://openwpclub.com/sponsorship/supporters-dark.png"><img src="https://openwpclub.com/sponsorship/supporters.png" alt="Open WP Club supporters" width="960"></picture></a>

## Sponsored placements

Clearly labelled promotional campaigns, separate from our supporters.

<a href="https://openwpclub.com/advertise/"><picture><source media="(prefers-color-scheme: dark)" srcset="https://openwpclub.com/sponsorship/repos/multi-store-sync-for-woocommerce/campaigns-dark.png"><img src="https://openwpclub.com/sponsorship/repos/multi-store-sync-for-woocommerce/campaigns.png" alt="Open WP Club sponsored placements" width="960"></picture></a>

[Support our work](https://openwpclub.com/sponsors/) · [Discuss a campaign](https://openwpclub.com/advertise/)
<!-- OPENWPCLUB_SPONSORS_END -->

## Support

[GitHub Issues](https://github.com/Open-WP-Club/multi-store-sync-for-woocommerce/issues)
