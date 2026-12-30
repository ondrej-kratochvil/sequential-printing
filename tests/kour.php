<?php
/**
 * Kouřový test: spustí vestavěný server PHP a projde stránky aplikace. Každá musí mít očekávaný stav, být celá
 * (</html>, nebo platný JSON) a bez hlášek PHP.
 *
 * Spuštění: php tests/kour.php [port]   (výchozí 8219)
 * S env DB_DSN, DB_USER, DB_PASS projde i registraci, přihlášení a stránky účtu. Jen proti testovací DB: založený
 * uživatel se na konci smaže.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$port = (int)($argv[1] ?? 8219);
$koren = dirname(__DIR__);
$log = (string)tempnam(sys_get_temp_dir(), 'kour');
$sDb = (string)getenv('DB_DSN') !== '';
$prikaz = [PHP_BINARY];
if (php_ini_loaded_file() === false && !extension_loaded('zip')) array_push($prikaz, '-d', 'extension=zip');
array_push($prikaz, '-d', 'display_errors=1', '-d', 'html_errors=0', '-d', 'error_reporting=-1', '-S', "127.0.0.1:{$port}", '-t', $koren);
$server = proc_open($prikaz, [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $roury, $koren, array_merge(getenv(), ['API_REQUIRE_KEY' => '0']));
if (!is_resource($server)) exit("FAIL: server se nespustil\n");
$chyb = 0;
$cookies = [];

/** Požadavek bez přesměrování: [stav, tělo, hlavičky]. */
function pozadavek(string $cesta, ?array $post = null): array
{
    global $port, $cookies;
    $hlavicky = 'Cookie: ' . implode('; ', array_map(function ($n, $h) { return "{$n}={$h}"; }, array_keys($cookies), $cookies)) . "\r\n";
    $http = ['method' => 'GET', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60];
    if ($post !== null) {
        $http['method'] = 'POST';
        $http['content'] = http_build_query($post);
        $hlavicky .= "Content-Type: application/x-www-form-urlencoded\r\n";
    }
    $proud = @fopen("http://127.0.0.1:{$port}/{$cesta}", 'rb', false, stream_context_create(['http' => $http + ['header' => $hlavicky]]));
    if ($proud === false) return [0, '', []];
    $odpoved = stream_get_meta_data($proud)['wrapper_data'];
    $telo = (string)stream_get_contents($proud);
    fclose($proud);
    foreach ($odpoved as $radek) {
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $radek, $m)) $cookies[$m[1]] = $m[2];
    }
    preg_match('/ (\d{3})/', $odpoved[0], $m);
    return [(int)$m[1], $telo, $odpoved];
}

function zkontroluj(string $cesta, int $stav, string $druh, ?array $post = null, string $obsahuje = ''): string
{
    global $chyb;
    [$skutecny, $telo, $hlavicky] = pozadavek($cesta, $post);
    $duvod = '';
    if ($skutecny !== $stav) $duvod = "stav {$skutecny}, čekal jsem {$stav}";
    elseif (preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error): .{0,200}/', $telo, $m)) $duvod = $m[0];
    elseif ($druh === 'html' && substr(rtrim($telo), -7) !== '</html>') $duvod = 'stránka není celá';
    elseif ($druh === 'json' && !is_array(json_decode($telo, true))) $duvod = 'neplatný JSON';
    elseif ($druh === '3mf' && strncmp($telo, 'PK', 2) !== 0) $duvod = 'není to 3MF';
    elseif ($druh !== 'presmerovani' && !preg_grep('/^X-Content-Type-Options: nosniff/i', $hlavicky)) $duvod = 'chybí hlavička X-Content-Type-Options';
    elseif ($obsahuje !== '' && strpos($telo, $obsahuje) === false) $duvod = "chybí text '{$obsahuje}'";
    echo ($duvod === '' ? 'OK: ' : 'FAIL: ') . ($post !== null ? 'POST ' : '') . substr($cesta, 0, 90) . ($duvod !== '' ? " - {$duvod}" : '') . "\n";
    if ($duvod !== '') $chyb++;
    return $telo;
}

