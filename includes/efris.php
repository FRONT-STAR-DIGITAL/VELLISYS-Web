<?php
declare(strict_types=1);

/**
 * Company EFRIS (URA fiscalisation) — super-admin opt-in only.
 *
 * Desks never self-enable. Default is off for every company until a platform
 * admin ticks Enable EFRIS on admin_company.php. Live URA submit comes later;
 * this module owns the gate, eligibility, and stored FDN/verification display.
 */

function company_efris_enabled(?array $company = null): bool
{
    $company = $company ?? (function_exists('current_company') ? current_company() : null);
    if (!$company) {
        return false;
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'companies', 'efris_enabled')) {
        return false;
    }
    return (int) ($company['efris_enabled'] ?? 0) === 1;
}

/**
 * Super-admin: enable / disable EFRIS for one desk.
 *
 * @return array{ok:bool,error?:string,enabled?:bool}
 */
function company_efris_admin_save(int $companyId, bool $enabled): array
{
    if ($companyId < 1) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'companies', 'efris_enabled')) {
        return ['ok' => false, 'error' => 'EFRIS column is not ready yet. Reload and try again.'];
    }
    try {
        db_exec(
            'UPDATE companies SET efris_enabled = ? WHERE id = ?',
            'ii',
            [$enabled ? 1 : 0, $companyId]
        );
        $row = db_one('SELECT efris_enabled FROM companies WHERE id = ?', 'i', [$companyId]);
        return [
            'ok' => true,
            'enabled' => (int) ($row['efris_enabled'] ?? 0) === 1,
        ];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save EFRIS setting.'];
    }
}

/** Invoice or standalone sale receipt — not payment allocations. */
function document_efris_eligible(?array $doc): bool
{
    if (!$doc || ($doc['status'] ?? '') === 'void') {
        return false;
    }
    $kind = (string) ($doc['kind'] ?? '');
    if ($kind === 'invoice') {
        return true;
    }
    if ($kind === 'receipt') {
        // Sale / till receipts only. Payment receipts allocate an existing supply.
        if (function_exists('receipt_is_sale')) {
            return receipt_is_sale($doc);
        }
        return (int) ($doc['related_id'] ?? 0) <= 0;
    }
    if (in_array($kind, ['refund', 'return_note'], true)) {
        return true;
    }
    return false;
}

function document_efris_fdn(?array $doc): string
{
    return trim((string) ($doc['efris_fdn'] ?? ''));
}

function document_efris_verification(?array $doc): string
{
    return trim((string) ($doc['efris_verification'] ?? ''));
}

function document_is_fiscalised(?array $doc): bool
{
    return document_efris_fdn($doc) !== '';
}

/**
 * Persist fiscal marks after a future URA / gateway success.
 * No-op when the desk does not have EFRIS enabled.
 *
 * @param array<string,mixed> $payload
 * @return array{ok:bool,error?:string}
 */
function document_efris_store_marks(int $documentId, string $fdn, string $verification, array $payload = []): array
{
    if ($documentId < 1) {
        return ['ok' => false, 'error' => 'Document missing.'];
    }
    if (!company_efris_enabled()) {
        return ['ok' => false, 'error' => 'EFRIS is not enabled for this desk.'];
    }
    $fdn = trim($fdn);
    $verification = trim($verification);
    if ($fdn === '') {
        return ['ok' => false, 'error' => 'FDN is required.'];
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'documents', 'efris_fdn')) {
        return ['ok' => false, 'error' => 'EFRIS document columns are not ready.'];
    }
    $json = $payload !== []
        ? (json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}')
        : '';
    try {
        db_exec(
            'UPDATE documents SET efris_fdn=?, efris_verification=?, efris_payload=? WHERE id=? AND company_id=?',
            'sssii',
            [
                mb_substr($fdn, 0, 40),
                mb_substr($verification, 0, 16),
                $json !== '' ? $json : null,
                $documentId,
                current_company_id(),
            ]
        );
        return ['ok' => true];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save EFRIS marks.'];
    }
}

/** Desk panel on document view — only when super admin enabled EFRIS. */
function render_document_efris_panel(?array $doc): void
{
    if (!$doc || !company_efris_enabled() || !document_efris_eligible($doc)) {
        return;
    }
    $fdn = document_efris_fdn($doc);
    $ver = document_efris_verification($doc);
    $fiscalised = $fdn !== '';
    $kindLabel = function_exists('kind_meta')
        ? (string) (kind_meta((string) ($doc['kind'] ?? ''))['singular'] ?? 'Document')
        : 'Document';
    ?>
  <div class="card form-wide" style="margin-top:16px" id="efris">
    <div class="card-head"><h2><?= icon('hash', 16) ?>EFRIS</h2></div>
    <div style="padding:0 22px 22px">
      <?php if ($fiscalised): ?>
        <p style="margin:0 0 8px">
          <span class="pill">Fiscalised</span>
          · FDN <strong class="mono"><?= h($fdn) ?></strong>
          <?php if ($ver !== ''): ?>
            · Verification <strong class="mono"><?= h($ver) ?></strong>
          <?php endif; ?>
        </p>
        <p class="hint" style="margin:0">
          URA fiscal marks for this <?= h(strtolower($kindLabel)) ?>. Live submit / refresh will use the company EFRIS connection when configured.
        </p>
      <?php else: ?>
        <p style="margin:0 0 8px"><span class="pill">Not fiscalised</span></p>
        <p class="hint" style="margin:0">
          EFRIS is enabled for this desk by Vellisys. Fiscalise to URA is not connected yet — this <?= h(strtolower($kindLabel)) ?> is ready for when the link is switched on.
        </p>
      <?php endif; ?>
    </div>
  </div>
    <?php
}
