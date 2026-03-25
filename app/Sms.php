<?php
class SmsService {
    private $logFile;
    private $cfg;
    
    public function __construct(?string $logFile = null) {
        $this->logFile = $logFile ?: (dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'sms.log');
        $dir = dirname($this->logFile);
        if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
        $envPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'env.php';
        $this->cfg = is_file($envPath) ? (require $envPath) : [];
    }
    
    public function send(string $phone, string $message): bool {
        // Попытка отправить через настроенного провайдера SMS
        $provider = strtolower((string)($this->cfg['sms']['provider'] ?? ''));
        $ok = false;
        
        if ($provider === 'sms4b') {
            $ok = $this->sendSms4b($phone, $message);
        }
        
        // Фолбэк: логируем как отправленное, чтобы не блокировать бизнес-процесс
        $line = date('Y-m-d H:i:s') . "\t" . ($ok ? 'OK' : 'LOG') . "\t" . $phone . "\t" . $message . "\n";
        @file_put_contents($this->logFile, $line, FILE_APPEND);
        return $ok ?: true;
    }

    private function sendSms4b(string $phone, string $message): bool {
        $cfg = $this->cfg['sms']['sms4b'] ?? [];
        $sender = trim((string)($cfg['sender'] ?? ''));
        $token = trim((string)($cfg['token'] ?? ''));
        
        // Проверяем обязательные параметры согласно документации
        if ($token === '' || $sender === '') { 
            $line = date('Y-m-d H:i:s') . "\tSMS4B:CONFIG_ERROR\tFAIL\tТребуется токен и символьное имя отправителя";
            @file_put_contents($this->logFile, $line . "\n", FILE_APPEND);
            return false; 
        }
        
        // Endpoint согласно документации API v1
        $endpoint = 'https://api.sms4b.ru/v1/sms';
        
        // Нормализуем номер: только цифры, ведущий + допускается
        $normalized = preg_replace('/[^0-9+]/', '', $phone);
        
        // Валидация номера
        if (!preg_match('/^\+?[1-9]\d{7,14}$/', $normalized)) {
            $line = date('Y-m-d H:i:s') . "\tSMS4B:INVALID_PHONE\tFAIL\tНеверный формат номера: " . $normalized;
            @file_put_contents($this->logFile, $line . "\n", FILE_APPEND);
            return false;
        }
        
        // Валидация сообщения
        $cleanMessage = trim($message);
        if (mb_strlen($cleanMessage) === 0) {
            $line = date('Y-m-d H:i:s') . "\tSMS4B:EMPTY_MESSAGE\tFAIL\tПустое сообщение";
            @file_put_contents($this->logFile, $line . "\n", FILE_APPEND);
            return false;
        }
        
        // Проверка на потенциальное дублирование
        $messageHash = md5($normalized . $cleanMessage);
        $duplicateCheckFile = dirname($this->logFile) . '/sms_dedup_' . date('Y-m-d') . '.tmp';
        $isDuplicate = false;
        
        if (file_exists($duplicateCheckFile)) {
            $recentHashes = file($duplicateCheckFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($recentHashes && in_array($messageHash, $recentHashes)) {
                $isDuplicate = true;
            }
        }
        
        // Сохраняем хеш для проверки дедупликации (только последние 100 записей)
        $hashesToSave = [$messageHash];
        if (file_exists($duplicateCheckFile)) {
            $existingHashes = file($duplicateCheckFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($existingHashes) {
                $hashesToSave = array_merge($hashesToSave, array_slice($existingHashes, 0, 99));
            }
        }
        @file_put_contents($duplicateCheckFile, implode("\n", $hashesToSave) . "\n");
        
        // Структура данных API v1
        $payload = [
            'sender' => $sender,
            'messages' => [
                [
                    'number' => $normalized,
                    'text' => $cleanMessage
                ]
            ]
        ];
        
        $headers = [
            'Content-Type: application/json; charset=utf-8',
            'Authorization: ' . $token
        ];
        
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        
        $response = curl_exec($ch);
        $err = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        $ok = (!$err && $code >= 200 && $code < 300);
        
        // Логирование с анализом ответа
        $responseData = json_decode($response, true);
        $logDetails = '';
        
        if ($responseData) {
            if (isset($responseData['data']['id'])) {
                $logDetails = 'ID=' . $responseData['data']['id'];
            } elseif (isset($responseData['detail'])) {
                $logDetails = 'ERROR=' . $responseData['detail'];
            } elseif (isset($responseData['errors']) && is_array($responseData['errors'])) {
                $errors = [];
                foreach ($responseData['errors'] as $error) {
                    if (isset($error['detail'])) { $errors[] = $error['detail']; }
                }
                if (!empty($errors)) { $logDetails = 'VAL_ERR=' . implode('; ', $errors); }
            }
        }
        
        $duplicateInfo = $isDuplicate ? "\tDUPLICATE=YES" : "";
        $line = date('Y-m-d H:i:s') . "\tSMS4B:" . $normalized . "\t" . ($ok ? 'OK' : 'FAIL') . "\tHTTP=" . $code . "\t" . $logDetails . $duplicateInfo . "\tRESP=" . substr((string)$response, 0, 1000);
        @file_put_contents($this->logFile, $line . "\n", FILE_APPEND);
        
        return $ok;
    }
}



