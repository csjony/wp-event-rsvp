// A quick copy of the plugin for the demo page. The rules are those of
// includes/class-rsvp-service.php: a party that fits is confirmed, any other
// joins the waiting list, and a cancellation moves up the next people who fit.
// The build compares its opening counts with the real plugin's REST API.

const $ = (id) => document.getElementById(id);
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
const CLOCK = "6:45 pm"; // The demo evening stands still, a quarter of an hour before the talks.

export class Event {
  constructor(source) {
    Object.assign(this, source, { people: [], next: 1 });
    source.replies.forEach((r, i) => {
      const { person } = this.reply(r.name, `${r.name.toLowerCase().replaceAll(" ", ".")}@example.com`, r.guests, r.note);
      if (i < source.arrived) person.in = `6:${String(20 + 2 * i).padStart(2, "0")} pm`;
    });
    if (source.cancelled) this.cancel(this.people[0].id);
  }
  only(status) {
    return this.people.filter((p) => p.status === status);
  }
  get taken() {
    return this.only("confirmed").reduce((n, p) => n + 1 + p.guests, 0);
  }
  get arrivals() {
    return this.only("confirmed").reduce((n, p) => n + (p.in ? 1 + p.guests : 0), 0);
  }
  get left() {
    return Math.max(0, this.seats - this.taken);
  }
  reply(name, email, guests, note = "") {
    const old = this.people.find((p) => p.email === email.toLowerCase());
    if (old && old.status !== "cancelled") return { error: "You have already responded to this event." };
    const person = old ?? { id: this.next++ };
    const status = this.taken + 1 + guests > this.seats ? "waitlisted" : "confirmed";
    Object.assign(person, { name, email: email.toLowerCase(), guests, note, status, in: null });
    if (old) this.people.splice(this.people.indexOf(old), 1);
    this.people.push(person);
    return { person };
  }
  place(person) {
    return this.only("waitlisted").indexOf(person) + 1;
  }
  cancel(id) {
    Object.assign(this.people.find((p) => p.id === id), { status: "cancelled", in: null });
    const moved = [];
    for (const p of this.only("waitlisted")) {
      if (p.guests + 1 > this.left) continue; // A smaller party further down may still fit.
      p.status = "confirmed";
      moved.push(p);
    }
    return moved;
  }
}

const sources = await (await fetch("northside/events.json")).json();
let events, at, view, mine, said;

function start() {
  events = sources.map((s) => new Event(s));
  at = events[1];
  view = "guest";
  mine = new Map(); // The visitor's own reply to each event.
  said = "";
}

// Dates follow the same rule as the real demo's: tonight, then the next free Thursday and Tuesday.
function begins(e) {
  const d = new Date();
  d.setHours(...e.starts.split(":").map(Number), 0, 0);
  d.setDate(d.getDate() + e.day.after);
  while ("weekday" in e.day && d.getDay() !== e.day.weekday) d.setDate(d.getDate() + 1);
  return d;
}
const ends = (e) => new Date(begins(e).getTime() + e.minutes * 60_000);
const date = (d, o) => new Intl.DateTimeFormat("en-GB", o).format(d);
const time = (d) => `${d.getHours() % 12 || 12}:${String(d.getMinutes()).padStart(2, "0")} ${d.getHours() < 12 ? "am" : "pm"}`;
const soon = (e) => (e.day.after ? date(begins(e), { weekday: "short", day: "numeric", month: "short" }) : "Tonight");
const seats = (e) => (e.left ? `${plural(e.left, "seat", "seats")} left` : `Full, ${e.only("waitlisted").length} waiting`);

const HUES = ["#d9480f", "#4338ca", "#0f766e", "#be185d", "#a16207", "#1d4ed8", "#7e22ce"];
const face = (p) => `<span class="face" aria-hidden="true" style="--hue:${HUES[p.id % HUES.length]}">${esc(p.name.split(/\s+/).map((w) => w[0]).filter((_, i, a) => !i || i === a.length - 1).join("").toUpperCase())}</span>`;

const NOTICE = {
  confirmed: () => ["success", "You're in! The real plugin emails you the details and a link to cancel."],
  waitlisted: (p) => ["warning", `The event is full, so you're number ${at.place(p)} on the waiting list. The real plugin emails you the moment a seat opens.`],
};

