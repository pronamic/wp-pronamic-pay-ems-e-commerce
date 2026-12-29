<?php

namespace Pronamic\WordPress\Pay\Gateways\EMS\ECommerce;

use Pronamic\WordPress\Pay\Core\Gateway as Core_Gateway;
use Pronamic\WordPress\Pay\Core\PaymentMethod;
use Pronamic\WordPress\Pay\Core\PaymentMethods as Core_PaymentMethods;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use Pronamic\WordPress\Pay\Payments\Payment;

/**
 * Title: EMS e-Commerce
 * Description:
 * Copyright: 2005-2024 Pronamic
 * Company: Pronamic
 *
 * @author Reüel van der Steege
 * @version 3.0.1
 * @since 1.0.0
 */
class Gateway extends Core_Gateway {
	/**
	 * Client.
	 *
	 * @var Client
	 */
	protected $client;

	/**
	 * Config.
	 *
	 * @var Config
	 */
	protected $config;

	/**
	 * Constructs and initializes an EMS e-Commerce gateway
	 *
	 * @param Config $config Config.
	 * @return void
	 */
	public function __construct( Config $config ) {
		parent::__construct();

		$this->config = $config;

		$this->set_method( self::METHOD_HTML_FORM );

		// Client.
		$this->client = new Client();

		$this->client->set_action_url( $config->get_action_url() );
		$this->client->set_storename( (string) $config->storename );
		$this->client->set_secret( (string) $config->secret );

		// Methods.
		$this->register_payment_method( new PaymentMethod( Core_PaymentMethods::BANCONTACT ) );
		$this->register_payment_method( new PaymentMethod( Core_PaymentMethods::IDEAL ) );
		$this->register_payment_method( new PaymentMethod( Core_PaymentMethods::PAYPAL ) );
		$this->register_payment_method( new PaymentMethod( Core_PaymentMethods::SOFORT ) );
	}

	/**
	 * Start
	 *
	 * @param Payment $payment Payment.
	 * @return void
	 *
	 * @see Core_Gateway::start()
	 */
	public function start( Payment $payment ) {
		$payment->set_action_url( $this->client->get_action_url() );

		// Always store a date/time, so payments without were started before it was stored.
		$this->add_transaction_datetime( $payment );
	}

	/**
	 * Get the output HTML
	 *
	 * @param Payment $payment Payment.
	 * @return array<string, string>
	 *
	 * @since   1.0.0
	 * @version 2.0.4
	 */
	public function get_output_fields( Payment $payment ) {
		$this->client->set_payment_id( (string) $payment->get_id() );
		$this->client->set_currency_numeric_code( (string) $payment->get_total_amount()->get_currency()->get_numeric_code() );
		$this->client->set_return_url( home_url( '/' ) );
		$this->client->set_notification_url( home_url( '/' ) );
		$this->client->set_amount( $payment->get_total_amount() );

		$issuer_id = $payment->get_meta( 'issuer' );

		if ( \is_string( $issuer_id ) ) {
			$this->client->set_issuer_id( $issuer_id );
		}

		/**
		 * We set the checkout option to `combinedpage` for iDEAL 2.0 transactions:
		 *
		 * "For a standard hosted payment page integration, you should use the checkout option `combinedpage`
		 * that consolidates the payment method choice and the typical next step in a single page."
		 *
		 * @link https://www.emspay.com/nl/en/support/implementation-guide-ideal-ipg
		 * @link https://github.com/pronamic/wp-pronamic-pay-ems-e-commerce/issues/4
		 */
		$this->client->set_checkout_option( 'combinedpage' );

		// Order ID.
		$order_id = $payment->format_string( (string) $this->config->order_id );

		if ( '' === $order_id ) {
			$order_id = (string) $payment->get_id();
		}

		$this->client->set_order_id( $order_id );

		// Language.
		$customer = $payment->get_customer();

		if ( null !== $customer ) {
			$locale = $customer->get_locale();

			if ( null !== $locale ) {
				$this->client->set_language( $locale );
			}
		}

		// Payment method.
		$payment_method = PaymentMethods::transform( $payment->get_payment_method() );

		if ( null === $payment_method && '' !== $payment->get_payment_method() ) {
			// Leap of faith if the WordPress payment method could not transform to a EMS method?
			$payment_method = $payment->get_payment_method();
		}

		if ( null !== $payment_method ) {
			$this->client->set_payment_method( $payment_method );
		}

		$this->add_transaction_datetime( $payment );

		$payment->save();

		return $this->client->get_fields();
	}

