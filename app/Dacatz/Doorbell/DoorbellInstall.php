<?php

namespace Pterodactyl\Dacatz\Doorbell;

use Pterodactyl\Models\Node;

/**
 * The copy-paste install command for a node: download the binary, write the
 * config, create a system user and install the systemd unit.
 */
class DoorbellInstall
{
    public const ARCHES = ['amd64', 'arm64'];

    public static function binaryPath(string $arch): string
    {
        return storage_path('app/dacatz/doorbell/dacatz-doorbell-' . $arch);
    }

    /** @return array<string, bool> arch => binary built */
    public static function binaries(): array
    {
        $out = [];
        foreach (self::ARCHES as $arch) {
            $out[$arch] = is_file(self::binaryPath($arch));
        }

        return $out;
    }

    public static function unit(): string
    {
        $path = base_path('dacatz-doorbell/dacatz-doorbell.service');

        return is_file($path) ? rtrim((string) file_get_contents($path)) : '';
    }

    public static function command(Node $node, string $token, int $apiPort): string
    {
        $panel = rtrim((string) config('app.url'), '/');
        $config = json_encode([
            'panel_url' => $panel,
            'token' => $token,
            'api_host' => '0.0.0.0',
            'api_port' => $apiPort,
            'poll_seconds' => 12,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $download = escapeshellarg($panel . '/api/remote/dacatz/doorbell/download/');
        $auth = escapeshellarg('Authorization: Bearer ' . $token);

        return implode("\n", [
            '# Dacatz doorbell for node "' . str_replace(["\n", '"'], ' ', $node->name) . '" (run as root on the node)',
            'set -e',
            'ARCH=$(uname -m | sed -e s/x86_64/amd64/ -e s/aarch64/arm64/)',
            'curl -fsSL -H ' . $auth . ' -o /usr/local/bin/dacatz-doorbell ' . $download . '"$ARCH"',
            'chmod 755 /usr/local/bin/dacatz-doorbell',
            'id -u dacatz-doorbell >/dev/null 2>&1 || useradd --system --no-create-home --shell /usr/sbin/nologin dacatz-doorbell',
            'mkdir -p /etc/dacatz-doorbell',
            "cat > /etc/dacatz-doorbell/config.json <<'JSON'",
            $config,
            'JSON',
            'chown root:dacatz-doorbell /etc/dacatz-doorbell/config.json',
            'chmod 640 /etc/dacatz-doorbell/config.json',
            "cat > /etc/systemd/system/dacatz-doorbell.service <<'UNIT'",
            self::unit(),
            'UNIT',
            'systemctl daemon-reload',
            'systemctl enable --now dacatz-doorbell',
            'systemctl restart dacatz-doorbell',
        ]);
    }
}
