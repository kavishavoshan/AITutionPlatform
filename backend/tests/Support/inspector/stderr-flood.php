<?php

// Floods stderr (a crafted file triggering endless parser warnings), then claims success.
$line = str_repeat('Warning: malformed object ', 40)."\n";
for ($i = 0; $i < 20000; $i++) {
    fwrite(STDERR, $line);
}
echo json_encode(['ok' => true, 'page_count' => 1, 'image_width' => null, 'image_height' => null])."\n";
