# Da Catz end-to-end harness

A throwaway staging stack plus UI and in-game tests (TESTING.md). It never
talks to the real panel: everything runs on this machine, the panel on
`http://127.0.0.1:8080`.

```bash
tests/e2e/run.sh up       # stack: MariaDB 10.5, Redis, panel (PHP 8.4), queue worker, scheduler,
                          # Wings (official release), two Paper + one Fabric 1.21.11 server, doorbell
tests/e2e/run.sh ui       # Playwright: 7 devices × 11 pages + admin checkbox round trips
tests/e2e/run.sh game     # mineflayer: version detection, auto-optimize, auto-sleep, doorbell, limits, Cord
tests/e2e/run.sh report   # .runtime/results/report.md from the two result files
tests/e2e/run.sh down     # stop and wipe everything
tests/e2e/run.sh all      # up, ui, game, report
```

Options: `node ui/run.js --device iphone-se --page settings --no-checkboxes`,
`node game/run.js --only version,optimize,sleep,limits,doorbell,cord`.
`E2E_SKIP_BUILD=1` skips `pnpm build` on `up`; `E2E_RESTAGE=1` re-copies the
Minecraft server files.

## What's where

| path | what |
|---|---|
| `compose.yaml`, `panel.Dockerfile`, `env.template` | the panel stack (the repo is mounted at `/app`) |
| `stack/seed.php` | users (admin, player, packer; password in `.runtime/seed.json`), an allocated and a concurrent plan, node, allocations, eggs, every extension on, API keys, the test servers |
| `stack/wings-config.py` | the node's config for Wings (IPv4-only `pterodactyl_nw` bridge) |
| `stack/stage-servers.sh` | primes Fabric 1.21.11 (loader 0.20.1) and Paper 1.21.11 once, copies them into the server volumes with `MINECRAFT_VERSION=latest` |
| `stack/probe.php` | reads/nudges panel state the client API doesn't expose (run in the panel container) |
| `ui/` | Playwright runner, page list (with the reasons for any ignored finding), layout checks, offline CDN stand-ins |
| `game/run.js` | the in-game checks |
| `report.js` | the summary |
| `.runtime/` | generated (gitignored): env, seed, Wings binary + log, doorbell, results, Minecraft cache |
| `screenshots/<device>/<page>.png` | gitignored; regenerate with `run.sh ui` |

## Limits of this sandbox

- WebKit can't be downloaded here (blocked host), so the iPhone profiles run
  in Chromium with the iPhone viewport, touch and user agent.
- No Discord: Cord is checked up to "the right jar is installed, the config is
  rendered, the mod loads"; the bot token is a placeholder.
- The kernel has no IPv6, so the Wings bridge is created IPv4-only up front.
- Wings rewrites loopback allocations to its bridge IP, so allocations use
  `172.30.0.1`, which is also what the doorbell binds.
