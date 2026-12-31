<?php
/**
 * Marketing URLs and directory codes for a site's 404 handler.
 *
 * Require it after hackguard.inc and before the miss is logged:
 *   require __DIR__ . '/cma/notfound_lookup.inc';
 *
 * A known address (Cma\Services\NotFoundLookup) is answered here and the request
 * ends; otherwise the handler goes on to its 404 page. Only for page URLs: a
 * missing image or script never loads the bootstrap. An error in the lookup is
 * logged and leaves the 404 page intact.
 */

(static function (): void {
    $pad = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true) || headers_sent()
        || preg_match('~^/(cma|library|vendor|api)(/|$)~i', $pad) || !preg_match('~(^|/)[^/.]+/?$|\.html?$~i', $pad)) {
        return;
    }
    try {
        require_once dirname(__DIR__) . '/_bootstrap.php';
        require_once __DIR__ . '/autoload.php';
        $klaar = \Cma\Services\NotFoundLookup::respond($pad);
    } catch (\Throwable $e) {
        error_log('notfound_lookup.inc: ' . $pad . ' is niet opgezocht: ' . $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
        return;
    }
    if ($klaar) {
        exit;
    }
})();
