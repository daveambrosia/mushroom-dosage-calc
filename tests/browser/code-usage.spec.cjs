const { test, expect, chooseProduct, restrictTraffic, loginAdmin } = require('./fixture.cjs');

// Keep the temporary administrator login out of failure traces.
test.use({ trace: 'off' });

// IMP-008. Counting on the landing page requires a fresh request even on
// repeat visits. Only the redirect itself used to carry cache instructions.
test('IMP-008 repeated short code opens reach the calculator without a cached landing', async ({ page, baseURL }) => {
    const landing = await page.goto(new URL('/?adc_code=qa-strain', baseURL).href);
    expect(landing.request().redirectedFrom()).not.toBeNull();
    expect(landing.headers()['cache-control'] || '').toContain('no-cache');
    const picker = page.locator('#adc-strain-select');
    await expect(picker).toHaveValue('QA-STRAIN');
    await expect(page.locator('#adc-strain-trigger')).toHaveText('Fixture strain');
    await expect(page.locator('#adc-calculator')).not.toContainText(/QA-STRAIN/i);
    const again = await page.reload();
    expect(again.headers()['cache-control'] || '').toContain('no-cache');
    await expect(picker).toHaveValue('QA-STRAIN');
    const direct = new URL(baseURL);
    direct.searchParams.set('type', 'edible');
    direct.searchParams.set('code', 'qa-edible');
    const printed = await page.goto(direct.href);
    expect(printed.headers()['cache-control'] || '').toContain('no-cache');
    await expect(page.locator('#adc-edible-select')).toHaveValue('QA-EDIBLE');
    await expect(page.locator('#adc-edible-trigger')).toHaveText('Fixture edible');
    await expect(page.locator('#adc-calculator')).not.toContainText(/QA-EDIBLE/i);
});

// Only the disposable loopback site gets a synthetic admin login. Keep the
// visitor's request and the administrator's confirmation in separate contexts.
test('IMP-008 admins see one open per product visit and can sort either catalog', async ({ page, browser, baseURL }, testInfo) => {
    const password = process.env.ADC_TEST_ADMIN_PASSWORD;
    const { origin, hostname } = new URL(baseURL);
    test.skip(!process.env.ADC_TEST_URL || !password || !['127.0.0.1', 'localhost', '[::1]'].includes(hostname),
        'Requires the disposable loopback WordPress admin fixture.');
    const parseCount = text => Number(text.match(/^([\d,]+) opens?$/)[1].replaceAll(',', ''));
    const mobile = testInfo.project.name === 'mobile';
    const context = await browser.newContext({ viewport: page.viewportSize(), isMobile: mobile, hasTouch: mobile });
    try {
        await restrictTraffic(context, baseURL);
        const admin = await context.newPage();
        await loginAdmin(admin, origin, password);
        for (const kind of ['strain', 'edible']) {
            const code = 'QA-' + kind.toUpperCase();
            await admin.goto(origin + '/wp-admin/admin.php?page=dosage-calculator-' + kind + 's');
            const table = admin.locator('.adc-admin .wp-list-table');
            const cells = table.locator('td[data-label="Code"]');
            const cell = cells.filter({ hasText: code });
            await expect(cell).toBeVisible();
            const label = cell.locator('.adc-code-opens');
            await expect(label).toBeVisible();
            const count = async () => parseCount(await label.innerText());
            const before = await count();
            const link = new URL(baseURL);
            link.searchParams.set('type', kind);
            link.searchParams.set('code', code);
            await page.goto(kind === 'strain' ? origin + '/?adc_code=' + code : link.href);
            const picker = page.locator('#adc-' + kind + '-select');
            await expect(picker).toHaveValue(code);
            await admin.reload();
            expect(await count()).toBe(before + 1);
            await page.reload();
            await expect(picker).toHaveValue(code);
            await chooseProduct(page, kind, 'custom');
            await chooseProduct(page, kind, code);
            await admin.getByRole('link', { name: 'Sort by most opens' }).click();
            await expect(admin.getByRole('link', { name: 'Sort by name' })).toBeVisible();
            expect(await count()).toBe(before + 2);
            const totals = (await cells.locator('.adc-code-opens').allInnerTexts()).map(parseCount);
            expect(totals).toEqual([...totals].sort((a, b) => b - a));
            await admin.getByRole('link', { name: 'Sort by name' }).click();
            await expect(admin.getByRole('link', { name: 'Sort by most opens' })).toBeVisible();

            if (!mobile && kind === 'edible') {
                await admin.setViewportSize({ width: 700, height: 900 });
                await expect(table.getByRole('columnheader', { name: 'mcg/piece' })).toBeVisible();
                expect(await cell.locator('code').evaluate(node => node.getClientRects().length)).toBe(1);
            }
        }
    } finally {
        await context.close();
    }
});
