<?php

declare(strict_types=1);

/**
 * TRAC JHS public landing page.
 *
 * The HTML markup is the single source of truth — it lives in templates/landing.html.
 * index.php loads the template, performs two surgical modifications, and renders it.
 *
 * Surgical modifications (must be the ONLY deviations from templates/landing.html,
 * besides the one-shot flash banner):
 *   1. <a class="btn-portal" href="#staff">            → href="/auth/login.php"
 *   2. <a href="#staff" id="staff">                    → href="/auth/login.php"
 *
 * The public admission inquiry form was removed on 2026-12-16; existing rows in
 * the inquiries table are kept.
 *
 * To update the design: edit templates/landing.html, regenerate this PHP by re-applying
 * the surgical rules in build_landing.sh.
 */

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/auth.php';

if (is_logged_in()) {
    redirect('/dashboard.php');
}

$templatePath = __DIR__ . '/templates/landing.html';
$html = file_get_contents($templatePath);

if ($html === false) {
    http_response_code(500);
    echo 'Landing template missing.';
    exit;
}

/* Surface a top-of-page banner for one-shot flash messages that arrived via
   a redirect into the landing page (e.g. auth/logout.php → /). The flash is
   read here so get_flash() doesn't accidentally consume it for some other
   consumer. get_flash() also unsets the session entry, so the banner only
   shows once. The banner sits between </header> and <main id="top"> in the
   landing template; we splice it in via a unique marker in the template. */
$bannerHtml = '';
$sessionFlash = get_flash();
if ($sessionFlash && in_array($sessionFlash['type'], ['success', 'danger', 'info'], true)) {
    $type     = $sessionFlash['type'];
    $message  = e($sessionFlash['message']);
    $iconCls  = $type === 'success' ? 'bi-check-circle-fill'
              : ($type === 'danger'  ? 'bi-exclamation-triangle-fill'
              :                        'bi-info-circle-fill');
    $bannerHtml = <<<HTML
<div class="page-banner" role="status" data-page-banner>
  <div class="wrap">
    <i class="bi {$iconCls}" aria-hidden="true"></i>
    <span>{$message}</span>
    <button type="button" aria-label="Dismiss" data-page-banner-close>&times;</button>
  </div>
</div>

HTML;
}
$html = str_replace("</header>\n\n<main id=\"top\">", "</header>\n\n{$bannerHtml}<main id=\"top\">", $html);

/* Surgical modification 1+2: repoint staff-sign-in links. */
$html = str_replace(
    '<a class="btn-portal" href="#staff">Staff Sign In</a>',
    '<a class="btn-portal" href="/auth/login.php">Staff Sign In</a>',
    $html
);
$html = str_replace(
    '<a href="#staff" id="staff" style="color:var(--gold-400);">Staff sign in →</a>',
    '<a href="/auth/login.php" id="staff" style="color:var(--gold-400);">Staff sign in →</a>',
    $html
);

echo $html;