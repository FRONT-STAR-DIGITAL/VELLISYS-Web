<?php
declare(strict_types=1);

function sheet_data(array $brand, array $doc): array
{
    $lh = decode_letterhead($doc['letterhead'] ?? '');
    if (function_exists('apply_branch_to_brand')) {
        $brand = apply_branch_to_brand($brand, $doc['branch_id'] ?? 0);
    }
    if ($lh) {
        foreach ($lh as $k => $v) {
            if (is_string($v) && trim($v) !== '') {
                $brand[$k] = $v;
            }
        }
    }
    // Allocation payments that only stored "Payment on …" show the referred
    // invoice/sale lines on every template (view, print, PDF).
    if (function_exists('document_with_referred_contents')) {
        $doc = document_with_referred_contents($doc);
    }
    $items = $doc['items'] ?? [];
    $net = doc_subtotal($items);
    $vat = doc_vat($items, (float) ($doc['vat_rate'] ?? 0));
    $total = $net + $vat;
    $palette = brand_palette($brand);
    $paid = (float) ($doc['paid'] ?? 0);
    $balance = (float) ($doc['balance'] ?? $total);
    $method = (string) ($doc['payment_method'] ?? '');
    $settlement = $doc['settlement'] ?? receipt_settlement($doc);
    $heading = '';
    if (($doc['kind'] ?? '') === 'custom') {
        $heading = kind_meta('custom')['heading'];
    } elseif (($doc['kind'] ?? '') === 'letter') {
        $heading = letter_heading($doc);
    } else {
        $heading = kind_meta((string) ($doc['kind'] ?? ''))['heading'];
    }
    return [
        'brand' => $brand,
        'doc' => $doc,
        'palette' => $palette,
        'color' => $palette['primary'],
        'accent' => $palette['accent'],
        'deep' => $palette['deep'],
        'tint' => $palette['tint'],
        'accent_tint' => $palette['accent_tint'],
        'vars' => brand_css_vars($brand),
        'heading' => $heading,
        'items' => $items,
        'net' => $net,
        'vat' => $vat,
        'total' => $total,
        'paid' => $paid,
        'balance' => $balance,
        'show_vat' => doc_shows_vat($doc),
        'tax_name' => company_tax_name($brand),
        'tax_label' => tax_rate_label((float) ($doc['vat_rate'] ?? 0), $brand),
        'settlement' => $settlement,
        'comments' => brand_document_comments($brand, (string) ($doc['kind'] ?? ''), $doc['notes'] ?? ''),
        'logo' => function_exists('document_logo_url') ? document_logo_url($brand) : logo_url($brand),
        'cur' => doc_currency($doc),
        'home_cur' => default_currency(),
        'alt_cur' => other_currency(doc_currency($doc)),
        'fx_rate' => fx_home_per_usd(),
        'method' => $method,
        'methods' => payment_methods(),
    ];
}

function render_sheet_logo(array $d, string $class = 'd-logo'): void
{
    $brand = is_array($d['brand'] ?? null) ? $d['brand'] : [];
    $doc = is_array($d['doc'] ?? null) ? $d['doc'] : [];
    $src = trim((string) ($d['logo'] ?? ''));
    // Documents must always show a logo mark - fall back to initials plate when missing.
    if ($src === '' && function_exists('document_logo_url')) {
        $src = trim(document_logo_url($brand));
    }
    if ($src === '') {
        return;
    }
    // Thermal: hard black-on-white ink stamp - CSS filters print as a solid black plate.
    if (
        function_exists('doc_template_key')
        && doc_template_key($doc) === 'thermal'
        && function_exists('company_logo_ink_url')
    ) {
        $ink = company_logo_ink_url($brand);
        if ($ink !== '') {
            $src = $ink;
            $class = trim($class . ' thermal-logo-ink');
        }
    }
    $alt = (string) ($brand['name'] ?? '');
    echo '<img src="' . h($src) . '" alt="' . h($alt) . '" class="' . h($class) . '">';
}

/** Bold business name / phone / location on printed sheets. */
function sheet_brand_strong(string $text): string
{
    $text = trim($text);
    return $text === '' ? '' : '<b class="sheet-brand-strong">' . h($text) . '</b>';
}

function sheet_brand_name(array $brand): string
{
    return sheet_brand_strong((string) ($brand['name'] ?? ''));
}

function sheet_brand_phone(array $brand): string
{
    return sheet_brand_strong((string) ($brand['phone'] ?? ''));
}

/** Saved branding tagline only - empty means omit on documents. */
function sheet_brand_tagline(array $brand): string
{
    $tagline = trim((string) ($brand['tagline'] ?? ''));
    if ($tagline === '') {
        return '';
    }
    // Strip a typed “Deals in:” prefix so Trade can add it; other sheets stay a plain statement.
    $plain = preg_match('/^deals\s*in\s*:?\s*/iu', $tagline)
        ? (preg_replace('/^deals\s*in\s*:?\s*/iu', '', $tagline) ?? $tagline)
        : $tagline;
    return trim((string) $plain);
}

/**
 * Print the company tagline under the business name.
 * Plain statement by default; Trade passes $dealsIn = true for “Deals in: …”.
 * Renders nothing when the client has not saved a tagline.
 */
function render_sheet_tagline(array $brand, string $class = 'sheet-tagline', bool $dealsIn = false): void
{
    $text = sheet_brand_tagline($brand);
    if ($text === '') {
        return;
    }
    if ($dealsIn) {
        echo '<p class="' . h($class) . '"><span>Deals in:</span> ' . h($text) . '</p>';
        return;
    }
    echo '<p class="' . h($class) . '">' . h($text) . '</p>';
}

/** @deprecated Use render_sheet_tagline() */
function render_sheet_deals_in(array $brand, string $class = 'sheet-tagline'): void
{
    render_sheet_tagline($brand, $class, false);
}

function sheet_brand_deals_in(array $brand): string
{
    return sheet_brand_tagline($brand);
}

function sheet_brand_location(array $brand, bool $includeCity = true): string
{
    $parts = [trim((string) ($brand['address'] ?? ''))];
    if ($includeCity) {
        $parts[] = trim((string) ($brand['city'] ?? ''));
    }
    $loc = implode(', ', array_values(array_filter($parts, static fn ($v) => $v !== '')));
    return sheet_brand_strong($loc);
}

/** address · phone · email - name/location/phone bold, email plain. */
function sheet_brand_contact_line(array $brand, bool $includeCity = false): string
{
    $bits = [];
    $loc = sheet_brand_location($brand, $includeCity);
    $phone = sheet_brand_phone($brand);
    $email = trim((string) ($brand['email'] ?? ''));
    if ($loc !== '') {
        $bits[] = $loc;
    }
    if ($phone !== '') {
        $bits[] = $phone;
    }
    if ($email !== '') {
        $bits[] = h($email);
    }
    return implode(' · ', $bits);
}

function sheet_brand_phone_email_line(array $brand): string
{
    $bits = [];
    $phone = sheet_brand_phone($brand);
    $email = trim((string) ($brand['email'] ?? ''));
    if ($phone !== '') {
        $bits[] = $phone;
    }
    if ($email !== '') {
        $bits[] = h($email);
    }
    return implode(' · ', $bits);
}

function sheet_is_receipt(array $d): bool
{
    return ($d['doc']['kind'] ?? '') === 'receipt';
}

function sheet_received_amount(array $d): float
{
    $s = $d['settlement'] ?? [];
    $got = (float) ($s['received'] ?? ($d['doc']['allocated_amount'] ?? 0));
    if ($got > 0.009) {
        return $got;
    }
    $paid = (float) ($d['paid'] ?? 0);
    if ($paid > 0.009) {
        return $paid;
    }
    return (float) ($d['total'] ?? 0);
}

function sheet_due_amount(array $d): float
{
    if (!sheet_is_receipt($d)) {
        if (function_exists('document_due_amount') && isset($d['doc'])) {
            return max(0, (float) document_due_amount($d['doc']));
        }
        return max(0, (float) ($d['balance'] ?? 0));
    }
    $s = $d['settlement'] ?? [];
    $doc = $d['doc'] ?? [];
    // Linked invoice/expense payments store remain on invoice_balance.
    // document_due_amount() returns 0 for those rows so debtors lists do not
    // double-count; every printed sheet (classic Amount due, Trade Balance,
    // thermal, PDF) still needs the amount still due.
    $parentDue = (float) ($s['invoice_balance'] ?? $doc['invoice_balance'] ?? 0);
    $ownDue = (float) ($s['balance'] ?? 0);
    // Fallback when lines still show the invoice total but cash taken is less.
    $gap = max(0, round((float) ($d['total'] ?? 0) - sheet_received_amount($d), 2));
    $due = max($parentDue, $ownDue, $gap);
    if ($due > 0.009) {
        return $due;
    }
    if (function_exists('document_due_amount')) {
        return max(0, (float) document_due_amount($doc));
    }
    return max(0, (float) ($d['balance'] ?? 0));
}

function sheet_words_amount(array $d): float
{
    return sheet_is_receipt($d) ? sheet_received_amount($d) : (float) ($d['total'] ?? 0);
}

function render_hero_money(array $d, string $class = 'd-total', string $valueTag = 'span'): void
{
    $receipt = sheet_is_receipt($d);
    $label = $receipt ? 'Received' : 'Total';
    $amt = $receipt ? sheet_received_amount($d) : (float) ($d['total'] ?? 0);
    echo '<div class="' . h($class) . '"><span>' . h($label) . '</span><' . $valueTag . '>' . h(money($amt, $d['cur'])) . '</' . $valueTag . '></div>';
}

function render_package_total_line(array $d, string $class = 'd-sum', string $valueTag = 'span'): void
{
    if (!sheet_is_receipt($d)) {
        return;
    }
    echo '<div class="' . h($class) . '"><span>Total</span><' . $valueTag . '>' . h(money((float) ($d['total'] ?? 0), $d['cur'])) . '</' . $valueTag . '></div>';
}

function render_sums_close(array $d, string $heroClass = 'd-total', string $sumClass = 'd-sum', string $valueTag = 'span'): void
{
    render_package_total_line($d, $sumClass, $valueTag);
    render_hero_money($d, $heroClass, $valueTag);
    render_fx_equiv($d);
    render_settlement($d);
}

function render_settlement(array $d): void
{
    if (!sheet_is_receipt($d)) {
        return;
    }
    $due = sheet_due_amount($d);
    $open = $due > 0.009;
    ?>
    <div class="d-rd">
      <div class="d-rd-row<?= $open ? ' is-open' : '' ?>">
        <span>Amount due</span>
        <b><?= h(money($due, $d['cur'])) ?></b>
      </div>
    </div>
    <?php
}

function sheet_shows_money(array $d): bool
{
    return kind_shows_money((string) ($d['doc']['kind'] ?? ''));
}

function render_fx_equiv(array $d, $amount = null): void
{
    if (!sheet_shows_fx($d)) {
        return;
    }
    $amt = $amount === null
        ? (sheet_is_receipt($d) ? sheet_received_amount($d) : (float) $d['total'])
        : (float) $amount;
    $alt = $d['alt_cur'] ?? other_currency($d['cur']);
    $home = $d['home_cur'] ?? default_currency();
    $conv = convert_money($amt, $d['cur'], $alt, $d['fx_rate'] ?? null, $home);
    $rate = (float) ($d['fx_rate'] ?? fx_home_per_usd());
    ?>
    <div class="d-fx"><?= h(money($conv, $alt)) ?> <em>at <?= h(fx_rate_label($rate, $home)) ?></em></div>
    <?php
}

function sheet_tick(string $method, string $want): string
{
    return $method === $want ? 'is-on' : '';
}

