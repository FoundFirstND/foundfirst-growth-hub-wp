# Growth Hub API (v1)

The API the FoundFirst WordPress plugin uses to send website form leads to Growth Hub, fetch the promo banner and Google reviews, send a daily site report, and send new products for product posts. It's for that plugin only. There's no public signup and no user accounts.

- Base URL: `https://app.foundfirst.us/api/v1` (locally `http://growth-hub.test/api/v1`)
- JSON in, JSON out. Always send `Accept: application/json`.
- Call it **from the WordPress server (PHP, `wp_remote_post`)**, never from browser JavaScript. The site key must never reach a visitor's browser.

## Authentication

Every request needs the site's key:

```
Authorization: Bearer ghk_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

- Keys are created in Growth Hub under **Businesses → (business) → Website connections → New connection**. The key is shown once; paste it into the plugin settings.
- The key decides which business the lead belongs to. Nothing in the request body can change that.
- A business can have several connections (one per site). Revoking one stops that key straight away.

A missing, wrong or revoked key gets:

```http
HTTP/1.1 401 Unauthorized

{"message": "Invalid or revoked site key."}
```

## Rate limits

- **30 requests a minute per key.** Every response has `X-RateLimit-Limit` and `X-RateLimit-Remaining`.
- **The Google Profile Check has its own limits** (see that section), so a burst of checks never uses up the 30 that leads depend on.
- **20 wrong keys a minute per IP address.** After that, every request from that IP (even with a good key) gets 429 for up to a minute. Client sites often share a server IP, so the plugin must **not retry a 401**.

Over the limit:

```http
HTTP/1.1 429 Too Many Requests
Retry-After: 42

{"message": "Too Many Attempts."}
```

## POST /leads

Sends one form submission.

### Request

```bash
curl -X POST https://app.foundfirst.us/api/v1/leads \
  -H "Authorization: Bearer ghk_..." \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "idempotency_key": "0b8f2c36-6a4e-4d0e-9d55-2f1f0c6f8a11",
    "name": "Jane Doe",
    "email": "jane@example.com",
    "phone": "(701) 555-0100",
    "message": "Do you plow driveways on Saturday?",
    "fields": {"Service": "Driveway plowing", "Address": "123 17th Ave S"},
    "page_url": "https://redriversnow.com/contact",
    "form_name": "Contact Us",
    "sms_consent": true,
    "consent_text": "I agree to receive text messages from Ed's Bar & Bait Shop about my inquiry and visit, including occasional requests to review us. Msg frequency varies. Msg & data rates may apply. Reply STOP to opt out, HELP for help. See our SMS terms and privacy policy.",
    "marketing_consent": false,
    "submitted_at": "2026-10-28T14:30:00-05:00",
    "ip": "203.0.113.9"
  }'
