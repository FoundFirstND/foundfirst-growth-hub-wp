# Changelog

## 0.12.4 (unreleased)

Tighten form checks, and steadier delivery and updates.

- **Google Profile Check and email signup:** tighter form checks, with hourly limits per visitor and per site (filter: `ffgh_submission_limits`). The Google Profile Check's routes exist only while both of its keys are saved. **After updating, clear the site's page cache** so pages load the new script.
- **Leads first:** leads from the site's forms are sent before Google Profile Check reports and email signups, and are never limited.
- **Retry failed leads now** also picks up leads that stopped because Growth Hub was too busy.
- **Extra form fields** send the cleaned value, uploads go as links, and password fields are left out.
- **Addresses:** the page address is sent only when it's on this site, and the API base URL must be https (except on local sites).
- **Updates** come only from the zip attached to the latest release. The zip no longer includes the README and changelog; the release notes still show in the update popup.

## 0.12.3 (2026-12-28)

The Free Google Profile Check: a visitor scores their Google listing and asks for the full report, which lands in Growth Hub as a lead. (0.12.0 to 0.12.2 were never released; their changes are all here.)

### Google Profile Check

- **New shortcode `[growthhub_listing_check]` and Elementor widget "Growth Hub Listing Check"** (works with free Elementor). Options: `heading`, `button`, `consent` (the report form's SMS wording), `consent_box`, `text_number`, `email` and `class`. Fonts and buttons follow the site, like the email signup form.
- **New setting: Turnstile site key** (Settings → Growth Hub → Google Profile Check). Until it and the site key are saved, visitors see nothing and admins see a note.
- **What visitors see:** the business, its score and its checks (rating, reviews, photos, hours, website, category). Right after them, the report form: heading "Get your full report by email", name, email, phone and the button "Send my report". Under the form, one small line: "Rather talk it through? Text us or email us" (the text is filled in with the business name and score). Then its position, the top 3 nearby and "Not your business?". Plain messages for not found, closed, too many checks, a failed bot check and "taking a break".
- **After sending**, the form is replaced by the green "It's on the way" message, scrolled into view, with **Text us** and **Email us** buttons below it.
- **Text us / Email us** is the label everywhere the buttons show: "taking a break", closed, not found, and without JavaScript. The widget's fields are "Text us" number and "Email us" address.
- **Show text consent box** (widget), `consent_box="yes"` (shortcode), **off by default.** Off, the report form has no SMS box, the lead is sent with no text consent (`sms_consent: false`, no wording), and the phone field is optional. Turn it on only when the business's approved A2P campaign covers this form, because approved campaigns can't be edited. FoundFirst's approved campaign covers only the Lead Leak Check form's opt-in, so the Google Profile Check collects no text consent for now. On, the box is unticked and its wording is signed; a wording that doesn't match its signature is dropped.
- **Fewer "We couldn't confirm you're a person":** Cloudflare's tokens last 5 minutes and work once. The check gets a new one when the current one is 4 minutes old, Turnstile marks it expired, or the tab was in the background (or restored from the back/forward cache) since it was issued, as happens when a phone tab is left open. When Growth Hub says the token was invalid, expired or already used (`reason: stale`), it gets a new token and sends once more, quietly, before showing the message.
- **New body class `ffgh-has-result`** while a real result shows (a score or a closed listing), removed when a new check starts, so a page can hide a sample result card.
- **Dark sections:** the gray message box, table lines and borders follow the section's text color; labels on Elementor sites don't take the kit's (often dark) text color; the inputs keep the theme's text color; buttons without Elementor have an outline.
- **New routes:** `POST /wp-json/ffgh/v1/listing-check`, `/listing-check/match` and `/listing-check/report`. They call Growth Hub with the site key (15-second timeout) and answer with `Cache-Control: no-store`. Anything unexpected (Growth Hub down, a bad key, the check turned off) is the "taking a break" message, never an error. Only Growth Hub's answer fields go through (for a failed bot check, only `reason: stale`).
- **Nothing kept in WordPress:** Google's data passes straight through. No transients, options or logs.
- **The report form** goes through the lead queue with `listing_check` and the form name "Google listing check". A filled honeypot gets the thank-you and nothing is sent.
- **Loads only where used:** its CSS, JS and Cloudflare Turnstile load only on pages that show it.
- **Analytics:** `listing_check_run`, `listing_check_contact` (text or email) and `generate_lead` with the form name "Google listing check". No personal data.
- **Accessible:** labels, keyboard use, and results announced to screen readers.
- `API.md` synced with Growth Hub (the Google Profile Check section with `reason: stale`, `listing_check` on `/leads`).

## 0.11.0 (2026-12-21)

Growth Hub can now test a form that has a CAPTCHA (or that a security plugin protects) through the plugin.

### Form tests

- **New setting, Allow Growth Hub form tests** (Settings → Growth Hub), on by default. While it's on, the daily site report sends `form_test_url`, and the plugin answers `POST /wp-json/ffgh/v1/form-test`. While it's off, the route doesn't exist (404).
- **How a test runs:**
  - Growth Hub sends only a one-time token.
  - The plugin claims it from Growth Hub with its site key (10-second timeout, never retried). Only the claim's answer says which form to run and with what values, so a forged or replayed request runs nothing.
  - Before claiming, it refuses a malformed token (400), a token already seen this hour (409), more than 3 requests an hour (429), and a site with no key (503). A failed claim answers 403.
- **What runs:**
  - The form's actions run the way Elementor Pro's handler runs them, without validation. That's where reCAPTCHA, the honeypot and Akismet live.
  - Only these actions run: Email, Email 2, Webhook, Slack, Discord, Collect Submissions and Send to Growth Hub. Marketing lists (Mailchimp and others), Redirect, Popup and unknown add-ons are skipped.
  - Every email sent during the test gets a `[TEST] FoundFirst form check:` subject and a notice line from Growth Hub.
  - Consent and checkbox fields are never ticked.
- **The answer:** the plugin tells Growth Hub what ran, what was skipped and any action errors (for example a webhook that failed). The test passes only when the marked lead reaches Growth Hub through Send to Growth Hub.
- **Settings:** the page shows the last form test.
- `API.md` documents the endpoint, the claim and `form_test_url`.
- Checked live against Elementor Pro 3.33.1 (Elementor 4.4.4), on a form with reCAPTCHA and a honeypot.

## 0.10.0 (2026-12-16)

The daily site report lists the site's Elementor forms, and the `[growthhub_signup]` form now looks like the rest of the site. (This release includes the unreleased 0.9.1.)

### Form report

- **New `forms` in the daily site report** (only when Elementor Pro is active): every Elementor Pro form on published pages, posts and templates (popups, headers, footers, global widgets), with its page address (or the template's type and name), form ID, name, whether **Send to Growth Hub** is one of its actions, and its spam protection (honeypot, reCAPTCHA, reCAPTCHA v3, hCaptcha, Turnstile, or Akismet when the form's Akismet switch is on).
- Growth Hub's site audit uses it to flag forms whose leads never reach the inbox, and to see spam protection that isn't in the page's HTML.
- Read once a day from WP-Cron, never in a visitor's page view: at most 200 pages and 100 forms. If reading the forms fails, the rest of the report is still sent.
- `API.md` updated with `forms`.

### Signup form styling

- **With Elementor:** the button uses Elementor's button markup (`.elementor-button` inside `.elementor-button-wrapper`), so **Site Settings → Buttons** styles it. Labels and fields use the global text color, fonts and primary color for focus (`--e-global-color-*`, `--e-global-typography-*`). When the kit has no button style, the button is the global primary color (else a dark neutral) with white text. It never uses the accent color, which is often too light to read white text on.
- **Without Elementor:** it inherits the theme's font and colors, with a neutral button (a block theme's contrast and base colors when it has them). Reset stylesheets such as Hello Elementor's pink buttons no longer show through.
- **New options:**
  - `button_text`: the button's wording. The 0.9.0 `button` still works; `button_text` wins.
  - `button_class`: extra classes on the button.
  - `layout="inline"`: name, email and the button in one row on screens 768px and wider, stacked on phones. The consent box sits underneath. The default is `stacked`.
