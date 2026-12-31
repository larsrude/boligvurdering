<?php
/**
 * bolighistorik.php – selvstændigt PHP-script: adresseautocomplete (DAWA)
 * + fuld salgshistorik (Boliga) for den valgte adresse.
 *
 * Indhold:
 *   ?action=page             -> HTML-siden (default, bruges når scriptet åbnes direkte)
 *   ?action=autocomplete&q=.. -> adresseforslag (proxy mod DAWA)
 *   ?action=history&vejnavn=..&husnr=..&postnr=.. -> salgs-/vurderingshistorik (proxy mod Boliga)
 *
 * Opsætning: læg filen på din hjemmeside og åbn den i browseren.
 * Kræver PHP 7.4+ med cURL-udvidelsen (anbefalet) ELLER allow_url_fopen=1.
 * Valgfrit: SDFI gratis token til DAWA i produktion (se DAWA_TOKEN herunder).
 */

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0'); // vis ikke fejl i produktion

// ------------------------- KONFIGURATION -------------------------
const DAWA_BASE   = 'https://api.dataforsyningen.dk/autocomplete';
const BOLIGA_BASE = 'https://api.boliga.dk/api/v2';
const DAWA_TOKEN  = '';      // valgfri SDFI-token, fx 'abcd1234' (bestilles gratis hos SDFI)
const CACHE_TTL   = 86400;   // cache upstream-svar 24 timer
const UA          = 'MinBolighistorik/1.0 (kontakt: din@mail.dk)'; // vær god mod API'erne
// -----------------------------------------------------------------

$action = $_GET['action'] ?? 'page';

try {
    if ($action === 'autocomplete') {
        handleAutocomplete();
    } elseif ($action === 'history') {
        handleHistory();
    } else {
        renderPage();
    }
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $e->getMessage()]);
}

/* ============================ HANDLERS ============================ */

function handleAutocomplete(): void
{
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) < 2) {
        echo json_encode([]);
        return;
    }
    $params = http_build_query([
        'q'        => $q,
        'caretpos' => mb_strlen($q),
        'fuzzy'    => 'true',
        'per_side' => 8,
    ]);
    if (DAWA_TOKEN !== '') {
        $params .= '&token=' . urlencode(DAWA_TOKEN);
    }
    echo httpGetJson(DAWA_BASE . '?' . $params, 'dawa_ac_' . md5($params));
}

