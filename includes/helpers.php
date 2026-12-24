<?php
declare(strict_types=1);

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function normalize_currency(string $code, ?string $fallback = null): string
{
    $code = strtoupper(preg_replace('/[^A-Za-z]/', '', $code) ?? '');
    if (strlen($code) === 3) {
        return $code;
    }
    $fallback = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $fallback) ?? '');
    return strlen($fallback) === 3 ? $fallback : 'USD';
}

function posted_currency(string $key, ?string $fallback = null): string
{
    return normalize_currency(post($key), $fallback);
}

function currency_decimals(string $currency): int
{
    $currency = normalize_currency($currency, 'USD');
    $zero = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    return in_array($currency, $zero, true) ? 0 : 2;
}

function money_display_decimals(float $amount, string $currency): int
{
    $max = currency_decimals($currency);
    $rounded = round($amount, 6);
    if (abs($rounded - round($rounded)) < 0.0000001) {
        return 0;
    }
    return max(2, $max);
}

function platform_setting(string $key, string $default = ''): string
{
    static $cache = [];
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $row = db_one('SELECT setting_value FROM platform_settings WHERE setting_key = ?', 's', [$key]);
        $cache[$key] = $row ? (string) $row['setting_value'] : $default;
    } catch (Throwable $e) {
        $cache[$key] = $default;
    }
    return $cache[$key];
}

function platform_setting_int(string $key, int $default): int
{
    $raw = trim(platform_setting($key, (string) $default));
    if ($raw === '' || !is_numeric($raw)) {
        return $default;
    }
    return (int) $raw;
}

function save_platform_setting(string $key, string $value): void
{
    db_exec(
        'INSERT INTO platform_settings (setting_key, setting_value, updated_at) VALUES (?,?,NOW())
         ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()',
        'ss',
        [$key, $value]
    );
}

function default_desk_password(): string
{
    $pass = trim(platform_setting('default_desk_password', 'folio2026'));
    return strlen($pass) >= 8 ? $pass : 'folio2026';
}

function platform_signups_open(): bool
{
    return platform_setting('signups_open', '1') !== '0';
}

function money($amount, ?string $currency = null): string
{
    $currency = normalize_currency((string) ($currency ?: default_currency()), default_currency());
    $n = (float) $amount;
    $dec = money_display_decimals($n, $currency);
    return $currency . ' ' . number_format($n, $dec, '.', ',');
}

/** Amount for money inputs - thousands commas, no currency code. */
function money_input_value($amount, ?string $currency = null): string
{
    $currency = normalize_currency((string) ($currency ?: default_currency()), default_currency());
    $n = (float) $amount;
    if (abs($n) < 0.0000001) {
        return '';
    }
    $dec = money_display_decimals($n, $currency);
    return number_format($n, $dec, '.', ',');
}

function money_behind($amount, ?string $currency = null): string
{
    $currency = normalize_currency((string) ($currency ?: default_currency()), default_currency());
    $n = (float) $amount;
    $dec = money_display_decimals($n, $currency);
    return number_format($n, $dec, '.', ',') . ' ' . $currency;
}

function fx_ugx_per_usd(): float
{
    $n = (float) (branding()['fx_ugx_per_usd'] ?? 1);
    return $n > 0 ? $n : 1.0;
}

function fx_home_per_usd(?array $brand = null): float
{
    if ($brand) {
        $n = (float) ($brand['fx_ugx_per_usd'] ?? 0);
        return $n > 0 ? $n : 1.0;
    }
    return fx_ugx_per_usd();
}

function fx_rate_label(?float $rate = null, ?string $home = null): string
{
    $rate = $rate ?? fx_home_per_usd();
    $home = normalize_currency((string) ($home ?: default_currency()), 'USD');
    $dec = $rate == floor($rate) ? 0 : 2;
    return number_format($rate, $dec, '.', ',') . ' ' . $home . ' / USD';
}

function parse_fx_rate(string $raw): float
{
    $n = money_parse($raw);
    return $n > 0 ? $n : fx_home_per_usd();
}

function other_currency(string $currency, ?string $home = null): string
{
    $home = normalize_currency((string) ($home ?: default_currency()), 'USD');
    $currency = normalize_currency($currency, $home);
    return $currency === 'USD' ? $home : 'USD';
}

function round_money(float $amount, string $currency): float
{
    $dec = currency_decimals($currency);
    return round($amount, $dec);
}

function convert_money(float $amount, string $from, string $to, ?float $rate = null, ?string $home = null): float
{
    $home = normalize_currency((string) ($home ?: default_currency()), 'USD');
    $from = normalize_currency($from, $home);
    $to = normalize_currency($to, $home);
    if ($from === $to) {
        return round_money($amount, $to);
    }
    $rate = $rate ?? fx_home_per_usd();
    if ($rate <= 0) {
        $rate = 1.0;
    }
    $usd = $from === 'USD' ? $amount : $amount / $rate;
    if ($to === 'USD') {
        return round_money($usd, 'USD');
    }
    return round_money($usd * $rate, $to);
}

function money_pair($amount, string $currency, ?float $rate = null, ?string $home = null): string
{
    $home = normalize_currency((string) ($home ?: default_currency()), 'USD');
    $currency = normalize_currency($currency, $home);
    $alt = other_currency($currency, $home);
    return money($amount, $currency) . ' · ' . money(convert_money((float) $amount, $currency, $alt, $rate, $home), $alt);
}

function apply_company_doc_template(string $key, ?string $kind = null): void
{
    if (!array_key_exists($key, doc_templates())) {
        $key = 'folio';
    }
    $cid = current_company_id();
    $kind = strtolower(trim((string) $kind));
    $kindCol = match ($kind) {
        'quotation' => 'doc_template_quotation',
        'invoice' => 'doc_template_invoice',
        'receipt' => 'doc_template_receipt',
        default => '',
    };
    if ($kindCol !== '' && function_exists('db_has_column') && db_has_column(db(), 'branding', $kindCol)) {
        db_exec('UPDATE branding SET `' . $kindCol . '` = ? WHERE company_id = ?', 'si', [$key, $cid]);
    } else {
        db_exec('UPDATE branding SET doc_template = ? WHERE company_id = ?', 'si', [$key, $cid]);
    }
    branding(true);
    if (function_exists('document_pdf_cache_clear_company')) {
        document_pdf_cache_clear_company($cid);
    }
}

function apply_fx_rate(string $raw): float
{
    $rate = parse_fx_rate($raw);
    db_exec('UPDATE branding SET fx_ugx_per_usd = ? WHERE company_id = ?', 'di', [$rate, current_company_id()]);
    branding(true);
    return $rate;
}

function ugx($amount, ?string $currency = null): string
{
    return money($amount, $currency);
}

function default_currency(): string
{
    return normalize_currency((string) (branding()['currency'] ?? ''), 'UGX');
}

function sanitize_tax_name(?string $raw): string
{
    $name = trim((string) $raw);
    $name = preg_replace('/\s+/', ' ', $name) ?? $name;
    $name = preg_replace('/[^\p{L}\p{N} \/&.+-]/u', '', $name) ?? $name;
    $name = substr($name, 0, 40);
    return $name !== '' ? $name : 'VAT';
}

/** Accept a percent from Settings (18, not 0.18). Values above 100 are capped. */
function parse_tax_rate_percent(?string $raw, float $fallbackPercent = 18.0): float
{
    $trimmed = str_replace([',', ' ', '%'], '', trim((string) $raw));
    if ($trimmed === '' || !is_numeric($trimmed)) {
        $n = $fallbackPercent;
    } else {
        $n = (float) $trimmed;
    }
    $n = max(0.0, min(100.0, $n));
    return round($n / 100, 4);
}

function company_tax_name(?array $brand = null): string
{
    $brand = $brand ?? branding();
    return sanitize_tax_name($brand['tax_name'] ?? 'VAT');
}

/** Fraction 0-1 stored on branding. Default 18%. */
function company_tax_rate(?array $brand = null): float
{
    $brand = $brand ?? branding();
    $rate = (float) ($brand['tax_rate'] ?? 0.18);
    if ($rate < 0) {
        $rate = 0.0;
    }
    if ($rate > 1) {
        $rate = min(1.0, $rate / 100);
    }
    return round($rate, 4);
}

function company_tax_percent(?array $brand = null): float
{
    return round(company_tax_rate($brand) * 100, 4);
}

/** Whether new products and blank document lines start with tax on. Per-item boxes stay free. */
function company_tax_default(?array $brand = null): int
{
    $brand = $brand ?? branding();
    return !empty($brand['tax_default']) ? 1 : 0;
}

function format_tax_percent(float $rate): string
{
    $pct = $rate > 1 ? $rate : $rate * 100;
    $s = rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.');
    return ($s === '' ? '0' : $s) . '%';
}

function tax_rate_label(float $rate, ?array $brand = null): string
{
    return company_tax_name($brand) . ' ' . format_tax_percent($rate);
}

function doc_currency(?array $doc = null): string
{
    if ($doc && !empty($doc['currency'])) {
        return normalize_currency((string) $doc['currency'], default_currency());
    }
    return default_currency();
}

function money_parse(string $raw): float
{
    $raw = str_replace([',', ' '], '', trim($raw));
    if ($raw === '' || !is_numeric($raw)) {
        return 0.0;
    }
    return round((float) $raw, 2);
}

