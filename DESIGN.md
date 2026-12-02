---
name: B2B Haat Storefront
description: A factory-direct wholesale and retail marketplace for Bangladesh, printed like money.
colors:
  note-paper: "#f2f4ef"
  sheet-white: "#ffffff"
  intaglio-green-50: "#eef5f1"
  intaglio-green-100: "#d5e8de"
  intaglio-green-200: "#aed2c0"
  intaglio-green-600: "#1f6049"
  intaglio-green-700: "#184e3d"
  intaglio-green-800: "#123f33"
  intaglio-green-900: "#0d3029"
  intaglio-green-950: "#08201b"
  ink-50: "#f6f7f4"
  ink-100: "#eceeea"
  ink-200: "#dce0da"
  ink-300: "#c2c8c0"
  ink-500: "#636c63"
  ink-600: "#4b544c"
  ink-800: "#232a25"
  ink-900: "#161c18"
  ink-950: "#0f1714"
  security-thread: "#4fa8f0"
  security-thread-100: "#dcecfb"
  security-thread-700: "#1b65a8"
  deal-ink-50: "#fcf0f5"
  deal-ink-100: "#f7d9e6"
  deal-ink-200: "#eeb3cc"
  deal-ink-600: "#b3245f"
  deal-ink-700: "#951c4f"
  deal-ink-800: "#74163e"
  foil: "#c9a227"
  foil-100: "#f6edcc"
  foil-700: "#7a5f0e"
typography:
  display:
    fontFamily: "Archivo, ui-sans-serif, system-ui, sans-serif, Noto Sans Bengali"
    fontSize: "clamp(2.125rem, 1.4rem + 3.2vw, 3.75rem)"
    fontWeight: 800
    lineHeight: 1.02
    letterSpacing: "-0.025em"
    fontVariation: "'wdth' 122"
  headline:
    fontFamily: "Archivo, ui-sans-serif, system-ui, sans-serif"
    fontSize: "clamp(1.25rem, 1rem + 1vw, 1.75rem)"
    fontWeight: 800
    lineHeight: 1.1
    letterSpacing: "-0.02em"
    fontVariation: "'wdth' 120"
  title:
    fontFamily: "Archivo, ui-sans-serif, system-ui, sans-serif"
    fontSize: "2rem"
    fontWeight: 800
    lineHeight: 1.12
    fontVariation: "'wdth' 108"
  denomination:
    fontFamily: "Archivo, ui-sans-serif, system-ui, sans-serif"
    fontSize: "1.3125rem"
    fontWeight: 800
    lineHeight: 1
    letterSpacing: "-0.02em"
    fontFeature: "'tnum' 1"
    fontVariation: "'wdth' 118"
  body:
    fontFamily: "Archivo, ui-sans-serif, system-ui, sans-serif"
    fontSize: "0.875rem"
    fontWeight: 400
    lineHeight: 1.5
  label:
    fontFamily: "Archivo, ui-sans-serif, system-ui, sans-serif"
    fontSize: "0.8125rem"
    fontWeight: 700
    lineHeight: 1
  serial:
    fontFamily: "Archivo, ui-sans-serif, system-ui, sans-serif"
    fontSize: "0.75rem"
    fontWeight: 600
    letterSpacing: "0.01em"
    fontFeature: "'tnum' 1"
    fontVariation: "'wdth' 80"
rounded:
  stamp: "0.25rem"
  md: "0.375rem"
  lg: "0.375rem"
  xl: "0.5rem"
  2xl: "0.625rem"
  full: "9999px"
spacing:
  control-sm: "2.25rem"
  control: "2.75rem"
  control-lg: "3.25rem"
  gutter-phone: "1rem"
  gutter-tablet: "1.5rem"
  gutter-desktop: "2rem"
  card-pad: "1rem"
  section-gap: "4rem"
  container: "80rem"
