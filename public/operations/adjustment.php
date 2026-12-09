<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/stock.php';
require_login();

$pdo  = getDb();
$user = current_user();

// ---------------------------------------------------------------
// 1. 拠点と、増やすか減らすかを決める
// ---------------------------------------------------------------
$locations     = $pdo->query("SELECT id, name FROM locations WHERE status = 'active' ORDER BY id")->fetchAll();
$locationNames = array_column($locations, 'name', 'id');

$locationId = (int)($_GET['location_id'] ?? $user['location_id']);
if (!isset($locationNames[$locationId])) {
    $locationId = $user['location_id'];
}

$modes = ['increase' => '増やす', 'decrease' => '減らす'];
$mode  = $_GET['mode'] ?? 'increase';
if (!isset($modes[$mode])) {
    $mode = 'increase';
}
$isIncrease = $mode === 'increase';

$formKey = 'adjustment_' . $mode . '_' . $locationId;

// 増やすときは入庫と同じ選択肢、減らすときは出庫と同じ選択肢
$choices = [];   // 減らすときの「保管場所 → 商品」の一覧（増やすときは使わない）
if ($isIncrease) {
    $products   = product_options($pdo);
    $storages   = storage_options($pdo, $locationId);
    $looseBoxId = array_key_first($storages);
} else {
    $stockOptions = stock_options($pdo, $locationId);
    $choices      = stock_choices($stockOptions, storage_options($pdo, $locationId), product_options($pdo));
}

// 関連する移動の候補（この拠点が関係する、受取済の商品移動。新しい50件）
$stmt = $pdo->prepare(
    "SELECT o.id, o.received_at, fl.name AS from_name, tl.name AS to_name
     FROM operations o
     JOIN locations fl ON fl.id = o.from_location_id
     JOIN locations tl ON tl.id = o.to_location_id
     WHERE o.type IN ('item_transfer', 'box_transfer') AND o.status = 'received'
       AND (o.from_location_id = ? OR o.to_location_id = ?)
     ORDER BY o.id DESC
     LIMIT 50"
);
$stmt->execute([$locationId, $locationId]);
$relatedOptions = [];
foreach ($stmt->fetchAll() as $row) {
    $relatedOptions[(int)$row['id']] = '#' . $row['id'] . '　' . $row['from_name'] . ' → ' . $row['to_name']
        . '（' . date('n/j', strtotime($row['received_at'])) . ' 受取）';
}

// 移動詳細の「在庫調整する」から開いたとき
$startRelatedId = (int)($_GET['related_operation_id'] ?? 0);

// ---------------------------------------------------------------
// 2. 入力値のチェック
// ---------------------------------------------------------------
function validate_adjustment(array $input, bool $isIncrease, array $options): array
{
    $errors = ['line' => []];

    if (empty($input['lines'])) {
        $errors['lines'] = '明細を1行以上入力してください。';
    }

    $seen = [];
    foreach ($input['lines'] as $i => $line) {
        if ($isIncrease) {
            [$products, $storages] = $options;
            $key = $line['box_id'] . ':' . $line['product_id'];
            if (!isset($products[(int)$line['product_id']])) {
                $errors['line'][$i] = '商品を選択してください。';
            } elseif (!isset($storages[(int)$line['box_id']])) {
                $errors['line'][$i] = '保管場所を選択してください。';
            } elseif (!ctype_digit($line['qty']) || (int)$line['qty'] < 1 || (int)$line['qty'] > 9999) {
                $errors['line'][$i] = '数量は1〜9999の整数で入力してください。';
            }
        } else {
            [$stockOptions] = $options;
            $key = $line['stock_key'];
            if (!isset($stockOptions[$key])) {
                $errors['line'][$i] = '保管場所と商品を選択してください。';
            } elseif (!ctype_digit($line['qty']) || (int)$line['qty'] < 1) {
                $errors['line'][$i] = '数量は1以上の整数で入力してください。';
            } elseif ((int)$line['qty'] > $stockOptions[$key]['qty']) {
                $errors['line'][$i] = '在庫が足りません（残り ' . $stockOptions[$key]['qty'] . '）。';
            }
        }
        if (!isset($errors['line'][$i]) && isset($seen[$key])) {
            $errors['line'][$i] = '同じ商品・保管場所の行がほかにもあります。1つの行にまとめてください。';
        }
        $seen[$key] = true;
    }

    if ($input['note'] === '') {
        $errors['note'] = '在庫調整の理由を入力してください。';
    } elseif (mb_strlen($input['note']) > 500) {
        $errors['note'] = '理由は500文字以内で入力してください。';
    }

    if (empty($errors['line'])) {
        unset($errors['line']);
    }
    return $errors;
}

