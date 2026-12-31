const { test, expect, chooseProduct, productPicker } = require('./fixture.cjs');

// Small fixture catalogs and selectOption() don't exercise finding a strain
// near the bottom of a long list, or distinguishing two matching names.
test('strain popup scrolls, distinguishes namesakes without showing short codes, and preserves a cancelled choice', async ({ page }) => {
    const strains = Array.from({ length: 125 }, (_, i) => ({
        name: i < 123 ? 'Sample ' + i : 'Twin Peak',
        shortCode: 'LOT-' + i, category: 'test', compounds: { psilocybin: 1000 + i, psilocin: 0 },
    }));
    await page.route(/strains$/, route => route.fulfill({ json: { strains } }));
    await page.reload();
    const trigger = page.getByRole('button', { name: /^Mushroom Strain/ });
    await trigger.click({ timeout: 5000 });
    const dialog = page.getByRole('dialog', { name: 'Choose a strain' });
    const search = dialog.getByRole('searchbox', { name: 'Search by name', exact: true });
    await expect(search).toBeFocused();
    const list = dialog.getByRole('region', { name: 'Strains' });
    expect(await list.evaluate(el => el.scrollHeight > el.clientHeight &&
        ['scroll', 'auto'].includes(getComputedStyle(el).overflowY))).toBe(true);
    await expect(search).toHaveAttribute('placeholder', 'Search by name');
    await expect(list).not.toContainText('LOT-');
    const twins = list.getByRole('button', { name: /Twin Peak/ });
    await twins.last().scrollIntoViewIfNeeded();
    await expect(search).toBeInViewport();
    await search.fill(' twin PEAK ');
    await expect(list.getByRole('button')).toHaveCount(2);
    await expect(twins.last()).toHaveAccessibleName(/Twin Peak.*1,?124 mcg\/g/);
    await twins.last().click();
    await expect(trigger).toBeFocused();
    await expect(trigger).toContainText('Twin Peak');
    await expect(trigger).not.toContainText('LOT-');
    await expect(page.locator('#adc-strain-select')).toHaveValue('LOT-124');

    await trigger.click();
    await expect(list.locator('[aria-current="true"]')).toBeInViewport();
    await search.fill('lot-123');
    await expect(dialog.getByRole('status')).toHaveText('No matches. Try another name.');
    await dialog.getByRole('button', { name: 'Clear search' }).click();
    await expect(search).toBeFocused();
    await expect(list.getByRole('button', { name: /Sample/ })).toHaveCount(123);
    await search.press('Escape');
    await expect(trigger).toBeFocused();
    await expect(page.locator('#adc-strain-select')).toHaveValue('LOT-124');

    await trigger.click();
    await search.fill('twin');
    await search.press('ArrowDown');
    await expect(twins.first()).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#adc-strain-select')).toHaveValue('LOT-123');
    await expect(page.locator('#adc-strain-potency')).toContainText(/1,?123 mcg/);
    await page.reload();
    await expect(trigger).toContainText('Twin Peak');
    await expect(trigger).not.toContainText('LOT-');
    await expect(page.locator('#adc-strain-select')).toHaveValue('LOT-123');
});

