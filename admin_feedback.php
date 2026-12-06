<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_platform();

$id = (int) ($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = post('action');
    if ($action === 'start') {
        $companyRaw = trim((string) post('company_id'));
        $openPath = desk_feedback_safe_open_path((string) post('open_path'));
        $message = (string) post('message');
        if ($companyRaw === 'all') {
            $result = desk_feedback_start_from_platform_all($message, (int) $user['id'], $openPath);
            if (empty($result['ok'])) {
                flash((string) ($result['error'] ?? 'Could not message company desks.'), 'err');
                redirect('admin_feedback.php');
            }
            $extra = '';
            if ((int) ($result['failed'] ?? 0) > 0) {
                $extra = ' · ' . (int) $result['failed'] . ' skipped (no desk login)';
            }
            $where = $openPath === 'company_sms_buy.php' ? ' (tap opens Load SMS)' : '';
            flash('Message sent to ' . (int) ($result['sent'] ?? 0) . ' companies' . $where . $extra . '.');
            redirect('admin_feedback.php');
        }
        $result = desk_feedback_start_from_platform(
            (int) $companyRaw,
            $message,
            (int) $user['id'],
            $openPath
        );
        if (!$result['ok']) {
            flash($result['error'] ?? 'Could not start that conversation.', 'err');
            redirect('admin_feedback.php');
        }
        $row = $result['row'] ?? desk_feedback_one((int) ($result['id'] ?? 0));
        if ($row) {
            notify_desk_feedback_reply($row);
        }
        $cname = (string) (($result['company']['name'] ?? '') ?: 'company');
        $where = $openPath === 'company_sms_buy.php' ? ' Tap opens Load SMS.' : '';
        flash('Message sent to ' . $cname . ' on Feedback' . (!empty($result['recipient']['email']) ? ' and by email.' : '.') . $where);
        redirect('admin_feedback.php?id=' . (int) ($result['id'] ?? 0));
    }
    $id = (int) post('id');
    $row = $id ? desk_feedback_one($id) : null;
    if (!$row) {
        flash('That feedback was not found.', 'err');
        redirect('admin_feedback.php');
    }
    if ($action === 'read' && ($row['status'] ?? '') === 'new') {
        db_exec("UPDATE desk_feedback SET status = 'read', updated_at = NOW() WHERE id = ?", 'i', [$id]);
        flash('Marked as read.');
        redirect('admin_feedback.php?id=' . $id);
    }
    if ($action === 'reply') {
        $result = desk_feedback_reply($id, (string) post('reply_body'), (int) $user['id']);
        if (!$result['ok']) {
            flash($result['error'] ?? 'Could not send reply.', 'err');
            redirect('admin_feedback.php?id=' . $id);
        }
        notify_desk_feedback_reply($result['row'] ?? desk_feedback_one($id));
        flash('Reply sent to the desk and by email.');
        redirect('admin_feedback.php?id=' . $id);
    }
    if ($action === 'delete') {
        db_exec('DELETE FROM desk_feedback WHERE id = ?', 'i', [$id]);
        flash('Feedback deleted.');
        redirect('admin_feedback.php');
    }
    redirect('admin_feedback.php');
}

