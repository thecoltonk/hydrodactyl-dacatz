"""Turn the panel's node configuration into a Wings config for the e2e VM.

YAML is a superset of JSON, so the result is written as JSON."""
import json, sys

src, dst = sys.argv[1], sys.argv[2]
cfg = json.load(open(src))
cfg["system"].update({
    "root_directory": "/var/lib/pterodactyl",
    "log_directory": "/var/log/pterodactyl",
    "data": "/var/lib/pterodactyl/volumes",
    "archive_directory": "/var/lib/pterodactyl/archives",
    "backup_directory": "/var/lib/pterodactyl/backups",
    "tmp_directory": "/tmp/pterodactyl",
    "check_permissions_on_boot": True,
})
# Keep clear of the compose network (172.18.0.0/16).
cfg["docker"] = {
    "network": {
        "interface": "172.30.0.1",
        "name": "pterodactyl_nw",
        "network_mode": "pterodactyl_nw",
        "interfaces": {"v4": {"subnet": "172.30.0.0/16", "gateway": "172.30.0.1"}},
    },
}
json.dump(cfg, open(dst, "w"), indent=2)
