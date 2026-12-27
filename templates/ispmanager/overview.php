<?php
/**
 * The administrator's overview of every customer's certificates, or a reseller's of their own customers.
 * @var callable $e
 * @var bool $admin  root: with settings, log and updates
 * @var bool $all  read only, but every customer (an administrator other than root)
 * @var bool $sandbox
 * @var array<int,array<string,mixed>> $rows  account, name, names, label, tone, days, not_after, sites, problem, checked_at
 * @var array<string,int> $counts
 * @var int $writtenAt  when the scheduler last finished, 0 = never
 * @var string $version
 * The administrator's only: string $self, FormGuard $guard, ?array $flash, bool $scheduled, bool $tssReady, string $newVersion
 */
use SslPlugin\View\View;

$ago = static function (int $time): string {
    $seconds = max(0, time() - $time);

    return match (true) {
        $seconds < 90    => 'just now',
        $seconds < 5400  => round($seconds / 60) . ' minutes ago',
        $seconds < 86400 => round($seconds / 3600) . ' hours ago',
        default          => round($seconds / 86400) . ' days ago',
    };
};
?>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Overview</h1>
        <p class="sp-lead"><?= ($all ?? $admin) ? 'Certificates the customers on this server manage with the plugin.' : 'Certificates your customers manage with the plugin.' ?> To add one, sign in as the customer and open AutoInstall SSL there.<?= !$admin && ($all ?? false) ? ' Settings and updates are on the page of the administrator root.' : '' ?></p>
    </div>
<?php if ($admin): ?>
    <div class="sp-row">
        <a class="sp-btn" href="<?= $e($self . '?page=log') ?>">Log</a>
        <a class="sp-btn" href="<?= $e($self . '?page=settings') ?>">Settings</a>
        <a class="sp-btn" href="<?= $e($self . '?page=update') ?>">Updates</a>
        <form method="post" action="<?= $e($self) ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('run')) ?>">
            <input type="hidden" name="do" value="run">
            <button class="sp-btn sp-btn--primary" type="submit">Check all customers now</button>
        </form>
    </div>
<?php endif; ?>
</div>
<?php if ($admin && $flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>
<?php if ($admin && $newVersion !== ''): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => 'Version ' . $newVersion . ' is available', 'text' => 'See what is new and install it on the Updates page.', 'action' => '<a class="sp-btn" href="' . $e($self . '?page=update') . '">Updates</a>']) ?>
<?php endif; ?>
<?php if ($admin && !$tssReady): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'TheSSLStore tokens need your API credentials', 'text' => 'Customers with a TheSSLStore token are told the setup is not finished until you enter your reseller Partner Code and API key' . ($sandbox ? ' for the test environment' : '') . ' in Settings. GoGetSSL tokens work without them.', 'action' => '<a class="sp-btn" href="' . $e($self . '?page=settings') . '">Settings</a>']) ?>
<?php endif; ?>
<?php if ($admin && !$scheduled): ?>
<?= $this->part('notice', ['tone' => 'danger', 'title' => 'The scheduled task is missing', 'text' => 'Without it certificates only move on when a customer opens the page. Install the plugin again (same version) to put the task back (/etc/cron.d/autoinstallssl).']) ?>
<?php endif; ?>
<?php if ($sandbox && $admin): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'Test mode is on', 'text' => 'Tokens are checked against the test environment and certificates are not trusted by browsers. Switch it off in Settings before customers use the plugin.']) ?>
<?php endif; ?>
<?php if ($admin && $writtenAt > 0 && time() - $writtenAt > 3600): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'The background job has not finished a run for over an hour', 'text' => 'Last run: ' . gmdate('j M Y, H:i', $writtenAt) . ' UTC. Check /etc/cron.d/autoinstallssl.']) ?>
<?php endif; ?>

<div class="sp-stats">
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['certificates'] ?></span><span class="sp-stat__l">Certificates of <?= (int)$counts['accounts'] ?> <?= $counts['accounts'] === 1 ? 'customer' : 'customers' ?></span></div>
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['active'] ?></span><span class="sp-stat__l">Active</span></div>
    <div class="sp-stat"><span class="sp-stat__n"><?= (int)$counts['progress'] ?></span><span class="sp-stat__l">In progress</span></div>
    <div class="sp-stat<?= $counts['problems'] > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)$counts['problems'] ?></span><span class="sp-stat__l">Need attention</span></div>
    <div class="sp-stat<?= $counts['expiring'] > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)$counts['expiring'] ?></span><span class="sp-stat__l">End within 30 days</span></div>
    <div class="sp-stat<?= ($counts['renewals'] ?? 0) > 0 ? ' sp-stat--warn' : '' ?>"><span class="sp-stat__n"><?= (int)($counts['renewals'] ?? 0) ?></span><span class="sp-stat__l">Orders to renew</span></div>
</div>

<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle">No certificates yet</h2>
        <p class="sp-lead"><?= ($all ?? $admin) ? 'Nobody on this server has added a certificate yet.' : 'None of your customers has added a certificate yet.' ?> A certificate shows up here a few minutes after a customer adds a token.</p>
    </div>
</div>
<?php else: ?>
<div class="sp-card sp-list--whm">
    <div class="sp-list__head" aria-hidden="true">
        <span>Customer</span>
        <span>Domain</span>
        <span>Status</span>
        <span>Certificate expires</span>
        <span title="When the order was last read from the certificate service. Issued certificates are read once a day; the background job itself runs every five minutes.">Order last read</span>
    </div>
    <ul>
<?php foreach ($rows as $row): ?>
        <li class="sp-list__row">
            <div class="sp-list__cell"><span class="sp-list__label">Customer </span><strong><?= $e($row['account']) ?></strong></div>
            <div class="sp-list__cell">
                <?= $row['name'] !== '' ? $e($row['name']) : '<span class="sp-muted">No website chosen yet</span>' ?>
<?php if ($row['names'] > 1): ?>
                <span class="sp-muted">+<?= (int)$row['names'] - 1 ?> more</span>
<?php endif; ?>
            </div>
            <div class="sp-list__cell"><span class="sp-badge sp-badge--<?= $e($row['tone']) ?>"><?= $e($row['label']) ?></span></div>
            <div class="sp-list__cell"><span class="sp-list__label">Expires </span><?php if ($row['not_after'] > 0): ?><?= $e(View::date($row['not_after'])) ?><?php if ($row['days'] !== null && $row['days'] <= 30): ?> <span class="sp-muted">(<?= $row['days'] < 0 ? 'ended' : (int)$row['days'] . ' days' ?>)</span><?php endif; ?><?php else: ?><span class="sp-muted">Not installed</span><?php endif; ?><?php if (($row['order_days'] ?? null) !== null && $row['order_days'] <= 30): ?><div class="sp-list__sub"><span><?= $row['order_days'] < 0 ? 'Order ended ' : 'Order ends ' ?><?= $e(View::date($row['order_ends'])) ?>: needs a renewal</span></div><?php endif; ?></div>
            <div class="sp-list__cell"><span class="sp-list__label">Checked </span><?= $row['checked_at'] > 0 ? $e($ago($row['checked_at'])) : '<span class="sp-muted">Never</span>' ?></div>
<?php if ($row['problem'] !== ''): ?>
            <p class="sp-list__problem"><?= $e($row['problem']) ?></p>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?> &middot; <?= $writtenAt > 0 ? 'Background job last finished ' . $e($ago($writtenAt)) : 'The background job has not finished a run yet' ?></p>