components:
  button-primary:
    backgroundColor: "{colors.intaglio-green-800}"
    textColor: "{colors.sheet-white}"
    rounded: "{rounded.lg}"
    padding: "0 1.125rem"
    height: "{spacing.control}"
    typography: "{typography.label}"
  button-primary-hover:
    backgroundColor: "{colors.intaglio-green-700}"
  button-ink:
    backgroundColor: "{colors.ink-950}"
    textColor: "{colors.sheet-white}"
    rounded: "{rounded.lg}"
    height: "{spacing.control}"
  button-ink-hover:
    backgroundColor: "{colors.intaglio-green-800}"
  button-deal:
    backgroundColor: "{colors.deal-ink-600}"
    textColor: "{colors.sheet-white}"
    rounded: "{rounded.lg}"
    height: "{spacing.control}"
  button-deal-hover:
    backgroundColor: "{colors.deal-ink-700}"
  button-outline:
    backgroundColor: "{colors.sheet-white}"
    textColor: "{colors.ink-900}"
    rounded: "{rounded.lg}"
    height: "{spacing.control}"
  button-quiet:
    backgroundColor: "{colors.ink-100}"
    textColor: "{colors.ink-900}"
    rounded: "{rounded.lg}"
    height: "{spacing.control}"
  category-cell:
    backgroundColor: "{colors.sheet-white}"
    textColor: "{colors.ink-800}"
    height: "{spacing.control}"
    padding: "0 1rem"
  category-cell-active:
    backgroundColor: "{colors.intaglio-green-800}"
    textColor: "{colors.sheet-white}"
  stamp-deal:
    backgroundColor: "{colors.deal-ink-600}"
    textColor: "{colors.sheet-white}"
    rounded: "{rounded.stamp}"
    height: "1.375rem"
  stamp-brand:
    backgroundColor: "{colors.intaglio-green-800}"
    textColor: "{colors.sheet-white}"
    rounded: "{rounded.stamp}"
    height: "1.375rem"
  stamp-line:
    backgroundColor: "{colors.sheet-white}"
    textColor: "{colors.ink-800}"
    rounded: "{rounded.stamp}"
    height: "1.375rem"
  seal:
    backgroundColor: "{colors.foil-100}"
    textColor: "{colors.foil-700}"
    rounded: "{rounded.full}"
    padding: "0.0625rem 0.375rem 0.0625rem 0.25rem"
  panel:
    backgroundColor: "{colors.sheet-white}"
    rounded: "{rounded.xl}"
  product-card:
    backgroundColor: "{colors.sheet-white}"
    textColor: "{colors.ink-900}"
    padding: "{spacing.card-pad}"
  input:
    backgroundColor: "{colors.sheet-white}"
    textColor: "{colors.ink-900}"
    rounded: "{rounded.lg}"
    height: "{spacing.control}"
  stepper:
    backgroundColor: "{colors.sheet-white}"
    rounded: "{rounded.lg}"
    height: "{spacing.control}"
  ladder-tier-reached:
    backgroundColor: "{colors.foil}"
    textColor: "{colors.ink-950}"
  pagination-current:
    backgroundColor: "{colors.ink-950}"
    textColor: "{colors.sheet-white}"
    rounded: "{rounded.md}"
    size: "2.75rem"
---

# Design System: B2B Haat Storefront

## Overview

**Creative North Star: "Security Print"**

The storefront is set like a banknote or a bank cheque: a marketplace that promises "your money is held safely" should look like money. Fibre-white note paper carries deep intaglio-green fields, fine-line guilloche engraving, numbered lot lines and prices set as denominations. Everything that matters is printed, ruled and numbered, so it reads as hard to fake rather than as a generic white page with a banner carousel and rows of rounded cards.

Density is that of a working document, not a showroom. Products sit on one ruled sheet separated by hairlines; categories run as a strip of ruled border cells; section heads carry a hairline that runs to the edge. Depth comes from printed fields and rules, not floating shadows. One family, Archivo, does all the work at three widths: expanded for headlines and money, normal for the interface, condensed for serials and fine print.

