<?php

use GlpiPlugin\Azurecost\Config;
use GlpiPlugin\Azurecost\Focus;

// Upload of FOCUS cost files from the settings screen.
Session::checkRight(Config::RIGHT, UPDATE);

$files = [];
$upload = $_FILES['focus'] ?? null;
foreach (is_array($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : [] as $i => $tmp) {
    $name = basename((string) $upload['name'][$i]);
    if ($upload['error'][$i] === UPLOAD_ERR_NO_FILE) {
        continue;
    }
    if ($upload['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(__('Upload failed: %s (check the size limit).', 'azurecost'), $name)), false, ERROR);
        Html::back();
    }
    $files[$tmp] = $name;
}
if (!$files) {
    Session::addMessageAfterRedirect(__('No file selected.', 'azurecost'), false, ERROR);
    Html::back();
}
set_time_limit(300);
try {
    foreach (Focus::describe(Focus::import($files)) as $line) {
        Session::addMessageAfterRedirect(htmlescape($line), false, INFO);
    }
} catch (InvalidArgumentException $e) {
    Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
}
Html::back();
