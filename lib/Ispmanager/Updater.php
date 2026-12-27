<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\Update\Release;
use SslPlugin\Update\SignatureUnavailableException;
use SslPlugin\Update\TrustedKeys;
use SslPlugin\Update\UpdateException;

/**
 * The signed self-update. Runs as root only: from the daily cron line, the administrator's Updates page (which starts
 * it in the background) or the command line (bin/update.php).
 *
 *   check()    reads the newest signed release description and remembers whether it is newer than this one
 *   install()  download -> size + SHA-256 of the package -> unpacked outside the plugin folder, every file checked
 *              against the signed list -> copy of the installed version kept -> the new version's own installer
 *              (data/ is never touched) -> health check -> on any failure the kept copy's installer puts it back
 *   rollback() puts the kept copy back (only if it is older: one step back, never further)
 *
 * Nothing is installed unchecked: no signature check = no update. No downgrades and no replays: a release must be
 * newer than what is installed. What happened is kept in data/update.json.
 */
final class Updater
{
    private readonly \Closure $log;

    public const SOURCE  = 'https://ggssl.com/cdn/releases/ispmanager-unified/';
    public const PRODUCT = 'autoinstallssl-ispmanager';
    public const NEEDED  = ['VERSION', 'scripts/install.sh', 'core/src/Autoload.php', 'bin/gate.php', 'bin/update.php'];
    public const WORK    = '/var/lib/autoinstallssl-update';
    public const STATE   = Plugin::DATA . '/update.json';

    /**
     * @param \Closure(string):?string $fetch reads an https address, null when it cannot
     * @param \Closure(string,string):bool $download saves an https address to a file, false when it cannot
     * @param \Closure(string[]):array{0:int,1:string} $run runs a command (no shell) -> exit code, output
     * @param string[] $trustedKeys
     * @param ?\Closure(string):void $log tests
     */
    public function __construct(
        private readonly \Closure $fetch,
        private readonly \Closure $download,
        private readonly \Closure $run,
        private readonly array $trustedKeys = TrustedKeys::KEYS,
        private readonly string $source = self::SOURCE,
        private readonly string $dir = Plugin::DIR,
        private readonly string $work = self::WORK,
        private readonly string $stateFile = self::STATE,
        ?\Closure $log = null,
    ) {
        $this->log = $log ?? Plugin::log(...);
    }

    /** @return array<string,mixed> last check, newest release, last install, a running update, the kept version */
    public function state(): array
    {
        $data = is_file($this->stateFile) ? json_decode((string)@file_get_contents($this->stateFile), true) : null;
        $data = is_array($data) ? $data : [];
        $data['installed'] = self::versionIn($this->dir);
        $data['running']   = $this->running();
        $data['available'] = is_string($data['latest'] ?? null) && $data['latest'] !== '' && self::isNewer($data['latest'], $data['installed']);
        $data['backup']    = self::versionIn($this->work . '/backup');

        return $data;
    }

    /** The daily automatic install: never a version the administrator went back from or that did not start (by hand still works) */
    public function autoInstallable(): bool
    {
        $state = $this->state();

        return $state['available'] && !$state['running'] && (string)$state['latest'] !== (string)($state['skip'] ?? '');
    }

    /** @return array<string,mixed> the state after the check */
    public function check(?int $now = null): array
    {
        $now = $now ?? time();
        try {
            $release = $this->latest();
            $this->remember(['checked_at' => $now, 'check_error' => '', 'latest' => $release->version(), 'notes' => $release->notes(), 'released' => $release->released()]);
        } catch (UpdateException | SignatureUnavailableException $e) {
            $this->remember(['checked_at' => $now, 'check_error' => $e->getMessage()]);
        }

        return $this->state();
    }

