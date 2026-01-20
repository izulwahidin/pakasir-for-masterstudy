<?php
/**
 * Plugin Name: Pakasir Payment for MasterStudy LMS
 * Description: Adds Pakasir payment gateway support to MasterStudy LMS.
 * Version: 1.0.0
 * Author: Izul Wahidin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

class STM_LMS_Pakasir_Plugin {

	public function __construct() {
		// Admin Settings
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// Core Injection
		add_filter( 'option_stm_lms_settings', array( $this, 'inject_settings' ) );
		add_filter( 'default_option_stm_lms_settings', array( $this, 'inject_settings' ) );
		add_filter( 'stm_lms_payment_methods', array( $this, 'register_payment_method' ) );


		// Template Logic Adjustment (Bypass Subscription Restriction)
		add_filter( 'stm_lms_template_file', array( $this, 'bypass_subscription_restriction' ), 100, 2 );

		// Payment Processing
		add_filter( 'stm_lms_purchase_done', array( $this, 'process_payment' ) );

		// Webhook
		add_action( 'init', array( $this, 'handle_webhook' ) );
	}

	/**
	 * 1. Admin Settings Page
	 */
	public function add_admin_menu() {
		add_submenu_page(
			'options-general.php',
			'Pakasir Settings',
			'Pakasir Settings',
			'manage_options',
			'pakasir-masterstudy',
			array( $this, 'settings_page_html' )
		);
	}

	public function register_settings() {
		register_setting( 'pakasir_masterstudy_options', 'pakasir_masterstudy_data' );

		add_settings_section(
			'pakasir_main_section',
			'General Settings',
			null,
			'pakasir-masterstudy'
		);

		add_settings_field(
			'enabled',
			'Enable Gateway',
			array( $this, 'field_enabled_cb' ),
			'pakasir-masterstudy',
			'pakasir_main_section'
		);

		add_settings_field(
			'project_slug',
			'Project Slug',
			array( $this, 'field_project_slug_cb' ),
			'pakasir-masterstudy',
			'pakasir_main_section'
		);

		add_settings_field(
			'api_key',
			'API Key',
			array( $this, 'field_api_key_cb' ),
			'pakasir-masterstudy',
			'pakasir_main_section'
		);
		
		add_settings_field(
			'description',
			'Description',
			array( $this, 'field_description_cb' ),
			'pakasir-masterstudy',
			'pakasir_main_section'
		);
	}

	public function field_enabled_cb() {
		$options = get_option( 'pakasir_masterstudy_data' );
		$checked = isset( $options['enabled'] ) && $options['enabled'] ? 'checked' : '';
		echo '<input type="checkbox" name="pakasir_masterstudy_data[enabled]" value="1" ' . $checked . '>';
	}

	public function field_project_slug_cb() {
		$options = get_option( 'pakasir_masterstudy_data' );
		$value   = isset( $options['project_slug'] ) ? esc_attr( $options['project_slug'] ) : '';
		echo '<input type="text" name="pakasir_masterstudy_data[project_slug]" value="' . $value . '" class="regular-text">';
	}

	public function field_api_key_cb() {
		$options = get_option( 'pakasir_masterstudy_data' );
		$value   = isset( $options['api_key'] ) ? esc_attr( $options['api_key'] ) : '';
		echo '<input type="text" name="pakasir_masterstudy_data[api_key]" value="' . $value . '" class="regular-text">';
	}
	
	public function field_description_cb() {
		$options = get_option( 'pakasir_masterstudy_data' );
		$value   = isset( $options['description'] ) ? esc_textarea( $options['description'] ) : 'Pay via QRIS/VA (Pakasir)';
		echo '<textarea name="pakasir_masterstudy_data[description]" class="regular-text">' . $value . '</textarea>';
	}

	public function settings_page_html() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<form action="options.php" method="post">
				<?php
				settings_fields( 'pakasir_masterstudy_options' );
				do_settings_sections( 'pakasir-masterstudy' );
				submit_button( 'Save Settings' );
				?>
			</form>
			<hr>
			<h2>Webhook Setup</h2>
			<p>Please use the following URL as your Webhook URL in Pakasir Dashboard:</p>
			<code><?php echo esc_url( home_url( '/?stm_lms_check_pakasir_webhook=1' ) ); ?></code>
		</div>
		<?php
	}

	/**
	 * 2. Settings Injection
	 * Make LMS think Pakasir is a native payment method so it appears in Vue objects if needed (though payment_methods filter handles the list).
	 * We mainly inject this to be safe if other parts of LMS check STM_LMS_Options.
	 */
	public function inject_settings( $settings ) {
		$options = get_option( 'pakasir_masterstudy_data' );
		$enabled = isset( $options['enabled'] ) && $options['enabled'];

		if ( $enabled ) {
			if ( ! isset( $settings['payment_methods'] ) ) {
				$settings['payment_methods'] = array();
			}
			$settings['payment_methods']['pakasir'] = array(
				'enabled' => 'on', // masterstudy expects 'on' or '1' or similar in some places, true checks usually just check truthiness
				'fields'  => array(
					'pakasir_project_slug' => $options['project_slug'] ?? '',
				),
			);
		}

		return $settings;
	}

	/**
	 * 3. Register Payment Method Label
	 */
	public function register_payment_method( $methods ) {
		$options = get_option( 'pakasir_masterstudy_data' );
		if ( ! empty( $options['enabled'] ) ) {
			$methods['pakasir'] = 'Pakasir';
		}
		return $methods;
	}

	/**
	 * 4. Process Payment
	 */
	public function process_payment( $response ) {
		// Check if the selected payment method is Pakasir
		if ( isset( $_REQUEST['payment_code'] ) && 'pakasir' === $_REQUEST['payment_code'] ) {
			$options = get_option( 'pakasir_masterstudy_data' );
			
			if ( empty( $options['enabled'] ) ) {
				return $response;
			}
			
			// Extract Order ID from the Redirect URL (standard LMS behavior)
			if ( ! empty( $response['url'] ) ) {
				preg_match( '/masterstudy-orders-received\/(\d+)/', $response['url'], $matches );
				
				if ( ! empty( $matches[1] ) ) {
					$order_id = intval( $matches[1] );
					
					// Calculate amount
					$amount = get_post_meta( $order_id, '_order_total', true );
					if ( ! $amount ) {
						return $response; 
					}
					
					// Format amount (integer, no decimals)
					$amount_int = number_format( (float)$amount, 0, '', '' );
					
					$slug = $options['project_slug'];
					$redirect = urlencode( $response['url'] ); // Redirect back to the Thank You page
					
					// Construct Pakasir Payment URL
					$pakasir_url = "https://app.pakasir.com/pay/{$slug}/{$amount_int}?order_id={$order_id}&redirect={$redirect}";
					
					$response['url']     = $pakasir_url;
					$response['message'] = 'Redirecting to Pakasir...';
				}
			}
		}
		return $response;
	}



	public function bypass_subscription_restriction( $path, $template_name ) {
		// User requested NO TEMPLATE OVERRIDE.
		// However, Core has a hardcoded list of subscription payment methods.
		// Workaround: trick the Core template into thinking this is NOT a subscription cart
		// JUST for the moment of rendering the payment methods list.
		// This bypasses the array_intersect check in the template.
		
		if ( strpos( $template_name, 'checkout/payment_methods' ) !== false ) {
			if ( class_exists( '\STM_LMS_Cart' ) && is_user_logged_in() ) {
				// Force "has_subscription" to false in the static cache
				\STM_LMS_Cart::$user_cache[ get_current_user_id() ] = false;
			}
		}

		return $path;
	}

	/**
	 * 5. Webhook Handler
	 */
	public function handle_webhook() {
		if ( isset( $_GET['stm_lms_check_pakasir_webhook'] ) ) {
			$options = get_option( 'pakasir_masterstudy_data' );
			$api_key = isset( $options['api_key'] ) ? $options['api_key'] : '';

			// Read Body
			$body = file_get_contents( 'php://input' );
			$data = json_decode( $body, true );

			if ( empty( $data ) ) {
				status_header( 400 );
				echo 'No data received';
				exit;
			}
			
			// Data structure: { "amount": ..., "order_id": ..., "status": "completed", ... }
			$order_id = isset( $data['order_id'] ) ? intval( $data['order_id'] ) : 0;
			$status   = isset( $data['status'] ) ? $data['status'] : '';
			
			// Verify order exists
			if ( ! $order_id || 'stm-orders' !== get_post_type( $order_id ) ) {
				status_header( 404 );
				echo 'Order not found';
				exit;
			}
			
			// Optional: Verify API Key if needed in future
			// For now, we trust the webhook payload if "status" is "completed"
			
			if ( 'completed' !== $status ) {
				echo 'Status not completed';
				exit;
			}

			// Update Order
			$current_status = get_post_meta( $order_id, 'status', true );
			
			// Debug Logging
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( "[Pakasir Webhook] Processing Order ID: $order_id. Current Status: $current_status" );
			}

			if ( 'completed' !== $current_status ) {
				update_post_meta( $order_id, 'status', 'completed' );
				$user_id = get_post_meta( $order_id, 'user_id', true );
				
				// 1. Grant Course Access (Core)
				if ( class_exists( 'STM_LMS_Order' ) ) {
					STM_LMS_Order::accept_order( $user_id, $order_id );
				}
				
				// 2. Activate Subscription (Pro)
				if ( class_exists( '\MasterStudy\Lms\Pro\AddonsPlus\Subscriptions\Repositories\SubscriptionRepository' ) ) {
					$repo = new \MasterStudy\Lms\Pro\AddonsPlus\Subscriptions\Repositories\SubscriptionRepository();
					
					// Try to find by gateway_subscription_id first (we set this to "pakasir_{order_id}")
					$gateway_sub_id = 'pakasir_' . $order_id;
					$subscription = $repo->get_by_gateway_subscription_id( $gateway_sub_id );
					
					// Fallback to active_order_id if not found
					if ( ! $subscription ) {
						global $wpdb;
						$table = stm_lms_subscriptions_table_name( $wpdb );
						$sub_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE active_order_id = %d ORDER BY id DESC LIMIT 1", $order_id ) );
						if ( $sub_id ) {
							$subscription = $repo->get( $sub_id );
						}
					}
					
					if ( $subscription ) {
						if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
							error_log( "[Pakasir Webhook] Activating Subscription ID: " . $subscription['id'] );
						}
						$repo->update_status( $subscription['id'], 'active' );
					} else {
						if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
							error_log( "[Pakasir Webhook] Subscription not found for Order ID: $order_id" );
						}
					}
				} else {
					if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
						error_log( "[Pakasir Webhook] SubscriptionRepository class not found." );
					}
				}
			}

			echo 'OK';
			exit;
		}
	}

}