- **Accessibility:**
  - every field keeps a visible label, and the focus outline is always visible;
  - after a failed signup, the email field and consent box are marked invalid and linked to the error;
  - the visitor comes back to the message itself (`#ffgh-signup-N-message`), so screen readers read it.

## 0.9.0 (2026-12-06)

Email list collection.

- **New `[growthhub_signup]` shortcode:** an email signup form (name, email, an unticked consent checkbox, a hidden honeypot) with optional `list`, `consent`, `button`, `name`, `thanks` and `class`. Signups go to Growth Hub's new `POST /api/v1/subscribers` through the lead queue, so a timeout or outage is retried like a lead. The list tag and wording are signed, so the wording Growth Hub stores is the one the page showed.
- **Send to Growth Hub (Elementor):** new optional **Email list consent field ID** and **Email list tag**. A ticked box sends `email_consent: true` with its exact wording (only when the lead has an email), and Growth Hub adds the visitor to the email list. Every lead now sends `email_consent: false` when the box isn't ticked or mapped.
- `API.md` updated with `/subscribers` and the new lead fields.

## 0.8.1 (2026-12-02)

Fixes from testing product posts on Blake's Marine's site.

- **Product posts:** ACF taxonomy fields (Status, Condition, Make, Unit type) are sent as term names, never term IDs. An ID that can't be looked up is left out.
- **Product posts:** Status (the availability taxonomy, by any of its names) is never sent as a fact. It only decides available or sold.
- **Product posts:** each fact label is sent once; the first wins.
- **Product posts:** new **Model field** mapping, defaulting to `sb_size` ("Size / model"). When it's filled in it's sent as **Model**, so a SnoBear reads "2026 SnoBear TL". A unit without it keeps its regular `model` field.

