<?php

declare(strict_types=1);

/** The adapter's own tests: php tests/unit/run.php <folder of the build>. As root also the tests that start a customer's process. */

require $argv[1] . '/core/src/Autoload.php';

use SslPlugin\Ispmanager\Accounts;
use SslPlugin\Ispmanager\AdminApp;
use SslPlugin\Ispmanager\ApiException;
use SslPlugin\Ispmanager\Calls;
use SslPlugin\Ispmanager\Domains;
use SslPlugin\Ispmanager\Diagnostics;
use SslPlugin\Ispmanager\Gate;
use SslPlugin\Ispmanager\Keys;
use SslPlugin\Ispmanager\Page;
use SslPlugin\Ispmanager\PanelApi;
use SslPlugin\Ispmanager\Plugin;
use SslPlugin\Ispmanager\ProofZones;
use SslPlugin\Ispmanager\Queue;
use SslPlugin\Ispmanager\Rights;
use SslPlugin\Ispmanager\Scheduler;
use SslPlugin\Ispmanager\Sites;
use SslPlugin\Ispmanager\Updater;
use SslPlugin\Ispmanager\Worker;
use SslPlugin\Order\CertBundle;

$passed = $failed = 0;
function check(string $what, bool $ok): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    if (!$ok) {
        echo "FAIL  $what\n";
    }
}
$temp = sys_get_temp_dir() . '/ais-test-' . bin2hex(random_bytes(5));
mkdir($temp, 0700);

/** A panel that remembers what it was told. */
final class FakePanel implements Calls
{
    /** @var array<int,array{0:string,1:array<string,string>}> */
    public array $log = [];
    /** @var array<string,array<string,string>> */
    public array $certs = [];
    /** @var array<string,array<string,string>> */
    public array $sites = [];
    /** @var array<int,array<string,string>> */
    public array $records = [];

    public function call(string $call, array $params = []): array
    {
        $this->log[] = [$call, $params];
        switch ($call) {
            case 'sites':        return array_map(static fn (string $n, array $s): array => ['name' => $n, 'docroot' => $s['docroot'], 'secure' => $s['secure']], array_keys($this->sites), $this->sites);
            case 'site':         return $this->sites[$params['elid']] ?? throw new ApiException('no site');
            case 'use':          isset($this->certs[$params['ssl_cert']]) || throw new ApiException('no certificate');
                                 $this->sites[$params['elid']] = ['ssl_cert' => $params['ssl_cert'], 'secure' => 'on'] + $this->sites[$params['elid']];

                                 return [];
            case 'certificates': return array_map(fn (string $n): array => ['name' => $n, 'active' => in_array($n, array_column($this->sites, 'ssl_cert'), true) ? 'on' : 'off'], array_keys($this->certs));
            case 'certificate':  return $this->certs[$params['elid']] ?? throw new ApiException('no certificate');
            case 'add':          $this->certs[$params['crtname']] = ['crt' => $params['crt'], 'crtkey' => $params['key'], 'cacrt' => $params['cacrt'] ?? ''];

                                 return [];
            case 'delete':       unset($this->certs[$params['elid']]);

                                 return [];
            case 'zones':        return [['name' => 'one.test', 'dtype' => 'master'], ['name' => 'slave.test', 'dtype' => 'slave']];
            case 'records':      return $this->records;
            default:             return [];
        }
    }
}

/** @return array{0:string,1:string} certificate signed by a throw-away authority, key */
function certificate(string $name, int $days = 30): array
{
    static $ca = null;
    $conf = ['digest_alg' => 'sha256', 'private_key_bits' => 2048];
    if ($ca === null) {
        $caKey = openssl_pkey_new($conf);
        $ca    = [openssl_csr_sign(openssl_csr_new(['commonName' => 'Test CA'], $caKey, $conf), null, $caKey, 60, $conf), $caKey];
    }
    $key = openssl_pkey_new($conf);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key, $conf), $ca[0], $ca[1], $days, $conf, random_int(1, PHP_INT_MAX)), $pem);
    openssl_pkey_export($key, $keyPem);

    return [trim($pem), trim($keyPem)];
}

