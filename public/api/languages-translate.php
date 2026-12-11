<?php
// ⚠️ CORS and Content-Type headers MUST be set first, before any output
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS, PATCH');
header('Access-Control-Allow-Headers: Origin, Content-Type, Authorization, X-Requested-With, Accept');
header('Access-Control-Max-Age: 86400');
header('Access-Control-Allow-Credentials: false');
header('Content-Type: application/json; charset=UTF-8');

// Handle CORS preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    echo json_encode(['success' => true, 'message' => 'CORS preflight OK']);
    exit;
}

/**
 * POST /api/languages-translate.php
 * Auto-translate a language's missing (or all) translation keys.
 *
 * Body: { lang, namespace?, mode?: 'missing'|'all', source?: 'en' }
 *   lang      – target language code (must exist in `languages`)
 *   namespace – translate one namespace; omit for all namespaces
 *   mode      – 'missing' (default) fills only untranslated keys,
 *               'all' re-translates every key
 *
 * Provider chain: self-hosted LibreTranslate (TRANSLATE_API_URL /
 * libretranslate:5000 / 127.0.0.1:5000) -> MyMemory free API.
 */

require_once __DIR__ . '/../../config.php';

set_time_limit(600);

// ---------- helpers ----------

function flattenTrans($obj, $prefix = '', &$out = []) {
    if (is_array($obj)) {
        foreach ($obj as $k => $v) {
            flattenTrans($v, $prefix === '' ? (string) $k : $prefix . '.' . $k, $out);
        }
    } else {
        $out[$prefix] = is_string($obj) ? $obj : json_encode($obj);
    }
    return $out;
}

function unflattenTrans($flat) {
    $out = [];
    foreach ($flat as $key => $val) {
        $node = &$out;
        foreach (explode('.', $key) as $part) {
            if (!isset($node[$part]) || !is_array($node[$part])) {
                $node[$part] = [];
            }
            $node = &$node[$part];
        }
        $node = $val;
        unset($node);
    }
    return $out;
}

// Mask i18next {{placeholders}} with digit tokens so MT leaves them alone
function maskPlaceholders($text, &$tokens) {
    $tokens = [];
    return preg_replace_callback('/\{\{[^}]*\}\}/', function ($m) use (&$tokens) {
        $tokens[] = $m[0];
        return '77777' . (count($tokens) - 1);
    }, $text);
}

function unmaskPlaceholders($text, $tokens) {
    if (!$tokens) return $text;
    return preg_replace_callback('/77777\s*(\d+)/', function ($m) use ($tokens) {
        $i = (int) $m[1];
        return $tokens[$i] ?? $m[0];
    }, $text);
}

function httpJsonPost($url, $payload, $timeout = 120) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_USERAGENT => 'AventraBooking/1.0',
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 300 || $res === false) return null;
    return json_decode($res, true);
}

