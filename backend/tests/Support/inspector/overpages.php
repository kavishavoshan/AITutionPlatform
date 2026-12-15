<?php

// Claims success with more pages than allowed: the parent must re-check.
echo json_encode(['ok' => true, 'page_count' => 999, 'image_width' => null, 'image_height' => null])."\n";
