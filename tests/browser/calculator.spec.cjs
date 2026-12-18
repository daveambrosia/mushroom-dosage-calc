const { test, expect } = require('./fixture.cjs');

test('switching tabs shows only the selected product picker', async ({ page }) => {
    for (const [tab, visible, hidden] of [
        ['edibles', 'edible', 'strain'],
        ['mushrooms', 'strain', 'edible'],
    ]) {
        const button = page.locator('#adc-tab-' + tab);
        await button.click();
        await expect(button).toHaveAttribute('aria-selected', 'true');
        await expect(page.locator('#adc-' + visible + '-select')).toBeVisible();
        await expect(page.locator('#adc-' + hidden + '-select')).toBeHidden();
    }
});

test('weight conversion keeps the selected unit after reload', async ({ page }) => {
    const weight = page.locator('#adc-weight');
    const kg = page.getByRole('button', { name: 'KG', exact: true });
    await page.getByRole('button', { name: 'LBS', exact: true }).click();
    await weight.fill('220');
    await weight.press('Tab');
    await kg.click();
    await expect(weight).toHaveValue('100');
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(kg).toHaveAttribute('aria-pressed', 'true');
    await expect(weight).toHaveValue('100');
});
