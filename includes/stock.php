<?php
declare(strict_types=1);

function company_stock_enabled(?array $company = null): bool
{
    $company = $company ?? current_company();
    if (!$company) {
        return false;
    }
    if (function_exists('company_has_module')) {
        return company_has_module('stock', $company);
    }
    return (int) ($company['stock_enabled'] ?? 0) === 1;
}

function company_till_day_enabled(?array $company = null): bool
{
    $company = $company ?? current_company();
    if (!$company) {
        return false;
    }
    if (function_exists('company_has_module')) {
        return company_has_module('till_day', $company);
    }
    return (int) ($company['till_day_enabled'] ?? 0) === 1;
}

/** Unit sell price for a stock row given a party (wholesale when module + party list say so). */
function stock_item_sell_unit(array $item, ?array $party = null): float
{
    $retail = round((float) ($item['sell_price'] ?? 0), 2);
    if (!function_exists('company_wholesale_enabled') || !company_wholesale_enabled()) {
        return $retail;
    }
    $list = function_exists('party_price_list') ? party_price_list($party) : 'retail';
    if ($list !== 'wholesale') {
        return $retail;
    }
    if (!array_key_exists('wholesale_price', $item) || $item['wholesale_price'] === null || $item['wholesale_price'] === '') {
        return $retail;
    }
    $wholesale = round((float) $item['wholesale_price'], 2);
    // 0 / empty wholesale means "use retail for this item".
    return $wholesale > 0.0001 ? $wholesale : $retail;
}

function require_stock(): array
{
    $user = require_member();
    $home = function_exists('desk_home') ? desk_home() : 'dashboard.php';
    if (!company_stock_enabled()) {
        flash('Stock is not on for this desk. Ask Vellisys to switch it on.', 'err');
        redirect($home);
    }
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === 'sale.php') {
        if (function_exists('user_can_feature') && !user_can_feature('sale')) {
            flash('Your login cannot open sales.', 'err');
            redirect($home);
        }
    } elseif ($script === 'stock_search.php') {
        $canFind = (function_exists('user_can_feature') && (user_can_feature('stock') || user_can_feature('sale')));
        if (!$canFind) {
            flash('Your login cannot open stock.', 'err');
            redirect($home);
        }
    } elseif ($script === 'purchases.php') {
        if (!stock_can_buy()) {
            flash('Your login cannot open purchases.', 'err');
            redirect(function_exists('user_can_open') && user_can_open('stock.php') ? 'stock.php' : $home);
        }
    } elseif (function_exists('user_can_feature') && !user_can_feature('stock')) {
        flash('Your login cannot open stock.', 'err');
        redirect($home);
    }
    return $user;
}

function desk_uses_till_day(): bool
{
    return company_stock_enabled() && company_till_day_enabled();
}

function desk_day_is_open(): bool
{
    if (!desk_uses_till_day()) {
        return true;
    }
    return function_exists('stock_day_is_open') && stock_day_is_open();
}

function desk_kind_needs_open_day(string $kind): bool
{
    // Open/close day gates the Sale till only - not invoices, receipts, expenses or other documents.
    return false;
}

function desk_day_url(array $query = []): string
{
    $qs = [];
    foreach ($query as $k => $v) {
        if ($v === null || $v === '') {
            continue;
        }
        $qs[$k] = $v;
    }
    return $qs ? ('sale.php?' . http_build_query($qs)) : 'sale.php';
}

function desk_require_open_day(): void
{
    if (desk_day_is_open()) {
        return;
    }
    flash('Open the day on Sale first. Enter the cash you started with.', 'err');
    redirect(desk_day_url());
}

function stock_require_open_day(): void
{
    desk_require_open_day();
}

function stock_can_buy(): bool
{
    return !function_exists('user_can_feature') || user_can_feature('purchases');
}

function stock_tabs(): array
{
    return [
        'items' => ['Items', 'package', 'stock.php?tab=items'],
        'counts' => ['Counts', 'hash', 'stock.php?tab=counts'],
        'movements' => ['Movement', 'truck', 'stock.php?tab=movements'],
        'purchases' => ['Purchases', 'expense', 'purchases.php'],
        'reports' => ['Reports', 'reports', 'stock.php?tab=reports'],
    ];
}

function render_stock_subnav(string $active): void
{
    ?>
  <nav class="planner-tabs" aria-label="Stock sections">
    <?php foreach (stock_tabs() as $key => [$label, $iconName, $href]): ?>
      <?php if ($key === 'purchases' && !stock_can_buy()) { continue; } ?>
      <?php
        $tabFile = (string) strtok($href, '?');
        if (function_exists('user_can_open') && !user_can_open($tabFile)) {
            continue;
        }
      ?>
      <a class="planner-tab<?= $active === $key ? ' is-on' : '' ?>" href="<?= h(url($href)) ?>"><?= icon($iconName, 16) ?><span><?= h($label) ?></span></a>
    <?php endforeach; ?>
    <?php if (!function_exists('user_can_open') || user_can_open('sale.php')): ?>
    <a class="planner-tab<?= $active === 'sale' ? ' is-on' : '' ?>" href="<?= h(url('sale.php')) ?>"><?= icon('cart', 16) ?><span>Sale till</span></a>
    <?php endif; ?>
  </nav>
    <?php
}

function stock_item_is_service(array $row): bool
{
    return (int) ($row['is_service'] ?? 0) === 1;
}

function stock_branch_qty_ready(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = function_exists('db_has_column') && db_has_column(db(), 'stock_branch_qty', 'qty_on_hand');
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

function stock_view_branch_id(): ?int
{
    if (!function_exists('desk_view_branch')) {
        return null;
    }
    $scope = desk_view_branch();
    if (empty($scope['enabled']) || !empty($scope['all'])) {
        return null;
    }
    return (int) $scope['id'];
}

function stock_write_branch_id(): int
{
    return function_exists('desk_write_branch_id') ? desk_write_branch_id() : 0;
}

function stock_items_branch_ready(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        $ok = function_exists('db_has_column') && db_has_column(db(), 'stock_items', 'branch_id');
    } catch (Throwable $e) {
        $ok = false;
    }
    return $ok;
}

/** Extra WHERE so a location only sees its own product rows. */
function stock_item_branch_where(string $alias = '', ?int $forcedBranch = null, bool $forceBranch = false): array
{
    if (!stock_items_branch_ready()) {
        return ['', '', []];
    }
    if (!function_exists('company_branches_enabled') || !company_branches_enabled()) {
        return ['', '', []];
    }
    $col = ($alias !== '' ? $alias . '.' : '') . 'branch_id';
    if ($forceBranch) {
        return [" AND {$col} = ?", 'i', [max(0, (int) $forcedBranch)]];
    }
    $scopeId = stock_view_branch_id();
    if ($scopeId === null) {
        return ['', '', []];
    }
    return [" AND {$col} = ?", 'i', [(int) $scopeId]];
}

function stock_item_location_label(array $row): string
{
    if (!function_exists('company_branch_label')) {
        return 'Head office';
    }
    return company_branch_label((int) ($row['branch_id'] ?? 0));
}

