<?php
declare(strict_types=1);
require_once __DIR__ . '/layout.php';

$base = (string) ($base ?? '');
$csrf = (string) ($csrf ?? '');
$admin = $admin ?? null;
$canAudit = (bool) ($canAudit ?? false);
$error = $error ?? null;
$notice = $notice ?? null;
$data = is_array($data ?? null) ? $data : [];

$title = (string) ($data['title'] ?? 'Integrations & deposit readiness');
$migrationReady = (bool) ($data['migration_ready'] ?? false);
$encryptionReady = (bool) ($data['encryption_ready'] ?? false);
$fields = is_array($data['integration_fields'] ?? null) ? $data['integration_fields'] : [];
$network = is_array($data['network'] ?? null) ? $data['network'] : [];
$asset = is_array($data['asset_state'] ?? null) ? $data['asset_state'] : [];
$readiness = is_array($data['readiness'] ?? null) ? $data['readiness'] : [];
$issues = array_values(array_filter(array_map('strval', is_array($readiness['issues'] ?? null) ? $readiness['issues'] : []), static fn ($s) => $s !== ''));
$valid = (bool) ($readiness['valid'] ?? false);
$validatedAt = $readiness['validated_at'] ?? null;
$schedConfigured = (bool) ($readiness['scheduler_configured'] ?? false);
$schedObserved = (bool) ($readiness['scheduler_observed'] ?? false);

$chainId = (int) ($network['chain_id'] ?? 0);
$isMainnet = $chainId === 56;
$netLabel = (string) ($network['label'] ?? ($isMainnet ? 'BSC mainnet' : ($chainId === 97 ? 'BSC testnet' : 'Unknown network')));
$netKind = $isMainnet ? 'Mainnet' : ($chainId === 97 ? 'Testnet' : 'Unset');
$token = (string) ($network['token_contract'] ?? '');
$explorer = (string) ($network['explorer'] ?? '');
$namespace = (string) ($network['namespace'] ?? '');

$depEnabled = (bool) ($asset['enabled'] ?? false);
$cursor = $asset['cursor'] ?? null;
$confirmations = (int) ($asset['confirmations'] ?? 0);

$routeUrl = nt_url($base, 'integrations');
$canSubmit = $migrationReady;
$dis = $canSubmit ? '' : ' disabled aria-disabled="true"';

$sourceLabels = [
    'environment' => ['Environment', ' off'],
    'override' => ['Console override', ' good'],
    'default' => ['Default', ' off'],
    'missing' => ['Missing', ' bad'],
];
$groups = [];
foreach ($fields as $f) {
    if (!is_array($f) || ($f['key'] ?? '') === '') continue;
    $key = strtolower((string) $f['key']);
    // Never offer database, session or encryption key material here.
    if (preg_match('/(database|db_|session|encryption|app_key|master_key)/', $key)) continue;
    $groups[(string) ($f['group'] ?? 'General')][] = $f;
}

$csrfInput = static function () use ($csrf): string {
    return '<input type="hidden" name="csrf" value="' . nt_e($csrf) . '">';
};

nt_workspace_start('integrations', $admin, $csrf, $base, $canAudit);
?>
<link rel="stylesheet" href="<?= nt_e(nt_url($base, 'assets/integrations.css')) ?>">
<div class="page-heading">
    <div>
        <div class="eyebrow muted">Super Admin / Integrations</div>
        <h1><?= nt_e($title) ?></h1>
        <p>Deposit monitoring configuration for <?= nt_e($netLabel) ?>. Credentials are write-only. Signer and withdrawals remain disabled.</p>
    </div>
    <span class="status<?= $valid && $issues === [] ? ' good' : ' bad' ?>"><?= $valid && $issues === [] ? 'Last validation passed' : 'Not ready for deposits' ?></span>
</div>

<?php if ($error !== null && $error !== ''): ?>
    <div class="error-notice" role="alert"><?= nt_e($error) ?><a class="d-block mt-2" href="<?= nt_e($routeUrl) ?>">Reload this page</a></div>
<?php endif; ?>
<?php if ($notice !== null && $notice !== ''): ?>
    <div class="ops-notice" role="status"><?= nt_e($notice) ?></div>