function format_qty($qty): string
{
    $n = (float) $qty;
    if (abs($n - round($n)) < 0.0001) {
        return (string) (int) round($n);
    }
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

/** Default quantity unit for new document lines (pcs, meters, batches, …). */
function default_line_unit(): string
{
    return 'pcs';
}

/**
 * Normalize a per-line quantity unit label.
 * Empty / legacy "lot" become pcs. Amount math still uses numeric qty only.
 */
function normalize_line_unit(?string $unit): string
{
    $u = trim((string) $unit);
    if ($u === '' || strcasecmp($u, 'lot') === 0) {
        return default_line_unit();
    }
    return mb_substr($u, 0, 30);
}

/** "3 pcs", "12.5 meters" - unit is display-only; amount stays qty × rate. */
function format_qty_with_unit($qty, ?string $unit = null): string
{
    $q = format_qty($qty);
    if ($q === '') {
        return '';
    }
    return trim($q . ' ' . normalize_line_unit($unit));
}

/** Common unit suggestions for the document line qty field. */
function document_line_unit_suggestions(): array
{
    return ['pcs', 'pc', 'meters', 'm', 'kg', 'g', 'liters', 'L', 'batches', 'batch', 'boxes', 'packs', 'sets', 'hours', 'days', 'rolls', 'bags'];
}

function currencies(): array
{
    return [
        'USD' => 'US dollar',
        'EUR' => 'Euro',
        'GBP' => 'Pound sterling',
        'KES' => 'Kenyan shilling',
        'UGX' => 'Ugandan shilling',
        'TZS' => 'Tanzanian shilling',
        'RWF' => 'Rwandan franc',
        'NGN' => 'Nigerian naira',
        'GHS' => 'Ghanaian cedi',
        'ZAR' => 'South African rand',
        'AED' => 'UAE dirham',
        'SAR' => 'Saudi riyal',
        'INR' => 'Indian rupee',
        'CAD' => 'Canadian dollar',
        'AUD' => 'Australian dollar',
        'CHF' => 'Swiss franc',
        'JPY' => 'Japanese yen',
        'CNY' => 'Chinese yuan',
        'SGD' => 'Singapore dollar',
        'HKD' => 'Hong Kong dollar',
        'NZD' => 'New Zealand dollar',
        'SEK' => 'Swedish krona',
        'NOK' => 'Norwegian krone',
        'DKK' => 'Danish krone',
        'PLN' => 'Polish zloty',
        'BRL' => 'Brazilian real',
        'MXN' => 'Mexican peso',
        'EGP' => 'Egyptian pound',
        'MAD' => 'Moroccan dirham',
        'ZMW' => 'Zambian kwacha',
        'MWK' => 'Malawian kwacha',
        'BWP' => 'Botswana pula',
        'NAD' => 'Namibian dollar',
        'MUR' => 'Mauritian rupee',
        'ETB' => 'Ethiopian birr',
        'XOF' => 'West African CFA franc',
        'XAF' => 'Central African CFA franc',
    ];
}

function currency_field(string $id, string $name, string $value, array $attrs = []): void
{
    $value = normalize_currency($value, 'USD');
    $known = currencies();
    $isKnown = isset($known[$value]);
    $extra = '';
    foreach ($attrs as $k => $v) {
        if ($v === true) {
            $extra .= ' ' . $k;
        } elseif ($v !== false && $v !== null && $v !== '') {
            $extra .= ' ' . $k . '="' . h((string) $v) . '"';
        }
    }
    echo '<div class="currency-pick" data-currency-pick>';
    echo '<select class="currency-pick-list" id="' . h($id) . '-pick" data-currency-select aria-label="Choose a currency">';
    foreach ($known as $code => $label) {
        $sel = $isKnown && $value === $code ? ' selected' : '';
        echo '<option value="' . h($code) . '"' . $sel . '>' . h($code . ' · ' . $label) . '</option>';
    }
        echo '<option value="other"' . ($isKnown ? '' : ' selected') . '>Other - type a primary currency</option>';
    echo '</select>';
    echo '<label class="currency-custom-label" for="' . h($id) . '">Primary currency</label>';
    echo '<input class="currency-code" id="' . h($id) . '" name="' . h($name) . '" maxlength="3" spellcheck="false" autocomplete="off" value="' . h($value) . '" placeholder="KES" data-currency-custom' . $extra . '>';
    echo '</div>';
}

function currency_unit_name(string $currency): string
{
    $currency = normalize_currency($currency, 'USD');
    $names = [
        'USD' => 'dollars',
        'EUR' => 'euros',
        'GBP' => 'pounds',
        'KES' => 'Kenya shillings',
        'UGX' => 'Uganda shillings',
        'TZS' => 'Tanzania shillings',
        'RWF' => 'Rwanda francs',
        'NGN' => 'naira',
        'GHS' => 'cedis',
        'ZAR' => 'rand',
        'AED' => 'dirhams',
        'INR' => 'rupees',
        'JPY' => 'yen',
        'CHF' => 'francs',
        'CAD' => 'Canadian dollars',
        'AUD' => 'Australian dollars',
        'CNY' => 'yuan',
        'XOF' => 'CFA francs',
        'XAF' => 'CFA francs',
    ];
    return $names[$currency] ?? strtolower($currency);
}

function doc_templates(): array
{
    return [
        'folio' => [
            'name' => 'Folio bar',
            'blurb' => 'Primary colour on the original letterhead sheet.',
        ],
        'ledger' => [
            'name' => 'Colour ledger',
            'blurb' => 'Receipt-book layout with primary and accent blocks on white paper.',
        ],
        'crimson' => [
            'name' => 'Corner bill',
            'blurb' => 'Primary and accent triangles on the sheet corners.',
        ],
        'amber' => [
            'name' => 'Accent bill',
            'blurb' => 'Accent and primary triangles on the sheet corners, with a bold title pill.',
        ],
        'twin' => [
            'name' => 'Twin copy',
            'blurb' => 'Office copy and client copy, accent banner, deep type.',
        ],
        'stripe' => [
            'name' => 'Accent stripe',
            'blurb' => 'Primary title bar, accent rail, From and To, and a boxed total.',
        ],
        'estate' => [
            'name' => 'Estate panel',
            'blurb' => 'Primary header band, accent gold rule, black type on white paper.',
        ],
        'night' => [
            'name' => 'Harbour block',
            'blurb' => 'Primary harbour bar, accent waterline, black totals on white paper.',
        ],
        'atelier' => [
            'name' => 'Atelier',
            'blurb' => 'Quiet studio letter. Thin rules, small caps - made to email.',
        ],
        'seal' => [
            'name' => 'Company seal',
            'blurb' => 'Centered mark and double hairline. Formal, for quotations and retainers.',
        ],
        'mark' => [
            'name' => 'Logo watermark',
            'blurb' => 'White sheet with the company logo faint in the centre of every page.',
        ],
        'bond' => [
            'name' => 'Bond watermark',
            'blurb' => 'White bond sheet with a large tilted logo mark behind the lines.',
        ],
        'frame' => [
            'name' => 'Page frame',
            'blurb' => 'Double line around the A4 page, like a certificate border.',
        ],
        'inset' => [
            'name' => 'Inset border',
            'blurb' => 'A thick brand margin and an inner rule around the whole sheet.',
        ],
        'thermal' => [
            'name' => 'Thermal roll',
            'blurb' => 'Narrow receipt for a thermal printer (58mm pocket Bluetooth or 80mm counter). Prints as a roll, not A4.',
        ],
        'thermal_minimal' => [
            'name' => 'Thermal minimal',
            'blurb' => 'Plain till slip: company, location, tels, receipt no, date/time, M/S, items, totals. No logo. 58mm or 80mm roll.',
        ],
        'booklet' => [
            'name' => 'Counter booklet',
            'blurb' => 'Receipt-book slip on one sheet. Dotted fill-in lines, no item table. Prints your To fields.',
        ],
        'chit' => [
            'name' => 'Pad chit',
            'blurb' => 'Single-sheet pad receipt with a boxed amount. Dotted lines, no item table. Prints your To fields.',
        ],
        'trade' => [
            'name' => 'Trade Document',
            'blurb' => 'A5 dealers sheet: logo and name, Deals in line, contact details, coloured title pill, qty table, amount in words and Prepared by.',
        ],
    ];
}

/**
 * Company overall design (Settings → Document designs).
 * Kind-specific branding columns fall back to this when empty.
 */
function doc_template_overall(?array $brand = null): string
{
    $brand = $brand ?? (function_exists('branding') ? branding() : []);
    $key = strtolower(trim((string) ($brand['doc_template'] ?? 'folio')));
    return array_key_exists($key, doc_templates()) ? $key : 'folio';
}

/** Default design for a document kind: kind override, else overall. */
function doc_template_default_for_kind(string $kind, ?array $brand = null): string
{
    $brand = $brand ?? (function_exists('branding') ? branding() : []);
    $kind = strtolower(trim($kind));
    $col = match ($kind) {
        'quotation' => 'doc_template_quotation',
        'invoice' => 'doc_template_invoice',
        'receipt' => 'doc_template_receipt',
        default => '',
    };
    if ($col !== '') {
        $specific = strtolower(trim((string) ($brand[$col] ?? '')));
        if ($specific !== '' && array_key_exists($specific, doc_templates())) {
            return $specific;
        }
    }
    return doc_template_overall($brand);
}

/** True for any thermal roll layout (logo or minimal). */
function doc_template_is_thermal(?array $doc = null): bool
{
    $key = function_exists('doc_template_key')
        ? doc_template_key($doc)
        : strtolower(trim((string) ($doc['doc_template'] ?? '')));
    return $key === 'thermal' || $key === 'thermal_minimal';
}

function doc_template_key(?array $doc = null): string
{
    $key = '';
    if (is_array($doc) && array_key_exists('doc_template', $doc) && $doc['doc_template'] !== null && $doc['doc_template'] !== '') {
        $key = strtolower((string) $doc['doc_template']);
    } else {
        $kind = is_array($doc) ? (string) ($doc['kind'] ?? '') : '';
        $key = doc_template_default_for_kind($kind);
    }
    return array_key_exists($key, doc_templates()) ? $key : 'folio';
}

function number_to_words(int $n): string
{
    if ($n === 0) {
        return 'zero';
    }
    $ones = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
    $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
    $chunk = static function (int $x) use ($ones, $tens): string {
        $parts = [];
        if ($x >= 100) {
            $parts[] = $ones[(int) floor($x / 100)] . ' hundred';
            $x %= 100;
        }
        if ($x >= 20) {
            $parts[] = $tens[(int) floor($x / 10)] . ($x % 10 ? '-' . $ones[$x % 10] : '');
        } elseif ($x > 0) {
            $parts[] = $ones[$x];
        }
        return implode(' ', $parts);
    };
    $scales = [[1000000000, 'billion'], [1000000, 'million'], [1000, 'thousand']];
    $parts = [];
    $rest = abs($n);
    foreach ($scales as [$size, $name]) {
        if ($rest >= $size) {
            $parts[] = $chunk((int) floor($rest / $size)) . ' ' . $name;
            $rest %= $size;
        }
    }
    if ($rest > 0) {
        $parts[] = $chunk($rest);
    }
    return implode(' ', $parts);
}

function amount_in_words($amount, ?string $currency = null): string
{
    $currency = normalize_currency((string) ($currency ?: default_currency()), default_currency());
    $n = round(abs((float) $amount), 2);
    $whole = (int) floor($n);
    $frac = (int) round(($n - $whole) * 100);
    $unit = currency_unit_name($currency);
    $out = ucfirst(number_to_words($whole)) . ' ' . $unit;
    if ($frac > 0) {
        $out .= ' and ' . number_to_words($frac) . ' cents';
    }
    return $out . ' only';
}

function flash(?string $message = null, string $type = 'ok'): ?array
{
    if ($message !== null) {
        $_SESSION['flash'] = ['text' => $message, 'type' => $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/**
 * Allowlisted list/filter/pagination query keys shared across desk, sales, and admin.
 * Ephemeral keys (edit, add, import, detail ids) are intentionally excluded.
 *
 * @return list<string>
 */
function list_nav_keys(): array
{
    return [
        'p', 'sp', 'ep', 'cp', 'dp', 'ip',
        'q', 'tab', 'bucket', 'view', 'kind', 'branch',
        'range', 'from', 'to', 'status', 'filter', 'sort',
        'company', 'category',
        // Do not include Settings ?section= - it is a screen id, not a list filter.
        // Merging it onto settings.php would trap "Back to landing" on the same section.
    ];
}

/**
 * Collect safe list navigation params from a request bag (GET or POST).
 *
 * @param array<string, mixed> $source
 * @return array<string, string>
 */
function list_nav_collect(array $source): array
{
    $out = [];
    foreach (list_nav_keys() as $key) {
        if (!array_key_exists($key, $source)) {
            continue;
        }
        $value = $source[$key];
        if (!is_scalar($value)) {
            continue;
        }
        $text = trim((string) $value);
        if ($text === '' || strlen($text) > 200) {
            continue;
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $text)) {
            continue;
        }
        $out[$key] = $text;
    }
    return $out;
}

/**
 * Hidden fields so POST→redirect flows keep the current list page and filters.
 *
 * @param array<string, scalar|null> $extra
 */
function list_nav_fields(array $extra = []): void
{
    $state = array_merge(list_nav_collect($_GET), list_nav_collect($_POST));
    foreach ($extra as $key => $value) {
        if ($value === null || $value === '') {
            unset($state[$key]);
            continue;
        }
        if (!is_scalar($value)) {
            continue;
        }
        $state[(string) $key] = (string) $value;
    }
    foreach ($state as $key => $value) {
        echo '<input type="hidden" name="' . h((string) $key) . '" value="' . h((string) $value) . '" data-list-nav>' . "\n";
    }
}

/**
 * Sanitize a relative return path (no scheme, no ..).
 */
function list_nav_sanitize_return(string $raw): ?string
{
    $raw = trim(str_replace("\0", '', $raw));
    if ($raw === '' || str_contains($raw, '://') || str_starts_with($raw, '//') || str_contains($raw, '..')) {
        return null;
    }
    if ($raw[0] === '/') {
        $raw = ltrim($raw, '/');
    }
    $hash = '';
    if (str_contains($raw, '#')) {
        [$raw, $frag] = explode('#', $raw, 2);
        if ($frag !== '' && !preg_match('/^[A-Za-z0-9_.,:\/%-]+$/', $frag)) {
            return null;
        }
        $hash = $frag !== '' ? ('#' . $frag) : '';
    }
    $qPos = strpos($raw, '?');
    $script = $qPos === false ? $raw : substr($raw, 0, $qPos);
    $query = $qPos === false ? '' : substr($raw, $qPos + 1);
    $script = ltrim(str_replace('\\', '/', $script), '/');
    if ($script === '' || str_contains($script, '/') || !preg_match('/^[A-Za-z0-9_-]+\.php$/', $script)) {
        return null;
    }
    if ($query !== '' && !preg_match('/^[A-Za-z0-9_.=&%+~*,:\/-]*$/', $query)) {
        return null;
    }
    parse_str($query, $qs);
    if (!is_array($qs)) {
        $qs = [];
    }
    $safeQs = list_nav_collect($qs);
    $out = $script;
    if ($safeQs) {
        $out .= '?' . http_build_query($safeQs);
    }
    return $out . $hash;
}

/**
 * Merge list page/filter state into same-script (or explicit return_to) redirects.
 */
function list_nav_apply_to_redirect(string $path): string
{
    if ($path === '' || preg_match('#^https?://#i', $path)) {
        return $path;
    }

    $hash = '';
    $bare = $path;
    if (str_contains($bare, '#')) {
        [$bare, $frag] = explode('#', $bare, 2);
        $hash = '#' . $frag;
    }
    $qPos = strpos($bare, '?');
    $script = $qPos === false ? $bare : substr($bare, 0, $qPos);
    $query = $qPos === false ? '' : substr($bare, $qPos + 1);
    $script = ltrim(str_replace('\\', '/', $script), '/');
    parse_str($query, $qs);
    if (!is_array($qs)) {
        $qs = [];
    }
    $scriptBase = basename($script);

    $explicit = list_nav_sanitize_return(trim((string) ($_POST['_list_return'] ?? $_POST['return_to'] ?? '')));
    if ($explicit !== null) {
        $exHash = '';
        $exBare = $explicit;
        if (str_contains($exBare, '#')) {
            [$exBare, $exFrag] = explode('#', $exBare, 2);
            $exHash = '#' . $exFrag;
        }
        $exQPos = strpos($exBare, '?');
        $exScript = $exQPos === false ? $exBare : substr($exBare, 0, $exQPos);
        $exQuery = $exQPos === false ? '' : substr($exBare, $exQPos + 1);
        parse_str($exQuery, $exQs);
        if (!is_array($exQs)) {
            $exQs = [];
        }
        if (strcasecmp(basename($exScript), $scriptBase) === 0) {
            foreach ($exQs as $key => $value) {
                if (!array_key_exists($key, $qs) && is_scalar($value) && (string) $value !== '') {
                    $qs[$key] = (string) $value;
                }
            }
            if ($hash === '' && $exHash !== '') {
                $hash = $exHash;
            }
        }
    }

    $currentBase = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($scriptBase !== '' && $currentBase !== '' && strcasecmp($scriptBase, $currentBase) === 0) {
        $nav = array_merge(list_nav_collect($_GET), list_nav_collect($_POST));
        foreach ($nav as $key => $value) {
            if (!array_key_exists($key, $qs)) {
                $qs[$key] = $value;
            }
        }
    }

    // Settings landing must never inherit ?section= from the current screen.
    if (strcasecmp($scriptBase, 'settings.php') === 0 && !array_key_exists('section', $qs)) {
        unset($qs['section']);
    }

    $out = $script;
    if ($qs) {
        $out .= '?' . http_build_query($qs);
    }
    return $out . $hash;
}

function redirect(string $path): never
{
    $path = list_nav_apply_to_redirect($path);
    if (preg_match('#^https?://#i', $path)) {
        header('Location: ' . $path);
        exit;
    }
    header('Location: ' . url($path));
    exit;
}

function folio_redirect_then(string $path, callable $after): never
{
    $location = preg_match('#^https?://#i', $path) ? $path : url($path);
    session_write_close();
    ignore_user_abort(true);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Location: ' . $location, true, 303);
    header('Content-Length: 0');
    header('Connection: close');
    echo '';
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } elseif (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        flush();
    }
    try {
        $GLOBALS['folio_mail_after'] = true;
        $after();
    } catch (Throwable $e) {
        error_log('Vellisys after-redirect: ' . $e->getMessage());
    }
    exit;
}

function post(string $key, string $default = '', int $max = 4000): string
{
    $value = str_replace("\0", '', (string) ($_POST[$key] ?? $default));
    $value = trim($value);
    if ($max > 0 && mb_strlen($value) > $max) {
        $value = mb_substr($value, 0, $max);
    }
    return $value;
}

function looks_like_html(string $s): bool
{
    return (bool) preg_match('/<\/?[a-z][a-z0-9]*\b/i', $s);
}

function html_to_plain(string $html): string
{
    $html = str_replace(["\r\n", "\r"], "\n", $html);
    $html = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $html) ?? $html;
    $html = preg_replace('/<\/\s*(p|div|h[1-6]|li|tr)\s*>/i', "\n", $html) ?? $html;
    $html = preg_replace('/<\/\s*(ul|ol|table)\s*>/i', "\n\n", $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
    $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
    return trim($text);
}

function plain_to_rich_html(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = trim($text);
    if ($text === '') {
        return '';
    }
    $parts = preg_split("/\n{2,}/", $text) ?: [$text];
    $html = '';
    foreach ($parts as $part) {
        $html .= '<p>' . nl2br(h($part), false) . '</p>';
    }
    return $html;
}

/**
 * Escape a plain letter body, turn http(s) URLs into real links, then keep line breaks.
 * Used when a stored desk-ready or invite letter is shown on screen.
 */
function plain_text_links_html(string $text): string
{
    $escaped = h($text);
    $linked = preg_replace_callback(
        '#https?://[^\s<]+#i',
        static function (array $m): string {
            $raw = html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $trail = '';
            while ($raw !== '' && preg_match('/[.,;:!?)]$/u', $raw) === 1) {
                $trail = substr($raw, -1) . $trail;
                $raw = substr($raw, 0, -1);
            }
            if ($raw === '' || preg_match('#^https?://#i', $raw) !== 1) {
                return $m[0];
            }
            $safe = h($raw);
            return '<a href="' . $safe . '">' . $safe . '</a>' . h($trail);
        },
        $escaped
    );
    return nl2br($linked ?? $escaped, false);
}

function sanitize_rich_html(string $html): string
{
    $html = trim(str_replace("\0", '', $html));
    if ($html === '') {
        return '';
    }
    if (!looks_like_html($html)) {
        return plain_to_rich_html($html);
    }
    $html = preg_replace('#<(script|style|textarea|iframe|object|embed)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
    $html = strip_tags($html, '<p><br><strong><b><em><i><u><ul><ol><li><div><span>');
    $html = preg_replace_callback('/<([a-z0-9]+)([^>]*)>/i', static function (array $m): string {
        $tag = strtolower($m[1]);
        $attrs = $m[2];
        $align = '';
        if (preg_match('/text-align\s*:\s*(left|center|right|justify)/i', $attrs, $a)) {
            $align = strtolower($a[1]);
        } elseif (preg_match('/\balign\s*=\s*["\']?(left|center|right|justify)/i', $attrs, $a)) {
            $align = strtolower($a[1]);
        }
        if ($tag === 'br') {
            return '<br>';
        }
        if (in_array($tag, ['p', 'div'], true) && $align !== '') {
            return '<' . $tag . ' style="text-align:' . $align . '">';
        }
        return '<' . $tag . '>';
    }, $html) ?? $html;
    $plain = html_to_plain($html);
    if ($plain === '') {
        return '';
    }
    return $html;
}

function posted_rich(string $key): string
{
    return sanitize_rich_html(post($key, '', 80000));
}

function render_rich_editor(string $id, string $name, string $value, array $opts = []): void
{
    $rows = (int) ($opts['rows'] ?? 12);
    $required = !empty($opts['required']);
    $placeholder = (string) ($opts['placeholder'] ?? '');
    $html = sanitize_rich_html($value);
    $min = max(10, $rows) . 'em';
    ?>
    <div class="rich-editor" data-rich-editor <?= $required ? 'data-rich-required' : '' ?>>
      <div class="rich-toolbar" role="toolbar" aria-label="Text formatting">
        <button type="button" data-cmd="bold" title="Bold"><b>B</b></button>
        <button type="button" data-cmd="italic" title="Italic"><i>I</i></button>
        <button type="button" data-cmd="underline" title="Underline"><u>U</u></button>
        <span class="rich-sep" aria-hidden="true"></span>
        <button type="button" data-cmd="insertUnorderedList" title="Bulleted list">• List</button>
        <button type="button" data-cmd="insertOrderedList" title="Numbered list">1. List</button>
        <span class="rich-sep" aria-hidden="true"></span>
        <button type="button" data-cmd="justifyLeft" title="Align left">Left</button>
        <button type="button" data-cmd="justifyCenter" title="Align centre">Centre</button>
        <button type="button" data-cmd="justifyRight" title="Align right">Right</button>
      </div>
      <div
        class="rich-surface"
        contenteditable="true"
        role="textbox"
        aria-multiline="true"
        id="<?= h($id) ?>-editor"
        data-placeholder="<?= h($placeholder) ?>"
        style="min-height:<?= h($min) ?>"
      ><?= $html ?></div>
      <textarea id="<?= h($id) ?>" name="<?= h($name) ?>" hidden><?= h($html) ?></textarea>
    </div>
    <?php
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function form_honeypot_field(): string
{
    return '<div class="lp-hp" aria-hidden="true">'
        . '<label>Website<input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label>'
        . '<label>Fax<input type="text" name="company_fax" value="" tabindex="-1" autocomplete="off"></label>'
        . '<label>Company URL<input type="text" name="company_url" value="" tabindex="-1" autocomplete="off"></label>'
        . '</div>';
}

function sanitize_public_text(string $value, int $max = 4000, bool $multiline = false): string
{
    $value = str_replace("\0", '', $value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;
    $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = strip_tags($value);
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    if ($multiline) {
        $value = preg_replace("/[ \t]+\n/", "\n", $value) ?? $value;
        $value = preg_replace("/\n{3,}/", "\n\n", $value) ?? $value;
        $value = trim($value);
    } else {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
    if ($max > 0 && mb_strlen($value) > $max) {
        $value = mb_substr($value, 0, $max);
    }
    return $value;
}

function post_plain(string $key, int $max = 4000, bool $multiline = false): string
{
    return sanitize_public_text((string) ($_POST[$key] ?? ''), $max, $multiline);
}

function public_text_is_hostile(string $s): bool
{
    if ($s === '') {
        return false;
    }
    if (looks_like_html($s)) {
        return true;
    }
    if (preg_match('/javascript\s*:|data\s*:\s*text|vbscript\s*:|on\w+\s*=/i', $s) === 1) {
        return true;
    }
    if (preg_match('/\b(union\s+select|drop\s+table|insert\s+into|delete\s+from|update\s+\w+\s+set|sleep\s*\(|benchmark\s*\(|load_file\s*\(|information_schema)\b/i', $s) === 1) {
        return true;
    }
    return false;
}

function public_email_is_disposable(string $email): bool
{
    $email = strtolower(trim($email));
    $at = strrpos($email, '@');
    if ($at === false) {
        return true;
    }
    $host = substr($email, $at + 1);
    if ($host === '' || !str_contains($host, '.') || str_starts_with($host, '.') || str_ends_with($host, '.')) {
        return true;
    }
    $disposable = [
        'mailinator.com', 'guerrillamail.com', 'guerrillamail.net', '10minutemail.com',
        'tempmail.com', 'temp-mail.org', 'trashmail.com', 'yopmail.com', 'sharklasers.com',
        'getnada.com', 'dispostable.com', 'moakt.com', 'throwawaymail.com', 'mailnesia.com',
        'getairmail.com', 'fakeinbox.com', 'maildrop.cc', 'discard.email', 'emailondeck.com',
        'guerrillamailblock.com', 'grr.la', 'spamgourmet.com', 'mintemail.com',
    ];
    foreach ($disposable as $bad) {
        if ($host === $bad || str_ends_with($host, '.' . $bad)) {
            return true;
        }
    }
    return false;
}

function public_phone_ok(string $phone): bool
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    return strlen($digits) >= 8 && strlen($digits) <= 15;
}

function public_form_looks_like_spam(array $fields): bool
{
    $blob = '';
    foreach ($fields as $value) {
        $value = (string) $value;
        if (public_text_is_hostile($value)) {
            return true;
        }
        $blob .= $value . "\n";
    }
    $email = strtolower(trim((string) ($fields['email'] ?? '')));
    if ($email !== '' && public_email_is_disposable($email)) {
        return true;
    }
    if (preg_match('/https?:\/\/|www\.|\bbit\.ly\b|\btinyurl\b|\bt\.co\b/i', (string) ($fields['name'] ?? '') . (string) ($fields['company'] ?? '')) === 1) {
        return true;
    }
    if (preg_match_all('/https?:\/\//i', $blob) >= 2) {
        return true;
    }
    if (preg_match('/\[url\s*=|href\s*=/i', $blob) === 1) {
        return true;
    }
    if (preg_match('/(.)\1{8,}/u', $blob) === 1) {
        return true;
    }
    return false;
}

function form_mark_open(string $form): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        return;
    }
    if (!isset($_SESSION['form_at']) || !is_array($_SESSION['form_at'])) {
        $_SESSION['form_at'] = [];
    }
    $_SESSION['form_at'][$form] = time();
}

function form_is_spam(string $form, int $minSeconds = 2): bool
{
    if (trim((string) ($_POST['website'] ?? '')) !== '') {
        return true;
    }
    if (trim((string) ($_POST['company_fax'] ?? '')) !== '') {
        return true;
    }
    if (trim((string) ($_POST['company_url'] ?? '')) !== '') {
        return true;
    }
    if ($minSeconds <= 0) {
        return false;
    }
    $started = (int) (($_SESSION['form_at'][$form] ?? 0));
    if ($form === 'ask' && $started <= 0) {
        $started = (int) ($_SESSION['ask_form_at'] ?? 0);
    }
    return $started <= 0 || (time() - $started) < $minSeconds;
}

function join_fields_look_like_spam(): bool
{
    return public_form_looks_like_spam([
        'name' => post_plain('contact_name', 80),
        'company' => post_plain('company_name', 160),
        'email' => strtolower(post_plain('contact_email', 190)),
        'note' => post_plain('join_note', 800, true),
    ]);
}

function form_rate_blocked(string $bucket, int $max, int $seconds = 3600): bool
{
    $now = time();
    if (!isset($_SESSION['rate']) || !is_array($_SESSION['rate'])) {
        $_SESSION['rate'] = [];
    }
    $slot = $_SESSION['rate'][$bucket] ?? ['at' => $now, 'n' => 0];
    if ((int) ($slot['at'] ?? 0) < $now - $seconds) {
        $slot = ['at' => $now, 'n' => 0];
        $_SESSION['rate'][$bucket] = $slot;
    }
    if ((int) ($slot['n'] ?? 0) >= $max) {
        return true;
    }
    return folio_ip_rate_count($bucket, $seconds) >= $max;
}

function form_rate_hit(string $bucket, int $seconds = 3600): void
{
    $now = time();
    if (!isset($_SESSION['rate']) || !is_array($_SESSION['rate'])) {
        $_SESSION['rate'] = [];
    }
    $slot = $_SESSION['rate'][$bucket] ?? ['at' => $now, 'n' => 0];
    if ((int) ($slot['at'] ?? 0) < $now - $seconds) {
        $slot = ['at' => $now, 'n' => 0];
    }
    $slot['n'] = (int) ($slot['n'] ?? 0) + 1;
    $slot['at'] = (int) ($slot['at'] ?? $now);
    $_SESSION['rate'][$bucket] = $slot;
    folio_ip_rate_hit($bucket, $seconds);
}

function folio_rate_dir(): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/vellisys-rate';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function folio_ip_rate_file(string $bucket): string
{
    $safe = preg_replace('/[^a-z0-9_-]/i', '', $bucket) ?: 'form';
    return folio_rate_dir() . '/' . $safe . '_' . visitor_ip_hash() . '.json';
}

function folio_ip_rate_times(string $bucket, int $seconds): array
{
    $file = folio_ip_rate_file($bucket);
    $now = time();
    $hits = [];
    if (is_file($file)) {
        $decoded = json_decode((string) @file_get_contents($file), true);
        if (is_array($decoded)) {
            foreach ($decoded as $stamp) {
                $t = (int) $stamp;
                if ($t > $now - $seconds) {
                    $hits[] = $t;
                }
            }
        }
    }
    return $hits;
}

function folio_ip_rate_count(string $bucket, int $seconds): int
{
    return count(folio_ip_rate_times($bucket, $seconds));
}

function folio_ip_rate_hit(string $bucket, int $seconds = 3600): void
{
    $hits = folio_ip_rate_times($bucket, $seconds);
    $hits[] = time();
    @file_put_contents(folio_ip_rate_file($bucket), json_encode($hits), LOCK_EX);
}

function folio_cache_dir(): string
{
    // Prefer a persistent app path (Dokploy volume) so schema-ready stamps survive restarts.
    if (defined('ROOT_PATH')) {
        $preferred = ROOT_PATH . '/storage/cache';
        if (is_dir($preferred) || @mkdir($preferred, 0775, true)) {
            return $preferred;
        }
    }
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/vellisys-cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

/** In-request folio_remember bag (reference so cache bust can empty it). */
function &folio_remember_bag(): array
{
    static $mem = [];
    return $mem;
}

function folio_remember(string $key, callable $fill, int $ttl = 90): mixed
{
    $mem = &folio_remember_bag();
    if (array_key_exists($key, $mem)) {
        return $mem[$key];
    }
    $cacheKey = 'cache:' . hash('sha256', $key);
    if (function_exists('folio_redis_get')) {
        $cached = folio_redis_get($cacheKey);
        if ($cached !== null) {
            $mem[$key] = $cached;
            return $cached;
        }
    }
    $file = folio_cache_dir() . '/' . hash('sha256', $key) . '.ser';
    if (is_file($file) && filemtime($file) > time() - $ttl) {
        $raw = @file_get_contents($file);
        if (is_string($raw) && $raw !== '') {
            $val = @unserialize($raw, ['allowed_classes' => false]);
            if ($val !== false || $raw === 'b:0;') {
                $mem[$key] = $val;
                if (function_exists('folio_redis_set')) {
                    folio_redis_set($cacheKey, $val, $ttl);
                }
                return $val;
            }
        }
    }
    $val = $fill();
    $mem[$key] = $val;
    if (function_exists('folio_redis_set')) {
        folio_redis_set($cacheKey, $val, $ttl);
    }
    @file_put_contents($file, serialize($val), LOCK_EX);
    return $val;
}

function folio_cache_bust(): void
{
    $mem = &folio_remember_bag();
    $mem = [];
    if (function_exists('folio_redis_flush_prefix')) {
        folio_redis_flush_prefix();
    }
    $dir = folio_cache_dir();
    foreach (glob($dir . '/*.ser') ?: [] as $file) {
        @unlink($file);
    }
    if (function_exists('pricing_cache_clear')) {
        pricing_cache_clear();
    }
}

/** Remove expired folio_remember .ser files (TTL check alone leaves them on disk). */
function folio_cache_sweep_stale(int $maxAgeSeconds = 86400): int
{
    $dir = folio_cache_dir();
    if (!is_dir($dir)) {
        return 0;
    }
    $cutoff = time() - max(60, $maxAgeSeconds);
    $n = 0;
    foreach (glob($dir . '/*.ser') ?: [] as $file) {
        $mt = @filemtime($file);
        if ($mt !== false && $mt < $cutoff) {
            if (@unlink($file)) {
                $n++;
            }
        }
    }
    return $n;
}

/**
 * Once-per-day maintenance: prune sessions, stale cache, and growing log tables.
 * Cheap no-op after the daily stamp file exists.
 */
function folio_housekeep_daily(): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        $dir = folio_cache_dir();
        $day = date('Y-m-d');
        $stamp = $dir . '/housekeep-' . $day . '.ok';
        if (is_file($stamp)) {
            return;
        }
        // Claim the day before work so concurrent requests do not all prune.
        @file_put_contents($stamp, (string) time(), LOCK_EX);
        foreach (glob($dir . '/housekeep-*.ok') ?: [] as $old) {
            if (basename($old) !== basename($stamp)) {
                @unlink($old);
            }
        }
        if (function_exists('folio_session_gc_now')) {
            folio_session_gc_now();
        }
        folio_cache_sweep_stale(86400);
        // Only system/telemetry - never documents, clients, stock, payments, activity, or mail logs.
        try {
            db_exec('DELETE FROM site_visits WHERE occurred_at < DATE_SUB(NOW(), INTERVAL 180 DAY) LIMIT 20000');
        } catch (Throwable $e) {
            // table may not exist yet
        }
        try {
            db_exec('DELETE FROM desk_presence_log WHERE occurred_at < DATE_SUB(NOW(), INTERVAL 180 DAY) LIMIT 20000');
        } catch (Throwable $e) {
            // table may not exist yet
        }
        try {
            db_exec('DELETE FROM platform_perf_samples WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY) LIMIT 5000');
        } catch (Throwable $e) {
            // ignore
        }
    } catch (Throwable $e) {
        error_log('Vellisys housekeep: ' . $e->getMessage());
    }
}

function folio_defaults(): array
{
    return [
        'name' => 'Folio',
        'tagline' => 'Your invoices, in your colours',
        'brand_color' => '#1E4EFF',
        'brand_accent' => '#C6A15B',
        'brand_deep' => '#08143A',
        'logo_path' => '',
        'prefix' => 'FOL',
        'plan' => 'sme',
        'currency' => 'UGX',
        'phone' => '',
        'email' => '',
        'address' => '',
        'website' => '',
        'tin' => '',
        'payment_note' => '',
        'invoice_comments' => '',
        'receipt_comments' => '',
        'thanks_message' => 'Thank you',
        'thermal_width_mm' => 58,
        'letter_templates' => '',
        'doc_template' => 'folio',
        'doc_template_quotation' => '',
        'doc_template_invoice' => '',
        'doc_template_receipt' => '',
        'logo_bg' => 0,
        'number_format' => '{prefix}-{kind}-{yyyy}-{seq:4}',
        'fx_ugx_per_usd' => 3700,
        'tax_name' => 'VAT',
        'tax_rate' => 0.18,
        'tax_default' => 0,
        'signature_path' => '',
    ];
}

/** True when logo_path is the seeded Ofagros asset (must not leak to other desks). */
function brand_logo_path_is_ofagros_seed(string $path): bool
{
    $path = strtolower(ltrim(trim($path), '/'));
    return $path !== '' && (bool) preg_match('#(?:^|/)ofagros-logo\.(png|svg|jpe?g|webp)$#', $path);
}

function brand_is_ofagros_company(?array $brand = null): bool
{
    $brand = $brand ?? branding();
    $name = strtolower(trim((string) ($brand['name'] ?? '')));
    $email = strtolower(trim((string) ($brand['email'] ?? '')));
    return str_contains($name, 'ofagros') || str_contains($email, 'ofagros');
}

/** Initials from a company / brand name (e.g. "Acme Traders" -> "AT"). */
function brand_initials(?array $brand = null, string $fallback = 'V'): string
{
    $brand = $brand ?? (function_exists('branding') ? branding() : []);
    $name = trim((string) ($brand['name'] ?? ''));
    if ($name === '') {
        return $fallback;
    }
    $parts = preg_split('/\s+/u', $name) ?: [];
    $letters = '';
    foreach ($parts as $part) {
        $part = trim((string) $part);
        if ($part === '') {
            continue;
        }
        $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        if (mb_strlen($letters) >= 2) {
            break;
        }
    }
    if ($letters === '') {
        $letters = mb_strtoupper(mb_substr(preg_replace('/\s+/u', '', $name) ?: $fallback, 0, 2));
    }
    return $letters !== '' ? $letters : $fallback;
}

function branding_for(int $companyId): array
{
    if ($companyId > 0) {
        $row = db_one('SELECT * FROM branding WHERE company_id = ?', 'i', [$companyId]);
        if ($row) {
            unset($row['logo_bin'], $row['signature_bin']);
            hydrate_branding_files($row);
            // Keep defaults for newer columns (e.g. thermal_width_mm) when absent.
            return array_merge(folio_defaults(), $row);
        }
    }
    return folio_defaults();
}

function branding(bool $refresh = false): array
{
    static $row = null;
    if ($refresh) {
        $row = null;
    }
    if ($row === null) {
        $cid = current_company_id();
        $row = $cid > 0 ? branding_for($cid) : folio_defaults();
    }
    return $row;
}

function brand_document_comments(array $brand, string $kind, ?string $notes = null): string
{
    $notes = trim((string) $notes);
    if ($notes !== '') {
        return $notes;
    }
    if ($kind === 'receipt') {
        return trim((string) ($brand['receipt_comments'] ?? ''));
    }
    if ($kind === 'invoice') {
        return trim((string) ($brand['invoice_comments'] ?? ''));
    }
    return '';
}

/** Closing “Thank you” line above email/QR on thermal rolls. Empty falls back to Thank you. */
function brand_thanks_message(?array $brand = null): string
{
    $msg = '';
    if (is_array($brand) && array_key_exists('thanks_message', $brand)) {
        $msg = trim((string) $brand['thanks_message']);
    } elseif (function_exists('branding')) {
        $msg = trim((string) (branding()['thanks_message'] ?? ''));
    }
    return $msg !== '' ? mb_substr($msg, 0, 120) : 'Thank you';
}

/**
 * Thermal roll paper width in millimetres: 58 (pocket Bluetooth) or 80 (counter).
 * Wrong width makes the slip print as a tiny strip down the middle of the paper.
 */
function brand_thermal_width_mm(?array $brand = null): int
{
    $raw = null;
    if (is_array($brand) && array_key_exists('thermal_width_mm', $brand)) {
        $raw = $brand['thermal_width_mm'];
    } elseif (function_exists('branding')) {
        $raw = branding()['thermal_width_mm'] ?? null;
    }
    return ((int) $raw) === 80 ? 80 : 58;
}

function parse_hex_color(?string $raw, string $fallback = '#82B440'): string
{
    $c = strtoupper(trim((string) $raw));
    if ($c !== '' && !str_starts_with($c, '#')) {
        $c = '#' . $c;
    }
    return preg_match('/^#[0-9A-F]{6}$/', $c) ? $c : $fallback;
}

function hex_to_rgb(string $hex): array
{
    $hex = ltrim(parse_hex_color($hex), '#');
    return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
}

function rgb_to_hex(int $r, int $g, int $b): string
{
    return sprintf('#%02X%02X%02X', max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
}

function render_color_row(string $name, string $value, string $role = 'primary', string $fallback = '#82B440', ?string $id = null): void
{
    $id = $id ?: $name;
    $hex = parse_hex_color($value, $fallback);
    [$r, $g, $b] = hex_to_rgb($hex);
    ?>
    <div class="color-row" data-color-pair data-color-role="<?= h($role) ?>">
      <div class="color-swatch-wrap" title="Open colour picker">
        <span class="color-swatch" data-color-swatch style="background:<?= h($hex) ?>" aria-hidden="true"></span>
        <input id="<?= h($id) ?>" name="<?= h($name) ?>" type="color" value="<?= h($hex) ?>" data-color-picker class="color-value" aria-label="Choose colour">
      </div>
      <input id="<?= h($id) ?>_hex" type="text" maxlength="7" value="<?= h($hex) ?>" data-color-hex spellcheck="false" aria-label="Hex">
      <span class="color-rgb">
        <label>R <input type="number" min="0" max="255" step="1" value="<?= (int) $r ?>" data-color-r inputmode="numeric" aria-label="Red"></label>
        <label>G <input type="number" min="0" max="255" step="1" value="<?= (int) $g ?>" data-color-g inputmode="numeric" aria-label="Green"></label>
        <label>B <input type="number" min="0" max="255" step="1" value="<?= (int) $b ?>" data-color-b inputmode="numeric" aria-label="Blue"></label>
      </span>
      <button type="button" class="btn ghost sm color-drop" data-color-drop title="Sample a colour from this page"><?= icon('eyedrop', 16) ?><span>Eyedrop</span></button>
    </div>
    <?php
}

function hex_mix(string $a, string $b, float $t): string
{
    $t = max(0, min(1, $t));
    [$ar, $ag, $ab] = hex_to_rgb($a);
    [$br, $bg, $bb] = hex_to_rgb($b);
    return rgb_to_hex(
        (int) round($ar + ($br - $ar) * $t),
        (int) round($ag + ($bg - $ag) * $t),
        (int) round($ab + ($bb - $ab) * $t)
    );
}

function hex_shade(string $hex, float $amount): string
{
    return hex_mix($hex, '#000000', max(0, min(1, $amount)));
}

function contrast_on(string $hex): string
{
    [$r, $g, $b] = hex_to_rgb($hex);
    $y = (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255;
    return $y > 0.58 ? '#141712' : '#FFFFFF';
}

function brand_palette(?array $brand = null): array
{
    $brand = $brand ?? branding();
    $primary = parse_hex_color($brand['brand_color'] ?? '', '#82B440');
    $accent = parse_hex_color($brand['brand_accent'] ?? '', '');
    if ($accent === '') {
        $accent = hex_mix($primary, '#C6A15B', 0.62);
    }
    $deep = hex_shade($primary, 0.52);
    return [
        'primary' => $primary,
        'accent' => $accent,
        'deep' => $deep,
        'tint' => hex_tint($primary, 0.9),
        'accent_tint' => hex_tint($accent, 0.88),
        'deep_tint' => hex_tint($deep, 0.9),
        'on_primary' => contrast_on($primary),
        'on_accent' => contrast_on($accent),
        'on_deep' => contrast_on($deep),
    ];
}

function brand_css_vars(?array $brand = null): string
{
    $p = brand_palette($brand);
    $thermalMm = function_exists('brand_thermal_width_mm') ? brand_thermal_width_mm($brand) : 58;
    return '--brand:' . $p['primary']
        . ';--brand-2:' . $p['accent']
        . ';--brand-3:' . $p['deep']
        . ';--brand-tint:' . $p['tint']
        . ';--brand-2-tint:' . $p['accent_tint']
        . ';--brand-3-tint:' . $p['deep_tint']
        . ';--on-brand:' . $p['on_primary']
        . ';--on-brand-2:' . $p['on_accent']
        . ';--on-brand-3:' . $p['on_deep']
        . ';--brand-ink:' . $p['deep']
        . ';--nav:' . $p['deep']
        . ';--thermal-mm:' . (int) $thermalMm;
}

function brand_color(): string
{
    return brand_palette()['primary'];
}

function brand_accent(): string
{
    return brand_palette()['accent'];
}

function brand_deep(): string
{
    return brand_palette()['deep'];
}

function logo_url(?array $brand = null): string
{
    $brand = $brand ?? branding();
    $path = ltrim((string) ($brand['logo_path'] ?? ''), '/');
    $cid = (int) ($brand['company_id'] ?? (function_exists('current_company_id') ? current_company_id() : 0));
    // Never show the Ofagros seed logo on other companies (including new test desks).
    if ($path !== '' && brand_logo_path_is_ofagros_seed($path) && !brand_is_ofagros_company($brand)) {
        $path = '';
    }
    if ($path !== '' && is_file(ROOT_PATH . '/' . $path)) {
        return url($path) . '?v=' . filemtime(ROOT_PATH . '/' . $path);
    }
    if ($cid > 0 && branding_asset_stored($cid, 'logo')) {
        return url('brand_asset.php?k=logo&c=' . $cid);
    }
    // Empty = settings / nav can show initials; printed documents use document_logo_url().
    return '';
}

/**
 * Logo for every printed / shared / PDF document.
 * Always returns a mark: the company logo when set, otherwise a generated initials plate.
 */
function document_logo_url(?array $brand = null): string
{
    $brand = $brand ?? branding();
    $url = logo_url($brand);
    if ($url !== '') {
        return $url;
    }
    return company_initials_logo_url($brand);
}

/** Cached square initials mark for companies that have not uploaded a logo yet. */
function company_initials_logo_url(?array $brand = null): string
{
    $brand = $brand ?? branding();
    $cid = (int) ($brand['company_id'] ?? (function_exists('current_company_id') ? current_company_id() : 0));
    $initials = brand_initials($brand, 'C');
    $palette = brand_palette($brand);
    $primary = (string) ($palette['primary'] ?? '#1E4EFF');
    $deep = (string) ($palette['deep'] ?? '#08143A');
    $name = trim((string) ($brand['name'] ?? ''));
    $stamp = substr(sha1($cid . '|' . $initials . '|' . $primary . '|' . $deep . '|' . $name), 0, 10);
    $rel = 'uploads/logos/logo-' . max(0, $cid) . '-mark-' . $stamp . '.png';
    $full = ROOT_PATH . '/' . $rel;
    if (is_file($full) && filesize($full) >= 40) {
        return url($rel) . '?v=' . filemtime($full);
    }
    $dir = dirname($full);
    if (is_dir($dir)) {
        foreach (glob($dir . '/logo-' . max(0, $cid) . '-mark-*.png') ?: [] as $old) {
            if (is_file($old) && realpath($old) !== realpath($full)) {
                @unlink($old);
            }
        }
    }
    $png = company_initials_logo_bin($initials, $primary, $deep);
    if ($png === '' || strlen($png) < 40) {
        return function_exists('product_logo_url') ? product_logo_url() : '';
    }
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return function_exists('product_logo_url') ? product_logo_url() : '';
    }
    if (@file_put_contents($full, $png) === false) {
        return function_exists('product_logo_url') ? product_logo_url() : '';
    }
    return url($rel) . '?v=' . filemtime($full);
}

/** Build a 512×512 PNG plate with company initials on the brand colour. */
function company_initials_logo_bin(string $initials, string $primaryHex, string $deepHex = '#08143A'): string
{
    if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
        return '';
    }
    $initials = trim($initials);
    if ($initials === '') {
        $initials = 'C';
    }
    $initials = mb_strtoupper(mb_substr($initials, 0, 3));
    $size = 512;
    $im = imagecreatetruecolor($size, $size);
    if ($im === false) {
        return '';
    }
    imagealphablending($im, false);
    imagesavealpha($im, true);
    $clear = imagecolorallocatealpha($im, 0, 0, 0, 127);
    imagefilledrectangle($im, 0, 0, $size, $size, $clear);
    imagealphablending($im, true);

    $primary = parse_hex_color($primaryHex, '#1E4EFF');
    $deep = parse_hex_color($deepHex, '#08143A');
    $pr = hexdec(substr($primary, 1, 2));
    $pg = hexdec(substr($primary, 3, 2));
    $pb = hexdec(substr($primary, 5, 2));
    $fill = imagecolorallocate($im, $pr, $pg, $pb);
    $pad = 28;
    $radius = 96;
    // Rounded square plate.
    imagefilledellipse($im, $pad + $radius, $pad + $radius, $radius * 2, $radius * 2, $fill);
    imagefilledellipse($im, $size - $pad - $radius, $pad + $radius, $radius * 2, $radius * 2, $fill);
    imagefilledellipse($im, $pad + $radius, $size - $pad - $radius, $radius * 2, $radius * 2, $fill);
    imagefilledellipse($im, $size - $pad - $radius, $size - $pad - $radius, $radius * 2, $radius * 2, $fill);
    imagefilledrectangle($im, $pad + $radius, $pad, $size - $pad - $radius, $size - $pad, $fill);
    imagefilledrectangle($im, $pad, $pad + $radius, $size - $pad, $size - $pad - $radius, $fill);

    $inkHex = parse_hex_color(contrast_on($primary), '#FFFFFF');
    $on = imagecolorallocate(
        $im,
        hexdec(substr($inkHex, 1, 2)),
        hexdec(substr($inkHex, 3, 2)),
        hexdec(substr($inkHex, 5, 2))
    );

    $font = ROOT_PATH . '/assets/fonts/Montserrat-Bold.ttf';
    if (!is_file($font)) {
        $font = ROOT_PATH . '/assets/fonts/Montserrat-Regular.ttf';
    }
    if (!is_file($font) && is_file('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf')) {
        $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
    }
    if ($font !== '' && is_file($font) && function_exists('imagettftext') && function_exists('imagettfbbox')) {
        $fontSize = mb_strlen($initials) >= 3 ? 150.0 : 190.0;
        $box = imagettfbbox($fontSize, 0, $font, $initials);
        if (is_array($box)) {
            $tw = (float) $box[2] - (float) $box[0];
            $th = (float) $box[1] - (float) $box[7];
            $x = (int) round(($size - $tw) / 2 - (float) $box[0]);
            $y = (int) round(($size + $th) / 2 - (float) $box[1]);
            imagettftext($im, $fontSize, 0, $x, $y, $on, $font, $initials);
        }
    } else {
        $cx = (int) (($size - imagefontwidth(5) * strlen($initials)) / 2);
        $cy = (int) (($size - imagefontheight(5)) / 2);
        imagestring($im, 5, max(0, $cx), max(0, $cy), $initials, $on);
    }

    ob_start();
    imagepng($im, null, 6);
    $png = (string) ob_get_clean();
    imagedestroy($im);
    return strlen($png) >= 40 ? $png : '';
}

function parties_branch_ready(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = function_exists('db_has_column') && db_has_column(db(), 'parties', 'branch_id');
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

/** Extra WHERE so a location only sees its own clients. */
function party_branch_where(string $alias = '', ?int $forcedBranch = null, bool $forceBranch = false): array
{
    if (!parties_branch_ready()) {
        return ['', '', []];
    }
    if (!function_exists('company_branches_enabled') || !company_branches_enabled()) {
        return ['', '', []];
    }
    $col = ($alias !== '' ? $alias . '.' : '') . 'branch_id';
    if ($forceBranch) {
        return [" AND {$col} = ?", 'i', [max(0, (int) $forcedBranch)]];
    }
    if (!function_exists('desk_view_branch')) {
        return ['', '', []];
    }
    $scope = desk_view_branch();
    if (empty($scope['enabled']) || !empty($scope['all'])) {
        return ['', '', []];
    }
    return [" AND {$col} = ?", 'i', [(int) $scope['id']]];
}

function party_write_branch_id(): int
{
    return function_exists('desk_write_branch_id') ? desk_write_branch_id() : 0;
}

function party_get(int $id, bool $anyLocation = false): ?array
{
    $row = db_one('SELECT * FROM parties WHERE id = ? AND company_id = ?', 'ii', [$id, current_company_id()]);
    if (!$row) {
        return null;
    }
    if (
        !$anyLocation
        && parties_branch_ready()
        && function_exists('company_branches_enabled')
        && company_branches_enabled()
        && function_exists('desk_view_branch')
    ) {
        $scope = desk_view_branch();
        if (!empty($scope['enabled']) && empty($scope['all']) && (int) ($row['branch_id'] ?? 0) !== (int) $scope['id']) {
            return null;
        }
    }
    return $row;
}

function party_location_label(array $row): string
{
    if (!function_exists('company_branch_label')) {
        return 'Head office';
    }
    return company_branch_label((int) ($row['branch_id'] ?? 0));
}

function parties_for(string $kind = 'customer'): array
{
    $cid = current_company_id();
    $status = " AND (status IS NULL OR status = 'active')";
    $kindSql = " AND kind IN ('customer','both')";
    if ($kind === 'expense') {
        $kindSql = " AND kind IN ('supplier','both')";
    } elseif ($kind === 'refund' || $kind === 'return_note') {
        $kindSql = " AND kind IN ('customer','supplier','both')";
    }
    [$extra, $types, $args] = party_branch_where('', party_write_branch_id(), true);
    return db_all(
        "SELECT * FROM parties WHERE company_id = ?{$kindSql}{$status}" . $extra . ' ORDER BY name',
        'i' . $types,
        array_merge([$cid], $args)
    );
}

function party_statuses(): array
{
    return [
        'active' => 'Active',
        'inactive' => 'Inactive',
    ];
}

function party_status(array $party): string
{
    $status = strtolower(trim((string) ($party['status'] ?? 'active')));
    if ($status === '' || $status === 'deleted') {
        return $status === 'deleted' ? 'deleted' : 'active';
    }
    return array_key_exists($status, party_statuses()) ? $status : 'active';
}

function party_status_label(array $party): string
{
    $status = party_status($party);
    if ($status === 'deleted') {
        return 'Removed';
    }
    return party_statuses()[$status] ?? 'Active';
}

function party_normalize_status(string $status): string
{
    $status = strtolower(trim($status));
    return array_key_exists($status, party_statuses()) ? $status : 'active';
}

/** retail|wholesale - wholesale only meaningful when company_wholesale_enabled(). */
function party_price_list(?array $party): string
{
    if (!$party) {
        return 'retail';
    }
    $list = strtolower(trim((string) ($party['price_list'] ?? 'retail')));
    return $list === 'wholesale' ? 'wholesale' : 'retail';
}

function party_normalize_price_list(string $list): string
{
    $list = strtolower(trim($list));
    return $list === 'wholesale' ? 'wholesale' : 'retail';
}

function party_document_count(int $partyId): int
{
    $row = db_one(
        'SELECT COUNT(*) AS n FROM documents WHERE company_id = ? AND party_id = ?',
        'ii',
        [current_company_id(), $partyId]
    );
    return (int) ($row['n'] ?? 0);
}

function set_party_status(int $partyId, string $status): void
{
    $party = party_get($partyId);
    if (!$party) {
        throw new RuntimeException('Client not found.');
    }
    $status = party_normalize_status($status);
    db_exec('UPDATE parties SET status = ? WHERE id = ? AND company_id = ?', 'sii', [$status, $partyId, current_company_id()]);
    if (function_exists('record_company_activity')) {
        record_company_activity('client', ($status === 'inactive' ? 'Marked inactive: ' : 'Marked active: ') . $party['name'], [
            'href' => 'client_view.php?id=' . $partyId,
            'ref_type' => 'party',
            'ref_id' => $partyId,
        ]);
    }
}

function delete_party(int $partyId): string
{
    $cid = current_company_id();
    $party = party_get($partyId);
    if (!$party) {
        throw new RuntimeException('Client not found.');
    }
    $name = (string) $party['name'];
    $docs = party_document_count($partyId);
    if ($docs > 0) {
        db_exec("UPDATE parties SET status = 'deleted' WHERE id = ? AND company_id = ?", 'ii', [$partyId, $cid]);
        if (function_exists('record_company_activity')) {
            record_company_activity('client', 'Removed ' . $name, [
                'href' => 'clients.php',
                'ref_type' => 'party',
                'ref_id' => $partyId,
            ]);
        }
        return $name . ' was removed from Clients. Their documents stay in the books.';
    }
    try {
        db_exec('UPDATE planner_events SET party_id = NULL WHERE party_id = ? AND company_id = ?', 'ii', [$partyId, $cid]);
    } catch (Throwable $e) {
        // Planner table may be missing.
    }
    db_exec('DELETE FROM parties WHERE id = ? AND company_id = ?', 'ii', [$partyId, $cid]);
    if (function_exists('record_company_activity')) {
        record_company_activity('client', 'Deleted ' . $name, [
            'href' => 'clients.php',
            'ref_type' => 'party',
            'ref_id' => $partyId,
        ]);
    }
    return $name . ' was deleted.';
}

function render_party_delete_button(int $id, bool $labeled = false): void
{
    $cls = $labeled ? 'btn danger sm' : 'btn danger sm icon-only';
    ?>
    <form method="post" action="<?= h(url('client_action.php')) ?>" onsubmit="return confirm('Delete this client from this location? Other branches keep their own copy. Documents already issued stay in the books.');">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="<?= $id ?>">
      <button class="<?= $cls ?>" type="submit" title="Delete" aria-label="Delete"><?= icon('trash', 15) ?><?php if ($labeled): ?> Delete<?php endif; ?></button>
    </form>
    <?php
}

function expense_categories(): array
{
    return ['Assets', 'Farm inputs', 'Fuel', 'Rent', 'Salaries', 'Transport', 'Utilities', 'Professional fees', 'Other'];
}

/** @return array<string, string> */
function return_reason_options(): array
{
    return [
        'damaged' => 'Damaged or defective',
        'wrong_item' => 'Wrong item',
        'changed_mind' => 'Customer changed mind',
        'excess' => 'Excess / not needed',
        'other' => 'Other',
    ];
}

/** @return array<string, string> */
function return_stock_disposition_options(): array
{
    return [
        'restock' => 'Put back to stock',
        'dispose' => 'Dispose of',
    ];
}

function return_reason_label(string $key): string
{
    $opts = return_reason_options();
    return $opts[$key] ?? ($key !== '' ? $key : '');
}

function return_stock_disposition_label(string $key): string
{
    $opts = return_stock_disposition_options();
    return $opts[$key] ?? ($key !== '' ? $key : '');
}

/** Category marker for Creditors-page entries - personal ledger, not business spend. */
function personal_creditor_category(): string
{
    return 'Personal creditor';
}

function is_personal_creditor(array $doc): bool
{
    if (($doc['kind'] ?? '') !== 'expense') {
        return false;
    }
    return strcasecmp(trim((string) ($doc['expense_category'] ?? '')), personal_creditor_category()) === 0;
}

/** Business expense documents (excludes personal creditors from the Creditors ledger). */
function is_business_expense(array $doc): bool
{
    return (($doc['kind'] ?? '') === 'expense') && !is_personal_creditor($doc);
}

function payment_methods(): array
{
    return [
        'bank-transfer' => 'Bank transfer',
        'mobile-money' => 'Mobile money',
        'cash' => 'Cash',
        'cheque' => 'Cheque',
    ];
}

function hex_tint(string $hex, float $mix = 0.9): string
{
    $hex = ltrim($hex, '#');
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    $mixc = static fn (int $c) => (int) round($c * (1 - $mix) + 255 * $mix);
    return sprintf('rgb(%d,%d,%d)', $mixc($r), $mixc($g), $mixc($b));
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_valid(): bool
{
    $token = (string) ($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $expect = (string) ($_SESSION['csrf'] ?? '');
    return $token !== '' && $expect !== '' && hash_equals($expect, $token);
}

function csrf_check(): void
{
    if (!csrf_valid()) {
        http_response_code(400);
        exit('Invalid session. Refresh and try again.');
    }
}

function record_website_signup(string $source, string $note = ''): array
{
    $name = post_plain('contact_name', 80);
    $company = post_plain('company_name', 160);
    $email = strtolower(post_plain('contact_email', 190));
    $phone = post_plain('contact_phone', 40);
    $nature = function_exists('sanitize_nature_of_business') ? sanitize_nature_of_business(post_plain('nature_of_business', 120)) : '';
    $note = sanitize_public_text($note, 2000, true);
    if (public_form_looks_like_spam(['name' => $name, 'company' => $company, 'email' => $email, 'note' => $note, 'phone' => $phone])) {
        return ['ok' => true, 'silent' => true];
    }
    if ($name === '' || $company === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $phone === '') {
        return ['ok' => false, 'error' => 'Your name, company, email and phone are enough - please fill those in.'];
    }
    if (!public_phone_ok($phone)) {
        return ['ok' => false, 'error' => 'Please enter a working phone number, including the country code if you can.'];
    }
    try {
        if (db_one('SELECT id FROM users WHERE email = ?', 's', [$email])) {
            return ['ok' => false, 'error' => 'That email already has a Vellisys login. Sign in, or use another mailbox.'];
        }
        if (db_one("SELECT id FROM signups WHERE email = ? AND status IN ('new','contacted')", 's', [$email])) {
            return ['ok' => false, 'error' => 'We already have this request. We will be in touch on that email or phone.'];
        }
        $kind = in_array($source, ['quote', 'demo', 'register', 'checkout'], true) ? $source : 'register';
        $signupId = 0;
        try {
            $signupId = (int) db_exec(
                'INSERT INTO signups (name, company, email, phone, status, source, note, nature_of_business) VALUES (?,?,?,?,?,?,?,?)',
                'ssssssss',
                [$name, $company, $email, $phone, 'new', $kind, $note, $nature]
            );
        } catch (Throwable $e) {
            try {
                $signupId = (int) db_exec(
                    'INSERT INTO signups (name, company, email, phone, status, source, note) VALUES (?,?,?,?,?,?,?)',
                    'sssssss',
                    [$name, $company, $email, $phone, 'new', $kind, $note]
                );
            } catch (Throwable $e2) {
                try {
                    $signupId = (int) db_exec(
                        'INSERT INTO signups (name, company, email, phone, status, source) VALUES (?,?,?,?,?,?)',
                        'ssssss',
                        [$name, $company, $email, $phone, 'new', $kind]
                    );
                } catch (Throwable $e3) {
                    $signupId = (int) db_exec(
                        'INSERT INTO signups (name, company, email, phone, status) VALUES (?,?,?,?,?)',
                        'sssss',
                        [$name, $company, $email, $phone, 'new']
                    );
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Vellisys signup save: ' . $e->getMessage());
        return ['ok' => false, 'error' => 'We could not save that just now. Please try again in a moment.'];
    }
    return [
        'ok' => true,
        'signup' => [
            'name' => $name,
            'company' => $company,
            'email' => $email,
            'phone' => $phone,
            'source' => in_array($source, ['quote', 'demo', 'register', 'checkout'], true) ? $source : 'register',
            'note' => $note,
            'nature_of_business' => $nature,
        ],
    ];
}

function take_pending_signup_mail(): ?array
{
    $signup = $_SESSION['signup_notify'] ?? null;
    unset($_SESSION['signup_notify']);
    return is_array($signup) ? $signup : null;
}

function send_pending_signup_mail(?array $signup): void
{
    if ($signup === null) {
        return;
    }
    session_write_close();
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } elseif (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    try {
        notify_admin_signup($signup);
    } catch (Throwable $e) {
        error_log('Vellisys signup mail: ' . $e->getMessage());
    }
}

function selectable_document_kinds(): array
{
    return [
        'quotation' => 'Quotations',
        'invoice' => 'Invoices',
        'receipt' => 'Receipts',
        'delivery' => 'Delivery notes',
        'letter' => 'Letters',
        'custom' => 'Custom documents',
    ];
}

function default_enabled_kinds(): array
{
    return ['quotation', 'invoice', 'receipt', 'letter'];
}

function parse_enabled_kinds(mixed $raw): array
{
    if (is_array($raw)) {
        $list = $raw;
    } else {
        $list = json_decode((string) $raw, true);
    }
    if (!is_array($list) || $list === []) {
        return default_enabled_kinds();
    }
    $allow = array_keys(selectable_document_kinds());
    $out = [];
    foreach ($list as $k) {
        $k = (string) $k;
        if (in_array($k, $allow, true) && !in_array($k, $out, true)) {
            $out[] = $k;
        }
    }
    return $out ?: default_enabled_kinds();
}

function company_enabled_kinds(?array $company = null): array
{
    $company = $company ?? current_company();
    // When modules are stored, kinds follow modules while preserving letter-family
    // choices already on the desk (letter / delivery / custom). Same for testing.
    if (
        $company
        && function_exists('company_modules_stored')
        && company_modules_stored($company)
        && function_exists('company_modules_to_kinds')
        && function_exists('company_modules')
    ) {
        return company_modules_to_kinds(
            company_modules($company),
            parse_enabled_kinds($company['enabled_kinds'] ?? '')
        );
    }
    return parse_enabled_kinds($company['enabled_kinds'] ?? '');
}

function company_allows_kind(string $kind, ?array $company = null): bool
{
    if ($kind === 'expense') {
        return true;
    }
    if (in_array($kind, ['refund', 'return_note'], true)) {
        return function_exists('company_pnl_enabled') && company_pnl_enabled($company);
    }
    return in_array($kind, company_enabled_kinds($company), true);
}

function posted_enabled_kinds(): string
{
    $posted = $_POST['enabled_kinds'] ?? [];
    if (!is_array($posted)) {
        $posted = [];
    }
    return json_encode(parse_enabled_kinds($posted), JSON_UNESCAPED_UNICODE);
}

function default_custom_doc(): array
{
    return [
        'title' => 'Custom document',
        'has_body' => true,
        'fields' => [],
    ];
}

function parse_custom_doc(mixed $raw): array
{
    $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
    $base = default_custom_doc();
    if (!is_array($data)) {
        return $base;
    }
    $title = trim((string) ($data['title'] ?? $base['title']));
    $base['title'] = $title !== '' ? mb_substr($title, 0, 80) : $base['title'];
    $base['has_body'] = !empty($data['has_body']);
    $fields = [];
    foreach ((array) ($data['fields'] ?? []) as $i => $field) {
        if (is_string($field)) {
            $label = trim($field);
            $key = '';
        } else {
            $label = trim((string) ($field['label'] ?? ''));
            $key = trim((string) ($field['key'] ?? ''));
        }
        if ($label === '') {
            continue;
        }
        if ($key === '') {
            $key = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '_', $label), '_'));
        }
        if ($key === '') {
            $key = 'field_' . $i;
        }
        $fields[] = ['key' => mb_substr($key, 0, 40), 'label' => mb_substr($label, 0, 80)];
    }
    $base['fields'] = $fields;
    return $base;
}

function company_custom_doc(?array $company = null): array
{
    $company = $company ?? current_company();
    return parse_custom_doc($company['custom_doc'] ?? '');
}

function posted_custom_doc(): string
{
    $fields = [];
    foreach ((array) ($_POST['custom_field_label'] ?? []) as $i => $label) {
        $fields[] = [
            'key' => trim((string) (($_POST['custom_field_key'][$i] ?? ''))),
            'label' => trim((string) $label),
        ];
    }
    return json_encode(parse_custom_doc([
        'title' => post('custom_doc_title'),
        'has_body' => !empty($_POST['custom_doc_has_body']),
        'fields' => $fields,
    ]), JSON_UNESCAPED_UNICODE);
}

function desk_kind_list(): array
{
    return ['quotation', 'invoice', 'receipt', 'expense', 'letter', 'delivery', 'custom', 'refund', 'return_note'];
}

function kind_meta(string $kind): array
{
    if ($kind === 'custom') {
        $title = company_custom_doc()['title'];
        return ['title' => $title, 'singular' => $title, 'heading' => strtoupper($title), 'verb' => 'New ' . strtolower($title)];
    }
    return match ($kind) {
        'quotation' => ['title' => 'Quotations', 'singular' => 'Quotation', 'heading' => 'QUOTATION', 'verb' => 'New quotation'],
        'invoice' => ['title' => 'Invoices', 'singular' => 'Invoice', 'heading' => 'INVOICE', 'verb' => 'New invoice'],
        'receipt' => ['title' => 'Receipts', 'singular' => 'Receipt', 'heading' => 'RECEIPT', 'verb' => 'New receipt'],
        'delivery' => ['title' => 'Delivery notes', 'singular' => 'Delivery note', 'heading' => 'DELIVERY NOTE', 'verb' => 'New delivery note'],
        'expense' => ['title' => 'Expenses', 'singular' => 'Expense', 'heading' => 'EXPENSE', 'verb' => 'Record expense'],
        'letter' => ['title' => 'Letters', 'singular' => 'Letter', 'heading' => 'LETTER', 'verb' => 'New letter'],
        'refund' => ['title' => 'Refunds', 'singular' => 'Refund', 'heading' => 'REFUND', 'verb' => 'Record refund'],
        'return_note' => ['title' => 'Return notes', 'singular' => 'Return note', 'heading' => 'RETURN NOTE', 'verb' => 'New return note'],
        default => ['title' => 'Documents', 'singular' => 'Document', 'heading' => 'DOCUMENT', 'verb' => 'New'],
    };
}

function document_shows_due_date(array $doc): bool
{
    if (($doc['kind'] ?? '') === 'quotation') {
        return false;
    }
    return trim((string) ($doc['due_date'] ?? '')) !== '';
}

function document_signoff_label(array $doc): string
{
    return (($doc['kind'] ?? '') === 'quotation') ? 'Prepared by' : 'Authorized Signature';
}

/** Trade Document sheet prints a Prepared by line (not custom/expense). */
function document_uses_trade_prepared_by(?array $doc = null): bool
{
    $kind = (string) ($doc['kind'] ?? '');
    if ($kind === 'custom' || $kind === 'expense') {
        return false;
    }
    return doc_template_key($doc) === 'trade';
}

/**
 * Name on Trade Document “Prepared by”.
 * Prefers an editable value saved on the document, then the creator, then the signed-in user.
 */
function document_prepared_by_name(array $doc): string
{
    $custom = $doc['custom_values'] ?? [];
    if (is_string($custom)) {
        $custom = json_decode($custom, true) ?: [];
    }
    if (!is_array($custom)) {
        $custom = [];
    }
    $name = trim((string) ($custom['prepared_by'] ?? ''));
    if ($name !== '') {
        return mb_substr($name, 0, 120);
    }
    $uid = (int) ($doc['created_by'] ?? 0);
    if ($uid > 0 && function_exists('db_one')) {
        try {
            $u = db_one('SELECT name FROM users WHERE id = ? AND company_id = ?', 'ii', [$uid, current_company_id()]);
            $name = trim((string) ($u['name'] ?? ''));
            if ($name !== '') {
                return mb_substr($name, 0, 120);
            }
        } catch (Throwable $e) {
            // fall through
        }
    }
    $name = trim((string) (current_user()['name'] ?? ''));
    return $name !== '' ? mb_substr($name, 0, 120) : '';
}

function render_prepared_by_field(?array $existing = null, ?string $kind = null): void
{
    $kind = $kind ?? (string) ($existing['kind'] ?? '');
    if ($kind === 'custom' || $kind === 'expense') {
        return;
    }
    $value = '';
    if ($existing) {
        $custom = $existing['custom_values'] ?? [];
        if (is_string($custom)) {
            $custom = json_decode($custom, true) ?: [];
        }
        if (is_array($custom)) {
            $value = trim((string) ($custom['prepared_by'] ?? ''));
        }
        if ($value === '') {
            $value = document_prepared_by_name($existing);
        }
    }
    if ($value === '') {
        $value = trim((string) (current_user()['name'] ?? ''));
    }
    $show = document_uses_trade_prepared_by($existing);
    ?>
    <div class="prepared-by-box" data-prepared-by-box<?= $show ? '' : ' hidden' ?>>
      <label for="prepared_by">Prepared by</label>
      <input id="prepared_by" name="prepared_by" maxlength="120" value="<?= h($value) ?>" placeholder="Name printed on the Trade Document"<?= $show ? '' : ' disabled' ?>>
      <p class="hint">Printed under Prepared by on the Trade Document sheet. Change it if someone else prepared this document.</p>
    </div>
    <?php
}

function document_kind_icon(string $kind): string
{
    return match ($kind) {
        'delivery', 'return_note' => 'truck',
        'custom' => 'file',
        'refund' => 'wallet',
        default => $kind,
    };
}

function kind_shows_money(string $kind): bool
{
    return !in_array($kind, ['letter', 'custom', 'delivery', 'return_note'], true);
}

function kind_is_stationery(string $kind): bool
{
    return in_array($kind, ['letter', 'custom'], true);
}

function kind_uses_lines(string $kind): bool
{
    return !kind_is_stationery($kind);
}

function kind_nav_label(string $kind): string
{
    if ($kind === 'custom') {
        return company_custom_doc()['title'];
    }
    if ($kind === 'expense') {
        return 'Expenses';
    }
    if ($kind === 'refund') {
        return 'Refunds';
    }
    if ($kind === 'return_note') {
        return 'Returns';
    }
    return selectable_document_kinds()[$kind] ?? kind_meta($kind)['title'];
}

function desk_primary_kind(?array $company = null): string
{
    $enabled = company_enabled_kinds($company);
    foreach (['invoice', 'quotation', 'receipt', 'delivery', 'letter', 'custom'] as $k) {
        if (in_array($k, $enabled, true)) {
            return $k;
        }
    }
    return 'expense';
}

function require_desk_kind(string $kind): void
{
    if (!company_allows_kind($kind) && !in_array($kind, ['expense', 'refund', 'return_note'], true)) {
        flash('This desk does not use that document.', 'err');
        redirect('dashboard.php');
    }
    if (function_exists('user_can_kind') && !user_can_kind($kind)) {
        flash('Your login cannot open that document.', 'err');
        redirect('dashboard.php');
    }
}

function desk_kind_nav_items(): array
{
    $enabled = company_enabled_kinds();
    // Refunds and returns are Books menu items (not under P&L).
    $order = ['quotation', 'invoice', 'receipt', 'delivery', 'expense', 'refund', 'return_note', 'letter', 'custom'];
    $out = [];
    foreach ($order as $kind) {
        if ($kind === 'expense') {
            // always available
        } elseif (in_array($kind, ['refund', 'return_note'], true)) {
            if (!company_allows_kind($kind)) {
                continue;
            }
        } elseif (!in_array($kind, $enabled, true)) {
            continue;
        }
        if (function_exists('user_can_kind') && !user_can_kind($kind)) {
            continue;
        }
        $out[] = ['documents.php?kind=' . $kind, kind_nav_label($kind), document_kind_icon($kind), $kind];
    }
    return $out;
}

function party_place_line(array $src): string
{
    $city = trim((string) ($src['city'] ?? $src['party_city'] ?? ''));
    $country = trim((string) ($src['country'] ?? $src['party_country'] ?? ''));
    return trim($city . ($city !== '' && $country !== '' ? ', ' : '') . $country);
}

function posted_party_contacts(): array
{
    return [
        'contact_person' => post('contact_person') ?: null,
        'phone' => post('phone') ?: null,
        'phone2' => post('phone2') ?: null,
        'email' => post('email') ?: null,
        'address' => post('address') ?: null,
        'city' => post('city') ?: null,
        'country' => post('country') ?: null,
        'notes' => post('party_notes') ?: null,
    ];
}

function document_line_column_defs(): array
{
    return [
        'item' => 'Item',
        'description' => 'Description',
        'qty' => 'Qty',
        'rate' => 'Unit price',
        'total' => 'Total Amt',
        'vat' => 'Tax (Y/N)',
    ];
}

function default_document_line_columns(): array
{
    return ['item', 'description', 'qty', 'rate', 'total', 'vat'];
}

function line_custom_column_key(string $label, array $used = []): string
{
    $base = strtolower(trim($label));
    $base = preg_replace('/[^a-z0-9]+/', '_', $base) ?? '';
    $base = trim($base, '_');
    if ($base === '') {
        $base = 'field';
    }
    if (isset(document_line_column_defs()[$base])) {
        $base = 'c_' . $base;
    }
    $base = substr($base, 0, 40);
    $key = $base;
    $n = 2;
    while (in_array($key, $used, true)) {
        $key = substr($base, 0, 36) . '_' . $n;
        $n++;
    }
    return $key;
}

/** @return list<array{key:string,label:string,builtin:bool}> */
function parse_document_line_column_entries(mixed $raw): array
{
    $defs = document_line_column_defs();
    $allowed = array_keys($defs);
    $data = is_array($raw) ? $raw : json_decode((string) $raw, true);
    $entries = [];
    $seen = [];
    if (is_array($data)) {
        foreach ($data as $row) {
            if (is_array($row)) {
                $label = trim((string) ($row['label'] ?? $row['l'] ?? ''));
                $key = trim((string) ($row['key'] ?? $row['k'] ?? ''));
                if ($label === '') {
                    continue;
                }
                // Keep built-in keys (item, qty, rate…) even when the label was renamed
                // (e.g. Service). Remapping them to c_* emptied every printed sheet.
                if ($key !== '' && isset($defs[$key]) && !in_array($key, $seen, true)) {
                    $seen[] = $key;
                    $entries[] = ['key' => $key, 'label' => mb_substr($label, 0, 40), 'builtin' => true];
                    continue;
                }
                if ($key === '' || isset($defs[$key]) || in_array($key, $seen, true)) {
                    $key = line_custom_column_key($label, $seen);
                }
                $key = substr(preg_replace('/[^a-z0-9_]/', '', strtolower($key)) ?? '', 0, 40);
                if ($key === '' || in_array($key, $seen, true)) {
                    continue;
                }
                $seen[] = $key;
                $entries[] = ['key' => $key, 'label' => mb_substr($label, 0, 40), 'builtin' => false];
                continue;
            }
            $key = (string) $row;
            if (in_array($key, $allowed, true) && !in_array($key, $seen, true)) {
                $seen[] = $key;
                $entries[] = ['key' => $key, 'label' => $defs[$key], 'builtin' => true];
            }
        }
    }
    if (!$entries) {
        foreach (default_document_line_columns() as $key) {
            $entries[] = ['key' => $key, 'label' => $defs[$key], 'builtin' => true];
        }
    }
    return $entries;
}

function parse_document_line_columns(mixed $raw): array
{
    return array_values(array_map(
        static fn (array $e) => (string) $e['key'],
        parse_document_line_column_entries($raw)
    ));
}

/** @return list<array{key:string,label:string,builtin:bool}> */
function company_line_column_entries(?array $company = null): array
{
    $company = $company ?? (function_exists('current_company') ? current_company() : null);
    return parse_document_line_column_entries($company['line_columns'] ?? '');
}

function company_document_line_columns(?array $company = null): array
{
    return array_column(company_line_column_entries($company), 'key');
}

/** Custom (non-builtin) text columns configured for document tables. */
function company_custom_line_columns(?array $company = null): array
{
    return array_values(array_filter(
        company_line_column_entries($company),
        static fn (array $e) => empty($e['builtin'])
    ));
}

function company_line_column_label(string $key, ?array $company = null): string
{
    foreach (company_line_column_entries($company) as $e) {
        if (($e['key'] ?? '') === $key) {
            return (string) $e['label'];
        }
    }
    return document_line_column_defs()[$key] ?? $key;
}

function company_shows_line_col(string $key, ?array $company = null): bool
{
    return in_array($key, company_document_line_columns($company), true);
}

function posted_document_line_columns(): string
{
    $defs = document_line_column_defs();
    $out = [];
    $seen = [];
    $kinds = $_POST['line_col_kind'] ?? null;
    $keysIn = $_POST['line_col_key'] ?? null;
    $labelsIn = $_POST['line_col_label'] ?? null;
    if (is_array($kinds) && is_array($keysIn) && is_array($labelsIn)) {
        $n = max(count($kinds), count($keysIn), count($labelsIn));
        for ($i = 0; $i < $n; $i++) {
            $kind = (string) ($kinds[$i] ?? 'custom');
            $key = trim((string) ($keysIn[$i] ?? ''));
            $label = trim((string) ($labelsIn[$i] ?? ''));
            if ($kind === 'builtin') {
                if ($key === '' || !isset($defs[$key]) || in_array($key, $seen, true)) {
                    continue;
                }
                $seen[] = $key;
                $out[] = $key;
                continue;
            }
            if ($label === '') {
                continue;
            }
            if ($key === '' || isset($defs[$key]) || in_array($key, $seen, true)) {
                $key = line_custom_column_key($label, $seen);
            } else {
                $key = substr(preg_replace('/[^a-z0-9_]/', '', strtolower($key)) ?? '', 0, 40);
                if ($key === '' || in_array($key, $seen, true) || isset($defs[$key])) {
                    $key = line_custom_column_key($label, $seen);
                }
            }
            $seen[] = $key;
            $out[] = ['key' => $key, 'label' => mb_substr($label, 0, 40)];
        }
    } else {
        // Legacy checkbox + trailing custom labels.
        $posted = $_POST['line_columns'] ?? null;
        if (is_array($posted)) {
            foreach ($posted as $key) {
                $key = (string) $key;
                if (isset($defs[$key]) && !in_array($key, $seen, true)) {
                    $seen[] = $key;
                    $out[] = $key;
                }
            }
        }
        foreach ((array) ($_POST['line_custom_label'] ?? []) as $label) {
            $label = trim((string) $label);
            if ($label === '') {
                continue;
            }
            $key = line_custom_column_key($label, $seen);
            $seen[] = $key;
            $out[] = ['key' => $key, 'label' => mb_substr($label, 0, 40)];
        }
    }
    if (!$out) {
        $out = default_document_line_columns();
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE) ?: '[]';
}

function render_line_col_order_row(array $entry): void
{
    $builtin = !empty($entry['builtin']);
    $key = (string) ($entry['key'] ?? '');
    $label = (string) ($entry['label'] ?? $key);
    ?>
    <div class="to-order-row" data-to-order-row data-to-kind="<?= $builtin ? 'core' : 'extra' ?>"<?= $builtin ? ' data-line-col-key="' . h($key) . '"' : '' ?>>
      <div class="to-order-move">
        <button class="btn ghost sm to-order-btn" type="button" data-to-move="-1" aria-label="Move up"><?= icon('chevron-up', 16) ?></button>
        <button class="btn ghost sm to-order-btn" type="button" data-to-move="1" aria-label="Move down"><?= icon('chevron-down', 16) ?></button>
      </div>
      <input type="hidden" name="line_col_kind[]" value="<?= $builtin ? 'builtin' : 'custom' ?>">
      <?php if ($builtin): ?>
        <input type="hidden" name="line_col_key[]" value="<?= h($key) ?>">
        <input type="hidden" name="line_col_label[]" value="<?= h($label) ?>">
        <span class="to-order-label"><?= h($label) ?></span>
        <span class="to-order-kind">Column</span>
      <?php else: ?>
        <input type="hidden" name="line_col_key[]" value="<?= h($key) ?>">
        <input name="line_col_label[]" value="<?= h($label) ?>" placeholder="e.g. Service" aria-label="Column label">
      <?php endif; ?>
      <button class="btn ghost sm to-order-remove" type="button" data-to-remove aria-label="Remove"><?= icon('x', 14) ?></button>
    </div>
    <?php
}

function render_desk_kinds_fields(?array $company = null, bool $showKindTicks = true): void
{
    $enabled = $company ? company_enabled_kinds($company) : default_enabled_kinds();
    $custom = $company ? company_custom_doc($company) : default_custom_doc();
    $fields = $custom['fields'];
    while (count($fields) < 2) {
        $fields[] = ['key' => '', 'label' => ''];
    }
    $customOn = in_array('custom', $enabled, true)
        || (function_exists('company_has_module') && company_has_module('letters', $company));
    ?>
    <fieldset class="kinds-pick" data-kinds-form>
      <?php if ($showKindTicks): ?>
      <legend>Documents this desk uses</legend>
      <p class="hint">Tick only what this company needs. Creditors is a personal ledger (separate from Expenses). Custom documents are not letters - they get their own fields.</p>
      <div class="kinds-grid">
        <?php foreach (selectable_document_kinds() as $key => $label): ?>
          <label class="kinds-opt">
            <input type="checkbox" name="enabled_kinds[]" value="<?= h($key) ?>" <?= in_array($key, $enabled, true) ? 'checked' : '' ?> <?= $key === 'custom' ? 'data-custom-kind' : '' ?>>
            <span><?= h($label) ?></span>
          </label>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <legend>Document form extras</legend>
      <p class="hint">Custom document fields and table columns. Document types are controlled by Desk modules above.</p>
      <?php endif; ?>
      <div class="custom-doc-box" data-custom-doc <?= $customOn ? '' : 'hidden' ?>>
        <h3>Custom document</h3>
        <p class="hint">A form the company fills on branded paper - job cards, work orders, certificates. Not a headed letter.</p>
        <label for="custom_doc_title">Title on the desk</label>
        <input id="custom_doc_title" name="custom_doc_title" value="<?= h($custom['title']) ?>" placeholder="Work order">
        <label class="kinds-opt" style="margin:10px 0">
          <input type="checkbox" name="custom_doc_has_body" value="1" <?= !empty($custom['has_body']) ? 'checked' : '' ?>>
          <span>Include a free-text body</span>
        </label>
        <p class="hint">Add labelled fields the company will fill on each document (job number, vehicle, site…).</p>
        <div class="custom-fields" data-custom-fields>
          <?php foreach ($fields as $i => $field): ?>
            <div class="custom-field-row">
              <input name="custom_field_label[]" value="<?= h($field['label']) ?>" placeholder="Field label">
              <input name="custom_field_key[]" value="<?= h($field['key']) ?>" placeholder="key (optional)">
            </div>
          <?php endforeach; ?>
        </div>
        <button class="btn ghost sm" type="button" data-add-custom-field><?= icon('plus', 14) ?>Add field</button>
      </div>
      <?php
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['line_col_kind']) || isset($_POST['line_columns']))) {
            $lineEntries = parse_document_line_column_entries(json_decode(posted_document_line_columns(), true));
        } elseif ($company) {
            $lineEntries = company_line_column_entries($company);
        } else {
            $lineEntries = parse_document_line_column_entries(default_document_line_columns());
        }
        $usedBuiltin = [];
        foreach ($lineEntries as $le) {
            if (!empty($le['builtin'])) {
                $usedBuiltin[] = (string) $le['key'];
            }
        }
      ?>
      <div class="client-fields-box" style="margin-top:16px">
        <h3>Columns on document tables</h3>
        <p class="hint">Choose and reorder what prints on quotations, invoices, receipts and delivery notes. Drag with the arrows - for example put Service before Amount. Sale and Stock keep their own tables.</p>
        <input type="hidden" name="line_columns_present" value="1">
        <div class="to-order-list" data-line-col-order data-to-order="line-cols">
          <?php foreach ($lineEntries as $entry): ?>
            <?php render_line_col_order_row($entry); ?>
          <?php endforeach; ?>
        </div>
        <div class="to-order-add" style="margin-top:10px">
          <label class="sr-only" for="line_add_builtin">Add a usual column</label>
          <select id="line_add_builtin" data-line-add-builtin>
            <option value="">Add usual column…</option>
            <?php foreach (document_line_column_defs() as $key => $label): ?>
              <option value="<?= h($key) ?>" <?= in_array($key, $usedBuiltin, true) ? 'disabled' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
          <button class="btn ghost sm" type="button" data-add-line-custom-field><?= icon('plus', 14) ?>Add custom column</button>
        </div>
      </div>
    </fieldset>
    <?php
}

function format_date(?string $iso): string
{
    if (!$iso) {
        return '';
    }
    $raw = trim($iso);
    $dt = DateTime::createFromFormat('Y-m-d', substr($raw, 0, 10));
    if (!$dt) {
        try {
            $dt = new DateTime($raw);
        } catch (Throwable $e) {
            return $raw;
        }
    }
    return $dt->format('j M Y');
}

/** Clock time from a datetime string (e.g. document created_at). */
function format_time(?string $iso): string
{
    if (!$iso) {
        return '';
    }
    $raw = trim($iso);
    try {
        $dt = new DateTime($raw);
    } catch (Throwable $e) {
        return '';
    }
    return $dt->format('H:i');
}

function csv_date(?string $iso): string
{
    return format_date($iso);
}

function current_company_id(): int
{
    if (!empty($GLOBALS['folio_company_override'])) {
        return (int) $GLOBALS['folio_company_override'];
    }
    return (int) ($_SESSION['company_id'] ?? 0);
}

function current_company(bool $refresh = false): ?array
{
    static $cache = [];
    $id = current_company_id();
    if ($id <= 0) {
        return null;
    }
    if ($refresh) {
        unset($cache[$id]);
    }
    if (!array_key_exists($id, $cache)) {
        $cache[$id] = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$id]);
    }
    return $cache[$id];
}

