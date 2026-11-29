<?php
/**
 * Náhled rozmístění shora: jeden obrázek (PNG přes GD, nebo SVG) na podložku, pro CLI `--nahled`.
 *
 * Kreslí se stejně jako vizualizace v UI (index.php, #tiskova_podlozka): tmavá podložka s mřížkou 10 mm, kusy jako
 * oranžové obdélníky (rozměry, se kterými počítal výpočet; otočený kus má x a y prohozené), osa Y nahoru, přední hrana
 * podložky (Y = 0) dole. Do obdélníku se napíše pořadí tisku na podložce a název objektu. Když je k objektu síť
 * z importovaného modelu (`sit`), nakreslí se navíc její obrys shora (konvexní obal vrcholů) tam, kam ji umístí export
 * 3MF (střed ohraničení na X/Y pozice, otočený kus o 90° kolem Z).
 *
 * Kompatibilita: PHP 7.4+ (bez Composeru), PNG potřebuje rozšíření gd s FreeType (bez FreeType vestavěné písmo
 * bez diakritiky), SVG nepotřebuje nic.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ApiChyba.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'Sit3d.php';

class NahledPodlozky
{
    /** Pixelů na mm (podložka 180 mm = 720 px, jako největší šířka vizualizace v UI). */
    private const MERITKO = 4.0;

    /** Okraj kolem podložky v px (nahoře navíc řádek s popisem). */
    private const OKRAJ = 24;
    private const HLAVICKA = 34;
    private const PATA = 26;

    /** Barvy z UI (index.php: --bg-body, --bg-input, --border-color, --accent-primary, --accent-hover, --text-main, --text-muted). */
    private const BARVY = [
        'pozadi' => [0x20, 0x20, 0x20, 1.0],
        'podlozka' => [0x1a, 0x1a, 0x1a, 1.0],
        'mrizka' => [0xff, 0xff, 0xff, 0.06],
        'okraj' => [0x44, 0x44, 0x44, 1.0],
        'kus' => [0xfd, 0x69, 0x25, 0.95],
        'kus_okraj' => [0xe0, 0x55, 0x1a, 1.0],
        'obrys' => [0xff, 0xff, 0xff, 0.55],
        'text' => [0xff, 0xff, 0xff, 1.0],
        'popis' => [0xee, 0xee, 0xee, 1.0],
        'tlumeny' => [0x99, 0x99, 0x99, 1.0],
    ];

    /** Písma pro PNG (první existující); NAHLED_FONT přepíše. */
    private const PISMA = [
        'C:\\Windows\\Fonts\\arial.ttf', 'C:\\Windows\\Fonts\\segoeui.ttf',
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/TTF/DejaVuSans.ttf', '/Library/Fonts/Arial.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf',
    ];

    /** Formát podle přípony: 'svg' u .svg, jinak 'png'. */
    public static function formatSouboru(string $cesta): string
    {
        return preg_match('/\.svg$/i', $cesta) ? 'svg' : 'png';
    }

    /** Jde kreslit PNG (rozšíření gd)? */
    public static function umiPng(): bool
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagepng');
    }

    /**
     * Obrázky podložek.
     *
     * @param array $vysledek Výstup SequentialPrintCalculator::vystupApi() (pozice, pocet_podlozek, printer).
     * @param array $objekty Ověřené objekty vstupu (klíč = `pozice[].objekt`; rozměry, název, `sit`).
     * @param array|null $model Importovaný model (ImportModelu::nacti/nactiVice), nebo null (jen obdélníky).
     * @param string $format 'png' | 'svg'
     * @param int|null $podlozka Jen tato podložka, null = všechny.
     * @return array číslo podložky => obsah souboru
     * @throws ApiChyba 500 chybi_gd (PNG bez rozšíření gd), 400 neplatny_vstup (neexistující podložka)
     */
    public static function vytvor(array $vysledek, array $objekty, ?array $model, string $format = 'png', ?int $podlozka = null): array
    {
        if ($format === 'png' && !self::umiPng()) {
            throw new ApiChyba(500, 'chybi_gd', 'Náhled PNG potřebuje PHP rozšíření gd. Zapni extension=gd v php.ini, nebo ulož náhled jako .svg.');
        }
        $pocetPodlozek = max(1, (int)($vysledek['pocet_podlozek'] ?? 1));
        if ($podlozka !== null && ($podlozka < 1 || $podlozka > $pocetPodlozek)) {
            throw new ApiChyba(400, 'neplatny_vstup', 'Vstup obsahuje chyby (1).', ['chyby' => [
                ['pole' => 'podlozka', 'zprava' => "'podlozka' musí být číslo podložky 1 až {$pocetPodlozek}."],
            ]]);
        }
        $pozice = isset($vysledek['pozice']) && is_array($vysledek['pozice']) ? $vysledek['pozice'] : [];
        $obrysy = [];
        $vystup = [];
        foreach ($podlozka !== null ? [$podlozka] : range(1, $pocetPodlozek) as $p) {
            $kusy = array_values(array_filter($pozice, function ($kus) use ($p) { return (int)($kus['podlozka'] ?? 1) === $p; }));
            usort($kusy, function ($a, $b) { return $a['poradi'] <=> $b['poradi']; });
            $scena = self::scena($vysledek, $objekty, $model, $kusy, $p, $pocetPodlozek, $obrysy);
            $vystup[$p] = $format === 'svg' ? self::svg($scena) : self::png($scena);
        }
        return $vystup;
    }

    /**
     * Scéna jedné podložky v px: rozměry obrázku a seznam tvarů (rect, line, poly, text) v pořadí kreslení.
     *
     * @param array $obrysy Mezipaměť obrysů sítí (klíč objektu + otočení).
     */
    private static function scena(array $vysledek, array $objekty, ?array $model, array $kusy, int $p, int $pocetPodlozek, array &$obrysy): array
    {
        $bedX = (float)($vysledek['printer']['x'] ?? 180);
        $bedY = (float)($vysledek['printer']['y'] ?? 180);
        $s = self::MERITKO;
        $x0 = self::OKRAJ;
        $y0 = self::OKRAJ + self::HLAVICKA;
        $sirka = (int)ceil($bedX * $s) + 2 * self::OKRAJ;
        $vyska = (int)ceil($bedY * $s) + 2 * self::OKRAJ + self::HLAVICKA + self::PATA;
        // mm -> px: Y roste nahoru, přední hrana (Y = 0) dole.
        $px = function (float $x, float $y) use ($s, $x0, $y0, $bedY): array {
            return [$x0 + $x * $s, $y0 + ($bedY - $y) * $s];
        };

        $tvary = [];
        $tvary[] = ['rect', 0, 0, $sirka, $vyska, 'pozadi', null];
        $tvary[] = ['rect', $x0, $y0, $x0 + $bedX * $s, $y0 + $bedY * $s, 'podlozka', null];
        for ($x = 10; $x < $bedX; $x += 10) {
            [$a] = $px($x, 0);
            $tvary[] = ['line', $a, $y0, $a, $y0 + $bedY * $s, 'mrizka'];
        }
        for ($y = 10; $y < $bedY; $y += 10) {
            [, $b] = $px(0, $y);
            $tvary[] = ['line', $x0, $b, $x0 + $bedX * $s, $b, 'mrizka'];
        }
        $tvary[] = ['rect', $x0, $y0, $x0 + $bedX * $s, $y0 + $bedY * $s, null, 'okraj'];

        $popis = ($pocetPodlozek > 1 ? "Podložka {$p} z {$pocetPodlozek}" : 'Podložka')
            . ' • ' . self::cislo($bedX) . '×' . self::cislo($bedY) . ' mm • ' . count($kusy) . ' ' . self::kusu(count($kusy))
            . ' • čísla = pořadí tisku';
        $tvary[] = ['text', $x0, self::OKRAJ, $sirka - 2 * self::OKRAJ, 20, $popis, 15, 'popis', 'vlevo'];
        $tvary[] = ['text', $x0, $y0 + $bedY * $s + 6, $bedX * $s, 18, 'přední hrana (Y = 0) • mřížka 10 mm', 12, 'tlumeny', 'stred'];

        foreach ($kusy as $kus) {
            $klic = $kus['objekt'];
            $objekt = $objekty[$klic] ?? [];
            $otoceno = !empty($kus['otoceno']);
            $ox = (float)($otoceno ? ($objekt['y'] ?? 0) : ($objekt['x'] ?? 0));
            $oy = (float)($otoceno ? ($objekt['x'] ?? 0) : ($objekt['y'] ?? 0));
            $X = (float)$kus['X'];
            $Y = (float)$kus['Y'];
            [$l, $t] = $px($X - $ox / 2, $Y + $oy / 2);
            [$r, $b] = $px($X + $ox / 2, $Y - $oy / 2);
            $tvary[] = ['rect', $l, $t, $r, $b, 'kus', 'kus_okraj'];

            $zdroj = self::zdrojSite($objekt, $model);
            if ($zdroj !== null) {
                $klicObrysu = $klic . ($otoceno ? 'o' : '');
                if (!array_key_exists($klicObrysu, $obrysy)) $obrysy[$klicObrysu] = self::obrys($zdroj, $otoceno);
                if ($obrysy[$klicObrysu] !== null) {
                    $body = [];
                    foreach ($obrysy[$klicObrysu] as [$bx, $by]) {
                        [$qx, $qy] = $px($X + $bx, $Y + $by);
                        $body[] = $qx;
                        $body[] = $qy;
                    }
                    $tvary[] = ['poly', $body, 'obrys'];
                }
            }

            $nazev = (string)($kus['nazev'] ?? ($objekt['nazev'] ?? ''));
            if ($nazev === '') $nazev = 'objekt ' . (is_int($klic) ? $klic + 1 : $klic);
            if ($otoceno) $nazev .= ' (90°)';
            $w = $r - $l;
            $h = $b - $t;
            $velikost = max(10, min(28, (int)floor(min($w, $h) * 0.35)));
            $tvary[] = ['text', $l + 2, $t + $h / 2 - $velikost * 0.9, $w - 4, $velikost * 1.2, (string)$kus['poradi'], $velikost, 'text', 'stred'];
            $tvary[] = ['text', $l + 2, $t + $h / 2 + $velikost * 0.45, $w - 4, 16, $nazev, max(9, min(13, (int)floor($w / 9))), 'text', 'stred'];
        }
        return ['sirka' => $sirka, 'vyska' => $vyska, 'tvary' => $tvary];
    }

    /** Objekt modelu podle `sit` objektu vstupu, nebo null (kvádr, bez modelu, index mimo model). */
    private static function zdrojSite(array $objekt, ?array $model): ?array
    {
        if ($model === null || !isset($objekt['sit']) || $objekt['sit'] === '' || $objekt['sit'] === null) return null;
        $index = $objekt['sit'];
        if (!(is_int($index) || (is_string($index) && ctype_digit($index)))) return null;
        return $model['objekty'][(int)$index] ?? null;
    }

    /**
     * Obrys sítě shora v mm vůči středu ohraničení (jako umístění v Export3mf::vytvor()): konvexní obal vrcholů
     * po lineární transformaci modelu (a otočení o 90° kolem Z). Null, když síť nemá dost vrcholů (STL načtené
     * bez trojúhelníků má jen roh ohraničení).
     */
    private static function obrys(array $zdroj, bool $otoceno): ?array
    {
        $sit = $zdroj['sit'];
        $pocet = (int)$sit['pocet_vrcholu'];
        if ($pocet < 3) return null;
        $m = $zdroj['matice'];
        if ($otoceno) $m = Sit3d::slozit(Sit3d::rotaceZ90(), $m);
        $obal = [];
        $minX = $minY = INF;
        $maxX = $maxY = -INF;
        for ($od = 0; $od < $pocet; $od += 4096) {
            $n = min(4096, $pocet - $od);
            $v = array_values(unpack('g' . ($n * 3), $sit['vrcholy'], $od * 12));
            $body = $obal;
            for ($i = 0; $i < $n * 3; $i += 3) {
                $x = $m[0] * $v[$i] + $m[1] * $v[$i + 1] + $m[2] * $v[$i + 2];
                $y = $m[3] * $v[$i] + $m[4] * $v[$i + 1] + $m[5] * $v[$i + 2];
                if ($x < $minX) $minX = $x;
                if ($x > $maxX) $maxX = $x;
                if ($y < $minY) $minY = $y;
                if ($y > $maxY) $maxY = $y;
                // Na 0,01 mm stačí (obrázek má 0,25 mm na pixel), méně duplicit pro obal.
                $body[] = [round($x, 2), round($y, 2)];
            }
            $obal = self::konvexniObal($body);
        }
        if (count($obal) < 3) return null;
        $sx = ($minX + $maxX) / 2;
        $sy = ($minY + $maxY) / 2;
        return array_map(function ($b) use ($sx, $sy) { return [$b[0] - $sx, $b[1] - $sy]; }, $obal);
    }

    /** Konvexní obal bodů [x, y] (Andrewův algoritmus), proti směru hodinových ručiček. */
    private static function konvexniObal(array $body): array
    {
        usort($body, function ($a, $b) { return $a[0] <=> $b[0] ?: $a[1] <=> $b[1]; });
        $unikatni = [];
        foreach ($body as $b) {
            if (empty($unikatni) || end($unikatni) !== $b) $unikatni[] = $b;
        }
        if (count($unikatni) < 3) return $unikatni;
        $krizeni = function (array $o, array $a, array $b): float {
            return ($a[0] - $o[0]) * ($b[1] - $o[1]) - ($a[1] - $o[1]) * ($b[0] - $o[0]);
        };
        $dolni = $horni = [];
        foreach ($unikatni as $b) {
            while (count($dolni) >= 2 && $krizeni($dolni[count($dolni) - 2], $dolni[count($dolni) - 1], $b) <= 0) array_pop($dolni);
            $dolni[] = $b;
        }
        foreach (array_reverse($unikatni) as $b) {
            while (count($horni) >= 2 && $krizeni($horni[count($horni) - 2], $horni[count($horni) - 1], $b) <= 0) array_pop($horni);
            $horni[] = $b;
        }
        array_pop($dolni);
        array_pop($horni);
        return array_merge($dolni, $horni);
    }

    // ---------------------------------------------------------------- vykreslení

    private static function png(array $scena): string
    {
        $img = imagecreatetruecolor($scena['sirka'], $scena['vyska']);
        imagealphablending($img, true);
        $pismo = self::pismo();
        $barva = function (string $nazev) use ($img): int {
            [$r, $g, $b, $a] = self::BARVY[$nazev];
            return imagecolorallocatealpha($img, $r, $g, $b, (int)round((1 - $a) * 127));
        };
        foreach ($scena['tvary'] as $t) {
            switch ($t[0]) {
                case 'rect':
                    [, $l, $h, $r, $d, $vypln, $okraj] = $t;
                    if ($vypln !== null) imagefilledrectangle($img, (int)round($l), (int)round($h), (int)round($r) - 1, (int)round($d) - 1, $barva($vypln));
                    if ($okraj !== null) imagerectangle($img, (int)round($l), (int)round($h), (int)round($r) - 1, (int)round($d) - 1, $barva($okraj));
                    break;
                case 'line':
                    imageline($img, (int)round($t[1]), (int)round($t[2]), (int)round($t[3]), (int)round($t[4]), $barva($t[5]));
                    break;
                case 'poly':
                    $body = array_map(function ($c) { return (int)round($c); }, $t[1]);
                    imagesetthickness($img, 2);
                    if (PHP_VERSION_ID >= 80000) imagepolygon($img, $body, $barva($t[2]));
                    else imagepolygon($img, $body, intdiv(count($body), 2), $barva($t[2]));
                    imagesetthickness($img, 1);
                    break;
                case 'text':
                    [, $x, $y, $w, $h, $text, $velikost, $nazevBarvy, $zarovnani] = $t;
                    self::textPng($img, $pismo, $x, $y, $w, $h, $text, $velikost, $barva($nazevBarvy), $zarovnani);
                    break;
            }
        }
        ob_start();
        imagepng($img, null, 6);
        $obsah = (string)ob_get_clean();
        imagedestroy($img);
        return $obsah;
    }

    /** Text do obdélníku (x, y, šířka, výška v px): zmenší písmo, pak zkrátí s „…“. Bez písma TTF vestavěné bez diakritiky. */
    private static function textPng($img, ?string $pismo, float $x, float $y, float $w, float $h, string $text, int $velikost, int $barva, string $zarovnani): void
    {
        if ($w < 4) return;
        if ($pismo === null) {
            $text = self::bezDiakritiky($text);
            $font = $velikost >= 14 ? 5 : 3;
            $znak = imagefontwidth($font);
            $max = (int)floor($w / $znak);
            if ($max < 1) return;
            if (strlen($text) > $max) $text = substr($text, 0, max(1, $max - 1)) . '.';
            $tx = $zarovnani === 'stred' ? $x + ($w - strlen($text) * $znak) / 2 : $x;
            imagestring($img, $font, (int)round($tx), (int)round($y + ($h - imagefontheight($font)) / 2), $text, $barva);
            return;
        }
        $bod = $velikost * 0.75; // px -> pt (GD počítá v bodech při 96 dpi)
        $sirkaTextu = function (string $t, float $b) use ($pismo): float {
            $box = imagettfbbox($b, 0, $pismo, $t);
            return (float)($box[2] - $box[0]);
        };
        while ($sirkaTextu($text, $bod) > $w && $bod > 7) $bod -= 0.5;
        if ($sirkaTextu($text, $bod) > $w) {
            $znaky = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
            while (count($znaky) > 1 && $sirkaTextu(implode('', $znaky) . '…', $bod) > $w) array_pop($znaky);
            $text = implode('', $znaky) . '…';
        }
        $box = imagettfbbox($bod, 0, $pismo, $text);
        $tw = $box[2] - $box[0];
        $tx = $zarovnani === 'stred' ? $x + ($w - $tw) / 2 - $box[0] : $x - $box[0];
        // Základní účaří: střed výšky obdélníku + polovina výšky velkých písmen.
        $ty = $y + $h / 2 + $bod * 0.5;
        imagettftext($img, $bod, 0, (int)round($tx), (int)round($ty), $barva, $pismo, $text);
    }

    private static function pismo(): ?string
    {
        if (!function_exists('imagettftext')) return null;
        $vlastni = getenv('NAHLED_FONT');
        foreach (array_merge($vlastni ? [$vlastni] : [], self::PISMA) as $cesta) {
            if (is_file($cesta)) return $cesta;
        }
        return null;
    }

    private static function svg(array $scena): string
    {
        $barva = function (?string $nazev, string $atribut): string {
            if ($nazev === null) return " {$atribut}=\"none\"";
            [$r, $g, $b, $a] = self::BARVY[$nazev];
            return sprintf(' %s="#%02x%02x%02x"', $atribut, $r, $g, $b) . ($a < 1 ? " {$atribut}-opacity=\"{$a}\"" : '');
        };
        $c = function (float $x): string { return rtrim(rtrim(number_format($x, 2, '.', ''), '0'), '.'); };
        $vystup = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<svg xmlns="http://www.w3.org/2000/svg" width="' . $scena['sirka'] . '" height="' . $scena['vyska'] . '" viewBox="0 0 ' . $scena['sirka'] . ' ' . $scena['vyska'] . '" font-family="Arial, Helvetica, sans-serif">' . "\n";
        foreach ($scena['tvary'] as $t) {
            switch ($t[0]) {
                case 'rect':
                    [, $l, $h, $r, $d, $vypln, $okraj] = $t;
                    $vystup .= '<rect x="' . $c($l) . '" y="' . $c($h) . '" width="' . $c($r - $l) . '" height="' . $c($d - $h) . '"' . $barva($vypln, 'fill') . $barva($okraj, 'stroke') . "/>\n";
                    break;
                case 'line':
                    $vystup .= '<line x1="' . $c($t[1]) . '" y1="' . $c($t[2]) . '" x2="' . $c($t[3]) . '" y2="' . $c($t[4]) . '"' . $barva($t[5], 'stroke') . "/>\n";
                    break;
                case 'poly':
                    $body = [];
                    for ($i = 0; $i < count($t[1]); $i += 2) $body[] = $c($t[1][$i]) . ',' . $c($t[1][$i + 1]);
                    $vystup .= '<polygon points="' . implode(' ', $body) . '" fill="none"' . $barva($t[2], 'stroke') . ' stroke-width="2"/>' . "\n";
                    break;
                case 'text':
                    [, $x, $y, $w, $h, $text, $velikost, $nazevBarvy, $zarovnani] = $t;
                    if ($w < 4) break;
                    // Odhad šířky znaku 0,55 velikosti písma: zmenšit, pak zkrátit (prohlížeč nic nezalamuje).
                    $velikostTextu = (float)$velikost;
                    $delka = mb_strlen($text, 'UTF-8');
                    while ($delka * $velikostTextu * 0.55 > $w && $velikostTextu > 7) $velikostTextu -= 0.5;
                    $max = (int)floor($w / ($velikostTextu * 0.55));
                    if ($delka > $max) $text = mb_substr($text, 0, max(1, $max - 1), 'UTF-8') . '…';
                    $tx = $zarovnani === 'stred' ? $x + $w / 2 : $x;
                    $vystup .= '<text x="' . $c($tx) . '" y="' . $c($y + $h / 2) . '" font-size="' . $c($velikostTextu) . '" dominant-baseline="central"'
                        . ($zarovnani === 'stred' ? ' text-anchor="middle"' : '') . ' font-weight="' . ($nazevBarvy === 'text' ? '700' : '400') . '"'
                        . $barva($nazevBarvy, 'fill') . '>' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</text>\n";
                    break;
            }
        }
        return $vystup . "</svg>\n";
    }

    private static function cislo(float $x): string
    {
        return rtrim(rtrim(number_format($x, 2, ',', ''), '0'), ',');
    }

    private static function kusu(int $n): string
    {
        return $n === 1 ? 'kus' : ($n >= 2 && $n <= 4 ? 'kusy' : 'kusů');
    }

    private static function bezDiakritiky(string $text): string
    {
        $prevod = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', str_replace(['•', '×', '…'], ['-', 'x', '...'], $text));
        return $prevod !== false ? $prevod : (string)preg_replace('/[^\x20-\x7E]/', '?', $text);
    }
}