function stock_overlay_qty(array $rows, ?int $forcedBranch = null, bool $forceBranch = false): array
{
    if (!$rows || !stock_branch_qty_ready()) {
        return $rows;
    }
    if (!function_exists('company_branches_enabled') || !company_branches_enabled()) {
        return $rows;
    }
    $cid = current_company_id();
    $ids = [];
    foreach ($rows as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    $ids = array_values(array_unique($ids));
    if (!$ids) {
        return $rows;
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $scopeId = $forceBranch ? $forcedBranch : stock_view_branch_id();
    $map = [];
    if ($scopeId === null) {
        $got = db_all(
            'SELECT item_id, SUM(qty_on_hand) AS q FROM stock_branch_qty WHERE company_id = ? AND item_id IN (' . $in . ') GROUP BY item_id',
            'i' . str_repeat('i', count($ids)),
            array_merge([$cid], $ids)
        );
        foreach ($got as $g) {
            $map[(int) $g['item_id']] = (float) $g['q'];
        }
        foreach ($rows as &$row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && isset($map[$id]) && !stock_item_is_service($row)) {
                $row['qty_on_hand'] = $map[$id];
            }
        }
        unset($row);
        return $rows;
    }
    $got = db_all(
        'SELECT item_id, qty_on_hand FROM stock_branch_qty WHERE company_id = ? AND branch_id = ? AND item_id IN (' . $in . ')',
        'ii' . str_repeat('i', count($ids)),
        array_merge([$cid, (int) $scopeId], $ids)
    );
    foreach ($got as $g) {
        $map[(int) $g['item_id']] = (float) $g['qty_on_hand'];
    }
    foreach ($rows as &$row) {
        if (!stock_item_is_service($row)) {
            $id = (int) ($row['id'] ?? 0);
            // Prefer branch qty when tracked; otherwise keep stock_items.qty_on_hand.
            if ($id > 0 && array_key_exists($id, $map)) {
                $row['qty_on_hand'] = $map[$id];
            }
        }
    }
    unset($row);
    return $rows;
}

function stock_set_branch_qty(int $itemId, int $branchId, float $delta): void
{
    if ($itemId < 1 || abs($delta) < 0.0001 || !stock_branch_qty_ready()) {
        return;
    }
    $cid = current_company_id();
    $branchId = max(0, $branchId);
    // Table PK is (item_id, branch_id) - there is no id column.
    $exists = db_one(
        'SELECT item_id, qty_on_hand FROM stock_branch_qty WHERE company_id = ? AND item_id = ? AND branch_id = ?',
        'iii',
        [$cid, $itemId, $branchId]
    );
    if ($exists) {
        db_exec(
            'UPDATE stock_branch_qty SET qty_on_hand = qty_on_hand + ? WHERE company_id = ? AND item_id = ? AND branch_id = ?',
            'diii',
            [$delta, $cid, $itemId, $branchId]
        );
        return;
    }
    // First branch row: seed from stock_items (pre-move qty), then apply delta.
    $base = 0.0;
    $item = db_one('SELECT qty_on_hand FROM stock_items WHERE id = ? AND company_id = ?', 'ii', [$itemId, $cid]);
    if ($item) {
        $base = (float) ($item['qty_on_hand'] ?? 0);
    }
    db_exec(
        'INSERT INTO stock_branch_qty (company_id, item_id, branch_id, qty_on_hand) VALUES (?,?,?,?)',
        'iiid',
        [$cid, $itemId, $branchId, $base + $delta]
    );
}

/** Raw on-hand from stock_items (no branch overlay). */
function stock_raw_on_hand(int $itemId): float
{
    $cid = current_company_id();
    $row = db_one('SELECT qty_on_hand FROM stock_items WHERE id = ? AND company_id = ?', 'ii', [$itemId, $cid]);
    return $row ? (float) ($row['qty_on_hand'] ?? 0) : 0.0;
}

/** Write the same on-hand to stock_items and the item's branch qty row. */
function stock_write_on_hand(int $itemId, int $branchId, float $qty): void
{
    $cid = current_company_id();
    $qty = round($qty, 2);
    db_exec(
        'UPDATE stock_items SET qty_on_hand = ? WHERE id = ? AND company_id = ?',
        'dii',
        [$qty, $itemId, $cid]
    );
    if (!stock_branch_qty_ready()) {
        return;
    }
    $branchId = max(0, $branchId);
    $exists = db_one(
        'SELECT item_id FROM stock_branch_qty WHERE company_id = ? AND item_id = ? AND branch_id = ?',
        'iii',
        [$cid, $itemId, $branchId]
    );
    if ($exists) {
        db_exec(
            'UPDATE stock_branch_qty SET qty_on_hand = ? WHERE company_id = ? AND item_id = ? AND branch_id = ?',
            'diii',
            [$qty, $cid, $itemId, $branchId]
        );
        return;
    }
    db_exec(
        'INSERT INTO stock_branch_qty (company_id, item_id, branch_id, qty_on_hand) VALUES (?,?,?,?)',
        'iiid',
        [$cid, $itemId, $branchId, $qty]
    );
}

/** True when on-hand is at/below reorder, or at/below zero when no reorder is set. */
function stock_qty_is_low(float $qty, float $reorder): bool
{
    return $qty <= max(0.0, $reorder);
}

function stock_goods_only(array $items): array
{
    return array_values(array_filter($items, static fn ($row) => !stock_item_is_service($row)));
}

function stock_items(bool $activeOnly = false, ?int $forcedBranch = null, bool $forceBranch = false): array
{
    $sql = 'SELECT * FROM stock_items WHERE company_id = ?';
    $types = 'i';
    $args = [current_company_id()];
    if ($activeOnly) {
        $sql .= ' AND active = 1';
    }
    [$extra, $bTypes, $bArgs] = stock_item_branch_where('', $forcedBranch, $forceBranch);
    $sql .= $extra . ' ORDER BY name';
    return stock_overlay_qty(db_all($sql, $types . $bTypes, array_merge($args, $bArgs)), $forceBranch ? $forcedBranch : null, $forceBranch);
}

function stock_item(int $id, bool $anyLocation = false): ?array
{
    $row = db_one('SELECT * FROM stock_items WHERE id = ? AND company_id = ?', 'ii', [$id, current_company_id()]);
    if (!$row) {
        return null;
    }
    if (
        !$anyLocation
        && stock_items_branch_ready()
        && function_exists('company_branches_enabled')
        && company_branches_enabled()
    ) {
        $scopeId = stock_view_branch_id();
        if ($scopeId !== null && (int) ($row['branch_id'] ?? 0) !== (int) $scopeId) {
            return null;
        }
    }
    $out = stock_overlay_qty([$row]);
    return $out[0] ?? $row;
}

function stock_items_by_ids(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
    if (!$ids) {
        return [];
    }
    $cid = current_company_id();
    $in = implode(',', array_fill(0, count($ids), '?'));
    $types = 'i' . str_repeat('i', count($ids));
    $write = stock_write_branch_id();
    $rows = db_all('SELECT * FROM stock_items WHERE company_id = ? AND id IN (' . $in . ')', $types, array_merge([$cid], $ids));
    if (stock_items_branch_ready() && function_exists('company_branches_enabled') && company_branches_enabled()) {
        $resolved = [];
        foreach ($rows as $row) {
            if ((int) ($row['branch_id'] ?? 0) === $write) {
                $resolved[] = $row;
                continue;
            }
            // Foreign-branch id → local twin by SKU/name so till lines still resolve.
            $twin = stock_find_at_write_branch((string) ($row['sku'] ?? ''), (string) ($row['name'] ?? ''));
            if ($twin) {
                $resolved[] = $twin;
            }
        }
        $rows = $resolved;
    }
    $rows = stock_overlay_qty($rows, $write, true);
    $map = [];
    foreach ($rows as $row) {
        $map[(int) $row['id']] = $row;
    }
    return $map;
}

function stock_search(string $q, int $limit = 12): array
{
    $q = trim($q);
    $cid = current_company_id();
    $sql = 'SELECT * FROM stock_items WHERE company_id = ? AND active = 1';
    $types = 'i';
    $args = [$cid];
    [$extra, $bTypes, $bArgs] = stock_item_branch_where('', stock_write_branch_id(), true);
    $sql .= $extra;
    $args = array_merge($args, $bArgs);
    $types .= $bTypes;
    if ($q === '') {
        $sql .= ' ORDER BY name LIMIT ?';
        $types .= 'i';
        $args[] = $limit;
    } else {
        $sql .= ' AND (name LIKE ? OR sku LIKE ? OR description LIKE ?) ORDER BY name LIMIT ?';
        $like = '%' . $q . '%';
        $types .= 'sssi';
        $args = array_merge($args, [$like, $like, $like, $limit]);
    }
    return stock_overlay_qty(db_all($sql, $types, $args), stock_write_branch_id(), true);
}

function stock_stats(): array
{
    $n = 0;
    $cost = 0.0;
    $sell = 0.0;
    $low = 0;
    foreach (stock_items(true) as $row) {
        if (stock_item_is_service($row)) {
            continue;
        }
        $n++;
        $qty = (float) ($row['qty_on_hand'] ?? 0);
        $cost += $qty * (float) ($row['buy_price'] ?? 0);
        $sell += $qty * (float) ($row['sell_price'] ?? 0);
        $reorder = (float) ($row['reorder_level'] ?? 0);
        if (stock_qty_is_low($qty, $reorder)) {
            $low++;
        }
    }
    return [
        'items' => $n,
        'cost' => $cost,
        'sell' => $sell,
        'low' => $low,
    ];
}

function stock_low_items(): array
{
    $cid = current_company_id();
    [$extra, $bTypes, $bArgs] = stock_item_branch_where();
    try {
        // Include zero/negative on-hand by default (reorder 0 ⇒ alert at 0).
        $rows = db_all(
            "SELECT * FROM stock_items
             WHERE company_id = ? AND COALESCE(active, 1) = 1 AND COALESCE(is_service, 0) = 0
               AND qty_on_hand <= GREATEST(COALESCE(reorder_level, 0), 0)" . $extra . '
             ORDER BY qty_on_hand ASC, name ASC
             LIMIT 100',
            'i' . $bTypes,
            array_merge([$cid], $bArgs)
        );
        $rows = stock_overlay_qty($rows ?: []);
    } catch (Throwable $e) {
        $rows = [];
        foreach (stock_items(true) as $row) {
            if (stock_item_is_service($row)) {
                continue;
            }
            $rows[] = $row;
        }
    }
    $out = [];
    foreach ($rows as $row) {
        if (stock_item_is_service($row)) {
            continue;
        }
        $reorder = (float) ($row['reorder_level'] ?? 0);
        $qty = (float) ($row['qty_on_hand'] ?? 0);
        if (stock_qty_is_low($qty, $reorder)) {
            $out[] = $row;
        }
    }
    usort($out, static function (array $a, array $b): int {
        $qa = (float) ($a['qty_on_hand'] ?? 0);
        $qb = (float) ($b['qty_on_hand'] ?? 0);
        if ($qa === $qb) {
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        }
        return $qa <=> $qb;
    });
    return array_slice($out, 0, 100);
}

/** Bell / push items for products at or below reorder level (and at zero by default). */
function stock_low_notifications(int $limit = 20): array
{
    if (!function_exists('company_stock_enabled') || !company_stock_enabled()) {
        return [];
    }
    $items = [];
    foreach (array_slice(stock_low_items(), 0, max(1, $limit)) as $row) {
        $id = (int) ($row['id'] ?? 0);
        if ($id < 1) {
            continue;
        }
        $qty = (float) ($row['qty_on_hand'] ?? 0);
        $reorder = (float) ($row['reorder_level'] ?? 0);
        $name = trim((string) ($row['name'] ?? 'Product')) ?: 'Product';
        $qtyLabel = function_exists('stock_qty_label') ? stock_qty_label($qty) : (string) $qty;
        $reorderLabel = function_exists('stock_qty_label') ? stock_qty_label($reorder) : (string) $reorder;
        if ($qty <= 0.0001) {
            $meta = 'Out of stock · ' . $qtyLabel . ' on hand';
        } elseif ($reorder > 0.0001) {
            $meta = 'Low stock · ' . $qtyLabel . ' on hand (reorder at ' . $reorderLabel . ')';
        } else {
            $meta = 'Low stock · ' . $qtyLabel . ' on hand';
        }
        $items[] = [
            'type' => 'stock_low',
            'tone' => 'warn',
            'title' => $name,
            'meta' => $meta,
            'href' => url('purchases.php'),
            'key' => 'stock-low:' . $id . ':' . $qtyLabel,
            'sort' => '0-stock-' . sprintf('%010.3f', $qty) . '-' . $name,
            'item_id' => $id,
        ];
    }
    return $items;
}

/** Drop cached admin bells so a fresh staff sale shows up quickly. */
function desk_notifications_cache_bust_company(?int $companyId = null): void
{
    $cid = $companyId !== null ? (int) $companyId : (function_exists('current_company_id') ? (int) current_company_id() : 0);
    if ($cid < 1) {
        return;
    }
    try {
        $admins = db_all(
            "SELECT id FROM users WHERE company_id = ? AND (role = 'admin' OR access = 'admin')",
            'i',
            [$cid]
        );
    } catch (Throwable $e) {
        return;
    }
    foreach ($admins as $admin) {
        $uid = (int) ($admin['id'] ?? 0);
        if ($uid < 1) {
            continue;
        }
        foreach ([40, 20, 12] as $limit) {
            $key = 'desk_notifications:' . $cid . ':' . $uid . ':' . $limit;
            if (function_exists('folio_remember_bag')) {
                $mem = &folio_remember_bag();
                unset($mem[$key]);
            }
            if (function_exists('folio_cache_dir')) {
                @unlink(folio_cache_dir() . '/' . hash('sha256', $key) . '.ser');
            }
            if (function_exists('folio_redis_del')) {
                folio_redis_del('cache:' . hash('sha256', $key));
            }
        }
    }
}

/**
 * Bell items for desk admins: recent till sales made by staff (not the admin).
 * Prefer desk_staff_document_notifications for the full activity set.
 *
 * @return list<array<string,mixed>>
 */
function stock_staff_sale_notifications(int $limit = 20): array
{
    if (function_exists('desk_staff_document_notifications')) {
        return array_values(array_filter(
            desk_staff_document_notifications($limit),
            static fn (array $n): bool => ($n['type'] ?? '') === 'staff_sale'
        ));
    }
    return [];
}

/**
 * Push + bell: tell company admins when staff completes a till sale.
 * create_document already notifies via desk_notify_admin_staff_document.
 */
function stock_notify_admin_staff_sale(int $receiptId, float $total, float $paid, float $balance, int $partyId = 0): void
{
    // Kept for call-site compatibility; till sales are notified in create_document.
}

/**
 * Merge remaining same-location duplicates for this desk (qty summed, older rows deleted).
 * Runs on Stock → Items so desks that missed the migrate pass still clean up.
 */
function stock_dedupe_current_company(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $cid = current_company_id();
    if ($cid < 1 || !function_exists('folio_merge_stock_duplicate_groups')) {
        return;
    }
    try {
        $db = db();
        if (function_exists('folio_stock_company_has_duplicates') && folio_stock_company_has_duplicates($db, $cid)) {
            for ($pass = 0; $pass < 4; $pass++) {
                folio_merge_stock_duplicate_groups($db, 'sku', $cid);
                folio_merge_stock_duplicate_groups($db, 'name', $cid);
                if (!folio_stock_company_has_duplicates($db, $cid)) {
                    break;
                }
            }
            if (function_exists('folio_ensure_stock_name_unique')) {
                folio_ensure_stock_name_unique($db);
            }
        }
        try {
            stock_catalog_cache_bust();
        } catch (Throwable $e) {
            // List already cleaned; till cache refreshes on TTL.
        }
    } catch (Throwable $e) {
        // Never block the stock page if cleanup fails.
    }
}

/**
 * SKU uniqueness is always per location when branch_id exists.
 * Branch catalog clones reuse the same code across shops - a company-wide
 * unique check wrongly blocked Add/Edit whenever Branches was off.
 */
function stock_sku_branch_scope(?array $row = null): array
{
    $home = stock_write_branch_id();
    if ($row !== null && stock_items_branch_ready()) {
        $home = (int) ($row['branch_id'] ?? $home);
    }
    return [
        'branch_col' => stock_items_branch_ready(),
        'home' => max(0, (int) $home),
    ];
}

function stock_save_item(array $fields, ?int $id = null): array
{
    $cid = current_company_id();
    $name = mb_substr(trim((string) ($fields['name'] ?? '')), 0, 190);
    if ($name === '') {
        return ['ok' => false, 'error' => 'Name the product.'];
    }
    $sku = mb_substr(trim((string) ($fields['sku'] ?? '')), 0, 80);
    $desc = mb_substr(trim((string) ($fields['description'] ?? '')), 0, 500);
    $unit = mb_substr(trim((string) ($fields['unit'] ?? 'pc')), 0, 40) ?: 'pc';
    $isService = !empty($fields['is_service']);
    $buy = $isService ? 0.0 : round((float) ($fields['buy_price'] ?? 0), 2);
    $sell = round((float) ($fields['sell_price'] ?? 0), 2);
    $wholesaleOn = function_exists('company_wholesale_enabled') && company_wholesale_enabled()
        && function_exists('db_has_column') && db_has_column(db(), 'stock_items', 'wholesale_price');
    $wholesale = 0.0;
    if ($wholesaleOn) {
        $wholesaleRaw = trim((string) ($fields['wholesale_price'] ?? ''));
        $wholesale = $wholesaleRaw === '' ? 0.0 : max(0.0, round((float) $wholesaleRaw, 2));
    }
    $reorder = $isService ? 0.0 : round((float) ($fields['reorder_level'] ?? 0), 2);
    $taxed = empty($fields['taxed']) ? 0 : 1;
    $active = isset($fields['active']) && (int) $fields['active'] === 0 ? 0 : 1;
    $svc = $isService ? 1 : 0;
    $row = null;
    if ($id) {
        // Allow edit even when the chip filter would hide another location's row.
        $row = stock_item($id, true);
        if (!$row || (int) ($row['company_id'] ?? 0) !== $cid) {
            return ['ok' => false, 'error' => 'That product is not on this desk.'];
        }
    }
    $scope = stock_sku_branch_scope($row);
    $home = (int) $scope['home'];
    $branchCol = !empty($scope['branch_col']);
    // Name must be unique at this location (same spelling, any letter case).
    if ($branchCol) {
        $nameDup = db_one(
            'SELECT id, name FROM stock_items WHERE company_id = ? AND branch_id = ? AND LOWER(name) = LOWER(?) AND id <> ?',
            'iisi',
            [$cid, $home, $name, (int) ($id ?? 0)]
        );
    } else {
        $nameDup = db_one(
            'SELECT id, name FROM stock_items WHERE company_id = ? AND LOWER(name) = LOWER(?) AND id <> ?',
            'isi',
            [$cid, $name, (int) ($id ?? 0)]
        );
    }
    if ($nameDup) {
        return ['ok' => false, 'error' => 'That name is already on another product at this location.'];
    }
    if ($sku !== '') {
        if ($branchCol) {
            $dup = db_one(
                'SELECT id FROM stock_items WHERE company_id = ? AND branch_id = ? AND sku = ? AND id <> ?',
                'iisi',
                [$cid, $home, $sku, (int) ($id ?? 0)]
            );
        } else {
            $dup = db_one('SELECT id FROM stock_items WHERE company_id = ? AND sku = ? AND id <> ?', 'isi', [$cid, $sku, (int) ($id ?? 0)]);
        }
        if ($dup) {
            return ['ok' => false, 'error' => 'That code is already on another product at this location.'];
        }
    }
    try {
        if ($id) {
            if ($isService && !stock_item_is_service($row) && (float) ($row['qty_on_hand'] ?? 0) != 0.0) {
                stock_move($id, 'adjust', -(float) $row['qty_on_hand'], 0, null, 'Converted to service');
            }
            if ($wholesaleOn) {
                db_exec(
                    'UPDATE stock_items SET sku=?, name=?, description=?, unit=?, buy_price=?, sell_price=?, wholesale_price=?, reorder_level=?, taxed=?, active=?, is_service=? WHERE id=? AND company_id=?',
                    'ssssddddiiiii',
                    [$sku, $name, $desc, $unit, $buy, $sell, $wholesale, $reorder, $taxed, $active, $svc, $id, $cid]
                );
            } else {
                db_exec(
                    'UPDATE stock_items SET sku=?, name=?, description=?, unit=?, buy_price=?, sell_price=?, reorder_level=?, taxed=?, active=?, is_service=? WHERE id=? AND company_id=?',
                    'ssssdddiiiii',
                    [$sku, $name, $desc, $unit, $buy, $sell, $reorder, $taxed, $active, $svc, $id, $cid]
                );
            }
            try {
                stock_catalog_cache_bust($home);
            } catch (Throwable $e) {
                // Item saved; till cache refreshes on TTL.
            }
            return ['ok' => true, 'id' => $id];
        }
        $qty = $isService ? 0.0 : round((float) ($fields['qty_on_hand'] ?? 0), 2);
        // Always stamp branch_id when the column exists so new rows land on this location.
        if ($branchCol) {
            if ($wholesaleOn) {
                $newId = db_exec(
                    'INSERT INTO stock_items (company_id, branch_id, sku, name, description, unit, buy_price, sell_price, wholesale_price, reorder_level, qty_on_hand, taxed, active, is_service) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    'iissssdddddiii',
                    [$cid, $home, $sku, $name, $desc, $unit, $buy, $sell, $wholesale, $reorder, 0, $taxed, $active, $svc]
                );
            } else {
                $newId = db_exec(
                    'INSERT INTO stock_items (company_id, branch_id, sku, name, description, unit, buy_price, sell_price, reorder_level, qty_on_hand, taxed, active, is_service) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                    'iissssddddiii',
                    [$cid, $home, $sku, $name, $desc, $unit, $buy, $sell, $reorder, 0, $taxed, $active, $svc]
                );
            }
        } elseif ($wholesaleOn) {
            $newId = db_exec(
                'INSERT INTO stock_items (company_id, sku, name, description, unit, buy_price, sell_price, wholesale_price, reorder_level, qty_on_hand, taxed, active, is_service) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                'issssdddddiii',
                [$cid, $sku, $name, $desc, $unit, $buy, $sell, $wholesale, $reorder, 0, $taxed, $active, $svc]
            );
        } else {
            $newId = db_exec(
                'INSERT INTO stock_items (company_id, sku, name, description, unit, buy_price, sell_price, reorder_level, qty_on_hand, taxed, active, is_service) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                'issssddddiii',
                [$cid, $sku, $name, $desc, $unit, $buy, $sell, $reorder, 0, $taxed, $active, $svc]
            );
        }
        if ((int) $newId < 1) {
            return ['ok' => false, 'error' => 'Could not save that item. Try again.'];
        }
        if ($qty > 0) {
            stock_move((int) $newId, 'in', $qty, $buy, null, 'Opening quantity');
        }
        try {
            stock_catalog_cache_bust($home);
        } catch (Throwable $e) {
            // Item saved; till cache refreshes on TTL.
        }
        return ['ok' => true, 'id' => (int) $newId];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not save that item. Check the code is unique at this location and try again.'];
    }
}

function stock_delete_item(int $id): array
{
    if (function_exists('user_can_delete_stock') && !user_can_delete_stock()) {
        return ['ok' => false, 'error' => 'Your login cannot delete products.'];
    }
    $row = stock_item($id);
    if (!$row) {
        return ['ok' => false, 'error' => 'That product is not on this desk.'];
    }
    $cid = current_company_id();
    db_exec(
        'UPDATE document_items di INNER JOIN documents d ON d.id = di.document_id SET di.stock_item_id = NULL WHERE di.stock_item_id = ? AND d.company_id = ?',
        'ii',
        [$id, $cid]
    );
    db_exec(
        'DELETE cl FROM stock_count_lines cl INNER JOIN stock_counts c ON c.id = cl.count_id WHERE cl.item_id = ? AND c.company_id = ?',
        'ii',
        [$id, $cid]
    );
    db_exec('DELETE FROM stock_moves WHERE item_id = ? AND company_id = ?', 'ii', [$id, $cid]);
    if (stock_branch_qty_ready()) {
        db_exec('DELETE FROM stock_branch_qty WHERE item_id = ? AND company_id = ?', 'ii', [$id, $cid]);
    }
    db_exec('DELETE FROM stock_items WHERE id = ? AND company_id = ?', 'ii', [$id, $cid]);
    if (function_exists('record_company_activity')) {
        record_company_activity('stock', 'Product deleted', [
            'detail' => (string) $row['name'],
            'href' => 'stock.php?tab=items',
        ]);
    }
    return ['ok' => true, 'name' => (string) $row['name']];
}

function stock_delete_button(int $id, string $class = 'btn danger sm'): void
{
    if ($id <= 0 || (function_exists('user_can_delete_stock') && !user_can_delete_stock())) {
        return;
    }
    ?>
    <form method="post" onsubmit="return confirm('Delete this product from this location? Other branches keep their own copy. Sheets already issued keep the name. This cannot be undone.');">
      <?= csrf_field() ?>
      <?php if (function_exists('list_nav_fields')) { list_nav_fields(); } ?>
      <input type="hidden" name="action" value="delete_item">
      <input type="hidden" name="item_id" value="<?= $id ?>">
      <button class="<?= h($class) ?>" type="submit"><?= icon('trash', 14) ?>Delete</button>
    </form>
    <?php
}

function stock_move(int $itemId, string $kind, float $qty, float $unitCost = 0, ?int $documentId = null, string $note = '', ?int $branchId = null): void
{
    if ($qty == 0.0) {
        return;
    }
    $cid = current_company_id();
    $item = stock_item($itemId, true);
    if (!$item || stock_item_is_service($item)) {
        return;
    }
    $delta = in_array($kind, ['out', 'sale'], true) ? -abs($qty) : abs($qty);
    if ($kind === 'adjust') {
        $delta = $qty;
    }
    $branchId = $branchId !== null ? max(0, $branchId) : stock_write_branch_id();
    // Pin qty to the product's own location. Writing another branch onto this row
    // re-triggered catalog clones and created duplicate names at that shop.
    if (stock_items_branch_ready()) {
        $branchId = (int) ($item['branch_id'] ?? $branchId);
    }
    // Single source of truth: read raw on-hand once, apply delta, write both tables
    // to the same absolute value so branch/items never drift (1 sold → 0, not -1).
    $current = stock_raw_on_hand($itemId);
    if (in_array($kind, ['out', 'sale'], true) && $current + $delta < -0.0001) {
        $delta = -max(0.0, $current);
    }
    if (abs($delta) < 0.0001) {
        return;
    }
    $newQty = round($current + $delta, 2);
    if (in_array($kind, ['out', 'sale'], true) && $newQty < 0) {
        $newQty = 0.0;
        $delta = round($newQty - $current, 2);
        if (abs($delta) < 0.0001) {
            return;
        }
    }
    $moveHasBranch = function_exists('db_has_column') && db_has_column(db(), 'stock_moves', 'branch_id');
    $noteVal = $note !== '' ? mb_substr($note, 0, 190) : null;
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($moveHasBranch) {
        db_exec(
            'INSERT INTO stock_moves (company_id, branch_id, item_id, kind, qty, unit_cost, document_id, note, user_id) VALUES (?,?,?,?,?,?,?,?,?)',
            'iiisddisi',
            [$cid, $branchId, $itemId, $kind, $delta, $unitCost, $documentId, $noteVal, $uid]
        );
    } else {
        db_exec(
            'INSERT INTO stock_moves (company_id, item_id, kind, qty, unit_cost, document_id, note, user_id) VALUES (?,?,?,?,?,?,?,?)',
            'iisddisi',
            [$cid, $itemId, $kind, $delta, $unitCost, $documentId, $noteVal, $uid]
        );
    }
    stock_write_on_hand($itemId, $branchId, $newQty);
    try {
        stock_catalog_cache_bust($branchId);
    } catch (Throwable $e) {
        // Qty already updated; cache can refresh on TTL.
    }
}

/**
 * Decrement (or restock) inventory for document lines.
 * Standalone till sale receipts reduce stock; allocation receipts do not.
 */
function stock_apply_document(int $documentId, string $kind, array $items): void
{
    if (!company_stock_enabled() || $documentId < 1) {
        return;
    }
    // One apply per document per request - create_document + till fallback must not
    // both subtract (that turned last-unit sales from 1 into -1).
    static $applied = [];
    if (isset($applied[$documentId])) {
        return;
    }
    try {
        $existing = db_all('SELECT id FROM stock_moves WHERE document_id = ? AND company_id = ? LIMIT 1', 'ii', [$documentId, current_company_id()]);
    } catch (Throwable $e) {
        $existing = [];
    }
    if ($existing) {
        $applied[$documentId] = true;
        return;
    }
    $applied[$documentId] = true;
    $moveKind = match ($kind) {
        'invoice', 'receipt' => 'sale',
        'expense' => 'in',
        'return_note' => 'return', // resolved below from disposition + direction
        default => '',
    };
    if ($moveKind === '') {
        return;
    }
    $docBranch = stock_write_branch_id();
    $relatedId = 0;
    $returnDir = 'out';
    $returnDisp = 'dispose';
    try {
        $doc = db_one(
            'SELECT branch_id, related_id, expense_category, custom_values FROM documents WHERE id = ? AND company_id = ?',
            'ii',
            [$documentId, current_company_id()]
        );
        if ($doc) {
            if (array_key_exists('branch_id', $doc) && $doc['branch_id'] !== null && $doc['branch_id'] !== '') {
                $docBranch = (int) $doc['branch_id'];
            }
            $relatedId = (int) ($doc['related_id'] ?? 0);
            if ($kind === 'return_note') {
                $returnDir = strtolower(trim((string) ($doc['expense_category'] ?? 'out')));
                $cvRaw = $doc['custom_values'] ?? '';
                $cv = is_array($cvRaw) ? $cvRaw : (json_decode((string) $cvRaw, true) ?: []);
                $returnDisp = strtolower(trim((string) ($cv['stock_disposition'] ?? 'dispose')));
            }
        }
    } catch (Throwable $e) {
        // Older schemas may lack a column; still apply stock for sale docs.
        if ($kind === 'return_note') {
            try {
                $doc = db_one('SELECT branch_id, related_id, expense_category FROM documents WHERE id = ? AND company_id = ?', 'ii', [$documentId, current_company_id()]);
                if ($doc) {
                    if (array_key_exists('branch_id', $doc) && $doc['branch_id'] !== null && $doc['branch_id'] !== '') {
                        $docBranch = (int) $doc['branch_id'];
                    }
                    $returnDir = strtolower(trim((string) ($doc['expense_category'] ?? 'out')));
                }
            } catch (Throwable $e2) {
                // leave defaults
            }
        }
    }
    // Allocation / follow-up receipts never move stock - only till sale receipts (no parent).
    if ($kind === 'receipt' && $relatedId > 0) {
        return;
    }
    if ($kind === 'return_note') {
        // Dispose: no inventory move. Restock: customer return → in; supplier return → out.
        if ($returnDisp !== 'restock') {
            return;
        }
        $toSupplier = in_array($returnDir, ['in', 'supplier', 'supplier_return'], true);
        $moveKind = $toSupplier ? 'out' : 'in';
    }
    $hasStockId = false;
    foreach ($items as $item) {
        if ((int) ($item['stock_item_id'] ?? 0) > 0) {
            $hasStockId = true;
            break;
        }
    }
    if (!$hasStockId) {
        try {
            // Pull names too - receipt lines may omit stock_item_id but still name a product.
            $items = db_all(
                'SELECT stock_item_id, item_name, qty, rate FROM document_items WHERE document_id = ?',
                'i',
                [$documentId]
            ) ?: [];
        } catch (Throwable $e) {
            return;
        }
    }
    foreach ($items as $item) {
        $sid = (int) ($item['stock_item_id'] ?? 0);
        if ($sid > 0) {
            $sid = stock_resolve_local_item_id($sid);
        }
        if ($sid < 1) {
            // Match an existing local product by name/SKU - never create a twin here.
            $name = trim((string) ($item['item_name'] ?? $item['name'] ?? ''));
            $sku = trim((string) ($item['sku'] ?? ''));
            if ($name === '' && $sku === '') {
                continue;
            }
            // Skip pure payment lines on receipts.
            if ($kind === 'receipt' && $name !== '' && preg_match('/^(payment|part payment|receipt)$/i', $name)) {
                continue;
            }
            $found = stock_find_at_write_branch($sku, $name);
            $sid = $found ? (int) ($found['id'] ?? 0) : 0;
        }
        if ($sid < 1) {
            continue;
        }
        $qty = (float) ($item['qty'] ?? 0);
        if ($qty == 0.0) {
            continue;
        }
        $row = stock_item($sid, true);
        if (!$row || stock_item_is_service($row)) {
            continue;
        }
        $cost = $moveKind === 'sale'
            ? (float) ($row['buy_price'] ?? 0)
            : (float) ($item['rate'] ?? ($row['buy_price'] ?? 0));
        stock_move($sid, $moveKind, $qty, $cost, $documentId, $kind === 'receipt' ? 'sale' : $kind, $docBranch);
    }
}

/** Force stock out for a till sale receipt (idempotent if moves already exist). */
function stock_apply_till_sale(int $receiptId, array $lines, ?int $branchId = null): void
{
    if (!company_stock_enabled() || $receiptId < 1 || !$lines) {
        return;
    }
    // create_document already applies stock; this only fills in when that skipped.
    // Do not subtract again with a second move loop - that turned 1 into -1.
    stock_apply_document($receiptId, 'receipt', $lines);
}

function stock_reverse_document(int $documentId): void
{
    if (!company_stock_enabled()) {
        return;
    }
    $cid = current_company_id();
    $moves = db_all('SELECT * FROM stock_moves WHERE document_id = ? AND company_id = ?', 'ii', [$documentId, $cid]);
    foreach ($moves as $m) {
        $itemId = (int) ($m['item_id'] ?? 0);
        if ($itemId < 1) {
            continue;
        }
        $branchId = (int) ($m['branch_id'] ?? stock_write_branch_id());
        $current = stock_raw_on_hand($itemId);
        // Move qty is already signed (sales are negative); subtracting restores stock.
        $newQty = round($current - (float) ($m['qty'] ?? 0), 2);
        stock_write_on_hand($itemId, $branchId, $newQty);
    }
    db_exec('DELETE FROM stock_moves WHERE document_id = ? AND company_id = ?', 'ii', [$documentId, $cid]);
}

function stock_normalize_day_date(?string $raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return today();
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        return null;
    }
    $ts = strtotime($raw . ' 12:00:00');
    if (!$ts || date('Y-m-d', $ts) !== $raw) {
        return null;
    }
    return $raw;
}

