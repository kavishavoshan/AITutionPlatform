<?php

declare(strict_types=1);

$input = $argv[1]
    ?? __DIR__ . '/../private-samples/handwriting-001.jpeg';

$output = $argv[2]
    ?? __DIR__ . '/../output/handwriting-001-enhanced.png';

if (!is_file($input)) {
    exit("Input image not found.\n");
}

$image = imagecreatefromjpeg($input);

if ($image === false) {
    exit("Unable to read image.\n");
}

imagefilter($image, IMG_FILTER_GRAYSCALE);
imagefilter($image, IMG_FILTER_BRIGHTNESS, 25);
imagefilter($image, IMG_FILTER_CONTRAST, -25);

$sharpen = [
    [0, -1, 0],
    [-1, 5, -1],
    [0, -1, 0],
];

imageconvolution($image, $sharpen, 1, 0);

if (!is_dir(dirname($output))) {
    mkdir(dirname($output), 0775, true);
}

if (!imagepng($image, $output, 6)) {
    exit("Unable to save image.\n");
}

echo "Preprocessing completed.\n";
echo "Output: $output\n";
