<?php
/* ============================================================
   固定版アップデーター v2.0.0

   ・管理者ログイン（編集システムのセッション）または
     editor-config.php の recovery_key が無いと実行できない
   ・「バージョン番号を付けた固定リリース（Gitタグ）」だけを反映
   ・全ファイルを一時領域へ取得 → チェックサム・構文・
     コンテンツ枠を検証 → 現状をバックアップ → 一括反映
   ・1ファイルでも失敗したら全体を元へ戻す
   ・記事データ（content-data）は自動で引き継ぐ
   ============================================================ */

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

const UPD_VERSION = '2.1.1';
const CONTENT_RE = '/(<script type="application\/json" id="content-data">)([\s\S]*?)(<\/script>)/';

/* ---------- 設定（editor-config.php 必須） ---------- */
$cfgFile = __DIR__ . '/editor-config.php';
$CFG = null;
if (file_exists($cfgFile)) {
  $c = include $cfgFile;
  if (is_array($c)) { $CFG = $c; }
}

function upd_private_dir(array $cfg): string {
  $candidates = [];
  if (!empty($cfg['private_dir'])) { $candidates[] = rtrim((string)$cfg['private_dir'], '/'); }
  $docroot = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') : '';
  if ($docroot !== '' && dirname($docroot) !== $docroot) { $candidates[] = dirname($docroot) . '/cf-private'; }
  $candidates[] = __DIR__ . '/cf-private';
  foreach ($candidates as $cand) {
    if (is_dir($cand) && is_writable($cand)) { return $cand; }
  }
  $d = end($candidates);
  @mkdir($d, 0700, true);
  @file_put_contents($d . '/.htaccess', "Require all denied\n");
  return $d;
}

/* モダンPHP(7+)の構文を扱えるCLIを探す（無ければ '' = 構文チェックを省略。
   ※サーバーによってはCLIだけが古いPHP5系で、正しいファイルを
     誤って構文エラー判定してしまうため、事前に判定用コードで検査する） */
function upd_php_cli(): string {
  static $cli = null;
  if ($cli !== null) { return $cli; }
  $cli = '';
  if (!function_exists('exec')) { return $cli; }
  $probe = @tempnam(sys_get_temp_dir(), 'updprobe');
  if ($probe === false) { return $cli; }
  @file_put_contents($probe, "<?php declare(strict_types=1); \$a = \$b ?? null;\n");
  $candidates = ['php', PHP_BINDIR . '/php', '/usr/bin/php8.4', '/usr/bin/php8.3', '/usr/bin/php8.2', '/usr/bin/php8.1', '/usr/bin/php8.0', '/usr/bin/php7.4'];
  foreach ($candidates as $bin) {
    $o = []; $rc = 1;
    @exec(escapeshellcmd($bin) . ' -l ' . escapeshellarg($probe) . ' 2>&1', $o, $rc);
    if ($rc === 0) { $cli = $bin; break; }
  }
  @unlink($probe);
  return $cli;
}

function upd_fetch(string $url): ?string {
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => 'cf-updater',
  ]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($body === false || $code !== 200 || $body === '') { return null; }
  return (string)$body;
}

function upd_log(array $cfg, string $msg): void {
  @file_put_contents(upd_private_dir($cfg) . '/history.jsonl',
    json_encode(['at' => date('Y-m-d H:i:s'), 'user' => $_SESSION['uid'] ?? '(recovery)', 'action' => 'system_update', 'detail' => $msg], JSON_UNESCAPED_UNICODE) . "\n",
    FILE_APPEND | LOCK_EX);
}

