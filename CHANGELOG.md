# Changelog

All notable changes to the OPBX project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

**Upgrade notes for voicemail**

- Upgrade with `./opbx.sh upgrade`, or run `docker compose exec app php artisan migrate` right after `git pull`. The migrations must run before the new code serves webhooks: until then call records fail and are lost. Confirm that they ran (`docker compose exec app php artisan migrate:status` shows none pending), because the container start only prints a message when they fail.
- **Check your extensions before upgrading.** Extensions whose voicemail setting is already on start taking messages, and their users get the audio by email. The extension form used to turn the setting off on save.
- To use `VOICEMAIL_RETENTION_DAYS`, add it to `.env` and copy the line from `docker-compose.yml.example` into your `docker-compose.yml`.
- The recording webhook logs fewer fields. Part of this is in the nginx configuration, so recreate the nginx container after the upgrade: `docker compose up -d --force-recreate --no-deps nginx`. A reload is not enough.

### Added - Extension voicemail

- A **PBX User** extension with voicemail on takes a message when it is busy, does not answer or is not registered. Ring group members, queue agents and the origin of a click-to-call never go to voicemail. See **Voicemail** in the user guide.
- New **Voicemail** page (`/ui/voicemail`) to play, mark and delete messages. Only the extension's user can open them; Owners and PBX Admins can when the extension has no user.
- New messages are emailed with the recording (Mailgun, Mailjet, Brevo). MailerLite sends no voicemail email. Open and click tracking is off for voicemail emails sent through Mailgun and Mailjet. Brevo adds open and click tracking to voicemail emails. OPBX cannot turn this off. In Brevo, switch on Anonymous email tracking for transactional email. Brevo offers full removal only to Enterprise customers, on request. If you need no tracking, use Mailgun or Mailjet.
- New API: `GET /v1/voicemail-messages`, `GET`, `PATCH` and `DELETE /v1/voicemail-messages/{id}`, `GET /v1/voicemail-messages/{id}/audio`. API keys are refused.
- Call records have a new field, `went_to_voicemail`, and Call Logs shows a **Voicemail** badge. It means the call was sent to voicemail, also when the caller gave up while the phone rang. A call that reached the greeting shows as answered, with billed time. When the caller gave up while the phone rang, the call shows as cancelled with no billed time, and still carries the Voicemail badge.
- Messages are kept until deleted; `VOICEMAIL_RETENTION_DAYS` (off by default, 1 to 99999) deletes older ones.

### Security - default passwords