	/**
	 * Add the transaction date/time of the request to the payment.
	 *
	 * Every time the payment form is displayed a new date/time is sent, the
	 * customer can complete the payment with each of these forms.
	 *
	 * @param Payment $payment Payment.
	 * @return void
	 */
	private function add_transaction_datetime( Payment $payment ) {
		$values = $this->get_transaction_datetimes( $payment );

		$values[] = $this->client->get_transaction_datetime()->format( 'Y:m:d-H:i:s' );

		$payment->set_meta( 'ems_ecommerce_txndatetime', \implode( ',', \array_unique( $values ) ) );
	}

	/**
	 * Get the transaction date/times that were sent for the payment.
	 *
	 * @param Payment $payment Payment.
	 * @return string[]
	 */
	private function get_transaction_datetimes( Payment $payment ) {
		$value = $payment->get_meta( 'ems_ecommerce_txndatetime' );

		return \is_string( $value ) ? \array_filter( \explode( ',', $value ) ) : [];
	}

	/**
	 * Get posted value.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function get_post_value( $key ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The response is validated with a hash.
		if ( ! \array_key_exists( $key, $_POST ) || ! \is_string( $_POST[ $key ] ) ) {
			return '';
		}

		return \sanitize_text_field( \wp_unslash( $_POST[ $key ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Check if the posted response is valid for the specified payment.
	 *
	 * @param Payment $payment Payment.
	 * @return bool
	 */
	public function is_valid_response( Payment $payment ) {
		$approval_code = $this->get_post_value( 'approval_code' );
		$charge_total  = $this->get_post_value( 'chargetotal' );
		$currency      = $this->get_post_value( 'currency' );
		$txndatetime   = $this->get_post_value( 'txndatetime' );

		if ( '' === $approval_code ) {
			return false;
		}

		// Hash.
		$input_hash  = $this->get_post_value( 'response_hash' );
		$hash_values = [
			$this->client->get_secret(),
			$approval_code,
			$charge_total,
			$currency,
			$txndatetime,
			$this->client->get_storename(),
		];

		if ( '' !== $this->get_post_value( 'notification_hash' ) ) {
			$input_hash  = $this->get_post_value( 'notification_hash' );
			$hash_values = [
				$charge_total,
				$this->client->get_secret(),
				$currency,
				$txndatetime,
				$this->client->get_storename(),
				$approval_code,
			];
		}

		if ( ! \hash_equals( Client::compute_hash( $hash_values ), \strtolower( $input_hash ) ) ) {
			return false;
		}

		// Amount, EMS supports a dot or comma as decimal separator.
		$total_amount = $payment->get_total_amount();

		$charge_total = \str_replace( ',', '.', $charge_total );

		if ( ! \is_numeric( $charge_total ) || \number_format( (float) $charge_total, 2, '.', '' ) !== $total_amount->number_format( 2, '.', '' ) ) {
			return false;
		}

		if ( (int) $currency !== (int) $total_amount->get_currency()->get_numeric_code() ) {
			return false;
		}

		/**
		 * Transaction date/time, not available for payments that were started
		 * before the date/time was stored.
		 */
		$datetimes = $this->get_transaction_datetimes( $payment );

		if ( [] !== $datetimes && ! \in_array( $txndatetime, $datetimes, true ) ) {
			return false;
		}

		return ! $this->is_approval_code_used( $payment, $approval_code );
	}