## 0.8.0 (2026-12-02)

- **Product posts:** a new product (for Blake's Marine, a **Unit**) is sent to Growth Hub (`POST /api/v1/products`), which drafts Facebook, Instagram and Google posts from its details for approval.
  - **Settings → Growth Hub → Product posts:** the switch, which post type is a product (Units by default), and the mapping:
    - price, sale price and call for price fields;
    - the photo (Featured Image, else a photo field) and highlights;
    - an extra specs field ("Label: Value" lines);
    - which taxonomy gives availability, and **which of its terms count as available** (nothing is sent until one is ticked);
    - which taxonomies are also sent as facts (Make, Condition, Unit type), and fields to leave out.
  - **Facts:** every ACF field shown for the product, with units ("22 ft", "150 HP") and choice labels. Fields hidden by ACF's conditional logic are never sent, even though ACF keeps their old values (a unit switched from Boat to Pontoon doesn't send its old Hull). With call for price, no price is sent.
  - **When it sends:**
    - A save schedules one send a minute later (WP-Cron), after ACF and the taxonomy boxes have saved.
    - A product is first sent when it's published **and** available. After that, a change (a new price, sold, pending) is sent so Growth Hub can redraft the post or skip one that hasn't gone out.
    - The same details again aren't sent.
    - Products already published when the switch is turned on are never sent.
  - **Never lost, never in the way:** it runs only in WP-Cron, never in a visitor's page view. A timeout, 429 or 5xx is retried after 1, 5, 15 and 60 minutes, then hourly for a day; a 4xx is never retried.
  - **Status:** the settings page shows **Last product sent**.
