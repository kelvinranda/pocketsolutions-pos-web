<?php
/**
 * 2026-11-28 — Customers import (import_customers.php), built like the items import.
 *
 * Flow: download the template (or the company's customers) → upload CSV / Excel → preview with each row marked
 * New, Update, No change or Problem → confirm → each good row is saved through psCreateCustomer / psUpdateCustomer
 * (same validation, duplicate checks, company scope and customer_audit trail as the Create / Edit customer pages,
 * with audit source IMPORT). Row by row, like the items import: a bad row never stops the good ones.
 *
 * Matching (within the signed-in company only — customers are per company, not per branch):
 *   1. Customer Code, when filled in: must be one of this company's customers, otherwise the row is a problem
 *      (codes are allocated by the system, never made up by a sheet).
 *   2. Otherwise Phone (compared digits-only, like the duplicate check on Create customer).
 *   No match → a new customer with a new CUS-###### code.
 * On an update a blank cell (or a missing column) keeps what the customer already has; it never clears a field.
 * Status is never changed by the import (new customers are Active).
 *
 * Balances, credit limits and accounts are NOT imported. They live on Customer Accounts (customer_accounts and its
 * ledger), whose opening balance is a one-time, audited posting done on the account itself. Columns such as
 * "Credit Limit", "Opening Balance" or "Balance" are listed in the preview as ignored.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/customer_master.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

const PS_CUST_IMPORT_MAX_ROWS = 5000;

/** Column headings in template order: field => heading. */
function psCustImportColumns(): array
{
    return [
        'customer_code' => 'Customer Code',
        'customer_type' => 'Customer Type',
        'first_name' => 'First Name',
        'last_name' => 'Last Name',
        'business_name' => 'Business Name',
        'phone' => 'Phone',
        'email' => 'Email',
        'national_id' => 'National ID',
        'address' => 'Address',
        'notes' => 'Notes',
    ];
}

/** Other spellings people use for the same headings. */
function psCustImportHeaderAliases(): array
{
    return [
        'customer code' => 'customer_code', 'code' => 'customer_code', 'customer id' => 'customer_code',
        'customer type' => 'customer_type', 'type' => 'customer_type',
        'first name' => 'first_name', 'firstname' => 'first_name',
        'last name' => 'last_name', 'lastname' => 'last_name', 'surname' => 'last_name',
        'business name' => 'business_name', 'business' => 'business_name', 'company' => 'business_name', 'company name' => 'business_name',
        'phone' => 'phone', 'phone number' => 'phone', 'mobile' => 'phone', 'cell' => 'phone', 'contact' => 'phone', 'telephone' => 'phone',
        'email' => 'email', 'email address' => 'email', 'e-mail' => 'email',
        'national id' => 'national_id', 'id number' => 'national_id', 'national id number' => 'national_id',
        'address' => 'address', 'physical address' => 'address',
        'notes' => 'notes', 'note' => 'notes', 'comments' => 'notes',
    ];
}

/** Headings that look like money / accounts: not imported, and the preview says so. */
function psCustImportIgnoredMoneyHeader(string $h): bool
{
    return (bool)preg_match('/credit|limit|balance|opening|owed|debt|account|loyalty|points/', $h);
}

function psCustImportNormalizeHeader($value): string
{
    $value = strtolower(trim((string)$value));
    $value = preg_replace('/[\s_]+/', ' ', $value);
    return is_string($value) ? $value : '';
}

function psCustImportScalar($value): string
{
    if ($value === null) {
        return '';
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_float($value)) {
        $text = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        return $text === '' ? '0' : $text;
    }
    return trim((string)$value);
}

/**
 * Read an uploaded CSV / Excel file into rows of cells (0-based). Each cell is ['v' => string, 'num' => bool]
 * — num marks a cell Excel stored as a number (a phone like that has lost its leading 0 or +).
 *
 * @return array{ok:bool,rows?:array<int,array<int,array{v:string,num:bool}>>,error?:string}
 */
