<?php

use GlpiPlugin\Azurecost\Collector;
use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\Link;
use GlpiPlugin\Azurecost\Query;

Session::checkRight(Cost::$rightname, UPDATE);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$fail = static function (int $code, string $message): void {
    http_response_code($code);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $fail(405, 'POST required');
    return;
}
$body = json_decode((string) file_get_contents('php://input', false, null, 0, 8192), true);
if (!is_array($body)) {
    $fail(400, 'invalid JSON');
    return;
}
$number = static fn ($v): ?float => ($v === null || $v === '') ? null : (is_numeric($v) ? (float) $v : throw new InvalidArgumentException(__('Amount out of range.', 'azurecost')));
try {
    switch ((string) ($body['action'] ?? '')) {
        case 'budget':
            Query::saveBudget((string) ($body['subscription'] ?? ''), $number($body['amount'] ?? null));
            break;
        case 'commitment':
            Query::saveCommitment(
                (int) ($body['id'] ?? 0),
                (string) ($body['name'] ?? ''),
                (float) ($number($body['amount'] ?? null) ?? 0),
                ((string) ($body['start'] ?? '')) ?: null,
                ((string) ($body['end'] ?? '')) ?: null
            );
            break;
        case 'link':
            Link::set((string) ($body['resource'] ?? ''), (string) ($body['itemtype'] ?? ''), (int) ($body['items_id'] ?? 0));
            break;
        case 'collect':
            Session::checkRight(Config::RIGHT, UPDATE);
            if (!Collector::configured()) {
                throw new InvalidArgumentException(__('The Azure connection is not configured.', 'azurecost'));
            }
            if (Collector::paused()) {
                throw new InvalidArgumentException(__('The collection is paused.', 'azurecost'));
            }
            Collector::request(!empty($body['full']));
            break;
        case 'commitment_delete':
            Query::deleteCommitment((int) ($body['id'] ?? 0));
            break;
        default:
            $fail(400, 'unknown action');
            return;
    }
    echo json_encode(['status' => 'ok']);
} catch (InvalidArgumentException $e) {
    $fail(400, $e->getMessage());
}