// Selecting an option directly bypassed the whole edible search workflow.
test('edible popup scrolls, searches names and brands without showing short codes and keeps per-piece units', async ({ page }, testInfo) => {
    const edibles = Array.from({ length: 125 }, (_, i) => ({
        id: i + 1, shortCode: 'BAR-' + i, name: i < 123 ? 'Sample ' + i : 'Twin Berry',
        brand: i === 124 ? 'North <Farm>' : 'South', productType: i < 100 ? 'chocolate' : 'gummy',
        piecesPerPackage: 10, psilocybin: i === 123 ? 900 : 1900, psilocin: 100,
        norpsilocin: 0, baeocystin: 0, norbaeocystin: 0, aeruginascin: 0, batchNumber: '', imageUrl: null,
    }));
    // Identical branded names used to be distinguished only by a QR badge.
    edibles[120].name = edibles[121].name = 'Same bar';
    edibles[120].batchNumber = 'Autumn';
    edibles[121].batchNumber = edibles[121].shortCode;
    edibles[121].psilocybin = 1400;
    edibles[122].name = 'Long' + 'label'.repeat(22);
    const unitMap = { gummy: 'gummies', chocolate: 'squares' };
    await page.route(/edibles$/, route => route.fulfill({ json: { edibles, unitMap, total: edibles.length } }));
    await page.reload();
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    await page.getByRole('button', { name: 'LBS', exact: true }).click();
    await page.locator('#adc-weight').fill('200');
    await page.locator('#adc-tab-edibles').click();
    const trigger = page.getByRole('button', { name: /^Edible Product/ });
    const select = page.locator('#adc-edible-select');
    const dialog = page.getByRole('dialog', { name: 'Choose an edible' });
    const search = dialog.getByRole('searchbox', { name: 'Search by name or brand', exact: true });
    const list = dialog.getByRole('region', { name: 'Edibles' });
    const rows = list.getByRole('button');
    const results = page.locator('#adc-edible-results');
    const preferences = () => page.evaluate(() => localStorage.getItem('adc-preferences'));
    const requests = [];
    page.on('request', request => {
        if (['fetch', 'xhr', 'document'].includes(request.resourceType())) requests.push(request.url());
    });
    await trigger.click({ timeout: 3000 });
    await expect(search).toBeFocused();
    await expect(dialog.getByRole('status')).toHaveText('126 results');
    await expect(list.locator('.adc-picker-group')).toHaveText(['Chocolate', 'Gummy']);
    await expect(rows.last()).not.toBeInViewport();
    await rows.last().scrollIntoViewIfNeeded();
    expect(await list.evaluate(el => el.scrollTop > 0 && el.scrollWidth <= el.clientWidth)).toBe(true);
    await expect(search).toBeInViewport();
    await expect(search).toHaveAttribute('placeholder', 'Search by name or brand');
    await expect(list).not.toContainText('BAR-');
    await expect(list.getByRole('button', { name: /Same bar/ })).toHaveText([
        /Same bar.*Batch Autumn.*2,?040 mcg\/piece/, /Same bar.*1,?540 mcg\/piece/,
    ]);
    await expect(rows.last()).toHaveAccessibleName('Twin Berry (North <Farm>)');
    if (testInfo.project.name === 'mobile') await rows.last().tap();
    else await rows.last().click();
    await expect(trigger).toBeFocused();
    await expect(trigger).toHaveText('Twin Berry (North <Farm>)');
    await expect(select).toHaveValue('BAR-124');
    await expect(results.locator('.perceivable .adc-dosage')).toHaveText('1 gummy – 4⅞ gummies');

    const before = [page.url(), await preferences(), await results.innerHTML()];
    await trigger.click();
    await expect(list.locator('[aria-current="true"]')).toBeInViewport();
    await search.fill('  BeRr ');
    await expect(rows).toHaveCount(2);
    await search.fill('  NoRtH ');
    await expect(rows).toHaveCount(1);
    await expect(rows).toHaveText('Twin Berry (North <Farm>)');
    await search.fill('bar-123');
    await expect(dialog.getByRole('status')).toHaveText('No matches. Try another name or brand.');
    await dialog.getByRole('button', { name: 'Clear search' }).click();
    await expect(search).toBeFocused();
    await expect(rows).toHaveCount(126);
    await search.fill('north');
    await search.press('Escape');
    await expect(trigger).toBeFocused();
    await trigger.click();
    await expect(search).toHaveValue('');
    await dialog.getByRole('button', { name: 'Close edible picker' }).click();
    await expect(select).toHaveValue('BAR-124');
    expect([page.url(), await preferences(), await results.innerHTML()]).toEqual(before);

    await trigger.click();
    await search.fill(' Twin Berry (South) ');
    await search.press('ArrowDown');
    await expect(rows).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(select).toHaveValue('BAR-123');
    await expect(page.locator('#adc-edible-info .total')).toContainText(/1,?040 mcg/);
    await expect(results.locator('.perceivable .adc-dosage')).toHaveText('1⅞ gummies – 9⅝ gummies');
    expect(requests).toEqual([]);
    await page.reload();
    await expect(trigger).toHaveText('Twin Berry (South)');
    await expect(select).toHaveValue('BAR-123');
    await expect(results.locator('.perceivable .adc-dosage')).toHaveText('1⅞ gummies – 9⅝ gummies');
});

