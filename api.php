<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

// Restrict CORS to trusted origins (production domain + local dev)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = [
    'https://warungkopiluhur.xyz',
    'https://www.warungkopiluhur.xyz',
    'http://warungkopiluhur.xyz',
    'http://localhost',
    'http://127.0.0.1',
];
$originAllowed = false;
if ($origin !== '') {
    foreach ($allowedOrigins as $ao) {
        if ($origin === $ao || str_starts_with($origin, $ao . ':')) {
            $originAllowed = true;
            break;
        }
    }
    if ($originAllowed) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Credentials: true');
    }
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-WKL-Token, X-CSRF-Token');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$dataDir = __DIR__ . '/wkl_data';
if (!is_dir($dataDir)) {
    @mkdir($dataDir, 0755, true);
}
$htaccess = $dataDir . '/.htaccess';
if (!file_exists($htaccess)) {
    @file_put_contents($htaccess, "Require all denied\nDeny from all\n");
}

// Server secret for HMAC tokens
$secretFile = $dataDir . '/.secret.key';
if (!file_exists($secretFile)) {
    $rand = bin2hex(random_bytes(32));
    @file_put_contents($secretFile, $rand, LOCK_EX);
    @chmod($secretFile, 0600);
}
$serverSecret = trim((string)@file_get_contents($secretFile));
if ($serverSecret === '') {
    $serverSecret = hash('sha256', __DIR__ . '|wkl_fallback_secret');
}

// Start PHP Session securely
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 86400 * 7,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    @session_start();
}

$allowedKeys = [
    'users',
    'deletedDefaultUsers',
    'promos',
    'orders',
    'openTabs',
    'pendingQris',
    'attendance',
    'tables',
    'products',
    'expenses',
    'customers',
    'categories',
    'categoryLabels',
    'materials',
    'packaging',
    'hppTemplates',
    'ingredients'
];

$publicKeys = ['products', 'categories', 'categoryLabels', 'promos', 'tables'];

// ==========================================
// STORAGE ENGINE (SQLite PDO + JSON Migration)
// ==========================================
$useSqlite = class_exists('PDO') && in_array('sqlite', PDO::getAvailableDrivers(), true);
$pdo = null;

