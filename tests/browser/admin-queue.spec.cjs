const { test, expect } = require('./fixture.cjs');

// The public browser suite has no moderator credentials. Exercise the actual
// admin search script on the same paired row and card markup as wp-admin.
test('IMP-007 searching a batch filters both queue layouts and clearing restores them', async ({ page, baseURL }) => {
    const items = ['Lot1', 'Lot2', 'Lot3', 'Lot4', 'Lot5'];
    const rows = items.map(batch => `<tr><td data-label="Name"><input type="checkbox" checked
        name="submission_ids[]" value="${batch}">QR product · Batch: ${batch}</td></tr>`).join('');
    const cards = items.map(batch => `<div class="adc-submission-card">QR product · Batch: ${batch}</div>`).join('');
    await page.setContent(`<main class="adc-admin"><form id="adc-submissions-form">
        <button type="submit">Apply</button>
        <table id="adc-submissions-table" class="wp-list-table"><tbody>${rows}</tbody></table>
        <div class="adc-mobile-cards">${cards}</div></form></main>`);
    await page.addStyleTag({ path: 'admin/css/admin.css' });
    await page.addScriptTag({ url: new URL('/wp-includes/js/jquery/jquery.min.js', baseURL).href });
    await page.addScriptTag({ path: 'admin/js/admin.js' });
    const shown = page.locator('#adc-submissions-table tr:visible, .adc-submission-card:visible');
    await expect(shown).toHaveCount(5);
    const search = page.getByRole('searchbox');
    await search.fill('lot2');
    await expect(page.locator('.adc-search-count')).toHaveText('1 of 5 shown');
    await expect(shown).toHaveCount(1);
    await expect(shown).toContainText('Lot2');
    const selected = () => page.locator('form').evaluate(form => new FormData(form).getAll('submission_ids[]'));
    expect(await selected()).toEqual(['Lot2']);
    const bulkForm = page.locator('#adc-submissions-form');
    await bulkForm.evaluate(form => form.addEventListener('submit', event => {
        event.preventDefault();
        form.dataset.applied = 'yes';
    }));
    await search.press('Enter');
    expect(await bulkForm.getAttribute('data-applied')).toBeNull();
    await search.fill('absent');
    await expect(shown).toHaveCount(0);
    expect(await selected()).toEqual([]);
    await search.clear();
    await expect(shown).toHaveCount(5);
    expect(await selected()).toEqual(items);
});