function psCustImportReadFile(string $path, string $originalName): array
{
    if ($path === '' || !is_file($path)) {
        return ['ok' => false, 'error' => 'No file was uploaded.'];
    }
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $head = (string)@file_get_contents($path, false, null, 0, 8);
    $isZip = strncmp($head, "PK", 2) === 0;
    $isOle = strncmp($head, "\xD0\xCF", 2) === 0;
    if ($isZip || $isOle || in_array($ext, ['xlsx', 'xls'], true)) {
        try {
            $reader = IOFactory::createReader($isZip ? 'Xlsx' : ($isOle ? 'Xls' : ($ext === 'xls' ? 'Xls' : 'Xlsx')));
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($path)->getActiveSheet();
            $rows = [];
            foreach ($sheet->getRowIterator() as $r) {
                $cells = [];
                $it = $r->getCellIterator();
                $it->setIterateOnlyExistingCells(false);
                foreach ($it as $cell) {
                    $raw = $cell->getValue();
                    $cells[] = ['v' => psCustImportScalar($raw), 'num' => is_int($raw) || is_float($raw)];
                }
                $rows[$r->getRowIndex()] = $cells;
                if (count($rows) > PS_CUST_IMPORT_MAX_ROWS + 50) {
                    break;
                }
            }
            return ['ok' => true, 'rows' => $rows];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'The Excel file could not be read. Save it as .xlsx or .csv and try again.'];
        }
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return ['ok' => false, 'error' => 'The file is empty.'];
    }
    $raw = preg_replace("/^\xEF\xBB\xBF/", '', $raw);
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }
    $first = strtok($raw, "\r\n");
    $delims = [',' => substr_count((string)$first, ','), ';' => substr_count((string)$first, ';'), "\t" => substr_count((string)$first, "\t")];
    arsort($delims);
    $delim = (string)array_key_first($delims);
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $raw);
    rewind($fh);
    $rows = [];
    $n = 0;
    while (($cells = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
        $n++;
        if ($cells === [null]) {
            continue;
        }
        $rows[$n] = array_map(static function ($c) {
            return ['v' => trim((string)$c), 'num' => false];
        }, $cells);
        if (count($rows) > PS_CUST_IMPORT_MAX_ROWS + 50) {
            break;
        }
    }
    fclose($fh);
    return ['ok' => true, 'rows' => $rows];
}

/**
 * Turn file rows into import records: find the heading row, map the columns, keep the data rows.
 *
 * @return array{ok:bool,error?:string,records?:array<int,array>,ignored?:array<int,string>,money_ignored?:array<int,string>}
 */
function psCustImportRecords(array $rows): array
{
    $aliases = psCustImportHeaderAliases();
    $map = null;
    $headerRow = 0;
    $ignored = [];
    $money = [];
    foreach ($rows as $rowNo => $cells) {
        $hits = [];
        foreach ($cells as $i => $c) {
            $h = psCustImportNormalizeHeader($c['v']);
            if (isset($aliases[$h]) && !in_array($aliases[$h], $hits, true)) {
                $hits[$i] = $aliases[$h];
            }
        }
        if (count($hits) >= 2 && (in_array('phone', $hits, true) || in_array('first_name', $hits, true)
            || in_array('business_name', $hits, true) || in_array('customer_code', $hits, true))) {
            $map = $hits;
            $headerRow = (int)$rowNo;
            foreach ($cells as $i => $c) {
                $h = trim($c['v']);
                if ($h === '' || isset($hits[$i])) {
                    continue;
                }
                if (psCustImportIgnoredMoneyHeader(psCustImportNormalizeHeader($h))) {
                    $money[] = $h;
                } else {
                    $ignored[] = $h;
                }
            }
            break;
        }
        if ((int)$rowNo > 20) {
            break;
        }
    }
    if ($map === null) {
        return ['ok' => false, 'error' => 'No heading row was found. The first row should have headings such as First Name, Last Name, Phone (download the template).'];
    }
    $records = [];
    foreach ($rows as $rowNo => $cells) {
        if ((int)$rowNo <= $headerRow) {
            continue;
        }
        $rec = ['row' => (int)$rowNo, 'present' => [], 'num_phone' => false];
        $any = false;
        foreach ($map as $i => $field) {
            $v = isset($cells[$i]) ? (string)$cells[$i]['v'] : '';
            $rec['present'][$field] = true;
            $rec[$field] = $v;
            if ($v !== '') {
                $any = true;
            }
            if ($field === 'phone' && $v !== '' && !empty($cells[$i]['num'])) {
                $rec['num_phone'] = true;
            }
        }
        if ($any) {
            $records[] = $rec;
        }
    }
    if (count($records) > PS_CUST_IMPORT_MAX_ROWS) {
        return ['ok' => false, 'error' => 'The file has more than ' . PS_CUST_IMPORT_MAX_ROWS . ' customers. Split it into smaller files.'];
    }
    return ['ok' => true, 'records' => $records, 'ignored' => $ignored, 'money_ignored' => $money];
}

