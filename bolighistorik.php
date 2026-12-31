<?php
/**
 * bolighistorik.php – adresseautocomplete og ejendomsdata via Bifrost
 * + BBR, salgshistorik og vurderinger via Boliga.
 *
 * Indhold:
 *   ?action=page              -> HTML-siden (default)
 *   ?action=autocomplete&q=.. -> adresseforslag fra Bifrost
 *   ?action=units&refKind=..&refId=.. -> adresser på et husnummer
 *   ?action=history&adresse=..&refKind=..&refId=.. -> ejendomsdata og historik
 *
 * Opsætning: læg filen på din hjemmeside og sæt miljøvariablen BIFROST_API_KEY
 * eller opret boligvurdering-config.php ved siden af scriptet. Se example-filen.
 * Kræver PHP 7.4+ med cURL og mbstring (cURL kan erstattes af allow_url_fopen=1).
 */

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');

// ------------------------- KONFIGURATION -------------------------
const BIFROST_BASE = 'https://bifrost.dataforsyningen.dk';
const BOLIGA_BASE  = 'https://api.boliga.dk/api/v2';
const CACHE_TTL    = 3600;
const UA           = 'Boligvurdering/2.0';
// -----------------------------------------------------------------

$action = $_GET['action'] ?? 'page';

try {
    if ($action === 'autocomplete') {
        handleAutocomplete();
    } elseif ($action === 'units') {
        handleUnits();
    } elseif ($action === 'history') {
        handleHistory();
    } else {
        renderPage();
    }
} catch (Throwable $e) {
    $status = $e->getCode();
    http_response_code($status >= 400 && $status <= 599 ? $status : 500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}

/* ============================ HANDLERS ============================ */

function handleAutocomplete(): void
{
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) {
        respondJson([]);
        return;
    }
    if (mb_strlen($q) > 512) {
        throw new RuntimeException('Søgningen må højst være 512 tegn.', 400);
    }

    $result = bifrostRequest('/resolve', ['input' => $q, 'limit' => 8], 300);
    if (!empty($result['error'])) {
        throw new RuntimeException('Bifrost: ' . $result['error'], 502);
    }

    respondJson(normalizeMatches(is_array($result['matches'] ?? null) ? $result['matches'] : []));
}

function handleUnits(): void
{
    $ref = refFromQuery(true);
    $result = bifrostRequest('/project', [
        'input'  => ['kind' => $ref['kind'], 'id' => $ref['id']],
        'target' => 'unit',
        'limit'  => 500,
    ], CACHE_TTL);
    if (!empty($result['error'])) {
        throw new RuntimeException('Bifrost: ' . $result['error'], 502);
    }

    respondJson(normalizeMatches(is_array($result['matches'] ?? null) ? $result['matches'] : []));
}

