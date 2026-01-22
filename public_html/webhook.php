<?php
// webhook.php - исправленная версия
header('Content-Type: application/json; charset=utf-8');

// =============================================================================
// ПОДКЛЮЧЕНИЕ КОНФИГУРАЦИИ
// =============================================================================
require_once __DIR__ . '/private/config.php';

// =============================================================================
// ФУНКЦИИ
// =============================================================================

// Логирование
function logWebhook($message) {
    $log_entry = date('Y-m-d H:i:s') . ' - ' . $message . "\n";
    file_put_contents(WEBHOOK_LOG_FILE, $log_entry, FILE_APPEND | LOCK_EX);
}

// Проверка IP Telegram
function isTelegramIP($ip) {
    $telegram_ips = [
        '149.154.160.0/20',
        '91.108.4.0/22'
    ];
    
    foreach ($telegram_ips as $range) {
        if (ipInRange($ip, $range)) {
            return true;
        }
    }
    return false;
}

function ipInRange($ip, $range) {
    if (strpos($range, '/') === false) {
        $range .= '/32';
    }
    
    list($range, $netmask) = explode('/', $range, 2);
    $range_decimal = ip2long($range);
    $ip_decimal = ip2long($ip);
    $wildcard_decimal = pow(2, (32 - $netmask)) - 1;
    $netmask_decimal = ~ $wildcard_decimal;
    
    return (($ip_decimal & $netmask_decimal) == ($range_decimal & $netmask_decimal));
}

// Функция для отправки сообщения
function sendTelegramMessage($chat_id, $message, $reply_markup = null) {
    $data = [
        'chat_id' => $chat_id,
        'text' => $message,
        'parse_mode' => 'HTML'
    ];
    
    if ($reply_markup) {
        $data['reply_markup'] = $reply_markup;
    }
    
    $url = 'https://api.telegram.org/bot' . BOT_TOKEN . '/sendMessage';
    
    $options = [
        'http' => [
            'header' => "Content-type: application/x-www-form-urlencoded\r\n",
            'method' => 'POST',
            'content' => http_build_query($data),
            'timeout' => 5
        ]
    ];
    
    $context = stream_context_create($options);
    $result = @file_get_contents($url, false, $context);
    
    return $result;
}

// Функция для сохранения сообщения бота
function saveBotMessage($user_id, $message) {
    $user_id = substr(trim($user_id), 0, 100);
    $message = substr(trim($message), 0, 4000);
    
    if (empty($user_id) || empty($message)) {
        return false;
    }
    
    try {
        $history = [];
        if (file_exists(CHAT_HISTORY_FILE)) {
            $content = file_get_contents(CHAT_HISTORY_FILE);
            $history = json_decode($content, true) ?: [];
        }
        
        if (!isset($history[$user_id])) {
            $history[$user_id] = [];
        }
        
        $history[$user_id][] = [
            'message' => $message,
            'is_bot' => true,
            'timestamp' => time()
        ];
        
        // Сохраняем только последние 50 сообщений
        if (count($history[$user_id]) > 50) {
            $history[$user_id] = array_slice($history[$user_id], -50);
        }
        
        $result = safeJsonSave(CHAT_HISTORY_FILE, $history);
        return $result !== false;
    } catch (Exception $e) {
        logWebhook("Error saving bot message: " . $e->getMessage());
        return false;
    }
}

// Функции для работы с состояниями
function getBotState($chat_id) {
    if (!file_exists(BOT_STATE_FILE)) {
        return null;
    }
    
    try {
        $state = json_decode(file_get_contents(BOT_STATE_FILE), true);
        return $state[$chat_id] ?? null;
    } catch (Exception $e) {
        logWebhook("Error reading bot state: " . $e->getMessage());
        return null;
    }
}

function setBotState($chat_id, $data) {
    $state = [];
    if (file_exists(BOT_STATE_FILE)) {
        try {
            $state = json_decode(file_get_contents(BOT_STATE_FILE), true) ?: [];
        } catch (Exception $e) {
            logWebhook("Error reading state file: " . $e->getMessage());
        }
    }
    
    $state[$chat_id] = [
        'waiting_reply_for' => $data['waiting_reply_for'] ?? null,
        'timestamp' => time()
    ];
    
    // Очищаем старые состояния (старше 1 часа)
    foreach ($state as $state_chat_id => $state_data) {
        if (isset($state_data['timestamp']) && (time() - $state_data['timestamp']) > 3600) {
            unset($state[$state_chat_id]);
        }
    }
    
    return safeJsonSave(BOT_STATE_FILE, $state);
}

function clearBotState($chat_id) {
    if (!file_exists(BOT_STATE_FILE)) {
        return;
    }
    
    try {
        $state = json_decode(file_get_contents(BOT_STATE_FILE), true) ?: [];
        unset($state[$chat_id]);
        safeJsonSave(BOT_STATE_FILE, $state);
    } catch (Exception $e) {
        logWebhook("Error clearing bot state: " . $e->getMessage());
    }
}

// =============================================================================
// ОСНОВНАЯ ЛОГИКА
// =============================================================================

// Создаем файлы если их нет
ensureFileExists(CHAT_HISTORY_FILE);
ensureFileExists(BOT_STATE_FILE);
ensureFileExists(WEBHOOK_LOG_FILE);

// Получаем входящее обновление
$input = file_get_contents('php://input');
$update = json_decode($input, true);

