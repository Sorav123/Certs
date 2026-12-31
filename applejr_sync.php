<?php
/**
 * AppleJr Sync Script — fixed
 *
 * Scrapes applejr.net for ESign, KSign, Scarlet plists and Cert zips,
 * re-encrypts P12 certs with the configured password, and pushes new or
 * changed files to GitHub. Run it from cron so new AppleJr certificates
 * and ESign/KSign options are added automatically, for example hourly:
 *
 *   7 * * * * flock -n /tmp/applejr_sync.lock /usr/bin/php /path/to/applejr_sync.php >> /path/to/cron.log 2>&1
 *
 * Optional config (applejr_sync_config.php or environment):
 *   delete_stale / GH_DELETE_STALE=1
 *       Also delete repo files that are no longer listed on applejr.net,
 *       so the repo exactly mirrors AppleJr. Off by default because it
 *       deletes files; turn it on only if the repo folders are managed
 *       solely by this script. A section is never cleaned when its
 *       scrape found no cards.
 *   dry_run / GH_DRY_RUN=1
 *       Log what would be pushed/deleted without changing GitHub.
 *
 * Requirements: PHP 8.x, curl, zip, openssl, dom extensions
 */

// ─── Config: env vars first, config file as fallback ─────────────────────────
$cfg = [];
$cfgFile = __DIR__ . '/applejr_sync_config.php';
if (file_exists($cfgFile)) {
    $fileCfg = require $cfgFile;
    if (is_array($fileCfg)) $cfg = $fileCfg;
}

function cfgGet(array $cfg, string $key, string $env, string $default = ''): string
{
    $v = getenv($env);
    if ($v !== false && $v !== '') return $v;
    return isset($cfg[$key]) && $cfg[$key] !== '' ? (string)$cfg[$key] : $default;
}

function cfgBool(array $cfg, string $key, string $env, bool $default = false): bool
{
    $v = getenv($env);
    if ($v !== false && $v !== '') {
        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }
    return isset($cfg[$key]) ? (bool)$cfg[$key] : $default;
}

define('GITHUB_TOKEN',   cfgGet($cfg, 'github_token',    'GH_TOKEN'));
define('GITHUB_OWNER',   cfgGet($cfg, 'github_owner',    'GH_OWNER',   'Sorav123'));
define('GITHUB_REPO',    cfgGet($cfg, 'github_repo',     'GH_REPO',    'Certs'));
define('GITHUB_BRANCH',  cfgGet($cfg, 'github_branch',   'GH_BRANCH',  'main'));

define('SITE_URL',       cfgGet($cfg, 'site_url',        'GH_SITE',    'https://applejr.net'));
define('NEW_PASSWORD',   cfgGet($cfg, 'new_password',    'GH_NEWPASS', 'godripyt'));
define('SOURCE_LINK',    cfgGet($cfg, 'source_link',     'GH_SOURCE',  'https://hindipanchangtoday.com/hpt-tool'));
define('DELETE_STALE',   cfgBool($cfg, 'delete_stale',   'GH_DELETE_STALE', false));
define('DRY_RUN',        cfgBool($cfg, 'dry_run',        'GH_DRY_RUN', false));

$candidates = getenv('GH_PASSWORDS');
define('PASS_CANDIDATES', $candidates !== false && $candidates !== ''
    ? array_map('trim', explode(',', $candidates))
    : (isset($cfg['password_candidates']) ? $cfg['password_candidates'] : ['1', 'AppleP12.com', 'applejr.net']));

$statePath = getenv('GH_STATE') ?: ($cfg['state_file'] ?? (__DIR__ . '/applejr_sync_state.json'));
define('STATE_FILE', $statePath);

// folder → section id on applejr.net, filename prefix, file extension
define('SECTIONS', [
    'Esign'   => ['id' => 'cat-esign',       'heading' => 'ESign iOS Installer',   'prefix' => 'Esign_',   'ext' => 'plist'],
    'Ksign'   => ['id' => 'cat-zsign',       'heading' => 'KSign iOS Installer',   'prefix' => 'Ksign_',   'ext' => 'plist'],
    'Scarlet' => ['id' => 'cat-scarlet',     'heading' => 'Scarlet iOS Installer', 'prefix' => 'Scarlet_', 'ext' => 'plist'],
    'Certs'   => ['id' => 'cat-certificate', 'heading' => 'iOS Signing Certificates', 'prefix' => '',    'ext' => 'zip'],
]);

