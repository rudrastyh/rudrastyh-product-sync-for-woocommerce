<?php
/*
 Plugin name: Product Sync for WooCommerce
 Description: Allows you to sync products between standalone stores via the WooCommerce REST API
 Author: Misha Rudrastyh
 Author URI: https://rudrastyh.com
 Version: 2.0
 Requires Plugins: woocommerce
 Text domain: rudrastyh-product-sync-for-woocommerce
 License: GPL v2 or later
 License URI: http://www.gnu.org/licenses/gpl-2.0.html

 Copyright 2023-2026 Misha Rudrastyh ( https://rudrastyh.com )

 This program is free software; you can redistribute it and/or modify
 it under the terms of the GNU General Public License (Version 2 - GPLv2) as published by
 the Free Software Foundation.

 This program is distributed in the hope that it will be useful,
 but WITHOUT ANY WARRANTY; without even the implied warranty of
 MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 GNU General Public License for more details.

 You should have received a copy of the GNU General Public License
 along with this program; if not, write to the Free Software
 Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
*/

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Automattic\WooCommerce\Client' ) ) {
	require_once __DIR__ . '/includes/WooCommerce/Client.php';
	require_once __DIR__ . '/includes/WooCommerce/HttpClient/BasicAuth.php';
	require_once __DIR__ . '/includes/WooCommerce/HttpClient/HttpClient.php';
	require_once __DIR__ . '/includes/WooCommerce/HttpClient/HttpClientException.php';
	require_once __DIR__ . '/includes/WooCommerce/HttpClient/OAuth.php';
	require_once __DIR__ . '/includes/WooCommerce/HttpClient/Options.php';
	require_once __DIR__ . '/includes/WooCommerce/HttpClient/Request.php';
	require_once __DIR__ . '/includes/WooCommerce/HttpClient/Response.php';
}

use Automattic\WooCommerce\Client;

class PSFW_Product_Sync {

	const TAB = 'psfw-product-sync';
	const META_KEY = '_psfw_to_';

