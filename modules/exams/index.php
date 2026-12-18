<?php
require_once __DIR__ . '/../../includes/helpers.php';
requireRole('owner', 'teacher', 'assistant');

$pdo = getDB();
$cid = centerId();
$uid = authId();

$pageTitle  = 'Exams';
$activePage = 'exams';
$breadcrumbs = [
    ['label' => 'Dashboard', 'href' => '/dashboard.php'],
    ['label' => 'Exams'],
];

$status = $_GET['status'] ?? '';
$gid    = (int)($_GET['group'] ?? 0);
$type   = $_GET['type'] ?? '';
$page   = max(1, (int)($_GET['page'] ?? 1));

$where  = "WHERE e.center_id=?";
$params = [$cid];
if (!isRole('owner','assistant')) { $where .= " AND e.created_by=?"; $params[] = $uid; }
if ($status) { $where .= " AND e.status=?";   $params[] = $status; }
if ($gid)    { $where .= " AND e.group_id=?"; $params[] = $gid; }
if ($type)   { $where .= " AND e.type=?";     $params[] = $type; }

$query = "SELECT e.*,
                 g.name AS group_name,
                 u.name AS creator_name,
                 COUNT(DISTINCT eq.id)  AS question_count,
                 COUNT(DISTINCT es.id)  AS submission_count,
                 ROUND(AVG(es.percentage),1) AS avg_score
          FROM exams e
          LEFT JOIN `groups` g ON g.id=e.group_id
          LEFT JOIN users u ON u.id=e.created_by
          LEFT JOIN exam_questions eq ON eq.exam_id=e.id
          LEFT JOIN exam_submissions es ON es.exam_id=e.id AND es.status IN('submitted','graded')
          $where
          GROUP BY e.id
          ORDER BY e.created_at DESC";

$result = paginate($query, $params, $page, 20);
$exams  = $result['data'];

// Auto-activate scheduled exams / auto-close expired
foreach ($exams as $ex) {
    if ($ex['status']==='scheduled' && $ex['starts_at'] && strtotime($ex['starts_at']) <= time()) {
        $pdo->prepare("UPDATE exams SET status='active' WHERE id=?")->execute([$ex['id']]);
    }
    if ($ex['status']==='active' && $ex['ends_at'] && strtotime($ex['ends_at']) < time()) {
        $pdo->prepare("UPDATE exams SET status='closed' WHERE id=?")->execute([$ex['id']]);
    }
}

// Stats cards
$statsStmt = $pdo->prepare("SELECT
    COUNT(*) AS total,
    SUM(status='active') AS active,
    SUM(status='draft') AS drafts,
    SUM(status='closed') AS closed
    FROM exams WHERE center_id=?");
$statsStmt->execute([$cid]);
$stats = $statsStmt->fetch();

// Scope group dropdown for academy teachers
if (isRole('teacher') && isAcademyPlan()) {
    $gStmt = $pdo->prepare("SELECT id,name FROM `groups` WHERE center_id=? AND teacher_id=? AND is_active=1 ORDER BY name");
    $gStmt->execute([$cid, $uid]);
} else {
    $gStmt = $pdo->prepare("SELECT id,name FROM `groups` WHERE center_id=? AND is_active=1 ORDER BY name");
    $gStmt->execute([$cid]);
}
$groups = $gStmt->fetchAll();

// Handle quick delete from index
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_verify();
    if ($_POST['action']==='delete') {
        $delId = (int)($_POST['exam_id'] ?? 0);
        $chk = $pdo->prepare("SELECT id,title,status FROM exams WHERE id=? AND center_id=?");
        $chk->execute([$delId,$cid]);
        $delExam = $chk->fetch();
        if ($delExam) {
            if (!isRole('owner')) {
                $own = $pdo->prepare("SELECT id FROM exams WHERE id=? AND created_by=?");
                $own->execute([$delId,$uid]);
                if (!$own->fetch()) { flash('error','Not authorized.'); redirect('index.php'); }
            }
            // Clean up all related data
            $pdo->prepare("DELETE ea FROM exam_answers ea JOIN exam_submissions es ON es.id=ea.submission_id WHERE es.exam_id=?")->execute([$delId]);
            $pdo->prepare("DELETE FROM exam_submissions WHERE exam_id=?")->execute([$delId]);
            $pdo->prepare("DELETE FROM exam_questions WHERE exam_id=?")->execute([$delId]);
            $pdo->prepare("DELETE FROM exam_reopens WHERE exam_id=?")->execute([$delId]);
            $pdo->prepare("DELETE FROM exams WHERE id=? AND center_id=?")->execute([$delId,$cid]);
            auditLog('exam.deleted','exam',$delId,['title'=>$delExam['title'],'was_status'=>$delExam['status']]);
            flash('success','"'.sanitize($delExam['title']).'" deleted.');
        }
    }
    redirect('index.php?status='.$status.'&type='.$type.'&group='.$gid);
}

