<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Project;

/** `projects`. SQL only: the manifest is validated by the project registry (C1). */
final class Projects
{
    public function __construct(private readonly Store $store)
    {
    }

    /** @param array<string, mixed> $manifest */
    public function add(string $name, ?string $title, string $repoPath, array $manifest, \DateTimeImmutable $at): int
    {
        return $this->store->insert(
            'INSERT INTO projects (name, title, repo_path, manifest, added_at) VALUES (?, ?, ?, ?, ?)',
            [$name, $title, $repoPath, Store::jsonObject($manifest, 'manifest'), Time::format($at)],
        );
    }

    /** @param array<string, mixed> $manifest */
    public function update(int $id, ?string $title, string $repoPath, array $manifest): void
    {
        $this->store->execute(
            'UPDATE projects SET title = ?, repo_path = ?, manifest = ? WHERE id = ?',
            [$title, $repoPath, Store::jsonObject($manifest, 'manifest'), $id],
        );
    }

    public function get(int $id): ?Project
    {
        $row = $this->store->one('SELECT * FROM projects WHERE id = ?', [$id]);

        return $row === null ? null : Project::fromRow($row);
    }

    public function byName(string $name): ?Project
    {
        $row = $this->store->one('SELECT * FROM projects WHERE name = ?', [$name]);

        return $row === null ? null : Project::fromRow($row);
    }

    /** @return list<Project> by name */
    public function all(): array
    {
        return array_map(Project::fromRow(...), $this->store->all('SELECT * FROM projects ORDER BY name'));
    }
}
