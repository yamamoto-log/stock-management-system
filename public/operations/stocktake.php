<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/stock.php';
require_login();

$pdo  = getDb();
$user = current_user();

// ---------------------------------------------------------------
// 1. 拠点と箱を決める（GET）
// ---------------------------------------------------------------
$locations     = $pdo->query("SELECT id, name FROM locations WHERE status = 'active' ORDER BY id")->fetchAll();
$locationNames = array_column($locations, 'name', 'id');

$locationId = (int)($_GET['location_id'] ?? $user['location_id']);
if (!isset($locationNames[$locationId])) {
    $locationId = $user['location_id'];
}

// この拠点にある、使える箱（移動中の箱は入らない。箱なしが先頭）
$storages = storage_options($pdo, $locationId);

// 箱は候補の中にあるときだけ使う（拠点を切り替えて、ほかの拠点の箱が残ったときなど）
$boxId = (int)($_GET['box_id'] ?? 0);
if (!isset($storages[$boxId])) {
    $boxId = 0;
}

// 箱なし（店頭）を数えるときは、注意書きを出す
$isLooseBox = $boxId > 0 && $boxId === loose_box_id($pdo, $locationId);

// 確認中の内容をしまう場所（箱ごとに分ける。別のタブで別の箱を数えても混ざらない）
$formKey = 'stocktake_' . $boxId;

// ---------------------------------------------------------------
// 2. 箱の中身（記録上の数）と、行を足すときの商品の選択肢
// ---------------------------------------------------------------

/**
 * 箱の中身を、商品の名前つきで返す（キーは商品 ID）
 * 廃番の商品も箱に残っていることがあるので、product_options() は使わない
 */
function box_contents(PDO $pdo, int $boxId): array
{
    $stmt = $pdo->prepare(
        'SELECT s.product_id, s.qty, p.name, p.size, p.color
         FROM stocks s
         JOIN products p ON p.id = s.product_id
         WHERE s.box_id = ?
         ORDER BY s.product_id'
    );
    $stmt->execute([$boxId]);

    $contents = [];
    foreach ($stmt->fetchAll() as $row) {
        $name = product_code((int)$row['product_id']) . ' ' . $row['name'];
        if ($row['size'] !== null) {
            $name .= ' ' . $row['size'];
        }
        if ($row['color'] !== null) {
            $name .= '（' . $row['color'] . '）';
        }
        $contents[(int)$row['product_id']] = [
            'name' => $name,
            'qty'  => (int)$row['qty'],
        ];
    }
    return $contents;
}

/**
 * 箱の中身を「商品 ID => 数」だけの形にする（記録が変わったかを比べるときに使う）
 */
function content_qtys(array $contents): array
{
    return array_map(fn($item) => $item['qty'], $contents);
}

/**
 * 登録の直前に、箱の中身の数を FOR UPDATE で読む（キーは商品 ID、キーの順に並べる）
 * 先に lock_box() で箱をロックしておくこと
 */
function locked_box_qtys(PDO $pdo, int $boxId): array
{
    $stmt = $pdo->prepare('SELECT product_id, qty FROM stocks WHERE box_id = ? FOR UPDATE');
    $stmt->execute([$boxId]);

    $qtys = [];
    foreach ($stmt->fetchAll() as $row) {
        $qtys[(int)$row['product_id']] = (int)$row['qty'];
    }
    ksort($qtys);
    return $qtys;
}

$contents      = $boxId > 0 ? box_contents($pdo, $boxId) : [];
$products      = product_options($pdo);   // 行を足すときの選択肢（廃番は出さない）
$productGroups = product_option_groups($pdo, $products);