<?php endif; ?>

<?php if (!$migrationReady || !$encryptionReady): ?>
    <section class="ig-setup" role="note" aria-labelledby="ig-setup-title">
        <h2 id="ig-setup-title">Setup prerequisites outstanding</h2>
        <ul>
            <?php if (!$migrationReady): ?><li><strong>Database migration not applied.</strong> Run the pending schema migration from the server shell. Until then, changes on this page are disabled and environment values are used read-only.</li><?php endif; ?>
            <?php if (!$encryptionReady): ?><li><strong>Credential encryption unavailable.</strong> The server encryption key is not configured in the hosting environment. Sensitive overrides cannot be stored until it is; key material is never entered or shown in this console.</li><?php endif; ?>
        </ul>
    </section>
<?php endif; ?>

<div class="ig-grid">
    <section class="panel ig-panel" aria-labelledby="ig-ready-title">
        <div class="panel-header"><h2 id="ig-ready-title">Readiness blockers</h2><span class="section-index"><?= count($issues) ?> open</span></div>
        <div class="ig-body">
            <?php if ($issues === []): ?>
                <p class="mb-0" style="font-size:13px"><?= $valid ? 'No blockers reported at the last validation.' : 'No blockers listed, but the configuration has not been validated. Run validation.' ?></p>
            <?php else: ?>
                <ul class="ig-blockers">
                    <?php foreach ($issues as $issue): ?><li><?= nt_icon('alert') ?><span><?= nt_e($issue) ?></span></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <div class="ig-signals">
                <div class="ig-signal"><span class="eyebrow muted">Validation</span><span class="status<?= $valid ? ' good' : ' bad' ?>"><?= $valid ? 'Passed' : 'Failed or not run' ?></span><div class="mono ig-help"><?= $validatedAt ? nt_e($validatedAt) : 'Never validated' ?></div></div>
                <div class="ig-signal"><span class="eyebrow muted">Scheduler configured</span><span class="status<?= $schedConfigured ? ' good' : ' warning' ?>"><?= $schedConfigured ? 'Configured' : 'Not configured' ?></span></div>
                <div class="ig-signal"><span class="eyebrow muted">Scheduler observed</span><span class="status<?= $schedObserved ? ' good' : ' warning' ?>"><?= $schedObserved ? 'Run observed' : 'No run observed' ?></span></div>
                <div class="ig-signal"><span class="eyebrow muted">Deposit intake</span><span class="status<?= $depEnabled ? ' good' : ' off' ?>"><?= $depEnabled ? 'Enabled' : 'Disabled' ?></span></div>
            </div>
            <p class="ig-caveat">A scheduler run being observed only shows the monitor executed. It is not proof that a real deposit has been detected, confirmed and credited. Verify with a small controlled transfer before relying on this network.</p>
            <div class="ig-actions">
                <form method="post" action="<?= nt_e($routeUrl) ?>"><?= $csrfInput() ?><input type="hidden" name="action" value="network_validate"><button class="ops-btn" type="submit"<?= $dis ?>>Validate configuration</button></form>
                <form method="post" action="<?= nt_e($routeUrl) ?>"><?= $csrfInput() ?><input type="hidden" name="action" value="monitor_run"><button class="ops-btn ghost" type="submit"<?= $dis ?>>Run bounded monitor catch-up</button></form>
            </div>
        </div>
    </section>

    <div class="ig-stack">
        <section class="panel ig-panel" aria-labelledby="ig-net-title">
            <div class="panel-header"><h2 id="ig-net-title">Network</h2><span class="ig-net-tag<?= $isMainnet ? ' mainnet' : '' ?>"><?= nt_e($netKind) ?></span></div>
            <div class="ig-body">
                <dl class="ig-kv">
                    <dt>Network</dt><dd><?= nt_e($netLabel) ?> <span class="mono">/ <?= nt_e($chainId ?: '—') ?></span></dd>
                    <dt>Token contract</dt><dd class="mono"><?= $token !== '' ? nt_e($token) : '<span class="ops-null">Not set</span>' ?></dd>
                    <dt>Explorer</dt><dd class="mono"><?= $explorer !== '' ? nt_e($explorer) : '<span class="ops-null">Not set</span>' ?></dd>
                    <dt>Namespace</dt><dd class="mono"><?= $namespace !== '' ? nt_e($namespace) : '<span class="ops-null">—</span>' ?></dd>
                </dl>
                <form method="post" action="<?= nt_e($routeUrl) ?>" class="mt-3">
                    <?= $csrfInput() ?><input type="hidden" name="action" value="network_select">
                    <label class="form-label" for="ig-chain">Active deposit network</label>
                    <div class="ig-inline">
                        <select id="ig-chain" class="form-select" name="chain_id"<?= $dis ?>>
                            <option value="97"<?= $chainId === 97 ? ' selected' : '' ?>>BSC testnet (97)</option>
                            <option value="56"<?= $isMainnet ? ' selected' : '' ?>>BSC mainnet (56) — real funds</option>
                        </select>
                        <button class="ops-btn" type="submit"<?= $dis ?>>Switch</button>
                    </div>
                    <small class="ig-help">Each network keeps its own cursor and records. Switching does not migrate deposits.</small>
                </form>
            </div>
        </section>

        <section class="panel ig-panel" aria-labelledby="ig-sign-title">
            <div class="panel-header"><h2 id="ig-sign-title">Signer &amp; withdrawals</h2><span class="status off">Disabled</span></div>
            <div class="ig-body"><p class="mb-0" style="font-size:13px">Outbound signing is not available in this release. No withdrawal can be broadcast from this console.</p></div>
        </section>
    </div>
