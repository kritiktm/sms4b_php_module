<?php
require_once __DIR__ . '/../lib/auth.php';
require_auth();

if (!role_is('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Access denied']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

try {
    $action = $_GET['action'] ?? 'send';
    
    if ($action === 'save_settings') {
        // Сохранение настроек SMS
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            throw new Exception('Method not allowed');
        }
        
        $token = trim((string)($_POST['token'] ?? ''));
        $sender = trim((string)($_POST['sender'] ?? ''));
        
        if ($token === '' || $sender === '') {
            throw new Exception('Токен и символьное имя обязательны');
        }
        
        // Читаем текущую конфигурацию
        $envPath = dirname(__DIR__, 2) . '/config/env.php';
        if (!is_file($envPath)) {
            throw new Exception('Файл конфигурации не найден');
        }
        
        $configContent = file_get_contents($envPath);
        if ($configContent === false) {
            throw new Exception('Не удалось прочитать файл конфигурации');
        }
        
        // Обновляем токен и отправителя
        $configContent = preg_replace(
            "/('token'\s*=>\s*')[^']*(')/",
            '${1}' . addslashes($token) . '${2}',
            $configContent
        );
        
        $configContent = preg_replace(
            "/('sender'\s*=>\s*')[^']*(')/",
            '${1}' . addslashes($sender) . '${2}',
            $configContent
        );
        
        // Сохраняем файл
        if (file_put_contents($envPath, $configContent) === false) {
            throw new Exception('Не удалось сохранить файл конфигурации');
        }
        
        echo json_encode([
            'success' => true,
            'message' => 'Настройки сохранены успешно'
        ]);
        exit;
    }
    
    
    if ($action === 'test_endpoints') {
        // Тестирование различных endpoint'ов SMS4B
        $envPath = dirname(__DIR__, 2) . '/config/env.php';
        $config = is_file($envPath) ? (require $envPath) : [];
        
        $token = $config['sms']['sms4b']['token'] ?? '';
        $sender = $config['sms']['sms4b']['sender'] ?? '';
        
        $tests = [
            [
                'name' => 'Баланс (GET)',
                'url' => 'https://api.sms4b.ru/v1/balance',
                'method' => 'GET',
                'headers' => [
                    'Authorization: ' . $token
                ],
                'data' => null
            ],
            [
                'name' => 'SMS отправка (правильный формат)',
                'url' => 'https://api.sms4b.ru/v1/sms',
                'method' => 'POST',
                'headers' => [
                    'Content-Type: application/json',
                    'Authorization: ' . $token
                ],
                'data' => json_encode([
                    'sender' => $sender,
                    'messages' => [
                        [
                            'number' => '+79001234567',
                            'text' => 'Test message'
                        ]
                    ]
                ])
            ],
            [
                'name' => 'Список отправителей',
                'url' => 'https://api.sms4b.ru/v1/sms/senders',
                'method' => 'GET',
                'headers' => [
                    'Authorization: ' . $token
                ],
                'data' => null
            ],
            [
                'name' => 'Старый endpoint (для сравнения)',
                'url' => 'https://sms4b.ru/api/v1/sms/send',
                'method' => 'POST',
                'headers' => [
                    'Content-Type: application/json'
                ],
                'data' => json_encode(['test' => true])
            ]
        ];
        
        $results = [];
        
        foreach ($tests as $test) {
            $startTime = microtime(true);
            
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $test['url']);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $test['headers']);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            
            if ($test['method'] === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                if ($test['data']) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $test['data']);
                }
            } else {
                curl_setopt($ch, CURLOPT_HTTPGET, true);
            }
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            
            $duration = round((microtime(true) - $startTime) * 1000, 2);
            
            $status = 'Ошибка';
            $success = false;
            $details = '';
            
            if (!$error) {
                if ($httpCode === 200) {
                    $status = 'Успешно (200)';
                    $success = true;
                    $responseData = json_decode($response, true);
                    if ($responseData) {
                        if (isset($responseData['balance'])) {
                            $details = 'Баланс: ' . $responseData['balance'];
                        } elseif (isset($responseData['data']['id'])) {
                            $details = 'SMS ID: ' . $responseData['data']['id'];
                        } elseif (isset($responseData['senders'])) {
                            $details = 'Отправители: ' . implode(', ', $responseData['senders']);
                        }
                    }
                } elseif ($httpCode === 401) {
                    $status = 'Ошибка авторизации (401)';
                    $responseData = json_decode($response, true);
                    if ($responseData && isset($responseData['detail'])) {
                        $details = $responseData['detail'];
                    }
                } elseif ($httpCode === 400) {
                    $status = 'Ошибка запроса (400)';
                    $responseData = json_decode($response, true);
                    if ($responseData && isset($responseData['detail'])) {
                        $details = $responseData['detail'];
                    }
                } elseif ($httpCode === 409) {
                    $status = 'Конфликт параметров (409)';
                    $responseData = json_decode($response, true);
                    if ($responseData && isset($responseData['detail'])) {
                        $details = $responseData['detail'];
                        // Добавляем детали ошибок валидации если есть
                        if (isset($responseData['errors']) && is_array($responseData['errors'])) {
                            $validationErrors = [];
                            foreach ($responseData['errors'] as $error) {
                                if (isset($error['detail'])) {
                                    $validationErrors[] = $error['detail'];
                                }
                            }
                            if (!empty($validationErrors)) {
                                $details .= ' | Детали: ' . implode('; ', $validationErrors);
                            }
                        }
                    }
                } elseif ($httpCode >= 300 && $httpCode < 400) {
                    $status = 'Редирект (' . $httpCode . ')';
                } else {
                    $status = 'HTTP ' . $httpCode;
                }
            } else {
                $status = 'Ошибка: ' . $error;
            }
            
            $results[] = [
                'endpoint' => $test['name'],
                'success' => $success,
                'status' => $status,
                'duration' => $duration,
                'details' => $details,
                'response' => substr($response, 0, 200),
                'headers_sent' => $test['headers'],
                'token_preview' => isset($test['headers'][1]) ? substr($test['headers'][1], 0, 30) . '...' : 'No auth header'
            ];
        }
        
        echo json_encode(['success' => true, 'results' => $results]);
        exit;
    }
    
    if ($action === 'log') {
        // Чтение лога SMS
        $logFile = dirname(__DIR__, 2) . '/uploads/sms.log';
        
        if (!file_exists($logFile)) {
            echo json_encode(['success' => true, 'log' => 'Лог файл не найден или пуст']);
            exit;
        }
        
        // Читаем последние 100 строк лога
        $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new Exception('Не удалось прочитать лог файл');
        }
        
        // Берем последние 100 строк и переворачиваем (новые сверху)
        $recentLines = array_reverse(array_slice($lines, -100));
        $logContent = implode("\n", $recentLines);
        
        echo json_encode(['success' => true, 'log' => $logContent]);
        exit;
    }
    
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('Method not allowed');
    }
    
    // Отправка тестового SMS
    $phone = trim((string)($_POST['phone'] ?? ''));
    $message = trim((string)($_POST['message'] ?? ''));
    
    if ($phone === '' || $message === '') {
        throw new Exception('Номер телефона и сообщение обязательны');
    }
    
    // Валидация номера - только цифры и +
    $validPhone = preg_replace('/[^0-9+]/', '', $phone);
    if (strlen($validPhone) < 10) {
        throw new Exception('Некорректный формат номера телефона');
    }
    
    // Ограничение длины сообщения
    if (mb_strlen($message) > 160) {
        throw new Exception('Сообщение слишком длинное (максимум 160 символов)');
    }
    
    // Отправляем SMS
    require_once dirname(__DIR__, 2) . '/app/Sms.php';
    $sms = new SmsService();
    
    $startTime = microtime(true);
    $result = $sms->send($validPhone, $message);
    $duration = round((microtime(true) - $startTime) * 1000, 2);
    
    // Читаем последнюю строку лога для диагностики
    $logFile = dirname(__DIR__, 2) . '/uploads/sms.log';
    $lastLogLine = '';
    if (file_exists($logFile)) {
        $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines && count($lines) > 0) {
            $lastLogLine = end($lines);
        }
    }
    
    // Логируем тестовую отправку
    $logEntry = date('Y-m-d H:i:s') . "\tTEST\t" . $validPhone . "\t" . ($result ? 'SUCCESS' : 'FAILED') . "\t" . $message . "\tDURATION=" . $duration . "ms\n";
    @file_put_contents($logFile, $logEntry, FILE_APPEND | LOCK_EX);
    
    // Анализируем результат
    $details = "Время выполнения: {$duration}ms";
    $diagnostics = '';
    
    if (!$result && strpos($lastLogLine, 'FAIL') !== false) {
        if (strpos($lastLogLine, 'Document Moved') !== false) {
            $diagnostics = "⚠️ SMS4B возвращает редирект - проверьте учетные данные и баланс аккаунта";
        } elseif (strpos($lastLogLine, 'invalid number') !== false) {
            $diagnostics = "⚠️ Неверный формат номера телефона";
        } elseif (strpos($lastLogLine, 'message is denied') !== false) {
            $diagnostics = "⚠️ Сообщение заблокировано провайдером";
        } elseif (strpos($lastLogLine, 'HTTP=409') !== false) {
            $diagnostics = "⚠️ Ошибка валидации параметров (409) - возможно, дублирующаяся рассылка или неверный формат данных";
            if (strpos($lastLogLine, 'DUPLICATE=YES') !== false) {
                $diagnostics .= ". ОБНАРУЖЕНО: повторное сообщение на тот же номер.";
            }
            if (strpos($lastLogLine, 'VALIDATION_ERRORS=') !== false) {
                $diagnostics .= ". Проверьте полные детали в логе.";
            }
        } elseif (strpos($lastLogLine, 'HTTP=401') !== false) {
            $diagnostics = "⚠️ Ошибка авторизации (401) - проверьте токен SMS4B";
        } else {
            $diagnostics = "⚠️ Ошибка отправки - проверьте лог для деталей";
        }
    }
    
    echo json_encode([
        'success' => $result,
        'details' => $details,
        'diagnostics' => $diagnostics,
        'log_line' => $lastLogLine
    ]);
    
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false, 
        'error' => $e->getMessage()
    ]);
}
?>