function company_timezone_identifiers(): array
{
    static $ids = null;
    if ($ids === null) {
        $ids = DateTimeZone::listIdentifiers(DateTimeZone::ALL);
    }
    return $ids;
}

/** Vellisys headquarters / Super Admin default: East Africa Time (UTC+3, no DST). */
function platform_timezone_id(): string
{
    return 'Africa/Kampala';
}

function sanitize_company_timezone(string $id): string
{
    $id = trim($id);
    if ($id !== '' && in_array($id, company_timezone_identifiers(), true)) {
        return $id;
    }
    return platform_timezone_id();
}

function company_timezone_id(?array $company = null): string
{
    $company = $company ?? current_company();
    return sanitize_company_timezone((string) ($company['timezone'] ?? ''));
}

/** Active zone for the signed-in surface: Super Admin is always EAT. */
function desk_timezone_id(): string
{
    if (($_SESSION['role'] ?? '') === 'platform') {
        return platform_timezone_id();
    }
    if (function_exists('is_platform') && is_platform() && empty($_SESSION['acting_company_id'])) {
        return platform_timezone_id();
    }
    if (current_company_id() <= 0) {
        return platform_timezone_id();
    }
    return company_timezone_id();
}

function desk_timezone_groups(): array
{
    $groups = [];
    foreach (company_timezone_identifiers() as $id) {
        $slash = strpos($id, '/');
        $region = $slash === false ? 'Other' : substr($id, 0, $slash);
        $groups[$region][] = $id;
    }
    ksort($groups);
    return $groups;
}

function company_timezone_label(string $id): string
{
    $name = str_replace('_', ' ', $id);
    try {
        $now = new DateTimeImmutable('now', new DateTimeZone($id));
        $label = 'GMT' . $now->format('P') . ' · ' . $name;
        if ($id === platform_timezone_id()) {
            $label .= ' (EAT)';
        }
        return $label;
    } catch (Throwable $e) {
        return $name;
    }
}

/** MySQL session offset for a PHP zone (EAT has no DST → +03:00). */
function timezone_mysql_offset(string $tzName): string
{
    try {
        $tz = new DateTimeZone($tzName);
        $now = new DateTimeImmutable('now', $tz);
        return $now->format('P'); // e.g. +03:00
    } catch (Throwable $e) {
        return '+03:00';
    }
}

function apply_mysql_timezone(?string $tzName = null): void
{
    $tzName = $tzName ?: desk_timezone_id();
    $offset = timezone_mysql_offset($tzName);
    try {
        if (function_exists('db')) {
            @db()->query("SET time_zone = '" . db()->real_escape_string($offset) . "'");
        }
    } catch (Throwable $e) {
        // ignore if DB not ready
    }
}

function apply_desk_timezone(): void
{
    $name = desk_timezone_id();
    try {
        date_default_timezone_set($name);
    } catch (Throwable $e) {
        date_default_timezone_set(platform_timezone_id());
        $name = platform_timezone_id();
    }
    apply_mysql_timezone($name);
}

function desk_now(): DateTimeImmutable
{
    $name = desk_timezone_id();
    try {
        $tz = new DateTimeZone($name);
    } catch (Throwable $e) {
        $tz = new DateTimeZone(platform_timezone_id());
    }
    return new DateTimeImmutable('now', $tz);
}

function is_platform(?array $user = null): bool
{
    $user = $user ?? (function_exists('current_user') ? current_user() : null);
    return ($user['role'] ?? '') === 'platform';
}

function desk_user_limit_choice_label(int $n): string
{
    return match ($n) {
        1 => '1 (admin only)',
        2 => '2 (admin + 1)',
        3 => '3 (admin + 2)',
        4 => '4 (admin + 3)',
        default => (string) $n,
    };
}

function clamp_user_limit(int $n, string|array|null $plan = null): int
{
    $max = 4;
    if ($plan !== null && function_exists('plan_user_limit_max')) {
        $max = plan_user_limit_max($plan);
    }
    return max(1, min($max, $n));
}

function company_user_limit(?array $company = null): int
{
    $company = $company ?? current_company();
    $raw = (int) ($company['user_limit'] ?? 0);
    if ($raw < 1) {
        $raw = function_exists('plan_user_limit_max') ? plan_user_limit_max($company) : 3;
    }
    return clamp_user_limit($raw, $company);
}

function company_seat_count(int $companyId): int
{
    $row = db_one("SELECT COUNT(*) AS c FROM users WHERE company_id = ? AND role <> 'platform'", 'i', [$companyId]);
    return (int) ($row['c'] ?? 0);
}

function desk_access_label(string $role, string $access = 'books'): string
{
    if ($role === 'admin' || $access === 'admin') {
        return 'Company admin';
    }
    $levels = function_exists('desk_staff_access_levels') ? desk_staff_access_levels() : [];
    return (string) ($levels[$access]['label'] ?? 'Books');
}

function create_desk_user(int $companyId, array $fields): array
{
    $company = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$companyId]);
    if (!$company) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    $name = trim((string) ($fields['name'] ?? ''));
    $email = strtolower(trim((string) ($fields['email'] ?? '')));
    $password = (string) ($fields['password'] ?? '');
    $title = mb_substr(trim((string) ($fields['job_title'] ?? '')), 0, 80);
    $access = (string) ($fields['access'] ?? 'books');
    $features = parse_user_features($fields['features'] ?? desk_feature_defaults($access === 'sales' ? 'sales' : 'books'), $access === 'sales' ? 'sales' : 'books');
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Name and a valid email are required.'];
    }
    if ($password === '') {
        $password = default_desk_password();
    }
    if (strlen($password) < 8) {
        return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
    }
    if (db_one('SELECT id FROM users WHERE email = ?', 's', [$email])) {
        return ['ok' => false, 'error' => 'That email already has a Vellisys login.'];
    }
    $limit = company_user_limit($company);
    if (company_seat_count($companyId) >= $limit) {
        return ['ok' => false, 'error' => 'This desk already has its ' . $limit . ' login' . ($limit === 1 ? '' : 's') . '.'];
    }
    $hasAdmin = db_one("SELECT id FROM users WHERE company_id = ? AND role = 'admin'", 'i', [$companyId]);
    if (!$hasAdmin) {
        $role = 'admin';
        $access = 'admin';
        if ($title === '') {
            $title = 'Administrator';
        }
    } else {
        $role = 'member';
        if ($access !== 'sales') {
            $access = 'books';
        }
        $features = parse_user_features($fields['features'] ?? $features, $access);
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $branchId = null;
    if (company_branches_enabled($company)) {
        $branchId = normalize_branch_id($fields['branch_id'] ?? null, $companyId);
    }
    $featJson = json_encode($features, JSON_UNESCAPED_UNICODE);
    db_exec(
        'INSERT INTO users (name, job_title, email, password_hash, role, access, features, company_id, branch_id) VALUES (?,?,?,?,?,?,?,?,?)',
        'sssssssii',
        [$name, $title, $email, $hash, $role, $access, $featJson, $companyId, $branchId]
    );
    return ['ok' => true, 'email' => $email, 'password' => $password, 'role' => $role];
}

function company_admin_count(int $companyId, ?int $exceptUserId = null): int
{
    if ($exceptUserId) {
        $row = db_one("SELECT COUNT(*) AS c FROM users WHERE company_id = ? AND role = 'admin' AND id <> ?", 'ii', [$companyId, $exceptUserId]);
    } else {
        $row = db_one("SELECT COUNT(*) AS c FROM users WHERE company_id = ? AND role = 'admin'", 'i', [$companyId]);
    }
    return (int) ($row['c'] ?? 0);
}

function load_desk_user(int $companyId, int $userId): ?array
{
    if ($companyId < 1 || $userId < 1) {
        return null;
    }
    return db_one('SELECT * FROM users WHERE id = ? AND company_id = ?', 'ii', [$userId, $companyId]);
}

function update_desk_user(int $companyId, int $userId, array $fields): array
{
    $member = load_desk_user($companyId, $userId);
    if (!$member) {
        return ['ok' => false, 'error' => 'That user is not on this desk.'];
    }
    $name = trim((string) ($fields['name'] ?? $member['name']));
    $email = strtolower(trim((string) ($fields['email'] ?? $member['email'])));
    $title = mb_substr(trim((string) ($fields['job_title'] ?? ($member['job_title'] ?? ''))), 0, 80);
    $password = (string) ($fields['password'] ?? '');
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Name and a valid email are required.'];
    }
    $taken = db_one('SELECT id FROM users WHERE email = ? AND id <> ?', 'si', [$email, $userId]);
    if ($taken) {
        return ['ok' => false, 'error' => 'That email already has a Vellisys login.'];
    }
    $isAdmin = ($member['role'] ?? '') === 'admin';
    $access = $isAdmin ? 'admin' : (((string) ($fields['access'] ?? $member['access'] ?? 'books')) === 'sales' ? 'sales' : 'books');
    $features = $isAdmin
        ? parse_user_features(array_keys(desk_feature_catalog()), 'books')
        : parse_user_features($fields['features'] ?? ($member['features'] ?? []), $access);
    $branchId = $member['branch_id'] ?? null;
    $company = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$companyId]);
    if ($company && company_branches_enabled($company) && array_key_exists('branch_id', $fields)) {
        $branchId = normalize_branch_id($fields['branch_id'] ?? null, $companyId);
    }
    $featJson = json_encode($features, JSON_UNESCAPED_UNICODE);
    if ($password !== '') {
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
        }
        db_exec(
            'UPDATE users SET name=?, job_title=?, email=?, password_hash=?, access=?, features=?, branch_id=? WHERE id=? AND company_id=?',
            'ssssssiii',
            [$name, $title, $email, password_hash($password, PASSWORD_DEFAULT), $access, $featJson, $branchId, $userId, $companyId]
        );
    } else {
        db_exec(
            'UPDATE users SET name=?, job_title=?, email=?, access=?, features=?, branch_id=? WHERE id=? AND company_id=?',
            'sssssiii',
            [$name, $title, $email, $access, $featJson, $branchId, $userId, $companyId]
        );
    }
    return ['ok' => true, 'email' => $email];
}

function reset_desk_user_password(int $companyId, int $userId, string $password = ''): array
{
    $member = load_desk_user($companyId, $userId);
    if (!$member) {
        return ['ok' => false, 'error' => 'That user is not on this desk.'];
    }
    if ($password === '') {
        $password = generate_desk_password();
    }
    if (strlen($password) < 8) {
        return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
    }
    db_exec('UPDATE users SET password_hash = ? WHERE id = ? AND company_id = ?', 'sii', [password_hash($password, PASSWORD_DEFAULT), $userId, $companyId]);
    return ['ok' => true, 'email' => (string) $member['email'], 'password' => $password];
}

function set_desk_user_suspended(int $companyId, int $userId, bool $suspended): array
{
    $member = load_desk_user($companyId, $userId);
    if (!$member) {
        return ['ok' => false, 'error' => 'That user is not on this desk.'];
    }
    if ($suspended && ($member['role'] ?? '') === 'admin' && company_admin_count($companyId, $userId) < 1) {
        return ['ok' => false, 'error' => 'You cannot suspend the last company admin.'];
    }
    $status = $suspended ? 'suspended' : 'live';
    db_exec('UPDATE users SET status = ? WHERE id = ? AND company_id = ?', 'sii', [$status, $userId, $companyId]);
    return ['ok' => true, 'email' => (string) $member['email'], 'status' => $status];
}

function delete_desk_user(int $companyId, int $userId, ?int $actorId = null): array
{
    $member = load_desk_user($companyId, $userId);
    if (!$member) {
        return ['ok' => false, 'error' => 'That user is not on this desk.'];
    }
    if ($actorId && $actorId === $userId) {
        return ['ok' => false, 'error' => 'You cannot delete your own login.'];
    }
    if (($member['role'] ?? '') === 'admin' && company_admin_count($companyId, $userId) < 1) {
        return ['ok' => false, 'error' => 'You cannot delete the last company admin.'];
    }
    db_exec('DELETE FROM users WHERE id = ? AND company_id = ?', 'ii', [$userId, $companyId]);
    return ['ok' => true, 'email' => (string) $member['email']];
}

function generate_desk_password(): string
{
    return 'Vs-' . substr(bin2hex(random_bytes(6)), 0, 10);
}

/** True when an SVG holds nothing that can run script or pull in other documents. */
function svg_markup_is_safe(string $raw): bool
{
    if ($raw === '' || !preg_match('/<svg[\s>]/i', $raw)) {
        return false;
    }
    return !preg_match(
        '/<\s*(script|foreignObject|iframe|embed|object|link|meta|audio|video)\b|<!ENTITY|<!DOCTYPE[^>]*\[|javascript\s*:|vbscript\s*:|data\s*:\s*text\/html|[\s"\'\/]on[a-z]+\s*=|@import|expression\s*\(/i',
        $raw
    );
}

/** Error text for an unsafe or fake logo upload, or null when the temp file is a real picture. */
function uploaded_logo_problem(string $tmp, string $ext): ?string
{
    $ext = strtolower($ext);
    if ($ext === 'svg') {
        return svg_markup_is_safe((string) @file_get_contents($tmp, false, null, 0, 2_000_000)) ? null : 'That SVG is not a safe logo file.';
    }
    return @getimagesize($tmp) ? null : 'That file is not a picture.';
}

function store_company_logo_upload(int $companyId, string $field = 'logo'): array
{
    $err = (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE || empty($_FILES[$field]['tmp_name'])) {
        return ['ok' => true, 'path' => ''];
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES[$field]['tmp_name']) || (int) ($_FILES[$field]['size'] ?? 0) < 32) {
        return ['ok' => true, 'path' => ''];
    }
    $ext = strtolower(pathinfo((string) ($_FILES[$field]['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp'], true)) {
        return ['ok' => false, 'error' => 'Logo must be PNG, JPG, SVG, GIF or WebP.'];
    }
    if ((int) ($_FILES[$field]['size'] ?? 0) > 2_000_000) {
        return ['ok' => false, 'error' => 'Logo must be under 2 MB.'];
    }
    if ($problem = uploaded_logo_problem((string) $_FILES[$field]['tmp_name'], $ext)) {
        return ['ok' => false, 'error' => $problem];
    }
    $dir = ROOT_PATH . '/uploads/logos';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not save the logo file.'];
    }
    $fname = 'logo-' . $companyId . '-' . date('YmdHis') . '.' . $ext;
    if (!move_uploaded_file($_FILES[$field]['tmp_name'], $dir . '/' . $fname)) {
        return ['ok' => false, 'error' => 'Could not save the logo file.'];
    }
    $rel = 'uploads/logos/' . $fname;
    persist_branding_asset($companyId, 'logo', $rel);
    return ['ok' => true, 'path' => $rel];
}

