<?php
// 画面の上部（共通）
// 使い方：画面のファイルで $pageTitle を決めてから require する
//
// 画面のファイルで、次の2つも決めておける（なくてもよい）
//   $pageSubtitle：タイトルの下に出す説明の1行
//   $pageActions ：タイトルの右に出すボタン。[['href' => URL, 'label' => 文字, 'icon' => アイコン名, 'class' => 'button-secondary'], …]
//   $hidePageHeader：true にすると、タイトルの行を出さない（ログイン画面など、画面の中で自分で見出しを出すとき）
$user = current_user();

// 所属拠点の名前（右上に「奈良店 ・ 奈良店スタッフ」のように出す）
$headerLocationName = '';
if ($user !== null) {
    $headerStmt = getDb()->prepare('SELECT name FROM locations WHERE id = ?');
    $headerStmt->execute([$user['location_id']]);
    $headerLocationName = (string)$headerStmt->fetchColumn();
}
?>
<!DOCTYPE html>
<html lang="ja">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($pageTitle ?? '') ?>｜<?= h($appConfig['app_name']) ?></title>
    <link rel="stylesheet" href="/assets/css/style.css">
</head>

<body>
    <?php require __DIR__ . '/icons.php'; ?>

    <div class="app <?= $user === null ? 'app-guest' : '' ?>">
        <header class="app-topbar">
            <?php if ($user !== null): ?>
                <!-- スマートフォンで、左のメニューを開くボタン -->
                <button type="button" class="nav-toggle button-icon" data-nav-toggle aria-label="メニューを開く" aria-expanded="false">
                    <?= icon('menu') ?>
                </button>
            <?php endif; ?>

            <a class="site-title" href="/dashboard.php"><?= h($appConfig['app_name']) ?></a>

            <?php if ($user !== null): ?>
                <div class="user-info">
                    <span class="user-icon"><?= icon('user') ?></span>
                    <span class="user-location"><?= h($headerLocationName) ?></span>
                    <strong><?= h($user['name']) ?></strong>
                    <span class="badge badge-neutral"><?= h(label('role', $user['role'])) ?></span>
                    <form method="post" action="/logout.php">
                        <?= csrf_field() ?>
                        <button type="submit" class="button-link"><?= icon('logout') ?><span>ログアウト</span></button>
                    </form>
                </div>
            <?php endif; ?>
        </header>

        <?php if ($user !== null): ?>
            <?php require __DIR__ . '/nav.php'; ?>
            <!-- スマートフォンでメニューを開いたときの、後ろの暗い幕（押すと閉じる） -->
            <div class="nav-backdrop" data-nav-close></div>
        <?php endif; ?>

        <main class="app-main">
            <div class="container">
                <?php if (empty($hidePageHeader)): ?>
                    <div class="page-header">
                        <div>
                            <h1><?= h($pageTitle ?? '') ?></h1>
                            <?php if (!empty($pageSubtitle)): ?>
                                <p class="sub"><?= h($pageSubtitle) ?></p>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($pageActions)): ?>
                            <div class="page-actions">
                                <?php foreach ($pageActions as $pageAction): ?>
                                    <a href="<?= h($pageAction['href']) ?>" class="button <?= h($pageAction['class'] ?? '') ?>">
                                        <?php if (!empty($pageAction['icon'])): ?><?= icon($pageAction['icon']) ?><?php endif; ?>
                                        <?= h($pageAction['label']) ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php foreach (get_flash() as $flash): ?>
                    <p class="flash flash-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></p>
                <?php endforeach; ?>