const { test, expect } = require('./fixture.cjs');

const adjustmentToggle = '[data-section="adjustments"] .adc-collapse-btn';
const ranges = '#adc-mushroom-results .adc-level-mcg-inline';

async function selectTestStrain(page) {
    // Initialization waits for both catalogs. Use a synthetic product even on
    // an empty site, and check real ranges so two empty results cannot match.
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    await page.locator('#adc-strain-select').selectOption('custom');
    await page.locator('#adc-custom-strain-wrapper [data-compound="psilocybin"]').fill('5000');
    await expect(page.locator(ranges)).toHaveCount(5);
}

function preferences(page) {
    return page.evaluate(() => JSON.parse(localStorage.getItem('adc-preferences')));
}

for (const value of ['75', '125']) {
    test(`BUG-001 typing ${value}% matches inserting the whole value and survives reload`, async ({ page }) => {
        await selectTestStrain(page);
        const input = page.getByRole('spinbutton', { name: 'Sensitivity percentage' });
        const slider = page.getByRole('slider', { name: 'Personal Sensitivity' });
        const toggle = page.locator(adjustmentToggle);
        const summary = page.locator('[data-section="adjustments"] .adc-collapse-summary');
        const checkValue = async () => {
            await expect(input).toHaveValue(value);
            await expect(slider).toHaveValue(value);
            await expect(slider).toHaveAttribute('aria-valuetext', new RegExp('^' + value + '%'));
            await expect(page.locator('#adc-mushroom-summary')).toContainText(`Sensitivity: ${value}%`);
            expect((await preferences(page)).sensitivity).toBe(Number(value));
        };

        await toggle.click();
        const initial = await page.locator(ranges).allTextContents();
        // A single paste-style insertion avoids touching the shared OS clipboard.
        await input.press('Control+a');
        await page.keyboard.insertText(value);
        await input.press('Tab');
        await checkValue();
        const pasted = await page.locator(ranges).allTextContents();
        expect(pasted).not.toEqual(initial);

        await page.locator('[data-action="reset-sensitivity"]').click();
        await expect(input).toHaveValue('100');
        await input.press('Control+a');
        await input.pressSequentially(value);
        await input.press('Tab');
        await checkValue();
        await expect(page.locator(ranges)).toHaveText(pasted);
        await toggle.click();
        await expect(summary).toContainText(`${value}%`);
        await page.reload();
        await expect(summary).toContainText(`${value}%`);
        await toggle.click();
        await checkValue();
        await expect(page.locator(ranges)).toHaveText(pasted);
    });
}

test('BUG-001 sensitivity drafts stay uncommitted and the slider retains both endpoints', async ({ page }) => {
    await selectTestStrain(page);
    await page.locator(adjustmentToggle).click();
    const input = page.getByRole('spinbutton', { name: 'Sensitivity percentage' });
    const slider = page.getByRole('slider', { name: 'Personal Sensitivity' });
    await input.press('Control+a');
    await input.press('1');
    expect(await input.inputValue()).toBe('1');
    expect((await preferences(page)).sensitivity).toBe(100);
    await input.press('0');
    await input.press('Tab');
    await expect(slider).toHaveValue('10');
    for (const [key, value] of [['End', '300'], ['Home', '10']]) {
        await slider.press(key);
        await expect(input).toHaveValue(value);
        await expect(slider).toHaveAttribute('aria-valuetext', new RegExp('^' + value + '%'));
        expect((await preferences(page)).sensitivity).toBe(Number(value));
    }
});

for (const [unit, valid, min, max] of [['lbs', '220', '75', '600'], ['kg', '100', '34', '272']]) {
    test(`BUG-002 clearing 999 ${unit} restores the last valid weight and results`, async ({ page }) => {
        await selectTestStrain(page);
        const weight = page.getByLabel('Body Weight');
        const button = page.getByRole('button', { name: unit.toUpperCase(), exact: true });
        await button.click();
        await weight.fill(valid);
        await weight.press('Tab');
        const saved = await preferences(page);
        expect(saved.weightLbs).toBeCloseTo(unit === 'lbs' ? 220 : 100 / 0.453592);
        const expected = await page.locator(ranges).allTextContents();

        await weight.fill('999');
        await weight.clear();
        await weight.press('Tab');
        // A separate preference save used to persist the abandoned draft.
        await page.getByRole('tab', { name: /Edibles/ }).click();
        await page.getByRole('tab', { name: /Mushrooms/ }).click();
        expect((await preferences(page)).weightLbs).toBe(saved.weightLbs);
        await expect(weight).toHaveValue(valid);
        await expect(page.locator(ranges)).toHaveText(expected);
        await page.reload();
        await expect(button).toHaveAttribute('aria-pressed', 'true');
        await expect(weight).toHaveValue(valid);
        await expect(page.locator(ranges)).toHaveText(expected);
    });

    test(`BUG-002 nonempty ${unit} values still clamp to the unit boundaries`, async ({ page }) => {
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        await page.getByRole('button', { name: unit.toUpperCase(), exact: true }).click();
        const weight = page.getByLabel('Body Weight');
        for (const [draft, bound] of [['1', min], ['999', max]]) {
            await expect(weight).toHaveAttribute('min', min);
            await expect(weight).toHaveAttribute('max', max);
            await weight.fill(draft);
            await weight.press('Tab');
            await expect(weight).toHaveValue(bound);
            await page.reload();
            await expect(weight).toHaveValue(bound);
        }
    });
}

