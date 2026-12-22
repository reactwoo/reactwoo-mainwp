<?php
/**
 * Monthly report body (P3-08), shared by My Account and the print page.
 *
 * @var array<string,mixed> $rw_report RW_Portal_Reports::view().
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<header class="rw-report-head">
	<p class="rw-maint-kicker"><?php echo esc_html( $rw_report['brand'] ); ?></p>
	<h2><?php echo esc_html( $rw_report['title'] ); ?></h2>
	<p class="rw-maint-site-meta"><?php echo esc_html( $rw_report['period'] ); ?> · Prepared <?php echo esc_html( $rw_report['generated'] ); ?></p>
	<?php if ( '' !== $rw_report['partial'] ) : ?>
		<p class="rw-report-note"><?php echo esc_html( $rw_report['partial'] ); ?></p>
	<?php endif; ?>
</header>
<div class="rw-report-sections">
	<?php foreach ( $rw_report['sections'] as $rw_section ) : ?>
		<section class="rw-report-section">
			<h3><?php echo esc_html( $rw_section['label'] ); ?></h3>
			<p class="rw-report-value"><?php echo esc_html( $rw_section['value'] ); ?></p>
			<?php if ( '' !== $rw_section['detail'] ) : ?>
				<p><?php echo esc_html( $rw_section['detail'] ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $rw_section['items'] ) ) : ?>
				<ul>
					<?php foreach ( $rw_section['items'] as $rw_item ) : ?>
						<li><?php echo esc_html( $rw_item ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( '' !== $rw_section['source'] ) : ?>
				<p class="rw-maint-site-meta rw-report-source"><?php echo esc_html( $rw_section['source'] ); ?></p>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
</div>
<section class="rw-report-section rw-report-next">
	<h3>Next steps</h3>
	<ul>
		<?php foreach ( $rw_report['next_steps'] as $rw_step ) : ?>
			<li><?php echo esc_html( $rw_step ); ?></li>
		<?php endforeach; ?>
	</ul>
</section>
<p class="rw-maint-site-meta">Every figure comes from our own records and shows its source. Anything we did not measure is marked unknown or not measured. <?php echo esc_html( $rw_report['support'] ); ?></p>
