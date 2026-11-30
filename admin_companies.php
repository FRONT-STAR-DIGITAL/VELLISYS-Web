<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_platform();

if (isset($_GET['new']) || isset($_GET['signup'])) {
    $to = 'admin_company_new.php';
    if (!empty($_GET['signup'])) {
        $to .= '?signup=' . (int) $_GET['signup'];
    }
    redirect($to);
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    $tid = (int) post('company_id');

    if ($action === 'create_testing') {
        $ownerId = (int) post('testing_owner_id');
        $made = sales_create_testing_company([
            'name' => post('name'),
            'contact_name' => post('contact_name'),
            'phone' => post('phone'),
            'city' => post('city'),
            'address' => post('address'),
            'nature_of_business' => post('nature_of_business'),
            'testing_owner_id' => $ownerId,
            'user_email' => post('user_email'),
            'days' => (int) post('days') ?: sales_testing_default_days(),
            'enabled_kinds' => $_POST['enabled_kinds'] ?? [],
        ], (int) $user['id'], true);
        if (empty($made['ok'])) {
            $error = (string) ($made['error'] ?? 'Could not create testing company.');
        } else {
            flash(
                $made['name'] . ' created. Desk login '
                . $made['email'] . ' - password ' . $made['password'] . '.'
            );
            redirect('admin_company.php?id=' . (int) $made['company_id']);
        }
    } elseif ($action === 'testing_extend') {
        $days = (int) post('days');
        if ($days === 0) {
            $days = 7;
        }
        $done = sales_adjust_testing_days($tid, $days);
        flash(empty($done['ok']) ? ($done['error'] ?? 'Failed') : 'Testing time updated to ' . format_date((string) ($done['expires_at'] ?? '')), empty($done['ok']) ? 'err' : 'ok');
        redirect('admin_companies.php?tab=testing');
    } elseif ($action === 'testing_set_expiry') {
        $done = sales_set_testing_expiry($tid, post('testing_expires_at'));
        flash(empty($done['ok']) ? ($done['error'] ?? 'Failed') : 'Testing end date saved.', empty($done['ok']) ? 'err' : 'ok');
        redirect('admin_companies.php?tab=testing');
    } elseif ($action === 'testing_set_login') {
        $done = sales_testing_set_login($tid, post('desk_email'), post('reset_password') !== '');
        flash(empty($done['ok']) ? ($done['error'] ?? 'Failed') : ('Desk login updated to ' . ($done['email'] ?? '') . (post('reset_password') !== '' ? ' · password Folio2026' : '')), empty($done['ok']) ? 'err' : 'ok');
        redirect('admin_companies.php?tab=testing');
    } elseif ($action === 'testing_promote') {
        // Promote needs email + keep/clean choices on the company page.
        redirect('admin_company.php?id=' . $tid . '#promote-onboard');
    } elseif ($action === 'testing_delete') {
        $confirm = trim(post('delete_confirm'));
        $co = db_one('SELECT name FROM companies WHERE id = ? AND testing_mode = 1', 'i', [$tid]);
        if (!$co || $confirm !== (string) $co['name']) {
            flash('Type the company name exactly to delete.', 'err');
            redirect('admin_companies.php?tab=testing');
        }
        $gone = platform_delete_company($tid);
        flash(empty($gone['ok']) ? ($gone['error'] ?? 'Could not delete.') : ($co['name'] . ' deleted.'), empty($gone['ok']) ? 'err' : 'ok');
        redirect('admin_companies.php?tab=testing');
    } elseif ($action === 'extend_days') {
        $days = (int) post('extend_days');
        if ($days === 0) {
            $days = 7;
        }
        $co = $tid > 0 ? db_one('SELECT id, name FROM companies WHERE id = ?', 'i', [$tid]) : null;
        if (!$co) {
            flash('Company not found.', 'err');
        } else {
            $done = function_exists('company_extend_expiry_days')
                ? company_extend_expiry_days($tid, $days)
                : ['ok' => false, 'error' => 'Extend helper missing.'];
            if (empty($done['ok'])) {
                flash((string) ($done['error'] ?? 'Could not extend.'), 'err');
            } else {
                $sign = $days >= 0 ? '+' : '';
                flash(
                    $co['name'] . ' access ' . $sign . $days . ' day' . (abs($days) === 1 ? '' : 's')
                    . ' · until ' . format_date((string) ($done['expires_at'] ?? '')) . '.'
                );
            }
        }
        redirect('admin_companies.php?tab=expiring');
    }
}

