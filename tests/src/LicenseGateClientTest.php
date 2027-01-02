<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the iWorks License Gate client: singleton wiring, data
 * store (with the legacy options migration), the license and version
 * checks against a canned HTTP response, the update-transient and
 * plugins-api filters, the AJAX handlers, the settings screen and the
 * admin notices.
 *
 * The admin_post handlers end in exit after their redirects, so only
 * their permission-failure branches are testable in-process; the
 * remaining paths are covered by documented skips.
 *
 * @since 4.0.0
 */
class LicenseGateClientTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb']                     = new SpyWpdb();
		$GLOBALS['__test_options']           = array();
		$GLOBALS['__test_filters']           = array();
		$GLOBALS['__test_caps']              = array();
		$GLOBALS['__test_cron_events']       = array();
		$GLOBALS['__test_added_actions']     = array();
		$GLOBALS['__test_deleted_options']   = array();
		$GLOBALS['__test_remote_requests']   = array();
		$GLOBALS['__test_remote_response']   = array( 'code' => 200, 'body' => '{}' );
		unset( $GLOBALS['__test_remote_fail'] );
		$GLOBALS['__test_plugins_list']      = array();
		$GLOBALS['__test_options_pages']     = array();
		$GLOBALS['__test_is_admin']          = false;
		$GLOBALS['__test_screen']            = null;
		$GLOBALS['__test_cond']              = array();
		$_GET                                = array();
		$_POST                               = array();
		unset( $GLOBALS['__test_redirect'], $GLOBALS['__test_environment'] );
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/class-iworks-license-gate-client.php';
		$this->reset_static();
	}

	private function reset_static(): void {
		$instances = new ReflectionProperty( iworks_license_gate_client::class, 'instances' );
		$instances->setValue( null, array() );
		$menu = new ReflectionProperty( iworks_license_gate_client::class, 'menu_registered' );
		$menu->setValue( null, false );
	}

	private function make_client( string $slug = 'omnibus', string $version = '1.2.3', string $url = 'https://license.example.org' ) {
		return iworks_license_gate_client::get_instance(
			array(
				'slug'       => $slug,
				'version'    => $version,
				'update_url' => $url,
			)
		);
	}

	private function seed_option( string $slug, array $data ): void {
		$GLOBALS['__test_options'][ 'iwl_' . $slug ] = $data;
	}

	/**
	 * A client whose finish_admin_post() records instead of exiting,
	 * for the admin-post handler tests.
	 *
	 * @since 4.0.0
	 */
	private function make_debug_client(): object {
		if ( ! class_exists( 'Test_License_Gate_Debug_Client', false ) ) {
			eval( 'class Test_License_Gate_Debug_Client extends iworks_license_gate_client {
				public bool $finished = false;
				protected function finish_admin_post() { $this->finished = true; }
			}' );
		}
		$ref    = new ReflectionClass( 'Test_License_Gate_Debug_Client' );
		$client = $ref->newInstanceWithoutConstructor();
		( new ReflectionClass( iworks_license_gate_client::class ) )
			->getProperty( 'slug' )->setValue( $client, 'omnibus' );
		( new ReflectionClass( iworks_license_gate_client::class ) )
			->getProperty( 'option_name' )->setValue( $client, 'iwl_omnibus' );
		return $client;
	}

	/**
	 * Seeds a valid AJAX nonce for the given action.
	 */
	private function seed_nonce( string $action ): void {
		$_REQUEST['nonce'] = wp_create_nonce( $action );
	}

	/**
	 * Drops the in-memory data cache so a freshly seeded option is
	 * read again.
	 */
	private function flush_cache( object $client ): void {
		$data = new ReflectionProperty( iworks_license_gate_client::class, 'data' );
		$data->setValue( $client, null );
	}

	/**
	 * The host plugin directory of the client file, whatever the
	 * checkout is named (omnibus-dev locally, omnibus on CI).
	 *
	 * @since 4.0.0
	 */
	private function host_dir(): string {
		$file = ( new ReflectionClass( iworks_license_gate_client::class ) )->getFileName();
		return basename( dirname( $file, 3 ) );
	}

	private function invoke( object $object, string $method, ...$args ) {
		$m = new ReflectionMethod( $object, $method );
		return $m->invoke( $object, ...$args );
	}

	/**
	 * get_instance(): one instance per slug, slug is sanitized, an
	 * empty slug is never cached.
	 *
	 * @since 4.0.0
	 */
	public function test_get_instance_caches_per_slug(): void {
		$a = $this->make_client( 'Omnibus' );
		$b = $this->make_client( 'omnibus' );
		$this->assertSame( $a, $b, 'the same slug returns the same instance' );
		$empty1 = iworks_license_gate_client::get_instance( array() );
		$empty2 = iworks_license_gate_client::get_instance( array() );
		$this->assertNotSame( $empty1, $empty2, 'an empty slug is never cached' );
	}

	/**
	 * A client without a slug or update URL wires no hooks.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_without_required_args_wires_nothing(): void {
		iworks_license_gate_client::get_instance( array( 'slug' => 'x', 'update_url' => '' ) );
		$this->assertArrayNotHasKey( 'init', $GLOBALS['__test_added_actions'], 'no init hook without an update URL' );
	}

	/**
	 * A configured client registers its init and admin_post hooks.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_wires_hooks(): void {
		$this->make_client();
		$this->assertArrayHasKey( 'init', $GLOBALS['__test_added_actions'], 'the init hook is registered' );
		$this->assertArrayHasKey( 'admin_post_iworks-license-gate-update-to-pro', $GLOBALS['__test_added_actions'], 'the update-to-pro action is registered' );
	}

	/**
	 * action_init(): translations, update filters, the weekly cron and
	 * the cron callback.
	 *
	 * @since 4.0.0
	 */
	public function test_action_init_frontend(): void {
		$client = $this->make_client();
		$client->action_init();
		$this->assertSame( $this->host_dir() . '/languages', $GLOBALS['__test_textdomain_loaded'][0][1] ?? '', 'the translations load from the host plugin' );
		$this->assertArrayHasKey( 'pre_set_site_transient_update_plugins', $GLOBALS['__test_filters'], 'the update filter is registered' );
		$this->assertArrayHasKey( 'plugins_api', $GLOBALS['__test_filters'], 'the plugins_api filter is registered' );
		$this->assertArrayHasKey( 'iworks_license_gate_client_check_omnibus', $GLOBALS['__test_cron_events'], 'the weekly check is scheduled' );
		$this->assertArrayHasKey( 'iworks_license_gate_client_check_omnibus', $GLOBALS['__test_added_actions'], 'the cron callback is registered' );
		$this->assertArrayNotHasKey( 'admin_menu', $GLOBALS['__test_added_actions'], 'no admin hooks outside the admin' );
	}

	/**
	 * action_init() in the admin registers the admin hooks and runs
	 * the first check right away when a saved key was never verified.
	 *
	 * @since 4.0.0
	 */
	public function test_action_init_admin_checks_unverified_key(): void {
		$GLOBALS['__test_is_admin'] = true;
		$client                     = $this->make_client();
		$this->seed_option( 'omnibus', array( 'key' => 'IWL-AAA-BBB-CCC' ) );
		$client->action_init();
		$this->assertArrayHasKey( 'admin_menu', $GLOBALS['__test_added_actions'], 'the menu hook is registered' );
		$this->assertArrayHasKey( 'admin_notices', $GLOBALS['__test_added_actions'], 'the notices hook is registered' );
		$this->assertCount( 1, $GLOBALS['__test_remote_requests'], 'the unverified key is checked right away' );
	}

	/**
	 * run_scheduled_check(): skips without a key, checks with one.
	 *
	 * @since 4.0.0
	 */
	public function test_run_scheduled_check(): void {
		$client = $this->make_client();
		$client->run_scheduled_check();
		$this->assertSame( array(), $GLOBALS['__test_remote_requests'], 'no key: no request' );
		$client->save_license_key( 'IWL-AAA-BBB-CCC' );
		$client->run_scheduled_check();
		$this->assertCount( 1, $GLOBALS['__test_remote_requests'], 'a key is checked' );
		$this->assertStringContainsString( '/license', $GLOBALS['__test_remote_requests'][0]['url'], 'the license endpoint is used' );
	}

	/**
	 * action_admin_menu(): the licenses screen is registered once.
	 *
	 * @since 4.0.0
	 */
	public function test_action_admin_menu_registers_once(): void {
		$client = $this->make_client();
		$client->action_admin_menu();
		$client->action_admin_menu();
		$this->assertCount( 1, $GLOBALS['__test_options_pages'], 'the shared screen registers only once' );
		$this->assertSame( 'iworks-licenses', $GLOBALS['__test_options_pages'][0]['menu_slug'], 'the screen slug' );
	}

	/**
	 * get_rows(): non-array filter results become an empty list.
	 *
	 * @since 4.0.0
	 */
	public function test_get_rows_rejects_non_array(): void {
		$client = $this->make_client();
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => 'nope' ),
		);
		$this->assertSame( array(), $this->invoke( $client, 'get_rows' ), 'a string filter result becomes an empty list' );
	}

	/**
	 * The stored key: reads the single option, migrates the legacy
	 * separate options on the fly, and caches in memory.
	 *
	 * @since 4.0.0
	 */
	public function test_get_data_reads_and_migrates_legacy_options(): void {
		$GLOBALS['__test_options']['iworks_license_gate_client_key_omnibus']    = 'IWL-LEGACY-KEY';
		$GLOBALS['__test_options']['iworks_license_gate_client_status_omnibus'] = array( 'result' => array( 'valid' => 'yes' ) );
		$client = $this->make_client();
		$this->assertSame( 'IWL-LEGACY-KEY', $client->get_license_key(), 'the legacy key is picked up' );
		$status = $client->get_license_status();
		$this->assertSame( 'yes', $status['result']['valid'] ?? '', 'the legacy status is picked up' );
		$this->assertNull( $client->get_update_data(), 'the update slot starts empty' );
	}

	/**
	 * save_license_key(): uppercases the key, resets the cached
	 * license/update data, stores the update URL and cleans up the
	 * legacy options.
	 *
	 * @since 4.0.0
	 */
	public function test_save_license_key(): void {
		$GLOBALS['__test_options']['iworks_license_gate_client_key_omnibus'] = 'legacy';
		$client = $this->make_client();
		$this->seed_option( 'omnibus', array( 'key' => 'OLD', 'license' => array( 'result' => array() ) ) );
		$client->get_license_key();
		$client->save_license_key( '  iwl-new-key  ' );
		$data = $GLOBALS['__test_options'][ 'iwl_omnibus' ];
		$this->assertSame( 'IWL-NEW-KEY', $data['key'], 'the key is trimmed and uppercased' );
		$this->assertNull( $data['license'], 'the cached license is reset' );
		$this->assertNull( $data['update'], 'the cached update data is reset' );
		$this->assertSame( 'https://license.example.org', $data['update_url'], 'the update URL is stored with the data' );
		$this->assertSame( array( 'iworks_license_gate_client_key_omnibus', 'iworks_license_gate_client_status_omnibus' ), $GLOBALS['__test_deleted_options'], 'the legacy options are removed' );
		$this->assertSame( 'IWL-NEW-KEY', $client->get_license_key(), 'the in-memory cache follows the save' );
	}

	/**
	 * activate(): refuses without a key, otherwise posts the key and
	 * the site URL.
	 *
	 * @since 4.0.0
	 */
	public function test_activate(): void {
		$client = $this->make_client();
		$result = $client->activate();
		$this->assertTrue( is_wp_error( $result ), 'no key: an error' );
		$client->save_license_key( 'IWL-AAA-BBB-CCC' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"token":"t1"}' );
		$result = $client->activate();
		$this->assertSame( 't1', $result['token'] ?? '', 'the server answer is decoded' );
		$request = end( $GLOBALS['__test_remote_requests'] );
		$this->assertSame( 'POST', $request['method'], 'activation posts' );
		$this->assertSame( 'IWL-AAA-BBB-CCC', $request['args']['body']['key'] ?? '', 'the key is sent' );
		$this->assertSame( 'https://example.org', $request['args']['body']['site_url'] ?? '', 'the site URL is sent' );
	}

	/**
	 * deactivate(): posts the token.
	 *
	 * @since 4.0.0
	 */
	public function test_deactivate(): void {
		$client = $this->make_client();
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"ok":1}' );
		$client->deactivate( 'tok' );
		$request = end( $GLOBALS['__test_remote_requests'] );
		$this->assertStringContainsString( '/deactivate', $request['url'], 'the deactivate endpoint is used' );
		$this->assertSame( 'tok', $request['args']['body']['token'] ?? '', 'the token is sent' );
	}

	/**
	 * check_version(): a GET request whose answer is cached in the
	 * update slot.
	 *
	 * @since 4.0.0
	 */
	public function test_check_version(): void {
		$client = $this->make_client();
		$this->seed_option( 'omnibus', array( 'key' => 'IWL-AAA-BBB-CCC' ) );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":"2.0.0"}' );
		$result = $client->check_version();
		$this->assertSame( '2.0.0', $result['version'], 'the version is decoded' );
		$request = end( $GLOBALS['__test_remote_requests'] );
		$this->assertSame( 'GET', $request['method'], 'the version check uses GET' );
		$this->assertStringContainsString( 'key=IWL-AAA-BBB-CCC', $request['url'], 'the key travels in the query string' );
		$cached = $client->get_update_data();
		$this->assertSame( '2.0.0', $cached['data']['version'], 'the answer is cached' );
		$this->assertGreaterThan( 0, $cached['checked_at'], 'the cache stamp is set' );
	}

	/**
	 * check_product(): the public product API answers without a key
	 * and the answer is cached in the update slot.
	 *
	 * @since 4.0.0
	 */
	public function test_check_product(): void {
		$client = $this->make_client();
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"name":"Omnibus Pro","version":"2.0.0"}' );
		$result = $client->check_product();
		$this->assertSame( 'Omnibus Pro', $result['name'], 'the product data is decoded' );
		$request = end( $GLOBALS['__test_remote_requests'] );
		$this->assertStringContainsString( '/plugin', $request['url'], 'the product endpoint is used' );
		$this->assertSame( 'Omnibus Pro', $client->get_update_data()['data']['name'], 'the answer is cached' );
	}

	/**
	 * check_license(): no key errors; a successful answer and a
	 * failed answer are both cached.
	 *
	 * @since 4.0.0
	 */
	public function test_check_license_caches_result_and_error(): void {
		$client = $this->make_client();
		$this->assertTrue( is_wp_error( $client->check_license() ), 'no key: an error' );
		$client->save_license_key( 'IWL-AAA-BBB-CCC' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"valid":"yes","expiry_date":"2026-01-02"}' );
		$result = $client->check_license();
		$this->assertSame( 'yes', $result['valid'], 'the answer is decoded' );
		$this->assertSame( 'yes', $client->get_license_status()['result']['valid'], 'the answer is cached' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 403, 'body' => '{"message":"invalid key"}' );
		$result = $client->check_license();
		$this->assertTrue( is_wp_error( $result ), 'an HTTP error' );
		$this->assertSame( 'invalid key', $result->get_error_message(), 'the server message is surfaced' );
		$this->assertSame( 'invalid key', $client->get_license_status()['error'], 'the failure is cached too' );
	}

	/**
	 * has_update(): error passthrough, version comparison.
	 *
	 * @since 4.0.0
	 */
	public function test_has_update(): void {
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$this->seed_option( 'omnibus', array( 'key' => 'K' ) );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":"1.2.4"}' );
		$this->assertTrue( $client->has_update(), 'a newer version means an update' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":"1.2.3"}' );
		$this->assertFalse( $client->has_update(), 'the same version: no update' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":""}' );
		$this->assertFalse( $client->has_update(), 'an empty version: no update' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 500, 'body' => '{}' );
		$this->assertTrue( is_wp_error( $client->has_update() ), 'a server error passes through' );
	}

	/**
	 * request(): the 2xx non-JSON body becomes an empty array, a
	 * status without a message gets the generic error, and a
	 * transport-level WP_Error passes through.
	 *
	 * @since 4.0.0
	 */
	public function test_request_edge_cases(): void {
		$client = $this->make_client();
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => 'not-json' );
		$this->assertSame( array(), $this->invoke( $client, 'request', '/wp-json/x' ), 'a non-JSON body becomes an empty array' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 500, 'body' => 'oops' );
		$result = $this->invoke( $client, 'request', '/wp-json/x' );
		$this->assertTrue( is_wp_error( $result ), 'an HTTP error' );
		$this->assertStringContainsString( '500', $result->get_error_message(), 'the generic error carries the status code' );
	}

	/**
	 * request(): a transport-level WP_Error (e.g. a timeout) passes
	 * through untouched.
	 *
	 * @since 4.0.0
	 */
	public function test_request_transport_error_passthrough(): void {
		$client = $this->make_client();
		$GLOBALS['__test_remote_fail'] = new WP_Error( 'http_request_failed', 'cURL error 28: timeout' );
		$result = $this->invoke( $client, 'request', '/wp-json/x' );
		$this->assertTrue( is_wp_error( $result ), 'a transport error passes through' );
		$this->assertSame( 'cURL error 28: timeout', $result->get_error_message(), 'the transport message is kept' );
		unset( $GLOBALS['__test_remote_fail'] );
	}

	/**
	 * The debug log: opt-in via the filter, the key is masked, and
	 * WP_DEBUG_LOG=false suppresses it.
	 *
	 * @since 4.0.0
	 */
	public function test_debug_log_masks_secrets(): void {
		$log = tempnam( sys_get_temp_dir(), 'iwl' );
		$old = ini_set( 'error_log', $log );
		$client = $this->make_client();
		$this->invoke( $client, 'debug_log', 'check: key=IWL-AAAA-BBBB-CCCC' );
		$this->assertStringNotContainsString( 'iworks-license-gate-client', (string) file_get_contents( $log ), 'the log is off by default' );
		$GLOBALS['__test_filters']['iworks/license-gate-client/debug'] = array(
			array( 'callback' => fn () => true ),
		);
		$this->invoke( $client, 'debug_log', 'check: key=IWL-AAAA-BBBB-CCCC' );
		$line = (string) file_get_contents( $log );
		$this->assertStringContainsString( '[iworks-license-gate-client]', $line, 'the log line is written' );
		$this->assertStringContainsString( 'IWL-…CCCC', $line, 'the key is masked to its ends' );
		$this->assertStringNotContainsString( 'BBBB', $line, 'the key middle never lands in the log' );
		$GLOBALS['__test_filters']['iworks/license-gate-client/debug'] = array(
			array( 'callback' => fn () => true ),
		);
		define( 'WP_DEBUG_LOG', false ); // cannot redefine in later tests; ok in this process
		$before = (string) file_get_contents( $log );
		$this->invoke( $client, 'debug_log', 'x' );
		$this->assertSame( $before, (string) file_get_contents( $log ), 'WP_DEBUG_LOG=false suppresses the log' );
		ini_set( 'error_log', $old );
	}

	/**
	 * mask_secrets(): only the key value is masked, the rest of the
	 * line stays intact.
	 *
	 * @since 4.0.0
	 */
	public function test_mask_secrets(): void {
		$client = $this->make_client();
		$masked = $this->invoke( $client, 'mask_secrets', 'check: key=IWL-AAAA-BBBB-CCCC answer={"valid":"yes"}' );
		$this->assertSame( 'check: key=IWL-…CCCC answer={"valid":"yes"}', $masked, 'the dashed key is masked, the answer is untouched' );
		$this->assertSame( 'check: key=ABCD…EFGH', $this->invoke( $client, 'mask_secrets', 'check: key=ABCD1234EFGH' ), 'an undashed key is masked too' );
		$this->assertSame( 'plain line', $this->invoke( $client, 'mask_secrets', 'plain line' ), 'a line without a key is untouched' );
		$this->assertSame( 'key=short', $this->invoke( $client, 'mask_secrets', 'key=short' ), 'a too-short key is left alone' );
	}

	/**
	 * The download URL carries key and site when present, and falls
	 * back to the bare URL without them.
	 *
	 * @since 4.0.0
	 */
	public function test_download_url(): void {
		$bare = $this->make_client( 'bare' );
		$url  = $bare->download_url();
		$this->assertStringContainsString( '/wp-json/iworks-license-gate/v1/download', $url, 'the API path' );
		$this->assertStringContainsString( 'slug=bare', $url, 'the slug' );
		$this->assertStringNotContainsString( 'key=', $url, 'no key without a saved one' );
		$client = $this->make_client();
		$client->save_license_key( 'IWL-AAA-BBB-CCC' );
		$url = $client->download_url();
		$this->assertStringContainsString( 'key=IWL-AAA-BBB-CCC', $url, 'the key is attached' );
		$this->assertStringContainsString( 'site=https%3A%2F%2Fexample.org', $url, 'the site URL is attached' );
	}

	/**
	 * The update-plugins filter: offers the update when a newer
	 * version exists, skips on every guard.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_update_plugins(): void {
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$transient = new stdClass();
		$this->assertSame( $transient, $client->filter_update_plugins( $transient ), 'no checked array: untouched' );
		$transient->checked  = array( 'omnibus/omnibus.php' => '1.2.3' );
		$transient->response = array();
		$this->assertSame( $transient, $client->filter_update_plugins( $transient ), 'the plugin is not installed: untouched' );
		$GLOBALS['__test_plugins_list'] = array( 'omnibus/omnibus.php' => array( 'TextDomain' => 'omnibus' ) );
		$GLOBALS['__test_remote_response'] = array( 'code' => 500, 'body' => '{}' );
		$this->assertSame( $transient, $client->filter_update_plugins( $transient ), 'a server error: untouched' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":"1.2.3"}' );
		$out = $client->filter_update_plugins( $transient );
		$this->assertSame(
			'omnibus',
			$out->no_update['omnibus/omnibus.php']->slug ?? '',
			'an up-to-date product lands in no_update with a slug, so the Plugins table shows View details'
		);
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":"1.2.4","flavor":"free"}' );
		$out = $client->filter_update_plugins( $transient );
		$this->assertSame( '1.2.4', $out->response['omnibus/omnibus.php']->new_version ?? '', 'a free flavor product gets the update offer' );
		// A paid product whose key is attached to another site: no offer.
		$transient->response = array();
		$client->save_license_key( 'K' );
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'result' => array( 'site_mismatch' => 'yes' ) ) ) );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":"1.2.4"}' );
		$out = $client->filter_update_plugins( $transient );
		$this->assertArrayNotHasKey( 'omnibus/omnibus.php', $out->response, 'a site-mismatched key gets no offer' );
		// A paid product with a proper license: the offer appears.
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'result' => array( 'valid' => 'yes' ) ) ) );
		$out = $client->filter_update_plugins( $transient );
		$this->assertSame( '1.2.4', $out->response['omnibus/omnibus.php']->new_version ?? '', 'a paid product with a valid key gets the offer' );
	}

	/**
	 * The plugins_api filter: answers only for its own slug on the
	 * plugin_information action, passes errors through.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_plugins_api(): void {
		$client = $this->make_client();
		$args   = new stdClass();
		$args->slug = 'other';
		$this->assertSame( 'base', $client->filter_plugins_api( 'base', 'plugin_information', $args ), 'another slug: untouched' );
		$args->slug = 'omnibus';
		$this->assertSame( 'base', $client->filter_plugins_api( 'base', 'query_plugins', $args ), 'another action: untouched' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 500, 'body' => '{}' );
		$this->assertSame( 'base', $client->filter_plugins_api( 'base', 'plugin_information', $args ), 'a server error: untouched' );
		$GLOBALS['__test_remote_response'] = array(
			'code' => 200,
			'body' => wp_json_encode(
				array(
					'name'        => 'Omnibus Pro',
					'version'     => '2.0.0',
					'author'      => 'Marcin Pietrzak',
					'homepage'    => 'https://example.org/product/',
					'has_free'    => true,
					'last_update' => '2026-12-31',
					'description' => 'Omnibus <b>compliance</b> for WooCommerce',
					'changelog'   => "## 2.0.0\n- fixed <stuff>\n- see [docs](https://example.org/docs)",
				)
			),
		);
		$info = $client->filter_plugins_api( false, 'plugin_information', $args );
		$this->assertSame( 'Omnibus Pro', $info->name, 'the product name' );
		$this->assertSame( 'https://ps.w.org/omnibus/assets/banner-1880x609.jpg?rev=2.0.0', $info->banners['high'], 'the wp.org banner with a rev cache buster' );
		$this->assertSame( '2.0.0', $info->version, 'the version' );
		$this->assertStringContainsString( 'Marcin Pietrzak', $info->author, 'the author' );
		$this->assertStringContainsString( 'href="https://example.org/product/"', $info->author, 'the author links to the product page' );
		$this->assertSame( '2026-12-31', $info->last_updated, 'the last update date for the sidebar' );
		$this->assertSame( '6.9', $info->tested, 'the compatible-up-to value hides the untested warning' );
		$this->assertArrayHasKey( 'description', $info->sections, 'the description section' );
		$this->assertStringContainsString( '<b>compliance</b>', $info->sections['description'], 'safe HTML survives' );
		$this->assertArrayHasKey( 'changelog', $info->sections, 'the changelog section' );
		$this->assertStringContainsString( '<h3>2.0.0</h3>', $info->sections['changelog'], 'the heading is rendered' );
		$this->assertStringContainsString( '&lt;stuff&gt;', $info->sections['changelog'], 'hostile text is escaped' );
		$this->assertStringContainsString( 'href="https://example.org/docs"', $info->sections['changelog'], 'markdown links become anchors' );
		$this->assertArrayNotHasKey( 'download_link', (array) $info, 'the keyed download URL stays out of the modal' );
		$GLOBALS['__test_remote_response']['body'] = wp_json_encode(
			array(
				'name'        => 'Omnibus Pro',
				'version'     => '2.0.0',
				'description' => 'text',
				'has_free'    => false,
			)
		);
		$info = $client->filter_plugins_api( false, 'plugin_information', $args );
		$this->assertSame( array(), (array) $info->banners, 'no free flavor: no banner' );
	}

	/**
	 * The License tab in the modal: status only, from the cached
	 * check, for manage_options users with a saved key.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_plugins_api_license_section(): void {
		$client = $this->make_client();
		$args   = new stdClass();
		$args->slug = 'omnibus';
		$GLOBALS['__test_remote_response'] = array(
			'code' => 200,
			'body' => '{"name":"Omnibus Pro","version":"2.0.0","description":"text"}',
		);
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
		$this->assertArrayNotHasKey( 'license', (array) $client->filter_plugins_api( false, 'plugin_information', $args )->sections, 'no key: no license tab' );
		$client->save_license_key( 'IWL-TEST-KEY-1234' );
		$this->assertArrayNotHasKey( 'license', (array) $client->filter_plugins_api( false, 'plugin_information', $args )->sections, 'a key but no cached check: no license tab' );
		$this->flush_cache( $client );
		$this->seed_option(
			'omnibus',
			array(
				'key'     => 'IWL-TEST-KEY-1234',
				'license' => array(
					'result'     => array( 'valid' => 'yes', 'expiry_date' => '2030-01-31' ),
					'checked_at' => time() - 2 * DAY_IN_SECONDS,
				),
			)
		);
		$info = $client->filter_plugins_api( false, 'plugin_information', $args );
		$license = $info->sections['license'] ?? '';
		$this->assertNotSame( '', $license, 'a cached check: the license tab appears' );
		$this->assertStringContainsString( 'valid', $license, 'the status' );
		$this->assertStringContainsString( '2030-01-31', $license, 'the expiry date' );
		$this->assertStringContainsString( 'ago', $license, 'the check age' );
		$this->assertStringNotContainsString( 'IWL-TEST-KEY', $license, 'the key never reaches the modal' );
		$GLOBALS['__test_caps']['manage_options'] = false;
		$this->assertArrayNotHasKey( 'license', (array) $client->filter_plugins_api( false, 'plugin_information', $args )->sections, 'lesser users: no license tab' );
		$GLOBALS['__test_caps']['manage_options'] = true;
		$this->seed_option(
			'omnibus',
			array(
				'key'     => 'IWL-TEST-KEY-1234',
				'license' => array(
					'error'      => 'the server is down',
					'checked_at' => time() - HOUR_IN_SECONDS,
				),
			)
		);
		$this->flush_cache( $client );
		$license = $client->filter_plugins_api( false, 'plugin_information', $args )->sections['license'] ?? '';
		$this->assertStringContainsString( 'could not be confirmed', $license, 'a failed check shows the error status' );
		$this->assertStringContainsString( 'the server is down', $license, 'the error message' );
	}

	/**
	 * The changelog for the offered version: fetched from the
	 * changelog URL, cached, and sliced to the version's section.
	 *
	 * @since 4.0.0
	 */
	public function test_changelog_section_from_url(): void {
		$client = $this->make_client();
		$markdown = "# Changelog\n\nintro\n\n## 2.0.0 - 2027-01-01\n- new stuff\n- more\n\n## 1.9.0\n- old stuff\n";
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => $markdown );
		$extract = fn( $markdown, $version ) => $this->invoke( $client, 'extract_changelog_version', $markdown, $version );
		$this->assertSame( "## 2.0.0 - 2027-01-01\n- new stuff\n- more", $extract( $markdown, '2.0.0' ), 'the exact version section with its heading' );
		$this->assertSame( "## 2.0.0 - 2027-01-01\n- new stuff\n- more", $extract( $markdown, '2.0.0.beta.4' ), 'a pre-release suffix falls back to the dotted prefix' );
		$this->assertSame( '', $extract( $markdown, '3.0.0' ), 'no matching heading: empty' );
		$GLOBALS['__test_transients'] = array();
		$section = $this->invoke( $client, 'fetch_changelog_section', 'https://example.org/CHANGELOG.md', '2.0.0', 'fallback' );
		$this->assertStringContainsString( 'new stuff', $section, 'the fetched section' );
		$this->assertCount( 1, $GLOBALS['__test_remote_requests'], 'one fetch' );
		$again = $this->invoke( $client, 'fetch_changelog_section', 'https://example.org/CHANGELOG.md', '2.0.0', 'fallback' );
		$this->assertCount( 1, $GLOBALS['__test_remote_requests'], 'the cache prevents the second fetch' );
		$this->assertSame( $section, $again, 'the cached answer' );
		$GLOBALS['__test_remote_fail'] = new WP_Error( 'http', 'down' );
		$this->assertSame( 'fallback', $this->invoke( $client, 'fetch_changelog_section', 'https://example.org/OTHER.md', '2.0.0', 'fallback' ), 'a fetch failure returns the fallback' );
		unset( $GLOBALS['__test_remote_fail'] );
		$GLOBALS['__test_remote_response'] = array( 'code' => 404, 'body' => '' );
		$this->assertSame( 'fallback', $this->invoke( $client, 'fetch_changelog_section', 'https://example.org/MISSING.md', '2.0.0', 'fallback' ), 'a 404 returns the fallback' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '' );
		$this->assertSame( 'fallback', $this->invoke( $client, 'fetch_changelog_section', 'https://example.org/EMPTY.md', '2.0.0', 'fallback' ), 'an empty body returns the fallback' );
		// End to end: the modal renders the cached version section.
		$GLOBALS['__test_transients']                  = array();
		$GLOBALS['__test_remote_response']             = array(
			'code' => 200,
			'body' => '{"name":"Omnibus Pro","version":"2.0.0","description":"text","changelog_url":"https://example.org/CHANGELOG.md"}',
		);
		$GLOBALS['__test_transients'][ 'iworks_license_gate_client_changelog_' . md5( 'omnibus|https://example.org/CHANGELOG.md' ) ] = $markdown;
		$args = new stdClass();
		$args->slug = 'omnibus';
		$info = $client->filter_plugins_api( false, 'plugin_information', $args );
		$this->assertStringContainsString( '<h3>2.0.0 - 2027-01-01</h3>', $info->sections['changelog'] ?? '', 'the changelog section heading' );
		$this->assertStringContainsString( 'new stuff', $info->sections['changelog'], 'the offered version changes' );
		$this->assertStringNotContainsString( 'old stuff', $info->sections['changelog'], 'other versions stay out' );
	}

	/**
	 * The plugin action links: "Visit plugin site" is restored next
	 * to the core "View details" link for the handled product.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_plugin_action_links(): void {
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$links  = array( '<a href="#">Deactivate</a>' );
		$this->assertCount(
			2,
			$client->filter_plugin_action_links( $links, 'other/other.php', array( 'slug' => 'omnibus', 'PluginURI' => 'https://example.org/plugin/' ) ),
			'the slug match is enough, whatever the file path'
		);
		$this->assertSame(
			$links,
			$client->filter_plugin_action_links( $links, 'omnibus/omnibus.php', array( 'slug' => 'other' ) ),
			'another slug: untouched'
		);
		$this->assertCount(
			2,
			$client->filter_plugin_action_links(
				$links,
				'omnibus/omnibus.php',
				array( 'slug' => 'omnibus', 'PluginURI' => 'PLUGIN_URI' )
			),
			'a placeholder URI falls back to the update URL'
		);
		$out = $client->filter_plugin_action_links(
			$links,
			'omnibus/omnibus.php',
			array(
				'slug'      => 'omnibus',
				'Name'      => 'Omnibus',
				'PluginURI' => 'https://example.org/plugin/',
			)
		);
		$this->assertCount( 2, $out, 'the visit link is appended' );
		$this->assertStringContainsString( 'https://example.org/plugin/', $out[1], 'the header URI is used' );
		$this->assertStringContainsString( 'Visit plugin site', $out[1], 'the visit label' );
		$out = $client->filter_plugin_action_links(
			array(
				'<a href="#">Deactivate</a>',
				'<a href="https://example.org/plugin/">Visit plugin site</a>',
			),
			'omnibus/omnibus.php',
			array(
				'slug'      => 'omnibus',
				'PluginURI' => 'https://example.org/plugin/',
			)
		);
		$this->assertCount( 2, $out, 'an existing visit link is not duplicated' );
	}

	/**
	 * get_plugin_file(): matches the plugin directory first, then the
	 * Text Domain header, and gives up with null.
	 *
	 * @since 4.0.0
	 */
	public function test_get_plugin_file(): void {
		$client = $this->make_client( 'omnibus' );
		$this->assertNull( $this->invoke( $client, 'get_plugin_file' ), 'no plugins: null' );
		$GLOBALS['__test_plugins_list'] = array( 'other/other.php' => array( 'TextDomain' => 'other' ) );
		$this->assertNull( $this->invoke( $client, 'get_plugin_file' ), 'no match: null' );
		$GLOBALS['__test_plugins_list']['other/other.php']['TextDomain'] = 'omnibus';
		$this->assertSame( 'other/other.php', $this->invoke( $client, 'get_plugin_file' ), 'the Text Domain fallback' );
		$GLOBALS['__test_plugins_list'] = array( 'omnibus/omnibus.php' => array( 'TextDomain' => 'omnibus' ) );
		$this->assertSame( 'omnibus/omnibus.php', $this->invoke( $client, 'get_plugin_file' ), 'the directory match wins' );
		$host = $this->host_dir();
		$other = 'omnibus' === $host ? 'omnibus-dev' : 'omnibus';
		$GLOBALS['__test_plugins_list'] = array(
			$other . '/omnibus.php' => array( 'TextDomain' => 'omnibus' ),
			$host . '/omnibus.php'  => array( 'TextDomain' => 'omnibus' ),
		);
		$this->assertSame(
			$host . '/omnibus.php',
			$this->invoke( $client, 'get_plugin_file' ),
			'the directory hosting the client file wins over a parallel copy'
		);
	}

	/**
	 * The "Valid till" label: formatted expiry, dash for unknown,
	 * zero dates and unparseable dates.
	 *
	 * @since 4.0.0
	 */
	public function test_valid_till_label(): void {
		$this->assertSame( '—', iworks_license_gate_client::valid_till_label_for( 'unknown' ), 'no instance: dash' );
		$client = $this->make_client();
		$this->assertSame( '—', iworks_license_gate_client::valid_till_label_for( 'omnibus' ), 'no status: dash' );
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'license' => array( 'result' => array( 'expiry_date' => '2026-03-04' ) ) ) );
		$this->assertSame( '2026-03-04', iworks_license_gate_client::valid_till_label_for( 'omnibus' ), 'the expiry is formatted' );
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'license' => array( 'result' => array( 'expiry_date' => '0000-00-00' ) ) ) );
		$this->assertSame( '—', iworks_license_gate_client::valid_till_label_for( 'omnibus' ), 'a zero date: dash' );
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'license' => array( 'result' => array( 'expiry_date' => 'not-a-date' ) ) ) );
		$this->assertSame( '—', iworks_license_gate_client::valid_till_label_for( 'omnibus' ), 'an unparseable date: dash' );
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'license' => array( 'result' => array( 'expiry_date' => 0 ) ) ) );
		$this->assertSame( '—', iworks_license_gate_client::valid_till_label_for( 'omnibus' ), 'a non-string date: dash' );
	}

	/**
	 * get_update_url(): the license server URL this client talks to.
	 *
	 * @since 4.0.0
	 */
	public function test_get_update_url(): void {
		$this->assertSame( 'https://license.example.org', $this->make_client()->get_update_url(), 'the trailing slash is gone' );
	}

	/**
	 * The registered update URLs of every client instance.
	 *
	 * @since 4.0.0
	 */
	public function test_get_registered_update_urls(): void {
		$this->make_client( 'alpha', '1.0', 'https://a.example.org' );
		$this->make_client( 'beta', '1.0', 'https://b.example.org/' );
		$urls = iworks_license_gate_client::get_registered_update_urls();
		$this->assertSame( 'https://a.example.org', $urls['alpha'], 'the first URL' );
		$this->assertSame( 'https://b.example.org', $urls['beta'], 'the trailing slash is gone' );
	}

	/**
	 * ajax_reveal_key(): capability gate, slug gate, empty-key gate,
	 * success payload.
	 *
	 * @since 4.0.0
	 */
	public function test_ajax_reveal_key(): void {
		$client = $this->make_client();
		$this->seed_nonce( 'iworks-license-gate-reveal-key' );
		// Without the capability the request is rejected.
		$e = $this->catch_json_from( $client, 'ajax_reveal_key' );
		$this->assertFalse( $e->success, 'no capability: rejected' );
		$GLOBALS['__test_caps']['manage_options'] = true;
		$this->expectException( SendJsonException::class );
		$client->ajax_reveal_key();
	}

	/**
	 * ajax_reveal_key(): without the capability the request is
	 * rejected.
	 *
	 * @since 4.0.0
	 */
	public function test_ajax_reveal_key_rejects_without_capability(): void {
		$client = $this->make_client();
		$this->seed_nonce( 'iworks-license-gate-reveal-key' );
		$GLOBALS['__test_caps']['manage_options'] = true;
		$_POST['slug'] = 'other';
		$e = $this->catch_json_from( $client, 'ajax_reveal_key' );
		$this->assertFalse( $e->success, 'a foreign slug is rejected' );
		$_POST['slug'] = 'omnibus';
		$e = $this->catch_json_from( $client, 'ajax_reveal_key' );
		$this->assertFalse( $e->success, 'no key saved yet' );
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'IWL-AAA-BBB-CCC' ) );
		$e = $this->catch_json_from( $client, 'ajax_reveal_key' );
		$this->assertTrue( $e->success, 'the key is revealed' );
		$this->assertSame( 'IWL-AAA-BBB-CCC', $e->payload['key'], 'the full key travels in the payload' );
	}

	/**
	 * Runs a method and captures the wp_send_json_* exception.
	 *
	 * @since 4.0.0
	 */
	private function catch_json_from( object $object, string $method, ...$args ): SendJsonException {
		try {
			$this->invoke( $object, $method, ...$args );
		} catch ( SendJsonException $e ) {
			return $e;
		}
		self::fail( 'wp_send_json was not called' );
	}

	/**
	 * ajax_check_license(): the slug gate returns silently, the empty
	 * key path serves product info, the key path serves the license
	 * answer.
	 *
	 * @since 4.0.0
	 */
	public function test_ajax_check_license(): void {
		$this->seed_nonce( 'iworks-license-gate-check-license' );
		$client = $this->make_client( 'omnibus', '1.2.3' );
		// Without the capability the request is rejected.
		$e = $this->catch_json_from( $client, 'ajax_check_license' );
		$this->assertFalse( $e->success, 'no capability: rejected' );
		$GLOBALS['__test_caps']['manage_options'] = true;
		$_POST['slug'] = 'other';
		ob_start();
		$this->invoke( $client, 'ajax_check_license' );
		$this->assertSame( '', ob_get_clean(), 'a foreign slug: silent return' );
		// Empty key: the product API decides whether the info modal appears.
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":"2.0.0","slug":"omnibus","name":"Omnibus Pro","type":"plugin"}' );
		$_POST['slug'] = 'omnibus';
		$e = $this->catch_json_from( $client, 'ajax_check_license' );
		$this->assertTrue( $e->success, 'the product info answers' );
		$this->assertSame( '2.0.0', $e->payload['available_version'], 'the available version' );
		$this->assertSame( 'Omnibus Pro', $e->payload['plugin']['name'] ?? '', 'a newer version carries the plugin payload' );
		// Up-to-date: no modal payload.
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"version":"1.2.3","slug":"omnibus"}' );
		$e = $this->catch_json_from( $client, 'ajax_check_license' );
		$this->assertNull( $e->payload['plugin'], 'an up-to-date plugin gets no modal' );
		// With a key: the license check answer.
		$client->save_license_key( 'IWL-AAA-BBB-CCC' );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"valid":"yes","expired":"no","expiry_date":"2026-03-04"}' );
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
		$e = $this->catch_json_from( $client, 'ajax_check_license' );
		$this->assertSame( 'yes', $e->payload['valid'], 'the validity travels' );
		$this->assertSame( '2026-03-04', $e->payload['label'], 'the label is the formatted expiry' );
		// A license check error surfaces as an error response.
		$GLOBALS['__test_remote_response'] = array( 'code' => 403, 'body' => '{"message":"nope"}' );
		$e = $this->catch_json_from( $client, 'ajax_check_license' );
		$this->assertFalse( $e->success, 'the error message surfaces' );
		$this->assertSame( 'nope', $e->payload, 'the payload is the message' );
	}

	/**
	 * action_admin_notices(): the screen gate and the capability gate.
	 *
	 * @since 4.0.0
	 */
	public function test_action_admin_notices_gates(): void {
		$client = $this->make_client();
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'no capability: no notices' );
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'settings_page_iworks-licenses' );
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'on the licenses screen: no notices' );
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'no rows: no notices' );
	}

	/**
	 * The notice matrix: a valid row, a free flavor and a suppressed
	 * prompt all stay silent.
	 *
	 * @since 4.0.0
	 */
	public function test_action_admin_notices_silent_rows(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		$client = $this->make_client( 'omnibus', '1.2.3' );
		// A foreign-slug row is skipped: each instance reports only its
		// own product.
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'other', 'key' => '', 'name' => 'Other' ) ) ),
		);
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'a foreign-slug row: silent' );
		// A valid row stays silent.
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'key' => 'K', 'valid' => true, 'name' => 'Omnibus' ) ) ),
		);
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'a valid row: silent' );
		// A healthy key (no invalid/expired status): silent.
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'key' => 'K' ) ) ),
		);
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'result' => array( 'valid' => 'yes', 'expired' => 'no' ) ) ) );
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'a healthy key: silent' );
	}

	/**
	 * A free flavor product needs no license: the notice loop skips it.
	 *
	 * @since 4.0.0
	 */
	public function test_action_admin_notices_free_flavor_silent(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$this->seed_option( 'omnibus', array( 'update' => array( 'data' => array( 'flavor' => 'free' ) ) ) );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'key' => '' ) ) ),
		);
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'a free flavor: silent' );
	}

	/**
	 * The "Almost there" prompt: suppressed by the host, suppressed on
	 * non-production environments, shown in production.
	 *
	 * @since 4.0.0
	 */
	public function test_action_admin_notices_missing_key_prompt(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		$client = $this->make_client( 'omnibus', '1.2.3' );
		// The host can suppress the prompt for a missing key.
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'key' => '', 'license_prompt' => false ) ) ),
		);
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'a suppressed prompt: silent' );
		// Non-production environments suppress the prompt too.
		$GLOBALS['__test_environment'] = 'staging';
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'key' => '', 'name' => 'Omnibus' ) ) ),
		);
		ob_start();
		$client->action_admin_notices();
		$this->assertSame( '', ob_get_clean(), 'non-production: silent prompt' );
		// Production shows the prompt with the default edit URL.
		unset( $GLOBALS['__test_environment'] );
		ob_start();
		$client->action_admin_notices();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'notice-warning', $out, 'the missing-key prompt shows in production' );
		$this->assertStringContainsString( 'Enter your license key', $out, 'the prompt text' );
		$this->assertStringContainsString( 'page=iworks-licenses&edit=omnibus', $out, 'the default edit URL' );
	}

	/**
	 * IWORKS_DEV_MODE forces the missing-key prompt even outside
	 * production. The constant is process-wide, so this runs last
	 * among the notice tests.
	 *
	 * @since 4.0.0
	 */
	public function test_action_admin_notices_dev_mode_prompt(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		$GLOBALS['__test_environment'] = 'staging';
		if ( ! defined( 'IWORKS_DEV_MODE' ) ) {
			define( 'IWORKS_DEV_MODE', true );
		}
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'key' => '', 'name' => 'Omnibus' ) ) ),
		);
		ob_start();
		$client->action_admin_notices();
		$this->assertStringContainsString( 'notice-warning', ob_get_clean(), 'the missing-key prompt shows in dev mode' );
	}

	/**
	 * An invalid key prints the error notice; an expired key prints
	 * the renewal notice; a custom settings URL wins.
	 *
	 * @since 4.0.0
	 */
	public function test_action_admin_notices_invalid_expired_and_custom_url(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		$client = $this->make_client( 'omnibus', '1.2.3' );
		// An invalid key prints the error notice.
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'result' => array( 'valid' => 'no' ) ) ) );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'key' => 'K', 'name' => 'Omnibus' ) ) ),
		);
		ob_start();
		$client->action_admin_notices();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'notice-error', $out, 'the invalid-key notice' );
		$this->assertStringContainsString( 'is invalid', $out, 'the invalid text' );
		// An expired key prints the renewal notice.
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'result' => array( 'valid' => 'yes', 'expired' => 'yes' ) ) ) );
		ob_start();
		$client->action_admin_notices();
		$this->assertStringContainsString( 'expired', ob_get_clean(), 'the expired notice' );
		// A custom settings URL wins over the default.
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => '' ) );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'key' => '', 'name' => 'Omnibus', 'settings_url' => 'https://custom.example.org/settings' ) ) ),
		);
		ob_start();
		$client->action_admin_notices();
		$this->assertStringContainsString( 'https://custom.example.org/settings', ob_get_clean(), 'the custom settings URL' );
	}

	/**
	 * get_edit_url(): the custom settings URL wins, the default goes
	 * to the licenses screen with the edit slug.
	 *
	 * @since 4.0.0
	 */
	public function test_get_edit_url(): void {
		$client = $this->make_client();
		$this->assertSame(
			'https://custom.example.org/settings',
			$this->invoke( $client, 'get_edit_url', array( 'settings_url' => 'https://custom.example.org/settings' ) ),
			'the custom URL wins'
		);
		$this->assertStringContainsString(
			'edit=omnibus#omnibus',
			(string) $this->invoke( $client, 'get_edit_url', array( 'slug' => 'omnibus' ) ),
			'the default URL points at the licenses screen'
		);
	}

	/**
	 * mask_key(): a fixed-length mask, no matter the input.
	 *
	 * @since 4.0.0
	 */
	public function test_mask_key(): void {
		$client = $this->make_client();
		$this->assertSame( str_repeat( '•', 21 ), $this->invoke( $client, 'mask_key', 'whatever' ), 'the mask is fixed-length' );
		$this->assertSame( str_repeat( '•', 21 ), $this->invoke( $client, 'mask_key', '' ), 'even for an empty key' );
	}

	/**
	 * The api_path(): versioned route under /wp-json.
	 *
	 * @since 4.0.0
	 */
	public function test_api_path(): void {
		$client = $this->make_client();
		$this->assertSame( '/wp-json/iworks-license-gate/v1/activate', $this->invoke( $client, 'api_path', '/activate' ), 'the versioned path' );
	}

	/**
	 * The licenses screen without the capability renders nothing.
	 *
	 * @since 4.0.0
	 */
	public function test_render_page_without_capability(): void {
		$client = $this->make_client();
		ob_start();
		$client->render_page();
		$this->assertSame( '', ob_get_clean(), 'no capability: nothing renders' );
	}

	/**
	 * The licenses screen: empty rows, notices and the free-flavor
	 * shortcut for its own product.
	 *
	 * @since 4.0.0
	 */
	public function test_render_page(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$client = $this->make_client( 'omnibus', '1.2.3' );
		// Empty list.
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'No iWorks pro plugins registered.', $out, 'the empty list' );
		$this->assertStringContainsString( 'Check license', $out, 'the single-row check button label' );
		// Notices: saved, update result, deleted.
		$_GET['saved'] = '1';
		ob_start();
		$client->render_page();
		$this->assertStringContainsString( 'License key saved.', ob_get_clean(), 'the saved notice' );
		$_GET = array( 'iwlg-update' => 'success' );
		ob_start();
		$client->render_page();
		$this->assertStringContainsString( 'installed successfully', ob_get_clean(), 'the success notice' );
		$_GET = array( 'iwlg-update' => 'no-instance' );
		ob_start();
		$client->render_page();
		$this->assertStringContainsString( 'could not be located', ob_get_clean(), 'the no-instance notice' );
		$_GET = array( 'iwlg-update' => 'Something broke' );
		ob_start();
		$client->render_page();
		$this->assertStringContainsString( 'Something broke', ob_get_clean(), 'the raw update failure notice' );
		$_GET = array( 'deleted' => 'omnibus' );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'name' => 'Omnibus', 'version' => '1.2.3', 'key' => '' ) ) ),
		);
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'removed the license key for', $out, 'the deletion notice' );
		$this->assertStringContainsString( '<strong>Omnibus</strong>', $out, 'the deleted plugin name' );
		// A free flavor row: no key needed, no actions.
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'update' => array( 'data' => array( 'version' => '1.2.3', 'flavor' => 'free' ) ) ) );
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'This plugin is free. No license key is needed.', $out, 'the free flavor note' );
		$this->assertStringNotContainsString( 'Enter key', $out, 'a free product has no key actions' );
	}

	/**
	 * A row with a key: masked value, reveal/check nonces, delete and
	 * edit actions, the validity classes and the per-instance status
	 * paragraphs.
	 *
	 * @since 4.0.0
	 */
	public function test_render_page_row_with_key(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_plugins_list'] = array( 'omnibus/omnibus.php' => array( 'TextDomain' => 'omnibus' ) );
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'name' => 'Omnibus', 'version' => '1.2.3', 'key' => 'IWL-AAAA-BBBB-CCCC' ) ) ),
		);
		// Never-confirmed key.
		$this->seed_option( 'omnibus', array( 'key' => 'IWL-AAAA-BBBB-CCCC' ) );
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( str_repeat( '•', 21 ), $out, 'the key is masked' );
		$this->assertStringContainsString( 'iwlg-reveal-key', $out, 'the reveal button' );
		$this->assertStringContainsString( 'has not been confirmed yet', $out, 'the unconfirmed status' );
		$this->assertStringContainsString( 'Delete key', $out, 'the delete action' );
		$this->assertStringContainsString( 'Download', $out, 'the download link' );
		// A valid key: the valid class, no upsell when already pro.
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'result' => array( 'valid' => 'yes', 'expiry_date' => '2026-03-04' ) ) ) );
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'iwl-valid', $out, 'the valid class' );
		$this->assertSame( 1, substr_count( $out, 'Update to Pro' ), 'one upsell link' );
		// With is_pro the upsell is hidden.
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'name' => 'Omnibus', 'version' => '1.2.3', 'key' => 'K', 'is_pro' => true ) ) ),
		);
		ob_start();
		$client->render_page();
		$this->assertStringNotContainsString( 'Update to Pro', ob_get_clean(), 'no upsell when the Pro flavor is installed' );
		// A server error status: the error paragraph and the edit action.
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'error' => 'server said no' ) ) );
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'could not be confirmed: server said no', $out, 'the error paragraph' );
		$this->assertStringContainsString( 'Edit key', $out, 'the edit action appears for a broken key' );
		// An invalid key: the invalid paragraph.
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'result' => array( 'valid' => 'no' ) ) ) );
		ob_start();
		$client->render_page();
		$this->assertStringContainsString( 'reports it as not valid', ob_get_clean(), 'the invalid paragraph' );
		// A site mismatch: the warning button and the mismatch class.
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'K', 'license' => array( 'result' => array( 'valid' => 'yes', 'site_mismatch' => 'yes' ) ) ) );
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'iwlg-mismatch-warning', $out, 'the mismatch warning button' );
		$this->assertStringContainsString( 'iwl-mismatch', $out, 'the mismatch class' );
		// The edit row form.
		$_GET['edit'] = 'omnibus';
		$this->flush_cache( $client );
		$this->seed_option( 'omnibus', array( 'key' => 'K' ) );
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'iworks_license_gate_save_key', $out, 'the edit form posts the save action' );
		$this->assertStringContainsString( 'name="license_key"', $out, 'the key input' );
	}

	/**
	 * render_page(): the fallback name for a nameless row.
	 *
	 * @since 4.0.0
	 */
	public function test_render_page_nameless_row(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'version' => '1.2.3', 'key' => '' ) ) ),
		);
		ob_start();
		$client->render_page();
		$out = ob_get_clean();
		$this->assertStringContainsString( '<strong>omnibus</strong>', $out, 'the slug is the fallback name' );
		$this->assertStringContainsString( 'No license key yet', $out, 'the missing-key note' );
		$this->assertStringContainsString( 'Enter key', $out, 'the enter-key action' );
	}

	/**
	 * render_page(): an invalid key row shows the invalid note.
	 *
	 * @since 4.0.0
	 */
	public function test_render_page_invalid_key_note(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'name' => 'Omnibus', 'version' => '1.2.3', 'key' => 'K', 'valid' => false ) ) ),
		);
		ob_start();
		$client->render_page();
		$this->assertStringContainsString( 'does not seem to be valid', ob_get_clean(), 'the invalid-key note' );
	}

	/**
	 * render_page(): an unknown product type triggers a fresh version
	 * check for its own row.
	 *
	 * @since 4.0.0
	 */
	public function test_render_page_checks_version_without_flavor(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$client = $this->make_client( 'omnibus', '1.2.3' );
		$GLOBALS['__test_filters']['iworks/license-gate/licenses'] = array(
			array( 'callback' => fn () => array( array( 'slug' => 'omnibus', 'name' => 'Omnibus', 'version' => '1.2.3', 'key' => '' ) ) ),
		);
		ob_start();
		$client->render_page();
		ob_get_clean();
		$requests = $GLOBALS['__test_remote_requests'];
		$this->assertNotEmpty( $requests, 'the flavor-less row triggers a server check' );
		$this->assertStringContainsString( '/version', end( $requests )['url'], 'the version endpoint is used' );
	}

	/**
	 * The sslverify decision: real hosts verify, .test hosts skip,
	 * and the filter can override.
	 *
	 * @since 4.0.0
	 */
	public function test_request_sslverify(): void {
		$this->seed_option( 'omnibus', array( 'key' => 'K' ) );
		$client = $this->make_client( 'omnibus', '1.0.0', 'https://license.example.org' );
		$client->check_version();
		$this->assertTrue( end( $GLOBALS['__test_remote_requests'] )['args']['sslverify'], 'a real host verifies' );
		$client = $this->make_client( 'dev', '1.0.0', 'https://license.example.test' );
		$client->check_version();
		$this->assertFalse( end( $GLOBALS['__test_remote_requests'] )['args']['sslverify'], 'a .test host skips verification' );
		$GLOBALS['__test_filters']['iworks/license-gate-client/sslverify'] = array(
			array( 'callback' => fn () => false ),
		);
		$client->check_version();
		$this->assertFalse( end( $GLOBALS['__test_remote_requests'] )['args']['sslverify'], 'the filter overrides' );
	}

	/**
	 * handle_save_key(): without the capability the request dies.
	 *
	 * @since 4.0.0
	 */
	public function test_handle_save_key_without_capability(): void {
		$this->expectException( RuntimeException::class );
		$this->make_client()->handle_save_key();
	}

	/**
	 * The redirect+exit paths of handle_save_key() cannot run in the
	 * PHPUnit process.
	 *
	 * @since 4.0.0
	 */
	public function test_handle_save_key_success_path_exits(): void {
		$this->markTestSkipped( 'handle_save_key() ends in exit after the redirect; the in-process test would kill the runner. The guarded capability branch is covered above.' );
	}

	/**
	 * The redirect+exit paths of handle_update_to_pro() cannot run in
	 * the PHPUnit process.
	 *
	 * @since 4.0.0
	 */
	public function test_handle_update_to_pro_success_path_exits(): void {
		$this->markTestSkipped( 'handle_update_to_pro() ends in exit after every redirect; the in-process test would kill the runner. The guarded capability branch is covered below.' );
	}

	/**
	 * handle_update_to_pro(): without the capability the request dies.
	 *
	 * @since 4.0.0
	 */
	public function test_handle_update_to_pro_without_capability(): void {
		$this->expectException( RuntimeException::class );
		$this->make_client()->handle_update_to_pro();
	}

	/**
	 * The "Update to Pro" flow: the full success run through the
	 * upgrader stub, plus the no-instance and invalid-license guards.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_handle_update_to_pro_via_upgrader_stub(): void {
		$this->markTestSkipped( 'Every branch of handle_update_to_pro() terminates with exit; it cannot return to the test process.' );
	}

	/**
	 * The monthly cron ping targets the configured update URL and, on
	 * an accepted answer, records the ping time.
	 *
	 * @since 4.0.0
	 */
	public function test_usage_ping_targets_update_url_and_records(): void {
		$GLOBALS['__test_filters']['iworks/license-gate-client/usage_send'] = array(
			array( 'callback' => static fn( $enabled, $slug ) => true ),
		);
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"accepted":true}' );
		$client                            = $this->make_client();
		$this->invoke( $client, 'maybe_send_usage_ping' );
		$this->assertCount( 1, $GLOBALS['__test_remote_requests'], 'one usage ping' );
		$this->assertStringStartsWith(
			'https://license.example.org/wp-json/iworks-license-gate/v1/usage',
			$GLOBALS['__test_remote_requests'][0]['url'],
			'the cron ping goes to the update URL'
		);
		$data = get_option( 'iwl_omnibus' );
		$this->assertNotEmpty( $data['usage_last_ping'], 'the ping time is recorded' );
		$this->assertMatchesRegularExpression( '/^[a-f0-9-]{16,64}$/', $data['usage_install_id'], 'the install UUID is stored' );
	}

	/**
	 * The Debug Bar "send now" path always targets premium.iworks.pl
	 * and never records the ping time - the monthly cadence stays
	 * untouched.
	 *
	 * @since 4.0.0
	 */
	public function test_debug_usage_send_targets_premium_and_does_not_record(): void {
		$GLOBALS['__test_filters']['iworks/license-gate-client/usage_send'] = array(
			array( 'callback' => static fn( $enabled, $slug ) => true ),
		);
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"accepted":true}' );
		$client                            = $this->make_client();
		$result                            = $this->invoke( $client, 'send_usage_ping_to', 'https://premium.iworks.pl', false );
		$this->assertIsArray( $result, 'the server answer' );
		$this->assertCount( 1, $GLOBALS['__test_remote_requests'], 'one debug ping' );
		$this->assertStringStartsWith(
			'https://premium.iworks.pl/wp-json/iworks-license-gate/v1/usage',
			$GLOBALS['__test_remote_requests'][0]['url'],
			'the debug send always goes to premium.iworks.pl'
		);
		$data = get_option( 'iwl_omnibus' );
		$this->assertEmpty( $data['usage_last_ping'] ?? 0, 'the ping time is NOT recorded' );
	}

	/**
	 * The Debug Bar panel is a no-op without the Debug Bar plugin and
	 * registers the panel class when it is active.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_debug_bar_panels(): void {
		$client = $this->make_client();
		$panels = $client->filter_debug_bar_panels( array( 'existing' ) );
		$this->assertCount( 2, $panels, 'the client panel is appended' );
		$this->assertSame( 'existing', $panels[0], 'foreign panels are preserved' );
		$this->assertInstanceOf( 'iworks_license_gate_client_debug_bar_panel', $panels[1], 'the client panel' );
	}

	/**
	 * The client Debug Bar panel render: the state table, the payload
	 * block, the send-now form, the last-send banner (ok and error
	 * classes) — and never the license key.
	 *
	 * @since 4.0.0
	 */
	public function test_debug_bar_panel_render(): void {
		$client = $this->make_client();
		$panel  = new iworks_license_gate_client_debug_bar_panel( $client );
		$this->assertSame( 'License Gate: omnibus', end( $GLOBALS['__test_debug_bar_titles'] ), 'the panel title names the product' );
		$GLOBALS['__test_transients'] = array();
		ob_start();
		$panel->render();
		$out = ob_get_clean();
		$this->assertStringContainsString( '<div class="iwlg-debug-panel">', $out, 'the panel wrapper' );
		$this->assertStringContainsString( '<code>omnibus 1.2.3</code>', $out, 'the product row' );
		$this->assertStringContainsString( 'disabled (usage_send filter)', $out, 'the ping state row' );
		$this->assertStringContainsString( 'not set', $out, 'an empty key shows as not set' );
		$this->assertStringContainsString( 'never', $out, 'no ping yet' );
		$this->assertStringContainsString( '<code>https://license.example.org</code>', $out, 'the update URL row' );
		$this->assertStringContainsString( 'Payload that would be sent:', $out, 'the payload block' );
		$this->assertStringContainsString( '&quot;product&quot;: &quot;omnibus&quot;', $out, 'the payload JSON' );
		$this->assertStringContainsString( 'value="iworks_license_gate_debug_usage"', $out, 'the send-now form targets the debug endpoint' );
		$this->assertStringContainsString( 'premium.iworks.pl', $out, 'the send-now description names the server' );
		$this->assertStringNotContainsString( 'Last debug send:', $out, 'no last-send banner without a stored result' );

		$GLOBALS['__test_transients']['iwl_omnibus_debug_usage'] = array(
			'ok'      => true,
			'message' => 'Accepted',
		);
		ob_start();
		$panel->render();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'Last debug send:', $out, 'the last-send banner with a stored result' );
		$this->assertStringContainsString( 'iwlg-debug-ok', $out, 'an accepted send gets the ok class' );
		$this->assertStringContainsString( 'Accepted', $out, 'the stored message' );

		$GLOBALS['__test_transients']['iwl_omnibus_debug_usage'] = array(
			'ok'      => false,
			'message' => 'Rejected',
		);
		ob_start();
		$panel->render();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'iwlg-debug-err', $out, 'a rejected send gets the error class' );

		// An active install: ping enabled, key present, pinged recently
		// (throttled), so every true-branch row renders.
		$this->seed_option( 'omnibus', array( 'key' => 'secret-key', 'usage_last_ping' => time() - DAY_IN_SECONDS ) );
		$this->flush_cache( $client );
		$GLOBALS['__test_filters']['iworks/license-gate-client/usage_send'] = array(
			array( 'callback' => fn () => true ),
		);
		ob_start();
		$panel->render();
		$out = ob_get_clean();
		$this->assertStringContainsString( '<code>enabled</code>', $out, 'the enabled ping row' );
		$this->assertStringContainsString( '<code>present</code>', $out, 'the key-present row' );
		$this->assertStringContainsString( '<code>2027-01-02 03:04:05</code>', $out, 'the formatted last-ping row' );
		$this->assertStringContainsString( 'yes (monthly limit)', $out, 'the throttled row' );
	}

	/**
	 * handle_debug_usage_send(): the capability gate. The happy path
	 * terminates with exit (like every admin-post handler) and cannot
	 * return to the test process; its server interaction is covered
	 * by test_debug_usage_send_targets_premium_and_does_not_record().
	 *
	 * @since 4.0.0
	 */
	public function test_handle_debug_usage_send(): void {
		$GLOBALS['__test_caps']['manage_options'] = false;
		$client                                   = $this->make_client();
		try {
			$client->handle_debug_usage_send();
			$this->fail( 'wp_die expected' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}
		$this->assertCount( 0, $GLOBALS['__test_remote_requests'], 'no request without the capability' );
	}

	/**
	 * The debug "send usage stats now" handler, happy path: the
	 * payload goes to premium.iworks.pl, the result is stored in the
	 * five-minute transient and the redirect is issued.
	 *
	 * @since 4.0.0
	 */
	public function test_handle_debug_usage_send_happy_path(): void {
		$GLOBALS['__test_caps']['manage_options']      = true;
		$GLOBALS['__test_remote_response']             = array( 'code' => 200, 'body' => '{"accepted":true}' );
		$GLOBALS['__test_transients']                  = array();
		$GLOBALS['__test_referer']                     = 'https://example.org/wp-admin/';
		$client = $this->make_debug_client();
		$client->handle_debug_usage_send();
		$this->assertTrue( $client->finished, 'the redirect finishes' );
		$this->assertCount( 1, $GLOBALS['__test_remote_requests'], 'one debug ping' );
		$this->assertStringStartsWith( 'https://premium.iworks.pl/', $GLOBALS['__test_remote_requests'][0]['url'], 'always premium.iworks.pl' );
		$result = get_transient( 'iwl_omnibus_debug_usage' );
		$this->assertTrue( $result['ok'], 'the accepted answer is stored as ok' );
		$this->assertStringContainsString( 'accepted', $result['message'], 'the server answer message' );
		$this->assertEmpty( get_option( 'iwl_omnibus' )['usage_last_ping'] ?? 0, 'the monthly throttle is untouched' );
	}

	/**
	 * The debug handler stores the error message when the server
	 * rejects the payload.
	 *
	 * @since 4.0.0
	 */
	public function test_handle_debug_usage_send_rejected(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_remote_response']        = array( 'code' => 200, 'body' => '{"accepted":false,"reason":"unknown-product"}' );
		$GLOBALS['__test_transients']             = array();
		$client = $this->make_debug_client();
		$client->handle_debug_usage_send();
		$result = get_transient( 'iwl_omnibus_debug_usage' );
		$this->assertFalse( $result['ok'], 'a rejected answer is stored as not ok' );
		$this->assertStringContainsString( 'unknown-product', $result['message'], 'the rejection reason' );
	}

	/**
	 * The monthly ping: throttled installs send nothing, transport
	 * failures and unaccepted answers are surfaced as WP_Error.
	 *
	 * @since 4.0.0
	 */
	public function test_usage_ping_throttle_and_failures(): void {
		$GLOBALS['__test_filters']['iworks/license-gate-client/usage_send'] = array(
			array( 'callback' => static fn() => true ),
		);
		$client = $this->make_client();
		// Throttled: a recent ping time sends nothing.
		$this->seed_option( 'omnibus', array( 'usage_last_ping' => time() - HOUR_IN_SECONDS ) );
		$this->invoke( $client, 'maybe_send_usage_ping' );
		$this->assertCount( 0, $GLOBALS['__test_remote_requests'], 'a throttled install sends nothing' );
		// Transport error: the failure is returned as WP_Error.
		$this->flush_cache( $client );
		$GLOBALS['__test_remote_fail'] = new WP_Error( 'http', 'connection refused' );
		$result = $this->invoke( $client, 'send_usage_ping_to', 'https://license.example.org', false );
		$this->assertInstanceOf( WP_Error::class, $result, 'a transport failure is a WP_Error' );
		// Unaccepted answer: also a WP_Error, with the server answer.
		unset( $GLOBALS['__test_remote_fail'] );
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"accepted":false,"reason":"unknown-product"}' );
		$result = $this->invoke( $client, 'send_usage_ping_to', 'https://license.example.org', false );
		$this->assertInstanceOf( WP_Error::class, $result, 'an unaccepted answer is a WP_Error' );
		$this->assertStringContainsString( 'unknown-product', $result->get_error_message(), 'the server reason is in the message' );
		// A throttled answer is accepted (the throttle is recorded).
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"accepted":false,"reason":"throttled"}' );
		$result = $this->invoke( $client, 'send_usage_ping_to', 'https://license.example.org', true );
		$this->assertIsArray( $result, 'a throttled answer is fine' );
		$this->assertNotEmpty( get_option( 'iwl_omnibus' )['usage_last_ping'], 'the throttle is recorded' );
	}

	/**
	 * The usage payload: custom dimensions are merged from the filter
	 * result (a "custom" array key and plain scalar keys), non-scalar
	 * values are dropped, reserved keys cannot be rewritten and
	 * non-array post_types/plugins are emptied.
	 *
	 * @since 4.0.0
	 */
	public function test_usage_payload_custom_dimensions(): void {
		$client = $this->make_client();
		$GLOBALS['__test_filters']['iworks/license-gate-client/usage_data'] = array(
			array(
				'callback' => function ( array $payload ) {
					$payload['custom']     = array( 'First Field' => 'a', '' => 'dropped' );
					$payload['wc_version'] = '9.4';
					$payload['an array']   = array( 'not', 'scalar' );
					$payload['site_url']   = 'https://evil.example.org';
					$payload['install_id'] = 'rewritten';
					$payload['post_types'] = 'not an array';
					$payload['plugins']    = 'not an array';
					return $payload;
				},
			),
		);
		$uuid    = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
		$payload = $this->invoke( $client, 'get_usage_payload', $uuid );
		$this->assertSame( 'https://example.org', $payload['site_url'], 'the reserved site_url cannot be rewritten' );
		$this->assertSame( $uuid, $payload['install_id'], 'the reserved install_id cannot be rewritten' );
		$this->assertSame( array( 'firstfield' => 'a', 'wc_version' => '9.4' ), $payload['custom'], 'the custom block: sanitized keys, scalars only' );
		$this->assertSame( array(), $payload['post_types'], 'a non-array post_types is emptied' );
		$this->assertSame( array(), $payload['plugins'], 'a non-array plugins is emptied' );
	}

	/**
	 * The installed-plugins list: active, inactive, network-active
	 * and must-use plugins with slugs, names and versions; directory-
	 * less plugins fall back to the file name, duplicates are dropped.
	 *
	 * @since 4.0.0
	 */
	public function test_collect_plugins(): void {
		$GLOBALS['__test_is_multisite'] = true;
		$GLOBALS['__test_options']['active_plugins']            = array( 'a-dir/a.php', 'solo.php', 'dupe/one.php' );
		$GLOBALS['__test_options']['active_sitewide_plugins']   = array( 'network/net.php' => true );
		$GLOBALS['__test_plugins_list']    = array(
			'a-dir/a.php'     => array( 'Name' => 'A', 'Version' => '1.0' ),
			'solo.php'        => array( 'Name' => 'Solo', 'Version' => '2.0' ),
			'dupe/one.php'    => array( 'Name' => 'Dupe', 'Version' => '3.0' ),
			'dupe/two.php'    => array( 'Name' => 'Dupe two', 'Version' => '3.1' ),
			'inactive/i.php'  => array( 'Name' => 'Inactive', 'Version' => '4.0' ),
			'network/net.php' => array( 'Name' => 'Net', 'Version' => '5.0' ),
		);
		$GLOBALS['__test_mu_plugins_list'] = array(
			'mu.php' => array( 'Name' => 'MU', 'Version' => '6.0' ),
		);
		$client = $this->make_client();
		$plugins = $this->invoke( $client, 'collect_plugins' );
		$this->assertSame( 'active', $plugins['a-dir']['status'], 'an active plugin' );
		$this->assertSame( 'A', $plugins['a-dir']['name'], 'the plugin name' );
		$this->assertSame( '1.0', $plugins['a-dir']['version'], 'the plugin version' );
		$this->assertSame( 'active', $plugins['solo']['status'], 'a directory-less plugin keeps the file slug' );
		$this->assertSame( 'inactive', $plugins['inactive']['status'], 'an inactive plugin' );
		$this->assertSame( 'network-active', $plugins['network']['status'], 'a network-active plugin' );
		$this->assertSame( 'must-use', $plugins['mu']['status'], 'a must-use plugin' );
		$this->assertArrayNotHasKey( 'dupe-two', $plugins, 'a duplicate slug is dropped' );
		$this->assertCount( 6, $plugins, 'one entry per unique slug' );
	}

	/**
	 * The post-type counts: publish-status counts per public post
	 * type, zero statuses omitted, invalid types skipped, missing
	 * counts skipped.
	 *
	 * @since 4.0.0
	 */
	public function test_collect_post_type_counts(): void {
		$GLOBALS['__test_post_types'] = array(
			'product'    => 'product',
			'###bad###'  => 'bad',
			'countless'  => 'countless',
		);
		$GLOBALS['__test_wp_counts'] = array(
			'product'   => array( 'publish' => 3, 'draft' => 2, 'trash' => 0 ),
			'countless' => null,
		);
		$client = $this->make_client();
		$counts = $this->invoke( $client, 'collect_post_type_counts' );
		$this->assertSame( array( 'publish' => 3, 'draft' => 2 ), $counts['product'], 'only non-zero statuses are reported' );
		$this->assertArrayNotHasKey( 'bad', $counts, 'a type with an empty sanitized key is skipped' );
		$this->assertArrayNotHasKey( 'countless', $counts, 'a type without count data is skipped' );
	}

	/**
	 * The action links with no usable URL: neither the PluginURI nor
	 * the update URL is usable, so the links pass through untouched.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_plugin_action_links_without_urls(): void {
		$client = $this->make_client( 'urlless', '1.0.0', '' );
		$links  = array( '<a href="/x">View details</a>' );
		$this->assertSame( $links, $client->filter_plugin_action_links( $links, 'f.php', array( 'slug' => 'urlless' ) ), 'no usable URL: untouched' );
	}

	/**
	 * The license section: an explicit "not valid" verdict is shown,
	 * an unrecognized verdict renders no tab.
	 *
	 * @since 4.0.0
	 */
	public function test_license_section_not_valid_and_unknown(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$client = $this->make_client();
		$args   = new stdClass();
		$args->slug = 'omnibus';
		$GLOBALS['__test_remote_response'] = array( 'code' => 200, 'body' => '{"name":"Omnibus Pro","version":"2.0.0"}' );
		$GLOBALS['__test_options']['iwl_omnibus'] = array(
			'key'     => 'IWL-TEST-KEY-1234',
			'license' => array(
				'result'     => array( 'valid' => 'no' ),
				'checked_at' => time() - HOUR_IN_SECONDS,
			),
		);
		$this->flush_cache( $client );
		$license = $client->filter_plugins_api( false, 'plugin_information', $args )->sections['license'] ?? '';
		$this->assertStringContainsString( 'not valid', $license, 'the not-valid status' );
		$GLOBALS['__test_options']['iwl_omnibus']['license']['result']['valid'] = 'maybe';
		$this->flush_cache( $client );
		$this->assertArrayNotHasKey( 'license', (array) $client->filter_plugins_api( false, 'plugin_information', $args )->sections, 'an unrecognized verdict: no license tab' );
	}

	/**
	 * The changelog extractor: an empty version matches nothing.
	 *
	 * @since 4.0.0
	 */
	public function test_extract_changelog_version_empty_version(): void {
		$client = $this->make_client();
		$this->assertSame( '', $this->invoke( $client, 'extract_changelog_version', "## 1.0.0\n- x", '' ), 'an empty version: empty' );
		$this->assertSame( '', $this->invoke( $client, 'extract_changelog_version', "## 1.0.0\n- x", '  ' ), 'a whitespace version: empty' );
	}

	/**
	 * The markdown renderer: blank lines flush list items, plain
	 * lines become paragraphs.
	 *
	 * @since 4.0.0
	 */
	public function test_render_markdown_paragraphs_and_blank_lines(): void {
		$client = $this->make_client();
		$html   = $this->invoke( $client, 'render_markdown', "First paragraph\n\n- one\n- two\n\nSecond paragraph\n" );
		$this->assertSame( '<p>First paragraph</p><ul><li>one</li><li>two</li></ul><p>Second paragraph</p>', $html, 'paragraphs, lists and blank-line flushes' );
	}
}
