<?php
// API dashboard statistik: memeriksa login (email + password dari file di luar public_html),
// lalu mengambil data dari Google Analytics Data API memakai service account.
// Tidak butuh Composer: tanda tangan JWT memakai ekstensi openssl bawaan PHP.

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$CFG = require __DIR__ . '/config.php';
$DEMO = getenv('STATISTIK_DEMO') === '1'; // hanya untuk uji di komputer sendiri

function keluar(int $kode, array $isi): void
{
    http_response_code($kode);
    echo json_encode($isi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function gagal(int $kode, string $pesan): void
{
    keluar($kode, ['galat' => $pesan]);
}

// ---------- cache file ----------
function folderCache(): string
{
    global $CFG;
    $dir = $CFG['cache'];
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        $dir = sys_get_temp_dir() . '/ga4-cache-' . md5(__DIR__);
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
    }
    return $dir;
}

function cacheAmbil(string $kunci, int $detik)
{
    $f = folderCache() . '/' . md5($kunci) . '.json';
    if (is_file($f) && filemtime($f) > time() - $detik) {
        return json_decode((string) file_get_contents($f), true);
    }
    return null;
}

function cacheSimpan(string $kunci, $isi): void
{
    @file_put_contents(folderCache() . '/' . md5($kunci) . '.json', json_encode($isi), LOCK_EX);
}

// ---------- HTTP ----------
function http(string $metode, string $url, array $header, ?string $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $metode,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $header,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_USERAGENT => 'statistik-irfanfauzi',
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($ch);
    $kode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false) return [0, ['error' => ['message' => $err]]];
    return [$kode, json_decode($res, true)];
}

// ---------- login ----------
// Masuk pakai email + password dari file statistik-akun.txt di luar public_html
// (baris 1 = email, baris 2 = password). Setelah masuk, cookie bertanda tangan berlaku 30 hari.
const SESI_HARI = 30;

function akun(): array
{
    global $CFG;
    $f = $CFG['akun'] ?? '';
    if ($f === '' || !is_file($f)) return ['', ''];
    $baris = preg_split('/\R/', trim((string) file_get_contents($f), "\xEF\xBB\xBF \t\r\n"));
    return [strtolower(trim($baris[0] ?? '')), trim($baris[1] ?? '')];
}

function tandaSesi(int $exp): string
{
    [$email, $sandi] = akun();
    return hash_hmac('sha256', 'statistik|' . $exp . '|' . $email, 'statistik-sesi|' . $sandi);
}

function pasangCookie(string $isi, int $exp): void
{
    setcookie('st_sesi', $isi, ['expires' => $exp, 'path' => '/statistik/', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true, 'samesite' => 'Strict']);
}

function sesiSah(): bool
{
    $c = (string) ($_COOKIE['st_sesi'] ?? '');
    [$email, $sandi] = akun();
    if ($email === '' || $sandi === '' || !preg_match('/^(\d+)\.([a-f0-9]{64})$/', $c, $m)) return false;
    return (int) $m[1] > time() && hash_equals(tandaSesi((int) $m[1]), $m[2]);
}

function ipKunci(): string
{
    return 'gagal-masuk:' . hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
}

function masuk(string $emailCoba, string $sandiCoba): void
{
    [$email, $sandi] = akun();
    if ($email === '' || $sandi === '') gagal(400, 'Akun belum dibuat. Buat file statistik-akun.txt di folder home (di luar public_html) lewat cPanel File Manager: baris 1 email, baris 2 password.');
    $gagalan = cacheAmbil(ipKunci(), 900);
    $gagalan = is_int($gagalan) ? $gagalan : 0;
    if ($gagalan >= 5) gagal(429, 'Terlalu banyak percobaan. Coba lagi 15 menit lagi.');
    $cocok = hash_equals($email, strtolower(trim($emailCoba))) & hash_equals($sandi, $sandiCoba);
    if (!$cocok) {
        cacheSimpan(ipKunci(), $gagalan + 1);
        gagal(401, 'Email atau password salah.');
    }
    $exp = time() + SESI_HARI * 86400;
    pasangCookie($exp . '.' . tandaSesi($exp), $exp);
    keluar(200, ['ok' => true]);
}

function cekLogin(): void
{
    if (!sesiSah()) gagal(401, '');
}

