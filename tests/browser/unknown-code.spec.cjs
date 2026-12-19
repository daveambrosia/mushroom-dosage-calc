const { test, expect, productPicker, chooseProduct } = require('./fixture.cjs');

function missingProduct(page) {
    return page.getByRole('alert').or(page.getByRole('status')).filter({ hasText: /product.*not found/i });
}

for (const kind of ['strain', 'edible']) {
    test('IMP-006 direct ' + kind + ' QR uses the stored code and offers recovery on a miss', async ({ page, baseURL }) => {
        const link = new URL(baseURL);
        link.searchParams.set('type', kind === 'strain' ? 'trains' : 'edible');
        link.searchParams.set('code', 'qa-' + kind);
        await page.goto(link.href);
        const select = page.locator('#adc-' + kind + '-select');
        await expect(productPicker(page, kind)).toBeVisible();
        await expect(select).toHaveValue('QA-' + kind.toUpperCase());
        await expect(page.locator('.adc-result-card').first()).toBeVisible();
        link.searchParams.set('type', kind);
        link.searchParams.set('code', 'QR-MISSING');
        await page.goto(link.href);
        await expect(missingProduct(page)).toBeVisible();
        await expect(page.locator('.adc-result-card')).toHaveCount(0);
        await chooseProduct(page, kind, 'QA-' + kind.toUpperCase());
        await expect(missingProduct(page)).toHaveCount(0);
        expect(new URL(page.url()).searchParams.has('code')).toBe(false);
        await page.reload();
        await expect(select).toHaveValue('QA-' + kind.toUpperCase());
        await expect(missingProduct(page)).toHaveCount(0);
    });
}

// Compact scans and share links don't exercise a failed short-code redirect.
// A returning visitor could see results for a completely different product.
test('BUG-024 unknown short code suspends both remembered products until a valid selection', async ({ page, baseURL }) => {
    const strain = page.locator('#adc-strain-select');
    const edible = page.locator('#adc-edible-select');
    const weight = page.getByLabel('Body Weight');
    const ranges = page.locator('#adc-mushroom-results .adc-level-mcg-inline');
    const previous = { 'user-1': { name: 'Previous strain', psilocybin: 1000 } };
    await page.evaluate(products => localStorage.setItem('adc-custom-strains', JSON.stringify(products)), previous);
    await page.reload();
    await expect(weight).toHaveValue(/\d/);
    await page.locator('#adc-tab-edibles').click();
    await edible.selectOption('QA-EDIBLE');
    await expect(page.locator('#adc-edible-results .adc-result-card')).toHaveCount(5);
    await page.locator('#adc-tab-mushrooms').click();
    await chooseProduct(page, 'strain', 'user-1');
    await expect(ranges).toHaveCount(5);

    await page.goto(new URL('/?adc_code=NO-SUCH-QR', baseURL).href);
    const landing = new URL(page.url());
    expect(landing.searchParams.get('error')).toBe('not_found');
    expect(landing.searchParams.get('code')).toBe('NO-SUCH-QR');
    const checkSuspended = async () => {
        await expect(weight).toHaveValue(/\d/);
        await expect(page.locator('.adc-result-card, [data-share]')).toHaveCount(0);
        await expect(page.locator('#adc-converter-strain')).toBeHidden();
        await expect(strain).toHaveValue('');
        await expect(edible).toHaveValue('');
        await expect(missingProduct(page)).toBeVisible();
        await expect(missingProduct(page)).toContainText(/select|choose/i);
        expect(await page.evaluate(() => JSON.parse(localStorage.getItem('adc-preferences'))))
            .toMatchObject({ lastStrain: 'user-1', lastEdible: 'QA-EDIBLE' });
        expect(await page.evaluate(() => JSON.parse(localStorage.getItem('adc-custom-strains')))).toEqual(previous);
    };
    await checkSuspended();
    await weight.fill('180');
    await weight.press('Tab');
    await page.locator('#adc-tab-edibles').click();
    await checkSuspended();
    await page.reload();
    await expect(weight).toHaveValue('180');
    await checkSuspended();
    await page.locator('#adc-tab-mushrooms').click();
    await chooseProduct(page, 'strain', 'QA-STRAIN');
    const checkRecovered = async () => {
        await expect(strain).toHaveValue('QA-STRAIN');
        await expect(missingProduct(page)).toHaveCount(0);
        await expect(page.locator('#adc-converter-strain')).toContainText('Fixture strain');
        await expect(ranges).toHaveCount(5);
        const share = await page.locator('#adc-mushroom-results [data-share]').first().getAttribute('data-share');
        expect(JSON.parse(decodeURIComponent(Buffer.from(share, 'base64').toString())))
            .toMatchObject({ strainId: 'QA-STRAIN', product: 'Fixture strain' });
        const url = new URL(page.url());
        expect(url.searchParams.has('error')).toBe(false);
        expect(url.searchParams.has('code')).toBe(false);
        expect(url.searchParams.get('page_id')).toBe(landing.searchParams.get('page_id'));
    };
    await checkRecovered();
    expect(await page.evaluate(() => JSON.parse(localStorage.getItem('adc-preferences'))))
        .toMatchObject({ lastStrain: 'QA-STRAIN', lastEdible: 'QA-EDIBLE' });
    const expected = await ranges.allTextContents();
    await page.reload();
    await checkRecovered();
    await expect(ranges).toHaveText(expected);
    expect(await page.evaluate(() => JSON.parse(localStorage.getItem('adc-custom-strains')))).toEqual(previous);
});