try {
    $companies = db_all(
        'SELECT c.*,
                sa.name AS sales_agent_name,
                (SELECT COUNT(*) FROM users u WHERE u.company_id = c.id) AS users,
                (SELECT COUNT(*) FROM documents d WHERE d.company_id = c.id) AS docs
         FROM companies c
         LEFT JOIN users sa ON sa.id = c.sales_agent_id AND sa.role = \'sales_agent\'
         WHERE COALESCE(c.testing_mode, 0) = 0
         ORDER BY c.id DESC'
    );
} catch (Throwable $e) {
    $companies = db_all(
        'SELECT c.*,
                (SELECT COUNT(*) FROM users u WHERE u.company_id = c.id) AS users,
                (SELECT COUNT(*) FROM documents d WHERE d.company_id = c.id) AS docs
         FROM companies c
         WHERE COALESCE(c.testing_mode, 0) = 0
         ORDER BY c.id DESC'
    );
}
$testing = function_exists('admin_testing_companies') ? admin_testing_companies() : [];
$agents = function_exists('sales_agents') ? sales_agents(true) : [];
$agentsById = [];
foreach ($agents as $a) {
    $agentsById[(int) $a['id']] = $a;
}
$from = desk_now()->modify('-30 days')->format('Y-m-d');
$to = desk_now()->format('Y-m-d');
$presence = [];
foreach (platform_company_presence() as $row) {
    $presence[(int) $row['id']] = $row;
}
$expiringSoon = [];
$expiredPaid = [];
foreach ($companies as $c) {
    $state = company_expiry_state($c);
    if ($state === 'soon') {
        $expiringSoon[] = $c;
    } elseif ($state === 'expired') {
        $expiredPaid[] = $c;
    }
}
usort($expiringSoon, static function ($a, $b) {
    return strcmp((string) ($a['expires_at'] ?? ''), (string) ($b['expires_at'] ?? ''));
});
usort($expiredPaid, static function ($a, $b) {
    return strcmp((string) ($b['expires_at'] ?? ''), (string) ($a['expires_at'] ?? ''));
});

$expiringCount = count($expiringSoon) + count($expiredPaid);
$onboardedCount = count($companies);
$testingCount = count($testing);
$tab = strtolower(trim((string) ($_GET['tab'] ?? '')));
if ($tab === 'live') {
    $tab = 'onboarded';
}
if (!in_array($tab, ['expiring', 'onboarded', 'testing'], true)) {
    if ($expiringCount > 0) {
        $tab = 'expiring';
    } elseif ($onboardedCount > 0) {
        $tab = 'onboarded';
    } else {
        $tab = 'testing';
    }
}

