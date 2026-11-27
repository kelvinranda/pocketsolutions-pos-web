<?php
/** GET — the full catalogue for this till's company + branch (products, groups, tax, units, payment methods). */
require __DIR__ . '/_bootstrap.php';
$till = apiTill($conn);
$data = psDtCatalogue($conn, $till);
$data['catalogue_hash'] = hash('sha256', json_encode([$data['products'], $data['button_groups'], $data['tax_rates'], $data['units'], $data['tax_enforcement'], $data['cash_out_approval_limit'] ?? null, $data['till_add_customers'] ?? null,
    // 2026-11-27: the company switches too — without them, turning one on here never reached a till whose products had not changed.
    $data['payment_methods'] ?? null, $data['picking_slip'] ?? null, $data['order_numbers'] ?? null, $data['dine_option'] ?? null,
    $data['split_currency'] ?? null, $data['split_payment'] ?? null, $data['role_permissions'] ?? null]));
apiRespond(['success' => true] + $data);
