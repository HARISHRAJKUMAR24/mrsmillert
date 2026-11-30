<?php
/* =========================================================
   MRS MILL@ — AJAX: GET ORDERS (admin panel)
   File: ./ajax/get-orders.php
   - Menu is stored inside products_json (no menu_code column
     on orders table) — extracted via JSON_EXTRACT.
   - Branch filter (?branch=ID) covers apartment, individual
     house and pickup orders.
   ========================================================= */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/function.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['admin_id']) || (int)$_SESSION['admin_id'] <= 0) {
    jsonResponse(false, 'Not logged in.');
}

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

$filter = trim($_GET['filter'] ?? 'all');
$date   = trim($_GET['date']   ?? '');
$from   = trim($_GET['from']   ?? '');
$to     = trim($_GET['to']     ?? '');
$q      = trim($_GET['q']      ?? '');
$menu   = trim($_GET['menu']   ?? '');
$branch = (int)($_GET['branch'] ?? 0);

$where  = [];
$params = [];

/* ---------- Filter ---------- */
if ($filter === 'paid')         $where[] = "o.payment_status = 'paid'";
elseif ($filter === 'unpaid')   $where[] = "o.payment_status = 'unpaid'";
elseif ($filter === 'delivery') $where[] = "o.delivery_mode = 'delivery'";
elseif ($filter === 'pickup')   $where[] = "o.delivery_mode = 'pickup'";
elseif ($filter === 'today')    $where[] = "DATE(o.created_at) = CURDATE()";

/* ---------- Date filter ---------- */
if ($date !== '' && $date !== 'all') {
    if ($date === 'today')         $where[] = "DATE(o.created_at) = CURDATE()";
    elseif ($date === 'yesterday') $where[] = "DATE(o.created_at) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)";
    elseif ($date === 'week')      $where[] = "o.created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)";
    elseif ($date === 'month')     $where[] = "YEAR(o.created_at) = YEAR(CURDATE())
                                                AND MONTH(o.created_at) = MONTH(CURDATE())";
}

/* ---------- Custom range ---------- */
if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
    $where[]  = "DATE(o.created_at) >= ?";
    $params[] = $from;
}
if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    $where[]  = "DATE(o.created_at) <= ?";
    $params[] = $to;
}

/* ---------- Search (includes menu name from products_json) ---------- */
if ($q !== '') {
    $where[] = "(o.order_code LIKE ? OR c.full_name LIKE ? OR c.mobile_number LIKE ? OR o.products_json LIKE ?)";
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

/* ---------- Menu filter ----------
   Matches orders containing items of the menu. Orders saved without a
   menu_code are matched by the menu's date window. */
if ($menu !== '') {
    try {
        $fStmt = $pdo->prepare("SELECT menu_code, start_at, end_at FROM menus WHERE menu_code = ? LIMIT 1");
        $fStmt->execute([$menu]);
        $fMenu = $fStmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        jsonResponse(false, 'Failed to load menu.');
    }
    if (!$fMenu) jsonResponse(false, 'Menu not found.');

    $menuLike = addcslashes($fMenu['menu_code'], '%_\\');
    $where[] = "(o.products_json LIKE ?
                 OR ((o.products_json NOT LIKE ? OR o.products_json LIKE ?)
                     AND o.created_at BETWEEN ? AND ?))";
    array_push(
        $params,
        '%"menu_code":"' . $menuLike . '"%',
        '%"menu_code":"%',
        '%"menu_code":""%',
        $fMenu['start_at'],
        $fMenu['end_at']
    );
}

