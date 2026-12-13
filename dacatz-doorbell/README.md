# dacatz-doorbell

A small daemon that runs next to Wings on each node. While a server is asleep
(stopped by Dacatz auto-sleep) it holds the server's game port:

- **Server list ping** → replies "💤 Sleeping, join to wake" (MOTD from the panel),
  version "Sleeping", 0/0 players. A ping never wakes the server.
- **Join** → frees the port, asks the panel to start the server, and kicks the
  player with "Waking up, rejoin in about a minute" (or the panel's reason
  for refusing).

Java Edition only. Bedrock/Geyser (UDP) is not handled.

## How it talks to the panel

- Every `poll_seconds` (default 12) it calls
  `GET /api/remote/dacatz/doorbell/servers` with the node's doorbell token and
  binds whatever sleeping servers come back.
  Each entry carries `slept_at`: when it changes, the server fell asleep
  again, which ends a release hold early (see below).
- On a join it calls `POST /api/remote/dacatz/doorbell/wake {uuid, player}`.
- The panel calls the daemon's local API, `POST /release {uuid}`, before *any*
  start of a server the doorbell may hold. The listener is closed before the
  call returns, so the game server can bind the port. The release key comes
  from the panel on every poll.
- After a release (a wake or a panel Start) the port stays unbound for up to
  3 minutes even if the panel still lists the server, so a booting server can
  bind it; a new `slept_at` for that server ends the hold.

## Config (`/etc/dacatz-doorbell/config.json`)

```json
{
  "panel_url": "https://panel.example.com",
  "token": "dzdb_...",
  "api_host": "0.0.0.0",
  "api_port": 8091,
  "poll_seconds": 12,
  "tls_cert": "",
  "tls_key": ""
}
```

The panel's admin page (Auto-sleep → Doorbell) generates the token and a
copy-paste install command.

## Build

```bash
make build   # static linux/amd64 + linux/arm64 into ../storage/app/dacatz/doorbell
make test
```

If the panel rejects the token (reset or removed), the daemon drops every
listener: the panel could no longer release them before a start.
