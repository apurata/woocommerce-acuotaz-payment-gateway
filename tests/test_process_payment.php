<?php
/**
 * End-to-end checks of process_payment() against a local Apurata webserver.
 *
 * Needs the local WordPress of docker-compose.yml, the plugin configured with a local
 * test store (client_id + Secret Token) and the Apurata webserver on the host at :9000.
 *
 *   docker compose exec -T wpcli wp eval-file - < tests/test_process_payment.php
 *
 * Not shipped: create_release.sh only packs includes/ and src/.
 */

// wp-cli loads plugins inside a function, so the plugin's domain globals stay empty here.
$GLOBALS['APURATA_DOMAIN'] = 'http://localhost:9000';
$GLOBALS['APURATA_API_DOMAIN'] = 'http://host.docker.internal:9000';

WC()->frontend_includes();
if (!WC()->session) {
    WC()->session = new WC_Session_Handler();
    WC()->session->init();
}

$GLOBALS['failures'] = 0;
function check($ok, $name) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        $GLOBALS['failures']++;
    }
}

function make_order() {
    $order = wc_create_order();
    $order->set_total('350.00');
    $order->set_billing_first_name('Prueba');
    $order->set_billing_last_name('Local');
    $order->set_billing_email('prueba.local@example.com');
    $order->set_billing_phone('999000111');
    $order->set_billing_city('Lima');
    $order->set_billing_address_1('Av. Falsa 123');
    $order->save();
    return $order;
}

function last_note_has($order, $text) {
    $notes = wc_get_order_notes(array('order_id' => $order->get_id(), 'limit' => 1));
    return $notes && strpos($notes[0]->content, $text) !== false;
}

function new_gateway($settings_override = array()) {
    $gateway = new WC_Apurata_Payment_Gateway();
    foreach ($settings_override as $key => $value) {
        $gateway->$key = $value;
    }
    return $gateway;
}

// Fields that 0.4.6 sent by URL to the public route (characterized on master).
$fields_046 = array(
    'order_id', 'pos_client_id', 'amount',
    'url_redir_on_canceled', 'url_redir_on_rejected', 'url_redir_on_success',
);
$customer_fields_046 = array(
    'customer_id', 'billing_company', 'shipping_company', 'email', 'phone',
    'billing_address_1', 'billing_address_2', 'billing_first_name', 'billing_last_name',
    'billing_city', 'shipping_address_1', 'shipping_address_2', 'shipping_first_name',
    'shipping_last_name', 'shipping_city', 'session_id',
);

// Policy 1: the token body carries every field the public route URL carried, as strings.
$gateway = new_gateway();
$order = make_order();
$payload = $gateway->build_order_payload($order);
foreach ($fields_046 as $field) {
    check(isset($payload[$field]) && is_string($payload[$field]), "payload has $field as string");
}
foreach ($customer_fields_046 as $field) {
    check(
        isset($payload['customer_data'][$field]) && is_string($payload['customer_data'][$field]),
        "payload customer_data has $field as string"
    );
}

// Policy 2: with a valid token the order is created server to server and the customer
// goes to Apurata's redirect_to, never to the public route.
$result = $gateway->process_payment($order->get_id());
check($result['result'] === 'success', 'valid token: success');
check(
    isset($result['redirect']) && strpos($result['redirect'], '/pos?client=' . $gateway->client_id) !== false,
    'valid token: redirects to the order access link'
);
check(
    isset($result['redirect']) && strpos($result['redirect'], 'crear-orden-y-continuar') === false,
    'valid token: no public route'
);

// Same order again: Apurata answers already_created and the customer continues it.
$again = $gateway->process_payment($order->get_id());
check($again['result'] === 'success' && $again['redirect'] === $result['redirect'], 'retry: same access link');

// Policy 3: if Apurata does not create the order, the customer stays on checkout with an
// error, and the plugin never falls back to the public route.
wc_clear_notices();
$bad_token = new_gateway(array('secret_token' => 'invalid-token'));
$order_bad = make_order();
$result_bad = $bad_token->process_payment($order_bad->get_id());
check($result_bad['result'] === 'failure', 'invalid token: failure');
check(!isset($result_bad['redirect']), 'invalid token: no redirect at all');
check(wc_notice_count('error') === 1, 'invalid token: one error notice for the customer');
// The note proves Apurata itself rejected the token, not a network error.
check(last_note_has($order_bad, 'HTTP 401'), 'invalid token: order note says HTTP 401');

wc_clear_notices();
$GLOBALS['APURATA_API_DOMAIN'] = 'http://host.docker.internal:9';  // nothing listens here
$order_down = make_order();
$result_down = $gateway->process_payment($order_down->get_id());
check($result_down['result'] === 'failure' && !isset($result_down['redirect']), 'Apurata down: failure, no redirect');
check(last_note_has($order_down, 'HTTP 0'), 'Apurata down: order note says HTTP 0');
$GLOBALS['APURATA_API_DOMAIN'] = 'http://host.docker.internal:9000';
wc_clear_notices();

// Policy 4: without a Secret Token aCuotaz is not offered at checkout.
$no_token = new_gateway(array('secret_token' => ''));
check($no_token->is_available() === false, 'no token: gateway hidden');

echo $GLOBALS['failures'] === 0 ? "ALL PASSED\n" : $GLOBALS['failures'] . " FAILED\n";
if ($GLOBALS['failures'] > 0) {
    exit(1);
}
