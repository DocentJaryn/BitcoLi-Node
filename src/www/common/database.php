<?php

function unixToSQLdatetime($unixTimestamp) {
    return date("Y-m-d H:i:s", $unixTimestamp);
}

/**
 * Zápis do aplikačního logu. Chyba logování nesmí přerušit platbu.
 * Nevolat uvnitř db_transaction() - deadlock by zůstal skrytý.
 * Nelogovat preimage, klíče ani obsah odpovědí LND.
 */
function addtolog($param1, $param2) {
    try {
        $GLOBALS['DB']->query('INSERT INTO applog (dt, param1, param2) VALUES (now(), ?, ?)',
                [mb_strcut((string) $param1, 0, 500), mb_strcut((string) $param2, 0, 4000)]);
    } catch (Throwable $e) {
        error_log('applog: ' . $e->getMessage());
    }
}

/**
 * Spustí $fn v databázové transakci. Při deadlocku ji celou zopakuje,
 * $fn proto nesmí mít vedlejší účinky mimo databázi.
 */
function db_transaction(callable $fn, int $attempts = 5) {
    $db = $GLOBALS['DB'];
    for ($i = 1; ; $i++) {
        $db->beginTransaction();
        try {
            $result = $fn($db);
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($i >= $attempts || !Database::isRetryable($e)) {
                throw $e;
            }
            usleep(random_int(20000, 100000) * $i);
        }
    }
}

function inc_trn_idx($userIDX) {
    $GLOBALS["DB"]->query("UPDATE users SET last_trn_idx = LAST_INSERT_ID(last_trn_idx + 1) WHERE idx = ?;"
            //" SELECT LAST_INSERT_ID();"
            , [$userIDX]);
    return $GLOBALS["DB"]->getPDO()->query("SELECT LAST_INSERT_ID();")->fetchColumn();
}

function inc_settle_idx($userIDX) {
    $GLOBALS["DB"]->query("UPDATE users SET last_settle_idx = LAST_INSERT_ID(last_settle_idx + 1) WHERE idx = ?;"
            //" SELECT LAST_INSERT_ID();"
            , [$userIDX]);
    return $GLOBALS["DB"]->getPDO()->query("SELECT LAST_INSERT_ID();")->fetchColumn();
}

function loadconfig() {
    $table = $GLOBALS['DB']->query("select id, value from config ;",[]);
    return array_column($table, "value", "id");
    /*$res = array();
    for ($i = 0; $i < count($table); $i++) {
        $res[trim($table[$i]['id'])] = $table[$i]['value'];
    }

    return $res;*/
}

function writeconfig($id, $value) {
    $GLOBALS['DB']->query(
        "INSERT INTO config (id, value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE value = VALUES(value)",
        [$id, $value]
    );

/*    $GLOBALS['DB']->query("UPDATE config set value = ? WHERE id = ? ", [$value, $id]);
    if ($GLOBALS['DB']->affectedRows() < 1) {
        $GLOBALS['DB']->query("INSERT INTO config (id, value) VALUES (?,?) ", [$id, $value]);
    }*/
}


class Database {

    private PDO $pdo;
    private ?PDOStatement $lastStmt = null;

    public function __construct(
            ?string $host = null,
            ?string $dbname = null,
            ?string $user = null,
            ?string $password = null,
            int $port = 3306
    ) {

        $cfg = require __DIR__ . '/config.php';
        if ($host == NULL) {
            $host = $cfg["MYSQL_HOST"];
        }
        if ($dbname == NULL) {
            $dbname = $cfg["MYSQL_DBNAME"];
        }
        if ($user == NULL) {
            $user = $cfg["MYSQL_USER"];
        }
        if ($password == NULL) {
            $password = $cfg["MYSQL_PASSWORD"];
        }
        
        if (($host ?? "") == "") {
          $dsn = "mysql:host=db;dbname={$dbname};charset=utf8mb4";
        } else {
          $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";    
        }
        try {
            $this->pdo = new PDO(
                    $dsn,
                    $user,
                    $password,
                    [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
                    ]
            );
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage());
        }
    }

    // Jednoduchý SELECT / INSERT / UPDATE / DELETE s prepared statement
    public function query(string $sql, array $params = []): array|bool {
        for ($i = 1; ; $i++) {
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute($params);
                $this->lastStmt = $stmt;
                // Vrátí data, pokud SELECT, jinak true
                if (stripos(trim($sql), 'SELECT') === 0) {
                    return $stmt->fetchAll();
                }
                return true;
            } catch (PDOException $e) {
                // Uvnitř transakce musí opakovat volající (db_transaction)
                if (!$this->pdo->inTransaction() && $i < 5 && self::isRetryable($e)) {
                    usleep(random_int(20000, 100000) * $i);
                    continue;
                }
                throw new RuntimeException('Query failed: ' . $e->getMessage(), 0, $e);
            }
        }
    }

    /** Deadlock (1213) nebo vypršení čekání na zámek (1205) */
    public static function isRetryable(Throwable $e): bool {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof PDOException && in_array($e->errorInfo[1] ?? 0, [1213, 1205], true)) {
                return true;
            }
        }
        return false;
    }

    public function inTransaction(): bool {
        return $this->pdo->inTransaction();
    }

    // Vrátí poslední vložené ID
    public function lastInsertId(): string {
        return $this->pdo->lastInsertId();
    }

    // Pro transakce
    public function beginTransaction(): bool {
        return $this->pdo->beginTransaction();
    }

    public function commit(): bool {
        return $this->pdo->commit();
    }

    public function rollBack(): bool {
        return $this->pdo->rollBack();
    }

    public function getPDO(): PDO {
        return $this->pdo;
    }

    public function affectedRows(): int {
        return $this->lastStmt ? $this->lastStmt->rowCount() : 0;
    }
    
}
