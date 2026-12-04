# FLIZpay Payment Gateway for Shopware 6

Official FLIZpay payment plugin for Shopware 6.7+. Accept payments via FLIZpay and offer discount rewards to your customers.

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Webhook Setup](#webhook-setup)
- [Discount Feature](#discount-feature)
- [Testing](#testing)
- [Troubleshooting](#troubleshooting)
- [Support](#support)
- [License](#license)

## Features

- Seamless FLIZpay payment integration
- Automatic webhook handling for payment confirmation
- Configurable discount display in checkout
- Support for multiple sales channels
- German and English translations included

## Requirements

- Shopware 6.7 or higher
- PHP 8.2 or higher
- Active FLIZpay merchant account
- SSL certificate (HTTPS required for webhooks)

## Installation

### Via Composer (Recommended)

```bash
composer require flizpay/flizpay-for-shopware
bin/console plugin:refresh
bin/console plugin:install --activate FlizpayForShopware
bin/console cache:clear
```

### Manual Installation

1. Download the plugin package
2. Extract to `custom/plugins/FlizpayForShopware`
3. Run the following commands:

```bash
bin/console plugin:refresh
bin/console plugin:install --activate FlizpayForShopware
bin/console cache:clear
```

## Configuration

Configure API credentials and webhook settings under **All sales channels**. Payment initiation and webhook signature verification read the global configuration; credentials saved only for an individual sales channel are not sufficient.

For an existing Shopware integration, read [Saving Settings or Changing Domains](#saving-settings-or-changing-domains) before saving changes.

### Step 1: Access Plugin Settings

1. Log in to your Shopware Administration panel
2. Navigate to **Settings > Extensions > FLIZpay Payment**
3. Select **All sales channels**

### Step 2: Enter API Credentials

1. For initial setup, enter your **API Key** from your FLIZpay merchant dashboard
2. Click **Save** to configure the gateway. The plugin registers the webhook URL and requests a webhook key

### Step 3: Configure Webhook

1. Check that the **Webhook URL** displayed in the settings uses your public HTTPS shop URL and the `/flizpay/webhook` path
2. Verify that the same URL is registered in your FLIZpay merchant dashboard
3. Wait for webhook verification. The status indicator turns green when the test webhook is received successfully

### Step 4: Enable Payment Method

1. Navigate to **Settings > Shop > Payment Methods**
2. Find "FLIZpay" in the list
3. Enable the payment method for your desired sales channels

## Webhook Setup

The webhook is essential for payment confirmation. FLIZpay sends payment status updates to your shop via webhook.

**Webhook URL format:**

```
https://your-shop.com/flizpay/webhook
```

**Signature verification:**

The plugin verifies the `X-FLIZ-SIGNATURE` header using HMAC-SHA256 over the raw request body and the configured webhook key (`FlizpayForShopware.config.webhookKey`). The key is read from the global configuration under **All sales channels**.

**Requirements:**

- Your shop must be accessible via HTTPS
- The webhook endpoint must be reachable from the internet
- Firewall must allow incoming POST requests from FLIZpay servers

If your firewall requires an IP allowlist, ask FLIZpay support for the currently verified outbound IP addresses before configuring it. No verified IP list is provided here.

## Discount Feature

FLIZpay offers discount rewards to customers. The plugin can display discount information during checkout.

### Discount Display Options

Configure in plugin settings:

- **Show Discount in Checkout**: Display estimated discount amount
- **Discount Display Position**: Choose where to show discount info
- **Custom Discount Text**: Personalize the discount message

### How It Works

1. Plugin fetches discount rates from FLIZpay API
2. Discount amount is calculated based on order total
3. Information is displayed to customer during checkout
4. Actual discount is credited after successful payment

## Testing

### Test Checklist

- [ ] Plugin installs without errors
- [ ] API connection test passes
- [ ] Webhook test returns success
- [ ] Payment method appears in checkout
- [ ] Test payment completes successfully
- [ ] Order status updates correctly
- [ ] Webhook receives payment confirmation

## Troubleshooting

### Payment Method Not Visible

1. Verify the payment method is enabled in **Settings > Payment Methods**
2. Check that it's assigned to the correct sales channel
3. Ensure API key is configured and webhook is active
4. Clear the shop cache

### Webhook Not Working

1. Verify the webhook URL is correctly configured in FLIZpay dashboard
2. Check that your server allows incoming POST requests
3. Ensure SSL certificate is valid
4. Check server logs for webhook errors

### Payment Failed

1. Check the order details in Shopware Administration
2. Review logs in `var/log/` for error details
3. Verify customer was redirected back from FLIZpay
4. Contact FLIZpay support with transaction ID

### Saving Settings or Changing Domains

Saving an unchanged connection keeps its API key, webhook key, and verified status. If setup fails, the previously saved API key is retained.

After changing the domain, open the administration on the new domain, save the plugin settings under **All sales channels**, and wait for webhook verification before accepting payments. The existing webhook key is reused. Copies must use a separate FLIZpay store/API key; sharing a live key can still change the live store's webhook address or active status.

### Privacy Controls

In **Payment Options**, disable **Load FLIZpay widgets** to stop loading the hosted storefront script, including at checkout. Payments still work with a plain payment label. The script no longer bypasses cookie managers; configure your consent manager to block `app.flizpay.de/web-components/v1/flizpay.js` until consent if required by your setup.

Disable **Send error reports to FLIZpay** under **All sales channels** to stop Sentry reports. Reports omit request URLs, query parameters, and raw exception messages. They retain exception type, stack frames, software versions, business ID, and relevant order/payment IDs. Debug logging is a separate local setting.

### API Connection Issues

1. Verify API key is correct
2. Check network connectivity to FLIZpay servers
3. Ensure no firewall is blocking outgoing requests
4. If the problem appeared after saving settings, see [Saving Settings or Changing Domains](#saving-settings-or-changing-domains)

## Logs

Plugin logs are written to Shopware's standard log location:

```
var/log/
```

Look for entries containing "FLIZpay" or "flizpay" for plugin-specific logs.

## Support

- **FLIZpay Support**: support@flizpay.de
- **Documentation**: https://www.docs.flizpay.de/docs/intro
- **Merchant Dashboard**: https://app.flizpay.de

## License

This plugin is licensed under the MIT License. See the [LICENSE](LICENSE) file for details.

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for version history and updates.

## Regression Tests

Install development dependencies with `composer install`, then run `vendor/bin/phpunit`. To run against an installed Shopware runtime, set `SHOPWARE_ROOT` to that installation's directory.

The visual suite in `tests/visual` uses an isolated, configured Shopware 6.7 instance. Set `SHOPWARE_URL`, `SHOPWARE_ADMIN_USER`, and `SHOPWARE_ADMIN_PASSWORD` as needed (defaults match a local Dockware shop on port 18082). It changes widget/reporting settings and requires an already verified test connection and a cached public ID. Run `npm ci` and `npx playwright test` from that directory. The suite also checks unchanged saves and rejected credential changes. The hosted widget script is blocked during these tests.
