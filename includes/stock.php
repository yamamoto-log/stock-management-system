<?php
// 在庫を扱う共通の処理（入庫・出庫・在庫調整・保管場所変更・移動で使う）

/**
 * 在庫の操作ができないときの例外（利用者に表示するメッセージを持つ）
 */
class StockException extends RuntimeException {}

// ---------------------------------------------------------------
// 選択肢を作る
// ---------------------------------------------------------------

/**
 * 拠点の保管場所の選択肢（箱なしが先、使用中の箱だけ）
 * 戻り値：[箱ID => '箱なし' や 'BOX-0004（夏物…）']
 */
function storage_options(PDO $pdo, int $locationId): array
{
    $stmt = $pdo->prepare(
        "SELECT id, loose_location_id, note FROM boxes
         WHERE location_id = ? AND status = 'active'
         ORDER BY (loose_location_id IS NULL), id"
    );
    $stmt->execute([$locationId]);

    $options = [];
    foreach ($stmt->fetchAll() as $box) {
        if ($box['loose_location_id'] !== null) {
            $options[(int)$box['id']] = '箱なし';
        } else {
            $memo = $box['note'] ? '（' . mb_strimwidth($box['note'], 0, 24, '…') . '）' : '';
            $options[(int)$box['id']] = box_code((int)$box['id']) . $memo;
        }
    }
    return $options;
}

/**
 * 利用中の商品の選択肢
 * 戻り値：[商品ID => 'P-0001 訪問着 M（桃）']
 */
function product_options(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT id, name, size, color FROM products WHERE status = 'active' ORDER BY id"
    )->fetchAll();

    $options = [];
    foreach ($rows as $row) {
        $text = product_code((int)$row['id']) . ' ' . $row['name'];
        if ($row['size'] !== null) {
            $text .= ' ' . $row['size'];
        }
        if ($row['color'] !== null) {
            $text .= '（' . $row['color'] . '）';
        }
        $options[(int)$row['id']] = $text;
    }
    return $options;
}

/**
 * 商品の選択肢を、カテゴリごとにまとめ直す（入庫・在庫調整の増やすで使う）
 * $products は product_options() の結果（[商品ID => 表示名]）。ここにない商品（廃番など）は入れない
 * 戻り値：['着物' => [商品ID => 表示名, …], '帯' => […], …]（カテゴリの番号の順）
 */
function product_option_groups(PDO $pdo, array $products): array
{
    $rows = $pdo->query(
        'SELECT p.id, c.name AS category_name
           FROM products p
           JOIN categories c ON c.id = p.category_id
          ORDER BY c.id, p.id'
    )->fetchAll();

    $groups = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if (isset($products[$id])) {
            $groups[$row['category_name']][$id] = $products[$id];
        }
    }
    return $groups;
}

/**
 * カテゴリごとの見出し（optgroup）つきの、商品の選択肢（<option> のタグ）
 */
