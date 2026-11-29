<?php
// CLI: výpočet rozmístění pro sekvenční tisk (bez DB, bez webového serveru).
// Použití:
//   php bin/arrange.php vstup.json
//   php bin/arrange.php < vstup.json
//   echo '{"objekty":[{"x":50,"y":50,"z":100,"instances":{"d":3}}]}' | php bin/arrange.php
//   php bin/arrange.php --import model.3mf                           (jen import: objekty pro vstup jako JSON)
//   php bin/arrange.php --import model.3mf --export-3mf vystup.3mf   (import + výpočet + export 3MF)
//   php bin/arrange.php vstup.json --import model.3mf --export-3mf vystup.3mf [--podlozka N]
//   php bin/arrange.php --import a.stl --import b.stl --import slozka/ --export-3mf vystup.3mf --nahled vystup.png
//
// Vstup (JSON):
//   {"objekty": [{"x": 50, "y": 50, "z": 100, "instances": {"d": 3 | "max"}, "nazev": "volitelné", "rotace": true, "sit": 0}],
//    "options": {...}, "printer": {...}, "tiskarna": "prusa_mini"}
//   options, printer a tiskarna jsou volitelné (výchozí = Prusa MINI jako v UI); printer může být i id předvolby
//   (config/tiskarny.json), vlastní hodnoty v objektu printer přepíšou předvolbu. options.vice_podlozek = více podložek.
//   S --import: bez "objekty" ve vstupu se objekty vezmou z modelu, jinak "sit" = index objektu v modelu (síť pro export).
//
// --import jde zadat vícekrát a hodnota může být i složka (všechny *.stl a *.3mf v ní, seřazené podle názvu). Objekty
// všech souborů se spojí do jednoho modelu v pořadí zadání, "sit" = index objektu ve spojeném modelu. Limit velikosti
// IMPORT_MAX_MB v CLI neplatí (chrání web a API před velkými uploady, CLI čte vlastní soubory).
//
// Výstup: JSON se stejnými klíči jako api/v1/arrange.php (positions, pozice, pocet_instanci, pocet_podlozek,
// objekty, printer, kontrola_kolizi, limit, otocene_objekty, podlozky); jen s --import bez vstupu, bez exportu a bez
// náhledu výsledek importu (objekty, soubor, modely, varovani, u více souborů i soubory). --export-3mf zapíše 3MF
// (u více podložek bez --podlozka soubor na podložku: vystup_podlozka_1.3mf, …), --nahled zapíše obrázek podložky
// shora (.png, nebo .svg; u více podložek stejně vystup_podlozka_1.png, …). Zapsané soubory vypíše na stderr.
// Exit code: 0 = OK, 1 = chybný vstup (i neznámá předvolba tiskárny, chyba importu/exportu), 2 = výsledek obsahuje kolizi.

require_once __DIR__ . '/../src/Api.php';
require_once __DIR__ . '/../src/NahledPodlozky.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Velké sítě (např. 7 STL po ~300 tis. vrcholech) potřebují při exportu stovky MB; výchozích 128M nestačí.
// Vyšší limit z php.ini nebo -d memory_limit=… zůstane.
const CLI_MIN_PAMET_MB = 2048;
$limitPameti = Api::bajtyZIni((string)ini_get('memory_limit'));
if ($limitPameti > 0 && $limitPameti < CLI_MIN_PAMET_MB * 1048576) ini_set('memory_limit', CLI_MIN_PAMET_MB . 'M');

const EXIT_OK = 0;
const EXIT_CHYBNY_VSTUP = 1;
const EXIT_KOLIZE = 2;

/**
 * Chybný vstup: zprávy na stderr, na stdout {"error": "<zprávy oddělené '; '>", "chyby": [{pole, zprava}]}
 * (`chyby` jen u chyb jednotlivých polí, stejné jako details.chyby v API v1), exit 1.
 *
 * @param string|string[] $zpravy
 */
function chybnyVstup($zpravy, array $chyby = []): void
{
    $zpravy = (array)$zpravy;
    foreach ($zpravy as $zprava) fwrite(STDERR, "Chybný vstup: {$zprava}\n");
    $vystup = ['error' => implode('; ', $zpravy)];
    if (!empty($chyby)) $vystup['chyby'] = $chyby;
    fwrite(STDOUT, json_encode($vystup, JSON_UNESCAPED_UNICODE) . "\n");
    exit(EXIT_CHYBNY_VSTUP);
}

/** ApiChyba jako chybný vstup (u chyb polí i seznam `chyby`). */
function chybaApi(ApiChyba $e): void
{
    chybnyVstup($e->zpravy(), $e->status === 400 && isset($e->details['chyby']) ? $e->details['chyby'] : []);
}