// ---------------------------------------------------------------- sign-in
$signedIn = ['aaaaaaaaaaaaaaaaaaaaaaaa' => ['user' => 'alice', 'level' => 16], 'bbbbbbbbbbbbbbbbbbbbbbbb' => ['user' => 'root', 'level' => 30]];
$gate     = new Gate($temp . '/run', static function (string $id) use (&$signedIn): ?array {
    return $signedIn[$id] ?? null;
});
$a = 'aaaaaaaaaaaaaaaaaaaaaaaa';
mkdir($temp . '/run', 0700);
check('no ticket without a sign-in', $gate->ticket('cccccccccccccccccccccccc', 'alice', '1.1.1.1') === '');
check('no ticket for another account', $gate->ticket($a, 'bob', '1.1.1.1') === '');
$ticket = $gate->ticket($a, 'alice', '1.1.1.1');
check('a ticket for the signed-in account', strlen($ticket) === 64);
check('neither the ticket nor the session is a file name', !str_contains(implode(' ', glob($temp . '/run/*/*') ?: []), $ticket));
check('a ticket from elsewhere is refused', $gate->enter($ticket, '2.2.2.2') === '');
check('a refused ticket is used up', $gate->enter($ticket, '1.1.1.1') === '');
$cookie = $gate->enter($gate->ticket($a, 'alice', '1.1.1.1'), '1.1.1.1');
check('a ticket gives a cookie', strlen($cookie) === 64);
$again = $gate->ticket($a, 'alice', '1.1.1.1');
$gate->enter($again, '1.1.1.1');
check('a ticket works once', $gate->enter($again, '1.1.1.1') === '');
$old = $gate->ticket($a, 'alice', '1.1.1.1');
$path = $temp . '/run/tickets/' . hash('sha256', $old) . '.json';
file_put_contents($path, json_encode(['until' => time() - 1] + json_decode(file_get_contents($path), true)));
check('an old ticket is refused', $gate->enter($old, '1.1.1.1') === '');
check('the visitor is the signed-in account', ($gate->visitor($cookie)['user'] ?? '') === 'alice' && $gate->visitor($cookie)['level'] === 16);
check('the page never gets the cookie itself', !str_contains(json_encode($gate->visitor($cookie)), $cookie));
foreach (['', 'x', str_repeat('0', 64), '../../etc/passwd', $cookie . "\n"] as $bad) {
    check('a wrong cookie is nobody: ' . substr($bad, 0, 10), $gate->visitor($bad) === null);
}
$signedIn[$a]['level'] = 30;
check('another level closes the page', $gate->visitor($cookie) === null);
$signedIn[$a]['level'] = 16;
check('and it stays closed', $gate->visitor($cookie) === null);
$cookie = $gate->enter($gate->ticket($a, 'alice', '1.1.1.1'), '1.1.1.1');
$signedIn[$a]['user'] = 'bob';
check('another account in the same session closes the page', $gate->visitor($cookie) === null);
$signedIn[$a]['user'] = 'alice';
$cookie = $gate->enter($gate->ticket($a, 'alice', '1.1.1.1'), '1.1.1.1');
unset($signedIn[$a]);
check('signing out closes the page', $gate->visitor($cookie) === null);
check('the panel session is read from the cookies', Gate::panelSession('a=1; ispmgrses5=' . $a . '; b=2') === $a && Gate::panelSession('xispmgrses5=' . $a) === '' && Gate::panelSession("ispmgrses5=$a\nx") === '');
[$command, $env] = \SslPlugin\Ispmanager\Mgr::command('session.newkey', ['username' => 'alice'], 20, ['key' => 'one-time-secret']);
check('a one-time key is never on a command line', !str_contains(implode(' ', $command), 'one-time-secret') && in_array('key=$AIS_VALUE_0', $command, true) && $env['AIS_VALUE_0'] === 'one-time-secret');
check('control characters are never handed to the panel', \SslPlugin\Ispmanager\Mgr::command('x', ['a' => "b\nc"], 20, []) === null && \SslPlugin\Ispmanager\Mgr::command('x', [], 20, ['a' => "b\0"]) === null);
check('a panel without a licence: an empty OK is not a success', !PanelApi::done('sslcert.setcrt', ['doc' => []]) && !PanelApi::done('sslcert.setcrt', []) && !PanelApi::done('sslcert.setcrt', ['doc' => ['$func' => 'nolicense.license']]) && PanelApi::done('sslcert.setcrt', ['doc' => ['$func' => 'sslcert.setcrt']]));
$me = \SslPlugin\Ispmanager\Posix::getpwuid(posix_geteuid());
check('stand-ins for the posix extension', \SslPlugin\Ispmanager\Posix::geteuid() === posix_geteuid() && $me === posix_getpwuid(posix_geteuid())
    && \SslPlugin\Ispmanager\Posix::getpwnam('nobody') === posix_getpwnam('nobody')
    && \SslPlugin\Ispmanager\Posix::getpwnam('0') === false && \SslPlugin\Ispmanager\Posix::getpwnam('no-such-user') === false && \SslPlugin\Ispmanager\Posix::getpwnam("root\nx") === false
    && \SslPlugin\Ispmanager\Posix::getpwuid(987654321) === false);
