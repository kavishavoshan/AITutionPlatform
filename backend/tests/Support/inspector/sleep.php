<?php

// Simulates a parser that never finishes (the wall-clock timeout must kill it).
sleep(30);
echo json_encode(['ok' => true, 'page_count' => 1]);
