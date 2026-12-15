<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();
if (!user_can_send_sms($user)) {
    flash('Your login cannot send SMS. Ask a company admin to grant Send SMS.', 'err');
    redirect('dashboard.php');
}

$company = current_company();
$cid = current_company_id();
if (!$company || $cid < 1) {
    flash('Open a company desk first.', 'err');
    redirect('dashboard.php');
}

$docId = (int) ($_GET['document'] ?? post('document_id'));
$partyId = (int) ($_GET['party'] ?? post('party_id'));
$hubMode = $docId < 1 && $partyId < 1;

/* ── Hub: balance, buy, custom compose, send log ── */
if ($hubMode) {
    $enabled = company_sms_enabled($company);
    $credits = company_sms_credits($company);
    $unit = company_sms_unit_price();
    $brand = company_sms_brand_name($company);
    $logPeriodInfo = function_exists('period_range') ? period_range() : ['preset' => 'all', 'from' => '', 'to' => ''];
    $logPeriod = (string) ($logPeriodInfo['preset'] ?? 'all');
    $allowedPeriods = ['all', 'this_week', 'last_week', 'this_month', 'last_month', 'custom'];
    if (!in_array($logPeriod, $allowedPeriods, true)) {
        $logPeriod = 'all';
    }
    $logFrom = trim((string) ($logPeriodInfo['from'] ?? ''));
    $logTo = trim((string) ($logPeriodInfo['to'] ?? ''));
    if ($logFrom === '' || $logTo === '') {
        if ($logPeriod !== 'all' && $logPeriod !== 'custom') {
            [$logFrom, $logTo] = company_sms_log_period_bounds($logPeriod);
        } else {
            $logFrom = '';
            $logTo = '';
            $logPeriod = 'all';
        }
    }
    $logCounts = company_sms_log_counts($cid);
    $logLimit = ($logFrom !== '' && $logTo !== '') ? 200 : 100;
    $log = company_sms_log_rows($cid, $logLimit, $logFrom, $logTo);
    // Date inputs always show real Y-m-d values (chip range or All prefills).
    [$formFrom, $formTo] = company_sms_log_form_dates($logPeriod, $logFrom, $logTo, $cid);
    $composePhone = trim((string) post('to_phone'));
    $composeBody = trim((string) post('message'));
    $previewPrefix = $brand . ': ';
    // Textarea limit is the body only; server prefixes "Brand: " into the 160-char SMS.
    $prefixLen = function_exists('mb_strlen') ? mb_strlen($previewPrefix) : strlen($previewPrefix);
    $composeMax = max(1, (int) SMS_MAX_LEN - (int) $prefixLen);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_check();
        $action = post('action');
        if ($action === 'recheck_pesapal' && is_desk_admin()) {
            $recheck = company_sms_recheck_pending_pesapal($cid);
            if ($recheck['paid'] > 0) {
                $company = current_company(true) ?: $company;
                $credits = company_sms_credits($company);
                flash(
                    'Pesapal confirmed '
                    . (int) $recheck['paid'] . ' payment'
                    . ($recheck['paid'] === 1 ? '' : 's')
                    . '. You now have ' . (int) $credits . ' SMS left.',
                    'ok'
                );
            } elseif ($recheck['checked'] > 0) {
                flash('No new Pesapal confirmation yet. If you paid, wait a minute and check again.', 'ok');
            } else {
                flash('No pending Pesapal SMS payments to check.', 'ok');
            }
            redirect('company_sms.php');
        }
        if ($action === 'compose') {
            if (!$enabled) {
                flash('Load SMS credits first to enable sending.', 'err');
                redirect('company_sms_buy.php');
            }
            $sent = company_sms_send_custom(
                $company,
                trim(post('to_phone')),
                trim(post('message')),
                (int) ($user['id'] ?? 0)
            );
            if (!empty($sent['ok'])) {
                $left = (int) ($sent['credits'] ?? 0);
                $disp = function_exists('phone_format_international')
                    ? phone_format_international((string) ($sent['phone'] ?? ''))
                    : (string) ($sent['phone'] ?? '');
                flash('SMS sent to ' . ($disp !== '' ? $disp : 'the number') . '. ' . $left . ' credit' . ($left === 1 ? '' : 's') . ' left.');
                redirect('company_sms.php');
            }
            flash((string) ($sent['error'] ?? 'SMS failed.'), 'err');
            $composePhone = trim(post('to_phone'));
            $composeBody = trim(post('message'));
        }
        if (($action === 'save_template' || $action === 'reset_template') && is_desk_admin()) {
            $tplKind = strtolower(trim((string) post('template_kind')));
            if (!in_array($tplKind, company_sms_editable_kinds(), true)) {
                flash('Unknown SMS template.', 'err');
                redirect('company_sms.php#templates');
            }
            $labels = company_sms_template_labels();
            $label = $labels[$tplKind] ?? $tplKind;
            if ($action === 'reset_template') {
                company_sms_template_reset($cid, $tplKind);
                flash($label . ' reset to the default wording.');
                redirect('company_sms.php#templates');
            }
            $saved = company_sms_template_save($cid, $tplKind, (string) post('template_body'));
            if (!empty($saved['ok'])) {
                flash(
                    !empty($saved['is_default'])
                        ? ($label . ' now uses the default wording.')
                        : ($label . ' template saved.')
                );
                redirect('company_sms.php#templates');
            }
            flash((string) ($saved['error'] ?? 'Could not save the template.'), 'err');
            redirect('company_sms.php#templates');
        }
    }

    $smsTemplates = function_exists('company_sms_templates_for_company')
        ? company_sms_templates_for_company($cid)
        : [];
    $smsTemplatePlaceholders = function_exists('company_sms_template_placeholders')
        ? company_sms_template_placeholders()
        : [];
    $smsTemplateDefaults = company_sms_default_templates();
    $smsTemplateLabels = company_sms_template_labels();

    // Auto-recheck pending Pesapal packs when the hub opens (covers delayed IPN).
    $pendingPesapal = [];
    if (is_desk_admin() && function_exists('company_sms_pending_pesapal_orders')) {
        $pendingPesapal = company_sms_pending_pesapal_orders($cid);
        if ($pendingPesapal) {
            $auto = company_sms_recheck_pending_pesapal($cid);
            if ($auto['paid'] > 0) {
                $company = current_company(true) ?: $company;
                $credits = company_sms_credits($company);
                $enabled = company_sms_enabled($company);
                flash(
                    'Pesapal payment confirmed. '
                    . (int) $credits . ' SMS left on your desk.',
                    'ok'
                );
            }
            $pendingPesapal = company_sms_pending_pesapal_orders($cid);
        }
    }

    layout_start('SMS', $user);
    $logChips = [
        'this_week' => 'This week',
        'last_week' => 'Last week',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'all' => 'All',
    ];
    ?>