function handleHistory(): void
{
    $vejnavn = trim((string)($_GET['vejnavn'] ?? ''));
    $husnr   = trim((string)($_GET['husnr'] ?? ''));
    $postnr  = preg_replace('/\D/', '', (string)($_GET['postnr'] ?? ''));
    $etage   = trim((string)($_GET['etage'] ?? ''));
    $doer    = trim((string)($_GET['doer'] ?? ''));
    $adresse = trim((string)($_GET['adresse'] ?? ''));

    if ($vejnavn === '' || $husnr === '' || strlen($postnr) !== 4) {
        throw new RuntimeException('Ugyldige adresseparametre (kræver vejnavn, husnr og postnr).', 400);
    }
    if (mb_strlen($vejnavn) > 128 || mb_strlen($husnr) > 32 || mb_strlen($etage) > 32 || mb_strlen($doer) > 32) {
        throw new RuntimeException('En eller flere adresseparametre er for lange.', 400);
    }
    if ($adresse === '') {
        $adresse = trim($vejnavn . ' ' . $husnr . ', ' . $postnr);
    }
    if (mb_strlen($adresse) > 512) {
        throw new RuntimeException('Adressen må højst være 512 tegn.', 400);
    }

    $expectedStreet = trim($vejnavn . ' ' . $husnr);
    if ($etage !== '') {
        $expectedStreet .= ' ' . $etage;
    }
    if ($doer !== '') {
        $expectedStreet .= ' ' . $doer;
    }

    $warnings = [];
    $properties = [];
    $ref = refFromQuery(false);
    if ($ref !== null) {
        try {
            $propertyResult = bifrostRequest('/project', [
                'input'  => ['kind' => $ref['kind'], 'id' => $ref['id']],
                'target' => 'ejendom',
                'limit'  => 20,
            ], CACHE_TTL);
            if (!empty($propertyResult['error'])) {
                throw new RuntimeException($propertyResult['error'], 502);
            }
            $properties = normalizeProperties(is_array($propertyResult['matches'] ?? null) ? $propertyResult['matches'] : []);
        } catch (Throwable $e) {
            $warnings[] = 'Officielle ejendomsdata kunne ikke hentes: ' . $e->getMessage();
        }
    }

    $boliga = null;
    $ouId = null;
    try {
        $suggestionUrl = BOLIGA_BASE . '/location/suggestions?' . http_build_query([
            'q'            => $adresse,
            'areaLimit'    => 0,
            'addressLimit' => 10,
        ]);
        $suggestions = httpGetJson($suggestionUrl, 'boliga_suggest_' . hash('sha256', $suggestionUrl), CACHE_TTL);
        $matches = boligaAddressMatches($suggestions, $expectedStreet, $postnr);
        $matchesById = [];
        foreach ($matches as $match) {
            $id = (int)($match['ouId'] ?? 0);
            if ($id > 0) {
                $matchesById[$id] = $match;
            }
        }

        if (count($matchesById) === 1) {
            $match = reset($matchesById);
            $ouId = (int)$match['ouId'];
            $boliga = httpGetJson(BOLIGA_BASE . '/oneurl/' . $ouId, 'boliga_oneurl_' . $ouId, CACHE_TTL);
        } elseif (count($matchesById) > 1) {
            $warnings[] = 'Boliga fandt flere enheder på adressen. Vælg en adresse med etage og dør for at se BBR- og salgsdata.';
        } else {
            $warnings[] = 'Ingen entydig Boliga-adresse blev fundet; BBR-, salgs- og vurderingsdata er derfor ikke vist.';
        }
    } catch (Throwable $e) {
        $warnings[] = 'Boliga-data kunne ikke hentes: ' . $e->getMessage();
    }

    $bbr = is_array($boliga['bbr'] ?? null) ? $boliga['bbr'] : [];
    $sold = is_array($boliga['sold'] ?? null) ? $boliga['sold'] : [];
    $building = nestedArray($bbr['buildingInfo'] ?? []);
    $unit = nestedArray($bbr['unitInfo'] ?? []);
    $primaryProperty = $properties[0] ?? [];
    $parcels = $primaryProperty['matrikler'] ?? [];

    $salesRaw = selectSalesHistory($sold, $bbr);
    $valuationsRaw = is_array($bbr['evaluationInfos'] ?? null) ? $bbr['evaluationInfos'] : [];

    respondJson([
        'found'     => $properties !== [] || $boliga !== null,
        'ouId'      => $ouId,
        'info'      => [
            'adresse'      => $adresse,
            'ejendomstype' => $primaryProperty['type'] ?? null,
            'bfe'          => $primaryProperty['bfe'] ?? null,
            'matrikel'     => $parcels !== [] ? implode(', ', $parcels) : null,
            'kommune'      => $primaryProperty['kommune'] ?? null,
            'boligtype'    => $bbr['propertyTypeName'] ?? (isset($sold['propertyType']) ? propertyTypeName($sold['propertyType']) : null),
            'areal'        => $unit['areaLiving'] ?? $unit['areaUnit'] ?? $building['livingArea'] ?? null,
            'byggeaar'     => $building['constructionYear'] ?? null,
            'rum'          => $unit['roomsQuantity'] ?? null,
        ],
        'properties' => $properties,
        'sales'      => normalizeSales($salesRaw),
        'valuations' => normalizeValuations($valuationsRaw),
        'warnings'  => $warnings,
    ]);
}

