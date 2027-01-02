<div align="center">

# Event RSVP for WordPress

**A WordPress plugin for event RSVPs with capacity, a waiting list that promotes itself, check-in, a block and a REST API. Try it in a real WordPress in your browser.**

<p><a href="https://csjony.github.io/wp-event-rsvp/"><img alt="Open the live demo" src="https://img.shields.io/badge/Live%20demo-open%20it-4338ca?style=for-the-badge"></a></p>

<p><a href="https://github.com/csjony/wp-event-rsvp/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/csjony/wp-event-rsvp/actions/workflows/ci.yml/badge.svg"></a>
<a href="https://github.com/csjony/wp-event-rsvp/actions/workflows/pages.yml"><img alt="Demo site build" src="https://github.com/csjony/wp-event-rsvp/actions/workflows/pages.yml/badge.svg"></a><br>
<img alt="PHP" src="https://img.shields.io/badge/PHP-777BB4?style=flat-square&logo=php&logoColor=white">
<img alt="WordPress" src="https://img.shields.io/badge/WordPress-21759B?style=flat-square&logo=wordpress&logoColor=white">
<img alt="Gutenberg block" src="https://img.shields.io/badge/Gutenberg%20block-3858E9?style=flat-square">
<img alt="PHPUnit" src="https://img.shields.io/badge/PHPUnit-3C9CD7?style=flat-square">
<img alt="MySQL" src="https://img.shields.io/badge/MySQL-4479A1?style=flat-square&logo=mysql&logoColor=white">
<img alt="license MIT" src="https://img.shields.io/badge/license%20MIT-64748b?style=flat-square"></p>

</div>

> Portfolio project, built with AI-assisted engineering.

![Event RSVP walkthrough: choosing an event, a reserved seat, checking people in at the door, then the same in the real WordPress](docs/walkthrough.gif)

The demo opens at once: reply to an event as a guest, then run the door as the organiser. One more click starts a real WordPress in your browser with this plugin and the same events.

## For reviewers

**What it shows, in 30 seconds**

- WordPress done to the platform's standards: a custom post type, a block and a shortcode, nonce-checked forms, capability checks and escaped output.
- Concurrency in PHP: a per-event lock so two people can't take the last seat, tested by twelve processes asking for three seats at the same moment, and a waiting list that promotes itself when someone cancels.
- A REST API with permission callbacks, and an .ics download for calendars.
- Privacy: WordPress's own export and erase requests cover the guest list, and it is deleted with the event.
- PHPUnit tests on the WordPress test suite.

**Code worth reading**

