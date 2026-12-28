<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/database.php';

$username = getenv('ADMIN_USER') ?: 'admin';
$password = getenv('ADMIN_PASSWORD');
$hash = getenv('ADMIN_PASSWORD_HASH') ?: '';

if ($password !== false && $password !== '') {
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new InvalidArgumentException('ADMIN_PASSWORD debe tener entre 12 y 72 bytes.');
    }
    $hash = password_hash($password, PASSWORD_DEFAULT);
}

$db = connectDatabase();
if (!$db->query("SHOW COLUMNS FROM users LIKE 'deleted_at'")->fetch()) {
    $db->exec('ALTER TABLE users ADD deleted_at DATETIME');
}
if (!$db->query("SHOW COLUMNS FROM users LIKE 'auth_revision'")->fetch()) {
    $db->exec('ALTER TABLE users ADD auth_revision INT UNSIGNED NOT NULL DEFAULT 1');
}
foreach (explode(';', file_get_contents(__DIR__ . '/settings-schema.sql')) as $statement) {
    if (trim($statement) !== '') $db->exec($statement);
}
if (!$db->query("SHOW COLUMNS FROM animal_species LIKE 'removed'")->fetch()) {
    $db->exec('ALTER TABLE animal_species ADD removed BOOLEAN NOT NULL DEFAULT FALSE');
}
if (!$db->query("SHOW COLUMNS FROM lots LIKE 'fixed_purchase_total'")->fetch()) {
    $db->exec('ALTER TABLE lots ADD fixed_purchase_total DECIMAL(19,2)');
}
if ($db->query("SHOW COLUMNS FROM contributions LIKE 'amount'")->fetch()['Type'] === 'decimal(14,2)') {
    $db->exec('ALTER TABLE contributions MODIFY amount DECIMAL(19,2) NOT NULL');
}
if (!$db->query("SHOW INDEX FROM lot_partner_funding WHERE Key_name='PRIMARY' AND Column_name='contribution_id'")->fetch()) {
    $db->exec('ALTER TABLE lot_partner_funding DROP PRIMARY KEY, ADD PRIMARY KEY (lot_id, contribution_id)');
}
if (!$db->query("SHOW COLUMNS FROM weighted_sales LIKE 'status'")->fetch()) {
    $db->exec("ALTER TABLE weighted_sales ADD status ENUM('pending','delivered','paid') NOT NULL DEFAULT 'pending'");
}
if (!$db->query("SHOW COLUMNS FROM weighted_sales LIKE 'seller_id'")->fetch()) {
    $db->exec('ALTER TABLE weighted_sales ADD seller_id INT UNSIGNED, ADD FOREIGN KEY (seller_id) REFERENCES users(id)');
}
if (!$db->query("SHOW COLUMNS FROM weighted_sales LIKE 'deleted'")->fetch()) {
    $db->exec('ALTER TABLE weighted_sales ADD deleted BOOLEAN NOT NULL DEFAULT FALSE');
}
if (!$db->query("SHOW COLUMNS FROM sale_reservations LIKE 'estimated_weight_kg'")->fetch()) {
    $db->exec('ALTER TABLE sale_reservations ADD estimated_weight_kg DECIMAL(11,3)');
}
if (!$db->query("SHOW COLUMNS FROM cash_movements LIKE 'actor'")->fetch()) {
    $db->exec('ALTER TABLE cash_movements ADD actor VARCHAR(60)');
}
if (!$db->query("SHOW COLUMNS FROM cash_movements LIKE 'spender'")->fetch()) {
    $db->exec('ALTER TABLE cash_movements ADD spender VARCHAR(60)');
}
if (!$db->query("SHOW COLUMNS FROM partner_expenses LIKE 'spender'")->fetch()) {
    $db->exec('ALTER TABLE partner_expenses ADD spender VARCHAR(60)');
}
if (!str_contains($db->query("SHOW COLUMNS FROM cash_movements LIKE 'kind'")->fetch()['Type'], "'adjustment'")) {
    $db->exec("ALTER TABLE cash_movements MODIFY kind ENUM('animal','feed','expense','sale','contribution','transfer','raffle','adjustment') NOT NULL");
}
if (!$db->query('SELECT id FROM animal_species LIMIT 1')->fetchColumn()) {
    $db->exec("INSERT IGNORE INTO animal_species (name) VALUES
        ('Vacas'),('Ovejas'),('Cabras'),('Cerdos'),('Gallinas'),('Patos'),('Conejos'),('Caballos')");
}
$db->exec("INSERT IGNORE INTO animal_species (name) SELECT DISTINCT species FROM lots WHERE species <> ''");

if (!$db->query('SELECT id FROM users WHERE is_admin=1 AND deleted_at IS NULL LIMIT 1')->fetchColumn()) {
    if (!password_get_info($hash)['algo']) {
        throw new RuntimeException('Configurá ADMIN_PASSWORD o ADMIN_PASSWORD_HASH para crear el primer administrador.');
    }
    $seed = $db->prepare('INSERT INTO users (username,password_hash,is_admin) VALUES (?,?,1)');
    $seed->execute([$username, $hash]);
}
