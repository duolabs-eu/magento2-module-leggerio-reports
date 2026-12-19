# Leggerio Page Speed Report for Magento 2 (`DuoLabs_LeggerioReports`)

The Page Speed report of [Leggerio](https://leggerio.com) in the Magento admin (Duo Labs > Leggerio > Page Speed, also under Reports > Leggerio): lab scores
of the shop's pages before and after optimisation, the speed of real visitors (field data), the split test and a
comparison with competitors, per store view, device and period.

The module is free; the data comes from an active Leggerio subscription through the
[Leggerio connector](https://github.com/duolabs-eu/magento2-module-leggerio-connector).

## Requirements

- Magento Open Source or Adobe Commerce 2.4.6 to 2.4.9, PHP 8.1 to 8.5
- `DuoLabs_Base` 0.1.0 and `DuoLabs_LeggerioConnector` 0.8.4 or newer (installed by Composer)
- Magento cron running (the report data is copied from the service by cron)

## Install

Most shops install the whole set with `composer require duolabs/leggerio`. The report on its own:

```bash
composer require duolabs/module-leggerio-reports
bin/magento module:enable DuoLabs_Base DuoLabs_LeggerioConnector DuoLabs_LeggerioReports
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy   # production mode only
bin/magento cache:flush
```

Without Composer: unpack the zips from the Releases pages in this order: `DuoLabs_Base` into `app/code/DuoLabs/Base`
(every Duo Labs module needs it), `DuoLabs_LeggerioConnector` into `app/code/DuoLabs/LeggerioConnector`, then this
module into `app/code/DuoLabs/LeggerioReports`.

Admin users need the role resource "Duo Labs > Leggerio Page Speed" to see the report.

## Licence

Free to use under the [Duo Labs extension licence](LICENSE) (also at https://leggerio.com/extension-license).

## Support

Documentation: https://leggerio.com/docs. Questions: info@duolabs.eu.