layout_admin_start('Companies', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('building') ?>Companies</h1>
    <p class="lede">Online status, use, renewals, and fee-activated time.</p>
  </div>
  <a class="btn" href="<?= h(url('admin_company_new.php')) ?>"><?= icon('plus') ?>New company</a>
</div>

<?php if ($error): ?><p class="flash flash-err"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>

<nav class="filter-chips companies-tabs" aria-label="Company lists">
  <a class="chip<?= $tab === 'expiring' ? ' is-on' : '' ?>" href="<?= h(url('admin_companies.php?tab=expiring')) ?>">
    Expiring soon<span class="companies-tab-count"><?= (int) $expiringCount ?></span>
  </a>
  <a class="chip<?= $tab === 'onboarded' ? ' is-on' : '' ?>" href="<?= h(url('admin_companies.php?tab=onboarded')) ?>">
    Onboarded<span class="companies-tab-count"><?= (int) $onboardedCount ?></span>
  </a>
  <a class="chip<?= $tab === 'testing' ? ' is-on' : '' ?>" href="<?= h(url('admin_companies.php?tab=testing')) ?>">
    On testing<span class="companies-tab-count"><?= (int) $testingCount ?></span>
  </a>
</nav>

<?php if ($tab === 'expiring'): ?>
<div class="card" id="expiring">
  <div class="company-table-head">
    <div>
      <h2><?= icon('alert', 14) ?>Expiring soon</h2>
      <p class="table-head-meta">Under 31 days left or already expired - chase balance or renew.</p>
    </div>
    <?php if ($expiringSoon || $expiredPaid): ?>
      <label class="company-table-search">
        <span class="sr-only">Search expiring companies</span>
        <input type="search" data-table-filter="expiring-companies" placeholder="Search companies..." autocomplete="off" enterkeyhint="search">
      </label>
    <?php endif; ?>
  </div>
  <?php if ($expiringSoon): ?>
    <div class="table-scroll">
    <table class="grid" data-filterable="expiring-companies">
      <thead>
        <tr>
          <th>Company</th>
          <th>Activated</th>
          <th>Amount paid</th>
          <th>Balance</th>
          <th>Renews</th>
          <th>Time left</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($expiringSoon as $c):
            $searchBlob = strtolower(trim(
                (string) $c['name'] . ' ' . company_activated_term_label($c) . ' '
                . platform_money_company_fee($c, 'paid') . ' ' . platform_money_company_fee($c, 'balance') . ' '
                . format_date((string) ($c['expires_at'] ?? '')) . ' ' . company_remaining_phrase($c)
                . ' expiring soon renew'
            ));
            ?>
          <tr data-search="<?= h($searchBlob) ?>">
            <td><a href="<?= h(url('admin_company.php?id=' . (int) $c['id'])) ?>"><strong><?= h((string) $c['name']) ?></strong></a></td>
            <td><?= h(company_activated_term_label($c)) ?></td>
            <td class="mono"><?= h(platform_money_company_fee($c, 'paid')) ?></td>
            <td class="mono<?= company_fee_balance($c) > 0.009 ? ' neg' : '' ?>"><?= h(platform_money_company_fee($c, 'balance')) ?></td>
            <td class="expiry-soon mono"><?= h(format_date((string) $c['expires_at'])) ?></td>
            <td class="expiry-soon"><?= h(company_remaining_phrase($c)) ?></td>
            <td class="row-actions">
              <div class="actions">
                <a class="btn sm" href="<?= h(url('admin_company.php?id=' . (int) $c['id'] . '#term')) ?>"><?= icon('eye', 14) ?>Open</a>
                <a class="btn ghost sm" href="<?= h(url('admin_finances.php?pay=' . (int) $c['id'])) ?>"><?= icon('wallet', 14) ?>Payment</a>
                <form method="post" class="inline-form">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="extend_days">
                  <input type="hidden" name="company_id" value="<?= (int) $c['id'] ?>">
                  <input type="hidden" name="extend_days" value="7">
                  <button class="btn ghost sm" type="submit">+7 days</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php elseif (!$expiredPaid): ?>
    <p class="empty">No live desks renewing within a month right now.</p>
  <?php endif; ?>
  <?php if ($expiredPaid): ?>
    <div class="company-table-head" style="border-top:1px solid var(--line)">
      <div><h2>Expired - still on the books</h2></div>
    </div>
    <div class="table-scroll">
    <table class="grid" data-filterable="expiring-companies">
      <thead>
        <tr>
          <th>Company</th>
          <th>Activated</th>
          <th>Balance</th>
          <th>Ended</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach (array_slice($expiredPaid, 0, 40) as $c):
            $searchBlob = strtolower(trim(
                (string) $c['name'] . ' ' . company_activated_term_label($c) . ' '
                . platform_money_company_fee($c, 'balance') . ' ' . company_remaining_phrase($c)
                . ' expired'
            ));
            ?>
          <tr data-search="<?= h($searchBlob) ?>">
            <td><a href="<?= h(url('admin_company.php?id=' . (int) $c['id'] . '#term')) ?>"><strong><?= h((string) $c['name']) ?></strong></a></td>
            <td><?= h(company_activated_term_label($c)) ?></td>
            <td class="mono<?= company_fee_balance($c) > 0.009 ? ' neg' : '' ?>"><?= h(platform_money_company_fee($c, 'balance')) ?></td>
            <td class="expiry-expired"><?= h(company_remaining_phrase($c)) ?></td>
            <td class="row-actions">
              <div class="actions">
                <a class="btn ghost sm" href="<?= h(url('admin_finances.php?pay=' . (int) $c['id'])) ?>"><?= icon('wallet', 14) ?>Payment</a>
                <form method="post" class="inline-form">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="extend_days">
                  <input type="hidden" name="company_id" value="<?= (int) $c['id'] ?>">
                  <input type="hidden" name="extend_days" value="7">
                  <button class="btn ghost sm" type="submit">+7 days</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'onboarded'): ?>
