<?php
declare(strict_types=1);

// Usage:
//   php yakit.php --all
//   php yakit.php ANKARA
//   https://localhost/yakit.php?all=1
//   https://localhost/yakit.php?il=ANKARA

$provinceFilter = $_GET['il'] ?? $argv[1] ?? null;
$fetchAll = isset($_GET['all']) || $provinceFilter === '--all' || $provinceFilter === 'all';
if (!$fetchAll && ($provinceFilter === null || trim((string)$provinceFilter) === '')) {
    showUsage();
}

$wanted = $fetchAll ? null : normalizeKey((string)$provinceFilter);

$po = fetchPo($wanted);
$aytemiz = fetchAytemiz($wanted);
$opet = fetchOpet($wanted);
$shell = fetchShell($wanted);

$keys = array_unique(array_merge(array_keys($po), array_keys($aytemiz), array_keys($opet), array_keys($shell)));
sort($keys, SORT_STRING);

$rows = [];
foreach ($keys as $key) {
    if ($wanted !== null && !provinceMatches($key, $wanted)) {
        continue;
    }

    if ($key === 'ISTANBUL' && (in_array('ISTANBUL ANADOLU', $keys, true) || in_array('ISTANBUL AVRUPA', $keys, true))) {
        continue;
    }

    $rows[] = [
        'il' => displayProvince($key),
        'opet' => $opet[$key] ?? emptyStation(),
        'shell' => shellForKey($shell, $key),
        'po' => $po[$key] ?? emptyStation(),
        'aytemiz' => $aytemiz[$key] ?? emptyStation(),
    ];
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

function fetchPo(?string $wanted): array
{
    $html = httpRequest('https://www.petrolofisi.com.tr/akaryakit-fiyatlari', [
        'Referer: https://www.petrolofisi.com.tr/',
    ]);

    preg_match_all('/<tr class="price-row[^"]*"\s+data-disctrict-id="([^"]*)"\s+data-disctrict-name="([^"]*)"[^>]*>(.*?)<\/tr>/su', $html, $matches, PREG_SET_ORDER);

    $rows = [];
    foreach ($matches as $match) {
        $key = normalizeKey($match[2]);
        if (!provinceMatches($key, $wanted)) {
            continue;
        }

        preg_match_all('/<span class="with-tax">([^<]*)<\/span>/u', $match[3], $prices);
        if (count($prices[1] ?? []) < 6) {
            continue;
        }

        $rows[$key] = [
            'benzin' => parsePrice($prices[1][0]),
            'dizel' => parsePrice($prices[1][1]),
            'lpg' => parsePrice($prices[1][5]),
        ];
    }

    return $rows;
}

function fetchAytemiz(?string $wanted): array
{
    $fuelHtml = httpRequest('https://www.aytemiz.com.tr/akaryakit-fiyatlari/motorin-fiyatlari', [
        'Referer: https://www.aytemiz.com.tr/akaryakit-fiyatlari/motorin-fiyatlari',
    ]);
    $lpgHtml = httpRequest('https://www.aytemiz.com.tr/akaryakit-fiyatlari/lpg-fiyatlari', [
        'Referer: https://www.aytemiz.com.tr/akaryakit-fiyatlari/lpg-fiyatlari',
    ]);

    $lpgRows = [];
    preg_match_all('~<tr>\s*<td[^>]*>\s*<a\s+href=([^>\s]+)[^>]*>(.*?)</a>\s*(?:</td>)?\s*<td[^>]*>\s*([0-9]+,[0-9]+)~su', $lpgHtml, $lpgMatches, PREG_SET_ORDER);
    foreach ($lpgMatches as $match) {
        if (strpos($match[1], 'lpg-fiyatlari') === false) {
            continue;
        }
        $lpgRows[normalizeKey($match[2])] = parsePrice($match[3]);
    }

    $rows = [];
    preg_match_all('~<tr>\s*<td[^>]*>\s*<a\s+href=([^>\s]+)[^>]*>(.*?)</a>\s*<td>([^<]*)<td>([^<]*)<td>([^<]*)<td>([^<]*)<td>([^<]*)~su', $fuelHtml, $fuelMatches, PREG_SET_ORDER);
    foreach ($fuelMatches as $match) {
        $key = normalizeKey($match[2]);
        if (!provinceMatches($key, $wanted)) {
            continue;
        }

        $rows[$key] = [
            'benzin' => parsePrice($match[3]),
            'dizel' => parsePrice($match[4]),
            'lpg' => $lpgRows[$key] ?? null,
        ];
    }

    return $rows;
}

function fetchOpet(?string $wanted): array
{
    $allPrices = getJson('https://api.opet.com.tr/api/fuelprices/allprices', [
        'Accept: application/json',
        'Accept-Language: tr-TR',
        'Channel: Web',
        'Origin: https://www.opet.com.tr',
        'Referer: https://www.opet.com.tr/akaryakit-fiyatlari',
    ]);

    $fuelEntries = [];
    if ($allPrices) {
        foreach ($allPrices as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = normalizeKey((string)($row['provinceName'] ?? ''));
            if ($key === '' || !provinceMatches($key, $wanted)) {
                continue;
            }

            $prices = [];
            foreach (($row['prices'] ?? []) as $price) {
                if (isset($price['productCode'])) {
                    $prices[$price['productCode']] = $price['amount'] ?? null;
                }
            }

            $fuelEntries[$key] = [
                'provinceCode' => $row['provinceCode'] ?? null,
                'benzin' => toFloat($prices['A100'] ?? null),
                'dizel' => toFloat($prices['A121'] ?? ($prices['A128'] ?? null)),
            ];
        }
    }

    if (!$fuelEntries) {
        $fuelEntries = fetchSunpetFuelRows($wanted);
    }

    $aygazContext = getAygazContext();
    $cityIdsByKey = [];
    foreach ($fuelEntries as $key => $entry) {
        $cityId = aygazCityIdForKey($key, $entry['provinceCode'] ?? null, $aygazContext['cityMap']);
        if ($cityId !== null) {
            $cityIdsByKey[$key] = $cityId;
        }
    }

    $lpgByCityId = getAygazLpgPrices($aygazContext, array_values(array_unique(array_values($cityIdsByKey))));

    $rows = [];
    foreach ($fuelEntries as $key => $entry) {
        $cityId = $cityIdsByKey[$key] ?? null;
        $rows[$key] = [
            'benzin' => $entry['benzin'],
            'dizel' => $entry['dizel'],
            'lpg' => ($cityId !== null && array_key_exists($cityId, $lpgByCityId)) ? $lpgByCityId[$cityId] : null,
        ];
    }

    return $rows;
}

function fetchSunpetFuelRows(?string $wanted): array
{
    $html = httpRequest('https://www.sunpettr.com.tr/yakit-fiyatlari', [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: tr-TR,tr;q=0.9,en-US;q=0.8,en;q=0.7',
        'Referer: https://www.sunpettr.com.tr/',
    ]);
    if ($html === '') {
        return [];
    }

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);
    $rows = [];
    foreach ($xpath->query('//tr') as $tr) {
        $cells = [];
        foreach ($xpath->query('./td', $tr) as $cell) {
            $cells[] = cleanText($cell->textContent);
        }
        if (count($cells) < 4 || stripos($cells[1], 'KDV') === false) {
            continue;
        }

        $key = normalizeKey($cells[0]);
        if ($key === '' || !provinceMatches($key, $wanted)) {
            continue;
        }

        $rows[$key] = [
            'provinceCode' => null,
            'benzin' => parsePrice($cells[2]),
            'dizel' => parsePrice($cells[3]),
        ];
    }

    return $rows;
}

