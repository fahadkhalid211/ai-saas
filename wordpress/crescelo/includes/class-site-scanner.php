<?php
/**
 * Site Scanner and Content Scraper
 *
 * Inspects WordPress database and content structure, allowing administrators
 * to discover, select, and scrape any registered post types (pages, posts, products,
 * custom post types) and media documents into the AI Knowledge Base.
 *
 * Detection runs at call time (admin screens, AJAX and save hooks all run after
 * `init`), so post types and taxonomies registered late by themes and plugins
 * such as WooCommerce, ACF, JetEngine, Pods or CPT UI are always included.
 *
 * Values returned by this class are raw data (they are JSON-encoded for the
 * admin UI and sent to the Crescelo API). They are escaped where they are output.
 *
 * @package Crescelo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discovers content and extracts it in batches.
 */
class Crescelo_Site_Scanner {

	/**
	 * Post types that are never offered: WordPress internals, builder templates,
	 * form definitions, and records that hold customer or order data.
	 *
	 * @var string[]
	 */
	const EXCLUDED_POST_TYPES = array(
		// WordPress core internals.
		'attachment', // Media documents are handled by the dedicated "documents" batch.
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_block',
		'wp_template',
		'wp_template_part',
		'wp_navigation',
		'wp_global_styles',
		'wp_font_family',
		'wp_font_face',
		'action_monitor_log',
		'scheduled-action',
		// WooCommerce internals and customer records.
		'product_variation',
		'shop_order',
		'shop_order_refund',
		'shop_order_placehold',
		'shop_coupon',
		'shop_subscription',
		'shop_webhook',
		// Field / type builders (definitions, not content).
		'acf-field-group',
		'acf-field',
		'acf-post-type',
		'acf-taxonomy',
		'acf-ui-options-page',
		'_pods_pod',
		'_pods_field',
		'_pods_group',
		'_pods_template',
		'jet-engine',
		'jet-engine-booking',
		'jet-menu',
		'jet-popup',
		'jet-smart-filters',
		'jet-theme-core',
		'jet-woo-builder',
		// Page builder templates.
		'elementor_library',
		'elementor_font',
		'elementor_icons',
		'elementor_snippet',
		'fl-builder-template',
		'fl-theme-layout',
		'et_pb_layout',
		'et_template',
		'et_header_layout',
		'et_body_layout',
		'et_footer_layout',
		'ct_template',
		'oxy_user_library',
		'bricks_template',
		'kadence_element',
		'kadence_form',
		'astra-advanced-hook',
		// Forms and form submissions (personal data).
		'wpcf7_contact_form',
		'flamingo_contact',
		'flamingo_inbound',
		'feedback',
		'nf_sub',
		'wpforms',
		'wpforms_log',
		'mc4wp-form',
		// Payments, orders and learner submissions from other plugins.
		'edd_payment',
		'edd_log',
		'edd_discount',
		'give_payment',
		'llms_order',
		'llms_transaction',
		'sfwd-transactions',
		'sfwd-essays',
		'sfwd-assignment',
		'wc_booking',
		'wc_user_membership',
	);

	/**
	 * Slug prefixes that mark plugin-internal or customer-record post types.
	 *
	 * @var string[]
	 */
	const EXCLUDED_POST_TYPE_PREFIXES = array( 'acf-', '_pods_', 'shop_order', 'wc_order', 'wpforms', 'nf_', 'elementor_' );

	/**
	 * Taxonomies that are internal bookkeeping rather than content.
	 *
	 * @var string[]
	 */
	const EXCLUDED_TAXONOMIES = array(
		'nav_menu',
		'link_category',
		'post_format',
		'wp_theme',
		'wp_template_part_area',
		'wp_pattern_category',
		'product_type',
		'product_visibility',
		'elementor_library_type',
		'elementor_library_category',
		'translation_priority',
		'language',
		'post_translations',
		'term_language',
		'term_translations',
		'action-group',
	);

	/**
	 * Media library MIME types treated as knowledge documents.
	 *
	 * @var string[]
	 */
	const DOCUMENT_MIMES = array(
		'application/pdf',
		'application/msword',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'text/csv',
		'text/plain',
	);

	/**
	 * Number of rows the last batch query returned before any item was skipped.
	 *
	 * @var int
	 */
	private $last_raw_count = 0;

