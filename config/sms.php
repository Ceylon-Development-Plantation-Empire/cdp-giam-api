<?php

return [
    'driver' => env('SMS_DRIVER', env('DIALOG_SMS_USERNAME') ? 'dialog' : 'log'),
    'sender_id' => env('DIALOG_SMS_MASK', env('SMS_SENDER_ID', 'GIAM')),
    'dialog' => [
        'url' => env('DIALOG_SMS_URL', 'https://esms.dialog.lk'),
        'username' => env('DIALOG_SMS_USERNAME'),
        'password' => env('DIALOG_SMS_PASSWORD'),
        'mask' => env('DIALOG_SMS_MASK', 'GIAM'),
    ],
];