function product_group_option_tags(array $groups, string $selectedProductId = ''): string
{
    $html = '';
    foreach ($groups as $categoryName => $items) {
        $html .= '<optgroup label="' . h($categoryName) . '">';
        foreach ($items as $id => $text) {
            $id    = (string)$id;
            $html .= '<option value="' . h($id) . '"' . ($id === $selectedProductId ? ' selected' : '') . '>'
                . h($text) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

/**
 * 拠点にある在庫の選択肢（出庫・減らす調整で使う）
 * 戻り値：['箱ID:商品ID' => ['box_id' => …, 'product_id' => …, 'qty' => …, 'label' => '箱なし / P-0001 訪問着 M（残 4）']]
 */
function stock_options(PDO $pdo, int $locationId): array
{
    $stmt = $pdo->prepare(
        "SELECT s.box_id, s.product_id, s.qty, b.loose_location_id, b.note
         FROM stocks s
         JOIN boxes b ON b.id = s.box_id
         WHERE b.location_id = ? AND b.status = 'active'
         ORDER BY (b.loose_location_id IS NULL), b.id, s.product_id"
    );
    $stmt->execute([$locationId]);

    $products = product_options($pdo);
    $options  = [];
    foreach ($stmt->fetchAll() as $row) {
        $boxId       = (int)$row['box_id'];
        $productId   = (int)$row['product_id'];
        $storage     = $row['loose_location_id'] !== null ? '箱なし' : box_code($boxId);
        $productName = $products[$productId] ?? product_code($productId);

        // 選択肢の見出し（箱なし／BOX-0004（メモの先頭））
        $group = $storage;
        if ($row['loose_location_id'] === null && $row['note'] !== null && $row['note'] !== '') {
            $group .= '（' . mb_strimwidth($row['note'], 0, 30, '…') . '）';
        }

        $options[$boxId . ':' . $productId] = [
            'box_id'     => $boxId,
            'product_id' => $productId,
            'qty'        => (int)$row['qty'],
            'name'       => $storage . ' / ' . $productName,
            'label'      => $storage . ' / ' . $productName . '（残 ' . $row['qty'] . '）',
            'group'      => $group,
            'item_label' => $productName . '（残 ' . $row['qty'] . '）',
        ];
    }
    return $options;
}

/**
 * 明細で「保管場所 → 商品」の順に選ぶための一覧
 * stock_options() の「箱ID:商品ID」を、保管場所ごとにまとめ直す
 * 戻り値：[
 *   ['id' => 箱ID, 'label' => 'BOX-0004（メモ）', 'items' => [
 *       ['id' => 商品ID, 'label' => 'P-0001 訪問着 …', 'qty' => 残数], …
 *   ]], …
 * ]
 * （JavaScript に渡したときに順番が変わらないように、連想配列ではなく配列にする）
 */
function stock_choices(array $stockOptions, array $storages, array $products): array
{
    $byBox = [];
    foreach ($stockOptions as $key => $option) {
        [$boxId, $productId] = array_map('intval', explode(':', (string)$key));
        if (!isset($byBox[$boxId])) {
            $byBox[$boxId] = [
                'id'    => $boxId,
                'label' => $storages[$boxId] ?? box_code($boxId),
                'items' => [],
            ];
        }
        $byBox[$boxId]['items'][] = [
            'id'    => $productId,
            'label' => $products[$productId] ?? product_code($productId),
            'qty'   => (int)$option['qty'],
        ];
    }
    return array_values($byBox);
}

/**
 * stock_key（"箱ID:商品ID"）を、[箱ID, 商品ID] の文字列に分ける
 * 片方だけ選ばれている（"5:" など）ときも、選ばれている方を残す
 */
function split_stock_key(string $key): array
{
    $parts = explode(':', $key, 2);
    return [$parts[0] ?? '', $parts[1] ?? ''];
}

/**
 * 保管場所の選択肢（<option> のタグ）
 */
function box_option_tags(array $choices, string $selectedBoxId = ''): string
{
    $html = '';
    foreach ($choices as $box) {
        $id    = (string)$box['id'];
        $html .= '<option value="' . h($id) . '"' . ($id === $selectedBoxId ? ' selected' : '') . '>'
            . h($box['label']) . '</option>';
    }
    return $html;
}

/**
 * 選んだ保管場所の中にある商品の選択肢（<option> のタグ）
 */
function product_option_tags(array $choices, string $boxId, string $selectedProductId = ''): string
{
    foreach ($choices as $box) {
        if ((string)$box['id'] !== $boxId) {
            continue;
        }
        $html = '';
        foreach ($box['items'] as $item) {
            $id    = (string)$item['id'];
            $html .= '<option value="' . h($id) . '"' . ($id === $selectedProductId ? ' selected' : '') . '>'
                . h($item['label'] . '（残り ' . $item['qty'] . '）') . '</option>';
        }
        return $html;
    }
    return '';
}

// ---------------------------------------------------------------
// 在庫を変える（必ずトランザクションの中で呼ぶ）
// ---------------------------------------------------------------

/**
 * 箱の行をロックし、その拠点の使用中の箱であることを確かめる
 */
function lock_box(PDO $pdo, int $boxId, int $locationId): void
{
    $stmt = $pdo->prepare('SELECT location_id, status FROM boxes WHERE id = ? FOR UPDATE');
    $stmt->execute([$boxId]);
    $box = $stmt->fetch();

    if ($box === false || (int)$box['location_id'] !== $locationId || $box['status'] !== 'active') {
        throw new StockException('選んだ保管場所が使えない状態になっています。画面を開き直してください。');
    }
}

/**
 * 在庫を増やす（行がなければ作る）
 */
function add_stock(PDO $pdo, int $boxId, int $productId, int $qty): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO stocks (box_id, product_id, qty) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)'
    );
    $stmt->execute([$boxId, $productId, $qty]);
}

