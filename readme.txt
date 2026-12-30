=== WP qURL ===
Contributors: justingreerbbi
Tags: qurl, layerv, security, access control, secure links, protected pages
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.7.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lock WordPress pages and open them only for people who use an authorized LayerV qURL.

== Description ==

WP qURL protects WordPress pages with [LayerV](https://layerv.ai/) qURLs.

A protected page is registered with LayerV as a **resource**. A **qURL** is a time-limited access link to that resource, created for one person. When that person opens the qURL, LayerV authorizes them and serves the page to them. The page on your site answers only the requests LayerV forwards for an authorized qURL, and logged-in users who can edit the page. Everyone else gets "Access denied", and the page is left out of search, feeds, the REST API and sitemaps.

= How protection works =

1. You turn on **Protect this page with qURL**. The plugin registers the page URL with LayerV as a resource, creates a random secret for that page, and stores it on the resource as its origin header.
2. You create a qURL for the page. LayerV returns the qURL link once; you copy it and send it to the person it is for.
3. The person opens the qURL link. LayerV checks that the qURL is active (not expired, revoked or consumed), starts a session, and requests the page from your site with the origin header attached.
4. The plugin compares that header with the page's secret. A match shows the full page; anything else is refused with a 403.
5. When the qURL expires, is revoked, or a one-time qURL is consumed, LayerV stops forwarding requests and the page is locked for that person again.

= Secure WP: sign-in lock =

Under **qURLs → Secure WP** you can lock the WordPress sign-in screen so it opens only through a qURL. Everyone else gets your theme's 404 page from wp-login.php. You still sign in with your password; the qURL only decides who can see the form. People who are already signed in are never affected.

1. **Register the sign-in gate.** A hidden address on your site is registered with LayerV as its own resource, with its own origin header secret.
2. **Create your login qURL.** A reusable qURL for the gate, valid for up to 30 days (LayerV's limit). It is shown once: save it in your password manager or as a bookmark. Extend it from the same screen before it expires.
3. **Save your ways back in.** Create a one-time recovery code and note the wp-config.php line that turns the lock off, then confirm you saved them.
4. **Test it.** In a private window, open your login qURL. You should land on the sign-in screen.
5. **Turn the lock on.** The button stays disabled until the steps above are done and the test passed within the last hour. You stay signed in.

Opening the login qURL takes you to the hidden gate through LayerV. The gate gives your browser a one-time pass and sends it to this site's wp-login.php, which sets a short sign-in cookie (15 minutes by default) so the form opens. Signing in through LayerV's own address cannot work, because WordPress's login cookie would belong to LayerV's address.

While the lock is on, these keep working without a qURL: the password form of password-protected posts, password reset links and personal data request links that WordPress emails (when their key is valid), and signing out. The lost-password and registration forms need the qURL like the sign-in form. XML-RPC is blocked too, unless you turn that option off.

= Features =

* Protect a page: it opens only through an authorized qURL, or for logged-in users who can edit it
* Each protected page is a LayerV resource with its own CRID and its own origin header secret
* Create qURLs from the admin or the page editor, one per person, each with a label
* Set when a qURL expires, the session duration, one-time use, and max sessions
* Extend or revoke one qURL, or revoke a resource and all its qURLs
* The qURL link is shown once and never stored
* Access log filled by signed LayerV webhook events, which also keep each qURL's status current
* Optional **Create qURL** block so visitors or logged-in users can create a one-time qURL for themselves
* **Secure WP**: lock the WordPress sign-in screen so it opens only through a qURL

= Requirements =

* A [LayerV](https://layerv.ai/) account and an API key with the `qurl:read` and `qurl:write` scopes
* WordPress 6.3+
* PHP 8.0+ with OpenSSL
* A site served over HTTPS that LayerV can reach from the internet

== Installation ==

1. Upload the `wp-qurl` folder to `/wp-content/plugins/`
2. Activate the plugin
3. Go to **qURLs → Settings** and paste your LayerV API key
4. Click **Test connection**
5. Edit a page, turn on **Protect this page with qURL**, and update it. The meta box shows **Registered** once LayerV has the page's origin header.
6. Create a qURL for the page under **qURLs → Create qURL** (or use **Create qURL for this page** in the editor)
7. Copy the qURL link and send it to the person it is for. Opening the page URL directly stays blocked.

= Access log (optional) =

1. Go to **qURLs → Webhooks**
2. Choose the events
3. Click **Register webhook**
4. Open a qURL and check **qURLs → Access log**

== Frequently Asked Questions ==

= What is a resource, and what is a qURL? =

A resource is the thing LayerV protects: here, one page URL. LayerV identifies it by a CRID that never changes. A qURL is an access link to a resource, with its own expiry, session duration and limits. One resource can have many qURLs, and revoking one does not affect the others.

= Why is the qURL link shown only once? =

LayerV returns the qURL link only when the qURL is created, and the plugin does not store it. If the link is lost, revoke that qURL and create a new one.

= Who can see a protected page without a qURL? =

Logged-in users who can edit that page, and users who can manage qURLs. Everyone else needs a qURL.

= A protected page says “Not registered”. What does that mean? =

The page is locked, but LayerV does not yet hold its origin header, so no qURL can open it. Click **Register with LayerV** on the **qURLs** screen, or update the page. This also applies to pages protected with a version before 1.6.0 until they are registered once.

= What is not protected? =

Only the page itself is locked. Files in the media library, and theme or plugin assets, keep their public URLs. A cache or CDN in front of the site must not cache protected pages; the plugin sends no-store headers and the usual do-not-cache signals for this.

= Who can create qURLs? =

Administrators, editors and authors. Administrators manage every resource; other users manage the qURLs they created.

= Can visitors create a qURL for themselves? =

Yes. Add the **Create qURL** block, choose the page it should open, and publish. Who may use it, its daily limit and its expiry are under **qURLs → Settings**.

= Do I need a new LayerV API key after an update? =

No. The saved key is kept. Leave the API key field blank when you save other settings.

= I am locked out of the sign-in screen. How do I get back in? =

Use any of these:

* Your saved login qURL.
* A new login qURL created in your LayerV dashboard for the “Sign in to …” resource.
* Your recovery code: open `https://your-site/wp-login.php?wp_qurl_recovery=YOUR-CODE`. It works once; create a new one afterwards.
* Add `define( 'WP_QURL_DISABLE_LOGIN_LOCK', true );` to wp-config.php, which turns the lock off.
* Rename the `wp-qurl` plugin folder over SFTP, which turns the whole plugin off.

= Does Secure WP work with other plugins that hide or move the login page? =

Use one or the other. The lock guards wp-login.php, so Secure WP will not turn on while another plugin changes the sign-in address. Login forms that other plugins put on the front end (for example a shop's account page) are not covered.

== Developer Hooks ==

* `wp_qurl_create_qurl_args` — filter the arguments before a qURL is created
* `wp_qurl_pre_create_qurl` — short-circuit qURL creation
* `wp_qurl_created` — action after a qURL is created; receives the one-time `qurl_link`
* `wp_qurl_revoked` / `wp_qurl_resource_revoked` — actions after a qURL or a resource is revoked
* `wp_qurl_can_view_protected_page` — filter whether the current request may see a protected page
* `wp_qurl_origin_header_name` — filter the origin header name (default `X-Wp-Origin-Verify`)
* `wp_qurl_origin_header_synced` — action after a page's origin header is set or rotated on LayerV
* `wp_qurl_user_can_self_serve` — filter who may use the Create qURL block
* `wp_qurl_resolve_endpoint` / `wp_qurl_is_endpoint_allowed` / `wp_qurl_allowed_target_hosts` — target URL validation for the block
* `wp_qurl_visitor_endpoints` — block targets that visitors may create a qURL for
* `wp_qurl_webhook_received` — action after a verified webhook event
* `wp_qurl_log_page_served` — filter; return false to stop logging pages served through a qURL
* `wp_qurl_require_webhook_signature_v2` — filter; return false to accept the older body-only signature
* `wp_qurl_login_lock_allow_request` — filter; return true to let a sign-in request through without a pass
* `wp_qurl_login_pass_lifetime` — filter the sign-in cookie lifetime in seconds
* `wp_qurl_login_lock_404_template` — filter the template used for blocked sign-in requests
* `wp_qurl_login_lock_enabled` / `wp_qurl_login_lock_disabled` — actions when the lock is turned on or off
* `WP_QURL_DISABLE_LOGIN_LOCK` — constant in wp-config.php; `true` turns the sign-in lock off

The 1.5 hook names (`wp_qurl_mint_args`, `wp_qurl_pre_mint`, `wp_qurl_minted`, `wp_qurl_user_can_mint_self`, `wp_qurl_allowed_mint_hosts`) still run and are reported as deprecated.

== Screenshots ==

1. Protected pages and resources
2. Create qURL form
3. Resource with its qURLs and access log
4. Settings and quota
5. Page editor box to turn on protection

== Changelog ==

= 1.7.0 =
* New **Secure WP** screen: lock wp-login.php so it opens only through a qURL. Visitors without one get the theme's 404 page. Setup cannot lock you out: the lock turns on only after the sign-in gate is registered, a login qURL works in a private-window test, and a one-time recovery code is saved. `WP_QURL_DISABLE_LOGIN_LOCK` in wp-config.php turns it off.
* Password-protected posts, valid password reset and privacy request links, and signing out keep working while the lock is on. XML-RPC is blocked by default while the lock is on.
* Every admin screen reminds you when the lock is on and your last login qURL expires within five days.
* New hooks: `wp_qurl_login_lock_allow_request`, `wp_qurl_login_pass_lifetime`, `wp_qurl_login_lock_404_template`, `wp_qurl_login_lock_enabled`, `wp_qurl_login_lock_disabled`

= 1.6.3 =
* Fix: page-served entries were never written on sites whose access log table has a unique index on `delivery_id` (left by an early version). The database rejected each one as a duplicate of an older row without a delivery ID. Rows without a LayerV delivery ID now use their own event ID, which also stops a webhook event sent without `QURL-Delivery` from failing the same way.

= 1.6.2 =
* Access log: the screen shows how the last request for a protected page was handled: when a page was last served through a qURL and whether its log entry was written (with the database error if not), and when a request was last refused and why
* Access log: if a page-served entry cannot be written, the next load tries again instead of waiting 10 minutes

= 1.6.1 =
* Access log: each time a protected page is served through a qURL it is logged as “Page served through qURL”, once per visitor per 10 minutes. LayerV does not always send `qurl.accessed` for URL resources, and 1.6.0 had stopped logging visits on the site.
* Access log: a resource's log now matches its events by CRID and by public key, so events that carry only `resource_id` appear on the resource. Events without a CRID are stored with the CRID this site knows.
* Access log: entries logged in the same second are listed newest first
* Webhooks: the screen shows the last event received and, if one was rejected, why (missing or malformed V2 headers, signature mismatch, or clock difference)
* New filter `wp_qurl_log_page_served` to turn off page-served logging

= 1.6.0 =
* Security: a protected page now opens only for requests that carry the page's LayerV origin header secret. Earlier versions unlocked on the `Referer` header, which any client can set. No cookie, referrer or IP address unlocks a page any more.
* Each protected page is registered as a LayerV resource (`POST /v1/resources`) with its own origin header, and qURLs are created with `POST /v1/resources/{crid}/qurls`. The older `POST /v1/qurls` call now requires a resource name and was failing without one.
* Extend and revoke use the resource-scoped qURL endpoints; a revocation LayerV reports as pending is treated as revoked
* Webhooks are verified with `QURL-Signature-V2` and `QURL-Timestamp`, rejecting events older than five minutes and replays
* Webhook events keep qURL status current: consumed, expired and revoked. Opening a resource also refreshes status and use counts from LayerV.
* Terminology follows the LayerV docs: resource, CRID, qURL, qURL link, create, revoke, extend, label, session duration, max sessions, one-time use. “Mint”, “portal link” and “token” are gone from the interface.
* New Create qURL field: resource name. New actions: Register with LayerV and Rotate secret.
* Quota uses the current fields (active resources) instead of the deprecated active qURL fields
* qURL links stored by old versions are erased, and the unused viewing-grants table is dropped
* Durations and limits are validated against LayerV's ranges before the API is called
* Renamed hooks: `wp_qurl_create_qurl_args`, `wp_qurl_pre_create_qurl`, `wp_qurl_created`, `wp_qurl_user_can_self_serve`, `wp_qurl_allowed_target_hosts`. The old names still work and are deprecated. REST routes are `/wp-qurl/v1/qurls` and `/wp-qurl/v1/qurls/status`; `/mint` and `/mint/status` remain as aliases.

= 1.5.22 =
* Rewrite admin, block, and blocked-page copy into short language for site editors

= 1.5.21 =
* Remove Active Sessions from resource logging, the page activity box, and the resource detail tabs. URL-type LayerV resources do not report origin sessions.

= 1.5.20 =
* Rename Create qURL to Mint qURL across admin, metaboxes, the Gutenberg block, and documentation
* Use LayerV terms: mint a qURL for a resource, not create an access token
* Show access log, session, expiration, and webhook delivery times in the WordPress site timezone

= 1.5.19 =
* Log a qURL access when a verified LayerV visit unlocks the page, even if LayerV does not send qurl.accessed for URL-type resources
* Deduplicate origin unlocks against webhook qurl.accessed events
* Subscribe to qurl.created by default and keep webhook event subscriptions in sync
* Accept webhook deliveries when CGI strips QURL-* headers but the signed body is valid
* Return a simple health response for GET/HEAD on the webhook receiver

= 1.5.18 =
* Fix Account Quota percent display: LayerV already returns 4.5 for 4.5%, so values are no longer multiplied by 100
* Show active protected resources against the plan cap (for example 3 / 10) instead of a misleading “Active qURLs” percentage

= 1.5.17 =
* Show minted access links once at creation, then discard them so reloads cannot redisplay the portal URL
* Remove CRIDs, resource keys, stored portal URLs, IPs, user agents, and webhook receiver URLs from admin screens
* Add a qURL Activity meta box on protected pages listing issued links and active sessions
* Stop returning stored portal URLs from the frontend mint status endpoint

= 1.5.16 =
* Block protected page content on REST (`/wp-json/wp/v2/pages/{id}`), search, excerpts, feeds, oEmbed, and sitemaps
* Keep protected pages out of public queries so titles and excerpts no longer leak in search results
* REST still returns 403 for guests and for logged-in users who are not the page author or a qURL admin
* Yoast and Rank Math sitemaps no longer list protected permalinks
* LayerV Referer is accepted only on the HTML permalink, not on API or search surfaces

= 1.5.15 =
* Authorize on the real page permalink instead of minting a separate `/qurl-in/{token}` WordPress URL
* Mint LayerV URL resources with the page permalink as `target_url`
* Always 403 leftover `/qurl-in/` requests (that path was a direct-access bypass)
* Keep a signed grant cookie for return visits after a verified LayerV arrival
* Render the full theme (header, navigation, footer) for authorized viewers

= 1.5.14 =
* Distinguish a LayerV arrival from a typed address-bar visit (`qurl.link` / `*.qurl.site` Referer plus `Sec-Fetch-Site: cross-site`)
* Avoid content-only unlocks so authorized viewers get the normal page template
* Send no-cache / private headers so LiteSpeed does not store Access Denied for granted visitors

= 1.5.2 =
* Receive LayerV webhooks on a front-end query URL so plugins that disable the REST API cannot drop `qurl.accessed` events
* Keep the signed REST webhook route as a fallback
* Ignore browser password autofill when saving the LayerV API key

= 1.5.1 =
* Add a local grants table (`wp_qurl_grants`) for WordPress-side viewing grants
* Issue and expire grants independently of the LayerV API schema

= 1.5.0 =
* Rewrite page unlock around WordPress-side grants and a signed access cookie
* Stop relying on LayerV origin sessions for URL-type resources (those redirects often never create a session on this host)
* Protect pages for visitors who used a minted qURL while keeping direct permalink visits blocked
* Record `qurl.accessed` / revoke webhook events against local grants

= 1.3.2 =
* Add an **Allow visitors** block option so logged-out users can generate access links when enabled
* Verify visitor minting server-side against published blocks with visitor access enabled
* Track anonymous visitor links with a secure cookie and per-visitor rate limits

= 1.3.1 =
* Fix plugin activation fatal caused by resolving the REST URL before WordPress initializes rewrite rules
* Register block scripts and styles on `init` in accordance with the WordPress asset lifecycle
* Defer frontend REST configuration and nonce generation until the qURL block renders
* Load translations after WordPress initializes the current locale
* Restrict author-level resource, dashboard, token, and access-log operations to resources they created
* Return explicit REST authorization errors and validate endpoint parameters
* Add automatic database schema upgrades and safe PHP 8 date parsing
* Use authenticated AES-256-GCM encryption while retaining support for existing encrypted values
* Stop trusting spoofable proxy IP headers unless explicitly enabled
* Declare compatibility with WordPress 7.0 and PHP 8.x

= 1.3.0 =
* qURL Access Link Gutenberg block for frontend self-service minting
* Shared `Service` core used by admin and public REST API
* Public REST endpoints: `POST /wp-json/wp-qurl/v1/mint`, `GET /wp-json/wp-qurl/v1/mint/status`
* `mint_qurl_self` capability and frontend block settings (roles, rate limits, hosts)

= 1.2.1 =
* Fix webhook registration button remaining disabled with a configured API key
* Preserve periods in LayerV webhook event names
* Synchronize signing secrets when linking an existing webhook

= 1.2.0 =
* Webhook management UI — register, update, sync, and unregister via LayerV API
* LayerV signing secret stored automatically on registration
* Webhook receiver uses QURL-Event header and delivery deduplication
* Recent delivery log for troubleshooting

= 1.1.1 =
* Page protection now validates against live LayerV sessions on every request
* Removed cookie, transient, and webhook-based access grants

= 1.1.0 =
* Page protection meta box on page editor
* Front-end access gate validates LayerV sessions, cookies, and webhook grants
* Create qURL form pre-fills target URL from page editor

= 1.0.0 =
* Initial release
* Create, list, and revoke qURLs via LayerV API
* Dashboard with resource and token management
* Active session viewing via API
* Webhook-based access event logging
* Encrypted API key storage
* Role-based capabilities

== Upgrade Notice ==

= 1.7.0 =
Adds Secure WP, an optional sign-in lock that opens wp-login.php only through a qURL. It stays off until you set it up.

= 1.6.3 =
Fixes “Page served through qURL” entries not being written on sites upgraded from early versions.

= 1.6.2 =
Shows on the Access log screen how the last protected-page request was handled, to troubleshoot missing visit entries.

= 1.6.1 =
Fixes missing access log entries: visits through a qURL are logged again, and the Webhooks screen shows why a delivery was rejected.

= 1.6.0 =
Security release. Protected pages stay locked after the update and open through a qURL once each page is registered with LayerV: this runs in the background, and qURLs → Register with LayerV does it immediately. Existing qURLs for protected pages keep working after that. Webhook deliveries are now verified with QURL-Signature-V2.

= 1.5.21 =
Removes the unused Active Sessions views. Access Log remains the source of visit history.

= 1.5.20 =
Admin copy uses LayerV mint/resource naming. Access log and other records display in the WordPress site timezone.

= 1.5.19 =
Access Log records verified page visits even when LayerV does not emit qurl.accessed for URL resources.

= 1.5.18 =
Fixes Account Quota % by treating LayerV percent fields as already-scaled percentages.

= 1.5.17 =
Access links are shown only at mint time and are no longer stored for later copy. Protected pages now include a qURL activity overview.

= 1.5.16 =
Protected pages are hidden from REST, search, excerpts, and sitemaps. Remint any qURL that still targets a `/qurl-in/` URL against the real permalink.

= 1.5.15 =
Authorization now runs on the page permalink. Leftover `/qurl-in/` links are denied. Create a new qURL whose target is the real permalink.

= 1.5.14 =
Verified qURL visits render the full theme. Typed visits to leftover admit URLs stay blocked.

= 1.5.2 =
Webhooks use a front-end receiver so REST-blocking plugins no longer drop LayerV events. Re-register or sync the webhook URL after updating.

= 1.5.0 =
Page unlock is handled in WordPress after LayerV verification. Existing API keys are unchanged.

= 1.3.2 =
Adds an optional block setting to let visitors generate qURL access links without logging in.

= 1.3.1 =
Fixes activation errors on current WordPress releases and adds WordPress 7.0/PHP 8.x compatibility.

= 1.3.0 =
Adds the qURL Access Link block and public mint REST API for logged-in users.

= 1.1.0 =
Adds per-page qURL protection in the page editor.

= 1.0.0 =
Initial release of WP qURL.
