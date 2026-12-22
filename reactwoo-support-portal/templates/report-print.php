<?php
/**
 * Monthly report, print page (P3-08): a standalone page that prints and
 * saves as PDF from the browser.
 *
 * @var array<string,mixed> $rw_report RW_Portal_Reports::view().
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!DOCTYPE html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $rw_report['title'] ); ?></title>
<style>
	body { font: 15px/1.5 -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #1d1d1f; max-width: 760px; margin: 32px auto; padding: 0 24px; }
	h2 { font-size: 26px; margin: 4px 0; }
	h3 { font-size: 17px; margin: 0 0 4px; }
	.rw-maint-kicker { font-weight: 600; margin: 0; }
	.rw-maint-site-meta { color: #555; font-size: 13px; }
	.rw-report-note { background: #fff6e0; padding: 8px 12px; border-radius: 6px; }
	.rw-report-section { border-top: 1px solid #ddd; padding: 14px 0; break-inside: avoid; }
	.rw-report-value { font-size: 20px; font-weight: 600; margin: 0 0 4px; }
	ul { margin: 6px 0; padding-left: 18px; }
	.rw-print-button { margin: 16px 0; }
	@media print { .rw-print-button { display: none; } body { margin: 0; } }
</style>
</head>
<body>
<p class="rw-print-button"><button type="button" onclick="window.print()">Print or save as PDF</button></p>
<?php include __DIR__ . '/partials/report-body.php'; ?>
</body>
</html>
