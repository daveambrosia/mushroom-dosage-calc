const { test, expect } = require('./fixture.cjs');

// Small fixture catalogs and selectOption() don't exercise finding a strain
// near the bottom of a long list, or distinguishing two matching names.
test('strain popup scrolls, filters names and printed codes, and preserves a cancelled choice', async ({ page }) => {
    const strains = Array.from({ length: 125 }, (_, i) => ({
        name: i < 123 ? 'Sample ' + i : 'Twin Peak',
        shortCode: 'LOT-' + i, category: 'test', compounds: { psilocybin: 1000 + i, psilocin: 0 },
    }));
    await page.route(/strains$/, route => route.fulfill({ json: { strains } }));
    await page.reload();
    const trigger = page.getByRole('button', { name: /^Mushroom Strain/ });
    await trigger.click({ timeout: 5000 });
    const dialog = page.getByRole('dialog', { name: 'Choose a strain' });
    const search = dialog.getByRole('searchbox');
    await expect(search).toBeFocused();
    const list = dialog.getByRole('region', { name: 'Strains' });
    expect(await list.evaluate(el => el.scrollHeight > el.clientHeight &&
        ['scroll', 'auto'].includes(getComputedStyle(el).overflowY))).toBe(true);
    await list.getByRole('button', { name: /LOT-124/ }).scrollIntoViewIfNeeded();
    await expect(search).toBeInViewport();
    await search.fill(' twin PEAK ');
    await expect(list.getByRole('button')).toHaveCount(2);
    await list.getByRole('button', { name: /LOT-124/ }).click();
    await expect(trigger).toBeFocused();
    await expect(trigger).toContainText('Twin Peak');
    await expect(page.locator('#adc-strain-select')).toHaveValue('LOT-124');

    await trigger.click();
    await expect(list.locator('[aria-current="true"]')).toBeInViewport();
    await search.fill('nothing here');
    await expect(dialog.getByRole('status')).toContainText('No matches');
    await dialog.getByRole('button', { name: 'Clear search' }).click();
    await expect(search).toBeFocused();
    await expect(list.getByRole('button', { name: /Sample/ })).toHaveCount(123);
    await search.press('Escape');
    await expect(trigger).toBeFocused();
    await expect(page.locator('#adc-strain-select')).toHaveValue('LOT-124');

    await trigger.click();
    await search.fill('lot-123');
    await search.press('ArrowDown');
    await expect(list.getByRole('button', { name: /LOT-123/ })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#adc-strain-select')).toHaveValue('LOT-123');
    await expect(page.locator('#adc-strain-potency')).toContainText(/1,?123 mcg/);
    await page.reload();
    await expect(trigger).toContainText('Twin Peak');
    await expect(page.locator('#adc-strain-select')).toHaveValue('LOT-123');
});