<style>
.sms-hub-compose-form { padding: 0 22px 22px; }
.sms-hub-actions { margin-top: 16px; }
.sms-compose-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 6px 10px;
  margin: 8px 0 0;
  font-size: 12.5px;
  color: var(--muted);
  line-height: 1.45;
}
.sms-compose-meta .sms-compose-credits { margin-left: auto; }
.sms-compose-meta #sms-compose-count { font-weight: 700; font-variant-numeric: tabular-nums; }
.sms-log-filters-wrap {
  position: relative;
  max-width: 100%;
  min-width: 0;
}
.sms-log-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 0 22px 8px;
  max-width: 100%;
  min-width: 0;
  box-sizing: border-box;
}
.sms-log-filters .chip {
  gap: 8px;
  min-height: 36px;
  padding: 6px 12px;
  flex: 0 0 auto;
  white-space: nowrap;
}
.sms-log-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 1.5rem;
  height: 1.35rem;
  padding: 0 6px;
  border-radius: 999px;
  background: color-mix(in srgb, var(--brand) 12%, #fff);
  color: var(--brand-ink, #08143a);
  font-size: 11px;
  font-weight: 700;
  line-height: 1;
}
.sms-log-filters .chip.is-on .sms-log-count {
  background: color-mix(in srgb, #fff 22%, transparent);
  color: var(--on-brand, #fff);
}
.sms-log-range {
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: 10px;
  padding: 0 22px 12px;
  max-width: 100%;
  min-width: 0;
  box-sizing: border-box;
}
.sms-log-range .date-field {
  display: grid;
  gap: 4px;
  margin: 0;
  font-size: 12px;
  font-weight: 600;
  color: var(--muted);
  min-width: 0;
}
.sms-log-range input[type="date"] {
  margin: 0;
  min-height: 36px;
  width: 100%;
  min-width: 0;
  box-sizing: border-box;
}
.sms-log-empty {
  margin: 0 22px 22px;
  padding: 18px 16px;
  border-radius: 12px;
  border: 1px dashed var(--line);
  background: #f7f8fc;
  color: var(--muted);
  line-height: 1.45;
}
.sms-log-empty-title {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0 0 6px;
  color: var(--ink, #08143a);
  font-weight: 700;
  font-size: 14px;
}
.sms-log-empty-title svg { flex: 0 0 auto; opacity: .7; }
.sms-log-empty p { margin: 0; font-size: 13.5px; }
#sent.card.sms-hub {
  min-width: 0;
  max-width: 100%;
}
.sms-log-table-wrap {
  display: block;
  padding: 0 0 8px;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  overscroll-behavior-x: contain;
  max-width: 100%;
  min-width: 0;
  width: 100%;
  box-sizing: border-box;
}
table.grid.sms-log-table {
  width: max-content;
  min-width: 100%;
  max-width: none;
}
/* Beat global table.grid td max-width:11rem so pan reveals full To / Status / View. */
table.grid.sms-log-table:not(.lines):not(.lines-preview-table) th,
table.grid.sms-log-table:not(.lines):not(.lines-preview-table) td:not(.row-actions):not(.right) {
  white-space: nowrap;
  max-width: none;
  overflow: visible;
  text-overflow: unset;
}
table.grid.sms-log-table:not(.lines):not(.lines-preview-table) td.sms-log-msg:not(.row-actions):not(.right) {
  max-width: 18rem;
  overflow: hidden;
  text-overflow: ellipsis;
}
table.grid.sms-log-table:not(.lines):not(.lines-preview-table) td.row-actions {
  max-width: none;
  overflow: visible;
  text-overflow: unset;
  white-space: nowrap;
}
.sms-log-modal[hidden] { display: none !important; }
.sms-log-modal {
  position: fixed;
  inset: 0;
  z-index: 80;
  display: grid;
  place-items: center;
  padding: 18px 14px;
  background: rgba(8, 20, 58, .45);
  box-sizing: border-box;
}
.sms-log-modal-card {
  width: min(520px, 100%);
  max-height: min(86vh, 640px);
  overflow: auto;
  -webkit-overflow-scrolling: touch;
  background: #fff;
  border-radius: 14px;
  border: 1px solid var(--line);
  box-shadow: 0 18px 48px rgba(8, 20, 58, .22);
  padding: 18px 18px 16px;
  box-sizing: border-box;
}
.sms-log-modal-card h3 {
  margin: 0 0 6px;
  font-size: 18px;
  line-height: 1.25;
}
.sms-log-modal-meta {
  margin: 0 0 12px;
  font-size: 12.5px;
  color: var(--muted);
  line-height: 1.45;
}
.sms-log-modal-body {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  word-break: break-word;
  font-size: 14.5px;
  line-height: 1.45;
  padding: 12px 14px;
  border-radius: 10px;
  background: #f5f7fc;
  border: 1px solid var(--line);
}
.sms-log-modal-actions {
  margin-top: 14px;
  display: flex;
  justify-content: flex-end;
}
@media (max-width: 720px) {
  /* Keep the SMS page inside the viewport - table pans inside its wrap only. */
  .page-head.sms-hub,
  .card.sms-hub {
    max-width: 100%;
    min-width: 0;
  }
  .page-head.sms-hub .lede { font-size: 13px; }
  .card.sms-hub > .card-head {
    padding-left: 16px;
    padding-right: 16px;
  }
  .card.sms-hub.form-wide {
    padding-left: 0;
    padding-right: 0;
  }
  .sms-hub-compose-form,
  .sms-log-filters,
  .sms-log-range {
    padding-left: 16px;
    padding-right: 16px;
  }
  .sms-hub-compose-form {
    display: grid;
    gap: 0;
  }
  .sms-hub-compose-form > label {
    display: block;
    margin-top: 12px;
    margin-bottom: 6px;
  }
  .sms-hub-compose-form > label:first-of-type { margin-top: 0; }
  .sms-hub-compose-form input[type="tel"],
  .sms-hub-compose-form textarea {
    width: 100%;
    max-width: 100%;
    box-sizing: border-box;
    font-size: 16px; /* avoid iOS zoom */
    min-height: 44px;
  }
  .sms-hub-compose-form textarea {
    min-height: 112px;
    padding: 12px;
    line-height: 1.45;
  }
  .sms-compose-meta {
    margin-top: 10px;
    gap: 4px 8px;
  }
  .sms-compose-meta .sms-compose-credits {
    margin-left: 0;
    width: 100%;
  }
  .sms-hub-actions {
    display: grid;
    grid-template-columns: 1fr;
    gap: 10px;
    margin-top: 16px;
  }
  .sms-hub-actions .btn {
    width: 100%;
    min-height: 44px;
    justify-content: center;
    box-sizing: border-box;
  }
  #sent.card.sms-hub {
    overflow: visible;
  }
  /* Period chips: 2-column wrap - no sideways scroll / fade. */
  .sms-log-filters-wrap {
    margin: 0;
    overflow: visible;
  }
  .sms-log-filters-wrap::after {
    content: none;
    display: none;
  }
  .sms-log-filters {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 8px 10px;
    width: 100%;
    max-width: 100%;
    min-width: 0;
    box-sizing: border-box;
    overflow: visible;
    padding-top: 2px;
    padding-bottom: 12px;
    padding-left: 16px;
    padding-right: 16px;
    scroll-snap-type: none;
    touch-action: manipulation;
  }
  .sms-log-filters .chip {
    display: inline-flex;
    width: 100%;
    max-width: 100%;
    min-width: 0;
    box-sizing: border-box;
    justify-content: center;
    white-space: nowrap;
    min-height: 44px;
    padding: 8px 10px;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  /* From / To equal width with clear gap + card inset; Apply full-width below. */
  .sms-log-range {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    align-items: end;
    column-gap: 12px;
    row-gap: 12px;
    width: 100%;
    max-width: 100%;
    min-width: 0;
    box-sizing: border-box;
    padding: 0 16px 16px;
  }
  .sms-log-range .date-field {
    display: grid;
    min-width: 0;
    max-width: 100%;
    width: 100%;
    box-sizing: border-box;
    gap: 6px;
    overflow: hidden; /* clip iOS native date min-width overrun */
  }
  .sms-log-range .date-field > span {
    font-size: 12px;
    line-height: 1.2;
  }
  .sms-log-range input[type="date"] {
    display: block;
    -webkit-appearance: none;
    appearance: none;
    font-size: 16px;
    line-height: 1.2;
    width: 100%;
    min-width: 0;
    max-width: 100%;
    height: 44px;
    min-height: 44px;
    max-height: 44px;
    box-sizing: border-box;
    margin: 0;
    padding: 8px 6px;
    text-align: center;
    border-radius: 10px;
  }
  .sms-log-range input[type="date"]::-webkit-date-and-time-value {
    text-align: center;
    margin: 0;
  }
  .sms-log-range input[type="date"]::-webkit-calendar-picker-indicator {
    margin: 0 0 0 2px;
    padding: 0;
    width: 1rem;
    height: 1rem;
    flex-shrink: 0;
  }
  .sms-log-range .btn {
    grid-column: 1 / -1;
    width: 100%;
    max-width: 100%;
    min-height: 44px;
    justify-content: center;
    box-sizing: border-box;
    font-size: 15px;
    padding: 10px 14px;
  }
  .sms-log-empty {
    margin: 0 16px 18px;
    padding: 20px 16px;
  }
  /* Table pans inside wrap only - never the page. */
  .sms-log-table-wrap {
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
    overscroll-behavior-x: contain;
    touch-action: pan-x pan-y;
    scrollbar-width: thin;
    max-width: 100%;
  }
  table.grid.sms-log-table {
    min-width: 680px;
    width: max-content;
    max-width: none;
  }
  table.grid.sms-log-table:not(.lines):not(.lines-preview-table) td.sms-log-msg:not(.row-actions):not(.right) {
    max-width: 11rem;
  }
}
body.sms-log-modal-open { overflow: hidden; }
</style>
<div class="page-head sms-hub">
  <div>
    <h1><?= icon('phone') ?>SMS</h1>
    <p class="lede">
      Remind customers from debtors, invoices, and payments, or write a short custom message.
      <strong>UGX <?= (int) $unit ?></strong> per SMS · sender id uses EgoSMS (MsgNotice when configured).
    </p>
  </div>
  <div class="actions page-actions">
    <span class="pill"><?= (int) $credits ?> SMS left</span>
    <?php if (is_desk_admin()): ?>
      <a class="btn" href="<?= h(url('company_sms_buy.php')) ?>"><?= icon('wallet') ?>Load SMS</a>
    <?php endif; ?>
  </div>
</div>

<?php if (!empty($pendingPesapal) && is_desk_admin()): ?>
  <div class="card form-wide sms-hub" style="margin-bottom:16px">
    <div class="sms-hub-compose-form" style="padding-top:14px">
      <p class="flash" style="margin:0">
        <?= icon('clock', 16) ?>
        <?= count($pendingPesapal) ?> Pesapal SMS payment<?= count($pendingPesapal) === 1 ? '' : 's' ?> still pending.
        If you already paid, tap Check payment - credits appear when Pesapal confirms (even if the notification was delayed).
      </p>
      <ul class="hint" style="margin:12px 0 0;padding-left:18px">
        <?php foreach ($pendingPesapal as $po): ?>
          <li>
            <?= (int) ($po['qty'] ?? 0) ?> SMS ·
            <?= h(money((float) ($po['amount_ugx'] ?? 0), 'UGX')) ?> ·
            <?= h((string) ($po['merchant_ref'] ?? '')) ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <form method="post" class="actions sms-hub-actions" style="margin-top:14px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="recheck_pesapal">
        <button class="btn" type="submit"><?= icon('clock') ?>Check payment</button>
        <a class="btn ghost" href="<?= h(url('company_sms_buy.php')) ?>">Load more SMS</a>
      </form>
    </div>
  </div>
<?php endif; ?>

<?php if (!$enabled): ?>
  <div class="card form-wide sms-hub" style="margin-bottom:16px">
    <div class="sms-hub-compose-form" style="padding-top:14px">
      <p class="flash flash-err" style="margin:0">
        <?= icon('alert', 16) ?>
        SMS is not enabled on this desk yet. Load credits to turn it on - then send from clients, debtors, or compose below.
      </p>
      <?php if (is_desk_admin()): ?>
        <div class="actions sms-hub-actions">
          <a class="btn" href="<?= h(url('company_sms_buy.php')) ?>"><?= icon('wallet') ?>Load SMS now</a>
        </div>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>

<div class="card form-wide sms-hub" style="margin-bottom:16px">
  <div class="card-head"><h2><?= icon('send', 16) ?>Custom compose</h2></div>
  <form method="post" class="sms-hub-compose-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="compose">
    <p class="hint" style="margin:0 0 12px">
      Blank message to any number (≤<?= (int) $composeMax ?> characters of your text).
      Receivers see your business name <strong><?= h($brand) ?></strong> at the start (counts toward the <?= (int) SMS_MAX_LEN ?>-character SMS).
    </p>
    <label for="to_phone">To number</label>
    <input id="to_phone" name="to_phone" type="tel" inputmode="tel" autocomplete="tel"
           value="<?= h($composePhone) ?>" placeholder="07…" <?= $enabled && $credits > 0 ? 'required' : 'disabled' ?>>
    <label for="message">Message</label>
    <textarea id="message" name="message" rows="4" maxlength="<?= (int) $composeMax ?>"
              placeholder="Write the SMS…" <?= $enabled && $credits > 0 ? 'required' : 'disabled' ?>><?= h($composeBody) ?></textarea>
    <p class="sms-compose-meta" id="sms-compose-hint">
      <span>Starts as “<?= h($previewPrefix) ?>…”</span>
      <span><span id="sms-compose-count">0</span> / <?= (int) SMS_MAX_LEN ?></span>
      <span class="sms-compose-credits">1 credit if sent · <?= (int) $credits ?> left</span>
    </p>
    <?php if ($enabled && $credits < 1): ?>
      <p class="flash flash-err" style="margin:12px 0 0"><?= icon('alert', 16) ?>No credits left. Load SMS to keep sending.</p>
    <?php endif; ?>
    <div class="actions sms-hub-actions">
      <button class="btn" type="submit" <?= (!$enabled || $credits < 1) ? 'disabled' : '' ?>><?= icon('send') ?>Send SMS</button>
      <?php if (is_desk_admin()): ?>
        <a class="btn ghost" href="<?= h(url('company_sms_buy.php')) ?>"><?= icon('wallet', 16) ?>Load SMS</a>
      <?php endif; ?>
    </div>
  </form>
</div>

<?php if (is_desk_admin() && $smsTemplates): ?>
<div class="card form-wide sms-hub" id="templates" style="margin-bottom:16px">
  <div class="card-head"><h2><?= icon('pencil', 16) ?>SMS templates</h2></div>
  <div class="sms-hub-compose-form" style="padding-top:0">
    <p class="hint" style="margin:0 0 14px">
      Edit the wording used for Balance due, Overdue, Payment reminder, and Payment received - including scheduled debtor reminders.
      Placeholders:
      <?php
        $phBits = [];
        foreach ($smsTemplatePlaceholders as $token => $hint) {
            $phBits[] = '<code>' . h($token) . '</code> ' . h($hint);
        }
        echo implode(' · ', $phBits);
      ?>.
      Leave blank or tap Reset to default to use the built-in text. Empty or invalid wording falls back safely when sending.
    </p>
    <?php foreach ($smsTemplates as $tplKind => $tplInfo):
        $tplBody = (string) ($tplInfo['body'] ?? '');
        $tplDefault = (string) ($smsTemplateDefaults[$tplKind] ?? '');
        $tplLabel = (string) ($smsTemplateLabels[$tplKind] ?? $tplKind);
        $tplIsDefault = !empty($tplInfo['is_default']);
        $tplLen = function_exists('company_sms_template_len')
            ? company_sms_template_len($tplBody)
            : strlen($tplBody);
        ?>
      <form method="post" class="sms-tpl-block" data-sms-tpl style="margin:0 0 18px;padding-bottom:16px;border-bottom:1px solid var(--line)">
        <?= csrf_field() ?>
        <input type="hidden" name="template_kind" value="<?= h($tplKind) ?>">
        <label for="tpl_<?= h($tplKind) ?>">
          <?= h($tplLabel) ?>
          <?php if ($tplIsDefault): ?>
            <span class="muted" style="font-weight:600"> · default</span>
          <?php else: ?>
            <span class="muted" style="font-weight:600"> · custom</span>
          <?php endif; ?>
        </label>
        <textarea
          id="tpl_<?= h($tplKind) ?>"
          name="template_body"
          rows="3"
          maxlength="<?= (int) SMS_MAX_LEN ?>"
          data-sms-tpl-body
          data-default="<?= h($tplDefault) ?>"
          placeholder="<?= h($tplDefault) ?>"
        ><?= h($tplBody) ?></textarea>
        <p class="sms-compose-meta">
          <span><span data-sms-tpl-count><?= (int) $tplLen ?></span> / <?= (int) SMS_MAX_LEN ?></span>
          <span class="sms-compose-credits">1 credit per send when ≤<?= (int) SMS_MAX_LEN ?> characters</span>
        </p>
        <div class="actions sms-hub-actions" style="margin-top:10px">
          <button class="btn" type="submit" name="action" value="save_template"><?= icon('check', 16) ?>Save</button>
          <button class="btn ghost" type="submit" name="action" value="reset_template"><?= icon('refresh', 16) ?>Reset to default</button>
        </div>
      </form>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<div class="card form-wide sms-hub" id="sent">
  <div class="card-head"><h2><?= icon('clock', 16) ?>Sent log</h2></div>
  <div class="sms-log-filters-wrap">
    <div class="sms-log-filters" role="navigation" aria-label="Sent log period">
      <?php foreach ($logChips as $key => $label):
          [$chipFrom, $chipTo] = company_sms_log_form_dates($key, '', '', $cid);
          $href = url('company_sms.php?' . http_build_query([
              'range' => $key,
              'from' => $key === 'all' ? '' : $chipFrom,
              'to' => $key === 'all' ? '' : $chipTo,
          ])) . '#sent';
          $count = (int) ($logCounts[$key] ?? 0);
          ?>
        <a class="chip<?= $logPeriod === $key ? ' is-on' : '' ?>" href="<?= h($href) ?>">
          <?= h($label) ?>
          <span class="sms-log-count"><?= $count ?></span>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
  <form class="sms-log-range" method="get" action="<?= h(url('company_sms.php')) ?>#sent">
    <input type="hidden" name="range" value="custom">
    <label class="date-field">
      <span>From</span>
      <input id="sms-log-from" type="date" name="from" value="<?= h($formFrom) ?>" aria-label="From date" required>
    </label>
    <label class="date-field">
      <span>To</span>
      <input id="sms-log-to" type="date" name="to" value="<?= h($formTo) ?>" aria-label="To date" required>
    </label>
    <button class="btn ghost" type="submit">Apply dates</button>
  </form>
  <?php if (!$log): ?>
    <div class="sms-log-empty">
      <div class="sms-log-empty-title"><?= icon('mail', 18) ?>
        <?php if (($logCounts['all'] ?? 0) < 1): ?>
          No SMS sent yet
        <?php else: ?>
          Nothing in this period
        <?php endif; ?>
      </div>
      <p>
        <?php if (($logCounts['all'] ?? 0) < 1): ?>
          Remind from a client or open invoice, or compose a custom message above. Sent texts will show up here.
        <?php else: ?>
          Try <strong>All</strong> or another week/month, or pick a From-To range and tap Apply dates.
        <?php endif; ?>
      </p>
    </div>
  <?php else: ?>
    <div class="table-scroll sms-log-table-wrap">
      <table class="grid sms-log-table">
        <thead>
          <tr>
            <th>When</th>
            <th>Kind</th>
            <th>To</th>
            <th>Status</th>
            <th>Message</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($log as $row):
              $when = trim((string) ($row['created_at'] ?? ''));
              $phoneDisp = (string) ($row['phone'] ?? '');
              if ($phoneDisp !== '' && function_exists('phone_format_international')) {
                  $phoneDisp = phone_format_international($phoneDisp);
              }
              $kind = (string) ($row['kind'] ?? '');
              $kindLabel = $kind === 'custom' ? 'Custom' : (company_sms_template_labels()[$kind] ?? $kind);
              $status = (string) ($row['status'] ?? '');
              $body = (string) ($row['body'] ?? '');
              $statusClass = $status === 'sent' ? 'ok' : ($status === 'failed' ? 'bad' : '');
              ?>
            <tr>
              <td class="date-cell"><?= h($when !== '' ? $when : '-') ?></td>
              <td><?= h($kindLabel) ?></td>
              <td><?= h($phoneDisp !== '' ? $phoneDisp : '-') ?></td>
              <td><?php if ($status !== ''): ?><span class="pill<?= $statusClass !== '' ? ' ' . h($statusClass) : '' ?>"><?= h($status) ?></span><?php else: ?>-<?php endif; ?></td>
              <td class="sms-log-msg" title="<?= h($body) ?>"><?= h($body) ?></td>
              <td class="row-actions">
                <button
                  class="btn ghost sm"
                  type="button"
                  data-sms-view
                  data-when="<?= h($when) ?>"
                  data-kind="<?= h($kindLabel) ?>"
                  data-to="<?= h($phoneDisp) ?>"
                  data-status="<?= h($status) ?>"
                  data-body="<?= h($body) ?>"
                ><?= icon('eye', 14) ?>View</button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="sms-log-modal" id="sms-log-modal" hidden>
  <div class="sms-log-modal-card" role="dialog" aria-modal="true" aria-labelledby="sms-log-modal-title">
    <h3 id="sms-log-modal-title">SMS message</h3>
    <p class="sms-log-modal-meta" id="sms-log-modal-meta"></p>
    <pre class="sms-log-modal-body" id="sms-log-modal-body"></pre>
    <div class="sms-log-modal-actions">
      <button class="btn" type="button" data-sms-view-close>Close</button>
    </div>
  </div>
</div>
<script>
(function () {
  var msg = document.getElementById('message');
  var count = document.getElementById('sms-compose-count');
  var prefix = <?= json_encode($previewPrefix, JSON_UNESCAPED_UNICODE) ?>;
  var max = <?= (int) SMS_MAX_LEN ?>;
  function tick() {
    if (!msg || !count) return;
    var raw = (msg.value || '').trim();
    var body = raw;
    if (raw && prefix && raw.toLowerCase().indexOf(String(prefix).replace(/:\s*$/, '').toLowerCase()) !== 0) {
      body = prefix + raw;
    }
    count.textContent = String(body.length);
    count.style.color = body.length > max ? '#b42318' : '';
  }
  if (msg) {
    msg.addEventListener('input', tick);
    tick();
  }

  document.querySelectorAll('[data-sms-tpl]').forEach(function (form) {
    var area = form.querySelector('[data-sms-tpl-body]');
    var counter = form.querySelector('[data-sms-tpl-count]');
    if (!area || !counter) return;
    function tplTick() {
      var n = (area.value || '').length;
      counter.textContent = String(n);
      counter.style.color = n > max ? '#b42318' : '';
    }
    area.addEventListener('input', tplTick);
    tplTick();
  });

  var modal = document.getElementById('sms-log-modal');
  var metaEl = document.getElementById('sms-log-modal-meta');
  var bodyEl = document.getElementById('sms-log-modal-body');
  function closeModal() {
    if (!modal) return;
    modal.hidden = true;
    document.body.classList.remove('sms-log-modal-open');
  }
  function openModal(btn) {
    if (!modal || !metaEl || !bodyEl || !btn) return;
    var when = btn.getAttribute('data-when') || '';
    var kind = btn.getAttribute('data-kind') || '';
    var to = btn.getAttribute('data-to') || '';
    var status = btn.getAttribute('data-status') || '';
    var bits = [];
    if (when) bits.push(when);
    if (kind) bits.push(kind);
    if (to) bits.push('To ' + to);
    if (status) bits.push(status);
    metaEl.textContent = bits.join(' · ');
    bodyEl.textContent = btn.getAttribute('data-body') || '';
    modal.hidden = false;
    document.body.classList.add('sms-log-modal-open');
    var closeBtn = modal.querySelector('[data-sms-view-close]');
    if (closeBtn) closeBtn.focus();
  }
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var open = t.closest('[data-sms-view]');
    if (open) {
      e.preventDefault();
      openModal(open);
      return;
    }
    if (t.closest('[data-sms-view-close]')) {
      e.preventDefault();
      closeModal();
      return;
    }
    if (t === modal) {
      closeModal();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal && !modal.hidden) closeModal();
  });
})();
</script>
    <?php
    layout_end();
    exit;
}

