<?php
declare(strict_types=1);

/**
 * Minimal auto SMS reminders for open debtors (from Send SMS form).
 * Quiet hours: 08:00-20:00 desk timezone. Cron + throttled lazy runner.
 */

const COMPANY_SMS_SCHEDULE_QUIET_START = 8;
const COMPANY_SMS_SCHEDULE_QUIET_END = 20;
const COMPANY_SMS_SCHEDULE_DEFAULT_MAX = 3;
const COMPANY_SMS_SCHEDULE_BATCH = 80;

/** @return array<string,string> */
function company_sms_schedule_cadence_options(): array
{
    return [
        'on_due' => 'On due date',
        'every_3' => 'Every 3 days',
        'every_7' => 'Every 7 days',
    ];
}

function company_sms_schedule_normalize_cadence(string $raw): string
{
    $raw = strtolower(trim($raw));
    if ($raw === 'once') {
        return 'once';
    }
    return array_key_exists($raw, company_sms_schedule_cadence_options()) ? $raw : 'every_7';
}

/** Short zone label for hints (e.g. EAT). */
function company_sms_schedule_tz_abbr(?array $company = null): string
{
    try {
        $now = company_sms_schedule_desk_now($company);
        $abbr = trim($now->format('T'));
        // Letter abbreviations (EAT) vs numeric offsets (+03). Use # delimiters so '/' is safe.
        if ($abbr !== '' && !preg_match('#^[+\\-]?\\d#', $abbr)) {
            return $abbr;
        }
    } catch (Throwable $e) {
    }
    return 'EAT';
}

/** Default Send later: next whole hour at least ~1 hour ahead (desk TZ). */
function company_sms_schedule_default_send_at(?array $company = null): DateTimeImmutable
{
    $now = company_sms_schedule_desk_now($company);
    $plus = $now->modify('+1 hour');
    $candidate = $plus->setTime((int) $plus->format('G'), 0, 0);
    if ($candidate <= $now) {
        $candidate = $candidate->modify('+1 hour');
    }
    return $candidate;
}

/**
 * Explicit Send later times skip quiet hours on the first fire.
 * Recurring slots land on 08:00:00 and still respect 8am-8pm.
 */
function company_sms_schedule_is_exact_first(array $schedule): bool
{
    if (company_sms_schedule_normalize_cadence((string) ($schedule['cadence'] ?? '')) === 'once') {
        return true;
    }
    if (!empty($schedule['last_sent_at'])) {
        return false;
    }
    $next = trim((string) ($schedule['next_run_at'] ?? ''));
    return $next !== '' && !preg_match('/\s08:00:00$/', $next);
}

function company_sms_schedule_format_when(string $at): string
{
    $at = trim($at);
    if ($at === '') {
        return '';
    }
    try {
        $dt = new DateTimeImmutable($at);
        return $dt->format('j M Y, g:i A');
    } catch (Throwable $e) {
        return $at;
    }
}

/**
 * @return array{ok:bool,error?:string,at?:DateTimeImmutable}
 */
function company_sms_schedule_parse_send_at(string $date, string $time, ?array $company = null): array
{
    $date = trim($date);
    $time = trim($time);
    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return ['ok' => false, 'error' => 'Pick a send date.'];
    }
    if ($time === '' || !preg_match('/^\d{1,2}:\d{2}/', $time)) {
        return ['ok' => false, 'error' => 'Pick a send time.'];
    }
    if (!preg_match('/^\d{2}:\d{2}/', $time)) {
        $parts = explode(':', $time);
        $time = sprintf('%02d:%02d', (int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0));
    }
    $time = substr($time, 0, 5) . ':00';
    try {
        $tz = company_sms_schedule_desk_now($company)->getTimezone();
        $at = new DateTimeImmutable($date . ' ' . $time, $tz);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'That date and time is not valid.'];
    }
    $now = company_sms_schedule_desk_now($company);
    if ($at <= $now) {
        return ['ok' => false, 'error' => 'Send later must be in the future.'];
    }
    return ['ok' => true, 'at' => $at];
}

function company_sms_schedule_normalize_max(int $max): int
{
    return max(1, min(12, $max > 0 ? $max : COMPANY_SMS_SCHEDULE_DEFAULT_MAX));
}

function company_sms_schedule_ensure_table(): void
{
    if (function_exists('folio_ensure_company_sms_schedules')) {
        folio_ensure_company_sms_schedules(db());
    }
}