function handleHistory(): void
{
    header('Content-Type: application/json; charset=utf-8');

    $vejnavn = trim((string)($_GET['vejnavn'] ?? ''));
    $husnr   = trim((string)($_GET['husnr'] ?? ''));
    $postnr  = preg_replace('/\D/', '', (string)($_GET['postnr'] ?? ''));

    if ($vejnavn === '' || $husnr === '' || strlen($postnr) !== 4) {
        throw new RuntimeException('Ugyldige adresseparametre (kræver vejnavn, husnr og postnr).');
    }
    $street = $vejnavn . ' ' . $husnr;

    // Trin 1: find boligens estateId blandt solgte boliger.
    // NB: Boliga-API'et er uofficielt/udokumenteret - parameternavne kan aendre sig.
    $searchUrl = BOLIGA_BASE . '/sold/search/results?' . http_build_query([
        'street'      => $street,
        'zipcodeFrom' => $postnr,
        'zipcodeTo'   => $postnr,
        'pageSize'    => 50,
    ]);
    $searchRes = httpGetJson($searchUrl, 'boliga_s_' . md5($searchUrl));

    $rows = $searchRes['results'] ?? ($searchRes['data']['results'] ?? []);
    $match = null;
    $needle = mb_strtolower($street);
    foreach ($rows as $row) {
        $addr = mb_strtolower(($row['address'] ?? '') . ' ' . ($row['zip_code'] ?? ''));
        if (str_contains($addr, $needle)) {
            if ($match === null) {
                $match = $row;
            }
            if (mb_strtolower($row['address']) === $needle) {
                $match = $row;
                break;
            }
        }
    }
    if ($match === null) {
        // Adressen er aldrig solgt via Boliga - returner tomt, ikke fejl.
        echo json_encode(['found' => false, 'sales' => [], 'valuations' => []]);
        return;
    }

    $estateId = (int)($match['estateId'] ?? $match['estate_id'] ?? 0);

    // Trin 2: fuld historik for ejendommen (salg + vurderinger).
    $estate = null;
    if ($estateId > 0) {
        $estateUrl = BOLIGA_BASE . '/estate/' . $estateId;
        $estate = httpGetJson($estateUrl, 'boliga_e_' . $estateId, 3600); // cache 1 time
    }

    // Boliga skifter feltnavne indimellem - proev de kendte varianter.
    $sales = $estate['sales'] ?? $estate['soldData'] ?? $estate['data']['sales'] ?? null;
    $vals  = $estate['valuations'] ?? $estate['evaluationData'] ?? $estate['data']['valuations'] ?? [];

    // Fallback: mindst seneste salg fra soegesvaret, hvis estate-endpointet fejlede.
    if (!is_array($sales) || $sales === []) {
        $sales = [[
            'dato'     => substr((string)($match['sold_date'] ?? ($match['date'] ?? '')), 0, 10),
            'pris'     => $match['price'] ?? null,
            'krM2'     => $match['price_per_sqm'] ?? null,
            'type'     => $match['sale_type'] ?? null,
            'aendring' => $match['change_percent'] ?? null,
        ]];
    }

    // Normaliser til ét format til frontend
    $salesNorm = array_map(static function (array $s): array {
        return [
            'dato'     => substr((string)($s['dato'] ?? $s['date'] ?? $s['sold_date'] ?? ''), 0, 10),
            'pris'     => $s['pris'] ?? $s['price'] ?? null,
            'krM2'     => $s['krM2'] ?? $s['price_per_sqm'] ?? $s['sqmPrice'] ?? null,
            'type'     => $s['type'] ?? $s['sale_type'] ?? null,
            'aendring' => $s['aendring'] ?? $s['change_percent'] ?? null,
        ];
    }, is_array($sales) ? $sales : []);

    $valsNorm = array_map(static function (array $v): array {
        return [
            'aar'            => $v['aar'] ?? $v['year'] ?? $v['valuationYear'] ?? null,
            'ejendomsvaerdi' => $v['ejendomsvaerdi'] ?? $v['propertyValue'] ?? $v['value'] ?? null,
            'grundvaerdi'    => $v['grundvaerdi'] ?? $v['landValue'] ?? null,
        ];
    }, is_array($vals) ? $vals : []);

    usort($salesNorm, fn($a, $b) => strcmp($b['dato'] ?? '', $a['dato'] ?? ''));
    usort($valsNorm, fn($a, $b) => ($b['aar'] ?? 0) <=> ($a['aar'] ?? 0));

    echo json_encode([
        'found'     => true,
        'estateId'  => $estateId,
        'info'      => [
            'adresse'   => $street . ', ' . $postnr . ' ' . ($match['city'] ?? ''),
            'boligtype' => propertyTypeName($match['propertyType'] ?? ($match['property_type'] ?? null)),
            'areal'      => $match['size'] ?? $match['boligareal'] ?? null,
            'byggeaar'   => $match['buildYear'] ?? $match['build_year'] ?? null,
            'rum'        => $match['rooms'] ?? null,
        ],
        'sales'      => $salesNorm,
        'valuations' => $valsNorm,
    ], JSON_UNESCAPED_UNICODE);
}

function propertyTypeName($t): ?string
{
    if ($t === null) return null;
    $map = [1 => 'Villa', 2 => 'Rækkehus', 3 => 'Lejlighed', 4 => 'Sommerhus', 5 => 'Andelsbolig'];
    return $map[(int)$t] ?? ('Type ' . $t);
}

