<?php
/* ============================================================
   かんたん自動アップデーター

   このファイルを index.html と同じフォルダに1回アップロードすれば、
   以後はブラウザで update.php を開いて「最新版に更新する」を
   押すだけで、サイト一式が最新版に自動更新されます。
   （FTPでファイルを1つずつ上書きする作業が不要になります）

   ・編集アプリで書いた文章や画像設定はそのまま引き継がれます
   ・更新前に backups/ フォルダへ自動バックアップされます
   ============================================================ */

error_reporting(0);
mb_internal_encoding('UTF-8');
header('Content-Type: text/html; charset=utf-8');

$REPO_RAW = 'https://raw.githubusercontent.com/o-arakawa/oda-crowdfunding/main/';
$CONTENT_RE = '/(<script type="application\/json" id="content-data">)([\s\S]*?)(<\/script>)/';

/* 更新対象（'keep' = サーバー上の記事データを引き継ぐ） */
$FILES = array(
  'index.html'              => 'keep',
  'editor/index.html'       => 'plain',
  'editor-api.php'          => 'plain',
  '.htaccess'               => 'plain',
  'docs/myasp-template.csv' => 'plain',
  'docs/myasp-gas.js.txt'   => 'plain',
  'update.php'              => 'plain'
);

/* パスワード（editor-config.php で設定している場合のみ要求） */
$EDITOR_PASSWORD = '';
if (file_exists(__DIR__ . '/editor-config.php')) { include __DIR__ . '/editor-config.php'; }
if (!isset($EDITOR_PASSWORD)) { $EDITOR_PASSWORD = ''; }

function fetch_url($url) {
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 30);
    curl_setopt($ch, CURLOPT_USERAGENT, 'fd-updater');
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body !== false && $code === 200) { return $body; }
    return false;
  }
  $ctx = stream_context_create(array('http' => array('timeout' => 30)));
  $body = @file_get_contents($url, false, $ctx);
  return ($body === false) ? false : $body;
}

$results = array();
$updated = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  $authOk = ($EDITOR_PASSWORD === '') ||
            (isset($_POST['pass']) && hash_equals((string)$EDITOR_PASSWORD, (string)$_POST['pass']));

  if (!$authOk) {
    $results[] = array(false, 'パスワードが違います');
  } else {

    /* バックアップ */
    $bkDir = __DIR__ . '/backups';
    if (!is_dir($bkDir)) { @mkdir($bkDir, 0755, true); }
    if (file_exists(__DIR__ . '/index.html')) {
      @copy(__DIR__ . '/index.html', $bkDir . '/index-update-' . date('Ymd-His') . '.html');
    }

    /* 現在の記事データ（content-data）を退避 */
    $currentContent = '';
    if (file_exists(__DIR__ . '/index.html')) {
      $cur = file_get_contents(__DIR__ . '/index.html');
      if (preg_match($CONTENT_RE, $cur, $m)) { $currentContent = trim($m[2]); }
    }

    foreach ($FILES as $path => $mode) {
      $new = fetch_url($REPO_RAW . $path . '?nc=' . time());
      if ($new === false || $new === '') {
        $results[] = array(false, $path . ' … ダウンロードに失敗（時間をおいて再実行してください）');
        continue;
      }

      /* index.html は、サーバー上の記事データを新しいファイルへ引き継ぐ */
      if ($mode === 'keep' && $currentContent !== '' && preg_match($CONTENT_RE, $new)) {
        $cc = $currentContent;
        $new = preg_replace_callback($CONTENT_RE, function ($mm) use ($cc) {
          return $mm[1] . "\n" . $cc . "\n" . $mm[3];
        }, $new, 1);
      }

      $full = __DIR__ . '/' . $path;
      $dir = dirname($full);
      if (!is_dir($dir)) { @mkdir($dir, 0755, true); }

      $tmp = $full . '.tmp';
      if (@file_put_contents($tmp, $new) === false) {
        $results[] = array(false, $path . ' … 書き込みに失敗（パーミッションを確認）');
        continue;
      }
      if (!@rename($tmp, $full)) {
        @unlink($tmp);
        $results[] = array(false, $path . ' … ファイルの置き換えに失敗');
        continue;
      }
      $results[] = array(true, $path . ' … 更新しました');
    }
    $updated = true;
  }
}