// Логируем входящий запрос
logWebhook("Incoming update from: " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));

// Проверяем, что запрос от Telegram
$client_ip = $_SERVER['REMOTE_ADDR'] ?? '';
if (!isTelegramIP($client_ip)) {
    logWebhook("Unauthorized IP: " . $client_ip);
    header('HTTP/1.0 403 Forbidden');
    echo json_encode(['error' => 'Access denied']);
    exit();
}

// Обработка входящего сообщения
if (isset($update['message'])) {
    $message = $update['message'];
    $chat_id = $message['chat']['id'];
    $text = $message['text'] ?? '';
    
    logWebhook("Message from chat $chat_id: " . substr($text, 0, 100));
    
    // Проверяем, что сообщение от админа
    if ($chat_id != ADMIN_CHAT_ID) {
        logWebhook("Unauthorized chat attempt: $chat_id");
        echo 'OK';
        exit();
    }
    
    // Проверяем состояние бота
    $state = getBotState($chat_id);
    
    if ($state && isset($state['waiting_reply_for'])) {
        // Бот ожидает ответ для пользователя
        $user_id = $state['waiting_reply_for'];
        
        if (!empty($text)) {
            // Сохраняем ответ бота в историю
            $saved = saveBotMessage($user_id, $text);
            
            if ($saved) {
                sendTelegramMessage($chat_id, "✅ Ответ отправлен пользователю: " . $user_id);
                logWebhook("Reply sent to user: $user_id");
            } else {
                sendTelegramMessage($chat_id, "❌ Ошибка при сохранении ответа");
                logWebhook("Error saving reply for user: $user_id");
            }
            
            // Очищаем состояние
            clearBotState($chat_id);
        } else {
            sendTelegramMessage($chat_id, "❌ Сообщение не может быть пустым");
        }
    } else {
        // Обычное сообщение - проверяем команды
        if (strpos($text, '/start') === 0 || strpos($text, '/help') === 0) {
            $help_text = "🤖 <b>Бот поддержки сайта</b>\n\n";
            $help_text .= "📨 <b>Как ответить пользователю:</b>\n";
            $help_text .= "1. Нажмите кнопку '📨 Ответить' под сообщением пользователя\n";
            $help_text .= "2. Или используйте команду:\n";
            $help_text .= "<code>/reply user_id ваш_текст</code>\n\n";
            $help_text .= "📊 <b>Статус:</b> Бот активен ✅";
            
            sendTelegramMessage($chat_id, $help_text);
        } else if (strpos($text, '/reply ') === 0) {
            $parts = explode(' ', $text, 3);
            if (count($parts) >= 3) {
                $user_id = $parts[1];
                $reply_message = $parts[2];
                
                // Валидация user_id
                if (preg_match('/^(user_|guest_)/', $user_id)) {
                    $saved = saveBotMessage($user_id, $reply_message);
                    
                    if ($saved) {
                        sendTelegramMessage($chat_id, "✅ Ответ отправлен пользователю: " . $user_id);
                        logWebhook("Manual reply sent to user: $user_id");
                    } else {
                        sendTelegramMessage($chat_id, "❌ Ошибка при сохранении ответа");
                    }
                } else {
                    sendTelegramMessage($chat_id, "❌ Неверный формат user_id");
                }
            } else {
                sendTelegramMessage($chat_id, "❌ Формат: /reply user_id сообщение");
            }
        } else if (!empty($text) && !str_starts_with($text, '/')) {
            // Неизвестная команда
            sendTelegramMessage($chat_id, "ℹ️ Используйте /help для справки");
        }
    }
}

// Обработка callback-запросов (кнопки)
if (isset($update['callback_query'])) {
    $callback = $update['callback_query'];
    $data = $callback['data'];
    $chat_id = $callback['message']['chat']['id'];
    
    logWebhook("Callback from chat $chat_id: $data");
    
    // Проверяем, что callback от админа
    if ($chat_id != ADMIN_CHAT_ID) {
        logWebhook("Unauthorized callback attempt: $chat_id");
        echo 'OK';
        exit();
    }
    
    if (strpos($data, 'reply_') === 0) {
        $user_id = substr($data, 6);
        
        // Валидация user_id
        if (preg_match('/^(user_|guest_)/', $user_id)) {
            // Сохраняем состояние - ожидаем ответ для этого пользователя
            setBotState($chat_id, [
                'waiting_reply_for' => $user_id
            ]);
            
            $response = "💬 <b>Ответ пользователю:</b> " . $user_id . "\n\n";
            $response .= "Введите ваш ответ:";
            
            sendTelegramMessage($chat_id, $response);
            
            // Подтверждаем callback
            $callback_data = [
                'callback_query_id' => $callback['id'],
                'text' => 'Готов к ответу пользователю ' . $user_id
            ];
            
            $url = 'https://api.telegram.org/bot' . BOT_TOKEN . '/answerCallbackQuery';
            $options = [
                'http' => [
                    'header' => "Content-type: application/x-www-form-urlencoded\r\n",
                    'method' => 'POST',
                    'content' => http_build_query($callback_data)
                ]
            ];
            
            $context = stream_context_create($options);
            @file_get_contents($url, false, $context);
            
            logWebhook("Set reply state for user: $user_id");
        } else {
            sendTelegramMessage($chat_id, "❌ Неверный формат user_id");
        }
    }
}

echo 'OK';
?>