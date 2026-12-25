<?php
/**
 * Link preview proxy for hover thumbnails (nhentai / hitomi).
 *
 * Why a server-side proxy?
 *  - Both sites are Cloudflare-protected, so the browser cannot fetch their
 *    pages directly (no CORS headers + bot challenge). "CORS" was never the
 *    real blocker: <img> tags don't need CORS, but reading the gallery page
 *    to discover the thumbnail URL does.
 *  - On top of that, this network hijacks DNS (Internet Positif). We bypass
 *    that by resolving hosts through DoH (cloudflare-dns.com JSON API) and
 *    pinning the real IP with CURLOPT_RESOLVE.
 *
 * Endpoints:
 *  ?action=resolve&u=<note link>   -> JSON { ok, img, title, info }
 *  ?action=img&u=<image url>       -> cached image bytes (same-origin, no CORS)
 *
 * Verified sources (Nov 2026):
 *  - nhentai: mirror nhentai.to mirrors real gallery ids; cover image is
 *    served by supercdn.site as /galleries/<media>/cover.webp (or thumb.webp
 *    on artist pages, first .cover anchor = newest gallery).
 *  - hitomi: gallery JSON at ltn.gold-usergeneratedcontent.net/galleries/<id>.js,
 *    thumbnails at tn.gold-usergeneratedcontent.net/webpsmalltn/<h[-1]>/<h[-3..-2]>/<hash>.webp
 *    (requires Referer: https://hitomi.la/). Artist latest work: first id of
 *    ltn.gold-usergeneratedcontent.net/n/artist/<name>-all.nozomi (big-endian
 *    int32, newest first).
 */

header('X-Content-Type-Options: nosniff');

$CACHE_DIR = __DIR__ . '/cache/preview';
$DNS_TTL   = 600;   // seconds
$RESOLVE_TTL = 3600;

foreach ([$CACHE_DIR, $CACHE_DIR . '/dns', $CACHE_DIR . '/res', $CACHE_DIR . '/img'] as $d) {
    if (!is_dir($d)) @mkdir($d, 0777, true);
}

$action = $_GET['action'] ?? '';
$raw    = $_GET['u'] ?? '';

if ($action === 'resolve') {
    header('Content-Type: application/json');
    echo json_encode(previewResolve($raw, $CACHE_DIR, $RESOLVE_TTL));
    exit;
}

if ($action === 'img') {
    serveImage($raw, $CACHE_DIR);
    exit;
}

http_response_code(400);
header('Content-Type: application/json');
echo json_encode(['ok' => false, 'error' => 'Unknown action']);

/* ------------------------------------------------------------------ */

function previewResolve($raw, $cacheDir, $ttl)
{
    $raw = trim($raw);
    if (!preg_match('~^https?://~i', $raw)) {
        return ['ok' => false, 'error' => 'not a link'];
    }

    // cache hit?
    $key = md5($raw);
    $cf  = "$cacheDir/res/$key.json";
    if (is_file($cf) && time() - filemtime($cf) < $ttl) {
        $c = json_decode((string)@file_get_contents($cf), true);
        if ($c) return $c;
    }

    $res = false;

    if (preg_match('~nhentai\.(?:net|to)/g/(\d+)~i', $raw, $m)) {
        $res = nhentaiGallery($m[1]);
    } elseif (preg_match('~nhentai\.(?:net|to)/artist/([^/?#\s]+)~i', $raw, $m)) {
        $res = nhentaiArtist(urldecode($m[1]));
    } elseif (preg_match('~hitomi\.la/galleries/(\d+)~i', $raw, $m)) {
        $res = hitomiGallery((int)$m[1]);
    } elseif (preg_match('~hitomi\.la/artist/([a-z0-9\-_.%]+?)(?:-all)?\.html~i', $raw, $m)) {
        $res = hitomiArtist(urldecode($m[1]));
    }

    if ($res === false || empty($res['ok'])) {
        $res = $res === false ? ['ok' => false, 'error' => 'unsupported link'] : $res;
    } else {
        // build same-origin image URL
        $res['img'] = 'preview.php?action=img&u=' . rawurlencode($res['src']);
        unset($res['src']);
    }

    @file_put_contents($cf, json_encode($res));
    return $res;
}

/* --- nhentai (via nhentai.to mirror) ------------------------------ */

function nhentaiGallery($id)
{
    $page = httpGet("https://nhentai.to/g/$id/");
    if ($page === null) return ['ok' => false, 'error' => 'mirror unreachable'];
    if (str_contains($page, 'Page Not Found') || str_contains($page, '404 Not Found')) {
        return ['ok' => false, 'error' => "gallery $id not found"];
    }
    return firstCoverFromPage($page, "nhentai #$id");
}

