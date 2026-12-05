<?php

declare(strict_types=1);

namespace Botfarm\Server\Projects;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Project;

/**
 * The projects the farm plays (C1): a game repo with a `botfarm.json` at its root, registered by
 * path. The manifest is validated by {@see Manifest} before anything is stored, so what the
 * scheduler reads back (`ProjectRules`) is always well formed.
 *
 * A run keeps the manifest it started with (copied in at creation, C3), so a refresh never changes
 * a run in flight.
 */
final class ProjectRegistry
{
    public function __construct(
        private readonly Projects $projects,
        private readonly Clock $clock,
    ) {
    }

    /** @throws ProjectError */
    public function add(string $path): Project
    {
        [$repo, $manifest] = self::read($path);
        $name = self::nameOf($manifest);
        $existing = $this->projects->byName($name);
        if ($existing !== null) {
            throw new ProjectError(
                $existing->repoPath === $repo
                    ? "Project {$name} is already registered; use `farm project refresh {$name}` to re-read its manifest"
                    : "Project {$name} is already registered, at {$existing->repoPath}; this manifest is at {$repo}",
            );
        }
        $title = self::titleOf($manifest);
        $id = $this->projects->add($name, $title, $repo, $manifest, $this->clock->now());

        return $this->projects->get($id) ?? throw new \LogicException("Project {$name} vanished after it was added");
    }

    /**
     * Re-reads the manifest from where the project was added, or from `$path` when the repo has
     * moved (the project, with its runs and failures, then points there). The name can't change:
     * runs and jobs refer to it.
     *
     * @return array{Project, list<string>} the project as stored now, and what changed: top-level manifest keys, and `repo_path` when it moved
     * @throws ProjectError
     */
    public function refresh(string $name, ?string $path = null): array
    {
        $project = $this->get($name);
        [$repo, $manifest] = self::read($path ?? $project->repoPath);
        if (self::nameOf($manifest) !== $name) {
            throw new ProjectError(
                "{$repo}/" . Manifest::FILE . ' now says name "' . self::nameOf($manifest) . "\", but the project is registered as {$name}; "
                . 'the name can\'t change (runs refer to it)',
            );
        }
        $changed = array_keys(array_filter(
            $manifest,
            static fn(mixed $value, string $key): bool => ($project->manifest[$key] ?? null) !== $value,
            ARRAY_FILTER_USE_BOTH,
        ));
        $changed = array_values(array_unique([...$changed, ...array_diff(array_keys($project->manifest), array_keys($manifest))]));
        if ($repo !== $project->repoPath) {
            $changed[] = 'repo_path';
        }
        if ($changed !== []) {
            $this->projects->update($project->id, self::titleOf($manifest), $repo, $manifest);
            $project = $this->get($name);
        }

        return [$project, $changed];
    }

    /** @throws ProjectError */
    public function get(string $name): Project
    {
        return $this->projects->byName($name) ?? throw new ProjectError(
            "No project named \"{$name}\"" . self::known($this->projects->all()),
        );
    }

    /** @return list<Project> by name */
    public function all(): array
    {
        return $this->projects->all();
    }

    /**
     * @return array{string, array<string, mixed>} the repo's real path, the validated manifest
     * @throws ProjectError
     */
    private static function read(string $path): array
    {
        $repo = realpath($path);
        if ($repo === false || !is_dir($repo)) {
            throw new ProjectError("{$path} is not a directory");
        }
        $file = "{$repo}/" . Manifest::FILE;
        if (!is_file($file)) {
            throw new ProjectError("No " . Manifest::FILE . " in {$repo}");
        }
        $text = @file_get_contents($file); // false is handled below; PHP's warning would only repeat it
        if ($text === false) {
            throw new ProjectError("Cannot read {$file}");
        }
        try {
            return [$repo, Manifest::parse(Json::decode($text, $file))];
        } catch (\JsonException $e) {
            throw new ProjectError($e->getMessage(), 0, $e);
        } catch (ProtocolException $e) {
            throw new ProjectError("Invalid manifest in {$repo}: {$e->getMessage()}", 0, $e);
        }
    }

    /** @param array<string, mixed> $manifest validated */
    private static function nameOf(array $manifest): string
    {
        return is_string($manifest['name'] ?? null) ? $manifest['name'] : throw new \LogicException('A validated manifest has a name');
    }

    /** @param array<string, mixed> $manifest validated */
    private static function titleOf(array $manifest): ?string
    {
        return is_string($manifest['title'] ?? null) ? $manifest['title'] : null;
    }

    /** @param list<Project> $projects */
    private static function known(array $projects): string
    {
        return $projects === [] ? ' (none registered; `farm project add <path>`)' : ' (registered: ' . implode(', ', array_map(static fn(Project $p) => $p->name, $projects)) . ')';
    }
}
