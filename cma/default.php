<?php
use App\Library\Arr;
use App\Library\Cache;
use App\Library\Database;
use App\Library\Error;
use App\Library\Html;
use App\Library\Request;
use App\Library\Response;
use App\Library\Server;
use Cma\SecurityHelper;

require_once __DIR__ . '/bootstrap.inc';

// The sidebar shell (main.php) is the only layout — classic tabs retired.
if (SecurityHelper::isLoggedIn()) {
    // Legacy deep link: default.asp/default.php?FormID=<n>&ID=<x>. That shape still sits in old CMA-monitoring notifications, mails, bookmarks and the
    // "Wijzig in CMA" button of the public site. The numeric id becomes the form name and the link the canonical /cma/form/<name>/<id> with the rest of the
    // query kept; an id no form has is a 404 with a reason (Cma\LegacyFormLink, Cma\FormIdResolver).
    \Cma\LegacyFormLink::redirectIfLegacy();

    // Land on the main.php shell directly (it defaults to the dashboard) rather
    // than the /cma/dashboard friendly-URL, which only resolves when URL
    // Rewrite is working. main.php always loads.
    header('Location: /cma/main.php');
    exit;
}

// Not logged in - redirect to login.php
header('Location: /cma/login.php');
exit;
?>