function fetchShell(?string $wanted): array
{
    $data = getJson('https://pompafiyat.turkiyeshell.com/api/Public/prices', [
        'Accept: application/json',
        'Accept-Language: tr-TR,tr;q=0.9,en-US;q=0.8,en;q=0.7',
        'Origin: https://pompafiyat.turkiyeshell.com',
        'Referer: https://pompafiyat.turkiyeshell.com/prices',
    ]);

    if (!isset($data['groups']) || !is_array($data['groups'])) {
        return [];
    }

    $productCodes = resolveShellProductCodes($data['products'] ?? []);
    $rows = [];

    foreach ($data['groups'] as $group) {
        if (!is_array($group)) {
            continue;
        }

        $key = normalizeKey((string)($group['cityName'] ?? ''));
        if ($key === '') {
            continue;
        }

        if ($wanted !== null) {
            if (strpos($wanted, 'ISTANBUL') === 0 && $key === 'ISTANBUL') {
                // Keep ISTANBUL so shellForKey() can serve both Istanbul regions.
            } elseif (!provinceMatches($key, $wanted)) {
                continue;
            }
        }

        $counties = is_array($group['counties'] ?? null) ? $group['counties'] : [];
        $rows[$key] = summarizeShellCounties($counties, $productCodes);
    }

    return $rows;
}