/**
 * 在庫を減らす（行をロックして残数を確かめ、0になったら行を削除する）
 */
function remove_stock(PDO $pdo, int $boxId, int $productId, int $qty, string $label): void
{
    $stmt = $pdo->prepare('SELECT qty FROM stocks WHERE box_id = ? AND product_id = ? FOR UPDATE');
    $stmt->execute([$boxId, $productId]);
    $current = $stmt->fetchColumn();
    $current = $current === false ? 0 : (int)$current;

    if ($current < $qty) {
        throw new StockException($label . ' の在庫が足りません（残り ' . $current . '）。');
    }

    if ($current === $qty) {
        $pdo->prepare('DELETE FROM stocks WHERE box_id = ? AND product_id = ?')
            ->execute([$boxId, $productId]);
    } else {
        $pdo->prepare('UPDATE stocks SET qty = qty - ? WHERE box_id = ? AND product_id = ?')
            ->execute([$qty, $boxId, $productId]);
    }
}

/**
 * 操作の記録を追加して、その ID を返す
 * status は移動（item_transfer / box_transfer）のときだけ指定する
 */
function create_operation(PDO $pdo, array $data): int
{
    $stmt = $pdo->prepare(
        'INSERT INTO operations
            (type, user_id, from_location_id, to_location_id, status, reason, note, related_operation_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $data['type'],
        $data['user_id'],
        $data['from_location_id'] ?? null,
        $data['to_location_id'] ?? null,
        $data['status'] ?? null,
        $data['reason'] ?? null,
        $data['note'] ?? null,
        $data['related_operation_id'] ?? null,
    ]);
    return (int)$pdo->lastInsertId();
}

/**
 * 操作の明細を追加する
 */
function add_operation_item(PDO $pdo, int $operationId, int $productId, int $qty, ?int $fromBoxId, ?int $toBoxId): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO operation_items (operation_id, product_id, qty, from_box_id, to_box_id)
         VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([$operationId, $productId, $qty, $fromBoxId, $toBoxId]);
}

/**
 * 拠点の箱なし用の箱の ID を返す
 */
function loose_box_id(PDO $pdo, int $locationId): int
{
    $stmt = $pdo->prepare('SELECT id FROM boxes WHERE loose_location_id = ?');
    $stmt->execute([$locationId]);
    $id = $stmt->fetchColumn();
    if ($id === false) {
        throw new StockException('拠点の箱なしが見つかりません。管理者に連絡してください。');
    }
    return (int)$id;
}

/**
 * 箱が、その拠点の使用中の箱かどうか（ロックはしない）
 */
function box_is_usable(PDO $pdo, int $boxId, int $locationId): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM boxes WHERE id = ? AND location_id = ? AND status = 'active'");
    $stmt->execute([$boxId, $locationId]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * 箱ごと移動で送った箱を記録する
 */
function add_operation_box(PDO $pdo, int $operationId, int $boxId): void
{
    $pdo->prepare('INSERT INTO operation_boxes (operation_id, box_id) VALUES (?, ?)')
        ->execute([$operationId, $boxId]);
}

/**
 * 箱ごと移動で、発送したときの箱の中身を記録する
 * （在庫は動かさない。stocks の今の中身を operation_box_items にコピーするだけ）
 * 呼ぶ前に、箱をロックしておくこと（コピーしている間に中身が変わらないように）
 */
function add_operation_box_items(PDO $pdo, int $operationId, int $boxId): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO operation_box_items (operation_id, box_id, product_id, qty)
         SELECT ?, box_id, product_id, qty
           FROM stocks
          WHERE box_id = ?'
    );
    $stmt->execute([$operationId, $boxId]);
}