$validateOptions = $isIncrease ? [$products, $storages] : [$stockOptions];

// 空の明細の1行
$emptyLine = $isIncrease
    ? ['product_id' => '', 'box_id' => (string)$looseBoxId, 'qty' => '']
    : ['stock_key' => '', 'qty' => ''];

// ---------------------------------------------------------------
// 3. step で処理を切り替える
// ---------------------------------------------------------------
$step        = $_POST['step'] ?? '';
$errors      = [];
$commitError = '';
$showConfirm = false;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    form_clear($formKey);
    $input = ['lines' => [$emptyLine], 'note' => '', 'related_operation_id' => isset($relatedOptions[$startRelatedId]) ? (string)$startRelatedId : '',];
} else {
    verify_csrf();

    if ($step === 'confirm') {
        $qtys  = $_POST['qty'] ?? [];
        $lines = [];

        if ($isIncrease) {
            $productIds = $_POST['product_id'] ?? [];
            $boxIds     = $_POST['box_id'] ?? [];
            foreach ($productIds as $i => $productId) {
                $line = [
                    'product_id' => (string)$productId,
                    'box_id'     => (string)($boxIds[$i] ?? ''),
                    'qty'        => trim((string)($qtys[$i] ?? '')),
                ];
                if ($line['product_id'] === '' && $line['qty'] === '') {
                    continue;
                }
                $lines[] = $line;
            }
        } else {
            $boxIds     = $_POST['box_id'] ?? [];
            $productIds = $_POST['product_id'] ?? [];
            foreach ($boxIds as $i => $boxId) {
                $boxId     = (string)$boxId;
                $productId = (string)($productIds[$i] ?? '');
                $line = [
                    // 2つの選択欄を、今までと同じ "箱ID:商品ID" の形にする（チェックと登録の処理はそのまま）
                    'stock_key' => ($boxId === '' && $productId === '') ? '' : $boxId . ':' . $productId,
                    'qty'       => trim((string)($qtys[$i] ?? '')),
                ];
                if ($line['stock_key'] === '' && $line['qty'] === '') {
                    continue;
                }
                $lines[] = $line;
            }
        }

        $input  = [
            'lines'                => $lines,
            'note'                 => trim($_POST['note'] ?? ''),
            'related_operation_id' => (string)($_POST['related_operation_id'] ?? ''),
        ];
        $errors = validate_adjustment($input, $isIncrease, $validateOptions);
        if ($input['related_operation_id'] !== '' && !isset($relatedOptions[(int)$input['related_operation_id']])) {
            $errors['related_operation_id'] = '関連する移動の選択が正しくありません。';
        }
        if (empty($errors)) {
            form_save($formKey, $input);
            $showConfirm = true;
        } elseif (empty($input['lines'])) {
            $input['lines'][] = $emptyLine;
        }
    } elseif ($step === 'back') {
        $input = form_load($formKey) ?? ['lines' => [$emptyLine], 'note' => '', 'related_operation_id' => ''];
    } elseif ($step === 'commit') {
        $input = form_load($formKey);
        if ($input === null) {
            set_flash('error', '確認中の内容が見つかりませんでした。別の画面で同じ操作をしたか、時間がたって無効になった可能性があります。もう一度入力してください。');
            redirect($_SERVER['REQUEST_URI']);
        }

        try {
            $pdo->beginTransaction();

            $operationId = create_operation($pdo, [
                'type'             => 'adjustment',
                'user_id'          => $user['id'],
                'from_location_id' => $locationId,
                'to_location_id'   => $locationId,
                'note'             => $input['note'],
                'related_operation_id' => $input['related_operation_id'] !== '' ? (int)$input['related_operation_id'] : null,
            ]);

            foreach ($input['lines'] as $line) {
                if ($isIncrease) {
                    $boxId     = (int)$line['box_id'];
                    $productId = (int)$line['product_id'];
                    $qty       = (int)$line['qty'];
                    lock_box($pdo, $boxId, $locationId);
                    add_stock($pdo, $boxId, $productId, $qty);
                    add_operation_item($pdo, $operationId, $productId, $qty, null, $boxId);
                } else {
                    [$boxId, $productId] = array_map('intval', explode(':', $line['stock_key']));
                    $qty  = (int)$line['qty'];
                    $name = $stockOptions[$line['stock_key']]['name'] ?? '選んだ商品';
                    lock_box($pdo, $boxId, $locationId);
                    remove_stock($pdo, $boxId, $productId, $qty, $name);
                    add_operation_item($pdo, $operationId, $productId, $qty, $boxId, null);
                }
            }

            $pdo->commit();
        } catch (StockException $e) {
            $pdo->rollBack();
            $commitError = $e->getMessage();
            $showConfirm = true;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        if ($commitError === '') {
            form_clear($formKey);
            set_flash('success', '在庫調整（' . $modes[$mode] . '）を登録しました：'
                . implode('、', array_map(fn($line) => line_name($line, $isIncrease, $products ?? [], $stockOptions ?? []) . ' ×' . $line['qty'], $input['lines'])));
            redirect('/operations/adjustment.php?location_id=' . $locationId . '&mode=' . $mode);
        }
    } else {
        redirect($_SERVER['REQUEST_URI']);
    }
}

/**
 * 明細の1行を「保管場所 / 商品」の名前にする（確認画面と登録後のメッセージで使う）
 */
function line_name(array $line, bool $isIncrease, array $products, array $stockOptions, array $storages = []): string
{
    if ($isIncrease) {
        $storage = $storages[(int)$line['box_id']] ?? '';
        return ($storage !== '' ? $storage . ' / ' : '') . ($products[(int)$line['product_id']] ?? '');
    }
    return $stockOptions[$line['stock_key']]['name'] ?? '';
}

$isOtherLocation = $locationId !== $user['location_id'];

$pageTitle    = '在庫調整';
$pageSubtitle = $showConfirm
    ? 'まだ登録されていません。内容を確かめて「調整する」を押してください。'
    : '棚卸しや検品で、記録と実際の数が合わなかったときに、在庫の数を直します。';
require __DIR__ . '/../../includes/layout/header.php';
?>

<?php if ($showConfirm): ?>
    <!-- ========== 確認画面 ========== -->
    <?php if ($commitError !== ''): ?>
        <p class="flash flash-error"><?= h($commitError) ?></p>
    <?php endif; ?>

    <?php if ($isOtherLocation): ?>
        <p class="warning-box">
            所属拠点（<?= h($locationNames[$user['location_id']] ?? '') ?>）以外の拠点
            （<?= h($locationNames[$locationId]) ?>）の在庫を調整します。拠点が正しいか確認してください。
        </p>
    <?php endif; ?>

    <div class="card">
        <div class="card-head">
            <h2>在庫調整の内容</h2>
        </div>
        <div class="table-wrap">
            <table class="detail-table">
                <tr>
                    <th>拠点</th>
                    <td><strong><?= h($locationNames[$locationId]) ?></strong></td>
                </tr>
                <tr>
                    <th>調整</th>
                    <td>
                        <span class="badge <?= $isIncrease ? 'badge-success' : 'badge-danger' ?>">在庫を<?= h($modes[$mode]) ?></span>
                    </td>
                </tr>
                <tr>
                    <th>理由</th>
                    <td><?= nl2br(h($input['note'])) ?></td>
                </tr>
                <tr>
                    <th>関連する移動</th>
                    <td>
                        <?php if ($input['related_operation_id'] !== ''): ?>
                            <?= h($relatedOptions[(int)$input['related_operation_id']] ?? '') ?>
                        <?php else: ?>
                            <span class="muted">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>
        </div>

        <div class="card-head card-head-sub">
            <h2>明細</h2>
            <span class="note"><?= h((string)count($input['lines'])) ?> 行</span>
        </div>
        <div class="table-wrap">
            <table>
                <tr>
                    <th>保管場所 / 商品</th>
                    <th class="num"><?= $isIncrease ? '増やす数' : '減らす数' ?></th>
                </tr>
                <?php foreach ($input['lines'] as $line): ?>
                    <tr>
                        <td><?= h(line_name($line, $isIncrease, $products ?? [], $stockOptions ?? [], $storages ?? [])) ?></td>
                        <td class="num qty"><?= $isIncrease ? '+' : '−' ?><?= h($line['qty']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </div>

    <form method="post" class="button-row">
        <?= csrf_field() ?>
        <button type="submit" name="step" value="back" class="button-secondary">入力に戻る</button>
        <button type="submit" name="step" value="commit" class="<?= $isIncrease ? '' : 'button-danger' ?>"><?= icon('edit') ?>調整する</button>
    </form>

<?php else: ?>
    <!-- ========== 入力画面 ========== -->

    <!-- 拠点と、増やすか減らすかの切り替え（GET で開き直す） -->
    <form method="get" class="search-form">
        <div class="form-row">
            <label for="location_id">調整する拠点</label>
            <select id="location_id" name="location_id">
                <?php foreach ($locations as $location): ?>
                    <option value="<?= h((string)$location['id']) ?>"
                        <?= $locationId === (int)$location['id'] ? 'selected' : '' ?>>
                        <?= h($location['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-row">
            <label for="mode">調整</label>
            <select id="mode" name="mode">
                <?php foreach ($modes as $value => $text): ?>
                    <option value="<?= h($value) ?>" <?= $mode === $value ? 'selected' : '' ?>>在庫を<?= h($text) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($startRelatedId > 0): ?>
            <input type="hidden" name="related_operation_id" value="<?= h((string)$startRelatedId) ?>">
        <?php endif; ?>
        <div class="search-actions">
            <button type="submit" class="button-secondary">切り替える</button>
        </div>
        <div class="search-options note">切り替えると、入力中の明細は消えます。</div>
    </form>

    <?php if (!$isIncrease && empty($stockOptions)): ?>
        <div class="card">
            <p class="empty">この拠点には、減らせる在庫がありません。</p>
        </div>
    <?php else: ?>

        <?php if (!empty($errors)): ?>
            <p class="flash flash-error">入力内容に誤りがあります。赤い文字の所を直してください。</p>
        <?php endif; ?>

        <form method="post" novalidate>
            <?= csrf_field() ?>

            <div class="card">
                <div class="card-head">
                    <h2>
                        明細
                        <span class="badge <?= $isIncrease ? 'badge-success' : 'badge-danger' ?>">在庫を<?= h($modes[$mode]) ?></span>
                    </h2>
                    <span class="note">
                        <?= $isIncrease ? '商品・入れる保管場所・増やす数を入力します。' : '保管場所と商品を選び、減らす数を入力します。' ?>
                    </span>
                </div>
                <div class="card-body">
                    <?= field_error($errors, 'lines') ?>

                    <div id="lines">
                        <?php foreach ($input['lines'] as $i => $line): ?>
                            <div class="line-row">
                                <?php if ($isIncrease): ?>
                                    <select name="product_id[]" aria-label="商品">
                                        <option value="">商品を選択</option>
                                        <?php foreach ($products as $id => $text): ?>
                                            <option value="<?= h((string)$id) ?>" <?= (string)$id === $line['product_id'] ? 'selected' : '' ?>><?= h($text) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <select name="box_id[]" aria-label="入れる保管場所">
                                        <?php foreach ($storages as $id => $text): ?>
                                            <option value="<?= h((string)$id) ?>" <?= (string)$id === $line['box_id'] ? 'selected' : '' ?>><?= h($text) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <?php [$lineBoxId, $lineProductId] = split_stock_key($line['stock_key']); ?>
                                    <select name="box_id[]" aria-label="保管場所">
                                        <option value="">保管場所を選択</option>
                                        <?= box_option_tags($choices, $lineBoxId) ?>
                                    </select>
                                    <select name="product_id[]" aria-label="商品">
                                        <option value=""><?= $lineBoxId === '' ? '先に保管場所を選択' : '商品を選択' ?></option>
                                        <?= product_option_tags($choices, $lineBoxId, $lineProductId) ?>
                                    </select>
                                <?php endif; ?>
                                <input type="number" inputmode="numeric" name="qty[]" min="1" <?= $isIncrease ? 'max="9999"' : '' ?>
                                    value="<?= h($line['qty']) ?>" placeholder="数量" aria-label="数量">
                                <button type="button" class="button-secondary button-sm remove-line">削除</button>
                                <?php if (isset($errors['line'][$i])): ?>
                                    <p class="field-error"><?= h($errors['line'][$i]) ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <button type="button" id="add-line" class="button-secondary button-sm"><?= icon('plus') ?>行を追加</button>
                </div>
            </div>

            <div class="card">
                <div class="card-head">
                    <h2>理由・関連する移動</h2>
                </div>
                <div class="card-body">
                    <div class="form-row">
                        <label for="note">理由</label>
                        <textarea id="note" name="note" rows="3" placeholder="例：棚卸しで数え直したところ、記録より1枚多かった"><?= h($input['note']) ?></textarea>
                        <?= field_error($errors, 'note') ?>
                    </div>

                    <div class="form-row">
                        <label for="related_operation_id">関連する移動 <span class="optional">任意</span></label>
                        <select id="related_operation_id" name="related_operation_id">
                            <option value="">なし</option>
                            <?php foreach ($relatedOptions as $id => $text): ?>
                                <option value="<?= h((string)$id) ?>" <?= (string)$id === $input['related_operation_id'] ? 'selected' : '' ?>><?= h($text) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="note">検品で数が合わなかったときなど、移動の差異を直す場合に選びます。</p>
                        <?= field_error($errors, 'related_operation_id') ?>
                    </div>
                </div>
            </div>

            <div class="button-row">
                <button type="submit" name="step" value="confirm">確認する</button>
            </div>

            <!-- 行を追加するときの見本（画面には表示されない） -->
            <template id="line-template">
                <div class="line-row">
                    <?php if ($isIncrease): ?>
                        <select name="product_id[]" aria-label="商品">
                            <option value="">商品を選択</option>
                            <?php foreach ($products as $id => $text): ?>
                                <option value="<?= h((string)$id) ?>"><?= h($text) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="box_id[]" aria-label="入れる保管場所">
                            <?php foreach ($storages as $id => $text): ?>
                                <option value="<?= h((string)$id) ?>" <?= $id === $looseBoxId ? 'selected' : '' ?>><?= h($text) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <select name="box_id[]" aria-label="保管場所">
                            <option value="">保管場所を選択</option>
                            <?= box_option_tags($choices) ?>
                        </select>
                        <select name="product_id[]" aria-label="商品">
                            <option value="">先に保管場所を選択</option>
                        </select>
                    <?php endif; ?>
                    <input type="number" inputmode="numeric" name="qty[]" min="1" <?= $isIncrease ? 'max="9999"' : '' ?> placeholder="数量" aria-label="数量">
                    <button type="button" class="button-secondary button-sm remove-line">削除</button>
                </div>
            </template>
        </form>

        <?php if (!$isIncrease): ?>
            <script type="application/json" id="stock-choices">
                <?= json_encode($choices, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
            </script>
            <script src="/assets/js/stock-picker.js"></script>
        <?php endif; ?>
        <script src="/assets/js/lines.js"></script>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>