function resolveShellProductCodes(array $products): array
{
    $codes = [
        'benzin' => '37',
        'dizel' => '34',
        'lpg' => '5',
    ];

    foreach ($products as $product) {
        if (!is_array($product)) {
            continue;
        }

        $code = trim((string)($product['fepProductCode'] ?? ''));
        $name = strtoupper((string)($product['fepProductName'] ?? ''));
        $gen = strtoupper((string)($product['genProductName'] ?? ''));
        if ($code === '') {
            continue;
        }

        if (strpos($name, 'KURSUZ') !== false || strpos($gen, 'V-POWER') === 0 && strpos($gen, 'DIESEL') === false) {
            $codes['benzin'] = $code;
        } elseif (strpos($name, 'DIESEL') !== false || strpos($gen, 'DIESEL') !== false) {
            $codes['dizel'] = $code;
        } elseif ($name === 'LPG' || $gen === 'LPG') {
            $codes['lpg'] = $code;
        }
    }

    return $codes;
}

function summarizeShellCounties(array $counties, array $productCodes): array
{
    $ordered = [];
    $others = [];

    foreach ($counties as $county) {
        if (!is_array($county)) {
            continue;
        }
        $countyName = strtoupper(trim((string)($county['countyName'] ?? '')));
        if ($countyName === 'MERKEZ') {
            $ordered[] = $county;
        } else {
            $others[] = $county;
        }
    }

    $ordered = array_merge($ordered, $others);
    $summary = emptyStation();

    foreach ($ordered as $county) {
        $rawPrices = is_array($county['prices'] ?? null) ? $county['prices'] : [];
        $prices = [];
        foreach ($rawPrices as $code => $value) {
            $prices[trim((string)$code)] = $value;
        }

        if ($summary['benzin'] === null) {
            $summary['benzin'] = toFloat($prices[$productCodes['benzin']] ?? null);
        }
        if ($summary['dizel'] === null) {
            $summary['dizel'] = toFloat($prices[$productCodes['dizel']] ?? null);
        }
        if ($summary['lpg'] === null) {
            $summary['lpg'] = toFloat($prices[$productCodes['lpg']] ?? null);
        }

        if ($summary['benzin'] !== null && $summary['dizel'] !== null && $summary['lpg'] !== null) {
            break;
        }
    }

    return $summary;
}

function shellForKey(array $shell, string $key): array
{
    if (isset($shell[$key])) {
        return $shell[$key];
    }

    if (strpos($key, 'ISTANBUL') !== false && isset($shell['ISTANBUL'])) {
        return $shell['ISTANBUL'];
    }

    return emptyStation();
}

function provinceMatches(string $key, ?string $wanted): bool
{
    if ($wanted === null) {
        return true;
    }

    if ($key === $wanted) {
        return true;
    }

    if ($wanted === 'ISTANBUL' && strpos($key, 'ISTANBUL') === 0) {
        return true;
    }

    return false;
}

