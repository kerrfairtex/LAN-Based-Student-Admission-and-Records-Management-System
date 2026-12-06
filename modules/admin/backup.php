<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/storage.php';
require_once __DIR__ . '/../../includes/backup.php';

require_registrar();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    // Logical dump (data only; the schema is version-controlled), saved to
    // backup storage: Supabase Storage in production, STORAGE_DIR locally.
    // Format and restore rules: includes/backup.php.
    try {
        $filename = backup_save(db(), (string) ($_SESSION['user']['full_name'] ?? 'Registrar'));
    } catch (Throwable $e) {
        error_log('Backup failed: ' . $e->getMessage());
        flash('danger', 'Database backup failed to save to storage.');
        redirect('/modules/admin/backup.php');
    }
    audit_log('backup', 'database', null, "Exported backup {$filename}");
    flash('success', "Database backup created: {$filename}");
    redirect('/modules/admin/backup.php');
}

$existingBackups = backup_list(db());

render_header('Database Backup', 'backup');
?>
<div class="panel-card glass-panel mb-3">
    <h3>Registrar Backup Authority</h3>
    <p class="text-muted mb-0">
        The School Registrar may perform periodic manual backups by exporting the database.
        Backups contain all records (not the table layout, which is part of the software).
        Download each backup and keep a copy on a separate device to protect against
        hardware failure.
    </p>
</div>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="panel-card glass-panel">
            <h3>Create New Backup</h3>
            <p class="text-muted">Saves a copy of all records on the server. Use <strong>Download</strong> to keep a copy on your computer.</p>
            <form method="post">
        <?= csrf_field() ?>
                <button type="submit" class="btn btn-primary"><i class="bi bi-download"></i> Export Database</button>
            </form>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="table-card glass-panel">
            <h3>Available Backups</h3>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Filename</th>
                            <th>Created</th>
                            <th>Size</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$existingBackups): ?>
                            <tr><td colspan="4" class="text-muted">No backups created yet.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($existingBackups as $b): ?>
                            <tr>
                                <td><?= e($b['name']) ?></td>
                                <td class="text-nowrap"><?= e(backup_time_from_name($b['name'])) ?></td>
                                <td class="text-nowrap"><?= $b['size'] === null ? '—' : e(number_format($b['size'] / 1024, 1)) . ' KB' ?></td>
                                <td><a class="btn btn-sm btn-outline-light" href="<?= e(url('/modules/admin/download_backup.php?file=' . rawurlencode($b['name']))) ?>">Download</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
        </div>
    </div>
</div>
<?php
render_footer();