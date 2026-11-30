<?php
require_once './config/config.php';
require_once './config/function.php';

/* ---------------- AUTH CHECK ---------------- */
if (!isset($_SESSION['admin_id']) || (int)$_SESSION['admin_id'] <= 0) {
    header('Location: login.php');
    exit;
}

$settings = getSettings($pdo);
$siteName = $settings['username'] ?? 'Mrs Mill@';

/* ---------------- MENU FILTER ---------------- */
$menus = [];
try {
    $menus = $pdo->query(
        "SELECT menu_code, menu_name, start_at, end_at FROM menus ORDER BY id DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $menus = [];
}

$selectedMenu = null;
$requested    = trim((string)($_GET['menu'] ?? ''));
foreach ($menus as $m) {
    if ($m['menu_code'] === $requested) {
        $selectedMenu = $m;
        break;
    }
}
$menuCode = $selectedMenu['menu_code'] ?? '';

/* ---------------- BRANCH FILTER ---------------- */
$branches = [];
try {
    $branches = $pdo->query(
        "SELECT id, branch_name FROM settings_branches ORDER BY branch_name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $branches = [];
}

$selectedBranch  = null;
$requestedBranch = (int)($_GET['branch'] ?? 0);
foreach ($branches as $br) {
    if ((int)$br['id'] === $requestedBranch) {
        $selectedBranch = $br;
        break;
    }
}
$branchId = (int)($selectedBranch['id'] ?? 0);

/* Branch of an order (needs aliases: o = orders, c = customers)
   - Pickup           : the pickup branch
   - Apartment        : the apartment's branch
   - Individual house : branch_id from the order / customer address_json,
                        else the branch chosen on the address request */
function orderBranchSql(): string
{
    return <<<'SQL'
(CASE
    WHEN o.delivery_mode = 'pickup' THEN o.pickup_branch_id
    WHEN o.address_type = 'individual_house' THEN COALESCE(
        NULLIF(CASE WHEN JSON_VALID(o.address_json)
               THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.branch_id')) AS UNSIGNED) END, 0),
        NULLIF(CASE WHEN JSON_VALID(c.address_json)
               THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(c.address_json, '$.branch_id')) AS UNSIGNED) END, 0),
        (SELECT r.created_branch_id FROM customer_address_requests r
          WHERE r.created_customer_id = c.id AND r.created_branch_id > 0
          ORDER BY r.id DESC LIMIT 1)
    )
    ELSE (SELECT a.branch_id FROM apartments a
           WHERE a.id = CASE WHEN JSON_VALID(o.address_json)
                        THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.apartment_id')) AS UNSIGNED) END
           LIMIT 1)
END)
SQL;
}

/* Orders that contain items of the selected menu.
   Orders saved without a menu_code are matched by the menu's date window. */
$statsWhere  = [];
$statsParams = [];
if ($selectedMenu !== null) {
    $like = addcslashes($menuCode, '%_\\');
    $statsWhere[] = "(o.products_json LIKE ?
                      OR ((o.products_json NOT LIKE ? OR o.products_json LIKE ?)
                          AND o.created_at BETWEEN ? AND ?))";
    array_push(
        $statsParams,
        '%"menu_code":"' . $like . '"%',
        '%"menu_code":"%',
        '%"menu_code":""%',
        $selectedMenu['start_at'],
        $selectedMenu['end_at']
    );
}
if ($branchId > 0) {
    $statsWhere[]  = orderBranchSql() . " = CAST(? AS UNSIGNED)";
    $statsParams[] = $branchId;
}

if ($selectedMenu !== null && $branchId > 0) $statsLabel = 'This menu & branch';
elseif ($selectedMenu !== null)              $statsLabel = 'This menu';
elseif ($branchId > 0)                       $statsLabel = 'This branch';
else                                         $statsLabel = 'All time';

/* ---------------- STATS ---------------- */
$stats = [
    'total'    => 0,
    'paid'     => 0,
    'unpaid'   => 0,
    'today'    => 0,
    'revenue'  => 0,
];

