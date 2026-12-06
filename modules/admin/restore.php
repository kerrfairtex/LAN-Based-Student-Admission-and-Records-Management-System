<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/storage.php';
require_once __DIR__ . '/../../includes/backup.php';

require_registrar();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $name = basename((string) ($_POST['backup_file'] ?? ''));
    $who = (string) ($_SESSION['user']['full_name'] ?? 'Registrar');
    $userId = (int) ($_SESSION['user']['id'] ?? 0);

    if (!preg_match(BACKUP_FILENAME_PATTERN, $name)) {
        flash('danger', 'Invalid backup file name.');
        redirect('/modules/admin/restore.php');
    }

    $sql = storage_download('backups/' . $name);
    if ($sql === null || trim($sql) === '') {
        flash('danger', 'That backup file could not be found or is empty.');
        redirect('/modules/admin/restore.php');
    }

    // Refuse old-format, foreign or modified files BEFORE touching anything.
    $refusal = backup_refusal_reason(db(), $sql);
    if ($refusal !== null) {
        flash('danger', 'Restore refused: ' . $refusal);
        redirect('/modules/admin/restore.php');
    }

    // Safety net: save the current data first, so this restore can be undone
    // by restoring that file.
    try {
        $safety = backup_save(db(), $who . ' (automatic, before restoring ' . $name . ')');
    } catch (Throwable $e) {
        error_log('Pre-restore backup failed: ' . $e->getMessage());
        flash('danger', 'Restore cancelled: the safety backup of the current data could not be saved, so nothing was changed.');
        redirect('/modules/admin/restore.php');
    }
    audit_log('backup', 'database', null, "Exported backup {$safety} (automatic, before restore)");

    try {
        backup_restore(db(), $sql);
    } catch (Throwable $e) {
        // The database error can quote SQL; keep it in the server log only.
        error_log("Restore from {$name} failed: " . $e->getMessage());
        audit_log('restore_failed', 'database', null, "Restore from {$name} failed and was rolled back");
        flash('danger', "Restore from {$name} failed and was rolled back; no data was changed. "
            . 'The backup may be damaged or from a different version of the system. Details are in the server log.');
        redirect('/modules/admin/restore.php');
    }

    // Record the restore. The restored users table may not contain the
    // person who restored, so fall back to a row without a user id.
    $details = "Database restored from {$name} by {$who}; previous data saved as {$safety}";
    $stillExists = db()->prepare('SELECT 1 FROM trac_jhs_sarms.users WHERE id = :id');
    $stillExists->execute(['id' => $userId]);
    if ($stillExists->fetchColumn()) {
        audit_log('restore', 'database', null, $details);
    } else {
        db()->prepare(
            'INSERT INTO trac_jhs_sarms.audit_logs (user_id, action, entity_type, entity_id, details, ip_address)
             VALUES (NULL, :action, :entity_type, NULL, :details, :ip)'
        )->execute(['action' => 'restore', 'entity_type' => 'database', 'details' => $details, 'ip' => client_ip()]);
    }

    flash('success', "Database restored from {$name}. The data from just before the restore was saved as {$safety}; restore that file to undo.");
    redirect('/modules/admin/restore.php');
}

$backups = backup_list(db());

render_header('Database Restore', 'backup');
?>
<div class="row g-3">
    <div class="col-lg-8">
        <div class="panel-card glass-panel">
            <h3>Available Backups</h3>
            <p class="text-muted small">Restoring replaces <strong>all current records</strong> with the contents of the selected backup.
                A safety backup of the current data is saved first, so a restore can be undone.</p>

            <?php if (!$backups): ?>
                <div class="text-muted py-4 text-center">
                    <i class="bi bi-inbox display-6 d-block mb-2"></i>
                    No backups yet. Create one first under <a href="<?= e(url('/modules/admin/backup.php')) ?>">Database Backup</a>.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead>
                            <tr><th>File</th><th>Created</th><th>Size</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($backups as $b): ?>
                                <tr>
                                    <td><i class="bi bi-file-earmark-zip me-1" aria-hidden="true"></i><?= e($b['name']) ?></td>
                                    <td class="text-nowrap"><?= e(backup_time_from_name($b['name'])) ?></td>
                                    <td class="text-nowrap"><?= $b['size'] === null ? '—' : e(number_format($b['size'] / 1024, 1)) . ' KB' ?></td>
                                    <td>
                                        <?php if ($b['restorable']): ?>
                                            <form method="post"
                                                  onsubmit="return confirm(<?= e(json_encode('Replace ALL current records with the backup from ' . backup_time_from_name($b['name']) . '? A safety backup of the current data is saved first.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>);">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="backup_file" value="<?= e($b['name']) ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">
                                                    <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Restore
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="small text-muted"><?= e($b['note']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="panel-card glass-panel">
            <h3>Restore Guidance</h3>
            <ul class="text-muted small mb-0">
                <li class="mb-2">A restore replaces all records (learners, admissions, enrollments, grades, users, settings, audit log) with the backup's. Records created <strong>after</strong> the backup are removed.</li>
                <li class="mb-2">Before restoring, the current data is saved automatically as a new backup. To undo a restore, restore that file.</li>
                <li class="mb-2">The restore is all-or-nothing: if anything goes wrong, no data is changed.</li>
                <li class="mb-2">Everyone stays signed in; if your account is not in the backup, you will be signed out.</li>
                <li>Restores are recorded in the audit log.</li>
            </ul>
        </div>
    </div>
</div>
<?php
render_footer();
