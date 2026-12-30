<?php
/**
 * User Actions API
 *
 * Provides admin actions for user management:
 * - reset_password: Generate a temporary password
 * - login_as: Login as another user (with audit trail)
 */

declare(strict_types=1);

use App\Library\Cookie;
use App\Library\Database;
use App\Library\Response;
use Cma\SecurityHelper;
use Cma\Services\Logger;

require_once __DIR__ . '/../bootstrap.inc';

Response::setContentType('application/json');

// Get request data
$input = json_decode((string) file_get_contents('php://input'), true);
$action = $input['action'] ?? '';
$targetUserId = $input['userId'] ?? '';

// Get current user info
$currentUserId = SecurityHelper::getCurrentUserId();
$currentUserLevel = SecurityHelper::getUserLevel();

if (empty($currentUserId)) {
    Response::json(['error' => 'Niet ingelogd'], 401);
    exit;
}

// return_to_self is special - verify the original user was actually an admin
if ($action === 'return_to_self') {
    $originalUserId = SecurityHelper::getOriginalUserId();
    if (empty($originalUserId)) {
        Response::json(['error' => 'Je bent niet ingelogd als een andere gebruiker.']);
        exit;
    }
    // SECURITY: Verify the original user is actually an admin/developer
    // This prevents cookie manipulation attacks
    $conn = Database::getConnection('users');
    $originalUser = Database::fetchOne(
        "SELECT userLevel FROM tblUsers WHERE ID = ?",
        [$originalUserId],
        $conn
    );
    if (!$originalUser || (int)$originalUser['userLevel'] < SecurityHelper::LEVEL_ADMIN) {
        // Someone tried to manipulate the cookie - clear it and deny access
        SecurityHelper::setOriginalUserId('');
        Response::json(['error' => 'Ongeldige sessie'], 403);
        exit;
    }
} else {
    // Only admins and developers can use these actions
    if ($currentUserLevel < SecurityHelper::LEVEL_ADMIN) {
        Response::json(['error' => 'Geen toegang'], 403);
        exit;
    }
}

// return_to_self doesn't need a target user
if (empty($targetUserId) && $action !== 'return_to_self') {
    Response::json(['error' => 'Geen gebruiker opgegeven'], 400);
    exit;
}

// Get database connection
$conn = Database::getConnection('users');
if (!$conn) {
    Response::json(['error' => 'Database connectie mislukt'], 500);
    exit;
}

// Get target user info (not needed for return_to_self)
$targetUser = null;
$targetUserLevel = 0;
if ($action !== 'return_to_self' && !empty($targetUserId)) {
    $targetUser = Database::fetchOne("SELECT ID, userLogin, userFullName, userLevel, userGUID FROM tblUsers WHERE ID = ?", [$targetUserId], $conn);
    if (!$targetUser) {
        Response::json(['error' => 'Gebruiker niet gevonden'], 404);
        exit;
    }
    $targetUserLevel = (int)($targetUser['userLevel'] ?? 0);
}

switch ($action) {
    case 'reset_password':
        resetPassword($conn, $targetUserId, $targetUser, $currentUserId, $currentUserLevel);
        break;

    case 'login_as':
        loginAsUser($conn, $targetUserId, $targetUser, $currentUserId, $currentUserLevel);
        break;

    case 'return_to_self':
        returnToSelf($conn);
        break;

    default:
        Response::json(['error' => 'Ongeldige actie'], 400);
        exit;
}

/**
 * Reset a user's password
 */
