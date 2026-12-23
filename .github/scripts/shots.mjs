// Screenshots of the plugin on a local WordPress Playground, clicking through
// it the way a guest and an organiser would.
// Usage: node shots.mjs <site-url> <out-dir>
import { chromium } from 'playwright';

const [site, out] = process.argv.slice(2);
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 });
const errors = [];
page.on('pageerror', (e) => errors.push(`page error: ${e.message}`));
const expect = async (locator, what) => {
  if (!(await locator.count())) errors.push(`missing: ${what} on ${page.url()}`);
};

// A guest: the event card, then an RSVP with a guest.
await page.goto(`${site}/?rsvp_event=community-code-night`);
const card = page.locator('.event-rsvp');
await card.waitFor({ timeout: 60_000 });
await card.scrollIntoViewIfNeeded();
await page.evaluate(() => window.scrollBy(0, -120));
await page.screenshot({ path: `${out}/event.png` });

await page.getByLabel('Name').fill('Sam Taylor');
await page.getByLabel('Email').fill('sam.taylor@example.com');
await page.getByLabel('Coming with').selectOption('1');
await page.getByLabel(/Anything the organisers/).fill('Bringing a colleague who is new to WordPress.');
await page.getByRole('button', { name: 'Reserve my seat' }).click();
await page.locator('.event-rsvp__notice').waitFor();
await expect(page.locator('.event-rsvp__notice.is-success'), 'confirmation notice');
await page.locator('.event-rsvp').scrollIntoViewIfNeeded();
await page.evaluate(() => window.scrollBy(0, -120));
await page.screenshot({ path: `${out}/confirmed.png` });

// The full clinic: the reply goes on the waiting list with a place in line.
await page.goto(`${site}/?rsvp_event=accessibility-clinic`);
await expect(page.getByRole('button', { name: 'Join the waiting list' }), 'waiting-list button');
await page.getByLabel('Name').fill('Sam Taylor');
await page.getByLabel('Email').fill('sam.taylor@example.com');
await page.getByRole('button', { name: 'Join the waiting list' }).click();
await page.locator('.event-rsvp__notice').waitFor();
const notice = (await page.locator('.event-rsvp__notice').textContent()) ?? '';
if (!/number \d+ on the waiting list/.test(notice)) errors.push(`expected a place in line, got: ${notice}`);
await page.locator('.event-rsvp').scrollIntoViewIfNeeded();
await page.evaluate(() => window.scrollBy(0, -120));
await page.screenshot({ path: `${out}/waitlist.png` });

// The calendar file is valid iCalendar.
const ics = await page.request.get(`${site}/wp-admin/admin-post.php?action=event_rsvp_ics&event_id=${await page.locator('input[name=event_id]').first().inputValue().catch(() => '0')}`);
const icsText = await ics.text();
if (!icsText.startsWith('BEGIN:VCALENDAR')) errors.push(`calendar file: ${icsText.slice(0, 200)}`);

// An organiser: tonight's attendee list, checking someone in at the door.
await page.goto(`${site}/wp-admin/edit.php?post_type=rsvp_event&page=event-rsvp-attendees`);
await page.locator('.rsvp-cards').waitFor();
await page.getByRole('button', { name: 'Check in' }).first().click();
await page.locator('.notice-success').waitFor();
await page.screenshot({ path: `${out}/attendees.png` });

await page.goto(`${site}/wp-admin/edit.php?post_type=rsvp_event&page=event-rsvp-attendees&event_id=${await page.evaluate(() => {
  const o = [...document.querySelectorAll('#rsvp-event option')].find((x) => x.textContent.includes('Accessibility'));
  return o ? o.value : '';
})}&status=waitlisted`);
await page.locator('.rsvp-table').waitFor();
await page.screenshot({ path: `${out}/waiting-list.png` });

await page.goto(`${site}/wp-admin/edit.php?post_type=rsvp_event`);
await page.waitForLoadState('networkidle');
await expect(page.locator('.rsvp-meter'), 'seats bars in the events list');
await page.screenshot({ path: `${out}/admin.png` });

await page.goto(`${site}/wp-admin/`);
const widget = page.locator('#event_rsvp_upcoming');
await widget.waitFor();
await widget.screenshot({ path: `${out}/dashboard.png` });

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
