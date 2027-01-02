<?php
/**
 * Dormant: reconnecting a website to its new customer's account.
 *
 * @var array<string,mixed> $rw_reconnect RW_Site_Reconnect::view().
 * @var array<string,mixed> $rw_view      Account view.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$rw_support = ! empty( $rw_view['support_mailto'] ) ? (string) $rw_view['support_mailto'] : '';
?>
<section class="rw-maint-reconnect" id="rw-maint-reconnect" data-reconnect-state="<?php echo esc_attr( $rw_reconnect['state'] ); ?>" aria-labelledby="rw-maint-reconnect-title">
	<div role="status">
		<p class="rw-maint-pill rw-maint-pill--<?php echo esc_attr( $rw_reconnect['tone'] ); ?>"><?php echo esc_html( $rw_reconnect['label'] ); ?></p>
		<h2 id="rw-maint-reconnect-title"><?php echo esc_html( $rw_reconnect['title'] ); ?></h2>
		<p class="rw-maint-reconnect-text"><?php echo esc_html( $rw_reconnect['text'] ); ?></p>
		<?php if ( '' !== $rw_reconnect['problem'] ) : ?>
			<p class="rw-maint-reconnect-problem"><strong>Last attempt:</strong> <?php echo esc_html( $rw_reconnect['problem'] ); ?></p>
		<?php endif; ?>
	</div>

	<?php if ( 'confirm' === $rw_reconnect['state'] ) : ?>
		<ol class="rw-maint-reconnect-steps">
			<li>Sign in to <?php echo esc_html( $rw_reconnect['host'] ); ?> as an administrator.</li>
			<li>Approve ReactWoo in WordPress.</li>
			<li>We check the connection and bring you back here.</li>
		</ol>
	<?php endif; ?>

	<?php if ( $rw_reconnect['whole_page'] ) : ?>
		<dl class="rw-maint-reconnect-facts">
			<?php if ( '' !== $rw_reconnect['account'] ) : ?>
				<div><dt>Your account</dt><dd><?php echo esc_html( $rw_reconnect['account'] ); ?></dd></div>
			<?php endif; ?>
			<?php if ( '' !== $rw_reconnect['running'] ) : ?>
				<div><dt>Still running</dt><dd><?php echo esc_html( $rw_reconnect['running'] ); ?></dd></div>
			<?php endif; ?>
			<?php if ( '' !== $rw_reconnect['paused'] ) : ?>
				<div><dt>Paused</dt><dd><?php echo esc_html( $rw_reconnect['paused'] ); ?></dd></div>
			<?php endif; ?>
		</dl>

		<div class="rw-maint-actions">
			<?php if ( '' !== $rw_reconnect['confirm_url'] && '' !== $rw_reconnect['button'] ) : ?>
				<a class="rw-maint-button" href="<?php echo esc_url( $rw_reconnect['confirm_url'] ); ?>"><?php echo esc_html( $rw_reconnect['button'] ); ?></a>
			<?php elseif ( '' !== $rw_reconnect['button'] ) : ?>
				<form method="post" action="<?php echo esc_url( $rw_reconnect['back_url'] ); ?>">
					<?php RW_Portal_Account::action_fields(); ?>
					<input type="hidden" name="rw_portal_action" value="<?php echo esc_attr( RW_Site_Reconnect::ACTION ); ?>" />
					<input type="hidden" name="site_id" value="<?php echo esc_attr( (string) $rw_reconnect['old_site_id'] ); ?>" />
					<button type="submit" class="rw-maint-button"><?php echo esc_html( $rw_reconnect['button'] ); ?></button>
				</form>
			<?php elseif ( 'unknown' === $rw_reconnect['state'] ) : ?>
				<a class="rw-maint-button" href="<?php echo esc_url( $rw_reconnect['back_url'] ); ?>">Try again</a>
			<?php endif; ?>
			<?php if ( 'confirm' === $rw_reconnect['state'] ) : ?>
				<a class="rw-maint-button-secondary" href="<?php echo esc_url( $rw_reconnect['back_url'] ); ?>">Not now</a>
			<?php elseif ( '' !== $rw_support ) : ?>
				<a class="<?php echo 'held' === $rw_reconnect['state'] ? 'rw-maint-button' : 'rw-maint-button-secondary'; ?>" href="<?php echo esc_url( $rw_support ); ?>">Contact support</a>
			<?php endif; ?>
		</div>
		<?php if ( in_array( $rw_reconnect['state'], array( 'confirm', 'pending' ), true ) ) : ?>
			<p class="rw-maint-helper">ReactWoo never asks for your WordPress password.</p>
		<?php endif; ?>
	<?php endif; ?>
</section>