/**
 * Cesty k zapsání: jeden soubor, nebo u více podložek (bez --podlozka) soubor na podložku "<základ>_podlozka_N.<přípona>".
 *
 * @param array $obsahy číslo podložky => obsah
 */
function zapisPodlozky(string $cil, array $obsahy, bool $vicePodlozek): void
{
    $pripona = preg_match('/(\.[^.\/\\\\]+)$/', $cil, $m) ? $m[1] : '';
    $zaklad = $pripona !== '' ? substr($cil, 0, -strlen($pripona)) : $cil;
    foreach ($obsahy as $p => $obsah) {
        $cesta = $vicePodlozek ? "{$zaklad}_podlozka_{$p}{$pripona}" : $cil;
        if (@file_put_contents($cesta, $obsah) === false) chybnyVstup("soubor '{$cesta}' nejde zapsat.");
        fwrite(STDERR, "Zapsáno: {$cesta}\n");
    }
}

// --- Argumenty: jeden poziční (vstup.json nebo '-'), volby --import (opakovatelná), --export-3mf, --nahled, --podlozka
// (i ve tvaru --volba=hodnota).
$argumenty = array_slice($argv, 1);
if (in_array('-h', $argumenty, true) || in_array('--help', $argumenty, true)) {
    fwrite(STDOUT, "Použití: php bin/arrange.php [vstup.json | -] [--import model.3mf|model.stl|slozka ...] [--export-3mf vystup.3mf] [--nahled vystup.png|vystup.svg] [--podlozka N]\n"
        . "(bez argumentu nebo s '-' čte JSON ze stdin; --import jde zadat vícekrát, složka = všechny *.stl a *.3mf v ní;\n"
        . " --import bez vstupu, bez --export-3mf a bez --nahled vypíše jen výsledek importu)\n");
    exit(EXIT_OK);
}
$volby = ['--export-3mf' => null, '--nahled' => null, '--podlozka' => null];
$importy = [];
$pozicni = [];
for ($i = 0; $i < count($argumenty); $i++) {
    $arg = $argumenty[$i];
    $nazev = strpos($arg, '=') !== false ? substr($arg, 0, strpos($arg, '=')) : $arg;
    if (array_key_exists($nazev, $volby) || $nazev === '--import') {
        if ($nazev !== $arg) {
            $hodnota = substr($arg, strlen($nazev) + 1);
        } else {
            if (!isset($argumenty[$i + 1])) chybnyVstup("volba {$nazev} potřebuje hodnotu.");
            $hodnota = $argumenty[++$i];
        }
        if ($nazev === '--import') $importy[] = $hodnota; else $volby[$nazev] = $hodnota;
    } elseif ($arg !== '-' && strpos($arg, '--') === 0) {
        chybnyVstup("neznámá volba {$arg} (viz --help).");
    } else {
        $pozicni[] = $arg;
    }
}
if (count($pozicni) > 1) chybnyVstup('zadej nejvýš jeden vstupní soubor.');

/**
 * Je 3MF export této aplikace? (metadata Application = "Sekvencni tisk" na začátku 3D/3dmodel.model, viz Export3mf).
 * Při importu složky se takové soubory vynechají, aby se do vstupu nepřimíchaly dřívější výsledky rozmístění.
 */
function jeExportAplikace(string $cesta): bool
{
    if (!class_exists('ZipArchive')) return false;
    $zip = new ZipArchive();
    if ($zip->open($cesta) !== true) return false;
    $proud = $zip->getStream('3D/3dmodel.model');
    $zacatek = $proud ? (string)fread($proud, 4096) : '';
    if ($proud) fclose($proud);
    $zip->close();
    return strpos($zacatek, '<metadata name="Application">Sekvencni tisk</metadata>') !== false;
}

