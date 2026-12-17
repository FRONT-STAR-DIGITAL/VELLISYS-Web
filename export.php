<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
$user = require_member();

$type = $_GET['type'] ?? 'documents';
$kind = $_GET['kind'] ?? 'invoice';

$exportPage = [
    'clients' => 'clients.php',
    'party' => 'clients.php',
    'debtors' => 'debtors.php',
    'creditors' => 'creditors.php',
    'reports' => 'reports.php',
];
if (isset($exportPage[$type])) {
    require_endpoint_access($exportPage[$type]);
} elseif (!in_array($type, ['document', 'savings', 'banking', 'bank_accounts', 'bank_report'], true)) {
    require_endpoint_access('export.php', (string) $kind);
}

if ($type === 'clients') {
    $cid = current_company_id();
    [$bSql, $bTypes, $bArgs] = function_exists('party_branch_where') ? party_branch_where('p') : ['', '', []];
    $parties = db_all(
        "SELECT p.*,
            COALESCE(c.invoices,0) AS invoices,
            COALESCE(c.quotes,0) AS quotes,
            COALESCE(c.receipts,0) AS receipts
         FROM parties p
         LEFT JOIN (
           SELECT party_id,
             SUM(kind='invoice' AND status='issued') AS invoices,
             SUM(kind='quotation' AND status='issued') AS quotes,
             SUM(kind='receipt' AND status='issued') AS receipts
           FROM documents WHERE company_id = ? GROUP BY party_id
         ) c ON c.party_id = p.id
         WHERE p.company_id = ?" . $bSql . ' ORDER BY p.name',
        'ii' . $bTypes,
        array_merge([$cid, $cid], $bArgs)
    );
    $rows = [];
    foreach ($parties as $p) {
        $rows[] = [$p['name'], $p['kind'], party_status_label($p), $p['contact_person'] ?? '', $p['tin'], $p['email'], $p['phone'], $p['phone2'] ?? '', $p['address'], $p['city'] ?? '', $p['country'] ?? '', $p['invoices'], $p['quotes'], $p['receipts']];
    }
    csv_download('clients.csv', ['Name', 'Kind', 'Status', 'Contact', 'TIN', 'Email', 'Phone', 'Phone 2', 'Address', 'City', 'Country', 'Invoices', 'Quotations', 'Receipts'], $rows);
}

if ($type === 'party') {
    $partyId = (int) ($_GET['id'] ?? 0);
    $party = function_exists('party_get')
        ? party_get($partyId)
        : db_one('SELECT * FROM parties WHERE id = ? AND company_id = ?', 'ii', [$partyId, current_company_id()]);
    if (!$party) {
        flash('Client not found on this location.', 'err');
        redirect('clients.php');
    }
    [$extra, $types, $params] = period_sql('d.date');
    $docs = attach_document_totals(db_all(
        'SELECT d.*, p.name AS party_name, p.email AS party_email, p.phone AS party_phone
         FROM documents d JOIN parties p ON p.id = d.party_id WHERE d.company_id = ? AND d.party_id = ?' . $extra . ' ORDER BY d.date DESC, d.id DESC',
        'ii' . $types,
        array_merge([current_company_id(), $partyId], $params)
    ));
    $rows = [];
    foreach ($docs as $d) {
        $rows[] = [
            $d['kind'],
            $d['number'],
            format_date($d['date']),
            format_date((function_exists('document_shows_due_date') && document_shows_due_date($d)) ? (string) ($d['due_date'] ?? '') : ''),
            $d['subject'] ?? '',
            $d['notes'] ?? '',
            $d['payment_method'] ?? '',
            $d['payment_ref'] ?? '',
            $d['totals']['net'],
            $d['totals']['vat'],
            $d['totals']['total'],
            $d['paid'] ?? 0,
            $d['balance'] ?? 0,
            invoice_status_label($d),
            doc_currency($d),
        ];
    }
    $safe = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $party['name']) ?: 'client';
    csv_download($safe . '.csv', ['Kind', 'Number', 'Date', 'Due', 'Subject', 'Comments', 'Payment method', 'Reference', 'Net', 'VAT', 'Total', 'Paid', 'Balance', 'Status', 'Currency'], $rows);
}