$sleeper = proc_open(['/usr/bin/setsid', '/usr/bin/sleep', '30'], [], $none);
usleep(200000);
$pid = proc_get_status($sleeper)['pid'];
check('stand-ins: a job group is ended, never everything', !\SslPlugin\Ispmanager\Posix::kill(-1, 9) && !\SslPlugin\Ispmanager\Posix::kill(0, 9) && \SslPlugin\Ispmanager\Posix::kill(-$pid, 9) && proc_close($sleeper) !== 0);
$unknown = false;
try {
    \SslPlugin\Ispmanager\Posix::geteuid('/nowhere');
} catch (\RuntimeException) {
    $unknown = true;
}
check('stand-ins: an unknown user stops the program', $unknown);
check('panel address', PanelApi::validAddress('192.0.2.10:1500') && PanelApi::validAddress('[2001:db8::1]:1500') && !PanelApi::validAddress('evil.example:1500') && !PanelApi::validAddress('1.2.3.4:1500/x') && !PanelApi::validAddress('999.2.3.4:1500'));

// ---------------------------------------------------------------- what a customer's process may ask
$asked  = null;
$rights = new Rights('alice', static function (string $function, array $params, bool $write) use (&$asked): array {
    $asked = [$function, $params, $write];

    return ['ok' => true, 'data' => []];
});
$allowed = static function (string $call, array $params = []) use ($rights, &$asked): bool {
    $asked = null;

    return ($rights->answer(['call' => $call, 'params' => $params])['ok'] ?? false) === true && $asked !== null;
};
[$pem, $key] = certificate('one.test');
check('list the websites', $allowed('sites') && $asked[0] === 'webdomain');
check('put a certificate on a website', $allowed('use', ['elid' => 'one.test', 'ssl_cert' => 'ais-one.test-0123456789ab']) && $asked[1] === ['elid' => 'one.test', 'ssl_cert' => 'ais-one.test-0123456789ab', 'secure' => 'on', 'sok' => 'ok']);
$event = static function (array $env): string {
    $dir = sys_get_temp_dir() . '/ais-event-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    file_put_contents("$dir/php", "#!/bin/sh\nshift\necho \"\$*\" > $dir/out.new; mv $dir/out.new $dir/out\n");
    chmod("$dir/php", 0700);
    file_put_contents("$dir/event.sh", str_replace('@PHP@', "$dir/php", (string)file_get_contents(dirname(__DIR__, 2) . '/scripts/event.sh')));
    $process = proc_open(['/bin/sh', "$dir/event.sh"], [], $pipes, null, $env + ['PATH' => '/usr/bin:/bin']);
    proc_close($process);
    for ($i = 0; $i < 10 && !is_file("$dir/out"); $i++) {
        usleep(50000);
        clearstatcache();
    }
    $out = is_file("$dir/out") ? trim((string)file_get_contents("$dir/out")) : '';
    array_map('unlink', glob("$dir/*") ?: []);
    rmdir($dir);

    return $out;
};
$saved = ['PARAM_func' => 'webdomain.edit', 'PARAM_sok' => 'ok', 'PARAM_owner' => 'alice', 'PARAM_name' => 'one.test', 'HTTP_USER_AGENT' => 'Mozilla/5.0'];
check('event: a saved website', $event($saved) === 'site alice one.test');
check('event: only opened, or the plugin itself', $event(['PARAM_sok' => ''] + $saved) === '' && $event(['HTTP_USER_AGENT' => PanelApi::AGENT] + $saved) === '');
check('add a certificate', $allowed('add', ['crtname' => 'ais-one.test-0123456789ab', 'crt' => $pem, 'key' => $key]));
check('an international website name', $allowed('site', ['elid' => 'müller.test']));
foreach ([
    'an unknown call'                  => ['user.edit', ['elid' => 'alice']],
    'a panel function by its own name' => ['webdomain.delete', ['elid' => 'one.test']],
    'a field that is not on the list'  => ['use', ['elid' => 'one.test', 'ssl_cert' => 'x', 'owner' => 'bob']],
    'another account'                  => ['sites', ['su' => 'bob']],
    'two websites at once'             => ['use', ['elid' => 'one.test, two.test', 'ssl_cert' => 'x']],
    'a line break in a name'           => ['site', ['elid' => "one.test\nsu=bob"]],
    'deleting the customer\'s own'     => ['delete', ['elid' => 'my-certificate']],
    'adding under a foreign name'      => ['add', ['crtname' => 'my-certificate', 'crt' => $pem, 'key' => $key]],
    'a certificate that is none'       => ['add', ['crtname' => 'ais-x', 'crt' => 'hello', 'key' => $key]],
    'a CNAME on a website\'s name'     => ['record_cname', ['plid' => 'one.test', 'name' => 'www', 'domain' => 'x.test.']],
    'deleting an MX record'            => ['record_delete', ['plid' => 'one.test', 'elid' => 'one.test. MX 10 mail.one.test.']],
    'deleting two records at once'     => ['record_delete', ['plid' => 'one.test', 'elid' => '_a.one.test. TXT  x, one.test. TXT  y']],
    'a quote in a TXT value'           => ['record_txt', ['plid' => 'one.test', 'name' => '_a', 'value' => 'a" "b']],
] as $what => [$call, $params]) {
    check('refused: ' . $what, !$allowed($call, $params) && $asked === null);
}
check('refused: not even a call', ($rights->answer(['call' => ['x']])['ok'] ?? true) === false && ($rights->answer([])['ok'] ?? true) === false);