// ─── Bootstrap ────────────────────────────────────────────────────────────────
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', sys_get_temp_dir() . '/applejr_errors.log');
ini_set('max_execution_time', 300);

if (!GITHUB_TOKEN && !DRY_RUN) {
    logMsg('ERROR: GitHub token missing (set GH_TOKEN or github_token in applejr_sync_config.php). Nothing can be pushed.');
    exit(1);
}

$state = loadState();

$html = fetchUrl(SITE_URL);
if (!$html) {
    logMsg('Failed to fetch homepage');
    exit(1);
}

$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);
$xpath = new DOMXPath($dom);

$total = 0;

foreach (SECTIONS as $folder => $section) {
    $node = findSectionNode($xpath, $section['id'], $section['heading']);
    if (!$node) {
        logMsg("Section #{$section['id']} ({$section['heading']}) not found, skipping");
        continue;
    }

    $cards = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " card ")]', $node);
    logMsg('[' . strtoupper($folder) . "] Found {$cards->length} entries");

    $seenPaths = [];

    foreach ($cards as $card) {
        $rawName = trim($xpath->evaluate('string(.//h3)', $card));
        $dnsName = trim($xpath->evaluate('string(.//*[contains(concat(" ", normalize-space(@class), " "), " dns-name ")])', $card));
        $meta    = trim($xpath->evaluate('string(.//small[contains(concat(" ", normalize-space(@class), " "), " meta ")])', $card));
        $link    = extractCardLink($xpath, $card);

        if (!$link) {
            logMsg("  [SKIP] {$rawName}: no install/download link found");
            continue;
        }

        $provider = extractProvider($rawName, $dnsName, $meta);

        if ($folder === 'Certs') {
            $certName = isGenericName($rawName) ? $provider : cleanName($rawName);
            if ($certName === '') {
                logMsg('  [SKIP] cert card with no readable name');
                continue;
            }
            $destPath = 'Certs/' . sanitizeFilename($certName) . '.zip';
            $seenPaths[] = $destPath;
            try {
                if (processCertZip($link, $certName, $destPath)) $total++;
            } catch (\Throwable $e) {
                logMsg("  [ERR] {$certName}: " . $e->getMessage());
            }
        } else {
            if ($provider === '') {
                // Never create a blank "Esign_.plist" again.
                logMsg("  [SKIP] {$rawName}: provider name not found (dns-name: '{$dnsName}', meta: '{$meta}')");
                continue;
            }
            $destPath = $folder . '/' . $section['prefix'] . sanitizeFilename($provider) . '.plist';
            $seenPaths[] = $destPath;
            if (processPlist($link, $provider, $destPath)) $total++;
        }
    }

    if (DELETE_STALE && $cards->length > 0 && $seenPaths) {
        deleteStaleFiles($folder, $section['ext'], $seenPaths);
    }
}

logMsg("Done. {$total} files added/updated this run.");

// ─── Card parsing ─────────────────────────────────────────────────────────────

function findSectionNode(DOMXPath $xpath, string $id, string $heading): ?DOMNode
{
    $node = $xpath->query("//*[@id='{$id}']")->item(0);
    if ($node) return $node;

    // Fallback: find the heading, then use its nearest section-like ancestor.
    $h = $xpath->query("//*[self::h1 or self::h2][contains(normalize-space(.), " . xpathLiteral($heading) . ')]')->item(0);
    if (!$h) return null;
    $ancestor = $xpath->query('ancestor::*[self::section or contains(concat(" ", normalize-space(@class), " "), " cat-list ")][1]', $h)->item(0);
    return $ancestor ?: $h->parentNode;
}

function xpathLiteral(string $s): string
{
    if (strpos($s, "'") === false) return "'{$s}'";
    if (strpos($s, '"') === false) return '"' . $s . '"';
    return "concat('" . str_replace("'", "',\"'\",'", $s) . "')";
}