// ---------------------------------------------------------------
// 3. 入力値のチェック
// ---------------------------------------------------------------
function validate_stocktake(array $input, array $contents, array $products): array
{
    $errors = ['count' => [], 'extra' => []];

    // 記録にある商品：全部の行に、数えた数が必要
    foreach ($contents as $productId => $item) {
        $count = $input['counts'][$productId] ?? '';
        if ($count === '') {
            $errors['count'][$productId] = '数えた数を入力してください（なかったときは 0）。';
        } elseif (!ctype_digit($count) || (int)$count > 9999) {
            $errors['count'][$productId] = '0〜9999の整数で入力してください。';
        }
    }

    // 記録にない商品（足した行）
    $seen = [];
    foreach ($input['extra'] as $i => $line) {
        $productId = (int)$line['product_id'];
        if (!isset($products[$productId])) {
            $errors['extra'][$i] = '商品を選択してください。';
        } elseif (isset($contents[$productId])) {
            $errors['extra'][$i] = 'この商品は記録にあります。上の表の「実際の数」に入力してください。';
        } elseif (isset($seen[$productId])) {
            $errors['extra'][$i] = '同じ商品の行がほかにもあります。1つの行にまとめてください。';
        } elseif (!ctype_digit($line['qty']) || (int)$line['qty'] < 1 || (int)$line['qty'] > 9999) {
            $errors['extra'][$i] = '数量は1〜9999の整数で入力してください。';
        }
        $seen[$productId] = true;
    }

    if ($input['note'] === '') {
        $errors['note'] = '理由を入力してください。';
    } elseif (mb_strlen($input['note']) > 500) {
        $errors['note'] = '理由は500文字以内で入力してください。';
    }

    // 中身が空のキーは消す（empty($errors) で「エラーなし」と判断できるように）
    if (empty($errors['count'])) {
        unset($errors['count']);
    }
    if (empty($errors['extra'])) {
        unset($errors['extra']);
    }
    return $errors;
}

/**
 * 記録と実際の数の差を出す（差がない商品は入れない）
 * 戻り値：[['product_id' => …, 'name' => …, 'before' => 記録の数, 'after' => 実際の数, 'diff' => 差], …]
 */
function stocktake_diffs(array $input, array $contents, array $products): array
{
    $diffs = [];
    foreach ($contents as $productId => $item) {
        $after = (int)$input['counts'][$productId];
        if ($after !== $item['qty']) {
            $diffs[] = [
                'product_id' => $productId,
                'name' => $item['name'],
                'before' => $item['qty'],
                'after' => $after,
                'diff' => $after - $item['qty']
            ];
        }
    }
    foreach ($input['extra'] as $line) {
        $productId = (int)$line['product_id'];
        $diffs[] = [
            'product_id' => $productId,
            'name' => $products[$productId],
            'before' => 0,
            'after' => (int)$line['qty'],
            'diff' => (int)$line['qty']
        ];
    }
    return $diffs;
}

/** 入力画面を開いたときの、空の入力 */
function empty_stocktake_input(array $contents): array
{
    return [
        'expected' => content_qtys($contents),        // 画面を開いたときの記録の数
        'counts'   => array_fill_keys(array_keys($contents), ''),
        'extra'    => [],
        'note'     => '棚卸し',
    ];
}

