# hydrodactyl-dacatz: round 3 (version detection + version picker)

Work on `dacatz` (single branch). Same rules as before: code only, no deploying, no secrets, keep PROGRESS.md updated, push `dacatz` when done. Don't wait for me between parts.

## A. Bug: the panel guesses the wrong Minecraft version

A Fabric server running **1.21.11** got the error "Simple Discord Link isn't supported on Fabric 26.4" from Cord.

The cause is in `app/Dacatz/Minecraft/ServerTarget::minecraft()`: the egg variable is `latest`, and that resolves to *today's* newest Modrinth release (26.4). But the server was installed back when 1.21.11 was latest and never updated. The same wrong version feeds Cord, auto-optimize, and (check this) the marketplace/mod installer's quick-install buttons.

Fix: detect the version the server **actually runs**, from its files through Wings. Try these in order and use the first that works:

1. `logs/latest.log`: the line `Starting minecraft server version X`. Same on every loader. Only read the first ~200 lines.
2. Loader files:
   - Paper/Purpur: `version_history.json` (`currentVersion`, the part inside `(MC: X)`)
   - Forge/NeoForge: the folder name under `libraries/net/minecraft/server/`
   - Fabric/Quilt: whatever the launcher leaves that names the version (`.fabric/server/`, `fabric-server-launcher.properties`, or `version.json` inside `server.jar`). Pick whatever is reliable and cheap.
3. The egg variable, if it's a real version and not `latest`.
4. Only then resolve `latest`, and show a "version guessed" warning in the UI.

Cache the result per server (invalidate on reinstall, modpack install, or a version change). Use this one detector **everywhere**: Cord, auto-optimize, and the mod/plugin/modpack installer quick buttons, so quick-install always fetches the build that matches the server's real loader + version.

**Pin on install:** when a server installs with `latest`, write the resolved real version back into its version variable afterwards, so it stops drifting.

When nothing matches the detected version (like an SDLink build for that MC version), give a clear message: "No Simple Discord Link build for Fabric 1.21.11 yet." Don't fail silently.

## B. Minecraft version picker

- **Self-service create:** after picking the software (egg), show a version dropdown. Fill it from the loader's own source where one exists: Paper API for Paper/Purpur, Fabric meta for Fabric, the Forge/NeoForge maven metadata, otherwise Modrinth's `/tag/game_version`. Releases only by default, with a "show snapshots" toggle. Write the choice into the egg's version variable. "Latest" stays an option, but gets pinned on install (see A).
- **Changing version later:** the same picker on the server's Settings page sets the variable and offers to reinstall. Warn clearly that changing versions can break worlds and mods, and don't allow downgrades without an extra confirmation.
- Cache the version lists for an hour or so.
- Put this behind a feature flag (default on for existing installs, since it fixes real confusion).