```

| Field | Type | Rules |
| --- | --- | --- |
| `idempotency_key` | string | **Required**, max 100. A new UUID per submission, reused on every retry of that submission (see below). |
| `name` | string | Optional, max 255. |
| `email` | string | Valid email, max 255. **`email` or `phone` is required.** |
| `phone` | string | Max 50, as the visitor typed it. US numbers are normalized: `(701) 555-0100`, `701.555.0100` and `1-701-555-0100` all become `+17015550100`. Non-US numbers must start with `+` and the country code. |
| `message` | string | Optional, max 5000. |
| `fields` | object | Optional extra form fields as `{"Label": "value"}`. Max 50 entries, names max 100 characters, values must be text, a number or true/false (max 2000 characters). Join multi-select values into one string first (`"Plowing, Salting"`). |
| `page_url` | string | Optional URL of the page the form was on, max 2048. |
| `form_name` | string | Optional, max 255. Shown in the inbox ("Website form: Contact Us"). |
| `sms_consent` | boolean | Optional, default `false`. `true` only when the visitor ticked an SMS consent checkbox. Never `true` by default. |
| `consent_text` | string | **Required when `sms_consent` is `true`**, max 1000. The exact checkbox wording the visitor saw. |
| `marketing_consent` | boolean | Optional, default `false`. `true` only when the visitor ticked a **separate, unticked-by-default VIP box** to get marketing texts (deals, news). The inquiry checkbox (`sms_consent`) never counts. |
| `marketing_consent_text` | string | **Required when `marketing_consent` is `true`**, max 1000. The exact VIP box wording the visitor saw, e.g. "Yes, text me VIP deals from Bry's Guide Service. Msg frequency varies. Msg & data rates may apply. Reply STOP to opt out." |
| `age_confirmed` | boolean | Optional, default `false`. `true` only when the visitor confirmed they're 21 or older (a separate checkbox, unticked by default). **Age-gated (21+) businesses refuse VIP joins without it.** Other businesses ignore it. |
| `age_confirmation_text` | string | **Required when `age_confirmed` is `true`**, max 1000. The exact age confirmation wording the visitor saw, e.g. "I confirm I'm 21 or older." Stored on the VIP consent record. |
| `email_consent` | boolean | Optional, default `false`. `true` only when the visitor ticked a **separate, unticked-by-default email list box** (deals and news by email). Text consent and the VIP box never count. Needs an `email`. |
| `email_consent_text` | string | **Required when `email_consent` is `true`**, max 1000. The exact email box wording the visitor saw, e.g. "Email me new arrivals and deals. Unsubscribe anytime." |
| `email_list` | string | Optional list tag for the email list, e.g. `inventory-alerts`: lowercase letters, numbers and dashes, max 50. |
| `submitted_at` | string | Optional ISO 8601 date with its offset. Defaults to when Growth Hub received it. |
| `ip` | string | Optional visitor IP address (IPv4 or IPv6). Stored on the consent record. |
| `listing_check` | string | Optional. The `uuid` from a Google Profile Check, sent only by that check's report form. See "Google Profile Check" below. |

Unknown fields are ignored.

**A phone Growth Hub can't read** (like `555-01`): if there's an email, the lead is still accepted and the owner sees the phone as typed, but the contact gets no phone and no text. With no email, it's a 422.

### What happens

- The lead is matched to an existing contact of that business by phone, then by email, or a new contact is created. Details the contact is missing (name, email, phone) are filled in, but nothing is overwritten.
- It shows up in the business's inbox as an unread message with a **Website form** badge, and the owners get an email alert (Reply-To is the lead's email, if there is one).
- If `sms_consent` is `true`, a consent record is stored (source "website form", page, wording, time, IP). It covers texts about the visitor's inquiry. It also covers **review request texts** only when `consent_text` names them: it says "review request(s)" or "request(s) to review" (in any case). The bare word "review" isn't enough ("my free site review" doesn't count). Without that, review requests to the lead go by email, or aren't sent.
- If `marketing_consent` is `true`, the business's VIP texts are turned on, and the phone is valid and hasn't opted out, the visitor joins the VIP list: a marketing consent record is stored (source "website form", page, the `marketing_consent_text` wording, time, IP) and they get the VIP confirmation text right away (the business's custom confirmation, if it has one). Missing or `false` never joins anyone. If VIP texts are off for the business, the lead is still accepted and the box is kept on the lead, but nobody joins.
- **Only the phone typed on the form joins.** If the lead matched a contact by email that has a different phone, the typed phone joins as its own contact, and the consent is tied to that number.
- **Age-gated (21+) businesses** (ForksOnTap, FargoOnTap) also need `age_confirmed: true` with `age_confirmation_text`; the wording is stored on the consent record. Without it the VIP join is refused (and logged), but the lead is still accepted, with no marketing consent. Both fields are kept on the submission.
- If `email_consent` is `true`, the visitor joins the business's **email list** (any plan): an email consent record is stored (source "website form lead", page, the `email_consent_text` wording, time, IP), tagged `website-form` and the `email_list` tag. Someone who unsubscribed or whose address was cleaned stays off the list (the consent is still recorded).
- If the business has **Text form leads back** turned on, the lead consented and gave a valid phone, texting is approved and they haven't opted out (STOP), they get the business's thank-you text right away.
- **With `listing_check`:** the lead's source is **Google listing check** instead of Website form, and `form_name` defaults to "Google listing check". When the `uuid` is one of this business's checks, Growth Hub adds what the visitor typed, the score, the top fixes and a link to the Google listing to the message (from its own records: the website can't send a score), and ties the check to the lead. An unknown `uuid`, or one from another business, still saves the lead, without the score. Everything else (consent, alerts, the text-back) is as above: no ticked box, no text.

**Site QA form tests.** Growth Hub sometimes sends a marked test entry through the site's form ("FoundFirst form check", `formcheck@foundfirst.us`, and "(ref XXXXXXXXXX)" in the name and message). When the ref code in `name`, `message` or `fields` matches one of this business's form tests, none of the above happens: no lead, contact, alert, text, email list or consent. The test is marked as passed, and the answer is `200`:

```json
{ "data": { "id": null, "contact_id": null, "duplicate": false, "form_check": true } }
```

A retry of the same entry gets the same answer. An entry with the marker email but no matching code is an ordinary lead.

### Responses

New lead:

```http
HTTP/1.1 201 Created

{
  "data": {
    "id": 412,
    "contact_id": 87,
    "duplicate": false,
    "received_at": "2026-10-28T19:30:02+00:00"
  }
}
```

Same `idempotency_key` sent again by the same site (a retry). Nothing new is created, and the original lead comes back:

```http
HTTP/1.1 200 OK

{
  "data": {
    "id": 412,
    "contact_id": 87,
    "duplicate": true,
    "received_at": "2026-10-28T19:30:02+00:00"
  }
}
```

Validation error:

```http
HTTP/1.1 422 Unprocessable Content

