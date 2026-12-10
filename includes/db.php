<?php
// DBに接続し、PDOオブジェクトを返す
// 使い方：require_once __DIR__ . '/../includes/db.php'; のあと getDb() を呼ぶ

function getDb(): PDO
{
    static $pdo = null;      // 1回のリクエスト中は同じ接続を使い回す
    if ($pdo !== null) {
        return $pdo;
    }

    // 環境変数 DB_HOST があれば（本番）環境変数から、なければ（開発）config/database.php から読む
    if (getenv('DB_HOST') !== false) {
        $config = [
            'host'     => getenv('DB_HOST'),
            'port'     => getenv('DB_PORT') ?: '3306',
            'socket'   => '',
            'dbname'   => getenv('DB_NAME'),
            'user'     => getenv('DB_USER'),
            'password' => getenv('DB_PASSWORD'),
            'charset'  => 'utf8mb4',
        ];
    } else {
        $config = require __DIR__ . '/../config/database.php';
    }

    // ソケットの指定があればソケットで、なければホスト名で接続する
    if (!empty($config['socket'])) {
        $dsn = sprintf(
            'mysql:unix_socket=%s;dbname=%s;charset=%s',
            $config['socket'],
            $config['dbname'],
            $config['charset']
        );
    } else {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $config['host'],
            $config['port'] ?? '3306',   // 開発の設定に port がなければ 3306
            $config['dbname'],
            $config['charset']
        );
    }

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // エラー時に例外を投げる
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // 結果を連想配列で受け取る
        PDO::ATTR_EMULATE_PREPARES   => false,                  // 本物のプリペアドステートメントを使う
    ];

    // 本番（環境変数で接続先を指定したとき）は、必ず通信を暗号化する
    // 証明書の場所は DB_SSL_CA で変えられる。指定がなければ、Debian・Ubuntu 系の標準の場所を使う
    if (getenv('DB_HOST') !== false) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = getenv('DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
    }

    $pdo = new PDO($dsn, $config['user'], $config['password'], $options);

    // 接続したら、DB の初期値に頼らず、このアプリで使う設定を決める
    // - time_zone：日時を日本時間でそろえる
    // - sql_mode：strict モード。長すぎる文字や範囲外の値を、黙って切ったり変えたりせずエラーにする
    //   （DB の初期値で有効なことが多いが、DB を移したときに無効だと、データが黙って変わってしまうため）
    $pdo->exec(
        "SET time_zone = '+09:00',
             sql_mode  = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'"
    );

    return $pdo;
}
