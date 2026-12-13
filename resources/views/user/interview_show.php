<?php
$sttApproach = config('stt_approach', 'browser');
$totalQs = count($questions);
$hasTimer = isset($remainingSeconds) && $remainingSeconds !== null;
?>
<div class="sticky-top bg-body-tertiary py-2 mb-3 border-bottom" style="z-index: 1020;">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
      <h1 class="h4 mb-0">Interview Session #<?= $session['id'] ?></h1>
      <p class="text-secondary small mb-0">Answer all questions before submitting<?= $hasTimer ? ' or before the timer expires' : '' ?>.</p>
    </div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
      <?php if ($hasTimer): ?>
        <span id="examTimerBadge" class="badge text-bg-dark px-3 py-2 fs-6 font-monospace">⏱ --:--</span>
      <?php endif; ?>
      <span class="badge text-bg-light border px-3 py-2 fs-6" id="answeredCounter">0 / <?= $totalQs ?> Answered</span>
    </div>
  </div>
  <div class="progress mt-2" style="height: 6px;">
    <div id="examProgressBar" class="progress-bar bg-primary" role="progressbar" style="width: 0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
  </div>
  <div id="proctorWarning" class="alert alert-warning py-2 px-3 small mt-2 mb-0 d-none" role="alert"></div>
</div>
<form method="post" action="/interview/submit" id="examForm" onsubmit="showLoading()">
  <input type="hidden" name="_token" value="<?= csrf_token() ?>">
  <input type="hidden" name="session_id" value="<?= $session['id'] ?>">
  <input type="hidden" name="timed_out" id="timedOutInput" value="0">
  <div class="row g-4">
    <?php foreach ($questions as $index => $question): ?>
    <div class="col-12">
      <div class="card border-0 shadow-sm">
        <div class="card-body p-4">
          <label class="form-label fw-semibold">Question <?= $index + 1 ?>: <?= e($question['question_text']) ?></label>
          <div class="position-relative">
             <textarea id="answer_<?= $question['id'] ?>" name="answers[<?= $question['id'] ?>]" class="form-control pb-5" rows="5" required placeholder="Write your answer here or click Voice Answer..."></textarea>
             <div class="position-absolute bottom-0 start-0 end-0 px-2 pb-2 d-flex justify-content-between align-items-center pointer-events-none">
               <span id="voiceStatus_<?= $question['id'] ?>" class="badge text-bg-light border text-secondary small d-none" style="max-width: 65%; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"></span>
               <button type="button" class="btn btn-sm btn-outline-danger ms-auto" style="pointer-events: auto;" onclick="toggleRecording(this, <?= $question['id'] ?>)">
                 🎤 Voice Answer
               </button>
             </div>
          </div>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <div class="mt-4 d-flex justify-content-end">
    <button type="submit" class="btn btn-primary btn-lg" id="submitBtn">
      <span id="btnText">Submit for AI Analysis</span>
      <span id="loadingSpinner" class="spinner-border spinner-border-sm ms-2 d-none" role="status" aria-hidden="true"></span>
    </button>
  </div>
</form>

