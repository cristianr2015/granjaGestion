<?php
declare(strict_types=1);

function raffleList(PDO $db): array {
    return query($db, 'SELECT r.id,r.name,r.draw_on,r.ticket_price,
        COUNT(t.seller_id) AS reserved, COUNT(t.paid_account) AS paid,
        COUNT(t.paid_account)*r.ticket_price AS collected
        FROM raffles r LEFT JOIN raffle_tickets t ON t.raffle_id=r.id
        GROUP BY r.id ORDER BY r.draw_on DESC,r.id DESC')->fetchAll();
}

function raffleDetail(PDO $db, int $id): ?array {
    $raffle = query($db, 'SELECT id,name,draw_on,ticket_price FROM raffles WHERE id=?', [$id])->fetch();
    if (!$raffle) return null;
    $tickets = query($db, 'SELECT t.id,t.number,t.first_name,t.last_name,t.seller_id,u.username AS seller,
        t.paid_account,t.paid_on,t.revision FROM raffle_tickets t LEFT JOIN users u ON u.id=t.seller_id
        WHERE t.raffle_id=? ORDER BY t.number', [$id])->fetchAll();
    return compact('raffle','tickets');
}

function createRaffle(PDO $db, string $name, string $draw, string $price): string {
    query($db, 'INSERT INTO raffles (name,draw_on,ticket_price) VALUES (?,?,?)', [$name,$draw,$price]);
    $id = $db->lastInsertId();
    $values = [];
    for ($number = 0; $number < 100; $number++) {
        $values[] = $id;
        $values[] = $number;
    }
    query($db, 'INSERT INTO raffle_tickets (raffle_id,number) VALUES ' .
        implode(',',array_fill(0,100,'(?,?)')), $values);
    return $id;
}

function updateRaffleTicket(PDO $db, string $id): string {
    $ticket = query($db, 'SELECT t.number,t.paid_account,t.revision,r.name,r.ticket_price
        FROM raffle_tickets t JOIN raffles r ON r.id=t.raffle_id WHERE t.id=? FOR UPDATE OF t', [$id])->fetch();
    if (!$ticket) throw new DomainException('No se encontró el número.');
    if ($ticket['paid_account'] !== null) throw new DomainException('El número ya está cobrado.');
    if ((int)$ticket['revision'] !== (int)amount('ticket_revision',0)) {
        throw new DomainException('El número cambió. Cerrá el formulario y volvé a abrirlo.');
    }
    $seller = saleSeller($db);
    $first = field('first_name',80);
    $last = field('last_name',80);
    $account = ($_POST['account'] ?? '') === 'pending' ? null : accountField();
    $date = $account === null ? null : date('Y-m-d');
    $label = $ticket['name'] . ' · N.º ' . str_pad((string)$ticket['number'],2,'0',STR_PAD_LEFT);
    query($db, 'UPDATE raffle_tickets SET first_name=?,last_name=?,seller_id=?,paid_account=?,paid_on=?,revision=revision+1 WHERE id=?',
        [$first,$last,$seller['id'],$account,$date,$id]);
    if ($account !== null) {
        recordCash($db,$account,$date,'raffle',$ticket['ticket_price'],'Rifa: ' . $label,$id);
    }
    return $label . ($account !== null ? ' · Cobrado' : ' · Pendiente');
}