/** Customer type from the sheet: Individual / Business (or I / B), or guessed from the names when blank. */
function psCustImportType(string $raw, array $rec, ?array $existing): array
{
    $t = strtoupper(trim($raw));
    if ($t === '') {
        if ($existing) {
            return ['ok' => true, 'value' => strtoupper((string)$existing['customer_type'])];
        }
        $hasPerson = trim((string)($rec['first_name'] ?? '')) !== '' || trim((string)($rec['last_name'] ?? '')) !== '';
        $hasBiz = trim((string)($rec['business_name'] ?? '')) !== '';
        return ['ok' => true, 'value' => ($hasBiz && !$hasPerson) ? PS_CUSTOMER_TYPE_BUSINESS : PS_CUSTOMER_TYPE_INDIVIDUAL];
    }
    if (in_array($t, ['I', 'IND', 'INDIVIDUAL', 'PERSON', 'PERSONAL'], true)) {
        return ['ok' => true, 'value' => PS_CUSTOMER_TYPE_INDIVIDUAL];
    }
    if (in_array($t, ['B', 'BUS', 'BUSINESS', 'COMPANY', 'CORPORATE'], true)) {
        return ['ok' => true, 'value' => PS_CUSTOMER_TYPE_BUSINESS];
    }
    return ['ok' => false, 'error' => 'Customer Type must be Individual or Business.'];
}

/** This company's customers, indexed for matching and duplicate checks. */
function psCustImportCompanyIndex(mysqli $conn): array
{
    $idx = ['byId' => [], 'byCode' => [], 'byPhone' => [], 'byEmail' => [], 'byNid' => [], 'byBiz' => []];
    $res = mysqli_query($conn, 'SELECT * FROM customer_master WHERE ' . psCustomerCompanySql($conn));
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $id = (int)$row['id'];
        $idx['byId'][$id] = $row;
        $idx['byCode'][strtoupper(trim((string)$row['customer_code']))] = $id;
        $p = psNormalizePhoneKey((string)$row['phone']);
        if ($p !== '' && !isset($idx['byPhone'][$p])) {
            $idx['byPhone'][$p] = $id;
        }
        $e = psNormalizeEmailKey((string)$row['email']);
        if ($e !== '') {
            $idx['byEmail'][$e] = $id;
        }
        $n = strtoupper(trim((string)($row['national_id'] ?? '')));
        if ($n !== '') {
            $idx['byNid'][$n] = $id;
        }
        if (strtoupper((string)$row['customer_type']) === PS_CUSTOMER_TYPE_BUSINESS) {
            $b = psNormalizeBusinessNameKey((string)($row['business_name'] ?? ''));
            if ($b !== '') {
                $idx['byBiz'][$b] = $id;
            }
        }
    }
    return $idx;
}