/* ---------- Branch filter ---------- */
$branchSql = orderBranchSql();
if ($branch > 0) {
    $where[]  = $branchSql . " = CAST(? AS UNSIGNED)";
    $params[] = $branch;
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

try {

    $sql = "SELECT
                o.id,
                o.order_code,
                o.customer_id,
                c.full_name       AS customer_name,
                c.mobile_number   AS customer_mobile,

                o.address_type,
                o.order_note,

                /* MENU — extracted from products_json[0].menu_code */
                CASE WHEN JSON_VALID(o.products_json)
                     THEN JSON_UNQUOTE(JSON_EXTRACT(o.products_json, '$[0].menu_code'))
                     ELSE NULL END AS menu_code,

                CASE WHEN JSON_VALID(o.address_json)
                     THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.apartment_code'))
                     ELSE NULL END AS apartment_code,
                CASE WHEN JSON_VALID(o.address_json)
                     THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.apartment_name'))
                     ELSE NULL END AS apartment_name,
                CASE WHEN JSON_VALID(o.address_json)
                     THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.division_label'))
                     ELSE NULL END AS division,
                CASE WHEN JSON_VALID(o.address_json)
                     THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.full_address'))
                     ELSE NULL END AS full_address,

                o.division_charge,
                o.subtotal,
                o.total_amount,
                o.delivery_mode,
                o.pickup_branch_id,
                o.pickup_branch_name,
                o.products_json,
                o.status,
                o.delivery_status,
                o.payment_status,
                o.paid_at,
                o.created_at,
                b.full_name       AS boy_name,
                b.delivery_code   AS boy_code,
                o.delivery_boy_id,
                $branchSql        AS branch_id
            FROM orders o
            LEFT JOIN customers c     ON c.customer_id = o.customer_id
            LEFT JOIN delivery_boys b ON b.id          = o.delivery_boy_id
            $whereSql
            ORDER BY o.id DESC
            LIMIT 500";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    /* Fetch menu names in one shot */
    $menuCodes = [];
    foreach ($rows as $r) {
        $mc = trim((string)($r['menu_code'] ?? ''));
        if ($mc !== '') $menuCodes[$mc] = true;
    }
    $menuMap = [];
    if ($menuCodes) {
        $in = implode(',', array_fill(0, count($menuCodes), '?'));
        $mStmt = $pdo->prepare("SELECT menu_code, menu_name FROM menus WHERE menu_code IN ($in)");
        $mStmt->execute(array_keys($menuCodes));
        foreach ($mStmt->fetchAll() as $m) {
            $menuMap[$m['menu_code']] = $m['menu_name'];
        }
    }

    /* Branch names */
    $branchMap = [];
    foreach ($pdo->query("SELECT id, branch_name FROM settings_branches")->fetchAll() as $b) {
        $branchMap[(int)$b['id']] = $b['branch_name'];
    }

    $out = [];

    foreach ($rows as $r) {

        $products = json_decode($r['products_json'] ?? '[]', true);
        if (!is_array($products)) $products = [];

        $issued = $returned = 0;
        $containerTotalAmt = 0.0;

        foreach ($products as $p) {
            if ((int)($p['container_enabled'] ?? 0) !== 1) continue;

            $qty   = (int)($p['qty'] ?? 0);
            $price = (float)($p['container_price'] ?? 0);
            $line  = (float)($p['container_line_total'] ?? ($price * $qty));

            $issued   += $qty;
            $returned += (int)($p['container_returned'] ?? 0);
            $containerTotalAmt += $line;
        }

        $mCode = trim((string)($r['menu_code'] ?? ''));

        $out[] = [
            'id'              => (int)$r['id'],
            'order_code'      => $r['order_code'],
            'customer_id'     => $r['customer_id'],
            'customer_name'   => $r['customer_name']   ?: '—',
            'customer_mobile' => $r['customer_mobile'] ?: '—',

            /* MENU */
            'menu_code'       => $mCode,
            'menu_name'       => $mCode && isset($menuMap[$mCode]) ? $menuMap[$mCode] : '',

            'delivery_mode'   => $r['delivery_mode'] ?: 'delivery',

            'branch_id'       => (int)($r['branch_id'] ?? 0),
            'branch_name'     => $branchMap[(int)($r['branch_id'] ?? 0)] ?? '',

            'address_type'    => $r['address_type'] ?: 'apartment',
            'full_address'    => $r['full_address'],

            'apartment_code'  => $r['apartment_code'],
            'apartment_name'  => $r['apartment_name'],
            'division'        => $r['division'],
            'division_charge' => (float)$r['division_charge'],

            'pickup_branch_id'   => (int)$r['pickup_branch_id'],
            'pickup_branch_name' => $r['pickup_branch_name'] ?: '',

            'subtotal'        => (float)$r['subtotal'],
            'total_amount'    => (float)$r['total_amount'],
            'products'        => $products,

            'order_note'      => (string)($r['order_note'] ?? ''),

            'status'          => $r['status'],
            'delivery_status' => $r['delivery_status'],
            'payment_status'  => $r['payment_status'],
            'paid_at'         => $r['paid_at'],
            'created_at'      => $r['created_at'],

            'delivery_boy_id' => $r['delivery_boy_id'] !== null ? (int)$r['delivery_boy_id'] : 0,
            'boy_name'        => $r['boy_name'] ?: '—',
            'boy_code'        => $r['boy_code'] ?: '',

            'container_total_amount' => $containerTotalAmt,
            'containers_balance'     => max(0, $issued - $returned),
            'container_issued'       => $issued,
            'container_returned'     => $returned,
        ];
    }

    jsonResponse(true, 'OK', $out);
} catch (PDOException $e) {
    jsonResponse(false, 'Failed to load orders: ' . $e->getMessage());
}