if ($id > 0) {
    $row = desk_feedback_one($id);
    if (!$row) {
        flash('That feedback was not found.', 'err');
        redirect('admin_feedback.php');
    }
    if (($row['status'] ?? '') === 'new') {
        db_exec("UPDATE desk_feedback SET status = 'read', updated_at = NOW() WHERE id = ?", 'i', [$id]);
        $row['status'] = 'read';
    }

    layout_admin_start('Desk feedback', $user);
    ?>
<div class="page-head">
  <div>
    <p class="desk-kicker"><a href="<?= h(url('admin_feedback.php')) ?>">Feedback</a> / <?= h((string) ($row['company_name'] ?? 'Company')) ?></p>
    <h1><?= icon('help') ?>Desk help</h1>
    <p class="lede">Reply here. The desk user sees it on Feedback and gets an email.</p>
  </div>
  <div class="actions">
    <a class="btn ghost" href="<?= h(url('admin_feedback.php')) ?>">Inbox</a>
  </div>
</div>

<div class="card q-detail">
  <div class="q-detail-meta">
    <p><span>Company</span><strong><?= h((string) ($row['company_name'] ?? '')) ?></strong></p>
    <p><span>From</span><strong><?= h((string) ($row['user_name'] ?? '')) ?></strong></p>
    <p><span>Email</span><?php if (!empty($row['user_email'])): ?><a href="mailto:<?= h((string) $row['user_email']) ?>"><?= h((string) $row['user_email']) ?></a><?php else: ?>Not given<?php endif; ?></p>
    <p><span>Received</span><?= h(substr((string) $row['created_at'], 0, 16)) ?></p>
    <p><span>Status</span><span class="pill<?= in_array((string) $row['status'], ['new', 'read'], true) ? ' warn' : '' ?>"><?= h((string) $row['status']) ?></span></p>
  </div>
  <p class="q-body"><?= nl2br(h((string) $row['message'])) ?></p>

  <?php if (($row['status'] ?? '') === 'replied' && trim((string) ($row['reply_body'] ?? '')) !== ''): ?>
    <div style="margin-top:16px;padding:14px;border:1px solid var(--line,#d8dde8);border-radius:12px;background:var(--panel-soft,#f7f8fc)">
      <strong>Your reply</strong>
      <p style="margin:8px 0 0;white-space:pre-wrap"><?= h((string) $row['reply_body']) ?></p>
      <?php if (!empty($row['replied_at'])): ?>
        <p class="hint" style="margin:8px 0 0"><?= h(substr((string) $row['replied_at'], 0, 16)) ?></p>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <form method="post" class="pad-form" style="margin-top:18px;padding:0">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="action" value="reply">
    <label for="reply_body">Reply to desk
      <textarea id="reply_body" name="reply_body" required minlength="2" maxlength="4000" rows="5" placeholder="Clear next step for the client…"><?= h((string) ($row['reply_body'] ?? '')) ?></textarea>
    </label>
    <div class="actions" style="margin-top:12px">
      <button class="btn" type="submit"><?= icon('send', 16) ?>Send reply</button>
    </div>
  </form>
  <form method="post" style="margin-top:12px" onsubmit="return confirm('Delete this feedback?');">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $id ?>">
    <button class="btn ghost" name="action" value="delete"><?= icon('trash', 16) ?>Delete</button>
  </form>
</div>
    <?php
    layout_end();
    exit;
}

$open = desk_feedback_open(80);
$done = desk_feedback_done(40);
$preCompany = (int) ($_GET['company'] ?? 0);
$preAll = isset($_GET['all']) || strtolower((string) ($_GET['company'] ?? '')) === 'all';
$preOpen = desk_feedback_safe_open_path((string) ($_GET['open'] ?? ''));
$smsAnnounceText = 'New on your desk: remind customers with SMS from debtors, invoices, and payments - or compose your own. UGX '
    . (function_exists('company_sms_unit_price') ? (int) company_sms_unit_price() : 45)
    . ' per SMS. Credits stay on this desk. Tap this notice to load SMS.';
$prefillSms = isset($_GET['sms']) || $preOpen === 'company_sms_buy.php';
try {
    $companyChoices = db_all(
        "SELECT id, name FROM companies
         WHERE COALESCE(testing_mode, 0) = 0
           AND COALESCE(status,'') NOT IN ('deleted','archived','suspended')
         ORDER BY name ASC
         LIMIT 500"
    );
} catch (Throwable $e) {
    $companyChoices = db_all('SELECT id, name FROM companies ORDER BY name ASC LIMIT 500');
}

layout_admin_start('Feedback', $user);

$pill = static function (string $status): string {
    $class = match ($status) {
        'new', 'read' => ' warn',
        default => '',
    };
    return '<span class="pill' . $class . '">' . h($status) . '</span>';
};
?>
<div class="page-head">
  <div>
    <h1><?= icon('help') ?>Desk feedback</h1>
    <p class="lede">Help requests from company desks - and messages you start. Open a row to reply, or inbox a company below.</p>
  </div>
</div>