function refFromQuery(bool $required): ?array
{
    $kind = trim((string)($_GET['refKind'] ?? ''));
    $id = trim((string)($_GET['refId'] ?? ''));
    if ($kind === '' && $id === '') {
        if ($required) {
            throw new RuntimeException('refKind og refId er påkrævet.', 400);
        }
        return null;
    }
    if (!in_array($kind, ['entrance', 'unit'], true) || !preg_match('/^[a-z0-9-]{1,128}$/i', $id)) {
        throw new RuntimeException('Ugyldig Bifrost-reference.', 400);
    }
    return ['kind' => $kind, 'id' => $id];
}

function normalizeMatches(array $matches): array
{
    $items = [];
    foreach ($matches as $match) {
        if (!is_array($match)) {
            continue;
        }
        $components = is_array($match['components'] ?? null) ? $match['components'] : [];
        $kind = (string)($match['ref']['kind'] ?? '');
        $postcode = is_array($components['postcodes'][0] ?? null) ? $components['postcodes'][0] : [];
        $ref = is_array($match['ref'] ?? null) ? $match['ref'] : [
            'kind' => $kind,
            'id'   => $match['refs'][$kind] ?? '',
        ];
        $items[] = [
            'tekst'      => (string)($match['result'] ?? ''),
            'type'       => featureTypeName($kind),
            'kind'       => $kind,
            'ref'        => $ref,
            'confidence' => $match['meta']['confidence'] ?? null,
            'vejnavn'    => $components['street'] ?? '',
            'husnr'      => trim((string)($components['house_number'] ?? '') . (string)($components['house_letter'] ?? '')),
            'postnr'     => $postcode['postcode'] ?? '',
            'by'         => $postcode['city'] ?? '',
            'etage'      => $components['floor'] ?? '',
            'doer'       => $components['door'] ?? '',
            'darId'      => $match['meta']['upstream'][$kind]['id'] ?? null,
        ];
    }
    return $items;
}

function normalizeProperties(array $matches): array
{
    $properties = [];
    foreach ($matches as $match) {
        if (!is_array($match)) {
            continue;
        }
        $components = is_array($match['components'] ?? null) ? $match['components'] : [];
        $ejendom = is_array($match['ejendom'] ?? null) ? $match['ejendom'] : [];
        $parcelRows = is_array($ejendom['parcels']['items'] ?? null) ? $ejendom['parcels']['items'] : [];
        $parcels = [];
        foreach ($parcelRows as $parcel) {
            if (!is_array($parcel)) {
                continue;
            }
            $label = trim((string)($parcel['matrikelnummer'] ?? '') . ' ' . (string)($parcel['ejerlav'] ?? ''));
            if ($label !== '') {
                $parcels[] = $label;
            }
        }
        $kommune = is_array($components['kommuner'][0] ?? null) ? $components['kommuner'][0] : [];
        $properties[] = [
            'bfe'             => $components['bfenummer'] ?? $match['meta']['upstream']['ejendom']['id'] ?? null,
            'type'            => legalPropertyTypeName($ejendom['type'] ?? null),
            'ejerlejlighed'   => $ejendom['ejerlejlighedsnummer'] ?? null,
            'matrikler'       => $parcels,
            'kommune'         => $kommune['kommune'] ?? null,
            'kommuneKode'     => $kommune['kommunekode'] ?? null,
            'adresse'         => $match['result'] ?? null,
        ];
    }
    return $properties;
}

