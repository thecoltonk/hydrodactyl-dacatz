# HANDOFF progress

Work for `HANDOFF.md`, on branch `dacatz-features`. One commit per phase.
Nothing here has been deployed; no SSH, no push, nothing under `/opt/hydrodactyl`.

## Where new code lives

To keep upstream merges easy, new code sits in its own places:

- PHP: `app/Dacatz/` (namespace `Pterodactyl\Dacatz\`), wired up by
  `app/Dacatz/Providers/DacatzServiceProvider.php` (one line in `config/app.php`).
- Routes: `routes/dacatz/*.php`, registered by that provider.
- Views: `resources/views/dacatz/` (namespace `dacatz::`).
- Migrations: `database/migrations/2026_12_12_*`, tables prefixed `dacatz_`.
- Frontend helpers: `resources/scripts/lib/dacatz/`, components under
  `resources/scripts/components/dacatz/`.
- Tests: `tests/Integration/Dacatz/`.

Upstream files are only touched at hook points (route middleware, a field in a
transformer, nav filters), each marked with a "Da Catz" comment where it isn't obvious.

## How I checked each phase

- `pnpm build` (Vite) must succeed.
- `tsc --noEmit` has 374 errors on the untouched tree; new code must not add
  any beyond the existing patterns.
- PHPUnit, full suite. This container only has PHP 8.3, so tests ran on PHP
  8.6 from conda-forge against PostgreSQL 16 (CI also runs pgsql). Local-only
  workarounds, nothing committed: deprecations masked, two PHP 8.6 session
  handler warnings patched in `vendor/`, phpstan/larastan skipped (couldn't be
  downloaded here).

### Baseline before Phase 1

- Commit `5478de3` (setup): integration tests now send `X-Requested-With`, which
  the fork's `VerifyCookieRequestOrigin` requires. Without it ~100 tests failed
  with 403 before reaching their assertions.
- Remaining known failures, not caused by this work:
  - `CreateServerSubuserTest` (4 tests): the fork deliberately refuses to create
    new accounts by email (invites go via Discord), so these upstream tests
    expect behaviour the fork removed.
  - `FqdnTest::testResolvableDomainPasses`: needs DNS, which the sandbox lacks.

## Phase 1: Feature flags (Extensions admin page) — done

- **Admin → Extensions** (`/admin/dacatz/extensions`, sidebar link): one switch per
  addition: player manager, modpack installer, resource plans, Cord, Wisard, box
  guard & monitoring, auto-optimize, auto-sleep.
- **Per-plan access**: "Everyone" or "Some plans" with a checkbox per user plan.
- **Enforcement** in middleware: `extension:<key>` (`RequireExtension`) 404s the
  route. Applied to players, modpacks (server and plan-creation endpoints), plan
  endpoints, quick-build / self-service delete, and Discord account linking
  (client API and the `/account/discord/*` web routes). Creating a plan server
  *from a modpack* also 404s when modpacks are off.
- **Wisard off** = `DiscordClient::configured()` returns false, so the feed, DMs,
  Discord invites and password-reset-by-DM all stop through one check.
  The Discord settings page shows a notice when it's off.
- **Nav**: the server payload carries `dacatz_extensions`, the user bootstrap
  carries `dacatz_extensions`; Players/Modpacks tabs, plan UI, "create from
  modpack" and the Discord account box hide when off, and their API calls are
  skipped.
- **Defaults**: a fresh install starts with everything off. The migration turns
  on players, modpacks, plans and Wisard when it detects an install that already
  ran this fork.

Decisions:
- Storage is a dedicated `dacatz_extensions` table plus a `dacatz_extension_plan`
  pivot rather than the key/value `settings` table, because per-plan access is a
  relation to `user_plans` (rows cascade away when a plan is deleted).
- "Existing Da Catz install" = the `users` table already has rows **and** there is
  fork data (any `user_plans` row, a linked Discord account, or saved Discord
  settings). A fresh install has no users when migrations run; an upstream
  Hydrodactyl install switching to this fork has users but no fork data, so it
  also starts with everything off.
- Server features follow the **server owner's** plan, so subusers see what the
  owner gets. Account features follow the user's own plan.
- **Root admins get every feature that is switched on**, whatever its plan scope.
  Switched-off features are off for admins too, with one exception: admins keep
  the resize/delete pencil on the server list when resource plans are off
  (`extension:plans,admin`), because that's a core admin tool.
- Wisard and box guard act on the whole panel, so they have no per-plan scope.
- The plan form on Admin → Users stays visible even with resource plans off,
  because plans also scope other extensions (and Phase 2 limit modes).
- Marketplace installer, mod collections and CurseForge aren't in the handoff's
  list, so they aren't behind a switch.

## Phase 2: Plan limit modes — done

- `user_plans.limit_mode`: **allocated** (default, the old behaviour) or
  **concurrent**. Picked on Admin → Users → user → Server Plan (and on the
  create-user form).
- `app/Dacatz/Plans/PlanLimiter.php` enforces it:
  - **Create** (self-service): allocated = old totals check. Concurrent = any
    number of servers, each at most the whole plan's RAM/CPU; disk counts every
    server.
  - **Resize** (server-list pencil): same rules; resizing a *running* server in
    concurrent mode also needs room among what's running.
  - **Start**: concurrent = RAM/CPU of the owner's running servers plus this one
    must fit, otherwise 409 "Stop something first: …". Allocated = refused if the
    owner's servers add up to more than the plan (e.g. the plan was shrunk, or an
    admin made extra servers for them). Disk over the plan blocks starts in both
    modes.
- **One hook for every start**: the Wings and Elytra `DaemonPowerRepository` are
  bound to guarded subclasses (`app/Dacatz/Power/`), so the HTTP power endpoint,
  schedules, modpack restarts and `p:server:bulk-power` all pass `StartGuard`.
  Restarting a server that's already running isn't checked (nothing changes).
- **Console can't bypass it**: for guarded servers the websocket token leaves out
  `control.start`/`control.restart` (`*` is expanded first), and the frontend
  sends start/restart through the HTTP power endpoint everywhere it used the
  websocket (power buttons, Ctrl-K, EULA/Java/GSL prompts, save-and-restart).
  A refused start shows the reason as a toast.
- Running state comes from each node's daemon (`GET /api/servers`, one call per
  node, cached 10 s). A server the panel just started counts as running for 45 s
  so two quick starts can't both squeeze in.
- Dashboard: concurrent plans show "RAM running / CPU running" meters plus total
  storage, and the create/resize sliders allow up to the whole plan per server.

Decisions:
- **"Applies to admins' own plans too"**: an admin with a plan is limited on
  servers *they own* (resize via the pencil, start). Admins still resize other
  people's servers freely, and creating servers from the admin area isn't plan-
  checked (it's the override tool); the start check still applies to the owner.
- Starts are checked against the **owner's** plan whoever presses start, admins
  included. To override, an admin changes the plan.
- Concurrent mode ignores "Max servers" (handoff: unlimited servers).
- Plan limits only apply while the **Resource plans** extension is on for the
  owner. With it off, nobody is limited by plans.
- If a node's daemon can't be reached, its servers count as not running (lenient:
  a down daemon shouldn't lock users out of other nodes).
- Starting a stopped server with *restart* counts as a start.

## Phase 3: Box guard and monitoring — done

Settings: **Admin → Extensions → Box guard → Settings** (`/admin/dacatz/box-guard`),
stored in the `settings` table under `settings::dacatz:box_guard:*`.

- **Allocation guard** (`app/Dacatz/BoxGuard/`):
  - RAM cap = machine RAM − reserve (default **3 GB**), never overcommitted.
  - CPU cap = threads × 100% × ratio (default **3×**).
  - Machine size comes from Wings `GET /api/system?v=2` (cached 10 min), or a
    per-node override on the settings page, or the node's configured memory if
    neither is available (CPU is then not enforced).
  - Committed load: servers whose owner is on a **concurrent** plan count only
    while running; all other servers count all the time (allocated). Servers
    with "exclude from resource calculation" are skipped, as upstream does.
  - Checked on self-service **create** (node selection skips full machines and
    says why), **resize** (pencil, admins included; shrinking always allowed) and
    every **start** (plugged into Phase 2's `StartGuard`, so websocket starts are
    covered too).
- **"How much is left"**: the create dialog shows the roomiest machine's free
  RAM/CPU and caps its sliders to it; the resize dialog fetches
  `GET /api/client/servers/{id}/dacatz/box` (owner or admin) and does the same.
- **Live monitoring**: `dacatz:box-monitor` runs every minute (scheduled by the
  provider; it does nothing while the extension is off). Per node it totals every
  server's Wings stats and records host CPU %, RAM % and steal %, keeping two
  hours of samples (shown on the settings page).
  - Host numbers, best first: `/proc` when the node is marked "panel runs on this
    machine" (the only source of **steal time**); `GET /api/system/utilization` on
    daemons that have it (Pelican-style Wings; remembered as unsupported for an
    hour on failure); otherwise derived from the servers' own usage.
  - **Alerts via Wisard** (staff feed): machine hot (CPU ≥ 90%, RAM ≥ 90% or steal
    ≥ 10% for 10 min) with a "back to normal" follow-up; server maxed (CPU ≥ 95% of
    its limit for 15 min), optionally DMing the owner. All thresholds, durations
    and the repeat cooldown (60 min) are configurable.

Decisions:
- Admin-area server create/edit keeps the stock node over-allocation checks only
  (it's the override tool); such servers are still subject to the start check.
  Turning box guard on with an already over-full node in allocated mode means
  starts on that node are refused until something shrinks; the settings page
  shows committed vs cap per node so this is visible before enabling.
- "Server maxed" watches CPU only by default; RAM is an opt-in checkbox, because
  a JVM sits near its heap all the time and would alert constantly.
- Servers with CPU or RAM limit 0 (unlimited) add 0 to the committed totals.
- The node override for "panel runs on this machine" keeps the code host-agnostic:
  nothing assumes the panel and Wings share a box unless an admin ticks it.

## Phase 4: Cord (SDLink Minecraft ↔ Discord) — done

Settings: **Admin → Extensions → Cord → Settings** (`/admin/dacatz/cord`),
stored under `settings::dacatz:cord:*`. Per server: **Settings page → "Cord:
Discord chat bridge"** box (owner or admin, Fabric/Quilt/Forge/NeoForge servers).

- Template moved to `resources/dacatz/cord/simple-discord-link.toml.tmpl`.
  Placeholders filled by `app/Dacatz/Cord/CordConfig.php`:
  - `{{CORD_BOT_TOKEN}}`: plain token from the admin page, stored encrypted with
    `APP_KEY` (never shown back; leaving the field empty keeps it, a checkbox
    removes it). Not in the repo.
  - `{{CORD_CHAT_CHANNEL_ID}}` / `{{CORD_SERVER_NAME}}`: admin default (name
    defaults to "Da Catz") with a per-server override.
  - `{{CORD_STATUS_INTERVAL}}` / `{{CORD_TOPIC_UPDATES}}`: 30 / true on the
    admin-picked primary server, 0 / false everywhere else (one primary, since
    there is one bot token).
  - New `{{CORD_START_STOP_NAME}}` in the four start/stop messages: "Server", or
    the server's name when the admin turns on **"Include the server's name"**
    (default **off**, per the open question). Uses the per-server Cord name
    override if set, else the panel server name.
  - Values are escaped as TOML strings.
- Turning Cord on (`CordJob`, queued): detect loader from egg features and
  Minecraft version from the egg variables (`MINECRAFT_VERSION`/`MC_VERSION`/
  `VERSION`; "latest" resolves to the newest Modrinth release), ask Modrinth for
  SDLink versions for that loader + version through the modpack installer's
  client (`ModrinthModpacks::api()`, new thin public wrapper), prefer the
  Universal build and release builds, only accept `cdn.modrinth.com` jars,
  daemon-pull it into `/mods`, write the config, restart **only if the server is
  running**. Turning it off deletes the jar and config and restarts if running.
  Changing the channel/name rewrites the config only (applies on next restart).
- Saving the admin page re-renders the config on every server with Cord on.
- Daemon calls go through `app/Dacatz/Daemon/ServerFiles.php` (extends the
  modpack installer's `ModpackDaemon`), so Wings and Elytra both work.
- Activity log entries: `server:cord.enabled|disabled|updated`.
- Tests: `tests/Integration/Dacatz/CordTest.php` (10 tests, Modrinth faked with
  `Http::fake`, daemon faked with an in-memory `FakeServerFiles`).

Decisions / things I could not verify (no network to Modrinth or the SDLink
docs from this sandbox):
- **Modrinth project slug** defaults to `sdlink`, and the **config path** to
  `config/simple-discord-link.toml` (what HANDOFF says). Both are editable under
  *Advanced* on the Cord admin page, so if either is wrong it's a settings fix,
  not a code change. Worth checking against the SDLink docs before turning it on.
- **Relay System**: the template has no relay section, so SDLink keeps its
  default (off). I didn't add one because I couldn't confirm its key names, and a
  wrong section could make SDLink rewrite the file.
- Only mod loaders are supported (HANDOFF says "drop it in /mods"); Paper/Spigot
  servers get "Cord needs a Fabric, Quilt, Forge or NeoForge server."
- If `/mods` already has an SDLink jar that Cord didn't put there (e.g. from the
  modpack), Cord refuses with a clear message instead of adding a second copy.
- Subusers can't manage Cord (owner/admin only), same as the box endpoint.
- Turning the extension off hides the box and API but doesn't strip the mod from
  servers that have it; owners/admins turn it off per server first.

Checks: `pnpm build` OK; `tsc` no new errors; PHPUnit 740 tests, same 5 known
failures as the baseline.

## Phase 5: Auto-optimize — done

Settings: **Admin → Extensions → Auto-optimize → Settings** (`/admin/dacatz/optimize`),
stored under `settings::dacatz:optimize:*`. Per server: **Settings page →
"Auto-optimize"** box (owner or admin): on/off, run again, undo, and what was
added/skipped and why. A rollback notice also shows on the **console page**.

- **When it runs**: `Server::created` (registered by the provider) queues new
  servers when the extension allows the owner's plan and "On for new servers" is
  ticked (default on). `dacatz:auto-optimize` (every minute) starts the work only
  once the server has finished installing, isn't suspended, and has no pending/
  running `ServerOperation` (so a modpack install finishes first). After every
  modpack install, a one-line hook in `InstallModpackJob` (`Dacatz\Hooks::
  modpackInstalled`) queues it again, since the install wipes the files. The same
  hook also re-installs Cord on that server if it was on, for the same reason.
- **Mods** (Fabric/Quilt use the `fabric` list, Forge/NeoForge the `forge` list;
  admin-editable JSON, Modrinth slugs; defaults: Lithium, FerriteCore, ModernFix,
  Krypton, C2ME, ScalableLux, Chunky / FerriteCore, ModernFix, Lithium, Canary,
  Chunky). For each: newest release (else beta) for the loader + Minecraft version
  from `cdn.modrinth.com`. Skipped when: the pack already has it (jar name
  match), a `skip_if` mod is present (e.g. Lithium vs Canary), it's client-side
  only, there's no build, Modrinth lists it as **incompatible** with something
  installed, or it **requires** something not installed. All reasons are shown
  to the owner.
- **Paper/Spigot/Purpur**: no mods. `spigot.yml` entity activation ranges and
  merge radius, `config/paper-world-defaults.yml` despawn ranges, explosion
  optimisation, entity collisions and spawner tick rate. Other keys are kept.
  Files that don't exist yet are tuned after the first successful start. Chunky
  is added as a plugin when pregen is on.
- **JVM**: when the startup command begins with `java`, the egg's `-Xms/-Xmx/-XX`
  flags are replaced by Aikar's flags with `-Xms = -Xmx = memory − 15%` (at least
  384 MB, at most 1.5 GB kept back; servers under 1 GB or with unlimited memory are
  left alone). The original startup is kept for rollback/undo.
- **simulation-distance** in `server.properties` from the CPU limit (≤1 core 5,
  ≤2 6, ≤3 7, ≤4 8, ≤6 9, else 10; unlimited CPU left alone). view-distance is
  never touched.
- **Chunky pregen**: `chunky radius <r>` + `chunky start` sent once the first boot
  succeeds (default radius 1000 blocks, 0 = off).
- **First-boot safety net** (`AutoOptimizer::watch`, every minute): the boot
  counts as good once Wings reports `running` for 60 s. It counts as a crash if
  the server goes offline before that and there's a new `crash-reports/crash-*.txt`
  or `logs/latest.log` has no "Stopping server" line, or if it sits in `starting`
  for 15 minutes (then it's killed). On a crash the added mods are deleted, the
  original startup restored, and the owner gets the notice. Not crashes: the
  first-start EULA stop, a clean stop, and stop/kill sent through the panel
  (StartGuard now has a `listen()` hook for that). It never retries by itself.
- Undo removes the added mods/plugins and restores the startup command; config
  tweaks (simulation distance, Paper values) are left, as they're harmless.
- Tests: `tests/Integration/Dacatz/OptimizeTest.php` (13 tests).

Decisions:
- Ran "after creation" as "after the install finishes" (files don't exist before).
- Rollback also restores the JVM flags, since a bad heap size can crash a boot as
  well as a bad mod.
- If the server is running when auto-optimize runs (manual "Run again"), it is
  restarted so the watched first boot happens straight away; otherwise it's left
  offline.
- "Already has it" is a file-name match (normalised slug/title against jar names).
  Hash lookups would need every jar downloaded; names are good enough for packs
  from Modrinth/CurseForge, and the reasons list makes any miss visible.
- Couldn't reach Modrinth from the sandbox: the default slugs are from memory, and
  the list is editable in the admin page.

Checks: `pnpm build` OK; `tsc` no new errors; PHPUnit 753 tests, same 5 known
failures as the baseline.

## Phase 6: Auto-sleep — done

Settings: **Admin → Extensions → Auto-sleep → Settings** (`/admin/dacatz/sleep`),
stored under `settings::dacatz:sleep:*`. Per plan: **user page → Server plan →
"Auto-sleep after (minutes)"** (new `user_plans.sleep_minutes`, shown while the
extension is on). Per server: **Settings page → "Auto-sleep"** box (owner or
admin): follow my plan / sleep when nobody is online / never, plus minutes.

- `dacatz:auto-sleep` runs every minute. For each Minecraft Java server whose
  plan sets a time, or that opted in, or that is marked asleep: if Wings says
  it's `running` (and has been up 2+ minutes), count players with the Players
  feature's `ServerQuery`/`PlayerTarget` (UDP Query when enabled, else server
  list ping). Once it has had 0 players for its time, the panel sends `stop`.
  If the count can't be read, the timer resets: no server is stopped on a guess.
- Which time applies: the server's own choice, else the plan's minutes, else the
  admin default (30) when a server opts in without a plan time. Owners can't go
  below the admin minimum (5).
- **Frees concurrent quota**: a sleeping server is simply stopped, so Phase 2's
  concurrent check and Phase 3's box guard no longer count it. (Allocated plans
  count every server whether it runs or not; that's what allocated means.)
- **Waking**: the normal Start button (any start through the panel clears the
  "asleep" flag via the StartGuard listener; a start the monitor sees from
  anywhere else, e.g. the websocket, clears it too). **From Wisard**: when a server
  falls asleep the owner gets a DM with a **"Wake it"** link (admin toggle, on by
  default; optional copy to the staff feed). The link is a Laravel signed URL to
  `/auth/dacatz/wake/{uuid}`, valid 7 days, that only starts that one server
  (through the same plan/box checks), with a confirm button, no login needed.
- Console page shows "This server is asleep… press Start" while it's asleep.
- Activity log: `server:sleep.slept|woken|updated`.
- Tests: `tests/Integration/Dacatz/SleepTest.php` (8 tests).

Decisions:
- Wisard has no inbound Discord commands (it only posts through the REST API),
  so "wake from Wisard" is the signed link in its DM rather than a slash
  command. A slash command would need a public interactions endpoint and the
  app's public key; the link works on any host with no Discord-side setup. Discord
  only shows link buttons for `https` panel URLs.
- The link page sits under `/auth/...` because the SPA's catch-all route claims
  every other unknown path.
- Only Minecraft Java game servers (the ones the Players feature supports) can
  sleep; proxies and other games are never stopped.

Checks: `pnpm build` OK; `tsc` no new errors; PHPUnit 761 tests, same 5 known
failures as the baseline; the three new migrations roll back and re-apply.

## Summary

All six phases are implemented on `dacatz-features`, one commit each. Nothing is
pushed or deployed. Every addition has its own switch on the Extensions page
(all off on a fresh install), and the new settings pages are linked from there.
Things to check by hand before turning them on in production, since this
sandbox couldn't reach Modrinth or Discord:

1. Cord: the SDLink Modrinth slug (`sdlink`) and config path
   (`config/simple-discord-link.toml`); both editable under Cord → Advanced.
2. Auto-optimize: the default mod slugs on Modrinth (editable JSON).
3. Run `php artisan migrate` (5 new migrations, all `2026_12_12_*`), and make sure
   the scheduler and queue worker are running (box monitor, auto-optimize and
   auto-sleep are scheduled every minute; Cord and auto-optimize use the
   `standard` queue).

# Round 2 (HANDOFF-2.md)

`dacatz-features` was merged into `dacatz` (a merge commit: `dacatz` had two new
upload commits, so it couldn't fast-forward) and pushed. Work continues on `dacatz`.

## Part A: hotfixes from the live server — done

1. Admin checkboxes now show their tick: the 10 checkboxes on the box-guard,
   cord, optimize and sleep pages use the theme's pattern,
   `<div class="checkbox checkbox-primary"><input id="dz_NAME"><label for="dz_NAME">`,
   with the hidden `value="0"` inputs kept in front. (The per-node "panel runs
   here" checkbox in the box-guard table has no `.checkbox` wrapper, so it already
   showed a plain tick; left as is.)
2. Server Settings cards no longer get clipped: the column is
   `w-full flex flex-col gap-8 *:shrink-0`.

## Part B: wake on join ("doorbell") — done

Feature flag `doorbell` (Extensions; off by default, per-plan). The Extensions
save refuses to turn it on while Auto-sleep is off (it stays off and a warning is
flashed), and every check also requires Auto-sleep for the server's owner.

### Daemon: `dacatz-doorbell/` (Go, stdlib only)

- `protocol.go`: VarInt/String, packet framing (length capped at 4096), handshake,
  Login Start (name must be 1–16 of `[A-Za-z0-9_]`), status JSON, pong, login
  Disconnect.
- `doorbell.go`: one listener per sleeping server. `Sync` binds new servers, drops
  removed ones, rebinds on an address change and updates MOTDs. A status ping
  answers with the panel's MOTD, version "Sleeping", the client's own protocol
  number and 0/0 players, then answers the ping. **It never calls the panel.** A login
  (or a 1.20.5+ transfer) reads the name, **closes the listener first**, then
  calls the panel's wake, then sends the Disconnect ("Waking up, rejoin in about a
  minute", or the panel's reason) and closes. A legacy `0xFE` ping, a malformed
  packet, or an oversized one gets the connection closed with no reply. Every
  connection has a 5 s deadline.
- After a release (by the panel or by a join) the port stays free for 3 minutes even
  if the panel still lists the server, so a starting server can bind it. If the
  wake is refused or the panel can't be reached, the port is taken back straight away.
- `api.go`: local API with `POST /release {uuid}` (synchronous: the socket is closed
  before it answers) and `GET /health`. Auth is a Bearer "release key" the panel
  sends with every poll, so a key reset reaches the daemon within one poll; until it
  has one it answers 503. Bodies are capped at 4 KB. TLS is optional (`tls_cert`/`tls_key`).
- `panel.go`, `main.go`: polls `GET /api/remote/dacatz/doorbell/servers` every 12 s
  (configurable, at least 5), reporting ports held, API port, scheme and version. A
  panel outage keeps the current listeners. **A 401/403 drops every listener**,
  because a reset or removed token means the panel can no longer release them.
  Graceful shutdown on SIGTERM.
- Config: `/etc/dacatz-doorbell/config.json` (`panel_url`, `token`, `api_host` =
  0.0.0.0, `api_port` = 8091, `poll_seconds` = 12).
- Systemd unit: `dacatz-doorbell.service`. It runs as a `dacatz-doorbell` system
  user with `ProtectSystem=strict`, `MemoryMax=64M`, and `CAP_NET_BIND_SERVICE` for
  low ports.
- `make build` produces static binaries (`CGO_ENABLED=0`, `-s -w`, about 6.5 MB) for
  linux amd64 and arm64 into `storage/app/dacatz/doorbell/`, which is gitignored, so
  binaries are never committed. `make test` runs the race-enabled tests.
- Tests: `protocol_test.go` covers VarInt known values and limits, String round
  trips and limits, handshake, Login Start, status response JSON, pong and login
  Disconnect framing. `doorbell_test.go` runs over loopback:
  - a status ping never wakes the server;
  - a login frees the port before the wake call;
  - a refused wake or a panel outage kicks the player and rebinds the port;
  - junk and legacy pings are ignored;
  - sync adds, removes and updates servers, and skips busy ports;
  - the release API covers auth, the 503 state and the freed port;
  - the hold expires;
  - the panel client and config loading.

  Both `go test -race` and `go vet` pass.

### Panel

- Migration `000006`:
  - creates `dacatz_doorbell_nodes`: node_id, token_hash (sha256), release_key
    (encrypted cast), api_port, api_scheme, version, ports_held, last_ip,
    last_seen_at;
  - adds `wake_on_join`, `doorbell_listed_at`, `last_join_wake_at`,
    `join_attempts` (json) and `doorbell_paused_until` to `dacatz_sleep_servers`;
  - adds `user_plans.wake_on_join` (null = admin default);
  - seeds the disabled `doorbell` extension row.

  It rolls back cleanly.
- **Node API** at `/api/remote/dacatz/doorbell/*`, with its own middleware stack:
  `throttle:120,1`, then a Bearer token looked up by sha256, never Wings' token.
  - `GET servers` lists sleeping servers on that node that the doorbell covers
    (uuid, allocation ip/port, MOTD), plus the release key. It also stamps
    `doorbell_listed_at` on each listed row.
  - `POST wake {uuid, player}` returns `{ok, message}`.
  - `GET download/{amd64|arm64}` serves the binary to the install command.
- **Coverage** (`Doorbell::covers`) requires all of these:
  - the `sleeping` flag, which only auto-sleep sets, so a server stopped by hand
    isn't covered;
  - the server isn't suspended;
  - doorbell and auto-sleep are both allowed for the owner;
  - wake on join resolves to on: the server's choice, else the plan's, else the
    admin default (on);
  - wake on join isn't paused.
- **Wake** goes through the guarded power repository, so plan limit mode and box
  guard both apply. A refusal's message is flattened to one line of at most 200
  characters and becomes the kick text. On success:
  - `sleeping` is cleared and `last_join_wake_at` is set;
  - activity `server:sleep.woken` is logged with `via: join` and the player;
  - if the setting is on (default off), Wisard DMs the owner "**Server** woke up
    because **Player** joined."
- **Abuse limits:**
  - one wake per server per 2 minutes;
  - every attempt is recorded (rate-limited ones too). A 6th attempt within 10
    minutes pauses wake on join for an hour, logs `server:sleep.doorbell-paused`
    and posts to the staff feed;
  - SleepMonitor clears the attempts once it sees players online, which means
    they showed up.
  - The admin page lists paused servers with a "Resume now" button.
- **Port-race rule:** `DoorbellRelease` is a `GuardsStarts` start check, registered
  last (after the plan check and BoxGuard), so the port is only freed once the start
  is allowed.
  - It applies to any server the panel listed to a daemon in the last 5 minutes,
    whatever has changed since: the owner switching wake on join off, for example,
    doesn't skip the release.
  - It POSTs `/release` to `{scheme}://{node internal fqdn}:{api_port}` with a 4 s
    timeout, then clears `doorbell_listed_at`.
  - If the daemon is unreachable or refuses, it logs a warning and the start goes
    ahead.
  - `guards()` is true for those servers, so the websocket token drops
    `control.start`/`restart`. Console starts then use the power endpoint, which
    runs the check. Panel Start, the Wisard wake link, the API, schedules and the
    console all pass through it.
  - The wake path skips the call, because the daemon has already freed the port.
- **Owners:** a "Wake when someone joins" checkbox in the Auto-sleep card (shown
  unless the mode is "Never sleep"), with the Java-only and kick-once notes and a
  "paused until" line. The checkbox is only sent when changed, so the plan default
  keeps applying otherwise. The client sleep API gained a `doorbell` block, which
  is null when the feature isn't available.
- **Admins:**
  - Admin → Auto-sleep → **Wake on join** (`/admin/dacatz/sleep/doorbell`, also
    linked from the Extensions row and the Auto-sleep page) has:
    - settings: MOTD (default "💤 Sleeping, join to wake"), on by default, DM the
      owner on join, and the API port used in install commands;
    - the known-limits help text;
    - a per-node table: status (online / offline / waiting / not installed), last
      seen, ports held, version and API port;
    - per-node **Set up / Reset token** and **Remove** buttons.
  - Reset shows a copy-paste install command once. It downloads the binary for the
    node's architecture with the node token, writes the config, creates the system
    user, installs the unit and enables it. The page warns when a binary hasn't
    been built on the panel yet.
  - Plan default: a "Wake when someone joins" field on the user's plan form
    (Admin default / On / Off), shown while doorbell is on and saved only when
    present.
- Tests: `tests/Integration/Dacatz/DoorbellTest.php`, 11 tests:
  - poll coverage and token handling;
  - an empty list when the feature or auto-sleep is off, or when the plan scope
    excludes the owner;
  - wake, DM and no redundant release;
  - a refused start becoming the kick message;
  - the cooldown and abuse pause;
  - players clearing attempts;
  - Start button → release with the key, plus websocket permissions;
  - the daemon being down still lets the server start;
  - the owner toggle and the plan/admin defaults;
  - the admin page, token reset, install command, download and the Extensions rule;
  - the plan form field.

### Decisions

- The daemon gets its release key from the panel on each poll, instead of a
  second secret in its config. A token reset rotates both, and the old daemon
  drops its ports on the next 401.
- A wake attempt that hits the 2-minute cooldown is refused and counted. That way
  a broken start (the server crashes at boot) can't loop, and it trips the pause.
- No admin "status" endpoint pulls from daemons. The table uses what each daemon
  reports on its poll, so the panel never needs to reach the daemon except for
  `/release`.
- The panel → node `/release` call needs the daemon's API port open to the panel,
  like Wings' port. The install box says so.

### Not done / limits

- Bedrock/Geyser (UDP) isn't handled. It's listed in the admin help and the
  owner card.
- Binaries aren't built or shipped by the panel's build. Run `make build` in
  `dacatz-doorbell/` (it needs Go 1.22+) or drop release builds into
  `storage/app/dacatz/doorbell/`.

# Round 3 (TESTING.md + HANDOFF-3.md)

Work on `dacatz`. Order: build the harness, run it against round 2 and fix what
failed, do HANDOFF-3, then rerun everything (results in **Test run** at the end).

## Test harness: `tests/e2e/`

Never points at the real panel: everything runs in a throwaway docker stack on
the test machine. See `tests/e2e/README.md`.

- `run.sh up|ui|game|report|down|all`.
- **Stack** (`compose.yaml`, `panel.Dockerfile`, `env.template`): the panel built
  from this checkout, MariaDB 10.5, Redis, a queue worker and the scheduler. Wings
  is the official v1.13.6 release binary, configured by `stack/wings-config.py`;
  the doorbell is built from `dacatz-doorbell/`.
- **Seed** (`stack/seed.php`): an admin, a player on an *allocated* plan and a
  player on a *concurrent* plan (2.5 GB); one location/node; Fabric and Paper
  eggs; three servers (Fabric 1.21.11, Paper 1.21.11, a spare Paper server for the
  concurrent limit); API keys; every Dacatz extension on. `stack/stage-servers.sh`
  installs the same builds production runs (Fabric loader 0.20.1 / MC 1.21.11,
  Paper 1.21.11) and caches the jars.
- **UI** (`ui/run.js`, `ui/pages.js`, `ui/checks.js`): Playwright over seven
  devices (iPhone SE, iPhone 15 Pro, Pixel 7, iPad Mini, laptop 1366×768, desktop
  1920×1080, ultrawide 2560×1080) and eleven pages (login, dashboard, server create
  with the version picker, console, server Settings, admin Extensions, Box guard,
  Cord, Auto-optimize, Auto-sleep, Wake on join). Every run takes a full-page
  screenshot (`tests/e2e/screenshots/<device>/<page>.png`, gitignored) and checks:
  horizontal overflow, clipped content, text under 12 px on phones/tablets, tap
  targets under 32 px on touch devices, and console errors / failed requests.
  The admin pages also click every checkbox: the tick must visibly change (a pixel
  diff of the box) and the value must survive Save + reload.
- **Game** (`game/run.js`, `stack/probe.php`): mineflayer and minecraft-protocol
  against the real servers through Wings, plus a small probe that reads and sets
  Dacatz state inside the panel container. The checks are listed in **Test run**.
- `report.js` writes `.runtime/results/report.md` from the UI and game JSON.

## Round-2 bugs the harness found (fixed)

1. **Auto-optimize missed fast crashes.** The boot clock only started on a
   scheduler tick, so a server that crashed between two ticks was never rolled
   back. `AutoOptimizer::signalSent()` now starts the clock on the start signal
   itself (and compares the signal case-insensitively).
2. **Starts refused right after a stop.** Node states are cached for 10 s, so a
   plan check right after a stop still counted the stopped server.
   `StartGuard::beforeSignal` now asks `ServerStates` for fresh states (for every
   node, since a user's servers can be on several) before start/restart checks.
3. **The doorbell didn't come back after a quick re-sleep.** The 3-minute hold
   after a release also blocked a server that went back to sleep within those
   3 minutes. The panel now sends `slept_at` with each server and the daemon drops
   the hold when it sees a newer sleep (`TestNewSleepEndsTheHoldEarly`).
4. **Wake-on-join shown when the server won't sleep.** The Auto-sleep card now
   shows the minutes and the wake checkbox only when the server will actually sleep.
5. **Settings cards still clipped on phones.** `TitledGreyBox` gave its body
   `h-full`, which subtracted the title height; now `w-full` only.
6. **Cord didn't install SDLink's library mods.** SDLink 3.4.5 requires Fabric API
   and CraterLib; without them Fabric refuses to boot. (Found on the rerun, once
   Cord picked the right 1.21.11 build.) `ModPicker::requirements()` now walks a
   build's required dependencies on Modrinth, and `CordInstaller` pulls the
   missing ones into `/mods` before SDLink, or fails with "Simple Discord Link
   needs CraterLib, which has no build for Fabric 1.21.11 yet." Libraries stay when
   Cord is turned off, because other mods may come to depend on them; only the
   SDLink jar and its config are removed.
7. **Version detection used the upstream "latest" (26.4)** instead of what the
   server runs (1.21.11), so Cord and auto-optimize picked the wrong builds. Fixed
   by HANDOFF-3 A below.
8. Mobile fixes from the screenshots: padding on page blocks and cards, Dialog
   scrolling and a bigger close button, bottom nav and plan dialog labels at 12 px,
   bigger sidebar/row/login/notice/tab tap targets, range and number inputs at
   32 px, the console input bar, and a shared admin stylesheet
   (`resources/views/dacatz/admin/partials/mobile.blade.php`) that makes AdminLTE
   tables scroll, raises small inputs and checkbox rows to 32 px+ on touch screens
   and keeps `code` at 12 px+. The per-node checkbox on Box guard uses the themed
   pattern too.

## HANDOFF-3 A: real version detection — done

- `app/Dacatz/Minecraft/VersionDetector.php` is the one detector. In order:
  1. `logs/latest.log`, first 200 lines, "Starting minecraft server version X";
  2. loader files: Paper/Purpur `version_history.json` "(MC: X)" and
     `cache/mojang_X.jar`; Forge/NeoForge `libraries/net/minecraft/server/X`;
     Fabric/Quilt `.fabric/server/` or `.quilt/server/`, `versions/X`, and
     `version.json` inside the jar named by `fabric-server-launcher.properties`
     (read with ZipArchive, jars up to 96 MB);
  3. the egg variable (`MINECRAFT_VERSION`, `MC_VERSION`, `VANILLA_VERSION`,
     `VERSION`) if it holds a real version;
  4. otherwise the loader's current latest, marked **guessed**.

  Files older than the last install (minus 15 minutes) are ignored, so a reinstall
  to another version doesn't read the old log. Results carry `source` and
  `detail` (which file).
- **Cache:** per server, keyed on a generation counter plus the variable value and
  loader; 6 h for confident results, 5 min for guesses. `forget()` bumps the
  generation; it's called when an install finishes, after a modpack install and
  when the version is changed in Settings. Changing the variable by hand changes
  the key, so that invalidates too.
- **Used everywhere:** `ServerTarget::minecraft()` now goes through the detector,
  so Cord, auto-optimize and the installer quick-install buttons (which now prefer
  the detected version when picking a build) all agree.
- **Pin on install:** `Hooks::installFinished` (called from Wings' install-status
  callback) dispatches `PinMinecraftVersionJob` after a successful install. If the
  variable is `latest`, it's replaced with the loader's current latest release, the
  same thing the install script just fetched. It deliberately doesn't read files:
  right after a reinstall the old log is still there. Logged as
  `server:minecraft.pinned`.
- **Messages:** Cord says "No Simple Discord Link build for Fabric 1.21.11 yet."
  and, when the version can't be told, to start the server once or set the version
  in Settings. Auto-optimize gives the same advice, and its skip reasons name the
  version ("no build for Fabric 1.21.11").
- The Settings card shows "Runs Minecraft X" with where it was read from, and an
  amber "Version guessed" warning when it fell back to latest.

## HANDOFF-3 B: version picker — done

Feature flag `minecraft_versions` ("Minecraft version picker", per plan). Migration
`2026_12_13_000007` adds it **on, for everyone**, so existing installs get it.

- `app/Dacatz/Minecraft/MinecraftVersions.php`: version lists per loader. Paper
  (and Spigot/Bukkit eggs) from the PaperMC fill API, Purpur from its API, Fabric
  and Quilt from their meta (stable → release), Forge and NeoForge from their
  maven metadata (NeoForge's `21.x` and year-based `26.x` numbering both mapped),
  anything else from Modrinth `/tag/game_version`. Releases only unless snapshots
  are asked for. Cached an hour per source; failures aren't cached.
- **Create:** after picking an egg in the self-service dialog, a "Minecraft
  version" select appears (eggs with a loader or the eula feature and an editable
  version variable). "Latest (X right now)" is the default and is pinned when the
  install finishes; a "Show snapshots and pre-releases" toggle loads the full list.
  The panel checks the version against the list (422 "Minecraft X is not available
  for Fabric.") and only writes variables the egg has.
- **Settings:** a "Minecraft version" card with the same select. Saving sets the
  variable (needs `startup.update`); "Reinstall now to switch to it" (needs
  `settings.reinstall`) reinstalls straight away, with a warning that worlds from a
  newer version may not load. A downgrade asks for confirmation in the browser, and
  the API refuses it with 409 unless `confirm_downgrade` is sent. Locked variables
  show the version read-only.
- API: `GET /api/client/plan/minecraft-versions?egg=&snapshots=`,
  `GET|PUT /api/client/servers/{id}/dacatz/minecraft`,
  `GET /api/client/servers/{id}/dacatz/minecraft/versions`.
- Tests: `tests/Integration/Dacatz/MinecraftVersionTest.php` (11 tests): log beats
  latest; loader files; `version.json` in the jar; variable vs guessed through the
  client API; caching until forgotten; pin on install (stale log ignored, real
  versions, failed installs and the flag off left alone); the Cord message; list
  filtering, caching and the Forge/NeoForge mapping; the picker with the downgrade
  409, confirm and reinstall; the flag, permission and locked variable; self-service
  create with a version. Also `OptimizeTest::testCrashBetweenTwoTicksIsStillCaught`
  and `PlanLimitModesTest::testStartChecksReadFreshStatesFromTheNode` for the
  round-2 fixes.

# Test run

Harness: `tests/e2e/` (see above). The full report from the last run is written
to `tests/e2e/.runtime/results/report.md`; screenshots go to
`tests/e2e/screenshots/` (both gitignored).

## First run: round 2 as it was on `dacatz`

**In game: 3 of 12 passed.**

| check | result | cause |
|---|---|---|
| version.fabric / version.paper | FAIL | detected 26.4 (upstream "latest"), the servers run 1.21.11 |
| optimize.run | FAIL | optimized for 26.4; the 26.4 Lithium crashed the server in 3 s |
| optimize.rollback | FAIL | the crash landed between two scheduler ticks, so no rollback |
| sleep.stop | FAIL | slept fine, but the spare server's start was refused: the stale 10 s state cache still counted the stopped server |
| limits.concurrent | pass | panel 409 and doorbell kick, same message |
| doorbell.ping | pass | |
| doorbell.wake | pass | |
| doorbell.ratelimit | FAIL | the doorbell's 3-minute hold kept it off the port after a quick re-sleep |
| doorbell.release | FAIL | same hold: there was no doorbell listening to release |
| limits.box | FAIL | panel refused correctly; the doorbell kick couldn't be tested (same hold) |
| cord.install | FAIL | "no build for Fabric on Minecraft 26.4" |

**UI: 44 of 77 page runs had findings; all 12 checkbox runs passed** (after fixing a
false negative in the harness: the styled tick is drawn outside the label box).
Desktop sizes (laptop, desktop, ultrawide) were clean apart from the Settings
clipping. Phones and the iPad Mini had:

- Settings cards cut off at the bottom (all phones): `TitledGreyBox` `h-full`.
- Text under 12 px: bottom nav labels, plan dialog labels, AdminLTE `.small`,
  `<small>` and `code` (11–11.9 px).
- Tap targets under 32 px: sidebar and server row buttons, the login "Forgot
  password" link, the optimize notice's Dismiss, tabs, the plan dialog's range
  sliders (8 px) and number inputs (30 px), the console input (20 px), the Settings
  radios and checkboxes, every admin checkbox row (20 px), `input-sm`/`select-sm`
  (30 px), the bare per-node checkbox on Box guard, and the Extensions page names.
- Admin tables cut descriptions off on phones (`.table-responsive` stops wrapping).
- Dialogs taller than the screen couldn't be scrolled on the iPhone SE.

All of these were fixed (see "Round-2 bugs the harness found"). Two harness rules
were tuned rather than the app: text labels that only focus an input aren't tap
targets, and a 32 px button measured as 31.9 px passes.

## Final run: round 2 fixes + HANDOFF-3, on a freshly seeded stack

**In game: 12 of 12 passed.** (Fabric 1.21.11 and Paper 1.21.11, egg variable
"latest", as in production.)

| check | result | what it showed |
|---|---|---|
| version.fabric | pass | 1.21.11 from `.fabric/server/` (not guessed) |
| version.paper | pass | 1.21.11 from `cache/mojang_1.21.11.jar`, and from the log once started |
| optimize.run | pass | 5 mods for 1.21.11 (Lithium, FerriteCore, Krypton, C2ME, ScalableLux; ModernFix has no 1.21.11 build, Chunky needs Fabric API); boots, bot joins, marked done |
| optimize.rollback | pass | a broken jar crashed the first start; the 5 mods were removed and the notice shows in the client API |
| sleep.stop | pass | stopped and marked sleeping 185 s after the bot left (1-minute setting); the spare server then started on the freed quota |
| limits.concurrent | pass | panel 409 and doorbell kick: "Stop something first: your running servers use 2 GB of your 2.5 GB RAM, and this server needs 2 GB to start it." |
| doorbell.ping | pass | MOTD "💤 Sleeping, join to wake", version "Sleeping"; stays offline |
| doorbell.wake | pass | kick "Waking up, rejoin in about a minute"; server starts; bot rejoins; no bind failure |
| doorbell.ratelimit | pass | second join within 2 minutes: "It was woken a moment ago. Give it a minute, then rejoin."; stays offline |
| doorbell.release | pass | panel Start while the doorbell held the port: clean start, bot joins |
| limits.box | pass | panel 409 and doorbell kick: "The machine this server runs on (e2e-node) only has 0.93 GB RAM free, and it needs 2 GB to start it. …" |
| cord.install | pass | SDLink 3.4.5 Universal for Fabric 1.21.11, plus CraterLib and Fabric API; config from the template; the mod loads and the server finishes starting; turning Cord off removes the jar |

**UI: 77 of 77 page runs and 12 of 12 checkbox runs passed**, on all seven devices
(iPhone SE, iPhone 15 Pro, Pixel 7, iPad Mini, laptop 1366×768, desktop 1920×1080,
ultrawide 2560×1080) and all eleven pages, including the version picker in the
create dialog and the Minecraft version card in Settings. Every admin checkbox
shows its tick, saves, survives a reload and can be put back.

Found and fixed during the reruns, besides round 2's bugs: Cord didn't install
SDLink's library mods (see above); the Extensions page names were 20 px tap
targets; the version card didn't say that "latest" means a reinstall moves the
server to the newest release. Harness fixes: power goes to `/servers/wings/{id}`,
a crashing start fails fast instead of waiting 4 minutes, checkboxes are found by
id/name (a one-shot "clear token" box disappears after Save), and staged server
files get fresh timestamps.

The test machine rebooted once during the reruns; the stack was brought back with
`run.sh up` (a fresh database), and this final run was made on that fresh stack.

## Other checks

- PHPUnit, full suite: 787 tests, 5 failures, the same 5 known ones as before
  this round (`CreateServerSubuserTest` ×4: the fork removed creating accounts by
  email; `FqdnTest::testResolvableDomainPasses`: no DNS in the sandbox).
  `tests/Integration/Dacatz`: 93 tests, all pass.
- `tsc --noEmit`: no new errors against the baseline. Prettier: new and changed
  files are clean (`ServerRow.tsx` was already unformatted upstream).
- `pnpm build`: OK. `dacatz-doorbell`: `go vet` and `go test -race` pass.

## What couldn't be tested, and why

- **Real iPhone Safari.** WebKit can't be downloaded in this sandbox (blocked
  host), so the iPhone SE and iPhone 15 Pro profiles ran on Chromium with the
  iPhone viewport, scale, touch and user agent. Layout and sizes are covered;
  WebKit-only rendering quirks aren't. `ui/run.js` uses WebKit automatically
  where it's installed.
- **Discord.** No bot token or reachable Discord here. Cord was checked up to
  "right build, libraries and config in place, mod loads, server finishes
  starting", with a placeholder token, as TESTING.md asks. Wisard DMs (sleep,
  doorbell, box alerts) were not exercised end to end.
- **IPv6.** The sandbox kernel has none, so Wings runs on an IPv4-only bridge and
  the doorbell was only tested on IPv4.
- **Exact auto-sleep timing.** With a 1-minute timeout the server stopped
  185–216 s after the last player left: the monitor runs once a minute and
  needs two empty readings, plus the stop itself. Expected, but slower than the
  setting suggests.
- **Online-mode logins.** mineflayer joined with offline auth (servers run
  `online-mode=false`); the doorbell reads the name from Login Start the same way
  either way.
- **Forge, NeoForge, Quilt, Purpur servers.** Only Fabric and Paper were run
  (TESTING.md's scope and the VM budget). Their version detection and lists are
  covered by PHPUnit with recorded API responses.
- **Pin on install with a real install script.** The test servers are staged
  from cached jars instead of running the egg install (no downloads inside Wings
  containers here). Pinning is covered by PHPUnit; the stage step resets the
  variable to "latest" to match production's existing servers.