function branding_take_logo_upload(int $companyId, string $field = 'logo'): array
{
    return store_company_logo_upload($companyId, $field);
}

function branding_asset_mime(string $rel): string
{
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    return match ($ext) {
        'png' => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
        default => 'application/octet-stream',
    };
}

function persist_branding_asset(int $companyId, string $kind, string $rel): void
{
    if ($companyId < 1 || !in_array($kind, ['logo', 'signature'], true)) {
        return;
    }
    $rel = ltrim($rel, '/');
    $full = ROOT_PATH . '/' . $rel;
    if ($rel === '' || !is_file($full)) {
        return;
    }
    $bin = (string) file_get_contents($full);
    if ($bin === '') {
        return;
    }
    $mime = branding_asset_mime($rel);
    try {
        $row = db_one('SELECT company_id FROM branding_assets WHERE company_id = ? AND kind = ?', 'is', [$companyId, $kind]);
        if ($row) {
            db_exec(
                'UPDATE branding_assets SET mime=?, path=?, bin=? WHERE company_id=? AND kind=?',
                'sssis',
                [$mime, $rel, $bin, $companyId, $kind]
            );
            return;
        }
        db_exec(
            'INSERT INTO branding_assets (company_id, kind, mime, path, bin) VALUES (?,?,?,?,?)',
            'issss',
            [$companyId, $kind, $mime, $rel, $bin]
        );
    } catch (Throwable $e) {
        error_log('Vellisys branding asset: ' . $e->getMessage());
    }
}

function branding_asset_stored(int $companyId, string $kind): bool
{
    if ($companyId < 1) {
        return false;
    }
    $row = db_one('SELECT company_id FROM branding_assets WHERE company_id = ? AND kind = ?', 'is', [$companyId, $kind]);
    return (bool) $row;
}

function branding_asset_row(int $companyId, string $kind): ?array
{
    if ($companyId < 1 || !in_array($kind, ['logo', 'signature'], true)) {
        return null;
    }
    return db_one('SELECT mime, path, bin FROM branding_assets WHERE company_id = ? AND kind = ?', 'is', [$companyId, $kind]);
}

function restore_branding_asset_file(int $companyId, string $kind, string $fallbackRel = ''): string
{
    $asset = branding_asset_row($companyId, $kind);
    if (!$asset || !is_string($asset['bin'] ?? null) || $asset['bin'] === '') {
        return '';
    }
    $rel = ltrim((string) ($asset['path'] ?: $fallbackRel), '/');
    if ($rel === '' || str_contains($rel, '..')) {
        $folder = $kind === 'logo' ? 'logos' : 'signatures';
        $rel = 'uploads/' . $folder . '/' . $kind . '-' . $companyId . '-restored.png';
    }
    $full = ROOT_PATH . '/' . $rel;
    $dir = dirname($full);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return '';
    }
    if (@file_put_contents($full, $asset['bin']) === false) {
        return '';
    }
    return $rel;
}

function hydrate_branding_files(array &$row): void
{
    $cid = (int) ($row['company_id'] ?? 0);
    if ($cid < 1) {
        return;
    }
    $map = ['logo' => 'logo_path', 'signature' => 'signature_path'];
    foreach ($map as $kind => $col) {
        $rel = ltrim((string) ($row[$col] ?? ''), '/');
        if ($rel !== '' && is_file(ROOT_PATH . '/' . $rel)) {
            if (str_starts_with($rel, 'uploads/') && !branding_asset_stored($cid, $kind)) {
                persist_branding_asset($cid, $kind, $rel);
            }
            continue;
        }
        $restored = restore_branding_asset_file($cid, $kind, $rel);
        if ($restored === '') {
            continue;
        }
        if ($restored !== $rel) {
            db_exec('UPDATE branding SET `' . $col . '` = ? WHERE company_id = ?', 'si', [$restored, $cid]);
        }
        $row[$col] = $restored;
    }
}

function clear_branding_asset(int $companyId, string $kind): void
{
    if ($companyId < 1 || !in_array($kind, ['logo', 'signature'], true)) {
        return;
    }
    db_exec('DELETE FROM branding_assets WHERE company_id = ? AND kind = ?', 'is', [$companyId, $kind]);
}

function platform_create_company(?int $signupId = null): array
{
    $name = post('name');
    $userName = post('user_name');
    $userEmail = strtolower(post('user_email'));
    // Document contact email (printed on sheets) - separate from the desk login email.
    $docEmail = strtolower(trim(post('doc_email') !== '' ? post('doc_email') : post('email')));
    $password = post('user_password');
    $generated = false;
    if ($password === '') {
        $password = generate_desk_password();
        $generated = true;
    }
    $kindsPosted = $_POST['enabled_kinds'] ?? [];
    $status = post('status') ?: 'onboarding';
    if (!in_array($status, ['onboarding', 'live'], true)) {
        $status = 'onboarding';
    }
    if ($name === '' || $userName === '' || !filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Company name, desk admin and a valid sign-in email are required.'];
    }
    if (strlen($password) < 8) {
        return ['ok' => false, 'error' => 'Password must be at least 8 characters, or leave it blank to generate one.'];
    }
    if (db_one('SELECT id FROM users WHERE email = ?', 's', [$userEmail])) {
        return ['ok' => false, 'error' => 'That email already has a Vellisys login.'];
    }
    if ($docEmail !== '' && !filter_var($docEmail, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'The email on documents must be a valid email, or leave it blank.'];
    }
    if (!is_array($kindsPosted) || $kindsPosted === []) {
        return ['ok' => false, 'error' => 'Select at least one document type this company will use.'];
    }
    if (!empty($_FILES['logo']['tmp_name']) && is_uploaded_file($_FILES['logo']['tmp_name'])) {
        $ext = strtolower(pathinfo((string) ($_FILES['logo']['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp'], true)) {
            return ['ok' => false, 'error' => 'Logo must be PNG, JPG, SVG, GIF or WebP.'];
        }
        if ((int) ($_FILES['logo']['size'] ?? 0) > 2_000_000) {
            return ['ok' => false, 'error' => 'Logo must be under 2 MB.'];
        }
        if ($problem = uploaded_logo_problem((string) $_FILES['logo']['tmp_name'], $ext)) {
            return ['ok' => false, 'error' => $problem];
        }
    }

    $currency = posted_currency('currency', 'USD');
    $color = parse_hex_color(post('brand_color'), '#1E4EFF');
    $accent = parse_hex_color(post('brand_accent'), '#C6A15B');
    $deep = hex_shade($color, 0.52);
    $prefix = strtoupper(post('prefix') ?: prefix_from_name($name));
    $plan = normalize_company_plan(post('plan') ?: 'sme');
    $limit = clamp_user_limit((int) post('user_limit') ?: plan_user_limit_max($plan), $plan);
    $accountName = post('account_name') ?: $name;
    $paymentNote = post('payment_note') ?: ('Make payment to ' . $name . '.');
    $comments = post('invoice_comments') ?: "1. Payment is due by the date shown above.\n2. Quote the invoice number on the transfer.";
    $receiptComments = post('receipt_comments') ?: 'Payments made are not refundable.';

    $plannerOn = planner_resolve_enabled($plan, !empty($_POST['planner_enabled']), null);
    $pnlOn = pnl_resolve_enabled($plan, !empty($_POST['pnl_enabled']), null);
    $cid = db_exec(
        'INSERT INTO companies (name, status, plan, notes, enabled_kinds, custom_doc, user_limit, planner_enabled, pnl_enabled) VALUES (?,?,?,?,?,?,?,?,?)',
        'ssssssiii',
        [$name, $status, $plan, post('notes') ?: null, posted_enabled_kinds(), posted_custom_doc(), $limit, $plannerOn, $pnlOn]
    );
    $natureForBrand = '';
    if (function_exists('posted_client_fields')) {
        $cfg = posted_client_fields();
        $natureForBrand = sanitize_nature_of_business(post('nature_of_business'));
        db_exec(
            'UPDATE companies SET nature_of_business=?, client_audience=?, client_fields=?, line_columns=? WHERE id=?',
            'ssssi',
            [$natureForBrand, $cfg['audience'], json_encode($cfg, JSON_UNESCAPED_UNICODE) ?: '{}', posted_document_line_columns(), $cid]
        );
    }
    db_exec('UPDATE companies SET stock_enabled = ? WHERE id = ?', 'ii', [!empty($_POST['stock_enabled']) ? 1 : 0, $cid]);
    try {
        db_exec('UPDATE companies SET till_day_enabled = ? WHERE id = ?', 'ii', [!empty($_POST['stock_enabled']) && !empty($_POST['till_day_enabled']) ? 1 : 0, $cid]);
    } catch (Throwable $e) {
        // till_day_enabled is added by migrate
    }

    $hasPaidTerm = false;
    $term = parse_paid_term(post('paid_term'));
    $unit = normalize_paid_unit(post('paid_unit'));
    $term = clamp_paid_term($term, $unit);
    if ($term > 0) {
        $from = post('paid_from');
        if ($from === '' || !DateTime::createFromFormat('Y-m-d', $from)) {
            $from = date('Y-m-d');
        }
        $feeAmount = money_parse(post('fee_amount'));
        $paidRaw = str_replace([',', ' '], '', post('fee_paid'));
        $feePaid = $paidRaw === '' ? $feeAmount : money_parse($paidRaw);
        $feeCurrency = posted_currency('fee_currency', $currency);
        $expires = function_exists('compute_fee_expiry_date')
            ? compute_fee_expiry_date($from, $term, $unit, $feeAmount, $feePaid)
            : compute_expiry_date($from, $term, $unit);
        if ($expires) {
            db_exec(
                'UPDATE companies SET paid_term=?, paid_unit=?, paid_from=?, expires_at=?, fee_amount=?, fee_paid=?, fee_currency=? WHERE id=?',
                'dsssddsi',
                [$term, $unit, $from, $expires, $feeAmount, $feePaid, $feeCurrency, $cid]
            );
            $hasPaidTerm = true;
            if ($feePaid > 0.009 && function_exists('sync_company_fee_ledger')) {
                sync_company_fee_ledger($cid, $feePaid, $feeCurrency, 'Paid term for ' . $name);
            }
        }
    }

    $createTagline = trim((string) post('tagline'));
    db_exec(
        'INSERT INTO branding (company_id, name, tagline, tin, vat_no, address, city, phone, email, website, bank_name, account_name, account_number, brand_color, brand_accent, brand_deep, logo_path, prefix, payment_note, invoice_comments, receipt_comments, plan, currency)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        'issssssssssssssssssssss',
        [
            $cid,
            $name,
            $createTagline,
            post('tin'),
            post('vat_no'),
            post('address'),
            post('city'),
            post('phone'),
            $docEmail,
            post('website'),
            post('bank_name'),
            $accountName,
            post('account_number'),
            $color,
            $accent,
            $deep,
            '',
            $prefix,
            $paymentNote,
            $comments,
            $receiptComments,
            'sme',
            $currency,
        ]
    );

    $logo = store_company_logo_upload($cid);
    if (!empty($logo['path'])) {
        db_exec('UPDATE branding SET logo_path=? WHERE company_id=?', 'si', [$logo['path'], $cid]);
    } elseif (empty($logo['ok'])) {
        return ['ok' => false, 'error' => (string) ($logo['error'] ?? 'Could not save the logo.'), 'id' => $cid];
    }

    $made = create_desk_user($cid, [
        'name' => $userName,
        'email' => $userEmail,
        'password' => $password,
        'job_title' => post('user_title') ?: 'Administrator',
        'access' => 'admin',
    ]);
    if (empty($made['ok'])) {
        return ['ok' => false, 'error' => (string) ($made['error'] ?? 'Could not create the desk login.'), 'id' => $cid];
    }

    if ($signupId) {
        db_exec("UPDATE signups SET status = 'onboarded', company_id = ? WHERE id = ?", 'ii', [$cid, $signupId]);
    }

    company_mark_onboard_step($cid, 'desk_login');
    if ($hasPaidTerm) {
        company_mark_onboard_step($cid, 'paid_term');
    }
    if ($status === 'live') {
        company_mark_onboard_step($cid, 'desk_live');
    }

    return [
        'ok' => true,
        'id' => $cid,
        'name' => $name,
        'email' => $userEmail,
        'password' => $made['password'] ?? $password,
        'generated' => $generated,
        'status' => $status,
        'send_welcome' => post('send_welcome') !== '',
        'send_receipt' => post('send_receipt') !== '',
        'has_paid_term' => $hasPaidTerm,
    ];
}

function letter_template_defaults(): array
{
    return [
        'demand' => [
            'title' => 'Demand for payment',
            'heading' => 'DEMAND FOR PAYMENT',
            'subject' => 'Demand for payment',
            'body' => "Dear Sir / Madam,\n\nWe write in respect of amounts that remain unpaid on your account with {company}. Kindly settle the balance within seven (7) days of this note.\n\nIf payment has already been made, please send the reference so we may update our books.\n\nYours faithfully,\nAccounts\n{company}",
        ],
        'covering' => [
            'title' => 'Covering note',
            'heading' => 'COVERING NOTE',
            'subject' => 'Documents enclosed',
            'body' => "Dear Sir / Madam,\n\nPlease find enclosed the documents listed below. Kindly acknowledge receipt.\n\nYours faithfully,\nAccounts\n{company}",
        ],
        'appointment' => [
            'title' => 'Appointment',
            'heading' => 'APPOINTMENT',
            'subject' => 'Confirmation of appointment',
            'body' => "Dear Sir / Madam,\n\nThis confirms our appointment as agreed. Please let us know if the date or time needs to change.\n\nYours faithfully,\nAccounts\n{company}",
        ],
        'credit' => [
            'title' => 'Credit and goodwill',
            'heading' => 'CREDIT NOTE',
            'subject' => 'Credit on your account',
            'body' => "Dear Sir / Madam,\n\nWe have credited your account as a gesture of goodwill / in correction of the items discussed. The credit will appear on your next statement.\n\nYours faithfully,\nAccounts\n{company}",
        ],
        'notice' => [
            'title' => 'Overdue notice',
            'heading' => 'OVERDUE NOTICE',
            'subject' => 'Account overdue',
            'body' => "Dear Sir / Madam,\n\nYour account with {company} is now overdue. Please arrange payment at once to avoid interruption of supply.\n\nYours faithfully,\nAccounts\n{company}",
        ],
    ];
}

function apply_template_vars(array $tpl): array
{
    $company = (string) (branding()['name'] ?? 'the company');
    foreach (['title', 'heading', 'subject', 'body'] as $field) {
        $tpl[$field] = str_replace('{company}', $company, (string) ($tpl[$field] ?? ''));
    }
    return $tpl;
}

function letter_templates(bool $raw = false): array
{
    $templates = letter_template_defaults();
    $saved = json_decode((string) (branding()['letter_templates'] ?? ''), true);
    if (is_array($saved)) {
        foreach ($saved as $key => $tpl) {
            if (!is_array($tpl)) {
                continue;
            }
            $key = preg_replace('/[^a-z0-9_]+/', '', strtolower((string) $key)) ?: '';
            if ($key === '') {
                continue;
            }
            $base = $templates[$key] ?? ['title' => '', 'heading' => '', 'subject' => '', 'body' => ''];
            foreach (['title', 'heading', 'subject', 'body'] as $field) {
                if (isset($tpl[$field])) {
                    $base[$field] = (string) $tpl[$field];
                }
            }
            if (trim($base['title']) === '') {
                unset($templates[$key]);
                continue;
            }
            if ($base['heading'] === '') {
                $base['heading'] = strtoupper($base['title']);
            }
            if ($base['subject'] === '') {
                $base['subject'] = $base['title'];
            }
            $templates[$key] = $base;
        }
    }
    if ($raw) {
        return $templates;
    }
    return array_map('apply_template_vars', $templates);
}

function encode_letter_templates(?array $posted): string
{
    $out = [];
    foreach ($posted ?? [] as $key => $tpl) {
        if (!is_array($tpl)) {
            continue;
        }
        $title = trim((string) ($tpl['title'] ?? ''));
        if ($title === '') {
            continue;
        }
        $key = preg_replace('/[^a-z0-9_]+/', '', strtolower((string) $key)) ?: 'note';
        if (isset($out[$key])) {
            $key .= '_' . substr(bin2hex(random_bytes(2)), 0, 4);
        }
        $heading = trim((string) ($tpl['heading'] ?? ''));
        $subject = trim((string) ($tpl['subject'] ?? ''));
        $out[$key] = [
            'title' => $title,
            'heading' => $heading !== '' ? $heading : strtoupper($title),
            'subject' => $subject !== '' ? $subject : $title,
            'body' => (string) ($tpl['body'] ?? ''),
        ];
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
}

function letter_heading(array $doc): string
{
    return '';
}

function company_signature_path(?array $brand = null): string
{
    $brand = $brand ?? branding();
    $rel = ltrim((string) ($brand['signature_path'] ?? ''), '/');
    if ($rel !== '' && is_file(ROOT_PATH . '/' . $rel)) {
        return $rel;
    }
    $cid = (int) ($brand['company_id'] ?? current_company_id());
    $restored = $cid > 0 ? restore_branding_asset_file($cid, 'signature', $rel) : '';
    if ($restored !== '' && is_file(ROOT_PATH . '/' . $restored)) {
        return $restored;
    }
    return '';
}

function company_signature_url(?array $brand = null): string
{
    $brand = $brand ?? branding();
    $rel = company_signature_path($brand);
    if ($rel !== '' && is_file(ROOT_PATH . '/' . $rel)) {
        return url($rel) . '?v=' . filemtime(ROOT_PATH . '/' . $rel);
    }
    $cid = (int) ($brand['company_id'] ?? current_company_id());
    if ($cid > 0 && branding_asset_stored($cid, 'signature')) {
        return url('brand_asset.php?k=signature&c=' . $cid);
    }
    return '';
}

/**
 * Pure-black ink stamp of the company logo for thermal printers.
 * CSS filters on color logos often print as a solid black rectangle on rolls -
 * this thresholds to black-on-white (inverting dark backgrounds first).
 */
function company_logo_ink_url(?array $brand = null): string
{
    $brand = $brand ?? branding();
    $srcRel = ltrim((string) ($brand['logo_path'] ?? ''), '/');
    if ($srcRel !== '' && brand_logo_path_is_ofagros_seed($srcRel) && !brand_is_ofagros_company($brand)) {
        $srcRel = '';
    }
    $cid = (int) ($brand['company_id'] ?? (function_exists('current_company_id') ? current_company_id() : 0));
    $srcFull = '';
    $fallbackDoc = static function () use ($brand): string {
        return function_exists('document_logo_url') ? document_logo_url($brand) : logo_url($brand);
    };
    if ($srcRel !== '' && is_file(ROOT_PATH . '/' . $srcRel)) {
        $srcFull = ROOT_PATH . '/' . $srcRel;
    } elseif ($cid > 0 && function_exists('branding_asset_row')) {
        $asset = branding_asset_row($cid, 'logo');
        $bin = is_string($asset['bin'] ?? null) ? (string) $asset['bin'] : '';
        if ($bin !== '' && function_exists('logo_thermal_ink_bin')) {
            $inkRel = 'uploads/logos/logo-' . $cid . '-ink.png';
            $inkFull = ROOT_PATH . '/' . $inkRel;
            $ink = logo_thermal_ink_bin($bin);
            if ($ink !== '' && strlen($ink) >= 40) {
                $dir = dirname($inkFull);
                if ((is_dir($dir) || @mkdir($dir, 0775, true) || is_dir($dir)) && @file_put_contents($inkFull, $ink) !== false) {
                    return url($inkRel) . '?v=' . filemtime($inkFull);
                }
            }
        }
        // No uploaded logo - ink the initials plate so thermal sheets still show a mark.
        return company_initials_logo_ink_url($brand) ?: $fallbackDoc();
    }
    if ($srcFull === '') {
        return company_initials_logo_ink_url($brand) ?: $fallbackDoc();
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        return $fallbackDoc();
    }
    $inkRel = 'uploads/logos/logo-' . max(0, $cid) . '-ink.png';
    $inkFull = ROOT_PATH . '/' . $inkRel;
    $srcMtime = (int) filemtime($srcFull);
    if (!is_file($inkFull) || filemtime($inkFull) < $srcMtime || filesize($inkFull) < 40) {
        $bin = (string) file_get_contents($srcFull);
        $ink = logo_thermal_ink_bin($bin);
        if ($ink === '' || strlen($ink) < 40) {
            return $fallbackDoc();
        }
        $dir = dirname($inkFull);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return $fallbackDoc();
        }
        if (@file_put_contents($inkFull, $ink) === false) {
            return $fallbackDoc();
        }
    }
    return url($inkRel) . '?v=' . filemtime($inkFull);
}

/** Black-on-white initials mark for thermal printers when no company logo is set. */
function company_initials_logo_ink_url(?array $brand = null): string
{
    $brand = $brand ?? branding();
    if (!function_exists('company_initials_logo_bin') || !function_exists('logo_thermal_ink_bin')) {
        return '';
    }
    $cid = (int) ($brand['company_id'] ?? (function_exists('current_company_id') ? current_company_id() : 0));
    $initials = brand_initials($brand, 'C');
    $palette = brand_palette($brand);
    $primary = (string) ($palette['primary'] ?? '#1E4EFF');
    $deep = (string) ($palette['deep'] ?? '#08143A');
    $name = trim((string) ($brand['name'] ?? ''));
    $stamp = substr(sha1($cid . '|' . $initials . '|' . $primary . '|' . $deep . '|' . $name . '|ink'), 0, 10);
    $inkRel = 'uploads/logos/logo-' . max(0, $cid) . '-mark-ink-' . $stamp . '.png';
    $inkFull = ROOT_PATH . '/' . $inkRel;
    if (is_file($inkFull) && filesize($inkFull) >= 40) {
        return url($inkRel) . '?v=' . filemtime($inkFull);
    }
    $png = company_initials_logo_bin($initials, $primary, $deep);
    if ($png === '') {
        return '';
    }
    $ink = logo_thermal_ink_bin($png);
    if ($ink === '' || strlen($ink) < 40) {
        // Colour plate still prints better than a blank header.
        return company_initials_logo_url($brand);
    }
    $dir = dirname($inkFull);
    if (is_dir($dir)) {
        foreach (glob($dir . '/logo-' . max(0, $cid) . '-mark-ink-*.png') ?: [] as $old) {
            if (is_file($old) && realpath($old) !== realpath($inkFull)) {
                @unlink($old);
            }
        }
    }
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return company_initials_logo_url($brand);
    }
    if (@file_put_contents($inkFull, $ink) === false) {
        return company_initials_logo_url($brand);
    }
    return url($inkRel) . '?v=' . filemtime($inkFull);
}

/**
 * Threshold a logo to solid black on white for thermal heads.
 * Dark-background logos (white wordmark on navy, etc.) are inverted first
 * so they do not print as a filled black rectangle.
 */
function logo_thermal_ink_bin(string $bin): string
{
    if ($bin === '' || !function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        return '';
    }
    $src = @imagecreatefromstring($bin);
    if (!$src) {
        return '';
    }
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w < 2 || $h < 2) {
        imagedestroy($src);
        return '';
    }

    // Cap working size so huge uploads stay fast on print.
    $maxSide = 640;
    $scale = 1.0;
    if ($w > $maxSide || $h > $maxSide) {
        $scale = $maxSide / max($w, $h);
    }
    $nw = max(2, (int) round($w * $scale));
    $nh = max(2, (int) round($h * $scale));
    $work = imagecreatetruecolor($nw, $nh);
    if ($work === false) {
        imagedestroy($src);
        return '';
    }
    $white = imagecolorallocate($work, 255, 255, 255);
    imagefilledrectangle($work, 0, 0, $nw, $nh, $white);
    imagealphablending($work, true);
    imagesavealpha($work, false);
    imagecopyresampled($work, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($src);

    // Sample border luma - dark borders usually mean a filled logo plate.
    $borderSum = 0.0;
    $borderN = 0;
    for ($x = 0; $x < $nw; $x++) {
        foreach ([0, $nh - 1] as $y) {
            $rgba = imagecolorat($work, $x, $y);
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            $borderSum += 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
            $borderN++;
        }
    }
    for ($y = 1; $y < $nh - 1; $y++) {
        foreach ([0, $nw - 1] as $x) {
            $rgba = imagecolorat($work, $x, $y);
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            $borderSum += 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
            $borderN++;
        }
    }
    $borderAvg = $borderN > 0 ? ($borderSum / $borderN) : 255.0;
    $invert = $borderAvg < 140.0;

    $ink = [];
    for ($y = 0; $y < $nh; $y++) {
        $ink[$y] = [];
        for ($x = 0; $x < $nw; $x++) {
            $rgba = imagecolorat($work, $x, $y);
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            $luma = 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
            if ($invert) {
                $luma = 255.0 - $luma;
            }
            // Keep logo marks; drop near-white background.
            $ink[$y][$x] = $luma < 200 ? 1 : 0;
        }
    }
    imagedestroy($work);

    // One light dilate so thin logo strokes survive 203dpi thermal heads.
    $next = $ink;
    for ($y = 0; $y < $nh; $y++) {
        for ($x = 0; $x < $nw; $x++) {
            if ($ink[$y][$x]) {
                continue;
            }
            for ($dy = -1; $dy <= 1; $dy++) {
                for ($dx = -1; $dx <= 1; $dx++) {
                    $yy = $y + $dy;
                    $xx = $x + $dx;
                    if ($yy < 0 || $xx < 0 || $yy >= $nh || $xx >= $nw) {
                        continue;
                    }
                    if ($ink[$yy][$xx]) {
                        $next[$y][$x] = 1;
                        break 2;
                    }
                }
            }
        }
    }
    $ink = $next;

    $out = imagecreatetruecolor($nw, $nh);
    if ($out === false) {
        return '';
    }
    $whiteOut = imagecolorallocate($out, 255, 255, 255);
    $blackOut = imagecolorallocate($out, 0, 0, 0);
    imagefilledrectangle($out, 0, 0, $nw, $nh, $whiteOut);
    for ($y = 0; $y < $nh; $y++) {
        for ($x = 0; $x < $nw; $x++) {
            if ($ink[$y][$x]) {
                imagesetpixel($out, $x, $y, $blackOut);
            }
        }
    }
    ob_start();
    imagepng($out, null, 6);
    $png = (string) ob_get_clean();
    imagedestroy($out);
    return strlen($png) >= 40 ? $png : '';
}

/**
 * Pure-black ink stamp of the company signature for thermal printers.
 * Gray / anti-aliased strokes dither into faint dots on 80mm rolls - this thresholds
 * and thickens the mark so it lays solid black.
 */
function company_signature_ink_url(?array $brand = null): string
{
    $brand = $brand ?? branding();
    $srcRel = company_signature_path($brand);
    if ($srcRel === '' || !is_file(ROOT_PATH . '/' . $srcRel)) {
        return company_signature_url($brand);
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        return company_signature_url($brand);
    }
    $cid = (int) ($brand['company_id'] ?? current_company_id());
    $srcFull = ROOT_PATH . '/' . $srcRel;
    $inkRel = 'uploads/signatures/sig-' . max(0, $cid) . '-ink.png';
    $inkFull = ROOT_PATH . '/' . $inkRel;
    $srcMtime = (int) filemtime($srcFull);
    if (!is_file($inkFull) || filemtime($inkFull) < $srcMtime || filesize($inkFull) < 40) {
        $bin = (string) file_get_contents($srcFull);
        $ink = signature_thermal_ink_bin($bin);
        if ($ink === '' || strlen($ink) < 40) {
            return company_signature_url($brand);
        }
        $dir = dirname($inkFull);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return company_signature_url($brand);
        }
        if (@file_put_contents($inkFull, $ink) === false) {
            return company_signature_url($brand);
        }
    }
    return url($inkRel) . '?v=' . filemtime($inkFull);
}

/**
 * Threshold a signature bitmap to solid black ink on white (thermal-safe).
 * Light gray anti-alias and pale scans become pure #000, then strokes are thickened.
 */
function signature_thermal_ink_bin(string $bin): string
{
    if ($bin === '' || !function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        return '';
    }
    // Bake phone EXIF orientation before thresholding - GD ignores the tag and would
    // otherwise stamp an upside-down signature on thermal / portal PDFs.
    if (function_exists('image_bin_bake_exif_orientation')) {
        $bin = image_bin_bake_exif_orientation($bin);
    }
    $src = @imagecreatefromstring($bin);
    if (!$src) {
        return '';
    }
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w < 2 || $h < 2) {
        imagedestroy($src);
        return '';
    }

    // Upscale thin pad strokes so thermal dpi has more black pixels to lay.
    $scale = ($w < 480 || $h < 160) ? 2 : 1;
    $nw = $w * $scale;
    $nh = $h * $scale;
    $work = imagecreatetruecolor($nw, $nh);
    if ($work === false) {
        imagedestroy($src);
        return '';
    }
    // Flatten onto white so transparent pad strokes become measurable gray/black.
    $white = imagecolorallocate($work, 255, 255, 255);
    imagefilledrectangle($work, 0, 0, $nw, $nh, $white);
    imagealphablending($work, true);
    imagesavealpha($work, false);
    imagecopyresampled($work, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($src);

    $ink = [];
    for ($y = 0; $y < $nh; $y++) {
        $ink[$y] = [];
        for ($x = 0; $x < $nw; $x++) {
            $rgba = imagecolorat($work, $x, $y);
            $r = ($rgba >> 16) & 0xFF;
            $g = ($rgba >> 8) & 0xFF;
            $b = $rgba & 0xFF;
            $luma = (0.2126 * $r + 0.7152 * $g + 0.0722 * $b);
            // Generous threshold: catch light-gray anti-alias as solid ink.
            $ink[$y][$x] = $luma < 225 ? 1 : 0;
        }
    }

    // Dilate three times so thin strokes become thick enough for thermal heads.
    for ($pass = 0; $pass < 3; $pass++) {
        $next = $ink;
        for ($y = 0; $y < $nh; $y++) {
            for ($x = 0; $x < $nw; $x++) {
                if ($ink[$y][$x]) {
                    continue;
                }
                for ($dy = -1; $dy <= 1; $dy++) {
                    for ($dx = -1; $dx <= 1; $dx++) {
                        $yy = $y + $dy;
                        $xx = $x + $dx;
                        if ($yy < 0 || $xx < 0 || $yy >= $nh || $xx >= $nw) {
                            continue;
                        }
                        if ($ink[$yy][$xx]) {
                            $next[$y][$x] = 1;
                            break 2;
                        }
                    }
                }
            }
        }
        $ink = $next;
    }

    $out = imagecreatetruecolor($nw, $nh);
    if ($out === false) {
        imagedestroy($work);
        return '';
    }
    $whiteOut = imagecolorallocate($out, 255, 255, 255);
    $blackOut = imagecolorallocate($out, 0, 0, 0);
    imagefilledrectangle($out, 0, 0, $nw, $nh, $whiteOut);
    for ($y = 0; $y < $nh; $y++) {
        for ($x = 0; $x < $nw; $x++) {
            if ($ink[$y][$x]) {
                imagesetpixel($out, $x, $y, $blackOut);
            }
        }
    }
    imagedestroy($work);
    ob_start();
    imagepng($out, null, 6);
    $png = (string) ob_get_clean();
    imagedestroy($out);
    return strlen($png) >= 40 ? $png : '';
}

function letter_template_needs_signature(?string $key): bool
{
    $key = trim((string) $key);
    return $key !== '' && $key !== 'none';
}

function doc_template_has_signoff(?array $doc = null): bool
{
    $key = doc_template_key($doc);
    return $key !== '';
}

function render_add_signature_checkbox(?array $existing = null, bool $preferOn = false): void
{
    $hasSig = company_signature_path() !== '';
    $on = !empty($existing['add_signature']) || ($preferOn && $hasSig && !$existing);
    ?>
    <label class="kinds-opt" data-sign-box>
      <input type="checkbox" name="add_signature" value="1" <?= $hasSig ? '' : 'disabled' ?> <?= $on ? 'checked' : '' ?>>
      <span>Add signature</span>
    </label>
    <?php if ($hasSig): ?>
      <p class="hint" data-sign-hint>Stamps the approved signature from Settings on Prepared by (quotations) or Authorized Signature.</p>
    <?php else: ?>
      <p class="hint" data-sign-need>Approve a signature in Settings first. It will stamp here when you tick Add signature.</p>
    <?php endif; ?>
    <?php
}

/**
 * Persist an approved signature file path on branding (+ branding_assets blob).
 * @return string Relative path under the web root.
 */
function store_company_signature_file(string $bin, string $ext): string
{
    $ext = strtolower($ext);
    if (!in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
        throw new RuntimeException('Could not save the signature.');
    }
    if ($ext === 'jpeg') {
        $ext = 'jpg';
    }
    if ($bin === '' || strlen($bin) < 40) {
        throw new RuntimeException('Could not save the signature.');
    }
    $dir = ROOT_PATH . '/uploads/signatures';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not save the signature.');
    }
    $cid = current_company_id();
    $rel = 'uploads/signatures/sig-' . $cid . '-' . date('YmdHis') . '.' . $ext;
    if (file_put_contents(ROOT_PATH . '/' . $rel, $bin) === false) {
        throw new RuntimeException('Could not save the signature.');
    }
    $old = ltrim((string) (branding()['signature_path'] ?? ''), '/');
    db_exec('UPDATE branding SET signature_path=? WHERE company_id=?', 'si', [$rel, $cid]);
    persist_branding_asset($cid, 'signature', $rel);
    if ($old !== '' && $old !== $rel && str_contains($old, 'uploads/signatures/')) {
        $full = ROOT_PATH . '/' . $old;
        if (is_file($full)) {
            @unlink($full);
        }
    }
    branding(true);
    if (function_exists('document_pdf_cache_clear_company')) {
        document_pdf_cache_clear_company($cid);
    }
    return $rel;
}

/**
 * Read EXIF Orientation (1-8) from image binary. Returns 1 when absent / unsupported.
 * Phone camera JPEGs often store pixels sideways/upside-down and rely on this tag.
 */
function image_bin_exif_orientation(string $bin): int
{
    if ($bin === '' || !function_exists('exif_read_data')) {
        return 1;
    }
    // Fast path: only JPEG / TIFF carry standard EXIF Orientation.
    $isJpeg = strlen($bin) >= 3 && $bin[0] === "\xFF" && $bin[1] === "\xD8";
    $isTiff = str_starts_with($bin, "II*\x00") || str_starts_with($bin, "MM\x00*");
    if (!$isJpeg && !$isTiff) {
        return 1;
    }
    $exif = false;
    $tmp = @tempnam(sys_get_temp_dir(), 'sigexif');
    if (is_string($tmp) && $tmp !== '' && @file_put_contents($tmp, $bin) !== false) {
        $exif = @exif_read_data($tmp, 'IFD0', false);
        @unlink($tmp);
    }
    if ((!is_array($exif) || !isset($exif['Orientation'])) && $isJpeg) {
        $uri = 'data://image/jpeg;base64,' . base64_encode($bin);
        $exif = @exif_read_data($uri, 'IFD0', false);
    }
    if (!is_array($exif) || !isset($exif['Orientation'])) {
        return 1;
    }
    $o = (int) $exif['Orientation'];
    return ($o >= 1 && $o <= 8) ? $o : 1;
}

/**
 * Bake EXIF Orientation into pixel data so every renderer shows the same upright mark.
 * Returns a new GD image when rotation/flip creates one; destroys the previous handle.
 *
 * @param \GdImage|resource $img
 * @return \GdImage|resource
 */
function gd_image_apply_exif_orientation($img, int $orientation)
{
    $valid = (is_object($img) && $img instanceof \GdImage) || (is_resource($img));
    if ($orientation <= 1 || $orientation > 8 || !$valid) {
        return $img;
    }
    $rotate = static function ($src, float $angle) {
        if (!function_exists('imagerotate')) {
            return $src;
        }
        $bg = imagecolorallocatealpha($src, 0, 0, 0, 127);
        $rotated = imagerotate($src, $angle, $bg === false ? 0 : $bg);
        if ($rotated === false) {
            return $src;
        }
        imagedestroy($src);
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
        return $rotated;
    };
    switch ($orientation) {
        case 2:
            if (function_exists('imageflip')) {
                imageflip($img, IMG_FLIP_HORIZONTAL);
            }
            return $img;
        case 3:
            return $rotate($img, 180);
        case 4:
            if (function_exists('imageflip')) {
                imageflip($img, IMG_FLIP_VERTICAL);
            }
            return $img;
        case 5:
            if (function_exists('imageflip')) {
                imageflip($img, IMG_FLIP_VERTICAL);
            }
            return $rotate($img, -90);
        case 6:
            // 90° CW → GD imagerotate uses counter-clockwise degrees.
            return $rotate($img, -90);
        case 7:
            if (function_exists('imageflip')) {
                imageflip($img, IMG_FLIP_VERTICAL);
            }
            return $rotate($img, 90);
        case 8:
            return $rotate($img, 90);
        default:
            return $img;
    }
}

/**
 * Apply EXIF Orientation to raw image bytes and re-encode as PNG (EXIF stripped).
 * Returns original bytes when orientation is already upright or GD is unavailable.
 */