for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $port, $cislo, $text, 0.2)) break;
    usleep(100000);
}
try {
    $o = 'objekty[0][x]=50&objekty[0][y]=40&objekty[0][z]=30&objekty[0][instances][d]=3';
    $stranky = [
        '', $o, "{$o}&vice_podlozek=1&max_podlozek=2&povolit_rotaci_vsem=1&objekty[1][x]=90&objekty[1][y]=60&objekty[1][z]=80&objekty[1][instances][d]=12",
        "{$o}&rozprostrit_instance_v_ose_x=1&rozprostrit_instance_v_ose_y=1&rozprostreni_y_rezim=po_radach&objekty[0][rotace]=1&objekty[0][nazev]=%C5%A1roub",
        "{$o}&objekty[0][nazev]=%3Cscript%3Ealert(1)%3C/script%3E%22'", "{$o}&tiskarna=neznama", "{$o}&tiskarna[]=x",
        // Poškozené vstupy nesmějí skončit chybou PHP.
        'objekty=abc', 'objekty[0]=abc', 'objekty[0][x]=50', 'objekty[0][x][]=50&objekty[0][y]=40&objekty[0][z]=30',
        'objekty[abc][x]=50&objekty[abc][y]=40&objekty[abc][z]=30&objekty[abc][instances][d]=3',
        'objekty[-3][x]=50&objekty[-3][y]=40&objekty[-3][z]=30', 'objekty[0][x]=50&objekty[0][y]=40&objekty[0][z]=30&objekty[0][instances]=3',
        'objekty[0][x]=50&objekty[0][y]=40&objekty[0][z]=30&objekty[0][instances][d][]=3', 'objekty[0][x]=1e999&objekty[0][y]=nan&objekty[0][z]=-1',
        'objekty[0][x]=500&objekty[0][y]=40&objekty[0][z]=30',
    ];
    foreach ($stranky as $dotaz) {
        $telo = zkontroluj('index.php' . ($dotaz !== '' ? "?{$dotaz}" : ''), 200, 'html');
        if (strpos($telo, '<script>alert(1)') !== false) {
            echo "FAIL: neescapovaný název objektu\n";
            $chyb++;
        }
    }
    $mnoho = http_build_query(['objekty' => array_fill(0, 201, ['x' => 5, 'y' => 5, 'z' => 5])]);
    zkontroluj("index.php?{$mnoho}", 200, 'html', null, 'Příliš mnoho objektů');
    zkontroluj("index.php?{$o}&format=json", 200, 'json');
    zkontroluj("index.php?{$o}&tiskarna=neznama&format=json", 400, 'json');
    zkontroluj("index.php?{$o}&format=3mf", extension_loaded('zip') ? 200 : 500, extension_loaded('zip') ? '3mf' : 'json');
    zkontroluj("index.php?{$o}&format=3mf&sit_token=" . str_repeat('a', 32), 410, 'json');
    zkontroluj('index.php?akce=import_modelu', 405, 'json');
    zkontroluj("api/v1/arrange.php?{$o}", 200, 'json');
    zkontroluj('api/v1/arrange.php?objekty[abc][x]=5&objekty[abc][y]=5&objekty[abc][z]=5', 400, 'json');
    zkontroluj('api/v1/arrange.php', 400, 'json');
    zkontroluj('api/v1/printers.php', 200, 'json');
    zkontroluj('api/v1/index.php', 200, 'json');
    zkontroluj('api/v1/import.php', 405, 'json');
    zkontroluj('api/v1/keys.php', 403, 'json');
    zkontroluj('api/v1/projects.php', 403, 'json');
    zkontroluj('api.php', 410, 'json');
    zkontroluj('api_keys.php', 410, 'json');
    if (!$sDb) {
        zkontroluj('ucet.php', 503, 'html');
    } else {
        $csrf = function (string $html): string { return preg_match('/name="csrf" value="([^"]+)"/', $html, $m) ? $m[1] : ''; };
        zkontroluj('ucet.php?stranka=prihlaseni', 200, 'html');
        zkontroluj('ucet.php?stranka=projekty', 303, 'presmerovani');
        $token = $csrf(zkontroluj('ucet.php?stranka=registrace', 200, 'html'));
        $email = 'kour-' . bin2hex(random_bytes(6)) . '@example.com';
        $heslo = bin2hex(random_bytes(8));
        zkontroluj('ucet.php?stranka=registrace', 303, 'presmerovani', ['csrf' => 'spatny', 'akce' => 'registrovat', 'email' => $email, 'heslo' => $heslo, 'heslo_znovu' => $heslo]);
        zkontroluj('ucet.php?stranka=registrace', 303, 'presmerovani', ['csrf' => $token, 'akce' => 'registrovat', 'email' => $email, 'heslo' => $heslo, 'heslo_znovu' => $heslo]);
        zkontroluj("index.php?{$o}", 200, 'html', null, $email);
        foreach (['projekty', 'klice', 'tiskarny', 'tiskarna', 'tiskarna&kopie=prusa_mini'] as $stranka) $telo = zkontroluj("ucet.php?stranka={$stranka}", 200, 'html');
        zkontroluj('ucet.php?stranka=schvalovani', 403, 'html');
        zkontroluj('ucet.php?stranka=neexistuje', 404, 'html');
        zkontroluj('ucet.php?stranka=tiskarna', 400, 'html', ['csrf' => $csrf($telo), 'akce' => 'ulozit_tiskarnu', 'name' => '', 'x' => 'abc', 'head_steps' => [['z' => '5']]]);
        require_once $koren . '/src/Db.php';
        Db::pdo()->prepare('DELETE FROM users WHERE email = ?')->execute([$email]);
        Db::pdo()->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$email]);
    }
} finally {
    proc_terminate($server);
    proc_close($server);
    @unlink($log);
}
echo $chyb === 0 ? "OK: ALL OK\n" : "FAIL: {$chyb}\n";
exit($chyb === 0 ? 0 : 1);
