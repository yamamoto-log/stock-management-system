<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/stock.php';
require_login();

$pdo   = getDb();
$user  = current_user();
$myLoc = $user['location_id'];

$stmt = $pdo->prepare('SELECT name FROM locations WHERE id = ?');
$stmt->execute([$myLoc]);
$myLocationName = (string)$stmt->fetchColumn();

// ---------------------------------------------------------------
// 1. 拠点ごとの在庫数（輸送中の箱は除外。在庫が0の拠点も表示する）
// ---------------------------------------------------------------
$locations = $pdo->query(
    "SELECT l.id, l.name, COALESCE(SUM(s.qty), 0) AS total_qty
     FROM locations l
     LEFT JOIN boxes b  ON b.location_id = l.id AND b.status <> 'in_transit'
     LEFT JOIN stocks s ON s.box_id = b.id
     WHERE l.status = 'active'
     GROUP BY l.id, l.name
     ORDER BY l.id"
)->fetchAll();

// 輸送中の数＝輸送中の商品移動の明細＋輸送中の箱の中身
$inTransitQty = (int)$pdo->query(
    "SELECT
       (SELECT COALESCE(SUM(oi.qty), 0)
          FROM operation_items oi
          JOIN operations o ON o.id = oi.operation_id
         WHERE o.type = 'item_transfer' AND o.status = 'in_transit')
     + (SELECT COALESCE(SUM(s.qty), 0)
          FROM stocks s
          JOIN boxes b ON b.id = s.box_id
         WHERE b.status = 'in_transit')"
)->fetchColumn();

$locationTotal = array_sum(array_column($locations, 'total_qty'));
$grandTotal    = $locationTotal + $inTransitQty;

// ---------------------------------------------------------------
// 2. 数字のカード
// ---------------------------------------------------------------
$inTransitCount = (int)$pdo->query(
    "SELECT COUNT(*) FROM operations
     WHERE type IN ('item_transfer', 'box_transfer') AND status = 'in_transit'"
)->fetchColumn();

$activeBoxCount = (int)$pdo->query(
    "SELECT COUNT(*) FROM boxes WHERE status = 'active' AND loose_location_id IS NULL"
)->fetchColumn();

// ---------------------------------------------------------------
// 3. 所属拠点の受取待ち・未受取
// ---------------------------------------------------------------
$stmt = $pdo->prepare(
    "SELECT o.id, o.type, o.created_at, o.from_location_id, o.to_location_id,
            fl.name AS from_name, tl.name AS to_name
     FROM operations o
     JOIN locations fl ON fl.id = o.from_location_id
     JOIN locations tl ON tl.id = o.to_location_id
     WHERE o.type IN ('item_transfer', 'box_transfer') AND o.status = 'in_transit'
       AND (o.from_location_id = ? OR o.to_location_id = ?)
     ORDER BY o.id"
);
$stmt->execute([$myLoc, $myLoc]);
$transfers = $stmt->fetchAll();

$incoming  = array_filter($transfers, fn($t) => (int)$t['to_location_id'] === $myLoc);
$outgoing  = array_filter($transfers, fn($t) => (int)$t['from_location_id'] === $myLoc);
$summaries = transfer_summaries($pdo, array_column($transfers, 'id'));

// ---------------------------------------------------------------
// 4. カテゴリごとの在庫数（輸送中の箱は除外。在庫がないカテゴリは出さない）
// ---------------------------------------------------------------
$categoryTotals = $pdo->query(
    "SELECT c.name,
            (SELECT COALESCE(SUM(s.qty), 0)
               FROM stocks s
               JOIN boxes b    ON b.id = s.box_id
               JOIN products p ON p.id = s.product_id
              WHERE p.category_id = c.id AND b.status <> 'in_transit') AS total_qty
     FROM categories c
     ORDER BY total_qty DESC, c.id"
)->fetchAll();
$categoryTotals = array_filter($categoryTotals, fn($c) => (int)$c['total_qty'] > 0);

// ---------------------------------------------------------------
// 5. 最近の操作（履歴一覧と同じく、発送・受取・取消を別の出来事として新しい5件）
// ---------------------------------------------------------------
$recentEvents = $pdo->query(
    "SELECT e.*, u.name AS actor_name, fl.name AS from_name, tl.name AS to_name
       FROM (
            SELECT o.id AS operation_id, o.type, 'done' AS event, 0 AS event_order,
                   o.created_at AS event_at, o.user_id AS actor_id
              FROM operations o
            UNION ALL
            SELECT o.id, o.type, 'received', 1, o.received_at, o.received_by
              FROM operations o WHERE o.received_at IS NOT NULL
            UNION ALL
            SELECT o.id, o.type, 'cancelled', 1, o.cancelled_at, o.cancelled_by
              FROM operations o WHERE o.cancelled_at IS NOT NULL
       ) e
       JOIN operations o      ON o.id  = e.operation_id
       JOIN users u           ON u.id  = e.actor_id
       LEFT JOIN locations fl ON fl.id = o.from_location_id
       LEFT JOIN locations tl ON tl.id = o.to_location_id
      ORDER BY e.event_at DESC, e.operation_id DESC, e.event_order DESC
      LIMIT 5"
)->fetchAll();
$recentSummaries = transfer_summaries($pdo, array_column($recentEvents, 'operation_id'));