{
  "message": "A phone number or an email address is required. (and 1 more error)",
  "errors": {
    "phone": ["A phone number or an email address is required."],
    "email": ["A phone number or an email address is required."]
  }
}
```

Other messages you may see: `"The phone number is not a valid US phone number."`, `"Send the exact consent checkbox wording when sms_consent is true."` and `"Send the exact VIP checkbox wording when marketing_consent is true."`. With the email box: `"An email address is required when email_consent is true."` and `"Send the exact email checkbox wording when email_consent is true."`.

### The checkbox wording (review requests)

The plugin sends the consent field's label plus its acceptance text as `consent_text`, word for word, so no plugin change is needed. To let a business send review request texts, the **checkbox wording on the client's site** must name review requests. The live wording today:
- Ed's: "I agree to receive text messages from Ed's Bar & Bait Shop about my inquiry and visit, including occasional requests to review us. Msg frequency varies. Msg & data rates may apply. Reply STOP to opt out, HELP for help. See our SMS terms and privacy policy."
- Bry's: "I agree to receive text messages from Bry's Guide Service about my inquiry and trips, including occasional requests to review your trip. Msg frequency varies. Msg & data rates may apply. Reply STOP to opt out, HELP for help. See our SMS terms and privacy policy."

Leads sent with older wording keep exactly what they agreed to; nothing is broadened.

### For the next plugin release: the VIP box

Added in Session 14; older plugin versions keep working (the fields are optional).
- Offer a separate checkbox, unticked by default, below the inquiry checkbox, only when the site owner turns it on in the plugin settings.
- Its label must name the business and say "Msg frequency varies. Msg & data rates may apply. Reply STOP to opt out." plus a link to the SMS terms (privacy page #sms).
- Send `marketing_consent: true` and the label's exact text as `marketing_consent_text` only when it's ticked. Never send `true` by default.
- For an age-gated (21+) business, also offer an age checkbox (unticked by default, e.g. "I confirm I'm 21 or older.") and send `age_confirmed: true` with its exact text as `age_confirmation_text` only when it's ticked. Example:

```json
{
  "idempotency_key": "6d1f6b0e-2a3c-4bde-9b5e-0c9a7a1f2e44",
  "name": "Sam Lee",
  "phone": "(701) 555-0142",
  "form_name": "Happy hour VIP",
  "marketing_consent": true,
  "marketing_consent_text": "Yes, text me happy hour deals from ForksOnTap. Msg frequency varies. Msg & data rates may apply. Reply HELP for help, STOP to opt out. Terms: https://forksontap.com/privacy/#sms",
  "age_confirmed": true,
  "age_confirmation_text": "I confirm I'm 21 or older."
}
```

### Idempotency and retries (for the plugin)

1. When the form is submitted, generate a UUID (`wp_generate_uuid4()`) and save it with the queued submission.
2. Send it. On **201 or 200**, it's done.
3. On a **timeout, a connection error, a 429 or a 5xx**, retry later with the **same** body and `idempotency_key`. Wait longer each time (e.g. 1, 5, 15, 60 minutes), honor `Retry-After` on a 429, and give up after about a day.
4. **Never retry a 401 or 422.** The request won't succeed by repeating it. Log it and show it in the plugin's admin screen.

The key is unique per site connection, so two different sites using the same UUID by chance don't collide.

## POST /subscribers

Email list signups from the plugin's `[growthhub_signup]` form. Every plan has an email list, Audit only and Product posts included (no texting is involved). The business comes from the site key, never the body.

```bash
curl -X POST https://app.foundfirst.us/api/v1/subscribers \
  -H "Authorization: Bearer ghk_..." \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "idempotency_key": "5d1c0b9e-0000-4000-8000-000000000001",
    "email": "jane@example.com",
    "name": "Jane Doe",
    "consent": true,
    "consent_text": "Email me when new boats arrive. Unsubscribe anytime.",
    "list": "inventory-alerts",
    "page_url": "https://blakesmarine.com/inventory/",
    "submitted_at": "2026-12-05T14:30:00-06:00",
    "ip": "203.0.113.9"
  }'
```

| Field | Type | Notes |
| --- | --- | --- |
| `idempotency_key` | string | **Required**, max 100. A UUID per signup, kept for retries (see [Idempotency and retries](#idempotency-and-retries-for-the-plugin)). |
| `email` | string | **Required**, a valid email, max 255. |
| `name` | string | Optional, max 255. Split into first name (the first word) and last name (the rest). |
| `consent` | boolean | **Required, must be `true`**: the visitor ticked the unticked-by-default box. |
| `consent_text` | string | **Required**, max 1000. The exact checkbox wording the visitor saw. Stored word for word. |
| `list` | string | Optional list tag, e.g. `inventory-alerts`: lowercase letters, numbers and dashes, max 50. |
| `page_url` | string | Optional URL, max 2048. |
| `submitted_at` | string | Optional ISO 8601 date with its offset. Defaults to when Growth Hub received it. |
| `ip` | string | Optional visitor IP address. Stored on the consent record. |
| `honeypot` | string | Optional. If it's filled in, the signup is treated as a bot: 200 with `{"data": {"ignored": true}}` and nothing is stored. (The plugin catches its own honeypot and never sends those.) |

### What happens

- The address (lowercased) is added to the business's email list, or matched to the one already there. Each signup stores its own consent record (wording, page, time, IP, list tag); an earlier one is never changed.
- The subscriber is tagged `website-signup` and the `list` tag. A known subscriber gets the new tag and any name it was missing.
- **Someone who unsubscribed** and signs up again here is re-added as **waiting to confirm** (pending): they must confirm by email before they're emailed. Website form leads never re-add anyone.
- **A cleaned (bad) address** never comes back; the consent is still recorded.
- The response is the same whether the address was new, already on the list or unsubscribed, so the site shows everyone the same thanks.

### Responses

- **201**: `{"data": {"id": 812, "duplicate": false, "received_at": "2026-12-05T20:30:01+00:00"}}`
- **200**: the same `idempotency_key` again: the original signup, with `"duplicate": true`. Safe to retry.
- **401**: bad or revoked key (don't retry).
- **422**: a field is wrong (don't retry). Messages include `"The visitor must tick the consent box."`, `"Send the exact consent checkbox wording."` and `"The list must be lowercase letters, numbers and dashes, up to 50 characters."`
- **429**: rate limit (shared 30 a minute).

## GET /promo

The business's current website promo from Text to Post: the owner texted it in, saw a preview and replied YES. Returns `null` when there is no live promo.

```bash
curl https://app.foundfirst.us/api/v1/promo \
  -H "Authorization: Bearer ghk_..." \
  -H "Accept: application/json"
```

With a promo:

```http
HTTP/1.1 200 OK

{
  "data": {
    "text": "20% off all large pizzas!",
    "link": "https://order.tonyspizza.com",
    "image_url": "https://app.foundfirst.us/promo-images/Xk3f9QeL2mTz8VbR1nYp4WcA7sHd0GjUqE5oKiLt",
    "media_type": "photo",
    "video_url": null,
    "video_file_url": null,
    "expires_at": "2026-11-01T04:59:59+00:00"
  }
}
```

Without one:

```http
HTTP/1.1 200 OK