// ---------------------------------------------------------------- a reseller sees their own customers only
file_put_contents($temp . '/index.json', json_encode(['written_at' => 5, 'accounts' => ['alice' => [['name' => 'a']], 'bob' => [['name' => 'b']], 'carol' => [['name' => 'c']]]]));
$users = ['alice' => ['owner' => 'r1', 'active' => true], 'bob' => ['owner' => 'r2', 'active' => true], 'carol' => ['owner' => '', 'active' => true]];
check('a reseller', array_keys((array)Accounts::overview('r1', $users, $temp . '/index.json')['accounts']) === ['alice']);
check('a reseller without customers', (array)Accounts::overview('r9', $users, $temp . '/index.json')['accounts'] === []);
check('the panel does not answer: nothing is shown', (array)Accounts::overview('r1', [], $temp . '/index.json')['accounts'] === []);
check('the administrator', count((array)Accounts::overview('', null, $temp . '/index.json')['accounts']) === 3);

// ---------------------------------------------------------------- websites
$panel        = new FakePanel();
$panel->sites = [
    'one.test'      => ['docroot' => '/www/one.test', 'secure' => 'off', 'aliases' => 'www.one.test alias.test', 'ssl_cert' => ''],
    'shop.one.test' => ['docroot' => '/www/shop', 'secure' => 'off', 'aliases' => '', 'ssl_cert' => ''],
    'evil.test'     => ['docroot' => '/www/../../bob', 'secure' => 'off', 'aliases' => '', 'ssl_cert' => ''],
];
$domains = new Domains($panel, '/var/www/alice/data');
check('folders', $domains->owner('one.test')['root'] === '/var/www/alice/data/www/one.test' && $domains->owner('evil.test')['root'] === '');
check('www, wildcard and alias belong to their website', $domains->owner('www.one.test')['name'] === 'one.test' && $domains->owner('*.one.test')['name'] === 'one.test' && $domains->owner('alias.test')['name'] === 'one.test');
check('a subdomain is its own website', $domains->owner('shop.one.test')['name'] === 'shop.one.test');
check('somebody else\'s name', $domains->owner('two.test') === null && $domains->owner('') === null);
check('an alias is offered as an extra name, www is not', $domains->extraNames() === ['alias.test']);

