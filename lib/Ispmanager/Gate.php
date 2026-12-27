<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/**
 * Who is asking. ISPmanager starts /mancgi/ scripts as root and does NOT check that anybody is signed in, so this
 * class is the plugin's sign-in:
 *
 *  1. The panel's own page (bin/open.php, started by the panel for a signed-in account) leaves a ticket: a random
 *     name, usable once, for TICKET_TTL seconds, from the address the account is signed in from.
 *  2. The page swaps the ticket for a cookie of its own. Only a hash of either is kept, in a folder only root reads.
 *  3. EVERY view asks the panel whether that very sign-in is still active for the same account and level. Signing
 *     out, a session the panel ended or "log in as" somebody else close the page at once.
 */
final class Gate
{
    public const COOKIE     = 'autoinstallssl';
    public const TICKET_TTL = 60;
    public const PAGE_TTL   = 43200;

    private readonly \Closure $session;

    /** @param \Closure(string):(array{user:string,level:int}|null)|null $session tests: who is signed in with this panel session */
    public function __construct(private readonly string $run = Plugin::RUN, ?\Closure $session = null)
    {
        $this->session = $session ?? Mgr::session(...);
    }

    /** For bin/open.php: a ticket for the account the panel says is signed in; '' when that cannot be confirmed. */
    public function ticket(string $panelSession, string $user, string $remote): string
    {
        $who = ($this->session)($panelSession);
        if ($who === null || $who['user'] !== $user) {
            return '';
        }
        $this->sweep();
        $ticket = bin2hex(random_bytes(32));

        return $this->file('tickets', $ticket)?->write(['session' => $panelSession, 'user' => $who['user'], 'level' => $who['level'], 'remote' => $remote, 'until' => time() + self::TICKET_TTL]) === true ? $ticket : '';
    }

    /** Swaps a ticket for the page's cookie; '' when the ticket is unknown, used, too old or from elsewhere. */
    public function enter(string $ticket, string $remote): string
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $ticket) !== 1) {
            return '';
        }
        $file = $this->file('tickets', $ticket);
        if ($file === null) {
            return '';
        }
        // whoever renames it has it: two requests with the same ticket never both get in
        $taken = $file->path() . '.' . bin2hex(random_bytes(6));
        if (!@rename($file->path(), $taken)) {
            return '';
        }
        $data = (new JsonFile($taken))->read();
        @unlink($taken);
        if ((int)($data['until'] ?? 0) < time() || !hash_equals((string)($data['remote'] ?? ''), $remote)) {
            return '';
        }
        $who = ($this->session)((string)($data['session'] ?? ''));
        if ($who === null || $who['user'] !== ($data['user'] ?? null) || $who['level'] !== ($data['level'] ?? null)) {
            return '';
        }
        $cookie = bin2hex(random_bytes(32));
        $kept   = ['session' => $data['session'], 'user' => $who['user'], 'level' => $who['level'], 'language' => Mgr::language($who['user']), 'until' => time() + self::PAGE_TTL];

        return $this->file('pages', $cookie)?->write($kept) === true ? $cookie : '';
    }

    /**
     * The account behind a page view, asked from the panel again each time.
     *
     * @return array{user:string,level:int,language:string,secret:string}|null null = nobody: show nothing
     */
    public function visitor(string $cookie): ?array
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $cookie) !== 1) {
            return null;
        }
        $file = $this->file('pages', $cookie);
        $data = $file?->read() ?? [];
        if ($data === [] || (int)($data['until'] ?? 0) < time()) {
            return null;
        }
        $who = ($this->session)((string)($data['session'] ?? ''));
        if ($who === null || $who['user'] !== ($data['user'] ?? null) || $who['level'] !== ($data['level'] ?? null)) {
            @unlink($file->path());

            return null;
        }

        // forms are tied to this page session by a value made from the cookie, never by the cookie itself: the
        // customer's own process gets it
        return $who + ['language' => (string)($data['language'] ?? 'en'), 'secret' => hash_hmac('sha256', 'autoinstallssl-forms', $cookie)];
    }

    public static function cookie(string $header): string
    {
        foreach (explode(';', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === self::COOKIE) {
                return $value;
            }
        }

        return '';
    }

    /** The panel's own session in the cookies its handler gets. */
    public static function panelSession(string $header): string
    {
        return preg_match('/(?:^|;\s*)ispmgrses5=([0-9a-f]{16,64})(?:;|$)/D', $header, $m) === 1 ? $m[1] : '';
    }

    private function file(string $kind, string $secret): ?JsonFile
    {
        $folder = $this->run . '/' . $kind;
        if (is_link($this->run) || is_link($folder) || (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder))) {
            return null;
        }
        if (fileowner($this->run) !== posix_geteuid() || fileowner($folder) !== posix_geteuid()) {
            return null;
        }
        @chmod($this->run, 0700);

        return new JsonFile($folder . '/' . hash('sha256', $secret) . '.json');
    }

    private function sweep(): void
    {
        foreach (['tickets' => self::TICKET_TTL, 'pages' => self::PAGE_TTL] as $kind => $keep) {
            foreach (glob($this->run . '/' . $kind . '/*') ?: [] as $file) {
                if (time() - (int)@filemtime($file) > $keep) {
                    @unlink($file);
                }
            }
        }
    }
}
