<?php
// telegram_bot.php
header('Content-Type: application/json; charset=utf-8');

// =============================================================================
// ПОДКЛЮЧЕНИЕ КОНФИГУРАЦИИ
// =============================================================================

// Подключаем конфигурацию из public_html/private/
require_once __DIR__ . '/private/config.php';

// =============================================================================
// НАСТРОЙКА CORS
// =============================================================================
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ALLOWED_ORIGINS)) {
    header('Access-Control-Allow-Origin: ' . $origin);
} else {
    header('Access-Control-Allow-Origin: https://составление-документов.рф');
}

header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Max-Age: 86400');

// =============================================================================
// ФУНКЦИИ БЕЗОПАСНОСТИ
// =============================================================================

// Защита от CSRF (базовая)
function verifyRequest() {
    // Проверяем Origin/Referer
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    
    $allowed = false;
    foreach (ALLOWED_ORIGINS as $allowed_origin) {
        if (strpos($origin, $allowed_origin) === 0 || strpos($referer, $allowed_origin) === 0) {
            $allowed = true;
            break;
        }
    }
    
    return $allowed;
}

// Создаем файлы если их нет с проверкой безопасности
ensureFileExists(CHAT_HISTORY_FILE);
ensureFileExists(BOT_STATE_FILE);

// =============================================================================
// ФУНКЦИИ ДЛЯ РАБОТЫ С TELEGRAM
// =============================================================================

// Функция для отправки сообщения в Telegram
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
            'timeout' => 10 // таймаут 10 секунд
        ]
    ];
    
    $context = stream_context_create($options);
    $result = @file_get_contents($url, false, $context);
    
    return $result !== false;
}

// Функция для сохранения сообщения в историю с валидацией
function saveMessageToHistory($user_id, $message, $is_bot = false) {
    // Валидация входных данных
    $user_id = substr(trim($user_id), 0, 100); // ограничиваем длину
    $message = substr(trim($message), 0, 4000); // ограничиваем длину сообщения
    
    if (empty($user_id) || empty($message)) {
        error_log("Invalid data for saveMessageToHistory: user_id=$user_id, message=" . substr($message, 0, 50));
        return false;
    }
    
    try {
        $history = [];
        if (file_exists(CHAT_HISTORY_FILE)) {
            $content = file_get_contents(CHAT_HISTORY_FILE);
            $history = json_decode($content, true) ?: [];
        }
        
        // Ограничиваем размер истории для пользователя
        if (!isset($history[$user_id])) {
            $history[$user_id] = [];
        }
        
        $history[$user_id][] = [
            'message' => $message,
            'is_bot' => $is_bot,
            'timestamp' => time(),
            'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown'
        ];
        
        // Сохраняем только последние 50 сообщений
        if (count($history[$user_id]) > 50) {
            $history[$user_id] = array_slice($history[$user_id], -50);
        }
        
        // Безопасное сохранение
        return safeJsonSave(CHAT_HISTORY_FILE, $history);
        
    } catch (Exception $e) {
        error_log("Error saving message: " . $e->getMessage());
        return false;
    }
}

// Функция для получения истории чата
function getChatHistory($user_id) {
    // Валидация user_id
    $user_id = substr(trim($user_id), 0, 100);
    
    if (empty($user_id)) {
        return [];
    }
    
    if (!file_exists(CHAT_HISTORY_FILE)) {
        return [];
    }
    
    try {
        $content = file_get_contents(CHAT_HISTORY_FILE);
        $history = json_decode($content, true) ?: [];
        return $history[$user_id] ?? [];
    } catch (Exception $e) {
        error_log("Error reading history: " . $e->getMessage());
        return [];
    }
}

// =============================================================================
// ОБРАБОТКА ЗАПРОСОВ
// =============================================================================

// Обработка OPTIONS запроса (для CORS)
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Проверяем безопасность запроса для POST запросов
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifyRequest()) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied']);
    exit();
}

