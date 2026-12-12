# hydrodactyl-dacatz: next round of features

Handoff for Claude Code. Read this whole file, then read the existing code before writing any. Work in phases, in order, and stop for review after each one.

## Context

- **Repo:** `hydrodactyl-dacatz`, a public fork of Hydrodactyl (Blueprint's Pterodactyl fork). It runs Da Catz Hosting, Omar's Minecraft hosting.
- **Deploy:** Debian 12 VPS. The panel runs in Docker (compose project at `/opt/hydrodactyl`, self-built image `hydrodactyl-players`, ports 80/443, `mariadb:10.5` + `redis`). There's no PHP on the host, so PHP changes ship by rebuilding the image (`docker compose build --pull`). Wings runs on the host, not in Docker.
- **Already in the fork:** Minecraft player manager (inventory viewing), Modrinth-only modpack installer (fresh install: wipe + switch to the pack's loader egg), per-user resource plans, Wisard (the "Da Catz Hosting Server Wizard" Discord bot for panel notifications), email removed, Da Catz-branded login.
- **Players:** almost all in Egypt.
- **Omar:** admin, loves self-service and the GUI, makes lots of servers, gives modded servers about 12 GB RAM each, cranks render distance.

## Ground rules

- Everything stays free: no paid addons.
- **Every addition is toggleable.** Other hosts may use this fork, so nothing (Cord especially) gets forced on paying users.
- No secrets in the repo, including encrypted tokens.
- Keep additions isolated (their own namespaces, folders and migrations) so merging from upstream Hydrodactyl stays easy.
- Check how Hydrodactyl already does something (node over-allocation, server limits, the settings table, frontend routes) before building a parallel version.

## Phase 1: Feature flags ("Extensions" admin page)

- An admin page with one switch per addition: player manager, modpack installer, resource plans, Cord, Wisard, box guard and monitoring, auto-optimize, auto-sleep.
- Per-plan access, so a feature can be on for one plan (Omar's) and hidden for others.
- A disabled feature hides its nav tab **and** its API routes return 404. Enforce it in middleware, not only in the UI.
- Fresh installs of the fork default to everything off. Migrate the existing Da Catz install with its current features turned on.

## Phase 2: Plan limit modes

Admins pick a mode for each plan:

- **Allocated:** the classic one. The total limits of all of a user's servers must fit the plan.
- **Concurrent:** unlimited servers. Starting a server checks that the RAM/CPU of everything already running plus the new server fits the plan. If not, the start is refused with "stop something first."
- Disk always counts allocated, in both modes.
- Enforce on create, resize and start. Applies to admins' own plans too.

## Phase 3: Box guard and monitoring

- **Allocation guard:** on create, resize and start, check the node's real capacity, not just plans. Stock Ptero checks only RAM and disk through node over-allocation, so add CPU.
  - **RAM:** hard cap at physical RAM minus a configurable reserve for OS, Wings and panel (default about 3 GB). No RAM overcommit, because the JVM holds its whole heap and overcommitting gets servers OOM-killed.
  - **CPU:** overcommit allowed, with an admin-configurable ratio (default 3x). CPU limits are caps, not reservations.
  - In concurrent mode, count running servers against the node. In allocated mode, count all servers.
- The create/resize screens show how much of the box is left.
- **Live monitoring:** aggregate Wings stats for every server on the node and track host CPU, RAM and steal time. Wisard posts to Discord when the box stays hot or one server is maxed out for N minutes. Thresholds are configurable.

## Phase 4: Cord (Minecraft ↔ Discord tab)

- Bridges with **Simple Discord Link (SDLink)**, using its Universal jar from Modrinth. The Discord bot app is "down."
- The template is `simple-discord-link.toml.tmpl` (Omar's working config with placeholders). Put it under the fork's resources. It goes on the server as `config/simple-discord-link.toml`. Check the exact path against the SDLink docs.
- Placeholders:
  - `{{CORD_BOT_TOKEN}}`: plain token, stored encrypted in panel admin settings. SDLink encrypts it in the file on first load.
  - `{{CORD_CHAT_CHANNEL_ID}}`: admin default (Omar's channel), with a per-server override.
  - `{{CORD_SERVER_NAME}}`: admin default "Da Catz", with a per-server override.
  - `{{CORD_STATUS_INTERVAL}}` / `{{CORD_TOPIC_UPDATES}}`: `30` / `true` on the **primary** server only, `0` / `false` everywhere else. Every server shares one bot token, so otherwise they keep overwriting the bot status and channel topic. Admins pick the primary server, one per bot token.
- Turning Cord on for a server: detect loader + MC version, fetch the matching SDLink build from the Modrinth API (reuse the modpack installer's client), drop it in `/mods`, render the config, restart. Turning it off removes the jar and config.
- Keep SDLink's experimental Relay System off by default.
- Open question for Colton: should start/stop messages include the server name? Every server posts to one channel.

## Phase 5: Auto-optimize

- Runs after server creation and after a modpack install. Per-server toggle, plus the feature flag.
- A curated performance-mod list per loader (Fabric/Quilt, Forge/NeoForge) in an admin-editable JSON. Server-side mods only.
- For each mod: find a Modrinth version matching loader + MC version, **skip it if the pack already has it**, and skip it if Modrinth's dependency data marks it incompatible with anything installed.
- Paper/Spigot servers: no mods. Tune `paper-world-defaults.yml` / `spigot.yml` instead (entity activation ranges, despawn ranges and so on).
- Container-aware settings:
  - JVM flags (Aikar-style) with the heap sized a bit under the container memory limit
  - `simulation-distance` scaled to the CPU allocation; leave `view-distance` to the user
  - A Chunky pregen job queued on first boot
- Safety net: if the first boot after optimizing crashes, roll back the added mods automatically and show a notice on the server page.

## Phase 6: Auto-sleep

- Optional per server and per plan: stop the server after X minutes with 0 players.
- Wake it from the panel or Wisard. Wake-on-join is out of scope for now.
- Sleeping servers free up concurrent-mode quota.

## Not decided yet

- Whether this deploys to the current Contabo VPS or a new host (the CPU is the bottleneck). The panel's sslip.io URL is IP-based, so moving hosts changes the URL.
