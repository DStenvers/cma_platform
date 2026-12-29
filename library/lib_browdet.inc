<?php

// Include-guard: dit bestand weigert zichzelf een tweede keer uit te voeren.
// require_once dekt het gewone geval al — die lost het pad eerst op — maar niet een
// kale require/include, en niet een pad dat via een junction anders uitkomt. De naam
// is uniek per bestand, zodat de guard niet van de aanroeper afhangt.
if (defined('INC_LIB_BROWDET')) { return; }
define('INC_LIB_BROWDET', 1);
use App\Library\Request;

global $strUserAgent;
$strUserAgent = Request::server('HTTP_USER_AGENT', '');
// Search engine detection
/**
* Lib Issearchengine
*
*/
function lib_isSearchEngine()
{
    global $strUserAgent;
    return (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'bot', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'seek', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'find', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'spider', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'slurp', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'crawl', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'scooter', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'ia_archiver', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'voyager/', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'indy library', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'heritrix', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'jandex', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'java/', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'ask jeeves/teoma', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'vagabondo', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'panscient.com', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'cmsworldmap.com', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'wise-guys', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'Xenu Link Sleuth', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'Google', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos((is_null($strUserAgent) ? "" : strtolower($strUserAgent)), 'exaleadcloudview', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0;
}
/**
* Lib Isnetscape3
*
*/
function lib_isNetscape3()
{
    global $strUserAgent;
    return (($pos = stripos($strUserAgent, 'Mozilla/3.', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 && (($pos = stripos($strUserAgent, 'MSIE')) !== false ? $pos + 1 : 0) == 0;
}
/**
* Lib Isnetscape4
*
*/
function lib_isNetscape4()
{
    global $strUserAgent;
    return (($pos = stripos($strUserAgent, 'Mozilla/4.', max(0, 1 - 1))) !== false ? $pos + 1 : 0) > 0 && (($pos = stripos($strUserAgent, 'MSIE')) !== false ? $pos + 1 : 0) == 0;
}
/**
* Lib Isie
*
*/
function lib_isIE()
{
    global $strUserAgent;
    return (($pos = stripos($strUserAgent, 'MSIE')) !== false ? $pos + 1 : 0) > 0 || (($pos = stripos($strUserAgent, 'Trident')) !== false ? $pos + 1 : 0) > 0;
}
?>
