<?php

// Simulates a parser crash (non-zero exit, no result).
fwrite(STDERR, "segmentation fault\n");
exit(139);
