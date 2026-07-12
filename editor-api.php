<?php
/* ============================================================
   クラウドファンディング 編集システムAPI v2.0.0

   ・個別ID/パスワードによるログイン必須（共通パスワード廃止）
   ・役割: editor(編集者) / approver(承認者) / admin(管理者)
   ・下書きはサーバー保存（改訂番号つき・競合検知）
   ・公開は「申請者と異なる2名の承認者」による2名承認制
   ・入力値はサーバー側で検証・サニタイズ
   ・アカウント/下書き/履歴/バックアップは非公開領域に保存
   ・同一オリジンからの呼び出しのみ許可

   設定ファイル editor-config.php（同じフォルダ・必須）:
   ---------------------------------------------------------
   <?php
   return [
     // 非公開領域（公開URLから見えない場所）。空なら自動決定
     'private_dir' => '',
     // 初回だけ使う管理者アカウント（初回ログイン時にパスワード変更必須）
     'bootstrap_admin' => ['id' => 'admin', 'name' => '管理者', 'temp_password' => 'ここに仮パスワード'],
     // update.php の非常用キー（編集画面が壊れた時の復旧用）
     'recovery_key' => 'ここに長いランダム文字列',
     // 固定版更新の取得元
     'github' => ['owner' => 'o-arakawa', 'repo' => 'oda-crowdfunding'],
     // MyASP決済リンクとして許可するドメイン
     'myasp_hosts' => ['frdirect-asp.com'],
   ];
   ---------------------------------------------------------
   ※ このファイルはGitへコミットしない（.gitignore済み）
   ============================================================ */

declare(strict_types=1);

const CF_VERSION = '2.1.0';

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

/* ---------- 応答ヘルパ ---------- */
function respond(array $data, int $code = 200): void {
  http_response_code($code);
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
}
function fail(string $msg, int $code = 400, array $extra = []): void {
  respond(array_merge(['error' => $msg], $extra), $code);
}

/* ---------- 設定 ---------- */
function cf_config(): array {
  static $cfg = null;
  if ($cfg !== null) { return $cfg; }
  $file = __DIR__ . '/editor-config.php';
  if (!file_exists($file)) {
    respond(['error' => '認証設定が未完了です。管理者が editor-config.php を設置するまで利用できません。', 'configured' => false], 503);
  }
  $c = include $file;
  if (!is_array($c) || empty($c['bootstrap_admin']['id']) || empty($c['bootstrap_admin']['temp_password'])) {
    respond(['error' => '設定ファイルの形式が不正です（editor-api.php 冒頭の見本を確認してください）。', 'configured' => false], 503);
  }
  $c += ['private_dir' => '', 'recovery_key' => '', 'github' => [], 'myasp_hosts' => ['frdirect-asp.com']];
  $cfg = $c;
  return $cfg;
}

/* ---------- 非公開領域 ---------- */
function cf_private_dir(): string {
  static $dir = null;
  if ($dir !== null) { return $dir; }
  $cfg = cf_config();
  $candidates = [];
  if (!empty($cfg['private_dir'])) { $candidates[] = rtrim($cfg['private_dir'], '/'); }
  $docroot = isset($_SERVER['DOCUMENT_ROOT']) ? rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') : '';
  if ($docroot !== '' && dirname($docroot) !== $docroot) {
    $candidates[] = dirname($docroot) . '/cf-private';
  }
  $candidates[] = __DIR__ . '/cf-private';
  foreach ($candidates as $cand) {
    if (!is_dir($cand)) { @mkdir($cand, 0700, true); }
    if (is_dir($cand) && is_writable($cand)) { $dir = $cand; break; }
  }
  if ($dir === null) { fail('データ保存領域を作成できません（パーミッションを確認してください）', 500); }
  /* 公開フォルダ配下に置かざるを得ない場合はアクセス遮断 */
  if (!file_exists($dir . '/.htaccess')) {
    @file_put_contents($dir . '/.htaccess', "Require all denied\n");
  }
  foreach (['backups', 'staging', 'tmp'] as $sub) {
    if (!is_dir($dir . '/' . $sub)) { @mkdir($dir . '/' . $sub, 0700, true); }
  }
  return $dir;
}

/* ---------- 排他制御つきJSON保存 ---------- */
function cf_lock() {
  static $fp = null;
  if ($fp === null) {
    $fp = fopen(cf_private_dir() . '/.lock', 'c');
    if ($fp === false) { fail('ロックファイルを開けません', 500); }
  }
  if (!flock($fp, LOCK_EX)) { fail('他の処理が実行中です。少し待ってからやり直してください', 409); }
  return $fp;
}
function cf_unlock($fp): void { flock($fp, LOCK_UN); }

function js_load(string $name, array $default): array {
  $file = cf_private_dir() . '/' . $name;
  if (!file_exists($file)) { return $default; }
  $raw = file_get_contents($file);
  $data = json_decode((string)$raw, true);
  return is_array($data) ? $data : $default;
}
function js_save(string $name, array $data): void {
  $file = cf_private_dir() . '/' . $name;
  $tmp = $file . '.tmp';
  if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
    fail('データの保存に失敗しました', 500);
  }
  if (!rename($tmp, $file)) { @unlink($tmp); fail('データの置き換えに失敗しました', 500); }
}

/* ---------- 操作履歴 ---------- */
function audit(string $action, string $detail = ''): void {
  $u = $_SESSION['uid'] ?? '(未ログイン)';
  $line = json_encode([
    'at' => date('Y-m-d H:i:s'),
    'user' => $u,
    'action' => $action,
    'detail' => $detail,
    'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
  ], JSON_UNESCAPED_UNICODE);
  @file_put_contents(cf_private_dir() . '/history.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
}

/* ---------- 同一オリジン確認 ---------- */
function cf_same_origin(): void {
  $host = $_SERVER['HTTP_HOST'] ?? '';
  $src = '';
  if (!empty($_SERVER['HTTP_ORIGIN'])) { $src = (string)$_SERVER['HTTP_ORIGIN']; }
  elseif (!empty($_SERVER['HTTP_REFERER'])) { $src = (string)$_SERVER['HTTP_REFERER']; }
  if ($src === '') { fail('不正な呼び出しです（発信元不明）', 403); }
  $srcHost = parse_url($src, PHP_URL_HOST);
  if (!is_string($srcHost) || strcasecmp($srcHost, (string)parse_url('http://' . $host, PHP_URL_HOST)) !== 0) {
    fail('外部サイトからの呼び出しは許可されていません', 403);
  }
}

/* ---------- セッション ---------- */
function cf_session_start(): void {
  $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  $path = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
  if ($path === '') { $path = '/'; }
  session_name('CFSESSID');
  session_set_cookie_params([
    'lifetime' => 0,
    'path' => $path,
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
  session_start();
  $now = time();
  if (isset($_SESSION['uid'])) {
    $idle = $now - (int)($_SESSION['last_at'] ?? 0);
    $age  = $now - (int)($_SESSION['login_at'] ?? 0);
    if ($idle > 1800 || $age > 28800) {  /* 30分無操作 / 最長8時間 */
      $_SESSION = [];
      session_destroy();
      session_start();
    }
  }
  $_SESSION['last_at'] = $now;
}
function cf_csrf(): string {
  if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(24)); }
  return $_SESSION['csrf'];
}
function csrf_check(array $in): void {
  $t = (string)($in['csrf'] ?? '');
  if ($t === '' || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $t)) {
    fail('画面情報が古くなっています。再読み込みしてからやり直してください（CSRF）', 403);
  }
}

