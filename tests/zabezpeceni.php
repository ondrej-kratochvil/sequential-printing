<?php
/**
 * Testy kontroly vstupů a limitů: klíče objektů, strop počtu objektů, parametry tiskárny a hlavy, rozbalení 3MF,
 * velikost úložiště modelů, API klíč jen v hlavičce, bezpečnostní hlavičky a náhodné zadání proti kontrole kolizí.
 *
 * Spuštění: php tests/zabezpeceni.php   (bez DB a bez webového serveru; 3MF potřebuje rozšíření zip)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
error_reporting(E_ALL);
set_error_handler(function (int $typ, string $zprava, string $soubor, int $radek): bool {
    if (!(error_reporting() & $typ)) return false; // potlačeno operátorem @
    throw new ErrorException($zprava, 0, $typ, $soubor, $radek);
});

require_once dirname(__DIR__) . '/src/Api.php';
require_once dirname(__DIR__) . '/src/UlozisteModelu.php';
require_once dirname(__DIR__) . '/src/Hlavicky.php';

$chyb = 0;
function over(bool $podminka, string $popis): void
{
    global $chyb;
    echo ($podminka ? 'OK: ' : 'FAIL: ') . $popis . "\n";
    if (!$podminka) $chyb++;
}

/** Pole chyb z validace vstupu (prázdné = vstup prošel). */
function poleChyb(array $vstup, bool $zDotazu = false): array
{
    try {
        VstupVypoctu::over($vstup, $zDotazu);
    } catch (ApiChyba $e) {
        return array_column($e->details['chyby'] ?? [], 'pole');
    }
    return [];
}

// --- Vstup výpočtu
$kus = ['x' => 50, 'y' => 40, 'z' => 30, 'instances' => ['d' => 3]];
over(poleChyb(['objekty' => [$kus]]) === [], 'platný vstup projde');
over(poleChyb(['objekty' => ['abc' => $kus]], true) === ['objekty'], 'nečíselný klíč objektu v GET je chyba');
over(poleChyb(['objekty' => [2 => $kus]], true) === [], 'číselný klíč objektu v GET projde');
VstupVypoctu::$maxObjektu = 200;
over(poleChyb(['objekty' => array_fill(0, 201, $kus)]) === ['objekty'], 'víc než 200 objektů na webu je chyba');
over(poleChyb(['objekty' => array_fill(0, 200, $kus)]) === [], '200 objektů projde');
VstupVypoctu::$maxObjektu = null;
over(poleChyb(['objekty' => array_fill(0, 201, $kus)]) === [], 'CLI strop počtu objektů nemá');

over(poleChyb(['objekty' => [$kus], 'printer' => ['Xl' => -50]]) === ['printer.Xl'], 'záporný rozměr hlavy je chyba');
over(poleChyb(['objekty' => [$kus], 'printer' => ['x' => '1e999']]) === ['printer.x'], 'nekonečný rozměr podložky je chyba');
over(poleChyb(['objekty' => [$kus], 'printer' => ['Xl' => null]]) === [], 'null v printer předvolbu nepřepisuje');
over(poleChyb(['objekty' => [$kus], 'printer' => ['head_steps' => [['z' => 0, 'Xl' => 30, 'Xr' => 10, 'Yl' => 10]]]]) === ['printer.head_steps[0].Yr'], 'schod hlavy bez rozměru je chyba');
over(poleChyb(['objekty' => [$kus], 'printer' => ['head_steps' => ['x']]]) === ['printer.head_steps[0]'], 'schod hlavy musí být objekt');
over(poleChyb(['objekty' => [$kus], 'printer' => ['head_steps' => [['z_mm' => 0, 'xl_mm' => '30,5', 'xr' => 10, 'yl' => 10, 'yr' => 10]]]]) === [], 'schod hlavy ve tvaru z_mm, xl_mm, xl projde');

// --- API klíč jen z hlavičky, ne z URL
$klic = new ReflectionMethod('ApiAuth', 'extractKey');
if (PHP_VERSION_ID < 80100) $klic->setAccessible(true);
unset($_SERVER['HTTP_X_API_KEY'], $_SERVER['HTTP_AUTHORIZATION']);
$_GET['api_key'] = 'z-url';
over($klic->invoke(null) === null, 'API klíč z URL se nebere');
$_SERVER['HTTP_X_API_KEY'] = 'z-hlavicky';
over($klic->invoke(null) === 'z-hlavicky', 'API klíč z hlavičky X-Api-Key se bere');
unset($_GET['api_key'], $_SERVER['HTTP_X_API_KEY']);

