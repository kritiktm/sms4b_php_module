<?php
return [
    'sms' => [
        'provider' => 'sms4b', // sms4b | (empty for log only)
        'sms4b' => [
            'sender' => 'YOUR_SENDER_NAME',
            'token' => 'YOUR_API_TOKEN_HERE',
            'endpoint' => 'https://api.sms4b.ru/v1/sms',
        ]
    ]
];
