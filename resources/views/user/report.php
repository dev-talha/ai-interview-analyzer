<?php if (!$session): ?>
<p>Report not found.</p>
<?php else:
  $isCompleted = ($session['session_status'] ?? '') === 'completed';
  $canResume = !$isCompleted && !empty($session['question_ids']) && (empty($session['expires_at']) || strtotime((string)$session['expires_at']) > time());
  $isExpired = !$isCompleted && !empty($session['expires_at']) && strtotime((string)$session['expires_at']) <= time();
?>
<div class="row g-4">
  <div class="col-lg-4">
    <div class="card border-0 shadow-sm h-100">
      <div class="card-body p-4">
        <div class="text-secondary small mb-2">Session #<?= $session['id'] ?></div>
        <h1 class="h3 mb-1"><?= e($session['category_name']) ?></h1>
        <p class="text-secondary"><?= formatDate($session['created_at']) ?></p>
        <?php if ($isCompleted): ?>
          <div class="score-ring mb-3"><span><?= e((string) $session['overall_score']) ?>%</span></div>
          <div class="badge text-bg-primary mb-3"><?= e($session['performance_level']) ?></div>
          <?php if (!empty($session['timed_out'])): ?>
            <div class="badge text-bg-warning text-dark mb-3 ms-1">Auto-Submitted (Time Up)</div>
          <?php endif; ?>
          <p><?= e($session['final_feedback']) ?></p>
        <?php else: ?>
          <div class="badge <?= $canResume ? 'text-bg-warning text-dark' : 'text-bg-danger' ?> mb-3">
            <?= $canResume ? 'In Progress (Not Submitted)' : ($isExpired ? 'Expired (Not Submitted)' : 'Not Submitted') ?>
          </div>
          <p class="text-secondary small mb-3">This interview session was not submitted, so no AI evaluation or score is available.</p>
          <?php if ($canResume && (int)$session['user_id'] === (int)(auth()['id'] ?? 0)): ?>
            <a href="/interview/show?session=<?= $session['id'] ?>" class="btn btn-primary btn-sm w-100">Resume Interview →</a>
          <?php endif; ?>
        <?php endif; ?>

        <?php if ((auth()['role'] ?? '') === 'admin'):
          $tabSw = (int)($session['tab_switch_count'] ?? 0);
          $blurCnt = (int)($session['window_blur_count'] ?? 0);
          $pasteCnt = (int)($session['paste_count'] ?? 0);
          $pLogs = json_decode((string)($session['proctoring_logs'] ?? '[]'), true) ?: [];
        ?>
        <div class="mt-3 pt-3 border-top">
          <div class="fw-semibold small mb-2">Exam Integrity &amp; Proctoring</div>
          <div class="d-flex flex-wrap gap-1 mb-2">
            <span class="badge <?= $tabSw > 0 ? 'text-bg-danger' : 'text-bg-light border' ?>">Tab Switches: <?= $tabSw ?></span>
            <span class="badge <?= $blurCnt > 0 ? 'text-bg-warning text-dark' : 'text-bg-light border' ?>">App Switches: <?= $blurCnt ?></span>
            <span class="badge <?= $pasteCnt > 0 ? 'text-bg-danger' : 'text-bg-light border' ?>">Pastes: <?= $pasteCnt ?></span>
          </div>
          <?php if ($pLogs): ?>
            <div class="small text-secondary" style="max-height: 180px; overflow-y: auto;">
              <?php foreach ($pLogs as $log):
                $evLabel = match ($log['type'] ?? '') {
                  'tab_switch'  => 'Tab Switch',
                  'window_blur' => 'App Switch',
                  'paste'       => 'Copy-Paste',
                  default       => (string)($log['type'] ?? ''),
                };
              ?>
                <div class="border-bottom py-1">
                  <strong><?= e($evLabel) ?></strong>
                  <?php if (!empty($log['detail'])): ?> — <?= e($log['detail']) ?><?php endif; ?>
                  <span class="text-muted ms-1">(<?= e($log['at'] ?? '') ?>)</span>
                </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <div class="small text-success">No suspicious activity recorded.</div>
          <?php endif; ?>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <?php if (!$isCompleted): ?>
      <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-4 text-center py-5">
          <div class="fs-2 mb-2">📝</div>
          <h2 class="h5 mb-2">Interview Not Submitted</h2>
          <p class="text-secondary mb-3">
            <?= $canResume
              ? 'You have not submitted this interview yet. You can still resume and submit your answers before the timer runs out.'
              : 'This interview session was left without submitting, so AI analysis was not generated.' ?>
          </p>
          <?php if ($canResume && (int)$session['user_id'] === (int)(auth()['id'] ?? 0)): ?>
            <a href="/interview/show?session=<?= $session['id'] ?>" class="btn btn-primary">Resume Interview →</a>
          <?php else: ?>
            <a href="/interview/start" class="btn btn-outline-primary">Start New Interview</a>
          <?php endif; ?>
        </div>
      </div>
    <?php else: ?>
      <div class="card border-0 shadow-sm mb-4">
        <div class="card-body p-4">
          <h2 class="h5">Strengths</h2>
          <pre class="report-pre"><?= e($session['strengths']) ?></pre>
          <h2 class="h5">Weaknesses</h2>
          <pre class="report-pre"><?= e($session['weaknesses']) ?></pre>
          <h2 class="h5">Suggestions</h2>
          <pre class="report-pre mb-0"><?= e($session['suggestions']) ?></pre>
        </div>
      </div>
    <?php endif; ?>
    <?php foreach ($answers as $index => $answer): ?>
    <div class="card border-0 shadow-sm mb-3">
      <div class="card-body p-4">
        <h3 class="h6 mb-3">Question <?= $index + 1 ?>: <?= e($answer['question_text']) ?></h3>
        <p><strong>Your answer:</strong> <?= e($answer['answer_text']) ?></p>
        <div class="row g-2 mb-3 small">
          <div class="col-md-3"><div class="stat-chip">Relevance: <?= e((string) $answer['relevance_score']) ?>/10</div></div>
          <div class="col-md-3"><div class="stat-chip">Clarity: <?= e((string) $answer['clarity_score']) ?>/10</div></div>
          <div class="col-md-3"><div class="stat-chip">Confidence: <?= e((string) $answer['confidence_score']) ?>/10</div></div>
          <div class="col-md-3"><div class="stat-chip">Professionalism: <?= e((string) $answer['professionalism_score']) ?>/10</div></div>
        </div>
        <p class="mb-1"><strong>Feedback:</strong> <?= e($answer['feedback']) ?></p>
        <p class="mb-0"><strong>Suggestion:</strong> <?= e($answer['suggestion']) ?></p>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
