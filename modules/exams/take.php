<?php
/**
 * take.php — Student exam-taking interface (Stitch-inspired layout)
 * Features: 1=password, 2=fullscreen, 3=nav panel, 4=bookmarks,
 *           7=auto-save, 12=multi-select, 20=reopen, 28=copy-block, 30=one-session
 */
require_once __DIR__ . '/../../includes/helpers.php';
requireRole('student');

$pdo = getDB();
$uid = authId();
$cid = centerId();
$eid = (int)($_GET['id'] ?? 0);
if (!$eid) redirect('/dashboard.php');

// ── Feature 30: Session check endpoint ─────────────────────────────
if (isset($_GET['check_session'])) {
    $subId  = (int)($_GET['sub'] ?? 0);
    $token  = $_GET['token'] ?? '';
    $dbToken = '';
    try {
        $stLookup = $pdo->prepare("SELECT id FROM students WHERE user_id=? AND center_id=? AND is_active=1");
        $stLookup->execute([$uid, $cid]);
        $stRow = $stLookup->fetch();
        $stId  = $stRow ? (int)$stRow['id'] : 0;
        if ($subId && $stId) {
            $t = $pdo->prepare("SELECT session_token FROM exam_submissions WHERE id=? AND student_id=?");
            $t->execute([$subId, $stId]);
            $dbToken = (string)($t->fetchColumn() ?: '');
        }
    } catch(Exception $e) {}
    jsonResponse(['kicked' => ($dbToken !== '' && $token !== '' && $dbToken !== $token)]);
}

$stStmt = $pdo->prepare("SELECT * FROM students WHERE user_id=? AND center_id=? AND is_active=1");
$stStmt->execute([$uid,$cid]);
$student = $stStmt->fetch();
if (!$student) { flash('error','Student profile not found.'); redirect('/dashboard.php'); }

$eStmt = $pdo->prepare("SELECT e.*,g.name AS group_name FROM exams e LEFT JOIN `groups` g ON g.id=e.group_id WHERE e.id=? AND e.center_id=?");
$eStmt->execute([$eid,$cid]);
$exam = $eStmt->fetch();
if (!$exam) { flash('error','Exam not found.'); redirect('/dashboard.php'); }

// Status gate
if ($exam['status']==='draft')    { flash('error','This exam is not yet available.'); redirect('/dashboard.php'); }
if ($exam['status']==='archived') { flash('error','This exam is archived.');           redirect('/dashboard.php'); }
if ($exam['status']==='scheduled' && $exam['starts_at'] && strtotime($exam['starts_at']) <= time()) {
    $pdo->prepare("UPDATE exams SET status='active' WHERE id=?")->execute([$eid]); $exam['status']='active';
}
if ($exam['status']==='active' && $exam['ends_at'] && strtotime($exam['ends_at']) < time()) {
    $pdo->prepare("UPDATE exams SET status='closed' WHERE id=?")->execute([$eid]); $exam['status']='closed';
}
if ($exam['status']==='closed') { redirect("result.php?exam=$eid&student={$student['id']}"); }
if ($exam['status']==='scheduled' && $exam['starts_at'] && strtotime($exam['starts_at']) > time()) {
    flash('error','This exam has not started yet.'); redirect('/dashboard.php');
}

$isHidden = (int)($exam['is_hidden'] ?? 0);
$isOpen   = isset($exam['is_open']) ? (int)$exam['is_open'] : 1;
if ($isHidden) { flash('error','This exam is not currently available.'); redirect('/dashboard.php'); }
if (!$isOpen)  { flash('error','The teacher has temporarily locked entry to this exam.'); redirect('/dashboard.php'); }

if ($exam['group_id']) {
    $enrStmt = $pdo->prepare("SELECT id FROM group_students WHERE group_id=? AND student_id=? AND status='active'");
    $enrStmt->execute([$exam['group_id'],$student['id']]);
    if (!$enrStmt->fetch()) { flash('error','You are not enrolled in the group for this exam.'); redirect('/dashboard.php'); }
}

// ── Feature 1: Password gate ──────────────────────────────────────
$examPassword  = $exam['exam_password'] ?? null;
$passwordPassed = !$examPassword;
$pwError = '';
if ($examPassword && !empty($_SESSION['exam_pw_'.$eid.'_'.$student['id']])) $passwordPassed = true;

// ── Feature 20: Reopen grant ──────────────────────────────────────
$reopenRow = null;
try {
    $rpStmt = $pdo->prepare("SELECT * FROM exam_reopens WHERE exam_id=? AND student_id=? AND used=0 LIMIT 1");
    $rpStmt->execute([$eid,$student['id']]);
    $reopenRow = $rpStmt->fetch() ?: null;
} catch(Exception $e) {}

// ── Existing submission ───────────────────────────────────────────
$subStmt = $pdo->prepare("SELECT * FROM exam_submissions WHERE exam_id=? AND student_id=? ORDER BY attempt_number DESC LIMIT 1");
$subStmt->execute([$eid,$student['id']]);
$submission = $subStmt->fetch();

