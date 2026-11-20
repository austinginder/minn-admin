# Security policy

Minn Admin is an admin surface: it manages content, users, plugins and
settings on real sites, so security reports get priority over everything
else.

## Reporting a vulnerability

Email **security@minnadmin.com**. You can expect an acknowledgment within
48 hours and a fix or a concrete timeline within a week for anything
exploitable. Credit is yours unless you ask otherwise; coordinated
disclosure timing is negotiable and reasonable.

Please include the Minn Admin version, the role of the user in your
reproduction (admin-only issues are still issues, but capability context
changes severity), and steps or a request trace.

## Supported versions

The latest release. Minn ships small releases frequently and the built-in
updater verifies each download against a published sha256, so staying
current is cheap; fixes are not backported.

## Scope

The `minn-admin` plugin: its REST routes, the admin app, bundled adapters
and the self-updater. Out of scope: the minnadmin.com website, third-party
plugins that integrate with Minn (report those to their authors; if Minn's
handling of their data is the problem, that part is in scope), and issues
requiring an already-compromised administrator account.

## Design notes for reviewers

A few properties worth knowing before auditing (details in
[docs/goals.md](docs/goals.md) and the code):

- The app gate requires a logged-in user with `edit_posts`; every REST
  route carries its own server-side `permission_callback` on top of that.
- Third-party plugins integrate as data descriptors only. Their HTML/CSS/JS
  never reaches the app and their PHP never prints into Minn's render paths
  (the one place it runs, a check of which blocks render cleanly enough to
  offer for insertion, discards the output; the one exception is Query
  Monitor, whose own panel, CSS and JS print into the app's page for
  whoever Query Monitor itself lets view it, as it prints into wp-admin);
  values are escaped at the
  render edge, for each context they land in (a URL in a style attribute
  is escaped for the stylesheet and then for the page). Preview CSS that exists only once a page has run comes from a
  sandboxed copy of that page: an opaque origin with no cookies, no storage
  and no reach into the app, which can still load the page's scripts and
  stylesheets. A published page is fetched as a visitor sees it; only a
  draft's preview carries the editor's session. Only stylesheet URLs and CSS
  text come back from it.
- When a shim must read third-party serialized storage, it uses a bounded
  parser or constrained decoding, validates the resulting shape, and does
  not instantiate arbitrary classes. An exact vendor class allowlist is
  used only where the vendor API requires its own value objects. Shim SQL
  is prefix-scoped and prepared.
- Updates install only after the downloaded zip's sha256 matches the value
  published in the release manifest. That pin is only as strong as the TLS
  on the manifest fetch, which is why the manifest URL is pinned in code and
  why the dev-mode flag that relaxes certificate checking is refused on a
  site whose environment type is production, and never applies to the
  package download.
- Run on Minn installs a Minn release only when its sha256 matches, it
  carries a signature from a key pinned in code, and it holds exactly the
  version the update service named, downloaded from that version's own
  path. It never installs a release older than the floor Minn Admin
  carries (`Minn_Admin_Switch::ENGINE_FLOOR`), nor one older than the
  highest release that site has switched to (it rises only when a switch
  completes, never on a check or on what the service names): a signature covers
  bytes, not which release they are, so the floor rises whenever a release
  fixes something an older one would bring back. Builds signed with a
  release key that hold the same version are interchangeable to whoever
  controls the service's answer; telling them apart needs pre-releases
  stamped with their own version or signed with a key that is not a
  release key. A wp-config switch is offered
  only when nothing PHP ran before the define may define the same
  constant (what wp-config.php loads, a PHP `auto_prepend_file`, every file
  PHP lists ahead of wp-config.php). A file with no `define(` call and no
  mention of the constant cannot define it, whatever its size; a file over
  512 KB is judged by pattern rather than parsed (any define of the
  constant, even in a comment, or of a name it cannot read, counts), and a
  file that cannot be read, or is over 8 MB, locks the switch.
