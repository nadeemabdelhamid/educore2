<?php
require_once __DIR__ . '/includes/helpers.php';
requireAuth();

// Students get their own portal
if (isRole('student')) {
    redirect('/modules/students/home.php');
}

// Super admin redirects to platform admin panel
if (isRole('super_admin')) {
    redirect('/modules/admin/centers.php');
}

$pageTitle  = 'Dashboard';
$activePage = 'dashboard';

$pdo = getDB();
$cid = centerId();

// ─── STATS ────────────────────────────────────────────────
$stats = [];

if ($cid) {
    $uid = authId();
    $isAcademyTeacher = (isRole('teacher') && isAcademyPlan());

    // Total students — scoped for academy teachers
    if ($isAcademyTeacher) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM student_teachers WHERE teacher_id=? AND center_id=?");
        $s->execute([$uid, $cid]);
    } else {
        $s = $pdo->prepare("SELECT COUNT(*) FROM students WHERE center_id = ? AND is_active = 1");
        $s->execute([$cid]);
    }
    $stats['students'] = $s->fetchColumn();

    // Total groups — scoped for academy teachers
    if ($isAcademyTeacher) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM `groups` WHERE center_id=? AND teacher_id=? AND is_active=1");
        $s->execute([$cid, $uid]);
    } else {
        $s = $pdo->prepare("SELECT COUNT(*) FROM `groups` WHERE center_id = ? AND is_active = 1");
        $s->execute([$cid]);
    }
    $stats['groups'] = $s->fetchColumn();

    // Attendance sessions this month — scoped for academy teachers
    if ($isAcademyTeacher) {
        $s = $pdo->prepare("SELECT COUNT(*) FROM attendance_sessions WHERE center_id=? AND teacher_id=? AND MONTH(session_date)=MONTH(NOW()) AND YEAR(session_date)=YEAR(NOW())");
        $s->execute([$cid, $uid]);
    } else {
        $s = $pdo->prepare("SELECT COUNT(*) FROM attendance_sessions WHERE center_id = ? AND MONTH(session_date)=MONTH(NOW()) AND YEAR(session_date)=YEAR(NOW())");
        $s->execute([$cid]);
    }
    $stats['sessions'] = $s->fetchColumn();

    // Monthly income — owner only on academy plan
    if (!$isAcademyTeacher) {
        $s = $pdo->prepare("SELECT COALESCE(SUM(paid_amount),0) FROM payments WHERE center_id = ? AND MONTH(paid_date)=MONTH(NOW()) AND status IN('paid','partial')");
        $s->execute([$cid]);
        $stats['income'] = $s->fetchColumn();
        $s = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE center_id = ? AND status IN('unpaid','overdue')");
        $s->execute([$cid]);
        $stats['unpaid'] = $s->fetchColumn();
    }

    // Recent students — scoped for academy teachers
    if ($isAcademyTeacher) {
        $s = $pdo->prepare("SELECT s.* FROM students s INNER JOIN student_teachers st ON st.student_id=s.id WHERE st.teacher_id=? AND st.center_id=? ORDER BY st.assigned_at DESC LIMIT 6");
        $s->execute([$uid, $cid]);
    } else {
        $s = $pdo->prepare("SELECT * FROM students WHERE center_id = ? ORDER BY created_at DESC LIMIT 6");
        $s->execute([$cid]);
    }
    $recentStudents = $s->fetchAll();

    // Recent payments — owner only
    if (!$isAcademyTeacher) {
        $s = $pdo->prepare("SELECT p.*, s.name as student_name FROM payments p
                             JOIN students s ON s.id = p.student_id
                             WHERE p.center_id = ? ORDER BY p.created_at DESC LIMIT 5");
        $s->execute([$cid]);
        $recentPayments = $s->fetchAll();
    } else {
        $recentPayments = [];
    }

    // Attendance sessions this week — scoped for academy teachers
    if ($isAcademyTeacher) {
        $s = $pdo->prepare("SELECT a.*, g.name as group_name, u.name as teacher_name
                             FROM attendance_sessions a
                             JOIN `groups` g ON g.id = a.group_id
                             JOIN users u ON u.id = a.teacher_id
                             WHERE a.center_id=? AND a.teacher_id=? AND a.session_date >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                             ORDER BY a.created_at DESC LIMIT 5");
        $s->execute([$cid, $uid]);
    } else {
        $s = $pdo->prepare("SELECT a.*, g.name as group_name, u.name as teacher_name
                             FROM attendance_sessions a
                             JOIN `groups` g ON g.id = a.group_id
                             JOIN users u ON u.id = a.teacher_id
                             WHERE a.center_id = ? AND a.session_date >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                             ORDER BY a.created_at DESC LIMIT 5");
        $s->execute([$cid]);
    }
    $recentSessions = $s->fetchAll();
}

include __DIR__ . '/templates/layout.php';
?>

<style>
/* ── Dashboard-specific layout ─────────────────────────── */
.dash-welcome{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:24px;flex-wrap:wrap}
.dash-welcome h1{font-family:var(--font-display);font-size:1.4rem;font-weight:700;color:var(--text-primary);letter-spacing:-0.025em;line-height:1.3}
.dash-welcome h1 span{color:var(--text-muted);font-weight:400;font-size:0.82rem;display:block;letter-spacing:0;margin-top:2px;font-family:var(--font-body)}
.dash-actions{display:flex;gap:8px;flex-wrap:wrap}

.quick-actions{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:24px}
.qa-item{display:flex;align-items:center;gap:10px;padding:13px 16px;background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-md);text-decoration:none;color:var(--text-secondary);font-size:0.82rem;font-weight:500;transition:all 0.15s}
.qa-item:hover{border-color:var(--accent);color:var(--accent);background:var(--accent-subtle)}
.qa-icon{width:32px;height:32px;border-radius:var(--radius-sm);display:flex;align-items:center;justify-content:center;flex-shrink:0}

/* ── Main 2-col grid ── */
.dash-grid{display:grid;grid-template-columns:1fr 340px;gap:20px;margin-bottom:20px;align-items:start}
.dash-col-left{display:flex;flex-direction:column;gap:20px}
.dash-col-right{display:flex;flex-direction:column;gap:20px}

/* ── Stat cards ── */
.dash-stats{display:grid;grid-template-columns:repeat(2,1fr);gap:12px}
.ds-card{background:var(--bg-card);border:1px solid var(--border);border-radius:var(--radius-md);padding:18px;position:relative;overflow:hidden}
.ds-top{display:flex;align-items:center;justify-content:space-between;margin-bottom:8px}
.ds-label{font-size:0.72rem;font-weight:500;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.03em}
.ds-val{font-family:var(--font-display);font-size:1.6rem;font-weight:700;color:var(--text-primary);letter-spacing:-0.02em}
.ds-foot{font-size:0.68rem;font-weight:500;margin-top:6px}

/* ── Timeline (payments) ── */
.timeline-list{display:flex;flex-direction:column}
.tl-item{display:flex;gap:12px;padding:14px 16px;border-bottom:1px solid var(--border);transition:background 0.1s;text-decoration:none;color:inherit}
.tl-item:last-child{border-bottom:none}
.tl-item:hover{background:var(--bg-hover)}
.tl-dot{width:8px;height:8px;border-radius:50%;margin-top:5px;flex-shrink:0}
.tl-content{flex:1;min-width:0}
.tl-title{font-size:0.82rem;font-weight:600;color:var(--text-primary);line-height:1.3}
.tl-meta{font-size:0.72rem;color:var(--text-muted);margin-top:2px}

/* ── Student rows ── */
.student-row{display:flex;align-items:center;gap:12px;padding:12px 16px;border-bottom:1px solid var(--border);transition:background 0.1s}
.student-row:last-child{border-bottom:none}
.student-row:hover{background:var(--bg-hover)}
.student-info{flex:1;min-width:0}
.student-info strong{font-size:0.82rem;font-weight:600;color:var(--text-primary);display:block}
.student-info small{font-size:0.72rem;color:var(--text-muted)}

/* ── Attendance table → cards on mobile ── */
.att-table-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch}
.att-table-wrap .data-table{min-width:380px}
.att-card{display:none}