test('BUG-002 a valid intermediate weight previews without committing a discarded draft', async ({ page }) => {
    await selectTestStrain(page);
    const weight = page.getByLabel('Body Weight');
    const expected = await page.locator(ranges).allTextContents();
    const saved = await preferences(page);
    await weight.press('Control+a');
    await weight.pressSequentially('99');
    await expect(page.locator(ranges)).not.toHaveText(expected);
    expect((await preferences(page)).weightLbs).toBe(saved.weightLbs);
    await weight.press('9');
    await expect(page.locator(ranges)).toHaveText(expected);
    await expect(weight).toHaveValue('999');
    await weight.clear();
    await weight.press('Tab');
    await expect(weight).toHaveValue(String(saved.weightLbs));
    await expect(page.locator(ranges)).toHaveText(expected);
});

for (const key of ['adc-preferences', 'adc-custom-strains', 'adc_section_collapse_state']) {
    test(`BUG-021 null ${key} leaves tabs, adjustments and other saved records usable`, async ({ page }) => {
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        const saved = { 'scan-1': { name: 'Test product', psilocybin: 1000, piecesPerPackage: 10 } };
        await page.evaluate(({ key, saved }) => {
            localStorage.setItem(key, 'null');
            localStorage.setItem('adc-scanned-edibles', JSON.stringify(saved));
        }, { key, saved });
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.reload();
        await page.getByRole('tab', { name: /Edibles/ }).click();
        await expect(page.locator('#adc-edible-select')).toBeVisible();
        await page.locator('#adc-edible-select').selectOption('scan-1');
        await expect(page.locator('#adc-edible-results .adc-result-card')).toHaveCount(5);
        await page.locator(adjustmentToggle).click();
        await expect(page.getByRole('slider', { name: 'Personal Sensitivity' })).toBeVisible();
        expect(await page.evaluate(() => JSON.parse(localStorage.getItem('adc-scanned-edibles')))).toEqual(saved);
        expect(errors).toEqual([]);
    });
}

for (const type of ['strain', 'edible']) {
    test('BUG-021 unusable restored ' + type + ' scans give recovery guidance without overwriting records', async ({ page }) => {
        const edible = type === 'edible';
        const key = 'adc-scanned-' + type + 's';
        const maximum = edible ? 500000 : 50000;
        const saved = {
            'scan-1': { name: 'Zero active', psilocybin: 0, piecesPerPackage: 10 },
            'scan-2': { name: 'Out of range', psilocybin: maximum + 1, piecesPerPackage: 10 },
            'scan-3': { name: 'Fraction', psilocybin: 1.9, piecesPerPackage: 10 },
            'scan-4': { name: 'Valid', psilocybin: maximum, piecesPerPackage: 10 },
        };
        if (edible) saved['scan-5'] = { name: 'Bad count', psilocybin: 1000, piecesPerPackage: 501 };
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        await page.evaluate(({ key, saved }) => localStorage.setItem(key, JSON.stringify(saved)), { key, saved });
        await page.reload();
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        if (edible) await page.getByRole('tab', { name: /Edibles/ }).click();
        const select = page.locator('#adc-' + type + '-select');
        const cards = page.locator((edible ? '#adc-edible-results' : '#adc-mushroom-results') + ' .adc-result-card');
        for (const id of Object.keys(saved).filter(id => id !== 'scan-4')) {
            await select.selectOption('scan-4');
            await expect(cards).toHaveCount(5);
            await select.selectOption(id);
            await expect(cards).toHaveCount(0);
            await expect(page.locator('.adc-input-error-msg:visible')).toContainText(/rescan/i);
        }
        expect(await page.evaluate(key => JSON.parse(localStorage.getItem(key)), key)).toEqual(saved);
    });
}

test('BUG-021 unknown storage version stays untouched until an explicit reset', async ({ page }) => {
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    await page.evaluate(() => {
        localStorage.setItem('adc-storage-version', 'unknown');
        localStorage.setItem('adc-custom-strains', '{"user-existing":{"name":"Saved","psilocybin":5500}}');
    });
    await page.reload();
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    await expect(page.getByText(/unrecognized.*format/i)).toBeVisible();
    await page.getByRole('tab', { name: /Edibles/ }).click();
    await expect(page.locator('#adc-edible-select')).toBeVisible();
    const storage = name => page.evaluate(key => localStorage.getItem(key), name);
    expect(await storage('adc-storage-version')).toBe('unknown');
    expect(await storage('adc-custom-strains')).toContain('user-existing');
    await page.locator('[data-action="reset-data"]').click();
    await Promise.all([
        page.waitForEvent('domcontentloaded'),
        page.getByRole('button', { name: 'Clear Everything' }).click(),
    ]);
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    expect(await storage('adc-storage-version')).toBe('1');
    expect(await storage('adc-custom-strains')).toBeNull();
});
