<?php
/**
 * API endpoint for changing user password
 */

declare(strict_types=1);

use App\Library\Database;
use App\Library\Request;
use App\Library\WachtwoordSterkte;
use Cma\SecurityHelper;
use Cma\Services\LoginCodeService;
use Cma\Wachtwoord;

require_once __DIR__ . '/../bootstrap.inc';

header('Content-Type: application/json');

// Check if logged in
$userId = SecurityHelper::getCurrentUserId();
if (empty($userId)) {
    echo json_encode(['success' => false, 'message' => 'Niet ingelogd']);
    exit;
}

if (\Cma\Services\SsoService::loggedInViaSso()) {
    echo json_encode(['success' => false, 'message' => 'Je bent ingelogd via Single Sign-On; de CMA heeft voor jou geen apart wachtwoord']);
    exit;
}

$oldPwd = (string) Request::post('old_password', '');
$newPwd = (string) Request::post('new_password', '');

// Net ingelogd met een inlogcode (wachtwoord vergeten, nieuwe beheerder): dan kent de gebruiker zijn oude wachtwoord niet.
$codeRij = LoginCodeService::rijVoorId((int) $userId);
$zonderOud = $oldPwd === '' && $codeRij !== null && LoginCodeService::magWachtwoordZonderOud($codeRij, time());

if ($oldPwd === '' && !$zonderOud) {
    echo json_encode(['success' => false, 'message' => 'Vul het oude wachtwoord in']);
    exit;
}
if ($newPwd === '') {
    echo json_encode(['success' => false, 'message' => 'Vul het nieuwe wachtwoord in']);
    exit;
}
// Even sterk als lib-password-strength in het scherm eist (instelling password_min_strength).
if (!WachtwoordSterkte::haalt($newPwd)) {
    echo json_encode(['success' => false, 'message' => WachtwoordSterkte::melding()]);
    exit;
}

// Het oude wachtwoord controleren en het nieuwe als hash bewaren (Cma\Wachtwoord).
if (!$zonderOud) {
    $rij = Database::fetchOne('SELECT userPassword FROM tblUsers WHERE ID = ?', [(int) $userId], Database::getConnection('users'));
    if (!$rij || !Wachtwoord::klopt($oldPwd, $rij['userPassword'] ?? null)) {
        echo json_encode(['success' => false, 'message' => 'Het oude wachtwoord klopt niet']);
        exit;
    }
}
Database::executeOn('users', 'UPDATE tblUsers SET userPassword = ? WHERE ID = ?', [Wachtwoord::maak($newPwd), (int) $userId]);
if ($zonderOud) {
    LoginCodeService::vergeetCode((int) $userId);
}
echo json_encode(['success' => true, 'message' => 'Wachtwoord is gewijzigd']);