/* Manual remind (party / document) - unchanged behaviour */
if (!$company || !company_sms_enabled($company)) {
    flash('SMS is not enabled for this desk. Load SMS credits first.', 'err');
    redirect(is_desk_admin() ? 'company_sms_buy.php' : 'company_sms.php');
}

$kind = strtolower(trim((string) ($_GET['kind'] ?? post('kind') ?: 'balance')));
$labels = company_sms_template_labels();
unset($labels['auto_reminder']);
if (!isset($labels[$kind])) {
    $kind = 'balance';
}

$doc = $docId > 0 ? load_document($docId) : null;
if ($docId > 0 && !$doc) {
    flash('That document is not on this desk.', 'err');
    redirect('debtors.php');
}
if ($doc && $partyId < 1) {
    $partyId = (int) ($doc['party_id'] ?? 0);
}

$party = $partyId > 0
    ? (function_exists('party_get') ? party_get($partyId) : db_one('SELECT * FROM parties WHERE id = ? AND company_id = ?', 'ii', [$partyId, $cid]))
    : null;
if (!$party) {
    flash('Pick a client with a phone number to send an SMS.', 'err');
    redirect('clients.php');
}

$phone = company_sms_party_phone($party);
$phoneMissing = $phone === '';
$amountVars = company_sms_resolve_amount($doc, $kind, $cid, $partyId);
$amountLabel = (string) ($amountVars['amount'] ?? '');
$amountRef = (string) ($amountVars['ref'] ?? '');

