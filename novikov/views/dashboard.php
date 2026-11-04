<?php
declare(strict_types=1);
require_once __DIR__ . '/layout.php';

$page = ($page ?? 'dashboard') === 'audit' ? 'audit' : 'dashboard';
$base = (string) ($base ?? '');
$csrf = (string) ($csrf ?? '');
$admin = $admin ?? null;
$canAudit = (bool) ($canAudit ?? false);
$error = $error ?? null;
$logs = is_array($logs ?? null) ? $logs : [];
nt_workspace_start($page, $admin, $csrf, $base, $canAudit);
?>
<div class="page-heading">
    <div>
        <div class="eyebrow muted"><?= $page === 'audit' ? 'Accountability / Access history' : 'Operations / Environment' ?></div>
        <h1><?= $page === 'audit' ? 'Audit trail' : 'Operations overview' ?></h1>
        <p><?= $page === 'audit' ? 'Recorded administrator activity, as supplied by the application.' : 'Understand what is available. Know what is not.' ?></p>
    </div>
    <span class="status warning">Foundation release</span>
</div>
<?php if ($error !== null && $error !== ''): ?>
    <div class="error-notice" role="alert">
        <?= nt_e($error) ?>
        <a class="d-block mt-2" href="<?= nt_e(nt_url($base, $page === 'audit' ? 'audit' : '')) ?>">Reload this page</a>
    </div>
<?php endif; ?>

<?php if ($page === 'audit'): ?>
    <section class="panel" aria-labelledby="audit-title">
        <div class="panel-header">
            <h2 id="audit-title">Administrator activity</h2>
            <?php if ($canAudit): ?><span class="section-index"><?= nt_e(count($logs)) ?> displayed</span><?php endif; ?>
        </div>
        <?php if (!$canAudit): ?>
            <div class="empty-state">
                <div class="empty-icon"><?= nt_icon('lock') ?></div>
                <h2>Restricted to authorized roles.</h2>
                <p>Your account does not have permission to view the audit trail. Contact your system administrator if access is required.</p>
                <a class="text-link" href="<?= nt_e(nt_url($base, '')) ?>">Return to overview <?= nt_icon('arrow') ?></a>
            </div>
        <?php elseif ($logs === []): ?>
            <div class="empty-state">
                <div class="empty-icon"><?= nt_icon('audit') ?></div>
                <h2><?= $error ? 'Activity could not be loaded.' : 'No activity to display.' ?></h2>
                <p><?= $error ? 'Use the reload link above to try again. No sample records are shown.' : 'No audit records were returned. This view displays recorded events only; it does not generate sample activity.' ?></p>
                <a class="text-link" href="<?= nt_e(nt_url($base, '')) ?>">Return to overview <?= nt_icon('arrow') ?></a>
            </div>
        <?php else: ?>
            <div class="table-responsive" role="region" aria-label="Administrator activity records" tabindex="0">
                <table class="table">
                    <caption>Recorded timestamps are shown as stored. Displayed records are not a completeness or immutability guarantee.</caption>
                    <thead><tr><th scope="col">Event ID</th><th scope="col">Administrator</th><th scope="col">Action</th><th scope="col">Reason</th><th scope="col">Recorded at</th></tr></thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="mono"><?= nt_e($log['id'] ?? '') ?></td>
                                <td><?= nt_e($log['email'] ?? '') ?></td>
                                <td class="mono"><?= nt_e($log['action'] ?? '') ?></td>
                                <td><?= nt_e($log['reason'] ?? '') ?></td>
                                <td class="mono text-nowrap"><?= nt_e($log['created_at'] ?? '') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <p class="audit-note">Read-only view. Financial operations remain disabled. Audit access is subject to server-side authorization.</p>
<?php else: ?>
    <div class="safety-notice" role="note" aria-label="Financial operations disabled">
        <?= nt_icon('alert') ?>
        <div>
            <strong>This foundation must not accept funds.</strong>
            <p>Real-money deposits, investments and withdrawals are disabled. This is not a production-ready financial service.</p>
        </div>
    </div>
    <div class="overview-grid">
        <section class="panel network-panel" aria-labelledby="network-title">
            <span class="eyebrow">01 / Network boundary</span>
            <h2 id="network-title">Testnet. Nothing else.</h2>
            <p>BSC testnet 97 only. Network policy is not a live connection or a synchronization report.</p>
            <dl class="network-meta">
                <div><dt>PERMITTED CHAIN</dt><dd class="mono">97</dd></div>
                <div><dt>NETWORK</dt><dd>BSC testnet</dd></div>
                <div><dt>MAINNET</dt><dd>Not enabled</dd></div>
            </dl>
        </section>
        <section class="panel" aria-labelledby="financial-title">
            <div class="panel-header"><h2 id="financial-title">Real-money operations</h2><span class="section-index">02</span></div>
            <div class="restriction-list">
                <div class="restriction"><div><strong>Deposits</strong><small>No real-money acceptance</small></div><span class="status off">Disabled</span></div>
                <div class="restriction"><div><strong>Investments</strong><small>No product subscriptions</small></div><span class="status off">Disabled</span></div>
                <div class="restriction"><div><strong>Withdrawals</strong><small>No real-money payouts</small></div><span class="status off">Disabled</span></div>
            </div>
            <p class="financial-note">No financial actions are available in this console.</p>
        </section>
    </div>
    <div class="lower-grid">
        <section class="panel" aria-labelledby="integrations-title">
            <div class="panel-header"><h2 id="integrations-title">Integration availability</h2><span class="section-index">03</span></div>
            <?php
            $integrations = [
                ['telegram', 'Telegram', 'Bot handlers and customer messaging'],
                ['chain', 'Blockchain scanning', 'Deposit detection and chain reconciliation'],
                ['key', 'Custody / signing', 'Key custody and transaction authorization'],
                ['identity', 'KYC / AML', 'Identity verification and compliance screening'],
            ];
            foreach ($integrations as [$icon, $title, $description]):
            ?>
                <div class="integration-row">
                    <span class="integration-icon"><?= nt_icon($icon) ?></span>
                    <div><h3><?= nt_e($title) ?></h3><p><?= nt_e($description) ?></p></div>
                    <span class="status off">Not connected</span>
                </div>
            <?php endforeach; ?>
        </section>
        <section class="panel boundaries" aria-labelledby="scope-title">
            <div class="eyebrow muted mb-3">04 / Console scope</div>
            <h2 id="scope-title">Visibility, not execution.</h2>
            <p>This workspace exposes administrator access and environment boundaries. It does not provide trading, settlement or fund management.</p>
            <div class="boundary-item"><?= nt_icon('lock') ?><span>Administrator access is managed by the application.</span></div>
            <div class="boundary-item"><?= nt_icon('audit') ?><span>Recorded activity is available to authorized roles.</span></div>
            <div class="boundary-item"><?= nt_icon('shield') ?><span>Security, custody and compliance review are required before any real-money service.</span></div>
            <?php if ($canAudit): ?>
                <a class="text-link" href="<?= nt_e(nt_url($base, 'audit')) ?>">Review audit trail <?= nt_icon('arrow') ?></a>
            <?php endif; ?>
        </section>
    </div>
<?php endif; ?>
<?php nt_workspace_end(); ?>