/* ---------- 利用者 ---------- */
const ROLE_RANK = ['editor' => 1, 'approver' => 2, 'admin' => 3];
const ROLE_LABEL = ['editor' => '編集者', 'approver' => '承認者', 'admin' => '管理者'];

function users_load(): array {
  $u = js_load('users.json', ['users' => []]);
  if (!$u['users']) {
    $b = cf_config()['bootstrap_admin'];
    $u['users'][] = [
      'id' => (string)$b['id'],
      'name' => (string)($b['name'] ?? '管理者'),
      'role' => 'admin',
      'hash' => password_hash((string)$b['temp_password'], PASSWORD_DEFAULT),
      'must_change' => true,
      'disabled' => false,
      'failed' => [],
      'created_at' => date('Y-m-d H:i:s'),
      'created_by' => '(初期設定)',
    ];
    js_save('users.json', $u);
  }
  return $u;
}
function user_find(array $users, string $id): ?int {
  foreach ($users['users'] as $i => $u) { if ($u['id'] === $id) { return $i; } }
  return null;
}
function current_user(): ?array {
  if (empty($_SESSION['uid'])) { return null; }
  $users = users_load();
  $i = user_find($users, (string)$_SESSION['uid']);
  if ($i === null) { return null; }
  $u = $users['users'][$i];
  if (!empty($u['disabled'])) { return null; }
  return $u;
}
function require_auth(string $minRole = 'editor'): array {
  $u = current_user();
  if ($u === null) { fail('ログインが必要です', 401); }
  if (ROLE_RANK[$u['role']] < ROLE_RANK[$minRole]) {
    fail('この操作を行う権限がありません（必要: ' . ROLE_LABEL[$minRole] . '）', 403);
  }
  return $u;
}

/* ---------- 文字列/数値ヘルパ ---------- */
function v_str($v, int $max): string {
  $s = is_scalar($v) ? (string)$v : '';
  $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
  if ($s === null) { $s = ''; }
  $s = trim($s);
  if (mb_strlen($s) > $max) { $s = mb_substr($s, 0, $max); }
  return $s;
}
function v_int($v, int $min, int $max, int $def = 0): int {
  if (is_string($v)) { $v = preg_replace('/[^0-9\-]/', '', $v); }
  if (!is_numeric($v)) { return $def; }
  $n = (int)$v;
  if ($n < $min) { return $min; }
  if ($n > $max) { return $max; }
  return $n;
}
function v_bool($v): bool { return $v === true || $v === 1 || $v === '1' || $v === 'true'; }

function v_https_url($v, int $max = 500): string {
  $s = v_str($v, $max);
  if ($s === '') { return ''; }
  if ($s[0] === '#') { return $s; }
  if (!preg_match('#^https://[^\s"\'<>]+$#u', $s)) { return ''; }
  return $s;
}
function v_image_path($v): string {
  $s = v_str($v, 300);
  if ($s === '') { return ''; }
  /* 自サイト絶対URL → 相対に正規化 */
  $host = $_SERVER['HTTP_HOST'] ?? '';
  if ($host !== '' && preg_match('#^https://' . preg_quote($host, '#') . '(/.*/)?(images/[A-Za-z0-9._-]+)$#u', $s, $m)) {
    return $m[2];
  }
  if (preg_match('#^images/[A-Za-z0-9._-]+$#u', $s)) { return $s; }
  return '';
}

/* ---------- リッチHTMLサニタイズ ---------- */
function cf_filter_style(string $style, array $allowedProps): string {
  $out = [];
  foreach (explode(';', $style) as $decl) {
    if (strpos($decl, ':') === false) { continue; }
    [$prop, $val] = array_map('trim', explode(':', $decl, 2));
    $prop = strtolower($prop);
    if (!in_array($prop, $allowedProps, true)) { continue; }
    if (!preg_match('/^[#a-zA-Z0-9 .,%()\-]{1,60}$/', $val)) { continue; }
    if (stripos($val, 'url') !== false || stripos($val, 'expression') !== false) { continue; }
    $out[] = $prop . ':' . $val;
  }
  return implode(';', $out);
}