	/**
	 * Check if a successful approval code is already used for another payment.
	 *
	 * The approval code of a successful transaction contains the unique
	 * reference number of the transaction.
	 *
	 * @param Payment $payment       Payment.
	 * @param string  $approval_code Approval code.
	 * @return bool
	 */
	private function is_approval_code_used( Payment $payment, $approval_code ) {
		if ( 'Y' !== \substr( $approval_code, 0, 1 ) ) {
			return false;
		}

		$post_ids = \get_posts(
			[
				'fields'      => 'ids',
				'meta_key'    => '_pronamic_payment_ems_ecommerce_approval_code', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => $approval_code, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'numberposts' => 2,
				'post_status' => 'any',
				'post_type'   => 'pronamic_payment',
			]
		);

		return [] !== \array_diff( $post_ids, [ (int) $payment->get_id() ] );
	}

	/**
	 * Update status of the specified payment
	 *
	 * @param Payment $payment Payment.
	 * @return void
	 */
	public function update_status( Payment $payment ) {
		if ( ! $this->is_valid_response( $payment ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$approval_code = $this->get_post_value( 'approval_code' );

		$response_code = substr( $approval_code, 0, 1 );

		switch ( $response_code ) {
			case 'Y':
				$status = PaymentStatus::SUCCESS;

				break;
			case 'N':
				$status = PaymentStatus::FAILURE;

				$fail_code = \array_key_exists( 'fail_rc', $_POST ) ? filter_var( $_POST['fail_rc'], \FILTER_SANITIZE_NUMBER_INT ) : '';

				if ( '5993' === $fail_code ) {
					$status = PaymentStatus::CANCELLED;
				}

				break;
			default:
				$status = PaymentStatus::OPEN;

				break;
		}

		$payment->set_status( $status );

		// Stored as post meta, so payments can be found by the approval code of a successful transaction.
		if ( PaymentStatus::SUCCESS === $status ) {
			\update_post_meta( (int) $payment->get_id(), '_pronamic_payment_ems_ecommerce_approval_code', \wp_slash( $approval_code ) );
		}

		// Transaction ID.
		if ( array_key_exists( 'endpointTransactionId', $_POST ) ) {
			$transaction_id = $this->get_post_value( 'endpointTransactionId' );

			$payment->set_transaction_id( $transaction_id );
		}

		// Add payment note.
		$labels = [
			'approval_code'           => __( 'Approval code', 'pronamic_ideal' ),
			'oid'                     => __( 'Order ID', 'pronamic_ideal' ),
			'refnumber'               => _x( 'Reference number', 'creditcard', 'pronamic_ideal' ),
			'status'                  => __( 'Status', 'pronamic_ideal' ),
			'txndate_processed'       => __( 'Time of transaction processing', 'pronamic_ideal' ),
			'tdate'                   => __( 'Identification for transaction', 'pronamic_ideal' ),
			'fail_reason'             => __( 'Fail reason', 'pronamic_ideal' ),
			'response_hash'           => __( 'Response hash', 'pronamic_ideal' ),
			'processor_response_code' => __( 'Processor response code', 'pronamic_ideal' ),
			'fail_rc'                 => __( 'Fail code', 'pronamic_ideal' ),
			'terminal_id'             => __( 'Terminal ID', 'pronamic_ideal' ),
			'ccbin'                   => __( 'Creditcard issuing bank', 'pronamic_ideal' ),
			'cccountry'               => __( 'Creditcard country', 'pronamic_ideal' ),
			'ccbrand'                 => __( 'Creditcard brand', 'pronamic_ideal' ),
		];

		$note = sprintf(
			'<p>%s</p>',
			\__( 'EMS e-Commerce transaction data in response message:', 'pronamic_ideal' )
		);

		$note .= '<dl>';

		foreach ( $labels as $key => $label ) {
			if ( ! \array_key_exists( $key, $_POST ) ) {
				continue;
			}

			$note .= sprintf(
				'<dt>%s</dt><dd>%s</dd>',
				\esc_html( $label ),
				\esc_html( $this->get_post_value( $key ) )
			);
		}

		$note .= '</dl>';

		$payment->add_note( $note );

		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}