function getAygazContext(): array
{
    $context = [
        'sessionToken' => '',
        'deviceToken' => '303e0a2b-103a-46a1-b4b8-87886533b02e',
        'validityDate' => null,
        'cityMap' => [],
    ];

    $html = httpRequest('https://www.aygaz.com.tr/fiyatlar/otogaz/ankara', [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: tr-TR,tr;q=0.9,en-US;q=0.8,en;q=0.7',
    ]);

    if ($html !== '' && preg_match('/<script id="__NEXT_DATA__" type="application\/json">(.*?)<\/script>/s', $html, $match)) {
        $nextData = json_decode($match[1], true);
        if (is_array($nextData)) {
            $props = $nextData['props'] ?? [];
            $pageProps = $props['pageProps'] ?? [];
            $initialState = $props['initialState'] ?? [];

            if (is_string($initialState['sessionToken'] ?? null) && $initialState['sessionToken'] !== '') {
                $context['sessionToken'] = $initialState['sessionToken'];
            }
            if (is_string($initialState['deviceToken'] ?? null) && $initialState['deviceToken'] !== '') {
                $context['deviceToken'] = $initialState['deviceToken'];
            }
            if (is_string($pageProps['expiryDates'][0]['value'] ?? null) && $pageProps['expiryDates'][0]['value'] !== '') {
                $context['validityDate'] = $pageProps['expiryDates'][0]['value'];
            }
            foreach (($pageProps['cities'] ?? []) as $city) {
                $label = normalizeKey((string)($city['label'] ?? ''));
                $value = (string)($city['value'] ?? '');
                if ($label !== '' && $value !== '') {
                    $context['cityMap'][$label] = $value;
                }
            }
        }
    }

    if ($context['sessionToken'] === '') {
        $context['sessionToken'] = getAygazSessionToken();
    }

    if ($context['validityDate'] === null && $context['sessionToken'] !== '') {
        $expiry = aygazProxyRequest('69', $context['sessionToken'], $context['deviceToken']);
        $validityDate = $expiry['Data'][0]['ExpiryDate'] ?? null;
        if (is_string($validityDate) && $validityDate !== '') {
            $context['validityDate'] = $validityDate;
        }
    }

    return $context;
}

function getAygazSessionToken(): string
{
    $json = getJson('https://www.aygaz.com.tr/api/session-token', [
        'Accept: application/json',
        'Origin: https://www.aygaz.com.tr',
        'Referer: https://www.aygaz.com.tr/fiyatlar/otogaz/ankara',
    ]);

    $token = $json['Data']['SessionToken'] ?? null;
    if (!is_string($token) || $token === '') {
        return '';
    }

    return $token;
}

function aygazProxyHeaders(string $callType, string $token, string $deviceToken, ?array $params = null): array
{
    $headers = [
        'Accept: application/json',
        'Origin: https://www.aygaz.com.tr',
        'Referer: https://www.aygaz.com.tr/fiyatlar/otogaz/ankara',
        'X-CALL-TYPE: ' . $callType,
        'X-SessionToken: ' . $token,
        'X-DEVICE-TOKEN: ' . $deviceToken,
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
    ];

    if ($params !== null) {
        $headers[] = 'X-PARAMS: ' . base64_encode((string)json_encode($params, JSON_UNESCAPED_SLASHES));
    }

    return $headers;
}

function aygazProxyRequest(string $callType, string $token, string $deviceToken, ?array $params = null): array
{
    $url = 'https://www.aygaz.com.tr/api/proxy?type=' . rawurlencode(base64_encode($callType));
    $headers = aygazProxyHeaders($callType, $token, $deviceToken, $params);
    return getJson($url, $headers);
}

