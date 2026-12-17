<?php
declare(strict_types=1);

/**
 * Super admin Records UI: the Modules toggle on the company page and the column editor.
 * The editor reuses the custom-fields editor markup (to-order-row, move arrows, X, "Add usual
 * field") from client_fields.php; X archives instead of deleting.
 */

/** Records controls shown with the other desk modules on the company page. */
function render_company_records_module(array $company): void
{
    $on = company_records_enabled($company);
    $only = company_records_only($company);
    $id = (int) ($company['id'] ?? 0);
    ?>
    <div class="company-modules records-module" data-records-module style="margin-top:16px">
      <p class="hint" style="margin:12px 0 6px;font-weight:700">Records</p>
      <input type="hidden" name="records_flags_posted" value="1">
      <div class="form-grid" style="gap:8px">
        <label class="check" for="mod_records" style="align-items:flex-start">
          <input id="mod_records" type="checkbox" name="records_enabled" value="1" <?= $on ? 'checked' : '' ?> data-records-enable>
          <span>
            <strong>Records</strong>
            <span class="hint" style="display:block;margin:2px 0 0">Plain record keeping with columns you define. Not invoices or stock.</span>
          </span>
        </label>
        <label class="check" for="mod_records_only" style="align-items:flex-start">
          <input id="mod_records_only" type="checkbox" name="records_only" value="1" <?= $only ? 'checked' : '' ?>>
          <span>
            <strong>Records only</strong>
            <span class="hint" style="display:block;margin:2px 0 0">The desk shows just Records, settings, profile and billing. Sales and stock pages are hidden.</span>
          </span>
        </label>
      </div>
      <?php if ($id > 0): ?>
        <p style="margin:8px 0 0"><a class="btn ghost sm" href="<?= h(url('admin_company_records.php?id=' . $id)) ?>"><?= icon('pencil', 14) ?>Edit Records columns</a></p>
      <?php endif; ?>
    </div>
    <?php
}

/**
 * One column row. $f is null for the blank template row, or a records_fields() row.
 * Class names and data attributes match the custom-fields editor so its reorder JS applies.
 */