<div class="card" id="live">
  <div class="company-table-head">
    <div>
      <h2>Onboarded</h2>
      <p class="table-head-meta">Live and onboarding desks.</p>
    </div>
    <?php if ($companies): ?>
      <label class="company-table-search">
        <span class="sr-only">Search onboarded companies</span>
        <input type="search" data-table-filter="live-companies" placeholder="Search companies..." autocomplete="off" enterkeyhint="search">
      </label>
    <?php endif; ?>
  </div>
  <?php if (!$companies): ?>
    <p class="empty">No companies yet. <a href="<?= h(url('admin_company_new.php')) ?>">Create the first one from scratch</a>.</p>
  <?php else: ?>
    <div class="table-scroll">
    <table class="grid" data-filterable="live-companies">
      <thead>
        <tr>
          <th>Company</th>
          <th>Sales agent</th>
          <th>Country</th>
          <th>Status</th>
          <th>Online</th>
          <th>Last sign-in</th>
          <th>Paid term</th>
          <th>Renews</th>
          <th>They pay</th>
          <th>Users</th>
          <th>Use (30d)</th>
          <th>Onboard</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($companies as $c):
            $p = $presence[(int) $c['id']] ?? [];
            $onlineN = (int) ($p['online_users'] ?? 0);
            $use = platform_usage_counts((int) $c['id'], $from, $to);
            $onboard = company_onboard_progress($c);
            $agentName = trim((string) ($c['sales_agent_name'] ?? ''));
            if ($agentName === '' && !empty($c['sales_agent_id'])) {
                $agentName = trim((string) (($agentsById[(int) $c['sales_agent_id']]['name'] ?? '')));
            }
            $searchBlob = strtolower(trim(implode(' ', array_filter([
                (string) $c['name'],
                $agentName,
                company_loc($c, 'country'),
                (string) $c['status'],
                company_term_label($c),
                !empty($c['expires_at']) ? format_date((string) $c['expires_at']) : company_remaining_phrase($c),
                (string) ($c['id'] ?? ''),
                $onlineN > 0 ? 'online' : 'off',
            ]))));
            ?>
          <tr data-search="<?= h($searchBlob) ?>">
            <td><a href="<?= h(url('admin_company.php?id=' . $c['id'])) ?>"><strong><?= h($c['name']) ?></strong></a></td>
            <td><?= $agentName !== '' ? h($agentName) : '<span class="muted">Unassigned</span>' ?></td>
            <td><?= company_loc($c, 'country') !== '' ? h(company_loc($c, 'country')) : '<span class="muted">-</span>' ?></td>
            <td><span class="pill<?= $c['status'] === 'live' ? '' : ($c['status'] === 'suspended' ? ' bad' : ' warn') ?>"><?= h($c['status']) ?></span></td>
            <td><?php if ($onlineN > 0): ?><span class="pill"><?= $onlineN ?> online</span><?php else: ?><span class="muted">Off</span><?php endif; ?></td>
            <td class="mono"><?= h(format_when($p['last_login_at'] ?? null)) ?></td>
            <td><?= h(company_term_label($c)) ?></td>
            <td class="<?= company_expiry_state($c) === 'expired' ? 'expiry-expired' : (company_expiry_state($c) === 'soon' ? 'expiry-soon' : '') ?>"><?= !empty($c['expires_at']) ? h(format_date((string) $c['expires_at'])) : h(company_remaining_phrase($c)) ?></td>
            <td class="mono"><?= company_fee_amount($c) > 0 ? h(platform_money_company_fee($c, 'amount')) : '-' ?></td>
            <td class="mono"><?= (int) $c['users'] ?> / <?= (int) company_user_limit($c) ?></td>
            <td class="mono"><?= (int) $use['score'] ?></td>
            <td class="mono"><?= (int) $onboard['done'] ?> / <?= (int) $onboard['total'] ?></td>
            <td class="row-actions">
              <div class="actions">
                <a class="btn sm" href="<?= h(url('admin_company.php?id=' . $c['id'])) ?>"><?= icon('eye', 14) ?>Open</a>
                <a class="btn ghost sm" href="<?= h(url('admin_desk.php?id=' . $c['id'])) ?>"><?= icon('desk', 14) ?>Desk</a>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <p class="hint">Use in the last 30 days is sheets issued plus desk events. Online means a sign-in was seen in the last <?= (int) platform_online_window_minutes() ?> minutes. Amounts use the currency in Settings.</p>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($tab === 'testing'): ?>