$brand = branding();
$previewDate = '';
if ($doc) {
    $dueRaw = trim((string) ($doc['due_date'] ?? ''));
    if ($dueRaw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}/', $dueRaw)) {
        $dueTs = strtotime($dueRaw);
        $previewDate = $dueTs ? date('d M Y', $dueTs) : $dueRaw;
    }
}
$preview = company_sms_render($kind, [
    'brand' => (string) ($brand['name'] ?? $company['name'] ?? 'Desk'),
    'name' => (string) ($party['name'] ?? 'client'),
    'amount' => $amountLabel,
    'ref' => $amountRef,
    'date' => $previewDate,
], $cid);
$credits = company_sms_credits($company);
$phoneDisplay = $phone !== '' && function_exists('phone_format_international')
    ? phone_format_international($phone)
    : $phone;

$existingSchedule = ($docId > 0 && function_exists('company_sms_schedule_for_document'))
    ? company_sms_schedule_for_document($cid, $docId)
    : null;
$canSchedule = $docId > 0 && $doc && function_exists('document_is_open_debtor') && document_is_open_debtor($doc)
    && function_exists('company_sms_schedule_upsert');
$cadenceOptions = function_exists('company_sms_schedule_cadence_options')
    ? company_sms_schedule_cadence_options()
    : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $postAction = (string) post('action');
    if ($postAction === 'cancel_sms_schedule' && function_exists('company_sms_schedule_cancel')) {
        $cancelDocId = (int) (post('document_id') ?: $docId);
        if ($cancelDocId > 0) {
            company_sms_schedule_cancel($cid, $cancelDocId);
            flash('Scheduled SMS cancelled.');
        }
        redirect(company_sms_href($partyId, $cancelDocId > 0 ? $cancelDocId : ($docId > 0 ? $docId : null), $kind) . '#sms-waiting');
    }

    if ($postAction === 'edit_sms_schedule' && function_exists('company_sms_schedule_update_waiting')) {
        $editDocId = (int) (post('document_id') ?: $docId);
        $freshCo = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]) ?: $company;
        $parsedEdit = company_sms_schedule_parse_send_at(
            (string) ($_POST['edit_later_date'] ?? ''),
            (string) ($_POST['edit_later_time'] ?? ''),
            $freshCo
        );
        if ($editDocId < 1) {
            flash('That scheduled SMS could not be found.', 'err');
            redirect(company_sms_href($partyId, $docId > 0 ? $docId : null, $kind) . '#sms-waiting');
        }
        if (empty($parsedEdit['ok'])) {
            flash((string) ($parsedEdit['error'] ?? 'Pick a future date and time.'), 'err');
            redirect(company_sms_href($partyId, $editDocId, $kind) . '#sms-waiting');
        }
        $updated = company_sms_schedule_update_waiting(
            $freshCo,
            $editDocId,
            (string) ($_POST['edit_message'] ?? ''),
            $parsedEdit['at']
        );
        if (!empty($updated['ok'])) {
            $when = company_sms_schedule_format_when((string) ($updated['schedule']['next_run_at'] ?? ''));
            flash('Scheduled SMS updated' . ($when !== '' ? (' for ' . $when) : '') . '.');
            redirect(company_sms_href($partyId, $editDocId, $kind) . '#sms-waiting');
        }
        flash((string) ($updated['error'] ?? 'Could not update the scheduled SMS.'), 'err');
        redirect(company_sms_href($partyId, $editDocId, $kind) . '#sms-waiting');
    }

    $fresh = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]) ?: $company;
    $uid = (int) ($user['id'] ?? 0);
    $wantRepeat = !empty($_POST['sms_repeat']);
    $repeatCadence = (string) ($_POST['sms_cadence'] ?? 'every_7');
    $repeatMax = (int) ($_POST['sms_max'] ?? COMPANY_SMS_SCHEDULE_DEFAULT_MAX);
    $typedMessage = trim((string) ($_POST['message'] ?? ''));
    $brandName = (string) ($brand['name'] ?? $company['name'] ?? 'Desk');
    if ($typedMessage !== '' && function_exists('company_sms_prepare_party_message')) {
        $prepared = company_sms_prepare_party_message($typedMessage, $brandName);
        if (empty($prepared['ok'])) {
            flash((string) ($prepared['error'] ?? 'Message is not valid.'), 'err');
            redirect(company_sms_href($partyId, $docId > 0 ? $docId : null, $kind));
        }
        $typedMessage = (string) ($prepared['body'] ?? $typedMessage);
    }

    if ($postAction === 'schedule_later' && $canSchedule) {
        if ($typedMessage === '') {
            flash('Write a message before scheduling.', 'err');
            redirect(company_sms_href($partyId, $docId, $kind));
        }
        $parsed = company_sms_schedule_parse_send_at(
            (string) ($_POST['sms_later_date'] ?? ''),
            (string) ($_POST['sms_later_time'] ?? ''),
            $fresh
        );
        if (empty($parsed['ok'])) {
            flash((string) ($parsed['error'] ?? 'Pick a future date and time.'), 'err');
            redirect(company_sms_href($partyId, $docId, $kind));
        }
        $cadence = $wantRepeat ? $repeatCadence : 'once';
        $maxSends = $wantRepeat ? $repeatMax : 1;
        $sched = company_sms_schedule_upsert(
            $fresh,
            $doc,
            $cadence,
            $maxSends,
            $uid,
            $parsed['at'],
            $typedMessage
        );
        if (!empty($sched['ok'])) {
            $when = company_sms_schedule_format_when((string) ($sched['schedule']['next_run_at'] ?? ''));
            $msg = 'SMS scheduled' . ($when !== '' ? (' for ' . $when) : '') . '.';
            $msg .= ' That first send uses the message you typed (1 credit).';
            if ($wantRepeat) {
                $msg .= ' Later repeats use your SMS template until it is paid or the max is reached.';
            }
            flash($msg);
            redirect(company_sms_href($partyId, $docId, $kind) . '#sms-waiting');
        }
        flash((string) ($sched['error'] ?? 'Could not schedule SMS.'), 'err');
        redirect(company_sms_href($partyId, $docId, $kind));
    }

    if ($typedMessage === '') {
        flash('Write a message before sending.', 'err');
        redirect(company_sms_href($partyId, $docId > 0 ? $docId : null, $kind));
    }
    $sent = company_sms_send_manual(
        $fresh,
        $party,
        $kind,
        $amountLabel,
        $docId,
        $uid,
        $amountRef,
        '',
        $typedMessage
    );
    if (!empty($sent['ok'])) {
        $left = (int) ($sent['credits'] ?? 0);
        $msg = 'SMS sent to ' . ($phoneDisplay !== '' ? $phoneDisplay : 'the client') . '. ' . $left . ' credit' . ($left === 1 ? '' : 's') . ' left.';
        if ($canSchedule && $wantRepeat) {
            $sched = company_sms_schedule_upsert(
                $fresh,
                $doc,
                $repeatCadence,
                $repeatMax,
                $uid,
                null,
                '' // repeats use the template for each debtor
            );
            if (!empty($sched['ok'])) {
                $msg .= ' Auto reminders will use your SMS template.';
            }
        }
        flash($msg);
        if ($docId > 0) {
            redirect('document_view.php?id=' . $docId);
        }
        redirect('client_view.php?id=' . $partyId);
    }
    flash((string) ($sent['error'] ?? 'SMS failed.'), 'err');
    redirect(company_sms_href($partyId, $docId > 0 ? $docId : null, $kind));
}