// Основная логика обработки запросов
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    
    if (!$input) {
        echo json_encode(['error' => 'Invalid JSON']);
        exit();
    }
    
    // Логируем запрос (без чувствительных данных)
    error_log("Telegram bot API request: " . ($input['action'] ?? 'unknown'));
    
    if (isset($input['action'])) {
        switch ($input['action']) {
            case 'send_message':
                $user_id = $input['user_id'] ?? 'guest_' . time();
                $message = trim($input['message'] ?? '');
                
                // Валидация данных
                if (empty($message)) {
                    echo json_encode(['success' => false, 'error' => 'Empty message']);
                    break;
                }
                
                if (strlen($message) > 4000) {
                    echo json_encode(['success' => false, 'error' => 'Message too long']);
                    break;
                }
                
                // Сохраняем сообщение пользователя
                $saveResult = saveMessageToHistory($user_id, $message, false);
                
                if (!$saveResult) {
                    echo json_encode(['success' => false, 'error' => 'Failed to save message']);
                    break;
                }
                
                // Отправляем в Telegram админу
                $telegram_message = "💬 Новое сообщение из чата на сайте\n\n";
                $telegram_message .= "👤 Пользователь: " . $user_id . "\n";
                $telegram_message .= "📝 Сообщение: " . $message . "\n";
                $telegram_message .= "⏰ Время: " . date('Y-m-d H:i:s');
                
                $keyboard = [
                    'inline_keyboard' => [
                        [
                            [
                                'text' => '📨 Ответить',
                                'callback_data' => 'reply_' . $user_id
                            ]
                        ]
                    ]
                ];
                
                $telegramResult = sendTelegramMessage(ADMIN_CHAT_ID, $telegram_message, json_encode($keyboard));
                
                echo json_encode([
                    'success' => $telegramResult,
                    'user_id' => $user_id
                ]);
                break;
                
            case 'get_messages':
                $user_id = $input['user_id'] ?? '';
                if (empty($user_id)) {
                    echo json_encode(['messages' => []]);
                } else {
                    $history = getChatHistory($user_id);
                    echo json_encode(['messages' => $history]);
                }
                break;
                
            case 'send_contact_form':
                $name = trim($input['name'] ?? '');
                $phone = trim($input['phone'] ?? '');
                $email = trim($input['email'] ?? '');
                $task = trim($input['task'] ?? '');
                $serviceType = trim($input['serviceType'] ?? '');
                
                // Валидация обязательных полей
                if (empty($name) || empty($phone)) {
                    echo json_encode(['success' => false, 'error' => 'Имя и телефон обязательны для заполнения']);
                    break;
                }
                
                // Ограничение длины полей
                $name = substr($name, 0, 100);
                $phone = substr($phone, 0, 20);
                $email = substr($email, 0, 100);
                $task = substr($task, 0, 2000);
                $serviceType = substr($serviceType, 0, 100);
                
                // Формируем сообщение для Telegram
                $message = "📋 <b>НОВАЯ ЗАЯВКА С САЙТА</b>\n\n";
                $message .= "👤 <b>Имя:</b> " . htmlspecialchars($name) . "\n";
                $message .= "📞 <b>Телефон:</b> " . htmlspecialchars($phone) . "\n";
                
                if (!empty($email)) {
                    $message .= "📧 <b>Email:</b> " . htmlspecialchars($email) . "\n";
                }
                
                if (!empty($serviceType)) {
                    $message .= "🎯 <b>Услуга:</b> " . htmlspecialchars($serviceType) . "\n";
                }
                
                $message .= "\n📝 <b>Задача:</b>\n" . htmlspecialchars($task) . "\n\n";
                $message .= "⏰ <b>Время:</b> " . date('d.m.Y H:i:s');
                $message .= "\n🌐 <b>IP:</b> " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
                
                $success = sendTelegramMessage(ADMIN_CHAT_ID, $message);
                
                if ($success) {
                    echo json_encode([
                        'success' => true, 
                        'message' => '✅ Заявка отправлена! Мы свяжемся с вами в течение 15 минут.'
                    ]);
                } else {
                    echo json_encode([
                        'success' => false, 
                        'error' => '❌ Ошибка отправки. Пожалуйста, позвоните нам по телефону +7 (986) 244-57-33'
                    ]);
                }
                break;
                
            default:
                echo json_encode(['error' => 'Unknown action']);
        }
    } else {
        echo json_encode(['error' => 'No action specified']);
    }
} else if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Для тестирования - возвращаем минимальную информацию
    echo json_encode([
        'status' => 'online',
        'service' => 'Telegram Bot API',
        'timestamp' => date('Y-m-d H:i:s'),
        'version' => '1.0'
    ]);
} else {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
}
?>