<?php

use GlpiPlugin\Azurecost\Collector;
use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\Demo;

// Administrative actions of the settings screen: connection test, collection control, demonstration data.
Session::checkRight(Config::RIGHT, UPDATE);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = static function (array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $reply(['error' => 'POST required'], 405);
    return;
}
$body = json_decode((string) file_get_contents('php://input', false, null, 0, 16384), true);
if (!is_array($body)) {
    $reply(['error' => 'invalid JSON'], 400);
    return;
}
$text = static fn (string $key): ?string => is_string($body[$key] ?? null) ? mb_substr($body[$key], 0, 500) : null;

switch ((string) ($body['action'] ?? '')) {
    case 'test':
        // values typed in the form (not saved yet) take precedence over the stored ones
        $reply((new Collector())->probe($text('tenant'), $text('client_id'), $text('client_secret')));
        return;
    case 'status':
        $reply(Collector::status());
        return;
    case 'collect':
        if (!Collector::configured()) {
            $reply(['error' => __('The Azure connection is not configured.', 'azurecost')], 400);
            return;
        }
        if (Collector::paused()) {
            $reply(['error' => __('The collection is paused.', 'azurecost')], 400);
            return;
        }
        Collector::request(!empty($body['full']));
        $reply(['status' => 'ok', 'message' => __('Collection requested. It starts within five minutes.', 'azurecost')] + Collector::status());
        return;
    case 'cancel':
        $done = Collector::cancel();
        $reply(['status' => 'ok', 'message' => $done ? __('Collection canceled.', 'azurecost') : __('There was no collection in progress.', 'azurecost')] + Collector::status());
        return;
    case 'demo_load':
        if (Demo::hasRealData() && empty($body['force'])) {
            $reply(['error' => __('There is collected data. Confirm that it can be replaced.', 'azurecost'), 'needs_force' => true], 409);
            return;
        }
        Collector::cancel();
        $n = Demo::load(14, (string) Config::get('currency') ?: 'USD');
        $reply(['status' => 'ok', 'message' => sprintf(__('Demonstration data loaded: %d cost rows.', 'azurecost'), $n)]);
        return;
    case 'demo_clear':
        $done = Demo::clear();
        $reply(['status' => 'ok', 'message' => $done ? __('Demonstration data removed.', 'azurecost') : __('There is no demonstration data to remove.', 'azurecost')]);
        return;
    default:
        $reply(['error' => 'unknown action'], 400);
}