if ($useSqlite) {
    try {
        $dbPath = $dataDir . '/wkl_pos.sqlite';
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        $pdo->exec('CREATE TABLE IF NOT EXISTS collections (
            key TEXT PRIMARY KEY,
            data TEXT NOT NULL,
            version INTEGER NOT NULL DEFAULT 1,
            updated_at TEXT NOT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS orders (
            id TEXT PRIMARY KEY,
            number TEXT,
            created_at TEXT,
            method TEXT,
            total INTEGER DEFAULT 0,
            payload TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_id TEXT,
            actor_name TEXT,
            actor_role TEXT,
            action TEXT NOT NULL,
            target TEXT,
            detail TEXT,
            ip TEXT,
            created_at TEXT NOT NULL
        )');

        // Auto-migrate existing JSON files into SQLite once if collections table is empty
        $cnt = (int)$pdo->query('SELECT COUNT(*) FROM collections')->fetchColumn();
        if ($cnt === 0) {
            $now = date('c');
            $stmtCol = $pdo->prepare('INSERT OR IGNORE INTO collections (key, data, version, updated_at) VALUES (?, ?, 1, ?)');
            $stmtOrd = $pdo->prepare('INSERT OR IGNORE INTO orders (id, number, created_at, method, total, payload, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $pdo->beginTransaction();
            foreach ($allowedKeys as $k) {
                $jsonFile = $dataDir . '/' . $k . '.json';
                if (file_exists($jsonFile)) {
                    $raw = @file_get_contents($jsonFile);
                    $decoded = json_decode((string)$raw, true);
                    if ($decoded !== null) {
                        if ($k === 'orders' && is_array($decoded)) {
                            foreach ($decoded as $ord) {
                                if (is_array($ord) && isset($ord['id'])) {
                                    $stmtOrd->execute([
                                        (string)$ord['id'],
                                        (string)($ord['number'] ?? ''),
                                        (string)($ord['createdAt'] ?? $now),
                                        (string)($ord['method'] ?? 'CASH'),
                                        (int)($ord['total'] ?? 0),
                                        json_encode($ord, JSON_UNESCAPED_UNICODE),
                                        $now,
                                    ]);
                                }
                            }
                            $stmtCol->execute(['orders', '[]', $now]);
                        } else {
                            if ($k === 'users' && is_array($decoded)) {
                                $decoded = hashUsersList($decoded);
                            }
                            $stmtCol->execute([$k, json_encode($decoded, JSON_UNESCAPED_UNICODE), $now]);
                        }
                    }
                }
            }
            $pdo->commit();
        }
    } catch (Throwable $e) {
        $useSqlite = false;
        $pdo = null;
    }
}

function hashUsersList(array $users): array {
    foreach ($users as &$u) {
        if (!is_array($u)) continue;
        if (!empty($u['password']) && !str_starts_with((string)$u['password'], '$2y$') && !str_starts_with((string)$u['password'], '$argon2')) {
            $u['passwordHash'] = password_hash((string)$u['password'], PASSWORD_DEFAULT);
            unset($u['password']);
        } elseif (!empty($u['password']) && (str_starts_with((string)$u['password'], '$2y$') || str_starts_with((string)$u['password'], '$argon2'))) {
            $u['passwordHash'] = (string)$u['password'];
            unset($u['password']);
        }
        if (!empty($u['pin']) && !str_starts_with((string)$u['pin'], '$2y$') && !str_starts_with((string)$u['pin'], '$argon2')) {
            $u['pinHash'] = password_hash((string)$u['pin'], PASSWORD_DEFAULT);
            unset($u['pin']);
        } elseif (!empty($u['pin']) && (str_starts_with((string)$u['pin'], '$2y$') || str_starts_with((string)$u['pin'], '$argon2'))) {
            $u['pinHash'] = (string)$u['pin'];
            unset($u['pin']);
        }
    }
    return $users;
}

function sanitizeUser(array $u): array {
    unset($u['password'], $u['pin'], $u['passwordHash'], $u['pinHash']);
    return $u;
}

function dbGetCollection(string $key): array {
    global $useSqlite, $pdo, $dataDir;
    if ($useSqlite && $pdo) {
        if ($key === 'orders') {
            $rows = $pdo->query('SELECT payload FROM orders ORDER BY created_at ASC')->fetchAll();
            $out = [];
            foreach ($rows as $r) {
                $dec = json_decode($r['payload'], true);
                if (is_array($dec)) $out[] = $dec;
            }
            $ver = (int)$pdo->query("SELECT version FROM collections WHERE key='orders'")->fetchColumn();
            return ['data' => $out, 'version' => max(1, $ver)];
        }
        $stmt = $pdo->prepare('SELECT data, version FROM collections WHERE key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if (!$row) return ['data' => null, 'version' => 0];
        return ['data' => json_decode($row['data'], true), 'version' => (int)$row['version']];
    }
    $file = $dataDir . '/' . $key . '.json';
    if (!file_exists($file)) return ['data' => null, 'version' => 0];
    $raw = @file_get_contents($file);
    $dec = json_decode((string)$raw, true);
    return ['data' => $dec, 'version' => (int)@filemtime($file)];
}

function dbSaveCollection(string $key, $data): int {
    global $useSqlite, $pdo, $dataDir;
    $now = date('c');
    if ($key === 'users' && is_array($data)) {
        $data = hashUsersList($data);
    }
    if ($useSqlite && $pdo) {
        if ($key === 'orders' && is_array($data)) {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('INSERT INTO orders (id, number, created_at, method, total, payload, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT(id) DO UPDATE SET
                    number=excluded.number,
                    created_at=excluded.created_at,
                    method=excluded.method,
                    total=excluded.total,
                    payload=excluded.payload,
                    updated_at=excluded.updated_at');
            foreach ($data as $ord) {
                if (!is_array($ord) || empty($ord['id'])) continue;
                $stmt->execute([
                    (string)$ord['id'],
                    (string)($ord['number'] ?? ''),
                    (string)($ord['createdAt'] ?? $now),
                    (string)($ord['method'] ?? 'CASH'),
                    (int)($ord['total'] ?? 0),
                    json_encode($ord, JSON_UNESCAPED_UNICODE),
                    $now,
                ]);
            }
            $pdo->prepare("INSERT INTO collections (key, data, version, updated_at) VALUES ('orders', '[]', 1, ?)
                ON CONFLICT(key) DO UPDATE SET version = version + 1, updated_at = excluded.updated_at")
                ->execute([$now]);
            $pdo->commit();
            return (int)$pdo->query("SELECT version FROM collections WHERE key='orders'")->fetchColumn();
        }
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE);
        $stmt = $pdo->prepare('INSERT INTO collections (key, data, version, updated_at) VALUES (?, ?, 1, ?)
            ON CONFLICT(key) DO UPDATE SET data = excluded.data, version = version + 1, updated_at = excluded.updated_at');
        $stmt->execute([$key, $encoded, $now]);
        $vStmt = $pdo->prepare('SELECT version FROM collections WHERE key = ?');
        $vStmt->execute([$key]);
        return (int)$vStmt->fetchColumn();
    }

    // JSON fallback with flock
    $file = $dataDir . '/' . $key . '.json';
    if ($key === 'orders' && is_array($data) && file_exists($file)) {
        $existing = json_decode((string)@file_get_contents($file), true);
        if (is_array($existing)) {
            $map = [];
            foreach ($existing as $o) if (is_array($o) && isset($o['id'])) $map[(string)$o['id']] = $o;
            foreach ($data as $o) if (is_array($o) && isset($o['id'])) $map[(string)$o['id']] = $o;
            $data = array_values($map);
            usort($data, fn($a, $b) => strcmp((string)($a['createdAt'] ?? ''), (string)($b['createdAt'] ?? '')));
        }
    }
    $tmp = $file . '.tmp.' . uniqid('', true);
    @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    @rename($tmp, $file);
    return time();
}

function recordAudit(?array $actor, string $action, string $target = '', string $detail = ''): void {
    global $useSqlite, $pdo, $dataDir;
    $now = date('c');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $aId = (string)($actor['id'] ?? 'system');
    $aName = (string)($actor['name'] ?? 'System');
    $aRole = (string)($actor['role'] ?? 'PUBLIC');
    if ($useSqlite && $pdo) {
        try {
            $stmt = $pdo->prepare('INSERT INTO audit_log (actor_id, actor_name, actor_role, action, target, detail, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$aId, $aName, $aRole, $action, $target, $detail, $ip, $now]);
        } catch (Throwable $e) {}
        return;
    }
    $logFile = $dataDir . '/audit_log.jsonl';
    @file_put_contents($logFile, json_encode([
        'actor_id' => $aId, 'actor_name' => $aName, 'actor_role' => $aRole,
        'action' => $action, 'target' => $target, 'detail' => $detail, 'ip' => $ip, 'created_at' => $now
    ], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

// ==========================================
// AUTHENTICATION & TOKEN HELPERS
// ==========================================
function signAuthToken(array $user): string {
    global $serverSecret;
    $payload = base64_encode(json_encode([
        'id' => $user['id'] ?? '',
        'role' => $user['role'] ?? 'CASHIER',
        'roles' => $user['roles'] ?? [$user['role'] ?? 'CASHIER'],
        'name' => $user['name'] ?? '',
        'exp' => time() + 86400 * 7,
    ]));
    $sig = hash_hmac('sha256', $payload, $serverSecret);
    return $payload . '.' . $sig;
}

function verifyAuthToken(string $token): ?array {
    global $serverSecret;
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) return null;
    [$payload, $sig] = $parts;
    $expected = hash_hmac('sha256', $payload, $serverSecret);
    if (!hash_equals($expected, $sig)) return null;
    $data = json_decode((string)base64_decode($payload), true);
    if (!is_array($data) || ($data['exp'] ?? 0) < time()) return null;
    return $data;
}

function getAuthenticatedUser(): ?array {
    if (!empty($_SESSION['wkl_user']) && is_array($_SESSION['wkl_user'])) {
        return $_SESSION['wkl_user'];
    }
    $hdr = $_SERVER['HTTP_X_WKL_TOKEN'] ?? '';
    if ($hdr !== '') {
        $tok = verifyAuthToken($hdr);
        if ($tok) return $tok;
    }
    return null;
}

function getUserRoles(array $user): array {
    $roles = [];
    if (!empty($user['roles']) && is_array($user['roles'])) {
        $roles = $user['roles'];
    } elseif (!empty($user['role'])) {
        $roles = array_map('trim', explode(',', (string)$user['role']));
    }
    return array_values(array_unique(array_filter($roles)));
}

function userHasAnyRole(array $user, array $allowed): bool {
    $roles = getUserRoles($user);
    return count(array_intersect($roles, $allowed)) > 0;
}

function requireAuth(): array {
    $u = getAuthenticatedUser();
    if (!$u) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized: Silakan login terlebih dahulu']);
        exit;
    }
    return $u;
}

function getSeedUsers(): array {
    return hashUsersList([
        ['id' => 'usr-super-1', 'name' => 'Reza Pratama Putra', 'username' => 'reza', 'email' => 'reza.pratama.putra@gmail.com', 'password' => 'Luhur2026', 'role' => 'SUPERADMIN', 'pin' => '9999', 'createdAt' => '2026-11-01', 'isProtected' => true],
        ['id' => 'usr-super-2', 'name' => 'Kopi Luhur Admin', 'username' => 'admin', 'email' => 'Kopiluhur@gmail.com', 'password' => 'Luhur2026', 'role' => 'SUPERADMIN', 'pin' => '9998', 'createdAt' => '2026-11-01', 'isProtected' => true],
        ['id' => 'usr-cashier-1', 'name' => 'Siti Rahma (Kasir)', 'username' => 'kasir', 'email' => 'kasir@kopiluhur.id', 'password' => 'Kasir123', 'role' => 'CASHIER', 'pin' => '1234', 'createdAt' => '2026-11-05', 'isProtected' => false],
        ['id' => 'usr-barista-1', 'name' => 'Budi Santoso (Barista)', 'username' => 'barista', 'email' => 'barista@kopiluhur.id', 'password' => 'Barista123', 'role' => 'BARISTA', 'pin' => '2345', 'createdAt' => '2026-11-05', 'isProtected' => false],
        ['id' => 'usr-kitchen-1', 'name' => 'Agus Pratama (Kitchen)', 'username' => 'kitchen', 'email' => 'kitchen@kopiluhur.id', 'password' => 'Kitchen123', 'role' => 'KITCHEN', 'pin' => '3456', 'createdAt' => '2026-11-08', 'isProtected' => false],
        ['id' => 'usr-mgr-1', 'name' => 'Dewi Lestari (Supervisor)', 'username' => 'manager', 'email' => 'manager@kopiluhur.id', 'password' => 'Manager123', 'role' => 'MANAGER', 'pin' => '8888', 'createdAt' => '2026-11-03', 'isProtected' => false],
        ['id' => 'usr-kasir-barista-1', 'name' => 'Raka Pratama (Kasir & Barista)', 'username' => 'kasirbarista', 'email' => 'kasirbarista@kopiluhur.id', 'password' => 'Luhur123', 'role' => 'CASHIER', 'roles' => ['CASHIER', 'BARISTA'], 'pin' => '4567', 'createdAt' => '2026-11-20', 'isProtected' => false],
        ['id' => 'usr-owner-1', 'name' => 'Owner Warung Kopi Luhur', 'username' => 'owner', 'email' => 'owner@kopiluhur.id', 'password' => 'Owner123', 'role' => 'OWNER', 'pin' => '7777', 'createdAt' => '2026-11-20', 'isProtected' => false],
    ]);
}

function loadUsersWithFallback(): array {
    $res = dbGetCollection('users');
    $users = $res['data'];
    if (!is_array($users) || count($users) === 0) {
        $users = getSeedUsers();
        dbSaveCollection('users', $users);
    }
    return $users;
}

// ==========================================
// ROUTER
// ==========================================
$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($action === 'ping') {
    echo json_encode(['ok' => true, 'serverTime' => date('c'), 'engine' => $useSqlite ? 'sqlite' : 'json']);
    exit;
}

// 1. Public Catalog for Self-Order Meja (?meja=XX)
if ($action === 'public_catalog') {
    $data = [];
    foreach ($publicKeys as $pk) {
        $col = dbGetCollection($pk);
        if ($col['data'] !== null) $data[$pk] = $col['data'];
    }
    echo json_encode(['ok' => true, 'data' => $data, 'serverTime' => date('c')]);
    exit;
}

// 2. Public Self-Order Submit (Server-side price validation!)
if ($action === 'self_order_submit' && $method === 'POST') {
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload) || empty($payload['items']) || !is_array($payload['items'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Item pesanan kosong']);
        exit;
    }

    $productsCol = dbGetCollection('products');
    $products = is_array($productsCol['data']) ? $productsCol['data'] : [];
    $prodMap = [];
    foreach ($products as $p) {
        if (is_array($p) && isset($p['id'])) $prodMap[(string)$p['id']] = $p;
    }

    $verifiedItems = [];
    $rawSubtotal = 0;
    $totalCogs = 0;
    $revDrinks = 0;
    $revFoods = 0;
    $cogsDrinks = 0;
    $cogsFoods = 0;

    foreach ($payload['items'] as $it) {
        if (!is_array($it) || empty($it['id'])) continue;
        $pid = (string)$it['id'];
        $qty = max(1, min(99, (int)($it['qty'] ?? 1)));
        $serverProd = $prodMap[$pid] ?? null;

        // If server catalog has products, enforce server basePrice + valid modifier surcharges
        $unitPrice = $serverProd ? (int)($serverProd['price'] ?? 0) : max(0, (int)($it['unitPrice'] ?? 0));
        $cogs = $serverProd ? (int)($serverProd['cogs'] ?? 0) : max(0, (int)($it['cogs'] ?? 0));
        $name = $serverProd ? (string)$serverProd['name'] : substr((string)($it['name'] ?? 'Item'), 0, 80);
        $type = $serverProd ? (string)($serverProd['type'] ?? 'drink') : (string)($it['type'] ?? 'drink');
        $station = $serverProd ? (string)($serverProd['station'] ?? 'BARISTA') : (string)($it['station'] ?? 'BARISTA');

        // Re-apply known modifier surcharges safely if sent
        $mods = is_array($it['mods'] ?? null) ? $it['mods'] : [];
        if (($mods['shot'] ?? '') === 'DOUBLE') $unitPrice += 4000;
        if (($mods['milk'] ?? '') === 'OAT') $unitPrice += 5000;
        if (($mods['kuah'] ?? '') === 'LAKSA') $unitPrice += 5000;
        if (($mods['kuah'] ?? '') === 'TOMYAM') $unitPrice += 6000;

        $lineTotal = $unitPrice * $qty;
        $lineCogs = $cogs * $qty;
        $rawSubtotal += $lineTotal;
        $totalCogs += $lineCogs;
        if ($type === 'drink') {
            $revDrinks += $lineTotal;
            $cogsDrinks += $lineCogs;
        } else {
            $revFoods += $lineTotal;
            $cogsFoods += $lineCogs;
        }

        $verifiedItems[] = [
            'id' => $pid,
            'name' => $name,
            'cat' => $serverProd['cat'] ?? ($it['cat'] ?? ''),
            'type' => $type,
            'station' => $station,
            'unitPrice' => $unitPrice,
            'cogs' => $cogs,
            'qty' => $qty,
            'mods' => $mods,
            'kdsStatus' => 'QUEUED',
        ];
    }

    if (count($verifiedItems) === 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Item tidak valid']);
        exit;
    }

    $tableNum = preg_replace('/[^a-zA-Z0-9\- ]/', '', substr((string)($payload['table'] ?? '01'), 0, 20));
    $custName = substr(strip_tags((string)($payload['customerName'] ?? ('Tamu Meja ' . $tableNum))), 0, 60);
    $custPhone = preg_replace('/[^0-9+]/', '', substr((string)($payload['customerPhone'] ?? ''), 0, 20));
    $serviceFee = 1000;

    $pendingCol = dbGetCollection('pendingQris');
    $pending = is_array($pendingCol['data']) ? $pendingCol['data'] : [];
    $orderNum = 'SO-' . str_pad((string)(count($pending) + 1), 3, '0', STR_PAD_LEFT);
    $newOrder = [
        'id' => 'ord-so-' . round(microtime(true) * 1000),
        'number' => $orderNum,
        'type' => 'DINE_IN',
        'table' => 'Meja ' . $tableNum,
        'customer' => $custName . ' (Self-Order Meja)',
        'customerPhone' => $custPhone,
        'items' => $verifiedItems,
        'rawSubtotal' => $rawSubtotal,
        'discount' => 0,
        'discountType' => 'Tanpa Diskon',
        'serviceFee' => $serviceFee,
        'platformFee' => 0,
        'ppn' => 0,
        'total' => $rawSubtotal + $serviceFee,
        'cogs' => $totalCogs,
        'revMinuman' => $revDrinks,
        'revMakanan' => $revFoods,
        'cogsMinuman' => $cogsDrinks,
        'cogsMakanan' => $cogsFoods,
        'method' => 'QRIS',
        'source' => 'SELF_ORDER',
        'status' => 'PENDING_QRIS',
        'createdAt' => date('c'),
    ];
    $pending[] = $newOrder;
    dbSaveCollection('pendingQris', $pending);
    recordAudit(null, 'SELF_ORDER_SUBMIT', $newOrder['id'], 'Meja ' . $tableNum . ' Total: ' . $newOrder['total']);

    echo json_encode(['ok' => true, 'order' => $newOrder]);
    exit;
}

// 3. Staff Login (Password or PIN)
if ($action === 'login' && $method === 'POST') {
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid JSON']);
        exit;
    }

    $users = loadUsersWithFallback();
    $matched = null;

    if (!empty($payload['pin'])) {
        $pin = trim((string)$payload['pin']);
        foreach ($users as $u) {
            $hash = $u['pinHash'] ?? '';
            $plain = $u['pin'] ?? '';
            if (($hash !== '' && password_verify($pin, $hash)) || ($plain !== '' && hash_equals((string)$plain, $pin))) {
                $matched = $u;
                break;
            }
        }
    } else {
        $idLower = strtolower(trim((string)($payload['identifier'] ?? '')));
        $pass = (string)($payload['password'] ?? '');
        if ($idLower !== '' && $pass !== '') {
            foreach ($users as $u) {
                $uname = strtolower((string)($u['username'] ?? ''));
                $uemail = strtolower((string)($u['email'] ?? ''));
                $name = strtolower((string)($u['name'] ?? ''));
                if ($uname === $idLower || $uemail === $idLower || $name === $idLower) {
                    $hash = $u['passwordHash'] ?? '';
                    $plain = $u['password'] ?? '';
                    if (($hash !== '' && password_verify($pass, $hash)) || ($plain !== '' && hash_equals((string)$plain, $pass))) {
                        $matched = $u;
                        break;
                    }
                }
            }
        }
    }

    if (!$matched) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Username/Email, Password, atau PIN salah!']);
        exit;
    }

    $clean = sanitizeUser($matched);
    $_SESSION['wkl_user'] = $clean;
    if (empty($_SESSION['wkl_csrf'])) {
        $_SESSION['wkl_csrf'] = bin2hex(random_bytes(16));
    }
    $token = signAuthToken($clean);
    recordAudit($clean, 'LOGIN', $clean['id'] ?? '', 'Login berhasil');

    echo json_encode([
        'ok' => true,
        'user' => $clean,
        'token' => $token,
        'csrfToken' => $_SESSION['wkl_csrf'],
    ]);
    exit;
}

if ($action === 'me') {
    $u = getAuthenticatedUser();
    if (!$u) {
        echo json_encode(['ok' => false, 'authenticated' => false]);
        exit;
    }
    echo json_encode([
        'ok' => true,
        'authenticated' => true,
        'user' => sanitizeUser($u),
        'csrfToken' => $_SESSION['wkl_csrf'] ?? '',
    ]);
    exit;
}

if ($action === 'logout') {
    $u = getAuthenticatedUser();
    if ($u) recordAudit($u, 'LOGOUT', $u['id'] ?? '', 'Logout');
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    @session_destroy();
    echo json_encode(['ok' => true]);
    exit;
}

// ==========================================
// AUTHENTICATED ENDPOINTS
// ==========================================
if ($action === 'load_all' || $action === 'sync') {
    $user = requireAuth();
    $isSuperadmin = userHasAnyRole($user, ['SUPERADMIN']);
    $isManagerUp = userHasAnyRole($user, ['SUPERADMIN', 'OWNER', 'MANAGER']);
    $clientVersions = [];
    if ($action === 'sync' && !empty($_GET['versions'])) {
        $decV = json_decode((string)$_GET['versions'], true);
        if (is_array($decV)) $clientVersions = $decV;
    }

    $result = [];
    $versions = [];
    foreach ($allowedKeys as $k) {
        if (($k === 'users' || $k === 'deletedDefaultUsers') && !$isSuperadmin) {
            continue;
        }
        if ($k === 'expenses' && !$isManagerUp && !userHasAnyRole($user, ['CASHIER'])) {
            continue;
        }
        $col = dbGetCollection($k);
        $versions[$k] = $col['version'];
        if ($action === 'sync' && isset($clientVersions[$k]) && (int)$clientVersions[$k] === (int)$col['version']) {
            continue; // Unchanged, skip sending payload!
        }
        if ($col['data'] !== null) {
            if ($k === 'users' && is_array($col['data'])) {
                $result[$k] = array_map('sanitizeUser', $col['data']);
            } else {
                $result[$k] = $col['data'];
            }
        }
    }

    echo json_encode([
        'ok' => true,
        'data' => $result,
        'versions' => $versions,
        'serverTime' => date('c'),
    ]);
    exit;
}

if ($action === 'save' && $method === 'POST') {
    $user = requireAuth();
    $key = $_GET['key'] ?? '';
    if (!in_array($key, $allowedKeys, true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid collection key']);
        exit;
    }

    // RBAC Enforcement per collection
    if (in_array($key, ['users', 'deletedDefaultUsers'], true) && !userHasAnyRole($user, ['SUPERADMIN'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Forbidden: Hanya Superadmin']);
        exit;
    }
    if (in_array($key, ['products', 'materials', 'packaging', 'hppTemplates', 'categories', 'categoryLabels', 'promos'], true)
        && !userHasAnyRole($user, ['SUPERADMIN', 'OWNER', 'MANAGER'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Forbidden: Membutuhkan akses Supervisor/Owner/Superadmin']);
        exit;
    }

    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload) || !array_key_exists('data', $payload)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Missing data payload']);
        exit;
    }

    $dataToSave = $payload['data'];

    // Preserve existing password/pin hashes when Superadmin updates user metadata
    if ($key === 'users' && is_array($dataToSave)) {
        $existingCol = dbGetCollection('users');
        $existingUsers = is_array($existingCol['data']) ? $existingCol['data'] : [];
        $existingById = [];
        foreach ($existingUsers as $eu) {
            if (is_array($eu) && !empty($eu['id'])) $existingById[(string)$eu['id']] = $eu;
        }
        foreach ($dataToSave as &$nu) {
            if (!is_array($nu) || empty($nu['id'])) continue;
            $old = $existingById[(string)$nu['id']] ?? null;
            if ($old) {
                if (empty($nu['password']) && empty($nu['passwordHash']) && !empty($old['passwordHash'])) {
                    $nu['passwordHash'] = $old['passwordHash'];
                }
                if (empty($nu['pin']) && empty($nu['pinHash']) && !empty($old['pinHash'])) {
                    $nu['pinHash'] = $old['pinHash'];
                }
            }
        }
        unset($nu);
    }

    // Prevent non-Superadmin from deleting/cancelling existing expenses
    if ($key === 'expenses' && is_array($dataToSave) && !userHasAnyRole($user, ['SUPERADMIN'])) {
        $existingExpCol = dbGetCollection('expenses');
        $existingExp = is_array($existingExpCol['data']) ? $existingExpCol['data'] : [];
        $newIds = [];
        foreach ($dataToSave as $e) {
            if (is_array($e) && isset($e['id'])) $newIds[(string)$e['id']] = $e;
        }
        foreach ($existingExp as $oldE) {
            if (!is_array($oldE) || empty($oldE['id'])) continue;
            $eid = (string)$oldE['id'];
            if (!isset($newIds[$eid])) {
                // Re-append deleted expense if non-superadmin tried to drop it
                $dataToSave[] = $oldE;
            }
        }
    }

    $ver = dbSaveCollection($key, $dataToSave);

    if (in_array($key, ['users', 'expenses', 'products', 'materials', 'openTabs'], true)) {
        $count = is_array($dataToSave) ? count($dataToSave) : 1;
        recordAudit($user, 'SAVE_' . strtoupper($key), $key, "Saved $count items (v$ver)");
    }

    echo json_encode(['ok' => true, 'key' => $key, 'version' => $ver, 'updatedAt' => date('c')]);
    exit;
}

// Atomic ingredient stock deduction endpoint
if ($action === 'adjust_stock' && $method === 'POST') {
    $user = requireAuth();
    $payload = json_decode((string)file_get_contents('php://input'), true);
    $deltas = is_array($payload['deltas'] ?? null) ? $payload['deltas'] : [];
    $col = dbGetCollection('ingredients');
    $ings = is_array($col['data']) ? $col['data'] : [];
    foreach ($ings as &$ing) {
        if (!is_array($ing) || empty($ing['id'])) continue;
        $id = (string)$ing['id'];
        if (isset($deltas[$id])) {
            $ing['stock'] = max(0, (float)($ing['stock'] ?? 0) + (float)$deltas[$id]);
        }
    }
    unset($ing);
    $ver = dbSaveCollection('ingredients', $ings);
    recordAudit($user, 'ADJUST_STOCK', 'ingredients', json_encode($deltas));
    echo json_encode(['ok' => true, 'version' => $ver, 'ingredients' => $ings]);
    exit;
}

// Audit Log endpoint
if ($action === 'audit_log') {
    $user = requireAuth();
    if ($method === 'POST') {
        $payload = json_decode((string)file_get_contents('php://input'), true);
        if (is_array($payload) && !empty($payload['action'])) {
            recordAudit(
                $user,
                substr((string)$payload['action'], 0, 64),
                substr((string)($payload['target'] ?? ''), 0, 128),
                substr((string)($payload['detail'] ?? ''), 0, 500)
            );
        }
        echo json_encode(['ok' => true]);
        exit;
    }
    if (!userHasAnyRole($user, ['SUPERADMIN', 'OWNER'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Forbidden']);
        exit;
    }
    $logs = [];
    if ($useSqlite && $pdo) {
        $logs = $pdo->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 200')->fetchAll();
    } elseif (file_exists($dataDir . '/audit_log.jsonl')) {
        $lines = @file($dataDir . '/audit_log.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach (array_reverse(array_slice($lines, -200)) as $line) {
            $d = json_decode($line, true);
            if ($d) $logs[] = $d;
        }
    }
    echo json_encode(['ok' => true, 'logs' => $logs]);
    exit;
}

http_response_code(404);
echo json_encode(['ok' => false, 'error' => 'Unknown action']);