function render_records_column_row(?array $f, string $token, array $preset = []): void
{
    $isNew = $f === null;
    $label = $isNew ? (string) ($preset['label'] ?? '') : (string) $f['label'];
    $type = $isNew ? (string) ($preset['type'] ?? 'text') : (string) $f['type'];
    $required = !$isNew && !empty($f['required']);
    $status = $isNew ? 'active' : (string) $f['status'];
    $options = $isNew ? implode("\n", (array) ($preset['options'] ?? [])) : implode("\n", (array) ($f['options_list'] ?? []));
    $n = 'col[' . $token . ']';
    $archived = $status === 'archived';
    ?>
    <div class="to-order-row rec-col-row<?= $archived ? ' is-archived' : '' ?>" data-to-order-row data-to-kind="extra" data-rec-row<?= $isNew ? ' data-rec-new' : '' ?>>
      <div class="to-order-move">
        <button class="btn ghost sm to-order-btn" type="button" data-to-move="-1" aria-label="Move up"><?= icon('chevron-up', 16) ?></button>
        <button class="btn ghost sm to-order-btn" type="button" data-to-move="1" aria-label="Move down"><?= icon('chevron-down', 16) ?></button>
      </div>
      <input type="hidden" name="col_order[]" value="<?= h($token) ?>">
      <input type="hidden" name="<?= h($n) ?>[archived]" value="<?= $archived ? '1' : '0' ?>" data-rec-archived>
      <input name="<?= h($n) ?>[label]" value="<?= h($label) ?>" maxlength="80" placeholder="e.g. Vehicle no" aria-label="Column name" data-rec-label>
      <?php if ($isNew): ?>
        <select name="<?= h($n) ?>[type]" aria-label="Column type" data-rec-type>
          <?php foreach (records_field_types() as $tk => $tl): ?>
            <option value="<?= h($tk) ?>" <?= $type === $tk ? 'selected' : '' ?>><?= h($tl) ?></option>
          <?php endforeach; ?>
        </select>
      <?php else: ?>
        <select aria-label="Column type" title="A column's type cannot change after it is created" disabled data-rec-type>
          <?php foreach (records_field_types() as $tk => $tl): ?>
            <option value="<?= h($tk) ?>" <?= $type === $tk ? 'selected' : '' ?>><?= h($tl) ?></option>
          <?php endforeach; ?>
        </select>
      <?php endif; ?>
      <button class="btn ghost sm to-order-remove rec-archive" type="button" data-rec-archive aria-label="<?= $isNew ? 'Remove column' : 'Archive column' ?>" title="<?= $isNew ? 'Remove' : 'Archive - keeps saved data' ?>"><?= icon('x', 14) ?></button>
      <button class="btn ghost sm rec-restore" type="button" data-rec-restore aria-label="Restore column" <?= $archived ? '' : 'hidden' ?>>Restore</button>
      <div class="rec-col-extra">
        <label class="check"><input type="checkbox" name="<?= h($n) ?>[required]" value="1" <?= $required ? 'checked' : '' ?>> Required</label>
        <label class="rec-vis">In table
          <select name="<?= h($n) ?>[vis]" aria-label="Show in table">
            <option value="active" <?= $status !== 'hidden' ? 'selected' : '' ?>>Shown</option>
            <option value="hidden" <?= $status === 'hidden' ? 'selected' : '' ?>>Hidden</option>
          </select>
        </label>
        <span class="to-order-kind rec-archived-tag">Archived - saved data is kept</span>
        <div class="rec-col-options" data-rec-options <?= $type === 'dropdown' ? '' : 'hidden' ?>>
          <label>Dropdown options (one per line)
            <textarea name="<?= h($n) ?>[options]" rows="3" aria-label="Dropdown options"><?= h($options) ?></textarea>
          </label>
        </div>
      </div>
    </div>
    <?php
}

/** The whole editor: rows, Add usual field, Add custom column, and the blank row template. */
function render_records_columns_editor(int $companyId): void
{
    $fields = records_fields($companyId, ['active', 'hidden', 'archived']);
    $liveCount = count(array_filter($fields, static fn (array $f): bool => $f['status'] !== 'archived'));
    ?>
    <fieldset class="client-fields-box rec-columns-box">
      <legend>Columns</legend>
      <p class="hint">Use the arrows to reorder. X archives a column: it leaves the table and forms, and its saved data comes back if you restore it. A column's type cannot change once created. <?= (int) $liveCount ?> of <?= (int) RECORDS_MAX_ACTIVE_FIELDS ?> columns in use.</p>
      <div class="to-order-list" data-to-order="records" data-rec-list data-rec-limit="<?= (int) RECORDS_MAX_ACTIVE_FIELDS ?>">
        <?php foreach ($fields as $f): ?>
          <?php render_records_column_row($f, (string) (int) $f['id']); ?>
        <?php endforeach; ?>
      </div>
      <p class="empty" data-rec-empty <?= $fields ? 'hidden' : '' ?>>No columns yet. Add a usual field or a custom column below.</p>
      <div class="to-order-add">
        <label class="sr-only" for="rec_add_usual">Add a usual field</label>
        <select id="rec_add_usual" data-rec-add-usual>
          <option value="">Add usual field...</option>
          <?php foreach (records_usual_fields() as $key => $u): ?>
            <option value="<?= h($key) ?>" data-label="<?= h($u['label']) ?>" data-type="<?= h($u['type']) ?>" data-options="<?= h(implode("\n", $u['options'])) ?>"><?= h($u['label']) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn ghost sm" type="button" data-rec-add-custom><?= icon('plus', 14) ?>Add custom column</button>
      </div>
      <template data-rec-template><?php render_records_column_row(null, '__T__'); ?></template>
    </fieldset>
    <?php
}