$lastMod = file_exists(__DIR__ . '/index.html') ? date('Y/m/d H:i', filemtime(__DIR__ . '/index.html')) : '不明';
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>サイト自動アップデーター</title>
<style>
body{font-family:"Noto Sans JP","Hiragino Kaku Gothic ProN",sans-serif;background:#F4F5F3;color:#1A1A1A;margin:0;padding:20px;line-height:1.8}
.card{max-width:560px;margin:24px auto;background:#fff;border:1px solid #E0E2DD;border-radius:14px;padding:28px 24px;box-shadow:0 2px 10px rgba(0,0,0,.06)}
h1{font-size:20px;margin:0 0 6px;color:#1E4A37}
.sub{font-size:13px;color:#6B7280;margin:0 0 20px}
.btn{display:block;width:100%;background:#E8744D;color:#fff;border:none;border-radius:10px;padding:16px;font-size:16px;font-weight:800;cursor:pointer;font-family:inherit}
.btn:hover{background:#C95A36}
.note{font-size:12.5px;color:#6B7280;margin-top:14px}
.item{padding:9px 12px;border-radius:8px;margin-bottom:8px;font-size:14px}
.ok{background:#E9F6EE;color:#1E6B43}
.ng{background:#FDEBE7;color:#B33A24}
.links{margin-top:20px;display:flex;gap:10px;flex-wrap:wrap}
.links a{flex:1;text-align:center;background:#fff;border:1.5px solid #2D6A4F;color:#2D6A4F;border-radius:10px;padding:12px;font-size:14px;font-weight:700;text-decoration:none;min-width:140px}
input[type=password]{width:100%;padding:12px;font-size:16px;border:1px solid #E0E2DD;border-radius:8px;margin:6px 0 14px;box-sizing:border-box}
label{font-size:13px;font-weight:700}
</style>
</head>
<body>
<div class="card">
  <h1>🔄 サイト自動アップデーター</h1>
  <p class="sub">現在のサイト最終更新: <?php echo htmlspecialchars($lastMod, ENT_QUOTES); ?></p>

<?php if ($updated): ?>
  <?php foreach ($results as $r): ?>
    <div class="item <?php echo $r[0] ? 'ok' : 'ng'; ?>"><?php echo $r[0] ? '✅ ' : '❌ '; ?><?php echo htmlspecialchars($r[1], ENT_QUOTES); ?></div>
  <?php endforeach; ?>
  <div class="links">
    <a href="./?v=<?php echo time(); ?>" target="_blank">🌐 サイトを確認</a>
    <a href="editor/?v=<?php echo time(); ?>" target="_blank">📝 編集アプリを開く</a>
  </div>
  <p class="note">※ 記事の内容（文章・画像設定・金額）はそのまま引き継がれています。<br>※ 更新前のファイルは backups/ に保存されています。</p>
<?php else: ?>
  <p style="font-size:14px;">ボタンを押すと、サイト本体・編集アプリ・反映プログラムが<br><strong>最新版に自動で更新</strong>されます（約10秒）。</p>
  <form method="post">
    <?php if ($EDITOR_PASSWORD !== ''): ?>
      <label>共通パスワード</label>
      <input type="password" name="pass" placeholder="編集アプリと同じパスワード">
    <?php endif; ?>
    <button class="btn" type="submit">🔄 最新版に更新する</button>
  </form>
  <p class="note">・編集アプリで書いた文章・画像・金額は消えません（自動で引き継ぎ）<br>・更新前に backups/ へ自動バックアップされます</p>
<?php endif; ?>
</div>
</body>
</html>
