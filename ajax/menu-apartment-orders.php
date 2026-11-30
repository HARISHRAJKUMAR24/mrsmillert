<?php
/* =========================================================
   MRS MILL@ — MENU APARTMENT ORDERS (single endpoint)
   File: ./ajax/menu-apartment-orders.php

   Actions:
     - menus               → list all menus
     - branches            → list all branches
     - branch_apartments   → apartments of a branch (+ Individual House)
                              with order counts for a menu
     - summary             → products + orders for menu + ticked items

   MENU FILTER:
   - An order belongs to a menu ONLY when an item inside
     orders.products_json has that menu_code (not by order date).
   - Products / qty count only the items of the selected menu.

   NOTE:
   - branch_id = 0 means All Branches.
   - An apartment's branch is apartments.branch_id. An individual house's
     branch comes from the order address, then the customer address,
     then the approved address request.
   - orders has NO customer_name / customer_mobile / apartment_* / division
     columns. All of these live either in `customers` or inside
     `orders.address_json`.
   - Individual-house orders are NOT in `apartments` table. We treat them
     as a virtual apartment with id = -1 and code = "INDIVIDUAL".
   ========================================================= */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/function.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['admin_id']) || (int)$_SESSION['admin_id'] <= 0) {
    jsonResponse(false, 'Not logged in.');
}

$action = trim($_GET['action'] ?? '');

/* Virtual pseudo-apartment for individual houses */
const IH_APARTMENT_ID   = -1;
const IH_APARTMENT_CODE = 'INDIVIDUAL';
const IH_APARTMENT_NAME = 'Individual House';

/* LIKE pattern that finds orders having an item of this menu */
function menuLikePattern(string $menuCode): string
{
    return '%"menu_code":"' . addcslashes($menuCode, '\\%_') . '"%';
}

/* Branch of an individual house order (aliases: o = orders, c = customers) */
function ihBranchSql(): string
{
    return <<<'SQL'
COALESCE(
    NULLIF(CASE WHEN JSON_VALID(o.address_json)
           THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.branch_id')) AS UNSIGNED) END, 0),
    NULLIF(CASE WHEN JSON_VALID(c.address_json)
           THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(c.address_json, '$.branch_id')) AS UNSIGNED) END, 0),
    (SELECT r.created_branch_id FROM customer_address_requests r
      WHERE r.created_customer_id = c.id AND r.created_branch_id > 0
      ORDER BY r.id DESC LIMIT 1)
)
SQL;
}

/* apartment_id stored inside orders.address_json */
function orderApartmentSql(): string
{
    return "(CASE WHEN JSON_VALID(o.address_json)
             THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.apartment_id')) AS UNSIGNED)
             ELSE 0 END)";
}

/* Adds the selected date filter to the WHERE list */
function addDateFilter(array &$where, array &$params): void
{
    $date = trim($_GET['date'] ?? 'all');
    $from = trim($_GET['from'] ?? '');
    $to   = trim($_GET['to']   ?? '');

    if ($date === 'today') {
        $where[] = "DATE(o.created_at) = CURDATE()";
    } elseif ($date === 'yesterday') {
        $where[] = "DATE(o.created_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)";
    } elseif ($date === 'week') {
        $where[] = "o.created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)";
    } elseif ($date === 'month') {
        $where[] = "YEAR(o.created_at) = YEAR(CURDATE())
                    AND MONTH(o.created_at) = MONTH(CURDATE())";
    } elseif ($date === 'custom') {
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $where[]  = "DATE(o.created_at) >= ?";
            $params[] = $from;
        }
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $where[]  = "DATE(o.created_at) <= ?";
            $params[] = $to;
        }
    }
}