</div>

<section class="panel ig-panel mb-3" aria-labelledby="ig-policy-title">
    <div class="panel-header"><h2 id="ig-policy-title">Deposit policy</h2><span class="section-index"><?= nt_e($netLabel) ?> · <?= nt_e($netKind) ?></span></div>
    <div class="ig-body">
        <form method="post" action="<?= nt_e($routeUrl) ?>">
            <?= $csrfInput() ?><input type="hidden" name="action" value="deposit_policy_save">
            <div class="ig-policy">
                <div><label class="form-label" for="ig-conf">Required confirmations</label><input id="ig-conf" class="form-control mono" type="number" name="confirmations" min="1" step="1" value="<?= nt_e($confirmations) ?>" required<?= $dis ?>></div>
                <div><label class="form-label" for="ig-cursor">Scan cursor (block)</label><input id="ig-cursor" class="form-control mono" type="number" name="scan_cursor" min="0" step="1" value="<?= $cursor === null ? '' : nt_e((int) $cursor) ?>" placeholder="Not started"<?= $dis ?>></div>
                <div><label class="form-label" for="ig-enabled">Deposit intake</label>
                    <select id="ig-enabled" class="form-select" name="enabled"<?= $dis ?>>
                        <option value="0"<?= !$depEnabled ? ' selected' : '' ?>>Disabled</option>
                        <option value="1"<?= $depEnabled ? ' selected' : '' ?>>Enabled</option>
                    </select></div>
            </div>
            <small class="ig-help">Moving the cursor backwards rescans blocks; moving it forwards skips them permanently.</small>
            <div class="ig-actions"><button class="ops-btn" type="submit"<?= $dis ?>>Save policy</button></div>
            <?php if (!$canSubmit): ?><div class="ig-disabled-note">Policy changes are disabled until the database migration is applied.</div><?php endif; ?>
        </form>
    </div>
</section>