function guest() {
  const e = at;
  const me = mine.get(e);
  const [tone, text] = me ? NOTICE[me.status](me) : said ? ["success", said] : [];
  const full = !e.left;
  const going = e.only("confirmed");
  const a = begins(e);
  return `<div class="guest">
    <div class="side">
      <img class="event__cover" src="northside/covers/${e.slug}.svg" width="600" height="600" alt="">
      <div class="faces">${going.slice(0, 6).map(face).join("")}
        <p>${esc(going.slice(0, 2).map((p) => p.name.split(" ")[0]).join(", "))} and ${e.taken - 2} others are going</p></div>
    </div>
    <div>
      <h2 class="name">${esc(e.title)}</h2>
      <p class="intro">${esc(e.intro)}</p>
      <div class="event-rsvp${full ? " is-full" : ""}">
        <div class="event-rsvp__head">
          <div class="event-rsvp__date" aria-hidden="true"><span>${date(a, { month: "short" })}</span><b>${a.getDate()}</b></div>
          <div class="event-rsvp__facts">
            <p class="event-rsvp__when">${date(a, { weekday: "long", day: "numeric", month: "long" })}, ${time(a)} to ${time(ends(e))}</p>
            <p class="event-rsvp__where">${esc(e.where)}</p>
            <p class="event-rsvp__cal"><a href="${calendar(e)}" download="${e.slug}.ics">Add to calendar</a></p>
          </div>
        </div>
        ${text ? `<p class="event-rsvp__notice is-${tone}" role="status">${esc(text)}</p>` : ""}
        <div class="event-rsvp__meter">
          <div class="event-rsvp__bar" role="progressbar" aria-label="Seats taken" aria-valuemin="0" aria-valuemax="${e.seats}" aria-valuenow="${Math.min(e.taken, e.seats)}"><i style="width:${Math.min(100, (100 * e.taken) / e.seats)}%"></i></div>
          <p class="event-rsvp__seats">${full ? `Full, with ${plural(e.only("waitlisted").length, "person", "people")} on the waiting list` : `${e.left} of ${e.seats} seats left`}</p>
        </div>
        ${me
          ? `<p class="after"><button type="button" class="do" data-act="see">See it on the organiser's list</button><button type="button" class="link" data-act="leave">I can't come after all</button></p>`
          : `<form class="event-rsvp__form" id="form">
          <div class="event-rsvp__row">
            <p class="event-rsvp__field"><label for="name">Name</label><input id="name" name="name" required maxlength="200" autocomplete="name"></p>
            <p class="event-rsvp__field"><label for="email">Email</label><input id="email" name="email" type="email" required maxlength="254" autocomplete="email"></p>
          </div>
          <div class="event-rsvp__row">
            <p class="event-rsvp__field"><label for="guests">Coming with</label><select id="guests" name="guests"><option value="0">Just me</option>${[1, 2, 3, 4, 5].map((n) => `<option value="${n}">Me and ${plural(n, "guest", "guests")}</option>`).join("")}</select></p>
            <p class="event-rsvp__field"><label for="note">A note <small>(optional)</small></label><input id="note" name="note" maxlength="500" placeholder="Access needs, food, a question"></p>
          </div>
          <p class="event-rsvp__actions"><button type="submit" class="event-rsvp__button">${full ? "Join the waiting list" : "Reserve my seat"}</button><small id="problem" role="alert"></small></p>
        </form>`}
      </div>
    </div>
  </div>`;
}

function row(p) {
  const party = p.guests ? `Party of ${p.guests + 1}` : "";
  const facts = [party, p.note && `“${p.note}”`].filter(Boolean).map(esc).join(" · ");
  const acts = {
    confirmed: p.in
      ? `<span class="in">In at ${p.in}</span><button type="button" class="link" data-act="undo" data-id="${p.id}" aria-label="Undo the check-in of ${esc(p.name)}">Undo</button>`
      : `<button type="button" class="link" data-act="cancel" data-id="${p.id}" aria-label="Cancel ${esc(p.name)}">Cancel</button><button type="button" class="do" data-act="in" data-id="${p.id}" aria-label="Check in ${esc(p.name)}">Check in</button>`,
    waitlisted: `<span>Number ${at.place(p)}</span><button type="button" class="link" data-act="confirm" data-id="${p.id}" aria-label="Give ${esc(p.name)} a seat">Give a seat</button>`,
    cancelled: "Cancelled",
  }[p.status];
  return `<li data-name="${esc(p.name.toLowerCase())}"${mine.get(at) === p ? ' class="is-new"' : ""}>${face(p)}<div class="who"><b>${esc(p.name)}</b>${facts ? `<span>${facts}</span>` : ""}</div><div class="acts">${acts}</div></li>`;
}