The world rejects the old storefront it replaced (the anti-reference captured in `.impeccable/before/`): soft white cards, rounded everything, colour as the only state signal, and decorative labels. It speaks to retail shoppers and verified wholesale buyers with equal weight; wholesale is lit in foil, never hidden in a corner.

**Key Characteristics:**
- Note-paper ground (#F2F4EF) with white sheets and intaglio-green fields.
- One drawn guilloche field per page; the footer closes every page with an engraved band.
- Prices set as denominations: expanded, heavy, tabular.
- Every product carries a numbered lot line led by its SKU serial.
- Square-shouldered panels (6-8px) and 1px ink hairlines instead of shadows.
- Foil only for the verified seal and wholesale; deal magenta only for promotions and errors.
- State told by rule, form and words, never colour alone.

## Colors

A security-print palette: one deep green that does the brand's work, green-tinted ink for everything legible, and three special inks each held to a single job.

### Primary
- **Intaglio Green** (`intaglio-green-800`): the brand field. Primary buttons, the active category cell, the home engraved field, the stamp-brand mark. Its lighter steps (600/700) draw the guilloche lines on top of it; its darker steps (900/950) are the footer, the denomination panels and the wholesale ladder.
- **Intaglio Wash** (`intaglio-green-50` to `200`): pale text on green fields (`100`, `200`) and placeholder grounds behind missing category imagery.

### Secondary
- **Security Thread** (`security-thread`, from the logo's sky blue): rules and accents in the thread's light tone; its dark tone (`security-thread-700`) is the global focus outline, and its pale tone (`security-thread-100`) is the text selection.

### Tertiary
- **Foil** (`foil`, `foil-100`, `foil-700`): the verified seal, the "B2B" stamp, the reached tier on the wholesale ladder, and wholesale labels on cart lines and the home bulk panel.
- **Deal Ink** (`deal-ink-50` to `800`): discount stamps, flash-sale fields, flash prices and claimed-stock meters. The build also uses it as the one error ink (validation messages, failed-payment alerts), always with words and an icon.

### Neutral
- **Note Paper** (`note-paper`): the page ground on every storefront and error page.
- **Sheet White** (`sheet-white`): header, product sheets, panels, inputs and menus printed on the paper.
- **Ink** (`ink-950` to `ink-50`): neutrals tinted toward the green. `950` is headline and price ink and the current page in pagination; `800`/`900` body text; `500`/`600` lot lines and secondary copy; `300` control borders; `200` hairlines and sheet rules; `100`/`50` quiet fills and hovers.

### Named Rules
**The Foil Rule.** Foil marks only the verified seal and wholesale. If it is not a verified business or a wholesale price, it is not gold.

**The Deal Ink Rule.** Deal magenta belongs to flash sales and discounts (and to error text, which always carries words). It is never a brand accent or a decorative highlight.

**The Colour-Is-Not-State Rule.** Every state is told by rule, form and words as well as colour: a struck "Out of stock" stamp, a "Your price" stamp on the reached tier, `aria-current` cells that flood, a "−15%" stamp rather than a red price alone.

## Typography

**Display Font:** Archivo variable (self-hosted, widths 62–125%, weights 100–900), falling back to system sans and Noto Sans Bengali for ৳ and Bangla glyphs.
**Body Font:** Archivo at normal width.
**Label/Mono Font:** Archivo condensed (about 78–80% width) with tabular figures. There is no monospace face.

**Character:** One engraver's family stretched three ways. Expanded heavy cuts read as denominations and banknote titling; condensed tabular cuts read as serial numbers; the normal width keeps the interface plain.

### Hierarchy
- **Display** (800, clamp 2.125–3.75rem, line-height 1.02, width 122%): the one headline in each page's engraved field ("Buy straight from the factory.", store names, flash campaign names).
- **Headline** (800, clamp 1.25–1.75rem, line-height 1.1, width 120%): section titles over a hairline section head ("Related Products", "Goes Well With").
- **Title** (800, 1.625–2rem, line-height 1.12, width 108%): the product name on the product page; 0.875–0.9375rem semibold, clamped to two lines, on cards.
- **Denomination** (800, width 118%, tabular, −0.02em): every price. About 1.19–1.31rem on cards, larger on the product page and the denomination panels.
- **Body** (400, 0.875–1.0625rem, relaxed leading, about 68ch max): descriptions, reviews, panel copy.
- **Label** (700, 0.8125–0.875rem): buttons, cells, links.
- **Serial** (600, 0.75rem, width 80%, tabular, +0.01em): lot lines, SKUs, model numbers, coupon codes, panel fine print.

### Named Rules
**The Three Widths Rule.** Expanded for headlines and money, normal for the interface, condensed for serials and fine print. Width, not a second family, carries the hierarchy.

**The No-Costume-Mono Rule.** Codes and numbers use the condensed serial cut or `tabular-nums`, never a monospace font.

## Layout

A centred container (max 80rem) with 1rem gutters on phones, 1.5rem at `sm` and 2rem at `lg`. The header is sticky and white with a hairline: logo, a wide search that is the primary action (its own full-width row on phones), saved items, cart and account. Under it runs the category cell strip, with Flash Deals, Mix & Match, Wholesale Prices and Sell links at its end.

Home opens on a full-bleed intaglio-green field: headline and the two ways to buy set as two denomination panels on the left, the campaign plate on the right (5fr/7fr at `lg`). Category cells hang from the field's bottom edge as a ruled grid. Listings are product sheets: a hairline grid, 2 columns on phones up to 4–5 on desktop. The product page splits 7/5 with a sticky gallery; on phones a sticky buy bar appears once the inline buy row scrolls out of view (IntersectionObserver).

Sections are separated by about 3–4rem of space and section heads with a hairline, not by boxes. Interactive controls are 44px high (36px small, 52px large). The phone layout keeps a bottom tab bar, so `main` and the footer reserve 5rem at the bottom.

## Elevation & Depth

Flat and printed. Depth comes from tone (paper, white sheet, green field) and from 1px ink hairlines. Shadows are kept for surfaces that genuinely float above the page.

### Shadow Vocabulary
- **Menu sheet** (`box-shadow: 0 1px 2px rgb(15 23 20 / 0.06), 0 12px 32px -8px rgb(15 23 20 / 0.18)`): dropdowns, the account menu, the category menu.
- **Over-image control** (`box-shadow: 0 1px 3px rgb(15 23 20 / 0.18)`): the save heart and quick-view button sitting on product photos.

### Named Rules
**The Ruled-Not-Floating Rule.** Panels, cards and sheets sit flat with a hairline (`ink-200`). Only menus, toasts, modals and controls over photographs lift.

## Shapes

Square-shouldered. The Tailwind radius scale is tightened: `rounded-lg` is 6px, `rounded-xl` 8px, `rounded-2xl` 10px. Stamps are 4px. Full rounds are for the seal, avatars, count badges and icon buttons over photos. Grids of products and categories share borders (one sheet cut by hairlines) rather than gapping separate rounded boxes. Guilloche is drawn from SVG masks in `currentColor`: a rosette for fields and corners, a repeating band for the footer's top edge.

## Components

### Buttons
- **Shape:** gently squared (6px), 44px tall, 18px side padding, bold 14px label.
- **Primary:** intaglio green 800 on white text; hover steps to green 700.
- **Ink:** ink 950, hover turns to green 800. **Deal:** deal 600, flash contexts only. **Outline:** white with an `ink-300` hairline, hover darkens the border to ink 900. **Quiet:** ink 100 fill.
- **Press:** every button answers with `translateY(1px) scale(0.985)` over 120ms on the out-quint ease. Disabled drops to 55% opacity.

### Stamps and Seal
- **Stamps:** 22px printed marks, 4px corners, 800 weight, slightly expanded, tabular. Deal (discounts), brand (Mix & Match), line (white with an inset `ink-300` rule: "New", tier names), struck (ink 100, line-through: "Out of stock").
- **Seal:** a foil pill with a 60% foil border ("Verified business", "Verified Purchase"), always with words or an accessible label.

### Cards / Containers
- **Product card:** fixed furniture slots so every row aligns: square image (discount and status stamps top-left, save and quick view on the image), lot line (SKU serial, source, verified seal, "Retail + bulk"), two-line title, denomination price with struck regular price, one note line (stock left, bulk price, saving or warranty), full-width small button.
- **Product sheet:** cards placed on one white sheet ruled by `ink-200` hairlines.
- **Panel:** white, 8px corners, `ink-200` hairline, no shadow.

### Inputs / Fields
- **Style:** white, `ink-300` border, 6–8px corners, 44px tall; placeholders in `ink-500`.
- **Focus:** border turns green 600 with a 2px green outline at 22% mix. Everywhere else focus is a 2px `security-thread-700` outline offset 2px.
- **Error:** deal-ink text under the field, with words.
- **Stepper:** a 44px bordered row of minus, tabular quantity and plus, used in the cart, quick view and product page.

### Chips
- **Active filter chip:** white, 36px, 6px corners, `ink-300` ring that darkens to ink 900 on hover, with an × icon and a screen-reader "Remove filter".

### Navigation
- **Category cell strip:** 44px ruled cells divided by `ink-200` hairlines; hover fills ink 50; the active cell (`aria-current`) floods intaglio green 800 with white text. The Flash Deals cell takes deal ink and floods deal 800 when active.
- **Pagination:** 44px square-ish controls, current page in ink 950, chevron SVGs for previous and next, "Page n of m" on phones.

### Wholesale Tier Ladder (signature)
An intaglio-green 900 panel with a corner rosette, a heading with the foil "B2B" stamp, and an ordered list of tiers ruled in green 700. As the buyer's chosen quantity changes, the tier it has reached lights in foil with ink text and gains a "Your price" stamp. Below sits the white bulk-order matrix by option. In the cart the reached tier is restated in words as a foil-ink line stamp.

### Engraved Field
The page's one large green field (home hero, store header, sign-in): intaglio green 800 with a large guilloche rosette that draws in once (`draw`, 1.6s out-quint: fade, unrotate from −12°, scale from 0.94). Error pages use a small static rosette behind the status number.

### Motion
One ease (`cubic-bezier(0.22, 1, 0.36, 1)`): the single hero draw, 120–160ms press and colour responses, a 0.45s tick on the cart counter, and image swaps on card hover. Under `prefers-reduced-motion` all animation and transition durations collapse to near zero and the campaign plate stops auto-advancing.

## Do's and Don'ts

### Do:
- **Do** set every price as a denomination: expanded (118%), 800 weight, tabular figures, with the ৳ sign.
- **Do** give every product a lot line led by its SKU serial in the condensed serial cut.
- **Do** keep one engraved guilloche field per page; secondary dark panels (flash field, wholesale ladder) carry at most a static corner rosette, and only the main field draws in.
- **Do** separate products and categories with shared `ink-200` hairlines on one sheet.
- **Do** show state by rule, form and words: stamps, "Your price", flooded `aria-current` cells, struck stock stamps.
- **Do** keep controls 44px high and focus visible with the 2px thread-blue outline.
- **Do** show wholesale prices only to approved wholesale buyers; pending and retail visitors see words explaining how to get them.

### Don't:
- **Don't** put eyebrow labels above headings, including small labels or "Live now" lines in the slot above any heading. Serials go at the bottom edge.
- **Don't** use gradient text, side-stripe accent borders, arrow glyphs in link text, or emoji as icons; icons are inline SVG.
- **Don't** use monospace as costume; use the serial cut or `tabular-nums`.
- **Don't** add a second engraved field or a second drawn guilloche to a page.
- **Don't** use foil for anything but the verified seal and wholesale.
- **Don't** use deal ink for anything but flash sales and discounts (and error text with words).
- **Don't** signal state with colour alone.
- **Don't** build hero-metric stat blocks (big number, small label, repeated).
- **Don't** float cards on drop shadows; shadows are for menus, toasts, modals and controls over photos.