if (function_exists('company_sms_schedule_lazy_run')) {
    company_sms_schedule_lazy_run($cid);
}

$waitingSchedules = function_exists('company_sms_schedules_waiting')
    ? company_sms_schedules_waiting($cid, $partyId, $docId)
    : [];
$sendHistory = function_exists('company_sms_send_history')
    ? company_sms_send_history($cid, $partyId, $docId)
    : [];

layout_start('Send SMS', $user);
?>
<div class="page-head">
  <div>
    <h1><?= icon('phone') ?>Send SMS</h1>
    <p class="lede">
      Short reminder (≤<?= (int) SMS_MAX_LEN ?> characters) to this client’s phone on file.
      Uses your desk SMS credits - not a separate number field.
    </p>
  </div>
  <div class="actions page-actions">
    <span class="pill"><?= (int) $credits ?> SMS left</span>
    <a class="btn ghost" href="<?= h(url('company_sms.php')) ?>">SMS hub</a>
    <?php if ($docId > 0): ?>
      <a class="btn ghost" href="<?= h(url('document_view.php?id=' . $docId)) ?>">Back</a>
    <?php else: ?>
      <a class="btn ghost" href="<?= h(url('client_view.php?id=' . $partyId)) ?>">Back</a>
    <?php endif; ?>
  </div>