// ---------------------------------------------------------------- certificates
$sites = new Sites($panel, $domains);
check('no certificate', $sites->current('one.test') === null && $sites->fingerprint('one.test') === '');
$sites->install('one.test', $pem, $key, '');
check('installed', $sites->fingerprint('one.test') === CertBundle::fingerprintOf($pem) && $panel->sites['one.test']['secure'] === 'on');
$before      = $sites->current('one.test');
[$two, $k2]  = certificate('one.test');
$sites->install('one.test', $two, $k2, $pem);
check('replaced, with its chain', $sites->fingerprint('one.test') === CertBundle::fingerprintOf($two) && $sites->current('one.test')['chain'] === $pem);
check('put back', $sites->restore('one.test', $before) && $sites->fingerprint('one.test') === CertBundle::fingerprintOf($pem));
$panel->certs = array_diff_key($panel->certs, [$before['entry'] => 1]);
check('put back although it left the list', $sites->restore('one.test', $before) && isset($panel->certs[$before['entry']]));
$n = count($panel->log);
$sites->install('shop.one.test', $pem, $key, '');
check('the website itself decides which entry is used', $panel->sites['shop.one.test']['ssl_cert'] !== '' && $panel->sites['one.test']['ssl_cert'] === $before['entry']);
try {
    $sites->install('two.test', $pem, $key, '');
    check('not on somebody else\'s website', false);
} catch (ApiException) {
    check('not on somebody else\'s website', true);
}
check('a fresh unused certificate stays', $sites->tidy() === 0);
$keys = new Keys($temp . '/keys-store', $sites);
$new  = $keys->newKey();
check('a key file only its owner can read', $keys->keyExists($new['id']) && (fileperms($temp . '/keys-store/keys/' . $new['id'] . '.pem') & 0777) === 0600);
check('a key from the panel\'s list is found', ($keys->findKeyFor([$two])['text'] ?? '') === $k2);
check('a key name cannot leave the folder', !$keys->keyExists('../../etc/passwd'));

// ---------------------------------------------------------------- DNS
$panel->records = [['name' => 'one.test.', 'rtype' => 'ns', 'value' => 'ns1.host.test.', 'rkey' => 'x'], ['name' => '_abc.one.test.', 'rtype' => 'txt', 'value' => 'proof=1', 'rkey' => '_abc.one.test. TXT  proof=1']];
$zones = new ProofZones($panel, static fn (string $zone): array => ['NS1.host.test']);
check('a zone the internet asks here', $zones->authority('*.shop.one.test') === ['zone' => 'one.test', 'local' => true]);
check('a zone kept elsewhere', (new ProofZones($panel, static fn (): array => ['ns.other.test']))->authority('one.test')['local'] === false);
check('a secondary zone is not ours to change', $zones->authority('slave.test')['zone'] === '');
$n = count($panel->log);
$zones->place('one.test', '_abc.one.test', 'TXT', 'proof=1');
check('a record that is there is not added twice', !in_array('record_txt', array_column(array_slice($panel->log, $n), 0), true));
$zones->place('one.test', '_new.one.test', 'TXT', 'proof=2');
check('a TXT record', end($panel->log) === ['record_txt', ['plid' => 'one.test', 'name' => '_new', 'value' => 'proof=2']]);
$zones->place('one.test', '_c.www.one.test', 'CNAME', 'x.ca.test');
check('a CNAME record', end($panel->log) === ['record_cname', ['plid' => 'one.test', 'name' => '_c.www', 'domain' => 'x.ca.test.']]);
$zones->remove('one.test', '_abc.one.test', 'TXT', 'proof=1');
check('a record is removed by its own key', end($panel->log) === ['record_delete', ['plid' => 'one.test', 'elid' => '_abc.one.test. TXT  proof=1']]);

// ---------------------------------------------------------------- the background run
$ran = $lines = [];
mkdir($temp . '/home/alice/.sslplugin', 0700, true);
mkdir($temp . '/home/bob/.sslplugin', 0700, true);
mkdir($temp . '/home/carol', 0700, true);
$users['dave'] = ['owner' => '', 'active' => true];
$users['bob']['active'] = false;
$scheduler = new Scheduler($temp, static function (string $user) use (&$ran): array {
    $ran[] = $user;

    return ['status' => 'done', 'out' => '{"ran":true,"certificates":[{"name":"one.test","stage":"issued","installed":true}]}', 'err' => '', 'code' => 0];
}, static function () use (&$users): ?array {
    return $users;
}, static fn (string $user): string => $temp . '/home/' . $user, static function (string $line) use (&$lines): void {
    $lines[] = $line;
});
file_put_contents($temp . '/index.json', json_encode(['accounts' => ['gone' => [['name' => 'x.test']], 'bob' => [['name' => 'b.test', 'stage' => 'issued']]]]));
check('a run', $scheduler->run(false) && $ran === ['alice']);
$index = json_decode(file_get_contents($temp . '/index.json'), true)['accounts'];
check('removed accounts leave, switched-off ones keep their rows', array_keys($index) === ['alice', 'bob']);
$users = null;
check('what a run did is in the log', in_array('customer alice: 1 certificate(s) checked', $lines, true));
check('the panel does not answer: nothing is forgotten', !$scheduler->run(false) && json_decode(file_get_contents($temp . '/index.json'), true)['accounts'] === $index);

