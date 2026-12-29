const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');

async function exercise() {
    const browser = await chromium.launch({ channel: 'chrome', headless: true });
    const setup = process.argv.includes('--setup');
    const url = 'http://127.0.0.1:18494';
    try {
        const page = await browser.newPage({ viewport: { width: 1440, height: 1024 } });
        await page.route('**/*', route => route.request().url().startsWith(url + '/') ? route.continue() : route.abort());
        await page.goto(url + '/wp-login.php');
        await page.fill('#user_login', 'testadmin');
        await page.fill('#user_pass', process.env.OUTBOX_TEST_PASSWORD);
        await Promise.all([page.waitForURL(/wp-admin/, { timeout: 45000 }), page.click('#wp-submit')]);
        assert.equal(await page.locator('#wc-outbox-admin-css').count(), 0);
        await page.goto(url + '/wp-admin/admin.php?page=wc-outbox-dispatcher');
        const main = page.locator('#wc-outbox');
        await main.waitFor({ timeout: 15000 });
        assert.equal(await page.locator('#wc-outbox-admin-css').count(), 1);
        assert.equal(await main.locator('.wo-states a').count(), 4);
        assert.equal(await main.locator('.wo-btn').first().evaluate(e => getComputedStyle(e).color), 'rgb(2, 119, 168)');
        const capture = async label => {
            if (process.env.OUTBOX_SCREENSHOTS) {
                await main.screenshot({ path: label + '.png' });
            }
        };
        const dead = main.locator('input[type=checkbox]');
        if (setup) {
            assert(await main.locator('.wo-info').innerText().then(t => t.includes('Capture is off')));
            assert.equal(await dead.count(), 0);
            assert.equal(await main.locator('.wo-primary').count(), 0);
            assert.equal(await main.locator('.wo-empty').count(), 1);
            await capture('setup');
            await main.locator('.wo-empty a').click();
            assert.equal(await page.inputValue('#outbox-state'), '');
            console.log('PASS setup guidance, empty view, all events, scoped stylesheet and accent');
            return;
        }
        await capture('queue');
        const denied = await page.evaluate(async () => {
            const bad = await fetch('admin-post.php', {
                method: 'POST',
                body: new URLSearchParams({ action: 'wc_outbox_requeue', 'ids[]': '2', _wpnonce: 'invalid' })
            });
            return bad.status;
        });
        assert.equal(denied, 403);
        const n = await dead.count();
        assert(n > 0);
        await main.locator('summary').first().click();
        const uuid = await main.locator('details[open] code').innerText();
        assert.equal(uuid.length, 36);
        await main.locator('input[type=search]').fill(uuid);
        await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), main.locator('.wo-filter').click()]);
        await main.locator('.wo-queue').waitFor();
        assert.equal(await dead.count(), 1, await main.innerText());
        await main.locator('input[type=search]').fill('bad-id');
        await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), main.locator('.wo-filter').click()]);
        await main.locator('.wo-queue').waitFor();
        assert((await main.locator('.wo-empty').innerText()).includes('Enter an order ID'));
        await Promise.all([page.waitForNavigation({ waitUntil: 'domcontentloaded' }), main.locator('.wo-states a').last().click()]);
        await main.locator('.wo-queue').waitFor();
        assert.equal(await dead.count(), n);
        await dead.first().check();
        await Promise.all([page.waitForURL(/requeued=1/), main.locator('.wo-primary').click()]);
        await main.locator('[role=status]').waitFor();
        assert.equal(await dead.count(), n - 1);
        await page.selectOption('#outbox-state', 'pending');
        await Promise.all([page.waitForURL(/status=pending/), main.locator('.wo-filter').click()]);
        assert.equal(await dead.count(), 0);
        for (const width of [1024, 768, 390, 320]) {
            await page.setViewportSize({ width, height: 844 });
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            if (width === 390) await capture('mobile');
        }
        console.log('PASS scoped CSS, login, UUID, validation, cards, nonce, replay, filters, mobile width');
    } finally {
        await browser.close();
    }
}
exercise().catch(error => { console.error(error); process.exitCode = 1; });