	public function __construct() {

		// Settings pages
		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'settings_tab' ), 25 );
		add_action( 'woocommerce_sections_' . self::TAB, array( $this, 'settings_sections' ), 25 );
		add_filter( 'woocommerce_settings_' . self::TAB, array( $this, 'settings_fields' ), 25 );
		add_action( 'woocommerce_settings_save_' . self::TAB, array( $this, 'settings_save' ), 25 );
		// Stores tab
		add_action( 'admin_enqueue_scripts', array( $this, 'scripts' ) );
		add_action( 'wp_ajax_psfw_addstore', array( $this, 'add_store' ) );
		add_action( 'wp_ajax_psfw_addstorewpmu', array( $this, 'add_store_wpmu' ) );
		add_action( 'wp_ajax_psfw_getstoreswpmu', array( $this, 'get_stores_async_wpmu' ) );
		add_action( 'wp_ajax_psfw_removestore', array( $this, 'remove_store' ) );
		// action links
		add_filter( 'plugin_action_links', array( $this, 'settings_link' ), 10, 2 );

		add_action( 'admin_menu', array( $this, 'metabox' ) );
		add_action( 'save_post', array( $this, 'save' ), 9999, 2 );
		add_action( 'before_delete_post', array( $this, 'delete_synced_product' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'sync_admin_notice' ) );
	}

	private function is_localhost_url( $url ) {

		$host = wp_parse_url( $url, PHP_URL_HOST );

		$localhost_hosts = array(
			'localhost',
			'127.0.0.1',
			'::1',
		);

		return in_array( strtolower( $host ), $localhost_hosts );

	}

	/************************************/
	/*    Store management functions    */
	/************************************/
	public function get_stores() {
		$stores = get_option( '_psfw_stores', array() );
		return $stores;
	}

	private function get_store_id( $store ) {
		$id = str_replace( array( 'https://', 'http://' ), '', $store[ 'url' ] );
		$id = sanitize_key( $id );
		return $id;
	}

	private function get_store_name( $store ) {
		return isset( $store[ 'name' ] ) && $store[ 'name' ] ? $store[ 'name' ] : str_replace( array( 'https://', 'http://' ), '', $store[ 'url' ] );
	}

	private function get_store( $store_id ) {
		$stores = $this->get_stores();
		foreach( $stores as $store ) {
			if( $this->get_store_id( $store ) === $store_id ) {
				return $store;
			}
		}
		return false;
	}


	/************************/
	/*    Settings pages    */
	/************************/
	// scripts and styles
	public function scripts() {

		$screen = get_current_screen();
		if( 'woocommerce_page_wc-settings' !== $screen->id ) {
			return;
		}

		wp_enqueue_style( 'psfw', plugin_dir_url( __FILE__ ) . 'assets/styles.css', '', filemtime( __DIR__ . '/assets/styles.css' ) );

		wp_register_script( 'psfw', plugin_dir_url( __FILE__ ) . 'assets/scripts.js', array( 'jquery' ), filemtime( __DIR__ . '/assets/scripts.js' ) );
		wp_localize_script(
			'psfw',
			'psfw_settings',
			array(
				'deleteStoreConfirmText' => __( 'Are you sure you want to remove this store from the list?', 'rudrastyh-product-sync-for-woocommerce' ),
				'nonce' => wp_create_nonce( 'stores-actions-' . get_current_user_id() ),
			)
		);
		wp_enqueue_script( 'psfw' );

	}

	// add a store with ajax
	public function add_store() {

		check_ajax_referer( 'stores-actions-' . get_current_user_id() );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( new WP_Error( 'forbidden', __( 'You are not allowed to manage connected stores.', 'rudrastyh-product-sync-for-woocommerce' ) ) );
		}

		// url in both cases
		$url = ! empty( $_POST[ 'url' ] ) ? untrailingslashit( sanitize_url( wp_unslash( $_POST[ 'url' ] ) ) ) : '';
		$consumer_key = ! empty( $_POST[ 'consumer_key' ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'consumer_key' ] ) ) : '';
		$consumer_secret = ! empty( $_POST[ 'consumer_secret' ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'consumer_secret' ] ) ) : '';
		if( is_multisite() && empty( $_POST['standalone'] ) ) {
			wp_send_json_error( new WP_Error( 'invalid_store_type', __( 'Please select a store within the network or choose an external store.', 'rudrastyh-product-sync-for-woocommerce' ) ) );
		}

		// validate required fields
		if( ! $url || ! $consumer_key || ! $consumer_secret ) {
			wp_send_json_error( new WP_Error( 'empty_fields', __( 'Please fill all the required fields', 'rudrastyh-product-sync-for-woocommerce' ) ) );
		}

		$stores = $this->get_stores();
		// before adding a new one let's check if it is already in the list
		if( count( $stores ) > 0 ) {
			wp_send_json_error( new WP_Error( 'pro_required', sprintf( __( 'Only one store is supported in the free version of the plugin. If you need to add more stores, please consider upgrading to the <a href="%s">Pro version</a>.', 'rudrastyh-product-sync-for-woocommerce' ), 'https://rudrastyh.com/plugins/simple-wordpress-crossposting' ) ) );
		}

		$not_added_err = new WP_Error(
			'not_added',
			sprintf(
				__( 'Store is not added. Please check that it has REST API turned on and also double check Store URL, Consumer Key and Consumer Secret fields.', 'rudrastyh-product-sync-for-woocommerce' ),
				'https://rudrastyh.com/support/site-is-not-added'
			)
		);

		$woocommerce = new Client( $url, $consumer_key, $consumer_secret, array( 'version' => 'wc/v3', 'timeout' => 30 ) );
		// let's check WooCommerce connection first
		try {
			$woocommerce->get( 'system_status' );
		} catch( Exception $error ) {
			wp_send_json_error( $not_added_err );
		}
		// ok, everything is great with the REST API, now let's try to get site name
		$request = wp_remote_get( "{$url}/wp-json", array( 'timeout' => 30 ) );

		if( is_wp_error( $request ) ) {
			wp_send_json_error(
				new WP_Error(
					$request->get_error_code(),
					sprintf(
						/* translators: error message text */
						__( 'Site is not added. %s. Please contact your server support to solve this issue.', 'rudrastyh-product-sync-for-woocommerce' ),
						$request->get_error_message()
					)
				)
			);
		}

		if( 'OK' !== wp_remote_retrieve_response_message( $request ) ) {
			wp_send_json_error( $not_added_err );
		}

		$body = json_decode( wp_remote_retrieve_body( $request ) );

		if( ! $body ) {
			wp_send_json_error( $not_added_err );
		}

		$store = array(
			'name' => $body->name,
			'url' => $url,
			'consumer_key' => $consumer_key,
			'consumer_secret' => $consumer_secret,
		);
		$stores[] = $store;

		update_option( '_psfw_stores', $stores );

		wp_send_json_success(
			array(
				'message' => __( 'Store added.', 'rudrastyh-product-sync-for-woocommerce' ),
				'tr' => '<tr class="psfw-store"><td>' . esc_html( ( empty( $store[ 'name' ] ) ? '&ndash;' : $store[ 'name' ] ) ) . '</td><td>' . str_replace( array( 'https://', 'http://' ), '', esc_url( $store[ 'url' ] ) ) . '</td><td><button class="components-button is-secondary is-compact psfw-remove-store">' . esc_html__( 'Remove this store', 'rudrastyh-product-sync-for-woocommerce' ) . '</button></td></tr>',
			)
		);

		die;
	}

	// Add a store from the current multisite network.
	public function add_store_wpmu() {
		check_ajax_referer( 'stores-actions-' . get_current_user_id() );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! is_multisite() ) {
			wp_send_json_error( new WP_Error( 'forbidden', __( 'You are not allowed to add this store.', 'rudrastyh-product-sync-for-woocommerce' ) ) );
		}
		$stores = $this->get_stores();
		if ( ! empty( $stores ) ) {
			wp_send_json_error( new WP_Error( 'pro_required', sprintf( __( 'Only one store is supported in the free version of the plugin. If you need to add more stores, please consider upgrading to the <a href="%s">Pro version</a>.', 'rudrastyh-product-sync-for-woocommerce' ), 'https://rudrastyh.com/plugins/simple-wordpress-crossposting' ) ) );
		}
		$blog_id = isset( $_POST['new_blog_id'] ) ? absint( $_POST['new_blog_id'] ) : 0;
		if ( ! $blog_id || $blog_id === get_current_blog_id() || ! get_site( $blog_id ) ) {
			wp_send_json_error( new WP_Error( 'invalid_site', __( 'Please select a valid store in this network.', 'rudrastyh-product-sync-for-woocommerce' ) ) );
		}
		$store = array( 'blog_id' => $blog_id, 'url' => get_blog_option( $blog_id, 'siteurl' ), 'name' => get_blog_option( $blog_id, 'blogname' ) );
		if ( ! $store['url'] ) {
			wp_send_json_error( new WP_Error( 'invalid_site', __( 'The selected store could not be found.', 'rudrastyh-product-sync-for-woocommerce' ) ) );
		}
		$stores[] = $store;
		update_option( '_psfw_stores', $stores );
		wp_send_json_success( array( 'message' => __( 'Store added.', 'rudrastyh-product-sync-for-woocommerce' ), 'tr' => $this->store_tr( $store ) ) );
	}

	public function get_stores_async_wpmu() {
		check_ajax_referer( 'stores-actions-' . get_current_user_id() );
		if ( ! current_user_can( 'manage_woocommerce' ) || ! is_multisite() ) {
			wp_send_json_error( array() );
		}
		$search = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		$results = array();
		$sites = get_sites( array( 'search' => $search, 'site__not_in' => array( get_current_blog_id() ), 'archived' => 0, 'deleted' => 0, 'spam' => 0, 'number' => 50 ) );
		foreach ( $sites as $site ) {
			$results[] = array( 'id' => (int) $site->blog_id, 'text' => get_blog_option( $site->blog_id, 'blogname' ) );
		}
		wp_send_json_success( $results );
	}

	// remove store
	public function remove_store() {

		check_ajax_referer( 'stores-actions-' . get_current_user_id() );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( new WP_Error( 'forbidden', __( 'You are not allowed to manage connected stores.', 'rudrastyh-product-sync-for-woocommerce' ) ) );
		}

		$stores = $this->get_stores();

		$blog_id = isset( $_POST['blog_id'] ) ? absint( $_POST['blog_id'] ) : 0;
		$stores = array_filter( $stores, function( $store ) use ( $blog_id ) {
			if ( $blog_id ) return (int) ( $store['blog_id'] ?? 0 ) !== $blog_id;
			$url = isset( $_POST[ 'url' ] ) ? str_replace( array( 'https://', 'http://' ), '', sanitize_url( wp_unslash( $_POST[ 'url' ] ) ) ) : '';
			return $url !== str_replace( array( 'https://', 'http://' ), '', $store[ 'url' ] );
		} );

		update_option( '_psfw_stores', $stores );

		wp_send_json_success(
			array(
				'message' => __( 'No stores have been added yet.', 'rudrastyh-product-sync-for-woocommerce' ),
			)
		);

	}

	private function store_tr( $store ) {
		$blog_id = isset( $store['blog_id'] ) ? (int) $store['blog_id'] : 0;
		$url = isset( $store['url'] ) ? $store['url'] : '';
		$name = isset( $store['name'] ) && $store['name'] ? $store['name'] : '–';
		$remove_data = $blog_id ? ' data-blog-id="' . esc_attr( $blog_id ) . '"' : '';
		return '<tr class="psfw-store"><td>' . esc_html( $name ) . '</td><td>' . esc_html( preg_replace( '#^https?://#', '', $url ) ) . '</td><td><button' . $remove_data . ' class="components-button is-secondary psfw-remove-store is-compact">' . esc_html__( 'Remove this store', 'rudrastyh-product-sync-for-woocommerce' ) . '</button></td></tr>';
	}

	// settings tab
	public function settings_tab( $tabs ) {

		$tabs = array_slice( $tabs, 0, 2, true )
		+ array(
			self::TAB => __( 'Product Sync', 'rudrastyh-product-sync-for-woocommerce' ),
		)
		+ array_slice( $tabs, 2, null, true );

		return $tabs;

	}

	// settings sections
	public function settings_sections() {

		global $current_section;

		$sections = array(
			''        => __( 'General', 'rudrastyh-product-sync-for-woocommerce' ),
			'stores'  => __( 'Stores', 'rudrastyh-product-sync-for-woocommerce' ),
			'fields'  => __( 'Fields', 'rudrastyh-product-sync-for-woocommerce' ),
		);

		echo '<ul class="subsubsub">';

		foreach( $sections as $id => $label ) {

			printf(
				'<li><a href="%s" %s>%s</a> %s </li>',
				esc_html(
					add_query_arg(
						array(
							'page' => 'wc-settings',
							'tab' => self::TAB,
							'section' => $id,
						),
						admin_url( 'admin.php' )
					)
				),
				$current_section === $id ? 'class="current"' : '',
				esc_html( $label ),
				'fields' === $id ? '' : '|'
			);

		}

		echo '</ul><br class="clear" />';

	}

	// fields
	public function settings_fields() {

		global $current_section, $hide_save_button;

		$excluded_fields = get_option( '_psfw_excluded_fields', array() );

		if( 'stores' === $current_section ) {
			// hide the standard save button
			$hide_save_button = true;
			?>
				<h2><?php esc_html_e( 'Add Store', 'rudrastyh-product-sync-for-woocommerce' ) ?></h2>

				<!-- add store form -->
				<div class="psfw-add-store form-wrap">
					<?php if ( is_multisite() ) : ?>
						<div class="form-field">
							<label><input type="checkbox" id="psfw_standalone_store" /> <?php esc_html_e( 'Store is located outside this multisite network', 'rudrastyh-product-sync-for-woocommerce' ) ?></label>
						</div>
						<div class="psfw-network-store">
							<div class="form-field"><select id="psfw_new_blog_id" class="psfw-select-site" data-site-not-in="<?php echo esc_attr( get_current_blog_id() ); ?>" data-placeholder="<?php esc_attr_e( 'Select a store...', 'rudrastyh-product-sync-for-woocommerce' ); ?>"></select></div>
							<button type="button" id="psfw_add_network_store" class="components-button is-primary is-compact"><?php esc_html_e( 'Add store', 'rudrastyh-product-sync-for-woocommerce' ) ?></button>
						</div>
					<?php endif; ?>
					<div class="psfw-standalone-store"<?php echo is_multisite() ? ' style="display:none"' : ''; ?>>
					<div>
						<div class="form-field">
							<label for="store_url"><?php esc_html_e( 'Store URL', 'rudrastyh-product-sync-for-woocommerce' ) ?></label>
							<input type="text" size="35" id="store_url" name="store_url" class="input" aria-required="true" placeholder="https://" />
						</div>
						<div class="form-field">
							<label for="consumer_key"><?php esc_html_e( 'Consumer Key', 'rudrastyh-product-sync-for-woocommerce' ) ?></label>
							<input type="text" size="35" id="consumer_key" name="consumer_key" class="input" aria-required="true" placeholder="ck_" />
							<p class="description"><?php echo sprintf( __( '<a href="%s" target="_blank">Read here</a> where to get the Consumer Key and Consumer Secret.', 'rudrastyh-product-sync-for-woocommerce' ), 'https://rudrastyh.com/woocommerce/rest-api-create-update-remove-products.html#rest_api_keys' ) ?></p>
						</div>
						<div class="form-field">
							<label for="consumer_secret"><?php esc_html_e( 'Consumer Secret', 'rudrastyh-product-sync-for-woocommerce' ) ?></label>
							<input type="text" size="35" id="consumer_secret" name="consumer_secret" class="input" aria-required="true" placeholder="cs_" />
						</div>
						<button type="button" id="psfw_add_new_store" disabled class="components-button is-primary is-compact"><?php esc_html_e( 'Add store', 'rudrastyh-product-sync-for-woocommerce' ) ?></button>
					</div>
					</div>
				</div>
				<!-- notices -->
				<div id="psfw-stores-notices"></div>
				<!-- table with stores -->
				<h2><?php esc_html_e( 'Stores', 'rudrastyh-product-sync-for-woocommerce' ) ?></h2>
				<div class="psfw-stores-table">
					<table class="wp-list-table widefat fixed striped table-view-list">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Name', 'rudrastyh-product-sync-for-woocommerce' ) ?></th>
								<th scope="col"><?php esc_html_e( 'URL', 'rudrastyh-product-sync-for-woocommerce' ) ?></th>
								<th scope="col">&nbsp;</th>
							</tr>
						</thead>

						<tbody id="the-list">
							<?php
								$stores = $this->get_stores();
								if( $stores ) {
									foreach( $stores as $store ) {
										?>
											<?php echo $this->store_tr( $store ); ?>
										<?php
									}
								} else {
									?><tr><td colspan="3"><?php esc_html_e( 'Add stores where the orders are going to be synced to.', 'rudrastyh-product-sync-for-woocommerce' ) ?></td></tr><?php
								}
							?>
						</tbody>
						<tfoot>
							<tr>
								<th scope="col"><?php esc_html_e( 'Name', 'rudrastyh-product-sync-for-woocommerce' ) ?></th>
								<th scope="col"><?php esc_html_e( 'URL', 'rudrastyh-product-sync-for-woocommerce' ) ?></th>
								<th scope="col">&nbsp;</th>
							</tr>
						</tfoot>
					</table>
				</div>
			<?php
		} elseif( 'fields' === $current_section ) {

			?><h2><?php esc_html_e( 'Fields', 'rudrastyh-product-sync-for-woocommerce' ) ?></h2><?php

          $product_fields = array(
            // General
            array(
              'title' => '',
              'fields' => array(
                'name' => array( 'label' => __( 'Product name', 'woocommerce' ) ),
                'slug' => array( 'label' => __( 'Slug' ) ),
				'date' => array( 'label' => __( 'Date' ), 'description' => esc_html__( 'Includes both the creation date and the last modified date.', 'rudrastyh-product-sync-for-woocommerce' ) ),
                'status' => array( 'label' => __( 'Status' ), 'description' => esc_html__( 'If product statuses aren’t syncing, all new products are going to be created as drafts.', 'rudrastyh-product-sync-for-woocommerce' ) ),
                'featured' => array( 'label' => __( 'Featured', 'woocommerce' ) ),
                'catalog_visibility' => array( 'label' => rtrim( __( 'Catalog visibility:', 'woocommerce' ), ':' ) ),
                'description' => array( 'label' => __( 'Product description', 'woocommerce' ) ),
                'short_description' => array( 'label' => __( 'Product short description', 'woocommerce' ) ),
                'image_id' => array( 'label' => __( 'Product image', 'woocommerce' ) ),
                'gallery_image_ids' => array( 'label' => __( 'Product gallery', 'woocommerce' ) ),
                'category_ids' => array( 'label' => __( 'Product categories', 'woocommerce' ) ),
                'tag_ids' => array( 'label' => __( 'Product tags', 'woocommerce' ) ),
                'brand_ids' => array( 'label' => __( 'Product brands', 'woocommerce' ) ),
              )
            ),
            // Prices
            array(
              'title' => __( 'Price', 'woocommerce' ),
              'fields' => array(
                'regular_price' => array( 'label' => __( 'Regular price', 'woocommerce' ) ),
                'sale_price' => array( 'label' => __( 'Sale price', 'woocommerce' ) ),
                'sale_price_dates' => array( 'label' => __( 'Sale price dates', 'woocommerce' ) ),
              )
            ),
            // Inventory
            array(
              'title' => __( 'Inventory', 'woocommerce' ),
              'fields' => array(
                'sku' => array( 'label' => __( 'SKU', 'woocommerce' ) ),
                'global_unique_id' => array( 'label' => __( 'GTIN, UPC, EAN, or ISBN', 'woocommerce' ) ),
                'stock' => array( 'label' => __( 'Stock', 'woocommerce' ), 'description' => esc_html__( 'This option manages “Stock status”, “Stock management”, “Stock quantity”, “Allow backorders” and “Low stock threshold”.', 'rudrastyh-product-sync-for-woocommerce' ), 'pro' => true ),
                'sold_individually' => array( 'label' => __( 'Sold individually', 'woocommerce' ) ),
              )
            ),
            // Shipping
            array(
              'title' => __( 'Shipping', 'woocommerce' ),
              'fields' => array(
                'weight' => array( 'label' => __( 'Weight', 'woocommerce' ) ),
                'dimensions' => array( 'label' => __( 'Dimensions', 'woocommerce' ) ),
                'shipping_class' => array( 'label' => __( 'Shipping class', 'woocommerce' ) ),
              )
            ),
            // Linked products
            array(
              'title' => __( 'Linked products', 'woocommerce' ),
              'fields' => array(
                'upsell_ids' => array( 'label' => __( 'Upsells', 'woocommerce' ) ),
                'cross_sell_ids' => array( 'label' => __( 'Cross-sells', 'woocommerce' ) ),
              )
            ),
            // Attributes
            array(
              'title' => __( 'Attributes', 'woocommerce' ),
              'fields' => array(
                'attributes' => array( 'label' => __( 'Product attributes', 'woocommerce' ) ),
              )
            ),
            // Variations
            array(
              'title' => __( 'Variations', 'woocommerce' ),
              'fields' => array(
                'variations' => array( 'label' => __( 'Variations', 'woocommerce' ) ),
                'default_attributes' => array( 'label' => ucfirst( strtolower( __( 'Default Form Values', 'woocommerce' ) ) ) ),
              )
            ),
            // Advanced
            array(
              'title' => __( 'Advanced', 'woocommerce' ),
              'fields' => array(
                'purchase_note' => array( 'label' => __( 'Purchase note', 'woocommerce' ) ),
                'menu_order' => array( 'label' => __( 'Menu order', 'woocommerce' ) ),
                'enable_reviews' => array( 'label' => __( 'Enable reviews', 'woocommerce' ) ),
              )
            ),
          );

          foreach( $product_fields as $product_fields_section ) {

            // echo title if needed
            if( $product_fields_section[ 'title' ] ) {
              ?><h3><?php echo esc_html( $product_fields_section[ 'title' ] ) ?></h3><?php
            }

            ?><table class="form-table psfw-fields-table"><?php
              foreach( $product_fields_section[ 'fields' ] as $id => $field ) :
                ?>
                  <tr valign="top">
                    <th scope="row"><label for="ps_fields_<?php echo esc_attr( $id ) ?>"><?php echo esc_html( $field[ 'label' ] ) ?></label></th>
					<td>
						<!-- Pro version placeholder -->
						<?php if( isset( $field[ 'pro' ] ) && $field[ 'pro' ] ) : ?>
							<select id="ps_fields_<?php echo esc_attr( $id ) ?>" class="wc-enhanced-select">
								<option value=""><?php _e( 'Yes' ) ?></option>
								<option value="no" disabled="disabled"><?php _e( 'No' ) ?></option>
							</select>
							<?php echo ! empty( $field[ 'description' ] ) ? '<p class="description">(<a href="https://rudrastyh.com/plugins/simple-wordpress-crossposting">Pro</a>) ' . esc_html( $field[ 'description' ] ) . '</p>' : '' ?>
						<?php else : ?>
							<select id="ps_fields_<?php echo esc_attr( $id ) ?>" name="excluded_fields[<?php echo esc_attr( $id ) ?>]" class="wc-enhanced-select">
								<option value=""><?php _e( 'Yes' ) ?></option>
								<option value="no"<?php if( in_array( $id, $excluded_fields ) ) { echo ' selected="selected"'; } ?>><?php _e( 'No' ) ?></option>
							</select>
							<?php echo ! empty( $field[ 'description' ] ) ? '<p class="description">' . esc_html( $field[ 'description' ] ) . '</p>' : '' ?>
						<?php endif; ?>
					</td>
                  </tr>
                <?php
              endforeach;
            ?></table><?php

          }
 
		} else {

      $default_product_statuses = array( 'publish', 'future', 'draft', 'private' );
      $post_stati = get_post_stati( array(), 'objects' );
      $product_statuses = array();

      foreach( $default_product_statuses as $name ) {
        if( array_key_exists( $name, $post_stati ) ) {
          $product_statuses[ $name ] = $post_stati[ $name ]->label;
        }
      }
      //print_r( $order_statuses );
      $allowed_product_statuses = get_option( '_psfw_allowed_statuses', array( 'publish' ) );
			?>
				<h2><?php esc_html_e( 'Product Sync Settings', 'rudrastyh-product-sync-for-woocommerce' ) ?></h2>
				<table class="form-table">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Allowed product statuses', 'rudrastyh-product-sync-for-woocommerce' ) ?></th>
							<td class="forminp forminp-checkbox">
								<fieldset>
									<?php foreach( $product_statuses as $name => $label ) : ?>
										<label>
											<input name="allowed_product_statuses[]" type="checkbox" <?php echo in_array( $name, $allowed_product_statuses ) ? 'checked="checked"' : '' ?> value="<?php echo esc_attr( $name ) ?>">&nbsp;<?php echo esc_html( $label ) ?>
										</label><br />
									<?php endforeach ?>
								</fieldset>
								<p class="description"><?php esc_html_e( 'Select product statuses that should be synced with the connected stores.', 'rudrastyh-product-sync-for-woocommerce' ) ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Product deletion', 'rudrastyh-product-sync-for-woocommerce' ) ?></th>
							<td>
								<label>
									<input type="checkbox" name="handle_deletion"<?php checked( 'yes', get_option( '_psfw_handle_deletion' ) ) ?>>&nbsp;<?php esc_html_e( 'Yes', 'rudrastyh-product-sync-for-woocommerce' ) ?>
								</label>
								<p class="description"><?php esc_html_e( 'By default, the plugin syncs only product updates, but with this option enabled, when you delete a product, its synced copy will be deleted as well.', 'rudrastyh-product-sync-for-woocommerce' ) ?></p>
							</td>
						</tr>
						<tr valign="top">
							<th scope="row"><?php esc_html_e( 'Auto mode', 'rudrastyh-product-sync-for-woocommerce' ) ?></th>
							<td>
								<label><input type="checkbox" name="is_auto_mode" disabled="disabled">&nbsp;<?php esc_html_e( 'Yes', 'rudrastyh-product-sync-for-woocommerce' ) ?></label>
								<p class="description">(<a href="https://rudrastyh.com/plugins/simple-wordpress-crossposting">Pro</a>) <?php esc_html_e( 'With this option enabled the plugin will sync products automatically to all connected stores.', 'rudrastyh-product-sync-for-woocommerce' ) ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="connection_type"><?php esc_html_e( 'Product connection type', 'rudrastyh-product-sync-for-woocommerce' ) ?></label></th>
							<td>
								<select id="connection_type" class="wc-enhanced-select">
            						<option value="" disabled="disabled"><?php esc_html_e( 'Meta field', 'rudrastyh-product-sync-for-woocommerce' ) ?></option>
									<option value="sku" selected="selected"><?php esc_html_e( 'SKU', 'rudrastyh-product-sync-for-woocommerce' ) ?></option>
								</select>
								<p class="description">(<a href="https://rudrastyh.com/plugins/simple-wordpress-crossposting">Pro</a>) <?php esc_html_e( 'Meta fields are faster and work in most cases but if you need a more accurate connection use SKU.', 'rudrastyh-product-sync-for-woocommerce' ) ?></p>
							</td>
						</tr>
					</tbody>
				</table>
			<?php

		}

	}

	// saving settings
	public function settings_save() {

		$section = ! empty( $_GET[ 'section' ] ) ? sanitize_text_field( wp_unslash( $_GET[ 'section' ] ) ) : 'general';

		if( 'general' === $section ) {
			// allowed statuses
			$allowed_product_statuses = isset( $_REQUEST[ 'allowed_product_statuses' ] ) && is_array( $_REQUEST[ 'allowed_product_statuses' ] ) ? array_map( 'sanitize_text_field', $_REQUEST[ 'allowed_product_statuses' ] ) : array();
			update_option( '_psfw_allowed_statuses', $allowed_product_statuses );

			// deletion
			$handle_deletion = ! empty( $_POST[ 'handle_deletion' ] ) && 'on' == $_POST[ 'handle_deletion' ] ? 'yes' : 'no';
			update_option( '_psfw_handle_deletion', $handle_deletion );

		}

		if( 'fields' === $section ) {
			// woo fields
			$excluded_fields = array();
			if( ! empty( $_POST[ 'excluded_fields' ] ) && is_array( $_POST[ 'excluded_fields' ] ) ) {
				foreach( $_POST[ 'excluded_fields' ] as $key => $value ) {
				if( 'no' === $value ) {
					$excluded_fields[] = sanitize_text_field( $key );
				}
				}
			}
			update_option( '_psfw_excluded_fields', $excluded_fields );
		}

	}

	// quick settings link
	public function settings_link( $links, $plugin_file_name ){

		if( strpos( $plugin_file_name, basename(__FILE__) ) ) {
			array_unshift(
				$links,
				sprintf(
					'<a href="https://rudrastyh.com/plugins/simple-wordpress-crossposting">%s</a>',
					esc_html__( 'Upgrade to Pro', 'rudrastyh-product-sync-for-woocommerce' )
				),
				sprintf(
					'<a href="%s">%s</a>',
					add_query_arg(
						array(
							'page' => 'wc-settings',
							'tab' => self::TAB,
						),
						'admin.php'
					),
					esc_html__( 'Settings', 'rudrastyh-product-sync-for-woocommerce' )
				)
			);
		}

		return $links;

	}

	public function metabox() {

		// no crossposting if no sites has been added
		if( ! $this->get_stores() ) {
			return;
		}

		add_meta_box(
			'psfw_metabox',
			__( 'Sync product to', 'rudrastyh-product-sync-for-woocommerce' ),
			array( $this, 'metabox_callback' ),
			'product',
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);

	}

	public function metabox_callback( $post ) {

		$stores = $this->get_stores();

		if( ! $stores || ! is_array( $stores ) ) {
			return;
		}

		wp_nonce_field( 'psfw-metabox-check', 'psfw_custom_nonce' );

		echo '<ul>';
//	print_r($stores);
		foreach( $stores as $store ) {
			?><li><label><input type="checkbox" name="<?php echo esc_attr( self::META_KEY . $this->get_store_id( $store ) ) ?>"<?php checked( true, get_post_meta( $post->ID, self::META_KEY . $this->get_store_id( $store ), true ) ) ?> /> <?php echo esc_html( $this->get_store_name( $store ) ) ?></label></li><?php
		}
		echo '</ul>';

	}

	public function save( $post_id, $post ) {

		// regular checks
		if( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if( 'product' !== $post->post_type ) {
			return;
		}

		// Only set for specific statuses
		$allowed_product_statuses = ( $allowed_product_statuses = get_option( '_psfw_allowed_statuses' ) ) ? $allowed_product_statuses : array( 'publish' );
		if ( ! in_array( $post->post_status, $allowed_product_statuses ) ) {
			return;
		}

		$allowed_stores = $this->get_stores();

		if( isset( $_POST[ 'action' ] ) && 'editpost' == $_POST[ 'action' ] ) {

			$stores = array();
			$nonce = isset( $_POST[ 'psfw_custom_nonce' ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'psfw_custom_nonce' ] ) ) : '';

			if( wp_verify_nonce( $nonce, 'psfw-metabox-check' ) ) {
				$product = wc_get_product( $post_id );
				$has_sku = $product && '' !== trim( (string) $product->get_sku() );
				foreach( $allowed_stores as $store ) {
					$id = $this->get_store_id( $store ); // we get it from url you know
					if( isset( $_POST[ self::META_KEY . $id ] ) && $_POST[ self::META_KEY . $id ] ) {
						if ( $has_sku ) {
							$stores[] = $store;
							update_post_meta( $post_id, self::META_KEY . $id, true );
						} else {
							update_post_meta( $post_id, self::META_KEY . $id, false );
							$this->queue_sync_notice();
						}
					} else {
						update_post_meta( $post_id, self::META_KEY . $id, false );
					}
				}
			} else {
				$product = wc_get_product( $post_id );
				$has_sku = $product && '' !== trim( (string) $product->get_sku() );
				foreach( $allowed_stores as $store ) {
					if( true == get_post_meta( $post_id, self::META_KEY . $this->get_store_id( $store ), true ) && $has_sku ) {
						$stores[] = $store;
					} elseif ( ! $has_sku && true == get_post_meta( $post_id, self::META_KEY . $this->get_store_id( $store ), true ) ) {
						update_post_meta( $post_id, self::META_KEY . $this->get_store_id( $store ), false );
						$this->queue_sync_notice();
					}
				}
			}


			if ( ! empty( $stores[0]['blog_id'] ) ) {
				$this->sync_product_wpmu( $post_id, $stores[0] );
			} else {
				$this->sync_product( $post_id, $stores );
			}

		}

	}

	private function queue_sync_notice() {
		set_transient( 'psfw_sync_sku_notice_' . get_current_user_id(), true, 2 * MINUTE_IN_SECONDS );
	}

	public function sync_admin_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'product', 'edit-product' ), true ) || ! get_transient( 'psfw_sync_sku_notice_' . get_current_user_id() ) ) return;
		delete_transient( 'psfw_sync_sku_notice_' . get_current_user_id() );
		printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html__( 'This product was not synced because it has no SKU. Add an SKU and save the product to sync it.', 'rudrastyh-product-sync-for-woocommerce' ) );
	}

	/** Delete destination copies when a source product is permanently deleted. */
	public function delete_synced_product( $post_id, $post ) {

		if ( ! $post || 'product' !== $post->post_type || 'yes' !== get_option( '_psfw_handle_deletion' ) ) {
			return;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product || ! $product->get_sku() ) {
			return;
		}

		foreach ( $this->get_stores() as $store ) {
			$store_id = $this->get_store_id( $store );
			if ( ! get_post_meta( $post_id, self::META_KEY . $store_id, true ) ) {
				continue;
			}

			if ( ! empty( $store['blog_id'] ) ) {
				$this->delete_synced_product_wpmu( $product, $store );
				continue;
			}
			try {
				$woocommerce = new Client( $store['url'], $store['consumer_key'], $store['consumer_secret'], array( 'version' => 'wc/v3', 'timeout' => 30 ) );
				$remote_product_id = $this->is_synced_product( $product, $store, $woocommerce );
				if ( $remote_product_id ) {
					$woocommerce->delete( "products/{$remote_product_id}", array( 'force' => true ) );
				}
			} catch ( Exception $error ) {}
		}
	}

	/** Sync a product to another site in this multisite network using WooCommerce CRUD. */
	public function sync_product_wpmu( $product_id, $store ) {
		$source = wc_get_product( $product_id );
		if ( ! $source || ! $source->get_sku() || empty( $store['blog_id'] ) ) return false;
		$store_id = $this->get_store_id( $store );
		$excluded = (array) get_option( '_psfw_excluded_fields', array() );
		$source_data = $this->get_wpmu_product_data( $source, $excluded );
		$linked_skus = $this->get_wpmu_linked_skus( $source, $excluded );
		$variation_data = array();
		if ( $source->is_type( 'variable' ) && ! in_array( 'variations', $excluded, true ) ) {
			foreach ( $source->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( $variation && $variation->get_sku() ) $variation_data[] = $this->get_wpmu_product_data( $variation, $excluded );
			}
		}

		$switched = switch_to_blog( (int) $store['blog_id'] );
		$destination_id = 0;
		try {
			$matches = wc_get_products( array( 'sku' => $source->get_sku(), 'limit' => 1, 'return' => 'objects' ) );
			$destination = $matches ? $matches[0] : $this->new_wpmu_product( $source->get_type() );
			if ( ! $destination ) return false;
			$this->apply_wpmu_product_data( $destination, $source_data, $excluded );
			$destination->save();
			$this->sync_wpmu_product_brands( $destination->get_id(), $source_data['brands'], $excluded );
			$this->sync_wpmu_linked_products( $destination, $linked_skus, $excluded );
			$destination_id = $destination->get_id();
			if ( $source->is_type( 'variable' ) && $variation_data ) {
				$this->sync_wpmu_variations( $destination, $variation_data, $excluded );
			}
		} finally {
			if ( $switched ) restore_current_blog();
		}
		if ( $destination_id ) update_post_meta( $product_id, self::META_KEY . $store_id, true );
		return $destination_id ? $destination_id : false;
	}

	private function new_wpmu_product( $type ) {
		$classes = array( 'simple' => 'WC_Product_Simple', 'variable' => 'WC_Product_Variable', 'grouped' => 'WC_Product_Grouped', 'external' => 'WC_Product_External' );
		$class = isset( $classes[ $type ] ) ? $classes[ $type ] : 'WC_Product_Simple';
		return class_exists( $class ) ? new $class() : false;
	}

	/** Snapshot only the core data fields supported by the REST sync path. */
	private function get_wpmu_product_data( $product, $excluded ) {
		$data = array( 'type' => $product->get_type(), 'name' => $product->get_name(), 'slug' => $product->get_slug(), 'description' => $product->get_description(), 'short_description' => $product->get_short_description(), 'status' => $product->get_status(), 'sku' => $product->get_sku(), 'global_unique_id' => method_exists( $product, 'get_global_unique_id' ) ? $product->get_global_unique_id() : '', 'featured' => $product->get_featured(), 'catalog_visibility' => $product->get_catalog_visibility(), 'sold_individually' => $product->get_sold_individually(), 'purchase_note' => $product->get_purchase_note(), 'menu_order' => $product->get_menu_order(), 'reviews_allowed' => $product->get_reviews_allowed(), 'virtual' => $product->is_virtual(), 'downloadable' => $product->is_downloadable(), 'download_limit' => $product->get_download_limit(), 'download_expiry' => $product->get_download_expiry(), 'downloads' => array(), 'regular_price' => $product->get_regular_price(), 'sale_price' => $product->get_sale_price(), 'date_on_sale_from' => $product->get_date_on_sale_from(), 'date_on_sale_to' => $product->get_date_on_sale_to(), 'manage_stock' => $product->get_manage_stock(), 'stock_quantity' => $product->get_stock_quantity(), 'backorders' => $product->get_backorders(), 'low_stock_amount' => $product->get_low_stock_amount(), 'stock_status' => $product->get_stock_status(), 'weight' => $product->get_weight(), 'length' => $product->get_length(), 'width' => $product->get_width(), 'height' => $product->get_height(), 'shipping_class' => $product->get_shipping_class(), 'categories' => array(), 'tags' => array(), 'brands' => array(), 'attributes' => array(), 'variation_attributes' => $product->is_type( 'variation' ) ? $product->get_attributes() : array(), 'default_attributes' => $product->get_default_attributes(), 'date_created' => $product->get_date_created(), 'date_modified' => $product->get_date_modified(), 'image_data' => false, 'gallery_images' => array() );
		foreach ( $product->is_type( 'variation' ) ? array() : $product->get_attributes() as $attribute ) {
			$options = array();
			foreach ( $attribute->get_options() as $option ) {
				if ( $attribute->is_taxonomy() ) { $term = get_term( $option, $attribute->get_name() ); if ( $term && ! is_wp_error( $term ) ) $options[] = array( 'name' => $term->name, 'slug' => $term->slug ); }
				else $options[] = $option;
			}
			$attribute_data = array( 'name' => $attribute->get_name(), 'options' => $options, 'position' => $attribute->get_position(), 'visible' => $attribute->get_visible(), 'variation' => $attribute->get_variation(), 'taxonomy' => $attribute->is_taxonomy() );
			if ( $attribute->is_taxonomy() ) {
				$source_attribute = wc_get_attribute( $attribute->get_id() );
				$attribute_data['label'] = $source_attribute ? $source_attribute->name : wc_attribute_label( $attribute->get_name() );
				$attribute_data['type'] = $source_attribute ? $source_attribute->type : 'select';
				$attribute_data['orderby'] = $source_attribute ? $source_attribute->order_by : 'menu_order';
				$attribute_data['has_archives'] = $source_attribute ? $source_attribute->has_archives : false;
			}
			$data['attributes'][] = $attribute_data;
		}
		foreach ( array( 'category_ids' => 'categories', 'tag_ids' => 'tags' ) as $field => $key ) {
			if ( in_array( $field, $excluded, true ) ) continue;
			$taxonomy = 'category_ids' === $field ? 'product_cat' : 'product_tag';
			foreach ( 'category_ids' === $field ? $product->get_category_ids() : $product->get_tag_ids() as $term_id ) {
				$term = get_term( $term_id, $taxonomy );
				if ( $term && ! is_wp_error( $term ) ) $data[ $key ][] = array( 'name' => $term->name, 'slug' => $term->slug );
			}
		}
		if ( taxonomy_exists( 'product_brand' ) && ! in_array( 'brand_ids', $excluded, true ) ) {
			$brand_ids = wp_get_object_terms( $product->get_id(), 'product_brand', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $brand_ids ) ) {
				foreach ( $brand_ids as $brand_id ) {
					$brand = get_term( $brand_id, 'product_brand' );
					if ( $brand && ! is_wp_error( $brand ) ) $data['brands'][] = array( 'name' => $brand->name, 'slug' => $brand->slug );
				}
			}
		}
		if ( ! in_array( 'image_id', $excluded, true ) && $product->get_image_id() ) $data['image_data'] = $this->prepare_wpmu_attachment_data( $product->get_image_id() );
		if ( ! in_array( 'gallery_image_ids', $excluded, true ) ) foreach ( $product->get_gallery_image_ids() as $image_id ) { $image_data = $this->prepare_wpmu_attachment_data( $image_id ); if ( $image_data ) $data['gallery_images'][] = $image_data; }
		foreach ( $product->get_downloads() as $download ) $data['downloads'][] = array( 'name' => $download->get_name(), 'file' => $download->get_file() );
		return $data;
	}

	private function apply_wpmu_product_data( $destination, $data, $excluded ) {
		$map = array( 'name' => 'name', 'slug' => 'slug', 'description' => 'description', 'short_description' => 'short_description', 'status' => 'status', 'sku' => 'sku', 'featured' => 'featured', 'catalog_visibility' => 'catalog_visibility', 'sold_individually' => 'sold_individually', 'purchase_note' => 'purchase_note', 'menu_order' => 'menu_order', 'reviews_allowed' => 'reviews_allowed', 'virtual' => 'virtual', 'downloadable' => 'downloadable', 'download_limit' => 'download_limit', 'download_expiry' => 'download_expiry', 'downloads' => 'downloads', 'regular_price' => 'regular_price', 'sale_price' => 'sale_price', 'date_on_sale_from' => 'date_on_sale_from', 'date_on_sale_to' => 'date_on_sale_to', 'manage_stock' => 'manage_stock', 'stock_quantity' => 'stock_quantity', 'backorders' => 'backorders', 'low_stock_amount' => 'low_stock_amount', 'stock_status' => 'stock_status', 'weight' => 'weight', 'length' => 'length', 'width' => 'width', 'height' => 'height', 'shipping_class' => 'shipping_class', 'global_unique_id' => 'global_unique_id' );
		foreach ( $map as $key => $setter ) {
			$excluded_key = in_array( $key, array( 'regular_price', 'sale_price' ), true ) ? 'regular_price' : $key;
			if ( in_array( $excluded_key, $excluded, true ) || ( in_array( $key, array( 'date_on_sale_from', 'date_on_sale_to' ), true ) && in_array( 'sale_price_dates', $excluded, true ) ) || ( in_array( $key, array( 'manage_stock', 'stock_quantity', 'backorders', 'low_stock_amount', 'stock_status' ), true ) && in_array( 'stock', $excluded, true ) ) || ( in_array( $key, array( 'length', 'width', 'height' ), true ) && in_array( 'dimensions', $excluded, true ) ) ) continue;
			$method = 'set_' . $setter;
			if ( is_callable( array( $destination, $method ) ) ) $destination->$method( $data[ $key ] );
		}
		if ( ! in_array( 'date', $excluded, true ) ) {
			if ( $data['date_created'] ) $destination->set_date_created( $data['date_created'] );
			if ( $data['date_modified'] ) $destination->set_date_modified( $data['date_modified'] );
		}
		$is_variation = 'variation' === $data['type'];
		if ( $is_variation ) {
			$parent = wc_get_product( $destination->get_parent_id() );
			$variation_attributes = $this->filter_wpmu_variation_attributes( $data['variation_attributes'], $parent );
			$destination->set_attributes( $variation_attributes );
		}
		foreach ( array( 'categories' => array( 'product_cat', 'category_ids' ), 'tags' => array( 'product_tag', 'tag_ids' ) ) as $key => $taxonomy_data ) {
			$taxonomy = $taxonomy_data[0];
			if ( in_array( $taxonomy_data[1], $excluded, true ) ) continue;
			$ids = array();
			foreach ( $data[ $key ] as $term_data ) {
				$term = get_term_by( 'slug', $term_data['slug'], $taxonomy );
				if ( ! $term ) { $created = wp_insert_term( $term_data['name'], $taxonomy, array( 'slug' => $term_data['slug'] ) ); if ( ! is_wp_error( $created ) ) $term = get_term( $created['term_id'], $taxonomy ); }
				if ( $term && ! is_wp_error( $term ) ) $ids[] = (int) $term->term_id;
			}
			if ( 'categories' === $key ) $destination->set_category_ids( $ids ); else $destination->set_tag_ids( $ids );
		}
		if ( ! empty( $data['image_data'] ) ) { $image_id = $this->copy_wpmu_image( $data['image_data'] ); if ( $image_id ) $destination->set_image_id( $image_id ); }
		$gallery = array(); foreach ( (array) $data['gallery_images'] as $image_data ) { $image_id = $this->copy_wpmu_image( $image_data ); if ( $image_id ) $gallery[] = $image_id; }
		if ( ! in_array( 'gallery_image_ids', $excluded, true ) ) $destination->set_gallery_image_ids( $gallery );
		if ( ! $is_variation && ! in_array( 'attributes', $excluded, true ) ) {
			$attributes = array();
			foreach ( $data['attributes'] as $attribute_data ) {
				$attribute = new WC_Product_Attribute();
				$name = $attribute_data['name'];
				$attribute->set_name( $name );
				$attribute->set_position( $attribute_data['position'] );
				$attribute->set_visible( $attribute_data['visible'] );
				$attribute->set_variation( $attribute_data['variation'] );
				if ( $attribute_data['taxonomy'] ) {
					$attribute_id = wc_attribute_taxonomy_id_by_name( $name );
					// Reuse destination global attributes only; do not create missing ones.
					if ( ! $attribute_id ) continue;
					$attribute->set_id( $attribute_id );
					$taxonomy = wc_attribute_taxonomy_name( wc_attribute_taxonomy_slug( $name ) );
					if ( ! taxonomy_exists( $taxonomy ) ) {
						register_taxonomy( $taxonomy, array( 'product' ), array( 'hierarchical' => false, 'show_ui' => false, 'query_var' => true, 'rewrite' => false ) );
					}
					$option_ids = array();
					foreach ( $attribute_data['options'] as $option ) {
						$term = get_term_by( 'slug', $option['slug'], $taxonomy );
						if ( ! $term ) {
							$created = wp_insert_term( $option['name'], $taxonomy, array( 'slug' => $option['slug'] ) );
							if ( ! is_wp_error( $created ) ) {
								$term = get_term( $created['term_id'], $taxonomy );
							} elseif ( 'term_exists' === $created->get_error_code() ) {
								$existing_term_id = $created->get_error_data( 'term_exists' );
								if ( $existing_term_id ) $term = get_term( $existing_term_id, $taxonomy );
							}
						}
						if ( $term && ! is_wp_error( $term ) ) $option_ids[] = (int) $term->term_id;
					}
					$attribute->set_options( $option_ids );
				} else {
					$attribute->set_options( $attribute_data['options'] );
				}
				$attributes[] = $attribute;
			}
			$destination->set_attributes( $attributes );
		}
		if ( ! $is_variation && ! in_array( 'default_attributes', $excluded, true ) ) $destination->set_default_attributes( $data['default_attributes'] );
	}

	private function filter_wpmu_variation_attributes( $variation_attributes, $parent ) {
		if ( ! $parent || ! $parent->is_type( 'variable' ) ) return array();
		$parent_attribute_names = array();
		foreach ( $parent->get_attributes() as $attribute ) {
			$name = $attribute->get_name();
			$key = $attribute->is_taxonomy() ? wc_sanitize_taxonomy_name( $name ) : sanitize_title( $name );
			$parent_attribute_names[ $key ] = true;
		}
		$filtered = array();
		foreach ( (array) $variation_attributes as $name => $value ) {
			$name = preg_replace( '/^attribute_/', '', $name );
			$key = 0 === strpos( $name, 'pa_' ) ? wc_sanitize_taxonomy_name( $name ) : sanitize_title( $name );
			if ( isset( $parent_attribute_names[ $key ] ) ) $filtered[ $key ] = $value;
		}
		return $filtered;
	}

	private function sync_wpmu_product_brands( $product_id, $brands, $excluded ) {
		if ( in_array( 'brand_ids', $excluded, true ) || ! taxonomy_exists( 'product_brand' ) ) return;
		$term_ids = array();
		foreach ( (array) $brands as $brand_data ) {
			$brand = get_term_by( 'slug', $brand_data['slug'], 'product_brand' );
			if ( ! $brand ) {
				$created = wp_insert_term( $brand_data['name'], 'product_brand', array( 'slug' => $brand_data['slug'] ) );
				if ( ! is_wp_error( $created ) ) {
					$brand = get_term( $created['term_id'], 'product_brand' );
				} elseif ( 'term_exists' === $created->get_error_code() ) {
					$existing_term_id = $created->get_error_data( 'term_exists' );
					if ( $existing_term_id ) $brand = get_term( $existing_term_id, 'product_brand' );
				}
			}
			if ( $brand && ! is_wp_error( $brand ) ) $term_ids[] = (int) $brand->term_id;
		}
		wp_set_object_terms( $product_id, $term_ids, 'product_brand', false );
	}

	/** Capture source attachment details before switching to the destination site. */
	private function prepare_wpmu_attachment_data( $attachment_id ) {
		$url = wp_get_attachment_url( $attachment_id );
		$path = get_attached_file( $attachment_id );
		$attachment = get_post( $attachment_id );
		if ( ! $url || ! $path || ! $attachment || ! is_file( $path ) ) return false;
		$source_url = get_post_meta( $attachment_id, '_source_url', true );
		if ( ! $source_url ) {
			$source_url = $url;
			add_post_meta( $attachment_id, '_source_url', $source_url, true );
		}
		return array(
			'url' => $url,
			'path' => $path,
			'source_url' => $source_url,
			'mime_type' => $attachment->post_mime_type,
			'title' => $attachment->post_title,
			'caption' => $attachment->post_excerpt,
			'description' => $attachment->post_content,
			'alt' => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
		);
	}

	/** Copy a network image once, identified by its canonical source URL. */
	private function copy_wpmu_image( $image ) {
		if ( empty( $image['url'] ) || empty( $image['path'] ) || empty( $image['source_url'] ) || ! is_file( $image['path'] ) ) return 0;
		global $wpdb;
		$upload_dir = wp_upload_dir();
		$legacy_file = str_replace( trailingslashit( $upload_dir['url'] ), '', $image['source_url'] );
		$existing_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} AS p INNER JOIN {$wpdb->postmeta} AS m ON p.ID = m.post_id WHERE p.post_type = 'attachment' AND ((m.meta_key = '_source_url' AND m.meta_value = %s) OR (m.meta_key = '_wp_attached_file' AND m.meta_value = %s)) LIMIT 1",
				$image['source_url'],
				$legacy_file
			)
		);
		if ( $existing_id ) return (int) $existing_id;

		$filename = wp_unique_filename( $upload_dir['path'], basename( $image['path'] ) );
		$destination_path = trailingslashit( $upload_dir['path'] ) . $filename;
		if ( ! @copy( $image['path'], $destination_path ) ) return 0;
		$attachment_id = wp_insert_attachment(
			array(
				'guid' => trailingslashit( $upload_dir['url'] ) . $filename,
				'post_mime_type' => $image['mime_type'],
				'post_title' => $image['title'],
				'post_excerpt' => $image['caption'],
				'post_content' => $image['description'],
				'post_status' => 'inherit',
			),
			$destination_path
		);
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $destination_path );
			return 0;
		}
		update_post_meta( $attachment_id, '_source_url', $image['source_url'] );
		if ( ! empty( $image['alt'] ) ) update_post_meta( $attachment_id, '_wp_attachment_image_alt', $image['alt'] );
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $destination_path ) );
		return (int) $attachment_id;
	}

	private function sync_wpmu_variations( $parent, $variations, $excluded ) {
		foreach ( $variations as $data ) {
			$matches = wc_get_products( array( 'sku' => $data['sku'], 'type' => 'variation', 'limit' => 1, 'return' => 'objects' ) );
			$variation = $matches ? $matches[0] : new WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$this->apply_wpmu_product_data( $variation, $data, $excluded );
			$variation->save();
		}
		WC_Product_Variable::sync( $parent->get_id() );
	}

	private function delete_synced_product_wpmu( $product, $store ) {
		if ( empty( $store['blog_id'] ) ) return;
		$switched = switch_to_blog( (int) $store['blog_id'] );
		try {
			$matches = wc_get_products( array( 'sku' => $product->get_sku(), 'limit' => 1, 'return' => 'objects' ) );
			if ( $matches ) $matches[0]->delete( true );
		} finally { if ( $switched ) restore_current_blog(); }
	}

	private function get_wpmu_linked_skus( $source, $excluded ) {
		$linked = array();
		foreach ( array( 'upsell_ids' => 'get_upsell_ids', 'cross_sell_ids' => 'get_cross_sell_ids' ) as $field => $getter ) {
			if ( in_array( $field, $excluded, true ) ) continue;
			foreach ( $source->$getter() as $source_id ) { $product = wc_get_product( $source_id ); if ( $product && $product->get_sku() ) $linked[ $field ][] = $product->get_sku(); }
		}
		if ( 'grouped' === $source->get_type() ) {
			foreach ( $source->get_children() as $source_id ) { $product = wc_get_product( $source_id ); if ( $product && $product->get_sku() ) $linked['grouped_products'][] = $product->get_sku(); }
		}
		return $linked;
	}

	private function sync_wpmu_linked_products( $destination, $linked_skus, $excluded ) {
		foreach ( array( 'upsell_ids', 'cross_sell_ids', 'grouped_products' ) as $field ) {
			if ( ! isset( $linked_skus[ $field ] ) || ( 'grouped_products' !== $field && in_array( $field, $excluded, true ) ) ) continue;
			$ids = array();
			foreach ( $linked_skus[ $field ] as $sku ) {
				$matches = wc_get_products( array( 'sku' => $sku, 'limit' => 1, 'return' => 'ids' ) );
				if ( $matches ) $ids[] = (int) $matches[0];
			}
			$setter = 'set_' . ( 'grouped_products' === $field ? 'children' : $field );
			if ( is_callable( array( $destination, $setter ) ) ) $destination->$setter( $ids );
		}
		$destination->save();
	}

	public function is_synced_product( $product, $store, $woocommerce ) {

		$product_sku = $product->get_sku();

		try {
			$products = $woocommerce->get(
				'products', 
				array(
					'sku' => $product_sku,
				) 
			);

			$product = $products[0];

			return $product->id;

		} catch (Exception $e) {
			return 0;
		}

	}

	public function get_synced_product_ids( $product_ids, $store, $woocommerce ) {

		$synced_ids = array();

		if( ! is_array( $product_ids ) ) {
			return $synced_ids;
		}

		foreach( $product_ids as $product_id ) {
			$product = wc_get_product( $product_id );
			if( ! $product ) {
				continue;
			}
			$synced_id = $this->is_synced_product( $product, $store, $woocommerce );
			if( ! $synced_id ) {
				continue;
			}
			if( is_wp_error( $synced_id ) ) {
				continue;
			}
			$synced_ids[] = $synced_id;
		}
		return $synced_ids;

	}

	public function is_synced_image( $image_id, $store ) {

		$store_id = $this->get_store_id( $store );

		$synced = get_post_meta( $image_id, self::META_KEY . 'data', true );

		if( $synced && is_array( $synced ) && array_key_exists( $store_id, $synced ) ) {
			return $synced[ $store_id ];
		}

		return 0;
	}

	public function add_synced_image_data( $image_id, $new_image_id, $store_id ) {
		$synced = get_post_meta( $image_id, self::META_KEY . 'data', true );
		$synced = $synced && is_array( $synced ) ? $synced : array();
		$synced[ $store_id ] = (int) $new_image_id;
		update_post_meta( $image_id, self::META_KEY . 'data', $synced );
	}

	public function get_crossposted_variations( $product_id, $product, $available_variations, $store, $woocommerce ) {

		$variations = array(
			'delete' => array(),
		);
		$wc_logger = wc_get_logger();

		// 1. let's loop available variations first and create an array like sku=>id
		$variations1 = array();
		if( $available_variations ){
			foreach( $available_variations as $available_variation_id ) {

				$available_variation = wc_get_product( $available_variation_id );

				if( ! $available_variation ) {
					continue;
				}

				if( ! $sku = get_post_meta( $available_variation->get_id(), '_sku', true ) ) {
					$wc_logger->warning( 
						sprintf( 
							__( 'The variation #%d has not been synced, because it has no SKU.', 'rudrastyh-product-sync-for-woocommerce' ),
							$available_variation_id 
						), 
						array( 'source' => 'product-sync' ) 
					);
					continue;
				}

				$variations1[ $sku ] = $available_variation->get_id();

			}
		}

		// 2. now lets connect to remote store and get variations from there
		try {
			$variations2 = $woocommerce->get(
				"products/{$product_id}/variations",
	      array(
					'per_page' => 100,
				)
	    );

			if( $variations2 ) {
				foreach( $variations2 as $variation2 ) {

					$sku = isset( $variation2->sku ) && $variation2->sku ? $variation2->sku : '';
					if( $sku && isset( $variations1[ $sku ] ) ) {
						// $variation[ current variation ID ] == remote variation ID
						$variations[ $variations1[ $sku ] ] = $variation2->id;
						continue;
					}

					$variations[ 'delete' ][] = array( 'id' => $variation2->id );
				}
			}

		} catch( Exception $error ) {
			$wc_logger->error( $error->getMessage(), array( 'source' => 'product-sync' ) );
		}

		return $variations;

	}

	public function sync_product( $product_id, $stores ) {

		$product = wc_get_product( $product_id );
		$return = array();

		if( ! $product ) {
			return $return;
		}

		if( empty( $stores ) ) {
			return $return;
		}

		$wc_logger = wc_get_logger();
		$excluded = get_option( '_psfw_excluded_fields', array() );

		if( ! $product->get_sku() ) {
			$wc_logger->warning( 
				sprintf( 
					__( 'The product %s has not been synced, because it has no SKU.', 'rudrastyh-product-sync-for-woocommerce' ), 
					$product->get_title() 
				), 
				array( 'source' => 'product-sync' ) 
			);
			return false;
		}

		$product_data = array(
			'name'              => $product->get_title(),
			'slug'              => $product->get_slug(),
			'description'       => $product->get_description(),
			'short_description' => $product->get_short_description(),
			'status'            => $product->get_status(),
			'type'              => $product->get_type(),
			'sold_individually' => $product->get_sold_individually(),
			'purchase_note'			=> $product->get_purchase_note(),
			'menu_order'        => (int) $product->get_menu_order(),
			'reviews_allowed'   => $product->get_reviews_allowed(),
			'catalog_visibility' => $product->get_catalog_visibility(),
			'featured'           => $product->get_featured(),
			//'source_product_id'  => (int) $product->get_id(),
		);

		$product_data = $this->add_dates( $product_data, $product, $excluded );
		$product_data = $this->add_prices( $product_data, $product );
		$product_data = $this->add_stock_and_shipping_info( $product_data, $product );
		$product_data = $this->add_downloads( $product_data, $product );

		foreach( $stores as $store ) {

			$store_id = $this->get_store_id( $store );

			$store_url = $store[ 'url' ];
			$consumer_key = $store[ 'consumer_key' ];
			$consumer_secret = $store[ 'consumer_secret' ];

			if( empty( $store_url ) || empty( $consumer_key ) || empty( $consumer_secret ) ) {
				return false;
			}

			$woocommerce = new Client( $store_url, $consumer_key, $consumer_secret, array( 'version' => 'wc/v3', 'timeout' => 30 ) );

			$product_data = $this->add_images( $product_data, $product, $store, $excluded );
			$product_data = $this->add_attributes( $product_data, $product, $store, $woocommerce, $excluded );
			$product_data = $this->add_product_taxonomies( $product_data, $product, $store, $woocommerce, $excluded );
			$product_data = $this->add_linked_products( $product_data, $product, $store, $woocommerce, $excluded );

			$product_data = $this->clean_excluded_fields( $product_data, $excluded );

			$synced_product_id = $this->is_synced_product( $product, $store, $woocommerce );
			if( $synced_product_id && ! is_wp_error( $synced_product_id ) ) {
				try {
					$updated_product = $woocommerce->put( "products/{$synced_product_id}", $product_data );

					$wc_logger->debug( 
						sprintf( 
							__( 'The product %s has been updated.', 'rudrastyh-product-sync-for-woocommerce' ), 
							$updated_product->name 
						), 
						array( 'source' => 'product-sync' ) 
					);

					$product->update_meta_data( self::META_KEY . $store_id, 1 );
					$product->save_meta_data();

					if( ! in_array( 'variations', $excluded ) ) {
						$this->add_product_variations( $updated_product->id, $product, $store, $woocommerce );
					}

					$return[ $store_id ] = $updated_product->id;

				} catch( Exception $error ) {
					$wc_logger->error( $error->getMessage(), array( 'source' => 'product-sync' ) );
				}
			} else {

				try {
					$new_product = $woocommerce->post( 'products', $product_data );

					$wc_logger->debug( 
						sprintf( 
							__( 'The product %s has been created.', 'rudrastyh-product-sync-for-woocommerce' ),
							$new_product->name 
						), 
						array( 'source' => 'product-sync' ) 
					);

					$product->update_meta_data( self::META_KEY . $store_id, 1 );
					$product->save_meta_data();

					if( ! empty( $new_product->images ) ) {
						// assume that the images are in the same order!

						$this->add_synced_image_data( $product->get_image_id(), $new_product->images[0]->id, $store_id );
						// foreach( $new_product->images as $new_image ) {
						// 	foreach( $product_data[ 'images' ] as
						// }
					}

					if( ! in_array( 'variations', $excluded ) ) {
						$this->add_product_variations( $new_product->id, $product, $store, $woocommerce );
					}

					$return[ $store_id ] = $new_product->id;

				} catch( Exception $error ) {
					$wc_logger->error( $error->getMessage(), array( 'source' => 'product-sync' ) );
				}
			}

		}

		return $return;

	}

	public function add_dates( $data, $product, $excluded = array() ) {

		$date_created = $product->get_date_created();
		if( $date_created ) {
			$date_created->setTimezone( new DateTimeZone( 'UTC' ) );
			$data[ 'date_created_gmt' ] = $date_created->format( 'Y-m-d H:i:s' );
		}

		$date_modified = $product->get_date_modified();
		if( $date_modified ) {
			$date_modified->setTimezone( new DateTimeZone( 'UTC' ) );
			$data[ 'date_modified_gmt' ] = $date_modified->format( 'Y-m-d H:i:s' );
		}

		return $data;
	}
	
	public function add_prices( $data, $product ) {

		// it makes sense for simple product and variations
		if( in_array( $product->get_type(), array( 'simple', 'variation' ) ) ) {
			$data[ 'regular_price' ] = $product->get_regular_price();
			$data[ 'sale_price' ] = $product->get_sale_price();
			$data[ 'date_on_sale_from' ] = $product->get_date_on_sale_from();
			$data[ 'date_on_sale_to' ] = $product->get_date_on_sale_to();
		}

		return $data;

	}


	/**
	 * Allows to add stock and shipping info for product and product variations
	 */
	public function add_stock_and_shipping_info( $data, $product ) {

		// let's do for everyone anyway
		// we can not use $product->get_sku() cause for variations it returns product sku
		$data[ 'sku' ] = get_post_meta( $product->get_id(), '_sku', true );
		$data[ 'global_unique_id' ] = get_post_meta( $product->get_id(), '_global_unique_id', true );
		$data[ 'manage_stock' ] = $product->get_manage_stock();
		$data[ 'stock_quantity' ] = (int) $product->get_stock_quantity();
		$data[ 'backorders' ] = $product->get_backorders();
		$data[ 'low_stock_amount' ] = $product->get_low_stock_amount() ? (int) $product->get_low_stock_amount() : null;
		$data[ 'stock_status' ] = $product->get_stock_status();

		if( $product->is_virtual() ) {
			$data[ 'is_virtual' ] = true;
			return $data;
		}

		// shipping info (both products and variations)
		$data[ 'weight' ] = $product->get_weight();
		$data[ 'dimensions' ] = $product->get_dimensions( false );
		$data[ 'shipping_class' ] = $product->get_shipping_class(); // we are using SLUG here, it is not blog-dependent

		return $data;

	}


	/**
	 * Adds images to a crossposting array for product or product_variation
	 */
	public function add_images( $data, $product, $store, $excluded = array() ) {

		// no matter if it is a product or product variation we have to get main image ID
		// we can not use get_image_id() cause it prints the main product variation when used on WC_Product_Variation
		$image = array();
		$wc_logger = wc_get_logger();

		// WooCommerce treats the first item in "images" as the featured image.
		// Leave the whole image payload untouched if the featured image is excluded.
		if ( in_array( 'image_id', $excluded, true ) ) {
			return $data;
		}

		// featured image
		if( $featured_image_id = get_post_meta( $product->get_id(), '_thumbnail_id', true ) ) {
			if( $synced_image_id = $this->is_synced_image( $featured_image_id, $store ) ) {
				$image = array( 'id' => (int) $synced_image_id );
			} else {
				$featured_image_url = wp_get_attachment_url( $featured_image_id );
				if( $featured_image_url ) {
					if( $this->is_localhost_url( $featured_image_url ) ) {
						$wc_logger->warning(
							sprintf( 
								__( 'The image #%d can not be synced, because WooCommerce REST API can not access it on localhost.', 'rudrastyh-product-sync-for-woocommerce' ),
								$featured_image_id 
							),
							array( 'source' => 'product-sync' )
						);
					} else {
						$image = array( 'src' => $featured_image_url );
					}
				}
			}
		}

		// if it is a variable product, we are ready to return the data
		if( 'variation' === $product->get_type() ) {
			if ( $image ) {
				$data[ 'image' ] = $image;
			}
			return $data;
		}

		// Avoid an empty first image and prevent a gallery image from taking its place.
		if ( ! $image ) {
			return $data;
		}

		$data[ 'images' ] = array();
		$data[ 'images' ][] = $image;

		// gallery images
		if( ! in_array( 'gallery_image_ids', $excluded ) && ( $gallery_image_ids = $product->get_gallery_image_ids() ) ) {
			foreach( $gallery_image_ids as $gallery_image_id ) {
				if( $synced_gallery_image_id = $this->is_synced_image( $gallery_image_id, $store ) ) {
					$data[ 'images' ][] = array( 'id' => (int) $synced_gallery_image_id );
				} else {
					$gallery_image_url = wp_get_attachment_url( $gallery_image_id );
					if( $gallery_image_url ) {
						if( $this->is_localhost_url( $gallery_image_url ) ) {
							$wc_logger->warning(
								sprintf( 
									__( 'The image #%d can not be synced, because WooCommerce REST API can not access it on localhost.', 'rudrastyh-product-sync-for-woocommerce' ),
									$gallery_image_id 
								),
								array( 'source' => 'product-sync' )
							);
						} else {
							$data[ 'images' ][] = array( 'src' => $gallery_image_url );
						}
					}
				}
			}
		}

		return $data;

	}


	/**
	 * Adds downloads to a crossposting array for product or product_variation
	 */
	public function add_downloads( $data, $product ) {

		// first check if it is downloadable anyway
		if( ! $product->is_downloadable() ) {
			return $data;
		}

		// add more
		$data[ 'downloadable' ] = true;
		$data[ 'download_limit' ] = $product->get_download_limit();
		$data[ 'download_expiry' ] = $product->get_download_expiry();

		$data[ 'downloads' ] = array();

		$downloads = $product->get_downloads();
		if( $downloads ) {
			foreach( $downloads as $download ) {
				$data[ 'downloads' ][] = array(
					'file' => $download->get_file(),
					'name' => $download->get_name()
				);
			}
		}

		return $data;

	}

	/** Find or create a destination taxonomy term by its stable slug. */
	public function get_synced_term_id( $term_id, $taxonomy, $endpoint, $store, $woocommerce ) {

		$term = get_term( $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return 0;
		}

		$cache_key = '_psfw_term_' . md5( untrailingslashit( $store['url'] ) ) . '_' . sanitize_key( $taxonomy ) . '_' . md5( $term->slug );
		$cached_id = get_transient( $cache_key );
		if ( false !== $cached_id ) {
			return (int) $cached_id;
		}

		$logger = wc_get_logger();
		try {
			$matches = $woocommerce->get( $endpoint, array( 'slug' => $term->slug ) );
			if ( ! empty( $matches ) ) {
				$remote_id = (int) $matches[0]->id;
				set_transient( $cache_key, $remote_id, DAY_IN_SECONDS );
				return $remote_id;
			}

			$term_data = array( 'name' => $term->name, 'slug' => $term->slug );
			if ( 'product_cat' === $taxonomy && $term->parent ) {
				$parent_id = $this->get_synced_term_id( $term->parent, $taxonomy, $endpoint, $store, $woocommerce );
				if ( $parent_id ) {
					$term_data['parent'] = $parent_id;
				}
			}

			$created = $woocommerce->post( $endpoint, $term_data );
			$remote_id = isset( $created->id ) ? (int) $created->id : 0;
			if ( $remote_id ) {
				set_transient( $cache_key, $remote_id, DAY_IN_SECONDS );
			}
			return $remote_id;
		} catch ( Exception $error ) {
			$logger->error(
				sprintf( __( 'Could not sync the %1$s term "%2$s" to %3$s: %4$s', 'rudrastyh-product-sync-for-woocommerce' ), $taxonomy, $term->name, $store['url'], $error->getMessage() ),
				array( 'source' => 'product-sync' )
			);
			return false;
		}
	}

	public function get_synced_term_ids( $term_ids, $taxonomy, $endpoint, $store, $woocommerce ) {

		$synced_ids = array();
		foreach ( $term_ids as $term_id ) {
			$synced_id = $this->get_synced_term_id( $term_id, $taxonomy, $endpoint, $store, $woocommerce );
			if ( false === $synced_id ) {
				return false;
			}
			if ( $synced_id ) {
				$synced_ids[] = $synced_id;
			}
		}
		return $synced_ids;
	}

	public function add_product_taxonomies( $product_data, $product, $store, $woocommerce, $excluded = array() ) {

		if ( ! in_array( 'category_ids', $excluded, true ) ) {
			$category_ids = $this->get_synced_term_ids( $product->get_category_ids(), 'product_cat', 'products/categories', $store, $woocommerce );
			if ( false !== $category_ids ) {
				$product_data['categories'] = array_map( function ( $id ) { return array( 'id' => $id ); }, $category_ids );
			}
		}

		if ( ! in_array( 'tag_ids', $excluded, true ) ) {
			$tag_ids = $this->get_synced_term_ids( $product->get_tag_ids(), 'product_tag', 'products/tags', $store, $woocommerce );
			if ( false !== $tag_ids ) {
				$product_data['tags'] = array_map( function ( $id ) { return array( 'id' => $id ); }, $tag_ids );
			}
		}

		if ( ! in_array( 'brand_ids', $excluded, true ) && taxonomy_exists( 'product_brand' ) ) {
			$brand_ids = wp_get_object_terms( $product->get_id(), 'product_brand', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $brand_ids ) ) {
				$synced_brand_ids = $this->get_synced_term_ids( $brand_ids, 'product_brand', 'products/brands', $store, $woocommerce );
				if ( false !== $synced_brand_ids ) {
					$product_data['brands'] = array_map( function ( $id ) { return array( 'id' => $id ); }, $synced_brand_ids );
				}
			}
		}

		return $product_data;
	}

	public function add_linked_products( $product_data, $product, $store, $woocommerce, $excluded = array() ) {

		if( ! in_array( 'upsell_ids', $excluded ) ) {
			$product_data[ 'upsell_ids' ] = $this->get_synced_product_ids( $product->get_upsell_ids(), $store, $woocommerce );
		}
		if( 'grouped' === $product_data[ 'type' ] ) {
			$product_data[ 'grouped_products' ] = $this->get_synced_product_ids( $product->get_children(), $store, $woocommerce );
		} else {
			if( ! in_array( 'cross_sell_ids', $excluded ) ) {
				$product_data[ 'cross_sell_ids' ] = $this->get_synced_product_ids( $product->get_cross_sell_ids(), $store, $woocommerce );
			}
		}

		return $product_data;

	}


	public function add_attributes( $product_data, $product, $store, $woocommerce, $excluded = array() ) {

		$product_data[ 'attributes' ] = array();
		if( ! in_array( 'attributes', $excluded ) && ( $product_attributes = $product->get_attributes() ) ) {

			foreach( $product_attributes as $attribute ) {
				// some basics
				$name = $attribute->get_name();
				$attr_data = $attribute->get_data();

				// taxonomy-based one
				if( 'pa_' === substr( $name, 0, 3 ) ) {
					$synced_attribute_id = $this->get_synced_attribute_id( $name, $store, $woocommerce );
					if( $synced_attribute_id ) {
						$attribute_terms = array();
						foreach( $attr_data[ 'options' ] as $attribute_term_id ) {
							if( $attribute_term = get_term_by( 'id', $attribute_term_id, $name ) ) {
								$attribute_terms[ $attribute_term_id ] = $attribute_term;
							}
						}
						$product_data[ 'attributes' ][] = array(
							'id' => $synced_attribute_id,
							'position' => $attr_data[ 'position' ],
							'variation' => $attr_data[ 'variation' ],
							'visible' => $attr_data[ 'visible' ],
							'options' => wp_list_pluck( array_values( $attribute_terms ), 'name' ),
						);
					}
				} else { // custom one
					$product_data[ 'attributes' ][] = array(
						'name' => $name,
						'position' => $attr_data[ 'position' ],
						'variation' => $attr_data[ 'variation' ],
						'visible' => $attr_data[ 'visible' ],
						'options' => $attr_data[ 'options' ],
					);
				}
			}
		}

		// default variations
		if( ! in_array( 'default_attributes', $excluded ) ) {
			$product_data[ 'default_attributes' ] = $this->get_synced_default_attributes( $product->get_default_attributes(), $store, $woocommerce );
		}

		return $product_data;

	}

	public function get_synced_attributes( $store, $woocommerce ) {

		$wc_logger = wc_get_logger();
		$object_cache_key = self::META_KEY . $this->get_store_id( $store ) . '_attributes';
		$crossposted_attributes = wp_cache_get( $object_cache_key );

		if( false === $crossposted_attributes ) {
			try {
				$crossposted_attributes = $woocommerce->get( 'products/attributes' );
				if( $crossposted_attributes ) {
					$crossposted_attributes = wp_list_pluck( $crossposted_attributes, 'id', 'slug' );
					wp_cache_set( $object_cache_key, $crossposted_attributes );
				}
			} catch( Exception $error ) {
				$wc_logger->error( $error->getMessage(), array( 'source' => 'product-sync' ) );
			}
		}

		return $crossposted_attributes;

	}

	// get the attribute ID from the cache or try to index attributes via the REST API
	public function get_synced_attribute_id( $attribute_name, $store, $woocommerce ) {

		$cache_key = self::META_KEY . $this->get_store_id( $store ) . '_attribute_' . $attribute_name;

		// store the attribute ID in transients
		$crossposted_attribute_id = get_transient( $cache_key );

		if( false === $crossposted_attribute_id ) {
			$crossposted_attributes = $this->get_synced_attributes( $store, $woocommerce );
			// do we have this specific attribute in the attribute cache
			if( ! empty( $crossposted_attributes[ $attribute_name ] ) ) {
				$crossposted_attribute_id = $crossposted_attributes[ $attribute_name ];
				set_transient( $cache_key, $crossposted_attribute_id, WEEK_IN_SECONDS );
			}
		}

		return $crossposted_attribute_id;

	}

	public function get_synced_default_attributes( $default_attributes, $store, $woocommerce ) {

		$crossposted_default_attributes = array();

		if( empty( $default_attributes ) || ! is_array( $default_attributes ) ) {
			return $crossposted_default_attributes;
		}

		foreach( $default_attributes as $attribute_name => $attribute_value ) {
			if( 'pa_' === substr( $attribute_name, 0, 3 ) ) {
				if( $id = $this->get_synced_attribute_id( $attribute_name, $store, $woocommerce ) ) {
					$crossposted_default_attributes[] = array(
						'id' => $id,
						'option' => $attribute_value,
					);
				}
			} else {
				$crossposted_default_attributes[] = array(
					'name' => $attribute_name,
					'option' => $attribute_value,
				);
			}
		}

		return $crossposted_default_attributes;

	}

	public function add_variation_attributes( $variation_data, $variation_product, $store, $woocommerce ) {
		// our goal is convert  Array( [attribute_pa_color] => black [attribute_ahaha] => Yes )
		// to Array( Array( 'id' => 1, 'option' => black ), Array( 'name' => 'ahaha', option' => 'Yes' )
		$variation_data[ 'attributes' ] = $this->get_synced_default_attributes( $variation_product->get_attributes(), $store, $woocommerce );
		return $variation_data;
	}


	public function add_product_variations( $product_id, $product, $store, $woocommerce ) {

		if( ! $product->is_type( 'variable' ) ) {
			return;
		}

		// TODO nothing happens if product has no variations
		$available_variations = $product->get_children();
		if( ! $available_variations ) {
			return;
		}

		$crossposted_variations = $this->get_crossposted_variations( $product_id, $product, $available_variations, $store, $woocommerce );

		$wc_logger = wc_get_logger();
		// let's be ready to create new ones
		$body = array(
			'create' => array(),
			'update' => array(),
			'delete' => array(),
		);
		$created_ones = array();
		$updated_ones = array();

		// get excluded fields
		$excluded = get_option( '_psfw_excluded_fields', array() );

		// loop what we get from product
		foreach( $available_variations as $variation_id ) {

			$variation_product = wc_get_product( $variation_id );

			if( ! $variation_product ) {
				continue;
			}

			$variation_data = array(
				'description'  => $variation_product->get_description(),
				'menu_order' => $variation_product->get_menu_order(),
			);

			$variation_data = $this->add_prices( $variation_data, $variation_product );
			$variation_data = $this->add_stock_and_shipping_info( $variation_data, $variation_product );
			$variation_data = $this->add_downloads( $variation_data, $variation_product );

			$variation_data = $this->add_images( $variation_data, $variation_product, $store, $excluded );
			$variation_data = $this->add_variation_attributes( $variation_data, $variation_product, $store, $woocommerce );

			$variation_data = $this->clean_excluded_fields( $variation_data, $excluded );

			if( isset( $crossposted_variations[ $variation_id ] ) ) {
				// here we have to provide actual variation ID
				$variation_data[ 'id' ] = $crossposted_variations[ $variation_id ];
				$body[ 'update' ][] = $variation_data;
				// just the same
				$updated_ones[ $variation_id ] = $crossposted_variations[ $variation_id ];
			} else {
				$body[ 'create' ][] = $variation_data;
				$created_ones[] = $variation_id;
			}
			// here we need to modify image IDs if necessary
			unset( $crossposted_variations[ $variation_id ] );
		}
		// add it is time to remove variations
		if( ! empty( $crossposted_variations[ 'delete' ] ) ) {
			$body[ 'delete' ] = $crossposted_variations[ 'delete' ];
		}

		try {
			$response = $woocommerce->post( "products/{$product_id}/variations/batch", $body );
		} catch( Exception $error ) {
			$wc_logger->error( $error->getMessage(), array( 'source' => 'product-sync' ) );
		}

	}

	public function clean_excluded_fields( $d, $excluded ) {

		if( ! $excluded ) {
			return $d;
		}

		foreach( $d as $key => $value ) {
			// basic exclusions
			if( in_array( $key, $excluded ) && array_key_exists( $key, $d ) ) {
				unset( $d[ $key ] );
			}
		}
		// prices
		if( in_array( 'sale_price_dates', $excluded ) ) {
			unset( $d[ 'date_on_sale_from' ] );
			unset( $d[ 'date_on_sale_to' ] );
		}
		// dates
		if( in_array( 'date', $excluded ) ) {
			unset( $d[ 'date_created_gmt' ] );
			unset( $d[ 'date_modified_gmt' ] );
		}
		// inventory
		if( in_array( 'stock', $excluded ) ) {
			unset( $d[ 'manage_stock' ] );
			unset( $d[ 'stock_quantity' ] );
			unset( $d[ 'stock_status' ] );
			unset( $d[ 'backorders' ] );
			unset( $d[ 'low_stock_amount' ] );
		}

		return $d;

	}


}
new PSFW_Product_Sync;