function getAygazLpgPrices(array $context, array $cityIds): array
{
    $token = (string)($context['sessionToken'] ?? '');
    $deviceToken = (string)($context['deviceToken'] ?? '303e0a2b-103a-46a1-b4b8-87886533b02e');
    $validityDate = $context['validityDate'] ?? null;

    if ($token === '' || !is_string($validityDate) || $validityDate === '' || !$cityIds) {
        return [];
    }

    $results = [];
    $url = 'https://www.aygaz.com.tr/api/proxy?type=' . rawurlencode(base64_encode('67'));

    foreach (array_chunk($cityIds, 6) as $chunk) {
        $mh = curl_multi_init();
        $handles = [];

        foreach ($chunk as $cityId) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => aygazProxyHeaders('67', $token, $deviceToken, [
                    'cityId' => (string)$cityId,
                    'validityDate' => $validityDate,
                ]),
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[(string)$cityId] = $ch;
        }

        do {
            $status = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $status === CURLM_OK);

        $needsRetry = [];
        foreach ($handles as $cityId => $ch) {
            $httpCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $body = curl_multi_getcontent($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            $json = ($body !== false && $httpCode < 400) ? json_decode((string)$body, true) : null;
            if (is_array($json) && ($json['Status'] ?? null) === 428) {
                $needsRetry[] = $cityId;
                continue;
            }
            $price = is_array($json) ? toFloat($json['Data']['Price'] ?? null) : null;
            if ($price === null) {
                $needsRetry[] = $cityId;
            } else {
                $results[$cityId] = $price;
            }
        }

        curl_multi_close($mh);

        if ($needsRetry) {
            $refreshed = getAygazSessionToken();
            if ($refreshed !== '') {
                $token = $refreshed;
            }
            foreach ($needsRetry as $cityId) {
                $json = aygazProxyRequest('67', $token, $deviceToken, [
                    'cityId' => (string)$cityId,
                    'validityDate' => $validityDate,
                ]);
                $results[$cityId] = toFloat($json['Data']['Price'] ?? null);
            }
        }
    }

    return $results;
}

function getJson(string $url, array $headers, ?string $postBody = null): array
{
    $body = httpRequest($url, $headers, $postBody);
    $json = json_decode($body, true);
    if (is_string($json)) {
        $json = json_decode($json, true);
    }

    return is_array($json) ? $json : [];
}

function httpRequest(string $url, array $headers = [], ?string $postBody = null): string
{
    $headers[] = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => $headers,
    ]);

    if ($postBody !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postBody);
    }

    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return ($body !== false && $status < 400) ? (string)$body : '';
}

function aygazCityIdForKey(string $key, $provinceCode, array $cityMap): ?string
{
    if ($key === 'ISTANBUL AVRUPA') {
        return '341';
    }
    if ($key === 'ISTANBUL ANADOLU') {
        return '34';
    }
    if (isset($cityMap[$key]) && $cityMap[$key] !== '') {
        return $cityMap[$key];
    }
    if (is_numeric($provinceCode)) {
        return (string)((int)$provinceCode);
    }

    $codes = shellProvinceCodes();
    if (isset($codes[$key])) {
        return (string)((int)$codes[$key]);
    }

    return null;
}

function parsePrice($value): ?float
{
    if ($value === null) {
        return null;
    }

    $value = cleanText((string)$value);
    if ($value === '' || $value === '-') {
        return null;
    }

    $value = preg_replace('/[^0-9.,]/', '', $value) ?? $value;
    if ($value === '') {
        return null;
    }

    if (strpos($value, ',') !== false) {
        $value = str_replace('.', '', $value);
        $value = str_replace(',', '.', $value);
    }

    return is_numeric($value) ? (float)$value : null;
}

function toFloat($value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }

    return is_numeric($value) ? (float)$value : parsePrice((string)$value);
}

function cleanText(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    return trim($text);
}

function normalizeKey(string $value): string
{
    $value = cleanText($value);
    $value = str_replace(['-', '/', '(', ')'], ' ', $value);
    $value = function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
    $value = strtr($value, [
        'Ç' => 'C', 'Ğ' => 'G', 'İ' => 'I', 'I' => 'I', 'Ö' => 'O', 'Ş' => 'S', 'Ü' => 'U', 'Â' => 'A',
        'ç' => 'C', 'ğ' => 'G', 'ı' => 'I', 'i' => 'I', 'ö' => 'O', 'ş' => 'S', 'ü' => 'U', 'â' => 'A',
        'AGRI' => 'AGRI', 'K MARAS' => 'KAHRAMANMARAS', 'K.MARAS' => 'KAHRAMANMARAS',
    ]);
    $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);

    if ($value === 'AFYON') {
        return 'AFYONKARAHISAR';
    }

    if ($value === 'K MARAS' || $value === 'K.MARAS') {
        return 'KAHRAMANMARAS';
    }

    if ($value === 'ISTANBUL') {
        return 'ISTANBUL';
    }

    return $value;
}