function boligaAddressMatches(array $response, string $expectedStreet, string $postnr): array
{
    $rows = [];
    foreach (['boligSuggestions', 'boligNFSSuggestions'] as $key) {
        if (is_array($response[$key] ?? null)) {
            $rows = array_merge($rows, $response[$key]);
        }
    }

    $expected = normalizeAddress($expectedStreet);
    $matches = [];
    foreach ($rows as $row) {
        if (!is_array($row) || (string)($row['zipCode'] ?? '') !== $postnr) {
            continue;
        }
        $candidate = normalizeAddress((string)($row['street'] ?? $row['address'] ?? ''));
        if ($candidate === $expected) {
            $matches[] = $row;
        }
    }
    return $matches;
}

function normalizeAddress(string $value): string
{
    $value = mb_strtolower(trim($value));
    $value = preg_replace('/[\s,;.]+/u', ' ', $value) ?? $value;
    return trim($value);
}

function selectSalesHistory(array $sold, array $bbr): array
{
    $soldSales = is_array($sold['sales'] ?? null) ? $sold['sales'] : [];
    $bbrSales = is_array($bbr['salesInfos'] ?? null) ? $bbr['salesInfos'] : [];

    if ($soldSales !== [] && count($soldSales) >= count($bbrSales)) {
        return $soldSales;
    }
    return $bbrSales;
}

function normalizeSales(array $sales): array
{
    $normalized = [];
    foreach ($sales as $sale) {
        if (!is_array($sale)) {
            continue;
        }
        $normalized[] = [
            'dato'     => substr((string)($sale['date'] ?? $sale['deedIssueDate'] ?? $sale['soldDate'] ?? $sale['sold_date'] ?? ''), 0, 10),
            'pris'     => $sale['price'] ?? $sale['pris'] ?? null,
            'krM2'     => $sale['sqmPrice'] ?? $sale['price_per_sqm'] ?? $sale['krM2'] ?? null,
            'type'     => $sale['saleType'] ?? $sale['handoverName'] ?? $sale['sale_type'] ?? $sale['type'] ?? null,
            'aendring' => $sale['change'] ?? $sale['change_percent'] ?? $sale['aendring'] ?? null,
        ];
    }
    usort($normalized, static fn($a, $b) => strcmp((string)$b['dato'], (string)$a['dato']));
    return $normalized;
}

function normalizeValuations(array $valuations): array
{
    $normalized = [];
    foreach ($valuations as $valuation) {
        if (!is_array($valuation)) {
            continue;
        }
        $normalized[] = [
            'aar'            => $valuation['evaluationYear'] ?? $valuation['valuationYear'] ?? $valuation['year'] ?? $valuation['aar'] ?? null,
            'ejendomsvaerdi' => $valuation['propertyValue'] ?? $valuation['value'] ?? $valuation['ejendomsvaerdi'] ?? null,
            'grundvaerdi'    => $valuation['landValue'] ?? $valuation['grundvaerdi'] ?? null,
        ];
    }
    usort($normalized, static fn($a, $b) => ($b['aar'] ?? 0) <=> ($a['aar'] ?? 0));
    return $normalized;
}

function nestedArray($value): array
{
    if (!is_array($value)) {
        return [];
    }
    return isset($value[0]) && is_array($value[0]) ? $value[0] : $value;
}

function featureTypeName(string $kind): string
{
    $map = [
        'unit' => 'Adresse', 'entrance' => 'Husnummer', 'street' => 'Vej',
        'postcode' => 'Postnummer', 'city' => 'By', 'kommune' => 'Kommune',
        'sogn' => 'Sogn', 'region' => 'Region', 'ejendom' => 'Ejendom',
        'jordstykke' => 'Jordstykke', 'ejerlav' => 'Ejerlav', 'stednavn' => 'Stednavn',
    ];
    return $map[$kind] ?? $kind;
}