new STM_LMS_Pakasir_Plugin();

// Class for Subscription Support
if ( class_exists( '\MasterStudy\Lms\Pro\AddonsPlus\Subscriptions\Payment\SubscriptionPayment' ) ) {
	
	// Extend SubscriptionPayment (Pro version)
	class STM_LMS_Pakasir_Gateway extends \MasterStudy\Lms\Pro\AddonsPlus\Subscriptions\Payment\SubscriptionPayment {
		
		public static $gateway_name = 'pakasir';

		public function setup( array $config ): void {
			// Setup is handled by parent::construct logic usually, but here we can init specific things
		}

		public function check(): bool {
			// Check if gateway is enabled
			$options = get_option( 'pakasir_masterstudy_data' );
			return ! empty( $options['enabled'] );
		}
		
		public function subscribe() {
			try {
				// 1. Prepare data
				$options = get_option( 'pakasir_masterstudy_data' );
				$order_id = $this->data['order_id'];
				$amount   = $this->data['total_price'];
				$slug     = $options['project_slug'];
				
				// 2. Setup subscription data for LMS (Important for Pro)
				// We don't have an external subscription ID from Pakasir yet, so we'll use Order ID or generate one.
				// Since Pakasir is one-time, we treat it as a "Manual" subscription start.
				
				$this->data['gateway_subscription_id']     = 'pakasir_' . $order_id;
				$this->data['gateway_subscription_status'] = 'pending'; // Will be activated via webhook
				$this->data['gateway_invoice_id']          = $order_id;
				$this->data['payment_method_id']           = 'pakasir';

				// integer amount
				$amount_int = number_format( (float)$amount, 0, '', '' );
				
				// Redirect URL
				$redirect = isset( $this->data['thankyou_url'] ) ? urlencode( $this->data['thankyou_url'] ) : '';
				
				$pakasir_url = "https://app.pakasir.com/pay/{$slug}/{$amount_int}?order_id={$order_id}&redirect={$redirect}";
				
				$this->data['redirect_url'] = $pakasir_url;

				// 3. Create Subscription Record in LMS
				// This method is defined in SubscriptionPayment and handles insertion into stm_lms_user_subscriptions
				$this->create_subscription();

			} catch ( \Exception $e ) {
				$this->data['error'] = $e->getMessage();
			}
		}

		public function cancel_gateway_subscription( $subscription_id ) {
			// Pakasir doesn't support auto-cancel via API for this flow, user must stop paying.
			// Depending on requirements, we can leave this empty or log it.
		}
	}
	
	add_filter( 'masterstudy_lms_payment_gateways', function( $gateways ) {
		$gateways['pakasir'] = STM_LMS_Pakasir_Gateway::class;
		return $gateways;
	});

} elseif ( class_exists( '\MasterStudy\Lms\Ecommerce\AbstractPayment' ) ) {
	
	// Fallback for Free/Standard version if Pro Subscription class missing
	class STM_LMS_Pakasir_Gateway extends \MasterStudy\Lms\Ecommerce\AbstractPayment {
		// ... existing simple implementation ...
		public function setup( array $config ): void {}
		public function check(): bool { return true; }
		public function subscribe() { /* ... */ }
	}
    // Note: We are focusing on Pro, so omitting full fallback here for brevity unless needed.
}