function nhentaiArtist($slug)
{
    $page = httpGet('https://nhentai.to/artist/' . rawurlencode($slug) . '/');
    if ($page === null) return ['ok' => false, 'error' => 'mirror unreachable'];
    if (str_contains($page, 'Page Not Found')) {
        return ['ok' => false, 'error' => "artist \"$slug\" not found"];
    }
    return firstCoverFromPage($page, "nhentai artist: $slug");
}

/**
 * Cover URL dari halaman nhentai.to.
 *  - Halaman gallery: cover milik sendiri ada di <div id="cover"> dengan src asli.
 *  - Halaman listing/artist: anchor `.cover` pertama = gallery terbaru,
 *    img lazy-load (data-src / data-fallbacks) atau src asli (thumb-eager).
 */
function firstCoverFromPage($html, $label)
{
    // 1. halaman gallery: cover milik gallery itu sendiri
    if (preg_match('~<div id="cover">\s*<a href="/g/\d+/\d+/">\s*<img[^>]*\ssrc="([^"]+)"[^>]*\salt="([^"]*)"~s', $html, $m)) {
        $src = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        if (isAllowedImageUrl($src)) {
            return ['ok' => true, 'src' => $src, 'title' => html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'), 'info' => $label];
        }
    }

    // 2. halaman listing/artist: anchor .cover pertama
    if (preg_match('~<a href="/g/\d+/" class="cover"[^>]*>(.{0,2500}?)</a>~s', $html, $block)) {
        $blk = $block[1];
        $src = null;
        foreach ([
            '~\sdata-src="((?:https?:)?//[^"]+)"~',
            '~\ssrc="(?!data:)((?:https?:)?//[^"]+)"~',
            '~data-fallbacks="\[&quot;((?:https?:)?//[^&]+)~',
        ] as $rx) {
            if (preg_match($rx, $blk, $s)) {
                $src = html_entity_decode($s[1], ENT_QUOTES, 'UTF-8');
                if (str_starts_with($src, '//')) $src = 'https:' . $src;
                if (isAllowedImageUrl($src)) break;
                $src = null;
            }
        }
        if ($src) {
            $title = '';
            if (preg_match('~\salt="([^"]*)"~', $blk, $t)) {
                $title = html_entity_decode($t[1], ENT_QUOTES, 'UTF-8');
            }
            return ['ok' => true, 'src' => $src, 'title' => $title, 'info' => $label];
        }
    }
    return ['ok' => false, 'error' => 'no cover found'];
}

/* --- hitomi (via gold-usergeneratedcontent.net data endpoints) ----- */

function hitomiGallery($id)
{
    $json = hitomiGalleryJson($id);
    if ($json === null) return ['ok' => false, 'error' => "gallery $id not found"];
    $hash = $json['hash'] ?? '';
    if (!preg_match('~^[0-9a-f]{64}$~', $hash)) return ['ok' => false, 'error' => 'no image hash'];
    return [
        'ok'    => true,
        'src'   => hitomiThumbUrl($hash),
        'title' => $json['title'] ?? '',
        'info'  => 'hitomi #' . $id,
    ];
}

function hitomiArtist($slug)
{
    // slug: underscores are spaces in hitomi urls
    $name = str_replace(['_', '.'], [' ', ' '], $slug);
    $name = trim(preg_replace('~\s+~', ' ', $name));
    $url  = 'https://ltn.gold-usergeneratedcontent.net/n/artist/' . rawurlencode($name) . '-all.nozomi';
    $bin  = httpGet($url, ['Referer: https://hitomi.la/', 'Range: bytes=0-3'], false);
    if ($bin === null || strlen($bin) < 4) {
        return ['ok' => false, 'error' => "artist \"$name\" not found"];
    }
    $id = unpack('N', substr($bin, 0, 4))[1];
    if (!$id) return ['ok' => false, 'error' => "artist \"$name\" is empty"];
    return hitomiGallery($id);
}

function hitomiGalleryJson($id)
{
    $body = httpGet(
        "https://ltn.gold-usergeneratedcontent.net/galleries/$id.js",
        ['Referer: https://hitomi.la/']
    );
    if ($body === null) return null;
    $body = preg_replace('~^var galleryinfo\s*=\s*~', '', trim($body));
    $data = json_decode($body, true);
    if (!is_array($data) || empty($data['files'][0]['hash'])) return null;

    $title = $data['title']['display'] ?? ($data['title'] ?? '');
    return ['hash' => $data['files'][0]['hash'], 'title' => $title];
}

/** Small thumbnail (tn) URL, format verified against live CDN. */
function hitomiThumbUrl($hash)
{
    $path = substr($hash, -1) . '/' . substr($hash, -3, -1) . '/' . $hash;
    return 'https://tn.gold-usergeneratedcontent.net/webpsmalltn/' . $path . '.webp';
}

/* --- image proxy --------------------------------------------------- */

function isAllowedImageUrl($u)
{
    $h = strtolower(parse_url($u, PHP_URL_HOST) ?? '');
    $p = parse_url($u, PHP_URL_PATH) ?? '';
    if ($h === 'supercdn.site' && preg_match('~^/galleries/\d+/(thumb|cover|1t|1)\.(?:webp|jpg|png)$~', $p)) return true;
    if ($h === 'tn.gold-usergeneratedcontent.net' && preg_match('~^/webpsmalltn/[0-9a-f]/[0-9a-f]{2}/[0-9a-f]{64}\.webp$~', $p)) return true;
    return false;
}

function serveImage($u, $cacheDir)
{
    $u = trim($u);
    if (!isAllowedImageUrl($u)) {
        http_response_code(403);
        exit;
    }
    $file = $cacheDir . '/img/' . md5($u) . '.bin';
    $data = @file_get_contents($file);
    if ($data === false) {
        $ref = str_contains($u, 'gold-usergeneratedcontent.net')
            ? 'https://hitomi.la/'
            : 'https://nhentai.to/';
        $data = httpGet($u, ["Referer: $ref"], false, 25);
        if ($data === false || strlen($data) < 32) {
            http_response_code(404);
            exit;
        }
        @file_put_contents($file, $data);
    }
    header('Cache-Control: public, max-age=604800');
    header('Content-Type: ' . sniffImageType($data));
    header('Content-Length: ' . strlen($data));
    echo $data;
    exit;
}

function sniffImageType($b)
{
    if (str_starts_with($b, "\xFF\xD8")) return 'image/jpeg';
    if (str_starts_with($b, "\x89PNG")) return 'image/png';
    if (str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP') return 'image/webp';
    if (str_starts_with($b, "\x00\x00\x00")) return 'image/avif';
    return 'application/octet-stream';
}

/* --- network helpers (DoH-bypassed) -------------------------------- */

/** DoH resolution with file cache; returns real IP or null (fallback to system DNS). */
function dohResolve($host, $cacheDir, $ttl)
{
    global $DNS_TTL;
    $f = "$cacheDir/dns/" . md5($host) . '.txt';
    if (is_file($f) && time() - filemtime($f) < $ttl) {
        return trim((string)@file_get_contents($f)) ?: null;
    }
    $ch = curl_init('https://cloudflare-dns.com/dns-query?name=' . rawurlencode($host) . '&type=A');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['accept: application/dns-json'],
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $ca = findCaBundle();
    if ($ca) {
        curl_setopt($ch, CURLOPT_CAINFO, $ca);
    } else {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    }
    $j = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    $ip = null;
    foreach ($j['Answer'] ?? [] as $a) {
        if (($a['type'] ?? 0) === 1 && filter_var($a['data'] ?? '', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = $a['data'];
            break;
        }
    }
    if ($ip) @file_put_contents($f, $ip);
    return $ip;
}

/** GET over HTTPS, pinning the real (DoH) IP. Returns body or null. */
function httpGet($url, $headers = [], $follow = true, $timeout = 15)
{
    global $CACHE_DIR;
    $host = parse_url($url, PHP_URL_HOST);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_ENCODING       => '',   // gzip/deflate
    ];
    $ca = findCaBundle();
    if ($ca) {
        $opts[CURLOPT_CAINFO] = $ca;
    } else {
        // last resort on machines without a CA bundle
        $opts[CURLOPT_SSL_VERIFYPEER] = false;
        $opts[CURLOPT_SSL_VERIFYHOST] = 0;
    }
    $ip = dohResolve($host, $GLOBALS['CACHE_DIR'], $GLOBALS['DNS_TTL']);
    if ($ip) {
        $port = strtolower(parse_url($url, PHP_URL_SCHEME) ?? '') === 'https' ? 443 : 80;
        $opts[CURLOPT_RESOLVE] = ["$host:$port:$ip"];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($body === false || $code >= 400) return null;
    return (string)$body;
}

/** Laragon ships a CA bundle; honor php.ini first, then known paths. */
function findCaBundle()
{
    foreach (['curl.cainfo', 'openssl.cafile'] as $ini) {
        $v = trim((string)ini_get($ini));
        if ($v && is_file($v)) return $v;
    }
    foreach ([__DIR__ . '/cacert.pem', 'C:/laragon/etc/ssl/cacert.pem'] as $p) {
        if (is_file($p)) return $p;
    }
    return null; // caller may then fail TLS; acceptable fallback
}