// ── POST handlers ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_verify();
    $action = $_POST['action'] ?? 'submit';

    if ($action==='verify_password') {
        if (trim($_POST['exam_password']??'') === $examPassword) {
            $_SESSION['exam_pw_'.$eid.'_'.$student['id']] = true;
            redirect("take.php?id=$eid");
        }
        $pwError = 'Incorrect password. Please try again.';
        $passwordPassed = false;
    }

    if ($action==='autosave') {
        $subId = (int)($_POST['submission_id']??0);
        $qid   = (int)($_POST['qid']??0);
        $ans   = $_POST['answer'] ?? '';
        if ($subId && $qid) {
            $pdo->prepare("INSERT INTO exam_answers (submission_id,exam_question_id,student_answer,is_correct,score_awarded)
                            VALUES (?,?,?,NULL,0)
                            ON DUPLICATE KEY UPDATE student_answer=VALUES(student_answer)")
                ->execute([$subId,$qid,$ans]);
        }
        jsonResponse(['ok'=>true]);
    }

    if ($action==='toggle_bookmark') {
        $subId = (int)($_POST['submission_id']??0);
        $qid   = (int)($_POST['qid']??0);
        if ($subId && $qid) {
            try {
                $ex = $pdo->prepare("SELECT id FROM exam_bookmarks WHERE submission_id=? AND question_id=?");
                $ex->execute([$subId,$qid]);
                if ($ex->fetch()) {
                    $pdo->prepare("DELETE FROM exam_bookmarks WHERE submission_id=? AND question_id=?")->execute([$subId,$qid]);
                    jsonResponse(['bookmarked'=>false]);
                } else {
                    $pdo->prepare("INSERT INTO exam_bookmarks (submission_id,question_id) VALUES (?,?)")->execute([$subId,$qid]);
                    jsonResponse(['bookmarked'=>true]);
                }
            } catch(Exception $e) { jsonResponse(['ok'=>false]); }
        }
    }

    $subId = (int)($_POST['submission_id']??0);
    if (in_array($action,['submit','auto_submit']) && $subId) {
        $sSt = $pdo->prepare("SELECT * FROM exam_submissions WHERE id=? AND student_id=? AND status='in_progress'");
        $sSt->execute([$subId,$student['id']]);
        $sub = $sSt->fetch();
        if ($sub) {
            $qStmt2 = $pdo->prepare("SELECT * FROM exam_questions WHERE exam_id=? ORDER BY sort_order,id");
            $qStmt2->execute([$eid]);
            $questions2 = $qStmt2->fetchAll();
            $autoScore = 0; $hasManual = false;
            foreach ($questions2 as $q) {
                $isMulti = !empty($q['is_multi_select']);
                if ($isMulti) {
                    $ansArr = array_filter(array_map('trim',(array)($_POST['q_'.$q['id']]??[])));
                    $ans = implode(',',$ansArr);
                } else {
                    $ans = trim($_POST['q_'.$q['id']]??'');
                }
                if ($ans==='') continue;
                $isCorrect=null; $scoreAwarded=0;
                if (in_array($q['type'],['mcq','true_false'])) {
                    if ($isMulti && !empty($q['correct_answers_multi'])) {
                        $correct=array_map('trim',explode(',',$q['correct_answers_multi']));
                        $given=array_map('trim',explode(',',$ans));
                        sort($correct); sort($given);
                        $isCorrect=($correct===$given)?1:0;
                    } else {
                        $ca = trim($q['correct_answer'] ?? '');
                        if ($q['type']==='mcq' && in_array(strtolower($ca), ['true','false'])) {
                            $isCorrect = null; $hasManual = true;
                        } else {
                            $isCorrect = (strtolower($ans) === strtolower($ca)) ? 1 : 0;
                        }
                    }
                    $scoreAwarded=$isCorrect?$q['points']:0;
                    $autoScore+=$scoreAwarded;
                } else { $hasManual=true; }
                $pdo->prepare("INSERT INTO exam_answers (submission_id,exam_question_id,student_answer,is_correct,score_awarded)
                                VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE student_answer=VALUES(student_answer),is_correct=VALUES(is_correct),score_awarded=VALUES(score_awarded)")
                    ->execute([$subId,$q['id'],$ans,$isCorrect,$scoreAwarded]);
            }
            $tp=$exam['total_points']?:1;
            $pct=round($autoScore/$tp*100,2);
            $passed=$pct>=$exam['passing_score']?1:0;
            $newStatus=$hasManual?'submitted':'graded';
            $timeSpent=time()-strtotime($sub['started_at']);
            $pdo->prepare("UPDATE exam_submissions SET status=?,submitted_at=NOW(),auto_score=?,total_score=?,percentage=?,passed=?,time_spent_sec=?,session_token=NULL WHERE id=?")
                ->execute([$newStatus,$autoScore,$autoScore,$pct,$passed,$timeSpent,$subId]);
            auditLog('exam.submitted','exam_submission',$subId,['exam_id'=>$eid,'pct'=>$pct]);
            redirect("result.php?exam=$eid&student={$student['id']}");
        }
    }
    redirect("take.php?id=$eid");
}

// ── Start new attempt or resume ───────────────────────────────────
if (!$submission || in_array($submission['status'],['submitted','graded'])) {
    $attCount = $pdo->prepare("SELECT COUNT(*) FROM exam_submissions WHERE exam_id=? AND student_id=? AND status IN('submitted','graded')");
    $attCount->execute([$eid,$student['id']]);
    if ($attCount->fetchColumn() >= $exam['max_attempts'] && !$reopenRow) {
        flash('info','You have reached the maximum number of attempts.');
        redirect("result.php?exam=$eid&student={$student['id']}");
    }
    if ($reopenRow) $pdo->prepare("UPDATE exam_reopens SET used=1 WHERE id=?")->execute([$reopenRow['id']]);
    $attempt = $submission ? $submission['attempt_number']+1 : 1;
    $sessionToken = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO exam_submissions (exam_id,student_id,center_id,attempt_number,status,started_at,ip_address,session_token) VALUES (?,?,?,?,'in_progress',NOW(),?,?)")
        ->execute([$eid,$student['id'],$cid,$attempt,$_SERVER['REMOTE_ADDR']??null,$sessionToken]);
    $_SESSION['exam_session_'.$eid] = $sessionToken;
    redirect("take.php?id=$eid");
}

// ── Feature 30: Enforce single session ────────────────────────────
if ($submission['status']==='in_progress') {
    $myToken = $_SESSION['exam_session_'.$eid] ?? null;
    $dbToken = $submission['session_token'] ?? null;
    if ($dbToken && $myToken && $myToken !== $dbToken) {
        flash('error','This exam was opened on another device. Only one active session is allowed.');
        redirect('/modules/exams/student.php');
    }
    if ($dbToken && !$myToken) {
        $newToken = bin2hex(random_bytes(32));
        $pdo->prepare("UPDATE exam_submissions SET session_token=? WHERE id=?")->execute([$newToken,$submission['id']]);
        $_SESSION['exam_session_'.$eid] = $newToken;
        $submission['session_token'] = $newToken;
    }
    $elapsed = time()-strtotime($submission['started_at']);
    $limit   = $exam['duration_minutes']*60;
    if ($elapsed >= $limit) {
        $pdo->prepare("UPDATE exam_submissions SET status='submitted',submitted_at=NOW(),time_spent_sec=?,session_token=NULL WHERE id=?")->execute([$limit,$submission['id']]);
        flash('info','Time ran out — your exam was auto-submitted.');
        redirect("result.php?exam=$eid&student={$student['id']}");
    }
    $timeRemaining = $limit-$elapsed;
}

// ── Load questions + answers + bookmarks ──────────────────────────
$qStmt = $pdo->prepare("SELECT * FROM exam_questions WHERE exam_id=? ORDER BY sort_order,id");
$qStmt->execute([$eid]);
$questions = $qStmt->fetchAll();
if ($exam['shuffle_questions']) shuffle($questions);

$savedStmt = $pdo->prepare("SELECT exam_question_id,student_answer FROM exam_answers WHERE submission_id=?");
$savedStmt->execute([$submission['id']]);
$savedAnswers = [];
foreach($savedStmt->fetchAll() as $sa) $savedAnswers[$sa['exam_question_id']] = $sa['student_answer'];

$bookmarks = [];
try {
    $bStmt = $pdo->prepare("SELECT question_id FROM exam_bookmarks WHERE submission_id=?");
    $bStmt->execute([$submission['id']]);
    foreach($bStmt->fetchAll() as $b) $bookmarks[$b['question_id']] = true;
} catch(Exception $e) {}

$pageTitle       = sanitize($exam['title']);
$activePage      = 'exams';
$breadcrumbs     = [['label'=>'Exams','href'=>'/modules/exams/student.php'],['label'=>$pageTitle]];
$timeRemaining   = $timeRemaining ?? ($exam['duration_minutes']*60);
$forceFullscreen = (int)($exam['force_fullscreen'] ?? 0);
$blockCopyPaste  = (int)($exam['block_copy_paste'] ?? 0);
$_csrfToken      = $_SESSION['csrf_token'] ?? '';
$totalQ          = count($questions);
$answeredCount   = count(array_filter($savedAnswers,fn($v)=>$v!==null&&$v!==''));
$bookmarkCount   = count($bookmarks);
$dbSessionToken  = $submission['session_token'] ?? '';

// ── Password gate ─────────────────────────────────────────────────
if (!$passwordPassed) {
    include __DIR__ . '/../../templates/layout.php'; ?>
<style>
.pw-gate-wrap{min-height:70vh;display:flex;align-items:center;justify-content:center;padding:24px;}
.pw-gate-card{width:100%;max-width:440px;background:var(--bg-card);border:1px solid var(--border);border-radius:16px;padding:40px 36px;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.12);}
</style>
<div class="pw-gate-wrap">
  <div class="pw-gate-card">
    <div style="font-size:3rem;margin-bottom:16px;">🔐</div>
    <h2 style="font-family:var(--font-display);font-weight:800;font-size:1.3rem;color:var(--text-primary);margin-bottom:6px;letter-spacing:-.02em;"><?=sanitize($exam['title'])?></h2>
    <p style="color:var(--text-muted);font-size:.85rem;margin-bottom:28px;line-height:1.6;">This exam is password-protected. Ask your teacher for the password.</p>
    <?php if($pwError): ?><div style="background:var(--danger-dim);border:1px solid rgba(239,68,68,.25);border-radius:8px;padding:10px 14px;font-size:.82rem;color:var(--danger);margin-bottom:16px;text-align:left;"><?=sanitize($pwError)?></div><?php endif; ?>
    <form method="POST">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="verify_password">
      <div class="form-group" style="margin-bottom:16px;text-align:left;">
        <label class="form-label">Exam Password</label>
        <input type="password" name="exam_password" class="form-control" autofocus placeholder="Enter password…" required>
      </div>
      <button type="submit" class="btn btn-primary w-full btn-lg">Unlock Exam →</button>
    </form>
    <div style="margin-top:14px;"><a href="/modules/exams/student.php" style="font-size:.78rem;color:var(--text-muted);">← Back to exams</a></div>
  </div>
</div>
<?php include __DIR__ . '/../../templates/layout_end.php'; exit; }

