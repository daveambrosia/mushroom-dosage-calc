const { test, expect } = require('./fixture.cjs');

test('BUG-010 calculator reset retains an opt-out until deliberate opt-in', async ({ page }) => {
    const remember = page.locator('#adc-storage-consent');
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    await page.evaluate(() => localStorage.setItem('adc_maker_qr_v1', '{"records":[]}'));
    await remember.uncheck();
    const storage = key => page.evaluate(k => localStorage.getItem(k), key);
    expect(await storage('adc-DONTKEEP')).toBe('true');
    await page.locator('[data-action="reset-data"]').click();
    await Promise.all([
        page.waitForEvent('domcontentloaded'),
        page.getByRole('button', { name: 'Clear Everything' }).click(),
    ]);
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    expect(await storage('adc-DONTKEEP')).toBe('true');
    await expect(remember).not.toBeChecked();
    await page.locator('#adc-weight').fill('220');
    await page.locator('#adc-weight').press('Tab');
    await page.locator('#adc-tab-edibles').click();
    expect(await storage('adc-preferences')).toBeNull();
    expect(await storage('adc_maker_qr_v1')).toBe('{"records":[]}');
    await remember.check();
    expect(await storage('adc-DONTKEEP')).toBeNull();
    expect(JSON.parse(await storage('adc-preferences')).weightLbs).toBe(220);
    await page.reload();
    await expect(page.locator('#adc-weight')).toHaveValue('220');
});

test('BUG-027 calculator hides the existing code and preserves the rejected draft', async ({ page }) => {
    await page.route(/submit/i, route => route.fulfill({
        status: 409,
        json: { code: 'duplicate_product', message: 'This product is already in the catalog. Search for it by name under Mushroom Strain.', data: { short_code: 'TEST-001' } },
    }));
    await page.locator('[data-action="open-strain-modal"]').click();
    await page.locator('#adc-modal-strain-name').fill('Sample');
    await page.locator('#adc-modal-psilocybin').fill('5000');
    await page.locator('#adc-strain-modal [data-action="submit-strain"]').click();
    await page.locator('#adc-submit-name').fill('Fixture');
    await page.locator('#adc-submit-email').fill('fixture@example.org');
    await page.locator('#adc-submit-btn').click();
    await expect(page.locator('#adc-dialog-message')).toHaveText('This product is already in the catalog. Search for it by name under Mushroom Strain.');
    await page.getByRole('button', { name: 'OK', exact: true }).click();
    await expect(page.locator('#adc-submit-btn')).toBeEnabled();
    await page.locator('#adc-submit-modal').getByRole('button', { name: 'Cancel' }).click();
    await expect(page.locator('#adc-modal-strain-name')).toHaveValue('Sample');
});

for (const type of ['strain', 'edible']) {
    test('BUG-019 nested submit traps focus and returns to ' + type + ' draft', async ({ page }) => {
        const requests = [];
        await page.route(/submit/i, route => {
            requests.push(route.request().postDataJSON());
            return route.fulfill({ json: { success: true } });
        });
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        if (type === 'edible') await page.locator('#adc-tab-edibles').click();
        const open = page.locator('[data-action="open-' + type + '-modal"]');
        const editor = page.locator('#adc-' + type + '-modal');
        const trigger = editor.locator('[data-action="submit-' + type + '"]');
        const overlay = page.locator('#adc-submit-modal');
        const close = overlay.locator('.adc-modal-close');
        const send = page.locator('#adc-submit-btn');
        const name = page.locator('#adc-modal-' + type + '-name');
        const header = page.locator('#adc-calculator > header').first();
        await header.evaluate(node => { node.inert = true; });
        for (const action of ['Escape', 'Cancel', 'Submit']) {
            await open.click();
            await expect(editor.locator('.adc-modal-close')).toBeFocused();
            await name.fill('Private fixture');
            await page.locator('#adc-modal-' + type + '-batch').fill(' Lot 42 ');
            await page.locator('#adc-modal-' + (type === 'edible' ? 'edible-' : '') + 'psilocybin').fill('10000');
            if (type === 'edible') await page.locator('#adc-modal-edible-pieces').fill('10');
            await trigger.click();
            await expect(overlay).toHaveJSProperty('inert', false);
            await expect(close).toBeFocused();
            await expect(editor).toHaveJSProperty('inert', true);
            await page.keyboard.press('Shift+Tab');
            await expect(send).toBeFocused();
            await page.keyboard.press('Tab');
            await expect(close).toBeFocused();
            await page.keyboard.press('Tab');
            await expect(page.locator('#adc-submit-name')).toBeFocused();
            await page.locator('#adc-submit-name').fill('Fixture');
            await page.locator('#adc-submit-email').fill('fixture@example.org');
            if (action === 'Escape') await page.keyboard.press('Escape');
            if (action === 'Cancel') await overlay.getByRole('button', { name: 'Cancel' }).click();
            if (action === 'Submit') {
                await send.click();
                await page.getByRole('button', { name: 'OK', exact: true }).click();
                expect(requests).toHaveLength(1);
                expect(requests[0].data.batch_number).toBe('Lot 42');
                expect(requests[0].data.psilocybin).toBe(type === 'strain' ? 10000 : 1000);
            }
            await expect(overlay).toBeHidden();
            await expect(trigger).toBeFocused();
            await expect(name).toHaveValue('Private fixture');
            await page.keyboard.press('Escape');
            await expect(open).toBeFocused();
            await expect(header).toHaveJSProperty('inert', true);
        }
    });
}
