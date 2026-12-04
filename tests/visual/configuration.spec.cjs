const { test, expect } = require('@playwright/test');

for (const [locale, save] of [['en-GB', 'Save'], ['de-DE', 'Speichern']]) {
  test(`${locale}: saves preserve the connection and rejected keys are not stored`, async ({ page }) => {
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
    const apiKey = page.locator('input[type="password"]');
    await expect(apiKey).not.toHaveValue('');
    await page.evaluate(locale => Shopware.Service('localeHelper').setLocaleWithCode(locale), locale);
    await page.addStyleTag({ content: '.sf-toolbar { display: none !important; }' });
    const originalKey = await apiKey.inputValue();
    const configured = page.waitForResponse(response => response.url().includes('/configure-payment-gateway'));
    await page.getByRole('button', { name: save, exact: true }).click();
    const response = await configured;
    expect(response.status()).toBe(200);
    const body = await response.json();
    expect(body.data.webhookAlive).toBe(true);
    expect(body.data.requiresWebhookTest).toBe(false);
    await expect(page.locator('.flizpay-settings__api-card')).toHaveScreenshot(`${locale}-connection-saved.png`);
    await page.reload();
    await expect(apiKey).toHaveValue(originalKey);
    await page.evaluate(locale => Shopware.Service('localeHelper').setLocaleWithCode(locale), locale);
    const messages = require(`../../src/Resources/app/administration/src/snippet/${locale}.json`)['flizpay-config'];
    await apiKey.fill('invalid-local-fixture-key');
    page.once('dialog', dialog => dialog.accept());
    await page.route('**/configure-payment-gateway', route => route.fulfill({ status: 502, json: { success: false } }));
    await page.getByRole('button', { name: save, exact: true }).click();
    await expect(page.getByText(messages.errors.saveFailed, { exact: true })).toBeVisible();
    await expect(page.getByText(messages.notifications.saveSuccess, { exact: true })).toHaveCount(0);
    await page.addStyleTag({ content: '.sf-toolbar { display: none !important; }' });
    await expect(page.locator('.flizpay-settings__api-card')).toHaveScreenshot(`${locale}-connection-failed.png`);
    await page.reload();
    await expect(apiKey).toHaveValue(originalKey);
  });
}