- Deactivating stops pending product sends. Deleting the plugin also removes the per-product markers.
- `API.md` updated with the `/products` section from Growth Hub.

## 0.7.1 (2026-11-28)

- **Spam protection notice:** **Settings → Growth Hub** lists every form that sends to Growth Hub but has no Honeypot, reCAPTCHA or Turnstile field, with its page and an **Edit in Elementor** link.
  - **Where it looks:** published pages, posts, and Elementor templates and popups.
  - **When it checks:** once an hour, and again when you save the settings.
  - **Read only:** nothing is blocked. The forms keep sending leads, and Growth Hub holds automated texts past 20 an hour per business.

## 0.7.0 (2026-11-28)

- **Daily site report** to Growth Hub (`POST /api/v1/site-report`) for FoundFirst's monthly site review: the plugin, WordPress and PHP versions, the active theme, how many plugin updates are waiting, any WordPress update waiting, and whether search engines are discouraged (Settings → Reading).
  - Runs from WP-Cron once a day, plus once a couple of minutes after activating or updating. It never runs in a visitor's page view.
  - 5-second timeout and no retries. If Growth Hub can't be reached, nothing on the site is affected.
  - Read only: it uses WordPress's cached update checks and makes no other requests.
- New setting: **Include the names of plugins with updates waiting** (off by default; the count is always sent).
- The settings page shows **Last site report**.
- Deactivating or deleting the plugin removes the report's cron events.
- `API.md` updated with the `/site-report` section from Growth Hub.

## 0.6.0 (2026-11-17)

- **Google reviews** from Growth Hub's new `GET /reviews` feed: the `[growthhub_reviews]` shortcode and the **Growth Hub Reviews** Elementor widget.
  - Options: layout (carousel, grid, list), how many (default 6, up to 20), minimum rating (5 only or 4+), show photos, show dates, light/dark.
  - The heading says honestly what's shown ("Recent 5-star reviews from Google" or "Recent 4+ star reviews from Google"), with the Google logo, the real overall rating and total count, and **See all reviews on Google** (the business on Google Maps).
  - Each card shows the name, the reviewer's Google photo (or their initials when photos are off or a photo fails to load), stars, the text with **Read more** for long ones, and the date.
  - No review schema markup.
- Cached for an hour per minimum rating. If Growth Hub can't be reached, the last good copy (up to 7 days old) shows, or nothing; never an error. Reviews turned off in Growth Hub (`data: null`) or a refused key clear that copy. The cache is cleared when the site key or API URL changes.
- Dates become "2 weeks ago" in the browser, so cached pages stay right. Works without JavaScript.
- Accessible: a labelled carousel with buttons and arrow/Home/End keys, no autoplay, star ratings in text for screen readers, `alt=""` on photos next to the name.
- `assets/reviews.css` and `assets/reviews.js` (no jQuery, no dependencies) load only on pages showing reviews. Fonts inherit from the theme.
- `API.md` updated with the `/reviews` section from Growth Hub.

## 0.5.0 (2026-11-16)

Includes everything in 0.4.0, which wasn't released on its own.