<!-- AI Analysis Loading Overlay -->
<style>
#aiAnalysisOverlay {
  position: fixed;
  inset: 0;
  z-index: 2000;
  background: rgba(15, 23, 42, 0.78);
  backdrop-filter: blur(6px);
  -webkit-backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 1rem;
  opacity: 0;
  transition: opacity 220ms ease;
}
#aiAnalysisOverlay.show {
  opacity: 1;
}
#aiAnalysisOverlay.d-none {
  display: none !important;
}
@keyframes aiPulseRing {
  0%, 100% { transform: scale(1); box-shadow: 0 0 0 0 rgba(99, 102, 241, 0.45); }
  50% { transform: scale(1.06); box-shadow: 0 0 0 16px rgba(99, 102, 241, 0); }
}
.ai-pulse-icon {
  width: 68px;
  height: 68px;
  border-radius: 50%;
  background: linear-gradient(135deg, #4f46e5, #7c3aed);
  color: #fff;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 2rem;
  animation: aiPulseRing 1.6s ease-in-out infinite;
}
</style>
<div id="aiAnalysisOverlay" class="d-none" role="dialog" aria-modal="true" aria-labelledby="aiOverlayTitle">
  <div class="card border-0 shadow-lg rounded-4 text-center p-4 p-md-5" style="max-width: 440px; width: 100%;">
    <div class="mb-3">
      <span class="ai-pulse-icon">🤖</span>
    </div>
    <h2 id="aiOverlayTitle" class="h4 fw-bold mb-2">AI is Evaluating Your Answers</h2>
    <p id="aiOverlayStepText" class="text-secondary small mb-3">Collecting and organizing your responses...</p>
    <div class="progress mb-3" style="height: 10px;">
      <div id="aiOverlayProgress" class="progress-bar progress-bar-striped progress-bar-animated bg-primary" style="width: 15%;"></div>
    </div>
    <div class="small text-muted">Please wait — do not close or refresh this window.</div>
  </div>
</div>

<script>
const sttApproach = "<?= $sttApproach ?>";
let activeRecorder = null;
let activeStream = null;
let activeBtn = null;
let activeQId = null;
let activeVoiceTimer = null;
let voiceSeconds = 0;
let isRecording = false;
let audioChunks = [];

function showLoading() {
  document.getElementById('btnText').innerText = 'Analyzing answers...';
  document.getElementById('loadingSpinner').classList.remove('d-none');
  setTimeout(() => {
    document.getElementById('submitBtn').disabled = true;
  }, 10);

  const overlay = document.getElementById('aiAnalysisOverlay');
  const stepText = document.getElementById('aiOverlayStepText');
  const bar = document.getElementById('aiOverlayProgress');
  if (overlay) {
    overlay.classList.remove('d-none');
    requestAnimationFrame(() => overlay.classList.add('show'));
    const steps = [
      { pct: 25, text: 'Collecting and organizing your responses...' },
      { pct: 48, text: 'Evaluating relevance & technical clarity...' },
      { pct: 70, text: 'Checking confidence & professionalism...' },
      { pct: 88, text: 'Generating personalized feedback & suggestions...' },
      { pct: 95, text: 'Finalizing your scorecard report...' }
    ];
    let idx = 0;
    setInterval(() => {
      idx = Math.min(idx + 1, steps.length - 1);
      if (stepText) stepText.textContent = steps[idx].text;
      if (bar) bar.style.width = steps[idx].pct + '%';
    }, 1700);
  }
}

function setVoiceStatus(qId, text, badgeClass = 'text-bg-light text-secondary') {
  const el = document.getElementById('voiceStatus_' + qId);
  if (!el) return;
  if (!text) {
    el.classList.add('d-none');
    el.textContent = '';
    return;
  }
  el.className = 'badge border small ' + badgeClass;
  el.textContent = text;
  el.classList.remove('d-none');
}

function startVoiceTicker(qId, label) {
  clearInterval(activeVoiceTimer);
  voiceSeconds = 0;
  setVoiceStatus(qId, label + ' 00:00', 'text-bg-danger text-white border-danger');
  activeVoiceTimer = setInterval(() => {
    voiceSeconds++;
    const mm = String(Math.floor(voiceSeconds / 60)).padStart(2, '0');
    const ss = String(voiceSeconds % 60).padStart(2, '0');
    setVoiceStatus(qId, label + ' ' + mm + ':' + ss, 'text-bg-danger text-white border-danger');
  }, 1000);
}

function appendVoiceText(textarea, text) {
  const clean = (text || '').trim();
  if (!clean) return;
  const current = textarea.value;
  textarea.value = current + (current && !current.endsWith(' ') && !current.endsWith('\n') ? ' ' : '') + clean;
  textarea.dispatchEvent(new Event('input', { bubbles: true }));
}

function resetVoiceBtn(btn) {
  if (!btn) return;
  btn.innerHTML = '🎤 Voice Answer';
  btn.classList.remove('btn-danger');
  btn.classList.add('btn-outline-danger');
  btn.disabled = false;
}

function toggleRecording(btn, qId) {
    const textarea = document.getElementById('answer_' + qId);

    if (isRecording) {
        if (activeBtn !== btn) {
            alert("Please stop the current recording first.");
            return;
        }
        stopRecording();
        return;
    }

    activeBtn = btn;
    activeQId = qId;
    if (sttApproach === 'browser') {
        startBrowserSTT(btn, textarea, qId);
    } else {
        startGroqSTT(btn, textarea, qId);
    }
}

// Approach A: Browser Native STT
function startBrowserSTT(btn, textarea, qId) {
    const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!SpeechRecognition) {
        alert("Your browser does not support built-in Voice Recognition. Please use Google Chrome / Edge, or ask Admin to enable Groq Whisper STT.");
        activeBtn = null;
        activeQId = null;
        return;
    }
    const recognition = new SpeechRecognition();
    recognition.continuous = true;
    recognition.interimResults = true;
    recognition.lang = 'en-US';

    recognition.onstart = function() {
        isRecording = true;
        btn.innerHTML = '⏹ Stop';
        btn.classList.remove('btn-outline-danger');
        btn.classList.add('btn-danger');
        startVoiceTicker(qId, '🔴 Listening');
    };

    recognition.onresult = function(event) {
        let finalTranscripts = '';
        let interimTranscripts = '';
        for (let i = event.resultIndex; i < event.results.length; i++) {
            if (event.results[i].isFinal) {
                finalTranscripts += event.results[i][0].transcript + ' ';
            } else {
                interimTranscripts += event.results[i][0].transcript;
            }
        }
        if (finalTranscripts) {
            appendVoiceText(textarea, finalTranscripts);
        }
        if (interimTranscripts) {
            setVoiceStatus(qId, '🔴 ' + interimTranscripts.trim(), 'text-bg-danger text-white border-danger');
        }
    };

    recognition.onerror = function(event) {
        console.error('Speech recognition error:', event.error);
        if (event.error === 'not-allowed') {
            alert('Microphone permission denied. Please allow microphone access in your browser.');
        }
        stopRecording();
    };

    recognition.onend = function() {
        if (isRecording) {
            clearInterval(activeVoiceTimer);
            isRecording = false;
            resetVoiceBtn(btn);
            setVoiceStatus(qId, '', '');
            activeRecorder = null;
            activeBtn = null;
            activeQId = null;
        }
    };

    activeRecorder = recognition;
    recognition.start();
}

