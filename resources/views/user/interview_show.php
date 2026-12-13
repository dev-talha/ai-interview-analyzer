<?php $sttApproach = config('stt_approach', 'browser'); $totalQs = count($questions); ?>
<div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
  <div>
    <h1 class="h3 mb-1">Interview Session #<?= $session['id'] ?></h1>
    <p class="text-secondary mb-0">Answer each question thoughtfully. Submit once all answers are complete.</p>
  </div>
  <div class="d-flex align-items-center gap-2">
    <span class="badge text-bg-light border px-3 py-2 fs-6" id="answeredCounter">0 / <?= $totalQs ?> Answered</span>
  </div>
</div>
<div class="progress mb-4" style="height: 8px;">
  <div id="examProgressBar" class="progress-bar bg-primary" role="progressbar" style="width: 0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
</div>
<form method="post" action="/interview/submit" id="examForm" onsubmit="showLoading()">
  <input type="hidden" name="_token" value="<?= csrf_token() ?>">
  <input type="hidden" name="session_id" value="<?= $session['id'] ?>">
  <div class="row g-4">
    <?php foreach ($questions as $index => $question): ?>
    <div class="col-12">
      <div class="card border-0 shadow-sm">
        <div class="card-body p-4">
          <label class="form-label fw-semibold">Question <?= $index + 1 ?>: <?= e($question['question_text']) ?></label>
          <div class="position-relative">
             <textarea id="answer_<?= $question['id'] ?>" name="answers[<?= $question['id'] ?>]" class="form-control" rows="5" required placeholder="Write your answer here or click record..."></textarea>
             <button type="button" class="btn btn-sm btn-outline-danger position-absolute bottom-0 end-0 m-2" onclick="toggleRecording(this, <?= $question['id'] ?>)">
               🎤 Record
             </button>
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

<script>
const sttApproach = "<?= $sttApproach ?>";
let activeRecorder = null;
let activeBtn = null;
let isRecording = false;
let audioChunks = [];

function showLoading() {
  document.getElementById('btnText').innerText = 'Analyzing answers...';
  document.getElementById('loadingSpinner').classList.remove('d-none');
  setTimeout(() => {
    document.getElementById('submitBtn').disabled = true;
  }, 10);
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
    if (sttApproach === 'browser') {
        startBrowserSTT(btn, textarea);
    } else {
        startGroqSTT(btn, textarea);
    }
}

// Approach A: Browser Native STT
function startBrowserSTT(btn, textarea) {
    const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!SpeechRecognition) {
        alert("Your browser does not support Speech Recognition. Please try Google Chrome.");
        return;
    }
    const recognition = new SpeechRecognition();
    recognition.continuous = true;
    recognition.interimResults = true;
    
    recognition.onstart = function() {
        isRecording = true;
        btn.innerHTML = '⏹ Stop';
        btn.classList.replace('btn-outline-danger', 'btn-danger');
    };
    
    recognition.onresult = function(event) {
        let finalTranscripts = '';
        for (let i = event.resultIndex; i < event.results.length; i++) {
            if (event.results[i].isFinal) finalTranscripts += event.results[i][0].transcript + ' ';
        }
        if(finalTranscripts) Object.getOwnPropertyDescriptor(window.HTMLTextAreaElement.prototype, 'value').set.call(textarea, textarea.value + (textarea.value ? ' ' : '') + finalTranscripts);
    };
    
    recognition.onerror = function(event) {
        console.error(event.error);
        stopRecording();
    };

    activeRecorder = recognition;
    recognition.start();
}

// Approach B: Groq API Backend STT
async function startGroqSTT(btn, textarea) {
    try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        const mediaRecorder = new MediaRecorder(stream);
        audioChunks = [];
        
        mediaRecorder.ondataavailable = event => {
            audioChunks.push(event.data);
        };
        
        mediaRecorder.onstop = async () => {
            btn.innerHTML = '⏳ Processing...';
            btn.disabled = true;
            
            const audioBlob = new Blob(audioChunks, { type: 'audio/webm' });
            const formData = new FormData();
            formData.append('audio', audioBlob, 'recording.webm');
            
            try {
                const res = await fetch('/interview/transcribe', {
                    method: 'POST',
                    body: formData
                });
                const data = await res.json();
                if(res.ok && data.text) {
                    textarea.value += (textarea.value ? ' ' : '') + data.text;
                } else {
                    alert('Error: ' + (data.error || 'Failed to transcribe via Groq'));
                }
            } catch (e) {
                alert('Transcription failed: ' + e.message);
            }
            
            btn.innerHTML = '🎤 Record';
            btn.classList.replace('btn-danger', 'btn-outline-danger');
            btn.disabled = false;
        };
        
        mediaRecorder.start();
        activeRecorder = mediaRecorder;
        isRecording = true;
        btn.innerHTML = '⏹ Stop';
        btn.classList.replace('btn-outline-danger', 'btn-danger');
    } catch (err) {
        alert("Microphone access denied or error occurred.");
    }
}

function stopRecording() {
    isRecording = false;
    if (sttApproach === 'browser' && activeRecorder) {
        activeRecorder.stop();
        activeBtn.innerHTML = '🎤 Record';
        activeBtn.classList.replace('btn-danger', 'btn-outline-danger');
    } else if (activeRecorder && activeRecorder.state !== 'inactive') {
        activeRecorder.stop();
    }
    activeRecorder = null;
    activeBtn = null;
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
</script>
