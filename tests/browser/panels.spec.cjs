const { test, expect, productPicker, chooseProduct } = require('./fixture.cjs');

// The usual calculator fixture has both tabs, so its default can never point
// at a panel omitted by the shortcode. These pages use the opposite default.
for (const [panel, other, product] of [
    ['edibles', 'mushrooms', 'edible'],
    ['mushrooms', 'edibles', 'strain'],
]) {
    test(`BUG-018 only ${panel} stays usable against defaults, query and hash`, async ({ page, baseURL }) => {
        const url = new URL('/?pagename=only-' + panel, baseURL);
        const picker = productPicker(page, product);
        for (const suffix of ['', '&t=' + other[0], '#' + other]) {
            await page.goto(url.href + suffix);
            // The two REST requests finish after the initial HTML is visible.
            await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
            await expect(picker).toBeVisible();
            await expect(page.locator('#adc-calculator [role="tab"]')).toHaveCount(0);
            await expect(page.locator('#adc-content-' + panel)).not.toHaveAttribute('aria-labelledby', 'adc-tab-' + panel);
            await expect(page).toHaveURL(new RegExp('#' + panel + '$'));
        }
        // Change just the fragment on the loaded document, then reload that link.
        const changed = new URL(page.url());
        changed.hash = other;
        await page.goto(changed.href);
        await expect(picker).toBeVisible();
        await page.reload();
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        await chooseProduct(page, product, 'custom');
        await expect(page.locator(`#adc-custom-${product}-wrapper`)).toBeVisible();
    });
}

test('BUG-018 hash wins over query with both tabs and ArrowRight moves focus', async ({ page, baseURL }) => {
    const url = new URL(baseURL);
    url.searchParams.set('t', 'e');
    url.hash = 'mushrooms';
    await page.goto(url.href);
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    const mushrooms = page.getByRole('tab', { name: /Mushrooms/ });
    const edibles = page.getByRole('tab', { name: /Edibles/ });
    await expect(mushrooms).toHaveAttribute('aria-selected', 'true');
    await mushrooms.press('ArrowRight');
    await expect(edibles).toBeFocused();
    await expect(edibles).toHaveAttribute('aria-selected', 'true');
    await expect(page.locator('#adc-edible-select')).toBeVisible();
    await expect(productPicker(page, 'strain')).toBeHidden();
});

test('BUG-020 inline labels name and focus each custom field with the correct units', async ({ page }) => {
    await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
    for (const [tab, product, unit] of [
        ['mushrooms', 'strain', 'mcg/g'],
        ['edibles', 'edible', 'mcg/package'],
    ]) {
        await page.locator('#adc-tab-' + tab).click();
        await chooseProduct(page, product, 'custom');
        const grid = page.locator(`#adc-custom-${product}-wrapper`);
        const fields = ['Psilocybin', 'Psilocin', 'Norpsilocin', 'Baeocystin', 'Norbaeocystin', 'Aeruginascin'];
        if (product === 'edible') fields.push('Pieces/Package');
        for (const field of fields) {
            const name = new RegExp('^' + field + (field === 'Pieces/Package' ? '$' : '.*' + unit), 'i');
            const input = grid.getByRole('spinbutton', { name });
            await expect(input).toHaveCount(1);
            expect(await input.evaluate(el => el.labels.length)).toBe(1);
            await grid.locator('label').filter({ hasText: new RegExp('^' + field, 'i') }).click();
            await expect(input).toBeFocused();
        }
        expect(await grid.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
    }
});
