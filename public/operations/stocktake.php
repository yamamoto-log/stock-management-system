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

// ---------------------------------------------------------------
// 2. 箱の中身（記録上の数）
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

$contents = $boxId > 0 ? box_contents($pdo, $boxId) : [];

$pageTitle    = '棚卸し';
$pageSubtitle = '箱の中身を数えて、実際の数を入力します。記録との差の分だけ、在庫を直します。';
require __DIR__ . '/../../includes/layout/header.php';
?>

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
    <div class="search-options note">拠点を変えたときは、箱をもう一度選んでください。</div>
</form>

<?php if ($boxId === 0): ?>
    <div class="card">
        <p class="empty">数える箱を選んで「表示する」を押してください。</p>
    </div>
<?php else: ?>
    <div class="card">
        <div class="card-head">
            <h2><?= h($storages[$boxId]) ?> の中身</h2>
            <span class="note"><?= h((string)count($contents)) ?> 商品</span>
        </div>
        <?php if (empty($contents)): ?>
            <p class="empty">記録上、この箱には商品が入っていません。</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <tr>
                        <th>商品</th>
                        <th class="num">記録の数</th>
                    </tr>
                    <?php foreach ($contents as $productId => $item): ?>
                        <tr>
                            <td><?= h($item['name']) ?></td>
                            <td class="num qty"><?= h((string)$item['qty']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../../includes/layout/footer.php'; ?>