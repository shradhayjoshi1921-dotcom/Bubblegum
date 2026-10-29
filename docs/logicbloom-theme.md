# Light Ice Blue theme

## Scope and files

The existing plain-CSS mechanism is retained. `public/assets/css/logicbloom.css`
defines the LogicBloom tokens, bridges the existing page variables, and supplies
self-contained dock geometry. It is loaded after inline page styles on `index`,
`login`, `register`, `home`, `profile`, and `chat`.

`app/views/dock.php` renders navigation for authenticated sessions only;
`public/assets/js/logicbloom-nav.js` enhances it only after the stylesheet probe
succeeds. Local Inter variable-font assets and its OFL license live under
`public/assets/fonts/`. No font CDN or framework is used.

Page PHP templates contain theme links, intrinsic SVG attributes, light-only
initialization, and the authenticated partial include. Messaging/auth PHP,
routes, queries, CSRF handling, API endpoints and schema were not changed.

## Product choices / adaptations

- Light-only was explicitly selected. Old dark CSS remains in place but unused;
  saved theme preferences are not deleted. Profile explains that its legacy theme
  setting does not change these pages. The landing page's old light/dark claim
  was updated to describe the actual theme.
- Existing page layouts, topbars and chat controls are retained instead of
  introducing dashboard statistic cards, new topbar contents or fake metrics.
- Create opens the existing user-search control on Chat; elsewhere it links to
  Chat. No unsupported draft/group creation feature was invented.
- Activity lists real locally visited pages, not server notification history.
  Its badge mirrors the existing Chat contact-request count when available;
  other pages do not poll a new endpoint or display an invented count.
- Favourites and recent pages are local to this browser and keyed by account ID.
  Storage errors do not prevent navigation.
- Existing message/emoji-picker content remains supported; structural icons
  use intrinsically sized SVGs. Existing media-viewer functionality is retained.

## Verification actually performed

- `python3 tests/check_theme.py`: passed. Checks all six integrations, static
  SVG attributes, absence of system-theme listeners and `100vw`, hidden dock,
  fallback, stylesheet-probe ordering, local font/license, JS syntax.
- `node --check public/assets/js/logicbloom-nav.js`: passed.
- Parsed eight PHP files (seven public entrypoints plus dock partial) with
  `php-parser` in PHP 8.3 mode: passed. This is not `php -l` or PHP execution.
- Compiled static inline JavaScript blocks without PHP interpolation using
  Node's `Function` constructor: passed.
- `git diff --check`: passed.

## Not verified / release checklist

The sandbox has no PHP/MySQL runtime. Chromium was obtained for a browser test,
but launch failed because `libnspr4.so`, `libnss3.so` and `libnssutil3.so` are
missing. Consequently **no browser assertions or axe checks ran**.

Before release, run the real application with seeded test accounts and check:

- All six pages at 360, 480, 760, 1050 and desktop widths, including split screen;
  assert `document.documentElement.scrollWidth <= window.innerWidth`.
- Keyboard navigation, panel focus/Escape return, Home/End/arrows, Ctrl/Cmd+K,
  pointer drag/snap, per-account favourites, restricted localStorage, and no-JS.
- Block theme CSS: dock must stay hidden and fallback links stay visible. Block
  all CSS: SVGs must remain small outlines. There is no `dashboard.css` dependency.
- Run axe with wcag2a/wcag2aa/wcag21a/wcag21aa on each actual page and panel;
  inspect computed contrast (especially legacy hard-coded styles), colours,
  focus targets, modal layering, reduced motion and chat composer visibility.
- Confirm no external requests, console errors or failed local asset requests.
- Exercise registration/login, settings/profile saves, chat messages, contacts,
  attachment upload/download and media viewer against MySQL. There was no
  pre-existing automated application test suite to run.

These checks remain open; static verification does not establish browser,
accessibility or application-runtime acceptance.
