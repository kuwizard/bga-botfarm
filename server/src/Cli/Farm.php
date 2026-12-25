<?php

declare(strict_types=1);

namespace Botfarm\Server\Cli;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\SystemClock;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Export\Exporter;
use Botfarm\Server\Failures\Clusterer;
use Botfarm\Server\Failures\TriageError;
use Botfarm\Server\Http\App;
use Botfarm\Server\Import\ImportError;
use Botfarm\Server\Import\Importer;
use Botfarm\Server\Notify\AlertKind;
use Botfarm\Server\Notify\AlertSettings;
use Botfarm\Server\Notify\Channel;
use Botfarm\Server\Notify\MacNotification;
use Botfarm\Server\Projects\ProjectError;
use Botfarm\Server\Projects\ProjectRegistry;
use Botfarm\Server\Projects\ProjectRemover;
use Botfarm\Server\Releases\Publisher;
use Botfarm\Server\Releases\ReleaseStore;
use Botfarm\Server\Runs\CreatedRun;
use Botfarm\Server\Runs\GameLister;
use Botfarm\Server\Runs\ProcessGameLister;
use Botfarm\Server\Runs\RunError;
use Botfarm\Server\Runs\RunOptions;
use Botfarm\Server\Runs\RunService;
use Botfarm\Server\Service\Os;
use Botfarm\Server\Service\Serve;
use Botfarm\Server\Service\SystemOs;
use Botfarm\Server\Service\Tailscale;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;

/**
 * `bin/farm`, the server-side CLI (D-BF-9). It runs on the Mac and works on `state.db` directly,
 * through the same classes the endpoints use, so it works while the server is stopped (Pavel,
 * 2026-12-05). `--json` gives output for Claude.
 */
final class Farm
{
    public const int OK = 0;
    public const int FAILED = 1;
    public const int USAGE = 2;

    private const string USAGE_TEXT = <<<'TXT'
        Usage: farm <command> [options]

        Commands:
          enroll-token [--ttl 24h] [--server URL] [--json]
              A one-time token for a new client, and the command that installs and enrolls it.
              --ttl     how long it stays valid: <n>s, <n>m, <n>h or <n>d (default 24h)
              --server  the URL clients reach this server at (default $BOTFARM_SERVER_URL, then this Mac's
                        address on the tailnet)

          project add <path> [--json]
              Register the game repo at <path>: reads and validates its botfarm.json.
          project list [--json]
          project show <name> [--json]
          project refresh <name> [--path <new-dir>] [--json]
              Re-read the manifest from the repo. Runs keep the manifest they started with.
              --path  the repo has moved: point the project (and its history) at <new-dir>
          project remove <name> [--yes] [--json]
              Delete the project from the farm with all its runs, failures, clusters and notes. Without --yes it
              only says what would go. The repo is not touched. Its runs must be finished, and the clients that
              played it online.

          run <project> [options] [--json]
              Snapshot the repo as it is now, list its games and queue them as a run.
              --seeds <spec>         new:N (the N lowest seeds this project never played), or 7, 3,9, 1-20 (default 1)
              --env K=V              repeatable; K must be in the manifest's bot.env_allowed
              --only <regex>         only the games whose name matches
              --clients a,b          only these clients play it (default: any)
              --priority N           higher goes first (default 0)
              --weight W             share of the clients among equal priorities (default 1)
              --offline-hours H      a client may keep playing it for H hours without the server
              --replace              stop the project's other active runs first
              --note "…"
          stop <run> | pause <run> | resume <run> [--json]
          include <run> <client> | exclude <run> <client> [--json]
              One client more or less for an active run. An excluded client ends the games it is playing; the rest
              it holds go to the others. The last client that could play the run can't be excluded.