// ---------------------------------------------------------------- what the panel reported
$users = ['alice' => ['owner' => '', 'active' => true], 'bob' => ['owner' => '', 'active' => false]];
$args  = [];
$fails = false;
$busy  = new Scheduler($temp, static function (string $user, array $given) use (&$args, &$fails): array {
    $args[] = [$user, ...$given];

    return $fails ? ['status' => 'timeout', 'out' => '', 'err' => '', 'code' => 1] : ['status' => 'done', 'out' => '{"ran":true,"certificates":[]}', 'err' => '', 'code' => 0];
}, static function () use (&$users): ?array {
    return $users;
}, static fn (string $user): string => $temp . '/home/' . $user, static fn (): bool => true);
$queue = $busy->queue();
$queue->add('alice', ['sites' => true, 'look' => ['ONE.test', '--now', 'two.test']], 0, 1000);
$queue->add('alice', ['look' => ['two.test']], 10, 1000);
check('events of one customer are one entry', $queue->next() === 1010 && $queue->due(1009) === [] && $queue->due(1010) === ['alice']);
$queue->add('../x', ['sites' => true]);
$queue->add('bob', ['sites' => true], 0, 1000);
$queue->add('gone', [], 0, 1000);
$busy->drain(5);
check('one run, with the websites that were saved', $args === [['alice', 'run', '--sites', '--look=one.test', '--look=two.test']]);
check('nothing waits for switched-off and removed accounts', $queue->isEmpty());
$args  = [];
$fails = true;
$queue->add('alice', ['look' => ['one.test']]);
$busy->drain(5);
$left = json_decode(file_get_contents($temp . '/queue.json'), true);
check('a run that failed keeps what was reported, for later', count($args) === 1 && $left['alice']['look'] === ['one.test'] && $left['alice']['due'] > time() + 200);
$queue->add('alice', [], 100000, time());
check('a customer never waits longer than the first event allows', $queue->next() <= time() + 301);
$fails = false;
@unlink($temp . '/queue.json');
$queue->add('alice', ['look' => ['one.test']]);
$users = null;
$busy->drain(5);
check('the panel does not answer: the event stays', !$queue->isEmpty());
@unlink($temp . '/queue.json');