function extractCardLink(DOMXPath $xpath, DOMNode $card): string
{
    $badge = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " badge ")]', $card)->item(0);
    if ($badge && $badge->getAttribute('href')) {
        return html_entity_decode($badge->getAttribute('href'), ENT_QUOTES, 'UTF-8');
    }
    $best = '';
    foreach ($xpath->query('.//a[@href]', $card) as $a) {
        $href = html_entity_decode($a->getAttribute('href'), ENT_QUOTES, 'UTF-8');
        if (preg_match('/itms-services|gate\.html|\.plist(\?|$)|\\.zip(\?|$)/i', $href)) {
            return $href;
        }
        if ($best === '' && preg_match('#^https?://#i', $href)) $best = $href;
    }
    return $best;
}

// "DNS Yonsei" / "SIGNED Hankooktire" → "Yonsei" / "Hankooktire"
function cleanName(string $name): string
{
    $name = html_entity_decode(trim($name), ENT_QUOTES, 'UTF-8');
    $name = trim(preg_replace('/\s+/', ' ', $name));
    $name = preg_replace('/^(DNS|SIGNED)\s+/i', '', $name);
    return trim($name);
}

function isGenericName(string $name): bool
{
    $n = strtolower(cleanName($name));
    return in_array($n, ['', 'esign', 'ksign', 'k-sign', 'scarlet', 'applejr dns', 'applejr', 'certificate', 'cert'], true);
}

function extractProvider(string $rawName, string $dnsName, string $meta): string
{
    // Current applejr.net format: <span class="dns-name">DNS Yonsei</span>
    $fromDns = cleanName($dnsName);
    if (!isGenericName($fromDns)) return $fromDns;

    // Older format: <small class="meta">DNS • Yonsei</small>
    if (preg_match('/(?:DNS|SIGNED)\s*[•\-:]\s*(.+)$/iu', $meta, $m)) {
        $fromMeta = cleanName($m[1]);
        if (!isGenericName($fromMeta)) return $fromMeta;
    }
    if (strpos($meta, '•') !== false) {
        $parts = explode('•', $meta);
        $fromMeta = cleanName(end($parts));
        if (!isGenericName($fromMeta)) return $fromMeta;
    }

    // Last resort: the heading itself, if it is not just "Esign"/"Ksign".
    $fromHeading = cleanName($rawName);
    return isGenericName($fromHeading) ? '' : $fromHeading;
}

// ─── Plist processing ─────────────────────────────────────────────────────────
function processPlist(string $installLink, string $provider, string $destPath): bool
{
    global $state;

    $plistUrl = extractPlistUrl($installLink);
    if (!$plistUrl) {
        logMsg("  [SKIP] {$provider}: cannot extract plist URL from: {$installLink}");
        return false;
    }

    $plistContent = fetchUrl($plistUrl);
    if (!$plistContent) {
        logMsg("  [SKIP] {$provider}: failed to download plist");
        return false;
    }

    $sha = hash('sha256', $plistContent);
    $stateKey = 'plist:' . $destPath;
    if (isset($state[$stateKey]['sha']) && $state[$stateKey]['sha'] === $sha) {
        logMsg("  [OK] {$provider}: unchanged");
        return false;
    }

    $result = pushFile($destPath, $plistContent, "Add/update {$provider} plist from AppleJr");
    if ($result !== false) {
        $state[$stateKey] = ['sha' => $sha, 'updated' => date('c')];
        saveState($state);
        if ($result === 'pushed') {
            logMsg("  [NEW] {$provider}: pushed to {$destPath}");
            return true;
        }
        logMsg("  [OK] {$provider}: already in repo");
    }
    return false;
}

