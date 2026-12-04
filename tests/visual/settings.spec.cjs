const { test, expect } = require('@playwright/test');

for (const [locale, widgets, reporting, save] of [
  ['en-GB', 'Load FLIZpay widgets', 'Send error reports to FLIZpay', 'Save'],
  ['de-DE', 'FLIZpay-Widgets laden', 'Fehlerberichte an FLIZpay senden', 'Speichern'],
]) {
  test(`${locale}: privacy settings persist without resetting the connection`, async ({ page, request }) => {
    await page.route('https://app.flizpay.de/**', route => route.abort());
    await page.addLocatorHandler(page.getByRole('button', { name: 'Open update', exact: true }), async () => {
      await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    });
    await page.goto('/admin');
    await page.getByRole('textbox', { name: 'Username' }).fill(process.env.SHOPWARE_ADMIN_USER || 'admin');
    await page.getByLabel('Password', { exact: true }).fill(process.env.SHOPWARE_ADMIN_PASSWORD || 'shopware');
    await page.getByRole('button', { name: 'Log in', exact: true }).click();
    await page.waitForURL('**#/sw/dashboard/index');
    await page.getByRole('link', { name: 'Settings', exact: true }).click();
    await page.getByRole('link', { name: 'FLIZpay', exact: true }).last().click();
    await page.getByText('Load FLIZpay widgets', { exact: true }).waitFor();
    await page.evaluate(locale => Shopware.Service('localeHelper').setLocaleWithCode(locale), locale);
    const widgetSwitch = page.getByRole('checkbox', { name: widgets, exact: true });
    const reportingSwitch = page.getByRole('checkbox', { name: reporting, exact: true });
    const options = page.locator('.flizpay-settings__options-card');
    for (const enabled of [false, true]) {
      await widgetSwitch.setChecked(enabled);
      await reportingSwitch.setChecked(false);
      const configured = page.waitForResponse(response => response.url().includes('/configure-payment-gateway'));
      await page.getByRole('button', { name: save, exact: true }).click();
      const response = await configured;
      expect(response.status()).toBe(200);
      const body = await response.json();
      expect(body.data.webhookAlive).toBe(true);
      expect(body.data.requiresWebhookTest).toBe(false);
      await expect(options).toHaveScreenshot(`${locale}-widgets-${enabled ? 'on' : 'off'}.png`);
      const storefront = await request.get('/');
      expect(storefront.ok()).toBe(true);
      const html = await storefront.text();
      expect(html.includes('app.flizpay.de/web-components/v1/flizpay.js')).toBe(enabled);
      expect(html).not.toContain('data-cookieconsent="ignore"');
      expect(html).not.toContain('data-borlabs-cookie-script-blocker-ignore');
    }
    await page.reload();
    await expect(page.getByRole('checkbox', { name: /Load FLIZpay widgets|FLIZpay-Widgets laden/, exact: true })).toBeChecked();
    await expect(page.getByRole('checkbox', { name: /Send error reports to FLIZpay|Fehlerberichte an FLIZpay senden/, exact: true })).not.toBeChecked();
  });
}