if ($type === 'document') {
    $doc = load_document((int) ($_GET['id'] ?? 0));
    if (!$doc) {
        flash('Document not found.', 'err');
        redirect('dashboard.php');
    }
    require_endpoint_access('export.php', (string) ($doc['kind'] ?? ''));
    $cur = doc_currency($doc);
    $rows = [
        ['Document', $doc['number']],
        ['Kind', kind_meta((string) ($doc['kind'] ?? ''))['singular'] ?? (string) ($doc['kind'] ?? '')],
        ['Date', format_date($doc['date'])],
        ...(function_exists('document_shows_due_date') && document_shows_due_date($doc)
            ? [['Due', format_date((string) ($doc['due_date'] ?? ''))]]
            : []),
        ['Status', invoice_status_label($doc)],
        ['Currency', $cur],
        ['From', (string) branding()['name']],
        ['To', (string) ($doc['party_name'] ?? '')],
        ['To email', (string) ($doc['party_email'] ?? '')],
        ['To phone', trim(implode(' / ', array_filter([(string) ($doc['party_phone'] ?? ''), (string) ($doc['party_phone2'] ?? '')])))],
        ['To address', trim((string) ($doc['party_address'] ?? '') . ' ' . party_place_line($doc))],
        ['To TIN', (string) ($doc['party_tin'] ?? '')],
        ['Subject', (string) ($doc['subject'] ?? '')],
        ['Body', (string) ($doc['body'] ?? '')],
        ['Comments', (string) ($doc['notes'] ?? '')],
        ['Payment method', (string) ($doc['payment_method'] ?? '')],
        ['Reference', (string) ($doc['payment_ref'] ?? '')],
        [''],
        ['Item', 'Description', 'Qty', 'Unit price', 'Total Amt', 'VAT', 'Currency'],
    ];
    foreach ($doc['items'] as $item) {
        $rows[] = [
            trim((string) ($item['item_name'] ?? '')),
            (string) ($item['description'] ?? ''),
            format_qty($item['qty']),
            $item['rate'],
            line_amount($item),
            !empty($item['taxed']) ? 'Y' : 'N',
            $cur,
        ];
    }
    $rows[] = [''];
    $rows[] = ['Net', $doc['totals']['net'], '', '', '', '', $cur];
    $rows[] = ['VAT', $doc['totals']['vat'], '', '', '', '', $cur];
    $rows[] = ['Total', $doc['totals']['total'], '', '', '', '', $cur];
    $rows[] = ['Paid', $doc['paid'] ?? 0, '', '', '', '', $cur];
    $rows[] = ['Balance', $doc['balance'] ?? 0, '', '', '', '', $cur];
    csv_download($doc['number'] . '.csv', [], $rows);
}

if ($type === 'debtors') {
    $docs = list_open_debtors();
    $rows = [];
    foreach ($docs as $d) {
        $rows[] = [$d['number'], $d['party_name'], format_date($d['date']), format_date($d['due_date'] ?? ''), $d['totals']['total'], $d['paid'] ?? 0, document_due_amount($d), invoice_status_label($d), doc_currency($d)];
    }
    csv_download('debtors.csv', ['Number', 'Client', 'Date', 'Due', 'Amount', 'Paid', 'Balance', 'Status', 'Currency'], $rows);
}

if ($type === 'creditors') {
    $docs = array_values(array_filter(
        list_documents('expense'),
        static fn ($d) => $d['status'] !== 'void' && ($d['balance'] ?? 0) > 0 && is_personal_creditor($d)
    ));
    $rows = [];
    foreach ($docs as $d) {
        $rows[] = [$d['number'], $d['party_name'], format_date($d['date']), trim((string) ($d['notes'] ?? '')), $d['totals']['total'], $d['paid'], $d['balance'], invoice_status_label($d), doc_currency($d)];
    }
    csv_download('creditors.csv', ['Bill', 'Name', 'Date', 'Reason', 'Amount', 'Paid', 'Balance', 'Status', 'Currency'], $rows);
}

