<?php
/**
 * Autoloader voor de Cma\-klassen (cma/classes/).
 *
 * Tot nu toe laadde bootstrap.inc ~45 klassebestanden met require_once bij elke request, ook voor een log-POST die er twee nodig heeft. Nu
 * laadt een klasse zichzelf bij het eerste gebruik. Regels:
 *   - Cma\Foo                -> classes/Foo.php
 *   - Cma\Services\Foo       -> classes/Services/Foo.php          (PSR-4, de naam van de klasse is de naam van het bestand)
 *   - een bestand met meer dan één klasse (SqlModel.php met SqlSelect, SqlColumn, ...) staat in CMA_CLASSMAP; CmaAutoloaderTest controleert dat
 *     die lijst klopt met de bestanden, dus een nieuwe klasse in een bestaand bestand valt meteen op.
 *
 * Bewust een eigen loader en niet de Composer-autoloader: de cma/-map wordt naar de site gekopieerd, en Composer zou de kopie in vendor/ laden
 * (twee versies van dezelfde klasse). Dit bestand heeft geen afhankelijkheden en doet niets als het twee keer wordt geladen.
 */

if (!defined('CMA_AUTOLOAD_REGISTERED')) {
    define('CMA_AUTOLOAD_REGISTERED', true);

    /** Klassen die niet in een eigen bestand staan: volledig klassenaam (zonder Cma\) => bestand onder classes/. */
    define('CMA_CLASSMAP', [
        'ListMode' => 'FormDataProvider.php',
        'AdoType' => 'FormDataProvider.php',
        'SchemaRecordSet' => 'SchemaHelper.php',
        'Sql\\SqlExpr' => 'Sql/SqlModel.php',
        'Sql\\SqlColumn' => 'Sql/SqlModel.php',
        'Sql\\SqlTable' => 'Sql/SqlModel.php',
        'Sql\\SqlJoinGroup' => 'Sql/SqlModel.php',
        'Sql\\SqlJoin' => 'Sql/SqlModel.php',
        'Sql\\SqlUpdate' => 'Sql/SqlModel.php',
        'Sql\\SqlDelete' => 'Sql/SqlModel.php',
        'Sql\\SqlSelect' => 'Sql/SqlModel.php',
        'Sql\\SqlDialect' => 'Sql/SqlRenderer.php',
        'Sql\\SqlParseException' => 'Sql/SqlTokenizer.php',
        'Sql\\SqlToken' => 'Sql/SqlTokenizer.php',
    ]);

    spl_autoload_register(static function (string $class): void {
        if (strncmp($class, 'Cma\\', 4) !== 0) {
            return;
        }
        $naam = substr($class, 4);
        $bestand = CMA_CLASSMAP[$naam] ?? (str_replace('\\', '/', $naam) . '.php');
        $pad = __DIR__ . '/classes/' . $bestand;
        if (is_file($pad)) {
            require_once $pad;
        }
    });

    // De Q_*-constanten van de formulierdefinitie: geen klasse, dus niet te autoloaden. Klassen gebruiken ze in hun methodes.
    require_once __DIR__ . '/classes/form_constants.php';
}
