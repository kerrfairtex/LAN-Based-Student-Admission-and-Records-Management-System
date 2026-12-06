<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/lis.php';

require_login();

// Class list per section (male learners first, then female, alphabetical),
// the list advisers ask for at the start of every school year. Print or CSV.

$activeYear = active_school_year();
$yearId = (int) ($_GET['school_year_id'] ?? ($activeYear['id'] ?? 0));
$sectionParam = (string) ($_GET['section_id'] ?? '');
$unassigned = $sectionParam === 'none';
$sectionId = $unassigned ? 0 : (int) $sectionParam;

$yearStmt = db()->prepare('SELECT * FROM trac_jhs_sarms.school_years WHERE id = :id');
$yearStmt->execute(['id' => $yearId]);
$year = $yearStmt->fetch() ?: null;

$section = null;
if ($sectionId > 0) {
    $stmt = db()->prepare(
        'SELECT s.id, s.name, s.grade_level_id, g.name AS grade_name
         FROM trac_jhs_sarms.sections s
         JOIN trac_jhs_sarms.grade_levels g ON g.id = s.grade_level_id
         WHERE s.id = :id'
    );
    $stmt->execute(['id' => $sectionId]);
    $section = $stmt->fetch() ?: null;
}

$rows = [];
if ($year && ($section || $unassigned)) {
    $sql = 'SELECT st.lrn, st.student_id_no, st.last_name, st.first_name, st.middle_name, st.suffix,
                   st.sex, st.birthdate, st.guardian_name, st.guardian_contact,
                   e.enrollment_type, g.name AS grade_name
            FROM trac_jhs_sarms.enrollments e
            JOIN trac_jhs_sarms.students st ON st.id = e.student_id
            JOIN trac_jhs_sarms.grade_levels g ON g.id = e.grade_level_id
            WHERE e.school_year_id = :year_id
              AND e.status IN (\'enrolled\', \'completed\')
              AND ' . ($unassigned ? 'e.section_id IS NULL' : 'e.section_id = :section_id') . '
            ORDER BY CASE st.sex WHEN \'Male\' THEN 0 ELSE 1 END, g.id, st.last_name, st.first_name';
    $params = ['year_id' => $yearId];
    if (!$unassigned) {
        $params['section_id'] = $sectionId;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

$title = $unassigned ? 'Unassigned learners' : ($section ? "{$section['grade_name']} - {$section['name']}" : '');

/** Age on 31 October of the school year's first calendar year (DepEd cut-off). */
$ageAsOf = static function (string $birthdate) use ($year): string {
    if (!$year || !preg_match('/^(\d{4})-/', (string) $year['label'], $m)) {
        return '';
    }
    try {
        return (string) (new DateTimeImmutable($birthdate))->diff(new DateTimeImmutable($m[1] . '-10-31'))->y;
    } catch (Throwable) {
        return '';
    }
};

$fullName = static fn (array $r): string => trim(
    $r['last_name'] . ', ' . $r['first_name']
    . ($r['suffix'] ? ' ' . $r['suffix'] : '')
    . ($r['middle_name'] ? ' ' . $r['middle_name'] : '')
);

if (wants_csv() && $title !== '' && $year) {
    $i = 0;
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            ++$i, $r['lrn'], $r['student_id_no'], $fullName($r), $r['sex'], $r['birthdate'],
            $ageAsOf($r['birthdate']), $r['grade_name'], ucfirst($r['enrollment_type']),
            $r['guardian_name'], $r['guardian_contact'],
        ];
    }
    send_csv(
        'class_list_' . $year['label'] . '_' . $title . '.csv',
        ['No.', 'LRN', 'Student ID', 'Name', 'Sex', 'Birthdate', 'Age (Oct 31)', 'Grade', 'Type', 'Guardian', 'Guardian Contact'],
        $out,
        "Class list CSV: {$title}, SY {$year['label']} (" . count($out) . ' learners)'
    );
}

$sections = fetch_sections();
$males = array_values(array_filter($rows, static fn ($r) => $r['sex'] === 'Male'));
$females = array_values(array_filter($rows, static fn ($r) => $r['sex'] !== 'Male'));
$noLrn = count(array_filter($rows, static fn ($r) => trim((string) $r['lrn']) === ''));
$noContact = count(array_filter($rows, static fn ($r) => trim((string) $r['guardian_contact']) === ''));

/** "DELA CRUZ, Juan Santos Jr." — surname in capitals, as on DepEd school forms. */
$formName = static fn (array $r): string => trim(
    mb_strtoupper((string) $r['last_name']) . ', ' . $r['first_name']
    . ($r['middle_name'] ? ' ' . $r['middle_name'] : '')
    . ($r['suffix'] ? ' ' . $r['suffix'] : '')
);
$formDate = static function (?string $d): string {
    try {
        return $d ? (new DateTimeImmutable($d))->format('m/d/Y') : '';
    } catch (Throwable) {
        return (string) $d;
    }
};
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);