	/**
	 * Whether a post type should be offered for scraping.
	 *
	 * Public types (public, publicly queryable or viewable) are always offered.
	 * Non-public types that have an admin UI (e.g. FAQ, testimonial or team
	 * member types registered with `public => false`) are offered too, flagged
	 * as private, unless they are internal or hold customer records.
	 *
	 * @param WP_Post_Type $obj Post type object.
	 * @return bool
	 */
	private function is_offerable_post_type( $obj ) {
		$slug = $obj->name;

		$excluded = (array) apply_filters( 'crescelo_excluded_post_types', self::EXCLUDED_POST_TYPES );
		if ( in_array( $slug, $excluded, true ) ) {
			return false;
		}
		foreach ( self::EXCLUDED_POST_TYPE_PREFIXES as $prefix ) {
			if ( 0 === strpos( $slug, $prefix ) ) {
				return false;
			}
		}

		if ( $obj->public || $obj->publicly_queryable || is_post_type_viewable( $obj ) ) {
			return true;
		}

		// Private but useful: has an editing screen and is not a core type.
		return ! $obj->_builtin && $obj->show_ui;
	}

	/**
	 * Whether a taxonomy's terms are worth attaching to items.
	 *
	 * @param WP_Taxonomy $tax Taxonomy object.
	 * @return bool
	 */
	private function is_offerable_taxonomy( $tax ) {
		$excluded = (array) apply_filters( 'crescelo_excluded_taxonomy_types', self::EXCLUDED_TAXONOMIES );
		if ( in_array( $tax->name, $excluded, true ) ) {
			return false;
		}
		return $tax->public || $tax->publicly_queryable || $tax->show_ui || $tax->show_in_rest;
	}

	/**
	 * Cheap list of offerable post type objects (no database queries).
	 *
	 * @return WP_Post_Type[] Indexed by slug.
	 */
	public function get_detectable_post_types() {
		$types = array();
		foreach ( get_post_types( array(), 'objects' ) as $slug => $obj ) {
			if ( $this->is_offerable_post_type( $obj ) ) {
				$types[ $slug ] = $obj;
			}
		}

		/**
		 * Filters the post types Crescelo offers for scraping.
		 *
		 * @param WP_Post_Type[] $types Post type objects indexed by slug.
		 */
		return (array) apply_filters( 'crescelo_detected_post_types', $types );
	}

	/**
	 * Whether a post type slug may be scraped.
	 *
	 * @param string $slug Post type slug.
	 * @return bool
	 */
	public function is_scrapable_post_type( $slug ) {
		$types = $this->get_detectable_post_types();
		return isset( $types[ $slug ] );
	}

	/**
	 * Offerable taxonomies attached to a post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return WP_Taxonomy[] Indexed by taxonomy slug.
	 */
	public function get_post_type_taxonomies( $post_type ) {
		$out = array();
		foreach ( get_object_taxonomies( $post_type, 'objects' ) as $tax_slug => $tax_obj ) {
			if ( $this->is_offerable_taxonomy( $tax_obj ) ) {
				$out[ $tax_slug ] = $tax_obj;
			}
		}
		return $out;
	}

	/**
	 * Every offerable taxonomy attached to at least one offerable post type.
	 *
	 * @return array[] Indexed by slug: label, post_types, count, hierarchical.
	 */
	public function get_available_taxonomies() {
		$out = array();
		foreach ( array_keys( $this->get_detectable_post_types() ) as $pt ) {
			foreach ( $this->get_post_type_taxonomies( $pt ) as $tax_slug => $tax_obj ) {
				if ( ! isset( $out[ $tax_slug ] ) ) {
					$count            = wp_count_terms(
						array(
							'taxonomy'   => $tax_slug,
							'hide_empty' => false,
						)
					);
					$out[ $tax_slug ] = array(
						'slug'         => $tax_slug,
						'label'        => $tax_obj->labels->name ? $tax_obj->labels->name : $tax_slug,
						'post_types'   => array(),
						'count'        => is_wp_error( $count ) ? 0 : (int) $count,
						'hierarchical' => (bool) $tax_obj->hierarchical,
						'is_private'   => ! $tax_obj->public,
					);
				}
				$out[ $tax_slug ]['post_types'][] = $pt;
			}
		}
		return $out;
	}

	/**
	 * Taxonomies the administrator chose to leave out of scraped items.
	 *
	 * @return string[]
	 */
	public function get_excluded_taxonomies() {
		$saved = crescelo_get_option( 'excluded_taxonomies', array() );
		return is_array( $saved ) ? array_values( array_filter( array_map( 'sanitize_key', $saved ) ) ) : array();
	}

