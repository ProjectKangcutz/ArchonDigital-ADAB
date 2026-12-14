<?php
error_reporting(E_ALL);

register_shutdown_function(static function (): void {
    $last = error_get_last();

    fwrite(STDERR, "\n=== STAGE 7 SHUTDOWN DIAGNOSTIC ===\n");

    if ($last === null) {
        fwrite(STDERR, "No PHP error recorded at shutdown.\n");
    } else {
        fwrite(STDERR, "Type: " . $last['type'] . "\n");
        fwrite(STDERR, "Message: " . $last['message'] . "\n");
        fwrite(STDERR, "File: " . $last['file'] . "\n");
        fwrite(STDERR, "Line: " . $last['line'] . "\n");
    }

    fwrite(STDERR, "Peak memory: " . memory_get_peak_usage(true) . " bytes\n");
});