// Approach B: Groq API Backend STT
async function startGroqSTT(btn, textarea, qId) {
    try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        activeStream = stream;
        const mediaRecorder = new MediaRecorder(stream);
        audioChunks = [];

        mediaRecorder.ondataavailable = event => {
            if (event.data && event.data.size > 0) {
                audioChunks.push(event.data);
            }
        };

        mediaRecorder.onstop = async () => {
            clearInterval(activeVoiceTimer);
            if (activeStream) {
                activeStream.getTracks().forEach(t => t.stop());
                activeStream = null;
            }
            btn.innerHTML = '⏳ Processing...';
            btn.disabled = true;
            setVoiceStatus(qId, '⏳ Transcribing audio...', 'text-bg-warning text-dark border-warning');

            const audioBlob = new Blob(audioChunks, { type: 'audio/webm' });
            const formData = new FormData();
            formData.append('_token', '<?= csrf_token() ?>');
            formData.append('audio', audioBlob, 'recording.webm');

            try {
                const res = await fetch('/interview/transcribe', {
                    method: 'POST',
                    body: formData
                });
                const data = await res.json();
                if (res.ok && data.text) {
                    appendVoiceText(textarea, data.text);
                    setVoiceStatus(qId, '✅ Voice added', 'text-bg-success text-white border-success');
                    setTimeout(() => setVoiceStatus(qId, '', ''), 2500);
                } else {
                    setVoiceStatus(qId, '', '');
                    alert('Error: ' + (data.error || 'Failed to transcribe via Groq'));
                }
            } catch (e) {
                setVoiceStatus(qId, '', '');
                alert('Transcription failed: ' + e.message);
            }

            resetVoiceBtn(btn);
            activeRecorder = null;
            activeBtn = null;
            activeQId = null;
        };

        mediaRecorder.start();
        activeRecorder = mediaRecorder;
        isRecording = true;
        btn.innerHTML = '⏹ Stop';
        btn.classList.remove('btn-outline-danger');
        btn.classList.add('btn-danger');
        startVoiceTicker(qId, '🔴 Recording');
    } catch (err) {
        alert("Microphone access denied or unavailable.");
        activeBtn = null;
        activeQId = null;
    }
}

