<?php
/* ============================================================
   編集アプリ用 中継API（自社サーバー設置用）v2

   これを自社サーバー（PHP 7.4+）の、index.html と同じフォルダに
   アップロードすると、編集メンバーは「共通パスワードだけ」で
   編集アプリから公開・画像アップロードができるようになります。

   ■ 動作モード（editor-config.php の $MODE で選択）
     'local'  … このサーバー上の index.html / images/ を直接更新（推奨・既定）
                → GitHubトークン不要。反映は一瞬。公開のたびに backups/ へ自動バックアップ。
     'github' … GitHubリポジトリを更新（GitHub Pages運用時・トークン必要）

   ■ 設置手順（1回だけ）
   このファイルを index.html と同じフォルダにアップロードするだけ。
   設定ファイルもパスワードも【不要】で、すぐに使えます。

   ■ パスワードを掛けたい場合（任意）
   同じフォルダに editor-config.php を作成して下記を記入
   （※GitHubには絶対にコミットしない。.gitignore で除外済み）

      <?php
      $EDITOR_PASSWORD = 'メンバー共通のパスワード';
      $MODE = 'local';
      // ↓ $MODE = 'github' のときだけ必要
      $GITHUB_TOKEN  = '';
      $GITHUB_OWNER  = 'o-arakawa';
      $GITHUB_REPO   = 'oda-crowdfunding';
      $GITHUB_BRANCH = 'main';
   ============================================================ */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

/* 設定ファイル（editor-config.php）は【任意】。
   無い場合は「ローカル直接更新・パスワード無し」で動作します。 */
$EDITOR_PASSWORD = '';
$MODE = 'local';
$cfgFile = __DIR__ . '/editor-config.php';
if (file_exists($cfgFile)) { require $cfgFile; }
if (!isset($MODE) || $MODE === '') $MODE = 'local';
if (!isset($EDITOR_PASSWORD)) $EDITOR_PASSWORD = '';

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) { http_response_code(400); echo json_encode(['error' => 'リクエスト形式が不正です'], JSON_UNESCAPED_UNICODE); exit; }

/* パスワードが設定されている場合のみ照合（総当たり対策で少し待つ） */
if ($EDITOR_PASSWORD !== '') {
  if (!isset($in['password']) || !hash_equals((string)$EDITOR_PASSWORD, (string)$in['password'])) {
    usleep(500000);
    http_response_code(401);
    echo json_encode(['error' => 'パスワードが違います（🔐接続設定で共通パスワードを入力してください）'], JSON_UNESCAPED_UNICODE);
    exit;
  }
}

function fail($msg, $status = 502) {
  http_response_code($status);
  echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
  exit;
}

$action = isset($in['action']) ? $in['action'] : '';
$CONTENT_RE = '/(<script type="application\/json" id="content-data">)([\s\S]*?)(<\/script>)/';

/* ============================================================
   モード: local … サーバー上のファイルを直接更新
   ============================================================ */
if ($MODE === 'local') {

  $INDEX = __DIR__ . '/index.html';

  if ($action === 'get') {
    if (!file_exists($INDEX)) fail('index.html が見つかりません', 500);
    echo json_encode(['html' => file_get_contents($INDEX)], JSON_UNESCAPED_UNICODE);
    exit;
  }

  if ($action === 'publish') {
    if (!isset($in['content']) || $in['content'] === '') fail('公開するデータがありません', 400);
    json_decode($in['content']);
    if (json_last_error() !== JSON_ERROR_NONE) fail('データがJSON形式ではありません', 400);
    if (!file_exists($INDEX)) fail('index.html が見つかりません', 500);

    $html = file_get_contents($INDEX);
    if (!preg_match($CONTENT_RE, $html)) fail('サイトHTML内にコンテンツデータ枠が見つかりません', 500);

    /* バックアップ（最新30世代を保持） */
    $bkDir = __DIR__ . '/backups';
    if (!is_dir($bkDir)) @mkdir($bkDir, 0755, true);
    if (is_dir($bkDir)) {
      @copy($INDEX, $bkDir . '/index-' . date('Ymd-His') . '.html');
      $bks = glob($bkDir . '/index-*.html');
      if ($bks && count($bks) > 30) {
        sort($bks);
        foreach (array_slice($bks, 0, count($bks) - 30) as $old) @unlink($old);
      }
    }

    $content = $in['content'];
    $newHtml = preg_replace_callback($CONTENT_RE, function ($m) use ($content) {
      return $m[1] . "\n" . $content . "\n" . $m[3];
    }, $html, 1);

    $tmp = $INDEX . '.tmp';
    if (file_put_contents($tmp, $newHtml) === false) fail('書き込みに失敗しました（フォルダのパーミッションを確認してください）', 500);
    if (!rename($tmp, $INDEX)) { @unlink($tmp); fail('ファイルの置き換えに失敗しました', 500); }

    echo json_encode(['ok' => true, 'instant' => true]);
    exit;
  }

  if ($action === 'upload') {
    if (empty($in['base64'])) fail('画像データがありません', 400);
    if (strlen($in['base64']) > 8 * 1024 * 1024) fail('画像が大きすぎます（6MBまで）', 400);
    $bin = base64_decode($in['base64'], true);
    if ($bin === false) fail('画像データが壊れています', 400);
    if (function_exists('getimagesizefromstring') && getimagesizefromstring($bin) === false) fail('画像ファイルではありません', 400);

    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', isset($in['filename']) ? basename($in['filename']) : 'image.jpg');
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg','jpeg','png','gif','webp'])) fail('対応していない画像形式です（jpg/png/gif/webp）', 400);

    $imgDir = __DIR__ . '/images';
    if (!is_dir($imgDir)) @mkdir($imgDir, 0755, true);
    $path = 'images/' . time() . '-' . $name;
    if (file_put_contents(__DIR__ . '/' . $path, $bin) === false) fail('画像の保存に失敗しました（パーミッションを確認）', 500);

    echo json_encode(['ok' => true, 'path' => $path]);
    exit;
  }

  http_response_code(400);
  echo json_encode(['error' => '不明な操作です'], JSON_UNESCAPED_UNICODE);
  exit;
}