{"data": null}
```

| Field | Type | Notes |
| --- | --- | --- |
| `text` | string | The banner text, one line (at most 120 characters, usually under 90). Always present. Plain text: escape it when you print it. |
| `link` | string or null | Where the banner links: the business's order/booking link, its website, or a link the owner texted. For a video post with none of those, the video on Facebook (once it's posted there). Null means no link. |
| `image_url` | string or null | The owner's photo, if they sent one (for a video post, the video's thumbnail). A public URL with a long random token. **It only works while the promo is live:** once the promo ends, is removed or is replaced, it returns 404. Don't copy the image into WordPress. Load it from this URL. |
| `media_type` | string | `photo` (a photo or text-only post) or `video`. Added in Session 15; older plugin versions can ignore it. |
| `video_url` | string or null | For a video post, the video on the business's Facebook Page once Facebook has finished processing it (usually a minute or two after YES). Null for photo posts, or until then. Show `image_url` (the video's thumbnail) with a play icon that links here. |
| `video_file_url` | string or null | For a video post, the video itself for an embedded player (`<video src=… poster=image_url>`): a public URL with the post's long random token that redirects to a short-lived signed link. Only while the promo is live and the video is kept (until 30 days after the post ends); otherwise null. Older plugin versions can ignore it. |
| `expires_at` | string or null | ISO 8601 (UTC): the end of the promo's last day in the business's timezone. Hide the banner after this time even if a cached response says otherwise. |

When `data` becomes `null`:
- the promo's last day has passed (`expires_at`);
- someone pressed **Remove** on the Posts page in Growth Hub;
- or a newer promo replaced it, in which case you get the new one.

There is only ever one live promo per business.

Cache the response on the WordPress side (e.g. a 5-minute transient) rather than calling on every page view. It counts toward the 30 requests a minute. A removed promo can therefore stay up for up to 5 minutes on the site, except the photo, which disappears straight away.

## GET /reviews

The business's Google rating and its newest Google reviews, for a reviews section on the website. Built from the reviews Growth Hub already syncs from Google (every 30 minutes), so a website visit never calls Google. Returns `null` when the business doesn't show reviews.

```bash
curl "https://app.foundfirst.us/api/v1/reviews?min_rating=4&limit=6" \
  -H "Authorization: Bearer ghk_..." \
  -H "Accept: application/json"
```

### Query parameters

| Parameter | Values | Default | Notes |
| --- | --- | --- | --- |
| `min_rating` | `4` or `5` | the business's setting | The lowest star rating to include. The business's own minimum (set by FoundFirst) is a floor: asking for 4 when the business is set to 5 still returns 5-star reviews only. |
| `limit` | `1` to `20` | `10` | How many reviews at most. |

### With reviews

```http
HTTP/1.1 200 OK
Cache-Control: max-age=3600, public

{
  "data": {
    "rating": 4.8,
    "review_count": 132,
    "review_url": "https://search.google.com/local/writereview?placeid=ChIJ...",
    "profile_url": "https://www.google.com/maps/place/?q=place_id:ChIJ...",
    "reviews": [
      {
        "name": "Sam O.",
        "initials": "SO",
        "photo_url": "https://lh3.googleusercontent.com/a/...",
        "rating": 5,
        "text": "Great trip, we limited out!",
        "date": "2026-11-04",
        "relative_date": "2 weeks ago"
      }
    ]
  }
}
```

| Field | Type | Notes |
| --- | --- | --- |
| `rating` | number or null | Google's overall average for the business (one decimal, e.g. `4.8`), over **all** its reviews, not just the ones returned. Null until the first sync after this feature went live, or when **Show overall Google rating on website** is off for the business (see below). |
| `review_count` | integer or null | Google's total number of reviews for the business. Null in the same cases. |
| `review_url` | string or null | Google's "write a review" page for the business. Null if the business has no Google review link set. |
| `profile_url` | string or null | The business on Google Maps. Null if the business's Google place isn't known. |
| `reviews` | array | Newest first (by when the review was written). Can be empty, e.g. no reviews with text at the minimum rating. |
| `reviews[].name` | string | As Google shows it, shortened: "Sam Olson" → `Sam O.`; a single name stays as it is; anonymous reviewers are `A Google user`. |
| `reviews[].initials` | string | For a letter avatar when there's no photo or the photo fails to load: `SO`, `C` for a single name, `G` for `A Google user`. |
| `reviews[].photo_url` | string or null | The reviewer's public Google profile photo. Null when Google gave none or the reviewer is anonymous. Hosted by Google: load it directly, and fall back to `initials` if it fails. |
| `reviews[].rating` | integer | 1 to 5 stars (in practice 4 or 5, from the minimum). |
| `reviews[].text` | string | The review text, never empty (reviews without text are left out). Google's "(Translated by Google)" part is removed. Plain text: escape it when you print it. |
| `reviews[].date` | string | When the review was written, `YYYY-MM-DD` in the business's timezone. **Work out "2 weeks ago" from this on the WordPress side**, so a cached response never shows a stale age. |
| `reviews[].relative_date` | string | "2 weeks ago" as of when Growth Hub built the response. Can be up to an hour old (see Caching). Prefer `date`. |

### Hiding the overall rating

FoundFirst can turn off **Show overall Google rating on website** for a business (it's on by default). Then `rating` and `review_count` are both `null`, and everything else (`review_url`, `profile_url` and `reviews`) is exactly as it would be with the setting on. The plugin already hides the star average and count when they're null, so no plugin change is needed. The plugin's heading ("Recent 5-star reviews from Google") and the "See all reviews on Google" link (`profile_url`) always show; this setting can't hide them.

Only what's public on Google is ever returned. No reviewer email, phone, Google review ID, owner reply or anything internal to Growth Hub.

### Without reviews

```http
HTTP/1.1 200 OK

