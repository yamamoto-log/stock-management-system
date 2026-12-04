<?php
require_once __DIR__ . '/../includes/bootstrap.php';

// すでにログインしていれば、ダッシュボードへ
if (current_user() !== null) {
    redirect('/dashboard.php');
}

$error   = '';
$loginId = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $loginId  = trim($_POST['login_id'] ?? '');
    $password = $_POST['password'] ?? '';

    // 利用中のユーザーだけを探す（停止中のユーザーはログインできない。
    // ログイン中に停止された場合は、current_user() が次の画面でログアウトさせる）
    $stmt = getDb()->prepare(
        'SELECT id, password_hash, name, role, location_id
         FROM users
         WHERE login_id = ? AND status = ?'
    );
    $stmt->execute([$loginId, 'active']);
    $user = $stmt->fetch();

    if ($user && password_verify($password, $user['password_hash'])) {
        // ログイン成功：セッションIDを作り直してから、ユーザー情報を保存（セッション固定攻撃対策）
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id'          => (int)$user['id'],
            'name'        => $user['name'],
            'role'        => $user['role'],
            'location_id' => (int)$user['location_id'],
        ];
        redirect('/dashboard.php');
    }

    $error = 'ログインIDまたはパスワードが正しくありません。';
}

$pageTitle      = 'ログイン';
$hidePageHeader = true;   // 見出しはカードの中に出す
require __DIR__ . '/../includes/layout/header.php';
?>

<div class="card auth-card">
    <div class="auth-mark" aria-hidden="true">着</div>
    <h1>ログイン</h1>
    <p class="sub"><?= h($appConfig['app_name']) ?>にログインします。</p>

    <?php if ($error !== ''): ?>
        <p class="flash flash-error"><?= h($error) ?></p>
    <?php endif; ?>

    <form method="post">
        <?= csrf_field() ?>
        <div class="form-row">
            <label for="login_id">ログインID</label>
            <input type="text" id="login_id" name="login_id" value="<?= h($loginId) ?>" autocomplete="username" required autofocus>
        </div>
        <div class="form-row">
            <label for="password">パスワード</label>
            <input type="password" id="password" name="password" autocomplete="current-password" required>
        </div>
        <button type="submit" class="button-block">ログイン</button>
    </form>
</div>

<?php require __DIR__ . '/../includes/layout/footer.php'; ?>