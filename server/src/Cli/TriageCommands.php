<?php

declare(strict_types=1);

namespace Botfarm\Server\Cli;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Server\Failures\Replays;
use Botfarm\Server\Failures\Triage;
use Botfarm\Server\Failures\TriageError;
use Botfarm\Server\Failures\TriageReport;
use Botfarm\Server\Projects\ProjectRegistry;
use Botfarm\Server\Runs\RunService;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\LinkKind;
use Botfarm\Server\Store\NoteAuthor;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Cluster;
use Botfarm\Server\Store\Store;

/**
 * `farm failures <project>`, `farm cluster …` and `farm failure show` (G2). The `--json` output is a contract
 * (PLAN.md §4.9): a change to a cluster prints it as `cluster show` does, without samples.
 *
 * @phpstan-import-type Details from TriageReport
 */
final class TriageCommands
{
    private const int SAMPLES = 3;
    private const int MAX_SAMPLES = 50;

    private readonly Triage $triage;
    private readonly TriageReport $report;

    /**
     * @param resource $in where a note given as `-` is read from
     * @param resource $out
     * @param \Closure(): RunService $runs asked for by `cluster replay` only: it needs the server's directories
     */
    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private $in,
        private $out,
        private readonly \Closure $runs,
        private readonly string $dashboardUrl,
    ) {
        $this->triage = new Triage($store, $clock);
        $this->report = new TriageReport($store, $clock);
    }

    /**
     * `failures <project>`
     *
     * @param list<string> $args after the project
     */
    public function failures(string $project, array $args): void
    {
        $options = Farm::options($args, ['status', 'since'], ['json']);
        $statuses = [];
        $names = Farm::string($options, 'status');
        foreach ($names === null ? [] : explode(',', $names) as $name) {
            $statuses[] = self::status(trim($name));
        }
        $since = Farm::string($options, 'since');
        $since = $since === null ? null : $this->clock->now()->modify('-' . Farm::seconds('since', $since) . ' seconds');
        $list = $this->report->clusters((new ProjectRegistry(new Projects($this->store), $this->clock))->get($project), $statuses, $since);
        if (isset($options['json'])) {
            $this->json($list);

            return;
        }
        if ($list['clusters'] === []) {
            $this->line("{$project}: no clusters" . ($statuses === [] && $since === null ? '' : ' like that'));

            return;
        }
        $this->line(sprintf('%5s  %-13s  %6s  %6s  %-20s  %s', 'ID', 'STATUS', 'COUNT', '7 DAYS', 'LAST SEEN', 'TITLE'));
        foreach ($list['clusters'] as $c) {
            $this->line(sprintf('%5d  %-13s  %6d  %6d  %-20s  %s', $c['id'], $c['status'], $c['count'], $c['last_7_days'], $c['last_seen'] ?? '-', $c['title']));
            if ($c['last_note'] !== null) {
                $this->line(str_repeat(' ', 7) . "{$c['last_note']['author']}: " . strtok($c['last_note']['body'], "\r\n"));
            }
        }
    }

    /** @param list<string> $args after `cluster` */
    public function cluster(array $args): void
    {
        $sub = array_shift($args);
        match ($sub) {
            'show' => $this->show($args),
            'note' => $this->note($args),
            'status' => $this->setStatus($args),
            'link' => $this->link($args),
            'merge' => $this->merge($args),
            'split' => $this->split($args),
            'replay' => $this->replay($args),
            default => throw new UsageError($sub === null ? 'cluster needs show, note, status, link, merge, split or replay' : "Unknown cluster command: {$sub}"),
        };
    }

    /** @param list<string> $args after `failure` */
    public function failure(array $args): void
    {
        $sub = array_shift($args);
        if ($sub !== 'show') {
            throw new UsageError($sub === null ? 'failure needs show' : "Unknown failure command: {$sub}");
        }
        $id = self::id(array_shift($args), 'failure show needs a failure id');
        $json = isset(Farm::options($args, [], ['json'])['json']);
        $f = $this->report->failure($id);
        if ($json) {
            $this->json($f);

            return;
        }
        $this->line("Failure {$id} · {$f['project']} · {$f['name']} · cluster " . ($f['cluster'] ?? 'none'));
        $this->line('  code ' . ($f['code'] ?? 'unknown') . ', run ' . ($f['run'] ?? 'unknown') . ', client ' . ($f['client'] ?? 'unknown') . ", {$f['at']}");
        $this->line("\n" . rtrim($f['text'], "\n"));
    }

    /** @param list<string> $args */
    private function show(array $args): void
    {
        $id = self::id(array_shift($args), 'cluster show needs a cluster id');
        $options = Farm::options($args, ['samples'], ['json']);
        $samples = Farm::whole($options, 'samples') ?? self::SAMPLES;
        if ($samples < 0 || $samples > self::MAX_SAMPLES) {
            throw new UsageError('--samples must be 0 to ' . self::MAX_SAMPLES);
        }
        $cluster = $this->report->cluster($id, $samples);
        if (isset($options['json'])) {
            $this->json($cluster);
        } else {
            $this->print($cluster);
        }
    }

    /** @param list<string> $args */
    private function note(array $args): void
    {
        $id = self::id(array_shift($args), 'cluster note needs a cluster id');
        // The options may come before the text, and the text may start with a dash, as a Markdown list does
        $authors = Farm::repeated($args, 'author');
        $author = $authors === [] ? NoteAuthor::Pavel : NoteAuthor::tryFrom($authors[count($authors) - 1])
            ?? throw new UsageError('--author must be ' . implode(' or ', array_column(NoteAuthor::cases(), 'value')));
        $json = in_array('--json', $args, true);
        $args = array_values(array_diff($args, ['--json']));
        if (count($args) !== 1) {
            throw new UsageError('cluster note needs the note as one argument in quotes, or - to read it from stdin');
        }
        if (str_starts_with($args[0], '--') && !str_contains($args[0], "\n")) {
            throw new UsageError("Unknown option: {$args[0]}; a note that starts like this goes through stdin");
        }
        $this->changed($this->triage->note($id, $author, $args[0] === '-' ? (string) stream_get_contents($this->in) : $args[0]), $json, 'has a new note');
    }

    /** @param list<string> $args */
    private function setStatus(array $args): void
    {
        $id = self::id(array_shift($args), 'cluster status needs a cluster id');
        $name = array_shift($args);
        if ($name === null || str_starts_with($name, '--')) {
            throw new UsageError('cluster status needs a status: ' . self::statuses());
        }
        $status = self::status($name);
        $options = Farm::options($args, ['fixed-in'], ['json']);
        $cluster = $this->triage->setStatus($id, $status, Farm::string($options, 'fixed-in'));
        $this->changed($cluster, isset($options['json']), "is {$status->value}" . ($status === ClusterStatus::Fixed ? " in {$cluster->fixedInCommit}" : ''));
    }

    /** @param list<string> $args */
    private function link(array $args): void
    {
        $id = self::id(array_shift($args), 'cluster link needs a cluster id');
        [$kind, $ref] = explode(':', array_shift($args) ?? '', 2) + ['', ''];
        $kind = LinkKind::tryFrom($kind);
        if ($kind === null || $ref === '') {
            throw new UsageError('cluster link needs commit:<commit>, bug:<number> or cluster:<id>');
        }
        $options = Farm::options($args, [], ['remove', 'json']);
        $remove = isset($options['remove']);
        $cluster = $remove ? $this->triage->unlink($id, $kind, $ref) : $this->triage->link($id, $kind, $ref);
        $this->changed($cluster, isset($options['json']), $remove ? "has no link to {$kind->value} {$ref} now" : "is linked to {$kind->value} {$ref}");
    }

    /** @param list<string> $args */
    private function merge(array $args): void
    {
        $from = self::id(array_shift($args), 'cluster merge needs two cluster ids: the one to merge, and the one it goes into');
        $into = self::id(array_shift($args), 'cluster merge needs a second cluster id: the one it goes into');
        $json = isset(Farm::options($args, [], ['json'])['json']);
        $cluster = $this->triage->merge($from, $into);
        $this->changed($cluster, $json, "has cluster {$from}'s failures too: {$cluster->count} now, and it is {$cluster->status->value}");
    }

    /** @param list<string> $args */
    private function split(array $args): void
    {
        $id = self::id(array_shift($args), 'cluster split needs a cluster id');
        $options = Farm::options($args, ['failures'], ['json']);
        $list = Farm::string($options, 'failures') ?? throw new UsageError('cluster split needs --failures 1,2,3');
        $cluster = $this->triage->split($id, self::failureIds($list));
        $this->changed($cluster, isset($options['json']), "is new, with {$cluster->count} of cluster {$id}'s failures; new ones like them go there");
    }

    /** @param list<string> $args */
    private function replay(array $args): void
    {
        $id = self::id(array_shift($args), 'cluster replay needs a cluster id');
        $options = Farm::options($args, ['code', 'failures', 'clients'], ['json']);
        $code = Farm::string($options, 'code');
        $failures = Farm::string($options, 'failures');
        $clients = Farm::string($options, 'clients');
        $created = (new Replays($this->store, ($this->runs)()))->create(
            $id,
            $failures === null ? null : self::failureIds($failures),
            $code === 'current' ? null : $code,
            $clients === null ? null : Farm::names($clients),
        );
        Farm::printCreated($this->out, $created, $this->dashboardUrl, isset($options['json']));
    }

    /** @return list<int> */
    private static function failureIds(string $list): array
    {
        return array_map(static fn(string $one): int => self::id(trim($one), '--failures needs failure ids like 1,2,3'), explode(',', $list));
    }

    private function changed(Cluster $cluster, bool $json, string $what): void
    {
        if ($json) {
            $this->json($this->report->cluster($cluster->id, 0));
        } else {
            $this->line("Cluster {$cluster->id} {$what}");
        }
    }

    /** @param Details $c */
    private function print(array $c): void
    {
        $this->line("Cluster {$c['id']} · {$c['project']} · {$c['status']}\n  {$c['title']}");
        if ($c['merged_into'] !== null) {
            $this->line("  Merged into cluster {$c['merged_into']}, which has its failures now");
        }
        if ($c['merged_from'] !== []) {
            $this->line('  With clusters merged into it: ' . implode(', ', $c['merged_from']));
        }
        if ($c['fixed_in_commit'] !== null) {
            $this->line("  Fixed in {$c['fixed_in_commit']}" . ($c['fixed_at'] === null ? '' : ", {$c['fixed_at']}"));
        }
        if ($c['links'] !== []) {
            $this->line('  Links: ' . implode(', ', array_map(static fn(array $l): string => "{$l['kind']}:{$l['ref']}", $c['links'])));
        }
        $this->line("  {$c['count']} failures, {$c['last_7_days']} in the last 7 days"
            . ($c['first_seen'] === null ? '' : "; first {$c['first_seen']}, last {$c['last_seen']}"));
        foreach ($c['codes'] as $code) {
            $this->line(sprintf('  %6d on %s, last %s', $code['count'], $code['code'] ?? 'unknown code', $code['last_seen']));
        }
        foreach ($c['replays'] as $r) {
            $elsewhere = array_map(static fn(array $o): string => "{$o['count']} in cluster {$o['id']}", $r['elsewhere']);
            $this->line("  Replay {$r['run']} on {$r['code']}, {$r['status']}: {$r['played']} of {$r['total']} played, {$r['failed']} failed like this"
                . ($elsewhere === [] ? '' : '; failed otherwise: ' . implode(', ', $elsewhere)));
        }
        foreach ($c['notes'] as $note) {
            $this->line("\nNote by {$note['author']}, {$note['at']}" . ($note['cluster'] === $c['id'] ? '' : " (on cluster {$note['cluster']})") . "\n{$note['body']}");
        }
        foreach ($c['samples'] as $s) {
            $this->line("\nFailure {$s['id']}: {$s['name']}, code " . ($s['code'] ?? 'unknown') . ", {$s['at']}\n" . rtrim($s['text'], "\n")
                . ($s['truncated'] ? "\n… the rest: farm failure show {$s['id']}" : ''));
        }
    }

    /** @param array<string, mixed> $value */
    private function json(array $value): void
    {
        $this->line(Json::encode($value, 'triage'));
    }

    private function line(string $text): void
    {
        fwrite($this->out, "{$text}\n");
    }

    private static function id(?string $text, string $needs): int
    {
        if ($text === null || preg_match('/^[1-9]\d{0,17}$/D', $text) !== 1) {
            throw new UsageError($needs . ($text === null || $text === '' ? '' : ", got \"{$text}\""));
        }

        return (int) $text;
    }

    private static function status(string $name): ClusterStatus
    {
        return ClusterStatus::tryFrom($name) ?? throw new UsageError("Unknown status \"{$name}\": it is one of " . self::statuses());
    }

    private static function statuses(): string
    {
        return implode(', ', array_column(ClusterStatus::cases(), 'value'));
    }
}