</div>

<?php if ($phoneMissing): ?>
  <div class="card form-wide">
    <p class="flash flash-err" style="margin:0">
      <?= icon('alert', 16) ?>
      <?= h($party['name']) ?> has no phone on file. Edit the client and add a phone number, then send again.
    </p>
    <div class="actions" style="margin-top:14px">
      <a class="btn" href="<?= h(url('client_edit.php?id=' . $partyId)) ?>"><?= icon('pencil') ?>Edit client phone</a>
      <a class="btn ghost" href="<?= h(url('client_view.php?id=' . $partyId)) ?>">Cancel</a>
    </div>
  </div>
<?php else: ?>
<form class="card form-wide" method="post">
  <?= csrf_field() ?>
  <input type="hidden" name="party_id" value="<?= $partyId ?>">
  <input type="hidden" name="document_id" value="<?= $docId ?>">
  <div class="card-head"><h2><?= icon('clients', 16) ?><?= h($party['name']) ?></h2></div>
  <div style="padding:0 22px 8px">
    <p class="hint" style="margin:0 0 12px">
      Sends to <strong><?= h($phoneDisplay) ?></strong> from the client record.
      <?php if ($doc): ?>
        · <?= h(kind_meta($doc['kind'])['singular']) ?> <?= h($doc['number']) ?>
        <?php if ($amountLabel !== ''): ?>
          · <?= $kind === 'received' ? 'Received' : 'Due' ?> <?= h($amountLabel) ?>
        <?php endif; ?>
      <?php elseif ($amountLabel !== ''): ?>
        · <?= $kind === 'received' ? 'Amount' : 'Outstanding' ?> <?= h($amountLabel) ?>
      <?php endif; ?>
    </p>
    <label for="kind">Template</label>
    <select id="kind" name="kind" required data-sms-kind data-current-kind="<?= h($kind) ?>">
      <?php foreach ($labels as $key => $label):
          $href = company_sms_href($partyId, $docId > 0 ? $docId : null, $key);
          ?>
        <option value="<?= h($key) ?>" data-href="<?= h($href) ?>" <?= $kind === $key ? 'selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <?php if (is_desk_admin()): ?>
      <p class="hint" style="margin:8px 0 0">
        <a href="<?= h(url('company_sms.php#templates')) ?>">Edit SMS templates</a>
        - change the wording for your desk (placeholders and Reset to default on the SMS hub).
      </p>
    <?php endif; ?>
    <label for="sms-message" style="margin-top:12px">Message</label>
    <textarea
      id="sms-message"
      name="message"
      rows="4"
      maxlength="<?= (int) SMS_MAX_LEN ?>"
      required
      data-sms-message
      data-template-text="<?= h($preview) ?>"
    ><?= h($preview) ?></textarea>
    <p class="sms-compose-meta" style="margin-top:8px">
      <span><span id="sms-message-count"><?= function_exists('mb_strlen') ? mb_strlen($preview) : strlen($preview) ?></span> / <?= (int) SMS_MAX_LEN ?> characters</span>
      <span class="sms-compose-credits">1 credit if sent · includes business name</span>
    </p>
    <p class="hint" style="margin:8px 0 0">
      Edit the text before you send. Changing the template reloads this box from that template.
      <?php if ($canSchedule): ?>
        Send later uses this text for the first send. Repeat reminders later use your SMS template (names and amounts change per debtor).
      <?php endif; ?>
    </p>
    <?php if ($canSchedule): ?>
      <?php
        $schedActive = $existingSchedule && in_array((string) ($existingSchedule['status'] ?? ''), ['active', 'paused'], true);
        $existingCadence = $schedActive ? (string) ($existingSchedule['cadence'] ?? 'every_7') : 'every_7';
        $defaultCadence = $existingCadence === 'once' ? 'every_7' : $existingCadence;
        $defaultMax = $schedActive
            ? (int) ($existingSchedule['max_sends'] ?? COMPANY_SMS_SCHEDULE_DEFAULT_MAX)
            : COMPANY_SMS_SCHEDULE_DEFAULT_MAX;
        $defaultLater = function_exists('company_sms_schedule_default_send_at')
            ? company_sms_schedule_default_send_at($company)
            : new DateTimeImmutable('+1 hour');
        if ($schedActive && !empty($existingSchedule['next_run_at'])) {
            try {
                $defaultLater = new DateTimeImmutable((string) $existingSchedule['next_run_at']);
            } catch (Throwable $e) {
            }
        }
        $tzAbbr = function_exists('company_sms_schedule_tz_abbr')
            ? company_sms_schedule_tz_abbr($company)
            : 'EAT';
        $repeatChecked = $schedActive && $existingCadence !== 'once';
        $laterChecked = $schedActive && (
            $existingCadence === 'once'
            || (function_exists('company_sms_schedule_is_exact_first') && company_sms_schedule_is_exact_first($existingSchedule))
        );
      ?>
      <div class="sms-schedule">
        <h3 class="sms-schedule-title">Schedule</h3>
        <?php if ($schedActive): ?>
          <div class="sms-schedule-active">
            <span class="pill"><?= h(company_sms_schedule_label($existingSchedule)) ?></span>
            <p class="hint">This reminder is set. Cancel anytime if you no longer need it.</p>
            <button class="btn ghost" type="submit" name="action" value="cancel_sms_schedule">Cancel schedule</button>
          </div>
        <?php endif; ?>
        <label class="sms-check" for="sms-later">
          <input type="checkbox" name="sms_later" value="1" id="sms-later" <?= $laterChecked ? 'checked' : '' ?>>
          <span>Send later</span>
        </label>
        <div class="sms-schedule-panel" id="sms-later-opts" <?= $laterChecked ? '' : 'hidden' ?>>
          <div class="sms-schedule-row">
            <div>
              <label for="sms_later_date">Date</label>
              <input id="sms_later_date" name="sms_later_date" type="date" value="<?= h($defaultLater->format('Y-m-d')) ?>">
            </div>
            <div>
              <label for="sms_later_time">Time</label>
              <input id="sms_later_time" name="sms_later_time" type="time" value="<?= h($defaultLater->format('H:i')) ?>">
            </div>
          </div>
          <p class="hint">To send later: choose the date and time (your desk time, <?= h($tzAbbr) ?>), then press <strong>Send later</strong>. The message above goes out around that time using 1 credit.</p>
        </div>
        <label class="sms-check" for="sms-repeat">
          <input type="checkbox" name="sms_repeat" value="1" id="sms-repeat" <?= $repeatChecked ? 'checked' : '' ?>>
          <span>Repeat automatically</span>
        </label>
        <div class="sms-schedule-panel" id="sms-repeat-opts" <?= $repeatChecked ? '' : 'hidden' ?>>
          <div class="sms-schedule-row">
            <div>
              <label for="sms_cadence">When</label>
              <select id="sms_cadence" name="sms_cadence">
                <?php foreach ($cadenceOptions as $ck => $cl): ?>
                  <option value="<?= h($ck) ?>" <?= $defaultCadence === $ck ? 'selected' : '' ?>><?= h($cl) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label for="sms_max">Max auto sends</label>
              <input id="sms_max" name="sms_max" type="number" min="1" max="12" value="<?= (int) $defaultMax ?>">
            </div>
          </div>
          <p class="hint">We will send up to this many reminders until it is paid. The first send uses the message above; later repeats use your SMS template so each debtor gets the right name and amount.</p>
        </div>
      </div>
    <?php endif; ?>
    <?php if ($credits < 1): ?>
      <p class="flash flash-err" style="margin:12px 0 0">
        <?= icon('alert', 16) ?>No SMS credits left.
        <a href="<?= h(url('company_sms_buy.php')) ?>">Load SMS</a>
        before sending (EgoSMS pool balance does not unlock desk sends).
      </p>
    <?php endif; ?>
    <div class="sms-schedule-actions actions">
      <button class="btn" type="submit" name="action" value="send_now" id="sms-send-now-btn" <?= $credits < 1 ? 'disabled' : '' ?>><?= icon('send') ?>Send SMS</button>
      <?php if ($canSchedule): ?>
        <button class="btn ghost" type="submit" name="action" value="schedule_later" id="sms-later-btn" <?= $credits < 1 ? 'disabled' : '' ?>>Send later</button>
      <?php endif; ?>
      <?php if ($docId > 0): ?>
        <a class="btn ghost" href="<?= h(url('desk_mail.php?type=reminder&id=' . $docId)) ?>"><?= icon('whatsapp', 16) ?>WhatsApp instead</a>
      <?php endif; ?>
    </div>
  </div>
