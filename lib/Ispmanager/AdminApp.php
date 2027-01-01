<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\Branding\Logo;
use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Whm\Overview;
use SslPlugin\Whm\Settings;

/**
 * The administrator's pages, made by root in bin/gate.php once Gate has confirmed the sign-in:
 *   ?page=             every customer's certificates, from the overview the scheduler keeps; POST do=run starts a run
 *   ?page=settings     test mode, branding, links, alert e-mails (the same checks as the other panels' plugins);
 *                      POST do=credentials: TheSSLStore reseller API credentials (root only), tried at once
 *   ?page=log          what the background runs did lately
 *   ?page=diagnostics  a text file for support, without secrets (diagnostics())
 *   ?page=update       the signed self-update; POST do=check / install / rollback (run in the background)
 */
final class AdminApp
{
    private readonly \Closure $log;

    /**
     * @param string $user the administrator who opened the page
     * @param ?\Closure(string,string):?bool $checkCredentials tests: environment + Authorization header -> accepted?
     * @param ?\Closure(string):void $log tests
     */
    public function __construct(
        private readonly FormGuard $guard,
        private readonly View $view,
        private readonly string $user = '',
        private readonly string $credentialsFile = Plugin::CREDENTIALS,
        private readonly ?\Closure $checkCredentials = null,
        ?\Closure $log = null,
    ) {
        $this->log = $log ?? Plugin::log(...);
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     */
    public function handle(string $method, array $query, array $post): string
    {
        return match ($query['page'] ?? '') {
            'settings' => $this->settings($method, $post),
            'log'      => $this->view->render('ispmanager/log', ['lines' => Plugin::tail(200), 'version' => Plugin::version()]),
            'update'   => $this->update($method, $post),
            default    => $this->overview($method, $post),
        };
    }

    /** @param array<string,mixed> $post */
    private function overview(string $method, array $post): string
    {
        $flash = null;
        if ($method === 'POST') {
            if (($post['do'] ?? '') !== 'run' || !$this->guard->accepts('run', $method, $post)) {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            } elseif (Plugin::background('scheduler.php', ['--now', '--sites'])) {
                ($this->log)('check of all customers started from the administrator page by ' . $this->user);
                $flash = ['tone' => 'success', 'title' => 'A run was started', 'text' => 'Every customer is checked now. Reload this page in a minute to see the result.'];
            } else {
                $flash = ['tone' => 'danger', 'title' => 'The run could not be started', 'text' => 'The next scheduled run will do the same within five minutes.'];
            }
        }
        $overview = Overview::load(Plugin::INDEX);
        $sandbox  = Settings::current(Plugin::CONFIG)['environment'] === 'sandbox';

        return $this->view->render('ispmanager/overview', [
            'admin'      => true,
            'flash'      => $flash,
            'rows'       => $overview->rows,
            'counts'     => $overview->counts,
            'writtenAt'  => $overview->writtenAt,
            'scheduled'  => is_file('/etc/cron.d/' . Plugin::ID),
            'sandbox'    => $sandbox,
            'tssReady'   => Credentials::load($this->credentialsFile)->pair($sandbox ? Environment::SANDBOX : Environment::PRODUCTION) !== null,
            'version'    => Plugin::version(),
            'newVersion' => ($update = self::updater()->state())['available'] ? (string)$update['latest'] : '',
        ]);
    }

    /** The file of ?page=diagnostics, null for every other request. @return array{name:string,type:string,body:string}|null */
    public function diagnostics(string $method, array $query): ?array
    {
        if ($method !== 'GET' || ($query['page'] ?? '') !== 'diagnostics') {
            return null;
        }
        $body = Diagnostics::text(Diagnostics::server(), Settings::current(Plugin::CONFIG), Credentials::load($this->credentialsFile), Overview::load(Plugin::INDEX), Plugin::tail(100, true), self::updater()->state());

        return ['name' => 'autoinstallssl-diagnostics-' . gmdate('Ymd-Hi') . '.txt', 'type' => 'text/plain; charset=utf-8', 'body' => $body];
    }

    /** @param array<string,mixed> $post */
    private function settings(string $method, array $post): string
    {
        $saved = Settings::current(Plugin::CONFIG);
        $state = ['values' => $saved, 'errors' => [], 'flash' => null, 'version' => Plugin::version(), 'logoUri' => Logo::dataUri(Plugin::DATA, $saved['logo'])]
            + $this->credentialState(Credentials::load($this->credentialsFile));
        if ($method === 'POST' && ($post['do'] ?? '') === 'credentials') {
            return $this->credentials($method, $post, $state);
        }
        if ($method !== 'POST') {
            return $this->view->render('ispmanager/settings', $state);
        }
        if (!$this->guard->accepts('settings', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'Nothing was saved', 'text' => 'The page was open for too long. Please check the form and save again.'];

            return $this->view->render('ispmanager/settings', $state);
        }
        $checked = Settings::fromForm($post);
        // the logo: kept, taken away, or replaced by the picture the page sent as text (the page takes no
        // uploaded files), checked and redrawn like any upload
        $checked['values']['logo'] = isset($post['logo_remove']) ? '' : $saved['logo'];
        $picture = null;
        $sent    = is_string($post['logo_data'] ?? null) ? trim($post['logo_data']) : '';
        if ($sent !== '') {
            $bytes = preg_match('#^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$#', $sent, $m) === 1 ? base64_decode($m[2], true) : false;
            try {
                $picture = Logo::prepare(is_string($bytes) ? $bytes : '');
            } catch (\InvalidArgumentException $e) {
                $checked['errors']['logo'] = $bytes === false ? 'The picture did not arrive. Please choose it again.' : $e->getMessage();
            }
        }
        $name = '';
        $state['values'] = $checked['values'];
        $state['errors'] = $checked['errors'];
        if ($checked['errors'] !== []) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'Nothing was saved.'];
        } elseif ($picture !== null && ($name = Logo::store($picture['bytes'], $picture['extension'], Plugin::DATA)) === '') {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The logo could not be written.'];
        } elseif (!Settings::save(['logo' => $picture !== null ? $name : $checked['values']['logo']] + $checked['values'], Plugin::CONFIG)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The settings file could not be written.'];
        } else {
            // the user pages run as each user and read it: readable, written by root only
            @chmod(Plugin::CONFIG, 0644);
            $state['values']['logo'] = $picture !== null ? $name : $checked['values']['logo'];
            Logo::clean(Plugin::DATA, $state['values']['logo']);
            $state['logoUri'] = Logo::dataUri(Plugin::DATA, $state['values']['logo']);
            ($this->log)('settings saved (test mode ' . ($checked['values']['environment'] === 'sandbox' ? 'on' : 'off') . ')');
            $state['flash'] = ['tone' => 'success', 'title' => 'Settings saved', 'text' => 'They apply to every customer from the next page view.'];
        }