- The seeded `admin@example.com` owner (manual setup only) gets a random password instead of `password`. Set yours with `docker compose exec app php artisan user:reset-password admin@example.com`. **Existing systems keep the old password: change it if you never did.**
- `docker-compose.yml.example` has no fallback passwords any more. Compose refuses to start while `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `MINIO_ACCESS_KEY` or `MINIO_SECRET_KEY` is unset. If you ran without `DB_ROOT_PASSWORD`, your MySQL root password is `rootsecret`: change it in MySQL, then set the new value in `.env`, before you update `docker-compose.yml`.
- The app container warns at start when `DB_ROOT_PASSWORD` is unset or a well-known default. The earlier check never saw the value.

### Documentation - 2026-12-27

- The user guide and API reference describe what happens when a blind transfer is not answered, and outside numbers written without "+". The home page, README and MCP tool text cover voicemail.

### Changed - Extension voicemail

- Changing an extension's type away from PBX User now clears the assigned user and the voicemail setting. After changing back, choose the user again.
- A PBX User cannot change the voicemail setting through the API.
- An unanswered blind transfer to an extension with voicemail on goes to voicemail instead of coming back.
- Stored and logged call data no longer contains `raw-recordings`, `recordings` or `app-call-data` from the session profile. Records stored earlier are not changed.
- Database errors in logs no longer show values.

**Upgrade notes for the 2026-12-25 changes**

- Run `docker compose exec app php artisan migrate` (it adds the new menu destination values).
- Run `docker compose exec app php artisan schedule:clear-cache` once after installing. Old 24-hour job locks are not shortened.
- A call now hangs up at its fourth menu failover.
- A menu failover no longer forwards a call through an inactive forward extension.
- The "custom logic" extension type is gone. The migration keeps any such extension as an inactive user extension; the application log records how many. Before using a converted extension again, switch it to another type and back to PBX User: that creates its phone password and Cloudonix subscriber.

### Removed - 2026-12-25 (Custom logic extension type)

The `custom_logic` extension type was never built: calls to it were not routed. The API now refuses it with 422, and ignores its `container_application_name` and `container_block_name` settings. On upgrade, existing extensions of this type become inactive user extensions. Their numbers and configuration are kept, and nothing is deleted. Rolling back the migration allows the value again but does not change the converted extensions back.

### Fixed - 2026-12-25 (Phone numbers that point to an extension)

A phone number that points to a ring group, conference room, menu or queue extension, directly or through business hours, said "... not found" and hung up. It now answers like dialing the extension. A number that points to an inactive extension is refused. An inactive menu is no longer played: dialing its extension, or calling a number that points to it, says the menu is not available.

### Fixed - 2026-12-25 (Web Phone: answered calls that did not connect)

Some calls answered in the Web Phone were cut off without connecting. The Web Phone now sends a shorter call description: it leaves out TCP and IPv6 network addresses when a UDP IPv4 address is available. Without one, nothing is left out.

### Fixed - 2026-12-25 (Menus: every destination works from a key and from the failover)

All destination types now work both from a menu key and from the failover. A key can now hang up, the failover can now use business hours, and key 0 counts as a key, not as no input. To stop endless loops, a call hangs up at its fourth failover. The failover now refuses an inactive destination, as keys already did (AI assistants and load balancers answer with their own message).

### Fixed - 2026-12-25 (Forwarding to an allowed outside number written without "+")

A forward to a number of 7 to 15 digits that does not start with 0, written without "+", is now dialed with "+" when an outbound rule allows it. This covers forward extensions, ring group members and call tracking. The stored number does not change.

### Fixed - 2026-12-25 (Whisper coaching, blacklist torment mode and conference PIN wait)

Whispering to the called side now works. Blacklist torment mode no longer fails: the caller is held in a conference with music until the configured time limit, then hung up. A conference caller who enters no PIN now waits 8 seconds, not about 30.

### Changed - 2026-12-25 (An unanswered blind transfer comes back)

When a blind transfer to a single destination is not answered, is busy or fails, the caller hears a short message and the extension that made the transfer rings for 30 seconds. If nobody answers there, the caller hears a message and the call ends. Ring groups, queues and menus behave as before.

### Fixed - 2026-12-25 (Scheduled jobs recover quickly after a crash)

A frequent scheduled job that was stopped mid-run (restart or crash) could stay blocked for 24 hours, so campaigns did not start or finish and the platform status went stale. The jobs that run every minute now recover after 5 minutes, and the 15-minute cleanup after 10.

### Fixed - 2026-12-25 (Smaller app image)

Worktree and agent scratch folders (`.claude/`, `.worktrees/`, `.software-factory-tmp/`) and nested env files are now left out of the Docker build context, so an image built from a working checkout is much smaller. `.env.example` files are still included.

### Changed - 2026-12-24 (20 PHP workers instead of 5)

The app now runs 20 PHP workers instead of 5, so a burst of webhooks no longer waits in a queue: on a 6-CPU test machine, 30 requests at once finished in about 1 second instead of 3. The app image must be rebuilt to get this; `./opbx.sh upgrade` rebuilds it.

### Added - 2026-12-24 (Public pages for AI tools and search engines)

The home and install pages now carry their own title, description, canonical address, structured data and a link to their Markdown version in the HTML, so tools that run no JavaScript can find them. Without JavaScript, both pages also show a short summary with links. The Markdown copies now also cover the animations, section headings and links, and a test compares them with the rendered pages.

### Changed - 2026-12-24 (Home page: "What is OPBX?" for decision makers)

The "What is OPBX?" section now leads with business results: three animated cards on capacity, running costs and control, and a short business case to share with the people who approve the purchase.

### Changed - 2026-12-24 (Home page: Built for Developers)

The "Built for Developers" section is now "Architected by Developers, Built by AI": three animated cards on building features with AI, and a panel on what open source means for OPBX.

### Changed - 2026-12-24 (New logo and brand design)

OPBX has a new logo: the "voice ring" mark with the OPBX wordmark, used in the app sidebar, the login and register pages, the browser and home-screen icons and the public pages. The ring and the letters are the same height and sit close together. The public pages also follow the new brand book: Sora headlines, Inter text, IBM Plex Mono labels, a charcoal background and a slightly deeper blue on buttons.

### Added - 2026-12-24 (Home page: enlarge a gallery screenshot)

Each screenshot in the feature gallery has a magnifier button that opens it in a large lightbox and pauses the slideshow.

### Changed - 2026-12-24 (Home page: Auto Dialer section)

A new animated "Auto Dialer" section replaces "AI agents that know when to hand off".

### Changed - 2026-12-24 (Home page: Built Different)

The "Built Different" section now explains what each strength means for the customer, with the same animated cards as "How It Works".

### Changed - 2026-12-24 (Home page: How It Works)

The "How It Works" section now sells the three steps from sign-up to answered calls, each with an animated scene that plays in turn.

### Changed - 2026-12-24 (Home page: feature gallery)

The "Everything You Need" section is now a gallery: pick a feature from the list to see its screenshot, status and description. The feature descriptions now lead with the business benefit, and Ring Groups no longer claims a weighted strategy that does not exist. Screenshots fade smoothly from one to the next. The gallery plays as a slideshow with previous, pause and next buttons; picking a feature pauses it.

### Changed - 2026-12-24 (Home page: AI-first "What is OPBX?")

The "What is OPBX?" section now presents OPBX as an AI-first phone system for AI agents and people, and shows an animation of voice agent platforms docking into OPBX. It replaces the separate "AI Voice Agents" section. The number of available platforms is now 70+, and the MCP server is marked production ready.

### Changed - 2026-12-24 (Home page: new hero animation)

The home page hero now shows one call travelling through OPBX, from the SIP trunk to an AI agent to a person, in place of the logo network. It also appears on phones and tablets, pauses when off screen, and is a still picture for visitors who prefer reduced motion.

### Removed - 2026-12-17 (Call originations: no limit on calls in progress)

`POST /api/v1/call-originations` no longer limits the number of calls in progress or the number of new calls per minute. The settings `CALL_ORIGINATION_MAX_CONCURRENT` and `CALL_ORIGINATION_MAX_PER_MINUTE` and the error codes `concurrent_call_limit` and `rate_limit` are removed; delete the two settings from your environment file. The call length caps, the `Idempotency-Key` handling and the organization's API request limit (which can still answer `429`) are unchanged.

### Changed - 2026-12-16 (Call originations: one answer for an extension that cannot be used)

`POST /api/v1/call-originations` now answers `422 unknown_extension` ("The origin or the destination is not a usable extension.") with `details` null whenever an extension cannot be used: the number is unknown, the extension is inactive, an origin extension is of a type that cannot place calls, or a Forward or Custom Logic destination is named by an API key without `call-originations-external`. The answer does not say which of the two numbers failed. It is decided after every other refusal (a reused idempotency key, missing voice settings, the limits), and an idempotent replay is answered before it. The error codes `extension_inactive` and `extension_type_cannot_originate` are removed. An external origin without that permission still answers `403 external_origin_not_permitted`.

### Changed - 2026-12-15 (Forwards to outside numbers need an outbound whitelist rule)

Call forwarding to an outside phone number now follows the Outbound Whitelist, the same as calls your users dial. This covers Forward extensions, a user extension's "forward to" number, Forward extensions in ring groups, and call-tracking campaigns that forward. When no active whitelist rule matches the number, the forward is skipped:

- a user extension rings its own phones instead;
- a ring group moves on to its next member or its fallback;
- a Forward extension or a forwarding campaign plays the "unavailable" message.

Forwards to `sip:` addresses are no longer dialed; change them to a phone number (with a whitelist rule) or an extension before upgrading.

Saving a forward with no matching rule shows a warning. **Before you upgrade:** check every forward to an outside number and add a matching rule on the Outbound Whitelist page. Without a rule, those calls stop being forwarded.

### Changed - 2026-12-12 (Auto-dialer dials only whitelisted numbers)

- **Behavior change (toll-fraud control).** Campaigns now dial only numbers that an active outbound whitelist rule allows, using the rule's trunk (or Cloudonix default routing when the rule has no trunk). The check runs at dial time for each number, so a rule you deactivate or delete stops the remaining numbers of a running campaign. **Add outbound whitelist rules for the countries or prefixes your campaigns call before upgrading.** A refused number is shown in the campaign's destination list as **Invalid** with the reason `not_whitelisted`, is never retried, and no call is placed.

### Changed - 2026-12-12 (Outbound whitelist: country rules match the number's own country)

- **Behavior change (toll-fraud control).** A whitelist rule for a country (for example `US`) now matches only numbers of that country. A rule for the US no longer allows other +1 countries (Canada, the Caribbean), and a rule for `RU` no longer allows `KZ`. Add a rule for each country you call (for example `CA`), or a `+1` / `7` calling-code rule to keep matching the whole calling code. This applies to dialed calls as well as API calls. Rules for countries that share a calling code (for example `CA`, `JM`, `KZ`) now take effect on their own numbers, where before they never matched.

### Added - 2026-12-09 (Web Phone attended transfer)

- **Attended** during a Web Phone call: the user calls the transfer target while the first party waits on hold in the browser (as for a conference), talks to them, then **Transfer** connects the two and ends both of the user's calls. OPBX forks the consult call off the Web Phone to a signed callback where the target waits (`Pause` + `Redirect`, up to 15 s), then moves the first party the way a blind transfer would (switch, fork or conference) to a second callback; both meet in a two-party Cloudonix room (`endConferenceOnExit`), recorded from the start under the organization's call recording mode. The first outcome wins (Redis `SET NX`): joined, failed or abandoned. If the target stops waiting before the first party arrives, the first party is sent to the target as a blind transfer. If the target cannot be moved, nothing changes; if the first party cannot be moved, the target is told and hung up and the first party stays with the user. `POST /v1/webphone/transfer/attended` and `POST /v1/embed/transfer/attended` (`allow_transfer`); callbacks `/callbacks/voice/attended-transfer-consult` and `/callbacks/voice/attended-transfer-caller`. A transferred queue call is finalized as for a blind transfer.

### Changed - 2026-12-09 (Web Phone call controls)

- **Add call** is now **Conference**, in the top row next to **Hold**, and is only a conference (Merge). **Attended** sits to the right of the hang-up button, **Transfer** (blind) to its left. **Conference** and **Attended** are off while the call is on hold.

### Fixed - 2026-12-09 (Web Phone transfer)

- Blind transfer of a call the Web Phone placed: the fork sent the dialled party to `<Hangup/>` and the Web Phone's own leg to the destination, so the other party was dropped. Cloudonix runs `caller` on the leg where the voice application runs, which for a call the Web Phone placed is the Web Phone's leg (as for click-to-call); the fork now sends `caller` to `<Hangup/>` and `callee` to the destination in both cases.

### Added - 2026-12-07 (Web Phone conference)

- **Add call** during a Web Phone call: the user calls someone else while the first party waits, talks to them, then **Merge** joins the two calls into a three-way conference. The first party is held in the browser (two soft beeps every 6 s), with no SIP re-INVITE. The added party is an ordinary call from the extension (extension routing, outbound whitelist, caller ID, call log and recording as usual). Once merged, the browser sends each call the user's microphone and the other party's voice (Web Audio, `RTCRtpSender.replaceTrack`, no renegotiation), so the first call's recording includes the added party. Either party can be hung up from the list; the red button hangs up everyone; if the first party hangs up, the call goes on with the added one. Mute goes through the mix, so the other two keep hearing each other; the keypad sends tones to the added call. Hold and Transfer are disabled during a conference; not offered on coaching calls.

### Fixed - 2026-12-03 (Web Phone transfer)

- Transfer from the Web Phone works on click-to-call calls (`POST /calls/{domain}/application` to the extension, which then dials the other party). The transfer used to switch the session, moving the Web Phone's own leg: the other party was dropped and the destination never rang. Such a session is now forked: the Web Phone hangs up and the other party goes to the destination (PR #190). It is forked only when a party was dialled after the Web Phone; an application leg with no one after it (e.g. a queue agent leg whose conference link is gone) is switched as before.

### Changed - 2026-11-26 (Web Phone)

- New **OPTIONS ping** setting (Off / 30 s / 60 s, default 60 s): the Web Phone sends Cloudonix a SIP OPTIONS request on that interval. Any reply means the connection works; no reply at all (timeout or transport error) rebuilds the connection and registers again, except during a call or while one rings. It is not a REGISTER, so it does not count toward Cloudonix's 6 a minute. Stored as `webphone-options-ping` in the subscriber profile; `options_ping` (0, 30 or 60) is required by `PUT /v1/webphone/settings` and returned in `settings` by `GET /v1/webphone/config` and the embed config. The REGISTER keep-alive is unchanged.
- The Web Phone re-registers after every call, answered or not, but only when its last successful REGISTER was more than 60 seconds ago; the Re-register button follows the same rule, silently. Cloudonix blocks a client that sends more than 6 REGISTERs a minute, which a run of short or unanswered calls could reach. Every successful REGISTER counts, including the keep-alive's and JsSIP's own silent refreshes.

### Fixed - 2026-11-24 (Public homepage)

- The homepage serves `/llms.txt` (a Markdown summary for AI agents) and `/robots.txt`; both returned the app's HTML before. Lighthouse Agentic Browsing on mobile goes from 22 to 100.
- The announcement bar keeps a fixed one-line height, holding its space while loading and truncating long text, so the page no longer jumps when it loads or rotates (CLS 0.19 to 0.04).
- Markdown for AI agents: `/index.html.md`, `/install.md` and `/terms.md` copy the homepage, install guide and Terms of Use, and `/llms-full.txt` combines them with `llms.txt` at build time. A test fails when a page's content is missing from its `.md` copy. An unknown `.txt` or `.md` path now returns 404 instead of the app's HTML.
- Production: the OPBX logo (and any other image the frontend build emits under `/assets/`) returned 404. nginx served every `.png`/`.jpg` from Laravel's `public/` folder unless the path was excluded, and `/assets/` was not; those requests now go to the frontend container.
- Accessibility: a `<main>` landmark, a name for the footer's GitHub icon link, footer headings in order, and lighter grey body text that meets 4.5:1 contrast. The dead `/vite.svg` favicon link is gone.

### Fixed - 2026-11-22 (Status page)

- The public `/status` page shows the "OPBX Cloud is a demonstration service" disclaimer only on the hosted OPBX Cloud demo. New `OPBX_CLOUD` (default `false`); set `OPBX_CLOUD=true` on OPBX Cloud. `GET /v1/config/application` returns `opbx_cloud`.

### Fixed - 2026-11-22 (Call Logs)

- The Disposition filter has a **Connected** option, the value Cloudonix stores for an answered call; before, the filter could not find answered calls. CONNECTED dispositions show a green badge.

### Fixed - 2026-11-22 (AI Real Time Monitor)

- Auto-dialer calls answered by a person now count on the AI monitor when the campaign uses voicemail detection. The AMD worker reports `unknown` (no voicemail found) rather than `human`, and only `voicemail` excludes a call.

### Documentation - 2026-11-22

- Full review of the user guide, the OpenAPI spec, the READMEs and AGENTS.md against the code: installer and `./opbx.sh`, SafeLine WAF, AI Real Time Monitor, Web Phone settings and transfer, campaign destinations (ring groups, call queues, wait for available agents), `ai_call_attempts`, and many smaller corrections.
- OpenAPI: transfer, directory and session operations for the Web Phone and the embed, the transfer and campaign-route voice callbacks; the spec passes Redocly lint again.
- Every Mermaid diagram in scope renders; new and retaken screenshots for the AI monitor, login page, queue statistics and current dialogs.
- The guide page for audio files is titled **Announcements**, as in the sidebar (it was "Recordings"; the address `/opbx/modules/recordings` is unchanged). `docs/WEBHOOK-AUTHENTICATION.md` renders its diagram again; CONTRIBUTING and the PR template say pull requests target `develop`.

### Added - 2026-11-22 (Web Phone settings)

- Web Phone **Settings** tab: **Auto-Answer** (answer after 2 s of ringing, default off), **Keep-Alive** (re-register every 60 s, default on) and **Refresh on hangup** (re-register after each call, default on). **Save** stores them in the extension's Cloudonix subscriber profile (merged; other profile keys kept) and they apply at once. On start the Web Phone reads them from the profile and stores the defaults when missing. The Embedded Dialer applies them but has no Settings tab.
- `PUT /v1/webphone/settings`; `GET /v1/webphone/config` and the embed config return `settings`.

### Added - 2026-11-22 (AI Real Time Monitor)

- **AI Configuration → Real Time Monitor** (Owner and PBX Admin): a slide-show of health-card widgets that alternates (every 30 s by default; Refresh selector 10 s to 5 min) between the AI Assistants view (active now, calls, success rate, average duration, AI minutes, last call, calls over time) and the AI Load Balancers view (active, calls, failovers, fell back, handled rate, each member's actual vs configured share). Cards fill the screen, 1 to 4 a line by how many there are. Time frame 1 minute to 12 hours, default 60 minutes; figures refresh every 10 s.
- Every hand-off of a call to an AI assistant is now recorded (`ai_call_attempts`, kept 30 days via `RETENTION_AI_CALL_ATTEMPTS_DAYS`) from direct routing, load balancers, load-balancer failover and the auto dialer, and settled by the CDR. Auto-dialer calls count only when a person answered.
- `GET /v1/ai-monitor?minutes=`; API keys need the new `ai-monitor` grant.

### Changed - 2026-11-22

- Sidebar links are keyed by their URL, so two items may share a name (Auto Dialer and AI Configuration both have **Real Time Monitor**).

### Added - 2026-11-21 (opbx.sh)

- `./opbx.sh start|restart|upgrade --nofork`: after the ordered start, stays in the foreground showing every service's log; Ctrl-C stops OPBX, then SafeLine, like `./opbx.sh stop` (containers and data are kept).
- `--with-ngrok`: starts the ngrok tunnel (the `dev` profile) for this run only and prints where to find its public URL. Refused when `NGROK_AUTHTOKEN` is not set; `.env` is not changed.

### Added - 2026-11-15 (Web Phone)

- **Inbound calls ring and alert.** An inbound call to the Web Phone now plays the country's ringing tone until it is answered, declined or abandoned; the tab title flashes "Incoming call: <caller>"; and when the browser window is not in front, a notification ("Incoming call", with the caller) brings OPBX forward with the Web Phone open when clicked. Notification permission is requested when the user opens the Web Phone. The caller shows as "Name (number)" instead of a SIP address. Not in the embed widget.

- **In-call screen redesign.** During a call, Mute, Keypad and Hold sit in one row above a centred red hang-up button at the bottom, and the volume slider is replaced by + / − buttons (10% steps) on the right edge with a bar showing the level. An answered inbound call shows the caller ID, with the caller name below it in larger type (or the caller ID alone, large, when there is no name).

- **Blind call transfer.** During a call, **Transfer** sends the other party to an extension or an outside number, with suggestions from the organization's extensions, and ends the user's side. The destination is routed as if the user's extension dialled it (extension forwarding and voicemail, the outbound whitelist and the extension's outbound caller ID apply). Works for calls placed, calls received, and ring group or call queue calls; a transferred queue call is closed as answered by the agent (`queue_calls.transferred_to`) and frees the agent. New `POST /v1/webphone/transfer` and `GET /v1/webphone/directory`; new `CloudonixCallsClient::forkCall()`.
- **Embedded dialer: Allow call transfer.** A per-user switch in the Embedded Dialer dialog (off by default) shows the Transfer button in that user's embedded dialer. New `POST /v1/embed/transfer` and `GET /v1/embed/directory`.
- **Session token on the in-call screen.** A connected call shows its Cloudonix session token at the top of the in-call view (selectable, for support), looked up by the call's SIP Call-ID with the same ownership proof as transfer. New `GET /v1/webphone/session` and `GET /v1/embed/session`.
- **Registration badge and re-register.** The Web Phone header shows a status badge (green Registered, amber Registering…, red Not registered or Disconnected) driven by the SIP stack's registration events, and a Re-register button that drops the registration and registers again (or reconnects first when the connection is gone). Disabled during a call.

### Fixed - 2026-11-15 (Web Phone)

- The Web Phone said "Registered" after every call and after declining a call, whether or not it still was, and never noticed a lost registration. The status now follows the actual registration.
- "Web Phone is active in another tab" showed in a single tab when the Web Phone remounted before its tab lock was granted (always in development under React StrictMode).
- A second inbound call while one was ringing or in progress replaced the first call's state, and answering it left the call in progress without controls. It is now answered 486 Busy Here, so routing moves on.

### Added - 2026-11-12

- **Guided installer**: `./install.sh` (needs only Docker with Compose, or Podman) replaces the manual bootstrap. It asks for production or development, the public address, tenancy, company and owner, the email provider (Mailgun, Mailjet, MailerLite, Brevo (Sendinblue) or none), optional Auth0, reCAPTCHA and UserCheck, log collection and the SafeLine WAF; generates all secrets; starts the stack; creates the platform owner; runs post-install checks; and prints a summary (saved to `opbx-install-summary.txt`, mode 600, git-ignored). `.env` carries `COMPOSE_FILE`, `COMPOSE_PROFILES` and `COMPOSE_PARALLEL_LIMIT=2`, so `docker compose up -d` stays the everyday command. Source and developer notes: `installer/README.md`.
- `./install.sh reconfigure` changes the public address and the WAF (off, monitor, block). `./install.sh reset` lists what it destroys, offers a database backup into `./backups/`, requires typing the domain (production) or `RESET` (development), and removes data and generated config. A plain `./install.sh` on an existing install offers Change settings, Start over or Exit, and resumes an interrupted install.
- Production installs require an `https://` address. TLS is terminated by your own reverse proxy, which forwards one domain to the OPBX nginx port; the installer prints a ready-to-paste snippet. `TRUSTED_PROXY_CIDR` enables real client IPs (nginx realip).
- Installer-made systems (`OPBX_INSTALLER_MANAGED=true`) have no `admin@example.com` account; the owner is created with a generated password shown once.
- The installer shows progress (elapsed time and the latest output line) while it builds images and installs PHP packages, checks the storage buckets after install, keeps the owner email in `.env` (`OPBX_OWNER_EMAIL`, pre-filled on resume) and offers to back up and replace a `docker-compose.yml` that differs from the example.

