<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/stock.php';
require_login();

$pdo  = getDb();
$user = current_user();

$operationId = (int)($_GET['id'] ?? 0);
$backTo      = '/transfers/show.php?id=' . $operationId;

// ---------------------------------------------------------------
// 1. 移動を取り出す（★ 商品移動と箱ごと移動の両方）
// ---------------------------------------------------------------
function load_transfer(PDO $pdo, int $operationId)
{
    $stmt = $pdo->prepare(
        "SELECT o.*,
                fl.name AS from_name, tl.name AS to_name,
                u.name  AS user_name, ru.name AS received_name, cu.name AS cancelled_name
         FROM operations o
         JOIN locations fl  ON fl.id = o.from_location_id
         JOIN locations tl  ON tl.id = o.to_location_id
         JOIN users u       ON u.id  = o.user_id
         LEFT JOIN users ru ON ru.id = o.received_by
         LEFT JOIN users cu ON cu.id = o.cancelled_by
         WHERE o.id = ? AND o.type IN ('item_transfer', 'box_transfer')"
    );
    $stmt->execute([$operationId]);
    return $stmt->fetch();
}

$transfer = load_transfer($pdo, $operationId);

if ($transfer === false) {
    http_response_code(404);
    $pageTitle = '移動が見つかりません';
    require __DIR__ . '/../../includes/layout/header.php';
    echo '<p>指定された移動は存在しません。</p>';
    echo '<p><a href="/transfers/">移動一覧に戻る</a></p>';
    require __DIR__ . '/../../includes/layout/footer.php';
    exit;
}

$isBoxTransfer = $transfer['type'] === 'box_transfer';   // ★

