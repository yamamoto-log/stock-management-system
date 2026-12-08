<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_login();

$pdo  = getDb();
$user = current_user();

// ---------------------------------------------------------------
// 1. 検索条件を受け取る（GET）。選択肢にない値は「指定なし」として扱う
// ---------------------------------------------------------------
$name         = trim($_GET['name'] ?? '');
$categoryId   = (int)($_GET['category_id'] ?? 0);
$target       = $_GET['target'] ?? '';
$season       = $_GET['season'] ?? '';
$locationId   = (int)($_GET['location_id'] ?? 0);
$showInactive = isset($_GET['show_inactive']);

if (!array_key_exists($target, labels('target'))) {
    $target = '';
}
if (!array_key_exists($season, labels('season'))) {
    $season = '';
}

// 選択肢に使うカテゴリと拠点
$categories = $pdo->query('SELECT id, name FROM categories ORDER BY id')->fetchAll();
$locations  = $pdo->query("SELECT id, name FROM locations WHERE status = 'active' ORDER BY id")->fetchAll();

// 選んだ拠点の名前（見出しに表示する）
$selectedLocationName = '';
foreach ($locations as $location) {
    if ((int)$location['id'] === $locationId) {
        $selectedLocationName = $location['name'];
    }
}

// ---------------------------------------------------------------
// 2. 検索条件に合わせて、SQL を組み立てる
// ---------------------------------------------------------------
// 所属拠点（自拠点）の番号と名前。商品一覧では、絞り込まずにいつも自拠点の在庫数を出す
$myLocationId = $user['location_id'];
$stmt = $pdo->prepare('SELECT name FROM locations WHERE id = ?');
$stmt->execute([$myLocationId]);
$myLocationName = (string)$stmt->fetchColumn();

// 拠点の条件で自拠点を選んだときは、同じ列が2つにならないように「選んだ拠点」の列を出さない
$showSelectedColumn = $locationId > 0 && $locationId !== $myLocationId;

$where  = [];   // WHERE に並べる条件
$params = [];   // 条件に渡す値（? の順番と同じ順に入れる）

// 自拠点の在庫数（いつも出す。輸送中の箱は含めない）
$params[] = $myLocationId;

// 拠点を選んだときだけ、その拠点の在庫数の列を追加する（絞り込みにも使う）
$locationColumn = '';
if ($locationId > 0) {
    $locationColumn = ",
        COALESCE(SUM(CASE WHEN b.status <> 'in_transit' AND b.location_id = ? THEN s.qty END), 0) AS location_qty";
    $params[] = $locationId;
}

if ($name !== '') {
    $where[]  = 'p.name LIKE ?';
    $params[] = '%' . addcslashes($name, '%_\\') . '%';
}
if ($categoryId > 0) {
    $where[]  = 'p.category_id = ?';
    $params[] = $categoryId;
}
if ($target !== '') {
    $where[]  = 'p.target = ?';
    $params[] = $target;
}
if ($season !== '') {
    $where[]  = 'p.season = ?';
    $params[] = $season;
}
if (!$showInactive) {
    $where[] = "p.status = 'active'";
}

$sql = "
    SELECT p.id, p.name, p.size, p.target, p.season, p.color, p.pattern, p.status,
           c.name AS category_name,
           COALESCE(SUM(CASE WHEN b.status <> 'in_transit' THEN s.qty END), 0) AS total_qty,
           COALESCE(SUM(CASE WHEN b.status = 'in_transit' THEN s.qty END), 0)
           + (
               SELECT COALESCE(SUM(oi.qty), 0)
               FROM operation_items oi
               JOIN operations o ON o.id = oi.operation_id
               WHERE o.type = 'item_transfer'
                 AND o.status = 'in_transit'
                 AND oi.product_id = p.id
             ) AS transit_qty,
           COALESCE(SUM(CASE WHEN b.status <> 'in_transit' AND b.location_id = ? THEN s.qty END), 0) AS own_qty
           $locationColumn
    FROM products p
    JOIN categories c  ON c.id = p.category_id
    LEFT JOIN stocks s ON s.product_id = p.id
    LEFT JOIN boxes b  ON b.id = s.box_id
";
if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' GROUP BY p.id';
if ($locationId > 0) {
    $sql .= ' HAVING location_qty > 0';
}
$sql .= ' ORDER BY p.id';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

// ---------------------------------------------------------------
// 3. タイトルの行（★ 段階4：説明の1行と、主な操作のボタン）
// ---------------------------------------------------------------
$pageTitle    = '商品一覧';
$pageSubtitle = '商品ごとの在庫数と、どの拠点にあるかを確認できます。';
$pageActions  = [];
if ($user['role'] === 'admin') {
    $pageActions[] = ['href' => '/products/edit.php', 'label' => '商品を登録', 'icon' => 'plus'];
}
require __DIR__ . '/../../includes/layout/header.php';
?>