### Added - 2026-11-13

- **Front page choice**: `OPBX_FRONT_PAGE=login` makes the site root (`/`) open the sign-in page (or the dashboard when already signed in) instead of the public homepage. The installer asks and defaults to the sign-in page; `./install.sh reconfigure` switches it. Unset or `home` keeps the homepage, so existing installs do not change.
- **Allowed host names (development)**: the installer asks for the other names developers use to reach the development UI (a VPN name such as Tailscale, the machine's IP, an ngrok domain) and writes them to `VITE_ALLOWED_HOSTS`; `./install.sh reconfigure` changes them and restarts the frontend.
- The installation summary includes the Grafana login (`GRAFANA_ADMIN_USER` / `GRAFANA_ADMIN_PASSWORD`) when log collection is on. In development, the allowed host names also go into `GRAFANA_CSRF_TRUSTED_ORIGINS`, so Grafana accepts logins from them.
- Development installs with the WAF ask whether other computers (VPN, network) may open the firewall console. If so it binds `0.0.0.0` (`WAF_CONSOLE_BIND`) with an optional allowlist (`WAF_CONSOLE_ALLOW`); otherwise it stays on `127.0.0.1`. `./install.sh reconfigure` has a new "Change who can open the firewall console" option.
- In development, a page opened by a name other than `localhost` (VPN, IP) connects its live-update WebSocket to that same name on port 6001, unless `VITE_WS_HOST` names another host. Production builds keep `VITE_WS_HOST`.
- A failed installer WebSocket check now shows nginx's latest error lines instead of only "timeout". When Soketi does not answer at all, it also names Soketi's address and the commands to find a stale Docker firewall rule (seen on Docker 29 hosts after a network was recreated).

### Added - 2026-11-15

- **`./opbx.sh`** starts and stops the stack in the right order: `start [--no-waf]`, `stop`, `restart`, `status`, `logs`, `upgrade`. It starts SafeLine first and waits for its detector when the WAF is on, then the database, Redis, SeaweedFS and the app, then the rest, and waits until every service is running and healthy. `--no-waf` skips the WAF for one run without changing `.env`. `stop` uses `docker compose stop` (never `down`) for OPBX, every profile included, then SafeLine. `upgrade` also runs `composer install` inside the app image as the host user (`--no-dev` in production), so the host needs no PHP or Composer. It defaults `COMPOSE_PARALLEL_LIMIT` to 2 when `.env` has none. Tests: `scripts/tests/opbx-sh-test.sh`.

- **Install & Upgrade page** on the project website (`/install`, linked from the header and footer): requirements, the three install steps with an example installer run, `./opbx.sh` start/stop, the upgrade procedure, reconfigure/reset and troubleshooting. Commands are shown in terminal windows with a copy button.

- **Terms of Use page** on the project website (`/terms`, linked from the footer and the status page disclaimer): covers both OPBX Cloud and the open-source software (MIT), with demonstration-only use, no warranty, sole user responsibility, limitation of liability and indemnification for the OPBX Project, Cloudonix and related parties.
- The status page opens with a foldable OPBX Cloud disclaimer (closed by default).

### Changed - 2026-11-15

- Installation and upgrade docs (README, user guide, `docker/README.md`) describe `./opbx.sh`, the in-image Composer step, the automatic storage buckets and migrations, Compose 2.24.4+ and the `greenfieldtech-nirs/opbx` repository URL.
- `./scripts/upgrade.sh` runs `./opbx.sh upgrade`. With an installer-made `.env`, `COMPOSE_FILE` decides the compose files: `--prod` no longer drops the WAF and development port settings.

### Changed - 2026-11-13

- `vite.config.ts` no longer allows the OPBX team's ngrok domain by default. Add your own tunnel or VPN names to `VITE_ALLOWED_HOSTS`.

### Changed - 2026-11-12

- `opbx_bootstrap.sh` now only prints that it has been replaced and runs `./install.sh`.
- The SafeLine WAF console is served by the OPBX nginx on a port chosen during install (default 9443, `WAF_CONSOLE_PORT`; development binds it to `127.0.0.1` via `WAF_CONSOLE_BIND`); SafeLine's own `127.0.0.1:9443` mapping is removed. Behind a TLS proxy, forward that port as well. The console allowlist is set only when a proxy IP is given (it always admits `127.0.0.1`, for the installer's own check); otherwise SafeLine's login is the only protection.
- The WAF hook sends the detector nginx's `$remote_addr` instead of the last `X-Forwarded-For` hop, which a client reaching nginx directly could forge. With `TRUSTED_PROXY_CIDR` that is the real client; without it, WAF events show the proxy's IP, as rate limits do.
- `/up` is routed to Laravel's health check through nginx.