// ---------------------------------------------------------------
// 2. 受取確認・取消（POST で受け付ける）
// ---------------------------------------------------------------
$confirmAction = null;   // receive / cancel

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = $_POST['action'] ?? '';
    $step   = $_POST['step'] ?? '';

    if (!in_array($action, ['receive', 'cancel'], true)) {
        redirect($backTo);
    }

    if ($step === 'confirm') {
        $confirmAction = $action;
    } elseif ($step === 'commit') {
        try {
            $pdo->beginTransaction();

            // ① 状態を「輸送中なら」という条件つきで変える（二重処理を防ぐ要）
            if ($action === 'receive') {
                $stmt = $pdo->prepare(
                    "UPDATE operations
                        SET status = 'received', received_by = ?, received_at = NOW()
                      WHERE id = ? AND type IN ('item_transfer', 'box_transfer') AND status = 'in_transit'"
                );
            } else {
                $stmt = $pdo->prepare(
                    "UPDATE operations
                        SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW()
                      WHERE id = ? AND type IN ('item_transfer', 'box_transfer') AND status = 'in_transit'"
                );
            }
            $stmt->execute([$user['id'], $operationId]);

            if ($stmt->rowCount() === 0) {
                throw new StockException('この移動はすでに受取済か取消済です。画面の状態を確認してください。');
            }

            if ($isBoxTransfer) {
                // ★ ②-箱ごと移動：箱の状態と所属拠点を変えるだけ。中身は動かさない
                $stmt = $pdo->prepare('SELECT box_id FROM operation_boxes WHERE operation_id = ? ORDER BY box_id');
                $stmt->execute([$operationId]);
                $boxIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

                foreach ($boxIds as $boxId) {
                    if ($action === 'receive') {
                        $stmt = $pdo->prepare(
                            "UPDATE boxes SET location_id = ?, status = 'active'
                              WHERE id = ? AND status = 'in_transit'"
                        );
                        $stmt->execute([(int)$transfer['to_location_id'], $boxId]);
                    } else {
                        $stmt = $pdo->prepare(
                            "UPDATE boxes SET status = 'active'
                              WHERE id = ? AND status = 'in_transit'"
                        );
                        $stmt->execute([$boxId]);
                    }
                    if ($stmt->rowCount() === 0) {
                        throw new StockException(box_code($boxId) . ' が輸送中になっていません。管理者に連絡してください。');
                    }
                }
                $message = $action === 'receive'
                    ? '受取確認をしました。箱は中身ごと' . $transfer['to_name'] . 'の所属になりました。'
                    . '下の明細で、箱のメモが今の状態に合っているか確かめてください（「本部に送る用」など、移動の前のメモが残っていないか）。'
                    : '発送を取り消しました。箱は' . $transfer['from_name'] . 'で使用中に戻りました。';
            } else {
                // ②-商品移動：明細を取り出す
                $stmt = $pdo->prepare('SELECT id, product_id, qty, from_box_id FROM operation_items WHERE operation_id = ?');
                $stmt->execute([$operationId]);
                $items = $stmt->fetchAll();

                if ($action === 'receive') {
                    // ③-受取：送り先の箱なしへ加え、明細に送り先の保管場所を書き込む
                    $looseBoxId = loose_box_id($pdo, (int)$transfer['to_location_id']);
                    lock_box($pdo, $looseBoxId, (int)$transfer['to_location_id']);

                    foreach ($items as $item) {
                        add_stock($pdo, $looseBoxId, (int)$item['product_id'], (int)$item['qty']);
                        $pdo->prepare('UPDATE operation_items SET to_box_id = ? WHERE id = ?')
                            ->execute([$looseBoxId, $item['id']]);
                    }
                    $message = '受取確認をしました。商品は' . $transfer['to_name'] . 'の箱なしに入りました。';
                } else {
                    // ③-取消：送り元の保管場所へ戻す。使えない箱なら、送り元の箱なしへ戻す
                    $fromLocationId = (int)$transfer['from_location_id'];
                    $looseBoxId     = loose_box_id($pdo, $fromLocationId);

                    foreach ($items as $item) {
                        $boxId = (int)$item['from_box_id'];
                        if (!box_is_usable($pdo, $boxId, $fromLocationId)) {
                            $boxId = $looseBoxId;
                        }
                        lock_box($pdo, $boxId, $fromLocationId);
                        add_stock($pdo, $boxId, (int)$item['product_id'], (int)$item['qty']);
                        // ★ 戻した保管場所を記録する（記録と在庫を一致させるため）
                        $pdo->prepare('UPDATE operation_items SET returned_box_id = ? WHERE id = ?')
                            ->execute([$boxId, $item['id']]);
                    }
                    $message = '発送を取り消しました。商品は' . $transfer['from_name'] . 'に戻りました。';
                }
            }

            $pdo->commit();
            set_flash('success', $message);
        } catch (StockException $e) {
            $pdo->rollBack();
            set_flash('error', $e->getMessage());
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        redirect($backTo);
    } else {
        redirect($backTo);
    }
}

// ---------------------------------------------------------------
// 3. 明細
// ---------------------------------------------------------------
$products = product_options($pdo);

$hasSnapshot = false;   // 発送したときの中身の記録があるか（箱ごと移動のみ）