/* ======================= HTTP + CACHE ======================= */

function httpGetJson(string $url, string $cacheKey, int $ttl = CACHE_TTL)
{
    $cachePath = sys_get_temp_dir() . '/bolighist_' . $cacheKey . '.json';
    if ($ttl > 0 && is_file($cachePath) && (time() - filemtime($cachePath)) < $ttl) {
        $cached = file_get_contents($cachePath);
        if ($cached !== false) return json_decode($cached, true);
    }

    $body = curlFetch($url);

    if ($ttl > 0 && $body !== false) {
        @file_put_contents($cachePath, $body);
    }
    return json_decode($body, true);
}

function curlFetch(string $url): string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERAGENT      => UA,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new RuntimeException('Netværksfejl: ' . $err);
        if ($code >= 400) throw new RuntimeException('Upstream returnerede HTTP ' . $code . ' for ' . parse_url($url, PHP_URL_PATH));
        return (string)$body;
    }

    // Fallback: allow_url_fopen
    $ctx = stream_context_create(['http' => [
        'timeout' => 15,
        'header'  => "User-Agent: " . UA . "\r\nAccept: application/json\r\n",
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        throw new RuntimeException('Kunne ikke hente ' . parse_url($url, PHP_URL_PATH) . ' (tjek cURL/allow_url_fopen)');
    }
    return $body;
}

/* ============================ FRONTEND ============================ */

function renderPage(): void
{
    header('Content-Type: text/html; charset=utf-8');
    $self = htmlspecialchars($_SERVER['PHP_SELF']);
    ?><!doctype html>
<html lang="da">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Bolighistorik</title>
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
  ul.suggestions li { padding:10px 14px; cursor:pointer; font-size:14px; }
  ul.suggestions li:hover, ul.suggestions li.active { background:#eff6ff; }
  .notice { padding:12px 14px; border-radius:10px; font-size:13px; margin-bottom:20px; line-height:1.5; background:#dbeafe; color:#1e3a8a; }
  .notice.error { background:#fee2e2; color:#7f1d1d; }
  .card { background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:20px; margin-bottom:16px; }
  .card h2 { font-size:17px; margin:0 0 12px; }
  table { width:100%; border-collapse:collapse; font-size:14px; }
  th { text-align:left; color:#64748b; font-weight:600; padding:8px; border-bottom:2px solid #e2e8f0; white-space:nowrap; }
  td { padding:8px; border-bottom:1px solid #f1f5f9; }
  .num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
  .loading { color:#64748b; font-size:14px; padding:12px 0; }
  .kv { display:grid; grid-template-columns:max-content 1fr; gap:4px 16px; font-size:14px; }
  .kv dt { color:#64748b; } .kv dd { margin:0; font-weight:600; }
</style>
</head>
<body>
<main>
  <h1>Bolighistorik</h1>
  <p class="sub">Indtast en adresse og se ejendommens fulde salgs- og vurderingshistorik.</p>

  <div class="search">
    <input id="q" type="text" placeholder="Begynd at skrive en adresse, fx &quot;Kaj Munks Vej 10, 8600&quot;" autocomplete="off" autofocus>
    <ul class="suggestions" id="sug" hidden></ul>
  </div>

  <div id="notice"></div>
  <div id="result"></div>
</main>
<script>
"use strict";
const SELF = <?= json_encode($self) ?>;
const sug = document.getElementById("sug"), q = document.getElementById("q"),
      resultEl = document.getElementById("result"), noticeEl = document.getElementById("notice");
let items = [], active = -1, timer = null;

const fmt = n => n == null ? "-" : new Intl.NumberFormat("da-DK").format(n);
const fmtKr = n => n == null ? "-" : new Intl.NumberFormat("da-DK").format(n) + " kr.";

q.addEventListener("input", () => {
  clearTimeout(timer);
  const text = q.value.trim();
  if (text.length < 2) { sug.hidden = true; return; }
  timer = setTimeout(async () => {
    try {
      const r = await fetch(SELF + "?action=autocomplete&q=" + encodeURIComponent(text));
      items = await r.json(); active = -1;
      if (!Array.isArray(items) || !items.length) { sug.hidden = true; return; }
      sug.innerHTML = items.map((s,i) => `<li data-i="${i}">${s.tekst}<span style="font-size:11px;color:#64748b;margin-left:8px">${s.type||""}</span></li>`).join("");
      sug.hidden = false;
    } catch (e) { sug.hidden = true; notice("Adresseopslag fejlede: " + e.message, "error"); }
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

function pick(s) {
  if (!s) return;
  sug.hidden = true;
  q.value = s.tekst;
  loadHistory(s);
}

async function loadHistory(s) {
  noticeEl.innerHTML = "";
  resultEl.innerHTML = `<div class="loading">Henter historik for ${s.tekst} …</div>`;
  const a = s.adgangsadresse || {};
  try {
    const url = `${SELF}?action=history&vejnavn=${encodeURIComponent(a.vejnavn||"")}&husnr=${encodeURIComponent(a.husnr||"")}&postnr=${encodeURIComponent(a.postnr||"")}`;
    const r = await fetch(url);
    const data = await r.json();
    if (data.error) throw new Error(data.error);
    render(s.tekst, data);
  } catch (e) {
    resultEl.innerHTML = "";
    notice("Kunne ikke hente historik: " + e.message, "error");
  }
}

function notice(text, cls) { noticeEl.innerHTML = `<div class="notice ${cls||""}">${text}</div>`; }

function render(title, data) {
  if (!data.found) {
    resultEl.innerHTML = `<div class="card"><h2>${title}</h2><p>Ingen registrerede salg for adressen.</p></div>`;
    return;
  }
  const i = data.info || {};
  resultEl.innerHTML = `
    <div class="card">
      <h2>${i.adresse || title}</h2>
      <dl class="kv">
        <dt>Ejendomstype</dt><dd>${i.boligtype||"-"}</dd>
        <dt>Boligareal</dt><dd>${i.areal ? i.areal+" m²" : "-"}</dd>
        <dt>Byggeår</dt><dd>${i.byggeaar||"-"}</dd>
        <dt>Rum</dt><dd>${i.rum ?? "-"}</dd>
        ${data.estateId ? `<dt>Boliga estateId</dt><dd>${data.estateId}</dd>` : ""}
      </dl>
    </div>
    <div class="card">
      <h2>Salgshistorik</h2>
      ${data.sales.length ? `<table>
        <thead><tr><th>Dato</th><th class="num">Pris</th><th class="num">kr./m²</th><th>Type</th><th class="num">Forskel vs. bud</th></tr></thead>
        <tbody>${data.sales.map(s => `<tr>
          <td>${s.dato||"-"}</td>
          <td class="num">${fmtKr(s.pris)}</td>
          <td class="num">${s.krM2!=null ? fmt(Math.round(s.krM2)) : "-"}</td>
          <td>${s.type||"-"}</td>
          <td class="num">${s.aendring!=null ? String(s.aendring).replace(".", ",")+" %" : "-"}</td>
        </tr>`).join("")}</tbody>
      </table>` : `<p>Ingen registrerede salg.</p>`}
    </div>
    ${data.valuations.length ? `<div class="card">
      <h2>Offentlige vurderinger</h2>
      <table>
        <thead><tr><th>År</th><th class="num">Ejendomsværdi</th><th class="num">Grundværdi</th></tr></thead>
        <tbody>${data.valuations.map(v => `<tr>
          <td>${v.aar||"-"}</td>
          <td class="num">${fmtKr(v.ejendomsvaerdi)}</td>
          <td class="num">${fmtKr(v.grundvaerdi)}</td>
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