</form>
<script>
(function () {
  var max = <?= (int) SMS_MAX_LEN ?>;
  var area = document.querySelector('[data-sms-message]');
  var count = document.getElementById('sms-message-count');
  var kindSel = document.querySelector('[data-sms-kind]');
  function tick() {
    if (!area || !count) return;
    var n = (area.value || '').length;
    count.textContent = String(n);
    count.style.color = n > max ? '#b42318' : '';
  }
  if (area) {
    area.addEventListener('input', tick);
    tick();
  }
  if (kindSel && area) {
    kindSel.addEventListener('change', function () {
      var opt = kindSel.options[kindSel.selectedIndex];
      var href = opt ? opt.getAttribute('data-href') : '';
      var baseline = area.getAttribute('data-template-text') || '';
      var dirty = (area.value || '') !== baseline;
      if (dirty && !window.confirm('Change template? Your edits will be replaced with the new template text.')) {
        var current = kindSel.getAttribute('data-current-kind') || '';
        for (var i = 0; i < kindSel.options.length; i++) {
          if (kindSel.options[i].value === current) {
            kindSel.selectedIndex = i;
            break;
          }
        }
        return;
      }
      if (href) {
        window.location.href = href;
      }
    });
  }

  var later = document.getElementById('sms-later');
  var laterOpts = document.getElementById('sms-later-opts');
  var repeat = document.getElementById('sms-repeat');
  var repeatOpts = document.getElementById('sms-repeat-opts');
  var sendBtn = document.getElementById('sms-send-now-btn');
  var laterBtn = document.getElementById('sms-later-btn');
  function setPrimary(btn, on) {
    if (!btn) return;
    btn.classList.toggle('ghost', !on);
  }
  function sync() {
    var laterOn = !!(later && later.checked);
    if (laterOpts) laterOpts.hidden = !laterOn;
    if (repeatOpts) repeatOpts.hidden = !(repeat && repeat.checked);
    setPrimary(sendBtn, !laterOn);
    setPrimary(laterBtn, laterOn);
  }
  if (later) later.addEventListener('change', sync);
  if (repeat) repeat.addEventListener('change', sync);
  sync();
})();
</script>
<?php endif; ?>

<div class="card form-wide sms-history" id="sms-waiting" style="margin-top:16px">
  <div class="card-head"><h2><?= icon('clock', 16) ?>Waiting</h2></div>
  <p class="hint" style="padding:0 22px;margin:0 0 10px">
    Times shown are when the SMS is due. It sends on the next hourly check (or sooner if someone opens Debtors / Send SMS after that time) - not always at the exact minute.
  </p>
  <?php if (!$waitingSchedules): ?>
    <p class="hint" style="padding:0 22px 18px;margin:0">No scheduled SMS waiting for this client<?= $docId > 0 ? ' / invoice' : '' ?>.</p>
  <?php else: ?>
    <div class="table-scroll sms-history-table-wrap">
      <table class="grid sms-history-table">
        <thead>
          <tr>
            <th>Send at</th>
            <th>To</th>
            <th>Message</th>
            <th>Status</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($waitingSchedules as $wRow):
              $wRaw = (string) ($wRow['next_run_at'] ?? '');
              $wWhen = company_sms_schedule_format_when($wRaw);
              $wLabel = company_sms_schedule_label($wRow);
              $wStatus = (string) ($wRow['status'] ?? 'active');
              $wBody = trim((string) ($wRow['message_body'] ?? ''));
              $wDoc = (int) ($wRow['document_id'] ?? 0);
              $wSnippet = $wBody !== '' ? $wBody : 'Uses SMS template when it sends';
              $wDate = '';
              $wTime = '';
              if ($wRaw !== '' && preg_match('/^(\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2})/', $wRaw, $wm)) {
                  $wDate = $wm[1];
                  $wTime = $wm[2];
              }
              $wStatusLabel = $wStatus === 'paused' ? 'Paused' : $wLabel;
              ?>
            <tr>
              <td class="date-cell"><?= h($wWhen !== '' ? $wWhen : '-') ?></td>
              <td><?= h($phoneDisplay !== '' ? $phoneDisplay : '-') ?></td>
              <td class="sms-history-msg" title="<?= h($wSnippet) ?>"><?= h($wSnippet) ?></td>
              <td><span class="pill<?= $wStatus === 'paused' ? ' warn' : '' ?>"><?= h($wStatusLabel) ?></span></td>
              <td class="row-actions">
                <button
                  class="btn ghost sm"
                  type="button"
                  data-sms-sched-view
                  data-when="<?= h($wWhen) ?>"
                  data-to="<?= h($phoneDisplay) ?>"
                  data-status="<?= h($wStatusLabel) ?>"
                  data-body="<?= h($wSnippet) ?>"
                ><?= icon('eye', 14) ?>View</button>
                <?php if ($wDoc > 0): ?>
                  <button
                    class="btn ghost sm"
                    type="button"
                    data-sms-sched-edit
                    data-doc="<?= $wDoc ?>"
                    data-date="<?= h($wDate) ?>"
                    data-time="<?= h($wTime) ?>"
                    data-body="<?= h($wBody !== '' ? $wBody : $wSnippet) ?>"
                  ><?= icon('pencil', 14) ?>Edit</button>
                  <form method="post" class="sms-inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="party_id" value="<?= (int) $partyId ?>">
                    <input type="hidden" name="document_id" value="<?= $wDoc ?>">
                    <input type="hidden" name="kind" value="<?= h($kind) ?>">
                    <button class="btn ghost sm" type="submit" name="action" value="cancel_sms_schedule">Cancel</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="card form-wide sms-history" id="sms-sent" style="margin-top:16px">
  <div class="card-head"><h2><?= icon('send', 16) ?>Sent / Failed</h2></div>
  <?php if (!$sendHistory): ?>
    <p class="hint" style="padding:0 22px 18px;margin:0">No sent or failed SMS for this client<?= $docId > 0 ? ' / invoice' : '' ?> yet.</p>
  <?php else: ?>
    <div class="table-scroll sms-history-table-wrap">
      <table class="grid sms-history-table">
        <thead>
          <tr>
            <th>When</th>
            <th>To</th>
            <th>Message</th>
            <th>Status</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($sendHistory as $hRow):
              $hWhen = trim((string) ($hRow['created_at'] ?? ''));
              $hWhenLabel = $hWhen !== '' && function_exists('format_when') ? format_when($hWhen) : ($hWhen !== '' ? $hWhen : '-');
              $hStatus = (string) ($hRow['status'] ?? '');
              $hKind = (string) ($hRow['kind'] ?? '');
              $hKindLabel = $hKind === 'custom' ? 'Custom' : (company_sms_template_labels()[$hKind] ?? $hKind);
              $hPhone = (string) ($hRow['phone'] ?? '');
              if ($hPhone !== '' && function_exists('phone_format_international')) {
                  $hPhone = phone_format_international($hPhone);
              }
              $hBody = trim((string) ($hRow['body'] ?? ''));
              $hErr = trim((string) ($hRow['error'] ?? ''));
              $hPill = $hStatus === 'sent' ? 'ok' : ($hStatus === 'failed' ? 'bad' : '');
              ?>
            <tr>
              <td class="date-cell"><?= h($hWhenLabel) ?></td>
              <td><?= h($hPhone !== '' ? $hPhone : '-') ?></td>
              <td class="sms-history-msg" title="<?= h($hBody) ?>"><?= h($hBody !== '' ? $hBody : '-') ?></td>
              <td>
                <?php if ($hStatus !== ''): ?>
                  <span class="pill<?= $hPill !== '' ? ' ' . h($hPill) : '' ?>"><?= h($hStatus) ?></span>
                <?php else: ?>-<?php endif; ?>
              </td>
              <td class="row-actions">
                <button
                  class="btn ghost sm"
                  type="button"
                  data-sms-hist-view
                  data-when="<?= h($hWhenLabel) ?>"
                  data-to="<?= h($hPhone) ?>"
                  data-status="<?= h($hStatus) ?>"
                  data-kind="<?= h($hKindLabel) ?>"
                  data-body="<?= h($hBody) ?>"
                  data-error="<?= h($hErr) ?>"
                ><?= icon('eye', 14) ?>View</button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="sms-log-modal" id="sms-detail-modal" hidden>
  <div class="sms-log-modal-card" role="dialog" aria-modal="true" aria-labelledby="sms-detail-title">
    <h3 id="sms-detail-title">SMS details</h3>
    <p class="sms-log-modal-meta" id="sms-detail-meta"></p>
    <pre class="sms-log-modal-body" id="sms-detail-body"></pre>
    <p class="flash flash-err" id="sms-detail-error" hidden style="margin:12px 0 0"></p>
    <div class="sms-log-modal-actions">
      <button class="btn" type="button" data-sms-detail-close>Close</button>
    </div>
  </div>
