<?php
/**
 * Password Change Page
 * Standalone page for changing password, used by classic tab menu
 */
use App\Library\Application;
use App\Library\Cookie;
use App\Library\Server;
use Cma\SecurityHelper;

require_once __DIR__ . '/bootstrap.inc';

// Check user is logged in
if (!SecurityHelper::isLoggedIn()) {
    header('Location: login.php');
    exit;
}

$language = \App\Library\Settings::get('cma_language');
// Via de SSO ingelogd: het wachtwoord hoort bij de SSO, hier valt niets te wijzigen.
if (\Cma\Services\SsoService::loggedInViaSso()) {
    cma_html_header($language === 'UK' ? 'Single Sign-On' : 'Ingelogd via Single Sign-On');
    echo '<body class="contentbody"><lib-message type="info">' . ($language === 'UK'
        ? 'You are signed in with Single Sign-On, so the CMA has no password for you.'
        : 'Je bent ingelogd via Single Sign-On. De CMA heeft voor jou geen apart wachtwoord.') . '</lib-message></body></html>';
    exit;
}
// Net ingelogd met een inlogcode (wachtwoord vergeten, nieuwe beheerder): geen oud wachtwoord, daarna naar de CMA.
$codeRij = \Cma\Services\LoginCodeService::rijVoorId((int) SecurityHelper::getCurrentUserId());
$zonderOud = $codeRij !== null && \Cma\Services\LoginCodeService::magWachtwoordZonderOud($codeRij, time());
$pageTitle = $zonderOud
    ? ($language === 'UK' ? 'Set password' : 'Wachtwoord instellen')
    : ($language === 'UK' ? 'Change Password' : 'Wachtwoord wijzigen');
$userName = SecurityHelper::getCurrentUserName();

cma_html_header($pageTitle);
?>
<body class="contentbody">
<style>
.pwd-container {
    max-width: 400px;
    margin: 40px auto;
    padding: 20px;
}
.pwd-container h2 {
    margin-bottom: 20px;
    color: var(--text-primary, #333);
}
.pwd-form input[type="password"] {
    width: 100%;
    padding: 10px;
    margin-bottom: 15px;
    border: 1px solid var(--border-color, #ccc);
    border-radius: 4px;
    font-size: var(--font-size-md);
    box-sizing: border-box;
}
.pwd-form label {
    display: block;
    margin-bottom: 5px;
    color: var(--text-secondary, #666);
    font-size: var(--font-size);
}
.pwd-buttons {
    margin-top: 20px;
}
.pwd-buttons .button {
    padding: 10px 20px;
    margin-right: 10px;
}
.pwd-message {
    padding: 10px;
    border-radius: 4px;
    margin-bottom: 15px;
    display: none;
}
.pwd-message.success {
    background: #d4edda;
    color: #155724;
    border: 1px solid #c3e6cb;
}
.pwd-message.error {
    background: #f8d7da;
    color: #721c24;
    border: 1px solid #f5c6cb;
}
</style>

<div class="pwd-container">
    <h2><?= Server::htmlEncode($pageTitle) ?></h2>

    <div id="pwdMessage" class="pwd-message"></div>

    <form id="pwdForm" class="pwd-form" onsubmit="return submitPassword(event)">
        <?php if (!$zonderOud): ?>
        <label for="oldPwd"><?= $language === 'UK' ? 'Current password' : 'Huidig wachtwoord' ?></label>
        <input type="password" id="oldPwd" name="old_password" autocomplete="current-password" required>
        <?php endif; ?>

        <label for="newPwd"><?= $language === 'UK' ? 'New password' : 'Nieuw wachtwoord' ?></label>
        <input type="password" id="newPwd" name="new_password" autocomplete="new-password" required>
        <lib-password-strength for="newPwd" min="<?= htmlspecialchars(\App\Library\WachtwoordSterkte::minimum()) ?>"></lib-password-strength>

        <div class="pwd-buttons">
            <button type="submit" class="btn btn-primary"><?= $zonderOud ? ($language === 'UK' ? 'Set' : 'Instellen') : ($language === 'UK' ? 'Change' : 'Wijzigen') ?></button>
        </div>
    </form>
</div>

<script>
function submitPassword(e) {
    e.preventDefault();

    var oldVeld = document.getElementById('oldPwd');
    var oldPwd = oldVeld ? oldVeld.value : '';
    var newPwd = document.getElementById('newPwd').value;
    var msgEl = document.getElementById('pwdMessage');

    if ((oldVeld && !oldPwd) || !newPwd) {
        msgEl.className = 'pwd-message error';
        msgEl.textContent = '<?= $language === 'UK' ? 'Please fill in all fields' : 'Vul alle velden in' ?>';
        msgEl.style.display = 'block';
        return false;
    }
    // Te zwak (lib-password-strength): niet versturen; de server controleert het ook.
    var sterkte = document.querySelector('lib-password-strength');
    if (sterkte && sterkte.melding) {
        msgEl.className = 'pwd-message error';
        msgEl.textContent = sterkte.melding;
        msgEl.style.display = 'block';
        document.getElementById('newPwd').focus();
        return false;
    }

    fetch('api/change-password.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'old_password=' + encodeURIComponent(oldPwd) + '&new_password=' + encodeURIComponent(newPwd)
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        if (data.success) {
            msgEl.className = 'pwd-message success';
            msgEl.textContent = '<?= $language === 'UK' ? 'Password changed successfully' : 'Wachtwoord is gewijzigd' ?>';
            msgEl.style.display = 'block';
            if (oldVeld) {
                oldVeld.value = '';
            } else {
                location.href = 'main.php';
                return;
            }
            document.getElementById('newPwd').value = '';
        } else {
            msgEl.className = 'pwd-message error';
            msgEl.textContent = data.message || '<?= $language === 'UK' ? 'Could not change password' : 'Wachtwoord kon niet worden gewijzigd' ?>';
            msgEl.style.display = 'block';
        }
    })
    .catch(function() {
        msgEl.className = 'pwd-message error';
        msgEl.textContent = '<?= $language === 'UK' ? 'Error changing password' : 'Fout bij wijzigen wachtwoord' ?>';
        msgEl.style.display = 'block';
    });

    return false;
}
</script>
<?php
cma_body_end();
?>