        return $this->view->render('ispmanager/settings', $state);
    }

    /**
     * Saves TheSSLStore reseller API credentials (Partner Code + API key) for live and test, root only
     * (data/credentials.json, 0600). Per environment: a new pair replaces the saved one, an empty key keeps the saved
     * key for the same Partner Code, "remove" forgets the pair. Every saved pair is tried at once, so a typo shows.
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $state
     */
    private function credentials(string $method, array $post, array $state): string
    {
        if (!$this->guard->accepts('credentials', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'The credentials were not saved', 'text' => 'The page was open for too long. Please enter them again.'];

            return $this->view->render('ispmanager/settings', $state);
        }
        $text   = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        $now    = Credentials::load($this->credentialsFile);
        $next   = $now;
        $errors = [];
        foreach ([Environment::PRODUCTION, Environment::SANDBOX] as $mode) {
            $code = $text('tss_code_' . $mode);
            $key  = $text('tss_key_' . $mode);
            $old  = $now->pair($mode);
            if (isset($post['tss_remove_' . $mode])) {
                $next = $next->with($mode, null);
                continue;
            }
            if ($code === '' && $key === '') {
                continue;
            }
            if ($key === '' && $old !== null && $old['code'] === $code) {
                continue;
            }
            if ($key === '') {
                $errors['tss_key_' . $mode] = 'Please enter the API key that belongs to this Partner Code.';
                continue;
            }
            if (!Credentials::valid($code, $key)) {
                $errors['tss_code_' . $mode] = 'The Partner Code or the API key contains characters they never have. Please copy them again.';
                continue;
            }
            $next = $next->with($mode, ['code' => $code, 'key' => $key]);
        }
        if ($errors !== []) {
            $state['credentialErrors'] = $errors;
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'The credentials were not saved.'];

            return $this->view->render('ispmanager/settings', $state);
        }
        if (!$next->save($this->credentialsFile)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The credentials could not be saved', 'text' => 'The file could not be written.'];

            return $this->view->render('ispmanager/settings', $state);
        }
        @chmod($this->credentialsFile, 0600);

        $state  = $this->credentialState($next) + $state;
        $checks = [];
        foreach ([Environment::PRODUCTION => 'Live', Environment::SANDBOX => 'Test'] as $mode => $label) {
            $header = $next->header($mode);
            if ($header === null) {
                continue;
            }
            $result   = $this->tryCredentials($mode, $header);
            $checks[] = $label . ': ' . ($result === true ? 'accepted' : ($result === false ? 'NOT accepted - please check the Partner Code and the API key' : 'could not be tried now (no answer)'));
        }
        ($this->log)('TheSSLStore API credentials saved by ' . $this->user . ($checks !== [] ? ' (' . implode(', ', $checks) . ')' : ' (none kept)'));
        $refused = array_filter($checks, static fn (string $line): bool => str_contains($line, 'NOT'));
        $state['flash'] = [
            'tone'  => $refused !== [] ? 'warning' : 'success',
            'title' => 'Credentials saved',
            'text'  => $checks === [] ? 'No credentials are saved now.' : implode('. ', $checks) . '.',
        ];

        return $this->view->render('ispmanager/settings', $state);
    }

    /** @return array{credentialHints:array<string,string>,credentialCodes:array<string,string>,credentialErrors:array<string,string>} */
    private function credentialState(Credentials $credentials): array
    {
        return [
            'credentialHints'  => [Environment::PRODUCTION => $credentials->hint(Environment::PRODUCTION), Environment::SANDBOX => $credentials->hint(Environment::SANDBOX)],
            'credentialCodes'  => [Environment::PRODUCTION => (string)($credentials->pair(Environment::PRODUCTION)['code'] ?? ''), Environment::SANDBOX => (string)($credentials->pair(Environment::SANDBOX)['code'] ?? '')],
            'credentialErrors' => [],
        ];
    }

    private function tryCredentials(string $mode, string $header): ?bool
    {
        if ($this->checkCredentials !== null) {
            return ($this->checkCredentials)($mode, $header);
        }
        try {
            $answer = (new CurlTransport())->send('GET', (new Environment($mode))->baseFor(Token::VENDOR_TSS) . '/products', ['Accept: application/json', 'Authorization: ' . $header], null, 30);
        } catch (TransportException) {
            return null;
        }

        return $answer->status === 200 ? true : ($answer->status === 401 || $answer->status === 403 ? false : null);
    }

    /** @param array<string,mixed> $post */
    private function update(string $method, array $post): string
    {
        $flash = null;
        if ($method === 'POST') {
            $do = (string)($post['do'] ?? '');
            if (!in_array($do, ['check', 'install', 'rollback'], true) || !$this->guard->accepts('update:' . $do, $method, $post)) {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            } elseif (self::updater()->state()['running']) {
                $flash = ['tone' => 'info', 'title' => 'An update is already running', 'text' => 'Reload this page in a minute.'];
            } elseif (!Plugin::background('update.php', [$do])) {
                $flash = ['tone' => 'danger', 'title' => 'Nothing was started', 'text' => 'The update could not be started from this page. Run ' . Plugin::DIR . '/bin/update.php ' . $do . ' as root.'];
            } else {
                ($this->log)('update: ' . $do . ' started from the administrator page by ' . $this->user);
                if ($do === 'check') {
                    usleep(1500000); // usually done by now: the page shows the answer
                }
                $flash = match ($do) {
                    'check'   => ['tone' => 'success', 'title' => 'Looked for a new version', 'text' => 'If the answer is not shown yet, reload this page in a few seconds.'],
                    'install' => ['tone' => 'success', 'title' => 'The update was started', 'text' => 'It takes about a minute. Reload this page to see the result. The certificate pages keep working meanwhile.'],
                    default   => ['tone' => 'success', 'title' => 'Going back to the previous version', 'text' => 'It takes about a minute. Reload this page to see the result.'],
                };
            }
        }

        return $this->view->render('ispmanager/update', [
            'flash'     => $flash,
            'state'     => self::updater()->state(),
            'automatic' => Settings::current(Plugin::CONFIG)['updates'] === 'auto',
            'signing'   => \SslPlugin\Update\Signature::available(),
        ]);
    }

    /** Only reads the state here: checks and installs run in bin/update.php */
    private static function updater(): Updater
    {
        // a plain function: PHP 8.1 does not take "never" on an arrow function
        $none = static function (): never {
            throw new \LogicException('the page does not update');
        };

        return new Updater($none, $none, $none);
    }
}
