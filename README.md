# Tax GST

**You no longer need this plugin with Tax 0.4.0 or later.** Tax now has India GST built in.

To leave it:

1. Update Tax to 0.4.0 or later.
2. Uninstall Tax GST.

No setting or order is lost: this plugin has no settings of its own and stores nothing. Your Tax settings stay, and orders and invoices keep their tax lines.

**Who still needs it:** a shop in India that stays on a Tax older than 0.4.0.

## If both are on

Only one of them does the GST split, whichever you update first:

| Tax | Tax GST | Who does it | Notice |
|---|---|---|---|
| 0.4.0 or later | 0.3.0 | Tax | Tax GST says it can be uninstalled |
| 0.4.0 or later | older | Tax GST | Tax says Tax GST can be uninstalled |
| older | 0.3.0 | Tax GST | Tax GST says to update Tax |
| off or missing | 0.3.0 | nobody | Tax GST says to install Tax |

## With an older Tax

It gives CGST and SGST for a buyer in the seller's state, IGST for another state, a GSTIN check at checkout, and GSTIN, HSN, place of supply and reverse charge on the invoice. Set the seller country to `IN` and the seller state under Plugins → Tax → Settings.

Needs Shopclass 7.1.0 or later with shop mode, PHP 8.2 or later, and Tax 0.2 or later. Works on shared hosting.

## For developers

Beside an older Tax it listens to `tax_parts`, `tax_invoice` and `tax_buyer_id`, and fires `tax_gst_reverse_charge` (bool, order). Tax 0.4 fires the same filters.

Tests: `./tests/run.sh`, or `SHOPCLASS_CORE=../shopclass DRIFT_DB_PORT=33061 ./tests/run.sh` to add the integration test, which runs every pair of old and new Tax and Tax GST. It needs the Tax repository, with its tags, in `../shopclass-plugin-tax` or `SHOPCLASS_TAX`, and skips without it. Regenerate the template with `php tools/make-pot.php`.

## Support

https://github.com/mindstellar/shopclass-plugin-tax-gst/issues

## License

GPL-3.0-or-later. See [LICENSE](LICENSE).
