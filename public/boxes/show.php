<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/stock.php';
require_login();

$pdo = getDb();

// ---------------------------------------------------------------
// 1. 箱を取り出す
// ---------------------------------------------------------------
$boxId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare(
    'SELECT b.*, l.name AS location_name, u.name AS counted_by_name
     FROM boxes b
     JOIN locations l ON l.id = b.location_id
     LEFT JOIN users u ON u.id = b.last_counted_by
     WHERE b.id = ?'
);
$stmt->execute([$boxId]);
$box = $stmt->fetch();

if ($box === false) {
    http_response_code(404);
    $pageTitle = '箱が見つかりません';
    require __DIR__ . '/../../includes/layout/header.php';
    echo '<p>指定された箱は存在しません。</p>';
    echo '<p><a href="/boxes/">箱一覧に戻る</a></p>';
    require __DIR__ . '/../../includes/layout/footer.php';
    exit;
}

$isLoose = $box['loose_location_id'] !== null;
$backTo  = '/boxes/show.php?id=' . $boxId;

// ---------------------------------------------------------------
// 2. メモの編集・廃止（POST で受け付ける。箱なしでは受け付けない）
// ---------------------------------------------------------------
$confirmRetire = false;
$memoError     = '';
$memoInput     = $box['note'] ?? '';
$showMemoForm  = isset($_GET['edit_memo']);   // 「メモを編集する」を押したとき

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $action = $_POST['action'] ?? '';
    $step   = $_POST['step'] ?? '';

    if ($isLoose || !in_array($action, ['memo', 'retire'], true)) {
        redirect($backTo);
    }

    if ($action === 'memo') {
        // メモの保存（確認画面は挟まない）
        $memoInput = trim($_POST['note'] ?? '');
        if ($box['status'] === 'retired') {
            set_flash('error', '廃止した箱のメモは編集できません。');
            redirect($backTo);
        }
        if (mb_strlen($memoInput) > 500) {
            $memoError    = 'メモは500文字以内で入力してください。';
            $showMemoForm = true;   // 入力欄を開いたまま、エラーを表示する
        } else {
            $pdo->prepare('UPDATE boxes SET note = ? WHERE id = ?')
                ->execute([null_if_empty($memoInput), $boxId]);
            set_flash('success', 'メモを保存しました。');
            redirect($backTo);
        }
    } elseif ($action === 'retire' && $step === 'confirm') {
        $confirmRetire = true;
    } elseif ($action === 'retire' && $step === 'commit') {
        try {
            $pdo->beginTransaction();

            // 箱の行をロックしてから、状態と中身を確かめる
            $stmt = $pdo->prepare('SELECT status FROM boxes WHERE id = ? FOR UPDATE');
            $stmt->execute([$boxId]);
            $status = $stmt->fetchColumn();

            $stmt = $pdo->prepare('SELECT COUNT(*) FROM stocks WHERE box_id = ?');
            $stmt->execute([$boxId]);
            $stockRows = (int)$stmt->fetchColumn();

            if ($status !== 'active') {
                $pdo->rollBack();
                set_flash('error', '使用中の箱だけ廃止できます。');
            } elseif ($stockRows > 0) {
                $pdo->rollBack();
                set_flash('error', '中身が入っているため廃止できません。');
            } else {
                $pdo->prepare("UPDATE boxes SET status = 'retired' WHERE id = ?")->execute([$boxId]);
                $pdo->commit();
                set_flash('success', '箱を廃止しました。');
            }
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
// 3. 中身
// ---------------------------------------------------------------
$stmt = $pdo->prepare(
    'SELECT p.id, p.name, p.size, p.color, p.pattern, p.season, c.name AS category_name, s.qty
     FROM stocks s
     JOIN products p   ON p.id = s.product_id
     JOIN categories c ON c.id = p.category_id
     WHERE s.box_id = ?
     ORDER BY p.id'
);
$stmt->execute([$boxId]);
$items = $stmt->fetchAll();
$total = array_sum(array_column($items, 'qty'));

// ---------------------------------------------------------------
// 4. 移動の記録（箱ごと移動。箱なしは箱ごと移動できないので出さない）
// ---------------------------------------------------------------
$transfers    = [];
$lastReceived = null;   // 最後に受け取った移動（「前の拠点」に使う）
if (!$isLoose) {
    $stmt = $pdo->prepare(
        'SELECT o.id, o.status, o.created_at, o.received_at, o.cancelled_at,
                fl.name AS from_name, tl.name AS to_name
         FROM operation_boxes ob
         JOIN operations o ON o.id  = ob.operation_id
         JOIN locations fl ON fl.id = o.from_location_id
         JOIN locations tl ON tl.id = o.to_location_id
         WHERE ob.box_id = ?
         ORDER BY o.created_at DESC, o.id DESC'
    );
    $stmt->execute([$boxId]);
    $transfers = $stmt->fetchAll();

    // 新しい順に並んでいるので、最初に見つかった受取済の移動が「最後に受け取った移動」
    foreach ($transfers as $transfer) {
        if ($transfer['status'] === 'received') {
            $lastReceived = $transfer;
            break;
        }
    }
}

$isActive  = $box['status'] === 'active';
$isEmpty   = empty($items);
$boxTitle  = $isLoose ? $box['location_name'] . 'の箱なし' : box_code($boxId);

// 保管場所変更で新しい箱を作った直後（URL に created=1）は、ラベルの書き方を案内する
$isJustCreated = !$isLoose && isset($_GET['created']);

// 状態のラベルの色（使用中＝緑、輸送中＝黄、廃止＝灰）
$statusBadge = box_badge_class($box['status']);

$pageTitle    = $boxTitle;
$pageSubtitle = $isLoose
    ? $box['location_name'] . 'の、店頭など箱に入っていない商品です。'
    : $box['location_name'] . 'にある箱です。';

// 見出しの右のボタン（この箱でできる操作）
$pageActions = [];
if ($isActive && !$isEmpty) {
    $pageActions[] = ['href' => '/operations/relocation.php?box_id=' . $boxId, 'label' => '保管場所変更', 'icon' => 'layers'];
}
if (!$isLoose && $isActive) {
    $pageActions[] = ['href' => '/operations/box_transfer.php?box_id=' . $boxId, 'label' => '箱ごと移動', 'icon' => 'truck', 'class' => 'button-secondary'];
}
require __DIR__ . '/../../includes/layout/header.php';
?>

<?php if ($isJustCreated): ?>
    <div class="label-notice">
        <p>新しい箱を作りました。箱のラベルに、次の番号を書いてください。</p>
        <p class="label-notice-code"><?= h(box_code($boxId)) ?></p>
    </div>
<?php endif; ?>

<?php if ($confirmRetire): ?>
    <div class="confirm-box">
        <p>この箱を廃止しますか？　廃止すると、保管場所の選択肢に表示されなくなります。</p>
        <form method="post" class="button-row">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="retire">
            <button type="submit" name="step" value="commit" class="button-danger">廃止する</button>
            <a href="<?= h($backTo) ?>" class="button button-secondary">キャンセル</a>
        </form>
    </div>
<?php endif; ?>

<div class="card">
    <div class="card-head">
        <h2>箱の情報</h2>
    </div>
    <div class="table-wrap">
        <table class="detail-table">
            <tr>
                <th>拠点</th>
                <td><?= h($box['location_name']) ?></td>
            </tr>
            <?php if ($isLoose): ?>
                <tr>
                    <th>保管場所</th>
                    <td>店頭など、箱に入っていない商品</td>
                </tr>
                <tr>
                    <th>最終棚卸し</th>
                    <td>
                        <?php if ($box['last_counted_at'] === null): ?>
                            <span class="muted">まだ数えていません</span>
                        <?php else: ?>
                            <?= h(date('Y/m/d', strtotime($box['last_counted_at']))) ?>
                            <span class="muted">（<?= h($box['counted_by_name']) ?>）</span>
                        <?php endif; ?>
                        <a href="/operations/stocktake.php?location_id=<?= h((string)$box['location_id']) ?>&box_id=<?= h((string)$boxId) ?>" class="inline-link">棚卸しする</a>
                    </td>
                </tr>
            <?php else: ?>
                <tr>
                    <th>状態</th>
                    <td><span class="badge <?= h($statusBadge) ?>"><?= h(label('box', $box['status'])) ?></span></td>
                </tr>
                <tr>
                    <th>メモ</th>
                    <td>
                        <?php if ($showMemoForm && $box['status'] !== 'retired'): ?>
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="memo">
                                <textarea name="note" rows="3" aria-label="メモ"><?= h($memoInput) ?></textarea>
                                <?php if ($memoError !== ''): ?>
                                    <p class="field-error"><?= h($memoError) ?></p>
                                <?php endif; ?>
                                <div class="button-row">
                                    <button type="submit" class="button-sm">保存する</button>
                                    <a href="<?= h($backTo) ?>" class="button button-secondary button-sm">キャンセル</a>
                                </div>
                            </form>
                        <?php else: ?>
                            <?= ($box['note'] ?? '') === '' ? '<span class="muted">—</span>' : nl2br(h($box['note'])) ?>
                            <?php if ($box['status'] !== 'retired'): ?>
                                <a href="<?= h($backTo) ?>&edit_memo=1" class="inline-link">編集</a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th>最終棚卸し</th>
                    <td>
                        <?php if ($box['last_counted_at'] === null): ?>
                            <span class="muted">まだ数えていません</span>
                        <?php else: ?>
                            <?= h(date('Y/m/d', strtotime($box['last_counted_at']))) ?>
                            <span class="muted">（<?= h($box['counted_by_name']) ?>）</span>
                        <?php endif; ?>
                        <?php if ($box['status'] === 'active'): ?>
                            <a href="/operations/stocktake.php?location_id=<?= h((string)$box['location_id']) ?>&box_id=<?= h((string)$boxId) ?>" class="inline-link">棚卸しする</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th>前の拠点</th>
                    <td>
                        <?php if ($lastReceived === null): ?>
                            <span class="muted">—</span>
                        <?php else: ?>
                            <?= h($lastReceived['from_name']) ?>
                            <span class="muted">（<?= h(date('Y/m/d', strtotime($lastReceived['received_at']))) ?> 受取）</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th>作成日</th>
                    <td><?= h(date('Y/m/d', strtotime($box['created_at']))) ?></td>
                </tr>
            <?php endif; ?>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-head">
        <h2>中身</h2>
        <?php if (!$isEmpty): ?>
            <span class="note"><?= h((string)count($items)) ?> 種類・合計 <strong><?= h((string)$total) ?></strong> 点</span>
        <?php endif; ?>
    </div>

    <?php if ($isEmpty): ?>
        <p class="empty">この箱は空です。</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <tr>
                    <th>商品コード</th>
                    <th>商品名</th>
                    <th>サイズ</th>
                    <th>カテゴリ</th>
                    <th>季節</th>
                    <th>色</th>
                    <th>柄</th>
                    <th class="num">数量</th>
                </tr>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td>
                            <a class="code" href="/products/show.php?id=<?= h((string)$item['id']) ?>">
                                <?= h(product_code((int)$item['id'])) ?>
                            </a>
                        </td>
                        <td class="nowrap"><?= h($item['name']) ?></td>
                        <td><?= ($item['size'] ?? '') === '' ? '<span class="muted">—</span>' : h($item['size']) ?></td>
                        <td class="nowrap"><?= h($item['category_name']) ?></td>
                        <td class="nowrap"><?= h(label('season', $item['season'])) ?></td>
                        <td><?= ($item['color'] ?? '') === '' ? '<span class="muted">—</span>' : h($item['color']) ?></td>
                        <td><?= ($item['pattern'] ?? '') === '' ? '<span class="muted">—</span>' : h($item['pattern']) ?></td>
                        <td class="num qty"><?= h((string)$item['qty']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="subtotal-row">
                    <td colspan="7">合計</td>
                    <td class="num"><?= h((string)$total) ?></td>
                </tr>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if (!$isLoose): ?>
    <div class="card">
        <div class="card-head">
            <h2>移動の記録</h2>
            <span class="note">箱ごと移動の記録（新しい順）</span>
        </div>

        <?php if (empty($transfers)): ?>
            <p class="empty">この箱の移動の記録はありません。</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <tr>
                        <th>移動</th>
                        <th>発送日</th>
                        <th>送り元 → 送り先</th>
                        <th>状態</th>
                        <th>受取・取消の日</th>
                    </tr>
                    <?php foreach ($transfers as $transfer): ?>
                        <?php
                        // 受取・取消の日（輸送中はまだないので「—」）
                        $doneAt = $transfer['received_at'] ?? $transfer['cancelled_at'];
                        ?>
                        <tr>
                            <td><a class="code" href="/transfers/show.php?id=<?= h((string)$transfer['id']) ?>">#<?= h((string)$transfer['id']) ?></a></td>
                            <td class="nowrap"><?= h(date('Y/m/d', strtotime($transfer['created_at']))) ?></td>
                            <td class="nowrap"><?= h($transfer['from_name']) ?> → <?= h($transfer['to_name']) ?></td>
                            <td><span class="badge <?= h(transfer_badge_class($transfer['status'])) ?>"><?= h(label('transfer', $transfer['status'])) ?></span></td>
                            <td class="nowrap">
                                <?= $doneAt === null ? '<span class="muted">—</span>' : h(date('Y/m/d', strtotime($doneAt))) ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if (!$isLoose && $isActive && $isEmpty && !$confirmRetire): ?>
    <div class="card danger-zone">
        <div class="card-body">
            <div>
                <strong>この箱を廃止する</strong>
                <p class="note">空の箱だけ廃止できます。廃止すると、保管場所の選択肢に表示されなくなります。</p>
            </div>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="retire">
                <button type="submit" name="step" value="confirm" class="button-danger button-sm">廃止する</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>