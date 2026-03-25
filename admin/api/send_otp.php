<?php
require_once __DIR__ . '/../lib/auth.php';
require_auth();
$pdo = db();
header('Content-Type: application/json; charset=utf-8');

try {
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { throw new Exception('Method not allowed'); }
  $docKey = trim((string)($_POST['doc_key'] ?? ''));
  $versionHash = trim((string)($_POST['version_hash'] ?? ''));
  $rawPhone = (string)($_POST['phone'] ?? '');
  $phone = preg_replace('/[^0-9+]/', '', $rawPhone);
  if ($docKey === '' || $versionHash === '' || $phone === '') { throw new Exception('Missing fields'); }

  $otp = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
  $expiresAt = date('Y-m-d H:i:s', time() + 10 * 60);
  $ctx = [
    'user_id' => (int)current_user()['id'],
    'agency_id' => isset(current_user()['agency_id']) ? (int)current_user()['agency_id'] : null,
  ];
  $ins = $pdo->prepare('INSERT INTO document_sign_otp (doc_key, version_hash, phone, otp_code, otp_expires_at, context) VALUES (:k,:v,:p,:c,:e,:ctx)');
  $ins->execute([':k'=>$docKey, ':v'=>$versionHash, ':p'=>$phone, ':c'=>$otp, ':e'=>$expiresAt, ':ctx'=>json_encode($ctx, JSON_UNESCAPED_UNICODE)]);

  // Audit
  $ip = $_SERVER['REMOTE_ADDR'] ?? '';
  $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
  $aud = $pdo->prepare('INSERT INTO document_sign_audit (doc_key, version_hash, phone, event, ip, user_agent, payload) VALUES (:k,:v,:p,\'otp_sent\',:ip,:ua,:pl)');
  $aud->execute([':k'=>$docKey, ':v'=>$versionHash, ':p'=>$phone, ':ip'=>$ip, ':ua'=>$ua, ':pl'=>json_encode(['expires_at'=>$expiresAt], JSON_UNESCAPED_UNICODE)]);

  // Send SMS
  require_once __DIR__ . '/../../app/Sms.php';
  $sms = new SmsService();
  $smsSent = $sms->send($phone, 'Код подтверждения: ' . $otp);
  
  if (!$smsSent) {
    throw new Exception('Не удалось отправить SMS. Пожалуйста, попробуйте позже.');
  }

  echo json_encode(['success'=>true]);
} catch (Throwable $e) {
  http_response_code(400);
  echo json_encode(['success'=>false, 'error'=>$e->getMessage()]);
}


