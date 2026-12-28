<?php
declare(strict_types=1);

$privateDir = getenv('CAMPO_PRIVATE_DIR') ?: __DIR__;
require $privateDir . '/database.php';
require $privateDir . '/settings.php';
require $privateDir . '/telegram.php';
require $privateDir . '/finance.php';
require $privateDir . '/raffles.php';

date_default_timezone_set('America/Argentina/Buenos_Aires');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
session_name('CAMPOSESSION');
session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Strict',
    'secure' => ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https']);

function respond(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function query(PDO $db, string $sql, array $params = []): PDOStatement {
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function field(string $key, int $max, bool $required = true): string {
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || !preg_match('//u', $value)) {
        throw new DomainException('Hay un campo de texto inválido.');
    }
    $value = trim($value);
    if (($required && $value === '') || preg_match_all('/./us', $value) > $max) {
        throw new DomainException('Completá los campos de texto respetando su longitud máxima.');
    }
    return $value;
}

function amount(string $key, int $decimals, bool $positive = false): string {
    $value = $_POST[$key] ?? '';
    $fraction = $decimals ? '(?:\.\d{1,' . $decimals . '})?' : '';
    if (!is_string($value) || !preg_match('/^\d{1,8}' . $fraction . '$/D', $value) ||
        ($positive && (float)$value <= 0)) {
        throw new DomainException('Revisá las cantidades y los precios ingresados.');
    }
    return $value;
}

function movementDate(bool $allowFuture = false, string $key = 'date'): string {
    $value = field($key, 10);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1000-01-01' || (!$allowFuture && $value > date('Y-m-d'))) {
        throw new DomainException($allowFuture ? 'Ingresá una fecha de entrega válida.' : 'Ingresá una fecha válida hasta el día de hoy.');
    }
    return $value;
}

function saleStatus(bool $required = true): string {
    $status = field('status', 10, $required);
    if ($status === '' && !$required) return 'pending';
    if (!in_array($status, ['pending', 'delivered', 'paid'], true)) {
        throw new DomainException('Elegí un estado de venta válido.');
    }
    return $status;
}

function selectedUser(PDO $db, string $field): array {
    $id = amount($field,0,true);
    $user = query($db,'SELECT id,username FROM users WHERE id=? AND deleted_at IS NULL FOR SHARE',[$id])->fetch();
    if (!$user) throw new DomainException('Seleccioná un usuario válido.');
    return $user;
}

function saleSeller(PDO $db): array {
    return selectedUser($db,'seller_id');
}

function passwordInput(string $key = 'password'): string {
    $password = $_POST[$key] ?? '';
    if (!is_string($password) || str_contains($password, "\0") || strlen($password) > 72) {
        throw new DomainException('La contraseña admite hasta 72 bytes.');
    }
    return $password;
}

function passwordHash(string $password): string {
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new DomainException('Usá una contraseña de 12 a 72 bytes.');
    }
    return password_hash($password, PASSWORD_DEFAULT);
}

function managedPassword(): string {
    $password = passwordInput();
    if (!hash_equals($password, passwordInput('password_confirmation'))) {
        throw new DomainException('Las contraseñas no coinciden.');
    }
    return passwordHash($password);
}

function requestedAdminRole(): int {
    return match (field('role', 10, false)) {
        '', 'operator' => 0,
        'admin' => 1,
        default => throw new DomainException('Elegí un rol válido.'),
    };
}

function currentUser(PDO $db): ?array {
    $session = $_SESSION['user'] ?? null;
    if (!$session || !isset($session['id'], $_SESSION['auth_revision'])) return null;
    $account = query($db, 'SELECT id,username,is_admin,auth_revision FROM users WHERE id=? AND deleted_at IS NULL',
        [$session['id']])->fetch();
    if (!$account || (int)$account['auth_revision'] !== $_SESSION['auth_revision']) return null;
    return ['id'=>(int)$account['id'],'name'=>$account['username'],'admin'=>(bool)$account['is_admin']];
}

function renameUserHistory(PDO $db, string $old, string $new): void {
    foreach (['user_preferences'=>'username','activity_log'=>'actor','cash_movements'=>'actor',
        'partner_expenses'=>'actor'] as $table => $column) {
        query($db, "UPDATE $table SET $column=? WHERE $column=?", [$new,$old]);
    }
    foreach (['cash_movements','partner_expenses'] as $table) {
        query($db, "UPDATE $table SET spender=? WHERE spender=?", [$new,$old]);
    }
}

function photoUpload(): array {
    $photo = $_FILES['photo'] ?? null;
    if (!$photo || $photo['error'] === UPLOAD_ERR_NO_FILE) return [null, null];
    if ($photo['error'] !== UPLOAD_ERR_OK || $photo['size'] > 5 * 1024 * 1024) {
        throw new DomainException('La foto debe pesar hasta 5 MB.');
    }
    $type = (new finfo(FILEINFO_MIME_TYPE))->file($photo['tmp_name']);
    if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        throw new DomainException('Seleccioná una foto JPEG, PNG o WebP.');
    }
    return [file_get_contents($photo['tmp_name']), $type];
}