/**
 * Work out what each record would do, without saving anything.
 * Each plan row: row, action (new|update|same|error), problems[], warnings[], id, code, name, data (payload), changes[].
 *
 * @return array{rows:array<int,array>,counts:array<string,int>}
 */
function psCustImportPlan(mysqli $conn, array $records): array
{
    $idx = psCustImportCompanyIndex($conn);
    $fields = array_keys(psCustImportColumns());
    $seen = ['code' => [], 'phone' => [], 'email' => [], 'nid' => [], 'biz' => [], 'id' => []];
    $out = [];
    $counts = ['new' => 0, 'update' => 0, 'same' => 0, 'error' => 0];
    foreach ($records as $rec) {
        $p = ['row' => (int)$rec['row'], 'action' => 'error', 'problems' => [], 'warnings' => [], 'id' => 0, 'code' => '',
            'name' => '', 'data' => null, 'changes' => []];
        $code = strtoupper(trim((string)($rec['customer_code'] ?? '')));
        $phoneKey = psNormalizePhoneKey((string)($rec['phone'] ?? ''));
        $existing = null;
        if ($code !== '') {
            if (!isset($idx['byCode'][$code])) {
                $p['problems'][] = 'Customer Code ' . $code . ' is not one of this company\'s customers. Leave it blank for a new customer.';
            } else {
                $existing = $idx['byId'][$idx['byCode'][$code]];
                if ($phoneKey !== '' && isset($idx['byPhone'][$phoneKey]) && $idx['byPhone'][$phoneKey] !== (int)$existing['id']) {
                    $other = $idx['byId'][$idx['byPhone'][$phoneKey]];
                    $p['problems'][] = 'Phone belongs to another customer (' . $other['customer_code'] . ').';
                }
            }
        } elseif ($phoneKey !== '' && isset($idx['byPhone'][$phoneKey])) {
            $existing = $idx['byId'][$idx['byPhone'][$phoneKey]];
        }
        if (!empty($rec['num_phone'])) {
            $p['warnings'][] = 'Phone was saved as a number in Excel, so a leading 0 or + may be missing. Format the Phone column as Text.';
        }

        $type = psCustImportType((string)($rec['customer_type'] ?? ''), $rec, $existing);
        if (!$type['ok']) {
            $p['problems'][] = $type['error'];
        }
        // Build the payload: sheet value, or (for an update) what the customer already has when the cell is blank.
        $data = ['customer_type' => $type['ok'] ? $type['value'] : PS_CUSTOMER_TYPE_INDIVIDUAL];
        foreach ($fields as $f) {
            if ($f === 'customer_code' || $f === 'customer_type') {
                continue;
            }
            $v = trim((string)($rec[$f] ?? ''));
            if ($v === '' && $existing) {
                $v = (string)($existing[$f] ?? '');
            }
            $data[$f] = $v;
        }
        $valid = psValidateCustomerPayload($data);
        if (!$valid['ok']) {
            $p['problems'][] = (string)$valid['error'];
        }
        $v = $valid['ok'] ? $valid['value'] : null;
        $myId = $existing ? (int)$existing['id'] : 0;

        if ($v) {
            // Clashes with other customers of this company (same checks as Create / Edit customer).
            $k = psNormalizePhoneKey((string)$v['phone']);
            if ($code === '' && $k !== '' && isset($idx['byPhone'][$k]) && $idx['byPhone'][$k] !== $myId) {
                $p['problems'][] = 'Phone belongs to another customer (' . $idx['byId'][$idx['byPhone'][$k]]['customer_code'] . ').';
            }
            $e = psNormalizeEmailKey((string)$v['email']);
            if ($e !== '' && isset($idx['byEmail'][$e]) && $idx['byEmail'][$e] !== $myId) {
                $p['problems'][] = 'Email belongs to another customer (' . $idx['byId'][$idx['byEmail'][$e]]['customer_code'] . ').';
            }
            $n = strtoupper(trim((string)($v['national_id'] ?? '')));
            if ($n !== '' && isset($idx['byNid'][$n]) && $idx['byNid'][$n] !== $myId) {
                $p['problems'][] = 'National ID belongs to another customer (' . $idx['byId'][$idx['byNid'][$n]]['customer_code'] . ').';
            }
            $b = $v['customer_type'] === PS_CUSTOMER_TYPE_BUSINESS ? psNormalizeBusinessNameKey((string)($v['business_name'] ?? '')) : '';
            if ($b !== '' && isset($idx['byBiz'][$b]) && $idx['byBiz'][$b] !== $myId) {
                $p['problems'][] = 'A business customer with this name already exists (' . $idx['byId'][$idx['byBiz'][$b]]['customer_code'] . ').';
            }
            // Clashes with earlier rows of the same file.
            foreach ([['id', $myId > 0 ? (string)$myId : '', 'This customer is already on row %d of the file.'],
                      ['phone', $k, 'The same phone is already on row %d of the file.'],
                      ['email', $e, 'The same email is already on row %d of the file.'],
                      ['nid', $n, 'The same National ID is already on row %d of the file.'],
                      ['biz', $b, 'The same business name is already on row %d of the file.']] as [$kind, $key, $msg]) {
                if ($key === '') {
                    continue;
                }
                if (isset($seen[$kind][$key])) {
                    $p['problems'][] = sprintf($msg, $seen[$kind][$key]);
                }
            }
        }

        $p['name'] = $v ? psCustomerDisplayName($v) : trim(((string)($rec['first_name'] ?? '')) . ' ' . ((string)($rec['last_name'] ?? '')) . ' ' . ((string)($rec['business_name'] ?? '')));
        if ($existing) {
            $p['id'] = $myId;
            $p['code'] = (string)$existing['customer_code'];
        }
        if ($p['problems'] === [] && $v) {
            $p['data'] = $v;
            if ($existing) {
                foreach (['customer_type', 'first_name', 'last_name', 'business_name', 'phone', 'email', 'national_id', 'address', 'notes'] as $f) {
                    if ((string)($existing[$f] ?? '') !== (string)($v[$f] ?? '')) {
                        $p['changes'][] = $f;
                    }
                }
                $p['action'] = $p['changes'] === [] ? 'same' : 'update';
            } else {
                $p['action'] = 'new';
            }
            // Only rows that will be saved claim their keys for later rows.
            foreach (['id' => $myId > 0 ? (string)$myId : '', 'phone' => psNormalizePhoneKey((string)$v['phone']),
                      'email' => psNormalizeEmailKey((string)$v['email']), 'nid' => strtoupper(trim((string)($v['national_id'] ?? ''))),
                      'biz' => $v['customer_type'] === PS_CUSTOMER_TYPE_BUSINESS ? psNormalizeBusinessNameKey((string)($v['business_name'] ?? '')) : ''] as $kind => $key) {
                if ($key !== '') {
                    $seen[$kind][$key] = (int)$rec['row'];
                }
            }
        }
        $counts[$p['action']]++;
        $out[] = $p;
    }
    return ['rows' => $out, 'counts' => $counts];
}