          export [--json]
              Append the results not exported yet to each project's runs.jsonl now (the ticker does it
              every 5 s while the server runs). A project whose repo is missing waits.
          import <project> [--json]
              Load the repo's runs.jsonl and failure files into the database (as finished runs), so
              `new:` and the failure clusters see the past. Safe to repeat. Needs results.import in the
              project's botfarm.json.

          failures <project> [--status new,regressed] [--since 7d] [--json]
              The project's failures in clusters: new and regressed ones first, then the most seen lately.
              --status  only these: new, investigating, fix-pending, fixed, regressed, wontfix, flaky
              --since   only clusters that got a failure in the last <n>m, <n>h or <n>d
          cluster show <id> [--samples 3] [--json]
              Notes, links, failures per code, and how its latest failures start.
          cluster note <id> [--author pavel|claude] <markdown | -> [--json]
              Add a note (default author pavel); - reads it from stdin. Notes aren't edited: add another.
          cluster status <id> <status> [--fixed-in <commit>] [--json]
              fixed needs --fixed-in, so that a failure on code with the fix reopens the cluster.
          cluster link <id> commit:<commit>|bug:<BGA bug number>|cluster:<id> [--remove] [--json]
          cluster merge <from> <into> [--json]
              Move <from>'s failures, links and future failures to <into>, which keeps its status.
          cluster replay <id> [--code current|<code>] [--failures 1,2,3] [--clients a,b] [--json]
              Play its failed games again, each once and as it was played then, before any other run.
              --code      the repo as it is now (the default), or a code of a recent run
              --failures  only these of its failures
              cluster show then says how many failed again.
          cluster split <id> --failures 1,2,3 [--json]
              Move these failures to a new cluster, where new ones like them will go too.
          failure show <id> [--json]
              One failure with its full text.
          failures recluster <project> [--json]
              Sort the project's failures into clusters again, after a change to how their messages are
              compared. Statuses, notes, merges and failures moved by hand are kept.

          agent publish [--note "…"] [--no-target] [--json]
              Pack this checkout's agent as it is now, as a release, and make it the version every client
              should run: they update within seconds. Publishing the same code again only sets the target.
              --no-target  register it, but leave the clients on the version they run

          alerts [--json]
              The kinds of macOS notification the ticker sends, and which are on.
          alerts on|off <kind> [--json]
          alerts test
              Send a sample notification now.

        TXT;

    /**
     * @param resource $out
     * @param resource $err
     * @param array<string, mixed> $env `getenv()`
     * @param resource $in what `cluster note <id> -` reads
     */
    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly array $env,
        private $out,
        private $err,
        private readonly ?GameLister $lister = null,
        private readonly ?BundleStore $bundleStore = null,
        private readonly ?Publisher $publisher = null,
        private readonly ?Channel $alertChannel = null,
        private $in = STDIN,
        private readonly ?Os $os = null,
    ) {
    }

    /**
     * What `bin/farm` runs.
     *
     * @param list<string> $argv
     * @param array<string, mixed> $env
     * @param resource $out STDOUT
     * @param resource $err STDERR
     */
    public static function main(array $argv, array $env, $out, $err): int
    {
        $clock = new SystemClock();

        return (new self(App::openStore($env, $clock), $clock, $env, $out, $err))->run(array_slice($argv, 1));
    }

    /** @param list<string> $args the arguments after the script's name */
    public function run(array $args): int
    {
        $command = array_shift($args);
        try {
            return match ($command) {
                'enroll-token' => $this->enrollToken(self::options($args, ['ttl', 'server'], ['json'])),
                'project' => $this->project($args),
                'run' => $this->startRun($args),
                'stop', 'pause', 'resume' => $this->change($command, $args),
                'include', 'exclude' => $this->changeClients($command, $args),
                'export' => $this->export(self::options($args, [], ['json'])),
                'import' => $this->import($args),
                'failures' => $this->failures($args),
                'cluster' => $this->triage(static fn(TriageCommands $t) => $t->cluster($args)),
                'failure' => $this->triage(static fn(TriageCommands $t) => $t->failure($args)),
                'agent' => $this->agent($args),
                'alerts' => $this->alerts($args),
                null, 'help', '--help', '-h' => $this->usage($command === null ? $this->err : $this->out, $command === null ? self::USAGE : self::OK),
                default => throw new UsageError("Unknown command: {$command}"),
            };
        } catch (UsageError $e) {
            fwrite($this->err, "farm: {$e->getMessage()}\n\n" . self::USAGE_TEXT);

            return self::USAGE;
        } catch (ProjectError | RunError | ImportError | BundleException | TriageError $e) {
            fwrite($this->err, "farm: {$e->getMessage()}\n");

            return self::FAILED;
        }
    }

    /** @param list<string> $args after `run` */
    private function startRun(array $args): int
    {
        $project = array_shift($args);
        if ($project === null || str_starts_with($project, '--')) {
            throw new UsageError('run needs a project');
        }
        $env = [];
        foreach (self::repeated($args, 'env') as $pair) {
            if (preg_match('/^([A-Z_][A-Z0-9_]*)=(.*)$/sD', $pair, $m) !== 1) {
                throw new UsageError("--env must be like KEY=VALUE, got \"{$pair}\"");
            }
            $env[$m[1]] = $m[2];
        }
        $options = self::options(
            $args,
            ['seeds', 'only', 'clients', 'priority', 'weight', 'offline-hours', 'note'],
            ['replace', 'json'],
        );
        $clients = self::string($options, 'clients');
        $created = $this->runService()->create(new RunOptions(
            $project,
            self::string($options, 'seeds') ?? '1',
            $env,
            self::string($options, 'only'),
            $clients === null ? null : self::names($clients),
            self::whole($options, 'priority') ?? 0,
            self::decimal($options, 'weight') ?? 1.0,
            self::decimal($options, 'offline-hours'),
            isset($options['replace']),
            self::string($options, 'note'),
        ));
        self::printCreated($this->out, $created, $this->dashboardUrl(), isset($options['json']));

        return self::OK;
    }

    /** @return list<string> the names in `a,b` */
    public static function names(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), static fn(string $c): bool => $c !== ''));
    }

    /** @param resource $out */
    public static function printCreated($out, CreatedRun $created, string $dashboardUrl, bool $json): void
    {
        $run = $created->run;
        $url = "{$dashboardUrl}/runs/{$run->id}";
        if ($json) {
            fwrite($out, Json::encode([
                'run' => $run->id, 'games' => $run->total, 'seeds' => $run->seeds, 'code' => $created->code,
                'replaced' => $created->replaced, 'off' => (object) $created->off, 'url' => $url,
            ], 'run') . "\n");
        } else {
            foreach ($created->replaced as $id) {
                fwrite($out, "Stopped {$id}\n");
            }
            fwrite($out, "Run {$run->id}: {$run->total} games, seeds {$run->seeds}, code {$created->code}\n  {$url}\n");
            foreach ($created->off as $client => $until) {
                fwrite($out, "  {$client} is off until {$until}, and joins then\n");
            }
        }
    }

    /** @param list<string> $args after `stop`, `pause` or `resume` */
    private function change(string $verb, array $args): int
    {
        $id = array_shift($args);
        if ($id === null || str_starts_with($id, '--')) {
            throw new UsageError("{$verb} needs a run id");
        }
        $json = isset(self::options($args, [], ['json'])['json']);
        $service = $this->runService();
        $run = match ($verb) {
            'stop' => $service->stop($id),
            'pause' => $service->pause($id),
            default => $service->resume($id),
        };
        fwrite($this->out, $json ? Json::encode(['run' => $run->id, 'status' => $run->status->value], 'run') . "\n" : "{$run->id} is {$run->status->value}\n");

        return self::OK;
    }

    /** @param list<string> $args after `include` or `exclude` */
    private function changeClients(string $verb, array $args): int
    {
        [$id, $client] = [array_shift($args), array_shift($args)];
        if ($id === null || $client === null || str_starts_with($id, '--') || str_starts_with($client, '--')) {
            throw new UsageError("{$verb} needs a run id and a client");
        }
        $json = isset(self::options($args, [], ['json'])['json']);
        $service = $this->runService();
        $run = $verb === 'include' ? $service->includeClient($id, $client) : $service->excludeClient($id, $client);
        fwrite($this->out, $json
            ? Json::encode(['run' => $run->id, 'status' => $run->status->value, 'clients' => $run->clients], 'run') . "\n"
            : "{$run->id} is played by " . implode(', ', $run->clients ?? []) . "\n");

        return self::OK;
    }

    /** @param array<string, string|true> $options */
    private function export(array $options): int
    {
        $report = (new Exporter($this->store, $this->clock))->pending();
        if (isset($options['json'])) {
            fwrite($this->out, Json::encode($report->toArray(), 'export') . "\n");

            return self::OK;
        }
        fwrite($this->out, "Exported {$report->lines} results, {$report->failureFiles} failure files\n");
        foreach ($report->waiting as $name) {
            fwrite($this->out, "  {$name}: its repo is missing; the results wait\n");
        }
        foreach ($report->errors as $name => $why) {
            fwrite($this->out, "  {$name}: failed: {$why}\n");
        }

        return $report->errors === [] ? self::OK : self::FAILED;
    }

    /** @param list<string> $args after `import` */
    private function import(array $args): int
    {
        $name = array_shift($args);
        if ($name === null || str_starts_with($name, '--')) {
            throw new UsageError('import needs a project');
        }
        $json = isset(self::options($args, [], ['json'])['json']);
        $project = (new ProjectRegistry(new Projects($this->store), $this->clock))->get($name);
        $report = (new Importer($this->store, $this->clock))->import($project);
        if ($json) {
            fwrite($this->out, Json::encode($report->toArray(), 'import') . "\n");

            return self::OK;
        }
        fwrite($this->out, "{$project->name}: read {$report->lines} lines into {$report->runs} runs\n"
            . "  {$report->imported} games imported ({$report->failures} failures, {$report->missingTexts} without their file)\n"
            . "  {$report->repeated} already there, {$report->fromFarm} exported by the farm itself, {$report->skippedTotal} unreadable\n");
        foreach ($report->skipped as $line) {
            fwrite($this->out, "    {$line}\n");
        }

        return self::OK;
    }

    /** @param list<string> $args after `failures` */
    private function failures(array $args): int
    {
        $sub = array_shift($args);
        if ($sub === null || str_starts_with($sub, '--')) {
            throw new UsageError('failures needs a project, or recluster');
        }
        if ($sub !== 'recluster') {
            return $this->triage(static fn(TriageCommands $t) => $t->failures($sub, $args));
        }
        $name = array_shift($args);
        if ($name === null || str_starts_with($name, '--')) {
            throw new UsageError('failures recluster needs a project');
        }
        $json = isset(self::options($args, [], ['json'])['json']);
        $project = (new ProjectRegistry(new Projects($this->store), $this->clock))->get($name);
        $report = (new Clusterer($this->store))->recluster($project->id, $this->clock->now());
        if ($json) {
            fwrite($this->out, Json::encode($report->toArray(), 'failures recluster') . "\n");

            return self::OK;
        }
        fwrite($this->out, "{$project->name}: {$report->failures} failures, {$report->changed} with a new signature, {$report->assigned} that had no cluster\n");
        if ($report->created !== []) {
            fwrite($this->out, '  New clusters: ' . implode(', ', $report->created) . "\n");
        }
        foreach ($report->merged as $from => $into) {
            fwrite($this->out, "  Cluster {$from} is empty now, merged into {$into}\n");
        }

        return self::OK;
    }

    /** @param \Closure(TriageCommands): void $do */
    private function triage(\Closure $do): int
    {
        $do(new TriageCommands($this->store, $this->clock, $this->in, $this->out, $this->runService(...), $this->dashboardUrl()));

        return self::OK;
    }

    /** @param list<string> $args after `agent` */
    private function agent(array $args): int
    {
        $sub = array_shift($args);
        if ($sub !== 'publish') {
            throw new UsageError($sub === null ? 'agent needs publish' : "Unknown agent command: {$sub}");
        }
        $options = self::options($args, ['note'], ['no-target', 'json']);
        $publisher = $this->publisher ?? new Publisher(dirname(__DIR__, 3), new ReleaseStore(App::releasesDir($this->env)), $this->store, $this->clock);
        $target = !isset($options['no-target']);
        [$release, $built] = $publisher->publish(self::string($options, 'note'), $target);
        $label = (new Releases($this->store))->label($release->version);
        if (isset($options['json'])) {
            fwrite($this->out, Json::encode([
                'version' => $release->version, 'label' => $label, 'sha256' => $release->sha256, 'bytes' => $release->bytes, 'built' => $built, 'target' => $target,
            ], 'agent publish') . "\n");

            return self::OK;
        }
        fwrite($this->out, ($built ? 'Published' : 'Already published:') . " agent {$label}, " . (int) ceil($release->bytes / 1024) . " KB\n"
            . ($target ? "It is the target: clients update by themselves\n" : "The target is unchanged\n"));

        return self::OK;
    }

    /** @param list<string> $args after `alerts` */
    private function alerts(array $args): int
    {
        $words = [];
        while ($args !== [] && !str_starts_with($args[0], '--')) {
            $words[] = array_shift($args);
        }
        $sub = $words[0] ?? null;
        $extra = $words[$sub === 'test' ? 1 : 2] ?? null;
        if ($extra !== null) {
            throw new UsageError("Unexpected argument: {$extra}");
        }
        if ($sub === 'test') {
            self::options($args, [], []);
            $why = ($this->alertChannel ?? new MacNotification(new SystemOs()))->send('Test', 'Alerts from the farm look like this');
            if ($why !== null) {
                fwrite($this->err, "farm: could not send it: {$why}\n");

                return self::FAILED;
            }
            fwrite($this->out, "Sent. If nothing showed up, check System Settings > Notifications > Script Editor, and Focus\n");

            return self::OK;
        }
        $settings = new AlertSettings(new Meta($this->store));
        $change = null;
        if ($sub !== null) {
            if ($sub !== 'on' && $sub !== 'off') {
                throw new UsageError("Unknown alerts command: {$sub}");
            }
            $change = AlertKind::tryFrom($words[1] ?? '') ?? throw new UsageError("alerts {$sub} needs a kind: "
                . implode(', ', array_map(static fn(AlertKind $k): string => $k->value, AlertKind::cases())));
        }
        $json = isset(self::options($args, [], ['json'])['json']);
        if ($change !== null) {
            $settings->set($change, $sub === 'on');
        }
        if ($json) {
            $on = [];
            foreach (AlertKind::cases() as $kind) {
                $on[$kind->value] = $settings->isOn($kind);
            }
            fwrite($this->out, Json::encode($on, 'alerts') . "\n");

            return self::OK;
        }
        foreach (AlertKind::cases() as $kind) {
            fwrite($this->out, sprintf("%-18s %-4s %s\n", $kind->value, $settings->isOn($kind) ? 'on' : 'off', $kind->description()));
        }

        return self::OK;
    }

    private function runService(): RunService
    {
        return RunService::on($this->store, $this->clock, $this->bundles(), $this->lister ?? new ProcessGameLister());
    }

    /** Where the dashboard is: the URL clients use when it is set, this Mac's port otherwise. */
    private function dashboardUrl(): string
    {
        $url = $this->env['BOTFARM_SERVER_URL'] ?? '';

        return rtrim(is_string($url) && $url !== '' ? $url : 'http://localhost:8787', '/');
    }

    /**
     * Takes every `--name value` and `--name=value` out of `$args` (so the caller's other options
     * parse as usual) and returns the values.
     *
     * @param list<string> $args
     * @return list<string>
     */
    public static function repeated(array &$args, string $name): array
    {
        $values = [];
        $rest = [];
        while ($args !== []) {
            $arg = array_shift($args);
            if ($arg === "--{$name}") {
                $values[] = array_shift($args) ?? throw new UsageError("--{$name} needs a value");
            } elseif (str_starts_with($arg, "--{$name}=")) {
                $values[] = substr($arg, strlen($name) + 3);
            } else {
                $rest[] = $arg;
            }
        }
        $args = $rest;

        return $values;
    }

    /** @param array<string, string|true> $options */
    public static function whole(array $options, string $name): ?int
    {
        $value = self::string($options, $name);
        if ($value === null) {
            return null;
        }
        if (preg_match('/^-?\d{1,9}$/D', $value) !== 1) {
            throw new UsageError("--{$name} must be a whole number, got \"{$value}\"");
        }

        return (int) $value;
    }

    /** @param array<string, string|true> $options */
    private static function decimal(array $options, string $name): ?float
    {
        $value = self::string($options, $name);
        if ($value === null) {
            return null;
        }
        if (preg_match('/^\d{1,9}(\.\d{1,6})?$/D', $value) !== 1) {
            throw new UsageError("--{$name} must be a number, got \"{$value}\"");
        }

        return (float) $value;
    }

    /** @param list<string> $args after `project` */
    private function project(array $args): int
    {
        $sub = array_shift($args);
        $registry = new ProjectRegistry(new Projects($this->store), $this->clock);
        if ($sub === 'list') {
            $json = isset(self::options($args, [], ['json'])['json']);
            $projects = $registry->all();
            if ($json) {
                fwrite($this->out, Json::encode(array_map(self::projectJson(...), $projects), 'project list') . "\n");
            } elseif ($projects === []) {
                fwrite($this->out, "No projects. Register one with `farm project add <path>`.\n");
            } else {
                foreach ($projects as $p) {
                    fwrite($this->out, sprintf("%-20s %-32s %s\n", $p->name, $p->title ?? '', $p->repoPath));
                }
            }

            return self::OK;
        }
        if (!in_array($sub, ['add', 'show', 'refresh', 'remove'], true)) {
            throw new UsageError($sub === null ? 'project needs add, list, show, refresh or remove' : "Unknown project command: {$sub}");
        }
        $what = $sub === 'add' ? 'path' : 'name';
        $argument = array_shift($args);
        if ($argument === null || str_starts_with($argument, '--')) {
            throw new UsageError("project {$sub} needs a {$what}");
        }
        $options = self::options($args, $sub === 'refresh' ? ['path'] : [], $sub === 'remove' ? ['yes', 'json'] : ['json']);
        $json = isset($options['json']);

        if ($sub === 'remove') {
            return $this->removeProject($argument, isset($options['yes']), $json);
        }
        if ($sub === 'show') {
            return $this->printProject($registry->get($argument), $json, null);
        }
        if ($sub === 'refresh') {
            [$project, $changed] = $registry->refresh($argument, self::string($options, 'path'));

            return $this->printProject($project, $json, $changed);
        }

        return $this->printProject($registry->add($argument), $json, null);
    }

    private function removeProject(string $name, bool $yes, bool $json): int
    {
        $remover = new ProjectRemover($this->store, $this->clock, $this->bundles());
        $r = $yes ? $remover->remove($name) : $remover->plan($name);
        if ($json) {
            fwrite($this->out, Json::encode([
                'project' => $name, 'removed' => $yes, 'runs' => $r->runs, 'games' => $r->games, 'failures' => $r->failures,
                'clusters' => $r->clusters, 'notes' => $r->notes, 'unexported' => $r->unexported, 'clients' => $r->clients,
            ], 'project remove') . "\n");

            return self::OK;
        }
        fwrite($this->out, ($yes ? 'Removed' : 'This would remove') . " {$name}: {$r->runs} runs with {$r->games} games, {$r->failures} failures in {$r->clusters} clusters, {$r->notes} notes\n");
        if ($r->unexported > 0) {
            fwrite($this->out, "  {$r->unexported} results " . ($yes ? 'were' : 'are') . " not in the repo's runs.jsonl" . ($yes ? '' : ' yet (`farm export`)') . "\n");
        }
        if ($r->clients !== []) {
            fwrite($this->out, '  Its code ' . ($yes ? 'is being' : 'would be') . ' deleted on ' . implode(', ', $r->clients) . "\n");
        }
        fwrite($this->out, "  Not touched: {$r->project->repoPath}\n" . ($yes ? '' : "It can't be undone. To do it: farm project remove {$name} --yes\n"));

        return self::OK;
    }

    private function bundles(): BundleStore
    {
        return $this->bundleStore ?? new BundleStore(App::bundlesDir($this->env));
    }

    /** @param ?list<string> $changed what a refresh changed, null when it wasn't one */
    private function printProject(Project $p, bool $json, ?array $changed): int
    {
        if ($json) {
            fwrite($this->out, Json::encode(self::projectJson($p) + ($changed === null ? [] : ['changed' => $changed]), 'project') . "\n");

            return self::OK;
        }
        $bot = self::section($p->manifest, 'bot');
        $requires = self::section($p->manifest, 'requires');
        $results = self::section($p->manifest, 'results');
        $needs = array_filter([
            isset($requires['php']) ? 'php ' . self::text($requires['php']) : null,
            isset($requires['mysql']) ? 'mysql ' . self::text($requires['mysql']) : null,
            self::list($requires['extensions'] ?? null) !== '' ? 'extensions ' . self::list($requires['extensions'] ?? null) : null,
        ]);
        $lines = [
            ($changed === null ? '' : ($changed === [] ? 'Unchanged: ' : 'Refreshed (' . implode(', ', $changed) . '): ')) . "{$p->name}" . ($p->title === null ? '' : " · {$p->title}"),
            ['repo', $p->repoPath],
            ['added', Time::format($p->addedAt)],
            ['requires', $needs === [] ? 'nothing' : implode('; ', $needs)],
            ['list', self::list($bot['list'] ?? null, ' ')],
            ['worker', self::list($bot['worker'] ?? null, ' ')],
            ['batch', self::text($bot['batch_size'] ?? null) . ' games, ' . self::text($bot['job_timeout_s'] ?? null) . ' s per game, ~' . self::text($bot['worker_budget_mb'] ?? null) . ' MB per worker'],
            ['schema', self::text($bot['schema_prefix'] ?? null)],
            ['export', self::text($results['export_dir'] ?? null, 'off')],
            ['tally', self::list($results['tally'] ?? null) === '' ? 'round, end (default)' : self::list($results['tally'] ?? null)],
        ];
        foreach ($lines as $line) {
            fwrite($this->out, is_string($line) ? "{$line}\n" : sprintf("  %-9s %s\n", $line[0], $line[1]));
        }

        return self::OK;
    }

    /** @return array<string, mixed> */
    private static function projectJson(Project $p): array
    {
        return ['name' => $p->name, 'title' => $p->title, 'repo_path' => $p->repoPath, 'added_at' => Time::format($p->addedAt), 'manifest' => $p->manifest];
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private static function section(array $manifest, string $key): array
    {
        $value = $manifest[$key] ?? null;

        /** @var array<string, mixed> */
        return is_array($value) ? $value : [];
    }

    private static function text(mixed $value, string $none = ''): string
    {
        return is_scalar($value) ? (string) $value : $none;
    }

    private static function list(mixed $value, string $glue = ', '): string
    {
        return is_array($value) ? implode($glue, array_map(static fn(mixed $v): string => self::text($v), $value)) : '';
    }

    /** @param array<string, string|true> $options */
    private function enrollToken(array $options): int
    {
        $ttl = self::seconds('ttl', self::string($options, 'ttl') ?? '24h');
        $server = self::string($options, 'server') ?? (is_string($this->env['BOTFARM_SERVER_URL'] ?? null) ? $this->env['BOTFARM_SERVER_URL'] : '');
        if ($server === '') {
            $host = (new Tailscale($this->os ?? new SystemOs()))->status()?->host();
            $server = 'http://' . ($host ?? 'localhost') . ':' . Serve::port($this->env);
            if ($host === null) {
                fwrite($this->err, "farm: no --server or BOTFARM_SERVER_URL, and Tailscale isn't up; using {$server}, which only this Mac can reach\n");
            }
        }
        if (preg_match('#^https?://[^/\s]+/?$#', $server) !== 1) {
            throw new UsageError("--server must be like http://mac.tailnet.ts.net:8787, got \"{$server}\"");
        }
        $server = rtrim($server, '/');

        $created = (new Enrollment($this->store, $this->clock))->createToken($ttl);
        $token = $created['token'];
        $expires = Time::format($created['expires_at']);
        $install = "curl -fsSL '{$server}/install.sh?token={$token}' | bash";
        $enroll = "botfarm-agent enroll --server {$server} --token {$token} --name <name> [--location <where>]";

        if (isset($options['json'])) {
            fwrite($this->out, Json::encode(['token' => $token, 'expires_at' => $expires, 'install' => $install, 'enroll' => $enroll], 'enroll-token') . "\n");
        } else {
            fwrite($this->out, <<<TXT
                Enroll token, valid once until {$expires}:
                  {$token}

                Install and enroll a Linux or WSL client:
                  {$install}

                Or enroll an agent that is already installed:
                  {$enroll}

                TXT);
        }

        return self::OK;
    }

    /** @param resource $stream */
    private function usage($stream, int $code): int
    {
        fwrite($stream, self::USAGE_TEXT);

        return $code;
    }

    /**
     * `--name value`, `--name=value`, and flags.
     *
     * @param list<string> $args
     * @param list<string> $valued options that take a value
     * @param list<string> $flags options that don't
     * @return array<string, string|true>
     */
    public static function options(array $args, array $valued, array $flags): array
    {
        $options = [];
        while ($args !== []) {
            $arg = array_shift($args);
            if (preg_match('/^--([a-z][a-z-]*)(?:=(.*))?$/s', $arg, $m) !== 1) {
                throw new UsageError("Unexpected argument: {$arg}");
            }
            $name = $m[1];
            if (in_array($name, $flags, true) && !isset($m[2])) {
                $options[$name] = true;
            } elseif (in_array($name, $valued, true)) {
                $value = $m[2] ?? array_shift($args) ?? throw new UsageError("--{$name} needs a value");
                $options[$name] = $value;
            } else {
                throw new UsageError("Unknown option: --{$name}");
            }
        }

        return $options;
    }

    /** @param array<string, string|true> $options */
    public static function string(array $options, string $name): ?string
    {
        $value = $options[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /** `90s`, `30m`, `24h`, `7d` → seconds */
    public static function seconds(string $option, string $text): int
    {
        if (preg_match('/^([1-9]\d{0,5})([smhd])$/D', $text, $m) !== 1) {
            throw new UsageError("--{$option} must be like 30m, 24h or 7d, got \"{$text}\"");
        }

        return (int) $m[1] * ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$m[2]];
    }
}
