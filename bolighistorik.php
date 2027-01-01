<?php
/**
 * bolighistorik.php – adresseautocomplete og ejendomsdata via Bifrost
 * + BBR og salgshistorik via Boliga.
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
const STATBANK_BASE = 'https://api.statbank.dk/v1/s20';
const BOND_YIELD_URL = 'https://fred.stlouisfed.org/graph/fredgraph.csv?id=IRLTLT01DKM156N';
const BOND_YIELD_SOURCE = 'OECD via FRED, IRLTLT01DKM156N (10-årig dansk statsobligationsrente)';
const BOND_YIELD_FALLBACK_URL = 'https://finansdanmark.dk/tal-og-data/boligstatistik/obligationsrenter/';
const BOND_YIELD_FALLBACK_RATE = 2.92;
const BOND_YIELD_FALLBACK_SOURCE = 'Illustrativ reserve: Finance Denmark kort DKK-realkreditrente, uge 51 2026 (2,92% p.a.)';
const CACHE_TTL    = 3600;
const STATBANK_CACHE_TTL = 21600;
const BOND_YIELD_CACHE_TTL = 86400;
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
            $warnings[] = 'Ingen entydig Boliga-adresse blev fundet; BBR- og salgsdata er derfor ikke vist.';
        }
    } catch (Throwable $e) {
        $warnings[] = 'Boliga-data kunne ikke hentes: ' . $e->getMessage();
    }

    $bbr = is_array($boliga['bbr'] ?? null) ? $boliga['bbr'] : [];
    $sold = is_array($boliga['sold'] ?? null) ? $boliga['sold'] : [];
    $forSalePrice = activeListingPrice(is_array($boliga) ? $boliga : []);
    $building = nestedArray($bbr['buildingInfo'] ?? []);
    $unit = nestedArray($bbr['unitInfo'] ?? []);
    $primaryProperty = $properties[0] ?? [];
    $parcels = $primaryProperty['matrikler'] ?? [];

    $salesRaw = selectSalesHistory($sold, $bbr);
    $sales = normalizeSales($salesRaw);
    $valuationsRaw = is_array($bbr['evaluationInfos'] ?? null) ? $bbr['evaluationInfos'] : [];
    $priceEstimate = null;
    $today = new DateTimeImmutable('today');
    $estimateSelection = selectEstimateSales($sold, $bbr, $salesRaw, $sales, $today);
    if ($estimateSelection['fallback']) {
        $warnings[] = 'Prisestimatet bruger den alternative salgshistorik, fordi den valgte historik ikke har gyldige salgsdata.';
    }

    if ($estimateSelection['sales'] !== []) {
        try {
            $estimateResult = buildPriceEstimate(
                $estimateSelection['sales'],
                $postnr,
                $primaryProperty['kommuneKode'] ?? $bbr['municipalityCode'] ?? null,
                $primaryProperty['kommune'] ?? null,
                $bbr['propertyType'] ?? $sold['propertyType'] ?? null,
                $bbr['propertyTypeName'] ?? null,
                $today
            );
            $priceEstimate = $estimateResult['estimate'];
            $warnings = array_merge($warnings, $estimateResult['warnings']);
        } catch (Throwable $e) {
            $warnings[] = 'Prisestimatet kunne ikke beregnes: ' . $e->getMessage();
        }
    }

    if ($priceEstimate !== null) {
        try {
            $bondResult = addBondYieldsToEstimate($priceEstimate, bondYieldSeries());
            $priceEstimate = $bondResult['estimate'];
            $warnings = array_merge($warnings, $bondResult['warnings']);
        } catch (Throwable $e) {
            $priceEstimate['bondYieldSource'] = BOND_YIELD_SOURCE;
            $priceEstimate['bondYieldUnavailable'] = true;
            $warnings[] = 'Renten på danske statsobligationer kunne ikke hentes; rentekolonnerne vises uden beregning: ' . $e->getMessage();
        }
    }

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
        'sales'      => $sales,
        'priceEstimate' => $priceEstimate,
        'forSalePrice' => $forSalePrice,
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

function arrayPath(array $data, array $path)
{
    $value = $data;
    foreach ($path as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return null;
        }
        $value = $value[$key];
    }
    return $value;
}

function listingIsActive(array $listing): bool
{
    foreach (['isActive', 'active', 'isForSale', 'forSale', 'isOnMarket', 'onMarket'] as $key) {
        if (!array_key_exists($key, $listing)) {
            continue;
        }
        $value = $listing[$key];
        if ($value === true || $value === 1 || $value === '1') {
            return true;
        }
        if (is_string($value) && in_array(mb_strtolower(trim($value)), ['true', 'active', 'for sale', 'til salg', 'yes'], true)) {
            return true;
        }
    }
    return false;
}

function listingHasActiveFlag(array $listing): bool
{
    foreach (['isActive', 'active', 'isForSale', 'forSale', 'isOnMarket', 'onMarket'] as $key) {
        if (array_key_exists($key, $listing)) {
            return true;
        }
    }
    return false;
}

function findListingPrice($value, int $depth = 0): ?float
{
    if ($depth > 6 || !is_array($value)) {
        return null;
    }
    foreach (['listPrice', 'listingPrice', 'askingPrice', 'currentPrice', 'priceDKK', 'priceAmount', 'price', 'pris'] as $key) {
        if (isset($value[$key]) && is_numeric($value[$key]) && (float)$value[$key] > 0) {
            return (float)$value[$key];
        }
    }
    foreach ($value as $key => $child) {
        if (!is_array($child) || in_array((string)$key, ['sales', 'salesInfos', 'previousListings', 'evaluationInfos', 'valuations', 'sold', 'history', 'priceHistory', 'bbr'], true)) {
            continue;
        }
        $price = findListingPrice($child, $depth + 1);
        if ($price !== null) {
            return $price;
        }
    }
    return null;
}

function activeListingPrice(array $boliga): ?float
{
    $paths = [
        ['currentEstate'], ['currentListing'], ['activeListing'], ['activeEstate'],
        ['sold', 'currentEstate'], ['sold', 'currentListing'], ['sold', 'activeListing'],
        ['bbr', 'currentEstate'], ['estate'], ['listing'],
    ];
    $sold = isset($boliga['sold']) && is_array($boliga['sold']) ? $boliga['sold'] : [];
    $soldActive = listingIsActive($sold);
    $parentActive = listingIsActive($boliga);
    $lastListingPrice = isset($boliga['lastListingPrice']) && is_numeric($boliga['lastListingPrice']) && (float)$boliga['lastListingPrice'] > 0 ? (float)$boliga['lastListingPrice'] : null;
    foreach ($paths as $path) {
        $candidate = arrayPath($boliga, $path);
        if (!is_array($candidate)) {
            continue;
        }
        $rows = isset($candidate[0]) && is_array($candidate[0]) ? $candidate : [$candidate];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $candidateActive = listingIsActive($row);
            if (listingHasActiveFlag($row) && !$candidateActive) {
                continue;
            }
            $leaf = $path[count($path) - 1];
            $implicitActive = in_array($leaf, ['currentListing', 'activeListing', 'activeEstate'], true);
            $currentEstate = $leaf === 'currentEstate' && ($candidateActive || $soldActive || $parentActive);
            if (!$implicitActive && !$currentEstate && !$candidateActive) {
                continue;
            }
            $price = findListingPrice($row);
            if ($price === null) {
                $price = $lastListingPrice;
            }
            if ($price !== null) {
                return $price;
            }
        }
    }
    if ($soldActive) {
        $price = findListingPrice($sold);
        return $price ?? $lastListingPrice;
    }
    return null;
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

function statbankCategory($propertyType, ?string $propertyTypeName): ?array
{
    $categories = [
        1 => ['code' => '1', 'label' => 'Enfamiliehus/rækkehus'],
        2 => ['code' => '2', 'label' => 'Ejerlejlighed'],
        3 => ['code' => '3', 'label' => 'Fritidshus'],
    ];
    $typeMap = [1 => 1, 2 => 1, 3 => 2, 4 => 3];
    if (is_numeric($propertyType) && isset($typeMap[(int)$propertyType])) {
        return $categories[$typeMap[(int)$propertyType]];
    }

    $nameMap = [
        'villa' => 1,
        'rækkehus' => 1,
        'ejerlejlighed' => 2,
        'fritidshus' => 3,
    ];
    $name = mb_strtolower(trim((string)$propertyTypeName));
    return isset($nameMap[$name]) ? $categories[$nameMap[$name]] : null;
}

function latestValidSale(array $sales, DateTimeImmutable $today): ?array
{
    $latest = null;
    $latestDate = null;
    foreach ($sales as $sale) {
        if (!is_array($sale)) {
            continue;
        }
        $date = (string)($sale['dato'] ?? '');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $parsed->format('Y-m-d') !== $date) {
            continue;
        }
        if ($parsed > $today || (int)$parsed->format('Y') < 1992) {
            continue;
        }
        $price = $sale['pris'] ?? null;
        if (!is_numeric($price) || (float)$price <= 0) {
            continue;
        }
        if ($latestDate === null || $parsed > $latestDate) {
            $latestDate = $parsed;
            $latest = [
                'date' => $date,
                'price' => (float)$price,
                'year' => (int)$parsed->format('Y'),
                'quarter' => (int)ceil((int)$parsed->format('n') / 3),
            ];
        }
    }
    return $latest;
}

function selectEstimateSales(array $sold, array $bbr, array $selectedRaw, array $selectedSales, DateTimeImmutable $today): array
{
    if (latestValidSale($selectedSales, $today) !== null) {
        return ['sales' => $selectedSales, 'fallback' => false];
    }

    $soldRaw = is_array($sold['sales'] ?? null) ? $sold['sales'] : [];
    $bbrRaw = is_array($bbr['salesInfos'] ?? null) ? $bbr['salesInfos'] : [];
    $alternateRaw = $selectedRaw === $soldRaw ? $bbrRaw : $soldRaw;
    $alternateSales = normalizeSales($alternateRaw);
    if (latestValidSale($alternateSales, $today) !== null) {
        return ['sales' => $alternateSales, 'fallback' => true];
    }

    return ['sales' => $selectedSales, 'fallback' => false];
}

function normalizeMunicipalityCode($code): ?string
{
    $digits = preg_replace('/\D/', '', (string)$code);
    if ($digits === '') {
        return null;
    }
    $normalized = ltrim($digits, '0');
    return $normalized === '' ? null : $normalized;
}

function statbankAreaSeries(string $table, string $areaVariable, string $areaCode, string $categoryCode): array
{
    $payload = [
        'table' => $table,
        'format' => 'JSONSTAT',
        'lang' => 'da',
        'valuePresentation' => 'Code',
        'variables' => [
            ['code' => $areaVariable, 'values' => [$areaCode]],
            ['code' => 'EJKAT20', 'values' => [$categoryCode]],
            ['code' => 'PRIS20', 'values' => ['REAL']],
            ['code' => 'Tid', 'values' => ['*']],
        ],
    ];
    $cacheKey = 'statbank_' . hash('sha256', json_encode($payload));
    $response = httpJson('POST', STATBANK_BASE . '/data', $payload, [
        'Content-Type: application/json',
    ], $cacheKey, STATBANK_CACHE_TTL);
    return parseStatbankSeries($response, $areaVariable, $areaCode, $categoryCode);
}

function bondYieldSeries(): array
{
    try {
        $series = parseBondYieldCsv(httpText(BOND_YIELD_URL, 'bond_yield_' . hash('sha256', BOND_YIELD_URL), BOND_YIELD_CACHE_TTL));
        $series['source'] = BOND_YIELD_SOURCE;
        $series['fallback'] = false;
        $series['warnings'] = [];
        return $series;
    } catch (Throwable $primaryError) {
        $warnings = ['Det historiske renteopslag fejlede; der bruges en flad illustrativ dansk realkreditrente i stedet: ' . $primaryError->getMessage()];
        try {
            $html = httpText(BOND_YIELD_FALLBACK_URL, 'bond_yield_fallback_' . hash('sha256', BOND_YIELD_FALLBACK_URL), BOND_YIELD_CACHE_TTL, 'html');
            $series = parseFinanceDenmarkFallback($html);
            $series['warnings'] = $warnings;
            return $series;
        } catch (Throwable $fallbackError) {
            $warnings[] = 'Finance Denmark-fallback kunne heller ikke hentes; der bruges den faste illustrative reservesats på 2,92% p.a.: ' . $fallbackError->getMessage();
            return [
                'rates' => [],
                'latestDate' => '2026-W51',
                'latestRate' => BOND_YIELD_FALLBACK_RATE,
                'flatRate' => BOND_YIELD_FALLBACK_RATE,
                'source' => BOND_YIELD_FALLBACK_SOURCE,
                'fallback' => true,
                'warnings' => $warnings,
            ];
        }
    }
}

function parseFinanceDenmarkFallback(string $html): array
{
    $text = preg_replace('/<[^>]*>/', ' ', $html) ?? $html;
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
    $pattern = '/Seneste opgørelse af obligationsrenten.*?Kort obligationsrente\s*\(DKK\).*?Uge\s+(\d{1,2})\s+(\d+(?:[,.]\d+)?)\s+(\d+(?:[,.]\d+)?)\s+(\d+(?:[,.]\d+)?).*?Senest opdateret\s+uge\s+(\d{1,2})\s+(\d{4})/is';
    if (!preg_match($pattern, $text, $matches)) {
        throw new RuntimeException('Finance Denmark-svaret indeholder ikke den kort DKK-rente.', 502);
    }
    $rate = (float)str_replace(',', '.', $matches[2]);
    $week = (int)$matches[5];
    $year = (int)$matches[6];
    if ($rate <= 0 || $week < 1 || $week > 53 || $year < 1997) {
        throw new RuntimeException('Finance Denmark returnerede en ugyldig fallback-rente.', 502);
    }
    return [
        'rates' => [],
        'latestDate' => sprintf('%04d-W%02d', $year, $week),
        'latestRate' => $rate,
        'flatRate' => $rate,
        'source' => 'Finance Denmark, kort realkreditobligationsrente (DKK), uge ' . $week . ' ' . $year . ' (flad illustrativ fallback)',
        'fallback' => true,
        'warnings' => [],
    ];
}

function parseBondYieldCsv(string $csv): array
{
    $rates = [];
    $latestDate = null;
    $latestRate = null;
    $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
    foreach (preg_split('/\r\n|\r|\n/', trim($csv)) ?: [] as $line) {
        $columns = str_getcsv($line, ',', '"', '\\');
        if (count($columns) < 2) {
            continue;
        }
        $date = trim($columns[0]);
        $value = trim($columns[1]);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !is_numeric($value)) {
            continue;
        }
        $month = substr($date, 0, 7);
        $rate = (float)$value;
        $rates[$month] = $rate;
        if ($latestDate === null || $month > $latestDate) {
            $latestDate = $month;
            $latestRate = $rate;
        }
    }
    if ($rates === [] || $latestDate === null || $latestRate === null) {
        throw new RuntimeException('Rentefeedet indeholder ingen brugbare observationer.', 502);
    }
    return ['rates' => $rates, 'latestDate' => $latestDate, 'latestRate' => $latestRate];
}

function bondYieldForPeriod(array $series, int $year, int $quarter): ?array
{
    $values = [];
    $carried = false;
    $missing = false;
    $latestDate = (string)($series['latestDate'] ?? '');
    $latestRate = $series['latestRate'] ?? null;
    $rates = isset($series['rates']) && is_array($series['rates']) ? $series['rates'] : [];
    $firstMonth = ($quarter - 1) * 3 + 1;
    for ($month = $firstMonth; $month < $firstMonth + 3; $month++) {
        $key = sprintf('%04d-%02d', $year, $month);
        if (array_key_exists($key, $rates) && is_numeric($rates[$key])) {
            $values[] = (float)$rates[$key];
        } elseif ($latestDate !== '' && $key > $latestDate && is_numeric($latestRate)) {
            $values[] = (float)$latestRate;
            $carried = true;
        } else {
            $missing = true;
        }
    }
    if ($values === []) {
        return null;
    }
    return [
        'rate' => round(array_sum($values) / count($values), 3),
        'carried' => $carried,
        'partial' => $carried || $missing,
    ];
}

function addBondYieldsToEstimate(array $estimate, array $series): array
{
    $partial = false;
    $fallback = (bool)($series['fallback'] ?? false);
    $flatRate = isset($series['flatRate']) && is_numeric($series['flatRate']) ? (float)$series['flatRate'] : null;
    foreach ($estimate['points'] as &$point) {
        if (!isset($point['year'], $point['quarter'])) {
            continue;
        }
        if ($flatRate !== null) {
            $point['bondYield'] = $flatRate;
            $point['bondYieldCarried'] = false;
            $point['bondYieldPartial'] = true;
            $point['bondYieldFallback'] = true;
            continue;
        }
        $yield = bondYieldForPeriod($series, (int)$point['year'], (int)$point['quarter']);
        $point['bondYield'] = $yield['rate'] ?? null;
        $point['bondYieldCarried'] = $yield['carried'] ?? false;
        $point['bondYieldPartial'] = $yield['partial'] ?? false;
        $point['bondYieldFallback'] = false;
        $partial = $partial || (bool)($yield['partial'] ?? false);
    }
    unset($point);
    $estimate['bondYieldSource'] = $series['source'] ?? BOND_YIELD_SOURCE;
    $estimate['bondYieldLatestDate'] = $series['latestDate'] ?? null;
    $estimate['bondYieldLatestRate'] = $series['latestRate'] ?? null;
    $estimate['bondYieldFallback'] = $fallback;
    $warnings = isset($series['warnings']) && is_array($series['warnings']) ? $series['warnings'] : [];
    if ($partial && !$fallback) {
        $warnings[] = 'Nogle rentekvartaler har manglende eller ikke publicerede måneder. Seneste tilgængelige rente er fremført for nye perioder og markeret med *; manglende historiske måneder indgår ikke i gennemsnittet.';
    }
    if ($fallback && $warnings === []) {
        $warnings[] = 'Renten vises som en flad illustrativ sats for alle perioder, ikke som historiske observationer.';
    }
    return ['estimate' => $estimate, 'warnings' => $warnings];
}

function statbankCategoryPositions($index, $labels = []): array
{
    $positions = [];
    if (is_array($index) && $index !== []) {
        $keys = array_keys($index);
        $isList = $keys === range(0, count($index) - 1);
        $stringValues = true;
        foreach ($index as $value) {
            if (!is_string($value)) {
                $stringValues = false;
                break;
            }
        }
        if ($isList && $stringValues) {
            foreach ($index as $position => $code) {
                $positions[(string)$code] = $position;
            }
            return $positions;
        }
        foreach ($index as $code => $position) {
            if (is_numeric($position)) {
                $positions[(string)$code] = (int)$position;
            }
        }
    }
    if ($positions === [] && is_array($labels)) {
        $position = 0;
        foreach ($labels as $code => $label) {
            if (is_string($label) || is_numeric($label)) {
                $positions[(string)$code] = $position++;
            }
        }
    }
    return $positions;
}

function statbankDataset(array $response): array
{
    $dataset = $response;
    for ($depth = 0; $depth < 4; $depth++) {
        if (isset($dataset['dimension']) && is_array($dataset['dimension'])) {
            return $dataset;
        }
        if (isset($dataset['dataset']) && is_array($dataset['dataset'])) {
            $dataset = $dataset['dataset'];
            continue;
        }
        foreach ($dataset as $value) {
            if (is_array($value) && isset($value['dimension']) && is_array($value['dimension'])) {
                return $value;
            }
        }
        break;
    }
    throw new RuntimeException('StatBank returnerede et uventet JSON-stat-format.', 502);
}

function statbankPositionForCode(array $positions, string $code): ?int
{
    foreach ($positions as $category => $position) {
        if ((string)$category === $code) {
            return (int)$position;
        }
    }
    return null;
}

function parseStatbankSeries(array $response, string $areaVariable, string $areaCode, string $categoryCode): array
{
    $dataset = statbankDataset($response);
    $dimensions = $dataset['dimension'];
    $ids = isset($dataset['id']) && is_array($dataset['id']) ? array_values($dataset['id']) : (isset($dimensions['id']) && is_array($dimensions['id']) ? array_values($dimensions['id']) : []);
    $sizes = isset($dataset['size']) && is_array($dataset['size']) ? array_values($dataset['size']) : (isset($dimensions['size']) && is_array($dimensions['size']) ? array_values($dimensions['size']) : []);
    $values = isset($dataset['value']) && is_array($dataset['value']) ? $dataset['value'] : [];
    if ($ids === [] || count($ids) !== count($sizes)) {
        throw new RuntimeException('StatBank returnerede ufuldstændige dimensionsdata.', 502);
    }
    foreach ([$areaVariable, 'EJKAT20', 'PRIS20', 'Tid'] as $requiredDimension) {
        if (!in_array($requiredDimension, $ids, true)) {
            throw new RuntimeException('StatBank-svaret mangler dimensionen ' . $requiredDimension . '.', 502);
        }
    }

    $timeIndex = array_search('Tid', $ids, true);
    $selectedPositions = [];
    $dimensionPositions = [];
    $selection = [$areaVariable => $areaCode, 'EJKAT20' => $categoryCode, 'PRIS20' => 'REAL'];
    foreach ($ids as $index => $id) {
        $category = isset($dimensions[$id]['category']) && is_array($dimensions[$id]['category']) ? $dimensions[$id]['category'] : [];
        $positions = statbankCategoryPositions($category['index'] ?? [], $category['label'] ?? []);
        $dimensionPositions[$index] = $positions;
        if ($index === $timeIndex) {
            continue;
        }
        if (isset($selection[$id])) {
            $position = statbankPositionForCode($positions, (string)$selection[$id]);
            if ($position === null) {
                throw new RuntimeException('StatBank-svaret indeholder ikke den ønskede værdi for ' . $id . '.', 502);
            }
            $selectedPositions[$index] = $position;
        } elseif ((int)$sizes[$index] === 1) {
            $selectedPositions[$index] = $positions === [] ? 0 : (int)reset($positions);
        } else {
            throw new RuntimeException('StatBank-svaret har en uventet flerdimensional værdi for ' . $id . '.', 502);
        }
    }

    $timePositions = $dimensionPositions[$timeIndex];
    if ($timePositions === []) {
        throw new RuntimeException('StatBank-svaret indeholder ingen tidsperioder.', 502);
    }
    $rows = [];
    foreach ($timePositions as $code => $timePosition) {
        if (!preg_match('/^(\d{4})[KQ]([1-4])$/i', (string)$code, $matches)) {
            continue;
        }
        $offset = 0;
        $stride = 1;
        for ($index = count($ids) - 1; $index >= 0; $index--) {
            $position = $index === $timeIndex ? $timePosition : ($selectedPositions[$index] ?? 0);
            $offset += $position * $stride;
            $stride *= max(1, (int)$sizes[$index]);
        }
        if (!array_key_exists($offset, $values) || !is_numeric($values[$offset]) || (float)$values[$offset] <= 0) {
            continue;
        }
        $period = sprintf('%04dK%d', (int)$matches[1], (int)$matches[2]);
        $rows[$period] = [
            'period' => $period,
            'year' => (int)$matches[1],
            'quarter' => (int)$matches[2],
            'value' => (float)$values[$offset],
        ];
    }

    $rows = array_values($rows);
    usort($rows, static function (array $a, array $b): int {
        return ($a['year'] * 10 + $a['quarter']) <=> ($b['year'] * 10 + $b['quarter']);
    });

    $areaLabel = '';
    $labels = $dimensions[$areaVariable]['category']['label'] ?? [];
    if (is_array($labels)) {
        foreach ($labels as $code => $label) {
            if ((string)$code === $areaCode && is_string($label)) {
                $areaLabel = $label;
                break;
            }
        }
        if ($areaLabel === '' && count($labels) === 1 && is_string(reset($labels))) {
            $areaLabel = reset($labels);
        }
    }

    return [
        'rows' => $rows,
        'updated' => $dataset['updated'] ?? $response['updated'] ?? null,
        'areaLabel' => $areaLabel,
    ];
}

function calculatePriceEstimate(array $sale, array $series, DateTimeImmutable $today): array
{
    $values = [];
    $currentPeriod = (int)$today->format('Y') * 10 + (int)ceil((int)$today->format('n') / 3);
    $latest = null;
    foreach ($series as $row) {
        if (!is_array($row) || !isset($row['year'], $row['quarter'], $row['value']) || !is_numeric($row['value']) || (float)$row['value'] <= 0) {
            continue;
        }
        $year = (int)$row['year'];
        $quarter = (int)$row['quarter'];
        if ($quarter < 1 || $quarter > 4 || $year * 10 + $quarter > $currentPeriod) {
            continue;
        }
        $period = sprintf('%04dK%d', $year, $quarter);
        $values[$period] = (float)$row['value'];
        if ($latest === null || $year * 10 + $quarter > $latest['year'] * 10 + $latest['quarter']) {
            $latest = ['year' => $year, 'quarter' => $quarter, 'period' => $period];
        }
    }

    $baselinePeriod = sprintf('%04dK%d', $sale['year'], $sale['quarter']);
    if (!isset($values[$baselinePeriod])) {
        throw new RuntimeException('der mangler en offentliggjort områdeværdi for salgskvartalet ' . $baselinePeriod, 502);
    }
    if ($latest === null || $latest['year'] * 10 + $latest['quarter'] <= $sale['year'] * 10 + $sale['quarter']) {
        throw new RuntimeException('der er ingen nyere statistikperioder end salget', 502);
    }

    $baselineValue = $values[$baselinePeriod];
    $points = [[
        'period' => $baselinePeriod,
        'year' => $sale['year'],
        'quarter' => $sale['quarter'],
        'price' => (int)round($sale['price']),
        'changePercent' => null,
        'areaSqmPrice' => $baselineValue,
        'kind' => 'sale',
    ]];
    $warnings = [];
    $missing = [];
    $estimateCount = 0;

    for ($year = $sale['year']; $year <= $latest['year']; $year++) {
        $quarter = $year === $latest['year'] ? $latest['quarter'] : 4;
        if ($year * 10 + $quarter <= $sale['year'] * 10 + $sale['quarter']) {
            continue;
        }
        $period = sprintf('%04dK%d', $year, $quarter);
        if (!isset($values[$period])) {
            $missing[] = $period;
            continue;
        }
        $ratio = $values[$period] / $baselineValue;
        $points[] = [
            'period' => $period,
            'year' => $year,
            'quarter' => $quarter,
            'price' => (int)round($sale['price'] * $ratio),
            'changePercent' => round(($ratio - 1) * 100, 1),
            'areaSqmPrice' => $values[$period],
            'kind' => 'estimate',
        ];
        $estimateCount++;
    }

    if ($estimateCount === 0) {
        throw new RuntimeException('der er ingen brugbare nyere statistikperioder', 502);
    }
    if ($missing !== []) {
        $warnings[] = 'Nogle år kunne ikke beregnes, fordi den pågældende kvartalsværdi er undertrykt eller mangler: ' . implode(', ', $missing) . '.';
    }
    $latestNumber = $latest['year'] * 10 + $latest['quarter'];
    if ($latestNumber < $currentPeriod) {
        $warnings[] = 'Seneste publicerede statistikperiode er ' . $latest['period'] . '; nyere perioder er endnu ikke tilgængelige.';
    }

    return [
        'latestPeriod' => $latest['period'],
        'points' => $points,
        'warnings' => $warnings,
    ];
}

function buildPriceEstimate(array $sales, string $postnr, $municipalityCode, ?string $municipalityName, $propertyType, ?string $propertyTypeName, ?DateTimeImmutable $today = null, ?callable $seriesFetcher = null): array
{
    $today = $today ?? new DateTimeImmutable('today');
    $category = statbankCategory($propertyType, $propertyTypeName);
    if ($category === null) {
        return [
            'estimate' => null,
            'warnings' => ['Prisestimatet kan ikke beregnes, fordi boligtypen ikke kunne matches til en kategori i Finance Denmarks statistik. Andelsboliger og visse andre boligtyper er ikke dækket.'],
        ];
    }

    $sale = latestValidSale($sales, $today);
    if ($sale === null) {
        return [
            'estimate' => null,
            'warnings' => ['Prisestimatet kan ikke beregnes, fordi der ikke findes et gyldigt seneste salg med dato og pris inden for statistikkens periode.'],
        ];
    }

    $attempts = [];
    if (preg_match('/^\d{4}$/', $postnr)) {
        $attempts[] = [
            'type' => 'postnr',
            'table' => 'BM011',
            'variable' => 'PNR20',
            'code' => $postnr,
            'label' => 'Postnummer ' . $postnr,
        ];
    }
    $normalizedMunicipality = normalizeMunicipalityCode($municipalityCode);
    if ($normalizedMunicipality !== null) {
        $attempts[] = [
            'type' => 'kommune',
            'table' => 'BM010',
            'variable' => 'OMR20',
            'code' => $normalizedMunicipality,
            'label' => ($municipalityName ? $municipalityName . ' ' : '') . '(kommune ' . $normalizedMunicipality . ')',
        ];
    }

    $errors = [];
    foreach ($attempts as $attempt) {
        try {
            $series = $seriesFetcher !== null
                ? $seriesFetcher($attempt, $category['code'])
                : statbankAreaSeries($attempt['table'], $attempt['variable'], $attempt['code'], $category['code']);
            $calculation = calculatePriceEstimate($sale, $series['rows'] ?? [], $today);
            $warnings = $calculation['warnings'];
            if ($errors !== []) {
                $warnings[] = 'Postnummerdata kunne ikke bruges; estimatet bruger kommunedata i stedet.';
            }
            return [
                'estimate' => [
                    'saleDate' => $sale['date'],
                    'salePrice' => (int)round($sale['price']),
                    'areaType' => $attempt['type'],
                    'areaCode' => $attempt['code'],
                    'areaName' => ($series['areaLabel'] ?? '') ?: $attempt['label'],
                    'category' => $category['label'],
                    'table' => $attempt['table'],
                    'updated' => $series['updated'] ?? null,
                    'latestPeriod' => $calculation['latestPeriod'],
                    'points' => $calculation['points'],
                ],
                'warnings' => $warnings,
            ];
        } catch (Throwable $e) {
            $errors[] = $attempt['label'] . ': ' . $e->getMessage();
        }
    }

    return [
        'estimate' => null,
        'warnings' => ['Prisestimatet kunne ikke beregnes. ' . ($errors !== [] ? implode('; ', $errors) . '.' : 'Der blev ikke fundet et brugbart statistikområde.')],
    ];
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

function httpText(string $url, string $cacheKey, int $ttl, string $extension = 'csv'): string
{
    $cachePath = sys_get_temp_dir() . '/bolighist_' . $cacheKey . '.' . $extension;
    if ($ttl > 0 && is_file($cachePath) && (time() - filemtime($cachePath)) < $ttl) {
        $cached = file_get_contents($cachePath);
        if ($cached !== false && $cached !== '') {
            return $cached;
        }
    }
    $body = curlFetch($url);
    if ($ttl > 0) {
        @file_put_contents($cachePath, $body, LOCK_EX);
    }
    return $body;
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
  main { max-width:1400px; margin:0 auto; padding:32px 20px 80px; }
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
  .estimate-intro { color:#64748b; font-size:13px; line-height:1.5; margin:0 0 14px; }
  .estimate-disclaimer { background:#fff7ed; color:#9a3412; border-radius:8px; padding:10px 12px; font-size:12px; line-height:1.5; margin:14px 0 0; }
  .sale-baseline { background:#f8fafc; font-weight:600; }
  .estimate-note { color:#64748b; font-size:12px; line-height:1.5; margin:12px 0 0; }
  .table-scroll { overflow-x:auto; }
  .estimate-table { min-width:1600px; }
  .sale-calculator { margin-top:18px; padding-top:16px; border-top:1px solid #e2e8f0; }
  .sale-calculator label { display:block; font-size:14px; font-weight:600; margin-bottom:8px; }
  .sale-calculator-row { display:flex; gap:8px; align-items:stretch; max-width:560px; }
  .sale-calculator-row input { flex:1; min-width:0; padding:10px 12px; font-size:16px; }
  .sale-calculator-row button { flex:0 0 auto; border:0; border-radius:10px; padding:10px 18px; background:#2563eb; color:#fff; font-weight:600; cursor:pointer; }
  .sale-calculator-row button:hover { background:#1d4ed8; }
  .input-error { color:#b91c1c; }
  footer { color:#64748b; font-size:12px; margin-top:24px; line-height:1.6; }
</style>
</head>
<body>
<main>
  <h1>Boligvurdering</h1>
  <p class="sub">Indtast en adresse og se officielle ejendomsdata, BBR- og salgshistorik samt indeksregulerede prisestimater og scenarier.</p>

  <?php if (bifrostToken() === ''): ?>
    <div class="notice error">Bifrost-nøglen er ikke konfigureret. Sæt BIFROST_API_KEY eller opret boligvurdering-config.php ved siden af scriptet.</div>
  <?php endif; ?>

  <div class="search">
    <input id="q" type="text" placeholder="Begynd at skrive en adresse, fx &quot;Kaj Munks Vej 18, 8600&quot;" autocomplete="off" autofocus>
    <ul class="suggestions" id="sug" hidden></ul>
  </div>

  <div id="notice"></div>
  <div id="result"></div>
  <footer>Adressedata og ejendomskoblinger: Klimadatastyrelsen via Bifrost, CC BY 4.0.<br>BBR- og salgsdata: Boliga. Boligas API er uofficielt og kan ændre sig.<br>Prisstatistik til estimater: Finance Denmark via Danmarks Statistik, StatBank (BM010/BM011).<br>Rente til scenarier: OECD via FRED, IRLTLT01DKM156N, med Finance Denmarks korte DKK-realkreditrente som fallback. Skatte- og rentekolonner er forenklede scenarier, ikke officielle beregninger.</footer>
</main>
<script>
"use strict";
const SELF = <?= json_encode($self, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const sug = document.getElementById("sug"), q = document.getElementById("q"),
      resultEl = document.getElementById("result"), noticeEl = document.getElementById("notice");
let items = [], active = -1, timer = null, searchVersion = 0;
let activeEstimate = null, activeSalePrice = null, activeSaleSource = "";

const esc = value => String(value ?? "").replace(/[&<>"']/g, ch => ({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#039;"}[ch]));
const fmt = n => n == null || n === "" ? "-" : new Intl.NumberFormat("da-DK").format(n);
const fmtKr = n => n == null || n === "" ? "-" : new Intl.NumberFormat("da-DK").format(n) + " kr.";
const fmtScenarioKr = n => n == null || n === "" || !Number.isFinite(Number(n)) ? "-" : new Intl.NumberFormat("da-DK", { maximumFractionDigits: 2 }).format(Number(n)) + " kr.";
const fmtPct = n => n == null || n === "" || !Number.isFinite(Number(n)) ? "-" : new Intl.NumberFormat("da-DK", { minimumFractionDigits: 2, maximumFractionDigits: 3 }).format(Number(n)) + " %";
const fmtPeriod = period => String(period || "").replace(/^(\d{4})K([1-4])$/, "$1 K$2");
const numeric = value => value == null || value === "" || !Number.isFinite(Number(value)) ? null : Number(value);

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

function parsePrice(value) {
  let text = String(value ?? "").trim().replace(/\s*kr\.?$/i, "").replace(/\s/g, "");
  if (!text || !/^[\d,.-]+$/.test(text)) return null;
  if (text.includes(",")) {
    text = text.replace(/\./g, "").replace(",", ".");
  } else if (/^-?\d{1,3}(\.\d{3})+$/.test(text)) {
    text = text.replace(/\./g, "");
  }
  const price = Number(text);
  return Number.isFinite(price) && price > 0 ? price : null;
}

function periodMonth(period) {
  const match = String(period || "").match(/^(\d{4})K([1-4])$/);
  return match ? Number(match[1]) * 12 + Number(match[2]) * 3 : null;
}

function scenarioTax(value) {
  const amount = numeric(value);
  if (amount == null) return null;
  const positive = Math.max(0, amount);
  return Math.min(positive, 11500000) * 0.0051 + Math.max(0, positive - 11500000) * 0.014;
}

function initialSale(data, estimate, sales) {
  const listing = numeric(data.forSalePrice);
  if (listing != null && listing > 0) return { price: listing, source: "annonceret udbudspris fra Boliga" };
  const estimatedSale = numeric(estimate && estimate.salePrice);
  if (estimatedSale != null && estimatedSale > 0) return { price: estimatedSale, source: "seneste registrerede salgspris" };
  const firstSale = numeric(sales.length ? sales[0].pris : null);
  if (firstSale != null && firstSale > 0) return { price: firstSale, source: "seneste registrerede salgspris" };
  return { price: null, source: "" };
}

function salePriceSummary(price, source) {
  return price == null ? "Indtast en salgspris, og tryk Beregn for at opdatere scenariekolonnerne." : `Beregnet med ${fmtScenarioKr(price)} · ${source}.`;
}

function calculateScenario(estimate, salePrice) {
  const points = (Array.isArray(estimate && estimate.points) ? estimate.points : []).filter(p => periodMonth(p.period) != null);
  if (!points.length) return [];
  const baseline = points.find(p => p.kind === "sale");
  const salePeriod = baseline ? baseline.period : points[0].period;
  const saleStartMonth = periodMonth(salePeriod);
  const taxStartPeriod = periodMonth(salePeriod) > periodMonth("2015K1") ? salePeriod : "2015K1";
  const taxStartMonth = periodMonth(taxStartPeriod);
  const finalMonth = periodMonth(points[points.length - 1].period);
  const adjustmentTotalMonths = Math.max(0, finalMonth - saleStartMonth);
  const finalEstimatedValue = numeric(points[points.length - 1].price);
  const enteredPrice = numeric(salePrice);
  const validEnteredPrice = enteredPrice != null && enteredPrice > 0 ? enteredPrice : null;
  let accumulatedInterest = 0;

  return points.map(p => {
    const adjustmentMonthDifference = periodMonth(p.period) - saleStartMonth;
    const adjustmentMonths = adjustmentMonthDifference >= 0 ? adjustmentMonthDifference : null;
    const monthDifference = periodMonth(p.period) - taxStartMonth;
    const months = monthDifference >= 0 ? monthDifference : null;
    const estimatedValue = numeric(p.price);
    const progress = adjustmentMonths == null ? null : (adjustmentTotalMonths > 0 ? Math.max(0, Math.min(1, adjustmentMonths / adjustmentTotalMonths)) : 0);
    const adjustedValue = validEnteredPrice == null || finalEstimatedValue == null || progress == null ? null : validEnteredPrice + (finalEstimatedValue - validEnteredPrice) * progress;
    const estimatedTax = scenarioTax(estimatedValue);
    const adjustedTax = scenarioTax(adjustedValue);
    const taxDifference = months == null || estimatedTax == null || adjustedTax == null ? null : estimatedTax - adjustedTax;
    const rate = numeric(p.bondYield);
    let interest = null;
    let compoundInterest = null;
    let accumulated = null;
    if (months != null && taxDifference != null && rate != null) {
      interest = taxDifference * (rate / 100) * months / 12;
      const monthlyBase = 1 + rate / 100 / 12;
      if (monthlyBase > 0) {
        compoundInterest = taxDifference * (Math.pow(monthlyBase, months) - 1);
        accumulatedInterest += compoundInterest;
        accumulated = accumulatedInterest;
      }
    }
    return {
      ...p, months, adjustmentMonths, adjustedValue, estimatedTax, adjustedTax, taxDifference,
      interest, compoundInterest, accumulatedInterest: accumulated,
      bondYieldPartial: Boolean(p.bondYieldPartial), bondYieldFallback: Boolean(p.bondYieldFallback)
    };
  });
}

function scenarioRowsHtml(estimate, salePrice) {
  return calculateScenario(estimate, salePrice).map(p => {
    const area = numeric(p.areaSqmPrice);
    return `<tr class="${p.kind === "sale" ? "sale-baseline" : ""}">
      <td>${esc(fmtPeriod(p.period))}${p.kind === "sale" ? " (registreret salg)" : ""}</td>
      <td class="num">${esc(fmtKr(p.price))}</td>
      <td class="num">${p.changePercent != null ? esc(fmt(p.changePercent) + " %") : "-"}</td>
      <td class="num">${area == null ? "-" : esc(fmt(Math.round(area)))}</td>
      <td class="num">${esc(fmtPct(p.bondYield))}${p.bondYieldPartial ? "*" : ""}</td>
      <td class="num">${p.months == null ? "-" : esc(fmt(p.months))}</td>
      <td class="num">${p.adjustmentMonths == null ? "-" : esc(fmt(p.adjustmentMonths))}</td>
      <td class="num">${esc(fmtScenarioKr(p.adjustedValue))}</td>
      <td class="num">${esc(fmtScenarioKr(p.estimatedTax))}</td>
      <td class="num">${esc(fmtScenarioKr(p.adjustedTax))}</td>
      <td class="num">${esc(fmtScenarioKr(p.taxDifference))}</td>
      <td class="num">${esc(fmtScenarioKr(p.interest))}</td>
      <td class="num">${esc(fmtScenarioKr(p.accumulatedInterest))}</td>
    </tr>`;
  }).join("");
}

function render(title, data) {
  noticeEl.innerHTML = (Array.isArray(data.warnings) ? data.warnings : []).map(w => `<div class="notice warning">${esc(w)}</div>`).join("");
  if (!data.found) {
    activeEstimate = null;
    activeSalePrice = null;
    activeSaleSource = "";
    resultEl.innerHTML = `<div class="card"><h2>${esc(title)}</h2><p>Ingen ejendoms- eller salgsdata blev fundet for adressen.</p></div>`;
    return;
  }
  const i = data.info || {};
  const sales = Array.isArray(data.sales) ? data.sales : [];
  const estimate = data.priceEstimate && Array.isArray(data.priceEstimate.points) ? data.priceEstimate : null;
  const initial = initialSale(data, estimate, sales);
  activeEstimate = estimate;
  activeSalePrice = initial.price;
  activeSaleSource = initial.source;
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
      <form id="sale-calculator" class="sale-calculator">
        <label for="sale-price">Salgspris til beregning (kr.)</label>
        <div class="sale-calculator-row">
          <input id="sale-price" name="salePrice" type="text" inputmode="decimal" value="${esc(activeSalePrice == null ? "" : fmt(activeSalePrice))}" placeholder="Fx 7.500.000">
          <button type="submit">Beregn</button>
        </div>
        <p class="estimate-note" id="calculation-summary">${esc(salePriceSummary(activeSalePrice, activeSaleSource))}</p>
      </form>
    </div>
    <div class="card">
      <h2>Salgshistorik</h2>
      ${sales.length ? `<div class="table-scroll"><table>
        <thead><tr><th>Dato</th><th class="num">Pris</th><th class="num">kr./m²</th><th>Type</th><th class="num">Forskel vs. bud</th></tr></thead>
        <tbody>${sales.map(s => `<tr>
          <td>${esc(s.dato || "-")}</td>
          <td class="num">${esc(fmtKr(s.pris))}</td>
          <td class="num">${s.krM2 != null ? esc(fmt(Math.round(s.krM2))) : "-"}</td>
          <td>${esc(s.type || "-")}</td>
          <td class="num">${s.aendring != null ? esc(String(s.aendring).replace(".", ",") + " %") : "-"}</td>
        </tr>`).join("")}</tbody>
      </table></div>` : `<p>Ingen registrerede salg.</p>`}
    </div>
    ${estimate && estimate.points.length ? `<div class="card">
      <h2>Estimeret prisudvikling</h2>
      <p class="estimate-intro">Seneste registrerede salg er brugt som udgangspunkt. De efterfølgende beløb er indeksregulerede estimater frem til seneste publicerede statistikperiode (${esc(fmtPeriod(estimate.latestPeriod))}). Den indtastede salgspris ændrer kun scenariekolonnerne, ikke kolonnen Pris / estimat.</p>
      <dl class="kv">
        <dt>Udgangspunkt</dt><dd>${esc(estimate.saleDate)} · ${esc(fmtKr(estimate.salePrice))}</dd>
        <dt>Statistikområde</dt><dd>${esc(estimate.areaName)}</dd>
        <dt>Boligkategori</dt><dd>${esc(estimate.category)}</dd>
        <dt>Kilde</dt><dd>Finance Denmark / StatBank ${esc(estimate.table)}</dd>
        <dt>Rentekilde</dt><dd>${esc(estimate.bondYieldSource || "Ikke tilgængelig")}</dd>
        <dt>Rentedato / uge</dt><dd>${esc(estimate.bondYieldLatestDate || "-")}</dd>
      </dl>
      <div class="table-scroll"><table class="estimate-table">
        <thead><tr><th>Periode</th><th class="num">Pris / estimat</th><th class="num">Ændring</th><th class="num">Område kr./m²</th><th class="num">Rente p.a.</th><th class="num">Måneder (skat)</th><th class="num">Måneder siden salg</th><th class="num">Justeret værdi</th><th class="num">Skat af estimat</th><th class="num">Skat af justeret værdi</th><th class="num">Skatteforskel</th><th class="num">Rente af skatteforskel</th><th class="num">Akkumuleret rente (renters rente)</th></tr></thead>
        <tbody id="estimate-rows">${scenarioRowsHtml(estimate, activeSalePrice)}</tbody>
      </table></div>
      <p class="estimate-note">Prisestimat: seneste salgspris × områdets gennemsnitlige realiserede kr./m² i målperioden ÷ områdets kr./m² i salgskvartalet. Afsluttede år vises med K4, og det seneste år bruger seneste publicerede kvartal.</p>
      <p class="estimate-note">Måneder siden salg regnes fra udgangen af salgskvartalet til udgangen af hver række. Justeret værdi = indtastet salgspris + (slutestimat − indtastet salgspris) × måneder siden salg ÷ måneder fra salg til seneste række. Der lægges derfor lidt til allerede i første år: Ved K1-salg og 240 måneder bliver første K4 justeret med 9/240 × forskellen og næste K4 med (9+12)/240 × forskellen. Måneder (skat), skatteforskel og renter starter derimod ved udgangen af det seneste af K1 2015 og salgskvartalet; før dette vises skatteforskellen som -. K2 2018 til K4 2018 giver 6 skattemåneder.</p>
      <p class="estimate-note">Renten er kvartalsgennemsnittet af de månedlige observationer, medmindre kilden viser en flad illustrativ fallback. Skat = 0,51% af værdien op til 11.500.000 kr. + 1,4% af den del, der overstiger grænsen. Skatteforskel = skat af estimat − skat af justeret værdi. Med r som årsrenten omregnet fra procent til decimaltal (3,08% = 0,0308): Rente af skatteforskel = skatteforskel × r × måneder/12. Akkumuleret rente er summen af hver rækkes skatteforskel × ((1 + r/12)^måneder − 1), altså månedlig renters rente. * markerer fremførte, manglende eller illustrative renteværdier; negative renter kan give negative beløb.</p>
      <p class="estimate-disclaimer"><strong>Forenklet scenarie – ikke en officiel skatte- eller låneberegning.</strong> Skattefelterne bruger den valgte model på hele værdien med grænsen 11.500.000 kr. og ikke de officielle regler om bl.a. 80% beskatningsgrundlag og årlige progressionsgrænser. Estimaterne er heller ikke ejendomsvurderinger og tager ikke højde for renoveringer, vedligeholdelse, stand, ændringer af ejendommen eller andre ejendomsspecifikke forhold.</p>
    </div>` : ""}
  `;
  const form = document.getElementById("sale-calculator");
  if (form) {
    form.addEventListener("submit", event => {
      event.preventDefault();
      const input = document.getElementById("sale-price");
      const summary = document.getElementById("calculation-summary");
      const price = parsePrice(input ? input.value : "");
      if (price == null) {
        if (summary) summary.innerHTML = '<span class="input-error">Indtast en gyldig salgspris over 0 kr.</span>';
        if (input) input.focus();
        return;
      }
      if (!activeEstimate) {
        if (summary) summary.innerHTML = '<span class="input-error">Der er ikke et prisestimat at beregne ud fra.</span>';
        return;
      }
      activeSalePrice = price;
      activeSaleSource = "dit indtastede beløb";
      const rows = document.getElementById("estimate-rows");
      if (rows) rows.innerHTML = scenarioRowsHtml(activeEstimate, price);
      if (summary) summary.innerHTML = esc(salePriceSummary(price, activeSaleSource));
    });
  }
}
</script>
</body>
</html>
<?php
}
