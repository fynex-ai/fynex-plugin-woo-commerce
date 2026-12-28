<?php

final class CheckoutTest extends Fynex_Test_Case {
	public function test_checkout_request_matches_the_fynex_contract(): void {
		$order      = $this->create_order( '12.50' );
		$payment_id = $this->start_checkout( $order );

		$this->assertMatchesRegularExpression( '/^wc-[0-9a-f]{8}-' . $order->get_id() . '-1$/', $payment_id );
		$request = $this->requests_to( 'POST', '/checkout' )[0];
		$this->assertSame( $payment_id, $request['body']['externalOrderRef'] );
		$this->assertSame( 12.5, $request['body']['amount'] );
		$this->assertSame( 'GBP', $request['body']['currencyCode'] );
		$this->assertSame( 'GB', $request['body']['countryCode'] );
		$this->assertSame( $order->get_checkout_order_received_url(), $request['body']['returnUrls']['success'] );
		$this->assertStringContainsString( 'pay_for_order=true', $request['body']['returnUrls']['failure'] );
		$this->assertStringContainsString( Fynex_WC_Payment_Check::FAILURE_RETURN_ARG . '=1', $request['body']['returnUrls']['failure'] );
		$this->assertTrue( wp_is_uuid( $request['headers']['Idempotency-Key'], 4 ) );
		$this->assertSame( 'Bearer ' . self::TOKEN, $request['headers']['Authorization'] );
	}

	private function create_order_with_address(): WC_Order {
		$order = $this->create_order();
		$order->set_billing_address_1( ' 1 High Street ' );
		$order->set_billing_address_2( 'Flat 2' );
		$order->set_billing_city( 'London' );
		$order->set_billing_postcode( 'SW1A 1AA' );
		$order->set_billing_first_name( 'Ada' );
		$order->set_billing_email( 'ada@example.org' );
		$order->set_billing_phone( '+442071234567' );
		$order->save();
		return $order;
	}

	public function test_complete_billing_address_is_sent_without_other_personal_data(): void {
		$this->start_checkout( $this->create_order_with_address() );

		$this->assertSame(
			array(
				'billingAddress' => array(
					'country'    => 'GB',
					'line1'      => '1 High Street',
					'line2'      => 'Flat 2',
					'city'       => 'London',
					'postalCode' => 'SW1A 1AA',
				),
			),
			$this->requests_to( 'POST', '/checkout' )[0]['body']['customer']
		);

		$order = $this->create_order_with_address();
		$order->set_billing_country( 'US' );
		$order->set_billing_state( 'NY' );
		$order->save();
		$this->start_checkout( $order );

		$this->assertSame( 'NY', $this->requests_to( 'POST', '/checkout' )[1]['body']['customer']['billingAddress']['state'] );
	}

	/**
	 * @testWith ["country"]
	 *           ["address_1"]
	 *           ["city"]
	 *           ["postcode"]
	 */
	public function test_incomplete_billing_address_is_not_sent( string $missing ): void {
		$order = $this->create_order_with_address();
		$order->{'set_billing_' . $missing}( ' ' );
		$order->save();

		$this->start_checkout( $order );

		$body = $this->requests_to( 'POST', '/checkout' )[0]['body'];
		$this->assertArrayNotHasKey( 'customer', $body );
		$this->assertMatchesRegularExpression( '/^[A-Z]{2}$/', $body['countryCode'] );
	}

	public function test_refused_address_is_dropped_and_the_checkout_continues(): void {
		$this->respond( 'POST', '/checkout', 422, array( 'error' => 'customer.billingAddress.state must be a valid 2-letter US state code (for example NY)' ) );

		$this->start_checkout( $this->create_order_with_address() );

		$requests = $this->requests_to( 'POST', '/checkout' );
		$this->assertCount( 2, $requests );
		$this->assertSame( $requests[0]['headers']['Idempotency-Key'], $requests[1]['headers']['Idempotency-Key'] );
		$expected = $requests[0]['body'];
		unset( $expected['customer'] );
		$this->assertSame( $expected, $requests[1]['body'] );
	}

