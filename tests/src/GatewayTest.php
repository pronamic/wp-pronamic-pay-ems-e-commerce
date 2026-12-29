<?php

namespace Pronamic\WordPress\Pay\Gateways\EMS\ECommerce;

use Pronamic\WordPress\Money\Money;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use WP_UnitTestCase;

/**
 * Title: EMS e-Commerce gateway test
 * Description:
 * Copyright: 2005-2026 Pronamic
 * Company: Pronamic
 */
class GatewayTest extends WP_UnitTestCase {
	/**
	 * Tear down.
	 */
	public function tear_down() {
		$_POST = [];

		parent::tear_down();
	}

	/**
	 * Get gateway.
	 *
	 * @return Gateway
	 */
	private function get_gateway() {
		$config = new Config();

		$config->storename = '10123456789';
		$config->secret    = 'TopSecret';

		return new Gateway( $config );
	}

	/**
	 * Create payment.
	 *
	 * @param string      $amount      Amount.
	 * @param string|null $txndatetime Transaction date/time.
	 * @return Payment
	 */
	private function create_payment( $amount, $txndatetime = '2026:01:02-03:04:05' ) {
		$payment = new Payment();

		$payment->set_total_amount( new Money( $amount, 'EUR' ) );
		$payment->set_status( PaymentStatus::OPEN );

		if ( null !== $txndatetime ) {
			$payment->set_meta( 'ems_ecommerce_txndatetime', $txndatetime );
		}

		$payment->save();

		return $payment;
	}

	/**
	 * Set response.
	 *
	 * @param array<string, string> $data     Data.
	 * @param string                $hash_key Hash key.
	 */
	private function set_response( $data = [], $hash_key = 'response_hash' ) {
		$data = \array_merge(
			[
				'approval_code' => 'Y:136432:0014750242:PPXP:0348',
				'chargetotal'   => '25.00',
				'currency'      => '978',
				'txndatetime'   => '2026:01:02-03:04:05',
			],
			$data
		);

		$values = [ 'TopSecret', $data['approval_code'], $data['chargetotal'], $data['currency'], $data['txndatetime'], '10123456789' ];

		if ( 'notification_hash' === $hash_key ) {
			$values = [ $data['chargetotal'], 'TopSecret', $data['currency'], $data['txndatetime'], '10123456789', $data['approval_code'] ];
		}

		$data[ $hash_key ] = Client::compute_hash( $values );

		$_POST = $data;
	}

	/**
	 * Test valid responses.
	 */
	public function test_valid_response() {
		$gateway = $this->get_gateway();
		$payment = $this->create_payment( '25.00' );

		$this->set_response();
		$this->assertTrue( $gateway->is_valid_response( $payment ) );

		$this->set_response( [], 'notification_hash' );
		$this->assertTrue( $gateway->is_valid_response( $payment ) );

		$this->set_response( [ 'chargetotal' => '25,00' ] );
		$this->assertTrue( $gateway->is_valid_response( $payment ) );

		$gateway->update_status( $payment );
		$payment->save();

		$this->assertEquals( PaymentStatus::SUCCESS, $payment->get_status() );

		// The notification and the return of the customer have the same approval code.
		$this->assertTrue( $gateway->is_valid_response( $payment ) );
	}

	/**
	 * Test cancelled response.
	 */
	public function test_cancelled_response() {
		$payment = $this->create_payment( '25.00' );

		$this->set_response(
			[
				'approval_code' => 'N:-5993:Cancelled by user',
				'fail_rc'       => '5993',
			]
		);

		$this->get_gateway()->update_status( $payment );

		$this->assertEquals( PaymentStatus::CANCELLED, $payment->get_status() );
	}

	/**
	 * Test responses that do not belong to the payment.
	 */
	public function test_response_does_not_match_payment() {
		$gateway = $this->get_gateway();
		$payment = $this->create_payment( '25.00' );

		$this->assertFalse( $gateway->is_valid_response( $payment ) );

		$responses = [
			[ 'chargetotal' => '1.00' ],
			[ 'currency' => '840' ],
			[ 'txndatetime' => '2026:01:02-03:04:06' ],
		];

		foreach ( $responses as $response ) {
			$this->set_response( $response );

			$this->assertFalse( $gateway->is_valid_response( $payment ) );

			$gateway->update_status( $payment );

			$this->assertEquals( PaymentStatus::OPEN, $payment->get_status() );
		}

		// Invalid hash.
		$this->set_response();

		$_POST['response_hash'] = \str_repeat( '0', 64 );

		$this->assertFalse( $gateway->is_valid_response( $payment ) );
	}

	/**
	 * Test approval code of another payment.
	 */
	public function test_approval_code_of_other_payment() {
		$gateway   = $this->get_gateway();
		$payment_a = $this->create_payment( '25.00' );
		$payment_b = $this->create_payment( '25.00' );

		$this->set_response();

		$gateway->update_status( $payment_a );
		$payment_a->save();

		$this->assertFalse( $gateway->is_valid_response( $payment_b ) );
	}

	/**
	 * Test payment without stored transaction date/time.
	 */
	public function test_payment_without_transaction_datetime() {
		$payment = $this->create_payment( '25.00', null );

		$this->set_response();

		$this->assertTrue( $this->get_gateway()->is_valid_response( $payment ) );
	}

	/**
	 * Test stored transaction date/times.
	 */
	public function test_store_transaction_datetime() {
		$payment = $this->create_payment( '25.00' );

		$fields = $this->get_gateway()->get_output_fields( $payment );

		$payment = \get_pronamic_payment( $payment->get_id() );

		$this->assertEquals(
			'2026:01:02-03:04:05,' . $fields['txndatetime'],
			$payment->get_meta( 'ems_ecommerce_txndatetime' )
		);
	}
}