{"data": null}
```

`data` is `null` when:
- **Show reviews on website** is off for the business (it's off until FoundFirst turns it on);
- the business isn't connected to Google;
- or its Google connection needs reconnecting.

Hide the reviews section when `data` is null. Don't show an error.

### Errors

| Status | When | Body |
| --- | --- | --- |
| `401` | Missing, wrong or revoked key (see Authentication). Don't retry. | `{"message": "Invalid or revoked site key."}` |
| `422` | `limit` isn't 1–20, or `min_rating` isn't 4 or 5. | `{"message": "limit must be between 1 and 20.", "errors": {"limit": ["…"]}}` or `{"message": "min_rating must be 4 or 5.", …}` |
| `429` | Over the shared 30 requests a minute per key (see Rate limits). | `{"message": "Too Many Attempts."}` with `Retry-After` |

### Caching

Growth Hub caches the response for an hour per business and parameters, and sends `Cache-Control: max-age=3600, public`. A review sync or a settings change (including **Show overall Google rating on website**) gives a fresh response on the next request. On the WordPress side, cache it for an hour too (e.g. a transient) rather than calling on every page view; it shares the 30 requests a minute with `/leads` and `/promo`.


## POST /site-report

Once a day the plugin reports what it can see about the WordPress site, for FoundFirst's monthly site review. Nothing here changes the site; the business comes from the site key, never the body.

```bash
curl -X POST https://app.foundfirst.us/api/v1/site-report \
  -H "Authorization: Bearer ghk_..." \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "plugin_version": "0.7.0",
    "wp_version": "6.9.1",
    "php_version": "8.3.14",
    "site_url": "https://brysguideservice.com",
    "theme": "Hello Elementor",
    "theme_version": "3.4.4",
    "plugin_updates": 3,
    "plugin_update_names": ["elementor", "wordpress-seo", "wordfence"],
    "core_update": "6.9.2",
    "search_discouraged": false,
    "form_test_url": "https://brysguideservice.com/wp-json/ffgh/v1/form-test",
    "forms": [
      {"page_url": "https://brysguideservice.com/contact/", "location": "Contact", "form_id": "7d1c2b3", "form_name": "Contact", "sends_to_growth_hub": true, "spam_protection": ["honeypot"]},
      {"page_url": null, "location": "Popup: Book a trip", "form_id": "a9e04f1", "form_name": "Booking", "sends_to_growth_hub": false, "spam_protection": []}
    ]
  }'
```

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `plugin_version` | string, max 20 | yes | The Growth Hub plugin's version (`FFGH_VERSION`) |
| `wp_version` | string, max 20 | yes | `get_bloginfo( 'version' )` |
| `php_version` | string, max 20 | yes | `PHP_VERSION` |
| `site_url` | URL, max 255 | no | `home_url()` |
| `theme` | string, max 100 | no | The active theme's name |
| `theme_version` | string, max 20 | no | |
| `plugin_updates` | integer, 0–1000 | yes | Plugins with an update waiting, from WordPress's cached update check |
| `plugin_update_names` | array of strings (each max 100), at most 100 | no | Their slugs. Only sent when the site owner allows it in the plugin's settings |
| `core_update` | string, max 20 | no | The WordPress version available, or null when WordPress is up to date |
| `search_discouraged` | boolean | yes | Settings → Reading → "Discourage search engines" |
| `form_test_url` | URL, max 2048 | no | From 0.11.0: the plugin's form test address, `rest_url( 'ffgh/v1/form-test' )`. Sent only while **Allow Growth Hub form tests** is on (the default). See [Plugin-verified form tests](#plugin-verified-form-tests) |
| `forms` | array, at most 100 | no | The site's Elementor Pro forms (from 0.10.0). Send `[]` when Elementor Pro is active with no forms; leave it out when Elementor Pro isn't active. See below |

Each item in `forms`:

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `page_url` | URL, max 2048, or null | yes | The published page the form is on. Null for a form in a template (popup, header, footer) |
| `location` | string, max 150, or null | no | The page's title, or the template's type and title (`Popup: Book a trip`) |
| `form_id` | string, max 50 | yes | The form widget's element ID (the `form_id` the form posts) |
| `form_name` | string, max 100, or null | no | The form's name in Elementor |
| `sends_to_growth_hub` | boolean | yes | "Send to Growth Hub" is in its Actions After Submit |
| `spam_protection` | array of `honeypot`, `recaptcha`, `recaptcha_v3`, `hcaptcha`, `turnstile`, `akismet` | yes (may be empty) | The form's spam fields, and Akismet when its Akismet switch is on |

Growth Hub's site crawl uses `forms` to flag forms that don't send to Growth Hub, and to know about spam protection that doesn't show in the page's HTML (Akismet).

Versions must look like versions (`6.9.1`, `8.3.14-1ubuntu`, `0.7.0-beta.1`).

### Responses

- **204 No Content**: stored. A second report from the same key on the same day (Central time) replaces the first, so retries are safe.
- **401**: bad or revoked key (don't retry).
- **422**: a field is wrong; the body says which (don't retry).
- **429**: rate limit. This counts toward the same 30 a minute as the other endpoints. One report a day never gets near it.

Reports are kept for 90 days.

## Plugin-verified form tests

From plugin 0.11.0. Growth Hub's Site QA form test normally sends a marked entry through the site's form the way a browser would. A form with a CAPTCHA, or behind a security plugin that blocks the test, can't be tested that way. Then Growth Hub asks the plugin to run the form's actions itself, on the server, without the CAPTCHA.

Growth Hub only stores a hash of each site key, so it can't sign its request with the key. Instead it sends the plugin a one-time **token**, and the plugin **claims** it from Growth Hub with its site key. Only the claim's answer says which form to run and with what values. A forged or replayed token can't be claimed, so nothing runs.

```
Growth Hub                                   Plugin (client site)
    |  POST {form_test_url}  {"token": ...}  ->  |
    |                                            |  checks switch, token, limits
    |  <-  POST /api/v1/form-tests/claim         |
    |      (Bearer site key) {"token": ...}      |
    |  200 {ref, form_id, values, ...}  ->       |
    |                                            |  runs the form's allowed actions
    |  <-  200 {"ran": [...], ...}               |
    |  <-  POST /api/v1/leads (Send to Growth Hub, as usual: marks the test passed)
