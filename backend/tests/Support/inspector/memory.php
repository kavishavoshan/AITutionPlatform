<?php

// Simulates a decompression bomb: allocates until memory_limit stops the process.
$chunks = [];
while (true) {
    $chunks[] = str_repeat('x', 1024 * 1024);
}