/* ---------- 認証 ---------- */
$isJson = (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false);
function upd_out(bool $isJson, int $code, string $title, array $lines, bool $showForm = false, string $csrf = ''): void {
  http_response_code($code);
  if ($isJson) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => $code < 400, 'title' => $title, 'lines' => $lines], JSON_UNESCAPED_UNICODE);
    exit;
  }
  header('Content-Type: text/html; charset=utf-8');
  $body = '';
  foreach ($lines as $l) {
    $cls = (strpos($l, '❌') === 0) ? 'ng' : ((strpos($l, '✅') === 0) ? 'ok' : 'info');
    $body .= '<div class="item ' . $cls . '">' . htmlspecialchars($l, ENT_QUOTES, 'UTF-8') . '</div>';
  }
  $form = '';
  if ($showForm) {
    $form = '<form method="post">'
      . '<label>反映するバージョン（例: v2.0.0）</label>'
      . '<input type="text" name="version" placeholder="v2.0.0" required>'
      . '<label>非常用キー（管理者ログイン済みの場合は空欄でOK）</label>'
      . '<input type="password" name="recovery_key">'
      . '<input type="hidden" name="csrf" value="' . htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') . '">'
      . '<button type="submit">この固定バージョンへ更新する</button>'
      . '<p class="note">・更新前に自動バックアップされます<br>・記事データ（文章・画像・金額）は引き継がれます<br>・失敗時は自動で元に戻ります</p>'
      . '</form>';
  }
  echo '<!DOCTYPE html><html lang="ja"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>固定版アップデーター</title><style>'
    . 'body{font-family:"Noto Sans JP",sans-serif;background:#F4F5F3;margin:0;padding:20px;line-height:1.8;color:#1A1A1A}'
    . '.card{max-width:560px;margin:24px auto;background:#fff;border:1px solid #E0E2DD;border-radius:14px;padding:28px 24px}'
    . 'h1{font-size:18px;color:#1E4A37;margin:0 0 14px}'
    . '.item{padding:8px 12px;border-radius:8px;margin-bottom:6px;font-size:14px}'
    . '.ok{background:#E9F6EE;color:#1E6B43}.ng{background:#FDEBE7;color:#B33A24}.info{background:#F0F2EE;color:#374151}'
    . 'label{display:block;font-size:13px;font-weight:700;margin:14px 0 4px}'
    . 'input{width:100%;padding:12px;font-size:16px;border:1px solid #E0E2DD;border-radius:8px;box-sizing:border-box}'
    . 'button{margin-top:16px;width:100%;padding:14px;font-size:15px;font-weight:800;color:#fff;background:#C95A36;border:none;border-radius:10px;cursor:pointer}'
    . '.note{font-size:12px;color:#6B7280}'
    . '</style></head><body><div class="card"><h1>🔄 固定版アップデーター v' . UPD_VERSION . '</h1>' . $body . $form . '</div></body></html>';
  exit;
}

if ($CFG === null) {
  upd_out($isJson, 503, '未設定', ['❌ 認証設定が未完了です。管理者が editor-config.php を設置するまで利用できません（設置方法は editor-api.php 冒頭を参照）']);
}

/* セッション確認（編集システムと共通） */
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
$path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
if ($path === '') { $path = '/'; }
session_name('CFSESSID');
session_set_cookie_params(['lifetime' => 0, 'path' => $path, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

function upd_is_admin(array $cfg): bool {
  if (empty($_SESSION['uid'])) { return false; }
  $now = time();
  if ($now - (int)($_SESSION['last_at'] ?? 0) > 1800) { return false; }
  if ($now - (int)($_SESSION['login_at'] ?? 0) > 28800) { return false; }
  $file = upd_private_dir($cfg) . '/users.json';
  if (!file_exists($file)) { return false; }
  $users = json_decode((string)file_get_contents($file), true);
  if (!is_array($users)) { return false; }
  foreach ($users['users'] ?? [] as $u) {
    if (($u['id'] ?? '') === $_SESSION['uid']) {
      return ($u['role'] ?? '') === 'admin' && empty($u['disabled']);
    }
  }
  return false;
}

$isAdmin = upd_is_admin($CFG);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  if (!$isAdmin && empty($CFG['recovery_key'])) {
    upd_out($isJson, 401, '要ログイン', ['❌ 管理者としてログインしてから開いてください（編集画面 → 運用・履歴 → システム更新）']);
  }
  if (empty($_SESSION['upd_csrf'])) { $_SESSION['upd_csrf'] = bin2hex(random_bytes(16)); }
  $lines = $isAdmin
    ? ['✅ 管理者としてログイン中です（' . ($_SESSION['uid'] ?? '') . '）']
    : ['ログインしていません。実行には非常用キーが必要です'];
  upd_out($isJson, 200, 'フォーム', $lines, true, $_SESSION['upd_csrf']);
}

/* ---------- POST: 更新実行 ---------- */
/* 同一オリジン確認 */
$host = $_SERVER['HTTP_HOST'] ?? '';
$src = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
$srcHost = is_string($src) && $src !== '' ? parse_url($src, PHP_URL_HOST) : null;
if (!is_string($srcHost) || strcasecmp($srcHost, (string)parse_url('http://' . $host, PHP_URL_HOST)) !== 0) {
  upd_out($isJson, 403, '拒否', ['❌ 外部サイトからの呼び出しは許可されていません']);
}

$body = [];
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
  $body = json_decode((string)file_get_contents('php://input'), true);
  if (!is_array($body)) { $body = []; }
} else {
  $body = $_POST;
}

