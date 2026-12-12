# hydrodactyl-dacatz: round 2

Handoff for Claude Code. **First, consolidate to one branch:** merge `dacatz-features` into `dacatz` (fast-forward if possible), push `dacatz`, then delete `dacatz-features` locally and on origin. From here on, work and commit directly on `dacatz`.

Then do part A, then part B. Don't wait for me between them. Same rules as HANDOFF.md: code only, no deploying, no secrets, keep everything behind feature flags, and keep PROGRESS.md updated. **Push `dacatz` when done.**

## A. Fixes already hotfixed on the live server (commit them so the next build keeps them)

1. **Admin checkboxes don't show a tick.** In `resources/views/dacatz/admin/*.blade.php` (box-guard, cord, optimize, sleep), the input is nested inside its `<label>`. The theme's `checkbox.css` draws the tick with `.checkbox input:checked + label::after`, so the input must come *before* `<label for=…>`. Use the stock pattern: `<div class="checkbox checkbox-primary"><input type="checkbox" id="dz_NAME" …><label for="dz_NAME">…</label></div>`. Hidden `value="0"` inputs stay in front of the checkbox. 10 checkboxes in total.
2. **Server Settings cards get clipped.** In `SettingsContainer.tsx`, the column is `w-full h-full flex flex-col gap-8` and `TitledGreyBox` is `overflow-hidden`, so the cards shrink and their bottoms get cut off. Change it to `w-full flex flex-col gap-8 *:shrink-0`.

## B. Wake on join ("doorbell"), extending auto-sleep

A Java player joining a sleeping server wakes it up. It has to stay cheap: one idle process per machine, about 10 MB of RAM and no CPU at rest.

**Why not lazymc:** it keeps the server's container running, so the panel would count a sleeping server as running against concurrent quotas and the box guard. The doorbell runs *outside* the container, so sleeping servers really are stopped.

### Daemon (`dacatz-doorbell/`, Go, static binary)

- Runs on each node's host as a systemd service, next to Wings. Config: panel URL, node token, local API port.
- Every 10–15 s it fetches its node's list of sleeping servers from the panel (allocation IP:port, server UUID, MOTD text).
- For each sleeping server it binds that IP:port over TCP and speaks just enough of the Java protocol:
  - **Handshake with next state 1 (status):** reply with JSON status. The MOTD comes from the panel (default "💤 Sleeping, join to wake"), the version name is "Sleeping", the protocol number echoes the client's, and players are 0/0. Answer the ping packet. **A status ping must never wake the server.**
  - **Handshake with next state 2 (login):** read Login Start to get the player name. Close the listener for that port first, *then* call the panel's wake endpoint, then send a login-state Disconnect with "Waking up, rejoin in about a minute" (or the refusal reason from the panel) and close.
  - Ignore legacy pings (0xFE) and malformed packets. Cap read sizes and use short timeouts.
- Local HTTP API (token auth, bound to the node's address like Wings): `POST /release {uuid}` drops a server's listener synchronously and returns once the port is free.
- Unit tests for VarInt/String encoding, the status response, and login disconnect framing.

### Panel side

- **Port-race rule:** before *any* start of a server the doorbell might be holding (panel Start button, Wisard wake link, API, console), the panel calls the daemon's `/release` and waits for it. Otherwise Docker can't bind the port. If the daemon is down, log it and start anyway.
- Node API for the daemon (per-node token, generated on an admin page, stored hashed):
  - `GET …/doorbell/servers`: sleeping servers on this node that have wake-on-join on.
  - `POST …/doorbell/wake {uuid, player}`: goes through the **normal start checks** (plan limit mode, box guard). Returns ok, or a short human reason ("Not enough room on the plan right now") that the daemon uses as the kick message.
- Which servers it covers: by default, only servers that auto-sleep stopped. Owners get a "Wake when someone joins" toggle in the Auto-sleep card. Admins set the plan default and the MOTD text.
- Abuse limits: one wake per server per 2 minutes. If a server gets more than 5 wake attempts in 10 minutes from players who never show up, pause wake-on-join for that server for an hour and post to the staff feed.
- Wisard: optionally DM the owner "**Server** woke up because **Player** joined."
- Admin page under Auto-sleep: per-node doorbell status (last seen, ports held), a token reset button, and a copy-paste install command (download binary, write config, install systemd unit).
- Feature flag: `doorbell`, off by default, and it requires auto-sleep to be on.

### Known limits (show these in the admin page help text)

- Java Edition only. Bedrock/Geyser (UDP) isn't handled.
- Players get kicked once and rejoin. A big modpack can take 1–3 minutes to boot.
