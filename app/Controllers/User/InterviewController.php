<?php
namespace App\Controllers\User;

use App\Core\Controller;
use App\Models\Category;
use App\Models\InterviewSession;
use App\Models\Question;
use App\Services\InterviewService;

class InterviewController extends Controller
{
    public function create(): void
    {
        requireAuth();
        $this->render('user/interview_start', ['categories' => Category::all('id ASC')]);
    }

    public function store(): void
    {
        requireAuth();
        $categoryId = (int) ($_POST['category_id'] ?? 0);
        $questionLimit = max(1, min(100, (int) config('questions_per_session', 30)));
        $durationMinutes = max(0, min(240, (int) config('exam_duration_minutes', 40)));
        $questions = Question::byCategory($categoryId, $questionLimit);
        if (!$questions) {
            flash('error', 'No active questions found in this category.');
            redirect('/interview/start');
        }
        $startedAt = date('Y-m-d H:i:s');
        $expiresAt = $durationMinutes > 0 ? date('Y-m-d H:i:s', time() + ($durationMinutes * 60)) : null;

        $sessionId = InterviewSession::create([
            'user_id' => auth()['id'],
            'category_id' => $categoryId,
            'total_questions' => count($questions),
            'duration_minutes' => $durationMinutes,
            'started_at' => $startedAt,
            'expires_at' => $expiresAt,
        ]);
        $_SESSION['interview_questions'][$sessionId] = $questions;
        redirect('/interview/show?session=' . $sessionId);
    }

    public function show(): void
    {
        requireAuth();
        $sessionId = (int) ($_GET['session'] ?? 0);
        $session = InterviewSession::find($sessionId);
        $questions = $_SESSION['interview_questions'][$sessionId] ?? [];
        if (!$session || !$questions || (int)$session['user_id'] !== (int)auth()['id']) {
            flash('error', 'Interview session not found.');
            redirect('/dashboard');
        }
        if (($session['session_status'] ?? '') === 'completed') {
            redirect('/history/view?id=' . $sessionId);
        }

        $remainingSeconds = null;
        if (!empty($session['expires_at'])) {
            $remainingSeconds = max(0, strtotime((string)$session['expires_at']) - time());
        }

        $this->render('user/interview_show', [
            'session' => $session,
            'questions' => $questions,
            'remainingSeconds' => $remainingSeconds,
        ]);
    }

    public function submit(): void
    {
        requireAuth();
        $sessionId = (int) ($_POST['session_id'] ?? 0);
        $session = InterviewSession::find($sessionId);
        $questions = $_SESSION['interview_questions'][$sessionId] ?? [];
        if (!$session || !$questions || (int)$session['user_id'] !== (int)auth()['id']) {
            flash('error', 'Session expired. Please start again.');
            redirect('/dashboard');
        }
        if (($session['session_status'] ?? '') === 'completed') {
            redirect('/history/view?id=' . $sessionId);
        }

        $timedOut = ($_POST['timed_out'] ?? '0') === '1';
        if (!$timedOut && !empty($session['expires_at']) && time() > (strtotime((string)$session['expires_at']) + 15)) {
            $timedOut = true;
        }

        (new InterviewService())->finalize($sessionId, $questions, $_POST['answers'] ?? [], $timedOut);
        unset($_SESSION['interview_questions'][$sessionId]);
        flash($timedOut ? 'warning' : 'success', $timedOut ? 'Time expired — submitted answers were analyzed automatically.' : 'Interview analyzed successfully.');
        redirect('/history/view?id=' . $sessionId);
    }

    public function transcribe(): void
    {
        requireAuth();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_FILES['audio'])) {
            http_response_code(400);
            echo json_encode(['error' => 'No audio file provided.']);
            return;
        }

        $apiKey = config('groq_api_key', '');
        $baseUrl = config('groq_base_url', 'https://api.groq.com/openai/v1/audio/transcriptions');

        if (empty($apiKey)) {
            http_response_code(500);
            echo json_encode(['error' => 'Groq API Key is not configured in Admin Settings.']);
            return;
        }

        $fileTmpPath = $_FILES['audio']['tmp_name'];
        $fileName = $_FILES['audio']['name'];
        $mimeType = mime_content_type($fileTmpPath);

        $cfile = new \CURLFile($fileTmpPath, $mimeType, $fileName);

        $postData = [
            'file' => $cfile,
            'model' => 'whisper-large-v3'
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $baseUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: multipart/form-data'
        ]);

        $response = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($err || $httpCode !== 200) {
            http_response_code(500);
            echo json_encode(['error' => 'Groq AI Transcription Failed.', 'details' => $response]);
            return;
        }

        $data = json_decode($response, true);
        echo json_encode(['text' => $data['text'] ?? '']);
    }

    public function proctor(): void
    {
        requireAuth();
        header('Content-Type: application/json');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
            return;
        }

        $raw = file_get_contents('php://input');
        $payload = json_decode($raw ?: '', true);
        if (!is_array($payload)) {
            $payload = $_POST;
        }

        $sessionId = (int)($payload['session_id'] ?? 0);
        $eventType = trim((string)($payload['event_type'] ?? ''));
        $detail = trim((string)($payload['detail'] ?? ''));

        if ($sessionId <= 0 || !in_array($eventType, ['tab_switch', 'window_blur', 'paste'], true)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid proctoring event']);
            return;
        }

        $counts = InterviewSession::recordProctoringEvent($sessionId, (int)auth()['id'], $eventType, $detail);
        if ($counts === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Active session not found']);
            return;
        }

        echo json_encode(['ok' => true, 'counts' => $counts]);
    }
}