function cf_clean_node(\DOMNode $node, bool $inlineOnly): string {
  if ($node->nodeType === XML_TEXT_NODE) {
    return htmlspecialchars($node->nodeValue ?? '', ENT_QUOTES, 'UTF-8');
  }
  if ($node->nodeType !== XML_ELEMENT_NODE) { return ''; }
  /** @var \DOMElement $el */
  $el = $node;
  $tag = strtolower($el->tagName);

  $inner = '';
  foreach ($el->childNodes as $child) { $inner .= cf_clean_node($child, $inlineOnly); }

  $blockTags = ['p','h2','h3','ul','ol','li','blockquote','figure','figcaption','div','img','a'];
  $inlineTags = ['br','strong','b','em','i','u','s','span','font'];
  $allowed = $inlineOnly ? $inlineTags : array_merge($blockTags, $inlineTags);
  if (!in_array($tag, $allowed, true)) {
    /* 許可外タグは中身だけ残す（script等の危険タグは中身ごと破棄） */
    if (in_array($tag, ['script','style','iframe','object','embed','svg','math','form','input','button','link','meta'], true)) {
      return '';
    }
    return $inner;
  }

  if ($tag === 'br') { return '<br>'; }

  if ($tag === 'font') { /* execCommandのfontSizeをspanへ変換 */
    $map = ['1'=>'0.7em','2'=>'0.85em','3'=>'1em','4'=>'1.15em','5'=>'1.5em','6'=>'1.9em','7'=>'2.4em'];
    $size = $el->getAttribute('size');
    $css = isset($map[$size]) ? 'font-size:' . $map[$size] : '';
    return $css !== '' ? '<span style="' . $css . '">' . $inner . '</span>' : $inner;
  }

  $attrs = '';
  if ($tag === 'a') {
    $href = v_https_url($el->getAttribute('href'));
    if ($href === '') { return $inner; }
    $attrs = ' href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" rel="noopener"';
  }
  if ($tag === 'img') {
    $src = v_image_path($el->getAttribute('src'));
    if ($src === '') { return ''; }
    $alt = htmlspecialchars(v_str($el->getAttribute('alt'), 200), ENT_QUOTES, 'UTF-8');
    $style = cf_filter_style($el->getAttribute('style'), ['max-width','border-radius','width','height']);
    return '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="' . $alt . '"'
      . ($style !== '' ? ' style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"' : '') . '>';
  }
  if ($tag === 'div') {
    $cls = $el->getAttribute('class');
    $ok = array_intersect(explode(' ', $cls), ['lead-box','figure','ph-note']);
    if (!$ok) { return $inner; }
    $attrs = ' class="' . htmlspecialchars(implode(' ', $ok), ENT_QUOTES, 'UTF-8') . '"';
    $style = cf_filter_style($el->getAttribute('style'), ['text-align']);
    if ($style !== '') { $attrs .= ' style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"'; }
  }
  if ($tag === 'span') {
    $style = cf_filter_style($el->getAttribute('style'), ['color','background-color','font-size','text-align']);
    if ($style === '') { return $inner; }
    $attrs = ' style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"';
  }
  if (in_array($tag, ['p','h2','h3'], true)) {
    $style = cf_filter_style($el->getAttribute('style'), ['text-align']);
    if ($style !== '') { $attrs = ' style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"'; }
  }
  /* aタグにボタン風クラスを許可 */
  if ($tag === 'a') {
    $cls = $el->getAttribute('class');
    if (strpos($cls, 'btn-primary') !== false) { $attrs .= ' class="btn-primary"'; }
    $style = cf_filter_style($el->getAttribute('style'), ['display','width','padding','text-align']);
    if ($style !== '') { $attrs .= ' style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '"'; }
  }
  return '<' . $tag . $attrs . '>' . $inner . '</' . $tag . '>';
}

function cf_sanitize_html($html, bool $inlineOnly, int $maxLen = 300000): string {
  $s = is_scalar($html) ? (string)$html : '';
  if (trim($s) === '') { return ''; }
  if (strlen($s) > $maxLen) { $s = substr($s, 0, $maxLen); }
  $dom = new DOMDocument();
  libxml_use_internal_errors(true);
  $dom->loadHTML('<?xml encoding="UTF-8"><div id="cfroot">' . $s . '</div>', LIBXML_NONET | LIBXML_NOENT);
  libxml_clear_errors();
  $root = $dom->getElementById('cfroot');
  if (!$root) { return ''; }
  $out = '';
  foreach ($root->childNodes as $child) { $out .= cf_clean_node($child, $inlineOnly); }
  return $out;
}

/* ---------- MyASP/データ取得URLの検査 ---------- */
function v_datasource_url($v, array &$errors): string {
  $s = v_str($v, 500);
  if ($s === '') { return ''; }
  if (preg_match('#^https://docs\.google\.com/spreadsheets/[^\s]*/edit#u', $s) || strpos($s, 'usp=sharing') !== false) {
    $errors[] = ['path' => 'dataSource.url', 'message' => 'スプレッドシートの「編集URL」は使用できません。GASのウェブアプリURL、または「ウェブに公開」したCSVのURLを設定してください'];
    return '';
  }
  $okGas = preg_match('#^https://script\.google(?:usercontent)?\.com/[^\s"\'<>]+$#u', $s);
  $okCsv = preg_match('#^https://docs\.google\.com/spreadsheets/d/e/[^\s"\'<>]+/pub\?[^\s"\'<>]*output=csv[^\s"\'<>]*$#u', $s);
  if (!$okGas && !$okCsv) {
    $errors[] = ['path' => 'dataSource.url', 'message' => 'データ取得URLはGASウェブアプリURL（script.google.com）または公開CSV URL（…/pub?output=csv）のみ使用できます'];
    return '';
  }
  return $s;
}
function v_myasp_url($v, array &$errors, string $path): string {
  $s = v_https_url($v);
  if ($s === '' || $s[0] === '#') { return $s; }
  $host = parse_url($s, PHP_URL_HOST);
  $allowed = cf_config()['myasp_hosts'];
  $ok = false;
  foreach ($allowed as $h) {
    if (is_string($host) && (strcasecmp($host, $h) === 0 || str_ends_with(strtolower($host), '.' . strtolower($h)))) { $ok = true; break; }
  }
  if (!$ok) {
    $errors[] = ['path' => $path, 'message' => 'リンク先は許可ドメイン（' . implode(', ', $allowed) . '）のHTTPS URLのみ設定できます'];
    return '';
  }
  return $s;
}

/* ---------- コンテンツ全体の検証・サニタイズ ---------- */
function validate_content($raw, array &$errors, array &$warnings): array {
  if (!is_array($raw)) { $errors[] = ['path' => '(全体)', 'message' => 'データ形式が不正です']; return []; }
  $c = [];

  $meta = is_array($raw['meta'] ?? null) ? $raw['meta'] : [];
  $c['meta'] = [
    'pageTitle' => v_str($meta['pageTitle'] ?? '', 200),
    'logoText' => v_str($meta['logoText'] ?? '', 100),
  ];

  $cfgIn = is_array($raw['config'] ?? null) ? $raw['config'] : [];
  $goal = v_int($cfgIn['goal'] ?? 0, 0, 2000000000);
  $amount = v_int($cfgIn['amount'] ?? 0, 0, 2000000000);
  $backers = v_int($cfgIn['backers'] ?? 0, 0, 10000000);
  if ($goal < 100000 || $goal > 200000000) {
    $warnings[] = '目標金額が ' . number_format($goal) . '円 です。不自然な値でないか確認してください';
  }
  if ($goal > 0 && $amount > $goal * 20) {
    $warnings[] = '支援額が目標の20倍を超えています。入力ミスでないか確認してください';
  }
  $deadline = v_str($cfgIn['deadline'] ?? '', 40);
  if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?([+\-]\d{2}:\d{2})?$/', $deadline)) {
    $errors[] = ['path' => 'config.deadline', 'message' => '締切日時の形式が不正です'];
  } elseif ($deadline !== '' && strtotime($deadline) !== false && strtotime($deadline) < time()) {
    $warnings[] = '締切日時が過去になっています';
  }
  $c['config'] = [
    'goal' => $goal, 'amount' => $amount, 'backers' => $backers,
    'deadline' => $deadline,
    'supportButtonUrl' => v_myasp_url($cfgIn['supportButtonUrl'] ?? '', $errors, 'config.supportButtonUrl'),
  ];

  $ds = is_array($raw['dataSource'] ?? null) ? $raw['dataSource'] : [];
  $c['dataSource'] = [
    'url' => v_datasource_url($ds['url'] ?? '', $errors),
    'baseAmount' => v_int($ds['baseAmount'] ?? 0, 0, 2000000000),
    'baseBackers' => v_int($ds['baseBackers'] ?? 0, 0, 10000000),
    'wallFromSheet' => v_bool($ds['wallFromSheet'] ?? false),
    'wallLimit' => v_int($ds['wallLimit'] ?? 30, 1, 200, 30),
  ];

  $tabs = is_array($raw['tabs'] ?? null) ? $raw['tabs'] : [];
  $c['tabs'] = [
    'news' => v_int($tabs['news'] ?? 0, 0, 100000),
    'backers' => v_int($tabs['backers'] ?? 0, 0, 10000000),
    'comments' => v_int($tabs['comments'] ?? 0, 0, 10000000),
  ];

  $hero = is_array($raw['hero'] ?? null) ? $raw['hero'] : [];
  $c['hero'] = [
    'badge' => v_str($hero['badge'] ?? '', 100),
    'title' => cf_sanitize_html($hero['title'] ?? '', true, 2000),
    'lead' => cf_sanitize_html($hero['lead'] ?? '', true, 4000),
    'image' => v_image_path($hero['image'] ?? ''),
    'imageNote' => v_str($hero['imageNote'] ?? '', 300),
    'videoUrl' => v_https_url($hero['videoUrl'] ?? ''),
  ];

  /* ストーリー */
  $c['story'] = [];
  $story = is_array($raw['story'] ?? null) ? $raw['story'] : [];
  $story = array_slice($story, 0, 100);
  foreach ($story as $b) {
    if (!is_array($b)) { continue; }
    $t = (string)($b['type'] ?? '');
    if ($t === 'rich') {
      $c['story'][] = ['type' => 'rich', 'html' => cf_sanitize_html($b['html'] ?? '', false)];
    } elseif ($t === 'numbers') {
      $items = [];
      foreach (array_slice(is_array($b['items'] ?? null) ? $b['items'] : [], 0, 6) as $it) {
        $items[] = ['value' => v_str($it['value'] ?? '', 20), 'label' => v_str($it['label'] ?? '', 60)];
      }
      $c['story'][] = ['type' => 'numbers', 'items' => $items];
    } elseif ($t === 'owner') {
      $c['story'][] = [
        'type' => 'owner',
        'avatarText' => v_str($b['avatarText'] ?? '', 4),
        'image' => v_image_path($b['image'] ?? ''),
        'name' => v_str($b['name'] ?? '', 100),
        'title' => v_str($b['title'] ?? '', 200),
      ];
    } elseif ($t === 'funds') {
      $rows = [];
      foreach (array_slice(is_array($b['rows'] ?? null) ? $b['rows'] : [], 0, 30) as $r) {
        $rows[] = ['label' => v_str($r['label'] ?? '', 100), 'amount' => v_int($r['amount'] ?? 0, 0, 2000000000)];
      }
      $c['story'][] = ['type' => 'funds', 'rows' => $rows];
    } elseif ($t === 'schedule') {
      $items = [];
      foreach (array_slice(is_array($b['items'] ?? null) ? $b['items'] : [], 0, 30) as $it) {
        $items[] = ['date' => v_str($it['date'] ?? '', 40), 'title' => v_str($it['title'] ?? '', 120), 'desc' => v_str($it['desc'] ?? '', 300)];
      }
      $c['story'][] = ['type' => 'schedule', 'items' => $items];
    } elseif ($t === 'stretch') {
      $items = [];
      foreach (array_slice(is_array($b['items'] ?? null) ? $b['items'] : [], 0, 20) as $it) {
        $st = v_str($it['status'] ?? '未達', 10);
        if (!in_array($st, ['達成', '挑戦中', '未達'], true)) { $st = '未達'; }
        $items[] = ['amount' => v_str($it['amount'] ?? '', 20), 'title' => v_str($it['title'] ?? '', 120), 'label' => v_str($it['label'] ?? '', 120), 'status' => $st];
      }
      $c['story'][] = ['type' => 'stretch', 'items' => $items];
    }
    /* 旧形式(h2/p等)は編集画面側でrichへ変換済みの想定。未知タイプは破棄 */
  }

  /* リターン */
  $rw = is_array($raw['rewards'] ?? null) ? $raw['rewards'] : [];
  $items = [];
  $noUrlCount = 0;
  $srcItems = array_slice(is_array($rw['items'] ?? null) ? $rw['items'] : [], 0, 50);
  foreach ($srcItems as $idx => $r) {
    if (!is_array($r)) { continue; }
    $p = 'rewards.items.' . $idx;
    $images = [];
    foreach (array_slice(is_array($r['images'] ?? null) ? $r['images'] : [], 0, 20) as $img) {
      $ip = v_image_path($img);
      if ($ip !== '') { $images[] = $ip; }
    }
    $stockLeftRaw = $r['stockLeft'] ?? '';
    $stockLeft = is_numeric($stockLeftRaw) ? v_int($stockLeftRaw, 0, 1000000) : v_str($stockLeftRaw, 20);
    $stockTotal = ($r['stockTotal'] === null || $r['stockTotal'] === '') ? null : v_int($r['stockTotal'], 0, 1000000);
    $soldout = v_bool($r['soldout'] ?? false);
    if (is_int($stockLeft) && $stockTotal !== null && $stockLeft > $stockTotal) {
      $errors[] = ['path' => $p . '.stockLeft', 'message' => '「残り数」が「総数」を超えています（' . $stockLeft . ' / ' . $stockTotal . '）'];
    }
    if ($soldout && is_int($stockLeft) && $stockLeft > 0) {
      $errors[] = ['path' => $p . '.soldout', 'message' => '完売設定なのに残り数が ' . $stockLeft . ' あります'];
    }
    $btnUrl = v_myasp_url($r['buttonUrl'] ?? '', $errors, $p . '.buttonUrl');
    if ($btnUrl === '' && !$soldout) { $noUrlCount++; }
    $badgeType = v_str($r['badgeType'] ?? 'normal', 10);
    if (!in_array($badgeType, ['normal', 'popular', 'soldout'], true)) { $badgeType = 'normal'; }
    $items[] = [
      'badge' => v_str($r['badge'] ?? '', 30),
      'badgeType' => $badgeType,
      'image' => '',
      'images' => $images,
      'imageNote' => v_str($r['imageNote'] ?? '', 100),
      'imageGreen' => v_bool($r['imageGreen'] ?? false),
      'price' => v_int($r['price'] ?? 0, 0, 100000000),
      'title' => v_str($r['title'] ?? '', 150),
      'desc' => cf_sanitize_html($r['desc'] ?? '', true, 8000),
      'buttonUrl' => $btnUrl,
      'buttonLabel' => v_str($r['buttonLabel'] ?? '', 40),
      'stockLeft' => $stockLeft,
      'stockTotal' => $stockTotal,
      'delivery' => v_str($r['delivery'] ?? '', 60),
      'featured' => v_bool($r['featured'] ?? false),
      'soldout' => $soldout,
    ];
  }
  if ($noUrlCount > 0) {
    $warnings[] = '申込リンク（MyASP決済URL）が未設定のリターンが ' . $noUrlCount . ' 件あります';
  }
  $c['rewards'] = [
    'title' => v_str($rw['title'] ?? 'リターン', 60),
    'sub' => v_str($rw['sub'] ?? '', 200),
    'items' => $items,
  ];

  /* FAQ */
  $c['faq'] = [];
  foreach (array_slice(is_array($raw['faq'] ?? null) ? $raw['faq'] : [], 0, 30) as $f) {
    if (!is_array($f)) { continue; }
    $c['faq'][] = ['q' => v_str($f['q'] ?? '', 200), 'a' => cf_sanitize_html($f['a'] ?? '', true, 4000)];
  }

  /* 支援者ウォール */
  $bw = is_array($raw['backersWall'] ?? null) ? $raw['backersWall'] : [];
  $bwItems = [];
  foreach (array_slice(is_array($bw['items'] ?? null) ? $bw['items'] : [], 0, 200) as $b) {
    if (!is_array($b)) { continue; }
    $bwItems[] = [
      'name' => v_str($b['name'] ?? '', 60),
      'amount' => v_int($b['amount'] ?? 0, 0, 100000000),
      'comment' => v_str($b['comment'] ?? '', 300),
    ];
  }
  $c['backersWall'] = ['note' => v_str($bw['note'] ?? '', 300), 'items' => $bwItems];

  /* フッター */
  $ft = is_array($raw['footer'] ?? null) ? $raw['footer'] : [];
  $cols = [];
  foreach (array_slice(is_array($ft['cols'] ?? null) ? $ft['cols'] : [], 0, 6) as $col) {
    if (!is_array($col)) { continue; }
    $links = [];
    foreach (array_slice(is_array($col['links'] ?? null) ? $col['links'] : [], 0, 15) as $l) {
      $href = v_str($l['href'] ?? '', 500);
      if ($href !== '' && $href[0] !== '#' && !preg_match('#^https://#', $href)) { $href = '#'; }
      $links[] = ['label' => v_str($l['label'] ?? '', 60), 'href' => $href === '' ? '#' : $href];
    }
    $cols[] = ['title' => v_str($col['title'] ?? '', 60), 'links' => $links];
  }
  $c['footer'] = [
    'brandTitle' => v_str($ft['brandTitle'] ?? '', 100),
    'company' => cf_sanitize_html($ft['company'] ?? '', true, 2000),
    'cols' => $cols,
    'bottom' => cf_sanitize_html($ft['bottom'] ?? '', true, 2000),
  ];

  return $c;
}