if ($type === 'reports') {
    $invoices = list_documents('invoice');
    $rows = [];
    foreach ($invoices as $d) {
        $rows[] = ['Invoice', $d['number'], $d['party_name'], format_date($d['date']), $d['totals']['net'], $d['totals']['vat'], $d['totals']['total'], $d['balance'], invoice_status_label($d), doc_currency($d)];
    }
    foreach (list_documents('expense') as $d) {
        if (is_personal_creditor($d)) {
            continue;
        }
        $rows[] = ['Expense', $d['number'], $d['party_name'], format_date($d['date']), $d['totals']['net'], $d['totals']['vat'], $d['totals']['total'], $d['balance'], invoice_status_label($d), doc_currency($d)];
    }
    foreach (list_documents('receipt') as $d) {
        $totals = $d['totals'] ?? [];
        $rows[] = [
            'Receipt',
            $d['number'] ?? '',
            $d['party_name'] ?? '',
            format_date(isset($d['date']) ? (string) $d['date'] : null),
            $totals['net'] ?? 0,
            $totals['vat'] ?? 0,
            receipt_received_amount($d),
            receipt_list_due($d),
            invoice_status_label($d),
            doc_currency($d),
        ];
    }
    $tax = report_tax_payable();
    foreach ($tax['lines'] as $line) {
        $rcpt = [];
        foreach ($line['receipts'] as $r) {
            $rcpt[] = $r['number'];
        }
        $rows[] = [
            ($line['side'] === 'input' ? 'Tax input' : 'Tax output'),
            $line['number'],
            $line['party_name'],
            format_date($line['date']),
            $line['taxable'],
            $line['tax'],
            $line['item'],
            0,
            $rcpt ? implode(', ', $rcpt) : 'Not collected',
            default_currency(),
        ];
    }
    if ($tax['lines']) {
        $rows[] = ['Tax payable', '', '', '', '', $tax['payable'], '', 0, '', default_currency()];
    }
    csv_download('reports.csv', ['Kind', 'Number', 'Party', 'Date', 'Net', 'VAT', 'Total', 'Balance', 'Status', 'Currency'], $rows);
}

