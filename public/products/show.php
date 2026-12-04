<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_login();

$pdo  = getDb();
$user = current_user();

// ---------------------------------------------------------------
// 1. 商品を取り出す
// ---------------------------------------------------------------
$productId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT p.*, c.name AS category_name
     FROM products p
     JOIN categories c ON c.id = p.category_id
     WHERE p.id = ?'
);
$stmt->execute([$productId]);
$product = $stmt->fetch();

if ($product === false) {
    http_response_code(404);
    $pageTitle = '商品が見つかりません';
    require __DIR__ . '/../../includes/layout/header.php';
    echo '<p>指定された商品は存在しません。</p>';
    echo '<p><a href="/products/">商品一覧に戻る</a></p>';
    require __DIR__ . '/../../includes/layout/footer.php';
    exit;
}


// ---------------------------------------------------------------
// 廃番・利用中に戻す（管理者のみ。POST で受け付ける）
// ---------------------------------------------------------------
$confirmAction = null;   // 確認の表示をする操作（discontinue / restore）

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_admin();
    verify_csrf();

    $action = $_POST['action'] ?? '';
    $step   = $_POST['step'] ?? '';
    $backTo = '/products/show.php?id=' . $productId;

    if (!in_array($action, ['discontinue', 'restore'], true)) {
        redirect($backTo);
    }

    if ($step === 'confirm') {
        $confirmAction = $action;
    } elseif ($step === 'commit' && $action === 'discontinue') {
        // 廃番にする条件：在庫がない、輸送中の商品移動がない
        $stmt = $pdo->prepare(
            "SELECT
               (SELECT COUNT(*) FROM stocks WHERE product_id = ?) AS stock_rows,
               (SELECT COUNT(*)
                  FROM operation_items oi
                  JOIN operations o ON o.id = oi.operation_id
                 WHERE o.type = 'item_transfer' AND o.status = 'in_transit'
                   AND oi.product_id = ?) AS transit_rows"
        );
        $stmt->execute([$productId, $productId]);
        $check = $stmt->fetch();

        if ((int)$check['stock_rows'] > 0) {
            set_flash('error', '在庫が残っているため廃番にできません。');
        } elseif ((int)$check['transit_rows'] > 0) {
            set_flash('error', '輸送中の移動があるため廃番にできません。');
        } else {
            $pdo->prepare("UPDATE products SET status = 'inactive' WHERE id = ?")->execute([$productId]);
            set_flash('success', '商品を廃番にしました。');
        }
        redirect($backTo);
    } elseif ($step === 'commit' && $action === 'restore') {
        $pdo->prepare("UPDATE products SET status = 'active' WHERE id = ?")->execute([$productId]);
        set_flash('success', '商品を利用中に戻しました。');
        redirect($backTo);
    } else {
        redirect($backTo);
    }
}


// ---------------------------------------------------------------
// 2. 拠点別・箱別の在庫（輸送中の箱は除く）
//    拠点の順に並べ、同じ拠点の中では箱なしを先にする
// ---------------------------------------------------------------
$stmt = $pdo->prepare(
    "SELECT l.id AS location_id, l.name AS location_name,
            b.id AS box_id, b.loose_location_id, s.qty
     FROM stocks s
     JOIN boxes b     ON b.id = s.box_id
     JOIN locations l ON l.id = b.location_id
     WHERE s.product_id = ? AND b.status <> 'in_transit'
     ORDER BY l.id, (b.loose_location_id IS NULL), b.id"
);
$stmt->execute([$productId]);
$stockRows = $stmt->fetchAll();

// 拠点ごとのグループに分ける
$groups = [];
foreach ($stockRows as $row) {
    $groups[$row['location_name']][] = $row;
}

// ---------------------------------------------------------------
// 3. 輸送中（商品移動の明細 ＋ 輸送中の箱の中身）
// ---------------------------------------------------------------
$stmt = $pdo->prepare(
    "SELECT o.id AS operation_id, fl.name AS from_name, tl.name AS to_name,
            o.created_at, SUM(oi.qty) AS qty
     FROM operation_items oi
     JOIN operations o ON o.id = oi.operation_id
     JOIN locations fl ON fl.id = o.from_location_id
     JOIN locations tl ON tl.id = o.to_location_id
     WHERE o.type = 'item_transfer' AND o.status = 'in_transit' AND oi.product_id = ?
     GROUP BY o.id, fl.name, tl.name, o.created_at

     UNION ALL

     SELECT o.id AS operation_id, fl.name AS from_name, tl.name AS to_name,
            o.created_at, SUM(s.qty) AS qty
     FROM stocks s
     JOIN boxes b            ON b.id = s.box_id AND b.status = 'in_transit'
     JOIN operation_boxes ob ON ob.box_id = b.id
     JOIN operations o       ON o.id = ob.operation_id AND o.status = 'in_transit'
     JOIN locations fl       ON fl.id = o.from_location_id
     JOIN locations tl       ON tl.id = o.to_location_id
     WHERE s.product_id = ?
     GROUP BY o.id, fl.name, tl.name, o.created_at

     ORDER BY created_at"
);
$stmt->execute([$productId, $productId]);
$transitRows = $stmt->fetchAll();