// Soubory modelu v pořadí zadání; složka = její *.stl a *.3mf seřazené podle názvu, bez 3MF exportů této aplikace.
$soubory = [];
foreach ($importy as $cesta) {
    if (is_dir($cesta)) {
        $vSlozce = [];
        foreach ((array)scandir($cesta) as $polozka) {
            $plna = rtrim($cesta, '/\\') . DIRECTORY_SEPARATOR . $polozka;
            if (!preg_match('/\.(stl|3mf)$/i', (string)$polozka) || !is_file($plna)) continue;
            if (preg_match('/\.3mf$/i', (string)$polozka) && jeExportAplikace($plna)) {
                fwrite(STDERR, "Vynecháno (export Sekvenčního tisku): {$polozka}
");
                continue;
            }
            $vSlozce[$polozka] = $plna;
        }
        if (empty($vSlozce)) chybnyVstup("ve složce '{$cesta}' není žádný soubor .stl ani .3mf.");
        uksort($vSlozce, 'strnatcasecmp');
        foreach ($vSlozce as $polozka => $plna) $soubory[] = ['cesta' => $plna, 'nazev' => $polozka];
        continue;
    }
    if (!is_file($cesta) || !is_readable($cesta)) chybnyVstup("soubor modelu '{$cesta}' neexistuje nebo nejde číst.");
    $soubory[] = ['cesta' => $cesta, 'nazev' => basename($cesta)];
}

$nahledFormat = null;
if ($volby['--nahled'] !== null) {
    $nahledFormat = NahledPodlozky::formatSouboru($volby['--nahled']);
    if ($nahledFormat === 'png' && !NahledPodlozky::umiPng()) chybnyVstup('náhled PNG potřebuje PHP rozšíření gd (extension=gd), nebo zadej --nahled vystup.svg.');
}

// Jen import: objekty z modelu (pro úpravu a další běh), nic se nepočítá.
if (!empty($soubory) && empty($pozicni) && $volby['--export-3mf'] === null && $volby['--nahled'] === null) {
    try {
        $vysledekImportu = ImportModelu::souhrn(ImportModelu::nactiVice($soubory, false, true));
    } catch (ApiChyba $e) {
        chybaApi($e);
    }
    foreach ($vysledekImportu['varovani'] as $varovani) fwrite(STDERR, "Varování: {$varovani}\n");
    fwrite(STDOUT, json_encode($vysledekImportu, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
    exit(EXIT_OK);
}

// --- Vstup JSON (s --import bez vstupního souboru prázdný: objekty z modelu, nastavení výchozí).
if (empty($pozicni) && !empty($soubory)) {
    $vstup = [];
} else {
    $vstupniSoubor = $pozicni[0] ?? '-';
    if ($vstupniSoubor === '-') {
        $raw = stream_get_contents(STDIN);
    } else {
        if (!is_file($vstupniSoubor) || !is_readable($vstupniSoubor)) chybnyVstup("soubor '{$vstupniSoubor}' neexistuje nebo nejde číst.");
        $raw = file_get_contents($vstupniSoubor);
    }
    if ($raw === false || trim($raw) === '') chybnyVstup('prázdný vstup.');
    $vstup = json_decode($raw, true);
    if (!is_array($vstup)) chybnyVstup('vstup není platný JSON objekt (' . json_last_error_msg() . ').');
}

// Validace je společná s API v1 (src/VstupVypoctu.php): všechny chyby po polích najednou, neznámá předvolba
// tiskárny je chyba vstupu (exit 1). Tiskárna a nastavení: chybějící hodnoty doplní předvolba (výchozí Prusa MINI)
// a VYCHOZI_NASTAVENI; "tiskarna": "<id>", nebo "printer": "<id>" místo objektu, objekt "printer" přepíše předvolbu.
try {
    if ($volby['--podlozka'] !== null && $volby['--export-3mf'] === null && $volby['--nahled'] === null) {
        chybnyVstup('volba --podlozka platí jen s --export-3mf nebo --nahled.');
    }
    $podlozka = Api::cisloPodlozky($volby['--podlozka']);
    // Model: export potřebuje trojúhelníky, náhled vrcholy (obrys sítě shora); bez nich stačí rozměry.
    $model = !empty($soubory) ? ImportModelu::nactiVice($soubory, $volby['--export-3mf'] !== null || $volby['--nahled'] !== null, true) : null;
    if ($volby['--export-3mf'] !== null) {
        // Výpočet + export společně s API v1 export.php (Api::exportModelu()).
        $export = Api::exportModelu($vstup, false, $model, $podlozka);
        $vystup = $export['vysledek'];
        $objekty = $export['objekty'];
        $soubory3mf = [];
        foreach ($export['soubory'] as $nazev => $obsah) {
            $p = preg_match('/_podlozka_(\d+)\.3mf$/', $nazev, $m) ? (int)$m[1] : 1;
            $soubory3mf[$p] = $obsah;
        }
        zapisPodlozky($volby['--export-3mf'], $soubory3mf, $podlozka === null && count($soubory3mf) > 1);
    } else {
        if ($model !== null && !isset($vstup['objekty'])) $vstup['objekty'] = ImportModelu::objektyProVstup($model);
        $overeno = VstupVypoctu::over($vstup);
        $vystup = Api::vypocet($overeno);
        $objekty = $overeno['objekty'];
    }
    if ($volby['--nahled'] !== null) {
        $obrazky = NahledPodlozky::vytvor($vystup, $objekty, $model, $nahledFormat, $podlozka);
        zapisPodlozky($volby['--nahled'], $obrazky, $podlozka === null && (int)$vystup['pocet_podlozek'] > 1);
    }
} catch (ApiChyba $e) {
    chybaApi($e);
}

fwrite(STDOUT, json_encode($vystup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
exit((is_array($vystup['kontrola_kolizi']) && $vystup['kontrola_kolizi']['ok']) ? EXIT_OK : EXIT_KOLIZE);