function render_line_table(array $doc, string $color, string $tint, array $opts = []): void
{
    $items = $doc['items'] ?? [];
    $rows = $items;
    $min = $opts['min'] ?? 4;
    while (count($rows) < $min) {
        $rows[] = null;
    }
    $cur = doc_currency($doc);
    // Default on so print/share/PDF sheets (including older docs) show line numbers.
    $serial = array_key_exists('serial', $opts) ? !empty($opts['serial']) : true;
    $cls = $opts['class'] ?? '';
    $qtyOnly = in_array(($doc['kind'] ?? ''), ['delivery', 'return_note'], true);
    $taxName = trim((string) ($opts['tax_name'] ?? ''));
    if ($taxName === '') {
        $taxName = company_tax_name();
    }
    $compact = !empty($opts['compact']);
    $entries = function_exists('company_line_column_entries') ? company_line_column_entries() : [];
    $cols = [];
    foreach ($entries as $e) {
        $key = (string) ($e['key'] ?? '');
        if ($key === '') {
            continue;
        }
        if ($qtyOnly && in_array($key, ['rate', 'total', 'vat'], true)) {
            continue;
        }
        if ($key === 'vat' && (!doc_shows_vat($doc) || $qtyOnly)) {
            continue;
        }
        $cols[] = $e;
    }
    $keys = array_column($cols, 'key');
    $colItem = in_array('item', $keys, true);
    $colDesc = in_array('description', $keys, true);
    $colQty = in_array('qty', $keys, true);
    $colRate = !$qtyOnly && in_array('rate', $keys, true);
    $colTotal = !$qtyOnly && in_array('total', $keys, true);
    $showVat = in_array('vat', $keys, true);
    $customCols = array_values(array_filter($cols, static fn (array $e) => empty($e['builtin'])));
    $detailCols = array_values(array_filter(
        $cols,
        static fn (array $e) => !in_array((string) ($e['key'] ?? ''), ['qty', 'rate', 'total', 'vat'], true)
    ));
    $colDetails = $detailCols !== [];
    $detailsHead = '';
    if (count($detailCols) === 1) {
        $detailsHead = (string) ($detailCols[0]['label'] ?? 'Item');
    } elseif (count($detailCols) > 1) {
        $detailsHead = implode(' / ', array_map(
            static fn (array $c) => (string) ($c['label'] ?? $c['key'] ?? ''),
            $detailCols
        ));
    }
    $amountHead = $colTotal ? 'Amount' : ($colRate ? 'Unit price' : '');
    // Keep short thermal defaults unless the company renamed the money column.
    if ($colTotal) {
        foreach ($cols as $c) {
            if (($c['key'] ?? '') === 'total') {
                $lab = trim((string) ($c['label'] ?? ''));
                if ($lab !== '' && strcasecmp($lab, 'Total Amt') !== 0) {
                    $amountHead = $lab;
                }
                break;
            }
        }
    } elseif ($colRate) {
        foreach ($cols as $c) {
            if (($c['key'] ?? '') === 'rate') {
                $lab = trim((string) ($c['label'] ?? ''));
                if ($lab !== '' && strcasecmp($lab, 'Unit price') !== 0) {
                    $amountHead = $lab;
                }
                break;
            }
        }
    }
    if (!$cols) {
        $cols = [['key' => 'total', 'label' => 'Total Amt', 'builtin' => true]];
        $colTotal = !$qtyOnly;
        $keys = ['total'];
        $amountHead = 'Total Amt';
    }
    ?>
    <table class="d-lines <?= h($cls) ?>">
      <thead>
        <tr style="background:<?= h($color) ?>;color:#fff">
          <?php if ($compact): ?>
            <?php if ($serial): ?><th class="c" style="width:28px">No.</th><?php endif; ?>
            <?php if ($colDetails): ?><th><?= h($detailsHead !== '' ? $detailsHead : 'Item') ?></th><?php endif; ?>
            <?php if ($colQty): ?><th class="c" style="width:12%">Qty</th><?php endif; ?>
            <?php if ($colTotal || $colRate): ?><th class="r" style="width:28%"><?= h($amountHead) ?></th><?php endif; ?>
          <?php else: ?>
            <?php if ($serial): ?><th class="c" style="width:44px">No.</th><?php endif; ?>
            <?php foreach ($cols as $col):
                $key = (string) $col['key'];
                $label = (string) ($col['label'] ?? $key);
                $clsTh = match ($key) {
                    'qty', 'vat' => 'c',
                    'rate', 'total' => 'r',
                    default => '',
                };
                $width = match ($key) {
                    'item' => 'width:22%',
                    'qty' => 'width:64px',
                    'rate' => 'width:110px',
                    'total' => 'width:120px',
                    'vat' => 'width:44px',
                    default => '',
                };
                $head = $key === 'vat' ? $taxName : $label;
                ?>
              <th<?= $clsTh !== '' ? ' class="' . h($clsTh) . '"' : '' ?><?= $width !== '' ? ' style="' . h($width) . '"' : '' ?>><?= h($head) ?></th>
            <?php endforeach; ?>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $i => $item): ?>
          <tr style="background:<?= $i % 2 ? h($tint) : '#fff' ?>">
            <?php if ($compact): ?>
              <?php if ($serial): ?><td class="c"><?= $item ? (string) ($i + 1) : '' ?></td><?php endif; ?>
              <?php if ($colDetails): ?>
              <td class="desc"><?php
                if (!$item) {
                    echo '&nbsp;';
                } else {
                    $parts = [];
                    $singleDetail = count($detailCols) === 1;
                    foreach ($detailCols as $col) {
                        $key = (string) $col['key'];
                        $label = (string) ($col['label'] ?? $key);
                        if ($key === 'item') {
                            $name = line_item_name($item);
                            if ($name !== '') {
                                $parts[] = '<span class="item">' . h($name) . '</span>';
                            }
                            continue;
                        }
                        if ($key === 'description') {
                            // Thermal rolls: product name only - long stock blurbs make sales slips too tall.
                            if (!empty($opts['name_only'])) {
                                $nameOnly = line_item_name($item);
                                if ($nameOnly !== '') {
                                    // Description-only column layouts still need the name on the slip.
                                    if (!$colItem) {
                                        $parts[] = '<span class="item">' . h($nameOnly) . '</span>';
                                    }
                                    continue;
                                }
                            }
                            $desc = line_item_description($item);
                            if ($desc !== '') {
                                $parts[] = '<span class="twin-desc">' . nl2br(h($desc), false) . '</span>';
                            }
                            continue;
                        }
                        $val = function_exists('line_item_extra') ? line_item_extra($item, $key) : '';
                        if ($val !== '') {
                            // One named column (e.g. Service): value only - title is already the header.
                            $parts[] = $singleDetail
                                ? '<span class="twin-desc">' . h($val) . '</span>'
                                : '<span class="twin-desc">' . h($label) . ': ' . h($val) . '</span>';
                        }
                    }
                    echo $parts ? implode(' ', $parts) : '&nbsp;';
                    if ($showVat && !empty($item['taxed'])) {
                        echo '<span class="twin-vat"> ' . h($taxName) . '</span>';
                    }
                }
              ?></td>
              <?php endif; ?>
              <?php if ($colQty): ?><td class="c"><?= $item ? h(format_qty($item['qty'])) : '' ?></td><?php endif; ?>
              <?php if ($colTotal): ?><td class="r"><?= $item ? h(money(line_amount($item), $cur)) : '' ?></td><?php elseif ($colRate): ?><td class="r"><?= $item ? h(money($item['rate'], $cur)) : '' ?></td><?php endif; ?>
            <?php else: ?>
              <?php if ($serial): ?><td class="c"><?= $item ? (string) ($i + 1) : '' ?></td><?php endif; ?>
              <?php foreach ($cols as $col):
                  $key = (string) $col['key'];
                  if ($key === 'item'): ?>
                <td class="item"><?= $item && line_item_name($item) !== '' ? h(line_item_name($item)) : '&nbsp;' ?></td>
                  <?php elseif ($key === 'description'): ?>
                <td class="desc"><?= $item && line_item_description($item) !== '' ? nl2br(h(line_item_description($item))) : '&nbsp;' ?></td>
                  <?php elseif ($key === 'qty'): ?>
                <td class="c"><?= $item ? h(format_qty($item['qty'])) : '' ?></td>
                  <?php elseif ($key === 'rate'): ?>
                <td class="r"><?= $item ? h(money($item['rate'], $cur)) : '' ?></td>
                  <?php elseif ($key === 'total'): ?>
                <td class="r"><?= $item ? h(money(line_amount($item), $cur)) : '' ?></td>
                  <?php elseif ($key === 'vat'): ?>
                <td class="c"><?= $item ? (!empty($item['taxed']) ? 'Y' : 'N') : '' ?></td>
                  <?php else: ?>
                <td><?php
                  if (!$item) {
                      echo '&nbsp;';
                  } else {
                      $val = function_exists('line_item_extra') ? line_item_extra($item, $key) : '';
                      echo $val !== '' ? h($val) : '&nbsp;';
                  }
                ?></td>
                  <?php endif;
              endforeach; ?>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php
}

function render_party_contact(array $doc, bool $singleColumn = false, bool $nameFullRow = true): void
{
    $lines = function_exists('document_party_to_lines') ? document_party_to_lines($doc) : [];
    $nameLine = null;
    // Name (person or company) always gets its own full-width row so long
    // values wrap instead of sharing a column with Email/Tel and truncating.
    if ($nameFullRow && $lines !== []) {
        foreach ($lines as $i => $line) {
            $lab = mb_strtolower(trim((string) ($line['label'] ?? '')));
            if ($lab === 'name') {
                $nameLine = $line;
                array_splice($lines, $i, 1);
                break;
            }
        }
    }
    $renderRow = static function (array $line, string $extraClass = ''): void {
        $label = trim((string) ($line['label'] ?? ''));
        $text = (string) ($line['value'] ?? '');
        $cls = 'd-party-row' . (!empty($line['nl']) ? ' d-party-addr' : '') . ($extraClass !== '' ? ' ' . $extraClass : '');
        echo '<div class="' . $cls . '">';
        if ($label !== '') {
            echo '<b class="d-party-k">' . h($label) . ':</b>';
        }
        echo '<span class="d-party-v">' . (!empty($line['nl']) ? nl2br(h($text)) : h($text)) . '</span>';
        echo '</div>';
    };
    $n = count($lines);
    if ($singleColumn || $n <= 1) {
        $cols = [$lines];
    } else {
        $split = (int) ceil($n / 2);
        $cols = [array_slice($lines, 0, $split), array_slice($lines, $split)];
    }
    $blockClass = 'd-party-block';
    if (count($cols) > 1) {
        $blockClass .= ' d-party-cols';
    }
    if ($nameLine !== null) {
        $blockClass .= ' has-name-full';
    }
    echo '<div class="' . $blockClass . '">';
    if ($nameLine !== null) {
        $renderRow($nameLine, 'd-party-name-row');
    }
    foreach ($cols as $col) {
        if ($col === []) {
            continue;
        }
        echo '<div class="d-party-col">';
        foreach ($col as $line) {
            $renderRow($line);
        }
        echo '</div>';
    }
    echo '</div>';
}

function render_amount_words(array $d): void
{
    if (!function_exists('sheet_shows_money') || !sheet_shows_money($d)) {
        return;
    }
    if (!function_exists('amount_in_words')) {
        return;
    }
    $words = trim((string) amount_in_words(sheet_words_amount($d), $d['cur'] ?? null));
    if ($words === '') {
        return;
    }
    echo '<p class="d-words">Amount in words: <b>' . h($words) . '</b></p>';
}

function slip_plain(string $text): string
{
    return str_replace(["\u{2014}", "\u{2013}", "\u{2212}", '-', '-', '-'], '-', $text);
}

function slip_item_summary(array $doc): string
{
    $parts = [];
    foreach ($doc['items'] ?? [] as $item) {
        if (!is_array($item)) {
            continue;
        }
        $name = function_exists('line_item_name') ? trim((string) line_item_name($item)) : trim((string) ($item['item_name'] ?? ''));
        $desc = function_exists('line_item_description') ? trim((string) line_item_description($item)) : trim((string) ($item['description'] ?? ''));
        $bit = $name;
        if ($desc !== '' && strcasecmp($desc, $name) !== 0) {
            $bit = $bit === '' ? $desc : $bit . ' - ' . $desc;
        }
        if ($bit !== '') {
            $parts[] = $bit;
        }
    }
    return slip_plain(implode('; ', $parts));
}

function slip_cash_label(string $cur): string
{
    $cur = strtoupper(trim($cur));
    return match ($cur) {
        'UGX' => 'Shs.',
        'KES' => 'KSh',
        'TZS' => 'TSh',
        default => $cur !== '' ? $cur : 'Amt',
    };
}

function slip_to_lines(array $doc): array
{
    $filled = function_exists('document_party_to_lines') ? document_party_to_lines($doc) : [];
    $byLabel = [];
    foreach ($filled as $line) {
        $byLabel[mb_strtolower(trim((string) ($line['label'] ?? '')))] = $line;
    }
    $entity = function_exists('party_entity') ? party_entity([
        'entity' => (string) ($doc['party_entity'] ?? ''),
        'tin' => (string) ($doc['party_tin'] ?? ''),
        'contact_person' => (string) ($doc['party_contact'] ?? ''),
        'name' => (string) ($doc['party_name'] ?? ''),
    ]) : 'person';
    $profileKey = function_exists('entity_to_client_profile') ? entity_to_client_profile($entity) : 'people';
    $addrLabel = $profileKey === 'people' ? 'Residence' : 'Address';
    $labelForKey = [
        'contact_person' => 'Attn',
        'tin' => 'TIN',
        'phone' => 'Tel',
        'phone2' => 'Tel 2',
        'email' => 'Email',
        'address' => $addrLabel,
        'city' => 'City',
        'country' => 'Country',
    ];
    $out = [];
    $seen = [];
    $out[] = $byLabel['name'] ?? ['label' => 'Name', 'value' => trim((string) ($doc['party_name'] ?? ''))];
    $seen['name'] = true;
    if (!function_exists('client_to_order')) {
        return $filled ?: $out;
    }
    foreach (client_to_order(null, $profileKey) as $item) {
        if (($item['kind'] ?? '') === 'extra') {
            $lab = trim((string) ($item['label'] ?? ''));
            if ($lab === '') {
                continue;
            }
            $key = mb_strtolower($lab);
            $out[] = $byLabel[$key] ?? ['label' => $lab, 'value' => '', 'nl' => false];
            $seen[$key] = true;
            continue;
        }
        $k = (string) ($item['key'] ?? '');
        $lab = $labelForKey[$k] ?? '';
        if ($lab === '') {
            continue;
        }
        $key = mb_strtolower($lab);
        $out[] = $byLabel[$key] ?? ['label' => $lab, 'value' => '', 'nl' => $k === 'address'];
        $seen[$key] = true;
    }
    foreach ($filled as $line) {
        $key = mb_strtolower(trim((string) ($line['label'] ?? '')));
        if ($key === '' || !empty($seen[$key])) {
            continue;
        }
        $out[] = $line;
        $seen[$key] = true;
    }
    return $out;
}

function render_slip_dot(string $label, string $value, string $cls = ''): void
{
    $label = trim($label);
    echo '<p class="slip-line' . ($cls !== '' ? ' ' . $cls : '') . '">';
    if ($label !== '') {
        echo '<b>' . h($label) . '</b> ';
    }
    echo '<span>' . h(slip_plain($value)) . '</span></p>';
}

function render_slip_field_grid(array $lines): void
{
    $n = count($lines);
    $split = $n > 1 ? (int) ceil($n / 2) : $n;
    $cols = $n > 1 ? [array_slice($lines, 0, $split), array_slice($lines, $split)] : [$lines];
    echo '<div class="slip-fields' . ($n > 1 ? ' is-cols' : '') . '">';
    foreach ($cols as $col) {
        echo '<div class="slip-col">';
        foreach ($col as $line) {
            render_slip_dot((string) ($line['label'] ?? ''), (string) ($line['value'] ?? ''));
        }
        echo '</div>';
    }
    echo '</div>';
}

function slip_money_bits(array $d): array
{
    $doc = $d['doc'];
    $kind = (string) ($doc['kind'] ?? '');
    $paid = (float) ($kind === 'receipt'
        ? (($doc['settlement']['received'] ?? $doc['allocated_amount'] ?? $d['total']))
        : ($doc['paid'] ?? 0));
    if ($kind === 'invoice' && $paid <= 0 && !empty($d['paid'])) {
        $paid = (float) $d['paid'];
    }
    $due = sheet_is_receipt($d) ? sheet_due_amount($d) : max(0, round((float) $d['total'] - $paid, 2));
    $how = trim((string) (($d['methods'][$d['method'] ?? ''] ?? '') ?: ($d['method'] ?? '')));
    $wordAmt = sheet_is_receipt($d) ? $paid : (float) ($d['total'] ?? 0);
    $words = function_exists('amount_in_words') ? trim((string) amount_in_words($wordAmt, $d['cur'] ?? null)) : '';
    return [$paid, $due, $how, $words];
}

