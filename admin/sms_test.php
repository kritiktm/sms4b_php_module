<?php
require_once __DIR__ . '/lib/auth.php';
require_auth();

if (!role_is('admin')) {
    header('Location: /admin/login.php');
    exit;
}

$pdo = db();

// Загружаем конфигурацию
$envPath = dirname(__DIR__) . '/config/env.php';
$config = is_file($envPath) ? (require $envPath) : [];
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <?php include __DIR__ . '/partials/head.php'; ?>
    <title>Тест SMS - TravelTask</title>
    <style>
        .sms-test-container {
            max-width: 800px;
            margin: 0 auto;
        }
        .log-container {
            max-height: 400px;
            overflow-y: auto;
            background: var(--bs-gray-100);
            border: 1px solid var(--bs-border-color);
            border-radius: 0.375rem;
            padding: 1rem;
            font-family: 'Courier New', monospace;
            font-size: 0.875rem;
            white-space: pre-wrap;
        }
        .test-result {
            margin-top: 1rem;
            padding: 1rem;
            border-radius: 0.375rem;
            display: none;
        }
        .test-result.success {
            background-color: #d1e7dd;
            border: 1px solid #badbcc;
            color: #0f5132;
        }
        .test-result.error {
            background-color: #f8d7da;
            border: 1px solid #f5c2c7;
            color: #842029;
        }
        .provider-info {
            background: var(--bs-info-bg-subtle);
            border: 1px solid var(--bs-info-border-subtle);
            color: var(--bs-info-text-emphasis);
            padding: 1rem;
            border-radius: 0.375rem;
            margin-bottom: 1.5rem;
        }
        .form-section {
            background: var(--bs-body-bg);
            border: 1px solid var(--bs-border-color);
            border-radius: 0.375rem;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
        }
    </style>