/* ── Breakpoints ── */
@media(max-width:1100px){
  .dash-grid{grid-template-columns:1fr}
  .dash-col-right{order:-1}
  .dash-col-left{order:1}
}
@media(max-width:768px){
  .dash-welcome{flex-direction:column;align-items:stretch}
  .dash-actions{width:100%}
  .dash-actions .btn{flex:1;justify-content:center}
  .quick-actions{grid-template-columns:repeat(2,1fr)}
  .dash-stats{grid-template-columns:repeat(2,1fr)}
  .ds-val{font-size:1.35rem}
  /* Attendance: hide table, show cards */
  .att-table-wrap .data-table{display:none}
  .att-card{
    display:flex;align-items:center;justify-content:space-between;
    gap:10px;padding:13px 16px;border-bottom:1px solid var(--border);
  }
  .att-card:last-child{border-bottom:none}
  .att-card-group{font-size:0.84rem;font-weight:600;color:var(--text-primary)}
  .att-card-meta{font-size:0.72rem;color:var(--text-muted);margin-top:2px}
}
@media(max-width:480px){
  .ds-card{padding:13px}
  .ds-val{font-size:1.2rem}
  .quick-actions{grid-template-columns:repeat(2,1fr)}
}
</style>

<!-- WELCOME BAR -->
<div class="dash-welcome">
  <h1>
    Good <?= (date('H') < 12 ? 'morning' : (date('H') < 18 ? 'afternoon' : 'evening')) ?>,
    <?= sanitize(explode(' ', auth()['name'])[0]) ?>
    <span><?= date('l, F j, Y') ?></span>
  </h1>
  <div class="dash-actions">
    <?php if (isRole('owner', 'teacher')): ?>
    <a href="/modules/attendance/create.php" class="btn btn-primary">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
      New Session
    </a>
    <a href="/modules/students/create.php" class="btn btn-ghost">Add Student</a>
    <?php endif; ?>
  </div>
