<?php

use PHPUnit\Framework\TestCase;

// The recording HTTP client below implements the bundled SDK's interface, which the gateway
// otherwise loads on first use
require_once dirname(__DIR__, 2) . DS . 'vendor' . DS . 'stripe' . DS . 'stripe-php' . DS . 'init.php';

/**
 * Covers reporting the state of an authorization and capturing it, so that an authorization left
 * awaiting capture can be captured for what is still owed or voided
 */
class StripePaymentsAuthorizationTest extends TestCase
{
    /**
     * @var AuthorizationRecordingHttpClient The HTTP client standing in for Stripe
     */
    private $http;

    /**
     * Replaces the Stripe HTTP client, so no request leaves the test
     */
    protected function setUp(): void
    {
        $this->http = new AuthorizationRecordingHttpClient();
        \Stripe\ApiRequestor::setHttpClient($this->http);
    }

    /**
     * Restores the SDK's default HTTP client, so later tests do not inherit the canned one
     */
    protected function tearDown(): void
    {
        \Stripe\ApiRequestor::setHttpClient(null);
    }

    /**
     * @return StripePayments The gateway
     */
    private function gateway()
    {
        $gateway = new StripePayments();
        $gateway->setMeta(['secret_key' => 'sk_test_123']);
        $gateway->setCurrency('USD');
        $gateway->Invoices = new class {
            public function get($invoice_id)
            {
                return (object) ['id' => $invoice_id, 'due' => 30.00];
            }
        };
        $gateway->Session = new class {
            public function write($key, $value)
            {
            }
        };

        return $gateway;
    }

