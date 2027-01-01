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
const BOND_YIELD_SOURCE = 'Finans Danmark, kort DKK-realkreditobligationsrente (ugentlige observationer), årsgennemsnit';
const CACHE_TTL    = 3600;
const STATBANK_CACHE_TTL = 21600;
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
            $warnings[] = 'Årsrenten kunne ikke beregnes; rentekolonnerne vises uden beregning: ' . $e->getMessage();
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

function listingIdentity(array $listing): ?string
{
    foreach (['id', 'listingId', 'currentEstateId', 'activeEstateId', 'estateId'] as $key) {
        if (!isset($listing[$key]) || !is_scalar($listing[$key])) {
            continue;
        }
        $value = trim((string)$listing[$key]);
        if ($value !== '' && $value !== '0') {
            return $value;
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
    $currentEstateId = null;
    foreach ([$sold['currentEstateId'] ?? null, $boliga['currentEstateId'] ?? null] as $value) {
        if (is_scalar($value) && trim((string)$value) !== '' && trim((string)$value) !== '0') {
            $currentEstateId = trim((string)$value);
            break;
        }
    }
    $candidates = [];
    foreach ($paths as $path) {
        $candidate = arrayPath($boliga, $path);
        if (!is_array($candidate)) {
            continue;
        }
        $rows = isset($candidate[0]) && is_array($candidate[0]) ? $candidate : [$candidate];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $candidates[] = ['row' => $row, 'leaf' => $path[count($path) - 1]];
            }
        }
    }

    $currentMatch = false;
    if ($currentEstateId !== null) {
        foreach ($candidates as $candidate) {
            $row = $candidate['row'];
            if (listingIdentity($row) !== $currentEstateId) {
                continue;
            }
            $candidateActive = listingIsActive($row);
            if ((listingHasActiveFlag($row) && !$candidateActive) || (!$candidateActive && !$soldActive && !$parentActive)) {
                continue;
            }
            $currentMatch = true;
            $price = findListingPrice($row);
            if ($price !== null) {
                return $price;
            }
        }
        if ($currentMatch) {
            return null;
        }
    }

    foreach ($candidates as $candidate) {
        if (!listingIsActive($candidate['row'])) {
            continue;
        }
        $price = findListingPrice($candidate['row']);
        if ($price !== null) {
            return $price;
        }
    }

    if ($currentEstateId !== null) {
        return null;
    }

    foreach ($candidates as $candidate) {
        $row = $candidate['row'];
        if (listingHasActiveFlag($row)) {
            continue;
        }
        $leaf = $candidate['leaf'];
        $implicitActive = in_array($leaf, ['currentListing', 'activeListing', 'activeEstate'], true);
        $currentEstate = $leaf === 'currentEstate' && ($soldActive || $parentActive);
        if (!$implicitActive && !$currentEstate) {
            continue;
        }
        $price = findListingPrice($row);
        if ($price !== null) {
            return $price;
        }
    }
    if ($soldActive) {
        return findListingPrice($sold);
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
    return parseFinanceDenmarkWeeklyCsv(financeDenmarkWeeklyRateCsv());
}

function parseFinanceDenmarkWeeklyCsv(string $csv): array
{
    $grouped = [];
    $seen = [];
    $latestYear = null;
    $latestWeek = null;
    $latestRate = null;
    foreach (preg_split('/\r\n|\r|\n/', trim($csv)) ?: [] as $line) {
        $columns = str_getcsv($line, ',', '"', '\\');
        if (count($columns) < 3) {
            continue;
        }
        $yearValue = trim($columns[0]);
        $weekValue = trim($columns[1]);
        $rateValue = trim($columns[2]);
        if (!preg_match('/^\d{4}$/', $yearValue) || !preg_match('/^\d{1,2}$/', $weekValue) || !is_numeric($rateValue)) {
            continue;
        }
        $year = (int)$yearValue;
        $week = (int)$weekValue;
        $rate = (float)$rateValue;
        if ($year < 1997 || $week < 1 || $week > 53) {
            continue;
        }
        $key = $year . '-' . $week;
        if (isset($seen[$key])) {
            throw new RuntimeException('Rentedata indeholder dubletter for ' . $key . '.', 502);
        }
        $seen[$key] = true;
        $grouped[$year][] = ['week' => $week, 'rate' => $rate];
        if ($latestYear === null || $year > $latestYear || ($year === $latestYear && $week > $latestWeek)) {
            $latestYear = $year;
            $latestWeek = $week;
            $latestRate = $rate;
        }
    }
    if ($grouped === [] || $latestYear === null || $latestWeek === null || $latestRate === null) {
        throw new RuntimeException('Rentedata indeholder ingen brugbare ugeobservationer.', 502);
    }
    ksort($grouped);
    $annualRates = [];
    $partialYears = [];
    foreach ($grouped as $year => $observations) {
        $sum = 0.0;
        $weeks = [];
        foreach ($observations as $observation) {
            $sum += $observation['rate'];
            $weeks[] = $observation['week'];
        }
        $count = count($observations);
        $minimumWeek = min($weeks);
        $maximumWeek = max($weeks);
        $annualRates[$year] = round($sum / $count, 3);
        if ($minimumWeek !== 1 || $maximumWeek < 52 || $count !== $maximumWeek) {
            $partialYears[] = $year;
        }
    }
    return [
        'annualRates' => $annualRates,
        'partialYears' => $partialYears,
        'latestYear' => $latestYear,
        'latestDate' => sprintf('%04d-W%02d', $latestYear, $latestWeek),
        'latestRate' => $latestRate,
        'latestAnnualRate' => $annualRates[$latestYear],
        'observationCount' => count($seen),
        'source' => BOND_YIELD_SOURCE . ' (data til uge ' . $latestWeek . ' ' . $latestYear . ')',
        'annualAverage' => true,
        'fallback' => false,
        'warnings' => [],
    ];
}

function financeDenmarkWeeklyRateCsv(): string
{
    return <<<'CSV'
year,week,rate
1997,36,3.99
1997,37,4.01
1997,38,4.03
1997,39,3.9
1997,40,4.03
1997,41,4
1997,42,4.57
1997,43,4.44
1997,44,4.36
1997,45,4.22
1997,46,4.59
1997,47,4.43
1997,48,4.42
1997,49,4.42
1997,50,4.42
1997,51,4.4
1997,52,4.39
1998,1,4.36
1998,2,4.3
1998,3,4.13
1998,4,4.18
1998,5,4.17
1998,6,4.16
1998,7,4.15
1998,8,4.09
1998,9,4.14
1998,10,4.11
1998,11,4.13
1998,12,4.12
1998,13,4.14
1998,14,4.19
1998,15,4.18
1998,16,4.32
1998,17,4.32
1998,18,4.32
1998,19,4.46
1998,20,4.73
1998,21,4.67
1998,22,4.62
1998,23,4.32
1998,24,4.24
1998,25,4.16
1998,26,4.18
1998,27,4.18
1998,28,4.21
1998,29,4.35
1998,30,4.25
1998,31,4.3
1998,32,4.31
1998,33,3.33
1998,34,4.28
1998,35,4.45
1998,36,4.46
1998,37,4.56
1998,38,4.64
1998,39,5.51
1998,40,4.77
1998,41,4.84
1998,42,4.62
1998,43,4.48
1998,44,5.04
1998,45,4.4
1998,46,4.26
1998,47,4.25
1998,48,4.18
1998,49,4.17
1998,50,4.09
1998,51,4.08
1998,52,4.08
1998,53,4.07
1999,1,3.88
1999,2,3.74
1999,3,3.76
1999,4,3.64
1999,5,3.61
1999,6,3.65
1999,7,3.65
1999,8,3.62
1999,9,3.64
1999,10,3.59
1999,11,3.54
1999,12,3.48
1999,13,3.48
1999,14,3.36
1999,15,3.16
1999,16,3.13
1999,17,3.19
1999,18,3.16
1999,19,3.28
1999,20,3.41
1999,21,3.41
1999,22,3.37
1999,23,3.42
1999,24,3.42
1999,25,3.44
1999,26,3.37
1999,27,3.47
1999,28,3.5
1999,29,3.61
1999,30,3.57
1999,31,3.62
1999,32,3.9
1999,33,3.77
1999,34,3.7
1999,35,3.91
1999,36,3.77
1999,37,3.85
1999,38,3.82
1999,39,3.75
1999,40,4.05
1999,41,4.13
1999,42,4.21
1999,43,4.25
1999,44,4.28
1999,45,4.18
1999,46,4.21
1999,47,4.3
1999,48,4.34
1999,49,4.32
1999,50,4.31
1999,51,4.35
1999,52,4.35
2000,1,4.46
2000,2,4.42
2000,3,4.44
2000,4,4.47
2000,5,4.52
2000,6,4.63
2000,7,4.63
2000,8,4.69
2000,9,4.72
2000,10,4.73
2000,11,4.81
2000,12,4.79
2000,13,4.82
2000,14,4.8
2000,15,4.81
2000,16,4.89
2000,17,5.2
2000,18,5.31
2000,19,5.36
2000,20,5.55
2000,21,5.59
2000,22,5.54
2000,23,5.7
2000,24,5.85
2000,25,5.87
2000,26,5.94
2000,27,6.07
2000,28,6.34
2000,29,6.38
2000,30,6.33
2000,31,6.23
2000,32,6.15
2000,33,6.15
2000,34,6.16
2000,35,6.12
2000,36,6.08
2000,37,6.26
2000,38,6.41
2000,39,6.23
2000,40,5.96
2000,41,5.83
2000,42,5.9
2000,43,5.92
2000,44,5.96
2000,45,5.74
2000,46,5.72
2000,47,5.72
2000,48,5.68
2000,49,5.58
2000,50,5.48
2000,51,5.46
2000,52,5.47
2001,1,5.17
2001,2,5.07
2001,3,5.16
2001,4,5.21
2001,5,5.14
2001,6,5.16
2001,7,5.13
2001,8,5.19
2001,9,5.09
2001,10,5.11
2001,11,5.1
2001,12,5.01
2001,13,4.91
2001,14,4.92
2001,15,4.92
2001,16,5.16
2001,17,5.21
2001,18,5.29
2001,19,5.23
2001,20,5.06
2001,21,5.09
2001,22,5.06
2001,23,4.97
2001,24,4.99
2001,25,4.99
2001,26,4.94
2001,27,4.97
2001,28,4.99
2001,29,4.94
2001,30,4.89
2001,31,4.85
2001,32,4.81
2001,33,4.73
2001,34,4.7
2001,35,4.72
2001,36,4.7
2001,37,4.57
2001,38,4.26
2001,39,4.1
2001,40,3.97
2001,41,3.92
2001,42,3.95
2001,43,3.88
2001,44,3.8
2001,45,3.6
2001,46,3.67
2001,47,3.84
2001,48,3.84
2001,49,3.82
2001,50,3.86
2001,51,3.84
2001,52,3.91
2002,1,3.85
2002,2,3.93
2002,3,3.9
2002,4,4.02
2002,5,4.03
2002,6,3.94
2002,7,3.95
2002,8,3.92
2002,9,3.95
2002,10,4
2002,11,4.1
2002,12,4.1
2002,13,4.17
2002,14,4.15
2002,15,4.09
2002,16,4.06
2002,17,4.04
2002,18,3.98
2002,19,4.06
2002,20,4.13
2002,21,4.1
2002,22,4.08
2002,23,4.08
2002,24,4.07
2002,25,3.99
2002,26,3.99
2002,27,3.95
2002,28,3.96
2002,29,3.91
2002,30,3.82
2002,31,3.8
2002,32,3.74
2002,33,3.71
2002,34,3.94
2002,35,3.68
2002,36,3.59
2002,37,3.59
2002,38,3.51
2002,39,3.49
2002,40,3.4
2002,41,3.37
2002,42,3.55
2002,43,3.5
2002,44,3.45
2002,45,3.42
2002,46,3.31
2002,47,3.28
2002,48,3.31
2002,49,3.28
2002,50,3.16
2002,51,3.06
2002,52,3.04
2003,1,2.98
2003,2,2.96
2003,3,2.92
2003,4,2.87
2003,5,2.85
2003,6,2.78
2003,7,2.72
2003,8,2.66
2003,9,2.59
2003,10,2.51
2003,11,2.53
2003,12,2.62
2003,13,2.62
2003,14,2.51
2003,15,2.52
2003,16,2.57
2003,17,2.57
2003,18,2.51
2003,19,2.47
2003,20,2.44
2003,21,2.33
2003,22,2.28
2003,23,2.19
2003,24,2.1
2003,25,2.1
2003,26,2.12
2003,27,2.14
2003,28,2.16
2003,29,2.21
2003,30,2.21
2003,31,2.2
2003,32,2.23
2003,33,2.28
2003,34,2.27
2003,35,2.28
2003,36,2.27
2003,37,2.32
2003,38,2.22
2003,39,2.25
2003,40,2.25
2003,41,2.37
2003,42,2.42
2003,43,2.44
2003,44,2.55
2003,45,2.61
2003,46,2.64
2003,47,2.52
2003,48,2.61
2003,49,2.69
2003,50,2.58
2003,51,2.5
2003,52,2.48
2004,1,2.43
2004,2,2.38
2004,3,2.31
2004,4,2.28
2004,5,2.31
2004,6,2.31
2004,7,2.28
2004,8,2.24
2004,9,2.23
2004,10,2.24
2004,11,2.19
2004,12,2.17
2004,13,2.1
2004,14,2.11
2004,15,2.22
2004,16,2.26
2004,17,2.26
2004,18,2.3
2004,19,2.3
2004,20,2.28
2004,21,2.34
2004,22,2.35
2004,23,2.37
2004,24,2.46
2004,25,2.44
2004,26,2.42
2004,27,2.41
2004,28,2.35
2004,29,2.34
2004,30,2.38
2004,31,2.42
2004,32,2.33
2004,33,2.31
2004,34,2.31
2004,35,2.31
2004,36,2.34
2004,37,2.4
2004,38,2.39
2004,39,2.39
2004,40,2.39
2004,41,2.38
2004,42,2.37
2004,43,2.38
2004,44,2.43
2004,45,2.46
2004,46,2.46
2004,47,2.41
2004,48,2.4
2004,49,2.41
2004,50,2.39
2004,51,2.41
2004,52,2.45
2005,1,2.46
2005,2,2.39
2005,3,2.38
2005,4,2.36
2005,5,2.35
2005,6,2.35
2005,7,2.34
2005,8,2.36
2005,9,2.36
2005,10,2.32
2005,11,2.33
2005,12,2.37
2005,13,2.36
2005,14,2.35
2005,15,2.29
2005,16,2.25
2005,17,2.23
2005,18,2.2
2005,19,2.21
2005,20,2.22
2005,21,2.22
2005,22,2.18
2005,23,2.17
2005,24,2.17
2005,25,2.16
2005,26,2.15
2005,27,2.19
2005,28,2.21
2005,29,2.22
2005,30,2.21
2005,31,2.2
2005,32,2.19
2005,33,2.16
2005,34,2.25
2005,35,2.23
2005,36,2.26
2005,37,2.25
2005,38,2.28
2005,39,2.3
2005,40,2.32
2005,41,2.32
2005,42,2.38
2005,43,2.42
2005,44,2.61
2005,45,2.68
2005,46,2.7
2005,47,2.68
2005,48,2.7
2005,49,2.9
2005,50,2.96
2005,51,2.93
2005,52,2.94
2006,1,2.9
2006,2,2.85
2006,3,2.86
2006,4,2.88
2006,5,2.92
2006,6,2.92
2006,7,2.93
2006,8,3.05
2006,9,3.11
2006,10,3.15
2006,11,3.15
2006,12,3.2
2006,13,3.26
2006,14,3.27
2006,15,3.21
2006,16,3.24
2006,17,3.27
2006,18,3.28
2006,19,3.29
2006,20,3.31
2006,21,3.29
2006,22,3.34
2006,23,3.44
2006,24,3.4
2006,25,3.43
2006,26,3.46
2006,27,3.43
2006,28,3.41
2006,29,3.4
2006,30,3.46
2006,31,3.47
2006,32,3.45
2006,33,3.48
2006,34,3.51
2006,35,3.56
2006,36,3.59
2006,37,3.58
2006,38,3.64
2006,39,3.63
2006,40,3.68
2006,41,3.73
2006,42,3.73
2006,43,3.83
2006,44,3.94
2006,45,3.97
2006,46,3.98
2006,47,3.97
2006,48,4.02
2006,49,4.03
2006,50,4.07
2006,51,4.13
2006,52,4.18
2007,1,4.13
2007,2,4.12
2007,3,4.18
2007,4,4.16
2007,5,4.1
2007,6,4.16
2007,7,4.16
2007,8,4.18
2007,9,4.18
2007,10,4.16
2007,11,4.2
2007,12,4.24
2007,13,4.25
2007,14,4.25
2007,15,4.33
2007,16,4.32
2007,17,4.3
2007,18,4.34
2007,19,4.36
2007,20,4.35
2007,21,4.41
2007,22,4.44
2007,23,4.45
2007,24,4.48
2007,25,4.44
2007,26,4.46
2007,27,4.53
2007,28,4.49
2007,29,4.48
2007,30,4.47
2007,31,4.46
2007,32,4.47
2007,33,4.45
2007,34,4.41
2007,35,4.51
2007,36,4.56
2007,37,4.59
2007,38,4.58
2007,39,4.6
2007,40,4.57
2007,41,4.55
2007,42,4.47
2007,43,4.54
2007,44,4.42
2007,45,4.46
2007,46,4.36
2007,47,4.39
2007,48,4.42
2007,49,4.48
2007,50,4.72
2007,51,4.75
2007,52,4.72
2008,1,4.6
2008,2,4.54
2008,3,4.45
2008,4,4.08
2008,5,4.28
2008,6,4.14
2008,7,4.11
2008,8,4.18
2008,9,4.22
2008,10,4.19
2008,11,4.27
2008,12,4.3
2008,13,4.49
2008,14,4.56
2008,15,4.6
2008,16,4.63
2008,17,4.77
2008,18,4.77
2008,19,4.76
2008,20,4.79
2008,21,4.93
2008,22,5.03
2008,23,5.12
2008,24,5.36
2008,25,5.42
2008,26,5.34
2008,27,5.36
2008,28,5.27
2008,29,5.27
2008,30,5.3
2008,31,5.25
2008,32,5.23
2008,33,5.11
2008,34,5
2008,35,5
2008,36,5.03
2008,37,5
2008,38,5.02
2008,39,5.11
2008,40,5.03
2008,41,5.19
2008,42,5.44
2008,43,5.51
2008,44,5.87
2008,45,4.9
2008,46,4.65
2008,47,4.83
2008,48,4.84
2008,49,5.13
2008,50,5.25
2008,51,4.91
2008,52,4.64
2009,1,4.36
2009,2,4.27
2009,3,3.82
2009,4,3.7
2009,5,3.86
2009,6,3.8
2009,7,3.77
2009,8,3.69
2009,9,3.53
2009,10,3.26
2009,11,3.2
2009,12,3.17
2009,13,3.01
2009,14,2.91
2009,15,2.99
2009,16,2.99
2009,17,2.9
2009,18,2.78
2009,19,2.76
2009,20,2.6
2009,21,2.54
2009,22,2.53
2009,23,2.46
2009,24,2.52
2009,25,2.4
2009,26,2.31
2009,27,2.23
2009,28,2.2
2009,29,2.15
2009,30,2.12
2009,31,2.09
2009,32,2.17
2009,33,2.15
2009,34,2.26
2009,35,2.07
2009,36,2.07
2009,37,2.07
2009,38,2.08
2009,39,1.97
2009,40,1.64
2009,41,1.85
2009,42,1.95
2009,43,1.47
2009,44,2.09
2009,45,1.7
2009,46,1.8
2009,47,1.86
2009,48,1.79
2009,49,1.68
2009,50,1.77
2009,51,1.78
2009,52,1.73
2009,53,1.74
2010,1,1.75
2010,2,1.75
2010,3,1.55
2010,4,1.44
2010,5,1.49
2010,6,1.45
2010,7,1.42
2010,8,1.39
2010,9,1.44
2010,10,1.41
2010,11,1.34
2010,12,1.3
2010,13,1.25
2010,14,1.22
2010,15,1.32
2010,16,1.26
2010,17,1.22
2010,18,1.19
2010,19,1.17
2010,20,1.13
2010,21,0.99
2010,22,0.92
2010,23,0.87
2010,24,0.79
2010,25,0.93
2010,26,1
2010,27,1.07
2010,28,1.05
2010,29,0.95
2010,30,0.95
2010,31,1.45
2010,32,1.43
2010,33,1.37
2010,34,1.29
2010,35,1.24
2010,36,1.24
2010,37,1.24
2010,38,1.37
2010,39,1.36
2010,40,1.12
2010,41,1.47
2010,42,1.31
2010,43,1.44
2010,44,1.32
2010,45,1.47
2010,46,1.22
2010,47,1.44
2010,48,1.33
2010,49,1.59
2010,50,1.54
2010,51,1.56
2010,52,1.41
2011,1,1.32
2011,2,1.14
2011,3,1.59
2011,4,1.05
2011,5,1.25
2011,6,1.46
2011,7,1.5
2011,8,1.46
2011,9,1.51
2011,10,1.54
2011,11,1.61
2011,12,1.72
2011,13,1.6
2011,14,1.56
2011,15,1.98
2011,16,2.04
2011,17,1.77
2011,18,1.72
2011,19,1.91
2011,20,1.65
2011,21,1.74
2011,22,1.67
2011,23,1.62
2011,24,1.69
2011,25,1.68
2011,26,1.71
2011,27,1.67
2011,28,1.75
2011,29,1.6
2011,30,1.63
2011,31,1.56
2011,32,1.43
2011,33,1.24
2011,34,1.27
2011,35,1.3
2011,36,1.3
2011,37,1.12
2011,38,1.06
2011,39,1.03
2011,40,1.18
2011,41,0.96
2011,42,1.17
2011,43,1.23
2011,44,1.32
2011,45,1.31
2011,46,1.19
2011,47,1.18
2011,48,1.2
2011,49,1.11
2011,50,1.08
2011,51,1
2011,52,0.84
2012,1,0.73
2012,2,0.69
2012,3,0.68
2012,4,1.57
2012,5,0.74
2012,6,0.76
2012,7,0.73
2012,8,0.72
2012,9,0.73
2012,10,0.75
2012,11,0.77
2012,12,0.75
2012,13,0.76
2012,14,0.83189
2012,15,0.78824
2012,16,0.70207
2012,17,0.64403
2012,18,0.64329
2012,19,0.60773
2012,20,0.57534
2012,21,0.56043
2012,22,0.53682
2012,23,0.38417
2012,24,0.33659
2012,25,0.34736
2012,26,0.3529
2012,27,0.32296
2012,28,0.21011
2012,29,0.18216
2012,30,0.18007
2012,31,0.15576
2012,32,0.1361
2012,33,0.1888
2012,34,0.19099
2012,35,0.22375
2012,36,0.2542
2012,37,0.18
2012,38,0.30961
2012,39,0.35581
2012,40,0.28399
2012,41,0.29652
2012,42,0.26487
2012,43,0.29712
2012,44,0.43183
2012,45,0.31125
2012,46,0.23375
2012,47,0.29746
2012,48,0.28329
2012,49,0.261
2012,50,0.23158
2012,51,0.21385
2012,52,0.207
2013,1,0.20702
2013,2,0.17453
2013,3,0.2108
2013,4,0.26698
2013,5,0.39629
2013,6,0.29821
2013,7,0.30547
2013,8,0.31574
2013,9,0.26458
2013,10,0.29854
2013,11,0.29402
2013,12,0.25979
2013,13,0.36221
2013,14,0.19028
2013,15,0.24433
2013,16,0.20881
2013,17,0.20683
2013,18,0.1985
2013,19,0.18801
2013,20,0.15794
2013,21,0.14473
2013,22,0.14716
2013,23,0.16026
2013,24,0.11253
2013,25,0.1923
2013,26,0.24347
2013,27,0.2792
2013,28,0.23964
2013,29,0.24158
2013,30,0.19385
2013,31,0.17128
2013,32,0.17532
2013,33,0.21997
2013,34,0.23468
2013,35,0.21808
2013,36,0.22852
2013,37,0.32172
2013,38,0.19788
2013,39,0.24205
2013,40,0.35596
2013,41,0.26958
2013,42,0.30773
2013,43,0.26697
2013,44,0.29036
2013,45,0.20015
2013,46,0.19569
2013,47,0.18835
2013,48,0.14343
2013,49,0.17639
2013,50,0.19752
2013,51,0.19893
2013,52,0.18095
2014,1,0.15123
2014,2,0.21156
2014,3,0.2591
2014,4,0.20607
2014,5,0.25476
2014,6,0.14065
2014,7,0.15105
2014,8,0.14623
2014,9,0.19372
2014,10,0.20898
2014,11,0.17204
2014,12,0.22763
2014,13,0.21616
2014,14,0.29788
2014,15,0.43406
2014,16,0.25873
2014,17,0.19149
2014,18,0.18301
2014,19,0.22672
2014,20,0.17
2014,21,0.18082
2014,22,0.1717
2014,23,0.14775
2014,24,0.21212
2014,25,0.20111
2014,26,0.20711
2014,27,0.2369
2014,28,0.11975
2014,29,0.16479
2014,30,0.25994
2014,31,0.15805
2014,32,0.21087
2014,33,0.21091
2014,34,0.16796
2014,35,0.16897
2014,36,0.12
2014,37,0.07
2014,38,0.08
2014,39,0.12
2014,40,0.12
2014,41,0.11
2014,42,0.05094
2014,43,0.15525
2014,44,0.13
2014,45,0.12
2014,46,0.12
2014,47,0.17017
2014,48,0.20444
2014,49,0.23063
2014,50,0.22632
2014,51,0.23
2014,52,0.30371
2015,1,0.1757
2015,2,0.16612
2015,3,0.15852
2015,4,0.0388
2015,5,0.01656
2015,6,-0.36
2015,7,-0.6
2015,8,-0.25
2015,9,-0.27
2015,10,-0.27
2015,11,-0.26
2015,12,-0.28
2015,13,-0.33
2015,14,-0.37
2015,15,-0.17
2015,16,-0.25
2015,17,-0.28
2015,18,-0.36
2015,19,-0.31
2015,20,-0.09
2015,21,-0.18
2015,22,-0.19
2015,23,-0.02
2015,24,-0.23
2015,25,-0.03
2015,26,-0.22
2015,27,-0.39
2015,28,-0.36
2015,29,-0.14
2015,30,-0.32
2015,31,-0.19
2015,32,-0.19
2015,33,-0.29
2015,34,-0.07
2015,35,-0.05
2015,36,-0.14
2015,37,-0.1
2015,38,0
2015,39,-0.018
2015,40,-0.03
2015,41,0.13
2015,42,-0.25
2015,43,0.01
2015,44,-0.03581
2015,45,-0.09146
2015,46,-0.03913
2015,47,-0.09481
2015,48,-0.19384
2015,49,-0.119
2015,50,-0.29151
2015,51,-0.06855
2015,52,-0.00198
2015,53,-0.12614
2016,1,-0.09622
2016,2,-0.03
2016,3,-0.16
2016,4,-0.034
2016,5,-0.15812
2016,6,-0.09572
2016,7,0.01306
2016,8,-0.08665
2016,9,-0.11805
2016,10,-0.09389
2016,11,-0.25015
2016,12,0.013
2016,13,-0.03213
2016,14,-0.17276
2016,15,-0.19413
2016,16,-0.19704
2016,17,-0.28083
2016,18,-0.24245
2016,19,-0.27867
2016,20,-0.31674
2016,21,-0.243
2016,22,-0.227317
2016,23,-0.30355
2016,24,-0.3169
2016,25,-0.37384
2016,26,-0.476
2016,27,-0.4568
2016,28,-0.3984
2016,29,-0.36596
2016,30,-0.33102
2016,31,-0.519
2016,32,-0.47464
2016,33,-0.51906
2016,34,-0.48386
2016,35,-0.60477
2016,36,-0.438
2016,37,-0.42594
2016,38,-0.29655
2016,39,-0.3395
2016,40,-0.3704
2016,41,-0.66134
2016,42,-0.481
2016,43,-0.44905
2016,44,-0.27032
2016,45,-0.31819
2016,46,-0.29925
2016,47,-0.31775
2016,48,-0.3657
2016,49,-0.35482
2016,50,-0.33776
2016,51,-0.3674
2016,52,-0.32799
2017,1,-0.40303
2017,2,-0.46602
2017,3,-0.61
2017,4,-0.40797
2017,5,-0.44665
2017,6,-0.45266
2017,7,-0.60175
2017,8,-0.53474
2017,9,-0.53474
2017,10,-0.56971
2017,11,-0.66117
2017,12,-0.56405
2017,13,-0.43105
2017,14,-0.55394
2017,15,-0.588556
2017,16,-0.60263
2017,17,-0.49459
2017,18,-0.52898
2017,19,-0.5302
2017,20,-0.46147
2017,21,-0.52984
2017,22,-0.53571
2017,23,-0.56596
2017,24,-0.51619
2017,25,-0.60078
2017,26,-0.45875
2017,27,-0.5113
2017,28,-0.51119
2017,29,-0.54555
2017,30,-0.49709
2017,31,-0.58257
2017,32,-0.62792
2017,33,-0.62787
2017,34,-0.60988
2017,35,-0.65
2017,36,-0.589
2017,37,-0.55656
2017,38,-0.59681
2017,39,-0.6021
2017,40,-0.60155
2017,41,-0.65116
2017,42,-0.58709
2017,43,-0.80057
2017,44,-0.52071
2017,45,-0.61825
2017,46,-0.53788
2017,47,-0.53877
2017,48,-0.5861
2017,49,-0.61
2017,50,-0.5443
2017,51,-0.51513
2017,52,-0.52515
2018,1,-0.52304
2018,2,-0.59138
2018,3,-0.61228
2018,4,-0.61228
2018,5,-0.61196
2018,6,-0.4706
2018,7,-0.45243
2018,8,-0.67252
2018,9,-0.57231
2018,10,-0.46921
2018,11,-0.53509
2018,12,-0.5167
2018,13,-0.3803
2018,14,-0.5426
2018,15,-0.55226
2018,16,-0.55226
2018,17,-0.52457
2018,18,-0.54948
2018,19,-0.49508
2018,20,-0.48042
2018,21,-0.5048
2018,22,-0.51677
2018,23,-0.54877
2018,24,-0.54295
2018,25,-0.47686
2018,26,-0.44177
2018,27,-0.5019
2018,28,-0.5168
2018,29,-0.5974
2018,30,-0.5748
2018,31,-0.5226
2018,32,-0.5539
2018,33,-0.3718
2018,34,-0.5011
2018,35,-0.5085
2018,36,-0.5203
2018,37,-0.6299
2018,38,-0.5312
2018,39,-0.4629
2018,40,-0.535
2018,41,-0.4933
2018,42,-0.5112
2018,43,-0.5758
2018,44,-0.5019
2018,45,-0.5014
2018,46,-0.5346
2018,47,-0.4216
2018,48,-0.5551
2018,49,-0.4296
2018,50,-0.5248
2018,51,-0.4557
2018,52,-0.4027
2019,1,-0.4473
2019,2,-0.433
2019,3,-0.4591
2019,4,-0.5092
2019,5,-0.434
2019,6,-0.4658
2019,7,-0.4676
2019,8,-0.5208
2019,9,-0.5159
2019,10,-0.488
2019,11,-0.5287
2019,12,-0.435
2019,13,-0.4351
2019,14,-0.5223
2019,15,-0.5641
2019,16,-0.5641
2019,17,-0.585
2019,18,-0.582
2019,19,-0.6095
2019,20,-0.6688
2019,21,-0.6151
2019,22,-0.5915
2019,23,-0.6176
2019,24,-0.5687
2019,25,-0.7041
2019,26,-0.6409
2019,27,-0.6698
2019,28,-0.8101
2019,29,-0.7161
2019,30,-0.7113
2019,31,-0.6813
2019,32,-0.6851
2019,33,-0.7687
2019,34,-0.7402
2019,35,-0.7583
2019,36,-0.8008
2019,37,-0.7226
2019,38,-0.6679
2019,39,-0.7446
2019,40,-0.673
2019,41,-0.7177
2019,42,-0.6631
2019,43,-0.6876
2019,44,-0.6757
2019,45,-0.633
2019,46,-0.6185
2019,47,-0.5947
2019,48,-0.5915
2019,49,-0.5367
2019,50,-0.5406
2019,51,-0.552
2019,52,-0.5621
2020,1,-0.5676
2020,2,-0.5422
2020,3,-0.7
2020,4,-0.8075
2020,5,-0.5518
2020,6,-0.5499
2020,7,-0.5293
2020,8,-0.6629
2020,9,-0.6006
2020,10,-0.6693
2020,11,-0.7127
2020,12,-0.6356
2020,13,-0.2046
2020,14,-0.2265
2020,15,-0.4261
2020,16,-0.3545
2020,17,-0.3881
2020,18,-0.3584
2020,19,-0.3835
2020,20,-0.3923
2020,21,-0.4211
2020,22,-0.3907
2020,23,-0.3897
2020,24,-0.4166
2020,25,-0.4467
2020,26,-0.4031
2020,27,-0.4322
2020,28,-0.5361
2020,29,-0.4417
2020,30,-0.712
2020,31,-0.4987
2020,32,-0.5311
2020,33,-0.5637
2020,34,-0.5282
2020,35,-0.509
2020,36,-0.478
2020,37,-0.5422
2020,38,-0.534
2020,39,-0.5062
2020,40,-0.4836
2020,41,-0.4906
2020,42,-0.5109
2020,43,-0.4983
2020,44,-0.5447
2020,45,-0.4993
2020,46,-0.5475
2020,47,-0.4668
2020,48,-0.5131
2020,49,-0.46
2020,50,-0.5458
2020,51,-0.5201
2020,52,-0.5314
2020,53,-0.4868
2021,1,-0.5882
2021,2,-0.6218
2021,3,-0.4961
2021,4,-0.5206
2021,5,-0.4827
2021,6,-0.4625
2021,7,-0.5101
2021,8,-0.4246
2021,9,-0.4596
2021,10,-0.408
2021,11,-0.4262
2021,12,-0.4238
2021,13,-0.4153
2021,14,-0.4482
2021,15,-0.4832
2021,16,-0.5014
2021,17,-0.5159
2021,18,-0.5777
2021,19,-0.5291
2021,20,-0.4971
2021,21,-0.4399
2021,22,-0.5332
2021,23,-0.5431
2021,24,-0.5385
2021,25,-0.4958
2021,26,-0.4684
2021,27,-0.6004
2021,28,-0.5461
2021,29,-0.5205
2021,30,-0.5286
2021,31,-0.6086
2021,32,-0.533
2021,33,-0.5632
2021,34,-0.4929
2021,35,-0.5636
2021,36,-0.4997
2021,37,-0.5584
2021,38,-0.5079
2021,39,-0.4842
2021,40,-0.4842
2021,41,-0.5917
2021,42,-0.593
2021,43,-0.4904
2021,44,-0.629
2021,45,-0.573
2021,46,-0.588
2021,47,-0.5343
2021,48,-0.5331
2021,49,-0.5529
2021,50,-0.6172
2021,51,-0.5181
2021,52,-0.6305
2022,1,-0.63571
2022,2,-0.65423
2022,3,-0.65206
2022,4,-0.57847
2022,5,-0.47577
2022,6,-0.34484
2022,7,-0.41284
2022,8,-0.41625
2022,9,-0.6221
2022,10,-0.3902
2022,11,-0.26953
2022,12,-0.16989
2022,13,0.34857
2022,14,0.36007
2022,15,-0.42168
2022,16,-0.37096
2022,17,0.20751
2022,18,-0.19092
2022,19,0.29203
2022,20,0.23311
2022,21,0.55144
2022,22,0.3322
2022,23,0.3132
2022,24,1.29311
2022,25,0.81994
2022,26,1.33348
2022,27,0.00826
2022,28,0.34245
2022,29,-0.34079
2022,30,0.46761
2022,31,0.67364
2022,32,0.83701
2022,33,1.11572
2022,34,1.14751
2022,35,1.72976
2022,36,1.52858
2022,37,1.4969
2022,38,2.22862
2022,39,2.66342
2022,40,2.3713
2022,41,2.08065
2022,42,2.26846
2022,43,2.45228
2022,44,2.5596
2022,45,2.7271
2022,46,2.56248
2022,47,2.75492
2022,48,2.63129
2022,49,2.67972
2022,50,2.40921
2022,51,2.88847
2022,52,3.09629
2023,1,3.04996
2023,2,3.05377
2023,3,2.53534
2023,4,3.05787
2023,5,3.15181
2023,6,3.11081
2023,7,3.18709
2023,8,3.05419
2023,9,3.43961
2023,10,3.45508
2023,11,2.93961
2023,12,2.97544
2023,13,3.18344
2023,14,3.14959
2023,15,3.22
2023,16,3.22
2023,17,3.35422
2023,18,3.16112
2023,19,3.26587
2023,20,3.2071
2023,21,3.41223
2023,22,3.32277
2023,23,3.35208
2023,24,3.42
2023,25,3.568
2023,26,3.64079
2023,27,3.53578
2023,28,3.6361
2023,29,3.53267
2023,30,3.47004
2023,31,3.43586
2023,32,3.49531
2023,33,3.56878
2023,34,3.57522
2023,35,3.533
2023,36,3.51282
2023,37,3.60081
2023,38,3.70677
2023,39,3.69666
2023,40,3.69372
2023,41,3.64854
2023,42,3.66052
2023,43,3.63873
2023,44,3.5718
2023,45,3.59205
2023,46,3.58771
2023,47,3.5841
2023,48,3.61772
2023,49,3.37156
2023,50,3.33
2023,51,3.22402
2023,52,2.9923
2024,1,3.12854
2024,2,3.43822
2024,3,3.26294
2024,4,3.39876
2024,5,3.2002
2024,6,3.30792
2024,7,3.23452
2024,8,3.35584
2024,9,3.3624
2024,10,3.51761
2024,11,3.40048
2024,12,3.4236
2024,13,3.0866
2024,14,3.24827
2024,15,3.34117
2024,16,3.39741
2024,17,3.48266
2024,18,3.32886
2024,19,3.20125
2024,20,3.35488
2024,21,3.29701
2024,22,3.37826
2024,23,3.30086
2024,24,3.28414
2024,25,3.24341
2024,26,3.12009
2024,27,3.18534
2024,28,3.16098
2024,29,3.19184
2024,30,3.05975
2024,31,3.01463
2024,32,3.03336
2024,33,2.74878
2024,34,2.93062
2024,35,2.93286
2024,36,2.52377
2024,37,2.99571
2024,38,2.88607
2024,39,2.39953
2024,40,2.19579
2024,41,2.41
2024,42,2.34367
2024,43,2.56338
2024,44,2.2123
2024,45,2.47025
2024,46,2.1855
2024,47,2.14534
2024,48,2.3
2024,49,2.27066
2024,50,2.14128
2024,51,2.23415
2024,52,2.05397
2025,1,2.12852
2025,2,2.28482
2025,3,2.27092
2025,4,2.23925
2025,5,2.24578
2025,6,2.04561
2025,7,2.03038
2025,8,2.13167
2025,9,2.08122
2025,10,2.1334
2025,11,2.22079
2025,12,2.16133
2025,13,2.06797
2025,14,1.979853
2025,15,1.94455
2025,16,1.780578
2025,17,1.795258
2025,18,1.767912
2025,19,1.82487
2025,20,1.898473
2025,21,1.817483
2025,22,1.81714
2025,23,1.82903
2025,24,1.898835
2025,25,1.833845
2025,26,1.855474
2025,27,1.847162
2025,28,1.858403
2025,29,1.719857
2025,30,1.680562
2025,31,1.850498
2025,32,1.772133
2025,33,1.80437
2025,34,1.831557
2025,35,1.822263
2025,36,1.863127
2025,37,1.828454
2025,38,1.832985
2025,39,1.885544
2025,40,1.964307
2025,41,1.862036
2025,42,1.776654
2025,43,1.778059
2025,44,1.897663
2025,45,1.819071
2025,46,1.882912
2025,47,1.889164
2025,48,1.859735
2025,49,1.859735
2025,50,1.99529
2025,51,1.872421
2025,52,1.993337
2026,1,1.84136
2026,2,1.998642
2026,3,1.785971
2026,4,1.780148
2026,5,1.886841
2026,6,1.873441
2026,7,1.87843
2026,8,1.884436
2026,9,1.919507
2026,10,1.875099
2026,11,2.278881
2026,12,1.991177
2026,13,2.488185
2026,14,2.635802
2026,15,2.218744
2026,16,2.440507
2026,17,2.069508
2026,18,2.338525
2026,19,2.342333
2026,20,2.46039
2026,21,1.918662
2026,22,2.28363
2026,23,2.047539
2026,24,2.515091
2026,25,2.167889
2026,26,2.365438
2026,27,2.381589
2026,28,2.381589
2026,29,2.397923
2026,30,2.534023
2026,31,2.328401
2026,32,2.591939
2026,33,2.52251
2026,34,2.370512
2026,35,2.40403
2026,36,2.501246
2026,37,2.501246
2026,38,2.966771
2026,39,2.907865
2026,40,2.902118
2026,41,2.846416
2026,42,2.959094
2026,43,2.955645
2026,44,2.557699
2026,45,2.94
2026,46,2.552704
2026,47,3.01
2026,48,3.026694
2026,49,2.976728
2026,50,2.7474
2026,51,2.92
CSV;
}

function bondYieldForPeriod(array $series, int $year, int $quarter): ?array
{
    $annualRates = isset($series['annualRates']) && is_array($series['annualRates']) ? $series['annualRates'] : [];
    if (array_key_exists($year, $annualRates) && is_numeric($annualRates[$year])) {
        $partialYears = isset($series['partialYears']) && is_array($series['partialYears']) ? $series['partialYears'] : [];
        return [
            'rate' => (float)$annualRates[$year],
            'carried' => false,
            'partial' => in_array($year, $partialYears, true),
        ];
    }
    $latestYear = isset($series['latestYear']) ? (int)$series['latestYear'] : 0;
    $latestAnnualRate = $series['latestAnnualRate'] ?? null;
    if ($latestYear > 0 && $year > $latestYear && is_numeric($latestAnnualRate)) {
        return ['rate' => (float)$latestAnnualRate, 'carried' => true, 'partial' => true];
    }
    return null;
}

function addBondYieldsToEstimate(array $estimate, array $series): array
{
    $partial = false;
    $fallback = (bool)($series['fallback'] ?? false);
    $annualAverage = (bool)($series['annualAverage'] ?? false);
    foreach ($estimate['points'] as &$point) {
        if (!isset($point['year'], $point['quarter'])) {
            continue;
        }
        $yield = bondYieldForPeriod($series, (int)$point['year'], (int)$point['quarter']);
        $point['bondYield'] = $yield['rate'] ?? null;
        $point['bondYieldCarried'] = $yield['carried'] ?? false;
        $point['bondYieldPartial'] = $yield['partial'] ?? false;
        $point['bondYieldFallback'] = $fallback;
        $point['bondYieldAnnualAverage'] = $annualAverage;
        $partial = $partial || (bool)($yield['partial'] ?? false);
    }
    unset($point);
    $estimate['bondYieldSource'] = $series['source'] ?? BOND_YIELD_SOURCE;
    $estimate['bondYieldLatestDate'] = $series['latestDate'] ?? null;
    $estimate['bondYieldLatestRate'] = $series['latestRate'] ?? null;
    $estimate['bondYieldFallback'] = $fallback;
    $estimate['bondYieldAnnualAverage'] = $annualAverage;
    $warnings = isset($series['warnings']) && is_array($series['warnings']) ? $series['warnings'] : [];
    if ($partial) {
        $warnings[] = 'Renten er beregnet som årsgennemsnit af de ugentlige observationer. * markerer delvise år eller en fremført sats efter det seneste dataår; alle kvartaler i samme år bruger samme årsgennemsnit.';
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
  main { width:100%; max-width:1400px; margin:0 auto; padding:32px 20px 80px; }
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
  .card { min-width:0; background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:20px; margin-bottom:16px; }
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
  .table-scroll { max-width:100%; overflow-x:auto; }
  .estimate-table { min-width:1050px; font-size:12px; }
  .estimate-table th, .estimate-table td { padding:6px 4px; }
  .estimate-table th { white-space:normal; line-height:1.25; }
  .sale-calculator { margin-top:18px; padding-top:16px; border-top:1px solid #e2e8f0; }
  .sale-calculator label { display:block; font-size:14px; font-weight:600; margin-bottom:8px; }
  .sale-calculator-row { display:flex; gap:8px; align-items:stretch; max-width:560px; }
  .sale-calculator-row input { flex:1; min-width:0; padding:10px 12px; font-size:16px; }
  .sale-calculator-row button { flex:0 0 auto; border:0; border-radius:10px; padding:10px 18px; background:#2563eb; color:#fff; font-weight:600; cursor:pointer; }
  .sale-calculator-row button:hover { background:#1d4ed8; }
  .input-error { color:#b91c1c; }
  @media (max-width:1100px) {
    .estimate-table { min-width:0; }
    .estimate-table thead { display:none; }
    .estimate-table, .estimate-table tbody, .estimate-table tr, .estimate-table td { display:block; width:100%; }
    .estimate-table tr { margin-bottom:12px; border:1px solid #e2e8f0; border-radius:8px; overflow:hidden; }
    .estimate-table td { display:flex; justify-content:space-between; align-items:baseline; gap:16px; padding:7px 10px; text-align:right; white-space:normal; }
    .estimate-table td::before { content:attr(data-label); flex:0 1 50%; color:#64748b; font-weight:600; text-align:left; }
    .estimate-table td.num { text-align:right; }
    .estimate-table td:first-child { background:#f8fafc; font-weight:700; }
  }
  @media (max-width:600px) {
    main { padding:20px 12px 48px; }
    .card { padding:14px; }
    .kv { grid-template-columns:1fr; gap:2px; }
    .kv dd { margin-bottom:8px; }
    .sale-calculator-row { flex-direction:column; }
    .sale-calculator-row button { width:100%; }
  }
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
  <footer>Adressedata og ejendomskoblinger: Klimadatastyrelsen via Bifrost, CC BY 4.0.<br>BBR- og salgsdata: Boliga. Boligas API er uofficielt og kan ændre sig.<br>Prisstatistik til estimater: Finance Denmark via Danmarks Statistik, StatBank (BM010/BM011).<br>Rente til scenarier: Finans Danmark, ugentlig kort DKK-realkreditobligationsrente, beregnet som årsgennemsnit (data til uge 51 2026). Skatte- og rentekolonner er forenklede scenarier, ikke officielle beregninger.</footer>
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
const fmtAmount = n => n == null || n === "" || !Number.isFinite(Number(n)) ? "-" : new Intl.NumberFormat("da-DK", { maximumFractionDigits: 0 }).format(Number(n));
const fmtKr = n => n == null || n === "" || !Number.isFinite(Number(n)) ? "-" : fmtAmount(n) + " kr.";
const fmtScenarioKr = n => n == null || n === "" || !Number.isFinite(Number(n)) ? "-" : fmtAmount(n) + " kr.";
const fmtPct = n => n == null || n === "" || !Number.isFinite(Number(n)) ? "-" : new Intl.NumberFormat("da-DK", { minimumFractionDigits: 1, maximumFractionDigits: 1 }).format(Number(n)) + " %";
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
  const taxStartMonth = saleStartMonth < periodMonth("2015K1") ? periodMonth("2015K1") - 3 : saleStartMonth;
  const finalMonth = periodMonth(points[points.length - 1].period);
  const adjustmentTotalMonths = Math.max(0, finalMonth - saleStartMonth);
  const registeredSalePrice = numeric(baseline ? baseline.price : points[0].price);
  const validRegisteredSalePrice = registeredSalePrice != null && registeredSalePrice > 0 ? registeredSalePrice : null;
  const enteredPrice = numeric(salePrice);
  const validEnteredPrice = enteredPrice != null && enteredPrice > 0 ? enteredPrice : null;
  let previousAccumulated = 0;
  let previousAccumulationMonth = null;

  return points.map(p => {
    const currentPeriodMonth = periodMonth(p.period);
    const adjustmentMonthDifference = currentPeriodMonth - saleStartMonth;
    const adjustmentMonths = adjustmentMonthDifference >= 0 ? adjustmentMonthDifference : null;
    const monthDifference = currentPeriodMonth - taxStartMonth;
    const months = currentPeriodMonth < periodMonth("2015K1") || monthDifference < 0 ? null : monthDifference;
    const estimatedValue = numeric(p.price);
    const progress = adjustmentMonths == null ? null : (adjustmentTotalMonths > 0 ? Math.max(0, Math.min(1, adjustmentMonths / adjustmentTotalMonths)) : 0);
    const adjustedValue = validEnteredPrice == null || validRegisteredSalePrice == null || progress == null ? null : validRegisteredSalePrice + (validEnteredPrice - validRegisteredSalePrice) * progress;
    const estimatedTax = scenarioTax(estimatedValue);
    const adjustedTax = scenarioTax(adjustedValue);
    const taxDifference = months == null || estimatedTax == null || adjustedTax == null ? null : adjustedTax - estimatedTax;
    const rate = numeric(p.bondYield);
    let interest = null;
    let interestMonths = null;
    let accumulated = null;
    if (months != null && taxDifference != null && rate != null) {
      interestMonths = previousAccumulationMonth == null ? months : Math.max(0, currentPeriodMonth - previousAccumulationMonth);
      interest = (taxDifference + previousAccumulated) * (rate / 100) * interestMonths / 12;
      accumulated = previousAccumulated + taxDifference + interest;
      previousAccumulated = accumulated;
      previousAccumulationMonth = currentPeriodMonth;
    }
    return {
      ...p, months, adjustmentMonths, adjustedValue, estimatedTax, adjustedTax, taxDifference,
      interest, interestMonths, accumulated,
      bondYieldPartial: Boolean(p.bondYieldPartial), bondYieldFallback: Boolean(p.bondYieldFallback)
    };
  });
}

function scenarioRowsHtml(estimate, salePrice) {
  return calculateScenario(estimate, salePrice).map(p => {
    const area = numeric(p.areaSqmPrice);
    return `<tr class="${p.kind === "sale" ? "sale-baseline" : ""}">
      <td data-label="Periode">${esc(fmtPeriod(p.period))}${p.kind === "sale" ? " (registreret salg)" : ""}</td>
      <td class="num" data-label="Pris / estimat">${esc(fmtKr(p.price))}</td>
      <td class="num" data-label="Ændring">${p.changePercent != null ? esc(fmtPct(p.changePercent)) : "-"}</td>
      <td class="num" data-label="Område kr./m²">${area == null ? "-" : esc(fmt(Math.round(area)))}</td>
      <td class="num" data-label="Rente">${esc(fmtPct(p.bondYield))}${p.bondYieldPartial ? "*" : ""}</td>
      <td class="num" data-label="Måneder (skat)">${p.months == null ? "-" : esc(fmt(p.months))}</td>
      <td class="num" data-label="Måneder (salg)">${p.adjustmentMonths == null ? "-" : esc(fmt(p.adjustmentMonths))}</td>
      <td class="num" data-label="Justeret værdi">${esc(fmtScenarioKr(p.adjustedValue))}</td>
      <td class="num" data-label="Skat af estimat">${esc(fmtScenarioKr(p.estimatedTax))}</td>
      <td class="num" data-label="Skat af justeret værdi">${esc(fmtScenarioKr(p.adjustedTax))}</td>
      <td class="num" data-label="Skatteforskel">${esc(fmtScenarioKr(p.taxDifference))}</td>
      <td class="num" data-label="Rente">${esc(fmtScenarioKr(p.interest))}</td>
      <td class="num" data-label="Akkumuleret">${esc(fmtScenarioKr(p.accumulated))}</td>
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
          <input id="sale-price" name="salePrice" type="text" inputmode="decimal" value="${esc(activeSalePrice == null ? "" : fmtAmount(activeSalePrice))}" placeholder="Fx 7.500.000">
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
          <td class="num">${s.aendring != null ? esc(fmtPct(s.aendring)) : "-"}</td>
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
        <dt>Seneste renteuge</dt><dd>${esc(estimate.bondYieldLatestDate || "-")}</dd>
      </dl>
      <div class="table-scroll"><table class="estimate-table">
        <thead><tr><th>Periode</th><th class="num">Pris / estimat</th><th class="num">Ændring</th><th class="num">Område kr./m²</th><th class="num">Rente</th><th class="num">Måneder (skat)</th><th class="num">Måneder (salg)</th><th class="num">Justeret værdi</th><th class="num">Skat af estimat</th><th class="num">Skat af justeret værdi</th><th class="num">Skatteforskel</th><th class="num">Rente</th><th class="num">Akkumuleret</th></tr></thead>
        <tbody id="estimate-rows">${scenarioRowsHtml(estimate, activeSalePrice)}</tbody>
      </table></div>
      <p class="estimate-note">Prisestimat: seneste salgspris × områdets gennemsnitlige realiserede kr./m² i målperioden ÷ områdets kr./m² i salgskvartalet. Afsluttede år vises med K4, og det seneste år bruger seneste publicerede kvartal.</p>
      <p class="estimate-note">Måneder siden salg regnes fra udgangen af salgskvartalet til udgangen af hver række. Justeret værdi = registreret salgspris + (indtastet slutpris − registreret salgspris) × måneder siden salg ÷ måneder fra salg til seneste række. Den registrerede salgspris er startværdien, og den indtastede pris er slutværdien. Ved K2-salg i april 2006 og 240 måneder bliver tillægget 6/240 × forskellen i 2006K4 og 18/240 × forskellen i 2007K4. For salg før 2015 regnes hele 2015 som 12 skattemåneder; ved senere salg starter skattemånederne ved udgangen af salgskvartalet. Før 2015 vises skatteforskellen som -.</p>
      <p class="estimate-note">Renten er årsgennemsnittet af Finans Danmarks ugentlige korte DKK-realkreditobligationer, så alle kvartaler i samme år bruger samme sats. Skat = 0,51% af værdien op til 11.500.000 kr. + 1,4% af den del, der overstiger grænsen. Skatteforskel = skat af justeret værdi − skat af estimat. Med r som årsrenten omregnet fra procent til decimaltal og m som måneder siden forrige beregnede række: Rente = (skatteforskel + forrige akkumulerede værdi) × r × m/12. For første række er m månederne fra skattestart. Akkumuleret = forrige akkumulerede værdi + skatteforskel + rente. Renten beregnes derfor både af den aktuelle forskel og det tidligere akkumulerede beløb. Forskelle på 1.000 og 2.000 kr. med renter på 1% og 3% giver efter afrunding renter på 10 og 90 kr. og akkumulerede værdier på 1.010 og 3.100 kr. Procentværdier i tabellerne vises med én decimal, og beløb afrundes til nærmeste hele krone; beregningerne bruger de underliggende uafrundede værdier. * markerer delvise renteår eller fremførte satser; negative renter og fortegn følger beregningen.</p>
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