</head>
<body>
    <?php include __DIR__ . '/partials/navbar.php'; ?>
    
    <div class="container-fluid py-4">
        <div class="sms-test-container">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <h1 class="h3 mb-0">
                    <i class="bi bi-phone-vibrate me-2"></i>
                    Тест SMS
                </h1>
            </div>

            <!-- Информация о провайдере -->
            <div class="provider-info">
                <h5><i class="bi bi-info-circle me-2"></i>Информация о настройках SMS</h5>
                <div class="row">
                    <div class="col-md-6">
                        <strong>Провайдер:</strong> <?= htmlspecialchars($config['sms']['provider'] ?? 'не настроен') ?><br>
                        <strong>Endpoint:</strong> <?= htmlspecialchars($config['sms']['sms4b']['endpoint'] ?? 'не указан') ?><br>
                        <strong>Логин:</strong> <?= htmlspecialchars($config['sms']['sms4b']['login'] ?? 'не указан') ?><br>
                    </div>
                    <div class="col-md-6">
                        <strong>Отправитель:</strong> <?= htmlspecialchars($config['sms']['sms4b']['sender'] ?? 'не указан') ?><br>
                        <strong>Токен:</strong> <?= !empty($config['sms']['sms4b']['token']) ? 'настроен (' . mb_substr($config['sms']['sms4b']['token'], 0, 8) . '...)' : 'не настроен' ?><br>
                        <strong>Пароль:</strong> <?= !empty($config['sms']['sms4b']['password']) ? 'настроен' : 'не настроен' ?><br>
                    </div>
                </div>
                
                
            </div>

            <!-- Форма тестирования -->
            <div class="form-section">
                <h5><i class="bi bi-send me-2"></i>Отправить тестовое SMS</h5>
                <form id="smsTestForm">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="phone" class="form-label">Номер телефона</label>
                            <input type="text" class="form-control" id="phone" name="phone" 
                                   placeholder="+79001234567" required>
                            <div class="form-text">
                                Формат: +79001234567
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="message" class="form-label">Текст сообщения</label>
                            <input type="text" class="form-control" id="message" name="message" 
                                   value="Тестовое сообщение от TravelTask" required maxlength="160">
                            <div class="form-text">
                                Максимум 160 символов
                            </div>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary" id="sendBtn">
                        <i class="bi bi-send me-2"></i>Отправить
                    </button>
                    <button type="button" class="btn btn-secondary ms-2" onclick="loadLog()">
                        <i class="bi bi-arrow-clockwise me-2"></i>Обновить лог
                    </button>
                    <?php if (($config['sms']['provider'] ?? '') === 'sms4b'): ?>
                    <button type="button" class="btn btn-info ms-2" onclick="testEndpoints()">
                        <i class="bi bi-router me-2"></i>Тест endpoint'ов
                    </button>
                    <?php endif; ?>
                </form>

                <div id="testResult" class="test-result"></div>
            </div>

            <!-- Настройки SMS -->
            <div class="form-section" id="settingsSection" style="display: none;">
                <h5><i class="bi bi-gear me-2"></i>Настройки SMS4B</h5>
                <form id="settingsForm">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="sms_token" class="form-label">Токен API</label>
                            <input type="text" class="form-control" id="sms_token" name="token" 
                                   value="<?= htmlspecialchars($config['sms']['sms4b']['token'] ?? '') ?>" 
                                   placeholder="Токен из ЛК SMS4B" required>
                            <div class="form-text">
                                Получите токен в <a href="https://www.sms4b.ru/office/api/token/" target="_blank">личном кабинете SMS4B</a>
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="sms_sender" class="form-label">Символьное имя отправителя</label>
                            <input type="text" class="form-control" id="sms_sender" name="sender" 
                                   value="<?= htmlspecialchars($config['sms']['sms4b']['sender'] ?? '') ?>" 
                                   placeholder="travelTask" required>
                            <div class="form-text">
                                Должно быть зарегистрировано в ЛК SMS4B
                            </div>
                        </div>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-check me-2"></i>Сохранить настройки
                        </button>
                        <button type="button" class="btn btn-secondary" onclick="hideSettings()">
                            <i class="bi bi-x me-2"></i>Отмена
                        </button>
                        <button type="button" class="btn btn-info" onclick="testAfterSave()">
                            <i class="bi bi-play me-2"></i>Сохранить и протестировать
                        </button>
                    </div>
                </form>
                <div id="settingsResult" class="test-result"></div>
            </div>

            <!-- Лог SMS -->
            <div class="form-section">
                <h5><i class="bi bi-file-text me-2"></i>Лог отправки SMS</h5>
                <div class="log-container" id="smsLog">
                    Загрузка лога...
                </div>
            </div>
        </div>
    </div>

    <?php include __DIR__ . '/partials/scripts.php'; ?>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            loadLog();
            
            document.getElementById('smsTestForm').addEventListener('submit', function(e) {
                e.preventDefault();
                sendTestSms();
            });
            
            document.getElementById('settingsForm').addEventListener('submit', function(e) {
                e.preventDefault();
                saveSettings();
            });
        });

        async function sendTestSms() {
            const form = document.getElementById('smsTestForm');
            const sendBtn = document.getElementById('sendBtn');
            const resultDiv = document.getElementById('testResult');
            
            const formData = new FormData(form);
            
            sendBtn.disabled = true;
            sendBtn.innerHTML = '<i class="bi bi-hourglass-split me-2"></i>Отправка...';
            
            try {
                const response = await fetch('api/sms_test.php', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                resultDiv.className = 'test-result ' + (result.success ? 'success' : 'error');
                resultDiv.style.display = 'block';
                
                if (result.success) {
                    resultDiv.innerHTML = `
                        <i class="bi bi-check-circle me-2"></i>
                        <strong>Успешно!</strong> SMS отправлено на номер ${formData.get('phone')}
                        ${result.details ? '<br><small>' + result.details + '</small>' : ''}
                        ${result.diagnostics ? '<br><small class="text-info">' + result.diagnostics + '</small>' : ''}
                    `;
                    // Обновляем лог через 2 секунды
                    setTimeout(loadLog, 2000);
                } else {
                    resultDiv.innerHTML = `
                        <i class="bi bi-exclamation-triangle me-2"></i>
                        <strong>Ошибка:</strong> ${result.error || 'SMS не отправлено'}
                        ${result.details ? '<br><small>' + result.details + '</small>' : ''}
                        ${result.diagnostics ? '<br><small class="text-warning">' + result.diagnostics + '</small>' : ''}
                        ${result.log_line ? '<br><small class="text-muted font-monospace">Лог: ' + result.log_line.substring(0, 200) + '...</small>' : ''}
                    `;
                }
            } catch (error) {
                resultDiv.className = 'test-result error';
                resultDiv.style.display = 'block';
                resultDiv.innerHTML = `
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <strong>Ошибка сети:</strong> ${error.message}
                `;
            } finally {
                sendBtn.disabled = false;
                sendBtn.innerHTML = '<i class="bi bi-send me-2"></i>Отправить';
            }
        }

        async function loadLog() {
            const logContainer = document.getElementById('smsLog');
            
            try {
                const response = await fetch('api/sms_test.php?action=log');
                const result = await response.json();
                
                if (result.success) {
                    logContainer.textContent = result.log || 'Лог пуст';
                } else {
                    logContainer.textContent = 'Ошибка загрузки лога: ' + (result.error || 'неизвестная ошибка');
                }
            } catch (error) {
                logContainer.textContent = 'Ошибка загрузки лога: ' + error.message;
            }
        }

        // Автообновление лога каждые 30 секунд
        setInterval(loadLog, 30000);

        async function testEndpoints() {
            const resultDiv = document.getElementById('testResult');
            
            resultDiv.className = 'test-result';
            resultDiv.style.display = 'block';
            resultDiv.innerHTML = `
                <i class="bi bi-hourglass-split me-2"></i>
                <strong>Тестирование endpoint'ов SMS4B...</strong>
            `;
            
            try {
                const response = await fetch('api/sms_test.php?action=test_endpoints');
                const result = await response.json();
                
                if (result.success) {
                    resultDiv.className = 'test-result success';
                    resultDiv.innerHTML = `
                        <i class="bi bi-check-circle me-2"></i>
                        <strong>Результаты тестирования:</strong><br>
                        ${result.results.map(r => 
                            `<div class="mb-3 p-2 border rounded">
                                <strong>${r.endpoint}:</strong> 
                                <span class="${r.success ? 'text-success' : 'text-danger'}">${r.status}</span> 
                                (${r.duration}ms)
                                ${r.details ? '<br><small class="text-muted">📋 ' + r.details + '</small>' : ''}
                                ${r.token_preview ? '<br><small class="text-info">🔑 ' + r.token_preview + '</small>' : ''}
                                ${r.response && !r.success ? '<br><small class="font-monospace text-muted">📤 ' + r.response + '</small>' : ''}
                            </div>`
                        ).join('')}
                    `;
                } else {
                    resultDiv.className = 'test-result error';
                    resultDiv.innerHTML = `
                        <i class="bi bi-exclamation-triangle me-2"></i>
                        <strong>Ошибка тестирования:</strong> ${result.error}
                    `;
                }
            } catch (error) {
                resultDiv.className = 'test-result error';
                resultDiv.innerHTML = `
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <strong>Ошибка сети:</strong> ${error.message}
                `;
            }
        }

        function showSettings() {
            document.getElementById('settingsSection').style.display = 'block';
            document.getElementById('settingsSection').scrollIntoView({ behavior: 'smooth' });
        }

        function hideSettings() {
            document.getElementById('settingsSection').style.display = 'none';
            document.getElementById('settingsResult').style.display = 'none';
        }

        async function saveSettings() {
            const form = document.getElementById('settingsForm');
            const resultDiv = document.getElementById('settingsResult');
            const formData = new FormData(form);
            
            resultDiv.className = 'test-result';
            resultDiv.style.display = 'block';
            resultDiv.innerHTML = `
                <i class="bi bi-hourglass-split me-2"></i>
                <strong>Сохранение настроек...</strong>
            `;
            
            try {
                const response = await fetch('api/sms_test.php?action=save_settings', {
                    method: 'POST',
                    body: formData
                });
                
                const result = await response.json();
                
                if (result.success) {
                    resultDiv.className = 'test-result success';
                    resultDiv.innerHTML = `
                        <i class="bi bi-check-circle me-2"></i>
                        <strong>Успешно!</strong> ${result.message}
                    `;
                    
                    // Обновляем страницу через 2 секунды для применения новых настроек
                    setTimeout(() => {
                        window.location.reload();
                    }, 2000);
                } else {
                    resultDiv.className = 'test-result error';
                    resultDiv.innerHTML = `
                        <i class="bi bi-exclamation-triangle me-2"></i>
                        <strong>Ошибка:</strong> ${result.error || 'Неизвестная ошибка'}
                    `;
                }
            } catch (error) {
                resultDiv.className = 'test-result error';
                resultDiv.innerHTML = `
                    <i class="bi bi-exclamation-triangle me-2"></i>
                    <strong>Ошибка сети:</strong> ${error.message}
                `;
            }
        }

        async function testAfterSave() {
            await saveSettings();
            
            // Ждем сохранения и тестируем
            setTimeout(async () => {
                try {
                    const response = await fetch('api/sms_test.php?action=test_endpoints');
                    const result = await response.json();
                    
                    const resultDiv = document.getElementById('settingsResult');
                    if (result.success) {
                        const hasSuccess = result.results.some(r => r.success);
                        resultDiv.innerHTML += `
                            <div class="mt-3 p-2 border rounded ${hasSuccess ? 'border-success' : 'border-danger'}">
                                <strong>Результат тестирования:</strong>
                                ${hasSuccess ? '<span class="text-success">✅ Настройки работают!</span>' : '<span class="text-danger">❌ Проблемы с настройками</span>'}
                            </div>
                        `;
                    }
                } catch (error) {
                    console.error('Ошибка тестирования:', error);
                }
            }, 1000);
        }
    </script>
</body>
</html>