include __DIR__ . '/../../templates/layout.php';
?>

<div class="page-header">
  <div>
    <h1 class="page-title">Exams &amp; Quizzes</h1>
    <p class="page-subtitle"><?= number_format($result['total']) ?> total exams</p>
  </div>
  <div style="display:flex;gap:10px;">
    <a href="question_bank.php" class="btn btn-ghost">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
      Question Bank
    </a>
    <a href="paper_studio.php" class="btn btn-ghost">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><polyline points="10 9 9 9 8 9"/></svg>
      Paper Studio
    </a>
    <a href="create.php" class="btn btn-primary">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      New Exam
    </a>
  </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:24px;">
  <div class="stat-card" style="--stat-color:var(--accent);--stat-bg:var(--accent-subtle)">
    <div class="stat-value"><?= (int)$stats['total'] ?></div>
    <div class="stat-label">Total Exams</div>
  </div>
  <div class="stat-card" style="--stat-color:#22c55e;--stat-bg:rgba(34,197,94,0.1)">
    <div class="stat-value"><?= (int)$stats['active'] ?></div>
    <div class="stat-label">Active Now</div>
  </div>
  <div class="stat-card" style="--stat-color:#f59e0b;--stat-bg:rgba(245,158,11,0.1)">
    <div class="stat-value"><?= (int)$stats['drafts'] ?></div>
    <div class="stat-label">Drafts</div>
  </div>
  <div class="stat-card" style="--stat-color:#8b5cf6;--stat-bg:rgba(139,92,246,0.1)">
    <div class="stat-value"><?= (int)$stats['closed'] ?></div>
    <div class="stat-label">Completed</div>
  </div>
</div>

