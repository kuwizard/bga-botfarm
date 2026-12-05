<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/**
 * `server_meta`: the server's own key/value settings (started_at, target_agent_version, ui
 * settings) and the {@see Migrator}'s record of applied migrations (`migration.NNN_name`).
 */
final class Meta
{
    public function __construct(private readonly Store $store)
    {
    }

    public function get(string $key): ?string
    {
        $value = $this->store->value('SELECT value FROM server_meta WHERE key = ?', [$key]);

        return is_string($value) ? $value : null;
    }

    public function set(string $key, ?string $value): void
    {
        $this->store->execute(
            'INSERT INTO server_meta (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value',
            [$key, $value],
        );
    }

    public function delete(string $key): void
    {
        $this->store->execute('DELETE FROM server_meta WHERE key = ?', [$key]);
    }

    /** @return array<string, ?string> every key starting with `$prefix`, sorted */
    public function withPrefix(string $prefix): array
    {
        $rows = $this->store->all(
            "SELECT key, value FROM server_meta WHERE substr(key, 1, ?) = ? ORDER BY key",
            [strlen($prefix), $prefix],
        );
        $meta = [];
        foreach ($rows as $row) {
            $row = new Row($row, 'server_meta');
            $meta[$row->string('key')] = $row->stringOrNull('value');
        }

        return $meta;
    }
}
