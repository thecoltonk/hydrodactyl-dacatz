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
