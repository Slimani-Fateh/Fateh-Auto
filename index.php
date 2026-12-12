<?php
declare(strict_types=1);

if ((require dirname(__DIR__) . '/router.php') === false) {
    http_response_code(404);
}
