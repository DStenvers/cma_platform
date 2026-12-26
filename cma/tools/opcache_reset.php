<?php
/**
 * OPcache en caches leegmaken (alleen developers, zie page_levels)
 *
 * Access this file via browser to refresh OPcache (the scripts that changed on disk) and empty the memory caches.
 * This is needed when helper class files are updated but PHP is caching
 * the old version.
 */

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <title>OPcache leegmaken</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 40px; }
        .success { color: green; font-weight: bold; }
        .error { color: red; font-weight: bold; }
        .info { color: blue; }
        button { padding: 10px 20px; font-size: var(--font-size-lg); cursor: pointer; }
        pre { background: #f5f5f5; padding: 10px; border-radius: 4px; }
    </style>
</head>
<body>
    <h1>OPcache en caches leegmaken</h1>

    <?php if (isset($_POST['reset']) || isset($_GET['clearforms'])): ?>
        <h2>Resultaat</h2>
        <?php
        // Clear forms cache (file-based)
        $formsDir = __DIR__ . '/../.cache/cma/forms';
        $filesCleared = 0;
        if (is_dir($formsDir)) {
            foreach (glob($formsDir . '/*') as $file) {
                if (is_file($file)) {
                    unlink($file);
                    $filesCleared++;
                }
            }
        }
        echo "<p class='success'>Formuliercache leeggemaakt ({$filesCleared} bestanden verwijderd)</p>";

        // Clear APCu forms cache group
        if (function_exists('apcu_cache_info') && function_exists('apcu_delete')) {
            $info = @apcu_cache_info();
            $keysDeleted = 0;
            if ($info && isset($info['cache_list'])) {
                foreach ($info['cache_list'] as $entry) {
                    $key = $entry['info'] ?? $entry['key'] ?? '';
                    if (strpos($key, 'CMA_form_template_') === 0 || strpos($key, 'forms_') === 0) {
                        apcu_delete($key);
                        $keysDeleted++;
                    }
                }
            }
            echo "<p class='success'>APCu-formuliercache leeggemaakt ({$keysDeleted} sleutels verwijderd)</p>";
        }

        if (isset($_POST['reset'])) {
            // No opcache_reset(): that schedules a restart, and OPcache is off until it happens. Refresh the scripts that changed on
            // disk instead (Opcache::ververs()), and the memory of every php process (Cache::geheugenLegen()).
            $ververs = \App\Library\Opcache::ververs();
            if ($ververs['aan'] && $ververs['mislukt'] === 0) {
                echo '<p class="success">OPcache ververst: ' . $ververs['ververst'] . ' gewijzigde scripts van de ' . $ververs['scripts'] . '.</p>';
            } else {
                echo '<p class="error">OPcache niet ververst: ' . htmlspecialchars($ververs['reden'] !== '' ? $ververs['reden'] : $ververs['mislukt'] . ' scripts lukten niet') . '.</p>';
            }
            if (\App\Library\Cache::geheugenLegen()) {
                echo '<p class="success">Het geheugen (APCu) van alle php-processen is geleegd.</p>';
            } else {
                echo '<p class="error">Het geheugen (APCu) is niet geleegd: de map .cache van de site is niet schrijfbaar.</p>';
            }
        }
        ?>
        <p><a href="opcache_reset.php">Terug naar de status</a></p>
    <?php else: ?>
        <h2>Status van OPcache</h2>
        <?php if (function_exists('opcache_get_status')): ?>
            <?php $status = opcache_get_status(false); ?>
            <?php if ($status): ?>
                <ul>
                    <li>Aan: <?= $status['opcache_enabled'] ? 'ja' : 'nee' ?></li>
                    <li>Scripts in de cache: <?= $status['opcache_statistics']['num_cached_scripts'] ?? 'onbekend' ?></li>
                    <li>Treffers: <?= $status['opcache_statistics']['hits'] ?? 'onbekend' ?></li>
                    <li>Geheugen in gebruik: <?= round(($status['memory_usage']['used_memory'] ?? 0) / 1024 / 1024, 2) ?> MB</li>
                </ul>
            <?php else: ?>
                <lib-message type="info">OPcache staat uit of geeft geen status.</lib-message>
            <?php endif; ?>
        <?php else: ?>
            <lib-message type="error">De OPcache-functies zijn niet beschikbaar.</lib-message>
        <?php endif; ?>

        <h2>Formuliercache leegmaken</h2>
        <p><a href="opcache_reset.php?clearforms=1" style="padding: 10px 20px; background: #204496; color: white; text-decoration: none; border-radius: 4px;">Formuliercache leegmaken</a></p>
        <p class="info">Na een wijziging in formulierdefinities of in FormRenderer.</p>

        <h2>Alle caches leegmaken</h2>
        <form method="post">
            <button type="submit" name="reset" value="1" class="btn btn-primary">Alles leegmaken (OPcache, APCu en formulieren)</button>
        </form>
    <?php endif; ?>
</body>
</html>