function stock_day_for(?string $date = null): ?array
{
    $date = stock_normalize_day_date($date) ?? today();
    $cid = current_company_id();
    if (function_exists('db_has_column') && db_has_column(db(), 'stock_days', 'branch_id')) {
        return db_one('SELECT * FROM stock_days WHERE company_id = ? AND branch_id = ? AND day_date = ?', 'iis', [$cid, stock_write_branch_id(), $date]);
    }
    return db_one('SELECT * FROM stock_days WHERE company_id = ? AND day_date = ?', 'is', [$cid, $date]);
}

function stock_today(): ?array
{
    return stock_day_for(today());
}

/** Any unclosed till day for this company (may be backdated). */
function stock_current_open_day(): ?array
{
    $cid = current_company_id();
    if (function_exists('db_has_column') && db_has_column(db(), 'stock_days', 'branch_id')) {
        return db_one(
            'SELECT * FROM stock_days WHERE company_id = ? AND branch_id = ? AND closed_at IS NULL ORDER BY day_date DESC LIMIT 1',
            'ii',
            [$cid, stock_write_branch_id()]
        );
    }
    return db_one(
        'SELECT * FROM stock_days WHERE company_id = ? AND closed_at IS NULL ORDER BY day_date DESC LIMIT 1',
        'i',
        [$cid]
    );
}

function stock_day_is_open(): bool
{
    return stock_current_open_day() !== null;
}

function stock_day_open(float $cash, ?string $date = null): array
{
    $date = stock_normalize_day_date($date);
    if ($date === null) {
        return ['ok' => false, 'error' => 'Pick a valid opening date.'];
    }
    if ($date > today()) {
        return ['ok' => false, 'error' => 'You cannot open a future day.'];
    }
    if ($date !== today() && !is_desk_admin()) {
        return ['ok' => false, 'error' => 'Only the company admin can backdate an opening day.'];
    }
    // Keep catch-up windows practical (about one quarter).
    $oldest = date('Y-m-d', strtotime('-90 days'));
    if ($date < $oldest) {
        return ['ok' => false, 'error' => 'Opening days can be backdated up to 90 days.'];
    }
    $open = stock_current_open_day();
    if ($open) {
        if ((string) $open['day_date'] === $date) {
            return ['ok' => true, 'id' => (int) $open['id'], 'day_date' => $date];
        }
        $label = function_exists('format_date') ? format_date((string) $open['day_date']) : (string) $open['day_date'];
        return ['ok' => false, 'error' => 'Close ' . $label . ' first before opening another day.'];
    }
    $row = stock_day_for($date);
    if ($row && $row['closed_at'] !== null) {
        return ['ok' => false, 'error' => 'That day is already closed.'];
    }
    if ($row && $row['closed_at'] === null) {
        return ['ok' => true, 'id' => (int) $row['id'], 'day_date' => $date];
    }
    $id = db_exec(
        function_exists('db_has_column') && db_has_column(db(), 'stock_days', 'branch_id')
            ? 'INSERT INTO stock_days (company_id, branch_id, day_date, open_cash, opened_by) VALUES (?,?,?,?,?)'
            : 'INSERT INTO stock_days (company_id, day_date, open_cash, opened_by) VALUES (?,?,?,?)',
        function_exists('db_has_column') && db_has_column(db(), 'stock_days', 'branch_id') ? 'iisdi' : 'isdi',
        function_exists('db_has_column') && db_has_column(db(), 'stock_days', 'branch_id')
            ? [current_company_id(), stock_write_branch_id(), $date, max(0, $cash), (int) ($_SESSION['user_id'] ?? 0)]
            : [current_company_id(), $date, max(0, $cash), (int) ($_SESSION['user_id'] ?? 0)]
    );
    return ['ok' => true, 'id' => (int) $id, 'day_date' => $date];
}

function stock_blank_totals(): array
{
    return [
        'income' => 0.0,
        'cogs' => 0.0,
        'expense' => 0.0,
        'tax' => 0.0,
        'profit' => 0.0,
        'net' => 0.0,
    ];
}

function stock_finish_totals(array $row): array
{
    $row['income'] = round((float) ($row['income'] ?? 0), 2);
    $row['cogs'] = round((float) ($row['cogs'] ?? 0), 2);
    $row['expense'] = round((float) ($row['expense'] ?? 0), 2);
    $row['tax'] = round((float) ($row['tax'] ?? 0), 2);
    $row['profit'] = round($row['income'] - $row['cogs'], 2);
    $row['net'] = round($row['profit'] - $row['expense'], 2);
    return $row;
}

function stock_is_stock_expense(array $doc): bool
{
    $cat = strtolower(trim((string) ($doc['expense_category'] ?? '')));
    if ($cat === 'stock' || $cat === 'stock purchase' || $cat === 'purchases') {
        return true;
    }
    $notes = strtolower(trim((string) ($doc['notes'] ?? '')));
    return str_starts_with($notes, 'stock purchase');
}

/** Operating expenses only (excludes stock purchases and personal Creditors-ledger entries). */
function stock_is_operating_expense(array $doc): bool
{
    if (($doc['kind'] ?? '') !== 'expense' || stock_is_stock_expense($doc)) {
        return false;
    }
    if (function_exists('is_personal_creditor') && is_personal_creditor($doc)) {
        return false;
    }
    return true;
}

function stock_day_totals(string $date): array
{
    $by = stock_performance_range($date, $date);
    return $by[$date] ?? stock_finish_totals(stock_blank_totals());
}

function stock_range_totals(string $from, string $to): array
{
    $sum = stock_blank_totals();
    foreach (stock_performance_range($from, $to) as $row) {
        $sum['income'] += $row['income'];
        $sum['cogs'] += $row['cogs'];
        $sum['expense'] += $row['expense'];
        $sum['tax'] += $row['tax'];
    }
    return stock_finish_totals($sum);
}

function stock_day_close(float $cash, string $notes = ''): array
{
    $row = stock_current_open_day();
    if (!$row || $row['closed_at'] !== null) {
        return ['ok' => false, 'error' => 'Open the day first.'];
    }
    $dayDate = (string) $row['day_date'];
    $tot = stock_day_totals($dayDate);
    db_exec(
        'UPDATE stock_days SET close_cash=?, closed_by=?, closed_at=NOW(), income=?, expense=?, tax=?, notes=? WHERE id=? AND company_id=?',
        'didddsii',
        [$cash, (int) ($_SESSION['user_id'] ?? 0), $tot['income'], $tot['expense'], $tot['tax'], mb_substr($notes, 0, 500), (int) $row['id'], current_company_id()]
    );
    return ['ok' => true, 'totals' => $tot];
}

function stock_xlsx_col_letter(int $c): string
{
    $col = '';
    $n = $c;
    do {
        $col = chr(65 + ($n % 26)) . $col;
        $n = intdiv($n, 26) - 1;
    } while ($n >= 0);
    return $col;
}

function stock_xlsx_bytes(array $rows): string
{
    $width = 1;
    foreach ($rows as $row) {
        $width = max($width, count($row));
    }
    $headerRow = 1;
    $typeCol = 4;
    foreach ($rows as $i => $row) {
        $first = trim((string) ($row[0] ?? ''));
        if (str_starts_with($first, '#')) {
            continue;
        }
        $headerRow = $i + 1;
        foreach ($row as $ci => $cell) {
            $key = strtolower(trim((string) $cell));
            if ($key === 'type' || str_starts_with($key, 'type ')) {
                $typeCol = (int) $ci;
            }
        }
        break;
    }
    $numericCols = [];
    $xmlRows = '';
    $r = 1;
    foreach ($rows as $i => $row) {
        $row = array_pad(array_values($row), $width, '');
        $isNote = str_starts_with(trim((string) ($row[0] ?? '')), '#');
        $isHeader = !$isNote && ($i + 1) === $headerRow;
        if ($isHeader) {
            foreach ($row as $ci => $cell) {
                $key = strtolower(trim((string) $cell));
                if (in_array($key, ['buying price', 'selling price', 'reorder level', 'opening qty', 'buy', 'sell', 'reorder', 'opening'], true)
                    || str_contains($key, 'price')
                    || str_contains($key, 'qty')
                    || str_contains($key, 'reorder')) {
                    $numericCols[(int) $ci] = true;
                }
            }
        }
        $xmlRows .= '<row r="' . $r . '">';
        foreach ($row as $c => $val) {
            if (!$isNote && !$isHeader && isset($numericCols[(int) $c]) && trim((string) $val) === '') {
                $val = '0';
            }
            $esc = htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $xmlRows .= '<c r="' . stock_xlsx_col_letter((int) $c) . $r . '" t="inlineStr"><is><t xml:space="preserve">' . $esc . '</t></is></c>';
        }
        $xmlRows .= '</row>';
        $r++;
    }
    $typeLetter = stock_xlsx_col_letter($typeCol);
    $from = $headerRow + 1;
    $valid = '<dataValidations count="1"><dataValidation type="list" allowBlank="1" showErrorMessage="1" errorTitle="Type" error="Use product or service. Leave blank for product." sqref="'
        . $typeLetter . $from . ':' . $typeLetter . '5000"><formula1>"product,service"</formula1></dataValidation></dataValidations>';
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . $xmlRows . '</sheetData>' . $valid . '</worksheet>';
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Stock" sheetId="1" r:id="rId1"/></sheets></workbook>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    $wbRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>';
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>';
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', $ct);
    $zip->addFromString('_rels/.rels', $rels);
    $zip->addFromString('xl/workbook.xml', $wb);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRels);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);
    return $bytes;
}