// ---------------------------------------------------------------- signed updates
if (function_exists('sodium_crypto_sign_keypair') && is_executable('/bin/bash')) {
    $pair = sodium_crypto_sign_keypair();
    $live = $temp . '/live';
    $cdn  = [];
    /** Puts a version with a working (or broken) installer on the pretended server. */
    $publish = static function (string $version, string $installer = '', array $change = [], ?string $key = null) use ($temp, $live, $pair, &$cdn): void {
        $src = $temp . '/src-' . bin2hex(random_bytes(3));
        foreach (['scripts', 'core/src', 'bin'] as $folder) {
            mkdir($src . '/' . $folder, 0755, true);
        }
        file_put_contents($src . '/VERSION', $version . "\n");
        file_put_contents($src . '/scripts/install.sh', $installer !== '' ? $installer : 'set -e; S=$(cd "$(dirname "$0")/.." && pwd); mkdir -p ' . $live . '/data; for p in bin core scripts VERSION; do rm -rf "' . $live . '/$p"; cp -r "$S/$p" ' . $live . "/; done\n");
        foreach (['core/src/Autoload.php', 'bin/gate.php', 'bin/update.php'] as $file) {
            file_put_contents($src . '/' . $file, "<?php\n");
        }
        file_put_contents($src . '/bin/job.php', '<?php echo trim(file_get_contents(dirname(__DIR__) . "/VERSION")), " (test)\n";');
        exec('tar -czf ' . $src . '.tar.gz -C ' . $src . ' VERSION scripts core bin');
        $files = [];
        foreach (['VERSION', 'scripts/install.sh', 'core/src/Autoload.php', 'bin/gate.php', 'bin/update.php', 'bin/job.php'] as $file) {
            $files[$file] = hash_file('sha256', $src . '/' . $file);
        }
        $asset = 'autoinstallssl-ispmanager.tar.gz';
        $json  = json_encode($change + ['format' => 1, 'product' => Updater::PRODUCT, 'version' => $version, 'released' => '', 'notes' => 'News', 'min_php' => '8.1', 'asset' => $asset, 'size' => filesize($src . '.tar.gz'), 'sha256' => hash_file('sha256', $src . '.tar.gz'), 'files' => $files]);
        $cdn   = ['release.json' => $json, 'release.json.sig' => json_encode(['key' => 'test', 'sig' => base64_encode(sodium_crypto_sign_detached($json, $key ?? sodium_crypto_sign_secretkey($pair)))]), $version . '/' . $asset => file_get_contents($src . '.tar.gz')];
        if (!is_dir($live)) {
            exec('bash ' . $src . '/scripts/install.sh');
        }
    };
    $publish('4.0.0');
    file_put_contents($live . '/data/config.json', 'kept');
    $updater = new Updater(
        static function (string $url) use (&$cdn): ?string {
            return $cdn[substr($url, 12)] ?? null;
        },
        static function (string $url, string $file) use (&$cdn): bool {
            return isset($cdn[substr($url, 12)]) && file_put_contents($file, $cdn[substr($url, 12)]) !== false;
        },
        static function (array $command): array {
            exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $out, $code);

            return [$code, implode("\n", $out)];
        },
        [base64_encode(sodium_crypto_sign_publickey($pair))],
        'https://cdn/',
        $live,
        $temp . '/work',
        $live . '/data/update.json',
        static fn (): bool => true,
    );
    check('the same version is no update', !$updater->check()['available'] && !$updater->install()['ok']);
    $publish('4.1.0');
    check('a newer signed version is offered', $updater->check()['available'] && $updater->state()['notes'] === 'News' && $updater->autoInstallable());
    check('and installed, settings kept', $updater->install()['ok'] && Updater::versionIn($live) === '4.1.0' && file_get_contents($live . '/data/config.json') === 'kept' && $updater->state()['backup'] === '4.0.0');
    check('going back works once', $updater->rollback()['ok'] && Updater::versionIn($live) === '4.0.0' && !$updater->rollback()['ok']);
    check('what was taken back is not installed by itself', $updater->check()['available'] && !$updater->autoInstallable());
    $publish('4.2.0', '', [], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
    check('a strange signature', !$updater->install()['ok'] && Updater::versionIn($live) === '4.0.0');
    $publish('4.2.0', '', ['product' => 'autoinstallssl-directadmin']);
    check('another panel\'s release', !$updater->install()['ok'] && Updater::versionIn($live) === '4.0.0');
    $publish('4.2.0', '', ['sha256' => str_repeat('0', 64)]);
    check('a changed package', !$updater->install()['ok'] && Updater::versionIn($live) === '4.0.0');
    $publish('4.2.0', "exit 3\n");
    $broken = $updater->install();
    check('a version that does not install is taken back', !$broken['ok'] && str_contains($broken['message'], '4.0.0 was put back') && Updater::versionIn($live) === '4.0.0' && !$updater->autoInstallable());
} else {
    echo "(no sodium: the tests of the updater were left out)\n";
}