// ---------------------------------------------------------------
// 4. 合計
// ---------------------------------------------------------------
$locationTotal = array_sum(array_column($stockRows, 'qty'));
$transitTotal  = array_sum(array_column($transitRows, 'qty'));
$grandTotal    = $locationTotal + $transitTotal;

$isActive = $product['status'] === 'active';

$isAdmin  = $user['role'] === 'admin';
$backTo   = '/products/show.php?id=' . $productId;

/** 空のときは「—」を出す（h() でエスケープ済みの HTML を返す） */
function or_dash(?string $value): string
{
    return ($value ?? '') === '' ? '<span class="muted">—</span>' : h($value);
}

$pageTitle    = $product['name'];
$pageSubtitle = product_code($productId) . '　' . $product['category_name'] . '・' . label('target', $product['target']) . '・' . label('season', $product['season']);

// 見出しの右のボタン
$pageActions = [];
if ($isActive) {
    $pageActions[] = ['href' => '/operations/stock_in.php?product_id=' . $productId, 'label' => '入庫する', 'icon' => 'in'];
}
if ($isAdmin) {
    $pageActions[] = ['href' => '/products/edit.php?id=' . $productId, 'label' => '編集', 'icon' => 'edit', 'class' => 'button-secondary'];
}
require __DIR__ . '/../../includes/layout/header.php';
?>

<?php if ($confirmAction !== null): ?>
    <div class="confirm-box">
        <p>
            <?= $confirmAction === 'discontinue'
                ? 'この商品を廃番にしますか？　廃番にすると、在庫操作の画面で選べなくなります。'
                : 'この商品を利用中に戻しますか？' ?>
        </p>
        <form method="post" class="button-row">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= h($confirmAction) ?>">
            <?php if ($confirmAction === 'discontinue'): ?>
                <button type="submit" name="step" value="commit" class="button-danger">廃番にする</button>
            <?php else: ?>
                <button type="submit" name="step" value="commit">利用中に戻す</button>
            <?php endif; ?>
            <a href="<?= h($backTo) ?>" class="button button-secondary">キャンセル</a>
        </form>
    </div>
<?php endif; ?>