/* ---------- 公開ページ(index.html)の読み書き ---------- */
const CONTENT_RE = '/(<script type="application\/json" id="content-data">)([\s\S]*?)(<\/script>)/';

function published_read(): array {
  $file = __DIR__ . '/index.html';
  if (!file_exists($file)) { fail('index.html が見つかりません', 500); }
  $html = (string)file_get_contents($file);
  if (!preg_match(CONTENT_RE, $html, $m)) { fail('index.html にコンテンツ枠が見つかりません', 500); }
  $c = json_decode($m[2], true);
  if (!is_array($c)) { fail('公開中のコンテンツデータが壊れています', 500); }
  return $c;
}
function published_write(array $content): void {
  $file = __DIR__ . '/index.html';
  $html = (string)file_get_contents($file);
  if (!preg_match(CONTENT_RE, $html)) { fail('index.html にコンテンツ枠が見つかりません', 500); }
  /* バックアップ（非公開領域・30世代） */
  $bkDir = cf_private_dir() . '/backups';
  @copy($file, $bkDir . '/index-' . date('Ymd-His') . '.html');
  $bks = glob($bkDir . '/index-*.html') ?: [];
  if (count($bks) > 30) {
    sort($bks);
    foreach (array_slice($bks, 0, count($bks) - 30) as $old) { @unlink($old); }
  }
  $json = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
  $json = str_replace('</', '<\/', (string)$json);
  $new = preg_replace_callback(CONTENT_RE, function ($m) use ($json) {
    return $m[1] . "\n" . $json . "\n" . $m[3];
  }, $html, 1);
  $tmp = $file . '.tmp';
  if (file_put_contents($tmp, $new) === false) { fail('公開ファイルの書き込みに失敗しました', 500); }
  if (!rename($tmp, $file)) { @unlink($tmp); fail('公開ファイルの置き換えに失敗しました', 500); }
}

