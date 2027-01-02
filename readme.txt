=== Event RSVP ===
Tags: events, rsvp, registration, waiting list
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPLv2 or later

RSVPs for events: seat limits, a waiting list, add to calendar, an attendee list with check-in, a block and a REST API.

== Description ==

Create an Event, set its start time and number of seats, and add the RSVP form with the "RSVP form" block or the `[event_rsvp]` shortcode.

* Guests see the date, time and place, add the event to their calendar, and see how many seats are left.
* People give their name, email, how many guests they bring and an optional note.
* When the event is full, new responses go on a waiting list with a place in line. When someone cancels, the next people who fit are confirmed and emailed.
* Everyone gets an email with the details, a calendar link and a link to cancel. Someone who replies twice gets the same email again.
* Organisers get an Attendees screen with check-in at the door, can confirm or cancel people, see an Upcoming events dashboard widget, and download responses as CSV.
* Guests are covered by WordPress's Export and Erase Personal Data tools, and are deleted with the event.

== Frequently Asked Questions ==

= Guests see "Too many replies from your network" =

The plugin takes 30 replies from one address in ten minutes. Behind a proxy or CDN all visitors can share one: return the real address from the `event_rsvp_visitor_address` filter, or change the limit with `event_rsvp_replies_per_address`.

== Changelog ==

= 1.1.0 =
* The cancel link asks first, so mail scanners that open links no longer cancel people's seats.
* Replying twice sends the email again instead of an error. Guests are told when an organiser cancels them.
* A reply that could not be saved, or an email that could not be sent, is said so.
* Drafts and password-protected events stay hidden from the form, the calendar file and the REST API.
* Personal data export and erase; the guest list is deleted with the event.
* Start times are entered in the site's time zone. Seats added through the REST API also let people in.

= 1.0.0 =
* New event card: date, time, place, add-to-calendar links and a seats bar.
* Notes from guests, waiting-list positions and an email when a seat opens.
* Events → Attendees with filters, search, check-in, confirm and cancel; dashboard widget; REST check-in.

= 0.1.0 =
* First version.
