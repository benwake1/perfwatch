# Accessibility scanner: automating the "needs a person" criteria

Status: plan, not started; decisions agreed (see the end). Branch `a11y-scanner` (last commit `f0596aa`). Nothing deployed; don't deploy until we're happy it's correct.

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