function image_bin_bake_exif_orientation(string $bin): string
{
    $orientation = image_bin_exif_orientation($bin);
    if ($orientation <= 1) {
        return $bin;
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        return $bin;
    }
    $src = @imagecreatefromstring($bin);
    if (!$src) {
        return $bin;
    }
    $src = gd_image_apply_exif_orientation($src, $orientation);
    imagealphablending($src, false);
    imagesavealpha($src, true);
    ob_start();
    imagepng($src, null, 6);
    $out = (string) ob_get_clean();
    imagedestroy($src);
    return strlen($out) >= 40 ? $out : $bin;
}

/**
 * Downscale / recompress a signature bitmap so phone photos are accepted.
 * Always bakes EXIF orientation into pixels so portal / PDF / thermal never flip the mark.
 * Returns [binary, ext] where ext is png or jpg.
 *
 * @return array{0:string,1:string}
 */
function normalize_signature_image_bin(string $bin): array
{
    $info = @getimagesizefromstring($bin);
    if (!$info || empty($info['mime'])) {
        // HEIC/HEIF from iPhones is the usual silent refusal case.
        $head = substr($bin, 0, 64);
        if (
            str_contains($head, 'ftypheic')
            || str_contains($head, 'ftypheif')
            || str_contains($head, 'ftypmif1')
            || str_contains($head, 'ftypmsf1')
        ) {
            throw new RuntimeException('iPhone HEIC photos are not supported. In Photos, share the signature as JPG, then upload again.');
        }
        throw new RuntimeException('Upload a PNG, JPG, GIF or WebP signature.');
    }
    $mime = (string) $info['mime'];
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
        throw new RuntimeException('Upload a PNG, JPG, GIF or WebP signature.');
    }

    $orientation = image_bin_exif_orientation($bin);
    $w = (int) ($info[0] ?? 0);
    $h = (int) ($info[1] ?? 0);
    // Orientations 5-8 swap width/height when baked.
    if ($orientation >= 5 && $orientation <= 8) {
        [$w, $h] = [$h, $w];
    }
    $maxW = 1200;
    $maxH = 480;
    $maxBytes = 700_000;
    $needsResize = ($w > $maxW || $h > $maxH);
    $needsShrink = strlen($bin) > $maxBytes;
    $needsOrient = ($orientation > 1);
    $ext = match ($mime) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        default => '',
    };
    if ($ext === '') {
        throw new RuntimeException('Upload a PNG, JPG, GIF or WebP signature.');
    }

    // Small, upright files can be stored as-is (no EXIF flip risk).
    if (!$needsResize && !$needsShrink && !$needsOrient) {
        return [$bin, $ext];
    }

    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        if ($needsResize) {
            throw new RuntimeException('Signature image is too large. Use a small scan, under 1200×480 pixels.');
        }
        if ($needsOrient) {
            // Without GD we cannot bake orientation - refuse rather than store a flip hazard.
            throw new RuntimeException('Could not correct that signature photo orientation. Upload a PNG scan instead.');
        }
        throw new RuntimeException('Signature image must be under 700 KB.');
    }

    $src = @imagecreatefromstring($bin);
    if (!$src) {
        throw new RuntimeException('Upload a PNG, JPG, GIF or WebP signature. If this is an iPhone photo, share it as JPG first.');
    }
    $src = gd_image_apply_exif_orientation($src, $orientation);
    $sw = imagesx($src);
    $sh = imagesy($src);
    $scale = min(1.0, $maxW / max(1, $sw), $maxH / max(1, $sh));
    $nw = max(1, (int) round($sw * $scale));
    $nh = max(1, (int) round($sh * $scale));

    $dst = imagecreatetruecolor($nw, $nh);
    if ($dst === false) {
        imagedestroy($src);
        throw new RuntimeException('Could not process that signature image.');
    }
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    $clear = imagecolorallocatealpha($dst, 0, 0, 0, 127);
    imagefilledrectangle($dst, 0, 0, $nw, $nh, $clear);
    imagealphablending($dst, true);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
    imagedestroy($src);

    ob_start();
    imagepng($dst, null, 6);
    $png = (string) ob_get_clean();
    if ($png !== '' && strlen($png) <= $maxBytes) {
        imagedestroy($dst);
        return [$png, 'png'];
    }

    // Dense photos stay smaller as JPEG on a white ground (EXIF already baked / stripped).
    $jpgCanvas = imagecreatetruecolor($nw, $nh);
    if ($jpgCanvas === false) {
        imagedestroy($dst);
        throw new RuntimeException('Could not process that signature image.');
    }
    $white = imagecolorallocate($jpgCanvas, 255, 255, 255);
    imagefilledrectangle($jpgCanvas, 0, 0, $nw, $nh, $white);
    imagecopy($jpgCanvas, $dst, 0, 0, 0, 0, $nw, $nh);
    imagedestroy($dst);
    $out = '';
    foreach ([85, 75, 65, 55] as $quality) {
        ob_start();
        imagejpeg($jpgCanvas, null, $quality);
        $out = (string) ob_get_clean();
        if ($out !== '' && strlen($out) <= $maxBytes) {
            break;
        }
    }
    imagedestroy($jpgCanvas);
    if ($out === '' || strlen($out) < 40) {
        throw new RuntimeException('Could not process that signature image.');
    }
    if (strlen($out) > $maxBytes) {
        throw new RuntimeException('That signature photo is still too heavy after resize. Crop closer to the signature and try again.');
    }
    return [$out, 'jpg'];
}

function save_company_signature_png(string $dataUrl): string
{
    $dataUrl = trim($dataUrl);
    // Do not truncate - cutting base64 mid-stream made Approve fail on retina pads.
    if (strlen($dataUrl) > 2_500_000) {
        throw new RuntimeException('That signature drawing is too large. Clear the pad and draw it again.');
    }
    if (!preg_match('#^data:image/png;base64,([A-Za-z0-9+/=\s]+)$#', $dataUrl, $m)) {
        throw new RuntimeException('Draw the signature on the pad first.');
    }
    $bin = base64_decode(preg_replace('/\s+/', '', $m[1]), true);
    if ($bin === false || strlen($bin) < 80 || strlen($bin) > 1_500_000) {
        throw new RuntimeException('That signature could not be saved.');
    }
    if (!str_starts_with($bin, "\x89PNG")) {
        throw new RuntimeException('That signature could not be saved.');
    }
    // Store a hard black ink stamp so thermal printers do not dither gray strokes.
    $ink = signature_thermal_ink_bin($bin);
    if ($ink !== '') {
        $bin = $ink;
    }
    $rel = store_company_signature_file($bin, 'png');
    clear_company_signature_ink_cache();
    return $rel;
}

function save_company_signature_upload(array $file): string
{
    $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE || empty($file['tmp_name'])) {
        throw new RuntimeException('Choose a signature image to upload.');
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
        throw new RuntimeException('That upload did not finish. Try the image again.');
    }
    // Phone camera photos are often 2-6 MB; we resize server-side.
    if ((int) ($file['size'] ?? 0) > 8_000_000) {
        throw new RuntimeException('Signature image must be under 8 MB.');
    }
    $bin = (string) file_get_contents((string) $file['tmp_name']);
    if (strlen($bin) < 40) {
        throw new RuntimeException('That signature file is empty.');
    }
    [$out, $ext] = normalize_signature_image_bin($bin);
    $ink = signature_thermal_ink_bin($out);
    if ($ink !== '') {
        $out = $ink;
        $ext = 'png';
    }
    $rel = store_company_signature_file($out, $ext);
    clear_company_signature_ink_cache();
    return $rel;
}

function clear_company_signature_ink_cache(?int $companyId = null): void
{
    $cid = $companyId ?? current_company_id();
    if ($cid < 1) {
        return;
    }
    $ink = ROOT_PATH . '/uploads/signatures/sig-' . $cid . '-ink.png';
    if (is_file($ink)) {
        @unlink($ink);
    }
}

function clear_company_signature(): void
{
    $cid = current_company_id();
    $old = ltrim((string) (branding()['signature_path'] ?? ''), '/');
    db_exec('UPDATE branding SET signature_path=NULL WHERE company_id=?', 'i', [$cid]);
    clear_branding_asset($cid, 'signature');
    clear_company_signature_ink_cache($cid);
    if ($old !== '' && str_contains($old, 'uploads/signatures/') && is_file(ROOT_PATH . '/' . $old)) {
        @unlink($old);
    }
    branding(true);
    if (function_exists('document_pdf_cache_clear_company')) {
        document_pdf_cache_clear_company($cid);
    }
}

/** Remove the company logo without requiring a replacement upload. */
function clear_company_logo(): void
{
    $cid = current_company_id();
    if ($cid < 1) {
        return;
    }
    $old = ltrim((string) (branding()['logo_path'] ?? ''), '/');
    try {
        db_exec('UPDATE branding SET logo_path=? WHERE company_id=?', 'si', ['', $cid]);
    } catch (Throwable $e) {
        error_log('Vellisys clear logo: ' . $e->getMessage());
        return;
    }
    if (function_exists('clear_branding_asset')) {
        try {
            clear_branding_asset($cid, 'logo');
        } catch (Throwable $e) {
            error_log('Vellisys clear logo asset: ' . $e->getMessage());
        }
    }
    if ($old !== '' && str_contains($old, 'uploads/logos/')) {
        $full = ROOT_PATH . '/' . $old;
        if (is_file($full)) {
            @unlink($full);
        }
    }
    $inkFull = ROOT_PATH . '/uploads/logos/logo-' . $cid . '-ink.png';
    if (is_file($inkFull)) {
        @unlink($inkFull);
    }
    branding(true);
    if (function_exists('document_pdf_cache_clear_company')) {
        document_pdf_cache_clear_company($cid);
    }
}

function period_range(): array
{
    $preset = (string) ($_GET['range'] ?? '');
    $from = trim((string) ($_GET['from'] ?? ''));
    $to = trim((string) ($_GET['to'] ?? ''));
    $today = today();
    $monday = date('Y-m-d', strtotime('monday this week'));
    $map = [
        'today' => [$today, $today],
        'this_week' => [$monday, $today],
        'last_week' => [date('Y-m-d', strtotime('monday last week')), date('Y-m-d', strtotime('sunday last week'))],
        'this_month' => [date('Y-m-01'), $today],
        'last_month' => [
            date('Y-m-01', strtotime('first day of last month')),
            date('Y-m-t', strtotime('last day of last month')),
        ],
        'this_year' => [date('Y-01-01'), $today],
    ];
    if ($preset !== '' && $preset !== 'custom' && $preset !== 'all' && isset($map[$preset])) {
        [$from, $to] = $map[$preset];
        return ['preset' => $preset, 'from' => $from, 'to' => $to];
    }
    if ($from && $to) {
        return ['preset' => 'custom', 'from' => $from, 'to' => $to];
    }
    return ['preset' => 'all', 'from' => '', 'to' => ''];
}

/**
 * Period for charts / stock dashboards. When no dates are chosen (and "All"
 * is not a real range), fall back so graphs are filled instead of empty.
 */
function period_range_for_charts(string $fallback = 'this_month'): array
{
    $p = period_range();
    if ($p['from'] !== '' && $p['to'] !== '') {
        return $p;
    }
    $_GET['range'] = $fallback;
    return period_range();
}

/** Super-admin reports: open on Today unless a range or custom dates are already chosen. */
function admin_period_default_today(): void
{
    $range = trim((string) ($_GET['range'] ?? ''));
    $from = trim((string) ($_GET['from'] ?? ''));
    $to = trim((string) ($_GET['to'] ?? ''));
    if ($range === '' && $from === '' && $to === '') {
        $_GET['range'] = 'today';
    }
}

function period_sql(string $column = 'd.date'): array
{
    $p = period_range();
    if ($p['from'] === '' || $p['to'] === '') {
        return ['', '', []];
    }
    return [" AND {$column} >= ? AND {$column} <= ?", 'ss', [$p['from'], $p['to']]];
}

function render_filters(string $action, array $keep = [], array $opts = []): void
{
    $p = period_range();
    $chipKeep = is_array($opts['chip_keep'] ?? null) ? $opts['chip_keep'] : [];
    $qs = static function (array $extra) use ($keep, $chipKeep): string {
        return http_build_query(array_merge($keep, $chipKeep, $extra));
    };
    $extraFields = is_callable($opts['extra'] ?? null) ? $opts['extra'] : null;
    $chips = [
        'today' => 'Today',
        'this_week' => 'This week',
        'last_week' => 'Last week',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'this_year' => 'This year',
        'all' => 'All',
    ];
    if (!empty($opts['no_all'])) {
        unset($chips['all']);
    }
    // Super-admin report pages: keep Today first and selected by default.
    if (!empty($opts['today_first'])) {
        $chips = ['today' => 'Today'] + $chips;
    }
    $live = !empty($opts['live']);
    $sideChips = is_array($opts['side_chips'] ?? null) ? $opts['side_chips'] : [];
    ?>
    <form class="filters<?= $live ? ' is-live' : '' ?><?= $extraFields ? ' has-extra' : '' ?>" method="get" action="<?= h(url($action)) ?>"<?= $live ? ' data-live-filters' : '' ?>>
      <?php foreach ($keep as $k => $v): ?>
        <input type="hidden" name="<?= h((string) $k) ?>" value="<?= h((string) $v) ?>">
      <?php endforeach; ?>
      <div class="filter-chips">
        <?php foreach ($chips as $key => $label): ?>
          <a class="chip<?= $p['preset'] === $key ? ' is-on' : '' ?>" href="<?= h(url($action . '?' . $qs(['range' => $key, 'from' => '', 'to' => '']))) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
        <?php if ($sideChips): ?>
          <span class="filter-chip-sep" aria-hidden="true"></span>
          <?php foreach ($sideChips as $side): ?>
            <?php
            $sideLabel = (string) ($side['label'] ?? '');
            $sideHref = (string) ($side['href'] ?? '');
            $sideOn = !empty($side['on']);
            if ($sideLabel === '' || $sideHref === '') {
                continue;
            }
            ?>
            <a class="chip<?= $sideOn ? ' is-on' : '' ?>" href="<?= h($sideHref) ?>"><?= h($sideLabel) ?></a>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
      <div class="filter-dates">
        <label class="date-field">
          <span>From</span>
          <span class="date-input-wrap">
            <?= icon('calendar', 16) ?>
            <input type="date" name="from" value="<?= h($p['from']) ?>" aria-label="From date"<?= $live ? ' data-live-date' : '' ?>>
          </span>
        </label>
        <label class="date-field">
          <span>To</span>
          <span class="date-input-wrap">
            <?= icon('calendar', 16) ?>
            <input type="date" name="to" value="<?= h($p['to']) ?>" aria-label="To date"<?= $live ? ' data-live-date' : '' ?>>
          </span>
        </label>
      </div>
      <?php if ($extraFields): ?>
        <div class="filter-dates filter-extra"><?php $extraFields(); ?></div>
      <?php endif; ?>
      <button class="btn ghost sm filter-apply" type="submit">Apply</button>
    </form>
    <?php
}

function list_documents(string $kind, bool $ignorePeriod = false): array
{
    if ($ignorePeriod) {
        $extra = '';
        $types = '';
        $params = [];
    } else {
        [$extra, $types, $params] = period_sql('d.date');
    }
    if (function_exists('desk_branch_sql')) {
        [$bSql, $bTypes, $bArgs] = desk_branch_sql('d.branch_id');
        $extra .= $bSql;
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    $sql = 'SELECT d.*, p.name AS party_name, p.email AS party_email, p.phone AS party_phone, p.phone2 AS party_phone2,
                   p.tin AS party_tin, p.address AS party_address, p.city AS party_city, p.country AS party_country, p.contact_person AS party_contact
            FROM documents d LEFT JOIN parties p ON p.id = d.party_id
            WHERE d.company_id = ? AND d.kind = ?' . $extra . ' ORDER BY d.date DESC, d.id DESC';
    return attach_document_totals(db_all($sql, 'is' . $types, array_merge([current_company_id(), $kind], $params)));
}

function documents_sum(array $rows, string $field = 'total'): float
{
    $n = 0.0;
    $base = default_currency();
    foreach ($rows as $row) {
        $amt = match ($field) {
            'paid' => (float) ($row['paid'] ?? 0),
            'balance' => (float) ($row['balance'] ?? 0),
            default => (float) ($row['totals']['total'] ?? 0),
        };
        $n += convert_money($amt, doc_currency($row), $base);
    }
    return round_money($n, $base);
}

function export_query(string $type, array $extra = []): string
{
    $p = period_range();
    $keep = function_exists('pnl_branch_keep') ? pnl_branch_keep() : [];
    return url('export.php?' . http_build_query(array_merge($keep, [
        'type' => $type,
        'range' => $p['preset'],
        'from' => $p['from'],
        'to' => $p['to'],
    ], $extra)));
}

function csv_download(string $filename, array $headers, array $rows): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    if ($headers) {
        fputcsv($out, $headers);
    }
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

function prefix_from_name(string $name): string
{
    $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', $name) ?: 'FOL');
    return substr($letters . 'XXX', 0, 3);
}

function product_name(): string
{
    return 'Vellisys';
}

function product_from_name(): string
{
    return 'VELLISYS';
}

function product_email(): string
{
    return 'info@vellisys.com';
}

function product_site_url(): string
{
    return 'https://www.vellisys.com';
}

function public_packages_url(): string
{
    return rtrim(url(''), '/') . '/#pricing';
}

function product_phones(): array
{
    return array_column(product_agents(), 'phone');
}

function product_agents(): array
{
    return [
        ['name' => 'Agent 1', 'phone' => '+256 779 971 024'],
        ['name' => 'Agent 2', 'phone' => '+256 756 524 451'],
    ];
}

function phone_digits(string $phone): string
{
    return preg_replace('/\D+/', '', $phone) ?? '';
}

/** Default WhatsApp/SMS country dial code for this desk (no +). */
function phone_default_dial_code(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $byCountry = [
        'Uganda' => '256',
        'Kenya' => '254',
        'Tanzania' => '255',
        'Rwanda' => '250',
        'Burundi' => '257',
        'South Sudan' => '211',
        'Democratic Republic of the Congo' => '243',
        'Ethiopia' => '251',
        'Nigeria' => '234',
        'Ghana' => '233',
        'South Africa' => '27',
        'United Arab Emirates' => '971',
        'United Kingdom' => '44',
        'United States' => '1',
    ];
    $byCurrency = [
        'UGX' => '256',
        'KES' => '254',
        'TZS' => '255',
        'RWF' => '250',
        'BIF' => '257',
        'NGN' => '234',
        'GHS' => '233',
        'ZAR' => '27',
        'AED' => '971',
        'GBP' => '44',
        'USD' => '1',
    ];
    $country = '';
    if (function_exists('current_company') && function_exists('company_loc')) {
        $company = current_company();
        if (is_array($company)) {
            $country = company_loc($company, 'country');
        }
    }
    if ($country !== '' && isset($byCountry[$country])) {
        return $cached = $byCountry[$country];
    }
    $ccy = function_exists('default_currency') ? default_currency() : 'UGX';
    return $cached = ($byCurrency[$ccy] ?? '256');
}

/**
 * Digits for WhatsApp / tel with country code.
 * Converts local 07… / 7… numbers using the desk dial code so wa.me does not
 * treat "0752454100" as a username.
 */
function phone_whatsapp_digits(string $phone): string
{
    $trimmed = trim($phone);
    if ($trimmed === '') {
        return '';
    }
    $digits = phone_digits($trimmed);
    if ($digits === '') {
        return '';
    }
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    }
    $dial = phone_default_dial_code();
    $known = ['256', '254', '255', '250', '257', '211', '243', '251', '234', '233', '27', '971', '44', '1'];
    foreach ($known as $code) {
        if (str_starts_with($digits, $code) && strlen($digits) >= strlen($code) + 7) {
            return $digits;
        }
    }
    // Local trunk prefix 0…
    if (str_starts_with($digits, '0') && strlen($digits) >= 9 && strlen($digits) <= 11) {
        return $dial . ltrim($digits, '0');
    }
    // Bare national number (common East Africa mobile length).
    if (strlen($digits) >= 8 && strlen($digits) <= 10) {
        return $dial . ltrim($digits, '0');
    }
    return $digits;
}

/** Display form +2567… for inputs / hints. */
function phone_format_international(string $phone): string
{
    $digits = phone_whatsapp_digits($phone);
    if ($digits === '') {
        return trim($phone);
    }
    return '+' . $digits;
}

function phone_tel_href(string $phone): string
{
    $digits = phone_whatsapp_digits($phone);
    if ($digits === '') {
        return '';
    }
    return 'tel:+' . $digits;
}

function phone_whatsapp_href(string $phone, string $text = ''): string
{
    $digits = phone_whatsapp_digits($phone);
    if ($digits === '') {
        return '';
    }
    $href = 'https://wa.me/' . $digits;
    if ($text !== '') {
        $href .= '?text=' . rawurlencode($text);
    }
    return $href;
}

/** Admin phone contacts for company desk Need Help (product admins + live platform users). */
function desk_help_contacts(): array
{
    $out = [];
    $seenPhones = [];
    $push = static function (array $row) use (&$out, &$seenPhones): void {
        $phone = trim((string) ($row['phone'] ?? ''));
        $digits = phone_digits($phone);
        if ($digits === '') {
            return;
        }
        if (isset($seenPhones[$digits])) {
            return;
        }
        $seenPhones[$digits] = true;
        $out[] = [
            'name' => (string) ($row['name'] ?? 'Admin'),
            'phone' => $phone,
            'email' => (string) ($row['email'] ?? ''),
            'role' => (string) ($row['role'] ?? 'Vellisys admin'),
        ];
    };

    foreach (product_agents() as $agent) {
        $push([
            'name' => (string) ($agent['name'] ?? 'Admin'),
            'phone' => (string) ($agent['phone'] ?? ''),
            'email' => product_email(),
            'role' => 'Vellisys admin',
        ]);
    }
    try {
        foreach (db_all("SELECT name, email, phone FROM users WHERE role = 'platform' AND COALESCE(status,'live') = 'live' ORDER BY id ASC") as $a) {
            $push([
                'name' => (string) ($a['name'] ?? 'Admin'),
                'phone' => (string) ($a['phone'] ?? ''),
                'email' => (string) ($a['email'] ?? ''),
                'role' => 'Vellisys admin',
            ]);
        }
    } catch (Throwable $e) {
        // ignore
    }
    return $out;
}

function render_desk_need_help(array $opts = []): void
{
    $page = !empty($opts['page']);
    $contacts = desk_help_contacts();
    $email = product_email();
    $prefill = 'Hello Vellisys, I need help on my company desk.';
    ?>
<section class="desk-need-help" id="need-help">
  <?php if ($page): ?>
    <div class="page-head" style="margin:0 0 12px;padding:0">
      <div>
        <h1><?= icon('help') ?>Need Help?</h1>
        <p class="lede">Email us, or call / WhatsApp an admin on the numbers below.</p>
      </div>
    </div>
  <?php else: ?>
    <h2><?= icon('help', 18) ?>Need Help?</h2>
    <p>Stuck on the desk? Email, call or WhatsApp a Vellisys admin.</p>
  <?php endif; ?>
  <div class="desk-need-help-list">
    <div class="desk-need-help-card">
      <div>
        <strong>Email</strong>
        <span class="mono"><?= h($email) ?></span>
      </div>
      <div class="desk-need-help-actions">
        <a class="btn sm" href="mailto:<?= h($email) ?>?subject=<?= h(rawurlencode('Desk help')) ?>"><?= icon('letter', 14) ?>Email</a>
      </div>
    </div>
    <?php if (!$contacts): ?>
      <p class="empty">No admin phone numbers are listed yet.</p>
    <?php else: ?>
      <?php foreach ($contacts as $c):
          $phone = (string) ($c['phone'] ?? '');
          $tel = phone_tel_href($phone);
          $wa = phone_whatsapp_href($phone, $prefill);
          ?>
        <div class="desk-need-help-card desk-need-help-phone-row">
          <div>
            <span class="desk-need-help-phone mono"><?= h($phone) ?></span>
            <span><?= h((string) ($c['role'] ?? 'Vellisys admin')) ?><?= trim((string) ($c['name'] ?? '')) !== '' ? ' · ' . h((string) $c['name']) : '' ?></span>
          </div>
          <div class="desk-need-help-actions">
            <?php if ($tel !== ''): ?>
              <a class="btn sm" href="<?= h($tel) ?>"><?= icon('phone', 14) ?>Call</a>
            <?php endif; ?>
            <?php if ($wa !== ''): ?>
              <a class="btn" href="<?= h($wa) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 14) ?>WhatsApp</a>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</section>
    <?php
}

function product_phone_links_html(): string
{
    $bits = [];
    foreach (product_phones() as $phone) {
        $href = phone_tel_href($phone);
        $label = h($phone);
        $bits[] = $href !== '' ? '<a href="' . h($href) . '">' . $label . '</a>' : $label;
    }
    if (count($bits) === 1) {
        return $bits[0];
    }
    $last = array_pop($bits);
    return implode(', ', $bits) . ' or ' . $last;
}

function product_email_link_html(): string
{
    $email = product_email();
    return '<a href="mailto:' . h($email) . '">' . h($email) . '</a>';
}

function product_maker_name(): string
{
    return 'FS Digital';
}

function product_maker_url(): string
{
    return 'https://frontstardigital.com';
}

function product_po_box(): string
{
    return 'P.O.Box 202317 Kampala GPO';
}

function old_way_photos(): array
{
    $photos = [
        'assets/img/landing/old-receipt-1.jpg',
        'assets/img/landing/old-receipt-2.jpg',
        'assets/img/landing/old-receipt-3.jpg',
        'assets/img/landing/old-receipt-4.jpg',
        'assets/img/landing/old-receipt-5.jpg',
        'assets/img/landing/old-receipt-6.jpg',
        'assets/img/landing/old-receipt-7.jpg',
    ];
    return array_values(array_filter($photos, static fn ($rel) => is_file(ROOT_PATH . '/' . $rel)));
}

function trust_client_defaults(): array
{
    $names = [
        'Ofagros',
        'Kira Estates',
        'Nile Hardware',
        'Jinja Pack',
        'Rwenzori Mills',
        'Gulu Trade',
        'Entebbe Marine',
        'Mbale Grain',
        'Fort Portal Tea',
        'Masaka Dairy',
    ];
    $rows = [];
    foreach ($names as $i => $name) {
        $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name) ?? '');
        $slug = trim((string) $slug, '-');
        $rows[] = [
            'name' => $name,
            'logo_path' => 'assets/img/landing/clients/' . $slug . '.svg',
            'sort' => ($i + 1) * 10,
        ];
    }
    return $rows;
}

function persist_trust_client_logo(int $id, string $rel): void
{
    if ($id < 1) {
        return;
    }
    $rel = ltrim($rel, '/');
    $full = $rel !== '' ? ROOT_PATH . '/' . $rel : '';
    if ($full === '' || !is_file($full)) {
        return;
    }
    $bin = (string) file_get_contents($full);
    if ($bin === '') {
        return;
    }
    $mime = branding_asset_mime($rel);
    try {
        db_exec('UPDATE trust_clients SET logo_bin=?, logo_mime=? WHERE id=?', 'ssi', [$bin, $mime, $id]);
    } catch (Throwable $e) {
        error_log('Vellisys trust logo: ' . $e->getMessage());
    }
}

function restore_trust_client_logo(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    $rel = ltrim((string) ($row['logo_path'] ?? ''), '/');
    if ($rel !== '' && is_file(ROOT_PATH . '/' . $rel)) {
        return $rel;
    }
    if ($id < 1) {
        return $rel;
    }
    try {
        $asset = db_one('SELECT logo_bin, logo_mime, logo_path FROM trust_clients WHERE id = ?', 'i', [$id]);
    } catch (Throwable $e) {
        return $rel;
    }
    $bin = is_string($asset['logo_bin'] ?? null) ? (string) $asset['logo_bin'] : '';
    if ($bin === '') {
        return $rel;
    }
    $storedRel = ltrim((string) ($asset['logo_path'] ?? $rel), '/');
    if ($storedRel === '' || str_contains($storedRel, '..')) {
        $ext = match ((string) ($asset['logo_mime'] ?? '')) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/svg+xml' => 'svg',
            default => 'png',
        };
        $storedRel = 'uploads/trust/client-' . $id . '-restored.' . $ext;
    }
    $full = ROOT_PATH . '/' . $storedRel;
    $dir = dirname($full);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return $rel;
    }
    if (@file_put_contents($full, $bin) === false) {
        return $rel;
    }
    if ($storedRel !== $rel) {
        try {
            db_exec('UPDATE trust_clients SET logo_path=? WHERE id=?', 'si', [$storedRel, $id]);
        } catch (Throwable $e) {
            // Path in memory is enough for this request.
        }
    }
    return $storedRel;
}

function trust_clients(): array
{
    return folio_remember('trust_clients', static function (): array {
        try {
            $rows = db_all('SELECT id, name, logo_path, sort FROM trust_clients ORDER BY sort, id');
            if ($rows) {
                foreach ($rows as &$row) {
                    $row['logo_path'] = restore_trust_client_logo($row);
                }
                unset($row);
                return $rows;
            }
        } catch (Throwable $e) {
            // Table may not exist until migrate runs.
        }
        return trust_client_defaults();
    });
}

function public_file_url(string $rel): string
{
    $rel = ltrim($rel, '/');
    $full = $rel !== '' ? ROOT_PATH . '/' . $rel : '';
    if ($full && is_file($full)) {
        return url($rel) . '?v=' . filemtime($full);
    }
    return product_mark_url();
}

function trust_client_logo_url(array $client): string
{
    $rel = restore_trust_client_logo($client);
    $rel = ltrim($rel, '/');
    $full = $rel !== '' ? ROOT_PATH . '/' . $rel : '';
    if ($full && is_file($full)) {
        return url($rel) . '?v=' . filemtime($full);
    }
    if ($rel !== '') {
        return url($rel);
    }
    return 'data:image/gif;base64,R0lGODlhAQABAAAAACwAAAAAAQABAAA=';
}

function save_uploaded_image(string $field, string $destDir, string $prefix, int $maxBytes = 2_000_000): array
{
    $err = (int) ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE || empty($_FILES[$field]['tmp_name'])) {
        return ['ok' => true, 'path' => null];
    }
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES[$field]['tmp_name'])) {
        return ['ok' => true, 'path' => null];
    }
    $file = $_FILES[$field];
    if ((int) ($file['size'] ?? 0) < 32) {
        return ['ok' => true, 'path' => null];
    }
    if ((int) ($file['size'] ?? 0) > $maxBytes) {
        return ['ok' => false, 'error' => 'Keep the picture under 2 MB.'];
    }
    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if ($ext === 'jpeg') {
        $ext = 'jpg';
    }
    if (!in_array($ext, ['png', 'jpg', 'gif', 'webp', 'svg'], true)) {
        return ['ok' => false, 'error' => 'Use PNG, JPG, WebP, GIF or SVG.'];
    }
    $tmp = (string) $file['tmp_name'];
    if ($ext === 'svg') {
        $raw = (string) file_get_contents($tmp);
        if (!svg_markup_is_safe($raw)) {
            return ['ok' => false, 'error' => 'That SVG is not a safe logo file.'];
        }
    } else {
        $info = @getimagesize($tmp);
        if (!$info) {
            return ['ok' => false, 'error' => 'That file is not a picture.'];
        }
    }
    $dir = ROOT_PATH . '/' . trim($destDir, '/');
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'Could not create the upload folder.'];
    }
    $fname = preg_replace('/[^a-z0-9\-]+/i', '-', $prefix) . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
    $fname = strtolower(trim((string) $fname, '-'));
    if (!move_uploaded_file($tmp, $dir . '/' . $fname)) {
        return ['ok' => false, 'error' => 'Could not save that picture.'];
    }
    return ['ok' => true, 'path' => trim($destDir, '/') . '/' . $fname];
}

function maybe_unlink_upload(string $rel): void
{
    $rel = ltrim($rel, '/');
    if ($rel === '' || !str_starts_with($rel, 'uploads/')) {
        return;
    }
    $full = ROOT_PATH . '/' . $rel;
    if (is_file($full)) {
        @unlink($full);
    }
}

function product_v_mark_url(): string
{
    $full = ROOT_PATH . '/assets/img/v-mark.png';
    if (is_file($full)) {
        return asset('img/v-mark.png');
    }
    return product_mark_url();
}

function render_gate_legal(): void
{
    ?>
    <div class="gate-legal">
      <nav>
        <a href="<?= h(url('privacy.php')) ?>">Privacy</a>
        <a href="<?= h(url('terms.php')) ?>">Terms</a>
        <a href="<?= h(url()) ?>#ask">Support</a>
      </nav>
      <p>© <?= h((string) date('Y')) ?> <?= h(product_name()) ?>. All rights reserved.</p>
    </div>
    <?php
}

function render_gate_home(): void
{
    ?>
    <p class="gate-home">
      <a href="<?= h(url()) ?>"><?= icon('arrow-left', 16) ?> Back to home</a>
    </p>
    <?php
}

function render_gate_card_mark(): void
{
    ?>
    <img class="gate-stack-mark" src="<?= h(product_v_mark_url()) ?>" alt="" decoding="async">
    <?php
}

function gate_art(string $heading, string $lead, string $switchHtml = '', array $opts = []): void
{
    $kicker = array_key_exists('kicker', $opts) ? (string) $opts['kicker'] : '';
    $tag = array_key_exists('tag', $opts) ? (string) $opts['tag'] : '';
    $headingHtml = $opts['heading_html'] ?? null;
    ?>
    <aside class="gate-art">
      <img class="gate-watermark" src="<?= h(product_v_mark_url()) ?>" alt="" decoding="async">
      <a class="lp-brand" href="<?= h(url()) ?>">
        <img class="lp-logo" src="<?= h(product_original_logo_url()) ?>" alt="<?= h(product_name()) ?>">
      </a>
      <div class="gate-art-inner">
        <?php if ($kicker !== ''): ?><p class="gate-kicker"><?= h($kicker) ?></p><?php endif; ?>
        <h1><?= $headingHtml !== null ? $headingHtml : h($heading) ?></h1>
        <?php if ($lead !== ''): ?><p><?= h($lead) ?></p><?php endif; ?>
      </div>
      <?php if ($tag !== ''): ?><p class="gate-tag"><?= h($tag) ?></p><?php endif; ?>
      <?php if ($switchHtml !== ''): ?><p class="gate-art-foot"><?= $switchHtml ?></p><?php endif; ?>
    </aside>
    <?php
}

