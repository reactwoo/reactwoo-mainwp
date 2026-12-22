<?php
/**
 * Monthly report in My Account (P3-08).
 *
 * @var array<string,mixed> $rw_report RW_Portal_Reports::view().
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="rw-maint-report" id="rw-maint-report" aria-label="<?php echo esc_attr( $rw_report['title'] ); ?>">
	<?php include __DIR__ . '/report-body.php'; ?>
	<p><a href="<?php echo esc_url( add_query_arg( array( 'rw_report_print' => '1' ) ) ); ?>" target="_blank" rel="noopener">Print or save as PDF</a></p>
</section>