<div class="card" style="margin-bottom:24px">
  <div class="card-head"><h2><?= icon('send', 16) ?>Message a company</h2></div>
  <form method="post" class="pad-form" id="desk-message-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="start">
    <label for="company_id">Company
      <select id="company_id" name="company_id" required>
        <option value="">Select a company…</option>
        <option value="all"<?= $preAll ? ' selected' : '' ?>>All companies</option>
        <?php foreach ($companyChoices as $c): ?>
          <option value="<?= (int) $c['id'] ?>"<?= !$preAll && $preCompany === (int) $c['id'] ? ' selected' : '' ?>><?= h((string) $c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label for="open_path">When they tap the notice
      <select id="open_path" name="open_path">
        <option value=""<?= $preOpen === '' ? ' selected' : '' ?>>Feedback inbox</option>
        <option value="company_sms_buy.php"<?= $preOpen === 'company_sms_buy.php' ? ' selected' : '' ?>>Load SMS</option>
      </select>
    </label>
    <label for="start_message">Message
      <textarea id="start_message" name="message" required minlength="2" maxlength="4000" rows="4" placeholder="Write to the desk - they will see this on Feedback and get an email when possible."><?= $prefillSms ? h($smsAnnounceText) : '' ?></textarea>
    </label>
    <p class="hint">
      Goes to each company’s desk admin (first admin login). Choose <strong>All companies</strong> to broadcast.
      Pick <strong>Load SMS</strong> so the desk notification opens the buy page.
    </p>
    <div class="actions" style="flex-wrap:wrap;gap:8px">
      <button class="btn" type="submit"><?= icon('send', 16) ?>Send to desk</button>
      <button class="btn ghost" type="button" id="sms-announce-prefill"><?= icon('phone', 16) ?>SMS feature to all</button>
    </div>
  </form>
  <script>
  (function () {
    var btn = document.getElementById('sms-announce-prefill');
    if (!btn) return;
    btn.addEventListener('click', function () {
      var company = document.getElementById('company_id');
      var open = document.getElementById('open_path');
      var msg = document.getElementById('start_message');
      if (company) company.value = 'all';
      if (open) open.value = 'company_sms_buy.php';
      if (msg) msg.value = <?= json_encode($smsAnnounceText, JSON_UNESCAPED_UNICODE) ?>;
      if (msg) msg.focus();
    });
  })();
  </script>
</div>

<div class="card" style="margin-bottom:24px">
  <h2 style="margin:4px 0 12px">Waiting on you</h2>
  <?php if (!$open): ?>
    <p class="empty">No open desk feedback.</p>
  <?php else: ?>
    <div class="table-scroll">
    <table class="grid">
      <thead>
        <tr>
          <th>When</th>
          <th>Company</th>
          <th>From</th>
          <th>Message</th>
          <th>Status</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($open as $f): ?>
          <tr>
            <td class="mono"><?= h(substr((string) $f['created_at'], 0, 16)) ?></td>
            <td><strong><?= h((string) ($f['company_name'] ?? '')) ?></strong></td>
            <td>
              <?= h((string) ($f['user_name'] ?? '')) ?>
              <?php if (!empty($f['user_email'])): ?><div><a href="mailto:<?= h((string) $f['user_email']) ?>"><?= h((string) $f['user_email']) ?></a></div><?php endif; ?>
            </td>
            <td><a href="<?= h(url('admin_feedback.php?id=' . (int) $f['id'])) ?>"><?= h(clip_text((string) $f['message'], 110)) ?></a></td>
            <td><?= $pill((string) $f['status']) ?></td>
            <td><a class="btn sm" href="<?= h(url('admin_feedback.php?id=' . (int) $f['id'])) ?>"><?= icon('eye', 14) ?>Open</a></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
</div>

<div class="card">
  <h2 style="margin:4px 0 12px">Replied</h2>
  <?php if (!$done): ?>
    <p class="empty">Replies you send will list here.</p>
  <?php else: ?>
    <div class="table-scroll">
    <table class="grid">
      <thead>
        <tr>
          <th>When</th>
          <th>Company</th>
          <th>From</th>
          <th>Message</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($done as $f): ?>
          <tr>
            <td class="mono"><?= h(substr((string) ($f['replied_at'] ?? $f['created_at']), 0, 16)) ?></td>
            <td><?= h((string) ($f['company_name'] ?? '')) ?></td>
            <td><?= h((string) ($f['user_name'] ?? '')) ?></td>
            <td><a href="<?= h(url('admin_feedback.php?id=' . (int) $f['id'])) ?>"><?= h(clip_text((string) $f['message'], 110)) ?></a></td>
            <td><a class="btn ghost sm" href="<?= h(url('admin_feedback.php?id=' . (int) $f['id'])) ?>">View</a></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
</div>
<?php layout_end(); ?>
