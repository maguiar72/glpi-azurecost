<?php

use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\Query;

Session::checkRight(Cost::$rightname, READ);

try {
    $rows = Query::export($_GET);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo 'invalid parameter';
    return;
}
$delimiter = (string) ($_SESSION['glpicsv_delimiter'] ?? ';') ?: ';';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="azure-cost-' . date('Y-m-d') . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
foreach ($rows as $row) {
    fputcsv($out, $row, $delimiter, '"', '');
}
fclose($out);
