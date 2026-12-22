# Lumora Gallery — Theme Development Guide

This guide covers everything needed to build a Lumora theme, with a focus on
the built-in dark mode system. The bundled Lumora Classic theme
(`themes/lumora-classic/`) is the reference implementation referred to throughout —
read this guide for the underlying mechanics, then look at its
`template.html`/`style.css` for a complete working example.

---

## What a theme needs

| File | Required | Notes |
|---|---|---|
| `template.html` | **Yes** | Must include `{CONTENT}` at minimum |
| `*.css` | No | Linked from `template.html` via `{THEME_URL}` |
| `theme.php` | No | Loaded before token replacement; can define helper functions |
| `README.md` | No | Documentation only |

Lumora discovers any folder inside `themes/` that contains a `template.html`
file — no registration step is required. The active theme is chosen in
**Admin → Configuration**.

### Template tokens

| Token | Contains |
|---|---|
| `{CHARSET}` | Always `utf-8` |
| `{PAGE_TITLE}` | Page-specific prefix, e.g. `"Season 1 — "` |
| `{GALLERY_NAME}` | Gallery name from config |
| `{GALLERY_DESCRIPTION}` | Gallery description from config (may be empty) |
| `{THEME_URL}` | URL to this theme's directory, with trailing slash |
| `{BASE_URL}` | Gallery root URL, with trailing slash |
| `{LUMORA_VERSION}` | Version string, e.g. `"1.9.2"` |
| `{NAVIGATION}` | Site nav links (Home/Latest/Most Viewed/Random) — renders as `<ul class="navbar-nav"><li class="nav-item"><a class="nav-link">`; restyle those generic classes in your theme's CSS rather than hand-building the links, so the "Most Viewed" link keeps carrying the current album/category forward (LG-33) — see `lumora-classic`'s `style.css` for an example of restyling them to a custom look |
| `{ADMIN_LINK}` | Admin panel `<a>` link (empty for non-admin visitors) |
| `{POWERED_BY}` | "Powered by Lumora Gallery" credit (empty when disabled in config) |
| `{CONTENT}` | Main page HTML |
| `{COLOR_MODE_INIT}` | Inline `<script>` that must go first inside `<head>` — see below |
| `{COLOR_MODE_TOGGLE}` | Toggle button HTML — place it in the nav area |

A theme can identify itself with a CSS header comment at the top of its
primary stylesheet (the first `{THEME_URL}*.css` link in `template.html`):

```css
/*
 * Theme Name: My Theme
 * Author: Your Name
 * Design URI: https://example.com
 */
```

`Theme Name`, `Author`, and `Design URI` are optional; when present they
appear in the Active Theme dropdown and in Admin → Configuration →
Appearance.

---

## Theme metadata and screenshots

A theme can optionally declare itself via a CSS header comment at the top of its primary
stylesheet (the first `{THEME_URL}*.css` link found in `template.html`), in the same spirit
as WordPress theme headers:

```css
/*
 * Theme Name: My Theme
 * Author: Your Name
 * Design URI: https://example.com
 * Version: 1.0.0
 * Requires at least: 1.19.1
 */
```

Recognized fields are `Theme Name`, `Author`, `Design URI`, `Version` and `Requires at least`.
When present, they're shown on the theme's card and details modal in Admin → Appearance. The
header is entirely optional — themes without one still work normally, falling back to the folder
name. `Version` and `Requires at least` (the minimum Lumora Gallery version) are only used for
GitHub updates of the bundled theme; a theme without a `Version` is "unversioned" and is never
offered one. Bump `Version` whenever a bundled theme's files change.

Screenshot discovery follows the same convention: a file named `preview.*`, `thumbnail.*`,
or `screenshot.*` (jpg/jpeg/png/webp/avif) in a theme's folder becomes its card thumbnail, in
that priority order; numbered variants (`screenshot-2.jpg`, `screenshot-3.webp`, …) are
picked up too and shown together in the details modal's screenshot gallery. A theme with no
screenshot file gets a neutral placeholder card image instead of a broken image icon.

**Admin-only theme preview.** A logged-in administrator can append `?theme=folder-name` to
any public gallery URL — the home page, a category page, or an album page — to render that
theme for the current request only; the site's configured theme is never changed and no
other visitor is affected. An unknown or invalid folder name falls back to the real active
theme with an admin-only notice explaining why; a valid preview shows a small admin-only
banner as a reminder it's temporary. The preview follows you as you keep browsing: every nav
link, breadcrumb, category/album card, pagination link, and sort control generated while a
preview is active carries the `theme` parameter forward, so navigating between categories
and albums stays on the previewed theme for the whole session instead of reverting after one
click. Every theme card in Admin → Appearance includes a **Preview** button that opens this
URL in a new tab — the fastest way to see your theme changes take effect while developing it.

---

## Dark mode architecture