```

### Step 1: Growth Hub → plugin, `POST {form_test_url}`

Growth Hub calls the `form_test_url` from the site's latest report. That's the plugin's REST route `POST /wp-json/ffgh/v1/form-test` (or `/?rest_route=/ffgh/v1/form-test` with plain permalinks; `rest_url()` gives the right one).

```http
POST /wp-json/ffgh/v1/form-test
Content-Type: application/json
Accept: application/json

{"token": "<40 letters and digits>"}
```

- The body has the token only: no form, no ref, nothing secret. The route is public (`permission_callback` returns true), because Growth Hub has no WordPress login. The claim is the check.
- Growth Hub waits up to 45 seconds and **never retries**: a second run would send the client a second test email.
- Before claiming, the plugin refuses:
  - when **Allow Growth Hub form tests** is off: the route isn't registered, so WordPress answers **404**;
  - a token that isn't 40 letters and digits: **400** `{"error": "bad_token"}`;
  - a token it has already seen in the last hour: **409** `{"error": "seen"}`;
  - more than 3 requests in an hour: **429** `{"error": "rate_limited"}`;
  - no site key in its settings: **503** `{"error": "not_connected"}`.
- If the claim fails (any answer but 200): **403** `{"error": "claim_failed"}`. Nothing has run.

After running the form, the plugin answers **200**:

```json
{
  "ran": ["email", "save-to-database", "growthhub"],
  "skipped": ["mailchimp", "redirect"],
  "errors": [],
  "elementor_pro": "3.33.1",
  "plugin_version": "0.11.0"
}
```

| Field | Notes |
| --- | --- |
| `ran` | Elementor action names that ran, in the order they ran |
| `skipped` | Actions in the form's Actions After Submit that weren't run (see the list below) |
| `errors` | `{"action": "email", "message": "Your submission failed because of a server error."}` for each action that failed. An error from an action is a real problem with the form (the mail server refused, the webhook answered non-200) |
| `runner_error` | Only when the plugin couldn't run the form at all: `form_not_found`, `elementor_pro_missing`, or `exception` (with `message`). That's a plugin problem, not the client's |
| `elementor_pro`, `plugin_version` | For the record |

Growth Hub treats this answer as information only. The test passes only when the marked lead arrives through `POST /leads`, as for a browser test.

### Step 2: plugin → Growth Hub, `POST /form-tests/claim`

```bash
curl -X POST https://app.foundfirst.us/api/v1/form-tests/claim \
  -H "Authorization: Bearer ghk_..." \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"token": "<the token from step 1>"}'