test('saved edible edits keep package totals, local labels and collapsed controls in sync', async ({ page }) => {
    await page.locator('#adc-tab-edibles').click();
    const trigger = productPicker(page, 'edible');
    const editor = page.locator('#adc-edible-modal');
    const info = page.locator('#adc-edible-info .total');
    const save = editor.getByRole('button', { name: 'Save', exact: true });
    const amount = editor.getByLabel('Psilocybin', { exact: true });
    await page.locator('[data-action="open-edible-modal"]').click();
    await editor.getByLabel('Product Name').fill('My <b>bar</b>');
    await editor.getByLabel(/Brand/).fill('Home kitchen');
    await editor.getByLabel('Pieces per Package').fill('10');
    await amount.fill('10000');
    await save.click();
    await expect(trigger).toContainText('My <b>bar</b>');
    await expect(info).toContainText(/1,?000 mcg/);
    await page.locator('[data-action="edit-edible"]').click();
    await expect(amount).toHaveValue('10000');
    await amount.fill('12000');
    await editor.getByLabel('Product Name').fill('New <b>bar</b>');
    await save.click();
    await expect(trigger).toContainText('New <b>bar</b>');
    await page.reload();
    await expect(info).toContainText(/1,?200 mcg/);
    await page.locator('#adc-content-edibles .adc-collapse-btn').click();
    await chooseProduct(page, 'edible', 'custom');
    await expect(page.locator('#adc-custom-edible-wrapper')).toBeVisible();
    await trigger.click();
    const dialog = page.getByRole('dialog', { name: 'Choose an edible' });
    await expect(dialog).not.toContainText('SAMPLE-0');
    await dialog.getByRole('searchbox').fill('kitchen');
    const local = dialog.getByRole('button', { name: /New <b>bar/ });
    await expect(local).toHaveAccessibleDescription('My Edibles');
    await expect(local.locator('b, span')).toHaveCount(0);
    await local.click();
    await expect(info).toContainText(/1,?200 mcg/);
    await page.locator('[data-action="delete-edible"]').click();
    await page.locator('#adc-dialog').getByRole('button', { name: 'Delete' }).click();
    await expect(trigger).toContainText('Select an edible');
    await expect(page.locator('#adc-edible-results')).toBeEmpty();
    await trigger.click();
    await expect(dialog).not.toContainText('Home kitchen');
});

test('native product selects remain usable without modal dialogs', async ({ page }) => {
    await page.addInitScript(() => { delete HTMLDialogElement.prototype.showModal; });
    await page.reload();
    for (const [kind, label] of [['strain', 'Mushroom Strain'], ['edible', 'Edible Product']]) {
        if (kind === 'edible') await page.locator('#adc-tab-edibles').click();
        const select = page.getByRole('combobox', { name: label });
        await expect(select).toBeVisible();
        await expect(productPicker(page, kind)).toHaveCount(0);
        await select.selectOption('QA-' + kind.toUpperCase());
        await expect(select.locator('option:checked')).toHaveText('Fixture ' + kind);
        await expect(page.locator(kind === 'strain' ? '#adc-strain-potency' : '#adc-edible-info')).toContainText(/4,?700 mcg/);
    }
});