Lumora's dark mode is built entirely on **Bootstrap 5.3's native
`data-bs-theme` attribute** plus a small set of CSS custom properties per
theme. There are no separate light/dark stylesheets to maintain.

### How it works

1. **`{COLOR_MODE_INIT}`** — an inline `<script>` that must be the *first*
   thing inside `<head>`, before any stylesheet link. It resolves the
   visitor's preference and sets `data-bs-theme="dark"` or
   `data-bs-theme="light"` on `<html>` before first paint, so there is no
   flash of the wrong theme. Resolution order:
   1. The visitor's explicit `localStorage` preference (`auto` / `light` / `dark`)
   2. The logged-in user's per-account database preference (admin panel only)
   3. The site-wide `default_color_mode` config value
   4. The system preference via `prefers-color-scheme: dark`
2. **`{COLOR_MODE_TOGGLE}`** — a button that cycles Auto → Dark → Light →
   Auto and persists the choice to `localStorage`. Place it in the nav area,
   typically next to `{ADMIN_LINK}`.
3. **CSS custom properties** — every colour a theme uses should be a
   variable defined once in `:root` (light defaults) and overridden inside
   `html[data-bs-theme="dark"] { ... }`. Because the attribute lives on
   `<html>`, the override cascades to the entire page automatically —
   component rules never need a `dark` variant of their own; they just
   reference the variable.

### Minimal example for a new theme

```css
:root {
  color-scheme: light dark;

  --my-bg:     #ffffff;
  --my-text:   #212529;
  --my-accent: #4a1f6e;
}

html[data-bs-theme="dark"] {
  color-scheme: dark;

  --my-bg:   #1a1a1a;
  --my-text: #e8e8e8;
  /* --my-accent usually stays the same in both modes unless it needs
     more contrast against a dark background */
}

body {
  background: var(--my-bg);
  color: var(--my-text);
}
```

The `color-scheme` declaration is not optional decoration — without it,
native browser UI (scrollbars, form control chrome, date pickers) stays
light even when your theme is dark. Set it once in `:root` as `light dark`
(tells the browser both are supported) and override it to the single active
value inside your `html[data-bs-theme="dark"]` block.

### Inherit the standard variables where possible

The bundled Lumora Classic theme uses generic `--lum-*` tokens (`--lum-bg`,
`--lum-surface`, `--lum-border`, `--lum-text`, `--lum-muted`,
`--lum-head-text`, `--lum-accent`, plus semantic tint tokens like
`--lum-card-tint-blue`) — a good starting point to copy from for a clean,
neutral theme.

New themes should pick **one** prefix and use it consistently rather than
hard-coding hex colours inside component rules. Hard-coded colours are the
single most common reason a theme breaks in dark mode — a color that looks
fine on a white card becomes unreadable once `--*-bg` flips dark, and every
occurrence has to be found and fixed individually instead of overridden in
one place.

### Required Lumora CSS classes

Whatever variable names a theme chooses internally, it must still style the
public Lumora component classes so a visitor gets a working gallery in both
modes: `.lum-thumbgrid` / `.lum-thumb-item` / `.lum-thumb-caption` (thumbnail
grid), `.lum-catgrid` / `.lum-catcard` / `.lum-catlist` (album & category
grids/lists), `.lum-section-title`, `.lum-stat-box`, `.lum-album-desc` /
`.lum-cat-desc`, `.lum-sort-bar`, `.lum-pagination`, `.breadcrumb`,
`.lum-who-is-online`, `.lum-empty`. See `themes/lumora-classic/style.css` for the
full reference implementation — it is organised under named section banners
(Layout, Typography, Navigation, Albums & Categories, Image Pages, Forms,
Buttons, Tables, Messages, Utility Components, Media, Loading indicator,
Print styles, Responsive) that a new theme can mirror.

---

## Accessibility checklist

Run through this list before shipping a theme, in both light and dark mode:

- **Contrast** — body text, muted/small text, and link colours should meet
  WCAG AA (4.5:1 for normal text, 3:1 for large text) against their
  background in both modes. Card tint backgrounds (used behind
  `.lum-card-images`, `.lum-card-views`, etc.) need enough contrast against
  the text colour drawn on top of them, not just against the page background.
- **Icons** — any inline SVG icon should use `fill="currentColor"` (never a
  hard-coded hex fill) so it automatically follows the surrounding text
  colour in both modes. The bundled Lumora Classic theme's icons (the
  online-visitors icon, the category/album placeholder icon, and the
  PhotoSwipe download-button icon) already follow this pattern.
- **Forms and buttons** — verify `.form-control`, `.form-select`,
  `.form-check-input`, and both `.btn-primary` / `.btn-outline-primary` read
  clearly against your dark background token, including the focus ring
  (`box-shadow` on `:focus`) and the disabled state (`opacity` should still
  leave text legible, not just faded to invisible).
