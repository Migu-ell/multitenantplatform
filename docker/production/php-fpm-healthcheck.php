<?php

$socket = @fsockopen('127.0.0.1', 9000, $errorCode, $errorMessage, 2.0);

if ($socket === false) {
    fwrite(STDERR, "php-fpm is unavailable: {$errorCode} {$errorMessage}\n");
    exit(1);
}

fclose($socket);
