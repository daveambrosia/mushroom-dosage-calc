const { test, expect, productPicker } = require('./fixture.cjs');

for (const type of ['strain', 'edible']) {
    const edible = type === 'edible';
    test('BUG-004 ' + type + ' maker refuses fractional mcg and scans one exactly', async ({ page, baseURL }) => {
        await page.goto(new URL('/?pagename=maker', baseURL).href);
        if (edible) {
            await page.locator('input[value=edible]').check();
            await page.getByLabel('Pieces per package').fill('10');
            await page.getByLabel('Total mg per package').fill('0.01');
        }
        await page.getByLabel('Product name').fill('Precision');
        for (const amount of ['0.9', '1.9']) {
            await page.getByLabel(/^Psilocybin/).fill(amount);
            await page.locator('[data-adc-maker-generate]').click();
            await expect(page.locator('[data-error-for=psilocybin]')).toContainText(/whole/i);
            await expect(page.locator('[data-adc-maker-saved-list] li')).toHaveCount(0);
        }
        await page.getByLabel(/^Psilocybin/).fill('1');
        await page.locator('[data-adc-maker-generate]').click();
        await expect(page.locator('[data-adc-maker-url]')).toBeVisible();
        await page.goto(await page.locator('[data-adc-maker-url]').inputValue());
        await expect(page.locator('#adc-' + type + '-select option:checked')).toHaveText('Precision');
        const value = await page.evaluate(key => Object.values(JSON.parse(localStorage.getItem(key)))[0].psilocybin, 'adc-scanned-' + type + 's');
        expect(value).toBe(1);
    });

    test('BUG-004 invalid ' + type + ' compact link explains rejection without saving', async ({ page, baseURL }) => {
        const url = new URL(baseURL);
        url.searchParams.set('d', (edible ? 't_e~pp_2' : 't_s') + '~n_Test~pb_1.9');
        await page.goto(url.href);
        await expect(page.locator('#adc-dialog')).toContainText(/QR.*whole/i);
        expect(await page.evaluate(key => localStorage.getItem(key), 'adc-scanned-' + type + 's')).toBeNull();
        await expect(page.locator('#adc-' + type + '-select option[value^=scan-]')).toHaveCount(0);
    });

    test('BUG-004 modal refuses fractional ' + type + ' input before per-piece rounding', async ({ page }) => {
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        if (edible) await page.locator('#adc-tab-edibles').click();
        await page.locator('[data-action="open-' + type + '-modal"]').click();
        await page.locator('#adc-modal-' + type + '-name').fill('Precision');
        if (edible) await page.locator('#adc-modal-edible-pieces').fill('2');
        await page.locator('#adc-modal-' + (edible ? 'edible-' : '') + 'psilocybin').fill('1.9');
        let message = '';
        page.on('dialog', dialog => { message = dialog.message(); return dialog.dismiss(); });
        await page.locator('[data-adc-modal-generate-qr="' + type + '"]').click();
        expect(message).toMatch(/whole/i);
        await expect(page.locator('[data-adc-modal-qr-panel="' + type + '"]')).toBeHidden();
    });
}

for (const type of ['strain', 'edible']) {
    test('BUG-008 opening another ' + type + ' editor clears the previous QR preview', async ({ page }) => {
        const edible = type === 'edible';
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        if (edible) await page.locator('#adc-tab-edibles').click();
        const open = page.locator('[data-action="open-' + type + '-modal"]');
        const panel = page.locator('[data-adc-modal-qr-panel="' + type + '"]');
        await open.click();
        await page.locator('#adc-modal-' + type + '-name').fill('First');
        if (edible) await page.locator('#adc-modal-edible-pieces').fill('2');
        await page.locator('#adc-modal-' + (edible ? 'edible-' : '') + 'psilocybin').fill('10000');
        await page.locator('[data-adc-modal-generate-qr="' + type + '"]').click();
        await expect(panel).toBeVisible();
        await expect(panel.locator('[data-adc-modal-qr-url]')).toHaveValue(/n_First/);
        await page.keyboard.press('Escape');
        await open.click();
        await expect(panel).toBeHidden();
        await expect(panel.locator('[data-adc-modal-qr-url]')).toHaveValue('');
    });
}

test('BUG-017 strain scan overrides the Edibles default and survives reload', async ({ page, baseURL }) => {
    const url = new URL('/?pagename=edibles-default&d=t_s~n_Demo~pb_1000', baseURL);
    await page.goto(url.href);
    const picker = page.locator('#adc-strain-select');
    await expect(productPicker(page, 'strain')).toBeVisible();
    await expect(picker.locator('option:checked')).toHaveText('Demo');
    await page.reload();
    await expect(productPicker(page, 'strain')).toBeVisible();
    await expect(picker.locator('option:checked')).toHaveText('Demo');
});

test('BUG-004 invalid legacy strain query explains rejection', async ({ page, baseURL }) => {
    const url = new URL(baseURL);
    url.searchParams.set('strain', 'Legacy');
    url.searchParams.set('psilocybin', '1.9');
    await page.goto(url.href);
    await expect(page.locator('#adc-dialog')).toContainText(/QR.*whole/i);
    await expect(page.locator('#adc-strain-select option[value^=scan-]')).toHaveCount(0);
});