/* ---------- 下書き ---------- */
function draft_load(): array {
  $d = js_load('draft.json', []);
  if (!$d) {
    $d = [
      'rev' => 1,
      'state' => 'published',
      'content' => published_read(),
      'updatedBy' => '(初期化)',
      'updatedAt' => date('Y-m-d H:i:s'),
      'requestedBy' => '', 'requestedAt' => '',
      'approvals' => [],
      'rejectReason' => '', 'rejectBy' => '', 'rejectAt' => '',
      'publishedAt' => '', 'publishedBy' => '',
    ];
    js_save('draft.json', $d);
  }
  return $d;
}
function draft_public(array $d): array {
  return [
    'rev' => $d['rev'], 'state' => $d['state'],
    'updatedBy' => $d['updatedBy'], 'updatedAt' => $d['updatedAt'],
    'requestedBy' => $d['requestedBy'], 'requestedAt' => $d['requestedAt'],
    'approvals' => array_map(function ($a) { return ['user' => $a['user'], 'at' => $a['at']]; }, $d['approvals']),
    'rejectReason' => $d['rejectReason'], 'rejectBy' => $d['rejectBy'], 'rejectAt' => $d['rejectAt'],
    'publishedAt' => $d['publishedAt'], 'publishedBy' => $d['publishedBy'],
  ];
}

/* ---------- 外部データ取得テスト（承認前チェック用） ---------- */
function datasource_test(string $url): array {
  $ch = curl_init($url . (strpos($url, '?') !== false ? '&' : '?') . 'nc=' . time());
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_TIMEOUT => 12, CURLOPT_USERAGENT => 'cf-editor-check',
  ]);
  $body = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  if ($body === false || $code !== 200) { return ['ok' => false, 'message' => '取得失敗 (HTTP ' . $code . ')']; }
  $rows = [];
  $j = json_decode((string)$body, true);
  if (is_array($j)) {
    $arr = isset($j['supporters']) && is_array($j['supporters']) ? $j['supporters'] : (is_array($j) ? $j : []);
    foreach ($arr as $r) {
      $amt = is_array($r) ? (int)preg_replace('/[^0-9]/', '', (string)($r['amount'] ?? ($r[1] ?? '0'))) : 0;
      if ($amt > 0) { $rows[] = $amt; }
    }
  } else {
    foreach (explode("\n", (string)$body) as $line) {
      $cells = str_getcsv($line);
      $amt = (int)preg_replace('/[^0-9]/', '', (string)($cells[1] ?? ''));
      if ($amt > 0) { $rows[] = $amt; }
    }
  }
  return ['ok' => true, 'count' => count($rows), 'sum' => array_sum($rows)];
}

/* ============================================================
   公開モード
   'direct'   = ログインした利用者なら誰でも即公開できる（既定）
   'approval' = 申請者と異なる承認者2名の承認で公開（editor-config.php で
                'publish_mode' => 'approval' を設定した場合）
   ============================================================ */