function legalPropertyTypeName($type): ?string
{
    if ($type === null) {
        return null;
    }
    $map = [
        'samlet_fast_ejendom' => 'Samlet fast ejendom',
        'ejerlejlighed' => 'Ejerlejlighed',
        'bygning_paa_fremmed_grund' => 'Bygning på fremmed grund',
    ];
    return $map[(string)$type] ?? (string)$type;
}

function propertyTypeName($type): ?string
{
    if ($type === null) {
        return null;
    }
    $map = [1 => 'Villa', 2 => 'Rækkehus', 3 => 'Ejerlejlighed', 4 => 'Fritidshus', 5 => 'Andelsbolig', 6 => 'Landejendom'];
    return $map[(int)$type] ?? ('Type ' . $type);
}

function bifrostToken(): string
{
    $token = getenv('BIFROST_API_KEY');
    if ($token !== false && trim($token) !== '') {
        return trim($token);
    }

    $configPath = __DIR__ . '/boligvurdering-config.php';
    if (is_file($configPath)) {
        $config = include $configPath;
        if (is_array($config) && isset($config['bifrost_api_key'])) {
            return trim((string)$config['bifrost_api_key']);
        }
    }
    return '';
}

function bifrostRequest(string $path, array $payload, int $ttl): array
{
    $token = bifrostToken();
    if ($token === '') {
        throw new RuntimeException('Bifrost-nøglen er ikke konfigureret. Sæt BIFROST_API_KEY eller opret boligvurdering-config.php.', 500);
    }
    $url = BIFROST_BASE . $path;
    $cacheKey = 'bifrost_' . hash('sha256', $path . "\n" . json_encode($payload));
    return httpJson('POST', $url, $payload, [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
    ], $cacheKey, $ttl);
}

/* ======================= HTTP + CACHE ======================= */

function httpGetJson(string $url, string $cacheKey, int $ttl = CACHE_TTL): array
{
    return httpJson('GET', $url, null, [], $cacheKey, $ttl);
}

function httpJson(string $method, string $url, ?array $payload, array $headers, string $cacheKey, int $ttl): array
{
    $cachePath = sys_get_temp_dir() . '/bolighist_' . $cacheKey . '.json';
    if ($ttl > 0 && is_file($cachePath) && (time() - filemtime($cachePath)) < $ttl) {
        $cached = file_get_contents($cachePath);
        $decoded = $cached === false ? null : json_decode($cached, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    $body = curlFetch($url, $method, $payload, $headers);
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Upstream returnerede ugyldig JSON for ' . parse_url($url, PHP_URL_PATH), 502);
    }
    if ($ttl > 0) {
        @file_put_contents($cachePath, $body, LOCK_EX);
    }
    return $decoded;
}

function curlFetch(string $url, string $method = 'GET', ?array $payload = null, array $headers = []): string
{
    $headers = array_merge(['Accept: application/json'], $headers);
    $content = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_USERAGENT      => UA,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        if ($content !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $content);
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if ($body === false) {
            throw new RuntimeException('Netværksfejl: ' . $err, 502);
        }
        if ($code >= 300) {
            throw new RuntimeException(upstreamError($code, (string)$body, $url), 502);
        }
        return (string)$body;
    }

    $context = stream_context_create(['http' => [
        'method'          => $method,
        'timeout'         => 30,
        'ignore_content'  => true,
        'follow_location' => 0,
        'header'          => implode("\r\n", array_merge([('User-Agent: ' . UA)], $headers)),
        'content'         => $content ?? '',
    ]]);
    $body = @file_get_contents($url, false, $context);
    $code = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches)) {
            $code = (int)$matches[1];
        }
    }
    if ($body === false) {
        throw new RuntimeException('Kunne ikke hente ' . parse_url($url, PHP_URL_PATH) . ' (tjek cURL/allow_url_fopen)', 502);
    }
    if ($code >= 300) {
        throw new RuntimeException(upstreamError($code, $body, $url), 502);
    }
    return $body;
}

