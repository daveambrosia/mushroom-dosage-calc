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

// WordPress focuses the username on a timer. Wait for it before typing so
// the mobile viewport cannot move the submit button during the login click.
async function loginAdmin(page, origin, password) {
    if (!['127.0.0.1', 'localhost', '[::1]'].includes(new URL(origin).hostname)) {
        throw new Error('Disposable loopback sites only');
    }
    await page.goto(origin + '/wp-login.php');
    const username = page.locator('#user_login');
    await expect(username).toBeFocused();
    await username.fill(process.env.ADC_TEST_ADMIN_USER || 'runner');
    await page.locator('#user_pass').fill(password);
    await page.locator('#user_pass').press('Enter');
    await page.waitForURL(origin + '/wp-admin/**');
}

function productPicker(page, kind) {
    return page.locator(kind === 'strain' ? '#adc-strain-trigger' : '#adc-edible-select');
}

async function chooseProduct(page, kind, value) {
    const picker = productPicker(page, kind);
    if (kind === 'edible') return picker.selectOption(value);
    await picker.click();
    await page.locator(`#adc-strain-picker button[value="${value}"]`).click();
}

module.exports = { test, expect, productPicker, chooseProduct, restrictTraffic, loginAdmin };
