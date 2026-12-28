<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

function settingsData(PDO $db, array $user): array {
    $sellers = query($db, 'SELECT id, username FROM users WHERE deleted_at IS NULL ORDER BY username')->fetchAll();
    $theme = query($db, 'SELECT theme FROM user_preferences WHERE username=?', [$user['name']])->fetchColumn();
    $partners = query($db, 'SELECT id,name,active FROM partners ORDER BY name')->fetchAll();
    $species = query($db, 'SELECT id,name,active FROM animal_species WHERE removed=0 ORDER BY name')->fetchAll();
    $mail = null;
    $telegram = null;
    if ($user['admin']) {
        $mail = query($db, 'SELECT host,port,encryption,username,sender,recipients,stock_alerts,
            SMTP_secret IS NOT NULL AS has_password FROM mail_settings WHERE id=1')->fetch() ?: null;
        if ($mail) $mail['recipients'] = json_decode($mail['recipients'], true, 512, JSON_THROW_ON_ERROR);
        $telegram = query($db, 'SELECT chat_id,stock_alerts FROM telegram_settings WHERE id=1')->fetch() ?: null;
    }
    $hasLogo = (bool)query($db, 'SELECT 1 FROM farm_brand WHERE id=1')->fetchColumn();
    return ['hasLogo' => $hasLogo, 'theme' => $theme ?: 'light', 'partners' => $partners, 'species' => $species, 'mail' => $mail,
        'telegram' => $telegram, 'sellers' => $sellers];
}

function integrationKey(): string {
    $key = getenv('APP_KEY') ?: '';
    if (!preg_match('/^[0-9a-f]{64}$/iD', $key)) {
        throw new DomainException('Configurá APP_KEY en .env y reconstruí los contenedores para guardar o usar credenciales de integraciones.');
    }
    return hex2bin($key);
}

function protectIntegrationSecret(string $value): string {
    $nonce = random_bytes(12);
    $encrypted = openssl_encrypt($value, 'aes-256-gcm', integrationKey(), OPENSSL_RAW_DATA, $nonce, $tag);
    if ($encrypted === false) throw new RuntimeException('Falló el cifrado de la credencial.');
    return base64_encode($nonce . $tag . $encrypted);
}

function readIntegrationSecret(string $secret): string {
    $raw = base64_decode($secret, true);
    if ($raw === false || strlen($raw) <= 28) throw new RuntimeException('La credencial guardada es inválida.');
    $value = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', integrationKey(), OPENSSL_RAW_DATA,
        substr($raw, 0, 12), substr($raw, 12, 16));
    if ($value === false) throw new DomainException('La credencial guardada no se pudo descifrar. Revisá APP_KEY o guardala de nuevo.');
    return $value;
}