function cf_publish_mode(): string {
  $m = (string)(cf_config()['publish_mode'] ?? 'direct');
  return $m === 'approval' ? 'approval' : 'direct';
}

/* ============================================================
   ルーティング
   ============================================================ */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  respond(['service' => 'cf-editor-api', 'version' => CF_VERSION, 'error' => 'POSTのみ受け付けます'], 405);
}

$rawBody = file_get_contents('php://input');
$in = json_decode((string)$rawBody, true);
if (!is_array($in)) { $in = []; }
$action = (string)($in['action'] ?? '');

/* pingだけは設定前でも応答（編集画面がセットアップ状態を表示するため） */
if ($action === 'ping') {
  $configured = file_exists(__DIR__ . '/editor-config.php');
  $auth = false; $user = null;
  if ($configured) {
    cf_config();
    cf_session_start();
    $u = current_user();
    if ($u) { $auth = true; $user = ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role']]; }
  }
  respond(['ok' => true, 'version' => CF_VERSION, 'configured' => $configured, 'authenticated' => $auth, 'user' => $user]);
}

cf_config();          /* 未設定ならここで503停止 */
cf_same_origin();     /* 同一オリジンのみ許可 */
cf_session_start();

switch ($action) {

  /* ============ 認証 ============ */
  case 'login': {
    $id = v_str($in['user'] ?? '', 40);
    $pw = (string)($in['pass'] ?? '');
    if ($id === '' || $pw === '') { fail('IDとパスワードを入力してください', 422); }
    $lock = cf_lock();
    $users = users_load();
    $i = user_find($users, $id);
    if ($i === null) { cf_unlock($lock); usleep(400000); audit('login_fail', 'unknown:' . $id); fail('IDまたはパスワードが違います', 401); }
    $u = $users['users'][$i];
    if (!empty($u['disabled'])) { cf_unlock($lock); fail('このアカウントは停止されています。管理者に連絡してください', 403); }
    /* 15分以内に5回失敗 → 一時停止 */
    $now = time();
    $recent = array_values(array_filter($u['failed'] ?? [], function ($t) use ($now) { return $now - $t < 900; }));
    if (count($recent) >= 5) {
      cf_unlock($lock);
      audit('login_locked', $id);
      fail('試行回数が上限を超えました。15分ほど待ってからやり直してください', 429);
    }
    if (!password_verify($pw, $u['hash'])) {
      $recent[] = $now;
      $users['users'][$i]['failed'] = $recent;
      js_save('users.json', $users);
      cf_unlock($lock);
      usleep(400000);
      audit('login_fail', $id);
      fail('IDまたはパスワードが違います', 401);
    }
    $users['users'][$i]['failed'] = [];
    js_save('users.json', $users);
    cf_unlock($lock);
    session_regenerate_id(true);
    $_SESSION['uid'] = $u['id'];
    $_SESSION['role'] = $u['role'];
    $_SESSION['login_at'] = time();
    $_SESSION['last_at'] = time();
    unset($_SESSION['csrf']);
    audit('login', $u['id']);
    respond(['ok' => true, 'user' => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role']], 'mustChange' => !empty($u['must_change']), 'csrf' => cf_csrf()]);
  }

  case 'logout': {
    audit('logout');
    $_SESSION = [];
    session_destroy();
    respond(['ok' => true]);
  }

  case 'session': {
    $u = current_user();
    if (!$u) { fail('ログインが必要です', 401); }
    respond(['ok' => true, 'user' => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role']], 'mustChange' => !empty($u['must_change']), 'csrf' => cf_csrf(), 'version' => CF_VERSION]);
  }

  case 'change_password': {
    $u = require_auth('editor');
    csrf_check($in);
    $old = (string)($in['old'] ?? '');
    $new = (string)($in['new'] ?? '');
    if (mb_strlen($new) < 10) { fail('新しいパスワードは10文字以上にしてください', 422); }
    if ($new === $old) { fail('現在と同じパスワードは使用できません', 422); }
    $lock = cf_lock();
    $users = users_load();
    $i = user_find($users, $u['id']);
    if ($i === null || !password_verify($old, $users['users'][$i]['hash'])) {
      cf_unlock($lock);
      fail('現在のパスワードが違います', 401);
    }
    $users['users'][$i]['hash'] = password_hash($new, PASSWORD_DEFAULT);
    $users['users'][$i]['must_change'] = false;
    js_save('users.json', $users);
    cf_unlock($lock);
    session_regenerate_id(true);
    audit('change_password');
    respond(['ok' => true, 'csrf' => cf_csrf()]);
  }

  /* ============ 内容 ============ */
  case 'get_state': {
    $u = require_auth('editor');
    $d = draft_load();
    respond([
      'ok' => true,
      'user' => ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role']],
      'mustChange' => !empty($u['must_change']),
      'csrf' => cf_csrf(),
      'version' => CF_VERSION,
      'publishMode' => cf_publish_mode(),
      'draft' => draft_public($d),
      'content' => $d['content'],
    ]);
  }

  case 'save_draft': {
    $u = require_auth('editor');
    csrf_check($in);
    $baseRev = (int)($in['baseRev'] ?? 0);
    $errors = []; $warnings = [];
    $clean = validate_content($in['content'] ?? null, $errors, $warnings);
    $lock = cf_lock();
    $d = draft_load();
    if (!in_array($d['state'], ['draft', 'rejected', 'published'], true)) {
      cf_unlock($lock);
      fail('承認手続き中のため保存できません。取り下げるか、承認/差し戻しを待ってください', 409, ['state' => $d['state']]);
    }
    if ($baseRev !== (int)$d['rev']) {
      cf_unlock($lock);
      fail('他の利用者が先に保存しています。最新を読み込み直してください', 409, [
        'currentRev' => $d['rev'], 'updatedBy' => $d['updatedBy'], 'updatedAt' => $d['updatedAt'],
      ]);
    }
    $d['rev'] = (int)$d['rev'] + 1;
    $d['state'] = 'draft';
    $d['content'] = $clean;
    $d['updatedBy'] = $u['id'];
    $d['updatedAt'] = date('Y-m-d H:i:s');
    $d['approvals'] = [];
    js_save('draft.json', $d);
    cf_unlock($lock);
    audit('save_draft', 'rev=' . $d['rev']);
    respond(['ok' => true, 'rev' => $d['rev'], 'state' => $d['state'], 'warnings' => $warnings, 'fieldErrors' => $errors]);
  }

  /* ============ 承認フロー ============ */
  case 'request_approval': {
    $u = require_auth('editor');
    csrf_check($in);
    $lock = cf_lock();
    $d = draft_load();
    if ((int)($in['rev'] ?? 0) !== (int)$d['rev']) { cf_unlock($lock); fail('改訂番号が一致しません。最新を確認してください', 409, ['currentRev' => $d['rev']]); }
    if (!in_array($d['state'], ['draft', 'rejected'], true)) { cf_unlock($lock); fail('現在の状態（' . $d['state'] . '）からは承認依頼できません', 409); }
    $errors = []; $warnings = [];
    $clean = validate_content($d['content'], $errors, $warnings);
    if ($errors) { cf_unlock($lock); fail('入力内容にエラーがあります。修正してから承認依頼してください', 422, ['fieldErrors' => $errors, 'warnings' => $warnings]); }
    if (!empty($clean['dataSource']['url'])) {
      $t = datasource_test($clean['dataSource']['url']);
      if (!$t['ok']) {
        cf_unlock($lock);
        fail('MyASP連携データの取得に失敗しています（' . $t['message'] . '）。取得できる状態になるまで承認依頼できません', 422);
      }
    }
    if ($warnings && empty($in['ackWarnings'])) {
      cf_unlock($lock);
      fail('確認が必要な警告があります', 422, ['warnings' => $warnings, 'needAck' => true]);
    }
    $d['state'] = 'pending';
    $d['requestedBy'] = $u['id'];
    $d['requestedAt'] = date('Y-m-d H:i:s');
    $d['approvals'] = [];
    $d['rejectReason'] = ''; $d['rejectBy'] = ''; $d['rejectAt'] = '';
    js_save('draft.json', $d);
    cf_unlock($lock);
    audit('request_approval', 'rev=' . $d['rev']);
    respond(['ok' => true, 'state' => $d['state'], 'rev' => $d['rev'], 'warnings' => $warnings]);
  }

  case 'cancel_request': {
    $u = require_auth('editor');
    csrf_check($in);
    $lock = cf_lock();
    $d = draft_load();
    if (!in_array($d['state'], ['pending', 'approved1'], true)) { cf_unlock($lock); fail('取り下げできる状態ではありません', 409); }
    if ($u['id'] !== $d['requestedBy'] && ROLE_RANK[$u['role']] < ROLE_RANK['approver']) {
      cf_unlock($lock); fail('申請者本人または承認者のみ取り下げできます', 403);
    }
    $d['state'] = 'draft';
    $d['approvals'] = [];
    js_save('draft.json', $d);
    cf_unlock($lock);
    audit('cancel_request', 'rev=' . $d['rev']);
    respond(['ok' => true, 'state' => 'draft', 'rev' => $d['rev']]);
  }

  case 'approve': {
    $u = require_auth('approver');
    csrf_check($in);
    $lock = cf_lock();
    $d = draft_load();
    if ((int)($in['rev'] ?? 0) !== (int)$d['rev']) { cf_unlock($lock); fail('改訂番号が一致しません（承認対象が変更された可能性）', 409, ['currentRev' => $d['rev']]); }
    if ($d['state'] !== 'pending') { cf_unlock($lock); fail('1人目の承認ができる状態ではありません（現在: ' . $d['state'] . '）', 409); }
    if ($u['id'] === $d['requestedBy']) { cf_unlock($lock); fail('申請者本人は承認できません', 403); }
    $d['approvals'] = [['user' => $u['id'], 'at' => date('Y-m-d H:i:s'), 'rev' => $d['rev']]];
    $d['state'] = 'approved1';
    js_save('draft.json', $d);
    cf_unlock($lock);
    audit('approve_1st', 'rev=' . $d['rev']);
    respond(['ok' => true, 'state' => $d['state'], 'rev' => $d['rev']]);
  }

  case 'reject': {
    $u = require_auth('approver');
    csrf_check($in);
    $reason = v_str($in['reason'] ?? '', 1000);
    if ($reason === '') { fail('差し戻しの理由を入力してください', 422); }
    $lock = cf_lock();
    $d = draft_load();
    if (!in_array($d['state'], ['pending', 'approved1'], true)) { cf_unlock($lock); fail('差し戻しできる状態ではありません', 409); }
    $d['state'] = 'rejected';
    $d['rejectReason'] = $reason;
    $d['rejectBy'] = $u['id'];
    $d['rejectAt'] = date('Y-m-d H:i:s');
    $d['approvals'] = [];
    js_save('draft.json', $d);
    cf_unlock($lock);
    audit('reject', 'rev=' . $d['rev'] . ' reason=' . mb_substr($reason, 0, 100));
    respond(['ok' => true, 'state' => 'rejected', 'rev' => $d['rev']]);
  }

  case 'publish': {
    $direct = (cf_publish_mode() === 'direct');
    $u = require_auth($direct ? 'editor' : 'approver');
    csrf_check($in);
    $lock = cf_lock();
    $d = draft_load();
    if ((int)($in['rev'] ?? 0) !== (int)$d['rev']) { cf_unlock($lock); fail('改訂番号が一致しません（内容が変更された可能性）', 409, ['currentRev' => $d['rev']]); }
    if (!$direct) {
      /* 承認モード: 申請者と異なる承認者2名が必要 */
      if ($d['state'] !== 'approved1') { cf_unlock($lock); fail('公開には1人目の承認が必要です（現在: ' . $d['state'] . '）', 409); }
      if ($u['id'] === $d['requestedBy']) { cf_unlock($lock); fail('申請者本人は公開承認できません', 403); }
      $first = $d['approvals'][0]['user'] ?? '';
      if ($u['id'] === $first) { cf_unlock($lock); fail('同じ利用者が2回承認することはできません。別の承認者が必要です', 403); }
    }
    $errors = []; $warnings = [];
    $clean = validate_content($d['content'], $errors, $warnings);
    if ($errors) { cf_unlock($lock); fail('公開前チェックでエラーが見つかりました', 422, ['fieldErrors' => $errors]); }
    published_write($clean);
    if ($direct) {
      $d['approvals'] = [];
    } else {
      $d['approvals'][] = ['user' => $u['id'], 'at' => date('Y-m-d H:i:s'), 'rev' => $d['rev']];
    }
    $d['state'] = 'published';
    $d['content'] = $clean;
    $d['publishedAt'] = date('Y-m-d H:i:s');
    $d['publishedBy'] = $u['id'];
    js_save('draft.json', $d);
    js_save('published.json', ['at' => $d['publishedAt'], 'by' => $u['id'], 'rev' => $d['rev'], 'content' => $clean]);
    cf_unlock($lock);
    audit($direct ? 'publish_direct' : 'publish', 'rev=' . $d['rev']);
    respond(['ok' => true, 'state' => 'published', 'rev' => $d['rev'], 'publishedAt' => $d['publishedAt']]);
  }

  /* ============ ファイル ============ */
  case 'upload_image': {
    $u = require_auth('editor');
    csrf_check($in);
    $b64 = (string)($in['base64'] ?? '');
    if ($b64 === '') { fail('画像データがありません', 422); }
    if (strlen($b64) > 9000000) { fail('画像が大きすぎます（6MBまで）', 422); }
    $bin = base64_decode($b64, true);
    if ($bin === false || strlen($bin) > 6 * 1024 * 1024) { fail('画像データが不正か、6MBを超えています', 422); }
    $info = @getimagesizefromstring($bin);
    if ($info === false) { fail('画像ファイルとして認識できません', 422); }
    $mime = $info['mime'] ?? '';
    $extMap = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extMap[$mime])) { fail('対応形式はJPEG・PNG・WebPのみです', 422); }
    if ($info[0] > 4000 || $info[1] > 4000) { fail('画像サイズは4000px四方までです（' . $info[0] . '×' . $info[1] . '）', 422); }
    $ext = $extMap[$mime];
    $name = 'img-' . date('Ymd') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dir = __DIR__ . '/images';
    if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
    $saved = false;
    if (function_exists('imagecreatefromstring')) {
      $im = @imagecreatefromstring($bin);   /* 再エンコードで位置情報などを除去 */
      if ($im !== false) {
        if ($ext === 'jpg') { $saved = imagejpeg($im, $dir . '/' . $name, 88); }
        elseif ($ext === 'png') { imagesavealpha($im, true); $saved = imagepng($im, $dir . '/' . $name, 6); }
        elseif ($ext === 'webp' && function_exists('imagewebp')) { imagesavealpha($im, true); $saved = imagewebp($im, $dir . '/' . $name, 88); }
        imagedestroy($im);
      }
    }
    if (!$saved) { $saved = (file_put_contents($dir . '/' . $name, $bin) !== false); }
    if (!$saved) { fail('画像の保存に失敗しました', 500); }
    audit('upload_image', $name . ' (' . $info[0] . 'x' . $info[1] . ')');
    respond(['ok' => true, 'path' => 'images/' . $name]);
  }

  /* ============ 運用 ============ */
  case 'history': {
    require_auth('editor');
    $file = cf_private_dir() . '/history.jsonl';
    $rows = [];
    if (file_exists($file)) {
      $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
      foreach (array_slice($lines, -200) as $line) {
        $j = json_decode($line, true);
        if (is_array($j)) { unset($j['ip']); $rows[] = $j; }
      }
    }
    respond(['ok' => true, 'items' => array_reverse($rows)]);
  }

  case 'backups_list': {
    require_auth('approver');
    $files = glob(cf_private_dir() . '/backups/index-*.html') ?: [];
    rsort($files);
    $items = array_map(function ($f) { return ['name' => basename($f), 'size' => filesize($f), 'at' => date('Y-m-d H:i:s', (int)filemtime($f))]; }, $files);
    respond(['ok' => true, 'items' => $items]);
  }

  case 'restore': {
    $u = require_auth('approver');
    csrf_check($in);
    $name = (string)($in['name'] ?? '');
    if (!preg_match('/^index-\d{8}-\d{6}\.html$/', $name)) { fail('バックアップ名が不正です', 422); }
    $src = cf_private_dir() . '/backups/' . $name;
    if (!file_exists($src)) { fail('指定のバックアップが見つかりません', 404); }
    $lock = cf_lock();
    /* 復元前の状態も追加バックアップ */
    @copy(__DIR__ . '/index.html', cf_private_dir() . '/backups/index-' . date('Ymd-His') . '.html');
    if (!@copy($src, __DIR__ . '/index.html')) { cf_unlock($lock); fail('復元に失敗しました', 500); }
    /* 下書きも復元後の公開内容へ合わせる */
    $d = draft_load();
    $d['rev'] = (int)$d['rev'] + 1;
    $d['state'] = 'published';
    $d['content'] = published_read();
    $d['updatedBy'] = $u['id'];
    $d['updatedAt'] = date('Y-m-d H:i:s');
    $d['approvals'] = [];
    js_save('draft.json', $d);
    cf_unlock($lock);
    audit('restore', $name);
    respond(['ok' => true, 'restored' => $name, 'rev' => $d['rev']]);
  }

  /* ============ 利用者管理（管理者） ============ */
  case 'users_list': {
    require_auth('admin');
    $users = users_load();
    $items = array_map(function ($u) {
      return ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'disabled' => !empty($u['disabled']), 'mustChange' => !empty($u['must_change']), 'createdAt' => $u['created_at'] ?? ''];
    }, $users['users']);
    respond(['ok' => true, 'items' => $items]);
  }

  case 'user_create': {
    $admin = require_auth('admin');
    csrf_check($in);
    $id = v_str($in['id'] ?? '', 40);
    $name = v_str($in['name'] ?? '', 60);
    $role = v_str($in['role'] ?? 'editor', 10);
    $temp = (string)($in['tempPassword'] ?? '');
    if (!preg_match('/^[a-z0-9_\-]{3,20}$/', $id)) { fail('IDは半角英小文字・数字・-_ の3〜20文字にしてください', 422); }
    if ($name === '') { fail('表示名を入力してください', 422); }
    if (!isset(ROLE_RANK[$role])) { fail('権限の指定が不正です', 422); }
    if (mb_strlen($temp) < 10) { fail('仮パスワードは10文字以上にしてください', 422); }
    $lock = cf_lock();
    $users = users_load();
    if (user_find($users, $id) !== null) { cf_unlock($lock); fail('そのIDは既に使われています', 422); }
    $users['users'][] = [
      'id' => $id, 'name' => $name, 'role' => $role,
      'hash' => password_hash($temp, PASSWORD_DEFAULT),
      'must_change' => true, 'disabled' => false, 'failed' => [],
      'created_at' => date('Y-m-d H:i:s'), 'created_by' => $admin['id'],
    ];
    js_save('users.json', $users);
    cf_unlock($lock);
    audit('user_create', $id . ' role=' . $role);
    respond(['ok' => true]);
  }

  case 'user_set': {
    $admin = require_auth('admin');
    csrf_check($in);
    $id = v_str($in['id'] ?? '', 40);
    $lock = cf_lock();
    $users = users_load();
    $i = user_find($users, $id);
    if ($i === null) { cf_unlock($lock); fail('利用者が見つかりません', 404); }
    if (array_key_exists('disabled', $in)) {
      if ($id === $admin['id'] && v_bool($in['disabled'])) { cf_unlock($lock); fail('自分自身は停止できません', 422); }
      $users['users'][$i]['disabled'] = v_bool($in['disabled']);
    }
    if (!empty($in['role']) && isset(ROLE_RANK[(string)$in['role']])) {
      $users['users'][$i]['role'] = (string)$in['role'];
    }
    if (!empty($in['tempPassword'])) {
      $temp = (string)$in['tempPassword'];
      if (mb_strlen($temp) < 10) { cf_unlock($lock); fail('仮パスワードは10文字以上にしてください', 422); }
      $users['users'][$i]['hash'] = password_hash($temp, PASSWORD_DEFAULT);
      $users['users'][$i]['must_change'] = true;
      $users['users'][$i]['failed'] = [];
    }
    js_save('users.json', $users);
    cf_unlock($lock);
    audit('user_set', $id);
    respond(['ok' => true]);
  }

  default:
    fail('不明な操作です: ' . $action, 400);
}