// ---------------------------------------------------------------
// 表示
// ---------------------------------------------------------------
/** 棒グラフの長さ（いちばん大きい値を 100% とする） */
function bar_width(int $value, int $max): string
{
    return $max > 0 ? round($value / $max * 100, 1) . '%' : '0%';
}

/** 受取待ち・未受取の表（同じ形なので関数にする） */
function render_transfer_rows(array $rows, array $summaries, string $partnerKey, string $partnerPrefix, bool $isIncoming): void
{
    foreach ($rows as $t): ?>
        <tr>
            <td><a class="code" href="/transfers/show.php?id=<?= h((string)$t['id']) ?>">#<?= h((string)$t['id']) ?></a></td>
            <td><span class="badge badge-neutral"><?= $t['type'] === 'box_transfer' ? '箱ごと' : '商品' ?></span></td>
            <td><?= h(date('n/j H:i', strtotime($t['created_at']))) ?></td>
            <td><?= h($partnerPrefix . $t[$partnerKey]) ?></td>
            <td><?= h($summaries[(int)$t['id']] ?? '') ?></td>
            <td class="num">
                <?php if ($isIncoming): ?>
                    <a class="button button-secondary button-sm" href="/transfers/show.php?id=<?= h((string)$t['id']) ?>">受取確認へ</a>
                <?php else: ?>
                    <span class="badge badge-warning">輸送中</span>
                <?php endif; ?>
            </td>
        </tr>
<?php endforeach;
}

$maxLocation = max(array_merge([$inTransitQty], array_map('intval', array_column($locations, 'total_qty'))));
$maxCategory = max(array_merge([0], array_map('intval', array_column($categoryTotals, 'total_qty'))));

$pageTitle    = 'ダッシュボード';
$pageSubtitle = $myLocationName . 'の対応が必要な移動と、全拠点の在庫の状況です。';
require __DIR__ . '/../includes/layout/header.php';
?>

<!-- 数字のカード -->
<div class="stat-grid">
    <div class="card stat">
        <div>
            <div class="stat-label">全体の在庫数</div>
            <div class="stat-value"><?= h((string)$grandTotal) ?><small>点</small></div>
            <div class="stat-note">拠点の在庫 <?= h((string)$locationTotal) ?> ＋ 輸送中 <?= h((string)$inTransitQty) ?></div>
        </div>
        <div class="stat-icon tone-primary"><?= icon('layers') ?></div>
    </div>
    <a class="card stat stat-link" href="/transfers/">
        <div>
            <div class="stat-label">受取待ち（<?= h($myLocationName) ?>）</div>
            <div class="stat-value"><?= h((string)count($incoming)) ?><small>件</small></div>
            <div class="stat-note">検品が終わったら受取確認</div>
        </div>
        <div class="stat-icon tone-warning"><?= icon('inbox') ?></div>
    </a>
    <a class="card stat stat-link" href="/transfers/?status=in_transit&relation=">
        <div>
            <div class="stat-label">輸送中</div>
            <div class="stat-value"><?= h((string)$inTransitQty) ?><small>点</small></div>
            <div class="stat-note">移動 <?= h((string)$inTransitCount) ?> 件</div>
        </div>
        <div class="stat-icon tone-info"><?= icon('truck') ?></div>
    </a>
    <a class="card stat stat-link" href="/boxes/?location_id=0">
        <div>
            <div class="stat-label">使用中の箱</div>
            <div class="stat-value"><?= h((string)$activeBoxCount) ?><small>箱</small></div>
            <div class="stat-note">全拠点（箱なしを除く）</div>
        </div>
        <div class="stat-icon tone-success"><?= icon('box') ?></div>
    </a>
</div>