	/**
	 * Get all offerable post types with counts, samples and taxonomies.
	 *
	 * @return array Associative array of post types indexed by slug.
	 */
	public function get_available_post_types() {
		$available = array();

		foreach ( $this->get_detectable_post_types() as $slug => $obj ) {
			$count_obj     = wp_count_posts( $slug );
			$publish_count = isset( $count_obj->publish ) ? (int) $count_obj->publish : 0;
			$singular_name = ! empty( $obj->labels->singular_name ) ? $obj->labels->singular_name : ucfirst( $slug );

			$samples_raw = get_posts(
				array(
					'post_type'        => $slug,
					'post_status'      => 'publish',
					'posts_per_page'   => 10,
					'orderby'          => array(
						'menu_order' => 'DESC',
						'date'       => 'DESC',
					),
					'has_password'     => false,
					'no_found_rows'    => true,
					'suppress_filters' => true,
				)
			);

			$samples = array();
			foreach ( $samples_raw as $s ) {
				$samples[] = array(
					'id'    => (int) $s->ID,
					'title' => $s->post_title ? wp_strip_all_tags( $s->post_title ) : sprintf(
						/* translators: 1: post type singular label, 2: post ID */
						__( 'Untitled %1$s #%2$d', 'crescelo' ),
						$singular_name,
						(int) $s->ID
					),
					'slug'  => $s->post_name,
					'url'   => is_post_type_viewable( $obj ) ? (string) get_permalink( $s->ID ) : '',
				);
			}

			$taxonomies = array();
			foreach ( $this->get_post_type_taxonomies( $slug ) as $tax_slug => $tax_obj ) {
				$taxonomies[] = array(
					'slug'  => $tax_slug,
					'label' => $tax_obj->labels->name ? $tax_obj->labels->name : $tax_slug,
				);
			}

			$available[ $slug ] = array(
				'slug'           => $slug,
				'label'          => $obj->labels->name ? $obj->labels->name : ucfirst( $slug ),
				'singular_label' => $singular_name,
				'description'    => $obj->description ? $obj->description : '',
				'count'          => $publish_count,
				'is_woo'         => ( 'product' === $slug && class_exists( 'WooCommerce' ) ),
				'is_builtin'     => (bool) $obj->_builtin,
				'is_private'     => ! ( $obj->public || $obj->publicly_queryable ),
				'is_viewable'    => is_post_type_viewable( $obj ),
				'taxonomies'     => $taxonomies,
				'samples'        => $samples,
			);
		}

		return $available;
	}

	/**
	 * Get the array of post types currently allowed for scraping by administrator.
	 *
	 * @return array Array of post type slug strings.
	 */
	public function get_allowed_post_types() {
		$saved = crescelo_get_option( 'allowed_post_types', null );

		// An explicitly saved list wins, even when empty (the admin deselected everything).
		if ( is_array( $saved ) ) {
			return array_values( array_filter( array_map( 'sanitize_key', $saved ) ) );
		}

		return self::default_post_types();
	}

	/**
	 * Default selection: pages, posts, and WooCommerce products if present.
	 *
	 * @return string[]
	 */
	public static function default_post_types() {
		$defaults = array( 'page', 'post' );
		if ( class_exists( 'WooCommerce' ) ) {
			$defaults[] = 'product';
		}
		return $defaults;
	}

	/**
	 * Run a comprehensive diagnostic scan of the entire site and database.
	 * Returns structured summary metrics without loading heavy content into RAM.
	 *
	 * @return array
	 */
	public function scan_site_summary() {
		global $wpdb;

		$has_woo         = class_exists( 'WooCommerce' );
		$booking_systems = array();

		if ( defined( 'AMELIA_VERSION' ) || class_exists( 'AmeliaBooking\Plugin' ) ) {
			$booking_systems[] = 'Amelia Booking';
		}
		if ( defined( 'BOOKLY_VERSION' ) || class_exists( 'Bookly\Lib\Plugin' ) ) {
			$booking_systems[] = 'Bookly';
		}
		if ( defined( 'SSA_VERSION' ) || class_exists( 'Simply_Schedule_Appointments' ) ) {
			$booking_systems[] = 'Simply Schedule Appointments';
		}
		if ( class_exists( 'WC_Bookings' ) ) {
			$booking_systems[] = 'WooCommerce Bookings';
		}

		$available_post_types = $this->get_available_post_types();
		$allowed_post_types   = array_values( array_intersect( $this->get_allowed_post_types(), array_keys( $available_post_types ) ) );

		$total_allowed_items = 0;
		foreach ( $allowed_post_types as $pt ) {
			$total_allowed_items += $available_post_types[ $pt ]['count'];
		}

		$page_count = isset( $available_post_types['page']['count'] ) ? $available_post_types['page']['count'] : 0;
		$key_pages  = isset( $available_post_types['page']['samples'] ) ? $available_post_types['page']['samples'] : array();
		$post_count = isset( $available_post_types['post']['count'] ) ? $available_post_types['post']['count'] : 0;

		// Media Library documents.
		$placeholders = implode( ', ', array_fill( 0, count( self::DOCUMENT_MIMES ), '%s' ) );
		$doc_args     = array_merge( array( 'attachment' ), self::DOCUMENT_MIMES );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $placeholders only holds %s tokens; values are bound by prepare(); a one-off admin scan.
		$doc_count       = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_mime_type IN ($placeholders)", $doc_args )
		);
		$sample_docs_raw = $wpdb->get_results(
			$wpdb->prepare( "SELECT ID, post_title, post_mime_type FROM {$wpdb->posts} WHERE post_type = %s AND post_mime_type IN ($placeholders) ORDER BY post_date DESC LIMIT 10", $doc_args ),
			ARRAY_A
		);
		// phpcs:enable

