<?php
declare(strict_types=1);

function telegramTokenInput(): string {
    $token = field('bot_token', 150, false);
    if ($token !== '' && !preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $token)) {
        throw new DomainException('Ingresá el token que te entregó BotFather.');
    }
    return $token;
}

function saveTelegramSettings(PDO $db): void {
    $chatId = field('chat_id', 17);
    if (!preg_match('/^-?[1-9]\d{0,15}$/D', $chatId)) {
        throw new DomainException('Ingresá el ID numérico del chat, incluido el signo menos si corresponde.');
    }
    $token = telegramTokenInput();
    $alerts = ($_POST['stock_alerts'] ?? '') === '1' ? 1 : 0;
    if ($token === '') {
        if (!query($db, 'SELECT id FROM telegram_settings WHERE id=1 FOR UPDATE')->fetchColumn()) {
            throw new DomainException('Ingresá el token de Telegram.');
        }
        query($db, 'UPDATE telegram_settings SET chat_id=?,stock_alerts=? WHERE id=1', [$chatId,$alerts]);
        return;
    }
    $secret = protectIntegrationSecret($token);
    query($db, 'INSERT INTO telegram_settings (id,chat_id,token_secret,stock_alerts) VALUES (1,?,?,?)
        ON DUPLICATE KEY UPDATE chat_id=?,token_secret=?,stock_alerts=?', [$chatId,$secret,$alerts,$chatId,$secret,$alerts]);
}

function telegramRequest(string $token, string $method, array $params): array {
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nConnection: close\r\n",
        'content' => json_encode($params, JSON_THROW_ON_ERROR),
        'timeout' => 5,
        'ignore_errors' => true,
        'follow_location' => 0,
    ]]);
    // La URL contiene el token. Un fallo de red no debe volcarla al log.
    $response = @file_get_contents('https://api.telegram.org/bot' . $token . '/' . $method, false, $context, 0, 1048576);
    $data = $response === false ? null : json_decode($response, true);
    if (($data['ok'] ?? false) === true && is_array($data['result'] ?? null)) return $data['result'];
    throw new DomainException(match ($data['error_code'] ?? null) {
        401, 404 => 'Telegram rechazó el token. Revisalo en BotFather.',
        409 => 'El bot está conectado por webhook o a otro servicio. Ingresá el ID del chat manualmente.',
        429 => 'Telegram está limitando las solicitudes. Volvé a probar en unos minutos.',
        400, 403 => 'Telegram rechazó el chat. Iniciá la conversación con el bot o revisá sus permisos en el grupo.',
        default => 'No se pudo contactar con Telegram. Revisá la conexión e intentá de nuevo.',
    });
}

function findTelegramChats(PDO $db): array {
    $token = telegramTokenInput();
    if ($token === '') {
        $secret = query($db, 'SELECT token_secret FROM telegram_settings WHERE id=1')->fetchColumn();
        if (!$secret) throw new DomainException('Ingresá primero el token del bot.');
        $token = readIntegrationSecret($secret);
    }
    $updates = telegramRequest($token, 'getUpdates', ['limit' => 100, 'timeout' => 0]);
    $chats = [];
    foreach ($updates as $update) {
        $chat = $update['message']['chat'] ?? $update['channel_post']['chat'] ?? null;
        if (!isset($chat['id'])) continue;
        $name = $chat['title'] ?? trim(($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? ''));
        $chats[(string)$chat['id']] = ['id' => (string)$chat['id'], 'name' => $name ?: ($chat['username'] ?? 'Chat')];
    }
    return array_values($chats);
}

function sendTelegramNotification(PDO $db, string $text, bool $onlyIfEnabled): void {
    $settings = query($db, 'SELECT chat_id,token_secret,stock_alerts FROM telegram_settings WHERE id=1')->fetch();
    if ($onlyIfEnabled && (!$settings || !$settings['stock_alerts'])) return;
    if (!$settings) throw new DomainException('Guardá primero el token y el chat de Telegram.');
    telegramRequest(readIntegrationSecret($settings['token_secret']), 'sendMessage', [
        'chat_id' => (int)$settings['chat_id'],
        'text' => $text,
    ]);
}
