<?php

declare(strict_types=1);

$apiKey = getenv('GEMINI_API_KEY');

if (!$apiKey) {
    fwrite(STDERR, "ERROR: Gemini API key is missing.\n");
    exit(1);
}

$url = 'https://generativelanguage.googleapis.com/v1beta/models';

$curl = curl_init($url);

curl_setopt_array($curl, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'x-goog-api-key: ' . $apiKey,
        'Content-Type: application/json',
    ],
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 60,
]);

$response = curl_exec($curl);
$statusCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
$error = curl_error($curl);

if ($response === false) {
    fwrite(STDERR, "Connection failed: $error\n");
    exit(1);
}

echo "HTTP Status: $statusCode\n";

$data = json_decode($response, true);

if ($statusCode !== 200) {
    echo "Gemini API connection failed.\n";
    echo "API status: " .
        ($data['error']['status'] ?? 'Unknown') . "\n";
    exit(1);
}

echo "Gemini API connection successful.\n\n";
echo "Available models:\n";
echo "----------------------------\n";

foreach ($data['models'] ?? [] as $model) {
    echo ($model['name'] ?? 'Unknown') . PHP_EOL;
}

if (!empty($data['nextPageToken'])) {
    echo "\nAdditional models are available on subsequent pages.\n";
}

echo "\nConnection test completed.\n";