test('BUG-024 an incomplete custom edible cannot clear a missing QR warning on an opted-out page', async ({ page, baseURL }) => {
    await page.evaluate(() => localStorage.setItem('adc-DONTKEEP', 'true'));
    const landing = new URL(baseURL);
    landing.searchParams.set('error', 'not_found');
    landing.searchParams.set('code', 'NO-SUCH-QR');
    landing.searchParams.set('ref', 'A & B');
    landing.hash = 'edibles';
    await page.goto(landing.href);
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    await page.locator('#adc-edible-select').selectOption('custom');
    const fields = page.locator('#adc-custom-edible-wrapper');
    await fields.locator('[data-compound="psilocybin"]').fill('5000');
    await expect(missingProduct(page)).toBeVisible();
    await expect(page.locator('.adc-result-card, [data-share]')).toHaveCount(0);
    await fields.locator('[data-field="piecesPerPackage"]').fill('5');
    await expect(page.locator('#adc-edible-results .adc-result-card')).toHaveCount(5);
    await expect(missingProduct(page)).toHaveCount(0);
    const recovered = new URL(page.url());
    expect(recovered.searchParams.get('ref')).toBe('A & B');
    expect(recovered.searchParams.has('error')).toBe(false);
    expect(recovered.hash).toBe('#edibles');
    expect(await page.evaluate(() => localStorage.getItem('adc-preferences'))).toBeNull();
    expect(await page.evaluate(() => localStorage.getItem('adc-DONTKEEP'))).toBe('true');
});

test('BUG-024 a known edible short code still opens its catalog results', async ({ page, baseURL }) => {
    await expect(page.locator('#adc-edible-select option[value="QA-EDIBLE"]')).toHaveCount(1);
    await page.goto(new URL('/?adc_code=QA-EDIBLE', baseURL).href);
    await expect(page.locator('#adc-edible-select')).toBeVisible();
    await expect(page.locator('#adc-edible-select')).toHaveValue('QA-EDIBLE');
    await expect(page.locator('#adc-edible-results .adc-result-card')).toHaveCount(5);
    await expect(missingProduct(page)).toHaveCount(0);
});

test('BUG-024 stale scan and share fields cannot override a failed lookup or a later selection', async ({ page, baseURL }) => {
    const url = new URL(baseURL);
    url.searchParams.set('error', 'not_found');
    url.searchParams.set('code', 'NO-SUCH-QR');
    url.searchParams.set('d', 't_s~n_Stale~pb_1000');
    const share = { type: 'mushroom', strainId: 'QA-STRAIN' };
    url.searchParams.set('share', Buffer.from(encodeURIComponent(JSON.stringify(share))).toString('base64'));
    await page.goto(url.href);
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    await expect(missingProduct(page)).toBeVisible();
    await expect(page.locator('.adc-result-card, #adc-close-share-popup')).toHaveCount(0);
    await page.locator('#adc-tab-edibles').click();
    await page.locator('#adc-edible-select').selectOption('QA-EDIBLE');
    await page.reload();
    await expect(page.locator('#adc-edible-results .adc-result-card')).toHaveCount(5);
    await expect(page.locator('#adc-close-share-popup, #adc-strain-select option[value^=scan-]')).toHaveCount(0);
});
