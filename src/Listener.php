<?php

namespace Pronamic\WordPress\Pay\Gateways\EMS\ECommerce;

use Pronamic\WordPress\Pay\Plugin;

/**
 * Title: EMS e-Commerce listener
 * Description:
 * Copyright: 2005-2024 Pronamic
 * Company: Pronamic
 *
 * @author Reüel van der Steege
 * @version 2.0.0
 * @since 1.0.0
 */
class Listener {
	/**
	 * Listen.
	 *
	 * @return void
	 */
	public static function listen() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! \array_key_exists( 'ems_notify_payment_id', $_POST ) || ! \is_string( $_POST['ems_notify_payment_id'] ) ) {
			return;
		}

		$payment_id = \sanitize_text_field( \wp_unslash( $_POST['ems_notify_payment_id'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$payment = get_pronamic_payment( $payment_id );

		if ( null === $payment ) {
			return;
		}

		$gateway = $payment->get_gateway();

		if ( ! $gateway instanceof Gateway ) {
			return;
		}

		if ( ! $gateway->is_valid_response( $payment ) ) {
			return;
		}

		// Add note.
		$note = sprintf(
			/* translators: %s: payment provider name */
			__( 'Webhook requested by %s.', 'pronamic_ideal' ),
			__( 'EMS', 'pronamic_ideal' )
		);

		try {
			$payment->add_note( $note );
		} catch ( \Exception $e ) {
			// Nothing to do.
		}

		// Log webhook request.
		do_action( 'pronamic_pay_webhook_log_payment', $payment );

		// Update payment.
		Plugin::update_payment( $payment );
	}
}