if ($isBoxTransfer) {
    // ★ 発送したときの中身の記録があるか
    //    （記録の仕組みを入れる前に発送した移動には、記録がない）
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM operation_box_items WHERE operation_id = ?');
    $stmt->execute([$operationId]);
    $hasSnapshot = (int)$stmt->fetchColumn() > 0;

    if ($hasSnapshot) {
        // 記録があれば、発送したときの中身
        $stmt = $pdo->prepare(
            'SELECT ob.box_id, obi.product_id, obi.qty
             FROM operation_boxes ob
             LEFT JOIN operation_box_items obi
                    ON obi.operation_id = ob.operation_id AND obi.box_id = ob.box_id
             WHERE ob.operation_id = ?
             ORDER BY ob.box_id, obi.product_id'
        );
    } else {
        // 記録がなければ、今の中身
        $stmt = $pdo->prepare(
            'SELECT ob.box_id, s.product_id, s.qty
             FROM operation_boxes ob
             LEFT JOIN stocks s ON s.box_id = ob.box_id
             WHERE ob.operation_id = ?
             ORDER BY ob.box_id, s.product_id'
        );
    }
    $stmt->execute([$operationId]);

    $boxLines = [];
    foreach ($stmt->fetchAll() as $row) {
        $boxId = (int)$row['box_id'];
        $boxLines[$boxId] ??= ['items' => [], 'total' => 0];
        if ($row['product_id'] !== null) {
            $productId = (int)$row['product_id'];
            // [商品ID, 商品名, 数量]（商品ID は、商品の詳細へのリンクに使う）
            $boxLines[$boxId]['items'][] = [$productId, $products[$productId] ?? product_code($productId), (int)$row['qty']];
            $boxLines[$boxId]['total']  += (int)$row['qty'];
        }
    }
    // ★ 受取済のときは、箱の今のメモを出す（届いたあとに、移動の前のメモが残っていないか見直すため）
    $boxMemos = [];
    if ($transfer['status'] === 'received' && !empty($boxLines)) {
        $placeholders = implode(',', array_fill(0, count($boxLines), '?'));
        $stmt = $pdo->prepare("SELECT id, note, status FROM boxes WHERE id IN ($placeholders)");
        $stmt->execute(array_keys($boxLines));
        foreach ($stmt->fetchAll() as $row) {
            $boxMemos[(int)$row['id']] = $row;
        }
    }
} else {
    $stmt = $pdo->prepare(
        'SELECT oi.product_id, oi.qty, oi.from_box_id, oi.to_box_id, oi.returned_box_id,
                fb.loose_location_id AS from_loose, tb.loose_location_id AS to_loose,
                rb.loose_location_id AS returned_loose
         FROM operation_items oi
         LEFT JOIN boxes fb ON fb.id = oi.from_box_id
         LEFT JOIN boxes tb ON tb.id = oi.to_box_id
         LEFT JOIN boxes rb ON rb.id = oi.returned_box_id
         WHERE oi.operation_id = ?
         ORDER BY oi.id'
    );
    $stmt->execute([$operationId]);
    $lines = $stmt->fetchAll();
}

function storage_name(?int $boxId, $looseLocationId): string
{
    if ($boxId === null) {
        return '';
    }
    return $looseLocationId !== null ? '箱なし' : box_code($boxId);
}

$isInTransit = $transfer['status'] === 'in_transit';
$isReceived  = $transfer['status'] === 'received';
$isCancelled = $transfer['status'] === 'cancelled';
$typeName    = $isBoxTransfer ? '箱ごと移動' : '商品移動';   // ★

/** 日時を「2026/12/03 15:26」の形にする（秒は出さない） */
function format_datetime(?string $value): string
{
    return $value === null ? '' : date('Y/m/d H:i', strtotime($value));
}

$pageTitle    = $typeName . ' #' . $operationId;
$pageSubtitle = $transfer['from_name'] . ' → ' . $transfer['to_name'];
require __DIR__ . '/../../includes/layout/header.php';
?>

<?php if ($confirmAction !== null): ?>
    <div class="confirm-box">
        <?php if ($confirmAction === 'receive' && $isBoxTransfer): ?>
            <p>検品は終わりましたか？　受取確認をすると、箱は中身ごと<?= h($transfer['to_name']) ?>の所属になります。</p>
        <?php elseif ($confirmAction === 'receive'): ?>
            <p>検品は終わりましたか？　受取確認をすると、<?= h($transfer['to_name']) ?>の箱なしに商品が加わります。</p>
        <?php elseif ($isBoxTransfer): ?>
            <p>この発送を取り消しますか？　箱は<?= h($transfer['from_name']) ?>で使用中に戻ります。</p>
        <?php else: ?>
            <p>この発送を取り消しますか？　商品は<?= h($transfer['from_name']) ?>の元の保管場所に戻ります。</p>
        <?php endif; ?>
        <form method="post" class="button-row">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= h($confirmAction) ?>">
            <?php if ($confirmAction === 'receive'): ?>
                <button type="submit" name="step" value="commit"><?= icon('inbox') ?>受取確認する</button>
            <?php else: ?>
                <button type="submit" name="step" value="commit" class="button-danger">取り消す</button>
            <?php endif; ?>
            <a href="<?= h($backTo) ?>" class="button button-secondary">キャンセル</a>
        </form>
    </div>
