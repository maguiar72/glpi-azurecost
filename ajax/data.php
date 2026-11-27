<?php

use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\Query;

Session::checkRight(Cost::$rightname, READ);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$routes = ['state', 'data', 'detail', 'variation', 'budgets', 'commitments', 'coverage', 'resources', 'tags', 'savings'];
$route = (string) ($_GET['r'] ?? '');
if (!in_array($route, $routes, true)) {
    http_response_code(404);
    echo json_encode(['error' => 'not found']);
    return;
}
try {
    echo json_encode(Query::$route($_GET), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid parameter']);
}
