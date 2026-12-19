const { test, expect, productPicker } = require('./fixture.cjs');

test('BUG-017 generated compact link opens the selected strain without submitting it', async ({ page, baseURL }) => {
    const calculator = new URL(baseURL);
    const submissions = [];
    await page.route(/submit/i, route => {
        submissions.push(route.request().url());
        return route.abort();
    });
    await page.goto(new URL('/?pagename=maker', baseURL).href);
    const name = 'Lot A&B + %41';
    await page.getByLabel('Product name').fill(name);
    await page.getByLabel(/^Psilocybin/).fill('5000');
    await page.getByRole('button', { name: 'Generate QR', exact: true }).click();
    const preview = page.locator('[data-adc-maker-url]');
    await expect(preview).toBeVisible();

    const link = new URL(await preview.inputValue(), baseURL);
    expect(link.origin).toBe(calculator.origin);
    expect(link.searchParams.get('page_id')).toBe(calculator.searchParams.get('page_id'));
    expect(link.searchParams.get('d')).toBe('t_s~n_' + name + '~pb_5000');
    await page.goto(link.href);
    const picker = page.locator('#adc-strain-select');
    await expect(productPicker(page, 'strain')).toBeVisible();
    await expect(picker.locator('option:checked')).toHaveText(name);
    expect(submissions).toEqual([]);
});

// Exercise scan cleanup even if the generator itself produces a broken URL.
for (const [type, payload] of [
    ['strain', 't_s~n_Demo~pb_5000'],
    ['edible', 't_e~n_Demo~tm_10~pp_2~pb_5000'],
]) {
    test('BUG-017 scanning a ' + type + ' keeps the calculator address on reload', async ({ page, baseURL }) => {
        const link = new URL(baseURL);
        link.searchParams.set('ref', 'A & B');
        link.searchParams.set('d', payload);
        await page.goto(link.href);
        const picker = page.locator('#adc-' + type + '-select');
        await expect(productPicker(page, type)).toBeVisible();
        await expect(picker.locator('option:checked')).toHaveText('Demo');
        await productPicker(page, type).click();
        const scanned = page.locator('#adc-' + type + '-picker [aria-current]');
        await expect(scanned).toHaveAccessibleDescription(/not verified by the church/);
        await expect(scanned).toHaveText('Demo');
        await page.keyboard.press('Escape');
        await expect(productPicker(page, type)).toBeFocused();

        const cleaned = new URL(page.url());
        expect(cleaned.searchParams.has('d')).toBe(false);
        expect(cleaned.searchParams.get('page_id')).toBe(link.searchParams.get('page_id'));
        expect(cleaned.searchParams.get('ref')).toBe('A & B');
        await page.reload();
        await expect(productPicker(page, type)).toBeVisible();
    });
}

test('BUG-017 compact scan suppresses stale legacy parameters through reload', async ({ page, baseURL }) => {
    const link = new URL(baseURL);
    const params = { d: 't_s~n_Demo~pb_1000', t: 'edible', pname: 'Old', total_mg: 10, pieces: 2, data: 'name:Other,psilocybin:1000' };
    for (const [key, value] of Object.entries(params)) link.searchParams.set(key, value);
    await page.goto(link.href);
    const picker = page.locator('#adc-strain-select');
    await expect(picker.locator('option:checked')).toHaveText('Demo');
    await page.reload();
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    await expect(page.locator('#adc-edible-select option[value^=scan-]')).toHaveCount(0);
    await expect(productPicker(page, 'strain')).toBeVisible();
    await expect(picker.locator('option:checked')).toHaveText('Demo');
});
