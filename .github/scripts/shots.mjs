// Screenshots of the plugin on a local WordPress Playground.
// Usage: node shots.mjs <site-url> <out-dir>
import { chromium } from 'playwright';

const [site, out] = process.argv.slice(2);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 });
const errors = [];

await page.goto(`${site}/?rsvp_event=community-code-night`);
await page.getByText('seats left').waitFor({ timeout: 60_000 });
await page.screenshot({ path: `${out}/event.png` });

await page.goto(`${site}/?rsvp_event=accessibility-clinic`);
await page.getByLabel('Name').fill('Sam Taylor');
await page.getByLabel('Email').fill('sam.taylor@example.com');
await page.getByRole('button', { name: 'RSVP' }).click();
await page.waitForLoadState('networkidle');
const notice = await page.locator('.event-rsvp__notice').textContent().catch(() => '');
if (!/wait/i.test(notice ?? '')) errors.push(`expected a waiting-list notice, got: ${notice}`);
await page.screenshot({ path: `${out}/waitlist.png` });

await page.goto(`${site}/wp-admin/edit.php?post_type=rsvp_event`);
await page.waitForLoadState('networkidle');
await page.screenshot({ path: `${out}/admin.png` });

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
