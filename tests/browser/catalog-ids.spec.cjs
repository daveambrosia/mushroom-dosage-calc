const { test, expect, chooseProduct, restrictTraffic } = require('./fixture.cjs');

// Earlier QR tests used QA-* codes. A catalog option could look selected
// while the calculator was using a local product with the same ID.
for (const [kind, code, key] of [
    ['strain', 'scan-123', 'adc-scanned-strains'],
    ['strain', 'custom', 'adc-custom-strain-inline'],
    ['edible', 'user-456', 'adc-custom-edibles'],
]) {
    test('BUG-030 catalog ' + code + ' stays separate from a matching draft through QR, selection and sharing', async ({ page, browser, baseURL }) => {
        const name = 'Reserved ' + kind + ' ' + code;
        const picker = '#adc-' + kind + '-select';
        const info = kind === 'strain' ? '#adc-strain-potency' : '#adc-edible-info';
        const results = kind === 'strain' ? '#adc-mushroom-results' : '#adc-edible-results';
        const local = { name: 'Local draft', psilocybin: 321, piecesPerPackage: 1 };
        const saved = code === 'custom' ? local : { [code]: local };
        const seed = target => target.evaluate(({ key, saved }) =>
            localStorage.setItem(key, JSON.stringify(saved)), { key, saved });
        async function checkCatalog(target) {
            await expect(target.locator(picker + ' option:checked')).toContainText(name);
            await expect(target.locator(info)).toContainText(/7,?890 mcg/);
            await expect(target.locator(results + ' .adc-result-card')).toHaveCount(5);
        }
        await seed(page);
        await page.goto(new URL('/?adc_code=' + code, baseURL).href);
        await checkCatalog(page);
        const select = page.locator(picker);
        const catalogId = await select.inputValue();
        expect(catalogId).not.toBe(code);
        await chooseProduct(page, kind, code);
        await expect(page.locator(info)).toContainText('321 mcg');
        await page.goto(baseURL + (kind === 'strain' ? '#mushrooms' : '#edibles'));
        await expect(select).toHaveValue(code);
        await expect(page.locator(info)).toContainText('321 mcg');
        await chooseProduct(page, kind, catalogId);
        await page.reload();
        await checkCatalog(page);
        const share = await page.locator(results + ' [data-share]').first().getAttribute('data-share');
        const data = JSON.parse(decodeURIComponent(Buffer.from(share, 'base64').toString()));
        expect(data.product).toContain(name);
        expect(data[kind + 'Data']).toBeNull();
        const link = new URL(baseURL);
        link.searchParams.set('share', share);
        const context = await browser.newContext({ viewport: page.viewportSize() });
        try {
            await restrictTraffic(context, baseURL);
            const recipient = await context.newPage();
            await recipient.goto(baseURL);
            await seed(recipient);
            await recipient.goto(link.href);
            await recipient.locator('#adc-close-share-popup').click();
            await checkCatalog(recipient);
            await recipient.reload();
            await checkCatalog(recipient);
            expect(await recipient.evaluate(key => JSON.parse(localStorage.getItem(key)), key)).toEqual(saved);
        } finally {
            await context.close();
        }
    });
}

test('BUG-030 shortcode defaults use catalog entries and respect subsequent local choices', async ({ page, baseURL }) => {
    await page.evaluate(() => {
        localStorage.setItem('adc-custom-strain-inline', JSON.stringify({ psilocybin: 321 }));
        localStorage.setItem('adc-custom-edibles', JSON.stringify({
            'user-456': { name: 'Local edible', psilocybin: 654, piecesPerPackage: 1 },
        }));
    });
    await page.goto(new URL('/?pagename=reserved-defaults', baseURL).href);
    const strain = page.locator('#adc-strain-select');
    const edible = page.locator('#adc-edible-select');
    await expect(strain.locator('option:checked')).toHaveText('Reserved strain custom');
    await expect(page.locator('#adc-strain-potency')).toContainText(/7,?890 mcg/);
    await chooseProduct(page, 'strain', 'custom');
    await page.locator('#adc-tab-edibles').click();
    await expect(edible.locator('option:checked')).toContainText('Reserved edible user-456');
    await expect(page.locator('#adc-edible-info')).toContainText(/7,?890 mcg/);
    await chooseProduct(page, 'edible', 'user-456');
    await page.reload();
    await expect(edible).toHaveValue('user-456');
    await expect(page.locator('#adc-edible-info')).toContainText('654 mcg');
    await page.locator('#adc-tab-mushrooms').click();
    await expect(strain).toHaveValue('custom');
    await expect(page.locator('#adc-strain-potency')).toContainText('321 mcg');
});