/**
 * Save the plan's New and Update rows. The plan is rebuilt from the records first, so anything that changed since
 * the preview is checked again. Returns the counts and the rows that failed.
 *
 * @return array{ok:bool,error?:string,created:int,updated:int,same:int,failed:array<int,array{row:int,error:string}>,skipped:int}
 */
function psCustImportApply(mysqli $conn, array $records): array
{
    $res = ['ok' => true, 'created' => 0, 'updated' => 0, 'same' => 0, 'skipped' => 0, 'failed' => []];
    if (psSessionCustomerUser() === '') {
        return ['ok' => false, 'error' => 'You must be signed in to import customers.'] + $res;
    }
    if (psCustomerCompany($conn) === '') {
        return ['ok' => false, 'error' => 'Select a company before importing customers.'] + $res;
    }
    $plan = psCustImportPlan($conn, $records);
    foreach ($plan['rows'] as $p) {
        if ($p['action'] === 'error') {
            $res['skipped']++;
            continue;
        }
        if ($p['action'] === 'same') {
            $res['same']++;
            continue;
        }
        if ($p['action'] === 'new') {
            $r = psCreateCustomer($conn, $p['data'], PS_CUSTOMER_AUDIT_SOURCE_IMPORT);
            if (!empty($r['ok'])) {
                $res['created']++;
            } else {
                $res['failed'][] = ['row' => $p['row'], 'error' => (string)($r['error'] ?? 'Not saved.')];
            }
            continue;
        }
        $r = psUpdateCustomer($conn, (int)$p['id'], $p['data'], PS_CUSTOMER_AUDIT_SOURCE_IMPORT);
        if (!empty($r['ok'])) {
            if (!empty($r['changed'])) {
                $res['updated']++;
            } else {
                $res['same']++;
            }
        } else {
            $res['failed'][] = ['row' => $p['row'], 'error' => (string)($r['error'] ?? 'Not saved.')];
        }
    }
    if (function_exists('psSecurityAudit')) {
        psSecurityAudit($conn, 'CUSTOMER_IMPORT', [
            'summary' => 'Customers import: ' . $res['created'] . ' new, ' . $res['updated'] . ' updated, ' . $res['same'] . ' unchanged, '
                . $res['skipped'] . ' with problems skipped, ' . count($res['failed']) . ' failed',
            'target_type' => 'customer_master',
            'target_id' => psCustomerCompany($conn),
        ]);
    }
    return $res;
}