</div>

<!-- QUICK ACTIONS -->
<div class="quick-actions">
  <a href="/modules/students/" class="qa-item">
    <div class="qa-icon" style="background:rgba(37,99,235,0.08);color:#2563eb">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
    </div>
    Students
  </a>
  <a href="/modules/groups/" class="qa-item">
    <div class="qa-icon" style="background:rgba(139,92,246,0.08);color:#8b5cf6">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg>
    </div>
    Groups
  </a>
  <a href="/modules/exams/" class="qa-item">
    <div class="qa-icon" style="background:rgba(249,115,22,0.08);color:#f97316">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
    </div>
    Exams
  </a>
  <?php if (!(isRole('teacher') && isAcademyPlan())): ?>
  <a href="/modules/payments/" class="qa-item">
    <div class="qa-icon" style="background:rgba(5,150,105,0.08);color:#059669">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
    </div>
    Payments
  </a>
  <?php endif; ?>
</div>

<!-- MAIN GRID: 2/3 + 1/3 -->
<div class="dash-grid">

  <!-- LEFT COLUMN -->
  <div class="dash-col-left">
    <!-- Stats 2×2 -->
    <div class="dash-stats">
      <div class="ds-card" style="--c:#2563eb"><div style="position:absolute;left:0;top:0;bottom:0;width:3px;background:#2563eb;border-radius:0 2px 2px 0"></div>
        <div class="ds-top"><span class="ds-label">Students</span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg></div>
        <div class="ds-val"><?= number_format($stats['students'] ?? 0) ?></div>
        <div class="ds-foot" style="color:var(--success)">Active</div>
      </div>
      <div class="ds-card"><div style="position:absolute;left:0;top:0;bottom:0;width:3px;background:#8b5cf6;border-radius:0 2px 2px 0"></div>
        <div class="ds-top"><span class="ds-label">Groups</span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#8b5cf6" stroke-width="2"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/></svg></div>
        <div class="ds-val"><?= number_format($stats['groups'] ?? 0) ?></div>
        <div class="ds-foot" style="color:var(--success)">Running</div>
      </div>
      <div class="ds-card"><div style="position:absolute;left:0;top:0;bottom:0;width:3px;background:var(--accent);border-radius:0 2px 2px 0"></div>
        <div class="ds-top"><span class="ds-label">Sessions</span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="var(--accent)" stroke-width="2"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg></div>
        <div class="ds-val"><?= number_format($stats['sessions'] ?? 0) ?></div>
        <div class="ds-foot" style="color:var(--text-muted)">This month</div>
      </div>
      <?php if (!(isRole('teacher') && isAcademyPlan())): ?>
      <div class="ds-card"><div style="position:absolute;left:0;top:0;bottom:0;width:3px;background:#059669;border-radius:0 2px 2px 0"></div>
        <div class="ds-top"><span class="ds-label">Income</span><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#059669" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg></div>
        <div class="ds-val"><?= number_format($stats['income'] ?? 0) ?> <small style="font-size:0.6em;opacity:0.5">EGP</small></div>
        <?php if (($stats['unpaid'] ?? 0) > 0): ?>
        <div class="ds-foot" style="color:var(--danger)"><?= $stats['unpaid'] ?> unpaid</div>
        <?php else: ?>
        <div class="ds-foot" style="color:var(--success)">All collected</div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- Attendance Sessions -->
    <div class="card">
      <div class="card-header">
        <span class="card-title">Recent Attendance</span>
        <a href="/modules/attendance/" class="btn btn-ghost btn-sm">View all</a>
      </div>
      <div class="card-body no-padding">
        <?php if (!empty($recentSessions)): ?>
        <!-- Desktop table -->
        <div class="att-table-wrap">
          <table class="data-table">
            <thead><tr><th>Group</th><th>Teacher</th><th>Date</th><th>Status</th></tr></thead>
            <tbody>
              <?php foreach ($recentSessions as $sess): ?>
              <tr>
                <td class="cell-primary"><?= sanitize($sess['group_name']) ?></td>
                <td><?= sanitize($sess['teacher_name']) ?></td>
                <td><?= date('M j', strtotime($sess['session_date'])) ?></td>
                <td>
                  <?php if ($sess['status'] === 'open'): ?>
                    <span class="badge badge-success">Open</span>
                  <?php else: ?>
                    <span class="badge badge-muted">Closed</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <!-- Mobile cards -->
        <?php foreach ($recentSessions as $sess): ?>
        <div class="att-card">
          <div>
            <div class="att-card-group"><?= sanitize($sess['group_name']) ?></div>
            <div class="att-card-meta"><?= sanitize($sess['teacher_name']) ?> · <?= date('M j', strtotime($sess['session_date'])) ?></div>
          </div>
          <?php if ($sess['status'] === 'open'): ?>
            <span class="badge badge-success">Open</span>
          <?php else: ?>
            <span class="badge badge-muted">Closed</span>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php else: ?>
        <div class="empty-state" style="padding:40px 20px">
          <div style="width:40px;height:40px;border-radius:var(--radius-sm);background:var(--bg-elevated);display:inline-flex;align-items:center;justify-content:center;margin-bottom:12px;color:var(--text-muted)">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
          </div>
          <div class="empty-title">No sessions yet</div>
          <div class="empty-desc">Start your first attendance session</div>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- Recent Students — compact row layout -->
    <div class="card">
      <div class="card-header">
        <span class="card-title">Recent Students</span>
        <a href="/modules/students/" class="btn btn-ghost btn-sm">View all</a>
      </div>
      <div class="card-body no-padding">
        <?php if (!empty($recentStudents)): ?>
          <?php foreach ($recentStudents as $student): ?>
          <div class="student-row">
            <div class="avatar avatar-sm" style="background:<?= sprintf('#%06x', crc32($student['name']) & 0xFFFFFF) ?>;color:#fff"><?= strtoupper(substr($student['name'],0,2)) ?></div>
            <div class="student-info">
              <strong><?= sanitize($student['name']) ?></strong>
              <small><?= sanitize($student['email'] ?: $student['phone'] ?: 'No contact') ?> · <?= date('M j', strtotime($student['created_at'])) ?></small>
            </div>
            <?php if ($student['is_active']): ?>
              <span class="badge badge-success">Active</span>
            <?php else: ?>
              <span class="badge badge-muted">Inactive</span>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        <?php else: ?>
        <div class="empty-state" style="padding:40px 20px">
          <div style="width:40px;height:40px;border-radius:var(--radius-sm);background:var(--bg-elevated);display:inline-flex;align-items:center;justify-content:center;margin-bottom:12px;color:var(--text-muted)">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/></svg>
          </div>
          <div class="empty-title">No students yet</div>
          <div class="empty-desc"><a href="/modules/students/create.php" class="btn btn-primary btn-sm" style="margin-top:10px">Add First Student</a></div>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- RIGHT SIDEBAR -->
  <div class="dash-col-right">
    <!-- Payments panel -->
    <?php if (!(isRole('teacher') && isAcademyPlan())): ?>
    <div class="card card-payments">
      <div class="card-header">
        <span class="card-title">Payments</span>
        <a href="/modules/payments/" class="btn btn-ghost btn-sm">View all</a>
      </div>
      <div class="card-body no-padding">
        <?php if (!empty($recentPayments)): ?>
        <div class="timeline-list">
          <?php foreach ($recentPayments as $pay):
            $dotColors = ['paid'=>'#059669','partial'=>'#d97706','unpaid'=>'#dc2626','overdue'=>'#dc2626'];
            $dotColor = $dotColors[$pay['status']] ?? '#9ca3af';
          ?>
          <div class="tl-item">
            <div class="tl-dot" style="background:<?=$dotColor?>"></div>
            <div class="tl-content">
              <div class="tl-title"><?= sanitize($pay['student_name']) ?></div>
              <div class="tl-meta"><?= number_format($pay['paid_amount']) ?> EGP · <?= ucfirst($pay['status']) ?></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="empty-state" style="padding:32px 16px">
          <div style="width:36px;height:36px;border-radius:var(--radius-sm);background:var(--bg-elevated);display:inline-flex;align-items:center;justify-content:center;margin-bottom:10px;color:var(--text-muted)">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/></svg>
          </div>
          <div class="empty-title">No payments yet</div>
          <div class="empty-desc">Payments will appear here</div>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- Quick Links card -->
    <div class="card card-quicklinks">
      <div class="card-header">
        <span class="card-title">Quick Links</span>
      </div>
      <div class="card-body" style="padding:8px">
        <a href="/modules/reports/" class="qa-item" style="border:none;border-radius:var(--radius-sm)">
          <div class="qa-icon" style="background:var(--bg-elevated);color:var(--text-muted);width:28px;height:28px">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
          </div>
          Reports & Analytics
        </a>
        <a href="/modules/settings/" class="qa-item" style="border:none;border-radius:var(--radius-sm)">
          <div class="qa-icon" style="background:var(--bg-elevated);color:var(--text-muted);width:28px;height:28px">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
          </div>
          Center Settings
        </a>
        <?php if (isRole('owner')): ?>
        <a href="/modules/settings/subscription.php" class="qa-item" style="border:none;border-radius:var(--radius-sm)">
          <div class="qa-icon" style="background:var(--bg-elevated);color:var(--text-muted);width:28px;height:28px">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
          </div>
          Subscription
        </a>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>

<?php include __DIR__ . '/templates/layout_end.php'; ?>