```

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `token` | string, 40 letters and digits | yes | Exactly as received |

Growth Hub answers **200** only when the token belongs to a waiting plugin test of **this key's business**, hasn't expired (10 minutes after it was sent) and hasn't been claimed. A claim works once.

```json
{
  "data": {
    "ref": "K7Q2M9XB4T",
    "form_id": "7d1c2b3",
    "page_url": "https://brysguideservice.com/contact/",
    "values": {
      "name": "FoundFirst form check (ref K7Q2M9XB4T)",
      "email": "formcheck@foundfirst.us",
      "phone": "701-555-0100",
      "message": "Automated form check – please ignore (ref K7Q2M9XB4T)"
    },
    "subject_prefix": "[TEST] FoundFirst form check: ",
    "notice": "This is an automatic test of your website form by FoundFirst (ref K7Q2M9XB4T). No customer sent it; nothing to do."
  }
}
```

- **404** `{"message": "Not found."}`: an unknown, expired, already claimed or other business's token. All four get the same answer (don't retry).
- **401**: bad or revoked key (don't retry).
- **422**: `token` missing or malformed (don't retry).
- **429**: rate limit (shared 30 a minute).

The plugin waits up to 10 seconds for the claim and never retries it.

### What the plugin runs

The plugin finds the form by `form_id` (preferring the one on `page_url`, or the global widget or template it uses) and runs it the way Elementor Pro's own form handler would, **except** these steps:

- **Validation doesn't run.** That's where Elementor's reCAPTCHA (v2 and v3), honeypot, Akismet and the required-field check live (`elementor_pro/forms/validation`), and where CAPTCHA add-ons usually hook in.
- **Field processing doesn't run** (`elementor_pro/forms/process`; in Elementor Pro only file uploads use it, and the test uploads no files).
- The `elementor_pro/forms/record/actions_before` filter and the `elementor_pro/forms/new_record` action don't fire, and Elementor's activity log and CF7DB components don't run. Other plugins' integrations hooked there don't run.

The entry:

- **Mapped fields** (from the form's Send to Growth Hub mapping) get `values`: name, email and message, and phone only when the phone field is required.
- **Other fields**, by type:
  - text fields: empty, or `values.name` when required;
  - email: `values.email`;
  - textarea: empty, or `values.message` when required;
  - select or radio: the first option with a value (a placeholder like `Choose one|` is skipped) when required;
  - number: its minimum or 1;
  - date: 30 days from now;
  - time: 10:00.
- **Acceptance and checkbox fields are never ticked**, even when required. So no SMS, VIP, age or email-list consent is ever sent.

Actions, in Elementor's own order, for those in the form's Actions After Submit:

| Action | Runs? |
| --- | --- |
| `email`, `email2` | Yes. While they run, every email WordPress sends gets `subject_prefix` before its subject and `notice` above its body |
| `webhook`, `slack`, `discord` | Yes |
| `save-to-database` (Collect Submissions) | Yes |
| `growthhub` (Send to Growth Hub) | Yes. It sends the marked lead through `POST /leads`, which marks the test passed |
| `mailchimp`, `activecampaign`, `getresponse`, `convertkit`, `mailerlite`, `drip`, `mailpoet`, `mailpoet3` | No (it would add a fake contact to a marketing list) |
| `redirect`, `popup` | No (browser only) |
| Anything else | No (unknown side effects) |

Each action that runs is followed by `elementor_pro/forms/actions/after_run`, as in Elementor, so Collect Submissions records which actions succeeded.

## Google Profile Check

A visitor types a business name and city and gets a score for that Google listing. The plugin calls these from its own WordPress REST routes, never from the browser. **Off for every business** until FoundFirst turns it on (Edit → Website plugin → Google Profile Check).

Growth Hub calls Google while the plugin waits, up to three calls of 3 seconds each, so allow **15 seconds** before giving up. Google's terms don't allow keeping its data: show the answer, then drop it. Don't cache, log or store any of it in WordPress (send it to the browser with `Cache-Control: no-store`).

### Limits

| Limit | Applies to | Over it |
| --- | --- | --- |
| 20 a minute per site key | new checks, and "Not your business?" separately | 429 `too_many_checks` |
| 5 an hour and 10 a day per visitor (`ip`) | new checks | 429 `too_many_checks` |
| 2 "Not your business?" lists per check, and only a listing from the latest list can be picked | `/match` | 429 `too_many_tries` |
| FoundFirst's monthly and daily Google budget | everything | 503 `busy` |

### POST /listing-checks

```bash
curl -X POST https://app.foundfirst.us/api/v1/listing-checks \
  -H "Authorization: Bearer ghk_..." \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Doe Plumbing",
    "city": "Grand Forks, ND",
    "turnstile_token": "XXXX.DUMMY.TOKEN.XXXX",
    "ip": "203.0.113.9",
    "page_url": "https://foundfirst.us/google-business-profile-check/"
  }'