function upstreamError(int $code, string $body, string $url): string
{
    $decoded = json_decode($body, true);
    $detail = is_array($decoded) ? ($decoded['detail'] ?? $decoded['error'] ?? null) : null;
    $suffix = is_string($detail) && $detail !== '' ? ': ' . $detail : '';
    return 'Upstream returnerede HTTP ' . $code . ' for ' . parse_url($url, PHP_URL_PATH) . $suffix;
}

function respondJson($data): void
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/* ============================ FRONTEND ============================ */

function renderPage(): void
{
    header('Content-Type: text/html; charset=utf-8');
    $self = $_SERVER['PHP_SELF'] ?? '';
    ?><!doctype html>
<html lang="da">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Boligvurdering</title>
<style>
  :root { font-family: Inter, system-ui, sans-serif; color:#111827; background:#f1f5f9; }
  * { box-sizing:border-box; } body { margin:0; }
  main { max-width:760px; margin:0 auto; padding:32px 20px 80px; }
  h1 { font-size:26px; margin:0 0 4px; }
  .sub { color:#64748b; margin:0 0 24px; font-size:14px; }
  .search { position:relative; }
  input { width:100%; padding:14px 16px; font-size:16px; border:2px solid #cbd5e1; border-radius:10px; background:#fff; }
  input:focus { outline:none; border-color:#2563eb; }
  ul.suggestions { position:absolute; z-index:10; top:calc(100% + 4px); left:0; right:0; margin:0; padding:0; list-style:none;
                   background:#fff; border:1px solid #cbd5e1; border-radius:10px; max-height:300px; overflow:auto; box-shadow:0 8px 24px rgba(0,0,0,.12); }
  ul.suggestions li { padding:10px 14px; cursor:pointer; font-size:14px; display:flex; justify-content:space-between; gap:12px; }
  ul.suggestions li:hover, ul.suggestions li.active { background:#eff6ff; }
  .suggestion-type { color:#64748b; font-size:11px; white-space:nowrap; }
  .notice { padding:12px 14px; border-radius:10px; font-size:13px; margin-bottom:20px; line-height:1.5; background:#dbeafe; color:#1e3a8a; }
  .notice.error { background:#fee2e2; color:#7f1d1d; }
  .notice.warning { background:#fef3c7; color:#78350f; }
  .card { background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:20px; margin-bottom:16px; }
  .card h2 { font-size:17px; margin:0 0 12px; }
  table { width:100%; border-collapse:collapse; font-size:14px; }
  th { text-align:left; color:#64748b; font-weight:600; padding:8px; border-bottom:2px solid #e2e8f0; white-space:nowrap; }
  td { padding:8px; border-bottom:1px solid #f1f5f9; }
  .num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
  .loading { color:#64748b; font-size:14px; padding:12px 0; }
  .kv { display:grid; grid-template-columns:max-content 1fr; gap:4px 16px; font-size:14px; }
  .kv dt { color:#64748b; } .kv dd { margin:0; font-weight:600; }
  footer { color:#64748b; font-size:12px; margin-top:24px; line-height:1.6; }
</style>
</head>
<body>
<main>
  <h1>Boligvurdering</h1>
  <p class="sub">Indtast en adresse og se officielle ejendomsdata samt BBR-, salgs- og vurderingshistorik.</p>

  <?php if (bifrostToken() === ''): ?>
    <div class="notice error">Bifrost-nøglen er ikke konfigureret. Sæt BIFROST_API_KEY eller opret boligvurdering-config.php ved siden af scriptet.</div>
  <?php endif; ?>

  <div class="search">
    <input id="q" type="text" placeholder="Begynd at skrive en adresse, fx &quot;Kaj Munks Vej 18, 8600&quot;" autocomplete="off" autofocus>
    <ul class="suggestions" id="sug" hidden></ul>
  </div>

  <div id="notice"></div>
  <div id="result"></div>
  <footer>Adressedata og ejendomskoblinger: Klimadatastyrelsen via Bifrost, CC BY 4.0.<br>BBR-, salgs- og vurderingsdata: Boliga. Boligas API er uofficielt og kan ændre sig.</footer>
</main>
<script>
"use strict";
const SELF = <?= json_encode($self, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const sug = document.getElementById("sug"), q = document.getElementById("q"),
      resultEl = document.getElementById("result"), noticeEl = document.getElementById("notice");
let items = [], active = -1, timer = null, searchVersion = 0;

const esc = value => String(value ?? "").replace(/[&<>"']/g, ch => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#039;"}[ch]));
const fmt = n => n == null || n === "" ? "-" : new Intl.NumberFormat("da-DK").format(n);
const fmtKr = n => n == null || n === "" ? "-" : new Intl.NumberFormat("da-DK").format(n) + " kr.";

async function fetchJson(url) {
  const response = await fetch(url);
  const data = await response.json();
  if (!response.ok || (data && data.error)) throw new Error((data && data.error) || `HTTP ${response.status}`);
  return data;
}

q.addEventListener("input", () => {
  clearTimeout(timer);
  const version = ++searchVersion;
  const text = q.value.trim();
  if (text.length < 2) { sug.hidden = true; return; }
  timer = setTimeout(async () => {
    try {
      const data = await fetchJson(SELF + "?action=autocomplete&q=" + encodeURIComponent(text));
      if (version !== searchVersion) return;
      items = data; active = -1;
      showSuggestions();
    } catch (e) {
      if (version !== searchVersion) return;
      sug.hidden = true;
      notice("Adresseopslag fejlede: " + e.message, "error");
    }
  }, 250);
});

q.addEventListener("keydown", e => {
  if (sug.hidden) return;
  const lis = [...sug.querySelectorAll("li")];
  if (e.key === "ArrowDown") { e.preventDefault(); move(1, lis); }
  else if (e.key === "ArrowUp") { e.preventDefault(); move(-1, lis); }
  else if (e.key === "Enter" && active >= 0) { e.preventDefault(); pick(items[active]); }
  else if (e.key === "Escape") sug.hidden = true;
});
function move(d, lis) {
  if (!lis.length) return;
  active = (active + d + lis.length) % lis.length;
  lis.forEach((li,i) => li.classList.toggle("active", i === active));
}
sug.addEventListener("click", e => {
  const li = e.target.closest("li");
  if (li) pick(items[Number(li.dataset.i)]);
});

function showSuggestions() {
  if (!Array.isArray(items) || !items.length) { sug.hidden = true; return; }
  sug.innerHTML = items.map((s,i) => `<li data-i="${i}"><span>${esc(s.tekst)}</span><span class="suggestion-type">${esc(s.type)}</span></li>`).join("");
  sug.hidden = false;
}

function pick(s) {
  if (!s) return;
  searchVersion++;
  sug.hidden = true;
  q.value = s.tekst;
  if (!s.husnr) {
    notice("Tilføj et husnummer, og vælg derefter den fulde adresse.", "warning");
    q.focus();
    return;
  }
  if (s.kind === "entrance") {
    loadUnits(s);
    return;
  }
  if (s.kind !== "unit") {
    notice("Vælg en fuld adresse med husnummer.", "warning");
    return;
  }
  loadHistory(s);
}

async function loadUnits(s) {
  clearNotice();
  try {
    const url = `${SELF}?action=units&refKind=${encodeURIComponent(s.ref.kind)}&refId=${encodeURIComponent(s.ref.id)}`;
    items = await fetchJson(url);
    active = -1;
    showSuggestions();
    notice("Vælg en enhed med etage og dør.", "warning");
  } catch (e) {
    notice("Kunne ikke hente enheder: " + e.message, "error");
  }
}

async function loadHistory(s) {
  clearNotice();
  resultEl.innerHTML = `<div class="loading">Henter data for ${esc(s.tekst)} …</div>`;
  try {
    const params = new URLSearchParams({
      action: "history", adresse: s.tekst, vejnavn: s.vejnavn || "", husnr: s.husnr || "",
      postnr: s.postnr || "", etage: s.etage || "", doer: s.doer || "",
      refKind: s.ref.kind, refId: s.ref.id
    });
    const data = await fetchJson(SELF + "?" + params.toString());
    render(s.tekst, data);
  } catch (e) {
    resultEl.innerHTML = "";
    notice("Kunne ikke hente ejendomsdata: " + e.message, "error");
  }
}

function notice(text, cls) {
  noticeEl.innerHTML = `<div class="notice ${cls || ""}">${esc(text)}</div>`;
}
function clearNotice() { noticeEl.innerHTML = ""; }

function render(title, data) {
  noticeEl.innerHTML = (Array.isArray(data.warnings) ? data.warnings : []).map(w => `<div class="notice warning">${esc(w)}</div>`).join("");
  if (!data.found) {
    resultEl.innerHTML = `<div class="card"><h2>${esc(title)}</h2><p>Ingen ejendoms- eller salgsdata blev fundet for adressen.</p></div>`;
    return;
  }
  const i = data.info || {};
  const sales = Array.isArray(data.sales) ? data.sales : [];
  const valuations = Array.isArray(data.valuations) ? data.valuations : [];
  resultEl.innerHTML = `
    <div class="card">
      <h2>${esc(i.adresse || title)}</h2>
      <dl class="kv">
        <dt>Juridisk ejendomstype</dt><dd>${esc(i.ejendomstype || "-")}</dd>
        <dt>Boligtype</dt><dd>${esc(i.boligtype || "-")}</dd>
        <dt>BFE-nummer</dt><dd>${esc(i.bfe || "-")}</dd>
        <dt>Matrikel</dt><dd>${esc(i.matrikel || "-")}</dd>
        <dt>Kommune</dt><dd>${esc(i.kommune || "-")}</dd>
        <dt>Boligareal</dt><dd>${i.areal != null ? esc(fmt(i.areal)) + " m²" : "-"}</dd>
        <dt>Byggeår</dt><dd>${esc(i.byggeaar || "-")}</dd>
        <dt>Rum</dt><dd>${esc(i.rum ?? "-")}</dd>
        ${data.ouId ? `<dt>Boliga addressId</dt><dd>${esc(data.ouId)}</dd>` : ""}
      </dl>
    </div>
    <div class="card">
      <h2>Salgshistorik</h2>
      ${sales.length ? `<table>
        <thead><tr><th>Dato</th><th class="num">Pris</th><th class="num">kr./m²</th><th>Type</th><th class="num">Forskel vs. bud</th></tr></thead>
        <tbody>${sales.map(s => `<tr>
          <td>${esc(s.dato || "-")}</td>
          <td class="num">${esc(fmtKr(s.pris))}</td>
          <td class="num">${s.krM2 != null ? esc(fmt(Math.round(s.krM2))) : "-"}</td>
          <td>${esc(s.type || "-")}</td>
          <td class="num">${s.aendring != null ? esc(String(s.aendring).replace(".", ",") + " %") : "-"}</td>
        </tr>`).join("")}</tbody>
      </table>` : `<p>Ingen registrerede salg.</p>`}
    </div>
    ${valuations.length ? `<div class="card">
      <h2>Offentlige vurderinger</h2>
      <table>
        <thead><tr><th>År</th><th class="num">Ejendomsværdi</th><th class="num">Grundværdi</th></tr></thead>
        <tbody>${valuations.map(v => `<tr>
          <td>${esc(v.aar || "-")}</td>
          <td class="num">${esc(fmtKr(v.ejendomsvaerdi))}</td>
          <td class="num">${esc(fmtKr(v.grundvaerdi))}</td>
        </tr>`).join("")}</tbody>
      </table>
    </div>` : ""}
  `;
}
</script>
</body>
</html>
<?php
}