<!-- 在庫の数（いちばん知りたいことなので、最初に大きく出す） -->
<div class="stat-grid stat-grid-3">
    <div class="card stat">
        <div>
            <div class="stat-label">拠点の在庫</div>
            <div class="stat-value"><?= h((string)$locationTotal) ?><small>点</small></div>
        </div>
    </div>
    <div class="card stat">
        <div>
            <div class="stat-label">輸送中</div>
            <div class="stat-value"><?= h((string)$transitTotal) ?><small>点</small></div>
        </div>
    </div>
    <div class="card stat">
        <div>
            <div class="stat-label">総数</div>
            <div class="stat-value"><?= h((string)$grandTotal) ?><small>点</small></div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2>在庫の内訳</h2>
        <span class="note">拠点・保管場所ごとの数です。</span>
    </div>

    <?php if (empty($groups) && empty($transitRows)): ?>
        <p class="empty">在庫はありません。<?= $isActive ? '「入庫する」から在庫を追加できます。' : '' ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <tr>
                    <th>拠点</th>
                    <th>保管場所・移動</th>
                    <th class="num">数量</th>
                    <th></th>
                </tr>

                <?php foreach ($groups as $locationName => $rows): ?>
                    <?php $subtotal = 0; ?>
                    <?php foreach ($rows as $i => $row): ?>
                        <?php
                        $subtotal += (int)$row['qty'];
                        $isLoose  = $row['loose_location_id'] !== null;
                        $query    = 'product_id=' . $product['id'] . '&box_id=' . $row['box_id'];
                        ?>
                        <tr>
                            <td class="nowrap"><?= $i === 0 ? '<strong>' . h($locationName) . '</strong>' : '' ?></td>
                            <td class="nowrap">
                                <?php if ($isLoose): ?>
                                    箱なし
                                <?php else: ?>
                                    <a class="code" href="/boxes/show.php?id=<?= h((string)$row['box_id']) ?>"><?= h(box_code((int)$row['box_id'])) ?></a>
                                <?php endif; ?>
                            </td>
                            <td class="num qty"><?= h((string)$row['qty']) ?></td>
                            <td class="nowrap">
                                <?php if ($isActive): ?>
                                    <div class="button-row">
                                        <a href="/operations/stock_out.php?<?= h($query) ?>" class="button button-secondary button-sm">出庫</a>
                                        <a href="/operations/relocation.php?<?= h($query) ?>" class="button button-secondary button-sm">保管場所変更</a>
                                        <a href="/operations/item_transfer.php?<?= h($query) ?>" class="button button-secondary button-sm">移動</a>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr class="subtotal-row">
                        <td></td>
                        <td>小計</td>
                        <td class="num"><?= h((string)$subtotal) ?></td>
                        <td></td>
                    </tr>
                <?php endforeach; ?>

                <?php foreach ($transitRows as $i => $row): ?>
                    <tr>
                        <td class="nowrap"><?= $i === 0 ? '<span class="badge badge-warning">輸送中</span>' : '' ?></td>
                        <td class="nowrap">
                            <?= h($row['from_name']) ?> → <?= h($row['to_name']) ?>
                            <span class="muted">（<?= h(date('n/j', strtotime($row['created_at']))) ?> 発送）</span>
                        </td>
                        <td class="num qty"><?= h((string)$row['qty']) ?></td>
                        <td class="nowrap">
                            <a href="/transfers/show.php?id=<?= h((string)$row['operation_id']) ?>" class="button button-secondary button-sm">移動 #<?= h((string)$row['operation_id']) ?> を見る</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!empty($transitRows)): ?>
                    <tr class="subtotal-row">
                        <td></td>
                        <td>小計</td>
                        <td class="num"><?= h((string)$transitTotal) ?></td>
                        <td></td>
                    </tr>
                <?php endif; ?>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-head">
        <h2>商品の情報</h2>
    </div>
    <div class="table-wrap">
        <table class="detail-table">
            <tr>
                <th>商品コード</th>
                <td><span class="code"><?= h(product_code($productId)) ?></span></td>
            </tr>
            <tr>
                <th>商品名</th>
                <td><?= h($product['name']) ?></td>
            </tr>
            <tr>
                <th>状態</th>
                <td><span class="badge <?= $isActive ? 'badge-success' : 'badge-neutral' ?>"><?= h(label('product_status', $product['status'])) ?></span></td>
            </tr>
            <tr>
                <th>カテゴリ</th>
                <td><?= h($product['category_name']) ?></td>
            </tr>
            <tr>
                <th>対象</th>
                <td><?= h(label('target', $product['target'])) ?></td>
            </tr>
            <tr>
                <th>季節</th>
                <td><?= h(label('season', $product['season'])) ?></td>
            </tr>
            <tr>
                <th>サイズ</th>
                <td><?= or_dash($product['size']) ?></td>
            </tr>
            <tr>
                <th>色</th>
                <td><?= or_dash($product['color']) ?></td>
            </tr>
            <tr>
                <th>柄</th>
                <td><?= or_dash($product['pattern']) ?></td>
            </tr>
            <tr>
                <th>備考</th>
                <td><?= ($product['note'] ?? '') === '' ? '<span class="muted">—</span>' : nl2br(h($product['note'])) ?></td>
            </tr>
        </table>
    </div>
</div>

<?php if ($isAdmin && $confirmAction === null): ?>
    <?php if ($isActive): ?>
        <!-- 廃番（取り返しがつきにくいので、画面のいちばん下に離して置く） -->
        <div class="card danger-zone">
            <div class="card-body">
                <div>
                    <strong>この商品を廃番にする</strong>
                    <p class="note">在庫がなく、輸送中でもない商品だけ廃番にできます。廃番にすると、在庫操作の画面で選べなくなります。</p>
                </div>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="discontinue">
                    <button type="submit" name="step" value="confirm" class="button-danger button-sm">廃番にする</button>
                </form>
            </div>
        </div>
    <?php else: ?>
        <div class="card card-action">
            <div class="card-body">
                <div>
                    <strong>この商品は廃番です</strong>
                    <p class="note">利用中に戻すと、また在庫操作の画面で選べるようになります。</p>
                </div>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="restore">
                    <button type="submit" name="step" value="confirm" class="button-secondary button-sm">利用中に戻す</button>
                </form>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>