- Maintenance mode holds back the front end (including form posts that
  plugins process once the request is routed, from `parse_request`
  priority 15 on, such as Contact Form 7 and Gravity Forms; a plugin that
  answers earlier, on `init`, `wp_loaded` or `parse_request` below 15, is
  not held: Formidable's form posts, LatePoint's booking route and JetTabs'
  template requests, for example), feeds,
  the REST API, admin-ajax, admin-post, XML-RPC, comment and trackback
  posting, signup and activation. Signing in (`wp-login.php`, or a login
  screen a plugin has moved), `wp-cron.php` and WooCommerce's payment
  callbacks (`?wc-api=` or `/wc-api/`) are deliberate exemptions: you have
  to be able to log in to a site you are staging, scheduled work should keep
  running behind the holding page, and a payment provider's callback about
  an existing order must not be lost.
- Writes that would hand over the site are fenced under every
  `minn-admin/v1` request, whatever the route's own gate let through
  (`includes/class-minn-admin-fences.php`): the registration, default-role,
  admin-email, address and upload-path options, active plugins and the
  theme, role definitions, network settings, a role or capability grant or
  removal that carries power, and a powerful account's login, password,
  email or password-reset key each need the caller's own capability, the
  one WordPress asks on its own screens. Names are matched without regard
  to case or trailing spaces, as MySQL matches them. MySQL's default
  collation also ignores accents and width, which no folding can follow
  in full, so while the fence is up a user setting named with a byte
  outside printable ASCII is refused, an option so named needs every
  capability any fenced option asks (ACF keeps a non-Latin label's
  letters in its field names, so on a network only a super admin saves
  such an options field in Minn), and a network setting so named needs
  the network's owner. A refusal answers 403
  `minn_write_fenced` and logs one line,
  `minn_write_fenced user= route= refused=`. The main network's super
  admin (`Minn_Admin::install_owner()`) is not fenced. Writes made with raw
  SQL are outside the fence, as they are outside every WordPress hook.
  Minn's own raw writes touch no fenced option: under WP Freighter,
  switching Minn on or off for a tenant edits that tenant's
  `active_plugins` row directly, for a caller with `manage_options`
  (Freighter's owner role), and touches only Minn's own entry; a refused
  licence paste puts back the licence rows the vendor's call changed, and
  a licence change clears the licence check caches some vendors keep in
  options. A refused account change is put back after core has acted on
  it (a password set through `wp_set_password()` included; on WordPress
  6.2 to 6.6 that action carries no earlier hash, so such a change is
  refused but stays, and before 6.2 there is no action to see it), so a
  listener on `wp_set_password` has already run and the "your
  password or email changed" notice may still go out; no Minn route below
  `edit_user` reaches that write, so the fence there is a backstop. A role
  grant is judged by what the role can do when it is granted; making that
  role more powerful later is a role-definition write, which is fenced. A
  network setting deleted under another spelling of its name is refused and
  logged but only the super admins and network-active plugins can be put
  back, since core fires no hook before that delete. The fence guards the
  stored value, not code that runs before it: activating a plugin loads it
  and switching a theme fires its hooks first, so Minn's routes that do
  either ask the activation capability themselves (a plugin update leaves a
  plugin the update switched off inactive for a caller who may not activate
  plugins, and says so).
- No credential the database browser would redact leaves in a `minn-admin/v1`
  response, whatever route built it (`includes/class-minn-admin-egress.php`).
  The response is checked as it is sent, as JSON text, so keys, nested
  objects and links count too: every copy of a credential, raw,
  JSON-escaped, URL-encoded or inside a base64 token, becomes
  `[redacted:<fingerprint>]`, and the response logs one line,
  `minn_egress_redacted route= count=`. A response is searched only when
  some run of text in it is shaped like a key (letters and digits mixed),
  so a base64 copy whose encoded form is not (about one in eight 32-digit
  hex keys) can pass in a response that holds nothing else key-shaped. A route that hands a credential to its
  owner on purpose (the WP Migrate connection key, the Disembark command,
  a one-time login link) names that exact value, which passes in that
  response only. A save that sends a redacted value back gets the real one
  restored, but only into the place in the option that held it (the same
  keys down to it) and only where the browser still counts it as a
  credential, so a screen that showed it cannot overwrite it; a token
  anywhere else refuses the save (400) and the stored value stays. A
  settings screen declared through `minn_admin_settings()` holds its save
  to the same rule itself, before anything is written: on a screen over
  the options API (Perfmatters, Autoptimize, ACF options pages, JetEngine
  options pages, and any field the tier stores itself) each placeholder goes back through the same restore an option write
  runs (`Minn_Admin_Egress::restore_value()`): to the credential the page
  was shown for it, only at the same place in the value, and
  a placeholder anywhere else, or one whose credential would no longer read
  as a key after the edit, refuses the save (400). A screen over another
  store (Fluent Forms emails, Asset CleanUp's settings row, FluentSMTP and
  Gravity SMTP through their own settings APIs) refuses any placeholder
  left in an edit. A field the tier stores itself writes only the option
  leaf it declares, one update per option so the plugin's own sanitizer
  runs, and a screen that cannot take a save (its settings are the
  network's, or the plugin has stored none yet) answers every save with its
  reason before reading the body. A
  value sent back as the page was served it counts as unchanged, a field
  the caller may not change answers 403, the plugin's own validator runs on
  every change, and a refusal names its fields and writes nothing. The page
  sends what it loaded beside each edited value, so a value changed since
  answers 409 instead of being overwritten; that base is compared with the
  value as served, credentials masked, and only after the field gates, so it
  cannot test a guess at a key. `tests/settings-tier-conformance.test.php`
  holds every declared screen to these rules. Every
  other store (snippet code, posts, table rows, files) has no restore: its
  routes treat a field sent back exactly as the read served it as
  unchanged, and refuse a write that would store a token, with two
  exceptions: a kernel edit action passes the body to its adapter without
  that compare, and an editor field panel (ACF, Meta Box, Pods, ACPT,
  JetEngine) skips an untouched value but writes an edited one, or a
  repeater edited beside a masked row, as sent. Because a field served
  masked is compared against the real value, a save's 200 or 400 tells
  whether that field holds a given masked key. An export file
  that would carry a credential is refused rather than handed out with the
  token in it, keys holding a "/" included however the JSON escapes it.
  Text a screen shortens is masked whole before it is cut
  (`Minn_Admin_Egress::clip()`), so a key that runs across the cut never
  shows in part; the transients list instead hides a value whose whole
  stored form the browser would redact or withhold. A copy in another case,
  in hex, or split across two values is not caught, as it is not in the
  browser either. Keys shorter than 16
  characters (Akismet's 12-character key, short CleanTalk keys, WP
  Rocket's 8-character key) are hidden by their row's name only: the
  database browser redacts those rows and the licence readers report them
  as present or absent, but the fence does not search for their values,
  since a needle that short would match ordinary text. Per-user tokens
  (Yoast SEO's AI tokens, two-factor seeds, sessions) are likewise hidden
  by their row's name only, so the fence's list stays bounded on a site
  with many users. Each bundled integration declares where its plugin
  keeps its keys with `minn_admin_secrets()`, beside the code that detects
  the plugin: option and network option rows (by name, by a `prefix*`
  shape, or by the leaves inside a row whose names do not say secret, such
  as Contact Form 7's reCAPTCHA and Turnstile secrets, filed under the
  public site key), user meta, per-user tokens and table columns. The
  browser and the fence read the declarations together with the central
  lists, which stay for plugins no integration covers. A declaration is
  made when its file loads, so a deactivated plugin's keys stay hidden.
  Columns holding one token per row (Amelia's employee calendar tokens)
  are declared as `column_tokens`: hidden by name only, like per-user
  tokens, so the list stays bounded on a site with many staff. Declared
  today: Contact Form 7, Yoast SEO, Amelia (its settings row and its
  employees' calendar tokens), Disembark's connection token, UpdraftPlus (its remote storage rows,
  every destination but email, its UpdraftCentral and Migrator keys, the
  sites it sends backups to, its encryption phrase, settings lock password,
  extra database logins, UpdraftPlus.com account login and the single-value
  secret rows older versions kept), Jetpack's connection tokens, Solid
  Security's Network Brute Force key, OttoKit's signing secret, WP
  Statistics' settings row, add-on licences and cipher key, CleanTalk's
  self-call tokens, WP Migrate's per-user licence key, Bookly (its own
  list of sensitive options, read live when Bookly is loaded, its cloud
  keys, add-on purchase codes and its shop licence column), Gravity Forms'
  Gravity API secret and older reCAPTCHA secret, WPCode's library
  connection, Burst's share and Search Console tokens and its settings,
  WPForms' PayPal Commerce connections and integration accounts, Bricks'
  settings row, Autoptimize's critical CSS key, Fluent Forms' Stripe
  webhook secret, Ninja Forms' OAuth secret, Everest Forms' REST, AI and
  approval keys, Seriously Simple Podcasting's feed password, WP
  Statistics' daily salt, Jetpack Forms' and Protect's keys, UpdraftPlus'
  product key and migration password, and Smash Balloon's Facebook tokens
  and extension licence keys.
  `tests/secrets-tier-conformance.test.php` seeds a key into every declared
  store and reads it back through the browser and a minn-admin/v1 response,
  and fails on any settings row an integration touches that holds a key
  nothing declares, on any row a vendor's own list of sensitive settings
  names (Bookly's, and the rows Burst keeps out of its Site Health
  export), and on any option a declared plugin's source reads or writes
  under a credential-sounding name that is neither declared nor listed
  with a reason. UpdraftPlus' running-job rows
  (`updraft_jobdata_*`, in options or the network's sitemeta) copy every
  storage destination's settings, typed passwords included, and are
  redacted whole by name, since a copy is recognised only when its value
  looks like a key. Ninja Forms' settings are not: its own screen prints its
  reCAPTCHA secret to the same administrator.
- The database browser is read-only and redacts credentials three ways: by
  column name (a column named like a password, secret or token, in any
  table, which also cannot be sorted or filtered), by known vendor row
  (options and user meta that hold keys, tokens or license answers, and
  copies of those tables: a table counts as a copy of user meta, network
  options or post meta when it has `user_id`, `site_id` or `post_id` beside
  `meta_key` and `meta_value`, and of options when it has `option_name` and
  `option_value`, whatever it is called and whatever other columns it kept,
  or when its name contains the table's name, such as `wp_usermeta_backup`;
  copies of Wordfence's and Search & Filter's key stores, of Wordfence's
  two-factor secrets and of OttoKit's request log keep the live table's
  redaction, and a plugin's own table that happens to match only has those
  credential rows redacted), and by value (a
  cell holding a copy of a redacted credential, raw or base64-encoded,
  under any name). Value searches leave those rows out, long text, binary
  and JSON columns are not sort keys, and a value search counts at most
  1,000 rows. On a site holding too many credentials to check (more than
  about 200), value searches are refused and every cell of 16 bytes or more
  is withheld rather than printed unchecked. A table whose plugin keeps the
  viewer out of its own screen is left out for them, as Minn's own view of
  that plugin is: each log and store read through the kernel (its view
  gate and row scope), and WP Activity Log's, Simple History's, Stream's,
  Activity Log's, PW Gift Cards' and WP Mail Logging's tables, copies
  included, also while the plugin is inactive, and Gravity Forms' entries
  and payment add-on records, Burst's, Koko's, WP Statistics',
  Independent Analytics', Matomo's and AnalyticsWP's statistics, Rank
  Math's 404 and analytics tables, Redirection's logs and 404s (each at
  its own capability) and Solid Security's tables, which follow their
  plugins' own rules. A table is shown only to someone the resource shows
  every column of it, so a plugin's store whose rows mask a column for
  some roles (a gift card code, a mail body, booking meta) is left out for
  them, with its copies and other tables, and a health check names no
  table the viewer may not open. A table holding a list its
  plugin keeps to the viewer's own rows (Amelia providers, LatePoint agents,
  JetBooking vendors) is shown only to someone that list shows everything,
  and so are the tables the list reads. A plugin's other tables holding the
  same data (entry fields, payments, booking and log meta) follow the rule
  of the list they belong to. Copies count by name, and Stream's also by
  their columns. The activity-log tables that are shown are shown
  as their own screens show them. WooCommerce's own tables (orders,
  addresses, sessions, and its logs when it keeps them in the database), and
  copies of them (a name containing `woocommerce`, or `wc` with no letter
  directly before or after it, such as `wp_bak_wc_orders`), are left out for
  anyone without `manage_woocommerce`, as WooCommerce's log
  screen is; store data a site keeps in core's tables (orders in the posts
  table when High-Performance Order Storage is off, customer addresses in
  user meta) stays readable to whoever may use the browser, and so do
  wpDiscuz's own `wc_` tables.
- A field panel serves and accepts only what the plugin's own screen shows
  that user (location rules, box visibility, field permissions, a
  relational field's own post types and taxonomy). A value the plugin
  refuses is reported on the post's own answer with its status kept,
  never by ending the request. A panel the plugin would refuse altogether
  (the SEO plugin's own edit rule, or its box switched off for the type of
  post being made) is not offered, and a field its own edit check refuses
  (WP Job Manager's Featured and Expiry) is left out. A refused value
  never overwrites the stored one (a typed address the URL check refuses
  keeps the stored address; only an empty box clears) and is named in
  `minn_field_errors`, except where a panel still keeps the stored value
  without naming it: a refused value inside an ACF repeater or flexible
  row, and a relation id ACF's panel will not accept. Panels declared
  through the fields tier (`includes/kernel/class-minn-admin-kernel-panels.php`:
  SEO, Meta Box, Pods, The Events Calendar, PowerPress, Seriously Simple
  Podcasting, WP Job Manager) keep these rules by construction, and
  `tests/fields-tier-conformance.test.php` holds every declared panel to
  them; a value sent back as the panel served it is left as stored. A settings
  save carrying a value the plugin refuses (Perfmatters' raw-code fields
  without `unfiltered_html`, an ACF options page) is refused whole before
  anything is written. ACF values pass ACF's own field validation
  (`acf_validate_value()`) where ACF's screens run it: an options page, a
  published post, an attachment. A repeater or flexible row is judged by
  its count and layouts there, its sub values by Minn's own parsing only,
  and the whole-form `acf/validate_save_post` hook does not run. A preview made from a real entry fills the
  submitter's account fields only as far as the vendor's own entry screen
  shows them, and their profile only for someone who may list users.
- Mail logs show a password reset link's key only to someone who may
  read mail whole (who can edit every administrator). For anyone else every
  field of a logged email, the list's subjects included, goes through one
  mask (`minn_admin_mail_masked()`, `includes/adapters/mail-kit.php`): it
  decodes a run of text the way a browser and a mail client would (JSON
  escapes, entities, percent-encoding, quoted-printable) before deciding it
  is a reset link, and hides the key on that same decoded view, in its
  query, fragment or path. Searching a log's message text, or a column that
  copies it (Gravity SMTP's `extra`), is for the same readers only. A
  subject that carries a reset link can still be searched by anyone the
  log is open to.
- Stored content shown in the editor, a preview, a revision or a rich-text
  field is first read in an inert document, where event handlers, URLs
  that can run script, the inside of raw-text elements (`script`,
  `noscript`, `xmp`, `iframe`, `noembed`, `noframes`, `plaintext`) and
  attributes that can open the top layer (`popover`, `popovertarget`,
  `command`, `commandfor`, `interestfor`) are held back under a token for
  the page; a save puts the writer's bytes back. Markup handed on as text
  (paste, table edits, inserts) is read again until a reading changes
  nothing, and refused if it never settles, since parsing HTML twice can
  give two different trees, and goes in as nodes from that inert reading;
  `tests/content-sink-guard.test.js` fails on an insert that skips this.
  The editor's own wrappers (block previews, Details bodies, Custom HTML)
  are never glued to stored markup in one string: each is filled from its
  own parsed nodes. Every other piece of stored markup joined into the
  editor is checked first: a block stays editable, and a container's
  wrapper hosts a typing slot, only when a parse shows the markup is
  self-contained and the wrapper closes where it should; otherwise the
  block stays an island saved byte for byte. Comment-only freeform is
  decided by the parser. So unbalanced HTML can neither escape a wrapper,
  swallow the blocks after it, nor save Minn's chrome into the post.
  Frames in content load sandboxed without same-origin access (a writer's
  own sandbox is kept and only narrowed), and `object` and `embed` load
  nothing in the editor. The one frame given its own origin back is the
  exact player frame the server put in a preview from one of WordPress's
  built-in oEmbed providers (no discovery, no embed handler, nothing a
  plugin added, and the site's own oEmbed object must answer the URL with
  that same provider), matched by its full src, never inside a caption and
  with no name a link could target. A preview looks up only an embed
  block's own URL, at most ten new ones per request, and caches the answer
  in the post being edited when one of its saved embed blocks holds that
  exact URL, otherwise for a day, never in a stored `oembed_cache` post.
  The lookups core's own renderers start inside a preview (a cover's video
  background, autoembed in patterns, template parts and the post content a
  Query Loop or Latest Posts block shows) draw on the same ten and write no
  embed cache at all: no `oembed_cache` post and no `_oembed_` meta on any
  post they show.
  Controls of the notification panel and of modals answer only inside
  `#minn-overlays`, and every document-wide sweep of Minn's chrome classes
  skips content, so content wearing their markup is inert
  (`tests/overlay-scope-guard.test.js`). Links and forms in content that
  name a target, or a `<base target>` that would give them one, never
  navigate any window or frame from inside Minn.
- Where a plugin keeps a switch for writing code or settings by
  automation (FluentSnippets' REST authoring, WPCode's AI & Automation
  Access), Minn follows it: while it is off, only a signed-in browser
  session (`Minn_Admin_REST::browser_session()`: no Application Password,
  and a valid `wp_rest` nonce) may change what the switch covers (for
  FluentSnippets adding, editing and switching a snippet on; switching off
  and deleting stay open, as in its own API). Elementor MCP's and Novamira's settings ask the same of every
  write. A route that checks a `wp_rest` nonce also asks for a browser
  session, which a static check holds.
- On a network, Minn's network routes read network capabilities on the
  main site, as core's Network Admin does, so a network capability granted
  through one subsite's role counts for nothing. On an install with several
  networks (WP Multi Network), install-wide tools (the database browser,
  the logs, the wp-config switches, backup archives and migrations and
  their connection keys) belong to the main network's super admins.
  Deleting a site, network plugin and theme switches (the site's own plugin
  switch included, when it would act network-wide), and network
  administrator changes need the network's own super admin, and are
  refused before anything runs.
- Hiding a plugin's screens because a menu tool (White Label CMS) hid its
  wp-admin menu is presentation only; the plugin's routes keep their own
  permission checks. It follows what Minn last saw in wp-admin for that
  user, so it starts with the first capture after the app opens, never
  reaches a user whose dashboard redirects or fails before the capture
  runs, and lapses a week after the last capture that came back. System ›
  Integrations leaves out the surfaces it hides.
- A browser test suite (443 suites at the time of writing, beside 62 PHP
  suites) includes an enforced zero-external-requests invariant for the
  app chrome.