function stock_send_template(): void
{
    $rows = stock_import_template_rows();
    if (class_exists('ZipArchive')) {
        $name = 'stock-template.xlsx';
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Cache-Control: no-store');
        echo stock_xlsx_bytes($rows);
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="stock-template.csv"');
    $out = fopen('php://output', 'w');
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

function stock_recent_counts(int $limit = 8): array
{
    $cid = current_company_id();
    if (function_exists('db_has_column') && db_has_column(db(), 'stock_counts', 'branch_id') && function_exists('desk_merge_branch_sql')) {
        [$extra, $types, $params] = desk_merge_branch_sql('branch_id', 'i', [$cid]);
        return db_all('SELECT * FROM stock_counts WHERE company_id = ?' . $extra . ' ORDER BY id DESC LIMIT ' . (int) $limit, $types, $params);
    }
    return db_all('SELECT * FROM stock_counts WHERE company_id = ? ORDER BY id DESC LIMIT ?', 'ii', [$cid, $limit]);
}

function stock_recent_days(int $limit = 14): array
{
    $cid = current_company_id();
    if (function_exists('db_has_column') && db_has_column(db(), 'stock_days', 'branch_id') && function_exists('desk_merge_branch_sql')) {
        [$extra, $types, $params] = desk_merge_branch_sql('branch_id', 'i', [$cid]);
        return db_all('SELECT * FROM stock_days WHERE company_id = ?' . $extra . ' ORDER BY day_date DESC LIMIT ' . (int) $limit, $types, $params);
    }
    return db_all('SELECT * FROM stock_days WHERE company_id = ? ORDER BY day_date DESC LIMIT ?', 'ii', [$cid, $limit]);
}

function stock_walkin_party(): int
{
    $cid = current_company_id();
    $home = function_exists('party_write_branch_id') ? party_write_branch_id() : 0;
    $branchOn = function_exists('parties_branch_ready') && parties_branch_ready()
        && function_exists('company_branches_enabled') && company_branches_enabled();
    $row = $branchOn
        ? db_one("SELECT id FROM parties WHERE company_id = ? AND branch_id = ? AND name = 'Walk-in' ORDER BY id LIMIT 1", 'ii', [$cid, $home])
        : db_one("SELECT id FROM parties WHERE company_id = ? AND name = 'Walk-in' ORDER BY id LIMIT 1", 'i', [$cid]);
    if ($row) {
        return (int) $row['id'];
    }
    if ($branchOn) {
        return db_exec(
            'INSERT INTO parties (company_id, branch_id, name, kind) VALUES (?, ?, ?, ?)',
            'iiss',
            [$cid, $home, 'Walk-in', 'customer']
        );
    }
    return db_exec(
        'INSERT INTO parties (company_id, name, kind) VALUES (?, ?, ?)',
        'iss',
        [$cid, 'Walk-in', 'customer']
    );
}

function stock_find_or_create_party(string $name, string $kind = 'customer'): int
{
    $name = trim($name);
    $cid = current_company_id();
    if ($name === '') {
        return stock_walkin_party();
    }
    $home = function_exists('party_write_branch_id') ? party_write_branch_id() : 0;
    $branchOn = function_exists('parties_branch_ready') && parties_branch_ready()
        && function_exists('company_branches_enabled') && company_branches_enabled();
    $found = $branchOn
        ? db_one('SELECT id FROM parties WHERE company_id = ? AND branch_id = ? AND name = ? ORDER BY id DESC LIMIT 1', 'iis', [$cid, $home, $name])
        : db_one('SELECT id FROM parties WHERE company_id = ? AND name = ? ORDER BY id DESC LIMIT 1', 'is', [$cid, $name]);
    if ($found) {
        return (int) $found['id'];
    }
    if ($branchOn) {
        return db_exec('INSERT INTO parties (company_id, branch_id, name, kind) VALUES (?,?,?,?)', 'iiss', [$cid, $home, $name, $kind]);
    }
    return db_exec('INSERT INTO parties (company_id, name, kind) VALUES (?,?,?)', 'iss', [$cid, $name, $kind]);
}

function stock_catalog_cache_bust(?int $branchId = null): void
{
    $cid = current_company_id();
    $branch = $branchId !== null ? max(0, $branchId) : stock_write_branch_id();
    // Bust both legacy and current till-catalog keys.
    foreach (['stock_catalog:', 'stock_catalog:v2:'] as $prefix) {
        $key = $prefix . $cid . ':' . $branch;
        if (function_exists('folio_remember_bag')) {
            $mem = &folio_remember_bag();
            unset($mem[$key]);
        }
        if (function_exists('folio_cache_dir')) {
            @unlink(folio_cache_dir() . '/' . hash('sha256', $key) . '.ser');
        }
        if (function_exists('folio_redis_del')) {
            folio_redis_del('cache:' . hash('sha256', $key));
        }
    }
}

function stock_catalog_payload(): array
{
    $cid = current_company_id();
    $branch = stock_write_branch_id();
    $cacheKey = 'stock_catalog:v2:' . $cid . ':' . $branch;
    $build = static function () use ($branch): array {
        $rows = stock_items(true, $branch, true);
        // One till entry per name at this location (prefer higher on-hand).
        usort($rows, static function (array $a, array $b): int {
            $na = mb_strtolower(trim((string) ($a['name'] ?? '')));
            $nb = mb_strtolower(trim((string) ($b['name'] ?? '')));
            if ($na !== $nb) {
                return $na <=> $nb;
            }
            $qa = (float) ($a['qty_on_hand'] ?? 0);
            $qb = (float) ($b['qty_on_hand'] ?? 0);
            if (abs($qa - $qb) > 0.0001) {
                return $qb <=> $qa;
            }
            return (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0);
        });
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $key = mb_strtolower(trim((string) ($row['name'] ?? '')));
            if ($key !== '' && isset($seen[$key])) {
                continue;
            }
            if ($key !== '') {
                $seen[$key] = true;
            }
            $entry = [
                'id' => (int) $row['id'],
                'sku' => (string) $row['sku'],
                'name' => (string) $row['name'],
                'description' => (string) ($row['description'] ?? ''),
                'buy' => (float) $row['buy_price'],
                'sell' => (float) $row['sell_price'],
                'qty' => stock_item_is_service($row) ? null : (float) $row['qty_on_hand'],
                'unit' => trim((string) ($row['unit'] ?? '')) !== '' ? (string) $row['unit'] : 'pcs',
                'taxed' => (int) $row['taxed'] === 1,
                'service' => stock_item_is_service($row),
            ];
            if (function_exists('company_wholesale_enabled') && company_wholesale_enabled()
                && array_key_exists('wholesale_price', $row)) {
                $wp = round((float) ($row['wholesale_price'] ?? 0), 2);
                $entry['wholesale'] = $wp > 0.0001 ? $wp : null;
            }
            $out[] = $entry;
        }
        return $out;
    };
    // Short TTL so till qty stays useful after a sale on another tab.
    if (function_exists('folio_remember')) {
        return folio_remember($cacheKey, $build, 45);
    }
    return $build();
}

function stock_import_template_rows(): array
{
    return [
        array_pad(['# Keep every column. Type blank = product. Empty buying price, selling price, reorder and opening qty become 0 - those rows still import.'], 10, ''),
        ['SKU', 'Name', 'Description', 'Unit', 'Type', 'Buying price', 'Selling price', 'Reorder level', 'Opening qty', 'Tax Y/N'],
        ['RICE25', 'Rice 25kg', 'Local grain', 'bag', 'product', '90000', '110000', '5', '20', 'Y'],
        ['SOAP', 'Bar soap', 'Household', 'pc', '', '1800', '2500', '0', '40', 'N'],
        ['LESSON', 'Driving lesson', 'One hour', 'hr', 'service', '0', '80000', '0', '0', 'Y'],
    ];
}

function stock_parse_upload(string $tmp, string $name): array
{
    if (function_exists('import_parse_upload')) {
        return import_parse_upload($tmp, $name);
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (in_array($ext, ['csv', 'txt'], true) || $ext === '') {
        $text = (string) file_get_contents($tmp);
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $rows = [];
        foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $rows[] = str_getcsv($line);
        }
        return $rows;
    }
    return [];
}

function stock_import_num(mixed $raw): float
{
    return function_exists('money_parse') ? money_parse((string) $raw) : (float) str_replace([',', ' '], '', (string) $raw);
}

function stock_import_kind(string $raw): string
{
    $raw = strtolower(trim($raw));
    $raw = str_replace(['_', '-'], ' ', $raw);
    if ($raw === '' || is_numeric(str_replace([',', ' '], '', $raw))) {
        return 'product';
    }
    if (preg_match('/^serv|\bsvc\b/', $raw)) {
        return 'service';
    }
    return 'product';
}

function stock_import_is_service(string $kind): bool
{
    return stock_import_kind($kind) === 'service';
}

function stock_import_taxed_flag(string $raw): int
{
    $raw = strtoupper(trim($raw));
    if ($raw === '') {
        return company_tax_default();
    }
    return in_array($raw, ['N', 'NO', '0', 'FALSE', 'F', 'OFF'], true) ? 0 : 1;
}

function stock_import_assoc_field(array $row, array $keys, string $default = ''): string
{
    foreach ($keys as $key) {
        if (isset($row[$key]) && trim((string) $row[$key]) !== '') {
            return trim((string) $row[$key]);
        }
    }
    return $default;
}

function stock_set_on_hand(int $id, float $qty, string $note = 'Imported opening quantity'): void
{
    $item = stock_item($id);
    if (!$item || stock_item_is_service($item)) {
        return;
    }
    $qty = max(0.0, round($qty, 2));
    $have = round((float) ($item['qty_on_hand'] ?? 0), 2);
    $diff = round($qty - $have, 2);
    if (abs($diff) < 0.0001) {
        return;
    }
    stock_move($id, 'adjust', $diff, (float) ($item['buy_price'] ?? 0), null, $note);
}

/** Put buying price on opening/import moves that were saved with unit_cost 0. */
function stock_stamp_opening_unit_cost(int $id, float $buy): void
{
    if ($id < 1 || $buy <= 0.0001) {
        return;
    }
    $cid = current_company_id();
    if ($cid < 1) {
        return;
    }
    try {
        db_exec(
            "UPDATE stock_moves
             SET unit_cost = ?
             WHERE company_id = ? AND item_id = ?
               AND ABS(COALESCE(unit_cost, 0)) < 0.0001
               AND qty > 0
               AND (
                 note IN ('Opening quantity', 'Imported opening quantity')
                 OR ((document_id IS NULL OR document_id = 0) AND kind IN ('in', 'adjust'))
               )",
            'dii',
            [round($buy, 2), $cid, $id]
        );
    } catch (Throwable $e) {
        // Movement UI also falls back to stock_items.buy_price.
    }
}

function stock_import_apply_item(array $fields): string
{
    $sku = trim((string) ($fields['sku'] ?? ''));
    $name = trim((string) ($fields['name'] ?? ''));
    if ($name === '' || strcasecmp($name, 'name') === 0 || strcasecmp($name, 'item') === 0) {
        return 'skipped';
    }
    $applyOpening = !empty($fields['apply_opening']) && empty($fields['is_service']);
    $opening = round((float) ($fields['qty_on_hand'] ?? 0), 2);
    $buy = empty($fields['is_service']) ? round((float) ($fields['buy_price'] ?? 0), 2) : 0.0;
    unset($fields['apply_opening']);
    $existing = null;
    $cid = current_company_id();
    $scope = stock_sku_branch_scope(null);
    $home = (int) $scope['home'];
    $branchCol = !empty($scope['branch_col']);
    if ($sku !== '') {
        $existing = $branchCol
            ? db_one('SELECT id FROM stock_items WHERE company_id = ? AND branch_id = ? AND sku = ?', 'iis', [$cid, $home, $sku])
            : db_one('SELECT id FROM stock_items WHERE company_id = ? AND sku = ?', 'is', [$cid, $sku]);
    } else {
        $existing = $branchCol
            ? db_one('SELECT id FROM stock_items WHERE company_id = ? AND branch_id = ? AND name = ? AND (sku IS NULL OR sku = \'\')', 'iis', [$cid, $home, $name])
            : db_one('SELECT id FROM stock_items WHERE company_id = ? AND name = ? AND (sku IS NULL OR sku = \'\')', 'is', [$cid, $name]);
    }
    if ($existing) {
        unset($fields['qty_on_hand']);
        $saved = stock_save_item($fields, (int) $existing['id']);
        if (empty($saved['ok'])) {
            return 'skipped';
        }
        if ($applyOpening) {
            stock_set_on_hand((int) $existing['id'], $opening, 'Imported opening quantity');
        }
        stock_stamp_opening_unit_cost((int) $existing['id'], $buy);
        return 'updated';
    }
    // Exact name already on this location (different/empty SKU) → update that row; never mint a twin.
    $byName = $branchCol
        ? db_one('SELECT id FROM stock_items WHERE company_id = ? AND branch_id = ? AND name = ? ORDER BY id ASC LIMIT 1', 'iis', [$cid, $home, $name])
        : db_one('SELECT id FROM stock_items WHERE company_id = ? AND name = ? ORDER BY id ASC LIMIT 1', 'is', [$cid, $name]);
    if ($byName) {
        unset($fields['qty_on_hand']);
        $saved = stock_save_item($fields, (int) $byName['id']);
        if (empty($saved['ok'])) {
            return 'skipped';
        }
        if ($applyOpening) {
            stock_set_on_hand((int) $byName['id'], $opening, 'Imported opening quantity');
        }
        stock_stamp_opening_unit_cost((int) $byName['id'], $buy);
        return 'updated';
    }
    $fields['qty_on_hand'] = $applyOpening ? $opening : 0;
    $saved = stock_save_item($fields, null);
    if (!empty($saved['ok'])) {
        stock_stamp_opening_unit_cost((int) ($saved['id'] ?? 0), $buy);
        return 'added';
    }
    return 'skipped';
}

function stock_import_from_assoc(array $row): string
{
    $sku = stock_import_assoc_field($row, ['sku', 'code', 'item_code']);
    $name = stock_import_assoc_field($row, ['name', 'item', 'item_name', 'product', 'product_name']);
    $desc = stock_import_assoc_field($row, ['description', 'notes', 'note']);
    if ($name === '' && $sku !== '') {
        $name = $sku;
    }
    if ($name === '' && $desc !== '') {
        $name = mb_substr($desc, 0, 190);
    }
    $kind = stock_import_kind(stock_import_assoc_field($row, ['kind', 'type', 'item_kind', 'item_type']));
    $isService = $kind === 'service';
    $qtyRaw = $isService ? '' : stock_import_assoc_field($row, ['qty_on_hand', 'opening_qty', 'opening_quantity', 'opening_stock', 'opening']);
    $buyRaw = $isService ? '0' : stock_import_assoc_field($row, ['buy_price', 'buy', 'cost', 'cost_price'], '0');
    $sellRaw = stock_import_assoc_field($row, ['sell_price', 'sell', 'selling', 'selling_price'], '0');
    $reorderRaw = $isService ? '0' : stock_import_assoc_field($row, ['reorder_level', 'reorder', 'reorder_qty'], '0');
    return stock_import_apply_item([
        'sku' => $sku,
        'name' => $name,
        'description' => $desc,
        'unit' => stock_import_assoc_field($row, ['unit'], 'pc') ?: 'pc',
        'is_service' => $isService ? 1 : 0,
        'buy_price' => stock_import_num($buyRaw === '' ? '0' : $buyRaw),
        'sell_price' => stock_import_num($sellRaw === '' ? '0' : $sellRaw),
        'reorder_level' => stock_import_num($reorderRaw === '' ? '0' : $reorderRaw),
        'qty_on_hand' => stock_import_num($qtyRaw === '' ? '0' : $qtyRaw),
        'apply_opening' => !$isService && $qtyRaw !== '',
        'taxed' => stock_import_taxed_flag(stock_import_assoc_field($row, ['tax', 'tax_y_n', 'vat'])),
    ]);
}

function stock_import_looks_like_type(string $raw): bool
{
    $raw = strtolower(trim($raw));
    return $raw === '' || (bool) preg_match('/^(product|products|good|goods|item|items|service|services|svc)$/i', $raw);
}

function stock_import_positional_assoc(array $rows): array
{
    $start = 0;
    $tenCol = true;
    $header = array_map(static fn ($v) => strtolower(trim((string) $v)), $rows[0] ?? []);
    $joined = implode(' ', $header);
    if ($header && (str_contains($header[0] ?? '', 'sku') || str_contains($header[1] ?? '', 'name') || str_contains($joined, 'type') || str_contains($joined, 'buying'))) {
        $start = 1;
        $tenCol = str_contains($joined, 'type') || str_contains($joined, 'opening') || count($header) >= 10;
        if (str_contains($joined, 'buying') && !str_contains($joined, 'type') && count($header) < 10) {
            $tenCol = false;
        }
    } else {
        $probe = $rows[0] ?? [];
        $col4 = trim((string) ($probe[4] ?? ''));
        $tenCol = stock_import_looks_like_type($col4) || count($probe) >= 10;
    }
    $out = [];
    $width = $tenCol ? 10 : 9;
    for ($i = $start; $i < count($rows); $i++) {
        $r = function_exists('import_row_pad') ? import_row_pad($rows[$i], $width) : array_pad(array_values($rows[$i]), $width, '');
        $first = trim((string) ($r[0] ?? ''));
        if (str_starts_with($first, '#')) {
            continue;
        }
        if ($tenCol) {
            $out[] = [
                'sku' => (string) ($r[0] ?? ''),
                'name' => (string) ($r[1] ?? ''),
                'description' => (string) ($r[2] ?? ''),
                'unit' => (string) ($r[3] ?? ''),
                'kind' => (string) ($r[4] ?? ''),
                'buy_price' => (string) ($r[5] ?? ''),
                'sell_price' => (string) ($r[6] ?? ''),
                'reorder_level' => (string) ($r[7] ?? ''),
                'qty_on_hand' => (string) ($r[8] ?? ''),
                'tax' => (string) ($r[9] ?? ''),
            ];
        } else {
            $out[] = [
                'sku' => (string) ($r[0] ?? ''),
                'name' => (string) ($r[1] ?? ''),
                'description' => (string) ($r[2] ?? ''),
                'unit' => (string) ($r[3] ?? ''),
                'kind' => 'product',
                'buy_price' => (string) ($r[4] ?? ''),
                'sell_price' => (string) ($r[5] ?? ''),
                'reorder_level' => (string) ($r[6] ?? ''),
                'qty_on_hand' => (string) ($r[7] ?? ''),
                'tax' => (string) ($r[8] ?? ''),
            ];
        }
    }
    return $out;
}

function stock_import_rows(array $rows): array
{
    if (function_exists('import_raise_limits')) {
        import_raise_limits();
    } else {
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');
        @ini_set('memory_limit', '512M');
    }
    $added = 0;
    $updated = 0;
    $skipped = 0;
    $mapped = function_exists('import_assoc_rows') ? import_assoc_rows($rows) : [];
    $useAssoc = false;
    foreach ($mapped as $row) {
        $name = stock_import_assoc_field($row, ['name', 'item', 'item_name', 'product', 'product_name']);
        $sku = stock_import_assoc_field($row, ['sku', 'code', 'item_code']);
        if ($name !== '' || $sku !== '') {
            $useAssoc = true;
            break;
        }
    }
    if (!$useAssoc) {
        $mapped = stock_import_positional_assoc($rows);
    }
    $db = db();
    $tx = false;
    try {
        $tx = $db->begin_transaction();
    } catch (Throwable $e) {
        $tx = false;
    }
    try {
        foreach ($mapped as $row) {
            $status = stock_import_from_assoc($row);
            if ($status === 'added') {
                $added++;
            } elseif ($status === 'updated') {
                $updated++;
            } else {
                $skipped++;
            }
        }
        if ($tx) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($tx) {
            $db->rollback();
        }
        throw $e;
    }
    return [
        'added' => $added,
        'updated' => $updated,
        'skipped' => $skipped,
        'read' => count($mapped),
        'kept' => $added + $updated,
    ];
}

function stock_post_purchase_from_request(): array
{
    if (!stock_can_buy()) {
        return ['ok' => false, 'error' => 'Your login cannot record purchases.'];
    }
    $ids = $_POST['p_item'] ?? [];
    $names = $_POST['p_name'] ?? [];
    $qtys = $_POST['p_qty'] ?? [];
    $prices = $_POST['p_price'] ?? [];
    $taxed = $_POST['p_taxed'] ?? [];
    $lines = [];
    foreach (array_keys((array) $ids + (array) $names) as $i) {
        $lines[] = [
            'stock_item_id' => (int) ($ids[$i] ?? 0),
            'name' => (string) ($names[$i] ?? ''),
            'qty' => money_parse((string) ($qtys[$i] ?? 0)),
            'price' => money_parse((string) ($prices[$i] ?? 0)),
            'taxed' => !empty($taxed[$i]),
        ];
    }
    $paidRaw = post('paid');
    $done = stock_complete_purchase([
        'supplier' => post('supplier'),
        'party_id' => (int) post('party_id'),
        'paid' => $paidRaw === '' ? 0 : money_parse($paidRaw),
        'method' => post('method') ?: 'cash',
        'lines' => $lines,
    ]);
    if (empty($done['ok'])) {
        return ['ok' => false, 'error' => (string) ($done['error'] ?? 'Could not save that purchase.')];
    }
    $msg = 'Restock saved.';
    if (($done['balance'] ?? 0) > 0.009) {
        $msg .= ' Balance ' . money($done['balance']) . ' remains unpaid on the stock bill (not day performance).';
    } else {
        $msg .= ' Paid in full.';
    }
    flash($msg);
    redirect('purchases.php');
    return ['ok' => true];
}

function stock_post_count(array $counted): array
{
    $cid = current_company_id();
    $hasBranch = function_exists('db_has_column') && db_has_column(db(), 'stock_counts', 'branch_id');
    $countId = $hasBranch
        ? db_exec(
            'INSERT INTO stock_counts (company_id, branch_id, counted_on, status, user_id) VALUES (?,?,?,?,?)',
            'iissi',
            [$cid, stock_write_branch_id(), today(), 'posted', (int) ($_SESSION['user_id'] ?? 0)]
        )
        : db_exec(
            'INSERT INTO stock_counts (company_id, counted_on, status, user_id) VALUES (?,?,?,?)',
            'issi',
            [$cid, today(), 'posted', (int) ($_SESSION['user_id'] ?? 0)]
        );
    foreach ($counted as $itemId => $qty) {
        $itemId = (int) $itemId;
        $item = stock_item($itemId);
        if (!$item || stock_item_is_service($item)) {
            continue;
        }
        $newQty = round((float) $qty, 2);
        $sys = (float) $item['qty_on_hand'];
        db_exec(
            'INSERT INTO stock_count_lines (count_id, item_id, system_qty, counted_qty) VALUES (?,?,?,?)',
            'iidd',
            [$countId, $itemId, $sys, $newQty]
        );
        $diff = $newQty - $sys;
        if (abs($diff) > 0.0001) {
            stock_move($itemId, 'adjust', $diff, (float) $item['buy_price'], null, 'Stock count');
        }
    }
    return ['ok' => true, 'id' => (int) $countId];
}

function stock_complete_sale(array $input): array
{
    $lines = $input['lines'] ?? [];
    $ids = [];
    foreach ($lines as $line) {
        $rawId = (int) ($line['stock_item_id'] ?? 0);
        $ids[] = $rawId > 0 ? stock_resolve_local_item_id($rawId) : 0;
    }
    $stockMap = stock_items_by_ids($ids);
    $clean = [];
    $sub = 0.0;
    $lineIdx = 0;
    foreach ($lines as $line) {
        $sid = (int) ($ids[$lineIdx] ?? 0);
        $lineIdx++;
        $qty = round((float) ($line['qty'] ?? 0), 2);
        $price = round((float) ($line['price'] ?? 0), 2);
        if ($sid < 1 || $qty <= 0) {
            continue;
        }
        $item = $stockMap[$sid] ?? null;
        if (!$item) {
            // Last chance: exact name at this location (stale till cache / other-branch id).
            $byName = stock_find_at_write_branch('', trim((string) ($line['name'] ?? '')));
            if ($byName) {
                $sid = (int) ($byName['id'] ?? 0);
                $item = $byName;
            }
        }
        if (!$item) {
            return ['ok' => false, 'error' => 'A product on the list is missing from this location. Add it under Stock for this branch first.'];
        }
        if (!stock_item_is_service($item) && $qty - (float) $item['qty_on_hand'] > 0.0001) {
            return ['ok' => false, 'error' => $item['name'] . ' has only ' . rtrim(rtrim(number_format((float) $item['qty_on_hand'], 2, '.', ''), '0'), '.') . ' left.'];
        }
        $taxed = !empty($line['taxed']);
        $clean[] = [
            'stock_item_id' => $sid,
            'item_name' => (string) $item['name'],
            'description' => (string) $item['description'],
            'qty' => $qty,
            'unit' => (string) $item['unit'],
            'rate' => $price,
            'taxed' => $taxed ? 1 : 0,
        ];
        $sub += round($qty * $price, 2);
    }
    if (!$clean) {
        return ['ok' => false, 'error' => 'Add a product to sell.'];
    }
    $discount = round((float) ($input['discount'] ?? 0), 2);
    if ($discount < 0) {
        $discount = 0;
    }
    if ($discount > $sub) {
        $discount = $sub;
    }
    if ($discount > 0 && $sub > 0) {
        $factor = ($sub - $discount) / $sub;
        foreach ($clean as &$row) {
            $row['rate'] = round((float) $row['rate'] * $factor, 2);
        }
        unset($row);
    }
    $anyTaxed = false;
    foreach ($clean as $row) {
        if (!empty($row['taxed'])) {
            $anyTaxed = true;
        }
    }
    $name = trim((string) ($input['customer'] ?? ''));
    $partyId = (int) ($input['party_id'] ?? 0);
    if ($partyId < 1) {
        $partyId = stock_find_or_create_party($name !== '' ? $name : 'Walk-in', 'customer');
    }
    $method = stock_payment_key((string) ($input['method'] ?? 'cash'));
    $vatRate = $anyTaxed ? company_tax_rate() : 0.0;
    $branchId = stock_write_branch_id();
    $stampSig = function_exists('company_signature_path') && company_signature_path() !== '';
    $grand = doc_total($clean, $vatRate);
    if (!empty($input['pay_all'])) {
        $paid = $grand;
    } else {
        $paid = round((float) ($input['paid'] ?? 0), 2);
        if ($paid < 0) {
            $paid = 0.0;
        }
    }
    $give = min($paid, $grand);
    $balance = max(0, round($grand - $give, 2));
    $noteBits = ['Sale'];
    if ($discount > 0) {
        $noteBits[] = 'Discount ' . money($discount);
    }
    if ($balance > 0.009) {
        $noteBits[] = $give > 0.009 ? 'Part payment' : 'Unpaid';
        $noteBits[] = 'Balance ' . money($balance) . ' on Debtors';
    } else {
        $noteBits[] = 'Paid in full';
    }
    // Land cash on the open till day / posted sale date - not always calendar today.
    $saleDate = function_exists('desk_money_date')
        ? desk_money_date(isset($input['date']) ? (string) $input['date'] : null, true)
        : today();
    // Till sales are receipts (paid + balance), never invoices.
    // Use the Receipts design + thermal width from Settings (58mm / 80mm).
    $saleTpl = function_exists('doc_template_default_for_kind')
        ? doc_template_default_for_kind('receipt')
        : '';
    $receiptId = create_document([
        'kind' => 'receipt',
        'party_id' => $partyId,
        'date' => $saleDate,
        'due_date' => $balance > 0.009 ? $saleDate : null,
        'vat_rate' => $vatRate,
        'notes' => implode('. ', $noteBits) . '.',
        'payment_method' => $method,
        'allocated_amount' => $give,
        'related_id' => null,
        'items' => $clean,
        'branch_id' => $branchId,
        'add_signature' => $stampSig ? 1 : 0,
        'doc_template' => $saleTpl,
    ]);
    // Always reduce on-hand qty for till sales (create_document also tries; this is the guarantee).
    stock_apply_till_sale((int) $receiptId, $clean, $branchId);
    if (function_exists('stock_notify_admin_staff_sale')) {
        stock_notify_admin_staff_sale((int) $receiptId, $grand, $give, $balance, $partyId);
    }
    return [
        'ok' => true,
        'invoice_id' => 0,
        'receipt_id' => $receiptId,
        'print_id' => $receiptId,
        'balance' => $balance,
        'paid' => $give,
        'total' => $grand,
    ];
}

function stock_complete_purchase(array $input): array
{
    $lines = $input['lines'] ?? [];
    $clean = [];
    foreach ($lines as $line) {
        $qty = round((float) ($line['qty'] ?? 0), 2);
        $price = round((float) ($line['price'] ?? 0), 2);
        if ($qty <= 0) {
            continue;
        }
        $sid = stock_ensure_item_id($line, $price);
        if ($sid < 1) {
            continue;
        }
        $item = stock_item($sid);
        if (!$item) {
            return ['ok' => false, 'error' => 'A product on the list is missing.'];
        }
        if (stock_item_is_service($item)) {
            continue;
        }
        $clean[] = [
            'stock_item_id' => $sid,
            'item_name' => (string) $item['name'],
            'description' => (string) $item['description'],
            'qty' => $qty,
            'unit' => (string) $item['unit'],
            'rate' => $price,
            'taxed' => !empty($line['taxed']) ? 1 : 0,
        ];
        db_exec('UPDATE stock_items SET buy_price = ? WHERE id = ? AND company_id = ?', 'dii', [$price, $sid, current_company_id()]);
    }
    if (!$clean) {
        return ['ok' => false, 'error' => 'Add a product to buy.'];
    }
    $name = trim((string) ($input['supplier'] ?? ''));
    $partyId = (int) ($input['party_id'] ?? 0);
    if ($partyId < 1) {
        $partyId = stock_find_or_create_party($name !== '' ? $name : 'Supplier', 'supplier');
    }
    $anyTaxed = false;
    foreach ($clean as $row) {
        if (!empty($row['taxed'])) {
            $anyTaxed = true;
        }
    }
    $paid = round((float) ($input['paid'] ?? 0), 2);
    $method = stock_payment_key((string) ($input['method'] ?? 'cash'));
    $expenseId = create_document([
        'kind' => 'expense',
        'party_id' => $partyId,
        'date' => today(),
        'vat_rate' => $anyTaxed ? company_tax_rate() : 0.0,
        'expense_category' => 'Stock',
        'payment_method' => $method,
        'notes' => 'Stock purchase',
        // Leave open; clear only what was paid - unpaid remainder stays a creditor bill.
        'leave_unpaid' => true,
        'items' => $clean,
        'branch_id' => stock_write_branch_id(),
    ]);
    $exp = load_document($expenseId);
    $grand = (float) ($exp['totals']['total'] ?? 0);
    $paymentId = 0;
    if ($paid > 0) {
        $give = min($paid, $grand);
        $paymentId = record_document_payment(
            $expenseId,
            $give,
            $method,
            '',
            today(),
            $paid + 0.009 < $grand ? 'Part payment on stock purchase' : 'Stock purchase paid'
        );
    }
    return ['ok' => true, 'expense_id' => $expenseId, 'receipt_id' => 0, 'payment_id' => $paymentId, 'balance' => max(0, round($grand - min($paid, $grand), 2))];
}

function stock_payment_key(string $raw): string
{
    $raw = trim($raw);
    $methods = payment_methods();
    if (isset($methods[$raw])) {
        return $raw;
    }
    foreach ($methods as $key => $label) {
        if (strcasecmp($label, $raw) === 0) {
            return $key;
        }
    }
    return 'cash';
}

function stock_qty_label(float $n): string
{
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.') ?: '0';
}

/**
 * Find a product at the write location by SKU (preferred) then exact name.
 */
function stock_find_at_write_branch(string $sku = '', string $name = ''): ?array
{
    $cid = current_company_id();
    $home = stock_write_branch_id();
    $branchCol = stock_items_branch_ready();
    $sku = trim($sku);
    $name = trim($name);
    if ($sku !== '') {
        $found = $branchCol
            ? db_one(
                'SELECT * FROM stock_items WHERE company_id = ? AND branch_id = ? AND sku = ? ORDER BY active DESC, id ASC LIMIT 1',
                'iis',
                [$cid, $home, $sku]
            )
            : db_one(
                'SELECT * FROM stock_items WHERE company_id = ? AND sku = ? ORDER BY active DESC, id ASC LIMIT 1',
                'is',
                [$cid, $sku]
            );
        if ($found) {
            $out = stock_overlay_qty([$found], $home, true);
            return $out[0] ?? $found;
        }
    }
    if ($name !== '') {
        $found = $branchCol
            ? db_one(
                'SELECT * FROM stock_items WHERE company_id = ? AND branch_id = ? AND LOWER(name) = LOWER(?) ORDER BY active DESC, id ASC LIMIT 1',
                'iis',
                [$cid, $home, $name]
            )
            : db_one(
                'SELECT * FROM stock_items WHERE company_id = ? AND LOWER(name) = LOWER(?) ORDER BY active DESC, id ASC LIMIT 1',
                'is',
                [$cid, $name]
            );
        if ($found) {
            $out = stock_overlay_qty([$found], $home, true);
            return $out[0] ?? $found;
        }
    }
    return null;
}

/**
 * Map a product id onto the row that belongs to this till/location.
 * Prevents sales from touching another branch's clone (or failing silently).
 */
function stock_resolve_local_item_id(int $sid): int
{
    if ($sid < 1) {
        return 0;
    }
    $got = stock_item($sid, true);
    if (!$got) {
        return 0;
    }
    if (!stock_items_branch_ready() || !function_exists('company_branches_enabled') || !company_branches_enabled()) {
        return $sid;
    }
    $home = stock_write_branch_id();
    if ((int) ($got['branch_id'] ?? 0) === $home) {
        return $sid;
    }
    $twin = stock_find_at_write_branch((string) ($got['sku'] ?? ''), (string) ($got['name'] ?? ''));
    return $twin ? (int) ($twin['id'] ?? 0) : 0;
}

function stock_ensure_item_id(array $line, float $price): int
{
    $sid = (int) ($line['stock_item_id'] ?? 0);
    if ($sid > 0) {
        $local = stock_resolve_local_item_id($sid);
        if ($local > 0) {
            return $local;
        }
    }
    $name = trim((string) ($line['name'] ?? $line['item_name'] ?? ''));
    $sku = trim((string) ($line['sku'] ?? ''));
    if ($name === '' && $sku === '') {
        return 0;
    }
    $found = stock_find_at_write_branch($sku, $name);
    if ($found) {
        return (int) ($found['id'] ?? 0);
    }
    // Do not invent a second product when a same-name row exists under another
    // letter-case / spacing - find_at_write_branch already covered this location.
    if ($name === '') {
        return 0;
    }
    $saved = stock_save_item([
        'name' => $name,
        'sku' => $sku,
        'description' => (string) ($line['description'] ?? ''),
        'unit' => (string) ($line['unit'] ?? 'pc'),
        'buy_price' => $price,
        'sell_price' => $price,
        'qty_on_hand' => 0,
        'taxed' => !empty($line['taxed']) ? 1 : 0,
    ]);
    if (!empty($saved['ok'])) {
        return (int) $saved['id'];
    }
    // Race / unique name: re-read the row that won.
    $again = stock_find_at_write_branch($sku, $name);
    return $again ? (int) ($again['id'] ?? 0) : 0;
}

function stock_last_print_id(): int
{
    $cid = current_company_id();
    $sid = (int) ($_SESSION['stock_last_print'] ?? 0);
    if ($sid > 0) {
        $ok = db_one('SELECT id FROM documents WHERE id = ? AND company_id = ? AND status = \'issued\'', 'ii', [$sid, $cid]);
        if ($ok) {
            return $sid;
        }
    }
    $extra = '';
    $types = 'i';
    $params = [$cid];
    if (function_exists('desk_branch_sql')) {
        [$extra, $bTypes, $bArgs] = desk_branch_sql('branch_id');
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    // Prefer standalone till sale receipts (no parent invoice).
    $sale = db_one(
        "SELECT id FROM documents WHERE company_id = ? AND kind = 'receipt' AND status = 'issued'
            AND COALESCE(related_id, 0) = 0" . $extra . ' ORDER BY id DESC LIMIT 1',
        $types,
        $params
    );
    if ($sale) {
        return (int) $sale['id'];
    }
    $inv = db_one(
        "SELECT id FROM documents WHERE company_id = ? AND kind = 'invoice' AND status = 'issued'" . $extra . ' ORDER BY id DESC LIMIT 1',
        $types,
        $params
    );
    if (!$inv) {
        return 0;
    }
    $rec = db_one(
        "SELECT id FROM documents WHERE company_id = ? AND kind = 'receipt' AND related_id = ? AND status = 'issued' ORDER BY id DESC LIMIT 1",
        'ii',
        [$cid, (int) $inv['id']]
    );
    return $rec ? (int) $rec['id'] : (int) $inv['id'];
}

function stock_page_key(string $key): int
{
    return max(1, (int) ($_GET[$key] ?? 1));
}

function stock_q(): string
{
    return trim((string) ($_GET['q'] ?? ''));
}

function stock_pager(string $base, int $page, int $pages, string $pageKey = 'p'): void
{
    if ($pages <= 1) {
        return;
    }
    $q = stock_q();
    $mk = static function (int $n) use ($base, $pageKey, $q): string {
        $sep = str_contains($base, '?') ? '&' : '?';
        $url = $base . $sep . $pageKey . '=' . $n;
        if ($q !== '') {
            $url .= '&q=' . rawurlencode($q);
        }
        foreach (['range', 'from', 'to', 'branch'] as $k) {
            $v = trim((string) ($_GET[$k] ?? ''));
            if ($v !== '' && !str_contains($url, $k . '=')) {
                $url .= '&' . $k . '=' . rawurlencode($v);
            }
        }
        return $url;
    };
    ?>
  <p class="stock-pager">
    <?php if ($page > 1): ?>
      <a class="btn ghost sm" href="<?= h(url($mk($page - 1))) ?>">Previous</a>
    <?php endif; ?>
    <span>Page <?= (int) $page ?> of <?= (int) $pages ?></span>
    <?php if ($page < $pages): ?>
      <a class="btn sm" href="<?= h(url($mk($page + 1))) ?>">Next page</a>
    <?php endif; ?>
  </p>
    <?php
}

function stock_search_bar(string $script, array $hidden = [], string $placeholder = 'Search'): void
{
    ?>
  <form class="stock-search" method="get" action="<?= h(url($script)) ?>">
    <?php foreach ($hidden as $k => $v): ?>
      <input type="hidden" name="<?= h((string) $k) ?>" value="<?= h((string) $v) ?>">
    <?php endforeach; ?>
    <input type="search" name="q" value="<?= h(stock_q()) ?>" placeholder="<?= h($placeholder) ?>" autocomplete="off">
    <button class="btn ghost sm" type="submit"><?= icon('eye', 14) ?>Search</button>
  </form>
    <?php
}

function stock_slice(array $rows, int $page, int $per = 20): array
{
    $total = count($rows);
    $pages = max(1, (int) ceil($total / $per));
    $page = min(max(1, $page), $pages);
    return [
        'rows' => array_slice($rows, ($page - 1) * $per, $per),
        'page' => $page,
        'pages' => $pages,
        'total' => $total,
        'from' => $total ? (($page - 1) * $per) + 1 : 0,
    ];
}

function stock_filter_items(array $items, string $q): array
{
    $q = mb_strtolower(trim($q));
    if ($q === '') {
        return $items;
    }
    return array_values(array_filter($items, static function (array $row) use ($q): bool {
        $hay = mb_strtolower(($row['name'] ?? '') . ' ' . ($row['sku'] ?? '') . ' ' . ($row['description'] ?? ''));
        return str_contains($hay, $q);
    }));
}

function stock_search_docs(string $kind, string $q, int $page, int $per = 20, ?string $date = null, ?string $category = null, ?string $dateTo = null): array
{
    $cid = current_company_id();
    if ($kind === 'sales') {
        // Till sales are standalone receipts; keep legacy Sale invoices in this list only.
        $where = "d.company_id = ? AND (
            (d.kind = 'receipt' AND COALESCE(d.related_id, 0) = 0)
            OR (d.kind = 'invoice' AND (d.notes LIKE 'Sale' OR d.notes LIKE 'Sale.%' OR d.notes LIKE 'Sale %'))
        )";
        $types = 'i';
        $params = [$cid];
    } else {
        $where = 'd.company_id = ? AND d.kind = ?';
        $types = 'is';
        $params = [$cid, $kind];
    }
    if ($date) {
        if ($dateTo) {
            $where .= ' AND d.date >= ? AND d.date <= ?';
            $types .= 'ss';
            $params[] = $date;
            $params[] = $dateTo;
        } else {
            $where .= ' AND d.date = ?';
            $types .= 's';
            $params[] = $date;
        }
    }
    if ($category !== null && $category !== '') {
        $where .= ' AND d.expense_category = ?';
        $types .= 's';
        $params[] = $category;
    } elseif ($kind === 'expense') {
        // Operating expenses only - stock purchases stay on Creditors / inventory.
        $where .= " AND LOWER(TRIM(COALESCE(d.expense_category, ''))) NOT IN ('stock', 'stock purchase', 'purchases', 'personal creditor')";
    }
    if (function_exists('desk_branch_sql')) {
        [$bSql, $bTypes, $bArgs] = desk_branch_sql('d.branch_id');
        $where .= $bSql;
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where .= ' AND (d.number LIKE ? OR IFNULL(p.name,\'\') LIKE ? OR EXISTS (SELECT 1 FROM document_items i WHERE i.document_id = d.id AND (i.item_name LIKE ? OR i.description LIKE ?)))';
        $types .= 'ssss';
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
        $params[] = $like;
    }
    $join = ' FROM documents d LEFT JOIN parties p ON p.id = d.party_id WHERE ' . $where;
    $count = db_one('SELECT COUNT(*) AS n' . $join, $types, $params);
    $total = (int) ($count['n'] ?? 0);
    $pages = max(1, (int) ceil($total / max(1, $per)));
    $page = min(max(1, $page), $pages);
    $off = ($page - 1) * $per;
    $rows = db_all(
        'SELECT d.*, p.name AS party_name' . $join . ' ORDER BY d.id DESC LIMIT ' . (int) $per . ' OFFSET ' . (int) $off,
        $types,
        $params
    );
    if (function_exists('attach_document_totals')) {
        $rows = attach_document_totals($rows);
    }
    return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total, 'from' => $total ? $off + 1 : 0];
}

