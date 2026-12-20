<?php
// Run daily from DreamHost's Cron Jobs panel: php /home/USER/example.com/allowance/cron.php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/lib.php';
$n = catch_up();
echo date('c') . " posted $n allowance payment(s)\n";
