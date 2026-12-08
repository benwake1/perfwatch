# Accessibility scanner calibration

Every week GitHub Actions scans the same 11 public pages, at desktop and mobile sizes, with PerfWatch's accessibility scanner (the code in [`lab-worker/`](https://github.com/benwake1/perfwatch/tree/main/lab-worker), as it is on `main`) and publishes what it found here. It's how we check the scanner on real sites, not just on test pages, and you can check it too.

The pages are from sites that take care over accessibility (they have few real problems, so anything flagged there is the first place to look for a mistake of ours) and busy shops (pop-ups, carousels, menus and drawers, where checks most often go wrong).

Failures are counted at WCAG levels A and AA, which most laws and accessibility policies ask for, and AAA apart: W3C doesn't recommend requiring AAA for whole sites, and few sites meet all of it.

**This isn't a judgement of these sites.** It's one automated scan of one page each, and automated checks find only some accessibility problems. Something counted as failing here may be a real problem, or a mistake of ours: each new rule is tried on these pages before it ships, and a failure we found to be wrong is fixed before release.

## Latest run: 2026-12-08

- Scanner code: [`e0dcd22`](https://github.com/benwake1/perfwatch/commit/e0dcd2234b47ddee58aea2e2705a6bf8ff0418aa); axe-core 4.14.0
- Pages that loaded: 20 of 22 page scans
- Known-answer tests: all 87 passed. These scan test pages with problems put there on purpose, next to correct markup that looks like them, and check each problem is found and the correct markup isn't flagged.

| Page | Size | Rules failing (A, AA) | Elements failing (A, AA) | Elements failing AAA | To check by hand | Scan time | Checks that didn’t finish |
|---|---|---:|---:|---:|---:|---:|---|
| gov.uk | desktop | 0 | 0 | 62 | 97 | 13 s | none |
| gov.uk | mobile | 0 | 0 | 62 | 68 | 7 s | none |
| bbc.co.uk | desktop | 2 | 28 | 53 | 86 | 25 s | none |
| bbc.co.uk | mobile | 3 | 28 | 25 | 80 | 11 s | none |
| en.wikipedia.org/wiki/Web_accessibility | desktop | 7 | 35 | 267 | 320 | 51 s | screenshots |
| en.wikipedia.org/wiki/Web_accessibility | mobile | 2 | 2 | 107 | 12 | 9 s | none |
| developer.mozilla.org/en-US/ | desktop | 1 | 12 | 63 | 18 | 12 s | none |
| developer.mozilla.org/en-US/ | mobile | 1 | 12 | 54 | 3 | 6 s | none |
| w3.org/WAI/ | desktop | – | – | – | – | 2 s | Didn’t load: The page answered 403 |
| w3.org/WAI/ | mobile | – | – | – | – | 2 s | Didn’t load: The page answered 403 |
| screwfix.com | desktop | 7 | 48 | 132 | 67 | 14 s | none |
| screwfix.com | mobile | 3 | 10 | 57 | 42 | 13 s | none |
| allbirds.co.uk | desktop | 4 | 5 | 30 | 35 | 23 s | none |
| allbirds.co.uk | mobile | 3 | 5 | 27 | 17 | 10 s | none |
| johnlewis.com | desktop | 2 | 2 | 54 | 58 | 22 s | none |
| johnlewis.com | mobile | 0 | 0 | 22 | 3 | 11 s | none |
| ikea.com/gb/en/ | desktop | 5 | 9 | 53 | 112 | 27 s | none |
| ikea.com/gb/en/ | mobile | 0 | 0 | 50 | 90 | 14 s | none |
| nhs.uk | desktop | 0 | 0 | 44 | 28 | 10 s | none |
| nhs.uk | mobile | 0 | 0 | 53 | 4 | 8 s | none |
| github.com | desktop | 4 | 24 | 81 | 229 | 54 s | none |
| github.com | mobile | 3 | 10 | 64 | 116 | 20 s | none |

"To check by hand" counts elements a check couldn't decide on its own; the app lists them for a person to look at and never counts them as failures.

## Rules that failed

Rules starting `pw-` are PerfWatch's own; the rest are axe-core's.

| Rule | Level | What it checks | Page scans | Elements | Where |
|---|---|---|---:|---:|---|
| `label-content-name-mismatch` | A | Elements must have their visible text as part of their accessible name | 9 | 68 | bbc.co.uk, en.wikipedia.org/wiki/Web_accessibility (desktop), screwfix.com, johnlewis.com (desktop), ikea.com/gb/en/ (desktop), github.com |
| `target-size` | AA | All touch targets must be 24px large, or leave sufficient space | 7 | 48 | en.wikipedia.org/wiki/Web_accessibility (desktop), developer.mozilla.org/en-US/, screwfix.com, github.com |
| `pw-contrast-pixels` | AA | Text needs a contrast of at least 4.5:1 with what’s behind it, 3:1 when large (PerfWatch check: text over images or gradients, measured from the page’s pixels) | 4 | 20 | screwfix.com, allbirds.co.uk |
| `pw-text-spacing` | AA | Text must not be cut off when people increase line, letter and word spacing (PerfWatch check) | 3 | 16 | en.wikipedia.org/wiki/Web_accessibility (desktop), screwfix.com (desktop), github.com (desktop) |
| `pw-hover-content` | AA | Content shown on hover or focus must close with Escape, stay while the pointer is over it, and not vanish by itself (PerfWatch check) | 3 | 3 | allbirds.co.uk (desktop), johnlewis.com (desktop), ikea.com/gb/en/ (desktop) |
| `link-in-text-block` | A | Links must be distinguishable without relying on color | 2 | 4 | en.wikipedia.org/wiki/Web_accessibility |
| `frame-title` | A | Frames must have an accessible name | 2 | 3 | bbc.co.uk |
| `pw-reflow` | AA | Content must fit 320 CSS pixels wide without scrolling sideways (PerfWatch check) | 2 | 2 | allbirds.co.uk (mobile), github.com (mobile) |
| `pw-focus-obscured` | AA | Focused elements must not be hidden behind sticky headers, footers or banners (PerfWatch check) | 1 | 25 | screwfix.com (desktop) |
| `color-contrast` | AA | Elements must meet minimum color contrast ratio thresholds | 1 | 15 | en.wikipedia.org/wiki/Web_accessibility (desktop) |
| `link-name` | A | Links must have discernible text | 1 | 6 | en.wikipedia.org/wiki/Web_accessibility (desktop) |
| `aria-valid-attr-value` | A | ARIA attributes must conform to valid values | 1 | 3 | allbirds.co.uk (mobile) |
| `pw-dialog-focus` | A | When a dialog opens, focus must move into it, stay inside while it’s modal, and go back to the button that opened it when it closes (PerfWatch check: opened with Enter, closed with Escape) | 1 | 3 | ikea.com/gb/en/ (desktop) |
| `pw-focus-visible` | AA | Keyboard focus must be visible (PerfWatch check: nothing changed when the element got focus) | 1 | 3 | github.com (desktop) |
| `pw-alt-quality` | A | Text alternatives must describe the image, not name its file or say only “image” (PerfWatch check) | 1 | 2 | ikea.com/gb/en/ (desktop) |
| `pw-label-in-name` | A | A control’s accessible name must contain the text it shows, so speech users can say what they see (PerfWatch check: aria-label or aria-labelledby that leaves out the visible words) | 1 | 2 | screwfix.com (desktop) |
| `button-name` | A | Buttons must have discernible text | 1 | 1 | bbc.co.uk (mobile) |
| `definition-list` | A | <dl> elements must only directly contain properly-ordered <dt> and <dd> groups, <script>, <template> or <div> elements | 1 | 1 | en.wikipedia.org/wiki/Web_accessibility (desktop) |
| `label` | A | Form elements must have labels | 1 | 1 | en.wikipedia.org/wiki/Web_accessibility (mobile) |
| `pw-autocomplete-purpose` | AA | Fields that ask for the person’s own details need the right autocomplete value, so browsers can fill them in (PerfWatch check: what a field asks for, from its type, name and label) | 1 | 1 | allbirds.co.uk (desktop) |
| `pw-keyboard-trap` | A | Keyboard focus must be able to move away from every element (PerfWatch check: Tab stayed put) | 1 | 1 | ikea.com/gb/en/ (desktop) |
| `pw-non-text-contrast` | AA | Form field edges, icons and focus indicators need a contrast of at least 3:1 with what’s next to them (PerfWatch check) | 1 | 1 | screwfix.com (desktop) |
| `pw-on-input` | A | Changing a select, checkbox or radio button must not load a page or submit a form by itself (PerfWatch check: requests blocked, nothing sent) | 1 | 1 | allbirds.co.uk (desktop) |
| `pw-target-size-enhanced` | AAA | Controls should be at least 44 by 44 CSS pixels (PerfWatch check; links in a sentence and controls the browser draws are exempt) | 20 | 495 | gov.uk, bbc.co.uk, en.wikipedia.org/wiki/Web_accessibility, developer.mozilla.org/en-US/, screwfix.com, allbirds.co.uk, johnlewis.com, ikea.com/gb/en/, nhs.uk, github.com |
| `color-contrast-enhanced` | AAA | Elements must meet enhanced color contrast ratio thresholds | 16 | 723 | gov.uk, bbc.co.uk (desktop), en.wikipedia.org/wiki/Web_accessibility, developer.mozilla.org/en-US/, screwfix.com, johnlewis.com (desktop), ikea.com/gb/en/, nhs.uk, github.com |
| `pw-contrast-pixels-enhanced` | AAA | Text needs a contrast of at least 7:1 with what’s behind it, 4.5:1 when large (PerfWatch check: text over images or gradients, measured from the page’s pixels) | 8 | 58 | en.wikipedia.org/wiki/Web_accessibility, screwfix.com, allbirds.co.uk, github.com |
| `pw-visual-presentation` | AAA | Paragraphs should not be justified, should have line spacing of at least 1.5, and lines of no more than 80 characters (PerfWatch check) | 4 | 36 | bbc.co.uk (desktop), developer.mozilla.org/en-US/ (desktop), nhs.uk (desktop), github.com (desktop) |
| `pw-link-purpose-only` | AAA | A link’s text should say where it goes on its own (PerfWatch check: links like “read more”, and the same text going to different places; English pages only) | 4 | 18 | screwfix.com (desktop), johnlewis.com (desktop), ikea.com/gb/en/ (desktop), github.com (desktop) |
| `pw-focus-obscured-enhanced` | AAA | Focused elements should not be even partly hidden behind sticky headers, footers or banners (PerfWatch check) | 3 | 30 | bbc.co.uk (desktop), screwfix.com (desktop), allbirds.co.uk (desktop) |

## History

| Run | Scanner code | axe-core | Pages loaded | Elements failing (A, AA) | Elements failing AAA | To check by hand | Average scan time |
|---|---|---|---:|---:|---:|---:|---:|
| [2026-12-08](runs/2026-12-08.jsonl) | [`e0dcd22`](https://github.com/benwake1/perfwatch/commit/e0dcd2234b47ddee58aea2e2705a6bf8ff0418aa) | 4.14.0 | 20 of 22 | 230 | 1360 | 1485 | 18 s |

## The data

Each run is one file in [`runs/`](runs), one JSON line per page and size: the rule ids with how many elements failed and how many need checking by hand, the scanner code and axe-core version, how long the scan took and any checks that didn't finish.

To scan the same pages yourself, from a clone of PerfWatch: `make a11y-calibrate` (`node calibrate.js` in the lab-worker image).