    /**
     * Queues the PaymentIntent, as Stripe returns it when retrieved, and the Charge it authorized
     *
     * @param array $values The PaymentIntent's values
     */
    private function queuePaymentIntent(array $values)
    {
        $this->http->respond('GET', '/v1/payment_intents/pi_123', $this->paymentIntent($values));
        $this->http->respond('GET', '/v1/charges/ch_123', [
            'id' => 'ch_123',
            'object' => 'charge',
            'payment_method_details' => [
                'card' => ['last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030, 'brand' => 'visa']
            ]
        ]);
    }

    /**
     * @param array $values The PaymentIntent's values
     * @return array The PaymentIntent
     */
    private function paymentIntent(array $values)
    {
        return array_merge(
            [
                'id' => 'pi_123',
                'object' => 'payment_intent',
                'capture_method' => 'manual',
                'currency' => 'usd',
                'latest_charge' => 'ch_123',
                'metadata' => ['invoices' => '10=25.00']
            ],
            $values
        );
    }

    public function testGetCcAuthorizationReportsACapturableAuthorization()
    {
        $this->queuePaymentIntent(['status' => 'requires_capture', 'amount_capturable' => 2500]);

        $this->assertSame(
            ['status' => 'capturable', 'amount' => 25.0, 'invoices' => [['invoice_id' => '10', 'amount' => '25.00']]],
            $this->gateway()->getCcAuthorization('pi_123', null)
        );
    }

    /**
     * @dataProvider statusProvider
     */
    public function testGetCcAuthorizationMapsStatus($stripe_status, $status, $amount)
    {
        $this->queuePaymentIntent(['status' => $stripe_status, 'amount_capturable' => 0, 'amount_received' => 2500]);

        $authorization = $this->gateway()->getCcAuthorization('pi_123', null);

        $this->assertSame($status, $authorization['status']);
        $this->assertSame($amount, $authorization['amount']);
    }

    public function statusProvider()
    {
        return [
            ['succeeded', 'captured', 25.0],
            ['canceled', 'canceled', 0.0],
            ['requires_action', 'incomplete', 0.0],
            ['requires_payment_method', 'incomplete', 0.0],
            ['requires_confirmation', 'incomplete', 0.0]
        ];
    }

    public function testGetCcAuthorizationLeavesAProcessingPaymentIntent()
    {
        $this->queuePaymentIntent(['status' => 'processing']);

        $this->assertNull($this->gateway()->getCcAuthorization('pi_123', null));
    }

    /**
     * A PaymentIntent captured by Stripe, such as an India eMandate charge awaiting the client's
     * approval, is not an authorization and must never be voided
     */
    public function testGetCcAuthorizationIgnoresAutomaticCapture()
    {
        $this->queuePaymentIntent(['status' => 'requires_action', 'capture_method' => 'automatic']);

        $this->assertNull($this->gateway()->getCcAuthorization('pi_123', null));
    }

    public function testGetCcAuthorizationReturnsNullOnError()
    {
        $this->http->respond('GET', '/v1/payment_intents/pi_123', [
            'error' => ['type' => 'invalid_request_error', 'message' => 'No such payment_intent']
        ], 404);

        $gateway = $this->gateway();

        $this->assertNull($gateway->getCcAuthorization('pi_123', null));
        $this->assertNotFalse($gateway->errors());
    }

    public function testCaptureStoredCcCapturesLessThanAuthorized()
    {
        $this->queuePaymentIntent(['status' => 'requires_capture', 'amount_capturable' => 2500]);
        $this->http->respond(
            'POST',
            '/v1/payment_intents/pi_123/capture',
            $this->paymentIntent(['status' => 'succeeded'])
        );

        $response = $this->gateway()->captureStoredCc(null, null, 'pi_123', null, 20.00);

        $this->assertEquals(
            ['amount_to_capture' => 2000],
            $this->http->paramsOf('POST', '/v1/payment_intents/pi_123/capture')
        );
        $this->assertSame('approved', $response['status']);
    }

    public function testCaptureStoredCcCapturesTheFullAuthorization()
    {
        $this->queuePaymentIntent(['status' => 'requires_capture', 'amount_capturable' => 2500]);
        $this->http->respond(
            'POST',
            '/v1/payment_intents/pi_123/capture',
            $this->paymentIntent(['status' => 'succeeded'])
        );

        $this->gateway()->captureStoredCc(null, null, 'pi_123', null, 25.00);

        $this->assertEmpty($this->http->paramsOf('POST', '/v1/payment_intents/pi_123/capture'));
    }

    public function testCaptureStoredCcReportsNoOutcomeWhenThePaymentIntentCouldNotBeRetrieved()
    {
        $this->http->respond('GET', '/v1/payment_intents/pi_123', [
            'error' => ['type' => 'api_error', 'message' => 'An unknown error occurred']
        ], 500);

        $gateway = $this->gateway();

        $this->assertNull($gateway->captureStoredCc(null, null, 'pi_123', null, 25.00));
        $this->assertNotFalse($gateway->errors());
        $this->assertFalse($this->http->requested('POST', '/v1/payment_intents/pi_123/capture'));
    }

    /**
     * Stripe refusing the capture is an outcome, and is still reported
     */
    public function testCaptureStoredCcReportsACaptureStripeRefused()
    {
        $this->queuePaymentIntent(['status' => 'requires_capture', 'amount_capturable' => 2500]);
        $this->http->respond('POST', '/v1/payment_intents/pi_123/capture', [
            'error' => [
                'type' => 'invalid_request_error',
                'message' => 'This PaymentIntent could not be captured'
            ]
        ], 400);

        $gateway = $this->gateway();
        $response = $gateway->captureStoredCc(null, null, 'pi_123', null, 25.00);

        $this->assertSame('error', $response['status']);
        $this->assertNotFalse($gateway->errors());
    }

    /**
     * A webhook may have recorded the uncaptured Charge's ID, which must not turn the void into a refund.
     * A Charge ID may also be recorded for an authorization the client never finished approving, which
     * has nothing to refund
     *
     * @dataProvider uncapturedStatusProvider
     */
    public function testVoidTransactionCancelsAnUncapturedAuthorizationWithAChargeId($stripe_status)
    {
        $this->queuePaymentIntent(['status' => $stripe_status]);
        $this->http->respond(
            'POST',
            '/v1/payment_intents/pi_123/cancel',
            $this->paymentIntent(['status' => 'canceled'])
        );

        $response = $this->gateway()->voidTransaction('pi_123', 'ch_123');

        $this->assertTrue($this->http->requested('POST', '/v1/payment_intents/pi_123/cancel'));
        $this->assertFalse($this->http->requested('POST', '/v1/refunds'));
        $this->assertSame('void', $response['status']);
    }

    public function uncapturedStatusProvider()
    {
        return [['requires_capture'], ['requires_action'], ['requires_confirmation'], ['requires_payment_method']];
    }

    public function testVoidTransactionCancelsAnAuthorizationWithoutAChargeId()
    {
        $this->queuePaymentIntent(['status' => 'requires_action']);
        $this->http->respond(
            'POST',
            '/v1/payment_intents/pi_123/cancel',
            $this->paymentIntent(['status' => 'canceled'])
        );

        $response = $this->gateway()->voidTransaction('pi_123', null);

        $this->assertTrue($this->http->requested('POST', '/v1/payment_intents/pi_123/cancel'));
        $this->assertSame('void', $response['status']);
    }

    public function testVoidTransactionRefundsACapturedPayment()
    {
        $this->queuePaymentIntent(['status' => 'succeeded']);
        $this->http->respond('POST', '/v1/refunds', ['id' => 're_123', 'object' => 'refund', 'status' => 'succeeded']);

        $response = $this->gateway()->voidTransaction('pi_123', 'ch_123');

        $this->assertFalse($this->http->requested('POST', '/v1/payment_intents/pi_123/cancel'));
        $this->assertTrue($this->http->requested('POST', '/v1/refunds'));
        $this->assertSame('void', $response['status']);
    }
}

/**
 * An HTTP client that answers Stripe requests from canned responses and records them
 */
class AuthorizationRecordingHttpClient implements \Stripe\HttpClient\ClientInterface
{
    /**
     * @var array The canned response bodies and HTTP statuses, by request method and path
     */
    private $responses = [];

    /**
     * @var array The recorded requests, each with its method, path and parameters
     */
    private $requests = [];

    /**
     * @param string $method The request method
     * @param string $path The request path
     * @param array $body The response body
     * @param int $status The HTTP status
     */
    public function respond($method, $path, array $body, $status = 200)
    {
        $this->responses[strtoupper($method) . ' ' . $path] = [json_encode($body), $status];
    }

    /**
     * @param string $method The request method
     * @param string $path The request path
     * @return bool Whether the path was requested with the method
     */
    public function requested($method, $path)
    {
        return $this->paramsOf($method, $path) !== null;
    }

    /**
     * @param string $method The request method
     * @param string $path The request path
     * @return array|null The parameters of the last request to the path with the method, null if not requested
     */
    public function paramsOf($method, $path)
    {
        $params = null;
        foreach ($this->requests as $request) {
            if ($request['method'] === strtoupper($method) && $request['path'] === $path) {
                $params = $request['params'];
            }
        }

        return $params;
    }

    /**
     * {@inheritdoc}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile)
    {
        $method = strtoupper($method);
        $path = parse_url($absUrl, PHP_URL_PATH);
        $this->requests[] = ['method' => $method, 'path' => $path, 'params' => (array) $params];
        list($body, $status) = $this->responses[$method . ' ' . $path] ?? ['{}', 404];

        return [$body, $status, []];
    }
}