render_header('Class List', 'reports');
?>
<div class="no-print panel-card glass-panel mb-3 cl-toolbar">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-sm-4 col-md-3">
            <label class="form-label small mb-1" for="cl_year">School year</label>
            <select id="cl_year" name="school_year_id" class="form-select form-select-sm">
                <?php foreach (fetch_school_years() as $y): ?>
                    <option value="<?= (int) $y['id'] ?>" <?= (int) $y['id'] === $yearId ? 'selected' : '' ?>><?= e($y['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-sm-8 col-md-5">
            <label class="form-label small mb-1" for="cl_section">Section</label>
            <select id="cl_section" name="section_id" class="form-select form-select-sm" required>
                <option value="">Choose a section</option>
                <?php foreach ($sections as $s): ?>
                    <option value="<?= (int) $s['id'] ?>" <?= (int) $s['id'] === $sectionId ? 'selected' : '' ?>><?= e($s['grade_name'] . ' - ' . $s['name']) ?></option>
                <?php endforeach; ?>
                <option value="none" <?= $unassigned ? 'selected' : '' ?>>No section yet (unassigned)</option>
            </select>
        </div>
        <div class="col-md-4 d-flex gap-2 flex-wrap">
            <button type="submit" class="btn btn-primary btn-sm">Show class list</button>
            <a href="<?= e(url('/modules/reports/index.php')) ?>" class="btn btn-outline-light btn-sm">Back to reports</a>
        </div>
    </form>

    <?php if ($title !== '' && $year): ?>
        <div class="cl-summary" role="status">
            <p class="cl-summary__count">
                <?php if ($rows): ?>
                    <strong><?= e($plural(count($rows), 'learner', 'learners')) ?></strong>
                    in <?= e($title) ?>: <?= count($males) ?> male, <?= count($females) ?> female.
                    <?php if ($noLrn || $noContact): ?>
                        <span class="cl-summary__gap">
                            <?php
                            $gaps = [];
                            if ($noLrn) { $gaps[] = $noLrn === 1 ? '1 has no LRN' : "{$noLrn} have no LRN"; }
                            if ($noContact) { $gaps[] = $noContact === 1 ? '1 has no guardian contact' : "{$noContact} have no guardian contact"; }
                            echo e(ucfirst(implode('; ', $gaps)) . '.');
                            ?>
                            Marked below; they print as blank lines.
                        </span>
                    <?php endif; ?>
                <?php else: ?>
                    No enrolled learners in <?= e($title) ?> for SY <?= e($year['label']) ?>.
                <?php endif; ?>
            </p>
            <?php if ($rows): ?>
                <div class="d-flex gap-2 flex-wrap">
                    <button type="button" onclick="window.print()" class="btn btn-primary btn-sm"><i class="bi bi-printer" aria-hidden="true"></i> Print class list</button>
                    <a href="<?= e(csv_url('/modules/reports/class_list.php')) ?>" class="btn btn-outline-light btn-sm"><i class="bi bi-filetype-csv" aria-hidden="true"></i> Export CSV</a>
                </div>
            <?php else: ?>
                <a href="<?= e(url('/modules/enrollment/index.php')) ?>" class="btn btn-outline-light btn-sm">Go to enrollment</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($title === '' || !$year): ?>
    <div class="cl-empty">
        <p>Choose a school year and a section, then select <strong>Show class list</strong>.
        Pick <em>No section yet</em> to see enrolled learners who still need a section.</p>
    </div>
<?php elseif ($rows): ?>
<article class="print-report class-list" aria-label="Class list for <?= e($title) ?>, school year <?= e($year['label']) ?>">
    <header class="cl-head">
        <img class="cl-head__seal" src="<?= e(url('/assets/img/trac-jhs-seal.jpeg')) ?>" alt="" width="72" height="72"
             onerror="this.style.visibility='hidden'">
        <div class="cl-head__letter">
            <p>Republic of the Philippines</p>
            <p>Department of Education</p>
            <p><?= e(APP_REGION) ?>, <?= e(lis_division()) ?></p>
            <p class="cl-head__school"><?= e(APP_SCHOOL) ?></p>
            <p><?= e(APP_LOCATION) ?></p>
        </div>
        <span class="cl-head__seal" aria-hidden="true"></span>
    </header>

    <h1 class="cl-title">Class List</h1>

    <dl class="cl-fields">
        <div><dt><?= $unassigned ? 'Group' : 'Grade &amp; section' ?></dt><dd><?= e($title) ?></dd></div>
        <div><dt>School year</dt><dd><?= e($year['label']) ?></dd></div>
        <div><dt>Class adviser</dt><dd class="cl-fill"></dd></div>
        <div><dt>Date generated</dt><dd><?= e(date('F j, Y')) ?></dd></div>
    </dl>

    <table class="cl-table">
        <colgroup>
            <col class="cl-c-no"><col class="cl-c-lrn"><col class="cl-c-name">
            <col class="cl-c-date"><col class="cl-c-age"><col class="cl-c-type"><col class="cl-c-phone">
        </colgroup>
        <thead>
            <tr>
                <th scope="col">No.</th>
                <th scope="col">LRN</th>
                <th scope="col">Name <span class="cl-th-note">(Last, First Middle)</span></th>
                <th scope="col">Birthdate</th>
                <th scope="col">Age <span class="cl-th-note">Oct 31</span></th>
                <th scope="col"><?= $unassigned ? 'Grade' : 'Type' ?></th>
                <th scope="col">Guardian contact</th>
            </tr>
        </thead>
        <?php foreach (['MALE' => $males, 'FEMALE' => $females] as $groupLabel => $group): ?>
            <tbody class="cl-group">
                <tr class="cl-group__head"><th scope="rowgroup" colspan="7"><?= $groupLabel ?></th></tr>
                <?php if (!$group): ?>
                    <tr><td></td><td colspan="6" class="cl-none">No <?= strtolower($groupLabel) ?> learners</td></tr>
                <?php endif; ?>
                <?php foreach ($group as $n => $r): ?>
                    <?php $lrn = trim((string) $r['lrn']); $phone = trim((string) $r['guardian_contact']); ?>
                    <tr>
                        <td class="cl-num"><?= $n + 1 ?></td>
                        <td class="cl-num<?= $lrn === '' ? ' cl-missing' : '' ?>"><?= $lrn !== '' ? e($lrn) : '<span class="visually-hidden">No LRN</span>' ?></td>
                        <td class="cl-name"><?= e($formName($r)) ?></td>
                        <td class="cl-num"><?= e($formDate($r['birthdate'])) ?></td>
                        <td class="cl-num"><?= e($ageAsOf((string) $r['birthdate'])) ?></td>
                        <td><?= e($unassigned ? $r['grade_name'] : ucfirst((string) $r['enrollment_type'])) ?></td>
                        <td class="cl-num<?= $phone === '' ? ' cl-missing' : '' ?>"><?= $phone !== '' ? e($phone) : '<span class="visually-hidden">No contact</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="cl-subtotal">
                    <td></td>
                    <th scope="row" colspan="2">Total <?= strtolower($groupLabel) ?></th>
                    <td class="cl-num" colspan="4"><?= count($group) ?></td>
                </tr>
            </tbody>
        <?php endforeach; ?>
        <tfoot>
            <tr class="cl-total">
                <td></td>
                <th scope="row" colspan="2">Combined total</th>
                <td class="cl-num" colspan="4"><?= count($rows) ?></td>
            </tr>
        </tfoot>
    </table>

    <footer class="cl-sign">
        <div>
            <p>Prepared by:</p>
            <p class="cl-sign__line">Class Adviser</p>
        </div>
        <div>
            <p>Noted by:</p>
            <p class="cl-sign__line">School Registrar</p>
        </div>
    </footer>
</article>
<?php endif; ?>
<?php
render_footer();
