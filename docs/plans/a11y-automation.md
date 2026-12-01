# Accessibility scanner: automating the "needs a person" criteria

Status: batches 1 to 3 and both rounds of follow-ups are built, merged (PR #1, `32eab0a`) and live since 2026-11-26; page tiers and parallel scans live since 2026-11-27. The next round (speed, reliability, fewer questions for a person, touch and screen reader) is planned at the end; its first step (scan timings, settle by quiet) is live since 2026-11-30 (`fc5f5d1`).

## Why

Of the 86 WCAG 2.2 criteria (A to AAA), the scan has rules for 30. The other 56 show as "Need a person", and the statement and conformance report list them as "Not Evaluated". Many of them can be checked, or at least narrowed down to specific elements, by a real browser driven over the Chrome DevTools protocol. That is what the lab worker already uses: Puppeteer 25, axe-core 4.14.0 and Guidepup.

axe offers almost nothing more here. Its only rules for these criteria are `css-orientation-lock` (1.3.4, experimental, so off by default) and `audio-caption` (1.2.1, deprecated). So nearly all of this is our own checks, alongside `pw-focus-visible`, `pw-reflow` and the others in `lab-worker/a11y-checks.js`.

Shops are the main case to design for:
- minicart counts and "added to basket" messages
- "12 results" after filtering
- price and stock changes when an option is picked
- "Sort by" dropdowns that submit on change
- swipe-only product galleries
- price-range sliders
- sign-in forms that block paste

## Ground rules (apply to every check)

1. **Three strengths of check.** Each new rule declares one in `CUSTOM_RULES`:
   - `judge`: can fail, and can pass when nothing is found. Only for checks that are reliable on their own, such as target size at 44px or partially obscured focus.
   - `hint`: can only say "needs a check" and point at elements. When it finds nothing it records **no outcome**, never a pass, so the criterion stays "Need a person". The thing to avoid is "No problems found" on 4.1.3 just because our heuristic saw nothing. Today `place()` pushes to `passes` whenever nothing is found, so add a `canPass: false` path that pushes to neither list.
   - `presence`: decides whether a criterion applies at all. It records `inapplicable` when the thing isn't there (no media means 1.2.x doesn't apply), which grades as `na`, and `incomplete` when it is there.
2. **Never cause side effects on a real site.** Anything that submits, changes a value or clicks:
   - runs with request interception on: block every request the action starts except GETs for static assets, and stop navigations;
   - runs last in its group, on a page that's reloaded afterwards if anything changed;
   - never clicks add-to-basket, buy, delete, subscribe, sign-out or anything in a checkout. Use a deny-list of words and `type=submit` inside forms whose action contains cart, checkout, basket, order, payment, account or logout. We test *what happens*, not the purchase;
   - only fills forms with empty values. Never type data in.
3. **When unsure, "needs a check"**, the same as the existing checks. Help text says "PerfWatch check" and what it looked for.
4. **Each check is its own step in `runExtras`**, so an exception loses only that check, as now.
5. **Time budget.** Measure the current per-page time first (`ms` in `a11y_scans`). Keep the added time to about 10 to 15 seconds per page on each device. Give each step a timeout and log it as skipped if it runs over.
6. **Every rule gets a fix example** in `src/resources/a11y/fixes.json` (why, before, after), like the existing `pw-*` rules. Every criterion it touches gets its `checks.json` steps updated to say what the scan now flags, so the person checking knows what's already covered.

## Shared work first (before batch 1)

- `a11y-checks.js`:
  - add `kind: 'judge' | 'hint' | 'presence'` to `CUSTOM_RULES`;
  - teach `place()` the `hint` rule above;
  - add a `guarded(page, fn)` helper that turns request interception on, runs `fn`, turns it off again, and reports whether anything tried to navigate or post.
- A CDP helper `listeners(page, selectorOrWindow)` using `DOMDebugger.getEventListeners`, and `DOM.resolveNode` for elements, to find `pointerdown`, `touchstart`, `keydown`, `devicemotion` and similar handlers. Cap it at about 300 elements, since it can be slow.
- **App side:**
  - `Grade`: check a `hint` rule with no nodes counts as untested, not pass. It should already, since nothing is recorded.
  - Coverage text: "the scan looked for X" where a hint rule ran, so the criteria list can say "Scan found nothing to flag; a person still needs to check". This could be a new `looked` list in `ruleOutcomes`, recorded as outcome `looked`, which `Grade` ignores but the UI shows. Decide when building.
- **Fixtures:**
  - `lab-worker/test/fixtures/a11y-shop.html`, a fake shop page with a deliberate failure for every check: minicart count without a live region, toast, sort-by select that submits, swipe gallery with no buttons, slider, tooltip that won't close with Escape, password field that blocks paste, video without captions, and so on;
  - `a11y-shop-ok.html`, the fixed version of each.
  - Worker tests run the checks against both and assert the findings. Follow how `a11y-extras.html` and `a11y-broken.html` are used today.

## Batch 1: checks within one page