function public_header(string $page = 'home'): void
{
    if (function_exists('record_site_visit')) {
        record_site_visit();
    }
    $ticker = $page === 'checkout' ? [] : landing_ticker_lines();
    if ($page === 'home') {
        render_landing_install_banner();
    }
    ?>
  <header class="lp-chrome" data-lp-chrome>
  <?php if ($ticker): ?>
  <div class="lp-ticker" data-lp-ticker>
    <div class="lp-ticker-track" data-marquee-track>
      <?php for ($i = 0; $i < 2; $i++): ?>
        <div class="lp-ticker-set" data-marquee-set <?= $i === 1 ? 'aria-hidden="true"' : '' ?>>
          <?php foreach ($ticker as $n => $line): ?>
            <p class="lp-ticker-line<?= $n % 2 === 1 ? ' is-alt' : '' ?>"><?= h($line) ?></p>
            <span class="lp-ticker-sep" aria-hidden="true">|</span>
          <?php endforeach; ?>
        </div>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <div class="lp-nav">
    <a class="lp-brand" href="<?= h(url()) ?>">
      <img class="lp-logo" src="<?= h(product_original_logo_url()) ?>" alt="<?= h(product_name()) ?>">
    </a>
    <nav>
      <?php if ($page !== 'home'): ?>
        <a class="lp-nav-home" href="<?= h(url()) ?>" aria-label="Home" title="Home"><?= icon('home', 18) ?></a>
      <?php endif; ?>
      <label class="lp-fx" for="lp-ccy">
        <span class="visually-hidden">Currency</span>
        <select id="lp-ccy" name="ccy" data-lp-ccy aria-label="Display currency">
          <?php $ccy = pricing_display_currency(); ?>
          <?php foreach (pricing_currencies() as $code => $meta): ?>
            <option value="<?= h($code) ?>" <?= $ccy === $code ? 'selected' : '' ?>><?= h($meta['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <?php if ($page !== 'checkout'): ?>
        <a class="lp-btn lp-btn-ghost lp-nav-wide" href="<?= h(url('demo.php')) ?>">Book a demo</a>
      <?php endif; ?>
      <a class="lp-btn lp-btn-solid" href="<?= h(url('login.php')) ?>"><span class="lp-nav-wide">Sign in / Create Account</span><span class="lp-nav-narrow">Sign in / Register</span></a>
    </nav>
  </div>
  </header>
    <?php
}

/** Modal confirmation after a public form submit (register OTP, demo, ask, etc.). */
function render_public_notice_popup(string $title, string $body, string $button = 'OK'): void
{
    $title = trim($title);
    $body = trim($body);
    if ($title === '' && $body === '') {
        return;
    }
    if ($button === '') {
        $button = 'OK';
    }
    ?>
  <div class="lp-notice" data-lp-notice role="dialog" aria-modal="true" aria-labelledby="lp-notice-title">
    <div class="lp-notice-card">
      <p class="lp-notice-kicker">Vellisys</p>
      <h2 id="lp-notice-title"><?= h($title !== '' ? $title : 'Thank you') ?></h2>
      <?php if ($body !== ''): ?>
        <p class="lp-notice-body"><?= h($body) ?></p>
      <?php endif; ?>
      <button class="lp-btn lp-btn-solid" type="button" data-lp-notice-close><?= h($button) ?></button>
    </div>
  </div>
    <?php
}

/** Soft top prompt on the public landing page to install the Vellisys app. */
function render_landing_install_banner(): void
{
    $login = url('login.php');
    $icon = is_file(ROOT_PATH . '/assets/img/vellisys-avatar.png')
        ? asset('img/vellisys-avatar.png')
        : (is_file(ROOT_PATH . '/assets/img/pwa-192.png') ? asset('img/pwa-192.png') : product_mark_url());
    ?>
<div class="lp-install" data-pwa-install-banner hidden aria-live="polite">
  <div class="lp-install-bar">
    <button type="button" class="lp-install-cta" data-pwa-install-btn data-pwa-install-login="<?= h($login) ?>">
      <span class="lp-install-mark" aria-hidden="true">
        <img src="<?= h($icon) ?>" width="28" height="28" alt="">
      </span>
      <span class="lp-install-copy">Install Vellisys App</span>
    </button>
    <button type="button" class="lp-install-x" data-pwa-install-dismiss aria-label="Dismiss install prompt"><?= icon('x', 16) ?></button>
  </div>
  <div class="lp-install-ios" data-pwa-banner-ios hidden>
    <p><strong>iPhone and iPad</strong></p>
    <ol>
      <li>Open this site in <strong>Safari</strong>.</li>
      <li>Tap the <strong>Share</strong> button.</li>
      <li>Tap <strong>Add to Home Screen</strong>, then Add.</li>
      <li>Open the new Vellisys icon - it starts on Sign in.</li>
    </ol>
  </div>
</div>
    <?php
}

function public_footer(): void
{
    ?>
  <footer class="lp-foot">
    <div class="lp-foot-grid">
      <div class="lp-foot-brand">
        <img class="lp-logo" src="<?= h(product_original_logo_url()) ?>" alt="<?= h(product_name()) ?>">
        <p>Books you can share in one click - in your logo and colours, in your currency, with layouts you pick once. Anywhere in the world. A product of <?= h(product_maker_name()) ?>.</p>
      </div>
      <div>
        <h3>Talk to us</h3>
        <p class="lp-foot-line"><?= icon('letter', 18) ?><a href="mailto:<?= h(product_email()) ?>"><?= h(product_email()) ?></a></p>
        <?php foreach (product_agents() as $agent): ?>
          <p class="lp-foot-line"><?= icon('whatsapp', 18) ?><a href="tel:+<?= h(phone_digits($agent['phone'])) ?>"><strong><?= h($agent['name']) ?></strong> <?= h($agent['phone']) ?></a></p>
        <?php endforeach; ?>
        <p class="lp-foot-line"><?= icon('help', 18) ?><a href="<?= h(url()) ?>#ask">Have a question</a></p>
      </div>
      <div>
        <h3>FS Digital</h3>
        <p class="lp-foot-line"><?= icon('pin', 18) ?><span><?= h(product_po_box()) ?></span></p>
        <p class="lp-foot-line"><?= icon('globe', 18) ?><a href="<?= h(product_maker_url()) ?>" rel="noopener">frontstardigital.com</a></p>
      </div>
    </div>
    <p class="lp-copy">© <?= h((string) date('Y')) ?> <?= h(product_name()) ?>. All rights reserved.</p>
  </footer>
  <?php public_float_widgets(); ?>
    <?php
}

function public_float_widgets(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $agents = product_agents();
    $waMark = '<svg class="lp-wa-mark" width="24" height="24" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.435 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/></svg>';
    ?>
  <div class="lp-floats" data-lp-floats>
    <button type="button" class="lp-top" data-lp-top hidden aria-label="Back to top"><?= icon('chevron-up', 20) ?></button>
    <div class="lp-wa" data-lp-wa>
      <div class="lp-wa-panel" id="lp-wa-panel" hidden>
        <div class="lp-wa-head">
          <strong>WhatsApp an agent</strong>
          <button type="button" class="lp-wa-x" data-lp-wa-close aria-label="Close WhatsApp"><?= icon('x', 18) ?></button>
        </div>
        <div class="lp-wa-home" data-lp-wa-home>
          <?php foreach ($agents as $agent): ?>
            <button type="button" class="lp-wa-agent" data-lp-agent data-name="<?= h($agent['name']) ?>" data-phone="<?= h(phone_digits($agent['phone'])) ?>">
              <span class="lp-wa-ava"><?= icon('user', 20) ?></span>
              <span>
                <b><?= h($agent['name']) ?></b>
                <em><?= h($agent['phone']) ?></em>
              </span>
            </button>
          <?php endforeach; ?>
        </div>
        <form class="lp-wa-compose" data-lp-wa-compose hidden>
          <p>To <strong data-lp-agent-label>Agent</strong></p>
          <label class="lp-hp" for="lp-wa-text">Message</label>
          <textarea id="lp-wa-text" data-lp-wa-text rows="4" maxlength="1000" placeholder="Type your message"></textarea>
          <button class="lp-wa-send" type="submit"><?= icon('send', 16) ?>Send</button>
          <button class="lp-wa-back" type="button" data-lp-wa-back>All agents</button>
        </form>
      </div>
      <button type="button" class="lp-wa-fab" data-lp-wa-toggle aria-expanded="false" aria-controls="lp-wa-panel" aria-label="WhatsApp an agent"><?= $waMark ?></button>
    </div>
  </div>
    <?php
}

function product_css_vars(): string
{
    return '--brand:#1E4EFF;--brand-2:#8EB0FF;--brand-3:#08143A'
        . ';--brand-tint:#e8eeff;--brand-2-tint:#eef3ff;--brand-3-tint:#d5dbeb'
        . ';--on-brand:#ffffff;--on-brand-2:#08143A;--on-brand-3:#ffffff'
        . ';--nav:#08143A;--brand-ink:#08143A;--paper:#f5f7fc';
}

function platform_admin_email(): string
{
    return 'admin@vellisys.ug';
}

function platform_admin_password(): string
{
    return 'vellisys-admin-2026';
}

function new_signup_count(): int
{
    try {
        $row = db_one("SELECT COUNT(*) AS c FROM signups WHERE status = 'new'");
        return (int) ($row['c'] ?? 0);
    } catch (Throwable $e) {
        return 0;
    }
}

function clip_text(string $text, int $max = 90): string
{
    $text = trim($text);
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        return rtrim(mb_substr($text, 0, $max)) . '…';
    }
    if (strlen($text) <= $max) {
        return $text;
    }
    return rtrim(substr($text, 0, $max)) . '…';
}

function company_expires_on(array $company): ?string
{
    $d = trim((string) ($company['expires_at'] ?? ''));
    return $d !== '' ? $d : null;
}

function company_days_left(?string $expires): ?int
{
    if (!$expires) {
        return null;
    }
    $end = DateTime::createFromFormat('Y-m-d', substr($expires, 0, 10));
    if (!$end) {
        return null;
    }
    $today = new DateTime('today');
    return (int) $today->diff($end)->format('%r%a');
}

function company_term_label(array $company): string
{
    $n = (float) ($company['paid_term'] ?? 0);
    if ($n <= 0) {
        return 'Not set';
    }
    // Prefer activated time when only part of the fee is paid.
    if (company_fee_amount($company) > 0.009
        && company_fee_paid($company) + 0.009 < company_fee_amount($company)
        && company_activated_term($company) > 0) {
        return company_activated_term_label($company);
    }
    if (!company_expires_on($company) && company_activated_term($company) <= 0) {
        return 'Not activated';
    }
    $shown = format_paid_term_number($n);
    $unit = normalize_paid_unit((string) ($company['paid_unit'] ?? 'months'));
    $word = match ($unit) {
        'weeks' => (abs($n - 1) < 0.001 ? 'week' : 'weeks'),
        'years' => (abs($n - 1) < 0.001 ? 'year' : 'years'),
        default => (abs($n - 1) < 0.001 ? 'month' : 'months'),
    };
    return $shown . ' ' . $word;
}

function company_expiry_label(array $company): string
{
    $expires = company_expires_on($company);
    $days = company_days_left($expires);
    $state = company_expiry_state($company);
    return match ($state) {
        'soon' => $days === 0 ? 'Ends today' : ($days === 1 ? '1 day left' : $days . ' days left'),
        'expired' => 'Expired ' . format_date($expires),
        'ok' => 'Until ' . format_date($expires),
        default => 'No term',
    };
}

function company_expiry_state(array $company): string
{
    $days = company_days_left(company_expires_on($company));
    if ($days === null) {
        return 'none';
    }
    if ($days < 0) {
        return 'expired';
    }
    if ($days <= 31) {
        return 'soon';
    }
    return 'ok';
}

function parse_money_string(string $raw): float
{
    return money_parse($raw);
}

function company_remaining_phrase(array $company): string
{
    $expires = company_expires_on($company);
    if (!$expires) {
        return 'No paid term set';
    }
    $end = DateTime::createFromFormat('Y-m-d', substr($expires, 0, 10));
    if (!$end) {
        return 'No paid term set';
    }
    $end->setTime(0, 0, 0);
    $today = new DateTime('today');
    if ($end == $today) {
        return 'Expires today';
    }
    $diff = $today->diff($end);
    $parts = [];
    if ($diff->y > 0) {
        $parts[] = $diff->y . ($diff->y === 1 ? ' year' : ' years');
    }
    if ($diff->m > 0) {
        $parts[] = $diff->m . ($diff->m === 1 ? ' month' : ' months');
    }
    if ($diff->d > 0 || !$parts) {
        $parts[] = $diff->d === 1 ? '1 day' : $diff->d . ' days';
    }
    $span = count($parts) <= 1
        ? ($parts[0] ?? '0 days')
        : (count($parts) === 2 ? ($parts[0] . ', ' . $parts[1]) : ($parts[0] . ', ' . $parts[1] . ', ' . $parts[2]));
    return $diff->invert ? ('Expired ' . $span . ' ago') : ($span . ' left');
}

/**
 * Elapsed portion of the current paid term: paid_from → today (capped at expires).
 * Same human span style as Time left / Activated time ("2 months, 10 days").
 */
function company_used_phrase(array $company): string
{
    $from = trim((string) ($company['paid_from'] ?? ''));
    $from = $from !== '' ? substr($from, 0, 10) : '';
    if ($from === '' || !DateTime::createFromFormat('Y-m-d', $from)) {
        return 'Not started';
    }
    $start = DateTime::createFromFormat('Y-m-d', $from);
    $start->setTime(0, 0, 0);
    $today = new DateTime('today');
    if ($today < $start) {
        return '0 days';
    }
    $end = clone $today;
    $expires = company_expires_on($company);
    if ($expires) {
        $expDt = DateTime::createFromFormat('Y-m-d', substr($expires, 0, 10));
        if ($expDt) {
            $expDt->setTime(0, 0, 0);
            if ($expDt < $today) {
                // Term already ended: used = full activated span, not post-expiry drift.
                $end = $expDt;
            }
        }
    }
    $span = format_date_span_parts($from, $end->format('Y-m-d'));
    return $span !== '' ? $span : '0 days';
}

function company_expiry_date_label(array $company): string
{
    $expires = company_expires_on($company);
    if (!$expires) {
        return 'Expiry not set';
    }
    $when = format_date($expires);
    return company_expiry_state($company) === 'expired' ? ('Ended ' . $when) : ('Expires ' . $when);
}

function company_fee_currency(array $company): string
{
    return normalize_currency((string) ($company['fee_currency'] ?? ''), 'USD');
}

function company_fee_amount(array $company): float
{
    return max(0, round((float) ($company['fee_amount'] ?? 0), 2));
}

function company_fee_paid(array $company): float
{
    return max(0, round((float) ($company['fee_paid'] ?? 0), 2));
}

function company_fee_balance(array $company): float
{
    return max(0, round(company_fee_amount($company) - company_fee_paid($company), 2));
}

/**
 * Desk lifecycle for company Settings → Finances.
 * Testing desks stay “On testing” even if status is live.
 *
 * @return array{key:string,label:string,detail:string,tone:string}
 */
function company_desk_status_summary(?array $company = null): array
{
    $company = $company ?? (function_exists('current_company') ? current_company() : null);
    if (!$company) {
        return [
            'key' => 'unknown',
            'label' => 'Unknown',
            'detail' => 'No company loaded.',
            'tone' => 'muted',
        ];
    }
    if (function_exists('company_is_testing') && company_is_testing($company)) {
        $expired = function_exists('company_testing_expired') && company_testing_expired($company);
        $left = function_exists('company_testing_remaining_label')
            ? company_testing_remaining_label($company)
            : '';
        $exp = function_exists('company_testing_expires_at') ? company_testing_expires_at($company) : null;
        $when = $exp && function_exists('format_date')
            ? format_date($exp->format('Y-m-d'))
            : '';
        if ($expired) {
            return [
                'key' => 'testing_ended',
                'label' => 'Testing ended',
                'detail' => $when !== '' ? ('Ended ' . $when) : 'Testing period has ended.',
                'tone' => 'danger',
            ];
        }
        $detail = 'On testing';
        if ($left !== '') {
            $detail .= ' · ' . $left;
        }
        if ($when !== '') {
            $detail .= ' · ends ' . $when;
        }
        return [
            'key' => 'testing',
            'label' => 'On testing',
            'detail' => $detail,
            'tone' => 'warn',
        ];
    }
    $status = strtolower(trim((string) ($company['status'] ?? 'onboarding')));
    return match ($status) {
        'live' => [
            'key' => 'onboarded',
            'label' => 'Onboarded',
            'detail' => 'Live desk on a paid Vellisys term.',
            'tone' => 'ok',
        ],
        'suspended' => [
            'key' => 'suspended',
            'label' => 'Suspended',
            'detail' => 'This desk is suspended. Contact Vellisys.',
            'tone' => 'danger',
        ],
        default => [
            'key' => 'onboarding',
            'label' => 'Onboarding',
            'detail' => 'Not yet marked live. Vellisys is still setting the desk up.',
            'tone' => 'muted',
        ],
    };
}

function onboard_step_defs(): array
{
    return [
        'package_paid' => 'Package paid',
        'paid_term' => 'Paid term recorded',
        'receipt_email' => 'Receipt email sent',
        'credentials_set' => 'Admin credentials set',
        'desk_login' => 'Desk login created',
        'first_login' => 'Client first sign-in',
        'branding_saved' => 'Company branding saved',
        'mailbox' => 'Sending mailbox assigned',
        'welcome_email' => 'Welcome email sent',
        'desk_live' => 'Desk marked live',
        'login_confirmed' => 'Client confirms login',
    ];
}

function company_onboard_map(array $company): array
{
    $raw = trim((string) ($company['onboard_steps'] ?? ''));
    if ($raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function company_onboard_done(array $company, string $key): bool
{
    $map = company_onboard_map($company);
    return !empty($map[$key]);
}

function company_onboard_when(array $company, string $key): string
{
    $map = company_onboard_map($company);
    $at = trim((string) ($map[$key] ?? ''));
    if ($at === '') {
        return '';
    }
    $dt = DateTime::createFromFormat('Y-m-d H:i:s', $at) ?: DateTime::createFromFormat('Y-m-d', substr($at, 0, 10));
    return $dt ? format_date($dt->format('Y-m-d')) : $at;
}

function company_onboard_progress(array $company): array
{
    $defs = onboard_step_defs();
    $done = 0;
    foreach (array_keys($defs) as $key) {
        if (company_onboard_done($company, $key)) {
            $done++;
        }
    }
    return ['done' => $done, 'total' => count($defs)];
}

function company_save_onboard_steps(int $companyId, array $doneKeys, ?array $previous = null): void
{
    $now = date('Y-m-d H:i:s');
    $prev = $previous ?? [];
    $out = [];
    foreach (array_keys(onboard_step_defs()) as $key) {
        if (!in_array($key, $doneKeys, true)) {
            continue;
        }
        $out[$key] = (isset($prev[$key]) && is_string($prev[$key]) && $prev[$key] !== '') ? $prev[$key] : $now;
    }
    db_exec('UPDATE companies SET onboard_steps=? WHERE id=?', 'si', [json_encode($out, JSON_UNESCAPED_SLASHES), $companyId]);
}

function company_mark_onboard_step(int $companyId, string $key): void
{
    if (!isset(onboard_step_defs()[$key]) || $companyId <= 0) {
        return;
    }
    $row = db_one('SELECT onboard_steps FROM companies WHERE id = ?', 'i', [$companyId]);
    if (!$row) {
        return;
    }
    $map = company_onboard_map($row);
    if (!empty($map[$key])) {
        return;
    }
    $map[$key] = date('Y-m-d H:i:s');
    $clean = [];
    foreach (array_keys(onboard_step_defs()) as $k) {
        if (!empty($map[$k])) {
            $clean[$k] = $map[$k];
        }
    }
    db_exec('UPDATE companies SET onboard_steps=? WHERE id=?', 'si', [json_encode($clean, JSON_UNESCAPED_SLASHES), $companyId]);
}

function company_term_days(array $company): ?int
{
    $from = trim((string) ($company['paid_from'] ?? ''));
    $expires = company_expires_on($company);
    if ($from === '' || !$expires) {
        return null;
    }
    $a = DateTime::createFromFormat('Y-m-d', substr($from, 0, 10));
    $b = DateTime::createFromFormat('Y-m-d', substr($expires, 0, 10));
    if (!$a || !$b) {
        return null;
    }
    $n = (int) $a->diff($b)->days;
    return $n > 0 ? $n : 1;
}

function company_remaining_value(array $company): float
{
    $paid = company_fee_paid($company);
    $daysLeft = company_days_left(company_expires_on($company));
    $termDays = company_term_days($company);
    if ($paid <= 0 || $daysLeft === null || $termDays === null || $termDays <= 0) {
        return 0.0;
    }
    if ($daysLeft <= 0) {
        return 0.0;
    }
    return round($paid * min($daysLeft, $termDays) / $termDays, 2);
}

function company_fx_context(int $companyId): array
{
    $brand = $companyId > 0 ? branding_for($companyId) : [];
    $home = normalize_currency((string) ($brand['currency'] ?? ''), 'USD');
    $rate = (float) ($brand['fx_ugx_per_usd'] ?? 0);
    return ['home' => $home, 'rate' => $rate > 0 ? $rate : 1.0];
}

function company_fee_ugx(array $company, string $field): float
{
    $amt = match ($field) {
        'amount' => company_fee_amount($company),
        'balance' => company_fee_balance($company),
        'remaining' => company_remaining_value($company),
        default => company_fee_paid($company),
    };
    $fx = company_fx_context((int) ($company['id'] ?? 0));
    return convert_money($amt, company_fee_currency($company), 'USD', $fx['rate'], $fx['home']);
}

function month_axis(int $months = 12): array
{
    $out = [];
    $cursor = new DateTime('first day of this month');
    for ($i = $months - 1; $i >= 0; $i--) {
        $out[] = (clone $cursor)->modify('-' . $i . ' months')->format('Y-m');
    }
    return $out;
}

function platform_issued_documents(): array
{
    $rows = db_all(
        "SELECT d.id, d.company_id, d.kind, d.date, d.currency, d.vat_rate, d.related_id, d.allocated_amount,
                r.kind AS related_kind
         FROM documents d
         LEFT JOIN documents r ON r.id = d.related_id
         WHERE d.status = 'issued'"
    );
    if (!$rows) {
        return [];
    }
    $ids = array_map(static fn ($r) => (int) $r['id'], $rows);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));
    $sums = db_all(
        "SELECT document_id,
                COALESCE(SUM(ROUND(qty * rate, 2)), 0) AS net,
                COALESCE(SUM(CASE WHEN taxed = 1 THEN ROUND(qty * rate, 2) ELSE 0 END), 0) AS taxed_net
         FROM document_items WHERE document_id IN ($placeholders)
         GROUP BY document_id",
        $types,
        $ids
    );
    $byDoc = [];
    foreach ($sums as $sum) {
        $byDoc[(int) $sum['document_id']] = $sum;
    }
    $byId = [];
    foreach ($rows as $row) {
        $byId[(int) $row['id']] = $row;
    }
    $paidBy = [];
    foreach ($rows as $row) {
        if (($row['kind'] ?? '') !== 'receipt') {
            continue;
        }
        $rid = (int) ($row['related_id'] ?? 0);
        if ($rid <= 0) {
            continue;
        }
        $agg = $byDoc[(int) $row['id']] ?? ['net' => 0, 'taxed_net' => 0];
        $net = round((float) $agg['net'], 2);
        $vat = round((float) $agg['taxed_net'] * (float) ($row['vat_rate'] ?? 0), 2);
        $charge = round($net + $vat, 2);
        $amt = (float) ($row['allocated_amount'] ?? 0);
        if ($amt <= 0 || ($charge > 0 && $amt > $charge + 0.009)) {
            $amt = $charge;
        }
        $to = isset($byId[$rid]) ? doc_currency($byId[$rid]) : doc_currency($row);
        $paidBy[$rid] = ($paidBy[$rid] ?? 0) + convert_money($amt, doc_currency($row), $to);
    }
    // Expense payments (document_payments) - platform rollups without inventing receipts.
    try {
        $payRes = @db()->query("SHOW TABLES LIKE 'document_payments'");
        if ($payRes && $payRes->num_rows > 0 && $ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $extraPays = db_all(
                "SELECT document_id, amount, currency FROM document_payments WHERE document_id IN ($ph)",
                str_repeat('i', count($ids)),
                $ids
            );
            foreach ($extraPays as $p) {
                $rid = (int) $p['document_id'];
                if (!isset($byId[$rid])) {
                    continue;
                }
                $to = doc_currency($byId[$rid]);
                $paidBy[$rid] = ($paidBy[$rid] ?? 0) + convert_money((float) ($p['amount'] ?? 0), doc_currency($p), $to);
            }
        }
    } catch (Throwable $e) {
        // ignore if payments table not migrated yet
    }
    foreach ($rows as &$row) {
        $agg = $byDoc[(int) $row['id']] ?? ['net' => 0, 'taxed_net' => 0];
        $net = round((float) $agg['net'], 2);
        $vat = round((float) $agg['taxed_net'] * (float) ($row['vat_rate'] ?? 0), 2);
        $row['totals'] = ['net' => $net, 'vat' => $vat, 'total' => round($net + $vat, 2)];
        if ($row['kind'] === 'invoice' || $row['kind'] === 'expense') {
            $row['paid'] = round_money($paidBy[(int) $row['id']] ?? 0.0, doc_currency($row));
            $row['balance'] = max(0, round((float) $row['totals']['total'] - (float) $row['paid'], 2));
        } else {
            $received = (float) ($row['allocated_amount'] ?? 0);
            $charge = (float) $row['totals']['total'];
            if ($received <= 0 || ($charge > 0 && $received > $charge + 0.009)) {
                $received = $charge;
            }
            $row['paid'] = $received;
            $row['balance'] = 0.0;
        }
    }
    unset($row);
    return $rows;
}

function parse_paid_term(string $raw): float
{
    $raw = str_replace([',', ' '], '', $raw);
    if ($raw === '' || !is_numeric($raw)) {
        return 0.0;
    }
    $n = round((float) $raw, 2);
    return $n < 0 ? 0.0 : $n;
}

function normalize_paid_unit(string $unit): string
{
    return in_array($unit, ['weeks', 'months', 'years'], true) ? $unit : 'months';
}

function clamp_paid_term(float $term, string $unit): float
{
    $max = match (normalize_paid_unit($unit)) {
        'years' => 20.0,
        'weeks' => 520.0,
        default => 120.0,
    };
    return min($term, $max);
}

function format_paid_term_number(float $n): string
{
    if (abs($n - round($n)) < 0.001) {
        return (string) (int) round($n);
    }
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

function compute_expiry_date(string $from, float $term, string $unit): ?string
{
    if ($term <= 0) {
        return null;
    }
    $unit = normalize_paid_unit($unit);
    $dt = DateTime::createFromFormat('Y-m-d', substr($from, 0, 10));
    if (!$dt) {
        return null;
    }
    if ($unit === 'weeks') {
        $days = (int) round($term * 7);
        if ($days < 1) {
            return null;
        }
        $dt->modify('+' . $days . ' days');
        return $dt->format('Y-m-d');
    }
    $whole = (int) floor($term);
    $frac = $term - $whole;
    $span = $unit === 'years' ? 'years' : 'months';
    if ($whole > 0) {
        $dt->modify('+' . $whole . ' ' . $span);
    }
    if ($frac > 0.0001) {
        $days = (int) round($frac * ($unit === 'years' ? 365 : 30));
        if ($days > 0) {
            $dt->modify('+' . $days . ' days');
        }
    }
    if ($whole < 1 && $frac <= 0.0001) {
        return null;
    }
    return $dt->format('Y-m-d');
}

/**
 * How much of the quoted term is activated by amount paid / fee.
 * Example: fee 200000, paid 60000, term 1 year → 0.3 years (3.6 months).
 */
function compute_activated_term(float $feeAmount, float $feePaid, float $fullTerm): float
{
    $fullTerm = max(0.0, $fullTerm);
    if ($fullTerm <= 0.0001) {
        return 0.0;
    }
    $feePaid = max(0.0, $feePaid);
    if ($feePaid <= 0.009) {
        return 0.0;
    }
    $feeAmount = max(0.0, $feeAmount);
    if ($feeAmount <= 0.009) {
        // No fee quoted: any payment activates the full term.
        return $fullTerm;
    }
    $ratio = min(1.0, $feePaid / $feeAmount);
    return round($fullTerm * $ratio, 4);
}

/** Expiry from start date using only the share of term covered by amount paid. */
function compute_fee_expiry_date(string $from, float $fullTerm, string $unit, float $feeAmount, float $feePaid): ?string
{
    $activated = compute_activated_term($feeAmount, $feePaid, $fullTerm);
    if ($activated <= 0.0001) {
        return null;
    }
    return compute_expiry_date($from, $activated, $unit);
}

function company_activated_term(array $company): float
{
    return compute_activated_term(
        company_fee_amount($company),
        company_fee_paid($company),
        (float) ($company['paid_term'] ?? 0)
    );
}

/**
 * Human span between two dates: "2 months, 10 days" (no decimals like 2.3 months).
 */
function format_date_span_parts(?string $from, ?string $to): string
{
    $from = $from !== null ? substr(trim($from), 0, 10) : '';
    $to = $to !== null ? substr(trim($to), 0, 10) : '';
    if ($from === '' || $to === '') {
        return '';
    }
    $a = DateTime::createFromFormat('Y-m-d', $from);
    $b = DateTime::createFromFormat('Y-m-d', $to);
    if (!$a || !$b) {
        return '';
    }
    $a->setTime(0, 0, 0);
    $b->setTime(0, 0, 0);
    if ($b < $a) {
        [$a, $b] = [$b, $a];
    }
    if ($a == $b) {
        return '0 days';
    }
    $diff = $a->diff($b);
    $parts = [];
    if ($diff->y > 0) {
        $parts[] = $diff->y . ($diff->y === 1 ? ' year' : ' years');
    }
    if ($diff->m > 0) {
        $parts[] = $diff->m . ($diff->m === 1 ? ' month' : ' months');
    }
    if ($diff->d > 0 || !$parts) {
        $parts[] = $diff->d === 1 ? '1 day' : $diff->d . ' days';
    }
    if (count($parts) === 1) {
        return $parts[0];
    }
    if (count($parts) === 2) {
        return $parts[0] . ', ' . $parts[1];
    }
    return $parts[0] . ', ' . $parts[1] . ', ' . $parts[2];
}

function company_activated_term_label(array $company): string
{
    $full = (float) ($company['paid_term'] ?? 0);
    $unit = normalize_paid_unit((string) ($company['paid_unit'] ?? 'months'));
    $activated = company_activated_term($company);
    if ($full <= 0 || $activated <= 0) {
        return 'Not activated';
    }
    $from = trim((string) ($company['paid_from'] ?? ''));
    if ($from === '' || !DateTime::createFromFormat('Y-m-d', substr($from, 0, 10))) {
        $from = date('Y-m-d');
    }
    $end = company_expires_on($company);
    if (!$end) {
        $end = compute_fee_expiry_date(
            $from,
            $full,
            $unit,
            company_fee_amount($company),
            company_fee_paid($company)
        );
    }
    $span = format_date_span_parts($from, $end);
    if ($span === '') {
        return 'Not activated';
    }
    $fee = company_fee_amount($company);
    $paid = company_fee_paid($company);
    if ($fee > 0.009 && $paid + 0.009 < $fee) {
        $fullShown = format_paid_term_number($full);
        $fullWord = match ($unit) {
            'weeks' => (abs($full - 1) < 0.001 ? 'week' : 'weeks'),
            'years' => (abs($full - 1) < 0.001 ? 'year' : 'years'),
            default => (abs($full - 1) < 0.001 ? 'month' : 'months'),
        };
        return $span . ' of ' . $fullShown . ' ' . $fullWord;
    }
    return $span;
}

/**
 * Extend a company's paid expiry by whole days (grace / chase). Does not change fee paid.
 *
 * @return array{ok:bool,error?:string,expires_at?:string,days?:int}
 */
function company_extend_expiry_days(int $companyId, int $days): array
{
    if ($companyId < 1) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    $days = (int) $days;
    if ($days === 0) {
        return ['ok' => false, 'error' => 'Enter how many days to add (or remove with a negative number).'];
    }
    if ($days > 366 || $days < -366) {
        return ['ok' => false, 'error' => 'Use between -366 and 366 days.'];
    }
    $co = db_one('SELECT id, name, expires_at, paid_from FROM companies WHERE id = ?', 'i', [$companyId]);
    if (!$co) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    $base = company_expires_on($co);
    $today = date('Y-m-d');
    if (!$base || $base < $today) {
        // Expired or unset: count from today so +7 grants a week of access now.
        $base = $today;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $base);
    if (!$dt) {
        return ['ok' => false, 'error' => 'Could not read the current expiry date.'];
    }
    $dt->modify(($days >= 0 ? '+' : '') . $days . ' days');
    $next = $dt->format('Y-m-d');
    $remindClear = function_exists('db_has_column') && db_has_column(db(), 'companies', 'fee_remind_sent')
        ? ', fee_remind_sent=NULL'
        : '';
    if (function_exists('db_has_column') && db_has_column(db(), 'companies', 'sms_remind_sent')) {
        $remindClear .= ', sms_remind_sent=NULL';
    }
    if (function_exists('db_has_column') && db_has_column(db(), 'companies', 'sms_expired_for')) {
        $remindClear .= ', sms_expired_for=NULL, sms_expired_sent_at=NULL, sms_expired_tried_at=NULL';
    }
    if (function_exists('db_has_column') && db_has_column(db(), 'companies', 'renewal_invoice_for')) {
        $remindClear .= ', renewal_invoice_for=NULL, renewal_invoice_sent_at=NULL';
    }
    db_exec(
        'UPDATE companies SET expires_at=?, renewal_notice_sent_at=NULL' . $remindClear . ' WHERE id=?',
        'si',
        [$next, $companyId]
    );
    return ['ok' => true, 'expires_at' => $next, 'days' => $days];
}

/** Paid term ended (non-testing desks with an expiry date). */
function company_fee_expired(?array $company): bool
{
    if (!$company) {
        return false;
    }
    if (function_exists('company_is_testing') && company_is_testing($company)) {
        return false;
    }
    $days = company_days_left(company_expires_on($company));
    return $days !== null && $days < 0;
}

/** Testing ended or paid term ended - desk should show the subscribe gate. */
function company_access_expired(?array $company): bool
{
    if (!$company) {
        return false;
    }
    if (function_exists('company_is_testing') && company_is_testing($company)
        && function_exists('company_testing_expired') && company_testing_expired($company)) {
        return true;
    }
    return company_fee_expired($company);
}

/** Client already used their one-time 2-day grace request. */
function company_expiry_grace_used(?array $company): bool
{
    if (!$company) {
        return false;
    }
    return trim((string) ($company['expiry_grace_at'] ?? '')) !== '';
}

/**
 * Grant a one-time +2 day extension after expiry (testing or paid).
 *
 * @return array{ok:bool,error?:string,expires_at?:string}
 */
function company_request_expiry_grace(int $companyId): array
{
    if ($companyId < 1) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    if (function_exists('folio_ensure_expiry_grace')) {
        folio_ensure_expiry_grace(db());
    }
    $co = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$companyId]);
    if (!$co) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    if (!company_access_expired($co)) {
        return ['ok' => false, 'error' => 'This desk is still active.'];
    }
    if (company_expiry_grace_used($co)) {
        return ['ok' => false, 'error' => 'The 2-day request was already used. Please subscribe to continue.'];
    }
    $isTesting = function_exists('company_is_testing') && company_is_testing($co);
    if ($isTesting) {
        if (!function_exists('sales_adjust_testing_days')) {
            return ['ok' => false, 'error' => 'Could not extend testing.'];
        }
        $done = sales_adjust_testing_days($companyId, 2);
        if (empty($done['ok'])) {
            return ['ok' => false, 'error' => (string) ($done['error'] ?? 'Could not extend testing.')];
        }
        $stamp = (string) ($done['expires_at'] ?? '');
    } else {
        $done = company_extend_expiry_days($companyId, 2);
        if (empty($done['ok'])) {
            return ['ok' => false, 'error' => (string) ($done['error'] ?? 'Could not extend access.')];
        }
        $stamp = (string) ($done['expires_at'] ?? '');
    }
    $hasCol = function_exists('db_has_column') && db_has_column(db(), 'companies', 'expiry_grace_at');
    if ($hasCol) {
        db_exec('UPDATE companies SET expiry_grace_at = NOW() WHERE id = ?', 'i', [$companyId]);
    }
    if (function_exists('current_company')) {
        current_company(true);
    }
    $name = trim((string) ($co['name'] ?? 'Company'));
    if (function_exists('notify_platform')) {
        $kind = $isTesting ? 'testing' : 'subscription';
        $html = '<p style="margin:0"><strong>' . h($name) . '</strong> requested a one-time 2-day extension after '
            . h($kind) . ' expiry.</p>'
            . '<p style="margin:10px 0 0">New end: <strong>' . h($stamp !== '' ? $stamp : 'updated') . '</strong>. '
            . 'Please follow up so they subscribe (installments are fine).</p>';
        $text = $name . ' requested a one-time 2-day extension after ' . $kind
            . ' expiry. New end: ' . ($stamp !== '' ? $stamp : 'updated') . '.';
        notify_platform('2-day grace: ' . $name, $html, $text);
    }
    return ['ok' => true, 'expires_at' => $stamp];
}

function company_subscribe_whatsapp_url(?array $company = null): string
{
    $name = trim((string) ($company['name'] ?? ''));
    $msg = $name !== ''
        ? 'Hello Vellisys, I want to subscribe / renew for ' . $name . '. I can pay in installments if needed.'
        : 'Hello Vellisys, I want to subscribe / renew. I can pay in installments if needed.';
    $phone = company_subscribe_admin_phone();
    if ($phone !== '' && function_exists('phone_whatsapp_href')) {
        return phone_whatsapp_href($phone, $msg);
    }
    return function_exists('public_packages_url') ? public_packages_url() : url('index.php#pricing');
}

/** Pesapal merchant label shown to clients (Vellisys pays through Front Star). */
function pesapal_merchant_display_name(): string
{
    return 'FRONT STAR DIGITAL INNOVATIONS';
}

function company_subscribe_admin_phone(): string
{
    return '+256779971024';
}

/**
 * Allowed renewal spans as approximate day keys (1 / 3 / 6 / 12 calendar months).
 * Stored on website_orders.renew_days; applied as calendar months on payment.
 *
 * @return list<int>
 */
function company_renewal_day_options(): array
{
    return [30, 90, 180, 365];
}

/** @return list<int> Calendar-month options shown in Add time / expired gate. */
function company_renewal_month_options(): array
{
    return [1, 3, 6, 12];
}

/** Map UI months → day key used for pricing + renew_days storage. */
function company_renewal_months_to_days(int $months): int
{
    return match ($months) {
        1 => 30,
        3 => 90,
        6 => 180,
        12 => 365,
        default => max(1, $months * 30),
    };
}

/** Map stored day key → calendar months (null = legacy day-only order). */
function company_renewal_days_to_months(int $days): ?int
{
    return match ($days) {
        30 => 1,
        90 => 3,
        180 => 6,
        365 => 12,
        default => null,
    };
}

/** Human label for a renewal day key / legacy day count. */
function company_renewal_period_label(int $days): string
{
    return match ($days) {
        30 => '1 month',
        90 => '3 months',
        180 => '6 months',
        365 => '1 year',
        default => $days . ' day' . ($days === 1 ? '' : 's'),
    };
}

function company_quoted_term_days(array $company): int
{
    $term = max(0.0, (float) ($company['paid_term'] ?? 0));
    $unit = function_exists('normalize_paid_unit')
        ? normalize_paid_unit((string) ($company['paid_unit'] ?? 'years'))
        : 'years';
    if ($term <= 0.0001) {
        return 365;
    }
    $days = match ($unit) {
        'weeks' => (int) round($term * 7),
        'months' => (int) round($term * 30),
        default => (int) round($term * 365),
    };
    return max(1, $days);
}

/**
 * Price a renewal span from the company's quoted fee (installments = fewer days).
 *
 * @return array{ok:bool,error?:string,days?:int,amount?:float,amount_ugx?:float,currency?:string,daily?:float}
 */