function door() {
  const e = at;
  const waiting = e.only("waitlisted");
  const gone = e.only("cancelled");
  // Whoever is still to arrive comes first; the visitor's own reply on top.
  const going = e.only("confirmed").sort((a, b) => (mine.get(e) === b) - (mine.get(e) === a) || !!a.in - !!b.in);
  const group = (title, list) => (list.length ? `<li class="head"><h3>${title}</h3></li>${list.map(row).join("")}` : "");
  return `<div class="door__head"><h2>${esc(e.title)}</h2><p>${e.day.after ? `${soon(e)}, ${time(begins(e))}` : `It's ${CLOCK}. Talks start at ${time(begins(e))}.`}</p></div>
    <dl class="counts">
      <div><dt>Seats taken</dt><dd>${e.taken} <small>of ${e.seats}</small></dd></div>
      <div><dt>${e.day.after ? "Going" : "Arrived"}</dt><dd>${e.day.after ? going.length : e.arrivals} <small>${e.day.after ? plural(going.length, "reply", "replies").replace(/^\d+ /, "") : `of ${e.taken}`}</small></dd></div>
      <div><dt>Waiting list</dt><dd>${waiting.length}</dd></div>
    </dl>
    <input class="find" id="find" type="search" placeholder="Find a name" aria-label="Find a name">
    ${said ? `<p class="said" role="status">${esc(said)}</p>` : ""}
    <ul class="people" id="people" tabindex="0" aria-label="Attendees">${group("Going", going)}${group("Waiting list", waiting)}${group("Cancelled", gone)}</ul>`;
}

function calendar(e) {
  const stamp = (d) => d.toISOString().replace(/[-:]|\.\d+/g, "");
  const text = (s) => s.replace(/([\\;,])/g, "\\$1");
  const lines = ["BEGIN:VCALENDAR", "VERSION:2.0", "PRODID:-//Event RSVP//Demo//EN", "BEGIN:VEVENT", `UID:${e.slug}@event-rsvp.example`, `DTSTAMP:${stamp(new Date())}`, `DTSTART:${stamp(begins(e))}`, `DTEND:${stamp(ends(e))}`, `SUMMARY:${text(e.title)}`, `LOCATION:${text(e.where)}`, "END:VEVENT", "END:VCALENDAR", ""];
  return `data:text/calendar;charset=utf-8,${encodeURIComponent(lines.join("\r\n"))}`;
}

function draw() {
  document.body.style.setProperty("--tint", at.tint);
  document.body.style.setProperty("--accent", at.accent);
  for (const b of document.querySelectorAll("[data-view]")) b.setAttribute("aria-pressed", b.dataset.view === view);
  $("list").innerHTML = events
    .map((e, i) => `<button type="button" data-event="${i}"${e === at ? ' aria-current="true"' : ""}><img src="northside/covers/${e.slug}.svg" width="600" height="600" alt=""><div><span class="when">${soon(e)}, ${time(begins(e))}</span><b>${esc(e.title)}</b><span class="low">${seats(e)}</span></div></button>`)
    .join("");
  const scroll = $("people")?.scrollTop ?? 0;
  $("panel").innerHTML = view === "guest" ? guest() : door();
  if (view === "door") $("people").scrollTop = scroll;
  document.body.dataset.ready = "1";
}

// On a phone the panel can start off screen after a long form.
function bringUp() {
  const panel = $("panel").getBoundingClientRect();
  if (panel.top < 0 || panel.top > innerHeight / 2) scrollTo({ top: panel.top + scrollY - 16 });
}

function show(next, event = at) {
  view = next;
  at = event;
  said = "";
  draw();
}

const names = (list) => list.map((p) => p.name).join(" and ");
const acts = {
  see: () => (show("door"), bringUp()),
  leave() {
    const moved = at.cancel(mine.get(at).id);
    mine.delete(at);
    said = `Your reply is cancelled.${moved.length ? ` ${names(moved)} moved up from the waiting list.` : ""}`;
  },
  in: (p) => ((p.in = at.day.after ? time(new Date()) : CLOCK), (said = `${p.name} is in.`)),
  undo: (p) => ((p.in = null), (said = `${p.name} is no longer checked in.`)),
  confirm: (p) => ((p.status = "confirmed"), (said = `${p.name} has a seat.`)),
  cancel(p) {
    const moved = at.cancel(p.id);
    if (mine.get(at) === p) mine.delete(at);
    said = `${p.name} is cancelled.${moved.length ? ` ${names(moved)} moved up from the waiting list.` : ""}`;
  },
};

document.addEventListener("click", ({ target }) => {
  const b = target.closest("button");
  if (!b) return;
  if (b.id === "reset") start(), draw();
  else if (b.dataset.view) show(b.dataset.view, b.dataset.view === "door" && view === "guest" && !mine.has(at) ? events[0] : at);
  else if (b.dataset.event) show(view, events[b.dataset.event]);
  else if (b.dataset.act) {
    acts[b.dataset.act](at.people.find((p) => p.id === +b.dataset.id));
    if (b.dataset.act !== "see") draw();
    if (b.dataset.id) $("people").focus({ preventScroll: true });
  }
});

document.addEventListener("submit", (ev) => {
  ev.preventDefault();
  const f = new FormData(ev.target);
  const name = f.get("name").trim();
  if (!name) return void ($("problem").textContent = "Please give your name.");
  const { person, error } = at.reply(name, f.get("email").trim(), +f.get("guests"), f.get("note").trim());
  if (error) return void ($("problem").textContent = error);
  mine.set(at, person);
  said = "";
  draw();
  bringUp();
});

document.addEventListener("input", ({ target }) => {
  if (target.id !== "find") return;
  const q = target.value.trim().toLowerCase();
  for (const li of $("people").children) li.hidden = li.dataset.name === undefined ? !!q : !li.dataset.name.includes(q);
});

start();
draw();
// For the build's check against the real plugin.
window.demoCounts = () => Object.fromEntries(events.map((e) => [e.slug, { capacity: e.seats, taken: e.taken, remaining: e.left, waitlisted: e.only("waitlisted").length, checked_in: e.arrivals, cancelled: e.only("cancelled").length }]));