function format_letter_html(string $body): string
{
    $html = sanitize_rich_html($body);
    if ($html === '') {
        return '';
    }
    $html = preg_replace('/<p(\s|>)/i', '<p class="corr-p"$1', $html) ?? $html;
    $html = preg_replace('/font-size\s*:\s*[^;"]+;?/i', '', $html) ?? $html;
    if (!preg_match('/<(p|ul|ol|div)\b/i', $html)) {
        $html = '<p class="corr-p">' . $html . '</p>';
    }
    return $html;
}

function watermark_markup(array $d): string
{
    $src = trim((string) ($d['logo'] ?? ''));
    if ($src === '' && function_exists('document_logo_url')) {
        $brand = is_array($d['brand'] ?? null) ? $d['brand'] : [];
        $src = trim(document_logo_url($brand));
    }
    if ($src === '') {
        return '';
    }
    return '<img class="d-watermark" src="' . h($src) . '" alt="">';
}

function render_logo_watermark(array $d): void
{
    echo watermark_markup($d);
}

function sheet_uses_watermark(?array $doc = null): bool
{
    $key = doc_template_key($doc);
    if ($key === 'mark' || $key === 'bond') {
        return true;
    }
    return (int) (branding()['logo_bg'] ?? 0) === 1;
}

function inject_sheet_watermark(string $html, array $d, array $doc): string
{
    if (($doc['kind'] ?? '') === 'letter') {
        $html = preg_replace('/class="([^"]*invoice-sheet[^"]*)"/', 'class="$1 is-letter"', $html, 1) ?? $html;
    }
    if (function_exists('doc_template_is_thermal') ? doc_template_is_thermal($doc) : doc_template_key($doc) === 'thermal') {
        return $html;
    }
    if (!sheet_uses_watermark($doc)) {
        return $html;
    }
    $html = preg_replace('/class="([^"]*invoice-sheet[^"]*)"/', 'class="$1 has-wm"', $html, 1) ?? $html;
    if (!str_contains($html, 'd-watermark')) {
        $wm = watermark_markup($d);
        if ($wm !== '') {
            $html = preg_replace('/(<article\b[^>]*>)/', '$1' . $wm, $html, 1) ?? $html;
        }
    }
    return $html;
}

function render_letter_subject(array $doc): void
{
    $subject = trim((string) ($doc['subject'] ?? ''));
    if ($subject === '') {
        return;
    }
    ?>
    <p class="d-letter-sub"><span>Subject:</span> <?= h($subject) ?></p>
    <?php
}

function render_letter_to_label(string $label = 'To'): void
{
    ?>
    <div class="d-letter-to"><span><?= h($label) ?></span></div>
    <?php
}

function document_has_e_signature(array $doc): bool
{
    if (company_signature_url() === '') {
        return false;
    }
    // Thermal till sheets always stamp the approved company mark once it is saved.
    if (function_exists('doc_template_key') && doc_template_key($doc) === 'thermal') {
        return true;
    }
    return !empty($doc['add_signature']);
}

function render_company_signature(array $doc): void
{
    if (!document_has_e_signature($doc)) {
        return;
    }
    $thermal = function_exists('doc_template_key') && doc_template_key($doc) === 'thermal';
    $src = ($thermal && function_exists('company_signature_ink_url'))
        ? company_signature_ink_url()
        : company_signature_url();
    ?>
    <div class="d-sign has-stamp">
      <img src="<?= h($src) ?>" alt="Signature"<?= $thermal ? ' class="thermal-sign-img"' : '' ?>>
    </div>
    <?php
}

function render_letter_signature(array $doc): void
{
    render_company_signature($doc);
}

function render_authorized_signoff(array $doc, ?string $label = null): void
{
    if (($doc['kind'] ?? '') === 'letter') {
        return;
    }
    $label = $label ?? (function_exists('document_signoff_label') ? document_signoff_label($doc) : 'Authorized Signature');
    ?>
    <div class="auth-sign<?= document_has_e_signature($doc) ? ' has-stamp' : '' ?>">
      <?php render_company_signature($doc); ?>
      <p><?= h($label) ?></p>
    </div>
    <?php
}

function render_letter_body(array $doc): void
{
    ?>
    <div class="d-letter">
      <div class="d-letter-body"><?= format_letter_html((string) $doc['body']) ?></div>
      <?php render_letter_signature($doc); ?>
    </div>
    <?php
}

function render_print_document_page(array $doc, bool $pdf = false): void
{
    $brand = branding();
    $templateKey = doc_template_key($doc);
    $thermal = (function_exists('doc_template_is_thermal') ? doc_template_is_thermal($doc) : $templateKey === 'thermal')
        && ($doc['kind'] ?? '') !== 'custom'
        && ($doc['kind'] ?? '') !== 'expense';
    $trade = $templateKey === 'trade' && ($doc['kind'] ?? '') !== 'custom' && ($doc['kind'] ?? '') !== 'expense';
    $thermalMm = $thermal && function_exists('brand_thermal_width_mm')
        ? brand_thermal_width_mm($brand)
        : 58;
    // Short fallback height - print-sheet.js rewrites to measured slip height
    // before print. A 297mm fallback made rolls feed a near-A4 blank band.
    $pageSize = $thermal ? ($thermalMm . 'mm 120mm') : ($trade ? 'A5' : 'A4');
    $thermalPageName = $thermalMm === 80 ? 'thermal-roll-80' : 'thermal-roll';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title><?= h(function_exists('document_download_filename') ? document_download_filename($doc) : ((string) ($doc['number'] ?? 'document') . '.pdf')) ?></title>
  <meta name="format-detection" content="telephone=no,email=no,address=no,date=no">
  <?php product_icons(); ?>
  <?php folio_css_links(true, true); ?>
  <?php folio_font_links(); ?>
  <style>
    :root { <?= brand_css_vars($brand) ?> }
    @page { size: <?= $pageSize ?>; margin: 0; }
    <?php if ($thermal): ?>
    @page thermal-roll { size: 58mm 120mm; margin: 0; }
    @page thermal-roll-80 { size: 80mm 120mm; margin: 0; }
    .invoice-sheet.sheet-thermal {
      page: <?= $thermalPageName ?>;
      display: block !important;
      height: auto !important;
      min-height: 0 !important;
    }
    .invoice-sheet.sheet-thermal .doc-authenticity,
    .invoice-sheet.sheet-thermal .thermal-thanks {
      margin-top: 6px !important;
    }
    <?php elseif ($trade): ?>
    @page trade-a5 { size: A5; margin: 0; }
    .invoice-sheet.sheet-trade { page: trade-a5; }
    <?php endif; ?>
  </style>
</head>
<body
  class="print-body<?= $thermal ? ' print-thermal' : '' ?><?= $trade ? ' print-trade' : '' ?>"
  <?php if ($thermal): ?>data-thermal-mm="<?= (int) $thermalMm ?>"<?php endif; ?>
>
  <div class="sheet-wrap">
    <div class="sheet-stage">
      <?php render_sheet($brand, $doc); ?>
    </div>
  </div>
  <div class="print-bar" data-print-bar>
    <?php if ($thermal): ?>
      <p class="print-bar-tip" data-print-tip>
        Tap Print — on Chrome (Android or desktop) we send straight to your Bluetooth pocket printer.
        We remember the last printer. System print and Save PDF work on every device.
      </p>
    <?php else: ?>
      <p class="print-bar-tip" data-print-tip hidden></p>
    <?php endif; ?>
    <div class="print-bar-actions">
      <button type="button" class="btn" data-print-pdf><?= icon('printer', 16) ?>Print</button>
      <?php
        $printBackHref = url('document_view.php?id=' . (int) ($doc['id'] ?? 0));
        $fromPrint = strtolower(trim((string) ($_GET['from'] ?? '')));
        $printNotes = trim((string) ($doc['notes'] ?? ''));
        // Sale → print: Back returns to the till, not a blank intermediate page.
        if ($fromPrint === 'sale'
            || (($doc['kind'] ?? '') === 'receipt' && $printNotes !== '' && strncasecmp($printNotes, 'Sale', 4) === 0)) {
            $printBackHref = url('sale.php');
        }
      ?>
      <button type="button" class="btn ghost" data-print-back data-href="<?= h($printBackHref) ?>">Back</button>
    </div>
  </div>
  <script src="<?= h(asset('js/sheet-fit.js')) ?>"></script>
  <script src="<?= h(asset('js/print-capabilities.js')) ?>"></script>
  <?php if ($thermal): ?>
  <script src="<?= h(asset('js/thermal-bluetooth.js')) ?>"></script>
  <script
    src="<?= h(asset('js/print-sheet.js')) ?>"
    data-html2pdf="<?= h(asset('js/vendor/html2pdf.bundle.min.js')) ?>"
    <?php if ((int) $thermalMm === 58): ?>data-thermal-pdf-print="1"<?php endif; ?>
  ></script>
  <?php else: ?>
  <script src="<?= h(asset('js/print-sheet.js')) ?>"></script>
  <?php endif; ?>
</body>
</html>
    <?php
}

function render_sheet_correspondence(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    $isCustom = ($doc['kind'] ?? '') === 'custom';
    $custom = $isCustom ? company_custom_doc() : default_custom_doc();
    $values = is_array($doc['custom_values'] ?? null) ? $doc['custom_values'] : [];
    $heading = trim((string) $d['heading']);
    $subject = trim((string) ($doc['subject'] ?? ''));
    $body = (string) ($doc['body'] ?? '');
    $showBody = !$isCustom || !empty($custom['has_body']) || trim($body) !== '';
    $wm = sheet_uses_watermark($doc);
    ?>
<article class="invoice-sheet sheet-corr<?= $wm && in_array(doc_template_key($doc), ['mark', 'bond'], true) ? ' sheet-' . h(doc_template_key($doc)) : '' ?>" style="<?= h($d['vars']) ?>">
  <header class="corr-head">
    <div class="corr-brand">
      <?php render_sheet_logo($d); ?>
      <div class="corr-co">
        <strong class="sheet-brand-strong"><?= h($brand['name']) ?></strong>
        <?php render_sheet_tagline($brand, 'sheet-tagline corr-deals'); ?>
        <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><div><?= sheet_brand_strong((string) $brand['address']) ?></div><?php endif; ?>
        <?php if (!empty($brand['city'])): ?><div><?= sheet_brand_strong((string) $brand['city']) ?></div><?php endif; ?>
        <?php if (trim((string) ($brand['phone'] ?? '')) !== ''): ?><div><?= sheet_brand_phone($brand) ?></div><?php endif; ?>
        <div><?= h($brand['email']) ?></div>
        <?php if (!empty($brand['website'])): ?><div><?= h($brand['website']) ?></div><?php endif; ?>
        <?php if (!empty($brand['tin'])): ?><div>TIN <?= h($brand['tin']) ?></div><?php endif; ?>
      </div>
    </div>
    <div class="corr-meta">
      <?php if ($heading !== ''): ?><p class="corr-kind" style="color:<?= h($d['color']) ?>"><?= h($heading) ?></p><?php endif; ?>
      <div><span>Date</span><b><?= h(format_date($doc['date'])) ?></b></div>
      <div><span>Ref</span><b><?= h($doc['number']) ?></b></div>
    </div>
  </header>
  <hr class="corr-rule" style="border-color:<?= h($d['color']) ?>">
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <div class="corr-to">
    <span>To</span>
    <?php render_party_contact($doc); ?>
  </div>
  <?php if ($subject !== ''): ?>
    <p class="corr-subject"><span>Subject:</span> <?= h($subject) ?></p>
  <?php endif; ?>
  <?php if ($isCustom && $custom['fields']): ?>
    <dl class="corr-fields">
      <?php foreach ($custom['fields'] as $field):
          $val = trim((string) ($values[$field['key']] ?? ''));
          if ($val === '') {
              continue;
          }
          ?>
        <div>
          <dt><?= h($field['label']) ?></dt>
          <dd><?= nl2br(h($val)) ?></dd>
        </div>
      <?php endforeach; ?>
    </dl>
  <?php endif; ?>
  <?php if ($showBody): ?>
    <div class="corr-body"><?= format_letter_html($body) ?></div>
  <?php endif; ?>
  <?php render_letter_signature($doc); ?>
  <footer class="corr-sign">
    <p>Yours faithfully,</p>
    <p><?= sheet_brand_name($brand) ?></p>
  </footer>
</article>
<?php
}

function render_sheet_folio(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-folio" style="<?= h($d['vars']) ?>">
  <header class="d-row">
    <div>
      <?php render_sheet_logo($d); ?>
      <div class="d-co">
        <?php if (trim((string) ($brand['name'] ?? '')) !== ''): ?><div><?= sheet_brand_name($brand) ?></div><?php endif; ?>
        <?php render_sheet_tagline($brand); ?>
        <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><div><?= sheet_brand_strong((string) $brand['address']) ?></div><?php endif; ?>
        <?php if (!empty($brand['city'])): ?><div><?= sheet_brand_strong((string) $brand['city']) ?></div><?php endif; ?>
        <?php if (trim((string) ($brand['phone'] ?? '')) !== ''): ?><div><?= sheet_brand_phone($brand) ?></div><?php endif; ?>
        <div><?= h($brand['email']) ?></div>
        <div><?= h($brand['website']) ?></div>
        <?php if (!empty($brand['tin'])): ?><div>TIN <?= h($brand['tin']) ?></div><?php endif; ?>
      </div>
    </div>
    <div class="d-meta-box">
      <p class="d-title" style="color:<?= h($d['color']) ?>"><?= h($d['heading']) ?></p>
      <table class="meta">
        <tr><td class="k">DATE</td><td><?= h(format_date($doc['date'])) ?></td></tr>
        <tr><td class="k">No.</td><td><?= h($doc['number']) ?></td></tr>
        <?php if (kind_shows_money($doc['kind'] ?? '')): ?>
        <tr><td class="k">CURRENCY</td><td><?= h($d['cur']) ?></td></tr>
        <?php endif; ?>
        <?php if (document_shows_due_date($doc)): ?>
          <tr><td class="k">DUE DATE</td><td><strong><?= h(format_date($doc['due_date'])) ?></strong></td></tr>
        <?php endif; ?>
      </table>
    </div>
  </header>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <?php if (($doc['kind'] ?? '') === 'letter'): ?>
    <?php render_letter_to_label(); ?>
    <div class="d-party"><?php render_party_contact($doc); ?></div>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
  <div class="bar" style="background:<?= h($d['color']) ?>"><?= kind_shows_money($doc['kind'] ?? '') ? 'BILL TO' : 'TO' ?></div>
  <div class="d-party">
    <?php render_party_contact($doc); ?>
  </div>
  <?php if (kind_is_stationery($doc['kind'] ?? '')): ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php render_line_table($doc, $d['color'], $d['tint']); ?>
    <div class="d-split">
      <div class="d-notes">
        <div class="bar" style="background:<?= h($d['color']) ?>">OTHER COMMENTS</div>
        <div class="d-notes-body"><?= h($d['comments']) ?></div>
      </div>
      <?php if (kind_shows_money($doc['kind'] ?? '')): ?>
      <div class="d-totals">
        <div class="d-sums">
          <?php if (!empty($d['show_vat'])): ?>
            <div class="d-sum"><span><?= h($d['tax_label']) ?></span><span><?= h(money($d['vat'], $d['cur'])) ?></span></div>
          <?php endif; ?>
          <?php render_sums_close($d); ?>
          <?php render_amount_words($d); ?>
          <p class="d-payhint"><?= h($brand['payment_note'] ?? '') ?></p>
        </div>
      </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php endif; ?>
  <?php render_authorized_signoff($doc); ?>
  <footer class="d-foot">
    <p class="thanks">Thank You For Your Business!</p>
  </footer>
</article>
<?php
}

