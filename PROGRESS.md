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