// ---------------------------------------------------------------- the administrator's pages
$guard  = new \SslPlugin\Web\FormGuard('secret', 'root');
$view   = new \SslPlugin\View\View($argv[1] . '/core/templates', ['self' => Plugin::PAGE, 'guard' => $guard]);
$tried  = [];
$admin  = new AdminApp($guard, $view, 'root', $temp . '/credentials.json', static function (string $mode, string $header) use (&$tried): bool {
    $tried[] = $mode;

    return true;
}, static fn (): bool => true);
$form = static fn (string $action, array $fields): array => $fields + [$guard::FIELD => $guard->token($action)];
$html = $admin->handle('POST', ['page' => 'settings'], ['do' => 'credentials', 'tss_code_sandbox' => '123', 'tss_key_sandbox' => 'abcdef']);
check('a form without its mark saves nothing', str_contains($html, 'were not saved') && !is_file($temp . '/credentials.json'));
$html = $admin->handle('POST', ['page' => 'settings'], $form('credentials', ['do' => 'credentials', 'tss_code_sandbox' => '1234567', 'tss_key_sandbox' => 'abcdefghijkl9876']));
check('credentials are saved for root only and tried', $tried === ['sandbox'] && is_file($temp . '/credentials.json') && (fileperms($temp . '/credentials.json') & 0777) === 0600);
check('the key is never shown again', !str_contains($html, 'abcdefghijkl9876'));
$html = $admin->handle('POST', [], $form('settings', ['do' => 'run']));
check('a mark is good for its own action only', str_contains($html, 'Nothing was changed'));
$html = $admin->handle('GET', ['page' => 'log'], []) . $admin->handle('GET', ['page' => 'update'], []) . $admin->handle('GET', ['page' => 'settings'], []) . $admin->handle('GET', [], []);
check('every page is made', substr_count($html, '<h1') === 4 && !str_contains($html, 'DirectAdmin') && !str_contains($html, 'cPanel'));
file_put_contents($temp . '/job.log', "2026-12-27 10:00:00 run one\n2026-12-27 10:01:00 error two\nnonsense\n");
check('the log is read newest first', array_column(Plugin::tail(9, false, $temp . '/job.log'), 'text') === ['two', 'one'] && count(Plugin::tail(9, true, $temp . '/job.log')) === 1);
$text = Diagnostics::text(['PHP' => '8'], ['support_url' => 'https://secret.example'], \SslPlugin\Gateway\Credentials::load($temp . '/credentials.json'), \SslPlugin\Whm\Overview::load($temp . '/index.json'), Plugin::tail(9, true, $temp . '/job.log'), []);
check('diagnostics hold no secrets', str_contains($text, 'test saved') && str_contains($text, 'two') && !str_contains($text, 'abcdefghijkl9876') && !str_contains($text, 'secret.example'));

// ---------------------------------------------------------------- the frame around a page
$html = Page::html('<script>alert(1)</script>', 'isp.test:1500');
preg_match("/script-src 'nonce-([0-9a-f]{32})'/", $html, $m);
check('a script in the content does not get the mark', isset($m[1]) && str_contains($html, '<script>alert(1)</script>') && substr_count($html, $m[1]) === 3);
check('forms go to this page only', str_contains($html, 'form-action https://isp.test:1500/mancgi/autoinstallssl;'));
check('a browser names our origin when it sends a form', str_contains($html, "\r\nReferrer-Policy: same-origin\r\n"));
check('a strange Host header', str_contains(Page::html('', "x\r\nSet-Cookie: a=b"), "form-action 'none'"));

// ---------------------------------------------------------------- a customer's process
if (posix_geteuid() === 0) {
    $php  = [PHP_BINARY, '-r'];
    $user = 'nobody';
    $echo = static fn (array $request): array => ['ok' => true, 'data' => $request];
    $run  = static fn (string $code, string $input = '', float $time = 10): array => Worker::run($user, [...$php, $code], ['X' => 'y'], $input, microtime(true) + $time, $echo);
    $id   = $run('echo json_encode([posix_geteuid(), posix_getgid(), posix_getgroups(), getenv("SECRET"), stream_get_contents(STDIN)]);', str_repeat('a', 300000));
    $got  = json_decode($id['out'], true);
    $pw   = posix_getpwnam($user);
    check('runs as the customer, without root\'s groups', $id['status'] === 'done' && $got[0] === $pw['uid'] && $got[1] === $pw['gid'] && !in_array(0, $got[2], true));
    check('gets the whole request', strlen($got[4]) === 300000);
    $talk = $run('$q=fopen("php://fd/3","w");$a=fopen("php://fd/4","r");for($i=0;$i<50;$i++){fwrite($q,json_encode(["n"=>$i,"x"=>str_repeat("z",20000)])."\n");$r=json_decode(fgets($a),true);if($r["data"]["n"]!==$i)exit(3);}echo "ok";');
    check('questions and answers', $talk['out'] === 'ok');
    $slow = $run('sleep(30);', '', 1);
    check('stopped at the deadline', $slow['status'] === 'timeout' && $slow['out'] === '');
    check('never as root', Worker::run('root', ['/bin/id'], [], '', microtime(true) + 5, null)['status'] === 'not_started');
    $open = $run('foreach([5,6,7,8,9] as $n) if (@fopen("php://fd/$n","r")) exit(1); echo "closed";');
    check('no other open files reach it', $open['out'] === 'closed');
} else {
    echo "(not root: the tests of the customer's process were left out)\n";
}

exec('rm -rf ' . escapeshellarg($temp));
echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
