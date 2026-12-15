<?php

// Succeeds only if no application secret is visible in the child environment.
foreach (['DB_PASSWORD', 'APP_KEY', 'GEMINI_API_KEY', 'INSPECTOR_TEST_SECRET'] as $name) {
    if (getenv($name) !== false || isset($_ENV[$name]) || isset($_SERVER[$name])) {
        fwrite(STDERR, "secret visible: {$name}\n");
        exit(3);
    }
}

echo json_encode(['ok' => true, 'page_count' => 1, 'image_width' => null, 'image_height' => null])."\n";
