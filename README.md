# wp-event-rsvp

A WordPress plugin for event RSVPs: seat limits, a waiting list that moves up when people cancel, an "RSVP form" block and `[event_rsvp]` shortcode, email confirmations with a cancel link, a REST API, and CSV export for organisers.

> Portfolio project, built with AI-assisted engineering.

## Live demo

**[Try it in WordPress Playground](https://csjony.github.io/wp-event-rsvp/)**: a real WordPress running in your browser with this plugin and two seeded events, one with seats left and one already full, so new replies go on the waiting list. You're signed in as the organiser, so the dashboard and CSV export work too.

[![An event page with the RSVP block](https://csjony.github.io/wp-event-rsvp/shots/event.png)](https://csjony.github.io/wp-event-rsvp/)

The plugin uses MySQL named locks for seat counting and skips them on SQLite (which Playground uses), where writes are already serialised.

## What it shows

- **WordPress the way core does it.** A custom post type with registered meta, a custom table created with `dbDelta` and versioned upgrades, a dynamic block (`block.json`, server-side render, no build step), a shortcode, `admin-post.php` handlers, REST routes with argument schemas, an admin meta box and list column, i18n throughout, and an `uninstall.php` that cleans up.
- **No overbooking.** Seats are counted under a per-event MySQL lock (`GET_LOCK`), so two people can't take the last seat at the same moment. Over capacity, responses go on a waiting list; a cancellation confirms the next people who fit, including a smaller party further down.
- **Security.** Nonces on every form and admin action, capability checks (`edit_post`) on organiser data, everything printed through `esc_html`/`esc_attr`/`esc_url`, every query through `$wpdb->prepare`, a honeypot for bots, cancel tokens stored as SHA-256 hashes and only ever sent by email, and CSV cells that start with `=`, `+`, `-` or `@` neutralised so spreadsheets don't run them as formulas.
- **Tests on real WordPress.** 15 PHPUnit integration tests run against WordPress 7.2 and MySQL 8.4 with the official WordPress test library: capacity and waiting list, cancellation, duplicate and closed-event rules, REST permissions, the nonce check, the block, emails and CSV escaping.
- **WordPress Coding Standards** (WPCS 3) clean, checked in CI on PHP 8.3 and 8.4 (PHPUnit 12 needs 8.3; the plugin itself runs on 8.1+). CI also builds the installable plugin zip.

## Use it

1. Download the zip from the latest CI run (or zip `wp-event-rsvp.php`, `uninstall.php`, `readme.txt`, `includes/` and `blocks/` into an `event-rsvp` folder) and upload it under **Plugins → Add New → Upload**.
2. Add an **Event**, fill in **Event details** (start time in UTC, seats, location) and publish.
3. Add the **RSVP form** block to the event, or `[event_rsvp event="123"]` anywhere.

## REST API

| Method | Path | Who |
|---|---|---|
| GET | `/wp-json/event-rsvp/v1/events/{id}/summary` | anyone: seats, taken, remaining, waiting |
| POST | `/wp-json/event-rsvp/v1/events/{id}/responses` | anyone: `name`, `email`, `guests` |
| GET | `/wp-json/event-rsvp/v1/events/{id}/responses` | people who can edit the event |

Hooks: `event_rsvp_recorded` and `event_rsvp_promoted` fire after a response is saved or moved up, for custom emails or integrations.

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
includes/class-form.php          shortcode, block render, form handlers, emails
includes/class-rest-controller.php
includes/class-admin.php         meta box, list column, CSV export
blocks/rsvp-form/                block.json and the editor script
tests/                           WordPress integration tests
```