<div class="dash-grid-main">
    <!-- 受取待ち・未受取 -->
    <div class="card">
        <div class="card-head">
            <h2>受取待ち（<?= h($myLocationName) ?>に届く移動）</h2>
            <a href="/transfers/">移動一覧へ</a>
        </div>
        <?php if (empty($incoming)): ?>
            <p class="empty">受取待ちの移動はありません。</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="dash-transfer-table">
                    <tr>
                        <th>移動</th>
                        <th>種類</th>
                        <th>発送日時</th>
                        <th>送り元</th>
                        <th>内容</th>
                        <th></th>
                    </tr>
                    <?php render_transfer_rows($incoming, $summaries, 'from_name', '', true); ?>
                </table>
            </div>
        <?php endif; ?>

        <div class="card-head card-head-sub">
            <h2>未受取（<?= h($myLocationName) ?>から送った移動）</h2>
        </div>
        <?php if (empty($outgoing)): ?>
            <p class="empty">送った移動は、すべて受け取られています。</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="dash-transfer-table">
                    <tr>
                        <th>移動</th>
                        <th>種類</th>
                        <th>発送日時</th>
                        <th>送り先</th>
                        <th>内容</th>
                        <th></th>
                    </tr>
                    <?php render_transfer_rows($outgoing, $summaries, 'to_name', '', false); ?>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- よく使う操作 -->
    <div class="card">
        <div class="card-head">
            <h2>よく使う操作</h2>
        </div>
        <div class="quick-actions">
            <a class="quick-action" href="/operations/stock_in.php"><?= icon('in') ?>入庫する<span class="desc">仕入れ・返却</span></a>
            <a class="quick-action" href="/operations/stock_out.php"><?= icon('out') ?>出庫する<span class="desc">廃棄・紛失</span></a>
            <a class="quick-action" href="/operations/item_transfer.php"><?= icon('move') ?>商品を送る<span class="desc">拠点間の移動</span></a>
            <a class="quick-action" href="/operations/box_transfer.php"><?= icon('truck') ?>箱ごと送る<span class="desc">中身ごと移動</span></a>
        </div>
    </div>
</div>

<div class="dash-grid-2">
    <!-- 拠点ごとの在庫数 -->
    <div class="card">
        <div class="card-head">
            <h2>拠点ごとの在庫数</h2><a href="/boxes/?location_id=0">箱一覧へ</a>
        </div>
        <div class="bars">
            <?php foreach ($locations as $location): ?>
                <div class="bar-row">
                    <span><?= h($location['name']) ?></span>
                    <div class="bar-track">
                        <div class="bar-fill" style="width: <?= h(bar_width((int)$location['total_qty'], $maxLocation)) ?>"></div>
                    </div>
                    <span class="num"><?= h((string)$location['total_qty']) ?></span>
                </div>
            <?php endforeach; ?>
            <div class="bar-row">
                <span class="muted">輸送中</span>
                <div class="bar-track">
                    <div class="bar-fill is-transit" style="width: <?= h(bar_width($inTransitQty, $maxLocation)) ?>"></div>
                </div>
                <span class="num"><?= h((string)$inTransitQty) ?></span>
            </div>
        </div>
        <div class="card-foot">
            拠点の合計 <?= h((string)$locationTotal) ?> ＋ 輸送中 <?= h((string)$inTransitQty) ?> ＝ 全体 <strong><?= h((string)$grandTotal) ?></strong>
        </div>
    </div>

    <!-- カテゴリごとの在庫数 -->
    <div class="card">
        <div class="card-head">
            <h2>カテゴリごとの在庫数</h2><a href="/products/">商品一覧へ</a>
        </div>
        <?php if (empty($categoryTotals)): ?>
            <p class="empty">在庫がありません。</p>
        <?php else: ?>
            <div class="bars">
                <?php foreach ($categoryTotals as $category): ?>
                    <div class="bar-row">
                        <span><?= h($category['name']) ?></span>
                        <div class="bar-track">
                            <div class="bar-fill" style="width: <?= h(bar_width((int)$category['total_qty'], $maxCategory)) ?>"></div>
                        </div>
                        <span class="num"><?= h((string)$category['total_qty']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="card-foot">輸送中を除く</div>
        <?php endif; ?>
    </div>
</div>

<!-- 最近の操作 -->
<div class="card">
    <div class="card-head">
        <h2>最近の操作</h2><a href="/histories/?location_id=">履歴へ</a>
    </div>
    <?php if (empty($recentEvents)): ?>
        <p class="empty">まだ操作の記録はありません。</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <tr>
                    <th>日時</th>
                    <th>操作</th>
                    <th>操作者</th>
                    <th>拠点</th>
                    <th>内容</th>
                </tr>
                <?php foreach ($recentEvents as $e): ?>
                    <?php
                    $opId  = (int)$e['operation_id'];
                    $url   = is_transfer($e['type']) ? '/transfers/show.php?id=' . $opId : '/histories/show.php?id=' . $opId;
                    $place = is_transfer($e['type'])
                        ? $e['from_name'] . ' → ' . $e['to_name']
                        : ($e['from_name'] ?? $e['to_name'] ?? '');
                    ?>
                    <tr>
                        <td><?= h(date('n/j H:i', strtotime($e['event_at']))) ?></td>
                        <td><span class="badge <?= h(event_badge_class($e['type'], $e['event'])) ?>"><?= h(event_name($e['type'], $e['event'])) ?></span></td>
                        <td><?= h($e['actor_name']) ?></td>
                        <td><?= h($place) ?></td>
                        <td><a href="<?= h($url) ?>"><?= h($recentSummaries[$opId] ?? '') ?></a></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>