// ── Build JS question data ────────────────────────────────────────
$jsQuestions = [];
foreach ($questions as $q) {
    $jsQuestions[] = [
        'id'      => (int)$q['id'],
        'type'    => $q['type'],
        'text'    => $q['question'],
        'image'   => $q['question_image'] ?? null,
        'points'  => (int)$q['points'],
        'isMulti' => !empty($q['is_multi_select']),
        'opts'    => [
            'a' => $q['option_a'] ?? null,
            'b' => $q['option_b'] ?? null,
            'c' => $q['option_c'] ?? null,
            'd' => $q['option_d'] ?? null,
        ],
    ];
}

$jsQuestionsJson  = json_encode($jsQuestions, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
$savedAnswersJson = json_encode($savedAnswers, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
$savedBmJson      = json_encode(array_keys($bookmarks));
$subId            = (int)$submission['id'];

include __DIR__ . '/../../templates/layout.php'; ?>

<style>
/* ════════════════════════════════════════════════════
   STITCH-STYLE EXAM LAYOUT
   ════════════════════════════════════════════════════ */
.main-content { padding:0 !important; }
.page-footer  { display:none !important; }

/* ── Theme-aware exam colors ── */
:root {
  --exam-bg:        var(--bg-base);
  --exam-surface:   var(--bg-surface);
  --exam-elevated:  var(--bg-elevated);
  --exam-border:    var(--border);
  --exam-text:      var(--text-primary);
  --exam-muted:     var(--text-muted);
  --exam-accent:    var(--accent);
  --exam-card:      var(--bg-card);
}
html.dark {
  --exam-bg:        #0f172a;
  --exam-surface:   #0f172a;
  --exam-elevated:  #1e293b;
  --exam-border:    rgba(255,255,255,.07);
  --exam-text:      #f1f5f9;
  --exam-muted:     #64748b;
  --exam-card:      #1e293b;
}

#examShell {
  display:flex; flex-direction:column;
  height:calc(100vh - 0px);
  min-height:0;
  background:var(--exam-bg);
}

/* TOP BAR */
#examTopBar {
  flex-shrink:0; display:flex; align-items:center; justify-content:space-between;
  gap:12px; padding:0 20px; height:64px;
  background:var(--exam-surface); border-bottom:1px solid var(--exam-border); z-index:50;
}
.exam-top-title { font-family:var(--font-display); font-weight:700; font-size:1rem; color:var(--exam-text); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:300px; }
.exam-top-meta  { font-size:.7rem; color:var(--exam-muted); margin-top:2px; }
.exam-timer-wrap { display:flex; flex-direction:column; align-items:center; flex-shrink:0; }
.exam-timer-label { font-size:.6rem; text-transform:uppercase; letter-spacing:.1em; color:var(--exam-muted); font-weight:700; }
#timerDisplay { font-family:'Courier New',monospace; font-size:1.5rem; font-weight:800; color:#6366f1; letter-spacing:.05em; line-height:1.1; }
.exam-top-actions { display:flex; align-items:center; gap:8px; flex-shrink:0; }
.btn-submit-exam { display:flex; align-items:center; gap:6px; background:#6366f1; color:#fff; border:none; border-radius:8px; padding:9px 18px; font-weight:700; font-size:.85rem; cursor:pointer; transition:background .15s,box-shadow .15s; box-shadow:0 4px 12px rgba(99,102,241,.35); }
.btn-submit-exam:hover { background:#4f46e5; box-shadow:0 4px 20px rgba(99,102,241,.5); }
.btn-mob-nav { display:none; align-items:center; justify-content:center; background:var(--exam-elevated); border:1px solid var(--exam-border); border-radius:8px; color:var(--exam-muted); padding:8px 12px; font-size:.82rem; font-weight:600; cursor:pointer; gap:6px; white-space:nowrap; }
.btn-fs { background:var(--exam-elevated); border:1px solid var(--exam-border); border-radius:8px; color:#f59e0b; padding:8px 10px; cursor:pointer; font-size:.9rem; line-height:1; }

/* BODY */
#examBody { display:flex; flex:1; min-height:0; overflow:hidden; }

/* SIDEBAR */
#examSidebar {
  width:272px; flex-shrink:0; display:flex; flex-direction:column;
  background:var(--exam-surface); border-right:1px solid var(--exam-border);
  overflow-y:auto; transition:transform .3s cubic-bezier(.4,0,.2,1);
}
#examSidebar::-webkit-scrollbar { width:4px; }
#examSidebar::-webkit-scrollbar-thumb { background:var(--exam-border); border-radius:4px; }
.sb-section { padding:16px 14px 12px; border-bottom:1px solid var(--exam-border); }
.sb-label { font-size:.62rem; text-transform:uppercase; letter-spacing:.12em; color:var(--exam-muted); font-weight:700; margin-bottom:10px; display:flex; align-items:center; gap:5px; }
.prog-bar-wrap { height:5px; background:var(--exam-elevated); border-radius:99px; overflow:hidden; margin-bottom:6px; }
.prog-bar-fill { height:100%; background:linear-gradient(90deg,#6366f1,#8b5cf6); border-radius:99px; transition:width .4s ease; }
.prog-text { font-size:.7rem; color:#6366f1; font-weight:700; }
#navGrid { display:grid; grid-template-columns:repeat(5,1fr); gap:4px; }
.nq-btn { aspect-ratio:1; border-radius:6px; display:flex; align-items:center; justify-content:center; font-size:.7rem; font-weight:700; cursor:pointer; border:2px solid var(--exam-elevated); background:var(--exam-elevated); color:var(--exam-muted); transition:all .15s; text-decoration:none; position:relative; }
.nq-btn:hover { border-color:#6366f1; color:#a5b4fc; }
.nq-btn.is-answered { background:#6366f1; border-color:#6366f1; color:#fff; }
.nq-btn.is-bookmarked { background:rgba(245,158,11,.12); border-color:#f59e0b; color:#fbbf24; }
.nq-btn.is-current { border-color:#6366f1; color:#a5b4fc; background:var(--exam-elevated); outline:2px solid rgba(99,102,241,.3); outline-offset:2px; }
.nq-btn.is-current.is-answered { background:#4338ca; outline:2px solid rgba(99,102,241,.4); outline-offset:2px; }
.bm-dot { position:absolute; top:-3px; right:-3px; width:6px; height:6px; background:#f59e0b; border-radius:50%; border:1.5px solid var(--exam-bg); }
.legend-row { display:flex; align-items:center; gap:7px; font-size:.7rem; color:var(--exam-muted); margin-bottom:5px; }
.legend-sw { width:9px; height:9px; border-radius:3px; flex-shrink:0; }
.stat-r { display:flex; align-items:center; justify-content:space-between; padding:4px 0; font-size:.76rem; color:var(--text-secondary); }
.stat-v { font-weight:700; color:var(--exam-text); }
.sb-instr { font-size:.76rem; color:var(--exam-muted); line-height:1.6; }

/* MAIN */
#examMain { flex:1; display:flex; flex-direction:column; background:var(--exam-card); min-width:0; overflow:hidden; }
#qHeader { flex-shrink:0; display:flex; align-items:center; justify-content:space-between; padding:16px 28px; background:var(--exam-surface); border-bottom:1px solid var(--exam-border); }
.q-num-badge { font-size:.68rem; font-weight:700; text-transform:uppercase; letter-spacing:.1em; color:#6366f1; margin-bottom:3px; }
.q-topic { font-size:1rem; font-weight:700; color:var(--exam-text); line-height:1.3; max-width:480px; }
.btn-flag { display:flex; align-items:center; gap:6px; background:none; border:1px solid var(--exam-border); border-radius:8px; color:var(--exam-muted); padding:7px 14px; font-size:.82rem; font-weight:600; cursor:pointer; transition:all .15s; flex-shrink:0; }
.btn-flag:hover,.btn-flag.is-flagged { border-color:#f59e0b; color:#f59e0b; background:rgba(245,158,11,.08); }
#qBody { flex:1; overflow-y:auto; padding:32px 28px; }
#qBody::-webkit-scrollbar { width:4px; }
#qBody::-webkit-scrollbar-thumb { background:var(--exam-border); border-radius:4px; }
.q-content-wrap { max-width:680px; margin:0 auto; }
.q-text { font-size:1.05rem; font-weight:500; color:var(--exam-text); line-height:1.7; margin-bottom:28px; }
.q-img-wrap { margin-bottom:20px; }
.q-img-wrap img { max-width:100%; max-height:300px; border-radius:10px; border:1px solid var(--exam-border); object-fit:contain; cursor:pointer; display:block; }
.multi-badge { display:inline-flex; align-items:center; gap:5px; background:rgba(96,165,250,.08); border:1px solid rgba(96,165,250,.18); color:#60a5fa; font-size:.7rem; font-weight:700; padding:4px 10px; border-radius:6px; margin-bottom:14px; }
.opts-list { display:flex; flex-direction:column; gap:8px; }
.opt-item { display:flex; align-items:center; gap:12px; padding:13px 16px; border:2px solid var(--exam-border); border-radius:12px; cursor:pointer; transition:all .15s; background:var(--exam-surface); }
.opt-item:hover { border-color:rgba(99,102,241,.35); background:rgba(99,102,241,.04); }
.opt-item input { display:none; }
.opt-item.is-selected { border-color:#6366f1; background:rgba(99,102,241,.1); }
.opt-key { width:34px; height:34px; border-radius:8px; display:flex; align-items:center; justify-content:center; font-size:.75rem; font-weight:800; background:var(--exam-elevated); color:var(--exam-muted); flex-shrink:0; transition:all .15s; }
.opt-item.is-selected .opt-key { background:#6366f1; color:#fff; }
.opt-text { flex:1; font-size:.9rem; color:var(--text-secondary); line-height:1.5; }
.opt-item.is-selected .opt-text { color:#e0e7ff; }
.opt-check { display:none; color:#6366f1; flex-shrink:0; }
.opt-item.is-selected .opt-check { display:block; }
.tf-opts { display:flex; gap:10px; }
.tf-item { flex:1; display:flex; align-items:center; justify-content:center; gap:8px; padding:16px 12px; border:2px solid var(--exam-border); border-radius:12px; cursor:pointer; font-size:.9rem; font-weight:600; color:var(--exam-muted); background:var(--exam-surface); transition:all .15s; }
.tf-item:hover { border-color:rgba(99,102,241,.35); color:#a5b4fc; }
.tf-item.is-selected { border-color:#6366f1; background:rgba(99,102,241,.1); color:#e0e7ff; }
.tf-item input { display:none; }
.q-textarea { width:100%; background:var(--exam-elevated); border:2px solid var(--exam-border); border-radius:12px; color:var(--exam-text); font-size:.9rem; padding:14px 16px; resize:vertical; min-height:120px; line-height:1.6; transition:border-color .15s; box-sizing:border-box; }
.q-textarea:focus { outline:none; border-color:#6366f1; background:rgba(99,102,241,.04); }
.q-textarea::placeholder { color:var(--exam-muted); }
#qFooter { flex-shrink:0; display:flex; align-items:center; justify-content:space-between; padding:14px 28px; background:var(--exam-surface); border-top:1px solid var(--exam-border); gap:12px; }
.btn-prev { display:flex; align-items:center; gap:6px; padding:10px 18px; border-radius:9px; font-weight:700; font-size:.84rem; cursor:pointer; background:transparent; border:1px solid var(--exam-border); color:var(--text-secondary); transition:all .15s; }
.btn-prev:hover:not(:disabled) { background:var(--exam-elevated); color:var(--exam-text); }
.btn-prev:disabled { opacity:.35; cursor:default; }
.btn-next { display:flex; align-items:center; gap:6px; padding:10px 18px; border-radius:9px; font-weight:700; font-size:.84rem; cursor:pointer; background:#6366f1; border:none; color:#fff; box-shadow:0 4px 12px rgba(99,102,241,.3); transition:all .15s; }
.btn-next:hover:not(:disabled) { background:#4f46e5; }
.btn-next:disabled { opacity:.35; cursor:default; }
.btn-save-prog { background:transparent; border:1px solid #6366f1; color:#818cf8; border-radius:9px; padding:10px 16px; font-weight:700; font-size:.82rem; cursor:pointer; transition:all .15s; }
.btn-save-prog:hover { background:rgba(99,102,241,.1); }

/* ALERTS */
#fsWarning { display:none; position:fixed; top:0; left:0; right:0; z-index:1000; background:var(--danger); color:#fff; padding:14px 24px; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:12px; }
#copyWarn { display:none; position:fixed; bottom:90px; left:50%; transform:translateX(-50%); background:var(--danger); color:#fff; padding:10px 20px; border-radius:10px; font-size:.84rem; font-weight:600; z-index:500; align-items:center; gap:8px; box-shadow:0 8px 24px rgba(0,0,0,.25); }

/* SUBMIT OVERLAY */
#submitOverlay { display:none; position:fixed; inset:0; z-index:9000; background:rgba(0,0,0,.65); backdrop-filter:blur(6px); align-items:center; justify-content:center; padding:20px; }
#submitOverlay.active { display:flex !important; }
.sub-confirm-box { background:var(--bg-card); border:1px solid var(--border); border-radius:18px; padding:36px 32px; max-width:400px; width:100%; box-shadow:0 24px 64px rgba(0,0,0,.4); text-align:center; }
.sub-confirm-title { font-family:var(--font-display); font-size:1.2rem; font-weight:800; color:var(--text-primary); margin-bottom:8px; letter-spacing:-.02em; }
.sub-confirm-msg { font-size:.88rem; color:var(--text-muted); line-height:1.6; margin-bottom:24px; }
.sub-confirm-actions { display:flex; gap:10px; justify-content:center; }
.btn-cancel-sub { flex:1; padding:11px 0; background:var(--bg-elevated); border:1px solid var(--border); border-radius:10px; color:var(--text-secondary); font-weight:600; font-size:.88rem; cursor:pointer; transition:all .15s; }
.btn-cancel-sub:hover { background:var(--bg-hover); color:var(--text-primary); }
.btn-confirm-sub { flex:1; padding:11px 0; background:#6366f1; border:none; border-radius:10px; color:#fff; font-weight:700; font-size:.88rem; cursor:pointer; transition:all .15s; }
.btn-confirm-sub:hover { background:#4f46e5; }

/* MOBILE OVERLAY */
#sidebarOverlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,.5); z-index:198; }

/* ── RESPONSIVE ─────────────────────────────── */
@media (max-width:768px) {
  #examSidebar { position:fixed; top:0; left:0; width:290px; height:100vh; z-index:199; transform:translateX(-100%); border-right:1px solid var(--exam-border); box-shadow:4px 0 30px rgba(0,0,0,.4); }
  #examSidebar.open { transform:translateX(0); }
  #sidebarOverlay { display:block; opacity:0; pointer-events:none; transition:opacity .25s; }
  #sidebarOverlay.open { opacity:1; pointer-events:all; }
  .btn-mob-nav { display:flex !important; }
  .exam-top-title { max-width:140px; font-size:.85rem; }
  #timerDisplay { font-size:1.1rem; }
  .btn-label { display:none; }
  #qHeader { padding:12px 16px; flex-wrap:wrap; gap:8px; }
  .q-topic { max-width:100%; font-size:.9rem; }
  #qBody { padding:20px 14px; }
  #qFooter { padding:12px 14px; }
  .q-text { font-size:.95rem; }
  .opt-item { padding:11px 12px; gap:10px; }
  .opt-key { width:30px; height:30px; }
  .btn-prev,.btn-next { padding:9px 12px; font-size:.8rem; }
  .btn-save-prog { padding:9px 10px; font-size:.8rem; }
  #navGrid { grid-template-columns:repeat(6,1fr); }
}
@media (max-width:420px) {
  #examTopBar { padding:0 10px; height:54px; }
  .exam-top-title { max-width:90px; font-size:.8rem; }
  .tf-opts { flex-direction:column; }
  .sub-confirm-box { padding:28px 20px; }
}
</style>

<?php if($forceFullscreen): ?>
<div id="fsWarning">
  <span>⚠️ <strong>Fullscreen required.</strong> Exiting fullscreen is recorded as a violation.</span>
  <button onclick="enterFS();this.parentElement.style.display='none';" style="background:rgba(255,255,255,.2);border:1px solid rgba(255,255,255,.4);color:#fff;padding:6px 16px;border-radius:6px;cursor:pointer;font-weight:600;">Return to Fullscreen</button>
</div>
<?php endif; ?>
<?php if($blockCopyPaste): ?>
<div id="copyWarn">🚫 Copy/paste is disabled during this exam</div>
<?php endif; ?>

<div id="submitOverlay">
  <div class="sub-confirm-box">
    <div style="font-size:2.4rem;margin-bottom:14px;">⚠️</div>
    <div class="sub-confirm-title">Submit Exam?</div>
    <div class="sub-confirm-msg" id="submitMsg">Once submitted, you cannot change your answers.</div>
    <div class="sub-confirm-actions">
      <button class="btn-cancel-sub" onclick="document.getElementById('submitOverlay').classList.remove('active')">Review First</button>
      <button class="btn-confirm-sub" onclick="doFinalSubmit(false)">Submit Now</button>
    </div>
  </div>
</div>

<div id="sidebarOverlay" onclick="closeSidebar()"></div>

<!-- Hidden submit form -->
<form method="POST" id="examForm" style="display:none;">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="submit">
  <input type="hidden" name="submission_id" value="<?=$subId?>">
  <?php foreach($questions as $q): ?>
  <input type="hidden" id="hf_<?=$q['id']?>" name="q_<?=$q['id']?>" value="<?=htmlspecialchars($savedAnswers[$q['id']] ?? '', ENT_QUOTES)?>">
  <?php endforeach; ?>
</form>

<!-- ═══════════════ EXAM SHELL ═══════════════ -->
<div id="examShell">

  <!-- TOP BAR -->
  <header id="examTopBar">
    <div style="min-width:0;display:flex;align-items:center;gap:10px;">
      <button class="btn-mob-nav" onclick="openSidebar()">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
        <span id="hdrAnswered"><?=$answeredCount?></span>/<?=$totalQ?>
      </button>
      <div>
        <div class="exam-top-title"><?=sanitize($exam['title'])?></div>
        <div class="exam-top-meta"><?=$totalQ?> questions &middot; <?=number_format($exam['total_points'],1)?> pts</div>
      </div>
    </div>

    <div class="exam-timer-wrap">
      <div class="exam-timer-label">Time Remaining</div>
      <div id="timerDisplay">--:--</div>
    </div>

    <div class="exam-top-actions">
      <?php if($forceFullscreen): ?>
      <button class="btn-fs" onclick="toggleFS()" title="Fullscreen">⛶</button>
      <?php endif; ?>
      <button class="btn-submit-exam" onclick="confirmSubmit()">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
        <span class="btn-label">Submit Exam</span>
      </button>
    </div>
  </header>

  <!-- BODY = sidebar + main -->
  <div id="examBody">

    <!-- SIDEBAR -->
    <aside id="examSidebar">
      <!-- Mobile close -->
      <div style="display:none;padding:12px 14px 0;justify-content:flex-end;" id="sbCloseRow">
        <button onclick="closeSidebar()" style="background:none;border:none;color:#64748b;cursor:pointer;font-size:1.1rem;line-height:1;">✕</button>
      </div>

      <!-- Progress -->
      <div class="sb-section">
        <div class="sb-label">
          <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2.5"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
          Question Navigator
        </div>
        <div class="prog-bar-wrap">
          <div class="prog-bar-fill" id="progressFill" style="width:<?=$totalQ>0?round($answeredCount/$totalQ*100):0?>%;"></div>
        </div>
        <div class="prog-text"><span id="navAns"><?=$answeredCount?></span> of <?=$totalQ?> answered</div>
      </div>

      <!-- Grid -->
      <div class="sb-section">
        <div id="navGrid">
          <?php foreach($questions as $i => $q):
            $isAns = isset($savedAnswers[$q['id']]) && $savedAnswers[$q['id']] !== '';
            $isBm  = isset($bookmarks[$q['id']]);
            $cls   = $isBm ? 'is-bookmarked' : ($isAns ? 'is-answered' : '');
          ?>
          <a href="javascript:void(0)" onclick="goToQuestion(<?=$i?>)"
             id="nav_<?=$q['id']?>"
             class="nq-btn <?=$cls?> <?=$i===0?'is-current':''?>"
             data-answered="<?=$isAns?'1':'0'?>"
             data-bookmarked="<?=$isBm?'1':'0'?>"
             title="Question <?=$i+1?>">
            <?=$i+1?>
            <?php if($isBm): ?><span class="bm-dot" id="bmDot_<?=$q['id']?>"></span><?php endif; ?>
          </a>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Legend -->
      <div class="sb-section">
        <div class="sb-label">Legend</div>
        <div class="legend-row"><div class="legend-sw" style="background:#6366f1;"></div> Answered</div>
        <div class="legend-row"><div class="legend-sw" style="background:var(--exam-elevated);border:1.5px solid #6366f1;"></div> Current</div>
        <div class="legend-row"><div class="legend-sw" style="background:rgba(245,158,11,.2);border:1.5px solid #f59e0b;"></div> Flagged</div>
        <div class="legend-row"><div class="legend-sw" style="background:var(--exam-elevated);border:1.5px solid var(--exam-border);"></div> Unanswered</div>
      </div>

      <!-- Stats -->
      <div class="sb-section">
        <div class="sb-label">Stats</div>
        <div class="stat-r"><span>Answered</span><span class="stat-v" id="statAns"><?=$answeredCount?></span></div>
        <div class="stat-r"><span>Flagged</span><span class="stat-v" id="statBm"><?=$bookmarkCount?></span></div>
        <div class="stat-r"><span>Unanswered</span><span class="stat-v" id="statUnans"><?=$totalQ-$answeredCount?></span></div>
      </div>

      <?php if($exam['instructions']): ?>
      <div class="sb-section">
        <div class="sb-label" style="color:#6366f1;">
          <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
          Instructions
        </div>
        <p class="sb-instr"><?=sanitize($exam['instructions'])?></p>
      </div>
      <?php endif; ?>

      <div style="padding:14px;">
        <button class="btn-submit-exam" onclick="confirmSubmit()" style="width:100%;justify-content:center;">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
          Submit Exam
        </button>
      </div>
    </aside>

    <!-- MAIN QUESTION AREA -->
    <section id="examMain">
      <div id="qHeader">
        <div style="min-width:0;">
          <div class="q-num-badge" id="qNumBadge">Question 1 of <?=$totalQ?></div>
          <div class="q-topic" id="qTopicTitle">&nbsp;</div>
        </div>
        <button class="btn-flag" id="flagBtn" onclick="toggleBookmarkCurrent()">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><line x1="4" y1="22" x2="4" y2="15"/></svg>
          <span id="flagLabel">Flag for Review</span>
        </button>
      </div>

      <div id="qBody">
        <div class="q-content-wrap" id="qRenderer"><!-- JS fills this --></div>
      </div>

      <div id="qFooter">
        <button class="btn-prev" id="btnPrev" onclick="prevQ()">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="15 18 9 12 15 6"/></svg>
          Previous
        </button>
        <button class="btn-save-prog" onclick="saveProgress()">Save Progress</button>
        <button class="btn-next" id="btnNext" onclick="nextQ()">
          Next
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>
        </button>
      </div>
    </section>
  </div>
</div>

<?php
$extraScripts = <<<JSEOF
<script>
// ════════════════════════════════════════════════════
//  EXAM ENGINE
// ════════════════════════════════════════════════════
const QS       = {$jsQuestionsJson};
const TOTAL    = QS.length;
const SUB_ID   = {$subId};
const EXAM_ID  = {$eid};
const CSRF     = '{$_csrfToken}';
const DB_TOKEN = '{$dbSessionToken}';

let curIdx    = 0;
let answers   = {};
let bookmarks = {};

// Init saved state
const _savedAns = {$savedAnswersJson};
const _savedBm  = {$savedBmJson};
Object.entries(_savedAns).forEach(([k,v])=>{ if(v!==null&&v!=='') answers[k]=v; });
_savedBm.forEach(qid=>{ bookmarks[qid]=true; });

// ── Helpers ────────────────────────────────────────
function esc(s){ if(!s)return''; return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;'); }
function ansCount(){ return Object.keys(answers).filter(k=>{ const v=answers[k]; return v!==null&&v!==''&&!(Array.isArray(v)&&v.length===0); }).length; }
function bmCount(){ return Object.values(bookmarks).filter(Boolean).length; }

function syncUI(){
  const a=ansCount(), bm=bmCount(), u=TOTAL-a;
  document.getElementById('navAns').textContent    =a;
  document.getElementById('statAns').textContent   =a;
  document.getElementById('statBm').textContent    =bm;
  document.getElementById('statUnans').textContent =u;
  document.getElementById('hdrAnswered').textContent=a;
  document.getElementById('progressFill').style.width=(TOTAL>0?a/TOTAL*100:0)+'%';
}

// ── Nav dot ────────────────────────────────────────
function updateDot(qid){
  const q   = QS.find(x=>x.id==qid);
  const idx = QS.indexOf(q);
  const btn = document.getElementById('nav_'+qid);
  if(!btn) return;
  const isBm  = !!bookmarks[qid];
  const v     = answers[qid];
  const isAns = v!==null && v!=='' && v!==undefined;
  const isCur = (idx===curIdx);
  btn.className='nq-btn';
  if(isBm)       btn.classList.add('is-bookmarked');
  else if(isAns) btn.classList.add('is-answered');
  if(isCur)      btn.classList.add('is-current');
  let dot=document.getElementById('bmDot_'+qid);
  if(isBm){
    if(!dot){dot=document.createElement('span');dot.className='bm-dot';dot.id='bmDot_'+qid;btn.appendChild(dot);}
  } else if(dot) dot.remove();
}
function updateAllDots(){ QS.forEach(q=>updateDot(q.id)); }

// ── Render ─────────────────────────────────────────
function renderQ(idx){
  const q   = QS[idx];
  const saved = answers[q.id]??null;
  const isBm  = !!bookmarks[q.id];

  document.getElementById('qNumBadge').textContent   = 'Question '+(idx+1)+' of '+TOTAL;
  document.getElementById('qTopicTitle').textContent = q.text.length>90?q.text.slice(0,90)+'…':q.text;

  const fb=document.getElementById('flagBtn');
  const fl=document.getElementById('flagLabel');
  if(isBm){fb.classList.add('is-flagged');fl.textContent='Flagged';}
  else{fb.classList.remove('is-flagged');fl.textContent='Flag for Review';}

  document.getElementById('btnPrev').disabled=(idx===0);
  const btnN=document.getElementById('btnNext');
  btnN.disabled=false;
  btnN.innerHTML=idx===TOTAL-1
    ?'Last <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>'
    :'Next <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 18 15 12 9 6"/></svg>';

  let html='';
  html+='<p class="q-text">'+esc(q.text)+'</p>';
  if(q.image){
    html+='<div class="q-img-wrap"><img src="'+esc(q.image)+'" alt="Question image" onclick="window.open(this.src,\'_blank\')" title="Click to enlarge"><div style="font-size:.65rem;color:#475569;margin-top:4px;">🔍 Click to enlarge</div></div>';
  }
  if(q.isMulti){
    html+='<div class="multi-badge"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg> Select ALL correct answers</div>';
  }

  if(q.type==='mcq'){
    const savedArr = q.isMulti && saved ? saved.split(',').map(x=>x.trim()) : [];
    html+='<div class="opts-list">';
    ['a','b','c','d'].forEach(k=>{
      if(!q.opts[k])return;
      const isSel = q.isMulti ? savedArr.includes(k) : (saved===k);
      const inputType = q.isMulti?'checkbox':'radio';
      const inputName = q.isMulti?'q_'+q.id+'[]':'q_'+q.id;
      html+='<label class="opt-item'+(isSel?' is-selected':'')+'" id="oi_'+q.id+'_'+k+'">';
      html+='<input type="'+inputType+'" name="'+inputName+'" value="'+k+'"'+(isSel?' checked':'')+' onchange="onOpt('+q.id+',\''+k+'\',this)">';
      html+='<div class="opt-key">'+k.toUpperCase()+'</div>';
      html+='<div class="opt-text">'+esc(q.opts[k])+'</div>';
      html+='<div class="opt-check"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg></div>';
      html+='</label>';
    });
    html+='</div>';

  } else if(q.type==='true_false'){
    html+='<div class="tf-opts">';
    [['true','✓ True'],['false','✗ False']].forEach(([v,lbl])=>{
      const isSel=(saved===v);
      html+='<label class="tf-item'+(isSel?' is-selected':'')+'" id="tf_'+q.id+'_'+v+'">';
      html+='<input type="radio" name="q_'+q.id+'" value="'+v+'"'+(isSel?' checked':'')+' onchange="onTF('+q.id+',this)">';
      html+=lbl+'</label>';
    });
    html+='</div>';

  } else {
    const st=saved?esc(saved):'';
    html+='<textarea class="q-textarea" id="ta_'+q.id+'" placeholder="Type your answer here…" oninput="onText('+q.id+',this.value)">'+st+'</textarea>';
    html+='<div style="font-size:.7rem;color:#475569;margin-top:6px;">Auto-saved as you type</div>';
  }

  html+='<div style="margin-top:24px;font-size:.72rem;color:#475569;font-weight:600;">Points: '+q.points+'</div>';
  document.getElementById('qRenderer').innerHTML=html;
  document.getElementById('qBody').scrollTop=0;
}

// ── Navigation ─────────────────────────────────────
function goToQuestion(idx){
  if(idx<0||idx>=TOTAL)return;
  const prevId=QS[curIdx]?.id;
  curIdx=idx;
  renderQ(idx);
  updateDot(QS[idx].id);
  if(prevId&&prevId!==QS[idx].id)updateDot(prevId);
  closeSidebar();
}
function prevQ(){ if(curIdx>0) goToQuestion(curIdx-1); }
function nextQ(){ if(curIdx<TOTAL-1) goToQuestion(curIdx+1); }

// ── Input handlers ─────────────────────────────────
function onOpt(qid,key,inp){
  const q=QS.find(x=>x.id==qid);
  if(q.isMulti){
    const checked=document.querySelectorAll('input[name="q_'+qid+'[]"]:checked');
    const val=Array.from(checked).map(c=>c.value).join(',');
    answers[qid]=val||'';
    ['a','b','c','d'].forEach(k=>{
      const item=document.getElementById('oi_'+qid+'_'+k);
      if(item)item.classList.toggle('is-selected',Array.from(checked).some(c=>c.value===k));
    });
    doSave(qid,val);
    setHidden(qid,val);
  } else {
    answers[qid]=key;
    ['a','b','c','d'].forEach(k=>{
      const item=document.getElementById('oi_'+qid+'_'+k);
      if(item)item.classList.toggle('is-selected',k===key);
    });
    doSave(qid,key);
    setHidden(qid,key);
  }
  syncUI(); updateDot(qid);
}

function onTF(qid,inp){
  answers[qid]=inp.value;
  ['true','false'].forEach(v=>{
    const item=document.getElementById('tf_'+qid+'_'+v);
    if(item)item.classList.toggle('is-selected',v===inp.value);
  });
  doSave(qid,inp.value);
  setHidden(qid,inp.value);
  syncUI(); updateDot(qid);
}

let _txtT={};
function onText(qid,val){
  answers[qid]=val;
  setHidden(qid,val);
  syncUI(); updateDot(qid);
  clearTimeout(_txtT[qid]);
  _txtT[qid]=setTimeout(()=>doSave(qid,val),800);
}

function setHidden(qid,val){
  const hf=document.getElementById('hf_'+qid);
  if(hf)hf.value=val||'';
}

// ── Auto-save ──────────────────────────────────────
function doSave(qid,value){
  fetch('/modules/exams/take.php?id='+EXAM_ID,{
    method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:'action=autosave&submission_id='+SUB_ID+'&qid='+qid+'&answer='+encodeURIComponent(value)+'&csrf_token='+encodeURIComponent(CSRF),
    keepalive:true
  }).catch(()=>{});
}

// ── Save progress ──────────────────────────────────
function saveProgress(){
  const q=QS[curIdx];
  if(q&&q.type==='essay'){const ta=document.getElementById('ta_'+q.id);if(ta)doSave(q.id,ta.value);}
  const btn=document.querySelector('.btn-save-prog');
  const orig=btn.textContent; btn.textContent='✓ Saved'; btn.style.color='#22c55e'; btn.style.borderColor='#22c55e';
  setTimeout(()=>{btn.textContent=orig;btn.style.color='';btn.style.borderColor='';},1500);
}

// ── Bookmark ───────────────────────────────────────
function toggleBookmarkCurrent(){
  const q=QS[curIdx]; if(!q)return;
  fetch('/modules/exams/take.php?id='+EXAM_ID,{
    method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:'action=toggle_bookmark&submission_id='+SUB_ID+'&qid='+q.id+'&csrf_token='+encodeURIComponent(CSRF)
  }).then(r=>r.json()).then(data=>{
    if(data.bookmarked) bookmarks[q.id]=true;
    else delete bookmarks[q.id];
    syncUI(); updateDot(q.id);
    const fb=document.getElementById('flagBtn');
    const fl=document.getElementById('flagLabel');
    if(data.bookmarked){fb.classList.add('is-flagged');fl.textContent='Flagged';}
    else{fb.classList.remove('is-flagged');fl.textContent='Flag for Review';}
  }).catch(()=>{});
}

// ── Submit ─────────────────────────────────────────
function confirmSubmit(){
  const u=TOTAL-ansCount();
  document.getElementById('submitMsg').innerHTML=
    u>0?'You have <strong>'+u+'</strong> unanswered question'+(u===1?'':'s')+'. Once submitted, you cannot change your answers.'
       :'All questions answered. Once submitted, you cannot change your answers.';
  document.getElementById('submitOverlay').classList.add('active');
}
function doFinalSubmit(isAuto){
  document.getElementById('submitOverlay').classList.remove('active');
  if(isAuto){
    const ai=document.querySelector('#examForm input[name="action"]');
    if(ai)ai.value='auto_submit';
  }
  document.getElementById('examForm').submit();
}

// ── Fullscreen ─────────────────────────────────────
const _forceFS={$forceFullscreen};
function enterFS(){const e=document.documentElement;if(e.requestFullscreen)e.requestFullscreen();else if(e.webkitRequestFullscreen)e.webkitRequestFullscreen();}
function exitFS(){if(document.exitFullscreen)document.exitFullscreen();}
function toggleFS(){if(!document.fullscreenElement)enterFS();else exitFS();}
if(_forceFS){
  setTimeout(()=>{if(!document.fullscreenElement)enterFS();},600);
  document.addEventListener('fullscreenchange',()=>{
    const w=document.getElementById('fsWarning');
    if(!document.fullscreenElement){if(w)w.style.display='flex';logFocus('blur');}
    else{if(w)w.style.display='none';logFocus('focus');}
  });
}

// ── Copy block ─────────────────────────────────────
if({$blockCopyPaste}){
  const showW=()=>{const w=document.getElementById('copyWarn');if(w){w.style.display='flex';clearTimeout(w._t);w._t=setTimeout(()=>w.style.display='none',2500);}};
  document.addEventListener('copy',e=>{e.preventDefault();showW();});
  document.addEventListener('cut',e=>{e.preventDefault();showW();});
  document.addEventListener('contextmenu',e=>e.preventDefault());
  document.addEventListener('keydown',e=>{if((e.ctrlKey||e.metaKey)&&['c','x'].includes(e.key.toLowerCase())){e.preventDefault();showW();}});
}

// ── Session heartbeat ──────────────────────────────
setInterval(()=>{
  fetch('/modules/exams/take.php?id='+EXAM_ID+'&check_session=1&sub='+SUB_ID+'&token='+encodeURIComponent(DB_TOKEN))
    .then(r=>r.json()).then(d=>{if(d.kicked){alert('⚠️ This exam was opened on another device.');window.location.href='/modules/exams/student.php';}}).catch(()=>{});
},15000);

// ── Focus log ──────────────────────────────────────
function logFocus(ev){
  fetch('/modules/exams/focus_log.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:'exam_id='+EXAM_ID+'&submission_id='+SUB_ID+'&event='+encodeURIComponent(ev)+'&csrf_token='+encodeURIComponent(CSRF),keepalive:true}).catch(()=>{});
}
document.addEventListener('visibilitychange',()=>logFocus(document.hidden?'blur':'focus'));
window.addEventListener('blur',()=>logFocus('blur'));
window.addEventListener('focus',()=>logFocus('focus'));

// ── Timer ──────────────────────────────────────────
const endTime=Date.now()+{$timeRemaining}*1000;
const timerEl=document.getElementById('timerDisplay');
function tick(){
  const rem=Math.max(0,Math.floor((endTime-Date.now())/1000));
  const h=Math.floor(rem/3600),m=Math.floor((rem%3600)/60),s=rem%60;
  timerEl.textContent=h>0?h+':'+String(m).padStart(2,'0')+':'+String(s).padStart(2,'0'):m+':'+String(s).padStart(2,'0');
  if(rem<120)timerEl.style.color='#ef4444';
  else if(rem<300)timerEl.style.color='#f59e0b';
  else timerEl.style.color='#6366f1';
  if(rem<=0){doFinalSubmit(true);return;}
  setTimeout(tick,500);
}
tick();

// ── Mobile sidebar ─────────────────────────────────
function openSidebar(){
  document.getElementById('examSidebar').classList.add('open');
  document.getElementById('sidebarOverlay').classList.add('open');
  const cr=document.getElementById('sbCloseRow');
  if(cr)cr.style.display='flex';
}
function closeSidebar(){
  document.getElementById('examSidebar').classList.remove('open');
  document.getElementById('sidebarOverlay').classList.remove('open');
}

// ── Keyboard shortcuts ─────────────────────────────
document.addEventListener('keydown',e=>{
  if(e.target.tagName==='TEXTAREA')return;
  if(e.key==='ArrowRight'||e.key==='ArrowDown'){e.preventDefault();nextQ();}
  if(e.key==='ArrowLeft' ||e.key==='ArrowUp')  {e.preventDefault();prevQ();}
  if(e.key==='b'||e.key==='B')toggleBookmarkCurrent();
});

// ── Init ───────────────────────────────────────────
syncUI();
updateAllDots();
renderQ(0);

// Show mobile close row if on mobile
if(window.innerWidth<=768){
  const cr=document.getElementById('sbCloseRow');
  if(cr)cr.style.display='flex';
}
</script>
JSEOF;

include __DIR__ . '/../../templates/layout_end.php';
?>