| Rule | Criteria | Strength | What it does |
|---|---|---|---|
| `pw-status-messages` | 4.1.3 | hint | **At load:** elements that look like messages and aren't in a live region (`role=status/alert/log/progressbar`, `aria-live`, `<output>`). Looks for class or id containing alert, toast, flash, notice, message, snackbar, notification, error, success, banner, plus text like "added to", "results", "items", "in stock", "out of stock". **Shop cart:** find the minicart count: a short number inside or next to a link or button whose href or class mentions cart, basket or bag. Flag it if it's not in a live region and the page has no other polite live region to announce updates. **While the other checks interact** (menu open, cookie banner, the on-input check): a `MutationObserver` records text that appears without focus moving. Flag it when it's outside a live region, or when it's in a live region that was inserted at the same moment as its text (often not announced). |
| `pw-hover-content` | 1.4.13 | judge for Escape, hint for the rest | Hover, then focus, each element with `title`-less tooltips, `aria-describedby`, `[data-tooltip]`, or `:hover`/`:focus-within` rules that show hidden content (watch for newly visible boxes). For each popup: **Fail** if Escape doesn't hide it while the pointer is still over the trigger. **Hint** if moving the pointer onto the popup hides it, or it disappears on a timer within 2 seconds. Skip native `title` (browser-controlled). |
| `pw-on-focus` | 3.2.1 | judge | During the existing keyboard walk, note if focusing an element navigates, opens a window (`targetcreated`), or moves focus elsewhere by itself. Needs the walk to run inside `guarded()`. |
| `pw-on-input` | 3.2.2 | judge for navigation, hint for big changes | For each `select`, radio group and checkbox outside the checkout and account deny-list, inside `guarded()`: change it to the next value. **Fail** if that started a navigation or a form submit with no submit button pressed. **Hint** if more than 30% of the main content changed (likely a filter re-render; fine if announced, so note it for 4.1.3 too). Put values back afterwards and reload if anything navigated. Catches "Sort by" and currency or language selects that submit on change. |
| `pw-orientation` | 1.3.4 | judge | Turn on axe's `css-orientation-lock` (add it to the run). Also on mobile: rotate the viewport to landscape (`width:844,height:390`) and back. **Fail** if the main content is rotated by a transform, or a "rotate your device" message appears, or the body is hidden in one orientation. |
| `pw-target-size-enhanced` | 2.5.5 (AAA) | judge | Same measurement axe uses for 2.5.8, at 44 by 44 CSS pixels. Same exceptions: inline links in text, controls the browser draws, and an equivalent control nearby. Reuse axe's nodes for `target-size` where possible, and measure the rest ourselves. |
| `pw-focus-obscured-enhanced` | 2.4.12 (AAA) | judge | Extend `focusState()` to report *partly* covered (any overlap with a fixed or sticky element) as well as fully covered. One walk feeds both rules. |
| `pw-reduced-motion` | 2.3.3 (AAA); also feeds 2.2.2 | judge if animations keep running, hint otherwise | Load as normal and count running animations (`document.getAnimations()` that are running, longer than 0.5s, on visible elements, plus autoplaying video). Emulate `prefers-reduced-motion: reduce`, reload, scroll the page and count again. **Fail** if scroll-linked or parallax animations still run with reduce on. **Hint** if the site doesn't respond to the setting at all but has motion. |
| `pw-auth` | 3.3.8, 3.3.9 (AAA) | judge | Only on pages with `input[type=password]`. **Fail** if dispatching a `paste` event on the password or username field comes back `defaultPrevented`. **Fail** if `autocomplete="off"` or `new-password` is set on a sign-in password field (that stops password managers). **Hint** if a CAPTCHA iframe or widget is present (reCAPTCHA, hCaptcha, Turnstile, Friendly Captcha), to check there's a non-puzzle way in. For 3.3.9, an image or object-recognition CAPTCHA is also a hint. |
| `pw-media` | 1.2.1 to 1.2.9, 1.4.2, 1.4.7 | presence | Find `<video>`, `<audio>`, and iframes from YouTube, Vimeo, Wistia, Vidyard, Brightcove, Loom, SoundCloud and Spotify. None found means `inapplicable` for all of those criteria on that page. A site where no page has media gets `na`, and the conformance report says "No video or audio found on the N pages scanned". Found means `incomplete`, listing each player. For `<video>`, also note whether there's a `<track kind=captions|subtitles>` (a hint for 1.2.2) or `kind=descriptions` (1.2.5). The feature switch from the last round still wins when a person sets it. |

How `pw-media` interacts with the "What this site doesn't have" feature: the scan can now suggest it. "No video or audio found on any page: tick this?" is better than ticking it automatically.

## Batch 2: forms, gestures, input

| Rule | Criteria | Strength | What it does |
|---|---|---|---|
| `pw-form-errors` | 3.3.1, 3.3.3, also 4.1.3 | hint, judge for unlinked errors | Each form with required fields that isn't in the deny-list (no checkout, payment or account deletion). Inside `guarded()`, submit it empty by clicking its submit button with every request blocked. After 1 second: **Fail** (3.3.1) if new error text appeared but the field has no `aria-invalid`, and the text isn't linked with `aria-describedby` or `aria-errormessage` and isn't in a live region. Native browser validation counts as fine. **Hint** (3.3.3) if errors appeared, to check they say how to fix it. **Hint** (4.1.3) if an error summary appeared without focus moving to it and outside a live region. Reload afterwards. |
| `pw-gestures` | 2.5.1, 2.5.7 | hint | Carousels and galleries (Swiper, Slick, Splide, Glide, Flickity, Owl and Keen classes; `role=region` with `aria-roledescription=carousel`; `touchstart`/`pointerdown` plus `pointermove` listeners on an element with overflowing children). Flag any without visible previous and next buttons, dots or thumbnails. Range sliders that aren't native `input[type=range]` (`role=slider`, noUiSlider, rc-slider): flag them for 2.5.7 when there's no number input or step buttons next to them. Price filters are the common shop case. Also elements with `draggable=true` or Sortable/Dragula with no keyboard or button alternative. |
| `pw-pointer-down` | 2.5.2 | hint | Listeners (via the CDP helper) for `mousedown`, `pointerdown` or `touchstart` on links and buttons that have no `click` listener. These act on press rather than release. |
| `pw-motion` | 2.5.4 | hint | `devicemotion` or `deviceorientation` listeners on `window`. "Shake to undo" and tilt galleries. |
| `pw-key-shortcuts` | 2.1.4 | hint | With focus on `body`, press each of `a` to `z`, `0` to `9`, `/`, `?`, `.`, `,`. Note focus moving, a dialog or panel opening, or scrolling. `/` focusing search is the common one. Flag any key that did something; a person checks it can be turned off or remapped. Also report `keydown` listeners on `document` that check `event.key` for one letter, if the CDP helper makes that cheap. |
| `pw-focus-order` | 2.4.3 | hint | From the keyboard walk's sequence of positions: flag jumps backwards up the page of more than one viewport height, and jumps between columns that skip over content. Flag positive `tabindex` (axe's rule for it is best practice, so it isn't in our tag set). Also flag focus landing on something hidden (`visibility`, zero size, `aria-hidden`) that isn't a skip link. |
| `pw-non-text-contrast` | 1.4.11 | judge for form fields, hint otherwise | Text inputs, selects, checkboxes and radios that aren't native: their border colour against the background behind them, needing 3:1, unless the field has its own background that meets 3:1. Icon-only buttons and links (SVG or icon font, no text): the icon colour against its background. The focus indicator from the keyboard walk: colour change of 3:1 or more. Use the same contrast function as axe. |

## Batch 3: comparing pages, reading the text, the heavy ones

The cross-page checks need each page scan to record a small summary. Add a ClickHouse column `a11y_scans.signals String DEFAULT ''` (JSON), using `ALTER TABLE … ADD COLUMN IF NOT EXISTS` in a migration, as in `2026_11_28_000002_add_lab_throttling`. Also add it to `docker/clickhouse/init.sql`. Then grade these in the app, in `Scans::gradeInputs`, from all the pages in the scan:

| Rule (made in the app) | Criteria | Strength | From `signals` |
|---|---|---|---|
| `pw-consistent-nav` | 3.2.3 | judge | The ordered link text and hrefs of `nav` and `header` landmarks. **Fail** if links that appear on two pages appear in a different order. Allow extra links on some pages, as WCAG does. |
| `pw-consistent-names` | 3.2.4 | hint | The accessible name of links and buttons by href or icon. Flag the same destination named differently on different pages, for example "Basket" on one and "Cart" on another, or an icon labelled differently. |
| `pw-consistent-help` | 3.2.6 | judge | The position in reading order of help, contact, chat-widget and phone links. **Fail** if the same help item comes in a different place relative to the other content on different pages. |
| `pw-multiple-ways` | 2.4.5 | judge (pass) | A search form (`role=search`, `input[type=search]`, a form whose action has search) or a sitemap link on every page, plus navigation, means pass. Otherwise a hint. |
| `pw-location` | 2.4.8 (AAA) | judge (pass), hint | A breadcrumb (`nav[aria-label*=breadcrumb]`, schema.org BreadcrumbList) or `aria-current` in the navigation. |

Text checks, done in the page:

| Rule | Criteria | Strength | What it does |
|---|---|---|---|
| `pw-sensory` | 1.3.3 | hint | Instructions in visible text that rely on shape, colour, size, position or sound, such as "click the green button", "on the right", "the round icon", "below" or "when you hear". English to start with. Keep the word list small to avoid noise. |
| `pw-headings` | 2.4.6, 2.4.10 (AAA) | hint | Empty headings or labels; repeated adjacent headings; generic headings or labels ("Heading", "Title", "Label", "Field"); two different fields in one form with the same label. For 2.4.10: runs of more than about 400 words with no heading. |
| `pw-reading` | 3.1.4, 3.1.5 (AAA) | hint | All-capitals words of 2 to 6 letters with no `<abbr>` or nearby expansion. Reading-age score for English main content (Flesch–Kincaid). Flag above lower-secondary level. |
| `pw-images-of-text` | 1.4.5, 1.4.9 (AAA) | hint | Images wider than 300px whose alt text is more than 4 words and reads like copy (contains %, £, $, "sale", "off" or "free"). Also `background-image` on elements with no text but with an `aria-label` that reads like copy. OCR (Tesseract) would be more accurate but adds a lot to the image. Leave it out unless the hint proves too noisy. |
| `pw-visual-presentation` | 1.4.8 (AAA) | judge for justify and spacing, hint for width | Paragraphs with `text-align: justify`, `line-height` under 1.5, or more than 80 characters per line (measured), in main content. |
| `pw-flashes` | 2.3.1, 2.3.2 (AAA) | hint, judge if clearly flashing | Use `Page.startScreencast` for 5 seconds at about 20fps on a reduced viewport. Count big changes in relative luminance (above 10% and in opposite directions) in areas over about 21,824 px² (WCAG's 341 × 256 rule of thumb). **Fail** if more than 3 a second. **Hint** if any flashing region is found. Run only where `pw-reduced-motion` saw motion or media was found, to save time. It's the most expensive check, so it could be off by default with a site setting. |

Still for a person, with no plan to automate: 1.3.6, 2.2.3, 2.2.5, 2.2.6, 2.5.6, 3.1.3, 3.1.6, 3.3.4, 3.3.5, 3.3.6, 3.3.7. User flows could later cover 3.3.4 (a review step before an order) and 3.3.7 (asked for the same data twice), because flows go through checkout steps on staging.

## App changes alongside

- `fixes.json`: a fix example for each new rule. `checks.json`: each criterion's steps say "The scan flags …; check those, then …".
- **Criteria list:** where only a hint rule ran and found nothing, show "The scan looked for X and found nothing to flag" next to "Needs a person". The run-through can order these last, since they're lower risk.
- **Conformance report remarks:** "The scan flagged N elements to check (X)" for hint rules; "No video or audio found on N pages" for `pw-media`.
- **Grade:** add tests that a hint rule with no nodes leaves the criterion untested. Check nothing that used to need a person now shows as "No problems found" from a hint rule.
- **Coverage numbers:** today "automated" counts criteria with any outcome. Hint rules that found something make it `review`, which is right. Re-check the honest-coverage wording on the Summary tab.

## Testing

- **Worker unit tests** (`node --test`): each check against `a11y-shop.html` (finds the planted problem) and `a11y-shop-ok.html` (finds nothing, and for hint rules records nothing). Run them in the worker image, as the existing `a11y-checks.test.js` does.
- **Safety tests:** a fixture form whose submit would POST, and a select that navigates. Assert that `guarded()` blocked the request and the page URL didn't change.
- **PHP:** `AccessibilityTest` cases for the outcome strengths, `signals` cross-page grading, `pw-media` making `na`, and the remarks.
- **Self-scan:** run `make a11y-self` on PerfWatch's own pages to check the noise level. Also scan a real shop on staging with permission, or the fixture shop served by the worker test server, and check the time per page.
- Clean up afterwards: temporary share links, `a11y_shared`, `docker builder prune -f`.

## Order of work

1. Shared work: rule strengths, `guarded()`, the CDP listeners helper, the shop fixtures.
2. Batch 1. Test, then self-scan. Commit when asked.
3. Batch 2. Same.
4. The `signals` column, then batch 3 (cross-page, then text, then flashes last).
5. App wording, conformance remarks, help text.

## Decisions (agreed 2026-11-25)

- **Form and filter interaction (`pw-on-input`, `pw-form-errors`): on by default, with a per-site switch to turn it off.** The setting says what it does: "Let the scan try forms and filters. Nothing is sent." Every page scan records which of these checks ran. All the safety rules above still apply: requests blocked, deny-list, empty submits only, reload afterwards.
- **Flashes (`pw-flashes`): opt-in per site, and only on pages where `pw-reduced-motion` saw motion or `pw-media` found media.** It's the costliest check, and real failures are rare. Revisit making it the default once it has run on real sites.
- **No OCR for images of text.** Use the alt-text and banner hint. Add OCR later under the same rule name only if the hint proves noisy or misses things.
- **Text checks (`pw-sensory`, the reading-level part of `pw-reading`) run only where the page's `lang` is English.** Elsewhere they record no outcome, logged as "not checked: page isn't in English", never a pass. Headings, abbreviations and images of text run in any language.

## Follow-ups after batch 3 (2026-11-26)

- **Element paths** go as deep as they need to name one element, so two identical widgets don't share an issue.
- **Settling:** visual checks finish running CSS transitions first, so fading rings and sliding menus are measured at their end state.
- **Hover check** tries at most two look-alike triggers of each kind.
- **Self-scan in CI:** `make a11y-self-all` scans PerfWatch's main pages through a temporary share link, and fails on serious problems at A or AA.
- **Releases:** "Scan after each release" (off by default) starts a scan when the deploy API marks a release. The release page lists the problems that are new and fixed since the scan before it, and names any later release that also went out before the scan.
- **Journeys, as far as they go without sending anything:** the page-state pass now opens a header basket, search or pop-up panel, as well as menus and the cookie banner. It never presses add, buy, checkout or remove. A full basket-to-checkout journey would have to add to a real basket, which breaks "nothing is sent", so it stays out. Sites can still list basket and checkout URLs to scan, but they're seen empty.
- **Noise:** `php artisan a11y:noisy` lists rules by how often people mark their issues "not a real problem", across every site.
- **Calibration on 11 public home pages** (GOV.UK, BBC, Allbirds, Gymshark, John Lewis, Wikipedia, MDN, WooCommerce, Patagonia, Screwfix, IKEA; Etsy refused the scanner). Our checks were noisy in four ways, now fixed:
  - Field edge contrast: a field whose white fill sits on white, with its border on a wrapper (GOV.UK search). It counted as a 1:1 edge. Fills and edges the same as their surroundings no longer count, and a wrapper hugging the field can carry the outline.
  - Focus hidden: buttons inside web components (MDN), because the page only sees the component's host. And elements inside the sticky box that "covers" them.
  - Text spacing: a logo drawn as a picture with its text pushed out of sight (Wikipedia).
  - Focus hidden now names what covers the element, so many links behind one cookie pop-up (Screwfix, Patagonia) read as one cause.
  - Left as they are: AAA target size and line spacing fail almost everywhere, as expected for AAA. Wikipedia's 2.37:1 search border is a real 1.4.11 failure. Whether Allbirds' carousel buttons are really hidden is unconfirmed (a probe didn't reproduce it); the focus check now looks only at the part of an element its scrolling box lets show, which covers the likely cause.

## Second round of follow-ups (2026-11-26)

- **Marks follow an issue whose ID changed:** when a scan finishes, a "not a real problem", "accepted" or other mark on an issue that's gone moves to the new issue with the same rule, page, device and HTML, if there's exactly one and it has no mark of its own.
- **Scrolling boxes:** focus hidden behind a fixed or sticky element is judged only on the part of the element its scrolling box or carousel lets show.
- **Calibration kept:** `make a11y-calibrate [urls=…]` scans a list of public sites with every check, to compare before and after a change.
- **Noise in the app:** the System status page lists the rules people most often mark "not a real problem".
- **Self-scan:** rules that are only AAA (not PerfWatch's target) are summed up on one line; `flags=--aaa` lists them.
- **Release scans look at the same pages as the scan before them,** so the release page compares like with like; other scans still pick pages afresh from traffic.
- **Screwfix's search field (1.53:1) is a real 1.4.11 failure:** a #d1d1d1 border on a white header, with only a faint inset shadow besides.
- **Faster scans:** hover, key shortcuts and reduced motion run on two pages of each page type (the second in case the first fails), not every page. They look at what a template does; on PerfWatch's own pages they took a quarter to two thirds of a desktop page's scan time.
- **Lighter checks on later pages (2026-11-27):** each page has a tier by its place among the pages of its type: full on the first two, standard (no hover, key shortcuts or reduced motion) up to the fifth, then light, which also leaves out page states, changing controls, form errors, pictures, orientation and flashes. Timed on 10 public sites: axe alone 4.7 s desktop / 4.3 s mobile, every check 16.2 s / 9.1 s; a light page is about 11 s for both devices against about 20 s standard. A release scan keeps each page's tier, and its comparison leaves out pages checked differently. Pages with no type still get every check.

## Next round: speed, reliability, fewer questions, touch and screen reader (planned 2026-11-30)

Started 2026-11-30: step 1 of the order of work is done and live. The aim: scans that take less time, give the same answer twice, and leave a person fewer questions, each of which is quicker to answer. Also closer simulation of a phone and of a screen reader.

**No paid AI model.** Nothing in this round sends page content to an outside service or costs money per scan. Instead of a model judging, this round relies on four things:
1. more rules that decide on their own (C1);
2. free tools that run inside the worker (C2);
3. evidence collected during the scan, so a person answers in seconds (C3);
4. answers that are remembered per element, not per criterion (C4).

### A. Speed

Full-tier desktop pages measured 2026-11-30: gov.uk 8.9 s, Gymshark 18.6 s, Wikipedia 20.1 s, Allbirds 25.7 s. The slowest checks were reduced motion (1 to 8 s), hover (up to 4.7 s), changing controls (up to 5.6 s), page states (1.3 to 3.3 s) and the form reload (3.4 s). Mobile pages took 5.8 to 8.3 s. Timings already known: axe alone takes 4.7 s on desktop and 4.3 s on mobile. Every check takes 16.2 s on desktop and 9.1 s on mobile. A light page takes about 11 s for both devices. All of these include loading the page. Each scan records every step's time in `signals.steps`, so measure before and after each change.

| Change | Where | Why |
|---|---|---|
| **Show step times.** A `php artisan a11y:timings [--days=7]` command and a table on System status: average and p90 per step and device, and how often each step hit its 20 s limit. | `a11y_scans.signals` | Spend effort where the time actually goes. |
| ~~**One Chrome per worker slot.**~~ Measured 2026-11-30 in the worker: launching and killing Chrome costs about 0.5 s a page, and a fresh context in a shared Chrome about 0.06 s, so the saving is about 3% of a desktop page. Contexts are incognito, so the HTTP cache isn't shared either. Not worth having one SSRF guard serve several jobs' contexts. Revisit only if pages get much faster. | `withPage` in `tasks.js` | |
| ~~**Shorter load wait.**~~ Measured: `networkidle2` took 0.8 to 5 s on gov.uk, Gymshark, Allbirds, Patagonia and Screwfix. `load` plus 500 ms of quiet (capped at 5 s) was no quicker, and on Gymshark it was slower (6.8 s against 2.4 s). Kept as it is. | `scanPage` | |
| **Settle by quiet, not a fixed wait.** Done: the fixed 1.5 s pause after load is now "fonts loaded and no elements added, removed or re-classed for 300 ms", capped at the same 1.5 s, so it's never slower than before. Saves up to 1.2 s on every page and device. Each scan records the wait in `signals.settled`. | `settle` in `a11y.js` | Runs on every page, light ones included. |
| ~~**Screen reader step.**~~ Measured: 1,500 lines on a long Wikipedia article in 135 ms. Not slow; no change. | `screen-reader.js` | |
| **Check shared parts once per scan.** Once the first full page of a scan has checked the header, footer and cookie banner, standard and light pages pass `exclude` for those landmarks to axe and the text checks. The issue for the shared component already groups across pages, so nothing is lost. | `inPage`, the job carries the excludes | The same markup is checked on every page today. |
| **Reduced motion without waiting for a reload.** The slowest check measured: 1 to 8 s on a full desktop page (Gymshark 7.9 s, Allbirds 5.8 s, Wikipedia 4.2 s). Toggling the setting on the loaded page would miss one-shot reveal animations that already ran and scripts that read the setting at start-up, so it could pass pages that should fail. Instead, open a second tab with `prefers-reduced-motion: reduce` at the start of the checks, guarded like the first, so it loads while the other checks run. Measure it when the step comes. | `reducedMotion`, `runExtras` | Full-tier pages only, but it's their slowest step. |
| **Per-site limit on parallel scans** (already a known gap). Spread one site's pages across worker slots, at most 2 at a time per site. | worker queue | One big site shouldn't hold up the rest, or overload its own server. |

The target is a standard desktop page at or under about 10 s, down from about 16 s. After the settle change, the next biggest wins are reduced motion in a second tab, then the hover and changing-controls checks (look at fewer look-alike elements).

### B. Reliability

- **Steady pages.** Before the checks run, pause CSS animations and transitions, pause autoplaying video and stop carousels from auto-advancing. Do this with a stylesheet that the motion checks remove for their own step, and by sending a `visibilitychange` to timers. Block known chat widgets and ad frames by host (a list in the worker), but not first-party scripts.
- **Retry once.** If a page errors, or more than 2 of its steps hit the time limit, scan it once more at the end of the scan. If the two runs disagree on a judge rule, record the outcome as `review`, with "Result changed between two runs" and both results, never as a pass.
- **Show what didn't run.** Each page records the steps that were skipped or timed out (they're already in `signals`). The page list and the criteria list show "3 of 22 checks didn't finish on this page". A criterion whose only rule didn't run says "not tested", as it does now.
- **Calibration on a schedule.** Run `make a11y-calibrate` weekly against the 11 public sites plus the fixtures. Store each rule's count per site, and flag any rule whose count moves by more than 50% with no axe or worker change. This catches upgrades and site changes that make a rule noisy.
- **Fixture per new rule.** As before, a broken and a fixed fixture, and tests that assert both.

### C. Fewer questions for a person, without an AI model

#### C1. New rules that can decide

| Rule | Criteria | Strength | What it does |
|---|---|---|---|
| `pw-contrast-pixels` | 1.4.3, 1.4.6 | judge | Takes the elements axe leaves as `color-contrast` "needs review": text over images, gradients or overlapping elements. For each one, screenshot its box twice, once with the text showing and once with the text made `color: transparent`. Sample the background under the glyphs from the second shot and the text colour from the difference, then work out the worst contrast with axe's formula. **Fail** under 4.5:1 (3:1 for large text), **pass** above it with 0.3 to spare, **review** in between or when the background is busy (high variance). This is usually the biggest group of "needs review". |
| `pw-resize-text` | 1.4.4 | judge for clipping, hint for overlap | Set the root font size to 200% (`html { font-size: 200% }`, plus text zoom through CDP `Emulation.setPageScaleFactor` where pages use px). **Fail** when text in an `overflow: hidden` box gets cut off (`scrollHeight > clientHeight` and the box's text was fully visible before). **Hint** when two text boxes overlap that didn't before. Desktop only. |
| `pw-link-purpose` | 2.4.4, 2.4.9 (AAA) | judge, hint | A list of generic link text ("read more", "more", "click here", "here", "learn more", "find out more", "details", "view", "shop now"), English only. **2.4.4 fail** if a generic link has no `aria-label`, `aria-labelledby` or `aria-describedby`, and no enclosing sentence, list item, table cell or nearby heading that WCAG accepts as context. **Hint** when that context exists, for a person to check it's enough. **2.4.9 fail** if the same text goes to different destinations on one page, or for any generic link. The links list in the screen reader view (E) serves as the evidence. |
| `pw-alt-quality` | 1.1.1 | judge for the obvious cases, hint for the rest | **Fail:** alt text that is a file name (`.jpg`, `.png` and so on, `IMG_1234`, `DSC0001`, a hash) or a placeholder (`image`, `photo`, `picture`, `graphic`, `banner`, `untitled`, `alt`). **Hint:** alt starting "image of" or "picture of"; alt over 150 characters; the same alt on different images on one page, except inside a product grid; alt that repeats the link or caption text right next to it; the same `src` with different alt on different pages. |
| `pw-page-title` | 2.4.2 | judge, hint | Across pages: **fail** for an empty title, or a generic one ("Home", "Untitled", "Document", "Page", or only the site's name) on a page that isn't the home page. **Hint** when two pages with different main content share a title, or when the title shares no word with the page's `h1`. |
| `pw-language` | 3.1.1, 3.1.2 | judge for the page, hint for parts | Uses `franc`, which runs locally (C2). **3.1.1 fail** if 200 or more words of main text are clearly in a different language from `<html lang>`. **3.1.2 hint** for blocks of 30 or more words in another language with no `lang` on them or an ancestor. |
| `pw-autocomplete-purpose` | 1.3.5 | judge for strong matches, hint for the rest | Works out what a field asks for from its `type`, `name`, `id` and label words (email, phone or tel, given name, surname, postcode or zip, address line, country, organisation, card name). **Fail** when the field clearly collects that and has no `autocomplete`, or the wrong one. **Hint** for weaker matches. Skips search fields and fields inside a grid of filters. |
| `pw-label-in-name` | 2.5.3 | judge | Turns on axe's experimental `label-content-name-mismatch`, plus our own check: for links and buttons with visible text and an `aria-label`, **fail** when the accessible name doesn't contain the visible text (ignoring case and punctuation). |
| `pw-clickable-not-focusable` | 2.1.1, 4.1.2 | judge | Uses the CDP listeners helper. **Fail** for elements with `click`, `mousedown` or `pointerdown` listeners that aren't focusable and have no interactive role, and aren't inside a focusable element that has its own listener. This covers `div` and `span` buttons, swatch pickers and card links. |
| `pw-widget-keys` | 2.1.1, 4.1.2 | judge | For disclosure buttons (`aria-expanded`), tabs (`role=tab`), menu buttons and accordions outside the deny-list: focus, then press Enter, then Space (arrow keys for tabs). **Fail** if the click opens it but the keys don't, or if the content changes and `aria-expanded` or `aria-selected` doesn't. Runs inside `guarded()`, then puts things back. |
| `pw-colour-only` | 1.4.1 | hint | Uses the form-errors step. Flag invalid fields whose only visible change is colour: compare the screenshots before and after, and check whether new text or an icon appeared. Also flag links inside text where `link-in-text-block` passed only on colour contrast and there's no underline when hovered or focused. |
| `pw-reading-order` | 1.3.2 | hint | Compares the DOM reading order of main content blocks with their visual order (top to bottom, then by column). Flag blocks placed more than one screen above where they're read, or moved by CSS `order`, `flex-direction: *-reverse` or absolute positioning. Same idea as `pw-focus-order`, but for content. |
| `pw-dialog-focus` | 2.4.3, 2.1.2 | judge | Uses page states. When a dialog or drawer opens: **fail** if focus doesn't move into it, if Tab leaves it while it's modal (`aria-modal` or a background made inert), or if focus doesn't come back to the trigger after Escape or close. Also listed as "next" in `a11y.md`. |

Each one gets a fixture case, a `fixes.json` entry and `checks.json` wording, as in the earlier batches. Rules that only decide in English (`pw-link-purpose`) record no outcome on other pages.

#### C2. Free tools that run inside the worker

Nothing here charges per use. They cost image size, memory and scan time instead, so measure each one.
- **`franc`** (MIT, about 1 MB of data, pure JS) detects language for `pw-language`. Cheap, so use it.
- **Tesseract OCR (`tesseract.js` with the "fast" English data, roughly 15 MB).** Reconsider the earlier "no OCR" decision for two cases only: text inside banner images (1.4.5) and text over images when `pw-contrast-pixels` can't find the glyphs. Run it on at most 5 images per page, and only on full-tier pages. Decide after measuring image size and time; until then keep the existing hint.
- **A small local image model (CLIP, quantised ONNX, about 90 to 150 MB, CPU only).** It scores how well alt text matches its image, and that score could **sort** the 1.1.1 review list (worst matches first). It would never pass or fail anything. Leave it out of this round. Note it here in case C3 shows that sorting matters. Check `df -h` on the server and the worker's memory limit before trying it.

#### C3. Evidence collected during the scan, so a person answers in seconds

The by-hand panel already has steps and space for screenshots. The scan should fill that space itself, so a person looks at one panel instead of going to the site:

| Criterion | Evidence the scan collects |
|---|---|
| 1.1.1 | A grid of every distinct image across the scan (deduplicated by `src`), each with its alt text, page and `pw-alt-quality` flag. Flagged images come first. |
| 2.4.4, 2.4.9 | A table of distinct link text → destination → pages, with generic and duplicate text marked. |
| 2.4.2 | Every page's title next to its `h1`. |
| 2.4.6, 1.3.1 | The headings outline per page type (already in the page summary). |
| 1.4.1 | A greyscale screenshot of each page type (CSS `filter: grayscale(1)`). |
| 1.4.4 | A screenshot at 200% text size, with clipped boxes outlined. |
| 1.3.2, 2.4.3 | Tab order drawn as numbered dots over a screenshot. This was already proposed in `a11y.md` and the keyboard walk already has the order. |
| 2.4.7, 1.4.11 | A strip of cropped images, each element shown unfocused and then focused. |
| 3.3.1, 3.3.3 | The error messages the form-errors step found, with a screenshot of each form after the empty submit. |
| 1.2.x | Every player found, with a poster or thumbnail, and whether it has a captions track. |

Store the images in the existing shots table, keyed by scan and criterion. Each image costs space, so cap them at about 30 per criterion per scan and keep only the latest scan's set.

#### C4. Ask about each thing once, not each criterion every year

- **Answers per item, not only per criterion.** For 1.1.1 and 2.4.4, a person marks each image or link in the grid as fine or not. Key the answer on `src` plus alt (images) or text plus destination (links). The next scan asks only about items it hasn't seen before: "4 new images since the last check", not the whole criterion again. The criterion passes when every item has an answer and none failed. Where items aren't meaningful (2.2.x), the 12-month expiry stays.
- **Marking things stale.** A criterion is marked stale when its items change, not only after a release. Today's release, page-type and element-count signals stay as they are.
- **Known third-party widgets.** Add a small hand-curated list in `resources/a11y/widgets.json` of common embeds. Examples: YouTube, Vimeo, OneTrust, Cookiebot, Klaviyo, Trustpilot, Magento Luma's minicart and swatches. For each one, record which criteria it affects and the known answer, plus a version check where the vendor exposes one. The scan says "known: YouTube's player has captions controls; check the captions themselves". It never turns that into a pass on its own. Only structure is recorded, never a site's content.
- **Quicker answering in the panel.** Keyboard shortcuts (J/K to move, P/F/N for pass, fail, not on these pages) and answering several selected items at once.

### D. Touch devices

The mobile scan already uses `isMobile`, `hasTouch`, a phone user agent and a device scale factor of 2. It also checks gestures, target size, orientation and reflow. Additions:
- **Check what the emulation actually covers.** Add a test that `matchMedia('(hover: none)')` and `('(pointer: coarse)')` are true on the mobile viewport. If they aren't, set them with `Emulation.setEmulatedMedia` features. Don't assume either way.
- **Real taps.** On mobile, page states open menus, drawers and the basket with `page.touchscreen.tap()` (touch events), not mouse clicks. **Fail** (`pw-touch-only-hover`, 2.1.1 and 1.4.13) if a menu opens on desktop hover but not on a tap on mobile.
- **On-screen keyboard.** On mobile, focus each text field, shrink the viewport height by 45% (about what a phone keyboard takes), and **fail** 2.4.11 if the focused field ends up hidden behind a fixed footer or bar.
- **Swipe for real.** For carousels that `pw-gestures` found, drag with touch events (`Input.dispatchTouchEvent`). Record whether the slide changed, so the hint can say "swiping works; check the buttons or dots do the same".
- **More sizes.** A 360 px phone (common on Android) and a 768 px tablet with touch, as optional devices per site and off by default, because each one adds a full pass per page.
- **Safari's engine (WebKit through Playwright).** Not this round. `a11y.md` already covers why; it's a separate browser stack and a larger image.

### E. Screen reader

Today Guidepup's Virtual Screen Reader reads each page once, top to bottom, working out its announcements from the DOM. Changes:
- **Read from Chrome's accessibility tree.** Use `Accessibility.getFullAXTree` over CDP, or `page.accessibility.snapshot({ interestingOnly: false })`. That's what NVDA, JAWS and VoiceOver receive from Chrome, so names and roles come from the browser's own work: CSS generated content, `aria-hidden`, `display: contents` and shadow DOM. It takes milliseconds, not up to 20 s. Generate the "link, Pricing" lines ourselves in the same wording as today. During calibration, run both and compare. Drop Guidepup once they agree on the 11 sites, or keep it only for its wording.
- **Navigate the way screen reader users do.** Few read top to bottom. Record, per page:
  - **lists**: headings, landmarks, links (out of context, which is the evidence for 2.4.4 and 2.4.9) and form fields, as a screen reader's rotor or elements list shows them;
  - **Tab mode**: the announcement at each Tab stop (role, name, state, description), merged into the keyboard walk. **Fail** 4.1.2 when a focused element has no name, or has a widget role but its state (`aria-expanded`, `aria-checked`, `aria-selected`) is missing;
  - **actions**: for disclosures, tabs and dialogs that `pw-widget-keys` and `pw-dialog-focus` touch, the tree before and after. **Fail** when the state the user would hear doesn't change. Record what a live region announced (the status-messages recorder already sees the text).
- **The screen reader view in the app** gets a tab for each mode (Read, Headings, Landmarks, Links, Forms, Tab), so a person checks 1.3.1, 2.4.6 and 4.1.2 from there.
- **Real VoiceOver or NVDA:** unchanged from `a11y.md`. It would be an opt-in runner on a Mac for a few key journeys a month, not every page. Not this round.

### Order of work

Reordered 2026-11-30: fewer questions for a person comes before more speed work. It was the bigger complaint, and once the settle change was in, the speed left to win was mostly on full-tier pages.

1. ~~`a11y:timings` plus the System status table~~ and ~~settle by quiet~~: done, live 2026-11-30 (`fc5f5d1`). After a week of live scans, read `a11y:timings` and check its order against the measurements in A.
2. C1 rules that settle questions now left to a person, in this order, each with a broken and a fixed fixture and a calibration run before shipping:
   1. ~~`pw-contrast-pixels`~~: done, live 2026-11-30 (`2b3a869`, `0776f26`). See "How `pw-contrast-pixels` turned out" below.
   2. ~~`pw-link-purpose`, `pw-alt-quality`, `pw-page-title`~~: done, live 2026-11-30 (`a3874b6`). See "How the link, alt and title rules turned out" below.
   3. ~~`pw-label-in-name`, `pw-clickable-not-focusable`, `pw-widget-keys`~~: done, live 2026-12-01 (`06892f4`). See "How the control rules turned out" below.
   4. ~~`pw-dialog-focus`~~: built and calibrated 2026-12-01, not yet deployed. See "How `pw-dialog-focus` turned out" below. Then the rest of C1.
3. Reliability: steady pages, scanning a page again when checks time out (and when two runs disagree), showing which checks didn't finish, weekly calibration. Calibration should note that Wikipedia shows its fundraising banner (`.frb-*`) on some loads and not others, so its counts vary.
4. Speed, guided by the live timings: reduced motion in a second tab, then fewer look-alikes in hover and changing controls. Time again on the calibration sites.
5. C3 evidence and C4 per-item answers (app and UI work).
6. Touch (D), then the screen reader navigation modes (E).

### How `pw-contrast-pixels` turned out

Built 2026-11-30 in `lab-worker/a11y-contrast.js`, run as the step "contrast over images" right after the page summary (every tier, both devices, before anything opens menus or outlines elements).

- **What it measures.** The elements axe leaves as `color-contrast` "needs review" (not ones seen only in a page state, frames or shadow DOM), up to 30 a page. It groups them by where they are on the page and scrolls each group into view. Then it takes three pictures of the area: as it is, with the text `color: transparent`, and as it is again. Pixels that changed between the first two are the letters, and the second picture gives what's under them. The text colour comes from the style when it's plain. It is read from the picture when there's opacity, a blend mode, a filter, gradient text, or inner text in another colour.
- **Decisions.** **Pass** when the faintest tenth of the letters clears the ratio by 0.2. Over a flat background with a known colour, the ratio itself is enough. **Fail** when more than half the letters are under the ratio, but only with a known colour, never one read from the picture. Otherwise **review**, with the numbers in the reason. Large text is 24 px, or 18.66 px and bold.
- **Two rules.** `pw-contrast-pixels` (1.4.3) and `pw-contrast-pixels-enhanced` (1.4.6) come from the same measurement. axe marks text it can't judge at AA as *passed* for its AAA rule (`color-contrast-enhanced`), so before this, AAA contrast over images always looked fine.
- **Left with axe.** Text it can't find in the picture (clipped in a carousel, covered, or only drawn on hover) stays in axe's "needs review" list, because axe's reason says more. So does any changed area that didn't move towards the text's colour.
- **Moving backgrounds.** A video or slideshow behind the text goes to review with its own reason. It gets one second look after 400 ms first, so a page still loading images isn't mistaken for one.
- **Calibration (light tier, 8 sites, desktop and mobile).** gov.uk: nothing to do. Gymshark: menu text over the hero video goes to review. Allbirds: small text over the hero photo fails at AA (half the letters under 4.01:1), and the h1 goes to review. BBC: a label over a photo fails at 3.13:1, three more go to review. Wikipedia, Patagonia, IKEA and Airbnb pass or leave the rest with axe. Before the fixes below, it gave a false 1:1 failure on an Allbirds button only drawn on hover, and moved clipped carousel text from axe's list to its own.
- **Time.** 0.4 to 2.4 s a page, usually about 1 s; nothing when axe has nothing to review.

### How the link, alt and title rules turned out

Built 2026-11-30. The link and alt rules are in `lab-worker/a11y-text.js` (the text checks step, about 20 to 140 ms a page). The title rule is in `CrossPage.php`, which reads the title and first `h1` that the page summary now records.

- **`pw-link-purpose` (2.4.4) and `pw-link-purpose-only` (2.4.9), English pages only.** These look at generic link text such as "read more", "learn more", "view all" or "here". Menus and toggles (`aria-expanded`, `aria-haspopup`, `aria-controls`, `role=button`) are skipped, so the BBC's "More" buttons are left alone.
  - The name comes from `aria-label`/`labelledby` first.
  - A generic link with a description, or a title of more than two words, goes to review.
  - Otherwise a person reviews the context when there is some: a sentence, list item or cell with three or more other words, or the last heading before the link within four levels. With no context it fails.
  - At AAA, every generic link fails.
  - The same text going to different places goes to review. Names without two letters, such as footnote numbers, are left out.
  - Pages in other languages record no outcome for either rule.
- **`pw-alt-quality` (1.1.1), any language.**
  - **Fail:** file names (extensions, `IMG_`/`DSC`/`PXL` with digits, hashes, UUIDs, `name_800x600`) and placeholders. That covers the whole alt being "image", "photo" and so on, `[...]`, `{{...}}`, lorem ipsum, "tbc" and "todo".
  - **Review:** alt that starts "image of" and the like; alt that repeats the link text or caption next to it; the same alt on different images outside links.
  - The planned review of alt over 150 characters was dropped: the BBC's long, careful alts gave 15 reviews on one page.
- **`pw-page-title` (2.4.2), across pages.**
  - **Fail** on a page other than the home page whose title is generic ("Home", "Untitled" and so on), is only the site's name, or is the home page's title over a different heading.
  - **Review** when a title shares no word with the page's heading or address, or when two pages share a title but have different headings.
  - Plurals match ("Sofa" and "Sofas"), and the home page is never compared with its heading, which is often a slogan.
  - The home page is "/", typed Home, or else the shortest address (`/gb/en/`).
  - The site's name is a title part repeated on most pages that is also seen beside something else, so blocked pages that all share one title aren't counted as "only the site's name".
  - Error and bot-check titles (403, 404, "error", "access denied", "request could not be satisfied" and so on) are left out.
  - Scans from before titles were recorded give no outcome.
- **Calibration (8 sites, light tier, desktop).**
  - gov.uk: nothing.
  - IKEA:
    - two `[unpopulated]` alts fail;
    - "Learn more" links under headings go to review;
    - the link "here." with only a heading for context goes to review.
  - BBC:
    - "View more" links go to review (they rely on the story's heading);
    - "Image of…" alts go to review;
    - repeated alts on different photos go to review.
  - Gymshark:
    - "View All" goes to review;
    - image alts that repeat their link's text go to review;
    - at AAA, colour variants share a product name (up to 15 reviews a page).
  - Wikipedia: AAA reviews only (8 to 15 a page). Six "archive" links are real; image and caption pairs linking to the File and article pages are noise, but they are only reviews.
  - Titles:
    - every site gave "looked", except one review for Patagonia's bot-check page ("We're working on it.");
    - before the fixes above, gov.uk's and IKEA's home pages, IKEA's "Sofa…" page and Allbirds' "Our Story" went to review;
    - Patagonia's blocked pages and Screwfix's 403 page failed.

### How the control rules turned out

Built 2026-12-01 in `lab-worker/a11y-input.js`, desktop only.

- **`pw-label-in-name` (2.5.3), every tier.**
  - Covers links, buttons and other controls named by `aria-label` or `aria-labelledby`.
  - The visible text leaves out screen-reader-only text (1 px boxes, `clip`, `clip-path: inset(50%)`) and icon-font characters.
  - **Fail** when the name holds none of the visible words. **Review** when it holds some of them, or when the visible text is more than eight words (a whole card).
  - Labels under two letters are skipped, as is a name shown more than once (a scrolling ticker).
  - Instead of axe's experimental `label-content-name-mismatch`, we use our own check, which can tell screen-reader-only text apart from what's shown.
- **`pw-clickable-not-focusable` (2.1.1), every tier.**
  - Looks for up to 150 elements with a pointer cursor (where the parent has none), an `onclick`, a control role, or a React or Vue click handler, on something that can't get keyboard focus.
  - Skips:
    - anything inside something focusable, or holding something focusable (a card whose link is the way in);
    - labels;
    - items of a tab list, menu, list box or grid (roving tabindex);
    - disabled controls;
    - anything over half the screen (backdrops);
    - drag areas, which the gestures check covers.
  - **Fail** when DevTools reports a click, press or release listener, or a framework handler, or for a control role.
  - **Review** when a link or button in the same small wrapper might do the same, or when there's only a pointer cursor.
- **`pw-widget-keys` (2.1.1) and `pw-widget-state` (4.1.2), standard and full tiers.**
  - Tests up to five widgets with `aria-expanded`, and unselected tabs (one per tab list), skipping native buttons and those in forms. It never touches anything that buys, removes or signs out, or links to another page.
  - Each widget is focused only if Tab reaches it, then Enter is pressed, then Space. A tab outside the Tab order is tried with the arrow keys from the selected tab.
  - Only if the keys did nothing does the check click the widget.
  - **Keys fail:** a click opened it but the keys didn't.
  - **State fail:** content was shown or hidden but `aria-expanded` didn't change, or a tab's panel changed but no `aria-selected` did.
  - Runs inside `guarded()`, and each widget is put back afterwards: the same action again, or a click on the tab that was open.
- **Calibration (9 sites, desktop).**
  - Real failures:
    - OneTrust's cookie links on Gymshark ("Cookie Policy" named "More information about your privacy") and IKEA (named only ", opens in a new tab");
    - Airbnb's language and currency buttons ("English (GB)" named "Choose a language"). It's arguable, since the text is a current value, but it's a fail by the letter;
    - Gymshark's `role=button` description that can't get focus.
  - Before the fixes, disabled carousel buttons at the BBC and Gymshark went to review, and Gymshark's ticker went to review.
  - No widget-key or widget-state failures on these sites.
  - John Lewis didn't load (an HTTP/2 error).
- **Time.**
  - Label in name and clickable: 3 to 45 ms a page.
  - Widget keys: 0.6 to 3.3 s a page with widgets (Wikipedia is the slowest), and nothing on pages without them.

### How `pw-dialog-focus` turned out

Built 2026-12-01 in `lab-worker/a11y-input.js` as the step "dialogs", run after the widget keys on standard and full tiers, desktop only.

- **Two rules.** `pw-dialog-focus` (2.4.3) covers focus not moving into a dialog, Tab leaving a modal one, and focus not coming back to the button. `pw-dialog-trap` (2.1.2) covers a modal dialog that closes with neither Escape nor a close button pressed with Enter. They're split so each failure counts against its own criterion.
- **Which buttons.**
  - Up to three focusable buttons that open a dialog: `aria-haspopup="dialog"` first, then `aria-controls` pointing at a dialog, then header buttons named search, basket, menu, filters, store, language and the like. Never ones that buy, remove or sign out.
  - Only a newly shown `role=dialog`, `alertdialog`, `<dialog open>` or `aria-modal` element counts as a dialog; panels without a dialog role aren't judged.
  - Modal means `aria-modal="true"`, `:modal` (from `showModal()`), or everything else on the page made inert or `aria-hidden`.
- **How.**
  - Inside `guarded()`, the check focuses the button and presses Enter, then waits up to 0.6 s for the dialog.
  - It checks focus, then Tabs through a modal one; Tab reaching the page itself (past the end) doesn't count as leaving.
  - It presses Escape, then the close button with Enter, and checks focus is back on the button.
  - A dialog that still won't close is clicked shut; if that fails, the page is reloaded before the next checks.
  - `signals.dialogs` records how many buttons were tried and how many opened a dialog.
- **Test page.** Fails one dialog for each problem (focus not moving in, Tab leaking out, focus not returned, no keyboard way out). Passes a good one and a native `<dialog>` opened with `showModal()`. The extras test page's basket drawer now fails too: it's a dialog that doesn't take focus.
- **Calibration (12 pages).**
  - IKEA's language, postcode and store dialogs pass, as does one Allbirds dialog.
  - gov.uk's three header toggles open panels, not dialogs, so there's no outcome.
  - Gymshark's mini-cart, Allbirds' quick view and policy modals, and the BBC's modal aren't opened by a button the check picks, so there's no outcome. Next and Argos blocked the scan.
  - No false failures, and no dialog was left open.
- **Time.** Up to 2 s a page with candidates (gov.uk: three toggles that opened nothing), about 0.3 to 1.7 s otherwise, and nothing without candidates. Six dialogs on the test page take 4.8 s.

### Decisions needed

- Whether OCR earns its image size (C2). Measure first.
- Whether the extra 360 px and 768 px devices are offered per site.
- The steady-page block list for chat and ad hosts: keep it short, and say on each scan that they were blocked.
