<?php
// 共通メニュー（左のメニュー）
// 読み込んだ画面と変数名がぶつからないよう、nav で始まる名前にしている
$navUser = current_user();

// 所属拠点に届く、受取待ちの移動の件数（「移動」の横に出す）
$navStmt = getDb()->prepare(
    "SELECT COUNT(*) FROM operations
     WHERE type IN ('item_transfer', 'box_transfer') AND status = 'in_transit' AND to_location_id = ?"
);
$navStmt->execute([$navUser['location_id']]);
$navWaitingCount = (int)$navStmt->fetchColumn();

// メニューの見出しごとに、[URL, 表示する名前, アイコン名] を並べる
$navGroups = [
    '' => [
        ['/dashboard.php', 'ダッシュボード', 'home'],
    ],
    '在庫を見る' => [
        ['/products/',  '商品', 'tag'],
        ['/boxes/',     '箱',   'box'],
        ['/transfers/', '移動', 'truck'],
        ['/histories/', '履歴', 'clock'],
    ],
    '在庫操作' => [
        ['/operations/stock_in.php',      '入庫',         'in'],
        ['/operations/stock_out.php',     '出庫',         'out'],
        ['/operations/adjustment.php',    '在庫調整',     'edit'],
        ['/operations/stocktake.php',     '棚卸し',       'search'],
        ['/operations/relocation.php',    '保管場所変更', 'layers'],
        ['/operations/item_transfer.php', '商品移動',     'move'],
        ['/operations/box_transfer.php',  '箱ごと移動',   'truck'],
    ],
];
if ($navUser['role'] === 'admin') {
    $navGroups['管理'] = [
        ['/locations/', '拠点管理', 'pin'],
    ];
}

$navCurrentPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
?>
<nav class="sidebar" aria-label="メニュー">
    <?php foreach ($navGroups as $navGroupLabel => $navLinks): ?>
        <div class="side-group">
            <?php if ($navGroupLabel !== ''): ?>
                <div class="side-label"><?= h($navGroupLabel) ?></div>
            <?php endif; ?>
            <?php foreach ($navLinks as [$navPath, $navLabel, $navIcon]): ?>
                <a href="<?= h($navPath) ?>"
                    class="side-link <?= str_starts_with($navCurrentPath, $navPath) ? 'is-current' : '' ?>">
                    <?= icon($navIcon) ?>
                    <span><?= h($navLabel) ?></span>
                    <?php if ($navPath === '/transfers/' && $navWaitingCount > 0): ?>
                        <span class="side-count" title="受取待ち"><?= h((string)$navWaitingCount) ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</nav>