<form method="get" class="search-form">
    <div class="form-row">
        <label for="name">商品名</label>
        <input type="text" id="name" name="name" value="<?= h($name) ?>" placeholder="例：訪問着">
    </div>
    <div class="form-row">
        <label for="category_id">カテゴリ</label>
        <select id="category_id" name="category_id">
            <option value="">すべて</option>
            <?php foreach ($categories as $category): ?>
                <option value="<?= h((string)$category['id']) ?>"
                    <?= $categoryId === (int)$category['id'] ? 'selected' : '' ?>>
                    <?= h($category['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label for="target">対象</label>
        <select id="target" name="target">
            <option value="">すべて</option>
            <?php foreach (labels('target') as $value => $text): ?>
                <option value="<?= h($value) ?>" <?= $target === $value ? 'selected' : '' ?>><?= h($text) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label for="season">季節</label>
        <select id="season" name="season">
            <option value="">すべて</option>
            <?php foreach (labels('season') as $value => $text): ?>
                <option value="<?= h($value) ?>" <?= $season === $value ? 'selected' : '' ?>><?= h($text) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="form-row">
        <label for="location_id">拠点</label>
        <select id="location_id" name="location_id">
            <option value="">すべて</option>
            <?php foreach ($locations as $location): ?>
                <option value="<?= h((string)$location['id']) ?>"
                    <?= $locationId === (int)$location['id'] ? 'selected' : '' ?>>
                    <?= h($location['name']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <!-- ★ ボタンを1つのまとまりにして、検索の条件の横に並べる -->
    <div class="search-actions">
        <button type="submit"><?= icon('search') ?>検索</button>
        <a href="/products/" class="button button-secondary">条件をクリア</a>
    </div>
    <!-- ★ チェックボックスは、条件の下の行に置く -->
    <div class="search-options">
        <label>
            <input type="checkbox" name="show_inactive" value="1" <?= $showInactive ? 'checked' : '' ?>>
            廃番も表示する
        </label>
    </div>
</form>

<!-- ★ 件数と補足を、表の上の帯にまとめたカード -->
<div class="card">
    <div class="card-head">
        <span><strong><?= h((string)count($products)) ?></strong> 件</span>
        <span class="note">在庫数は各拠点にある数です。輸送中の商品は「輸送中」の列に表示します。</span>
    </div>

    <?php if (empty($products)): ?>
        <p class="empty">条件に合う商品はありません。</p>
    <?php else: ?>
        <div class="table-wrap table-scroll">
            <table>
                <tr>
                    <th>商品コード</th>
                    <th>商品名</th>
                    <th>サイズ</th>
                    <th>カテゴリ</th>
                    <th>対象</th>
                    <th>季節</th>
                    <th>色</th>
                    <th>柄</th>
                    <th class="num">在庫数<br>（<?= h($myLocationName) ?>）</th>
                    <?php if ($showSelectedColumn): ?>
                        <th class="num">在庫数<br>（<?= h($selectedLocationName) ?>）</th>
                    <?php endif; ?>
                    <th class="num">在庫数<br>（全拠点）</th>
                    <th class="num">輸送中</th>
                </tr>
                <?php foreach ($products as $product): ?>
                    <?php $isInactive = $product['status'] === 'inactive'; ?>
                    <tr class="<?= $isInactive ? 'is-inactive' : '' ?>">
                        <td class="nowrap">
                            <a class="code" href="/products/show.php?id=<?= h((string)$product['id']) ?>">
                                <?= h(product_code((int)$product['id'])) ?>
                            </a>
                        </td>
                        <td class="nowrap">
                            <?= h($product['name']) ?>
                            <?php if ($isInactive): ?>
                                <span class="badge badge-neutral">廃番</span>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap"><?= ($product['size'] ?? '') === '' ? '<span class="muted">—</span>' : h($product['size']) ?></td>
                        <td class="nowrap"><?= h($product['category_name']) ?></td>
                        <td class="nowrap"><?= h(label('target', $product['target'])) ?></td>
                        <td class="nowrap"><?= h(label('season', $product['season'])) ?></td>
                        <td class="nowrap"><?= ($product['color'] ?? '') === '' ? '<span class="muted">—</span>' : h($product['color']) ?></td>
                        <td class="nowrap"><?= ($product['pattern'] ?? '') === '' ? '<span class="muted">—</span>' : h($product['pattern']) ?></td>
                        <td class="num <?= (int)$product['own_qty'] === 0 ? 'muted' : 'qty' ?>"><?= h((string)$product['own_qty']) ?></td>
                        <?php if ($showSelectedColumn): ?>
                            <td class="num qty"><?= h((string)$product['location_qty']) ?></td>
                        <?php endif; ?>
                        <td class="num qty"><?= h((string)$product['total_qty']) ?></td>
                        <td class="num">
                            <?php if ((int)$product['transit_qty'] > 0): ?>
                                <span class="badge badge-warning"><?= h((string)$product['transit_qty']) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>