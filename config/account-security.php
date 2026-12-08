<?php

return [
    'mail_enabled' => env('SECURITY_MAIL_ENABLED', false),
    'mail_test_recipient' => env('SECURITY_MAIL_TEST_RECIPIENT'),
    'reply_to' => env('SECURITY_MAIL_REPLY_TO'),
];
