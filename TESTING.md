# hydrodactyl-dacatz: test harness (UI on many devices + in-game)

Build a repeatable test setup **committed to the repo** (`tests/e2e/` plus one script, `tests/e2e/run.sh`), so every future round can rerun it. Work on `dacatz`, push when done. Never point anything at the real panel.

The cloud VM has Docker, Chrome (`$CHROME_PATH`), 4 vCPU, 16 GB RAM and 30 GB of disk. Stay inside that: one panel, one Wings, at most two small MC servers (2 GB each).

## 1. Local staging stack

- `docker compose` (or a test compose file) running the panel from this repo, MariaDB **10.5** (same as prod) and Redis.
- Seed it: an admin, a normal user, two plans (one allocated, one concurrent), a node pointing at a local Wings, Fabric + Paper eggs, and the Extensions switched on.
- Wings on the VM host from the official GitHub release, configured against the local panel. If Wings can't run in this VM (cgroups, Docker socket), say so in PROGRESS.md and fall back to running the MC server jar directly with `java` for the in-game tests below.

## 2. UI on many devices (Playwright)

- Projects: iPhone SE, iPhone 15 Pro (**WebKit**, which is close to real Safari), Pixel 7 (Chromium), iPad Mini portrait, laptop 1366×768, desktop 1920×1080, and ultrawide 2560×1080.
- Pages: login; the dashboard/server list; server create (with the new version picker once round 3 lands); console; the server Settings page (Auto-sleep, Auto-optimize and Cord cards); and the admin Extensions, Box guard, Cord, Auto-optimize and Auto-sleep pages.
- For each page and device: save a full-page screenshot to `tests/e2e/screenshots/<device>/<page>.png` and check automatically for:
  - horizontal overflow (`scrollWidth > clientWidth`)
  - elements clipped by `overflow:hidden` parents (content height > box height)
  - text smaller than 12px on mobile
  - tap targets smaller than 32px on mobile
  - console errors
- Click every checkbox/toggle on the admin pages and assert the visual state changes and **survives Save + reload**. (Two real bugs got through last round: checkbox ticks not showing, and Settings cards clipped.)
- **Look at the screenshots yourself** and fix any layout problems you find, then rerun.

## 3. In-game tests (mineflayer bot)

Use `mineflayer` (npm) as a fake player. Run a small Fabric **1.21.11** server (match prod), plus Paper for the plugin path.

- **Version detection:** the server's variable says `latest` but it actually runs 1.21.11, and the panel must detect 1.21.11.
- **Auto-optimize:** mods land in `/mods`, the server boots, and the bot can join. Force a crash on first boot (drop in a broken jar) and confirm the rollback fires and the notice shows.
- **Auto-sleep:** set the timeout to 1 minute; the bot joins, then leaves; the server stops and frees concurrent quota.
- **Doorbell (round 2):**
  - a status ping shows the sleeping MOTD and does **not** wake the server
  - a login attempt kicks with the waking message and the server starts
  - the bot rejoins successfully after boot
  - the 2-minute wake rate limit works
  - Start from the panel while the doorbell holds the port: the port gets released and the server starts cleanly
- **Concurrent limits and box guard:** starting past the plan or box cap is refused with the right message, including the doorbell's kick reason.
- **Cord:** install on the test server. The right SDLink build lands and the config is rendered from the template with placeholders filled. There's no real Discord token here, so stop at "config correct and the mod loads". The live Discord check happens on prod.

## 4. Report

At the end, add a "Test run" section to PROGRESS.md: pass/fail per check, which devices had problems and what you fixed, and anything you couldn't test and why.
