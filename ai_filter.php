<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'http.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'hunter_config.php';

function analyze_post_with_ai(array $post, array $config): array
{
    $ai = $config['ai'];
    $provider = strtolower((string) ($ai['provider'] ?? 'gemini'));
    $customConfig = is_array($config['hunter_custom'] ?? null) ? $config['hunter_custom'] : hunter_load_custom_config();
    $systemPrompt = hunter_build_ai_system_prompt($customConfig);

    $rawText = trim((string) ($post['raw_text'] ?? ''));
    $maxInputChars = max(500, (int) ($ai['max_input_chars'] ?? 6000));
    if (function_exists('mb_substr')) {
        $rawText = mb_substr($rawText, 0, $maxInputChars, 'UTF-8');
    } else {
        $rawText = substr($rawText, 0, $maxInputChars);
    }

    if ($rawText === '') {
        return ['is_valid_lead' => false];
    }

    $input = sprintf(
        "Platform: %s\nURL: %s\nIsi postingan yang ditemukan:\n%s",
        (string) ($post['platform'] ?? ''),
        (string) ($post['post_url'] ?? ''),
        $rawText
    );

    if ($provider === 'gemini') {
        $apiKey = trim((string) ($ai['gemini_api_key'] ?? ''));
        if ($apiKey === '') {
            throw new RuntimeException('GEMINI_API_KEY belum diatur.');
        }

        $model = rawurlencode((string) ($ai['gemini_model'] ?? 'gemini-2.5-flash'));
        $endpoint = rtrim((string) $ai['gemini_endpoint'], '/')
            . '/models/' . $model . ':generateContent?key=' . rawurlencode($apiKey);
        $response = http_post_json(
            $endpoint,
            [],
            [
                'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                'contents' => [['role' => 'user', 'parts' => [['text' => $input]]]],
                'generationConfig' => [
                    'temperature' => 0.1,
                    'responseMimeType' => 'application/json',
                ],
            ],
            (int) $config['http_timeout_seconds'],
            (int) $config['rate_limit_seconds']
        );
        $modelText = $response['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (!is_string($modelText) || trim($modelText) === '') {
            throw new RuntimeException('Gemini tidak mengembalikan hasil analisis.');
        }
    } elseif ($provider === 'openai') {
        $apiKey = trim((string) ($ai['openai_api_key'] ?? ''));
        if ($apiKey === '') {
            throw new RuntimeException('OPENAI_API_KEY belum diatur.');
        }

        $response = http_post_json(
            (string) $ai['openai_endpoint'],
            ['Authorization: Bearer ' . $apiKey],
            [
                'model' => (string) ($ai['openai_model'] ?? 'gpt-4o-mini'),
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $input],
                ],
                'response_format' => ['type' => 'json_object'],
                'temperature' => 0.1,
            ],
            (int) $config['http_timeout_seconds'],
            (int) $config['rate_limit_seconds']
        );
        $modelText = $response['choices'][0]['message']['content'] ?? null;
        if (!is_string($modelText) || trim($modelText) === '') {
            throw new RuntimeException('OpenAI tidak mengembalikan hasil analisis.');
        }
    } else {
        throw new RuntimeException('AI_PROVIDER harus bernilai "gemini" atau "openai".');
    }

    return normalize_lead_result($modelText, $customConfig);
}

function normalize_lead_result(string $modelText, array $customConfig = []): array
{
    $jsonText = trim($modelText);
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $jsonText, $matches) === 1) {
        $jsonText = trim($matches[1]);
    }

    try {
        $result = json_decode($jsonText, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new RuntimeException('Hasil AI bukan JSON yang valid: ' . $exception->getMessage(), 0, $exception);
    }

    if (!is_array($result) || !array_key_exists('is_valid_lead', $result) || !is_bool($result['is_valid_lead'])) {
        throw new RuntimeException('JSON AI tidak memiliki boolean is_valid_lead yang valid.');
    }
    if ($result['is_valid_lead'] === false) {
        return ['is_valid_lead' => false];
    }

    $allowedCategories = hunter_sanitize_string_list($customConfig['categories'] ?? ['Video', 'Foto', 'Audio'], 12);
    if ($allowedCategories === []) {
        $allowedCategories = ['Video', 'Foto', 'Audio'];
    }
    $category = trim((string) ($result['category'] ?? ''));
    if (!in_array($category, $allowedCategories, true)) {
        throw new RuntimeException('Kategori lead AI harus salah satu dari: ' . implode(', ', $allowedCategories) . '.');
    }

    $location = trim((string) ($result['location'] ?? ''));
    $budget = trim((string) ($result['budget'] ?? ''));
    $deadline = trim((string) ($result['deadline'] ?? ''));
    $summary = trim((string) ($result['summary'] ?? ''));
    $fitReason = trim((string) ($result['fit_reason'] ?? ''));
    $pitchDraft = trim((string) ($result['pitch_draft'] ?? ''));
    if ($location === '' || $budget === '' || $deadline === '' || $summary === '' || $fitReason === '' || $pitchDraft === '') {
        throw new RuntimeException('Hasil lead AI tidak lengkap (location, budget, deadline, summary, fit_reason, dan pitch_draft wajib ada).');
    }

    $sentences = preg_split('/(?<=[.!?])\s+/u', $summary, -1, PREG_SPLIT_NO_EMPTY);
    if (is_array($sentences) && count($sentences) > 2) {
        $summary = implode(' ', array_slice($sentences, 0, 2));
    }
    $brandName = trim((string) ($customConfig['brand_name'] ?? 'Whoofstudio')) ?: 'Whoofstudio';
    if (stripos($pitchDraft, $brandName) === false) {
        $pitchDraft = 'Halo, kami dari ' . $brandName . '. ' . $pitchDraft;
    }

    return [
        'is_valid_lead' => true,
        'category' => $category,
        'location' => $location,
        'budget' => $budget,
        'deadline' => $deadline,
        'summary' => $summary,
        'fit_reason' => $fitReason,
        'pitch_draft' => $pitchDraft,
    ];
}
