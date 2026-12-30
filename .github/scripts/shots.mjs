// Clicks through the real plugin on a local WordPress Playground, the way a guest and an
// organiser would, then through the demo page's quick copy, whose counts must match it.
// Usage: node shots.mjs <wordpress-url> <page-url> <out-dir>
import AxeBuilder from '@axe-core/playwright';
import { chromium } from 'playwright';

const [site, demo, out] = process.argv.slice(2);
const browser = await chromium.launch();
const errors = [];
const open = async (viewport, name) => {
  const page = await (await browser.newContext({ viewport, reducedMotion: 'reduce' })).newPage();
  page.on('pageerror', (e) => errors.push(`${name}: page error: ${e.message}`));
  return page;
};
const expect = async (locator, what) => {
  if (!(await locator.count())) errors.push(`missing: ${what} on ${locator.page().url()}`);
};
const check = async (page, name) => {
  if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)) errors.push(`${name}: the page scrolls sideways`);
  const { violations } = await new AxeBuilder({ page }).exclude('#wpadminbar').analyze();
  errors.push(...violations.map((v) => `${name}: ${v.id} on ${v.nodes[0].target}`));
};

const page = await open({ width: 1280, height: 900 }, 'wordpress');
const shot = async (name) => {
  await page.waitForTimeout(800); // WordPress fades from one page to the next.
  await page.screenshot({ path: `${out}/${name}.png` });
};

// The seat counts of the untouched demo, from the plugin's REST API.
const events = await (await page.request.get(`${site}/?rest_route=/wp/v2/rsvp_event`)).json();
const real = {};
for (const e of events) {
  const { open: _, ...counts } = await (await page.request.get(`${site}/?rest_route=/event-rsvp/v1/events/${e.id}/summary`)).json();
  real[e.slug] = counts;
}
if (events.length !== 3) errors.push(`expected three events, got ${events.length}`);

// The programme and a guest's RSVP with a friend.
await page.goto(`${site}/`);
await page.locator('.programme__card').first().waitFor({ timeout: 60_000 });
await check(page, 'programme');
await shot('programme');
await page.getByRole('link', { name: /Community Code Night/ }).click();
await page.locator('.event-rsvp').waitFor();
await check(page, 'event');
await shot('event');
await page.getByLabel('Name').fill('Sam Taylor');
await page.getByLabel('Email').fill('sam.taylor@example.com');
await page.getByLabel('Coming with').selectOption('1');
await page.getByLabel(/Anything the organisers/).fill('Bringing a colleague who is new to WordPress.');
await page.getByRole('button', { name: 'Reserve my seat' }).click();
await page.locator('.event-rsvp__notice.is-success').waitFor();
await page.evaluate(() => scrollTo(0, 0));
await shot('confirmed');

// The full clinic: the reply goes on the waiting list with a place in line.
await page.goto(`${site}/?rsvp_event=accessibility-clinic`);
await page.getByLabel('Name').fill('Sam Taylor');
await page.getByLabel('Email').fill('sam.taylor@example.com');
await page.getByRole('button', { name: 'Join the waiting list' }).click();
await page.locator('.event-rsvp__notice').waitFor();
const notice = (await page.locator('.event-rsvp__notice').textContent()) ?? '';
if (!/number \d+ on the waiting list/.test(notice)) errors.push(`expected a place in line, got: ${notice}`);
await page.evaluate(() => scrollTo(0, 0));
await shot('waitlist');

// The calendar file is valid iCalendar.
const ics = await (await page.request.get(`${site}/wp-admin/admin-post.php?action=event_rsvp_ics&event_id=${await page.locator('input[name=event_id]').first().inputValue().catch(() => '0')}`)).text();
if (!ics.startsWith('BEGIN:VCALENDAR')) errors.push(`calendar file: ${ics.slice(0, 200)}`);

// An organiser: tonight's attendee list, checking someone in at the door.
const attendees = `${site}/wp-admin/edit.php?post_type=rsvp_event&page=event-rsvp-attendees`;
await page.goto(attendees);
await page.locator('.rsvp-cards').waitFor();
await page.getByRole('button', { name: 'Check in' }).first().click();
await page.locator('.notice-success').waitFor();
await shot('attendees');

// The same list on the organiser's phone, at the door.
await page.setViewportSize({ width: 390, height: 844 });
await page.evaluate(() => document.querySelector('.rsvp-table').scrollIntoView());
await shot('attendees-phone');
const cut = await page.locator('.rsvp-table').evaluate((t) => t.scrollWidth - t.clientWidth);
if (cut > 1) errors.push(`attendee list is ${cut}px too wide on a phone`);
await page.setViewportSize({ width: 1280, height: 900 });

const clinic = await page.locator('#rsvp-event option', { hasText: 'Accessibility' }).getAttribute('value');
await page.goto(`${attendees}&event_id=${clinic}&status=waitlisted`);
await page.locator('.rsvp-table').waitFor();
await shot('waiting-list');

await page.goto(`${site}/wp-admin/edit.php?post_type=rsvp_event`);
await page.waitForLoadState('networkidle');
await expect(page.locator('.rsvp-meter'), 'seats bars in the events list');
await shot('admin');

await page.goto(`${site}/wp-admin/`);
await page.locator('#event_rsvp_upcoming').waitFor();
await page.locator('#event_rsvp_upcoming').screenshot({ path: `${out}/dashboard.png` });

// The demo page: same counts, a reply, the organiser's list, a full event.
for (const [name, viewport] of [['desktop', { width: 1440, height: 900 }], ['phone', { width: 390, height: 844 }]]) {
  const p = await open(viewport, name);
  p.on('console', (m) => m.type() === 'error' && errors.push(`${name}: ${m.text()}`));
  await p.goto(demo);
  await p.waitForFunction(() => document.body.dataset.ready);
  const copy = await p.evaluate(() => window.demoCounts());
  for (const slug of new Set([...Object.keys(real), ...Object.keys(copy)])) {
    const sorted = (o) => JSON.stringify(Object.entries(o ?? {}).sort());
    if (sorted(copy[slug]) !== sorted(real[slug])) errors.push(`${slug}: the copy counts ${sorted(copy[slug])}, the plugin ${sorted(real[slug])}`);
  }
  await p.waitForTimeout(300);
  await check(p, name);
  await p.screenshot({ path: `${out}/${name}.png` });
  await p.getByLabel('Name').fill('Sam Taylor');
  await p.getByLabel('Email').fill('sam.taylor@example.com');
  await p.getByLabel('Coming with').selectOption('1');
  await p.getByRole('button', { name: 'Reserve my seat' }).click();
  await p.locator('.event-rsvp__notice.is-success').waitFor();
  await p.screenshot({ path: `${out}/${name}-in.png` });
  await p.getByRole('button', { name: "See it on the organiser's list" }).click();
  await p.locator('.people .is-new').waitFor();
  await p.getByRole('button', { name: /Lightning Talks/ }).click();
  await p.getByRole('button', { name: /^Check in/ }).first().click();
  await expect(p.locator('.said'), 'a word that someone is in');
  await check(p, `${name} door`);
  await p.screenshot({ path: `${out}/${name}-door.png` });
  await p.getByRole('button', { name: /Accessibility Clinic/ }).click();
  await p.getByRole('button', { name: /^Cancel/ }).first().click();
  if (!/moved up from the waiting list/.test(await p.locator('.said').textContent())) errors.push(`${name}: nobody moved up after a cancellation`);
  await p.getByRole('button', { name: "I'm a guest" }).click();
  await p.screenshot({ path: `${out}/${name}-full.png` });
}

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
