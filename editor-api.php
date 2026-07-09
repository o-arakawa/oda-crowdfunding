<?php
/* ============================================================
   編集アプリ用 中継API（自社サーバー設置用）

   これを自社サーバー（PHP 7.4+ が動くレンタルサーバー）に
   アップロードすると、編集メンバーは「共通パスワードだけ」で
   編集アプリから公開・画像アップロードができるようになります。
   （GitHubアカウント・トークンはメンバーに配らなくてOK）

   ■ 設置手順（管理者・1回だけ）
   1) このファイルをサーバーにアップロード
      例: https://あなたのドメイン/editor-api.php
   2) 同じフォルダに editor-config.php を「サーバー上で直接」作成し、
      下記のフォーマットで記入（※GitHubには絶対にコミットしないこと。
      このリポジトリの .gitignore で除外済みです）

      <?php
      $EDITOR_PASSWORD = 'メンバー共通のパスワード';
      $GITHUB_TOKEN    = 'github_pat_...';   // Contents:Read/Write のFine-grainedトークン
      $GITHUB_OWNER    = 'o-arakawa';
      $GITHUB_REPO     = 'oda-crowdfunding';
      $GITHUB_BRANCH   = 'main';

   3) 編集アプリの「🔐 接続設定」→ 接続方式「自社サーバー経由」で
      このファイルのURLと共通パスワードを設定
   ============================================================ */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

$cfgFile = __DIR__ . '/editor-config.php';
if (!file_exists($cfgFile)) {
  http_response_code(500);
  echo json_encode(['error' => 'サーバーに editor-config.php が設置されていません（設置手順はeditor-api.php冒頭を参照）'], JSON_UNESCAPED_UNICODE);
  exit;
}
require $cfgFile;

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) { http_response_code(400); echo json_encode(['error' => 'リクエスト形式が不正です'], JSON_UNESCAPED_UNICODE); exit; }

/* パスワード確認（総当たり対策で少し待つ） */
if (!isset($in['password']) || !hash_equals((string)$EDITOR_PASSWORD, (string)$in['password'])) {
  usleep(500000);
  http_response_code(401);
  echo json_encode(['error' => 'パスワードが違います'], JSON_UNESCAPED_UNICODE);
  exit;
}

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
function fail($msg, $status = 502) {
  http_response_code($status);
  echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
  exit;
}

$action = isset($in['action']) ? $in['action'] : '';
$branch = $GITHUB_BRANCH;
$CONTENT_RE = '/(<script type="application\/json" id="content-data">)([\s\S]*?)(<\/script>)/';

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
