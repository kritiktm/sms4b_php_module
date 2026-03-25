<?php
require_once __DIR__ . '/../app/db.php';
require_once __DIR__ . '/../app/Sms.php';
header('Content-Type: application/json; charset=utf-8');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { throw new Exception('Method not allowed'); }
    $pdo = db();

    $docKey = trim((string)($_POST['doc_key'] ?? ''));
    $versionHash = trim((string)($_POST['version_hash'] ?? ''));
    $actor = strtolower(trim((string)($_POST['actor'] ?? ''))); // 'client' | 'agent'
    $clientId = isset($_POST['client_id']) ? (int)$_POST['client_id'] : 0;
    $userId = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
    if ($docKey === '' || $versionHash === '' || ($actor !== 'client' && $actor !== 'agent')) {
        throw new Exception('Missing or invalid fields');
    }

    // Resolve phone from DB depending on actor
    $phone = '';
    if ($actor === 'agent') {
        if ($userId <= 0) { throw new Exception('user_id required for agent'); }
        $st = $pdo->prepare('SELECT phone, status FROM users WHERE id=:id');
        $st->execute([':id'=>$userId]);
        $u = $st->fetch();
        if (!$u) { throw new Exception('Agent not found'); }
        if (($u['status'] ?? '') !== 'active') { throw new Exception('Agent not active'); }
        $phone = (string)($u['phone'] ?? '');
    } else {
        if ($clientId <= 0) { throw new Exception('client_id required for client'); }
        // Determine phone column dynamically like tourists API
        $cols = $pdo->query('SHOW COLUMNS FROM clients')->fetchAll(PDO::FETCH_COLUMN, 0);
        $candidateCols = ['phone','mobile','tel','phone1'];
        $colPhone = null;
        foreach ($candidateCols as $c) { if (in_array($c, $cols, true)) { $colPhone = $c; break; } }
        if ($colPhone) {
            $st = $pdo->prepare("SELECT `$colPhone` AS phone FROM clients WHERE id=:id");
            $st->execute([':id'=>$clientId]);
            $c = $st->fetch();
            $phone = (string)($c['phone'] ?? '');
        } else {
            throw new Exception('Client phone field not found');
        }
    }

    $phone = preg_replace('/[^0-9+]/', '', $phone);
    if ($phone === '') { throw new Exception('Phone not set in system'); }
    
    // Определяем тип подписанта
    $signerType = $actor === 'agent' ? 'agent' : 'client';
    
    // Проверяем, не подписан ли уже договор этим типом подписанта
    try {
        $checkSigned = $pdo->prepare('SELECT id, signature_date, client_name, signer_type FROM contract_signatures WHERE doc_key=:k AND version_hash=:v AND signer_type=:st LIMIT 1');
        $checkSigned->execute([':k'=>$docKey, ':v'=>$versionHash, ':st'=>$signerType]);
        $existingSignature = $checkSigned->fetch();
        
        if ($existingSignature) {
            $signerTypeText = $signerType === 'agent' ? 'агентом' : 'клиентом';
            throw new Exception('Договор уже подписан ' . $signerTypeText . ' ' . date('d.m.Y H:i', strtotime($existingSignature['signature_date'])) . '. Повторная отправка SMS невозможна.');
        }
    } catch (PDOException $e) {
        // Таблица может не существовать - игнорируем ошибку
        if (strpos($e->getMessage(), "doesn't exist") === false) {
            throw $e;
        }
    }

    $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $expiresAt = date('Y-m-d H:i:s', time() + 10 * 60);

    $ctx = [
        'actor' => $actor,
        'client_id' => $clientId ?: null,
        'user_id' => $userId ?: null,
    ];
    $ins = $pdo->prepare('INSERT INTO document_sign_otp (doc_key, version_hash, phone, otp_code, otp_expires_at, context) VALUES (:k,:v,:p,:c,:e,:ctx)');
    $ins->execute([':k'=>$docKey, ':v'=>$versionHash, ':p'=>$phone, ':c'=>$otp, ':e'=>$expiresAt, ':ctx'=>json_encode($ctx, JSON_UNESCAPED_UNICODE)]);

    // Audit
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
    $aud = $pdo->prepare('INSERT INTO document_sign_audit (doc_key, version_hash, phone, event, ip, user_agent, payload) VALUES (:k,:v,:p,\'otp_sent\',:ip,:ua,:pl)');
    $aud->execute([':k'=>$docKey, ':v'=>$versionHash, ':p'=>$phone, ':ip'=>$ip, ':ua'=>$ua, ':pl'=>json_encode(['expires_at'=>$expiresAt,'actor'=>$actor], JSON_UNESCAPED_UNICODE)]);

    $sms = new SmsService();
    $smsSent = $sms->send($phone, 'Код подтверждения: ' . $otp);
    
    if (!$smsSent) {
        throw new Exception('Не удалось отправить SMS. Обратитесь к администратору или попробуйте позже.');
    }

    echo json_encode(['success'=>true]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success'=>false, 'error'=>$e->getMessage()]);
}


