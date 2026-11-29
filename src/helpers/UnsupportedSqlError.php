<?php

declare(strict_types=1);

namespace App\Library;

/**
 * UnsupportedSqlError — SQL die dit platform voor deze database niet correct kan uitvoeren (bijvoorbeeld OFFSET op Access buiten een RecordSet).
 *
 * Bewust een \Error en geen \Exception: de catch (\Exception)-blokken van Database geven bij een fout een soft resultaat (null of false) terug
 * en de code gaat dan door met mogelijk verkeerde of ontbrekende gegevens. Dit is een harde stop: hij komt door tot de globale foutafhandeling.
 */
final class UnsupportedSqlError extends \Error
{
}