	/**
	 * @testWith [422, 2]
	 *           [400, 1]
	 *           [409, 1]
	 *           [500, 1]
	 */
	public function test_failed_checkout_with_an_address_is_repeated_only_after_422( int $status, int $expected_requests ): void {
		$this->respond( 'POST', '/checkout', $status, array( 'error' => 'refused' ) );
		$order = $this->create_order_with_address();

		$result = $this->gateway()->process_payment( $order->get_id() );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertCount( $expected_requests, $this->requests_to( 'POST', '/checkout' ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'refused', $notes[0]->content );
	}

	public function test_redirect_keeps_the_cart_for_a_customer_who_comes_back(): void {
		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->initialize_cart();
		$product = $this->create_product();
		WC()->cart->add_to_cart( $product->get_id() );

		$this->start_checkout( $this->create_order() );

		$this->assertFalse( WC()->cart->is_empty() );
	}

	public function test_pay_for_order_without_a_cart_does_not_fatal(): void {
		$cart     = WC()->cart;
		WC()->cart = null;
		try {
			$payment_id = $this->start_checkout( $this->create_order() );
		} finally {
			WC()->cart = $cart;
		}
		$this->assertNotSame( '', $payment_id );
	}

	public function test_misconfigured_gateway_refuses_the_payment_without_calling_fynex(): void {
		delete_option( 'fynex_woo_webhook_secret' );

		$result = $this->gateway()->process_payment( $this->create_order()->get_id() );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( array(), $this->api_requests );
	}

	public function test_fynex_error_keeps_the_order_unpaid_and_reports_it(): void {
		$this->respond( 'POST', '/checkout', 422, array( 'error' => 'currency not enabled' ) );
		$order = $this->create_order();

		$result = $this->gateway()->process_payment( $order->get_id() );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
		$this->assertCount( 1, $this->requests_to( 'POST', '/checkout' ) );
	}

	public function test_fynex_reason_for_a_failed_checkout_goes_into_a_private_order_note(): void {
		$this->respond( 'POST', '/checkout', 400, array( 'error' => 'returnUrls.success host "shop.example.org" is not in the seller\'s allowed return hosts' ) );
		$order = $this->create_order();

		$this->gateway()->process_payment( $order->get_id() );

		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$this->assertStringContainsString( 'allowed return hosts', $notes[0]->content );
		$this->assertFalse( $notes[0]->customer_note );
	}

	public function test_successful_redirect_schedules_a_status_check(): void {
		$order      = $this->create_order();
		$payment_id = $this->start_checkout( $order );

		$this->assertTrue( as_has_scheduled_action( 'fynex_woo_check_payment', array( $order->get_id(), $payment_id ), 'fynex-for-woocommerce' ) );
	}

	public function test_a_changed_checkout_request_opens_a_new_attempt(): void {
		$order = $this->create_order();
		$first = $this->start_checkout( $order );
		$order = wc_get_order( $order->get_id() );
		$order->set_billing_country( 'DE' );
		$order->save();

		$second = $this->start_checkout( $order );

		$this->assertNotSame( $first, $second );
		$this->assertSame( 'DE', $this->requests_to( 'POST', '/checkout' )[1]['body']['countryCode'] );
	}

	public function test_demo_key_leaves_a_demo_note(): void {
		$order = $this->create_order();

		$this->start_checkout( $order );

		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertContains( 'Awaiting Fynex payment (demo key, no real money).', $notes );
	}

	public function test_retry_within_the_session_reuses_the_attempt(): void {
		$order  = $this->create_order();
		$first  = $this->start_checkout( $order );
		$second = $this->start_checkout( $order );
		$this->assertSame( $first, $second );

		$this->expire_current_attempt( $order );
		$third = $this->start_checkout( $order );
		$this->assertStringEndsWith( '-2', $third );
	}
}
