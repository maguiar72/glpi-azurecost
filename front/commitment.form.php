<?php

use GlpiPlugin\Azurecost\Cost;
use GlpiPlugin\Azurecost\Query;

// Links, unlinks or creates a commitment from the "Azure Cost" tab of a GLPI contract.
Session::checkRight(Cost::$rightname, UPDATE);

$contract = new Contract();
$contracts_id = (int) ($_POST['contracts_id'] ?? 0);
if (!$contract->getFromDB($contracts_id) || !$contract->can($contracts_id, UPDATE)) {
    throw new Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
}
try {
    if (isset($_POST['create'])) {
        $id = Query::saveCommitment(
            0,
            (string) ($_POST['name'] ?? ''),
            (float) ($_POST['amount'] ?? 0),
            ((string) ($_POST['start'] ?? '')) ?: null,
            ((string) ($_POST['end'] ?? '')) ?: null
        );
        Query::linkCommitment($id, $contracts_id);
    } elseif (isset($_POST['link'])) {
        Query::linkCommitment((int) ($_POST['commitment_id'] ?? 0), $contracts_id);
    } elseif (isset($_POST['unlink'])) {
        Query::linkCommitment((int) ($_POST['commitment_id'] ?? 0), 0, $contracts_id);
    }
} catch (InvalidArgumentException $e) {
    Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
}
Html::back();