### Upgrade notes - 2026-11-12

- Run `./scripts/update-compose.sh` to pick up the new nginx command (`docker/nginx/render.sh`) and its environment (`TRUSTED_PROXY_CIDR`, `WAF_CONSOLE_ENABLED`, `WAF_CONSOLE_ALLOW`). An old generated `docker-compose.yml` together with the new `docker-compose.waf.yml` loses the WAF hook.
- Production no longer publishes Soketi's ports 6001 and 9601. Frontends must use the nginx `/app/` proxy: `VITE_WS_PORT=443`, `VITE_WS_SCHEME=https`, then rebuild the frontend.
- `opbx_bootstrap.sh` is now interactive (it forwards to `./install.sh`). Automation that ran it must switch to the manual setup steps in the README.
- `/up` now returns Laravel's health page, not the SPA.
- SafeLine's own `127.0.0.1:9443` console mapping is gone: the OPBX nginx serves the console on `WAF_CONSOLE_PORT`.
- The installer writes `.env` with mode 0640, owned by the host user and group 82 (`www-data` in the app container, which reads it). `./install.sh reconfigure` refuses installations without `OPBX_INSTALLER_MANAGED=true` and a `COMPOSE_FILE`; edit `.env` by hand there.

### Changed - 2026-10-25

- PHP image upgraded to **PHP 8.5.12** (`php:8.5.12-fpm-alpine3.24`) for `app`, both queue workers and the scheduler; CI runs on PHP 8.5. Dependabot proposed 8.5.11, which is still affected by CVE-2026-109618 / CVE-2026-109619, so the image is pinned to 8.5.12. OPcache is built into PHP 8.5 and is no longer installed as an extension (`docker/php/opcache.ini` still configures it). Rebuild with `./scripts/upgrade.sh` or `docker compose build --pull`.
- Dependency updates: Vert.x 5.2.2 (ACD and AMD workers); MCP server OpenTelemetry 0.300 / API 1.10, eslint 10.13, typescript-eslint 8.72; frontend vite 8.3.5, TanStack Query 5.104.5, @hookform/resolvers 6, @testing-library/jest-dom 7, lucide-react 1.61 (the GitHub mark, dropped from lucide 1.x, is now `components/icons/GithubIcon`).

### Security - 2026-10-25

- Removed the legacy root Laravel/Vite scaffold (root `package.json`, `package-lock.json`, `vite.config.js`, `tsconfig*.json`, `resources/js`, `resources/css`, `welcome.blade.php`). It was never built into an image or served (nginx sends `/` to the frontend), but its lockfile carried Dependabot alerts for vite (launch-editor, GHSA-r825-w8mm-5pxw, GHSA-587h-7wmj-h5pm, GHSA-698v-4r3x-3vcv) and follow-redirects (GHSA-q3jh-wrc6-jgq8, GHSA-8r9p-f939-6h3c) and was never updated by Dependabot. Laravel's `/` now redirects to `/ui`; `composer setup` / `composer dev` use the `frontend/` app.
- MCP server: hono 4.13.14 (GHSA-5r4p-p66f-jhc7), body-parser 2.4.0, fast-uri 3.1.9 / 4.2.3 and ip-address 10.7.5 (lockfile-only); `npm audit` is clean for every lockfile.

### Security - 2026-10-22

- PHP image upgraded to **PHP 8.4.27** (`php:8.4.27-fpm-alpine3.24`), fixing the critical unauthenticated RCE issues CVE-2026-109618 and CVE-2026-109619 ("PHP2Shell", exploited in the wild) plus a heap overflow in the bundled Lexbor parser. Affects `app`, both queue workers and the scheduler; rebuild with `./scripts/upgrade.sh` (it now pulls fresh base images) or `docker compose build --pull`.
- The PHP base image is pinned to an exact version and watched by Dependabot (`/docker/php`, `/frontend`; the old root entry watched no Dockerfile).

### Fixed - 2026-10-20

#### Upgrades and storage
- First start after an upgrade no longer fails the stack: the `app` health check has a 15-minute `start_period`, so nginx waits while migrations run instead of failing with "dependency app is unhealthy". Queue workers and the scheduler now start only once `app` is healthy (never against a half-migrated schema). The entrypoint prints a progress banner and the migration time.
- New `scripts/upgrade.sh [--prod]`: copies MinIO data to SeaweedFS once, starts MySQL, Redis, SeaweedFS and `app`, shows the `app` start-up log until it is healthy, then starts the rest.
- `storage:initialize` creates the `recordings` and `cdr-archive` buckets when they are missing (the previous creation path never worked, and `cdr-archive` was only checked) and waits for SeaweedFS (`STORAGE_WAIT_TIMEOUT`, default 120 s).
- `scripts/migrate-minio-to-seaweedfs.sh` no longer reports a mismatch for objects that exist only in SeaweedFS (recordings made after the switch), and lists the objects when there is a real mismatch.

### Security - 2026-10-20

- `.dockerignore` now excludes `volumes/` and `backups/`: PHP images built before this included the MySQL data directory, binlogs and database dumps. Rebuild the images and remove old ones (including copies in any registry).

### Security - 2026-05-04

#### Dependency Vulnerability Remediation
- Resolved **21 security vulnerabilities** (8 high, 13 moderate) identified by GitHub Dependabot
- **npm (root)**: Fixed axios, minimatch, picomatch, rollup, brace-expansion, follow-redirects, postcss via `npm audit fix`
- **npm (frontend)**: Fixed axios, follow-redirects, postcss, rollup via `npm audit fix`
- **composer (production)**: Updated aws-sdk-php (3.369.8 → 3.379.11), league/commonmark (2.8.0 → 2.9.0), paragonie/sodium_compat, symfony/process via `composer update`
- **composer (dev)**: Updated phpunit, psy/psysh to patched versions
- All audits now report **0 vulnerabilities**: `npm audit` (root + frontend), `composer audit --no-dev`, `composer audit`

### Added - 2026-04-09

#### Auto Dialer Real-Time Monitor
- Command-center page for monitoring all active/paused campaigns in real time
- Bird's-eye view with card-row layout showing per-campaign metrics (Destinations, Active Calls, Completed, Failed, Pending, Progress, Rate Limit)
- Campaign drill-down with 6 KPI cards, active calls table, disposition pie chart (SVG), and campaign progress with ETA
- Pause/Resume actions directly from monitor (no confirmation dialog, colored buttons)
- User-selectable refresh interval (Manual, 1s, 5s, 10s default, 20s-60s) persisted in localStorage
- "Refresh Now" button always visible in both views
- Worker health status proxied from Go worker (healthy/degraded/offline)
- Paused campaigns auto-cleanup: stale sessions marked failed/cancelled, CAC counter reset to 0
- Active sessions computed from distribution lists (not stale model column)

#### CPS (Calls Per Second) Parameter
- New campaign parameter `calls_per_second` (1-5, default 1) controlling call initiation rate
- CAC validation changed from fixed values [2,3,4,6,10,15,20] to free range 1-50
- Go worker rate limiter: MinInterval = 1000/CPS milliseconds between calls
- Batch size per poll cycle = min(CPS x poll_interval_seconds, CAC)
- Frontend: CAC is text input (1-50), CPS is select box (1-5), 3-column layout on Advanced tab

#### Comprehensive Documentation
- OPBX User Guide: 30 Docusaurus-compatible MDX files covering all features
  - Installation, Getting Started, Cloudonix Integration, Core Concepts
  - OPBX Modules: Users, Extensions, Ring Groups, IVR, Business Hours, Phone Numbers, Recordings, Conference Rooms, Reporting, Inbound Blacklist, Outbound Whitelist
  - PBX Applications: AI Assistants, AI Load Balancers, Auto Dialer (8 sub-pages)
  - Administration: Organization Settings, Platform Management, Profile
- OpenAPI 3.1.0 specification updated with 30 new Auto Dialer and Distribution List endpoints
- CPS parameter specification document
- Real-Time Monitor specification document

### Fixed - 2026-04-09

#### Auto Dialer CAC Counter Management
- CAC counter now properly decremented when calls complete (was never decremented due to missing Redis Pub/Sub subscriber in Go worker)
- Laravel webhook controllers decrement `dialer:cac:{id}:active` directly using prefix-free `dialer` Redis connection
- Fixed Redis key prefix mismatch: Laravel's default connection adds `opbx-...-database-` prefix, Go worker uses raw keys
- Added `dialer` Redis connection in `config/database.php` with no prefix for shared keys

#### Auto Dialer CDR Processing
- Fixed session token read path: Cloudonix CDR nests token at `session.token`, not `session_token`
- Fixed OrganizationScope: `processAutoDialerCDR` now wrapped in `OrganizationScope::bypass()` (webhooks have no authenticated user)
- Session row now updated on CDR (status, disposition, duration, billsec, completed_at) - was previously only updating the destination
- Call status webhook (`callStatus`) now updates AutoDialerCallSession status (initiated→ringing→answered)

#### Auto Dialer CXML Generation
- Fixed WebSocket URL placeholder substitution: {session}, {from}, {to} are now resolved by OPBX (not Cloudonix runtime placeholders)
- Fixed double XML encoding in `CxmlBuilder::connectStream` (removed redundant `htmlspecialchars`)
- Fixed AMD mode mapping: `AmdMode::ENABLED` now correctly maps to Cloudonix API value `Enable` (was sending `Enabled`)

#### Auto Dialer Worker
- Fixed duplicate calls: added `sync.Map` concurrency guard preventing parallel goroutines for the same campaign
- Added `ReconcileActiveCalls` to Redis client for self-healing stale CAC counters
- Pausing a campaign now marks all in-flight sessions as failed/cancelled and resets CAC counter

