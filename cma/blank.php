<?php
/**
 * Een lege pagina: het content-gebied voordat er iets geladen is, en de controle van de wachtschermen bij een update.
 *
 * Met ?onderhoudsvlag=1 (de wachter bij onderhoud in library/assets/js/error-handler.js): 503 zolang de site in onderhoud staat.
 * De poort in _bootstrap.php laat /cma/ door bij een vlag die een beheerder zelf aanzette; dan geeft deze pagina gewoon antwoord
 * terwijl de rest van de site nog de onderhoudspagina toont. Daarom kijkt hij hier zelf naar de vlag, vóór de bootstrap (zonder
 * de autoloader, net als de poort).
 */
if (isset($_GET['onderhoudsvlag']) && is_file(dirname(__DIR__) . '/maintenance.flag')) {
    http_response_code(503);
    header('Retry-After: 120');
    header('Cache-Control: no-store, must-revalidate');
    exit;
}

use App\Library\Response;

// Guarantee App\Library is loaded even when IIS auto_prepend of _bootstrap.php
// didn't fire for this request (otherwise Response::* fatals → HTTP 500).
require_once __DIR__ . '/bootstrap.inc';

/**
 * Main
 */
function main()
{
    Response::cacheExpires(1083.3333333333333);
    echo '<html lang="nl"><head><script>(function(){if(window.matchMedia&&window.matchMedia("(prefers-color-scheme:dark)").matches){document.documentElement.style.backgroundColor="#1a1a1a";}})();</script></head><body class="contentbody"></body></html>';
}
// Call main function
main();
?>