- **Focus outlines** — do not add `outline: none` to interactive elements
  without supplying a visible replacement focus style. Neither bundled theme
  suppresses the default focus outline; Bootstrap's own focus-visible styles
  are sufficient as long as a theme doesn't override them away.
- **Hover states** — check `.lum-catcard:hover`, `.lum-thumb-item:hover`,
  and `.lum-catlist-row:hover` remain visually distinct from the resting
  state in dark mode; a hover tint calculated for a light background can
  disappear entirely on a dark one.
- **Code blocks and tables** — `pre`/`code` and `.table` should read cleanly
  in both modes; reuse the same variable set as the rest of your content
  area rather than a separate hard-coded scheme.
- **Galleries and captions** — thumbnail captions (`.lum-thumb-caption`)
  sit on a slightly different background from the card itself
  (`--lum-thumb-cap-bg` / `--fs-thumb-cap-bg`); make sure that background
  still contrasts with the surrounding card in dark mode.
- **Modal dialogs** — neither bundled theme currently uses a Bootstrap
  modal on the public site, so no custom modal styling exists yet. If a
  future component or third-party theme adds one, Bootstrap 5.3's own
  dark-mode-aware modal styles apply automatically as long as
  `data-bs-theme` is set on `<html>` (which it always is) and the modal
  markup isn't given hard-coded background/text colours of its own.

---

## Nice-to-have patterns

### Smooth mode transitions (without a flash on first load)

Only add a CSS `transition` for colour/background changes **after** the
page has already painted once — never inside `{COLOR_MODE_INIT}` itself, or
the very first paint will visibly animate from the browser's default white
background to your theme's colours. The bundled toggle script demonstrates
the correct pattern: it sets `document.documentElement.style.transition`
immediately before switching `data-bs-theme`, inside the toggle's `click`
handler only, so the *first* page load is instant and only manual
switches animate.

### Theme-aware logo (light/dark variants)

There is no dedicated `{LOGO_URL}` token — add your logo markup directly to
`template.html` (the sanctioned customisation point for markup like this). To
swap a logo image between light and dark variants without any PHP changes,
include both images in `template.html` and toggle their visibility with CSS
attribute selectors on `data-bs-theme`:

```html
<!-- template.html -->
<img class="my-logo my-logo-light" src="{THEME_URL}logo-light.png" alt="Gallery logo">
<img class="my-logo my-logo-dark"  src="{THEME_URL}logo-dark.png"  alt="Gallery logo">
```

```css
.my-logo-dark  { display: none; }
html[data-bs-theme="dark"] .my-logo-light { display: none; }
html[data-bs-theme="dark"] .my-logo-dark  { display: block; }
```

### Print styles

The bundled Lumora Classic theme ships a `@media print` block that hides
navigation, footer, sort bar, pagination, the admin link, and the
colour-mode toggle so a printed page shows only gallery content. New themes
should do the same — copy the block from `themes/lumora-classic/style.css` and
adjust the selector list to match your own chrome elements.

---

## Bundling fonts

A theme that uses web fonts ships the font files itself, so a visitor's browser never contacts Google Fonts or any other font host. `lumora-classic` uses only a system font stack and makes no font request.

- Put woff2 files in `assets/fonts/` inside the theme, one file per family, style and subset (for example `arima-normal-latin.woff2` and `arima-normal-latin-ext.woff2`). Prefer variable fonts where the family has one.
- Put the family's SIL Open Font License text beside the files (`OFL-Arima.txt`). Bundling is only allowed with the license text included.
- Declare the fonts in a `fonts.css` at the theme root with `@font-face` rules, a `font-display` value and a `unicode-range` per subset, using URLs relative to that file (`url("assets/fonts/arima-normal-latin.woff2")`) so they work from any install path.
- In `template.html`, link `{THEME_URL}fonts.css` **after** the primary stylesheet (the theme's name, author and version are read from the first `{THEME_URL}….css` link, so `fonts.css` must not come first), and preload the body font: `<link rel="preload" href="{THEME_URL}assets/fonts/arima-normal-latin.woff2" as="font" type="font/woff2" crossorigin>`.
- Do not add a `<link>` or `@import` pointing to `fonts.googleapis.com` or `fonts.gstatic.com`.

---

## Testing a theme

1. Toggle through Auto → Dark → Light → Auto using `{COLOR_MODE_TOGGLE}` and
   confirm every page (home, category, album, special views) looks correct
   in all three states.
2. Reload the page after switching to Dark or Light and confirm there is no
   flash of the wrong theme before `{COLOR_MODE_INIT}` applies.
3. Test with your OS set to both light and dark system themes while your
   toggle is on "Auto".
4. Test with a long album/category name and a long description to make sure
   card and description backgrounds still look correct in dark mode at
   awkward text lengths.
5. Run the accessibility checklist above in both modes.
