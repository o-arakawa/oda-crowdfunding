<?php
/* ============================================================
   editor-config.php の見本
   このファイルを「editor-config.php」という名前でコピーし、
   値を書き換えてサーバーの同じフォルダに設置してください。
   ※ editor-config.php はGitへ絶対にコミットしない（.gitignore済み）
   ============================================================ */
return [

  /* 非公開領域の場所（空なら自動決定: 公開フォルダの1つ上に cf-private を作成） */
  'private_dir' => '',

  /* 初回だけ使う管理者アカウント。
     初回ログイン後にパスワード変更が必須になります。
     利用者が作成された後、この値は使われません。 */
  'bootstrap_admin' => [
    'id' => 'admin',
    'name' => '管理者',
    'temp_password' => 'ここを10文字以上の仮パスワードに変更',
  ],

  /* update.php の非常用キー（編集画面が壊れた時の復旧用・32文字以上推奨） */
  'recovery_key' => 'ここを長いランダム文字列に変更',

  /* 公開モード
     'direct'   = ログインした利用者なら誰でもすぐ公開できる（既定）
     'approval' = 申請者と異なる承認者2名の承認がないと公開できない */
  'publish_mode' => 'direct',

  /* 固定版更新の取得元GitHubリポジトリ */
  'github' => ['owner' => 'o-arakawa', 'repo' => 'oda-crowdfunding'],

  /* MyASP決済リンクとして許可するドメイン */
  'myasp_hosts' => ['frdirect-asp.com'],
];