function stock_performance_range(string $from, string $to): array
{
    $cid = current_company_id();
    $types = 'iss';
    $params = [$cid, $from, $to];
    $bSql = '';
    if (function_exists('desk_branch_sql')) {
        [$bSql, $bTypes, $bArgs] = desk_branch_sql('d.branch_id');
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    $docs = db_all(
        "SELECT d.id, d.date, d.kind, d.vat_rate, d.currency, d.expense_category, d.related_id, d.allocated_amount,
                (SELECT COALESCE(SUM(ROUND(qty * rate, 2)), 0) FROM document_items i WHERE i.document_id = d.id) AS net,
                (SELECT COALESCE(SUM(CASE WHEN taxed = 1 THEN ROUND(qty * rate, 2) ELSE 0 END), 0) FROM document_items i WHERE i.document_id = d.id) AS taxed_net
         FROM documents d
         WHERE d.company_id = ? AND d.status = 'issued' AND d.kind IN ('invoice','expense','receipt') AND d.date >= ? AND d.date <= ?" . $bSql,
        $types,
        $params
    );
    $cogsRows = db_all(
        "SELECT d.id, d.date, d.currency,
                COALESCE(SUM(ROUND(i.qty * COALESCE(s.buy_price, 0), 2)), 0) AS cogs
         FROM documents d
         JOIN document_items i ON i.document_id = d.id
         LEFT JOIN stock_items s ON s.id = i.stock_item_id AND s.company_id = d.company_id
         WHERE d.company_id = ? AND d.status = 'issued' AND (
                d.kind = 'invoice' OR (d.kind = 'receipt' AND COALESCE(d.related_id, 0) = 0)
              )
           AND d.date >= ? AND d.date <= ? AND i.stock_item_id IS NOT NULL AND i.stock_item_id > 0
           AND COALESCE(s.is_service, 0) = 0" . $bSql . "
         GROUP BY d.id, d.date, d.currency",
        $types,
        $params
    );
    $by = [];
    $base = default_currency();
    foreach ($docs as $d) {
        $day = (string) $d['date'];
        if (!isset($by[$day])) {
            $by[$day] = stock_blank_totals();
        }
        $net = convert_money((float) $d['net'], doc_currency($d), $base);
        $vat = convert_money(round((float) $d['taxed_net'] * (float) $d['vat_rate'], 2), doc_currency($d), $base);
        if ($d['kind'] === 'invoice') {
            $by[$day]['income'] += $net;
            $by[$day]['tax'] += $vat;
        } elseif ($d['kind'] === 'receipt') {
            if ((int) ($d['related_id'] ?? 0) > 0) {
                continue;
            }
            $received = (float) ($d['allocated_amount'] ?? 0);
            if ($received <= 0) {
                $received = (float) $d['net'];
            }
            $by[$day]['income'] += convert_money($received, doc_currency($d), $base);
            if ($received > 0 && (float) $d['net'] > 0.009) {
                $share = min(1, $received / (float) $d['net']);
                $by[$day]['tax'] += $vat * $share;
            } elseif ($received > 0) {
                $by[$day]['tax'] += $vat;
            }
        } elseif ($d['kind'] === 'expense' && stock_is_operating_expense($d)) {
            $by[$day]['expense'] += $net;
            $by[$day]['tax'] -= $vat;
        }
        // Stock purchases are inventory / creditors - they do not hit day expense or net.
    }
    foreach ($cogsRows as $d) {
        $day = (string) $d['date'];
        if (!isset($by[$day])) {
            $by[$day] = stock_blank_totals();
        }
        $by[$day]['cogs'] += convert_money((float) $d['cogs'], doc_currency($d), $base);
    }
    ksort($by);
    foreach ($by as $day => $row) {
        $by[$day] = stock_finish_totals($row);
    }
    return $by;
}

function stock_month_roll(array $byDay): array
{
    $out = [];
    foreach ($byDay as $day => $row) {
        $m = substr((string) $day, 0, 7);
        if (!isset($out[$m])) {
            $out[$m] = stock_blank_totals();
        }
        $out[$m]['income'] += $row['income'];
        $out[$m]['cogs'] += $row['cogs'] ?? 0;
        $out[$m]['expense'] += $row['expense'];
        $out[$m]['tax'] += $row['tax'];
    }
    ksort($out);
    foreach ($out as $m => $row) {
        $out[$m] = stock_finish_totals($row);
    }
    return $out;
}

function stock_day_dashboard(string $from, string $to): array
{
    $byDay = stock_performance_range($from, $to);
    $totals = stock_range_totals($from, $to);
    $months = stock_month_roll($byDay);
    $days = [];
    $start = strtotime($from);
    $end = strtotime($to);
    $span = ($start && $end) ? (int) round(($end - $start) / 86400) : 0;
    // Fill every day in the range (up to ~4 months) so line charts look continuous.
    if ($start && $end && $span >= 0 && $span <= 120) {
        for ($t = $start; $t <= $end; $t += 86400) {
            $d = date('Y-m-d', $t);
            $days[$d] = $byDay[$d] ?? stock_finish_totals(stock_blank_totals());
        }
    } else {
        $days = $byDay;
    }
    $q = stock_q();
    $showProfit = !function_exists('user_can_see_profit') || user_can_see_profit();
    $sales = stock_search_docs('sales', $q, stock_page_key('sp'), 20, $from, null, $to);
    $spend = stock_search_docs('expense', $q, stock_page_key('ep'), 20, $from, null, $to);
    $sold = function_exists('document_sold_lines') ? document_sold_lines($from, $to) : [];
    return [
        'from' => $from,
        'to' => $to,
        'totals' => $totals,
        'days' => $days,
        'months' => $months,
        'sales' => $sales,
        'spend' => $spend,
        'sold' => $sold,
        'show_profit' => $showProfit,
        'float' => stock_float_vs_expenses($from, $to, (float) $totals['expense']),
    ];
}

function stock_float_vs_expenses(string $from, string $to, float $expense): array
{
    $cid = current_company_id();
    $types = 'iss';
    $params = [$cid, $from, $to];
    $extra = '';
    if (function_exists('db_has_column') && db_has_column(db(), 'stock_days', 'branch_id') && function_exists('desk_branch_sql')) {
        [$extra, $bTypes, $bArgs] = desk_branch_sql('branch_id');
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    $rows = db_all(
        'SELECT day_date, open_cash, close_cash, closed_at FROM stock_days WHERE company_id = ? AND day_date >= ? AND day_date <= ?' . $extra . ' ORDER BY day_date',
        $types,
        $params
    );
    $open = 0.0;
    foreach ($rows as $row) {
        $open += (float) ($row['open_cash'] ?? 0);
    }
    $open = round($open, 2);
    $expense = round($expense, 2);
    $applied = round(min($open, $expense), 2);
    return [
        'days' => $rows,
        'opened_n' => count($rows),
        'open_cash' => $open,
        'expense' => $expense,
        'applied' => $applied,
        'left' => round(max(0, $open - $expense), 2),
        'short' => round(max(0, $expense - $open), 2),
    ];
}

function desk_handle_day_post(): string
{
    $action = post('action');
    if ($action === 'open_day') {
        $dayDate = null;
        if (is_desk_admin() && array_key_exists('open_day_date', $_POST)) {
            $dayDate = (string) post('open_day_date');
        }
        $opened = stock_day_open(money_parse(post('open_cash')), $dayDate);
        if (empty($opened['ok'])) {
            return (string) ($opened['error'] ?? 'Could not open the day.');
        }
        $openedOn = (string) ($opened['day_date'] ?? today());
        $label = function_exists('format_date') ? format_date($openedOn) : $openedOn;
        flash($openedOn === today()
            ? 'Day opened. You can sell now.'
            : ('Day opened for ' . $label . '. Close that day when the till is done, then open today.'));
        redirect('sale.php');
    }
    if ($action === 'close_day') {
        $closed = stock_day_close(money_parse(post('close_cash')), post('notes'));
        if (empty($closed['ok'])) {
            return (string) ($closed['error'] ?? 'Could not close the day.');
        }
        $t = $closed['totals'];
        flash('Day closed. Income ' . money($t['income']) . ' · Profit ' . money($t['profit']) . ' · Net ' . money($t['net']) . ' · Tax ' . money($t['tax']));
        redirect(desk_day_url());
    }
    return '';
}

function render_sale_day_panel(string $error = ''): void
{
    if (!desk_uses_till_day()) {
        return;
    }
    $openDay = stock_current_open_day();
    $todayDay = stock_today();
    $dayOpen = $openDay !== null;
    $canBackdate = is_desk_admin();
    $openDayDate = $openDay ? (string) $openDay['day_date'] : '';
    $openDayLabel = $openDayDate !== ''
        ? (function_exists('format_date') ? format_date($openDayDate) : $openDayDate)
        : '';
    ?>
<?php if ($error): ?><p class="flash flash-err" style="margin:0 0 16px"><?= icon('alert', 16) ?><?= h($error) ?></p><?php endif; ?>
<div class="card cdash-day-panel" style="margin:0 0 16px">
  <div class="card-head"><h2><?= icon('clock', 16) ?><?= $dayOpen ? 'Close day' : 'Open day' ?></h2></div>
  <div class="pad-form">
    <?php if (!$dayOpen): ?>
      <form method="post" class="day-open-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="open_day">
        <?php if ($canBackdate): ?>
          <label for="open_day_date">Day date</label>
          <input id="open_day_date" name="open_day_date" type="date" value="<?= h(today()) ?>" max="<?= h(today()) ?>" min="<?= h(date('Y-m-d', strtotime('-90 days'))) ?>" required>
          <p class="hint" style="margin:6px 0 10px">Admins can backdate up to 90 days if a till day was missed. Close that day before opening today.</p>
        <?php endif; ?>
        <label for="open_cash">Opening cash</label>
        <input id="open_cash" name="open_cash" inputmode="decimal" required>
        <div class="actions" style="margin-top:12px"><button class="btn" type="submit"><?= icon('check') ?>Open day</button></div>
      </form>
      <?php if ($todayDay && $todayDay['closed_at'] !== null): ?>
        <p class="cdash-day-note" style="margin-top:12px">Today already closed at <?= h(money((float) ($todayDay['close_cash'] ?? 0))) ?></p>
      <?php endif; ?>
    <?php else: ?>
      <p class="cdash-day-note">
        Opened <?= $openDayDate !== today() ? 'for ' . h($openDayLabel) . ' · ' : '' ?>at <?= h(money((float) $openDay['open_cash'])) ?>
        <?php if ($openDayDate !== today()): ?>
          <span class="pill warn">Backdated</span>
        <?php endif; ?>
      </p>
      <?php
      $dayFloat = stock_float_vs_expenses($openDayDate, $openDayDate, (float) (stock_day_totals($openDayDate)['expense'] ?? 0));
      if (($dayFloat['applied'] ?? 0) > 0.009 || ($dayFloat['open_cash'] ?? 0) > 0.009):
      ?>
        <p class="cdash-day-note">Float <?= h(money((float) $dayFloat['open_cash'])) ?> · left <?= h(money((float) $dayFloat['left'])) ?></p>
      <?php endif; ?>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="close_day">
        <label for="close_cash">Closing cash</label>
        <input id="close_cash" name="close_cash" inputmode="decimal" required>
        <label for="notes">Note</label>
        <input id="notes" name="notes">
        <div class="actions" style="margin-top:12px"><button class="btn" type="submit"><?= icon('check') ?>Close day<?= $openDayDate !== today() ? ' · ' . h($openDayLabel) : '' ?></button></div>
      </form>
    <?php endif; ?>
  </div>
</div>
    <?php
}

function desk_day_json_exit(): void
{
    $period = period_range();
    $from = $period['from'] !== '' ? $period['from'] : today();
    $to = $period['to'] !== '' ? $period['to'] : today();
    $dash = stock_day_dashboard($from, $to);
    $show = !empty($dash['show_profit']);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => true,
        'from' => $from,
        'to' => $to,
        'label' => format_date($from) . ($from === $to ? '' : ' - ' . format_date($to)),
        'totals' => $dash['totals'],
        'float' => $dash['float'] ?? [],
        'show_profit' => $show,
        'currency' => default_currency(),
        'money' => [
            'income' => money($dash['totals']['income']),
            'expense' => money($dash['totals']['expense']),
            'cogs' => money($dash['totals']['cogs']),
            'profit' => money($dash['totals']['profit']),
            'net' => money($dash['totals']['net']),
            'tax' => money($dash['totals']['tax']),
        ],
        'charts' => [
            'days' => [
                'labels' => array_map(static fn ($d) => date('j M', strtotime((string) $d)), array_keys($dash['days'])),
                'income' => array_column(array_values($dash['days']), 'income'),
                'expense' => array_column(array_values($dash['days']), 'expense'),
                'profit' => $show ? array_column(array_values($dash['days']), 'profit') : [],
                'net' => $show ? array_column(array_values($dash['days']), 'net') : [],
            ],
            'months' => [
                'labels' => array_keys($dash['months']),
                'income' => array_column(array_values($dash['months']), 'income'),
                'expense' => array_column(array_values($dash['months']), 'expense'),
                'profit' => $show ? array_column(array_values($dash['months']), 'profit') : [],
                'net' => $show ? array_column(array_values($dash['months']), 'net') : [],
            ],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
    exit;
}

function render_desk_day_float_note(array $float): void
{
    if (($float['opened_n'] ?? 0) < 1 && ($float['open_cash'] ?? 0) < 0.009) {
        echo '<p class="hint" style="margin:0 0 16px">No opening cash is recorded for this period. Open the day with the till amount so expenses can be cleared from that float.</p>';
        return;
    }
    $open = money((float) $float['open_cash']);
    $applied = money((float) $float['applied']);
    $left = money((float) $float['left']);
    $exp = money((float) $float['expense']);
    $n = (int) ($float['opened_n'] ?? 0);
    $daysLabel = $n === 1 ? 'the day' : ($n . ' days');
    echo '<p class="hint" style="margin:0 0 16px">Opened ' . h($daysLabel) . ' with <strong>' . h($open) . '</strong>. That float cleared <strong>' . h($applied) . '</strong> of expenses (' . h($exp) . ').';
    if ((float) ($float['short'] ?? 0) > 0.009) {
        echo ' Remaining expenses <strong>' . h(money((float) $float['short'])) . '</strong> need collections from sales.';
    } else {
        echo ' Opening cash left after expenses: <strong>' . h($left) . '</strong>.';
    }
    echo '</p>';
}

function render_stock_payment_select(string $name, bool $disabled = false, string $selected = 'cash'): void
{
    $selected = stock_payment_key($selected);
    ?>
    <select id="<?= h($name) ?>" name="<?= h($name) ?>" <?= $disabled ? 'disabled' : '' ?>>
      <?php foreach (payment_methods() as $k => $label): ?>
        <option value="<?= h($k) ?>" <?= $selected === $k ? 'selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <?php
}

function render_stock_docs_table(array $page, string $base, string $pageKey, string $empty): void
{
    $rows = $page['rows'];
    $n = (int) ($page['from'] ?? 1);
    if (!$rows): ?>
      <p class="empty"><?= h($empty) ?></p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="grid"<?= $n > 1 ? ' style="counter-reset: grid-row ' . ($n - 1) . '"' : '' ?>>
          <thead>
            <tr>
              <th>Number</th>
              <th>Name</th>
              <th>Date</th>
              <th class="right">Amount</th>
              <th class="right">Paid</th>
              <th class="right">Balance</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($rows as $doc): ?>
              <tr>
                <td class="mono"><a href="<?= h(url('document_view.php?id=' . (int) $doc['id'])) ?>"><?= h($doc['number']) ?></a></td>
                <td><?= h((string) ($doc['party_name'] ?? '')) ?></td>
                <td class="date-cell"><?= h(format_date($doc['date'])) ?></td>
                <td class="right mono"><?= h(money((float) ($doc['totals']['total'] ?? 0), doc_currency($doc))) ?></td>
                <td class="right mono"><?= h(money((float) ($doc['paid'] ?? 0), doc_currency($doc))) ?></td>
                <td class="right mono"><?= h(money((float) ($doc['balance'] ?? 0), doc_currency($doc))) ?></td>
                <td><span class="pill"><?= h(invoice_status_label($doc)) ?></span></td>
                <td class="row-actions"><?php render_doc_actions($doc); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php stock_pager($base, (int) $page['page'], (int) $page['pages'], $pageKey); ?>
    <?php endif;
}

function render_stock_sold_table(array $rows): void
{
    if (!$rows): ?>
      <p class="empty">No products or services sold in this period.</p>
    <?php return; endif; ?>
    <div class="table-scroll">
      <table class="grid">
        <thead>
          <tr>
            <th>Item</th>
            <th>Kind</th>
            <th class="right">Qty</th>
            <th class="right">Amount</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($rows as $row):
              $kind = (string) ($row['kind'] ?? 'other');
              $label = $kind === 'service' ? 'Service' : ($kind === 'product' ? 'Product' : 'Other');
              ?>
            <tr>
              <td><?= h((string) ($row['name'] ?? '')) ?></td>
              <td><?= h($label) ?></td>
              <td class="right mono"><?= h(function_exists('format_qty') ? format_qty($row['qty'] ?? 0) : (string) ($row['qty'] ?? 0)) ?></td>
              <td class="right mono"><?= h(money((float) ($row['amount'] ?? 0))) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}

/**
 * Stock in / stock out for a date range, aggregated per item.
 * Out rows include sell price, quantity, and profit (sold - cost).
 *
 * @return array{in: list<array<string, mixed>>, out: list<array<string, mixed>>, show_profit: bool}
 */
function stock_movements_summary(string $from, string $to): array
{
    $cid = current_company_id();
    $showProfit = !function_exists('user_can_see_profit') || user_can_see_profit();
    $empty = ['in' => [], 'out' => [], 'show_profit' => $showProfit];
    if ($cid < 1) {
        return $empty;
    }
    $types = 'iss';
    $params = [$cid, $from, $to];
    $bSql = '';
    $moveHasBranch = function_exists('db_has_column') && db_has_column(db(), 'stock_moves', 'branch_id');
    if ($moveHasBranch && function_exists('desk_branch_sql')) {
        [$bSql, $bTypes, $bArgs] = desk_branch_sql('m.branch_id');
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    try {
        $rows = db_all(
            "SELECT m.id, m.item_id, m.kind, m.qty, m.unit_cost, m.document_id, m.note, m.created_at,
                    s.name AS item_name, s.sku, s.buy_price, s.sell_price, s.unit,
                    COALESCE(d.date, DATE(m.created_at)) AS move_date,
                    d.currency AS doc_currency,
                    (
                      SELECT i.rate FROM document_items i
                      WHERE i.document_id = m.document_id AND i.stock_item_id = m.item_id
                      ORDER BY i.id ASC LIMIT 1
                    ) AS sell_rate
             FROM stock_moves m
             INNER JOIN stock_items s ON s.id = m.item_id AND s.company_id = m.company_id
             LEFT JOIN documents d ON d.id = m.document_id AND d.company_id = m.company_id
             WHERE m.company_id = ?
               AND COALESCE(d.date, DATE(m.created_at)) >= ?
               AND COALESCE(d.date, DATE(m.created_at)) <= ?" . $bSql . "
             ORDER BY move_date DESC, m.id DESC",
            $types,
            $params
        );
    } catch (Throwable $e) {
        error_log('stock_movements_summary: ' . $e->getMessage());
        return $empty;
    }
    $base = default_currency();
    $inBy = [];
    $outBy = [];
    foreach ($rows as $row) {
        $itemId = (int) ($row['item_id'] ?? 0);
        if ($itemId < 1) {
            continue;
        }
        $qtySigned = (float) ($row['qty'] ?? 0);
        $kind = (string) ($row['kind'] ?? '');
        $isOut = in_array($kind, ['sale', 'out'], true) || ($kind === 'adjust' && $qtySigned < 0);
        $isIn = in_array($kind, ['in'], true) || ($kind === 'adjust' && $qtySigned > 0);
        if (!$isIn && !$isOut) {
            // Unknown kinds: treat by sign.
            $isOut = $qtySigned < 0;
            $isIn = $qtySigned > 0;
        }
        $qty = abs($qtySigned);
        if ($qty < 0.0001) {
            continue;
        }
        $unitCost = (float) ($row['unit_cost'] ?? 0);
        $itemBuy = (float) ($row['buy_price'] ?? 0);
        $fromCur = function_exists('normalize_currency')
            ? normalize_currency((string) ($row['doc_currency'] ?? ''), $base)
            : (string) ($row['doc_currency'] ?? $base);
        $costLine = $qty * $unitCost;
        if ($unitCost > 0.0001 && function_exists('convert_money') && ($row['doc_currency'] ?? '') !== '') {
            $costLine = convert_money($costLine, $fromCur, $base);
            $unitCost = $qty > 0 ? round($costLine / $qty, 4) : $unitCost;
        } elseif ($unitCost <= 0.0001 && $itemBuy > 0.0001) {
            // Imports / opening qty sometimes leave unit_cost at 0 while buying price is on the item.
            $unitCost = $itemBuy;
            $costLine = $qty * $unitCost;
        }
        $name = (string) ($row['item_name'] ?? 'Item');
        $sku = (string) ($row['sku'] ?? '');
        $unit = (string) ($row['unit'] ?? 'pc');
        if ($isIn) {
            if (!isset($inBy[$itemId])) {
                $inBy[$itemId] = [
                    'item_id' => $itemId,
                    'name' => $name,
                    'sku' => $sku,
                    'unit' => $unit,
                    'qty' => 0.0,
                    'cost_total' => 0.0,
                ];
            }
            $inBy[$itemId]['qty'] += $qty;
            $inBy[$itemId]['cost_total'] += $costLine;
            continue;
        }
        if ($isOut) {
            $sellUnit = (float) ($row['sell_rate'] ?? 0);
            if ($sellUnit <= 0.0001) {
                $sellUnit = (float) ($row['sell_price'] ?? 0);
            }
            $soldLine = $qty * $sellUnit;
            if (function_exists('convert_money') && ($row['doc_currency'] ?? '') !== '') {
                $soldLine = convert_money($soldLine, $fromCur, $base);
                $sellUnit = $qty > 0 ? round($soldLine / $qty, 4) : $sellUnit;
            }
            if (!isset($outBy[$itemId])) {
                $outBy[$itemId] = [
                    'item_id' => $itemId,
                    'name' => $name,
                    'sku' => $sku,
                    'unit' => $unit,
                    'qty' => 0.0,
                    'sold_total' => 0.0,
                    'cost_total' => 0.0,
                ];
            }
            $outBy[$itemId]['qty'] += $qty;
            $outBy[$itemId]['sold_total'] += $soldLine;
            $outBy[$itemId]['cost_total'] += $costLine;
        }
    }
    $in = [];
    foreach ($inBy as $row) {
        $q = (float) $row['qty'];
        $cost = round((float) $row['cost_total'], 2);
        $in[] = [
            'item_id' => (int) $row['item_id'],
            'name' => (string) $row['name'],
            'sku' => (string) $row['sku'],
            'unit' => (string) $row['unit'],
            'qty' => round($q, 2),
            'unit_price' => $q > 0.0001 ? round($cost / $q, 2) : 0.0,
            'total' => $cost,
        ];
    }
    usort($in, static fn ($a, $b) => $b['total'] <=> $a['total']);
    $out = [];
    foreach ($outBy as $row) {
        $q = (float) $row['qty'];
        $sold = round((float) $row['sold_total'], 2);
        $cost = round((float) $row['cost_total'], 2);
        $out[] = [
            'item_id' => (int) $row['item_id'],
            'name' => (string) $row['name'],
            'sku' => (string) $row['sku'],
            'unit' => (string) $row['unit'],
            'qty' => round($q, 2),
            'sell_price' => $q > 0.0001 ? round($sold / $q, 2) : 0.0,
            'sold_total' => $sold,
            'cost_total' => $cost,
            'profit' => round($sold - $cost, 2),
            'remaining' => 0.0,
        ];
    }
    // Remaining stock = current stock at hand (same On hand figure as the Items table).
    $outIds = array_values(array_unique(array_map(static fn ($r) => (int) ($r['item_id'] ?? 0), $out)));
    $outIds = array_values(array_filter($outIds, static fn ($id) => $id > 0));
    if ($outIds) {
        $inList = implode(',', array_fill(0, count($outIds), '?'));
        try {
            $handRows = db_all(
                "SELECT id, qty_on_hand, COALESCE(is_service, 0) AS is_service
                 FROM stock_items
                 WHERE company_id = ? AND id IN ({$inList})",
                'i' . str_repeat('i', count($outIds)),
                array_merge([$cid], $outIds)
            );
            if (function_exists('stock_attach_branch_qty')) {
                $handRows = stock_attach_branch_qty($handRows);
            }
            $handMap = [];
            foreach ($handRows as $hand) {
                $handMap[(int) ($hand['id'] ?? 0)] = round((float) ($hand['qty_on_hand'] ?? 0), 2);
            }
            foreach ($out as &$outRow) {
                $outRow['remaining'] = $handMap[(int) ($outRow['item_id'] ?? 0)] ?? 0.0;
            }
            unset($outRow);
        } catch (Throwable $e) {
            error_log('stock_movements_summary remaining: ' . $e->getMessage());
        }
    }
    usort($out, static fn ($a, $b) => $b['profit'] <=> $a['profit']);
    return ['in' => $in, 'out' => $out, 'show_profit' => $showProfit];
}

function render_stock_movements_tab(array $summary): void
{
    $in = $summary['in'] ?? [];
    $out = $summary['out'] ?? [];
    $showProfit = !empty($summary['show_profit']);
    $inQty = 0.0;
    $inTotal = 0.0;
    foreach ($in as $row) {
        $inQty += (float) ($row['qty'] ?? 0);
        $inTotal += (float) ($row['total'] ?? 0);
    }
    $outQty = 0.0;
    $outSold = 0.0;
    $outProfit = 0.0;
    $outRemaining = 0.0;
    foreach ($out as $row) {
        $outQty += (float) ($row['qty'] ?? 0);
        $outSold += (float) ($row['sold_total'] ?? 0);
        $outProfit += (float) ($row['profit'] ?? 0);
        $outRemaining += (float) ($row['remaining'] ?? 0);
    }
    $outQtyLabel = function_exists('format_qty') ? format_qty($outQty) : (string) $outQty;
    $outRemainingLabel = function_exists('format_qty')
        ? format_qty($outRemaining)
        : (function_exists('stock_qty_label') ? stock_qty_label($outRemaining) : (string) $outRemaining);
    $outProfitCls = $outProfit < -0.009 ? 'neg' : ($outProfit > 0.009 ? 'pos' : '');
    ?>
<div class="stats stock-stats">
  <div class="card stat"><?= icon('plus', 20) ?><span>Stock in</span><strong><?= h(function_exists('format_qty') ? format_qty($inQty) : (string) $inQty) ?></strong></div>
  <div class="card stat"><?= icon('expense', 20) ?><span>In value</span><strong><?= h(money($inTotal)) ?></strong></div>
  <div class="card stat"><?= icon('cart', 20) ?><span>Stock out</span><strong><?= h(function_exists('format_qty') ? format_qty($outQty) : (string) $outQty) ?></strong></div>
  <?php if ($showProfit): ?>
  <div class="card stat"><?= icon('reports', 20) ?><span>Profit on out</span><strong class="<?= $outProfit < -0.009 ? 'neg' : ($outProfit > 0.009 ? 'pos' : '') ?>"><?= h(money($outProfit)) ?></strong></div>
  <?php else: ?>
  <div class="card stat"><?= icon('invoice', 20) ?><span>Sold value</span><strong><?= h(money($outSold)) ?></strong></div>
  <?php endif; ?>
</div>

<div class="stock-movement-tables">
  <div class="card">
    <div class="card-head"><h2><?= icon('plus', 16) ?>Stock in</h2></div>
    <?php if (!$in): ?>
      <p class="empty">No stock in for this period. Purchases and opening qty land here.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="grid">
          <thead>
            <tr>
              <th>Item</th>
              <th class="right">Qty</th>
              <th class="right">Unit price</th>
              <th class="right">Total</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($in as $row): ?>
              <tr>
                <td>
                  <?= h((string) ($row['name'] ?? '')) ?>
                  <?php if (($row['sku'] ?? '') !== ''): ?><div class="muted mono" style="font-size:12px"><?= h((string) $row['sku']) ?></div><?php endif; ?>
                </td>
                <td class="right mono"><?= h(function_exists('format_qty_with_unit') ? format_qty_with_unit($row['qty'] ?? 0, $row['unit'] ?? null) : (function_exists('format_qty') ? format_qty($row['qty'] ?? 0) : (string) ($row['qty'] ?? 0))) ?></td>
                <td class="right mono"><?= h(money((float) ($row['unit_price'] ?? 0))) ?></td>
                <td class="right mono"><?= h(money((float) ($row['total'] ?? 0))) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= icon('cart', 16) ?>Stock out</h2></div>
    <?php if (!$out): ?>
      <p class="empty">No stock out for this period. Till sales and invoices that reduce stock show here.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="grid">
          <thead>
            <tr>
              <th>Item</th>
              <th class="right">Qty</th>
              <th class="right">Price sold</th>
              <th class="right">Sold</th>
              <?php if ($showProfit): ?><th class="right">Profit</th><?php endif; ?>
              <th class="right">Remaining stock</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($out as $row):
                $profit = (float) ($row['profit'] ?? 0);
                $profitCls = $profit < -0.009 ? 'neg' : ($profit > 0.009 ? 'pos' : '');
                $remaining = (float) ($row['remaining'] ?? 0);
                $remainingLabel = function_exists('format_qty_with_unit')
                    ? format_qty_with_unit($remaining, $row['unit'] ?? null)
                    : (function_exists('format_qty') ? format_qty($remaining) : (function_exists('stock_qty_label') ? stock_qty_label($remaining) : (string) $remaining));
                ?>
              <tr>
                <td>
                  <?= h((string) ($row['name'] ?? '')) ?>
                  <?php if (($row['sku'] ?? '') !== ''): ?><div class="muted mono" style="font-size:12px"><?= h((string) $row['sku']) ?></div><?php endif; ?>
                </td>
                <td class="right mono"><?= h(function_exists('format_qty_with_unit') ? format_qty_with_unit($row['qty'] ?? 0, $row['unit'] ?? null) : (function_exists('format_qty') ? format_qty($row['qty'] ?? 0) : (string) ($row['qty'] ?? 0))) ?></td>
                <td class="right mono"><?= h(money((float) ($row['sell_price'] ?? 0))) ?></td>
                <td class="right mono"><?= h(money((float) ($row['sold_total'] ?? 0))) ?></td>
                <?php if ($showProfit): ?>
                  <td class="right mono<?= $profitCls !== '' ? ' ' . h($profitCls) : '' ?>"><?= h(money($profit)) ?></td>
                <?php endif; ?>
                <td class="right mono"><?= h($remainingLabel) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr>
              <th>Total</th>
              <th class="right mono"><?= h($outQtyLabel) ?></th>
              <th class="right"></th>
              <th class="right mono"><?= h(money($outSold)) ?></th>
              <?php if ($showProfit): ?>
                <th class="right mono<?= $outProfitCls !== '' ? ' ' . h($outProfitCls) : '' ?>"><?= h(money($outProfit)) ?></th>
              <?php endif; ?>
              <th class="right mono"><?= h($outRemainingLabel) ?></th>
            </tr>
          </tfoot>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
    <?php
}

/**
 * Daily units + ticket counts for POS stock reports (invoices + standalone receipts).
 *
 * @return array<string, array{units: float, tickets: int, revenue: float}>
 */
function stock_sold_daily(string $from, string $to): array
{
    $cid = current_company_id();
    if ($cid < 1) {
        return [];
    }
    $types = 'iss';
    $params = [$cid, $from, $to];
    $bSql = '';
    if (function_exists('desk_branch_sql')) {
        [$bSql, $bTypes, $bArgs] = desk_branch_sql('d.branch_id');
        $types .= $bTypes;
        $params = array_merge($params, $bArgs);
    }
    $base = default_currency();
    $by = [];
    try {
        $rows = db_all(
            "SELECT d.date, d.id, d.currency,
                    COALESCE(SUM(i.qty), 0) AS units,
                    COALESCE(SUM(ROUND(i.qty * i.rate, 2)), 0) AS revenue
             FROM documents d
             JOIN document_items i ON i.document_id = d.id
             WHERE d.company_id = ? AND d.status = 'issued'
               AND (d.kind = 'invoice' OR (d.kind = 'receipt' AND COALESCE(d.related_id, 0) = 0))
               AND d.date >= ? AND d.date <= ?" . $bSql . "
             GROUP BY d.date, d.id, d.currency",
            $types,
            $params
        );
    } catch (Throwable $e) {
        error_log('stock_sold_daily: ' . $e->getMessage());
        return [];
    }
    foreach ($rows as $row) {
        $day = (string) $row['date'];
        if (!isset($by[$day])) {
            $by[$day] = ['units' => 0.0, 'tickets' => 0, 'revenue' => 0.0];
        }
        $by[$day]['units'] += (float) ($row['units'] ?? 0);
        $by[$day]['tickets'] += 1;
        $fromCur = function_exists('normalize_currency')
            ? normalize_currency((string) ($row['currency'] ?? ''), $base)
            : (string) ($row['currency'] ?? $base);
        $rev = (float) ($row['revenue'] ?? 0);
        $by[$day]['revenue'] += function_exists('convert_money') ? convert_money($rev, $fromCur, $base) : $rev;
    }
    ksort($by);
    return $by;
}

/**
 * POS-style stock analytics payload for charts + KPI cards.
 *
 * @return array<string, mixed>
 */
function stock_reports_analytics(string $from, string $to): array
{
    $dash = stock_day_dashboard($from, $to);
    $sold = $dash['sold'] ?? [];
    $days = $dash['days'] ?? [];
    $months = $dash['months'] ?? [];
    $totals = $dash['totals'] ?? stock_finish_totals(stock_blank_totals());
    $showProfit = !empty($dash['show_profit']);
    $dailySold = stock_sold_daily($from, $to);
    $stats = stock_stats();
    $low = stock_low_items();

    $dayLabels = [];
    $dayIncome = [];
    $dayExpense = [];
    $dayUnits = [];
    $dayTickets = [];
    $dayProfit = [];
    $dayNet = [];
    foreach ($days as $date => $row) {
        $dayLabels[] = format_date((string) $date);
        $dayIncome[] = round((float) ($row['income'] ?? 0), 2);
        $dayExpense[] = round((float) ($row['expense'] ?? 0), 2);
        $dayProfit[] = round((float) ($row['profit'] ?? 0), 2);
        $dayNet[] = round((float) ($row['net'] ?? 0), 2);
        $hit = $dailySold[(string) $date] ?? ['units' => 0.0, 'tickets' => 0];
        $dayUnits[] = round((float) $hit['units'], 2);
        $dayTickets[] = (int) $hit['tickets'];
    }

    $monthLabels = [];
    $monthIncome = [];
    $monthExpense = [];
    $monthProfit = [];
    $monthNet = [];
    foreach ($months as $m => $row) {
        $monthLabels[] = (string) $m;
        $monthIncome[] = round((float) ($row['income'] ?? 0), 2);
        $monthExpense[] = round((float) ($row['expense'] ?? 0), 2);
        $monthProfit[] = round((float) ($row['profit'] ?? 0), 2);
        $monthNet[] = round((float) ($row['net'] ?? 0), 2);
    }

    $topRev = array_slice($sold, 0, 10);
    $byQty = $sold;
    usort($byQty, static fn ($a, $b) => ((float) ($b['qty'] ?? 0)) <=> ((float) ($a['qty'] ?? 0)));
    $topQty = array_slice($byQty, 0, 10);

    $mix = ['product' => 0.0, 'service' => 0.0, 'other' => 0.0];
    $unitsTotal = 0.0;
    foreach ($sold as $row) {
        $kind = (string) ($row['kind'] ?? 'other');
        if (!isset($mix[$kind])) {
            $kind = 'other';
        }
        $mix[$kind] += (float) ($row['amount'] ?? 0);
        $unitsTotal += (float) ($row['qty'] ?? 0);
    }

    $weekdayNames = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    $weekday = array_fill(0, 7, 0.0);
    $weekdayTickets = array_fill(0, 7, 0);
    foreach ($days as $date => $row) {
        $ts = strtotime((string) $date);
        if (!$ts) {
            continue;
        }
        $idx = ((int) date('N', $ts)) - 1;
        $weekday[$idx] += (float) ($row['income'] ?? 0);
        $weekdayTickets[$idx] += (int) (($dailySold[(string) $date] ?? [])['tickets'] ?? 0);
    }

    $tickets = array_sum(array_map(static fn ($d) => (int) ($d['tickets'] ?? 0), $dailySold));
    $revenue = (float) ($totals['income'] ?? 0);
    $cogs = (float) ($totals['cogs'] ?? 0);
    $expenseTotal = (float) ($totals['expense'] ?? 0);
    $grossProfit = (float) ($totals['profit'] ?? round($revenue - $cogs, 2));
    $netProfit = (float) ($totals['net'] ?? round($grossProfit - $expenseTotal, 2));
    $avgTicket = $tickets > 0 ? round($revenue / $tickets, 2) : 0.0;
    $margin = $revenue > 0.009 ? round((($revenue - $cogs) / $revenue) * 100, 1) : 0.0;

    // Slow movers: goods on hand with zero sales in the period.
    $soldIds = [];
    foreach ($sold as $row) {
        // document_sold_lines keys by name; recover stock ids via name match below.
    }
    $activeGoods = array_values(array_filter(
        stock_items(false),
        static fn ($r) => (int) ($r['is_service'] ?? 0) === 0 && (float) ($r['qty_on_hand'] ?? 0) > 0.009
    ));
    $soldNames = [];
    foreach ($sold as $row) {
        if (($row['kind'] ?? '') === 'product') {
            $soldNames[mb_strtolower(trim((string) ($row['name'] ?? '')))] = true;
        }
    }
    $slow = [];
    foreach ($activeGoods as $item) {
        $key = mb_strtolower(trim((string) ($item['name'] ?? '')));
        if ($key !== '' && empty($soldNames[$key])) {
            $slow[] = [
                'name' => (string) $item['name'],
                'qty' => (float) $item['qty_on_hand'],
                'sell' => (float) $item['sell_price'],
                'value' => round((float) $item['qty_on_hand'] * (float) $item['sell_price'], 2),
            ];
        }
        if (count($slow) >= 12) {
            break;
        }
    }

    $brand = branding();
    return [
        'from' => $from,
        'to' => $to,
        'currency' => default_currency(),
        'color' => (string) ($brand['brand_color'] ?? '#1E4EFF'),
        'show_profit' => $showProfit,
        'kpis' => [
            'revenue' => round($revenue, 2),
            'units' => round($unitsTotal, 2),
            'tickets' => (int) $tickets,
            'avg_ticket' => $avgTicket,
            'profit' => round($grossProfit, 2),
            'expenses' => round($expenseTotal, 2),
            'net_profit' => round($netProfit, 2),
            'cogs' => round($cogs, 2),
            'margin_pct' => $margin,
            'skus' => count($sold),
            'low' => (int) ($stats['low'] ?? count($low)),
            'stock_cost' => round((float) ($stats['cost'] ?? 0), 2),
            'stock_sell' => round((float) ($stats['sell'] ?? 0), 2),
        ],
        'days' => [
            'labels' => $dayLabels,
            'income' => $dayIncome,
            'expense' => $dayExpense,
            'profit' => $dayProfit,
            'net' => $dayNet,
            'units' => $dayUnits,
            'tickets' => $dayTickets,
        ],
        'months' => [
            'labels' => $monthLabels,
            'income' => $monthIncome,
            'expense' => $monthExpense,
            'profit' => $monthProfit,
            'net' => $monthNet,
        ],
        'top_revenue' => [
            'labels' => array_map(static fn ($r) => (string) ($r['name'] ?? ''), $topRev),
            'values' => array_map(static fn ($r) => round((float) ($r['amount'] ?? 0), 2), $topRev),
            'qty' => array_map(static fn ($r) => round((float) ($r['qty'] ?? 0), 2), $topRev),
        ],
        'top_qty' => [
            'labels' => array_map(static fn ($r) => (string) ($r['name'] ?? ''), $topQty),
            'values' => array_map(static fn ($r) => round((float) ($r['qty'] ?? 0), 2), $topQty),
            'amount' => array_map(static fn ($r) => round((float) ($r['amount'] ?? 0), 2), $topQty),
        ],
        'mix' => [
            'labels' => ['Products', 'Services', 'Other'],
            'values' => [
                round($mix['product'], 2),
                round($mix['service'], 2),
                round($mix['other'], 2),
            ],
        ],
        'weekday' => [
            'labels' => $weekdayNames,
            'income' => array_map(static fn ($v) => round((float) $v, 2), $weekday),
            'tickets' => $weekdayTickets,
        ],
        'sold' => $sold,
        'slow' => $slow,
        'low_items' => array_slice(array_map(static function ($r) {
            return [
                'name' => (string) ($r['name'] ?? ''),
                'qty' => (float) ($r['qty_on_hand'] ?? 0),
                'reorder' => (float) ($r['reorder_level'] ?? 0),
            ];
        }, $low), 0, 12),
    ];
}

function render_stock_reports_tab(array $analytics): void
{
    $k = $analytics['kpis'] ?? [];
    $showProfit = !empty($analytics['show_profit']);
    $sold = $analytics['sold'] ?? [];
    $slow = $analytics['slow'] ?? [];
    $lowItems = $analytics['low_items'] ?? [];
    ?>
<div class="stats stock-stats stock-report-kpis">
  <div class="card stat"><?= icon('invoice', 20) ?><span>Sales</span><strong><?= h(money((float) ($k['revenue'] ?? 0))) ?></strong></div>
  <div class="card stat"><?= icon('cart', 20) ?><span>Tickets</span><strong><?= (int) ($k['tickets'] ?? 0) ?></strong></div>
  <div class="card stat"><?= icon('package', 20) ?><span>Units sold</span><strong><?= h(function_exists('format_qty') ? format_qty($k['units'] ?? 0) : (string) ($k['units'] ?? 0)) ?></strong></div>
  <?php if ($showProfit): ?>
  <div class="card stat"><?= icon('reports', 20) ?><span>Profit</span><strong><?= h(money((float) ($k['profit'] ?? 0))) ?></strong></div>
  <div class="card stat"><?= icon('bank', 20) ?><span>Net profit</span><strong><?= h(money((float) ($k['net_profit'] ?? 0))) ?></strong></div>
  <div class="card stat"><?= icon('expense', 20) ?><span>COGS</span><strong><?= h(money((float) ($k['cogs'] ?? 0))) ?></strong></div>
  <?php else: ?>
  <div class="card stat"><?= icon('bank', 20) ?><span>Avg ticket</span><strong><?= h(money((float) ($k['avg_ticket'] ?? 0))) ?></strong></div>
  <?php endif; ?>
  <div class="card stat"><?= icon('wallet', 20) ?><span>Expenses</span><strong><?= h(money((float) ($k['expenses'] ?? 0))) ?></strong></div>
  <div class="card stat"><?= icon('alert', 20) ?><span>Low stock</span><strong><?= (int) ($k['low'] ?? 0) ?></strong></div>
</div>

<div class="chart-grid stock-report-charts<?= $showProfit ? '' : ' equal' ?>">
  <?php if ($showProfit): ?>
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('reports', 16) ?>Profit</h2></div>
    <div class="chart-frame"><canvas id="chart-stock-profit" aria-label="Gross and net profit chart"></canvas></div>
  </div>
  <?php endif; ?>
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('wallet', 16) ?>Expenses</h2></div>
    <div class="chart-frame"><canvas id="chart-stock-expenses" aria-label="Expenses chart"></canvas></div>
  </div>
</div>

<div class="chart-grid stock-report-charts">
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('reports', 16) ?>Daily sales</h2></div>
    <div class="chart-frame"><canvas id="chart-stock-daily" aria-label="Daily sales chart"></canvas></div>
  </div>
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('package', 16) ?>Units sold / day</h2></div>
    <div class="chart-frame"><canvas id="chart-stock-units" aria-label="Daily units chart"></canvas></div>
  </div>
</div>

<div class="chart-grid equal stock-report-charts">
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('cart', 16) ?>Top products by sales</h2></div>
    <div class="chart-frame chart-frame-tall"><canvas id="chart-stock-top-rev" aria-label="Top products by revenue"></canvas></div>
  </div>
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('package', 16) ?>Top products by qty</h2></div>
    <div class="chart-frame chart-frame-tall"><canvas id="chart-stock-top-qty" aria-label="Top products by quantity"></canvas></div>
  </div>
</div>

<div class="chart-grid equal stock-report-charts">
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('calendar', 16) ?>Weekday performance</h2></div>
    <div class="chart-frame"><canvas id="chart-stock-weekday" aria-label="Weekday performance chart"></canvas></div>
  </div>
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('reports', 16) ?>Product vs service mix</h2></div>
    <div class="chart-frame"><canvas id="chart-stock-mix" aria-label="Sales mix chart"></canvas></div>
  </div>
</div>

<div class="chart-grid stock-report-charts">
  <div class="card chart-box">
    <div class="card-head"><h2><?= icon('reports', 16) ?>Monthly trend</h2></div>
    <div class="chart-frame"><canvas id="chart-stock-months-rep" aria-label="Monthly trend chart"></canvas></div>
  </div>
  <div class="card chart-box stock-inv-card">
    <div class="card-head"><h2><?= icon('package', 16) ?>Inventory snapshot</h2></div>
    <div class="stock-inv-grid">
      <div><span>Stock at cost</span><strong><?= h(money((float) ($k['stock_cost'] ?? 0))) ?></strong></div>
      <div><span>Stock at sell</span><strong><?= h(money((float) ($k['stock_sell'] ?? 0))) ?></strong></div>
      <div><span>Low-stock items</span><strong><?= (int) ($k['low'] ?? 0) ?></strong></div>
      <div><span>SKUs with sales</span><strong><?= (int) ($k['skus'] ?? 0) ?></strong></div>
    </div>
    <?php if ($lowItems): ?>
      <div class="table-scroll stock-inv-table">
        <table class="grid">
          <thead><tr><th>Low stock</th><th class="right">On hand</th><th class="right">Reorder</th></tr></thead>
          <tbody>
            <?php foreach ($lowItems as $row): ?>
              <tr>
                <td><?= h((string) ($row['name'] ?? '')) ?></td>
                <td class="right mono"><?= h(function_exists('format_qty') ? format_qty($row['qty'] ?? 0) : (string) ($row['qty'] ?? 0)) ?></td>
                <td class="right mono"><?= h(function_exists('format_qty') ? format_qty($row['reorder'] ?? 0) : (string) ($row['reorder'] ?? 0)) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="empty" style="padding:8px 18px 18px">No low-stock items right now.</p>
    <?php endif; ?>
  </div>
</div>

<div class="desk-grid stock-split stock-report-tables">
  <div class="card">
    <div class="card-head"><h2><?= icon('package', 16) ?>Sold in period</h2></div>
    <?php render_stock_sold_table($sold); ?>
  </div>
  <div class="card">
    <div class="card-head"><h2><?= icon('clock', 16) ?>Slow movers (on hand, no sales)</h2></div>
    <?php if (!$slow): ?>
      <p class="empty">No slow movers in this period - stocked goods all had sales, or shelves are empty.</p>
    <?php else: ?>
      <div class="table-scroll">
        <table class="grid">
          <thead><tr><th>Item</th><th class="right">On hand</th><th class="right">At sell</th></tr></thead>
          <tbody>
            <?php foreach ($slow as $row): ?>
              <tr>
                <td><?= h((string) ($row['name'] ?? '')) ?></td>
                <td class="right mono"><?= h(function_exists('format_qty') ? format_qty($row['qty'] ?? 0) : (string) ($row['qty'] ?? 0)) ?></td>
                <td class="right mono"><?= h(money((float) ($row['value'] ?? 0))) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>
    <?php
}


