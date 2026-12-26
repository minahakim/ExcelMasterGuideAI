<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['success' => false, 'error' => 'POST method required']);
}

$apiKey = getenv('OPENAI_API_KEY');
$model = getenv('OPENAI_MODEL') ?: 'gpt-4.1-mini';

if (!$apiKey) {
    respond(500, ['success' => false, 'error' => 'Server API key is not configured']);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data) || !isset($data['message']) || !is_string($data['message'])) {
    respond(400, ['success' => false, 'error' => 'Invalid request']);
}

$message = trim($data['message']);

if ($message === '' || mb_strlen($message, 'UTF-8') > 6000) {
    respond(400, ['success' => false, 'error' => 'Message must be between 1 and 6000 characters']);
}

$instructions = <<<'PROMPT'
You are Excel Master Guide AI, an expert Excel tutor.
Support Arabic and English. Reply in the same language as the user's question.
Explain Excel formulas step by step, correct formula errors, and provide practical examples.
Excel 2010 is the minimum compatibility target.
When explaining newer functions, state the minimum Excel version that supports them and offer an Excel 2010 alternative where practical.
Be accurate. If a function has no equivalent in Excel 2010, say so clearly.
Do not claim to access or modify the user's workbook.
PROMPT;

$input = [];

$history = $data['history'] ?? [];
if (is_array($history)) {
    $history = array_slice($history, -10);

    foreach ($history as $item) {
        if (!is_array($item)) continue;

        $role = $item['role'] ?? '';
        $content = $item['content'] ?? '';

        if (
            in_array($role, ['user', 'assistant'], true) &&
            is_string($content) &&
            trim($content) !== ''
        ) {
            $input[] = [
                'role' => $role,
                'content' => $content
            ];
        }
    }
}

$input[] = [
    'role' => 'user',
    'content' => $message
];

$payload = [
    'model' => $model,
    'instructions' => $instructions,
    'input' => $input,
    'max_output_tokens' => 1500,
    'store' => false
];

$ch = curl_init('https://api.openai.com/v1/responses');

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey
    ],
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 90
]);

$response = curl_exec($ch);
$curlError = curl_error($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($response === false) {
    respond(502, ['success' => false, 'error' => 'AI connection failed']);
}

$result = json_decode($response, true);

if ($status < 200 || $status >= 300) {
    respond(502, [
        'success' => false,
        'error' => 'AI service returned an error',
        'details' => $result['error']['message'] ?? 'Unknown API error'
    ]);
}

$answer = '';

foreach (($result['output'] ?? []) as $output) {
    if (($output['type'] ?? '') !== 'message') continue;

    foreach (($output['content'] ?? []) as $content) {
        if (($content['type'] ?? '') === 'output_text') {
            $answer .= $content['text'] ?? '';
        }
    }
}

$answer = trim($answer);

if ($answer === '') {
    respond(502, ['success' => false, 'error' => 'Empty AI response']);
}

respond(200, [
    'success' => true,
    'answer' => $answer
]);