    /** @return array{ok:bool,message:string,from:string,to:string} */
    public function install(?int $now = null): array
    {
        $now  = $now ?? time();
        $from = self::versionIn($this->dir);
        $lock = $this->lock();
        if ($lock === null) {
            return $this->finish(false, 'An update is already running.', $from, '', $now, false, false);
        }
        $to = '';
        try {
            $release = $this->latest();
            $to      = $release->version();
            $this->remember(['checked_at' => $now, 'check_error' => '', 'latest' => $to, 'notes' => $release->notes(), 'released' => $release->released()]);
            if (!$release->newerThan($from)) {
                return $this->finish(false, 'Version ' . $to . ' is not newer than the installed ' . $from . '. Nothing was changed.', $from, $to, $now, false);
            }
            if ($release->minPhp() !== '' && version_compare(PHP_VERSION, $release->minPhp(), '<')) {
                return $this->finish(false, 'Version ' . $to . ' needs PHP ' . $release->minPhp() . '; the PHP here is ' . PHP_VERSION . '. Nothing was changed.', $from, $to, $now, false);
            }
            $stage = $this->prepare($release);
        } catch (UpdateException | SignatureUnavailableException $e) {
            return $this->finish(false, $e->getMessage(), $from, $to, $now, false);
        }

        // no background run starts from half-copied files: the scheduler's lock is held while the folder changes
        $runs = $this->holdRuns();
        if ($runs === null) {
            ($this->run)(['rm', '-rf', $stage]);

            return $this->finish(false, 'A background run of the plugin did not end in time. Nothing was changed; try again later.', $from, $to, $now, false);
        }
        try {
            // from here on the plugin folder changes: keep the installed version, install, check, undo on failure
            $backup  = $this->work . '/backup';
            $problem = $this->keep($backup);
            if ($problem !== '') {
                ($this->run)(['rm', '-rf', $stage]);

                return $this->finish(false, 'The installed version could not be kept as a copy: ' . $problem . ' Nothing was changed.', $from, $to, $now, false);
            }
            $problem = $this->put($stage, $to);
            ($this->run)(['rm', '-rf', $stage]);
            if ($problem === '') {
                return $this->finish(true, 'Version ' . $to . ' is installed.', $from, $to, $now, true);
            }
            $undo = $this->put($backup, $from);
        } finally {
            flock($runs, LOCK_UN);
            fclose($runs);
        }
        $this->remember(['skip' => $to]); // not tried again by the daily automatic install

        return $this->finish(false, $problem . ($undo === '' ? ' Version ' . $from . ' was put back.' : ' Putting version ' . $from . ' back failed too: ' . $undo . ' Install the plugin by hand.'), $from, $to, $now, true);
    }

    /** @return array{ok:bool,message:string,from:string,to:string} */
    public function rollback(?int $now = null): array
    {
        $now  = $now ?? time();
        $from = self::versionIn($this->dir);
        $to   = self::versionIn($this->work . '/backup');
        $lock = $this->lock();
        if ($lock === null) {
            return $this->finish(false, 'An update is already running.', $from, $to, $now, false, false);
        }
        if ($to === '' || !version_compare($to, $from, '<')) {
            return $this->finish(false, 'There is no earlier version to go back to.', $from, $to, $now, false, false);
        }
        $runs = $this->holdRuns();
        if ($runs === null) {
            return $this->finish(false, 'A background run of the plugin did not end in time. Nothing was changed; try again later.', $from, $to, $now, false);
        }
        try {
            $problem = $this->put($this->work . '/backup', $to);
        } finally {
            flock($runs, LOCK_UN);
            fclose($runs);
        }
        if ($problem === '') {
            ($this->run)(['rm', '-rf', $this->work . '/backup']); // one step back only
            $this->remember(['skip' => $from]); // the daily automatic install leaves this version alone
        }

        return $this->finish($problem === '', $problem === '' ? 'Version ' . $to . ' is installed again.' : $problem, $from, $to, $now, true);
    }

    /** The newest signed release description */
    private function latest(): Release
    {
        $json = ($this->fetch)($this->source . 'release.json');
        $sig  = ($this->fetch)($this->source . 'release.json.sig');
        if ($json === null || $sig === null) {
            throw new UpdateException('The update server could not be reached. Try again later.');
        }

        return Release::verified($json, $sig, $this->trustedKeys, self::PRODUCT, 'tar.gz', self::NEEDED);
    }

    /** Downloads and unpacks a release outside the plugin folder; every file is checked against the signed list */
    private function prepare(Release $release): string
    {
        if (!is_dir($this->work) && !@mkdir($this->work, 0700, true)) {
            throw new UpdateException('The work folder ' . $this->work . ' could not be made.');
        }
        @chmod($this->work, 0700);
        $package = $this->work . '/' . $release->asset();
        @unlink($package);
        if (!($this->download)($this->source . $release->version() . '/' . $release->asset(), $package)) {
            @unlink($package);
            throw new UpdateException('The package of version ' . $release->version() . ' could not be downloaded. Try again later.');
        }
        if (filesize($package) !== $release->size() || hash_file('sha256', $package) !== $release->sha256()) {
            @unlink($package);
            throw new UpdateException('The downloaded package is not the signed one (size or checksum differ). Nothing was installed.');
        }
        $stage = $this->work . '/stage';
        ($this->run)(['rm', '-rf', $stage]);
        @mkdir($stage, 0700);
        [$code, $out] = ($this->run)(['tar', '-xzf', $package, '-C', $stage, '--no-same-owner', '--no-same-permissions']);
        @unlink($package);
        try {
            if ($code !== 0) {
                throw new UpdateException('The package could not be unpacked: ' . self::short($out));
            }
            self::checkFiles($stage, $release->files());
            if (self::versionIn($stage) !== $release->version()) {
                throw new UpdateException('The package does not hold version ' . $release->version() . '. Nothing was installed.');
            }
        } catch (UpdateException $e) {
            ($this->run)(['rm', '-rf', $stage]);
            throw $e;
        }

        return $stage;
    }