#### Campaign Manager UI
- Status toggle now uses `resume()` for paused→active (was incorrectly calling `start()` which requires a distribution list)
- Edit button disabled when campaign is active (must pause first to edit)
- Campaign Detail: Edit button added to header, 5 stat cards (was 4 + large progress bar), 10s auto-refresh
- Distribution Lists page layout aligned with Campaign Manager style
- "Back to Campaigns" invalidates query cache for fresh data on return
- Timezone selector uses full 65+ timezone list grouped by region
- Weekly calendar `expandHeight` prop for fully visible schedule without scrolling

### Changed - 2026-04-09
- `AutoDialerCampaign::VALID_CAC_VALUES` constant replaced with `MIN_CAC`, `MAX_CAC`, `MIN_CPS`, `MAX_CPS`
- `getApiIntervalSeconds()` renamed to `getApiIntervalMilliseconds()` (CPS-based, not CAC-based)
- Monitor summary and detail endpoints compute `total_destinations` from distribution lists (not model column)
- Active sessions query moved outside 10-second cache block for real-time freshness

### Added - 2026-01-13

#### AI Assistant Fallback & UI Enhancements
- Implemented AI Assistant as a fallback option for Ring Groups
- Added script organization (tests/Scripts/)
- Enhanced fallback display to show full action types and destination names
- Added colored badges and icons for fallback destinations in Ring Groups UI

### Fixed - 2026-01-13
- Fixed duplicate "Destination" selector in Ring Groups UI
- Fixed pagination issues in Ring Group fallback selectors
- Fixed Edit Dialog population for Ring Group fallback fields
- Fixed class not found error (IvrMenu import) issues

### Added - 2026-01-12

#### Ring Group Fallback Logic & Logging
- Implemented standard routing logic for Ring Group fallback actions
- Added comprehensive logging for fallback debugging
- Added `routeRingGroupCallback` method for sequential routing

#### DID & Business Hours Routing
- Added AI Assistant and IVR Menu routing types to DID numbers
- Implemented Business Hours routing (Conference Room support)

### Fixed - 2026-01-12
- Fixed undefined methods in RingGroupRoutingStrategy and VoiceRoutingController
- Fixed AI Assistant routing validation (field name mismatch)
- Fixed migration dependency order for IVR menus

### Added - 2026-01-11

#### Voice Routing Overhaul
- Implemented inbound call direction logic based on From/To DID checking
- Refactored VoiceRoutingManager to handle calls by direction
- Completed Business Hours CRUD implementation with structured actions

#### Maintenance Tools
- Added script to create missing Ring Groups and IVR menus
- Added command to remove session IDs from `session_updates` table

### Fixed - 2026-01-11
- Fixed `OrganizationScope` issues in DidNumber attributes
- Fixed `ivr_menus` table missing issues
- Fixed critical code quality issues
- Fixed session_updates direction enum validation

### Added - 2026-01-10
- Added CXML generation verification test
- Implemented OutboundWhitelist feature for outbound call routing

### Fixed - 2026-01-10
- Fixed Extension destination resolution
- Fixed fallback ring group routing for misconfigured extensions
- Fixed missing DID routing logic

### Fixed - 2026-01-09
- Fixed ProfileController syntax errors
- Fixed TypeScript compilation errors
- Removed Routing Sentry feature

### Added - 2026-01-08

#### IVR Enhancements
- Added maxTimeout and timeout settings to IVR menus
- Added detailed logging for IVR menu routing
- Implemented Cloudonix package-based voice restrictions

### Fixed - 2026-01-08
- Fixed tenant isolation failures
- Fixed IVR destination lookup organization scoping
- Fixed internal extension dialing to use Number element
- Fixed authentication tests

### Added - 2026-01-07
- Integrated MinIO object storage for recordings

### Fixed - 2026-01-07
- Fixed IVR audio file serving for external access
- Fixed recordings playback and download functionality

### Added - 2026-01-06
- Added comprehensive source code documentation
- Implemented IVR menu functionality

### Fixed - 2026-01-06
- Fixed extension user name handling in dropdowns
- Fixed form data reset in IVR menu dialog

### Added - 2025-12-28

#### Phase 1 Step 8: Redis Caching Layer (Complete)

**Voice Routing Cache System**

Implemented comprehensive Redis-based caching system for voice routing operations to improve performance and reduce database load during call routing decisions.

- **VoiceRoutingCacheService** (`app/Services/VoiceRouting/VoiceRoutingCacheService.php`)
  - Core cache service implementing cache-aside pattern with Redis
  - Extension lookup caching with 30-minute TTL (1800s)
  - Business hours schedule caching with 15-minute TTL (900s)
  - Automatic fallback to database if Redis unavailable
  - Structured cache key format: `routing:<type>:<org_id>[:<identifier>]`
  - Manual invalidation methods for maintenance operations

- **Automatic Cache Invalidation via Model Observers**
  - `ExtensionCacheObserver` - invalidates cache when extensions are updated/deleted
  - `BusinessHoursScheduleCacheObserver` - invalidates cache when schedules are updated/deleted
  - `BusinessHoursScheduleDayCacheObserver` - invalidates parent schedule cache on day changes
  - `BusinessHoursTimeRangeCacheObserver` - invalidates parent schedule cache on time range changes
  - `BusinessHoursExceptionCacheObserver` - invalidates parent schedule cache on exception changes
  - All observers registered in `AppServiceProvider::boot()`

- **Multi-Tenant Cache Isolation**
  - Organization ID embedded in all cache keys
  - Prevents cache collisions between tenants
  - Cache invalidation scoped to organization

- **Performance Improvements**
  - Cache hits result in 0 database queries (100% cache efficiency)
  - Extension lookups: 50-90% faster with cache
  - Business hours lookups: Significant improvement due to complex nested relationships
  - Tested with 10+ organizations showing linear scaling

- **Comprehensive Test Coverage (47 tests, 161+ assertions)**
  - Unit Tests:
    - `VoiceRoutingCacheServiceTest.php` - 15 tests for cache hit/miss, TTL, isolation
    - `ExtensionCacheObserverTest.php` - 10 tests for observer behavior
    - `BusinessHoursScheduleCacheObserverTest.php` - 12 tests for schedule invalidation
  - Integration Tests:
    - `VoiceRoutingCacheIntegrationTest.php` - 10 tests for end-to-end workflows
    - Performance benchmarking included
    - Multi-organization scaling tests

- **Documentation**
  - Complete cache system documentation in `docs/VOICE_ROUTING_CACHE.md`
  - Cache key structure and naming conventions
  - TTL rationale and configuration
  - Monitoring and debugging guidelines
  - Troubleshooting guide
  - Usage examples and code snippets

#### Phase 1 Voice Routing Implementation (Complete)

**Core Routing Application - Steps 1-5 Complete**

- **Voice Routing Controller** (`app/Http/Controllers/Voice/VoiceRoutingController.php`)
  - Implemented complete call classification system (Internal, External, Invalid)
  - Added extension-to-extension routing with Dial CXML generation
  - Implemented user validation for extensions (assigned, active status)
  - Added tenant isolation validation for FROM and TO extensions
  - Implemented E.164 outbound calling with extension-type based permissions
  - Added comprehensive structured logging for all routing decisions
  - Security checks to prevent external callers from E.164 dialing
  - Defense-in-depth validation with CRITICAL security event logging

- **Extension Type Access Control**
  - Added `canMakeOutboundCalls()` method to ExtensionType enum
  - Only PBX User extensions can make outbound calls (enabled by default)
  - All other extension types (AI Assistant, IVR, Conference, Ring Group, etc.) blocked from outbound
  - Enhanced validation with extension type tracking in all logs

- **E.164 Number Validation**
  - Implemented `validateE164Number()` with enhanced validation
  - Rejects all-zeros patterns (e.g., +00000000000)
  - Rejects all-same-digit patterns (e.g., +11111111111)
  - Validates country code cannot be 0
  - Requires minimum 8 digits for international numbers
  - Proper error messages for invalid number formats

- **Call Detail Records (CDR) System**
  - Created CallDetailRecord model with comprehensive field mapping
  - Implemented CDR webhook endpoint with synchronous processing
  - Added CDR storage with organization_id tenant isolation
  - Returns CDR ID on successful storage with proper JSON response
  - Handles callAnswerTime=0 by storing NULL instead of epoch date
  - Fixed return type declaration (Response → JsonResponse)
  - Added pagination, filtering (from, to, disposition, dates), and search
  - Implemented CSV export functionality

- **CDR Viewer UI** (`frontend/src/pages/CallLogs.tsx`)
  - Created comprehensive Call Logs page with CDR table
  - Added filter controls (From/To number, date range, disposition)
  - Implemented disposition color coding:
    - ANSWER/ANSWERED: Green
    - BUSY: Cyan
    - CANCEL/CANCELLED: Yellow
    - CONGESTION: Red
    - FAILED: Orange
    - NO ANSWER/NOANSWER: Blue
  - Added CDR detail modal with complete call information
  - Implemented export to CSV functionality
  - Added pagination controls