// ---------------------------------------------------------------
// 4. step で処理を切り替える
// ---------------------------------------------------------------
$step        = $_POST['step'] ?? '';
$errors      = [];
$showConfirm = false;
$diffs       = [];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    form_clear($formKey);
    $input = empty_stocktake_input($contents);
} else {
    verify_csrf();

    // 数えている間に、箱が移動・廃止されて使えなくなったとき
    if ($boxId === 0) {
        set_flash('error', '選んだ箱が使えない状態になっています。箱を選び直してください。');
        redirect('/operations/stocktake.php?location_id=' . $locationId);
    }

    if ($step === 'confirm') {
        // 画面を開いたときの記録の数（hidden で送られてくる）
        $expected = [];
        foreach ($_POST['expected'] ?? [] as $productId => $qty) {
            $expected[(int)$productId] = (int)$qty;
        }

        // 数えた数（記録にある商品）
        $counts = [];
        foreach ($contents as $productId => $item) {
            $counts[$productId] = trim((string)($_POST['counts'][$productId] ?? ''));
        }

        // 足した行（商品も数も空の行は、なかったことにする）
        $extra      = [];
        $extraQtys  = $_POST['extra_qty'] ?? [];
        foreach ($_POST['extra_product_id'] ?? [] as $i => $productId) {
            $line = [
                'product_id' => (string)$productId,
                'qty'        => trim((string)($extraQtys[$i] ?? '')),
            ];
            if ($line['product_id'] === '' && $line['qty'] === '') {
                continue;
            }
            $extra[] = $line;
        }

        $input = [
            'expected' => $expected,
            'counts'   => $counts,
            'extra'    => $extra,
            'note'     => trim($_POST['note'] ?? ''),
        ];

        // 画面を開いてから、ほかの人がこの箱の在庫を変えていないか（箱の中身をまとめて比べる）
        // 並び順にかかわらず比べられるように、キーで並べてから比べる
        $current = content_qtys($contents);
        ksort($expected);
        ksort($current);
        if ($expected !== $current) {
            $errors['changed'] = '数えている間に、この箱の在庫が変わりました。最新の記録を表示したので、もう一度数えてください。';
            $input['expected'] = $current;
            $input['counts']   = array_fill_keys(array_keys($contents), '');
        } else {
            $errors = validate_stocktake($input, $contents, $products);
        }

        if (empty($errors)) {
            // 差がなくても確認画面を出す（「棚卸しを記録する」で、数えたことだけを記録する）
            $diffs = stocktake_diffs($input, $contents, $products);
            form_save($formKey, $input);
            $showConfirm = true;
        }
    } elseif ($step === 'back') {
        $input = form_load($formKey) ?? empty_stocktake_input($contents);
    } elseif ($step === 'commit') {
        $input = form_load($formKey);
        if ($input === null) {
            set_flash('error', '確認中の内容が見つかりませんでした。別の画面で同じ操作をしたか、時間がたって無効になった可能性があります。もう一度入力してください。');
            redirect($_SERVER['REQUEST_URI']);
        }

        try {
            $pdo->beginTransaction();

            // 箱をロックしてから、箱の中身を読む（ほかの操作は lock_box() で待たされる）
            lock_box($pdo, $boxId, $locationId);
            $locked = locked_box_qtys($pdo, $boxId);

            // 画面を開いたときの記録の数と比べる。ちがえば、数え直してもらう
            $expected = $input['expected'];
            ksort($expected);
            $current = content_qtys($contents);
            ksort($current);
            if ($locked !== $expected || $current !== $expected) {
                throw new StockException('数えている間に、この箱の在庫が変わりました。もう一度数えてください。');
            }
            // 確認のあとで商品が廃番になったときなど
            if (!empty(validate_stocktake($input, $contents, $products))) {
                throw new StockException('確認のあとで、入力した内容が使えなくなりました。もう一度入力してください。');
            }

            $diffs = stocktake_diffs($input, $contents, $products);

            // 差があるときだけ、在庫調整として記録する（差がなければ在庫は変わらないので、履歴には出さない）
            $operationId = null;
            if (!empty($diffs)) {
                $operationId = create_operation($pdo, [
                    'type'             => 'adjustment',
                    'user_id'          => $user['id'],
                    'from_location_id' => $locationId,
                    'to_location_id'   => $locationId,
                    'note'             => $input['note'],
                ]);

                foreach ($diffs as $diff) {
                    if ($diff['diff'] > 0) {
                        add_stock($pdo, $boxId, $diff['product_id'], $diff['diff']);
                        add_operation_item($pdo, $operationId, $diff['product_id'], $diff['diff'], null, $boxId);
                    } else {
                        remove_stock($pdo, $boxId, $diff['product_id'], -$diff['diff'], $diff['name']);
                        add_operation_item($pdo, $operationId, $diff['product_id'], -$diff['diff'], $boxId, null);
                    }
                }
            }

            // 差があってもなくても、箱に「最後に棚卸しした日時と人」を記録する
            $pdo->prepare('UPDATE boxes SET last_counted_at = NOW(), last_counted_by = ? WHERE id = ?')
                ->execute([$user['id'], $boxId]);

            $pdo->commit();
        } catch (StockException $e) {
            $pdo->rollBack();
            // 箱の中身が変わったので、最新の記録で入力し直してもらう
            form_clear($formKey);
            set_flash('error', $e->getMessage());
            redirect($_SERVER['REQUEST_URI']);
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        form_clear($formKey);
        if ($operationId === null) {
            set_flash('success', '棚卸しを記録しました（' . $storages[$boxId] . '・差はありませんでした）。');
        } else {
            set_flash('success', '棚卸しを登録しました（' . $storages[$boxId] . '・差があった ' . count($diffs) . ' 商品）。'
                . '内容は履歴 #' . $operationId . ' で確認できます。');
        }
        redirect($_SERVER['REQUEST_URI']);
    } else {
        redirect($_SERVER['REQUEST_URI']);
    }
}

$isOtherLocation = $locationId !== $user['location_id'];

$pageTitle    = '棚卸し';
$pageSubtitle = $showConfirm
    ? (empty($diffs)
        ? 'まだ記録されていません。内容を確かめて「棚卸しを記録する」を押してください。'
        : 'まだ登録されていません。内容を確かめて「調整する」を押してください。')
    : '箱の中身を数えて、実際の数を入力します。記録との差の分だけ、在庫を直します。';
require __DIR__ . '/../../includes/layout/header.php';
?>

<?php if ($showConfirm): ?>
    <!-- ========== 確認画面 ========== -->
    <?php if ($isOtherLocation): ?>
        <p class="warning-box">
            所属拠点（<?= h($locationNames[$user['location_id']] ?? '') ?>）以外の拠点
            （<?= h($locationNames[$locationId]) ?>）の在庫を調整します。拠点が正しいか確認してください。
        </p>
    <?php endif; ?>

    <div class="card">
        <div class="card-head">
            <h2>棚卸しの内容</h2>
        </div>
        <div class="table-wrap">
            <table class="detail-table">
                <tr>
                    <th>拠点</th>
                    <td><strong><?= h($locationNames[$locationId]) ?></strong></td>
                </tr>
                <tr>
                    <th>箱</th>
                    <td><strong><?= h($storages[$boxId]) ?></strong></td>
                </tr>
                <tr>
                    <th>理由</th>
                    <td><?= nl2br(h($input['note'])) ?></td>
                </tr>
            </table>
        </div>

        <div class="card-head card-head-sub">
            <h2>記録と実際の数の差</h2>
            <?php if (!empty($diffs)): ?>
                <span class="note">差がある <?= h((string)count($diffs)) ?> 商品（差がない商品は表示していません）</span>
            <?php endif; ?>
        </div>
        <?php if (empty($diffs)): ?>
            <p class="empty">記録と実際の数に差はありません。在庫はそのままで、この箱を数えたことだけを記録します。</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <tr>
                        <th>商品</th>
                        <th class="num">記録</th>
                        <th class="num">実際</th>
                        <th class="num">差</th>
                    </tr>
                    <?php foreach ($diffs as $diff): ?>
                        <tr>
                            <td><?= h($diff['name']) ?></td>
                            <td class="num"><?= h((string)$diff['before']) ?></td>
                            <td class="num"><?= h((string)$diff['after']) ?></td>
                            <td class="num qty"><?= $diff['diff'] > 0 ? '+' : '−' ?><?= h((string)abs($diff['diff'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <form method="post" class="button-row">
        <?= csrf_field() ?>
        <button type="submit" name="step" value="back" class="button-secondary">入力に戻る</button>
        <button type="submit" name="step" value="commit"><?= icon('edit') ?><?= empty($diffs) ? '棚卸しを記録する' : '調整する' ?></button>
    </form>

<?php else: ?>
    <!-- ========== 入力画面 ========== -->

    <!-- 拠点と箱の切り替え（GET で開き直す） -->
    <form method="get" class="search-form">
        <div class="form-row">
            <label for="location_id">拠点</label>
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
            <label for="box_id">数える箱</label>
            <select id="box_id" name="box_id" class="select-fixed">
                <option value="">箱を選択</option>
                <?php foreach ($storages as $id => $text): ?>
                    <option value="<?= h((string)$id) ?>" <?= $boxId === $id ? 'selected' : '' ?>><?= h($text) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="search-actions">
            <button type="submit" class="button-secondary">表示する</button>
        </div>
        <div class="search-options note">拠点を変えたときは、箱をもう一度選んでください。切り替えると、入力中の数は消えます。</div>
    </form>

    <?php if ($boxId === 0): ?>
        <div class="card">
            <p class="empty">数える箱を選んで「表示する」を押してください。</p>
        </div>
    <?php else: ?>

        <?php if (isset($errors['changed'])): ?>
            <p class="flash flash-error"><?= h($errors['changed']) ?></p>
        <?php elseif (!empty($errors)): ?>
            <p class="flash flash-error">入力内容に誤りがあります。赤い文字の所を直してください。</p>
        <?php endif; ?>

        <form method="post" novalidate>
            <?= csrf_field() ?>

            <!-- 画面を開いたときの記録の数（登録までに在庫が変わっていないか確かめるため） -->
            <?php foreach ($input['expected'] as $productId => $qty): ?>
                <input type="hidden" name="expected[<?= h((string)$productId) ?>]" value="<?= h((string)$qty) ?>">
            <?php endforeach; ?>

            <div class="card">
                <div class="card-head">
                    <h2><?= h($storages[$boxId]) ?> の中身</h2>
                    <span class="note">実際に数えた数を入力します。なかった商品は 0 を入力します。</span>
                </div>
                <?php if ($isLooseBox): ?>
                    <p class="warning-box">箱なし（店頭）は、貸し出した商品が戻ってから（閉店後など）数えてください。</p>
                <?php endif; ?>
                <?php if (empty($contents)): ?>
                    <p class="empty">記録上、この箱には商品が入っていません。入っていた商品は、下の「記録にない商品」に入力してください。</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <tr>
                                <th>商品</th>
                                <th class="num">記録の数</th>
                                <th class="num">実際の数</th>
                            </tr>
                            <?php foreach ($contents as $productId => $item): ?>
                                <tr>
                                    <td>
                                        <?= h($item['name']) ?>
                                        <?php if (isset($errors['count'][$productId])): ?>
                                            <p class="field-error"><?= h($errors['count'][$productId]) ?></p>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num qty"><?= h((string)$item['qty']) ?></td>
                                    <td class="num">
                                        <input type="number" inputmode="numeric" min="0" max="9999" class="count-input"
                                            name="counts[<?= h((string)$productId) ?>]"
                                            value="<?= h($input['counts'][$productId] ?? '') ?>"
                                            aria-label="<?= h($item['name']) ?> の実際の数">
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card">
                <div class="card-head">
                    <h2>記録にない商品</h2>
                    <span class="note">記録にない商品が箱に入っていたときだけ、行を足して入力します。</span>
                </div>
                <div class="card-body">
                    <div id="lines">
                        <?php foreach ($input['extra'] as $i => $line): ?>
                            <div class="line-row">
                                <select name="extra_product_id[]" aria-label="商品">
                                    <option value="">商品を選択</option>
                                    <?= product_group_option_tags($productGroups, $line['product_id']) ?>
                                </select>
                                <input type="number" inputmode="numeric" name="extra_qty[]" min="1" max="9999"
                                    value="<?= h($line['qty']) ?>" placeholder="数量" aria-label="数量">
                                <button type="button" class="button-secondary button-sm remove-line">削除</button>
                                <?php if (isset($errors['extra'][$i])): ?>
                                    <p class="field-error"><?= h($errors['extra'][$i]) ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <button type="button" id="add-line" class="button-secondary button-sm"><?= icon('plus') ?>行を追加</button>
                </div>
            </div>

            <div class="card">
                <div class="card-head">
                    <h2>理由</h2>
                </div>
                <div class="card-body">
                    <div class="form-row">
                        <label for="note">理由</label>
                        <textarea id="note" name="note" rows="3"><?= h($input['note']) ?></textarea>
                        <?= field_error($errors, 'note') ?>
                    </div>
                </div>
            </div>

            <div class="button-row">
                <button type="submit" name="step" value="confirm">確認する</button>
            </div>

            <!-- 行を追加するときの見本（画面には表示されない） -->
            <template id="line-template">
                <div class="line-row">
                    <select name="extra_product_id[]" aria-label="商品">
                        <option value="">商品を選択</option>
                        <?= product_group_option_tags($productGroups) ?>
                    </select>
                    <input type="number" inputmode="numeric" name="extra_qty[]" min="1" max="9999" placeholder="数量" aria-label="数量">
                    <button type="button" class="button-secondary button-sm remove-line">削除</button>
                </div>
            </template>
        </form>

        <script src="/assets/js/lines.js"></script>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>