function resetPassword($conn, $targetUserId, $targetUser, $currentUserId, $currentUserLevel) {
    $targetUserLevel = (int)($targetUser['userLevel'] ?? 0);

    // Admins can only reset passwords for regular users
    // Developers can reset for anyone
    if ($currentUserLevel < SecurityHelper::LEVEL_DEVELOPER && $targetUserLevel >= SecurityHelper::LEVEL_ADMIN) {
        Response::json(['error' => 'Je kunt alleen wachtwoorden resetten van gewone gebruikers.']);
        return;
    }

    // Tijdelijk wachtwoord, bewaard als hash (Cma\Wachtwoord): alleen de beheerder ziet het, nu, één keer.
    $tempPassword = \Cma\Wachtwoord::tijdelijk();
    $hashedPassword = \Cma\Wachtwoord::maak($tempPassword);

    // Update the password
    $result = Database::query(
        "UPDATE tblUsers SET userPassword = ? WHERE ID = ?",
        [$hashedPassword, $targetUserId],
        $conn
    );

    if ($result) {
        // Log the action
        Logger::info('Password reset', [
            'target_user' => $targetUser['userLogin'],
            'reset_by' => $currentUserId,
        ]);

        Response::json([
            'success' => true,
            'message' => 'Wachtwoord is gereset voor ' . htmlspecialchars($targetUser['userFullName']),
            'tempPassword' => $tempPassword,
            'note' => 'Geef dit wachtwoord door aan de gebruiker; die kan het daarna wijzigen via Wachtwoord wijzigen.',
        ]);
    } else {
        Response::json(['error' => 'Wachtwoord resetten mislukt'], 500);
    }
}

/**
 * Login as another user
 */
function loginAsUser($conn, $targetUserId, $targetUser, $currentUserId, $currentUserLevel) {
    $targetUserLevel = (int)($targetUser['userLevel'] ?? 0);

    // Only developers can login as other admins/developers
    if ($currentUserLevel < SecurityHelper::LEVEL_DEVELOPER && $targetUserLevel >= SecurityHelper::LEVEL_ADMIN) {
        Response::json(['error' => 'Je kunt alleen inloggen als gewone gebruikers.']);
        return;
    }

    // Cannot login as yourself
    if ($targetUserId === $currentUserId) {
        Response::json(['error' => 'Je bent al ingelogd als deze gebruiker.']);
        return;
    }

    // Store the original user ID for returning later
    $originalUserId = SecurityHelper::getOriginalUserId();
    if (empty($originalUserId)) {
        // First impersonation - store current user as original
        SecurityHelper::setOriginalUserId((string) $currentUserId);
    }

    // Set cookies for the target user (userID + userGUID for dual validation)

    // Get or generate GUID for target user
    $targetGUID = $targetUser['userGUID'] ?? '';
    if (empty($targetGUID)) {
        $targetGUID = \App\Library\Str::guid();
        Database::query("UPDATE tblUsers SET userGUID = ? WHERE ID = ?", [$targetGUID, $targetUserId], $conn);
    }
    SecurityHelper::startSession((int) $targetUserId, $targetGUID, 0, null);

    // Log the action
    Logger::info('Login as user', [
        'target_user' => $targetUser['userLogin'],
        'impersonated_by' => $currentUserId,
    ]);

    Response::json([
        'success' => true,
        'message' => 'Je bent nu ingelogd als ' . htmlspecialchars($targetUser['userFullName']),
        'note' => 'Gebruik "Terugkeren naar eigen account" in het menu om terug te keren.',
        'redirect' => '/cma/main.php',
    ]);
}

/**
 * Return to original user after impersonation
 * Note: the original user (SecurityHelper::getOriginalUserId()) is already validated in main code
 */
function returnToSelf($conn) {
    $originalUserId = SecurityHelper::getOriginalUserId();

    // Get original user info
    $originalUser = Database::fetchOne("SELECT ID, userLogin, userFullName, userLevel, userGUID FROM tblUsers WHERE ID = ?", [$originalUserId], $conn);
    if (!$originalUser) {
        // Clear the invalid cookie and error
        SecurityHelper::setOriginalUserId('');
        Response::json(['error' => 'Originele gebruiker niet gevonden.'], 404);
        exit;
    }

    // Restore original user cookies (userID + userGUID for dual validation)
    SecurityHelper::startSession((int) $originalUserId, (string) ($originalUser['userGUID'] ?? ''), 0, null);

    // Clear the impersonation cookie
    SecurityHelper::setOriginalUserId('');

    // Log the action
    Logger::info('Returned to own account', [
        'user' => $originalUser['userLogin'],
    ]);

    Response::json([
        'success' => true,
        'message' => 'Je bent teruggekeerd naar je eigen account.',
        'redirect' => '/cma/main.php',
    ]);
}