try {
    $st = $pdo->prepare(
        "SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN o.payment_status = 'paid' THEN 1 ELSE 0 END) AS paid,
            SUM(CASE WHEN o.payment_status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid,
            SUM(CASE WHEN DATE(o.created_at) = CURDATE() THEN 1 ELSE 0 END) AS today,
            SUM(CASE WHEN o.payment_status = 'paid' THEN o.total_amount ELSE 0 END) AS revenue
         FROM orders o
         LEFT JOIN customers c ON c.customer_id = o.customer_id"
         . ($statsWhere ? ' WHERE ' . implode(' AND ', $statsWhere) : '')
    );
    $st->execute($statsParams);
    $s = $st->fetch();

    if ($s) {
        $stats['total']   = (int)$s['total'];
        $stats['paid']    = (int)$s['paid'];
        $stats['unpaid']  = (int)$s['unpaid'];
        $stats['today']   = (int)$s['today'];
        $stats['revenue'] = (float)$s['revenue'];
    }
} catch (PDOException $e) {
}

/* AJAX: stat cards for the chosen menu / branch */
if (($_GET['action'] ?? '') === 'stats') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => true,
        'data'    => [
            'total'   => $stats['total'],
            'paid'    => $stats['paid'],
            'unpaid'  => $stats['unpaid'],
            'today'   => $stats['today'],
            'revenue' => number_format($stats['revenue'], 2),
            'label'   => $statsLabel,
        ],
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php include './includes/head.php'; ?>

    <style>
        /* ===== (unchanged styles — same as before) ===== */
        .or-page {
            padding: 30px 32px 40px;
        }

        .or-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 25px;
            flex-wrap: wrap;
        }

        .or-title h1 {
            font-family: "Playfair Display", serif;
            font-size: 29px;
            font-weight: 700;
            color: #302923;
            margin: 0 0 5px;
        }

        .or-title p {
            margin: 0;
            color: #817a71;
            font-size: 13px;
        }

        .or-bulk {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            background: linear-gradient(135deg, #fff5f5 0%, #fbe8e9 100%);
            border: 1.5px solid #f1c8cc;
            border-radius: 14px;
            margin-bottom: 16px;
            flex-wrap: wrap;
            transform: translateY(-10px);
            opacity: 0;
            max-height: 0;
            overflow: hidden;
            transition: .22s ease;
        }

        .or-bulk.show {
            transform: translateY(0);
            opacity: 1;
            max-height: 200px;
        }

        .or-bulk-count {
            font-size: 12.5px;
            font-weight: 800;
            color: #b51f2c;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .or-bulk-count i {
            font-size: 14px;
        }

        .or-bulk-spacer {
            flex: 1;
        }

        .or-bulk-btn {
            height: 34px;
            padding: 0 14px;
            border-radius: 9px;
            border: 1.5px solid #e4ddd3;
            background: #fff;
            color: #6f675f;
            font-family: "DM Sans", sans-serif;
            font-size: 11px;
            font-weight: 800;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: .15s ease;
            white-space: nowrap;
        }

        .or-bulk-btn:hover {
            background: #faf7f0;
            color: #302923;
        }

        .or-bulk-btn.primary {
            background: #b51f2c;
            color: #fff;
            border-color: #b51f2c;
        }

        .or-bulk-btn.primary:hover {
            background: #8e1722;
            color: #fff;
        }

        .or-bulk-btn i {
            font-size: 12px;
        }

        .or-stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 14px;
            margin-bottom: 22px;
        }

        .or-stat {
            background: #fff;
            border: 1.5px solid #ece5da;
            border-radius: 16px;
            padding: 16px 18px;
            transition: .25s ease;
        }

        .or-stat:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 26px rgba(48, 41, 35, .08);
        }

        .or-stat-label {
            font-size: 10.5px;
            font-weight: 700;
            color: #948c82;
            letter-spacing: .5px;
            text-transform: uppercase;
            margin-bottom: 6px;
        }

        .or-stat-value {
            font-family: "Playfair Display", serif;
            font-size: 24px;
            font-weight: 700;
            color: #302923;
            line-height: 1;
        }

        .or-stat-sub {
            font-size: 10.5px;
            color: #948c82;
            margin-top: 6px;
        }

        .or-stat.red .or-stat-value {
            color: #b51f2c;
        }

        .or-stat.green .or-stat-value {
            color: #2e7d32;
        }

        .or-filters {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 18px;
            flex-wrap: wrap;
        }

        /* Menu dropdown */
        .sd-wrap {
            position: relative;
            width: 290px;
        }

        .sd-toggle {
            width: 100%;
            height: 42px;
            border: 1.5px solid #ece5da;
            background: #fffdf9;
            border-radius: 12px;
            padding: 0 40px 0 42px;
            font-family: "DM Sans", sans-serif;
            font-size: 12px;
            font-weight: 700;
            color: #292521;
            text-align: left;
            cursor: pointer;
            outline: none;
            transition: .2s ease;
            display: flex;
            align-items: center;
            position: relative;
        }

        .sd-toggle:hover {
            border-color: #d98a91;
        }

        .sd-wrap.open .sd-toggle {
            border-color: #b51f2c;
            background: #fff;
            box-shadow: 0 0 0 4px rgba(181, 31, 44, .08);
        }

        .sd-toggle .label {
            min-width: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .sd-toggle>i {
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            color: #b0a79c;
            pointer-events: none;
        }

        .sd-toggle>i.lead {
            left: 14px;
            font-size: 15px;
        }

        .sd-toggle>i.caret {
            right: 14px;
            font-size: 12px;
            transition: transform .2s;
        }

        .sd-wrap.open .sd-toggle>i.caret {
            transform: translateY(-50%) rotate(180deg);
        }

        .sd-menu {
            position: absolute;
            top: calc(100% + 6px);
            left: 0;
            right: 0;
            background: #fff;
            border: 1.5px solid #ece5da;
            border-radius: 14px;
            box-shadow: 0 20px 40px rgba(48, 41, 35, .14);
            z-index: 30;
            opacity: 0;
            visibility: hidden;
            transform: translateY(-6px);
            transition: .18s ease;
            overflow: hidden;
        }

        .sd-wrap.open .sd-menu {
            opacity: 1;
            visibility: visible;
            transform: translateY(0);
        }

        .sd-search {
            position: relative;
            padding: 10px;
            border-bottom: 1px solid #f0ebe4;
            background: #fdfaf4;
        }

        .sd-search input {
            width: 100%;
            height: 38px;
            border: 1.5px solid #ece5da;
            background: #fff;
            border-radius: 9px;
            padding: 0 12px 0 34px;
            font-family: "DM Sans", sans-serif;
            font-size: 12.5px;
            color: #292521;
            outline: none;
        }

        .sd-search input:focus {
            border-color: #d98a91;
        }

        .sd-search>i {
            position: absolute;
            left: 22px;
            top: 50%;
            transform: translateY(-50%);
            color: #b0a79c;
            font-size: 13px;
            pointer-events: none;
        }

        .sd-list {
            max-height: 280px;
            overflow-y: auto;
            padding: 6px;
        }

        .sd-option {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 12px;
            border-radius: 9px;
            font-size: 12.5px;
            color: #4e4841;
            text-decoration: none;
            transition: .12s ease;
        }

        .sd-option:hover {
            background: #fbe8e9;
            color: #b51f2c;
        }

        .sd-option.selected {
            background: #b51f2c;
            color: #fff;
        }

        .sd-option>i {
            color: #b0a79c;
            font-size: 14px;
            flex-shrink: 0;
        }

        .sd-option .name {
            flex: 1;
            min-width: 0;
            font-weight: 700;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .sd-option .meta {
            font-size: 10.5px;
            color: #948c82;
            font-weight: 600;
            white-space: nowrap;
        }

        .sd-option.selected>i,
        .sd-option.selected .meta {
            color: rgba(255, 255, 255, .8);
        }

        .sd-empty {
            display: none;
            padding: 18px;
            text-align: center;
            font-size: 12px;
            color: #948c82;
        }

        .sd-option {
            width: 100%;
            border: none;
            background: transparent;
            font-family: "DM Sans", sans-serif;
            text-align: left;
            cursor: pointer;
        }

        .or-clear-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            height: 40px;
            padding: 0 16px;
            border-radius: 11px;
            border: 1.5px dashed #b51f2c;
            background: #fff;
            color: #b51f2c;
            font-family: "DM Sans", sans-serif;
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
            white-space: nowrap;
            transition: .18s ease;
        }

        .or-clear-btn:hover {
            background: #b51f2c;
            color: #fff;
            border-style: solid;
        }

        .or-date-filter {
            position: relative;
            display: inline-flex;
            align-items: center;
            height: 40px;
            background: #fff;
            border: 1.5px solid #ece5da;
            border-radius: 11px;
            padding: 0 30px 0 34px;
            transition: .2s ease;
        }

        .or-date-filter>i {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #b0a79c;
            font-size: 14px;
            pointer-events: none;
        }

        .or-date-filter select {
            appearance: none;
            border: none;
            background: transparent;
            font-family: "DM Sans", sans-serif;
            font-size: 12px;
            font-weight: 700;
            color: #4e4841;
            outline: none;
            cursor: pointer;
            padding-right: 18px;
            height: 100%;
        }

        .or-date-filter::after {
            content: "";
            position: absolute;
            right: 11px;
            top: 50%;
            width: 8px;
            height: 8px;
            border-right: 2px solid #b0a79c;
            border-bottom: 2px solid #b0a79c;
            transform: translateY(-70%) rotate(45deg);
            pointer-events: none;
        }

        .or-date-custom {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            height: 40px;
            background: #fff;
            border: 1.5px solid #ece5da;
            border-radius: 11px;
            padding: 0 10px;
            font-size: 11.5px;
            color: #817a71;
            font-weight: 600;
        }

        .or-date-custom input[type="date"] {
            border: none;
            background: transparent;
            font-family: "DM Sans", sans-serif;
            font-size: 11.5px;
            color: #302923;
            outline: none;
            cursor: pointer;
            font-weight: 700;
        }

        .or-tabs {
            display: flex;
            background: #fdfaf4;
            border: 1.5px solid #ece5da;
            border-radius: 11px;
            padding: 4px;
            gap: 4px;
            flex-wrap: wrap;
        }

        .or-tab {
            border: none;
            background: transparent;
            padding: 8px 14px;
            font-family: "DM Sans", sans-serif;
            font-size: 11.5px;
            font-weight: 700;
            color: #6f675f;
            border-radius: 8px;
            cursor: pointer;
            transition: .2s ease;
            white-space: nowrap;
        }

        .or-tab:hover {
            color: #b51f2c;
        }

        .or-tab.active {
            background: #fff;
            color: #b51f2c;
            box-shadow: 0 4px 12px rgba(48, 41, 35, .08);
        }

        .or-search {
            flex: 1;
            min-width: 220px;
            max-width: 340px;
            position: relative;
        }

        .or-search input {
            width: 100%;
            height: 40px;
            border: 1.5px solid #ece5da;
            background: #fff;
            border-radius: 11px;
            padding: 0 14px 0 40px;
            font-family: "DM Sans", sans-serif;
            font-size: 12.5px;
            color: #292521;
            outline: none;
            transition: .2s ease;
        }

        .or-search input:focus {
            border-color: #b51f2c;
            box-shadow: 0 0 0 4px rgba(181, 31, 44, .08);
        }

        .or-search>i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #b0a79c;
            font-size: 14px;
            pointer-events: none;
        }

        .or-card {
            background: #fff;
            border: 1px solid #eee7dc;
            border-radius: 20px;
            padding: 6px;
            overflow: hidden;
        }

        .or-table-wrap {
            overflow-x: auto;
            border-radius: 16px;
        }

        .or-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1080px;
        }

        .or-table thead th {
            text-align: left;
            padding: 14px 16px;
            background: #fdfaf4;
            color: #8a7f73;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.2px;
            text-transform: uppercase;
            border-bottom: 1px solid #f0ebe4;
            white-space: nowrap;
        }

        .or-table th.col-check,
        .or-table td.col-check {
            width: 44px;
            padding-left: 18px;
            padding-right: 4px;
        }

        .or-table tbody tr {
            transition: background .2s ease;
            border-bottom: 1px solid #f4efe8;
            cursor: pointer;
            position: relative;
        }

        .or-table tbody tr:last-child {
            border-bottom: 0;
        }

        .or-table tbody tr:hover {
            background: #fffcf5;
        }

        .or-table tbody tr.is-selected {
            background: #fff8f8;
        }

        .or-table tbody tr.is-selected:hover {
            background: #fff5f5;
        }

        .or-table tbody td {
            padding: 14px 16px;
            font-size: 12px;
            color: #4e4841;
            vertical-align: middle;
        }

        .or-check {
            position: relative;
            width: 20px;
            height: 20px;
            border-radius: 6px;
            border: 2px solid #d5cbbd;
            background: #fff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: .15s ease;
            flex-shrink: 0;
            user-select: none;
        }

        .or-check:hover {
            border-color: #b51f2c;
        }

        .or-check::after {
            content: "";
            width: 5px;
            height: 9px;
            border: solid #fff;
            border-width: 0 2.5px 2.5px 0;
            transform: rotate(45deg) translate(-1px, -1px);
            opacity: 0;
            transition: .15s ease;
        }

        .or-check.checked {
            background: #b51f2c;
            border-color: #b51f2c;
        }

        .or-check.checked::after {
            opacity: 1;
        }

        .or-check.indeterminate {
            background: #b51f2c;
            border-color: #b51f2c;
        }

        .or-check.indeterminate::after {
            content: "";
            width: 10px;
            height: 2.5px;
            background: #fff;
            border: 0;
            transform: none;
            border-radius: 2px;
            opacity: 1;
        }

        .order-cell {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .order-avatar {
            width: 40px;
            height: 40px;
            border-radius: 11px;
            background: linear-gradient(135deg, #b51f2c 0%, #8e1722 100%);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 15px;
            flex-shrink: 0;
            box-shadow: 0 4px 12px rgba(181, 31, 44, .2);
        }

        .order-info {
            min-width: 0;
        }

        .order-code {
            font-weight: 800;
            color: #b51f2c;
            font-size: 12.5px;
        }

        .order-time {
            font-size: 10px;
            color: #948c82;
            margin-top: 2px;
        }

        .order-menu {
            font-size: 10.5px;
            color: #6f675f;
            font-weight: 700;
            margin-top: 2px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 200px;
        }

        .order-menu i {
            color: #b51f2c;
            font-size: 10px;
            margin-right: 3px;
        }

        .order-menu .menu-code {
            color: #948c82;
            font-weight: 600;
        }

        /* ✅ NOTES BUTTON — ALWAYS VISIBLE (no hover required) */
        .order-note-btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            margin-top: 5px;
            padding: 3px 8px;
            border-radius: 6px;
            background: #fdf1e2;
            color: #a35a0e;
            font-size: 9.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .4px;
            cursor: pointer;
            opacity: 1;
            transform: none;
            transition: .18s ease;
            border: 1px dashed #f3dca5;
            white-space: nowrap;
            user-select: none;
        }

        .order-note-btn:hover {
            background: #fbe8c9;
            color: #7a4208;
            border-color: #e8c98a;
        }

        .order-note-btn i {
            font-size: 10px;
        }

        .assign-boy-btn {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            margin-top: 5px;
            padding: 4px 10px;
            border-radius: 7px;
            background: #fff;
            border: 1.5px dashed #b51f2c;
            color: #b51f2c;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .04em;
            cursor: pointer;
            transition: .18s ease;
            white-space: nowrap;
        }

        .assign-boy-btn:hover {
            background: #b51f2c;
            color: #fff;
            border-style: solid;
        }

        .assign-boy-btn i {
            font-size: 11px;
        }

        .cust-cell {
            min-width: 160px;
        }

        .cust-name {
            font-weight: 700;
            color: #302923;
            font-size: 12.5px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 180px;
        }

        .cust-meta {
            font-size: 10.5px;
            color: #948c82;
            margin-top: 3px;
        }

        .cust-meta i {
            color: #b51f2c;
            margin-right: 4px;
            font-size: 10px;
        }

        .order-status,
        .payment-status {
            display: inline-block;
            padding: 5px 11px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .4px;
            white-space: nowrap;
        }

        .status-pending {
            background: #fdf1e2;
            color: #a35a0e;
        }

        .status-confirmed {
            background: #e8f1e8;
            color: #2e7d32;
        }

        .status-processing {
            background: #e5eefb;
            color: #1565c0;
        }

        .status-delivered {
            background: #e8f6ea;
            color: #1b5e20;
        }

        .status-cancelled {
            background: #fdeaea;
            color: #b51f2c;
        }

        .pay-paid {
            background: #e8f6ea;
            color: #1b5e20;
        }

        .pay-unpaid {
            background: #fff4d6;
            color: #8a6a1e;
        }

        .pay-failed {
            background: #fdeaea;
            color: #b51f2c;
        }

        .mode-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 10px;
            border-radius: 999px;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: .3px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .mode-pill i {
            font-size: 10px;
        }

        .mode-delivery {
            background: #e5eefb;
            color: #1565c0;
        }

        .mode-pickup {
            background: #fdf1e2;
            color: #a35a0e;
        }

        .mode-house {
            background: #eef7f0;
            color: #2e7d32;
        }

        .amount-cell {
            font-family: "Playfair Display", serif;
            font-weight: 700;
            color: #b51f2c;
            font-size: 14px;
            white-space: nowrap;
        }

        .row-view {
            width: 32px;
            height: 32px;
            border-radius: 9px;
            background: #faf7f0;
            border: 1.5px solid #ece5da;
            color: #6f675f;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            transition: .2s ease;
            text-decoration: none;
        }

        .or-table tbody tr:hover .row-view {
            background: #b51f2c;
            border-color: #b51f2c;
            color: #fff;
        }

        .or-empty {
            text-align: center;
            padding: 60px 20px;
            color: #948c82;
        }

        .or-empty i {
            font-size: 50px;
            color: #ece5da;
            display: block;
            margin-bottom: 12px;
        }

        .or-empty h3 {
            margin: 0 0 5px;
            font-size: 15px;
            color: #6f675f;
            font-weight: 700;
        }

        .or-empty p {
            margin: 0;
            font-size: 12px;
        }

        .or-pagination {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-top: 18px;
            padding: 16px 20px 6px;
            border-top: 1px solid #f2ede5;
            flex-wrap: wrap;
        }

        .pagination-left {
            display: flex;
            align-items: center;
            gap: 14px;
            flex-wrap: wrap;
        }

        .pagination-info {
            font-size: 11px;
            color: #817a71;
        }

        .pagination-info strong {
            color: #302923;
            font-weight: 700;
        }

        .pagination-perpage {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 11px;
            color: #817a71;
        }

        .pagination-perpage select {
            height: 32px;
            border: 1px solid #eee7dc;
            border-radius: 8px;
            background: #fffdf9;
            padding: 0 26px 0 10px;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            color: #4c4640;
            cursor: pointer;
            outline: none;
            appearance: none;
            background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='10' height='10' viewBox='0 0 16 16'><path fill='%23817a71' d='M8 11L3 6h10z'/></svg>");
            background-repeat: no-repeat;
            background-position: right 9px center;
        }

        .pagination-controls {
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .pagination-controls button {
            min-width: 34px;
            height: 34px;
            border-radius: 9px;
            border: 1px solid #eee7dc;
            background: #fff;
            color: #6f675f;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: .2s ease;
            padding: 0 8px;
            font-family: inherit;
        }

        .pagination-controls button:hover:not(:disabled):not(.active) {
            background: #faf7f0;
            border-color: #e4ddd3;
            color: #302923;
        }

        .pagination-controls button.active {
            background: #b51f2c;
            border-color: #b51f2c;
            color: #fff;
            box-shadow: 0 4px 12px rgba(181, 31, 44, .22);
            cursor: default;
        }

        .pagination-controls button:disabled {
            opacity: .4;
            cursor: not-allowed;
        }

        .pagination-controls .page-ellipsis {
            min-width: 26px;
            height: 34px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #b5aca2;
            font-size: 12px;
            font-weight: 700;
            user-select: none;
        }

        .or-stock-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            height: 42px;
            padding: 0 20px;
            border-radius: 12px;
            background: linear-gradient(135deg, #b51f2c 0%, #8e1722 100%);
            color: #fff;
            font-family: "DM Sans", sans-serif;
            font-size: 12px;
            font-weight: 800;
            text-decoration: none;
            box-shadow: 0 10px 24px rgba(181, 31, 44, .22);
            transition: .2s ease;
            white-space: nowrap;
            border: none;
            cursor: pointer;
        }

        .or-stock-btn i {
            font-size: 14px;
        }

        .or-stock-btn:hover {
            transform: translateY(-1px);
            color: #fff;
        }

        .or-header-actions {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        .or-apartment-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            height: 42px;
            padding: 0 20px;
            border-radius: 12px;
            background: #fff;
            border: 1.5px solid #ece5da;
            color: #6f675f;
            font-family: "DM Sans", sans-serif;
            font-size: 12px;
            font-weight: 800;
            text-decoration: none;
            transition: .2s ease;
            white-space: nowrap;
            cursor: pointer;
        }

        .or-apartment-btn i {
            font-size: 14px;
            color: #b51f2c;
        }

        .or-apartment-btn:hover {
            background: #fdfaf4;
            border-color: #d98a91;
            color: #302923;
        }

        /* Notes Modal */
        .or-note-overlay {
            position: fixed;
            inset: 0;
            background: rgba(48, 41, 35, .5);
            backdrop-filter: blur(3px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            padding: 20px;
            opacity: 0;
            transition: opacity .2s ease;
        }

        .or-note-overlay.show {
            display: flex;
            opacity: 1;
        }

        .or-note-modal {
            background: #fff;
            border-radius: 18px;
            max-width: 500px;
            width: 100%;
            box-shadow: 0 24px 60px rgba(0, 0, 0, .25);
            transform: scale(.92);
            transition: transform .22s cubic-bezier(.3, 1.2, .5, 1);
            overflow: hidden;
            max-height: 85vh;
            display: flex;
            flex-direction: column;
        }

        .or-note-overlay.show .or-note-modal {
            transform: scale(1);
        }

        .or-note-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 18px 20px;
            background: linear-gradient(135deg, #fdf7ec 0%, #fbe8e9 100%);
            border-bottom: 1px solid #f3dca5;
        }

        .or-note-head-left {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }

        .or-note-head-icon {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            background: linear-gradient(135deg, #b51f2c 0%, #8e1722 100%);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }

        .or-note-head-title {
            font-family: "Playfair Display", serif;
            font-size: 17px;
            font-weight: 700;
            color: #302923;
            margin: 0 0 2px;
            line-height: 1.2;
        }

        .or-note-head-code {
            font-size: 11px;
            color: #8a7f73;
            font-weight: 700;
        }

        .or-note-close {
            width: 32px;
            height: 32px;
            border-radius: 9px;
            border: 1.5px solid #e4ddd3;
            background: rgba(255, 255, 255, .8);
            color: #6f675f;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 14px;
            transition: .15s ease;
            flex-shrink: 0;
        }

        .or-note-close:hover {
            background: #fff;
            color: #b51f2c;
            border-color: #d98a91;
        }

        .or-note-body {
            padding: 20px;
            overflow-y: auto;
            flex: 1;
        }

        .or-note-text {
            font-size: 13.5px;
            color: #302923;
            line-height: 1.65;
            white-space: pre-wrap;
            word-break: break-word;
            padding: 14px 16px;
            background: #fdfaf4;
            border: 1.5px solid #ece5da;
            border-radius: 12px;
            min-height: 60px;
        }

        .or-note-empty {
            text-align: center;
            padding: 20px 10px;
            color: #948c82;
            font-size: 13px;
        }

        .or-note-empty i {
            font-size: 34px;
            color: #e4ddd3;
            display: block;
            margin-bottom: 10px;
        }

        .or-note-foot {
            padding: 14px 20px;
            background: #fdfaf4;
            border-top: 1px solid #f0ebe4;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }

        .or-note-close-btn {
            height: 36px;
            padding: 0 18px;
            border-radius: 9px;
            border: 1.5px solid #ece5da;
            background: #fff;
            color: #6f675f;
            font-family: "DM Sans", sans-serif;
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
            transition: .15s ease;
        }

        .or-note-close-btn:hover {
            background: #faf7f0;
            color: #302923;
        }

        .or-note-view-btn {
            height: 36px;
            padding: 0 18px;
            border-radius: 9px;
            border: 1.5px solid #b51f2c;
            background: #b51f2c;
            color: #fff;
            font-family: "DM Sans", sans-serif;
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: .15s ease;
            text-decoration: none;
        }

        .or-note-view-btn:hover {
            background: #8e1722;
            color: #fff;
        }

        /* Assign Modal */
        .or-assign-overlay {
            position: fixed;
            inset: 0;
            background: rgba(48, 41, 35, .5);
            backdrop-filter: blur(3px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            padding: 20px;
            opacity: 0;
            transition: opacity .2s ease;
        }

        .or-assign-overlay.show {
            display: flex;
            opacity: 1;
        }

        .or-assign-modal {
            background: #fff;
            border-radius: 18px;
            max-width: 460px;
            width: 100%;
            box-shadow: 0 24px 60px rgba(0, 0, 0, .25);
            transform: scale(.92);
            transition: transform .22s cubic-bezier(.3, 1.2, .5, 1);
            overflow: hidden;
            max-height: 85vh;
            display: flex;
            flex-direction: column;
        }

        .or-assign-overlay.show .or-assign-modal {
            transform: scale(1);
        }

        .or-assign-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 18px 20px;
            background: linear-gradient(135deg, #fbeaea 0%, #f5d6d8 100%);
            border-bottom: 1px solid #f1c8cc;
        }

        .or-assign-head-left {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }

        .or-assign-head-icon {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            background: linear-gradient(135deg, #b51f2c 0%, #8e1722 100%);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }

        .or-assign-head-title {
            font-family: "Playfair Display", serif;
            font-size: 17px;
            font-weight: 700;
            color: #302923;
            margin: 0 0 2px;
        }

        .or-assign-head-code {
            font-size: 11px;
            color: #8a7f73;
            font-weight: 700;
        }

        .or-assign-body {
            padding: 18px 20px;
            overflow-y: auto;
            flex: 1;
        }

        .or-assign-empty {
            text-align: center;
            padding: 30px 10px;
            color: #948c82;
            font-size: 13px;
        }

        .or-assign-empty i {
            font-size: 34px;
            color: #e4ddd3;
            display: block;
            margin-bottom: 10px;
        }

        .or-boy-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .or-boy-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 14px;
            border-radius: 12px;
            border: 1.5px solid #ece5da;
            background: #fffdf9;
            cursor: pointer;
            transition: .18s ease;
        }

        .or-boy-item:hover {
            border-color: #b51f2c;
            background: #fff5f5;
            transform: translateY(-1px);
        }

        .or-boy-avatar {
            width: 40px;
            height: 40px;
            border-radius: 11px;
            background: linear-gradient(135deg, #b51f2c 0%, #8e1722 100%);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 14px;
            flex-shrink: 0;
        }

        .or-boy-info {
            flex: 1;
            min-width: 0;
        }

        .or-boy-name {
            font-size: 13px;
            font-weight: 800;
            color: #302923;
            margin: 0 0 2px;
        }

        .or-boy-code {
            font-size: 11px;
            color: #948c82;
            font-weight: 700;
        }

        .or-boy-pick {
            font-size: 11.5px;
            color: #b51f2c;
            font-weight: 800;
            white-space: nowrap;
        }

        .or-assign-foot {
            padding: 14px 20px;
            background: #fdfaf4;
            border-top: 1px solid #f0ebe4;
            display: flex;
            justify-content: flex-end;
            gap: 8px;
        }

        .or-toast {
            position: fixed;
            bottom: 30px;
            left: 50%;
            transform: translateX(-50%) translateY(20px);
            padding: 12px 22px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 700;
            font-family: "DM Sans", sans-serif;
            color: #fff;
            background: #2e7d32;
            box-shadow: 0 15px 40px rgba(0, 0, 0, .25);
            z-index: 99999;
            opacity: 0;
            pointer-events: none;
            transition: opacity .25s ease, transform .25s ease;
            max-width: 90vw;
            text-align: center;
        }

        .or-toast.show {
            opacity: 1;
            transform: translateX(-50%) translateY(0);
        }

        .or-toast.error {
            background: #b51f2c;
        }

        @media (max-width: 640px) {
            .or-header-actions {
                width: 100%;
            }

            .or-apartment-btn,
            .or-stock-btn {
                flex: 1;
                justify-content: center;
            }
        }

        @media (max-width: 1024px) {
            .or-stats {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 768px) {
            .or-page {
                padding: 20px 15px 30px;
            }

            .or-stats {
                grid-template-columns: repeat(2, 1fr);
            }

            .or-pagination {
                flex-direction: column;
                align-items: stretch;
            }

            .pagination-left {
                justify-content: center;
            }

            .pagination-info {
                text-align: center;
            }

            .pagination-controls {
                justify-content: center;
                flex-wrap: wrap;
            }
        }

        @media (max-width: 640px) {
            .sd-wrap {
                width: 100%;
            }
        }

        @media (max-width: 480px) {
            .or-stats {
                grid-template-columns: 1fr;
            }
        }

        .unassign-boy-btn {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            margin-top: 5px;
            padding: 4px 10px;
            border-radius: 7px;
            background: #fff;
            border: 1.5px solid #e4ddd3;
            color: #6f675f;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .04em;
            cursor: pointer;
            transition: .18s ease;
            white-space: nowrap;
        }

        .unassign-boy-btn:hover {
            background: #fdeaea;
            border-color: #b51f2c;
            color: #b51f2c;
        }

        .unassign-boy-btn i {
            font-size: 11px;
        }
    </style>

</head>

<body>

    <?php include './templates/sidebar.php'; ?>

    <main class="main">

        <?php include './templates/header.php'; ?>

        <div class="or-page">

            <div class="or-header">
                <div class="or-title">
                    <h1>Orders</h1>
                    <p>Click a row to view full details, or tick rows for bulk actions.</p>
                </div>

                <div class="or-header-actions">
                    <a href="<?= ADMIN_URL ?>apartment-orders.php" class="or-apartment-btn">
                        <i class="bi bi-buildings"></i>
                        Apartment Orders
                    </a>

                    <a href="<?= ADMIN_URL ?>stock-orders.php" class="or-stock-btn">
                        <i class="bi bi-box-seam"></i>
                        Stock Orders Report
                    </a>
                </div>
            </div>

            <div class="or-bulk" id="orBulkBar">
                <span class="or-bulk-count">
                    <i class="bi bi-check2-square"></i>
                    <span id="orBulkCount">0</span> selected
                </span>

                <div class="or-bulk-spacer"></div>

                <button type="button" class="or-bulk-btn" id="orBulkClear">
                    <i class="bi bi-x-lg"></i> Clear
                </button>

                <button type="button" class="or-bulk-btn primary" id="orBulkSample">
                    <i class="bi bi-lightning-charge"></i> Bulk Action
                </button>
            </div>

            <div class="or-stats">
                <div class="or-stat">
                    <div class="or-stat-label">Total Orders</div>
                    <div class="or-stat-value" id="orStatTotal"><?= $stats['total'] ?></div>
                    <div class="or-stat-sub" id="orStatTotalSub"><?= htmlspecialchars($statsLabel) ?></div>
                </div>

                <div class="or-stat green">
                    <div class="or-stat-label">Paid</div>
                    <div class="or-stat-value" id="orStatPaid"><?= $stats['paid'] ?></div>
                    <div class="or-stat-sub">₹<span id="orStatRevenue"><?= number_format($stats['revenue'], 2) ?></span> collected</div>
                </div>

                <div class="or-stat red">
                    <div class="or-stat-label">Unpaid</div>
                    <div class="or-stat-value" id="orStatUnpaid"><?= $stats['unpaid'] ?></div>
                    <div class="or-stat-sub">Awaiting payment</div>
                </div>

                <div class="or-stat">
                    <div class="or-stat-label">Today</div>
                    <div class="or-stat-value" id="orStatToday"><?= $stats['today'] ?></div>
                    <div class="or-stat-sub">New orders</div>
                </div>
            </div>

            <div class="or-filters">
                <div class="sd-wrap" id="orMenuWrap">
                    <button type="button" class="sd-toggle" id="orMenuToggle">
                        <i class="bi bi-list-ul lead"></i>
                        <span class="label" id="orMenuLabel">
                            <?= $selectedMenu !== null
                                ? htmlspecialchars($selectedMenu['menu_name'] . ' (#' . $menuCode . ')')
                                : 'All Menus' ?>
                        </span>
                        <i class="bi bi-chevron-down caret"></i>
                    </button>

                    <div class="sd-menu">
                        <div class="sd-search">
                            <i class="bi bi-search"></i>
                            <input type="text" id="orMenuSearch" placeholder="Search menu..." autocomplete="off">
                        </div>
                        <div class="sd-list">
                            <button type="button" class="sd-option <?= $menuCode === '' ? 'selected' : '' ?>"
                                data-code="" data-label="All Menus" data-search="all menus">
                                <i class="bi bi-grid-3x3-gap-fill"></i>
                                <span class="name">All Menus</span>
                            </button>
                            <?php foreach ($menus as $m): ?>
                                <button type="button" class="sd-option <?= $menuCode === $m['menu_code'] ? 'selected' : '' ?>"
                                    data-code="<?= htmlspecialchars($m['menu_code']) ?>"
                                    data-label="<?= htmlspecialchars($m['menu_name'] . ' (#' . $m['menu_code'] . ')') ?>"
                                    data-search="<?= htmlspecialchars(strtolower($m['menu_name'] . ' ' . $m['menu_code'])) ?>">
                                    <i class="bi bi-list-ul"></i>
                                    <span class="name"><?= htmlspecialchars($m['menu_name']) ?></span>
                                    <span class="meta">#<?= htmlspecialchars($m['menu_code']) ?></span>
                                </button>
                            <?php endforeach; ?>
                            <div class="sd-empty" id="orMenuEmpty">No matches.</div>
                        </div>
                    </div>
                </div>

                <div class="sd-wrap" id="orBranchWrap">
                    <button type="button" class="sd-toggle" id="orBranchToggle">
                        <i class="bi bi-shop lead"></i>
                        <span class="label" id="orBranchLabel">
                            <?= $selectedBranch !== null
                                ? htmlspecialchars($selectedBranch['branch_name'])
                                : 'All Branches' ?>
                        </span>
                        <i class="bi bi-chevron-down caret"></i>
                    </button>

                    <div class="sd-menu">
                        <div class="sd-search">
                            <i class="bi bi-search"></i>
                            <input type="text" id="orBranchSearch" placeholder="Search branch..." autocomplete="off">
                        </div>
                        <div class="sd-list">
                            <button type="button" class="sd-option <?= $branchId === 0 ? 'selected' : '' ?>"
                                data-code="" data-label="All Branches" data-search="all branches">
                                <i class="bi bi-grid-3x3-gap-fill"></i>
                                <span class="name">All Branches</span>
                            </button>
                            <?php foreach ($branches as $br): ?>
                                <button type="button" class="sd-option <?= $branchId === (int)$br['id'] ? 'selected' : '' ?>"
                                    data-code="<?= (int)$br['id'] ?>"
                                    data-label="<?= htmlspecialchars($br['branch_name']) ?>"
                                    data-search="<?= htmlspecialchars(strtolower($br['branch_name'])) ?>">
                                    <i class="bi bi-shop"></i>
                                    <span class="name"><?= htmlspecialchars($br['branch_name']) ?></span>
                                </button>
                            <?php endforeach; ?>
                            <div class="sd-empty" id="orBranchEmpty">No matches.</div>
                        </div>
                    </div>
                </div>

                <div class="or-tabs">
                    <button class="or-tab active" data-filter="all">All</button>
                    <button class="or-tab" data-filter="paid">Paid</button>
                    <button class="or-tab" data-filter="unpaid">Unpaid</button>
                    <button class="or-tab" data-filter="delivery">Delivery</button>
                    <button class="or-tab" data-filter="pickup">Pickup</button>
                    <button class="or-tab" data-filter="today">Today</button>
                </div>

                <div class="or-date-filter">
                    <i class="bi bi-calendar3"></i>
                    <select id="orDateFilter">
                        <option value="all">All Dates</option>
                        <option value="today">Today</option>
                        <option value="yesterday">Yesterday</option>
                        <option value="week">Last 7 Days</option>
                        <option value="month">This Month</option>
                        <option value="custom">Custom Range</option>
                    </select>
                </div>

                <div class="or-date-custom" id="orDateCustom" style="display:none;">
                    <input type="date" id="orDateFrom">
                    <span>to</span>
                    <input type="date" id="orDateTo">
                </div>

                <div class="or-search">
                    <i class="bi bi-search"></i>
                    <input type="text" id="orSearch" placeholder="Search order code, name, mobile...">
                </div>

                <button type="button" class="or-clear-btn" id="orClearFilters">
                    <i class="bi bi-x-circle"></i> Clear Filters
                </button>
            </div>

            <div class="or-card">
                <div class="or-table-wrap">
                    <table class="or-table" id="orTable">
                        <thead>
                            <tr>
                                <th class="col-check">
                                    <div class="or-check" id="orSelectAll"></div>
                                </th>
                                <th>Order</th>
                                <th>Customer</th>
                                <th>Mode / Branch</th>
                                <th>Delivery Boy</th>
                                <th>Status</th>
                                <th>Payment</th>
                                <th>Amount</th>
                                <th style="text-align:right;">View</th>
                            </tr>
                        </thead>
                        <tbody id="orTbody">
                            <tr>
                                <td colspan="9" style="text-align:center;padding:40px;color:#948c82;">
                                    Loading orders...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="or-pagination" id="orPagination" style="display:none;">
                    <div class="pagination-left">
                        <div class="pagination-info" id="paginationInfo">
                            Showing <strong>0</strong>–<strong>0</strong> of <strong>0</strong>
                        </div>
                        <label class="pagination-perpage">
                            Show
                            <select id="perPageSelect">
                                <option value="10">10</option>
                                <option value="25">25</option>
                                <option value="50">50</option>
                                <option value="100">100</option>
                            </select>
                            entries
                        </label>
                    </div>
                    <div class="pagination-controls" id="paginationControls"></div>
                </div>
            </div>
        </div>
    </main>

    <div class="or-note-overlay" id="orNoteOverlay">
        <div class="or-note-modal" role="dialog" aria-modal="true">
            <div class="or-note-head">
                <div class="or-note-head-left">
                    <div class="or-note-head-icon"><i class="bi bi-chat-left-text-fill"></i></div>
                    <div class="or-note-head-info">
                        <h3 class="or-note-head-title" id="orNoteTitle">Order Instructions</h3>
                        <div class="or-note-head-code" id="orNoteCode">#ORD000000</div>
                    </div>
                </div>
                <button type="button" class="or-note-close" id="orNoteClose" aria-label="Close">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>

            <div class="or-note-body" id="orNoteBody">
                <div class="or-note-text" id="orNoteText"></div>
            </div>

            <div class="or-note-foot">
                <button type="button" class="or-note-close-btn" id="orNoteCloseBtn">Close</button>
                <a href="#" class="or-note-view-btn" id="orNoteViewBtn">
                    <i class="bi bi-box-arrow-up-right"></i>
                    View Order
                </a>
            </div>
        </div>
    </div>

    <div class="or-assign-overlay" id="orAssignOverlay">
        <div class="or-assign-modal" role="dialog" aria-modal="true">
            <div class="or-assign-head">
                <div class="or-assign-head-left">
                    <div class="or-assign-head-icon"><i class="bi bi-person-plus-fill"></i></div>
                    <div>
                        <h3 class="or-assign-head-title">Assign Delivery Boy</h3>
                        <div class="or-assign-head-code" id="orAssignCode">#ORD000000</div>
                    </div>
                </div>
                <button type="button" class="or-note-close" id="orAssignClose" aria-label="Close">
                    <i class="bi bi-x-lg"></i>
                </button>
            </div>

            <div class="or-assign-body" id="orAssignBody">
                <div class="or-assign-empty">
                    <i class="bi bi-hourglass-split"></i>
                    Loading delivery boys…
                </div>
            </div>

            <div class="or-assign-foot">
                <button type="button" class="or-note-close-btn" id="orAssignCancel">Cancel</button>
            </div>
        </div>
    </div>

    <div class="or-toast" id="orToast"></div>

    <script>
        window.ADMIN_URL = "<?= ADMIN_URL ?>";
        window.ORDERS_MENU = <?= json_encode($menuCode, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        window.ORDERS_BRANCH = "<?= $branchId > 0 ? $branchId : '' ?>";
    </script>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="<?= ADMIN_URL ?>js/main.js"></script>
    <script src="<?= ADMIN_URL ?>js/orders.js?v=<?= @filemtime(__DIR__ . '/js/orders.js') ?>"></script>

</body>

</html>