// ─── Cert processing ──────────────────────────────────────────────────────────
function processCertZip(string $zipUrl, string $certName, string $destPath): bool
{
    global $state;

    $zipData = fetchUrl($zipUrl);
    if (!$zipData) {
        logMsg("  [SKIP] {$certName}: failed to download zip");
        return false;
    }

    $sourceSha = hash('sha256', $zipData);
    $stateKey = 'cert:' . $destPath;
    if (isset($state[$stateKey]['source_sha']) && $state[$stateKey]['source_sha'] === $sourceSha) {
        logMsg("  [OK] {$certName}: unchanged");
        return false;
    }

    $zipPath = sys_get_temp_dir() . '/applejr_cert_' . md5($zipUrl) . '.zip';
    file_put_contents($zipPath, $zipData);

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        logMsg("  [SKIP] {$certName}: invalid zip");
        @unlink($zipPath);
        return false;
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entry = $zip->getNameIndex($i);
        if ($entry === false || strpos($entry, '..') !== false || strpos($entry, '/') === 0) {
            logMsg("  [SKIP] {$certName}: unsafe zip entry {$entry}");
            $zip->close();
            @unlink($zipPath);
            return false;
        }
    }

    $workDir = sys_get_temp_dir() . '/applejr_cert_' . md5($zipUrl);
    if (is_dir($workDir)) rrmdir($workDir);
    mkdir($workDir, 0755, true);
    $zip->extractTo($workDir);
    $zip->close();
    @unlink($zipPath);

    $p12File = $mobileFile = $txtPassword = null;

    $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir));
    foreach ($iter as $file) {
        if ($file->isDir()) continue;
        $fname = $file->getFilename();
        if (strpos($file->getPath(), '__MACOSX') !== false) continue;
        if (strpos($fname, '._') === 0) continue;
        $ext = strtolower(pathinfo($fname, PATHINFO_EXTENSION));
        if ($ext === 'p12' && !$p12File) {
            $p12File = $file->getPathname();
        } elseif ($ext === 'mobileprovision' && !$mobileFile) {
            $mobileFile = $file->getPathname();
        } elseif (in_array($ext, ['txt', 'text'], true) && !$txtPassword) {
            $txtPassword = $file->getPathname();
        }
    }

    if (!$p12File || !$mobileFile) {
        logMsg("  [SKIP] {$certName}: missing p12(" . ($p12File ? 'ok' : 'MISSING') . ") or mobileprovision(" . ($mobileFile ? 'ok' : 'MISSING') . ")");
        rrmdir($workDir);
        return false;
    }

    $oldPassword = null;
    foreach (PASS_CANDIDATES as $candidate) {
        if (testP12Password($p12File, $candidate)) {
            $oldPassword = $candidate;
            break;
        }
    }
    if (!$oldPassword && $txtPassword) {
        $filePass = trim(preg_replace('/[\x00-\x1F\x7F]/', '', (string)file_get_contents($txtPassword)));
        if (preg_match('/^([a-zA-Z0-9._-]+)/', $filePass, $m)) {
            $filePass = $m[1];
        }
        if ($filePass && testP12Password($p12File, $filePass)) {
            $oldPassword = $filePass;
        }
    }
    if (!$oldPassword) {
        logMsg("  [SKIP] {$certName}: could not find P12 password");
        rrmdir($workDir);
        return false;
    }

    $newP12Path = $workDir . '/new_cert.p12';
    if (!reencryptP12($p12File, $oldPassword, $newP12Path, NEW_PASSWORD)) {
        logMsg("  [SKIP] {$certName}: P12 re-encryption failed");
        rrmdir($workDir);
        return false;
    }

    @unlink($p12File);
    $destP12 = dirname($p12File) . '/' . pathinfo($p12File, PATHINFO_FILENAME) . '.p12';
    rename($newP12Path, $destP12);

    $pwdTxtPath = dirname($p12File) . '/password.txt';
    @unlink($pwdTxtPath);
    file_put_contents($pwdTxtPath, "Password : " . NEW_PASSWORD . "\nSource   : " . SOURCE_LINK . "\n");

    rrmdir($workDir . '/__MACOSX');
    $cleanIter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($workDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($cleanIter as $file) {
        if ($file->isDir()) continue;
        $ext = strtolower(pathinfo($file->getFilename(), PATHINFO_EXTENSION));
        if (!in_array($ext, ['p12', 'mobileprovision', 'txt'], true) && $file->getFilename() !== '.DS_Store') {
            @unlink($file->getPathname());
        }
    }

    $outZipPath = sys_get_temp_dir() . '/applejr_out_' . md5($zipUrl) . '.zip';
    $outZip = new ZipArchive();
    $outZip->open($outZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $added = [];
    $outFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workDir, RecursiveDirectoryIterator::SKIP_DOTS));
    foreach ($outFiles as $file) {
        if ($file->isDir()) continue;
        $base = $file->getFilename();
        if ($base === '.DS_Store' || isset($added[$base])) continue;
        $added[$base] = true;
        $outZip->addFile($file->getPathname(), $base);
    }
    $outZip->close();

    $outContent = (string)file_get_contents($outZipPath);
    $result = pushFile($destPath, $outContent, "Add/update cert: {$certName} (password changed) from AppleJr");
    if ($result !== false) {
        $state[$stateKey] = [
            'source_sha' => $sourceSha,
            'sha' => hash('sha256', $outContent),
            'updated' => date('c'),
        ];
        saveState($state);
        if ($result === 'pushed') {
            logMsg("  [NEW] {$certName}: pushed to {$destPath}");
            rrmdir($workDir);
            @unlink($outZipPath);
            return true;
        }
        logMsg("  [OK] {$certName}: already in repo");
    }

    rrmdir($workDir);
    @unlink($outZipPath);
    return false;
}