function displayProvince(string $key): string
{
    return slugProvince($key);
}

function slugProvince(string $key): string
{
    return strtolower(str_replace(' ', '-', normalizeKey($key)));
}

function emptyStation(): array
{
    return [
        'benzin' => null,
        'dizel' => null,
        'lpg' => null,
    ];
}

function showUsage(): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'message' => 'Kullanim: yakit.php?all=1, yakit.php?il=ANKARA, CLI: php yakit.php --all veya php yakit.php ANKARA',
        'examples' => [
            'yakit.php?all=1',
            'yakit.php?il=ankara',
            'yakit.php?il=istanbul',
            'yakit.php?il=istanbul-anadolu',
            'yakit.php?il=istanbul-avrupa',
            'php yakit.php --all',
        ],
        'cities' => array_merge(array_keys(shellProvinceCodes()), [
            'ISTANBUL ANADOLU',
            'ISTANBUL AVRUPA',
        ]),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function shellProvinceCodes(): array
{
    return [
        'ADANA' => '001', 'ADIYAMAN' => '002', 'AFYONKARAHISAR' => '003', 'AGRI' => '004',
        'AKSARAY' => '068', 'AMASYA' => '005', 'ANKARA' => '006', 'ANTALYA' => '007',
        'ARDAHAN' => '075', 'ARTVIN' => '008', 'AYDIN' => '009', 'BALIKESIR' => '010',
        'BARTIN' => '074', 'BATMAN' => '072', 'BAYBURT' => '069', 'BILECIK' => '011',
        'BINGOL' => '012', 'BITLIS' => '013', 'BOLU' => '014', 'BURDUR' => '015',
        'BURSA' => '016', 'CANAKKALE' => '017', 'CANKIRI' => '018', 'CORUM' => '019',
        'DENIZLI' => '020', 'DIYARBAKIR' => '021', 'DUZCE' => '081', 'EDIRNE' => '022',
        'ELAZIG' => '023', 'ERZINCAN' => '024', 'ERZURUM' => '025', 'ESKISEHIR' => '026',
        'GAZIANTEP' => '027', 'GIRESUN' => '028', 'GUMUSHANE' => '029', 'HAKKARI' => '030',
        'HATAY' => '031', 'IGDIR' => '076', 'ISPARTA' => '032', 'ISTANBUL' => '034',
        'IZMIR' => '035', 'KAHRAMANMARAS' => '046', 'KARABUK' => '078', 'KARAMAN' => '070',
        'KARS' => '036', 'KASTAMONU' => '037', 'KAYSERI' => '038', 'KILIS' => '079',
        'KIRIKKALE' => '071', 'KIRKLARELI' => '039', 'KIRSEHIR' => '040', 'KOCAELI' => '041',
        'KONYA' => '042', 'KUTAHYA' => '043', 'MALATYA' => '044', 'MANISA' => '045',
        'MARDIN' => '047', 'MERSIN' => '033', 'MUGLA' => '048', 'MUS' => '049',
        'NEVSEHIR' => '050', 'NIGDE' => '051', 'ORDU' => '052', 'OSMANIYE' => '080',
        'RIZE' => '053', 'SAKARYA' => '054', 'SAMSUN' => '055', 'SANLIURFA' => '063',
        'SIIRT' => '056', 'SINOP' => '057', 'SIRNAK' => '073', 'SIVAS' => '058',
        'TEKIRDAG' => '059', 'TOKAT' => '060', 'TRABZON' => '061', 'TUNCELI' => '062',
        'USAK' => '064', 'VAN' => '065', 'YALOVA' => '077', 'YOZGAT' => '066',
        'ZONGULDAK' => '067',
    ];
}
