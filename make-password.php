<?php
// Usage (over SSH): php make-password.php
// Prints a password hash to paste into config.php.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
echo 'Password: ';
system('stty -echo 2>/dev/null');
$pw = rtrim((string)fgets(STDIN), "\r\n");
system('stty echo 2>/dev/null');
echo "\n";
if (strlen($pw) < 8) { fwrite(STDERR, "Use at least 8 characters.\n"); exit(1); }
echo password_hash($pw, PASSWORD_DEFAULT), "\n";
