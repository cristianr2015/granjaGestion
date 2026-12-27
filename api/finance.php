<?php
declare(strict_types=1);

function accountField(string $field = 'account', bool $required = true): ?string {
    $account = field($field, 4, $required);
    if ($account === '' && !$required) return null;
    if (!in_array($account, ['cash','mp'], true)) {
        throw new DomainException('Elegí Efectivo o Mercado Pago.');
    }
    return $account;
}

function roundedProduct(PDO $db, string $quantity, string $price): string {
    return query($db, 'SELECT ROUND(CAST(? AS DECIMAL(14,3)) * CAST(? AS DECIMAL(10,2)),2)',
        [$quantity,$price])->fetchColumn();
}

function activePartner(PDO $db, ?string $id = null): array {
    $id ??= amount('partner_id',0,true);
    $partner = query($db, 'SELECT id,name FROM partners WHERE id=? AND active=1 FOR SHARE', [$id])->fetch();
    if (!$partner) throw new DomainException('Seleccioná un socio activo.');
    return $partner;
}

function moneyCents(string $value): int {
    [$whole,$fraction] = array_pad(explode('.', $value, 2),2,'');
    return (int)$whole * 100 + (int)str_pad($fraction,2,'0');
}

function purchasePartnerAmounts(PDO $db, string $total): array {
    $limit = moneyCents($total);
    if ($limit <= 0) throw new DomainException('El aporte directo debe tener un importe mayor a cero.');
    $submitted = $_POST['partner_amount'] ?? null;
    if ($submitted === null && ($_POST['partner_id'] ?? '') !== '') {
        return [[activePartner($db)['id'],$total]];
    }
    if (!is_array($submitted)) throw new DomainException('Ingresá cuánto pagó cada socio.');
    $amounts = [];
    $sum = 0;
    foreach ($submitted as $id => $value) {
        if ($value === '') continue;
        if (!preg_match('/^[1-9]\d{0,9}$/D', (string)$id) ||
            !is_string($value) || !preg_match('/^\d{1,16}(\.\d{1,2})?$/D', $value)) {
            throw new DomainException('Revisá los importes de los socios.');
        }
        $cents = moneyCents($value);
        if ($cents === 0) continue;
        if ($cents > $limit - $sum) throw new DomainException('Los aportes superan el importe total.');
        $amounts[] = [activePartner($db,(string)$id)['id'],$value];
        $sum += $cents;
    }
    if ($sum !== $limit) throw new DomainException('La suma de los aportes debe coincidir con el importe total.');
    return $amounts;
}

function recordPartnerFunding(PDO $db, string $kind, string $source, string $date, string $total, string $name): void {
    [$linkSql,$reason] = match ($kind) {
        'animal' => ['INSERT INTO lot_partner_funding (lot_id,contribution_id) VALUES (?,?)','Pago directo de compra de animales: '],
        'feed' => ['INSERT INTO feed_partner_funding (movement_id,contribution_id) VALUES (?,?)','Pago directo de compra de alimento: '],
        'expense' => ['INSERT INTO expense_partner_funding (expense_id,contribution_id) VALUES (?,?)','Pago directo de gasto general: '],
    };
    foreach (purchasePartnerAmounts($db,$total) as [$partnerId,$part]) {
        query($db, 'INSERT INTO contributions (partner_id,contributed_on,amount,reason) VALUES (?,?,?,?)',
            [$partnerId,$date,$part,$reason . $name]);
        query($db,$linkSql,[$source,$db->lastInsertId()]);
    }
}

function recordFeedPurchase(PDO $db, string $movement, string $date, string $name, string $total,
    string $pack, string $quantity, string $price): void {
    query($db, 'INSERT INTO feed_purchase_details VALUES (?,?,?,?)', [$movement,$pack,$quantity,$price]);
    if (($_POST['account'] ?? '') === 'partner') {
        recordPartnerFunding($db,'feed',$movement,$date,$total,$name);
    } elseif ($account = accountField('account',false)) {
        recordCash($db,$account,$date,'feed','-' . $total,'Alimento: ' . $name,$movement);
    }
}

function recordCash(PDO $db, string $account, string $date, string $kind, string $amount, string $description,
    ?string $source = null, ?string $spender = null): void {
    query($db, 'INSERT INTO cash_movements (account,movement_on,kind,source_id,amount,description,actor,spender) VALUES (?,?,?,?,?,?,?,?)',
        [$account,$date,$kind,$source,$amount,$description,$_SESSION['user']['name'],$spender]);
}

function recordSaleCollection(PDO $db, string $id, string $account, string $date, string $total, string $reference): void {
    recordCash($db,$account,$date,'sale',$total,'Venta: ' . $reference,$id);
    query($db, "UPDATE weighted_sales SET status='paid' WHERE id=?", [$id]);
}