    /**
     * Exactly the signed files: a file too many, a missing or changed one, or anything that is not a plain file or
     * folder (a link) stops it.
     *
     * @param array<string,string> $files path -> SHA-256
     */
    public static function checkFiles(string $stage, array $files): void
    {
        $found = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($stage, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $path = substr($item->getPathname(), strlen($stage) + 1);
            if ($item->isLink() || (!$item->isFile() && !$item->isDir())) {
                throw new UpdateException('The package holds a link or a special file (' . $path . '). Nothing was installed.');
            }
            if ($item->isFile()) {
                $found[str_replace('\\', '/', $path)] = true;
            }
        }
        foreach ($files as $path => $hash) {
            if (!isset($found[$path]) || hash_file('sha256', $stage . '/' . $path) !== $hash) {
                throw new UpdateException('A file of the package is missing or not the signed one (' . $path . '). Nothing was installed.');
            }
            unset($found[$path]);
        }
        if ($found !== []) {
            throw new UpdateException('The package holds a file that is not on the signed list (' . (string)array_key_first($found) . '). Nothing was installed.');
        }
    }

    /**
     * Runs a version's own installer (it swaps the code as a whole and leaves data/ alone) and asks the result for its
     * version.
     *
     * @return string '' when it runs and reports the version, otherwise what went wrong
     */
    private function put(string $from, string $version): string
    {
        [$code, $out] = ($this->run)(['/bin/bash', $from . '/scripts/install.sh']);
        if ($code !== 0) {
            return 'The installer of version ' . $version . ' stopped: ' . self::short($out);
        }
        [$code, $out] = ($this->run)(array_merge([PHP_BINARY], Plugin::INI, [$this->dir . '/bin/job.php', 'version']));
        if ($code !== 0 || !str_starts_with(trim($out), $version . ' ')) {
            return 'Version ' . $version . ' does not start (' . self::short($out) . ').';
        }

        return '';
    }

    /**
     * A copy of the installed version for going back: everything but data/ (settings and the TSS API credentials
     * stay in one place only; put() never touches data/ anyway).
     *
     * @return string '' when kept, otherwise what went wrong
     */
    private function keep(string $backup): string
    {
        ($this->run)(['rm', '-rf', $backup . '.new']);
        if (!@mkdir($backup . '.new', 0700, true)) {
            return 'the folder ' . $backup . '.new could not be made.';
        }
        foreach (scandir($this->dir) ?: [] as $entry) {
            if (in_array($entry, ['.', '..', 'data'], true)) {
                continue;
            }
            [$code, $out] = ($this->run)(['cp', '-a', $this->dir . '/' . $entry, $backup . '.new/' . $entry]);
            if ($code !== 0) {
                ($this->run)(['rm', '-rf', $backup . '.new']);

                return self::short($out);
            }
        }
        ($this->run)(['rm', '-rf', $backup]);
        ($this->run)(['mv', $backup . '.new', $backup]);

        return '';
    }

    /**
     * The scheduler's lock (data/scheduler.lock), waited for up to ten minutes: a cron run or a queued run ends first.
     *
     * @return resource|null
     */
    private function holdRuns()
    {
        if (!is_dir($this->dir . '/data')) {
            @mkdir($this->dir . '/data', 0755, true);
        }
        $handle = @fopen($this->dir . '/data/scheduler.lock', 'c');
        if ($handle === false) {
            return null;
        }
        $deadline = time() + 600;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (time() >= $deadline) {
                fclose($handle);

                return null;
            }
            sleep(1);
        }

        return $handle;
    }

    public static function versionIn(string $dir): string
    {
        $text = trim((string)@file_get_contents($dir . '/VERSION'));

        return preg_match('/^[0-9A-Za-z.+-]{1,40}$/D', $text) === 1 ? $text : '';
    }

    private static function isNewer(string $latest, string $installed): bool
    {
        return preg_match('/^\d+\.\d+\.\d+/', $installed) === 1 && version_compare($latest, $installed, '>');
    }

    /** @return resource|null held until the update ends */
    private function lock()
    {
        if (!is_dir($this->work)) {
            @mkdir($this->work, 0700, true);
        }
        $handle = @fopen($this->work . '/lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            return null;
        }

        return $handle;
    }

    private function running(): bool
    {
        if (!is_file($this->work . '/lock')) {
            return false;
        }
        $handle = @fopen($this->work . '/lock', 'r');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_SH | LOCK_NB);
        fclose($handle);

        return !$free;
    }

    /** @param array<string,mixed> $values */
    private function remember(array $values): void
    {
        $file = new JsonFile($this->stateFile);
        $file->locked(static function () use ($file, $values): void {
            $file->write(array_merge($file->read(), $values));
        });
    }

    /** @return array{ok:bool,message:string,from:string,to:string} */
    private function finish(bool $ok, string $message, string $from, string $to, int $now, bool $changed, bool $record = true): array
    {
        $result = ['ok' => $ok, 'message' => $message, 'from' => $from, 'to' => $to];
        if ($record) {
            $this->remember(['last' => $result + ['at' => $now, 'changed' => $changed]]);
            ($this->log)('update: ' . $message);
        }

        return $result;
    }

    private static function short(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

        return $text === '' ? 'no reason given.' : (strlen($text) > 300 ? substr($text, 0, 300) . '…' : rtrim($text, '.') . '.');
    }
}