// --- Hlavičky
$h = Hlavicky::seznam(true, true);
over(isset($h['X-Content-Type-Options'], $h['Content-Security-Policy'], $h['Strict-Transport-Security']) && $h['X-Frame-Options'] === 'DENY', 'hlavičky HTML stránky na HTTPS');
over(!isset(Hlavicky::seznam(false, false)['Strict-Transport-Security']), 'HSTS jen na HTTPS');

// --- 3MF: limity rozbalení
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'st_zab_' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
/** @param array<string, string> $soubory */
function zip3mf(string $cesta, array $soubory): string
{
    $zip = new ZipArchive();
    $zip->open($cesta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($soubory as $nazev => $obsah) $zip->addFromString($nazev, $obsah);
    $zip->close();
    return $cesta;
}
function chyba3mf(string $cesta): string
{
    try {
        ImportModelu::nacti($cesta, 'model.3mf', true);
    } catch (ApiChyba $e) {
        return $e->status . ' ' . $e->kod;
    }
    return '';
}
$ns = 'xmlns="http://schemas.microsoft.com/3dmanufacturing/core/2015/02" xmlns:p="http://schemas.microsoft.com/3dmanufacturing/production/2015/06"';
$sit = '<mesh><vertices><vertex x="0" y="0" z="0"/><vertex x="10" y="0" z="0"/><vertex x="0" y="10" z="0"/><vertex x="0" y="0" z="10"/></vertices><triangles><triangle v1="0" v2="2" v3="1"/><triangle v1="0" v2="1" v3="3"/><triangle v1="0" v2="3" v3="2"/><triangle v1="1" v2="2" v3="3"/></triangles></mesh>';
if (class_exists('ZipArchive')) {
    $model = function (string $uvod, string $objekty, string $build) use ($ns): string {
        return '<?xml version="1.0"?>' . $uvod . "<model unit=\"millimeter\" {$ns}><resources>{$objekty}</resources><build>{$build}</build></model>";
    };
    $ok = zip3mf($tmp . '/ok.3mf', ['3D/3dmodel.model' => $model('', "<object id=\"1\">{$sit}</object>", '<item objectid="1"/>')]);
    over(chyba3mf($ok) === '', 'běžné 3MF se načte');

    $dtd = zip3mf($tmp . '/dtd.3mf', ['3D/3dmodel.model' => $model('<!DOCTYPE model [<!ENTITY a "10">]>', "<object id=\"1\">{$sit}</object>", '<item objectid="1"/>')]);
    over(chyba3mf($dtd) === '400 neplatny_soubor', '3MF s DOCTYPE je chyba');

    // Pět úrovní komponent po 20 odkazech = 3,2 milionu kopií z malého souboru.
    $objekty = "<object id=\"1\">{$sit}</object>";
    for ($u = 2; $u <= 6; $u++) $objekty .= "<object id=\"{$u}\"><components>" . str_repeat('<component objectid="' . ($u - 1) . '"/>', 20) . '</components></object>';
    $komponenty = zip3mf($tmp . '/komponenty.3mf', ['3D/3dmodel.model' => $model('', $objekty, '<item objectid="6"/>')]);
    $zacatek = microtime(true);
    over(chyba3mf($komponenty) === '413 soubor_prilis_velky' && microtime(true) - $zacatek < 10, 'vnořené komponenty mají strop');

    // Každý soubor pod limitem, součet nad ním.
    putenv('IMPORT_MAX_ROZBALENO_MB=0.01');
    $vypln = '<!--' . str_repeat('x', 6000) . '-->';
    $dil = $model($vypln, "<object id=\"1\">{$sit}</object>", '');
    $soucet = zip3mf($tmp . '/soucet.3mf', [
        '3D/3dmodel.model' => $model($vypln, '<object id="9"><components><component objectid="1" p:path="/3D/a.model"/></components></object>', '<item objectid="9"/>'),
        '3D/a.model' => $dil,
    ]);
    over(chyba3mf($soucet) === '413 soubor_prilis_velky', 'limit rozbalení platí pro součet souborů v 3MF');
    // Údaj o velikosti v ZIPu nesouhlasí s obsahem.
    $hlavicka = zip3mf($tmp . '/hlavicka.3mf', ['3D/3dmodel.model' => $model('<!--' . str_repeat('x', 20000) . '-->', "<object id=\"1\">{$sit}</object>", '<item objectid="1"/>')]);
    $data = (string)file_get_contents($hlavicka);
    $data = substr_replace($data, pack('V', 100), 22, 4);
    $data = substr_replace($data, pack('V', 100), (int)strpos($data, "PK\x01\x02") + 24, 4);
    file_put_contents($hlavicka, $data);
    over(chyba3mf($hlavicka) === '413 soubor_prilis_velky', 'limit rozbalení platí pro skutečnou velikost, ne pro údaj v ZIPu');
    putenv('IMPORT_MAX_ROZBALENO_MB');
    over(chyba3mf($soucet) === '', 'totéž 3MF s výchozím limitem projde');

    $polozky = zip3mf($tmp . '/polozky.3mf', ['3D/3dmodel.model' => $model('', "<object id=\"1\">{$sit}</object>", str_repeat('<item objectid="1"/>', 20001))]);
    over(chyba3mf($polozky) === '413 soubor_prilis_velky', 'počet položek v 3MF má strop');
    $polozky = zip3mf($tmp . '/polozky.3mf', ['3D/3dmodel.model' => $model('', "<object id=\"1\">{$sit}</object>", str_repeat('<item objectid="1"/>', 500))]);
    over(chyba3mf($polozky) === '', '500 položek v 3MF projde');

    foreach (['všechny vrcholy' => ['"0"', '"10"'], 'jeden rozměr' => ['x="10"']] as $popis => $hledat) {
        $vadna = str_replace($hledat, array_map(function (string $h): string { return $h[0] === 'x' ? 'x="1e999"' : '"1e999"'; }, $hledat), explode('<triangles>', $sit)[0]) . '<triangles>' . explode('<triangles>', $sit)[1];
        $nekonecno = zip3mf($tmp . '/nekonecno.3mf', ['3D/3dmodel.model' => $model('', "<object id=\"1\">{$vadna}</object>", '<item objectid="1"/>')]);
        over(chyba3mf($nekonecno) === '400 neplatny_soubor', "3MF s nekonečnou souřadnicí je chyba ({$popis})");
    }
    $transform = zip3mf($tmp . '/transform.3mf', ['3D/3dmodel.model' => $model('', "<object id=\"1\">{$sit}</object><object id=\"2\"><components><component objectid=\"1\" transform=\"1e300 0 0 0 1 0 0 0 1 0 0 0\"/></components></object>", '<item objectid="2" transform="0 0 0 0 1 0 0 0 1 0 0 0"/>')]);
    over(chyba3mf($transform) === '400 neplatny_soubor', '3MF s transformací mimo rozsah čísel je chyba');
} else {
    echo "OK: 3MF PŘESKOČENO (PHP bez rozšíření zip).\n";
}

// --- STL: souřadnice musí být konečná čísla
$stl = $tmp . '/nekonecno.stl';
file_put_contents($stl, "solid a\nfacet normal 0 0 0\nouter loop\n" . str_repeat("vertex 1e999 1e999 1e999\n", 3) . "endloop\nendfacet\nendsolid\n");
try {
    ImportModelu::nacti($stl, 'nekonecno.stl');
    over(false, 'ASCII STL s nekonečnou souřadnicí je chyba');
} catch (ApiChyba $e) {
    over($e->kod === 'neplatny_soubor', 'ASCII STL s nekonečnou souřadnicí je chyba');
}

// --- Úložiště modelů: strop velikosti maže nejstarší
putenv('IMPORT_TMP_DIR=' . $tmp . DIRECTORY_SEPARATOR . 'uloziste');
putenv('IMPORT_MAX_ULOZISTE_MB=0.001');
$velky = $tmp . DIRECTORY_SEPARATOR . 'velky.stl';
file_put_contents($velky, str_repeat('x', 500));
$tokeny = [];
for ($i = 0; $i < 3; $i++) {
    $tokeny[$i] = UlozisteModelu::uloz($velky, "m{$i}.stl");
    touch(UlozisteModelu::slozka() . DIRECTORY_SEPARATOR . $tokeny[$i] . '.model', time() - 100 + $i);
    clearstatcache();
}
over(UlozisteModelu::najdi($tokeny[0]) === null, 'nad strop úložiště se smaže nejstarší model');
over(UlozisteModelu::najdi($tokeny[1]) !== null && UlozisteModelu::najdi($tokeny[2]) !== null, 'novější modely zůstanou');
over(UlozisteModelu::najdi('../' . $tokeny[2]) === null, 'token s cestou se odmítne');
putenv('IMPORT_TMP_DIR');
putenv('IMPORT_MAX_ULOZISTE_MB');
foreach (array_merge((array)glob($tmp . '/uloziste/*'), (array)glob($tmp . '/*.*')) as $soubor) unlink((string)$soubor);
if (is_dir($tmp . '/uloziste')) rmdir($tmp . '/uloziste');
rmdir($tmp);

// --- Náhodná zadání: výsledek vždy bez kolize, ověřeno znovu výpočtem nezávislým na CollisionChecker
mt_srand(20261231);
$spatne = '';
$zadani = 0;
foreach ([false, true] as $obraceneY) {
    for ($n = 0; $n < 60 && $spatne === ''; $n++) {
        $zadani++;
        $hlava = ['Xl' => mt_rand(0, 400) / 10, 'Xr' => mt_rand(0, 400) / 10, 'Yl' => mt_rand(0, 200) / 10, 'Yr' => mt_rand(200, 400) / 10];
        if ($obraceneY) [$hlava['Yl'], $hlava['Yr']] = [$hlava['Yr'], $hlava['Yl']];
        $tiskarna = $hlava + ['x' => 200, 'y' => 200, 'z' => 200, 'posun_zprava' => mt_rand(0, 2), 'vodici_tyce_Z' => mt_rand(10, 60), 'vodici_tyce_Y' => mt_rand(5, 40)];
        $objekty = [];
        for ($i = mt_rand(1, 4); $i > 0; $i--) {
            $objekty[] = ['x' => mt_rand(500, 9000) / 100, 'y' => mt_rand(500, 9000) / 100, 'z' => mt_rand(100, 12000) / 100, 'rotace' => (bool)mt_rand(0, 1), 'instances' => ['d' => mt_rand(0, 3) ? mt_rand(1, 8) : 'max']];
        }
        $nastaveni = [
            'rozprostrit_instance_v_ose_x' => (bool)mt_rand(0, 1), 'rozprostrit_instance_v_ose_y' => (bool)mt_rand(0, 1),
            'rozprostrit_instance_po_cele_podlozce' => (bool)mt_rand(0, 1), 'vice_podlozek' => (bool)mt_rand(0, 1), 'max_podlozek' => 3,
            'rozprostreni_y_rezim' => mt_rand(0, 1) ? 'po_radach' : 'po_instancich',
        ];
        $v = (new SequentialPrintCalculator($tiskarna, $nastaveni))->calculate($objekty);
        $smer = $v['printer']['smer_Y'] === 'zepredu_dozadu' ? 1 : -1;
        $hotove = [];
        foreach ($v['pozice'] as $p) {
            $o = $objekty[$p['objekt']];
            [$sx, $sy] = $p['otoceno'] ? [$o['y'], $o['x']] : [$o['x'], $o['y']];
            $k = ['l' => $p['X'] - $sx / 2, 'p' => $p['X'] + $sx / 2, 'd' => $p['Y'] - $sy / 2, 'h' => $p['Y'] + $sy / 2, 'z' => $o['z']];
            $t = 0.04; // pozice jsou zaokrouhlené na setiny
            if ($k['l'] < -$t || $k['d'] < -$t || $k['p'] > 200 - $tiskarna['posun_zprava'] + $t || $k['h'] > 200 + $t) $spatne = 'kus mimo podložku';
            foreach ($hotove[$p['podlozka']] ?? [] as $j) {
                $hlavou = min($k['p'] + $hlava['Xr'], $j['p']) - max($k['l'] - $hlava['Xl'], $j['l']) > $t
                    && min($k['h'] + $hlava['Yr'], $j['h']) - max($k['d'] - $hlava['Yl'], $j['d']) > $t;
                $posun = $smer * $tiskarna['vodici_tyce_Y'];
                $tycemi = $j['z'] > $tiskarna['vodici_tyce_Z'] && min($k['h'] + $posun, $j['h']) - max($k['d'] + $posun, $j['d']) > $t;
                if ($hlavou || $tycemi) $spatne = $hlavou ? 'hlava zasáhne hotový kus' : 'tyče zasáhnou hotový kus';
            }
            $hotove[$p['podlozka']][] = $k;
        }
        if ($spatne === '' && !$v['kontrola_kolizi']['ok']) $spatne = 'kontrola kolizí hlásí kolizi';
        if ($spatne !== '') $spatne .= ': ' . json_encode(['printer' => $tiskarna, 'objekty' => $objekty, 'options' => $nastaveni]);
    }
}
over($spatne === '', "náhodná zadání ({$zadani}) jsou bez kolize a na podložce" . ($spatne !== '' ? " - {$spatne}" : ''));

echo $chyb === 0 ? "OK: ALL OK\n" : "FAIL: {$chyb}\n";
exit($chyb === 0 ? 0 : 1);