<?php endif; ?>

<?php if ($isInTransit && $confirmAction === null): ?>
    <!-- 受取確認（輸送中のときだけ。この画面でいちばん大事な操作なので、上に出す） -->
    <div class="card card-action">
        <div class="card-body">
            <div>
                <strong><?= h($transfer['to_name']) ?>に届いたら、受取確認をしてください</strong>
                <p class="note">送り先で検品（数や状態の確認）が終わってから行ってください。</p>
            </div>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="receive">
                <button type="submit" name="step" value="confirm"><?= icon('inbox') ?>受取確認</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-head">
        <h2>移動の情報</h2>
    </div>
    <div class="table-wrap">
        <table class="detail-table">
            <tr>
                <th>種類</th>
                <td><?= h($typeName) ?></td>
            </tr>
            <tr>
                <th>状態</th>
                <td><span class="badge <?= h(transfer_badge_class($transfer['status'])) ?>"><?= h(label('transfer', $transfer['status'])) ?></span></td>
            </tr>
            <tr>
                <th>送り元</th>
                <td><?= h($transfer['from_name']) ?></td>
            </tr>
            <tr>
                <th>送り先</th>
                <td><?= h($transfer['to_name']) ?></td>
            </tr>
            <tr>
                <th>発送</th>
                <td><?= h(format_datetime($transfer['created_at'])) ?> <span class="muted">（<?= h($transfer['user_name']) ?>）</span></td>
            </tr>
            <?php if ($transfer['received_at'] !== null): ?>
                <tr>
                    <th>受取</th>
                    <td><?= h(format_datetime($transfer['received_at'])) ?> <span class="muted">（<?= h($transfer['received_name']) ?>）</span></td>
                </tr>
            <?php endif; ?>
            <?php if ($transfer['cancelled_at'] !== null): ?>
                <tr>
                    <th>取消</th>
                    <td><?= h(format_datetime($transfer['cancelled_at'])) ?> <span class="muted">（<?= h($transfer['cancelled_name']) ?>）</span></td>
                </tr>
            <?php endif; ?>
            <tr>
                <th>備考</th>
                <td><?= ($transfer['note'] ?? '') === '' ? '<span class="muted">—</span>' : nl2br(h($transfer['note'])) ?></td>
            </tr>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2>明細</h2>
        <?php if ($isBoxTransfer): ?>
            <span class="note"><?= h((string)count($boxLines)) ?> 箱</span>
        <?php else: ?>
            <span class="note"><?= h((string)count($lines)) ?> 行</span>
        <?php endif; ?>
    </div>

    <?php if ($isBoxTransfer): ?>
        <!-- ★ 箱ごと移動の明細 -->
        <div class="table-wrap">
            <table>
                <tr>
                    <th>箱</th>
                    <th><?= $hasSnapshot ? '中身（発送したとき）' : '中身（今）' ?></th>
                    <th class="num">点数</th>
                    <?php if ($isReceived): ?><th>メモ（今）</th><?php endif; ?>
                </tr>
                <?php foreach ($boxLines as $boxId => $boxLine): ?>
                    <tr>
                        <td class="nowrap"><a class="code" href="/boxes/show.php?id=<?= h((string)$boxId) ?>"><?= h(box_code($boxId)) ?></a></td>
                        <td>
                            <?php if (empty($boxLine['items'])): ?>
                                <span class="muted">（空）</span>
                            <?php else: ?>
                                <?php foreach ($boxLine['items'] as [$itemProductId, $name, $qty]): ?>
                                    <div>
                                        <a href="/products/show.php?id=<?= h((string)$itemProductId) ?>"><?= h($name) ?></a> ×<?= h((string)$qty) ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                        <td class="num qty"><?= h((string)$boxLine['total']) ?></td>
                        <?php if ($isReceived): ?>
                            <?php $memoBox = $boxMemos[$boxId] ?? null; ?>
                            <td>
                                <?= ($memoBox['note'] ?? '') === '' ? '<span class="muted">—</span>' : nl2br(h($memoBox['note'])) ?>
                                <?php if ($memoBox !== null && $memoBox['status'] !== 'retired'): ?>
                                    <a href="/boxes/show.php?id=<?= h((string)$boxId) ?>&edit_memo=1" class="inline-link">編集</a>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <?php if (!$hasSnapshot): ?>
            <div class="card-foot">
                この移動は、発送したときの中身の記録がないため、今の箱の中身を表示しています。受取後や取消後に入れ替えた場合は、発送したときの中身と異なります。
            </div>
        <?php endif; ?>

    <?php else: ?>
        <div class="table-wrap">
            <table>
                <tr>
                    <th>商品</th>
                    <th class="num">数量</th>
                    <th>送り元（<?= h($transfer['from_name']) ?>）</th>
                    <th>
                        <?= $isCancelled ? '戻した場所' : '送り先' ?>（<?= h($isCancelled ? $transfer['from_name'] : $transfer['to_name']) ?>）
                    </th>
                    <?php if ($isReceived): ?><th></th><?php endif; ?>
                </tr>
                <?php foreach ($lines as $line): ?>
                    <tr>
                        <td>
                            <a href="/products/show.php?id=<?= h((string)$line['product_id']) ?>">
                                <?= h($products[(int)$line['product_id']] ?? product_code((int)$line['product_id'])) ?>
                            </a>
                        </td>
                        <td class="num qty"><?= h((string)$line['qty']) ?></td>
                        <td class="nowrap"><?= h(storage_name($line['from_box_id'] !== null ? (int)$line['from_box_id'] : null, $line['from_loose'])) ?></td>
                        <?php
                        // 取消なら戻した場所、それ以外は送り先の場所（輸送中はまだ決まっていない）
                        $placeName = $isCancelled
                            ? storage_name($line['returned_box_id'] !== null ? (int)$line['returned_box_id'] : null, $line['returned_loose'])
                            : storage_name($line['to_box_id'] !== null ? (int)$line['to_box_id'] : null, $line['to_loose']);
                        ?>
                        <td class="nowrap">
                            <?php if ($placeName === ''): ?>
                                <span class="muted">受取後に決まります</span>
                            <?php else: ?>
                                <?= h($placeName) ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($isReceived): ?>
                            <td class="nowrap">
                                <a class="button button-secondary button-sm"
                                    href="/operations/relocation.php?box_id=<?= h((string)$line['to_box_id']) ?>&product_id=<?= h((string)$line['product_id']) ?>&qty=<?= h((string)$line['qty']) ?>">
                                    保管場所変更
                                </a>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>

    <?php if ($isReceived): ?>
        <div class="card-foot">
            検品で数が合わなかったときは、この移動に関連づけて在庫調整をしてください：
            <a href="/operations/adjustment.php?location_id=<?= h((string)$transfer['to_location_id']) ?>&related_operation_id=<?= h((string)$operationId) ?>">
                <?= h($transfer['to_name']) ?>の在庫を調整する
            </a> ／
            <a href="/operations/adjustment.php?location_id=<?= h((string)$transfer['from_location_id']) ?>&related_operation_id=<?= h((string)$operationId) ?>">
                <?= h($transfer['from_name']) ?>の在庫を調整する
            </a>
        </div>
    <?php endif; ?>
</div>

<?php if ($isInTransit && $confirmAction === null): ?>
    <!-- 取消（取り返しがつきにくいので、画面のいちばん下に離して置く） -->
    <div class="card danger-zone">
        <div class="card-body">
            <div>
                <strong>発送を取り消す</strong>
                <p class="note"><?= $isBoxTransfer ? '箱は' . h($transfer['from_name']) . 'で使用中に戻ります。' : '商品は' . h($transfer['from_name']) . 'の元の保管場所に戻ります。' ?>間違えて発送したときに使います。</p>
            </div>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="cancel">
                <button type="submit" name="step" value="confirm" class="button-danger button-sm">発送を取り消す</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>