```

| Field | Type | Rules |
| --- | --- | --- |
| `name` | string | **Required**, max 120. The business name as typed. |
| `city` | string | **Required**, max 120. City and state as typed. |
| `turnstile_token` | string | **Required**, max 2048. The Cloudflare Turnstile token from the visitor's browser. Checked with Cloudflare **before** Google is called. |
| `ip` | string | **Required.** The visitor's IP address (IPv4 or IPv6), for Turnstile and the per-visitor limit. Stored only scrambled. |
| `page_url` | string | Optional URL of the page, max 2048. |

**Found** (`200`):

```json
{
  "data": {
    "uuid": "9d1c7e7a-3f1e-4c8a-9a51-0b1f3e8c2d11",
    "status": "found",
    "business": {
      "name": "Doe Plumbing LLC",
      "address": "123 Demers Ave, Grand Forks, ND 58201, USA",
      "maps_url": "https://maps.google.com/?cid=123",
      "credits": []
    },
    "score": 72,
    "label": "Solid, with a few leaks",
    "checks": {
      "rating": "4.6 stars",
      "reviews": "18",
      "photos": "6",
      "hours": "Set",
      "website": "Linked",
      "category": "Plumber"
    },
    "comparison": {
      "query": "plumber in Grand Forks, ND",
      "position": 8,
      "competitors": [
        {"name": "Alpha Plumbing", "rating": 4.9, "reviews": 212, "photos": "10 or more", "maps_url": "https://maps.google.com/?cid=1", "credits": []}
      ],
      "you": {"rating": 4.6, "reviews": 18, "photos": "6"}
    },
    "contact": {
      "text_number": "+17015990187",
      "email": "info@foundfirst.us",
      "text_body": "Hi, I ran the Google Profile Check for Doe Plumbing and scored 72/100. Can you help?",
      "email_subject": "Google Profile Check: Doe Plumbing (72/100)"
    }
  }
}
```

- `checks` are ready to show. `photos` is a number up to 9, or "10 or more" (Google never returns more than 10). `rating` is "No rating yet" when there are no reviews. `hours` is "Set" or "Not set". `website` is "Linked", "Social page only" or "Not linked". `category` is Google's category, or "Not specific".
- `comparison` is `null` when the category is too general to compare by or the search failed; then say "We couldn't tell your category" and show no position. `position` is `null` when they weren't in the first 20 results. Competitors are in Google's order, without the visitor's own listing; `rating` may be `null`.
- **Credit Google** wherever these values show ("Google Maps", or its logo), plus any `credits`.
- `contact` fills the two buttons. `text_number` and `email` may be `null` when the business hasn't set them; the shortcode's own options win anyway. `text_body` and `email_subject` use the name as the visitor typed it.

**Closed** (`200`): Google shows the business as closed. No score.

```json
{"data": {"uuid": "…", "status": "closed", "closed": "permanently", "business": {…}, "score": null, "contact": {…}}}
```

`closed` is `permanently` or `temporarily`.

**Not found** (`200`): `{"data": {"uuid": "…", "status": "not_found", "contact": {…}}}`. The `contact` texts leave out the score.

**Errors:**

| Status | Body | Show the visitor |
| --- | --- | --- |
| 403 | `{"error": "not_enabled", "contact": {…}}` | The Busy message |
| 422 | `{"error": "bot_check_failed"}` or `{"error": "bot_check_failed", "reason": "stale"}` | "We couldn't confirm you're a person. Reload the page and try again." With `reason: stale` (Cloudflare says the token is invalid, expired or already used), first get a fresh token and send the check once more, quietly; show the message only if that fails too. |
| 422 | `{"message": "…", "errors": {…}}` | Validation, as elsewhere |
| 429 | `{"error": "too_many_checks"}` | "That's a lot of checks. Try again in an hour." |
| 503 | `{"error": "busy", "contact": {…}}` | The Busy message: over the budget, Google not answering, not set up, or Cloudflare not answering after today's checks without it are used up |

When Cloudflare gives no usable answer (no answer, 403, 429 or 5xx after 3 tries), the check still runs without the bot check, up to 15 a day (`foundfirst.listing_check.bot_check_skips_daily`); the per-visitor, daily and monthly limits still apply. A token that can't be real (over 2048 characters, or spaces, quotes, brackets, control or non-ASCII characters) gets `bot_check_failed` without Cloudflare being asked.

### POST /listing-checks/{uuid}/match

"Not your business?" Without `place_id`, it lists up to 5 other listings for the same name and city. With a `place_id` from that list, it scores that listing instead and answers like `POST /listing-checks` (same `uuid`).

```json
{"place_id": "ChIJ…"}
```

List (`200`):

```json
{"data": {"uuid": "…", "matches": [{"place_id": "ChIJ…", "name": "Doe Plumbing & Heating", "address": "…"}], "credits": []}}
```

An empty `matches` means nothing else came up. Errors as above, plus `404 {"error": "not_found"}` for an unknown `uuid` (or another business's), `422 {"error": "not_offered"}` for a `place_id` that wasn't in the latest list, and `429 {"error": "too_many_tries"}`.

### The report form

Send it through `POST /leads` (and the plugin's retry queue) with `listing_check` set to the check's `uuid`, the visitor's name and email (phone optional), and the SMS box as for any form. See `POST /leads`.

## POST /products

Product posts: when a product (for Blake's Marine, a `unit`) is published while available, the plugin sends it here. Growth Hub drafts captions from these fields only, brands the photo for Facebook, Instagram and Google, and emails the business for approval. The business comes from the site key, never the body.

```bash
curl -X POST https://app.foundfirst.us/api/v1/products \
  -H "Authorization: Bearer ghk_..." \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "external_id": "unit:812",
    "title": "2021 Bennington 22 SSBXP",
    "url": "https://blakesmarine.com/units/2021-bennington-22-ssbxp/",
    "image_url": "https://blakesmarine.com/wp-content/uploads/2026/12/bennington.jpg",
    "price": 45995,
    "sale_price": 42995,
    "call_for_price": false,
    "available": true,
    "status_label": "Available",
    "facts": [
      {"label": "Year", "value": "2021"},
      {"label": "Make", "value": "Bennington"},
      {"label": "Model", "value": "22 SSBXP"},
      {"label": "Condition", "value": "Used"},
      {"label": "Unit type", "value": "Pontoon"},
      {"label": "Length", "value": "22 ft"},
      {"label": "Engine make / model", "value": "Yamaha F150"},
      {"label": "Horsepower", "value": "150 HP"},
      {"label": "Engine hours", "value": "85 hrs"}
    ],
    "highlights": ["Tritoon package", "Bimini top"]
  }'
```

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `external_id` | string, max 100, letters, digits and `:_-.` | yes | Stable per product, e.g. `unit:{post ID}`. The duplicate guard: the same ID never makes a second post |
| `title` | string, max 200 | yes | |
| `url` | URL, max 2048 | yes | Must be on the business's website (or a subdomain) |
| `image_url` | URL, max 2048 | yes | The main photo (Featured Image, else `photo_1`). Must be on the website, a subdomain, or a host in `PRODUCT_POSTS_EXTRA_IMAGE_HOSTS`. JPEG, PNG or WebP, up to 15 MB |
| `price` | number or null | no | Whole dollars are fine. Ignored with `call_for_price` |
| `sale_price` | number or null | no | When set, the site shows `price` crossed out |
| `call_for_price` | boolean | yes | The site shows "Call for price" instead of a number. No price is kept at all |
| `available` | boolean | yes | From the availability mapping (Statuses). Only available products are ever posted |
| `status_label` | string, max 100 | no | The status term's name, e.g. "Sale Pending". Shown in the skip note |
| `facts` | array of `{label, value}` (each max 60/300), at most 40 | yes (may be empty) | Only fields shown for the unit's current spec set, never stale hidden ACF values. Make, Condition and Unit type come from their taxonomies |
| `highlights` | array of strings (each max 200), at most 10 | no | One selling point per item |

### Responses

Always JSON: `{"result": "...", "id": 123}`.

- **202 `started`**: a new product post was created.
- **200 `redrafting`**: the product changed before it posted, so it's drafted again and needs a new approval (an older approval link stops working).
- **200 `skipped`**: it's no longer available (`available: false`) and hadn't posted, so it won't.
- **200 `unchanged`**: the same as last time (a changed `status_label` alone counts as the same). Safe to retry.
- **200 `already_done`**: it already posted or was skipped. Nothing more happens.
- **200 `not_available`**: a new product that isn't available. Nothing is made.
- **200 `not_enabled`**: product posts are off for this business.
- **401**: bad or revoked key (don't retry).
- **422**: a field is wrong, or a link isn't on the business's website (don't retry).
- **429**: rate limit (shared 30 a minute).
