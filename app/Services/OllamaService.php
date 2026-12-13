<?php
namespace App\Services;

use App\Models\AILog;

class OllamaService
{
    private bool $providerUnreachable = false;

    public function analyzeAnswer(int $sessionId, int $questionId, string $question, string $answer): array
    {
        $prompt = $this->buildPrompt($question, $answer);
        $mode = (string) config('ollama_mode', 'local');
        $modelName = $mode === 'gemini'
            ? (string) config('gemini_model', 'gemini-3.5-flash-lite')
            : (string) config('ollama_model', env('OLLAMA_MODEL', 'llama3.2:3b'));

        $responseText = '';
        $parsed = null;

        if (trim($answer) === '') {
            $parsed = $this->fallbackScores($question, $answer, 'No answer was provided.');
            $responseText = json_encode($parsed, JSON_PRETTY_PRINT);
        } elseif ($this->providerUnreachable) {
            $parsed = $this->fallbackScores($question, $answer, 'AI provider unreachable; fast fallback used.');
            $responseText = json_encode($parsed, JSON_PRETTY_PRINT);
        } elseif (filter_var(config('ollama_enabled', env('OLLAMA_ENABLED', 'true')), FILTER_VALIDATE_BOOL)) {
            $error = '';
            if ($mode === 'gemini') {
                [$responseText, $parsed, $error] = $this->analyzeWithGemini($prompt, $modelName);
            } else {
                $payload = [
                    'model' => $modelName,
                    'format' => 'json',
                    'stream' => false,
                    'options' => [
                        'temperature' => (float) config('ollama_temperature', env('OLLAMA_TEMPERATURE', '0.2')),
                    ],
                    'prompt' => $prompt,
                ];
                $headers = ['Content-Type: application/json'];
                if ($mode === 'cloud' && config('ollama_api_key', '')) {
                    $headers[] = 'Authorization: Bearer ' . config('ollama_api_key', '');
                }

                $url = rtrim((string) config('ollama_base_url', env('OLLAMA_BASE_URL', 'http://host.docker.internal:11434')), '/') . '/api/generate';
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT => (int) config('ollama_timeout', env('OLLAMA_TIMEOUT', '60')),
                ]);
                $result = curl_exec($ch);
                $errno = curl_errno($ch);
                $error = curl_error($ch);
                curl_close($ch);

                if ($result !== false) {
                    $decoded = json_decode($result, true);
                    $responseText = $decoded['response'] ?? $result;
                    $parsed = $this->decodeJsonText((string)$responseText);
                } elseif (in_array($errno, [CURLE_COULDNT_CONNECT, CURLE_COULDNT_RESOLVE_HOST, CURLE_OPERATION_TIMEDOUT], true)) {
                    $this->providerUnreachable = true;
                }
            }