</div>

<div class="sms-log-modal" id="sms-edit-modal" hidden>
  <div class="sms-log-modal-card" role="dialog" aria-modal="true" aria-labelledby="sms-edit-title">
    <h3 id="sms-edit-title">Edit scheduled SMS</h3>
    <form method="post" id="sms-edit-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_sms_schedule">
      <input type="hidden" name="party_id" value="<?= (int) $partyId ?>">
      <input type="hidden" name="kind" value="<?= h($kind) ?>">
      <input type="hidden" name="document_id" id="sms-edit-doc" value="">
      <label for="sms-edit-message">Message</label>
      <textarea id="sms-edit-message" name="edit_message" rows="4" maxlength="<?= (int) SMS_MAX_LEN ?>" required></textarea>
      <p class="sms-compose-meta"><span><span id="sms-edit-count">0</span> / <?= (int) SMS_MAX_LEN ?></span></p>
      <div class="sms-schedule-row" style="margin-top:12px">
        <div>
          <label for="sms-edit-date">Date</label>
          <input id="sms-edit-date" name="edit_later_date" type="date" required>
        </div>
        <div>
          <label for="sms-edit-time">Time</label>
          <input id="sms-edit-time" name="edit_later_time" type="time" required>
        </div>
      </div>
      <p class="hint">Uses your desk time. The SMS becomes due at this time, then sends on the next hourly check (or sooner if the desk is opened after that).</p>
      <div class="sms-log-modal-actions" style="margin-top:14px">
        <button class="btn" type="submit"><?= icon('check', 16) ?>Save</button>
        <button class="btn ghost" type="button" data-sms-edit-close>Close</button>
      </div>
    </form>
  </div>
</div>
<script>
(function () {
  var max = <?= (int) SMS_MAX_LEN ?>;
  var detail = document.getElementById('sms-detail-modal');
  var detailMeta = document.getElementById('sms-detail-meta');
  var detailBody = document.getElementById('sms-detail-body');
  var detailErr = document.getElementById('sms-detail-error');
  var editModal = document.getElementById('sms-edit-modal');
  var editMsg = document.getElementById('sms-edit-message');
  var editCount = document.getElementById('sms-edit-count');
  var editDoc = document.getElementById('sms-edit-doc');
  var editDate = document.getElementById('sms-edit-date');
  var editTime = document.getElementById('sms-edit-time');
  function closeDetail() {
    if (!detail) return;
    detail.hidden = true;
    document.body.classList.remove('sms-log-modal-open');
  }
  function closeEdit() {
    if (!editModal) return;
    editModal.hidden = true;
    document.body.classList.remove('sms-log-modal-open');
  }
  function openDetail(btn) {
    if (!detail || !detailMeta || !detailBody || !btn) return;
    var bits = [];
    if (btn.getAttribute('data-when')) bits.push(btn.getAttribute('data-when'));
    if (btn.getAttribute('data-kind')) bits.push(btn.getAttribute('data-kind'));
    if (btn.getAttribute('data-to')) bits.push('To ' + btn.getAttribute('data-to'));
    if (btn.getAttribute('data-status')) bits.push(btn.getAttribute('data-status'));
    detailMeta.textContent = bits.join(' · ');
    detailBody.textContent = btn.getAttribute('data-body') || '';
    var err = btn.getAttribute('data-error') || '';
    if (detailErr) {
      if (err) {
        detailErr.hidden = false;
        detailErr.textContent = err;
      } else {
        detailErr.hidden = true;
        detailErr.textContent = '';
      }
    }
    detail.hidden = false;
    document.body.classList.add('sms-log-modal-open');
  }
  function tickEdit() {
    if (!editMsg || !editCount) return;
    var n = (editMsg.value || '').length;
    editCount.textContent = String(n);
    editCount.style.color = n > max ? '#b42318' : '';
  }
  if (editMsg) editMsg.addEventListener('input', tickEdit);
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var view = t.closest('[data-sms-sched-view], [data-sms-hist-view]');
    if (view) {
      e.preventDefault();
      openDetail(view);
      return;
    }
    var editBtn = t.closest('[data-sms-sched-edit]');
    if (editBtn && editModal) {
      e.preventDefault();
      if (editDoc) editDoc.value = editBtn.getAttribute('data-doc') || '';
      if (editMsg) editMsg.value = editBtn.getAttribute('data-body') || '';
      if (editDate) editDate.value = editBtn.getAttribute('data-date') || '';
      if (editTime) editTime.value = editBtn.getAttribute('data-time') || '';
      tickEdit();
      editModal.hidden = false;
      document.body.classList.add('sms-log-modal-open');
      return;
    }
    if (t.closest('[data-sms-detail-close]') || t === detail) {
      e.preventDefault();
      closeDetail();
      return;
    }
    if (t.closest('[data-sms-edit-close]') || t === editModal) {
      e.preventDefault();
      closeEdit();
    }
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    closeDetail();
    closeEdit();
  });
})();
</script>
<?php layout_end(); ?>
