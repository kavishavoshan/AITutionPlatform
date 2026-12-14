<?php

return [
    'rate_limits' => [
        'authenticated' => 120,
        'guest' => 60,
        'health' => 60,
    ],

    'pagination' => [
        'default_per_page' => 20,
        'max_per_page' => 100,
    ],
];