function render_sheet_ledger(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    $unit = ucfirst(currency_unit_name($d['cur']));
    ?>
<article class="invoice-sheet sheet-ledger" style="<?= h($d['vars']) ?>">
  <div class="ledger-top">
      <div class="ledger-brand">
      <?php render_sheet_logo($d, 'd-logo sm'); ?>
      <?php render_sheet_tagline($brand); ?>
      <div><?= sheet_brand_location($brand, false) ?><?php if (trim((string) ($brand['email'] ?? '')) !== ''): ?><br><?= h($brand['email']) ?><?php endif; ?><?php if (trim((string) ($brand['phone'] ?? '')) !== ''): ?><br><?= sheet_brand_phone($brand) ?><?php endif; ?></div>
    </div>
    <h1><?= h($d['heading']) ?></h1>
    <div class="ledger-no">No. <?= h($doc['number']) ?></div>
  </div>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <div class="ledger-grid">
    <label>Date <b><?= h(format_date($doc['date'])) ?></b></label>
    <label><?= document_shows_due_date($doc) ? 'Due' : 'Date' ?> <b><?= h(format_date(document_shows_due_date($doc) ? $doc['due_date'] : $doc['date'])) ?></b></label>
    <?php if (kind_shows_money($doc['kind'] ?? '')): ?>
    <div class="ledger-amt"><span><?= h($d['cur']) ?></span><strong><?= h(number_format(sheet_is_receipt($d) ? sheet_received_amount($d) : (float) $d['total'], currency_decimals($d['cur']))) ?></strong></div>
    <?php endif; ?>
    <div class="wide ledger-parties<?= (($doc['kind'] ?? '') === 'letter') ? ' is-solo' : '' ?>">
      <?php if (($doc['kind'] ?? '') !== 'letter'): ?>
      <div class="ledger-from">
        <span>From</span>
        <?= sheet_brand_name($brand) ?>
        <?php render_sheet_tagline($brand); ?>
        <p>
          <?= sheet_brand_strong((string) ($brand['address'] ?? '')) ?>
          <?php if (!empty($brand['city'])): ?><br><?= sheet_brand_strong((string) $brand['city']) ?><?php endif; ?>
          <?php if (!empty($brand['phone'])): ?><br><?= sheet_brand_phone($brand) ?><?php endif; ?>
          <?php if (!empty($brand['email'])): ?><br><?= h($brand['email']) ?><?php endif; ?>
          <?php if (!empty($brand['tin'])): ?><br>TIN <?= h($brand['tin']) ?><?php endif; ?>
        </p>
      </div>
      <?php endif; ?>
      <div class="ledger-to">
        <span<?= (($doc['kind'] ?? '') === 'letter') ? ' class="d-to-word"' : '' ?>>To</span>
        <?php render_party_contact($doc, true); ?>
      </div>
    </div>
  </div>
  <?php if (($doc['kind'] ?? '') === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
  <?php endif; ?>
  <?php if (kind_shows_money($doc['kind'] ?? '')): ?>
    <div style="text-align:right;margin:-4px 0 10px"><?php render_fx_equiv($d); ?></div>
  <?php endif; ?>
  <?php if (kind_shows_money($doc['kind'] ?? '')): ?>
  <div class="ledger-words">
    <span>Amount in words</span>
    <b><?= h(amount_in_words(sheet_words_amount($d), $d['cur'])) ?></b>
    <em><?= h($unit) ?></em>
  </div>
  <?php endif; ?>
  <?php if (kind_is_stationery($doc['kind'] ?? '')): ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php render_line_table($doc, $d['color'], $d['tint']); ?>
    <div class="ledger-bottom">
      <table class="ledger-acct">
        <?php if (sheet_shows_money($d)): ?>
        <tr><th>Acct.</th><td><?= h($brand['account_number'] ?: '-') ?></td></tr>
        <?php if ($doc['kind'] === 'receipt'): ?>
          <tr><th>RECEIVED:</th><td><?= h(money($d['settlement']['received'] ?? $d['total'], $d['cur'])) ?></td></tr>
          <tr><th>DUE:</th><td><?= h(money($d['settlement']['balance'] ?? 0, $d['cur'])) ?></td></tr>
        <?php endif; ?>
        <?php endif; ?>
      </table>
      <?php if (sheet_shows_money($d)): ?>
      <div class="ledger-pay">
        <?php foreach (['cash' => 'Cash', 'cheque' => 'Cheque', 'mobile-money' => 'Mobile money', 'bank-transfer' => 'Bank'] as $k => $label): ?>
          <span class="tick <?= sheet_tick($d['method'], $k) ?>"><?= h($label) ?></span>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="ledger-sign">
        <div><span>From</span><?= sheet_brand_name($brand) ?></div>
        <div><span>To</span><b><?= h($doc['party_name'] ?? '') ?></b></div>
        <div><span>By</span><?php render_company_signature($doc); ?><b><?= h($brand['account_name'] ?: 'Accounts') ?></b></div>
      </div>
    </div>
  <?php endif; ?>
</article>
<?php
}

function render_sheet_bill(array $d, string $variant): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    $primary = $variant === 'amber' ? $d['accent'] : $d['color'];
    $second = $variant === 'amber' ? $d['color'] : $d['accent'];
    ?>
<article class="invoice-sheet sheet-bill sheet-<?= h($variant) ?>" style="<?= h($d['vars']) ?>;--a:<?= h($primary) ?>;--b:<?= h($second) ?>">
  <div class="bill-corner tl" aria-hidden="true"></div>
  <div class="bill-corner br" aria-hidden="true"></div>
  <div class="bill-pad">
  <header class="bill-head">
    <?php render_sheet_logo($d, 'd-logo sm'); ?>
    <div>
      <h2 class="sheet-brand-strong"><?= h($brand['name']) ?></h2>
      <?php render_sheet_tagline($brand); ?>
      <p><?= sheet_brand_contact_line($brand) ?></p>
    </div>
  </header>
  <div class="bill-pill" style="background:<?= h($primary) ?>;color:<?= h(contrast_on($primary)) ?>"><?= h($d['heading']) ?></div>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <?php if (($doc['kind'] ?? '') === 'letter'): ?>
    <?php render_letter_to_label(); ?>
  <?php endif; ?>
  <div class="bill-who">
    <div>
      <div class="dot">No. <b><?= h($doc['number']) ?></b></div>
    </div>
    <div>
      <div class="dot">Date <b><?= h(format_date($doc['date'])) ?></b></div>
      <?php if (document_shows_due_date($doc)): ?><div class="dot">Due <b><?= h(format_date($doc['due_date'])) ?></b></div><?php endif; ?>
      <?php if (sheet_shows_money($d)): ?><div class="dot">Currency <b><?= h($d['cur']) ?></b></div><?php endif; ?>
    </div>
    <?php render_party_contact($doc); ?>
  </div>
  <?php if ($doc['kind'] === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php render_line_table($doc, $primary, $variant === 'amber' ? $d['accent_tint'] : $d['tint'], ['serial' => true, 'class' => 'bill-lines', 'min' => 2]); ?>
    <?php if (sheet_shows_money($d)): ?>
    <div class="bill-foot">
      <div class="bill-words"><span>In words</span><b><?= h(amount_in_words(sheet_words_amount($d), $d['cur'])) ?></b></div>
      <div class="bill-sums">
        <?php if (!empty($d['show_vat'])): ?><div><span><?= h($d['tax_label']) ?></span><b><?= h(money($d['vat'], $d['cur'])) ?></b></div><?php endif; ?>
        <?php render_sums_close($d, 'due', '', 'b'); ?>
      </div>
    </div>
    <?php endif; ?>
    <div class="bill-signs">
      <div>Received by</div>
      <div<?= document_has_e_signature($doc) ? ' class="has-stamp"' : '' ?>><?php render_company_signature($doc); ?><?= h(document_signoff_label($doc)) ?></div>
    </div>
  <?php endif; ?>
  </div>
</article>
<?php
}

function render_twin_half(array $d, string $label): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
    <div class="twin-copy">
      <div class="twin-label"><?= h($label) ?></div>
      <div class="twin-head">
        <?php render_sheet_logo($d, 'd-logo xs'); ?>
        <div>
          <?= sheet_brand_name($brand) ?>
          <?php render_sheet_tagline($brand); ?>
          <span><?= sheet_brand_location($brand, false) ?></span>
        </div>
      </div>
      <h3><?= h($d['heading']) ?></h3>
      <div class="twin-meta">Receipt No. <b><?= h($doc['number']) ?></b> · Date <b><?= h(format_date($doc['date'])) ?></b></div>
      <div class="twin-fields">
        <?php render_party_contact($doc); ?>
        <?php if (sheet_shows_money($d)): ?>
        <div><span><?= sheet_is_receipt($d) ? 'Received' : 'Amount' ?></span><b><?= h(money(sheet_is_receipt($d) ? sheet_received_amount($d) : (float) $d['total'], $d['cur'])) ?></b></div>
        <?php render_fx_equiv($d); ?>
        <div><span>Payment method</span><b><?= h($d['methods'][$d['method']] ?? ($d['method'] ?: '-')) ?></b></div>
        <?php endif; ?>
      </div>
      <?php if ($doc['kind'] === 'letter'): ?>
        <?php render_letter_subject($doc); ?>
        <?php render_letter_body($doc); ?>
      <?php else: ?>
        <?php render_line_table($doc, $d['deep'], $d['accent_tint'], ['min' => 3, 'class' => 'tiny twin-lines', 'compact' => true]); ?>
        <?php render_settlement($d); ?>
        <?php render_amount_words($d); ?>
      <?php endif; ?>
      <?php if (sheet_shows_money($d)): ?>
      <div class="twin-pay">
        <?php foreach (['cash' => 'CASH', 'cheque' => 'CHEQUE', 'bank-transfer' => 'BANK', 'mobile-money' => 'MOMO'] as $k => $lab): ?>
          <span class="tick <?= sheet_tick($d['method'], $k) ?>"><?= h($lab) ?></span>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <div class="twin-sign<?= (($doc['kind'] ?? '') !== 'letter' && document_has_e_signature($doc)) ? ' has-stamp' : '' ?>"><?php if (($doc['kind'] ?? '') !== 'letter') { render_company_signature($doc); } ?><?= h(document_signoff_label($doc)) ?></div>
      <?php
      if (($doc['kind'] ?? '') !== 'letter' && function_exists('render_document_authenticity')) {
          render_document_authenticity($brand, $doc);
      }
      ?>
    </div>
    <?php
}

function render_sheet_twin(array $d): void
{
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-twin" style="<?= h($d['vars']) ?>">
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <div class="twin-wrap">
    <?php render_twin_half($d, 'OFFICE COPY'); ?>
    <div class="twin-perf" aria-hidden="true"></div>
    <?php render_twin_half($d, 'CLIENT COPY'); ?>
  </div>
</article>
<?php
}

function render_sheet_stripe(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-stripe" style="<?= h($d['vars']) ?>">
  <div class="stripe-rail"></div>
  <div class="stripe-inner">
    <div class="stripe-banner">
      <?php render_sheet_logo($d, 'd-logo invert'); ?>
      <span><?= h($d['heading']) ?></span>
    </div>
    <div class="stripe-parties">
      <div class="stripe-from">
        <span>From</span>
        <?= sheet_brand_name($brand) ?>
        <?php render_sheet_tagline($brand); ?>
        <p>
          <?= sheet_brand_strong((string) ($brand['address'] ?? '')) ?>
          <?php if (!empty($brand['city'])): ?><br><?= sheet_brand_strong((string) $brand['city']) ?><?php endif; ?>
          <?php if (trim((string) ($brand['phone'] ?? '')) !== ''): ?><br><?= sheet_brand_phone($brand) ?><?php endif; ?>
          <?php if (!empty($brand['email'])): ?><br><?= h($brand['email']) ?><?php endif; ?>
          <?php if (!empty($brand['tin'])): ?><br>TIN <?= h($brand['tin']) ?><?php endif; ?>
        </p>
      </div>
      <div class="stripe-to">
        <span>To</span>
        <div class="stripe-to-fields">
          <?php render_party_contact($doc, true); ?>
        </div>
      </div>
    </div>
    <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
    <div class="stripe-meta">
      <div><span>Number</span><b><?= h($doc['number']) ?></b></div>
      <div><span>Date</span><b><?= h(format_date($doc['date'])) ?></b></div>
      <?php if (document_shows_due_date($doc)): ?><div><span>Due</span><b><?= h(format_date($doc['due_date'])) ?></b></div><?php endif; ?>
      <?php if (sheet_shows_money($d)): ?><div><span>Currency</span><b><?= h($d['cur']) ?></b></div><?php endif; ?>
    </div>
    <?php if ($doc['kind'] === 'letter'): ?>
      <?php render_letter_subject($doc); ?>
      <?php render_letter_body($doc); ?>
    <?php else: ?>
      <p class="stripe-h">Line details</p>
      <?php render_line_table($doc, $d['color'], $d['accent_tint']); ?>
      <?php if (sheet_shows_money($d)): ?>
      <div class="stripe-payrow">
        <div>
          <span>Payment method</span>
          <em><?= h($d['methods'][$d['method']] ?? ($d['method'] ?: 'On account')) ?></em>
        </div>
        <div class="stripe-fare">
          <?php if (!empty($d['show_vat'])): ?><div><span><?= h($d['tax_name']) ?></span><b><?= h(money($d['vat'], $d['cur'])) ?></b></div><?php endif; ?>
          <?php render_sums_close($d, 'stripe-total', '', 'b'); ?>
        </div>
      </div>
      <?php render_amount_words($d); ?>
      <?php endif; ?>
    <?php endif; ?>
    <?php render_authorized_signoff($doc); ?>
  </div>
</article>
<?php
}

