<?php

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\Focus;

// Import of FOCUS cost files, in two steps: the files are read and summarised (nothing is written),
// then the administrator confirms. The uploaded files wait in the temporary folder of GLPI meanwhile.
Session::checkRight(Config::RIGHT, UPDATE);

$base = GLPI_TMP_DIR . '/azurecost-import';
$back = Cost::url('front/config.form.php');
$forget = static function () use ($base): void {
    $state = $_SESSION['azurecost_import'] ?? [];
    unset($_SESSION['azurecost_import']);
    foreach (array_keys($state['files'] ?? []) as $file) {
        if (str_starts_with((string) realpath($file), (string) realpath($base) . '/')) {
            @unlink($file);
        }
    }
};
$leave = static function (string $message, int $type) use ($back): void {
    Session::addMessageAfterRedirect(htmlescape($message), false, $type);
    Html::redirect($back);
};
foreach (is_dir($base) ? (glob($base . '/*') ?: []) : [] as $stale) {
    if (is_file($stale) && filemtime($stale) < time() - 3600) {
        @unlink($stale);
    }
}

if (isset($_POST['cancel'])) {
    $forget();
    $leave(__('Import canceled.', 'azurecost'), INFO);
}

if (isset($_POST['confirm'])) {
    $files = array_filter($_SESSION['azurecost_import']['files'] ?? [], static fn ($label, $path) => is_file($path), ARRAY_FILTER_USE_BOTH);
    if (!$files) {
        $forget();
        $leave(__('The preview expired: select the files again.', 'azurecost'), ERROR);
    }
    set_time_limit(300);
    try {
        foreach (Focus::describe(Focus::import($files)) as $line) {
            Session::addMessageAfterRedirect(htmlescape($line), false, INFO);
        }
    } catch (InvalidArgumentException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    $forget();
    Html::redirect($back);
}

// step 1: keep the files and show what the import would do
$forget();
$files = [];
$upload = $_FILES['focus'] ?? null;
if (!is_dir($base)) {
    mkdir($base, 0700, true);
}
foreach (is_array($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : [] as $i => $tmp) {
    $name = basename((string) $upload['name'][$i]);
    if ($upload['error'][$i] === UPLOAD_ERR_NO_FILE) {
        continue;
    }
    $kept = $base . '/' . bin2hex(random_bytes(8));
    if ($upload['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($tmp) || !move_uploaded_file($tmp, $kept)) {
        $_SESSION['azurecost_import'] = ['files' => $files];
        $forget();
        $leave(sprintf(__('Upload failed: %s (check the size limit).', 'azurecost'), $name), ERROR);
    }
    $files[$kept] = $name;
}
$_SESSION['azurecost_import'] = ['files' => $files];
if (!$files) {
    $leave(__('No file selected.', 'azurecost'), ERROR);
}
set_time_limit(300);
try {
    $lines = Focus::describe(Focus::import($files, true));
} catch (InvalidArgumentException $e) {
    $forget();
    $leave($e->getMessage(), ERROR);
}

Html::header(Config::title(), '', Config::menuSection(), Cost::class);
TemplateRenderer::getInstance()->display('@azurecost/import_preview.html.twig', [
    'lines' => $lines,
    'action' => Cost::url('front/import.form.php'),
    'css_url' => Cost::url('css/azurecost.css') . '?v=' . PLUGIN_AZURECOST_VERSION,
]);
Html::footer();