<!-- Filters + Table -->
<div class="card">
  <div class="content-toolbar">
    <form method="GET" class="filter-bar" style="flex:1;display:flex">
      <select name="status" class="form-control" onchange="this.form.submit()">
        <option value="">All Status</option>
        <?php foreach(['draft','scheduled','active','closed','archived'] as $s): ?>
        <option value="<?=$s?>" <?=$status===$s?'selected':''?>><?=ucfirst($s)?></option>
        <?php endforeach; ?>
      </select>
      <select name="type" class="form-control" onchange="this.form.submit()">
        <option value="">All Types</option>
        <option value="exam"     <?=$type==='exam'    ?'selected':''?>>Exam</option>
        <option value="quiz"     <?=$type==='quiz'    ?'selected':''?>>Quiz</option>
        <option value="practice" <?=$type==='practice'?'selected':''?>>Practice</option>
      </select>
      <select name="group" class="form-control" onchange="this.form.submit()">
        <option value="">All Groups</option>
        <?php foreach($groups as $g): ?>
        <option value="<?=$g['id']?>" <?=$gid==$g['id']?'selected':''?>><?=sanitize($g['name'])?></option>
        <?php endforeach; ?>
      </select>
      <?php if($status||$type||$gid): ?>
      <a href="index.php" class="btn btn-ghost btn-sm" style="color:var(--danger);">✕ Clear</a>
      <?php endif; ?>
      <div class="filter-count"><?=$result['total']?> exams</div>
    </form>
  </div>
  <div class="card-body no-padding">
    <?php if ($exams): ?>
    <table class="data-table mobile-cards">
      <thead>
        <tr>
          <th>Title</th><th class="hide-mobile">Type</th><th class="hide-mobile">Group</th><th class="hide-mobile">Questions</th>
          <th class="hide-mobile">Submissions</th><th class="hide-mobile">Avg Score</th><th>Status</th><th style="text-align:right;">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($exams as $ex):
          $statusBadge = [
            'draft'     => 'badge-muted',
            'scheduled' => 'badge-info',
            'active'    => 'badge-success',
            'closed'    => 'badge-warning',
            'archived'  => 'badge-muted',
          ][$ex['status']] ?? 'badge-muted';
          $typeBadge = ['exam'=>'badge-danger','quiz'=>'badge-warning','practice'=>'badge-info'][$ex['type']] ?? 'badge-muted';
          $avgColor  = $ex['avg_score'] >= $ex['passing_score'] ? 'var(--success)' : ($ex['avg_score'] > 0 ? 'var(--danger)' : 'var(--text-muted)');
        ?>
        <tr>
          <td class="mc-primary">
            <div class="cell-primary"><?=sanitize($ex['title'])?></div>
            <div style="font-size:0.72rem;color:var(--text-muted);">
              <?=sanitize($ex['creator_name'])?>
              <?php if($ex['starts_at']): ?> · <?=date('M j, H:i',strtotime($ex['starts_at']))?><?php endif; ?>
            </div>
          </td>
          <td class="hide-mobile"><span class="badge <?=$typeBadge?>"><?=ucfirst($ex['type'])?></span></td>
          <td class="hide-mobile" style="color:var(--text-secondary);font-size:0.84rem;"><?=sanitize($ex['group_name']??'—')?></td>
          <td class="hide-mobile"><?=(int)$ex['question_count']?></td>
          <td class="hide-mobile"><?=(int)$ex['submission_count']?></td>
          <td class="hide-mobile" style="font-weight:600;color:<?=$avgColor?>;"><?=$ex['avg_score']??'—'?><?=$ex['avg_score']?'%':''?></td>
          <td data-label="Status"><span class="badge <?=$statusBadge?>"><?=ucfirst($ex['status'])?></span></td>
          <td class="mc-actions">
            <a href="view.php?id=<?=$ex['id']?>" class="btn btn-ghost btn-sm" title="View">View</a>
            <a href="edit.php?id=<?=$ex['id']?>" class="btn btn-ghost btn-sm" title="Edit" style="color:var(--accent);">Edit</a>
            <?php if(in_array($ex['status'],['draft','scheduled'])): ?>
            <a href="builder.php?id=<?=$ex['id']?>" class="btn btn-ghost btn-sm">Questions</a>
            <?php endif; ?>
            <?php if(in_array($ex['status'],['active','closed'])): ?>
            <a href="results.php?id=<?=$ex['id']?>" class="btn btn-ghost btn-sm"
               style="<?=$ex['status']==='active'?'color:var(--success);':''?>">Results</a>
            <?php endif; ?>
            <?php
            $delConfirm = $ex['status']==='active'
                ? "⚠️ WARNING: This exam is ACTIVE.\\n\\nDeleting will remove all student submissions and answers.\\n\\nAre you absolutely sure?"
                : "Delete \"".addslashes(sanitize($ex['title']))."\" and all its questions?\\n\\nThis cannot be undone.";
            ?>
            <form method="POST" style="display:inline;"
                  onsubmit="return confirm('<?=$delConfirm?>')">
              <?=csrf_field()?>
              <input type="hidden" name="action"   value="delete">
              <input type="hidden" name="exam_id"  value="<?=$ex['id']?>">
              <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--danger);">Delete</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php if($result['last_page']>1): ?>
    <div class="pagination">
      <span>Page <?=$result['current_page']?> of <?=$result['last_page']?></span>
      <div class="page-btns">
        <?php for($i=1;$i<=$result['last_page'];$i++): ?>
        <a href="?page=<?=$i?>&status=<?=$status?>&type=<?=$type?>&group=<?=$gid?>"
           class="page-btn <?=$i===$result['current_page']?'active':''?>"><?=$i?></a>
        <?php endfor; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php else: ?>
    <div class="empty-state">
      <div class="empty-icon">📝</div>
      <div class="empty-title">No exams found</div>
      <div class="empty-desc">
        <a href="create.php" class="btn btn-primary btn-sm" style="margin-top:14px;">Create First Exam</a>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php include __DIR__ . '/../../templates/layout_end.php'; ?>