function company_sms_schedule_desk_now(?array $company = null): DateTimeImmutable
{
    $tzName = 'Africa/Kampala';
    try {
        if ($company && function_exists('sanitize_company_timezone')) {
            $tzName = sanitize_company_timezone((string) ($company['timezone'] ?? $tzName));
        } elseif (function_exists('company_timezone_id')) {
            $tzName = company_timezone_id();
        }
        return new DateTimeImmutable('now', new DateTimeZone($tzName));
    } catch (Throwable $e) {
        return new DateTimeImmutable('now', new DateTimeZone('Africa/Kampala'));
    }
}

function company_sms_schedule_in_quiet_window(DateTimeImmutable $now): bool
{
    $h = (int) $now->format('G');
    return $h >= COMPANY_SMS_SCHEDULE_QUIET_START && $h < COMPANY_SMS_SCHEDULE_QUIET_END;
}

function company_sms_schedule_next_slot(DateTimeImmutable $from, string $cadence, ?string $dueDate): DateTimeImmutable
{
    $cadence = company_sms_schedule_normalize_cadence($cadence);
    $atEight = static function (DateTimeImmutable $d): DateTimeImmutable {
        return $d->setTime(COMPANY_SMS_SCHEDULE_QUIET_START, 0, 0);
    };
    if ($cadence === 'on_due') {
        $due = trim((string) $dueDate);
        if ($due !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
            $dueDt = $atEight(new DateTimeImmutable($due, $from->getTimezone()));
            if ($dueDt > $from) {
                return $dueDt;
            }
        }
        // Due already passed: next quiet morning.
        $tomorrow = $atEight($from->modify('+1 day'));
        if ($from->format('G') < COMPANY_SMS_SCHEDULE_QUIET_START) {
            return $atEight($from);
        }
        return $tomorrow;
    }
    $days = $cadence === 'every_3' ? 3 : 7;
    $next = $atEight($from->modify('+' . $days . ' days'));
    return $next;
}

/**
 * Ensure schedules table + message_body column exist (self-heal after deploys).
 */
