<?php
/**
 * Plugin Name: Drag & Drop Order
 * Description: Reorder ALL post types and ALL taxonomies (custom or built-in) by drag and drop. Admin only.
 * Version:     1.0.0
 * Author:      Ali Sahafi
 * Author URI:  https://alisahafi.ir
 * Plugin URI:  https://alisahafi.ir
 * License:     GPL-2.0-or-later
 * Text Domain: drag-drop-order
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

class DDO_Drag_Drop_Order {

	/** Capability required to reorder (true admins). */
	const CAP = 'manage_options';

	/** Nonce action. */
	const NONCE = 'ddo_reorder_nonce';

	/** Term meta key that stores the custom order. */
	const TERM_META_KEY = '_ddo_term_order';

	public function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Posts.
		add_action( 'wp_ajax_ddo_reorder_posts', array( $this, 'ajax_reorder_posts' ) );
		add_action( 'pre_get_posts', array( $this, 'order_posts_query' ) );

		// Terms.
		add_action( 'wp_ajax_ddo_reorder_terms', array( $this, 'ajax_reorder_terms' ) );
		add_filter( 'terms_clauses', array( $this, 'order_terms_clauses' ), 10, 3 );

		// Register term meta so it is available everywhere.
		add_action( 'init', array( $this, 'register_term_meta' ) );
	}

	/* ---------------------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------------------- */

	public function enqueue_assets( $hook ) {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		// Only the post list table and the taxonomy term list table.
		if ( ! in_array( $hook, array( 'edit.php', 'edit-tags.php' ), true ) ) {
			return;
		}

		wp_enqueue_script( 'jquery-ui-sortable' );

		wp_register_script( 'ddo-reorder', false, array( 'jquery', 'jquery-ui-sortable' ), '1.0.0', true );
		wp_enqueue_script( 'ddo-reorder' );

		$data = array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
		);
		wp_add_inline_script( 'ddo-reorder', 'var DDO = ' . wp_json_encode( $data ) . ';', 'before' );
		wp_add_inline_script( 'ddo-reorder', $this->inline_js() );

		wp_register_style( 'ddo-reorder', false );
		wp_enqueue_style( 'ddo-reorder' );
		wp_add_inline_style( 'ddo-reorder', $this->inline_css() );
	}

	private function inline_css() {
		return '
		#the-list tr.ddo-sortable-row { cursor: move; }
		.ddo-row-placeholder { outline: 2px dashed #2271b1; background: #f0f6fc; }
		.ddo-row-placeholder td, .ddo-row-placeholder th { visibility: hidden; }
		.ui-sortable-helper { box-shadow: 0 2px 10px rgba(0,0,0,.18); }
		#the-list.ddo-saving { opacity: .6; }
		';
	}

	private function inline_js() {
		return <<<'JS'
(function ($) {
	$(function () {
		var $list = $('#the-list');
		if (!$list.length) { return; }
		if ($list.find('tr.no-items').length) { return; }

		var isTerms = document.body.classList.contains('edit-tags-php');
		var prefix  = isTerms ? 'tag-' : 'post-';
		var action  = isTerms ? 'ddo_reorder_terms' : 'ddo_reorder_posts';
		var qs      = new URLSearchParams(window.location.search);

		// Mark rows so the move cursor only applies to real, draggable rows.
		$list.children('tr').each(function () {
			if (this.id && this.id.indexOf(prefix) === 0) {
				$(this).addClass('ddo-sortable-row');
			}
		});

		$list.sortable({
			items: '> tr.ddo-sortable-row',
			cursor: 'move',
			axis: 'y',
			opacity: 0.8,
			placeholder: 'ddo-row-placeholder',
			helper: function (e, $row) {
				var $helper = $row.clone();
				$row.children().each(function (i) {
					$($helper.children()[i]).width($(this).outerWidth());
				});
				return $helper;
			},
			start: function (e, ui) {
				ui.placeholder.height(ui.item.outerHeight());
			},
			update: function () {
				var order = [];
				$list.children('tr.ddo-sortable-row').each(function () {
					if (this.id && this.id.indexOf(prefix) === 0) {
						order.push(this.id.slice(prefix.length));
					}
				});

				$list.addClass('ddo-saving').sortable('disable');

				$.post(DDO.ajaxurl, {
					action:    action,
					nonce:     DDO.nonce,
					order:     order,
					post_type: qs.get('post_type') || 'post',
					taxonomy:  qs.get('taxonomy') || '',
					paged:     qs.get('paged') || 1
				}).always(function () {
					$list.removeClass('ddo-saving').sortable('enable');
				});
			}
		});
	});
})(jQuery);
JS;
	}

	/* ---------------------------------------------------------------------
	 * Posts
	 * ------------------------------------------------------------------- */

	public function ajax_reorder_posts() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		$order = isset( $_POST['order'] ) ? array_map( 'absint', (array) $_POST['order'] ) : array();
		$order = array_filter( $order );
		if ( empty( $order ) ) {
			wp_send_json_error( 'empty_order' );
		}

		$post_type = isset( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : 'post';
		$paged     = isset( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1;

		$per_page = (int) get_user_option( 'edit_' . $post_type . '_per_page' );
		if ( $per_page < 1 ) {
			$per_page = 20;
		}
		$menu_order = ( $paged - 1 ) * $per_page;

		global $wpdb;
		foreach ( $order as $post_id ) {
			$wpdb->update(
				$wpdb->posts,
				array( 'menu_order' => $menu_order ),
				array( 'ID' => $post_id ),
				array( '%d' ),
				array( '%d' )
			);
			clean_post_cache( $post_id );
			$menu_order++;
		}

		wp_send_json_success();
	}

	/**
	 * Apply the saved menu_order to admin list tables and front-end queries.
	 */
	public function order_posts_query( $query ) {
		if ( ! $query->is_main_query() ) {
			return;
		}

		if ( is_admin() ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || 'edit' !== $screen->base ) {
				return;
			}
			// Respect an explicit column sort chosen by the user.
			if ( isset( $_GET['orderby'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				return;
			}
			$query->set( 'orderby', array( 'menu_order' => 'ASC', 'date' => 'DESC' ) );
			return;
		}

		// Front-end: only on listing contexts, and only when no explicit order is requested.
		if ( $query->is_singular() || $query->is_search() ) {
			return;
		}
		if ( '' !== (string) $query->get( 'orderby' ) ) {
			return;
		}
		$query->set( 'orderby', array( 'menu_order' => 'ASC', 'date' => 'DESC' ) );
	}

	/* ---------------------------------------------------------------------
	 * Terms / Taxonomies
	 * ------------------------------------------------------------------- */

	public function register_term_meta() {
		$taxonomies = get_taxonomies( array(), 'names' );
		foreach ( $taxonomies as $taxonomy ) {
			register_term_meta(
				$taxonomy,
				self::TERM_META_KEY,
				array(
					'type'         => 'integer',
					'single'       => true,
					'show_in_rest' => false,
				)
			);
		}
	}

	public function ajax_reorder_terms() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( 'forbidden', 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );

		$order = isset( $_POST['order'] ) ? array_map( 'absint', (array) $_POST['order'] ) : array();
		$order = array_filter( $order );
		if ( empty( $order ) ) {
			wp_send_json_error( 'empty_order' );
		}

		$taxonomy = isset( $_POST['taxonomy'] ) ? sanitize_key( wp_unslash( $_POST['taxonomy'] ) ) : '';
		$paged    = isset( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1;

		$per_page = $taxonomy ? (int) get_user_option( 'edit_' . $taxonomy . '_per_page' ) : 0;
		if ( $per_page < 1 ) {
			$per_page = 20;
		}
		$position = ( $paged - 1 ) * $per_page;

		foreach ( $order as $term_id ) {
			update_term_meta( $term_id, self::TERM_META_KEY, $position );
			$position++;
		}

		wp_send_json_success();
	}

	/**
	 * Order terms by the saved custom order.
	 *
	 * Replaces the default alphabetical order. Terms that have never been
	 * ordered fall back to name order, after the ordered ones.
	 */
	public function order_terms_clauses( $clauses, $taxonomies, $args ) {
		// Only override the default "name" ordering, so explicit sorts
		// (count, term_id, etc.) keep working.
		$orderby = isset( $args['orderby'] ) ? strtolower( (string) $args['orderby'] ) : 'name';
		if ( 'name' !== $orderby ) {
			return $clauses;
		}

		global $wpdb;

		$clauses['join'] .= $wpdb->prepare(
			" LEFT JOIN {$wpdb->termmeta} AS ddo_tm ON ( t.term_id = ddo_tm.term_id AND ddo_tm.meta_key = %s )",
			self::TERM_META_KEY
		);

		$clauses['orderby'] = 'ORDER BY (ddo_tm.meta_value IS NULL), CAST(ddo_tm.meta_value AS UNSIGNED), t.name';
		$clauses['order']   = 'ASC';

		return $clauses;
	}
}

new DDO_Drag_Drop_Order();
