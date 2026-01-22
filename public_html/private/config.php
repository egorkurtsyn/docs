<?php
// public_html/private/config.php

// Настройки бота
define('BOT_TOKEN', '8320205360:AAH2VuXgKiQ6z06-ABuReOnuThI3xsfxrQA');
define('ADMIN_CHAT_ID', '559808262');

// Настройки безопасности
define('ALLOWED_ORIGINS', [
    'https://составление-документов.рф',
    'https://xn----7sbgbjeacxxfshhcje2bbuos.xn--p1ai',
    'http://localhost'
]);

// Настройки файлов (абсолютные пути)
define('CHAT_HISTORY_FILE', __DIR__ . '/chat_history.json');
define('BOT_STATE_FILE', __DIR__ . '/bot_state.json');
define('WEBHOOK_LOG_FILE', __DIR__ . '/webhook_log.txt');

// Функция для проверки и создания файлов
function ensureFileExists($filename) {
    if (!file_exists($filename)) {
        if ($filename === CHAT_HISTORY_FILE || $filename === BOT_STATE_FILE) {
            file_put_contents($filename, '{}');
        } else {
            file_put_contents($filename, '');
        }
        chmod($filename, 0644);
    }
    
    if (fileperms($filename) & 0x0002) {
        chmod($filename, 0644);
    }
}

// Функция для безопасного сохранения JSON
function safeJsonSave($filename, $data) {
    $temp_file = $filename . '.tmp';
    $result = file_put_contents($temp_file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    
    if ($result !== false) {
        if (rename($temp_file, $filename)) {
            return true;
        } else {
            if (copy($temp_file, $filename)) {
                unlink($temp_file);
                return true;
            }
        }
    }
    
    if (file_exists($temp_file)) {
        unlink($temp_file);
    }
    
    return false;
}
?>