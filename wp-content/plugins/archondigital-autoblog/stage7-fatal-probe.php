<?php
register_shutdown_function(static function () {
    $e = error_get_last();
    if ($e !== null) {
        file_put_contents(
            __DIR__ . '/stage7-fatal-error.txt',
            print_r($e, true)
        );
    }
});
require __DIR__ . '/tests/run.php';