<section class="panel ig-panel" aria-labelledby="ig-cred-title">
    <div class="panel-header"><h2 id="ig-cred-title">Integration settings</h2><span class="section-index"><?= count($fields) ?> keys</span></div>
    <?php if ($groups === []): ?>
        <div class="empty-state"><div class="empty-icon"><?= nt_icon('key') ?></div><h2>No integration settings reported.</h2><p>The application returned no configurable keys.</p></div>
    <?php endif; ?>
    <?php foreach ($groups as $group => $items): ?>
        <h3 class="ig-group-title"><?= nt_e($group) ?></h3>
        <?php foreach ($items as $i => $f):
            $key = (string) $f['key'];
            $sensitive = (bool) ($f['sensitive'] ?? false);
            $type = $sensitive ? 'password' : (string) ($f['type'] ?? 'text');
            $configured = (bool) ($f['configured'] ?? false);
            $source = (string) ($f['source'] ?? 'missing');
            [$srcLabel, $srcClass] = $sourceLabels[$source] ?? ['Unknown', ' off'];
            $editable = (bool) ($f['editable'] ?? false) && $canSubmit && !($sensitive && !$encryptionReady);
            $value = $sensitive ? '' : (string) ($f['value'] ?? '');
            $id = 'ig-f-' . preg_replace('/[^a-z0-9_-]/i', '', $key);
            $fdis = $editable ? '' : ' disabled aria-disabled="true"';
        ?>
            <div class="ig-row">
                <div class="ig-row-label">
                    <strong><?= nt_e($f['label'] ?? $key) ?></strong><code><?= nt_e($key) ?></code>
                    <div class="ig-row-meta">
                        <span class="status<?= $configured ? ' good' : ' bad' ?>"><?= $configured ? 'Configured' : 'Not configured' ?></span>
                        <span class="status<?= $srcClass ?>"><?= nt_e($srcLabel) ?></span>
                        <?php if ($sensitive): ?><span class="status off">Secret</span><?php endif; ?>
                    </div>
                </div>
                <form method="post" action="<?= nt_e($routeUrl) ?>">
                    <?= $csrfInput() ?><input type="hidden" name="action" value="integration_save"><input type="hidden" name="key" value="<?= nt_e($key) ?>">
                    <label class="visually-hidden" for="<?= nt_e($id) ?>"><?= nt_e($f['label'] ?? $key) ?></label>
                    <div class="ig-inline">
                        <?php if ($type === 'select' && !$sensitive): ?>
                            <select id="<?= nt_e($id) ?>" class="form-select" name="value"<?= $fdis ?>>
                                <?php foreach ((is_array($f['options'] ?? null) ? $f['options'] : []) as $ov => $ol): ?>
                                    <option value="<?= nt_e($ov) ?>"<?= (string) $ov === $value ? ' selected' : '' ?>><?= nt_e($ol) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($sensitive): ?>
                            <input id="<?= nt_e($id) ?>" class="form-control mono" type="password" name="value" value="" autocomplete="new-password" placeholder="<?= $configured ? 'Leave blank to keep current' : 'Enter value' ?>"<?= $fdis ?>>
                        <?php else: ?>
                            <input id="<?= nt_e($id) ?>" class="form-control mono" type="text" name="value" value="<?= nt_e($value) ?>" autocomplete="off"<?= $fdis ?>>
                        <?php endif; ?>
                        <button class="ops-btn" type="submit"<?= $fdis ?>>Save</button>
                    </div>
                    <small class="ig-help"><?= nt_e($f['help'] ?? '') ?><?= $sensitive ? ' Stored encrypted; never displayed. Blank keeps the existing value.' : '' ?><?= $sensitive && !$encryptionReady ? ' Disabled: encryption unavailable.' : '' ?></small>
                </form>
                <form method="post" action="<?= nt_e($routeUrl) ?>">
                    <?= $csrfInput() ?><input type="hidden" name="action" value="integration_reset"><input type="hidden" name="key" value="<?= nt_e($key) ?>">
                    <button class="ops-btn ghost" type="submit" title="Remove console override and use the environment value"<?= ($source === 'override' && $canSubmit) ? '' : ' disabled aria-disabled="true"' ?>>Use environment</button>
                </form>
            </div>
        <?php endforeach; ?>
    <?php endforeach; ?>
    <div class="ig-body" style="border-top:1px solid hsl(var(--border))">
        <form method="post" action="<?= nt_e($routeUrl) ?>" class="ig-inline" style="align-items:center">
            <?= $csrfInput() ?><input type="hidden" name="action" value="telegram_register">
            <button class="ops-btn ghost" type="submit"<?= $dis ?>><?= nt_icon('telegram') ?> Register Telegram webhook</button>
            <small class="ig-help m-0">Explicit registration only; nothing is registered automatically.</small>
        </form>
    </div>
</section>
<?php nt_workspace_end(); ?>