/**
 * 移動の内容の要約を返す
 * [移動ID => '訪問着 ×3 ほか1件' / 'BOX-0004 ほか1箱']
 */
function transfer_summaries(PDO $pdo, array $ids): array
{
    // 重複を除き、キーを 0, 1, 2, … に振り直す（execute() は 0 から順のキーを前提にする）
    $ids = array_values(array_unique($ids));
    if (empty($ids)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $summaries    = [];

    // 商品移動
    $stmt = $pdo->prepare(
        "SELECT oi.operation_id, p.name, oi.qty
         FROM operation_items oi
         JOIN products p ON p.id = oi.product_id
         WHERE oi.operation_id IN ($placeholders)
         ORDER BY oi.id"
    );
    $stmt->execute($ids);
    $itemsByOp = [];
    foreach ($stmt->fetchAll() as $row) {
        $itemsByOp[(int)$row['operation_id']][] = $row;
    }
    foreach ($itemsByOp as $opId => $items) {
        $text = $items[0]['name'] . ' ×' . $items[0]['qty'];
        if (count($items) > 1) {
            $text .= ' ほか' . (count($items) - 1) . '件';
        }
        $summaries[$opId] = $text;
    }

    // 箱ごと移動
    $stmt = $pdo->prepare(
        "SELECT operation_id, box_id
         FROM operation_boxes
         WHERE operation_id IN ($placeholders)
         ORDER BY box_id"
    );
    $stmt->execute($ids);
    $boxesByOp = [];
    foreach ($stmt->fetchAll() as $row) {
        $boxesByOp[(int)$row['operation_id']][] = (int)$row['box_id'];
    }
    foreach ($boxesByOp as $opId => $boxIds) {
        $text = box_code($boxIds[0]);
        if (count($boxIds) > 1) {
            $text .= ' ほか' . (count($boxIds) - 1) . '箱';
        }
        $summaries[$opId] = $text;
    }

    return $summaries;
}

/**
 * 操作の種類と出来事（done / received / cancelled）から、表示する名前を返す
 * 履歴一覧・ダッシュボードで使う
 */
function event_name(string $type, string $event): string
{
    $kind = $type === 'box_transfer' ? '（箱ごと）' : '（商品）';
    if ($event === 'received') {
        return '受取' . $kind;
    }
    if ($event === 'cancelled') {
        return '取消' . $kind;
    }
    return [
        'stock_in'      => '入庫',
        'stock_out'     => '出庫',
        'adjustment'    => '在庫調整',
        'relocation'    => '保管場所変更',
        'item_transfer' => '発送（商品）',
        'box_transfer'  => '発送（箱ごと）',
    ][$type] ?? $type;
}

/**
 * 出来事のラベルの色（style.css の badge-○○）
 * 増える操作は緑、減る操作は赤、移動は青、直す操作は黄
 */
function event_badge_class(string $type, string $event): string
{
    if ($event === 'received') {
        return 'badge-success';
    }
    if ($event === 'cancelled') {
        return 'badge-neutral';
    }
    return [
        'stock_in'      => 'badge-success',
        'stock_out'     => 'badge-danger',
        'adjustment'    => 'badge-warning',
        'relocation'    => 'badge-primary',
        'item_transfer' => 'badge-info',
        'box_transfer'  => 'badge-info',
    ][$type] ?? 'badge-neutral';
}

/**
 * 拠点間の移動（商品移動・箱ごと移動）か
 */
function is_transfer(string $type): bool
{
    return in_array($type, ['item_transfer', 'box_transfer'], true);
}

/**
 * 移動の状態に合わせたラベルのクラスを返す
 * （輸送中＝黄、受取済み＝緑、取消＝灰）
 */
function transfer_badge_class(string $status): string
{
    return match ($status) {
        'in_transit' => 'badge-warning',
        'received'   => 'badge-success',
        default      => 'badge-neutral',
    };
}