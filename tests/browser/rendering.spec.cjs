const { test, expect } = require('./fixture.cjs');

for (const slug of ['local-only', 'disabled']) {
    test('BUG-009 manual submission controls respect ' + slug, async ({ page, baseURL }) => {
        await expect(page.locator('[data-action^="submit-"]')).toHaveCount(2);
        await page.goto(new URL('/?pagename=' + slug, baseURL).href);
        await expect(page.locator('[data-action^="submit-"], [data-adc-maker-submit]')).toHaveCount(0);
        await expect(page.locator('[data-action^="save-"]')).toHaveCount(2);
        await page.locator('[data-adc-maker-fields]').getByLabel('Product name').fill('Offline');
        await page.locator('[data-adc-maker-fields] input[data-field="psilocybin"]').fill('1000');
        await page.locator('[data-adc-maker-generate]').click();
        await expect(page.locator('[data-adc-maker-download]')).toBeVisible();
        await expect(page.locator('[data-adc-maker-saved-list]')).toContainText('Offline');
    });
}

test('IMP-001 first calculator and maker work with explicit duplicate notices', async ({ page, baseURL }) => {
    await page.goto(new URL('/?pagename=duplicates', baseURL).href);
    await expect(page.locator('#adc-weight')).toHaveCount(1);
    await expect(page.locator('[data-adc-maker-qr]')).toHaveCount(1);
    await expect(page.locator('.adc-duplicate-notice')).toHaveCount(2);
    const ids = await page.locator('#adc-calculator [id], [data-adc-maker-qr] [id]').evaluateAll(nodes => nodes.map(el => el.id));
    expect(new Set(ids).size).toBe(ids.length);
    await page.locator('#adc-tab-mushrooms').press('ArrowRight');
    await expect(page.locator('#adc-tab-edibles')).toBeFocused();
    await page.locator('[data-adc-maker-fields]').getByLabel('Product name').fill('Mixed page');
    await page.locator('[data-adc-maker-fields] input[data-field="psilocybin"]').fill('1000');
    await page.locator('[data-adc-maker-generate]').click();
    await expect(page.locator('[data-adc-maker-download]')).toBeVisible();
});

for (const template of ['brutal', 'neon']) {
    test('IMP-002 loads self-hosted fonts only for ' + template + ' override', async ({ page, baseURL }) => {
        await expect(page.locator('#adc-fonts-css')).toHaveCount(0);
        await page.goto(new URL('/?pagename=' + template, baseURL).href);
        await expect(page.locator('#adc-fonts-css')).toHaveCount(1);
        const family = await page.locator('#adc-calculator').evaluate(async el => {
            await document.fonts.ready;
            return [getComputedStyle(el).getPropertyValue('--adc-font-body'),
                ...Array.from(document.fonts).filter(font => font.status === 'loaded').map(font => font.family)];
        });
        const expected = template === 'brutal' ? 'Work Sans' : 'Space Mono';
        expect(family[0]).toContain(expected);
        expect(family.slice(1).join(' ')).toContain(expected);
    });
}
