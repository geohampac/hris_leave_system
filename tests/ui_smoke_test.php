<?php
$url = $argv[1] ?? 'http://localhost:8080/hris-leave-system/public/login.php';
$html = @file_get_contents($url);

if ($html === false) {
    fwrite(STDERR, "FAIL: Could not reach $url\n");
    exit(1);
}

$requiredStrings = [
    'PulseHR',
    'Sign In',
    'Create Account'
];

foreach ($requiredStrings as $needle) {
    if (strpos($html, $needle) === false) {
        fwrite(STDERR, "FAIL: Missing UI element '$needle'\n");
        exit(1);
    }
}

echo "PASS: UI smoke test succeeded.\n";