function stopRecording() {
    clearInterval(activeVoiceTimer);
    isRecording = false;
    if (sttApproach === 'browser' && activeRecorder) {
        try { activeRecorder.stop(); } catch (_) {}
        resetVoiceBtn(activeBtn);
        if (activeQId !== null) setVoiceStatus(activeQId, '', '');
        activeRecorder = null;
        activeBtn = null;
        activeQId = null;
    } else if (activeRecorder && activeRecorder.state !== 'inactive') {
        activeRecorder.stop();
    }
}

(function initExamProgressAndDraft() {
    const sessionId = <?= (int)$session['id'] ?>;
    const totalQs = <?= (int)$totalQs ?>;
    const draftKey = 'interview_draft_' + sessionId;
    const textareas = Array.from(document.querySelectorAll('textarea[id^="answer_"]'));
    const counterEl = document.getElementById('answeredCounter');
    const barEl = document.getElementById('examProgressBar');
    const formEl = document.getElementById('examForm');

    const updateProgress = () => {
        const answered = textareas.filter(t => t.value.trim().length > 0).length;
        const pct = totalQs > 0 ? Math.round((answered / totalQs) * 100) : 0;
        if (counterEl) counterEl.textContent = answered + ' / ' + totalQs + ' Answered';
        if (barEl) {
            barEl.style.width = pct + '%';
            barEl.setAttribute('aria-valuenow', String(pct));
        }
    };

    const saveDraft = () => {
        try {
            const data = {};
            textareas.forEach(t => { data[t.id] = t.value; });
            localStorage.setItem(draftKey, JSON.stringify(data));
        } catch (_) {}
    };

    try {
        const raw = localStorage.getItem(draftKey);
        if (raw) {
            const saved = JSON.parse(raw);
            textareas.forEach(t => {
                if (saved[t.id] && !t.value) t.value = saved[t.id];
            });
        }
    } catch (_) {}

    textareas.forEach(t => {
        t.addEventListener('input', () => {
            updateProgress();
            saveDraft();
        });
    });

    if (formEl) {
        formEl.addEventListener('submit', () => {
            try { localStorage.removeItem(draftKey); } catch (_) {}
        });
    }

    updateProgress();
})();