function company_renewal_quote(array $company, int $days): array
{
    $allowed = company_renewal_day_options();
    if (!in_array($days, $allowed, true)) {
        return ['ok' => false, 'error' => 'Pick a renewal period (1, 3, 6 months or 1 year).'];
    }
    $currency = function_exists('company_fee_currency')
        ? company_fee_currency($company)
        : 'UGX';
    $fee = function_exists('company_fee_amount') ? company_fee_amount($company) : 0.0;
    $termDays = company_quoted_term_days($company);
    if ($fee <= 0.009) {
        $planKey = (string) ($company['plan'] ?? 'sme');
        $pkg = function_exists('pricing_package') ? pricing_package($planKey) : null;
        if (!$pkg && function_exists('pricing_package')) {
            $pkg = pricing_package('sme');
        }
        $feeUgx = (float) ($pkg['price_ugx'] ?? 200000);
        $termDays = 365;
        if (strtoupper($currency) === 'UGX') {
            $fee = $feeUgx;
        } elseif (function_exists('pricing_convert_ugx')) {
            $fee = pricing_convert_ugx($feeUgx, $currency);
        } else {
            $fee = $feeUgx;
            $currency = 'UGX';
        }
    }
    $daily = $fee / max(1, $termDays);
    $amount = round($daily * $days, 0);
    if ($amount < 500) {
        $amount = 500.0;
    }
    $amountUgx = $amount;
    if (strtoupper($currency) !== 'UGX' && function_exists('platform_convert')) {
        $amountUgx = (float) platform_convert($amount, $currency, 'UGX');
    }
    return [
        'ok' => true,
        'days' => $days,
        'amount' => $amount,
        'amount_ugx' => round($amountUgx, 2),
        'currency' => strtoupper($currency),
        'daily' => round($daily, 4),
    ];
}

function order_is_renewal(?array $order): bool
{
    if (!$order) {
        return false;
    }
    if (strtolower(trim((string) ($order['purpose'] ?? ''))) === 'renewal') {
        return true;
    }
    return (int) ($order['renew_days'] ?? 0) > 0 && (int) ($order['company_id'] ?? 0) > 0;
}

/**
 * @return array{ok:bool,error?:string,order?:array}
 */
function create_company_renewal_order(array $company, array $user, int $days): array
{
    if (function_exists('folio_ensure_renewal_orders')) {
        folio_ensure_renewal_orders(db());
    }
    $quote = company_renewal_quote($company, $days);
    if (empty($quote['ok'])) {
        return ['ok' => false, 'error' => (string) ($quote['error'] ?? 'Could not price renewal.')];
    }
    $cid = (int) ($company['id'] ?? 0);
    if ($cid < 1) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    $planKey = (string) ($company['plan'] ?? 'sme');
    if (function_exists('pricing_package') && !pricing_package($planKey)) {
        $planKey = 'sme';
    }
    $name = trim((string) ($user['name'] ?? '')) ?: 'Accounts';
    $email = strtolower(trim((string) ($user['email'] ?? '')));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Your login email is missing. Contact support.'];
    }
    $phone = '';
    try {
        $brand = db_one('SELECT phone FROM branding WHERE company_id = ?', 'i', [$cid]);
        $phone = trim((string) ($brand['phone'] ?? ''));
    } catch (Throwable $e) {
        $phone = '';
    }
    if ($phone === '') {
        $phone = company_subscribe_admin_phone();
    }
    $now = function_exists('desk_now') ? desk_now()->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
    $publicId = function_exists('order_public_id') ? order_public_id() : bin2hex(random_bytes(8));
    $ref = function_exists('order_merchant_ref') ? order_merchant_ref() : ('VS-R' . strtoupper(bin2hex(random_bytes(5))));
    $companyName = trim((string) ($company['name'] ?? 'Company'));
    $amount = (float) $quote['amount'];
    $amountUgx = (float) $quote['amount_ugx'];
    $currency = (string) $quote['currency'];
    try {
        $newId = db_exec(
            'INSERT INTO website_orders (public_id, merchant_ref, plan, stock_addon, currency, amount, amount_ugx, name, company, email, phone, city, country, status, purpose, renew_days, company_id, created_at, updated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            'sssisddssssssssiiss',
            [
                $publicId,
                $ref,
                $planKey,
                1,
                $currency,
                $amount,
                $amountUgx,
                $name,
                $companyName,
                $email,
                $phone,
                '',
                'Uganda',
                'draft',
                'renewal',
                $days,
                $cid,
                $now,
                $now,
            ]
        );
    } catch (Throwable $e) {
        // Fallback without purpose columns if migrate lagging.
        try {
            $newId = db_exec(
                'INSERT INTO website_orders (public_id, merchant_ref, plan, stock_addon, currency, amount, amount_ugx, name, company, email, phone, city, country, status, company_id, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                'sssisddsssssssiiss',
                [
                    $publicId, $ref, $planKey, 1, $currency, $amount, $amountUgx, $name, $companyName,
                    $email, $phone, '', 'Uganda', 'draft', $cid, $now, $now,
                ]
            );
            if ($newId > 0 && function_exists('db_has_column') && db_has_column(db(), 'website_orders', 'purpose')) {
                db_exec('UPDATE website_orders SET purpose=?, renew_days=? WHERE id=?', 'sii', ['renewal', $days, $newId]);
            }
        } catch (Throwable $e2) {
            return ['ok' => false, 'error' => 'Could not start payment. Try again or call support.'];
        }
    }
    $order = db_one('SELECT * FROM website_orders WHERE id = ?', 'i', [(int) $newId]);
    if (!$order) {
        return ['ok' => false, 'error' => 'Could not start payment. Try again or call support.'];
    }
    return ['ok' => true, 'order' => $order];
}

/**
 * Activate paid renewal days on the company desk.
 *
 * @return array{ok:bool,error?:string,expires_at?:string}
 */
function apply_company_renewal_payment(array $order): array
{
    $cid = (int) ($order['company_id'] ?? 0);
    $days = (int) ($order['renew_days'] ?? 0);
    $amount = round((float) ($order['amount'] ?? 0), 2);
    $currency = strtoupper(trim((string) ($order['currency'] ?? 'UGX')));
    if ($cid < 1 || $days < 1 || $amount <= 0.009) {
        return ['ok' => false, 'error' => 'Renewal order is incomplete.'];
    }
    $co = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]);
    if (!$co) {
        return ['ok' => false, 'error' => 'Company not found.'];
    }
    $today = date('Y-m-d');
    $base = function_exists('company_expires_on') ? company_expires_on($co) : trim((string) ($co['expires_at'] ?? ''));
    if (!$base || $base < $today) {
        $base = $today;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $base);
    if (!$dt) {
        $dt = new DateTime($today);
    }
    // Month options (30/90/180/365) stack as calendar months; legacy day orders keep +N days.
    $months = function_exists('company_renewal_days_to_months')
        ? company_renewal_days_to_months($days)
        : null;
    if ($months !== null && $months > 0) {
        $dt->modify('+' . $months . ' months');
    } else {
        $dt->modify('+' . $days . ' days');
    }
    $expires = $dt->format('Y-m-d');
    $feeAmount = function_exists('company_fee_amount') ? company_fee_amount($co) : (float) ($co['fee_amount'] ?? 0);
    $newPaid = round((function_exists('company_fee_paid') ? company_fee_paid($co) : (float) ($co['fee_paid'] ?? 0)) + $amount, 2);
    if ($feeAmount < $newPaid) {
        $feeAmount = $newPaid;
    }
    if ($feeAmount <= 0.009) {
        $feeAmount = $newPaid;
    }
    $paidFrom = trim((string) ($co['paid_from'] ?? ''));
    if ($paidFrom === '' || $paidFrom < $today) {
        $paidFrom = $today;
    }
    $term = (float) ($co['paid_term'] ?? 0);
    $unit = function_exists('normalize_paid_unit')
        ? normalize_paid_unit((string) ($co['paid_unit'] ?? 'years'))
        : 'years';
    if ($term <= 0.0001) {
        $term = 1;
        $unit = 'years';
    }
    $remindClear = function_exists('db_has_column') && db_has_column(db(), 'companies', 'fee_remind_sent')
        ? ', fee_remind_sent=NULL'
        : '';
    if (function_exists('db_has_column') && db_has_column(db(), 'companies', 'sms_remind_sent')) {
        $remindClear .= ', sms_remind_sent=NULL';
    }
    // Re-arm account-expired SMS / renewal invoice for the next term.
    if (function_exists('db_has_column') && db_has_column(db(), 'companies', 'sms_expired_for')) {
        $remindClear .= ', sms_expired_for=NULL, sms_expired_sent_at=NULL, sms_expired_tried_at=NULL';
    }
    if (function_exists('db_has_column') && db_has_column(db(), 'companies', 'renewal_invoice_for')) {
        $remindClear .= ', renewal_invoice_for=NULL, renewal_invoice_sent_at=NULL';
    }
    $testingClear = '';
    if (function_exists('company_is_testing') && company_is_testing($co)) {
        $testingClear = ', testing_mode=0, testing_owner_id=NULL, testing_expires_at=NULL, status=\'live\'';
    } elseif (($co['status'] ?? '') === 'onboarding') {
        $testingClear = ', status=\'live\'';
    }
    db_exec(
        'UPDATE companies SET paid_term=?, paid_unit=?, paid_from=?, expires_at=?, renewal_notice_sent_at=NULL'
        . $remindClear . $testingClear . ', fee_amount=?, fee_paid=?, fee_currency=? WHERE id=?',
        'dsssddsi',
        [$term, $unit, $paidFrom, $expires, $feeAmount, $newPaid, $currency !== '' ? $currency : 'UGX', $cid]
    );
    if (function_exists('sync_company_fee_ledger')) {
        sync_company_fee_ledger($cid, $newPaid, $currency !== '' ? $currency : 'UGX', 'Pesapal renewal · ' . $days . ' days');
    } elseif (function_exists('record_platform_fee')) {
        record_platform_fee($cid, $amount, $currency !== '' ? $currency : 'UGX', 'renewal', 'Pesapal renewal · ' . $days . ' days');
    }
    if (function_exists('company_mark_onboard_step')) {
        company_mark_onboard_step($cid, 'paid_term');
        company_mark_onboard_step($cid, 'package_paid');
    }
    $fresh = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]) ?: $co;
    if (function_exists('desk_notify_fee_payment')) {
        desk_notify_fee_payment($cid, $amount, $currency !== '' ? $currency : 'UGX', $fresh);
    }
    // Vellisys payment receipt to the company / payer after Pesapal renews access.
    if (function_exists('send_payment_receipt')) {
        try {
            $receipt = send_payment_receipt(
                $fresh,
                ['id' => 0],
                $amount,
                [
                    'email' => (string) ($order['email'] ?? ''),
                    'name' => (string) ($order['name'] ?? ''),
                ]
            );
            if (empty($receipt['ok']) && empty($receipt['status']) && function_exists('notify_platform')) {
                notify_platform(
                    'Renewal receipt missing: ' . trim((string) ($co['name'] ?? 'Company')),
                    '<p style="margin:0">Pesapal renewal for <strong>' . h((string) ($co['name'] ?? '')) . '</strong> succeeded, but the payment receipt was not emailed: '
                        . h((string) ($receipt['error'] ?? 'no contact email')) . '.</p>',
                    'Renewal receipt not emailed for ' . (string) ($co['name'] ?? '') . '.'
                );
            }
        } catch (Throwable $e) {
            if (function_exists('notify_platform')) {
                notify_platform(
                    'Renewal receipt error: ' . trim((string) ($co['name'] ?? 'Company')),
                    '<p style="margin:0">Pesapal renewal succeeded; receipt email failed: ' . h($e->getMessage()) . '.</p>',
                    'Renewal receipt email failed for ' . (string) ($co['name'] ?? '') . '.'
                );
            }
        }
    }
    if (function_exists('current_company')) {
        current_company(true);
    }
    if (function_exists('notify_platform')) {
        $cname = trim((string) ($co['name'] ?? 'Company'));
        $html = '<p style="margin:0"><strong>' . h($cname) . '</strong> paid a Pesapal renewal for <strong>'
            . (int) $days . ' days</strong> (' . h(money($amount, $currency !== '' ? $currency : 'UGX')) . ').</p>'
            . '<p style="margin:10px 0 0">Access until <strong>' . h(format_date($expires)) . '</strong>. Merchant: '
            . h(pesapal_merchant_display_name()) . '.</p>';
        $text = $cname . ' paid Pesapal renewal for ' . $days . ' days until ' . $expires . '.';
        notify_platform('Renewal paid: ' . $cname, $html, $text);
    }
    return ['ok' => true, 'expires_at' => $expires];
}

/**
 * Reminder milestones before fee expiry (days left).
 *
 * @return list<int>
 */
function company_expiry_remind_days(): array
{
    return [15, 10, 5, 2];
}

/**
 * Which reminder bucket applies for a days-left value (null if none).
 */
function company_expiry_remind_milestone(?int $daysLeft): ?int
{
    if ($daysLeft === null || $daysLeft < 0) {
        return null;
    }
    foreach (company_expiry_remind_days() as $m) {
        // Inclusive upper bound for each step until the next tighter milestone.
        if ($m === 15 && $daysLeft <= 15 && $daysLeft > 10) {
            return 15;
        }
        if ($m === 10 && $daysLeft <= 10 && $daysLeft > 5) {
            return 10;
        }
        if ($m === 5 && $daysLeft <= 5 && $daysLeft > 2) {
            return 5;
        }
        if ($m === 2 && $daysLeft <= 2) {
            return 2;
        }
    }
    return null;
}

/** @return list<int> */
function company_fee_remind_sent_list(array $company): array
{
    $raw = trim((string) ($company['fee_remind_sent'] ?? ''));
    if ($raw === '') {
        return [];
    }
    $out = [];
    foreach (explode(',', $raw) as $bit) {
        $n = (int) trim($bit);
        if (in_array($n, company_expiry_remind_days(), true)) {
            $out[] = $n;
        }
    }
    return array_values(array_unique($out));
}

function company_fee_remind_mark_sent(int $companyId, int $daysBefore): void
{
    if ($companyId < 1 || !in_array($daysBefore, company_expiry_remind_days(), true)) {
        return;
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'companies', 'fee_remind_sent')) {
        return;
    }
    try {
        $co = db_one('SELECT fee_remind_sent FROM companies WHERE id = ?', 'i', [$companyId]);
        $have = $co ? company_fee_remind_sent_list($co) : [];
        if (in_array($daysBefore, $have, true)) {
            return;
        }
        $have[] = $daysBefore;
        sort($have);
        db_exec(
            'UPDATE companies SET fee_remind_sent=? WHERE id=?',
            'si',
            [implode(',', $have), $companyId]
        );
    } catch (Throwable $e) {
        // Column may be missing on very old installs mid-migrate.
    }
}

/**
 * Notify desk users that a Vellisys fee payment was received.
 */
function desk_notify_fee_payment(int $companyId, float $payAmount, string $currency, ?array $company = null): void
{
    if ($companyId < 1 || $payAmount <= 0.009) {
        return;
    }
    $company = $company ?: db_one('SELECT * FROM companies WHERE id = ?', 'i', [$companyId]);
    if (!$company) {
        return;
    }
    $currency = normalize_currency($currency, company_fee_currency($company));
    $amountLabel = function_exists('money') ? money($payAmount, $currency) : (string) $payAmount;
    $activated = company_activated_term_label(array_merge($company, [
        'fee_paid' => company_fee_paid($company),
        'fee_amount' => company_fee_amount($company),
    ]));
    $expires = company_expires_on($company);
    $meta = $amountLabel . ' received · activated ' . $activated;
    if ($expires) {
        $meta .= ' · until ' . format_date($expires);
    }
    $balance = company_fee_balance($company);
    if ($balance > 0.009) {
        $meta .= ' · balance ' . money($balance, $currency);
    }
    $href = function_exists('settings_section_url') ? settings_section_url('finances') : url('settings.php?section=finances');
    $key = 'fee-pay:' . $companyId . ':' . substr(sha1($amountLabel . '|' . ($expires ?: '') . '|' . (string) company_fee_paid($company)), 0, 10);
    if (function_exists('push_notify_item')) {
        push_notify_item([
            'title' => 'Payment received',
            'meta' => $meta,
            'href' => $href,
            'key' => $key,
        ], 'company', $companyId);
    }
    // EgoSMS payment-received text (same moment as in-app/push + receipt email paths).
    if (function_exists('sms_notify_payment_received')) {
        try {
            sms_notify_payment_received($companyId, $payAmount, $currency, $company);
        } catch (Throwable $e) {
        }
    }
}

/**
 * In-app + push reminders at 15 / 10 / 5 / 2 days before fee expiry.
 *
 * @return list<array<string,mixed>>
 */
function desk_fee_expiry_notifications(?array $company = null, int $limit = 4): array
{
    $company = $company ?: (function_exists('current_company') ? current_company() : null);
    if (!$company || (function_exists('company_is_testing') && company_is_testing($company))) {
        return [];
    }
    $days = company_days_left(company_expires_on($company));
    $milestone = company_expiry_remind_milestone($days);
    if ($milestone === null) {
        return [];
    }
    $cid = (int) ($company['id'] ?? 0);
    $expires = company_expires_on($company);
    $title = $milestone === 2
        ? ($days === 0 ? 'Desk access ends today' : ($days === 1 ? '1 day left on your desk' : $milestone . ' days left on your desk'))
        : ($milestone . ' days left - renew to keep access');
    $meta = 'Pay the balance to extend. Expires ' . ($expires ? format_date($expires) : 'soon');
    $balance = company_fee_balance($company);
    if ($balance > 0.009) {
        $meta .= ' · balance ' . money($balance, company_fee_currency($company));
    }
    $key = 'fee-remind:' . $milestone . ':' . $cid;
    // Push once per milestone for this term.
    $sent = company_fee_remind_sent_list($company);
    if ($cid > 0 && !in_array($milestone, $sent, true) && function_exists('push_notify_item')) {
        push_notify_item([
            'title' => $title,
            'meta' => $meta,
            'href' => settings_section_url('finances'),
            'key' => $key,
        ], 'company', $cid);
        company_fee_remind_mark_sent($cid, $milestone);
    }
    return [[
        'type' => 'fee_remind',
        'tone' => $milestone <= 5 ? 'urgent' : 'warn',
        'title' => $title,
        'meta' => $meta,
        'href' => settings_section_url('finances'),
        'key' => $key,
        'sort' => '0-fee-remind-' . sprintf('%02d', $milestone),
    ]];
}

/**
 * Recent fee payments for the desk bell (from platform ledger).
 *
 * @return list<array<string,mixed>>
 */
function desk_fee_payment_notifications(int $companyId, int $limit = 5): array
{
    if ($companyId < 1) {
        return [];
    }
    try {
        $rows = db_all(
            "SELECT id, amount, currency, occurred_at, note
             FROM platform_fee_ledger
             WHERE company_id = ? AND amount > 0.009
               AND occurred_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
             ORDER BY id DESC LIMIT " . max(1, min(20, $limit)),
            'i',
            [$companyId]
        );
    } catch (Throwable $e) {
        return [];
    }
    $out = [];
    foreach ($rows as $r) {
        $id = (int) ($r['id'] ?? 0);
        $amt = (float) ($r['amount'] ?? 0);
        $ccy = (string) ($r['currency'] ?? 'USD');
        $when = function_exists('format_when')
            ? format_when($r['occurred_at'] ?? null)
            : trim((string) ($r['occurred_at'] ?? ''));
        $out[] = [
            'type' => 'fee_payment',
            'tone' => 'info',
            'title' => 'Payment received',
            'meta' => money($amt, $ccy) . ($when !== '' ? ' · ' . $when : ''),
            'href' => settings_section_url('finances'),
            'key' => 'fee-pay-ledger:' . $id,
            'sort' => '0-fee-pay-' . sprintf('%010d', 1000000000 - $id),
        ];
    }
    return $out;
}

function desk_welcome_pending(?array $user): bool
{
    if (!$user || ($user['role'] ?? '') === 'platform') {
        return false;
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'users', 'welcome_pop_seen_at')) {
        return false;
    }
    if (trim((string) ($user['welcome_pop_seen_at'] ?? '')) !== '') {
        return false;
    }
    return !empty($_SESSION['desk_welcome']) || trim((string) ($user['first_login_at'] ?? '')) !== '';
}

function mark_desk_welcome_seen(int $userId): void
{
    if ($userId < 1) {
        return;
    }
    if (!function_exists('db_has_column') || !db_has_column(db(), 'users', 'welcome_pop_seen_at')) {
        unset($_SESSION['desk_welcome']);
        return;
    }
    db_exec('UPDATE users SET welcome_pop_seen_at = NOW() WHERE id = ? AND welcome_pop_seen_at IS NULL', 'i', [$userId]);
    unset($_SESSION['desk_welcome']);
}