function snapshot(PDO $db): array {
    $lots = query($db, "SELECT l.id, l.name, l.species, l.details, l.purchased_on, l.quantity,
        l.remaining, l.purchase_price, l.sale_price, l.photo IS NOT NULL AS has_photo,
        COALESCE(f.kg,0) AS feed_kg, COALESCE(f.cost,0) AS feed_cost,
        COALESCE(s.revenue,0) + COALESCE(w.revenue,0) AS revenue,
        p.weight_kg AS purchase_weight_kg, p.price_per_kg AS purchase_price_per_kg, a.actor AS created_by,
        l.fixed_purchase_total, fnd.funding_partners, fnd.funding_partner,
        COALESCE(l.fixed_purchase_total,p.total,l.quantity*l.purchase_price) AS purchase_total
        FROM lots l
        LEFT JOIN (SELECT f.lot_id, MAX(p.name) AS funding_partner,
            JSON_ARRAYAGG(JSON_OBJECT('name',p.name,'amount',CAST(c.amount AS CHAR))) AS funding_partners
            FROM lot_partner_funding f JOIN contributions c ON c.id=f.contribution_id
            JOIN partners p ON p.id=c.partner_id GROUP BY f.lot_id) fnd ON fnd.lot_id=l.id
        LEFT JOIN lot_purchase_weights p ON p.lot_id=l.id
        LEFT JOIN activity_log a ON a.entity='lot' AND a.entity_id=l.id AND a.action='createLot'
        LEFT JOIN (SELECT lot_id, SUM(quantity) AS kg, SUM(quantity*unit_cost) AS cost
                   FROM forage_movements WHERE kind='consumption' GROUP BY lot_id) f ON f.lot_id=l.id
        LEFT JOIN (SELECT lot_id, SUM(quantity*unit_price) AS revenue FROM sales GROUP BY lot_id) s ON s.lot_id=l.id
        LEFT JOIN (SELECT lot_id, SUM(total) AS revenue FROM weighted_sales WHERE lot_id IS NOT NULL AND deleted=0 GROUP BY lot_id) w ON w.lot_id=l.id
        ORDER BY l.purchased_on DESC, l.id DESC")->fetchAll();
    $forage = query($db, 'SELECT * FROM forage ORDER BY name')->fetchAll();
    $first = new DateTimeImmutable('first day of this month midnight');
    $start = $first->modify('-5 months')->format('Y-m-d');
    $end = $first->modify('+1 month')->format('Y-m-d');
    $series = query($db, "SELECT month, SUM(animals) AS animals, SUM(feed) AS feed,
        SUM(revenue) AS revenue, SUM(kg) AS kg, SUM(general) AS general FROM (
        SELECT DATE_FORMAT(purchased_on,'%Y-%m') AS month, COALESCE(l.fixed_purchase_total,p.total,l.quantity*l.purchase_price) AS animals,
            0 AS feed, 0 AS revenue, 0 AS kg, 0 AS general FROM lots l
            LEFT JOIN lot_purchase_weights p ON p.lot_id=l.id WHERE purchased_on >= ? AND purchased_on < ?
        UNION ALL
        SELECT DATE_FORMAT(movement_on,'%Y-%m'), 0, IF(kind='purchase',ROUND(quantity*unit_cost,2),0),
            0, IF(kind='consumption',quantity,0), 0 FROM forage_movements WHERE movement_on >= ? AND movement_on < ?
        UNION ALL
        SELECT DATE_FORMAT(sold_on,'%Y-%m'), 0, 0, quantity*unit_price, 0, 0
            FROM sales WHERE sold_on >= ? AND sold_on < ?
        UNION ALL
        SELECT DATE_FORMAT(COALESCE(r.delivered_at,w.delivered_on),'%Y-%m'), 0, 0, w.total, 0, 0
            FROM weighted_sales w LEFT JOIN sale_reservations r ON r.sale_id=w.id
            WHERE COALESCE(r.delivered_at,w.delivered_on) >= ? AND COALESCE(r.delivered_at,w.delivered_on) < ?
            AND w.deleted=0 AND (r.sale_id IS NULL OR r.delivered_at IS NOT NULL)
        UNION ALL
        SELECT DATE_FORMAT(movement_on,'%Y-%m'), 0, 0, IF(kind='raffle',amount,0), 0, IF(kind='expense',-amount,0)
            FROM cash_movements WHERE kind IN ('expense','raffle') AND movement_on >= ? AND movement_on < ?
        UNION ALL
        SELECT DATE_FORMAT(spent_on,'%Y-%m'), 0, 0, 0, 0, amount
            FROM partner_expenses WHERE spent_on >= ? AND spent_on < ?
        ) calendar GROUP BY month", [$start, $end, $start, $end, $start, $end, $start, $end, $start, $end, $start, $end])
        ->fetchAll(PDO::FETCH_UNIQUE);
    $collections = query($db, "SELECT DATE_FORMAT(movement_on,'%Y-%m') AS month,
        SUM(IF(kind='sale',amount,0)) AS sales_collected,
        SUM(IF(kind='raffle',amount,0)) AS raffles_collected
        FROM cash_movements WHERE kind IN ('sale','raffle') AND movement_on >= ? AND movement_on < ?
        GROUP BY month", [$start,$end])->fetchAll(PDO::FETCH_UNIQUE);
    $months = [];
    for ($i = 5; $i >= 0; $i--) {
        $month = $first->modify("-$i months")->format('Y-m');
        $months[] = ['month' => $month] + ($series[$month] ?? ['animals'=>0, 'feed'=>0, 'revenue'=>0, 'kg'=>0, 'general'=>0])
            + ($collections[$month] ?? ['sales_collected'=>0, 'raffles_collected'=>0]);
    }
    $individualFeed = query($db, "SELECT lot_id, animal_number, SUM(quantity) AS kg,
        SUM(quantity*unit_cost) AS cost FROM forage_movements WHERE animal_number IS NOT NULL
        GROUP BY lot_id, animal_number ORDER BY animal_number")->fetchAll();
    $movements = query($db, "SELECT m.movement_on AS date, m.kind, m.quantity, m.unit_cost, m.animal_number,
        d.purchase_unit,d.quantity AS purchased_quantity,d.unit_price AS purchased_unit_price,a.actor,fnd.funding_partners,
        f.name AS forage, l.name AS lot FROM forage_movements m JOIN forage f ON f.id=m.forage_id
        LEFT JOIN lots l ON l.id=m.lot_id LEFT JOIN feed_purchase_details d ON d.movement_id=m.id
        LEFT JOIN (SELECT f.movement_id, JSON_ARRAYAGG(JSON_OBJECT('name',p.name,'amount',CAST(c.amount AS CHAR))) AS funding_partners
            FROM feed_partner_funding f JOIN contributions c ON c.id=f.contribution_id
            JOIN partners p ON p.id=c.partner_id GROUP BY f.movement_id) fnd ON fnd.movement_id=m.id
        LEFT JOIN activity_log a ON a.entity='feed' AND a.entity_id=m.id AND a.action IN ('createForage','purchase','consumption')
        ORDER BY m.movement_on DESC, m.id DESC LIMIT 30")->fetchAll();
    $sales = query($db, "SELECT s.sold_on AS date, s.quantity, s.unit_price, l.name AS lot
        FROM sales s JOIN lots l ON l.id=s.lot_id ORDER BY s.sold_on DESC, s.id DESC LIMIT 30")->fetchAll();
    [, $cashTotal] = cashBalances($db);
    return compact('lots', 'forage', 'months', 'movements', 'sales', 'individualFeed') +
        ['today'=>date('Y-m-d'),'cash_total'=>$cashTotal];
}

$db = null;
try {
    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? 'session';
    // Only the shared logo is public so it can appear on the sign-in screen.
    if ($method === 'GET' && $action === 'logo') {
        $brand = query(connectDatabase(), 'SELECT logo,mime_type FROM farm_brand WHERE id=1')->fetch();
        if (!$brand) {
            http_response_code(204);
            exit;
        }
        header('Content-Type: ' . $brand['mime_type']);
        echo $brand['logo'];
        exit;
    }
    session_start();
    $csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    if (isset($_SESSION['user'])) {
        $db = connectDatabase();
        $_SESSION['user'] = currentUser($db);
        if (!$_SESSION['user']) unset($_SESSION['auth_revision']);
    }
    if ($method === 'GET' && $action === 'session') {
        respond(['user' => $_SESSION['user'] ?? null, 'csrf' => $csrf]);
    }
    if ($method === 'POST' && !hash_equals($csrf, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        respond(['error' => 'La sesión cambió. Recargá la página.'], 403);
    }
    if ($method === 'POST' && $action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        respond(['user' => null, 'csrf' => $_SESSION['csrf'] = bin2hex(random_bytes(32))]);
    }
    if (($method !== 'POST' || $action !== 'login') && !isset($_SESSION['user'])) {
        respond(['error' => 'Iniciá sesión para continuar.'], 401);
    }
    $db ??= connectDatabase();
    if ($method === 'POST' && $action === 'login') {
        $username = field('username', 60);
        $password = passwordInput();
        $user = query($db, 'SELECT * FROM users WHERE username=? AND deleted_at IS NULL', [$username])->fetch();
        $hash = $user['password_hash'] ?? '$2y$12$IenUnf9Mb9x11kIoLvV5ZOcwnem1QbNZ2dOC2fgwa/nEadp/qPBW2';
        if (!password_verify($password, $hash) || !$user) {
            respond(['error' => 'Usuario o contraseña incorrectos.'], 401);
        }
        session_regenerate_id(true);
        $_SESSION['auth_revision'] = (int)$user['auth_revision'];
        $_SESSION['user'] = ['id'=>(int)$user['id'],'name' => $user['username'], 'admin' => (bool)$user['is_admin']];
        respond(['user' => $_SESSION['user'], 'csrf' => $_SESSION['csrf'] = bin2hex(random_bytes(32))]);
    }
    if ($method === 'GET' && $action === 'data') respond(snapshot($db));
    if ($method === 'GET' && $action === 'activity') {
        $user = $_SESSION['user'];
        $actor = $_GET['actor'] ?? '';
        if (!is_string($actor)) throw new DomainException('Seleccioná un usuario válido.');
        if (!$user['admin']) $actor = $user['name'];
        $before = $_GET['before'] ?? '18446744073709551615';
        if (!is_string($before) || !preg_match('/^\d{1,20}$/D', $before)) throw new DomainException('Página inválida.');
        $events = query($db, 'SELECT id,happened_at,actor,action,entity_id,detail FROM activity_log
            WHERE id < CAST(? AS UNSIGNED) AND (? = \'\' OR actor=?) ORDER BY id DESC LIMIT 101',
            [$before,$actor,$actor])->fetchAll();
        $next = count($events) > 100 ? (string)$events[99]['id'] : null;
        $events = array_slice($events,0,100);
        $users = $user['admin'] ? query($db, 'SELECT id,username,is_admin,deleted_at FROM users ORDER BY username')->fetchAll() : [];
        respond(compact('events','users','next'));
    }
    if ($method === 'GET' && $action === 'cash') respond(cashSnapshot($db));
    if ($method === 'GET' && $action === 'raffles') respond(['raffles'=>raffleList($db)]);
    if ($method === 'GET' && $action === 'raffle') {
        $id = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
        if (!$id) respond(['error'=>'Seleccioná una rifa válida.'],422);
        $detail = raffleDetail($db,$id);
        if ($detail === null) respond(['error'=>'No se encontró la rifa.'],404);
        respond($detail);
    }
    if ($method === 'GET' && $action === 'feedPurchases') {
        $id = filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
        if (!$id) respond(['error'=>'Seleccioná un alimento válido.'],422);
        $detail = feedPurchases($db,$id);
        if ($detail === null) respond(['error'=>'No se encontró el alimento.'],404);
        respond($detail);
    }
    if ($method === 'GET' && $action === 'weightedSales') {
        respond(['sales' => query($db, "SELECT w.id,w.species,w.delivered_on,w.weight_kg,w.price_per_kg,w.total,w.status,
            l.name AS lot,r.customer,r.delivered_at,r.cancelled,r.estimated_weight_kg,
            ROUND(r.estimated_weight_kg*w.price_per_kg,2) AS estimated_total,
            c.account,c.movement_on AS paid_on,c.actor AS paid_by,
            created.actor AS created_by, handed.actor AS delivered_by,w.seller_id,w.lot_id,seller.username AS seller
            FROM weighted_sales w LEFT JOIN lots l ON l.id=w.lot_id
            LEFT JOIN sale_reservations r ON r.sale_id=w.id
            LEFT JOIN users seller ON seller.id=w.seller_id
            LEFT JOIN cash_movements c ON c.kind='sale' AND c.source_id=w.id
            LEFT JOIN activity_log created ON created.entity='sale' AND created.entity_id=w.id
                AND created.action IN ('createReservation','createWeightedSale')
            LEFT JOIN activity_log handed ON handed.entity='sale' AND handed.entity_id=w.id AND handed.action='deliverSale'
            WHERE w.deleted=0
            ORDER BY CASE WHEN w.status='pending' AND COALESCE(r.cancelled,0)=0 THEN 0 ELSE 1 END,
                CASE WHEN w.status='pending' AND COALESCE(r.cancelled,0)=0 THEN w.delivered_on END ASC,
                w.delivered_on DESC,w.id DESC")->fetchAll()]);
    }
    if ($method === 'GET' && $action === 'settings') respond(settingsData($db, $_SESSION['user']));
    if ($method === 'GET' && in_array($action, ['contributions','contributionsCsv'], true)) {
        $month = $_GET['month'] ?? date('Y-m');
        if (!is_string($month)) throw new DomainException('Elegí un mes válido.');
        $report = contributionReport($db, $month);
        if ($action === 'contributionsCsv') downloadContributions($month, $report);
        respond(['month' => $month, 'report' => $report]);
    }
    if ($method === 'GET' && $action === 'photo') {
        $id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $photo = $id ? query($db, 'SELECT photo,photo_type FROM lots WHERE id=?', [$id])->fetch() : null;
        if (!$photo || !$photo['photo']) respond(['error' => 'Foto no encontrada.'], 404);
        header('Content-Type: ' . $photo['photo_type']);
        echo $photo['photo'];
        exit;
    }
    if ($method !== 'POST') respond(['error' => 'Operación no disponible.'], 404);
    $adminActions = ['saveSMTP','testSMTP','savePartner','saveSpecies','deleteSpecies','saveTelegram','testTelegram','findTelegramChats','saveOpening','saveLogo','resetLogo'];
    $userActions = ['createUser','updateUser','deleteUser','resetUserPassword'];
    if (in_array($action, [...$adminActions,...$userActions], true) && !$_SESSION['user']['admin']) {
        respond(['error' => 'Esta acción requiere acceso de administración.'], 403);
    }
    if ($action === 'findTelegramChats') {
        session_write_close();
        respond(['chats' => findTelegramChats($db)]);
    }
    if ($action === 'testTelegram') {
        session_write_close();
        sendTelegramNotification($db, 'Campo · Mensaje de prueba. Las notificaciones de Telegram están conectadas.', false);
        respond(['ok' => true]);
    }
    if ($action === 'testSMTP') {
        session_write_close();
        try {
            sendNotification($db, 'Campo · Correo de prueba', 'Campo está usando esta configuración SMTP para enviar notificaciones.', false);
        } catch (DomainException $error) {
            throw $error;
        } catch (Throwable $error) {
            error_log($error->getMessage());
            respond(['error' => 'El servidor SMTP no aceptó el envío. Revisá la conexión y las credenciales.'], 502);
        }
        respond(['ok' => true]);
    }

    $stockAlert = null;
    $auditEntity = null;
    $auditId = null;
    $db->beginTransaction();
    $updatedSession = null;
    if (in_array($action,$userActions,true)) {
        query($db, 'SELECT id FROM users WHERE is_admin=1 AND deleted_at IS NULL ORDER BY id FOR UPDATE')->fetchAll();
        if (!(currentUser($db)['admin'] ?? false)) {
            $db->rollBack();
            respond(['error'=>'Tu sesión cambió. Volvé a ingresar.'],401);
        }
    }
    switch ($action) {
        case 'createRaffle':
            $raffleName = field('name',120);
            [$auditEntity,$auditId] = ['raffle',createRaffle($db,$raffleName,movementDate(true),amount('ticket_price',2))];
            break;
        case 'saveRaffleTicket':
            $ticketId = amount('ticket_id',0,true);
            $ticketDetail = updateRaffleTicket($db,$ticketId);
            [$auditEntity,$auditId] = ['raffle_ticket',$ticketId];
            break;
        case 'saveLogo':
            [$logo, $type] = photoUpload();
            if (!$logo) throw new DomainException('Seleccioná una imagen para el logo.');
            $dimensions = @getimagesizefromstring($logo);
            if (!$dimensions || $dimensions['mime'] !== $type || !$dimensions[0] || !$dimensions[1] ||
                $dimensions[0] > 4096 || $dimensions[1] > 4096) {
                throw new DomainException('Usá una imagen válida de hasta 4096 × 4096 píxeles.');
            }
            query($db, 'INSERT INTO farm_brand (id,logo,mime_type) VALUES (1,?,?)
                ON DUPLICATE KEY UPDATE logo=?,mime_type=?', [$logo,$type,$logo,$type]);
            break;
        case 'resetLogo':
            query($db, 'DELETE FROM farm_brand WHERE id=1');
            break;
        case 'saveTheme':
            $theme = field('theme',5);
            if (!in_array($theme, ['light','dark'], true)) throw new DomainException('Elegí un tema válido.');
            query($db, 'INSERT INTO user_preferences (username,theme) VALUES (?,?) ON DUPLICATE KEY UPDATE theme=?',
                [$_SESSION['user']['name'],$theme,$theme]);
            break;
        case 'savePartner':
            $name = field('name',120);
            if (($_POST['partner_id'] ?? '') === '') {
                query($db, 'INSERT INTO partners (name) VALUES (?)', [$name]);
            } else {
                $id = amount('partner_id',0,true);
                $active = ($_POST['active'] ?? '') === '1' ? 1 : 0;
                query($db, 'UPDATE partners SET name=?,active=? WHERE id=?', [$name,$active,$id]);
            }
            break;
        case 'saveSpecies':
            $name = field('name',80);
            if (($_POST['species_id'] ?? '') === '') {
                $restored = query($db, 'UPDATE animal_species SET removed=0,active=1 WHERE name=? AND removed=1', [$name]);
                if (!$restored->rowCount()) query($db, 'INSERT INTO animal_species (name) VALUES (?)', [$name]);
            } else {
                $id = amount('species_id',0,true);
                $original = query($db, 'SELECT name FROM animal_species WHERE id=? AND removed=0 FOR UPDATE', [$id])->fetchColumn();
                if ($original === false) throw new DomainException('No se encontró la especie.');
                $active = ($_POST['active'] ?? '') === '1' ? 1 : 0;
                query($db, 'UPDATE animal_species SET name=?,active=? WHERE id=?', [$name,$active,$id]);
                if ($original !== $name) query($db, 'UPDATE lots SET species=? WHERE species=?', [$name,$original]);
            }
            break;
        case 'deleteSpecies':
            query($db, 'UPDATE animal_species SET removed=1,active=0 WHERE id=?', [amount('species_id',0,true)]);
            break;
        case 'saveSMTP':
            saveSMTPSettings($db);
            break;
        case 'saveTelegram':
            saveTelegramSettings($db);
            break;
        case 'createContribution':
            $partner = activePartner($db);
            query($db, 'INSERT INTO contributions (partner_id, contributed_on, amount, reason) VALUES (?,?,?,?)',
                [$partner['id'],movementDate(),amount('amount',2,true),field('reason',500)]);
            if ($account = accountField('account',false)) {
                recordCash($db,$account,movementDate(),'contribution',amount('amount',2,true),'Aporte de socio',$db->lastInsertId());
            }
            break;
        case 'saveOpening':
            foreach (['cash','mp'] as $account) {
                $balance = amount($account,2);
                query($db, 'INSERT INTO cash_opening (account,balance) VALUES (?,?) ON DUPLICATE KEY UPDATE balance=?',
                    [$account,$balance,$balance]);
            }
            break;
        case 'createExpense':
            $date = movementDate();
            $total = amount('amount',2,true);
            $reason = field('description',255);
            $spender = array_key_exists('spender_id',$_POST) ? selectedUser($db,'spender_id')['username'] : $_SESSION['user']['name'];
            if (($_POST['account'] ?? '') === 'partner') {
                query($db, 'INSERT INTO partner_expenses (spent_on,amount,description,actor,spender) VALUES (?,?,?,?,?)',
                    [$date,$total,$reason,$_SESSION['user']['name'],$spender]);
                recordPartnerFunding($db,'expense',$db->lastInsertId(),$date,$total,$reason);
            } else {
                recordCash($db,accountField(),$date,'expense','-' . $total,$reason,null,$spender);
            }
            break;
        case 'cashAdjustment':
            $direction = field('direction',3);
            if (!in_array($direction,['add','sub'],true)) throw new DomainException('Elegí si querés sumar o restar dinero.');
            $value = amount('amount',2,true);
            recordCash($db,accountField(),movementDate(),'adjustment',
                $direction === 'sub' ? '-' . $value : $value,field('description',255));
            break;
        case 'cashTransfer':
            $from = accountField('account');
            $to = $from === 'cash' ? 'mp' : 'cash';
            $date = movementDate();
            $value = amount('amount',2,true);
            recordCash($db,$from,$date,'transfer','-' . $value,'Transferencia entre cuentas');
            recordCash($db,$to,$date,'transfer',$value,'Transferencia entre cuentas');
            break;
        case 'createUser':
            query($db, 'INSERT INTO users (username,password_hash,is_admin) VALUES (?,?,?)',
                [field('username',60),isset($_POST['password_confirmation']) ? managedPassword() : passwordHash(passwordInput()),
                    requestedAdminRole()]);
            [$auditEntity,$auditId] = ['user',$db->lastInsertId()];
            break;
        case 'updateUser':
        case 'deleteUser':
        case 'resetUserPassword':
            $id = amount('user_id',0,true);
            $target = query($db,'SELECT id,username,is_admin,auth_revision FROM users WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id])->fetch();
            if (!$target) throw new DomainException('La cuenta ya no está disponible.');
            $self = (int)$target['id'] === $_SESSION['user']['id'];
            [$auditEntity,$auditId] = ['user',$id];
            $userDetail = $target['username'];
            if ($action === 'deleteUser') {
                if ($self) throw new DomainException('No podés eliminar tu propia cuenta.');
                query($db,'UPDATE users SET deleted_at=?,auth_revision=auth_revision+1 WHERE id=?',
                    [date('Y-m-d H:i:s'),$id]);
            } elseif ($action === 'resetUserPassword') {
                query($db,'UPDATE users SET password_hash=?,auth_revision=auth_revision+1 WHERE id=?',
                    [managedPassword(),$id]);
            } else {
                $name = field('username',60);
                $admin = requestedAdminRole();
                if ($self && !$admin) throw new DomainException('Tu cuenta debe conservar el rol de administrador.');
                query($db,'UPDATE users SET username=?,is_admin=?,auth_revision=auth_revision+1 WHERE id=?',[$name,$admin,$id]);
                if ($name !== $target['username']) renameUserHistory($db,$target['username'],$name);
                $userDetail = $target['username'] . ' → ' . $name . ($admin ? ' · Administrador' : ' · Operador');
            }
            if ($self) $updatedSession = (int)$target['auth_revision'] + 1;
            break;
        case 'changePassword':
            $current = passwordInput('current_password');
            $hash = query($db, 'SELECT password_hash FROM users WHERE username=? FOR UPDATE',
                [$_SESSION['user']['name']])->fetchColumn();
            if (!$hash || !password_verify($current, $hash)) {
                throw new DomainException('La contraseña actual es incorrecta.');
            }
            query($db, 'UPDATE users SET password_hash=?,auth_revision=auth_revision+1 WHERE username=?',
                [passwordHash(passwordInput()),$_SESSION['user']['name']]);
            $updatedSession = $_SESSION['auth_revision'] + 1;
            break;
        case 'createLot':
            [$photo, $type] = photoUpload();
            $quantity = amount('quantity', 0, true);
            $species = query($db, 'SELECT name FROM animal_species WHERE name=? AND active=1 AND removed=0 FOR SHARE',
                [field('species',80)])->fetchColumn();
            if ($species === false) throw new DomainException('Elegí una especie activa del catálogo.');
            $partnerFunded = ($_POST['account'] ?? '') === 'partner';
            $account = $partnerFunded ? null : accountField('account',false);
            $name = field('name',100);
            $date = movementDate();
            $mode = field('purchase_mode',4,false) ?: 'unit';
            if (!in_array($mode,['unit','lot'],true)) throw new DomainException('Elegí compra por unidad o por lote.');
            $purchasePrice = amount('purchase_price',2);
            $fixedTotal = $mode === 'lot' ? $purchasePrice : null;
            query($db, 'INSERT INTO lots (name,species,details,purchased_on,quantity,remaining,purchase_price,
                fixed_purchase_total,sale_price,photo,photo_type) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$name,$species,field('details',2000,false),$date,$quantity,$quantity,$fixedTotal === null ? $purchasePrice : '0',
                $fixedTotal,amount('sale_price',2),$photo,$type]);
            $lotId = $db->lastInsertId();
            [$auditEntity,$auditId] = ['lot',$lotId];
            if ($partnerFunded) {
                $total = $fixedTotal ?? roundedProduct($db,$quantity,$purchasePrice);
                recordPartnerFunding($db,'animal',$lotId,$date,$total,$name);
            } elseif ($account) {
                $total = $fixedTotal ?? roundedProduct($db,$quantity,$purchasePrice);
                recordCash($db,$account,$date,'animal','-' . $total,'Compra: ' . $name,$lotId);
            }
            break;
        case 'updateLot':
            [$photo, $type] = photoUpload();
            $id = amount('lot_id',0,true);
            $selected = field('species',80);
            $species = query($db, 'SELECT name,active FROM animal_species WHERE name=? AND removed=0 FOR SHARE', [$selected])->fetch();
            $original = query($db, 'SELECT species FROM lots WHERE id=? FOR UPDATE', [$id])->fetchColumn();
            if ($original === false) {
                throw new DomainException('No se encontró el lote.');
            }
            if ((!$species || !$species['active']) && $original !== $selected) {
                throw new DomainException('Elegí una especie activa del catálogo.');
            }
            query($db, 'UPDATE lots SET name=?,species=?,details=?,sale_price=?,photo=COALESCE(?,photo),
                photo_type=COALESCE(?,photo_type) WHERE id=?', [field('name',100), $species['name'] ?? $original,
                field('details',2000,false), amount('sale_price',2), $photo, $type, $id]);
            break;
        case 'createForage':
            [$stock,$price,$total,$pack,$purchasedQuantity,$unitPrice] = foragePurchase($db,false);
            if (($_POST['account'] ?? '') === 'partner' && (float)$stock <= 0) {
                throw new DomainException('Ingresá la cantidad comprada para registrar los aportes.');
            }
            $name = field('name',100);
            $date = movementDate();
            query($db, 'INSERT INTO forage (name,stock,minimum,purchase_price,average_cost) VALUES (?,?,?,?,?)',
                [$name, $stock, amount('minimum',3), $price, (float)$stock > 0 ? $price : 0]);
            if ((float)$stock > 0) {
                query($db, "INSERT INTO forage_movements (forage_id,movement_on,kind,quantity,unit_cost)
                    VALUES (?,?,'purchase',?,?)", [$db->lastInsertId(), $date, $stock, $price]);
                $movement = $db->lastInsertId();
                [$auditEntity,$auditId] = ['feed',$movement];
                recordFeedPurchase($db,$movement,$date,$name,$total,$pack,$purchasedQuantity,$unitPrice);
            }
            break;
        case 'updateMinimum':
            query($db, 'UPDATE forage SET minimum=? WHERE id=?', [amount('minimum',3), amount('forage_id',0,true)]);
            break;
        case 'purchase':
        case 'consumption':
            $id = amount('forage_id',0,true);
            if ($action === 'purchase') {
                [$quantity,$cost,$total,$pack,$purchasedQuantity,$unitPrice] = foragePurchase($db,true);
            } else {
                $quantity = amount('quantity',3,true);
            }
            $date = movementDate();
            $lotId = null;
            $animalNumber = null;
            if ($action === 'consumption') {
                $lotId = amount('lot_id',0,true);
                $lot = query($db, 'SELECT purchased_on,quantity FROM lots WHERE id=? FOR UPDATE', [$lotId])->fetch();
                if (!$lot || $date < $lot['purchased_on']) {
                    throw new DomainException('El consumo debe ser de un lote registrado y posterior o igual a la compra.');
                }
                if (($_POST['animal_number'] ?? '') !== '') {
                    $animalNumber = amount('animal_number',0,true);
                    if ((int)$animalNumber > (int)$lot['quantity']) {
                        throw new DomainException('El número de animal supera la cantidad adquirida en el lote.');
                    }
                }
            }
            $item = query($db, 'SELECT * FROM forage WHERE id=? FOR UPDATE', [$id])->fetch();
            if (!$item) throw new DomainException('Seleccioná un forraje existente.');
            if ($action === 'purchase') {
                query($db, 'UPDATE forage SET average_cost=(stock*average_cost+?*?)/(stock+?), stock=stock+?,
                    purchase_price=? WHERE id=?', [$quantity,$cost,$quantity,$quantity,$cost,$id]);
            } else {
                if ((float)$quantity > (float)$item['stock']) throw new DomainException('El stock de forraje es insuficiente.');
                $cost = $item['average_cost'];
                query($db, 'UPDATE forage SET stock=stock-? WHERE id=?', [$quantity,$id]);
                $remaining = query($db, 'SELECT stock, stock<=minimum AS low FROM forage WHERE id=?', [$id])->fetch();
                if ((float)$item['stock'] > (float)$item['minimum'] && $remaining['low']) {
                    $stockAlert = "Forraje: {$item['name']}\nStock disponible: {$remaining['stock']} kg\nStock mínimo: {$item['minimum']} kg";
                }
            }
            query($db, 'INSERT INTO forage_movements (forage_id,lot_id,animal_number,movement_on,kind,quantity,unit_cost)
                VALUES (?,?,?,?,?,?,?)', [$id,$lotId,$animalNumber,$date,$action,$quantity,$cost]);
            $movement = $db->lastInsertId();
            [$auditEntity,$auditId] = ['feed',$movement];
            if ($action === 'purchase') {
                recordFeedPurchase($db,$movement,$date,$item['name'],$total,$pack,$purchasedQuantity,$unitPrice);
            }
            break;
        case 'createReservation':
        case 'createWeightedSale':
            $species = query($db, 'SELECT name FROM animal_species WHERE name=? AND active=1 AND removed=0 FOR SHARE',
                [field('species',80)])->fetchColumn();
            if ($species === false) throw new DomainException('Elegí una especie activa del catálogo.');
            $delivery = movementDate(true);
            $lotId = null;
            if (($_POST['lot_id'] ?? '') !== '') {
                $lotId = amount('lot_id',0,true);
                $lot = query($db, 'SELECT remaining,purchased_on,species FROM lots WHERE id=? FOR UPDATE', [$lotId])->fetch();
                if (!$lot || !$lot['remaining'] || $lot['species'] !== $species) {
                    throw new DomainException('Elegí un lote con animales disponibles de la especie seleccionada.');
                }
                if ($delivery < $lot['purchased_on']) throw new DomainException('La entrega no puede ser anterior a la compra del lote.');
                query($db, 'UPDATE lots SET remaining=remaining-1 WHERE id=?', [$lotId]);
            }
            $isReservation = $action === 'createReservation';
            $weight = $isReservation ? '0' : amount('weight_kg',3,true);
            $status = $isReservation ? 'pending' : saleStatus(false);
            $seller = ($_POST['seller_id'] ?? '') !== '' ? saleSeller($db) : null;
            query($db, 'INSERT INTO weighted_sales (lot_id,species,delivered_on,weight_kg,price_per_kg,status,seller_id) VALUES (?,?,?,?,?,?,?)',
                [$lotId,$species,$delivery,$weight,amount('price_per_kg',2,!$isReservation),$status,$seller['id'] ?? null]);
            [$auditEntity,$auditId] = ['sale',$db->lastInsertId()];
            if ($isReservation) {
                $estimate = ($_POST['estimated_weight_kg'] ?? '') === '' ? null : amount('estimated_weight_kg',3,true);
                query($db, 'INSERT INTO sale_reservations (sale_id,customer,estimated_weight_kg) VALUES (?,?,?)',
                    [$auditId,field('customer',120),$estimate]);
            }
            break;
        case 'assignSaleSeller':
            $id = amount('sale_id',0,true);
            $seller = saleSeller($db);
            if (!query($db,'SELECT id FROM weighted_sales WHERE id=? AND deleted=0 FOR UPDATE',[$id])->fetchColumn()) {
                respond(['error' => 'No se encontró la venta.'],404);
            }
            query($db,'UPDATE weighted_sales SET seller_id=? WHERE id=?',[$seller['id'],$id]);
            [$auditEntity,$auditId] = ['sale',$id];
            break;
        case 'editFarmSale':
        case 'deleteFarmSale':
            $id = amount('sale_id',0,true);
            $sale = query($db, "SELECT w.*,r.sale_id AS reservation_id,r.customer,r.cancelled,r.delivered_at,r.estimated_weight_kg,
                c.account,c.movement_on AS paid_on FROM weighted_sales w
                LEFT JOIN sale_reservations r ON r.sale_id=w.id
                LEFT JOIN cash_movements c ON c.kind='sale' AND c.source_id=w.id
                WHERE w.id=? AND w.deleted=0 FOR UPDATE", [$id])->fetch();
            if (!$sale) throw new DomainException('La reserva o venta ya no está disponible.');
            [$auditEntity,$auditId] = ['sale',$id];
            if ($action === 'deleteFarmSale') {
                if ($sale['lot_id'] && !$sale['cancelled']) {
                    query($db,'UPDATE lots SET remaining=remaining+1 WHERE id=?',[$sale['lot_id']]);
                }
                if ($sale['account'] && (float)$sale['total'] > 0) {
                    recordCash($db,$sale['account'],date('Y-m-d'),'sale','-' . $sale['total'],'Reversión de venta #' . $id);
                }
                query($db,'UPDATE weighted_sales SET deleted=1 WHERE id=?',[$id]);
                break;
            }
            $requestedSpecies = field('species',80);
            $species = $requestedSpecies === $sale['species'] ? $sale['species']
                : query($db,'SELECT name FROM animal_species WHERE name=? AND active=1 AND removed=0 FOR SHARE',[$requestedSpecies])->fetchColumn();
            if (!$species) throw new DomainException('Elegí una especie activa del catálogo.');
            $date = movementDate((bool)$sale['reservation_id'] || $sale['status'] === 'pending');
            $deliveredAt = $sale['delivered_at'] ? movementDate(false,'actual_delivery') : null;
            $weight = $sale['reservation_id'] && $sale['status'] === 'pending'
                ? '0' : amount('weight_kg',3,true);
            $price = amount('price_per_kg',2,!$sale['reservation_id']);
            $lotId = ($_POST['lot_id'] ?? '') === '' ? null : amount('lot_id',0,true);
            $lotChanged = (string)$sale['lot_id'] !== (string)$lotId;
            $lockedLots = query($db,'SELECT id,remaining,purchased_on,species FROM lots
                WHERE id IN (?,?) ORDER BY id FOR UPDATE',[$sale['lot_id'],$lotId])->fetchAll(PDO::FETCH_UNIQUE);
            $lot = $lockedLots[$lotId] ?? null;
            if ($lotId && (!$lot || $lot['species'] !== $species || ($lotChanged && !$sale['cancelled'] && !$lot['remaining']))) {
                throw new DomainException('Elegí un lote de la especie seleccionada con stock disponible.');
            }
            if ($lot && min($date,$deliveredAt ?? $date) < $lot['purchased_on']) {
                throw new DomainException('La entrega no puede ser anterior a la compra del lote.');
            }
            if ($sale['paid_on'] && ($deliveredAt ?? $date) > $sale['paid_on']) {
                throw new DomainException('La fecha de entrega no puede ser posterior al cobro.');
            }
            if ($lotChanged && !$sale['cancelled']) {
                if ($sale['lot_id']) query($db,'UPDATE lots SET remaining=remaining+1 WHERE id=?',[$sale['lot_id']]);
                if ($lotId) query($db,'UPDATE lots SET remaining=remaining-1 WHERE id=?',[$lotId]);
            }
            query($db,'UPDATE weighted_sales SET lot_id=?,species=?,delivered_on=?,weight_kg=?,price_per_kg=? WHERE id=?',
                [$lotId,$species,$date,$weight,$price,$id]);
            if ($sale['reservation_id']) {
                $estimate = $sale['estimated_weight_kg'];
                if (array_key_exists('estimated_weight_kg',$_POST)) {
                    $estimate = $_POST['estimated_weight_kg'] === '' ? null : amount('estimated_weight_kg',3,true);
                }
                query($db,'UPDATE sale_reservations SET customer=?,delivered_at=?,estimated_weight_kg=? WHERE sale_id=?',
                    [field('customer',120),$deliveredAt,$estimate,$id]);
            }
            if ($sale['account']) {
                $difference = query($db,'SELECT total - CAST(? AS DECIMAL(19,2)) FROM weighted_sales WHERE id=?',
                    [$sale['total'],$id])->fetchColumn();
                if ((float)$difference !== 0.0) {
                    recordCash($db,$sale['account'],date('Y-m-d'),'sale',$difference,'Ajuste de venta #' . $id);
                }
            }
            break;
        case 'deliverSale':
        case 'collectSale':
        case 'cancelReservation':
        case 'rescheduleReservation':
            $id = amount('sale_id',0,true);
            [$auditEntity,$auditId] = ['sale',$id];
            $sale = query($db, 'SELECT w.status,w.species,w.total,w.lot_id,w.delivered_on,
                r.customer,r.delivered_at,r.cancelled,l.purchased_on
                FROM weighted_sales w LEFT JOIN sale_reservations r ON r.sale_id=w.id
                LEFT JOIN lots l ON l.id=w.lot_id WHERE w.id=? AND w.deleted=0 FOR UPDATE', [$id])->fetch();
            if (!$sale || $sale['cancelled']) throw new DomainException('La venta ya no está disponible.');
            if ($action === 'collectSale') {
                if ($sale['status'] !== 'delivered') throw new DomainException('Marcá la entrega antes de registrar el cobro.');
                $date = movementDate();
                if ($date < ($sale['delivered_at'] ?? $sale['delivered_on'])) {
                    throw new DomainException('La fecha de cobro debe ser igual o posterior a la entrega.');
                }
                recordSaleCollection($db,$id,accountField(),$date,$sale['total'],$sale['customer'] ?? $sale['species']);
                break;
            }
            if ($sale['status'] !== 'pending') throw new DomainException('Esta acción requiere una venta pendiente.');
            if ($action === 'deliverSale') {
                $date = movementDate();
                if ($sale['purchased_on'] && $date < $sale['purchased_on']) {
                    throw new DomainException('La entrega no puede ser anterior a la compra del lote.');
                }
                query($db, "UPDATE weighted_sales SET weight_kg=?,status='delivered',
                    delivered_on=IF(? IS NULL,?,delivered_on) WHERE id=?",
                    [amount('weight_kg',3,true),$sale['customer'],$date,$id]);
                query($db, 'UPDATE sale_reservations SET delivered_at=? WHERE sale_id=?', [$date,$id]);
                $payment = ($_POST['account'] ?? 'pending') === 'pending' ? null : accountField();
                if ($payment !== null) {
                    $total = query($db, 'SELECT total FROM weighted_sales WHERE id=?', [$id])->fetchColumn();
                    recordSaleCollection($db,$id,$payment,$date,$total,$sale['customer'] ?? $sale['species']);
                }
            } elseif (!$sale['customer']) {
                throw new DomainException('Esta acción requiere una reserva.');
            } elseif ($action === 'cancelReservation') {
                if ($sale['lot_id']) query($db, 'UPDATE lots SET remaining=remaining+1 WHERE id=?', [$sale['lot_id']]);
                query($db, 'UPDATE sale_reservations SET cancelled=1 WHERE sale_id=?', [$id]);
            } else {
                $date = movementDate(true);
                if ($date < ($sale['purchased_on'] ?? '1000-01-01')) {
                    throw new DomainException('La entrega no puede ser anterior a la compra del lote.');
                }
                query($db, 'UPDATE weighted_sales SET delivered_on=? WHERE id=?', [$date,$id]);
            }
            break;
        case 'updateWeightedSaleStatus':
            $saleId = amount('sale_id',0,true);
            [$auditEntity,$auditId] = ['sale',$saleId];
            $status = saleStatus();
            if (!query($db, 'SELECT id FROM weighted_sales WHERE id=? AND deleted=0 FOR UPDATE', [$saleId])->fetchColumn()) {
                respond(['error' => 'No se encontró la venta.'], 404);
            }
            if (query($db, "SELECT sale_id FROM sale_reservations WHERE sale_id=?", [$saleId])->fetchColumn() ||
                query($db, "SELECT id FROM cash_movements WHERE kind='sale' AND source_id=?", [$saleId])->fetchColumn()) {
                throw new DomainException('Usá las opciones de entrega y cobro de la venta.');
            }
            query($db, 'UPDATE weighted_sales SET status=? WHERE id=?', [$status,$saleId]);
            break;
        case 'sale':
            $id = amount('lot_id',0,true);
            $quantity = amount('quantity',0,true);
            $date = movementDate();
            $lot = query($db, 'SELECT remaining,purchased_on FROM lots WHERE id=? FOR UPDATE', [$id])->fetch();
            if (!$lot || (int)$quantity > (int)$lot['remaining']) {
                throw new DomainException('El lote no tiene suficientes animales disponibles.');
            }
            if ($date < $lot['purchased_on']) throw new DomainException('La venta no puede ser anterior a la compra.');
            query($db, 'INSERT INTO sales (lot_id,sold_on,quantity,unit_price) VALUES (?,?,?,?)',
                [$id,$date,$quantity,amount('sale_price',2)]);
            query($db, 'UPDATE lots SET remaining=remaining-? WHERE id=?', [$quantity,$id]);
            break;
        default:
            respond(['error' => 'Operación no disponible.'], 404);
    }
    $detail = match ($action) {
        'createLot' => $name . ($partnerFunded ? ' · Aporte de socios' : ''),
        'updateLot','createForage','savePartner','saveSpecies' => field('name',120),
        'createReservation' => field('customer',120) . ($seller ? ' · Venta de ' . $seller['username'] : ''),
        'createWeightedSale' => field('species',80),
        'createExpense','cashAdjustment' => field('description',255),
        'createUser' => field('username',60),
        'updateUser','deleteUser','resetUserPassword' => $userDetail,
        'createRaffle' => $raffleName,
        'saveRaffleTicket' => $ticketDetail,
        'assignSaleSeller' => $seller['username'],
        'purchase','consumption' => $item['name'],
        'deliverSale' => ($sale['customer'] ?? $sale['species']) . match ($payment) {
            'cash' => ' · Cobrado en efectivo',
            'mp' => ' · Cobrado en Mercado Pago',
            default => ' · Pendiente de cobro',
        },
        'collectSale','cancelReservation','rescheduleReservation','editFarmSale','deleteFarmSale' => $sale['customer'] ?? $sale['species'],
        default => '',
    };
    query($db, 'INSERT INTO activity_log (happened_at,actor,action,entity,entity_id,detail) VALUES (?,?,?,?,?,?)',
        [date('Y-m-d H:i:s'),$_SESSION['user']['name'],$action,$auditEntity,$auditId,$detail]);
    $db->commit();
    if ($updatedSession !== null) {
        $_SESSION['auth_revision'] = $updatedSession;
        $_SESSION['user'] = currentUser($db);
        respond(['ok'=>true,'user'=>$_SESSION['user']],201);
    }
    if ($stockAlert !== null) {
        session_write_close();
        $subject = 'Campo · Alerta de stock de forraje';
        $channels = [
            'correo' => fn() => sendNotification($db, $subject, $stockAlert, true),
            'Telegram' => fn() => sendTelegramNotification($db, $subject . "\n\n" . $stockAlert, true),
        ];
        $failed = [];
        foreach ($channels as $channel => $notify) {
            try {
                $notify();
            } catch (Throwable $error) {
                error_log($error->getMessage());
                $failed[] = $channel;
            }
        }
        if ($failed) {
            respond(['ok' => true, 'warning' => 'Guardamos el consumo. Falló el envío de la alerta por ' . implode(' y ', $failed) . '.'], 201);
        }
    }
    respond(['ok' => true], 201);
} catch (DomainException $error) {
    if ($db?->inTransaction()) $db->rollBack();
    respond(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    if ($db?->inTransaction()) $db->rollBack();
    if ($error instanceof PDOException && ($error->errorInfo[1] ?? null) === 1062) {
        respond(['error' => 'Ya existe un registro con ese nombre.'], 409);
    }
    error_log($error->getMessage());
    respond(['error' => 'No se pudo completar la operación.'], 500);
}
