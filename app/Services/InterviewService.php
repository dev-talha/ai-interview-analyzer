<?php
namespace App\Services;

use App\Models\Answer;
use App\Models\InterviewSession;

class InterviewService
{
    public function finalize(int $sessionId, array $questions, array $answers, bool $timedOut = false): void
    {
        $ollama = new OllamaService();
        $allScores = [];
        $strengths = [];
        $weaknesses = [];
        $suggestions = [];
        $answeredCount = 0;

        $answeredItems = [];
        foreach ($questions as $question) {
            $answerText = trim($answers[$question['id']] ?? '');
            if ($answerText !== '') {
                $answeredCount++;
                $answeredItems[] = [
                    'id' => (int)$question['id'],
                    'question_text' => (string)$question['question_text'],
                    'answer' => $answerText,
                ];
            }
        }

        $batchResults = $ollama->analyzeBatch($sessionId, $answeredItems);

        foreach ($questions as $question) {
            $qid = (int)$question['id'];
            $answerText = trim($answers[$qid] ?? '');
            if ($answerText === '') {
                $result = [
                    'relevance_score' => 0,
                    'clarity_score' => 0,
                    'confidence_score' => 0,
                    'professionalism_score' => 0,
                    'total_score' => 0,
                    'feedback' => 'No answer submitted.',
                    'suggestion' => 'Provide a complete response within the exam time limit.',
                ];
            } else {
                $result = $batchResults[$qid] ?? $ollama->analyzeAnswer($sessionId, $qid, (string)$question['question_text'], $answerText);
            }
            $allScores[] = $result['total_score'];
            $strengths[] = 'Q' . $qid . ': ' . $result['feedback'];
            $weaknesses[] = 'Q' . $qid . ': Improve clarity or structure where needed.';
            $suggestions[] = 'Q' . $qid . ': ' . $result['suggestion'];

            Answer::create([
                'session_id' => $sessionId,
                'question_id' => $qid,
                'answer_text' => $answerText,
                'relevance_score' => $result['relevance_score'],
                'clarity_score' => $result['clarity_score'],
                'confidence_score' => $result['confidence_score'],
                'professionalism_score' => $result['professionalism_score'],
                'total_score' => $result['total_score'],
                'feedback' => $result['feedback'],
                'suggestion' => $result['suggestion'],
            ]);
        }

        $overall = count($allScores) ? round((array_sum($allScores) / (count($allScores) * 40)) * 100, 2) : 0;
        $level = $overall >= 80 ? 'Excellent' : ($overall >= 65 ? 'Good' : ($overall >= 50 ? 'Average' : 'Needs Improvement'));

        InterviewSession::complete($sessionId, [
            'answered_questions' => $answeredCount,
            'overall_score' => $overall,
            'performance_level' => $level,
            'final_feedback' => ($timedOut ? '[Auto-submitted on time limit] ' : '') . "Overall performance is {$level}. The candidate showed promise with opportunities to improve structure, specificity, and confidence.",
            'strengths' => implode("\n", $strengths),
            'weaknesses' => implode("\n", $weaknesses),
            'suggestions' => implode("\n", $suggestions),
            'timed_out' => $timedOut ? 1 : 0,
        ]);
    }
}