function company_sms_schedule_ensure_message_body_column(): bool
{
    company_sms_schedule_ensure_table();
    if (!function_exists('db') || !function_exists('db_has_column')) {
        return false;
    }
    try {
        $db = db();
        if (db_has_column($db, 'company_sms_schedules', 'message_body', true)) {
            return true;
        }
        @$db->query("ALTER TABLE company_sms_schedules ADD COLUMN message_body VARCHAR(200) NOT NULL DEFAULT ''");
        return db_has_column($db, 'company_sms_schedules', 'message_body', true);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Plain words for schedule save failures (no SQL dumps).
 */
function company_sms_schedule_plain_error(Throwable $e): string
{
    $raw = strtolower(trim($e->getMessage()));
    if ($raw === '') {
        return 'Could not save the scheduled SMS. Try again.';
    }
    if (str_contains($raw, 'parameter mismatch') || str_contains($raw, 'bind')) {
        return 'Could not save the scheduled SMS (form data did not match). Reload and try again.';
    }
    if (str_contains($raw, 'unknown column') && str_contains($raw, 'message_body')) {
        return 'SMS scheduling needs a quick database update. Reload this page and try again.';
    }
    if (str_contains($raw, 'unknown column') || str_contains($raw, "doesn't exist")) {
        return 'SMS scheduling is not fully set up on this desk yet. Reload and try again.';
    }
    if (str_contains($raw, 'duplicate')) {
        return 'A schedule for this invoice already exists. Cancel it first, or change the time and save again.';
    }
    if (str_contains($raw, 'datetime') || str_contains($raw, 'incorrect')) {
        return 'That send date or time could not be saved. Pick another time and try again.';
    }
    return 'Could not save the scheduled SMS. Try again in a moment.';
}

/**
 * Build INSERT/UPDATE bind plan for a schedule row (testable without MySQL).
 *
 * @return array{sql:string,types:string,params:array,id?:int}
 */
function company_sms_schedule_write_plan(
    bool $isUpdate,
    int $existingId,
    int $cid,
    int $docId,
    int $partyId,
    int $userId,
    string $cadence,
    int $maxSends,
    int $remaining,
    string $nextStr,
    string $stamp,
    string $messageBody,
    bool $hasMessageCol
): array {
    if ($isUpdate) {
        if ($hasMessageCol) {
            // party, user, cadence, max, remaining, next, status, message, updated, id
            return [
                'sql' => 'UPDATE company_sms_schedules
                     SET party_id=?, user_id=?, cadence=?, max_sends=?, remaining=?, next_run_at=?,
                         status=?, last_claim_key=\'\', pause_reason=\'\', message_body=?, updated_at=?
                     WHERE id=?',
                'types' => 'iisiissssi',
                'params' => [
                    $partyId,
                    $userId,
                    $cadence,
                    $maxSends,
                    $remaining,
                    $nextStr,
                    'active',
                    $messageBody,
                    $stamp,
                    $existingId,
                ],
                'id' => $existingId,
            ];
        }
        return [
            'sql' => 'UPDATE company_sms_schedules
                     SET party_id=?, user_id=?, cadence=?, max_sends=?, remaining=?, next_run_at=?,
                         status=?, last_claim_key=\'\', pause_reason=\'\', updated_at=?
                     WHERE id=?',
            'types' => 'iisiiissi',
            'params' => [
                $partyId,
                $userId,
                $cadence,
                $maxSends,
                $remaining,
                $nextStr,
                'active',
                $stamp,
                $existingId,
            ],
            'id' => $existingId,
        ];
    }
    if ($hasMessageCol) {
        return [
            'sql' => 'INSERT INTO company_sms_schedules
                 (company_id, document_id, party_id, user_id, cadence, max_sends, remaining, next_run_at, status, message_body, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            'types' => 'iiiisiisssss',
            'params' => [
                $cid,
                $docId,
                $partyId,
                $userId,
                $cadence,
                $maxSends,
                $remaining,
                $nextStr,
                'active',
                $messageBody,
                $stamp,
                $stamp,
            ],
        ];
    }
    return [
        'sql' => 'INSERT INTO company_sms_schedules
                 (company_id, document_id, party_id, user_id, cadence, max_sends, remaining, next_run_at, status, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        'types' => 'iiiisiissss',
        'params' => [
            $cid,
            $docId,
            $partyId,
            $userId,
            $cadence,
            $maxSends,
            $remaining,
            $nextStr,
            'active',
            $stamp,
            $stamp,
        ],
    ];
}

/**
 * @return array{ok:bool,error?:string,schedule?:array}
 */
function company_sms_schedule_upsert(
    array $company,
    array $doc,
    string $cadence,
    int $maxSends,
    int $userId = 0,
    ?DateTimeImmutable $sendAt = null,
    string $messageBody = ''
): array {
    company_sms_schedule_ensure_table();
    $hasMessageCol = company_sms_schedule_ensure_message_body_column();
    $cid = (int) ($company['id'] ?? 0);
    $docId = (int) ($doc['id'] ?? 0);
    $partyId = (int) ($doc['party_id'] ?? 0);
    if ($cid < 1 || $docId < 1 || $partyId < 1) {
        return ['ok' => false, 'error' => 'Document is missing.'];
    }
    if (!function_exists('document_is_open_debtor') || !document_is_open_debtor($doc)) {
        return ['ok' => false, 'error' => 'Only open balances can be scheduled.'];
    }
    $cadence = company_sms_schedule_normalize_cadence($cadence);
    $maxSends = $cadence === 'once' ? 1 : company_sms_schedule_normalize_max($maxSends);
    $now = company_sms_schedule_desk_now($company);
    if ($sendAt !== null) {
        if ($sendAt->getTimezone()->getName() !== $now->getTimezone()->getName()) {
            $sendAt = $sendAt->setTimezone($now->getTimezone());
        }
        if ($sendAt <= $now) {
            return ['ok' => false, 'error' => 'Send later must be in the future.'];
        }
        $next = $sendAt;
    } elseif ($cadence === 'once') {
        return ['ok' => false, 'error' => 'Pick a send date and time.'];
    } else {
        $next = company_sms_schedule_next_slot($now, $cadence, (string) ($doc['due_date'] ?? ''));
    }
    // on_due with max>1 still only fires once on/after due (remaining = 1).
    $remaining = ($cadence === 'on_due' || $cadence === 'once') ? 1 : $maxSends;
    $stamp = $now->format('Y-m-d H:i:s');
    $nextStr = $next->format('Y-m-d H:i:s');
    // Store typed message for the next fire only (Send later / first repeat). Cleared after send.
    $messageBody = trim(preg_replace('/\s+/', ' ', $messageBody) ?? $messageBody);
    $maxLen = defined('SMS_MAX_LEN') ? (int) SMS_MAX_LEN : 160;
    if (function_exists('mb_substr')) {
        $messageBody = mb_substr($messageBody, 0, $maxLen);
    } else {
        $messageBody = substr($messageBody, 0, $maxLen);
    }

    $run = static function (bool $withMessage) use (
        $cid,
        $docId,
        $partyId,
        $userId,
        $cadence,
        $maxSends,
        $remaining,
        $nextStr,
        $stamp,
        $messageBody
    ): array {
        $existing = company_sms_schedule_for_document($cid, $docId);
        $isUpdate = (bool) $existing;
        $existingId = (int) ($existing['id'] ?? 0);
        $plan = company_sms_schedule_write_plan(
            $isUpdate,
            $existingId,
            $cid,
            $docId,
            $partyId,
            $userId,
            $cadence,
            $maxSends,
            $remaining,
            $nextStr,
            $stamp,
            $messageBody,
            $withMessage
        );
        // Guard: placeholders, types, and params must always match (caught the stamp-96 bind bug).
        $ph = substr_count($plan['sql'], '?');
        if ($ph !== strlen($plan['types']) || $ph !== count($plan['params'])) {
            throw new InvalidArgumentException('SQL parameter mismatch.');
        }
        $newId = db_exec($plan['sql'], $plan['types'], $plan['params']);
        $id = $isUpdate ? $existingId : (int) $newId;
        $row = company_sms_schedule_by_id($id);
        if (!$row) {
            throw new RuntimeException('Schedule row missing after save.');
        }
        return $row;
    };

    try {
        $row = $run($hasMessageCol);
        return ['ok' => true, 'schedule' => $row];
    } catch (Throwable $e) {
        $msg = strtolower($e->getMessage());
        // Self-heal: column missing mid-request → add it and retry once; or fall back without it.
        if (str_contains($msg, 'message_body') || str_contains($msg, 'unknown column')) {
            $healed = company_sms_schedule_ensure_message_body_column();
            try {
                $row = $run($healed);
                return ['ok' => true, 'schedule' => $row];
            } catch (Throwable $e2) {
                if ($healed) {
                    return ['ok' => false, 'error' => company_sms_schedule_plain_error($e2)];
                }
                try {
                    $row = $run(false);
                    return ['ok' => true, 'schedule' => $row];
                } catch (Throwable $e3) {
                    return ['ok' => false, 'error' => company_sms_schedule_plain_error($e3)];
                }
            }
        }
        return ['ok' => false, 'error' => company_sms_schedule_plain_error($e)];
    }
}

function company_sms_schedule_by_id(int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    try {
        return db_one('SELECT * FROM company_sms_schedules WHERE id = ?', 'i', [$id]) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function company_sms_schedule_for_document(int $companyId, int $documentId): ?array
{
    if ($companyId < 1 || $documentId < 1) {
        return null;
    }
    company_sms_schedule_ensure_table();
    try {
        return db_one(
            'SELECT * FROM company_sms_schedules WHERE company_id = ? AND document_id = ? LIMIT 1',
            'ii',
            [$companyId, $documentId]
        ) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** @return array<int,array> keyed by document_id */
function company_sms_schedules_for_documents(int $companyId, array $documentIds): array
{
    $out = [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $documentIds))));
    if ($companyId < 1 || !$ids) {
        return $out;
    }
    company_sms_schedule_ensure_table();
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $types = 'i' . str_repeat('i', count($ids));
        $rows = db_all(
            "SELECT * FROM company_sms_schedules
             WHERE company_id = ? AND document_id IN ($ph) AND status IN ('active','paused')",
            $types,
            array_merge([$companyId], $ids)
        );
        foreach ($rows as $row) {
            $out[(int) $row['document_id']] = $row;
        }
    } catch (Throwable $e) {
    }
    return $out;
}

function company_sms_schedule_cancel(int $companyId, int $documentId): bool
{
    if ($companyId < 1 || $documentId < 1) {
        return false;
    }
    company_sms_schedule_ensure_table();
    try {
        $now = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
        db_exec(
            "UPDATE company_sms_schedules SET status='cancelled', updated_at=?
             WHERE company_id=? AND document_id=? AND status IN ('active','paused')",
            'sii',
            [$now, $companyId, $documentId]
        );
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function company_sms_schedule_mark(int $scheduleId, string $status, string $reason = ''): void
{
    if ($scheduleId < 1) {
        return;
    }
    $status = strtolower(trim($status));
    if (!in_array($status, ['active', 'paused', 'done', 'cancelled'], true)) {
        return;
    }
    try {
        $now = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
        db_exec(
            'UPDATE company_sms_schedules SET status=?, pause_reason=?, updated_at=? WHERE id=?',
            'sssi',
            [$status, substr($reason, 0, 80), $now, $scheduleId]
        );
    } catch (Throwable $e) {
    }
}

function company_sms_schedule_claim(int $scheduleId, string $key): bool
{
    if ($scheduleId < 1 || $key === '') {
        return false;
    }
    // schema_meta INSERT = once-only across cron + lazy.
    try {
        $metaKey = 'sms_sched_' . $scheduleId . '_' . $key;
        db_exec("INSERT INTO schema_meta (k, v) VALUES (?, '1')", 's', [$metaKey]);
        db_exec(
            'UPDATE company_sms_schedules SET last_claim_key=?, updated_at=? WHERE id=?',
            'ssi',
            [
                substr($key, 0, 64),
                function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s'),
                $scheduleId,
            ]
        );
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function company_sms_schedule_label(?array $schedule): string
{
    if (!$schedule) {
        return '';
    }
    $opts = company_sms_schedule_cadence_options();
    $cadence = company_sms_schedule_normalize_cadence((string) ($schedule['cadence'] ?? ''));
    $when = company_sms_schedule_format_when((string) ($schedule['next_run_at'] ?? ''));
    $left = (int) ($schedule['remaining'] ?? 0);
    $status = (string) ($schedule['status'] ?? '');
    if ($cadence === 'once') {
        $label = $when !== '' ? $when : 'Once';
    } else {
        $label = $opts[$cadence] ?? $cadence;
        if ($status === 'active' && $when !== '' && company_sms_schedule_is_exact_first($schedule)) {
            $label .= ' · from ' . $when;
        }
    }
    if ($status === 'paused') {
        return 'Paused · ' . $label;
    }
    if ($status === 'active') {
        $out = 'Scheduled · ' . $label;
        if ($cadence !== 'once' && $left > 0) {
            $out .= ' · ' . $left . ' left';
        }
        return $out;
    }
    return $label;
}

/**
 * Send one auto reminder for a loaded schedule row.
 *
 * @return array{ok:bool,skipped?:bool,error?:string,credits?:int}
 */
function company_sms_schedule_send_one(array $schedule): array
{
    $id = (int) ($schedule['id'] ?? 0);
    $cid = (int) ($schedule['company_id'] ?? 0);
    $docId = (int) ($schedule['document_id'] ?? 0);
    $partyId = (int) ($schedule['party_id'] ?? 0);
    if ($id < 1 || $cid < 1 || $docId < 1) {
        return ['ok' => false, 'error' => 'Schedule incomplete.'];
    }
    $company = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]);
    if (!$company || !company_sms_enabled($company)) {
        company_sms_schedule_mark($id, 'paused', 'sms_off');
        return ['ok' => false, 'skipped' => true, 'error' => 'SMS off'];
    }
    $credits = company_sms_credits($company);
    if ($credits < 1) {
        company_sms_schedule_mark($id, 'paused', 'no_credits');
        return ['ok' => false, 'skipped' => true, 'error' => 'no_credits', 'credits' => 0];
    }
    $doc = function_exists('load_document') ? load_document($docId) : null;
    if (!$doc || (int) ($doc['company_id'] ?? 0) !== $cid) {
        company_sms_schedule_mark($id, 'done', 'missing_doc');
        return ['ok' => false, 'skipped' => true, 'error' => 'missing_doc'];
    }
    if (!function_exists('document_is_open_debtor') || !document_is_open_debtor($doc)
        || (function_exists('document_due_amount') ? document_due_amount($doc) : 0) <= 0.009) {
        company_sms_schedule_mark($id, 'done', 'paid');
        return ['ok' => true, 'skipped' => true, 'error' => 'paid'];
    }
    $party = function_exists('party_get')
        ? party_get($partyId)
        : db_one('SELECT * FROM parties WHERE id = ? AND company_id = ?', 'ii', [$partyId, $cid]);
    $phone = company_sms_party_phone($party ?: null);
    if ($phone === '') {
        // Skip today; try again tomorrow morning.
        $now = company_sms_schedule_desk_now($company);
        $next = $now->modify('+1 day')->setTime(COMPANY_SMS_SCHEDULE_QUIET_START, 0, 0);
        try {
            db_exec(
                'UPDATE company_sms_schedules SET next_run_at=?, pause_reason=?, updated_at=? WHERE id=?',
                'sssi',
                [
                    $next->format('Y-m-d H:i:s'),
                    'no_phone',
                    $now->format('Y-m-d H:i:s'),
                    $id,
                ]
            );
        } catch (Throwable $e) {
        }
        return ['ok' => false, 'skipped' => true, 'error' => 'no_phone'];
    }

    $now = company_sms_schedule_desk_now($company);
    $exactFirst = company_sms_schedule_is_exact_first($schedule);
    if (!$exactFirst && !company_sms_schedule_in_quiet_window($now)) {
        return ['ok' => false, 'skipped' => true, 'error' => 'quiet_hours'];
    }
    $claimKey = $exactFirst
        ? ('at_' . preg_replace('/\D+/', '', (string) ($schedule['next_run_at'] ?? $now->format('YmdHi'))))
        : $now->format('Y-m-d');
    if (!company_sms_schedule_claim($id, $claimKey)) {
        return ['ok' => false, 'skipped' => true, 'error' => 'already_claimed'];
    }

    $dueDate = trim((string) ($doc['due_date'] ?? ''));
    $kind = ($dueDate !== '' && $dueDate < $now->format('Y-m-d')) ? 'overdue' : 'payment';
    $amountVars = function_exists('company_sms_resolve_amount')
        ? company_sms_resolve_amount($doc, $kind, $cid, $partyId)
        : ['amount' => '', 'ref' => ''];
    $storedBody = trim((string) ($schedule['message_body'] ?? ''));
    $sent = company_sms_send_manual(
        $company,
        $party ?: [],
        $kind,
        (string) ($amountVars['amount'] ?? ''),
        $docId,
        0,
        (string) ($amountVars['ref'] ?? ''),
        'auto_reminder',
        $storedBody
    );
    // One-shot typed body is for the next fire only - later repeats use the template.
    if ($storedBody !== '' && !empty($sent['ok'])) {
        try {
            if (function_exists('db_has_column') && db_has_column(db(), 'company_sms_schedules', 'message_body')) {
                db_exec(
                    'UPDATE company_sms_schedules SET message_body=\'\' WHERE id=?',
                    'i',
                    [$id]
                );
            }
        } catch (Throwable $e) {
        }
    }
    if (empty($sent['ok'])) {
        // Failed send: still advance/pause carefully.
        if (($sent['error'] ?? '') !== '' && stripos((string) $sent['error'], 'credit') !== false) {
            company_sms_schedule_mark($id, 'paused', 'no_credits');
            return ['ok' => false, 'error' => 'no_credits', 'credits' => 0];
        }
        // Retry tomorrow on API failure (claim already used for today).
        $next = $now->modify('+1 day')->setTime(COMPANY_SMS_SCHEDULE_QUIET_START, 0, 0);
        try {
            db_exec(
                'UPDATE company_sms_schedules SET next_run_at=?, updated_at=? WHERE id=?',
                'ssi',
                [$next->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'), $id]
            );
        } catch (Throwable $e) {
        }
        return ['ok' => false, 'error' => (string) ($sent['error'] ?? 'send_failed')];
    }

    $cadence = company_sms_schedule_normalize_cadence((string) ($schedule['cadence'] ?? 'every_7'));
    $remaining = max(0, (int) ($schedule['remaining'] ?? 1) - 1);
    $stamp = $now->format('Y-m-d H:i:s');
    if ($cadence === 'once' || $cadence === 'on_due' || $remaining < 1) {
        try {
            db_exec(
                "UPDATE company_sms_schedules
                 SET remaining=0, status='done', last_sent_at=?, pause_reason='', updated_at=?
                 WHERE id=?",
                'ssi',
                [$stamp, $stamp, $id]
            );
        } catch (Throwable $e) {
        }
    } else {
        $next = company_sms_schedule_next_slot($now, $cadence, $dueDate);
        try {
            db_exec(
                "UPDATE company_sms_schedules
                 SET remaining=?, next_run_at=?, last_sent_at=?, pause_reason='', updated_at=?
                 WHERE id=?",
                'isssi',
                [$remaining, $next->format('Y-m-d H:i:s'), $stamp, $stamp, $id]
            );
        } catch (Throwable $e) {
        }
    }
    return ['ok' => true, 'credits' => (int) ($sent['credits'] ?? 0)];
}

/**
 * @return array{checked:int,sent:int,skipped:int,paused:int,done:int}
 */
function company_sms_schedule_run(int $limit = COMPANY_SMS_SCHEDULE_BATCH): array
{
    $stats = ['checked' => 0, 'sent' => 0, 'skipped' => 0, 'paused' => 0, 'done' => 0];
    company_sms_schedule_ensure_table();
    if (!function_exists('sms_egosms_ready') || !sms_egosms_ready()) {
        return $stats;
    }
    $limit = max(1, min(200, $limit));
    try {
        $nowUtc = date('Y-m-d H:i:s');
        $rows = db_all(
            "SELECT * FROM company_sms_schedules
             WHERE status = 'active' AND next_run_at <= ?
             ORDER BY next_run_at ASC
             LIMIT " . (int) $limit,
            's',
            [$nowUtc]
        );
    } catch (Throwable $e) {
        return $stats;
    }
    $pausedCompanies = [];
    foreach ($rows as $schedule) {
        $stats['checked']++;
        $cid = (int) ($schedule['company_id'] ?? 0);
        if (isset($pausedCompanies[$cid])) {
            $stats['skipped']++;
            continue;
        }
        $res = company_sms_schedule_send_one($schedule);
        if (!empty($res['ok']) && empty($res['skipped'])) {
            $stats['sent']++;
            continue;
        }
        if (($res['error'] ?? '') === 'paid' || ($res['error'] ?? '') === 'missing_doc') {
            $stats['done']++;
            continue;
        }
        if (($res['error'] ?? '') === 'no_credits') {
            $pausedCompanies[$cid] = true;
            $stats['paused']++;
            // Pause other active schedules for this company briefly (same reason).
            try {
                db_exec(
                    "UPDATE company_sms_schedules SET status='paused', pause_reason='no_credits', updated_at=?
                     WHERE company_id=? AND status='active'",
                    'si',
                    [date('Y-m-d H:i:s'), $cid]
                );
            } catch (Throwable $e) {
            }
            continue;
        }
        $stats['skipped']++;
    }
    return $stats;
}

/** Throttled lazy runner (session + 10 minutes). */
function company_sms_schedule_lazy_run(?int $companyId = null): void
{
    $cid = $companyId ?? (function_exists('current_company_id') ? current_company_id() : 0);
    if ($cid < 1) {
        return;
    }
    $key = 'sms_sched_lazy_' . $cid;
    $now = time();
    $last = (int) ($_SESSION[$key] ?? 0);
    if ($last > 0 && ($now - $last) < 600) {
        return;
    }
    $_SESSION[$key] = $now;
    try {
        // Only this desk's due rows (cheap).
        company_sms_schedule_ensure_table();
        $rows = db_all(
            "SELECT * FROM company_sms_schedules
             WHERE company_id = ? AND status = 'active' AND next_run_at <= ?
             ORDER BY next_run_at ASC LIMIT 20",
            'is',
            [$cid, date('Y-m-d H:i:s')]
        );
        foreach ($rows as $schedule) {
            company_sms_schedule_send_one($schedule);
        }
        // Resume paused-for-credits if credits restored.
        $co = db_one('SELECT sms_credits, sms_enabled FROM companies WHERE id=?', 'i', [$cid]);
        if ($co && (int) ($co['sms_enabled'] ?? 0) === 1 && (int) ($co['sms_credits'] ?? 0) > 0) {
            db_exec(
                "UPDATE company_sms_schedules SET status='active', pause_reason='', updated_at=?
                 WHERE company_id=? AND status='paused' AND pause_reason='no_credits'",
                'si',
                [date('Y-m-d H:i:s'), $cid]
            );
        }
    } catch (Throwable $e) {
    }
}

function company_sms_schedule_paused_notice(int $companyId): string
{
    if ($companyId < 1) {
        return '';
    }
    try {
        $n = db_one(
            "SELECT COUNT(*) AS c FROM company_sms_schedules
             WHERE company_id=? AND status='paused' AND pause_reason='no_credits'",
            'i',
            [$companyId]
        );
        if ($n && (int) ($n['c'] ?? 0) > 0) {
            return 'Auto reminders paused - load SMS credits to resume.';
        }
    } catch (Throwable $e) {
    }
    return '';
}

/**
 * Update a waiting schedule's message and send-at (server-validated).
 *
 * @return array{ok:bool,error?:string,schedule?:array}
 */
function company_sms_schedule_update_waiting(
    array $company,
    int $documentId,
    string $messageBody,
    DateTimeImmutable $sendAt
): array {
    $cid = (int) ($company['id'] ?? 0);
    if ($cid < 1 || $documentId < 1) {
        return ['ok' => false, 'error' => 'Schedule is missing.'];
    }
    company_sms_schedule_ensure_message_body_column();
    $row = company_sms_schedule_for_document($cid, $documentId);
    if (!$row || !in_array((string) ($row['status'] ?? ''), ['active', 'paused'], true)) {
        return ['ok' => false, 'error' => 'That scheduled SMS is not waiting anymore.'];
    }
    $brand = function_exists('company_sms_brand_name')
        ? company_sms_brand_name($company)
        : trim((string) ($company['name'] ?? 'Desk'));
    $prepared = function_exists('company_sms_prepare_party_message')
        ? company_sms_prepare_party_message($messageBody, $brand)
        : ['ok' => true, 'body' => trim($messageBody)];
    if (empty($prepared['ok'])) {
        return ['ok' => false, 'error' => (string) ($prepared['error'] ?? 'Message is not valid.')];
    }
    $body = (string) ($prepared['body'] ?? '');
    $now = company_sms_schedule_desk_now($company);
    if ($sendAt->getTimezone()->getName() !== $now->getTimezone()->getName()) {
        $sendAt = $sendAt->setTimezone($now->getTimezone());
    }
    if ($sendAt <= $now) {
        return ['ok' => false, 'error' => 'Send time must be in the future.'];
    }
    $stamp = $now->format('Y-m-d H:i:s');
    $nextStr = $sendAt->format('Y-m-d H:i:s');
    $id = (int) ($row['id'] ?? 0);
    try {
        $hasMessage = function_exists('db_has_column')
            ? db_has_column(db(), 'company_sms_schedules', 'message_body', true)
            : true;
        if ($hasMessage) {
            db_exec(
                "UPDATE company_sms_schedules
                 SET next_run_at=?, message_body=?, status='active', pause_reason='', last_claim_key='', updated_at=?
                 WHERE id=? AND company_id=?",
                'sssii',
                [$nextStr, $body, $stamp, $id, $cid]
            );
        } else {
            db_exec(
                "UPDATE company_sms_schedules
                 SET next_run_at=?, status='active', pause_reason='', last_claim_key='', updated_at=?
                 WHERE id=? AND company_id=?",
                'ssii',
                [$nextStr, $stamp, $id, $cid]
            );
        }
        $fresh = company_sms_schedule_by_id($id);
        if (!$fresh) {
            return ['ok' => false, 'error' => 'Could not update the scheduled SMS.'];
        }
        return ['ok' => true, 'schedule' => $fresh];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => company_sms_schedule_plain_error($e)];
    }
}

/**
 * Waiting schedules for this Send SMS context (open invoice preferred, else party).
 *
 * @return list<array>
 */
function company_sms_schedules_waiting(int $companyId, int $partyId, int $documentId = 0, int $limit = 20): array
{
    if ($companyId < 1) {
        return [];
    }
    company_sms_schedule_ensure_table();
    $limit = max(1, min(50, $limit));
    try {
        if ($documentId > 0) {
            return db_all(
                "SELECT * FROM company_sms_schedules
                 WHERE company_id = ? AND document_id = ? AND status IN ('active','paused')
                 ORDER BY next_run_at ASC, id ASC LIMIT {$limit}",
                'ii',
                [$companyId, $documentId]
            );
        }
        if ($partyId > 0) {
            return db_all(
                "SELECT * FROM company_sms_schedules
                 WHERE company_id = ? AND party_id = ? AND status IN ('active','paused')
                 ORDER BY next_run_at ASC, id ASC LIMIT {$limit}",
                'ii',
                [$companyId, $partyId]
            );
        }
    } catch (Throwable $e) {
    }
    return [];
}

/**
 * Recent sent/failed SMS for this client or invoice (Send SMS history).
 *
 * @return list<array>
 */
function company_sms_send_history(int $companyId, int $partyId, int $documentId = 0, int $limit = 30): array
{
    if ($companyId < 1) {
        return [];
    }
    $limit = max(1, min(80, $limit));
    try {
        if ($documentId > 0) {
            return db_all(
                "SELECT * FROM company_sms_log
                 WHERE company_id = ? AND document_id = ?
                 ORDER BY id DESC LIMIT {$limit}",
                'ii',
                [$companyId, $documentId]
            );
        }
        if ($partyId > 0) {
            return db_all(
                "SELECT * FROM company_sms_log
                 WHERE company_id = ? AND party_id = ?
                 ORDER BY id DESC LIMIT {$limit}",
                'ii',
                [$companyId, $partyId]
            );
        }
    } catch (Throwable $e) {
    }
    return [];
}