<div class="card" id="testing">
  <div class="company-table-head">
    <div>
      <h2>On testing</h2>
      <p class="table-head-meta">Trial desks · default <?= (int) sales_testing_default_days() ?> days.</p>
    </div>
    <?php if ($testing): ?>
      <label class="company-table-search">
        <span class="sr-only">Search testing companies</span>
        <input type="search" data-table-filter="testing-companies" placeholder="Search testing..." autocomplete="off" enterkeyhint="search">
      </label>
    <?php endif; ?>
  </div>

  <?php if (!$testing): ?>
    <p class="empty">No companies in testing mode right now.</p>
  <?php else: ?>
    <div class="table-scroll">
    <table class="grid testing-companies-table" data-filterable="testing-companies">
      <thead>
        <tr>
          <th>Company</th>
          <th>Agent</th>
          <th>Active</th>
          <th>Last login</th>
          <th>Desk login</th>
          <th>Ends</th>
          <th>Time left</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($testing as $c):
            $expired = company_testing_expired($c);
            $expVal = '';
            if (!empty($c['testing_expires_at'])) {
                $expVal = substr((string) $c['testing_expires_at'], 0, 10);
            }
            $cid = (int) $c['id'];
            $act = function_exists('sales_testing_activity') ? sales_testing_activity($c) : [
                'online' => false,
                'last_login_label' => format_when($c['last_login_at'] ?? null),
                'status_key' => 'slow',
                'status_label' => 'No sign-in yet',
            ];
            $selfOnboarded = function_exists('company_is_self_onboarded') && company_is_self_onboarded($c);
            $searchBlob = strtolower(trim(implode(' ', array_filter([
                (string) $c['name'],
                (string) ($c['owner_name'] ?? ''),
                (string) ($c['desk_email'] ?? ''),
                company_testing_remaining_label($c),
                $expVal !== '' ? format_date($expVal) : '',
                $expired ? 'expired' : 'testing',
                $selfOnboarded ? 'self-onboarded self-register' : '',
                !empty($act['online']) ? 'active online' : (string) ($act['status_label'] ?? ''),
                (string) $cid,
            ]))));
            ?>
          <tr data-search="<?= h($searchBlob) ?>">
            <td>
              <a href="<?= h(url('admin_company.php?id=' . $cid)) ?>"><strong><?= h((string) $c['name']) ?></strong></a>
              <?php if ($expired): ?><span class="pill bad">Expired</span><?php else: ?><span class="pill warn">Testing</span><?php endif; ?>
              <?php if ($selfOnboarded): ?><span class="pill">Self-onboarded</span><?php endif; ?>
            </td>
            <td><?php if ($selfOnboarded && trim((string) ($c['owner_name'] ?? '')) === ''): ?><span class="pill">Self-onboarded</span><?php else: ?><?= h((string) ($c['owner_name'] ?: '-')) ?><?php endif; ?></td>
            <td>
              <?php if (!empty($act['online'])): ?>
                <span class="pill">Active now</span>
              <?php else: ?>
                <span class="pill<?= ($act['status_key'] ?? '') === 'slow' ? ' warn' : '' ?>"><?= h((string) ($act['status_label'] ?? 'No sign-in yet')) ?></span>
              <?php endif; ?>
            </td>
            <td class="mono"><?= h((string) ($act['last_login_label'] ?? format_when($c['last_login_at'] ?? null))) ?></td>
            <td class="mono"><?= h((string) ($c['desk_email'] ?? '-')) ?></td>
            <td class="mono"><?= $expVal !== '' ? h(format_date($expVal)) : '-' ?></td>
            <td><?= h(company_testing_remaining_label($c)) ?></td>
            <td class="row-actions">
              <div class="actions testing-row-actions">
                <a class="btn sm" href="<?= h(url('admin_company.php?id=' . $cid)) ?>"><?= icon('eye', 14) ?>Open</a>
                <a class="btn ghost sm" href="<?= h(url('admin_desk.php?id=' . $cid)) ?>"><?= icon('desk', 14) ?>Desk</a>
                <form method="post" class="inline-form">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="testing_extend">
                  <input type="hidden" name="company_id" value="<?= $cid ?>">
                  <input type="hidden" name="days" value="7">
                  <button class="btn ghost sm" type="submit">+7 days</button>
                </form>
                <form method="post" class="inline-form">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="testing_extend">
                  <input type="hidden" name="company_id" value="<?= $cid ?>">
                  <input type="hidden" name="days" value="-7">
                  <button class="btn ghost sm" type="submit">-7 days</button>
                </form>
                <form method="post" class="inline-form testing-expiry-form">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="testing_set_expiry">
                  <input type="hidden" name="company_id" value="<?= $cid ?>">
                  <input type="date" name="testing_expires_at" value="<?= h($expVal) ?>" required aria-label="End date">
                  <button class="btn ghost sm" type="submit">Set end</button>
                </form>
                <a class="btn sm" href="<?= h(url('admin_company.php?id=' . $cid . '#promote-onboard')) ?>">Onboard</a>
                <form method="post" class="inline-form testing-delete-form">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="testing_delete">
                  <input type="hidden" name="company_id" value="<?= $cid ?>">
                  <input type="text" name="delete_confirm" placeholder="Type name" aria-label="Confirm delete" required autocomplete="off">
                  <button class="btn danger sm" type="submit">Delete</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <p class="hint">Sorted by most recent login so you can focus on desks that are actually testing. Active now = seen in the last <?= (int) platform_online_window_minutes() ?> minutes. Preferred client email · password Folio2026.</p>
  <?php endif; ?>

  <details class="sales-test-create" style="margin-top:20px">
    <summary class="btn ghost"><?= icon('plus', 14) ?>Create testing company</summary>
    <p class="hint" style="margin:10px 0 0">New trials open on Pro with stock, Profit &amp; Loss and Planner.</p>
    <form method="post" class="pad-form" style="margin-top:12px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_testing">
      <div class="form-grid">
        <div>
          <label for="t_name">Business name</label>
          <input id="t_name" name="name" required value="<?= h(post('name')) ?>">
        </div>
        <div>
          <label for="t_owner">Sales agent</label>
          <select id="t_owner" name="testing_owner_id" required>
            <option value="">Choose agent</option>
            <?php foreach ($agents as $a): ?>
              <option value="<?= (int) $a['id'] ?>" <?= (int) post('testing_owner_id') === (int) $a['id'] ? 'selected' : '' ?>><?= h((string) $a['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label for="t_contact">Contact person</label>
          <input id="t_contact" name="contact_name" required value="<?= h(post('contact_name')) ?>">
        </div>
        <div>
          <label for="t_phone">Phone</label>
          <input id="t_phone" name="phone" inputmode="tel" required value="<?= h(post('phone')) ?>">
        </div>
        <div>
          <label for="t_email">Client login email</label>
          <input id="t_email" name="user_email" type="email" required value="<?= h(post('user_email')) ?>" placeholder="client@theircompany.com">
          <p class="hint" style="margin:4px 0 0">Preferred email the client will sign in with. Password: Folio2026.</p>
        </div>
        <div>
          <label for="t_city">City</label>
          <input id="t_city" name="city" value="<?= h(post('city')) ?>">
        </div>
        <div>
          <label for="t_days">Days (default <?= (int) sales_testing_default_days() ?>)</label>
          <input id="t_days" name="days" type="number" min="1" max="90" value="<?= h(post('days') !== '' ? post('days') : (string) sales_testing_default_days()) ?>">
        </div>
        <div class="full">
          <label for="t_address">Address</label>
          <input id="t_address" name="address" value="<?= h(post('address')) ?>">
        </div>
        <div class="full">
          <label for="t_nature">Nature of business</label>
          <input id="t_nature" name="nature_of_business" value="<?= h(post('nature_of_business')) ?>">
        </div>
      </div>
      <?php if (function_exists('render_client_fields_admin')) {
          render_client_fields_admin();
      } ?>
      <?php render_desk_kinds_fields(); ?>
      <div class="actions" style="margin-top:12px">
        <button class="btn" type="submit"><?= icon('check') ?>Create in testing mode</button>
      </div>
    </form>
  </details>
</div>
<?php endif; ?>
<script>
(function(){
  function normalize(s){
    return String(s || '').toLowerCase().replace(/\s+/g, ' ').trim();
  }
  function tokens(q){
    return normalize(q).split(' ').filter(Boolean);
  }
  function rowHay(row){
    var blob = normalize(row.getAttribute('data-search') || '');
    var text = normalize(row.textContent || '');
    return blob + ' ' + text;
  }
  function matchRow(row, parts){
    if (!parts.length) return true;
    var hay = rowHay(row);
    for (var i = 0; i < parts.length; i++) {
      if (hay.indexOf(parts[i]) === -1) return false;
    }
    return true;
  }
  document.querySelectorAll('[data-table-filter]').forEach(function(input){
    var key = input.getAttribute('data-table-filter');
    var tables = document.querySelectorAll('table[data-filterable="' + key + '"]');
    if (!tables.length) return;
    var rows = [];
    tables.forEach(function(table){
      table.querySelectorAll('tbody tr[data-search]').forEach(function(row){ rows.push(row); });
    });
    function apply(){
      var parts = tokens(input.value);
      rows.forEach(function(row){
        row.hidden = !matchRow(row, parts);
      });
    }
    input.addEventListener('input', apply);
    input.addEventListener('search', apply);
  });
})();
</script>
<?php layout_end(); ?>