function saveSMTPSettings(PDO $db): void {
    $recipients = [];
    for ($index = 1; $index <= 5; $index++) {
        $email = field('recipient_' . $index, 254, false);
        if ($email === '') continue;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new DomainException('Revisá los correos de notificación.');
        $recipients[strtolower($email)] = $email;
    }
    $host = field('host', 253);
    $port = (int)amount('port', 0, true);
    $encryption = field('encryption', 10);
    $username = field('smtp_username', 254, false);
    $password = $_POST['smtp_password'] ?? '';
    $sender = field('sender', 254);
    $alerts = ($_POST['stock_alerts'] ?? '') === '1';
    if (!(filter_var($host, FILTER_VALIDATE_IP) || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) ||
        $port > 65535 || !in_array($encryption, ['tls', 'ssl', 'none'], true)) {
        throw new DomainException('Revisá el servidor, el puerto y el tipo de conexión SMTP.');
    }
    if (!is_string($password) || strlen($password) > 1024 || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('Revisá el remitente y la contraseña SMTP.');
    }
    if ($alerts && !$recipients) throw new DomainException('Agregá al menos un destinatario para activar las alertas.');
    $previous = query($db, 'SELECT SMTP_secret AS secret FROM mail_settings WHERE id=1 FOR UPDATE')->fetch();
    $secret = match (true) {
        $username === '' => null,
        $password !== '' => protectIntegrationSecret($password),
        default => $previous['secret'] ?? null,
    };
    if ($username !== '' && ($secret === null || $encryption === 'none')) {
        throw new DomainException('Para autenticarte en SMTP ingresá una contraseña y usá STARTTLS o TLS implícito.');
    }
    $values = [$host,$port,$encryption,$username,$secret,$sender,json_encode(array_values($recipients), JSON_THROW_ON_ERROR),$alerts ? 1 : 0];
    query($db, 'INSERT INTO mail_settings (id,host,port,encryption,username,SMTP_secret,sender,recipients,stock_alerts)
        VALUES (1,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
        host=?,port=?,encryption=?,username=?,SMTP_secret=?,sender=?,recipients=?,stock_alerts=?',
        [...$values, ...$values]);
}

function sendNotification(PDO $db, string $subject, string $body, bool $onlyIfEnabled): bool {
    $settings = query($db, 'SELECT * FROM mail_settings WHERE id=1')->fetch();
    if ($onlyIfEnabled && (!$settings || !$settings['stock_alerts'])) return false;
    $recipients = $settings ? json_decode($settings['recipients'], true, 512, JSON_THROW_ON_ERROR) : [];
    if (!$recipients) throw new DomainException('Guardá la configuración SMTP con al menos un destinatario.');
    require_once __DIR__ . '/vendor/autoload.php';
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->Host = filter_var($settings['host'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
        ? '[' . $settings['host'] . ']' : $settings['host'];
    $mail->Port = (int)$settings['port'];
    $mail->SMTPSecure = match ($settings['encryption']) {
        'tls' => PHPMailer::ENCRYPTION_STARTTLS,
        'ssl' => PHPMailer::ENCRYPTION_SMTPS,
        default => '',
    };
    $mail->SMTPAutoTLS = false;
    $mail->Timeout = 5;
    $mail->getSMTPInstance()->Timelimit = 5;
    $mail->SMTPAuth = $settings['username'] !== '';
    if ($mail->SMTPAuth) {
        $mail->Username = $settings['username'];
        $mail->Password = readIntegrationSecret($settings['SMTP_secret']);
    }
    $mail->setFrom($settings['sender'], 'Campo');
    foreach ($recipients as $recipient) $mail->addBCC($recipient);
    $mail->Subject = $subject;
    $mail->Body = $body;
    return $mail->send();
}

function contributionReport(PDO $db, string $month): array {
    if (!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month) || $month > date('Y-m')) {
        throw new DomainException('Elegí un mes válido hasta el mes actual.');
    }
    $start = $month . '-01';
    $end = (new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
    return query($db, 'SELECT c.contributed_on AS date, p.name AS partner, c.amount, c.reason
        FROM contributions c JOIN partners p ON p.id=c.partner_id
        WHERE c.contributed_on >= ? AND c.contributed_on < ? ORDER BY c.contributed_on DESC,c.id DESC',
        [$start,$end])->fetchAll();
}

function csvText(string $text): string {
    return preg_match('/^[\s\p{Cf}]*[=+@\-]/u', $text) ? "'" . $text : $text;
}

function downloadContributions(string $month, array $report): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="aportes-' . substr($month,5,2) . '-' . substr($month,0,4) . '.csv"');
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Fecha', 'Socio', 'Monto (ARS)', 'Motivo'], ';', '"', '', "\r\n");
    foreach ($report as $row) {
        $date = implode('/', array_reverse(explode('-', $row['date'])));
        fputcsv($output, [$date, csvText($row['partner']), str_replace('.', ',', $row['amount']),
            csvText($row['reason'])], ';', '"', '', "\r\n");
    }
    exit;
}
