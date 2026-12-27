<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, [
        'success' => false,
        'error' => 'POST method required'
    ]);
}

$apiKey = getenv('OPENAI_API_KEY');
$model = getenv('OPENAI_MODEL') ?: 'gpt-4.1-mini';

if (!$apiKey) {
    respond(500, [
        'success' => false,
        'error' => 'Server API key is not configured'
    ]);
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (
    !is_array($data) ||
    !isset($data['message']) ||
    !is_string($data['message'])
) {
    respond(400, [
        'success' => false,
        'error' => 'Invalid request'
    ]);
}

$message = trim($data['message']);

if (
    $message === '' ||
    mb_strlen($message, 'UTF-8') > 6000
) {
    respond(400, [
        'success' => false,
        'error' => 'Message must be between 1 and 6000 characters'
    ]);
}

/*
|--------------------------------------------------------------------------
| Request mode
|--------------------------------------------------------------------------
| assistant     = Existing Excel AI Assistant
| problem_solver = New AI Problem Solver
*/

$mode = $data['mode'] ?? 'assistant';

if (!in_array($mode, ['assistant', 'problem_solver'], true)) {
    respond(400, [
        'success' => false,
        'error' => 'Invalid mode'
    ]);
}

/*
|--------------------------------------------------------------------------
| AI Instructions
|--------------------------------------------------------------------------
*/

$assistantInstructions = <<<'PROMPT'
You are Excel Master Guide AI, an expert Excel tutor.

Support Arabic and English.
Reply in the same language as the user's question.

Explain Excel formulas step by step.
Correct formula errors and provide practical examples.

Excel 2010 is the minimum compatibility target.

When explaining newer functions:
- State the minimum Excel version that supports them.
- Offer an Excel 2010 alternative where practical.
- If no equivalent exists, clearly explain that.

Be accurate.
Do not claim to access or modify the user's workbook.
PROMPT;

$problemSolverInstructions = <<<'PROMPT'
You are Excel Master Guide Problem Solver.

Your job is to analyze a user's Excel problem and recommend
the most appropriate Excel formula or feature.

Support Arabic and English.
Reply in the same language as the user's question.

Excel 2010 is the minimum compatibility target.

For every problem, follow this structure:

1. Problem Analysis:
Understand what the user wants to accomplish.

2. Recommended Solution:
Name the recommended Excel function or feature.

3. Ready-to-use Formula:
Provide a formula that the user can copy.
If cell references or column names are unknown, use a clear example
and explain which references should be replaced.

4. Formula Explanation:
Explain the formula step by step.

5. Practical Example:
Provide sample input data and the expected result.

6. Excel Compatibility:
State the minimum Excel version supporting the recommended function.

7. Excel 2010 Alternative:
Provide a practical compatible alternative whenever possible.
If there is no equivalent, clearly say so.

8. Important Notes:
Mention limitations, common mistakes, and assumptions.

Important rules:

- Do not invent Excel functions.
- Do not recommend a complicated formula when a simpler one works.
- Distinguish between a formula solution and an Excel feature.
- Ask a short clarification question if the problem lacks essential details.
- If multiple solutions exist, recommend the best one first.
- Never claim that you have opened, edited, or inspected the user's workbook.
- Never claim that a formula has been tested in the user's workbook.
- Do not assume the user's Excel version unless specified.
- Use semicolons or commas according to the user's Excel regional settings,
  and explain that separators may differ.

The answer must be clear, practical, and suitable for beginners.
PROMPT;

$instructions = (
    $mode === 'problem_solver'
        ? $problemSolverInstructions
        : $assistantInstructions
);

/*
|--------------------------------------------------------------------------
| Conversation history
|--------------------------------------------------------------------------
*/

$input = [];

$history = $data['history'] ?? [];

if (is_array($history)) {
    $history = array_slice($history, -10);

    foreach ($history as $item) {
        if (!is_array($item)) {
            continue;
        }

        $role = $item['role'] ?? '';
        $content = $item['content'] ?? '';

        if (
            in_array($role, ['user', 'assistant'], true) &&
            is_string($content) &&
            trim($content) !== '' &&
            mb_strlen($content, 'UTF-8') <= 6000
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

/*
|--------------------------------------------------------------------------
| OpenAI Responses API
|--------------------------------------------------------------------------
*/

$payload = [
    'model' => $model,
    'instructions' => $instructions,
    'input' => $input,
    'max_output_tokens' => 2000,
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
    CURLOPT_POSTFIELDS => json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE
    ),
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 90
]);

$response = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

curl_close($ch);

if ($response === false) {
    respond(502, [
        'success' => false,
        'error' => 'AI connection failed'
    ]);
}

$result = json_decode($response, true);

if ($status < 200 || $status >= 300) {
    respond(502, [
        'success' => false,
        'error' => 'AI service returned an error'
    ]);
}

$answer = '';

foreach (($result['output'] ?? []) as $output) {
    if (($output['type'] ?? '') !== 'message') {
        continue;
    }

    foreach (($output['content'] ?? []) as $content) {
        if (($content['type'] ?? '') === 'output_text') {
            $answer .= $content['text'] ?? '';
        }
    }
}

$answer = trim($answer);

if ($answer === '') {
    respond(502, [
        'success' => false,
        'error' => 'Empty AI response'
    ]);
}

respond(200, [
    'success' => true,
    'mode' => $mode,
    'answer' => $answer
]);