/* ============================================================
   モード: github … GitHubリポジトリを更新（Pages運用時）
   ============================================================ */
function gh($method, $path, $body = null) {
  global $GITHUB_TOKEN, $GITHUB_OWNER, $GITHUB_REPO;
  $ch = curl_init("https://api.github.com/repos/{$GITHUB_OWNER}/{$GITHUB_REPO}/{$path}");
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CUSTOMREQUEST  => $method,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_HTTPHEADER     => [
      'Authorization: Bearer ' . $GITHUB_TOKEN,
      'Accept: application/vnd.github+json',
      'X-GitHub-Api-Version: 2022-11-28',
      'User-Agent: fd-editor-proxy',
      'Content-Type: application/json',
    ],
  ]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
  $res  = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);
  return [$code, json_decode($res, true)];
}

$branch = isset($GITHUB_BRANCH) ? $GITHUB_BRANCH : 'main';

if ($action === 'get') {
  list($c, $d) = gh('GET', "contents/index.html?ref={$branch}");
  if ($c !== 200) fail("GitHubからの取得に失敗 ({$c})");
  echo json_encode(['html' => base64_decode($d['content'])], JSON_UNESCAPED_UNICODE);
  exit;
}

if ($action === 'publish') {
  if (!isset($in['content']) || $in['content'] === '') fail('公開するデータがありません', 400);
  json_decode($in['content']);
  if (json_last_error() !== JSON_ERROR_NONE) fail('データがJSON形式ではありません', 400);

  list($c, $d) = gh('GET', "contents/index.html?ref={$branch}");
  if ($c !== 200) fail("GitHubからの取得に失敗 ({$c})");
  $html = base64_decode($d['content']);
  if (!preg_match($CONTENT_RE, $html)) fail('サイトHTML内にコンテンツデータ枠が見つかりません', 500);

  $content = $in['content'];
  $newHtml = preg_replace_callback($CONTENT_RE, function ($m) use ($content) {
    return $m[1] . "\n" . $content . "\n" . $m[3];
  }, $html, 1);

  list($c2, $d2) = gh('PUT', 'contents/index.html', [
    'message' => '編集アプリ(自社サーバー経由)から更新 ' . date('Y-m-d H:i'),
    'content' => base64_encode($newHtml),
    'sha'     => $d['sha'],
    'branch'  => $branch,
  ]);
  if ($c2 >= 300) fail('公開に失敗 (' . $c2 . ') ' . (isset($d2['message']) ? $d2['message'] : ''));
  echo json_encode(['ok' => true]);
  exit;
}

if ($action === 'upload') {
  if (empty($in['base64'])) fail('画像データがありません', 400);
  if (strlen($in['base64']) > 8 * 1024 * 1024) fail('画像が大きすぎます（6MBまで）', 400);
  $name = preg_replace('/[^A-Za-z0-9._-]/', '_', isset($in['filename']) ? $in['filename'] : 'image.jpg');
  $path = 'images/' . time() . '-' . $name;
  list($c, $d) = gh('PUT', 'contents/' . $path, [
    'message' => '画像アップロード: ' . $name,
    'content' => $in['base64'],
    'branch'  => $branch,
  ]);
  if ($c >= 300) fail('アップロードに失敗 (' . $c . ') ' . (isset($d['message']) ? $d['message'] : ''));
  echo json_encode(['ok' => true, 'path' => $path]);
  exit;
}

http_response_code(400);
echo json_encode(['error' => '不明な操作です'], JSON_UNESCAPED_UNICODE);