function cashBalances(PDO $db): array {
    $balances = ['cash'=>'0.00','mp'=>'0.00'];
    $total = '0.00';
    foreach (query($db, "SELECT account,SUM(amount) AS balance,SUM(SUM(amount)) OVER () AS total FROM (
        SELECT account,balance AS amount FROM cash_opening
        UNION ALL SELECT account,amount FROM cash_movements
        ) entries GROUP BY account")->fetchAll() as $row) {
        $balances[$row['account']] = $row['balance'];
        $total = $row['total'];
    }
    return [$balances,$total];
}

function cashSnapshot(PDO $db): array {
    [$balances] = cashBalances($db);
    $opening = ['cash'=>'0.00','mp'=>'0.00'];
    foreach (query($db, 'SELECT account,balance FROM cash_opening')->fetchAll() as $row) {
        $opening[$row['account']] = $row['balance'];
    }
    $movements = query($db, 'SELECT account,movement_on,kind,amount,description,actor FROM cash_movements
        ORDER BY movement_on DESC,id DESC')->fetchAll();
    $expenses = query($db, "SELECT movement_on AS date,description,-amount AS amount,actor,spender,account,
        NULL AS funding_partners,id AS sort_id
        FROM cash_movements WHERE kind='expense'
        UNION ALL
        SELECT e.spent_on,e.description,e.amount,e.actor,e.spender,'partner',fnd.funding_partners,e.id
        FROM partner_expenses e LEFT JOIN (
            SELECT f.expense_id,JSON_ARRAYAGG(JSON_OBJECT('name',p.name,'amount',CAST(c.amount AS CHAR))) AS funding_partners
            FROM expense_partner_funding f JOIN contributions c ON c.id=f.contribution_id
            JOIN partners p ON p.id=c.partner_id GROUP BY f.expense_id
        ) fnd ON fnd.expense_id=e.id ORDER BY date DESC,sort_id DESC")->fetchAll();
    return compact('balances','opening','movements','expenses');
}

function feedPurchases(PDO $db, int $id): ?array {
    $name = query($db, 'SELECT name FROM forage WHERE id=?', [$id])->fetchColumn();
    if ($name === false) return null;
    $purchases = query($db, "SELECT m.id,m.movement_on AS date,m.quantity AS kilograms,
        COALESCE(d.purchase_unit,'kg') AS purchase_unit, COALESCE(d.quantity,m.quantity) AS units,
        COALESCE(d.unit_price,m.unit_cost) AS unit_price,
        ROUND(COALESCE(d.quantity*d.unit_price,m.quantity*m.unit_cost),2) AS total,
        c.account, COALESCE(c.actor,a.actor) AS actor
        FROM forage_movements m
        LEFT JOIN feed_purchase_details d ON d.movement_id=m.id
        LEFT JOIN cash_movements c ON c.kind='feed' AND c.source_id=m.id
        LEFT JOIN activity_log a ON a.entity='feed' AND a.entity_id=m.id AND a.action IN ('purchase','createForage')
        WHERE m.forage_id=? AND m.kind='purchase' ORDER BY m.movement_on DESC,m.id DESC", [$id])->fetchAll();
    $funding = query($db, "SELECT f.movement_id,p.name,c.amount FROM feed_partner_funding f
        JOIN forage_movements m ON m.id=f.movement_id JOIN contributions c ON c.id=f.contribution_id
        JOIN partners p ON p.id=c.partner_id WHERE m.forage_id=? AND m.kind='purchase' ORDER BY p.name", [$id])
        ->fetchAll(PDO::FETCH_GROUP);
    foreach ($purchases as &$purchase) {
        $purchase['contributors'] = $funding[$purchase['id']] ?? [];
    }
    unset($purchase);
    return compact('name','purchases');
}

function foragePurchase(PDO $db, bool $positive): array {
    $pack = field('purchase_unit', 5, false);
    if (!in_array($pack, ['', 'kg', 'bag'], true)) throw new DomainException('Elegí kilos o bolsas de 25 kg.');
    $quantity = amount('quantity', $pack === 'bag' ? 0 : 3, $positive);
    $price = amount('purchase_price', 2);
    $total = roundedProduct($db,$quantity,$price);
    if ($pack !== 'bag') return [$quantity,$price,$total,'kg',$quantity,$price];
    $costPerKg = query($db, 'SELECT CAST(CAST(? AS DECIMAL(10,2)) / 25 AS DECIMAL(16,6))', [$price])->fetchColumn();
    return [(string)((int)$quantity * 25),$costPerKg,$total,'bag',$quantity,$price];
}