<?php if ($hasTimer): ?>
(function initExamTimer() {
    let remaining = <?= (int)$remainingSeconds ?>;
    const badge = document.getElementById('examTimerBadge');
    const form = document.getElementById('examForm');
    const timedOutInput = document.getElementById('timedOutInput');
    let submitted = false;

    const formatTime = (secs) => {
        const s = Math.max(0, secs);
        const hrs = Math.floor(s / 3600);
        const mins = Math.floor((s % 3600) / 60);
        const remS = s % 60;
        const mm = String(mins).padStart(2, '0');
        const ss = String(remS).padStart(2, '0');
        return hrs > 0 ? String(hrs).padStart(2, '0') + ':' + mm + ':' + ss : mm + ':' + ss;
    };

    const autoSubmitExam = () => {
        if (submitted || !form) return;
        submitted = true;
        if (isRecording) {
            try { stopRecording(); } catch (_) {}
        }
        document.querySelectorAll('textarea[id^="answer_"]').forEach(t => t.removeAttribute('required'));
        if (timedOutInput) timedOutInput.value = '1';
        if (badge) {
            badge.className = 'badge text-bg-danger px-3 py-2 fs-6 font-monospace';
            badge.textContent = '⏱ 00:00 (Auto-submitting...)';
        }
        showLoading();
        form.submit();
    };

    const render = () => {
        if (!badge) return;
        badge.textContent = '⏱ ' + formatTime(remaining);
        if (remaining <= 300) {
            badge.className = 'badge text-bg-danger px-3 py-2 fs-6 font-monospace';
        } else if (remaining <= 600) {
            badge.className = 'badge text-bg-warning text-dark px-3 py-2 fs-6 font-monospace';
        } else {
            badge.className = 'badge text-bg-dark px-3 py-2 fs-6 font-monospace';
        }
    };

    render();
    if (remaining <= 0) {
        autoSubmitExam();
        return;
    }

    const timerId = setInterval(() => {
        remaining--;
        render();
        if (remaining <= 0) {
            clearInterval(timerId);
            autoSubmitExam();
        }
    }, 1000);
})();
<?php endif; ?>

(function initExamProctoring() {
    const sessionId = <?= (int)$session['id'] ?>;
    const warningEl = document.getElementById('proctorWarning');
    const formEl = document.getElementById('examForm');
    let isSubmitting = false;
    let lastBlurAt = 0;
    let lastHiddenAt = 0;

    if (formEl) {
        formEl.addEventListener('submit', () => { isSubmitting = true; });
    }

    window.addEventListener('beforeunload', (e) => {
        if (!isSubmitting) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    const showProctorWarning = (counts) => {
        if (!warningEl || !counts) return;
        const total = (counts.tab_switch_count || 0) + (counts.window_blur_count || 0) + (counts.paste_count || 0);
        if (total <= 0) return;
        warningEl.innerHTML = '⚠ <strong>Exam Monitoring Active:</strong> Tab switch / app switch / paste activity is logged for review. ' +
            '(Tab switches: <strong>' + (counts.tab_switch_count || 0) + '</strong>, ' +
            'App switches: <strong>' + (counts.window_blur_count || 0) + '</strong>, ' +
            'Pastes: <strong>' + (counts.paste_count || 0) + '</strong>)';
        warningEl.classList.remove('d-none');
    };

    const sendEvent = (eventType, detail = '') => {
        if (isSubmitting) return;
        const body = new URLSearchParams();
        body.append('_token', '<?= csrf_token() ?>');
        body.append('session_id', String(sessionId));
        body.append('event_type', eventType);
        body.append('detail', detail);
        fetch('/interview/proctor', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            keepalive: true,
            body: body.toString()
        })
        .then(r => r.ok ? r.json() : null)
        .then(data => {
            if (data && data.counts) showProctorWarning(data.counts);
        })
        .catch(() => {});
    };

    document.addEventListener('visibilitychange', () => {
        if (document.hidden && !isSubmitting) {
            lastHiddenAt = Date.now();
            sendEvent('tab_switch', 'Switched tab or minimized browser');
        }
    });

    window.addEventListener('blur', () => {
        const now = Date.now();
        if (isSubmitting || (now - lastBlurAt) < 2000 || (now - lastHiddenAt) < 1000) return;
        lastBlurAt = now;
        setTimeout(() => {
            if (!document.hidden && !document.hasFocus() && !isSubmitting) {
                sendEvent('window_blur', 'Focus left exam window');
            }
        }, 300);
    });

    document.querySelectorAll('textarea[id^="answer_"]').forEach((ta) => {
        ta.addEventListener('paste', (e) => {
            const pasted = (e.clipboardData && e.clipboardData.getData('text')) ? e.clipboardData.getData('text') : '';
            sendEvent('paste', 'Question ' + ta.id.replace('answer_', '') + ' (' + pasted.length + ' chars)');
        });
    });
})();
</script>