$authorized = false;
if ($isAdmin) {
  $t = (string)($body['csrf'] ?? '');
  $ok1 = (!empty($_SESSION['upd_csrf']) && $t !== '' && hash_equals($_SESSION['upd_csrf'], $t));
  $ok2 = (!empty($_SESSION['csrf']) && $t !== '' && hash_equals($_SESSION['csrf'], $t));
  if ($ok1 || $ok2) { $authorized = true; }
}
if (!$authorized && !empty($CFG['recovery_key'])) {
  $k = (string)($body['recovery_key'] ?? '');
  if ($k !== '' && hash_equals((string)$CFG['recovery_key'], $k)) { $authorized = true; }
}
if (!$authorized) {
  upd_out($isJson, 401, '認証エラー', ['❌ 管理者ログイン（またはCSRF）か非常用キーが必要です']);
}

$version = (string)($body['version'] ?? '');
if (!preg_match('/^v\d+\.\d+\.\d+(-[a-z0-9.]+)?$/', $version)) {
  upd_out($isJson, 422, '入力エラー', ['❌ バージョンは v2.0.0 のような形式で指定してください（固定リリースのみ反映できます）']);
}

$owner = (string)($CFG['github']['owner'] ?? 'o-arakawa');
$repo  = (string)($CFG['github']['repo'] ?? 'oda-crowdfunding');
$base  = 'https://raw.githubusercontent.com/' . $owner . '/' . $repo . '/' . rawurlencode($version) . '/';

$lines = [];
$priv = upd_private_dir($CFG);
$ts = date('Ymd-His');
$staging = $priv . '/staging/' . $ts;
$bkDir = $priv . '/backups/sys-' . $ts;
@mkdir($staging, 0700, true);
@mkdir($bkDir, 0700, true);

/* 1) マニフェスト取得 */
$manRaw = upd_fetch($base . 'release.json');
if ($manRaw === null) {
  upd_out($isJson, 502, '失敗', ['❌ リリース情報（release.json）を取得できません。バージョン名を確認してください: ' . $version]);
}
$man = json_decode($manRaw, true);
if (!is_array($man) || empty($man['files']) || !is_array($man['files'])) {
  upd_out($isJson, 502, '失敗', ['❌ リリース情報の形式が不正です']);
}
$lines[] = '✅ リリース ' . $version . ' の情報を取得（' . count($man['files']) . 'ファイル）';

