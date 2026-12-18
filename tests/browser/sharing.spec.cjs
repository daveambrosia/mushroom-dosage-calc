const { test, expect, restrictTraffic } = require('./fixture.cjs');

// Keep the OS clipboard and real share sheet untouched. Follow the exact link
// copied by a real click in a different browser context.
async function copyShare(page, product) {
    await page.evaluate(() => Object.defineProperty(navigator, 'clipboard', {
        value: { writeText: async value => { window.copiedLink = value; } },
    }));
    const card = page.locator('#adc-' + product + '-results .adc-result-card').first();
    const toggle = card.locator('.adc-level-collapse-btn');
    if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
    await card.locator('.adc-share-btn').click();
    await page.locator('.adc-copy-link-btn').click();
    return new URL(await page.evaluate(() => window.copiedLink));
}

async function recipient(browser, baseURL, sender, url, check) {
    const context = await browser.newContext({ viewport: sender.viewportSize() });
    try {
        await restrictTraffic(context, baseURL);
        const page = await context.newPage();
        await page.goto(url.href);
        await check(page);
    } finally {
        await context.close();
    }
}

function withShare(base, data) {
    const url = new URL(base);
    url.searchParams.set('share', Buffer.from(encodeURIComponent(JSON.stringify(data))).toString('base64'));
    return url;
}

for (const [type, item] of [['mushroom', 'strain'], ['edible', 'edible']]) {
    test('BUG-005 inline ' + item + ' values cannot be replaced by recipient state', async ({ page, browser, baseURL }) => {
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        if (item === 'edible') await page.locator('#adc-tab-edibles').click();
        await page.locator('#adc-' + item + '-select').selectOption('custom');
        const fields = page.locator('#adc-custom-' + item + '-wrapper');
        await fields.locator('[data-compound="psilocybin"]').fill('5000');
        if (item === 'edible') await fields.locator('[data-field="piecesPerPackage"]').fill('5');
        const results = page.locator('#adc-' + type + '-results');
        await expect(results.locator('.adc-result-card')).toHaveCount(5);
        await expect(results.locator('[data-share]')).toHaveCount(0);
        await expect(results).toContainText(/sharing.*unavailable/i);
        const legacy = withShare(baseURL, { type, [item + 'Id']: 'custom', [item + 'Data']: null });
        for (const conflict of [false, true]) {
            await recipient(browser, baseURL, page, new URL(baseURL), async target => {
                if (conflict) {
                    await target.evaluate(key => localStorage.setItem(key,
                        JSON.stringify({ psilocybin: 9000, piecesPerPackage: 3 })), 'adc-custom-' + item + '-inline');
                }
                await target.goto(legacy.href);
                await expect(target.locator('#adc-dialog')).toContainText(/shared product/i);
                await expect(target.locator('#adc-close-share-popup')).toHaveCount(0);
                await expect(target.locator('#adc-' + type + '-results .adc-result-card')).toHaveCount(0);
            });
        }
    });

    test('BUG-005 ' + item + ' preset survives link transfer without leaking query data', async ({ page, browser, baseURL }) => {
        const url = new URL(baseURL);
        url.searchParams.set('private', 'do-not-copy');
        await page.goto(url.href);
        await page.locator('#adc-tab-' + type + 's').click();
        const id = 'QA-' + item.toUpperCase();
        await page.locator('#adc-' + item + '-select').selectOption(id);
        const link = await copyShare(page, type);
        expect(link.searchParams.has('private')).toBe(false);
        expect(link.searchParams.get('page_id')).toBe(url.searchParams.get('page_id'));
        await recipient(browser, baseURL, page, link, async target => {
            await target.locator('#adc-close-share-popup').click();
            await expect(target.locator('#adc-' + item + '-select')).toHaveValue(id);
            await expect(target.locator('#adc-' + type + '-results .adc-result-card')).toHaveCount(5);
            await target.reload();
            await expect(target.locator('#adc-' + item + '-select')).toHaveValue(id);
        });
    });

    test('BUG-005 ' + item + ' accepts 100000 and refuses 200000 without clamping', async ({ page, browser, baseURL }) => {
        for (const potency of [100000, 200000]) {
            const data = { type, [item + 'Id']: 'user-10', [item + 'Data']: {
                name: 'Limit', psilocybin: potency, piecesPerPackage: 2,
            } };
            await recipient(browser, baseURL, page, withShare(baseURL, data), async target => {
                if (potency === 100000) {
                    await target.locator('#adc-close-share-popup').click();
                    const link = await copyShare(target, type);
                    const encoded = link.searchParams.get('share');
                    const json = JSON.parse(decodeURIComponent(Buffer.from(encoded, 'base64').toString()));
                    expect(json[item + 'Data'].psilocybin).toBe(potency);
                } else {
                    await expect(target.locator('#adc-dialog')).toContainText(/shared product/i);
                    await expect(target.locator('#adc-close-share-popup')).toHaveCount(0);
                }
            });
        }
    });
}

