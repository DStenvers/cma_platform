<?php
/**
 * API endpoint for changing user password
 */

declare(strict_types=1);

use App\Library\Database;
use App\Library\Request;
use Cma\SecurityHelper;
use Cma\Wachtwoord;

require_once __DIR__ . '/../bootstrap.inc';

header('Content-Type: application/json');

// Check if logged in
$userId = SecurityHelper::getCurrentUserId();
if (empty($userId)) {
    echo json_encode(['success' => false, 'message' => 'Niet ingelogd']);
    exit;
}

// Get POST data
$oldPwd = Request::post('old_password', '');
$newPwd = Request::post('new_password', '');

if (empty($oldPwd)) {
    echo json_encode(['success' => false, 'message' => 'Vul het oude wachtwoord in']);
    exit;
}

if (empty($newPwd)) {
    echo json_encode(['success' => false, 'message' => 'Vul het nieuwe wachtwoord in']);
    exit;
}

// Het oude wachtwoord controleren en het nieuwe als hash bewaren (Cma\Wachtwoord).
$rij = Database::fetchOne('SELECT userPassword FROM tblUsers WHERE ID = ?', [(int) $userId], Database::getConnection('users'));
if (!$rij || !Wachtwoord::klopt((string) $oldPwd, $rij['userPassword'] ?? null)) {
    echo json_encode(['success' => false, 'message' => 'Het oude wachtwoord klopt niet']);
    exit;
}
Database::executeOn('users', 'UPDATE tblUsers SET userPassword = ? WHERE ID = ?', [Wachtwoord::maak((string) $newPwd), (int) $userId]);
echo json_encode(['success' => true, 'message' => 'Wachtwoord is gewijzigd']);