/* 2) 全ファイルを一時領域へ取得・検証 */
$files = [];
foreach ($man['files'] as $rel => $sha) {
  if (!preg_match('#^[A-Za-z0-9._/\-]+$#', (string)$rel) || strpos((string)$rel, '..') !== false) {
    upd_out($isJson, 502, '失敗', array_merge($lines, ['❌ 不正なファイルパス: ' . $rel]));
  }
  $data = upd_fetch($base . str_replace('%2F', '/', rawurlencode((string)$rel)));
  if ($data === null) {
    upd_out($isJson, 502, '失敗', array_merge($lines, ['❌ ダウンロード失敗: ' . $rel . '（反映は行われていません）']));
  }
  if (hash('sha256', $data) !== $sha) {
    upd_out($isJson, 502, '失敗', array_merge($lines, ['❌ チェックサム不一致: ' . $rel . '（反映は行われていません）']));
  }
  if (substr((string)$rel, -4) === '.php' && strpos($data, '<?php') !== 0) {
    upd_out($isJson, 502, '失敗', array_merge($lines, ['❌ PHPファイルの形式が不正: ' . $rel]));
  }
  if ($rel === 'index.html') {
    if (!preg_match(CONTENT_RE, $data)) {
      upd_out($isJson, 502, '失敗', array_merge($lines, ['❌ index.html にコンテンツ枠がありません']));
    }
    /* 現在の記事データを引き継ぐ */
    $curFile = __DIR__ . '/index.html';
    if (file_exists($curFile)) {
      $cur = (string)file_get_contents($curFile);
      if (preg_match(CONTENT_RE, $cur, $m)) {
        $keep = trim($m[2]);
        $data = (string)preg_replace_callback(CONTENT_RE, function ($mm) use ($keep) {
          return $mm[1] . "\n" . $keep . "\n" . $mm[3];
        }, $data, 1);
      }
    }
  }
  /* PHP構文チェック（モダンPHP対応のCLIが見つかった場合のみ実施。
     見つからないサーバーでもチェックサム検証済みのため反映は続行できる） */
  $stagePath = $staging . '/' . str_replace('/', '__', (string)$rel);
  if (file_put_contents($stagePath, $data) === false) {
    upd_out($isJson, 500, '失敗', array_merge($lines, ['❌ 一時領域への書き込みに失敗: ' . $rel]));
  }
  if (substr((string)$rel, -4) === '.php' && upd_php_cli() !== '') {
    $outArr = []; $rc = 1;
    @exec(escapeshellcmd(upd_php_cli()) . ' -l ' . escapeshellarg($stagePath) . ' 2>&1', $outArr, $rc);
    if ($rc !== 0 && $outArr) {
      upd_out($isJson, 502, '失敗', array_merge($lines, ['❌ PHP構文エラー: ' . $rel, (string)($outArr[0] ?? '')]));
    }
  }
  $files[(string)$rel] = $stagePath;
}
$lines[] = '✅ 全ファイルの取得・チェックサム・内容検証が完了';

/* 3) 現状をバックアップ */
foreach ($files as $rel => $stagePath) {
  $target = __DIR__ . '/' . $rel;
  if (file_exists($target)) {
    @mkdir(dirname($bkDir . '/' . $rel), 0700, true);
    if (!@copy($target, $bkDir . '/' . $rel)) {
      upd_out($isJson, 500, '失敗', array_merge($lines, ['❌ バックアップ作成に失敗: ' . $rel . '（反映は行われていません）']));
    }
  }
}
$lines[] = '✅ 現在のファイルをバックアップ（backups/sys-' . $ts . '）';

/* 4) 一括反映（失敗時は全ロールバック） */
$done = [];
$failed = '';
foreach ($files as $rel => $stagePath) {
  $target = __DIR__ . '/' . $rel;
  @mkdir(dirname($target), 0755, true);
  if (!@rename($stagePath, $target)) {
    if (!@copy($stagePath, $target)) { $failed = (string)$rel; break; }
  }
  $done[] = (string)$rel;
}
if ($failed !== '') {
  foreach ($done as $rel) {
    $bk = $bkDir . '/' . $rel;
    if (file_exists($bk)) { @copy($bk, __DIR__ . '/' . $rel); }
  }
  upd_log($CFG, 'FAILED ' . $version . ' at ' . $failed . ' (rolled back)');
  upd_out($isJson, 500, '失敗', array_merge($lines, ['❌ 反映中に失敗（' . $failed . '）。すべて元の状態へ戻しました']));
}

@file_put_contents($priv . '/version.txt', $version . ' ' . date('Y-m-d H:i:s'));
upd_log($CFG, 'OK ' . $version . ' files=' . count($done));
$lines[] = '✅ ' . count($done) . 'ファイルを ' . $version . ' へ更新しました';
$lines[] = '記事データは引き継がれています。サイトと編集画面を確認してください';
upd_out($isJson, 200, '完了', $lines);
