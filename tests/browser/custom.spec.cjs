const { test, expect, chooseProduct } = require('./fixture.cjs');

for (const type of ['strain', 'edible']) {
    const edible = type === 'edible';
    const tab = edible ? 'edible' : 'mushroom';

    test(`BUG-003 incomplete custom ${type} clears results and explains the missing values`, async ({ page }) => {
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        if (edible) await page.getByRole('tab', { name: /Edibles/ }).click();
        await chooseProduct(page, type, 'custom');
        const wrapper = page.locator(`#adc-custom-${type}-wrapper`);
        const active = wrapper.getByLabel(/^Psilocybin/);
        const count = wrapper.getByLabel('Pieces/Package');
        const info = page.locator(edible ? '#adc-edible-info' : '#adc-strain-potency');
        const results = page.locator(`#adc-${tab}-results`);
        const invalid = async reason => {
            await expect(results.locator('.adc-result-card, [data-share]')).toHaveCount(0);
            await expect(page.locator(`#adc-${tab}-summary`)).toBeEmpty();
            await expect(info).toBeEmpty();
            await expect(wrapper.locator('.adc-input-error-msg:visible').first()).toContainText(reason);
        };

        await invalid(/psilocybin|psilocin|pieces/i);
        if (edible) await count.fill('10');
        await wrapper.getByLabel(/^Baeocystin/).fill('100');
        await invalid(/psilocybin|psilocin/i);
        for (const amount of ['0', '-1', '1.9']) {
            await active.fill(amount);
            await invalid(/psilocybin|psilocin|whole/i);
        }
        await active.fill('10000');
        await expect(results.locator('.adc-result-card')).toHaveCount(5);
        if (edible) {
            await expect(info.locator('.total')).toContainText(/1,?000 mcg/);
            for (const pieces of ['', '0', '-1', '1.5']) {
                await count.fill(pieces);
                await invalid(/pieces/i);
            }
            await count.fill('10');
            await active.fill('1');
            await invalid(/piece/i);
        } else {
            await page.getByLabel('Micrograms', { exact: true }).fill('1000');
            await expect(page.locator('#adc-grams-input')).toHaveValue('0.1');
            await expect(page.locator('#adc-converter-breakdown')).toContainText('Psilocybin');
            await active.clear();
            await invalid(/psilocybin|psilocin/i);
            await expect(page.locator('#adc-converter-section')).toBeHidden();
            await expect(page.locator('#adc-grams-input')).toHaveValue('');
            await expect(page.locator('#adc-converter-breakdown')).toBeEmpty();
        }
        await active.clear();
        await wrapper.getByLabel(/^Psilocin/).fill('5000');
        await expect(results.locator('.adc-result-card')).toHaveCount(5);
        await expect(wrapper.locator('.adc-input-error-msg:visible')).toHaveCount(0);
        await wrapper.getByLabel(/^Baeocystin/).fill('0.9');
        await invalid(/whole/i);
    });

    test(`BUG-003 Save and Submit validate the same ${type} draft`, async ({ page }) => {
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        if (edible) await page.getByRole('tab', { name: /Edibles/ }).click();
        await page.locator(`[data-action="open-${type}-modal"]`).click();
        const editor = page.locator(`#adc-${type}-modal`);
        const save = editor.getByRole('button', { name: 'Save', exact: true });
        const submit = editor.getByRole('button', { name: 'Submit', exact: true });
        const active = editor.getByLabel('Psilocybin', { exact: true });
        const stored = () => page.evaluate(key => JSON.parse(localStorage.getItem(key) || '{}'), `adc-custom-${type}s`);
        await editor.getByLabel(edible ? 'Product Name' : 'Strain Name').fill('Fixture');
        if (edible) await active.fill('10000');
        else await editor.getByLabel('Norpsilocin', { exact: true }).fill('500');

        const reject = async (action, reason) => {
            await action.click();
            await expect(page.locator('#adc-submit-modal')).toBeHidden();
            await expect(editor).toBeVisible();
            expect(await stored()).toEqual({});
            await expect(page.locator('#adc-dialog-message')).toContainText(reason);
            await page.getByRole('button', { name: 'OK', exact: true }).click();
        };
        await reject(submit, edible ? /pieces/i : /psilocybin|psilocin/i);
        if (edible) await editor.getByLabel('Pieces per Package').fill('1.5');
        else await active.fill('1.9');
        await reject(save, /whole/i);
        await reject(submit, /whole/i);

        if (edible) await editor.getByLabel('Pieces per Package').fill('10');
        await active.fill('10000');
        await submit.click();
        const preview = page.locator('#adc-submit-preview-content');
        await expect(preview).toContainText(edible ? /1,?000 mcg\/piece/ : /10,?000 mcg\/g/);
        await page.locator('#adc-submit-modal').getByRole('button', { name: 'Cancel' }).click();
        await save.click();
        await expect(editor).toBeHidden();
        expect(Object.values(await stored())).toMatchObject([
            edible ? { psilocybin: 1000, piecesPerPackage: 10 } : { psilocybin: 10000 },
        ]);
    });
}

test('the converter keeps the last input through edits and rounds only its output', async ({ page }) => {
    await chooseProduct(page, 'strain', 'custom');
    const wrapper = page.locator('#adc-custom-strain-wrapper');
    const amount = wrapper.getByLabel(/^Psilocybin/);
    await amount.fill('100');
    await wrapper.getByLabel(/^Psilocin/).fill('1');
    await expect(page.locator('#adc-converter-strain')).toContainText('101.4 mcg/g');
    const mcg = page.locator('#adc-mcg-input');
    const grams = page.locator('#adc-grams-input');
    await mcg.fill('1');
    await expect(grams).toHaveValue('0.01');
    await grams.fill('1.005');
    await amount.fill('200');
    await expect(grams).toHaveValue('1.005');
    await expect(mcg).toHaveValue('202');
    await mcg.fill('0');
    await expect(grams).toHaveValue('0');
});