test('BUG-005 over-limit edible scan remains usable without a lossy share', async ({ page, baseURL }) => {
    const link = new URL(baseURL);
    link.searchParams.set('d', 't_e~n_Boundary~tm_400~pp_2~pb_200000');
    await page.goto(link.href);
    await expect(page.locator('#adc-edible-results .adc-result-card')).toHaveCount(5);
    await expect(page.locator('#adc-edible-results [data-share]')).toHaveCount(0);
    await expect(page.locator('#adc-edible-results')).toContainText(/sharing.*unavailable/i);
});

// A real sender can have the same local key as an unrelated recipient entry.
// Exercise the editor, popup and storage together, including per-piece rounding.
for (const [type, item] of [['mushroom', 'strain'], ['edible', 'edible']]) {
    test('BUG-005 saved ' + item + ' shares exact potency across conflicting records and reload', async ({ page, browser, baseURL }) => {
        const edible = item === 'edible';
        const key = 'adc-custom-' + item + 's';
        const picker = '#adc-' + item + '-select';
        const output = '#adc-' + type + '-results .adc-level-mcg-inline';
        await expect(page.locator('#adc-weight')).toHaveValue(/\d/);
        if (edible) await page.locator('#adc-tab-edibles').click();
        await page.locator('[data-action="open-' + item + '-modal"]').click();
        const editor = page.locator('#adc-' + item + '-modal');
        await editor.getByLabel(edible ? 'Product Name' : 'Strain Name').fill('Sender');
        if (edible) await editor.getByLabel('Pieces per Package').fill('10');
        await editor.getByLabel('Psilocybin', { exact: true }).fill(edible ? '10000' : '5000');
        await editor.getByLabel('Psilocin', { exact: true }).fill(edible ? '16' : '2');
        await editor.getByRole('button', { name: 'Save', exact: true }).click();
        const id = await page.locator(picker).inputValue();
        expect(id).toMatch(/^user-/);
        await expect(page.locator(output)).toHaveCount(5);
        const ranges = await page.locator(output).allTextContents();
        const link = await copyShare(page, type);
        const payload = JSON.parse(decodeURIComponent(Buffer.from(link.searchParams.get('share'), 'base64').toString()));
        expect(payload[item + 'Data']).toMatchObject({ name: 'Sender', psilocybin: edible ? 1000 : 5000, psilocin: 2 });
        if (edible) expect(payload.edibleData.piecesPerPackage).toBe(10);
        for (const conflict of [false, true]) {
            await recipient(browser, baseURL, page, new URL(baseURL), async target => {
                const local = { name: 'Unrelated', psilocybin: 700, piecesPerPackage: 3 };
                if (conflict) await target.evaluate(({ key, id, local }) =>
                    localStorage.setItem(key, JSON.stringify({ [id]: local })), { key, id, local });
                await target.goto(link.href);
                await target.locator('#adc-close-share-popup').click();
                await expect(target.locator(picker)).toHaveValue(/^shared-/);
                await expect(target.locator(output)).toHaveText(ranges);
                const sharedId = await target.locator(picker).inputValue();
                const saved = await target.evaluate(key => JSON.parse(localStorage.getItem(key)), key);
                expect(saved[sharedId]).toEqual(payload[item + 'Data']);
                if (conflict) expect(saved[id]).toEqual(local);
                await target.reload();
                await expect(target.locator(picker)).toHaveValue(sharedId);
                await expect(target.locator(output)).toHaveText(ranges);
            });
        }
    });
}