function render_sheet_estate(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-estate" style="<?= h($d['vars']) ?>">
  <div class="estate-band">
    <?php render_sheet_logo($d); ?>
    <div>
      <?php
      $estateTag = sheet_brand_tagline($brand);
      ?>
      <em><?= h($estateTag !== '' ? $estateTag : 'Estate books') ?></em>
      <h1 class="sheet-brand-strong"><?= h($brand['name']) ?></h1>
      <p><?= sheet_brand_location($brand, false) ?><?= !empty($brand['tin']) ? ' · TIN ' . h($brand['tin']) : '' ?></p>
    </div>
    <div class="estate-no">
      <span><?= h($d['heading']) ?></span>
      <b><?= h($doc['number']) ?></b>
    </div>
  </div>
  <div class="estate-gold"></div>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <div class="estate-who">
    <div class="estate-who-bar">
      <span>Prepared for</span>
      <div class="estate-who-meta">
        <div><span>Date</span><b><?= h(format_date($doc['date'])) ?></b></div>
        <?php if (document_shows_due_date($doc)): ?><div><span>Due</span><b><?= h(format_date($doc['due_date'])) ?></b></div><?php endif; ?>
        <?php if (sheet_shows_money($d)): ?><div><span>Currency</span><b><?= h($d['cur']) ?></b></div><?php endif; ?>
      </div>
    </div>
    <?php render_party_contact($doc); ?>
  </div>
  <?php if ($doc['kind'] === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php render_line_table($doc, $d['color'], $d['tint']); ?>
    <div class="estate-end">
      <div>
        <p><?= h($d['comments'] ?: ($brand['payment_note'] ?? '')) ?></p>
        <?php render_settlement($d); ?>
      </div>
      <?php if (sheet_shows_money($d)): ?>
      <div class="estate-total">
        <span><?= sheet_is_receipt($d) ? 'Received' : 'Total' ?></span>
        <b><?= h(money(sheet_is_receipt($d) ? sheet_received_amount($d) : (float) $d['total'], $d['cur'])) ?></b>
        <?php render_fx_equiv($d); ?>
        <small><?= h(amount_in_words(sheet_words_amount($d), $d['cur'])) ?></small>
      </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php render_authorized_signoff($doc); ?>
</article>
<?php
}

function render_sheet_night(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-night" style="<?= h($d['vars']) ?>">
  <div class="night-sky">
    <div>
      <?php render_sheet_logo($d, 'd-logo invert'); ?>
      <p><?= sheet_brand_name($brand) ?></p>
      <?php render_sheet_tagline($brand); ?>
    </div>
    <h1><?= h($d['heading']) ?></h1>
  </div>
  <div class="night-copper"></div>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <div class="night-body">
    <div class="night-pair">
      <div class="night-pair-bar">
        <span class="<?= ($doc['kind'] ?? '') === 'letter' ? 'd-to-word' : '' ?>"><?= ($doc['kind'] ?? '') === 'letter' ? 'To' : 'Client' ?></span>
        <div class="night-pair-ref">
          <span>Reference</span>
          <strong><?= h($doc['number']) ?></strong>
          <p><?= h(format_date($doc['date'])) ?><?php if (sheet_shows_money($d)): ?> · <?= h($d['cur']) ?><?php endif; ?>
            <?php if (document_shows_due_date($doc)): ?><br>Due <?= h(format_date($doc['due_date'])) ?><?php endif; ?>
          </p>
        </div>
      </div>
      <?php render_party_contact($doc); ?>
    </div>
    <?php if ($doc['kind'] === 'letter'): ?>
      <?php render_letter_subject($doc); ?>
      <?php render_letter_body($doc); ?>
    <?php else: ?>
      <?php render_line_table($doc, $d['color'], '#ffffff', ['serial' => true]); ?>
      <?php if (sheet_shows_money($d)): ?>
      <div class="night-total">
        <div>
          <span>In words</span>
          <p><?= h(amount_in_words(sheet_words_amount($d), $d['cur'])) ?></p>
          <?php render_settlement($d); ?>
        </div>
        <div>
          <b><?= h(money(sheet_is_receipt($d) ? sheet_received_amount($d) : (float) $d['total'], $d['cur'])) ?></b>
          <?php render_fx_equiv($d); ?>
        </div>
      </div>
      <?php endif; ?>
    <?php endif; ?>
    <?php render_authorized_signoff($doc); ?>
    <p class="night-foot"><?= sheet_brand_phone($brand) ?><?php if (trim((string) ($brand['email'] ?? '')) !== ''): ?> · <?= h($brand['email']) ?><?php endif; ?><?php if (!empty($brand['website'])): ?> · <?= h($brand['website']) ?><?php endif; ?></p>
  </div>
</article>
<?php
}

function render_sheet_atelier(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-atelier" style="<?= h($d['vars']) ?>">
  <header class="atelier-head">
    <div class="atelier-brand">
      <?php render_sheet_logo($d); ?>
      <p class="atelier-kicker sheet-brand-strong"><?= h($brand['name']) ?></p>
      <?php render_sheet_tagline($brand); ?>
      <p><?= sheet_brand_location($brand, false) ?><?= !empty($brand['tin']) ? ' · TIN ' . h($brand['tin']) : '' ?></p>
    </div>
    <div class="atelier-meta">
      <em><?= h($d['heading']) ?></em>
      <strong><?= h($doc['number']) ?></strong>
      <span>Issued <?= h(format_date($doc['date'])) ?></span>
      <?php if (document_shows_due_date($doc)): ?><span>Due <?= h(format_date($doc['due_date'])) ?></span><?php endif; ?>
      <?php if (sheet_shows_money($d)): ?><span><?= h($d['cur']) ?></span><?php endif; ?>
    </div>
  </header>
  <hr class="atelier-rule">
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <div class="atelier-party">
    <span class="<?= $doc['kind'] === 'letter' ? 'd-to-word' : '' ?>"><?= $doc['kind'] === 'letter' ? 'To' : 'Prepared for' ?></span>
    <?php render_party_contact($doc); ?>
  </div>
  <?php if ($doc['kind'] === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php render_line_table($doc, $d['deep'], $d['tint']); ?>
    <div class="atelier-end">
      <div class="atelier-note">
        <span>Notes</span>
        <p><?= h($d['comments'] ?: ($brand['payment_note'] ?? '')) ?></p>
      </div>
      <?php if (sheet_shows_money($d)): ?>
      <div class="atelier-totals">
        <div class="atelier-sums">
          <?php if (!empty($d['show_vat'])): ?><div><span><?= h($d['tax_label']) ?></span><b><?= h(money($d['vat'], $d['cur'])) ?></b></div><?php endif; ?>
          <?php render_sums_close($d, 'atelier-total', '', 'b'); ?>
        </div>
        <?php render_amount_words($d); ?>
      </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php render_authorized_signoff($doc); ?>
  <footer class="atelier-foot">
    <?= sheet_brand_phone($brand) ?><?php if (trim((string) ($brand['email'] ?? '')) !== ''): ?> · <?= h($brand['email']) ?><?php endif; ?><?php if (!empty($brand['website'])): ?> · <?= h($brand['website']) ?><?php endif; ?>
  </footer>
</article>
<?php
}

function render_sheet_seal(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-seal" style="<?= h($d['vars']) ?>">
  <header class="seal-head">
    <?php render_sheet_logo($d); ?>
    <h1 class="sheet-brand-strong"><?= h($brand['name']) ?></h1>
    <?php render_sheet_tagline($brand); ?>
    <p><?= sheet_brand_contact_line($brand) ?></p>
    <div class="seal-title">
      <i></i>
      <strong><?= h($d['heading']) ?></strong>
      <i></i>
    </div>
  </header>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <?php
    $sealMetaCount = 2; // date + reference
    if (document_shows_due_date($doc)) {
        $sealMetaCount++;
    }
    if (sheet_shows_money($d)) {
        $sealMetaCount++;
    }
  ?>
  <div class="seal-meta" style="grid-template-columns:repeat(<?= (int) $sealMetaCount ?>,minmax(0,1fr))">
    <div><span>Reference</span><b><?= h($doc['number']) ?></b></div>
    <div><span>Date</span><b><?= h(format_date($doc['date'])) ?></b></div>
    <?php if (document_shows_due_date($doc)): ?><div><span>Due</span><b><?= h(format_date($doc['due_date'])) ?></b></div><?php endif; ?>
    <?php if (sheet_shows_money($d)): ?><div><span>Currency</span><b><?= h($d['cur']) ?></b></div><?php endif; ?>
  </div>
  <div class="seal-for">
    <span class="<?= $doc['kind'] === 'letter' ? 'd-to-word' : '' ?>"><?= $doc['kind'] === 'letter' ? 'To' : 'In account with' ?></span>
    <?php render_party_contact($doc); ?>
  </div>
  <?php if ($doc['kind'] === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php render_line_table($doc, $d['deep'], $d['tint']); ?>
    <div class="seal-end">
      <p><?= h($d['comments'] ?: ($brand['payment_note'] ?? '')) ?></p>
      <?php if (sheet_shows_money($d)): ?>
      <div class="seal-totals">
        <aside>
          <?php if (!empty($d['show_vat'])): ?><div><span><?= h($d['tax_label']) ?></span><b><?= h(money($d['vat'], $d['cur'])) ?></b></div><?php endif; ?>
          <?php render_sums_close($d, 'seal-due', '', 'b'); ?>
        </aside>
        <?php render_amount_words($d); ?>
      </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <footer class="seal-sign">
    <div class="seal-sign-col">
      <div class="seal-sign-mark" aria-hidden="true"></div>
      <div class="seal-sign-label">For and on behalf of <?= h($brand['name']) ?></div>
    </div>
    <div class="seal-sign-col<?= (($doc['kind'] ?? '') !== 'letter' && document_has_e_signature($doc)) ? ' has-stamp' : '' ?>">
      <div class="seal-sign-mark"><?php if (($doc['kind'] ?? '') !== 'letter') { render_company_signature($doc); } ?></div>
      <div class="seal-sign-label"><?= ($doc['kind'] ?? '') === 'quotation' ? 'Prepared by' : 'Authorised' ?></div>
    </div>
  </footer>
</article>
<?php
}

function render_sheet_mark(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-mark" style="<?= h($d['vars']) ?>">
  <header class="mark-head">
    <div>
      <?php render_sheet_logo($d); ?>
      <div class="d-co">
        <?= sheet_brand_name($brand) ?>
        <?php render_sheet_tagline($brand); ?>
        <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><div><?= sheet_brand_strong((string) $brand['address']) ?></div><?php endif; ?>
        <?php if (sheet_brand_phone_email_line($brand) !== ''): ?><div><?= sheet_brand_phone_email_line($brand) ?></div><?php endif; ?>
        <?php if (!empty($brand['tin'])): ?><div>TIN <?= h($brand['tin']) ?></div><?php endif; ?>
      </div>
    </div>
    <div class="mark-meta">
      <p class="mark-kind"><?= h($d['heading']) ?></p>
      <div><span>Date</span><b><?= h(format_date($doc['date'])) ?></b></div>
      <div><span>No.</span><b><?= h($doc['number']) ?></b></div>
      <?php if (sheet_shows_money($d)): ?><div><span>Currency</span><b><?= h($d['cur']) ?></b></div><?php endif; ?>
    </div>
  </header>
  <hr class="mark-rule">
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <div class="mark-who">
    <span>To</span>
    <?php render_party_contact($doc); ?>
  </div>
  <?php if ($doc['kind'] === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php render_line_table($doc, $d['color'], $d['tint']); ?>
    <div class="d-split">
      <div class="d-notes">
        <div class="d-notes-body"><?= h($d['comments'] ?: ($brand['payment_note'] ?? '')) ?></div>
      </div>
      <?php if (sheet_shows_money($d)): ?>
      <div class="d-totals">
        <div class="d-sums">
          <?php if (!empty($d['show_vat'])): ?><div class="d-sum"><span><?= h($d['tax_label']) ?></span><b><?= h(money($d['vat'], $d['cur'])) ?></b></div><?php endif; ?>
          <?php render_sums_close($d, 'd-total', 'd-sum', 'b'); ?>
        </div>
        <?php render_amount_words($d); ?>
      </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php render_authorized_signoff($doc); ?>
</article>
<?php
}

function render_sheet_bond(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-bond" style="<?= h($d['vars']) ?>">
  <header class="bond-head">
    <div class="bond-brand">
      <?php render_sheet_logo($d, 'd-logo sm'); ?>
      <div>
        <?= sheet_brand_name($brand) ?>
        <?php render_sheet_tagline($brand); ?>
        <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><p><?= sheet_brand_strong((string) $brand['address']) ?></p><?php endif; ?>
        <?php if (sheet_brand_phone_email_line($brand) !== ''): ?><p><?= sheet_brand_phone_email_line($brand) ?></p><?php endif; ?>
      </div>
    </div>
    <div class="bond-stamp">
      <em><?= h($d['heading']) ?></em>
      <b><?= h($doc['number']) ?></b>
      <span><?= h(format_date($doc['date'])) ?></span>
    </div>
  </header>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
  <div class="bond-who">
    <span>In account with</span>
    <?php render_party_contact($doc); ?>
  </div>
  <?php if ($doc['kind'] === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php render_line_table($doc, $d['deep'], '#ffffff', ['class' => 'bond-lines', 'compact' => true]); ?>
    <div class="bond-end">
      <p><?= h($d['comments'] ?: ($brand['payment_note'] ?? '')) ?></p>
      <?php if (sheet_shows_money($d)): ?>
      <div class="bond-totals">
        <aside>
          <?php if (!empty($d['show_vat'])): ?><div><span><?= h($d['tax_label']) ?></span><b><?= h(money($d['vat'], $d['cur'])) ?></b></div><?php endif; ?>
          <?php render_sums_close($d, 'bond-due', '', 'b'); ?>
        </aside>
        <?php render_amount_words($d); ?>
      </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php render_authorized_signoff($doc); ?>
  <footer class="bond-foot"><?= h($brand['website'] ?: $brand['email']) ?></footer>
</article>
<?php
}

function render_sheet_frame(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-frame" style="<?= h($d['vars']) ?>">
  <div class="page-frame">
    <div class="page-frame-inner">
      <header class="d-row">
        <div>
          <?php render_sheet_logo($d); ?>
          <div class="d-co">
            <?= sheet_brand_name($brand) ?>
            <?php render_sheet_tagline($brand); ?>
            <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><div><?= sheet_brand_strong((string) $brand['address']) ?></div><?php endif; ?>
            <?php if (sheet_brand_phone_email_line($brand) !== ''): ?><div><?= sheet_brand_phone_email_line($brand) ?></div><?php endif; ?>
            <?php if (!empty($brand['tin'])): ?><div>TIN <?= h($brand['tin']) ?></div><?php endif; ?>
          </div>
        </div>
        <div class="d-meta-box">
          <p class="d-title" style="color:<?= h($d['color']) ?>"><?= h($d['heading']) ?></p>
          <table class="meta">
            <tr><td class="k">DATE</td><td><?= h(format_date($doc['date'])) ?></td></tr>
            <tr><td class="k">No.</td><td><?= h($doc['number']) ?></td></tr>
            <?php if (kind_shows_money($doc['kind'] ?? '')): ?>
            <tr><td class="k">CURRENCY</td><td><?= h($d['cur']) ?></td></tr>
            <?php endif; ?>
            <?php if (document_shows_due_date($doc)): ?>
              <tr><td class="k">DUE DATE</td><td><strong><?= h(format_date($doc['due_date'])) ?></strong></td></tr>
            <?php endif; ?>
          </table>
        </div>
      </header>
      <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
      <?php if (($doc['kind'] ?? '') === 'letter'): ?>
        <?php render_letter_to_label(); ?>
        <div class="d-party"><?php render_party_contact($doc); ?></div>
        <?php render_letter_subject($doc); ?>
        <?php render_letter_body($doc); ?>
      <?php else: ?>
      <div class="bar" style="background:<?= h($d['color']) ?>"><?= kind_shows_money($doc['kind'] ?? '') ? 'BILL TO' : 'TO' ?></div>
      <div class="d-party"><?php render_party_contact($doc); ?></div>
        <?php render_line_table($doc, $d['color'], $d['tint']); ?>
        <div class="d-split">
          <div class="d-notes">
            <div class="bar" style="background:<?= h($d['color']) ?>">OTHER COMMENTS</div>
            <div class="d-notes-body"><?= h($d['comments']) ?></div>
          </div>
          <?php if (kind_shows_money($doc['kind'] ?? '')): ?>
          <div class="d-totals">
            <div class="d-sums">
                  <?php if (!empty($d['show_vat'])): ?>
                <div class="d-sum"><span><?= h($d['tax_label']) ?></span><span><?= h(money($d['vat'], $d['cur'])) ?></span></div>
              <?php endif; ?>
              <?php render_sums_close($d); ?>
            </div>
            <?php render_amount_words($d); ?>
          </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <?php render_authorized_signoff($doc); ?>
      <footer class="d-foot">
        <p><?= sheet_brand_phone_email_line($brand) ?></p>
        <p class="thanks">Thank You For Your Business!</p>
      </footer>
    </div>
  </div>
</article>
<?php
}

function render_sheet_inset(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    ?>
<article class="invoice-sheet sheet-inset" style="<?= h($d['vars']) ?>">
  <div class="page-inset">
    <header class="d-row">
      <div>
        <?php render_sheet_logo($d); ?>
        <div class="d-co">
          <?= sheet_brand_name($brand) ?>
          <?php render_sheet_tagline($brand); ?>
          <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><div><?= sheet_brand_strong((string) $brand['address']) ?></div><?php endif; ?>
          <?php if (trim((string) ($brand['phone'] ?? '')) !== ''): ?><div><?= sheet_brand_phone($brand) ?></div><?php endif; ?>
          <div><?= h($brand['email']) ?></div>
        </div>
      </div>
      <div class="d-meta-box">
        <p class="d-title" style="color:<?= h($d['deep']) ?>"><?= h($d['heading']) ?></p>
        <table class="meta">
          <tr><td class="k">No.</td><td><?= h($doc['number']) ?></td></tr>
          <tr><td class="k">DATE</td><td><?= h(format_date($doc['date'])) ?></td></tr>
          <?php if (document_shows_due_date($doc)): ?>
            <tr><td class="k">DUE</td><td><?= h(format_date($doc['due_date'])) ?></td></tr>
          <?php endif; ?>
        </table>
      </div>
    </header>
    <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID - <?= h($doc['void_reason']) ?></p><?php endif; ?>
    <div class="inset-to">
      <span class="<?= ($doc['kind'] ?? '') === 'letter' ? 'd-to-word' : '' ?>"><?= ($doc['kind'] ?? '') === 'letter' ? 'To' : (kind_shows_money($doc['kind'] ?? '') ? 'Bill to' : 'To') ?></span>
      <?php render_party_contact($doc); ?>
    </div>
    <?php if (($doc['kind'] ?? '') === 'letter'): ?>
      <?php render_letter_subject($doc); ?>
      <?php render_letter_body($doc); ?>
    <?php else: ?>
      <?php render_line_table($doc, $d['deep'], $d['tint']); ?>
      <div class="d-split">
        <div class="d-notes">
          <div class="d-notes-body"><?= h($d['comments'] ?: ($brand['payment_note'] ?? '')) ?></div>
        </div>
        <?php if (kind_shows_money($doc['kind'] ?? '')): ?>
        <div class="d-totals">
          <div class="d-sums">
              <?php if (!empty($d['show_vat'])): ?>
              <div class="d-sum"><span><?= h($d['tax_label']) ?></span><span><?= h(money($d['vat'], $d['cur'])) ?></span></div>
            <?php endif; ?>
            <?php render_sums_close($d); ?>
          </div>
          <?php render_amount_words($d); ?>
        </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php render_authorized_signoff($doc); ?>
  </div>
</article>
<?php
}

function render_sheet_booklet(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    $kind = (string) ($doc['kind'] ?? '');
    $qtyOnly = in_array($kind, ['delivery', 'return_note'], true);
    $showMoney = sheet_shows_money($d) && !$qtyOnly;
    [$paid, $due, $how, $words] = slip_money_bits($d);
    $rest = [];
    foreach (slip_to_lines($doc) as $line) {
        if (mb_strtolower((string) ($line['label'] ?? '')) === 'name') {
            continue;
        }
        $rest[] = $line;
    }
    $note = trim((string) ($d['comments'] ?? ''));
    $pay = $kind === 'invoice' ? trim((string) ($brand['payment_note'] ?? '')) : '';
    ?>
<article class="invoice-sheet sheet-booklet" style="<?= h($d['vars']) ?>">
  <div class="booklet-page">
    <header class="booklet-head">
      <?php render_sheet_logo($d, 'd-logo sm booklet-logo'); ?>
      <h1 class="slip-brand sheet-brand-strong"><?= h((string) $brand['name']) ?></h1>
      <?php render_sheet_tagline($brand, 'sheet-tagline slip-motto'); ?>
      <div class="slip-co">
        <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><div><?= sheet_brand_strong(slip_plain((string) $brand['address'])) ?></div><?php endif; ?>
        <?php if (trim((string) ($brand['city'] ?? '')) !== ''): ?><div><?= sheet_brand_strong(slip_plain((string) $brand['city'])) ?></div><?php endif; ?>
        <?php if (trim((string) ($brand['phone'] ?? '')) !== ''): ?><div><?= sheet_brand_strong(slip_plain((string) $brand['phone'])) ?></div><?php endif; ?>
        <?php if (trim((string) ($brand['email'] ?? '')) !== ''): ?><div><?= h(slip_plain((string) $brand['email'])) ?></div><?php endif; ?>
        <?php if (!empty($brand['website'])): ?><div><?= h(slip_plain((string) $brand['website'])) ?></div><?php endif; ?>
        <?php if (!empty($brand['tin'])): ?><div>TIN <?= h($brand['tin']) ?></div><?php endif; ?>
      </div>
    </header>
    <div class="booklet-meta">
      <p class="slip-no"><span>No.</span> <b><?= h((string) $doc['number']) ?></b></p>
      <?php render_slip_dot('Date', format_date($doc['date'])); ?>
      <?php if (document_shows_due_date($doc)): ?>
        <?php render_slip_dot('Due', format_date($doc['due_date'])); ?>
      <?php endif; ?>
    </div>
    <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID</p><?php endif; ?>
    <?php render_slip_dot('RECEIVED with thanks from', (string) ($doc['party_name'] ?? ''), 'slip-lead'); ?>
    <?php render_slip_field_grid($rest); ?>
    <?php if ($kind === 'letter'): ?>
      <?php render_letter_subject($doc); ?>
      <?php render_letter_body($doc); ?>
    <?php else: ?>
      <?php if ($showMoney): ?>
        <?php render_slip_dot('The sum of', $words, 'slip-wide'); ?>
      <?php endif; ?>
      <?php render_slip_dot('Being payment of', slip_item_summary($doc), 'slip-wide'); ?>
      <div class="booklet-payrow">
        <?php render_slip_dot('Cash / Cheque', $how); ?>
        <?php if ($showMoney): ?>
          <?php render_slip_dot('Amount received', money($paid, $d['cur'])); ?>
        <?php endif; ?>
      </div>
      <?php if ($showMoney): ?>
        <?php render_slip_dot('Amount due', $due > 0.009 ? money($due, $d['cur']) : money(0, $d['cur'])); ?>
      <?php endif; ?>
      <?php if ($showMoney && !empty($d['show_vat'])): ?>
        <?php render_slip_dot((string) $d['tax_label'], money($d['vat'], $d['cur'])); ?>
      <?php endif; ?>
      <?php if ($showMoney): ?>
        <?php render_fx_equiv($d); ?>
      <?php endif; ?>
      <div class="booklet-footrow">
        <?php if ($showMoney): ?>
        <div class="slip-cash-stack">
        <div class="slip-cashbox">
          <span><?= h(slip_cash_label((string) $d['cur'])) ?></span>
          <b><?= h(money($paid, $d['cur'])) ?></b>
        </div>
        <?php if ($due > 0.009): ?>
          <p class="slip-due">Amount due <?= h(money($due, $d['cur'])) ?></p>
        <?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="slip-sign<?= document_has_e_signature($doc) ? ' has-stamp' : '' ?>">
          <span>Signature</span>
          <?php render_letter_signature($doc); ?>
          <p class="slip-for">For: <?= h((string) $brand['name']) ?></p>
        </div>
      </div>
    <?php endif; ?>
    <p class="slip-thanks">Thank You</p>
    <?php if ($note !== ''): ?>
      <p class="slip-foot-note"><?= h(slip_plain($note)) ?></p>
    <?php elseif ($pay !== ''): ?>
      <p class="slip-foot-note"><?= h(slip_plain($pay)) ?></p>
    <?php endif; ?>
  </div>
</article>
<?php
}

function render_sheet_chit(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    $kind = (string) ($doc['kind'] ?? '');
    $qtyOnly = in_array($kind, ['delivery', 'return_note'], true);
    $showMoney = sheet_shows_money($d) && !$qtyOnly;
    [$paid, $due, $how, $words] = slip_money_bits($d);
    $rest = [];
    foreach (slip_to_lines($doc) as $line) {
        if (mb_strtolower((string) ($line['label'] ?? '')) === 'name') {
            continue;
        }
        $rest[] = $line;
    }
    ?>
<article class="invoice-sheet sheet-chit" style="<?= h($d['vars']) ?>">
  <div class="chit-page">
    <header class="chit-head">
      <?php render_sheet_logo($d, 'd-logo sm'); ?>
      <h1 class="chit-name sheet-brand-strong"><?= h((string) $brand['name']) ?></h1>
      <?php render_sheet_tagline($brand, 'sheet-tagline chit-tag'); ?>
      <div class="chit-co">
        <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><div><?= sheet_brand_strong((string) $brand['address']) ?></div><?php endif; ?>
        <?php if (trim((string) ($brand['city'] ?? '')) !== ''): ?><div><?= sheet_brand_strong((string) $brand['city']) ?></div><?php endif; ?>
        <?php if (trim((string) ($brand['phone'] ?? '')) !== ''): ?><div><?= sheet_brand_phone($brand) ?></div><?php endif; ?>
        <?php if (trim((string) ($brand['email'] ?? '')) !== ''): ?><div><?= h((string) $brand['email']) ?></div><?php endif; ?>
        <?php if (!empty($brand['tin'])): ?><div>TIN <?= h($brand['tin']) ?></div><?php endif; ?>
      </div>
    </header>
    <div class="chit-meta">
      <p class="slip-no"><span>No.</span> <b><?= h((string) $doc['number']) ?></b></p>
      <p class="chit-kind"><?= h((string) $d['heading']) ?></p>
      <?php render_slip_dot('Date', format_date($doc['date'])); ?>
    </div>
    <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID</p><?php endif; ?>
    <?php render_slip_dot('RECEIVED with thanks from', (string) ($doc['party_name'] ?? ''), 'slip-lead'); ?>
    <?php render_slip_field_grid($rest); ?>
    <?php if ($kind === 'letter'): ?>
      <?php render_letter_subject($doc); ?>
      <?php render_letter_body($doc); ?>
    <?php else: ?>
      <?php if ($showMoney): ?>
        <?php render_slip_dot('The sum of', $words, 'slip-wide'); ?>
      <?php endif; ?>
      <?php render_slip_dot('Being payment of', slip_item_summary($doc), 'slip-wide'); ?>
      <div class="chit-payrow">
        <?php render_slip_dot('Cash / Cheque', $how); ?>
        <?php if ($showMoney): ?>
          <?php render_slip_dot('Amount received', money($paid, $d['cur'])); ?>
        <?php endif; ?>
      </div>
      <?php if ($showMoney): ?>
        <?php render_slip_dot('Amount due', $due > 0.009 ? money($due, $d['cur']) : money(0, $d['cur'])); ?>
      <?php endif; ?>
      <?php if ($showMoney && !empty($d['show_vat'])): ?>
        <?php render_slip_dot((string) $d['tax_label'], money($d['vat'], $d['cur'])); ?>
      <?php endif; ?>
      <?php if ($showMoney): ?>
        <?php render_fx_equiv($d); ?>
        <div class="chit-footrow">
          <div class="slip-cash-stack">
          <div class="slip-cashbox">
            <span><?= h(slip_cash_label((string) $d['cur'])) ?></span>
            <b><?= h(money($paid, $d['cur'])) ?></b>
          </div>
          <?php if ($due > 0.009): ?>
            <p class="slip-due">Amount due <?= h(money($due, $d['cur'])) ?></p>
          <?php endif; ?>
          </div>
          <div class="slip-sign<?= document_has_e_signature($doc) ? ' has-stamp' : '' ?>">
            <span>Signature</span>
            <?php render_letter_signature($doc); ?>
            <p class="slip-for">For: <?= h((string) $brand['name']) ?></p>
          </div>
        </div>
      <?php else: ?>
        <div class="slip-sign<?= document_has_e_signature($doc) ? ' has-stamp' : '' ?>">
          <span>Signature</span>
          <?php render_letter_signature($doc); ?>
          <p class="slip-for">For: <?= h((string) $brand['name']) ?></p>
        </div>
      <?php endif; ?>
    <?php endif; ?>
    <p class="slip-thanks">Thank You</p>
    <?php
    $note = trim((string) ($d['comments'] ?? ''));
    if ($note !== ''): ?>
      <p class="slip-foot-note"><?= h(slip_plain($note)) ?></p>
    <?php endif; ?>
  </div>
</article>
<?php
}

function render_sheet_thermal(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    $qtyOnly = in_array(($doc['kind'] ?? ''), ['delivery', 'return_note'], true);
    $kind = (string) ($doc['kind'] ?? '');
    $notes = trim((string) ($doc['notes'] ?? ''));
    $isTill = $kind === 'receipt' || str_starts_with($notes, 'Sale');
    $heading = $isTill ? 'Receipt' : (string) $d['heading'];
    $slip = $doc;
    if ($kind === 'receipt') {
        $src = function_exists('receipt_referred_source_document')
            ? receipt_referred_source_document($doc)
            : null;
        if ($src && !empty($src['items'])) {
            $slip = $src;
            $d['net'] = doc_subtotal($src['items']);
            $d['vat'] = doc_vat($src['items'], (float) ($src['vat_rate'] ?? 0));
            $d['total'] = $d['net'] + $d['vat'];
            $d['show_vat'] = doc_shows_vat($src);
            $d['cur'] = doc_currency($src);
        }
    }
    $paid = (float) ($doc['kind'] === 'receipt'
        ? (($doc['settlement']['received'] ?? $doc['allocated_amount'] ?? $d['total']))
        : ($doc['paid'] ?? 0));
    if ($kind === 'invoice' && $paid <= 0 && !empty($d['paid'])) {
        $paid = (float) $d['paid'];
    }
    $due = $kind === 'receipt'
        ? sheet_due_amount($d)
        : max(0, round((float) $d['total'] - $paid, 2));
    $comment = (string) ($d['comments'] ?? '');
    // Till status notes ("Sale. Paid in full.") already show via Received/Balance.
    if ($isTill && $notes !== '' && strncasecmp($notes, 'Sale', 4) === 0) {
        $comment = trim((string) ($brand['receipt_comments'] ?? ''));
    }
    ?>
<?php
  $thermalMmSheet = function_exists('brand_thermal_width_mm')
      ? brand_thermal_width_mm($brand)
      : 58;
?>
<article class="invoice-sheet sheet-thermal" data-thermal-mm="<?= (int) $thermalMmSheet ?>" style="<?= h($d['vars']) ?>">
  <header class="thermal-head">
    <?php render_sheet_logo($d, 'd-logo xs'); ?>
    <strong class="sheet-brand-strong"><?= h($brand['name']) ?></strong>
    <?php if (trim((string) ($brand['address'] ?? '')) !== ''): ?><p><?= sheet_brand_strong((string) $brand['address']) ?></p><?php endif; ?>
    <?php if (trim((string) ($brand['phone'] ?? '')) !== ''): ?><p><?= sheet_brand_phone($brand) ?></p><?php endif; ?>
    <?php if (!empty($brand['tin'])): ?><p>TIN <?= h($brand['tin']) ?></p><?php endif; ?>
  </header>
  <p class="thermal-kind"><?= h($heading) ?></p>
  <p class="thermal-meta"><?= h($doc['number']) ?><br><?= h(format_date($doc['date'])) ?></p>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID</p><?php endif; ?>
  <div class="thermal-to">
    <span>To</span>
    <?php render_party_contact($doc, false, true); ?>
  </div>
  <?php if ($kind === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php
    // Pure black header + white rows: gray fills dither and read faint on thermal printers.
    // Name only on the roll - long stock descriptions stretch sale slips.
    render_line_table($slip, '#000', '#fff', [
        'compact' => true,
        'min' => 1,
        'class' => 'thermal-lines',
        'name_only' => true,
    ]);
    ?>
    <?php if (kind_shows_money($slip['kind'] ?? $kind) && !$qtyOnly): ?>
    <div class="thermal-sums">
      <?php if (!empty($d['show_vat'])): ?>
        <div><span><?= h($d['tax_label']) ?></span><b><?= h(money($d['vat'], $d['cur'])) ?></b></div>
      <?php endif; ?>
      <?php if (!$isTill): ?>
        <div class="thermal-total"><span>Total</span><b><?= h(money($d['total'], $d['cur'])) ?></b></div>
      <?php else: ?>
        <div><span>Total</span><b><?= h(money($d['total'], $d['cur'])) ?></b></div>
        <div class="thermal-total"><span>Received</span><b><?= h(money($paid, $d['cur'])) ?></b></div>
        <div><span>Balance</span><b><?= h(money($due, $d['cur'])) ?></b></div>
        <?php
        $payHow = trim((string) (($d['methods'][$d['method']] ?? '') ?: $d['method']));
        if ($payHow !== ''):
        ?>
          <div><span>Payment method</span><b><?= h($payHow) ?></b></div>
        <?php endif; ?>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (trim($comment) !== ''): ?>
      <p class="thermal-note"><?= h($comment) ?></p>
    <?php endif; ?>
  <?php endif; ?>
  <?php render_authorized_signoff($doc); ?>
  <?php
  // Footer line above email + QR - company edits this in Settings → Document designs.
  $thanks = function_exists('brand_thanks_message')
      ? brand_thanks_message($brand)
      : trim((string) ($brand['thanks_message'] ?? ''));
  if ($thanks === '') {
      $thanks = 'Thank you';
  }
  $thermalEmail = trim((string) ($brand['email'] ?? ''));
  ?>
  <p class="thermal-thanks"><?= h($thanks) ?></p>
  <?php if ($thermalEmail !== ''): ?>
  <p class="thermal-foot"><?= h($thermalEmail) ?></p>
  <?php endif; ?>
</article>
<?php
}

/**
 * Plain market till slip: company / location / tels, receipt meta, M/S, items, totals.
 * No logo, no kind banner, no signature - matches handwritten counter pads.
 */
function render_sheet_thermal_minimal(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    $qtyOnly = in_array(($doc['kind'] ?? ''), ['delivery', 'return_note'], true);
    $kind = (string) ($doc['kind'] ?? '');
    $notes = trim((string) ($doc['notes'] ?? ''));
    $isTill = $kind === 'receipt' || str_starts_with($notes, 'Sale');
    $heading = $isTill ? 'Receipt' : (string) $d['heading'];
    $slip = $doc;
    if ($kind === 'receipt') {
        $src = function_exists('receipt_referred_source_document')
            ? receipt_referred_source_document($doc)
            : null;
        if ($src && !empty($src['items'])) {
            $slip = $src;
            $d['net'] = doc_subtotal($src['items']);
            $d['vat'] = doc_vat($src['items'], (float) ($src['vat_rate'] ?? 0));
            $d['total'] = $d['net'] + $d['vat'];
            $d['show_vat'] = doc_shows_vat($src);
            $d['cur'] = doc_currency($src);
        }
    }
    $paid = (float) ($doc['kind'] === 'receipt'
        ? (($doc['settlement']['received'] ?? $doc['allocated_amount'] ?? $d['total']))
        : ($doc['paid'] ?? 0));
    if ($kind === 'invoice' && $paid <= 0 && !empty($d['paid'])) {
        $paid = (float) $d['paid'];
    }
    $due = $kind === 'receipt'
        ? sheet_due_amount($d)
        : max(0, round((float) $d['total'] - $paid, 2));
    $comment = (string) ($d['comments'] ?? '');
    if ($isTill && $notes !== '' && strncasecmp($notes, 'Sale', 4) === 0) {
        $comment = trim((string) ($brand['receipt_comments'] ?? ''));
    }
    if (trim($comment) === '' && $isTill) {
        $comment = 'Goods once sold aren\'t returnable';
    }
    $location = trim((string) ($brand['city'] ?? ''));
    if ($location === '') {
        $location = trim((string) ($brand['address'] ?? ''));
    }
    $phone = trim((string) ($brand['phone'] ?? ''));
    $party = trim((string) ($doc['party_name'] ?? ''));
    $when = (string) ($doc['created_at'] ?? $doc['updated_at'] ?? $doc['date'] ?? '');
    $timeStr = function_exists('format_time') ? format_time($when) : '';
    $thermalMmSheet = function_exists('brand_thermal_width_mm')
        ? brand_thermal_width_mm($brand)
        : 58;
    $thanksRaw = trim((string) ($brand['thanks_message'] ?? ''));
    if ($thanksRaw !== '' && strcasecmp($thanksRaw, 'Thank you') !== 0) {
        $thanks = function_exists('brand_thanks_message')
            ? brand_thanks_message($brand)
            : $thanksRaw;
    } else {
        $thanks = 'Thank you for choosing Us';
    }
    $fmtBare = static function ($amount, string $cur): string {
        $n = (float) $amount;
        $dec = function_exists('money_display_decimals')
            ? money_display_decimals($n, $cur)
            : (abs($n - round($n)) < 0.0000001 ? 0 : 2);
        return number_format($n, $dec, '.', ',');
    };
    ?>
<article class="invoice-sheet sheet-thermal sheet-thermal-minimal" data-thermal-mm="<?= (int) $thermalMmSheet ?>" style="<?= h($d['vars']) ?>">
  <header class="thermal-head thermal-head-minimal">
    <strong class="sheet-brand-strong"><?= h($brand['name']) ?></strong>
    <?php if ($location !== ''): ?>
      <p>Location: <?= sheet_brand_strong($location) ?></p>
    <?php endif; ?>
    <?php if ($phone !== ''): ?>
      <p>Tel no. <?= sheet_brand_strong($phone) ?></p>
    <?php endif; ?>
  </header>
  <p class="thermal-kind"><?= h($heading) ?></p>
  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID</p><?php endif; ?>
  <div class="thermal-meta-block">
    <p>Receipt no: <?= h((string) ($doc['number'] ?? '')) ?></p>
    <p>Date: <?= h(format_date($doc['date'] ?? null)) ?></p>
    <?php if ($timeStr !== ''): ?>
      <p>Time: <?= h($timeStr) ?></p>
    <?php endif; ?>
    <p>M/S: <?= h($party !== '' ? $party : '………………') ?></p>
  </div>
  <?php if ($kind === 'letter'): ?>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <?php
    $items = $slip['items'] ?? [];
    $cur = (string) ($d['cur'] ?? doc_currency($slip));
    $showMoney = kind_shows_money($slip['kind'] ?? $kind) && !$qtyOnly;
    ?>
    <table class="d-lines thermal-lines thermal-lines-minimal">
      <thead>
        <tr>
          <th>Item</th>
          <th class="c">Qty</th>
          <?php if ($showMoney): ?>
            <th class="r">Unit price (<?= h($cur) ?>)</th>
            <th class="r">Total (<?= h($cur) ?>)</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if ($items === []): ?>
          <tr>
            <td>&nbsp;</td>
            <td class="c">&nbsp;</td>
            <?php if ($showMoney): ?>
              <td class="r">&nbsp;</td>
              <td class="r">&nbsp;</td>
            <?php endif; ?>
          </tr>
        <?php else: ?>
          <?php foreach ($items as $item): ?>
            <tr>
              <td class="desc"><span class="item"><?= h(line_item_name($item)) ?></span></td>
              <td class="c"><?= h(format_qty($item['qty'] ?? 0)) ?></td>
              <?php if ($showMoney): ?>
                <td class="r"><?= h($fmtBare($item['rate'] ?? 0, $cur)) ?></td>
                <td class="r"><?= h($fmtBare(line_amount($item), $cur)) ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
    <?php if ($showMoney): ?>
    <div class="thermal-sums">
      <?php if (!empty($d['show_vat'])): ?>
        <div><span><?= h($d['tax_label']) ?> (<?= h($cur) ?>)</span><b><?= h($fmtBare($d['vat'], $cur)) ?></b></div>
      <?php endif; ?>
      <div class="thermal-total"><span>Total (<?= h($cur) ?>)</span><b><?= h($fmtBare($d['total'], $cur)) ?></b></div>
      <?php if ($isTill || $kind === 'receipt' || $kind === 'invoice'): ?>
        <div><span>Amount received</span><b><?= h($fmtBare($paid, $cur)) ?></b></div>
        <div><span>Balance</span><b><?= h($fmtBare($due, $cur)) ?></b></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (trim($comment) !== ''): ?>
      <p class="thermal-note"><?= h($comment) ?></p>
    <?php endif; ?>
  <?php endif; ?>
  <p class="thermal-thanks"><?= h($thanks) ?></p>
</article>
<?php
}

/**
 * PARTICULARS cell for Trade Document: item name, description, and any custom line fields.
 * Companies that rename/replace the Item column with a custom field still print here.
 */
function sheet_trade_particulars(array $item): string
{
    $parts = [];
    $name = function_exists('line_item_name') ? trim((string) line_item_name($item)) : trim((string) ($item['item_name'] ?? ''));
    $desc = function_exists('line_item_description') ? trim((string) line_item_description($item)) : trim((string) ($item['description'] ?? ''));
    if ($name !== '') {
        $parts[] = $name;
    }
    if ($desc !== '' && strcasecmp($desc, $name) !== 0 && strcasecmp($desc, '-') !== 0) {
        $parts[] = $desc;
    }
    $extraMap = function_exists('line_item_extra_map') ? line_item_extra_map($item) : [];
    $customCols = function_exists('company_custom_line_columns') ? company_custom_line_columns() : [];
    $seen = [];
    foreach ($customCols as $col) {
        $key = (string) ($col['key'] ?? '');
        if ($key === '' || !array_key_exists($key, $extraMap)) {
            continue;
        }
        $val = trim((string) $extraMap[$key]);
        if ($val === '') {
            continue;
        }
        $seen[$key] = true;
        // Avoid repeating the same text already shown as item/description.
        foreach ($parts as $p) {
            if (strcasecmp($p, $val) === 0) {
                continue 2;
            }
        }
        $parts[] = $val;
    }
    // Any other saved extras (older docs / renamed keys).
    foreach ($extraMap as $key => $val) {
        if (isset($seen[$key])) {
            continue;
        }
        $val = trim((string) $val);
        if ($val === '') {
            continue;
        }
        foreach ($parts as $p) {
            if (strcasecmp($p, $val) === 0) {
                continue 2;
            }
        }
        $parts[] = $val;
    }
    return trim(implode(' - ', $parts));
}

/**
 * Trade Document sheet - logo + name, Deals in, contact details,
 * coloured title pill, QTY | PARTICULARS | UNIT COST | AMOUNT, Prepared by.
 */
function render_sheet_trade(array $d): void
{
    $brand = $d['brand'];
    $doc = $d['doc'];
    $kind = (string) ($doc['kind'] ?? '');
    $money = sheet_shows_money($d);
    $qtyOnly = in_array($kind, ['delivery', 'return_note'], true);
    $name = trim((string) ($brand['name'] ?? ''));
    $nameTop = $name;
    $nameSub = '';
    if (preg_match('/^(.+?)\s+by\s+(.+)$/iu', $name, $m)) {
        $nameTop = trim($m[1]);
        $nameSub = 'BY ' . trim($m[2]);
    }
    $phones = preg_split('/\s*[,;\/|]\s*/', trim((string) ($brand['phone'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $location = trim(implode(', ', array_filter([
        trim((string) ($brand['address'] ?? '')),
        trim((string) ($brand['city'] ?? '')),
    ])));
    $email = trim((string) ($brand['email'] ?? ''));
    $party = trim((string) ($doc['party_name'] ?? ''));
    $prepared = function_exists('document_prepared_by_name')
        ? document_prepared_by_name($doc)
        : trim((string) (current_user()['name'] ?? ''));
    $items = $doc['items'] ?? [];
    $minRows = max(in_array($kind, ['receipt', 'return_note'], true) ? 5 : 7, count($items));
    $rows = $items;
    while (count($rows) < $minRows) {
        $rows[] = null;
    }
    $cur = (string) ($d['cur'] ?? '');
    $unitHead = $cur !== '' ? 'UNIT COST (' . $cur . ')' : 'UNIT COST';
    $amtHead = $cur !== '' ? 'AMOUNT (' . $cur . ')' : 'AMOUNT';
    $words = $money && function_exists('amount_in_words')
        ? trim((string) amount_in_words(sheet_words_amount($d), $cur))
        : '';
    $heading = (string) ($d['heading'] ?? 'DOCUMENT');
    ?>
<article class="invoice-sheet sheet-trade" style="<?= h($d['vars']) ?>">
  <header class="trade-head">
    <div class="trade-brand">
      <div class="trade-logo"><?php render_sheet_logo($d); ?></div>
      <div class="trade-titles">
        <h1 class="sheet-brand-strong"><?= h($nameTop !== '' ? $nameTop : 'Company') ?></h1>
        <?php if ($nameSub !== ''): ?><h2 class="sheet-brand-strong"><?= h($nameSub) ?></h2><?php endif; ?>
      </div>
    </div>
    <?php render_sheet_tagline($brand, 'sheet-tagline trade-deals', true); ?>
    <div class="trade-contact">
      <div class="trade-contact-left">
        <?php if ($location !== ''): ?>
          <div><span>Location:</span> <?= sheet_brand_strong($location) ?></div>
        <?php endif; ?>
        <?php if ($email !== ''): ?>
          <div><span>Email:</span> <?= h($email) ?></div>
        <?php endif; ?>
      </div>
      <?php if ($phones): ?>
        <div class="trade-contact-right">
          <div><span>Tel:</span> <?= sheet_brand_strong(implode(' / ', $phones)) ?></div>
        </div>
      <?php endif; ?>
    </div>
  </header>

  <div class="trade-meta">
    <div class="trade-no">No. <?= h((string) ($doc['number'] ?? '')) ?></div>
    <div class="trade-pill"><?= h($heading) ?></div>
    <div class="trade-dates">
      <div class="trade-date">DATE: <?= h(format_date($doc['date'] ?? null)) ?></div>
      <?php if (function_exists('document_shows_due_date') && document_shows_due_date($doc)): ?>
        <div class="trade-due">DUE: <?= h(format_date($doc['due_date'] ?? null)) ?></div>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($doc['status'] === 'void'): ?><p class="d-void">VOID<?= !empty($doc['void_reason']) ? ' - ' . h((string) $doc['void_reason']) : '' ?></p><?php endif; ?>

  <?php if ($kind === 'letter'): ?>
    <div class="trade-ms"><span>M/S / MR.</span><b><?= h($party) ?></b></div>
    <?php render_letter_subject($doc); ?>
    <?php render_letter_body($doc); ?>
  <?php else: ?>
    <div class="trade-ms"><span>M/S / MR.</span><b class="trade-ms-line"><?= h($party) ?></b></div>

    <table class="trade-lines">
      <thead>
        <tr>
          <th class="c" style="width:40px">No.</th>
          <th class="c">QTY</th>
          <th>PARTICULARS</th>
          <?php if ($money && !$qtyOnly): ?>
            <th class="r"><?= h($unitHead) ?></th>
            <th class="r"><?= h($amtHead) ?></th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $i => $item):
            $qtyLabel = '';
            $particular = '';
            $rate = '';
            $lineAmt = '';
            if (is_array($item)) {
                // QTY shows "3 pcs" / "3 meters"; amount still uses numeric qty × rate.
                $qtyLabel = function_exists('format_qty_with_unit')
                    ? format_qty_with_unit($item['qty'] ?? 0, $item['unit'] ?? null)
                    : format_qty($item['qty'] ?? 0);
                $particular = sheet_trade_particulars($item);
                if ($money && !$qtyOnly) {
                    $decRate = function_exists('money_display_decimals')
                        ? money_display_decimals((float) ($item['rate'] ?? 0), $cur)
                        : 0;
                    $lineVal = round((float) ($item['qty'] ?? 0) * (float) ($item['rate'] ?? 0), 2);
                    $decAmt = function_exists('money_display_decimals')
                        ? money_display_decimals($lineVal, $cur)
                        : 0;
                    $rate = number_format((float) ($item['rate'] ?? 0), $decRate, '.', ',');
                    $lineAmt = number_format($lineVal, $decAmt, '.', ',');
                }
            }
            ?>
          <tr class="<?= $i % 2 ? 'is-alt' : '' ?>">
            <td class="c"><?= is_array($item) ? (string) ($i + 1) : '' ?></td>
            <td class="c"><?= $qtyLabel !== '' ? h($qtyLabel) : '&nbsp;' ?></td>
            <td><?= $particular !== '' ? h($particular) : '&nbsp;' ?></td>
            <?php if ($money && !$qtyOnly): ?>
              <td class="r mono"><?= $rate !== '' ? h($rate) : '' ?></td>
              <td class="r mono"><?= $lineAmt !== '' ? h($lineAmt) : '' ?></td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
      <?php if ($money && !$qtyOnly): ?>
      <tfoot>
        <tr>
          <td class="trade-eoe" colspan="3">E&amp;OE</td>
          <td class="r trade-total-lab">TOTAL</td>
          <td class="r mono trade-total-amt"><?php
            $tot = (float) ($d['total'] ?? 0);
            $decTot = function_exists('money_display_decimals') ? money_display_decimals($tot, $cur) : 0;
            echo h(number_format($tot, $decTot, '.', ','));
          ?></td>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>

    <?php if (!empty($d['show_vat'])): ?>
      <p class="trade-vat">The amounts are VAT inclusive</p>
    <?php endif; ?>

    <?php if ($money && sheet_is_receipt($d)):
        $receivedAmt = sheet_received_amount($d);
        $balanceAmt = sheet_due_amount($d);
    ?>
      <p class="trade-payrow">
        <span class="trade-pay"><span>Amount received</span><b class="mono"><?= h(money($receivedAmt, $cur)) ?></b></span>
        <span class="trade-pay"><span>Balance</span><b class="mono"><?= h(money($balanceAmt, $cur)) ?></b></span>
      </p>
    <?php endif; ?>

    <?php if ($words !== ''): ?>
      <p class="trade-words"><span>Amount in words</span><b><?= h($words) ?></b></p>
    <?php endif; ?>

    <?php
    $notes = trim((string) ($d['comments'] ?? ''));
    if ($notes !== ''):
    ?>
      <p class="trade-notes"><?= nl2br(h($notes), false) ?></p>
    <?php endif; ?>
  <?php endif; ?>

  <footer class="trade-sign">
    <div class="trade-prepared">
      <span>Prepared by</span>
      <b class="trade-dotline"><?= h($prepared) ?></b>
    </div>
  </footer>
</article>
<?php
}

function render_expense_card(array $brand, array $doc): void
{
    $d = sheet_data($brand, $doc);
    $cur = $d['cur'];
    $paid = (float) ($doc['paid'] ?? 0);
    $balance = (float) ($doc['balance'] ?? max(0, $d['total'] - $paid));
    $method = (string) ($doc['payment_method'] ?? '');
    $methods = payment_methods();
    ?>
<div class="expense-card">
  <div class="expense-card-top">
    <div>
      <?php render_sheet_logo($d, 'd-logo sm'); ?>
      <span>Expense</span>
      <strong><?= h((string) $doc['number']) ?></strong>
    </div>
    <div class="right">
      <span><?= h(format_date($doc['date'] ?? null)) ?></span>
      <strong><?= h(invoice_status_label($doc)) ?></strong>
    </div>
  </div>
  <div class="expense-card-body">
    <div class="expense-meta">
      <div><span>Payee</span><b><?= h((string) ($doc['party_name'] ?? '')) ?></b></div>
      <div><span>Category</span><b><?= h((string) ($doc['expense_category'] ?: 'Other')) ?></b></div>
      <?php if ($method !== ''): ?>
        <div><span>Payment method</span><b><?= h($methods[$method] ?? $method) ?></b></div>
      <?php endif; ?>
      <?php if (!empty($doc['payment_ref'])): ?>
        <div><span>Reference</span><b><?= h((string) $doc['payment_ref']) ?></b></div>
      <?php endif; ?>
      <div><span>Currency</span><b><?= h($cur) ?></b></div>
      <div><span>Paid</span><b><?= h(money($paid, $cur)) ?></b></div>
    </div>
    <?php if (!empty($doc['items'])): ?>
      <table class="grid">
        <thead>
          <tr>
            <th class="right" style="width:3rem">No.</th>
            <th>Item</th>
            <th>Description</th>
            <th class="right">Qty</th>
            <th class="right">Amount</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($doc['items'] as $i => $item): ?>
            <tr>
              <td class="right mono"><?= (int) $i + 1 ?></td>
              <td><?= h(line_item_name($item)) ?></td>
              <td><?= nl2br(h(line_item_description($item))) ?></td>
              <td class="right mono"><?= h(format_qty($item['qty'] ?? 0)) ?></td>
              <td class="right mono"><?= h(money(line_amount($item), $cur)) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
    <div class="expense-total">
      <span>Total<?= $balance > 0.009 ? ' · Balance ' . money($balance, $cur) : '' ?></span>
      <strong><?= h(money($d['total'], $cur)) ?></strong>
    </div>
    <?php if (!empty($doc['notes'])): ?>
      <p class="d-notes-body" style="margin:14px 0 0"><?= h((string) $doc['notes']) ?></p>
    <?php endif; ?>
  </div>
</div>
<?php
}

function render_sheet(array $brand, array $doc): void
{
    if (($doc['kind'] ?? '') === 'expense') {
        ob_start();
        render_expense_card($brand, $doc);
        $html = (string) ob_get_clean();
        echo function_exists('inject_document_authenticity')
            ? inject_document_authenticity($html, $brand, $doc)
            : $html;
        return;
    }
    $d = sheet_data($brand, $doc);
    ob_start();
    if (($doc['kind'] ?? '') === 'custom') {
        render_sheet_correspondence($d);
    } else {
        match (doc_template_key($doc)) {
            'ledger' => render_sheet_ledger($d),
            'crimson' => render_sheet_bill($d, 'crimson'),
            'amber' => render_sheet_bill($d, 'amber'),
            'twin' => render_sheet_twin($d),
            'stripe' => render_sheet_stripe($d),
            'estate' => render_sheet_estate($d),
            'night' => render_sheet_night($d),
            'atelier' => render_sheet_atelier($d),
            'seal' => render_sheet_seal($d),
            'mark' => render_sheet_mark($d),
            'bond' => render_sheet_bond($d),
            'frame' => render_sheet_frame($d),
            'inset' => render_sheet_inset($d),
            'thermal' => render_sheet_thermal($d),
            'thermal_minimal' => render_sheet_thermal_minimal($d),
            'booklet' => render_sheet_booklet($d),
            'chit' => render_sheet_chit($d),
            'trade' => render_sheet_trade($d),
            default => render_sheet_folio($d),
        };
    }
    $html = inject_sheet_watermark((string) ob_get_clean(), $d, $doc);
    echo function_exists('inject_document_authenticity')
        ? inject_document_authenticity($html, $brand, $doc)
        : $html;
}