		$sample_docs = array();
		foreach ( (array) $sample_docs_raw as $d ) {
			$doc_url = wp_get_attachment_url( (int) $d['ID'] );
			if ( $doc_url ) {
				$sample_docs[] = array(
					'id'    => (int) $d['ID'],
					'title' => wp_strip_all_tags( $d['post_title'] ),
					'type'  => sanitize_mime_type( $d['post_mime_type'] ),
					'url'   => esc_url_raw( $doc_url ),
				);
			}
		}

		$woo_data = array(
			'active'         => $has_woo,
			'total_products' => 0,
			'categories'     => array(),
			'attributes'     => array(),
			'has_variations' => false,
		);

		if ( $has_woo ) {
			$woo_data['total_products'] = isset( $available_post_types['product']['count'] ) ? $available_post_types['product']['count'] : 0;

			$categories = get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => true,
					'number'     => 30,
				)
			);
			if ( ! is_wp_error( $categories ) && is_array( $categories ) ) {
				foreach ( $categories as $cat ) {
					$woo_data['categories'][] = array(
						'id'    => (int) $cat->term_id,
						'name'  => $cat->name,
						'count' => (int) $cat->count,
					);
				}
			}

			if ( function_exists( 'wc_get_attribute_taxonomies' ) ) {
				foreach ( wc_get_attribute_taxonomies() as $attr ) {
					$woo_data['attributes'][] = $attr->attribute_label ? $attr->attribute_label : $attr->attribute_name;
				}
			}

			$variations                 = wp_count_posts( 'product_variation' );
			$woo_data['has_variations'] = isset( $variations->publish ) && (int) $variations->publish > 0;
		}

		return array(
			'site_name'           => get_bloginfo( 'name' ),
			'site_url'            => home_url(),
			'wp_version'          => get_bloginfo( 'version' ),
			'post_types'          => $available_post_types,
			'taxonomies'          => $this->get_available_taxonomies(),
			'excluded_taxonomies' => $this->get_excluded_taxonomies(),
			'allowed_post_types'  => $allowed_post_types,
			'total_allowed_items' => $total_allowed_items,
			'pages'               => array(
				'count'   => $page_count,
				'samples' => $key_pages,
			),
			'posts'               => array(
				'count' => $post_count,
			),
			'documents'           => array(
				'count'   => $doc_count,
				'samples' => $sample_docs,
			),
			'woocommerce'         => $woo_data,
			'booking'             => array(
				'active'  => ! empty( $booking_systems ),
				'systems' => $booking_systems,
			),
			'scrape_settings'     => array(
				'include_meta'       => (bool) crescelo_get_option( 'scrape_include_meta', true ),
				'include_taxonomies' => (bool) crescelo_get_option( 'scrape_include_taxonomies', true ),
				'include_excerpt'    => (bool) crescelo_get_option( 'scrape_include_excerpt', true ),
				'scrape_method'      => sanitize_key( crescelo_get_option( 'scrape_method', 'db' ) ),
				'batch_size'         => (int) crescelo_get_option( 'batch_size', 15 ),
				'last_scraped'       => crescelo_get_option( 'last_scraped', '' ),
				'scrape_stats'       => crescelo_get_option( 'scrape_stats', array() ),
			),
		);
	}

	/**
	 * Number of rows the last batch query returned, before unusable rows were skipped.
	 * Used to decide whether more pages remain.
	 *
	 * @return int
	 */
	public function get_last_raw_count() {
		return $this->last_raw_count;
	}

	/**
	 * Retrieve paginated and cleaned items for batch syncing / scraping.
	 *
	 * @param string $batch_type   The post type slug, 'products', or 'documents'.
	 * @param int    $offset       Query offset.
	 * @param int    $limit        Number of items per batch.
	 * @param array  $selected_ids Optional array of specific IDs.
	 * @param array  $options      Optional scraper options override.
	 * @return array Array of formatted items ready for Knowledge Base ingestion.
	 */
	public function get_items_batch( $batch_type, $offset = 0, $limit = 20, $selected_ids = array(), $options = array() ) {
		$offset    = absint( $offset );
		$limit     = min( 50, max( 1, absint( $limit ) ) );
		$clean_ids = ! empty( $selected_ids ) ? array_filter( array_map( 'absint', (array) $selected_ids ) ) : array();

		$batch_type           = sanitize_key( $batch_type );
		$this->last_raw_count = 0;

		if ( ( 'products' === $batch_type || 'product' === $batch_type ) && class_exists( 'WooCommerce' ) ) {
			return $this->get_products_batch( $offset, $limit, $clean_ids, $options );
		}
		if ( 'documents' === $batch_type || 'attachment' === $batch_type ) {
			return $this->get_documents_batch( $offset, $limit, $clean_ids );
		}
		if ( 'pages' === $batch_type ) {
			$batch_type = 'page';
		}
		if ( ! $this->is_scrapable_post_type( $batch_type ) ) {
			return array();
		}
		return $this->get_posts_batch( $batch_type, $offset, $limit, $clean_ids, $options );
	}

	/**
	 * Collect the terms of every offerable, non-excluded taxonomy on a post.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type slug.
	 * @param array  $skip      Taxonomy slugs to leave out (already reported elsewhere).
	 * @return array {
	 *     @type array $by_label   Term names keyed by taxonomy label.
	 *     @type array $categories Term names of `category`.
	 *     @type array $tags       Term names of `post_tag`.
	 * }
	 */
	public function collect_terms( $post_id, $post_type, $skip = array() ) {
		$by_label   = array();
		$categories = array();
		$tags       = array();
		$excluded   = array_merge( $this->get_excluded_taxonomies(), $skip );

		foreach ( $this->get_post_type_taxonomies( $post_type ) as $tax_name => $tax_obj ) {
			if ( in_array( $tax_name, $excluded, true ) ) {
				continue;
			}
			$terms = get_the_terms( $post_id, $tax_name );
			if ( empty( $terms ) || is_wp_error( $terms ) ) {
				continue;
			}
			$names = array_values( array_map( 'wp_strip_all_tags', wp_list_pluck( $terms, 'name' ) ) );
			$label = $tax_obj->labels->name ? $tax_obj->labels->name : $tax_name;

			// Two taxonomies can share a label; keep both.
			if ( isset( $by_label[ $label ] ) ) {
				$label .= ' (' . $tax_name . ')';
			}
			$by_label[ $label ] = $names;

			if ( 'category' === $tax_name ) {
				$categories = $names;
			} elseif ( 'post_tag' === $tax_name ) {
				$tags = $names;
			}
		}

		return array(
			'by_label'   => $by_label,
			'categories' => $categories,
			'tags'       => $tags,
		);
	}

	/**
	 * Public custom fields of a post (keys starting with "_" are private and skipped).
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	private function collect_meta( $post_id ) {
		$clean_meta = array();
		$raw_meta   = get_post_meta( $post_id );
		if ( ! is_array( $raw_meta ) ) {
			return $clean_meta;
		}

		foreach ( $raw_meta as $key => $values ) {
			if ( '' === $key || '_' === substr( $key, 0, 1 ) ) {
				continue;
			}
			$value = maybe_unserialize( isset( $values[0] ) ? $values[0] : '' );

			if ( is_string( $value ) || is_numeric( $value ) ) {
				$val_str = trim( (string) $value );
				if ( '' !== $val_str && strlen( $val_str ) < 3000 ) {
					$clean_meta[ sanitize_text_field( $key ) ] = sanitize_text_field( $val_str );
				}
			} elseif ( is_array( $value ) ) {
				$flattened = array();
				foreach ( $value as $sub_v ) {
					if ( is_scalar( $sub_v ) && '' !== trim( (string) $sub_v ) ) {
						$flattened[] = sanitize_text_field( (string) $sub_v );
					}
				}
				if ( ! empty( $flattened ) ) {
					$clean_meta[ sanitize_text_field( $key ) ] = $flattened;
				}
			}
		}

		/**
		 * Filters the custom fields sent with an item.
		 *
		 * @param array $clean_meta Field values keyed by meta key.
		 * @param int   $post_id    Post ID.
		 */
		return (array) apply_filters( 'crescelo_item_meta', $clean_meta, $post_id );
	}

	/**
	 * Format one WooCommerce product as a knowledge item.
	 *
	 * @param WC_Product $product Product.
	 * @return array|null Null when the product must not be indexed.
	 */
	public function format_product( $product ) {
		if ( ! $product || 'publish' !== $product->get_status() ) {
			return null;
		}
		$pid = absint( $product->get_id() );
		if ( '' !== (string) get_post_field( 'post_password', $pid ) ) {
			return null;
		}

		$cats = get_the_terms( $pid, 'product_cat' );
		$tags = get_the_terms( $pid, 'product_tag' );

		$attributes = array();
		foreach ( $product->get_attributes() as $attr ) {
			if ( ! is_object( $attr ) ) {
				continue;
			}
			$attr_name = wc_attribute_label( $attr->get_name() );
			if ( $attr->is_taxonomy() ) {
				$terms                    = wc_get_product_terms( $pid, $attr->get_name(), array( 'fields' => 'names' ) );
				$attributes[ $attr_name ] = is_array( $terms ) ? array_values( $terms ) : array();
			} else {
				$attr_options             = $attr->get_options();
				$attributes[ $attr_name ] = is_array( $attr_options ) ? array_values( $attr_options ) : array();
			}
		}

		// Any other taxonomy on products (brands, custom CPT UI / JetEngine / Pods taxonomies).
		// Attribute taxonomies (pa_*) are already reported as attributes.
		$skip = array( 'product_cat', 'product_tag' );
		foreach ( get_object_taxonomies( 'product' ) as $tax_name ) {
			if ( 0 === strpos( $tax_name, 'pa_' ) ) {
				$skip[] = $tax_name;
			}
		}
		$extra = $this->collect_terms( $pid, 'product', $skip );

		$image_id  = $product->get_image_id();
		$image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'medium_large' ) : '';
		$price     = $product->get_price();
		$regular   = $product->get_regular_price();
		$sale      = $product->get_sale_price();

		$item = array(
			'id'               => $pid,
			'title'            => wp_strip_all_tags( $product->get_name() ),
			'postType'         => 'product',
			'productType'      => $product->get_type(),
			'sku'              => (string) $product->get_sku(),
			'price'            => '' !== (string) $price ? $this->plain_price( $price ) : '',
			'regularPrice'     => '' !== (string) $regular ? $this->plain_price( $regular ) : '',
			'salePrice'        => ( $product->is_on_sale() && '' !== (string) $sale ) ? $this->plain_price( $sale ) : '',
			'stockStatus'      => (string) $product->get_stock_status(),
			'stockQuantity'    => null !== $product->get_stock_quantity() ? (int) $product->get_stock_quantity() : null,
			'categories'       => ( $cats && ! is_wp_error( $cats ) ) ? array_values( wp_list_pluck( $cats, 'name' ) ) : array(),
			'tags'             => ( $tags && ! is_wp_error( $tags ) ) ? array_values( wp_list_pluck( $tags, 'name' ) ) : array(),
			'taxonomies'       => $extra['by_label'],
			'attributes'       => $attributes,
			'shortDescription' => $this->clean_text( $product->get_short_description() ),
			'description'      => $this->clean_text( $product->get_description() ),
			'url'              => (string) get_permalink( $pid ),
			'imageUrl'         => $image_url ? esc_url_raw( $image_url ) : '',
			'dateModified'     => (string) get_post_field( 'post_modified', $pid ),
		);

		/** This filter is documented in includes/class-site-scanner.php */
		return apply_filters( 'crescelo_sync_item', $item, get_post( $pid ) );
	}

	/**
	 * A price as plain text with the store currency (e.g. "$12.00").
	 *
	 * @param string|float $amount Amount.
	 * @return string
	 */
	private function plain_price( $amount ) {
		return trim( html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Extract and format WooCommerce products.
	 *
	 * @param int   $offset       Batch offset.
	 * @param int   $limit        Batch limit.
	 * @param array $selected_ids Specific IDs to query.
	 * @param array $options      Scraper options (unused for products).
	 * @return array
	 */
	private function get_products_batch( $offset, $limit, $selected_ids = array(), $options = array() ) {
		unset( $options );
		$args = array(
			'status'  => 'publish',
			'limit'   => $limit,
			'offset'  => $offset,
			'orderby' => 'ID',
			'order'   => 'ASC',
		);
		if ( ! empty( $selected_ids ) ) {
			$args['include'] = $selected_ids;
		}

		$products             = wc_get_products( $args );
		$this->last_raw_count = count( $products );

		$items = array();
		foreach ( $products as $product ) {
			$item = $this->format_product( $product );
			if ( $item ) {
				$items[] = $item;
			}
		}
		return $items;
	}

	/**
	 * Format one post of any type as a knowledge item.
	 *
	 * @param WP_Post $post    Post.
	 * @param array   $options Scraper options (include_meta, include_taxonomies, include_excerpt, scrape_method).
	 * @return array|null Null when the post must not be indexed.
	 */
	public function format_post( $post, $options = array() ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}

		$include_meta       = isset( $options['include_meta'] ) ? (bool) $options['include_meta'] : (bool) crescelo_get_option( 'scrape_include_meta', true );
		$include_taxonomies = isset( $options['include_taxonomies'] ) ? (bool) $options['include_taxonomies'] : (bool) crescelo_get_option( 'scrape_include_taxonomies', true );
		$include_excerpt    = isset( $options['include_excerpt'] ) ? (bool) $options['include_excerpt'] : (bool) crescelo_get_option( 'scrape_include_excerpt', true );
		$scrape_method      = isset( $options['scrape_method'] ) ? sanitize_key( $options['scrape_method'] ) : sanitize_key( crescelo_get_option( 'scrape_method', 'db' ) );

		$pid       = absint( $post->ID );
		$viewable  = is_post_type_viewable( $post->post_type );
		$permalink = $viewable ? (string) get_permalink( $pid ) : '';

		$image_id  = get_post_thumbnail_id( $pid );
		$image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'medium_large' ) : '';

		$author_name = '';
		if ( ! empty( $post->post_author ) && post_type_supports( $post->post_type, 'author' ) ) {
			$author_name = get_the_author_meta( 'display_name', (int) $post->post_author );
		}

		$terms = $include_taxonomies
			? $this->collect_terms( $pid, $post->post_type )
			: array(
				'by_label'   => array(),
				'categories' => array(),
				'tags'       => array(),
			);

		$content = '';
		if ( 'html' === $scrape_method && '' !== $permalink ) {
			$content = $this->scrape_rendered_url( $permalink );
		}
		if ( '' === $content ) {
			$content = $this->clean_text( $post->post_content );
		}

		$excerpt = $include_excerpt
			? $this->clean_text( $post->post_excerpt ? $post->post_excerpt : wp_trim_words( $post->post_content, 40 ) )
			: '';

		$item = array(
			'id'            => $pid,
			'title'         => $post->post_title ? wp_strip_all_tags( $post->post_title ) : sprintf(
				/* translators: %d: post ID */
				__( 'Untitled #%d', 'crescelo' ),
				$pid
			),
			'postType'      => $post->post_type,
			'postTypeLabel' => (string) get_post_type_object( $post->post_type )->labels->singular_name,
			'content'       => $content,
			'excerpt'       => $excerpt,
			'url'           => $permalink,
			'imageUrl'      => $image_url ? esc_url_raw( $image_url ) : '',
			'author'        => (string) $author_name,
			'categories'    => $terms['categories'],
			'tags'          => $terms['tags'],
			'taxonomies'    => $terms['by_label'],
			'meta'          => $include_meta ? $this->collect_meta( $pid ) : array(),
			'datePublished' => $post->post_date,
			'dateModified'  => $post->post_modified,
		);

		/**
		 * Filters an item before it is sent to Crescelo. Return null to skip it.
		 *
		 * @param array   $item Item data.
		 * @param WP_Post $post Source post.
		 */
		return apply_filters( 'crescelo_sync_item', $item, $post );
	}

	/**
	 * Extract and format any post type (page, post, or custom post type).
	 *
	 * @param string $post_type    The target post type slug.
	 * @param int    $offset       Batch offset.
	 * @param int    $limit        Batch limit.
	 * @param array  $selected_ids Specific IDs to query.
	 * @param array  $options      Scraper options.
	 * @return array
	 */
	public function get_posts_batch( $post_type, $offset = 0, $limit = 15, $selected_ids = array(), $options = array() ) {
		$args = array(
			'post_type'           => sanitize_key( $post_type ),
			'post_status'         => 'publish',
			'posts_per_page'      => $limit,
			'offset'              => $offset,
			// A stable order so offset pagination never skips or repeats items.
			'orderby'             => 'ID',
			'order'               => 'ASC',
			'has_password'        => false,
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			'suppress_filters'    => true,
		);
		if ( ! empty( $selected_ids ) ) {
			$args['post__in'] = $selected_ids;
		}

		$query                = new WP_Query( $args );
		$this->last_raw_count = count( $query->posts );

		$items = array();
		foreach ( $query->posts as $post ) {
			$item = $this->format_post( $post, $options );
			if ( $item ) {
				$items[] = $item;
			}
		}
		return $items;
	}

	/**
	 * Extract uploaded documents from Media Library.
	 *
	 * @param int   $offset       Batch offset.
	 * @param int   $limit        Batch limit.
	 * @param array $selected_ids Specific IDs to query.
	 * @return array
	 */
	private function get_documents_batch( $offset, $limit, $selected_ids = array() ) {
		$args = array(
			'post_type'        => 'attachment',
			'post_status'      => 'inherit',
			'post_mime_type'   => self::DOCUMENT_MIMES,
			'posts_per_page'   => $limit,
			'offset'           => $offset,
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'no_found_rows'    => true,
			'suppress_filters' => true,
		);
		if ( ! empty( $selected_ids ) ) {
			$args['post__in'] = $selected_ids;
		}

		$query                = new WP_Query( $args );
		$this->last_raw_count = count( $query->posts );

		$items = array();
		foreach ( $query->posts as $post ) {
			$pid     = absint( $post->ID );
			$doc_url = wp_get_attachment_url( $pid );
			if ( ! $doc_url ) {
				continue;
			}
			$title = $post->post_title ? wp_strip_all_tags( $post->post_title ) : sprintf(
				/* translators: %d: document ID */
				__( 'Document #%d', 'crescelo' ),
				$pid
			);

			$items[] = array(
				'id'       => $pid,
				'title'    => $title,
				'postType' => 'document',
				'mimeType' => sanitize_mime_type( $post->post_mime_type ),
				'url'      => esc_url_raw( $doc_url ),
				'content'  => 'Document Reference: ' . $title . "\nFile URL: " . esc_url_raw( $doc_url ),
			);
		}
		return $items;
	}

	/**
	 * Safely scrape the public rendered HTML for a given URL and extract clean text.
	 * Strips headers, navigation menus, footers, forms, scripts, and styling.
	 *
	 * Only URLs on this site are fetched.
	 *
	 * @param string $url Permalink on this site.
	 * @return string
	 */
	public function scrape_rendered_url( $url ) {
		if ( empty( $url ) || ! wp_http_validate_url( $url ) ) {
			return '';
		}
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== $home_host ) {
			return '';
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 12,
				'redirection' => 2,
				'user-agent'  => 'CresceloKnowledgeScraper/' . CRESCELO_PLUGIN_VERSION . ' (WordPress ' . get_bloginfo( 'version' ) . ')',
				'sslverify'   => (bool) apply_filters( 'crescelo_scrape_sslverify', true ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}

		$html = wp_remote_retrieve_body( $response );
		if ( empty( $html ) ) {
			return '';
		}

		$html = preg_replace( '/<(script|style|noscript)\b[^>]*>(.*?)<\/\1>/is', '', $html );
		$html = preg_replace( '/<(header|nav|footer|aside|form)\b[^>]*>(.*?)<\/\1>/is', '', (string) $html );

		if ( preg_match( '/<main\b[^>]*>(.*?)<\/main>/is', (string) $html, $matches ) ) {
			$html = $matches[1];
		} elseif ( preg_match( '/<article\b[^>]*>(.*?)<\/article>/is', (string) $html, $matches ) ) {
			$html = $matches[1];
		}

		return $this->clean_text( (string) $html );
	}

	/**
	 * Strip HTML, block comments, shortcodes, and excess whitespace from post content.
	 *
	 * @param string $text Raw content.
	 * @return string
	 */
	public function clean_text( $text ) {
		if ( empty( $text ) || ! is_string( $text ) ) {
			return '';
		}

		$clean = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		$clean = strip_shortcodes( (string) $clean );
		$clean = preg_replace( '/<!--.*?-->/s', '', $clean );
		$clean = preg_replace( '/<(script|style)\b[^>]*>.*?<\/\1>/is', '', (string) $clean );
		$clean = wp_strip_all_tags( (string) $clean );
		$clean = html_entity_decode( $clean, ENT_QUOTES, 'UTF-8' );
		$clean = preg_replace( '/[ \t]+/', ' ', $clean );
		$clean = preg_replace( '/\n\s*\n+/', "\n\n", (string) $clean );

		return trim( (string) $clean );
	}
}
