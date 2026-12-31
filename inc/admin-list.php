<?php
/**
 * Adds an llms.txt column and list filter to the post list of each post type with the checkbox.
 *
 * The Bulk Edit field in `bulk-edit.php` appears in this column's slot, so only where the column does.
 *
 * The column and filter read the IDs the last build listed; they run no selection queries.
 *
 * @package LlmsTxt
 */

declare( strict_types = 1 );

namespace LlmsTxt\Admin_List;

use LlmsTxt\Collector;
use LlmsTxt\Listing_Status;
use WP_Query;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

const COLUMN       = 'llms-txt';
const FILTER_FIELD = 'llms_txt_status';

/**
 * Registers hooks.
 *
 * @return void
 */
function bootstrap(): void {
	add_action( 'current_screen', __NAMESPACE__ . '\\register_list_hooks' );
}

/**
 * Adds the column and filter when the screen is the post list of a post type with the checkbox.
 *
 * @param WP_Screen $screen Current admin screen.
 * @return void
 */
function register_list_hooks( WP_Screen $screen ): void {
	if ( $screen->base !== 'edit' || ! in_array( $screen->post_type, Collector\post_types(), true ) ) {
		return;
	}

	add_filter( "manage_{$screen->post_type}_posts_columns", __NAMESPACE__ . '\\add_column' );
	add_action( "manage_{$screen->post_type}_posts_custom_column", __NAMESPACE__ . '\\render_column', 10, 2 );
	add_action( 'restrict_manage_posts', __NAMESPACE__ . '\\render_filter', 10, 2 );
	add_action( 'pre_get_posts', __NAMESPACE__ . '\\filter_list' );
}

/**
 * Adds the llms.txt column before the date column.
 *
 * @param string[] $columns Column labels keyed by name.
 * @return string[]
 */
function add_column( array $columns ): array {
	$position = array_search( 'date', array_keys( $columns ), true );
	$position = $position === false ? count( $columns ) : $position;

	return array_slice( $columns, 0, $position ) + [ COLUMN => 'llms.txt' ] + array_slice( $columns, $position );
}

/**
 * Renders a post's llms.txt state, or a dash when it is not ticked.
 *
 * @param string $column  Column name.
 * @param int    $post_id Post ID.
 * @return void
 */
function render_column( string $column, int $post_id ): void {
	if ( $column !== COLUMN ) {
		return;
	}

	$status = Listing_Status\status( get_post( $post_id ) );

	if ( $status === null ) {
		echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'Not ticked', 'llms-txt' ) . '</span>';
		return;
	}

	if ( $status['state'] === Listing_Status\STATE_TICKED ) {
		echo '<span aria-hidden="true">☑️</span><span class="screen-reader-text">' . esc_html__( 'Ticked', 'llms-txt' ) . '</span>';
		return;
	}

	// A listed post is ticked by definition, so its single check says both.
	if ( $status['state'] === Listing_Status\STATE_LISTED ) {
		echo '<span aria-hidden="true">✅</span> ' . esc_html( $status['text'] );
		return;
	}

	$icons = [
		Listing_Status\STATE_WAITING  => '⏳',
		Listing_Status\STATE_LEFT_OUT => '🚫',
	];

	// The icons are hidden from screen readers; the text after them carries the state.
	printf(
		'<span aria-hidden="true">☑️ %1$s</span> <span class="screen-reader-text">%2$s</span>%3$s',
		esc_html( $icons[ $status['state'] ] ),
		esc_html__( 'Ticked:', 'llms-txt' ),
		esc_html( $status['text'] )
	);
}

/**
 * Renders the llms.txt filter above the post list.
 *
 * @param string $post_type Post type name.
 * @param string $which     `top` or `bottom`.
 * @return void
 */
function render_filter( string $post_type, string $which ): void {
	if ( $which !== 'top' ) {
		return;
	}

	$choices = [
		''         => __( 'All llms.txt states', 'llms-txt' ),
		'listed'   => __( 'Listed in llms.txt', 'llms-txt' ),
		'unlisted' => __( 'Ticked, not listed', 'llms-txt' ),
	];
	$current = requested_status();
	?>
	<label for="llms-txt-filter" class="screen-reader-text"><?php esc_html_e( 'Filter by llms.txt state', 'llms-txt' ); ?></label>
	<select name="<?php echo esc_attr( FILTER_FIELD ); ?>" id="llms-txt-filter">
		<?php foreach ( $choices as $value => $label ) : ?>
			<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $label ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php
}

/**
 * Returns the llms.txt state the list is filtered by: `listed`, `unlisted`, or empty for none.
 *
 * @return string
 */
function requested_status(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only list filter, like core's own.
	$status = isset( $_GET[ FILTER_FIELD ] ) ? sanitize_key( wp_unslash( $_GET[ FILTER_FIELD ] ) ) : '';

	return in_array( $status, [ 'listed', 'unlisted' ], true ) ? $status : '';
}

/**
 * Limits the post list to listed posts, or to ticked posts the last build left out.
 *
 * @param WP_Query $query Query about to run.
 * @return void
 */
function filter_list( WP_Query $query ): void {
	$status = $query->is_main_query() ? requested_status() : '';

	if ( $status === '' ) {
		return;
	}

	$listed       = Listing_Status\listed_ids() ?? [];
	$meta_query   = $query->get( 'meta_query' );
	$meta_query   = is_array( $meta_query ) ? $meta_query : [];
	$meta_query[] = Collector\include_meta_clause();
	$query->set( 'meta_query', $meta_query );

	if ( $status === 'unlisted' ) {
		$query->set( 'post__not_in', array_merge( $query->get( 'post__not_in' ), $listed ) );
		return;
	}

	// Another filter may already have narrowed the list; listed posts outside it stay hidden.
	$narrowed = $query->get( 'post__in' );
	$listed   = $narrowed !== [] ? array_values( array_intersect( $narrowed, $listed ) ) : $listed;
	// An empty post__in is ignored, so [ 0 ] keeps the list empty instead of unfiltered.
	$query->set( 'post__in', $listed !== [] ? $listed : [ 0 ] );
}