// Fast probe so a booting/unreachable LibreTranslate doesn't stall the run
function ltReachable($baseUrl) {
    $ch = curl_init(rtrim($baseUrl, '/') . '/languages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_USERAGENT => 'AventraBooking/1.0',
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code === 200 && $res !== false && str_starts_with(trim($res), '[');
}

// LibreTranslate uses case-sensitive codes for a few languages
function ltCode($code) {
    static $map = ['zh' => 'zh-Hans', 'zh-hans' => 'zh-Hans', 'zh-hant' => 'zh-Hant', 'pt-br' => 'pt-BR'];
    return $map[strtolower($code)] ?? $code;
}

function ltTranslate(array $texts, $source, $target) {
    static $reachableBase = null, $checked = false;
    if (!$checked) {
        $checked = true;
        foreach (array_filter(array_unique([
            getenv('TRANSLATE_API_URL') ?: null,
            'http://libretranslate:5000',
            'http://127.0.0.1:5000',
        ])) as $base) {
            if (ltReachable($base)) {
                $reachableBase = $base;
                break;
            }
        }
    }
    if ($reachableBase === null) return null;

    $res = httpJsonPost(rtrim($reachableBase, '/') . '/translate', [
        'q' => count($texts) === 1 ? $texts[0] : array_values($texts),
        'source' => ltCode($source),
        'target' => ltCode($target),
        'format' => 'text',
    ]);
    if (!$res || !isset($res['translatedText'])) return null;
    $t = $res['translatedText'];
    return is_array($t) ? array_values($t) : [$t];
}

function myMemoryTranslate($text, $source, $target, &$quotaHit) {
    $email = getenv('TRANSLATE_MYMEMORY_EMAIL') ?: '';
    $url = 'https://api.mymemory.translated.net/get?q=' . urlencode($text)
        . '&langpair=' . urlencode($source . '|' . $target)
        . ($email !== '' ? '&de=' . urlencode($email) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_USERAGENT => 'AventraBooking/1.0',
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || !$res) return null;
    $json = json_decode($res, true);
    if (!empty($json['quotaFinished'])) {
        $quotaHit = true;
        return null;
    }
    return $json['responseData']['translatedText'] ?? null;
}

/**
 * Translate a batch of strings, trying LibreTranslate (batch) first,
 * then MyMemory (per string). Returns array of translated strings
 * aligned with input (null where translation failed) + provider stats.
 */
function translateBatch(array $texts, $source, $target, &$providerUsed, &$quotaHit) {
    if ($providerUsed === 'lt' || $providerUsed === null) {
        $lt = ltTranslate($texts, $source, $target);
        if (is_array($lt) && count($lt) === count($texts)) {
            $providerUsed = 'lt';
            return $lt;
        }
        if ($providerUsed === 'lt') {
            // LT was working and just failed - don't silently downgrade
            return array_fill(0, count($texts), null);
        }
    }
    $providerUsed = 'mymemory';
    $out = [];
    foreach ($texts as $t) {
        $out[] = $quotaHit ? null : myMemoryTranslate($t, $source, $target, $quotaHit);
        usleep(100000); // 100ms - be polite to the free API
    }
    return $out;
}

// ---------- main ----------

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        sendJSON(['success' => false, 'error' => 'Method not allowed'], 405);
    }

    $body = json_decode(file_get_contents('php://input'), true);
    if (!$body) {
        sendJSON(['success' => false, 'error' => 'Invalid JSON body'], 400);
    }

    $lang = strtolower(trim($body['lang'] ?? ''));
    $nsFilter = trim($body['namespace'] ?? '');
    $mode = $body['mode'] ?? 'missing';
    $source = strtolower(trim($body['source'] ?? 'en'));

    if ($lang === '' || $lang === $source) {
        sendJSON(['success' => false, 'error' => 'A target lang other than the source is required'], 400);
    }
    if (!in_array($mode, ['missing', 'all'], true)) {
        sendJSON(['success' => false, 'error' => 'mode must be missing or all'], 400);
    }

    $conn = getDB();

    // Target language must exist
    $check = $conn->prepare("SELECT id FROM languages WHERE code = ?");
    $check->bind_param('s', $lang);
    $check->execute();
    $check->store_result();
    if ($check->num_rows === 0) {
        $check->close();
        sendJSON(['success' => false, 'error' => "Language '$lang' does not exist"], 404);
    }
    $check->close();

    // Namespaces to process: provided one, or every namespace stored for the source language
    if ($nsFilter !== '') {
        $namespaces = [$nsFilter];
    } else {
        $stmt = $conn->prepare("SELECT namespace FROM language_translations WHERE language_code = ? ORDER BY namespace");
        $stmt->bind_param('s', $source);
        $stmt->execute();
        $namespaces = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'namespace');
        $stmt->close();
    }

    if (empty($namespaces)) {
        sendJSON(['success' => false, 'error' => "No source translations stored for '$source'"], 404);
    }

    $getNs = $conn->prepare("SELECT translations FROM language_translations WHERE language_code = ? AND namespace = ?");
    $upsert = $conn->prepare(
        "INSERT INTO language_translations (language_code, namespace, translations)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE translations = VALUES(translations)"
    );

    $stats = [];
    $providerUsed = null;
    $quotaHit = false;
    $totalTranslated = 0;

    foreach ($namespaces as $ns) {
        // Source bundle
        $getNs->bind_param('ss', $source, $ns);
        $getNs->execute();
        $row = $getNs->get_result()->fetch_assoc();
        if (!$row) continue;
        $srcFlat = flattenTrans(json_decode($row['translations'], true) ?: []);

        // Existing target bundle
        $getNs->bind_param('ss', $lang, $ns);
        $getNs->execute();
        $row = $getNs->get_result()->fetch_assoc();
        $tgtFlat = $row ? flattenTrans(json_decode($row['translations'], true) ?: []) : [];

        // Keys needing translation
        $keys = [];
        foreach ($srcFlat as $key => $text) {
            if ($mode === 'all' || !isset($tgtFlat[$key]) || $tgtFlat[$key] === '') {
                $keys[] = $key;
            }
        }

        $translated = 0;
        $failed = 0;
        foreach (array_chunk($keys, 25) as $chunk) {
            if ($quotaHit) {
                $failed += count($chunk);
                continue;
            }
            $masked = [];
            $tokensPer = [];
            foreach ($chunk as $k) {
                $masked[] = maskPlaceholders($srcFlat[$k], $tokens);
                $tokensPer[] = $tokens;
            }
            $results = translateBatch($masked, $source, $lang, $providerUsed, $quotaHit);
            foreach ($chunk as $i => $k) {
                $t = $results[$i] ?? null;
                if ($t !== null && $t !== '') {
                    $tgtFlat[$k] = unmaskPlaceholders($t, $tokensPer[$i]);
                    $translated++;
                } else {
                    $failed++;
                }
            }
        }

        // Persist merged namespace
        $json = json_encode(unflattenTrans($tgtFlat), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $upsert->bind_param('sss', $lang, $ns, $json);
        $upsert->execute();

        $stats[$ns] = [
            'keys' => count($srcFlat),
            'translated' => $translated,
            'failed' => $failed,
            'skipped' => count($keys) === 0 ? count($srcFlat) : count($srcFlat) - $translated - $failed,
        ];
        $totalTranslated += $translated;

        if ($quotaHit) break; // free quota exhausted - stop early
    }

    $conn->close();

    sendJSON([
        'success' => true,
        'data' => [
            'lang' => $lang,
            'source' => $source,
            'mode' => $mode,
            'provider' => $providerUsed ?: 'none',
            'total_translated' => $totalTranslated,
            'quota_reached' => $quotaHit,
            'namespaces' => $stats,
        ],
    ]);

} catch (Exception $e) {
    sendJSON([
        'success' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>