// ---------- Google ----------
function b64url(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function tokenGoogle(): string
{
    global $CFG;
    $c = cacheAmbil('google-token', 3000);
    if (is_string($c)) return $c;
    if (!is_file($CFG['kunci'])) gagal(500, 'File kunci Google belum diupload ke ' . $CFG['kunci'] . '. Lihat panduan pemasangan.');
    $sa = json_decode((string) file_get_contents($CFG['kunci']), true);
    if (empty($sa['private_key']) || empty($sa['client_email'])) gagal(500, 'File kunci Google tidak valid (harus file JSON service account).');
    $now = time();
    $jwt = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . b64url(json_encode([
        'iss' => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ]));
    if (!openssl_sign($jwt, $sig, $sa['private_key'], 'sha256WithRSAEncryption')) gagal(500, 'Gagal menandatangani kunci Google.');
    $jwt .= '.' . b64url($sig);
    [$kode, $res] = http('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]));
    if ($kode !== 200 || empty($res['access_token'])) gagal(502, 'Google menolak kunci: ' . ($res['error_description'] ?? $res['error'] ?? 'tidak diketahui'));
    cacheSimpan('google-token', $res['access_token']);
    return $res['access_token'];
}

// Kalau beberapa web berbagi satu properti GA4, data dipisahkan per data stream (streamId).
$STREAM = '';

function saringStream(array $req): array
{
    global $STREAM;
    if ($STREAM === '') return $req;
    $f = ['filter' => ['fieldName' => 'streamId', 'stringFilter' => ['value' => $STREAM]]];
    $req['dimensionFilter'] = isset($req['dimensionFilter']) ? ['andGroup' => ['expressions' => [$req['dimensionFilter'], $f]]] : $f;
    return $req;
}

function ga(string $properti, string $aksi, array $body): array
{
    $body = isset($body['requests']) ? ['requests' => array_map('saringStream', $body['requests'])] : saringStream($body);
    [$kode, $res] = http('POST', "https://analyticsdata.googleapis.com/v1beta/properties/$properti:$aksi", [
        'Authorization: Bearer ' . tokenGoogle(),
        'Content-Type: application/json',
    ], json_encode($body));
    if ($kode !== 200) {
        $pesan = $res['error']['message'] ?? 'tidak diketahui';
        if ($kode === 403) $pesan = 'Akun service belum diberi akses ke properti ' . $properti . ' di Google Analytics (Admin → Property access management → tambah email service account sebagai Viewer).';
        throw new RuntimeException($pesan, $kode);
    }
    return $res;
}

// Ubah respons GA menjadi baris sederhana: [{dim1: .., met1: ..}, ...]
function baris(array $laporan): array
{
    $dims = array_map(fn($h) => $h['name'], $laporan['dimensionHeaders'] ?? []);
    $mets = array_map(fn($h) => $h['name'], $laporan['metricHeaders'] ?? []);
    $out = [];
    foreach ($laporan['rows'] ?? [] as $r) {
        $o = [];
        foreach ($dims as $i => $n) $o[$n] = $r['dimensionValues'][$i]['value'] ?? '';
        foreach ($mets as $i => $n) $o[$n] = (float) ($r['metricValues'][$i]['value'] ?? 0);
        $out[] = $o;
    }
    return $out;
}

function rentang(string $mulai, string $akhir): array
{
    $a = new DateTimeImmutable($mulai);
    $b = new DateTimeImmutable($akhir);
    $hari = (int) $a->diff($b)->days + 1;
    $pb = $a->modify('-1 day');
    $pa = $pb->modify('-' . ($hari - 1) . ' days');
    return [
        ['startDate' => $mulai, 'endDate' => $akhir, 'name' => 'ini'],
        ['startDate' => $pa->format('Y-m-d'), 'endDate' => $pb->format('Y-m-d'), 'name' => 'lalu'],
    ];
}

const METRIK_RINGKAS = ['activeUsers', 'newUsers', 'sessions', 'screenPageViews', 'averageSessionDuration', 'engagementRate'];
const FILTER_KLIK = ['filter' => ['fieldName' => 'eventName', 'stringFilter' => ['value' => 'klik_link']]];

function laporanSitus(string $p, string $mulai, string $akhir): array
{
    $r = rentang($mulai, $akhir);
    $ini = [$r[0]];
    $desc = fn($m) => [['metric' => ['metricName' => $m], 'desc' => true]];
    $dim = fn(...$n) => array_map(fn($x) => ['name' => $x], $n);
    $met = fn(...$n) => array_map(fn($x) => ['name' => $x], $n);

    $b1 = ga($p, 'batchRunReports', ['requests' => [
        ['dateRanges' => $r, 'metrics' => $met(...METRIK_RINGKAS)],
        ['dateRanges' => $ini, 'dimensions' => $dim('date'), 'metrics' => $met('activeUsers', 'screenPageViews', 'averageSessionDuration'),
            'orderBys' => [['dimension' => ['dimensionName' => 'date']]]],
        ['dateRanges' => $ini, 'dimensions' => $dim('sessionDefaultChannelGroup'), 'metrics' => $met('sessions'), 'orderBys' => $desc('sessions')],
        ['dateRanges' => $ini, 'dimensions' => $dim('sessionSource', 'sessionMedium'), 'metrics' => $met('sessions'), 'orderBys' => $desc('sessions'), 'limit' => 10],
        ['dateRanges' => $ini, 'dimensions' => $dim('pagePath', 'pageTitle'), 'metrics' => $met('screenPageViews', 'activeUsers', 'userEngagementDuration'),
            'orderBys' => $desc('screenPageViews'), 'limit' => 10],
    ]]);
    [$ring, $harian, $kanal, $sumber, $halaman] = array_map('baris', $b1['reports']);

    $b2 = ga($p, 'batchRunReports', ['requests' => [
        ['dateRanges' => $r, 'dimensions' => $dim('eventName'), 'metrics' => $met('eventCount'), 'dimensionFilter' => FILTER_KLIK],
        ['dateRanges' => $ini, 'dimensions' => $dim('date'), 'metrics' => $met('eventCount'), 'dimensionFilter' => FILTER_KLIK],
        ['dateRanges' => $ini, 'dimensions' => $dim('deviceCategory'), 'metrics' => $met('activeUsers'), 'orderBys' => $desc('activeUsers')],
        ['dateRanges' => $ini, 'dimensions' => $dim('city'), 'metrics' => $met('activeUsers'), 'orderBys' => $desc('activeUsers'), 'limit' => 8],
    ]]);
    [$klikTotal, $klikHarian, $perangkat, $kota] = array_map('baris', $b2['reports']);

    // Link yang diklik: parameter link_url/link_text cocok dengan dimensi bawaan linkUrl/linkText.
    $link = [];
    try {
        $link = baris(ga($p, 'runReport', ['dateRanges' => $ini, 'dimensions' => $dim('linkUrl', 'linkText'), 'metrics' => $met('eventCount'),
            'dimensionFilter' => FILTER_KLIK, 'orderBys' => $desc('eventCount'), 'limit' => 10]));
    } catch (RuntimeException $e) {
        $link = [];
    }

    // Ringkasan: pisahkan periode ini & periode lalu (dimensi dateRange ditambahkan otomatis oleh GA).
    $per = ['ini' => array_fill_keys(METRIK_RINGKAS, 0), 'lalu' => array_fill_keys(METRIK_RINGKAS, 0)];
    foreach ($ring as $x) $per[$x['dateRange'] ?? 'ini'] = array_intersect_key($x, $per['ini']);
    foreach ($klikTotal as $x) $per[$x['dateRange'] ?? 'ini']['klik'] = $x['eventCount'];
    $per['ini']['klik'] = $per['ini']['klik'] ?? 0;
    $per['lalu']['klik'] = $per['lalu']['klik'] ?? 0;

    // Lengkapi hari yang kosong (GA tidak mengirim baris untuk hari tanpa kunjungan).
    $klikPerHari = array_column($klikHarian, 'eventCount', 'date');
    $perHari = array_column($harian, null, 'date');
    $harian = [];
    for ($d = new DateTimeImmutable($mulai); $d <= new DateTimeImmutable($akhir); $d = $d->modify('+1 day')) {
        $k = $d->format('Ymd');
        $harian[] = ($perHari[$k] ?? ['date' => $k, 'activeUsers' => 0, 'screenPageViews' => 0, 'averageSessionDuration' => 0]) + ['klik' => $klikPerHari[$k] ?? 0];
    }

    return [
        'rentang' => $r,
        'ringkasan' => $per,
        'harian' => $harian,
        'kanal' => $kanal,
        'sumber' => $sumber,
        'halaman' => $halaman,
        'link' => $link,
        'perangkat' => $perangkat,
        'kota' => $kota,
    ];
}

function realtime(string $p): array
{
    $res = ga($p, 'batchRunRealtimeReports', ['requests' => [
        ['metrics' => [['name' => 'activeUsers']], 'minuteRanges' => [['startMinutesAgo' => 29, 'endMinutesAgo' => 0]]],
        ['dimensions' => [['name' => 'unifiedScreenName']], 'metrics' => [['name' => 'screenPageViews']], 'limit' => 5,
            'orderBys' => [['metric' => ['metricName' => 'screenPageViews'], 'desc' => true]]],
    ]]);
    $tot = baris($res['reports'][0] ?? []);
    return ['aktif' => $tot[0]['activeUsers'] ?? 0, 'halaman' => baris($res['reports'][1] ?? [])];
}

// ---------- data contoh (STATISTIK_DEMO=1) ----------
function demo(string $aksi, array $situs, string $mulai, string $akhir)
{
    mt_srand(crc32($situs['id'] ?? 'x'));
    $skala = mt_rand(20, 120);
    if ($aksi === 'realtime') return ['aktif' => mt_rand(0, 6), 'halaman' => [['unifiedScreenName' => 'Irfan Fauzi · IT Infrastructure', 'screenPageViews' => 4], ['unifiedScreenName' => 'Cara Bersihkan Website dari Judol', 'screenPageViews' => 2]]];
    $r = rentang($mulai, $akhir);
    $harian = [];
    for ($d = new DateTimeImmutable($mulai); $d <= new DateTimeImmutable($akhir); $d = $d->modify('+1 day')) {
        $u = max(0, (int) ($skala * (0.6 + 0.4 * sin($d->format('z') / 3)) + mt_rand(-10, 10)));
        $harian[] = ['date' => $d->format('Ymd'), 'activeUsers' => $u, 'screenPageViews' => (int) ($u * 2.3), 'averageSessionDuration' => mt_rand(40, 200), 'klik' => (int) ($u * 0.4)];
    }
    $sum = fn($k) => array_sum(array_column($harian, $k));
    $ini = ['activeUsers' => $sum('activeUsers'), 'newUsers' => (int) ($sum('activeUsers') * .8), 'sessions' => (int) ($sum('activeUsers') * 1.2), 'screenPageViews' => $sum('screenPageViews'), 'averageSessionDuration' => 96.4, 'engagementRate' => 0.61, 'klik' => $sum('klik')];
    if ($aksi === 'semua') return ['ini' => $ini, 'lalu' => array_map(fn($v) => $v * 0.85, $ini)];
    return [
        'rentang' => $r,
        'ringkasan' => ['ini' => $ini, 'lalu' => array_map(fn($v) => $v * 0.85, $ini)],
        'harian' => $harian,
        'kanal' => [['sessionDefaultChannelGroup' => 'Organic Search', 'sessions' => 420], ['sessionDefaultChannelGroup' => 'Direct', 'sessions' => 260], ['sessionDefaultChannelGroup' => 'Organic Social', 'sessions' => 180], ['sessionDefaultChannelGroup' => 'Referral', 'sessions' => 40], ['sessionDefaultChannelGroup' => 'Unassigned', 'sessions' => 12]],
        'sumber' => [['sessionSource' => 'google', 'sessionMedium' => 'organic', 'sessions' => 410], ['sessionSource' => '(direct)', 'sessionMedium' => '(none)', 'sessions' => 260], ['sessionSource' => 'instagram', 'sessionMedium' => 'bio', 'sessions' => 120], ['sessionSource' => 'whatsapp', 'sessionMedium' => 'chat', 'sessions' => 44], ['sessionSource' => 'l.facebook.com', 'sessionMedium' => 'referral', 'sessions' => 16]],
        'halaman' => [['pagePath' => '/', 'pageTitle' => 'Irfan Fauzi · IT Infrastructure, Web & Aplikasi', 'screenPageViews' => 640, 'activeUsers' => 410, 'userEngagementDuration' => 30500], ['pagePath' => '/ebook/bersihkan-website-dari-judol/', 'pageTitle' => 'Cara Bersihkan Website dari Judol + Cegah Terulang · Irfan Fauzi', 'screenPageViews' => 380, 'activeUsers' => 300, 'userEngagementDuration' => 41000], ['pagePath' => '/karya/app-masjid/', 'pageTitle' => 'Aplikasi Masjid · Irfan Fauzi', 'screenPageViews' => 120, 'activeUsers' => 90, 'userEngagementDuration' => 5400]],
        'link' => [['linkUrl' => 'https://wa.me/6282124038826', 'linkText' => 'Terbuka untuk proyek', 'eventCount' => 64], ['linkUrl' => 'https://lynk.id/ayyubiid/6dkvyknw7x9j', 'linkText' => 'Beli ebook di Lynk', 'eventCount' => 41], ['linkUrl' => 'https://irfanfauzi.web.id/ebook/', 'linkText' => 'Ebook', 'eventCount' => 30]],
        'perangkat' => [['deviceCategory' => 'mobile', 'activeUsers' => 520], ['deviceCategory' => 'desktop', 'activeUsers' => 230], ['deviceCategory' => 'tablet', 'activeUsers' => 12]],
        'kota' => [['city' => 'Depok', 'activeUsers' => 180], ['city' => 'Jakarta', 'activeUsers' => 150], ['city' => 'Bogor', 'activeUsers' => 70], ['city' => '(not set)', 'activeUsers' => 30]],
    ];
}

// ---------- rute ----------
// Sebagian hosting membuang query string dan isi POST (misalnya karena pengalihan). Karena itu statistik.js
// mengirim aksi & datanya di header X-Aksi dan X-Data (base64 JSON), yang tetap terbawa. Isi POST,
// JSON, dan query string tetap diterima sebagai cadangan.
$dariHeader = [];
if (isset($_SERVER['HTTP_X_AKSI'])) {
    $d = json_decode((string) base64_decode((string) ($_SERVER['HTTP_X_DATA'] ?? ''), true), true);
    $dariHeader = (is_array($d) ? $d : []) + ['aksi' => (string) $_SERVER['HTTP_X_AKSI']];
    $dariHeader['aksi'] = (string) $_SERVER['HTTP_X_AKSI'];
}
$IN = json_decode((string) file_get_contents('php://input'), true);
$sumber = [$dariHeader, is_array($IN) ? $IN : [], $_POST, $_GET];
parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $q); $sumber[] = $q;
const AKSI = ['situs', 'laporan', 'realtime', 'semua', 'masuk', 'keluar', 'cek'];
$aksiMentah = [];
$P = [];
foreach ($sumber as $p) {
    $a = is_string($p['aksi'] ?? null) ? $p['aksi'] : '';
    $aksiMentah[] = $a;
    $bersih = preg_replace('/[^a-z]/', '', strtolower($a));
    if (in_array($bersih, AKSI, true)) { $P = array_map(fn($v) => is_string($v) ? trim($v) : $v, $p); $P['aksi'] = $bersih; break; }
}
$cekDiminta = ($P['aksi'] ?? '') === 'cek' || ($_GET['cek'] ?? '') === '1' || strpos((string) ($_SERVER['QUERY_STRING'] ?? ''), 'cek=1') !== false;
$_GET = $P;

// Cek cepat tanpa login: menampilkan apa yang benar-benar diterima server (tidak berisi rahasia).
if ($cekDiminta) {
    keluar(200, ['metode' => $_SERVER['REQUEST_METHOD'] ?? null, 'aksi_diterima' => $aksiMentah, 'query_string' => $_SERVER['QUERY_STRING'] ?? null,
        'header_x_aksi' => $_SERVER['HTTP_X_AKSI'] ?? null, 'akun_ada' => akun()[0] !== '', 'php' => PHP_VERSION]);
}
if (($P['aksi'] ?? '') === 'masuk') masuk(is_string($P['email'] ?? null) ? $P['email'] : '', is_string($P['sandi'] ?? null) ? $P['sandi'] : '');
if (($P['aksi'] ?? '') === 'keluar') { pasangCookie('', time() - 3600); keluar(200, ['ok' => true]); }
cekLogin();
$aksi = (string) ($_GET['aksi'] ?? '');
$daftar = $CFG['situs'];

if ($aksi === 'situs') {
    keluar(200, ['situs' => array_map(fn($s) => ['id' => $s['id'], 'nama' => $s['nama'], 'domain' => $s['domain'], 'siap' => $s['properti'] !== '' || $DEMO], $daftar)]);
}

$tgl = '/^\d{4}-\d{2}-\d{2}$/';
$mulai = $_GET['mulai'] ?? '';
$akhir = $_GET['akhir'] ?? '';
if (in_array($aksi, ['laporan', 'semua'], true) && (!preg_match($tgl, $mulai) || !preg_match($tgl, $akhir) || $mulai > $akhir)) gagal(400, 'Tanggal tidak valid.');

$cariSitus = function (string $id) use ($daftar, $DEMO) {
    foreach ($daftar as $s) if ($s['id'] === $id) {
        if ($s['properti'] === '' && !$DEMO) gagal(400, 'ID Properti GA4 untuk ' . $s['nama'] . ' belum diisi di statistik/config.php.');
        $GLOBALS['STREAM'] = (string) ($s['stream'] ?? '');
        return $s;
    }
    gagal(404, 'Web tidak ditemukan.');
};

try {
    if ($aksi === 'laporan') {
        $s = $cariSitus($_GET['situs'] ?? '');
        if ($DEMO) keluar(200, demo('laporan', $s, $mulai, $akhir));
        $kunci = "laporan:{$s['properti']}:$STREAM:$mulai:$akhir";
        $data = cacheAmbil($kunci, $CFG['cache_menit'] * 60);
        if ($data === null) { $data = laporanSitus($s['properti'], $mulai, $akhir); $data['diambil'] = date('c'); cacheSimpan($kunci, $data); }
        keluar(200, $data);
    }
    if ($aksi === 'realtime') {
        $s = $cariSitus($_GET['situs'] ?? '');
        if ($DEMO) keluar(200, demo('realtime', $s, '', ''));
        $kunci = "realtime:{$s['properti']}:$STREAM";
        $data = cacheAmbil($kunci, 60);
        if ($data === null) { $data = realtime($s['properti']); cacheSimpan($kunci, $data); }
        keluar(200, $data);
    }
    if ($aksi === 'semua') {
        $hasil = [];
        foreach ($daftar as $s) {
            if ($s['properti'] === '' && !$DEMO) { $hasil[] = ['id' => $s['id'], 'siap' => false]; continue; }
            $STREAM = (string) ($s['stream'] ?? '');
            try {
                if ($DEMO) { $per = demo('semua', $s, $mulai, $akhir); }
                else {
                    $kunci = "semua:{$s['properti']}:$STREAM:$mulai:$akhir";
                    $per = cacheAmbil($kunci, $CFG['cache_menit'] * 60);
                    if ($per === null) {
                        $b = ga($s['properti'], 'batchRunReports', ['requests' => [
                            ['dateRanges' => rentang($mulai, $akhir), 'metrics' => array_map(fn($x) => ['name' => $x], METRIK_RINGKAS)],
                            ['dateRanges' => rentang($mulai, $akhir), 'dimensions' => [['name' => 'eventName']], 'metrics' => [['name' => 'eventCount']], 'dimensionFilter' => FILTER_KLIK],
                        ]]);
                        $per = ['ini' => ['klik' => 0], 'lalu' => ['klik' => 0]];
                        foreach (baris($b['reports'][0]) as $x) $per[$x['dateRange'] ?? 'ini'] = array_intersect_key($x, array_flip(METRIK_RINGKAS)) + ['klik' => 0];
                        foreach (baris($b['reports'][1]) as $x) $per[$x['dateRange'] ?? 'ini']['klik'] = $x['eventCount'];
                        cacheSimpan($kunci, $per);
                    }
                }
                $hasil[] = ['id' => $s['id'], 'siap' => true] + $per;
            } catch (RuntimeException $e) {
                $hasil[] = ['id' => $s['id'], 'siap' => true, 'galat' => $e->getMessage()];
            }
        }
        keluar(200, ['situs' => $hasil]);
    }
} catch (RuntimeException $e) {
    gagal(502, 'Google Analytics: ' . $e->getMessage());
}

gagal(400, 'Permintaan tidak dikenali server (metode ' . ($_SERVER['REQUEST_METHOD'] ?? '?') . ', aksi diterima: ' . implode(' | ', array_map(fn($x) => $x === '' ? '-' : $x, $aksiMentah)) . ').');