if ($type === 'savings' || $type === 'banking' || $type === 'bank_accounts' || $type === 'bank_report') {
    require_pnl();
    $ccy = default_currency();
    if ($type === 'savings') {
        $rows = [];
        foreach (pnl_savings_moves() as $m) {
            $rows[] = [
                format_date($m['move_date']),
                pnl_branch_name($m['branch_id'] ?? 0),
                ($m['kind'] ?? '') === 'withdraw' ? 'Withdrawal' : 'Deposit',
                $m['person_name'] ?? '',
                $m['purpose'] ?? '',
                $m['notes'] ?? '',
                (float) $m['amount'],
                $ccy,
            ];
        }
        csv_download('savings.csv', ['Date', 'Branch', 'Type', 'Person', 'Purpose', 'Note', 'Amount', 'Currency'], $rows);
    }
    if ($type === 'bank_accounts') {
        $rows = [];
        foreach (bank_accounts() as $a) {
            $rows[] = [
                $a['name'],
                pnl_branch_name($a['branch_id'] ?? 0),
                $a['bank_name'] ?? '',
                $a['account_number'] ?? '',
                (float) $a['opening_balance'],
                bank_account_balance((int) $a['id']),
                (int) ($a['is_active'] ?? 1) === 1 ? 'Active' : 'Archived',
                $a['notes'] ?? '',
                $ccy,
            ];
        }
        csv_download('bank-accounts.csv', ['Account', 'Branch', 'Bank', 'Number', 'Opening', 'Balance', 'Status', 'Note', 'Currency'], $rows);
    }
    if ($type === 'bank_report') {
        $txns = bank_transactions();
        $bucket = pnl_report_bucket();
        $report = bank_report_series($txns, $bucket);
        $totals = bank_period_totals($txns);
        $out = [];
        $out[] = ['Period', 'Deposits', 'Withdrawals', 'Net', 'Currency'];
        foreach ($report['series'] as $key => $vals) {
            $out[] = [
                pnl_bucket_label((string) $key, $bucket),
                $vals['deposits'],
                $vals['withdrawals'],
                $vals['deposits'] - $vals['withdrawals'],
                $ccy,
            ];
        }
        $out[] = ['Total', $totals['deposits'], $totals['withdrawals'], $totals['net'], $ccy];
        $out[] = [];
        $out[] = ['Account', 'Deposits', 'Withdrawals', 'Net', 'Balance now'];
        foreach (bank_accounts() as $a) {
            $name = (string) $a['name'];
            $row = $report['by_account'][$name] ?? ['deposits' => 0, 'withdrawals' => 0];
            $out[] = [$name, $row['deposits'], $row['withdrawals'], $row['deposits'] - $row['withdrawals'], bank_account_balance((int) $a['id'])];
        }
        $out[] = [];
        $out[] = ['Branch', 'Deposits', 'Withdrawals', 'Net'];
        foreach ($report['by_branch'] ?? [] as $name => $row) {
            $out[] = [$name, $row['deposits'], $row['withdrawals'], $row['deposits'] - $row['withdrawals']];
        }
        $out[] = [];
        $out[] = ['Depositor', 'Amount'];
        foreach ($totals['depositors'] as $name => $amt) {
            $out[] = [$name, $amt];
        }
        $out[] = [];
        $out[] = ['Withdrawer', 'Amount'];
        foreach ($totals['withdrawers'] as $name => $amt) {
            $out[] = [$name, $amt];
        }
        $out[] = [];
        $out[] = ['Purpose', 'Amount'];
        foreach ($report['by_purpose'] as $purpose => $amt) {
            $out[] = [$purpose, $amt];
        }
        csv_download('banking-report.csv', [], $out);
    }
    $rows = [];
    foreach (bank_transactions() as $t) {
        $rows[] = [
            format_date($t['txn_date']),
            pnl_branch_name($t['branch_id'] ?? $t['account_branch_id'] ?? 0),
            ($t['kind'] ?? '') === 'withdraw' ? 'Withdrawal' : 'Deposit',
            $t['account_name'] ?? '',
            $t['person_name'] ?? '',
            $t['purpose'] ?? '',
            $t['notes'] ?? '',
            (float) $t['amount'],
            $ccy,
        ];
    }
    csv_download('banking.csv', ['Date', 'Branch', 'Type', 'Account', 'Person', 'Purpose', 'Note', 'Amount', 'Currency'], $rows);
}

if (!in_array($kind, desk_kind_list(), true)) {
    $kind = 'invoice';
}
$docs = list_documents($kind);
$exportView = strtolower((string) ($_GET['view'] ?? 'active'));
if (in_array($kind, ['quotation', 'invoice', 'receipt'], true)) {
    $docs = array_values(array_filter(
        $docs,
        static fn ($d) => $exportView === 'void'
            ? ($d['status'] ?? '') === 'void'
            : ($d['status'] ?? '') !== 'void'
    ));
}
$rows = [];
foreach ($docs as $d) {
    $rows[] = [
        $d['number'],
        $d['party_name'],
        (string) ($d['party_email'] ?? ''),
        (string) ($d['party_phone'] ?? ''),
        (string) ($d['party_tin'] ?? ''),
        format_date($d['date']),
        format_date((function_exists('document_shows_due_date') && document_shows_due_date($d)) ? (string) ($d['due_date'] ?? '') : ''),
        $d['expense_category'] ?? '',
        $d['subject'] ?? '',
        $d['notes'] ?? '',
        $d['payment_method'] ?? '',
        $d['payment_ref'] ?? '',
        $d['totals']['net'],
        $d['totals']['vat'],
        $d['totals']['total'],
        $d['paid'] ?? 0,
        $d['balance'] ?? 0,
        invoice_status_label($d),
        doc_currency($d),
    ];
}
csv_download(
    $kind . 's.csv',
    ['Number', 'Party', 'Email', 'Phone', 'TIN', 'Date', 'Due', 'Category', 'Subject', 'Comments', 'Payment method', 'Reference', 'Net', 'VAT', 'Total', 'Paid', 'Balance', 'Status', 'Currency'],
    $rows
);