- **Webhook Infrastructure**
  - Created `VerifyCloudonixRequestAuth` middleware for voice webhooks
  - Implemented dual authentication: Bearer token for voice, domain UUID for CDR
  - Added session-update webhook endpoint (mock implementation, always returns 200 OK)
  - Enhanced idempotency middleware to distinguish CDR from other webhooks
  - Accept delayed CDR webhooks (log but don't reject old timestamps)
  - Extract organization from owner.domain.uuid in CDR webhooks

- **Cloudonix Integration & Sync**
  - Created CloudonixSubscriberService for extension-subscriber synchronization
  - Implemented bidirectional sync: local ↔ Cloudonix with status reconciliation
  - Added sync comparison and manual sync API endpoints (GET/POST /api/v1/extensions/sync)
  - Added CloudonixSyncSubscribers artisan command for CLI-based sync
  - Implemented listSubscribers() method in CloudonixClient
  - Added migration for cloudonix_subscriber_id, cloudonix_uuid, cloudonix_synced fields
  - Status field sync in subscriber updates (active/inactive)
  - Skip phone number subscribers (>5 digits) during import
  - Graceful handling of Cloudonix API failures with detailed warnings

- **Extension Password Management**
  - Created PasswordGenerator service for strong password generation
    - Generates 16-32 character passwords (24 chars default)
    - Minimum 2 special characters, 2 digits, 2 lowercase, 2 uppercase letters
  - Added password column to extensions table (migration)
  - Auto-generate passwords on extension creation (server-side)
  - Passwords stored in plain text for SIP authentication
  - Frontend: password visibility toggle and copy-to-clipboard functionality

- **Ngrok Tunnel Integration**
  - Replaced Cloudflare tunnel with ngrok in docker-compose
  - Added NGROK_AUTHTOKEN to .env.example
  - Configured ngrok web interface on port 4040
  - Updated documentation with ngrok-only instructions

- **UI Refresh Functionality**
  - Added refresh buttons to 6 pages: Users, Extensions, Conference Rooms, Phone Numbers, Ring Groups, Business Hours
  - RefreshCw icon with spinning animation during data refresh
  - Sync Extensions button with comparison and sync logic
  - Toast notifications for sync results with detailed counts

### Fixed - 2025-12-28

#### Voice Routing & Extension Management

- **Extension User Assignment**
  - Removed validation requirement that forced USER type extensions to have a user_id
  - Extensions can now be created unassigned (normal PBX workflow)
  - Kept validation to prevent non-USER extension types from being assigned to users

- **Enum Comparisons**
  - Fixed ExtensionType and UserStatus enum comparisons in voice routing
  - Use `.value` property for proper enum value comparison

- **CDR Processing**
  - Fixed callAnswerTime=0 handling to store NULL instead of 1970-01-01 00:00:00
  - Changed CDR processing from async to sync for immediate error responses
  - Fixed return type mismatch (Response vs JsonResponse)

- **Webhook Timestamp Validation**
  - Fixed CDR webhook rejection for delayed records
  - Added CDR-specific exception to accept old timestamps with logging
  - Distinguish CDR webhooks from other webhook types in idempotency middleware

- **Authentication Error Handling**
  - Fixed authentication to return JSON 401/403 for API routes
  - Proper error responses for webhook authentication failures

### Changed - 2025-12-28

#### Configuration & Architecture

- **Extension Validation Rules**
  - Updated `UpdateExtensionRequest` to allow unassigned USER extensions
  - Modified extension user_id validation logic

- **Password Generation**
  - Replaced random password generator with dictionary-based passphrase generator
  - Enhanced security with structured password patterns

- **Cloudonix Configuration**
  - Restructured `config/cloudonix.php` with nested 'api' configuration
  - Added Cloudonix OpenAPI spec for reference

- **Tunnel Strategy**
  - Migrated from Cloudflare Tunnel to ngrok for local development
  - Updated all documentation and setup scripts

### Security - 2025-12-28

#### Voice Routing Security

- **Tenant Isolation (Phase 1 Step 4)**
  - Added FROM extension organization validation with CRITICAL security logging
  - Added destination extension organization validation
  - Implemented defense-in-depth security checks in call routing
  - Structured logging for tenant isolation events with severity levels
  - Security audit trail for cross-organization routing attempts

- **Outbound Calling Access Control (Phase 1 Step 5)**
  - Extension-type based access control for outbound calling
  - Only PBX User extensions allowed to make outbound calls
  - Additional E.164 validation beyond basic format checks
  - Rejects obviously invalid number patterns
  - Comprehensive logging for outbound call attempts with extension type

- **External Caller Protection**
  - Security check to reject external callers attempting E.164 dialing
  - Prevents unauthorized outbound calling through internal routing

### Documentation - 2025-12-28

- Updated `CORE_ROUTING_SPECIFICATION.md` with call classification rules
- Added ngrok setup instructions to bootstrap script
- Documented webhook authentication requirements
- Added inline documentation for voice routing logic

### Fixed - 2025-12-27

#### Extensions Dialog Critical Bug Fixes

**Problem:** Extensions dialog was completely broken when creating/editing non-user extension types (conference, ring_group, ivr, ai_assistant, custom_logic, forward), resulting in validation errors and preventing successful creation.

**Root Causes Identified:**
1. **user_id field always sent**: Frontend was sending `user_id` field for ALL extension types, violating backend validation rule that requires `user_id` only for 'user' type extensions
2. **Configuration IDs sent as NaN/null**: Empty string values were being parsed with `parseInt('', 10)` resulting in `NaN`, which serialized to `null` in JSON, failing backend integer validation
3. **Using mock data**: Conference rooms and ring groups dropdowns showed hardcoded mock data instead of fetching from real API endpoints

**Fixes Implemented:**
- **Conditional user_id inclusion**: Modified `handleCreateExtension()` and `handleEditExtension()` to only include `user_id` field when extension type is 'user', completely omitting it for other types
- **Proper integer parsing**: Added validation before parsing configuration IDs - only set field if value exists AND parses to valid integer (not NaN)
- **Real API integration**: Added React Query hooks to fetch conference rooms from `/api/v1/conference-rooms` and ring groups from `/api/v1/ring-groups` with conditional enabling based on selected type
- **Enhanced error handling**: Improved mutation error handlers to extract and display Laravel validation errors from the `errors` object, providing clear feedback to users

**Files Modified:**
- `frontend/src/pages/Extensions.tsx` - Core fixes to data submission logic

**Request Format Examples:**

Conference extension (correct format after fix):
```json
{
  "extension_number": "1001",
  "type": "conference",
  "status": "active",
  "voicemail_enabled": false,
  "configuration": {
    "conference_room_id": 1
  }
}
```
Note: NO `user_id` field!

User extension (correct format):
```json
{
  "extension_number": "1002",
  "type": "user",
  "status": "active",
  "user_id": 5,
  "voicemail_enabled": false,
  "configuration": {}
}
```

**Documentation Created:**
- `EXTENSIONS_BUGFIX_SUMMARY.md` - Detailed analysis of problems and solutions
- `EXTENSIONS_CODE_CHANGES.md` - Line-by-line code changes with before/after
- `EXTENSIONS_TEST_SCENARIOS.md` - Complete test scenarios and validation checklist

**Impact:** Extensions dialog now works correctly for ALL extension types, enabling proper PBX configuration and call routing setup.

### Added - 2025-12-27

#### Phone Numbers (DIDs) Management Feature (Complete Implementation)

- **Frontend Implementation**
  - Created comprehensive Phone Numbers management UI in React (`frontend/src/pages/PhoneNumbers.tsx`)
  - Implemented phone number table with filtering by status and routing type
  - Added search functionality for phone numbers and friendly names
  - Created Create/Edit dialog with conditional routing configuration
  - Implemented E.164 phone number formatting utility
  - Added routing type badges with icons (Extension, Ring Group, Business Hours, Conference Room)
  - Created phone number validation with E.164 format enforcement
  - Implemented permission-based UI (Owner/PBX Admin can manage, others view-only)
  - Added conditional target selection based on routing type:
    - Extension selector with active extensions
    - Ring Group selector with member count display
    - Business Hours Schedule selector
    - Conference Room selector with capacity display
  - Created utility functions in `frontend/src/utils/phoneNumbers.ts`
  - Updated TypeScript types to match new routing_config structure
  - Changed API endpoint from `/dids` to `/phone-numbers`

- **Backend Implementation**
  - Updated `did_numbers` table schema via migration:
    - Changed routing_type enum: removed 'ivr', 'voicemail', added 'conference_room'
    - Maintained E.164 phone number format requirement
    - Preserved global uniqueness constraint on phone_number field
  - Enhanced DidNumber model:
    - Added `getTargetConferenceRoomId()` method
    - Fixed `getTargetBusinessHoursId()` to use correct key
    - Added accessor/setter methods for related resources
    - Maintained OrganizationScope for tenant isolation
  - Created comprehensive Policy (DidNumberPolicy):
    - viewAny: All authenticated users can view
    - view: Must be in same organization
    - create/update/delete: Only Owner and PBX Admin
  - Implemented RESTful API controller (PhoneNumberController) with 5 endpoints:
    - GET /api/v1/phone-numbers (list with pagination, filtering, search)
    - GET /api/v1/phone-numbers/{id} (single phone number with eager loaded relations)
    - POST /api/v1/phone-numbers (create with validation)
    - PUT /api/v1/phone-numbers/{id} (update routing configuration)
    - DELETE /api/v1/phone-numbers/{id} (delete with activity logging)
  - Created comprehensive validation via FormRequests:
    - StorePhoneNumberRequest: E.164 format validation, uniqueness check
    - UpdatePhoneNumberRequest: Same as store but prohibits phone_number updates
    - Conditional validation based on routing_type (extension_id, ring_group_id, etc.)
    - Validates target resources exist, are active, belong to same organization
    - Ring groups must have at least 1 active member
  - Implemented intelligent eager loading:
    - Batch loads related resources grouped by routing_type
    - Prevents N+1 query problems
    - Only loads relevant relations based on routing configuration
  - Created API Resources:
    - PhoneNumberResource: Transforms model with conditional related resources
    - RingGroupResource: Nested resource for ring group details
  - Added comprehensive logging with correlation IDs
  - Implemented database transactions for data integrity

- **Testing**
  - Created 25 feature tests for PhoneNumberController (100% passing)
  - Created 17 unit tests for DidNumber model (94% passing)
  - Tests cover:
    - Authorization (Owner, PBX Admin, PBX User, Reporter)
    - CRUD operations for all routing types
    - E.164 phone number format validation
    - Phone number uniqueness across organizations
    - Target resource validation (exists, active, same organization)
    - Ring group member validation
    - Pagination, filtering, and search
    - Eager loading verification
    - Phone number immutability after creation

- **Security Enhancements**
  - Added AuthorizesRequests trait to base Controller class
  - SQL injection prevention via Eloquent ORM
  - Mass assignment protection with $fillable
  - Authorization checks on every endpoint
  - Organization scoping on all queries
  - Input validation and sanitization
  - Structured audit logging

- **Code Quality**
  - PHP 8.3+ features: strict types, type hints, match expressions
  - Laravel best practices: FormRequests, Policies, Resources
  - Comprehensive PHPDoc blocks
  - PSR-12 coding standards
  - Zero tolerance for code smells

- **Database Factories**
  - DidNumberFactory: Creates valid E.164 phone numbers
  - ConferenceRoomFactory: Creates test conference rooms
  - State methods for different routing configurations

- **Bug Fixes**
  - Fixed UserFactory to use correct UserRole enum values (PBX_USER instead of AGENT, PBX_ADMIN instead of ADMIN)
  - Removed auto-prepending of '+' to phone numbers (enforces E.164 validation)
  - Fixed phone number regex to require '+' prefix (was optional)

#### Business Hours Feature (Complete Implementation)

- **Frontend Implementation**
  - Created comprehensive Business Hours management UI in React (`frontend/src/pages/BusinessHours.tsx`)
  - Implemented weekly schedule configuration with multiple time ranges per day
  - Added exception dates support (holidays and special hours)
  - Created Holiday Import dialog with dynamic country/year selection via Nager.Date API
  - Added "Import Holidays" feature with 100+ countries support
  - Implemented Copy Hours functionality for quick schedule duplication
  - Created visual calendar view in detail sheet
  - Added Open/Closed hours action selectors for call routing
  - Removed timezone field (moved to global settings)
  - Simplified status display with Active/Disabled indicators
  - Created UI components: AlertDialog, RadioGroup, Checkbox, Separator
  - Added mock data structure in `frontend/src/mock/businessHours.ts`
  - Installed required dependencies: @radix-ui/react-alert-dialog, @radix-ui/react-radio-group, @radix-ui/react-checkbox, @radix-ui/react-separator

- **Backend Implementation**
  - Created comprehensive database schema with 5 tables:
    - `business_hours_schedules` - Main schedules with tenant scoping
    - `business_hours_schedule_days` - Days of week (Monday-Sunday)
    - `business_hours_time_ranges` - Multiple time ranges per day
    - `business_hours_exceptions` - Holidays and special hours
    - `business_hours_exception_time_ranges` - Time ranges for special hours
  - Implemented 8 Eloquent models with proper relationships:
    - BusinessHoursSchedule with smart current_status calculation
    - BusinessHoursScheduleDay
    - BusinessHoursTimeRange with time overlap detection
    - BusinessHoursException
    - BusinessHoursExceptionTimeRange
    - Type-safe enums: BusinessHoursStatus, BusinessHoursExceptionType, DayOfWeek
  - Created RESTful API controller with 6 endpoints:
    - GET /api/v1/business-hours (list with pagination and filtering)
    - GET /api/v1/business-hours/{id} (single schedule with details)
    - POST /api/v1/business-hours (create with nested data)
    - PUT /api/v1/business-hours/{id} (update with transaction safety)
    - DELETE /api/v1/business-hours/{id} (soft delete with validation)
    - POST /api/v1/business-hours/{id}/duplicate (copy schedule)
  - Implemented comprehensive validation with 40+ rules via FormRequests
  - Created authorization policy with proper RBAC (Owner/Admin manage, Agents view)
  - Added API Resources for proper JSON response formatting
  - Implemented BusinessHoursScheduleFactory for testing

- **Security & Quality**
  - Complete multi-tenant isolation with organization scoping
  - All database queries filtered by organization_id
  - Transaction-safe complex operations
  - Cross-organization access prevention with logging
  - Soft deletes for data preservation
  - Comprehensive input validation and sanitization
  - N+1 query prevention with eager loading
  - Proper indexing for performance

- **Testing**
  - Created 24 comprehensive tests:
    - 15 Feature tests for API endpoints
    - 9 Unit tests for business logic
  - Tests cover: CRUD operations, tenant isolation, RBAC, validation, edge cases
  - Test for current status calculation accuracy
  - Test for exception date handling
  - Test for time range overlap detection

- **Documentation**
  - Created `BUSINESS_HOURS_IMPLEMENTATION.md` with technical details
  - Created `docs/BUSINESS_HOURS_SPECIFICATION.md` with complete feature specs
  - Added inline PHPDoc comments throughout codebase
  - Documented API endpoints and response formats

### Changed - 2025-12-27

#### Business Hours API Integration
- Connected Business Hours UI to backend REST API (`frontend/src/pages/BusinessHours.tsx`)
  - Replaced mock data operations with React Query hooks (useQuery, useMutation)
  - Integrated businessHoursService for all CRUD operations
  - Added loading and error states to the UI
  - Create/Update/Delete operations now call backend API endpoints
  - Data automatically refreshes after mutations via query invalidation
  - Improved user feedback with toast notifications on success/error
  - Updated businessHoursService to use PUT for updates (matching Laravel apiResource)
  - Added duplicate endpoint support in service

### Fixed - 2025-12-27

#### Business Hours Validation Logic Improvements
- Fixed overly strict validation in Business Hours API (`app/Http/Requests/BusinessHours/*.php`)
  - **Allow disabled days without time ranges**: Disabled days (closed all day) no longer require empty time_ranges array to be filled
  - Changed `schedule.*.time_ranges` validation from `required` to `nullable`
  - Removed illogical "at least one day must be enabled" requirement - fully closed schedules are now valid
  - **Automatic deduplication of exception dates**: Silently uses first occurrence when duplicate dates are found
  - Added deduplication logic in `prepareForValidation()` to handle duplicate exception dates gracefully
  - Removed confusing "Exception dates must be unique" error message
  - Applied fixes to both StoreBusinessHoursScheduleRequest and UpdateBusinessHoursScheduleRequest

#### Docker Migration Race Condition
- Fixed race condition where multiple containers ran migrations simultaneously (`docker-compose.yml`, `docker/php/entrypoint.sh`)
  - **Problem**: app, scheduler, and queue-worker containers all ran migrations at startup causing conflicts
  - **Solution**: Only app container runs migrations now
  - Added `RUN_MIGRATIONS` environment variable check in entrypoint.sh
  - Set `RUN_MIGRATIONS=false` for scheduler and queue-worker containers
  - scheduler and queue-worker now wait for app container to complete migrations first
  - Prevents "Table doesn't exist" and "Failed to open referenced table" errors during container startup

#### Business Hours Migration Idempotency and Foreign Key Constraints
- Fixed Business Hours database migration (`database/migrations/2025_12_27_202223_restructure_business_hours_tables.php`)
  - **Fixed foreign key constraint name length**: MySQL has 64-character limit, auto-generated names exceeded this
  - Specified custom short constraint names (e.g., `bh_schedule_days_schedule_fk`)
  - **Fixed index name length**: Auto-generated index names also exceeded 64-character limit
  - Specified custom short index names (e.g., `bh_schedules_org_status_idx`, `bh_exception_time_ranges_idx`)
  - **Fixed table drop failure**: Added `SET FOREIGN_KEY_CHECKS=0` before dropping tables
  - Tables now drop cleanly even with existing foreign key constraints
  - Re-enables foreign key checks after drops complete
  - Migration now fully idempotent and safe to run multiple times
  - Prevents "Base table or view already exists" and "Identifier name too long" errors

#### Business Hours Toast Notifications
- Fixed toast notification format errors in Business Hours UI (`frontend/src/pages/BusinessHours.tsx`)
  - Migrated from object-based toast API to sonner's string-based API
  - Fixed 9 instances of incorrect toast usage causing "Objects are not valid as a React child" errors
  - Updated all toast calls to use `toast.success()` and `toast.error()` methods
  - Resolved Copy Hours button functionality
  - Fixed exception form validation error notifications
  - Fixed schedule create/update/delete success notifications

### Security - 2025-12-27

#### Phase 2: Security Hardening & Performance Improvements

- **Rate Limiting Implementation**
  - Configured rate limiters in AppServiceProvider for multiple endpoint types:
    - API routes: 60 requests/minute per authenticated user
    - Webhooks: 100 requests/minute (by IP)
    - Sensitive operations: 10 requests/minute per user (password/org updates)
    - Authentication endpoints: 5 requests/minute (by IP)
  - Created `config/rate_limiting.php` with configurable limits
  - Applied throttling middleware to all API and webhook routes
  - Custom JSON error responses with retry_after headers
  - Added environment variables: RATE_LIMIT_API, RATE_LIMIT_WEBHOOKS, RATE_LIMIT_SENSITIVE, RATE_LIMIT_AUTH
  - Created comprehensive test suite (`tests/Feature/RateLimitingTest.php`) with 7 tests

- **Password Policy Enforcement**
  - Strengthened minimum password length from 6 to 8 characters
  - Added `password_reset_required` flag to users table
  - Added `password_last_changed_at` timestamp to users table
  - Created `password:enforce-policy` artisan command for enforcing password age policies
  - Command supports dry-run mode and configurable max password age (default: 90 days)

- **Authorization Policy Enforcement**
  - Updated UserPolicy with missing `create()` method
  - Refactored UsersController to use policy-based authorization
    - Replaced manual `isOwner()` and `isPBXAdmin()` checks with `$this->authorize()` calls
    - Applied to all CRUD methods: viewAny, create, view, update, delete
  - Updated RingGroupController to use policy for delete authorization
  - Updated SettingsController to use policy for viewAny and generateApiKey
  - Centralized authorization logic in policy classes for better maintainability

- **Tenant Isolation in Webhooks**
  - Enhanced CloudonixWebhookController with organization validation
  - Added eager loading of organization relationship in DID queries
  - Added explicit checks for organization existence
  - Added active status validation for organizations
  - Return proper error messages for inactive or non-existent organizations
  - Comprehensive logging for tenant isolation violations

- **N+1 Query Prevention**
  - Fixed N+1 query issues in RingGroupController index() method
  - Added comprehensive eager loading with `with()` for nested relationships:
    - members with extension and user details
    - fallbackExtension
  - Added `withCount()` for aggregate queries:
    - Total members count
    - Active members count (filtered by extension status)
  - Used `select()` to limit columns loaded and reduce memory usage
  - Ordered members by priority for consistent display

- **Security Headers Middleware**
  - Created comprehensive SecurityHeaders middleware
  - Implemented Content Security Policy (CSP):
    - default-src 'self'
    - script-src with React inline script support
    - style-src with inline style support
    - connect-src with WebSocket support
    - frame-ancestors 'none' (prevents clickjacking)
  - Added X-Content-Type-Options: nosniff
  - Added X-Frame-Options: DENY
  - Added Referrer-Policy: strict-origin-when-cross-origin
  - Added Permissions-Policy restricting browser features (geolocation, microphone, camera, etc.)
  - Added HSTS (Strict-Transport-Security) for production environments
  - Added X-XSS-Protection for legacy browser support
  - Registered globally in bootstrap/app.php

- **Webhook Replay Protection**
  - Implemented timestamp validation in EnsureWebhookIdempotency middleware
  - Reject webhooks older than 5 minutes (configurable via WEBHOOK_REPLAY_MAX_AGE)
  - Reject webhooks with future timestamps (>60 seconds ahead)
  - Added comprehensive logging for replay attack detection
  - Created `replay_protection` configuration section in config/webhooks.php
  - Added WEBHOOK_REPLAY_MAX_AGE environment variable (default: 300 seconds)
  - Proper error responses with 400 status code for expired/invalid webhooks

#### Files Changed
- `app/Providers/AppServiceProvider.php` - Added rate limiting configuration
- `config/rate_limiting.php` - New file for rate limit configuration
- `routes/api.php` - Applied throttle middleware to routes
- `routes/webhooks.php` - Applied throttle:webhooks middleware
- `.env.example` - Added rate limiting and webhook replay protection variables
- `app/Http/Requests/Auth/LoginRequest.php` - Updated password min length to 8
- `database/migrations/*_add_password_reset_required_to_users_table.php` - New migration
- `app/Console/Commands/EnforcePasswordPolicy.php` - New command
- `app/Policies/UserPolicy.php` - Added create() method
- `app/Http/Controllers/Api/UsersController.php` - Replaced manual auth checks with policies
- `app/Http/Controllers/Api/RingGroupController.php` - Added policy auth and eager loading
- `app/Http/Controllers/Api/SettingsController.php` - Added policy authorization
- `app/Http/Controllers/Webhooks/CloudonixWebhookController.php` - Added organization validation
- `app/Http/Middleware/SecurityHeaders.php` - New middleware
- `bootstrap/app.php` - Registered SecurityHeaders middleware
- `app/Http/Middleware/EnsureWebhookIdempotency.php` - Added timestamp validation
- `config/webhooks.php` - Added replay_protection configuration
- `tests/Feature/RateLimitingTest.php` - New comprehensive test suite

#### Audit Topics Covered
- **Security Review**: Rate limiting, password policy, tenant isolation, security headers, replay protection
- **Code Review**: Authorization policies, N+1 query optimization, middleware implementation
- **Compliancy Review**: OWASP best practices, security headers, password policies

### Added - 2025-12-26

#### Ring Groups Backend Integration & API Implementation

- **Laravel Backend Implementation**
  - Database Migrations (`database/migrations/*_create_ring_groups_table.php`, `*_create_ring_group_members_table.php`)
    - ring_groups table with organization_id, name, description, strategy, timeout, ring_turns, fallback_action, fallback_extension_id, status
    - ring_group_members pivot table with ring_group_id, extension_id, priority
    - Indexes and foreign key constraints with cascade delete
    - Unique constraint on organization_id + name

  - Models (`app/Models/RingGroup.php`, `app/Models/RingGroupMember.php`)
    - Full Eloquent relationships (organization, members, fallbackExtension)
    - Enum casts for strategy, fallback_action, status
    - Query scopes: forOrganization, withStrategy, withStatus, search, active
    - Tenant scoping via OrganizationScope trait

  - Enums (`app/Enums/`)
    - RingGroupStrategy: SIMULTANEOUS, ROUND_ROBIN, SEQUENTIAL
    - RingGroupStatus: ACTIVE, INACTIVE
    - RingGroupFallbackAction: VOICEMAIL, EXTENSION, HANGUP, REPEAT

  - Authorization (`app/Policies/RingGroupPolicy.php`)
    - viewAny: All authenticated users
    - view: All users (same organization)
    - create/update/delete: Owner and PBX Admin only

  - Form Request Validators (`app/Http/Requests/RingGroup/`)
    - StoreRingGroupRequest with custom validation rules
    - UpdateRingGroupRequest with unique name validation
    - Custom validation for extension type (must be 'user') and status (must be 'active')
    - Organization ownership validation
    - Fallback extension validation
    - Member duplicate prevention

  - API Controller (`app/Http/Controllers/Api/RingGroupController.php`)
    - Full REST CRUD operations
    - index(): Paginated list with filters (strategy, status, search) and sorting
    - store(): Create with transaction safety
    - show(): Single ring group with relationships
    - update(): Update with transaction safety (replace members strategy)
    - destroy(): Delete with transaction safety
    - Structured logging with request_id correlation
    - Proper HTTP status codes (200, 201, 204, 403, 404, 500)

  - API Routes (`routes/api.php`)
    - RESTful resource routes under /api/v1/ring-groups
    - Protected by auth:sanctum and tenant.scope middleware

- **Frontend Integration**
  - Updated API Types (`frontend/src/types/api.types.ts`)
    - RingGroupMember interface with extension details
    - Updated RingGroup interface to match backend
    - CreateRingGroupRequest and UpdateRingGroupRequest types
    - RingGroupFallbackAction and RingGroupStatus types

  - Ring Groups Service (`frontend/src/services/ringGroups.service.ts`)
    - Complete service layer with all CRUD methods
    - Filter support (search, strategy, status, sort_by, sort_direction)
    - Pagination support

  - Ring Groups Page Integration (`frontend/src/pages/RingGroups.tsx`)
    - Replaced mock data with React Query hooks
    - useQuery for fetching ring groups with filters and pagination
    - useQuery for fetching available extensions (type: user, status: active)
    - useMutation for create, update, delete operations
    - Query invalidation after mutations
    - Loading and error states
    - Toast notifications for success/error feedback
    - useAuth hook for current user permissions
    - Data transformation between frontend and backend formats

#### Ring Groups Feature (UI/UX Implementation)
- **Ring Groups Management Page** (`frontend/src/pages/RingGroups.tsx`)
  - Full CRUD operations (Create, Read, Update, Delete) for ring groups
  - Comprehensive table view with 8 sample ring groups
  - Search functionality by name and description
  - Filter by ring strategy (simultaneous, round_robin, sequential)
  - Filter by status (active, inactive)
  - Column sorting (name, strategy, members count, status)
  - Create/Edit dialogs with comprehensive form validation
  - Delete confirmation dialog
  - Detail sheet (side panel) for viewing ring group details
  - Role-based permissions (owner/pbx_admin only for management)

- **Ring Group Features**
  - Three ring strategies:
    - **Simultaneous (Ring All)**: All members ring at the same time
    - **Round Robin**: Calls distributed evenly across members in rotation
    - **Sequential**: Ring members one at a time based on priority order
  - Member management:
    - Add/remove extension members
    - Reorder members with up/down arrow buttons (no drag-drop library)
    - Priority ordering for sequential strategy (1-100)
    - Prevent duplicate extension assignments
  - Timeout configuration (5-300 seconds)
  - Four fallback actions:
    - Voicemail
    - Forward to Extension (with extension selector)
    - Hangup
    - Repeat (try again)
  - Status toggle (active/inactive)

- **Mock Data** (`frontend/src/mock/ringGroups.ts`)
  - 8 sample ring groups with varied configurations
  - 10 mock PBX User extensions (type: user, status: active)
  - Type definitions: RingGroupStrategy, RingGroupStatus, FallbackAction, RingGroupMember, RingGroup
  - Helper functions: getNextRingGroupId, getStrategyDisplayName, getStrategyDescription, getFallbackDisplayText

- **Ring Groups Specification** (`RING_GROUPS_SPECIFICATION.md`)
  - Complete 17-section specification document
  - Data model and field definitions
  - Ring strategy descriptions and behaviors
  - Member management rules and constraints
  - Timeout and fallback action specifications
  - UI/UX mockups and workflows
  - Role-based permissions matrix
  - Validation rules
  - API endpoint specifications
  - Database schema design
  - Edge case handling
  - Future enhancements roadmap

- **UI Components**
  - Alert component (`frontend/src/components/ui/alert.tsx`)
    - Alert, AlertTitle, AlertDescription exports
    - Variant support (default, destructive)
    - Used for displaying info banner about extension type constraints

#### Constraints & Validation
- **Extension Type Constraint**: Only PBX User extensions (type: "user", status: "active") can be added to ring groups
  - Info banner displayed in create/edit dialogs
  - API endpoint filters: `GET /api/v1/extensions?type=user&status=active`
  - Frontend excludes already-assigned extensions from selection
- **Validation Rules**:
  - Name: 2-100 characters, required
  - Members: 1-50 extensions, at least 1 required
  - Timeout: 5-300 seconds, required
  - Fallback extension: required when fallback action is "extension"
  - Prevent duplicate extension assignments within a ring group

#### Navigation & Routing
- Ring Groups route already configured at `/ring-groups` in router.tsx
- Sidebar navigation item already present with UserPlus icon

### Fixed - 2025-12-26
- TypeScript error in `getNextRingGroupId` function - added null check for array split operation
- Missing Alert component - created shadcn/ui compatible Alert component

### Technical Details

#### Files Changed
- `frontend/src/pages/RingGroups.tsx` - Complete rewrite with full functionality (1,128 lines)
- `frontend/src/mock/ringGroups.ts` - New file (245 lines)
- `frontend/src/components/ui/alert.tsx` - New file (62 lines)
- `RING_GROUPS_SPECIFICATION.md` - New file (comprehensive documentation)

#### Dependencies
- No new package dependencies required
- Used up/down arrow buttons for reordering (avoided drag-drop libraries)
- All UI components from existing shadcn/ui library

#### Implementation Notes
- Uses mock data only (no API integration in this commit)
- All operations are in-memory and reset on page refresh
- Ready for backend API integration
- TypeScript type-safe throughout
- Follows existing codebase patterns and conventions

---

## [0.1.0] - 2025-12-26

### Added
- Initial project commit with base OPBX structure
- Laravel backend framework setup
- React frontend with TypeScript
- Basic routing and authentication
- User management
- Extensions management
- Conference Rooms feature
- DIDs management
- Docker containerization
- Multi-tenant architecture

---

## Notes

### Ring Groups - Next Steps
When ready to integrate with backend API:
1. Create Laravel API endpoints as specified in RING_GROUPS_SPECIFICATION.md
2. Implement RingGroup model with relationships
3. Create database migration for ring_groups and ring_group_members tables
4. Replace mock data with API service calls
5. Add React Query hooks for data fetching and mutations
6. Implement real-time updates for ring group changes
7. Add comprehensive backend validation matching frontend rules
8. Write unit tests for ring group business logic
9. Add integration tests for ring group API endpoints

### Conventions
- **[Unreleased]**: Features in development, not yet in a tagged release
- **[Version]**: Tagged releases with date
- **Categories**: Added, Changed, Deprecated, Removed, Fixed, Security
