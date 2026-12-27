<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\Worker\Index;

/**
 * Root's background run (cron, every five minutes): starts one job per customer who uses the plugin, as that customer,
 * and keeps what the jobs report for the administrators' and resellers' overview.
 *
 * One run at a time. A run starts no new job after CYCLE seconds; whoever ran longest ago goes first, so a customer
 * whose job hangs delays the others by one run at most.
 */
final class Scheduler
{
    public const TIMEOUT = 280;
    public const CYCLE   = 255;
    /** a process that works through the queue ends after this many seconds; the cron run takes what is left */
    public const DRAIN   = 900;

    private readonly \Closure $job;
    private readonly \Closure $users;
    private readonly \Closure $home;
    private readonly \Closure $log;

    /**
     * @param \Closure(string,string[],float):array{status:string,out:string,err:string,code:int}|null $job tests
     * @param \Closure():(array<string,array{owner:string,active:bool}>|null)|null $users tests
     * @param \Closure(string):string|null $home tests: the account's home, '' when it has none
     * @param \Closure(string,string=):void|null $log tests
     */
    public function __construct(private readonly string $data = Plugin::DATA, ?\Closure $job = null, ?\Closure $users = null, ?\Closure $home = null, ?\Closure $log = null)
    {
        $this->job   = $job ?? static fn (string $user, array $args, float $deadline): array => Worker::run($user, array_merge(Plugin::php('job.php'), $args), ['SSLPLUGIN_LANGUAGE' => Mgr::language($user)], '', $deadline, (new Rights($user))->answer(...));
        $this->log   = $log ?? Plugin::log(...);
        $this->users = $users ?? Mgr::users(...);
        $this->home  = $home ?? static function (string $user): string {
            $account = posix_getpwnam($user);

            return $account === false || $account['uid'] === 0 ? '' : $account['dir'];
        };
    }

    public function queue(): Queue
    {
        return new Queue($this->data . '/queue.json');
    }

    /**
     * Works through what the panel reported while anything waits. Returns at once when another process does so already:
     * that one sees the new entry.
     */
    public function drain(int $seconds = self::DRAIN): void
    {
        $lock = @fopen($this->data . '/drain.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        $until = time() + $seconds;
        try {
            while (time() < $until && ($next = $this->queue()->next()) !== null) {
                if ($next > time()) {
                    sleep(min(5, $next - time()));
                    continue;
                }
                $user = $this->queue()->due(time())[0] ?? '';
                if ($user === '' || !$this->run(false, $user, true)) {
                    return; // the panel does not answer: the next cron run takes the entry
                }
                $this->queue()->take($user, time()); // a removed account: nothing took it
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return bool false when another run is going on or the panel did not list its accounts */
    public function run(bool $sites, string $only = '', bool $wait = false): bool
    {
        $lock = @fopen($this->data . '/scheduler.lock', 'c');
        if ($lock === false || !flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            return false;
        }
        try {
            $users = ($this->users)();
            if ($users === null) {
                ($this->log)('scheduler: ISPmanager did not list its accounts, the next run tries again', 'error');

                return false;
            }
            $known    = (new JsonFile($this->data . '/index.json'))->read();
            $accounts = is_array($known['accounts'] ?? null) ? $known['accounts'] : [];
            $file     = new JsonFile($this->data . '/turns.json');
            $turns    = array_map('intval', $file->read());
            // an account that was removed leaves the overview; one that is switched off keeps its rows
            $accounts = array_intersect_key($accounts, $users);
            $turns    = array_intersect_key($turns, $users);
            $names    = array_map('strval', array_keys($users));
            usort($names, static fn (string $a, string $b): int => [$turns[$a] ?? 0, $a] <=> [$turns[$b] ?? 0, $b]);
            $end = microtime(true) + self::CYCLE;
            foreach ($names as $user) {
                if ($only !== '' && $user !== $only) {
                    continue;
                }
                if (!$users[$user]['active']) {
                    $this->queue()->take($user, time());
                    continue;
                }
                $home = ($this->home)($user);
                // no folder of the plugin in the home: nothing to do (is_dir only looks, root opens nothing in there)
                if ($home === '' || !is_dir($home . '/.sslplugin')) {
                    unset($accounts[$user]);
                    $this->queue()->take($user, time());
                    continue;
                }
                if (microtime(true) >= $end) {
                    ($this->log)('scheduler: the run was cut short, the rest goes first next time');
                    break;
                }
                $turns[$user] = time();
                $queued = $this->queue()->take($user, time()) ?? ['sites' => false, 'look' => []];
                $this->runUser($user, $sites || $queued['sites'], $queued['look'], min($end, microtime(true) + self::TIMEOUT), $accounts);
            }
            $file->write($turns);
            ksort($accounts);
            Index::write($accounts, $this->data . '/index.json');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return true;
    }

    /**
     * @param string[] $look websites whose certificate is compared at once
     * @param array<string,mixed> $accounts changed in place
     */
    private function runUser(string $user, bool $sites, array $look, float $deadline, array &$accounts): void
    {
        $result = ($this->job)($user, array_merge(['run'], $sites ? ['--sites'] : [], array_map(static fn (string $site): string => '--look=' . $site, $look)), $deadline);
        $report = $result['status'] === 'done' ? json_decode($result['out'], true) : null;
        if (!is_array($report)) {
            ($this->log)('customer ' . $user . ': no usable report (' . $result['status'] . ')' . (trim($result['err']) !== '' ? ': ' . substr(trim($result['err']), 0, 300) : ''), 'error');

            if ($sites || $look !== []) {
                $this->queue()->add($user, ['sites' => $sites, 'look' => $look], 300); // what the panel reported is not lost
            }

            return; // the rows of the last good run stay
        }
        if (trim($result['err']) !== '') {
            ($this->log)('customer ' . $user . ': ' . substr(trim($result['err']), 0, 300), 'error');
        }
        $rows = Index::clean($report);
        if ($rows === []) {
            unset($accounts[$user]);
        } else {
            $accounts[$user] = $rows;
        }
        if (!empty($report['ran'])) {
            ($this->log)('customer ' . $user . ': ' . count($rows) . ' certificate(s) checked');
        }
    }
}