// ─── P12 helpers ──────────────────────────────────────────────────────────────
function testP12Password(string $path, string $password): bool
{
    $certs = [];
    if (@openssl_pkcs12_read((string)file_get_contents($path), $certs, $password)) return true;

    if (function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true)) {
        $output = (string)shell_exec('openssl pkcs12 -in ' . escapeshellarg($path)
            . ' -passin pass:' . escapeshellarg($password) . ' -noout -info 2>&1');
        if ($output !== '' && stripos($output, 'error') === false && stripos($output, 'fatal') === false) {
            return true;
        }
    }
    return false;
}

function reencryptP12(string $srcPath, string $oldPass, string $destPath, string $newPass): bool
{
    if (function_exists('shell_exec')) {
        $out = (string)shell_exec('openssl pkcs12 -in ' . escapeshellarg($srcPath)
            . ' -passin pass:' . escapeshellarg($oldPass)
            . ' -export -out ' . escapeshellarg($destPath)
            . ' -passout pass:' . escapeshellarg($newPass) . ' -name cert 2>&1');
        if (file_exists($destPath) && filesize($destPath) > 0 && stripos($out, 'error') === false) {
            return true;
        }
    }

    $certs = [];
    if (!@openssl_pkcs12_read((string)file_get_contents($srcPath), $certs, $oldPass)) return false;
    $out2 = '';
    $args = ['friendly_name' => 'cert'];
    if (!empty($certs['ca'])) $args['extracerts'] = $certs['ca'];
    if (@openssl_pkcs12_export($certs['cert'], $out2, $certs['pkey'], $newPass, $args)) {
        file_put_contents($destPath, $out2);
        return true;
    }
    return false;
}

// ─── URL extraction ───────────────────────────────────────────────────────────
function extractPlistUrl(string $link): ?string
{
    $link = html_entity_decode(trim($link), ENT_QUOTES, 'UTF-8');

    $query = parse_url($link, PHP_URL_QUERY);
    if ($query) {
        parse_str($query, $params);
        if (!empty($params['url']) && filter_var($params['url'], FILTER_VALIDATE_URL)) {
            return $params['url'];
        }
        if (!empty($params['t'])) {
            $decoded = base64_decode(urldecode($params['t']), true);
            if ($decoded) {
                $data = json_decode($decoded, true);
                if (!empty($data['d']) && filter_var($data['d'], FILTER_VALIDATE_URL)) {
                    return $data['d'];
                }
            }
        }
    }
    if (preg_match('#^https?://.+\.plist(\?.*)?$#i', $link)) return $link;
    if (preg_match('/url=([^&]+)/i', $link, $m)) {
        $url = urldecode($m[1]);
        return filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }
    return null;
}