try {

    /* =========================================================
       ACTION: menus
       ========================================================= */
    if ($action === 'menus') {

        $stmt = $pdo->query(
            "SELECT id, menu_code, menu_name, start_at, end_at, status
             FROM menus
             ORDER BY id DESC"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'        => (int)$r['id'],
                'menu_code' => $r['menu_code'],
                'menu_name' => $r['menu_name'],
                'start_at'  => $r['start_at'],
                'end_at'    => $r['end_at'],
                'status'    => (int)$r['status'],
            ];
        }
        jsonResponse(true, 'OK', $out);
    }

    /* =========================================================
       ACTION: branches
       ========================================================= */
    if ($action === 'branches') {

        $rows = $pdo->query(
            "SELECT id, branch_name FROM settings_branches ORDER BY branch_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'branch_name' => $r['branch_name']];
        }
        jsonResponse(true, 'OK', $out);
    }

    /* =========================================================
       ACTION: branch_apartments
       ========================================================= */
    if ($action === 'branch_apartments') {

        $menuCode = trim($_GET['menu_code'] ?? '');
        $branchId = max(0, (int)($_GET['branch_id'] ?? 0));
        if ($menuCode === '') jsonResponse(false, 'Menu required.');

        $mStmt = $pdo->prepare(
            "SELECT id, menu_code FROM menus WHERE menu_code = ? LIMIT 1"
        );
        $mStmt->execute([$menuCode]);
        $menu = $mStmt->fetch(PDO::FETCH_ASSOC);
        if (!$menu) jsonResponse(false, 'Menu not found.');

        $baseWhere  = ["o.status <> 'cancelled'", "o.products_json LIKE ?"];
        $baseParams = [menuLikePattern($menu['menu_code'])];
        addDateFilter($baseWhere, $baseParams);
        $baseSql = implode(' AND ', $baseWhere);

        /* Order count per apartment */
        $stmt = $pdo->prepare(
            "SELECT " . orderApartmentSql() . " AS apartment_id,
                    CASE WHEN JSON_VALID(o.address_json)
                         THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.apartment_name'))
                         END AS apartment_name
             FROM orders o
             WHERE $baseSql AND o.address_type = 'apartment'"
        );
        $stmt->execute($baseParams);
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = (int)$r['apartment_id'];
            if (!isset($counts[$key])) {
                $counts[$key] = ['apartment_name' => $r['apartment_name'], 'order_count' => 0];
            }
            $counts[$key]['order_count']++;
        }

        /* Order count per individual house branch (0 = no branch) */
        $stmt = $pdo->prepare(
            "SELECT " . ihBranchSql() . " AS branch_id
             FROM orders o
             LEFT JOIN customers c ON c.customer_id = o.customer_id
             WHERE $baseSql AND o.address_type = 'individual_house'"
        );
        $stmt->execute($baseParams);
        $ihByBranch = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = (int)$r['branch_id'];
            $ihByBranch[$key] = ($ihByBranch[$key] ?? 0) + 1;
        }

        $branchIds = array_map('intval', $pdo->query(
            "SELECT id FROM settings_branches"
        )->fetchAll(PDO::FETCH_COLUMN));

        $apartments = $pdo->query(
            "SELECT id, apartment_code, apartment_name, branch_id
             FROM apartments ORDER BY apartment_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $items      = [];
        $unassigned = 0; /* orders that no single branch can show */
        $knownIds   = [];

        foreach ($apartments as $a) {
            $id        = (int)$a['id'];
            $aptBranch = (int)$a['branch_id'];
            $count     = (int)($counts[$id]['order_count'] ?? 0);
            $knownIds[$id] = true;

            if (!in_array($aptBranch, $branchIds, true)) $unassigned += $count;
            if ($branchId > 0 && $aptBranch !== $branchId) continue;

            $items[] = [
                'id'             => $id,
                'apartment_code' => $a['apartment_code'],
                'apartment_name' => $a['apartment_name'],
                'order_count'    => $count,
                'is_individual'  => false,
            ];
        }

        /* All Branches: keep orders of apartments that were deleted */
        foreach ($counts as $id => $r) {
            if ($id <= 0 || isset($knownIds[$id])) continue;
            $unassigned += (int)$r['order_count'];
            if ($branchId > 0) continue;
            $items[] = [
                'id'             => $id,
                'apartment_code' => '',
                'apartment_name' => ($r['apartment_name'] ?: 'Apartment ' . $id) . ' (deleted)',
                'order_count'    => (int)$r['order_count'],
                'is_individual'  => false,
            ];
        }

        /* Apartments with orders first, then by name */
        usort($items, function ($a, $b) {
            $x = ($b['order_count'] > 0) <=> ($a['order_count'] > 0);
            return $x !== 0 ? $x : strcasecmp($a['apartment_name'], $b['apartment_name']);
        });

        foreach ($ihByBranch as $id => $count) {
            if (!in_array((int)$id, $branchIds, true)) $unassigned += $count;
        }

        /* Individual House is always the first tick */
        array_unshift($items, [
            'id'             => IH_APARTMENT_ID,
            'apartment_code' => IH_APARTMENT_CODE,
            'apartment_name' => IH_APARTMENT_NAME,
            'order_count'    => $branchId > 0
                ? (int)($ihByBranch[$branchId] ?? 0)
                : (int)array_sum($ihByBranch),
            'is_individual'  => true,
        ]);

        jsonResponse(true, 'OK', [
            'items'             => $items,
            'unassigned_orders' => $branchId > 0 ? $unassigned : 0,
        ]);
    }

    /* =========================================================
       ACTION: summary
       ========================================================= */
    if ($action === 'summary') {

        $menuCode = trim($_GET['menu_code'] ?? '');
        $branchId = max(0, (int)($_GET['branch_id'] ?? 0));

        /* Ticked items, e.g. "3,4,-1" (-1 = Individual House) */
        $ids = array_values(array_unique(array_map(
            'intval',
            explode(',', (string)($_GET['apartment_ids'] ?? ''))
        )));
        $aptIds    = array_values(array_filter($ids, function ($id) { return $id > 0; }));
        $includeIH = in_array(IH_APARTMENT_ID, $ids, true);

        if (!$aptIds && !$includeIH) jsonResponse(false, 'Tick at least one apartment.');
        if ($menuCode === '')        jsonResponse(false, 'Menu required.');

        /* Menu */
        $mStmt = $pdo->prepare(
            "SELECT id, menu_code, menu_name
             FROM menus WHERE menu_code = ? LIMIT 1"
        );
        $mStmt->execute([$menuCode]);
        $menu = $mStmt->fetch(PDO::FETCH_ASSOC);
        if (!$menu) jsonResponse(false, 'Menu not found.');

        /* WHERE base */
        $where = [
            "o.status <> 'cancelled'",
            "o.products_json LIKE ?"
        ];
        $params = [menuLikePattern($menu['menu_code'])];

        $placeWhere = [];

        if ($aptIds) {
            /* ids are integers, safe to place directly */
            $placeWhere[] = "(o.address_type = 'apartment' AND "
                . orderApartmentSql() . " IN (" . implode(',', $aptIds) . "))";
        }

        if ($includeIH) {
            $ihWhere = "o.address_type = 'individual_house'";
            if ($branchId > 0) {
                $ihWhere .= " AND " . ihBranchSql() . " = " . $branchId;
            }
            $placeWhere[] = "($ihWhere)";
        }

        $where[] = '(' . implode(' OR ', $placeWhere) . ')';

        addDateFilter($where, $params);

        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $sql = "SELECT
                    o.id, o.order_code,
                    o.customer_id,
                    c.full_name       AS customer_name,
                    c.mobile_number   AS customer_mobile,
                    o.address_type,
                    CASE WHEN JSON_VALID(o.address_json)
                         THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.division_label'))
                         ELSE NULL END AS division,
                    CASE WHEN JSON_VALID(o.address_json)
                         THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.full_address'))
                         ELSE NULL END AS full_address,
                    CASE WHEN JSON_VALID(o.address_json)
                         THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.apartment_name'))
                         ELSE NULL END AS apartment_name,
                    o.subtotal, o.total_amount,
                    o.products_json, o.status, o.payment_status, o.created_at
                FROM orders o
                LEFT JOIN customers c ON c.customer_id = o.customer_id
                $whereSql
                ORDER BY o.created_at DESC, o.id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        /* Aggregate */
        $productAgg  = [];
        $orders      = [];
        $totalQty    = 0;
        $totalAmount = 0.0;

        foreach ($rows as $r) {
            $items = json_decode($r['products_json'] ?? '[]', true);
            if (!is_array($items)) $items = [];

            /* Keep only the items of the selected menu */
            $menuItems = array_values(array_filter($items, function ($it) use ($menu) {
                return is_array($it)
                    && strcasecmp((string)($it['menu_code'] ?? ''), (string)$menu['menu_code']) === 0
                    && (int)($it['qty'] ?? 0) > 0;
            }));
            if (!$menuItems) continue;
            $hasOtherItems = count($menuItems) < count($items);

            $itemSummaryParts = [];

            foreach ($menuItems as $it) {
                $code    = $it['code'] ?? '';
                $name    = $it['name'] ?? '';
                $image   = $it['image'] ?? '';
                $varId   = (int)($it['variant_id'] ?? 0);
                $varName = $it['variant_name'] ?? '';
                $varQty  = $it['variant_qty'] ?? '';
                $qty     = (int)($it['qty'] ?? 0);

                $totalQty += $qty;
                $key = $code . '_' . $varId;

                if (!isset($productAgg[$key])) {
                    $productAgg[$key] = [
                        'code'     => $code,
                        'name'     => $name,
                        'image'    => $image,
                        'qty'      => 0,
                        'variants' => [],
                    ];
                }

                $productAgg[$key]['qty'] += $qty;

                $varKey = $varName ?: ($varQty ?: 'Default');
                if (!isset($productAgg[$key]['variants'][$varKey])) {
                    $productAgg[$key]['variants'][$varKey] = 0;
                }
                $productAgg[$key]['variants'][$varKey] += $qty;

                $itemSummaryParts[] = $name . ' ×' . $qty;
            }

            $totalAmount += (float)$r['total_amount'];

            $divisionLabel = $r['division'] ?: '';
            if (!$divisionLabel && !empty($r['full_address'])) {
                $divisionLabel = $r['full_address'];
            }

            $orders[] = [
                'id'              => (int)$r['id'],
                'order_code'      => $r['order_code'],
                'customer_name'   => $r['customer_name']   ?: '—',
                'customer_mobile' => $r['customer_mobile'] ?: '—',
                'address_type'    => $r['address_type'] ?: 'apartment',
                'apartment_name'  => $r['apartment_name'] ?: '',
                'division'        => $divisionLabel,
                'status'          => $r['status'],
                'payment_status'  => $r['payment_status'],
                'total_amount'    => (float)$r['total_amount'],
                'has_other_items' => $hasOtherItems,
                'created_at'      => $r['created_at'],
                'items_summary'   => implode(', ', array_slice($itemSummaryParts, 0, 2))
                                     . (count($itemSummaryParts) > 2
                                        ? ' +' . (count($itemSummaryParts) - 2) . ' more'
                                        : ''),
            ];
        }

        /* Format product variants */
        $products = [];
        foreach ($productAgg as $p) {
            $variants = [];
            foreach ($p['variants'] as $name => $qty) {
                $variants[] = ['name' => $name, 'qty' => $qty];
            }
            $products[] = [
                'code'     => $p['code'],
                'name'     => $p['name'],
                'image'    => $p['image'],
                'qty'      => $p['qty'],
                'variants' => $variants,
            ];
        }

        usort($products, fn($a, $b) => $b['qty'] - $a['qty']);

        jsonResponse(true, 'OK', [
            'menu_code'      => $menu['menu_code'],
            'menu_name'      => $menu['menu_name'],
            'kpis' => [
                'order_count'   => count($orders),
                'product_count' => count($products),
                'total_qty'     => $totalQty,
                'total_amount'  => round($totalAmount, 2),
            ],
            'products' => $products,
            'orders'   => $orders,
        ]);
    }

    jsonResponse(false, 'Invalid action.');

} catch (PDOException $e) {
    jsonResponse(false, 'Server error: ' . $e->getMessage());
}