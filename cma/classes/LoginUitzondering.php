<?php

declare(strict_types=1);

namespace Cma;

/**
 * Welke adressen de login-controle van de CMA overslaan. Er wordt alleen naar het PAD van het verzoek gekeken: de querystring en de
 * headers (X-Original-File) zijn door de bezoeker te kiezen, en met "?x=login.php" kwam je zo op elke beheerpagina zonder eigen controle.
 */
final class LoginUitzondering
{
    /** Het pad van het verzoek, in kleine letters; bij een map-adres aangevuld met het uitgevoerde script. '' bij PATH_INFO (x.php/login.php). */
    public static function pad(string $requestUri, string $scriptName = ''): string
    {
        $pad = strtolower(rawurldecode((string) strtok($requestUri, '?#')));
        $pad = str_replace('\\', '/', $pad);
        if ($pad === '' || preg_match('#\.(php|inc)/#', $pad) === 1) {
            return '';
        }
        if (substr($pad, -1) === '/') {
            $pad .= strtolower(basename($scriptName));
        }
        return $pad;
    }

    /** @param string[] $paginas bestandsnamen, eventueel met map ervoor ('api/test_ip_match.php') */
    public static function geldt(string $pad, array $paginas): bool
    {
        foreach ($paginas as $pagina) {
            $einde = '/' . strtolower($pagina);
            if (substr($pad, -strlen($einde)) === $einde) {
                return true;
            }
        }
        return false;
    }
}
