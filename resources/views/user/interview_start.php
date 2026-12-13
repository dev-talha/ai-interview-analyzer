<div class="row justify-content-center">
  <div class="col-lg-7">
    <div class="card border-0 shadow-sm">
      <div class="card-body p-4 p-lg-5">
        <h1 class="h3 mb-3">Start a new interview</h1>
        <?php $apiReady = (bool)($apiStatus['ok'] ?? true); ?>
        <?php if (!$apiReady): ?>
          <div class="alert alert-danger" role="alert">
            <strong>⚠️ AI Evaluation API is not connected!</strong><br>
            Please inform the Administrator before starting the exam.
            <?php if (!empty($apiStatus['error'])): ?>
              <div class="small mt-1 text-muted">Details: <?= e($apiStatus['error']) ?></div>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <form method="post" action="/interview/start">
          <input type="hidden" name="_token" value="<?= csrf_token() ?>">
          <div class="mb-3">
            <label class="form-label">Interview Category</label>
            <select name="category_id" class="form-select" required <?= !$apiReady ? 'disabled' : '' ?>>
              <option value="">Select a category</option>
              <?php foreach ($categories as $category): ?>
              <option value="<?= $category['id'] ?>" <?= (isset($_GET['category_id']) && $_GET['category_id'] == $category['id']) ? 'selected' : '' ?>><?= e($category['category_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <?php $durMin = (int)config('exam_duration_minutes', 40); ?>
            <div class="form-text">
              Up to <?= (int)config('questions_per_session', 30) ?> questions will be loaded
              <?= $durMin > 0 ? "with a <strong>{$durMin}-minute</strong> exam timer (auto-submits when time ends)." : 'with no time limit.' ?>
            </div>
          </div>
          <button class="btn btn-primary" <?= !$apiReady ? 'disabled' : '' ?>>Load Questions</button>
        </form>
      </div>
    </div>
  </div>
</div>