| File | Why |
| --- | --- |
| [`includes/class-rsvp-service.php`](includes/class-rsvp-service.php#L40) | Replying, capacity, the waiting list and the per-event lock |
| [`includes/class-rest-controller.php`](includes/class-rest-controller.php) | The REST routes and their permission checks |
| [`includes/class-form.php`](includes/class-form.php) | The form: nonces, validation and escaping |
| [`includes/class-calendar.php`](includes/class-calendar.php) | Add to calendar: the .ics file and a Google Calendar link |
| [`includes/class-reply.php`](includes/class-reply.php) | What a visitor's reply goes through: limits, repeats, the email |
| [`tests/ConcurrencyTest.php`](tests/ConcurrencyTest.php), [`RepliesTest.php`](tests/RepliesTest.php) | The last seats asked for at once, and what can go wrong around a reply |

## Live demo

**[Open the demo](https://csjony.github.io/wp-event-rsvp/)**. A made-up meetup group has three events: talks tonight with people arriving, a code night with seats left, and a six-seat clinic that is full. Reserve a seat, find yourself on the organiser's list, check people in, or cancel someone and see who moves up from the waiting list.

That first page is a quick copy that follows the plugin's rules in JavaScript, and every build checks its seat counts against the real plugin. Its two WordPress buttons start [WordPress Playground](https://wordpress.org/playground/) with the plugin itself, signed in as the organiser, so the editor, the attendee screen and the CSV export work too.

| A guest's view | The organiser at the door |
|---|---|
| [![An event in the real WordPress: cover picture, date, seats left and the reply form](https://csjony.github.io/wp-event-rsvp/shots/event.png)](https://csjony.github.io/wp-event-rsvp/) | [![The attendee screen in the WordPress dashboard with seats taken, arrivals and check-in buttons](https://csjony.github.io/wp-event-rsvp/shots/attendees.png)](https://csjony.github.io/wp-event-rsvp/) |

The plugin uses MySQL named locks for seat counting and skips them on SQLite (which Playground uses), where writes are already serialised.

## For guests

- **An event card, not just a form**: a calendar-style date, the time in the site's time zone, the place, **Add to calendar** (an RFC 5545 `.ics` file) and **Google Calendar** links, and a seats bar ("6 of 24 seats left" or "Full, with 4 people on the waiting list").
- **The form says what will happen**: "Reserve my seat" or "Join the waiting list", a "Coming with" picker for guests, and an optional note for the organisers (access needs, dietary requirements).
- **Clear outcomes**: "You're in!" or "You're number 3 on the waiting list", and an email with the details, a calendar link and a cancel link. Opening that link only asks; the button cancels, because mail scanners open every link in a message. When a seat opens, the next person who fits is confirmed and emailed.
- **Lost the email?** Replying again sends it once more with a new link, and the first reply stands.
- Theme-friendly CSS: it takes the theme's fonts and colours, works on light and dark themes, and exposes custom properties for a brand colour.

## For organisers

- **Events → Attendees**: pick an event and see seats taken, the waiting list, how many people have checked in (counting guests) and cancellations at a glance; filter by Going, Checked in, Waiting list or Cancelled; search by name or email.
- **At the door**: one click checks someone in (with undo). Row actions confirm someone from the waiting list (even over the limit, for a bigger room) or cancel an RSVP, which emails them and moves the next people up. Once the event has started nobody is moved up by itself.
- **The events list** shows when each event starts and a seats bar with the waiting count; the **dashboard** gets an "Upcoming events" widget.
- **The editor box** uses a date-time picker on the site's own clock, a length (for calendar files), seats and location; adding seats confirms people from the waiting list.
- **CSV export** with notes and check-in times, safe to open in a spreadsheet, accents included.
- **Personal data**: guests are part of WordPress's **Export Personal Data** and **Erase Personal Data** tools, there is suggested text for the privacy policy, and deleting an event for good deletes its guest list.

## What it shows

- **WordPress the way core does it.** A custom post type with registered meta, a custom table created with `dbDelta` and versioned upgrades (version 2 added notes and check-in times to existing tables), a dynamic block (`block.json` with a style, server-side render, no build step), a shortcode, an admin screen and dashboard widget, `admin-post.php` handlers, REST routes with argument schemas, i18n with plurals throughout, and an `uninstall.php` that cleans up.
- **No overbooking.** Seats are counted under a per-event MySQL lock (`GET_LOCK`), so two people can't take the last seat at the same moment; without the lock the concurrency test confirms all twelve people for three seats. Emails go out after the lock is released, so a slow mail server doesn't hold up other guests. Over capacity, responses go on a waiting list; a cancellation confirms the next people who fit, including a smaller party further down.
- **Security.** Nonces on every form and admin action (each attendee button is its own POST form), capability checks (`edit_post`) on organiser data and actions, everything printed through `esc_html`/`esc_attr`/`esc_url`, every query through `$wpdb->prepare`, a honeypot for bots, cancel tokens stored as SHA-256 hashes and only ever sent by email, at most 30 replies from one network address in ten minutes, drafts and password-protected events kept out of the form, the calendar file and the API, iCalendar text escaped and folded per RFC 5545, and CSV cells that start with `=`, `+`, `-` or `@` neutralised so spreadsheets don't run them as formulas.
- **Tests on real WordPress.** 42 PHPUnit integration tests run against WordPress 7.2 and MySQL 8.4 with the official WordPress test library: capacity, waiting-list order and positions, organiser confirm and cancel, check-in, the calendar file, emails, the attendee screen and its permissions, REST permissions, the nonce check, the block, CSV escaping, personal data requests and replies that arrive at once. The demo build also clicks through the site with Playwright and fails if a step doesn't work.
- **WordPress Coding Standards** (WPCS 3) clean, checked in CI on PHP 8.3 and 8.4 (PHPUnit 12 needs 8.3). A separate job runs the plugin on the oldest versions it supports, WordPress 6.6 and PHP 8.1. CI also builds the installable plugin zip.

## Use it

1. Download the zip from the latest CI run (or zip `wp-event-rsvp.php`, `uninstall.php`, `readme.txt`, `includes/`, `blocks/` and `assets/` into an `event-rsvp` folder) and upload it under **Plugins → Add New → Upload**.
2. Add an **Event**, fill in **Event details** (start time, length, seats, location) and publish.
3. Add the **RSVP form** block to the event, or `[event_rsvp event="123"]` anywhere.

## REST API

| Method | Path | Who |
|---|---|---|
| GET | `/wp-json/event-rsvp/v1/events/{id}/summary` | anyone: seats, taken, remaining, waiting |
| POST | `/wp-json/event-rsvp/v1/events/{id}/responses` | anyone: `name`, `email`, `guests`, `note`; answers `status`, `emailed` and, on the waiting list, `position` |
| GET | `/wp-json/event-rsvp/v1/events/{id}/responses` | people who can edit the event |
| POST | `/wp-json/event-rsvp/v1/events/{id}/responses/{response}/check-in` | people who can edit the event: `checked_in` true or false, for a door app |

The summary also has `checked_in` (people, counting guests) and `cancelled`. Anyone can download an event's calendar file at `/wp-admin/admin-post.php?action=event_rsvp_ics&event_id={id}`.

Hooks: `event_rsvp_recorded`, `event_rsvp_promoted` and `event_rsvp_cancelled_by_organiser` fire after a response is saved, moved up or cancelled by an organiser, for custom emails or integrations. `event_rsvp_replies_per_address` changes the limit of 30 replies in ten minutes (0 turns it off).

**Behind a proxy or CDN** every visitor can look like one address. If your web server doesn't already restore the real one, return it from the `event_rsvp_visitor_address` filter, or raise the limit.

## Known limits

- A repeat reply gets the guest's existing answer, not "already registered". On a full event that answer can still differ from a stranger's, so someone who tries an address there may learn that it is on the list.
- Changing the date or place doesn't email the guests.

## Develop

Needs PHP 8.1+, Composer and MySQL 8.

```bash
composer install
docker run -d -p 3306:3306 -e MYSQL_ROOT_PASSWORD=root -e MYSQL_DATABASE=wordpress_test mysql:8.4
vendor/bin/phpunit      # database settings: WP_DB_HOST, WP_DB_USER, WP_DB_PASSWORD, WP_DB_NAME
vendor/bin/phpcs
```

## Layout

```
wp-event-rsvp.php                plugin header and hooks
includes/class-schema.php        the responses table
includes/class-event-post-type.php
includes/class-rsvp-service.php  capacity, waiting list, cancellation
includes/class-form.php          the event card: shortcode, block render, form handlers
includes/class-calendar.php      .ics files and Google Calendar links
includes/class-reply.php         a visitor's reply: limits, repeats, the email
includes/class-notifications.php confirmation, waiting-list, "a seat opened" and cancelled emails
includes/class-privacy.php       export and erase personal data, privacy policy text
includes/class-rest-controller.php
includes/class-admin.php         editor box, events list columns, dashboard widget, CSV export
includes/class-attendees-page.php Events → Attendees: filters, check-in, confirm, cancel
blocks/rsvp-form/                block.json, the editor script and the card's styles
assets/admin.css                 admin styles
tests/                           WordPress integration tests
demo/                            the demo page, its events and the small theme the demo site wears
```