// ─── GitHub API ───────────────────────────────────────────────────────────────
function githubRequest(string $method, string $path, ?array $body = null): array
{
    $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));
    $url = 'https://api.github.com/repos/' . GITHUB_OWNER . '/' . GITHUB_REPO . '/contents/' . $encoded;
    if ($method === 'GET') $url .= '?ref=' . rawurlencode(GITHUB_BRANCH);

    $ch = curl_init($url);
    $headers = [
        'Authorization: Bearer ' . GITHUB_TOKEN,
        'Accept: application/vnd.github+json',
        'User-Agent: AppleJr-Sync/2.0',
    ];
    $opts = [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => 60,
    ];
    if ($body !== null) {
        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = $resp ? json_decode($resp, true) : null;
    return [$code, is_array($json) ? $json : [], (string)$resp];
}

// Returns 'pushed', 'unchanged', or false.
function pushFile(string $path, string $content, string $message)
{
    if (DRY_RUN) {
        logMsg("  [DRY-RUN] would push {$path}");
        return 'pushed';
    }

    [$code, $json] = githubRequest('GET', $path);
    $existingSha = null;
    if ($code === 200 && isset($json['sha'])) {
        $existingSha = $json['sha'];
        if (isset($json['content'])) {
            $existing = base64_decode(str_replace("\n", '', $json['content']), true);
            if ($existing !== false && hash('sha256', $existing) === hash('sha256', $content)) {
                return 'unchanged';
            }
        }
    }

    $body = [
        'message' => $message,
        'content' => base64_encode($content),
        'branch' => GITHUB_BRANCH,
    ];
    if ($existingSha) $body['sha'] = $existingSha;

    [$code, , $resp] = githubRequest('PUT', $path, $body);
    if ($code >= 200 && $code < 300) return 'pushed';
    logMsg("  [ERR] GitHub push failed for {$path} ({$code}): " . substr($resp, 0, 200));
    return false;
}

function deleteStaleFiles(string $folder, string $ext, array $seenPaths): void
{
    [$code, $items] = githubRequest('GET', $folder);
    if ($code !== 200 || !$items) {
        logMsg("  [WARN] {$folder}: could not list repo folder for stale cleanup ({$code})");
        return;
    }
    $seen = array_flip($seenPaths);
    foreach ($items as $item) {
        if (($item['type'] ?? '') !== 'file') continue;
        $path = $item['path'] ?? '';
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== $ext) continue;
        if (isset($seen[$path])) continue;

        if (DRY_RUN) {
            logMsg("  [DRY-RUN] would delete stale {$path}");
            continue;
        }
        [$delCode, , $resp] = githubRequest('DELETE', $path, [
            'message' => "Remove stale {$path} (no longer on AppleJr)",
            'sha' => $item['sha'] ?? '',
            'branch' => GITHUB_BRANCH,
        ]);
        if ($delCode >= 200 && $delCode < 300) {
            logMsg("  [DEL] {$path} removed (no longer on AppleJr)");
        } else {
            logMsg("  [ERR] delete failed for {$path} ({$delCode}): " . substr($resp, 0, 200));
        }
    }
}

// ─── Helpers ──────────────────────────────────────────────────────────────────
function normalizeGitHubUrl(string $url): string
{
    if (preg_match('#^https://github\.com/([^/]+)/([^/]+)/blob/(.+)$#', $url, $m)) {
        return "https://raw.githubusercontent.com/{$m[1]}/{$m[2]}/{$m[3]}";
    }
    return $url;
}

function fetchUrl(string $url): ?string
{
    $url = normalizeGitHubUrl($url);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
    ]);
    $data = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($code === 200 && $data) ? $data : null;
}

function sanitizeFilename(string $name): string
{
    $name = cleanName($name);
    $name = preg_replace('/[^\w\s.-]/u', '', $name);
    $name = preg_replace('/\s+/', '_', trim($name));
    return trim($name, '_.-');
}

function loadState(): array
{
    if (file_exists(STATE_FILE)) {
        return json_decode((string)file_get_contents(STATE_FILE), true) ?: [];
    }
    return [];
}

function saveState(array $state): void
{
    if (!DRY_RUN) {
        file_put_contents(STATE_FILE, json_encode($state, JSON_PRETTY_PRINT));
    }
}

function logMsg(string $msg): void
{
    echo date('[Y-m-d H:i:s] ') . $msg . "\n";
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($dir);
}