/**
 * Build the template (empty, with two example rows) or the company's customers as an .xlsx spreadsheet.
 * Every cell is written as text, so phone numbers keep their leading 0 / +.
 */
function psCustImportSpreadsheet(mysqli $conn, bool $withCustomers): Spreadsheet
{
    $book = new Spreadsheet();
    $sheet = $book->getActiveSheet();
    $sheet->setTitle('Customers');
    $cols = array_values(psCustImportColumns());
    foreach ($cols as $i => $h) {
        $sheet->setCellValueExplicit([$i + 1, 1], $h, DataType::TYPE_STRING);
        $sheet->getColumnDimensionByColumn($i + 1)->setWidth($i === 8 || $i === 9 ? 36 : 18);
    }
    $sheet->getStyle('A1:J1')->getFont()->setBold(true);
    $sheet->getStyle('A:J')->getNumberFormat()->setFormatCode('@');
    $rows = [];
    if ($withCustomers) {
        $res = mysqli_query($conn, 'SELECT * FROM customer_master WHERE ' . psCustomerCompanySql($conn) . ' ORDER BY customer_code');
        while ($res && ($r = mysqli_fetch_assoc($res))) {
            $rows[] = [$r['customer_code'], psCustomerTypeLabel((string)$r['customer_type']), $r['first_name'], $r['last_name'],
                (string)($r['business_name'] ?? ''), $r['phone'], $r['email'], (string)($r['national_id'] ?? ''), $r['address'], (string)($r['notes'] ?? '')];
        }
    } else {
        $rows[] = ['', 'Individual', 'Tendai', 'Moyo', '', '0771234567', 'tendai@example.com', '63-123456-A-42', '12 Main Street, Harare', 'Example row: delete before importing'];
        $rows[] = ['', 'Business', '', '', 'Example Traders', '+263242700000', 'accounts@example.com', '', '5 Park Lane, Bulawayo', 'Example row: delete before importing'];
    }
    foreach ($rows as $n => $r) {
        foreach ($r as $i => $v) {
            $sheet->setCellValueExplicit([$i + 1, $n + 2], (string)$v, DataType::TYPE_STRING);
        }
    }
    $sheet->freezePane('A2');
    return $book;
}