- **Video player for Text to Post video posts** in the `[growthhub_promo]` shortcode and the Growth Hub Promo widget.
  - The banner shows an HTML5 `<video>` (from the API's new `video_file_url`) with the thumbnail as its poster, controls and `playsinline`. It uses `preload="none"`, so nothing loads until a visitor presses play, and it never autoplays with sound.
  - The video has an `aria-label` from the caption. Only the caption is linked, because a link around the player would follow it on play.
- Video posts show **regardless of "Show photo on the banner"**. Hide them per banner with `image="no"`, or by turning the widget's **Show photo** switch off on that widget.
- New option **Autoplay muted and loop**, off by default: `[growthhub_promo autoplay="yes"]` or the widget's **Autoplay video (muted, looping)** switch. The controls stay so visitors can pause.
- **Fallbacks:** with no video file (Growth Hub cleans it up after the post ends), or when the video fails to play, the thumbnail shows instead.
  - It's linked to the video on Facebook (`video_url`) when there is one, with a play badge.
  - The swap after a failure is done by a new footer script, `assets/promo.js` (no dependencies). It loads only with a video banner or the Promo widget.
- Photo posts are unchanged.
- `API.md`'s `/promo` section updated to match Growth Hub, with the new fields `media_type`, `video_url` and `video_file_url`.

## 0.4.0 (2026-11-13) (not released separately; shipped in 0.5.0)

- **Text club (VIP) consent and age (21+) confirmation** from Elementor forms. The **Send to Growth Hub** action has two new optional field IDs, blank by default: **Text club (VIP) consent field ID** and **Age confirmation (21+) field ID**.
  - A mapped box that the visitor ticked in this submission sends `marketing_consent: true` with `marketing_consent_text`, or `age_confirmed: true` with `age_confirmation_text`. The wording is the box's label and acceptance text exactly as shown, with HTML removed.
  - Unticked or unmapped boxes send `false` and no wording. The two boxes are independent of each other and of `sms_consent`.
  - Only Acceptance or Checkbox fields count. A ticked box with no wording, or a mapped field of another type, is sent as `false` with a warning on the settings page (Growth Hub would otherwise reject the lead with a 422, which is never retried).
  - Text club forms with only a name, phone and the boxes (no email or message) work.
- Every lead now includes `marketing_consent` and `age_confirmed` (`false` unless a mapped box was ticked). `sms_consent` behaves as before.
- `API.md` updated to the current Growth Hub leads API.

## 0.3.0 (2026-11-13)

- **Google Analytics events** on every site, with no per-site GTM work on gtag sites:
  - `click_to_call` when a visitor clicks any `tel:` link (including Elementor buttons and links added later). Params: `link_location` (header, footer, popup, a labelled section, or page) and `page_path`.
  - `generate_lead` when an Elementor Pro form with **Send to Growth Hub** is submitted successfully. Forms without that action, validation errors and failed submissions send nothing. Params: `form_name` and `page_path`.
  - Always pushed to `dataLayer`. Also sent with `gtag()` when the site has gtag.js but no GTM container, so GTM sites don't get double sends. GTM sites need one GA4 Event tag (see the README, "GTM sites: one-time setup").
  - No phone numbers, names, emails, messages or query strings are ever sent. No new requests, cookies or storage: the site's consent mode applies as configured. Duplicate clicks or submissions within 1 second count once.
- New setting **Settings → Growth Hub → Send call clicks and form leads to Google Analytics**, **on by default, including on sites updating from 0.2.x**. When it's off, the script isn't loaded.
- Small footer script (`assets/tracking.js`, no dependencies; it uses jQuery only if the page already has it, for Elementor's `submit_success`).

## 0.2.0 (2026-10-30)

- New setting **Settings → Growth Hub → Show photo on the banner**, off by default. When it's off the banner shows only the text and outputs no image at all.
- Override per banner with `[growthhub_promo image="yes"]` / `image="no"`, or the Elementor widget's new **Show photo** switch.
- **Behavior change:** banners that showed a photo in 0.1.0 show text only until the setting (or `image="yes"`) is turned on.

## 0.1.0 (2026-10-28)

First version.

- Elementor Pro form action "Send to Growth Hub" with per-form field mapping, SMS consent and extra fields.
- Leads are queued before sending and retried via WP-Cron (1, 5, 15, 60 min, then hourly, up to 24 h). 401 and 422 are never retried. The admin gets at most one alert email a day.
- Settings → Growth Hub: API URL, masked site key, test connection, delivery status, retry failed leads.
- Promo banner: `[growthhub_promo]` shortcode and Elementor widget, cached for 5 minutes.
- Self-updates from GitHub releases (plugin-update-checker).
- Clean uninstall.