function handle_desk_welcome_dismiss(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || post('action') !== 'dismiss_desk_welcome') {
        return;
    }
    if (!csrf_valid()) {
        return;
    }
    $user = current_user();
    if (!$user || ($user['role'] ?? '') === 'platform') {
        return;
    }
    mark_desk_welcome_seen((int) ($user['id'] ?? 0));
    unset($_SESSION['branding_welcome']);
    $next = function_exists('desk_safe_next')
        ? desk_safe_next(post('next') ?: basename($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php'))
        : 'dashboard.php';
    redirect($next);
}

function handle_sms_announce_dismiss(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || post('action') !== 'dismiss_sms_announce') {
        return;
    }
    $user = current_user();
    if (!$user || ($user['role'] ?? '') === 'platform') {
        return;
    }
    if (!csrf_valid()) {
        flash('Please try again.', 'err');
        $next = function_exists('desk_safe_next')
            ? desk_safe_next(post('next') ?: basename($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php'))
            : 'dashboard.php';
        redirect($next);
    }
    if (function_exists('company_sms_announce_dismiss')) {
        company_sms_announce_dismiss((int) ($user['id'] ?? 0));
    }
    $next = function_exists('desk_safe_next')
        ? desk_safe_next(post('next') ?: basename($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php'))
        : 'dashboard.php';
    redirect($next);
}

function render_sms_announce_pop(array $user): void
{
    if (!function_exists('company_sms_announce_pending') || !company_sms_announce_pending($user)) {
        return;
    }
    // Welcome / expiry gates take priority on first paint.
    if (function_exists('desk_welcome_pending') && desk_welcome_pending($user)) {
        return;
    }
    $company = function_exists('current_company') ? current_company() : null;
    if ($company && function_exists('company_access_expired') && company_access_expired($company)) {
        return;
    }
    $price = function_exists('company_sms_unit_price') ? company_sms_unit_price() : 45;
    $here = basename($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php');
    $buyHref = url('company_sms_buy.php');
    ?>
  <div class="welcome-pop" data-sms-announce role="dialog" aria-modal="true" aria-labelledby="sms-announce-title">
    <div class="welcome-pop-card">
      <p class="welcome-kicker">New on your desk</p>
      <h2 id="sms-announce-title">Remind customers with SMS</h2>
      <p class="welcome-lead">
        Send short reminders on debtors, invoices, and payments - or compose your own.
        <strong>UGX <?= (int) $price ?></strong> per SMS. Credits stay on this desk.
      </p>
      <div class="welcome-actions">
        <a class="btn" href="<?= h($buyHref) ?>" data-sms-announce-buy><?= icon('wallet', 16) ?>Load SMS now</a>
        <form method="post" action="" data-sms-announce-later>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="dismiss_sms_announce">
          <input type="hidden" name="next" value="<?= h($here) ?>">
          <button class="btn ghost" type="submit">Later</button>
        </form>
      </div>
    </div>
  </div>
  <script>
  (function () {
    var root = document.querySelector('[data-sms-announce]');
    if (!root) return;
    function hide() {
      root.hidden = true;
      root.setAttribute('aria-hidden', 'true');
      root.style.display = 'none';
    }
    var later = root.querySelector('[data-sms-announce-later]');
    if (later) {
      later.addEventListener('submit', function () { hide(); });
    }
    var buy = root.querySelector('[data-sms-announce-buy]');
    if (buy) {
      buy.addEventListener('click', function () { hide(); });
    }
  })();
  </script>
    <?php
}

function handle_expired_account_actions(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    $action = post('action');
    if (!in_array($action, ['request_expiry_grace', 'start_renewal_pay', 'recheck_renewal_pay', 'resume_renewal_invoice'], true)) {
        return;
    }
    if (!csrf_valid()) {
        flash('Please try again.', 'err');
        redirect('dashboard.php');
    }
    $user = current_user();
    if (!$user || ($user['role'] ?? '') === 'platform' || (function_exists('platform_expiry_bypass') && platform_expiry_bypass())) {
        return;
    }
    $cid = (int) ($_SESSION['company_id'] ?? ($user['company_id'] ?? 0));
    if ($cid < 1) {
        return;
    }
    if ($action === 'request_expiry_grace') {
        $done = company_request_expiry_grace($cid);
        if (!empty($done['ok'])) {
            flash('2 days added. Please subscribe before this short extension ends - installments are fine.', 'ok');
        } else {
            flash((string) ($done['error'] ?? 'Could not add 2 days.'), 'err');
        }
        redirect('dashboard.php');
    }

    if ($action === 'recheck_renewal_pay' && function_exists('company_renewal_recheck_pending')) {
        $re = company_renewal_recheck_pending($cid);
        if ($re['paid'] > 0) {
            flash('Payment confirmed. Your desk access has been extended.', 'ok');
        } elseif ($re['checked'] > 0) {
            flash('No new Pesapal confirmation yet. If you paid, wait a minute and check again.', 'ok');
        } else {
            flash('No pending renewal payment to check.', 'ok');
        }
        redirect('dashboard.php');
    }

    if ($action === 'resume_renewal_invoice' && function_exists('company_renewal_open_invoice')) {
        $inv = company_renewal_open_invoice($cid);
        if (!$inv) {
            flash('No open renewal invoice. Choose days and pay below.', 'err');
            redirect('dashboard.php');
        }
        $pay = company_resume_renewal_payment($inv);
        if (!empty($pay['ok']) && trim((string) ($pay['redirect'] ?? '')) !== '') {
            redirect((string) $pay['redirect']);
        }
        flash((string) ($pay['error'] ?? 'Pesapal did not open. Try again.'), 'err');
        redirect('dashboard.php');
    }

    $company = db_one('SELECT * FROM companies WHERE id = ?', 'i', [$cid]);
    if (!$company || !company_access_expired($company)) {
        flash('This desk is already active. Use Settings → Finances → Add time to extend early.', 'ok');
        redirect('dashboard.php');
    }
    $days = (int) post('renew_days');
    if (!function_exists('company_start_renewal_checkout')) {
        flash('Payment is unavailable right now. Call ' . company_subscribe_admin_phone() . '.', 'err');
        redirect('dashboard.php');
    }
    $pay = company_start_renewal_checkout($company, $user, $days);
    if (empty($pay['ok']) || trim((string) ($pay['redirect'] ?? '')) === '') {
        flash((string) ($pay['error'] ?? 'Pesapal did not open. Call ' . company_subscribe_admin_phone() . '.'), 'err');
        redirect('dashboard.php');
    }
    redirect((string) $pay['redirect']);
}

function render_expired_account_pop(array $user): void
{
    if (!$user || ($user['role'] ?? '') === 'platform' || ($user['role'] ?? '') === 'sales_agent') {
        return;
    }
    if (function_exists('platform_expiry_bypass') && platform_expiry_bypass()) {
        return;
    }
    if (function_exists('sales_demo_active') && sales_demo_active()) {
        return;
    }
    $company = function_exists('current_company') ? current_company() : null;
    if (!$company || !company_access_expired($company)) {
        return;
    }
    $testing = function_exists('company_is_testing') && company_is_testing($company);
    $graceUsed = company_expiry_grace_used($company);
    $title = $graceUsed ? 'Your account has expired.' : ($testing ? 'Your testing has expired.' : 'Your account has expired.');
    $reason = $graceUsed
        ? 'Your subscription ended and the one-time 2-day request was already used.'
        : ($testing
            ? 'The free testing period for this desk has ended.'
            : 'The paid subscription for this desk has ended.');
    $adminPhone = company_subscribe_admin_phone();
    $wa = company_subscribe_whatsapp_url($company);
    $merchant = pesapal_merchant_display_name();
    $dayOpts = company_renewal_day_options();
    $quotes = [];
    foreach ($dayOpts as $d) {
        $q = company_renewal_quote($company, $d);
        if (!empty($q['ok'])) {
            $quotes[$d] = $q;
        }
    }
    $defaultDays = function_exists('company_renewal_default_days')
        ? company_renewal_default_days($company)
        : (isset($quotes[365]) ? 365 : (int) (array_key_first($quotes) ?: 365));
    if (!isset($quotes[$defaultDays])) {
        $defaultDays = (int) (array_key_first($quotes) ?: 365);
    }
    $openInvoice = function_exists('company_renewal_open_invoice')
        ? company_renewal_open_invoice((int) ($company['id'] ?? 0))
        : null;
    $pendingRenewals = function_exists('company_renewal_pending_orders')
        ? company_renewal_pending_orders((int) ($company['id'] ?? 0), 5)
        : [];
    ?>
  <div class="expired-gate" role="dialog" aria-modal="true" aria-labelledby="expired-account-title">
    <div class="expired-gate-card">
      <header class="expired-gate-head">
        <?= icon('alert', 18) ?>
        <h2 id="expired-account-title"><?= h($title) ?></h2>
      </header>
      <div class="expired-gate-body">
        <p>Your account has expired.</p>
        <p><strong>Reason:</strong> <?= h($reason) ?></p>
        <p>Subscribe to continue using your desk. You can pay in installments - choose a shorter period now and renew again later.</p>

        <?php if ($openInvoice): ?>
          <p class="expired-gate-merchant">
            A renewal invoice for <strong><?= h(company_renewal_period_label((int) ($openInvoice['renew_days'] ?? 0))) ?></strong>
            (<?= h(money((float) ($openInvoice['amount'] ?? 0), (string) ($openInvoice['currency'] ?? 'UGX'))) ?>)
            was emailed to your desk admin.
            <?php if (function_exists('company_renewal_pay_url')): ?>
              <a href="<?= h(company_renewal_pay_url($openInvoice)) ?>">Open invoice</a>
            <?php endif; ?>
          </p>
          <form method="post" class="expired-gate-inline" style="margin-bottom:12px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resume_renewal_invoice">
            <button class="btn" type="submit"><?= icon('wallet', 16) ?>Pay invoice with Pesapal</button>
          </form>
        <?php endif; ?>

        <?php if ($pendingRenewals): ?>
          <form method="post" style="margin-bottom:12px">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="recheck_renewal_pay">
            <button class="btn ghost" type="submit"><?= icon('clock', 16) ?>Check payment status</button>
          </form>
        <?php endif; ?>

        <div class="expired-gate-options">
          <section class="expired-gate-option">
            <h3>1. Call admin</h3>
            <p>Reach support at <a href="tel:+<?= h(phone_digits($adminPhone)) ?>"><strong><?= h($adminPhone) ?></strong></a> for help renewing.</p>
            <div class="expired-gate-inline">
              <a class="btn" href="tel:+<?= h(phone_digits($adminPhone)) ?>"><?= icon('phone', 16) ?>Call</a>
              <a class="btn ghost" href="<?= h($wa) ?>" target="_blank" rel="noopener"><?= icon('whatsapp', 16) ?>WhatsApp</a>
            </div>
          </section>

          <section class="expired-gate-option">
            <h3>2. Pay with Pesapal</h3>
            <p>Pay online and the system renews this desk automatically for the period you select (calendar months on top of remaining time).</p>
            <p class="expired-gate-merchant">Payment is received by <strong><?= h($merchant) ?></strong> (Pesapal merchant for Vellisys).</p>
            <?php if ($quotes): ?>
            <form method="post" class="expired-gate-pay" data-renew-pay="1">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="start_renewal_pay">
              <label for="renew_days">Subscribe for</label>
              <select id="renew_days" name="renew_days" required>
                <?php foreach ($quotes as $d => $q): ?>
                  <option value="<?= (int) $d ?>"<?= (int) $d === $defaultDays ? ' selected' : '' ?>>
                    <?= h(company_renewal_period_label((int) $d)) ?> · <?= h(money((float) $q['amount'], (string) $q['currency'])) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <button class="btn" type="submit"><?= icon('wallet', 16) ?>Pay and renew</button>
            </form>
            <?php else: ?>
              <p class="expired-gate-merchant">Payment options are unavailable. Please call <?= h($adminPhone) ?>.</p>
            <?php endif; ?>
          </section>
        </div>

        <?php if (!$graceUsed): ?>
          <p><strong>Need a short bridge?</strong> You may request 2 days once while you arrange payment.</p>
        <?php else: ?>
          <p><strong>Account expired.</strong> Subscribe to continue.</p>
        <?php endif; ?>
      </div>
      <footer class="expired-gate-foot">
        <?php if (!$graceUsed): ?>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="request_expiry_grace">
          <button class="btn ghost" type="submit"><?= icon('calendar', 16) ?>Request for 2 days</button>
        </form>
        <?php endif; ?>
        <a class="btn ghost" href="<?= h(url('logout.php')) ?>"><?= icon('logout', 16) ?>Log out</a>
      </footer>
    </div>
  </div>
    <?php
}

function render_desk_welcome_pop(array $user): void
{
    $company = function_exists('current_company') ? current_company() : null;
    if ($company && function_exists('company_access_expired') && company_access_expired($company)) {
        return;
    }
    if (!desk_welcome_pending($user) || is_acting_admin()) {
        return;
    }
    if (function_exists('sales_demo_active') && sales_demo_active()) {
        return;
    }
    $who = explode(' ', trim((string) ($user['name'] ?? '')))[0] ?: 'there';
    $phones = implode(' or ', product_phones());
    $home = function_exists('desk_home') ? desk_home($user) : 'dashboard.php';
    $canSettings = !function_exists('user_can_open') || user_can_open('settings.php');
    $tillOnly = function_exists('user_is_till_only') && user_is_till_only($user);
    ?>
  <div class="welcome-pop" role="dialog" aria-modal="true" aria-labelledby="desk-welcome-title">
    <div class="welcome-pop-card">
      <p class="welcome-kicker">First sign-in</p>
      <h2 id="desk-welcome-title">Welcome, <?= h($who) ?></h2>
      <p class="welcome-lead">Your Vellisys desk is ready. We wish you the best experience. This note appears only once.</p>
      <ol class="welcome-steps">
        <?php if ($tillOnly): ?>
        <li>
          <strong>Open the Sale till</strong>
          <span>Find a product, add it to the list, then save the sale. That is the page on your login.</span>
        </li>
        <?php elseif ($canSettings): ?>
        <li>
          <strong>Brand the desk</strong>
          <span>Open Settings for the company name, logo, two colours, TIN, bank and currency, so every sheet leaves in your brand.</span>
        </li>
        <?php endif; ?>
        <li>
          <strong>Learn the loop</strong>
          <span><?= $tillOnly ? 'Tutorials show how the Sale till works.' : 'Tutorials show every tab: quote, invoice, receipt, expenses and mail.' ?></span>
        </li>
        <li>
          <strong>Keep the login private</strong>
          <span>Only share desk logins with people who should see the books. You can change your password under Account any time.</span>
        </li>
      </ol>
      <p class="welcome-help">Need an agent? Call <?= h($phones) ?> or write <?= h(product_email()) ?>.</p>
      <div class="welcome-actions">
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="dismiss_desk_welcome">
          <input type="hidden" name="next" value="<?= h($home) ?>">
          <button class="btn" type="submit"><?= icon('check', 16) ?>Get started</button>
        </form>
        <?php if ($canSettings): ?>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="dismiss_desk_welcome">
          <input type="hidden" name="next" value="settings.php">
          <button class="btn ghost" type="submit"><?= icon('palette', 16) ?>Open Settings</button>
        </form>
        <?php endif; ?>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="dismiss_desk_welcome">
          <input type="hidden" name="next" value="tutorials.php">
          <button class="btn ghost" type="submit"><?= icon('book', 16) ?>Tutorials</button>
        </form>
      </div>
    </div>
  </div>
    <?php
}

function company_notice_email(int $companyId, array $brand = [], array $members = []): array
{
    $email = trim((string) ($brand['email'] ?? ''));
    $name = trim((string) ($brand['name'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        foreach ($members as $m) {
            if (filter_var((string) ($m['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
                $email = (string) $m['email'];
                $name = (string) ($m['name'] ?: $name);
                break;
            }
        }
    }
    if ($name === '') {
        $name = 'the team';
    }
    return ['email' => $email, 'name' => $name];
}

/**
 * Real visitor address. Behind a proxy (Traefik) REMOTE_ADDR is the proxy itself, so the forwarded
 * header is read only when the direct peer is a private or loopback address, and only the rightmost
 * public entry (the one our own proxy appended) is trusted.
 */
function folio_client_ip(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $isPublic = static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    if ($remote === '' || $isPublic($remote)) {
        return $remote;
    }
    $chain = [];
    foreach (['HTTP_X_FORWARDED_FOR'] as $key) {
        foreach (explode(',', (string) ($_SERVER[$key] ?? '')) as $part) {
            $part = trim($part);
            if ($part !== '') {
                $chain[] = $part;
            }
        }
    }
    for ($i = count($chain) - 1; $i >= 0; $i--) {
        if ($isPublic($chain[$i])) {
            return $chain[$i];
        }
    }
    $real = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    if ($real !== '' && $isPublic($real)) {
        return $real;
    }
    return $remote;
}

function visitor_ip_hash(): string
{
    $ip = folio_client_ip();
    $cfg = require ROOT_PATH . '/config/database.php';
    $secret = hash('sha256', ($cfg['name'] ?? 'folio') . '|' . ($cfg['user'] ?? 'root') . '|vellisys-ask');
    return hash('sha256', $ip . '|' . $secret);
}

/**
 * Server-side secret for new share, verify and receipt links. Empty until FOLIO_APP_SECRET is set in the
 * host env; links made before that keep working because the old derivation stays accepted (see
 * folio_legacy_tokens_allowed()).
 */
function folio_app_secret(string $purpose): string
{
    $env = getenv('FOLIO_APP_SECRET');
    if (!is_string($env) || strlen($env) < 16) {
        return '';
    }
    return hash_hmac('sha256', 'vellisys-' . $purpose, $env);
}

/** Old links and printed QR codes use the legacy token. Set FOLIO_SHARE_LEGACY=0 to stop accepting them. */
function folio_legacy_tokens_allowed(): bool
{
    $v = strtolower(trim((string) getenv('FOLIO_SHARE_LEGACY')));
    return !in_array($v, ['0', 'false', 'no', 'off'], true);
}

/** Names (never values) of host env vars that are not set yet. Shown to platform admins and logged once a day. */
function folio_security_env_warnings(): array
{
    $missing = [];
    foreach (['FOLIO_AUTH_SECRET', 'FOLIO_APP_SECRET', 'FOLIO_VAULT_KEY'] as $name) {
        $v = getenv($name);
        if (!is_string($v) || strlen($v) < 16) {
            $missing[] = $name;
        }
    }
    return array_merge($missing, folio_hardcoded_secret_warnings());
}

/** Host env vars the app now reads without any built-in fallback. Names only. */
function folio_hardcoded_secret_warnings(): array
{
    $missing = [];
    $need = ['FOLIO_DB_PASS', 'FOLIO_SMTP_PASS', 'PESAPAL_CONSUMER_KEY', 'PESAPAL_CONSUMER_SECRET', 'FOLIO_MAIL_SECRET'];
    foreach ($need as $name) {
        $v = getenv($name);
        if (!is_string($v) || trim($v) === '' || ($name === 'FOLIO_MAIL_SECRET' && strlen($v) < 16)) {
            $missing[] = $name;
        }
    }
    if ((string) getenv('FOLIO_REDIS_PASS') === 'vellisys-redis-change-me') {
        $missing[] = 'FOLIO_REDIS_PASS (still the published default)';
    }
    return $missing;
}

/** Writes the missing-env list to the server log at most once a day. */
function folio_log_missing_env_once(array $names): void
{
    if ($names === [] || !function_exists('folio_cache_dir')) {
        return;
    }
    $stamp = folio_cache_dir() . '/env-warn-' . date('Ymd');
    if (is_file($stamp)) {
        return;
    }
    @file_put_contents($stamp, '1');
    security_log('missing_env', 'names=' . implode(',', $names));
}

/** One-line, query-stripped summary of a CSP violation report body, or null when it is not a usable report. */
function csp_report_summary(string $raw): ?string
{
    $data = json_decode($raw, true);
    $report = is_array($data) ? ($data['csp-report'] ?? ($data[0]['body'] ?? $data['body'] ?? null)) : null;
    if (!is_array($report)) {
        return null;
    }
    $clean = static function ($v): string {
        $v = is_scalar($v) ? (string) $v : '';
        $v = preg_replace('/[?#].*$/', '', $v) ?? '';
        return mb_substr(preg_replace('/[^\x20-\x7e]/', '', $v) ?? '', 0, 160);
    };
    $directive = (string) ($report['violated-directive'] ?? $report['effectiveDirective'] ?? '');
    $blocked = $report['blocked-uri'] ?? $report['blockedURL'] ?? '';
    $page = $report['document-uri'] ?? $report['documentURL'] ?? '';
    return 'directive=' . $clean(explode(' ', $directive)[0]) . ' blocked=' . $clean($blocked) . ' page=' . $clean($page);
}

/** One line in the server log (Docker stderr / Dokploy logs) for security-relevant events. Never pass secrets. */
function security_log(string $event, string $detail = ''): void
{
    $user = function_exists('current_user') && !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
    $line = 'VELLISYS_SECURITY event=' . preg_replace('/[^a-z0-9_]/i', '', $event)
        . ' ip=' . preg_replace('/[^0-9a-f:.]/i', '', folio_client_ip())
        . ' user=' . $user
        . ($detail !== '' ? ' ' . preg_replace('/[\r\n\t]+/', ' ', mb_substr($detail, 0, 300)) : '');
    error_log($line);
}

/** Bucket name that is safe for a file name and does not store the raw value. */
function folio_rate_bucket(string $prefix, string $value): string
{
    return preg_replace('/[^a-z0-9_-]/i', '', $prefix) . '-' . substr(hash('sha256', strtolower($value)), 0, 16);
}

function folio_ip_rate_clear(string $bucket): void
{
    $file = folio_ip_rate_file($bucket);
    if (is_file($file)) {
        @unlink($file);
    }
}

/**
 * Sign-in throttle: keyed on account + visitor address so one person guessing cannot lock out
 * colleagues, with a much higher ceiling per address for shared offices. Only failures count.
 */
function login_rate_blocked(string $email): bool
{
    return folio_ip_rate_count(folio_rate_bucket('login-a', $email), 900) >= 10
        || folio_ip_rate_count('login-ip', 900) >= 80;
}

function login_rate_fail(string $email): void
{
    folio_ip_rate_hit(folio_rate_bucket('login-a', $email), 900);
    folio_ip_rate_hit('login-ip', 900);
}

function login_rate_clear(string $email): void
{
    folio_ip_rate_clear(folio_rate_bucket('login-a', $email));
}

function login_rate_message(): string
{
    return 'Too many sign-in attempts for this account. Please wait about 15 minutes and try again, or ask your company admin to reset your password.';
}

function landing_review_defaults(): array
{
    return [
        ['name' => 'Priya Menon', 'role' => 'Accounts, Harbour & Co.', 'quote' => 'Our quotations finally look like us. Clients stopped asking if the PDF came from our office.', 'sort' => 10],
        ['name' => 'Daniel Okello', 'role' => 'Finance lead, Westland Traders', 'quote' => 'Invoices and receipts match. Debtors is honest by Friday without a spreadsheet chase.', 'sort' => 20],
        ['name' => 'Sofia Alvarez', 'role' => 'Practice manager, Nueve Studio', 'quote' => 'Headed letters and invoices share one letterhead. We send from the desk in a tap.', 'sort' => 30],
        ['name' => 'James Boateng', 'role' => 'Owner, Accra Millworks', 'quote' => 'We bill in GHS. Reports still add up. The yard team opens the books on phones.', 'sort' => 40],
        ['name' => 'Mei Chen', 'role' => 'Operations, Pacific Supply', 'quote' => 'Ten templates, our colours. Automated reminders replaced the awkward WhatsApp chase.', 'sort' => 50],
        ['name' => 'Amina Yusuf', 'role' => 'Director, Sahel Goods', 'quote' => 'Onboarding was a login in the mailbox. The desk is the professional we needed.', 'sort' => 60],
    ];
}

function landing_review_section_defaults(): array
{
    return [
        'kicker' => 'Testimonials',
        'heading' => 'What clients say',
    ];
}

function landing_review_section(): array
{
    return folio_remember('landing_review_section', static function (): array {
        $defaults = landing_review_section_defaults();
        try {
            $row = db_one('SELECT kicker, heading FROM landing_review_section WHERE id = 1');
            if ($row) {
                $kicker = trim((string) ($row['kicker'] ?? ''));
                $heading = trim((string) ($row['heading'] ?? ''));
                return [
                    'kicker' => $kicker !== '' ? $kicker : $defaults['kicker'],
                    'heading' => $heading !== '' ? $heading : $defaults['heading'],
                ];
            }
        } catch (Throwable $e) {
            // Table may not exist until migrate runs.
        }
        return $defaults;
    });
}

function landing_reviews(): array
{
    return folio_remember('landing_reviews', static function (): array {
        try {
            return db_all('SELECT * FROM landing_reviews ORDER BY sort, id');
        } catch (Throwable $e) {
            return landing_review_defaults();
        }
    });
}

function desk_manage_items(): array
{
    return [
        ['icon' => 'quotation', 'title' => 'Quotations', 'body' => 'Raise a quote, share it in your branding, turn it into an invoice when they say yes.'],
        ['icon' => 'invoice', 'title' => 'Invoices', 'body' => 'Issue full or part-paid invoices. Balances stay visible until they are cleared.'],
        ['icon' => 'receipt', 'title' => 'Receipts', 'body' => 'Record what came in. RECEIVED and DUE print on the sheet, in your currency.'],
        ['icon' => 'expense', 'title' => 'Expenses', 'body' => 'Log what the company spent - fuel, rent, suppliers - with your tax and currency on the same desk as the sales books.'],
        ['icon' => 'phone', 'title' => 'Automated SMS', 'body' => 'Text clients from the desk. Send a payment reminder to a debtor now, schedule it for later, or repeat until the balance is paid.'],
        ['icon' => 'package', 'title' => 'Stock', 'body' => 'Track items and quantities by branch, see low-stock alerts, run counts and adjustments, open and close the Sale till, and see stock value at cost and sell.'],
        ['icon' => 'calendar', 'title' => 'Planner', 'body' => 'Notes, budget targets and a calendar for programmes, appointments and deadlines, with priority when it matters.'],
        ['icon' => 'reports', 'title' => 'Profit & Loss', 'body' => 'See net profit for any date range. Record other income and costs beside invoices and expenses.'],
        ['icon' => 'truck', 'title' => 'Delivery notes', 'body' => 'List what left the store, with quantities. No prices - goods out, not a bill.'],
        ['icon' => 'file', 'title' => 'Custom documents', 'body' => 'A form you set up once - fields, a body, or both - on the same branded paper as the rest of the books.'],
        ['icon' => 'clients', 'title' => 'Debtors', 'body' => 'See who still owes you. Send an SMS reminder from the row - now, later, or on a repeat schedule until they pay.'],
        ['icon' => 'bank', 'title' => 'Creditors', 'body' => 'Track suppliers you still need to pay. Note a payment or write to them from the desk.'],
        ['icon' => 'letter', 'title' => 'Letters', 'body' => 'Headed letters on the same document design as the books. Print, email, or download a Word letterhead and type your own content.'],
        ['icon' => 'send', 'title' => 'Send emails', 'body' => 'Quotations, invoices, receipts, letters and reminders leave from your assigned mailbox.'],
        ['icon' => 'palette', 'title' => '18 layouts', 'body' => 'Pick Folio, Trade Document, a counter slip, a pad chit, page borders, an 80mm thermal roll, Twin copy, watermarks and more. The whole books follow that layout.'],
        ['icon' => 'image', 'title' => 'Your company branding', 'body' => 'Logo, three colours, letterhead. Business allows up to 2 branches and Pro up to 3; several people can share a shop, and documents print that address.'],
    ];
}

function landing_faqs(): array
{
    return [
        [
            'q' => 'How do I get a desk?',
            'a' => 'Choose a package and pay online, request a desk if you would rather we set it up, or book a demo first. After an online payment you pick the email and password you will use, then sign in and add your logo and colours.',
        ],
        [
            'q' => 'How is Vellisys different?',
            'a' => 'Vellisys is branded books software. Quotations, invoices and receipts leave in your logo, colours and currency, from one desk - not a generic PDF pad.',
        ],
        [
            'q' => 'Are the documents in our branding?',
            'a' => 'Yes. Every quotation, invoice, receipt, delivery note, expense, headed letter and custom document uses the company logo, three brand colours, and the layout you pick.',
        ],
        [
            'q' => 'Can we work in our own currency?',
            'a' => 'Yes. You enter the currency you bill in - UGX, KES, EUR, USD or any other three-letter code. Documents can also be in USD; set how many of your currency equal one dollar so reports can add them up.',
        ],
        [
            'q' => 'Can we set our own tax?',
            'a' => 'Yes. Each desk names the tax (VAT, GST, SST, IVA…) and the percent it charges. Taxed lines use that rate. Sheets already issued keep the rate they were saved with.',
        ],
        [
            'q' => 'How do I pay for a package?',
            'a' => 'Choose a package, enter the company, then continue to the secure Pesapal page in this tab (mobile money, cards, bank or wallet). When payment finishes you return here to create your sign-in. The charge is in the currency you picked on this page.',
            'link' => ['href' => '#pay', 'label' => 'See how payment works'],
        ],
        [
            'q' => 'How much does a desk cost?',
            'a' => (static function (): string {
                $names = array_values(array_filter(array_map(static fn (array $p): string => trim((string) ($p['name'] ?? '')), pricing_packages())));
                $list = $names ? implode(', ', $names) : 'the packages on this page';
                return 'Packages on this page: ' . $list . '. Billed per year. Pay online, request a desk, or book a demo.';
            })(),
            'link' => ['href' => '#pricing', 'label' => 'See packages'],
        ],
        [
            'q' => 'How do we send a sheet to a client?',
            'a' => 'Share opens WhatsApp or email with a link to the branded sheet. You can print it, or download the document in one click.',
        ],
        [
            'q' => 'Who sees the books?',
            'a' => 'Only people you add on that company desk. Someone who receives a share link sees that one sheet, not the rest of the books.',
        ],
        [
            'q' => 'Can we run more than one shop?',
            'a' => 'Vellisys Business includes up to 2 branches and Vellisys Pro up to 3, counting Head office. Vellisys Start is Head office only. Several people can sit on one branch.',
        ],
        [
            'q' => 'How many people can sign in?',
            'a' => 'Vellisys Start allows up to 2 people, Business up to 3, and Pro up to 4.',
        ],
        [
            'q' => 'How do I ask something the list does not cover?',
            'a' => 'Use the form on this page. We reply by email. Do not send passwords or payment details here.',
        ],
    ];
}

function product_mark_url(): string
{
    foreach (['assets/img/vellisys-mark.png', 'assets/img/vellisys-logo.png', 'assets/img/logo.png'] as $rel) {
        $full = ROOT_PATH . '/' . $rel;
        if (is_file($full)) {
            return asset(substr($rel, strlen('assets/')));
        }
    }
    return asset('img/vellisys-mark.png');
}

function landing_ticker_defaults(): array
{
    return [
        ['body' => 'Join 100+ businesses and corporate companies using Vellisys', 'sort' => 10],
        ['body' => 'Quotations, invoices and receipts in your brand, shared in one click.', 'sort' => 20],
        ['body' => 'Built for East Africa. Used across Africa and worldwide.', 'sort' => 30],
        ['body' => 'A company desk for the books - anywhere you work.', 'sort' => 40],
    ];
}

function landing_ticker_lines(): array
{
    return folio_remember('landing_ticker', static function (): array {
        try {
            $rows = db_all('SELECT body FROM landing_ticker ORDER BY sort, id');
            $lines = [];
            foreach ($rows as $row) {
                $body = trim((string) ($row['body'] ?? ''));
                if ($body !== '') {
                    $lines[] = $body;
                }
            }
            if ($lines) {
                return $lines;
            }
        } catch (Throwable $e) {
            // Table may not exist until migrate runs.
        }
        return array_column(landing_ticker_defaults(), 'body');
    });
}

function landing_way_image_url(): string
{
    foreach (['img/landing/nw.png', 'img/landing/new.png'] as $rel) {
        $full = ROOT_PATH . '/assets/' . $rel;
        if (is_file($full)) {
            return asset($rel);
        }
    }
    return product_mark_url();
}

function product_original_logo_url(): string
{
    return product_logo_url();
}

function product_logo_file(): string
{
    foreach (['assets/img/our-logo.png', 'assets/img/vellisys-logo.png', 'assets/img/logo.png'] as $rel) {
        $full = ROOT_PATH . '/' . $rel;
        if (is_file($full)) {
            return $full;
        }
    }
    return '';
}

function product_email_logo_file(): string
{
    foreach (['assets/img/vellisys-email-logo.png', 'assets/img/our-logo.png', 'assets/img/vellisys-logo.png', 'assets/img/logo.png'] as $rel) {
        $full = ROOT_PATH . '/' . $rel;
        if (is_file($full)) {
            return $full;
        }
    }
    return '';
}

/** Public HTTPS URL for the email logo when CID embedding is unavailable. */
function product_email_logo_url(): string
{
    $file = product_email_logo_file();
    if ($file !== '') {
        $rel = ltrim(str_replace(ROOT_PATH . '/', '', $file), '/');
        if (str_starts_with($rel, 'assets/')) {
            $rel = substr($rel, strlen('assets/'));
        }
        $path = function_exists('asset') ? asset($rel) : ('assets/' . $rel);
        return function_exists('absolute_url') ? absolute_url(ltrim((string) $path, '/')) : (string) $path;
    }
    return function_exists('absolute_url') ? absolute_url('assets/img/vellisys-email-logo.png') : '';
}

function product_logo_url(): string
{
    $file = product_logo_file();
    if ($file !== '') {
        $rel = ltrim(str_replace(ROOT_PATH . '/', '', $file), '/');
        if (str_starts_with($rel, 'assets/')) {
            $rel = substr($rel, strlen('assets/'));
        }
        return asset($rel);
    }
    return asset('img/vellisys-logo.png');
}

function landing_card_defaults(): array
{
    return [
        ['slot' => 'familiar_1', 'section' => 'familiar', 'sort' => 1, 'image_path' => 'assets/img/landing/landing-receipts.png', 'title' => 'Still stuffing receipts in a drawer?', 'body' => 'Slips, phone photos, part payments in whatever currency you actually use. By month-end you are guessing what is still owed.'],
        ['slot' => 'familiar_2', 'section' => 'familiar', 'sort' => 2, 'image_path' => 'assets/img/landing/landing-whatsapp.png', 'title' => 'Did that invoice vanish into WhatsApp?', 'body' => 'Quotes in email. Invoices in a chat. Nobody has one number for who still owes the company.'],
        ['slot' => 'familiar_3', 'section' => 'familiar', 'sort' => 3, 'image_path' => 'assets/img/landing/landing-office.png', 'title' => 'Can you only open the books at the office?', 'body' => 'If you are on the road, the PC is off, or the accountant is out, the records are out of reach.'],
        ['slot' => 'help_1', 'section' => 'help', 'sort' => 4, 'image_path' => 'assets/img/landing/landing-share.png', 'title' => 'Your brand. Many layouts.', 'body' => 'Every quotation, invoice and receipt uses your logo and colours. Choose a layout once, then email, WhatsApp or print the sheet.'],
        ['slot' => 'help_2', 'section' => 'help', 'sort' => 5, 'image_path' => 'assets/img/landing/landing-anywhere.png', 'title' => 'Open the books from wherever you are.', 'body' => 'Sign in and this month is there - invoices, receipts, expenses, reports - on the screen in front of you.'],
        ['slot' => 'help_3', 'section' => 'help', 'sort' => 6, 'image_path' => 'assets/img/landing/landing-desk.png', 'title' => 'Quotes, invoices, receipts. One desk.', 'body' => 'Pick a layout once. The whole books print in that design, in the company colours. Quotations convert to invoices. Invoices take full or part receipts.'],
        ['slot' => 'steps_1', 'section' => 'steps', 'sort' => 7, 'image_path' => 'assets/img/landing/landing-form.png', 'title' => 'Choose a package', 'body' => 'Start, Business or Pro. Pay online, request a desk if you would rather we set it up, or book a demo first.'],
        ['slot' => 'steps_2', 'section' => 'steps', 'sort' => 8, 'image_path' => 'assets/img/landing/landing-call.png', 'title' => 'Pay or leave your details', 'body' => 'Online payment opens the desk the same day. If you request a desk instead, we follow up on the email and phone you left.'],
        ['slot' => 'steps_3', 'section' => 'steps', 'sort' => 9, 'image_path' => 'assets/img/landing/landing-live.png', 'title' => 'Sign in and start', 'body' => 'Choose how you sign in, add your logo and colours, and send the first branded sheet from any device.'],
    ];
}

function landing_cards(string $section = ''): array
{
    return folio_remember('landing_cards:' . $section, static function () use ($section): array {
        try {
            if ($section !== '') {
                return db_all('SELECT * FROM landing_cards WHERE section = ? ORDER BY sort, id', 's', [$section]);
            }
            return db_all('SELECT * FROM landing_cards ORDER BY sort, id');
        } catch (Throwable $e) {
            $rows = landing_card_defaults();
            if ($section === '') {
                return $rows;
            }
            return array_values(array_filter($rows, static fn ($r) => $r['section'] === $section));
        }
    });
}

function landing_card_image_url(array $card): string
{
    $rel = ltrim((string) ($card['image_path'] ?? ''), '/');
    $full = $rel !== '' ? ROOT_PATH . '/' . $rel : '';
    if ($full && is_file($full)) {
        return url($rel) . '?v=' . filemtime($full);
    }
    foreach (landing_card_defaults() as $d) {
        if ($d['slot'] === ($card['slot'] ?? '')) {
            $fallback = ltrim($d['image_path'], '/');
            $ff = ROOT_PATH . '/' . $fallback;
            if (is_file($ff)) {
                return url($fallback) . '?v=' . filemtime($ff);
            }
        }
    }
    return product_mark_url();
}

/** Favicon / app icon URL (avatar), not the large V mark. */
function product_favicon_url(): string
{
    if (is_file(ROOT_PATH . '/assets/img/vellisys-avatar.png')) {
        return asset('img/vellisys-avatar.png');
    }
    if (is_file(ROOT_PATH . '/assets/img/pwa-192.png')) {
        return asset('img/pwa-192.png');
    }
    return product_mark_url();
}

function product_favicon_file(): string
{
    foreach (['assets/img/vellisys-avatar.png', 'assets/img/pwa-192.png', 'assets/img/vellisys-mark.png'] as $rel) {
        $full = ROOT_PATH . '/' . $rel;
        if (is_file($full)) {
            return $full;
        }
    }
    return '';
}

function product_icons(): void
{
    $mark = product_favicon_url();
    $apple = is_file(ROOT_PATH . '/assets/img/vellisys-avatar.png')
        ? asset('img/vellisys-avatar.png')
        : (is_file(ROOT_PATH . '/assets/img/pwa-180.png') ? url('assets/img/pwa-180.png') : $mark);
    echo '<link rel="icon" type="image/png" href="' . h($mark) . '">';
    echo '<link rel="apple-touch-icon" href="' . h($apple) . '">';
    echo '<link rel="manifest" href="' . h(url('manifest.php')) . '">';
    echo '<meta name="theme-color" content="#08143A">';
    echo '<meta name="mobile-web-app-capable" content="yes">';
    echo '<meta name="apple-mobile-web-app-capable" content="yes">';
    echo '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">';
    echo '<meta name="apple-mobile-web-app-title" content="' . h(product_name()) . '">';
}

function folio_critical_css(string $surface = 'landing'): void
{
    if ($surface === 'desk') {
        echo '<style>html,body{margin:0;background:#f5f7fc}html{background:#f5f7fc}body{font-family:Montserrat,"Segoe UI",sans-serif;color:#10182c}.desk-body{background:#f5f7fc}.app{display:flex;min-height:100vh}.nav{width:72px;flex-shrink:0;background:#fff}</style>';
        return;
    }
    echo '<style>html{background:#f5f7fc;scroll-behavior:smooth;overflow-x:hidden;overflow-x:clip}body{margin:0;font-family:Montserrat,"Segoe UI",sans-serif;color:#10182c;background:#f5f7fc}body.gate{background:#08143a;color:#fff}.lp-chrome{position:sticky;top:0;z-index:40}.lp-ticker{background:#08143a;color:#fff;height:34px;overflow:hidden}.lp-nav{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:12px 5vw;background:rgba(255,255,255,.92);border-bottom:1px solid rgba(8,20,58,.08)}.lp-logo{display:block;height:38px;width:auto;background:transparent}.lp-btn{display:inline-flex;align-items:center;justify-content:center;padding:10px 18px;border-radius:12px;font-weight:700;text-decoration:none}.lp-btn-solid{background:#1e4eff;color:#fff}.lp-btn-ghost{background:#fff;color:#08143a;border:1px solid rgba(8,20,58,.12)}.lp-nav-narrow{display:none}.lp-floats{position:fixed;right:16px;bottom:16px;z-index:80}.lp-wa-fab{width:48px;height:48px;border:0;border-radius:50%;background:#25d366;color:#fff}@media (max-width:980px){.lp-nav-wide{display:none!important}.lp-nav-narrow{display:inline}}</style>';
}

function folio_stylesheet(string $path, bool $preload = true): void
{
    $href = h(asset($path));
    if ($preload) {
        echo '<link rel="preload" href="' . $href . '" as="style">';
    }
    echo '<link rel="stylesheet" href="' . $href . '">';
}

function folio_css_links(bool $critical = true, ?bool $sheet = null): void
{
    if ($critical) {
        folio_critical_css('desk');
    }
    folio_stylesheet('css/app.css');
    if ($sheet === null) {
        $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
        $sheet = in_array($here, ['document_view.php', 'document_new.php', 'document_action.php', 'share.php', 'document_download.php', 'document_pdf.php', 'document_sheet.php', 'settings.php'], true);
    }
    if ($sheet) {
        folio_stylesheet('css/designs.css', false);
    }
}

function folio_pwa_detect_script(): void
{
    // Match pwa-standalone.js: only true installed-app windows (not fullscreen/minimal-ui).
    echo '<script>(function(){var d=document.documentElement;try{if(navigator.standalone===true){d.classList.add("is-pwa");return}}catch(e){}try{if(window.matchMedia("(display-mode: standalone)").matches){d.classList.add("is-pwa")}}catch(e2){}})();</script>';
}

function folio_landing_head(): void
{
    folio_critical_css('landing');
    folio_stylesheet('css/landing.css');
    folio_font_links();
    product_public_meta();
    folio_pwa_detect_script();
}

function product_seo_description(): string
{
    return 'Vellisys keeps quotations, invoices and receipts on one desk, in your branding and your currency. Branded books software for East Africa, Africa and worldwide. Anywhere in the world: pay, register, or book a demo, then get onboarded.';
}

function product_public_meta(): void
{
    $name = product_name();
    $desc = product_seo_description();
    $url = function_exists('absolute_url') ? absolute_url('') : '/';
    $logo = function_exists('absolute_url') ? absolute_url(ltrim((string) parse_url(product_original_logo_url(), PHP_URL_PATH), '/')) : product_original_logo_url();
    echo '<meta name="description" content="' . h($desc) . '">' . "\n";
    echo '<meta name="keywords" content="Vellisys, East Africa accounting software, Africa invoicing, branded books, Uganda, Kenya, financial management">' . "\n";
    echo '<meta property="og:site_name" content="' . h($name) . '">' . "\n";
    echo '<meta property="og:title" content="' . h($name . ' · Stop losing the books') . '">' . "\n";
    echo '<meta property="og:description" content="' . h($desc) . '">' . "\n";
    echo '<meta property="og:type" content="website">' . "\n";
    echo '<meta property="og:url" content="' . h($url) . '">' . "\n";
    echo '<meta property="og:image" content="' . h($logo) . '">' . "\n";
    echo '<meta name="twitter:card" content="summary_large_image">' . "\n";
    echo '<meta name="twitter:title" content="' . h($name . ' · Stop losing the books') . '">' . "\n";
    echo '<meta name="twitter:description" content="' . h($desc) . '">' . "\n";
    $data = [
        '@context' => 'https://schema.org',
        '@type' => 'SoftwareApplication',
        'name' => $name,
        'url' => $url,
        'image' => $logo,
        'applicationCategory' => 'FinanceApplication',
        'operatingSystem' => 'Web',
        'description' => $desc,
        'offers' => [
            '@type' => 'Offer',
            'priceCurrency' => 'UGX',
            'availability' => 'https://schema.org/InStock',
            'url' => function_exists('absolute_url') ? absolute_url('index.php#pricing') : $url,
        ],
        'areaServed' => [
            ['@type' => 'AdministrativeArea', 'name' => 'East Africa'],
            ['@type' => 'Continent', 'name' => 'Africa'],
            ['@type' => 'Place', 'name' => 'Worldwide'],
        ],
        'brand' => [
            '@type' => 'Brand',
            'name' => $name,
        ],
        'featureList' => [
            'Branded quotations, invoices and receipts',
            'Company logo, colours and currency',
            'Branded books desk for companies worldwide',
            'East Africa, Africa and worldwide',
        ],
    ];
    echo '<script type="application/ld+json">' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>' . "\n";
}

function folio_font_links(): void
{
    echo '<link rel="preload" href="' . h(asset('fonts/montserrat-400.woff2')) . '" as="font" type="font/woff2" crossorigin>';
    echo '<link rel="preload" href="' . h(asset('fonts/montserrat-600.woff2')) . '" as="font" type="font/woff2" crossorigin>';
    echo '<link rel="preload" href="' . h(asset('fonts/montserrat-700.woff2')) . '" as="font" type="font/woff2" crossorigin>';
}

function signup_source_label(?string $source): string
{
    return match ($source ?? '') {
        'quote' => 'Quote',
        'checkout' => 'Checkout',
        'demo' => 'Demo',
        'register' => 'Register',
        'self' => 'Self-register',
        default => 'Sign-up',
    };
}

function new_question_count(): int
{
    try {
        $row = db_one("SELECT COUNT(*) AS c FROM questions WHERE status = 'new'");
        return (int) ($row['c'] ?? 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Platform-admin bell items: open sign-ups, open questions, companies near expiry.
 *
 * @return list<array{type:string,key:string,title:string,meta:string,href:string,actions?:list<array<string,string>>}>
 */
function platform_notifications(int $limit = 12): array
{
    $out = [];
    $push = static function (array $n) use (&$out, $limit): bool {
        if (count($out) >= $limit) {
            return false;
        }
        $key = (string) ($n['key'] ?? '');
        if ($key === '' || notification_is_dismissed($key)) {
            return true;
        }
        $out[] = $n;
        return count($out) < $limit;
    };

    try {
        // Fresh self-registers and platform alerts first so Super Admin sees them
        // before older sign-ups / expiry noise fill the bell.
        if (function_exists('platform_alerts_unread')) {
            foreach (platform_alerts_unread(12) as $a) {
                $id = (int) ($a['id'] ?? 0);
                $urgent = ((string) ($a['urgency'] ?? '')) === 'urgent';
                $kind = (string) ($a['kind'] ?? 'alert');
                $title = (string) ($a['title'] ?? 'Alert');
                $meta = (string) ($a['meta'] ?? '');
                if ($kind === 'password_reset' && function_exists('platform_alert_company_href')) {
                    $href = platform_alert_company_href($a);
                    if (str_contains($href, 'admin_company.php') && !str_contains($href, '#')) {
                        $href .= '#password-reset';
                    }
                    $coName = function_exists('platform_alert_company_name') ? platform_alert_company_name($a) : '';
                    if ($coName !== '') {
                        if (!str_contains($title, $coName)) {
                            $title = 'Password reset · ' . $coName;
                        }
                        if ($meta === '' || !str_contains($meta, $coName)) {
                            $meta = $meta !== '' ? ($coName . ' · ' . $meta) : $coName;
                        }
                    }
                } else {
                    $href = trim((string) ($a['href'] ?? ''));
                    if ($href === '') {
                        $href = url('admin_passwords.php');
                    } elseif (!str_starts_with($href, 'http') && !str_starts_with($href, '/')) {
                        $href = url(ltrim($href, '/'));
                    } elseif (str_starts_with($href, 'http')
                        && preg_match('/admin_company\.php\?id=(\d+)/', $href, $m)) {
                        $href = url('admin_company.php?id=' . (int) $m[1]);
                    }
                }
                $openLabel = $kind === 'password_reset' ? 'Open company' : 'Open';
                $actions = [
                    ['label' => $openLabel, 'href' => $href, 'class' => 'btn ghost sm'],
                ];
                if ($kind === 'password_reset' && $id > 0) {
                    $actions[] = [
                        'label' => 'Reset and send email',
                        'action' => 'password_reset_send',
                        'alert_id' => $id,
                        'class' => 'btn sm',
                    ];
                }
                if (!$push([
                    'type' => $kind,
                    'key' => 'alert:' . $id,
                    'title' => ($urgent ? 'Urgent · ' : '') . $title,
                    'meta' => $meta,
                    'href' => $href,
                    'tone' => $urgent ? 'urgent' : 'info',
                    'actions' => $actions,
                ])) {
                    return $out;
                }
            }
        }
        $selfRegs = db_all(
            "SELECT id, company, name, email, created_at, company_id FROM signups
             WHERE source = 'self' AND created_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)
             ORDER BY id DESC LIMIT 12"
        );
        foreach ($selfRegs as $s) {
            $id = (int) $s['id'];
            $cid = (int) ($s['company_id'] ?? 0);
            $href = $cid > 0 ? url('admin_company.php?id=' . $cid) : url('admin_signups.php');
            if (!$push([
                'type' => 'self_register',
                'key' => 'self-signup:' . $id,
                'title' => trim((string) ($s['company'] ?: $s['name'])) ?: 'New registration',
                'meta' => 'Self-onboarded · Testing · ' . clip_text((string) ($s['email'] ?? ''), 40),
                'href' => $href,
                'actions' => [
                    ['label' => 'Open', 'href' => $href, 'class' => 'btn ghost sm'],
                ],
            ])) {
                return $out;
            }
        }
        $waiting = db_all(
            "SELECT id, company, name, email, created_at, source, company_id FROM signups
             WHERE status = 'new' ORDER BY id DESC LIMIT 12"
        );
        foreach ($waiting as $s) {
            $id = (int) $s['id'];
            if (!$push([
                'type' => 'signup',
                'key' => 'signup:' . $id,
                'title' => trim((string) ($s['company'] ?: $s['name'])) ?: 'New sign-up',
                'meta' => 'Sign-up · ' . clip_text((string) ($s['email'] ?? ''), 40),
                'href' => url('admin_signups.php'),
                'actions' => [
                    ['label' => 'Open', 'href' => url('admin_signups.php'), 'class' => 'btn ghost sm'],
                ],
            ])) {
                return $out;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    try {
        $questions = db_all(
            "SELECT id, name, email, message, topic, created_at FROM questions WHERE status = 'new' ORDER BY id DESC LIMIT 12"
        );
        foreach ($questions as $q) {
            $id = (int) $q['id'];
            $preview = clip_text((string) ($q['message'] ?? ''), 60);
            $topicLabel = function_exists('ask_contact_topic_label')
                ? ask_contact_topic_label((string) ($q['topic'] ?? ''))
                : '';
            if (!$push([
                'type' => 'question',
                'key' => 'question:' . $id,
                'title' => $preview !== '' ? $preview : ('Question from ' . ((string) ($q['name'] ?? 'visitor'))),
                'meta' => trim(($topicLabel !== '' ? $topicLabel . ' · ' : 'Question · ') . clip_text((string) ($q['email'] ?? ''), 40)),
                'href' => url('admin_question.php?id=' . $id),
                'actions' => [
                    ['label' => 'Open', 'href' => url('admin_question.php?id=' . $id), 'class' => 'btn ghost sm'],
                ],
            ])) {
                return $out;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    try {
        if (function_exists('desk_feedback_open')) {
            foreach (array_slice(desk_feedback_open(12), 0, 12) as $f) {
                if ((string) ($f['status'] ?? '') !== 'new') {
                    continue;
                }
                $fid = (int) ($f['id'] ?? 0);
                if (!$push([
                    'type' => 'desk_feedback',
                    'key' => 'desk-feedback:' . $fid,
                    'title' => 'Desk help · ' . clip_text((string) ($f['company_name'] ?? 'Company'), 40),
                    'meta' => clip_text((string) ($f['message'] ?? ''), 70),
                    'href' => url('admin_feedback.php?id=' . $fid),
                    'actions' => [
                        ['label' => 'Open', 'href' => url('admin_feedback.php?id=' . $fid), 'class' => 'btn ghost sm'],
                    ],
                ])) {
                    return $out;
                }
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    try {
        $companies = db_all(
            "SELECT id, name, expires_at, status FROM companies
             WHERE expires_at IS NOT NULL AND expires_at <> ''
             ORDER BY expires_at ASC LIMIT 40"
        );
        foreach ($companies as $c) {
            $state = company_expiry_state($c);
            if (!in_array($state, ['soon', 'expired'], true)) {
                continue;
            }
            $id = (int) $c['id'];
            if (!$push([
                'type' => 'expiry',
                'key' => 'expiry:' . $id,
                'title' => (string) $c['name'],
                'meta' => ($state === 'expired' ? 'Expired' : 'Expiring soon') . ' · ' . company_remaining_phrase($c),
                'href' => url('admin_company.php?id=' . $id),
                'actions' => [
                    ['label' => 'Open', 'href' => url('admin_company.php?id=' . $id), 'class' => 'btn ghost sm'],
                ],
            ])) {
                return $out;
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    try {
        $uid = (int) (current_user()['id'] ?? 0);
        if ($uid > 0) {
            $msgs = db_all(
                "SELECT m.id, m.body, m.from_user_id, u.name AS from_name
                 FROM sales_messages m
                 JOIN users u ON u.id = m.from_user_id AND u.role = 'sales_agent'
                 JOIN users t ON t.id = m.to_user_id AND t.role = 'platform'
                 WHERE m.read_at IS NULL
                 ORDER BY m.id DESC LIMIT 8"
            );
            foreach ($msgs as $m) {
                if (!$push([
                    'type' => 'sales_message',
                    'key' => 'sales-msg:' . (int) $m['id'],
                    'title' => 'Sales message · ' . (trim((string) ($m['from_name'] ?? 'Agent')) ?: 'Agent'),
                    'meta' => clip_text((string) ($m['body'] ?? ''), 70),
                    'href' => url('admin_sales.php?tab=messages&with=' . (int) $m['from_user_id']),
                    'actions' => [
                        ['label' => 'Open', 'href' => url('admin_sales.php?tab=messages&with=' . (int) $m['from_user_id']), 'class' => 'btn ghost sm'],
                    ],
                ])) {
                    return $out;
                }
            }
        }
    } catch (Throwable $e) {
        // ignore
    }

    return $out;
}