            if ($parsed === null) {
                $parsed = $this->fallbackScores($question, $answer, $error ?: 'Fallback scoring applied because AI response could not be parsed.');
            }
        } else {
            $parsed = $this->fallbackScores($question, $answer, 'AI analysis disabled from admin settings.');
            $responseText = json_encode($parsed, JSON_PRETTY_PRINT);
        }

        AILog::create([
            'session_id' => $sessionId,
            'question_id' => $questionId,
            'prompt_text' => $prompt,
            'ai_response' => $responseText ?: json_encode($parsed, JSON_PRETTY_PRINT),
            'model_name' => $modelName,
        ]);

        return $this->normalize($parsed);
    }

    private function analyzeWithGemini(string $prompt, string $model): array
    {
        $apiKey = trim((string) config('gemini_api_key', ''));
        if ($apiKey === '') {
            return ['', null, 'Gemini API key is not configured.'];
        }
        $cleanModel = preg_replace('/^models\//', '', trim($model) ?: 'gemini-3.5-flash-lite');
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($cleanModel) . ':generateContent?key=' . urlencode($apiKey);
        $payload = [
            'contents' => [
                ['parts' => [['text' => $prompt]]],
            ],
            'generationConfig' => [
                'temperature' => (float) config('ollama_temperature', env('OLLAMA_TEMPERATURE', '0.2')),
                'responseMimeType' => 'application/json',
            ],
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => (int) config('ollama_timeout', env('OLLAMA_TIMEOUT', '60')),
        ]);
        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($result === false || $status < 200 || $status >= 300) {
            return [$result ?: '', null, $error ?: ('Gemini HTTP ' . $status)];
        }

        $decoded = json_decode($result, true);
        $text = (string) ($decoded['candidates'][0]['content']['parts'][0]['text'] ?? '');
        $parsed = $this->decodeJsonText($text);
        return [$text ?: $result, $parsed, $parsed === null ? 'Could not parse Gemini JSON response.' : ''];
    }

    private function decodeJsonText(string $text): ?array
    {
        $trimmed = trim($text);
        $trimmed = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $trimmed);
        $decoded = json_decode($trimmed, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function checkReadiness(): array
    {
        if (!filter_var(config('ollama_enabled', env('OLLAMA_ENABLED', 'true')), FILTER_VALIDATE_BOOL)) {
            return ['ok' => false, 'error' => 'AI Evaluation is disabled in Admin Settings.'];
        }
        $res = $this->testConnection();
        if (!($res['ok'] ?? false)) {
            return ['ok' => false, 'error' => $res['error'] ?: 'AI provider is not reachable.'];
        }
        return ['ok' => true, 'error' => ''];
    }

    public function testConnection(): array
    {
        $mode = (string) config('ollama_mode', 'local');
        if ($mode === 'gemini') {
            $apiKey = trim((string) config('gemini_api_key', ''));
            if ($apiKey === '') {
                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Gemini API Key is empty.'];
            }
            $url = 'https://generativelanguage.googleapis.com/v1beta/models?key=' . urlencode($apiKey);
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
            $result = curl_exec($ch);
            $error = curl_error($ch);
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return [
                'ok' => $result !== false && $status >= 200 && $status < 300,
                'status' => $status,
                'body' => $result,
                'error' => $error ?: ($status >= 400 ? 'Invalid Gemini API Key or quota issue' : ''),
            ];
        }

        $url = rtrim((string) config('ollama_base_url', env('OLLAMA_BASE_URL', 'http://host.docker.internal:11434')), '/') . '/api/tags';
        $ch = curl_init($url);
        
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5];
        if ($mode === 'cloud' && config('ollama_api_key', '')) {
            $options[CURLOPT_HTTPHEADER] = ['Authorization: Bearer ' . config('ollama_api_key', '')];
        }
        curl_setopt_array($ch, $options);
        
        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'ok' => $result !== false && $status >= 200 && $status < 300,
            'status' => $status,
            'body' => $result,
            'error' => $error,
        ];
    }

    public function getModels(): array
    {
        $mode = (string) config('ollama_mode', 'local');
        if ($mode === 'gemini') {
            $apiKey = trim((string) config('gemini_api_key', ''));
            if ($apiKey === '') {
                return [];
            }
            $url = 'https://generativelanguage.googleapis.com/v1beta/models?key=' . urlencode($apiKey);
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
            $result = curl_exec($ch);
            curl_close($ch);
            if ($result !== false) {
                $decoded = json_decode($result, true);
                $names = [];
                foreach ($decoded['models'] ?? [] as $m) {
                    if (in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)) {
                        $name = str_replace('models/', '', (string)$m['name']);
                        if (str_starts_with($name, 'gemini-') && !str_contains($name, 'tts') && !str_contains($name, 'image')) {
                            $names[] = $name;
                        }
                    }
                }
                return $names;
            }
            return [];
        }

        $url = rtrim((string) config('ollama_base_url', env('OLLAMA_BASE_URL', 'http://host.docker.internal:11434')), '/') . '/api/tags';
        $ch = curl_init($url);
        
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5];
        if ($mode === 'cloud' && config('ollama_api_key', '')) {
            $options[CURLOPT_HTTPHEADER] = ['Authorization: Bearer ' . config('ollama_api_key', '')];
        }
        curl_setopt_array($ch, $options);
        
        $result = curl_exec($ch);
        curl_close($ch);
        
        if ($result !== false) {
            $decoded = json_decode($result, true);
            if (isset($decoded['models']) && is_array($decoded['models'])) {
                return array_map(function($m) { return $m['name']; }, $decoded['models']);
            }
        }
        return [];
    }

    private function buildPrompt(string $question, string $answer): string
    {
        $defaultPrompt = "You are an interview evaluator. Review the candidate answer and return only valid JSON with these keys: relevance_score, clarity_score, confidence_score, professionalism_score, feedback, suggestion. Scores must be numbers between 0 and 10. Keep feedback and suggestion concise.";
        $systemPrompt = config('ollama_system_prompt', $defaultPrompt);
        if (trim($systemPrompt) === '') {
            $systemPrompt = $defaultPrompt;
        }
        return "{$systemPrompt}\n\nQuestion: {$question}\n\nCandidate Answer: {$answer}";
    }

    private function normalize(array $data): array
    {
        $scores = [];
        foreach (['relevance_score', 'clarity_score', 'confidence_score', 'professionalism_score'] as $key) {
            $scores[$key] = max(0, min(10, (float) ($data[$key] ?? 5)));
        }
        $scores['feedback'] = trim((string) ($data['feedback'] ?? 'Solid answer with room for improvement.'));
        $scores['suggestion'] = trim((string) ($data['suggestion'] ?? 'Use a more structured STAR-style response.'));
        $scores['total_score'] = array_sum(array_intersect_key($scores, array_flip(['relevance_score', 'clarity_score', 'confidence_score', 'professionalism_score'])));
        return $scores;
    }

    private function fallbackScores(string $question, string $answer, string $reason): array
    {
        $clean = trim(strip_tags($answer));
        if ($clean === '') {
            return [
                'relevance_score' => 0,
                'clarity_score' => 0,
                'confidence_score' => 0,
                'professionalism_score' => 0,
                'feedback' => 'No answer submitted. ' . $reason,
                'suggestion' => 'Provide a complete response within the exam time limit.',
            ];
        }
        $wordCount = str_word_count($clean);
        $hasLetters = preg_match('/[aeiou]{1}/i', $clean) && strlen($clean) >= 8;
        if ($wordCount < 3 || !$hasLetters || preg_match('/^(.)\1{4,}$/', preg_replace('/\s+/', '', $clean))) {
            return [
                'relevance_score' => 0,
                'clarity_score' => 0,
                'confidence_score' => 0,
                'professionalism_score' => 0,
                'feedback' => 'Answer is too short or appears invalid/gibberish. ' . $reason,
                'suggestion' => 'Write a clear, meaningful answer relevant to the question.',
            ];
        }
        $relevance = str_word_count($answer) >= 12 ? 7 : 5;
        $clarity = $wordCount >= 20 ? 7 : 5;
        $confidence = preg_match('/\b(can|will|have|led|built|solved|improved)\b/i', $answer) ? 7 : 5;
        $professionalism = preg_match('/\b(thank|team|project|experience|responsible)\b/i', $answer) ? 7 : 6;
        return [
            'relevance_score' => $relevance,
            'clarity_score' => $clarity,
            'confidence_score' => $confidence,
            'professionalism_score' => $professionalism,
            'feedback' => 'Automated fallback evaluation was used. ' . $reason,
            'suggestion' => 'Add clearer examples, measurable outcomes, and a more professional structure.',
        ];
    }
}
