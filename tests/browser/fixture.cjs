const { test: base, expect, chromium } = require('@playwright/test');

const test = base.extend({
    browser: [async ({}, use) => {
        const browser = process.env.ADC_CDP
            ? await chromium.connectOverCDP(process.env.ADC_CDP, { noDefaults: true })
            : await chromium.launch({ channel: 'chrome' });
        try {
            // Playwright creates and disposes a separate context per test.
            await use(browser);
        } finally {
            // For a remote browser this only disconnects Playwright.
            await browser.close();
        }
    }, { scope: 'worker' }],
    // A module-level beforeEach only runs in the first spec that requires
    // this shared module in a worker. A fixture applies to every test file.
    page: async ({ page, baseURL }, use) => {
        await restrictTraffic(page.context(), baseURL);
        await page.goto(baseURL, { waitUntil: 'domcontentloaded' });
        await expect(page.locator('#adc-weight')).toBeVisible();
        await use(page);
    },
});

async function restrictTraffic(context, baseURL) {
    const origin = new URL(baseURL).origin;
    await context.route('**/*', route => new URL(route.request().url()).origin === origin
        ? route.continue() : route.abort());
}

module.exports = { test, expect, restrictTraffic };
