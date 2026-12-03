<?php

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);
    exit;
}

return [
    'db_host' => '127.0.0.1',
    'db_name' => 'churchattendancedb',
    'db_user' => 'root',
    'db_pass' => '',
    'debug' => false,
];
