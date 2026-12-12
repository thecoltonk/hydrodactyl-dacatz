<?php

namespace Pterodactyl\Dacatz\Cord;

use Pterodactyl\Models\Server;
use Pterodactyl\Dacatz\Models\CordServer;

/**
 * Renders resources/dacatz/cord/simple-discord-link.toml.tmpl for one server.
 */
class CordConfig
{
    public const TEMPLATE = 'dacatz/cord/simple-discord-link.toml.tmpl';

    public function __construct(private CordSettings $settings)
    {
    }

    public function channelFor(CordServer $cord): string
    {
        $channel = trim((string) $cord->channel_id);

        return $channel !== '' ? $channel : $this->settings->channelId();
    }

    public function serverNameFor(CordServer $cord): string
    {
        $name = trim((string) $cord->server_name);

        return $name !== '' ? $name : $this->settings->serverName();
    }

    public function isPrimary(Server $server): bool
    {
        return $this->settings->primaryServerId() === $server->id;
    }

    public function render(Server $server, CordServer $cord): string
    {
        $token = $this->settings->token();
        if ($token === null) {
            throw new CordException('No Cord bot token is set in Admin → Extensions → Cord.');
        }
        $channel = $this->channelFor($cord);
        if (!preg_match('/\A\d{5,32}\z/', $channel)) {
            throw new CordException('No Discord channel is set for Cord. Set a default in the admin settings or one for this server.');
        }
        $primary = $this->isPrimary($server);
        $startStop = 'Server';
        if ($this->settings->nameInStartStop()) {
            $override = trim((string) $cord->server_name);
            $startStop = $override !== '' ? $override : $server->name;
        }

        return strtr($this->template(), [
            '{{CORD_BOT_TOKEN}}' => self::escape($token),
            '{{CORD_CHAT_CHANNEL_ID}}' => $channel,
            '{{CORD_SERVER_NAME}}' => self::escape($this->serverNameFor($cord)),
            '{{CORD_STATUS_INTERVAL}}' => $primary ? '30' : '0',
            '{{CORD_TOPIC_UPDATES}}' => $primary ? 'true' : 'false',
            '{{CORD_START_STOP_NAME}}' => self::escape($startStop),
        ]);
    }

    /** Escape a value for a TOML basic ("...") string. */
    public static function escape(string $value): string
    {
        $value = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

        return (string) preg_replace_callback('/[\x00-\x1f\x7f]/', fn ($m) => sprintf('\\u%04X', ord($m[0])), $value);
    }

    private function template(): string
    {
        $contents = @file_get_contents(resource_path(self::TEMPLATE));
        if ($contents === false) {
            throw new CordException('The Cord config template is missing from the panel.');
        }

        return $contents;
    }
}
