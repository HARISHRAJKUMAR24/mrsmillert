<?php
/* =========================================================
   MRS MILL@ — AJAX: MENU APARTMENT GROUPS (for reassign)
   File: ./ajax/get-menu-apartments.php

   Returns per-division groups:
     apartment orders → { apartment_code, division_label, apartment_name, pending_count, customers }
     individual houses → { apartment_code = "IH_<hash>", division_label = "", apartment_name = address, pending_count, customers }
     customers → [ { name, mobile, order_count } ]
   ========================================================= */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/function.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['admin_id']) || (int)$_SESSION['admin_id'] <= 0) {
    jsonResponse(false, 'Not logged in.');
}

$menuId    = (int)($_GET['menu_id'] ?? 0);
$fromBoyId = (int)($_GET['from_boy_id'] ?? 0);

if ($menuId <= 0)    jsonResponse(false, 'Invalid menu.');
if ($fromBoyId <= 0) jsonResponse(false, 'Please select a current delivery boy.');

try {
    $mStmt = $pdo->prepare(
        "SELECT id, menu_code, menu_name, start_at, end_at
         FROM menus WHERE id = ? LIMIT 1"
    );
    $mStmt->execute([$menuId]);
    $menu = $mStmt->fetch(PDO::FETCH_ASSOC);
    if (!$menu) jsonResponse(false, 'Menu not found.');

    /*
       Group orders into rows:
         - Apartment → one row per (apartment_code, division_label)
         - Individual House → one row per unique full_address
       Each row carries a synthetic "row_key" that the JS will use for selection,
       and the customers (name + phone) who have orders in that row.
    */
    $sql = "
        SELECT
            o.address_type,
            o.customer_id,
            c.full_name     AS customer_name,
            c.mobile_number AS customer_mobile,
            CASE WHEN JSON_VALID(o.address_json)
                 THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.apartment_code'))
                 ELSE NULL END AS apartment_code,
            CASE WHEN JSON_VALID(o.address_json)
                 THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.apartment_name'))
                 ELSE NULL END AS apartment_name,
            CASE WHEN JSON_VALID(o.address_json)
                 THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.division_label'))
                 ELSE NULL END AS division_label,
            CASE WHEN JSON_VALID(o.address_json)
                 THEN JSON_UNQUOTE(JSON_EXTRACT(o.address_json, '$.full_address'))
                 ELSE NULL END AS full_address
        FROM orders o
        LEFT JOIN customers c ON c.customer_id = o.customer_id
        WHERE o.delivery_boy_id = ?
          AND o.status <> 'cancelled'
          AND o.status <> 'delivered'
          AND o.delivery_mode = 'delivery'
          AND o.created_at BETWEEN ? AND ?
        ORDER BY o.id ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$fromBoyId, $menu['start_at'], $menu['end_at']]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $groups = [];

    foreach ($rows as $r) {
        $type = $r['address_type'] ?: 'apartment';

        if ($type === 'individual_house') {
            $addr = trim((string)($r['full_address'] ?? ''));
            if ($addr === '') continue;

            $code  = 'IH_' . substr(md5($addr), 0, 12);
            $div   = '';
            $name  = $addr;
            $isIH  = true;
        } else {
            $code = trim((string)($r['apartment_code'] ?? ''));
            if ($code === '') continue;

            $div  = trim((string)($r['division_label'] ?? ''));
            $name = $r['apartment_name'] ?: $code;
            $isIH = false;
        }

        $rowKey = $code . '|' . $div;

        if (!isset($groups[$rowKey])) {
            $groups[$rowKey] = [
                'row_key'         => $rowKey,
                'address_type'    => $isIH ? 'individual_house' : 'apartment',
                'apartment_code'  => $code,
                'apartment_name'  => $name,
                'division_label'  => $div,
                'pending_count'   => 0,
                'is_individual'   => $isIH,
                'customers'       => [],
            ];
        }

        $groups[$rowKey]['pending_count']++;

        $custKey = (string)$r['customer_id'];
        if (!isset($groups[$rowKey]['customers'][$custKey])) {
            $groups[$rowKey]['customers'][$custKey] = [
                'name'        => $r['customer_name']   ?: '—',
                'mobile'      => $r['customer_mobile'] ?: '—',
                'order_count' => 0,
            ];
        }
        $groups[$rowKey]['customers'][$custKey]['order_count']++;
    }

    $out = [];
    foreach ($groups as $g) {
        $g['customers'] = array_values($g['customers']);
        usort($g['customers'], fn($a, $b) => strcasecmp($a['name'], $b['name']));
        $out[] = $g;
    }

    /* Apartments first (by name, then block), individual houses after (by customer) */
    usort($out, function ($a, $b) {
        if ($a['is_individual'] !== $b['is_individual']) {
            return $a['is_individual'] ? 1 : -1;
        }
        if ($a['is_individual']) {
            return strcasecmp($a['customers'][0]['name'], $b['customers'][0]['name']);
        }
        return strnatcasecmp($a['apartment_name'], $b['apartment_name'])
            ?: strcmp($a['apartment_code'], $b['apartment_code'])
            ?: strnatcasecmp($a['division_label'], $b['division_label']);
    });

    jsonResponse(true, 'OK', $out);
} catch (PDOException $e) {
    jsonResponse(false, 'Failed to load apartments: ' . $e->getMessage());
}
